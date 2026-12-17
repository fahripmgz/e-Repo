<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\Auth;
use App\Services\DocumentAccess;
use App\Services\Trash;
use App\Services\Folders;

final class FolderController
{
    /** GET /api/folders?space=department|personal&department_id= — seluruh folder satu ruang (untuk tree). */
    public function tree(Request $request): void
    {
        $user = Auth::require();
        Session::release();
        $target = $this->targetFromQuery($request, $user, false);

        [$where, $params] = Folders::locationSql($target, 'f', 'l');
        $rows = Database::fetchAll("SELECT f.* FROM folders f WHERE $where ORDER BY f.name", $params);

        Response::json([
            'data' => array_map(static fn ($r) => Folders::present(Folders::normalize($r), $user), $rows),
            'location' => $this->locationInfo($target),
        ]);
    }

    /** GET /api/explorer?space=&department_id=&folder_id= — isi satu folder (subfolder + dokumen yang boleh dilihat). */
    public function explorer(Request $request): void
    {
        $user = Auth::require();
        Session::release();
        $target = $this->targetFromQuery($request, $user, true);

        [$locF, $paramsF] = Folders::locationSql($target, 'f', 'l');
        $folders = Database::fetchAll(
            "SELECT f.*,
                    (SELECT COUNT(*) FROM folders c WHERE c.parent_id = f.id AND c.deleted_at IS NULL) AS subfolder_count
               FROM folders f
              WHERE $locF AND f.parent_id <=> :parent
              ORDER BY f.name",
            $paramsF + ['parent' => $target['folder_id']]
        );

        [$visible, $paramsV] = DocumentAccess::visibleSql($user);
        [$locD, $paramsD] = Folders::locationSql($target, 'd', 'ld');
        $docWhere = "$visible AND $locD AND d.folder_id <=> :folder";
        $docParams = $paramsV + $paramsD + ['folder' => $target['folder_id']];

        // Dokumen dimuat bertahap agar folder berisi ribuan dokumen tetap cepat.
        $limit = min(500, max(20, (int) $request->query('limit', '200')));
        $offset = max(0, (int) $request->query('offset', '0'));
        $docTotal = (int) Database::value("SELECT COUNT(*) FROM documents d WHERE $docWhere", $docParams);
        $docs = Database::fetchAll(
            'SELECT ' . DocumentAccess::SELECT_COLUMNS . ' FROM documents d ' . DocumentAccess::JOINS . "
              WHERE $docWhere
              ORDER BY d.title, d.id
              LIMIT $limit OFFSET $offset",
            $docParams
        );

        $shareMap = DocumentAccess::sharePermissionsFor($user, array_map(static fn ($r) => (int) $r['id'], $docs));

        Response::json([
            'location' => $this->locationInfo($target) + [
                'folder' => $target['folder'] ? Folders::present($target['folder'], $user) : null,
                'breadcrumbs' => Folders::breadcrumbs($target['folder']),
            ],
            'folders' => array_map(static function ($r) use ($user) {
                $f = Folders::normalize($r);
                return Folders::present($f, $user) + ['subfolder_count' => (int) $r['subfolder_count']];
            }, $folders),
            'documents_total' => $docTotal,
            'documents_offset' => $offset,
            'documents' => array_map(
                static fn ($row) => DocumentController::present(
                    $row,
                    DocumentAccess::evaluate($user, $row, $shareMap[(int) $row['id']] ?? [])
                ),
                $docs
            ),
        ]);
    }

    /** POST /api/folders {space, department_id, parent_id, name} */
    public function store(Request $request): void
    {
        $user = Auth::require();
        $name = Folders::validateName($request->string('name'));
        $parent = $request->input('parent_id');
        $dept = $request->input('department_id');

        $target = Folders::resolveTarget(
            $user,
            $request->string('space', 'department') ?: 'department',
            ($dept === null || $dept === '') ? null : (int) $dept,
            ($parent === null || $parent === '') ? null : (int) $parent
        );

        $id = Folders::create($user, $target, $name);
        Response::json(['data' => Folders::present(Folders::find($id), $user)], 201);
    }

