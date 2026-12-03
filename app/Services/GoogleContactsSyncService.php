<?php

namespace App\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

final class GoogleContactsSyncService
{
    private const SCOPE = 'https://www.googleapis.com/auth/contacts.readonly';

    public function __construct(
        private readonly ConnectionInterface $database,
        private readonly string $actorId,
        private readonly GoogleMarketingCredentialCipher $cipher,
    ) {}

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function perform(string $action, array $input): array
    {
        return match ($action) {
            'syncStart' => $this->start((string) ($input['id'] ?? '')),
            'syncStep' => $this->step((string) ($input['id'] ?? '')),
            'syncAccept' => $this->accept((string) ($input['id'] ?? '')),
            'syncRunner' => $this->runnerStatus(),
            'daily' => $this->daily((string) ($input['id'] ?? ''), ($input['enabled'] ?? false) === true),
            'disconnect' => ($input['confirmed'] ?? false) === true
                ? $this->disconnect((string) ($input['id'] ?? ''))
                : throw new MarketingAccessException('Confirm account disconnect.'),
            default => throw new MarketingAccessException('Unknown Google Contacts action.', 404),
        };
    }

    /** @return array<string,mixed> */
    public function runScheduled(int $pageLimit = 4): array
    {
        $this->requireOwner();
        if ($pageLimit < 1 || $pageLimit > 4) {
            throw new MarketingAccessException('Fetch between one and four contact pages per run.');
        }
        $configured = $this->configured();
        if (! $configured) {
            $result = $this->runnerStatus() + ['last' => ['state' => 'google_not_configured'], 'pagesFetched' => 0];
            $this->database->table('mkt_state')->updateOrInsert(['key' => 'google-runner-last-run'], ['value' => json_encode($result + ['checkedAt' => $this->timestamp()], JSON_THROW_ON_ERROR), 'updated' => $this->timestamp()]);

            return $result;
        }
        $accounts = $this->database->table('mkt_accounts')->where('kind', 'google')->where('owner', $this->actorId)
            ->where('daily_enabled', 1)->whereIn('status', ['Connected', 'Active'])->where('credentials', '!=', '')
            ->where(fn ($query) => $query->whereNull('next_sync')->orWhere('next_sync', '<=', $this->timestamp()))
            ->orderBy('next_sync')->limit(5)->get(['id']);
        foreach ($accounts as $account) {
            $pending = $this->database->table('mkt_jobs')->where('kind', 'google-sync')->where('entity', $account->id)
                ->whereIn('status', ['Queued', 'Paging', 'Retry', 'Review'])->exists();
            if (! $pending) {
                $this->start((string) $account->id);
            }
        }
        $processed = 0;
        $last = ['state' => 'idle_or_waiting_for_review', 'status' => null];
        while ($processed < $pageLimit) {
            $job = $this->database->table('mkt_jobs as j')->join('mkt_accounts as a', 'a.id', '=', 'j.entity')
                ->where('j.kind', 'google-sync')->whereIn('j.status', ['Queued', 'Paging', 'Retry'])
                ->where('j.next_run', '<=', $this->timestamp())->where('a.owner', $this->actorId)
                ->where('a.daily_enabled', 1)->where('a.credentials', '!=', '')->orderBy('j.created')->value('j.id');
            if (! is_string($job)) {
                break;
            }
            $last = $this->step($job);
            $processed++;
            if (($last['status'] ?? '') === 'Retry') {
                break;
            }
        }
        $result = $this->runnerStatus() + ['last' => $last, 'pagesFetched' => $processed];
        $record = json_encode($result + ['checkedAt' => $this->timestamp()], JSON_THROW_ON_ERROR);
        $this->database->table('mkt_state')->updateOrInsert(['key' => 'google-runner-last-run'], ['value' => $record, 'updated' => $this->timestamp()]);

        return $result;
    }

