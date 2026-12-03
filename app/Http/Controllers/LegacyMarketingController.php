<?php

namespace App\Http\Controllers;

use App\Services\GoogleContactsSyncService;
use App\Services\GoogleMarketingCredentialCipher;
use App\Services\LegacyMarketingStore;
use App\Services\MarketingAccessException;
use App\Services\MetaMarketingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Throwable;

final class LegacyMarketingController
{
    public function show(Request $request): JsonResponse|Response
    {
        $store = $this->store($request);
        if ($store instanceof JsonResponse) {
            return $store;
        }

        $view = (string) $request->query('view', 'overview');
        try {
            $result = $store->read($view, (string) $request->query('id', ''), (string) $request->query('company', ''));
            $identity = $request->attributes->get('hub_identity', []);
            if (is_array($identity) && isset($identity['id']) && ($view === 'settings' || ($view === 'accounts' && $store->owner()))) {
                $runner = new GoogleContactsSyncService(DB::connection('marketing'), (string) $identity['id'], app(GoogleMarketingCredentialCipher::class));
                if ($view === 'accounts') {
                    $result['runner'] = $runner->runnerStatus();
                } else {
                    $result['syncRunner'] = $runner->runnerStatus();
                }
            }
            if (is_array($identity) && isset($identity['id']) && $store->owner() && in_array($view, ['campaigns', 'templates', 'settings'], true)) {
                $meta = new MetaMarketingService(DB::connection('marketing'), $store, (string) $identity['id'], config('services.meta_marketing', []));
                $result['meta'] = $meta->status();
            }

            if ($view === 'backup') {
                return response()->json($result)
                    ->header('Content-Disposition', 'attachment; filename="elite-marketing-backup-'.now()->utc()->format('Y-m-d').'.json"')
                    ->header('Cache-Control', 'private, no-store')
                    ->header('X-Content-Type-Options', 'nosniff');
            }

            if ($view === 'media') {
                $bytes = base64_decode((string) $result['data'], true);
                if ($bytes === false || ! in_array($result['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
                    return $this->error('Stored media could not be verified.', 500);
                }

                return response($bytes, 200, [
                    'Content-Type' => $result['mime'],
                    'Cache-Control' => 'private, no-store',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            }

            return response()->json($result)->header('Cache-Control', 'private, no-store');
        } catch (MarketingAccessException $exception) {
            return $this->error($exception->getMessage(), $exception->status);
        } catch (Throwable $exception) {
            report($exception);

            return $this->error('The Marketing request could not be completed.', 503);
        }
    }

    public function update(Request $request): JsonResponse
    {
        if (! $this->isSameOrigin($request)) {
            return $this->error('Open this form from the Elite dashboard.', 403);
        }
        if (! str_contains(strtolower((string) $request->header('Content-Type')), 'application/json')) {
            return $this->error('JSON request required.', 415);
        }

        $contentLength = (int) $request->header('Content-Length', 0);
        $body = $request->getContent();
        if ($contentLength > 6_000_000 || strlen($body) > 6_000_000) {
            return $this->error('Request exceeds 6 MB.', 413);
        }

        try {
            $input = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->error('Invalid JSON request.', 400);
        }
        if (! is_array($input) || ! is_string($input['action'] ?? null)) {
            return $this->error('A Marketing action is required.', 400);
        }

        $store = $this->store($request);
        if ($store instanceof JsonResponse) {
            return $store;
        }

        try {
            if (in_array($input['action'], ['syncStart', 'syncStep', 'syncAccept', 'syncRunner', 'daily', 'disconnect'], true)) {
                return response()->json((new GoogleContactsSyncService(
                    DB::connection('marketing'), (string) $request->attributes->get('hub_identity')['id'], app(GoogleMarketingCredentialCipher::class),
                ))->perform($input['action'], $input))
                    ->header('Cache-Control', 'private, no-store')
                    ->header('X-Content-Type-Options', 'nosniff');
            }
            if (in_array($input['action'], ['metaTemplates', 'internalTest'], true)) {
                return response()->json((new MetaMarketingService(
                    DB::connection('marketing'), $store, (string) $request->attributes->get('hub_identity')['id'], config('services.meta_marketing', []),
                ))->perform($input['action'], $input))
                    ->header('Cache-Control', 'private, no-store')
                    ->header('X-Content-Type-Options', 'nosniff');
            }

            return response()->json($store->perform($input['action'], $input))
                ->header('Cache-Control', 'private, no-store')
                ->header('X-Content-Type-Options', 'nosniff');
        } catch (MarketingAccessException $exception) {
            return $this->error($exception->getMessage(), $exception->status);
        } catch (Throwable $exception) {
            report($exception);

            return $this->error('The Marketing update could not finish. Retry or check the application logs.', 500);
        }
    }

    private function store(Request $request): LegacyMarketingStore|JsonResponse
    {
        $identity = $request->attributes->get('hub_identity');
        if (! is_array($identity) || ! isset($identity['id'])) {
            return $this->error('unauthorized', 401);
        }

        try {
            $store = new LegacyMarketingStore(DB::connection('marketing'), (string) $identity['id']);
            if (! $store->isReady()) {
                return $this->error('The Marketing database schema is unavailable.', 503);
            }

            return $store;
        } catch (Throwable $exception) {
            report($exception);

            return $this->error('The Marketing database is unavailable.', 503);
        }
    }

    private function error(string $message, int $status): JsonResponse
    {
        return response()->json(['error' => $message], $status)
            ->header('Cache-Control', 'no-store')
            ->header('X-Content-Type-Options', 'nosniff');
    }

    private function isSameOrigin(Request $request): bool
    {
        return $request->header('Origin') === $request->getSchemeAndHttpHost()
            && strtolower((string) $request->header('Sec-Fetch-Site', '')) !== 'cross-site';
    }
}
