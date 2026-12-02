<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;

final class LegacyContentOrganizationService
{
    private const EXPECTED_ROWS = 2099;

    private const EXPECTED_SHA256 = 'bf25169d806af53a5bf5c3d2e379196618adfb6fe951cb2f018f006beace234a';

    private static ?array $content = null;

    /** @throws JsonException */
    public function organizeBatch(int $offset): array
    {
        if ($offset < 0) {
            throw new RuntimeException('Invalid content batch');
        }

        $content = $this->content();
        $rows = array_slice($content, $offset, 80);
        if ($rows !== []) {
            $legacy = DB::connection('legacy');
            $legacy->transaction(function () use ($legacy, $rows): void {
                $updated = now()->toISOString();

                foreach ($rows as $row) {
                    $current = $legacy->table('item_content')->where('item_id', $row['id'])->lockForUpdate()->first();
                    if ($current?->version === 'Manual') {
                        continue;
                    }

                    $values = [
                        'title' => $row['title'],
                        'description' => $row['description'],
                        'provenance' => json_encode([
                            'source_id' => $row['source_id'],
                            'sheet' => $row['sheet'],
                            'rows' => $row['rows'],
                            'review' => $row['review'],
                        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'version' => $row['version'],
                        'updated' => $updated,
                    ];

                    if ($current) {
                        $legacy->table('item_content')->where('item_id', $row['id'])->update($values);
                    } else {
                        $legacy->table('item_content')->insert(['item_id' => $row['id'], ...$values]);
                    }
                }
            });
        }

        return [
            'next' => $offset + count($rows),
            'total' => count($content),
        ];
    }

    /** @throws JsonException */
    private function content(): array
    {
        if (self::$content !== null) {
            return self::$content;
        }

        $path = resource_path('legacy/organized-content.json');
        $json = file_get_contents($path);
        if ($json === false) {
            throw new RuntimeException('Organized content data is unavailable');
        }

        $content = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! hash_equals(self::EXPECTED_SHA256, hash('sha256', $json))
            || ! is_array($content) || ! array_is_list($content) || count($content) !== self::EXPECTED_ROWS) {
            throw new RuntimeException('Organized content data is invalid');
        }

        foreach ($content as $row) {
            if (! is_array($row)
                || ! is_string($row['id'] ?? null)
                || ! is_string($row['title'] ?? null)
                || ! is_string($row['description'] ?? null)
                || ! is_string($row['version'] ?? null)
                || ! is_array($row['rows'] ?? null)) {
                throw new RuntimeException('Organized content data is invalid');
            }
        }

        return self::$content = $content;
    }
}
