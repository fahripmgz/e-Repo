<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Core\HttpException;
use App\Core\Session;
use App\Services\Branding;
use App\Services\FileTypes;
use App\Services\MailConfig;
use App\Services\Mailer;
use App\Services\Settings;
use App\Services\Validator;

/** Pengaturan sistem — khusus super admin. */
final class SettingController
{
    public function show(Request $request): void
    {
        Auth::requireRole('super_admin');
        Response::json(['data' => $this->payload()]);
    }

    public function update(Request $request): void
    {
        Auth::requireRole('super_admin');

        $appName = $request->string('app_name');
        $companyName = $request->string('company_name', Settings::get('company_name'));
        $maxMb = filter_var($request->input('max_upload_mb'), FILTER_VALIDATE_INT);
        $extensions = $request->input('allowed_extensions', []);
        $idle = filter_var($request->input('session_idle_minutes', Session::idleSeconds() / 60), FILTER_VALIDATE_INT);
        $maxHours = filter_var($request->input('session_max_hours', Session::maxSeconds() / 3600), FILTER_VALIDATE_INT);
        $retention = filter_var($request->input('trash_retention_days', Settings::get('trash_retention_days')), FILTER_VALIDATE_INT);
        $hard = Settings::hardLimitMb();

        $v = new Validator();
        $v->required('app_name', $appName, 'Nama aplikasi');
        if ($appName !== '') {
            $v->length('app_name', $appName, 2, 100, 'Nama aplikasi');
        }
        $v->required('company_name', $companyName, 'Nama perusahaan');
        if ($companyName !== '') {
            $v->length('company_name', $companyName, 2, 100, 'Nama perusahaan');
        }
        if ($maxMb === false || $maxMb < 1 || $maxMb > $hard) {
            $v->add('max_upload_mb', "Batas upload harus 1 sampai $hard MB.");
        }
        if (!is_array($extensions) || $extensions === []) {
            $v->add('allowed_extensions', 'Pilih minimal satu tipe file.');
        } elseif (array_diff($extensions, FileTypes::supported()) !== []) {
            $v->add('allowed_extensions', 'Ada tipe file yang tidak didukung sistem.');
        }
        if ($idle === false || $idle < 5 || $idle > 1440) {
            $v->add('session_idle_minutes', 'Batas tidak aktif harus 5 sampai 1440 menit.');
        }
        if ($maxHours === false || $maxHours < 1 || $maxHours > 72) {
            $v->add('session_max_hours', 'Batas maksimal sesi harus 1 sampai 72 jam.');
        }
        if ($idle !== false && $maxHours !== false && $idle > $maxHours * 60) {
            $v->add('session_idle_minutes', 'Batas tidak aktif tidak boleh lebih lama dari batas maksimal sesi.');
        }
        if ($retention === false || $retention < 1 || $retention > 365) {
            $v->add('trash_retention_days', 'Masa simpan Sampah harus 1 sampai 365 hari.');
        }
        $v->assert();

        Settings::set([
            'trash_retention_days' => (string) $retention,
            'session_idle_minutes' => (string) $idle,
            'session_max_hours' => (string) $maxHours,
            'app_name' => $appName,
            'company_name' => $companyName,
            'max_upload_mb' => (string) $maxMb,
            'allowed_extensions' => implode(',', array_values(array_unique($extensions))),
        ]);

        Response::json(['data' => $this->payload()]);
    }

    /** POST /api/settings/branding (multipart) — logo, icon, remove_logo, remove_icon */
    public function branding(Request $request): void
    {
        Auth::requireRole('super_admin');
        foreach (Branding::KINDS as $kind) {
            if (filter_var($request->input('remove_' . $kind, false), FILTER_VALIDATE_BOOLEAN)) {
                Branding::remove($kind);
            } elseif (isset($_FILES[$kind]) && ($_FILES[$kind]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                Branding::store($kind, $_FILES[$kind]);
            }
        }
        Response::json(['data' => $this->payload()]);
    }

    /** GET /api/branding/logo — publik */
    public function logo(Request $request): void
    {
        Branding::send('logo');
    }

    /** GET /api/branding/icon — publik */
    public function icon(Request $request): void
    {
        Branding::send('icon');
    }

    /** PUT /api/settings/mail — pengaturan server email oleh super admin */
    public function mail(Request $request): void
    {
        Auth::requireRole('super_admin');
        MailConfig::save([
            'mode' => $request->input('mode'),
            'host' => $request->input('host'),
            'port' => $request->input('port'),
            'encryption' => $request->input('encryption'),
            'username' => $request->input('username'),
            'password' => $request->input('password'),
            'clear_password' => $request->input('clear_password'),
            'from_address' => $request->input('from_address'),
            'from_name' => $request->input('from_name'),
            'allowed_domains' => $request->input('allowed_domains'),
            'max_attachment_mb' => $request->input('max_attachment_mb'),
            'verify_peer' => $request->input('verify_peer'),
            'app_url' => $request->input('app_url'),
        ]);
        Response::json(['data' => $this->payload()]);
    }

        /** POST /api/settings/test-email — kirim email uji ke alamat super admin sendiri */
    public function testEmail(Request $request): void
    {
        $user = Auth::requireRole('super_admin');
        $email = (string) \App\Core\Database::value('SELECT email FROM users WHERE id = :id', ['id' => $user['id']]);
        if ($email === '') {
            throw HttpException::validation(['email' => 'Isi dulu alamat email akun Anda (menu User) untuk menerima email uji.']);
        }
        $html = Mailer::layout('Email uji berhasil', '<p>Konfigurasi email server sudah benar. Notifikasi berbagi dan kirim dokumen siap dipakai.</p>');
        $ok = Mailer::sendLogged('test', $user['id'], null, [$email], 'Email uji ' . Settings::get('app_name'), $html, 'Konfigurasi email server sudah benar.');
        $error = $ok ? null : \App\Core\Database::value('SELECT error FROM email_logs WHERE user_id = :u ORDER BY id DESC LIMIT 1', ['u' => $user['id']]);
        if (!$ok) {
            throw new HttpException(502, 'Email uji gagal: ' . $error);
        }
        Response::json(['message' => "Email uji dikirim ke $email."]);
    }

    private function payload(): array
    {
        $types = [];
        foreach (FileTypes::TYPES as $ext => $type) {
            $types[] = ['extension' => $ext, 'label' => $type['label'], 'previewable' => isset($type['preview'])];
        }
        return [
            'app_name' => Settings::get('app_name'),
            'company_name' => Settings::get('company_name'),
            'branding' => Branding::info(),
            'max_upload_mb' => (int) Settings::get('max_upload_mb'),
            'allowed_extensions' => Settings::allowedExtensions(),
            'supported_types' => $types,
            'hard_limit_mb' => Settings::hardLimitMb(),
            'trash_retention_days' => (int) Settings::get('trash_retention_days'),
            'session_idle_minutes' => intdiv(Session::idleSeconds(), 60),
            'session_max_hours' => intdiv(Session::maxSeconds(), 3600),
            'mail' => Mailer::info(),
            'mail_config' => MailConfig::form(),
        ];
    }
}
