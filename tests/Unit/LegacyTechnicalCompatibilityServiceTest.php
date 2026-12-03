<?php

namespace Tests\Unit;

use App\Services\LegacyTechnicalCompatibilityService;
use Tests\TestCase;

final class LegacyTechnicalCompatibilityServiceTest extends TestCase
{
    public function test_multiplication_sign_matches_the_shipped_dimension_normalization(): void
    {
        $service = app(LegacyTechnicalCompatibilityService::class);

        $result = $service->compare(
            'Reception counter',
            'Providing and installing 1000×600 mm thick acrylic solid surface counter top',
            '',
            'Reception counter',
            'Supply and install 1000 x 600 mm thick acrylic solid surface counter top',
            '',
        );

        $this->assertTrue($result['compatible'], implode('; ', $result['reasons']));
    }

    public function test_analysis_uses_the_specification_for_normalized_text_and_keeps_operation_tokens(): void
    {
        $analysis = app(LegacyTechnicalCompatibilityService::class)->analyze(
            'Reception counter',
            'Supply and install 1000 x 600 mm acrylic solid surface counter top',
        );

        $this->assertSame('supply and install 1000 x 600 mm acrylic solid surface counter top', $analysis['normalized']);
        $this->assertSame(['install', 'supply'], $analysis['operations']);
    }

    public function test_measurement_context_uses_the_shipped_window_size(): void
    {
        $analysis = app(LegacyTechnicalCompatibilityService::class)->analyze(
            'Counter',
            '100 mm '.str_repeat('filler ', 7).'height',
        );

        $this->assertSame([], $analysis['measurements']['roles']);
    }

    public function test_working_conditions_only_match_when_the_shipped_condition_notes_match(): void
    {
        $service = app(LegacyTechnicalCompatibilityService::class);
        $title = 'Tile work';
        $specification = 'Providing and installing ceramic tile flooring with adhesive and grout';

        $sameConditions = $service->compare(
            $title, $specification, 'Power will be provided by client',
            $title, $specification, 'Power will be provided by client',
        );
        $differentConditions = $service->compare(
            $title, $specification, 'Power will be provided by client',
            $title, $specification, 'Power will be provided by contractor',
        );

        $this->assertTrue($sameConditions['compatible'], implode('; ', $sameConditions['reasons']));
        $this->assertFalse($differentConditions['compatible']);
        $this->assertContains('Quotation-wide working conditions differ', $differentConditions['reasons']);
    }

    public function test_unrecognized_covid_condition_wording_is_not_promoted_to_a_working_note(): void
    {
        $service = app(LegacyTechnicalCompatibilityService::class);
        $ordinary = $service->analyze('Tile work', 'Ceramic tile flooring');
        $nearMiss = $service->analyze('Tile work', 'Ceramic tile flooring', 'Any and all extra charges relate to other covid requirements');

        $this->assertSame($ordinary['working_notes'], $nearMiss['working_notes']);
    }
}
