<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Session;

/**
 * User yang sedang login selalu dibaca ulang dari database di setiap request,
 * sehingga perubahan role atau penonaktifan akun langsung berlaku.
 */
final class Auth
{
    public const ROLES = ['super_admin', 'dept_admin', 'user'];

    private static ?array $user = null;
    private static bool $loaded = false;

    public static function user(): ?array
    {
        if (self::$loaded) {
            return self::$user;
        }
        self::$loaded = true;

        $id = Session::userId();
        if ($id === null) {
            return null;
        }

        $user = Database::fetch(
            'SELECT u.id, u.username, u.name, u.email, u.role, u.department_id, u.is_active,
                    d.name AS department_name, d.code AS department_code
               FROM users u
               JOIN departments d ON d.id = u.department_id
              WHERE u.id = :id',
            ['id' => $id]
        );

        if ($user === null || (int) $user['is_active'] !== 1) {
            Session::destroy();
            return null;
        }

        $user['id'] = (int) $user['id'];
        $user['department_id'] = (int) $user['department_id'];
        self::$user = $user;
        return $user;
    }

    public static function require(): array
    {
        $user = self::user();
        if ($user === null) {
            throw new HttpException(401, 'Silakan login terlebih dahulu.');
        }
        return $user;
    }

    public static function requireRole(string ...$roles): array
    {
        $user = self::require();
        if (!in_array($user['role'], $roles, true)) {
            throw HttpException::forbidden();
        }
        return $user;
    }

    public static function isSuperAdmin(array $user): bool
    {
        return $user['role'] === 'super_admin';
    }

    public static function publicUser(array $user): array
    {
        return [
            'id' => $user['id'],
            'username' => $user['username'],
            'name' => $user['name'],
            'email' => $user['email'],
            'role' => $user['role'],
            'department' => [
                'id' => $user['department_id'],
                'name' => $user['department_name'],
                'code' => $user['department_code'],
            ],
        ];
    }
}
