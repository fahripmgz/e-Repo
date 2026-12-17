<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\Validator;

/**
 * Kelola user.
 *  - Super admin  : semua user, semua role, semua department.
 *  - Admin dept.  : hanya user ber-role "user" di department-nya sendiri.
 */
final class UserController
{
    public function index(Request $request): void
    {
        $actor = Auth::requireRole('super_admin', 'dept_admin');

        $where = ['1 = 1'];
        $params = [];
        if ($actor['role'] === 'dept_admin') {
            $where[] = 'u.department_id = :own_dept';
            $params['own_dept'] = $actor['department_id'];
        } elseif (($dept = (int) $request->query('department_id', '0')) > 0) {
            $where[] = 'u.department_id = :dept';
            $params['dept'] = $dept;
        }

        $q = trim((string) $request->query('q', ''));
        if ($q !== '') {
            $like = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%';
            $where[] = '(u.name LIKE :q1 OR u.username LIKE :q2 OR u.email LIKE :q3)';
            $params += ['q1' => $like, 'q2' => $like, 'q3' => $like];
        }

        $rows = Database::fetchAll(
            'SELECT u.id, u.username, u.name, u.email, u.role, u.department_id, u.is_active,
                    u.last_login_at, u.created_at, d.name AS department_name,
                    (SELECT COUNT(*) FROM documents x WHERE x.owner_id = u.id) AS documents_count
               FROM users u
               JOIN departments d ON d.id = u.department_id
              WHERE ' . implode(' AND ', $where) . '
              ORDER BY u.name',
            $params
        );

        Response::json(['data' => array_map([$this, 'present'], $rows)]);
    }

    public function store(Request $request): void
    {
        $actor = Auth::requireRole('super_admin', 'dept_admin');
        $data = $this->validate($request, $actor, null);

        $id = Database::insert(
            'INSERT INTO users (username, name, email, password_hash, role, department_id, is_active)
             VALUES (:username, :name, :email, :hash, :role, :dept, :active)',
            [
                'username' => $data['username'],
                'name' => $data['name'],
                'email' => $data['email'],
                'hash' => password_hash((string) $data['password'], PASSWORD_DEFAULT),
                'role' => $data['role'],
                'dept' => $data['department_id'],
                'active' => $data['is_active'] ? 1 : 0,
            ]
        );

        Response::json(['data' => $this->find($id)], 201);
    }

    public function update(Request $request): void
    {
        $actor = Auth::requireRole('super_admin', 'dept_admin');
        $target = $this->findManageable($actor, $request->param('id'));
        $data = $this->validate($request, $actor, $target);

        $this->guardSelfAndLastAdmin($actor, $target, $data['role'], $data['is_active']);

        $sql = 'UPDATE users SET username = :username, name = :name, email = :email,
                       role = :role, department_id = :dept, is_active = :active';
        $params = [
            'username' => $data['username'],
            'name' => $data['name'],
            'email' => $data['email'],
            'role' => $data['role'],
            'dept' => $data['department_id'],
            'active' => $data['is_active'] ? 1 : 0,
            'id' => $target['id'],
        ];
        if ($data['password'] !== null) {
            $sql .= ', password_hash = :hash';
            $params['hash'] = password_hash($data['password'], PASSWORD_DEFAULT);
        }
        Database::execute($sql . ' WHERE id = :id', $params);

        Response::json(['data' => $this->find($target['id'])]);
    }

    public function destroy(Request $request): void
    {
        $actor = Auth::requireRole('super_admin', 'dept_admin');
        $target = $this->findManageable($actor, $request->param('id'));

        if ($target['id'] === $actor['id']) {
            throw new HttpException(409, 'Anda tidak dapat menghapus akun sendiri.');
        }
        if ($target['documents_count'] > 0) {
            throw new HttpException(409, 'User masih memiliki dokumen. Nonaktifkan akun ini sebagai gantinya.');
        }
        $this->guardSelfAndLastAdmin($actor, $target, 'user', false);

        Database::execute('DELETE FROM document_shares WHERE target_type = \'user\' AND target_id = :id', ['id' => $target['id']]);
        Database::execute('DELETE FROM document_requests WHERE target_type = \'user\' AND target_id = :id', ['id' => $target['id']]);
        Database::execute('DELETE FROM users WHERE id = :id', ['id' => $target['id']]);
        Response::noContent();
    }

    /** Daftar ringkas department & user aktif untuk fitur berbagi dokumen (semua user login). */
    public function directory(Request $request): void
    {
        Auth::require();
        $departments = Database::fetchAll('SELECT id, code, name FROM departments ORDER BY name');
        $users = Database::fetchAll(
            'SELECT u.id, u.name, u.username, u.email, d.name AS department_name
               FROM users u JOIN departments d ON d.id = u.department_id
              WHERE u.is_active = 1
              ORDER BY u.name'
        );
        Response::json([
            'departments' => array_map(static fn ($d) => ['id' => (int) $d['id'], 'code' => $d['code'], 'name' => $d['name']], $departments),
            'users' => array_map(static fn ($u) => [
                'id' => (int) $u['id'],
                'name' => $u['name'],
                'username' => $u['username'],
                'email' => $u['email'],
                'department_name' => $u['department_name'],
            ], $users),
        ]);
    }

