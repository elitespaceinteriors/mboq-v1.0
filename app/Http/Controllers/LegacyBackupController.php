<?php

namespace App\Http\Controllers;

use App\Services\LegacyBackupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

final class LegacyBackupController
{
    public function __invoke(Request $request, LegacyBackupService $backups): JsonResponse
    {
        try {
            $identity = $request->attributes->get('hub_identity', []);
            $payload = $backups->export((string) ($identity['id'] ?? ''));

            return response()->json($payload)
                ->header('Content-Disposition', 'attachment; filename="Elite-MBOQ-Live-Backup.json"')
                ->header('Cache-Control', 'private, no-store')
                ->header('X-Content-Type-Options', 'nosniff');
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['error' => 'The database backup could not be created.'], 500)
                ->header('Cache-Control', 'no-store')
                ->header('X-Content-Type-Options', 'nosniff');
        }
    }
}
