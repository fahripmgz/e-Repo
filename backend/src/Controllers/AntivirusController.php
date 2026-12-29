<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\Antivirus;
use App\Services\Auth;
use App\Services\Settings;
use App\Services\Validator;

/** Pengaturan & pemantauan antivirus — khusus super admin. */
final class AntivirusController
{
    /** GET /api/admin/antivirus */
    public function show(Request $request): void
    {
        Auth::requireRole('super_admin');
        Session::release();
        Response::json(['data' => $this->payload()]);
    }

    /** PUT /api/admin/antivirus {enabled, on_error, rescan_days} */
    public function update(Request $request): void
    {
        Auth::requireRole('super_admin');
        $enabled = (bool) $request->input('enabled', true);
        $onError = $request->string('on_error', 'reject');
        $days = filter_var($request->input('rescan_days', 7), FILTER_VALIDATE_INT);

        $v = new Validator();
        $v->in('on_error', $onError, ['reject', 'accept'], 'Saat pemindai tidak tersedia');
        if ($days === false || $days < 1 || $days > 90) {
            $v->add('rescan_days', 'Jadwal scan ulang harus 1 sampai 90 hari.');
        }
        $v->assert();

        Settings::set([
            'av_enabled' => $enabled ? '1' : '0',
            'av_on_error' => $onError,
            'av_rescan_days' => (string) $days,
        ]);
        Response::json(['data' => $this->payload()]);
    }

    /** POST /api/admin/antivirus/test — scan file uji EICAR (aman) untuk membuktikan deteksi berjalan. */
    public function test(Request $request): void
    {
        Auth::requireRole('super_admin');
        if (!Antivirus::installed()) {
            throw new HttpException(503, 'ClamAV belum dipasang di server.');
        }
        $eicar = Antivirus::scanString(Antivirus::eicar());
        $clean = Antivirus::scanString("Dokumen uji E-Drive: teks biasa tanpa virus.\n");
        if ($eicar['result'] === Antivirus::ERROR) {
            throw new HttpException(503, (string) $eicar['error']);
        }
        $ok = $eicar['result'] === Antivirus::INFECTED && $clean['result'] === Antivirus::CLEAN;
        Response::json([
            'ok' => $ok,
            'eicar' => $eicar,
            'clean' => $clean,
            'message' => $ok
                ? "Antivirus bekerja: file uji EICAR terdeteksi sebagai {$eicar['signature']}, file biasa dinyatakan bersih."
                : 'Hasil uji tidak sesuai harapan. Periksa database virus ClamAV.',
        ]);
    }

    /** POST /api/admin/antivirus/rescan — semua dokumen bersih dijadwalkan scan ulang secepatnya. */
    public function rescan(Request $request): void
    {
        Auth::requireRole('super_admin');
        $n = Database::execute("UPDATE documents SET scan_status = 'pending' WHERE scan_status = 'clean'");
        Response::json(['queued' => $n, 'data' => $this->payload()]);
    }

    /** POST /api/admin/antivirus/documents/{id}/release — lepas karantina (false positive). */
    public function release(Request $request): void
    {
        $admin = Auth::requireRole('super_admin');
        $doc = Database::fetch('SELECT id, original_name, scan_status, scan_signature FROM documents WHERE id = :id', ['id' => $request->param('id')]);
        if ($doc === null) {
            throw HttpException::notFound('Dokumen tidak ditemukan.');
        }
        if ($doc['scan_status'] !== 'infected') {
            throw new HttpException(409, 'Dokumen ini tidak sedang dikarantina.');
        }
        $note = mb_substr(trim($request->string('note')), 0, 150);
        if ($note === '') {
            throw HttpException::validation(['note' => 'Tulis alasan melepas karantina (mis. sudah dicek, false positive).']);
        }
        Database::execute(
            "UPDATE documents SET scan_status = 'clean', scan_signature = NULL, scanned_at = NOW() WHERE id = :id",
            ['id' => $doc['id']]
        );
        Antivirus::log('released', $admin['id'], (int) $doc['id'], (string) $doc['original_name'], $doc['scan_signature'] . ' | ' . $note);
        Response::json(['data' => $this->payload()]);
    }

    private function payload(): array
    {
        $status = Antivirus::status();
        $counts = array_fill_keys(['clean', 'infected', 'pending', 'unscanned'], 0);
        foreach (Database::fetchAll('SELECT scan_status, COUNT(*) AS n FROM documents GROUP BY scan_status') as $row) {
            $counts[$row['scan_status']] = (int) $row['n'];
        }
        $days = Antivirus::rescanDays();
        $due = (int) Database::value(
            "SELECT COUNT(*) FROM documents WHERE scan_status IN ('unscanned', 'pending')
                OR (scan_status = 'clean' AND (scanned_at IS NULL OR scanned_at < NOW() - INTERVAL $days DAY))"
        );

        return [
            'installed' => Antivirus::installed(),
            'enabled' => Settings::get('av_enabled') === '1',
            'active' => Antivirus::active(),
            'reachable' => $status['ok'],
            'version' => $status['version'],
            'error' => $status['error'],
            'on_error' => Antivirus::rejectWhenDown() ? 'reject' : 'accept',
            'rescan_days' => $days,
            'last_run' => Settings::get('av_last_run') ?: null,
            'counts' => $counts,
            'due' => $due,
            'quarantined' => array_map(static fn ($d) => [
                'id' => (int) $d['id'],
                'title' => $d['title'],
                'original_name' => $d['original_name'],
                'signature' => $d['scan_signature'],
                'scanned_at' => $d['scanned_at'],
                'owner' => $d['owner_name'],
                'department' => $d['department_name'],
                'in_trash' => $d['deleted_at'] !== null,
            ], Database::fetchAll(
                "SELECT d.id, d.title, d.original_name, d.scan_signature, d.scanned_at, d.deleted_at,
                        u.name AS owner_name, dep.name AS department_name
                   FROM documents d
                   JOIN users u ON u.id = d.owner_id
                   JOIN departments dep ON dep.id = d.department_id
                  WHERE d.scan_status = 'infected'
                  ORDER BY d.scanned_at DESC LIMIT 100"
            )),
            'events' => array_map(static fn ($e) => [
                'id' => (int) $e['id'],
                'kind' => $e['kind'],
                'file_name' => $e['file_name'],
                'signature' => $e['signature'],
                'user' => $e['user_name'],
                'document_id' => $e['document_id'] === null ? null : (int) $e['document_id'],
                'created_at' => $e['created_at'],
            ], Database::fetchAll(
                'SELECT e.*, u.name AS user_name FROM av_events e LEFT JOIN users u ON u.id = e.user_id
                  ORDER BY e.created_at DESC, e.id DESC LIMIT 30'
            )),
        ];
    }
}
