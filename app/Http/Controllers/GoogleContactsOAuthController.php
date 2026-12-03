<?php

namespace App\Http\Controllers;

use App\Services\GoogleMarketingCredentialCipher;
use App\Services\MarketingAccessException;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

final class GoogleContactsOAuthController
{
    private const CONTACTS_SCOPE = 'https://www.googleapis.com/auth/contacts.readonly';

    public function __construct(private readonly GoogleMarketingCredentialCipher $cipher) {}

    public function start(Request $request): JsonResponse
    {
        if (! $this->sameOrigin($request)) {
            return $this->failure('Open this form from the Elite dashboard.', 403);
        }

        $identity = $request->attributes->get('hub_identity', []);
        if (! is_array($identity) || ! isset($identity['id'])) {
            return $this->failure('unauthorized', 401);
        }

        try {
            $db = DB::connection('marketing');
            $this->assertReady($db);
            $this->requireOwner($db, (string) $identity['id']);
            $settings = $this->settings();
            $redirectUri = $this->redirectUri($settings['redirect_uri']);

            $state = bin2hex(random_bytes(32));
            $browserToken = bin2hex(random_bytes(32));
            $verifier = bin2hex(random_bytes(32));
            $stateId = hash('sha256', $state);
            $now = now()->utc();
            $db->transaction(function () use ($db, $identity, $stateId, $browserToken, $verifier, $settings, $now): void {
                $db->table('mkt_oauth_states')->where('expires', '<', $now->toISOString())->delete();
                $db->table('mkt_oauth_states')->insert([
                    'id' => $stateId,
                    'actor' => (string) $identity['id'],
                    'browser_hash' => hash('sha256', $browserToken),
                    'verifier' => $this->cipher->encrypt(['value' => $verifier], $settings['encryption_key']),
                    'expires' => $now->copy()->addMinutes(10)->toISOString(),
                    'created' => $now->toISOString(),
                ]);
            });

            $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            $query = http_build_query([
                'client_id' => $settings['client_id'],
                'redirect_uri' => $redirectUri,
                'response_type' => 'code',
                'scope' => 'openid email '.self::CONTACTS_SCOPE,
                'state' => $state,
                'access_type' => 'offline',
                'prompt' => 'consent select_account',
                'code_challenge' => $challenge,
                'code_challenge_method' => 'S256',
            ], '', '&', PHP_QUERY_RFC3986);

            return response()->json(['url' => 'https://accounts.google.com/o/oauth2/v2/auth?'.$query])
                ->header('Cache-Control', 'no-store')
                ->header('X-Content-Type-Options', 'nosniff')
                ->withCookie(cookie('mkt_oauth', $browserToken, 10, '/api/marketing/google', null, $request->isSecure(), true, false, 'lax'));
        } catch (MarketingAccessException $exception) {
            return $this->failure($exception->getMessage(), $exception->status);
        } catch (Throwable $exception) {
            report($exception);

            return $this->failure('Google authorization could not start.', 503);
        }
    }

