<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;

/**
 * Sampah (soft delete).
 *
 * Satu aksi hapus = satu "trash_id". Item yang dipilih user ditandai trash_root = 1,
 * isi folder ikut ditandai dengan trash_id yang sama sehingga bisa dipulihkan utuh.
 *
 * Yang bisa melihat / memulihkan / menghapus permanen sebuah item di Sampah:
 *  - user yang menghapusnya
 *  - pemilik dokumen
 *  - super admin
 *  - admin department untuk item di ruang department-nya
 * Item lebih lama dari "trash_retention_days" dihapus permanen otomatis.
 */
final class Trash
{
    public static function retentionDays(): int
    {
        return max(1, (int) Settings::get('trash_retention_days'));
    }

    // ------------------------------------------------------------------ memindahkan ke sampah

    public static function trashDocument(array $user, int $documentId): void
    {
        $doc = Database::fetch('SELECT owner_id, title FROM documents WHERE id = :id', ['id' => $documentId]);
        if ($doc !== null) {
            Notifications::create(
                [(int) $doc['owner_id']],
                'trash',
                $user['name'] . ' memindahkan "' . $doc['title'] . '" ke Sampah',
                'Anda masih bisa memulihkannya dari menu Sampah selama ' . self::retentionDays() . ' hari.',
                null,
                $documentId,
                $user['id']
            );
        }
        Database::execute(
            'UPDATE documents
                SET deleted_at = NOW(), deleted_by = :u, trash_id = :t, trash_root = 1
              WHERE id = :id AND deleted_at IS NULL',
            ['u' => $user['id'], 't' => self::uuid(), 'id' => $documentId]
        );
    }

    /** Memindahkan folder beserta subfolder & dokumen aktif di dalamnya ke Sampah. */
    public static function trashFolder(array $user, array $folder): void
    {
        $ids = Folders::descendantIds($folder['id']);
        $trashId = self::uuid();
        [$in, $params] = Database::inClause('f', $ids);

        // Beri tahu pemilik dokumen di dalam folder (selain yang menghapus).
        $owners = array_column(Database::fetchAll(
            "SELECT DISTINCT owner_id FROM documents WHERE folder_id IN ($in) AND deleted_at IS NULL",
            $params
        ), 'owner_id');
        Notifications::create(
            $owners,
            'trash',
            $user['name'] . ' memindahkan folder "' . $folder['name'] . '" ke Sampah',
            'Dokumen Anda di dalam folder ini ikut dipindahkan. Masih bisa dipulihkan selama ' . self::retentionDays() . ' hari.',
            null,
            null,
            $user['id']
        );

        Database::transaction(static function () use ($user, $folder, $trashId, $in, $params) {
            Database::execute(
                "UPDATE documents
                    SET deleted_at = NOW(), deleted_by = :u, trash_id = :t, trash_root = 0
                  WHERE folder_id IN ($in) AND deleted_at IS NULL",
                $params + ['u' => $user['id'], 't' => $trashId]
            );
            Database::execute(
                "UPDATE folders
                    SET deleted_at = NOW(), deleted_by = :u, trash_id = :t, trash_root = (id = :root)
                  WHERE id IN ($in) AND deleted_at IS NULL",
                $params + ['u' => $user['id'], 't' => $trashId, 'root' => $folder['id']]
            );
        });
    }

    // ------------------------------------------------------------------ daftar

