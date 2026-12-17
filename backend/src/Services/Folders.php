<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;

/**
 * Aturan folder.
 *
 * Ada dua "ruang" (space):
 *  - department : satu pohon folder per department. Dilihat dan diisi oleh semua anggota department
 *                 (super admin: semua department). Ganti nama / pindah / hapus folder hanya oleh
 *                 pembuat folder, admin department tersebut, atau super admin.
 *  - personal   : "Folder Saya", hanya dapat dilihat dan dikelola pemiliknya.
 *
 * Folder hanya mengatur LETAK dokumen. Siapa yang boleh melihat dokumen tetap ditentukan
 * visibilitas dokumen itu sendiri (lihat DocumentAccess).
 */
final class Folders
{
    public const SPACES = ['department', 'personal'];
    public const MAX_DEPTH = 10;
    public const MAX_NAME = 150;
    public const COLORS = ['manila', 'teal', 'blue', 'green', 'red', 'orange', 'purple', 'gray'];
    public const MAX_LABEL = 30;

    public static function find(int $id): ?array
    {
        $row = Database::fetch('SELECT * FROM folders WHERE id = :id AND deleted_at IS NULL', ['id' => $id]);
        return $row === null ? null : self::normalize($row);
    }

    public static function canView(array $user, array $folder): bool
    {
        if ($folder['space'] === 'personal') {
            return $folder['owner_id'] === $user['id'];
        }
        return Auth::isSuperAdmin($user) || $folder['department_id'] === $user['department_id'];
    }

    public static function canManage(array $user, array $folder): bool
    {
        if ($folder['space'] === 'personal') {
            return $folder['owner_id'] === $user['id'];
        }
        if (Auth::isSuperAdmin($user)) {
            return true;
        }
        $sameDept = $folder['department_id'] === $user['department_id'];
        return $sameDept && ($user['role'] === 'dept_admin' || $folder['created_by'] === $user['id']);
    }

    /**
     * Menentukan & memvalidasi lokasi tujuan (untuk upload, folder baru, paste).
     * User wajib boleh menambah isi di lokasi tersebut.
     *
     * @return array{space: string, department_id: ?int, owner_id: ?int, folder_id: ?int, folder: ?array, depth: int}
     */
    public static function resolveTarget(array $user, string $space, ?int $departmentId, ?int $folderId): array
    {
        if (!in_array($space, self::SPACES, true)) {
            throw HttpException::validation(['space' => 'Lokasi tidak valid.']);
        }

        if ($folderId !== null && $folderId > 0) {
            $folder = self::find($folderId);
            if ($folder === null || !self::canView($user, $folder)) {
                throw HttpException::notFound('Folder tujuan tidak ditemukan.');
            }
            return [
                'space' => $folder['space'],
                'department_id' => $folder['department_id'],
                'owner_id' => $folder['owner_id'],
                'folder_id' => $folder['id'],
                'folder' => $folder,
                'depth' => self::depth($folder['id']),
            ];
        }

        if ($space === 'personal') {
            return ['space' => 'personal', 'department_id' => null, 'owner_id' => $user['id'],
                    'folder_id' => null, 'folder' => null, 'depth' => 0];
        }

        $dept = self::resolveDepartment($user, $departmentId);
        return ['space' => 'department', 'department_id' => $dept, 'owner_id' => null,
                'folder_id' => null, 'folder' => null, 'depth' => 0];
    }

    /** Department yang boleh dibuka user: super admin bebas memilih, yang lain hanya department sendiri. */
    public static function resolveDepartment(array $user, ?int $departmentId): int
    {
        if ($departmentId === null || $departmentId <= 0) {
            return $user['department_id'];
        }
        if ($departmentId !== $user['department_id'] && !Auth::isSuperAdmin($user)) {
            throw HttpException::forbidden('Anda hanya dapat membuka folder department Anda sendiri.');
        }
        if (Database::value('SELECT id FROM departments WHERE id = :id', ['id' => $departmentId]) === null) {
            throw HttpException::notFound('Department tidak ditemukan.');
        }
        return $departmentId;
    }

    /** Kedalaman folder (folder di root = 1). */
    public static function depth(int $folderId): int
    {
        $depth = 0;
        $current = $folderId;
        while ($current !== null && $depth <= self::MAX_DEPTH + 5) {
            $depth++;
            $parent = Database::value('SELECT parent_id FROM folders WHERE id = :id', ['id' => $current]);
            $current = $parent === null ? null : (int) $parent;
        }
        return $depth;
    }

    /** Tinggi subtree (folder tanpa anak = 1). */
    public static function height(int $folderId): int
    {
        $height = 0;
        $level = [$folderId];
        while ($level !== [] && $height <= self::MAX_DEPTH + 5) {
            $height++;
            [$in, $params] = Database::inClause('p', $level);
            $level = array_map('intval', array_column(
                Database::fetchAll("SELECT id FROM folders WHERE parent_id IN ($in) AND deleted_at IS NULL", $params),
                'id'
            ));
        }
        return $height;
    }

