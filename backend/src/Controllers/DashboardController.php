<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\Auth;
use App\Services\DocumentAccess;

/**
 * Ringkasan untuk halaman Dashboard. Semua angka dihitung hanya dari dokumen
 * yang boleh dilihat user (super admin: seluruh perusahaan).
 */
final class DashboardController
{
    private const ACTIVITY_DAYS = 30;
    private const HISTORY_DAYS = 730;
    private const CACHE_SECONDS = 60;

    public function index(Request $request): void
    {
        $user = Auth::require();
        Session::release();

        // Ringkasan di-cache 60 detik per user: angka dashboard tidak perlu detik-per-detik.
        $cacheFile = sys_get_temp_dir() . '/erepo-dash2-' . $user['id'] . '-' . md5($user['role'] . $user['department_id']) . '.json';
        if (is_file($cacheFile) && filemtime($cacheFile) > time() - self::CACHE_SECONDS) {
            header('X-Cache: HIT');
            Response::json(json_decode((string) file_get_contents($cacheFile), true));
        }

        [$visible, $params] = DocumentAccess::visibleSql($user);
        $isSuper = Auth::isSuperAdmin($user);

        $totals = Database::fetch(
            "SELECT COUNT(*) AS documents,
                    COALESCE(SUM(d.size_bytes), 0) AS bytes,
                    COALESCE(SUM(d.created_at >= NOW() - INTERVAL 30 DAY), 0) AS recent,
                    COALESCE(SUM(d.owner_id = :me), 0) AS mine
               FROM documents d
              WHERE $visible",
            $params + ['me' => $user['id']]
        );

        // Aktivitas upload per hari (30 hari terakhir), hari kosong diisi 0.
        $rows = Database::fetchAll(
            "SELECT DATE(d.created_at) AS day, COUNT(*) AS c
               FROM documents d
              WHERE $visible AND d.created_at >= CURDATE() - INTERVAL " . (self::ACTIVITY_DAYS - 1) . " DAY
              GROUP BY DATE(d.created_at)",
            $params
        );
        $byDay = array_column($rows, 'c', 'day');
        $activity = [];
        for ($i = self::ACTIVITY_DAYS - 1; $i >= 0; $i--) {
            $day = date('Y-m-d', strtotime("-$i day"));
            $activity[] = ['date' => $day, 'count' => (int) ($byDay[$day] ?? 0)];
        }

        // Rincian upload per hari & jenis file selama 2 tahun (untuk filter periode di tampilan
        // dan perbandingan dengan periode sebelumnya). Format ringkas: [tanggal, ekstensi, jumlah, byte].
        $uploads = array_map(static fn ($r) => [$r['day'], $r['extension'], (int) $r['c'], (int) $r['b']], Database::fetchAll(
            "SELECT DATE(d.created_at) AS day, d.extension, COUNT(*) AS c, COALESCE(SUM(d.size_bytes), 0) AS b
               FROM documents d
              WHERE $visible AND d.created_at >= CURDATE() - INTERVAL " . (self::HISTORY_DAYS - 1) . " DAY
              GROUP BY DATE(d.created_at), d.extension
              ORDER BY day",
            $params
        ));

        $types = Database::fetchAll(
            "SELECT d.extension, COUNT(*) AS c, SUM(d.size_bytes) AS b
               FROM documents d
              WHERE $visible
              GROUP BY d.extension
              ORDER BY c DESC, d.extension
              LIMIT 8",
            $params
        );

        // "Lemari arsip": dokumen per department.
        if ($isSuper) {
            $departments = Database::fetchAll(
                'SELECT dep.id, dep.code, dep.name,
                        COUNT(d.id) AS c, COALESCE(SUM(d.size_bytes), 0) AS b,
                        (SELECT COUNT(*) FROM users u WHERE u.department_id = dep.id AND u.is_active = 1) AS users,
                        (SELECT COUNT(*) FROM folders f WHERE f.space = \'department\' AND f.department_id = dep.id AND f.deleted_at IS NULL) AS folders
                   FROM departments dep
                   LEFT JOIN documents d ON d.department_id = dep.id AND d.deleted_at IS NULL
                  GROUP BY dep.id, dep.code, dep.name
                  ORDER BY b DESC, dep.name'
            );
        } else {
            $departments = Database::fetchAll(
                "SELECT dep.id, dep.code, dep.name, COUNT(d.id) AS c, COALESCE(SUM(d.size_bytes), 0) AS b,
                        NULL AS users, NULL AS folders
                   FROM documents d
                   JOIN departments dep ON dep.id = d.department_id
                  WHERE $visible
                  GROUP BY dep.id, dep.code, dep.name
                  ORDER BY b DESC, dep.name",
                $params
            );
        }

        $recent = Database::fetchAll(
            'SELECT ' . DocumentAccess::SELECT_COLUMNS . ' FROM documents d ' . DocumentAccess::JOINS . "
              WHERE $visible
              ORDER BY d.created_at DESC, d.id DESC
              LIMIT 6",
            $params
        );
        $shareMap = DocumentAccess::sharePermissionsFor($user, array_map(static fn ($r) => (int) $r['id'], $recent));

        $people = null;
        if ($isSuper) {
            $people = Database::fetch(
                'SELECT COUNT(*) AS total, COALESCE(SUM(is_active = 1), 0) AS active FROM users'
            );
        } elseif ($user['role'] === 'dept_admin') {
            $people = Database::fetch(
                'SELECT COUNT(*) AS total, COALESCE(SUM(is_active = 1), 0) AS active FROM users WHERE department_id = :d',
                ['d' => $user['department_id']]
            );
        }

        $payload = [
            'scope' => $isSuper ? 'company' : 'accessible',
            'totals' => [
                'documents' => (int) $totals['documents'],
                'bytes' => (int) $totals['bytes'],
                'recent' => (int) $totals['recent'],
                'mine' => (int) $totals['mine'],
            ],
            'people' => $people === null ? null : ['total' => (int) $people['total'], 'active' => (int) $people['active']],
            'activity' => $activity,
            'uploads' => $uploads,
            'today' => date('Y-m-d'),
            'types' => array_map(static fn ($t) => [
                'extension' => $t['extension'],
                'count' => (int) $t['c'],
                'bytes' => (int) $t['b'],
            ], $types),
            'departments' => array_map(static fn ($d) => [
                'id' => (int) $d['id'],
                'code' => $d['code'],
                'name' => $d['name'],
                'count' => (int) $d['c'],
                'bytes' => (int) $d['b'],
                'users' => $d['users'] === null ? null : (int) $d['users'],
                'folders' => $d['folders'] === null ? null : (int) $d['folders'],
            ], $departments),
            'recent' => array_map(
                static fn ($row) => DocumentController::present(
                    $row,
                    DocumentAccess::evaluate($user, $row, $shareMap[(int) $row['id']] ?? [])
                ),
                $recent
            ),
            'generated_at' => date('Y-m-d H:i:s'),
        ];
        @file_put_contents($cacheFile, json_encode($payload, JSON_UNESCAPED_UNICODE), LOCK_EX);
        Response::json($payload);
    }
}
