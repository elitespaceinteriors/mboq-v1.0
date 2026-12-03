<?php

namespace App\Http\Controllers;

use App\Services\GoogleContactsSyncService;
use App\Services\GoogleMarketingCredentialCipher;
use App\Services\MarketingAccessException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

final class MarketingJobsController
{
    public function __invoke(Request $request, GoogleMarketingCredentialCipher $cipher): JsonResponse
    {
        $expected = (string) config('services.google_contacts.job_secret', '');
        $provided = (string) $request->bearerToken();
        if (strlen($expected) < 32) {
            return $this->error('The Marketing worker is not configured.', 503);
        }
        if ($provided === '' || ! hash_equals($expected, $provided)) {
            return $this->error('unauthorized', 401);
        }
        try {
            $database = DB::connection('marketing');
            $owner = (string) $database->table('mkt_state')->where('key', 'owner')->value('value');
            if ($owner === '') {
                return $this->error('The Marketing owner is not configured.', 503);
            }

            return response()->json((new GoogleContactsSyncService($database, $owner, $cipher))->runScheduled(4))
                ->header('Cache-Control', 'no-store')
                ->header('X-Content-Type-Options', 'nosniff');
        } catch (MarketingAccessException $exception) {
            return $this->error($exception->getMessage(), $exception->status);
        } catch (Throwable $exception) {
            report($exception);

            return $this->error('The Marketing job could not complete.', 503);
        }
    }

    private function error(string $message, int $status): JsonResponse
    {
        return response()->json(['error' => $message], $status)
            ->header('Cache-Control', 'no-store')
            ->header('X-Content-Type-Options', 'nosniff');
    }
}
