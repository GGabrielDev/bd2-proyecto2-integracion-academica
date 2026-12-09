<?php

declare(strict_types=1);

namespace App\MockSources;

/**
 * Generates heterogeneous external payloads for ext_bienestar-v1.
 */
final class ExtBienestarProvider
{
    /**
     * @return array{source_version: string, items: list<array<string, mixed>>}
     */
    public function getGrants(bool $includeBroken = false): array
    {
        $items = [
            [
                'source_version' => 'ext_bienestar-v1',
                'citizen_id' => 'V-28456789',
                'grant_category' => 'excellence_scholarship',
                'term_code' => '2026-I',
                'coverage_pct' => 100,
                'weekly_hours' => 0,
                'social_service_done' => true,
                'external_ref' => 'EXT-SCH-2026-01',
            ],
            [
                'source_version' => 'ext_bienestar-v1',
                'citizen_id' => 'V-27123456',
                'grant_category' => 'work_study_assistant',
                'term_code' => '2026-I',
                'coverage_pct' => 50,
                'weekly_hours' => 12,
                'social_service_done' => false,
                'external_ref' => 'EXT-AYU-2026-02',
            ],
        ];

        if ($includeBroken) {
            $items[] = [
                'source_version' => 'ext_bienestar-v1',
                'citizen_id' => '',
                'grant_category' => 'unknown_grant_type',
                'term_code' => '2026-I',
                'coverage_pct' => 120,
                'weekly_hours' => 0,
                'social_service_done' => false,
                'external_ref' => 'EXT-BROKEN-99',
            ];
        }

        return [
            'source_version' => 'ext_bienestar-v1',
            'items' => $items,
        ];
    }
}