    public function callback(Request $request): RedirectResponse|Response
    {
        $clearCookie = cookie('mkt_oauth', '', -1, '/api/marketing/google', null, $request->isSecure(), true, false, 'lax');
        $identity = $request->attributes->get('hub_identity', []);
        if (! is_array($identity) || ! isset($identity['id'])) {
            return $this->callbackFailure('Sign in and reconnect Google Contacts.', 401, $clearCookie);
        }

        try {
            if ($request->query('error')) {
                throw new MarketingAccessException('Google authorization was declined.', 400);
            }

            $state = (string) $request->query('state', '');
            $code = (string) $request->query('code', '');
            $browserToken = (string) $request->cookie('mkt_oauth', '');
            if ($state === '' || $code === '' || $browserToken === '' || strlen($state) > 256 || strlen($code) > 4096) {
                throw new MarketingAccessException('Google authorization is incomplete.', 400);
            }

            $settings = $this->settings();
            $redirectUri = $this->redirectUri($settings['redirect_uri']);
            $db = DB::connection('marketing');
            $this->assertReady($db);
            $actor = (string) $identity['id'];
            $this->requireOwner($db, $actor);
            $stateRow = $this->consumeState($db, hash('sha256', $state), hash('sha256', $browserToken), $actor);
            $verifier = $this->cipher->decrypt((string) $stateRow->verifier, $settings['encryption_key'])['value'] ?? null;
            if (! is_string($verifier) || preg_match('/^[a-f0-9]{64}$/D', $verifier) !== 1) {
                throw new MarketingAccessException('Google authorization state is invalid.', 403);
            }

            $tokenResponse = Http::asForm()->acceptJson()->timeout(15)->withOptions(['allow_redirects' => false])->post('https://oauth2.googleapis.com/token', [
                'client_id' => $settings['client_id'],
                'client_secret' => $settings['client_secret'],
                'redirect_uri' => $redirectUri,
                'grant_type' => 'authorization_code',
                'code' => $code,
                'code_verifier' => $verifier,
            ]);
            if (! $tokenResponse->successful()) {
                throw new MarketingAccessException('Google did not accept authorization. Reconnect the account.', 409);
            }

            $tokens = $tokenResponse->json();
            if (! is_array($tokens) || ! in_array(self::CONTACTS_SCOPE, preg_split('/\s+/', (string) ($tokens['scope'] ?? ''), -1, PREG_SPLIT_NO_EMPTY), true)
                || ! is_string($tokens['access_token'] ?? null) || $tokens['access_token'] === '') {
                throw new MarketingAccessException('Read-only Contacts access was not granted.', 403);
            }

            $profileResponse = Http::acceptJson()->withToken($tokens['access_token'])->timeout(10)
                ->withOptions(['allow_redirects' => false])->get('https://openidconnect.googleapis.com/v1/userinfo');
            if (! $profileResponse->successful()) {
                throw new MarketingAccessException('Google account identity could not be verified.', 409);
            }

            $profile = $profileResponse->json();
            if (! is_array($profile) || ! is_string($profile['sub'] ?? null) || $profile['sub'] === ''
                || ! is_string($profile['email'] ?? null) || ! filter_var($profile['email'], FILTER_VALIDATE_EMAIL)
                || ($profile['email_verified'] ?? false) !== true) {
                throw new MarketingAccessException('A verified Google account is required.', 403);
            }

            $existing = $db->table('mkt_accounts')->where('google_id', $profile['sub'])->where('owner', $actor)->first();
            $previous = [];
            if ($existing && (string) $existing->credentials !== '') {
                try {
                    $previous = $this->cipher->decrypt((string) $existing->credentials, $settings['encryption_key']);
                } catch (Throwable $exception) {
                    throw new MarketingAccessException('Saved Google credentials do not match the server encryption key. Imported contacts are preserved.', 503);
                }
            }
            $refreshToken = $tokens['refresh_token'] ?? $previous['refresh_token'] ?? null;
            if (! is_string($refreshToken) || $refreshToken === '') {
                throw new MarketingAccessException('Offline access was not granted. Reconnect with consent.', 409);
            }

            $accountId = (string) ($existing->id ?? Str::uuid());
            $credentials = $this->cipher->encrypt([
                'refresh_token' => $refreshToken,
                'access_token' => $tokens['access_token'],
                'expires_at' => (int) floor(microtime(true) * 1000) + ((int) ($tokens['expires_in'] ?? 3600) * 1000),
            ], $settings['encryption_key']);
            $timestamp = now()->utc()->toISOString();
            $db->transaction(function () use ($db, $existing, $accountId, $actor, $profile, $credentials, $timestamp): void {
                $values = [
                    'label' => $profile['email'],
                    'kind' => 'google',
                    'owner' => $actor,
                    'email' => $profile['email'],
                    'google_id' => $profile['sub'],
                    'status' => 'Connected',
                    'credentials' => $credentials,
                    'last_error' => '',
                    'updated' => $timestamp,
                ];
                if ($existing) {
                    $db->table('mkt_accounts')->where('id', $accountId)->update($values);
                } else {
                    $db->table('mkt_accounts')->insert($values + [
                        'id' => $accountId,
                        'sync_token' => '',
                        'daily_enabled' => 0,
                        'last_sync' => null,
                        'next_sync' => null,
                        'created' => $timestamp,
                    ]);
                }
                $db->table('mkt_audit')->insert([
                    'id' => (string) Str::uuid(),
                    'action' => 'google.connected',
                    'entity' => $accountId,
                    'actor' => $actor,
                    'data' => json_encode(['email' => $profile['email'], 'scope' => 'contacts.readonly'], JSON_THROW_ON_ERROR),
                    'created' => $timestamp,
                ]);
            });

            return redirect('/?marketing=Google%20Accounts', 303)->header('Cache-Control', 'no-store')->withCookie($clearCookie);
        } catch (MarketingAccessException $exception) {
            return $this->callbackFailure($exception->getMessage(), $exception->status, $clearCookie);
        } catch (Throwable $exception) {
            report($exception);

            return $this->callbackFailure('Google authorization was not completed. Return to Elite Marketing and reconnect.', 503, $clearCookie);
        }
    }

