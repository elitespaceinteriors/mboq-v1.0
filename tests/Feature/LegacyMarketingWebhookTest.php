<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class LegacyMarketingWebhookTest extends TestCase
{
    private array $originalDatabase;

    private array $originalServices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalDatabase = config('database');
        $this->originalServices = config('services');
        $testDatabase = getenv('MARKETING_WEBHOOK_TEST_DATABASE');
        $testConnection = getenv('MARKETING_WEBHOOK_TEST_CONNECTION');
        if (is_string($testDatabase) && $testDatabase !== '') {
            if (! str_ends_with($testDatabase, '_marketing_webhook_test') || ! in_array($testConnection, ['mysql', 'mariadb'], true)) {
                throw new \RuntimeException('Cross-engine webhook tests require a disposable *_marketing_webhook_test schema and mysql or mariadb driver.');
            }
            config(['database.connections.marketing' => array_replace(config("database.connections.{$testConnection}"), ['database' => $testDatabase])]);
        } else {
            config(['database.connections.marketing' => array_replace(config('database.connections.sqlite'), ['database' => ':memory:'])]);
        }
        DB::purge('marketing');
        DB::setDefaultConnection('marketing');
        if (is_string($testDatabase) && $testDatabase !== '') {
            $this->resetDisposableMarketingSchema();
        }
        $migration = require database_path('migrations/2026_12_03_000001_create_marketing_schema.php');
        $migration->up();
        DB::setDefaultConnection($this->originalDatabase['default']);
        config(['services.meta_marketing' => [
            'app_secret' => 'synthetic-app-secret',
            'webhook_verify_token' => 'synthetic-verify-token',
            'test_company' => 'elite',
            'test_phone_number_id' => '123456789',
        ]]);
    }

    protected function tearDown(): void
    {
        config(['database' => $this->originalDatabase, 'services' => $this->originalServices]);
        DB::setDefaultConnection($this->originalDatabase['default']);
        DB::purge('marketing');
        parent::tearDown();
    }

    public function test_meta_subscription_verification_uses_constant_time_token_comparison(): void
    {
        $this->get('/api/marketing/webhook?hub.mode=subscribe&hub.verify_token=synthetic-verify-token&hub.challenge=challenge-123')
            ->assertOk()->assertSeeText('challenge-123')->assertHeader('Cache-Control', 'no-store, private');

        $this->get('/api/marketing/webhook?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=challenge-123')
            ->assertForbidden();
    }

    public function test_signed_stop_webhook_suppresses_contact_and_duplicate_events_are_idempotent(): void
    {
        $db = DB::connection('marketing');
        $migration = require database_path('migrations/2026_12_03_000001_create_marketing_schema.php');
        DB::setDefaultConnection('marketing');
        $migration->up();
        DB::setDefaultConnection($this->originalDatabase['default']);

        $db->table('mkt_campaigns')->insert([
            'id' => 'campaign-test', 'company' => 'elite', 'name' => 'synthetic', 'relationship' => '',
            'template_id' => null, 'media_id' => null, 'body' => 'synthetic', 'state' => 'Approved',
            'scheduled_at' => null, 'audience_hash' => '', 'approved_hash' => '', 'approved_by' => null,
            'approved_at' => null, 'test_passed_at' => null, 'rate' => '', 'max_spend' => '',
            'created' => now()->toISOString(), 'updated' => now()->toISOString(), 'actor' => 'synthetic-owner',
        ]);
        $db->table('mkt_recipients')->insert([
            'id' => 'recipient-test', 'campaign_id' => 'campaign-test', 'contact_id' => 'synthetic-contact',
            'phone' => '+919876543210', 'status' => 'Scheduled', 'wamid' => '', 'error' => '', 'attempts' => 0,
            'updated' => now()->toISOString(),
        ]);

        $payload = json_encode(['entry' => [[
            'changes' => [[
                'value' => [
                    'metadata' => ['phone_number_id' => '123456789'],
                    'messages' => [['id' => 'wamid.synthetic.1', 'from' => '919876543210', 'type' => 'text', 'text' => ['body' => 'STOP']],
                    ],
                ],
            ]],
        ]]], JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $payload, 'synthetic-app-secret');

        $this->signedPost($payload, $signature)->assertOk()->assertJsonPath('stops', 1)->assertJsonPath('duplicates', 0);
        $this->signedPost($payload, $signature)->assertOk()->assertJsonPath('stops', 0)->assertJsonPath('duplicates', 1);

        $this->assertDatabaseHas('mkt_suppressions', ['company' => 'elite', 'phone' => '+919876543210'], 'marketing');
        $this->assertDatabaseHas('mkt_recipients', ['id' => 'recipient-test', 'status' => 'Suppressed'], 'marketing');
        $this->assertSame(1, $db->table('mkt_webhook_events')->count());
        $this->assertSame(1, $db->table('mkt_audit')->where('action', 'meta.stop')->count());
    }

    public function test_webhook_rejects_invalid_signature_and_over_limit_payload_without_writes(): void
    {
        $this->signedPost('{"entry":[]}', 'sha256='.str_repeat('0', 64))->assertForbidden();
        $this->call('POST', '/api/marketing/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json'], str_repeat('x', 1_000_001))
            ->assertStatus(413);

        $this->assertSame(0, DB::connection('marketing')->table('mkt_webhook_events')->count());
    }

    private function signedPost(string $payload, string $signature)
    {
        return $this->call('POST', '/api/marketing/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $payload);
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
