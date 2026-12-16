<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Daftar tipe file yang DIDUKUNG sistem. Super admin hanya bisa memilih dari daftar ini.
 * Isi file diperiksa dengan finfo (magic bytes), bukan dari ekstensi atau header browser,
 * karena keduanya mudah dipalsukan.
 */
final class FileTypes
{
    private const OOXML_FALLBACK = ['application/zip', 'application/octet-stream'];
    private const OLE = ['application/vnd.ms-office', 'application/CDFV2', 'application/x-ole-storage'];

    /** @var array<string, array{label: string, mimes: list<string>, preview?: string}> */
    public const TYPES = [
        'pdf'  => ['label' => 'PDF', 'mimes' => ['application/pdf'], 'preview' => 'application/pdf'],
        'doc'  => ['label' => 'Word 97-2003', 'mimes' => ['application/msword']],
        'docx' => ['label' => 'Word', 'mimes' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document']],
        'xls'  => ['label' => 'Excel 97-2003', 'mimes' => ['application/vnd.ms-excel']],
        'xlsx' => ['label' => 'Excel', 'mimes' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']],
        'ppt'  => ['label' => 'PowerPoint 97-2003', 'mimes' => ['application/vnd.ms-powerpoint']],
        'pptx' => ['label' => 'PowerPoint', 'mimes' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation']],
        'jpg'  => ['label' => 'Gambar JPG', 'mimes' => ['image/jpeg'], 'preview' => 'image/jpeg'],
        'jpeg' => ['label' => 'Gambar JPEG', 'mimes' => ['image/jpeg'], 'preview' => 'image/jpeg'],
        'png'  => ['label' => 'Gambar PNG', 'mimes' => ['image/png'], 'preview' => 'image/png'],
        'txt'  => ['label' => 'Teks', 'mimes' => ['text/plain'], 'preview' => 'text/plain; charset=utf-8'],
        'csv'  => ['label' => 'CSV', 'mimes' => ['text/csv', 'text/plain', 'application/csv']],
        'zip'  => ['label' => 'Arsip ZIP', 'mimes' => ['application/zip', 'application/x-zip-compressed']],
        'rar'  => ['label' => 'Arsip RAR', 'mimes' => ['application/x-rar', 'application/vnd.rar', 'application/x-rar-compressed']],
    ];

    public static function supported(): array
    {
        return array_keys(self::TYPES);
    }

    /** Memeriksa bahwa isi file (MIME hasil finfo) cocok dengan ekstensinya. */
    public static function contentMatches(string $ext, string $mime, string $path): bool
    {
        $type = self::TYPES[$ext] ?? null;
        if ($type === null) {
            return false;
        }
        if (in_array($mime, $type['mimes'], true)) {
            return true;
        }
        // File Office modern (docx/xlsx/pptx) kadang terdeteksi sebagai ZIP generik:
        // terima hanya jika benar-benar berstruktur ZIP.
        if (in_array($ext, ['docx', 'xlsx', 'pptx'], true) && in_array($mime, self::OOXML_FALLBACK, true)) {
            $handle = fopen($path, 'rb');
            $magic = $handle ? fread($handle, 4) : '';
            if ($handle) {
                fclose($handle);
            }
            return $magic === "PK\x03\x04";
        }
        // File Office lama (doc/xls/ppt) kadang terdeteksi sebagai container OLE generik.
        if (in_array($ext, ['doc', 'xls', 'ppt'], true)) {
            return in_array($mime, self::OLE, true);
        }
        return false;
    }

    /** Content-Type aman untuk preview di browser, atau null jika tidak bisa di-preview. */
    public static function previewType(string $ext): ?string
    {
        return self::TYPES[$ext]['preview'] ?? null;
    }
}
