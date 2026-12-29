<?php

declare(strict_types=1);

/*
 * Satu-satunya file PHP yang bisa diakses dari web. Semua request /api/* masuk ke sini.
 */

require dirname(__DIR__) . '/src/bootstrap.php';

use App\Controllers\AntivirusController;
use App\Controllers\AuthController;
use App\Controllers\ClipboardController;
use App\Controllers\DashboardController;
use App\Controllers\FolderController;
use App\Controllers\NotificationController;
use App\Controllers\RequestController;
use App\Controllers\DepartmentController;
use App\Controllers\DocumentController;
use App\Controllers\SettingController;
use App\Controllers\TrashController;
use App\Controllers\UserController;
use App\Core\Config;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\Session;

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
header_remove('X-Powered-By');

$router = new Router();

// Autentikasi
$router->post('/api/auth/login', [AuthController::class, 'login']);
$router->post('/api/auth/logout', [AuthController::class, 'logout']);
$router->get('/api/auth/me', [AuthController::class, 'me']);
$router->get('/api/auth/session', [AuthController::class, 'session']);
$router->post('/api/auth/keepalive', [AuthController::class, 'keepalive']);
$router->put('/api/auth/password', [AuthController::class, 'changePassword']);

// Dokumen
$router->get('/api/documents', [DocumentController::class, 'index']);
$router->post('/api/documents', [DocumentController::class, 'store']);
$router->get('/api/documents/{id}', [DocumentController::class, 'show']);
$router->put('/api/documents/{id}', [DocumentController::class, 'update']);
$router->delete('/api/documents/{id}', [DocumentController::class, 'destroy']);
$router->get('/api/documents/{id}/download', [DocumentController::class, 'download']);
$router->get('/api/documents/{id}/preview', [DocumentController::class, 'preview']);
$router->put('/api/documents/{id}/rename', [DocumentController::class, 'rename']);
$router->post('/api/documents/{id}/email', [DocumentController::class, 'email']);
$router->get('/api/upload-rules', [DocumentController::class, 'uploadRules']);
$router->get('/api/directory', [UserController::class, 'directory']);

$router->get('/api/dashboard', [DashboardController::class, 'index']);

// Folder & explorer
$router->get('/api/folders', [FolderController::class, 'tree']);
$router->post('/api/folders', [FolderController::class, 'store']);
$router->put('/api/folders/{id}', [FolderController::class, 'update']);
$router->delete('/api/folders/{id}', [FolderController::class, 'destroy']);
$router->get('/api/explorer', [FolderController::class, 'explorer']);
$router->post('/api/clipboard/paste', [ClipboardController::class, 'paste']);

// Administrasi
$router->get('/api/departments', [DepartmentController::class, 'index']);
$router->post('/api/departments', [DepartmentController::class, 'store']);
$router->put('/api/departments/{id}', [DepartmentController::class, 'update']);
$router->delete('/api/departments/{id}', [DepartmentController::class, 'destroy']);

$router->get('/api/users', [UserController::class, 'index']);
$router->post('/api/users', [UserController::class, 'store']);
$router->put('/api/users/{id}', [UserController::class, 'update']);
$router->delete('/api/users/{id}', [UserController::class, 'destroy']);

$router->get('/api/settings', [SettingController::class, 'show']);
$router->put('/api/settings', [SettingController::class, 'update']);
$router->post('/api/settings/test-email', [SettingController::class, 'testEmail']);
$router->post('/api/settings/branding', [SettingController::class, 'branding']);
$router->put('/api/settings/mail', [SettingController::class, 'mail']);
$router->get('/api/admin/antivirus', [AntivirusController::class, 'show']);
$router->put('/api/admin/antivirus', [AntivirusController::class, 'update']);
$router->post('/api/admin/antivirus/test', [AntivirusController::class, 'test']);
$router->post('/api/admin/antivirus/rescan', [AntivirusController::class, 'rescan']);
$router->post('/api/admin/antivirus/documents/{id}/release', [AntivirusController::class, 'release']);
$router->get('/api/branding/logo', [SettingController::class, 'logo']);
$router->get('/api/branding/icon', [SettingController::class, 'icon']);

// Notifikasi
$router->get('/api/notifications', [NotificationController::class, 'index']);
$router->get('/api/notifications/unread-count', [NotificationController::class, 'unreadCount']);
$router->post('/api/notifications/read', [NotificationController::class, 'markRead']);
$router->post('/api/notifications/clear-read', [NotificationController::class, 'clearRead']);
$router->delete('/api/notifications/{id}', [NotificationController::class, 'destroy']);

// Permintaan dokumen
$router->get('/api/requests', [RequestController::class, 'index']);
$router->get('/api/requests/summary', [RequestController::class, 'summary']);
$router->post('/api/requests', [RequestController::class, 'store']);
$router->post('/api/requests/{id}/fulfill', [RequestController::class, 'fulfill']);
$router->post('/api/requests/{id}/reject', [RequestController::class, 'reject']);
$router->post('/api/requests/{id}/cancel', [RequestController::class, 'cancel']);
$router->delete('/api/documents/{id}/grants/{user}', [DocumentController::class, 'revokeGrant']);

// Sampah
$router->get('/api/trash', [TrashController::class, 'index']);
$router->post('/api/trash/restore', [TrashController::class, 'restore']);
$router->post('/api/trash/purge', [TrashController::class, 'purge']);
$router->post('/api/trash/empty', [TrashController::class, 'empty']);

try {
    $request = Request::capture();
    // Request otomatis dari browser (cek notifikasi, cek sisa sesi) mengirim X-Passive: 1
    // dan tidak memperpanjang sesi, sehingga timeout tetap berjalan saat komputer ditinggal.
    Session::start($request->header('X-Passive') !== '1');

    // Proteksi CSRF: setiap request yang mengubah data dari user yang login
    // wajib menyertakan header X-CSRF-Token yang cocok dengan session.
    $isWrite = !in_array($request->method, ['GET', 'HEAD', 'OPTIONS'], true);
    if ($isWrite && Session::userId() !== null && $request->path !== '/api/auth/login') {
        $sent = (string) $request->header('X-CSRF-Token');
        $expected = Session::csrfToken();
        if ($expected === null || !hash_equals($expected, $sent)) {
            throw new HttpException(419, 'Sesi keamanan tidak valid. Silakan muat ulang halaman.');
        }
    }

    // Sesekali bersihkan Sampah yang melewati masa simpan (setelah respons terkirim).
    if (random_int(1, 50) === 1) {
        \App\Services\Mailer::defer(static fn () => \App\Services\Trash::purgeExpired());
    }

    $router->dispatch($request);
} catch (HttpException $e) {
    Response::json(['message' => $e->getMessage(), 'errors' => (object) $e->errors], $e->status);
} catch (Throwable $e) {
    error_log('[repository] ' . $e);
    Response::json([
        'message' => Config::bool('APP_DEBUG') ? $e->getMessage() : 'Terjadi kesalahan pada server.',
    ], 500);
}
