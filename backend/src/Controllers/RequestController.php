<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\Auth;
use App\Services\DocumentAccess;
use App\Services\Notifier;
use App\Services\Validator;

/**
 * Permintaan dokumen antar user / department.
 *
 *  - "new"    : minta dokumen baru ke seorang user atau sebuah department.
 *               Permintaan ke department bisa diproses SEMUA anggota department tersebut.
 *  - "access" : minta izin (unduh) untuk dokumen yang sudah bisa dilihat.
 *               Diproses pemilik dokumen, admin department dokumen itu, atau super admin.
 *
 * Memenuhi permintaan = dokumen asli dibagikan ke peminta (document_grants), bisa dicabut kapan saja.
 */
final class RequestController
{
    private const MAX_OPEN_PER_USER = 20;

    /** GET /api/requests?box=incoming|outgoing&status=open|closed|all */
    public function index(Request $request): void
    {
        $user = Auth::require();
        Session::release();
        $box = $request->query('box', 'incoming') === 'outgoing' ? 'outgoing' : 'incoming';
        $status = $request->query('status', 'open') ?? 'open';

        [$where, $params] = $box === 'incoming' ? self::incomingSql($user) : ['r.requester_id = :me', ['me' => $user['id']]];
        if ($status === 'open') {
            $where .= " AND r.status = 'open'";
        } elseif ($status === 'closed') {
            $where .= " AND r.status <> 'open'";
        }

        $rows = Database::fetchAll(
            'SELECT ' . self::COLUMNS . " FROM document_requests r " . self::JOINS . "
              WHERE $where
              ORDER BY r.status = 'open' DESC, r.created_at DESC, r.id DESC
              LIMIT 200",
            $params
        );
        Response::json(['data' => array_map(fn ($r) => $this->present($r, $user), $rows)]);
    }

    /** GET /api/requests/summary — jumlah permintaan terbuka (untuk badge) */
    public function summary(Request $request): void
    {
        $user = Auth::require();
        Session::release();
        Response::json([
            'incoming_open' => self::incomingOpenCount($user),
            'outgoing_open' => (int) Database::value(
                "SELECT COUNT(*) FROM document_requests WHERE requester_id = :me AND status = 'open'",
                ['me' => $user['id']]
            ),
        ]);
    }

