<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Authenticated encryption (AES-256-GCM) for integration secrets and access tokens.
 * Key comes from APP_KEY in .env (base64:... 32 bytes) and never touches the database.
 */
final class Crypto
{
    private const PREFIX = 'enc:v1:';

    private static function key(): string
    {
        $key = (string) Config::get('app.key');
        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7), true) ?: '';
        }
        if (strlen($key) < 32) {
            throw new \RuntimeException('APP_KEY is missing or too short. Run: php bin/console key:generate');
        }
        return hash('sha256', $key, true);
    }

    public static function encrypt(?string $plain): ?string
    {
        if ($plain === null || $plain === '') {
            return $plain;
        }
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new \RuntimeException('Encryption failed.');
        }
        return self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(?string $payload): ?string
    {
        if ($payload === null || $payload === '') {
            return $payload;
        }
        if (!str_starts_with($payload, self::PREFIX)) {
            throw new \RuntimeException('Value is not encrypted with the expected format.');
        }
        $raw = base64_decode(substr($payload, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < 29) {
            throw new \RuntimeException('Corrupt encrypted value.');
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        if ($plain === false) {
            throw new \RuntimeException('Unable to decrypt value (wrong APP_KEY?).');
        }
        return $plain;
    }

    public static function encryptArray(array $data): string
    {
        return (string) self::encrypt(json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    public static function decryptArray(?string $payload): array
    {
        if (!$payload) {
            return [];
        }
        return json_decode((string) self::decrypt($payload), true) ?: [];
    }

    public static function randomToken(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    public static function hashToken(string $token): string
    {
        return hash_hmac('sha256', $token, self::key());
    }

    public static function generateKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(32));
    }

    /** Mask a secret for display: "EAAG…9xQ2". */
    public static function mask(?string $secret): string
    {
        if (!$secret) {
            return '';
        }
        return strlen($secret) <= 8 ? str_repeat('•', 8) : substr($secret, 0, 4) . '••••' . substr($secret, -4);
    }
}
