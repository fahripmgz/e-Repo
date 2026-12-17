<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\Auth;
use App\Services\Branding;
use App\Services\Settings;
use App\Services\Validator;

final class AuthController
{
    private const MAX_FAILS_PER_USERNAME = 5;
    private const MAX_FAILS_PER_IP = 20;
    private const LOCK_MINUTES = 15;

    public function login(Request $request): void
    {
        $username = mb_strtolower($request->string('username'));
        $password = (string) $request->input('password', '');

        (new Validator())
            ->required('username', $username, 'Username')
            ->required('password', $password, 'Password')
            ->assert();

        $this->guardBruteForce($username, $request->ip());

        $user = Database::fetch(
            'SELECT id, password_hash, is_active FROM users WHERE username = :u',
            ['u' => $username]
        );

        // Tetap jalankan password_verify walau user tidak ada, agar waktu respons sama
        // (mencegah penebakan username dari selisih waktu).
        $hash = $user['password_hash'] ?? '$2y$10$ADqCMUsEkB9I4a41drieGuTRgM7PYWiacztDpLNQZ6BvmJXIMKy.C';
        $valid = password_verify($password, $hash) && $user !== null && (int) $user['is_active'] === 1;

        Database::execute(
            'INSERT INTO login_attempts (ip, username, success) VALUES (:ip, :u, :s)',
            ['ip' => $request->ip(), 'u' => mb_substr($username, 0, 50), 's' => $valid ? 1 : 0]
        );

        if (!$valid) {
            throw new HttpException(401, 'Username atau password salah.');
        }

        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            Database::execute('UPDATE users SET password_hash = :h WHERE id = :id', [
                'h' => password_hash($password, PASSWORD_DEFAULT),
                'id' => $user['id'],
            ]);
        }

        Database::execute('UPDATE users SET last_login_at = NOW() WHERE id = :id', ['id' => $user['id']]);
        Database::execute(
            'DELETE FROM login_attempts WHERE username = :u AND success = 0',
            ['u' => $username]
        );

        $csrf = Session::login((int) $user['id']);
        $current = Auth::user();

        Response::json([
            'user' => Auth::publicUser($current),
            'csrf_token' => $csrf,
            'session' => Session::status(),
        ]);
    }

    public function logout(Request $request): void
    {
        Session::destroy();
        Response::noContent();
    }

    /** Mengembalikan user saat ini (atau null) beserta token CSRF dan nama aplikasi. */
    public function me(Request $request): void
    {
        $user = Auth::user();
        Response::json([
            'user' => $user ? Auth::publicUser($user) : null,
            'csrf_token' => $user ? Session::csrfToken() : null,
            'app_name' => Settings::get('app_name'),
            'branding' => Branding::info(),
        ]);
    }

    /** GET /api/auth/session — sisa waktu sesi (dipanggil dengan X-Passive: 1, tidak memperpanjang) */
    public function session(Request $request): void
    {
        Auth::require();
        Response::json(Session::status());
    }

    /** POST /api/auth/keepalive — tombol "Tetap masuk" / pengguna sedang aktif di halaman */
    public function keepalive(Request $request): void
    {
        Auth::require();
        Response::json(Session::status());
    }

    public function changePassword(Request $request): void
    {
        $user = Auth::require();
        $current = (string) $request->input('current_password', '');
        $new = (string) $request->input('new_password', '');

        $v = new Validator();
        $v->required('current_password', $current, 'Password lama')
          ->required('new_password', $new, 'Password baru');
        if ($new !== '') {
            $v->length('new_password', $new, 8, 72, 'Password baru');
        }
        $v->assert();

        $hash = (string) Database::value('SELECT password_hash FROM users WHERE id = :id', ['id' => $user['id']]);
        if (!password_verify($current, $hash)) {
            throw HttpException::validation(['current_password' => 'Password lama salah.']);
        }

        Database::execute('UPDATE users SET password_hash = :h WHERE id = :id', [
            'h' => password_hash($new, PASSWORD_DEFAULT),
            'id' => $user['id'],
        ]);

        Response::json(['message' => 'Password berhasil diubah.']);
    }

    private function guardBruteForce(string $username, string $ip): void
    {
        $window = self::LOCK_MINUTES;

        // Bersihkan catatan lama secara berkala.
        if (random_int(1, 50) === 1) {
            Database::execute('DELETE FROM login_attempts WHERE created_at < NOW() - INTERVAL 1 DAY');
        }

        $byUser = (int) Database::value(
            "SELECT COUNT(*) FROM login_attempts
              WHERE username = :u AND success = 0 AND created_at > NOW() - INTERVAL $window MINUTE",
            ['u' => $username]
        );
        $byIp = (int) Database::value(
            "SELECT COUNT(*) FROM login_attempts
              WHERE ip = :ip AND success = 0 AND created_at > NOW() - INTERVAL $window MINUTE",
            ['ip' => $ip]
        );

        if ($byUser >= self::MAX_FAILS_PER_USERNAME || $byIp >= self::MAX_FAILS_PER_IP) {
            throw new HttpException(429, "Terlalu banyak percobaan login gagal. Coba lagi dalam $window menit.");
        }
    }
}