    /** POST /api/requests */
    public function store(Request $request): void
    {
        $user = Auth::require();
        $kind = $request->string('kind', 'new');
        $message = mb_substr($request->string('message'), 0, 1000);
        $permission = $request->string('permission', 'download');

        $open = (int) Database::value(
            "SELECT COUNT(*) FROM document_requests WHERE requester_id = :me AND status = 'open'",
            ['me' => $user['id']]
        );
        if ($open >= self::MAX_OPEN_PER_USER) {
            throw new HttpException(429, 'Anda punya ' . self::MAX_OPEN_PER_USER . ' permintaan yang belum selesai. Tunggu atau batalkan sebagian dulu.');
        }

        $v = new Validator();
        $v->in('kind', $kind, ['new', 'access'], 'Jenis permintaan')
          ->in('permission', $permission, ['view', 'download'], 'Izin');
        $v->assert();

        if ($kind === 'access') {
            [$doc, $perm] = DocumentAccess::load($user, (int) $request->input('document_id', 0));
            if ($perm['download']) {
                throw new HttpException(409, 'Anda sudah bisa mengunduh dokumen ini.');
            }
            $dup = Database::value(
                "SELECT id FROM document_requests WHERE requester_id = :me AND kind = 'access' AND document_id = :d AND status = 'open'",
                ['me' => $user['id'], 'd' => $doc['id']]
            );
            if ($dup !== null) {
                throw new HttpException(409, 'Permintaan akses untuk dokumen ini masih menunggu jawaban.');
            }
            $data = [
                'kind' => 'access',
                'target_type' => 'user',
                'target_id' => (int) $doc['owner_id'],
                'document_id' => (int) $doc['id'],
                'title' => mb_substr('Izin unduh: ' . $doc['title'], 0, 200),
                'permission' => 'download',
                'due' => null,
            ];
        } else {
            $targetType = $request->string('target_type');
            $targetId = (int) $request->input('target_id', 0);
            $title = trim(preg_replace('/\s+/u', ' ', preg_replace('/[[:cntrl:]]/u', ' ', $request->string('title')) ?? '') ?? '');
            $due = $request->string('due_date');

            $v = new Validator();
            $v->in('target_type', $targetType, ['user', 'department'], 'Tujuan');
            $v->required('title', $title, 'Dokumen yang diminta');
            if ($title !== '') {
                $v->length('title', $title, 3, 200, 'Dokumen yang diminta');
            }
            if ($targetType === 'user') {
                if ($targetId === $user['id']) {
                    $v->add('target_id', 'Tidak bisa meminta dokumen ke diri sendiri.');
                } elseif (Database::value('SELECT id FROM users WHERE id = :id AND is_active = 1', ['id' => $targetId]) === null) {
                    $v->add('target_id', 'User tujuan tidak ditemukan atau nonaktif.');
                }
            } elseif ($targetType === 'department' && Database::value('SELECT id FROM departments WHERE id = :id', ['id' => $targetId]) === null) {
                $v->add('target_id', 'Department tujuan tidak ditemukan.');
            }
            if ($due !== '') {
                $date = \DateTime::createFromFormat('Y-m-d', $due);
                if ($date === false || $date->format('Y-m-d') !== $due) {
                    $v->add('due_date', 'Format tanggal tidak valid.');
                } elseif ($due < date('Y-m-d')) {
                    $v->add('due_date', 'Batas waktu tidak boleh di masa lalu.');
                }
            }
            $v->assert();

            $data = [
                'kind' => 'new',
                'target_type' => $targetType,
                'target_id' => $targetId,
                'document_id' => null,
                'title' => $title,
                'permission' => $permission,
                'due' => $due === '' ? null : $due,
            ];
        }

        $id = Database::insert(
            'INSERT INTO document_requests
                (kind, requester_id, target_type, target_id, document_id, title, message, permission, due_date)
             VALUES (:kind, :me, :tt, :tid, :doc, :title, :msg, :perm, :due)',
            [
                'kind' => $data['kind'], 'me' => $user['id'], 'tt' => $data['target_type'], 'tid' => $data['target_id'],
                'doc' => $data['document_id'], 'title' => $data['title'], 'msg' => $message === '' ? null : $message,
                'perm' => $data['permission'], 'due' => $data['due'],
            ]
        );

        $row = $this->find($id);
        $this->notifyHandlers($user, $row);
        Response::json(['data' => $this->present($row, $user)], 201);
    }

    /** POST /api/requests/{id}/fulfill {document_id?, permission?, note?} */
    public function fulfill(Request $request): void
    {
        $user = Auth::require();
        $row = $this->findHandleable($user, $request->param('id'));
        $permission = $request->string('permission', $row['permission']);
        $note = mb_substr($request->string('note'), 0, 1000);
        if (!in_array($permission, ['view', 'download'], true)) {
            throw HttpException::validation(['permission' => 'Izin tidak valid.']);
        }

        $docId = $row['kind'] === 'access' ? (int) $row['document_id'] : (int) $request->input('document_id', 0);
        if ($docId <= 0) {
            throw HttpException::validation(['document_id' => 'Pilih atau unggah dokumen yang akan diberikan.']);
        }
        [$doc, $perm] = DocumentAccess::load($user, $docId);
        if (!$perm['manage']) {
            throw HttpException::forbidden('Anda hanya bisa memberikan dokumen milik sendiri atau yang Anda kelola.');
        }

        Database::transaction(static function () use ($row, $doc, $permission, $note, $user) {
            Database::execute(
                'INSERT INTO document_grants (document_id, user_id, permission, request_id, granted_by)
                 VALUES (:d, :u, :p, :r, :by)
                 ON DUPLICATE KEY UPDATE permission = VALUES(permission), request_id = VALUES(request_id), granted_by = VALUES(granted_by)',
                ['d' => $doc['id'], 'u' => $row['requester_id'], 'p' => $permission, 'r' => $row['id'], 'by' => $user['id']]
            );
            Database::execute(
                "UPDATE document_requests
                    SET status = 'fulfilled', handled_by = :by, handled_at = NOW(), response_note = :note, fulfilled_document_id = :d
                  WHERE id = :id AND status = 'open'",
                ['by' => $user['id'], 'note' => $note === '' ? null : $note, 'd' => $doc['id'], 'id' => $row['id']]
            );
        });

        $access = $permission === 'download' ? 'melihat dan mengunduh' : 'melihat';
        Notifier::notifyUsers(
            [(int) $row['requester_id']],
            $user,
            'request_done',
            $user['name'] . ' memenuhi permintaan Anda: ' . $row['title'],
            "Dokumen \"{$doc['title']}\" kini bisa Anda $access." . ($note !== '' ? "\nCatatan: $note" : ''),
            '/documents/' . $doc['id'],
            (int) $doc['id'],
            'Permintaan dokumen dipenuhi',
            'Buka dokumen'
        );
        Response::json(['data' => $this->present($this->find((int) $row['id']), $user)]);
    }