    public static function list(array $user): array
    {
        self::purgeExpired();
        [$scopeD, $paramsD] = self::scopeSql($user, 'd', 'a');
        [$scopeF, $paramsF] = self::scopeSql($user, 'f', 'b');
        $days = self::retentionDays();

        $docs = Database::fetchAll(
            "SELECT d.id, d.title AS name, d.extension, d.size_bytes, d.space, d.department_id, d.deleted_at,
                    d.trash_id, dep.name AS department_name, fo.name AS folder_name, u.name AS deleted_by_name,
                    o.name AS owner_name, d.deleted_at + INTERVAL $days DAY AS expires_at
               FROM documents d
               JOIN departments dep ON dep.id = d.department_id
               JOIN users o ON o.id = d.owner_id
               LEFT JOIN folders fo ON fo.id = d.folder_id
               LEFT JOIN users u ON u.id = d.deleted_by
              WHERE d.trash_root = 1 AND d.deleted_at IS NOT NULL AND $scopeD",
            $paramsD
        );
        $folders = Database::fetchAll(
            "SELECT f.id, f.name, f.space, f.department_id, f.deleted_at, f.trash_id,
                    dep.name AS department_name, p.name AS folder_name, u.name AS deleted_by_name,
                    f.deleted_at + INTERVAL $days DAY AS expires_at,
                    (SELECT COUNT(*) FROM documents x WHERE x.trash_id = f.trash_id) AS documents_count,
                    (SELECT COALESCE(SUM(x.size_bytes), 0) FROM documents x WHERE x.trash_id = f.trash_id) AS size_bytes
               FROM folders f
               LEFT JOIN departments dep ON dep.id = f.department_id
               LEFT JOIN folders p ON p.id = f.parent_id
               LEFT JOIN users u ON u.id = f.deleted_by
              WHERE f.trash_root = 1 AND f.deleted_at IS NOT NULL AND $scopeF",
            $paramsF
        );

        $items = [];
        foreach ($folders as $f) {
            $items[] = self::present('folder', $f) + ['documents_count' => (int) $f['documents_count']];
        }
        foreach ($docs as $d) {
            $items[] = self::present('document', $d) + ['extension' => $d['extension'], 'owner_name' => $d['owner_name']];
        }
        usort($items, static fn ($a, $b) => strcmp($b['deleted_at'], $a['deleted_at']));
        return $items;
    }

    // ------------------------------------------------------------------ pulihkan & hapus permanen

    public static function restore(array $user, string $type, int $id): void
    {
        $item = self::findRoot($user, $type, $id);

        Database::transaction(static function () use ($type, $item, $user) {
            if ($type === 'document') {
                // Kembalikan ke folder asal bila folder itu masih ada; jika tidak, ke root ruangnya.
                if ($item['folder_id'] !== null && Folders::find((int) $item['folder_id']) === null) {
                    Database::execute('UPDATE documents SET folder_id = NULL WHERE id = :id', ['id' => $item['id']]);
                }
            } else {
                $parent = $item['parent_id'] === null ? null : Folders::find((int) $item['parent_id']);
                $target = [
                    'space' => $item['space'],
                    'department_id' => $item['department_id'] === null ? null : (int) $item['department_id'],
                    'owner_id' => $item['owner_id'] === null ? null : (int) $item['owner_id'],
                    'folder_id' => $parent ? $parent['id'] : null,
                ];
                $name = Folders::uniqueName($target, $item['name']);
                Database::execute(
                    'UPDATE folders SET parent_id = :p, name = :n WHERE id = :id',
                    ['p' => $target['folder_id'], 'n' => $name, 'id' => $item['id']]
                );
            }

            $owners = array_column(Database::fetchAll(
                'SELECT DISTINCT owner_id FROM documents WHERE trash_id = :t', ['t' => $item['trash_id']]
            ), 'owner_id');
            Notifications::create(
                $owners,
                'restore',
                '"' . $item[$type === 'document' ? 'title' : 'name'] . '" dipulihkan dari Sampah',
                null,
                $type === 'document' ? '/documents/' . $item['id'] : null,
                $type === 'document' ? (int) $item['id'] : null,
                $user['id']
            );

            $clear = 'SET deleted_at = NULL, deleted_by = NULL, trash_id = NULL, trash_root = 0 WHERE trash_id = :t';
            Database::execute("UPDATE folders $clear", ['t' => $item['trash_id']]);
            Database::execute("UPDATE documents $clear", ['t' => $item['trash_id']]);
        });
    }

    public static function purge(array $user, string $type, int $id): void
    {
        $item = self::findRoot($user, $type, $id);
        self::purgeTrashId((string) $item['trash_id']);
    }

    /** Menghapus permanen semua item Sampah yang boleh dikelola user. */
    public static function purgeAll(array $user): int
    {
        $count = 0;
        foreach (self::list($user) as $item) {
            self::purgeTrashId($item['trash_id']);
            $count++;
        }
        return $count;
    }

