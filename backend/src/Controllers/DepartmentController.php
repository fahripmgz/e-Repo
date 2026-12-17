<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\Settings;
use App\Services\Validator;

/** Kelola department — khusus super admin. */
final class DepartmentController
{
    public function index(Request $request): void
    {
        Auth::requireRole('super_admin');
        $rows = Database::fetchAll(
            'SELECT d.*,
                    (SELECT COUNT(*) FROM users u WHERE u.department_id = d.id) AS users_count,
                    (SELECT COUNT(*) FROM documents x WHERE x.department_id = d.id) AS documents_count,
                    (SELECT COALESCE(SUM(x.size_bytes), 0) FROM documents x WHERE x.department_id = d.id) AS storage_bytes
               FROM departments d
              ORDER BY d.name'
        );
        Response::json(['data' => array_map([$this, 'present'], $rows)]);
    }

    public function store(Request $request): void
    {
        Auth::requireRole('super_admin');
        $data = $this->validate($request, null);
        $id = Database::insert(
            'INSERT INTO departments (code, name, max_upload_mb) VALUES (:code, :name, :max)',
            $data
        );
        Response::json(['data' => $this->find($id)], 201);
    }

    public function update(Request $request): void
    {
        Auth::requireRole('super_admin');
        $id = $request->param('id');
        $this->find($id);
        $data = $this->validate($request, $id);
        Database::execute(
            'UPDATE departments SET code = :code, name = :name, max_upload_mb = :max WHERE id = :id',
            $data + ['id' => $id]
        );
        Response::json(['data' => $this->find($id)]);
    }

    public function destroy(Request $request): void
    {
        Auth::requireRole('super_admin');
        $dept = $this->find($request->param('id'));
        if ($dept['users_count'] > 0 || $dept['documents_count'] > 0) {
            throw new HttpException(409, 'Department masih memiliki user atau dokumen, tidak dapat dihapus.');
        }
        Database::execute('DELETE FROM document_shares WHERE target_type = \'department\' AND target_id = :id', ['id' => $dept['id']]);
        Database::execute('DELETE FROM document_requests WHERE target_type = \'department\' AND target_id = :id', ['id' => $dept['id']]);
        Database::execute('DELETE FROM departments WHERE id = :id', ['id' => $dept['id']]);
        Response::noContent();
    }

    private function validate(Request $request, ?int $id): array
    {
        $code = strtoupper($request->string('code'));
        $name = $request->string('name');
        $maxRaw = $request->input('max_upload_mb');
        $max = ($maxRaw === null || $maxRaw === '') ? null : filter_var($maxRaw, FILTER_VALIDATE_INT);
        $hard = Settings::hardLimitMb();

        $v = new Validator();
        $v->required('code', $code, 'Kode')
          ->pattern('code', $code, '/^[A-Z0-9_-]{2,20}$/', 'Kode 2-20 karakter (huruf besar, angka, - atau _).')
          ->required('name', $name, 'Nama');
        if ($name !== '') {
            $v->length('name', $name, 2, 100, 'Nama');
        }
        if ($max === false || ($max !== null && ($max < 1 || $max > $hard))) {
            $v->add('max_upload_mb', "Batas upload harus 1 sampai $hard MB, atau dikosongkan untuk mengikuti batas global.");
        }

        $exists = Database::value(
            'SELECT id FROM departments WHERE code = :code AND id <> :id',
            ['code' => $code, 'id' => $id ?? 0]
        );
        if ($exists !== null) {
            $v->add('code', 'Kode department sudah digunakan.');
        }
        $v->assert();

        return ['code' => $code, 'name' => $name, 'max' => $max];
    }

    private function find(int $id): array
    {
        $row = Database::fetch(
            'SELECT d.*,
                    (SELECT COUNT(*) FROM users u WHERE u.department_id = d.id) AS users_count,
                    (SELECT COUNT(*) FROM documents x WHERE x.department_id = d.id) AS documents_count,
                    (SELECT COALESCE(SUM(x.size_bytes), 0) FROM documents x WHERE x.department_id = d.id) AS storage_bytes
               FROM departments d WHERE d.id = :id',
            ['id' => $id]
        );
        if ($row === null) {
            throw HttpException::notFound('Department tidak ditemukan.');
        }
        return $this->present($row);
    }

    private function present(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'code' => $row['code'],
            'name' => $row['name'],
            'max_upload_mb' => $row['max_upload_mb'] === null ? null : (int) $row['max_upload_mb'],
            'users_count' => (int) $row['users_count'],
            'documents_count' => (int) $row['documents_count'],
            'storage_bytes' => (int) $row['storage_bytes'],
            'created_at' => $row['created_at'],
        ];
    }
}
