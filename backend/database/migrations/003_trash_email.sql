-- Tahap 2b: menu Sampah (soft delete) dan log email

ALTER TABLE documents
    ADD COLUMN deleted_at DATETIME NULL,
    ADD COLUMN deleted_by INT UNSIGNED NULL,
    ADD COLUMN trash_id CHAR(36) NULL COMMENT 'sama untuk semua item yang terhapus dalam satu aksi',
    ADD COLUMN trash_root TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = item yang dipilih user saat menghapus',
    ADD KEY idx_documents_deleted (deleted_at),
    ADD KEY idx_documents_trash (trash_id),
    ADD CONSTRAINT fk_documents_deleted_by FOREIGN KEY (deleted_by) REFERENCES users (id) ON DELETE SET NULL;

ALTER TABLE folders
    ADD COLUMN deleted_at DATETIME NULL,
    ADD COLUMN deleted_by INT UNSIGNED NULL,
    ADD COLUMN trash_id CHAR(36) NULL,
    ADD COLUMN trash_root TINYINT(1) NOT NULL DEFAULT 0,
    ADD KEY idx_folders_deleted (deleted_at),
    ADD KEY idx_folders_trash (trash_id),
    ADD CONSTRAINT fk_folders_deleted_by FOREIGN KEY (deleted_by) REFERENCES users (id) ON DELETE SET NULL;

CREATE TABLE email_logs (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id      INT UNSIGNED NULL,
    document_id  INT UNSIGNED NULL,
    kind         ENUM('share', 'send', 'test') NOT NULL,
    recipients   TEXT NOT NULL,
    subject      VARCHAR(255) NOT NULL,
    status       ENUM('sent', 'failed') NOT NULL,
    error        TEXT NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_email_logs_document (document_id),
    KEY idx_email_logs_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (setting_key, setting_value) VALUES ('trash_retention_days', '30');