    /** @return array<string,mixed> */
    public function runnerStatus(): array
    {
        $this->requireOwner();
        $accounts = $this->database->table('mkt_accounts')->where('owner', $this->actorId)->where('kind', 'google')->get(['status', 'daily_enabled']);

        return [
            'scheduleConfigured' => (bool) config('services.google_contacts.schedule_id'),
            'scheduleTime' => '01:00 Asia/Kolkata',
            'enabledAccounts' => $accounts->filter(static fn (object $a): bool => (bool) $a->daily_enabled)->count(),
            'connectedAccounts' => $accounts->filter(static fn (object $a): bool => in_array($a->status, ['Connected', 'Active'], true))->count(),
            'reviewJobs' => (int) $this->database->table('mkt_jobs')->where('kind', 'google-sync')->where('status', 'Review')->count(),
            'lastRun' => json_decode((string) $this->database->table('mkt_state')->where('key', 'google-runner-last-run')->value('value'), true),
            'reviewRequired' => true,
            'sendingEnabled' => false,
        ];
    }

    /** @return array<string,mixed> */
    private function start(string $accountId): array
    {
        $this->requireOwner();
        $account = $this->ownedAccount($accountId);
        if (! in_array($account->status, ['Connected', 'Active'], true) || $account->credentials === '') {
            throw new MarketingAccessException('Reconnect this Google account first.', 409);
        }
        $existing = $this->database->table('mkt_jobs')->where('kind', 'google-sync')->where('entity', $accountId)
            ->whereIn('status', ['Queued', 'Paging', 'Retry', 'Review'])->orderByDesc('created')->first(['id', 'status']);
        if ($existing) {
            return ['id' => (string) $existing->id, 'status' => (string) $existing->status];
        }
        $payload = json_encode(['pageToken' => '', 'syncToken' => (string) $account->sync_token, 'people' => [], 'full' => (string) $account->sync_token === ''], JSON_THROW_ON_ERROR);
        $id = (string) Str::uuid();
        $now = $this->timestamp();
        $this->database->transaction(function () use ($id, $account, $accountId, $payload, $now): void {
            $this->database->table('mkt_jobs')->insert([
                'id' => $id, 'kind' => 'google-sync', 'entity' => $accountId, 'status' => 'Queued', 'payload' => $payload,
                'cursor' => '0', 'attempts' => 0, 'next_run' => $now, 'locked_until' => null, 'last_error' => '', 'created' => $now, 'updated' => $now,
            ]);
            $this->audit('google.sync_started', $accountId, ['jobId' => $id, 'incremental' => (string) $account->sync_token !== '']);
        });

        return ['id' => $id, 'status' => 'Queued'];
    }

