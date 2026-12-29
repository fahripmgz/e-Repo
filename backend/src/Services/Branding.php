<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;
use finfo;
use RuntimeException;

/**
 * Logo & ikon aplikasi yang diunggah super admin.
 * Disimpan di STORAGE_PATH/branding, disajikan lewat /api/branding/{logo|icon}.
 */
final class Branding
{
    public const KINDS = ['logo', 'icon'];
    private const MAX_BYTES = 2 * 1024 * 1024;
    private const TYPES = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        'image/svg+xml' => 'svg',
    ];

    public static function info(): array
    {
        $version = Settings::get('branding_version') ?: '1';
        $url = static fn (string $kind) => Settings::get($kind . '_file') !== ''
            ? "/api/branding/$kind?v=$version"
            : null;
        return [
            'app_name' => Settings::get('app_name'),
            'company_name' => Settings::get('company_name'),
            'logo_url' => $url('logo'),
            'icon_url' => $url('icon'),
        ];
    }

    public static function store(string $kind, array $upload): void
    {
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])) {
            throw HttpException::validation([$kind => 'Gagal menerima file gambar.']);
        }
        if ((int) $upload['size'] > self::MAX_BYTES) {
            throw HttpException::validation([$kind => 'Ukuran gambar maksimal 2 MB.']);
        }
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
        if ($mime === 'text/xml' || $mime === 'application/xml' || $mime === 'text/plain') {
            // finfo kadang mengenali SVG sebagai XML biasa.
            $head = (string) file_get_contents($upload['tmp_name'], false, null, 0, 2048);
            if (stripos($head, '<svg') !== false) {
                $mime = 'image/svg+xml';
            }
        }
        $ext = self::TYPES[$mime] ?? null;
        if ($ext === null) {
            throw HttpException::validation([$kind => 'Format gambar harus PNG, JPG, WEBP, atau SVG.']);
        }
        if ($ext === 'svg') {
            $svg = (string) file_get_contents($upload['tmp_name']);
            if (preg_match('/<script|on\w+\s*=|javascript:|<foreignObject/i', $svg)) {
                throw HttpException::validation([$kind => 'File SVG berisi skrip dan tidak diizinkan.']);
            }
        }
        if (Antivirus::active()) {
            $scan = Antivirus::scanFile($upload['tmp_name']);
            if ($scan['result'] === Antivirus::INFECTED) {
                Antivirus::log('upload_blocked', null, null, (string) ($upload['name'] ?? $kind), $scan['signature']);
                throw HttpException::validation([$kind => "Gambar ditolak karena terdeteksi virus ({$scan['signature']})."]);
            }
            if ($scan['result'] === Antivirus::ERROR && Antivirus::rejectWhenDown()) {
                throw new HttpException(503, 'Pemindai antivirus sedang tidak tersedia. Coba lagi beberapa menit lagi.');
            }
        }

        $dir = self::dir();
        $old = Settings::get($kind . '_file');
        $name = $kind . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
        if (!move_uploaded_file($upload['tmp_name'], $dir . '/' . $name)) {
            throw new RuntimeException('Gagal menyimpan gambar.');
        }
        chmod($dir . '/' . $name, 0640);
        Settings::set([$kind . '_file' => $name, 'branding_version' => (string) time()]);
        self::deleteFile($old);
    }

    public static function remove(string $kind): void
    {
        $old = Settings::get($kind . '_file');
        Settings::set([$kind . '_file' => '', 'branding_version' => (string) time()]);
        self::deleteFile($old);
    }

    /** Mengirim gambar ke browser (publik, dipakai juga di halaman login). */
    public static function send(string $kind): never
    {
        $file = Settings::get($kind . '_file');
        $path = $file !== '' ? self::dir() . '/' . basename($file) : '';
        if ($file === '' || !is_file($path)) {
            throw HttpException::notFound('Gambar belum diatur.');
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = array_search($ext, self::TYPES, true) ?: 'application/octet-stream';

        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($path));
        header('X-Content-Type-Options: nosniff');
        // Versi ada di URL (?v=), jadi aman di-cache lama.
        header('Cache-Control: public, max-age=31536000, immutable');
        // Bila SVG dibuka langsung, cegah eksekusi apa pun.
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
        readfile($path);
        exit;
    }

    private static function dir(): string
    {
        $dir = FileStorage::basePath() . '/branding';
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Gagal membuat folder branding.');
        }
        return $dir;
    }

    private static function deleteFile(string $name): void
    {
        if ($name === '') {
            return;
        }
        $path = self::dir() . '/' . basename($name);
        if (is_file($path)) {
            unlink($path);
        }
    }
}
