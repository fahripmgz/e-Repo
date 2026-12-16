-- Skema awal Repository Dokumen (MVP)

CREATE TABLE departments (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code           VARCHAR(20)  NOT NULL,
    name           VARCHAR(100) NOT NULL,
    max_upload_mb  INT UNSIGNED NULL COMMENT 'NULL = ikut batas global',
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_departments_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username       VARCHAR(50)  NOT NULL,
    name           VARCHAR(100) NOT NULL,
    email          VARCHAR(150) NULL,
    password_hash  VARCHAR(255) NOT NULL,
    role           ENUM('super_admin', 'dept_admin', 'user') NOT NULL DEFAULT 'user',
    department_id  INT UNSIGNED NOT NULL,
    is_active      TINYINT(1) NOT NULL DEFAULT 1,
    last_login_at  DATETIME NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_users_username (username),
    KEY idx_users_department (department_id),
    CONSTRAINT fk_users_department FOREIGN KEY (department_id) REFERENCES departments (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE documents (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title           VARCHAR(200) NOT NULL,
    description     TEXT NULL,
    owner_id        INT UNSIGNED NOT NULL,
    department_id   INT UNSIGNED NOT NULL,
    visibility      ENUM('private', 'department', 'shared', 'public') NOT NULL DEFAULT 'private',
    allow_download  TINYINT(1) NOT NULL DEFAULT 1,
    original_name   VARCHAR(255) NOT NULL,
    stored_path     VARCHAR(100) NOT NULL COMMENT 'YYYY/MM/uuid, relatif terhadap STORAGE_PATH',
    extension       VARCHAR(10)  NOT NULL,
    mime_type       VARCHAR(150) NOT NULL,
    size_bytes      BIGINT UNSIGNED NOT NULL,
    sha256          CHAR(64) NOT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_documents_stored_path (stored_path),
    KEY idx_documents_owner (owner_id),
    KEY idx_documents_dept_visibility (department_id, visibility),
    KEY idx_documents_visibility (visibility),
    KEY idx_documents_created (created_at),
    CONSTRAINT fk_documents_owner FOREIGN KEY (owner_id) REFERENCES users (id),
    CONSTRAINT fk_documents_department FOREIGN KEY (department_id) REFERENCES departments (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE document_shares (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    document_id  INT UNSIGNED NOT NULL,
    target_type  ENUM('user', 'department') NOT NULL,
    target_id    INT UNSIGNED NOT NULL,
    permission   ENUM('view', 'download') NOT NULL DEFAULT 'view',
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_share (document_id, target_type, target_id),
    KEY idx_share_target (target_type, target_id),
    CONSTRAINT fk_share_document FOREIGN KEY (document_id) REFERENCES documents (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE settings (
    setting_key    VARCHAR(50) PRIMARY KEY,
    setting_value  TEXT NOT NULL,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ip          VARCHAR(45) NOT NULL,
    username    VARCHAR(50) NOT NULL,
    success     TINYINT(1) NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_login_ip (ip, created_at),
    KEY idx_login_username (username, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (setting_key, setting_value) VALUES
    ('app_name', 'Repository Dokumen NYTGroup'),
    ('max_upload_mb', '20'),
    ('allowed_extensions', 'pdf,doc,docx,xls,xlsx,ppt,pptx,jpg,jpeg,png,txt,csv,zip');

INSERT INTO departments (code, name) VALUES ('IT', 'Information Technology');
