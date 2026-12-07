-- #52: department assignment backs the task form visibility (administrators
-- see every workflow and department; a non-admin user sees only the ones
-- assigned here). Existing boards showed everything to everyone, so the
-- backfill grants every existing account every existing department - the
-- pre-#52 behaviour is preserved until an administrator tunes the picks on
-- the user forms. Re-runnable: the guarded INSERT converges on retry.
CREATE TABLE IF NOT EXISTS user_departments (
    user_id INT UNSIGNED NOT NULL,
    department_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, department_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE
);

INSERT INTO user_departments (user_id, department_id)
SELECT u.id, d.id
FROM users u
CROSS JOIN departments d
WHERE NOT EXISTS (
    SELECT 1 FROM user_departments ud
    WHERE ud.user_id = u.id AND ud.department_id = d.id
);
