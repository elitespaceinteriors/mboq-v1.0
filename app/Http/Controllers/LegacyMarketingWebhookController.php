<?php

namespace App\Http\Controllers;

use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class LegacyMarketingWebhookController
{
    private const MAX_PAYLOAD_BYTES = 1_000_000;

    public function verify(Request $request): Response
    {
        $token = config('services.meta_marketing.webhook_verify_token');
        $query = [];
        foreach (explode('&', (string) $request->server->get('QUERY_STRING', '')) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $query[urldecode($key)][] = urldecode($value);
        }
        $mode = count($query['hub.mode'] ?? []) === 1 ? $query['hub.mode'][0] : null;
        $provided = count($query['hub.verify_token'] ?? []) === 1 ? $query['hub.verify_token'][0] : null;
        $challenge = count($query['hub.challenge'] ?? []) === 1 ? $query['hub.challenge'][0] : null;

        if (is_string($token) && $token !== '' && $mode === 'subscribe'
            && is_string($provided) && hash_equals($token, $provided)
            && is_string($challenge) && strlen($challenge) <= 2048) {
            return response($challenge, 200)->header('Cache-Control', 'no-store');
        }

        return response('Verification rejected', 403)->header('Cache-Control', 'no-store');
    }

    public function receive(Request $request): JsonResponse|Response
    {
        $secret = config('services.meta_marketing.app_secret');
        $phoneNumberId = config('services.meta_marketing.test_phone_number_id');
        $company = config('services.meta_marketing.test_company');
        $connection = DB::connection('marketing');

        if (! is_string($secret) || $secret === '' || ! is_string($phoneNumberId) || $phoneNumberId === ''
            || ! is_string($company) || $company === '' || ! $connection->getSchemaBuilder()->hasTable('mkt_webhook_events')) {
            return response('Webhook is not configured', 503)->header('Cache-Control', 'no-store');
        }

        $contentLength = (int) $request->headers->get('Content-Length', '0');
        $raw = $request->getContent();
        if ($contentLength > self::MAX_PAYLOAD_BYTES || strlen($raw) > self::MAX_PAYLOAD_BYTES) {
            return response('Payload too large', 413)->header('Cache-Control', 'no-store');
        }

        $signature = (string) $request->headers->get('X-Hub-Signature-256', '');
        if (preg_match('/^sha256=[a-f0-9]{64}$/D', $signature) !== 1
            || ! hash_equals('sha256='.hash_hmac('sha256', $raw, $secret), $signature)) {
            return response('Signature rejected', 403)->header('Cache-Control', 'no-store');
        }

        try {
            $payload = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($payload)) {
                return response('Invalid webhook payload', 400)->header('Cache-Control', 'no-store');
            }

            $result = $connection->transaction(fn (): array => $this->process($connection, $payload, $company, $phoneNumberId));

            return response()->json($result)->header('Cache-Control', 'no-store');
        } catch (Throwable $exception) {
            report($exception);

            return response('Processing incomplete; retry webhook', 503)->header('Cache-Control', 'no-store');
        }
    }

    /** @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function process(Connection $db, array $payload, string $company, string $phoneNumberId): array
    {
        $counts = ['received' => true, 'matchedChanges' => 0, 'ignoredChanges' => 0, 'replies' => 0, 'stops' => 0, 'statuses' => 0, 'duplicates' => 0];
        $entries = is_array($payload['entry'] ?? null)
            ? $payload['entry']
            : (isset($payload['field'], $payload['value']) ? [['changes' => [$payload]]] : []);

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            foreach (is_array($entry['changes'] ?? null) ? $entry['changes'] : [] as $change) {
                if (! is_array($change)) {
                    continue;
                }
                $value = $change['value'] ?? null;
                $metadata = is_array($value) ? ($value['metadata'] ?? null) : null;
                if (! is_array($value) || ! is_array($metadata) || ($metadata['phone_number_id'] ?? null) !== $phoneNumberId) {
                    $counts['ignoredChanges']++;

                    continue;
                }
                $counts['matchedChanges']++;

                foreach (is_array($value['messages'] ?? null) ? $value['messages'] : [] as $message) {
                    if (! is_array($message)) {
                        continue;
                    }
                    $messageId = (string) ($message['id'] ?? '');
                    $phone = $this->phone((string) ($message['from'] ?? ''));
                    if ($messageId === '' || $phone === null) {
                        continue;
                    }

                    $text = trim((string) ($this->nested($message, ['text', 'body'])
                        ?? $this->nested($message, ['button', 'text'])
                        ?? $this->nested($message, ['interactive', 'button_reply', 'title'])
                        ?? $this->nested($message, ['interactive', 'button_reply', 'id'])
                        ?? ''));
                    $isStop = $this->isStop($text);
                    $id = 'message:'.$messageId;
                    $inserted = $db->table('mkt_webhook_events')->insertOrIgnore([
                        'id' => $id,
                        'company' => $company,
                        'kind' => $isStop ? 'stop' : 'reply',
                        'payload' => json_encode(['phone' => $phone, 'text' => $text, 'wamid' => $messageId, 'messageType' => (string) ($message['type'] ?? 'text')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'created' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
                    ]);
                    if ($inserted === 0) {
                        $counts['duplicates']++;

                        continue;
                    }

                    if (! $isStop) {
                        $counts['replies']++;

                        continue;
                    }

                    $counts['stops']++;
                    $timestamp = now()->utc()->format('Y-m-d\TH:i:s.v\Z');
                    $db->table('mkt_suppressions')->upsert([[
                        'company' => $company, 'phone' => $phone, 'reason' => 'WhatsApp STOP reply', 'created' => $timestamp, 'actor' => 'meta-webhook',
                    ]], ['company', 'phone'], ['reason', 'created', 'actor']);
                    $db->table('mkt_recipients')
                        ->where('phone', $phone)
                        ->whereIn('campaign_id', $db->table('mkt_campaigns')->select('id')->where('company', $company))
                        ->whereIn('status', ['Queued', 'Scheduled', 'Pending'])
                        ->update(['status' => 'Suppressed', 'updated' => $timestamp]);
                    $this->audit($db, 'meta.stop', $company, ['phone' => $phone]);
                }

                foreach (is_array($value['statuses'] ?? null) ? $value['statuses'] : [] as $status) {
                    if (! is_array($status)) {
                        continue;
                    }
                    $wamid = (string) ($status['id'] ?? '');
                    $state = (string) ($status['status'] ?? '');
                    if ($wamid === '' || ! in_array($state, ['sent', 'delivered', 'read', 'failed'], true)) {
                        continue;
                    }

                    $id = 'status:'.$wamid.':'.$state;
                    $inserted = $db->table('mkt_webhook_events')->insertOrIgnore([
                        'id' => $id,
                        'company' => $company,
                        'kind' => 'delivery',
                        'payload' => json_encode($status, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'created' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
                    ]);
                    if ($inserted === 0) {
                        $counts['duplicates']++;

                        continue;
                    }
                    $counts['statuses']++;

                    $recipient = $db->table('mkt_recipients as r')
                        ->join('mkt_campaigns as c', 'c.id', '=', 'r.campaign_id')
                        ->where('r.wamid', $wamid)->where('c.company', $company)
                        ->select(['r.id', 'r.status', 'r.campaign_id', 'c.template_id', 'c.body', 'c.media_id'])
                        ->first();
                    if (! $recipient) {
                        continue;
                    }

                    $mapped = 'Test'.ucfirst($state);
                    $rank = ['TestSending' => 0, 'TestAccepted' => 1, 'TestSent' => 2, 'TestDelivered' => 3, 'TestRead' => 4, 'TestFailed' => 5];
                    if (($rank[$mapped] ?? 0) >= ($rank[$recipient->status] ?? 0)) {
                        $db->table('mkt_recipients')->where('id', $recipient->id)->update([
                            'status' => $mapped,
                            'updated' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
                        ]);
                    }

                    if (in_array($state, ['delivered', 'read'], true)) {
                        $expectedHash = hash('sha256', json_encode([
                            'company' => $company,
                            'template' => $recipient->template_id,
                            'body' => $recipient->body,
                            'media' => $recipient->media_id,
                        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                        $storedHash = $db->table('mkt_state')->where('key', 'test:'.$recipient->id)->value('value');
                        if (is_string($storedHash) && hash_equals($storedHash, $expectedHash)) {
                            $db->table('mkt_campaigns')->where('id', $recipient->campaign_id)->update([
                                'test_passed_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
                                'updated' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
                            ]);
                        }
                    }
                }
            }
        }

        $checkedAt = now()->utc()->format('Y-m-d\TH:i:s.v\Z');
        $db->table('mkt_state')->updateOrInsert(['key' => 'meta-webhook-last-receipt'], [
            'value' => json_encode($counts + ['checkedAt' => $checkedAt], JSON_THROW_ON_ERROR),
            'updated' => $checkedAt,
        ]);

        return $counts;
    }

    private function isStop(string $text): bool
    {
        if (class_exists(\Normalizer::class)) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_KC) ?: $text;
        }

        return preg_match('/^(?:stop(?:\s+(?:promotions|messages|marketing))?|unsubscribe|cancel|opt[ -]?out|end|quit)[.!?,;:\s]*$/iuD', trim($text)) === 1;
    }

    private function phone(string $phone): ?string
    {
        $phone = preg_replace('/[^0-9+]/', '', $phone) ?? '';
        $phone = '+'.ltrim($phone, '+');

        return preg_match('/^\+[1-9][0-9]{6,14}$/D', $phone) === 1 ? $phone : null;
    }

    /** @param array<string,mixed> $value @param list<string> $path */
    private function nested(array $value, array $path): mixed
    {
        foreach ($path as $key) {
            if (! is_array($value) || ! array_key_exists($key, $value)) {
                return null;
            }

            $value = $value[$key];
        }

        return is_scalar($value) ? $value : null;
    }

    /** @param array<string,mixed> $data */
    private function audit(Connection $db, string $action, string $entity, array $data): void
    {
        $db->table('mkt_audit')->insert([
            'id' => (string) Str::uuid(),
            'action' => $action,
            'entity' => $entity,
            'actor' => 'meta-webhook',
            'data' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ]);
    }
}