    /** POST /api/requests/{id}/reject {note} */
    public function reject(Request $request): void
    {
        $user = Auth::require();
        $row = $this->findHandleable($user, $request->param('id'));
        $note = mb_substr($request->string('note'), 0, 1000);
        Database::execute(
            "UPDATE document_requests SET status = 'rejected', handled_by = :by, handled_at = NOW(), response_note = :note
              WHERE id = :id AND status = 'open'",
            ['by' => $user['id'], 'note' => $note === '' ? null : $note, 'id' => $row['id']]
        );
        Notifier::notifyUsers(
            [(int) $row['requester_id']],
            $user,
            'request_rejected',
            $user['name'] . ' menolak permintaan Anda: ' . $row['title'],
            $note !== '' ? "Alasan: $note" : null,
            '/inbox?tab=outgoing',
            $row['document_id'] === null ? null : (int) $row['document_id'],
            'Permintaan dokumen ditolak',
            'Lihat permintaan'
        );
        Response::json(['data' => $this->present($this->find((int) $row['id']), $user)]);
    }

    /** POST /api/requests/{id}/cancel — oleh peminta */
    public function cancel(Request $request): void
    {
        $user = Auth::require();
        $row = $this->find($request->param('id'));
        if ((int) $row['requester_id'] !== $user['id']) {
            throw HttpException::notFound('Permintaan tidak ditemukan.');
        }
        if ($row['status'] !== 'open') {
            throw new HttpException(409, 'Permintaan ini sudah diproses.');
        }
        Database::execute(
            "UPDATE document_requests SET status = 'cancelled', handled_at = NOW() WHERE id = :id AND status = 'open'",
            ['id' => $row['id']]
        );
        Response::json(['data' => $this->present($this->find((int) $row['id']), $user)]);
    }

    // ------------------------------------------------------------------

    private const COLUMNS = 'r.*, rq.name AS requester_name, rqd.name AS requester_department,
        CASE WHEN r.target_type = \'user\' THEN tu.name ELSE td.name END AS target_name,
        doc.title AS document_title, fd.title AS fulfilled_title, h.name AS handler_name,
        doc.department_id AS document_department_id, doc.space AS document_space';

    private const JOINS = 'JOIN users rq ON rq.id = r.requester_id
        JOIN departments rqd ON rqd.id = rq.department_id
        LEFT JOIN users tu ON r.target_type = \'user\' AND tu.id = r.target_id
        LEFT JOIN departments td ON r.target_type = \'department\' AND td.id = r.target_id
        LEFT JOIN documents doc ON doc.id = r.document_id
        LEFT JOIN documents fd ON fd.id = r.fulfilled_document_id
        LEFT JOIN users h ON h.id = r.handled_by';

    /** Permintaan yang boleh diproses user ini. */
    public static function incomingOpenCount(array $user): int
    {
        [$where, $params] = self::incomingSql($user);
        return (int) Database::value("SELECT COUNT(*) FROM document_requests r WHERE $where AND r.status = 'open'", $params);
    }

