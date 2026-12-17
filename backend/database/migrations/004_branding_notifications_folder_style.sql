-- Tahap 2c: branding, notifikasi in-app, label & warna folder

ALTER TABLE folders
    ADD COLUMN color VARCHAR(20) NULL COMMENT 'kunci warna preset, NULL = bawaan',
    ADD COLUMN label VARCHAR(30) NULL;

CREATE TABLE notifications (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id      INT UNSIGNED NOT NULL,
    type         VARCHAR(30) NOT NULL,
    title        VARCHAR(255) NOT NULL,
    body         TEXT NULL,
    link         VARCHAR(255) NULL,
    document_id  INT UNSIGNED NULL,
    actor_id     INT UNSIGNED NULL,
    read_at      DATETIME NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_notifications_user (user_id, read_at, created_at),
    CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_notifications_actor FOREIGN KEY (actor_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (setting_key, setting_value) VALUES
    ('company_name', 'NYTGroup'),
    ('logo_file', ''),
    ('icon_file', ''),
    ('branding_version', '1');
