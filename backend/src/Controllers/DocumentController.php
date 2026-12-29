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
use App\Services\DocumentAccess;
use App\Services\FileStorage;
use App\Services\FileTypes;
use App\Services\Folders;
use App\Services\Mailer;
use App\Services\Notifier;
use App\Services\Notifications;
use App\Services\Trash;
use App\Services\UploadRules;
use App\Services\Validator;
use finfo;
use Throwable;

final class DocumentController
{
    private const MAX_SHARES = 200;

    /** GET /api/documents?scope=accessible|mine|department|shared|public|manageable&q=&page=&per_page= */
    public function index(Request $request): void
    {
        $user = Auth::require();
        Session::release();

        $scope = $request->query('scope', 'accessible') ?? 'accessible';
        [$where, $params] = DocumentAccess::scopeSql($user, $scope);

        $q = trim((string) $request->query('q', ''));
        if ($q !== '') {
            $like = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%';
            $where .= ' AND (d.title LIKE :q1 OR d.original_name LIKE :q2 OR d.description LIKE :q3)';
            $params += ['q1' => $like, 'q2' => $like, 'q3' => $like];
        }

        $page = max(1, (int) $request->query('page', '1'));
        $perPage = min(100, max(5, (int) $request->query('per_page', '20')));
        $offset = ($page - 1) * $perPage;

        $total = (int) Database::value("SELECT COUNT(*) FROM documents d WHERE $where", $params);
        $rows = Database::fetchAll(
            'SELECT ' . DocumentAccess::SELECT_COLUMNS . ' FROM documents d ' . DocumentAccess::JOINS . "
              WHERE $where
              ORDER BY d.created_at DESC, d.id DESC
              LIMIT $perPage OFFSET $offset",
            $params
        );

        $shareMap = DocumentAccess::sharePermissionsFor($user, array_map(static fn ($r) => (int) $r['id'], $rows));
        $data = array_map(
            fn ($row) => self::present($row, DocumentAccess::evaluate($user, $row, $shareMap[(int) $row['id']] ?? [])),
            $rows
        );

        Response::json([
            'data' => $data,
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage],
        ]);
    }

    /** GET /api/documents/{id} */
    public function show(Request $request): void
    {
        $user = Auth::require();
        [$doc, $perm] = DocumentAccess::load($user, $request->param('id'));
        $data = self::present($doc, $perm);
        if ($perm['manage']) {
            $data['shares'] = $this->sharesOf((int) $doc['id']);
            $data['grants'] = $this->grantsOf((int) $doc['id']);
        } elseif (!$perm['download']) {
            $data['pending_access_request'] = Database::value(
                "SELECT id FROM document_requests WHERE requester_id = :me AND kind = 'access' AND document_id = :d AND status = 'open'",
                ['me' => $user['id'], 'd' => $doc['id']]
            ) !== null;
        }
        Response::json(['data' => $data]);
    }

    /** DELETE /api/documents/{id}/grants/{user} — cabut akses yang diberikan lewat permintaan */
    public function revokeGrant(Request $request): void
    {
        $user = Auth::require();
        [$doc, $perm] = DocumentAccess::load($user, $request->param('id'));
        if (!$perm['manage']) {
            throw HttpException::forbidden('Hanya pengelola dokumen yang bisa mencabut akses.');
        }
        $deleted = Database::execute(
            'DELETE FROM document_grants WHERE document_id = :d AND user_id = :u',
            ['d' => $doc['id'], 'u' => $request->param('user')]
        );
        if ($deleted === 0) {
            throw HttpException::notFound('Akses tidak ditemukan.');
        }
        Response::json(['data' => ['grants' => $this->grantsOf((int) $doc['id'])]]);
    }

    private function grantsOf(int $documentId): array
    {
        return array_map(static fn ($g) => [
            'user_id' => (int) $g['user_id'],
            'name' => $g['name'],
            'department' => $g['department'],
            'permission' => $g['permission'],
            'request_id' => $g['request_id'] === null ? null : (int) $g['request_id'],
            'granted_by' => $g['granted_by_name'],
            'created_at' => $g['created_at'],
        ], Database::fetchAll(
            'SELECT g.*, u.name, dp.name AS department, gb.name AS granted_by_name
               FROM document_grants g
               JOIN users u ON u.id = g.user_id
               JOIN departments dp ON dp.id = u.department_id
               LEFT JOIN users gb ON gb.id = g.granted_by
              WHERE g.document_id = :d ORDER BY g.created_at DESC',
            ['d' => $documentId]
        ));
    }

    /** POST /api/documents (multipart/form-data) */
    public function store(Request $request): void
    {
        $user = Auth::require();
        $rules = UploadRules::forUser($user);
        $file = $this->receiveUpload($rules);

        $originalName = $this->sanitizeFilename((string) $file['name']);
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if (!in_array($ext, $rules['allowed_extensions'], true)) {
            throw HttpException::validation([
                'file' => 'Tipe file .' . ($ext ?: '?') . ' tidak diizinkan. Tipe yang diizinkan: '
                    . implode(', ', $rules['allowed_extensions']) . '.',
            ]);
        }

        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!FileTypes::contentMatches($ext, $mime, $file['tmp_name'])) {
            throw HttpException::validation([
                'file' => "Isi file tidak sesuai dengan ekstensi .$ext (terdeteksi: $mime).",
            ]);
        }

        // Lokasi tujuan (department / Folder Saya + folder). Default: root department sendiri.
        $folderRaw = $request->input('folder_id');
        $deptRaw = $request->input('department_id');
        $target = Folders::resolveTarget(
            $user,
            $request->string('space', 'department') ?: 'department',
            ($deptRaw === null || $deptRaw === '') ? null : (int) $deptRaw,
            ($folderRaw === null || $folderRaw === '') ? null : (int) $folderRaw
        );

        $defaultTitle = pathinfo($originalName, PATHINFO_FILENAME);
        $meta = $this->validateMetadata($request, $defaultTitle, true);

        $sha256 = hash_file('sha256', $file['tmp_name']);
        $scan = $this->scanUpload($user, $file['tmp_name'], $originalName);
        $storedPath = FileStorage::store($file['tmp_name']);

        try {
            $id = Database::transaction(function () use ($user, $target, $meta, $originalName, $storedPath, $ext, $mime, $file, $sha256, $scan) {
                $id = Database::insert(
                    'INSERT INTO documents
                        (title, description, owner_id, department_id, space, folder_id, visibility, allow_download,
                         original_name, stored_path, extension, mime_type, size_bytes, sha256, scan_status, scanned_at)
                     VALUES
                        (:title, :description, :owner, :dept, :space, :folder, :visibility, :allow_download,
                         :original, :stored, :ext, :mime, :size, :sha, :scan, :scanned)',
                    [
                        'title' => $meta['title'],
                        'description' => $meta['description'],
                        'owner' => $user['id'],
                        'dept' => $target['space'] === 'department' ? $target['department_id'] : $user['department_id'],
                        'space' => $target['space'],
                        'folder' => $target['folder_id'],
                        'visibility' => $meta['visibility'],
                        'allow_download' => $meta['allow_download'] ? 1 : 0,
                        'original' => $originalName,
                        'stored' => $storedPath,
                        'ext' => $ext,
                        'mime' => $mime,
                        'size' => (int) $file['size'],
                        'sha' => $sha256,
                        'scan' => $scan,
                        'scanned' => $scan === 'clean' ? date('Y-m-d H:i:s') : null,
                    ]
                );
                $this->replaceShares($id, $meta['visibility'] === 'shared' ? $meta['shares'] : []);
                return $id;
            });
        } catch (Throwable $e) {
            FileStorage::delete($storedPath);
            throw $e;
        }

        if ($meta['visibility'] === 'shared') {
            Notifier::documentShared($user, ['id' => $id, 'title' => $meta['title']], $meta['shares'], $meta['note'], $meta['notify']);
        }

        [$doc, $perm] = DocumentAccess::load($user, $id);
        $data = self::present($doc, $perm);
        $data['shares'] = $this->sharesOf($id);
        Response::json(['data' => $data], 201);
    }

    /** PUT /api/documents/{id} — ubah judul, deskripsi, visibilitas, dan share */
    public function update(Request $request): void
    {
        $user = Auth::require();
        [$doc, $perm] = DocumentAccess::load($user, $request->param('id'));
        if (!$perm['manage']) {
            throw HttpException::forbidden('Hanya pemilik atau admin yang dapat mengubah dokumen ini.');
        }

        $meta = $this->validateMetadata($request, (string) $doc['title'], false);
        $id = (int) $doc['id'];

        // Target yang sudah menerima akses sebelumnya tidak diberi email lagi.
        $before = $doc['visibility'] === 'shared'
            ? array_map(static fn ($s) => $s['type'] . ':' . $s['id'], $this->sharesOf($id))
            : [];
        $added = array_values(array_filter(
            $meta['visibility'] === 'shared' ? $meta['shares'] : [],
            static fn ($s) => !in_array($s['type'] . ':' . $s['id'], $before, true)
        ));

        Database::transaction(function () use ($id, $meta) {
            Database::execute(
                'UPDATE documents
                    SET title = :title, description = :description,
                        visibility = :visibility, allow_download = :allow_download
                  WHERE id = :id',
                [
                    'title' => $meta['title'],
                    'description' => $meta['description'],
                    'visibility' => $meta['visibility'],
                    'allow_download' => $meta['allow_download'] ? 1 : 0,
                    'id' => $id,
                ]
            );
            $this->replaceShares($id, $meta['visibility'] === 'shared' ? $meta['shares'] : []);
        });

        Notifier::documentShared($user, ['id' => $id, 'title' => $meta['title']], $added, $meta['note'], $meta['notify']);

        [$doc, $perm] = DocumentAccess::load($user, $id);
        $data = self::present($doc, $perm);
        $data['shares'] = $this->sharesOf($id);
        Response::json(['data' => $data]);
    }

    /** DELETE /api/documents/{id} */
    public function destroy(Request $request): void
    {
        $user = Auth::require();
        [$doc, $perm] = DocumentAccess::load($user, $request->param('id'));
        if (!$perm['manage']) {
            throw HttpException::forbidden('Hanya pemilik atau admin yang dapat menghapus dokumen ini.');
        }

        // Dipindah ke Sampah; file baru dihapus saat dikosongkan / melewati masa simpan.
        Trash::trashDocument($user, (int) $doc['id']);
        Response::noContent();
    }

    /** GET /api/documents/{id}/download */
    public function download(Request $request): void
    {
        $user = Auth::require();
        Session::release();
        [$doc, $perm] = DocumentAccess::load($user, $request->param('id'));
        if (!$perm['download']) {
            throw HttpException::forbidden('Anda hanya memiliki izin melihat, tidak untuk mengunduh dokumen ini.');
        }
        self::assertNotQuarantined($doc);
        FileStorage::send((string) $doc['stored_path'], 'application/octet-stream', (string) $doc['original_name'], false);
    }

    /** GET /api/documents/{id}/preview — hanya PDF, gambar, dan teks */
    public function preview(Request $request): void
    {
        $user = Auth::require();
        Session::release();
        [$doc, ] = DocumentAccess::load($user, $request->param('id'));
        $type = FileTypes::previewType((string) $doc['extension']);
        if ($type === null) {
            throw new HttpException(415, 'Tipe file ini tidak bisa ditampilkan di browser.');
        }
        self::assertNotQuarantined($doc);
        FileStorage::send((string) $doc['stored_path'], $type, (string) $doc['original_name'], true);
    }

    /** PUT /api/documents/{id}/rename — ganti judul saja (dipakai explorer). */
    public function rename(Request $request): void
    {
        $user = Auth::require();
        [$doc, $perm] = DocumentAccess::load($user, $request->param('id'));
        if (!$perm['manage']) {
            throw HttpException::forbidden('Hanya pemilik atau admin yang dapat mengganti nama dokumen ini.');
        }
        $title = self::cleanTitle($request->string('title'));
        $v = new Validator();
        $v->required('title', $title, 'Judul');
        if ($title !== '') {
            $v->length('title', $title, 1, 200, 'Judul');
        }
        $v->assert();

        Database::execute('UPDATE documents SET title = :t WHERE id = :id', ['t' => $title, 'id' => $doc['id']]);
        [$doc, $perm] = DocumentAccess::load($user, (int) $doc['id']);
        Response::json(['data' => self::present($doc, $perm)]);
    }

    /** POST /api/documents/{id}/email {emails: [..], message} — kirim dokumen sebagai lampiran email */
    public function email(Request $request): void
    {
        $user = Auth::require();
        [$doc, $perm] = DocumentAccess::load($user, $request->param('id'));
        if (!$perm['download']) {
            throw HttpException::forbidden('Dokumen ini hanya boleh dilihat, tidak dapat dikirim lewat email.');
        }
        self::assertNotQuarantined($doc);
        if (!Mailer::enabled()) {
            throw new HttpException(503, 'Fitur email belum diaktifkan di server. Hubungi administrator.');
        }

        $emails = $request->input('emails', []);
        $message = mb_substr($request->string('message'), 0, 1000);
        if (!is_array($emails)) {
            $emails = [];
        }
        $emails = array_values(array_unique(array_filter(array_map(
            static fn ($e) => is_string($e) ? strtolower(trim($e)) : '',
            $emails
        ))));

        $v = new Validator();
        if ($emails === []) {
            $v->add('emails', 'Isi minimal satu alamat email penerima.');
        } elseif (count($emails) > 10) {
            $v->add('emails', 'Maksimal 10 penerima sekali kirim.');
        }
        foreach ($emails as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $v->add('emails', "Alamat email tidak valid: $email");
                break;
            }
            if (!Mailer::domainAllowed($email)) {
                $v->add('emails', "Pengiriman ke $email tidak diizinkan. Domain yang diizinkan: "
                    . implode(', ', Mailer::allowedDomains()) . '.');
                break;
            }
        }
        $v->assert();

        $maxMb = Mailer::maxAttachmentMb();
        if ((int) $doc['size_bytes'] > $maxMb * 1048576) {
            throw new HttpException(413, sprintf(
                'Ukuran dokumen %s MB melebihi batas lampiran email %d MB. Bagikan lewat aplikasi saja.',
                number_format((int) $doc['size_bytes'] / 1048576, 1, ',', '.'),
                $maxMb
            ));
        }

        Session::release();
        $title = (string) $doc['title'];
        $subject = $user['name'] . ' mengirim dokumen: ' . $title;
        $noteHtml = $message !== ''
            ? '<p style="background:#f3f5f8;border-left:3px solid #e2ae3a;padding:10px 14px;margin:16px 0">' . nl2br(htmlspecialchars($message)) . '</p>'
            : '';
        $html = Mailer::layout(
            'Anda menerima dokumen',
            '<p><strong>' . htmlspecialchars($user['name']) . '</strong> (' . htmlspecialchars($user['department_name'])
            . ') mengirim dokumen <strong>' . htmlspecialchars($title) . '</strong>. File terlampir pada email ini.</p>' . $noteHtml
        );
        $text = "{$user['name']} ({$user['department_name']}) mengirim dokumen \"$title\". File terlampir.\n\n"
            . ($message !== '' ? "Pesan: $message\n" : '');

        $ok = Mailer::sendLogged('send', $user['id'], (int) $doc['id'], $emails, $subject, $html, $text, [[
            'name' => (string) $doc['original_name'],
            'path' => FileStorage::absolute((string) $doc['stored_path']),
            'mime' => (string) $doc['mime_type'],
        ]]);

        if (!$ok) {
            throw new HttpException(502, 'Email gagal dikirim. Coba lagi atau hubungi administrator.');
        }

        // Penerima yang juga user aplikasi ikut mendapat notifikasi di Inbox.
        [$in, $params] = Database::inClause('e', $emails);
        $internal = array_column(Database::fetchAll(
            "SELECT id FROM users WHERE is_active = 1 AND LOWER(email) IN ($in)",
            $params
        ), 'id');
        Notifications::create(
            $internal,
            'email',
            $user['name'] . ' mengirim "' . $title . '" ke email Anda',
            $message !== '' ? "Pesan: $message" : 'Dokumen dikirim sebagai lampiran email.',
            null,
            (int) $doc['id'],
            $user['id']
        );
        Response::json(['message' => 'Dokumen dikirim ke ' . count($emails) . ' penerima.']);
    }

    /** GET /api/upload-rules — batas upload untuk user yang login */
    public function uploadRules(Request $request): void
    {
        $user = Auth::require();
        // antivirus: dipakai tampilan untuk menampilkan tahap "Memindai virus…" setelah file terkirim.
        Response::json(['data' => UploadRules::forUser($user) + ['antivirus' => Antivirus::active()]]);
    }

    // ------------------------------------------------------------------

    /** @return array{name: string, tmp_name: string, size: int} */
    private function receiveUpload(array $rules): array
    {
        $file = $_FILES['file'] ?? null;

        if ($file === null) {
            // Jika body melebihi post_max_size, PHP mengosongkan $_POST dan $_FILES.
            $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
            if ($length > 0 && empty($_POST)) {
                throw new HttpException(413, 'Ukuran file melebihi batas maksimum server.');
            }
            throw HttpException::validation(['file' => 'File wajib dipilih.']);
        }
        if (is_array($file['name'])) {
            throw HttpException::validation(['file' => 'Unggah satu file per dokumen.']);
        }

        switch ($file['error']) {
            case UPLOAD_ERR_OK:
                break;
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                throw new HttpException(413, "Ukuran file melebihi batas maksimum {$rules['max_mb']} MB.");
            case UPLOAD_ERR_NO_FILE:
                throw HttpException::validation(['file' => 'File wajib dipilih.']);
            case UPLOAD_ERR_PARTIAL:
                throw HttpException::validation(['file' => 'Upload terputus. Silakan coba lagi.']);
            default:
                throw new HttpException(500, 'Server gagal menerima file (kode ' . (int) $file['error'] . ').');
        }

        if (!is_uploaded_file($file['tmp_name'])) {
            throw HttpException::validation(['file' => 'File upload tidak valid.']);
        }

        $size = (int) $file['size'];
        if ($size <= 0) {
            throw HttpException::validation(['file' => 'File kosong tidak dapat diunggah.']);
        }
        if ($size > $rules['max_bytes']) {
            throw new HttpException(413, sprintf(
                'Ukuran file %s MB melebihi batas upload %d MB%s.',
                number_format($size / 1048576, 1, ',', '.'),
                $rules['max_mb'],
                $rules['source'] === 'department' ? ' untuk department Anda' : ''
            ));
        }

        return ['name' => (string) $file['name'], 'tmp_name' => (string) $file['tmp_name'], 'size' => $size];
    }

    private function sanitizeFilename(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F"<>|:*?]/u', '', $name) ?? '';
        $name = trim($name, " .\t");
        if ($name === '') {
            $name = 'dokumen';
        }
        return mb_substr($name, 0, 200);
    }

    /**
     * @return array{title: string, description: ?string, visibility: string, allow_download: bool, shares: list<array>}
     */
    private function validateMetadata(Request $request, string $defaultTitle, bool $isCreate): array
    {
        $title = self::cleanTitle($request->string('title'));
        if ($title === '' && $isCreate) {
            $title = mb_substr($defaultTitle, 0, 200);
        }
        $description = $request->string('description');
        $visibility = $request->string('visibility', 'private');

        $allowRaw = $request->input('allow_download', true);
        $allowDownload = filter_var($allowRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;

        $sharesRaw = $request->input('shares', []);
        if (is_string($sharesRaw)) {
            $sharesRaw = $sharesRaw === '' ? [] : json_decode($sharesRaw, true);
        }

        $v = new Validator();
        $v->required('title', $title, 'Judul');
        if ($title !== '') {
            $v->length('title', $title, 1, 200, 'Judul');
        }
        if (mb_strlen($description) > 2000) {
            $v->add('description', 'Deskripsi maksimal 2000 karakter.');
        }
        $v->in('visibility', $visibility, DocumentAccess::VISIBILITIES, 'Visibilitas');
        if (!is_array($sharesRaw)) {
            $v->add('shares', 'Format daftar berbagi tidak valid.');
            $sharesRaw = [];
        }

        $shares = $visibility === 'shared' ? $this->validateShares($sharesRaw, $v) : [];
        if ($visibility === 'shared' && $shares === [] && !$v->has('shares')) {
            $v->add('shares', 'Pilih minimal satu department atau user untuk berbagi.');
        }
        $v->assert();

        return [
            'title' => $title,
            'description' => $description === '' ? null : $description,
            'visibility' => $visibility,
            'allow_download' => $allowDownload,
            'shares' => $shares,
            'notify' => filter_var($request->input('notify', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true,
            'note' => mb_substr($request->string('note'), 0, 1000),
        ];
    }

    /** @return list<array{type: string, id: int, permission: string}> */
    private function validateShares(array $raw, Validator $v): array
    {
        if (count($raw) > self::MAX_SHARES) {
            $v->add('shares', 'Maksimal ' . self::MAX_SHARES . ' target berbagi.');
            return [];
        }

        $shares = [];
        foreach ($raw as $item) {
            $type = is_array($item) ? ($item['type'] ?? null) : null;
            $id = is_array($item) ? filter_var($item['id'] ?? null, FILTER_VALIDATE_INT) : false;
            $permission = is_array($item) ? ($item['permission'] ?? 'view') : null;

            if (!in_array($type, ['user', 'department'], true) || $id === false
                || !in_array($permission, ['view', 'download'], true)) {
                $v->add('shares', 'Data berbagi tidak valid.');
                return [];
            }
            $shares["$type:$id"] = ['type' => $type, 'id' => (int) $id, 'permission' => $permission];
        }

        // Pastikan semua target benar-benar ada.
        foreach (['user' => 'users', 'department' => 'departments'] as $type => $table) {
            $ids = array_values(array_unique(array_map(
                static fn ($s) => $s['id'],
                array_filter($shares, static fn ($s) => $s['type'] === $type)
            )));
            if ($ids === []) {
                continue;
            }
            [$in, $params] = Database::inClause('t', $ids);
            $extra = $type === 'user' ? ' AND is_active = 1' : '';
            $found = (int) Database::value("SELECT COUNT(*) FROM $table WHERE id IN ($in)$extra", $params);
            if ($found !== count($ids)) {
                $v->add('shares', 'Sebagian target berbagi tidak ditemukan atau sudah nonaktif.');
                return [];
            }
        }

        return array_values($shares);
    }

    private function replaceShares(int $documentId, array $shares): void
    {
        Database::execute('DELETE FROM document_shares WHERE document_id = :id', ['id' => $documentId]);
        foreach ($shares as $share) {
            Database::execute(
                'INSERT INTO document_shares (document_id, target_type, target_id, permission)
                 VALUES (:doc, :type, :target, :perm)',
                ['doc' => $documentId, 'type' => $share['type'], 'target' => $share['id'], 'perm' => $share['permission']]
            );
        }
    }

    private function sharesOf(int $documentId): array
    {
        $rows = Database::fetchAll(
            "SELECT s.target_type, s.target_id, s.permission,
                    CASE WHEN s.target_type = 'user' THEN u.name ELSE d.name END AS target_name
               FROM document_shares s
               LEFT JOIN users u ON s.target_type = 'user' AND u.id = s.target_id
               LEFT JOIN departments d ON s.target_type = 'department' AND d.id = s.target_id
              WHERE s.document_id = :id
              ORDER BY s.target_type, target_name",
            ['id' => $documentId]
        );
        return array_map(static fn ($r) => [
            'type' => $r['target_type'],
            'id' => (int) $r['target_id'],
            'name' => $r['target_name'],
            'permission' => $r['permission'],
        ], $rows);
    }

    /** Judul satu baris: karakter kontrol (Enter, Tab, dll.) diganti spasi. */
    private static function cleanTitle(string $title): string
    {
        return trim(preg_replace('/\s+/u', ' ', preg_replace('/[[:cntrl:]]/u', ' ', $title) ?? '') ?? '');
    }

    /** Dokumen yang terdeteksi virus tidak boleh keluar dari server dalam bentuk apa pun. */
    public static function assertNotQuarantined(array $doc): void
    {
        if (($doc['scan_status'] ?? '') === 'infected') {
            throw new HttpException(423, 'Dokumen ini dikarantina karena terdeteksi virus ('
                . ($doc['scan_signature'] ?: 'tidak diketahui') . '). Tidak bisa dibuka, diunduh, disalin, atau dikirim. Hubungi Super Admin.');
        }
    }

    /**
     * Scan file upload sebelum disimpan.
     * Return status scan untuk kolom documents.scan_status.
     */
    private function scanUpload(array $user, string $tmpPath, string $fileName): string
    {
        if (!Antivirus::active()) {
            return 'unscanned';
        }
        $scan = Antivirus::scanFile($tmpPath);
        if ($scan['result'] === Antivirus::INFECTED) {
            @unlink($tmpPath);
            Antivirus::log('upload_blocked', $user['id'], null, $fileName, $scan['signature']);
            Antivirus::alertAdmins(
                'Upload diblokir: virus terdeteksi di "' . mb_substr($fileName, 0, 120) . '"',
                "Pengunggah: {$user['name']} ({$user['department_name']})\nTerdeteksi: {$scan['signature']}\nFile sudah dibuang dan tidak tersimpan di server.",
                null,
                $user['id']
            );
            throw HttpException::validation([
                'file' => "File ditolak karena terdeteksi virus atau malware ({$scan['signature']}). File tidak disimpan. Hapus file ini dari komputer Anda dan hubungi tim IT.",
            ]);
        }
        if ($scan['result'] === Antivirus::ERROR) {
            error_log('[antivirus] ' . $scan['error']);
            if (Antivirus::rejectWhenDown()) {
                throw new HttpException(503, 'Pemindai antivirus sedang tidak tersedia, jadi upload ditunda demi keamanan. Coba lagi beberapa menit lagi.');
            }
            return 'pending';
        }
        return 'clean';
    }

    public static function present(array $doc, array $perm): array
    {
        return [
            'id' => (int) $doc['id'],
            'title' => $doc['title'],
            'description' => $doc['description'],
            'visibility' => $doc['visibility'],
            'allow_download' => (int) $doc['allow_download'] === 1,
            'original_name' => $doc['original_name'],
            'extension' => $doc['extension'],
            'size_bytes' => (int) $doc['size_bytes'],
            'sha256' => $doc['sha256'],
            'owner' => ['id' => (int) $doc['owner_id'], 'name' => $doc['owner_name']],
            'department' => ['id' => (int) $doc['department_id'], 'name' => $doc['department_name']],
            'space' => $doc['space'],
            'folder' => $doc['folder_id'] === null ? null : ['id' => (int) $doc['folder_id'], 'name' => $doc['folder_name']],
            'previewable' => FileTypes::previewType((string) $doc['extension']) !== null && ($doc['scan_status'] ?? '') !== 'infected',
            'scan' => [
                'status' => $doc['scan_status'] ?? 'unscanned',
                'signature' => ($doc['scan_status'] ?? '') === 'infected' ? $doc['scan_signature'] : null,
                'scanned_at' => $doc['scanned_at'] ?? null,
            ],
            'created_at' => $doc['created_at'],
            'updated_at' => $doc['updated_at'],
            // Dokumen karantina: tombol unduh, kirim email, dan salin ikut tersembunyi di semua tampilan.
            'permissions' => ($doc['scan_status'] ?? '') === 'infected' ? ['download' => false] + $perm : $perm,
        ];
    }
}
