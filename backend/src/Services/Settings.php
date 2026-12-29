<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;

final class Settings
{
    public const DEFAULTS = [
        'app_name' => 'Repository Dokumen NYTGroup',
        'max_upload_mb' => '20',
        'allowed_extensions' => 'pdf,doc,docx,xls,xlsx,ppt,pptx,jpg,jpeg,png,txt,csv,zip',
        'trash_retention_days' => '30',
        'company_name' => 'NYTGroup',
        'logo_file' => '',
        'icon_file' => '',
        'branding_version' => '1',
        // Antivirus (ClamAV): aktif bila CLAMAV_HOST diisi. on_error: reject | accept.
        'av_enabled' => '1',
        'av_on_error' => 'reject',
        'av_rescan_days' => '7',
    ];

    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache === null) {
            $values = self::DEFAULTS;
            foreach (Database::fetchAll('SELECT setting_key, setting_value FROM settings') as $row) {
                $values[$row['setting_key']] = $row['setting_value'];
            }
            self::$cache = $values;
        }
        return self::$cache;
    }

    /** Baca ulang dari database (proses yang berjalan lama, mis. bin/av-scan.php --loop). */
    public static function refresh(): void
    {
        self::$cache = null;
    }

    public static function get(string $key): string
    {
        return self::all()[$key] ?? '';
    }

    public static function set(array $values): void
    {
        foreach ($values as $key => $value) {
            Database::execute(
                'INSERT INTO settings (setting_key, setting_value) VALUES (:k, :v)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
                ['k' => $key, 'v' => (string) $value]
            );
        }
        self::$cache = null;
    }

    /** @return list<string> */
    public static function allowedExtensions(): array
    {
        $list = array_filter(array_map('trim', explode(',', strtolower(self::get('allowed_extensions')))));
        return array_values(array_intersect($list, FileTypes::supported()));
    }

    /**
     * Batas maksimum yang dikunci di level server (php.ini + nginx).
     * Pengaturan super admin tidak boleh melebihi angka ini.
     */
    public static function hardLimitMb(): int
    {
        return max(1, Config::int('UPLOAD_HARD_LIMIT_MB', 500));
    }
}
