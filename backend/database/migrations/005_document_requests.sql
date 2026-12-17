-- Tahap 2d: permintaan dokumen antar user / department

CREATE TABLE document_requests (
    id                     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    kind                   ENUM('new', 'access') NOT NULL COMMENT 'new = minta dokumen baru, access = minta akses dokumen yang ada',
    requester_id           INT UNSIGNED NOT NULL,
    target_type            ENUM('user', 'department') NOT NULL,
    target_id              INT UNSIGNED NOT NULL,
    document_id            INT UNSIGNED NULL COMMENT 'untuk kind = access',
    title                  VARCHAR(200) NOT NULL,
    message                TEXT NULL,
    permission             ENUM('view', 'download') NOT NULL DEFAULT 'download',
    due_date               DATE NULL,
    status                 ENUM('open', 'fulfilled', 'rejected', 'cancelled') NOT NULL DEFAULT 'open',
    handled_by             INT UNSIGNED NULL,
    response_note          TEXT NULL,
    fulfilled_document_id  INT UNSIGNED NULL,
    created_at             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    handled_at             DATETIME NULL,
    KEY idx_requests_target (target_type, target_id, status),
    KEY idx_requests_requester (requester_id, status),
    KEY idx_requests_document (document_id),
    CONSTRAINT fk_requests_requester FOREIGN KEY (requester_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_requests_handler FOREIGN KEY (handled_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_requests_document FOREIGN KEY (document_id) REFERENCES documents (id) ON DELETE CASCADE,
    CONSTRAINT fk_requests_fulfilled FOREIGN KEY (fulfilled_document_id) REFERENCES documents (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Akses per user yang diberikan lewat permintaan (berlaku apa pun visibilitas dokumennya).
CREATE TABLE document_grants (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    document_id  INT UNSIGNED NOT NULL,
    user_id      INT UNSIGNED NOT NULL,
    permission   ENUM('view', 'download') NOT NULL,
    request_id   INT UNSIGNED NULL,
    granted_by   INT UNSIGNED NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_grant (document_id, user_id),
    KEY idx_grant_user (user_id),
    CONSTRAINT fk_grant_document FOREIGN KEY (document_id) REFERENCES documents (id) ON DELETE CASCADE,
    CONSTRAINT fk_grant_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_grant_request FOREIGN KEY (request_id) REFERENCES document_requests (id) ON DELETE SET NULL,
    CONSTRAINT fk_grant_by FOREIGN KEY (granted_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE email_logs MODIFY kind ENUM('share', 'send', 'test', 'request') NOT NULL;
