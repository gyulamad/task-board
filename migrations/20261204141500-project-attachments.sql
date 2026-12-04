-- Project attachments (task #36): the project page (?page=project&id=N) gains
-- an attachments section that rides the same shared code path the task
-- attachments use - one upload handler shape, one replace (#31) / delete
-- (#38) rule, the same #34 feedback flashes - so the two surfaces cannot
-- drift. Dialect-neutral on purpose: this runs verbatim on MySQL/MariaDB and
-- on the SQLite test harness alike. Fresh installs get the same table from
-- schema.sql. Rows cascade away with their project; the uploader side is
-- nullable with ON DELETE SET NULL so deleting a user keeps the attachment
-- rows (rendered as "Deleted user", the #17 convention).
CREATE TABLE IF NOT EXISTS project_attachments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    project_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    stored_name VARCHAR(255) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    file_size INT UNSIGNED NOT NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    CONSTRAINT fk_project_attachment_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    CONSTRAINT fk_project_attachment_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);
