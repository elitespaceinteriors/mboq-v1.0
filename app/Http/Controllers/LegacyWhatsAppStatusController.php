<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;
use Throwable;

final class LegacyWhatsAppStatusController
{
    private const METRICS = ['contacts', 'suppressed', 'submitted', 'delivered', 'read', 'replies', 'failed'];

    public function __invoke(): JsonResponse
    {
        $checkedAt = now()->utc()->format('Y-m-d\TH:i:s.v\Z');
        $url = config('hub.whatsapp_reporting_url');
        $token = config('hub.whatsapp_reporting_token');

        if (! is_string($url) || $url === '' || ! is_string($token) || $token === '') {
            return $this->response([
                'connected' => false,
                'state' => 'not_configured',
                'checkedAt' => $checkedAt,
                'message' => 'Whatomate is installed locally but its secure hosted reporting connection is not configured. The hosted Meta integration operates independently.',
            ]);
        }

        if (! $this->isAllowedReportingUrl($url)) {
            return $this->unavailable($checkedAt);
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(5)
                ->withOptions(['allow_redirects' => false])
                ->get($url);

            if (! $response->successful()) {
                return $this->unavailable($checkedAt);
            }

            $payload = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
            $status = $this->normalizeStatus($payload);
            if ($status === null) {
                return $this->unavailable($checkedAt);
            }

            return $this->response([
                'connected' => true,
                'state' => 'connected',
                'checkedAt' => $checkedAt,
                ...$status,
                'message' => $status['accountConnected']
                    ? 'Meta test account connected. Production sending is unavailable.'
                    : 'Reporting connected. Meta test account authorization is still required.',
            ]);
        } catch (Throwable) {
            return $this->unavailable($checkedAt);
        }
    }

    private function isAllowedReportingUrl(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && isset($parts['host'])
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ! isset($parts['query'])
            && ! isset($parts['fragment'])
            && ($parts['path'] ?? '') === '/integration/status';
    }

    private function normalizeStatus(mixed $payload): ?array
    {
        if (! is_array($payload)
            || ($payload['schema_version'] ?? null) !== 1
            || ($payload['mode'] ?? null) !== 'meta-test-only'
            || ! is_bool($payload['sending_enabled'] ?? null)
            || ! is_bool($payload['account_connected'] ?? null)
            || ! is_array($payload['metrics'] ?? null)) {
            return null;
        }

        $metrics = [];
        foreach (self::METRICS as $metric) {
            $value = $payload['metrics'][$metric] ?? null;
            if (! is_int($value) || $value < 0 || $value > 9007199254740991) {
                return null;
            }
            $metrics[$metric] = $value;
        }

        return [
            'mode' => 'meta-test-only',
            'sendingEnabled' => $payload['sending_enabled'],
            'accountConnected' => $payload['account_connected'],
            'metrics' => $metrics,
        ];
    }

    private function unavailable(string $checkedAt): JsonResponse
    {
        return $this->response([
            'connected' => false,
            'state' => 'unavailable',
            'checkedAt' => $checkedAt,
            'message' => 'The WhatsApp service could not be reached or verified. Check the secure connection and retry. No sending action was taken.',
        ]);
    }

    private function response(array $payload): JsonResponse
    {
        return response()->json($payload)
            ->header('Cache-Control', 'no-store')
            ->header('X-Content-Type-Options', 'nosniff');
    }
}
