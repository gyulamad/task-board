# PHP Task Board

A lightweight multi-user task and message board for PHP 8.2+ and MySQL/MariaDB shared hosting.

[![CI](https://github.com/gyulamad/task-board/actions/workflows/ci.yml/badge.svg)](https://github.com/gyulamad/task-board/actions/workflows/ci.yml)

## Included
- Session login; password hashes using PHP `password_hash()`
- Admin and regular user roles; admin can create, edit (username, display name, role, password reset) and delete users
- Task CRUD, multi-assignee selection, status and parent task
- Project CRUD with the same building blocks as tasks: name, description, status, multi-assignee selection, sortable and paginated list with bulk delete
- Each task can belong to a project (Project dropdown on the task form); the task detail page links back to it
- Creating a task with no Project selected pops a confirmation box first: OK stores the project-less task, Cancel keeps you on the form to pick one; editing keeps saving without the dialog (#47)
- Projects menu; per-project [Tasks…] button and a Project filter on the task list that shows which project is listed
- Task and project templates (Templates CRUD); on the task create page a template selector prefills the description with the template text
- Filter by assignee/status/parent task/project and search by title/description; the project filter also offers a "No project" option for the tasks that belong to no project (#28)
- Advanced filter toggle (#48): the task list, kanban and waterflow filter cards show only the free text search bar by default; an Advanced filter button reveals the four dropdowns, the Filter button and the saved searches, and the area starts expanded whenever the view is already filtered by one of the advanced keys
- Paginated task list with a sortable Project column (which project each task belongs to) and per-task Edit/Delete shortcuts and multi-select bulk actions (archive, and move the selected tasks into a project)
- Task archive: Delete/Archive actions soft-delete a task (hidden from lists, restorable); permanent deletion happens only from the Archive page, by an administrator or the creator
- Sortable task list: clicking a column name (Task, Status, Assignees, Parent, Updated) orders the list; shared helpers make it easy to reuse on other CRUD lists
- Saved searches on the task list: a Save search button stores the current list filters under a name and the Saved searches dropdown re-opens them; the searches are per user and travel as plain URLs
- Full change audit (#54): every task save writes one history row per changed field with the from/to values recorded human-readable (status and project names, task titles, assignee names), and every history row on the task page links to a change details page showing exactly who changed what from what, when
- Kanban board page (#43): one column per task status with every non-archived task in its status column; the task list's filter card and saved searches sit on top, shared as one implementation (DRY) so filters and searches behave the same on both views
- Clone tasks (#46): a Clone button on the task edit page opens the create page prefilled from the source task (title, description, status, complexity, parent, project, schedule targets and assignees); modifying and saving creates a brand-new task, cancelling leaves the original untouched
- Change-explanation comments (#259): the task edit form carries an optional Comment box - the text saves together with the task and lands on the task page as a regular comment (with its own history row), so the reason of a change is written in the same save that makes the change; an empty box saves no comment and the edit behaves exactly as before
- Complexity estimation and dependency waterflow chart (#44): every task carries a complexity (default 1, edited on the task form); the Waterflow page arranges all non-archived tasks into dependency levels from their "Depends on" links and sizes each task's block width by its complexity relative to the widest task in view, with the shared filter card and saved searches on top
- Settings page (#55): a personal Settings page in the navbar, currently showing an under-development notice — it is the base the future preference screens will build on
- Task priority (#45): every task carries a priority number (default 1, edited on the task form, shown on the task page) and the task list gained a sortable Priority column so the biggest numbers sort to the top
- Ticket type (#299, reshaped by #304): the task form's Ticket type select is managed by the ticket type catalog (the CRUD under the workflows - a workflow's rows render in their workflow's group), and "No ticket type" is a valid pick - a task may carry no type at all. The two legacy words (Development, Release patch) appear only on tickets that already carry them and save back unchanged; release patch tickets (and tickets created before the field existed, still typed by their "Release patch - " title prefix on display) carry the amber "Release patch" badge on the task list row, the kanban card, the task page and the archive list - the standing instruction "development tickets only, NO release patch tickets" is checkable at a glance. The field never changes on a save that does not carry it.
- Comments, attachments, history and task relationships
- Project attachments (#36): the project page (?page=project&id=N) carries an attachments section that rides the SAME shared code path the task attachments use — one upload handler shape, one replace/delete rule — so the two surfaces cannot drift: the same detected-content allowlist and size limit with the same refusal messages, the #31 same-name replace in place (one current entry per name, the download id keeps serving the current version, administrator or the existing file's uploader, after a confirm), the #38 delete rule and the #34 outcome flashes. Deleting a project hard-deletes its attachment files (single and bulk delete); the attachments section lives on the project page between the know-hows and the actions
- Know-hows knowledge base (#53): a Documents page with CRUD for every process, rule book and other know-how worth writing down — each document can carry comments and attachments of its own (the same upload allowlist, downloads and deletion rules as the tasks), with a title/content search, and editing or deleting reserved to the document's creator or an administrator
- Task and project administration split into focused pages (#42): the Administration page is a compact hub linking to Users (create, edit, delete accounts) and Task statuses (rename, reorder, completion flag, colour, delete), with the uploads maintenance action and the activity periods link kept on the hub
- Admin can add status labels and mark completion statuses; existing statuses can be renamed, reordered, given an optional #RRGGBB colour and deleted on the Task statuses page (a status still used by tasks and the last remaining status cannot be deleted). The colour renders on every status badge of the board — task list, task/project/archive pages — with an automatically readable text colour; statuses without one keep the built-in badge look
- Last activity on the Users administration page: a Last active column shows when each user was last seen ("active: 23 minutes ago", "1h 12m ago", "never"); refreshed by authenticated requests, throttled to one write per couple of minutes (#30)
- Activity dots next to every user name across the board (navbar, task/project lists and detail pages, comments, attachments, history, Users page): green = active in the last 15 minutes, yellow = not active in the last hour, red = inactive longer or never seen; one shared renderer (tb_user_with_activity) keeps them consistent (#30). Every colour period carries the filled toggle (#112): the solid dot ● or the hollow circle ○ in the period's colour, picked on the activity periods page and stored per period; without a stored pick the pre-#112 defaults apply (solid colours, grey hollow ○, #106). Hovering a dot for a user with a real stamp also names the exact moment (#163): the period wording rides with "Last active: 13 minutes ago"-style relative time from the shared tb_ago_suffix helper; never-seen users keep the bare period wording
- Logged-out indicator (#106): a user who signs out through the board's own sign-out button shows a configurable indicator instead of their activity dot - the grey hollow circle ○ by default, or any period colour (solid or hollow, #112) or a 1-3 character glyph picked on the activity periods page - until the next sign-in clears the marker. Sessions that expire silently keep ageing through the normal periods; the flag lives in users.logged_out and self-heals on existing boards
- Per-task auto-reopen schedule: an external cron job resets overdue tasks to TODO, unassigns them and comments "Reopen by auto-scheduler"
- Manager user role (#188): a third role tier between user and administrator - managers run the workspace config (create/edit/delete workflows, departments, projects, templates and know-hows, reorder the workflow list, full reach on WIP builds) while plain users keep the daily task work and manage only their own rows; the role is picked on the user forms, and `can_manage_workspace()` is the one predicate the workspace gates read. The cron endpoint is token-protected in the same change (`cron_token` in config.php, `&token=` on the cron URL - see the cron section below)
- Workflow automation (#99): finish options and worker pools per status (configured on the status edit page), a Finish card on the task view, auto-assignment of unassigned tasks to the least-loaded free worker with a per-user cap, a waiting queue served by the cron call or by freed capacity, and a My tasks link with the queue size on the Administration page (see the workflow automation section below)
- Mobile friendly navigation: below the `lg` breakpoint the menu (links, theme switcher, sign-out) collapses behind a hamburger toggler and drops down only when toggled; from `lg` up the bar stays expanded as before (#32)
- Admin-only software updater for the latest GitHub release or a selected repository branch
- Full backup download on the Software updates page (#49): one ZIP with the complete application code (including config.php), every file of the uploads folder and an SQL dump of the whole database, built on demand and streamed straight to the administrator
- Realtime list views (#51): the task list, the Kanban board, the waterflow chart and the Users page re-render their list region every 10 seconds — status changes and activity dots show up without a manual reload, while checkbox selections and other in-region form data stay exactly as the user left them
- Message board (#56): a Messages page where users leave messages to each other (recipient picker, inbox, sent list), with a red notification showing the number of NEW (unread) messages at the top of the page and as a badge next to the navbar's Messages link; viewing the board marks the messages read, so the count always means "new since your last visit"
- User list CRUD (#57): the admin Users page gets the same list features as the other CRUD lists — free text search over username and display name, a role filter (multi-select, unknown values ignored), sortable columns (display name, username, role, created, last active) through the shared sort helpers and pagination — while the realtime region (#51) keeps wrapping the list
- PDO prepared statements, output escaping, CSRF tokens and upload MIME checks
- Email / Telegram connector (#18): a mailbox or Telegram bot as an intake channel - inbound messages become tickets with the sender recorded as the requester, staff-marked comments and attachments go back out, mapped senders run admin commands, and the intake runs through mail-loop/rate-limit/attachment-cap safety guards; configured entirely from the admin Messenger pages (see the connector section below)

## Install on shared hosting
### With the installer (#245, recommended)
1. Create a MySQL database and database user in your hosting control panel.
2. Upload `install.php` and `updater.php` to your website's document root (the installer reuses the updater's source resolution and install engine).
3. Ensure the web root is writable by PHP (the installer writes the application files, `config.php` and the `uploads/` directory into it).
4. Visit `https://your-domain.example/install.php` and follow the two steps:
   - **Step 1 - install the application files** from a Git branch, tag or commit on GitHub (the same trees a subversion checkout would export), the latest GitHub release, or an uploaded ZIP file (max 20 MB). The archive is validated and installed with the same engine, allowlist and rollback the Software updates page uses.
   - **Step 2 - database and administrator**: enter the database credentials and the first administrator account. On an empty database `schema.sql` is imported automatically; `config.php` is written only after the connection succeeded; a failed step shows the error details and restarts the install process.
5. After the first account exists the installer disables itself: from then on it answers HTTP 404, and updates run through the Software updates page in the navigation bar.

### Manually
1. Create a MySQL database and database user in your hosting control panel.
2. Open phpMyAdmin, select the new database, and import `schema.sql`.
3. Copy `config.example.php` to `config.php` and fill in the database credentials.
4. Upload the project files to your website's document root.
5. Ensure the `uploads` directory is writable by PHP (usually permissions 755; use your host's recommended setting).
6. Visit `https://your-domain.example/?page=install` and create the first administrator.
7. Sign in, then use Administration to create other users.
8. After the first account is created, the installer link is hidden and `?page=install` returns HTTP 404 for both GET and POST requests.
9. The administrator can open **Software updates** from the navigation bar to check and install application updates from the latest published GitHub release or a selected branch. Releases are recommended; branches are intended for testing.

### What a fresh install creates (#175)
- The task create/edit forms require a workflow, a status of that workflow and a project - there is no "None (classic board)" escape anymore, and a save without one of the three is refused (client-side `required` and server-side validation agree).
- A fresh install seeds NOTHING: zero departments, zero workflows, zero statuses, zero projects - the only account is the first administrator the installer creates. A task needs a department, a workflow (with its own statuses) and a project, so create that set first (Departments, Workflows - each workflow's editor creates and orders its own statuses - and Projects); until then the composer greets you with a create-first checklist naming exactly what is missing, and the kanban board shows its empty-board line. The pre-#52 bootstrap rows (department **Software Development**, workflow **Delivery**, TODO / IN PROGRESS / DONE, project **General**) were retired with #175 - the test harness seeds its own workspace instead, and production boards never carry data they did not create.
- Administrators manage which departments each account is assigned to on the user create/edit forms: administrators see every workflow and department on the task forms, a non-admin user only the ones assigned to them.
- Boards installed before #52 keep their data: the one-time migration `migrations/20261206000000-user-departments.sql` creates the `user_departments` table and grants every existing account every existing department (the pre-#52 visibility), so nothing disappears until an administrator tunes the assignments.

## Important security / hosting notes
- Use HTTPS. Do not use this for sensitive or regulated data without a security review.
- Session cookies are hardened (HttpOnly, SameSite=Lax, Secure on HTTPS, strict mode) and sessions idle out after 12 hours (configurable via `session_idle_seconds` in `config.php`).
- Sign-out is a CSRF-protected POST; failed sign-in attempts are throttled (10 failures per client within 10 minutes) and responses carry `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy` and a conservative `Content-Security-Policy`.
- Upload the complete repository to the web root, including the `src/` directory: `index.php` requires `src/helpers.php` and exits with a clear error when the file is missing. A partial upload that copies `index.php` without `src/helpers.php` makes every page return HTTP 500.
- Keep `config.php` out of public source control. If your host supports it, place it outside the web root.
- `uploads/.htaccess` disables script execution on Apache. On non-Apache hosts, configure the uploads directory so PHP and other scripts cannot execute there.
- Set `upload_max_filesize` and `post_max_size` in PHP settings to at least 5M (or lower the app limit in config.php).
- The upload allowlist is intentionally conservative. Adjust it in `index.php` if you need more file types.
- The app uses Bootstrap from a CDN; it needs internet access to load the styling.
- The updater requires PHP's ZIP extension (`ZipArchive`), outbound HTTPS access to GitHub, and write permission for the allowlisted application files. It updates only `index.php`, `updater.php`, `src/helpers.php`, `src/crud.php`, `install.php`, `version.json`, `schema.sql`, `README.md`, `config.example.php`, `.gitignore`, `uploads/.htaccess`, the two favicon files and `migrations/README.md`; it creates missing sub-directories such as `src/` on demand and never replaces `config.php` or user-uploaded files.
- The first-run installer (`install.php`, #245) needs the same ZIP extension and write permission: it installs the application files from GitHub or an uploaded ZIP, imports `schema.sql` on an empty database, writes `config.php` from the submitted credentials and creates the first administrator. It is reachable only while the board holds no account (every later request answers HTTP 404), and the archive engine refuses to touch `config.php`, so the installer is the only writer of the credentials file.
- The updater rechecks the source at install time, validates archive paths, rejects symbolic links, stages file replacements, and creates a temporary backup before writing. If a write fails, it attempts to restore files already replaced. Keep an independent backup of both files and the database before updating; temporary hosting storage may be cleared by the host.
- The updater does not run database migrations. Review release notes and apply any required `schema.sql` changes manually after backing up the database. Do not install experimental branches on a production board.
- The full backup download (#49) re-checks the administrator password and streams a ZIP that contains `config.php` and the whole database (password hashes included) to the browser; nothing is kept on the server. Store the downloaded archive somewhere safe.
- The task scheduler needs the `tasks.schedule_period` column. Fresh installs get it from `schema.sql`; existing boards are upgraded automatically (an idempotent `ALTER TABLE ... ADD COLUMN` runs once on the first request after deployment, so the database user needs ALTER permission for that moment).
- User deletion relies on `ON DELETE SET NULL` foreign keys for `tasks.created_by`, `projects.created_by`, `comments.user_id`, `attachments.user_id` and `task_history.user_id`. Fresh installs get this from `schema.sql`. Boards installed before this change must apply it manually (nullable columns + `ON DELETE SET NULL` on those five foreign keys; check the exact constraint names with `SHOW CREATE TABLE`) before deleting users.
- Database relationships are one-directional as entered: for example, on task A choose "blocks" and task B to mean A blocks B.
- Task history currently records task creation, updates, comments, attachments and relationship changes. For a detailed field-by-field audit trail, extend `save_task` to compare old and new values.
- Admin user management supports creating, editing (username, display name, role, password reset) and deleting users. Deleting a user keeps their tasks, comments, attachments and history; the removed account is rendered as "Deleted user", assignee links are removed. You cannot delete your own account and the last administrator cannot be demoted or deleted.
- Deleting a task cascades its comments, attachments metadata, history and links. Uploaded physical files may remain orphaned in `uploads`; periodically clean them up.
- Deleting a project keeps its tasks; they only lose the project reference. Its attachments (rows and stored files) go with it (#36).
- Project history and comments are not included: those features stay task-specific for now. Project attachments ARE included (#36) - they ride the task attachment contract; what they do not carry is a project-side history surface (the know-hows neither): the observable trail on the project section is the flash, the re-rendered list (current uploader + size) and the activities audit.

## Upgrading an existing installation
Newer versions can add tables and columns. The updater never touches the database, so
apply the SQL below in phpMyAdmin once when upgrading to the version that introduces
projects (fresh installs get it automatically from `schema.sql`):

```sql
CREATE TABLE projects (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(200) NOT NULL,
    description TEXT NULL,
    status_id INT UNSIGNED NOT NULL,
    created_by INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_project_status FOREIGN KEY (status_id) REFERENCES statuses(id),
    CONSTRAINT fk_project_creator FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE project_assignees (
    project_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (project_id, user_id),
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE tasks
    ADD COLUMN project_id INT UNSIGNED NULL AFTER parent_id,
    ADD CONSTRAINT fk_task_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL;
```

## Reducing hosting usage
- The schema self-heal runs only after the code changes. To force it, delete the `app_settings` row named `schema_stamp`.
- Live updates poll every `poll_seconds` (default 60, `0` switches them off) and pause after `poll_idle_minutes` (default 5) without input. List pages update the navbar badges from the same request.
- Background polls are not written to the activity log unless `log_poll_requests` is `true`.
- Administrators can change all three on the Settings page (Hosting usage); saved values take precedence over `config.php`.

## Task scheduler (auto-reopen)
Tasks can be scheduled to recur: when editing a task, pick a period under
**Auto-reopen schedule** (hourly, daily, weekly, every 2 weeks or monthly).

An external trigger (cron job, web cron or similar) must call the controller URL
periodically, for example every 5 minutes:

```
https://your-domain.example/?page=cronjob&token=YOUR_CRON_TOKEN
```

The endpoint is token-protected (#188, the same contract the connector poll
endpoint has shipped since #69): set a long random secret as `cron_token` in
config.php and append it to the URL as above. A call without (or with a wrong)
token answers HTTP 403 and changes nothing; an empty `cron_token` keeps the
cron endpoint switched off entirely. #203: the secret can also be set on the
Settings page's **Cron token** card (there since #211, before that on the
Administration hub) without a deploy - a value saved
there overrides config.php's `cron_token`, clearing the card reverts to it,
and the card's "Show the cron URL" link renders the address the hosting cron
calls with the effective token appended. The controller needs no login. On every
call it reopens each scheduled task that
has not been updated for longer than its period:

- status is reset to the task's **reopen status** — picked on the edit form right
  next to the period; tasks without one go to the `TODO` status (looked up by name,
  falling back to the first non-completion status),
- assignees are replaced with the task's **reopen assignees** — also picked on the
  edit form (Ctrl/Cmd-click for several); tasks without any are left unassigned,
- the comment `Reopen by auto-scheduler` and a `Reopened by auto-scheduler` history
  entry are recorded,
- the task's `updated_at` is refreshed, so the next reopen can only happen after a
  full period has passed again.

The reopen targets ride on the task itself (`tasks.schedule_status_id`,
`tasks.schedule_assignees`, set together with the period by the edit form; the
database upgrades itself on the first request after deployment, like the other
scheduler columns). A status or user that was deleted after scheduling is skipped:
the reopen falls back to the default status and drops the missing assignee.

Tasks that already sit in their target state (status **and** assignees) are left
untouched (no comment spam on tasks nobody has picked up yet). Tasks without a
schedule are never touched.
The controller answers in plain text, e.g. `Auto-scheduler reopened 2 task(s): #12, #14.`
or `Auto-scheduler: nothing to reopen.`, which is convenient to watch in cron logs.

The same cron call also serves the **assign queue** right after the reopen step:
when the workflow automation holds tasks waiting for a free worker (see the
section below), the call assigns them and reports its own line, e.g.
`Assign queue: 1 assigned, 0 dropped, 2 waiting.` — the assigned/dropped/waiting
counters tell the cron log whether capacity freed up and whether stale rows were
dropped. A queue failure is reported as its own line and never costs the rest of
the report.

Every call also appends one single-line entry to the log file `logs/cron.log`
(#178): the timestamp, the endpoint and every job's result. The
**Administration -> Cron log** page (`?page=cronlog`) renders that file
read-only, one row per call, newest first. The retention for the file lives on
the Settings page (`cron_log_retention_days`, 30 days by default, empty
keeps entries forever; the setting moved from the Administration hub to the
Settings page in #211, together with the activity log retention) and the
cron purge applies it on every call.

## Workflow automation: finish options, auto-assign and the assign queue (#99)
The board can run a pick-next-task workflow on its own instead of repeating the
"pick the next unassigned task" instruction in every status description:

**Admin setup (status edit page).** Every status carries two configuration blocks
on its edit page:

- **Finish options** — what a user can do with a task sitting in the status: a
  label (e.g. "Done" or "Needs feedback"), the **next status** the task moves to
  (or stay), the **assign mode** (`keep` / `unassign` / `creator` / `superior`),
  whether a **comment is required**, and the render order. Fallbacks are built
  in: a deleted creator or a user without a superior falls back to `unassign`.
  A status that is used as a next status cannot be deleted (same rule as a
  status in use).
- **Worker pool** — the users allowed to receive auto-assigned tasks from the
  status.

**The Finish card (task view).** An assignee of the task (or an administrator)
sees a Finish card on the task page whenever the task's current status has
finish options: pick an option, optionally write a comment (the box is marked
required when the chosen option demands one) and click **Finish**. One click
saves the comment, moves the task to the option's next status, applies the
assign mode, and writes a `Finished: <label>` history entry — all in one
database transaction, so nothing lands half-way.

**Auto-assign and the queue.** Wherever a task ends up unassigned in a status
with a worker pool (a finish, an edit save, a bulk action, the scheduler's
reopen), the engine assigns it to the **least-loaded free worker** of that
pool: a user's *active load* (assigned tasks that are not archived and not in a
completion status) must stay below their **max active tasks** cap (user edit
page, default 1), ties break round-robin by the last auto-assignment time. When
nobody is free the task waits in the **assign queue** (once per task, announced
as `Queued for assignment` in the history) and is served oldest-first by the
cron call (above) or by the next finish that frees capacity. Stale queue rows -
task gone, archived, already assigned, in a completion status, or a pool that
lost its workers - are dropped automatically.

**Where users see their work.** The **My tasks** menu link lists the signed-in
user's open tasks; the Administration page shows the current assign-queue size.

**Upgrading.** The feature's tables (`status_outcomes`, `status_workers`,
`assign_queue`) and the `users.max_active_tasks` column ship in `schema.sql` for
fresh installs AND as an idempotent self-heal that runs on the first request
after deployment - the same mechanism every scheduler column uses, so an
upgrade needs no manual SQL.

## Message board (#56)
The **Messages** page (in the navbar for every signed-in user) is a simple
board where users leave messages to each other: pick a recipient, write the
message, send. The page holds the **Inbox** (messages to you, newest first,
unread rows bold with a "new" badge) and the **Sent** list, plus the compose
form. A red notification at the top of the page shows the number of **NEW**
(unread) messages — "2 new messages" — and the navbar's Messages link carries
the same count as a red badge on every page, so a new message is visible
without opening the board. Viewing the board marks its messages read, which
keeps the count honest: it always means "new since your last visit". Users can
only message other users (never themselves), and messages survive user
deletion — both ends render as "Deleted user", the established #17 convention.
The `messages` table comes from `schema.sql` on fresh installs and is recreated
by the idempotent self-heal in `tb_migrate_schema()` on existing boards (the
same discipline as every other feature — the navbar badge reads the table on
every page, so a deployment without the upgrade SQL cannot take the board
down).

## Change details, full audit (#54)
The task page's History is a full audit trail: every save of the task form
writes one history row **per changed field** (title, description, status,
complexity, priority, parent task, project, schedule period, schedule status,
schedule assignees and the assignee roster), with the from/to values recorded
human-readable — status and project names, task titles and assignee display
names instead of raw ids. The board's generic "Task updated" entry stays, so
nothing that reads the history changes meaning.

Since the #54 v2 feedback the generic save entry says exactly what happened
instead of a vague "may have changed": its details text reads
"The followings are changed: Status, Assignees. Status changed from "TODO" to
"IN PROGRESS"; Assignees changed from "Jane" to "John"." — and the change
details page of that entry renders the same list as a From/To table of exactly
that save's fields (each changed field links to its own field row's details
page). Comment entries carry the comment itself as their details text and link
to it on the task page, so the audit shows what was written, not just that
something was added.

- Every history row carries a **details** link to the change details page
  (`?page=task_history&id=N`): the event, who made the change and when, and
  for field changes a From/To table with the exact recorded values.
- Event-level entries (task created, comments, attachments, archive, restore,
  bulk actions) keep their free-text details and render without the field
  table; their details link still shows the full record.
- The audit columns (`field`, `old_value`, `new_value`) are added to
  `task_history` by the idempotent self-heal in `tb_migrate_schema()` on
  existing boards and come from `schema.sql` on fresh installs; older rows
  keep NULL and render as event entries.

## Kanban board (#43)
The **Kanban** link in the menu opens a second view of the tasks: one column per
task status (in display order, with the status colour badge from #42 and a live
count), every non-archived task listed as a card in its status column with its
assignees, project and parent task. Empty columns say so instead of disappearing.

The filter card on top is the task list's own component
(`tb_render_task_filter_card`) and the filtering is the task list's own
(`tb_task_filters_where`) — both extracted so the two views share one
implementation (DRY). The search box, the assignee/status/parent/project
dropdowns and the saved searches behave exactly like on the task list:

- a search saved from the board stores the same whitelisted filter URL and
  returns to the board; the same saved search opens on the task list from there
  and vice versa,
- opening a saved search from the board navigates to `?page=kanban&...`, from
  the task list to `?page=tasks&...`,
- archived tasks never appear on the board (they live in the archive only).

## Clone tasks (#46)
The task edit page has a **Clone** button next to Save/Cancel. It opens the task
create page as `?page=new&clone=<id>` with every form field prefilled from the
source task — title, description, status, complexity, parent, project, the
auto-reopen schedule targets and the assignees. The prefilled form can be
modified and saved like any other create (the regular save_task action runs, so
the clone gets its own history entry) or cancelled. Comments, attachments,
history and relationships are not copied: they belong to the original task, and
the clone is a brand-new task. Cloning works from archived sources too — the
copy is always a fresh, non-archived task — and an unknown clone id answers 404.

## Task complexity and the dependency waterflow chart (#44)
Every task carries a **complexity** — how big the task is, a whole number from 1
to 1000, default 1. It is edited on the task form right next to the status and
shown on the task page; fresh installs get `tasks.complexity` from `schema.sql`,
existing boards are upgraded automatically on the first request after deployment
(the idempotent `ALTER TABLE tasks ADD COLUMN complexity` in `tb_migrate_schema()`).

The **Waterflow** link in the menu opens the dependency chart: all non-archived
tasks arranged in levels that follow their "Depends on" links — level 0 holds the
tasks nothing in the view depends on, level N the tasks whose prerequisites all
sit in earlier levels (`tb_waterflow_levels()`; dependencies on archived or
filtered-out tasks cannot block, and tasks stuck in a dependency cycle are parked
below the flow so the chart always terminates). Every task renders as a block
whose width is its complexity relative to the widest complexity in the current
view, labelled with the ×complexity and the status badge.

The filter card on top is the task list's shared component (DRY, like the kanban
board): search box, assignee/status/parent/project dropdowns and saved searches
all behave exactly like on the task list, and a search saved from the chart
returns to the chart while the same saved search still opens on the task list.

## Task priority (#45)
Every task carries a **priority** — an ordering weight, a whole number from 1 to
1000, default 1. It is edited on the task form next to the complexity and shown
on the task page; the task list has a sortable **Priority** column (the same
allowlisted sort mechanics as the other columns, so `?sort=priority&dir=desc`
works and travels inside saved searches). Fresh installs get `tasks.priority`
from `schema.sql`; existing boards are upgraded automatically on the first
request after deployment (the idempotent `ALTER TABLE tasks ADD COLUMN priority`
in `tb_migrate_schema()`). The number itself carries no behaviour — it is a
sorting/visibility aid, not an escalation rule.

## Creating a task without a project (#47)
The **Project** dropdown on the task form is optional. To keep project-less
tasks a conscious choice, saving a NEW task with no project selected pops a
confirmation box — "No Project is selected. Create this task without a
project?" — before anything is stored: **OK** creates the task without a
project exactly as before, **Cancel** aborts the save so a project can be
picked first. The dialog is the same built-in confirm pattern the board
already uses for its destructive actions (archive, delete, bulk moves), so
no new script or dependency comes with it. Editing an existing task keeps
saving without a dialog: the stored project is visible on the edit form and
unsetting it is a deliberate change, not an oversight to warn about.

## Advanced filter toggle (#48)
The filter card on the task list (and its copies on the kanban board and the
waterflow chart — one shared component) used to show everything at once. Since
#48 it opens with the **free text search bar only**, and an **Advanced filter**
button reveals the rest of the card: the assignee/status/parent/project
dropdowns, the Filter button and the saved searches with their Save search
form. The area starts **expanded** whenever the current view is already
filtered by one of the advanced keys (the toggle shows an "on" badge then), so
an applied filter is never hidden from whoever opens such a URL — a saved
search, a project's Tasks… link or a shared filtered link all land on a card
that shows what is active. The collapse only hides the inputs visually; they
stay in the DOM and keep submitting, and the two forms carry each other's
current values as hidden inputs, so a plain search keeps the active dropdown
filters and the Filter button keeps the typed search text.

## Settings page (#55)
The navbar's **Settings** entry opens the personal settings page
(`?page=settings`). It currently shows an under-development notice — the page
exists so the future preference screens (profile details, notification and
display preferences) have a home to grow into. Only signed-in users can reach
it, like every other page.

## Task archive
Deleting a task never removes it right away. The **Archive** button on the task page,
the per-row **Archive** buttons and the bulk **Archive selected** action on the task
list move tasks to the archive instead (`tasks.archived_at` is set; the same pattern
applies to projects once project CRUD exists). Archived tasks:

- disappear from the task list, filters and counts,
- stay viewable on their task page (read-only, with an *Archived* badge),
- can no longer be edited or selected as a parent or relationship target until restored,
- are skipped by the auto-scheduler cron job.

The **Archive** button on the task list opens the archive, where archived tasks can
be viewed, restored (returns the task unchanged to the list) or deleted permanently.
Permanent deletion requires the task to be archived and is limited to an
administrator or the task creator; it cascades comments, attachments metadata,
history and links exactly like the old direct delete did.

## Saved searches
The task list is fully URL-driven: the search box and the four filter dropdowns
submit into `?q=`, `?assignee[]=`, `?status[]=`, `?parent[]=`, `?project[]=` and the
column headers add `?sort=`/`?dir=` — nothing about a filtered list lives in the
session or a cookie. **Save search** on the task list therefore stores exactly that
URL part under a name: the saved search is the actual search link.

- Saving keeps only the known filter and sort parameters (unknown keys, the CSRF
  field and the page number are dropped, so a saved search always opens on page 1)
  and requires at least one real filter (`sort`-only or empty lists cannot be saved).
- Saved searches are personal: each user saves and sees their own, listed in the
  **Saved searches** dropdown under the filter form. The ✕ next to an entry deletes
  it; deletion is limited to the search owner or an administrator, like the templates.
- Opening a saved search navigates to the stored link, which the list page validates
  exactly like a hand-typed URL (bound parameters, allowlisted sort keys), so a
  stored value can never do more than a normal list URL could.

Fresh installs get the `saved_searches` table from `schema.sql`; existing boards are
upgraded automatically on the first request after deployment (the idempotent
self-heal in `tb_migrate_schema()` recreates the table if it is missing).

## List view selection in the session (#113)
The task list is still fully URL-driven, but since #113 the view selection is
mirrored into the signed-in user's session on every view page (task list, kanban,
waterflow, users, archive, know-hows, notifications, messages):

- **Coming back restores it**: apply filters, a saved search or sort — walk to a
  task, another page, anywhere — and the next bare visit to the list (navbar
  link, browser back) shows the stored selection again: the search box, the
  dropdowns, the rows and even the pagination links carry the remembered filters.
- **Consecutive requests of the same list page never replay**: sorting, paging,
  filtering and a second click on the same navbar link behave exactly like
  before — they ride their explicit URL params, so the plain list is one
  repeated navigation away.
- **Clearing is explicit**: the **Clear search** button next to the search box
  (task list / kanban / waterflow) and the **- Not selected -** entry at the top
  of the saved searches dropdown drop the stored selection; the per-list Clear
  links (archive, know-hows, notifications, messages, users) drop it too while
  keeping their rendered view through their own params. The pagination position
  is never stored — returning starts at page 1 of the remembered filters.

## Administration pages (#42)
The admin areas live on focused pages instead of one long Administration page:

- **Administration** (`?page=admin`) is the hub: link cards to the Users
  page, the ticket types, the activity status periods, the cron log (#178) and
  the software updater, plus the uploads maintenance action (clean up orphaned
  attachment files). The Task statuses page was retired with #201 - its card
  is gone.
- **Users** (`?page=users`) holds the account management: the create form and
  the users table with role badges, the Last active column (#30) and the
  edit/delete actions. User create/edit/delete actions return here.
- **Cron log** (`?page=cronlog`, #178) is the read-only view over the cron
  call log (`logs/cron.log`): one row per scheduled `?page=cronjob` call with
  the parsed timestamp, the endpoint and every scheduled job's result, newest
  first. Admin-gated like the retention save action; a missing, empty or
  unreadable log renders a visible empty state instead of an error. The cron
  log retention card on the Settings page (#211: moved from the hub) and the
  `cron_log_retention_days` setting govern how long the file keeps an entry.
- **Statuses are edited on their status edit pages** (`?page=status_edit&id=N`,
  linked from the workflow editor's kanban statuses table): rename, display
  order, the colour picker with the **Default colour** checkbox, the
  completion flag, the **Start default** checkbox (#309) that marks the one
  status the task create form starts new work in, the parent workflow pick and
  the status instructions. The **Delete status** button rides the same page
  with the same guard rails as ever - a status tasks still use, one named as a
  finish option's next status and the last remaining status cannot be deleted -
  and a successful delete lands on the owning workflow's editor. The status
  create form lives on the workflow editor (the "Create status" row, #219),
  and the per-workflow order is the workflow editor's drag & drop (#217) with
  the up/down arrows for the keyboard.

Status colours are stored as `#rrggbb` in `statuses.color`; `NULL` keeps the
default badge (`badge text-bg-light border`) the board has always rendered. The
shared `tb_status_badge()` renderer outputs the fill with an automatically
readable text colour (dark text on light fills, white on dark ones, from the
WCAG relative luminance) and falls back to the default badge for any value that
is not a well-formed `#rrggbb`. Fresh installs get the column from `schema.sql`;
existing boards are upgraded automatically on the first request after deployment
(the idempotent `ALTER TABLE statuses ADD COLUMN color` in `tb_migrate_schema()`).

The create form's default status is a stored fact (#309): the `is_default_start`
flag on `statuses`, carried by exactly one row and editable from the statuses
page (every inline row, the add form) and the status edit page — ticking the
**Start default** checkbox moves the flag, unticking it everywhere makes the
create form fall back to its first option. The flag rides the status row, so
renaming the default status never moves the default (the round-1 design
resolved the default by name and silently followed renames). Fresh installs
seed the flag on TODO; existing boards are upgraded automatically — the column
add in `tb_migrate_schema()` runs a one-time backfill that flags the same
status the create form resolved before the flag existed (TODO by name, else
the first non-completion status), so an upgraded board changes nothing visible.

## Know-hows knowledge base (#53)
The **Know-hows** page (in the navbar for every signed-in user) is the board's
own knowledge base — a place for standard processes, common documents, rule
books and anything else that needs to be written down, "like a confluence
database". Documents have CRUD, comments and attachments:

- **List** (`?page=documents`): title, excerpt, last update, creator and the
  comment/attachment counts, with a title-and-content search (the same
  `|`/`%`/`_` escaping as the task search) and pagination.
- **View** (`?page=document&id=N`): the content in the task description's
  wrap-preserving block, the attachments (upload, download, delete) and the
  comments — all mirroring the shapes and rules of the task page: the same
  upload MIME allowlist and size cap, the same uploads folder, the same
  download header sanitization and the same uploader-or-administrator
  attachment deletion.
- **Create/edit** (`?page=document_new`, `?page=document_edit&id=N`): title
  (200 characters) and plain-text content; editing and deleting stay with the
  document's creator or an administrator, the same creator-or-admin rule the
  task archive enforces. Every signed-in user can read, comment and upload.
- Deleting a document removes its comments, attachments and the stored files
  with it; deleting a user keeps their documents (creator renders as
  "Deleted user"). The three new tables (`documents`, `document_comments`,
  `document_attachments`) come from `schema.sql` on fresh installs and are
  recreated by the idempotent self-heal in `tb_migrate_schema()` on existing
  boards; the uploads orphan sweep knows the document attachments too.

## Full backup download (#49)
The Software updates page has a **Download full backup** button: an administrator
entering their current password receives one ZIP package that is the complete
restore point of the installation — the thing to take right before applying an
update (the install form's reminder to make a database backup points at it).

- `code/` mirrors the application directory as served, including `config.php`
  (a backup without it would not be restorable); `.git`, `vendor/` and stray
  `*.zip`/`*.sqlite` files parked in the root are excluded.
- `uploads/` contains the uploaded attachment files exactly as stored on disk,
  including the folder's `.htaccess`.
- `database/` holds a full SQL dump of every table (schema and data), wrapped in
  `SET FOREIGN_KEY_CHECKS=0/1` on MySQL/MariaDB so the import order cannot trip
  over foreign keys; `MANIFEST.txt` documents what the archive holds and how to
  restore it.
- The archive is built in a private temporary file and streamed to the browser —
  no copy is kept on the server. The action is a CSRF-protected POST and
  re-checks the current administrator password, exactly like the install action.

## Realtime list views (#51)
The four list views — the task list, the Kanban board, the dependency waterflow
chart and the Users administration page — refresh themselves: a small script
re-fetches the page URL every 10 seconds and swaps only the list region
(`<div id="tb-list-region" data-tb-refresh="10">`) with the freshly rendered
one, so a Kanban status change or a user's activity dot turning red shows up
without a manual reload.

- The user's in-region form state survives every tick: checkbox values (the
  bulk selection and "select all") and dropdown values (the bulk "Move to
  project" target) are re-applied after each swap. A region whose fresh
  content is identical is not touched at all, so a quiet page never flickers.
- The refresh pauses while the tab is hidden and catches up the moment the tab
  becomes visible; a failed poll just waits for the next tick, and an expired
  session finds no region on the sign-in page and stops instead of failing.
- No new endpoint and no dependency: the refresh fetches the same URL the
  browser is on and parses it client-side; the task list's bulk-selection
  wiring is event-delegated so it keeps working across swaps (it also re-syncs
  the button disabled states via the `tb-list-region:swapped` event).
- The interval is a per-page knob: the `data-tb-refresh` attribute carries the
  seconds (10 everywhere by default).

## User list CRUD (#57)
The **Users** administration page (`?page=users`) holds the same list
building blocks as the other CRUD lists, reusing their shared helpers (DRY):

- **Search** (`q`): free text over username and display name, with the same
  `|`/`%`/`_` escaping discipline as the task search, so a literal `%` is not
  a wildcard.
- **Role filter**: a multi-select (`role[]`) that matches any of the picked
  roles, accepts legacy scalar links and ignores unknown values (#25
  conventions).
- **Sortable columns**: Display name, Username, Role, Created and Last active
  order through the shared `sort_state()`/`sort_header()` helpers with the
  same allowlist discipline as the task list — unknown sort keys fall back to
  the default and the database stays untouched.
- **Pagination**: 20 users per page with the same pagination window and
  page labels as the other lists; search, role filter and sort travel through
  the header and page links.

The create-user form stays outside the swapped region, and the realtime
refresh (#51) keeps re-rendering the list every 10 seconds with the active
search and filter state preserved.

## The shared CRUD list engine (src/crud.php, #57)
Every list on the board — tasks, users, projects, templates, know-hows,
archive, the messages people list and the notifications stream — renders
through one engine. New lists should use it the same way instead of growing
private copies of the mechanics:

1. **Build the query with `tb_crud_list()`** (`src/crud.php`): pass the
   `table` (a FROM clause — a derived table when the list aggregates, e.g.
   the messages people union), the `select` column list, the optional `where`
   conditions with bound `params`, a `sortColumns` allowlist and the
   `defaultSort`/`defaultDir`. It returns the page's rows, the validated sort
   state, the total row count and the pagination math (20 rows per page).
   Crafted `?sort=`/`?dir=` values fall back to the default — unknown keys
   never reach the SQL.
2. **Keep aggregates inside a derived table.** When the list aggregates
   (`GROUP BY`/`MAX()`), wrap it as the `table` subquery and reference the
   computed columns from the outer query. MariaDB refuses an aggregate alias
   referenced inside an ORDER BY expression of the same query level ("the
   #102 messages outage"); a plain column of a derived table is safe on every
   supported dialect. The `SqlAliasGuardTest` tokenizer pins this discipline
   over every deployed SQL literal.
3. **Render with the shared partials**: `tb_crud_table()` for the row table
   (columns carry labels, sort state and per-row `cell` closures),
   `tb_crud_pagination()` for the page bar (it accepts trailing bulk controls),
   and `tb_crud_bulk_select_script()` when the list has bulk actions. Build
   stateful URLs with `tb_crud_url_builder()` so search/filter/sort/page travel
   through header and page links.
4. **Migrate an existing page through a v1/v2 pair (the recipe #57 used)**:
   build the new `?page=<name>-v2` page on the engine, keep the classic URL
   as an alias rendering the same body under its own name (the generated
   links carry the requested page name), pin both with byte-parity tests in
   `tests/E2E/CrudAbstractionTest.php`, switch the entry links to the v2
   URL, and retire the replaced markup. Once every list was migrated (the
   #57-F sweep), the closing rename (#57) flipped the canonical names back:
   the original URLs are the engine pages and the -v2 scaffolding names are
   retired - new lists land directly on the engine under their final name.
5. **Realtime lists** (#51) wrap the engine output in the
   `data-tb-refresh` region and emit the swap event so checkbox selections
   survive the 10-second re-render; the users/tasks pages show the pattern.

## Datetimes as timestamps with a per-user timezone (#108)
Every `*_at` column in the database stores a **unix timestamp (epoch
seconds)** and nothing else — writes stamp with PHP's `time()` (a clock that
has no timezone and can never disagree with the database the way the old
string datetimes could), comparisons and sorts run on the integers, and the
database never formats a date.

- **Rendering**: one helper, `tb_dt($ts)` in `src/helpers.php`, converts a
  stored timestamp into the **signed-in viewer's timezone** exactly where the
  value is displayed. New lists call it instead of echoing a datetime column;
  NULL/0 stamps render as `never`.
- **Relative time (#110)**: the companion helper `tb_ago($ts)` renders the
  same absolute datetime with a "how long ago" note appended —
  `2026-11-22 06:46:16 (15 minutes ago)` — and every list and detail page
  opts in (task/project/document cards and comments, history and
  notification rows, list table cells, chat bubbles). Buckets: `just now`
  under a minute, then minutes / hours / days / weeks / months / years with
  proper plurals; a stamp that was never set stays the bare `never` marker
  and a future stamp (the scheduler's next run) stays the bare absolute
  time, since neither is "ago" anything. `tb_ago_suffix($ts, $now)` builds
  just the note and is the pure, clock-pinnable half.
- **Preference (timezone)**: the viewer's timezone is an IANA-name select on
  the Settings page (`?page=settings`), stored with the #66
  `user_preferences` discipline (key `timezone`). The default is UTC — the
  storage zone — so a fresh user sees the classic board until they pick; the
  value is re-validated against PHP's timezone list on every read, so a
  stale or crafted preference falls back to UTC instead of breaking a page.
- **Preference (date/time format, #110)**: next to the timezone select, a
  second Settings select (key `datetime_format`) picks the shape every
  datetime renders in from the `tb_datetime_formats()` allowlist — free-form
  `date()` input is deliberately not offered, so a crafted value can never
  reach the render. The default `Y-m-d H:i:s` is byte-identical to the
  classic board, so nobody's render changes until they pick. Both helpers
  accept explicit `$format` / `$tz` / `$now` arguments so tests and
  single-purpose renders can pin their output.
- **Upgrading an existing installation**: the schema self-heal converts the
  legacy string columns in place on the first request — values through
  `UNIX_TIMESTAMP()`, which reads each string in the database server's own
  clock (correct while the server timezone stayed put; typical shared hosting
  runs UTC). The optional `legacy_db_timezone` config offset (see
  `config.example.php`) re-interprets the strings instead when a host's
  database timezone changed after old rows were written. SQLite boards
  convert via `strftime('%s')` (their strings were always UTC). The relative
  "15 minutes ago" display and the per-user date/time format preference
  shipped with task #110.

## Online time reports

The board records how long people are really working in it. This is monitoring of people, so it is built to be transparent and restrictive: administrators see every report, and a regular user sees only their own report when an administrator switches **"May see their own online time report"** on for that user on the Edit user page (off by default). A user who was allowed gets a **My online time** link in the menu.

**What is recorded.** One row per user per minute in which the user did something real: a click, a form post, typing, scrolling or touch. A tab that is merely open adds nothing. The background polls (list refresh, badges, chat) never add time of their own: each one reports how long ago the tab last saw real input (`X-TB-Input-Age`), so an idle tab re-reports the same minute over and over.

**How it is counted.**
- *Standard* mode: when a user moves again after being idle for at most the configured number of minutes (default 5), that idle stretch is filled in as active - but only then. A user who never comes back adds no trailing idle time, and a longer break never counts.
- *Strict* mode: only minutes with a real input count.
- The board default is set on **Administration > Activity periods > Online time tracking**; every report has a Counting switch for the other mode.

**The report** (`?page=presence`, Administration > Online time): choose Today, Yesterday, Last 7 / 30 days, This / Last week or a custom range, and all users or one user. The all-users view lists active time, active days, average per active day, first and last seen; a user view adds a per-day bar table and a 24-hour timeline for any day. The Users page has an Online time column (today and last 7 days).

**Cron and retention.** The existing cron call (`?page=cronjob`) rolls every closed day up into a daily total (both modes) and then purges raw minutes older than the retention (default 90 days, empty = forever). It never purges a day it has not rolled up, and reports are identical before and after the rollup. Daily totals are kept; the per-day timeline needs the raw minutes. Days are calendar days of the configured timezone (default UTC); changing it only affects days not rolled up yet.

The two tables (`presence_minutes`, `presence_daily`) come from `migrations/20261206120000-presence-tracking.sql`. If a migration did not run on your host, the feature creates the tables itself on first use (without the user foreign key if the server refuses it); if even that is impossible, the report page says so instead of failing - run the migration file once in phpMyAdmin.
## Email / Telegram connector (#18)

The board can run a mailbox or a Telegram bot as an intake channel: every inbound message becomes a ticket (with the sender recorded as the requester), and answers, follow-ups and admin commands flow back through the same account. Everything is configured from the admin **Messenger** pages; no code change is needed to add an account.

**Accounts.** An administrator creates one account per mailbox or bot under Messenger, picks the adapter and fills its credentials:

- *Email (IMAP in / SMTP out)*: IMAP host, port, user, password and optional mailbox, SMTP host, port, user and password, and the From address replies are sent from.
- *Telegram (Bot API)*: the bot token and an optional minimum poll interval (seconds) between two polls of this account.

Secrets are stored in the account's credentials and are never echoed back - the edit form renders them as password inputs and leaves them empty on a re-render; saving an existing account without re-typing a secret keeps the stored value. A save refuses unknown or missing required fields, and the adapter registry is the single source of truth for the form, the validation and the tests. Every connector file ships through the updater allowlist, so the accounts survive an update install.

**Routing and intake settings.** An account that should accept messages from strangers (*Accept outsiders*, on by default) needs a complete routing chain - department → workflow → start status; the account is skipped by polling until the chain is complete, and the accounts list shows a *Routing incomplete* badge when the department, workflow or status it pointed at is gone. With *Accept outsiders* off, the account is an outbound/commands-only bot: unmapped senders are ignored and no routing chain is needed. Two optional per-account settings, both empty by default: **Default ticket type** (new intake tickets get this type - it must belong to the account's workflow) and **Notify on new ticket** (when an outsider opens a ticket, one short message - ticket number, title, account name, link - goes to the mapped sender picked as the notify target, typically the admin bot; a failed notification is logged and never blocks the ticket).

**Sender mapping.** Per account, an administrator maps an external address (email) or chat id (Telegram) to a board user. A mapped sender acts as that board user - the "admin channel"; every message or command from them is handled with the same permissions the web UI would give that user. Everyone else is an outsider: an ordinary message opens an intake ticket as the configured connector user (`connector_user_id` in `config.php`; `0` keeps the whole connector layer off).

**Commands.** A mapped sender whose message's first line starts with `/` runs a command instead of opening a ticket, and the answer is sent back through the same account:

```
/help                 - this list (also the unknown-command answer)
/list                 - your open tasks (latest 10)
/status <id>          - ticket summary
/comment <id> <text>  - comment as you
/new <title>          - create a ticket
```

`/status` and `/comment` demand an existing ticket (and non-empty text), exactly like the web forms; `/new` rides the account's intake defaults. Over email, a command is honoured only when the receiving server's authentication (SPF/DKIM via `Authentication-Results`) passes - otherwise the message is treated as an outsider message.

**Cron.** An external cron job calls the poll endpoint periodically, like the task scheduler:

```
https://your-domain.example/?page=messenger_poll
```

The endpoint needs no login but requires the `connector_poll_token` secret from `config.php` (HTTP 403 otherwise) and answers in plain text. Each call polls every enabled account once and then sends the pending replies; a `connect()` failure is recorded on the account (shown as the connection status) and polling continues with the next one. A failing message is retried on the next poll and never duplicates a ticket: every handled message is remembered per account, and Telegram's poll interval is the minimum gap between two polls of one account.

**Safety limits.** Inbound content is untrusted, so the intake pipeline walks every message through guards before it touches a ticket:

- *Mail-loop filter*: automatic mail (`Auto-Submitted` other than `no`, `Precedence: bulk/junk/list/no-reply`, `List-Id`, and senders like `mailer-daemon`/`noreply`/`donotreply`) is dropped silently and never auto-replied.
- *Per-sender rate limit*: a sender whose messages already caused the account's `max_tickets_per_hour` tickets in the last hour (default 5, `0` = unlimited) is dropped and logged with the reason.
- *Attachment caps*: more than `max_attachments` per message (default 10) or a total above `max_attachment_total_mb` (default 20 MB) - the excess attachments are dropped and the ticket notes each one by name and which cap it hit.

Dropped messages cost nothing: no ticket, no auto-reply, not even a rate-limit count. The limits are optional number fields on the account form; an account that never typed them runs on the defaults.

**Requester safety (outsider-safe replies).** The ticket page shows the requester ("Requester: name, address via account"). A follow-up from the same sender - matched by the `[#N]` token in the subject or the mail references (email), or by replying to one of the bot's recorded messages (Telegram) - lands as a comment flagged *from requester* (never sent back out) and reopens a ticket that sat in a final status; a forwarded or foreign reply never writes into someone else's ticket. Outbound replies are built only from what staff explicitly marked: the "Send to requester" checkboxes on a connector ticket's comments and attachments (toggleable per row, recorded in the audit), plus the two automatic messages - the "Received as #N" acknowledgement and one result notice when the ticket reaches a final status. Replies go to the original sender only (no CC) with the subject `Re: [#N] <title>`; internal comments, assignee names, other tasks and board links are never included.

**Connection test.** The account page (admin-only like all Messenger pages) carries a Connection status card and a **Test connection** button: it connects with the stored credentials, records the outcome and its time on the account, and flashes an OK/FAILED line whose failure reason names the problem without ever echoing a credential byte. The accounts list shows the same status compactly (never tested / OK / FAILED, last connect and last poll time).

## Requirements
- PHP 8.2+ recommended
- PDO MySQL extension
- Fileinfo extension
- MySQL 5.7+ / MariaDB 10.3+ recommended

## Testing and CI
The project ships with a PHPUnit test suite (`tests/`) that covers the application end to end
through its HTTP interface plus unit tests for `src/helpers.php`:

- `composer install`
- `composer test` — runs the full suite against SQLite; no other setup needed. The test
  bootstrap copies the app into a temp directory and applies two documented SQLite
  compatibility edits there (the PDO DSN and `INSERT IGNORE` → `INSERT OR IGNORE`), so the
  real source files are never touched.
- `composer test:mysql` — runs the same suite against a real MySQL/MariaDB server using the
  verbatim source. Requires `TEST_DB_HOST`, `TEST_DB_NAME`, `TEST_DB_USER`, `TEST_DB_PASS`
  and a running app server (`php -S 127.0.0.1:8099 -t .`) plus `TEST_BASE_URL`.
- `composer test:coverage` — generates an HTML + clover + text coverage report under
  `build/coverage/`; requires the PCOV or Xdebug extension.
- Without Composer, download the PHPUnit PHAR and run `php phpunit.phar --no-coverage`.

Continuous integration lives in `.github/workflows/ci.yml`: it lints every PHP file, runs the
suite on SQLite, and runs it on MySQL 8 with PCOV enabled. The MySQL job publishes the
coverage report (HTML + clover + summary) as a build artifact.

The installer flow itself is exercised by the tests (the suite creates its administrator
through `?page=install` on a fresh database for every test), and each test starts from a
cleanly imported schema.

