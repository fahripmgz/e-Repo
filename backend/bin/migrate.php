<?php

declare(strict_types=1);

/*
 * Menjalankan migrasi database yang belum diterapkan, lalu memastikan ada akun super admin.
 * Otomatis dijalankan oleh container PHP saat start. Aman dijalankan berulang kali.
 *
 *   php bin/migrate.php
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Config;
use App\Core\Database;

// 1. Tunggu database siap (berguna saat container baru dinyalakan).
$pdo = null;
for ($i = 1; $i <= 30; $i++) {
    try {
        $pdo = Database::pdo();
        break;
    } catch (PDOException $e) {
        fwrite(STDERR, "Menunggu database ($i/30): {$e->getMessage()}\n");
        sleep(2);
    }
}
if ($pdo === null) {
    fwrite(STDERR, "Database tidak dapat dihubungi.\n");
    exit(1);
}

// 2. Terapkan migrasi.
$pdo->exec('CREATE TABLE IF NOT EXISTS migrations (
    name VARCHAR(190) PRIMARY KEY,
    applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

$applied = array_column(Database::fetchAll('SELECT name FROM migrations'), 'name');
$files = glob(dirname(__DIR__) . '/database/migrations/*.sql') ?: [];
sort($files);

foreach ($files as $file) {
    $name = basename($file);
    if (in_array($name, $applied, true)) {
        continue;
    }
    echo "Menerapkan migrasi $name ...\n";
    $sql = (string) file_get_contents($file);
    $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
    foreach (preg_split('/;\s*(\r?\n|$)/', $sql) ?: [] as $statement) {
        if (trim($statement) !== '') {
            $pdo->exec($statement);
        }
    }
    Database::execute('INSERT INTO migrations (name) VALUES (:n)', ['n' => $name]);
}

// 3. Pastikan ada super admin.
$hasAdmin = Database::value("SELECT COUNT(*) FROM users WHERE role = 'super_admin'");
if ((int) $hasAdmin === 0) {
    $username = strtolower(Config::get('ADMIN_USERNAME', 'superadmin'));
    $name = Config::get('ADMIN_NAME', 'Super Administrator');
    $deptCode = strtoupper(Config::get('ADMIN_DEPARTMENT_CODE', 'IT'));
    $password = Config::get('ADMIN_PASSWORD');
    $generated = false;
    if ($password === null) {
        $password = rtrim(strtr(base64_encode(random_bytes(12)), '+/', 'Ab'), '=');
        $generated = true;
    }

    $deptId = Database::value('SELECT id FROM departments WHERE code = :c', ['c' => $deptCode]);
    if ($deptId === null) {
        $deptId = Database::insert(
            'INSERT INTO departments (code, name) VALUES (:c, :n)',
            ['c' => $deptCode, 'n' => $deptCode]
        );
    }

    Database::execute(
        "INSERT INTO users (username, name, password_hash, role, department_id)
         VALUES (:u, :n, :h, 'super_admin', :d)",
        ['u' => $username, 'n' => $name, 'h' => password_hash($password, PASSWORD_DEFAULT), 'd' => $deptId]
    );

    echo "Super admin dibuat: username '$username'\n";
    if ($generated) {
        echo "Password awal (SEGERA GANTI setelah login): $password\n";
    }
}

echo "Migrasi selesai.\n";
