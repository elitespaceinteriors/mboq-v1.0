<?php

namespace Tests\Unit;

use App\Services\LegacySourceImportPlanService;
use RuntimeException;
use Tests\TestCase;

final class LegacySourceImportPlanServiceTest extends TestCase
{
    private string $planPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->planPath = storage_path('framework/testing/source-import-plan-fixture.json');
    }

    protected function tearDown(): void
    {
        if (is_file($this->planPath)) {
            unlink($this->planPath);
        }

        parent::tearDown();
    }

    public function test_loads_a_private_plan_when_file_and_plan_pins_match(): void
    {
        $payload = $this->payload();
        $contents = json_encode($payload, JSON_THROW_ON_ERROR);
        file_put_contents($this->planPath, $contents);
        config([
            'hub.source_import.plan_path' => $this->planPath,
            'hub.source_import.plan_file_sha256' => hash('sha256', $contents),
            'hub.source_import.plan_sha256' => $payload['sourcePlan']['plan_sha256'],
            'hub.source_import.supplement_sha256' => $payload['supplementPlan']['plan_sha256'],
        ]);

        $loaded = app(LegacySourceImportPlanService::class)->load();

        $this->assertSame('TEST-BATCH', $loaded['sourcePlan']['batch_id']);
        $this->assertSame(1, count($loaded['sourcePlan']['sources']));
        $this->assertSame(1, count($loaded['sourcePlan']['groups']));
        $this->assertSame(1, count($loaded['supplementPlan']['groups']));
    }

    public function test_rejects_a_plan_file_that_does_not_match_its_file_digest(): void
    {
        $contents = json_encode($this->payload(), JSON_THROW_ON_ERROR);
        file_put_contents($this->planPath, $contents);
        config([
            'hub.source_import.plan_path' => $this->planPath,
            'hub.source_import.plan_file_sha256' => str_repeat('0', 64),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('integrity check');
        app(LegacySourceImportPlanService::class)->load();
    }

    private function payload(): array
    {
        $planHash = str_repeat('a', 64);
        $supplementHash = str_repeat('b', 64);

        return [
            'sourcePlan' => [
                'batch_id' => 'TEST-BATCH', 'plan_sha256' => $planHash,
                'sources' => [['id' => 'SRC-1']], 'groups' => [['id' => 'GROUP-1']],
            ],
            'supplementPlan' => [
                'parent_batch_id' => 'TEST-BATCH', 'parent_plan_sha256' => $planHash,
                'plan_sha256' => $supplementHash, 'groups' => [['id' => 'SUPPLEMENT-1']], 'evidence' => [],
            ],
        ];
    }
}
