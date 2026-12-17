<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use RuntimeException;

/**
 * Enkripsi nilai rahasia yang disimpan di database (mis. password SMTP).
 *
 * Kunci diambil dari APP_KEY di .env (base64, 32 byte). Jika belum diisi, kunci acak dibuat
 * sekali dan disimpan di STORAGE_PATH/.app_key (hanya bisa dibaca PHP).
 * Jika kunci hilang/berganti, nilai lama tidak bisa dibuka dan harus diisi ulang.
 */
final class Secrets
{
    private const PREFIX = 'v1:';

    public static function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
    }

    public static function decrypt(string $stored): ?string
    {
        if (!str_starts_with($stored, self::PREFIX)) {
            return null;
        }
        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, self::key());
        return $plain === false ? null : $plain;
    }

    private static function key(): string
    {
        $env = Config::get('APP_KEY');
        if ($env !== null) {
            $key = base64_decode(preg_replace('/^base64:/', '', $env) ?? '', true);
            if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                throw new RuntimeException('APP_KEY tidak valid: harus base64 dari 32 byte (openssl rand -base64 32).');
            }
            return $key;
        }

        $file = FileStorage::basePath() . '/.app_key';
        if (is_file($file)) {
            $key = base64_decode(trim((string) file_get_contents($file)), true);
            if ($key !== false && strlen($key) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                return $key;
            }
        }
        $key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        if (file_put_contents($file, base64_encode($key), LOCK_EX) === false) {
            throw new RuntimeException('Gagal menyimpan kunci enkripsi.');
        }
        chmod($file, 0600);
        return $key;
    }
}
