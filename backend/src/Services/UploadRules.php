<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Aturan upload yang berlaku untuk seorang user:
 * batas department (jika di-set super admin) menggantikan batas global,
 * dan keduanya tetap dibatasi oleh hard limit server.
 */
final class UploadRules
{
    public static function forUser(array $user): array
    {
        $globalMb = (int) Settings::get('max_upload_mb');
        $deptMb = Database::value(
            'SELECT max_upload_mb FROM departments WHERE id = :id',
            ['id' => $user['department_id']]
        );

        $effectiveMb = $deptMb !== null ? (int) $deptMb : $globalMb;
        $effectiveMb = max(1, min($effectiveMb, Settings::hardLimitMb()));

        return [
            'max_mb' => $effectiveMb,
            'max_bytes' => $effectiveMb * 1024 * 1024,
            'source' => $deptMb !== null ? 'department' : 'global',
            'allowed_extensions' => Settings::allowedExtensions(),
        ];
    }
}
