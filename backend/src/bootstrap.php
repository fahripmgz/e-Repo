<?php

declare(strict_types=1);

use App\Core\Config;

/*
 * Bootstrap aplikasi: autoloader PSR-4 sederhana (tanpa dependensi Composer),
 * zona waktu, dan penanganan error.
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

date_default_timezone_set(Config::get('APP_TIMEZONE', 'Asia/Jakarta'));

error_reporting(E_ALL);
ini_set('display_errors', Config::bool('APP_DEBUG') ? '1' : '0');
ini_set('log_errors', '1');

// Ubah warning/notice menjadi exception agar tidak ada error yang terlewat diam-diam.
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});