    /** @return array<string,mixed> */
    private function step(string $jobId): array
    {
        $this->requireOwner();
        $job = $this->database->table('mkt_jobs')->where('id', $jobId)->where('kind', 'google-sync')->first();
        if (! $job) {
            throw new MarketingAccessException('Sync job not found.', 404);
        }
        if (in_array($job->status, ['Review', 'Complete', 'Cancelled'], true)) {
            return ['id' => $jobId, 'status' => $job->status];
        }
        if ($job->next_run > $this->timestamp()) {
            return ['id' => $jobId, 'status' => $job->status, 'nextRun' => $job->next_run];
        }
        $locked = $this->database->table('mkt_jobs')->where('id', $jobId)
            ->where(fn ($query) => $query->whereNull('locked_until')->orWhere('locked_until', '<', $this->timestamp()))
            ->update(['locked_until' => now()->utc()->addSeconds(45)->toISOString()]);
        if ($locked !== 1) {
            throw new MarketingAccessException('This sync page is already being processed.', 409);
        }
        $phase = 'load saved page';
        try {
            $account = $this->ownedAccount((string) $job->entity);
            $payload = json_decode((string) $job->payload, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($payload) || ! is_array($payload['people'] ?? null)) {
                throw new MarketingAccessException('Saved sync page is invalid.', 500);
            }
            $accessToken = $this->accessToken($account);
            $phase = 'fetch Google page';
            $query = [
                'pageSize' => '500', 'personFields' => 'names,emailAddresses,phoneNumbers,organizations,biographies,memberships,metadata',
                'requestSyncToken' => 'true', 'sources' => 'READ_SOURCE_TYPE_CONTACT',
            ];
            if ($payload['syncToken'] !== '') {
                $query['syncToken'] = $payload['syncToken'];
            }
            if ($payload['pageToken'] !== '') {
                $query['pageToken'] = $payload['pageToken'];
            }
            $response = Http::acceptJson()->withToken($accessToken)->timeout(20)->withOptions(['allow_redirects' => false])
                ->get('https://people.googleapis.com/v1/people/me/connections', $query);
            if ($response->status() === 410) {
                $this->database->transaction(function () use ($account, $jobId): void {
                    $this->database->table('mkt_accounts')->where('id', $account->id)->update(['sync_token' => '', 'last_error' => 'Sync token expired; full reconciliation required']);
                    $this->database->table('mkt_jobs')->where('id', $jobId)->update([
                        'payload' => json_encode(['pageToken' => '', 'syncToken' => '', 'people' => [], 'full' => true], JSON_THROW_ON_ERROR),
                        'status' => 'Queued', 'cursor' => '0', 'updated' => $this->timestamp(),
                    ]);
                });

                return ['id' => $jobId, 'status' => 'Queued', 'message' => 'Expired sync token: rebuilding a full review.'];
            }
            if ($response->status() === 429 || $response->serverError()) {
                throw new MarketingAccessException('Google quota or temporary service limit. Retry scheduled.', 503);
            }
            if (! $response->successful()) {
                throw new MarketingAccessException('Google sync failed. Check account authorization and API configuration.', 409);
            }
            $body = $response->json();
            if (! is_array($body) || ! is_array($body['connections'] ?? [])) {
                throw new MarketingAccessException('Google returned an invalid contact page.', 502);
            }
            array_push($payload['people'], ...$body['connections']);
            if (count($payload['people']) > 10_000) {
                throw new MarketingAccessException('This account exceeds the current 10,000-contact review limit.', 409);
            }
            $payload['pageToken'] = (string) ($body['nextPageToken'] ?? '');
            $payload['nextSyncToken'] = (string) ($body['nextSyncToken'] ?? '');
            $status = 'Paging';
            $importId = '';
            $emptyFull = false;
            if ($payload['pageToken'] === '') {
                if ($payload['people'] !== []) {
                    $phase = 'stage contact preview';
                    $identity = new LegacyMarketingStore($this->database, $this->actorId);
                    $import = $identity->previewGoogleContacts((string) $account->id, $payload['people'], ! empty($payload['full']) ? 'snapshot' : 'incremental');
                    $importId = (string) $import['id'];
                    $status = 'Review';
                } elseif (! empty($payload['full'])) {
                    $status = 'Review';
                    $emptyFull = true;
                } else {
                    $status = 'Complete';
                    $this->database->table('mkt_accounts')->where('id', $account->id)->update([
                        'sync_token' => $payload['nextSyncToken'], 'last_sync' => $this->timestamp(), 'last_error' => '', 'next_sync' => $this->nextDaily(),
                    ]);
                }
            }
            $payload['importId'] = $importId;
            $payload['emptyFull'] = $emptyFull;
            $this->database->table('mkt_jobs')->where('id', $jobId)->update([
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'status' => $status, 'cursor' => (string) count($payload['people']),
                'attempts' => 0, 'last_error' => '', 'updated' => $this->timestamp(),
            ]);

            return ['id' => $jobId, 'status' => $status, 'count' => count($payload['people']), 'importId' => $importId, 'emptyFull' => $emptyFull];
        } catch (Throwable $exception) {
            $retryable = ($exception instanceof MarketingAccessException && $exception->status === 503)
                || $exception instanceof ConnectionException
                || $exception instanceof RequestException;
            $attempts = (int) $job->attempts + 1;
            $nextRun = now()->utc()->addSeconds(min(3600, 30 * (2 ** min($attempts, 7))));
            $status = $retryable && $attempts < 8 ? 'Retry' : 'Failed';
            $message = $exception instanceof MarketingAccessException ? $exception->getMessage() : 'Google sync interrupted during '.$phase.'; check backend diagnostics.';
            $this->database->table('mkt_jobs')->where('id', $jobId)->update([
                'status' => $status, 'attempts' => $attempts, 'next_run' => $nextRun->toISOString(), 'last_error' => mb_substr($message, 0, 300), 'updated' => $this->timestamp(),
            ]);
            if ($status === 'Failed' || ! $retryable) {
                throw $exception;
            }

            return ['id' => $jobId, 'status' => $status, 'nextRun' => $nextRun->toISOString()];
        } finally {
            $this->database->table('mkt_jobs')->where('id', $jobId)->update(['locked_until' => null]);
        }
    }