    /** ID folder beserta seluruh turunannya. */
    public static function descendantIds(int $folderId): array
    {
        $all = [$folderId];
        $level = [$folderId];
        while ($level !== []) {
            [$in, $params] = Database::inClause('p', $level);
            $level = array_map('intval', array_column(
                Database::fetchAll("SELECT id FROM folders WHERE parent_id IN ($in) AND deleted_at IS NULL", $params),
                'id'
            ));
            $all = array_merge($all, $level);
        }
        return $all;
    }

    /** Jejak folder dari root sampai folder ini (untuk breadcrumb). */
    public static function breadcrumbs(?array $folder): array
    {
        $trail = [];
        $guard = 0;
        while ($folder !== null && $guard++ < 50) {
            array_unshift($trail, ['id' => $folder['id'], 'name' => $folder['name']]);
            $folder = $folder['parent_id'] !== null ? self::find($folder['parent_id']) : null;
        }
        return $trail;
    }

    public static function validateName(string $name): string
    {
        $name = trim(preg_replace('/[\x00-\x1F\x7F\/\\\\]/u', '', $name) ?? '');
        if ($name === '' || $name === '.' || $name === '..') {
            throw HttpException::validation(['name' => 'Nama folder wajib diisi.']);
        }
        if (mb_strlen($name) > self::MAX_NAME) {
            throw HttpException::validation(['name' => 'Nama folder maksimal ' . self::MAX_NAME . ' karakter.']);
        }
        return $name;
    }

    /**
     * Membuat nama unik di antara folder bersaudara: "Laporan", "Laporan (2)", "Laporan (3)" ...
     */
    public static function uniqueName(array $target, string $name, ?int $excludeId = null): string
    {
        $siblings = array_map('mb_strtolower', array_column(Database::fetchAll(
            'SELECT name FROM folders
              WHERE space = :space
                AND department_id <=> :dept AND owner_id <=> :owner
                AND parent_id <=> :parent AND id <> :exclude AND deleted_at IS NULL',
            [
                'space' => $target['space'],
                'dept' => $target['department_id'],
                'owner' => $target['owner_id'],
                'parent' => $target['folder_id'],
                'exclude' => $excludeId ?? 0,
            ]
        ), 'name'));

        if (!in_array(mb_strtolower($name), $siblings, true)) {
            return $name;
        }
        $base = preg_replace('/ \(\d+\)$/u', '', $name) ?? $name;
        for ($i = 2; $i < 1000; $i++) {
            $candidate = mb_substr($base, 0, self::MAX_NAME - 8) . " ($i)";
            if (!in_array(mb_strtolower($candidate), $siblings, true)) {
                return $candidate;
            }
        }
        throw new HttpException(409, 'Terlalu banyak folder dengan nama yang sama.');
    }

    public static function create(array $user, array $target, string $name): int
    {
        if ($target['depth'] + 1 > self::MAX_DEPTH) {
            throw new HttpException(409, 'Folder maksimal ' . self::MAX_DEPTH . ' tingkat.');
        }
        return Database::insert(
            'INSERT INTO folders (space, department_id, owner_id, parent_id, name, created_by)
             VALUES (:space, :dept, :owner, :parent, :name, :creator)',
            [
                'space' => $target['space'],
                'dept' => $target['department_id'],
                'owner' => $target['owner_id'],
                'parent' => $target['folder_id'],
                'name' => self::uniqueName($target, $name),
                'creator' => $user['id'],
            ]
        );
    }

    public static function present(array $folder, array $user): array
    {
        return [
            'id' => $folder['id'],
            'parent_id' => $folder['parent_id'],
            'name' => $folder['name'],
            'space' => $folder['space'],
            'department_id' => $folder['department_id'],
            'color' => $folder['color'] ?? null,
            'label' => $folder['label'] ?? null,
            'created_at' => $folder['created_at'],
            'updated_at' => $folder['updated_at'],
            'can_manage' => self::canManage($user, $folder),
        ];
    }

    public static function normalize(array $row): array
    {
        foreach (['id', 'department_id', 'owner_id', 'parent_id', 'created_by'] as $key) {
            $row[$key] = $row[$key] === null ? null : (int) $row[$key];
        }
        return $row;
    }

    /** Kondisi SQL lokasi (space + department/pemilik) untuk tabel dengan alias tertentu. */
    public static function locationSql(array $target, string $alias, string $prefix): array
    {
        if ($target['space'] === 'personal') {
            return [
                "$alias.deleted_at IS NULL AND $alias.space = 'personal' AND $alias.owner_id = :{$prefix}owner",
                ["{$prefix}owner" => $target['owner_id']],
            ];
        }
        return [
            "$alias.deleted_at IS NULL AND $alias.space = 'department' AND $alias.department_id = :{$prefix}dept",
            ["{$prefix}dept" => $target['department_id']],
        ];
    }
}