    // ------------------------------------------------------------------

    private function validate(Request $request, array $actor, ?array $target): array
    {
        $isCreate = $target === null;
        $username = mb_strtolower($request->string('username'));
        $name = $request->string('name');
        $email = $request->string('email');
        $password = (string) $request->input('password', '');
        $role = $request->string('role', 'user');
        $deptId = (int) $request->input('department_id', 0);
        $active = filter_var($request->input('is_active', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;

        // Admin department hanya boleh mengelola user biasa di department-nya sendiri.
        if ($actor['role'] === 'dept_admin') {
            $deptId = $actor['department_id'];
            if ($target !== null && $target['id'] === $actor['id']) {
                $role = 'dept_admin';
            } else {
                $role = 'user';
            }
        }

        $v = new Validator();
        $v->required('username', $username, 'Username')
          ->pattern('username', $username, '/^[a-z0-9._-]{3,50}$/', 'Username 3-50 karakter (huruf kecil, angka, titik, - atau _).')
          ->required('name', $name, 'Nama');
        if ($name !== '') {
            $v->length('name', $name, 2, 100, 'Nama');
        }
        $v->email('email', $email);
        if (mb_strlen($email) > 150) {
            $v->add('email', 'Email maksimal 150 karakter.');
        }
        $v->in('role', $role, Auth::ROLES, 'Role');

        if ($isCreate || $password !== '') {
            $v->required('password', $password, 'Password');
            if ($password !== '') {
                $v->length('password', $password, 8, 72, 'Password');
            }
        }

        if (Database::value('SELECT id FROM departments WHERE id = :id', ['id' => $deptId]) === null) {
            $v->add('department_id', 'Department wajib dipilih.');
        }
        if (Database::value(
            'SELECT id FROM users WHERE username = :u AND id <> :id',
            ['u' => $username, 'id' => $target['id'] ?? 0]
        ) !== null) {
            $v->add('username', 'Username sudah digunakan.');
        }
        $v->assert();

        return [
            'username' => $username,
            'name' => $name,
            'email' => $email === '' ? null : $email,
            'password' => $password === '' ? null : $password,
            'role' => $role,
            'department_id' => $deptId,
            'is_active' => $active,
        ];
    }

    private function findManageable(array $actor, int $id): array
    {
        $target = $this->find($id);
        if ($actor['role'] === 'dept_admin') {
            $isSelf = $target['id'] === $actor['id'];
            $sameDept = $target['department']['id'] === $actor['department_id'];
            if (!$isSelf && (!$sameDept || $target['role'] !== 'user')) {
                throw HttpException::notFound('User tidak ditemukan.');
            }
        }
        return $target;
    }

    /** Mencegah admin mengunci diri sendiri atau menghapus super admin terakhir. */
    private function guardSelfAndLastAdmin(array $actor, array $target, string $newRole, bool $newActive): void
    {
        if ($target['id'] === $actor['id'] && (!$newActive || $newRole !== $actor['role'])) {
            throw new HttpException(409, 'Anda tidak dapat mengubah role atau menonaktifkan akun sendiri.');
        }
        if ($target['role'] === 'super_admin' && ($newRole !== 'super_admin' || !$newActive)) {
            $others = (int) Database::value(
                "SELECT COUNT(*) FROM users WHERE role = 'super_admin' AND is_active = 1 AND id <> :id",
                ['id' => $target['id']]
            );
            if ($others === 0) {
                throw new HttpException(409, 'Harus tersisa minimal satu super admin yang aktif.');
            }
        }
    }

    private function find(int $id): array
    {
        $row = Database::fetch(
            'SELECT u.id, u.username, u.name, u.email, u.role, u.department_id, u.is_active,
                    u.last_login_at, u.created_at, d.name AS department_name,
                    (SELECT COUNT(*) FROM documents x WHERE x.owner_id = u.id) AS documents_count
               FROM users u JOIN departments d ON d.id = u.department_id
              WHERE u.id = :id',
            ['id' => $id]
        );
        if ($row === null) {
            throw HttpException::notFound('User tidak ditemukan.');
        }
        return $this->present($row);
    }

    private function present(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'username' => $row['username'],
            'name' => $row['name'],
            'email' => $row['email'],
            'role' => $row['role'],
            'department' => ['id' => (int) $row['department_id'], 'name' => $row['department_name']],
            'is_active' => (int) $row['is_active'] === 1,
            'documents_count' => (int) $row['documents_count'],
            'last_login_at' => $row['last_login_at'],
            'created_at' => $row['created_at'],
        ];
    }
}