    /** PUT /api/folders/{id} {name?, color?, label?} — ganti nama, warna, dan/atau label */
    public function update(Request $request): void
    {
        $user = Auth::require();
        $folder = $this->findManageable($user, $request->param('id'));

        $name = $folder['name'];
        if ($request->has('name')) {
            $name = Folders::validateName($request->string('name'));
            $name = Folders::uniqueName(self::parentTarget($folder), $name, $folder['id']);
        }

        $color = $folder['color'];
        if ($request->has('color')) {
            $color = $request->string('color');
            $color = $color === '' || $color === 'manila' ? null : $color;
            if ($color !== null && !in_array($color, Folders::COLORS, true)) {
                throw HttpException::validation(['color' => 'Warna folder tidak dikenal.']);
            }
        }

        $label = $folder['label'];
        if ($request->has('label')) {
            $label = trim(preg_replace('/[[:cntrl:]]/u', '', $request->string('label')) ?? '');
            if (mb_strlen($label) > Folders::MAX_LABEL) {
                throw HttpException::validation(['label' => 'Label maksimal ' . Folders::MAX_LABEL . ' karakter.']);
            }
            $label = $label === '' ? null : $label;
        }

        Database::execute(
            'UPDATE folders SET name = :n, color = :c, label = :l WHERE id = :id',
            ['n' => $name, 'c' => $color, 'l' => $label, 'id' => $folder['id']]
        );

        Response::json(['data' => Folders::present(Folders::find($folder['id']), $user)]);
    }

    /** DELETE /api/folders/{id} — pindahkan folder beserta isinya ke Sampah */
    public function destroy(Request $request): void
    {
        $user = Auth::require();
        $folder = $this->findManageable($user, $request->param('id'));

        $ids = Folders::descendantIds($folder['id']);
        [$in, $params] = Database::inClause('f', $ids);
        $docs = Database::fetchAll(
            'SELECT ' . DocumentAccess::SELECT_COLUMNS . ' FROM documents d ' . DocumentAccess::JOINS . "
              WHERE d.folder_id IN ($in) AND d.deleted_at IS NULL",
            $params
        );

        $blocked = array_filter($docs, static fn ($d) => !DocumentAccess::evaluate($user, $d, [])['manage']);
        if ($blocked !== []) {
            throw new HttpException(409, sprintf(
                'Folder "%s" berisi %d dokumen milik orang lain yang tidak dapat Anda hapus. Pindahkan atau minta admin menghapusnya.',
                $folder['name'],
                count($blocked)
            ));
        }

        Trash::trashFolder($user, $folder);
        Response::json(['trashed_documents' => count($docs), 'trashed_folders' => count($ids)]);
    }

    // ------------------------------------------------------------------

    /** Lokasi induk sebuah folder, dalam bentuk "target". */
    public static function parentTarget(array $folder): array
    {
        return [
            'space' => $folder['space'],
            'department_id' => $folder['department_id'],
            'owner_id' => $folder['owner_id'],
            'folder_id' => $folder['parent_id'],
            'folder' => null,
            'depth' => $folder['parent_id'] === null ? 0 : Folders::depth($folder['parent_id']),
        ];
    }

    private function findManageable(array $user, int $id): array
    {
        $folder = Folders::find($id);
        if ($folder === null || !Folders::canView($user, $folder)) {
            throw HttpException::notFound('Folder tidak ditemukan.');
        }
        if (!Folders::canManage($user, $folder)) {
            throw HttpException::forbidden('Hanya pembuat folder, admin department, atau super admin yang dapat mengubah folder ini.');
        }
        return $folder;
    }

    private function targetFromQuery(Request $request, array $user, bool $withFolder): array
    {
        $dept = $request->query('department_id');
        $folder = $withFolder ? $request->query('folder_id') : null;
        return Folders::resolveTarget(
            $user,
            $request->query('space', 'department') ?: 'department',
            ($dept === null || $dept === '') ? null : (int) $dept,
            ($folder === null || $folder === '') ? null : (int) $folder
        );
    }

    private function locationInfo(array $target): array
    {
        $dept = null;
        if ($target['department_id'] !== null) {
            $row = Database::fetch('SELECT id, code, name FROM departments WHERE id = :id', ['id' => $target['department_id']]);
            $dept = $row ? ['id' => (int) $row['id'], 'code' => $row['code'], 'name' => $row['name']] : null;
        }
        return ['space' => $target['space'], 'department' => $dept];
    }
}
