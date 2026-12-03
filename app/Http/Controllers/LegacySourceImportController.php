<?php

namespace App\Http\Controllers;

use App\Services\LegacySourceImportException;
use App\Services\LegacySourceImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

final class LegacySourceImportController
{
    public function show(LegacySourceImportService $imports): JsonResponse
    {
        try {
            return response()->json($imports->progress())
                ->header('Cache-Control', 'private, no-store')
                ->header('X-Content-Type-Options', 'nosniff');
        } catch (LegacySourceImportException $exception) {
            return $this->failure($exception->getMessage(), $exception->status);
        } catch (Throwable $exception) {
            report($exception);

            return $this->failure('The staged source-import plan is unavailable.', 503);
        }
    }

    public function advance(Request $request, LegacySourceImportService $imports): JsonResponse
    {
        try {
            $identity = $request->attributes->get('hub_identity', []);
            $payload = $imports->advance($request->all(), (string) ($identity['id'] ?? ''));

            return response()->json($payload)
                ->header('Cache-Control', 'private, no-store')
                ->header('X-Content-Type-Options', 'nosniff');
        } catch (LegacySourceImportException $exception) {
            return $this->failure($exception->getMessage(), $exception->status);
        } catch (Throwable $exception) {
            report($exception);

            return $this->failure('The staged source-import operation could not be completed.', 503);
        }
    }

    private function failure(string $message, int $status): JsonResponse
    {
        return response()->json(['error' => $message], $status)
            ->header('Cache-Control', 'no-store')
            ->header('X-Content-Type-Options', 'nosniff');
    }
}
