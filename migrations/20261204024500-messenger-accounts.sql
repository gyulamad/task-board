-- Messenger accounts (task #20, sub-task of the connector epic #18): the
-- accounts the messenger abstraction routes tickets through - adapter type,
-- credentials (JSON, validated against the registry in src/messenger.php)
-- and the per-account department -> workflow -> start status routing chain.
-- Dialect-neutral on purpose: this runs verbatim on MySQL and on the SQLite
-- test harness alike. Fresh installs get the same table from schema.sql.
-- Rows survive the deletion of their routing targets (ON DELETE SET NULL,
-- the board's delete discipline): the account stays, flagged unroutable
-- until an administrator re-points it.
CREATE TABLE IF NOT EXISTS messenger_accounts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL UNIQUE,
    adapter VARCHAR(20) NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    credentials TEXT NULL,
    department_id INT UNSIGNED NULL,
    workflow_id INT UNSIGNED NULL,
    start_status_id INT UNSIGNED NULL,
    created_by INT UNSIGNED NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    updated_at BIGINT NOT NULL DEFAULT 0,
    CONSTRAINT fk_messenger_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
    CONSTRAINT fk_messenger_workflow FOREIGN KEY (workflow_id) REFERENCES workflows(id) ON DELETE SET NULL,
    CONSTRAINT fk_messenger_status FOREIGN KEY (start_status_id) REFERENCES statuses(id) ON DELETE SET NULL,
    CONSTRAINT fk_messenger_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
);
