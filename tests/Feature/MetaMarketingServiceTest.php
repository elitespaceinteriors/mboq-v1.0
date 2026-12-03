<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MetaMarketingServiceTest extends TestCase
{
    private array $originalDatabase;

    private array $originalServices;

    private string $sessionId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalDatabase = config('database');
        $this->originalServices = config('services');
        $testDatabase = getenv('META_PROVIDER_TEST_DATABASE');
        $testConnection = getenv('META_PROVIDER_TEST_CONNECTION');
        if (is_string($testDatabase) && $testDatabase !== '') {
            if (! str_ends_with($testDatabase, '_meta_provider_test') || ! in_array($testConnection, ['mysql', 'mariadb'], true)) {
                throw new \RuntimeException('Cross-engine Meta provider tests require a disposable *_meta_provider_test schema and mysql or mariadb driver.');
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
        (require database_path('migrations/2026_12_03_000001_create_marketing_schema.php'))->up();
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
            ['key' => 'owner', 'value' => 'marketing-owner', 'updated' => now()->utc()->toISOString()],
            ['key' => 'revision', 'value' => '0', 'updated' => now()->utc()->toISOString()],
            ['key' => 'lease', 'value' => '0', 'updated' => now()->utc()->toISOString()],
        ]);
        config(['services.meta_marketing' => [
            'app_secret' => 'synthetic-meta-app-secret',
            'webhook_verify_token' => 'synthetic-meta-webhook-token',
            'enabled' => true,
            'access_token' => 'synthetic-meta-access-token',
            'test_company' => 'elite',
            'test_phone_number_id' => '123456789',
            'waba_id' => '987654321',
            'graph_version' => 'v23.0',
            'recipients' => '+14155550136',
        ]]);
    }

    protected function tearDown(): void
    {
        config(['database' => $this->originalDatabase, 'services' => $this->originalServices]);
        DB::setDefaultConnection($this->originalDatabase['default']);
        DB::purge('marketing');
        parent::tearDown();
    }

    public function test_meta_template_sync_paginates_and_marks_missing_provider_templates_stale(): void
    {
        $db = DB::connection('marketing');
        $db->table('mkt_templates')->insert([
            'id' => 'meta:elite:old-template', 'company' => 'elite', 'name' => 'Old', 'language' => 'en_US', 'category' => 'MARKETING',
            'status' => 'APPROVED', 'components' => '[]', 'meta_id' => 'old-template', 'synced_at' => '2026-12-01T00:00:00Z', 'created' => now()->toISOString(),
        ]);
        Http::fake([
            'https://graph.facebook.com/v23.0/987654321/message_templates*' => Http::sequence()
                ->push(['data' => [['id' => 'template-1', 'name' => 'welcome', 'language' => 'en_US', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Welcome']]]], 'paging' => ['next' => 'opaque', 'cursors' => ['after' => 'cursor-1']]])
                ->push(['data' => [['id' => 'template-2', 'name' => 'notice', 'language' => 'en', 'status' => 'PENDING', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Notice']]]]]),
        ]);

        $response = $this->asOwner()->withHeader('Origin', 'http://localhost:8000')
            ->postJson('/api/marketing', ['action' => 'metaTemplates']);
        $this->assertSame(200, $response->status(), $response->getContent());
        $response->assertJsonPath('count', 2);
        $this->assertDatabaseHas('mkt_templates', ['id' => 'meta:elite:template-1', 'status' => 'APPROVED', 'meta_id' => 'template-1'], 'marketing');
        $this->assertDatabaseHas('mkt_templates', ['id' => 'meta:elite:template-2', 'status' => 'PENDING'], 'marketing');
        $this->assertDatabaseHas('mkt_templates', ['id' => 'meta:elite:old-template', 'status' => 'STALE'], 'marketing');
        $this->assertDatabaseHas('mkt_audit', ['action' => 'meta.templates_synced', 'entity' => 'elite'], 'marketing');
        Http::assertSentCount(2);
        Http::assertSent(fn (HttpClientRequest $request): bool => str_contains($request->url(), 'after=cursor-1')
            && $request->hasHeader('Authorization', 'Bearer synthetic-meta-access-token'));
    }

    public function test_internal_test_send_is_allow_listed_audited_and_never_queued_for_production(): void
    {
        $this->createCampaignAndTemplate();
        Http::fake(['https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.synthetic.test.1']]])]);

        $response = $this->asOwner()->withHeader('Origin', 'http://localhost:8000')->postJson('/api/marketing', [
            'action' => 'internalTest', 'id' => 'campaign-test', 'phone' => '+1 (415) 555-0136', 'explicit' => true,
        ]);
        $this->assertSame(200, $response->status(), $response->getContent());
        $response->assertJsonPath('accepted', true)->assertJsonPath('deliveryVerified', false);
        $recipientId = $response->json('recipientId');
        $this->assertDatabaseHas('mkt_recipients', ['id' => $recipientId, 'campaign_id' => 'campaign-test', 'phone' => '+14155550136', 'status' => 'TestAccepted'], 'marketing');
        $this->assertDatabaseHas('mkt_state', ['key' => 'meta-test-attempts', 'value' => '1'], 'marketing');
        $this->assertDatabaseHas('mkt_audit', ['action' => 'meta.internal_test_authorized', 'entity' => 'campaign-test'], 'marketing');
        $this->assertDatabaseHas('mkt_audit', ['action' => 'meta.internal_test_accepted', 'entity' => 'campaign-test'], 'marketing');
        $this->assertSame(0, DB::connection('marketing')->table('mkt_campaigns')->where('state', 'Queued')->count());
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpClientRequest $request): bool => str_ends_with($request->url(), '/v23.0/123456789/messages')
            && $request->hasHeader('Authorization', 'Bearer synthetic-meta-access-token')
            && $request['to'] === '14155550136');

        $this->asOwner()->withHeader('Origin', 'http://localhost:8000')->postJson('/api/marketing', [
            'action' => 'internalTest', 'id' => 'campaign-test', 'phone' => '+14155550136', 'explicit' => true,
        ])->assertStatus(409);
        Http::assertSentCount(1);
    }

    public function test_meta_test_send_rejects_unlisted_or_unconfirmed_recipients_without_network_calls(): void
    {
        $this->createCampaignAndTemplate();
        Http::fake();
        $this->asOwner()->withHeader('Origin', 'http://localhost:8000')->postJson('/api/marketing', [
            'action' => 'internalTest', 'id' => 'campaign-test', 'phone' => '+14155550137', 'explicit' => true,
        ])->assertStatus(400);
        $this->asOwner()->withHeader('Origin', 'http://localhost:8000')->postJson('/api/marketing', [
            'action' => 'internalTest', 'id' => 'campaign-test', 'phone' => '+14155550136', 'explicit' => false,
        ])->assertStatus(400);
        $this->assertSame(0, DB::connection('marketing')->table('mkt_recipients')->count());
        Http::assertNothingSent();
    }

    public function test_meta_test_send_disabled_without_explicit_test_configuration(): void
    {
        $this->createCampaignAndTemplate();
        config(['services.meta_marketing.enabled' => false]);
        Http::fake();
        $this->asOwner()->withHeader('Origin', 'http://localhost:8000')->postJson('/api/marketing', [
            'action' => 'internalTest', 'id' => 'campaign-test', 'phone' => '+14155550136', 'explicit' => true,
        ])->assertStatus(409);
        Http::assertNothingSent();
    }

    private function createCampaignAndTemplate(): void
    {
        $db = DB::connection('marketing');
        $db->table('mkt_templates')->insert([
            'id' => 'meta:elite:template-test', 'company' => 'elite', 'name' => 'welcome', 'language' => 'en_US', 'category' => 'UTILITY',
            'status' => 'APPROVED', 'components' => json_encode([['type' => 'BODY', 'text' => 'Welcome to Elite']], JSON_THROW_ON_ERROR),
            'meta_id' => 'template-test', 'synced_at' => now()->toISOString(), 'created' => now()->toISOString(),
        ]);
        $db->table('mkt_campaigns')->insert([
            'id' => 'campaign-test', 'company' => 'elite', 'name' => 'Internal test', 'relationship' => '',
            'template_id' => 'meta:elite:template-test', 'media_id' => null, 'body' => 'Welcome to Elite', 'state' => 'Approved',
            'scheduled_at' => null, 'audience_hash' => '', 'approved_hash' => '', 'approved_by' => 'marketing-owner', 'approved_at' => now()->toISOString(),
            'test_passed_at' => null, 'rate' => '', 'max_spend' => '', 'created' => now()->toISOString(), 'updated' => now()->toISOString(), 'actor' => 'marketing-owner',
        ]);
    }

    private function asOwner(): self
    {
        return $this->withCredentials()->withUnencryptedCookie('hub_session', $this->sessionId);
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
}
