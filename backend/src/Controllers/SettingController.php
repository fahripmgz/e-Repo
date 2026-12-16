<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\FileTypes;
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
        $maxMb = filter_var($request->input('max_upload_mb'), FILTER_VALIDATE_INT);
        $extensions = $request->input('allowed_extensions', []);
        $hard = Settings::hardLimitMb();

        $v = new Validator();
        $v->required('app_name', $appName, 'Nama aplikasi');
        if ($appName !== '') {
            $v->length('app_name', $appName, 2, 100, 'Nama aplikasi');
        }
        if ($maxMb === false || $maxMb < 1 || $maxMb > $hard) {
            $v->add('max_upload_mb', "Batas upload harus 1 sampai $hard MB.");
        }
        if (!is_array($extensions) || $extensions === []) {
            $v->add('allowed_extensions', 'Pilih minimal satu tipe file.');
        } elseif (array_diff($extensions, FileTypes::supported()) !== []) {
            $v->add('allowed_extensions', 'Ada tipe file yang tidak didukung sistem.');
        }
        $v->assert();

        Settings::set([
            'app_name' => $appName,
            'max_upload_mb' => (string) $maxMb,
            'allowed_extensions' => implode(',', array_values(array_unique($extensions))),
        ]);

        Response::json(['data' => $this->payload()]);
    }

    private function payload(): array
    {
        $types = [];
        foreach (FileTypes::TYPES as $ext => $type) {
            $types[] = ['extension' => $ext, 'label' => $type['label'], 'previewable' => isset($type['preview'])];
        }
        return [
            'app_name' => Settings::get('app_name'),
            'max_upload_mb' => (int) Settings::get('max_upload_mb'),
            'allowed_extensions' => Settings::allowedExtensions(),
            'supported_types' => $types,
            'hard_limit_mb' => Settings::hardLimitMb(),
        ];
    }
}