    private static function incomingSql(array $user): array
    {
        $sql = "((r.target_type = 'user' AND r.target_id = :in_uid)
              OR (r.kind = 'new' AND r.target_type = 'department' AND r.target_id = :in_dept)";
        $params = ['in_uid' => $user['id'], 'in_dept' => $user['department_id']];
        if ($user['role'] === 'dept_admin') {
            $sql .= " OR (r.kind = 'access' AND EXISTS (
                        SELECT 1 FROM documents x WHERE x.id = r.document_id
                           AND x.department_id = :in_dept2 AND x.space = 'department'))";
            $params['in_dept2'] = $user['department_id'];
        }
        return [$sql . ') AND r.requester_id <> :in_self', $params + ['in_self' => $user['id']]];
    }

    private function canHandle(array $user, array $row): bool
    {
        if ((int) $row['requester_id'] === $user['id']) {
            return false;
        }
        if (Auth::isSuperAdmin($user)) {
            return true;
        }
        if ($row['target_type'] === 'user' && (int) $row['target_id'] === $user['id']) {
            return true;
        }
        if ($row['kind'] === 'new' && $row['target_type'] === 'department' && (int) $row['target_id'] === $user['department_id']) {
            return true;
        }
        return $row['kind'] === 'access' && $user['role'] === 'dept_admin'
            && (int) $row['document_department_id'] === $user['department_id'] && $row['document_space'] === 'department';
    }

    private function find(int $id): array
    {
        $row = Database::fetch('SELECT ' . self::COLUMNS . ' FROM document_requests r ' . self::JOINS . ' WHERE r.id = :id', ['id' => $id]);
        if ($row === null) {
            throw HttpException::notFound('Permintaan tidak ditemukan.');
        }
        return $row;
    }

    private function findHandleable(array $user, int $id): array
    {
        $row = $this->find($id);
        if (!$this->canHandle($user, $row)) {
            throw HttpException::notFound('Permintaan tidak ditemukan.');
        }
        if ($row['status'] !== 'open') {
            throw new HttpException(409, 'Permintaan ini sudah diproses.');
        }
        return $row;
    }

    /** Beri tahu semua yang bisa memproses permintaan baru. */
    private function notifyHandlers(array $requester, array $row): void
    {
        if ($row['target_type'] === 'user') {
            $ids = [(int) $row['target_id']];
        } else {
            $ids = array_column(Database::fetchAll(
                'SELECT id FROM users WHERE department_id = :d AND is_active = 1',
                ['d' => $row['target_id']]
            ), 'id');
        }
        if ($row['kind'] === 'access') {
            // Admin department dokumen ikut diberi tahu (bila pemilik sedang tidak ada).
            $ids = array_merge($ids, array_column(Database::fetchAll(
                "SELECT id FROM users WHERE department_id = :d AND role = 'dept_admin' AND is_active = 1",
                ['d' => $row['document_department_id']]
            ), 'id'));
        }

        $body = ($row['kind'] === 'access' ? 'Meminta izin unduh untuk dokumen ini.' : 'Untuk: ' . $row['target_name'])
            . ($row['due_date'] ? "\nBatas waktu: " . date('d-m-Y', strtotime($row['due_date'])) : '')
            . ($row['message'] ? "\nPesan: " . $row['message'] : '');

        Notifier::notifyUsers(
            $ids,
            $requester,
            'request',
            $requester['name'] . ' (' . $requester['department_name'] . ') meminta: ' . $row['title'],
            $body,
            '/inbox?tab=incoming',
            $row['document_id'] === null ? null : (int) $row['document_id'],
            'Permintaan dokumen baru',
            'Proses permintaan'
        );
    }

    private function present(array $r, array $user): array
    {
        return [
            'id' => (int) $r['id'],
            'kind' => $r['kind'],
            'title' => $r['title'],
            'message' => $r['message'],
            'permission' => $r['permission'],
            'due_date' => $r['due_date'],
            'status' => $r['status'],
            'created_at' => $r['created_at'],
            'handled_at' => $r['handled_at'],
            'response_note' => $r['response_note'],
            'requester' => ['id' => (int) $r['requester_id'], 'name' => $r['requester_name'], 'department' => $r['requester_department']],
            'target' => ['type' => $r['target_type'], 'id' => (int) $r['target_id'], 'name' => $r['target_name']],
            'document' => $r['document_id'] === null ? null : ['id' => (int) $r['document_id'], 'title' => $r['document_title']],
            'fulfilled_document' => $r['fulfilled_document_id'] === null ? null
                : ['id' => (int) $r['fulfilled_document_id'], 'title' => $r['fulfilled_title']],
            'handled_by' => $r['handler_name'],
            'can_handle' => $r['status'] === 'open' && $this->canHandle($user, $r),
            'can_cancel' => $r['status'] === 'open' && (int) $r['requester_id'] === $user['id'],
        ];
    }
}
