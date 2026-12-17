<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use RuntimeException;

/**
 * Pengirim email lewat SMTP (tanpa library tambahan).
 * Konfigurasi dari .env: MAIL_HOST, MAIL_PORT, MAIL_ENCRYPTION (tls|ssl|none),
 * MAIL_USERNAME, MAIL_PASSWORD, MAIL_FROM_ADDRESS, MAIL_FROM_NAME.
 */
final class Mailer
{
    private const TIMEOUT = 20;

    /** @var list<callable> pekerjaan yang dijalankan setelah respons terkirim ke browser */
    private static array $deferred = [];

    public static function enabled(): bool
    {
        return Config::get('MAIL_HOST') !== null && Config::get('MAIL_FROM_ADDRESS') !== null;
    }

    public static function info(): array
    {
        return [
            'enabled' => self::enabled(),
            'host' => Config::get('MAIL_HOST'),
            'port' => Config::int('MAIL_PORT', 587),
            'encryption' => Config::get('MAIL_ENCRYPTION', 'tls'),
            'from' => Config::get('MAIL_FROM_ADDRESS'),
            'from_name' => self::fromName(),
            'max_attachment_mb' => self::maxAttachmentMb(),
            'allowed_domains' => self::allowedDomains(),
        ];
    }

    public static function maxAttachmentMb(): int
    {
        return max(1, Config::int('MAIL_MAX_ATTACHMENT_MB', 10));
    }

    /** @return list<string> kosong = semua domain diizinkan */
    public static function allowedDomains(): array
    {
        $raw = (string) Config::get('MAIL_ALLOWED_DOMAINS', '');
        return array_values(array_filter(array_map(static fn ($d) => strtolower(trim($d)), explode(',', $raw))));
    }

    public static function domainAllowed(string $email): bool
    {
        $allowed = self::allowedDomains();
        if ($allowed === []) {
            return true;
        }
        $domain = strtolower(substr(strrchr($email, '@') ?: '', 1));
        return in_array($domain, $allowed, true);
    }

    public static function appUrl(): string
    {
        return rtrim((string) Config::get('APP_URL', 'http://localhost:8080'), '/');
    }

    // ------------------------------------------------------------------ antrean

    /** Menjalankan pekerjaan (mis. kirim notifikasi) setelah respons dikirim, agar UI tidak menunggu. */
    public static function defer(callable $job): void
    {
        if (self::$deferred === []) {
            register_shutdown_function([self::class, 'runDeferred']);
        }
        self::$deferred[] = $job;
    }

    public static function runDeferred(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        ignore_user_abort(true);
        set_time_limit(300);
        foreach (self::$deferred as $job) {
            try {
                $job();
            } catch (\Throwable $e) {
                error_log('[repository] tugas latar gagal: ' . $e->getMessage());
            }
        }
        self::$deferred = [];
    }

    // ------------------------------------------------------------------ kirim

    /**
     * @param list<string> $to
     * @param list<array{name: string, path: string, mime: string}> $attachments
     */
    public static function send(array $to, string $subject, string $html, string $text, array $attachments = []): void
    {
        if (!self::enabled()) {
            throw new RuntimeException('Email belum dikonfigurasi di server (MAIL_HOST di file .env).');
        }
        $to = array_values(array_unique($to));
        if ($to === []) {
            return;
        }

        $message = self::buildMessage($to, $subject, $html, $text, $attachments);
        $smtp = new SmtpConnection();
        try {
            $smtp->open();
            $smtp->command('MAIL FROM:<' . Config::get('MAIL_FROM_ADDRESS') . '>', [250]);
            foreach ($to as $rcpt) {
                $smtp->command('RCPT TO:<' . $rcpt . '>', [250, 251]);
            }
            $smtp->command('DATA', [354]);
            $smtp->data($message);
            $smtp->command('QUIT', [221]);
        } finally {
            $smtp->close();
        }
    }

