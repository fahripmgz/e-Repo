<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;

/**
 * SATU-SATUNYA tempat aturan hak akses dokumen. Semua endpoint dokumen wajib lewat sini.
 *
 * Visibilitas:
 *  - private    : hanya pemilik
 *  - department : semua anggota department pemilik dokumen
 *  - shared     : department / user tertentu yang dipilih (izin view atau download)
 *  - public     : semua user yang login
 *
 * Selalu boleh mengelola (lihat, unduh, ubah, hapus):
 *  - pemilik dokumen
 *  - super admin
 *  - admin department untuk dokumen milik department-nya
 */
final class DocumentAccess
{
    public const VISIBILITIES = ['private', 'department', 'shared', 'public'];

    /** Kolom & join standar saat mengambil dokumen untuk ditampilkan. */
    public const SELECT_COLUMNS = 'd.*, u.name AS owner_name, dep.name AS department_name, fo.name AS folder_name';
    public const JOINS = 'JOIN users u ON u.id = d.owner_id
                          JOIN departments dep ON dep.id = d.department_id
                          LEFT JOIN folders fo ON fo.id = d.folder_id';

    /**
     * @param list<string> $sharePermissions izin dari share yang cocok untuk user ini ('view'/'download')
     * @return array{view: bool, download: bool, manage: bool}
     */
    public static function evaluate(array $user, array $doc, array $sharePermissions): array
    {
        $isOwner = (int) $doc['owner_id'] === $user['id'];
        $sameDept = (int) $doc['department_id'] === $user['department_id'];

        // Admin department tidak ikut mengelola dokumen yang disimpan di "Folder Saya" anggotanya.
        $inDepartmentSpace = ($doc['space'] ?? 'department') === 'department';

        $manage = Auth::isSuperAdmin($user)
            || $isOwner
            || ($user['role'] === 'dept_admin' && $sameDept && $inDepartmentSpace);

        $visibility = $doc['visibility'];
        $view = $manage
            || $visibility === 'public'
            || ($visibility === 'department' && $sameDept)
            || ($visibility === 'shared' && $sharePermissions !== []);

        $download = $manage
            || ($view && in_array($visibility, ['public', 'department'], true) && (int) $doc['allow_download'] === 1)
            || ($visibility === 'shared' && in_array('download', $sharePermissions, true));

        return ['view' => $view, 'download' => $download, 'manage' => $manage];
    }

    /**
     * Izin share yang berlaku untuk user, dikelompokkan per dokumen.
     *
     * @param list<int> $documentIds
     * @return array<int, list<string>>
     */
    public static function sharePermissionsFor(array $user, array $documentIds): array
    {
        if ($documentIds === []) {
            return [];
        }
        [$in, $params] = Database::inClause('doc', $documentIds);
        $rows = Database::fetchAll(
            "SELECT document_id, permission FROM document_shares
              WHERE document_id IN ($in)
                AND ((target_type = 'user' AND target_id = :uid)
                  OR (target_type = 'department' AND target_id = :dept))",
            $params + ['uid' => $user['id'], 'dept' => $user['department_id']]
        );
        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['document_id']][] = $row['permission'];
        }
        return $result;
    }

    /**
     * Kondisi SQL "dokumen yang boleh dilihat user", agar daftar dokumen
     * difilter di database (tidak pernah mengirim data yang tidak berhak).
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    public static function visibleSql(array $user): array
    {
        if (Auth::isSuperAdmin($user)) {
            return ['d.deleted_at IS NULL', []];
        }

        $parts = [
            'd.owner_id = :acc_uid',
            "d.visibility = 'public'",
            "(d.visibility = 'department' AND d.department_id = :acc_dept)",
            "(d.visibility = 'shared' AND EXISTS (
                SELECT 1 FROM document_shares s
                 WHERE s.document_id = d.id
                   AND ((s.target_type = 'user' AND s.target_id = :acc_uid2)
                     OR (s.target_type = 'department' AND s.target_id = :acc_dept2))))",
        ];
        $params = [
            'acc_uid' => $user['id'],
            'acc_dept' => $user['department_id'],
            'acc_uid2' => $user['id'],
            'acc_dept2' => $user['department_id'],
        ];

        if ($user['role'] === 'dept_admin') {
            $parts[] = "(d.department_id = :acc_dept3 AND d.space = 'department')";
            $params['acc_dept3'] = $user['department_id'];
        }

        // Dokumen di Sampah tidak pernah ikut tampil.
        return ['(d.deleted_at IS NULL AND (' . implode(' OR ', $parts) . '))', $params];
    }

    /**
     * Filter untuk tab di halaman daftar dokumen.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    public static function scopeSql(array $user, string $scope): array
    {
        [$visible, $params] = self::visibleSql($user);

        return match ($scope) {
            'mine' => ['d.deleted_at IS NULL AND d.owner_id = :s_uid', ['s_uid' => $user['id']]],
            'department' => [
                "$visible AND d.department_id = :s_dept AND d.owner_id <> :s_uid",
                $params + ['s_dept' => $user['department_id'], 's_uid' => $user['id']],
            ],
            'shared' => [
                "d.deleted_at IS NULL AND d.visibility = 'shared' AND d.owner_id <> :s_uid AND EXISTS (
                    SELECT 1 FROM document_shares s2
                     WHERE s2.document_id = d.id
                       AND ((s2.target_type = 'user' AND s2.target_id = :s_uid2)
                         OR (s2.target_type = 'department' AND s2.target_id = :s_dept)))",
                ['s_uid' => $user['id'], 's_uid2' => $user['id'], 's_dept' => $user['department_id']],
            ],
            'public' => ["d.deleted_at IS NULL AND d.visibility = 'public'", []],
            'all', 'accessible' => [$visible, $params],
            default => throw HttpException::validation(['scope' => 'Scope tidak dikenal.']),
        };
    }

    /**
     * Memuat satu dokumen beserta izinnya. Dokumen yang tidak boleh dilihat
     * dilaporkan sebagai 404 agar keberadaannya tidak bocor.
     *
     * @return array{0: array, 1: array{view: bool, download: bool, manage: bool}}
     */
    public static function load(array $user, int $id): array
    {
        $doc = Database::fetch(
            'SELECT ' . self::SELECT_COLUMNS . '
               FROM documents d ' . self::JOINS . '
              WHERE d.id = :id AND d.deleted_at IS NULL',
            ['id' => $id]
        );
        if ($doc === null) {
            throw HttpException::notFound('Dokumen tidak ditemukan.');
        }
        $shares = self::sharePermissionsFor($user, [$id])[$id] ?? [];
        $perm = self::evaluate($user, $doc, $shares);
        if (!$perm['view']) {
            throw HttpException::notFound('Dokumen tidak ditemukan.');
        }
        return [$doc, $perm];
    }
}
