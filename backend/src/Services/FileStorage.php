<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\HttpException;
use RuntimeException;

/**
 * Penyimpanan file dokumen.
 *  - Folder berada DI LUAR web root, tidak bisa dibuka lewat URL.
 *  - Nama file di disk = UUID acak tanpa ekstensi (nama asli hanya di database).
 *  - File hanya dikirim lewat API setelah pengecekan hak akses.
 */
final class FileStorage
{
    private const PATH_PATTERN = '#^\d{4}/\d{2}/[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$#';

    public static function basePath(): string
    {
        $default = dirname(__DIR__, 2) . '/storage/files';
        return rtrim((string) Config::get('STORAGE_PATH', $default), '/');
    }

    /** Memindahkan file upload ke storage, mengembalikan path relatif. */
    public static function store(string $tmpPath): string
    {
        $relative = self::newRelativePath();
        $target = self::basePath() . '/' . $relative;

        if (!move_uploaded_file($tmpPath, $target)) {
            throw new RuntimeException('Gagal menyimpan file upload.');
        }
        chmod($target, 0640);
        return $relative;
    }

    /** Menyalin file yang sudah tersimpan (untuk fitur copy-paste), mengembalikan path relatif baru. */
    public static function copy(string $sourceRelative): string
    {
        $source = self::absolute($sourceRelative);
        if (!is_file($source)) {
            throw new RuntimeException('File sumber tidak ditemukan di server.');
        }
        $relative = self::newRelativePath();
        $target = self::basePath() . '/' . $relative;
        if (!copy($source, $target)) {
            throw new RuntimeException('Gagal menyalin file.');
        }
        chmod($target, 0640);
        return $relative;
    }

    private static function newRelativePath(): string
    {
        $dir = date('Y') . '/' . date('m');
        $absDir = self::basePath() . '/' . $dir;
        if (!is_dir($absDir) && !mkdir($absDir, 0750, true) && !is_dir($absDir)) {
            throw new RuntimeException('Gagal membuat folder penyimpanan: ' . $absDir);
        }
        return $dir . '/' . self::uuid();
    }

    public static function absolute(string $relative): string
    {
        // Menolak path yang tidak sesuai pola untuk mencegah path traversal.
        if (!preg_match(self::PATH_PATTERN, $relative)) {
            throw new RuntimeException('Path file tidak valid.');
        }
        return self::basePath() . '/' . $relative;
    }

    public static function delete(string $relative): void
    {
        $path = self::absolute($relative);
        if (is_file($path)) {
            unlink($path);
        }
    }

    /**
     * Mengirim file ke browser. Dengan USE_X_ACCEL=true, PHP hanya memeriksa izin
     * lalu nginx yang mengirim isi file (efisien untuk file besar).
     */
    public static function send(string $relative, string $contentType, string $filename, bool $inline): never
    {
        $path = self::absolute($relative);
        if (!is_file($path)) {
            throw HttpException::notFound('File fisik tidak ditemukan di server.');
        }

        $ascii = preg_replace('/[^A-Za-z0-9._ -]/', '_', $filename) ?: 'dokumen';
        $disposition = ($inline ? 'inline' : 'attachment')
            . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($filename);

        header('Content-Type: ' . $contentType);
        header('Content-Disposition: ' . $disposition);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');

        if (Config::bool('USE_X_ACCEL')) {
            header('X-Accel-Redirect: /_protected/' . $relative);
            exit;
        }

        header('Content-Length: ' . filesize($path));
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        readfile($path);
        exit;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