    /** Kirim + catat ke email_logs. Mengembalikan true bila terkirim. */
    public static function sendLogged(string $kind, ?int $userId, ?int $documentId, array $to, string $subject, string $html, string $text, array $attachments = []): bool
    {
        $error = null;
        try {
            self::send($to, $subject, $html, $text, $attachments);
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        Database::execute(
            'INSERT INTO email_logs (user_id, document_id, kind, recipients, subject, status, error)
             VALUES (:u, :d, :k, :r, :s, :st, :e)',
            [
                'u' => $userId, 'd' => $documentId, 'k' => $kind, 'r' => implode(', ', $to),
                's' => mb_substr($subject, 0, 255), 'st' => $error === null ? 'sent' : 'failed', 'e' => $error,
            ]
        );
        if ($error !== null) {
            error_log('[repository] email gagal: ' . $error);
        }
        return $error === null;
    }

    // ------------------------------------------------------------------ template

    /** Bungkus isi email dengan tata letak standar aplikasi. */
    public static function layout(string $heading, string $bodyHtml, ?string $buttonLabel = null, ?string $buttonUrl = null): string
    {
        $app = htmlspecialchars(Settings::get('app_name'));
        $button = '';
        if ($buttonLabel !== null && $buttonUrl !== null) {
            $button = '<p style="margin:28px 0 8px"><a href="' . htmlspecialchars($buttonUrl) . '" '
                . 'style="background:#0b6e69;color:#ffffff;text-decoration:none;font-weight:600;padding:12px 20px;border-radius:8px;display:inline-block">'
                . htmlspecialchars($buttonLabel) . '</a></p>';
        }
        return '<!DOCTYPE html><html><body style="margin:0;background:#f3f5f8;font-family:Segoe UI,Arial,sans-serif;color:#172033">'
            . '<table width="100%" cellpadding="0" cellspacing="0" style="padding:32px 12px"><tr><td align="center">'
            . '<table width="560" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border:1px solid #e1e6ec;border-radius:14px">'
            . '<tr><td style="padding:22px 28px;border-bottom:4px solid #e2ae3a;font-weight:700;font-size:15px">' . $app . '</td></tr>'
            . '<tr><td style="padding:28px">'
            . '<h1 style="font-size:20px;margin:0 0 14px">' . htmlspecialchars($heading) . '</h1>'
            . '<div style="font-size:14px;line-height:1.6">' . $bodyHtml . '</div>' . $button
            . '</td></tr>'
            . '<tr><td style="padding:16px 28px;color:#677487;font-size:12px;border-top:1px solid #e1e6ec">'
            . 'Email ini dikirim otomatis oleh ' . $app . '. Jangan membalas email ini.</td></tr>'
            . '</table></td></tr></table></body></html>';
    }

    // ------------------------------------------------------------------ MIME

    private static function buildMessage(array $to, string $subject, string $html, string $text, array $attachments): string
    {
        $fromAddress = (string) Config::get('MAIL_FROM_ADDRESS');
        $domain = substr(strrchr($fromAddress, '@') ?: '@localhost', 1);
        $boundaryMixed = 'mix_' . bin2hex(random_bytes(12));
        $boundaryAlt = 'alt_' . bin2hex(random_bytes(12));

        $headers = [
            'Date: ' . date('r'),
            'From: ' . self::encodeHeader(self::fromName()) . ' <' . $fromAddress . '>',
            'To: ' . implode(', ', $to),
            'Subject: ' . self::encodeHeader($subject),
            'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $domain . '>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="' . $boundaryMixed . '"',
        ];

        $body = "--$boundaryMixed\r\n"
            . "Content-Type: multipart/alternative; boundary=\"$boundaryAlt\"\r\n\r\n"
            . "--$boundaryAlt\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text)) . "\r\n"
            . "--$boundaryAlt\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($html)) . "\r\n"
            . "--$boundaryAlt--\r\n";

        foreach ($attachments as $file) {
            $content = file_get_contents($file['path']);
            if ($content === false) {
                throw new RuntimeException('Lampiran tidak dapat dibaca.');
            }
            $name = self::encodeHeader($file['name']);
            $body .= "--$boundaryMixed\r\n"
                . 'Content-Type: ' . $file['mime'] . '; name="' . $name . "\"\r\n"
                . "Content-Transfer-Encoding: base64\r\n"
                . 'Content-Disposition: attachment; filename="' . $name . "\"\r\n\r\n"
                . chunk_split(base64_encode($content)) . "\r\n";
        }
        $body .= "--$boundaryMixed--\r\n";

        return implode("\r\n", $headers) . "\r\n\r\n" . $body;
    }

    private static function encodeHeader(string $value): string
    {
        $value = str_replace(["\r", "\n"], ' ', $value);
        return preg_match('/[^\x20-\x7E]/', $value) ? '=?UTF-8?B?' . base64_encode($value) . '?=' : $value;
    }

    private static function fromName(): string
    {
        return (string) Config::get('MAIL_FROM_NAME', Settings::get('app_name'));
    }
}

/**
 * Koneksi SMTP minimal: EHLO, STARTTLS / SSL, AUTH LOGIN.
 */
final class SmtpConnection
{
    /** @var resource|null */
    private $socket = null;

