<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\HttpException;

/**
 * Sumber pengaturan email.
 *  - mode "custom": diisi super admin dari menu Pengaturan (disimpan di database, password terenkripsi).
 *  - mode "env"   : memakai nilai MAIL_* di file .env (bawaan).
 */
final class MailConfig
{
    public const ENCRYPTIONS = ['tls', 'ssl', 'none'];

    private const ENV = [
        'host' => 'MAIL_HOST',
        'port' => 'MAIL_PORT',
        'encryption' => 'MAIL_ENCRYPTION',
        'username' => 'MAIL_USERNAME',
        'password' => 'MAIL_PASSWORD',
        'from_address' => 'MAIL_FROM_ADDRESS',
        'from_name' => 'MAIL_FROM_NAME',
        'allowed_domains' => 'MAIL_ALLOWED_DOMAINS',
        'max_attachment_mb' => 'MAIL_MAX_ATTACHMENT_MB',
        'verify_peer' => 'MAIL_VERIFY_PEER',
    ];

    private const DEFAULTS = [
        'port' => '587',
        'encryption' => 'tls',
        'max_attachment_mb' => '10',
        'verify_peer' => '1',
    ];

    public static function mode(): string
    {
        return Settings::get('mail_mode') === 'custom' ? 'custom' : 'env';
    }

    /** Nilai efektif sebuah pengaturan, atau null bila kosong. */
    public static function get(string $key): ?string
    {
        if (self::mode() === 'custom') {
            $value = Settings::get('mail_' . $key);
            if ($key === 'password') {
                $value = $value === '' ? '' : (Secrets::decrypt($value) ?? '');
            }
        } else {
            $value = Config::get(self::ENV[$key]) ?? '';
        }
        if ($value === '' || $value === null) {
            $value = self::DEFAULTS[$key] ?? '';
        }
        return $value === '' ? null : $value;
    }

    public static function int(string $key, int $default): int
    {
        $v = self::get($key);
        return $v === null ? $default : (int) $v;
    }

    public static function bool(string $key, bool $default): bool
    {
        $v = self::get($key);
        return $v === null ? $default : in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
    }

    public static function appUrl(): string
    {
        $url = Settings::get('app_url') ?: (string) Config::get('APP_URL', 'http://localhost:8080');
        return rtrim($url, '/');
    }

    /** Untuk form di Pengaturan (password tidak pernah dikirim balik). */
    public static function form(): array
    {
        $custom = static fn (string $k) => Settings::get('mail_' . $k);
        return [
            'mode' => self::mode(),
            'env_configured' => Config::get('MAIL_HOST') !== null,
            'host' => $custom('host'),
            'port' => (int) ($custom('port') ?: 587),
            'encryption' => $custom('encryption') ?: 'tls',
            'username' => $custom('username'),
            'has_password' => $custom('password') !== '',
            'from_address' => $custom('from_address'),
            'from_name' => $custom('from_name'),
            'allowed_domains' => $custom('allowed_domains'),
            'max_attachment_mb' => (int) ($custom('max_attachment_mb') ?: 10),
            'verify_peer' => $custom('verify_peer') !== '0',
            'app_url' => self::appUrl(),
        ];
    }

    /** Validasi & simpan pengaturan dari form super admin. */
    public static function save(array $in): void
    {
        $mode = ($in['mode'] ?? 'env') === 'custom' ? 'custom' : 'env';
        $errors = [];

        $appUrl = trim((string) ($in['app_url'] ?? ''));
        if ($appUrl !== '' && !preg_match('#^https?://[^\s/$.?\#].[^\s]*$#i', $appUrl)) {
            $errors['app_url'] = 'Alamat aplikasi harus diawali http:// atau https://';
        }

        $values = ['mail_mode' => $mode, 'app_url' => rtrim($appUrl, '/')];

        if ($mode === 'custom') {
            $host = trim((string) ($in['host'] ?? ''));
            $port = filter_var($in['port'] ?? null, FILTER_VALIDATE_INT);
            $enc = (string) ($in['encryption'] ?? 'tls');
            $from = strtolower(trim((string) ($in['from_address'] ?? '')));
            $max = filter_var($in['max_attachment_mb'] ?? 10, FILTER_VALIDATE_INT);
            $domains = implode(',', array_filter(array_map(
                static fn ($d) => strtolower(trim($d, " \t@")),
                explode(',', (string) ($in['allowed_domains'] ?? ''))
            )));

            if ($host === '' || !preg_match('/^[a-z0-9.-]+$/i', $host)) {
                $errors['host'] = 'Isi host SMTP yang valid, mis. smtp.office365.com';
            }
            if ($port === false || $port < 1 || $port > 65535) {
                $errors['port'] = 'Port harus 1 sampai 65535.';
            }
            if (!in_array($enc, self::ENCRYPTIONS, true)) {
                $errors['encryption'] = 'Pilih TLS, SSL, atau tanpa enkripsi.';
            }
            if (filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
                $errors['from_address'] = 'Alamat pengirim harus email yang valid.';
            }
            if ($max === false || $max < 1 || $max > 50) {
                $errors['max_attachment_mb'] = 'Batas lampiran 1 sampai 50 MB.';
            }

            $values += [
                'mail_host' => $host,
                'mail_port' => (string) $port,
                'mail_encryption' => $enc,
                'mail_username' => mb_substr(trim((string) ($in['username'] ?? '')), 0, 190),
                'mail_from_address' => $from,
                'mail_from_name' => mb_substr(trim(str_replace(["\r", "\n"], ' ', (string) ($in['from_name'] ?? ''))), 0, 100),
                'mail_allowed_domains' => $domains,
                'mail_max_attachment_mb' => (string) $max,
                'mail_verify_peer' => filter_var($in['verify_peer'] ?? true, FILTER_VALIDATE_BOOLEAN) ? '1' : '0',
            ];

            $password = (string) ($in['password'] ?? '');
            if (filter_var($in['clear_password'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $values['mail_password'] = '';
            } elseif ($password !== '') {
                $values['mail_password'] = Secrets::encrypt($password);
            }
        }

        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        Settings::set($values);
    }
}
