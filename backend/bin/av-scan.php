<?php

declare(strict_types=1);

/*
 * Scan ulang dokumen yang tersimpan dengan ClamAV.
 *
 * Yang discan: dokumen yang belum pernah discan, yang menunggu (pending), dan dokumen
 * bersih yang scan terakhirnya lebih lama dari av_rescan_days (bawaan 7 hari), sehingga
 * virus yang baru dikenali database terbaru tetap tertangkap. Dokumen di Sampah ikut discan.
 * Dokumen yang terdeteksi langsung dikarantina dan super admin + pemilik diberi tahu.
 *
 *   php bin/av-scan.php            satu putaran lalu selesai
 *   php bin/av-scan.php --loop     terus berjalan (dipakai service "scheduler" di Docker Compose)
 *
 * Pengaturan lewat env: AV_SCAN_INTERVAL_MINUTES (jeda antar putaran, bawaan 60),
 * AV_SCAN_BATCH (maksimal dokumen per putaran, bawaan 500).
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Config;
use App\Core\Database;
use App\Services\Antivirus;
use App\Services\FileStorage;
use App\Services\Notifier;
use App\Services\Settings;

$loop = in_array('--loop', $argv, true);
$interval = max(1, Config::int('AV_SCAN_INTERVAL_MINUTES', 60)) * 60;
$batch = max(1, Config::int('AV_SCAN_BATCH', 500));

function out(string $msg): void
{
    fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] $msg\n");
}

function runOnce(int $batch): void
{
    Settings::refresh();
    if (!Antivirus::active()) {
        out('Antivirus tidak aktif (CLAMAV_HOST kosong atau dimatikan di Pengaturan). Lewati.');
        return;
    }
    $status = Antivirus::status();
    if (!$status['ok']) {
        out('clamd belum siap: ' . $status['error']);
        return;
    }

    $days = Antivirus::rescanDays();
    $docs = Database::fetchAll(
        "SELECT d.id, d.title, d.original_name, d.stored_path, d.owner_id, d.scan_status
           FROM documents d
          WHERE d.scan_status IN ('unscanned', 'pending')
             OR (d.scan_status = 'clean' AND (d.scanned_at IS NULL OR d.scanned_at < NOW() - INTERVAL $days DAY))
          ORDER BY d.scan_status = 'clean', d.scanned_at IS NOT NULL, d.scanned_at, d.id
          LIMIT $batch"
    );
    if ($docs === []) {
        return;
    }

    $clean = 0;
    $found = 0;
    $failed = 0;
    foreach ($docs as $doc) {
        try {
            $path = FileStorage::absolute((string) $doc['stored_path']);
        } catch (\Throwable $e) {
            $failed++;
            continue;
        }
        if (!is_file($path)) {
            $failed++;
            continue;
        }
        $scan = Antivirus::scanFile($path);

        if ($scan['result'] === Antivirus::CLEAN) {
            Database::execute(
                "UPDATE documents SET scan_status = 'clean', scan_signature = NULL, scanned_at = NOW() WHERE id = :id AND scan_status <> 'infected'",
                ['id' => $doc['id']]
            );
            $clean++;
            continue;
        }

        if ($scan['result'] === Antivirus::INFECTED) {
            Database::execute(
                "UPDATE documents SET scan_status = 'infected', scan_signature = :s, scanned_at = NOW() WHERE id = :id",
                ['id' => $doc['id'], 's' => mb_substr((string) $scan['signature'], 0, 200)]
            );
            Antivirus::log('quarantined', null, (int) $doc['id'], (string) $doc['original_name'], $scan['signature']);
            $title = 'Dokumen dikarantina: "' . mb_substr((string) $doc['title'], 0, 120) . '"';
            $body = "Scan ulang menemukan {$scan['signature']}. Dokumen tidak bisa dibuka, diunduh, disalin, atau dikirim sampai ditinjau Super Admin.";
            Antivirus::alertAdmins($title, $body, (int) $doc['id'], null);
            Notifier::notifyUsers([(int) $doc['owner_id']], ['id' => 0], 'virus', $title, $body, '/documents/' . $doc['id'], (int) $doc['id'], 'Peringatan antivirus', 'Lihat dokumen');
            $found++;
            out("TERDETEKSI #{$doc['id']} {$doc['original_name']}: {$scan['signature']}");
            continue;
        }

        $failed++;
        out("Gagal scan #{$doc['id']}: {$scan['error']}");
        if (str_contains((string) $scan['error'], 'tidak bisa dihubungi') || str_contains((string) $scan['error'], 'tidak menjawab')) {
            out('clamd berhenti menjawab. Putaran dihentikan, dicoba lagi nanti.');
            break;
        }
    }
    Settings::set(['av_last_run' => date('Y-m-d H:i:s')]);
    out("Selesai: $clean bersih, $found terdeteksi, $failed gagal, dari " . count($docs) . ' dokumen.');
}

do {
    try {
        runOnce($batch);
    } catch (\Throwable $e) {
        out('Error: ' . $e->getMessage());
        if (!$loop) {
            exit(1);
        }
    }
    if ($loop) {
        sleep($interval);
    }
} while ($loop);
