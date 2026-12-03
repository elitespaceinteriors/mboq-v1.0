<?php

namespace App\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

final class MetaMarketingService
{
    private const COMPANIES = ['elite', 'ergo', 'designbooth'];

    /** @var array<string,mixed> */
    private readonly array $settings;

    /** @param array<string,mixed> $settings */
    public function __construct(
        private readonly ConnectionInterface $database,
        private readonly LegacyMarketingStore $store,
        private readonly string $actorId,
        array $settings,
    ) {
        $settings['company'] ??= $settings['test_company'] ?? null;
        $settings['phone_number_id'] ??= $settings['test_phone_number_id'] ?? null;
        $this->settings = $settings;
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function perform(string $action, array $input): array
    {
        return match ($action) {
            'metaTemplates' => $this->synchronizeTemplates(),
            'internalTest' => $this->sendInternal((string) ($input['id'] ?? ''), (string) ($input['phone'] ?? ''), ($input['explicit'] ?? false) === true),
            default => throw new MarketingAccessException('Unknown Meta Marketing action.', 404),
        };
    }

    /** @return array<string,mixed> */
    public function status(): array
    {
        $this->store->requireOwner();
        $configured = $this->configured();
        $health = json_decode((string) $this->database->table('mkt_state')->where('key', 'meta-webhook-last-receipt')->value('value'), true);

        return [
            'configured' => $configured,
            'company' => $configured ? $this->settings['company'] : null,
            'recipients' => $configured ? $this->targets() : [],
            'attempts' => (int) ($this->database->table('mkt_state')->where('key', 'meta-test-attempts')->value('value') ?? 0),
            'limit' => 3,
            'productionEnabled' => false,
            'webhookConfigured' => (bool) ($this->settings['app_secret'] ?? null) && (bool) ($this->settings['webhook_verify_token'] ?? null),
            'webhookHealth' => $health,
            'transport' => 'Meta Cloud API test only',
        ];
    }

    /** @return array<string,mixed> */
    private function synchronizeTemplates(): array
    {
        $this->store->requireOwner();
        $this->requireConfigured();
        $templates = [];
        $after = '';
        for ($page = 0; $page < 10; $page++) {
            $query = ['fields' => 'id,name,language,status,category,components', 'limit' => '100'];
            if ($after !== '') {
                $query['after'] = $after;
            }
            $response = Http::acceptJson()->withToken($this->settings['access_token'])->timeout(15)
                ->withOptions(['allow_redirects' => false])
                ->get($this->url((string) $this->settings['waba_id'].'/message_templates'), $query);
            if (! $response->successful()) {
                throw new MarketingAccessException('Meta templates could not be synchronized. Check account permissions.', 409);
            }
            $body = $response->json();
            if (! is_array($body) || ! is_array($body['data'] ?? null)) {
                throw new MarketingAccessException('Meta returned an invalid template page.', 502);
            }
            array_push($templates, ...$body['data']);
            if (empty($body['paging']['next'])) {
                break;
            }
            $after = (string) ($body['paging']['cursors']['after'] ?? '');
            if ($after === '') {
                throw new MarketingAccessException('Meta template pagination was incomplete.', 409);
            }
            if ($page === 9) {
                throw new MarketingAccessException('Template synchronization exceeded its page limit.', 409);
            }
        }

        $company = (string) $this->settings['company'];
        $now = $this->timestamp();
        $this->database->transaction(function () use ($templates, $company, $now): void {
            $this->database->table('mkt_templates')->where('company', $company)->whereNotNull('meta_id')->update(['status' => 'STALE']);
            foreach ($templates as $template) {
                if (! is_array($template) || ! is_string($template['id'] ?? null) || $template['id'] === ''
                    || ! is_string($template['name'] ?? null) || $template['name'] === ''
                    || ! is_string($template['language'] ?? null) || $template['language'] === ''
                    || ! is_array($template['components'] ?? null)) {
                    continue;
                }
                $id = 'meta:'.$company.':'.$template['id'];
                $values = [
                    'company' => $company,
                    'name' => $template['name'],
                    'language' => $template['language'],
                    'category' => (string) ($template['category'] ?? ''),
                    'status' => (string) ($template['status'] ?? 'UNKNOWN'),
                    'components' => json_encode($template['components'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'meta_id' => $template['id'],
                    'synced_at' => $now,
                ];
                if ($this->database->table('mkt_templates')->where('id', $id)->exists()) {
                    $this->database->table('mkt_templates')->where('id', $id)->update($values);
                } else {
                    $this->database->table('mkt_templates')->insert(['id' => $id] + $values + ['created' => $now]);
                }
            }
            $this->audit('meta.templates_synced', $company, ['count' => count($templates)]);
        });

        return ['count' => count($templates)];
    }

    /** @return array<string,mixed> */
    private function sendInternal(string $campaignId, string $phoneInput, bool $explicit): array
    {
        $this->store->requireOwner();
        $this->requireConfigured();
        $phone = $this->store->normalizePhone($phoneInput) ?? '';
        $targets = $this->targets();
        if (! $explicit || $phone === '' || count($targets) > 3 || ! in_array($phone, $targets, true)) {
            throw new MarketingAccessException('Explicitly authorize one of up to three verified internal Meta test recipients.');
        }
        $preview = $this->store->campaignPreview($campaignId);
        $campaign = $preview['campaign'];
        $company = (string) $this->settings['company'];
        if ((string) $campaign->company !== $company) {
            throw new MarketingAccessException('This campaign does not use the configured test company.');
        }
        $template = $this->database->table('mkt_templates')->where('id', $campaign->template_id)->where('company', $company)
            ->where('status', 'APPROVED')->whereNotNull('synced_at')->first();
        if (! $template) {
            throw new MarketingAccessException('Synchronize and choose an approved Meta test template first.');
        }
        $components = json_decode((string) $template->components, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($components)) {
            throw new MarketingAccessException('The approved template data is invalid.', 409);
        }
        $bodyText = '';
        $header = null;
        foreach ($components as $component) {
            if (! is_array($component)) {
                continue;
            }
            if (($component['type'] ?? '') === 'BODY') {
                $bodyText = (string) ($component['text'] ?? '');
            } elseif (($component['type'] ?? '') === 'HEADER') {
                $header = $component;
            }
        }
        if ($bodyText !== (string) $campaign->body || preg_match('/\{\{\d+\}\}/', json_encode($components, JSON_THROW_ON_ERROR)) === 1) {
            throw new MarketingAccessException('Use the exact approved static template body. Parameterized templates require a reviewed parameter mapping.');
        }
        foreach ($components as $component) {
            if (is_array($component) && ($component['type'] ?? '') === 'BUTTONS') {
                throw new MarketingAccessException('Button templates require reviewed button parameters before test sending.');
            }
        }
        if ($header !== null && ! in_array($header['format'] ?? '', ['TEXT', 'IMAGE'], true)) {
            throw new MarketingAccessException('Only static body or image-header templates are supported for the initial test.');
        }
        if ($this->database->table('mkt_suppressions')->where('company', $company)->where('phone', $phone)->exists()) {
            throw new MarketingAccessException('This internal number has opted out. Document renewed consent before testing.');
        }
        $alreadyAttempted = fn () => $this->database->table('mkt_recipients')->where('campaign_id', $campaignId)->where('phone', $phone)
            ->whereIn('status', ['TestSending', 'TestAccepted', 'TestDelivered', 'TestRead', 'TestUnknown'])->exists();
        if ($alreadyAttempted()) {
            throw new MarketingAccessException('This internal recipient already has an accepted or uncertain attempt. Check its outcome before retrying.', 409);
        }

        $recipientId = (string) Str::uuid();
        $testHash = hash('sha256', json_encode([
            'company' => $company, 'template' => $campaign->template_id, 'body' => $campaign->body, 'media' => $campaign->media_id,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->database->transaction(function () use ($alreadyAttempted, $campaign, $phone, $recipientId, $testHash): void {
            if ($alreadyAttempted()) {
                throw new MarketingAccessException('A test is already in progress or accepted for this recipient.', 409);
            }
            $this->database->table('mkt_state')->insertOrIgnore(['key' => 'meta-test-attempts', 'value' => '0', 'updated' => $this->timestamp()]);
            $attempts = $this->database->table('mkt_state')->where('key', 'meta-test-attempts')->lockForUpdate()->value('value');
            if ((int) $attempts >= 3) {
                throw new MarketingAccessException('The three-attempt lifetime test limit has been reached.', 409);
            }
            $this->database->table('mkt_state')->where('key', 'meta-test-attempts')->update(['value' => (string) ((int) $attempts + 1), 'updated' => $this->timestamp()]);
            $this->database->table('mkt_recipients')->insert([
                'id' => $recipientId, 'campaign_id' => $campaign->id, 'contact_id' => 'internal-test', 'phone' => $phone,
                'status' => 'TestSending', 'wamid' => '', 'error' => '', 'attempts' => 1, 'updated' => $this->timestamp(),
            ]);
            $this->database->table('mkt_state')->insert(['key' => 'test:'.$recipientId, 'value' => $testHash, 'updated' => $this->timestamp()]);
            $this->audit('meta.internal_test_authorized', (string) $campaign->id, ['phone' => $phone, 'recipientId' => $recipientId, 'testHash' => $testHash]);
        });

        try {
            $messageComponents = [];
            if (($header['format'] ?? '') === 'IMAGE') {
                $media = $this->database->table('mkt_media')->where('id', $campaign->media_id)->first();
                if (! $media) {
                    throw new MarketingAccessException('Choose an image for this approved image template.');
                }
                $bytes = base64_decode((string) $media->data, true);
                if (! is_string($bytes) || ! in_array($media->mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                    throw new MarketingAccessException('The approved test image could not be verified.', 409);
                }
                $upload = Http::withToken($this->settings['access_token'])->timeout(15)->withOptions(['allow_redirects' => false])
                    ->attach('file', $bytes, (string) $media->name, ['Content-Type' => (string) $media->mime])
                    ->post($this->url((string) $this->settings['phone_number_id'].'/media'), ['messaging_product' => 'whatsapp']);
                if (! $upload->successful() || ! is_string($upload->json('id')) || $upload->json('id') === '') {
                    throw new MarketingAccessException('Meta test image upload failed.', 409);
                }
                $messageComponents[] = ['type' => 'header', 'parameters' => [['type' => 'image', 'image' => ['id' => $upload->json('id')]]]];
            }
            $payload = [
                'messaging_product' => 'whatsapp', 'to' => ltrim($phone, '+'), 'type' => 'template',
                'template' => ['name' => $template->name, 'language' => ['code' => $template->language]],
            ];
            if ($messageComponents !== []) {
                $payload['template']['components'] = $messageComponents;
            }
            $response = Http::acceptJson()->withToken($this->settings['access_token'])->timeout(20)
                ->withOptions(['allow_redirects' => false])->post($this->url((string) $this->settings['phone_number_id'].'/messages'), $payload);
            if (! $response->successful()) {
                $this->database->table('mkt_recipients')->where('id', $recipientId)->update([
                    'status' => 'TestFailed', 'error' => 'Meta rejected the test request (HTTP '.$response->status().')', 'updated' => $this->timestamp(),
                ]);

                throw new MarketingAccessException('Meta rejected the test request. See the report; no automatic retry was made.', 409);
            }
            $messageId = $response->json('messages.0.id');
            if (! is_string($messageId) || $messageId === '') {
                throw new MarketingAccessException('The test outcome is uncertain. Check Meta and webhook events before retrying.', 409);
            }
            $this->database->transaction(function () use ($campaign, $messageId, $recipientId): void {
                $this->database->table('mkt_recipients')->where('id', $recipientId)->update(['status' => 'TestAccepted', 'wamid' => $messageId, 'updated' => $this->timestamp()]);
                $this->audit('meta.internal_test_accepted', (string) $campaign->id, ['recipientId' => $recipientId]);
            });

            return ['accepted' => true, 'deliveryVerified' => false, 'recipientId' => $recipientId];
        } catch (Throwable $exception) {
            $this->database->table('mkt_recipients')->where('id', $recipientId)->where('status', 'TestSending')->update([
                'status' => 'TestUnknown', 'error' => 'Outcome uncertain; do not retry blindly', 'updated' => $this->timestamp(),
            ]);
            if ($exception instanceof MarketingAccessException) {
                throw $exception;
            }
            throw new MarketingAccessException('The test outcome is uncertain. Check Meta and webhook events before retrying.', 409);
        }
    }

    private function requireConfigured(): void
    {
        if (($this->settings['enabled'] ?? false) !== true || ! is_string($this->settings['access_token'] ?? null) || $this->settings['access_token'] === ''
            || ! is_string($this->settings['phone_number_id'] ?? null) || preg_match('/^\d+$/D', $this->settings['phone_number_id']) !== 1
            || ! is_string($this->settings['waba_id'] ?? null) || preg_match('/^\d+$/D', $this->settings['waba_id']) !== 1
            || ! is_string($this->settings['graph_version'] ?? null) || preg_match('/^v\d+\.\d+$/D', $this->settings['graph_version']) !== 1
            || ! in_array($this->settings['company'] ?? null, self::COMPANIES, true)) {
            throw new MarketingAccessException('The verified Meta test number is not configured. Sending is disabled.', 409);
        }
    }

    private function configured(): bool
    {
        try {
            $this->requireConfigured();

            return true;
        } catch (MarketingAccessException) {
            return false;
        }
    }

    /** @return list<string> */
    private function targets(): array
    {
        $targets = array_filter(array_map(fn (string $phone): ?string => $this->store->normalizePhone($phone), explode(',', (string) ($this->settings['recipients'] ?? ''))));

        return array_values(array_unique($targets));
    }

    private function url(string $path): string
    {
        return 'https://graph.facebook.com/'.$this->settings['graph_version'].'/'.$path;
    }

    /** @param array<string,mixed> $data */
    private function audit(string $action, string $entity, array $data): void
    {
        $this->database->table('mkt_audit')->insert([
            'id' => (string) Str::uuid(), 'action' => $action, 'entity' => $entity, 'actor' => $this->actorId,
            'data' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'created' => $this->timestamp(),
        ]);
    }

    private function timestamp(): string
    {
        return now()->utc()->toISOString();
    }
}
