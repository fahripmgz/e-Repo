-- Antivirus (ClamAV): status scan per dokumen + riwayat kejadian.
--   unscanned : belum pernah discan (dokumen lama / antivirus belum aktif saat upload)
--   pending   : menunggu scan ulang
--   clean     : bersih pada scan terakhir
--   infected  : terdeteksi virus, dikarantina (tidak bisa diunduh, dipreview, disalin, atau dikirim)
ALTER TABLE documents
    ADD COLUMN scan_status ENUM('unscanned', 'pending', 'clean', 'infected') NOT NULL DEFAULT 'unscanned',
    ADD COLUMN scan_signature VARCHAR(200) NULL,
    ADD COLUMN scanned_at DATETIME NULL,
    ADD INDEX idx_documents_scan (scan_status, scanned_at);

CREATE TABLE av_events (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    kind ENUM('upload_blocked', 'quarantined', 'released') NOT NULL,
    user_id INT UNSIGNED NULL,
    document_id INT UNSIGNED NULL,
    file_name VARCHAR(255) NOT NULL,
    signature VARCHAR(200) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_av_events_created (created_at),
    CONSTRAINT fk_av_events_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_av_events_doc FOREIGN KEY (document_id) REFERENCES documents (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE email_logs MODIFY kind ENUM('share', 'send', 'test', 'request', 'virus') NOT NULL;
