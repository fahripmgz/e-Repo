<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Session berbasis cookie: HttpOnly, SameSite=Strict, Secure (bila HTTPS),
 * strict mode, regenerasi ID saat login, dan batas waktu idle.
 */
final class Session
{
    private const COOKIE_NAME = 'NYTREPO_SID';

    /**
     * @param bool $touch false untuk request otomatis (mis. cek notifikasi berkala):
     *                    request itu tidak dihitung sebagai aktivitas pengguna.
     */
    public static function start(bool $touch = true): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');

        session_name(self::COOKIE_NAME);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => Config::bool('SESSION_SECURE', false),
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        session_start();

        $now = time();
        $last = $_SESSION['last_activity'] ?? null;
        $loginAt = $_SESSION['login_at'] ?? $last;
        $idleExpired = is_int($last) && $now - $last > self::idleSeconds();
        $absoluteExpired = is_int($loginAt) && $now - $loginAt > self::maxSeconds();
        if ($idleExpired || $absoluteExpired) {
            self::destroy();
            session_start();
            return;
        }
        if ($touch || !is_int($last)) {
            $_SESSION['last_activity'] = $now;
        }
    }

    /**
     * Dipanggil setelah login berhasil. Mengembalikan token CSRF baru.
     */
    public static function login(int $userId): string
    {
        session_regenerate_id(true);
        $_SESSION['user_id'] = $userId;
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        $_SESSION['last_activity'] = time();
        $_SESSION['login_at'] = time();
        return $_SESSION['csrf'];
    }

    /** Batas tidak aktif (detik): Pengaturan super admin, atau SESSION_IDLE_MINUTES di .env. */
    public static function idleSeconds(): int
    {
        $minutes = (int) \App\Services\Settings::get('session_idle_minutes');
        if ($minutes <= 0) {
            $minutes = Config::int('SESSION_IDLE_MINUTES', 120);
        }
        return max(5, $minutes) * 60;
    }

    /** Batas maksimal sesi sejak login (detik), walaupun pengguna terus aktif. */
    public static function maxSeconds(): int
    {
        $hours = (int) \App\Services\Settings::get('session_max_hours');
        if ($hours <= 0) {
            $hours = Config::int('SESSION_MAX_HOURS', 12);
        }
        return max(1, $hours) * 3600;
    }

    /** Sisa waktu sesi untuk ditampilkan di browser (tanpa memperpanjang sesi). */
    public static function status(): array
    {
        $now = time();
        $last = (int) ($_SESSION['last_activity'] ?? $now);
        $loginAt = (int) ($_SESSION['login_at'] ?? $last);
        $idleLeft = max(0, $last + self::idleSeconds() - $now);
        $absoluteLeft = max(0, $loginAt + self::maxSeconds() - $now);
        return [
            'expires_in' => min($idleLeft, $absoluteLeft),
            'idle_left' => $idleLeft,
            'absolute_left' => $absoluteLeft,
            'idle_seconds' => self::idleSeconds(),
            'max_seconds' => self::maxSeconds(),
        ];
    }

    public static function userId(): ?int
    {
        $id = $_SESSION['user_id'] ?? null;
        return is_int($id) ? $id : null;
    }

    public static function csrfToken(): ?string
    {
        $token = $_SESSION['csrf'] ?? null;
        return is_string($token) ? $token : null;
    }

    /**
     * Melepas kunci file session agar request paralel (mis. download besar) tidak saling menunggu.
     */
    public static function release(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    public static function destroy(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $_SESSION = [];
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 3600,
            'path' => $params['path'],
            'secure' => $params['secure'],
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        session_destroy();
    }
}