    public function open(): void
    {
        $host = (string) Config::get('MAIL_HOST');
        $port = Config::int('MAIL_PORT', 587);
        $encryption = strtolower((string) Config::get('MAIL_ENCRYPTION', 'tls'));
        $verify = Config::bool('MAIL_VERIFY_PEER', true);

        $context = stream_context_create(['ssl' => [
            'verify_peer' => $verify,
            'verify_peer_name' => $verify,
            'allow_self_signed' => !$verify,
        ]]);
        $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new RuntimeException("Tidak dapat terhubung ke server email $host:$port ($errstr).");
        }
        stream_set_timeout($socket, 20);
        $this->socket = $socket;

        $this->expect([220]);
        $ehloHost = gethostname() ?: 'localhost';
        $this->command('EHLO ' . $ehloHost, [250]);

        if ($encryption === 'tls') {
            $this->command('STARTTLS', [220]);
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('Gagal memulai koneksi TLS ke server email.');
            }
            $this->command('EHLO ' . $ehloHost, [250]);
        }

        $user = Config::get('MAIL_USERNAME');
        if ($user !== null) {
            $this->command('AUTH LOGIN', [334]);
            $this->command(base64_encode($user), [334]);
            $this->command(base64_encode((string) Config::get('MAIL_PASSWORD', '')), [235], 'Login SMTP ditolak (cek MAIL_USERNAME / MAIL_PASSWORD).');
        }
    }

    public function command(string $line, array $expect, ?string $failMessage = null): string
    {
        $this->write($line . "\r\n");
        return $this->expect($expect, $failMessage);
    }

    public function data(string $message): void
    {
        // Dot-stuffing: baris yang diawali titik diberi titik tambahan.
        $message = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $message)) ?? $message;
        $message = str_replace("\n", "\r\n", $message);
        $this->write($message . "\r\n.\r\n");
        $this->expect([250]);
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
        $this->socket = null;
    }

    private function write(string $data): void
    {
        $len = strlen($data);
        for ($written = 0; $written < $len; $written += $n) {
            $n = fwrite($this->socket, substr($data, $written, 65536));
            if ($n === false || $n === 0) {
                throw new RuntimeException('Koneksi ke server email terputus.');
            }
        }
    }

    private function expect(array $codes, ?string $failMessage = null): string
    {
        $response = '';
        while (($line = fgets($this->socket, 1024)) !== false) {
            $response .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        $code = (int) substr($response, 0, 3);
        if (!in_array($code, $codes, true)) {
            throw new RuntimeException($failMessage ?? 'Server email menolak: ' . trim($response ?: 'tidak ada respons'));
        }
        return $response;
    }
}
