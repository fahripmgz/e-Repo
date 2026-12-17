<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Notifikasi di dalam aplikasi (lonceng & Inbox).
 * Notifikasi lebih dari 90 hari dibersihkan otomatis.
 */
final class Notifications
{
    private const KEEP_DAYS = 90;

    /**
     * @param list<int> $userIds penerima; pelaku (actor) otomatis dikecualikan
     */
    public static function create(array $userIds, string $type, string $title, ?string $body = null, ?string $link = null, ?int $documentId = null, ?int $actorId = null): void
    {
        $userIds = array_values(array_unique(array_filter(
            array_map('intval', $userIds),
            static fn ($id) => $id > 0 && $id !== $actorId
        )));
        foreach ($userIds as $userId) {
            Database::execute(
                'INSERT INTO notifications (user_id, type, title, body, link, document_id, actor_id)
                 VALUES (:u, :type, :title, :body, :link, :doc, :actor)',
                [
                    'u' => $userId,
                    'type' => $type,
                    'title' => mb_substr($title, 0, 255),
                    'body' => $body === null ? null : mb_substr($body, 0, 2000),
                    'link' => $link,
                    'doc' => $documentId,
                    'actor' => $actorId,
                ]
            );
        }
    }

    public static function unreadCount(int $userId): int
    {
        return (int) Database::value(
            'SELECT COUNT(*) FROM notifications WHERE user_id = :u AND read_at IS NULL',
            ['u' => $userId]
        );
    }

    public static function list(int $userId, bool $unreadOnly, int $page, int $perPage): array
    {
        if (random_int(1, 20) === 1) {
            Database::execute('DELETE FROM notifications WHERE created_at < NOW() - INTERVAL ' . self::KEEP_DAYS . ' DAY');
        }
        $where = 'n.user_id = :u' . ($unreadOnly ? ' AND n.read_at IS NULL' : '');
        $total = (int) Database::value("SELECT COUNT(*) FROM notifications n WHERE $where", ['u' => $userId]);
        $offset = ($page - 1) * $perPage;
        $rows = Database::fetchAll(
            "SELECT n.*, a.name AS actor_name
               FROM notifications n
               LEFT JOIN users a ON a.id = n.actor_id
              WHERE $where
              ORDER BY n.created_at DESC, n.id DESC
              LIMIT $perPage OFFSET $offset",
            ['u' => $userId]
        );
        return [
            'total' => $total,
            'data' => array_map(static fn ($r) => [
                'id' => (int) $r['id'],
                'type' => $r['type'],
                'title' => $r['title'],
                'body' => $r['body'],
                'link' => $r['link'],
                'actor' => $r['actor_name'],
                'read' => $r['read_at'] !== null,
                'created_at' => $r['created_at'],
            ], $rows),
        ];
    }

    /** @param list<int>|null $ids null = semua */
    public static function markRead(int $userId, ?array $ids): void
    {
        if ($ids === null) {
            Database::execute('UPDATE notifications SET read_at = NOW() WHERE user_id = :u AND read_at IS NULL', ['u' => $userId]);
            return;
        }
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === []) {
            return;
        }
        [$in, $params] = Database::inClause('n', array_slice($ids, 0, 500));
        Database::execute(
            "UPDATE notifications SET read_at = NOW() WHERE user_id = :u AND read_at IS NULL AND id IN ($in)",
            $params + ['u' => $userId]
        );
    }

    public static function delete(int $userId, ?int $id): void
    {
        if ($id === null) {
            Database::execute('DELETE FROM notifications WHERE user_id = :u AND read_at IS NOT NULL', ['u' => $userId]);
            return;
        }
        Database::execute('DELETE FROM notifications WHERE user_id = :u AND id = :id', ['u' => $userId, 'id' => $id]);
    }
}
