<?php

namespace Tests\Feature;

use App\Services\GoogleMarketingCredentialCipher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class GoogleContactsOAuthTest extends TestCase
{
    private array $originalDatabase;

    private array $originalServices;

    private string $sessionId;

    private string $encryptionKey = 'a'.'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalDatabase = config('database');
        $this->originalServices = config('services');
        $testDatabase = getenv('GOOGLE_CONTACTS_TEST_DATABASE');
        $testConnection = getenv('GOOGLE_CONTACTS_TEST_CONNECTION');
        if (is_string($testDatabase) && $testDatabase !== '') {
            if (! str_ends_with($testDatabase, '_google_contacts_test') || ! in_array($testConnection, ['mysql', 'mariadb'], true)) {
                throw new \RuntimeException('Cross-engine Google Contacts tests require a disposable *_google_contacts_test schema and mysql or mariadb driver.');
            }
            config(['database.connections.marketing' => array_replace(config("database.connections.{$testConnection}"), ['database' => $testDatabase])]);
        } else {
            config(['database.connections.marketing' => array_replace(config('database.connections.sqlite'), ['database' => ':memory:'])]);
        }
        DB::purge('marketing');

        $originalDefault = DB::getDefaultConnection();
        DB::setDefaultConnection('marketing');
        if (is_string($testDatabase) && $testDatabase !== '') {
            $this->resetDisposableMarketingSchema();
        }
        $migration = require database_path('migrations/2026_12_03_000001_create_marketing_schema.php');
        $migration->up();
        DB::setDefaultConnection($originalDefault);

        Schema::create('hub_sessions', function (Blueprint $table): void {
            $table->char('session_id', 43)->primary();
            $table->json('identity_json');
            $table->dateTime('expires_at', 6);
            $table->dateTime('created_at', 6);
        });
        $this->sessionId = Str::random(43);
        DB::table('hub_sessions')->insert([
            'session_id' => $this->sessionId,
            'identity_json' => json_encode(['id' => 'marketing-owner', 'email' => 'owner@example.invalid', 'role' => 'admin', 'tenantId' => 'tenant'], JSON_THROW_ON_ERROR),
            'expires_at' => now()->addHour(),
            'created_at' => now(),
        ]);
        DB::connection('marketing')->table('mkt_state')->insert([
            'key' => 'owner', 'value' => 'marketing-owner', 'updated' => now()->utc()->toISOString(),
        ]);
        DB::connection('marketing')->table('mkt_state')->insert([
            ['key' => 'revision', 'value' => '0', 'updated' => now()->utc()->toISOString()],
            ['key' => 'lease', 'value' => '0', 'updated' => now()->utc()->toISOString()],
        ]);
        config(['services.google_contacts' => [
            'client_id' => 'synthetic-client.apps.googleusercontent.com',
            'client_secret' => 'synthetic-client-secret',
            'redirect_uri' => 'https://dashboard.example.test/api/marketing/google/callback',
            'encryption_key' => $this->encryptionKey,
        ]]);
    }

    protected function tearDown(): void
    {
        config(['database' => $this->originalDatabase, 'services' => $this->originalServices]);
        DB::setDefaultConnection($this->originalDatabase['default']);
        DB::purge('marketing');
        parent::tearDown();
    }

    public function test_oauth_start_is_owner_only_same_origin_pkce_and_read_only(): void
    {
        Http::fake();
        $response = $this->asOwner()->withHeader('Origin', 'http://localhost:8000')->postJson('/api/marketing/google/start');
        $this->assertSame(200, $response->status(), $response->getContent());
        $response->assertJsonStructure(['url'])->assertHeader('Cache-Control', 'no-store, private');

        parse_str((string) parse_url($response->json('url'), PHP_URL_QUERY), $query);
        $this->assertSame('S256', $query['code_challenge_method'] ?? null);
        $this->assertSame('consent select_account', $query['prompt'] ?? null);
        $this->assertSame('https://dashboard.example.test/api/marketing/google/callback', $query['redirect_uri'] ?? null);
        $this->assertSame(['openid', 'email', 'https://www.googleapis.com/auth/contacts.readonly'], explode(' ', (string) ($query['scope'] ?? '')));

        $row = DB::connection('marketing')->table('mkt_oauth_states')->where('id', hash('sha256', $query['state']))->first();
        $this->assertNotNull($row);
        $this->assertSame('marketing-owner', $row->actor);
        $this->assertGreaterThan(now()->toISOString(), $row->expires);
        $verifier = app(GoogleMarketingCredentialCipher::class)->decrypt($row->verifier, $this->encryptionKey)['value'];
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), $query['code_challenge']);
        Http::assertNothingSent();
    }

    public function test_callback_exchanges_pkce_code_verifies_identity_and_encrypts_refresh_credentials(): void
    {
        $state = bin2hex(random_bytes(32));
        $browserToken = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        DB::connection('marketing')->table('mkt_oauth_states')->insert([
            'id' => hash('sha256', $state),
            'actor' => 'marketing-owner',
            'browser_hash' => hash('sha256', $browserToken),
            'verifier' => app(GoogleMarketingCredentialCipher::class)->encrypt(['value' => $verifier], $this->encryptionKey),
            'expires' => now()->addMinutes(5)->utc()->toISOString(),
            'created' => now()->utc()->toISOString(),
        ]);
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'scope' => 'openid email https://www.googleapis.com/auth/contacts.readonly',
                'access_token' => 'synthetic-access-token',
                'refresh_token' => 'synthetic-refresh-token',
                'expires_in' => 3600,
            ]),
            'https://openidconnect.googleapis.com/v1/userinfo' => Http::response([
                'sub' => 'google-subject-123', 'email' => 'owner@example.invalid', 'email_verified' => true,
            ]),
        ]);

        $response = $this->asOwner()->withUnencryptedCookie('mkt_oauth', $browserToken)
            ->get('/api/marketing/google/callback?state='.$state.'&code=synthetic-auth-code');
        $response->assertStatus(303)->assertRedirect('/?marketing=Google%20Accounts');

        $account = DB::connection('marketing')->table('mkt_accounts')->where('google_id', 'google-subject-123')->first();
        $this->assertNotNull($account);
        $this->assertSame('Connected', $account->status);
        $this->assertStringNotContainsString('synthetic-refresh-token', $account->credentials);
        $credentials = app(GoogleMarketingCredentialCipher::class)->decrypt($account->credentials, $this->encryptionKey);
        $this->assertSame('synthetic-refresh-token', $credentials['refresh_token']);
        $this->assertSame('synthetic-access-token', $credentials['access_token']);
        $this->assertSame(0, DB::connection('marketing')->table('mkt_oauth_states')->count());
        $this->assertDatabaseHas('mkt_audit', ['action' => 'google.connected', 'entity' => $account->id], 'marketing');
        Http::assertSent(fn (HttpClientRequest $request): bool => $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['code_verifier'] === $verifier
            && $request['code'] === 'synthetic-auth-code');
        Http::assertSent(fn (HttpClientRequest $request): bool => $request->url() === 'https://openidconnect.googleapis.com/v1/userinfo'
            && $request->hasHeader('Authorization', 'Bearer synthetic-access-token'));
    }

    public function test_callback_rejects_wrong_browser_and_unverified_or_broad_scopes_without_provider_writes(): void
    {
        $state = bin2hex(random_bytes(32));
        $browserToken = bin2hex(random_bytes(32));
        $this->insertState($state, $browserToken);

        $this->asOwner()->withUnencryptedCookie('mkt_oauth', 'wrong-browser')
            ->get('/api/marketing/google/callback?state='.$state.'&code=synthetic-auth-code')
            ->assertForbidden();
        Http::assertNothingSent();

        $state = bin2hex(random_bytes(32));
        $browserToken = bin2hex(random_bytes(32));
        $this->insertState($state, $browserToken);
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'scope' => 'openid email https://www.googleapis.com/auth/contacts',
                'access_token' => 'synthetic-access-token', 'refresh_token' => 'synthetic-refresh-token', 'expires_in' => 3600,
            ]),
        ]);

        $this->asOwner()->withUnencryptedCookie('mkt_oauth', $browserToken)
            ->get('/api/marketing/google/callback?state='.$state.'&code=synthetic-auth-code')
            ->assertForbidden();
        $this->assertSame(0, DB::connection('marketing')->table('mkt_accounts')->where('kind', 'google')->count());
    }

    public function test_oauth_start_refuses_cross_origin_or_unconfigured_requests(): void
    {
        Http::fake();
        $this->asOwner()->withHeader('Origin', 'https://attacker.example.test')
            ->postJson('/api/marketing/google/start')->assertForbidden();
        config(['services.google_contacts.client_secret' => '']);
        $this->asOwner()->withHeader('Origin', 'http://localhost:8000')
            ->postJson('/api/marketing/google/start')->assertStatus(409);
        $this->assertSame(0, DB::connection('marketing')->table('mkt_oauth_states')->count());
        Http::assertNothingSent();
    }

    public function test_google_sync_stages_contacts_for_import_review_and_accepts_token_only_after_apply(): void
    {
        $db = DB::connection('marketing');
        $accountId = (string) Str::uuid();
        $db->table('mkt_accounts')->insert([
            'id' => $accountId, 'label' => 'owner@example.invalid', 'kind' => 'google', 'owner' => 'marketing-owner',
            'email' => 'owner@example.invalid', 'google_id' => 'google-sync-subject', 'status' => 'Connected',
            'credentials' => app(GoogleMarketingCredentialCipher::class)->encrypt([
                'access_token' => 'synthetic-access-token', 'refresh_token' => 'synthetic-refresh-token',
                'expires_at' => (int) (microtime(true) * 1000) + 3_600_000,
            ], $this->encryptionKey),
            'sync_token' => '', 'last_sync' => null, 'last_error' => '', 'daily_enabled' => 0, 'next_sync' => null,
            'created' => now()->utc()->toISOString(), 'updated' => now()->utc()->toISOString(),
        ]);
        Http::fake(['https://people.googleapis.com/*' => Http::response([
            'connections' => [[
                'resourceName' => 'people/c123',
                'names' => [['displayName' => 'Synthetic Person']],
                'phoneNumbers' => [['value' => '+1 415 555 0136', 'canonicalForm' => '+14155550136']],
                'emailAddresses' => [['value' => 'person@example.invalid']],
                'metadata' => ['deleted' => false],
            ]],
            'nextSyncToken' => 'synthetic-next-sync-token',
        ])]);

        $started = $this->asOwner()->withHeader('Origin', 'http://localhost:8000')
            ->postJson('/api/marketing', ['action' => 'syncStart', 'id' => $accountId])->assertOk();
        $jobId = $started->json('id');
        $this->assertSame('Queued', $started->json('status'));

        $page = $this->asOwner()->withHeader('Origin', 'http://localhost:8000')
            ->postJson('/api/marketing', ['action' => 'syncStep', 'id' => $jobId]);
        $this->assertSame(200, $page->status(), $page->getContent());
        $this->assertSame('Review', $page->json('status'));
        $this->assertSame(1, $page->json('count'));
        $this->assertNotEmpty($page->json('importId'));
        $this->assertSame('', $db->table('mkt_accounts')->where('id', $accountId)->value('sync_token'));
        $this->assertSame(0, $db->table('mkt_contacts')->count());

        $this->asOwner()->withHeader('Origin', 'http://localhost:8000')
            ->postJson('/api/marketing', ['action' => 'syncAccept', 'id' => $jobId])->assertStatus(409);
        $this->asOwner()->withHeader('Origin', 'http://localhost:8000')
            ->postJson('/api/marketing', ['action' => 'applyImport', 'id' => $page->json('importId')])
            ->assertOk()->assertJsonPath('done', true);
        $this->asOwner()->withHeader('Origin', 'http://localhost:8000')
            ->postJson('/api/marketing', ['action' => 'syncAccept', 'id' => $jobId])->assertOk()->assertJsonPath('complete', true);

        $this->assertSame('synthetic-next-sync-token', $db->table('mkt_accounts')->where('id', $accountId)->value('sync_token'));
        $this->assertDatabaseHas('mkt_contacts', ['name' => 'Synthetic Person'], 'marketing');
        $this->assertDatabaseHas('mkt_source_contacts', ['external_id' => 'people/c123', 'account_id' => $accountId], 'marketing');
        $this->assertDatabaseHas('mkt_jobs', ['id' => $jobId, 'status' => 'Complete'], 'marketing');
        Http::assertSent(function (HttpClientRequest $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_starts_with($request->url(), 'https://people.googleapis.com/v1/people/me/connections')
                && $request->hasHeader('Authorization', 'Bearer synthetic-access-token')
                && ($query['requestSyncToken'] ?? '') === 'true';
        });

        $this->asOwner()->withHeader('Origin', 'http://localhost:8000')
            ->postJson('/api/marketing', ['action' => 'disconnect', 'id' => $accountId])->assertStatus(400);
        $this->asOwner()->withHeader('Origin', 'http://localhost:8000')
            ->postJson('/api/marketing', ['action' => 'disconnect', 'id' => $accountId, 'confirmed' => true])
            ->assertOk()->assertJsonPath('disconnected', true);
        $this->assertSame('Disconnected', $db->table('mkt_accounts')->where('id', $accountId)->value('status'));
        $this->assertSame('Synthetic Person', $db->table('mkt_contacts')->where('name', 'Synthetic Person')->value('name'));
    }

    public function test_expired_google_sync_token_restarts_a_full_reconciliation_without_deleting_contacts(): void
    {
        $db = DB::connection('marketing');
        $accountId = (string) Str::uuid();
        $db->table('mkt_accounts')->insert([
            'id' => $accountId, 'label' => 'owner@example.invalid', 'kind' => 'google', 'owner' => 'marketing-owner',
            'email' => 'owner@example.invalid', 'google_id' => 'google-expired-subject', 'status' => 'Connected',
            'credentials' => app(GoogleMarketingCredentialCipher::class)->encrypt([
                'access_token' => 'synthetic-access-token', 'refresh_token' => 'synthetic-refresh-token',
                'expires_at' => (int) (microtime(true) * 1000) + 3_600_000,
            ], $this->encryptionKey),
            'sync_token' => 'expired-sync-token', 'last_sync' => null, 'last_error' => '', 'daily_enabled' => 0, 'next_sync' => null,
            'created' => now()->utc()->toISOString(), 'updated' => now()->utc()->toISOString(),
        ]);
        $db->table('mkt_contacts')->insert([
            'id' => 'preserved-contact', 'name' => 'Existing Person', 'name_key' => 'existing person', 'organization' => '', 'notes' => '',
            'classification' => 'Unassigned', 'status' => 'Active', 'first_imported' => now()->toISOString(), 'last_synced' => now()->toISOString(),
            'last_seen' => now()->toISOString(), 'updated' => now()->toISOString(),
        ]);
        Http::fake(['https://people.googleapis.com/*' => Http::response(['error' => ['status' => 'FAILED_PRECONDITION']], 410)]);

        $started = $this->asOwner()->withHeader('Origin', 'http://localhost:8000')
            ->postJson('/api/marketing', ['action' => 'syncStart', 'id' => $accountId])->assertOk();
        $this->asOwner()->withHeader('Origin', 'http://localhost:8000')
            ->postJson('/api/marketing', ['action' => 'syncStep', 'id' => $started->json('id')])->assertOk()->assertJsonPath('status', 'Queued');

        $job = $db->table('mkt_jobs')->where('id', $started->json('id'))->first();
        $payload = json_decode($job->payload, true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($payload['full']);
        $this->assertSame('', $db->table('mkt_accounts')->where('id', $accountId)->value('sync_token'));
        $this->assertSame('Existing Person', $db->table('mkt_contacts')->where('id', 'preserved-contact')->value('name'));
        Http::assertSent(fn (HttpClientRequest $request): bool => ! $request->hasHeader('Authorization', 'Bearer synthetic-refresh-token'));
    }

    public function test_protected_marketing_worker_rejects_missing_or_invalid_bearer_secret(): void
    {
        config(['services.google_contacts.job_secret' => str_repeat('s', 48)]);
        $this->postJson('/api/marketing/jobs')->assertUnauthorized();
        $this->withToken('wrong-worker-secret')->postJson('/api/marketing/jobs')->assertUnauthorized();
        $this->withToken(str_repeat('s', 48))->postJson('/api/marketing/jobs')->assertOk()->assertJsonPath('pagesFetched', 0);
        $this->asOwner()->getJson('/api/marketing?view=accounts')->assertOk()->assertJsonPath('runner.scheduleConfigured', false);
        $this->asOwner()->getJson('/api/marketing?view=settings')->assertOk()->assertJsonPath('syncRunner.reviewRequired', true);
        Http::assertNothingSent();
    }

    private function resetDisposableMarketingSchema(): void
    {
        $db = DB::connection('marketing');
        $contract = json_decode((string) file_get_contents(database_path('schema/marketing.json')), true, flags: JSON_THROW_ON_ERROR);
        $db->statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach (array_reverse($contract['tables']) as $table) {
                $db->getSchemaBuilder()->dropIfExists($table['name']);
            }
        } finally {
            $db->statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    private function insertState(string $state, string $browserToken): void
    {
        DB::connection('marketing')->table('mkt_oauth_states')->insert([
            'id' => hash('sha256', $state),
            'actor' => 'marketing-owner',
            'browser_hash' => hash('sha256', $browserToken),
            'verifier' => app(GoogleMarketingCredentialCipher::class)->encrypt(['value' => str_repeat('b', 64)], $this->encryptionKey),
            'expires' => now()->addMinutes(5)->utc()->toISOString(),
            'created' => now()->utc()->toISOString(),
        ]);
    }

    private function asOwner(): self
    {
        return $this->withCredentials()->withUnencryptedCookie('hub_session', $this->sessionId);
    }
}
