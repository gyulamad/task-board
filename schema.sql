CREATE TABLE users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(80) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    display_name VARCHAR(120) NOT NULL,
    role ENUM('admin','user') NOT NULL DEFAULT 'user',
    theme VARCHAR(20) NOT NULL DEFAULT 'light',
    created_at BIGINT NOT NULL DEFAULT 0,
    last_seen_at BIGINT NULL DEFAULT NULL,
    -- Logged-out status (#106): 1 from the moment the user signs out through
    -- the board's own sign-out button until their next successful sign-in.
    -- The activity dot renders the configured logged-out indicator instead of
    -- the last-seen periods while this is set; sessions that die silently
    -- (cookie expiry, browser close) never set it, so only an explicit
    -- sign-out changes what the dot shows.
    logged_out TINYINT(1) NOT NULL DEFAULT 0,
    -- Blocked account (#15): 1 stops every sign-in attempt with a plain
    -- "Your account is blocked" answer and terminates the account's sessions
    -- on their next request. An administrator unblocks from the Users page.
    blocked TINYINT(1) NOT NULL DEFAULT 0,
    -- Session epoch (#15): bumped every time the account is blocked. Each
    -- session stores the epoch it was opened with; a session whose stored
    -- epoch differs from the row's is destroyed on its next request - the
    -- cheap "log out everywhere now" switch that needs no session-storage
    -- scanning and also retires remember-style cookies on their revalidate.
    sess_epoch INT NOT NULL DEFAULT 0,
    -- User hierarchy (#12): the optional ORG line - the account this user
    -- reports to. NULL stands for "no superior" (a root of the tree). The
    -- save handlers refuse self-parenting and every reporting loop, and the
    -- delete/block handlers clear their reports' pick explicitly, so a
    -- removed superior never leaves a dangling reference behind (the FK's
    -- ON DELETE SET NULL is the MySQL-side net under the explicit clear).
    superior_id INT UNSIGNED NULL DEFAULT NULL,
    -- Workflow automation MVP (#99, doc row T1): the per-user capacity
    -- cap the auto-assign engine reads - a worker holding this many open
    -- assignments is not offered new ones until one closes (T5). 1 is the
    -- doc default; the user edit form sets the value (T4). superior_id
    -- above is the doc's OTHER new column and already ships (#12).
    max_active_tasks INT UNSIGNED NOT NULL DEFAULT 1,
    CONSTRAINT fk_user_superior FOREIGN KEY (superior_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE statuses (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- #294: the name carries NO global UNIQUE any more - the duplicate rule is
    -- PER WORKFLOW (#269, as corrected on the task: two workflows may both
    -- hold "In Progress", one workflow may not). status_validation_error()
    -- enforces the scoped rule with the friendly message; the old global
    -- index refused a second workflow's name outright, exactly the reported
    -- bug. Existing boards drop the index through the self-heal.
    name VARCHAR(40) NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    is_done TINYINT(1) NOT NULL DEFAULT 0,
    -- Status colours (#42): an optional #RRGGBB value; NULL keeps the default
    -- badge look. Rendered on every status badge of the board.
    color VARCHAR(7) NULL DEFAULT NULL,
    -- Status instructions (#218): the how-to text the assignees of a task
    -- holding this status follow. NULL keeps the plain badge-only look.
    instructions TEXT NULL DEFAULT NULL,
    -- Start default (#309): exactly one status carries the flag and the task
    -- create form starts new work THERE - a stored, editable fact instead of
    -- an accident of sort order or naming (renaming the default status moves
    -- the name and never the default). 0 everywhere = no explicit default,
    -- the form falls back to its first option.
    is_default_start TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE projects (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(200) NOT NULL,
    description TEXT NULL,
    status_id INT UNSIGNED NOT NULL,
    -- Nullable since user management (task #17): deleting a user keeps their
    -- projects and clears the creator (rendered as "Deleted user").
    created_by INT UNSIGNED NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    updated_at BIGINT NOT NULL DEFAULT 0,
    CONSTRAINT fk_project_status FOREIGN KEY (status_id) REFERENCES statuses(id),
    CONSTRAINT fk_project_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE project_assignees (
    project_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (project_id, user_id),
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Departments (task #244): the categories workflows are filed under. A
-- department is a name + a description; the departments list page owns the
-- CRUD, the workflow form picks one department per workflow, and the
-- workflow list can be filtered down to one department. Nullable everywhere
-- a workflow is concerned: a workflow without a department is the normal
-- state, and deleting a department keeps its workflows and simply clears
-- the link (ON DELETE SET NULL, the same discipline as workflow deletion
-- un-scoping its tasks). The table is created before workflows so the
-- workflows.department_id foreign key below always finds its parent.
CREATE TABLE departments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL UNIQUE,
    description TEXT NULL,
    -- Nullable since user management (task #17): deleting a user keeps their
    -- departments and clears the creator (rendered as "Deleted user").
    created_by INT UNSIGNED NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    updated_at BIGINT NOT NULL DEFAULT 0,
    CONSTRAINT fk_department_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Workflows (task #187): a named kanban definition. A workflow carries its
-- own ordered subset of the board's statuses (workflow_statuses), so the
-- kanban page renders one workflow's board at a time and a task records
-- WHICH workflow's status it holds (tasks.workflow_id). Statuses stay the
-- global rows the statuses page owns; each status serves at most ONE
-- workflow (#268) - workflow2 wanting the same label creates its own status
-- row, and the task's workflow_id is what tells which board it belongs to.
CREATE TABLE workflows (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- The workflow name is unique PER DEPARTMENT (task #269): two departments
    -- may each run their own "Kanban" workflow, the same name may not repeat
    -- inside one department - and the department-less workflows form their
    -- own group, where a name stays unique exactly as it was before the
    -- departments existed. dept_scope carries COALESCE(department_id, 0) -
    -- save_workflow maintains it on every insert and update, and the
    -- composite UNIQUE constraint backs the friendly duplicate error the
    -- same way the old global name UNIQUE did.
    name VARCHAR(120) NOT NULL,
    dept_scope INT UNSIGNED NOT NULL DEFAULT 0,
    description TEXT NULL,
    -- Department membership (task #244): WHICH department the workflow is
    -- filed under. NULL is the normal state (no department); deleting the
    -- department keeps the workflows and clears the link.
    department_id INT UNSIGNED NULL,
    -- The workflow list's drag & drop display order (#220): the list page
    -- renders and re-numbers it exactly like the statuses page's sort_order
    -- (#156). Rows created before the column carry 0 and tie-break by id
    -- until the first drop renumbers the whole list 1..N.
    sort_order INT NOT NULL DEFAULT 0,
    -- Work in progress (#45): 1 = visible to the creator and administrators
    -- only, on every workflow surface. 0 (the default) = visible to everyone.
    wip TINYINT(1) NOT NULL DEFAULT 0,
    -- Nullable since user management (task #17): deleting a user keeps their
    -- workflows and clears the creator (rendered as "Deleted user").
    created_by INT UNSIGNED NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    updated_at BIGINT NOT NULL DEFAULT 0,
    CONSTRAINT tb_workflow_scope_name UNIQUE (dept_scope, name),
    CONSTRAINT fk_workflow_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_workflow_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE workflow_statuses (
    workflow_id INT UNSIGNED NOT NULL,
    status_id INT UNSIGNED NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    PRIMARY KEY (workflow_id, status_id),
    FOREIGN KEY (workflow_id) REFERENCES workflows(id) ON DELETE CASCADE,
    FOREIGN KEY (status_id) REFERENCES statuses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Department assignment (#52): WHICH departments a user is assigned to. The
-- task create/edit forms scope to it - an administrator sees every workflow
-- and department, a non-admin user sees only the ones assigned here (an
-- account with no assignment sees none). Administrators manage the
-- assignments on the user create/edit forms; deleting either side cleans up.
CREATE TABLE user_departments (
    user_id INT UNSIGNED NOT NULL,
    department_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, department_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Worker pool predefined (#147 WP-T1): the per-user OPT-IN scope rows the
-- auto worker pool resolves through. Rows are opt-in per scope type: NO rows
-- for a (user, scope_type) pair means "all" for that type - the semantics
-- hold without any seed data. The scope_id column would need four different
-- FK parents (department, project, workflow, status) and mixed-type foreign
-- keys in one table are not expressible, so the user FK is the only
-- database-level one; the helpers enforce the target tables on every write
-- (set_user_scopes refuses an unknown scope id) and the delete paths sweep
-- their scope rows out (tb_user_scope_cleanup), so a removed department,
-- project, workflow or status never leaves a dangling row behind.
CREATE TABLE user_scopes (
    user_id INT UNSIGNED NOT NULL,
    scope_type ENUM('department','project','workflow','status') NOT NULL,
    scope_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, scope_type, scope_id),
    CONSTRAINT fk_scope_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Workflow automation MVP (#99, doc row T1): the per-status finish
-- options and the worker pool behind them. status_outcomes is the pick
-- list the Finish form renders (label, the status the option moves the
-- task to, who gets assigned next, whether a comment is required, the
-- render order); status_workers is the pool of users a status may
-- auto-assign into, with the last-assigned stamp the round-robin read
-- uses. Deleting a status removes its options and its pool rows (ON
-- DELETE CASCADE, the same discipline as workflow_statuses); the
-- next_status FK stays RESTRICT on purpose - "a status used as a next
-- status cannot be deleted" is the doc rule, and T3's UI guard is the
-- friendly face of the same constraint the database enforces here.
CREATE TABLE status_outcomes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    status_id INT UNSIGNED NOT NULL,
    label VARCHAR(100) NOT NULL,
    next_status_id INT UNSIGNED NULL,
    assign_mode ENUM('keep','unassign','creator','superior') NOT NULL DEFAULT 'unassign',
    require_comment TINYINT(1) NOT NULL DEFAULT 0,
    sort_order INT NOT NULL DEFAULT 0,
    CONSTRAINT fk_outcome_status FOREIGN KEY (status_id) REFERENCES statuses(id) ON DELETE CASCADE,
    CONSTRAINT fk_outcome_next_status FOREIGN KEY (next_status_id) REFERENCES statuses(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE status_workers (
    status_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    last_assigned_at DATETIME NULL,
    PRIMARY KEY (status_id, user_id),
    CONSTRAINT fk_worker_status FOREIGN KEY (status_id) REFERENCES statuses(id) ON DELETE CASCADE,
    CONSTRAINT fk_worker_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- One workflow per status (#268): the UNIQUE index turns the membership
-- 1:N - the same global status row can stand in only ONE workflow's kanban
-- (each workflow can still be filed under only one department through its
-- single workflows.department_id). The named index ships here for fresh
-- installs; boards that predate #268 get it through the self-heal, which
-- dedupes the legacy N:M memberships before the index goes on.
CREATE UNIQUE INDEX uq_workflow_statuses_status ON workflow_statuses(status_id);

-- Ticket types (#304, department-scoped per #44): the managed catalog under
-- the departments 1:N relation - every ticket type belongs to exactly ONE
-- department (dept_scope carries COALESCE(department_id, 0), the #269
-- discipline; department 0 is the department-less group), and the task
-- create/edit form offers a department's own rows beside the two legacy
-- types (which stay: the amber #299 badge keeps keying on the legacy
-- 'release_patch' value, and a board with an empty catalog behaves exactly
-- as before). One catalog per department serves EVERY workflow of that
-- department - the deprecated Implementation board and the new pipelines
-- draw from the same rows, so a ticket re-scopes across workflows without
-- the type blocking or dropping (#44). tasks.ticket_type keeps its
-- VARCHAR(20) storage and stores a picked row as the stable 'tt<id>' token -
-- no task-column change, no backfill. The (dept_scope, name) UNIQUE backs
-- the friendly duplicate error the same way the workflow scope UNIQUE does
-- (#269). Older boards get the same table from tb_migrate_schema(), which
-- re-scopes the workflow-owned rows onto their workflow's department.
-- Deleting a department keeps its types (ON DELETE SET NULL, the workflows
-- rule): they fall into the department-less group and the tasks holding
-- their tokens stay valid.
CREATE TABLE ticket_types (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    department_id INT UNSIGNED NULL,
    dept_scope INT UNSIGNED NOT NULL DEFAULT 0,
    name VARCHAR(60) NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    created_at BIGINT NOT NULL DEFAULT 0,
    CONSTRAINT tb_ticket_type_scope_name UNIQUE (dept_scope, name),
    CONSTRAINT fk_ticket_type_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Messenger accounts (task #20, sub-task of the connector epic #18): the
-- accounts the messenger abstraction routes tickets through. One row is
-- one account of one adapter type (several accounts may share a type -
-- contact@example.com to Marketing, support@example.com to Operations);
-- adapter carries the registry key the config validates against (the
-- adapters themselves ship with #22 email and #23 telegram), credentials
-- holds the adapter's own settings as a JSON object checked field-by-field
-- against the registry specs. The routing is the per-account
-- department -> workflow -> start status chain the spec fixes: a connector
-- message lands as a ticket in that department's workflow at that start
-- status, and the outbound pipeline replies to the account's origin. The
-- chain keeps the board's delete discipline (ON DELETE SET NULL
-- everywhere): removing the department, workflow or status never deletes
-- the account - the row stays with the broken link flagged unroutable
-- until an administrator re-points it.
-- Connector MVP config columns (#59, v4 §12): accept_outsiders gates whether
-- a message from an unknown address may open a ticket through this account,
-- default_ticket_type_id is the type the routed ticket carries, and
-- notify_sender_id names the mapped sender row (messenger_senders) the
-- admin notification is sent to through that sender's account (the #66
-- reconcile, creator decision 2026-12-07). Plain nullable columns on
-- purpose: the ticket-type catalog re-scope (#44) owns the FK story for
-- the type id.
CREATE TABLE messenger_accounts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL UNIQUE,
    adapter VARCHAR(20) NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    credentials TEXT NULL,
    department_id INT UNSIGNED NULL,
    workflow_id INT UNSIGNED NULL,
    start_status_id INT UNSIGNED NULL,
    accept_outsiders TINYINT(1) NOT NULL DEFAULT 0,
    default_ticket_type_id INT UNSIGNED NULL DEFAULT NULL,
    notify_sender_id INT UNSIGNED NULL DEFAULT NULL,
    -- Connection status (#70, v4 §11/§16): the connection test writes the
    -- last connect pair, the poll controller (#69) stamps last_poll_at. All
    -- NULL until the first run; never carries a credential byte.
    last_connect_at BIGINT NULL DEFAULT NULL,
    last_connect_ok TINYINT(1) NULL DEFAULT NULL,
    last_poll_at BIGINT NULL DEFAULT NULL,
    created_by INT UNSIGNED NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    updated_at BIGINT NOT NULL DEFAULT 0,
    CONSTRAINT fk_messenger_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
    CONSTRAINT fk_messenger_workflow FOREIGN KEY (workflow_id) REFERENCES workflows(id) ON DELETE SET NULL,
    CONSTRAINT fk_messenger_status FOREIGN KEY (start_status_id) REFERENCES statuses(id) ON DELETE SET NULL,
    CONSTRAINT fk_messenger_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tasks (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(200) NOT NULL,
    description TEXT NULL,
    status_id INT UNSIGNED NOT NULL,
    -- Workflow membership (task #187): WHICH workflow's status this task
    -- holds. NULL keeps the classic board behaviour (every status, the
    -- pre-#187 board). A workflow-scoped task may only hold a status its
    -- workflow contains - the save, the quick change and the kanban drop all
    -- guard it. ON DELETE SET NULL: deleting a workflow un-scopes its tasks
    -- instead of deleting them.
    workflow_id INT UNSIGNED NULL,
    -- Complexity estimation (#44): how big a task is, default 1. Drives the
    -- block width of the dependency waterflow chart page.
    complexity INT UNSIGNED NOT NULL DEFAULT 1,
    -- Priority (#45): ordering weight of a task, default 1, whole numbers.
    priority INT UNSIGNED NOT NULL DEFAULT 1,
    -- Kanban manual order (#154): an explicit per-column position the drag &
    -- drop board writes on every drop (1..N inside the column). 0 means "no
    -- explicit position yet" - those cards keep the pre-#154 board order
    -- (updated_at DESC, id DESC) and sort after the manually placed ones.
    kanban_rank INT UNSIGNED NOT NULL DEFAULT 0,
    parent_id INT UNSIGNED NULL,
    schedule_period VARCHAR(20) NULL DEFAULT NULL,
    -- Scheduler targets (#31): the status and assignee list the cron job sets
    -- when the schedule fires. NULL keeps the #18 defaults (TODO, unassigned).
    schedule_status_id INT UNSIGNED NULL DEFAULT NULL,
    schedule_assignees TEXT NULL DEFAULT NULL,
    -- Deadline (#281): an optional calendar date (YYYY-MM-DD) the task
    -- should be done by. Overdue tasks - deadline before today while the
    -- status is not done - are flagged with the red alarm badge on every
    -- surface a task renders on (task list row, kanban card, waterflow
    -- block, task page). The date compares chronologically as a string on
    -- both dialects
    deadline DATE NULL DEFAULT NULL,
    -- Ticket type (#299): 'development' or 'release_patch', picked on the
    -- create/edit form and rendered as the amber "Release patch" badge on
    -- the task list row, the kanban card and the task page - the standing
    -- instruction (development tickets only, NO release patch tickets)
    -- becomes checkable at a glance. NULL marks a legacy row created before
    -- the field existed: the badge falls back to the 'Release patch - '
    -- title prefix at render time, so no data migration is needed.
    ticket_type VARCHAR(20) NULL DEFAULT NULL,
    -- Connector origin (#59, v4 §12): the messenger account the inbound
    -- message arrived through, the sender address / chat id the ticket came
    -- from (the follow-up matcher of #64 compares a reply's sender against
    -- it) and the external display name of the requester - the "via" line a
    -- connector ticket renders. All nullable: a manually created task
    -- carries none, and the FK keeps the board's delete discipline
    -- (deleting the account neutralizes the link instead of deleting the
    -- ticket).
    origin_account_id INT UNSIGNED NULL DEFAULT NULL,
    origin_recipient VARCHAR(255) NULL DEFAULT NULL,
    origin_name VARCHAR(255) NULL DEFAULT NULL,
    project_id INT UNSIGNED NULL,
    -- Nullable since user management (task #17): deleting a user keeps their
    -- tasks and clears the creator (rendered as "Deleted user").
    created_by INT UNSIGNED NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    updated_at BIGINT NOT NULL DEFAULT 0,
    archived_at BIGINT NULL DEFAULT NULL,
    CONSTRAINT fk_task_status FOREIGN KEY (status_id) REFERENCES statuses(id),
    CONSTRAINT fk_task_workflow FOREIGN KEY (workflow_id) REFERENCES workflows(id) ON DELETE SET NULL,
    CONSTRAINT fk_task_parent FOREIGN KEY (parent_id) REFERENCES tasks(id) ON DELETE SET NULL,
    CONSTRAINT fk_task_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL,
    CONSTRAINT fk_task_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_task_origin_account FOREIGN KEY (origin_account_id) REFERENCES messenger_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Connector MVP bookkeeping tables (#59, v4 §12). messenger_outbound records
-- every external message the outbound pipeline sent for a ticket (the dedupe
-- and the reply-matching input of #25); messenger_seen records the external
-- message ids the inbound pipeline already consumed, so a re-poll never
-- double-imports the same mail (the UNIQUE pair is the dedupe);
-- messenger_senders maps an external address to the board account the
-- follow-ups of #64 reply as, per account. The board's delete discipline
-- holds: deleting the task or the account removes/neutralizes the bookkeeping
-- rows instead of orphaning them.
-- The block sits behind the tasks CREATE: InnoDB resolves FK targets at
-- CREATE time, so every CREATE naming tasks must come after it (the #98
-- import-order discipline; SQLite defers the check, MySQL does not).
CREATE TABLE messenger_outbound (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    external_id VARCHAR(255) NOT NULL,
    task_id INT UNSIGNED NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    CONSTRAINT fk_outbound_account FOREIGN KEY (account_id) REFERENCES messenger_accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_outbound_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE messenger_seen (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    external_id VARCHAR(255) NOT NULL,
    task_id INT UNSIGNED NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    CONSTRAINT uq_messenger_seen_account_external UNIQUE (account_id, external_id),
    CONSTRAINT fk_seen_account FOREIGN KEY (account_id) REFERENCES messenger_accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_seen_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE messenger_senders (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    address VARCHAR(255) NOT NULL,
    user_id INT UNSIGNED NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    CONSTRAINT uq_messenger_senders_account_address UNIQUE (account_id, address),
    CONSTRAINT fk_senders_account FOREIGN KEY (account_id) REFERENCES messenger_accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_senders_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- Assign queue (#99, doc row T1): tasks a worker pool could not take
-- immediately. process_queue (T5) walks it oldest first, re-checks the
-- skip rules and removes each row it served; deleting the task cleans
-- its row (ON DELETE CASCADE, the bookkeeping discipline the messenger
-- tables above follow).queued_at keeps the doc's TIMESTAMP DEFAULT -
-- "oldest first" reads it directly on both dialects.
CREATE TABLE assign_queue (
    task_id INT UNSIGNED NOT NULL PRIMARY KEY,
    queued_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_queue_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE task_assignees (
    task_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (task_id, user_id),
    FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Connector requester flags (#59, v4 §12): send_to_requester marks a comment
-- (or attachment) the reply pipeline (#25) sends back to the requester,
-- from_requester marks the content an inbound follow-up (#64) imported from
-- the requester's message. Both default 0 - plain board content.
-- sent_to_requester_at (#25, v4 §8): when the outbound pipeline's flush
-- actually carried the row out - NULL = still pending. The marker (not prose
-- or ledger parsing) decides what a later flush repeats; a toggle-off
-- between mark and flush withdraws the content via the live flag re-check.
CREATE TABLE comments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    task_id INT UNSIGNED NOT NULL,
    -- Nullable since user management (task #17): deleting a user keeps their
    -- comments and clears the author (rendered as "Deleted user").
    user_id INT UNSIGNED NULL,
    body TEXT NOT NULL,
    send_to_requester TINYINT(1) NOT NULL DEFAULT 0,
    from_requester TINYINT(1) NOT NULL DEFAULT 0,
    sent_to_requester_at BIGINT NULL DEFAULT NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE attachments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    task_id INT UNSIGNED NOT NULL,
    -- Nullable since user management (task #17): deleting a user keeps their
    -- attachments and clears the uploader (rendered as "Deleted user").
    user_id INT UNSIGNED NULL,
    stored_name VARCHAR(255) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    file_size INT UNSIGNED NOT NULL,
    -- Connector requester flag (#59, v4 §12): an attachment the reply
    -- pipeline (#25) sends back to the requester. Default 0.
    send_to_requester TINYINT(1) NOT NULL DEFAULT 0,
    -- #25, v4 §8: when the outbound flush carried the file out (NULL =
    -- pending) - the same pending marker discipline the comments carry.
    sent_to_requester_at BIGINT NULL DEFAULT NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE task_history (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    task_id INT UNSIGNED NOT NULL,
    -- Nullable since user management (task #17): deleting a user keeps their
    -- history entries and clears the actor (rendered as "Deleted user").
    user_id INT UNSIGNED NULL,
    event VARCHAR(80) NOT NULL,
    details TEXT NULL,
    -- Full audit (#54): when the entry records a field change, the field
    -- name and its from/to values live here (human-readable: the status
    -- and project names, task titles, assignee display names). NULL for
    -- the event-level entries (created, comment added, archived, ...).
    field VARCHAR(40) NULL DEFAULT NULL,
    old_value TEXT NULL DEFAULT NULL,
    new_value TEXT NULL DEFAULT NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE task_links (
    task_id INT UNSIGNED NOT NULL,
    related_task_id INT UNSIGNED NOT NULL,
    link_type ENUM('blocks','depends_on','relates_to') NOT NULL,
    PRIMARY KEY (task_id, related_task_id, link_type),
    FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE,
    FOREIGN KEY (related_task_id) REFERENCES tasks(id) ON DELETE CASCADE,
    CHECK (task_id <> related_task_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE templates (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    type ENUM('task','project') NOT NULL DEFAULT 'task',
    name VARCHAR(120) NOT NULL,
    description TEXT NULL,
    created_by INT UNSIGNED NOT NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    updated_at BIGINT NOT NULL DEFAULT 0,
    CONSTRAINT fk_template_creator FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE saved_searches (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- Saved searches (#29): the list filters travel in the URL only, so a
    -- saved search stores the filter part of the list URL under a name. They
    -- are personal: each user saves and sees their own, and deleting a user
    -- removes their searches with the account.
    user_id INT UNSIGNED NOT NULL,
    name VARCHAR(200) NOT NULL,
    -- The whitelisted filter/sort part of the list URL, rebuilt with
    -- http_build_query() at save time (no page number: a saved search opens
    -- on page 1).
    query TEXT NOT NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    updated_at BIGINT NOT NULL DEFAULT 0,
    CONSTRAINT fk_saved_search_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE app_settings (
    -- App-wide key/value settings (#34): the activity status periods page
    -- stores its configured period list under the name 'activity_levels' as
    -- JSON. An absent row means the built-in periods are in effect.
    name VARCHAR(80) PRIMARY KEY,
    value TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Know-hows (#53): the knowledge base. Documents hold the standard
-- processes, rule books and any other know-how; comments and attachments
-- mirror the task page's shapes, in their own tables so the task tables'
-- task_id foreign keys stay untouched.
CREATE TABLE documents (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(200) NOT NULL,
    content TEXT NULL,
    -- Nullable since user management (task #17): deleting a user keeps their
    -- documents and clears the creator (rendered as "Deleted user").
    created_by INT UNSIGNED NULL,
    -- Know-how → project link (#184): a document may belong to one project or
    -- to none, the assignment is optional. Deleting the project clears the
    -- link and the know-how survives - the same ON DELETE SET NULL contract
    -- the task → project link follows.
    project_id INT UNSIGNED NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    updated_at BIGINT NOT NULL DEFAULT 0,
    CONSTRAINT fk_document_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_document_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE document_comments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    document_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    body TEXT NOT NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE document_attachments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    document_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    stored_name VARCHAR(255) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    file_size INT UNSIGNED NOT NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Project attachments (#36): the project page (?page=project&id=N) rides the
-- same attachment contract the task surface carries (#31 replace, #38 delete,
-- #34 feedback). The row mirrors the task/document attachment convention:
-- random stored_name inside uploads/, the real name and detected MIME kept
-- for the download. The row cascades away with its project (the delete
-- discipline hard-deletes the stored files first), and survives a user
-- deletion through the SET NULL uploader (rendered as "Deleted user").
CREATE TABLE project_attachments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    project_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    stored_name VARCHAR(255) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    file_size INT UNSIGNED NOT NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Activity log (#185): one row per authenticated request - who did it, which
-- method and URL, and the POST payload with the secret fields (passwords,
-- CSRF tokens, ...) stripped before anything is stored. Newest first on the
-- activity page; the retention setting and the cron purge decide how long a
-- row survives. The user side is nullable with ON DELETE SET NULL so deleting
-- a user keeps their log rows (rendered as "Deleted user").
CREATE TABLE activities (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NULL,
    method VARCHAR(10) NOT NULL,
    url VARCHAR(500) NOT NULL,
    posted TEXT NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    CONSTRAINT fk_activity_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Message board (#56): a user leaves a message to another user. Both ends are
-- nullable with ON DELETE SET NULL so deleting a user keeps the conversation
-- (rendered as "Deleted user", the #17 convention); is_read drives the red
-- "new messages" notification on the message board and in the navbar.
CREATE TABLE messages (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sender_id INT UNSIGNED NULL,
    recipient_id INT UNSIGNED NULL,
    body TEXT NOT NULL,
    is_read TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at BIGINT NOT NULL DEFAULT 0,
    FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (recipient_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Message attachments (#94): every chat message can carry one file. The row
-- mirrors the task/document attachment convention (random stored_name inside
-- uploads/, real name and MIME kept for the download); it cascades away with
-- its message and survives a user deletion through the SET NULL uploader.
CREATE TABLE message_attachments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    stored_name VARCHAR(255) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    file_size INT UNSIGNED NOT NULL,
    created_at BIGINT NOT NULL DEFAULT 0,
    FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Version-marked SQL migrations (#59/#68): every migrations/<version>-<slug>.sql
-- file that has not run yet is applied automatically on the first request that
-- sees it (and by the Software updates page after an install), oldest version
-- first. This table records what already ran so each migration runs exactly
-- once; see migrations/README.md for the naming convention.
CREATE TABLE migrations (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    version VARCHAR(64) NOT NULL UNIQUE,
    applied_at BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Notifications (#58): the board drops one row per task-history event into
-- every assignee's stream (minus the actor), so each user sees at the top of
-- the board and on the Notifications page which of their tasks moved. Both
-- ends cascade: without the task (or the recipient) a notification has no
-- meaning, unlike a conversation. is_seen drives the red navbar badge.
CREATE TABLE notifications (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    task_id INT UNSIGNED NOT NULL,
    history_id INT UNSIGNED NULL,
    event VARCHAR(100) NOT NULL,
    is_seen TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at BIGINT NOT NULL DEFAULT 0,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE,
    FOREIGN KEY (history_id) REFERENCES task_history(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- User preferences (#66): per-user key/value storage for board UI state.
-- First consumer: the kanban board column open/close toggle - the collapsed
-- status ids of a user live in the 'kanban_collapsed_statuses' key. Rows
-- cascade away with their user.
CREATE TABLE user_preferences (
    user_id INT UNSIGNED NOT NULL,
    pref_key VARCHAR(100) NOT NULL,
    pref_value VARCHAR(255) NOT NULL DEFAULT '',
    PRIMARY KEY (user_id, pref_key),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Online time (presence) tracking: one row per user per minute with a real
-- input (minute_ts = intdiv(epoch, 60)); the cron call folds closed days into
-- presence_daily (both counting modes) and purges raw minutes past retention.
-- Rows go with the account (ON DELETE CASCADE): they are statistics about it.
CREATE TABLE presence_minutes (
    user_id INT UNSIGNED NOT NULL,
    minute_ts BIGINT NOT NULL,
    PRIMARY KEY (user_id, minute_ts),
    CONSTRAINT fk_presence_minute_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE presence_daily (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- User list views (#120): the persistent home of the #113 stored list view
-- selections - the advanced filter setups and the picked saved search of
-- every list page survive logout/login, per user and per page. The session
-- stays the working copy; rows cascade away with their user. TEXT keeps a
-- rich multi-select filter from ever being truncated.
CREATE TABLE user_list_views (
    user_id INT UNSIGNED NOT NULL,
    page VARCHAR(40) NOT NULL,
    view_query TEXT NOT NULL,
    PRIMARY KEY (user_id, page),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The classic unscoped TODO/IN PROGRESS/DONE seed is retired (#52): a task
-- always has a workflow (and a workflow a department), so a fresh install
-- bootstraps one usable set instead - one department, its workflow, the
-- workflow's own statuses, and one project (the task form requires one).
-- The rows are portable subselects (the test harness imports this file into
-- SQLite too). The backfill migration for existing boards lives in
-- migrations/20261206000000-user-departments.sql.
INSERT INTO departments (name, description) VALUES
('Software Development', 'Bootstrap department created by the installer (#52).');
INSERT INTO workflows (name, dept_scope, description, department_id, sort_order) VALUES
('Delivery',
 (SELECT id FROM departments WHERE name = 'Software Development'),
 'Bootstrap workflow created by the installer (#52).',
 (SELECT id FROM departments WHERE name = 'Software Development'),
 1);
INSERT INTO statuses (name, sort_order, is_done, is_default_start) VALUES
('TODO', 1, 0, 1), ('IN PROGRESS', 2, 0, 0), ('DONE', 3, 1, 0);
INSERT INTO workflow_statuses (workflow_id, status_id, sort_order)
SELECT (SELECT id FROM workflows WHERE name = 'Delivery'), id, sort_order FROM statuses;
INSERT INTO projects (name, description, status_id) VALUES
('General', 'Bootstrap project created by the installer (#52).', (SELECT id FROM statuses WHERE name = 'TODO' AND is_default_start = 1));
