<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Notifikasi email ketika dokumen dibagikan.
 * Dikirim setelah respons ke browser selesai (lihat Mailer::defer), satu email per penerima.
 */
final class Notifier
{
    /**
     * @param array $sharer user yang membagikan
     * @param array{id: int, title: string} $doc
     * @param list<array{type: string, id: int, permission: string}> $newShares target yang BARU ditambahkan
     */
    public static function documentShared(array $sharer, array $doc, array $newShares, string $note = '', bool $sendEmail = true): void
    {
        if ($newShares === []) {
            return;
        }
        $recipients = self::recipients($newShares, $sharer['id']);
        if ($recipients === []) {
            return;
        }

        // Notifikasi di aplikasi selalu dibuat.
        foreach (['download', 'view'] as $perm) {
            $ids = array_column(array_filter($recipients, static fn ($r) => $r['permission'] === $perm), 'id');
            Notifications::create(
                $ids,
                'share',
                $sharer['name'] . ' membagikan "' . $doc['title'] . '"',
                ($perm === 'download' ? 'Anda bisa melihat dan mengunduh dokumen ini.' : 'Anda bisa melihat dokumen ini.')
                    . ($note !== '' ? "\nPesan: $note" : ''),
                '/documents/' . $doc['id'],
                (int) $doc['id'],
                $sharer['id']
            );
        }

        $recipients = array_values(array_filter($recipients, static fn ($r) => !empty($r['email'])));
        if (!$sendEmail || !Mailer::enabled() || $recipients === []) {
            return;
        }

        Mailer::defer(static function () use ($sharer, $doc, $recipients, $note) {
            $url = Mailer::appUrl() . '/documents/' . $doc['id'];
            $title = htmlspecialchars($doc['title']);
            $from = htmlspecialchars($sharer['name']);
            $noteHtml = $note !== ''
                ? '<p style="background:#f3f5f8;border-left:3px solid #e2ae3a;padding:10px 14px;margin:16px 0">'
                    . nl2br(htmlspecialchars($note)) . '</p>'
                : '';

            foreach ($recipients as $r) {
                $access = $r['permission'] === 'download' ? 'melihat dan mengunduh' : 'melihat';
                $subject = $sharer['name'] . ' membagikan dokumen: ' . $doc['title'];
                $html = Mailer::layout(
                    'Dokumen dibagikan kepada Anda',
                    '<p>Halo ' . htmlspecialchars($r['name']) . ',</p>'
                    . "<p><strong>$from</strong> membagikan dokumen <strong>$title</strong> kepada Anda. "
                    . "Anda dapat $access dokumen ini.</p>" . $noteHtml
                    . '<p style="color:#677487">Login diperlukan untuk membuka dokumen.</p>',
                    'Buka dokumen',
                    $url
                );
                $text = "Halo {$r['name']},\n\n{$sharer['name']} membagikan dokumen \"{$doc['title']}\" kepada Anda. "
                    . "Anda dapat $access dokumen ini.\n\n" . ($note !== '' ? "Pesan: $note\n\n" : '') . "Buka: $url\n";

                Mailer::sendLogged('share', $sharer['id'], $doc['id'], [$r['email']], $subject, $html, $text);
            }
        });
    }

    /**
     * Penerima unik (user aktif). Izin "download" menang atas "view".
     *
     * @return list<array{id: int, name: string, email: string, permission: string}>
     */
    private static function recipients(array $shares, int $excludeUserId): array
    {
        $byUser = [];
        $add = static function (array $rows, string $permission) use (&$byUser, $excludeUserId) {
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                if ($id === $excludeUserId) {
                    continue;
                }
                $current = $byUser[$id]['permission'] ?? null;
                $byUser[$id] = [
                    'id' => $id,
                    'name' => $row['name'],
                    'email' => $row['email'],
                    'permission' => $current === 'download' ? 'download' : $permission,
                ];
            }
        };

        foreach ($shares as $share) {
            if ($share['type'] === 'user') {
                $rows = Database::fetchAll(
                    'SELECT id, name, email FROM users WHERE id = :id AND is_active = 1',
                    ['id' => $share['id']]
                );
            } else {
                $rows = Database::fetchAll(
                    'SELECT id, name, email FROM users WHERE department_id = :d AND is_active = 1',
                    ['d' => $share['id']]
                );
            }
            $add($rows, $share['permission']);
        }
        return array_values($byUser);
    }
}