    /** @return array{client_id:string,client_secret:string,redirect_uri:string,encryption_key:string} */
    private function settings(): array
    {
        $settings = config('services.google_contacts');
        if (! is_array($settings)) {
            throw new MarketingAccessException('Google authorization is not configured.', 409);
        }
        foreach (['client_id', 'client_secret', 'redirect_uri', 'encryption_key'] as $key) {
            if (! is_string($settings[$key] ?? null) || trim($settings[$key]) === '') {
                throw new MarketingAccessException('Configure the Google OAuth web client and Marketing encryption key first.', 409);
            }
        }
        if (preg_match('/^[a-f0-9]{64}$/iD', $settings['encryption_key']) !== 1) {
            throw new MarketingAccessException('The Marketing encryption key is invalid.', 503);
        }

        return $settings;
    }

    private function redirectUri(string $uri): string
    {
        $parts = parse_url($uri);
        if (! is_array($parts) || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['https', 'http'], true)
            || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ($parts['path'] ?? '') !== '/api/marketing/google/callback'
            || (strtolower((string) $parts['scheme']) !== 'https' && ! in_array(strtolower((string) $parts['host']), ['localhost', '127.0.0.1', '::1'], true))) {
            throw new MarketingAccessException('Set an HTTPS Google redirect URI ending in /api/marketing/google/callback.', 409);
        }

        return $uri;
    }

    private function assertReady(Connection $db): void
    {
        foreach (['mkt_state', 'mkt_oauth_states', 'mkt_accounts', 'mkt_audit'] as $table) {
            if (! $db->getSchemaBuilder()->hasTable($table)) {
                throw new MarketingAccessException('The Marketing database schema is unavailable.', 503);
            }
        }
    }

    private function requireOwner(Connection $db, string $actor): void
    {
        if ((string) $db->table('mkt_state')->where('key', 'owner')->value('value') !== $actor) {
            throw new MarketingAccessException('Only the Marketing owner can connect Google Contacts.', 403);
        }
    }

    private function consumeState(Connection $db, string $stateId, string $browserHash, string $actor): object
    {
        return $db->transaction(function () use ($db, $stateId, $browserHash, $actor): object {
            $row = $db->table('mkt_oauth_states')->where('id', $stateId)->lockForUpdate()->first();
            if (! $row || $row->actor !== $actor || $row->expires < now()->utc()->toISOString()
                || ! hash_equals((string) $row->browser_hash, $browserHash)) {
                throw new MarketingAccessException('Google authorization expired or did not match this browser.', 403);
            }
            if ($db->table('mkt_oauth_states')->where('id', $stateId)->delete() !== 1) {
                throw new MarketingAccessException('This authorization was already used.', 409);
            }

            return $row;
        });
    }

    private function sameOrigin(Request $request): bool
    {
        $origin = parse_url((string) $request->header('Origin', ''));
        $requestOrigin = parse_url($request->getSchemeAndHttpHost());
        if (! is_array($origin) || ! is_array($requestOrigin)
            || ! isset($origin['scheme'], $origin['host'], $requestOrigin['scheme'], $requestOrigin['host'])
            || isset($origin['user']) || isset($origin['pass']) || isset($origin['path']) || isset($origin['query']) || isset($origin['fragment'])
            || strtolower((string) $origin['scheme']) !== strtolower((string) $requestOrigin['scheme'])
            || strtolower((string) $origin['host']) !== strtolower((string) $requestOrigin['host'])
            || $this->port($origin) !== $this->port($requestOrigin)) {
            return false;
        }

        return strtolower((string) $request->header('Sec-Fetch-Site', '')) !== 'cross-site';
    }

    /** @param array<string,mixed> $origin */
    private function port(array $origin): ?int
    {
        if (isset($origin['port'])) {
            return (int) $origin['port'];
        }

        return match (strtolower((string) ($origin['scheme'] ?? ''))) {
            'http' => 80,
            'https' => 443,
            default => null,
        };
    }

    private function failure(string $message, int $status): JsonResponse
    {
        return response()->json(['error' => $message], $status)
            ->header('Cache-Control', 'no-store')
            ->header('X-Content-Type-Options', 'nosniff');
    }

    private function callbackFailure(string $message, int $status, mixed $cookie): Response
    {
        return response($message, $status, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ])->withCookie($cookie);
    }
}
