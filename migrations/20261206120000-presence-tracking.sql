-- Online time tracking: per-minute presence samples plus the daily rollup the
-- cron call fills. Dialect-neutral on purpose (runs verbatim on MySQL/MariaDB
-- and on the SQLite test harness) and re-runnable: CREATE TABLE IF NOT EXISTS.
-- Fresh installs get the same tables from schema.sql.
CREATE TABLE IF NOT EXISTS presence_minutes (
    user_id INT UNSIGNED NOT NULL,
    minute_ts BIGINT NOT NULL,
    PRIMARY KEY (user_id, minute_ts),
    CONSTRAINT fk_presence_minute_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS presence_daily (
    user_id INT UNSIGNED NOT NULL,
    day VARCHAR(10) NOT NULL,
    active_seconds INT UNSIGNED NOT NULL DEFAULT 0,
    strict_seconds INT UNSIGNED NOT NULL DEFAULT 0,
    sessions INT UNSIGNED NOT NULL DEFAULT 0,
    strict_sessions INT UNSIGNED NOT NULL DEFAULT 0,
    first_ts BIGINT NOT NULL DEFAULT 0,
    last_ts BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id, day),
    CONSTRAINT fk_presence_daily_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