    /** @return array<string,mixed> */
    private function accept(string $jobId): array
    {
        $this->requireOwner();

        return $this->database->transaction(function () use ($jobId): array {
            $job = $this->database->table('mkt_jobs')->where('id', $jobId)->where('kind', 'google-sync')->where('status', 'Review')->lockForUpdate()->first();
            if (! $job) {
                throw new MarketingAccessException('Sync is not ready for review.', 409);
            }
            $payload = json_decode((string) $job->payload, true, flags: JSON_THROW_ON_ERROR);
            if (! empty($payload['emptyFull'])) {
                throw new MarketingAccessException('Google returned an empty full snapshot. Reconcile source removals manually; nothing was removed.', 409);
            }
            $importStatus = $this->database->table('mkt_imports')->where('id', $payload['importId'] ?? '')->value('status');
            if ($importStatus !== 'Applied') {
                throw new MarketingAccessException('Review and apply the sync import before accepting its token.', 409);
            }
            $this->database->table('mkt_accounts')->where('id', $job->entity)->where('owner', $this->actorId)->update([
                'sync_token' => (string) ($payload['nextSyncToken'] ?? ''), 'last_sync' => $this->timestamp(), 'last_error' => '', 'next_sync' => $this->nextDaily(),
            ]);
            $this->database->table('mkt_jobs')->where('id', $jobId)->update(['status' => 'Complete', 'updated' => $this->timestamp()]);
            $this->audit('google.sync_complete', (string) $job->entity, ['jobId' => $jobId]);

            return ['complete' => true];
        });
    }

    /** @return array<string,mixed> */
    private function daily(string $accountId, bool $enabled): array
    {
        $this->requireOwner();
        $this->ownedAccount($accountId);
        $this->database->table('mkt_accounts')->where('id', $accountId)->where('owner', $this->actorId)->where('kind', 'google')->update([
            'daily_enabled' => (int) $enabled, 'next_sync' => $enabled ? $this->nextDaily() : null, 'updated' => $this->timestamp(),
        ]);

        return ['saved' => true, 'scheduler' => config('services.google_contacts.schedule_id') ? 'Hosted daily fetch enabled for opted-in source accounts; changes require review.' : 'Preference saved; hosted schedule is not registered yet.'];
    }

    /** @return array<string,mixed> */
    private function disconnect(string $accountId): array
    {
        $this->requireOwner();
        $this->ownedAccount($accountId);
        $this->database->transaction(function () use ($accountId): void {
            $this->database->table('mkt_accounts')->where('id', $accountId)->where('owner', $this->actorId)->update([
                'credentials' => '', 'sync_token' => '', 'daily_enabled' => 0, 'status' => 'Disconnected', 'updated' => $this->timestamp(),
            ]);
            $this->database->table('mkt_jobs')->where('entity', $accountId)->where('kind', 'google-sync')->where('status', '!=', 'Complete')->update(['status' => 'Cancelled', 'updated' => $this->timestamp()]);
            $this->audit('google.disconnected', $accountId, ['sourceRecordsPreserved' => true]);
        });

        return ['disconnected' => true];
    }

