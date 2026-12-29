<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;

/**
 * Pemindai antivirus lewat clamd (ClamAV) dengan perintah INSTREAM melalui TCP.
 *
 * File dikirim berupa potongan (panjang 4 byte big-endian + data), diakhiri potongan
 * kosong. clamd menjawab "stream: OK", "stream: <Nama> FOUND", atau "... ERROR".
 *
 * Aktif bila CLAMAV_HOST diisi (Docker Compose: "clamav") dan super admin tidak mematikannya.
 */
final class Antivirus
{
    public const CLEAN = 'clean';
    public const INFECTED = 'infected';
    public const ERROR = 'error';

    private const CHUNK = 65536;

    /** ClamAV terpasang di server (CLAMAV_HOST diisi). */
    public static function installed(): bool
    {
        return trim((string) Config::get('CLAMAV_HOST', '')) !== '';
    }

    /** Scan dijalankan untuk upload baru. */
    public static function active(): bool
    {
        return self::installed() && Settings::get('av_enabled') === '1';
    }

    /** Upload ditolak saat pemindai tidak bisa dihubungi (bawaan) atau tetap diterima lalu discan nanti. */
    public static function rejectWhenDown(): bool
    {
        return Settings::get('av_on_error') !== 'accept';
    }

    public static function rescanDays(): int
    {
        return max(1, min(90, (int) Settings::get('av_rescan_days')));
    }

    /** @return array{ok: bool, version: ?string, error: ?string} */
    public static function status(): array
    {
        if (!self::installed()) {
            return ['ok' => false, 'version' => null, 'error' => 'ClamAV belum dipasang di server (CLAMAV_HOST kosong).'];
        }
        try {
            $sock = self::connect(5);
            fwrite($sock, "zVERSION\0");
            $reply = self::readReply($sock);
            fclose($sock);
            return ['ok' => $reply !== '', 'version' => $reply !== '' ? $reply : null, 'error' => $reply === '' ? 'clamd tidak menjawab.' : null];
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'version' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * Scan satu file di disk.
     *
     * @return array{result: string, signature: ?string, error: ?string}
     */
    public static function scanFile(string $path): array
    {
        $in = @fopen($path, 'rb');
        if ($in === false) {
            return ['result' => self::ERROR, 'signature' => null, 'error' => 'File tidak bisa dibaca untuk discan.'];
        }
        try {
            return self::scanStream($in);
        } finally {
            fclose($in);
        }
    }

    /** @return array{result: string, signature: ?string, error: ?string} */
    public static function scanString(string $data): array
    {
        $in = fopen('php://temp', 'w+b');
        fwrite($in, $data);
        rewind($in);
        try {
            return self::scanStream($in);
        } finally {
            fclose($in);
        }
    }

    /**
     * File uji EICAR: string standar yang dikenali semua antivirus, tidak berbahaya.
     * Disusun dari potongan supaya file kode ini sendiri tidak dianggap virus.
     */
    public static function eicar(): string
    {
        return 'X5O!P%@AP[4\\PZX54(P^)7CC)7}$' . 'EICAR-STANDARD-ANTIVIRUS-' . 'TEST-FILE!$H+H*';
    }

    /** Catat kejadian antivirus. */
    public static function log(string $kind, ?int $userId, ?int $documentId, string $fileName, ?string $signature): void
    {
        Database::execute(
            'INSERT INTO av_events (kind, user_id, document_id, file_name, signature) VALUES (:k, :u, :d, :f, :s)',
            ['k' => $kind, 'u' => $userId, 'd' => $documentId, 'f' => mb_substr($fileName, 0, 255), 's' => $signature === null ? null : mb_substr($signature, 0, 200)]
        );
    }

    /** Notifikasi (dan email bila aktif) ke semua super admin. */
    public static function alertAdmins(string $title, string $body, ?int $documentId, ?int $actorId): void
    {
        $ids = array_map('intval', array_column(Database::fetchAll(
            "SELECT id FROM users WHERE role = 'super_admin' AND is_active = 1"
        ), 'id'));
        if ($ids === []) {
            return;
        }
        $actor = ['id' => $actorId ?? 0];
        Notifier::notifyUsers($ids, $actor, 'virus', $title, $body, '/admin/settings#antivirus', $documentId, 'Peringatan antivirus', 'Lihat di Pengaturan');
    }

    // ------------------------------------------------------------------

    /** @param resource $in */
    private static function scanStream($in): array
    {
        try {
            $sock = self::connect(Config::int('CLAMAV_TIMEOUT', 120));
        } catch (\RuntimeException $e) {
            return ['result' => self::ERROR, 'signature' => null, 'error' => $e->getMessage()];
        }
        try {
            fwrite($sock, "zINSTREAM\0");
            while (!feof($in)) {
                $chunk = fread($in, self::CHUNK);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                if (@fwrite($sock, pack('N', strlen($chunk)) . $chunk) === false) {
                    // clamd memutus koneksi lebih dulu (mis. batas ukuran): baca alasannya.
                    break;
                }
            }
            @fwrite($sock, pack('N', 0));
            $reply = self::readReply($sock);
        } finally {
            fclose($sock);
        }
        return self::parseReply($reply);
    }

    /** @return array{result: string, signature: ?string, error: ?string} */
    public static function parseReply(string $reply): array
    {
        if ($reply === '') {
            return ['result' => self::ERROR, 'signature' => null, 'error' => 'clamd tidak menjawab (waktu habis).'];
        }
        if (preg_match('/^stream: OK$/', $reply)) {
            return ['result' => self::CLEAN, 'signature' => null, 'error' => null];
        }
        if (preg_match('/^stream: (.+) FOUND$/', $reply, $m)) {
            return ['result' => self::INFECTED, 'signature' => trim($m[1]), 'error' => null];
        }
        if (str_contains($reply, 'size limit exceeded')) {
            return ['result' => self::ERROR, 'signature' => null, 'error' => 'File melebihi batas ukuran scan antivirus (StreamMaxLength).'];
        }
        return ['result' => self::ERROR, 'signature' => null, 'error' => 'Jawaban clamd tidak dikenal: ' . mb_substr($reply, 0, 120)];
    }

    /** @return resource */
    private static function connect(int $timeout)
    {
        $host = trim((string) Config::get('CLAMAV_HOST', ''));
        $port = Config::int('CLAMAV_PORT', 3310);
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client("tcp://$host:$port", $errno, $errstr, 5);
        if ($sock === false) {
            throw new \RuntimeException("Pemindai antivirus tidak bisa dihubungi ($host:$port): $errstr");
        }
        stream_set_timeout($sock, max(5, $timeout));
        return $sock;
    }

    /** @param resource $sock */
    private static function readReply($sock): string
    {
        $reply = '';
        while (!feof($sock)) {
            $part = fread($sock, 4096);
            if ($part === false || $part === '') {
                $meta = stream_get_meta_data($sock);
                if ($meta['timed_out']) {
                    break;
                }
                continue;
            }
            $reply .= $part;
            if (str_contains($reply, "\0")) {
                break;
            }
        }
        return trim(str_replace("\0", '', $reply));
    }
}
