<?php

namespace App\Services;

use JsonException;
use RuntimeException;

final class GoogleMarketingCredentialCipher
{
    /** @param array<string,mixed> $value */
    public function encrypt(array $value, string $key): string
    {
        $keyBytes = $this->keyBytes($key);
        $iv = random_bytes(12);
        $plainText = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $cipherText = openssl_encrypt($plainText, 'aes-256-gcm', $keyBytes, OPENSSL_RAW_DATA, $iv, $tag, '', 16);

        if (! is_string($cipherText)) {
            throw new RuntimeException('Google credentials could not be encrypted.');
        }

        return base64_encode($iv).'.'.base64_encode($cipherText.$tag);
    }

    /** @return array<string,mixed> */
    public function decrypt(string $value, string $key): array
    {
        $parts = explode('.', $value, 2);
        if (count($parts) !== 2) {
            throw new RuntimeException('Stored Google credentials are malformed.');
        }

        $iv = base64_decode($parts[0], true);
        $cipherAndTag = base64_decode($parts[1], true);
        if (! is_string($iv) || strlen($iv) !== 12 || ! is_string($cipherAndTag) || strlen($cipherAndTag) < 16) {
            throw new RuntimeException('Stored Google credentials are malformed.');
        }

        $tag = substr($cipherAndTag, -16);
        $cipherText = substr($cipherAndTag, 0, -16);
        $plainText = openssl_decrypt($cipherText, 'aes-256-gcm', $this->keyBytes($key), OPENSSL_RAW_DATA, $iv, $tag, '');
        if (! is_string($plainText)) {
            throw new RuntimeException('Stored Google credentials could not be decrypted.');
        }

        try {
            $decoded = json_decode($plainText, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Stored Google credentials are invalid.', previous: $exception);
        }

        if (! is_array($decoded)) {
            throw new RuntimeException('Stored Google credentials are invalid.');
        }

        return $decoded;
    }

    private function keyBytes(string $key): string
    {
        if (preg_match('/^[a-f0-9]{64}$/iD', $key) !== 1) {
            throw new RuntimeException('The Marketing encryption key is unavailable.');
        }

        $decoded = hex2bin($key);
        if (! is_string($decoded) || strlen($decoded) !== 32) {
            throw new RuntimeException('The Marketing encryption key is unavailable.');
        }

        return $decoded;
    }
}
