<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\DocumentAccess;
use App\Services\FileStorage;
use App\Services\Folders;
use Throwable;

/**
 * Copy / cut-paste / drag & drop dokumen dan folder.
 *
 * Aturan:
 *  - Pindah dokumen  : butuh hak kelola dokumen. Ke "Folder Saya" hanya untuk dokumen milik sendiri.
 *                      Pindah antar department hanya oleh super admin.
 *  - Pindah folder   : butuh hak kelola folder, dan hanya di dalam ruang yang sama.
 *  - Salin dokumen   : butuh izin UNDUH (dokumen "hanya lihat" tidak bisa disalin).
 *                      Salinan menjadi milik user yang menyalin.
 *  - Salin folder    : menyalin subfolder & dokumen yang boleh diunduh; sisanya dilewati.
 */
final class ClipboardController
{
    private const MAX_ITEMS = 200;
    private const MAX_COPY_DOCUMENTS = 500;

    private int $copiedDocuments = 0;
    private int $skippedInside = 0;

    /** POST /api/clipboard/paste {mode: copy|move, items: [{type, id}], target: {space, department_id, folder_id}} */
    public function paste(Request $request): void
    {
        $user = Auth::require();
        $mode = $request->string('mode');
        $items = $request->input('items', []);
        $t = $request->input('target', []);

        if (!in_array($mode, ['copy', 'move'], true)) {
            throw HttpException::validation(['mode' => 'Mode harus copy atau move.']);
        }
        if (!is_array($items) || $items === [] || count($items) > self::MAX_ITEMS) {
            throw HttpException::validation(['items' => 'Pilih 1 sampai ' . self::MAX_ITEMS . ' item.']);
        }
        if (!is_array($t)) {
            throw HttpException::validation(['target' => 'Lokasi tujuan tidak valid.']);
        }

        $target = Folders::resolveTarget(
            $user,
            (string) ($t['space'] ?? 'department'),
            empty($t['department_id']) ? null : (int) $t['department_id'],
            empty($t['folder_id']) ? null : (int) $t['folder_id']
        );

        $done = 0;
        $skipped = [];
        foreach ($items as $item) {
            $type = is_array($item) ? ($item['type'] ?? '') : '';
            $id = is_array($item) ? (int) ($item['id'] ?? 0) : 0;
            try {
                match ([$mode, $type]) {
                    ['move', 'document'] => $this->moveDocument($user, $id, $target),
                    ['move', 'folder'] => $this->moveFolder($user, $id, $target),
                    ['copy', 'document'] => $this->copyDocument($user, $id, $target),
                    ['copy', 'folder'] => $this->copyFolder($user, $id, $target),
                    default => throw HttpException::validation(['items' => 'Tipe item tidak dikenal.']),
                };
                $done++;
            } catch (HttpException $e) {
                // Jangan bocorkan nama item yang memang tidak boleh dilihat user.
                $name = $e->status === 404 ? null : $this->nameOf($type, $id);
                $skipped[] = ['type' => $type, 'id' => $id, 'name' => $name, 'reason' => $e->getMessage()];
            }
        }

        Response::json([
            'done' => $done,
            'skipped' => $skipped,
            'copied_documents' => $this->copiedDocuments,
            'skipped_inside_folders' => $this->skippedInside,
        ]);
    }

    // ------------------------------------------------------------------ pindah

    private function moveDocument(array $user, int $id, array $target): void
    {
        [$doc, $perm] = DocumentAccess::load($user, $id);
        if (!$perm['manage']) {
            throw HttpException::forbidden('Anda tidak berhak memindahkan dokumen ini.');
        }

        if ($target['space'] === 'personal') {
            if ((int) $doc['owner_id'] !== $user['id']) {
                throw HttpException::forbidden('Hanya dokumen milik Anda yang dapat dipindah ke Folder Saya.');
            }
            $department = (int) $doc['department_id'];
        } else {
            $department = (int) $target['department_id'];
            if ($department !== (int) $doc['department_id'] && !Auth::isSuperAdmin($user)) {
                throw HttpException::forbidden('Dokumen tidak dapat dipindah ke department lain.');
            }
        }

        Database::execute(
            'UPDATE documents SET space = :space, folder_id = :folder, department_id = :dept WHERE id = :id',
            ['space' => $target['space'], 'folder' => $target['folder_id'], 'dept' => $department, 'id' => $id]
        );
    }

    private function moveFolder(array $user, int $id, array $target): void
    {
        $folder = $this->findViewable($user, $id);
        if (!Folders::canManage($user, $folder)) {
            throw HttpException::forbidden('Hanya pembuat folder, admin department, atau super admin yang dapat memindahkan folder ini.');
        }
        $this->assertSameSpace($folder, $target, 'dipindahkan');

        if ($target['folder_id'] !== null && in_array($target['folder_id'], Folders::descendantIds($folder['id']), true)) {
            throw new HttpException(409, 'Folder tidak dapat dipindahkan ke dalam dirinya sendiri.');
        }
        if ($target['folder_id'] === $folder['parent_id']) {
            return; // sudah di lokasi tujuan
        }
        if ($target['depth'] + Folders::height($folder['id']) > Folders::MAX_DEPTH) {
            throw new HttpException(409, 'Hasil pemindahan melebihi batas ' . Folders::MAX_DEPTH . ' tingkat folder.');
        }

        $name = Folders::uniqueName($target, $folder['name'], $folder['id']);
        Database::execute(
            'UPDATE folders SET parent_id = :parent, name = :name WHERE id = :id',
            ['parent' => $target['folder_id'], 'name' => $name, 'id' => $folder['id']]
        );
    }

    // ------------------------------------------------------------------ salin

