-- Connector MVP bookkeeping tables (task #59, sub-task of the connector epic
-- #18, v4 §12): the outbound ledger, the inbound dedupe and the sender
-- mapping the pipelines (#24/#25), the follow-ups (#64) and the reply routing
-- build on. Dialect-neutral on purpose: this runs verbatim on MySQL/MariaDB
-- and on the SQLite test harness alike. Fresh installs get the same tables
-- from schema.sql; a pre-v4 board gains the columns this epic needs through
-- the tb_migrate_schema guarded column adds (plain SQL cannot guard an ALTER
-- on both dialects - the migrations/README rule), which run before this file
-- on every request. Rows follow the board's delete discipline: the account
-- cascade removes the bookkeeping when the account goes, the task cascade
-- removes it with the ticket, and the sender mapping keeps its user as
-- "Deleted user" (ON DELETE SET NULL).
CREATE TABLE IF NOT EXISTS messenger_outbound (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    external_id VARCHAR(255) NOT NULL,
    task_id INT UNSIGNED NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    CONSTRAINT fk_outbound_account FOREIGN KEY (account_id) REFERENCES messenger_accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_outbound_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS messenger_seen (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    external_id VARCHAR(255) NOT NULL,
    task_id INT UNSIGNED NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    CONSTRAINT uq_messenger_seen_account_external UNIQUE (account_id, external_id),
    CONSTRAINT fk_seen_account FOREIGN KEY (account_id) REFERENCES messenger_accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_seen_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS messenger_senders (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    address VARCHAR(255) NOT NULL,
    user_id INT UNSIGNED NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    CONSTRAINT uq_messenger_senders_account_address UNIQUE (account_id, address),
    CONSTRAINT fk_senders_account FOREIGN KEY (account_id) REFERENCES messenger_accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_senders_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);
