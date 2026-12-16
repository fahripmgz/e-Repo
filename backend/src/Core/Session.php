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

    public static function start(): void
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

        $timeout = Config::int('SESSION_IDLE_MINUTES', 120) * 60;
        $last = $_SESSION['last_activity'] ?? null;
        if (is_int($last) && time() - $last > $timeout) {
            self::destroy();
            session_start();
        }
        $_SESSION['last_activity'] = time();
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
        return $_SESSION['csrf'];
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
