-- Tahap 2a: folder bertingkat (per department + folder pribadi)

CREATE TABLE folders (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    space          ENUM('department', 'personal') NOT NULL,
    department_id  INT UNSIGNED NULL COMMENT 'diisi untuk space department',
    owner_id       INT UNSIGNED NULL COMMENT 'diisi untuk space personal',
    parent_id      INT UNSIGNED NULL,
    name           VARCHAR(150) NOT NULL,
    created_by     INT UNSIGNED NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_folders_dept (space, department_id, parent_id),
    KEY idx_folders_owner (space, owner_id, parent_id),
    KEY idx_folders_parent (parent_id),
    CONSTRAINT fk_folders_parent FOREIGN KEY (parent_id) REFERENCES folders (id) ON DELETE CASCADE,
    CONSTRAINT fk_folders_department FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE CASCADE,
    CONSTRAINT fk_folders_owner FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_folders_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE documents
    ADD COLUMN space ENUM('department', 'personal') NOT NULL DEFAULT 'department' AFTER department_id,
    ADD COLUMN folder_id INT UNSIGNED NULL AFTER space,
    ADD KEY idx_documents_location (space, department_id, folder_id),
    ADD KEY idx_documents_personal (space, owner_id, folder_id),
    ADD CONSTRAINT fk_documents_folder FOREIGN KEY (folder_id) REFERENCES folders (id);