    private function copyDocument(array $user, int $id, array $target): void
    {
        if ($this->copiedDocuments >= self::MAX_COPY_DOCUMENTS) {
            throw new HttpException(413, 'Maksimal ' . self::MAX_COPY_DOCUMENTS . ' dokumen per sekali salin.');
        }

        [$doc, $perm] = DocumentAccess::load($user, $id);
        if (!$perm['download']) {
            throw HttpException::forbidden('Dokumen ini hanya boleh dilihat, tidak dapat disalin.');
        }

        $sameFolder = $doc['space'] === $target['space']
            && ($doc['folder_id'] === null ? null : (int) $doc['folder_id']) === $target['folder_id']
            && ($target['space'] === 'personal'
                ? (int) $doc['owner_id'] === $target['owner_id']
                : (int) $doc['department_id'] === $target['department_id']);

        $title = $sameFolder ? mb_substr($doc['title'], 0, 189) . ' (salinan)' : $doc['title'];
        DocumentController::assertNotQuarantined($doc);
        $stored = FileStorage::copy((string) $doc['stored_path']);

        try {
            Database::insert(
                'INSERT INTO documents
                    (title, description, owner_id, department_id, space, folder_id, visibility, allow_download,
                     original_name, stored_path, extension, mime_type, size_bytes, sha256, scan_status, scanned_at)
                 VALUES
                    (:title, :description, :owner, :dept, :space, :folder, :visibility, 1,
                     :original, :stored, :ext, :mime, :size, :sha, :scan, :scanned)',
                [
                    'title' => $title,
                    'description' => $doc['description'],
                    'owner' => $user['id'],
                    'dept' => $target['space'] === 'department' ? $target['department_id'] : $user['department_id'],
                    'space' => $target['space'],
                    'folder' => $target['folder_id'],
                    // Salinan di folder department terlihat oleh anggota department; di Folder Saya bersifat private.
                    'visibility' => $target['space'] === 'department' ? 'department' : 'private',
                    'original' => $doc['original_name'],
                    'stored' => $stored,
                    'ext' => $doc['extension'],
                    'mime' => $doc['mime_type'],
                    'size' => (int) $doc['size_bytes'],
                    'sha' => $doc['sha256'],
                    'scan' => $doc['scan_status'],
                    'scanned' => $doc['scanned_at'],
                ]
            );
        } catch (Throwable $e) {
            FileStorage::delete($stored);
            throw $e;
        }
        $this->copiedDocuments++;
    }

    private function copyFolder(array $user, int $id, array $target): void
    {
        $folder = $this->findViewable($user, $id);

        $sameSpace = $folder['space'] === $target['space']
            && $folder['department_id'] === $target['department_id']
            && $folder['owner_id'] === $target['owner_id'];
        if ($sameSpace && $target['folder_id'] !== null
            && in_array($target['folder_id'], Folders::descendantIds($folder['id']), true)) {
            throw new HttpException(409, 'Folder tidak dapat disalin ke dalam dirinya sendiri.');
        }
        if ($target['depth'] + Folders::height($folder['id']) > Folders::MAX_DEPTH) {
            throw new HttpException(409, 'Hasil penyalinan melebihi batas ' . Folders::MAX_DEPTH . ' tingkat folder.');
        }

        $this->copyFolderInto($user, $folder, $target);
    }

    private function copyFolderInto(array $user, array $folder, array $target): void
    {
        $newId = Folders::create($user, $target, $folder['name']);
        Database::execute(
            'UPDATE folders SET color = :c, label = :l WHERE id = :id',
            ['c' => $folder['color'] ?? null, 'l' => $folder['label'] ?? null, 'id' => $newId]
        );
        $inner = [
            'space' => $target['space'],
            'department_id' => $target['department_id'],
            'owner_id' => $target['owner_id'],
            'folder_id' => $newId,
            'folder' => null,
            'depth' => $target['depth'] + 1,
        ];

        $docIds = array_map('intval', array_column(
            Database::fetchAll('SELECT id FROM documents WHERE folder_id = :f AND deleted_at IS NULL ORDER BY id', ['f' => $folder['id']]),
            'id'
        ));
        foreach ($docIds as $docId) {
            try {
                $this->copyDocument($user, $docId, $inner);
            } catch (HttpException $e) {
                if ($e->status === 413) {
                    throw $e;
                }
                $this->skippedInside++; // tidak boleh dilihat / hanya lihat
            }
        }

        $children = Database::fetchAll('SELECT * FROM folders WHERE parent_id = :p AND deleted_at IS NULL ORDER BY name', ['p' => $folder['id']]);
        foreach ($children as $child) {
            $this->copyFolderInto($user, Folders::normalize($child), $inner);
        }
    }

    // ------------------------------------------------------------------ bantuan

    private function findViewable(array $user, int $id): array
    {
        $folder = Folders::find($id);
        if ($folder === null || !Folders::canView($user, $folder)) {
            throw HttpException::notFound('Folder tidak ditemukan.');
        }
        return $folder;
    }

    private function assertSameSpace(array $folder, array $target, string $verb): void
    {
        $same = $folder['space'] === $target['space']
            && $folder['department_id'] === $target['department_id']
            && $folder['owner_id'] === $target['owner_id'];
        if (!$same) {
            throw new HttpException(409, "Folder hanya bisa $verb di dalam ruang yang sama. Gunakan Salin untuk memindahkan isinya ke ruang lain.");
        }
    }

    private function nameOf(string $type, int $id): ?string
    {
        $value = match ($type) {
            'document' => Database::value('SELECT title FROM documents WHERE id = :id', ['id' => $id]),
            'folder' => Database::value('SELECT name FROM folders WHERE id = :id', ['id' => $id]),
            default => null,
        };
        return $value === null ? null : (string) $value;
    }
}