    private function accessToken(object $account): string
    {
        $settings = $this->settings();
        try {
            $credentials = $this->cipher->decrypt((string) $account->credentials, $settings['encryption_key']);
        } catch (Throwable) {
            throw new MarketingAccessException('Saved Google credentials cannot be decrypted. Reconnect the account.', 503);
        }
        if (($credentials['expires_at'] ?? 0) > (int) (microtime(true) * 1000) + 60_000 && is_string($credentials['access_token'] ?? null)) {
            return $credentials['access_token'];
        }
        if (! is_string($credentials['refresh_token'] ?? null) || $credentials['refresh_token'] === '') {
            throw new MarketingAccessException('Reconnect this Google account first.', 409);
        }
        $response = Http::asForm()->acceptJson()->timeout(15)->withOptions(['allow_redirects' => false])->post('https://oauth2.googleapis.com/token', [
            'client_id' => $settings['client_id'], 'client_secret' => $settings['client_secret'], 'grant_type' => 'refresh_token', 'refresh_token' => $credentials['refresh_token'],
        ]);
        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            throw new MarketingAccessException('Google authorization expired. Reconnect this account.', 409);
        }
        $credentials['access_token'] = $response->json('access_token');
        $credentials['expires_at'] = (int) (microtime(true) * 1000) + ((int) $response->json('expires_in', 3600) * 1000);
        $this->database->table('mkt_accounts')->where('id', $account->id)->update(['credentials' => $this->cipher->encrypt($credentials, $settings['encryption_key'])]);

        return $credentials['access_token'];
    }

    /** @return array{client_id:string,client_secret:string,encryption_key:string} */
    private function settings(): array
    {
        $settings = config('services.google_contacts', []);
        foreach (['client_id', 'client_secret', 'encryption_key'] as $key) {
            if (! is_string($settings[$key] ?? null) || trim($settings[$key]) === '') {
                throw new MarketingAccessException('Google Contacts is not configured.', 409);
            }
        }
        if (preg_match('/^[a-f0-9]{64}$/iD', $settings['encryption_key']) !== 1) {
            throw new MarketingAccessException('Marketing encryption key is invalid.', 503);
        }

        return $settings;
    }

    private function configured(): bool
    {
        $settings = config('services.google_contacts', []);

        return is_array($settings)
            && is_string($settings['client_id'] ?? null) && $settings['client_id'] !== ''
            && is_string($settings['client_secret'] ?? null) && $settings['client_secret'] !== ''
            && is_string($settings['encryption_key'] ?? null) && preg_match('/^[a-f0-9]{64}$/iD', $settings['encryption_key']) === 1;
    }

    private function ownedAccount(string $id): object
    {
        $account = $this->database->table('mkt_accounts')->where('id', $id)->where('owner', $this->actorId)->where('kind', 'google')->first();
        if (! $account) {
            throw new MarketingAccessException('Google source account not found.', 404);
        }

        return $account;
    }

    private function requireOwner(): void
    {
        if ((string) $this->database->table('mkt_state')->where('key', 'owner')->value('value') !== $this->actorId) {
            throw new MarketingAccessException('Only the Marketing owner can run Google Contacts sync.', 403);
        }
    }

    /** @param array<string,mixed> $data */
    private function audit(string $action, string $entity, array $data): void
    {
        $this->database->table('mkt_audit')->insert(['id' => (string) Str::uuid(), 'action' => $action, 'entity' => $entity, 'actor' => $this->actorId, 'data' => json_encode($data, JSON_THROW_ON_ERROR), 'created' => $this->timestamp()]);
    }

    private function nextDaily(): string
    {
        $now = now('Asia/Kolkata');
        $next = $now->copy()->setTime(1, 0);
        if ($next->lessThanOrEqualTo($now)) {
            $next->addDay();
        }

        return $next->utc()->toISOString();
    }

    private function timestamp(): string
    {
        return now()->utc()->toISOString();
    }
}
