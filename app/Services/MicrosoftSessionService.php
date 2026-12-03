<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class MicrosoftSessionService
{
    public function config(): array
    {
        return [
            'tenantId' => config('entra.tenant_id'),
            'clientId' => config('entra.client_id'),
            'redirectUri' => config('entra.redirect_uri'),
        ];
    }

    public function establish(string $idToken): array
    {
        $claims = $this->verify($idToken);
        $sessionId = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $identity = [
            'id' => (string) ($claims['oid'] ?? $claims['sub']),
            'subject' => (string) $claims['sub'],
            'email' => (string) ($claims['email'] ?? $claims['preferred_username'] ?? ''),
            'name' => (string) ($claims['name'] ?? $claims['preferred_username'] ?? 'Microsoft user'),
            'role' => $this->roleFromClaims($claims),
            'tenantId' => (string) $claims['tid'],
        ];
        $expiresAt = min(now()->addMinutes(config('entra.session_lifetime_minutes'))->timestamp, (int) $claims['exp']);

        DB::table('hub_sessions')->insert([
            'session_id' => $sessionId,
            'identity_json' => json_encode($identity, JSON_THROW_ON_ERROR),
            'expires_at' => now()->setTimestamp($expiresAt),
            'created_at' => now(),
        ]);

        return ['sessionId' => $sessionId, 'identity' => $identity, 'expiresAt' => $expiresAt];
    }

    public function identity(?string $sessionId): ?array
    {
        if (! is_string($sessionId) || ! preg_match('/^[A-Za-z0-9_-]{43}$/D', $sessionId)) {
            return null;
        }

        $row = DB::table('hub_sessions')
            ->select(['identity_json', 'expires_at'])
            ->where('session_id', $sessionId)
            ->where('expires_at', '>', now())
            ->first();

        if (! $row) {
            return null;
        }

        $identity = is_string($row->identity_json)
            ? json_decode($row->identity_json, true)
            : (array) $row->identity_json;

        return is_array($identity) ? $identity : null;
    }

    public function revoke(?string $sessionId): void
    {
        if (is_string($sessionId) && preg_match('/^[A-Za-z0-9_-]{43}$/D', $sessionId)) {
            DB::table('hub_sessions')->where('session_id', $sessionId)->delete();
        }
    }

    private function verify(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new RuntimeException('invalid_token');
        }

        $header = json_decode($this->decodeSegment($parts[0]), true, flags: JSON_THROW_ON_ERROR);
        $claims = json_decode($this->decodeSegment($parts[1]), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($header) || ! is_array($claims)) {
            throw new RuntimeException('invalid_token');
        }

        $tenantId = (string) config('entra.tenant_id');
        $clientId = (string) config('entra.client_id');
        $now = now()->timestamp;
        $acceptedIssuers = [
            "https://login.microsoftonline.com/{$tenantId}/v2.0",
            "https://sts.windows.net/{$tenantId}/",
        ];

        if (($header['alg'] ?? null) !== 'RS256'
            || ($claims['aud'] ?? null) !== $clientId
            || strtolower((string) ($claims['tid'] ?? '')) !== strtolower($tenantId)
            || ! in_array($claims['iss'] ?? null, $acceptedIssuers, true)
            || empty($claims['sub'])
            || ! is_numeric($claims['exp'] ?? null)
            || (int) $claims['exp'] <= $now
            || (isset($claims['nbf']) && (int) $claims['nbf'] > $now + 300)) {
            throw new RuntimeException('invalid_token');
        }

        $key = collect($this->signingKeys())->firstWhere('kid', $header['kid'] ?? null);
        if (! is_array($key) || ($key['kty'] ?? null) !== 'RSA' || ($key['use'] ?? 'sig') !== 'sig') {
            Cache::forget($this->jwksCacheKey());
            throw new RuntimeException('invalid_token');
        }

        $publicKey = openssl_pkey_get_public($this->rsaPublicKey($key));
        $signature = $this->decodeSegment($parts[2]);
        if ($publicKey === false || $signature === false
            || openssl_verify($parts[0].'.'.$parts[1], $signature, $publicKey, OPENSSL_ALGO_SHA256) !== 1) {
            throw new RuntimeException('invalid_token');
        }

        return $claims;
    }

    private function signingKeys(): array
    {
        return Cache::remember($this->jwksCacheKey(), now()->addMinutes(config('entra.jwks_cache_minutes')), function (): array {
            $response = Http::acceptJson()
                ->timeout(8)
                ->get('https://login.microsoftonline.com/'.config('entra.tenant_id').'/discovery/v2.0/keys');

            if (! $response->successful()) {
                throw new RuntimeException('signing_keys_unavailable');
            }

            return (array) $response->json('keys', []);
        });
    }

    private function roleFromClaims(array $claims): string
    {
        $roles = array_map('strtolower', (array) ($claims['roles'] ?? []));
        $groups = array_map('strtolower', (array) ($claims['groups'] ?? []));
        $adminGroup = config('entra.admin_group_id');
        $managerGroup = config('entra.manager_group_id');

        if (array_intersect($roles, ['elite.admin', 'admin'])
            || ($adminGroup !== '' && in_array($adminGroup, $groups, true))) {
            return 'admin';
        }

        if (array_intersect($roles, ['elite.manager', 'manager'])
            || ($managerGroup !== '' && in_array($managerGroup, $groups, true))) {
            return 'manager';
        }

        return 'member';
    }

    private function decodeSegment(string $segment): string|false
    {
        $decoded = base64_decode(strtr($segment, '-_', '+/').str_repeat('=', (4 - strlen($segment) % 4) % 4), true);

        return $decoded === false ? false : $decoded;
    }

    private function jwksCacheKey(): string
    {
        return 'entra.jwks.'.hash('sha256', (string) config('entra.tenant_id'));
    }

    private function rsaPublicKey(array $jwk): string
    {
        $modulus = $this->decodeSegment((string) ($jwk['n'] ?? ''));
        $exponent = $this->decodeSegment((string) ($jwk['e'] ?? ''));
        if ($modulus === false || $exponent === false) {
            throw new RuntimeException('invalid_signing_key');
        }

        $rsa = $this->der(0x30, $this->derInteger($modulus).$this->derInteger($exponent));
        $algorithm = hex2bin('300d06092a864886f70d0101010500');
        $subjectPublicKeyInfo = $this->der(0x30, $algorithm.$this->der(0x03, "\0".$rsa));

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($subjectPublicKeyInfo), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    private function derInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '' || (ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\0".$bytes;
        }

        return $this->der(0x02, $bytes);
    }

    private function der(int $tag, string $value): string
    {
        $length = strlen($value);
        if ($length < 0x80) {
            $encodedLength = chr($length);
        } else {
            $encoded = '';
            for ($remaining = $length; $remaining > 0; $remaining >>= 8) {
                $encoded = chr($remaining & 0xFF).$encoded;
            }
            $encodedLength = chr(0x80 | strlen($encoded)).$encoded;
        }

        return chr($tag).$encodedLength.$value;
    }
}