    public static function purgeExpired(): void
    {
        $days = self::retentionDays();
        $ids = array_unique(array_merge(
            array_column(Database::fetchAll(
                "SELECT trash_id FROM documents WHERE trash_root = 1 AND deleted_at < NOW() - INTERVAL $days DAY"
            ), 'trash_id'),
            array_column(Database::fetchAll(
                "SELECT trash_id FROM folders WHERE trash_root = 1 AND deleted_at < NOW() - INTERVAL $days DAY"
            ), 'trash_id')
        ));
        foreach ($ids as $trashId) {
            self::purgeTrashId((string) $trashId);
        }
    }

    private static function purgeTrashId(string $trashId): void
    {
        $docs = Database::fetchAll('SELECT id, stored_path FROM documents WHERE trash_id = :t', ['t' => $trashId]);
        $folderIds = array_map('intval', array_column(
            Database::fetchAll('SELECT id FROM folders WHERE trash_id = :t', ['t' => $trashId]),
            'id'
        ));

        Database::transaction(static function () use ($trashId, $folderIds) {
            Database::execute('DELETE FROM documents WHERE trash_id = :t', ['t' => $trashId]);
            if ($folderIds !== []) {
                // Dokumen yang dihapus terpisah sebelumnya tetapi masih "tinggal" di folder ini
                // dilepas ke root, agar tetap bisa dipulihkan dari Sampah.
                [$in, $params] = Database::inClause('f', $folderIds);
                Database::execute("UPDATE documents SET folder_id = NULL WHERE folder_id IN ($in)", $params);
                Database::execute("UPDATE folders SET parent_id = NULL WHERE parent_id IN ($in) AND trash_id <> :t", $params + ['t' => $trashId]);
                Database::execute('DELETE FROM folders WHERE trash_id = :t AND trash_root = 1', ['t' => $trashId]);
                Database::execute('DELETE FROM folders WHERE trash_id = :t', ['t' => $trashId]);
            }
        });

        foreach ($docs as $doc) {
            FileStorage::delete((string) $doc['stored_path']);
        }
    }

    // ------------------------------------------------------------------ bantuan

    private static function findRoot(array $user, string $type, int $id): array
    {
        if (!in_array($type, ['document', 'folder'], true)) {
            throw HttpException::validation(['type' => 'Tipe item tidak dikenal.']);
        }
        $table = $type === 'document' ? 'documents' : 'folders';
        $alias = $type === 'document' ? 'd' : 'f';
        [$scope, $params] = self::scopeSql($user, $alias, 'c');
        $row = Database::fetch(
            "SELECT $alias.* FROM $table $alias
              WHERE $alias.id = :id AND $alias.trash_root = 1 AND $alias.deleted_at IS NOT NULL AND $scope",
            $params + ['id' => $id]
        );
        if ($row === null) {
            throw HttpException::notFound('Item tidak ditemukan di Sampah.');
        }
        return $row;
    }

    private static function scopeSql(array $user, string $alias, string $prefix): array
    {
        if (Auth::isSuperAdmin($user)) {
            return ['1 = 1', []];
        }
        $sql = "($alias.deleted_by = :{$prefix}u";
        $params = ["{$prefix}u" => $user['id']];
        if ($alias === 'd') {
            // Pemilik dokumen selalu bisa melihat & memulihkan dokumennya dari Sampah.
            $sql .= " OR $alias.owner_id = :{$prefix}o";
            $params["{$prefix}o"] = $user['id'];
        }
        if ($user['role'] === 'dept_admin') {
            $sql .= " OR ($alias.space = 'department' AND $alias.department_id = :{$prefix}d)";
            $params["{$prefix}d"] = $user['department_id'];
        }
        return [$sql . ')', $params];
    }

    private static function present(string $type, array $row): array
    {
        return [
            'type' => $type,
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'trash_id' => $row['trash_id'],
            'location' => ($row['space'] === 'personal' ? 'Folder Saya' : ($row['department_name'] ?? '-'))
                . ($row['folder_name'] ? ' / ' . $row['folder_name'] : ''),
            'size_bytes' => (int) $row['size_bytes'],
            'deleted_by' => $row['deleted_by_name'],
            'deleted_at' => $row['deleted_at'],
            'expires_at' => $row['expires_at'],
        ];
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
