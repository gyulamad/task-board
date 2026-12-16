<?php
declare(strict_types=1);
define('TASK_BOARD_BOOTSTRAPPED', true);

// Harden the session cookie before the session starts: HttpOnly keeps the
// session id away from JavaScript, SameSite=Lax mitigates cross-site request
// timing/CSRF exposure, Secure is enabled whenever the request arrived via HTTPS.
$tbHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || strcasecmp((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''), 'https') === 0;
ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'domain' => '',
    'secure' => $tbHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

$configFile = __DIR__ . '/config.php';
if (!file_exists($configFile)) {
    http_response_code(500);
    exit('Missing config.php. Open install.php in your browser to run the first-run installer, or copy config.example.php to config.php and configure the database.');
}
$config = require $configFile;

try {
    $pdo = new PDO(
        "mysql:host={$config['db_host']};dbname={$config['db_name']};charset=utf8mb4",
        $config['db_user'],
        $config['db_pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (Throwable $e) {
    http_response_code(500);
    exit('Database connection failed. Check config.php.');
}

// #174: on SQLite a write waits on the database file lock for as long as the
// driver's default busy timeout says - 60 seconds of silent freeze - while
// every other request queues behind it on the single-process dev server, so
// one blocked render eats a whole harness walk (the 20s client timeout fires
// first and the same URL answers 0.02s right after the lock holder commits).
// A write held longer than 3s is a stuck holder, not normal contention: bound
// the wait so the render fails fast and the queue drains. MySQL connections
// keep their own lock semantics - the pragma is SQLite-only by driver check.
if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
    $pdo->exec('PRAGMA busy_timeout=3000');
}

// Deployment guard: a partial upload, or an update installed before the src/
// directory existed, used to die here as an opaque HTTP 500 with an empty
// body. Fail with an actionable message instead.
if (!is_file(__DIR__ . '/src/helpers.php') || !is_file(__DIR__ . '/src/crud.php') || !is_file(__DIR__ . '/src/messenger.php')) {
    http_response_code(500);
    exit('Application files are incomplete: the src/ directory (helpers.php, crud.php, messenger.php) was not found on the server. Upload the full repository, including the src/ directory, and try again.');
}
require __DIR__ . '/src/helpers.php';
require __DIR__ . '/src/crud.php';
require __DIR__ . '/src/messenger.php';

// The render layer's request handle (#108): every datetime render goes through
// tb_dt()/tb_ago()/tb_user_timezone(), which need the connection to read the viewer's
// timezone preference. Since #108 the stamps themselves are epoch seconds
// written with PHP's time(), so the old database-clock capture (#14, the
// "dot is always red" fix) is structurally obsolete - one clock, no skew.
$GLOBALS['TB_PDO'] = $pdo;
$GLOBALS['TB_CONFIG'] = $config;   // the render/migration layers read settings from here too (#108)

// Basic response hardening for every page (including CSRF/403 rejections).
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; img-src 'self' data:; font-src 'self' https://cdn.jsdelivr.net; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
if (user()) {
    // Authenticated pages hold private data; keep browsers (and bfcache) from storing them.
    header('Cache-Control: no-store, max-age=0');
    header('Pragma: no-cache');
}

// Idempotent schema self-heal (#18 scheduler, #12 archive, #24 projects):
// existing databases upgrade in place on the first request after a deployment,
// so shipping an update never breaks the board with a missing column or table.
// It runs only after the code changed, see tb_ensure_schema().
try {
    tb_ensure_schema($pdo, $config);
} catch (Throwable $e) {
    // Ignore: pages report clear errors if a schema part is still missing and
    // the SQL for a manual migration is documented in README.md.
}

// Usage settings saved on the Settings page win over config.php.
$config = tb_apply_usage_settings($pdo, $config);
$GLOBALS['TB_CONFIG'] = $config;

// Version-marked SQL migrations (#59/#68): every migrations/<version>-<slug>.sql
// file that has not run yet is applied automatically on the first request that
// sees it - whether it arrived through a git deployment, an upgrade pack or a
// manual upload - so a schema change never needs hand-run SQL. A failing
// migration is reported on the Software updates page; it never breaks the
// request and simply retries on the next one.
try {
    tb_apply_pending_migrations($pdo);
} catch (Throwable $e) {
    // Ignore: the same philosophy as the schema self-heal above.
}

// Activity status periods (#34): load the administrator's configured period
// list once per request so every dot on every page (navbar, admin table,
// task/creator/assignee renderings) ages stamps against the same periods. A
// board whose app_settings table is not there yet simply runs on the
// built-in periods; the self-heal above recreates the table.
try {
    $GLOBALS['TB_ACTIVITY_LEVELS'] = tb_load_activity_levels($pdo);
} catch (Throwable $e) {
    // tb_load_activity_levels already falls back to the defaults internally;
    // this guard only keeps an unexpected storage failure from fataling.
}

// The logged-out indicator (#106): loaded once per request like the activity
// periods, so every signed-out user's dot renders with the same configured
// shape (grey empty circle by default, an administrator-chosen colour or
// character, or the disabled state that keeps the plain activity dot). The
// same not-there-yet tolerance applies: a board whose app_settings table is
// not created yet runs on the built-in default.
try {
    $GLOBALS['TB_LOGGED_OUT_INDICATOR'] = tb_load_logged_out_indicator($pdo);
} catch (Throwable $e) {
    // tb_load_logged_out_indicator already falls back to the default
    // internally; this guard only keeps an unexpected storage failure from
    // fataling.
    if (!array_key_exists('TB_LOGGED_OUT_INDICATOR', $GLOBALS)) {
        $GLOBALS['TB_LOGGED_OUT_INDICATOR'] = tb_logged_out_indicator_default();
    }
}

// The default status colour (#230): loaded once per request like the other
// app-level presentation settings, so every uncoloured status badge on the
// page falls back to the same configured colour. The guard mirrors #106's:
// the loader already falls back internally, this only keeps an unexpected
// failure from fataling the request.
try {
    $GLOBALS['TB_STATUS_DEFAULT_COLOR'] = tb_status_default_color_load($pdo);
} catch (Throwable $e) {
    if (!array_key_exists('TB_STATUS_DEFAULT_COLOR', $GLOBALS)) {
        $GLOBALS['TB_STATUS_DEFAULT_COLOR'] = TB_STATUS_DEFAULT_COLOR_DEFAULT;
    }
}

// Last-activity tracking (#30): every authenticated request refreshes the
// user's last_seen_at (the write is throttled inside the helper), so the
// admin page can tell active users from inactive ones. Runs after the schema
// self-heal, so the column it writes exists by the time it fires.
if (user()) {
    tb_touch_last_seen($pdo);
    // Online time (presence): one throttled write per minute of real input.
    tb_record_presence($pdo);
}

if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
verify_csrf();

// #236: the advanced filter panel's announcement endpoint - the shared
// filter card's script fires it on every shown/hidden transition so the
// panel state the visitor dragged on survives a refresh of any URL. It runs
// BEFORE tb_log_activity on purpose: the announcement is the panel's own UI
// bookkeeping (one small call per toggle, the same spirit as the #51 poll's
// X-TB-List-Refresh marker), not board activity for the Activities page -
// the report of #235 is exactly that poll requests must not flood the list.
// JSON + no-store like the ?page=badges poll; login-guarded because the
// filter card never renders for anonymous visitors; the state only ever
// lands in the session slot (tb_adv_panel_remember), never in the database.
if (($_GET['page'] ?? '') === 'adv_state') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!user()) {
        http_response_code(403);
        exit(json_encode(['error' => 'Sign in first.']));
    }
    $tbAdvFor = (string)($_GET['for'] ?? '');
    $tbAdvStateAnnounced = $_GET['state'] ?? null;
    if (!in_array($tbAdvFor, TB_LIST_VIEW_PAGES, true) || ($tbAdvStateAnnounced !== '0' && $tbAdvStateAnnounced !== '1')) {
        http_response_code(400);
        exit(json_encode(['error' => 'Expected for=<list page> and state=0|1.']));
    }
    tb_adv_panel_remember($tbAdvFor, $tbAdvStateAnnounced);
    exit(json_encode(['ok' => true]));
}

// #280: the mention autocomplete's candidates feed - the shared popup that
// opens while a comment or a description is being typed queries it for the
// '#' (tasks) and '@' (users) token the visitor started. JSON + no-store like
// the adv_state/badges feeds; login-guarded because the textareas it serves
// never render for anonymous visitors; read-only and capped (8 rows per
// keystroke, one LIKE query). A bare or junk request answers an empty result
// list, never an error page - the popup just stays closed.
if (($_GET['page'] ?? '') === 'mention_search') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!user()) {
        http_response_code(403);
        exit(json_encode(['error' => 'Sign in first.']));
    }
    $tbMentionScope = (string)($_GET['scope'] ?? '');
    $tbMentionQ = trim((string)($_GET['q'] ?? ''));
    exit(json_encode([
        'results' => ($tbMentionScope === 'tasks' || $tbMentionScope === 'users') && $tbMentionQ !== ''
            ? tb_mention_candidates($pdo, $tbMentionScope, $tbMentionQ)
            : [],
    ]));
}

// Activity log (#185): every authenticated request lands as one row - method,
// URL and the redacted POST payload. Anonymous traffic (login, installer,
// cron, favicon) logs nothing; the helper swallows storage failures, so the
// log can never break the page it observes.
tb_log_activity($pdo);

$page = $_GET['page'] ?? 'tasks';
$error = '';

// The list view memory (#113): capture the current selection, replay the
// stored one when arriving from another page, honour the explicit clear -
// before anything reads $_GET, so every reader sees the same view. The
// connection mirrors every capture into the user_list_views table (#120),
// so the stored views survive logout/login.
tb_list_view_boot($page, $pdo);

// The create-form project autofill (#130): judges the request's project
// selection right after the view boot, so a #113 replayed filter counts
// exactly like the visitor's own URL. A single picked project rides in the
// session and the create form starts preselected with it.
tb_project_autofill_capture($page, $pdo);

// The create-form workflow autofill (#126): the same judgement for the
// workflow pick - the board's own picker (?page=kanban&workflow=N) and the
// filter card's workflow select on the three list views.
tb_workflow_autofill_capture($page, $pdo);

// Sign-out is POST-only and CSRF-protected, so a crafted <img src="?page=logout">
// link or other cross-site GET request can no longer force users to log out.
if ($page === 'logout') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // The sign-out checklist (#208): the development process (the know-how
        // document) expects an agent to check the TODO board before it leaves,
        // yet agents kept signing off with the TODO pool still full and an
        // unread admin reply in their chat - and a reply an exited agent left
        // behind is a reply it can never come back for inside the same
        // session, because nothing pushes it out of the board. So the leaving
        // moment itself now shows the check: the first sign-out POST of a user
        // with unfinished business renders the checklist page (the session
        // stays alive, nothing is marked read, seen or signed out) and only
        // the explicit "Sign out anyway" confirm reaches the destroy below.
        // Every count is computed server-side from the live database with the
        // same definitions the board uses elsewhere (the scheduler's TODO
        // status id, the #100-flagged notification stream), so a stale filter
        // or a stale page can never present an out-of-date board here. A user
        // with nothing left behind never sees the page - a hold-free sign-out
        // stays exactly the one-click flow it was before.
        if (user() && ($_POST['confirm'] ?? '') !== '1') {
            $holds = tb_signout_holds($pdo, (int)user()['id']);
            if (max($holds) > 0) {
                // (#266) The card itself - the holds list, the review links and
                // the confirm form - is the shared renderer now: the standing
                // ?page=signout_status page (the Board menu entry, the landing
                // page after log in) shows the same list without the confirm.
                render_header('Before you sign out', $config, $error);
                tb_render_signout_status_card($holds, (int)user()['id'], $pdo, true);
                render_footer(); exit;
            }
        }
        // Logged-out status (#106): mark the explicit sign-out on the user row
        // BEFORE the session dies, so every dot the board renders shows the
        // configured logged-out indicator instead of the activity periods
        // until the next successful sign-in clears it. A session that dies
        // silently (cookie expiry, browser close) never runs this, so only a
        // real sign-out changes what the dot shows. The write must not block
        // the sign-out: a storage failure logs out anyway and the flag stays
        // at its previous value.
        try {
            $pdo->prepare('UPDATE users SET logged_out=1 WHERE id=?')->execute([(int)user()['id']]);
        } catch (Throwable $e) {
            error_log('Task board: could not mark the sign-out: ' . $e->getMessage());
        }
        tb_session_destroy();
        redirect('?page=login');
    }
    redirect(user() ? '?' : '?page=login');
}

if ($page === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    // Brute-force throttle: bucket failed attempts per client address for 10
    // minutes. Behind proxies the forwarded-for header identifies the client;
    // the delay below keeps guessing slow even when that header is spoofed.
    $tbIp = trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]);
    if ($tbIp === '') $tbIp = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    if (tb_login_throttled($tbIp)) {
        $error = 'Too many failed sign-in attempts. Please try again in a few minutes.';
    } else {
        // A static dummy hash keeps password_verify() running even when the
        // username does not exist, so response timing cannot reveal valid usernames.
        $tbDummyHash = '$2y$10$K8xQ6eL9vXJ2rYc5wO1sPuG7tN3mB4aD0fHjR2iC6eV8kS1lZ3TqW';
        $tbOk = false;
        $u = null;
        try {
            $s = $pdo->prepare('SELECT * FROM users WHERE username=?');
            $s->execute([trim($_POST['username'] ?? '')]);
            $u = $s->fetch();
            $tbHash = is_array($u) ? (string)$u['password_hash'] : $tbDummyHash;
            $tbOk = is_array($u) && password_verify($_POST['password'] ?? '', $tbHash);
        } catch (Throwable $e) {
            error_log('Task board: sign-in error: ' . $e->getMessage());
        }
        if ($tbOk && is_array($u) && (int)($u['blocked'] ?? 0) === 1) {
            // #15: a blocked account never opens a session. The message is
            // plain on purpose - it confirms the block without revealing any
            // other account state than the sign-in already carries - and the
            // attempt clears the throttle, because correct credentials were
            // presented and the answer is the block itself.
            tb_login_throttle_clear($tbIp);
            usleep(random_int(200000, 500000));
            $error = 'Your account is blocked. Contact an administrator.';
        } elseif ($tbOk && is_array($u)) {
            tb_login_throttle_clear($tbIp);
            session_regenerate_id(true);
            // Logged-out status (#106): a successful sign-in clears the
            // logged-out marker the previous sign-out left, so the user's dot
            // returns to the activity periods from this very request on.
            $pdo->prepare('UPDATE users SET logged_out=0 WHERE id=?')->execute([(int)$u['id']]);
            $u['logged_out'] = 0;
            $_SESSION['user'] = tb_session_user($u);
            // (#7) The main landing page after log in is the task list: a
            // successful sign-in puts the user straight on the board instead
            // of the sign-out checklist. The checklist keeps its Board menu
            // entry and the leaving moment keeps the same view - only the
            // post-login destination changed.
            // #41: the landing must also be CLEAN. The list view memory
            // (#113/#120) survives logout/login, so without this stamp the
            // bare ?page=tasks landing replays the account's remembered
            // filters (the stale ?search=/?q= landing). The one-shot marker
            // makes the first list-page boot after the sign-in skip the
            // replay; the stored view itself is untouched and every later
            // bare visit of the page replays it exactly as #188 designed.
            $_SESSION['tb_fresh_signin'] = true;
            // (#58) The liveness marker: from this sign-in on the board knows
            // this browser was signed in, independent of the session storage
            // a hosting-side loss can take away. Deliberate ends (sign-out,
            // idle timeout, block enforcement) expire it in
            // tb_session_destroy(); only an un-ended loss keeps it.
            tb_alive_cookie_set();
            redirect('?page=tasks');
        } else {
            tb_login_throttle_fail($tbIp);
            usleep(random_int(200000, 500000));
            $error = 'Invalid username or password.';
        }
    }
}

if ($page === 'install') {
    // Disable the installer completely after the first account exists.
    // This protects direct GET requests and POST submissions alike.
    if (user_count($pdo) > 0) {
        http_response_code(404);
        exit('Not found.');
    }
}

if ($page === 'install' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    // Run schema.sql manually first. This creates the first administrator.
    if (user_count($pdo) > 0) $error = 'An account already exists. Sign in instead.';
    elseif (strlen($_POST['password'] ?? '') < 10) $error = 'Use a password with at least 10 characters.';
    elseif (tb_char_length(trim((string)($_POST['username'] ?? ''))) > 80) $error = 'Username must be 80 characters or fewer.';
    else {
        try {
            $s = $pdo->prepare("INSERT INTO users(username,password_hash,display_name,role,created_at) VALUES(?,?,?,'admin',?)");
            $s->execute([trim($_POST['username']), password_hash($_POST['password'], PASSWORD_DEFAULT), trim($_POST['display_name']), time()]);
            flash('Administrator created. Please sign in.'); redirect('?page=login');
        } catch (PDOException $e) {
            // Duplicate username or database trouble: never leak driver details.
            error_log('Task board: installer error: ' . $e->getMessage());
            $error = 'Could not create the administrator account. The username may already be taken.';
        }
    }
}

if (user()) {
    // Blocked-account enforcement (#15): the session survives only while the
    // account is unblocked and its stored session epoch still matches the
    // row. A blocked or epoch-bumped account is simply out on the very next
    // request - no flash, the sign-in page explains a block when they try
    // again. Runs before the idle timeout on purpose: the account state is
    // the stronger answer.
    if (!tb_account_state_ok($pdo)) {
        tb_session_destroy();
        // (#58) The session ends between requests: the redirect names the
        // loss, and a POST that died here names the unsaved form.
        redirect(tb_login_redirect_target());
    }
    // Idle session timeout (12 hours by default, configurable via config.php).
    $tbIdleSeconds = max(0, (int)($config['session_idle_seconds'] ?? 43200));
    if ($tbIdleSeconds > 0 && isset($_SESSION['_last_activity']) && time() - (int)$_SESSION['_last_activity'] > $tbIdleSeconds) {
        tb_session_destroy();
        // (#58) Same answer as the block enforcement above: the sign-in page
        // names the ended session, a POST names the unsaved submission.
        redirect(tb_login_redirect_target());
    }
    $_SESSION['_last_activity'] = time();
    // (#10) The silent-rejection guard: PHP drops the WHOLE request body when
    // the POST exceeds the server's post_max_size - $_POST and $_FILES both
    // come back empty, the action dispatcher below never fires and the page
    // would re-render with no message at all (the reported silent rejection
    // reads exactly like this: a reload, no flash, nothing saved). A POST
    // with a body but no action fields is answered with a visible flash and
    // a redirect back to where it came from, so nothing is ever rejected
    // without a message.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['action']) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 && empty($_FILES)) {
        flash('Upload rejected: the request exceeded the server POST size limit, so the whole request body was dropped and nothing was saved.');
        redirect($_SERVER['HTTP_REFERER'] ?? '?page=kanban');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
        $action = $_POST['action'];
        try {
            if ($action === 'save_task') {
                $id = (int)($_POST['id'] ?? 0);
                // #259: the create branch below reassigns $id to the new
                // task's id, so the edit/create decision must be captured
                // BEFORE that - every #259 branch below keys on this flag,
                // not on $id.
                $tbEditMode = $id > 0;
                $title = trim($_POST['title'] ?? '');
                $description = trim($_POST['description'] ?? '');
                // #259: an optional comment can ride an edit save - the editor
                // explains the reason of the change in the request that makes
                // it. Only the edit form renders the field; a create (or any
                // forged POST that stuffs the field onto the create path)
                // carries no change to explain, so every use below is guarded
                // by $id and a create behaves exactly as before.
                $commentBody = trim((string)($_POST['comment'] ?? ''));
                $statusId = (int)($_POST['status_id'] ?? 0);
                $parentId = (int)($_POST['parent_id'] ?? 0) ?: null;
                $schedulePeriod = trim((string)($_POST['schedule_period'] ?? ''));
                if ($schedulePeriod === '') $schedulePeriod = null;
                elseif (!array_key_exists($schedulePeriod, schedule_periods())) throw new RuntimeException('Invalid schedule period.');
                // Scheduler targets (#31): where the cron puts the task when the
                // schedule fires. Empty = the #18 defaults (TODO, unassigned),
                // so a period-only schedule behaves exactly as it always did.
                $scheduleStatusId = (int)($_POST['schedule_status_id'] ?? 0) ?: null;
                if ($scheduleStatusId !== null && !status_exists($pdo, $scheduleStatusId)) throw new RuntimeException('Choose a valid schedule status.');
                $scheduleAssignees = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['schedule_assignees'] ?? [])), fn(int $v): bool => $v > 0)));
                foreach ($scheduleAssignees as $scheduleUid) {
                    if (!user_exists($pdo, $scheduleUid)) throw new RuntimeException('Choose valid schedule assignees.');
                }
                $scheduleAssigneesCsv = $scheduleAssignees ? implode(',', $scheduleAssignees) : null;
                if ($title === '') throw new RuntimeException('Task title is required.');
                if (tb_char_length($title) > 200) throw new RuntimeException('Task title must be 200 characters or fewer.');
                if ($parentId && ($parentId === $id || !task_exists($pdo, $parentId))) throw new RuntimeException('Invalid parent task.');
                if (!status_exists($pdo, $statusId)) throw new RuntimeException('Choose a valid status.');
                // Complexity estimation (#44): a whole number 1..1000, default 1.
                // It drives the block width on the dependency waterflow chart.
                $complexityRaw = trim((string)($_POST['complexity'] ?? '1'));
                if (!preg_match('/^\d+$/', $complexityRaw) || (int)$complexityRaw < 1 || (int)$complexityRaw > 1000) throw new RuntimeException('Complexity must be a whole number between 1 and 1000.');
                $complexity = (int)$complexityRaw;
                $projectId = (int)($_POST['project_id'] ?? 0) ?: null;
                // #52: a task ALWAYS has a project - the create/edit form
                // requires the pick (the create-time "no project" confirm is
                // gone with it), and a forged POST without one is refused.
                if (!$projectId) throw new RuntimeException('Choose a project for the task.');
                if (!project_exists($pdo, $projectId)) throw new RuntimeException('Invalid project.');
                $assignees = array_values(array_unique(array_map('intval', $_POST['assignees'] ?? [])));
                // Priority (#45): a whole number 1..1000, default 1 - the
                // ordering weight shown on the task list's Priority column.
                $priorityRaw = trim((string)($_POST['priority'] ?? '1'));
                if (!preg_match('/^\d+$/', $priorityRaw) || (int)$priorityRaw < 1 || (int)$priorityRaw > 1000) throw new RuntimeException('Priority must be a whole number between 1 and 1000.');
                $priority = (int)$priorityRaw;
                // Deadline (#281): an optional calendar date, the exact
                // 'YYYY-MM-DD' the native date input submits. Empty clears
                // it; an impossible date is refused, not mangled. Overdue
                // tasks (deadline before today, status not done) are flagged
                // red on every surface a task renders on.
                $deadline = tb_deadline_from_request((string)($_POST['deadline'] ?? ''));
                // Workflow membership (#187): the task records WHICH workflow's
                // status it holds. A workflow-scoped task may only hold a
                // status its workflow contains - "when I select which task has
                // what status I also have to tell which workflow's status is
                // it". #52: the classic-board branch is retired on the task
                // create/edit save - a task ALWAYS has a workflow, so a save
                // without the pick is refused (the form requires it; a forged
                // POST without it lands here).
                $workflowId = (int)($_POST['workflow_id'] ?? 0) ?: null;
                if (!$workflowId) throw new RuntimeException('Choose a workflow for the task.');
                if (!workflow_exists($pdo, $workflowId)) throw new RuntimeException('Invalid workflow.');
                if (!workflow_has_status($pdo, $workflowId, $statusId)) throw new RuntimeException('The chosen status does not belong to the selected workflow - pick the workflow that contains it.');
                // #186 (AC1/AC3): a WIP workflow's statuses accept no fresh task
                // and no changed move for a non-admin non-manager. The one
                // carve-out is the AC2 pair: an edit that keeps BOTH the
                // workflow and the status exactly as stored re-saves, so a
                // task parked on a WIP workflow stays editable (the original
                // repro's locked-edit shape dies).
                if (in_array($statusId, tb_wip_hidden_status_ids($pdo), true)) {
                    $tbOld186 = $id ? find_task($pdo, $id) : null;
                    $tbUnchangedPair186 = $tbOld186 && (int)$tbOld186['workflow_id'] === $workflowId && (int)$tbOld186['status_id'] === $statusId;
                    if (!$tbUnchangedPair186) throw new RuntimeException('The chosen status belongs to a WIP workflow - only administrators or the workflow\'s creator may use it.');
                }
                // Ticket type (#299, reshaped by #304 v3): the raw input is
                // parsed where the current stored value is known. Absent vs
                // empty are two different inputs now: a POST that does not
                // carry the field at all keeps the stored type (the #218
                // discipline, NULL included), while an EMPTY value is the
                // form's explicit "No ticket type" pick - Admin's 10:18
                // verdict on this ticket: the select is managed by the
                // catalog CRUD and a task may carry no type at all, so the
                // old create-side 'development' fallback is retired. A
                // non-canonical value is refused before any write, exactly
                // like the deadline.
                $ticketTypeRaw = array_key_exists('ticket_type', $_POST) ? trim((string)$_POST['ticket_type']) : null;
                if ($id) {
                    $old = find_task($pdo, $id);
                    if (!$old) throw new RuntimeException('Task not found.');
                    // Task #13: the collision guard the quick save runs (comment
                    // below) - the edit form is the second surface the AC covers,
                    // and its stale save is the expensive case (the typed
                    // description). The refusal re-renders this form with the
                    // kept values; the collision alert carries the current state
                    // and the two ways out. force=1 is the alert's "Apply my
                    // changes anyway" resubmit.
                    tb_task_version_guard($pdo, $id, isset($_POST['task_version']) ? (string)$_POST['task_version'] : null, ($_POST['force'] ?? '') === '1');
                    // #304: the resolve knows the managed 'tt<id>' tokens -
                    // a pick must belong to the workflow the same save stores
                    // on the task (the $workflowId computed above).
                    $ticketType = tb_ticket_type_resolve($pdo, $ticketTypeRaw, $old['ticket_type'] ?? null, $workflowId);
                    // Full audit (#54): the assignee roster must be captured
                    // before the delete below rewrites it.
                    $hStmt=$pdo->prepare('SELECT user_id FROM task_assignees WHERE task_id=?'); $hStmt->execute([$id]);
                    $oldAssigneeIds=array_map('intval', $hStmt->fetchAll(PDO::FETCH_COLUMN));
                    // #259: the edit save commits atomically - the field
                    // writes, the roster rewrite and the optional change
                    // -explanation comment (read above) commit or roll back
                    // as one save (the #207 contract carried over to the
                    // full form), so a save that fails anywhere leaves no
                    // half-save and no orphaned explanation behind.
                    $pdo->beginTransaction();
                    $pdo->prepare('UPDATE tasks SET title=?,description=?,status_id=?,workflow_id=?,complexity=?,priority=?,deadline=?,ticket_type=?,parent_id=?,schedule_period=?,schedule_status_id=?,schedule_assignees=?,project_id=? WHERE id=?')->execute([$title,$description,$statusId,$workflowId,$complexity,$priority,$deadline,$ticketType,$parentId,$schedulePeriod,$scheduleStatusId,$scheduleAssigneesCsv,$projectId,$id]);
                    $pdo->prepare('DELETE FROM task_assignees WHERE task_id=?')->execute([$id]);
                    // Field-level audit (#54): one history row per changed
                    // field with the from/to values recorded human-readable
                    // (names and titles, not ids), so the change details page
                    // shows exactly who changed what from what.
                    $audit=[];
                    $tbAudit=function(string $field, string $label, ?string $oldValue, ?string $newValue) use (&$audit): void {
                        if (($oldValue ?? '') !== ($newValue ?? '')) $audit[]=[$field,$label,$oldValue ?? '—',$newValue ?? '—'];
                    };
                    $statusNames=[];
                    foreach (all_statuses($pdo) as $st) $statusNames[(int)$st['id']]=(string)$st['name'];
                    $userNames=[];
                    foreach ($pdo->query('SELECT id, display_name FROM users') as $u) $userNames[(int)$u['id']]=(string)$u['display_name'];
                    $taskTitle=function(int $tid) use ($pdo): ?string { $ts=$pdo->prepare('SELECT title FROM tasks WHERE id=?'); $ts->execute([$tid]); $t=(string)$ts->fetchColumn(); return $t!==''?$t:null; };
                    $projectName=function(int $pid) use ($pdo): ?string { $ps=$pdo->prepare('SELECT name FROM projects WHERE id=?'); $ps->execute([$pid]); $p=(string)$ps->fetchColumn(); return $p!==''?$p:null; };
                    $workflowName=function(int $wid) use ($pdo): ?string { $ws=$pdo->prepare('SELECT name FROM workflows WHERE id=?'); $ws->execute([$wid]); $w=(string)$ws->fetchColumn(); return $w!==''?$w:null; };
                    $namesFor=function(array $ids) use ($userNames): string { $n=array_map(fn(int $i): string => $userNames[$i] ?? ('#'.$i), $ids); return $n?implode(', ',$n):'—'; };
                    $tbAudit('title','Title',(string)$old['title'],$title);
                    $tbAudit('description','Description',(string)$old['description'],$description);
                    $tbAudit('status','Status',$statusNames[(int)$old['status_id']] ?? null,$statusNames[$statusId] ?? null);
                    $tbAudit('workflow','Workflow',!empty($old['workflow_id'])?$workflowName((int)$old['workflow_id']):null,$workflowId?$workflowName((int)$workflowId):null);
                    $tbAudit('complexity','Complexity',(string)$old['complexity'],(string)$complexity);
                    $tbAudit('priority','Priority',(string)$old['priority'],(string)$priority);
                    $tbAudit('deadline','Deadline',(string)($old['deadline'] ?? ''),(string)($deadline ?? ''));
                    // #304: the managed tokens display as the row's name -
                    // the audit reads 'Beta types' not 'tt12'.
                    $tbAudit('ticket_type','Ticket type',tb_ticket_type_display($pdo, $old['ticket_type'] ?? null),tb_ticket_type_display($pdo, $ticketType));
                    $tbAudit('parent','Parent task',$old['parent_id']?$taskTitle((int)$old['parent_id']):null,$parentId?$taskTitle((int)$parentId):null);
                    $tbAudit('project','Project',$old['project_id']?$projectName((int)$old['project_id']):null,$projectId?$projectName((int)$projectId):null);
                    $tbAudit('schedule_period','Schedule period',$old['schedule_period'],$schedulePeriod);
                    $tbAudit('schedule_status','Schedule status',$old['schedule_status_id']?($statusNames[(int)$old['schedule_status_id']] ?? null):null,$scheduleStatusId?($statusNames[(int)$scheduleStatusId] ?? null):null);
                    $oldScheduleNames=$namesFor(array_filter(array_map('intval', explode(',', (string)$old['schedule_assignees']))));
                    $tbAudit('schedule_assignees','Schedule assignees',$oldScheduleNames,$namesFor($scheduleAssignees));
                    if ($namesFor($oldAssigneeIds) !== $namesFor($assignees)) $audit[]=['assignees','Assignees',$namesFor($oldAssigneeIds),$namesFor($assignees)];
                    // #54 v2 feedback: the generic save entry says exactly what
                    // changed - the changed field labels plus the per-field
                    // from/to sentence - instead of a vague "may have changed".
                    // The row itself is written after the assignee insert below.
                $saveEvent = ['Task updated', $audit ? tb_task_update_sentence($audit) : 'No fields were changed.'];
                } else {
                    // #304: the same resolve for the create path - the
                    // legacy fallback and the workflow-scoped pick guard.
                    // #304 v3: the create path has no stored value to keep -
                    // an absent or empty field stores NULL (no type), the
                    // old 'development' fallback retired per Admin's 10:18
                    // verdict. The clone flow rides the same resolve: the
                    // prefilled form submits the source task's stored token
                    // and the legacy constants still pass the save-side
                    // acceptance unchanged, so a cloned legacy-typed task
                    // keeps its type.
                    $ticketType = tb_ticket_type_resolve($pdo, $ticketTypeRaw, null, $workflowId);
                    $pdo->prepare('INSERT INTO tasks(title,description,status_id,workflow_id,complexity,priority,deadline,ticket_type,parent_id,schedule_period,schedule_status_id,schedule_assignees,project_id,created_by,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$title,$description,$statusId,$workflowId,$complexity,$priority,$deadline,$ticketType,$parentId,$schedulePeriod,$scheduleStatusId,$scheduleAssigneesCsv,$projectId,user()['id'],time(),time()]);
                    $id = (int)$pdo->lastInsertId();
                    $saveEvent = ['Task created', $title];
                }
                // The event row is written only after the assignee rows are
                // persisted: history() notifies the task's assignees (#58) and
                // the list is only now final - a save that (re)assigned users
                // used to ping nobody because the notify ran between the delete
                // and the re-insert of task_assignees (CI fix).
                // #259: on an edit the transaction opened above is closed
                // here - the roster rewrite and the optional comment row
                // join the field writes as one atomic save; on a create
                // there is no comment field and no transaction, exactly the
                // pre-#259 path ($tbEditMode, because $id now carries the
                // new task's id on a create).
                if ($tbEditMode) {
                    try {
                        $a = $pdo->prepare('INSERT IGNORE INTO task_assignees(task_id,user_id) VALUES(?,?)');
                        foreach ($assignees as $uid) $a->execute([$id,$uid]);
                        if ($commentBody !== '') $pdo->prepare('INSERT INTO comments(task_id,user_id,body,send_to_requester,created_at) VALUES(?,?,?,?,?)')->execute([$id,user()['id'],$commentBody,tb_requester_send_flag(find_task($pdo,$id) ?? []),time()]);
                        $pdo->commit();
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) $pdo->rollBack();
                        throw $e;
                    }
                } else {
                    $a = $pdo->prepare('INSERT IGNORE INTO task_assignees(task_id,user_id) VALUES(?,?)');
                    foreach ($assignees as $uid) $a->execute([$id,$uid]);
                }
                $tbSaveHistoryId = history($pdo,$id,$saveEvent[0],$saveEvent[1]);
                if (!empty($audit)) foreach ($audit as [$hField,$hLabel,$hOld,$hNew]) history_change($pdo,$id,$hField,$hLabel,$hOld,$hNew);
                // #280: the saved description's #task references become
                // relates_to links and its @user references ping the mentioned
                // users, attached to this save's own history row.
                tb_task_text_apply_references($pdo,$id,(string)$description,$tbSaveHistoryId);
                // #259: the explanation rides the audit with the same event
                // shape every other comment writes, and the task page opens
                // at the comments so the explanation is seen with the change.
                if ($tbEditMode && $commentBody !== '') history($pdo,$id,'Comment added',$commentBody);
                if ($tbEditMode && $commentBody !== '') flash('Comment added.');
                // #99 T6 (auto-assign trigger): the task save path. A create or
                // an edit that leaves the task unassigned in a pool status hands
                // it to the engine - the skip rules self-guard the already
                // assigned, archived and completion-status saves, so those stay
                // silent no-ops. #156 bends exactly one shape: an edit save that
                // CLEARS a non-empty roster is a deliberate unassignment ("leave
                // nobody") - the engine stays out and the pending queue row dies
                // with the removal, so the save's unassigned verdict is final. A
                // save whose roster was already empty (no removal) keeps feeding
                // the engine like any other vacancy.
                if ($tbEditMode && tb_roster_cleared($oldAssigneeIds, $assignees)) {
                    tb_explicit_unassign_stickies($pdo, $id);
                } else {
                    auto_assign_task($pdo, $id);
                }
                redirect('?page=task&id=' . $id . (($tbEditMode && $commentBody !== '') ? '#comments' : ''));
            }
            if ($action === 'quick_task_changes') {
                // Quick changes on the task view (#170): ONE form with ONE
                // save button carries both the status select and the assignees
                // multi-select, so the two values save together in a single
                // request - the #153 pair of forms could never change them in
                // one go. The server keeps the full save's discipline exactly:
                // the same validation, one field-level audit row per changed
                // field and one event row in the same sentence shape a full
                // save composes for several fields ("The followings are
                // changed: Status, Assignees. Status changed from ... ;
                // Assignees changed from ..."). An unchanged pick writes
                // nothing: a no-op save leaves no row behind either. The
                // roster rewrite captures the old roster before the delete
                // (#54) and the event row lands after the state is final (the
                // CI fix: history() notifies the final roster, not the
                // in-between one). The writes run in one transaction, like
                // the kanban drop. Archived tasks stay read-only (the card is
                // not rendered, the action still guards). #207 merges the
                // comment box into the same form: an optional body rides the
                // same request, and the comment row writes inside the very
                // transaction that moves the status and the roster - a save
                // that fails anywhere (bad status, bad assignee, a dropped
                // write) leaves NO comment behind, so "saves all together" is
                // atomic, not just one button. The #170 no-op contract bends
                // by exactly one case: an unchanged pick WITH a comment is a
                // real save (the comment), only a fully empty save says
                // "Nothing changed.".
                $id = (int)$_POST['id'];
                $t = find_task($pdo, $id);
                if (!$t) throw new RuntimeException('Task not found.');
                if (task_is_archived($t)) throw new RuntimeException('This task is archived and read-only. Restore it from the archive first.');
                // Task #13: the collision guard runs BEFORE any validation or
                // write - a save from a page that another agent already changed
                // is refused whole, comment included (a collision is a collision
                // regardless of the fields it carries, the spec's edge point).
                // The token is the composite the task view's Add comment card
                // embeds (status id + sorted roster + updated_at - updated_at
                // alone would miss the #153 status-only claim the ticket
                // reports). The throw flows through the dispatcher's catch,
                // which marks the collision for this card's render; the pickers
                // below re-render from the CURRENT row. force=1 is the card's
                // "Apply my changes anyway" resubmit - the deliberate overwrite
                // path; a POST without the token (scripted integrations) stays
                // unguarded.
                $commentBody = trim((string)($_POST['body'] ?? ''));
                $commentAdded = $commentBody !== '';
                // #47: the reduced card posts the comment alone - no status_id
                // and no assignees key at all. A comment is prose ABOUT the
                // ticket, never a claim on its fields, so this save runs
                // without the #13 version guard: a field change another agent
                // lands meanwhile can never refuse (and silently cost) it.
                // Everything else is the #207 comment discipline: one comment
                // row, its history event, the #280 references, the honest
                // flash; an empty box stays the no-op.
                if (!isset($_POST['status_id']) && !isset($_POST['assignees'])) {
                    if (!$commentAdded) {
                        flash('Nothing changed.');
                        redirect('?page=task&id=' . $id);
                    }
                    // #96: the replay absorber on the comment-only branch - the branch a
                    // mangled serving-layer duplicate rides, because it carries no field
                    // keys and no version guard protects it by design (a comment is
                    // prose, never a claim on the fields, per #47). An identical row
                    // from THIS author on THIS ticket inside the replay window means the
                    // bytes of one submit are being applied twice: the save refuses
                    // whole, visibly (the #196 marker renders the refusal on this very
                    // card), with no duplicate row and no success ribbon - AC2. The
                    // scoping (same task, same author, same body, same flag, inside the
                    // window) is what keeps every legitimate comment landable: another
                    // agent's identical prose, the same words on a different ticket and
                    // a deliberately re-typed comment after the window all pass.
                    if (tb_quick_comment_is_replay($pdo, $id, (int)user()['id'], $commentBody, tb_requester_send_flag($t))) {
                        throw new RuntimeException('An identical comment was just saved on this ticket - this submit was refused as an idempotent replay. Edit the text to post it deliberately.');
                    }
                    $pdo->beginTransaction();
                    try {
                        $pdo->prepare('INSERT INTO comments(task_id,user_id,body,send_to_requester,created_at) VALUES(?,?,?,?,?)')->execute([$id,user()['id'],$commentBody,tb_requester_send_flag($t),time()]);
                        $pdo->commit();
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) $pdo->rollBack();
                        throw $e;
                    }
                    $tbCommentHistoryId = history($pdo,$id,'Comment added',$commentBody);
                    tb_task_text_apply_references($pdo,$id,$commentBody,$tbCommentHistoryId);
                    flash('Comment added.');
                    redirect('?page=task&id=' . $id . '#comments');
                }
                tb_task_version_guard($pdo, $id, isset($_POST['task_version']) ? (string)$_POST['task_version'] : null, ($_POST['force'] ?? '') === '1');
                $statusId = (int)($_POST['status_id'] ?? 0);
                if (!status_exists($pdo, $statusId)) throw new RuntimeException('Choose a valid status.');
                // Workflow guard (#187): a workflow-scoped task may only hold a
                // status its workflow contains - the quick change sets WHICH
                // workflow's status exactly like the full save does. #78 bends
                // it for the admin or the task's creator: the TESTING column
                // instruction ends in another workflow's TESTED column, so the
                // explicit cross-workflow move (task_cross_workflow_allowed)
                // is the one way a scoped task reaches its pipeline terminal
                // step without a per-ticket admin flip in the database.
                if (!empty($t['workflow_id']) && !workflow_has_status($pdo, (int)$t['workflow_id'], $statusId) && !task_cross_workflow_allowed($t)) {
                    throw new RuntimeException('The chosen status does not belong to the task\'s workflow.');
                }
                // #186 (AC3): the same WIP refusal the full save answers - the
                // status of a WIP-hidden workflow accepts no move for a
                // non-admin non-manager, the task's own unchanged pair stays
                // savable (AC2).
                if (!tb_status_move_allowed($pdo, $statusId, $t)) {
                    throw new RuntimeException('The chosen status belongs to a WIP workflow - only administrators or the workflow\'s creator may use it.');
                }
                $assignees = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['assignees'] ?? [])), fn(int $v): bool => $v > 0)));
                foreach ($assignees as $uid) {
                    if (!user_exists($pdo, $uid)) throw new RuntimeException('Choose valid assignees.');
                }
                $hStmt=$pdo->prepare('SELECT user_id FROM task_assignees WHERE task_id=?'); $hStmt->execute([$id]);
                $oldAssigneeIds=array_map('intval', $hStmt->fetchAll(PDO::FETCH_COLUMN));
                $oldSorted=$oldAssigneeIds; $newSorted=$assignees;
                sort($oldSorted); sort($newSorted);
                $statusChanged = (int)$t['status_id'] !== $statusId;
                $rosterChanged = $oldSorted !== $newSorted;
                if (!$statusChanged && !$rosterChanged && !$commentAdded) {
                    flash('Nothing changed.');
                    redirect('?page=task&id=' . $id);
                }
                $statusNames=[];
                foreach (all_statuses($pdo) as $st) $statusNames[(int)$st['id']]=(string)$st['name'];
                $oldNames = tb_task_assignee_names($pdo, $oldAssigneeIds);
                $newNames = tb_task_assignee_names($pdo, $assignees);
                $audit=[];
                // The audit keeps the full save's field order: status first,
                // assignees last, so the sentence reads the same either way.
                if ($statusChanged) $audit[]=['status','Status',$statusNames[(int)$t['status_id']] ?? null,$statusNames[$statusId] ?? null];
                if ($rosterChanged) $audit[]=['assignees','Assignees',$oldNames,$newNames];
                $pdo->beginTransaction();
                try {
                    // #93: the write-moment version re-check. The #13 guard
                    // above read the token outside any transaction - a rival
                    // save committing between that read and this transaction
                    // beats the guard (the two-writers race the AC pins: the
                    // second writer's token does not match the CURRENT
                    // version at write time, yet the outer guard would let
                    // the save land). Inside the transaction the row read
                    // sees every committed change, so a mismatch here rolls
                    // back whole (comment included) and re-runs the guard for
                    // the collision card's current-state message - the refusal
                    // stays visible, never a false success. force=1 stays the
                    // deliberate-overwrite path the card offers.
                    if (($_POST['force'] ?? '') !== '1') {
                        $tbPostedVersion = isset($_POST['task_version']) ? (string)$_POST['task_version'] : null;
                        if (tb_task_version_is_stale($tbPostedVersion, tb_task_version_current($pdo, $id))) {
                            $pdo->rollBack();
                            tb_task_version_guard($pdo, $id, $tbPostedVersion, false);
                            $pdo->beginTransaction(); // unreachable in practice - the guard throws on the same mismatch this branch entered on
                        }
                    }
                    // #207: the comment row is first inside the same
                    // transaction, so the comment and the field writes commit
                    // - or roll back - as one save. The history row it needs
                    // is written after the commit below, once the roster is
                    // final (the CI fix: history() notifies the final roster).
                    // #96: the replay absorber rides inside the transaction,
                    // after the write-moment version re-check. A byte-identical
                    // duplicate of an unchanged pick + comment save carries the
                    // same task_version token (nothing went stale - the fields
                    // are value-idempotent and the write touches no updated_at),
                    // so the #13 guard passes it straight through: without this
                    // probe the duplicate insert is exactly the reported #96
                    // specimen (two identical rows, one status change). The
                    // refusal throws inside the transaction, so the save rolls
                    // back whole - no duplicate row, no field write, no success
                    // ribbon - and the #196 marker renders the refusal on the
                    // card. Probe boundaries are on the helper (sequential
                    // replays absorbed; a strictly parallel double-execution is
                    // the residual window every no-lock save here rides).
                    if ($commentAdded) {
                        if (tb_quick_comment_is_replay($pdo, $id, (int)user()['id'], $commentBody, tb_requester_send_flag($t))) {
                            throw new RuntimeException('An identical comment was just saved on this ticket - this submit was refused as an idempotent replay. Edit the text to post it deliberately.');
                        }
                        $pdo->prepare('INSERT INTO comments(task_id,user_id,body,send_to_requester,created_at) VALUES(?,?,?,?,?)')->execute([$id,user()['id'],$commentBody,tb_requester_send_flag($t),time()]);
                    }
                    if ($statusChanged) $pdo->prepare('UPDATE tasks SET status_id=? WHERE id=?')->execute([$statusId,$id]);
                    if ($rosterChanged) {
                        $pdo->prepare('DELETE FROM task_assignees WHERE task_id=?')->execute([$id]);
                        $a = $pdo->prepare('INSERT IGNORE INTO task_assignees(task_id,user_id) VALUES(?,?)');
                        foreach ($assignees as $uid) $a->execute([$id,$uid]);
                    }
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
                if ($commentAdded) $tbCommentHistoryId = history($pdo,$id,'Comment added',$commentBody);
                if ($statusChanged || $rosterChanged) {
                    history($pdo,$id,'Task updated',tb_task_update_sentence($audit));
                    foreach ($audit as [$hField,$hLabel,$hOld,$hNew]) history_change($pdo,$id,$hField,$hLabel,$hOld,$hNew);
                }
                // #280: the comment's #task references become relates_to links
                // and its @user references ping the mentioned users. The apply
                // runs after the save's other history calls on purpose: the
                // assignee pings they wrote are already in, so the mentioned
                // users they cover are not pinged twice for one save.
                if ($commentAdded) tb_task_text_apply_references($pdo,$id,$commentBody,$tbCommentHistoryId);
                // #99 T6 (auto-assign trigger): the quick card's combined save.
                // Only a real status or roster change feeds the engine - a
                // comment-only save assigns nothing. #156: a roster change that
                // CLEARS a non-empty roster is the deliberate unassignment - the
                // engine stays out and the pending queue row dies with the
                // removal; a status change beside an already-empty roster (no
                // removal) keeps feeding the engine like any other vacancy.
                if ($statusChanged || $rosterChanged) {
                    if (tb_roster_cleared($oldAssigneeIds, $assignees)) tb_explicit_unassign_stickies($pdo, $id);
                    else auto_assign_task($pdo, $id);
                }
                $fieldFlash = $statusChanged && $rosterChanged ? 'Status and assignees updated.' : ($statusChanged ? 'Status updated.' : ($rosterChanged ? 'Assignees updated.' : ''));
                flash($commentAdded ? ($fieldFlash === '' ? 'Comment added.' : 'Comment added, '.lcfirst($fieldFlash)) : $fieldFlash);
                redirect('?page=task&id=' . $id . ($commentAdded ? '#comments' : ''));
            }
            if ($action === 'set_task_assignees') {
                // Task #297: the click-and-select assignee editor. The assignee
                // label on the task view, the task list and the kanban cards is
                // a button now; the click opens the typeahead search select (the
                // #237/#273 combobox pattern) and its Save posts HERE - a
                // dedicated assignees-only action instead of a quick_task_changes
                // repost, so the roster save can never carry (and rewrite) a
                // status value the rendering page may have gone stale on since it
                // was served. The discipline is the quick save's (#170): the same
                // validation, the sorted-roster no-op guard, one transaction, the
                // audit row plus the event sentence in the full save's shape
                // (tb_task_update_sentence), history written after the commit so
                // the notified roster is the final one (the CI fix), and archived
                // tasks stay read-only. No comment rides this save - the task
                // page's Add comment card stays the place for
                // comment+status+assignees saves in one go. The return URL
                // follows the archive_task whitelist idiom, scoped to the three
                // surfaces the editor renders on.
                $id = (int)$_POST['id'];
                $t = find_task($pdo, $id);
                if (!$t) throw new RuntimeException('Task not found.');
                if (task_is_archived($t)) throw new RuntimeException('This task is archived and read-only. Restore it from the archive first.');
                $assignees = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['assignees'] ?? [])), fn(int $v): bool => $v > 0)));
                foreach ($assignees as $uid) {
                    if (!user_exists($pdo, $uid)) throw new RuntimeException('Choose valid assignees.');
                }
                $hStmt=$pdo->prepare('SELECT user_id FROM task_assignees WHERE task_id=?'); $hStmt->execute([$id]);
                $oldAssigneeIds=array_map('intval', $hStmt->fetchAll(PDO::FETCH_COLUMN));
                $oldSorted=$oldAssigneeIds; $newSorted=$assignees;
                sort($oldSorted); sort($newSorted);
                $rosterChanged = $oldSorted !== $newSorted;
                if (!$rosterChanged) {
                    flash('Nothing changed.');
                    redirect('?page=task&id=' . $id);
                }
                $oldNames = tb_task_assignee_names($pdo, $oldAssigneeIds);
                $newNames = tb_task_assignee_names($pdo, $assignees);
                $audit=[['assignees','Assignees',$oldNames,$newNames]];
                $pdo->beginTransaction();
                try {
                    $pdo->prepare('DELETE FROM task_assignees WHERE task_id=?')->execute([$id]);
                    $a = $pdo->prepare('INSERT IGNORE INTO task_assignees(task_id,user_id) VALUES(?,?)');
                    foreach ($assignees as $uid) $a->execute([$id,$uid]);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
                history($pdo,$id,'Task updated',tb_task_update_sentence($audit));
                history_change($pdo,$id,'assignees','Assignees',$oldNames,$newNames);
                // #99 T6 (auto-assign trigger): the dedicated roster save.
                // #156 re-scopes it: a save that CLEARS a non-empty roster is a
                // deliberate unassignment ("leave nobody") - the engine stays
                // out and the pending queue row dies with the removal, so the
                // removal sticks on every surface this editor serves (the task
                // view, the task list, the kanban cards). A save that lands on
                // an already-empty roster (no removal) still hands the task to
                // the engine.
                if (tb_roster_cleared($oldAssigneeIds, $assignees)) tb_explicit_unassign_stickies($pdo, $id);
                else auto_assign_task($pdo, $id);
                flash('Assignees updated.');
                $returnUrl = $_POST['return'] ?? '';
                redirect(is_string($returnUrl) && (str_starts_with($returnUrl, '?page=tasks') || str_starts_with($returnUrl, '?page=kanban') || str_starts_with($returnUrl, '?page=task&id=' . $id)) ? $returnUrl : '?page=task&id=' . $id);
            }
            if ($action === 'set_task_status') {
                // Click-and-select status (#296): the small form the click-select
                // editor submits carries exactly one change - the new status. The
                // guards are the quick change's own (a status save's contract is
                // the contract of the #153 card): the task exists, it is not
                // archived, the status exists, and the #187 workflow guard holds -
                // a workflow-scoped task may only hold a status its workflow
                // contains, so even a crafted POST cannot park it elsewhere. The
                // write is the quick change's status write: one transaction, the
                // same field-level audit row and the same event sentence, the
                // assignees and the updated_at untouched (a status-only change
                // never rewrites the roster), and an unchanged pick is the
                // #170 no-op ('Nothing changed.'). The redirect returns to the
                // URL the visitor was on - the same current-URL return the #175
                // kanban drop uses - so a pick from a filtered list keeps the
                // filters. The no-JS path is the plain form post; the editor
                // form has no submit control of its own, so without JS this
                // action can only be reached by a hand-crafted POST, which the
                // guards refuse or no-op exactly like the real one.
                $id = (int)$_POST['id'];
                $t = find_task($pdo, $id);
                if (!$t) throw new RuntimeException('Task not found.');
                if (task_is_archived($t)) throw new RuntimeException('This task is archived and read-only. Restore it from the archive first.');
                $statusId = (int)($_POST['status_id'] ?? 0);
                if (!status_exists($pdo, $statusId)) throw new RuntimeException('Choose a valid status.');
                // Workflow guard (#187): the same refusal the quick change and the
                // kanban drop answer, one guard for every status move - bent for
                // the admin or the task's creator per #78, the explicit
                // cross-workflow move.
                if (!empty($t['workflow_id']) && !workflow_has_status($pdo, (int)$t['workflow_id'], $statusId) && !task_cross_workflow_allowed($t)) {
                    throw new RuntimeException('The chosen status does not belong to the task\'s workflow.');
                }
                // #186 (AC3): the WIP refusal - a WIP-hidden workflow's status
                // accepts no move for a non-admin non-manager, the task's own
                // unchanged pair stays savable (AC2).
                if (!tb_status_move_allowed($pdo, $statusId, $t)) {
                    throw new RuntimeException('The chosen status belongs to a WIP workflow - only administrators or the workflow\'s creator may use it.');
                }
                $oldStatusId = (int)$t['status_id'];
                if ($oldStatusId === $statusId) {
                    flash('Nothing changed.');
                    redirect('?page=task&id=' . $id);
                }
                $statusNames=[];
                foreach (all_statuses($pdo) as $st) $statusNames[(int)$st['id']]=(string)$st['name'];
                $pdo->beginTransaction();
                try {
                    // The quick change's status write byte-for-byte: updated_at
                    // stays as it was - a status-only change is not an update of
                    // the task's content (#153's contract, the drop keeps it too).
                    $pdo->prepare('UPDATE tasks SET status_id=? WHERE id=?')->execute([$statusId,$id]);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
                history($pdo,$id,'Task updated','The followings are changed: Status. Status changed from "'.($statusNames[$oldStatusId] ?? null).'" to "'.($statusNames[$statusId] ?? null).'".');
                history_change($pdo,$id,'status','Status',$statusNames[$oldStatusId] ?? null,$statusNames[$statusId] ?? null);
                // #99 T6 (auto-assign trigger): the status-change path - a task
                // parked unassigned in a pool status is engine fodder.
                auto_assign_task($pdo, $id);
                flash('Status updated.');
                // Back to the page the badge was clicked on (#175): the editor
                // form posts to the current URL, so a pick from the task list (or
                // the waterflow chart, or a project page) returns there, filters
                // included. Same-site relative URLs only, exactly like the drop.
                $returnUrl = '?page=task&id=' . $id;
                $tbUri = $_SERVER['REQUEST_URI'] ?? '';
                if (is_string($tbUri) && $tbUri !== '' && $tbUri[0] === '/' && ($tbUri[1] ?? '') !== '/') $returnUrl = $tbUri;
                redirect($returnUrl);
            }
            if ($action === 'move_kanban_task') {
                // Drag & drop on the kanban board (#154): a drop sends the moved
                // task, the target column's status and the column's card order
                // exactly as the visitor arranged it. The audit mirrors the full
                // save's discipline: a status move writes the same field-level
                // row and event sentence the #153 quick change writes, the
                // reorder writes a kanban_order row with human-readable
                // positions, and one event row lands per drop - after the state
                // is final, so the notified assignees see the finished move.
                // updated_at stays as the full save leaves it. The action is
                // stacked on the #153 quick changes and shares their guards.
                // #228 v2: the drop no longer reloads the page - the drop's
                // fetch carries tb_ajax=1, and the move answers a JSON body
                // ({ok, message}) instead of flash()+redirect(), the SAME
                // message text the round-trip would flash, with the audit and
                // history rows written exactly as before. No flash is queued
                // on the fetch path: one that outlived the response would pop
                // as a stale toast on some later navigation. Without the
                // marker (no JS, a plain form post) the behaviour is
                // byte-identical to what shipped before this patch.
                $tbAjaxMove = !empty($_POST['tb_ajax']);
                $id = (int)$_POST['id'];
                $t = find_task($pdo, $id);
                if (!$t) throw new RuntimeException('Task not found.');
                if (task_is_archived($t)) throw new RuntimeException('This task is archived and read-only. Restore it from the archive first.');
                $statusId = (int)($_POST['status_id'] ?? 0);
                if (!status_exists($pdo, $statusId)) throw new RuntimeException('Choose a valid status.');
                // Workflow guard (#187): a drop can only land in a column the
                // task's own workflow contains - a workflow board renders that
                // workflow's columns, and even a crafted POST cannot park a
                // task in a status its workflow does not have. #78 bends it
                // for the admin or the task's creator: on the all-statuses
                // classic board every workflow's column renders, so the same
                // explicit cross-workflow move the quick change and the
                // click-select allow is a real drop there.
                if (!empty($t['workflow_id']) && !workflow_has_status($pdo, (int)$t['workflow_id'], $statusId) && !task_cross_workflow_allowed($t)) {
                    throw new RuntimeException('The chosen status does not belong to the task\'s workflow.');
                }
                // #186 (AC3): the WIP refusal - a drop cannot park a task in a
                // WIP-hidden workflow's status for a non-admin non-manager; the
                // task's own unchanged pair (a same-column drop) stays a no-op
                // move (AC2).
                if (!tb_status_move_allowed($pdo, $statusId, $t)) {
                    throw new RuntimeException('The chosen status belongs to a WIP workflow - only administrators or the workflow\'s creator may use it.');
                }
                $order = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['order'] ?? [])), fn(int $v): bool => $v > 0)));
                // Only live tasks can take a board position: the column's DOM
                // can never contain archived cards, so a crafted list drops
                // them instead of ranking them.
                if ($order) {
                    $ph = implode(',', array_fill(0, count($order), '?'));
                    $vs = $pdo->prepare('SELECT id FROM tasks WHERE id IN (' . $ph . ') AND archived_at IS NULL');
                    $vs->execute($order);
                    $order = array_values(array_intersect($order, array_map('intval', $vs->fetchAll(PDO::FETCH_COLUMN))));
                }
                if (!in_array($id, $order, true)) $order[] = $id;
                // Back to the board the visitor was dragging on (#175): the drop
                // form posts to the current URL, so the move redirects to that
                // very URL - filters included. The bare ?page=kanban redirect it
                // replaced landed on a consecutive bare visit, which the #113
                // replay rules never restore, so every drag silently "cleared
                // the filter". Same-site relative URLs only, exactly like the
                // theme switcher and the column toggle above.
                $returnUrl = '?page=kanban';
                $tbUri = $_SERVER['REQUEST_URI'] ?? '';
                if (is_string($tbUri) && $tbUri !== '' && $tbUri[0] === '/' && ($tbUri[1] ?? '') !== '/') $returnUrl = $tbUri;
                $oldStatusId = (int)$t['status_id'];
                $statusNames=[];
                foreach (all_statuses($pdo) as $st) $statusNames[(int)$st['id']]=(string)$st['name'];
                // The board order inside one status column: explicitly placed
                // cards lead in their manual order, cards without an explicit
                // position keep the pre-#154 order behind them (the very order
                // this clause rendered before the first drop, so an untouched
                // column behaves byte-identically to the pre-#154 board).
                $columnOrderSql = 'SELECT id FROM tasks WHERE status_id=? AND archived_at IS NULL ORDER BY (kanban_rank = 0) ASC, kanban_rank ASC, updated_at DESC, id DESC';
                $ocs = $pdo->prepare($columnOrderSql);
                $ocs->execute([$oldStatusId]);
                $oldColumn = array_map('intval', $ocs->fetchAll(PDO::FETCH_COLUMN));
                $oldIndex = array_search($id, $oldColumn, true);
                $oldPos = $oldIndex === false ? 0 : $oldIndex + 1;
                $pdo->beginTransaction();
                try {
                    // The target column: the submitted visible order ranks
                    // 1..N, the hidden (filtered-out) tasks of the same status
                    // follow appended in their previous board order - a drop
                    // under filters can never interleave hidden cards into
                    // the row the visitor just arranged.
                    $final = $order;
                    $ocs2 = $pdo->prepare($columnOrderSql);
                    $ocs2->execute([$statusId]);
                    foreach (array_map('intval', $ocs2->fetchAll(PDO::FETCH_COLUMN)) as $hiddenId) {
                        if (!in_array($hiddenId, $final, true)) $final[] = $hiddenId;
                    }
                    $newIndex = array_search($id, $final, true);
                    $newPos = $newIndex === false ? 0 : $newIndex + 1;
                    $move = $pdo->prepare('UPDATE tasks SET status_id=?, kanban_rank=? WHERE id=?');
                    foreach ($final as $position => $taskId) $move->execute([$statusId, $position + 1, $taskId]);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
                $audit=[];
                if ($oldStatusId !== $statusId) $audit[]=['status','Status',$statusNames[$oldStatusId] ?? null,$statusNames[$statusId] ?? null];
                if ($oldPos !== $newPos) $audit[]=['kanban_order','Kanban order','position '.$oldPos.' in '.$statusNames[$oldStatusId],'position '.$newPos.' in '.$statusNames[$statusId]];
                if (!$audit) {
                    if ($tbAjaxMove) tb_send_json(['ok' => true, 'message' => 'The kanban board did not change.']);
                    flash('The kanban board did not change.');
                    redirect($returnUrl);
                }
                history($pdo,$id,'Task updated',tb_task_update_sentence($audit));
                foreach ($audit as [$hField,$hLabel,$hOld,$hNew]) history_change($pdo,$id,$hField,$hLabel,$hOld,$hNew);
                // #99 T6 (auto-assign trigger): the kanban drop's status move -
                // a reorder-only drop never calls the engine.
                if ($oldStatusId !== $statusId) auto_assign_task($pdo, $id);
                if ($tbAjaxMove) tb_send_json(['ok' => true, 'message' => 'Kanban board updated.']);
                flash('Kanban board updated.');
                redirect($returnUrl);
            }
            if ($action === 'move_kanban_tasks') {
                // #140: the multi-card drop - the single-card drop contract
                // (#154) swept over a selection. One POST carries the whole
                // group: ids[] (the dragged cards in their target relative
                // order), order[] (the target column's visible order exactly
                // as the DOM shows it after the optimistic inserts) and the
                // target column's status. The guards run PER CARD exactly as
                // the single drop's: an archived card is read-only, and the
                // #187 workflow membership with the #78 admin/creator bend
                // decides whether the card may land in the target status -
                // a card that may not is NOT moved, it comes back in the
                // JSON answer's rejected[] payload (reason included) and the
                // UI returns it to its own column with the #196 alert. The
                // batch persists in ONE transaction: the target column's
                // final order is the submitted visible order minus the
                // rejected cards, the hidden (filtered-out) tasks of the
                // target status appended behind them (the #154 discipline),
                // ranks 1..N; the source columns' ranks keep their gaps (the
                // single drop's behaviour). One audit row per moved card, the
                // same sentence shape the single drop writes; updated_at
                // stays as it was (the #153 contract, the drop keeps it
                // too). No-JS fallback: the same fields without tb_ajax
                // flash + redirect back to the board the visitor dragged on
                // (#175), the summary flash naming moved and kept-back
                // counts - the reloaded board shows the kept-back cards in
                // their own columns, nothing to undo.
                $tbAjaxMulti = !empty($_POST['tb_ajax']);
                $statusId = (int)($_POST['status_id'] ?? 0);
                if (!status_exists($pdo, $statusId)) throw new RuntimeException('Choose a valid status.');
                $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])), fn($v) => $v > 0)));
                if (!$ids) throw new RuntimeException('Select at least one card to move.');
                $returnUrl = '?page=kanban';
                $tbUri = $_SERVER['REQUEST_URI'] ?? '';
                if (is_string($tbUri) && $tbUri !== '' && $tbUri[0] === '/' && ($tbUri[1] ?? '') !== '/') $returnUrl = $tbUri;
                $statusNames=[];
                foreach (all_statuses($pdo) as $st) $statusNames[(int)$st['id']]=(string)$st['name'];
                // The target column order the visitor arranged: explicitly
                // placed cards lead in their manual order, cards without an
                // explicit position keep the pre-#154 order behind them.
                $columnOrderSql = 'SELECT id FROM tasks WHERE status_id=? AND archived_at IS NULL ORDER BY (kanban_rank = 0) ASC, kanban_rank ASC, updated_at DESC, id DESC';
                // Per-card guard pass - the single drop's guards, one card
                // at a time, refusals collected instead of thrown.
                $movers = [];
                $rejected = [];
                foreach ($ids as $id) {
                    $t = find_task($pdo, $id);
                    if (!$t) { $rejected[] = ['id' => $id, 'reason' => 'Task not found.']; continue; }
                    if (task_is_archived($t)) { $rejected[] = ['id' => $id, 'reason' => 'This task is archived and read-only. Restore it from the archive first.']; continue; }
                    if (!empty($t['workflow_id']) && !workflow_has_status($pdo, (int)$t['workflow_id'], $statusId) && !task_cross_workflow_allowed($t)) {
                        $rejected[] = ['id' => $id, 'reason' => 'The chosen status does not belong to the task\'s workflow.'];
                        continue;
                    }
                    // #186 (AC3): the batched drop's WIP refusal - a WIP-hidden
                    // workflow's status collects the card into the refusals for
                    // a non-admin non-manager, the unchanged pair stays a no-op
                    // move (AC2).
                    if (!tb_status_move_allowed($pdo, $statusId, $t)) {
                        $rejected[] = ['id' => $id, 'reason' => 'The chosen status belongs to a WIP workflow - only administrators or the workflow\'s creator may use it.'];
                        continue;
                    }
                    $movers[(int)$id] = $t;
                }
                // The target column's final order: the submitted visible
                // order (the DOM arranged every selected card in), minus the
                // cards the guards kept back, the hidden tasks appended.
                $order = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['order'] ?? [])), fn(int $v): bool => $v > 0)));
                if ($order) {
                    $ph = implode(',', array_fill(0, count($order), '?'));
                    $vs = $pdo->prepare('SELECT id FROM tasks WHERE id IN (' . $ph . ') AND archived_at IS NULL');
                    $vs->execute($order);
                    $order = array_values(array_intersect($order, array_map('intval', $vs->fetchAll(PDO::FETCH_COLUMN))));
                }
                $final = [];
                foreach ($order as $taskId) {
                    if (!isset($movers[$taskId]) && in_array($taskId, $ids, true)) continue; // a kept-back card never ranks in the target column
                    $final[] = $taskId;
                }
                foreach ($ids as $id) if (isset($movers[$id]) && !in_array($id, $final, true)) $final[] = $id;
                $ocs2 = $pdo->prepare($columnOrderSql);
                $ocs2->execute([$statusId]);
                foreach (array_map('intval', $ocs2->fetchAll(PDO::FETCH_COLUMN)) as $hiddenId) {
                    if (!in_array($hiddenId, $final, true)) $final[] = $hiddenId;
                }
                // One transaction for the whole group: ranks and statuses
                // land together or not at all.
                $pdo->beginTransaction();
                try {
                    $move = $pdo->prepare('UPDATE tasks SET status_id=?, kanban_rank=? WHERE id=?');
                    foreach ($final as $position => $taskId) $move->execute([$statusId, $position + 1, $taskId]);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
                // The audit: one row per moved card, the single drop's shape.
                $movedCount = 0;
                foreach ($movers as $id => $t) {
                    $oldStatusId = (int)$t['status_id'];
                    $ocs = $pdo->prepare($columnOrderSql);
                    $ocs->execute([$oldStatusId]);
                    $oldColumn = array_map('intval', $ocs->fetchAll(PDO::FETCH_COLUMN));
                    $oldIndex = array_search($id, $oldColumn, true);
                    $oldPos = $oldIndex === false ? 0 : $oldIndex + 1;
                    $newIndex = array_search($id, $final, true);
                    $newPos = $newIndex === false ? 0 : $newIndex + 1;
                    $audit=[];
                    if ($oldStatusId !== $statusId) $audit[]=['status','Status',$statusNames[$oldStatusId] ?? null,$statusNames[$statusId] ?? null];
                    if ($oldPos !== $newPos) $audit[]=['kanban_order','Kanban order','position '.$oldPos.' in '.$statusNames[$oldStatusId],'position '.$newPos.' in '.$statusNames[$statusId]];
                    if (!$audit) continue;
                    history($pdo,$id,'Task updated',tb_task_update_sentence($audit));
                    foreach ($audit as [$hField,$hLabel,$hOld,$hNew]) history_change($pdo,$id,$hField,$hLabel,$hOld,$hNew);
                    // #106 (auto-assign trigger): the batched drop's status
                    // move hands every status-changed card to the engine
                    // exactly like the single drop's #99 T6 call and the
                    // task list bulk move - one walk per moved card in the
                    // group's submitted order, the engine's own skip rules
                    // and queue discipline decide the rest. A reorder-only
                    // card (same status, rank shift only) never calls it.
                    if ($oldStatusId !== $statusId) auto_assign_task($pdo, $id);
                    $movedCount++;
                }
                $movedCards = count($movers);
                $keptBack = count($rejected);
                if (!$movedCount) $message = 'The kanban board did not change.';
                elseif ($keptBack) $message = $movedCards . ' card' . ($movedCards === 1 ? '' : 's') . ' moved, ' . $keptBack . ' stayed.';
                else $message = 'Kanban board updated.';
                if ($tbAjaxMulti) tb_send_json(['ok' => true, 'message' => $message, 'moved' => $movedCards, 'rejected' => $rejected]);
                flash($message);
                redirect($returnUrl);
            }
            if ($action === 'archive_task') {
                // Soft delete (#12): the task leaves the lists but stays restorable.
                $id = (int)$_POST['id'];
                $t = find_task($pdo, $id);
                if (!$t) throw new RuntimeException('Task not found.');
                if (!is_admin() && (int)$t['created_by'] !== (int)user()['id']) throw new RuntimeException('Only an administrator or task creator can archive this task.');
                $pdo->prepare('UPDATE tasks SET archived_at=?, updated_at=? WHERE id=? AND archived_at IS NULL')->execute([time(),time(),$id]);
                history($pdo, $id, 'Task archived', 'The task was moved to the archive. Restore it from the archive page.');
                flash('Task archived. Find it under Archive.');
                $returnUrl = $_POST['return'] ?? '';
                redirect(is_string($returnUrl) && str_starts_with($returnUrl, '?page=tasks') ? $returnUrl : '?page=task&id=' . $id);
            }
            if ($action === 'restore_task') {
                $id = (int)$_POST['id'];
                $pdo->prepare('UPDATE tasks SET archived_at=NULL, updated_at=? WHERE id=? AND archived_at IS NOT NULL')->execute([time(),$id]);
                history($pdo, $id, 'Task restored', 'The task was restored from the archive.');
                flash('Task restored.');
                redirect('?page=task&id=' . $id);
            }
            if ($action === 'delete_task') {
                // Hard delete (#12): only allowed on archived tasks, so everything
                // goes through the archive before it is removed permanently.
                $id = (int)$_POST['id'];
                $t = find_task($pdo, $id);
                if (!$t) throw new RuntimeException('Task not found.');
                if (!task_is_archived($t)) throw new RuntimeException('Archive the task before deleting it permanently.');
                if (!is_admin() && (int)$t['created_by'] !== (int)user()['id']) throw new RuntimeException('Only an administrator or task creator can delete this task.');
                // Orphan cleanup (#38 v2): capture the stored names before the
                // delete cascades the attachment rows, then hard-delete the
                // files too, so no upload is left behind in uploads/.
                $storedNames = tb_task_attachment_files($pdo, $id);
                $pdo->prepare('DELETE FROM tasks WHERE id=?')->execute([$id]);
                tb_unlink_stored_files($storedNames);
                $returnUrl = $_POST['return'] ?? '';
                flash('Task deleted permanently.');
                redirect(is_string($returnUrl) && (str_starts_with($returnUrl, '?page=tasks') || str_starts_with($returnUrl, '?page=archive')) ? $returnUrl : '?page=archive');
            }
            if ($action === 'bulk_archive_tasks') {
                $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['task_ids'] ?? [])), fn($v) => $v > 0)));
                if (!$ids) throw new RuntimeException('Select at least one task to archive.');
                $returnUrl = $_POST['return'] ?? '';
                $returnUrl = is_string($returnUrl) && str_starts_with($returnUrl, '?page=tasks') ? $returnUrl : '?';
                $result = tb_bulk_apply(
                    $pdo,
                    $ids,
                    'SELECT created_by FROM tasks WHERE id=?',
                    'UPDATE tasks SET archived_at=?, updated_at=? WHERE id=? AND archived_at IS NULL',
                    [time(), time()]
                );
                flash(tb_bulk_flash($result['done'], $result['skipped'], 'task', 'archived', 'only administrators or the task creator can archive a task.'));
                redirect($returnUrl);
            }
            if ($action === 'bulk_delete_tasks') {
                // #49: the archive's bulk delete - the single-row delete_task
                // contract (#12) swept over a selection: archived rows only,
                // administrator or creator, attachment files hard-unlinked,
                // and the skip/ignored flash keeps every refusal loud (#42).
                $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['task_ids'] ?? [])), fn($v) => $v > 0)));
                if (!$ids) throw new RuntimeException('Select at least one archived task to delete.');
                $returnUrl = $_POST['return'] ?? '';
                $returnUrl = is_string($returnUrl) && str_starts_with($returnUrl, '?page=archive') ? $returnUrl : '?page=archive';
                // The archive lists archived rows only, but a hand-crafted POST
                // may name active (or unknown) ids: they are filtered out here
                // - the single delete refuses them with "Archive the task
                // before deleting it permanently." - and the flash names the
                // count, so a forged id can never look deleted.
                $archived = $pdo->prepare('SELECT archived_at FROM tasks WHERE id=?');
                $archivedIds = [];
                foreach ($ids as $id) {
                    // Only a non-empty stamp counts (the task_is_archived rule):
                    // PDO hands back null for a NULL column and false for a
                    // missing row, and neither may reach the delete sweep.
                    $stamp = $archived->execute([$id]) ? $archived->fetchColumn() : false;
                    if ($stamp !== false && $stamp !== null && $stamp !== '') $archivedIds[] = $id;
                }
                $ignored = count($ids) - count($archivedIds);
                $result = ['done' => 0, 'skipped' => 0];
                if ($archivedIds) {
                    // Capture every selected task's attachment files BEFORE the
                    // bulk runs (the project bulk discipline, #36): the FK
                    // cascade wipes the attachment rows with the task, only the
                    // actually-deleted tasks' files are swept from uploads/.
                    $ph = implode(',', array_fill(0, count($archivedIds), '?'));
                    $ps = $pdo->prepare("SELECT task_id, stored_name FROM attachments WHERE task_id IN ($ph)");
                    $ps->execute($archivedIds);
                    $bulkFiles = [];
                    foreach ($ps->fetchAll() as $row) $bulkFiles[(int)$row['task_id']][] = (string)$row['stored_name'];
                    $result = tb_bulk_apply(
                        $pdo,
                        $archivedIds,
                        'SELECT created_by FROM tasks WHERE id=?',
                        'DELETE FROM tasks WHERE id=?'
                    );
                    $st = $pdo->prepare('SELECT 1 FROM tasks WHERE id=?');
                    foreach ($bulkFiles as $taskId => $storedNames) {
                        $st->execute([$taskId]);
                        if (!$st->fetchColumn()) tb_unlink_stored_files($storedNames);
                    }
                }
                flash(tb_bulk_flash($result['done'], $result['skipped'], 'task', 'deleted permanently', 'only administrators or the task creator can delete a task.')
                    . ($ignored ? ' ' . $ignored . ' ignored: archive the task before deleting it permanently.' : ''));
                redirect($returnUrl);
            }
            if ($action === 'bulk_restore_tasks') {
                // #138: the archive's bulk restore - the single-row
                // restore_task contract swept over a selection: archived rows
                // only, every signed-in user (the single restore carries no
                // admin/creator gate), one history row per restored task, and
                // the ignored flash keeps every non-archived id loud.
                $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['task_ids'] ?? [])), fn($v) => $v > 0)));
                if (!$ids) throw new RuntimeException('Select at least one archived task to restore.');
                $returnUrl = $_POST['return'] ?? '';
                $returnUrl = is_string($returnUrl) && str_starts_with($returnUrl, '?page=archive') ? $returnUrl : '?page=archive';
                // The archive lists archived rows only, but a hand-crafted POST
                // may name live (or unknown) ids: they are filtered out here -
                // restoring a live task is a no-op the single handler never
                // offered - and the flash names the count, so a forged id can
                // never look restored.
                $archived = $pdo->prepare('SELECT archived_at FROM tasks WHERE id=?');
                $restore = $pdo->prepare('UPDATE tasks SET archived_at=NULL, updated_at=? WHERE id=? AND archived_at IS NOT NULL');
                $done = 0;
                $ignored = 0;
                foreach ($ids as $id) {
                    // Only a non-empty stamp counts (the task_is_archived rule):
                    // PDO hands back null for a NULL column and false for a
                    // missing row, and neither may reach the restore sweep.
                    $stamp = $archived->execute([$id]) ? $archived->fetchColumn() : false;
                    if ($stamp !== false && $stamp !== null && $stamp !== '') {
                        $restore->execute([time(), $id]);
                        history($pdo, $id, 'Task restored', 'The task was restored from the archive.');
                        $done++;
                    } else $ignored++;
                }
                flash(tb_bulk_flash($done, 0, 'task', 'restored', 'only archived tasks can be restored.')
                    . ($ignored ? ' ' . $ignored . ' ignored: only archived tasks can be restored.' : ''));
                redirect($returnUrl);
            }
            if ($action === 'save_template') {
                // #188 (manager user role): templates are board-wide config -
                // the create stays with the workspace managers, the edit keeps
                // the creator carve-out (a plain user manages their own rows).
                $id = (int)($_POST['id'] ?? 0);
                $type = $_POST['type'] ?? 'task';
                $name = trim($_POST['name'] ?? '');
                $description = trim($_POST['description'] ?? '');
                if (!in_array($type, ['task','project'], true)) throw new RuntimeException('Choose a valid template type.');
                if ($name === '') throw new RuntimeException('Template name is required.');
                if ($id) {
                    $s = $pdo->prepare('SELECT id,created_by FROM templates WHERE id=?'); $s->execute([$id]);
                    $tbTpl = $s->fetch();
                    if (!$tbTpl) throw new RuntimeException('Template not found.');
                    if (!can_manage_workspace() && (int)$tbTpl['created_by'] !== (int)user()['id']) throw new RuntimeException('Only a manager, administrator or template creator can edit this template.');
                    $pdo->prepare('UPDATE templates SET type=?,name=?,description=? WHERE id=?')->execute([$type,$name,$description,$id]);
                    flash('Template updated.');
                } else {
                    if (!can_manage_workspace()) throw new RuntimeException('Only a manager or administrator can create templates.');
                    $pdo->prepare('INSERT INTO templates(type,name,description,created_by,created_at,updated_at) VALUES(?,?,?,?,?,?)')->execute([$type,$name,$description,user()['id'],time(),time()]);
                    flash('Template created.');
                }
                redirect('?page=templates');
            }
            if ($action === 'delete_template') {
                $id = (int)$_POST['id'];
                $s = $pdo->prepare('SELECT created_by FROM templates WHERE id=?'); $s->execute([$id]);
                $creator = $s->fetchColumn();
                if ($creator === false) throw new RuntimeException('Template not found.');
                if (!can_manage_workspace() && (int)$creator !== (int)user()['id']) throw new RuntimeException('Only a manager, administrator or template creator can delete this template.');
                $pdo->prepare('DELETE FROM templates WHERE id=?')->execute([$id]);
                flash('Template deleted.');
                redirect('?page=templates');
            }
            if ($action === 'save_workflow') {
                // Workflows (#187): the create/edit of the named kanban
                // definitions. Creator-or-admin on update mirrors the
                // template rule; the name is unique PER DEPARTMENT (#269 -
                // the department-less workflows are their own group), the
                // composite UNIQUE index backs the friendly error below.
                $id = (int)($_POST['id'] ?? 0);
                $name = trim((string)($_POST['name'] ?? ''));
                $description = trim((string)($_POST['description'] ?? ''));
                // Department membership (#244, required since #51): the
                // workflow form's picker submits the department id and a
                // workflow always belongs to a department - an empty
                // submission is refused before any row is written. The id is
                // validated against the departments table, so a crafted or
                // stale value can never point at a missing row.
                $departmentId = (int)($_POST['department_id'] ?? 0);
                if ($departmentId === 0) throw new RuntimeException('Choose a department.');
                if ($departmentId < 0) throw new RuntimeException('Choose a valid department.');
                if ($departmentId > 0 && !find_department($pdo, $departmentId)) throw new RuntimeException('Choose a valid department.');
                if ($name === '') throw new RuntimeException('Workflow name is required.');
                if (tb_char_length($name) > 120) throw new RuntimeException('Workflow name must be 120 characters or fewer.');
                // #269: the uniqueness scope. dept_scope mirrors
                // COALESCE(department_id, 0) - the same name may live in two
                // different departments (the reported bug refused a new
                // department's first workflow whenever the name was taken
                // anywhere), but never twice in one department and never
                // twice among the department-less. The check answers before
                // the UNIQUE index can, so the message names the department
                // when there is one.
                $departmentScope = $departmentId ?: 0;
                $duplicate = $pdo->prepare('SELECT id FROM workflows WHERE name=? AND dept_scope=?'.($id>0?' AND id<>'.(int)$id:''));
                $duplicate->execute([$name, $departmentScope]);
                if ($duplicate->fetchColumn()) {
                    throw new RuntimeException($departmentId > 0
                        ? 'A workflow with this name already exists in this department.'
                        : 'A workflow with this name already exists.');
                }
                if ($id) {
                    $wf = find_workflow($pdo, $id);
                    if (!$wf) throw new RuntimeException('Workflow not found.');
                    if (!workflow_can_manage($wf)) throw new RuntimeException('Only a manager, administrator or workflow creator can edit this workflow.');
                    try {
                        $pdo->prepare('UPDATE workflows SET name=?,description=?,department_id=?,dept_scope=?,updated_at=? WHERE id=?')->execute([$name,$description,$departmentId ?: null,$departmentScope,time(),$id]);
                    } catch (PDOException $e) {
                        throw new RuntimeException('A workflow with this name already exists.');
                    }
                    flash('Workflow updated.');
                } else {
                    // #188 (manager user role): a new workflow is workspace
                    // config - the create stays with the managers; the edit
                    // above keeps the creator carve-out via workflow_can_manage.
                    if (!can_manage_workspace()) throw new RuntimeException('Only a manager or administrator can create workflows.');
                    try {
                        $pdo->prepare('INSERT INTO workflows(name,description,department_id,dept_scope,sort_order,created_by,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)')->execute([$name,$description,$departmentId ?: null,$departmentScope,(int)$pdo->query('SELECT COALESCE(MAX(sort_order),0)+1 FROM workflows')->fetchColumn(),user()['id'],time(),time()]);
                    } catch (PDOException $e) {
                        throw new RuntimeException('A workflow with this name already exists.');
                    }
                    flash('Workflow created. Add its statuses below.');
                }
                $newId = $id ?: (int)$pdo->lastInsertId();
                redirect('?page=workflow_edit&id=' . $newId);
            }
            if ($action === 'delete_workflow') {
                // Deleting a workflow un-scopes its tasks (tasks.workflow_id is
                // ON DELETE SET NULL: the tasks keep their global status and
                // rejoin the classic board) and cascades its status rows.
                $id = (int)$_POST['id'];
                $wf = find_workflow($pdo, $id);
                if (!$wf) throw new RuntimeException('Workflow not found.');
                if (!workflow_can_manage($wf)) throw new RuntimeException('Only a manager, administrator or workflow creator can delete this workflow.');
                $pdo->prepare('DELETE FROM workflows WHERE id=?')->execute([$id]);
                tb_user_scope_cleanup($pdo,'workflow',$id); // #147 WP-T1: scope rows never outlive their target.
                flash('Workflow deleted. Its tasks keep their statuses and show on the classic board again.');
                redirect('?page=workflows');
            }
            if ($action === 'toggle_workflow_wip') {
                // #45: the WIP switch - owner or admin, the same gate as editing.
                $id = (int)($_POST['id'] ?? 0);
                $wf = find_workflow($pdo, $id);
                if (!$wf) throw new RuntimeException('Workflow not found.');
                if (!workflow_can_manage($wf)) throw new RuntimeException('Only a manager, administrator or workflow creator can change the WIP flag.');
                $newWip = (int)($wf['wip'] ?? 0) ? 0 : 1;
                $pdo->prepare('UPDATE workflows SET wip=?,updated_at=? WHERE id=?')->execute([$newWip,time(),$id]);
                flash($newWip ? 'Workflow marked WIP: only you and administrators can see it.' : 'Workflow is visible to everyone again.');
                redirect('?page=workflows');
            }
            if ($action === 'save_department') {
                // Departments (#244): the create/edit of the workflow
                // categories. Creator-or-admin on update mirrors the workflow
                // rule; the name is unique (the UNIQUE index backs the
                // friendly error below), exactly the save_workflow shape.
                $id = (int)($_POST['id'] ?? 0);
                $name = trim((string)($_POST['name'] ?? ''));
                $description = trim((string)($_POST['description'] ?? ''));
                $newDepartmentId = 0; // #153: the created row's id (the create branch captures it before the type seeding can move lastInsertId)
                if ($name === '') throw new RuntimeException('Department name is required.');
                if (tb_char_length($name) > 120) throw new RuntimeException('Department name must be 120 characters or fewer.');
                if ($id) {
                    $department = find_department($pdo, $id);
                    if (!$department) throw new RuntimeException('Department not found.');
                    if (!department_can_manage($department)) throw new RuntimeException('Only a manager, administrator or department creator can edit this department.');
                    try {
                        $pdo->prepare('UPDATE departments SET name=?,description=?,updated_at=? WHERE id=?')->execute([$name,$description,time(),$id]);
                    } catch (PDOException $e) {
                        throw new RuntimeException('A department with this name already exists.');
                    }
                    flash('Department updated.');
                } else {
                    // #188 (manager user role): a new department is workspace
                    // config - the create stays with the managers; the edit
                    // above keeps the creator carve-out via department_can_manage.
                    if (!can_manage_workspace()) throw new RuntimeException('Only a manager or administrator can create departments.');
                    try {
                        $pdo->prepare('INSERT INTO departments(name,description,created_by,created_at,updated_at) VALUES(?,?,?,?,?)')->execute([$name,$description,user()['id'],time(),time()]);
                    } catch (PDOException $e) {
                        throw new RuntimeException('A department with this name already exists.');
                    }
                    // #153: the department id is captured BEFORE the type
                    // seeding runs - tb_seed_department_ticket_types() inserts
                    // five rows, so a lastInsertId() read AFTER it answers the
                    // last TYPE's id, and the redirect used to land on a
                    // nonexistent department edit page (a 404 "Department not
                    // found." right after a successful create).
                    $newDepartmentId = (int)$pdo->lastInsertId();
                    // #44: a fresh department starts with the five standing
                    // types seeded (Bug, Feature, Spike, Release, Verified) -
                    // the same catalog the task form offers on every workflow
                    // of the department.
                    tb_seed_department_ticket_types($pdo, $newDepartmentId);
                    flash('Department created.');
                }
                redirect('?page=department_edit&id=' . ($id ?: $newDepartmentId)); // #153: the captured department id - the seeding must not own the redirect target.
            }
            if ($action === 'delete_department') {
                // Deleting a department keeps its workflows:
                // workflows.department_id is ON DELETE SET NULL (the mirror of
                // the workflow delete rule - the workflows lose only the link,
                // everything else stays exactly as it was). The department's
                // ticket types stay too (#44): tb_delete_department moves the
                // catalog the collision-safe way (#152) - a copy whose name is
                // already served by the department-less group merges onto that
                // standing row (references retarget, the copy drops, no
                // duplicate (0, name) row), a copy with no standing twin keeps
                // its row and moves - so the tasks holding the tokens keep a
                // valid type and the delete can never die on the
                // UNIQUE(dept_scope, name) collision the naive move hit.
                $id = (int)$_POST['id'];
                $department = find_department($pdo, $id);
                if (!$department) throw new RuntimeException('Department not found.');
                if (!department_can_manage($department)) throw new RuntimeException('Only a manager, administrator or department creator can delete this department.');
                tb_delete_department($pdo, $id);
                tb_user_scope_cleanup($pdo,'department',$id); // #147 WP-T1: scope rows never outlive their target.
                flash('Department deleted. Its workflows keep their statuses and simply have no department.');
                redirect('?page=departments');
            }
            if ($action === 'save_messenger_account') {
                // Messenger accounts (task #20, connector epic #18): the
                // admin-only create/edit of the abstraction's config. All
                // validation lives in tb_messenger_validate_account() - the
                // credentials against the picked adapter's registry specs,
                // the routing against the department -> workflow -> start
                // status chain - so the page, the unit tests and the future
                // pipelines (#24/#25) all answer the SAME rules. Every error
                // is one full sentence; the list shows them all, the action
                // re-renders the form with the failed POST kept
                // (TB_FAILED_POST, the #294 discipline).
                if (!is_admin()) throw new RuntimeException('Only an administrator can manage messenger accounts.');
                $id = (int)($_POST['id'] ?? 0);
                $credentials = is_array($_POST['credentials'] ?? null) ? $_POST['credentials'] : [];
                // The secret discipline: password inputs never echo their stored
                // value, so an edit save posts the secrets empty. An empty secret
                // field on an edit of an existing account keeps the STORED value
                // (the user edit form's "leave empty to keep the current one"
                // contract) - only the truly-never-typed case (a create, or a
                // field that was never saved) reaches the validation's required
                // message. The merge keys by field name, so an adapter SWITCH
                // (email -> telegram) can never carry the old type's secrets
                // over: the new type's field names do not exist in the old
                // stored record.
                if ($id > 0) {
                    $existing = tb_messenger_account_find($pdo, $id);
                    $stored = $existing ? tb_messenger_credentials_decode((string)($existing['credentials'] ?? '')) : null;
                    $specs = tb_messenger_adapter_types()[(string)($_POST['adapter'] ?? '')]['fields'] ?? [];
                    if (is_array($stored)) {
                        foreach ($specs as $specKey => $specSpec) {
                            if (($specSpec['kind'] ?? '') === 'secret' && trim((string)($credentials[$specKey] ?? '')) === '' && isset($stored[$specKey])) {
                                $credentials[$specKey] = $stored[$specKey];
                            }
                        }
                    }
                }
                $input = [
                    'name' => (string)($_POST['name'] ?? ''),
                    'adapter' => (string)($_POST['adapter'] ?? ''),
                    'enabled' => isset($_POST['enabled']),
                    'credentials' => $credentials,
                    'department_id' => (int)($_POST['department_id'] ?? 0),
                    'workflow_id' => (int)($_POST['workflow_id'] ?? 0),
                    'start_status_id' => (int)($_POST['start_status_id'] ?? 0),
                    // Connector config (#61, v4 item 3): the intake flag, the
                    // default ticket type of the routed tickets and the
                    // account the admin notification rides (#66).
                    'accept_outsiders' => !empty($_POST['accept_outsiders']),
                    'default_ticket_type_id' => (int)($_POST['default_ticket_type_id'] ?? 0),
                    'notify_sender_id' => (int)($_POST['notify_sender_id'] ?? 0),
                ];
                $validated = tb_messenger_validate_account($pdo, $input, $id);
                if ($validated['errors']) throw new RuntimeException(implode(' ', $validated['errors']));
                $accountId = tb_messenger_account_save($pdo, $validated['record'], $id);
                flash($id ? 'Messenger account updated.' : 'Messenger account created. The pipelines use it once the adapter implementation (#22/#23) ships.');
                redirect('?page=messenger_edit&id=' . $accountId);
            }
            if ($action === 'test_messenger_connection') {
                // #70 (v4 item 16): the admin connection test - runs connect()
                // against the account's stored credentials, records the
                // outcome on the account row and surfaces an OK/failure flash
                // whose reason never carries a credential byte (the scrub in
                // tb_messenger_connect_failure). Admin-gated like the
                // messenger pages themselves (the #20 UAT precedent: no menu
                // entry, 403 direct).
                if (!is_admin()) throw new RuntimeException('Only an administrator can test a messenger connection.');
                $tbAccountId = (int)($_POST['id'] ?? 0);
                $tbAccount = tb_messenger_account_find($pdo, $tbAccountId);
                if ($tbAccount === null) throw new RuntimeException('The messenger account does not exist.');
                $tbAdapter = tb_messenger_adapter_for($tbAccount);
                if ($tbAdapter === null) throw new RuntimeException('The account carries an unknown adapter type.');
                $tbStarted = microtime(true);
                $tbOk = $tbAdapter->connect();
                $tbTookMs = (int)round((microtime(true) - $tbStarted) * 1000);
                $pdo->prepare('UPDATE messenger_accounts SET last_connect_at=?, last_connect_ok=? WHERE id=?')
                    ->execute([time(), $tbOk ? 1 : 0, $tbAccountId]);
                flash($tbOk
                    ? 'Connection test OK: the ' . tb_messenger_adapter_label((string)$tbAccount['adapter']) . ' adapter connected in ' . $tbTookMs . ' ms.'
                    : 'Connection test FAILED after ' . $tbTookMs . ' ms: ' . tb_messenger_connect_failure($tbAdapter, tb_messenger_credentials_decode((string)$tbAccount['credentials']) ?? []));
                redirect('?page=messenger_edit&id=' . $tbAccountId);
            }
            if ($action === 'add_messenger_sender') {
                // Sender mapping (#61, v4 item 3): external address or telegram
                // chat id -> board user, per account. Admin-only like the
                // account pages themselves; the friendly duplicate message is
                // the sentence the UNIQUE (account_id, address) pair backs.
                if (!is_admin()) throw new RuntimeException('Only an administrator can manage messenger accounts.');
                $accountId = (int)($_POST['id'] ?? 0);
                $account = tb_messenger_account_find($pdo, $accountId);
                if ($account === null) throw new RuntimeException('The messenger account does not exist.');
                tb_messenger_sender_add($pdo, $accountId, (string)($_POST['address'] ?? ''), (int)($_POST['user_id'] ?? 0));
                flash('Sender mapped.');
                redirect('?page=messenger_edit&id=' . $accountId);
            }
            if ($action === 'delete_messenger_sender') {
                // Admin-only unmap; the id is scoped to the account the form
                // was rendered for, so a stale tab cannot touch another
                // account's mapping.
                if (!is_admin()) throw new RuntimeException('Only an administrator can manage messenger accounts.');
                $accountId = (int)($_POST['id'] ?? 0);
                tb_messenger_sender_delete($pdo, (int)($_POST['sender_id'] ?? 0), $accountId);
                flash('Sender mapping removed.');
                redirect('?page=messenger_edit&id=' . $accountId);
            }
            if ($action === 'delete_messenger_account') {
                // Admin-only delete; nothing cascades - the account row is
                // self-contained (the routing links are SET NULL pointers,
                // the credentials its own column), so a delete removes
                // exactly the account and nothing else.
                if (!is_admin()) throw new RuntimeException('Only an administrator can manage messenger accounts.');
                $id = (int)($_POST['id'] ?? 0);
                if (!tb_messenger_account_find($pdo, $id)) throw new RuntimeException('Messenger account not found.');
                tb_messenger_account_delete($pdo, $id);
                flash('Messenger account deleted.');
                redirect('?page=messenger');
            }
            if ($action === 'add_workflow_status') {
                // One status joins the workflow's kanban, last position; the
                // membership is unique (the PK backs the friendly error).
                $id = (int)($_POST['id'] ?? 0);
                $wf = find_workflow($pdo, $id);
                if (!$wf) throw new RuntimeException('Workflow not found.');
                if (!workflow_can_manage($wf)) throw new RuntimeException('Only a manager, administrator or workflow creator can edit this workflow.');
                $statusId = (int)($_POST['status_id'] ?? 0);
                if (!status_exists($pdo, $statusId)) throw new RuntimeException('Choose a valid status.');
                if (workflow_has_status($pdo, $id, $statusId)) throw new RuntimeException('This status is already in the workflow.');
                // #268: one workflow per status - a status that already serves
                // another workflow cannot join this one. The friendly error
                // names the owning workflow; a fresh status for this workflow
                // (the create form on the same page) or a move from the status
                // edit page are the ways in.
                $tbOwner = $pdo->prepare('SELECT w.name FROM workflow_statuses ws JOIN workflows w ON w.id=ws.workflow_id WHERE ws.status_id=? AND ws.workflow_id<>?');
                $tbOwner->execute([$statusId, $id]);
                $tbOwnerName = $tbOwner->fetchColumn();
                if ($tbOwnerName !== false) throw new RuntimeException('This status already belongs to workflow "' . $tbOwnerName . '" - a status can serve only one workflow. Create a fresh status for this workflow or move the status there from its edit page.');
                $ms = $pdo->prepare('SELECT COALESCE(MAX(sort_order),0) FROM workflow_statuses WHERE workflow_id=?');
                $ms->execute([$id]);
                $max = (int)$ms->fetchColumn();
                $pdo->prepare('INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES(?,?,?)')->execute([$id,$statusId,$max + 1]);
                flash('Status added to the workflow.');
                redirect('?page=workflow_edit&id=' . $id);
            }
            if ($action === 'remove_workflow_status') {
                // The status leaves the workflow's kanban. Tasks that hold the
                // status INSIDE this workflow are not touched here - the board
                // guards (save/quick change/kanban drop) refuse a foreign
                // status for a workflow-scoped task, and the operator fixes
                // the stragglers with the same tools.
                $id = (int)($_POST['id'] ?? 0);
                $statusId = (int)($_POST['status_id'] ?? 0);
                $wf = find_workflow($pdo, $id);
                if (!$wf) throw new RuntimeException('Workflow not found.');
                if (!workflow_can_manage($wf)) throw new RuntimeException('Only a manager, administrator or workflow creator can edit this workflow.');
                $pdo->prepare('DELETE FROM workflow_statuses WHERE workflow_id=? AND status_id=?')->execute([$id,$statusId]);
                // Renumber 1..N so the remaining order stays gapless.
                $rs = $pdo->prepare('SELECT status_id FROM workflow_statuses WHERE workflow_id=? ORDER BY sort_order, status_id');
                $rs->execute([$id]);
                $n = 0;
                $u = $pdo->prepare('UPDATE workflow_statuses SET sort_order=? WHERE workflow_id=? AND status_id=?');
                foreach ($rs->fetchAll(PDO::FETCH_COLUMN) as $sid) $u->execute([++$n, $id, $sid]);
                flash('Status removed from the workflow.');
                redirect('?page=workflow_edit&id=' . $id);
            }
            if ($action === 'create_workflow_status' && is_admin()) {
                // #219: the workflow edit page's "Create status" button. The
                // report: on edit workflow -> kanban statuses list -> a create
                // status button "to be able to create a new status to add".
                // The created row is a FULL global status (its status edit page
                // owns the rows, so this is admin-only like add_status there,
                // with the same validation and the same colour fields), and it
                // joins this workflow's kanban at the last position in the
                // same request - the report's whole point is not having to
                // leave the page and re-pick. A non-admin workflow creator
                // keeps attach-existing only, exactly like before.
                $id = (int)($_POST['id'] ?? 0);
                $wf = find_workflow($pdo, $id);
                if (!$wf) throw new RuntimeException('Workflow not found.');
                if (!workflow_can_manage($wf)) throw new RuntimeException('Only a manager, administrator or workflow creator can edit this workflow.');
                $name = trim((string)($_POST['name'] ?? ''));
                // #294: scoped to THIS workflow - another workflow's status
                // with the same name is no conflict.
                if ($e = status_validation_error($pdo, $name, 0, $id)) throw new RuntimeException($e);
                $color = isset($_POST['color_default']) ? '' : ($_POST['color'] ?? '');
                if ($e = tb_status_color_validation_error($color)) throw new RuntimeException($e);
                $ins = $pdo->prepare('INSERT INTO statuses(name,sort_order,is_done,color) VALUES(?,?,?,?)');
                $ins->execute([$name, (int)$pdo->query('SELECT COALESCE(MAX(sort_order),0)+1 FROM statuses')->fetchColumn(), isset($_POST['is_done']) ? 1 : 0, tb_status_color_normalized($color)]);
                $statusId = (int)$pdo->lastInsertId();
                $ms = $pdo->prepare('SELECT COALESCE(MAX(sort_order),0) FROM workflow_statuses WHERE workflow_id=?');
                $ms->execute([$id]);
                $max = (int)$ms->fetchColumn();
                $pdo->prepare('INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES(?,?,?)')->execute([$id, $statusId, $max + 1]);
                flash('Status created and added to the workflow. It is a global status now: its status edit page can rename or colour it, and it serves this workflow only.');
                redirect('?page=workflow_edit&id=' . $id);
            }
            if ($action === 'move_workflow_status') {
                // Up/down reordering of the workflow's kanban columns: the
                // status swaps sort_order with its neighbour, the same 1..N
                // numbering the statuses page keeps.
                $id = (int)($_POST['id'] ?? 0);
                $statusId = (int)($_POST['status_id'] ?? 0);
                $dir = ($_POST['dir'] ?? '') === 'up' ? 'up' : 'down';
                $wf = find_workflow($pdo, $id);
                if (!$wf) throw new RuntimeException('Workflow not found.');
                if (!workflow_can_manage($wf)) throw new RuntimeException('Only a manager, administrator or workflow creator can edit this workflow.');
                $rows = $pdo->prepare('SELECT status_id, sort_order FROM workflow_statuses WHERE workflow_id=? ORDER BY sort_order, status_id');
                $rows->execute([$id]);
                $list = $rows->fetchAll(PDO::FETCH_ASSOC);
                $pos = null;
                foreach ($list as $i => $row) if ((int)$row['status_id'] === $statusId) $pos = $i;
                if ($pos === null) throw new RuntimeException('This status is not in the workflow.');
                $swapWith = $dir === 'up' ? $pos - 1 : $pos + 1;
                if ($swapWith < 0 || $swapWith >= count($list)) {
                    flash('The status is already at that end of the workflow.');
                    redirect('?page=workflow_edit&id=' . $id);
                }
                $u = $pdo->prepare('UPDATE workflow_statuses SET sort_order=? WHERE workflow_id=? AND status_id=?');
                $u->execute([(int)$list[$swapWith]['sort_order'], $id, (int)$list[$pos]['status_id']]);
                $u->execute([(int)$list[$pos]['sort_order'], $id, (int)$list[$swapWith]['status_id']]);
                flash('Workflow order updated.');
                redirect('?page=workflow_edit&id=' . $id);
            }
            if ($action === 'reorder_workflow_statuses') {
                // Drag & drop ordering on the workflow edit page (#217): the
                // drop submits the workflow's status rows in their new order;
                // the server renumbers sort_order 1..N in exactly that order,
                // the same display order the workflow's kanban board renders.
                // Only known member status ids take a position (a crafted
                // list cannot invent rows or pull in a status the workflow
                // does not have), every stored member keeps one (a short list
                // appends the missing ones in their previous order), and the
                // renumber runs in one transaction - the same discipline the
                // statuses page's reorder_statuses (#156) keeps.
                $id = (int)($_POST['id'] ?? 0);
                $wf = find_workflow($pdo, $id);
                if (!$wf) throw new RuntimeException('Workflow not found.');
                if (!workflow_can_manage($wf)) throw new RuntimeException('Only a manager, administrator or workflow creator can edit this workflow.');
                $order = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['order'] ?? [])), fn(int $v): bool => $v > 0)));
                if (!$order) throw new RuntimeException('Nothing to order.');
                $ph = implode(',', array_fill(0, count($order), '?'));
                $vs = $pdo->prepare('SELECT status_id FROM workflow_statuses WHERE workflow_id=? AND status_id IN (' . $ph . ')');
                $vs->execute(array_merge([$id], $order));
                $final = array_values(array_intersect($order, array_map('intval', $vs->fetchAll(PDO::FETCH_COLUMN))));
                $ms = $pdo->prepare('SELECT status_id FROM workflow_statuses WHERE workflow_id=? ORDER BY sort_order, status_id');
                $ms->execute([$id]);
                foreach (array_map('intval', $ms->fetchAll(PDO::FETCH_COLUMN)) as $statusId) {
                    if (!in_array($statusId, $final, true)) $final[] = $statusId;
                }
                $pdo->beginTransaction();
                try {
                    $renumber = $pdo->prepare('UPDATE workflow_statuses SET sort_order=? WHERE workflow_id=? AND status_id=?');
                    foreach ($final as $position => $statusId) $renumber->execute([$position + 1, $id, $statusId]);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
                flash('Workflow order updated.');
                redirect('?page=workflow_edit&id=' . $id);
            }
            if ($action === 'save_search') {
                // Saved searches (#29): the list filters live in the URL only,
                // so the stored search is the whitelisted filter part of the
                // current list URL (tb_saved_search_query), kept per user.
                $name = trim((string)($_POST['name'] ?? ''));
                if ($name === '') throw new RuntimeException('Search name is required.');
                if (tb_char_length($name) > 200) throw new RuntimeException('Search name must be 200 characters or fewer.');
                $query = tb_saved_search_query($_POST);
                if ($query === null) throw new RuntimeException('Set at least one filter before saving a search.');
                $pdo->prepare('INSERT INTO saved_searches(user_id,name,query,created_at,updated_at) VALUES(?,?,?,?,?)')->execute([user()['id'],$name,$query,time(),time()]);
                flash('Search saved. Find it in the Saved searches dropdown.');
                // #43: a search saved from the kanban board returns there; the
                // task list stays the default for every other caller.
                $saveTarget = (($_POST['save_page'] ?? '') === 'waterflow') ? '?page=waterflow&'
                    : (($_POST['save_page'] ?? '') === 'kanban' ? '?page=kanban&' : '?page=tasks&');
                redirect($saveTarget . $query);
            }
            if ($action === 'delete_search') {
                // Same creator-or-admin guard as the templates: a saved search
                // belongs to the user who saved it.
                $id = (int)$_POST['id'];
                $s = $pdo->prepare('SELECT user_id FROM saved_searches WHERE id=?'); $s->execute([$id]);
                $owner = $s->fetchColumn();
                if ($owner === false) throw new RuntimeException('Saved search not found.');
                if (!is_admin() && (int)$owner !== (int)user()['id']) throw new RuntimeException('Only an administrator or the search owner can delete this saved search.');
                $pdo->prepare('DELETE FROM saved_searches WHERE id=?')->execute([$id]);
                flash('Saved search deleted.');
                $returnUrl = $_POST['return'] ?? '';
                redirect(is_string($returnUrl) && (str_starts_with($returnUrl, '?page=tasks') || str_starts_with($returnUrl, '?page=kanban') || str_starts_with($returnUrl, '?page=waterflow')) ? $returnUrl : '?');
            }
            if ($action === 'comment') {
                $id = (int)$_POST['task_id']; $body = trim($_POST['body'] ?? '');
                if (!task_exists($pdo,$id) || $body === '') throw new RuntimeException('Comment cannot be empty.');
                $pdo->prepare('INSERT INTO comments(task_id,user_id,body,send_to_requester,created_at) VALUES(?,?,?,?,?)')->execute([$id,user()['id'],$body,tb_requester_send_flag(find_task($pdo,$id) ?? []),time()]);
                // #54 v2 feedback: the history entry carries the comment itself,
                // so the audit shows what was written, not just that something was.
                $tbCommentHistoryId = history($pdo,$id,'Comment added',$body);
                // #280: the comment's #task references become relates_to links
                // and its @user references ping the mentioned users, attached
                // to the comment's own history row.
                tb_task_text_apply_references($pdo,$id,$body,$tbCommentHistoryId);
                redirect('?page=task&id='.$id.'#comments');
            }
            if ($action === 'view_as_enter') {
                // View user conversations (#151): the administrator picks a
                // user on the messages page and from then on reads the
                // messenger as that user would - their people list, their
                // threads, their badges - until the ribbon's exit click.
                // The session write is admin-gated here and every read path
                // re-checks it (tb_messages_view_as_id), so a plain user can
                // neither set nor keep such a session. Picking themselves is
                // the clean "stop viewing" path alongside the ribbon exit.
                if (!is_admin()) throw new RuntimeException('Only an administrator can view the board as another user.');
                $asId = (int)($_POST['user_id'] ?? 0);
                if ($asId !== (int)user()['id'] && user_exists($pdo, $asId)) {
                    $_SESSION['tb_view_as_id'] = $asId;
                } else {
                    unset($_SESSION['tb_view_as_id']);
                }
                redirect('?page=messages');
            }
            if ($action === 'view_as_exit') {
                // The ribbon's "view your own messages" click: the viewing
                // session ends and the page falls back to the admin's own
                // messenger, byte-identical to the pre-view-as behaviour.
                if (!is_admin()) throw new RuntimeException('Only an administrator can leave the view-as mode.');
                unset($_SESSION['tb_view_as_id']);
                flash('Back to your own messages.');
                redirect('?page=messages');
            }
            if ($action === 'send_message') {
                // Message board (#56): a signed-in user leaves a message to
                // another user - never to themselves, "to each other".
                // View-as (#151) is read-only surveillance: while the admin
                // sees the board as another user the composer is not even
                // rendered, and this guard holds so a hand-crafted submit
                // cannot send under the viewed user's name (impersonation).
                if (tb_messages_view_as_user($pdo) !== null) throw new RuntimeException('Sending is disabled while viewing the board as another user.');
                $recipientId = (int)($_POST['recipient_id'] ?? 0);
                // Task #87 (the belt): the composer posts to the address it was
                // rendered on, and every composer-bearing load names its rendered
                // conversation in that address (?u=<id> - the auto-select is the
                // one exception and carries no u= at all). A recipient that
                // contradicts the address is the exact wire shape of the report's
                // defect: the pane shows one conversation while the hidden
                // recipient_id still carries the PREVIOUS one, so the send lands
                // in a thread the visitor is not looking at. The render binds the
                // field to the rendered peer (the braces further down); this check
                // is the belt on top - a mismatched POST is refused BEFORE anything
                // is written and BEFORE the one-time token is consumed, the
                // visitor is sent back to the conversation the address names with
                // a visible note, and a corrected submit still works with the same
                // token. A POST whose address carries no u= (the auto-select load,
                // the hand-crafted validation probes) keeps the pre-existing
                // contract: the posted recipient is validated on its own below.
                if (isset($_GET['u']) && (int)$_GET['u'] !== $recipientId) {
                    flash('This send was stopped: the form\'s recipient did not match the conversation it was sent from. Nothing was delivered - send again from the conversation you are looking at.');
                    redirect('?page=messages&u=' . (int)$_GET['u']);
                }
                $msgBody = trim((string)($_POST['body'] ?? ''));
                if ($recipientId === (int)user()['id']) throw new RuntimeException('Pick another user to message.');
                if (!user_exists($pdo, $recipientId)) throw new RuntimeException('Pick a recipient.');
                // Attachment (#94): the composer carries an optional file
                // input next to the textarea, so a message can be text, a
                // file, or both. The file checks mirror the task/document
                // upload flow verbatim: same MIME allowlist, same configured
                // size limit, same random stored name inside uploads/.
                $hasFile = isset($_FILES['attachment'])
                    && is_array($_FILES['attachment'])
                    && ($_FILES['attachment']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
                    && ($_FILES['attachment']['tmp_name'] ?? '') !== '';
                if ($msgBody === '' && !$hasFile) throw new RuntimeException('The message cannot be empty.');
                $attachment = null;
                if ($hasFile) {
                    $file = $_FILES['attachment'];
                    if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > (int)$config['max_upload_bytes']) throw new RuntimeException('Upload failed or file exceeds the configured size limit.');
                    $mime = tb_upload_mime($file['tmp_name'], (string)$file['name']); // #82: the sniff-vs-extension rule, one source for all four paths
                    if (!in_array($mime, TASK_BOARD_UPLOAD_MIMES, true)) throw new RuntimeException('This file type is not allowed.');
                    $attachment = ['name' => basename((string)$file['name']), 'mime' => $mime, 'size' => (int)$file['size']];
                }
                // Double send (#87): the composer carries a one-time token that
                // the first accepted send consumes. A replayed submit - the
                // accidental second click on the send button - no longer
                // matches, so the same text cannot be inserted twice; the
                // visitor goes back to the thread with a note instead of a
                // duplicate, and the token is only consumed when a message is
                // really written (a validation error keeps it usable).
                if (!hash_equals(tb_message_send_token(), (string)($_POST['send_token'] ?? ''))) {
                    flash('This submit was dropped: the send form was already used (double click or another tab). Nothing was duplicated.');
                    redirect('?page=messages&u='.$recipientId);
                }
                // The file moves into uploads/ only after every check passed,
                // right before the rows are written; a move failure aborts
                // the send while the one-time token stays usable (the same
                // contract a text validation error has).
                $storedName = null;
                if ($attachment !== null) {
                    $dir = __DIR__ . '/uploads';
                    if (!is_dir($dir)) mkdir($dir, 0750, true);
                    $storedName = bin2hex(random_bytes(20));
                    if (!move_uploaded_file($_FILES['attachment']['tmp_name'], $dir . '/' . $storedName)) throw new RuntimeException('Could not save uploaded file.');
                }
                $pdo->prepare('INSERT INTO messages(sender_id,recipient_id,body,created_at) VALUES(?,?,?,?)')->execute([(int)user()['id'],$recipientId,$msgBody,time()]);
                if ($storedName !== null) {
                    $pdo->prepare('INSERT INTO message_attachments(message_id,user_id,stored_name,original_name,mime_type,file_size,created_at) VALUES(?,?,?,?,?,?,?)')
                        ->execute([(int)$pdo->lastInsertId(),(int)user()['id'],$storedName,$attachment['name'],$attachment['mime'],$attachment['size'],time()]);
                }
                tb_message_send_token_rotate();
                // (#129) The confirmation ribbon is marked in the markup so
                // the mobile stylesheet can hide exactly this flash: on a
                // phone it only ate chat space and never dismissed itself,
                // while the bubble's own Sent/Seen status (#118) already
                // tells the story. Every other flash stays unmarked.
                flash('Message sent.', 'tb-flash-message-sent');
                // Back to the conversation the send belongs to, so the mobile
                // single-pane view (#94) also lands inside the thread.
                redirect('?page=messages&u='.$recipientId);
            }
            if ($action === 'chat_mark_seen') {
                // #242: the conversation the picker chose for the visitor is on
                // screen, so its unread flags clear themselves without a click
                // on the person's name - the page's JS fires this a couple of
                // seconds after the thread is displayed (the flags stay long
                // enough to say "you are reading new messages", then go). The
                // #195 protection keeps its point everywhere else: only the
                // thread the page actually rendered is consumed, an explicitly
                // opened one (?u=) already marked itself server-side, and a
                // view-as session (#151) reads without consuming - a
                // hand-crafted submit while viewing as somebody else is refused
                // here, not silently swallowed.
                if (tb_messages_view_as_user($pdo) !== null) throw new RuntimeException('Marking read is disabled while viewing the board as another user.');
                $u = (int)($_POST['u'] ?? -1);
                if ($u < 0) throw new RuntimeException('Pick a conversation to mark read.');
                $me = (int)user()['id'];
                if ($u > 0) {
                    $pdo->prepare('UPDATE messages SET is_read=1 WHERE recipient_id=? AND is_read=0 AND sender_id=?')->execute([$me, $u]);
                } else {
                    // u=0: the "Deleted user" orphan thread (#17).
                    $pdo->prepare('UPDATE messages SET is_read=1 WHERE recipient_id=? AND is_read=0 AND sender_id IS NULL')->execute([$me]);
                }
                header('Content-Type: application/json');
                echo json_encode(['ok' => true, 'newCount' => tb_unread_message_count($pdo, $me)], JSON_UNESCAPED_UNICODE);
                exit;
            }
            if ($action === 'delete_message') {
                // Message deletion (#122): an administrator can remove a
                // single message from the conversation they are looking at.
                // Single users are restricted from deleting - the guard holds
                // even though the UI never renders them the controls.
                if (!is_admin()) throw new RuntimeException('Only an administrator can delete messages.');
                $msgId = (int)($_POST['message_id'] ?? 0);
                $s = $pdo->prepare('SELECT sender_id, recipient_id FROM messages WHERE id=?');
                $s->execute([$msgId]);
                $row = $s->fetch();
                if (!$row) throw new RuntimeException('Message not found.');
                tb_delete_messages($pdo, [$msgId]);
                flash('Message deleted.');
                // Back to the conversation the message belonged to: the other
                // end of the pair relative to the EFFECTIVE viewer, so a
                // view-as admin (#151) lands back in the thread they are
                // moderating, with the orphan thread as u=0 (#17).
                $viewerId = tb_messages_view_as_id($pdo);
                $other = (int)$row['sender_id'] === $viewerId ? (int)$row['recipient_id'] : (int)$row['sender_id'];
                redirect('?page=messages&u=' . $other);
            }
            if ($action === 'delete_messages') {
                // The bulk half of #122: every selected message of the open
                // thread goes away in one confirm-guarded submit. The ids
                // ride in as the checkboxes' ids[] array; an empty or
                // non-array selection is a validation error, not a wipe.
                if (!is_admin()) throw new RuntimeException('Only an administrator can delete messages.');
                $msgIds = is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [];
                $deleted = tb_delete_messages($pdo, $msgIds);
                if ($deleted === 0) throw new RuntimeException('Select the messages to delete.');
                flash($deleted === 1 ? '1 message deleted.' : $deleted . ' messages deleted.');
                redirect('?page=messages&u=' . max(0, (int)($_POST['u'] ?? 0)));
            }
            if ($action === 'delete_conversation') {
                // And the whole-conversation half of #122: the complete
                // thread with the selected peer - u=0 is the "Deleted user"
                // thread (#17) - is wiped in one submit. Only the messages of
                // this pair are touched, never anybody else's conversations.
                // The pair belongs to the EFFECTIVE viewer (#151): in view-as
                // mode the admin wipes the conversation of the user they are
                // looking at - the same power they have on their own thread,
                // exactly "just like I can on mine".
                if (!is_admin()) throw new RuntimeException('Only an administrator can delete messages.');
                $peerId = max(0, (int)($_POST['u'] ?? 0));
                $msgIds = tb_conversation_message_ids($pdo, tb_messages_view_as_id($pdo), $peerId);
                if (!$msgIds) throw new RuntimeException('The conversation is already empty.');
                tb_delete_messages($pdo, $msgIds);
                flash('Conversation deleted.');
                redirect('?page=messages' . ($peerId > 0 ? '&u=' . $peerId : ''));
            }
            if ($action === 'mark_all_seen') {
                // Seen all notification (#79): one click clears the whole
                // stream, so the red navbar flag disappears until new unseen
                // notifications arrive. The per-item click-through (#73)
                // stays for reading one by one; this is the bulk shortcut.
                $pdo->prepare('UPDATE notifications SET is_seen=1 WHERE user_id=? AND is_seen=0')->execute([(int)user()['id']]);
                flash('All notifications marked as seen.');
                redirect('?page=notifications');
            }
            if ($action === 'link_task') {
                $id=(int)$_POST['task_id']; $other=(int)$_POST['related_task_id']; $type=$_POST['link_type'] ?? '';
                if ($id===$other || !task_exists($pdo,$id) || !task_exists($pdo,$other) || !array_key_exists($type, TASK_BOARD_LINK_TYPES)) throw new RuntimeException('Invalid task relationship.');
                // #298 (1): a relationship exists ONCE regardless of direction
                // - the reverse of an existing link is exactly the duplicate
                // the report names, so it is refused with the existing link
                // named instead of silently doubling the pair. The
                // same-direction duplicate stays on the INSERT IGNORE path
                // below (idempotent re-adds keep their 302).
                $rev=$pdo->prepare('SELECT 1 FROM task_links WHERE task_id=? AND related_task_id=? AND link_type=?');
                $rev->execute([$other,$id,$type]);
                if ($rev->fetchColumn()) throw new RuntimeException('This relationship already exists in the other direction (task ' . $other . ' ' . $type . ' task ' . $id . ') - one link covers both tasks.');
                $pdo->prepare('INSERT IGNORE INTO task_links(task_id,related_task_id,link_type) VALUES(?,?,?)')->execute([$id,$other,$type]);
                history($pdo,$id,'Relationship added',$type.' task #'.$other); redirect('?page=task&id='.$id);
            }
            if ($action === 'unlink_task') {
                $id=(int)$_POST['task_id']; $other=(int)$_POST['related_task_id']; $type=(string)($_POST['link_type'] ?? '');
                if (!array_key_exists($type, TASK_BOARD_LINK_TYPES) || !task_exists($pdo,$id)) throw new RuntimeException('Invalid task relationship.');
                $pdo->prepare('DELETE FROM task_links WHERE task_id=? AND related_task_id=? AND link_type=?')->execute([$id,$other,$type]);
                history($pdo,$id,'Relationship removed',$type.' task #'.$other);
                // #298 (2): the remove may come from EITHER card now - the
                // mirror form posts the owning ids and names the card it
                // came from (context_task), so the redirect returns to the
                // page the button lived on instead of teleporting to the
                // owner's page.
                $context=(int)($_POST['context_task'] ?? 0);
                redirect('?page=task&id=' . ($context > 0 && task_exists($pdo,$context) ? $context : $id));
            }
            if ($action === 'upload') {
                $id=(int)$_POST['task_id'];
                // (#10) Every rejection carries its reason: an absent file says
                // "Choose a file.", but a file PHP itself refused (the per-file
                // upload_max_filesize, a transfer error - the tmp_name stays
                // empty while an error code rides the row) must NOT read as
                // "Choose a file." - the visitor DID choose one, and the old
                // wording made a refused upload look like a lost one.
                if (!task_exists($pdo,$id)) throw new RuntimeException('Task not found.');
                if (empty($_FILES['file']['tmp_name'])) {
                    $tbFileErr = (int)($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE);
                    if (isset($_FILES['file']) && is_array($_FILES['file']) && $tbFileErr !== UPLOAD_ERR_NO_FILE && $tbFileErr !== UPLOAD_ERR_OK) throw new RuntimeException('Upload rejected: the server refused the file (larger than the per-file upload limit, or a transfer error).');
                    throw new RuntimeException('Choose a file.');
                }
                $file=$_FILES['file'];
                if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > (int)$config['max_upload_bytes']) throw new RuntimeException('Upload failed or file exceeds the configured size limit.');
                $mime=tb_upload_mime($file['tmp_name'],(string)$file['name']); // #82: the sniff-vs-extension rule, one source for all four paths
                $allowed=TASK_BOARD_UPLOAD_MIMES;
                if (!in_array($mime,$allowed,true)) throw new RuntimeException('This file type is not allowed.');
                $original=basename($file['name']);
                // Task #90: a same-name upload is DENIED - the #31
                // replace-in-place rule and the #83 owner-scoped refusal
                // retire together. A repeated upload used to shadow the
                // earlier artifact (the superseded file was hard-deleted and
                // the old bytes became unrecoverable from the UI), which is
                // exactly the accident the denial closes. The check runs
                // across ALL attachments on this task regardless of owner -
                // the #83-class guard - refuses BEFORE a byte is stored and
                // BEFORE any history row is written, and the refusal (the
                // shared TbAttachmentRefusalException card render) names the
                // colliding file and the next free -vN name: report.zip
                // exists -> upload report-v1.zip, then -v2, ... . A DIFFERENT
                // name appends a new attachment exactly as before.
                $s=$pdo->prepare('SELECT original_name FROM attachments WHERE task_id=?');
                $s->execute([$id]);
                $tbTaken=$s->fetchAll(PDO::FETCH_COLUMN);
                if (in_array($original,$tbTaken,true)) throw new TbAttachmentRefusalException(tb_attachment_same_name_refusal('task',$original,$tbTaken));
                $dir=__DIR__.'/uploads'; if (!is_dir($dir)) mkdir($dir,0750,true);
                $stored=bin2hex(random_bytes(20));
                if (!move_uploaded_file($file['tmp_name'],$dir.'/'.$stored)) throw new RuntimeException('Could not save uploaded file.');
                // #65: the connector send flag rides the upload form - a new
                // attachment takes the checkbox's state, only on a connector
                // ticket.
                $tbSendFlag = tb_requester_send_flag(find_task($pdo,$id) ?? []);
                $pdo->prepare('INSERT INTO attachments(task_id,user_id,stored_name,original_name,mime_type,file_size,send_to_requester,created_at) VALUES(?,?,?,?,?,?,?,?)')->execute([$id,user()['id'],$stored,$original,$mime,$file['size'],$tbSendFlag,time()]);
                history($pdo,$id,'Attachment added',$original);
                // Every successful upload confirms itself (#31 v2, Mad's
                // staging UAT note): the denial path answers in place, the
                // append path confirms with a flash.
                flash('Attachment uploaded.');
                redirect('?page=task&id='.$id);
            }
            if ($action === 'delete_attachment') {
                // Attachment deletion (#38): an administrator or the uploader
                // removes a single attachment and the stored file goes with it.
                $id = (int)($_POST['attachment_id'] ?? 0);
                $s=$pdo->prepare('SELECT * FROM attachments WHERE id=?'); $s->execute([$id]);
                $attachment=$s->fetch();
                if (!$attachment) throw new RuntimeException('Attachment not found.');
                // #31: the rule is shared with the replace path - one helper
                // answers it for both, so they can never drift apart.
                if (!tb_attachment_can_modify($attachment)) throw new RuntimeException('Only an administrator or the uploader can delete an attachment.');
                $pdo->prepare('DELETE FROM attachments WHERE id=?')->execute([$id]);
                // tb_attachment_path() keeps the unlink inside uploads/ even
                // for a tampered stored_name row.
                $storedFile = tb_attachment_path((string)$attachment['stored_name']);
                if (is_file($storedFile)) unlink($storedFile);
                history($pdo,(int)$attachment['task_id'],'Attachment deleted',(string)$attachment['original_name']);
                flash('Attachment deleted.'); redirect('?page=task&id='.$attachment['task_id']);
            }
            if ($action === 'toggle_comment_requester') {
                // #65 (v4 item 10): staff mark the comment content the reply
                // pipeline (#25) may send back to the requester. Any signed-in
                // board user may flag (the same audience the comment box has);
                // the flag exists only on a connector ticket - a plain ticket
                // refuses and a crafted POST stores nothing.
                $cid = (int)($_POST['comment_id'] ?? 0);
                $s=$pdo->prepare('SELECT * FROM comments WHERE id=?'); $s->execute([$cid]);
                $tbComment=$s->fetch();
                if (!$tbComment) throw new RuntimeException('Comment not found.');
                $tbTask = find_task($pdo, (int)$tbComment['task_id']);
                if (!$tbTask || !task_is_connector($tbTask)) throw new RuntimeException('Requester flags exist only on connector tickets.');
                $tbNew = ((int)$tbComment['send_to_requester'] === 1) ? 0 : 1;
                $pdo->prepare('UPDATE comments SET send_to_requester=? WHERE id=?')->execute([$tbNew,$cid]);
                history($pdo,(int)$tbComment['task_id'],'Comment requester flag','Send to requester turned '.($tbNew===1?'ON':'OFF').': '.mb_substr(trim((string)$tbComment['body']),0,80));
                redirect('?page=task&id='.$tbComment['task_id'].'&comment='.$cid.'#comment-'.$cid); // #142: through the comment= resolver - the permalink survives the comment pagination
            }
            if ($action === 'toggle_attachment_requester') {
                // #65: the attachment twin of the comment flag - the reply
                // pipeline sends only marked attachments to the requester.
                $aid = (int)($_POST['attachment_id'] ?? 0);
                $s=$pdo->prepare('SELECT * FROM attachments WHERE id=?'); $s->execute([$aid]);
                $tbAttachment=$s->fetch();
                if (!$tbAttachment) throw new RuntimeException('Attachment not found.');
                $tbTask = find_task($pdo, (int)$tbAttachment['task_id']);
                if (!$tbTask || !task_is_connector($tbTask)) throw new RuntimeException('Requester flags exist only on connector tickets.');
                $tbNew = ((int)$tbAttachment['send_to_requester'] === 1) ? 0 : 1;
                $pdo->prepare('UPDATE attachments SET send_to_requester=? WHERE id=?')->execute([$tbNew,$aid]);
                history($pdo,(int)$tbAttachment['task_id'],'Attachment requester flag','Send to requester turned '.($tbNew===1?'ON':'OFF').': '.(string)$tbAttachment['original_name']);
                redirect('?page=task&id='.$tbAttachment['task_id']);
            }
            if ($action === 'doc_save') {
                // Know-hows (#53): create or update a knowledge-base document.
                // Editing stays with the creator or an administrator, the same
                // rule the task archive enforces.
                $id = (int)($_POST['id'] ?? 0);
                $title = trim((string)($_POST['title'] ?? ''));
                $content = trim((string)($_POST['content'] ?? ''));
                // Project link (#184): the optional assignment follows the task
                // form's contract exactly - an empty selection stores NULL and
                // a picked project must exist, so a stale or crafted id cannot
                // point the know-how at nothing.
                $projectId = (int)($_POST['project_id'] ?? 0) ?: null;
                if ($projectId && !project_exists($pdo, $projectId)) throw new RuntimeException('Invalid project.');
                if ($title === '') throw new RuntimeException('The title is required.');
                if (tb_char_length($title) > 200) throw new RuntimeException('The title must be 200 characters or fewer.');
                if ($id > 0) {
                    $s=$pdo->prepare('SELECT * FROM documents WHERE id=?'); $s->execute([$id]); $doc=$s->fetch();
                    if (!$doc) throw new RuntimeException('Document not found.');
                    if (!document_can_edit($doc)) throw new RuntimeException('Only a manager, administrator or the creator can edit a know-how.');
                    $pdo->prepare('UPDATE documents SET title=?,content=?,project_id=?,updated_at=? WHERE id=?')->execute([$title,$content,$projectId,time(),$id]);
                    flash('Know-how updated.'); redirect('?page=document&id='.$id);
                }
                // #188 (manager user role): a know-how is workspace config -
                // the create stays with the managers; the edit above keeps the
                // creator carve-out via document_can_edit.
                if (!can_manage_workspace()) throw new RuntimeException('Only a manager or administrator can create know-hows.');
                $pdo->prepare('INSERT INTO documents(title,content,project_id,created_by,created_at,updated_at) VALUES(?,?,?,?,?,?)')->execute([$title,$content,$projectId,user()['id'],time(),time()]);
                flash('Know-how saved.'); redirect('?page=documents');
            }
            if ($action === 'doc_comment') {
                $id=(int)($_POST['document_id'] ?? 0); $body=trim((string)($_POST['body'] ?? ''));
                if (!document_exists($pdo,$id) || $body === '') throw new RuntimeException('Comment cannot be empty.');
                $pdo->prepare('INSERT INTO document_comments(document_id,user_id,body,created_at) VALUES(?,?,?,?)')->execute([$id,user()['id'],$body,time()]);
                flash('Comment added.'); redirect('?page=document&id='.$id.'#comments');
            }
            if ($action === 'doc_upload') {
                // The task upload flow verbatim, aimed at the know-how
                // attachment table: same MIME checks, same uploads folder,
                // same random stored name.
                $id=(int)($_POST['document_id'] ?? 0);
                if (!document_exists($pdo,$id)) throw new RuntimeException('Document not found.');
                if (empty($_FILES['file']['tmp_name'])) {
                    $tbFileErr = (int)($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE);
                    if (isset($_FILES['file']) && is_array($_FILES['file']) && $tbFileErr !== UPLOAD_ERR_NO_FILE && $tbFileErr !== UPLOAD_ERR_OK) throw new RuntimeException('Upload rejected: the server refused the file (larger than the per-file upload limit, or a transfer error).');
                    throw new RuntimeException('Choose a file.');
                }
                $file=$_FILES['file'];
                if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > (int)$config['max_upload_bytes']) throw new RuntimeException('Upload failed or file exceeds the configured size limit.');
                $mime=tb_upload_mime($file['tmp_name'],(string)$file['name']); // #82: the sniff-vs-extension rule, one source for all four paths
                if (!in_array($mime,TASK_BOARD_UPLOAD_MIMES,true)) throw new RuntimeException('This file type is not allowed.');
                $dir=__DIR__.'/uploads'; if (!is_dir($dir)) mkdir($dir,0750,true);
                $stored=bin2hex(random_bytes(20));
                if (!move_uploaded_file($file['tmp_name'],$dir.'/'.$stored)) throw new RuntimeException('Could not save uploaded file.');
                $pdo->prepare('INSERT INTO document_attachments(document_id,user_id,stored_name,original_name,mime_type,file_size,created_at) VALUES(?,?,?,?,?,?,?)')->execute([$id,user()['id'],$stored,basename($file['name']),$mime,$file['size'],time()]);
                flash('Attachment added.'); redirect('?page=document&id='.$id);
            }
            if ($action === 'doc_delete_attachment') {
                $id = (int)($_POST['attachment_id'] ?? 0);
                $s=$pdo->prepare('SELECT * FROM document_attachments WHERE id=?'); $s->execute([$id]);
                $attachment=$s->fetch();
                if (!$attachment) throw new RuntimeException('Attachment not found.');
                if (!is_admin() && (int)$attachment['user_id'] !== (int)user()['id']) throw new RuntimeException('Only an administrator or the uploader can delete an attachment.');
                $pdo->prepare('DELETE FROM document_attachments WHERE id=?')->execute([$id]);
                // tb_attachment_path() keeps the unlink inside uploads/ even
                // for a tampered stored_name row.
                $storedFile = tb_attachment_path((string)$attachment['stored_name']);
                if (is_file($storedFile)) unlink($storedFile);
                flash('Attachment deleted.'); redirect('?page=document&id='.$attachment['document_id']);
            }
            if ($action === 'doc_delete') {
                $id = (int)($_POST['id'] ?? 0);
                $s=$pdo->prepare('SELECT * FROM documents WHERE id=?'); $s->execute([$id]); $doc=$s->fetch();
                if (!$doc) throw new RuntimeException('Document not found.');
                if (!document_can_edit($doc)) throw new RuntimeException('Only a manager, administrator or the creator can delete a know-how.');
                // The stored files go with the document, exactly like the task
                // attachment deletion (#38 v2).
                $fs=$pdo->prepare('SELECT stored_name FROM document_attachments WHERE document_id=?'); $fs->execute([$id]);
                foreach (array_map('strval', $fs->fetchAll(PDO::FETCH_COLUMN)) as $storedName) {
                    $storedFile = tb_attachment_path($storedName);
                    if (is_file($storedFile)) unlink($storedFile);
                }
                // Explicit row deletes on top of the FK cascades, so the
                // behaviour does not depend on the driver's pragma/enforcement.
                $pdo->prepare('DELETE FROM document_comments WHERE document_id=?')->execute([$id]);
                $pdo->prepare('DELETE FROM document_attachments WHERE document_id=?')->execute([$id]);
                $pdo->prepare('DELETE FROM documents WHERE id=?')->execute([$id]);
                flash('Know-how deleted.'); redirect('?page=documents');
            }
            if ($action === 'save_timezone') {
                // Timezone preference (#108): the viewer's IANA zone for every
                // datetime render. Stored with the #66 user_preferences
                // discipline; the render helper re-validates the name on every
                // read, so a stale or crafted value can never break a page.
                $tz = trim((string)($_POST['timezone'] ?? ''));
                if (!in_array($tz, DateTimeZone::listIdentifiers(), true)) throw new RuntimeException('Unknown timezone.');
                tb_user_pref_set($pdo, (int)user()['id'], 'timezone', $tz);
                flash('Timezone saved.');
                redirect('?page=settings');
            }
            if ($action === 'save_datetime_format') {
                // Date/time format preference (#110): the shape every datetime
                // renders in, chosen from the tb_datetime_formats() allowlist
                // and stored with the #66 user_preferences discipline - the
                // same re-validate-on-read guarantee as the #108 timezone
                // preference, so a stale or crafted value falls back to the
                // default instead of breaking a page.
                $fmt = trim((string)($_POST['datetime_format'] ?? ''));
                if (!array_key_exists($fmt, tb_datetime_formats())) throw new RuntimeException('Unknown date/time format.');
                tb_user_pref_set($pdo, (int)user()['id'], 'datetime_format', $fmt);
                flash('Date/time format saved.');
                redirect('?page=settings');
            }
            if ($action === 'save_usage_settings' && is_admin()) {
                tb_save_usage_settings($pdo, tb_usage_settings_from_form($_POST));
                flash('Usage settings saved.');
                redirect('?page=settings');
            }
            if ($action === 'save_activity_excludes' && is_admin()) {
                // Activity URL exclude list (#235, scope #3): the Settings
                // page's rule rows are parsed into the storage shape (the #34
                // unused-slot convention - a cleared pattern drops the row),
                // the ticked Delete boxes drop their rows, the result is
                // validated and stored as the user's exclude list. Since #3
                // the feature is administrator-only: the card renders behind
                // is_admin() and this action rides the same dispatcher guard
                // as the #230 default-colour save, so a non-admin POST falls
                // through without storing anything. Each row carries its
                // scope (Me or Everyone, the parallel excludes[scope][]
                // array); a row without a scope field falls back to Everyone,
                // the default. The match runs on the very next request, so
                // the poller tick stops flooding the log the moment the rule
                // exists - and an Everyone rule silences it for the board.
                $rules = tb_activity_url_excludes_from_form((array)($_POST['excludes'] ?? []));
                $deleteIdx = array_map('intval', (array)($_POST['exclude_delete'] ?? []));
                $kept = [];
                foreach ($rules as $i => $rule) {
                    if (!in_array($i, $deleteIdx, true)) $kept[] = $rule;
                }
                if ($e = tb_activity_url_excludes_validation_error($kept)) throw new RuntimeException($e);
                tb_save_activity_url_excludes($pdo, (int)user()['id'], $kept);
                flash($kept === [] ? 'Activity URL exclude list cleared.' : 'Activity URL exclude rules saved.');
                redirect('?page=settings');
            }
            if ($action === 'add_activity_exclude' && is_admin()) {
                // The "Add new rule" button (#235, scope #3): the new rule
                // lands in the stored list immediately - the list form is for
                // editing the rules that exist, the add form for growing it.
                // An empty pattern is refused with nothing stored. The scope
                // defaults to Everyone (#3, the creator's verdict: the default
                // exclusion is for everyone); a posted non-empty scope that is
                // neither Me nor Everyone is refused by the validator below.
                $type = trim((string)($_POST['new_type'] ?? 'exact'));
                $pattern = trim((string)($_POST['new_pattern'] ?? ''));
                $scope = trim((string)($_POST['new_scope'] ?? ''));
                if ($scope === '') $scope = 'everyone';
                if ($pattern === '') throw new RuntimeException('Enter the URL or pattern for the new rule.');
                if (mb_strlen($pattern) > TB_ACTIVITY_EXCLUDE_MAX_PATTERN) throw new RuntimeException('A rule pattern is limited to ' . TB_ACTIVITY_EXCLUDE_MAX_PATTERN . ' characters.');
                $rules = tb_activity_url_excludes($pdo, (int)user()['id']);
                $rules[] = ['type' => $type === 'regex' ? 'regex' : 'exact', 'pattern' => $pattern, 'scope' => $scope];
                if ($e = tb_activity_url_excludes_validation_error($rules)) throw new RuntimeException($e);
                tb_save_activity_url_excludes($pdo, (int)user()['id'], $rules);
                flash('Rule added to the activity URL exclude list.');
                redirect('?page=settings');
            }
            if ($action === 'save_theme') {
                $theme = $_POST['theme'] ?? '';
                if (!in_array($theme, valid_themes(), true)) throw new RuntimeException('Invalid theme selection.');
                // Send the visitor back to the page the switcher was used on.
                // Only same-site relative URLs (path or query strings) are allowed.
                $returnUrl = '?';
                $uri = $_SERVER['REQUEST_URI'] ?? '';
                if (is_string($uri) && $uri !== '' && $uri[0] === '/' && ($uri[1] ?? '') !== '/') $returnUrl = $uri;
                $pdo->prepare('UPDATE users SET theme=? WHERE id=?')->execute([$theme, user()['id']]);
                $_SESSION['user']['theme'] = $theme;
                flash('Theme saved.'); redirect($returnUrl);
            }
            if ($action === 'toggle_kanban_column') {
                // Kanban toggle (#66): open/close one status column. The state
                // is a per-user preference (user_preferences table), so it
                // survives reloads, the list auto-refresh and new sign-ins,
                // and stays separate per user. Send the visitor back to the
                // board they toggled on; only same-site relative URLs are
                // allowed, exactly like the theme switcher above.
                $statusId = (int)($_POST['status_id'] ?? 0);
                $s = $pdo->prepare('SELECT COUNT(*) FROM statuses WHERE id=?');
                $s->execute([$statusId]);
                if ((int)$s->fetchAll(PDO::FETCH_COLUMN)[0] === 0) throw new RuntimeException('Unknown status.');
                $collapsed = array_values(array_filter(array_map('intval', explode(',', tb_user_pref_get($pdo, (int)user()['id'], 'kanban_collapsed_statuses')))));
                if (in_array($statusId, $collapsed, true)) {
                    $collapsed = array_values(array_diff($collapsed, [$statusId]));
                } else {
                    $collapsed[] = $statusId;
                }
                tb_user_pref_set($pdo, (int)user()['id'], 'kanban_collapsed_statuses', implode(',', $collapsed));
                $returnUrl = '?';
                $uri = $_SERVER['REQUEST_URI'] ?? '';
                if (is_string($uri) && $uri !== '' && $uri[0] === '/' && ($uri[1] ?? '') !== '/') $returnUrl = $uri;
                redirect($returnUrl);
            }
            if ($action === 'toggle_notification_flag') {
                // Notification flag toggle (#100): show or hide the red "New
                // notifications" badge in the top menu. The state is a
                // per-user preference (user_preferences table, the #66
                // discipline), so it survives reloads and new sign-ins and
                // stays separate per user. Both badge sources read the same
                // flag - the server-rendered navbar badge and the
                // ?page=badges JSON feed the footer poller swaps the badge
                // with - so the switch takes effect on the very next page
                // load or poll, not only after a sign-out. Send the visitor
                // back to the page the switch was used on; only same-site
                // relative URLs are allowed, exactly like the theme switcher
                // above.
                $flagOn = tb_notification_flag_enabled($pdo, (int)user()['id']);
                tb_user_pref_set($pdo, (int)user()['id'], 'notification_flag_enabled', $flagOn ? '0' : '1');
                $returnUrl = '?';
                $uri = $_SERVER['REQUEST_URI'] ?? '';
                if (is_string($uri) && $uri !== '' && $uri[0] === '/' && ($uri[1] ?? '') !== '/') $returnUrl = $uri;
                redirect($returnUrl);
            }
            if ($action === 'bulk_move_tasks') {
                // Bulk action (#23): move the selected tasks into one project.
                // #129 item 2 turns the same action into the full stage move:
                // the list bottom carries Department / Workflow / Status
                // selects beside the Project select and the button reads
                // "Move to Status" - the selected tasks are emplaced in the
                // picked Department/Workflow/Status/Project in one POST.
                $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['task_ids'] ?? [])), fn($v) => $v > 0)));
                if (!$ids) throw new RuntimeException('Select at least one task to move.');
                $returnUrl = $_POST['return'] ?? '';
                $returnUrl = is_string($returnUrl) && str_starts_with($returnUrl, '?page=tasks') ? $returnUrl : '?';
                $deptId = (int)($_POST['bulk_department_id'] ?? 0);
                $workflowId = (int)($_POST['bulk_workflow_id'] ?? 0);
                $statusId = (int)($_POST['bulk_status_id'] ?? 0);
                $projectId = (int)($_POST['project_id'] ?? 0);
                // A department is a scope filter (the task form's own rule:
                // "a pick is a viewing aid, not saved with the task") - it
                // narrows the workflow list but never places a task alone.
                if (!$workflowId && !$statusId && !$projectId) {
                    throw new RuntimeException($deptId
                        ? 'A department narrows the pick only - choose a workflow, status or project to move to.'
                        : 'Choose a department, workflow, status or project to move to.');
                }
                if ($workflowId) {
                    $w = $pdo->prepare('SELECT id, name, department_id FROM workflows WHERE id=?'); $w->execute([$workflowId]);
                    $workflow = $w->fetch();
                    if (!$workflow) throw new RuntimeException('Choose a valid workflow.');
                    if ($deptId && (int)($workflow['department_id'] ?? 0) !== $deptId) throw new RuntimeException('The chosen workflow does not belong to the selected department.');
                }
                if ($statusId) {
                    $s = $pdo->prepare('SELECT id, name FROM statuses WHERE id=?'); $s->execute([$statusId]);
                    $status = $s->fetch();
                    if (!$status) throw new RuntimeException('Choose a valid status.');
                    if ($workflowId && !workflow_has_status($pdo, $workflowId, $statusId)) throw new RuntimeException('The chosen status does not belong to the selected workflow - pick the workflow that contains it.');
                }
                // #186 (AC3): a WIP target refuses the whole bulk move for a
                // non-admin non-manager - the offered lists never carry one,
                // so a hit here is a crafted post. The status and the
                // workflow targets both check.
                if ($statusId && in_array($statusId, tb_wip_hidden_status_ids($pdo), true)) {
                    throw new RuntimeException('The chosen status belongs to a WIP workflow - only administrators or the workflow\'s creator may use it.');
                }
                if ($workflowId && in_array($workflowId, tb_wip_hidden_workflow_ids($pdo), true)) {
                    throw new RuntimeException('The chosen workflow is a WIP workflow - only administrators or the workflow\'s creator may move tasks into it.');
                }
                $project = null;
                if ($projectId) {
                    $s = $pdo->prepare('SELECT id, name FROM projects WHERE id=?'); $s->execute([$projectId]);
                    $project = $s->fetch();
                    if (!$project) throw new RuntimeException('Choose a valid project.');
                }
                // Per-task placement: the stage fields must land the task in a
                // valid (workflow, status) pair. A full pair is validated once
                // above; a status without the workflow, or a workflow without
                // the status, must fit the task's OWN workflow - tasks it does
                // not fit are skipped and the flash names the count (#78's
                // single-move rule swept over the selection).
                $taskQ = $pdo->prepare('SELECT workflow_id, status_id FROM tasks WHERE id=?');
                $setParts = [];
                $setParams = [];
                if ($statusId) { $setParts[] = 'status_id=?'; $setParams[] = $statusId; }
                if ($workflowId) { $setParts[] = 'workflow_id=?'; $setParams[] = $workflowId; }
                if ($projectId) { $setParts[] = 'project_id=?'; $setParams[] = $projectId; }
                $stageChange = (bool)($statusId || $workflowId);
                if ($stageChange) { $setParts[] = 'updated_at=?'; $setParams[] = time(); }
                $move = $pdo->prepare('UPDATE tasks SET ' . implode(', ', $setParts) . ' WHERE id=?');
                $done = 0;
                $skipped = 0;
                foreach ($ids as $tid) {
                    $taskQ->execute([$tid]);
                    $t = $taskQ->fetch();
                    $fits = true;
                    if ($t && $stageChange && !($workflowId && $statusId)) {
                        $fits = $workflowId
                            ? workflow_has_status($pdo, $workflowId, (int)$t['status_id'])
                            : (!$t['workflow_id'] || workflow_has_status($pdo, (int)$t['workflow_id'], $statusId));
                    }
                    if (!$t || !$fits) { $skipped++; continue; }
                    $move->execute([...$setParams, $tid]);
                    $parts = [];
                    if ($workflowId) $parts[] = 'workflow #' . $workflowId . ' ' . $workflow['name'];
                    if ($statusId) $parts[] = 'status #' . $statusId . ' ' . $status['name'];
                    if ($projectId) $parts[] = 'project #' . $projectId . ' ' . $project['name'];
                    if ($stageChange) {
                        history($pdo, $tid, 'Task moved to status', 'The task was moved to ' . implode(', ', $parts) . '.');
                    } else {
                        history($pdo, $tid, 'Task moved to project', 'The task was moved to project #' . $projectId . ' ' . $project['name'] . '.');
                    }
                    // #99 T6 (auto-assign trigger): the bulk path. This move is
                    // a live-task surface - the moved tasks are the bulk leg's
                    // engine fodder; already assigned moves self-skip silently.
                    auto_assign_task($pdo, $tid);
                    $done++;
                }
                // The project-only wording is the #23 contract, kept verbatim
                // for the existing flow; a stage move names the target parts.
                if ($stageChange) {
                    $target = [];
                    if ($workflowId) $target[] = 'workflow ' . $workflow['name'];
                    if ($statusId) $target[] = 'status ' . $status['name'];
                    if ($projectId) $target[] = 'project ' . $project['name'];
                    $flash = $done . ' task' . ($done === 1 ? '' : 's') . ' moved to ' . implode(' / ', $target) . '.';
                } else {
                    $flash = $done . ' task' . ($done === 1 ? '' : 's') . ' moved to project ' . $project['name'] . '.';
                }
                flash($flash . ($skipped ? ' ' . $skipped . ' skipped: their workflow does not hold the target stage.' : ''));
                redirect($returnUrl);
            }
            if ($action === 'add_status' && is_admin()) {
                $name=trim($_POST['name'] ?? '');
                // #51: a status always belongs to a workflow - the create
                // form's parent pick is REQUIRED. An empty or missing
                // submission is refused before any row or membership is
                // written (the name-scope check below still runs after, so
                // the refusal order matches the form's own order).
                $parentWorkflowId=(int)($_POST['parent_workflow_id'] ?? 0);
                if ($parentWorkflowId<=0) throw new RuntimeException('Choose a workflow.');
                // #294: the name is checked in the scope the status will live
                // in - the chosen parent workflow, or the parentless bucket
                // (classic board) when no parent is picked. A name another
                // workflow already holds is no conflict.
                if ($e=status_validation_error($pdo,$name,0,$parentWorkflowId)) throw new RuntimeException($e);
                // #42: same colour fields as the edit form - the picker value
                // unless the "Default colour" checkbox clears it.
                $color=isset($_POST['color_default'])?'':($_POST['color'] ?? '');
                if ($e=tb_status_color_validation_error($color)) throw new RuntimeException($e);
                // #231: the parent workflow of the create form (required since
                // #51). It is validated BEFORE any row is written, so an
                // invalid pick leaves the board untouched; a valid one joins
                // the workflow's kanban at the last position (the same move
                // the workflow edit page's own attach form makes) and the save
                // lands on that workflow's edit page, where the new column
                // shows.
                if ($parentWorkflowId>0) {
                    $pw=$pdo->prepare('SELECT id FROM workflows WHERE id=?'); $pw->execute([$parentWorkflowId]);
                    if (!$pw->fetchColumn()) throw new RuntimeException('Choose a valid workflow.');
                }
                // #218: the create form carries the status instructions - the
                // how-to text the assignees of a task holding this status follow.
                $instructions=tb_status_instructions_from_form($_POST['instructions'] ?? null);
                // #309 (v3): the Start default checkbox - exactly one status
                // carries the flag, so ticking it here clears the other rows
                // BEFORE the insert (an unticked or absent box inserts an
                // unflagged row and touches nothing else). The absent field
                // keeps every other add_status caller (the workflow page's
                // quick create form #219) byte-identical: it can create an
                // unflagged status, never move the flag.
                $tbStartDefault=isset($_POST['is_default_start'])?1:0;
                if ($tbStartDefault) $pdo->exec('UPDATE statuses SET is_default_start=0 WHERE is_default_start=1');
                $pdo->prepare('INSERT INTO statuses(name,sort_order,is_done,color,instructions,is_default_start) VALUES(?,?,?,?,?,?)')->execute([$name,(int)$pdo->query('SELECT COALESCE(MAX(sort_order),0)+1 FROM statuses')->fetchColumn(),isset($_POST['is_done'])?1:0,tb_status_color_normalized($color),$instructions,$tbStartDefault]);
                // #248: the id is captured IMMEDIATELY after the insert - on
                // PDO MySQL lastInsertId() reads 0 once another statement (the
                // sort-order MAX below) has run on the connection, so reading
                // it inside the membership insert wrote status_id=0 and died
                // on the workflow_statuses foreign key (SQLite tolerates the
                // late read, which is why the SQLite job never saw this).
                $statusId=(int)$pdo->lastInsertId();
                // #51: the parent is required, so the membership insert is
                // unconditional - the status always joins its workflow's
                // kanban and the save always lands on the workflow edit page.
                $ms=$pdo->prepare('SELECT COALESCE(MAX(sort_order),0) FROM workflow_statuses WHERE workflow_id=?');
                $ms->execute([$parentWorkflowId]);
                $pdo->prepare('INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES(?,?,?)')->execute([$parentWorkflowId,$statusId,(int)$ms->fetchColumn()+1]);
                flash('Status added to the workflow.');
                redirect('?page=workflow_edit&id=' . $parentWorkflowId);
            }
            if ($action === 'edit_status' && is_admin()) {
                $id=(int)($_POST['id'] ?? 0);
                $s=$pdo->prepare('SELECT id FROM statuses WHERE id=?'); $s->execute([$id]);
                if (!$s->fetch()) throw new RuntimeException('Status not found.');
                $name=trim($_POST['name'] ?? '');
                // #294: the name is checked in the status's OWN scope - the one
                // workflow it serves (#268), or the parentless bucket when it
                // serves none. Renaming a workflow's "In Review" to a name its
                // OWN workflow already holds is refused; the same name in
                // another workflow is none of this row's business.
                $tbScopeStmt=$pdo->prepare('SELECT MIN(workflow_id) FROM workflow_statuses WHERE status_id=?'); $tbScopeStmt->execute([$id]);
                $tbScopeWorkflowId=$tbScopeStmt->fetchColumn();
                if ($e=status_validation_error($pdo,$name,$id,$tbScopeWorkflowId===null?null:(int)$tbScopeWorkflowId)) throw new RuntimeException($e);
                // #42: the "Default colour" checkbox clears the stored colour;
                // otherwise the colour picker's #RRGGBB value is stored as-is.
                $color=isset($_POST['color_default'])?'' :($_POST['color'] ?? '');
                if ($e=tb_status_color_validation_error($color)) throw new RuntimeException($e);
                // #218: instructions update only when the field is part of the
                // POST - the statuses page's inline forms don't carry it, so a
                // row save there can never wipe the stored instructions, while
                // the status edit page (which renders the textarea) sets it.
                $instructions=tb_status_instructions_from_form(array_key_exists('instructions', $_POST) ? ($_POST['instructions'] ?? '') : null);
                // #231: the parent workflow of the status edit page -
                // the field is only honoured when the POST carries it (the
                // same contract the #218 instructions use), so the statuses
                // page's inline row forms never touch memberships and never
                // move the redirect. #51: when the POST does carry it, the
                // pick is REQUIRED - a status always belongs to a workflow,
                // so an explicit empty submission is refused before anything
                // is written. A chosen workflow is validated BEFORE the row
                // is written, then the save lands on the workflow
                // edit page.
                // #268: one workflow per status - picking a parent workflow
                // now MOVES the status to that workflow: a previous
                // membership in a DIFFERENT workflow is removed first (the
                // chosen workflow is the only owner), a membership in the
                // same workflow is kept as-is, and a status that served no
                // workflow yet joins at the last position. The straggler
                // tasks that hold the status inside the old workflow are not
                // touched here - the same contract the workflow edit page's
                // Remove button keeps (the board guards refuse a foreign
                // status, the operator fixes the stragglers with the same
                // tools).
                $tbHasParentField=array_key_exists('parent_workflow_id',$_POST);
                $parentWorkflowId=$tbHasParentField?(int)($_POST['parent_workflow_id'] ?? 0):0;
                if ($tbHasParentField && $parentWorkflowId<=0) throw new RuntimeException('Choose a workflow.');
                if ($parentWorkflowId>0) {
                    $pw=$pdo->prepare('SELECT id FROM workflows WHERE id=?'); $pw->execute([$parentWorkflowId]);
                    if (!$pw->fetchColumn()) throw new RuntimeException('Choose a valid workflow.');
                }
                // #309 (v3): the Start default checkbox rides the row on BOTH
                // edit_status POSTers (the statuses page's inline row form and
                // the status edit page render it from the stored state), so a
                // save can never silently clear or move the flag: ticked ->
                // this row is flagged and every other row is cleared first
                // (the EXACTLY-ONE invariant); unticked (an HTML checkbox the
                // visitor left empty is absent from the POST) -> only THIS row
                // unflags, the configured no-explicit-default state stays a
                // decision the administrator made, not an accident.
                $tbStartDefault=isset($_POST['is_default_start'])?1:0;
                if ($tbStartDefault) {
                    $tbClearStart=$pdo->prepare('UPDATE statuses SET is_default_start=0 WHERE id<>? AND is_default_start=1');
                    $tbClearStart->execute([$id]);
                }
                $pdo->prepare('UPDATE statuses SET name=?,sort_order=?,is_done=?,is_default_start=?,color=?'.($instructions===null?'':',instructions=?').' WHERE id=?')->execute($instructions===null
                    ? [$name,(int)($_POST['sort_order'] ?? 0),isset($_POST['is_done'])?1:0,$tbStartDefault,tb_status_color_normalized($color),$id]
                    : [$name,(int)($_POST['sort_order'] ?? 0),isset($_POST['is_done'])?1:0,$tbStartDefault,tb_status_color_normalized($color),$instructions,$id]);
                if ($parentWorkflowId>0) {
                    $tbPrev=$pdo->prepare('SELECT workflow_id FROM workflow_statuses WHERE status_id=?'); $tbPrev->execute([$id]);
                    $tbPrevWf=(int)($tbPrev->fetchColumn() ?: 0);
                    if ($tbPrevWf>0 && $tbPrevWf!==$parentWorkflowId) {
                        $pdo->prepare('DELETE FROM workflow_statuses WHERE status_id=? AND workflow_id=?')->execute([$id,$tbPrevWf]);
                    }
                    if (!workflow_has_status($pdo,$parentWorkflowId,$id)) {
                        $ms=$pdo->prepare('SELECT COALESCE(MAX(sort_order),0) FROM workflow_statuses WHERE workflow_id=?');
                        $ms->execute([$parentWorkflowId]);
                        $pdo->prepare('INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES(?,?,?)')->execute([$parentWorkflowId,$id,(int)$ms->fetchColumn()+1]);
                        flash($tbPrevWf>0 ? 'Status updated and moved to the workflow.' : 'Status updated and added to the workflow.');
                    } else {
                        flash('Status updated.');
                    }
                    redirect('?page=workflow_edit&id=' . $parentWorkflowId);
                }
                // #201: the statuses page's round trip is gone with the page -
                // the fallback redirect (a save that carried no parent field)
                // lands on the status edit page, a route that exists.
                flash('Status updated.'); redirect('?page=status_edit&id=' . $id);
            }
            if ($action === 'save_status_default_color' && is_admin()) {
                // #230 v2: the settings page's Default colour form - the
                // colour uncoloured status badges render with (v1 had the
                // form on the Task statuses page; the report asks for it on
                // the Settings page, so the save lands back there). The
                // classic-white checkbox stores the disable marker (the #106
                // dual shape); anything else must pass the strict #rrggbb
                // check, and the value is made effective for the rest of
                // this request the same way the logged-out indicator is.
                $classicWhite = !empty($_POST['classic_white']);
                $color = $classicWhite ? null : tb_status_color_normalized($_POST['color'] ?? '');
                if (!$classicWhite && ($e = tb_status_color_validation_error($color)) !== null) throw new RuntimeException($e);
                tb_status_default_color_save($pdo, $color);
                $GLOBALS['TB_STATUS_DEFAULT_COLOR'] = $color;
                flash($color === null ? 'Default status colour disabled - statuses without their own colour render the classic white badge.' : 'Default status colour saved.');
                redirect('?page=settings');
            }
            if ($action === 'delete_status' && is_admin()) {
                $id=(int)($_POST['id'] ?? 0);
                $s=$pdo->prepare('SELECT name FROM statuses WHERE id=?'); $s->execute([$id]);
                $name=(string)$s->fetchColumn();
                if ($name==='') throw new RuntimeException('Status not found.');
                $s=$pdo->prepare('SELECT COUNT(*) FROM tasks WHERE status_id=?'); $s->execute([$id]);
                $used=(int)$s->fetchColumn();
                if ($used>0) throw new RuntimeException('Cannot delete \''.$name.'\': '.$used.' task'.($used===1?' still uses':'s still use').' this status.');
                // #99 T3: a status named as a finish option's next status is
                // load-bearing exactly like a status tasks still use - the
                // option would strand mid-finish with no target to move the
                // task to. The DB FK is RESTRICT by design (the T1 schema
                // note); this guard is its friendly face, the same discipline
                // as the in-use refusal above.
                $nx=$pdo->prepare('SELECT COUNT(*) FROM status_outcomes WHERE next_status_id=?'); $nx->execute([$id]);
                $nxUsed=(int)$nx->fetchColumn();
                if ($nxUsed>0) throw new RuntimeException('Cannot delete \''.$name.'\': '.$nxUsed.' finish option'.($nxUsed===1?' still names':'s still name').' it as a next status.');
                if ((int)$pdo->query('SELECT COUNT(*) FROM statuses')->fetchColumn()<=1) throw new RuntimeException('Cannot delete \''.$name.'\': at least one status must remain.');
                // #201: the statuses page is gone - the delete lands on the
                // owning workflow's edit page (its kanban statuses table is
                // where the workflow's statuses live now), or the workflow
                // list when the row served none. The owner is resolved BEFORE
                // the delete: the FK cascade wipes the membership rows in the
                // same statement.
                $tbWf=$pdo->prepare('SELECT workflow_id FROM workflow_statuses WHERE status_id=?'); $tbWf->execute([$id]);
                $tbWfId=(int)($tbWf->fetchColumn() ?: 0);
                $pdo->prepare('DELETE FROM statuses WHERE id=?')->execute([$id]);
                tb_user_scope_cleanup($pdo,'status',$id); // #147 WP-T1: scope rows never outlive their target.
                flash('Status deleted.'); redirect($tbWfId>0 ? '?page=workflow_edit&id='.$tbWfId : '?page=workflows');
            }
            // Workflow automation MVP (#99 T3): the finish options repeater
            // and the worker pool multi-select on the status edit page. The
            // saves ride the T2 data helpers - outcome_validation_error()
            // gives the friendly refusal (the message lands in the same
            // error banner the status saves use and the page re-renders with
            // the posted values kept), save_status_outcome() writes the row
            // (id pinned to this status, so a stale form can never move an
            // option across statuses), set_status_workers() replaces the
            // pool in one transaction. Every action is admin-gated like the
            // status saves around it and lands back on the page it was
            // posted from.
            if ($action === 'add_status_outcome' && is_admin()) {
                $id=(int)($_POST['id'] ?? 0);
                $s=$pdo->prepare('SELECT id FROM statuses WHERE id=?'); $s->execute([$id]);
                if (!$s->fetch()) throw new RuntimeException('Status not found.');
                // The form's `id` names the STATUS (the page the repeater is
                // on); the add path must not read it as the outcome row id,
                // or the save takes the update branch and refuses. The row id
                // is born in the INSERT.
                $tbOutcomeForm=$_POST; unset($tbOutcomeForm['id']);
                save_status_outcome($pdo,$id,$tbOutcomeForm);
                flash('Finish option added.'); redirect('?page=status_edit&id='.$id);
            }
            if ($action === 'edit_status_outcome' && is_admin()) {
                $id=(int)($_POST['id'] ?? 0);
                $s=$pdo->prepare('SELECT id FROM statuses WHERE id=?'); $s->execute([$id]);
                if (!$s->fetch()) throw new RuntimeException('Status not found.');
                $oid=(int)($_POST['outcome_id'] ?? 0);
                if ($oid<=0) throw new RuntimeException('Finish option not found.');
                save_status_outcome($pdo,$id,['id'=>$oid]+$_POST);
                flash('Finish option saved.'); redirect('?page=status_edit&id='.$id);
            }
            if ($action === 'delete_status_outcome' && is_admin()) {
                $id=(int)($_POST['id'] ?? 0);
                if (!delete_status_outcome($pdo,(int)($_POST['outcome_id'] ?? 0))) throw new RuntimeException('Finish option not found.');
                flash('Finish option removed.'); redirect('?page=status_edit&id='.$id);
            }
            if ($action === 'save_status_workers' && is_admin()) {
                $id=(int)($_POST['id'] ?? 0);
                set_status_workers($pdo,$id,(array)($_POST['workers'] ?? []));
                flash('Worker pool saved.'); redirect('?page=status_edit&id='.$id);
            }
            // Ticket types CRUD (#304, department-scoped per #44): the
            // managed catalog under the departments 1:N relation. The same
            // discipline the status actions carry - is_admin gate,
            // validation BEFORE any write, the friendly uniqueness error
            // matching the (dept_scope, name) UNIQUE index (#294
            // discipline), and the delete guard that refuses while a task
            // still stores the row's 'tt<id>' token.
            if ($action === 'add_ticket_type' && is_admin()) {
                $name = trim($_POST['name'] ?? '');
                $ttDepartmentId = (int)($_POST['department_id'] ?? 0);
                if ($ttDepartmentId > 0) {
                    $ttDept = $pdo->prepare('SELECT id FROM departments WHERE id=?'); $ttDept->execute([$ttDepartmentId]);
                    if (!$ttDept->fetchColumn()) throw new RuntimeException('Choose a valid department.');
                }
                if ($e = ticket_type_validation_error($pdo, $name, $ttDepartmentId)) throw new RuntimeException($e);
                $mx = $pdo->prepare('SELECT COALESCE(MAX(sort_order),0)+1 FROM ticket_types WHERE dept_scope=?');
                $mx->execute([$ttDepartmentId]);
                $pdo->prepare('INSERT INTO ticket_types(department_id,dept_scope,name,sort_order,created_at) VALUES(?,?,?,?,?)')->execute([$ttDepartmentId ?: null, $ttDepartmentId, $name, (int)$mx->fetchColumn(), time()]);
                flash('Ticket type added.'); redirect('?page=ticket_types' . ($ttDepartmentId > 0 ? '&department=' . $ttDepartmentId : ''));
            }
            if ($action === 'edit_ticket_type' && is_admin()) {
                $id = (int)($_POST['id'] ?? 0);
                $s = $pdo->prepare('SELECT id FROM ticket_types WHERE id=?'); $s->execute([$id]);
                if (!$s->fetchColumn()) throw new RuntimeException('Ticket type not found.');
                $name = trim($_POST['name'] ?? '');
                $ttDepartmentId = (int)($_POST['department_id'] ?? 0);
                if ($ttDepartmentId > 0) {
                    $ttDept = $pdo->prepare('SELECT id FROM departments WHERE id=?'); $ttDept->execute([$ttDepartmentId]);
                    if (!$ttDept->fetchColumn()) throw new RuntimeException('Choose a valid department.');
                }
                if ($e = ticket_type_validation_error($pdo, $name, $ttDepartmentId, $id)) throw new RuntimeException($e);
                $pdo->prepare('UPDATE ticket_types SET department_id=?, dept_scope=?, name=?, sort_order=? WHERE id=?')->execute([$ttDepartmentId ?: null, $ttDepartmentId, $name, max(0, (int)($_POST['sort_order'] ?? 0)), $id]);
                flash('Ticket type updated.'); redirect('?page=ticket_types' . ($ttDepartmentId > 0 ? '&department=' . $ttDepartmentId : ''));
            }
            if ($action === 'delete_ticket_type' && is_admin()) {
                $id = (int)($_POST['id'] ?? 0);
                $s = $pdo->prepare('SELECT name FROM ticket_types WHERE id=?'); $s->execute([$id]);
                $name = (string)$s->fetchColumn();
                if ($name === '') throw new RuntimeException('Ticket type not found.');
                $s = $pdo->prepare('SELECT COUNT(*) FROM tasks WHERE ticket_type=?');
                $s->execute([tb_ticket_type_managed_token($id)]);
                $used = (int)$s->fetchColumn();
                if ($used > 0) throw new RuntimeException('Cannot delete \''.$name.'\': '.$used.' task'.($used===1?' still uses':'s still use').' this ticket type.');
                $pdo->prepare('DELETE FROM ticket_types WHERE id=?')->execute([$id]);
                flash('Ticket type deleted.'); redirect('?page=ticket_types');
            }
            // #201: the reorder_statuses action retired with the statuses
            // page - its only POSTing surface was that page's drag & arrows.
            // The reorder capability survives per workflow on the workflow
            // edit page (reorder_workflow_statuses + move_workflow_status),
            // which is the only display order a board ever read.
            if ($action === 'reorder_workflows') {
                // Drag & drop ordering of the workflow list (#220): the same
                // contract the statuses page has shipped since #156, on the
                // same shared helper - only known workflow ids take a
                // position, every stored workflow keeps one, the renumber is
                // one transaction, an empty submission is refused honestly.
                // #188 (manager user role): the drag order is workspace config -
                // the manager tier joins the administrator-only gate; a plain
                // user's attempt still answers the same 403 (unlike the page
                // itself, which stays readable).
                if (!can_manage_workspace()) { http_response_code(403); exit('Forbidden.'); }
                tb_apply_row_order($pdo, 'workflows', (array)($_POST['order'] ?? []));
                flash('Workflow order updated.');
                redirect('?page=workflows');
            }
            if ($action === 'save_activity_levels' && is_admin()) {
                // Activity status periods (#34): the settings form's rows are
                // parsed into the storage shape, validated, stored and made
                // effective for the rest of this request.
                $levels = tb_activity_levels_from_form((array)($_POST['levels'] ?? []));
                if ($e = tb_activity_levels_validation_error($levels)) throw new RuntimeException($e);
                tb_save_activity_levels($pdo, $levels);
                $GLOBALS['TB_ACTIVITY_LEVELS'] = $levels;
                flash('Activity status periods saved.');
                redirect('?page=activity_settings');
            }
            if ($action === 'reset_activity_levels' && is_admin()) {
                tb_save_activity_levels($pdo, null);
                unset($GLOBALS['TB_ACTIVITY_LEVELS']);
                flash('Activity status periods reset to the built-in defaults.');
                redirect('?page=activity_settings');
            }
            if ($action === 'save_logged_out_indicator' && is_admin()) {
                // The logged-out indicator (#106): the settings form's style +
                // character are parsed into the storage shape, validated,
                // stored (null stores the disable marker) and made effective
                // for the rest of this request.
                $indicator = tb_logged_out_indicator_from_form($_POST);
                if ($indicator !== null && ($e = tb_logged_out_indicator_validation_error($indicator)) !== null) throw new RuntimeException($e);
                tb_save_logged_out_indicator($pdo, $indicator);
                $GLOBALS['TB_LOGGED_OUT_INDICATOR'] = $indicator;
                flash($indicator === null ? 'Logged-out indicator disabled.' : 'Logged-out indicator saved.');
                redirect('?page=activity_settings');
            }
            if ($action === 'save_presence_settings' && is_admin()) {
                tb_presence_settings_write($pdo, tb_presence_settings_from_form($_POST));
                flash('Online time settings saved.');
                redirect('?page=activity_settings');
            }
            if ($action === 'add_user' && is_admin()) {
                $name=trim($_POST['username'] ?? ''); $display=trim($_POST['display_name'] ?? ''); $pass=$_POST['password'] ?? '';
                if ($name==='' || $display==='' || strlen($pass)<10) throw new RuntimeException('Enter username, display name and a password of at least 10 characters.');
                if (tb_char_length($name) > 80 || tb_char_length($display) > 120) throw new RuntimeException('Username is limited to 80 and display name to 120 characters.');
                // #294: the duplicate username is a FIELD error like every other -
                // the friendly message the edit_user path already carries, so the
                // failed create re-renders the form with the typed values instead
                // of surfacing the raw UNIQUE-constraint SQLSTATE.
                $s=$pdo->prepare('SELECT 1 FROM users WHERE username=?'); $s->execute([$name]);
                if ($s->fetch()) throw new RuntimeException('This username is already taken.');
                // User hierarchy (#12): the ORG pick rides the shared guard -
                // a create has no row yet, so the guard answers the existence
                // of the picked account (0/'' normalize to NULL, a root).
                $superiorId=tb_user_superior_validate($pdo, 0, $_POST['superior_id'] ?? null);
                // #188 (manager user role): the role arrives from the create
                // form's select - whitelisted against the three tiers, so a
                // crafted value lands on the plain user default.
                $tbRole = in_array($_POST['role'] ?? 'user', ['admin','manager','user'], true) ? ($_POST['role'] ?? 'user') : 'user';
                $pdo->prepare('INSERT INTO users(username,password_hash,display_name,role,superior_id,created_at) VALUES(?,?,?,?,?,?)')->execute([$name,password_hash($pass,PASSWORD_DEFAULT),$display,$tbRole,$superiorId,time()]);
                tb_user_departments_save($pdo, (int)$pdo->lastInsertId(), (array)($_POST['departments'] ?? [])); // #52: the create form's department assignment.
                flash('User created.'); redirect('?page=users');
            }
            if ($action === 'block_user' && is_admin()) {
                // #15 (parent #14): blocking terminates the account's sessions
                // immediately - the epoch bump does the work on the account's
                // very next request, so the force-logout checkbox on the #16
                // row form only changes the wording of the confirm and the
                // flash, never the enforcement.
                $id=(int)($_POST['id'] ?? 0);
                if ($id===(int)user()['id']) throw new RuntimeException('You cannot block your own account.');
                $s=$pdo->prepare('SELECT id, role, blocked FROM users WHERE id=?'); $s->execute([$id]); $target=$s->fetch();
                if (!$target) throw new RuntimeException('User not found.');
                if ((int)$target['blocked']===1) throw new RuntimeException('This account is already blocked.');
                // Belt-and-suspenders net: the actor is themselves an active
                // admin, so zero remaining active admins is only reachable
                // through the self-block above - the count check keeps the
                // promise true even if that ever changes.
                if ($target['role']==='admin' && (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin' AND blocked=0 AND id<>".(int)$id)->fetchColumn()<1) throw new RuntimeException('At least one administrator must remain.');
                $pdo->prepare('UPDATE users SET blocked=1, sess_epoch=sess_epoch+1 WHERE id=?')->execute([$id]);
                // User hierarchy (#12): a blocked account cannot keep reports -
                // the picks clear the moment the block lands, so the ORG line
                // stays clean while the account is out.
                $pdo->prepare('UPDATE users SET superior_id=NULL WHERE superior_id=?')->execute([$id]);
                flash('User blocked. Their sessions are terminated.');
                redirect('?page=users');
            }
            if ($action === 'unblock_user' && is_admin()) {
                // #15: unblocking restores sign-in; the old sessions are
                // already gone (their epoch no longer matches), so the user
                // starts fresh.
                $id=(int)($_POST['id'] ?? 0);
                $s=$pdo->prepare('SELECT id, blocked FROM users WHERE id=?'); $s->execute([$id]); $target=$s->fetch();
                if (!$target) throw new RuntimeException('User not found.');
                if ((int)$target['blocked']!==1) throw new RuntimeException('This account is not blocked.');
                $pdo->prepare('UPDATE users SET blocked=0 WHERE id=?')->execute([$id]);
                flash('User unblocked. They can sign in again.');
                redirect('?page=users');
            }
            if ($action === 'edit_user' && is_admin()) {
                $id=(int)($_POST['id'] ?? 0);
                $s=$pdo->prepare('SELECT id,username,role,max_active_tasks FROM users WHERE id=?'); $s->execute([$id]); $target=$s->fetch();
                if (!$target) throw new RuntimeException('User not found.');
                $name=trim($_POST['username'] ?? ''); $display=trim($_POST['display_name'] ?? '');
                // #188 (manager user role): whitelisted against the three tiers -
                // a crafted or stale value lands on the plain user default.
                $role=in_array($_POST['role'] ?? 'user', ['admin','manager','user'], true) ? ($_POST['role'] ?? 'user') : 'user';
                $pass=$_POST['password'] ?? '';
                if ($name==='' || $display==='') throw new RuntimeException('Enter a username and a display name.');
                if (mb_strlen($name)>80) throw new RuntimeException('The username is too long (max 80 characters).');
                if (mb_strlen($display)>120) throw new RuntimeException('The display name is too long (max 120 characters).');
                if ($pass!=='' && strlen($pass)<10) throw new RuntimeException('Use a password with at least 10 characters, or leave the field empty to keep the current one.');
                $s=$pdo->prepare('SELECT 1 FROM users WHERE username=? AND id<>?'); $s->execute([$name,$id]);
                if ($s->fetch()) throw new RuntimeException('This username is already taken.');
                if ($target['role']==='admin' && $role!=='admin' && (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn()<=1) throw new RuntimeException('At least one administrator must remain.'); // #188: a manager demotion leaves the board adminless the same way
                // User hierarchy (#12): the ORG pick validates through the
                // shared guard - no self-parenting, no pick inside the user's
                // own subtree (that would loop the tree), the picked account
                // must exist.
                $superiorId=tb_user_superior_validate($pdo, $id, $_POST['superior_id'] ?? null);
                // Workflow automation (#99 T4): the pool size rides the same
                // save. The guard refuses anything but a whole number 1-100;
                // an absent field (a caller that predates the input) keeps
                // the stored value instead of resetting it.
                $maxActiveTasks=tb_user_max_active_tasks_validate($_POST['max_active_tasks'] ?? null) ?? (int)($target['max_active_tasks'] ?? 1);
                if ($pass!=='') {
                    $pdo->prepare('UPDATE users SET username=?,display_name=?,role=?,password_hash=?,superior_id=?,max_active_tasks=? WHERE id=?')->execute([$name,$display,$role,password_hash($pass,PASSWORD_DEFAULT),$superiorId,$maxActiveTasks,$id]);
                } else {
                    $pdo->prepare('UPDATE users SET username=?,display_name=?,role=?,superior_id=?,max_active_tasks=? WHERE id=?')->execute([$name,$display,$role,$superiorId,$maxActiveTasks,$id]);
                }
                tb_user_pref_set($pdo, $id, TB_PRESENCE_SELF_VIEW_PREF, !empty($_POST['presence_self_view']) ? '1' : '0');
                if ((int)user()['id']===$id) {
                    // Rebuild the session from the updated row instead of a hand-picked
                    // field list: the old copy dropped the theme key, so renaming your
                    // own account flipped dark mode back to light (#61). The preference
                    // itself is already stored id-based (users.theme on users.id) and
                    // was never lost in the database - only in the session.
                    $s=$pdo->prepare('SELECT id,username,display_name,role,theme,last_seen_at,logged_out FROM users WHERE id=?'); $s->execute([$id]);
                    $fresh=$s->fetch();
                    if (is_array($fresh)) $_SESSION['user'] = tb_session_user($fresh);
                }
                tb_user_departments_save($pdo, $id, (array)($_POST['departments'] ?? [])); // #52: replace-all department assignment.
                // Worker pool predefined (#147 WP-T3): the four optional scope
                // sets ride the same save. Each is a replace-all write of the
                // posted picks; an absent or empty key clears the type's rows
                // (empty = all), and every posted id is validated against its
                // target table inside set_user_scopes() before anything is
                // written - an unknown pick refuses the whole save with the
                // same friendly error the fields above use.
                foreach (USER_SCOPE_TYPES as $tbScopeType) {
                    $tbScopeField = ['department' => 'scope_departments', 'project' => 'scope_projects', 'workflow' => 'scope_workflows', 'status' => 'scope_statuses'][$tbScopeType];
                    set_user_scopes($pdo, $id, $tbScopeType, (array)($_POST[$tbScopeField] ?? []));
                }
                flash('User updated.'); redirect('?page=users');
            }
            if ($action === 'delete_user' && is_admin()) {
                $id=(int)($_POST['id'] ?? 0);
                if ($id===(int)user()['id']) throw new RuntimeException('You cannot delete your own account.');
                $s=$pdo->prepare('SELECT role FROM users WHERE id=?'); $s->execute([$id]); $target=$s->fetch();
                if (!$target) throw new RuntimeException('User not found.');
                if ($target['role']==='admin' && (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn()<=1) throw new RuntimeException('At least one administrator must remain.');
                // User hierarchy (#12): the reports' superior clears with the
                // account. The explicit UPDATE keeps the cleanup dialect-safe
                // (the SQLite harness runs with FK enforcement off); the
                // fk_user_superior ON DELETE SET NULL is the MySQL-side net.
                $pdo->prepare('UPDATE users SET superior_id=NULL WHERE superior_id=?')->execute([$id]);
                $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$id]);
                flash('User deleted. Their tasks, comments and attachments were kept.'); redirect('?page=users');
            }
            if ($action === 'cleanup_uploads' && is_admin()) {
                // Orphan sweep (#38 v2): hard-delete every uploads/ file that
                // no attachment row references anymore, so the folder never
                // accumulates leftovers from deletes or failed uploads.
                $removed = tb_cleanup_orphan_uploads($pdo);
                flash($removed === 0 ? 'No orphaned attachment files found.' : $removed.' orphaned attachment file(s) removed.');
                redirect('?page=admin');
            }
            if ($action === 'save_activity_retention' && is_admin()) {
                // Activity-log retention (#185): an empty field stores the
                // forever marker, a number the retention in days (the helper
                // clamps 1..3650 on every read). The cron purge applies it.
                $rawRetention = trim((string)($_POST['activity_retention_days'] ?? ''));
                if ($rawRetention === '') {
                    tb_save_activity_retention_days($pdo, null);
                    flash('Activity log retention cleared - the rows are kept forever.');
                } elseif (!ctype_digit($rawRetention) || (int)$rawRetention < 1 || (int)$rawRetention > 3650) {
                    throw new RuntimeException('The retention must be a number of days between 1 and 3650, or empty for forever.');
                } else {
                    tb_save_activity_retention_days($pdo, (int)$rawRetention);
                    flash('Activity log retention set to ' . (int)$rawRetention . ' day(s).');
                }
                redirect('?page=settings');
            }
            if ($action === 'save_cron_log_retention' && is_admin()) {
                // Cron-log retention (#178): the same contract the activity
                // retention saves - empty stores the forever marker, a number
                // the retention in days (clamped 1..3650 on every read). The
                // cron purge applies it to logs/cron.log on every call.
                $rawRetention = trim((string)($_POST['cron_log_retention_days'] ?? ''));
                if ($rawRetention === '') {
                    tb_save_cron_log_retention_days($pdo, null);
                    flash('Cron log retention cleared - the entries are kept forever.');
                } elseif (!ctype_digit($rawRetention) || (int)$rawRetention < 1 || (int)$rawRetention > 3650) {
                    throw new RuntimeException('The retention must be a number of days between 1 and 3650, or empty for forever.');
                } else {
                    tb_save_cron_log_retention_days($pdo, (int)$rawRetention);
                    flash('Cron log retention set to ' . (int)$rawRetention . ' day(s).');
                }
                redirect('?page=settings');
            }
            if ($action === 'save_cron_token') {
                // #203 (the Cron token card): the endpoint secret no longer
                // needs a config.php deploy. A non-empty value upserts the
                // app_settings override (a UI save wins over config.php),
                // an empty value removes the override so config.php governs
                // again. Explicit 403 gate (the ManagerRoleTest shape, not
                // the fall-through &&): a plain user or an anonymous POST
                // answers Forbidden and stores nothing; CSRF rides the
                // app-wide verify_csrf() gate like every dispatcher action.
                if (!is_admin()) { http_response_code(403); exit('Forbidden.'); }
                $rawToken = trim((string)($_POST['cron_token'] ?? ''));
                if ($rawToken !== '' && (preg_match('/\s/', $rawToken) || strlen($rawToken) < 16 || strlen($rawToken) > 255)) {
                    throw new RuntimeException('The cron token must be 16-255 characters with no whitespace - use the card\'s Generate button or paste a secret of that shape.');
                }
                tb_save_cron_token($pdo, $rawToken);
                flash($rawToken === ''
                    ? 'Cron token cleared - config.php\'s cron_token governs again (an empty config token keeps the endpoint off).'
                    : 'Cron token saved - the endpoint accepts this secret now. Use the card\'s cron URL link to copy the address the hosting cron calls.');
                redirect('?page=settings');
            }
            if ($action === 'save_project') {
                // #188 (manager user role): a project is workspace config -
                // the create stays with the managers, the edit keeps the
                // creator carve-out (a plain user manages their own rows).
                $id = (int)($_POST['id'] ?? 0);
                $name = trim($_POST['name'] ?? '');
                $description = trim($_POST['description'] ?? '');
                if ($name === '') throw new RuntimeException('Project name is required.');
                $assignees = array_values(array_unique(array_map('intval', $_POST['assignees'] ?? [])));
                if ($id) {
                    $tbProject = find_project($pdo, $id);
                    if (!$tbProject) throw new RuntimeException('Project not found.');
                    if (!can_manage_workspace() && (int)$tbProject['created_by'] !== (int)user()['id']) throw new RuntimeException('Only a manager, administrator or project creator can edit this project.');
                    $pdo->prepare('UPDATE projects SET name=?,description=? WHERE id=?')->execute([$name,$description,$id]);
                } else {
                    if (!can_manage_workspace()) throw new RuntimeException('Only a manager or administrator can create projects.');
                    $pdo->prepare('INSERT INTO projects(name,description,created_by,created_at,updated_at) VALUES(?,?,?,?,?)')->execute([$name,$description,user()['id'],time(),time()]);
                    $id = (int)$pdo->lastInsertId();
                }
                $pdo->prepare('DELETE FROM project_assignees WHERE project_id=?')->execute([$id]);
                $a = $pdo->prepare('INSERT IGNORE INTO project_assignees(project_id,user_id) VALUES(?,?)');
                foreach ($assignees as $uid) $a->execute([$id,$uid]);
                redirect('?page=project&id=' . $id);
            }
            if ($action === 'delete_project') {
                $id = (int)$_POST['id'];
                $project = find_project($pdo, $id);
                if (!$project) throw new RuntimeException('Project not found.');
                if (!can_manage_workspace() && (int)$project['created_by'] !== (int)user()['id']) throw new RuntimeException('Only a manager, administrator or project creator can delete this project.');
                // The stored attachment files go with the project (#36): the FK
                // cascade removes the rows, the files are hard-deleted here -
                // the same discipline the know-how delete carries (tb_delete
                // above) so the uploads/ folder never accumulates orphans.
                $ps=$pdo->prepare('SELECT stored_name FROM project_attachments WHERE project_id=?'); $ps->execute([$id]);
                tb_unlink_stored_files(array_map('strval', $ps->fetchAll(PDO::FETCH_COLUMN)));
                $pdo->prepare('DELETE FROM project_attachments WHERE project_id=?')->execute([$id]);
                $pdo->prepare('DELETE FROM projects WHERE id=?')->execute([$id]);
                tb_user_scope_cleanup($pdo,'project',$id); // #147 WP-T1: scope rows never outlive their target.
                $returnUrl = $_POST['return'] ?? '';
                flash('Project deleted.');
                redirect(is_string($returnUrl) && str_starts_with($returnUrl, '?page=projects') ? $returnUrl : '?page=projects');
            }
            if ($action === 'bulk_delete_projects') {
                $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['project_ids'] ?? [])), fn($v) => $v > 0)));
                if (!$ids) throw new RuntimeException('Select at least one project to delete.');
                $returnUrl = $_POST['return'] ?? '';
                $returnUrl = is_string($returnUrl) && str_starts_with($returnUrl, '?page=projects') ? $returnUrl : '?page=projects';
                // Capture every captured project's attachment files BEFORE the
                // bulk runs (#36), then sweep only the files whose project is
                // actually gone: a skipped project keeps its rows (the per-row
                // permission inside tb_bulk_apply) and its files must survive.
                $ph=implode(',',array_fill(0,count($ids),'?'));
                $ps=$pdo->prepare("SELECT project_id,stored_name FROM project_attachments WHERE project_id IN ($ph)"); $ps->execute($ids);
                $bulkFiles=[];
                foreach ($ps->fetchAll() as $row) $bulkFiles[(int)$row['project_id']][]= (string)$row['stored_name'];
                $result = tb_bulk_apply(
                    $pdo,
                    $ids,
                    'SELECT created_by FROM projects WHERE id=?',
                    'DELETE FROM projects WHERE id=?'
                );
                // #147 WP-T1: sweep the scope rows of the projects the bulk
                // really removed - guarded by the orphan check, so a
                // permission-skipped project keeps its rows untouched.
                $ph=implode(',',array_fill(0,count($ids),'?'));
                $pdo->prepare("DELETE FROM user_scopes WHERE scope_type='project' AND scope_id IN ($ph) AND scope_id NOT IN (SELECT id FROM projects)")->execute($ids);
                $st=$pdo->prepare('SELECT 1 FROM projects WHERE id=?');
                foreach ($bulkFiles as $projectId => $storedNames) {
                    $st->execute([$projectId]);
                    if (!$st->fetchColumn()) tb_unlink_stored_files($storedNames);
                }
                flash(tb_bulk_flash($result['done'], $result['skipped'], 'project', 'deleted', 'only managers, administrators or the project creator can delete a project.'));
                redirect($returnUrl);
            }
            if ($action === 'project_upload') {
                // The task upload flow verbatim (#36), aimed at the project
                // attachment table: same guards, same refusal messages, same
                // detected-content allow-list - one handler shape so the two
                // surfaces cannot drift. The #31 replace contract travels with
                // it: a same-name upload takes the existing row's place (one
                // current entry per name, the superseded file hard-deleted),
                // the rule is the #38 delete rule - an administrator or the
                // existing attachment's uploader - refused before a byte is
                // stored. Projects keep no task_history-style surface (the
                // know-hows neither); the observable trail is the re-rendered
                // section (current uploader + size) plus the flash, and the
                // activities audit logs the POST itself.
                $id=(int)($_POST['project_id'] ?? 0);
                if (!project_exists($pdo,$id)) throw new RuntimeException('Project not found.');
                if (empty($_FILES['file']['tmp_name'])) {
                    $tbFileErr = (int)($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE);
                    if (isset($_FILES['file']) && is_array($_FILES['file']) && $tbFileErr !== UPLOAD_ERR_NO_FILE && $tbFileErr !== UPLOAD_ERR_OK) throw new RuntimeException('Upload rejected: the server refused the file (larger than the per-file upload limit, or a transfer error).');
                    throw new RuntimeException('Choose a file.');
                }
                $file=$_FILES['file'];
                if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > (int)$config['max_upload_bytes']) throw new RuntimeException('Upload failed or file exceeds the configured size limit.');
                $mime=tb_upload_mime($file['tmp_name'],(string)$file['name']); // #82: the sniff-vs-extension rule, one source for all four paths
                if (!in_array($mime,TASK_BOARD_UPLOAD_MIMES,true)) throw new RuntimeException('This file type is not allowed.');
                $original=basename($file['name']);
                // Task #90: the project surface denies same-name uploads the
                // same way the task surface does - one check shape, one
                // refusal builder, one card render, the two surfaces cannot
                // drift. The check runs across ALL project attachments
                // regardless of owner, refuses before a byte is stored, and
                // the refusal names the colliding file and the next free -vN
                // name. A different name appends a new attachment as before.
                $s=$pdo->prepare('SELECT original_name FROM project_attachments WHERE project_id=?');
                $s->execute([$id]);
                $tbTaken=$s->fetchAll(PDO::FETCH_COLUMN);
                if (in_array($original,$tbTaken,true)) throw new TbAttachmentRefusalException(tb_attachment_same_name_refusal('project',$original,$tbTaken));
                $dir=__DIR__.'/uploads'; if (!is_dir($dir)) mkdir($dir,0750,true);
                $stored=bin2hex(random_bytes(20));
                if (!move_uploaded_file($file['tmp_name'],$dir.'/'.$stored)) throw new RuntimeException('Could not save uploaded file.');
                $pdo->prepare('INSERT INTO project_attachments(project_id,user_id,stored_name,original_name,mime_type,file_size,created_at) VALUES(?,?,?,?,?,?,?)')->execute([$id,user()['id'],$stored,$original,$mime,$file['size'],time()]);
                flash('Attachment uploaded.');
                redirect('?page=project&id='.$id);
            }
            if ($action === 'project_delete_attachment') {
                // The #38 delete rule rides the shared tb_attachment_can_modify()
                // helper (#36) - the same helper answers the project replace
                // path above, so the who-may-touch contract cannot drift.
                $id = (int)($_POST['attachment_id'] ?? 0);
                $s=$pdo->prepare('SELECT * FROM project_attachments WHERE id=?'); $s->execute([$id]);
                $attachment=$s->fetch();
                if (!$attachment) throw new RuntimeException('Attachment not found.');
                if (!tb_attachment_can_modify($attachment)) throw new RuntimeException('Only an administrator or the uploader can delete an attachment.');
                $pdo->prepare('DELETE FROM project_attachments WHERE id=?')->execute([$id]);
                // tb_attachment_path() keeps the unlink inside uploads/ even
                // for a tampered stored_name row.
                $storedFile = tb_attachment_path((string)$attachment['stored_name']);
                if (is_file($storedFile)) unlink($storedFile);
                flash('Attachment deleted.'); redirect('?page=project&id='.$attachment['project_id']);
            }
            if ($action === 'task_finish') {
                // Task #99 T7: the finish backend - the MVP doc's Finish action
                // in ONE transaction. The endpoint is POST-only (page=task_finish,
                // action=task_finish, app-wide CSRF gate); T8 renders the form on
                // the task view. Validation answers BEFORE any write and returns
                // to the task the user came from, so a refusal is visible where
                // the Finish button lives and nothing is saved half-way. The
                // option-belongs-to-current-status check IS the freshness guard
                // here: the outcome is validated against the status the task
                // holds at finish time, so a stale form cannot finish against a
                // moved task. Assign modes replace the roster (the doc's step 5):
                // keep leaves it, unassign clears it, creator sends it to the
                // task creator, superior sends it to the finishing user's
                // superior (the doc's "user has no superior" fallback speaks of
                // the user who acts); deleted creator or missing superior fall
                // back to unassign per the doc. History is one event row,
                // 'Finished: <label>', written after the commit so the notified
                // roster is the final one (the set_task_assignees discipline).
                // After the commit the engine runs: the task that ended up
                // unassigned goes through auto_assign_task, then process_queue
                // serves the freed capacity (the doc's steps 7).
                $id = (int)($_POST['task_id'] ?? 0);
                $t = find_task($pdo, $id);
                if (!$t) throw new RuntimeException('Task not found.');
                if (task_is_archived($t)) throw new RuntimeException('This task is archived and read-only. Restore it from the archive first.');
                $me = user();
                $s = $pdo->prepare('SELECT COUNT(*) FROM task_assignees WHERE task_id=? AND user_id=?');
                $s->execute([$id, (int)$me['id']]);
                $isAssignee = (int)$s->fetchColumn() > 0;
                if (!$isAssignee && !is_admin()) {
                    flash('Only an assignee of this task (or an admin) can finish it.', 'alert-danger');
                    redirect('?page=task&id=' . $id);
                }
                $outcomeId = (int)($_POST['outcome_id'] ?? 0);
                $outcome = null;
                foreach (get_status_outcomes($pdo, (int)$t['status_id']) as $o) {
                    if ((int)$o['id'] === $outcomeId) { $outcome = $o; break; }
                }
                if (!$outcome) {
                    flash('Choose a finish option that belongs to the task\'s current status.', 'alert-danger');
                    redirect('?page=task&id=' . $id);
                }
                $commentBody = trim((string)($_POST['comment'] ?? ''));
                if ((int)$outcome['require_comment'] === 1 && $commentBody === '') {
                    flash('This finish option requires a comment.', 'alert-danger');
                    redirect('?page=task&id=' . $id);
                }
                $assignMode = (string)$outcome['assign_mode'];
                $nextStatusId = $outcome['next_status_id'] !== null ? (int)$outcome['next_status_id'] : 0;
                if ($nextStatusId > 0) {
                    if (!status_exists($pdo, $nextStatusId)) {
                        flash('The finish option\'s next status no longer exists.', 'alert-danger');
                        redirect('?page=task&id=' . $id);
                    }
                    // Workflow guard (#187): the same refusal every status move
                    // answers - even a tampered outcome row cannot park the
                    // task outside its workflow.
                    if (!empty($t['workflow_id']) && !workflow_has_status($pdo, (int)$t['workflow_id'], $nextStatusId) && !task_cross_workflow_allowed($t)) {
                        flash('The finish option\'s next status does not belong to the task\'s workflow.', 'alert-danger');
                        redirect('?page=task&id=' . $id);
                    }
                }
                // Resolve the roster the finish leaves behind (step 5).
                $hStmt = $pdo->prepare('SELECT user_id FROM task_assignees WHERE task_id=?');
                $hStmt->execute([$id]);
                $oldAssigneeIds = array_map('intval', $hStmt->fetchAll(PDO::FETCH_COLUMN));
                $newAssigneeIds = null; // null = keep (no write)
                if ($assignMode === 'unassign') {
                    $newAssigneeIds = [];
                } elseif ($assignMode === 'creator') {
                    $creatorId = (int)$t['created_by'];
                    $newAssigneeIds = ($creatorId > 0 && user_exists($pdo, $creatorId)) ? [$creatorId] : [];
                } elseif ($assignMode === 'superior') {
                    $s = $pdo->prepare('SELECT superior_id FROM users WHERE id=?');
                    $s->execute([(int)$me['id']]);
                    $superiorId = (int)$s->fetchColumn();
                    $newAssigneeIds = ($superiorId > 0 && user_exists($pdo, $superiorId)) ? [$superiorId] : [];
                }
                $statusName = null;
                if ($nextStatusId > 0) {
                    $s = $pdo->prepare('SELECT name FROM statuses WHERE id=?');
                    $s->execute([$nextStatusId]);
                    $statusName = (string)$s->fetchColumn();
                }
                $pdo->beginTransaction();
                try {
                    if ($commentBody !== '') {
                        $pdo->prepare('INSERT INTO comments(task_id,user_id,body,created_at) VALUES(?,?,?,?)')
                            ->execute([$id, (int)$me['id'], $commentBody, time()]);
                    }
                    if ($nextStatusId > 0 && $nextStatusId !== (int)$t['status_id']) {
                        $pdo->prepare('UPDATE tasks SET status_id=?, updated_at=? WHERE id=?')
                            ->execute([$nextStatusId, time(), $id]);
                    }
                    if ($newAssigneeIds !== null) {
                        $pdo->prepare('DELETE FROM task_assignees WHERE task_id=?')->execute([$id]);
                        $a = $pdo->prepare('INSERT IGNORE INTO task_assignees(task_id,user_id) VALUES(?,?)');
                        foreach ($newAssigneeIds as $uid) $a->execute([$id, $uid]);
                    }
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
                // Step 6: one event row, after the commit (the roster fan-out
                // sees the final assignees). The status and roster changes ride
                // the details sentence, not extra audit rows - the doc keeps the
                // finish to exactly one history entry.
                $detailsParts = [];
                if ($statusName !== null) $detailsParts[] = 'Status set to ' . $statusName . '.';
                if ($newAssigneeIds !== null) {
                    $names = tb_task_assignee_names($pdo, $newAssigneeIds);
                    $detailsParts[] = $newAssigneeIds === [] ? 'Assignees removed.' : 'Assignees set to: ' . $names . '.';
                }
                history($pdo, $id, 'Finished: ' . (string)$outcome['label'], implode(' ', $detailsParts));
                // Step 7: the finished task may now sit unassigned in a worker
                // status - the engine runs on it first, then the queue (the
                // finishing user may have freed capacity for a queued task).
                $s = $pdo->prepare('SELECT COUNT(*) FROM task_assignees WHERE task_id=?');
                $s->execute([$id]);
                if ((int)$s->fetchColumn() === 0) {
                    auto_assign_task($pdo, $id);
                }
                process_queue($pdo);
                flash('Finished: ' . (string)$outcome['label'] . '.');
                redirect('?page=task&id=' . $id);
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
            $tbIsCollision = $e instanceof TbTaskCollisionException;
            if ($e instanceof TbAttachmentRefusalException) {
                // Task #83: the same-name replace refusal renders ON the
                // attachments card the upload was made from - request-scoped
                // exactly like the #196 status marker, so a follow-up GET
                // renders honestly and no stale marker survives a refresh.
                // The generic toast stays quiet (no two competing alerts).
                $GLOBALS['TB_ATTACH_REFUSAL'] = $e->getMessage();
                $error = '';
            }
            if ($tbIsCollision) {
                // Task #13: the collision marks its own render state - request
                // -scoped exactly like the #196 marker below, so a follow-up
                // GET renders honestly and no stale marker survives a refresh.
                // The Add comment card renders the collision block (the
                // current-state message, the Apply-anyway resubmit and the
                // Reload link) and the edit form renders the same alert above
                // its kept values; the generic $error toast stays quiet (the
                // message is on the collision card where the save was made,
                // not as a second banner a scroll away).
                $GLOBALS['TB_TASK_COLLISION'] = ['task_id' => (int)($_POST['id'] ?? 0), 'message' => $e->getMessage()];
                $error = '';
            }
            // #294: the re-render must not eat the user's input. The failed
            // POST rides in the same request (no redirect), so the create/edit
            // forms can put every posted value back through tb_form_kept() -
            // reported on the departments, workflow and status create forms:
            // "If a field is incorrect do not clear all the form."
            $GLOBALS['TB_FAILED_POST'] = $_POST;
            // #228 v2: the fetch path answers the failure in place - the same
            // message the no-JS round-trip carries, as JSON, before any render
            // (tb_send_json exits), so the JS can put the card back and show
            // the #196 alert on it without a pageload. The no-JS path below
            // keeps the marker + banner behaviour untouched.
            if (in_array(($_POST['action'] ?? ''), ['move_kanban_task', 'move_kanban_tasks'], true) && !empty($_POST['tb_ajax'])) {
                tb_send_json(['ok' => false, 'message' => $e->getMessage()]);
            }
            // #196: a status save that fails must be visible WHERE THE STATUS IS DISPLAYED, not only in the
            // page banner a scanning eye skips past - "Jules moved #121 to TESTING, the field still says TODO"
            // read as stale metadata to every agent scanning the board. The two actions that change a status
            // mark their failure here; the task view renders it inside the Add comment card (right above the
            // pickers that still show the saved values) and the kanban board renders it on the very card that
            // failed to move (which stayed in its column). Request-scoped on purpose: a follow-up GET renders
            // honestly, no stale marker can survive a refresh. A #13 collision skips this marker on purpose:
            // the card renders the collision block instead - the same grounding sentence ("the pickers show
            // the values that are actually saved") without two competing alerts on one card.
            if (!$tbIsCollision && in_array(($_POST['action'] ?? ''), ['quick_task_changes', 'move_kanban_task', 'move_kanban_tasks'], true)) {
                $GLOBALS['TB_STATUS_SAVE_ERROR'] = ['message' => $e->getMessage(), 'task_id' => (int)(is_array($_POST['ids'] ?? null) ? ($_POST['ids'][0] ?? 0) : ($_POST['id'] ?? 0))];
            }
        }
    }
}

// Returns the validation message for a status name, or null when it is usable.
// $ignoreId lets a status keep its own name when editing (0 = adding).
// #294: the uniqueness is PER WORKFLOW (#269, as corrected on the task) -
// "Multiple status can exists with the same name but not int the same
// workflow" - so the check is scoped by $workflowId: a workflow id checks
// that workflow's kanban only, null checks the parentless bucket (the
// classic-board statuses, which render together and stay unique among
// themselves). The old global check refused a second workflow's "In
// Progress" outright - exactly the report.
function status_validation_error(PDO $pdo, string $name, int $ignoreId = 0, ?int $workflowId = null): ?string {
    if ($name==='') return 'Status name is required.';
    if (preg_match_all('/./us',$name)>40) return 'Status name must be 40 characters or fewer.';
    if ($workflowId === null) {
        $s=$pdo->prepare('SELECT id FROM statuses WHERE name=?'.($ignoreId>0?' AND id<>'.(int)$ignoreId:'').' AND NOT EXISTS(SELECT 1 FROM workflow_statuses ws WHERE ws.status_id=statuses.id)');
        $s->execute([$name]);
        if ($s->fetchColumn()) return 'A status with this name already exists.';
        return null;
    }
    $s=$pdo->prepare('SELECT s.id FROM statuses s JOIN workflow_statuses ws ON ws.status_id=s.id WHERE s.name=?'.($ignoreId>0?' AND s.id<>'.(int)$ignoreId:'').' AND ws.workflow_id=?');
    $s->execute([$name, $workflowId]);
    if ($s->fetchColumn()) return 'A status with this name already exists in this workflow.';
    return null;
}

function render_header(string $title, array $config, string $error = ''): void {
    $theme = current_theme();
    ?><!doctype html><html lang="en" data-bs-theme="<?=h($theme)?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=h($title)?> - <?=h($config['app_name'])?></title>
    <link rel="icon" type="image/svg+xml" href="?page=favicon&amp;type=svg"><link rel="icon" href="?page=favicon" sizes="48x48 32x32 16x16">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>body{background:#f5f6f8}.card{border:0;box-shadow:0 1px 5px #0000000d}.muted{color:#687386}.prewrap{white-space:pre-wrap}.navbar-brand{font-weight:700}.tb-activity-dot{display:inline-block;width:.55em;height:.55em;border-radius:50%;margin-right:.3em}.tb-activity-green{background:#198754}.tb-activity-yellow{background:#ffc107}.tb-activity-red{background:#dc3545}.tb-activity-grey{background:#6c757d}.tb-activity-char{font-weight:700;margin-right:.3em}.tb-kanban-dragging{opacity:.45}.tb-kanban-selected{outline:2px solid var(--bs-primary,#0d6efd);outline-offset:-2px}.tb-kanban-over{outline:2px dashed var(--bs-primary,#0d6efd);outline-offset:-2px}.tb-kanban-noselect{-webkit-touch-callout:none;-webkit-user-select:none;user-select:none}.tb-status-dragging{opacity:.45}.tb-workflow-dragging{opacity:.45}.tb-activity-empty{font-weight:400;margin-right:.3em;color:#6c757d}.tb-activity-empty.tb-activity-green{color:#198754;background:transparent}.tb-activity-empty.tb-activity-yellow{color:#ffc107;background:transparent}.tb-activity-empty.tb-activity-red{color:#dc3545;background:transparent}html[data-bs-theme="dark"] body{background:#14181f}html[data-bs-theme="dark"] .card{box-shadow:0 1px 6px #00000059}html[data-bs-theme="dark"] .muted{color:#8b96a5}.tb-toast-stack{position:fixed;top:.75rem;left:50%;transform:translateX(-50%);z-index:1085;display:flex;flex-direction:column;align-items:center;gap:.5rem;width:max-content;max-width:calc(100vw - 1.5rem);pointer-events:none}.tb-toast{pointer-events:auto;margin:0;max-width:min(100%,42rem);box-shadow:0 .5rem 1rem rgba(0,0,0,.15);transition:opacity .2s ease,transform .2s ease}.tb-toast[data-tb-toast="closing"]{opacity:0;transform:translateY(-.25rem)}html[data-bs-theme="dark"] .tb-toast .btn-close{filter:invert(1) grayscale(100%)}@media (prefers-reduced-motion:reduce){.tb-toast{transition:none}}.tb-help{display:inline-block;width:.95em;height:.95em;line-height:1;text-align:center;border-radius:50%;background:var(--bs-primary,#0d6efd);color:#fff;font-weight:700;font-size:.7em;cursor:help;vertical-align:.1em;margin-left:.3rem;user-select:none;-webkit-user-select:none}html[data-bs-theme="dark"] .tb-help{background:#6ea8fe;color:#14181f}.tb-help:focus-visible{outline:2px solid var(--bs-primary,#0d6efd);outline-offset:2px}/* #165: the small-screen overflow discipline. The page heads (tb-page-head, marked on every page's title row) used to render as a no-wrap justify-content-between flex row: a long unbreakable token in the title (a workflow, project or status name, a task title token) kept the row's min-content wider than a phone viewport, the row could not shrink and the right-side action group - the + New task button included - was pushed past the right screen edge, making the whole page scroll horizontally (the admin's report on the kanban board). The rules below let the head rows wrap instead, let their text children shrink below their content width and let the tokens break anywhere, so every element stays inside the viewport width and the pages scroll vertically only; they change nothing when the content already fits (wrap and word-break only engage on overflow). The same discipline rides the kanban cards (title link, meta line, the card-header identity row), the waterflow blocks (inline percentage widths with the same unbreakable-token class) and the wide badges whose white-space:nowrap pinned their min-content width. Wide data tables keep their existing in-container horizontal scroll (.table-responsive is untouched - scrollWidth stays clientWidth-bound on the page itself). */
.tb-page-head{flex-wrap:wrap;row-gap:.5rem}
.tb-page-head>div:first-child{min-width:0;flex:1 1 auto}
.tb-page-head h1,.tb-page-head .muted{overflow-wrap:anywhere;min-width:0}
.tb-page-head .badge{white-space:normal;overflow-wrap:anywhere}
[data-tb-kanban-card]>div:first-child{flex-wrap:wrap;min-width:0}
[data-tb-kanban-card] a.fw-semibold,[data-tb-kanban-card] .small.muted{overflow-wrap:anywhere;min-width:0}
[data-tb-kanban-card] .badge{white-space:normal;overflow-wrap:anywhere}
[data-tb-kanban-column] .card-header .d-flex{flex-wrap:wrap;min-width:0;row-gap:.25rem}
[data-tb-kanban-column] .card-header .badge{white-space:normal;overflow-wrap:anywhere}
.waterflow-task{min-width:0}
.waterflow-task a.fw-semibold,.waterflow-task .small.muted{overflow-wrap:anywhere;min-width:0}
.waterflow-task .badge{white-space:normal;overflow-wrap:anywhere}
.tb-wf-picker .btn{white-space:normal;overflow-wrap:anywhere}
.tb-filter-card .badge{white-space:normal;overflow-wrap:anywhere}
.tb-filter-card .btn{overflow-wrap:anywhere}</style></head><body>
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark"><div class="container"><a class="navbar-brand" href="?page=kanban"><?=h($config['app_name'])?></a><?php if(user()): ?><button class="navbar-toggler ms-auto" type="button" data-bs-toggle="collapse" data-bs-target="#tb-navbar" aria-controls="tb-navbar" aria-expanded="false" aria-label="Toggle navigation"><span class="navbar-toggler-icon"></span></button><div class="collapse navbar-collapse" id="tb-navbar"><div class="navbar-nav ms-auto align-items-center"><?php /* (#308) The navigation is flattened: the #192 two-dropdown scaffold is gone. The Old menu dropdown is REMOVED - the #254 New menu was a strict superset of it (same hrefs, same server-rendered badges, the admin group), so nothing is lost. The New menu's group map (#254) below is flattened into MAIN menus on the bar - Board, Create, Manage, Communicate and the is_admin()-gated Administration - each opening its own SUB-menu of the exact entries the #254 panel carried. Each entry is one of the standalone ?page= routes index.php handles, grouped the way the pages group themselves. The record-bound views (?page=task&id=..., ?page=edit, ?page=project, ?page=template_edit, ?page=workflow_edit, ?page=document, ?page=document_edit, ?page=project_edit, ?page=status_edit, ?page=user, ?page=task_history) and the data endpoints (favicon, badges, cronjob, the download/live/seen streams) answer 404 or stream bytes on a bare request, so a menu link can not open them from any route and they stay off the list. The Administration menu renders only behind the same is_admin() gate the Old menu's admin entries used - everybody sees exactly the pages they can open. (#30) Settings left the Communicate group (it is not a communication page): it renders as its own plain top-level item on the bar, right after Communicate, same route, same badge hook (empty for settings today). (#99 T10) the Board menu's My tasks entry is the one link that is not a bare route: it opens ?page=tasks&mine=1, the task list narrowed to the signed-in user's own open work, the narrowing read by tb_task_filters_where on the list page itself. The theme switcher, the user text and Sign out are not menu items, they stay on the bar itself. */ $tbNewMenuGroups = [
        'Board' => ['tasks' => 'Tasks', 'my_tasks' => 'My tasks', 'kanban' => 'Kanban', 'waterflow' => 'Waterflow', 'archive' => 'Archive', 'activity' => 'Activity', 'signout_status' => 'My status'],
        'Create' => ['new' => 'New task', 'project_new' => 'New project', 'template_new' => 'New template', 'workflow_new' => 'New workflow', 'document_new' => 'New know-how'],
        'Manage' => ['projects' => 'Projects', 'templates' => 'Templates', 'workflows' => 'Workflows', 'departments' => 'Departments', 'org' => 'Org chart', 'documents' => 'Know-hows'],
        'Communicate' => ['messages' => 'Messages', 'notifications' => 'Notifications'],
    ];
    foreach ($tbNewMenuGroups as $tbMenuGroup => $tbMenuPages): ?><div class="nav-item dropdown"><a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false"><?=h($tbMenuGroup)?><?=tb_menu_group_badge($tbMenuGroup)?></a><ul class="dropdown-menu dropdown-menu-dark"><?php foreach ($tbMenuPages as $tbMenuPage => $tbMenuLabel): ?><?php $tbMenuHref = $tbMenuPage === 'my_tasks' ? 'tasks&amp;mine=1' : $tbMenuPage; // #99 T10: the My tasks entry is not a route of its own - it opens the task list narrowed to the signed-in user's own open work; every other entry stays its bare route. ?><li><a class="dropdown-item" href="?page=<?=$tbMenuHref?>"><?=h($tbMenuLabel)?><?=tb_nav_item_badge($tbMenuPage)?></a></li><?php endforeach; ?></ul></div><?php endforeach; ?><div class="nav-item"><a class="nav-link" href="?page=settings">Settings<?=tb_nav_item_badge('settings')?></a></div><?=tb_presence_nav_link()?><?php if (is_admin()): ?><div class="nav-item dropdown"><a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">Administration</a><ul class="dropdown-menu dropdown-menu-dark"><?php /* #201: the Task statuses entry is gone with the ?page=statuses route - statuses are edited on their status edit pages and ordered on the workflow editor's kanban statuses table. */ foreach (['admin' => 'Administration', 'users' => 'Users', 'ticket_types' => 'Ticket types', 'activity_settings' => 'Activity periods', 'cronlog' => 'Cron log', 'presence' => 'Online time', 'messenger' => 'Messenger accounts', 'updates' => 'Software updates'] as $tbMenuPage => $tbMenuLabel): ?><li><a class="dropdown-item" href="?page=<?=$tbMenuPage?>"><?=h($tbMenuLabel)?></a></li><?php endforeach; ?></ul></div><?php endif; ?><form method="post" class="d-flex align-items-center mx-2"><?=csrf_field()?><input type="hidden" name="action" value="save_theme"><select name="theme" class="form-select form-select-sm bg-dark text-light border-secondary" aria-label="Theme" title="Theme" onchange="this.form.requestSubmit?this.form.requestSubmit():this.form.submit()"><option value="light" <?=$theme==='light'?'selected':''?>>Light</option><option value="dark" <?=$theme==='dark'?'selected':''?>>Dark</option></select><noscript><button class="btn btn-sm btn-outline-light ms-1">Save</button></noscript></form><span class="navbar-text mx-2"><?=tb_user_with_activity($_SESSION['user'])?></span><form method="post" action="?page=logout" class="d-inline m-0"><?=csrf_field()?><button type="submit" class="btn btn-link nav-link p-0 text-white text-decoration-none">Sign out</button></form></div></div><?php endif; ?></div></nav>
    <?php /* (#272) The toast layer: success flashes and header errors used to render as in-flow ribbons at the top of <main>, so on every POST-redirect load the page content jumped down when the message appeared and back up when it was gone - clickable elements moved under the visitor. Both now render OUTSIDE <main> into a fixed, top-centered stack: the layout never shifts, the success toast dismisses itself (close button and a hover pause when JS runs, a plain CSS fade as the no-JS fallback) and a header error stays until dismissed or the next navigation. flash()'s session mechanics are untouched, and the flash_class pass-through keeps working: tb-flash-message-sent (#129) still marks exactly that one toast so the messages page's mobile stylesheet can hide it below the lg breakpoint - the bubble's own Sent/Seen status (#118) still tells the story on a phone. A page with no message renders no toast markup at all. */ ?>
    <?php if (!empty($_SESSION['flash']) || $error): ?><div class="tb-toast-stack"><?php if (!empty($_SESSION['flash'])): ?><div class="alert alert-success tb-toast alert-dismissible<?=!empty($_SESSION['flash_class']) ? ' ' . h((string)$_SESSION['flash_class']) : ''?>" data-tb-toast="auto" role="status"><?=h($_SESSION['flash'])?><button type="button" class="btn-close" data-tb-toast-close aria-label="Dismiss"></button></div><?php unset($_SESSION['flash'], $_SESSION['flash_class']); endif; if($error): ?><div class="alert alert-danger tb-toast alert-dismissible" data-tb-toast="sticky" role="alert"><?=h($error)?><button type="button" class="btn-close" data-tb-toast-close aria-label="Dismiss"></button></div><?php endif; ?></div><noscript><style>.tb-toast .btn-close{display:none}.tb-toast[data-tb-toast="auto"]{animation:tb-toast-noscript 6s ease forwards}@keyframes tb-toast-noscript{0%,83%{opacity:1;visibility:visible}100%{opacity:0;visibility:hidden}}</style></noscript><script>
// (#272) Toast dismissal: auto toasts close themselves after five seconds,
// pause while the pointer is over them, and every toast closes on its
// dismiss button. Without JS the noscript style block above fades the auto
// toast out instead and hides the dead close button; sticky error toasts
// stay until the next navigation, exactly like the old ribbon did.
(function(){
    function tbToastClose(t){if(!t||t.dataset.tbToast==='closing')return;t.dataset.tbToast='closing';setTimeout(function(){t.remove()},200);}
    Array.prototype.forEach.call(document.querySelectorAll('.tb-toast[data-tb-toast="auto"]'),function(t){
        var timer=setTimeout(function(){tbToastClose(t)},5000);
        t.addEventListener('mouseenter',function(){clearTimeout(timer);});
        t.addEventListener('mouseleave',function(){timer=setTimeout(function(){tbToastClose(t)},2500);});
    });
    Array.prototype.forEach.call(document.querySelectorAll('[data-tb-toast-close]'),function(b){b.addEventListener('click',function(){tbToastClose(b.closest('.tb-toast'));});});
})();
    </script><?php endif; ?>
    <main class="container py-4">
<?php }
/* (#275) The preloader: the pages and their form posts are slow enough that a click can feel
   like nothing happened, so every page carries one overlay that answers the wait. It shows
   when a form is submitted (every form on the board, the ones the page scripts render later
   included - submit bubbles), when a same-origin link is clicked (after a short grace period
   so a fast page never flashes it) and stays up across the navigation until the next page
   replaces the document - which is what makes a slow PAGE LOAD covered too. While it is up a
   second submit of the same slow board is refused (the double-clicked button must not create
   a second comment or task), and the overlay hides itself again on pageshow, so a
   back/forward restore that resurrects the old document never comes back stuck. A handler
   that cancels the submit (validation, a confirm() the visitor declines) marks the event
   before this runs and nothing shows; a navigation that never arrives re-arms the board
   through a watchdog. Without JS nothing shows, exactly like before. The download links are
   marked download so the browser keeps the page where it is - no navigation, no overlay. */
function render_preloader(): void { ?>
<style>/* #275: the wait overlay, page-scoped so the shared header stylesheet stays untouched. [hidden] is restated because nothing here may beat it. */#tb-preloader{position:fixed;inset:0;z-index:2000;display:flex;align-items:center;justify-content:center;background:rgba(15,18,26,.72)}#tb-preloader[hidden]{display:none}#tb-preloader .tb-preloader-box{display:flex;flex-direction:column;align-items:center;gap:.75rem;padding:1.25rem 1.75rem;border-radius:.75rem;background:var(--bs-body-bg,#fff);box-shadow:0 .5rem 1.5rem rgba(0,0,0,.35)}#tb-preloader .tb-preloader-ring{width:2.25rem;height:2.25rem;border:.3rem solid rgba(13,110,253,.25);border-top-color:var(--bs-primary,#0d6efd);border-radius:50%;animation:tb-preloader-spin .8s linear infinite}#tb-preloader span{color:var(--bs-secondary-color,#687386);font-size:.875rem}@keyframes tb-preloader-spin{to{transform:rotate(360deg)}}@media (prefers-reduced-motion:reduce){#tb-preloader .tb-preloader-ring{animation:none}}</style>
<div id="tb-preloader" hidden role="status" aria-live="polite"><div class="tb-preloader-box"><div class="tb-preloader-ring" aria-hidden="true"></div><span>Loading&hellip;</span></div></div>
<script>
(function(){
// (#275) The wiring: one document-level submit listener and one link-click listener cover
// every form and every internal link the board has or renders later - no page script has to
// opt in, and a page that scripts its own controls keeps working (a cancelled submit or a
// link the page handled itself never lights this up).
var box = document.getElementById('tb-preloader');
if (!box) return;
var shown = false, grace = null, watchdog = null;
var GRACE_MS = 150, WATCHDOG_MS = 8000;   // the grace: a fast page must not flash the overlay; the watchdog: a navigation that never came must not keep the board held
function show(after){
    if (shown) return;
    if (after > 0) { if (grace === null) grace = setTimeout(function(){ grace = null; show(0); }, after); return; }
    shown = true;
    box.hidden = false;
    watchdog = setTimeout(hide, WATCHDOG_MS);
}
function hide(){
    if (grace !== null) { clearTimeout(grace); grace = null; }
    if (watchdog !== null) { clearTimeout(watchdog); watchdog = null; }
    shown = false;
    box.hidden = true;
}
// Forms: the overlay is instant here (the feedback against a double-click must be), and
// while it is up any further submit is refused - one slow save may not become two.
document.addEventListener('submit', function(e){
    if (e.defaultPrevented) return;
    if (shown) { e.preventDefault(); return; }
    show(0);
}, false);
// Links: same-origin navigations only, after the grace period. Anchors, new tabs, downloads
// (the download attribute), modifier- and right-clicks are left exactly as they were.
document.addEventListener('click', function(e){
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
    if (!a) return;
    var href = a.getAttribute('href') || '';
    if (href === '' || href.charAt(0) === '#' || a.target === '_blank' || a.hasAttribute('download')) return;
    try {
        var u = new URL(href, window.location.href);
        if (u.origin !== window.location.origin) return;
    } catch (err) { return; }
    show(GRACE_MS);
}, false);
// The navigation arrived (or the browser resurrected this document from the back/forward
// cache): nothing is loading any more, whatever the old DOM still shows.
window.addEventListener('pageshow', hide);
})();
</script>
<?php }
function render_footer(): void { ?></main><?php render_preloader(); ?><?php if (user()): ?><?php if (!empty($GLOBALS['TB_STATUS_CLICK_ASSETS'])) tb_render_status_click_assets(); // #296: the one click-and-select style+script pair, emitted only on pages that carry a status badge picker (a page without one stays free of the editor's focus call - the #237 page-wide pins). ?><?php if (!empty($GLOBALS['TB_LIST_VIEW_REPLAYED_QUERY'])): ?><script>
// #155: this page rendered a #113 replayed view on a bare URL - refreshing
// THAT URL is a consecutive bare visit (no replay, the pre-#113 behaviour),
// so the stored filter "disappeared" on refresh and came back only after a
// trip elsewhere. The boot hands the effective merged view over; rewriting
// the address bar to it once means a refresh re-requests the full URL and
// the view simply stays. The #113 second-click escape and the #126 poll
// rule are untouched - the server-side replay rules do not change.
(function(){
var q=<?=json_encode((string)$GLOBALS['TB_LIST_VIEW_REPLAYED_QUERY'], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;
try{history.replaceState(null,'',window.location.pathname+(q?'?'+q:''));}catch(e){}
})();
</script><?php endif; ?><script>
(function(){
// A visible tab nobody touches stops polling until the user is back.
var limit=<?=tb_poll_idle_ms()?>,last=Date.now(),slept=false;
window.tbPollIdle=function(){var idle=limit>0&&Date.now()-last>limit;if(idle)slept=true;return idle;};
window.tbWithInputAge=function(init){init.headers=init.headers||{};init.headers['X-TB-Input-Age']=String(Math.max(0,Math.round((Date.now()-last)/1000)));return init;};
function act(){last=Date.now();if(slept){slept=false;document.dispatchEvent(new Event('tb-poll-wake'));}}
['pointerdown','pointermove','keydown','wheel','touchstart','focus'].forEach(function(n){window.addEventListener(n,act,{passive:true,capture:true});});
document.addEventListener('visibilitychange',function(){if(!document.hidden)act();});
})();
</script><script>
(function(){
// (#64) The red navbar badges are server-rendered at page load; this poller
// keeps them live while the board stays open: every 10 seconds it reads the
// tiny ?page=badges JSON feed and swaps the two badges in or out, exactly
// like a fresh page load would render them. Without JS nothing changes - the
// badges still render server-side on every full page load.
var busy=false;
function apply(kind,title,count){
    // (#192) The messages/notifications entries render as dropdown items,
    // so the lookup covers both shapes: the plain navbar link shape and the
    // dropdown-item shape the bar actually renders now.
    // (#283) The badge lands on EVERY matching item - not just the first
    // one in the DOM. (#308) The flattened main menus keep the dropdown-item
    // shape: each entry renders exactly once, in its own sub-menu.
    document.querySelectorAll('a.nav-link[href="?page='+kind+'"],a.dropdown-item[href="?page='+kind+'"]').forEach(function(link){
        var badge=link.querySelector('span.badge[title="'+title+'"]');
        if(count>0){
            if(!badge){badge=document.createElement('span');badge.className='badge text-bg-danger';badge.title=title;link.appendChild(badge);}
            badge.textContent=String(count);
        } else if(badge){ badge.remove(); }
    });
}
// (#141) The group badges ride the MAIN menu triggers: the Communicate toggle
// sums the two chat flags. (#164) The Board side splits into two surfaces
// that no longer share one number: the Board TRIGGER carries the TOTAL -
// My status holds + the same chat flags, under its own title - while the
// My status ENTRY keeps the hold-only badge it links to. The lookups stay
// structural - the trigger is found by its own dropdown panel carrying the
// page entry (the flattened #308 shape), so the bar markup needs no new
// attributes.
function applyGroup(kind,title,count){
    var links=[];
    if(kind==='communicate'){
        links=Array.prototype.filter.call(document.querySelectorAll('a.dropdown-toggle'),function(a){var m=a.nextElementSibling;return m&&m.querySelector('a[href="?page=messages"]');});
    } else if(kind==='board_trigger'){
        Array.prototype.forEach.call(document.querySelectorAll('a.dropdown-toggle'),function(a){
            var m=a.nextElementSibling;
            if(m&&m.querySelector('a[href="?page=signout_status"]'))links.push(a);
        });
    } else {
        Array.prototype.forEach.call(document.querySelectorAll('a.dropdown-item[href="?page=signout_status"]'),function(a){links.push(a);});
    }
    links.forEach(function(link){
        var badge=link.querySelector('span.badge[title="'+title+'"]');
        if(count>0){
            if(!badge){badge=document.createElement('span');badge.className='badge text-bg-danger';badge.title=title;link.appendChild(badge);}
            badge.textContent=String(count);
        } else if(badge){ badge.remove(); }
    });
}
function tick(){
    // A list page gets its badges from its own refresh (tb-page-fetched).
    if(busy||document.hidden||window.tbPollIdle()||document.querySelector('[data-tb-refresh]')) return;
    busy=true;
    fetch('?page=badges',(window.tbWithInputAge||function(i){return i;})({credentials:'same-origin'}))
        .then(function(r){return r.ok?r.json():null;})
        .then(function(d){if(d){apply('messages','New messages',d.messages|0);apply('notifications','New notifications',d.notifications|0);applyGroup('communicate','New messages and notifications',d.communicate|0);applyGroup('board_trigger','New notifications, messages and holds',d.board|0);applyGroup('board','My status holds',d.holds|0);}})
        .catch(function(){})
        .then(function(){busy=false;});
}
<?php if (tb_poll_ms() > 0): ?>setInterval(tick,<?=tb_poll_ms()?>);
document.addEventListener('visibilitychange',function(){if(!document.hidden)tick();});
document.addEventListener('tb-poll-wake',tick);
document.addEventListener('tb-page-fetched',function(e){
    [['messages','New messages'],['notifications','New notifications'],['communicate','New messages and notifications'],['board_trigger','New notifications, messages and holds'],['board','My status holds']].forEach(function(k){
        var badge;
        if(k[0]==='communicate'||k[0]==='board_trigger'){
            badge=e.detail.querySelector('a.dropdown-toggle span.badge[title="'+k[1]+'"]');
            applyGroup(k[0],k[1],badge?parseInt(badge.textContent,10)||0:0);
        } else if(k[0]==='board'){
            badge=e.detail.querySelector('a.dropdown-item[href="?page=signout_status"] span.badge[title="'+k[1]+'"]');
            applyGroup(k[0],k[1],badge?parseInt(badge.textContent,10)||0:0);
        } else {
            badge=e.detail.querySelector('a.dropdown-item[href="?page='+k[0]+'"] span.badge[title="'+k[1]+'"]');
            apply(k[0],k[1],badge?parseInt(badge.textContent,10)||0:0);
        }
    });
});
<?php endif; ?>})();
</script><?php endif; ?><?php if(!empty($GLOBALS['tb_markdown_editor'])): ?><?=tb_markdown_editor_assets()?><?php endif; ?><?=tb_drag_reload_assets()?><?=tb_save_guard_assets()?><?=tb_password_toggle_assets()?><script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script><script>
// (#1) The "?" help icons: one bootstrap Tooltip per .tb-help icon, hover/focus/click
// triggers - the icon is the only thing that renders inline, the helper text rides
// the data-tb-help attribute (or, for the icons that carry a link, the hidden
// .tb-help-content child whose innerHTML becomes the sanitized tooltip body).
// Escape and an outside click dismiss every open tooltip, so a click pinned on
// touch never sticks.
(function(){
  var icons=Array.prototype.slice.call(document.querySelectorAll('.tb-help'));
  icons.forEach(function(el){var c=el.querySelector('.tb-help-content');new bootstrap.Tooltip(el,{title:c?c.innerHTML:el.getAttribute('data-tb-help'),html:!!c,trigger:'hover focus click',placement:'auto',container:'body'});});
  function hideAll(){icons.forEach(function(el){var t=bootstrap.Tooltip.getInstance(el);if(t){t.hide();}});}
  document.addEventListener('keydown',function(e){if(e.key==='Escape'){hideAll();}});
  document.addEventListener('click',function(e){if(!e.target.closest||!e.target.closest('.tb-help')){hideAll();}},true);
})();
</script></body></html><?php }

// ---- Task scheduler (#18, targets #31) ----------------------------------------------------
// Tasks may opt in to a recurring schedule. An external cron job calls ?page=cronjob
// every few minutes; whenever a scheduled task has not been updated for longer than its
// period, it is reset to the scheduled status (default TODO) with the scheduled
// assignees (default: none), and an automatic comment is recorded.

/** Allowed schedule periods keyed by the value stored in tasks.schedule_period. */
function schedule_periods(): array {
    return [
        'hourly'   => 'Hourly',
        'daily'    => 'Daily',
        'weekly'   => 'Weekly',
        'biweekly' => 'Every 2 weeks',
        'monthly'  => 'Monthly',
    ];
}

/** The epoch cutoff (#108) a schedule period reopens before: now minus the period. */
function schedule_cutoff_ts(string $period): ?int {
    $seconds = ['hourly' => 3600, 'daily' => 86400, 'weekly' => 604800, 'biweekly' => 1209600, 'monthly' => 2592000][$period] ?? null;
    return $seconds === null ? null : time() - $seconds;
}

/**
 * The assignee ids a scheduled reopen keeps on the task, filtered to users
 * that still exist (#31). The stored schedule may name an account that has
 * since been deleted; such an id is dropped instead of blocking the reopen.
 */
function schedule_existing_assignees(PDO $pdo, array $ids): array {
    if (!$ids) return [];
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $s = $pdo->prepare('SELECT id FROM users WHERE id IN (' . $ph . ')');
    $s->execute($ids);
    $existing = array_map('intval', array_column($s->fetchAll(), 'id'));
    return array_values(array_intersect($ids, $existing));   // keeps the stored (sorted) order
}

/**
 * Reopens every scheduled task that was not updated within its period (#18),
 * applying the reopen targets the task stores (#31): the scheduled status
 * (default: TODO) and the scheduled assignee list (default: none).
 * Returns the ids of the reopened tasks.
 */
function reopen_due_tasks(PDO $pdo): array {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $reopened = [];
    $todoId = null;
    foreach (array_keys(schedule_periods()) as $period) {
        $cutoff = schedule_cutoff_ts($period);
        if ($cutoff === null) continue;
        $find = $pdo->prepare('SELECT t.id, t.title, t.created_by, t.status_id, t.schedule_status_id, t.schedule_assignees, (SELECT GROUP_CONCAT(ax.user_id) FROM task_assignees ax WHERE ax.task_id=t.id) assignee_ids FROM tasks t WHERE t.schedule_period=? AND t.archived_at IS NULL AND t.updated_at < ?');
        $find->execute([$period, $cutoff]);
        foreach ($find->fetchAll() as $task) {
            // The reopen target (#31): what the task edit form stored. A task
            // without an explicit scheduled status goes to TODO (the #18
            // behavior, also the fallback when a stored status was deleted),
            // one without scheduled assignees is left unassigned.
            $targetStatusId = (int)($task['schedule_status_id'] ?? 0);
            if ($targetStatusId === 0 || !status_exists($pdo, $targetStatusId)) {
                $todoId ??= scheduler_todo_status_id($pdo);
                $targetStatusId = $todoId ?? 0;
            }
            if ($targetStatusId === 0) continue;   // no resolvable status: leave the task alone
            $targetAssignees = schedule_existing_assignees($pdo, schedule_target_assignees($task['schedule_assignees'] ?? null));
            $currentAssignees = schedule_target_assignees($task['assignee_ids'] ?? null);
            // A task that already sits in its target state would not change:
            // leave it (and its comment stream) alone instead of pinging it every run.
            if ((int)$task['status_id'] === $targetStatusId && $currentAssignees === $targetAssignees) continue;
            $pdo->prepare('UPDATE tasks SET status_id=?, updated_at=? WHERE id=?')->execute([$targetStatusId, time(), (int)$task['id']]);
            $pdo->prepare('DELETE FROM task_assignees WHERE task_id=?')->execute([(int)$task['id']]);
            if ($targetAssignees) {
                $ins = $pdo->prepare('INSERT IGNORE INTO task_assignees(task_id,user_id) VALUES(?,?)');
                foreach ($targetAssignees as $uid) $ins->execute([(int)$task['id'], $uid]);
            }
            $s = $pdo->prepare('SELECT name FROM statuses WHERE id=?');
            $s->execute([$targetStatusId]);
            $statusName = (string)$s->fetchColumn();
            $targetNames = [];
            if ($targetAssignees) {
                $ph = implode(',', array_fill(0, count($targetAssignees), '?'));
                $s = $pdo->prepare('SELECT display_name FROM users WHERE id IN (' . $ph . ') ORDER BY display_name');
                $s->execute($targetAssignees);
                $targetNames = array_column($s->fetchAll(), 'display_name');
            }
            $pdo->prepare('INSERT INTO comments(task_id,user_id,body,created_at) VALUES(?,?,?,?)')->execute([(int)$task['id'], (int)$task['created_by'], 'Reopen by auto-scheduler', time()]);
            $pdo->prepare('INSERT INTO task_history(task_id,user_id,event,details) VALUES(?,?,?,?)')->execute([
                (int)$task['id'], (int)$task['created_by'], 'Reopened by auto-scheduler',
                'Not updated within the schedule period ('.$period.'). Status set to '.$statusName
                .($targetNames ? ' and assignees set to: '.implode(', ', $targetNames).'.' : ' and assignees removed.'),
            ]);
            // Notifications (#58): the cron has no session, so the fan-out is
            // explicit here - the re-applied assignees hear about the reopen,
            // the task creator (who configured the schedule) is the actor.
            tb_notify_task_assignees($pdo, (int)$task['id'], (int)$task['created_by'], 'Reopened by auto-scheduler', (int)$pdo->lastInsertId());
            // #99 T6 (auto-assign trigger): the scheduler reopen path. The
            // reopened task sits unassigned in its target status unless the
            // schedule re-applied assignees - the engine assigns or queues it
            // (its session-less history path stands the creator in as the actor).
            auto_assign_task($pdo, (int)$task['id']);
            $reopened[] = (int)$task['id'];
        }
    }
    return $reopened;
}
// ---- End task scheduler -------------------------------------------------------------------

// ---- Task scheduler cron controller (#18) -------------------------------------------------
// Called by the external cron job (e.g. every 5 minutes) without a user session:
//   GET ?page=cronjob
// Reopens scheduled tasks that were not updated within their period. Always exits.
// ---- Favicon (#60) -------------------------------------------------------------------------
// The icon files live next to index.php, but some hosts do not serve newly
// uploaded static files reliably (the request 404s into the host's own error
// page while every PHP route works), so the pages reference the icon through
// the app itself: ?page=favicon serves the ICO, ?page=favicon&type=svg the
// vector version. Reachable without a session - the login page carries it too.
// v6: on the live host the docroot copies themselves went missing in the
// deployment - static/binary uploads never landed while every PHP file did,
// so /favicon.ico redirects into the host's 404 page and the route below
// answered its own "Not found.", keeping the tab icon from ever appearing.
// The exact repository bytes are therefore embedded right here and served
// whenever the file is absent: the icon can no longer depend on anything
// except this file, which every deployment must carry anyway. The docroot
// file still wins when present (pinned byte-identical by FaviconTest).
define('TB_FAVICON_ICO_B64', 'AAABAAMAEBAAAAAAIADIAgAANgAAACAgAAAAACAACQYAAP4CAAAwMAAAAAAgAKsJAAAHCQAAiVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAYAAAAf8/9hAAACj0lEQVR4nH2Sz4uVVRjHP+e8pzt6uTIXHbCxH2oQghq40GnjQjIhKCqbVaJZf0GujNRmaBg3LqRdiG7EfS5EjNwVhBsXId2QoCi83qA7jM687/3xnvM8T4v33qsLc3E4Z3E+fL/P5xwHcOLThydfCI2FlPrbRaI3VWcmmCqqiplUu4qZoZD9leL60o2bb151n3z27/GQTV1TicTUx0bAM2DMFFXBETAzYuyd8JhcqOCePBdWBatWjH1RjaByIZjZbJQ+ppb9H6yqOKf0+xGHknnLUooYOutVxZ6XPIZ7ReTll6ZoNjNiFLDKyUhYBY4vmz2BvVeKPPLKq1N8e+kN3v/gRdbXhzhnmKrzVbJM5K2vlaQogOJQBoNEo+FYPr+L1dWS6989oF73SBoFTGqPEufmGtTrMBwmzIRYJr5afJ2ZmRpnvrhHp10QMkNEMBP8eGYRIfPKwsIOzp7dgUPpdgd8fmon+/ZN8/Vii1brMY1NnpRk4slPDt7I88i5c7+ze0+DL8+8xsfHtvHue1u5cvlPbv/QYXraE0t5SrLi5udbNnlnpzxaHXLwYJOl5V0AfH/rH5aXfmVTw5Pkia9xc/fR0Xtqpk61epoQjJXukLePbGH/gSbfXLyvKYl5N5pbk1c1V7UQc0c//MVUKuv9XqToRbxT8rwklonNm+vUaoGUUtWSIVCioyZBRDohC7Nra4XMzU1nbx2eQUTx3sw55x78nd9ut4v7IbBxamPo/fzjw0Pt9nBv5r0TjZ1gYqfV2bUQQray0ue31mN09O8No9Mutna7A8281ZynzPNB07vMmSaA0w7gnSM/nazV6gt5XmwvioE3rZyYKhs21AghQ2Q8Qon3/BFTb+nO3WNX/wPM/kH838PCqgAAAABJRU5ErkJggolQTkcNChoKAAAADUlIRFIAAAAgAAAAIAgGAAAAc3p69AAABdBJREFUeJy1l19snlUZwH/POe/7/Wm7dc3YtIhbhw4WLuzuFC/UaOLishBx/YZBZQh6uRFYhMCgqESFZXDBQkyMNxq9aeEGp4ZEXQwJUaIzgpOtM7YUGaW4Ytuv/f685zyPF1//fF/7tWzLdq7ec95znt95nvP8OUcASiXzw8MS7zg42teZ9hyOqvtMsz4zTcxMMMXMMDPAFr4VzJbGjdZ+0xoDAsiYwclKpfzsSy/dOlYqDfnh4QNRFuF33fXOgSTXecK5dGsI88RYXynoSuBLa0Q8zuWIoT4Zw+yhX/3m00OlknkBOHjPf/fn0g3PhzBPCJWI4QzaaK4LgCa4adPG1t6wmZqpqnOpdy5PVp8eOPnbW1+Qu++++FGcvSbiu0OoKuDbC7pyePMaVY3eJS5qNp1E9wkXJRxJks5NIVSuORwUEXyINU18cVNG/Ugixm0hzFvD7NcS3vLtQqyaYbcloNtirIvBNYY3zTNENUPNtjmzq2/2xb5zIGKYNsOXnBLBfLLebq8ULhghKnPlQC6FXF4wbYYvr3FXHS5GvR7pKDr2D3yYnTd1Uq3EhiVWwM2M5GqeuWBobIwdfWwn/f0bmZ0NfPve00xN1Ug8q2S5q+lwIka5nHH/AzfS37+REIx83uEcjSNoI8u1Dl453HuYmqrz9W98hC/u2UKWKUkiHD82wtv/mSeXE1RXy3LtwsZYhosYzhkirAt///06n//Cddxz7zayTElTx89/9ia/PnmBri5PjNpWkVVR0Kw5GPNzgRCVxEOhIMRgLcXHOWN2NrBrVycPPvQxYjTS1HHqD5P89CejbOpO14SbaWsUNMMFo1qJfPZzmzh6dDu33NLBzEzA++X5IkatFunuThj87k0UCh7vhXNnZ3nqR+coFh1qa8NbomCl5vVM2bw54YEjN+CdsHv3Bh55eIRzZ8t0bfCEYJgaMRqPDu6kt7eAKly8WGfwsTNkWSSfF2JcP8+4lWduTaYtlzNG/10FoKvL8/0nPs72vgKzMxlpAjMzde67fwe7d3cTghGj8r3HzzBxoUKh4NaFLzthu8uEKk6MWk15fPBfvDlWQQR6elKefPJmduwo8tb4PHd+7Qb27v3Qksc/c3yE03+dYsNGTwjxA+pBoy+l0llrF2qLVpifD1y3OeXY8Zvp7c0DMDFRY3jobQ4dvpEQjCQRfvmLcZ47cZ6enpQQ9BJqy0LmHBh4w9aLc+9gbi6wdWvKU8d20Xt9gcUWo+G98PIf3+PoI6/T1ekXYv3SC5v7oCQTglIsOiYmqjz4nX8y+W4NgGo14r1w/nyZH/7gDQoFh9rlwRuZ8BLqeQiRjg7HOxcqPPzQGd6dqFIoeN6brDH46D+o1SKJB9XLg5sZ8pXbX7f14EuC1HAeyuWM3t48n/xUD395dYq3xucoFh2hyeMvp7bI7V9+zdaDQ2sddw5qtUBlPpAvONIECzEu5xBrJwtZq7YkZhobl9HV8BAiIVOM1kVg5PJCDIqpE+cSVHWFFWVhbsSIbeFqFhOwcZGkTzWAIc3wri5Pd3d+WTNWaAjMTNemskxrIjhtUgIDQKs125jVpROaU7IaJGDZeBKjvpjL5e4LWSWCeDA0KrlUeO7H/WzZkmONpoADzgNPAMWFscXmgPro6Gzvtw6eeibL6MDUzEzUTBOXerXai4nzuafr9fJB53LdMdYi4BEjy4zf/26S7duLqBnSwjZUTUSE2ZmsODIy/Zk0dXnTaLb4P6oU8kk2NjpzfcgsZ6ZGAx6dJC7Euf95sacFYN+XXt2f5rqej6FCiLUI5kxN5ubCulmMheMqFAtLN9/Fo2rOByJ1sGiqps4lXiQl1ucGXvnbV19Yepzu3fPKAZ/kTzhJtoZYRTXDSRuPXuGQZoZG1aWi1lJXGmOm5sDjXILGbDLE6qE/nb5zqFQaajxOFzexZ8+pvsR1HjbVfWbLz/P16vkqq6z2dgOCmYyBnAz16Wf//PdvLj3P/w/aOKOBQ3PpMAAAAABJRU5ErkJggolQTkcNChoKAAAADUlIRFIAAAAwAAAAMAgGAAAAVwL5hwAACXJJREFUeJzNmm2MVcUZx3/PzNy77wtYoFq0FaloIgkxadNUahFrKBu0aANGEARKUk0amsZarQ3yarUfbKym6WeNH6xs6wto0aRVsYAiFd+qWESQgtgmLOwud9m995yZpx/OPXfvvXuAXS3IfNhz79w5c37zzP/5z5yzR6gq8+ap7ewUD7B4Wdc0i5kfgr8qaJiIhiZFBVUUJTmSHFWB6iOQtqmrq21LcqzpU0n+0A+yT+Fl4+PHn9x4+daEcb3t7LzRp8ySfpg+/SW3efOMeNGig5NdQ9v9qJ9jTKMNoYj3JVQDp4an8v2U8ClnVZ815wMiDhGHj4tehGcGSt13b9r03d0pa2UAacXCJZ9el8+3PeZMftTAwFFAvWowIKc98tXwg78F1UBA1OZcO94P9MSlwqJnn79iY8osqWwWLf302rxrfTqE2MZxMRbB1QCdVvi6toNSGryuhtiYnFM1PvKF6zdtmvbsvHnrrYDK0qU9EzHyNoQW74sBxNZI4YxHPktiEELw1jijaF8gTH3uuW/uMyAatPhgLtfcGsdFD2I56+CTNiJYH0re2qZW9dGDICoLl376LSf5V0OIFdSkFzsrZFM/0HKdqgbBiPrSt41VWexckwySngl4PjN8+XpqbYMostgFmOF9kbLbnGWyyYBHgWC8L6HoDAdc6H0J4AxY5WeXTXVbVEQ1ArjQidKohLpOzkLZVLdFCUm7Rld/8lkrm+q2VX25s0U2xqSXUDQMDx7AnV74U8sGFAGO9UaEoIhAS7MZFjyDM/DFyCbJSBgYiLn+hnO5bEob77zVw1+e+y/5vJwAngq8orgvUjbOQldXiR8tu4DFSy4A4OqrxyICTz35CW1tDu+zI5/2Y74I2agm8EePRsz8/jgWL7mAOFZKpYD3yrTvnJPkwglkUy17d8bdRhVr4VhvzGVTWrnjjknlOkEAa4U3d3ZX+smSTXW/7kzLxhgYGPB8aWyOlasm09BoUIUQFOuELVsO88QfD9DaavE+ZEe+isENfjnNskERFO+TuhUrL2b8+AZCSM63VtjzYYH71n2AtQxeJ0M21TNtqgGHCy8oyAhkUz6KQKEQcfvPJzFlSjveKyKCMcLRIyVW3vMexaLHOSGEkA1flxdmpJE3onivxFEih+HCWwtHj5a45ZbzmTlzHN4rxgiqShwra1fv4pOD/TQ1GbzPgNd6xqoZGEnk+457GhqEtnZDoRAjMhx4obs74pprxrF02Vcr8CEkx989+CGvv36E9nZLHJ8g8vUzXWZ1I4l833HPlVeOYtmy82hoEDZuOMwjjxyivd3ifTa8MVA4FnHJJa3cceckVKnAWyusf+IgT/35E8aMcUTR8GRTzeqGG/koCpwzxrF8+QRaWpIsu3nhuRQKMevX/4fRoy1xPFTzxaJn1GjHqtWTaWqyhEDFNrdt7eIPv9/DqFHJgnUyt8mCV60k8cndBpQQlKYmobk5iXYI4L1y623nM2fOOLq6IpylBj6E5Lx7Vk3mvK80lh0ngf/ooz5+vW4XDQ0mI4dOLptU9lQn8cmsMgQllxMOHizy/PNdWJskXyqF5T/9Gh0dY+k6UsKVLVAkkc7Pbp/E1Kmjahyntydi9T3v0d8f41wy0JHIpnqFNqeCr8yAKo0NwsMP/ZsXyoNIdo/Jw70777qIWbPGcqSrRD4vHDlS5KYFE+joGF/jOMEr69bsYv/+vspsDsdtagJdVWeGvUhp4v2NjcJvH9jHi387UhlEWu765dfpmD2ej/f1MWPGWH5864VDHOfhh/awbdth2ttd4jifQTY1SXxq+FqfR6C52fDAA3tpbBSumDamAimSDGL0aMdN8ycgUus4f+o8SOf6A4wefQL4EUQ+rZO5c3dplv1lnZz6vJQXsyjyrFh5MdPKg7C28qy4UtL67a8d4a5fvENTk6mAjsRtMpmSHMiC54TwaVIbA84J69bsZuuWRE6pFYaQXCiN/P79x7l37fvkc4KU8+nzyKZuK3Fq2WStsCGE8iBg7ep/sWNHN9YKcTyYsCLCsWMxK1f8k0IhIpcTfNlKR+o2mW6p6Q1NjWxODZ8ONATFGrAW1q7axdtv9ZQ3YlRy4t4177P3owLNzZbYh0H4EbpNNhuY4comc5ZU8UFxTihFgRW/eo9XNh8GlN7eiN/c9wFbt1Y5zv9JNtWzJz+84V0drmzq4auT0BiIokAUBS6a1Myx3ohDh/ppbXXl3eXnc5sseEXTxyojj3zNbxW3AWsNe/cUMJah8J/DbbLgUcUNFz49cQh82hat7HWS20Ql1ET+5PAjkU11QJ1qGABpTDBOAK/J5kwSC09uxiT7mI5TAJLn3XivYVD7WhkwVfBpXfkoqsjJ4YUQ/IBT9GNrcpd6P6CoyFD4ZGMWR4H+fj94A1PpPHvAaSRVA03J6lU7a5nt0/SOEfEnhFeCGnIC8ccO5SWR3KUaBgKitn6KRJQ4DrS1O36yfCJjxuQqM5IWRZNZqK4JqmJE+grxh7t39zxrRUyo/Fz5RCj/VVVx1vje7mLLyy8emtvfL+cgIZnMOtlqIIh1Vim+5BT/qI+P34bUNkz1ag0UjsUsWDCB2dd+mREUSfTBxTNnnXcA2AU0V5iziwO6iqU4/9cXDi8x1gdU7SBTJUriw4AGDY+6DRu+sf26a3dszOdH/aBU7I5BXAqPKkGhoUHYubOba2aOo6XFVaKfEmYVVVURkRDCgd7eUvBezhcRm32Kx3vEWjSKwthd73ZfDjGqWidp0OBjl2tzUdS7YfsbC7YLqMyevWOiM/m3QVu8LwWgVkoCxQFPa5ulqewwlUFmusvg975C1Bu8xmI1p6GcMZU2teuDQIgj3xjFplGI6rQPqt6LOIPSJxSnbvnHgn1u3rxO09l5496Ojq3zc7b1aWOc9b4UQ9X/DgLkG4T+4zGFY7U2WJPEGYOw1rQLEKJqmOo2DAmGSFS+FU9/BFUfi+QciA/h+PxXdy7cO29ezta8ajBr1t+vy7vWx4zJj4pKPQRVL6hJLa0+2vWukuXvqkErbjWkTcbsJbOR5KMGVSUIaq1txYdij4/7F7325s0bp09f5TZvXhMPedmj43uvTLb55vtV/Rxr89aHEsFHlenWwZAxRJ8nWaROtavMWqQEi4gj9iVvhGeKxcLdO95ZvDuFT/OwUqpfZeno2DbNqMzXoFcF9RNBm1SDDIUnQz51oCOHV1XtFzH7UHmZEB7f8sbczNdt/gctfz24kxR2WAAAAABJRU5ErkJggg==');
define('TB_FAVICON_SVG_B64', 'PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCA2NCA2NCI+CiAgPGRlZnM+CiAgICA8bGluZWFyR3JhZGllbnQgaWQ9ImciIHgxPSIwIiB5MT0iMCIgeDI9IjEiIHkyPSIxIj4KICAgICAgPHN0b3Agb2Zmc2V0PSIwIiBzdG9wLWNvbG9yPSIjNjM2NmYxIi8+CiAgICAgIDxzdG9wIG9mZnNldD0iMSIgc3RvcC1jb2xvcj0iIzM3MzBhMyIvPgogICAgPC9saW5lYXJHcmFkaWVudD4KICA8L2RlZnM+CiAgPHJlY3QgeD0iMSIgeT0iMSIgd2lkdGg9IjYyIiBoZWlnaHQ9IjYyIiByeD0iMTQiIGZpbGw9InVybCgjZykiLz4KICA8cGF0aCBkPSJNMTguNzUgMzMuNSBMMjkgNDMuNSBMNDcuMjUgMjIiIGZpbGw9Im5vbmUiIHN0cm9rZT0iI2ZmZmZmZiIgc3Ryb2tlLXdpZHRoPSI1Ljc1IiBzdHJva2UtbGluZWNhcD0icm91bmQiIHN0cm9rZS1saW5lam9pbj0icm91bmQiLz4KICA8cmVjdCB4PSIxNCIgeT0iNTMuNzUiIHdpZHRoPSIzNiIgaGVpZ2h0PSIzLjUiIHJ4PSIxLjc1IiBmaWxsPSIjZmZmZmZmIiBvcGFjaXR5PSIwLjM2Ii8+CiAgPHJlY3QgeD0iMTQiIHk9IjUzLjc1IiB3aWR0aD0iMTkuNSIgaGVpZ2h0PSIzLjUiIHJ4PSIxLjc1IiBmaWxsPSIjZmZmZmZmIi8+Cjwvc3ZnPgo=');
if ($page==='favicon') {
    $svg = ($_GET['type'] ?? '') === 'svg';
    $file = __DIR__ . ($svg ? '/favicon.svg' : '/favicon.ico');
    if (is_file($file)) {
        header('Content-Type: ' . ($svg ? 'image/svg+xml' : 'image/x-icon'));
        header('Content-Length: ' . (string)filesize($file));
        header('Cache-Control: public, max-age=86400');
        readfile($file);
        exit;
    }
    // The docroot copy is missing (a deployment that never landed the
    // static/binary files - the exact live failure this task keeps hitting),
    // so serve the bytes embedded above instead of 404ing.
    $bytes = base64_decode($svg ? TB_FAVICON_SVG_B64 : TB_FAVICON_ICO_B64, true);
    if ($bytes === false) { http_response_code(404); exit('Not found.'); }
    header('Content-Type: ' . ($svg ? 'image/svg+xml' : 'image/x-icon'));
    header('Content-Length: ' . (string)strlen($bytes));
    header('Cache-Control: public, max-age=86400');
    echo $bytes;
    exit;
}

if ($page==='cronjob') {
    header('Content-Type: text/plain; charset=utf-8');
    // #188: the endpoint is state-changing (auto-scheduler reopen, assign
    // queue, activity + cron log purge) and needs no board session, so it
    // is token-protected exactly like the connector poll (#69, the
    // messenger_poll route above): a wrong or missing token answers HTTP
    // 403, and an empty effective token keeps the endpoint switched off
    // - every request is refused, nothing leaks. GET is the only request
    // shape, ENFORCED in the route: a signed-in POST carrying a valid CSRF
    // field and any action would otherwise fall through the dispatcher
    // with the token in the query - the same Mad UAT finding the poll
    // route guards. The external trigger appends &token=<the effective
    // token> to the URL (README, config.example.php, the #203 card's
    // reveal link). #203 (Settings page since #211): the effective token is
    // the Settings page's Cron token card override when one is saved
    // (app_settings), config.php's cron_token underneath.
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(403);
        exit('Forbidden.');
    }
    $tbCronToken = trim(tb_cron_token_effective($pdo));
    $tbCronGiven = isset($_GET['token']) ? (string)$_GET['token'] : '';
    if ($tbCronToken === '' || !hash_equals($tbCronToken, $tbCronGiven)) {
        http_response_code(403);
        exit('Forbidden.');
    }
    $parts = [];
    try {
        $reopened = reopen_due_tasks($pdo);
        $parts[] = $reopened
            ? 'Auto-scheduler reopened ' . count($reopened) . ' task(s): ' . implode(', ', array_map(fn(int $id): string => '#' . $id, $reopened)) . '.'
            : 'Auto-scheduler: nothing to reopen.';
    } catch (Throwable $e) {
        http_response_code(500);
        exit('Auto-scheduler error: ' . $e->getMessage());
    }
    // #99 T9 (auto-assign queue): the same cron call serves the assign queue
    // after the reopen step - the T5 engine queued the tasks nobody had
    // capacity for, so the next cron call assigns them the moment a worker
    // frees up. The line reports the counters process_queue returned
    // (assigned / dropped stale rows / still waiting), and a queue failure
    // is reported without costing the rest of the report (the purge idiom).
    try {
        $served = process_queue($pdo);
        $parts[] = 'Assign queue: ' . $served['assigned'] . ' assigned, '
            . $served['dropped'] . ' dropped, ' . $served['queued'] . ' waiting.';
    } catch (Throwable $e) {
        $parts[] = 'Assign queue error: ' . $e->getMessage();
    }
    // Activity-log retention (#185): the same cron call purges the rows that
    // outlived the configured days; the forever setting purges nothing.
    try {
        $purged = tb_purge_old_activities($pdo);
        $parts[] = $purged === 1
            ? 'Activity log: 1 expired row purged.'
            : ($purged === 0 ? 'Activity log: nothing to purge.' : 'Activity log: ' . $purged . ' expired rows purged.');
    } catch (Throwable $e) {
        // The scheduler side stays reported even when the purge cannot run.
        $parts[] = 'Activity log purge error: ' . $e->getMessage();
    }
    // Online time: fold the closed days into the daily rollup, then purge the
    // raw minutes past retention (never a day the rollup has not folded in).
    try {
        $rolledDays = tb_presence_rollup($pdo);
        $parts[] = $rolledDays === 0 ? 'Online time: nothing to roll up.' : 'Online time: ' . $rolledDays . ' day(s) rolled up.';
        $presencePurged = tb_purge_presence($pdo);
        $parts[] = $presencePurged === 0 ? 'Online time: nothing to purge.' : 'Online time: ' . $presencePurged . ' expired minute(s) purged.';
    } catch (Throwable $e) {
        $parts[] = 'Online time error: ' . $e->getMessage();
    }
    // #178: the call's own log entry - timestamp, endpoint and every job's
    // result - lands in the cron log before the response goes out (AC1); the
    // retention purge then truncates the entries past the configured days
    // (AC3) and reports its own line. Both are best-effort: a log failure
    // never breaks the cron response (AC4).
    tb_cron_log_append(tb_cron_log_entry($parts));
    try {
        $logPurged = tb_purge_old_cron_log(tb_cron_log_retention_days($pdo));
        $parts[] = $logPurged === 0
            ? 'Cron log: nothing to purge.'
            : 'Cron log: ' . $logPurged . ' expired entr' . ($logPurged === 1 ? 'y' : 'ies') . ' purged.';
    } catch (Throwable $e) {
        $parts[] = 'Cron log purge error: ' . $e->getMessage();
    }
    exit(implode(' ', $parts));
}
// ---- End task scheduler cron controller ---------------------------------------------------

// ---- Connector poll controller (#69, v4 section 13 item 15 = section 11) -------------------
// Called by the external cron job without a user session:
//   GET ?page=messenger_poll&token=<connector_poll_token>
// One call polls every enabled messenger account once (the inbound intake
// walk of #24) and then sends the pending requester replies (the outbound
// flush half of #25), answering a plain-text report - the cron output and
// the report persistence the #24 README left to this task, plus the
// per-account stamps (last_poll_at on every attempt, the #70 last_connect
// pair from the inbound connect outcome). Token-protected (v4 section 10):
// a wrong or missing token answers HTTP 403; an empty or missing config
// token keeps the endpoint switched off (the config.php comment's own
// rule) - every request is refused, nothing leaks. GET is the only request
// shape, ENFORCED in the route: a signed-in POST carrying a valid CSRF field
// and any action would otherwise fall through the dispatcher with the poll
// token in the query (Mad's UAT round 2, 2026-12-07) - such a request is
// answered here with the plain-text Forbidden. before any token check; a
// CSRF-less POST dies earlier at the app-wide verify_csrf() gate, and a
// POST without an action field dies at the app's own action-less guard.
// Always exits.
if ($page==='messenger_poll') {
    header('Content-Type: text/plain; charset=utf-8');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(403);
        exit('Forbidden.');
    }
    $tbPollToken = trim(tb_connector_poll_token());
    $tbPollGiven = isset($_GET['token']) ? (string)$_GET['token'] : '';
    if ($tbPollToken === '' || !hash_equals($tbPollToken, $tbPollGiven)) {
        http_response_code(403);
        exit('Forbidden.');
    }
    require_once __DIR__ . '/src/connector_poll.php';
    try {
        $tbPollReport = tb_connector_poll_run($pdo);
    } catch (Throwable $e) {
        http_response_code(500);
        exit('Connector poll error: ' . $e->getMessage());
    }
    exit(tb_connector_poll_report_text($tbPollReport));
}
// ---- End connector poll controller ---------------------------------------------------------

if (!user() && !in_array($page,['login','install'],true)) {
    // (#58) The session is gone: a form POST that arrives without one is
    // never silently dropped (the sign-in page names the unsaved
    // submission), a browser the board signed in before is told the session
    // ended, and a plain anonymous visit keeps the exact silent redirect it
    // always answered with.
    redirect(tb_login_redirect_target());
}

// ---- Sign out status page (#266, #19 naming) ---------------------------------------------
// The standing twin of the #208 leaving checklist: the Board menu's "My
// status" entry (#19 - renamed from "Sign out status": the page grew into a
// mid-work tracker, not only a pre-sign-off nudge) and the main landing page
// after log in render the SAME holds
// list the sign-out flow shows - the unclaimed TODO pool, the user's open
// work, the unread replies and the unseen events - through the shared card
// renderer in src/helpers.php. Read-only on purpose: the page consumes
// nothing (no message read, no notification seen, no logged-out flag) and
// never offers the "Sign out anyway" confirm - ending the session stays the
// exclusive right of the real sign-out POST (#208). Login-guarded by the
// global guard above, so an anonymous visit lands on the sign-in form.
if ($page === 'signout_status') {
    render_header('My status', $config, $error);
    tb_render_signout_status_card(tb_signout_holds($pdo, (int)user()['id']), (int)user()['id'], $pdo, false);
    render_footer(); exit;
}

// ---- Live badge counters (#64) -------------------------------------------------------------
// A tiny JSON feed for the navbar badge poller: the red messages and
// notifications badges are server-rendered at page load, and this endpoint
// lets the footer script keep them current between page loads (#64 - the
// flag should show up without a manual refresh). Read-only, login-guarded
// like the pages whose badges it reports, and marked no-store so no proxy
// serves one user's counters to another.
if ($page==='badges') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    exit(json_encode([
        'messages' => tb_unread_message_count($pdo, (int)user()['id']),
        // #100: the notification flag toggle hides the badge entirely, so the
        // poller must report 0 for a user who switched it off - otherwise the
        // 10-second feed would re-create the badge the server omitted.
        'notifications' => tb_notification_flag_enabled($pdo, (int)user()['id']) ? tb_unseen_notification_count($pdo, (int)user()['id']) : 0,
        // #141: the trigger sums the navbar carries - the Communicate group
        // badge adds the two chat flags, the My status entry follows the
        // Board total since #200. Computed from the same builders the server
        // render uses, so the feed and the bar agree.
        'communicate' => tb_communicate_badge_count(),
        // #200: the My status entry follows the SAME one-glance total the
        // Board trigger carries - the counters the My status page lists,
        // summed - so the entry badge can never diverge from the Board badge
        // again (the 10 == 10 case). The feed key keeps its name, the number
        // widens; feed and bar agree (#141 rule, same builders both sides).
        'holds' => tb_board_badge_count(),
        // #164: the Board trigger's TOTAL - the holds plus the same chat
        // flags, one number for everything that may need attention. The
        // entry keeps 'holds'; the trigger follows 'board' (its own title).
        'board' => tb_board_badge_count(),
    ]));
}

if ($page==='login') {
    render_header('Sign in',$config,$error); ?>
    <div class="row justify-content-center"><div class="col-md-5"><div class="card p-4"><h2 class="h4 mb-3">Sign in</h2><?php if (($_GET['lost'] ?? '') === '2'): // #58: the submission never reached a save handler - the loss is named, nothing pretends it was stored. ?><div class="alert alert-warning py-2 px-3 mb-3">Your session ended before the form could be saved - the submission was not stored. Sign in again and re-submit.</div><?php elseif (($_GET['lost'] ?? '') === '1'): // #58: the session was ended or lost between requests. ?><div class="alert alert-warning py-2 px-3 mb-3">Your session has ended - sign in again.</div><?php endif; ?><form method="post"><?=csrf_field()?><div class="mb-3"><label class="form-label">Username</label><input class="form-control" name="username" autocomplete="username" required autofocus></div><div class="mb-3"><label class="form-label">Password</label><?=tb_password_input('class="form-control" name="password" autocomplete="current-password" required')?></div><button class="btn btn-primary w-100">Sign in</button></form><p class="small muted mt-3 mb-0">Automated agents: the host bot-check can loop this page on "One moment, please..." before the app runs - patch navigator.webdriver/appVersion in your automation context and reload; the supported path is pinned in the README, section Agent access (webdriver-based sign-in) (#17).</p><?php if ((int)user_count($pdo) === 0): ?><p class="small muted mt-3 mb-0">First time here? <a href="?page=install">Create the administrator account</a>.</p><?php endif; ?></div></div></div>
    <?php render_footer(); exit;
}
if ($page==='install') {
    render_header('Initial setup',$config,$error); ?>
    <div class="row justify-content-center"><div class="col-md-6"><div class="card p-4"><h2 class="h4">Create administrator</h2><p class="muted">Run schema.sql in phpMyAdmin before continuing. This page only works while there are no users.</p><form method="post"><?=csrf_field()?><div class="mb-3"><label class="form-label">Username</label><input class="form-control" name="username" required></div><div class="mb-3"><label class="form-label">Display name</label><input class="form-control" name="display_name" required></div><div class="mb-3"><label class="form-label">Password (10+ characters)</label><?=tb_password_input('class="form-control" name="password" minlength="10" required')?></div><button class="btn btn-primary">Create administrator</button></form></div></div></div>
    <?php render_footer(); exit;
}

if ($page==='download') {
    $id=(int)($_GET['id']??0); $s=$pdo->prepare('SELECT * FROM attachments WHERE id=?'); $s->execute([$id]); $a=$s->fetch();
    // #190: serve-side scoping - the parent task's workflow must be visible
    // to the viewing account (tb_attachment_serve_allowed); a refusal answers
    // the same 404 shape, it never leaks the row's existence.
    if(!$a || !tb_attachment_serve_allowed($pdo,'task',$a) || !is_file(__DIR__.'/uploads/'.$a['stored_name'])) { http_response_code(404); exit('File not found.'); }
    header('Content-Type: '.$a['mime_type']); header('Content-Length: '.$a['file_size']);
    // Strip quotes and control characters (including CRLF) from the stored name
    // so the Content-Disposition header can never be split or malformed.
    $tbName = preg_replace('/[\x00-\x1f\x7f"]+/', '', (string)$a['original_name']) ?? '';
    if ($tbName === '') $tbName = 'attachment';
    header('Content-Disposition: attachment; filename="'.$tbName.'"');
    readfile(__DIR__.'/uploads/'.$a['stored_name']); exit;
}

if ($page==='doc_download') {
    // Know-how attachments (#53): the same headers and sanitization as the
    // task attachment download route above, aimed at the other table.
    $id=(int)($_GET['id']??0); $s=$pdo->prepare('SELECT * FROM document_attachments WHERE id=?'); $s->execute([$id]); $a=$s->fetch();
    // #190: the parent know-how row must exist - an orphaned attachment id
    // answers 404 like a missing row (tb_attachment_serve_allowed).
    if(!$a || !tb_attachment_serve_allowed($pdo,'document',$a) || !is_file(__DIR__.'/uploads/'.$a['stored_name'])) { http_response_code(404); exit('File not found.'); }
    header('Content-Type: '.$a['mime_type']); header('Content-Length: '.$a['file_size']);
    $tbName = preg_replace('/[\x00-\x1f\x7f"]+/', '', (string)$a['original_name']) ?? '';
    if ($tbName === '') $tbName = 'attachment';
    header('Content-Disposition: attachment; filename="'.$tbName.'"');
    readfile(__DIR__.'/uploads/'.$a['stored_name']); exit;
}

if ($page==='project_download') {
    // Project attachments (#36): the same headers and sanitization as the
    // task attachment download route above, aimed at the project table. The
    // #31 replace contract updates the row in place, so the id keeps serving
    // the current version of the file.
    $id=(int)($_GET['id']??0); $s=$pdo->prepare('SELECT * FROM project_attachments WHERE id=?'); $s->execute([$id]); $a=$s->fetch();
    // #190: the parent project row must exist - an orphaned attachment id
    // answers 404 like a missing row (tb_attachment_serve_allowed).
    if(!$a || !tb_attachment_serve_allowed($pdo,'project',$a) || !is_file(__DIR__.'/uploads/'.$a['stored_name'])) { http_response_code(404); exit('File not found.'); }
    header('Content-Type: '.$a['mime_type']); header('Content-Length: '.$a['file_size']);
    $tbName = preg_replace('/[\x00-\x1f\x7f"]+/', '', (string)$a['original_name']) ?? '';
    if ($tbName === '') $tbName = 'attachment';
    header('Content-Disposition: attachment; filename="'.$tbName.'"');
    readfile(__DIR__.'/uploads/'.$a['stored_name']); exit;
}

if ($page === 'updates') {
    if (!is_admin()) { http_response_code(403); exit('Forbidden.'); }
    require __DIR__ . '/updater.php';
    task_board_update_page($pdo, $config);
    exit;
}

// ---- Task archive (#12; #57-D list v2 on the shared CRUD engine) -----------
// Archived (soft-deleted) tasks: view, restore or delete them permanently.
// The #57-D rebuild runs the restorable table through the shared CRUD engine
// (src/crud.php): the rows render exactly what the hand-built table rendered,
// and the page gains the search/sort/pagination mechanics of the other lists.
// The generated links (search form, pagination, sort headers, the per-row
// delete returns) carry the canonical page name, so bookmarks and saved
// links survive.
if ($page === 'archive') {
    $archivePage = 'archive';
    // The search of the task list, narrowed to the archived rows: a literal
    // %, _ or | never acts as a wildcard, and the values reach the query only
    // as bound parameters.
    $conds=['t.archived_at IS NOT NULL']; $params=[];
    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') {
        $term = str_replace(['|','%','_'],['||','|%','|_'],$q);
        $conds[] = "(t.title LIKE ? ESCAPE '|' OR t.description LIKE ? ESCAPE '|')";
        $params[] = '%'.$term.'%'; $params[] = '%'.$term.'%';
    }
    $list=tb_crud_list([
        'pdo'=>$pdo,
        'table'=>'tasks t JOIN statuses s ON s.id=t.status_id LEFT JOIN users u ON u.id=t.created_by',
        'select'=>'t.id,t.title,t.archived_at,t.updated_at,t.created_by,t.ticket_type,s.name status_name,s.color status_color,u.display_name creator,u.last_seen_at creator_last_seen',
        'where'=>$conds,
        'params'=>$params,
        'sortColumns'=>[
            'task'=>'t.title {dir}',
            'status'=>'s.sort_order {dir}, s.name {dir}',
            'creator'=>'u.display_name {dir}',
            'archived'=>'t.archived_at {dir}',
        ],
        // The order of the hand-built page: newest archived first.
        'defaultSort'=>'archived',
        'defaultDir'=>'desc',
        'orderBySuffix'=>'t.id {dir}',
    ]);
    $archivedTasks=$list['rows'];
    $archiveUrl=tb_crud_url_builder($archivePage,['q']);
    // #49: the bulk-delete selection - every archived row carries a checkbox,
    // the header box selects/deselects the page at once, and the shared
    // tb_crud_bulk_select_script wiring (the projects list's engine) keeps the
    // buttons disabled until a row is picked. Permission is not a render-time
    // question: the bulk handler skips rows the user may not delete and the
    // skip flash names it, exactly like the projects bulk (#36).
    // #138: the same selection now drives a second button - Restore selected
    // posts bulk_restore_tasks through the very form, so one tick restores or
    // deletes; the restore carries no confirm (parity with the single-row
    // restore) while the delete keeps its data-confirm ask.
    // #49 v2: the row checkboxes are form-associated with the bulk form via
    // the form= attribute, and the bulk <form> itself wraps only its button in
    // the pagination trailing slot. The row Restore/Delete forms stay siblings,
    // never children: the v1 markup wrapped the whole card in the bulk form,
    // the HTML5 tree builder hands the first inner </form> to the OPEN form,
    // and the Delete selected button's form-owner landed on a row form - the
    // click posted restore_task on the last row instead of the selection.
    $archiveColumns=[
        ['header'=>'<th class="ps-3" style="width:36px"><input type="checkbox" class="form-check-input" id="check-all-archive" aria-label="Select all archived tasks on this page"></th>','cell'=>fn(array $t): string => '<td class="ps-3"><input type="checkbox" class="form-check-input archive-row-check" name="task_ids[]" value="'.$t['id'].'" form="bulk-archive-form" aria-label="Select archived task #'.$t['id'].'"></td>'],
        ['label'=>'Task','sortKey'=>'task','sort'=>$list['sort'],'url'=>$archiveUrl,'cell'=>fn(array $t): string => '<td><a class="fw-semibold text-decoration-none" href="?page=task&id='.$t['id'].'">#'.$t['id'].' · '.h($t['title']).'</a>'.tb_ticket_type_badge($t['ticket_type'] ?? null, (string)$t['title'], true).'</td>'],
        ['label'=>'Status','sortKey'=>'status','sort'=>$list['sort'],'url'=>$archiveUrl,'cell'=>fn(array $t): string => '<td>'.tb_status_badge((string)$t['status_name'], $t['status_color'] ?? null, $pdo).'</td>'],
        ['label'=>'Creator','sortKey'=>'creator','sort'=>$list['sort'],'url'=>$archiveUrl,'cell'=>fn(array $t): string => '<td>'.tb_user_with_activity(['display_name'=>$t['creator'],'last_seen_at'=>$t['creator_last_seen']??null]).'</td>'],
        ['label'=>'Archived','sortKey'=>'archived','sort'=>$list['sort'],'url'=>$archiveUrl,'cell'=>fn(array $t): string => '<td class="small muted">'.h(tb_ago($t['archived_at'])).'</td>'],
        ['label'=>'Actions','cell'=>function(array $t) use ($archivePage): string {
            $canDelete=is_admin()||(int)$t['created_by']===(int)user()['id'];
            return '<td class="text-nowrap"><form method="post" class="d-inline">'.csrf_field().'<input type="hidden" name="action" value="restore_task"><input type="hidden" name="id" value="'.$t['id'].'"><button class="btn btn-sm btn-outline-primary">Restore</button></form>'.($canDelete?' <form method="post" class="d-inline" onsubmit="return confirm(\'Delete task #'.$t['id'].' permanently? This cannot be undone.\')">'.csrf_field().'<input type="hidden" name="action" value="delete_task"><input type="hidden" name="id" value="'.$t['id'].'"><input type="hidden" name="return" value="?page='.$archivePage.'"><button class="btn btn-sm btn-outline-danger">Delete</button></form>':'').'</td>';
        }],
    ];
    render_header('Archive',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Archive</h1><div class="muted"><?=$list['total']?> archived task<?=$list['total']===1?'':'s'?></div></div><a class="btn btn-outline-secondary" href="?">Back to tasks</a></div>
    <p class="small muted">Archived tasks are hidden from the task list but kept here. Restore brings a task back unchanged; Delete removes it and its comments, attachments, history and links permanently. Tick rows and use Restore selected to bring several back at once, or Delete selected to remove them permanently.</p>
    <form method="get" class="d-flex gap-2 mb-3"><input type="hidden" name="page" value="<?=$archivePage?>"><input class="form-control" type="search" name="q" value="<?=h($q)?>" placeholder="Search title and description..." aria-label="Search archived tasks"><button class="btn btn-outline-secondary">Search</button><?php if($q!==''): ?><a class="btn btn-link" href="?page=<?=$archivePage?>&amp;clear_search=1">Clear</a><?php endif; ?></form>
    <?php ob_start(); ?>
<form method="post" id="bulk-archive-form" onsubmit="var m=event.submitter&&event.submitter.dataset.confirm;return m?confirm(m):true;"><?=csrf_field()?><input type="hidden" name="return" value="<?=h($archiveUrl(['p'=>$list['page']]))?>"><button type="submit" class="btn btn-outline-primary" name="action" value="bulk_restore_tasks" id="bulk-restore-btn" disabled>Restore selected (<span id="bulk-restore-count">0</span>)</button> <button type="submit" class="btn btn-outline-danger" name="action" value="bulk_delete_tasks" id="bulk-archive-btn" disabled data-confirm="Delete all selected archived tasks permanently? This cannot be undone.">Delete selected (<span id="bulk-archive-count">0</span>)</button></form>
    <?php $bulkArchiveControls=trim(ob_get_clean()); ?>
    <div class="card"><?=tb_crud_table(['columns'=>$archiveColumns,'rows'=>$archivedTasks,'emptyText'=>$q!==''?'No archived tasks match the search.':'The archive is empty.','emptyColspan'=>6])?></div>
    <?php echo tb_crud_pagination(['ariaLabel'=>'Archive list pages','page'=>$list['page'],'pages'=>$list['pages'],'url'=>$archiveUrl,'trailing'=>$bulkArchiveControls]), "\n"; ?>
    <?=tb_crud_bulk_select_script(['selectAllId'=>'check-all-archive','rowClass'=>'archive-row-check','bulkButtonId'=>'bulk-archive-btn','countId'=>'bulk-archive-count','moveButtonId'=>'bulk-restore-btn','moveCountId'=>'bulk-restore-count','regionSwapEvent'=>false])?>
    <?php render_footer(); exit;
}

// ---- Messages older-page feed (#94) ----------------------------------------
// The JSON endpoint behind the chat's infinity scroll: given a conversation
// (?u=peer id, or u=0 for the deleted-user thread) and the id of the oldest
// message already rendered (?before=), it returns the next older page of up
// to 20 bubbles as ready-made HTML - the exact markup tb_message_bubble()
// renders on the page itself, so pulling history changes nothing visually
// and the escaping stays server-side. Every row is scoped to the signed-in
// user by the pair WHERE clauses, so a foreign ?u= yields an empty page and
// an unknown one a 404; nothing outside a visitor's own conversations can
// leave this endpoint.
// ---- Messages live feed (#114) ----------------------------------------------
// The JSON poll endpoint that makes the messenger page behave like a chat
// app between full loads: it returns the bubbles newer than ?after= for the
// open conversation, the people rows (unread badges, activity indicators,
// open-conversation highlight) exactly as a fresh load would render them,
// and the viewer's unread count for the page badge. Viewing semantics stay
// the board's own: the bubbles this feed hands over are on screen now, so
// exactly the open conversation's incoming messages flip to read here - a
// message from anybody else keeps its red badge until their conversation is
// opened. The poll cadence and the hidden-tab rules mirror the shared list
// refresh script (#51).
if ($page==='messages_live') {
    // #188: the poll is navigation-invisible and stays so - tb_list_view_boot
    // no longer stamps a last-page marker at all (the #113 consecutive-visit
    // escape it served was retired by #188: every bare request of a list
    // page replays the stored view), so the marker bookkeeping that this
    // block used to restore is gone with it.
    $me=(int)user()['id'];
    // View-as (#151): the feed runs as the VIEWED user - their bubbles, their
    // people rows, their badge - but never consumes their state: the read
    // flip below is skipped while viewing, so their unread badges keep
    // counting exactly as if nobody had looked.
    $viewAs=tb_messages_view_as_user($pdo);
    $viewerId=$viewAs!==null?(int)$viewAs['id']:$me;
    $u=isset($_GET['u'])?(int)$_GET['u']:-1;
    $after=max(0,(int)($_GET['after'] ?? 0));
    // The people rows carry the chat page name in their links; the feed
    // always builds them for the messenger's canonical page name.
    $chatPage='messages';
    if ($u!==0 && $u<=0) { http_response_code(404); header('Content-Type: application/json; charset=utf-8'); exit(json_encode(['error'=>'Unknown conversation.'])); }
    if ($u>0) {
        $s=$pdo->prepare('SELECT 1 FROM users WHERE id=?'); $s->execute([$u]);
        if(!$s->fetchColumn()){ http_response_code(404); header('Content-Type: application/json; charset=utf-8'); exit(json_encode(['error'=>'Unknown conversation.'])); }
    }
    // The new bubbles of the open thread, oldest first - the append order of
    // a chat log. A cap keeps one poll bounded; the cursor advances over the
    // rows actually returned, so the next poll drains the rest.
    if ($u===0) {
        $t=$pdo->prepare('SELECT * FROM messages WHERE ((recipient_id=? AND sender_id IS NULL) OR (sender_id=? AND recipient_id IS NULL)) AND id>? ORDER BY id ASC LIMIT 50');
        $t->execute([$viewerId,$viewerId,$after]);
    } else {
        $t=$pdo->prepare('SELECT * FROM messages WHERE ((sender_id=? AND recipient_id=?) OR (sender_id=? AND recipient_id=?)) AND id>? ORDER BY id ASC LIMIT 50');
        $t->execute([$viewerId,$u,$u,$viewerId,$after]);
    }
    $rows=$t->fetchAll();
    // #195: the feed consumes the bubbles it just handed over ONLY when the
    // open conversation was explicitly opened - the page renders
    // data-tb-chat-explicit="1" for a ?u= pick and the poll carries
    // explicit=1. An auto-selected preview thread (the picker chose it) is
    // looked at without consuming, so its red badge survives until the
    // operator actually clicks the person - the same rule the page mark
    // follows. u=0 explicit marks the deleted-user thread's orphans the
    // same way. View-as (#151) never consumes, unchanged.
    if ($rows && $viewAs===null && ($_GET['explicit'] ?? '')==='1') {
        if ($u>0) {
            $pdo->prepare('UPDATE messages SET is_read=1 WHERE recipient_id=? AND is_read=0 AND sender_id=?')->execute([$me,$u]);
        } else {
            $pdo->prepare('UPDATE messages SET is_read=1 WHERE recipient_id=? AND is_read=0 AND sender_id IS NULL')->execute([$me]);
        }
    }
    $html='';
    $lastId=$after;
    $feedAttachments=tb_message_attachments($pdo,array_map(function($m){return (int)$m['id'];},$rows));
    foreach ($rows as $m) {
        $mine=$m['sender_id']!==null&&(int)$m['sender_id']===$viewerId;
        $html.=tb_message_bubble($m,$mine,$feedAttachments[(int)$m['id']]??[],is_admin(),$pdo);
        $lastId=(int)$m['id'];
    }
    $people=tb_chat_people_model($pdo,$viewerId);
    $feedPeer=null;
    if ($u>0) {
        $fp=$pdo->prepare('SELECT id, display_name, last_seen_at, logged_out FROM users WHERE id=?');
        $fp->execute([$u]);
        $row=$fp->fetchAll();
        $feedPeer=$row?['id'=>(int)$row[0]['id'],'display_name'=>(string)$row[0]['display_name'],'last_seen_at'=>$row[0]['last_seen_at'] ?? null,'logged_out'=>(int)($row[0]['logged_out'] ?? 0)]:null;
    } elseif ($u===0) {
        $feedPeer=['id'=>0,'display_name'=>'Deleted user','last_seen_at'=>null,'logged_out'=>0];
    }
    // #118: how far the seen status has reached for the viewer's own messages
    // in the open conversation - the peer opening the thread flips the Sent
    // labels to Seen in place, without a page reload. While viewing as
    // somebody (#151) the "own messages" are the viewed user's, so the
    // labels tell their story, not the admin's.
    if ($u>0) {
        $seen=$pdo->prepare('SELECT COALESCE(MAX(id),0) FROM messages WHERE sender_id=? AND recipient_id=? AND is_read=1');
        $seen->execute([$viewerId,$u]);
    } else {
        $seen=$pdo->prepare('SELECT COALESCE(MAX(id),0) FROM messages WHERE sender_id=? AND recipient_id IS NULL AND is_read=1');
        $seen->execute([$viewerId]);
    }
    $seenUpTo=(int)$seen->fetchColumn();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    exit(json_encode([
        'html'=>$html,
        'lastId'=>$lastId,
        'peopleHtml'=>tb_chat_people_rows($people['entries'],$people['unreadBySender'],$people['orphanUnread'],$feedPeer,$chatPage),
        'newCount'=>tb_unread_message_count($pdo,$viewerId),
        'seenUpTo'=>$seenUpTo,
    ], JSON_UNESCAPED_UNICODE));
}

if ($page==='messages_more') {
    $me=(int)user()['id'];
    // View-as (#151): the older pages load for the VIEWED user's thread too.
    $viewerId=tb_messages_view_as_id($pdo);
    $u=isset($_GET['u'])?(int)$_GET['u']:-1;
    $before=(int)($_GET['before'] ?? 0);
    if ($u!==0 && $u<=0) { http_response_code(404); exit('Unknown conversation.'); }
    if ($u>0) {
        $s=$pdo->prepare('SELECT 1 FROM users WHERE id=?'); $s->execute([$u]);
        if(!$s->fetchColumn()){ http_response_code(404); exit('Unknown conversation.'); }
    }
    if ($u===0) {
        $t=$pdo->prepare('SELECT * FROM messages WHERE ((recipient_id=? AND sender_id IS NULL) OR (sender_id=? AND recipient_id IS NULL))'.($before>0?' AND id<?':'').' ORDER BY id DESC LIMIT 21');
        $t->execute($before>0?[$viewerId,$viewerId,$before]:[$viewerId,$viewerId]);
    } else {
        $t=$pdo->prepare('SELECT * FROM messages WHERE ((sender_id=? AND recipient_id=?) OR (sender_id=? AND recipient_id=?))'.($before>0?' AND id<?':'').' ORDER BY id DESC LIMIT 21');
        $t->execute($before>0?[$viewerId,$u,$u,$viewerId,$before]:[$viewerId,$u,$u,$viewerId]);
    }
    $rows=$t->fetchAll();
    $feedHasMore=count($rows)>20;
    if ($feedHasMore) $rows=array_slice($rows,0,20);
    $rows=array_reverse($rows);
    $feedAttachments=tb_message_attachments($pdo,array_map(function($m){return (int)$m['id'];},$rows));
    $html='';
    foreach ($rows as $m) {
        $mine=$m['sender_id']!==null&&(int)$m['sender_id']===$viewerId;
        $html.=tb_message_bubble($m,$mine,$feedAttachments[(int)$m['id']]??[],is_admin(),$pdo);
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    exit(json_encode([
        'hasMore'=>$feedHasMore,
        'oldestId'=>count($rows)?(int)$rows[0]['id']:null,
        'html'=>$html,
    ], JSON_UNESCAPED_UNICODE));
}

// ---- Message attachment download (#94) -------------------------------------
// Serves one chat attachment to the participants of its conversation only:
// the sender or the recipient of the parent message (either side may be the
// deleted user; a NULL user id never matches a viewer, so a stranger's
// request stops at the participant check with a 403 before the filesystem
// is ever touched). File output mirrors the task/document download routes.
if ($page==='message_download') {
    $id=(int)($_GET['id']??0);
    $s=$pdo->prepare('SELECT a.*, m.sender_id sender_user, m.recipient_id recipient_user FROM message_attachments a JOIN messages m ON m.id=a.message_id WHERE a.id=?');
    $s->execute([$id]);
    $a=$s->fetch();
    if(!$a) { http_response_code(404); exit('File not found.'); }
    $me=(int)user()['id'];
    // View-as (#151): an administrator reading the board as somebody else is
    // a participant of that user's conversations for the attachment route -
    // the surveillance would be half-blind if the paperclips stayed opaque.
    $viewAs=tb_messages_view_as_user($pdo);
    $asId=$viewAs!==null?(int)$viewAs['id']:null;
    if (!((int)$a['sender_user']===$me || (int)$a['recipient_user']===$me
        || ($asId!==null && ((int)$a['sender_user']===$asId || (int)$a['recipient_user']===$asId)))) { http_response_code(403); exit('Forbidden.'); }
    if (!is_file(tb_attachment_path((string)$a['stored_name']))) { http_response_code(404); exit('File not found.'); }
    header('Content-Type: '.$a['mime_type']); header('Content-Length: '.$a['file_size']);
    $tbName = preg_replace('/[\x00-\x1f\x7f"]+/', '', (string)$a['original_name']) ?? '';
    if ($tbName === '') $tbName = 'attachment';
    header('Content-Disposition: attachment; filename="'.$tbName.'"');
    readfile(tb_attachment_path((string)$a['stored_name'])); exit;
}

// ---- Message board (#56, messenger redesign #65, chat UX #94) ---------------
// A messenger-style board: every other user on the left with their unread
// count, the thread with the selected person as chat bubbles on the right
// (mine carry the sending time and the Seen/Sent status), and the sender
// form under the thread. Viewing the board marks the messages read - the
// badge on the page and in the navbar always means "new since the last
// visit". The navbar carries the same count as a badge.
// Chat UX (#94): the thread fills the page height and scrolls (1), opens on
// the last 20 messages with the composer pinned to the bottom (2, 4) and
// pulls older pages on demand while scrolling up (3), Enter sends while
// Shift+Enter / Ctrl+Enter make a newline (5), the composer carries an
// attachment button (6), the people list orders by latest conversation (7)
// and on mobile only one pane shows at a time (8-10).
if ($page === 'messages') {
    // The #57-E rebuild runs the messenger's people list through the shared
    // CRUD engine (src/crud.php): the rows render exactly what the hand-built
    // list rendered, and the page gains the search/pagination mechanics of the
    // other lists while the #94 chat regions stay untouched. The generated
    // links (people rows, the back arrow, the search form, the pagination)
    // carry the canonical page name, so bookmarks and the #98 deep links
    // survive.
    $chatPage = 'messages';
    // #72: u=<id> is the single URL param model the messenger honors. The
    // retired with=<name> shape is not read anywhere and never emitted - a
    // shared or bookmarked link that still carries it is redirected to the
    // same address rewritten to the canonical param set, so the address bar
    // and the rendered conversation can never contradict and a reload or a
    // share reproduces exactly what is on screen. The rewrite is an allowlist
    // (u, q, clear_search): anything else riding the deep link is dropped
    // with it, leaving no mixed param state anywhere.
    if (isset($_GET['with'])) {
        $tbCanonical=[];
        if (isset($_GET['u'])) $tbCanonical[]='u='.urlencode((string)$_GET['u']);
        if (isset($_GET['q'])) $tbCanonical[]='q='.urlencode((string)$_GET['q']);
        if (isset($_GET['clear_search'])) $tbCanonical[]='clear_search=1';
        redirect('?page=messages'.($tbCanonical?'&'.implode('&',$tbCanonical):''));
    }
    $me=(int)user()['id'];
    // View user conversations (#151): an admin may read the whole messenger
    // AS another user. $viewerId is who the page renders for - the admin's
    // own id unless a view-as session is active - while $me stays the
    // signed-in account for the navbar badge and the session itself.
    $viewAs=tb_messages_view_as_user($pdo);
    $viewerId=$viewAs!==null?(int)$viewAs['id']:$me;
    // #195: a message is read when its conversation is OPENED - an explicit
    // ?u= pick - NOT when the messages page is merely loaded. The old bulk
    // UPDATE ("viewing the board marks the messages read") made every badge
    // mean "new since the last visit": a visitor who only LOOKED at the
    // people list - or at the auto-selected preview thread the picker chose
    // for them - had every alert consumed without ever clicking the sender,
    // exactly the #195 report. The mark now runs BEFORE the badge and the
    // read model below, so the opened thread renders as read while every
    // other conversation keeps its badge. u=0 explicit is the deleted-user
    // thread (#17) and marks the orphan messages the same way. View-as
    // (#151) reads WITHOUT consuming, unchanged - the viewed user's badges
    // keep counting as if nobody had looked.
    $explicitPeer=isset($_GET['u']);
    $peerIdHint=isset($_GET['u'])?(int)$_GET['u']:-1;
    if ($viewAs===null && $explicitPeer && $peerIdHint>=0) {
        if ($peerIdHint>0) {
            $pdo->prepare('UPDATE messages SET is_read=1 WHERE recipient_id=? AND is_read=0 AND sender_id=?')->execute([$me,$peerIdHint]);
        } else {
            $pdo->prepare('UPDATE messages SET is_read=1 WHERE recipient_id=? AND is_read=0 AND sender_id IS NULL')->execute([$me]);
        }
    }
    // The page badge shows what the VIEWED user would see (#151: "I see the
    // messages page as the user would"); the navbar badge keeps the admin's
    // own count - the navbar always belongs to the signed-in account. Both
    // count AFTER the explicit mark above, so the opened conversation's
    // alerts are gone from every badge on this very page.
    $newCount=tb_unread_message_count($pdo,$viewerId);
    $GLOBALS['TB_UNREAD_BADGE']=$viewAs!==null?tb_unread_message_count($pdo,$me):$newCount;
    // The left-pane read model (#114) is shared with the messages_live feed:
    // per-person unread counts, the orphan counters and the people rows in
    // the #94 activity order - read after the mark, so the left list shows
    // the opened thread as read and the rest exactly as new as they are.
    $pq = trim((string)($_GET['q'] ?? ''));
    $chatPeopleModel=tb_chat_people_model($pdo,$viewerId,$pq);
    $unreadBySender=$chatPeopleModel['unreadBySender'];
    $orphanUnread=$chatPeopleModel['orphanUnread'];
    $chatEntries=$chatPeopleModel['entries'];
    $peopleList=['page'=>$chatPeopleModel['page'],'pages'=>$chatPeopleModel['pages']];
    $peopleUrl=tb_crud_url_builder($chatPage,['q','u']);
    // The selected conversation: ?u=<user id>, with u=0 as the "Deleted user"
    // thread (#17: messages survive account deletion, both FKs SET NULL).
    // Without a valid selection the newest unread sender wins, else the
    // conversation with the most recent activity, else the first person of
    // the list. The peer is resolved straight from the users table (#57-E):
    // the people list now paginates, so a deep link to a person whose row
    // sits on another people page must still open exactly their conversation
    // instead of falling through to the auto-select.
    $explicitPeer=isset($_GET['u']);
    $peerId=isset($_GET['u'])?(int)$_GET['u']:-1;
    $peer=null;
    $peerExplicit=false;
    // #72: an explicit ?u= that names no openable conversation - an unknown
    // id or the viewer's own id - must never silently open a DIFFERENT
    // thread (the no-silent-failure rule #42 round 2 applied here). The
    // flag routes the request to the plain people list instead of the
    // auto-select: no thread renders, the live feed stays off (nothing is
    // on screen to feed) and the auto-select mark stays off (nothing was
    // opened, so nothing may be consumed).
    $peerUnresolved=false;
    $peerRowById=function(int $id) use ($pdo): ?array {
        $s=$pdo->prepare('SELECT id, display_name, last_seen_at, logged_out FROM users WHERE id=?');
        $s->execute([$id]);
        $row=$s->fetchAll();
        return $row ? ['id'=>(int)$row[0]['id'],'display_name'=>(string)$row[0]['display_name'],'last_seen_at'=>$row[0]['last_seen_at'] ?? null,'logged_out'=>(int)($row[0]['logged_out'] ?? 0)] : null;
    };
    if ($peerId>0 && $peerId!==$viewerId) {
        // The viewer's own id is excluded on purpose: the people list never
        // contains the viewer's own row (no self-conversation), so a crafted
        // ?u=<viewer id> falls through to the plain people list below - the
        // same treatment an unknown id gets (#72). While viewing as somebody
        // (#151) the viewer is the VIEWED user, so even the admin's own id
        // opens the viewed user's picture of that thread.
        $peer=$peerRowById($peerId);
        if ($peer!==null) $peerExplicit=true;
    }
    if ($peerId===0 && $explicitPeer) $peerExplicit=true;
    if ($peerId>0 && $explicitPeer && $peer===null) $peerUnresolved=true;
    // #43: the retired to= deep link. Nothing on develop emits or reads to=
    // - it survives only in agent-authored text (the #43 report links) - and
    // names are not unique (Admin 00:17), so a to= link never resolves to a
    // thread. What it must never do is silently open ANOTHER thread: left
    // alone the URL falls through to the auto-select below and the visitor
    // reads - and can post to - a conversation the link never named, the
    // exact cross-post the report opens with. With to= in the query the
    // auto-select is suppressed, an explicit note renders in its place and
    // the thread column stays empty unless a canonical ?u= pick names the
    // conversation; the canonical deep link keeps working unchanged. A to=
    // load with no canonical pick routes through #72's $peerUnresolved
    // machinery below (plain people list, "No conversation selected", no
    // composer, no live feed).
    $tbLegacyTo=isset($_GET['to']);
    if ($tbLegacyTo && !$peerExplicit) $peerUnresolved=true;
    if ($peer===null && $peerId!==0 && !$explicitPeer && !$tbLegacyTo) {
        if ($unreadBySender) {
            $newest=$pdo->prepare('SELECT sender_id FROM messages WHERE recipient_id=? AND is_read=0 AND sender_id IS NOT NULL ORDER BY id DESC LIMIT 1');
            $newest->execute([$viewerId]);
            $newestId=(int)($newest->fetchAll(PDO::FETCH_COLUMN)[0] ?? 0);
            if ($newestId>0) $peer=$peerRowById($newestId);
        }
        if ($peer===null) {
            $recent=$pdo->prepare('SELECT CASE WHEN sender_id=? THEN recipient_id ELSE sender_id END other_id FROM messages WHERE sender_id=? OR recipient_id=? ORDER BY id DESC LIMIT 1');
            $recent->execute([$viewerId,$viewerId,$viewerId]);
            $otherId=(int)($recent->fetchAll(PDO::FETCH_COLUMN)[0] ?? 0);
            if ($otherId>0) $peer=$peerRowById($otherId);
        }
        if ($peer===null && $chatEntries) { foreach ($chatEntries as $p) { if ((int)$p['id']!==0) { $peer=$p; break; } } }
        $peerId=$peer===null?0:(int)$peer['id'];
    }
    // Single-pane mobile view (#94 points 8-10): the chat row only carries
    // the peer class when the visitor explicitly opened a conversation
    // (?u=...), so the mobile default stays the people list; on desktop the
    // class is inert - the CSS only acts on it inside the mobile breakpoint.
    $hasPeer=$peerExplicit;
    // The thread with the selected person, oldest first like a chat log. For
    // u=0 the thread holds the messages whose other end was deleted. The
    // newest page of up to 20 messages renders on load (#94 point 2); older
    // pages load on demand through the messages_more feed (#94 point 3),
    // fetched by the cursor the scroll container carries.
    $threadRows=[];
    if ($peerId===0) {
        $t=$pdo->prepare('SELECT * FROM messages WHERE (recipient_id=? AND sender_id IS NULL) OR (sender_id=? AND recipient_id IS NULL) ORDER BY id DESC LIMIT 21');
        $t->execute([$viewerId,$viewerId]);
        $threadRows=$t->fetchAll();
    } elseif ($peer!==null) {
        $t=$pdo->prepare('SELECT * FROM messages WHERE (sender_id=? AND recipient_id=?) OR (sender_id=? AND recipient_id=?) ORDER BY id DESC LIMIT 21');
        $t->execute([$viewerId,$peerId,$peerId,$viewerId]);
        $threadRows=$t->fetchAll();
    }
    $hasMore=count($threadRows)>20;
    if ($hasMore) $threadRows=array_slice($threadRows,0,20);
    $thread=array_reverse($threadRows);
    $oldestId=count($thread)?(int)$thread[0]['id']:null;
    // #114: the live feed cursor - the newest message id the page rendered.
    $newestId=count($thread)?(int)$thread[count($thread)-1]['id']:0;
    $threadAttachments=tb_message_attachments($pdo,array_map(function($m){return (int)$m['id'];},$thread));
    // Task #87 (the braces): the composer's recipient binds to the RENDERED
    // conversation - derived from the $peer object the thread above renders,
    // never from a peer id a previous state left behind. Every load path that
    // can render a composer goes through this one binding: the explicit ?u=
    // load resolves $peer from the address, the auto-select resolves it from
    // the read model, and the retired shapes never render a composer at all
    // (with= redirects per #72, to= refuses visibly per #43). A stale binding
    // - the report's defect: the pane shows the picked conversation while the
    // hidden recipient_id keeps the previous one - cannot come out of this
    // template, and the send-side belt in the send_message action refuses the
    // shape on the wire even if a future regression reintroduces it. When no
    // conversation object stands behind the load the composer does not render
    // at all ($tbComposerPeer stays 0: the unresolved, self-pick and deleted
    // branches own those loads, unchanged from the pre-#87 behavior).
    $tbComposerPeer=($peer!==null&&(int)$peer['id']>0)?(int)$peer['id']:0;
    render_header('Messages',$config,$error); ?>
    <style>
    .tb-chat{height:calc(100vh - 195px);height:calc(100dvh - 195px);min-height:420px;align-items:stretch}
    /* The chat JS re-sizes the row to the exact space under the page header,
       so the composer stays inside the viewport no matter how the header
       wraps (the calc above is only the no-JS fallback). */
    .tb-chat>.col-lg-4,.tb-chat>.col-lg-8{display:flex;min-height:0;height:100%}
    .tb-chat .card{display:flex;flex-direction:column;flex:1 1 auto;width:100%;min-height:0}
    .tb-chat-people-card{overflow-y:auto}
    /* #165: the chat head rides the same small-screen overflow discipline as
       the page heads - the row wraps and the title shrinks below its content
       width, so the admin-only delete controls ("Delete selected", "Delete
       conversation") drop onto their own line on a phone viewport instead of
       pushing the row past the right screen edge (the UAT finding: the admin
       delete button measured right=400 on a 375px display, 25px clipped).
       Wrap and word-break only engage on overflow - wide desktops are
       unchanged. */
    .tb-chat-head{flex:0 0 auto;flex-wrap:wrap;row-gap:.5rem}
    .tb-chat-head h2{margin-bottom:0;overflow-wrap:anywhere;min-width:0}
    .tb-chat-scroll{flex:1 1 auto;overflow-y:auto;min-height:0;padding:6px 2px}
    .tb-chat-composer{flex:0 0 auto}
    .tb-chat-back{display:none}
    /* #122: the admin delete controls of a bubble sit on their own row,
       checkbox first, the single-message button next to it. */
    .tb-chat-delrow{display:flex;align-items:center;gap:.5rem;margin-top:.25rem}
    .tb-chat-delcheck{opacity:.75;font-size:.875rem;font-weight:400}
    .tb-chat-delone{display:inline}
    @media (max-width: 991.98px){
      /* #117: on a phone the intro (title + description) only pushes the chat
         down - the chat top sits right below the main menu header instead. The
         unread count stays visible on the navbar Messages badge, and the chat
         re-size JS below measures the freed space at runtime. The !important
         is not optional: the intro row carries Bootstrap's d-flex utility,
         whose display:flex!important beats a plain display:none (#117 v2 -
         the pre-v2 rule silently lost and the intro stayed on the phone). */
      .tb-chat-intro{display:none!important}
      /* #129: the "Message sent." ribbon renders on the top of the chat, is
         never dismissed and on a phone only eats chat area - the bubble's
         own Sent/Seen status (#118) already tells that story there, so the
         ribbon is hidden below the lg breakpoint. The !important is the
         same defence the intro hide uses against Bootstrap's display
         utilities. Desktop keeps the ribbon, and any other flash (the
         dropped-submit note included) still renders on the phone - only
         the marked send confirmation hides. */
      .tb-flash-message-sent{display:none!important}
      .tb-chat>.col-lg-4,.tb-chat>.col-lg-8{flex:0 0 100%;max-width:100%;height:100%}
      .tb-chat>.col-lg-8{display:none}
      .tb-chat.has-peer>.col-lg-8{display:flex}
      .tb-chat.has-peer>.col-lg-4{display:none}
      .tb-chat.has-peer .tb-chat-back{display:inline-block}
      .tb-chat-bubble{max-width:88%!important}
    }
    </style>
    <?php if ($viewAs!==null): ?>
    <!-- View user conversations (#151): the persistent ribbon while the
         admin reads the messenger as somebody else - the clicked exit ends
         the session and restores the admin's own view in one POST. -->
    <div class="alert alert-warning py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3" role="status" data-tb-view-as-ribbon>
        <span>Messages are viewed as <b><?=h($viewAs['display_name'])?></b> &middot; reading only &middot; the user's unread badges are not consumed.</span>
        <form method="post" class="mb-0"><?=csrf_field()?><input type="hidden" name="action" value="view_as_exit"><button class="btn btn-sm btn-outline-secondary" title="View your own messages">View your own messages</button></form>
    </div>
    <?php endif; ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head tb-chat-intro"><div><h1 class="h3 mb-0">Messages</h1><div class="muted">A messenger-style board: pick a person on the left, chat in bubbles on the right - every message shows when it was sent and whether it was seen.</div></div><span class="badge text-bg-danger fs-6" data-tb-chat-newcount><?=$newCount?> new message<?=$newCount===1?'':'s'?></span></div>
    <?php if ($tbLegacyTo): ?>
    <!-- #43: the retired to= deep link fails visibly - no thread opens
         because of it (the auto-select is suppressed above), the canonical
         u=<id> link keeps working, and the note says so on the page instead
         of leaving the visitor in a thread the link never named. -->
    <div class="alert alert-warning py-2 px-3 mb-3" role="alert" data-tb-legacy-to-note>This link carries the retired <code>to=</code> parameter - names are not unique, so it was ignored and it opened no conversation on its own. Deep links carry <code>u=&lt;id&gt;</code>; pick a person on the left.</div>
    <?php endif; ?>
    <div class="row g-4 tb-chat<?=$hasPeer?' has-peer':''?>" data-tb-chat data-tb-chat-live-url="<?=($peerUnresolved||$peerId<0)?'':h('?page=messages_live&u='.$peerId)?>" data-tb-chat-explicit="<?=(!$viewAs&&$peerExplicit)?'1':'0'?>" data-tb-chat-autoselect="<?=(!$viewAs&&!$peerExplicit&&$peerId>=0&&!$peerUnresolved)?'1':'0'?>">
        <div class="col-lg-4 tb-chat-people"><div class="card p-3 tb-chat-people-card"><h2 class="h5">People</h2>
            <?php if (is_admin()):
                $vaUsers=$pdo->prepare('SELECT id, display_name FROM users WHERE id<>? ORDER BY display_name ASC');
                $vaUsers->execute([$me]); ?>
            <!-- View user conversations (#151): the "view as" select. Only an
                 administrator sees it; the choice rides a CSRF-guarded POST
                 and the session it writes is re-checked on every read. -->
            <form method="post" class="d-flex gap-2 mb-2" data-tb-view-as-form title="See the messenger exactly as this user would"><?=csrf_field()?><input type="hidden" name="action" value="view_as_enter"><select name="user_id" class="form-select form-select-sm" aria-label="View the board as another user" onchange="this.form.requestSubmit?this.form.requestSubmit():this.form.submit()"><option value="">View as...</option><?php foreach ($vaUsers->fetchAll() as $vaUser): ?><option value="<?=$vaUser['id']?>"<?=$viewAs!==null&&(int)$viewAs['id']===(int)$vaUser['id']?' selected':''?>><?=h($vaUser['display_name'])?></option><?php endforeach; ?></select></form>
            <?php endif; ?>
            <form method="get" class="d-flex gap-2 mb-2"><input type="hidden" name="page" value="<?=$chatPage?>"><?php if($peerExplicit): ?><input type="hidden" name="u" value="<?=$peerId?>"><?php endif; ?><input class="form-control form-control-sm" type="search" name="q" value="<?=h($pq)?>" placeholder="Search people..." aria-label="Search people"><button class="btn btn-sm btn-outline-secondary">Search</button><?php if($pq!==''): ?><a class="btn btn-link btn-sm" href="<?=h($peerExplicit?'?page='.$chatPage.'&u='.$peerId:'?page='.$chatPage)?>&amp;clear_search=1">Clear</a><?php endif; ?></form>
            <div data-tb-chat-people-rows<?php if($pq===''): ?> data-tb-chat-live-people="1"<?php endif; ?>><?=tb_chat_people_rows($chatEntries,$unreadBySender,$orphanUnread,$peer,$chatPage)?></div>
            <?php if(!$chatEntries): ?><div class="small muted"><?=$pq!==''?'No people match the search.':'Nobody to talk to yet.'?></div><?php endif; ?>
            <?=tb_crud_pagination(['ariaLabel'=>'People list pages','page'=>$peopleList['page'],'pages'=>$peopleList['pages'],'url'=>$peopleUrl])?>
        </div></div>
        <div class="col-lg-8 tb-chat-thread"><div class="card p-3">
            <div class="tb-chat-head d-flex align-items-center gap-2"><a class="btn btn-sm btn-outline-secondary tb-chat-back" href="?page=<?=$chatPage?>" aria-label="Back to the people list" title="Back to the people list">&larr;</a><h2 class="h5"><?=h($peer!==null?'Conversation with '.$peer['display_name']:($peerId===0?'Deleted user':'No conversation selected'))?></h2><?php if (is_admin() && !$peerUnresolved): ?><form method="post" id="tb-chat-bulk-delete" class="ms-auto" onsubmit="return confirm('Delete the selected messages permanently?')"><?=csrf_field()?><input type="hidden" name="action" value="delete_messages"><input type="hidden" name="u" value="<?=$peerId?>"><button class="btn btn-sm btn-outline-danger" title="Delete the selected messages">Delete selected</button></form><form method="post" onsubmit="return confirm('Delete this whole conversation permanently?')"><?=csrf_field()?><input type="hidden" name="action" value="delete_conversation"><input type="hidden" name="u" value="<?=$peerId?>"><button class="btn btn-sm btn-outline-danger" title="Delete the whole conversation">Delete conversation</button></form><?php endif; ?></div>
            <div class="tb-chat-scroll" data-tb-chat-scroll data-tb-more="<?=h('?page=messages_more&u='.$peerId.($oldestId!==null?'&before='.(int)$oldestId:''))?>" data-tb-has-more="<?=$hasMore?'1':'0'?>" data-tb-after="<?=$newestId?>">
            <?php foreach ($thread as $m): $mine=$m['sender_id']!==null&&(int)$m['sender_id']===$viewerId; echo tb_message_bubble($m,$mine,$threadAttachments[(int)$m['id']]??[],is_admin(),$pdo); endforeach; if(!$thread): ?><div class="text-center muted small py-4"><?=$peerUnresolved?'No conversation selected - pick a person on the left.':'No messages here yet - say hi below.'?></div><?php endif; ?>
            </div>
            <?php if ($viewAs!==null): ?><div class="small muted mt-2">Viewing as <?=h($viewAs['display_name'])?> - sending is disabled; the delete controls above still work on this conversation.</div>
            <?php elseif ($peerUnresolved): ?><div class="small muted mt-2">No conversation selected - pick a person on the list.</div>
            <?php elseif ($tbComposerPeer>0): ?><form method="post" class="tb-chat-composer mt-2" enctype="multipart/form-data" data-tb-chat-send><?=csrf_field()?><!-- #87: the recipient is the rendered conversation's peer (the braces binding above) --><input type="hidden" name="action" value="send_message"><input type="hidden" name="recipient_id" value="<?=$tbComposerPeer?>"><input type="hidden" name="send_token" value="<?=h(tb_message_send_token())?>"><div class="input-group"><button class="btn btn-outline-secondary tb-chat-attach" type="button" aria-label="Attach a file" title="Attach a file">&#128206;</button><input type="file" class="d-none" name="attachment" aria-label="Attachment file" data-tb-chat-file><textarea class="form-control" id="message-body" name="body" rows="2" placeholder="Write a message..." aria-label="Message" data-tb-chat-body autofocus></textarea><button class="btn btn-primary" type="submit">Send</button></div><div class="small muted mt-1 d-none" data-tb-chat-file-name></div><div class="small muted mt-1">Enter sends &middot; Shift+Enter or Ctrl+Enter adds a new line &middot; max <?=round($config['max_upload_bytes']/1024/1024)?> MB per attachment. Plain text by sniffed content with the extension as tie-break (#82): a .txt naming HTML tokens uploads as text/plain; a real .html/.htm stays refused.</div></form>
            <?php else: ?><div class="small muted mt-2">This account was deleted - the conversation stays readable, but new messages cannot be delivered.</div><?php endif; ?>
        </div></div></div>
    <script>
    (function(){
        var root=document.querySelector('[data-tb-chat]');
        if(!root) return;
        // Pin the chat to the exact viewport space under the page header (1):
        // the composer always sits at the bottom of the first screen, on
        // desktop and on the wrapped mobile header alike.
        var size=function(){
            var h=window.innerHeight-root.getBoundingClientRect().top-14;
            root.style.height=Math.max(h,320)+'px';
        };
        size();
        window.addEventListener('resize',size);
        var scroll=root.querySelector('[data-tb-chat-scroll]');
        if(scroll){
            // Open at the bottom - the newest page of the conversation (2).
            scroll.scrollTop=scroll.scrollHeight;
            var moreUrl=scroll.getAttribute('data-tb-more')||'';
            var hasMore=scroll.getAttribute('data-tb-has-more')==='1';
            var cursor=null,m=moreUrl.match(/before=(\d+)/);
            if(m) cursor=parseInt(m[1],10);
            var busy=false;
            // Infinity scroll (3): near the top, pull the next older page and
            // prepend it while keeping the viewport on the same messages.
            var loadOlder=function(){
                if(busy||!hasMore||cursor===null) return;
                busy=true;
                fetch(moreUrl,{credentials:'same-origin',headers:{'Accept':'application/json'}})
                    .then(function(r){return r.ok?r.json():null;})
                    .then(function(d){
                        if(d&&typeof d.html==='string'&&d.html!==''){
                            var before=scroll.scrollHeight;
                            scroll.insertAdjacentHTML('afterbegin',d.html);
                            scroll.scrollTop=scroll.scrollHeight-before;
                            if(d.hasMore&&d.oldestId){
                                cursor=parseInt(d.oldestId,10);
                                moreUrl=moreUrl.replace(/before=\d+/,'before='+cursor);
                            } else {
                                hasMore=false;
                            }
                        } else {
                            hasMore=false;
                        }
                    })
                    .catch(function(){})
                    .then(function(){busy=false;fill();});
            };
            // A short conversation never overflows, so no scroll-up could
            // ever reach the older pages: keep pulling one page after
            // another until the thread scrolls or history is exhausted.
            var fill=function(){
                if(hasMore&&scroll.scrollHeight<=scroll.clientHeight) loadOlder();
            };
            scroll.addEventListener('scroll',function(){
                if(scroll.scrollTop<40) loadOlder();
            });
            fill();
        }
        var attach=root.querySelector('.tb-chat-attach');
        var file=root.querySelector('[data-tb-chat-file]');
        var fileName=root.querySelector('[data-tb-chat-file-name]');
        if(attach&&file){
            // The paperclip button (6) drives the real file input.
            attach.addEventListener('click',function(){file.click();});
            file.addEventListener('change',function(){
                if(!fileName) return;
                if(file.files&&file.files.length){
                    fileName.textContent='Attached: '+file.files[0].name;
                    fileName.classList.remove('d-none');
                } else {
                    fileName.textContent='';
                    fileName.classList.add('d-none');
                }
            });
        }
        var form=root.querySelector('[data-tb-chat-send]');
        var body=root.querySelector('[data-tb-chat-body]');
        if(form&&body){
            // Enter sends (5); Shift+Enter and Ctrl+Enter fall through and
            // let the textarea add the newline itself.
            body.addEventListener('keydown',function(e){
                if(e.key==='Enter'&&!e.shiftKey&&!e.ctrlKey&&!e.metaKey){
                    e.preventDefault();
                    var hasFile=file&&file.files&&file.files.length>0;
                    if(body.value.trim()===''&&!hasFile) return;
                    if(typeof form.requestSubmit==='function'){form.requestSubmit();}
                    else{form.submit();}
                }
            });
        }
        // Live updates (#114): a poll on the messages_live feed appends the
        // bubbles that arrived for the open conversation, swaps the people
        // rows (unread badges, activity indicators, highlight) for a fresh
        // full-load picture and keeps the page badge in sync - without ever
        // touching the composer draft. Same cadence and hidden-tab rules as
        // the shared list refresh (#51); a bubble only scrolls the thread
        // when the reader already sits at the bottom, so reading history is
        // never yanked away.
        var liveUrl=root.getAttribute('data-tb-chat-live-url')||'';
            // #195: the poll carries the page's explicit-open flag - only an
            // explicitly opened conversation (?u= pick) consumes its new bubbles;
            // the auto-selected preview thread stays unread until the person is
            // clicked, exactly what the server-side page mark does.
            var explicitFlag=root.getAttribute('data-tb-chat-explicit')==='1'?'1':'0';
        if(liveUrl){
            var lastId=parseInt(scroll?scroll.getAttribute('data-tb-after')||'0':'0',10);
            if(!(lastId>=0)) lastId=0;
            var liveBusy=false;
            // #118: the relative sending time of every bubble is refreshed in
            // place from its epoch - the suffix grammar is deterministic, the
            // absolute datetime (timezone + format) stays exactly as rendered.
            var agoSuffix=function(ts,nowSec){
                var s=nowSec-ts;
                if(!(ts>0)||s<0) return null;
                if(s<60) return 'just now';
                var unit=function(n,w){return n+' '+w+(n===1?'':'s')+' ago';};
                var minutes=Math.floor(s/60);
                if(minutes<60) return unit(minutes,'minute');
                var hours=Math.floor(s/3600);
                if(hours<24) return unit(hours,'hour');
                var days=Math.floor(s/86400);
                if(days<7) return unit(days,'day');
                if(days<30) return unit(Math.floor(days/7),'week');
                if(days<365) return unit(Math.floor(days/30),'month');
                return unit(Math.floor(days/365),'year');
            };
            var refreshAgo=function(){
                var nowSec=Math.floor(Date.now()/1000);
                var els=root.querySelectorAll('[data-tb-ago-sfx]');
                for(var i=0;i<els.length;i++){
                    var ts=parseInt(els[i].getAttribute('data-tb-ago-ts'),10);
                    var sfx=agoSuffix(ts,nowSec);
                    // #125: the parentheses are the PHP markup's own - the span
                    // renders inside them - so the refreshed suffix must carry
                    // exactly the bare grammar, never a second pair.
                    if(sfx!==null) els[i].textContent=sfx;
                }
            };
            refreshAgo();
            var poll=function(){
                if(liveBusy||document.hidden||(window.tbPollIdle&&window.tbPollIdle())) return;
                refreshAgo();
                liveBusy=true;
                fetch(liveUrl+'&after='+lastId+'&explicit='+explicitFlag,(window.tbWithInputAge||function(i){return i;})({credentials:'same-origin',headers:{'Accept':'application/json'}}))
                    .then(function(r){return r.ok?r.json():null;})
                    .then(function(d){
                        if(!d) return;
                        if(d.html&&scroll){
                            var nearBottom=scroll.scrollHeight-scroll.scrollTop-scroll.clientHeight<60;
                            scroll.insertAdjacentHTML('beforeend',d.html);
                            if(nearBottom) scroll.scrollTop=scroll.scrollHeight;
                        }
                        if(typeof d.lastId==='number'&&d.lastId>lastId) lastId=d.lastId;
                        if(typeof d.newCount==='number'){
                            var badge=document.querySelector('[data-tb-chat-newcount]');
                            if(badge) badge.textContent=d.newCount+' new message'+(d.newCount===1?'':'s');
                        }
                        if(typeof d.peopleHtml==='string'&&d.peopleHtml!==''){
                            var rowsEl=document.querySelector('[data-tb-chat-live-people]');
                            if(rowsEl&&rowsEl.innerHTML!==d.peopleHtml) rowsEl.innerHTML=d.peopleHtml;
                        }
                        if(typeof d.seenUpTo==='number'&&d.seenUpTo>0){
                            // #118: the peer read the thread - my Sent labels
                            // flip to Seen without a reload.
                            var statuses=root.querySelectorAll('[data-tb-msg-status]');
                            for(var i=0;i<statuses.length;i++){
                                var b=statuses[i].closest('[data-tb-msg-id]');
                                if(b&&parseInt(b.getAttribute('data-tb-msg-id'),10)<=d.seenUpTo) statuses[i].textContent='Seen';
                            }
                        }
                    })
                    .catch(function(){})
                    .then(function(){liveBusy=false;});
            };
            <?php if (tb_poll_ms() > 0): ?>setInterval(poll,<?=tb_poll_ms()?>);
            document.addEventListener('visibilitychange',function(){if(!document.hidden)poll();});
            document.addEventListener('tb-poll-wake',poll);<?php endif; ?>
            // #242: the thread the picker chose for the visitor is ON SCREEN, so
            // the visitor is reading it - its unread flags clear themselves a
            // couple of seconds after the page shows it, no click on the
            // person's name needed (the flags stay long enough to say "you are
            // reading new messages", which is the point of them). The #195
            // protection keeps its point everywhere else: only this auto-selected
            // thread is consumed - an explicitly opened one (?u=) marked itself
            // on the server before this script ran, and the live feed above keeps
            // NOT consuming bubbles that arrive mid-session for it (explicit=0).
            // A tab still loading in the background is not "reading": the mark
            // waits there until the tab is visible, and then goes once.
            if(root.getAttribute('data-tb-chat-autoselect')==='1'){
                var markSeen=function(){
                    var tokenField=document.querySelector('form input[name="csrf"]');
                    if(!tokenField) return;
                    var fd=new FormData();
                    fd.append('action','chat_mark_seen');
                    fd.append('csrf',tokenField.value);
                    fd.append('u',String((liveUrl.match(/[?&]u=(-?\d+)/)||[,'-1'])[1]));
                    fetch(window.location.pathname+'?page=messages',{method:'POST',credentials:'same-origin',body:fd,headers:{'Accept':'application/json'}})
                        .then(function(r){return r.ok?r.json():null;})
                        .then(function(d){
                            if(!d||!d.ok) return;
                            var navBadge=document.querySelector('.navbar a[href*="page=messages"] .badge[title="New messages"]');
                            if(navBadge){
                                if(d.newCount>0) navBadge.textContent=String(d.newCount);
                                else navBadge.remove();
                            }
                            poll();
                        })
                        .catch(function(){});
                };
                setTimeout(function(){
                    if(!document.hidden) markSeen();
                    else{
                        var onVisible=function(){if(!document.hidden){document.removeEventListener('visibilitychange',onVisible);markSeen();}};
                        document.addEventListener('visibilitychange',onVisible);
                    }
                },2000);
            }
        }
    })();
    </script>
    <?php render_footer(); exit;
}

// ---- Org chart (#171) -------------------------------------------------------
// The read-only Superior-based tree of users: every account whose
// superior_id is NULL hangs as a root, stored reports nest under their
// superior, one tree per root. The route sits behind the shared sign-in
// guard above - signed-out visitors get the standard sign-in redirect -
// and the whole body renders through the one #171 helper, so the node
// shape (the assignee-checkbox name plus the live activity dot, the #106
// logged-out indicator replacing it on a signed-out account), the
// admin-only user-page links, the display_name ordering and the
// empty-state line all speak exactly what the tests pin. No new tables, no
// migration: the #12 hierarchy line already holds the data.
// #209: the blocked toggle - default off never draws a blocked account
// (neither root nor leaf, the walk skips the row), ?blocked=1 draws them
// again in their stored position, each carrying the users-list Blocked
// badge. Render-level only: the flag rides the GET query, holds no write
// path, and no user-data write exists anywhere on the page.
if ($page === 'org') {
    $tbShowBlocked = (string)($_GET['blocked'] ?? '') === '1'; // #209: the render-level toggle
    render_header('Org chart', $config, $error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Org chart</h1><div class="muted">Who reports to whom - one tree per top-level account, live activity on every node.</div></div><a class="btn btn-outline-secondary btn-sm text-nowrap" href="?page=org<?= $tbShowBlocked ? '' : '&amp;blocked=1' ?>" title="<?= $tbShowBlocked ? 'Hide blocked accounts from the chart' : 'Show the blocked accounts in the chart too' ?>"><?= $tbShowBlocked ? 'Hide blocked users' : 'Show blocked users' ?></a></div>
    <div class="card p-4"><h2 class="h5">Trees</h2><?=tb_org_chart_html($pdo, is_admin(), $tbShowBlocked)?></div>
    <?php render_footer(); exit;
}

// ---- Notifications (#58, per-item seen #73, page-open clear #79) ----------
// One stream per user: the board drops a notification into it whenever a
// task-history event hits a task the user is assigned to (minus their own
// edits). Opening the stream marks everything seen (#79): the red flag
// disappears until new unseen ones arrive; every row still links through
// ?page=notification_seen&id=... so a single click marks exactly that row
// seen on the way to its task, and the Mark-all-as-seen button clears the
// whole stream in one POST.
if ($page === 'notifications') {
    // The #57-E rebuild runs the notification stream through the shared CRUD
    // engine (src/crud.php): the rows render exactly what the hand-built
    // stream rendered, and the page gains the search/pagination mechanics of
    // the other lists - the hand-rolled LIMIT 200 cap becomes real pagination.
    // The newest-first order stays the fixed default of the engine's sort
    // allowlist (a crafted ?sort= falls back to it), and the generated links
    // (search form, clear, pagination) carry the canonical page name, so
    // bookmarks survive.
    $listPage = 'notifications';
    $me=(int)user()['id'];
    $newCount=tb_unseen_notification_count($pdo,$me);
    // #100: the switch that shows or hides the red navbar badge for this
    // user. Rendered next to the stream counter; the POST flips the
    // per-user preference and lands back on this page.
    $flagOn=tb_notification_flag_enabled($pdo,$me);
    $nConds=['n.user_id=?']; $nParams=[$me];
    $nq = trim((string)($_GET['q'] ?? ''));
    if ($nq !== '') {
        // The same |, %, _ escaping the task search uses, so a search for a
        // literal % or _ cannot turn into a wildcard scan.
        $term = str_replace(['|','%','_'],['||','|%','|_'],$nq);
        $nConds[] = "(t.title LIKE ? ESCAPE '|' OR n.event LIKE ? ESCAPE '|')";
        $nParams[] = '%'.$term.'%'; $nParams[] = '%'.$term.'%';
    }
    $notifList=tb_crud_list([
        'pdo'=>$pdo,
        'table'=>'notifications n JOIN tasks t ON t.id=n.task_id',
        'select'=>'n.id,n.task_id,n.event,n.created_at,n.is_seen,t.title task_title',
        'where'=>$nConds,
        'params'=>$nParams,
        'sortColumns'=>['newest'=>'n.id {dir}'],
        'defaultSort'=>'newest',
        'defaultDir'=>'desc',
    ]);
    $items=$notifList['rows'];
    $notifUrl=tb_crud_url_builder($listPage,['q']);
    // Opening the page marks everything seen (#79 point 2): the red navbar
    // flag disappears on this very load and stays gone until new unseen
    // notifications arrive. Reading one by one still works - the per-item
    // click-through (#73) marks its row seen on the way to the task, and the
    // Mark-all-as-seen button is the bulk shortcut in one POST.
    $pdo->prepare('UPDATE notifications SET is_seen=1 WHERE user_id=? AND is_seen=0')->execute([$me]);
    render_header('Notifications',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Notifications</h1><div class="muted">Everything that happened on the tasks you are assigned to. Opening this page marks everything seen - the red flag disappears until new ones arrive; clicking a single one opens the task it came from, and the button clears them all in one click.</div></div><div class="d-flex gap-2 align-items-center"><form method="post" class="d-inline-flex align-items-center gap-1" title="Shows or hides the red notification counter in the top menu"><?=csrf_field()?><input type="hidden" name="action" value="toggle_notification_flag"><div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" role="switch" id="notification-flag-toggle" aria-label="Red flag in the top menu"<?=$flagOn?' checked':''?> onchange="this.form.requestSubmit?this.form.requestSubmit():this.form.submit()"><label class="form-check-label small muted" for="notification-flag-toggle">Red flag in the top menu</label></div><noscript><button class="btn btn-sm btn-outline-secondary">Apply</button></noscript></form><span class="badge text-bg-danger fs-6"><?=$newCount?> new notification<?=$newCount===1?'':'s'?></span><?php if($newCount): ?><form method="post" class="d-inline"><?=csrf_field()?><input type="hidden" name="action" value="mark_all_seen"><button class="btn btn-outline-primary btn-sm" title="Mark every notification as seen">Mark all as seen</button></form><?php endif; ?></div></div>
    <form method="get" class="d-flex gap-2 mb-3"><input type="hidden" name="page" value="<?=$listPage?>"><input class="form-control" type="search" name="q" value="<?=h($nq)?>" placeholder="Search task and event..." aria-label="Search notifications"><button class="btn btn-outline-secondary">Search</button><?php if($nq!==''): ?><a class="btn btn-link" href="<?=h($notifUrl())?>&amp;clear_search=1">Clear</a><?php endif; ?></form>
    <div class="card p-4"><h2 class="h5">Stream</h2><?php foreach($items as $n): ?><div class="border-bottom py-2<?=$n['is_seen']?'':' fw-semibold'?>"><div><a class="fw-semibold text-decoration-none" href="?page=notification_seen&id=<?=$n['id']?>">#<?=$n['task_id']?> · <?=h($n['task_title'])?></a> <strong><?=h($n['event'])?></strong> <span class="small muted"><?=h(tb_ago($n['created_at']))?></span><?php if(!$n['is_seen']): ?> <span class="badge text-bg-danger">new</span><?php endif; ?></div></div><?php endforeach; if(!$items): ?><div class="small muted"><?=$nq!==''?'No notifications match the search.':'No notifications yet. Assign yourself to a task and follow its history.'?></div><?php endif; ?></div>
    <?=tb_crud_pagination(['ariaLabel'=>'Notification list pages','page'=>$notifList['page'],'pages'=>$notifList['pages'],'url'=>$notifUrl])?>
    <?php render_footer(); exit;
}

// ---- Activity log (#185) -------------------------------------------------------------------
// One page for the request-level activity the board logs: every authenticated
// request landed as one activities row (method, URL, redacted POST payload),
// and this page lists it newest first with real pagination. A user sees their
// own log; an administrator can open any user's with ?user=N - that is the
// link the Users page's "Latest activity" column builds. A forged or foreign
// ?user= from a non-admin is ignored, not honoured: the page falls back to
// the signed-in user's own log, so no row of another user ever renders there.
// #234 adds the multiselect the administrator asked for in the page's top:
// the fixed "whose log" line becomes a users multiselect (?users[]=ID,
// repeatable) that shows one, several or every account's requests at once.
// The control renders for administrators only and its selection is honoured
// for administrators only - a non-admin keeps the byte-identical own-log page
// and any forged users[] falls back to it exactly like a forged ?user=. The
// ids go through filter_values() + filter_split(), so every id reaches the
// query as a bound parameter and junk ids are dropped silently; a selection
// of none-known users falls back to the own log, and an empty selection means
// "my own activity" - the pre-#234 default, unchanged. The legacy ?user=N
// deep link keeps working and the users[] selection wins over it when both
// arrive, since users[] is what the new control itself submits.
if ($page === 'activity') {
    $me=(int)user()['id'];
    $logUserId=$me;
    $logUserName=user()['display_name'];
    // #234: the administrator's multiselect - every account as an option and
    // the picked ?users[]= ids resolved to real users for the IN (...) query.
    $activityAllUsers=[];
    $activityPicked=[];
    if (is_admin()) {
        foreach ($pdo->query('SELECT id,display_name FROM users ORDER BY display_name, id') as $au) {
            $activityAllUsers[]=['id'=>(int)$au['id'],'name'=>(string)$au['display_name']];
        }
        $activityAsked=filter_split(filter_values('users'), [])['ids'];
        if ($activityAsked) {
            $s=$pdo->prepare('SELECT id,display_name FROM users WHERE id IN ('.tb_in_placeholders(count($activityAsked)).') ORDER BY display_name, id');
            $s->execute($activityAsked);
            foreach ($s->fetchAll() as $au) $activityPicked[]=['id'=>(int)$au['id'],'name'=>(string)$au['display_name']];
        }
    }
    if (!$activityPicked) {
        if (is_admin()) {
            $requested=(int)($_GET['user'] ?? 0);
            if ($requested > 0 && $requested !== $me) {
                $s=$pdo->prepare('SELECT id,display_name FROM users WHERE id=?'); $s->execute([$requested]);
                $found=$s->fetch();
                if ($found) { $logUserId=(int)$found['id']; $logUserName=$found['display_name']; }
            }
        }
    }
    if ($activityPicked) {
        $activityIds=array_column($activityPicked,'id');
        $activityWhere='a.user_id IN ('.tb_in_placeholders(count($activityIds)).')';
        $activityParams=$activityIds;
        $activityNames=array_column($activityPicked,'name');
        $activityLabel=count($activityNames)>6
            ? implode(', ', array_slice($activityNames,0,6)).' and '.(count($activityNames)-6).' more'
            : (count($activityNames)>1 ? implode(', ', array_slice($activityNames,0,-1)).' and '.end($activityNames) : (string)$activityNames[0]);
    } else {
        $activityWhere='a.user_id=?';
        $activityParams=[$logUserId];
    }
    // The multiselect shows the selection that is actually rendered: the
    // picked users[] ids when they drove the query, else the single user the
    // page is on (the own log by default, the ?user=N account on a deep link).
    $activitySelected=$activityPicked ? array_column($activityPicked,'id') : [$logUserId];
    $activityList=tb_crud_list([
        'pdo'=>$pdo,
        'table'=>'activities a LEFT JOIN users u ON u.id=a.user_id',
        'select'=>'a.id,a.user_id,a.method,a.url,a.posted,a.created_at,u.display_name actor',
        'where'=>[$activityWhere],
        'params'=>$activityParams,
        'sortColumns'=>['newest'=>'a.id {dir}'],
        'defaultSort'=>'newest',
        'defaultDir'=>'desc',
    ]);
    $activityRows=$activityList['rows'];
    $activityUrl=tb_crud_url_builder('activity',['user','users']);
    render_header('Activity',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Activity</h1><div class="muted"><?php if($activityPicked): ?><?=$activityList['total']?> logged request<?=$activityList['total']===1?'':'s'?> of <?=h($activityLabel)?> - every page these accounts opened and every form they sent, newest first. The stored forms never carry passwords or tokens.<?php else: ?><?=$activityList['total']?> logged request<?=$activityList['total']===1?'':'s'?> of <?=h($logUserName)?><?=$logUserId===$me?'':' (viewed as an administrator)'?> - every page this account opened and every form it sent, newest first. The stored forms never carry passwords or tokens.<?php endif; ?></div></div><a class="btn btn-outline-secondary" href="?">Back to the board</a></div>
    <?php if (is_admin()): // #234: the user multiselect replaces the fixed "whose log" display ?>
    <div class="card p-4 mb-4" id="activity-user-filter"><h2 class="h5 mb-3">Whose activity</h2><form method="get" class="row g-2 align-items-end"><input type="hidden" name="page" value="activity"><div class="col-md-6"><label class="form-label small muted mb-1" for="filter-activity-users">Users <?=tb_help('Hold Ctrl/Cmd to pick several people and press Filter; an empty selection shows your own activity. The selection rides the pagination links, and junk ids in the URL are dropped.')?></label><select class="form-select" id="filter-activity-users" name="users[]" multiple size="<?=max(3,min(8,count($activityAllUsers)))?>"><?php foreach($activityAllUsers as $au): ?><option value="<?=$au['id']?>"<?=in_array($au['id'],$activitySelected,true)?' selected':''?>><?=h($au['name'])?></option><?php endforeach; ?></select></div><div class="col-md-3 d-grid"><button class="btn btn-outline-primary">Filter</button></div><div class="col-md-auto d-grid"><?php if($activityPicked||$logUserId!==$me): ?><a class="btn btn-outline-danger" href="?page=activity">Show only mine</a><?php endif; ?></div></form></div>
    <?php endif; ?>
    <div class="card p-4"><h2 class="h5 mb-3">Requests</h2><?php foreach($activityRows as $a): ?><div class="border-bottom py-2"><div class="d-flex justify-content-between align-items-start gap-2"><span class="badge text-bg-secondary"><?=h($a['method'])?></span><div class="flex-grow-1"><div class="small text-break"><?=h((string)$a['url'])?></div><?php $posted=(string)($a['posted'] ?? ''); if($posted!==''): ?><div class="small muted text-break"><?=h($posted)?></div><?php endif; ?></div><span class="small muted text-nowrap"><?=h(tb_ago($a['created_at']))?></span></div></div><?php endforeach; if(!$activityRows): ?><div class="small muted">No activity logged yet for this account.</div><?php endif; ?></div>
    <?=tb_crud_pagination(['ariaLabel'=>'Activity list pages','page'=>$activityList['page'],'pages'=>$activityList['pages'],'url'=>$activityUrl])?>
    <?php tb_multiselect_count_assets(); // #134: live selected count on the activity users filter ?>
    <?php render_footer(); exit;
}

// ---- Notification seen (#73) ---------------------------------------------------------------
// The click-through of a notification: ?page=notification_seen&id=N marks
// exactly that one notification seen for the signed-in user and redirects to
// the task it came from, so the badge decreases per opened item instead of
// clearing in bulk when the stream page opens. The id is scoped to its owner -
// a forged, foreign or already-cascaded-away id simply lands back on the
// stream without touching any row.
if ($page==='notification_seen') {
    $me=(int)user()['id'];
    $id=(int)($_GET['id'] ?? 0);
    $q=$pdo->prepare('SELECT task_id FROM notifications WHERE id=? AND user_id=?');
    $q->execute([$id,$me]);
    $row=$q->fetch();
    if ($row) {
        $pdo->prepare('UPDATE notifications SET is_seen=1 WHERE id=? AND user_id=?')->execute([$id,$me]);
        redirect('?page=task&id='.(int)$row['task_id']);
    }
    redirect('?page=notifications');
}

// ---- Change details, full audit (#54) ---------------------------------------
// One history entry rendered as a full audit record: what changed, the
// from/to values for field changes, who made it and when. Every history row
// on the task page links here.
if ($page==='task_history') {
    // #142: the per-ticket history list (?page=task_history&task=N) - the full
    // inline list left the task page (the task card keeps only the last entry
    // plus this page's View history button), so the audit trail gets a page of
    // its own. Newest first, paginated through the shared #142 window (latest
    // page by default, junk ?p clamps), every entry keeps linking into the
    // existing per-entry audit route below (?page=task_history&id=N, unchanged).
    $tbHistTask=(int)($_GET['task'] ?? 0);
    if ($tbHistTask>0) {
        $s=$pdo->prepare('SELECT t.*,s.name status_name FROM tasks t JOIN statuses s ON s.id=t.status_id WHERE t.id=?'); $s->execute([$tbHistTask]); $tbHistT=$s->fetch();
        if(!$tbHistT){ http_response_code(404); exit('Task not found.'); }
        $s=$pdo->prepare('SELECT COUNT(*) FROM task_history WHERE task_id=?'); $s->execute([$tbHistTask]); $tbHistTotal=(int)$s->fetchColumn();
        $tbHistWin=tb_paged_window($tbHistTotal,20,isset($_GET['p'])?(int)$_GET['p']:null,false);
        $s=$pdo->prepare('SELECT h.*,u.display_name,u.last_seen_at,u.logged_out FROM task_history h LEFT JOIN users u ON u.id=h.user_id WHERE h.task_id=? ORDER BY h.created_at DESC, h.id DESC LIMIT ' . (int)$tbHistWin['limit'] . ' OFFSET ' . (int)$tbHistWin['offset']); $s->execute([$tbHistTask]); $tbHistRows=$s->fetchAll();
        render_header('History',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">History</h1><div class="muted">Audit trail of <a class="fw-semibold text-decoration-none" href="?page=task&id=<?=$tbHistT['id']?>">#<?=$tbHistT['id']?> · <?=h($tbHistT['title'])?></a></div></div><a class="btn btn-outline-secondary" href="?page=task&id=<?=$tbHistT['id']?>">Back to the task</a></div>
    <div class="card p-4 mb-4"><?php if(!$tbHistRows): ?><div class="small muted">No history yet.</div><?php endif; foreach($tbHistRows as $r): ?><div class="border-bottom py-2"><strong><?=h($r['event'])?></strong> <span class="small muted">by <?=tb_user_with_activity($r)?> · <?=h(tb_ago($r['created_at']))?></span> <a class="small text-decoration-none" href="?page=task_history&id=<?=$r['id']?>" title="Full audit of this entry">details</a><?php if($r['details']): ?><div class="small"><?=h(tb_excerpt((string)$r['details'], 100))?></div><?php endif; ?><?php if($r['field']): ?><div class="small muted">Field &quot;<?=h((string)$r['field']) ?>&quot;: from &quot;<?=h(tb_excerpt((string)($r['old_value'] ?? '—'), 100)) ?>&quot; to &quot;<?=h(tb_excerpt((string)($r['new_value'] ?? '—'), 100)) ?>&quot;</div><?php endif; ?></div><?php endforeach; ?>
    <?=tb_crud_pagination(['ariaLabel'=>'History pages','page'=>$tbHistWin['page'],'pages'=>$tbHistWin['pages'],'url'=>function($x) use ($tbHistTask){ return '?page=task_history&task='.(int)$tbHistTask.'&p='.(int)$x['p']; }])?>
    </div>
    <?php render_footer(); exit;
    }
    $id=(int)($_GET['id'] ?? 0);
    $s=$pdo->prepare('SELECT h.*, u.display_name actor, u.last_seen_at actor_last_seen, u.logged_out actor_logged_out, t.title task_title FROM task_history h LEFT JOIN users u ON u.id=h.user_id JOIN tasks t ON t.id=h.task_id WHERE h.id=?'); $s->execute([$id]); $entry=$s->fetch();
    if(!$entry){ http_response_code(404); exit('History entry not found.'); }
    render_header('Change details',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Change details</h1><div class="muted">On task <a class="fw-semibold text-decoration-none" href="?page=task&id=<?=$entry['task_id']?>">#<?=$entry['task_id']?> · <?=h($entry['task_title'])?></a></div></div><a class="btn btn-outline-secondary" href="?page=task&id=<?=$entry['task_id']?>">Back to the task</a></div>
    <div class="card p-4 mb-4"><h2 class="h5"><?=h($entry['event'])?></h2><div class="small muted mb-2">by <?=tb_user_with_activity(['display_name'=>$entry['actor'],'last_seen_at'=>$entry['actor_last_seen']??null])?> · <?=h(tb_ago($entry['created_at']))?></div><?php if($entry['details']): ?><div class="prewrap"><?=h($entry['details'])?></div><?php endif; ?><?php if($entry['field']): ?><table class="table table-bordered align-middle mt-3 mb-0"><tbody><tr><th class="w-25" scope="row">Field</th><td class="fw-semibold"><?=h((string)$entry['field'])?></td></tr><tr><th scope="row">From</th><td><div class="prewrap"><?=h((string)($entry['old_value'] ?? '—'))?></div></td></tr><tr><th scope="row">To</th><td><div class="prewrap"><?=h((string)($entry['new_value'] ?? '—'))?></div></td></tr></tbody></table><?php endif; ?><?php if($entry['event']==='Comment added'): ?><a class="small text-decoration-none" href="?page=task&id=<?=$entry['task_id']?>#comments">Open the comment on the task page</a><?php endif; ?><?php if($entry['event']==='Task updated' && !$entry['field']):
    // #54 v2 feedback: the generic save entry lists the changed fields of
    // exactly this save in one From/To table - the field rows of the save sit
    // directly after it in the write order, up to the next event-level row.
    $g=$pdo->prepare('SELECT * FROM task_history WHERE task_id=? AND field IS NOT NULL AND id>? AND id<(SELECT COALESCE(MIN(id),1000000000) FROM task_history WHERE task_id=? AND field IS NULL AND id>?) ORDER BY id');
    $g->execute([(int)$entry['task_id'],(int)$entry['id'],(int)$entry['task_id'],(int)$entry['id']]);
    $groupChanges=$g->fetchAll();
    if($groupChanges): ?>
<table class="table table-bordered align-middle mt-3 mb-0"><thead><tr><th scope="col">Changed</th><th scope="col">From</th><th scope="col">To</th></tr></thead><tbody><?php foreach($groupChanges as $c): ?><tr><th scope="row" class="fw-semibold"><a class="text-decoration-none" href="?page=task_history&id=<?=$c['id']?>"><?=h((string)$c['details'])?></a></th><td><div class="prewrap"><?=h((string)($c['old_value'] ?? '—'))?></div></td><td><div class="prewrap"><?=h((string)($c['new_value'] ?? '—'))?></div></td></tr><?php endforeach; ?></tbody></table>
    <?php endif; endif; ?></div>
    <?php render_footer(); exit;
}

// ---- End task archive ---------------------------------------------------------------------

// ---- Administration hub (#42) --------------------------------------------------------------
// The old single Administration page held the users table, the status editor,
// the maintenance button and the activity periods link all at once. #42 splits
// it: Users (?page=users) became a page of its own, and this page stays as the
// compact hub that links to every administration area and keeps the uploads
// maintenance action. #201: the Task statuses page is retired - statuses are
// edited on their status edit pages and ordered on the workflow editor's
// kanban statuses table, so the hub carries no statuses card anymore.
// #211: the hub is a pointer-card redundancy now that every administration
// area has its own Administration menu entry - the Users, Ticket types,
// Activity status periods, Software updates and Cron log cards each linked a
// page the dropdown already opens (the cards carried no form of their own, so
// their content is byte-for-byte the menu items' pages), and the three
// configuration cards (Activity log retention, Cron log retention, Cron
// token) moved to the Settings page where the other board-wide administrator
// settings live. The hub keeps the two cards that are hub-only: Assign queue
// and Maintenance. Nothing is orphaned - the Administration dropdown menu
// (users, ticket_types, activity_settings, cronlog, updates) and the navbar
// Settings link stay the entry points.
// The separated pages are admin-only and answer 403 to everyone else, like the
// other dedicated admin pages (?page=activity_settings, ?page=updates). A plain
// GET of ?page=admin by a non-admin keeps the pre-#42 behavior: the request
// falls through to the task list, which the access-control suite pins.
if (in_array($page, ['users', 'status_edit', 'ticket_types', 'ticket_type_edit'], true) && !is_admin()) {
    http_response_code(403);
    exit('Forbidden.');
}
if ($page==='admin' && is_admin()) {
    // Task #99 T10: the admin sees the assign-queue size - the tasks waiting
    // for a free worker right now (the T5 engine's holding area, served
    // oldest-first by the cron's process_queue step).
    $tbQueueSize = tb_assign_queue_size($pdo);
    render_header('Administration',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Administration</h1><div class="muted">Board maintenance - the assign queue and the uploads cleanup. <?php /* #211: the hub's pointer cards are gone - every administration area has its own Administration menu entry (Users, Ticket types, Activity periods, Cron log, Online time, Messenger accounts, Software updates) and the board-wide settings (Activity log retention, Cron log retention, Cron token) live on the Settings page. */ ?></div></div></div>
    <div class="row g-4">
        <div class="col-md-6"><div class="card p-4 h-100"><h2 class="h5">Assign queue</h2><p class="small muted mb-2">Tasks waiting for a free worker of their status pool. A task enters the queue when it ends up unassigned and nobody is under their max active tasks, and leaves it the moment a worker is free - served oldest-first after the scheduler reopen step on every cron call (?page=cronjob).</p><p class="mb-0"><span class="badge text-bg-primary fs-6"><?=$tbQueueSize?> task<?=$tbQueueSize===1?'':'s'?> queued</span></p></div></div>
    </div>
    <div class="card p-4 mt-4"><h2 class="h5">Maintenance</h2><p class="small muted mb-2">Scan the uploads folder and hard-delete the files that no attachment row references anymore — leftovers from tasks deleted earlier, failed uploads or stray files. Files that existing attachments still use are never touched.</p><form method="post" onsubmit="return confirm('Delete every orphaned file in the uploads folder now?')"><?=csrf_field()?><input type="hidden" name="action" value="cleanup_uploads"><button class="btn btn-outline-danger">Clean up orphaned attachment files</button></form></div>
    <?php render_footer(); exit;
}

// ---- Cron log view (#178, the reopened scope) ---------------------------------------------
// The read-only admin view over logs/cron.log: one row per scheduled
// ?page=cronjob call with the parsed timestamp, the endpoint and every job's
// result, newest first. Admin-gated like the save_cron_log_retention action
// the same ticket shipped (v66); the parser yields an empty list on a
// missing, empty or unreadable log, so the page renders its visible empty
// state and never breaks on the file it reads (AC8/AC9). No POST handler -
// the page mutates nothing.
if ($page === 'cronlog') {
    if (!is_admin()) { http_response_code(403); exit('Forbidden.'); }
    $cronEntries = tb_cron_log_entries();
    $cronRetentionDays = tb_cron_log_retention_days($pdo);
    render_header('Cron log',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Cron log</h1><div class="muted">One row per scheduled ?page=cronjob call - the timestamp, the endpoint and every job's result, newest first. Entries older than the retention setting are purged by the cron call itself; the setting lives on the <a href="?page=settings">Settings</a> page (currently <?=$cronRetentionDays === null ? 'keep forever' : 'keep ' . (int)$cronRetentionDays . ' day' . ($cronRetentionDays === 1 ? '' : 's')?>).</div></div><a class="btn btn-outline-secondary" href="?page=admin">Back to administration</a></div>
    <?php if (!$cronEntries): ?>
    <div class="card p-4 mb-4"><div class="alert alert-info mb-0">No cron log entries to show - the log (logs/cron.log) is empty, missing or unreadable. Entries land here after the first successful ?page=cronjob call; nothing is broken, the view just has nothing to render yet.</div></div>
    <?php else: ?>
    <div class="card p-4 mb-4"><p class="small muted mb-2"><?=count($cronEntries)?> call<?=count($cronEntries)===1?'':'s'?> in the log, newest first:</p><div class="table-responsive"><table class="table align-middle"><thead><tr><th style="width:11rem">Time</th><th style="width:10rem">Endpoint</th><th>Job results</th></tr></thead><tbody><?php foreach ($cronEntries as $ce): ?><tr><td class="text-nowrap"><?=h($ce['time'])?></td><td class="text-nowrap"><?=h($ce['endpoint'])?></td><td><ul class="mb-0 ps-3 small"><?php foreach ($ce['jobs'] as $cje): ?><li><?=h($cje)?></li><?php endforeach; ?></ul></td></tr><?php endforeach; ?></tbody></table></div></div>
    <?php endif; ?>
    <?php render_footer(); exit;
}

// ---- Users administration (#42, on the CRUD engine since #57) ---------------
// The admin user list, rebuilt on the shared CRUD list engine (src/crud.php):
// the count/page/fetch query, the URL builder, the sortable table skeleton,
// the pagination window and the realtime region come from the abstraction;
// only the user-specific parts stay here (the search/role conditions, the
// activity clock, the create form and the row cells). The admin's step 4
// parity proof is tests/E2E/CrudAbstractionTest.php: it pinned this page
// feature by feature against the old ?page=users contract. The generated
// links carry the canonical page name, so bookmarks and saved links survive.
// #204: the page no longer splits into a narrow create column (col-lg-5) and
// a narrow list column (col-lg-7) - the report: "the create form is on the
// left column the right hand side the user list is too small ... we need a
// similar layout and UI like the task list has where the actual list is in
// full-width". The create form is a full-width card above the list (its
// fields sit in one responsive row, the #51 realtime region and the create
// form ordering the suites pin stay untouched), and the search bar, the
// table and the pagination span the page width exactly like the task list.
if ($page === 'users' && is_admin()) {
    $usersPage = 'users';
    // The exact search and role filter of the v1 page: the search escapes
    // |, % and _ so a literal % cannot become a wildcard, and the role
    // filter is an allowlisted bound-parameter IN list.
    $conds=[]; $params=[];
    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') {
        $term = str_replace(['|','%','_'],['||','|%','|_'],$q);
        $conds[] = "(u.username LIKE ? ESCAPE '|' OR u.display_name LIKE ? ESCAPE '|')";
        $params[] = '%'.$term.'%'; $params[] = '%'.$term.'%';
    }
    $roleFilter=array_values(array_intersect(filter_values('role'),['admin','manager','user'])); // #188: the manager tier filters like the others
    if ($roleFilter) {
        $conds[] = 'u.role IN ('.tb_in_placeholders(count($roleFilter)).')';
        array_push($params, ...$roleFilter);
    }
    $list=tb_crud_list([
        'pdo'=>$pdo,
        'table'=>'users u',
        'select'=>"u.id,u.username,u.display_name,u.role,u.blocked,u.created_at,u.last_seen_at,u.logged_out,(SELECT sup.display_name FROM users sup WHERE sup.id=u.superior_id) superior_name,(SELECT a.method FROM activities a WHERE a.user_id=u.id ORDER BY a.id DESC LIMIT 1) latest_method,(SELECT a.url FROM activities a WHERE a.user_id=u.id ORDER BY a.id DESC LIMIT 1) latest_url,(SELECT a.created_at FROM activities a WHERE a.user_id=u.id ORDER BY a.id DESC LIMIT 1) latest_at",
        'where'=>$conds,
        'params'=>$params,
        'sortColumns'=>[
            'name'=>'u.display_name {dir}, u.id {dir}',
            'username'=>'u.username {dir}, u.id {dir}',
            'role'=>'u.role {dir}, u.display_name {dir}',
            'created'=>'u.created_at {dir}, u.id {dir}',
            'activity'=>'u.last_seen_at {dir}, u.id {dir}',
        ],
        'defaultSort'=>'name',
    ]);
    $users=$list['rows'];
    $usersUrl=tb_crud_url_builder($usersPage,['q','role']);
    // Online time column: today and the last 7 days of every listed user, one report query.
    $tbPs=tb_presence_settings($pdo);
    $tbPz=new DateTimeZone($tbPs['timezone']);
    $tbToday=tb_presence_day_of(time(),$tbPz);
    $tbPresenceRep=tb_presence_report($pdo, array_map(fn(array $r): int => (int)$r['id'], $users), tb_presence_add_days($tbToday,-6,$tbPz), $tbToday, $tbPs['mode']==='strict', $tbPs);
    $userColumns=[
        ['label'=>'Display name','sortKey'=>'name','sort'=>$list['sort'],'url'=>$usersUrl,'cell'=>fn(array $u): string => '<td class="fw-semibold">'.tb_user_with_activity($u).(!empty($u['blocked'])?' <span class="badge text-bg-danger" title="Blocked: sign-in is rejected and the sessions are terminated until an administrator unblocks the account.">Blocked</span>':'').'</td>'],
        ['label'=>'Username','sortKey'=>'username','sort'=>$list['sort'],'url'=>$usersUrl,'cell'=>fn(array $u): string => '<td>'.h($u['username']).'</td>'],
        ['label'=>'Role','sortKey'=>'role','sort'=>$list['sort'],'url'=>$usersUrl,'cell'=>fn(array $u): string => '<td><span class="badge text-bg-secondary">'.h($u['role']).'</span></td>'],
        // User hierarchy (#12): the ORG line - the account this user reports
        // to, resolved with the scalar subquery the latest-activity columns
        // already use. A root (no superior picked) renders the em dash.
        ['label'=>'Superior','cell'=>fn(array $u): string => $u['superior_name']===null?'<td class="small muted">&mdash;</td>':'<td>'.h((string)$u['superior_name']).'</td>'],
        // #108/#110: the stamps are epoch seconds and every render goes through
        // tb_ago() (the tb_dt() form with the relative-time suffix).
        ['label'=>'Created','sortKey'=>'created','sort'=>$list['sort'],'url'=>$usersUrl,'cell'=>fn(array $u): string => '<td class="small muted">'.h(tb_ago($u['created_at'])).'</td>'],
        ['label'=>'Last active','sortKey'=>'activity','sort'=>$list['sort'],'url'=>$usersUrl,'cell'=>fn(array $u): string => '<td class="small muted">'.h($u['last_seen_at']===null||((int)$u['last_seen_at'])===0?'never':'active: '.tb_last_seen_label($u['last_seen_at'])).'</td>'],
        // #185: the newest logged request as the "what are they doing" column -
        // the whole cell links to that user's activity page (?user=N), the same
        // link an administrator follows from here. An account with no logged
        // request yet renders a dash.
        ['label'=>'Latest activity','cell'=>function(array $u): string {
            if ($u['latest_at'] === null) return '<td class="small muted">&mdash;</td>';
            $url = (string)$u['latest_url'];
            $short = strlen($url) > 42 ? tb_activity_truncate($url, 42) . '…' : $url;
            return '<td class="small"><a class="text-decoration-none" href="?page=activity&user='.$u['id'].'" title="'.h($url).'">'.h((string)$u['latest_method']).' '.h($short).'</a> <span class="muted">'.h(tb_ago($u['latest_at'])).'</span></td>';
        }],
        ['label'=>'Actions','cell'=>function(array $u): string {
            // The message shortcut (#98): jumps to the messenger with this
            // user's conversation already selected (?u=<id>). The own row
            // offers none - the messenger has no self-conversation.
            $message = (int)$u['id'] === (int)user()['id'] ? '' : ' <a class="btn btn-sm btn-outline-primary" href="?page=messages&u='.$u['id'].'">Message</a>';
            // #16: the block/unblock controls, wired to the #15 enforcement
            // actions. The own row renders neither - the #15 self-block guard
            // would refuse it anyway, so the UI never offers what the server
            // rejects. Block asks for a confirm (its outcome is loud: the
            // sessions die and sign-in is rejected until unblocked) and both
            // forms ride the shared #2 reload-continuity arm, so the save's
            // full-reload round-trip keeps the viewport like every other
            // armed surface; without the assets both degrade to the plain
            // submit. The force-logout checkbox rides the block POST (default
            // on, matching #14's "logout and block" wish) - the #15 handler
            // always terminates the sessions on block, so the flag documents
            // the outcome rather than changing it.
            $own = (int)$u['id'] === (int)user()['id'];
            $blockControl = '';
            if (!$own && empty($u['blocked'])) {
                $blockControl = ' <form method="post" class="d-inline text-nowrap" onsubmit="if(!confirm(\'Block this user? Their sessions are terminated immediately and sign-in is rejected until unblocked.\')){return false;} if(window.TBDragReload){TBDragReload.submit(this);return false;}">'.csrf_field().'<input type="hidden" name="action" value="block_user"><input type="hidden" name="id" value="'.$u['id'].'"><label class="form-check-label small text-nowrap" title="Logout and block: the account is blocked and its active sessions are terminated (always - the enforcement never keeps a blocked user signed in)."><input class="form-check-input" type="checkbox" name="force_logout" value="1" checked> force logout</label> <button class="btn btn-sm btn-outline-danger">Block</button></form>';
            }
            if (!$own && !empty($u['blocked'])) {
                $blockControl = ' <form method="post" class="d-inline" onsubmit="if(window.TBDragReload){TBDragReload.submit(this);return false;}">'.csrf_field().'<input type="hidden" name="action" value="unblock_user"><input type="hidden" name="id" value="'.$u['id'].'"><button class="btn btn-sm btn-outline-success">Unblock</button></form>';
            }
            return '<td class="text-nowrap"><a class="btn btn-sm btn-outline-secondary" href="?page=user&id='.$u['id'].'">Edit</a>'.$message.$blockControl.' <form method="post" class="d-inline" onsubmit="return confirm(\'Delete this user permanently? Their tasks, comments and attachments will be kept.\')">'.csrf_field().'<input type="hidden" name="action" value="delete_user"><input type="hidden" name="id" value="'.$u['id'].'"><button class="btn btn-sm btn-outline-danger">Delete</button></form></td>';
        }],
    ];
    array_splice($userColumns, -1, 0, [['label'=>'Online time','cell'=>function(array $u) use ($tbPresenceRep,$tbToday): string {
            $days=$tbPresenceRep[(int)$u['id']] ?? [];
            $today=(int)($days[$tbToday]['seconds'] ?? 0);
            $week=array_sum(array_column($days,'seconds'));
            return '<td class="small text-nowrap"><a href="?page=presence&amp;user='.(int)$u['id'].'">'.h(tb_presence_duration($today)).' today</a> <span class="muted">&middot; '.h(tb_presence_duration((int)$week)).' / 7d</span></td>';
        }]]);
    render_header('Users',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Users</h1><div class="muted"><?=$list['total']?> user<?=$list['total']===1?'':'s'?> · accounts, roles and last activity</div></div><a class="btn btn-outline-secondary" href="?page=admin">Back to administration</a></div>
    <div class="card p-4 mb-4"><h2 class="h5">Create user</h2><form method="post" class="row g-2 align-items-end"><?=csrf_field()?><input type="hidden" name="action" value="add_user"><div class="col-6 col-md-3"><input class="form-control" name="username" placeholder="Username" aria-label="Username" required value="<?=h(tb_form_kept('username'))// #294: a failed save keeps the non-secret fields - the password never echoes back ?>"></div><div class="col-6 col-md-3"><input class="form-control" name="display_name" placeholder="Display name" aria-label="Display name" required value="<?=h(tb_form_kept('display_name'))?>"></div><div class="col-12 col-md-3"><?=tb_password_input('class="form-control" name="password" placeholder="Password (10+ characters)" minlength="10" aria-label="Password (10+ characters)" required')?></div><div class="col-6 col-md-2"><select class="form-select" name="superior_id" aria-label="Superior" title="Superior"><?php // User hierarchy (#12): the ORG line rides the create form - a create has no row yet, so the picker offers every unblocked account. ?><option value="">No superior</option><?php foreach (tb_user_superior_options($pdo, null) as $tbSupOpt): ?><option value="<?=$tbSupOpt['id']?>" <?=tb_form_kept('superior_id','')===(string)$tbSupOpt['id']?'selected':''?>><?=h($tbSupOpt['display_name'])?></option><?php endforeach; ?></select></div><div class="col-6 col-md-2"><select class="form-select" name="role" aria-label="Role" title="Role"><?php /* #188: the manager tier joins the create form - managers run the workspace config (workflows, departments, projects, templates, know-hows) without the administration pages. */ ?><option value="user" <?=tb_form_kept('role', 'user')==='user'?'selected':''?>>User</option><option value="manager" <?=tb_form_kept('role', 'user')==='manager'?'selected':''?>>Manager</option><option value="admin" <?=tb_form_kept('role', 'user')==='admin'?'selected':''?>>Administrator</option></select></div><div class="col-12 col-md-auto d-grid"><button class="btn btn-primary">Create user</button></div></form></div>
    <div id="tb-list-region" data-tb-refresh="<?=intdiv(tb_poll_ms(), 1000)?>" data-tb-rendered-at="<?=tb_region_render_stamp()?>">
    <form method="get" class="row g-2 align-items-end mb-3"><input type="hidden" name="page" value="<?=$usersPage?>"><div class="col-md-5"><input class="form-control" type="search" name="q" value="<?=h($q)?>" placeholder="Search username or display name" aria-label="Search users"></div><div class="col-md-3"><label class="form-label small muted mb-1" for="filter-user-role">Roles <?=tb_help('Hold Ctrl/Cmd to pick several roles; an empty dropdown filters nothing. The search matches username and display name.')?></label><select class="form-select" id="filter-user-role" name="role[]" multiple size="2"><option value="admin" <?=in_array('admin',$roleFilter,true)?'selected':''?>>Administrator</option><option value="user" <?=in_array('user',$roleFilter,true)?'selected':''?>>User</option></select></div><div class="col-md-4 d-grid"><button class="btn btn-outline-primary">Filter</button></div><div class="col-md-auto d-grid"><a class="btn btn-outline-danger<?=tb_list_view_has_selection($usersPage)?'':' d-none'?>" href="?page=<?=$usersPage?>&amp;clear_search=1" title="Drop the stored selection and show the plain list">Clear search</a></div></form>
    <div class="card p-4"><h2 class="h5">All users</h2><?=tb_crud_table(['columns'=>$userColumns,'rows'=>$users,'emptyText'=>$q!==''||$roleFilter?'No users match the filters.':'No users yet.','emptyColspan'=>8])?></div>
    <?php echo tb_crud_pagination(['ariaLabel'=>'User list pages','page'=>$list['page'],'pages'=>$list['pages'],'url'=>$usersUrl]), "\n"; ?>
    </div>
    <?php tb_render_list_refresh_script(); ?>
    <?php tb_multiselect_count_assets(); // #134: live selected count on the user role filter ?>
    <?php render_footer(); exit;
}

// ---- Status edit page (#218) ---------------------------------------------------------------
// The dedicated edit surface: one status per page, the same fields the retired
// statuses page's inline row form carried (name, display order, colour,
// completion flag) plus the status instructions - the how-to text the
// assignees of a task holding this status follow. The save is the same
// edit_status action; only this page posts the instructions field, so a save
// without it can never wipe the stored text (see
// tb_status_instructions_from_form). #201: this page is the statuses' ONE
// edit surface now - the Back/Cancel links re-point to the owning workflow's
// editor, and the delete rides here with the same guards the retired page's
// delete kept (a status tasks still use, a status named as a next status and
// the last remaining status cannot be deleted).
if ($page==='status_edit') {
    $id=(int)($_GET['id'] ?? 0);
    $s=$pdo->prepare('SELECT * FROM statuses WHERE id=?'); $s->execute([$id]);
    $st=$s->fetch();
    if (!$st) { http_response_code(404); exit('Status not found.'); }
    // #231: the parent workflow pick - the status edit page's optional
    // parent workflow select saves back through edit_status and lands on
    // the chosen workflow's edit page. #268: one workflow per status - the
    // current owner (at most one now) preselects itself, and picking a
    // different workflow moves the status there.
    $statusWorkflows=workflow_options($pdo);
    $pw=$pdo->prepare('SELECT ws.workflow_id FROM workflow_statuses ws JOIN workflows w ON w.id=ws.workflow_id WHERE ws.status_id=? ORDER BY w.sort_order,w.id LIMIT 1');
    $pw->execute([$id]);
    $stParentWorkflowId=(int)($pw->fetchColumn() ?: 0);
    // #99 T3: the finish options and the worker pool this status serves -
    // the repeater and the multi-select below render them, the
    // add/edit/remove/save actions above write them through the T2 helpers.
    $wfaOutcomes=get_status_outcomes($pdo,$id);
    $wfaWorkers=get_status_workers($pdo,$id);
    $wfaUsers=user_options($pdo);
    $wfaStatuses=all_statuses($pdo);
    $wfaModeLabels=['keep'=>'Keep assignees','unassign'=>'Unassign','creator'=>'Creator',"superior"=>"Creator's superior"];
    // Worker pool predefined (#147 WP-T4): the pool prefilter state and the
    // resolved-pool preview. The five selects are a PREVIEW tool - they drive
    // the candidate list and the live resolved count on this page and are
    // never persisted; the RUNTIME pool a task resolves through is always
    // tb_status_pool() with the task's OWN properties (#149). Defaults: with
    // ?task=N the selects prefill from that task's properties (department
    // from its workflow, workflow, project; the status is this one); the
    // bare page prefills everything the status itself knows (the parent
    // workflow and its department) and starts "all" everywhere else.
    $tbPoolTaskId=(int)($_GET['task'] ?? 0);
    $tbPoolTask=null;
    if ($tbPoolTaskId>0) {
        $tbPt=$pdo->prepare('SELECT id, workflow_id, project_id, status_id FROM tasks WHERE id=?'); $tbPt->execute([$tbPoolTaskId]);
        $tbPoolTask=$tbPt->fetch() ?: null;
    }
    $tbDefRole=''; $tbDefDept=0; $tbDefWf=(int)$stParentWorkflowId; $tbDefPrj=0; $tbDefSt=(int)$st['id'];
    if ($tbPoolTask) {
        $tbDefWf=(int)($tbPoolTask['workflow_id'] ?? 0);
        if ($tbDefWf>0) { $tbDw=$pdo->prepare('SELECT department_id FROM workflows WHERE id=?'); $tbDw->execute([$tbDefWf]); $tbDefDept=(int)($tbDw->fetchColumn() ?: 0); }
        $tbDefPrj=(int)($tbPoolTask['project_id'] ?? 0);
    }
    $tbPfRole=trim((string)($_GET['pool_role'] ?? $tbDefRole)); if (!in_array($tbPfRole,['admin','user'],true)) $tbPfRole='';
    $tbPfDept=max(0,(int)($_GET['pool_department'] ?? $tbDefDept));
    $tbPfWf=max(0,(int)($_GET['pool_workflow'] ?? $tbDefWf));
    $tbPfPrj=max(0,(int)($_GET['pool_project'] ?? $tbDefPrj));
    $tbPfSt=max(0,(int)($_GET['pool_status'] ?? $tbDefSt));
    $tbPfCands=tb_status_pool_candidates($pdo,['role'=>$tbPfRole ?: null,'department'=>$tbPfDept ?: null,'workflow'=>$tbPfWf ?: null,'project'=>$tbPfPrj ?: null,'status'=>$tbPfSt ?: null]);
    // The live preview count is the WP-T2 helper itself (#151): the same
    // tb_status_pool() the engine resolves through, for this context.
    $tbPoolResolved=tb_status_pool($pdo,(int)$st['id'],$tbPoolTask);
    $tbPoolResNames=array_map(fn(array $r): string => (string)$r['display_name'],$tbPoolResolved);
    $tbPoolProjects=$pdo->query('SELECT id,name FROM projects ORDER BY name')->fetchAll();
    $tbPfDepts=all_departments($pdo);
    $tbPfWfs=workflow_options($pdo);
    render_header('Edit status',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Edit status</h1><div class="muted"><?=tb_status_badge((string)$st['name'], $st['color'] ?? null, $pdo)?> &middot; name, display order, colour, completion flag, start default, parent workflow and instructions</div></div><a class="btn btn-outline-secondary" href="<?=$stParentWorkflowId>0?'?page=workflow_edit&id='.$stParentWorkflowId:'?page=workflows'?>">Back to the workflow</a></div>
    <div class="row justify-content-center"><div class="col-lg-8"><div class="card p-4"><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="edit_status"><input type="hidden" name="id" value="<?=$st['id']?>">
    <div class="row g-3 mb-3"><div class="col-md-6"><label class="form-label" for="status-edit-name">Name</label><input class="form-control" name="name" id="status-edit-name" value="<?=h(tb_form_kept('name', (string)$st['name']))?>" maxlength="40" required></div><div class="col-md-3"><label class="form-label" for="status-edit-sort">Display order</label><input class="form-control" type="number" name="sort_order" id="status-edit-sort" value="<?=h(tb_form_kept('sort_order', (string)$st['sort_order']))?>" title="Display order, lower numbers first"></div><div class="col-md-3 form-check align-self-center ms-md-2 mb-0"><input class="form-check-input" type="checkbox" name="is_done" id="status-edit-done" <?=tb_form_kept_checked('is_done', (bool)$st['is_done'])?'checked':''?>><label class="form-check-label" for="status-edit-done">Completed</label><?php if($st['is_done']): ?><span class="badge text-bg-success ms-1">Completion status</span><?php endif; ?></div><div class="col-md-auto form-check align-self-center mb-0"><input class="form-check-input" type="checkbox" name="is_default_start" id="status-edit-default-start" <?=tb_form_kept_checked('is_default_start', (bool)($st['is_default_start'] ?? false))?'checked':''?>><label class="form-check-label" for="status-edit-default-start">Start default <?=tb_help('The task create form starts new work in the ONE status that carries the Start default - ticking it here moves the default to this status (the previous holder unflags), leaving it unticked unflags this status only and the create form falls back to its first option when nothing is flagged. Renaming this status never moves the default: the flag rides the row, not the name.')?></label></div></div>
    <div class="row g-3 mb-3"><div class="col-md-4"><label class="form-label" for="status-edit-color">Colour</label><div class="d-flex gap-2 align-items-center"><input type="color" class="form-control form-control-color" name="color" id="status-edit-color" value="<?=h(tb_form_kept('color', strtolower((string)($st['color'] ?? '#6c757d'))))?>" title="Status colour"><div class="form-check mb-0 ms-1"><input class="form-check-input" type="checkbox" name="color_default" id="status-edit-color-default" <?=tb_form_kept_checked('color_default', ($st['color'] ?? null)===null)?'checked':''?>><label class="form-check-label small" for="status-edit-color-default">Default colour</label></div></div></div><div class="col-md-8"><label class="form-label" for="status-edit-workflow">Parent workflow <?=tb_help('Where this status lives: the current workflow preselects itself - picking another workflow moves the status to that workflow\'s kanban (a status serves exactly one workflow, so the previous one is left) and the save lands on that workflow\'s edit page. A status always belongs to a workflow, so the pick is required.')?></label><select class="form-select" name="parent_workflow_id" id="status-edit-workflow" required><option value="">Choose a workflow</option><?php foreach($statusWorkflows as $wfOpt): ?><option value="<?=$wfOpt['id']?>" <?=tb_form_kept('parent_workflow_id', (string)$stParentWorkflowId)===(string)$wfOpt['id']?'selected':''?>><?=h($wfOpt['name'])?></option><?php endforeach; ?></select></div></div>
    <div class="mb-2"><label class="form-label" for="status-edit-instructions">Instructions <?=tb_help('The how-to text the assignees of a task holding this status follow - task status specific instructions that make the work more easily followable. Line breaks are kept; leave empty for none. The text renders on the Edit Workflow page\'s kanban statuses table for every workflow that contains this status.')?></label><textarea class="form-control" name="instructions" id="status-edit-instructions" rows="6" placeholder="What an assignee does while a task sits in this status..."><?=h(tb_form_kept('instructions', (string)($st['instructions'] ?? '')))?></textarea></div>
    <button class="btn btn-primary">Save status</button> <a class="btn btn-outline-secondary" href="<?=$stParentWorkflowId>0?'?page=workflow_edit&id='.$stParentWorkflowId:'?page=workflows'?>">Cancel</a>
    </form>
    <?php /* #201: the delete rides the status edit page now - the ONE deletion surface since the statuses page retired. The same delete_status action, the same guards (a status tasks still use, a status named as a finish option's next status and the last remaining status cannot be deleted), and the finish-option / worker-pool / scope cleanup ride the same save. */ ?>
    <form method="post" class="mt-2" onsubmit="return confirm('Delete this status? A status that tasks still use, one named as a finish option\'s next status and the last remaining status cannot be deleted.');"><?=csrf_field()?><input type="hidden" name="action" value="delete_status"><input type="hidden" name="id" value="<?=$st['id']?>"><button class="btn btn-outline-danger">Delete status</button><span class="small muted ms-2">The guards travel with the button: a status tasks still use, one named as a next status and the last remaining status refuse the delete.</span></form>
    </div></div></div>
    <?php // #99 T3: the finish options repeater - one form per option (the
          // statuses-page row idiom), an add row on the bottom. A failed save
          // re-renders with the failed POST's values put back, but only into
          // the form that failed: the kept values are gated on the action and
          // the outcome id, so one failing row can never repaint the others
          // or the add row. ?>
    <div class="row justify-content-center mt-3"><div class="col-lg-8"><div class="card p-4">
    <h2 class="h5 mb-1">Finish options</h2>
    <p class="small muted mb-3">The choices the Finish form offers on a task holding this status (#99). Each option carries a label, the status it moves the task to (empty = stay on this one), what happens to the assignees - keep them, unassign (the target status's worker pool then auto-assigns), hand the task to the creator or to the creator's superior - whether a comment is required, and a render order. Deleting a status cleans its options up; a status named as a next status cannot be deleted while the option stands.</p>
    <?php $wfaFailedAction=$GLOBALS['TB_FAILED_POST']['action'] ?? ''; ?>
    <?php foreach($wfaOutcomes as $wfaO): $wfaOid=(int)$wfaO['id']; $wfaRowFailed=($wfaFailedAction==='edit_status_outcome' && (int)($GLOBALS['TB_FAILED_POST']['outcome_id'] ?? 0)===$wfaOid); ?>
    <form method="post" class="row g-2 align-items-center border-top py-2"><?=csrf_field()?><input type="hidden" name="action" value="edit_status_outcome"><input type="hidden" name="id" value="<?=$st['id']?>"><input type="hidden" name="outcome_id" value="<?=$wfaOid?>">
    <div class="col-md-4"><label class="visually-hidden" for="wfa-label-<?=$wfaOid?>">Label</label><input class="form-control form-control-sm" name="label" id="wfa-label-<?=$wfaOid?>" value="<?=h($wfaRowFailed?tb_form_kept('label'):(string)$wfaO['label'])?>" maxlength="100" required></div>
    <div class="col-md-3"><label class="visually-hidden" for="wfa-next-<?=$wfaOid?>">Next status</label><select class="form-select form-select-sm" name="next_status_id" id="wfa-next-<?=$wfaOid?>"><option value="">Stay on this status</option><?php foreach($wfaStatuses as $wfaS): ?><option value="<?=$wfaS['id']?>" <?=(int)($wfaRowFailed?tb_form_kept('next_status_id'):($wfaO['next_status_id'] ?? ''))===(int)$wfaS['id']?'selected':''?>><?=h($wfaS['name'])?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="visually-hidden" for="wfa-mode-<?=$wfaOid?>">Assign to</label><select class="form-select form-select-sm" name="assign_mode" id="wfa-mode-<?=$wfaOid?>"><?php foreach(STATUS_OUTCOME_ASSIGN_MODES as $wfaMode): ?><option value="<?=$wfaMode?>" <?=($wfaRowFailed?tb_form_kept('assign_mode'):(string)$wfaO['assign_mode'])===$wfaMode?'selected':''?>><?=h($wfaModeLabels[$wfaMode])?></option><?php endforeach; ?></select></div>
    <div class="col-auto form-check mb-0 ms-1"><input class="form-check-input" type="checkbox" name="require_comment" id="wfa-rc-<?=$wfaOid?>" <?=($wfaRowFailed?tb_form_kept_checked('require_comment'):(bool)$wfaO['require_comment'])?'checked':''?>><label class="form-check-label small" for="wfa-rc-<?=$wfaOid?>">Require comment</label></div>
    <div class="col-4 col-md-1"><label class="visually-hidden" for="wfa-sort-<?=$wfaOid?>">Order</label><input class="form-control form-control-sm" type="number" name="sort_order" id="wfa-sort-<?=$wfaOid?>" value="<?=h($wfaRowFailed?tb_form_kept('sort_order'):(string)$wfaO['sort_order'])?>" title="Render order, lower numbers first"></div>
    <div class="col-auto d-flex gap-1 justify-content-md-end"><button class="btn btn-sm btn-outline-primary">Save</button><button type="submit" class="btn btn-sm btn-outline-danger" form="wfa-del-<?=$wfaOid?>" onclick="return confirm('Remove this finish option?');">Remove</button></div>
    </form>
    <form method="post" id="wfa-del-<?=$wfaOid?>" class="d-none"><?=csrf_field()?><input type="hidden" name="action" value="delete_status_outcome"><input type="hidden" name="id" value="<?=$st['id']?>"><input type="hidden" name="outcome_id" value="<?=$wfaOid?>"></form>
    <?php endforeach; ?>
    <?php if (!$wfaOutcomes): ?><p class="small muted mb-2 border-top py-2">No finish options yet - the Finish form stays hidden on tasks of this status until one is added.</p><?php endif; ?>
    <?php $wfaAddFailed=($wfaFailedAction==='add_status_outcome'); ?>
    <form method="post" class="row g-2 align-items-center border-top py-2 mt-1"><?=csrf_field()?><input type="hidden" name="action" value="add_status_outcome"><input type="hidden" name="id" value="<?=$st['id']?>">
    <div class="col-md-4"><label class="visually-hidden" for="wfa-add-label">Label</label><input class="form-control form-control-sm" name="label" id="wfa-add-label" placeholder="Option label, e.g. Done" value="<?=h($wfaAddFailed?tb_form_kept('label'):'')?>"></div>
    <div class="col-md-3"><label class="visually-hidden" for="wfa-add-next">Next status</label><select class="form-select form-select-sm" name="next_status_id" id="wfa-add-next"><option value="">Stay on this status</option><?php foreach($wfaStatuses as $wfaS): ?><option value="<?=$wfaS['id']?>" <?=$wfaAddFailed&&tb_form_kept('next_status_id')===(string)$wfaS['id']?'selected':''?>><?=h($wfaS['name'])?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="visually-hidden" for="wfa-add-mode">Assign to</label><select class="form-select form-select-sm" name="assign_mode" id="wfa-add-mode"><?php foreach(STATUS_OUTCOME_ASSIGN_MODES as $wfaMode): ?><option value="<?=$wfaMode?>" <?=($wfaAddFailed?tb_form_kept('assign_mode','unassign'):'unassign')===$wfaMode?'selected':''?>><?=h($wfaModeLabels[$wfaMode])?></option><?php endforeach; ?></select></div>
    <div class="col-auto form-check mb-0 ms-1"><input class="form-check-input" type="checkbox" name="require_comment" id="wfa-add-rc" <?=$wfaAddFailed&&tb_form_kept_checked('require_comment')?'checked':''?>><label class="form-check-label small" for="wfa-add-rc">Require comment</label></div>
    <div class="col-4 col-md-1"><label class="visually-hidden" for="wfa-add-sort">Order</label><input class="form-control form-control-sm" type="number" name="sort_order" id="wfa-add-sort" value="<?=h($wfaAddFailed?tb_form_kept('sort_order'):'0')?>"></div>
    <div class="col-auto"><button class="btn btn-sm btn-primary">Add option</button></div>
    </form>
    </div></div></div>
    <?php // #99 T3: the worker pool multi-select - the users a task sitting in
          // this status can be auto-assigned to. A failed save keeps the
          // posted picks (tb_form_kept_list), a plain GET renders the stored
          // pool. ?>
    <div class="row justify-content-center mt-3"><div class="col-lg-8"><div class="card p-4">
    <h2 class="h5 mb-1">Worker pool</h2>
    <p class="small muted mb-3">The users a task sitting in this status can be auto-assigned to (#99). The engine picks the least-loaded free worker - active tasks under the user's Max active tasks, longest time since the last auto-assignment first - and queues the task when nobody is free. Re-saving keeps the round-robin clock of the workers that stay in the pool. (#147) With no explicit rows the status runs the AUTO pool: every active user matching the prefilter, narrowed by each user's own scope assignments (their Edit user page sets those). The selects below are a preview tool - the runtime pool always resolves from the task's own properties.</p>
    <?php /* #147 WP-T4: the prefilter selects - a GET round-trip re-renders
          the candidate list and the resolved count from the picked context
          (the onchange submit keeps it live when JS runs; the button covers
          the no-JS walk). Nothing here is persisted. */ ?>
    <form method="get" class="row g-2 align-items-end border rounded p-2 mb-3"><input type="hidden" name="page" value="status_edit"><input type="hidden" name="id" value="<?=$st['id']?>"><?php if ($tbPoolTaskId>0): ?><input type="hidden" name="task" value="<?=$tbPoolTaskId?>"><?php endif; ?>
    <div class="col-md-2"><label class="form-label small mb-1" for="pool-role">Role</label><select class="form-select form-select-sm" name="pool_role" id="pool-role" onchange="this.form.submit()"><option value="">All roles</option><option value="admin" <?=$tbPfRole==='admin'?'selected':''?>>Administrators</option><option value="user" <?=$tbPfRole==='user'?'selected':''?>>Users</option></select></div>
    <div class="col-md-2"><label class="form-label small mb-1" for="pool-department">Department</label><select class="form-select form-select-sm" name="pool_department" id="pool-department" onchange="this.form.submit()"><option value="0">All</option><?php foreach($tbPfDepts as $tbD): ?><option value="<?=$tbD['id']?>" <?=$tbPfDept===(int)$tbD['id']?'selected':''?>><?=h((string)$tbD['name'])?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label small mb-1" for="pool-workflow">Workflow</label><select class="form-select form-select-sm" name="pool_workflow" id="pool-workflow" onchange="this.form.submit()"><option value="0">All</option><?php foreach($tbPfWfs as $tbW): ?><option value="<?=$tbW['id']?>" <?=$tbPfWf===(int)$tbW['id']?'selected':''?>><?=h((string)$tbW['name'])?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label small mb-1" for="pool-project">Project</label><select class="form-select form-select-sm" name="pool_project" id="pool-project" onchange="this.form.submit()"><option value="0">All</option><?php foreach($tbPoolProjects as $tbP): ?><option value="<?=$tbP['id']?>" <?=$tbPfPrj===(int)$tbP['id']?'selected':''?>><?=h((string)$tbP['name'])?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label small mb-1" for="pool-status">Status</label><select class="form-select form-select-sm" name="pool_status" id="pool-status" onchange="this.form.submit()"><option value="0">All</option><?php foreach($wfaStatuses as $tbS): ?><option value="<?=$tbS['id']?>" <?=$tbPfSt===(int)$tbS['id']?'selected':''?>><?=h((string)$tbS['name'])?></option><?php endforeach; ?></select></div>
    <div class="col-md-2 d-grid"><button class="btn btn-sm btn-outline-secondary">Apply prefilter</button></div>
    </form>
    <p class="small mb-3" data-tb-pool-preview><?php if ($wfaWorkers): ?>Explicit pool standing - the <?=count($wfaWorkers)?> row<?=count($wfaWorkers)===1?'':'s'?> below resolve through tb_status_pool() and win over the auto pool. Auto preview for this context: <?=count($tbPoolResolved)?> user<?=count($tbPoolResolved)===1?'':'s'?> would match without them.<?php else: ?>Auto pool - no explicit rows stand. The resolved pool for this context: <?=count($tbPoolResolved)?> user<?=count($tbPoolResolved)===1?'':'s'?><?=($tbPoolResNames===[]?'':': '.h(implode(', ',$tbPoolResNames)))?>.<?php endif; ?></p>
    <form method="post" class="row g-2"><?=csrf_field()?><input type="hidden" name="action" value="save_status_workers"><input type="hidden" name="id" value="<?=$st['id']?>">
    <?php $wfaKeptWorkers=($wfaFailedAction==='save_status_workers')?tb_form_kept_list('workers'):null; $wfaStoredWorkers=array_map('intval',array_column($wfaWorkers,'user_id'));
          // The candidate list = the prefilter matches; the stored explicit
          // rows always ride along (marked) so re-saving a filtered view can
          // never silently drop a worker the prefilter hides.
          $tbSeenUid=[]; foreach ($tbPfCands as $tbC) $tbSeenUid[(int)$tbC['user_id']]=true;
          $tbPoolList=$tbPfCands; foreach ($wfaWorkers as $tbW) { if (!isset($tbSeenUid[(int)$tbW['user_id']])) { $tbPoolList[]=['user_id'=>$tbW['user_id'],'display_name'=>$tbW['display_name'].' (in the explicit pool)']; $tbSeenUid[(int)$tbW['user_id']]=true; } } ?>
    <div class="col-12"><label class="visually-hidden" for="wfa-workers">Worker pool users</label><select class="form-select" name="workers[]" id="wfa-workers" multiple size="<?=max(4,min(10,count($tbPoolList)))?>"><?php foreach($tbPoolList as $wfaU): $wfaUid=(string)$wfaU['user_id']; $wfaSel=$wfaKeptWorkers===null?in_array((int)$wfaUid,$wfaStoredWorkers,true):in_array($wfaUid,$wfaKeptWorkers,true); ?><option value="<?=$wfaUid?>" <?=$wfaSel?'selected':''?>><?=h((string)$wfaU['display_name'])?></option><?php endforeach; ?></select><div class="form-text">Hold Ctrl (Cmd on a Mac) to pick several; saving with nothing selected returns the status to the auto pool - the resolved count above is the live state.</div></div>
    <?php if ($wfaWorkers): ?><div class="col-12"><p class="small muted mb-0">In the pool: <?=implode(', ',array_map(fn(array $w): string => h((string)$w['display_name']).($w['last_assigned_at']!==null?' - last auto-assigned '.h((string)$w['last_assigned_at']):''),$wfaWorkers))?></p><?php else: ?><div class="col-12"><p class="small muted mb-0">Auto pool active - saving the empty pick keeps it; the engine resolves the pool per task from its own properties.</p></div><?php endif; ?>
    <div class="col-auto"><button class="btn btn-primary">Save worker pool</button></div>
    </form>
    </div></div></div>
    <?php tb_multiselect_count_assets(); // #134: live selected count on the status worker pool select ?>
    <?php render_footer(); exit;
}

// ---- Ticket types (#304) -------------------------------------------------------------------
// The managed ticket-type catalog: the list page the New menu's Administration
// group links (the report's "ticket list ... with a search and department and
// workflow filter") with the create form on top, and the per-row edit page.
// Every row belongs to exactly one workflow (the 1:N relation); the task
// create/edit form offers a workflow's rows in their workflow's group beside
// the two legacy types, and the delete refuses while a task still stores the
// row's 'tt<id>' token - the same guard the status delete carries.
if ($page==='ticket_types' && is_admin()) {
    $tbTtSearch = trim((string)($_GET['q'] ?? ''));
    $tbTtDeptFilter = (int)($_GET['department'] ?? 0);
    $tbTtSql = 'SELECT t.id, t.name, t.sort_order, t.created_at, t.department_id, d.name department_name'
        . ' FROM ticket_types t LEFT JOIN departments d ON d.id=t.department_id WHERE 1=1';
    $tbTtParams = [];
    if ($tbTtDeptFilter > 0) { $tbTtSql .= ' AND t.department_id=?'; $tbTtParams[] = $tbTtDeptFilter; }
    if ($tbTtSearch !== '') {
        // The task list's search discipline: escape with the pipe character
        // (str_replace(['|','%','_'],['||','|%','|_'])) - dialect-neutral
        // where the backslash is not: MySQL and SQLite disagree on what
        // a doubled backslash means inside a string literal, so a literal %
        // or _ matches itself on both dialects with the same one character.
        $tbTtSql .= " AND t.name LIKE ? ESCAPE '|'";
        $tbTtParams[] = '%' . str_replace(['|', '%', '_'], ['||', '|%', '|_'], $tbTtSearch) . '%';
    }
    $tbTtSql .= ' ORDER BY CASE WHEN t.department_id IS NULL THEN 1 ELSE 0 END, d.name, d.id, t.sort_order, t.id';
    $tbTtStmt = $pdo->prepare($tbTtSql); $tbTtStmt->execute($tbTtParams);
    $tbTtRows = $tbTtStmt->fetchAll();
    $tbTtDepts = all_departments($pdo);
    render_header('Ticket types',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Ticket types</h1><div class="muted">The managed catalog under the departments - every type belongs to one department and serves every workflow of it</div></div><a class="btn btn-outline-secondary" href="?page=admin">Back to admin</a></div>
    <div class="card p-4 mb-4"><h2 class="h5">Add a ticket type</h2><p class="small muted mb-3">Each type belongs to exactly one department and is offered on every workflow of it (#44); a type with no department serves the classic board and the department-less workflows. The name must be unique inside its department.</p>
    <form method="post" class="row g-2 align-items-end"><?=csrf_field()?><input type="hidden" name="action" value="add_ticket_type">
        <div class="col-md-4"><label class="form-label" for="tt-name">Name</label><input class="form-control" name="name" id="tt-name" maxlength="60" required></div>
        <div class="col-md-4"><label class="form-label" for="tt-department">Department</label><select class="form-select" name="department_id" id="tt-department"><?php foreach($tbTtDepts as $tbTtDept): ?><option value="<?=$tbTtDept['id']?>"><?=h((string)$tbTtDept['name'])?></option><?php endforeach; ?></select></div>
        <div class="col-md-auto d-grid"><button class="btn btn-primary">Add ticket type</button></div>
    </form></div>
    <div class="card p-4"><h2 class="h5">Ticket types</h2>
    <form method="get" class="row g-2 align-items-end mb-3">
        <div class="col-md-4"><label class="form-label" for="tt-search">Search</label><input class="form-control" name="q" id="tt-search" value="<?=h($tbTtSearch)?>" placeholder="Name contains&hellip;"></div>
        <div class="col-md-3"><label class="form-label" for="tt-f-dept">Department</label><select class="form-select" name="department" id="tt-f-dept"><option value="">All departments</option><?php foreach($tbTtDepts as $tbTtDept): ?><option value="<?=$tbTtDept['id']?>" <?=$tbTtDeptFilter===(int)$tbTtDept['id']?'selected':''?>><?=h((string)$tbTtDept['name'])?></option><?php endforeach; ?></select></div>
        <div class="col-md-auto d-grid"><button class="btn btn-outline-primary">Filter</button></div>
        <div class="col-md-auto d-grid"><a class="btn btn-outline-secondary" href="?page=ticket_types">Clear</a></div>
    </form>
    <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Name</th><th>Department</th><th>Order</th><th>Created</th><th class="text-end">Actions</th></tr></thead><tbody>
    <?php foreach($tbTtRows as $tbTtRow): ?>
    <tr><td><?=h((string)$tbTtRow['name'])?></td><td><?=h((string)($tbTtRow['department_name'] ?? 'No department'))?></td><td><?=h((string)$tbTtRow['sort_order'])?></td><td class="small muted"><?=h(tb_ago((string)$tbTtRow['created_at']))?></td><td class="text-end"><a class="btn btn-sm btn-outline-secondary" href="?page=ticket_type_edit&id=<?=$tbTtRow['id']?>">Edit</a> <form method="post" class="d-inline" onsubmit="return confirm('Delete this ticket type? Tasks still using it are refused.')"><?=csrf_field()?><input type="hidden" name="action" value="delete_ticket_type"><input type="hidden" name="id" value="<?=$tbTtRow['id']?>"><button class="btn btn-sm btn-outline-danger">Delete</button></form></td></tr>
    <?php endforeach; if(!$tbTtRows): ?><tr><td colspan="5" class="text-center muted small py-3">No ticket types match.</td></tr><?php endif; ?>
    </tbody></table></div></div>
    <?php render_footer(); exit;
}

if ($page==='ticket_type_edit' && is_admin()) {
    $id=(int)($_GET['id'] ?? 0);
    $s=$pdo->prepare('SELECT * FROM ticket_types WHERE id=?'); $s->execute([$id]);
    $tt=$s->fetch();
    if (!$tt) { http_response_code(404); exit('Ticket type not found.'); }
    $u=$pdo->prepare('SELECT COUNT(*) FROM tasks WHERE ticket_type=?'); $u->execute([tb_ticket_type_managed_token((int)$tt['id'])]);
    $ttUsed=(int)$u->fetchColumn();
    $ttDepts=all_departments($pdo);
    render_header('Edit ticket type',$config,$error); ?>
    <div class="row justify-content-center"><div class="col-lg-8"><div class="card p-4"><h2 class="h4">Edit ticket type</h2><p class="muted small mb-3">Created <?=h(tb_ago((string)$tt['created_at']))?> · <?=$ttUsed?> task<?=$ttUsed===1?'':'s'?> use<?=$ttUsed===1?'s':''?> this type. The name must stay unique inside its department; moving the row to another department is allowed while the name is unique there (#44).</p>
    <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="edit_ticket_type"><input type="hidden" name="id" value="<?=$tt['id']?>">
    <div class="row g-3 mb-3"><div class="col-md-6"><label class="form-label" for="tt-edit-name">Name</label><input class="form-control" name="name" id="tt-edit-name" value="<?=h((string)$tt['name'])?>" maxlength="60" required></div><div class="col-md-3"><label class="form-label" for="tt-edit-sort">Display order</label><input class="form-control" type="number" name="sort_order" id="tt-edit-sort" value="<?=h((string)$tt['sort_order'])?>"></div><div class="col-md-3"><label class="form-label" for="tt-edit-dept">Department</label><select class="form-select" name="department_id" id="tt-edit-dept"><?php foreach($ttDepts as $td): ?><option value="<?=$td['id']?>" <?=($tt['department_id']!==null && (int)$tt['department_id']===(int)$td['id'])?'selected':''?>><?=h((string)$td['name'])?></option><?php endforeach; ?><option value="" <?=($tt['department_id']===null)?'selected':''?>>No department</option></select></div></div>
    <button class="btn btn-primary">Save ticket type</button> <a class="btn btn-outline-secondary" href="?page=ticket_types">Cancel</a>
    </form>
    <form method="post" class="mt-3" onsubmit="return confirm('Delete this ticket type? Tasks still using it are refused.')"><?=csrf_field()?><input type="hidden" name="action" value="delete_ticket_type"><input type="hidden" name="id" value="<?=$tt['id']?>"><button class="btn btn-outline-danger">Delete ticket type</button></form>
    </div></div></div>
    <?php render_footer(); exit;
}

// ---- Messenger accounts (task #20) ---------------------------------------------------------
// The admin area of the messenger abstraction's configuration (connector
// epic #18, spec draft on the parent): the accounts list with the routing
// chain rendered per row, and the create/edit form - identity, adapter
// type + its credential fields (from the registry in src/messenger.php),
// and the per-account department -> workflow -> start status routing the
// spec fixes. Both pages sit behind the same is_admin() gate the other
// Administration entries use; the scope chain selects reuse the shared
// tb_scope_chain_script() mechanism (data-tb-scope + data-dept/data-wf).
if ($page==='messenger' || $page==='messenger_edit') {
    if (!is_admin()) { http_response_code(403); exit('Forbidden.'); }
    $messengerTypes = tb_messenger_adapter_types();
}
if ($page==='messenger') {
    $messengerAccounts = tb_messenger_accounts_list($pdo);
    $messengerColumns = [
        ['label'=>'Name','cell'=>fn(array $ma): string => '<td><a class="fw-semibold text-decoration-none" href="?page=messenger_edit&id='.$ma['id'].'">'.h((string)$ma['name']).'</a>'.((int)$ma['enabled']===0?' <span class="badge text-bg-secondary ms-1">Disabled</span>':'').'</td>'],
        ['label'=>'Adapter','cell'=>fn(array $ma): string => '<td class="small">'.h(tb_messenger_adapter_label((string)$ma['adapter']) ?: (string)$ma['adapter']).'</td>'],
        // #70 (v4 item 16): the per-account connect/poll status, compact.
        ['label'=>'Connection','cell'=>function(array $ma): string {
            $connect = $ma['last_connect_ok'] === null
                ? '<span class="muted">never tested</span>'
                : ((int)$ma['last_connect_ok'] === 1 ? '<span class="badge text-bg-success">OK</span>' : '<span class="badge text-bg-danger">FAILED</span>');
            $when = !empty($ma['last_connect_at']) ? ' <span class="muted">'.h(tb_ago((int)$ma['last_connect_at'])).'</span>' : '';
            $poll = !empty($ma['last_poll_at']) ? ' · polled '.h(tb_ago((int)$ma['last_poll_at'])) : ' · <span class="muted">never polled</span>';
            return '<td class="small">'.$connect.$when.$poll.'</td>';
        }],
        ['label'=>'Routing (department → workflow → start status)','cell'=>function(array $ma): string {
            if (tb_messenger_account_is_routable($ma)) {
                return '<td class="small">'.h((string)$ma['department_name']).' &rarr; '.h((string)$ma['workflow_name']).' &rarr; '.h((string)$ma['start_status_name']).'</td>';
            }
            if ((int)($ma['accept_outsiders'] ?? 0) === 1) {
                return '<td class="small"><span class="badge text-bg-warning">Routing incomplete</span> <span class="muted">the department, workflow or status this account pointed at is gone - edit the account and pick the chain again</span></td>';
            }
            // #61: an outbound-only account (accept outsiders off) needs no
            // chain - whatever survived renders, the badge says the poller
            // skips the account by design, not because something broke.
            $names = array_values(array_filter([(string)$ma['department_name'], (string)$ma['workflow_name'], (string)$ma['start_status_name']], fn(string $n): bool => $n !== ''));
            $chain = $names === [] ? 'no routing chain' : implode(' &rarr; ', array_map('h', $names));
            return '<td class="small"><span class="badge text-bg-secondary">Outbound only</span> <span class="muted">'.h('accept outsiders is off; the poller skips this account by design (#61) - ').$chain.'</span></td>';
        }],
        ['label'=>'Credentials','cell'=>function(array $ma) use ($messengerTypes): string {
            $specs = $messengerTypes[$ma['adapter']]['fields'] ?? [];
            $stored = tb_messenger_credentials_decode((string)($ma['credentials'] ?? ''));
            if ($stored === null) return '<td class="small"><span class="badge text-bg-danger">Unreadable</span></td>';
            $required = 0; $set = 0;
            foreach ($specs as $specKey => $specSpec) {
                if (!$specSpec['required']) continue;
                $required++;
                if (($stored[$specKey] ?? '') !== '') $set++;
            }
            return '<td class="small muted">'.$set.' of '.$required.' required settings stored</td>';
        }],
        ['label'=>'Updated','cell'=>fn(array $ma): string => '<td class="small muted">'.h(tb_ago((int)$ma['updated_at'])).'</td>'],
        ['label'=>'Actions','cell'=>fn(array $ma): string => '<td class="text-nowrap"><a class="btn btn-sm btn-outline-secondary" href="?page=messenger_edit&id='.$ma['id'].'">Edit</a> <form method="post" class="d-inline" onsubmit="return confirm(\'Delete this messenger account? Nothing else is touched - the routing links were this row\\\'s own pointers.\')">'.csrf_field().'<input type="hidden" name="action" value="delete_messenger_account"><input type="hidden" name="id" value="'.$ma['id'].'"><button class="btn btn-sm btn-outline-danger">Delete</button></form></td>'],
    ];
    render_header('Messenger accounts',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Messenger accounts</h1><div class="muted"><?=$totalMessenger=count($messengerAccounts)?> account<?=$totalMessenger===1?'':'s'?> - the email and telegram accounts tickets arrive through; every account routes into one department's workflow start status</div></div><span><a class="btn btn-outline-secondary" href="?page=admin">Back to administration</a> <a class="btn btn-primary" href="?page=messenger_edit">+ New account</a></span></div>
    <div class="card p-3 mb-3"><p class="small muted mb-0">The messenger abstraction (task #18's spec): a connector message arrives on one of these accounts and lands as a ticket in the account's routed workflow start status, attachments included; when the ticket changes status the reply goes back to the sender through the same account. The adapters themselves ship with #22 (email) and #23 (telegram) - the accounts configured here are validated and stored now, and the pipelines consume them once the adapters land.</p></div>
    <div class="card"><?=tb_crud_table(['columns'=>$messengerColumns,'rows'=>$messengerAccounts,'emptyText'=>'No messenger accounts yet - create the first one to route connector messages into a workflow.','emptyColspan'=>6])?></div>
    <?php render_footer(); exit;
}
if ($page==='messenger_edit') {
    $messengerId = (int)($_GET['id'] ?? 0);
    $account = tb_messenger_account_find($pdo, $messengerId);
    $isCreate = $account === null;
    if (!$isCreate) $messengerId = (int)$account['id'];
    // The stored credentials for the fieldsets; a failed POST rides back in
    // TB_FAILED_POST - the kept values win for the fields that were posted,
    // secrets never ride back (password inputs stay empty by design).
    $messengerStored = tb_messenger_credentials_decode((string)($account['credentials'] ?? '')) ?? [];
    $messengerKept = is_array($GLOBALS['TB_FAILED_POST']['credentials'] ?? null) ? $GLOBALS['TB_FAILED_POST']['credentials'] : [];
    $messengerValues = $messengerStored;
    foreach ($messengerKept as $keptKey => $keptValue) {
        if (!is_string($keptKey) || !is_scalar($keptValue)) continue;
        $messengerValues[$keptKey] = (string)$keptValue;
    }
    // The current adapter: the kept pick on a failed POST, the stored one on
    // an edit, email as the create default (the spec's first adapter).
    $currentAdapter = (string)tb_form_kept('adapter', (string)($account['adapter'] ?? 'email'));
    if (!isset($messengerTypes[$currentAdapter])) $currentAdapter = 'email';
    $messengerDepartments = $pdo->query('SELECT id,name FROM departments ORDER BY name,id')->fetchAll();
    // (#38) The messenger account form's workflow select renders the same
    // Workflows-page order every other workflow picker renders.
    $messengerWorkflows = $pdo->query('SELECT id,name,COALESCE(department_id,0) dept FROM workflows ORDER BY sort_order,name,id')->fetchAll();
    // Only statuses that belong to a workflow can route: the routing target
    // must be a member of the picked workflow (the validator refuses the
    // rest), so the parentless classic statuses offer nothing here.
    $messengerStatuses = $pdo->query(
        'SELECT s.id, s.name, ws.workflow_id FROM statuses s'
        . ' JOIN workflow_statuses ws ON ws.status_id = s.id'
        . ' ORDER BY s.sort_order, s.id'
    )->fetchAll();
    // Connector defaults (#61, v4 item 3): the default ticket type picker
    // lists the catalog grouped by department (the #44 department scope -
    // the validator pins the pick to the account's own department), and the
    // notification sender picker lists the other accounts. The sender
    // mapping needs the board's users and the saved account's mappings.
    // #66 reconcile (creator decision 2026-12-07, option (a)): the notify
    // target is a MAPPED SENDER row - the ping goes to that mapped sender
    // through that sender's account (section 6), which is the row the #66
    // notify helper joins (messenger_senders). The picker lists the mapped
    // senders with the account each one rides.
    $messengerSendersForNotify = $pdo->query('SELECT ss.id, ss.account_id, ss.address, a.name AS account_name, a.adapter FROM messenger_senders ss JOIN messenger_accounts a ON a.id = ss.account_id ORDER BY ss.address, ss.id')->fetchAll();
    $messengerSenderUsers = $pdo->query('SELECT id, display_name FROM users ORDER BY display_name, id')->fetchAll();
    $messengerSenders = $isCreate ? [] : tb_messenger_senders_for($pdo, $messengerId);
    render_header($isCreate ? 'New messenger account' : 'Edit messenger account',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0"><?= $isCreate ? 'New messenger account' : 'Edit messenger account' ?></h1><div class="muted">One adapter account with its credentials and the department → workflow → start status routing</div></div><a class="btn btn-outline-secondary" href="?page=messenger">Back to accounts</a></div>
    <?php if(!$isCreate): // #70 (v4 item 16): the connection status block - the test action and the poll controller (#69) write the row; the display never carries a credential byte. ?>
    <div class="card p-4 mb-4"><h2 class="h5">Connection status</h2><p class="small muted mb-2">The last connect result and the last poll of this account. Run the test against the stored credentials - the failure names its reason, never a secret.</p><div class="small"><strong>Last connect:</strong> <?php if($account['last_connect_ok']===null): ?><span class="muted">never tested</span><?php elseif((int)$account['last_connect_ok']===1): ?><span class="badge text-bg-success">OK</span><?php else: ?><span class="badge text-bg-danger">FAILED</span><?php endif; ?><?= !empty($account['last_connect_at']) ? ' <span class="muted">'.h(tb_ago((int)$account['last_connect_at'])).'</span>' : '' ?> <strong class="ms-3">Last poll:</strong> <?= !empty($account['last_poll_at']) ? h(tb_ago((int)$account['last_poll_at'])) : '<span class="muted">never polled</span>' ?></div><form method="post" class="mt-2"><?=csrf_field()?><input type="hidden" name="action" value="test_messenger_connection"><input type="hidden" name="id" value="<?=$messengerId?>"><button class="btn btn-outline-primary">Test connection</button></form></div>
    <?php endif; ?>
    <div class="card p-4"><h2 class="h4"><?= $isCreate ? 'Create messenger account' : 'Edit messenger account' ?></h2>
    <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="save_messenger_account"><input type="hidden" name="id" value="<?=$messengerId?>">
        <div class="row g-3 mb-2">
            <div class="col-md-6"><label class="form-label" for="messenger-name">Account name <?=tb_help('A label for the admins - contact@example.com to Marketing, support@ to Operations. The name is unique across the board\'s messenger accounts.')?></label><input class="form-control" name="name" id="messenger-name" maxlength="120" value="<?=h(tb_form_kept('name', (string)($account['name'] ?? '')))?>" required></div>
            <div class="col-md-6"><label class="form-label" for="messenger-adapter">Adapter type <?=tb_help('Which messenger service this account speaks. The type decides which credential fields the form offers and the validation requires - the registry in src/messenger.php is the single source of both.')?></label><select class="form-select" name="adapter" id="messenger-adapter"><?php foreach($messengerTypes as $typeKey => $typeSpec): ?><option value="<?=h($typeKey)?>" <?=$currentAdapter===$typeKey?'selected':''?>><?=h($typeSpec['label'])?></option><?php endforeach; ?></select></div>
        </div>
        <div class="form-check mb-3"><input class="form-check-input" type="checkbox" value="1" id="messenger-enabled" name="enabled" <?=tb_form_kept_checked('enabled', (bool)($account['enabled'] ?? true))?'checked':''?>><label class="form-check-label" for="messenger-enabled">Enabled - the pipelines may use this account</label></div>
        <div class="form-check mb-3"><input class="form-check-input" type="checkbox" value="1" id="messenger-accept" name="accept_outsiders" <?=tb_form_kept_checked('accept_outsiders', (bool)($account['accept_outsiders'] ?? true))?'checked':''?>><label class="form-check-label" for="messenger-accept">Accept outsiders (#61) - a message from an unmapped address may open a ticket through this account (intake). Off = the poller ignores everyone not mapped below; the routing chain becomes optional (an outbound-only account, e.g. the notification sender of the admin notification).</label></div>
        <?php foreach($messengerTypes as $typeKey => $typeSpec): ?>
        <fieldset data-messenger-adapter-panel="<?=h($typeKey)?>" class="mb-3"><legend class="h6 mb-2"><?=h($typeSpec['label'])?> credentials</legend><div class="row"><?=tb_messenger_credentials_fields_html($typeKey, $messengerValues)?></div></fieldset>
        <?php endforeach; ?>
        <h2 class="h6 mt-4 mb-2">Routing</h2>
        <p class="small muted mb-3">Where a connector message on this account lands: the department's workflow, at the status new tasks start in (the Start default flag, or the workflow's first column). Pick the department first - the workflow and status options narrow to what actually matches.</p>
        <div class="row g-3 mb-3">
            <div class="col-md-4"><label class="form-label" for="messenger-department">Department</label><select class="form-select" name="department_id" id="messenger-department" data-tb-scope="department"><option value="">- pick a department -</option><?php foreach($messengerDepartments as $mdRow): ?><option value="<?=$mdRow['id']?>" <?=tb_form_kept('department_id', (string)($account['department_id'] ?? ''))===(string)$mdRow['id']?'selected':''?>><?=h((string)$mdRow['name'])?></option><?php endforeach; ?></select></div>
            <div class="col-md-4"><label class="form-label" for="messenger-workflow">Workflow</label><select class="form-select" name="workflow_id" id="messenger-workflow" data-tb-scope="workflow"><option value="">- pick a workflow -</option><?php foreach($messengerWorkflows as $mwRow): ?><option value="<?=$mwRow['id']?>" data-dept="<?=$mwRow['dept']?>" <?=tb_form_kept('workflow_id', (string)($account['workflow_id'] ?? ''))===(string)$mwRow['id']?'selected':''?>><?=h((string)$mwRow['name'])?></option><?php endforeach; ?></select></div>
            <div class="col-md-4"><label class="form-label" for="messenger-status">Start status</label><select class="form-select" name="start_status_id" id="messenger-status" data-tb-scope="status"><option value="">- pick a start status -</option><?php foreach($messengerStatuses as $msRow): ?><option value="<?=$msRow['id']?>" data-wf="<?=$msRow['workflow_id']?>" <?=tb_form_kept('start_status_id', (string)($account['start_status_id'] ?? ''))===(string)$msRow['id']?'selected':''?>><?=h((string)$msRow['name'])?></option><?php endforeach; ?></select></div>
        </div>
        <h2 class="h6 mt-4 mb-2">Connector defaults</h2>
        <p class="small muted mb-3">Optional per-account settings - empty by default, then nothing changes. The default ticket type is what a routed ticket carries (it must belong to the account's workflow); the notification sender is the mapped sender (riding its account) that the admin notification for this account's new tickets is sent to (#66).</p>
        <div class="row g-3 mb-3">
            <div class="col-md-6"><label class="form-label" for="messenger-default-type">Default ticket type</label><select class="form-select" name="default_ticket_type_id" id="messenger-default-type"><option value="">- none -</option><?php foreach (ticket_types_all_grouped($pdo) as $tbMsgTtGroup): ?><optgroup label="<?=h((string)$tbMsgTtGroup['department'])?>"><?php foreach ($tbMsgTtGroup['types'] as $mtRow): ?><option value="<?=$mtRow['id']?>" <?=tb_form_kept('default_ticket_type_id', (string)($account['default_ticket_type_id'] ?? ''))===(string)$mtRow['id']?'selected':''?>><?=h((string)$mtRow['name'])?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></div>
            <div class="col-md-6"><label class="form-label" for="messenger-notify">Notification sender</label><select class="form-select" name="notify_sender_id" id="messenger-notify"><option value="">- none -</option><?php foreach ($messengerSendersForNotify as $mnRow): if ((int)$mnRow['account_id']===$messengerId) continue; ?><option value="<?=$mnRow['id']?>" <?=tb_form_kept('notify_sender_id', (string)($account['notify_sender_id'] ?? ''))===(string)$mnRow['id']?'selected':''?>><?=h((string)$mnRow['address'])?> &rarr; <?=h((string)$mnRow['account_name'])?> (<?=h((string)$mnRow['adapter'])?>)</option><?php endforeach; ?></select></div>
        </div>
        <button class="btn btn-primary">Save account</button> <a class="btn btn-outline-secondary" href="?page=messenger">Cancel</a>
        <?php if ($isCreate): ?><p class="small muted mt-3">Save the account first to map its senders.</p><?php endif; ?>
    </form>
    </div>
    <?php if(!$isCreate): // Sender mapping renders as its own card, a sibling of the account form and never a child of it: the HTML parser closes an open <form> at the first nested form open tag, so the remove/add forms nested here detached the Save account button that followed - the button submitted nothing (task #85). One form per surface; the remove/add actions keep their own endpoints and scope. ?>
    <div class="card p-4 mt-4"><h2 class="h5">Sender mapping</h2>
        <p class="small muted mb-2">External address or Telegram chat id &rarr; the board user it acts as. A mapped sender is a known correspondent: the follow-ups (#64) reply to it and the admin commands (#67) trust it; an unmapped sender only opens tickets while "Accept outsiders" is on.</p>
        <?php foreach ($messengerSenders as $msSender): ?>
        <div class="d-flex justify-content-between align-items-center border-bottom py-2"><span><code><?=h((string)$msSender['address'])?></code> &rarr; <?=h((string)($msSender['user_display_name'] ?? 'Deleted user'))?></span><form method="post" class="d-inline" onsubmit="return confirm('Remove this sender mapping?')"><?=csrf_field()?><input type="hidden" name="action" value="delete_messenger_sender"><input type="hidden" name="id" value="<?=$messengerId?>"><input type="hidden" name="sender_id" value="<?=$msSender['id']?>"><button class="btn btn-sm btn-outline-danger">Remove</button></form></div>
        <?php endforeach; if (!$messengerSenders): ?><div class="small muted mb-2">No senders mapped yet.</div><?php endif; ?>
        <form method="post" class="row g-2 align-items-end mt-1"><?=csrf_field()?><input type="hidden" name="action" value="add_messenger_sender"><input type="hidden" name="id" value="<?=$messengerId?>"><div class="col-md-5"><label class="form-label" for="sender-address">Address or chat id</label><input class="form-control" name="address" id="sender-address" maxlength="255" placeholder="contact@example.com or -1001234567890"></div><div class="col-md-4"><label class="form-label" for="sender-user">Maps to board user</label><select class="form-select" name="user_id" id="sender-user"><?php foreach ($messengerSenderUsers as $msuRow): ?><option value="<?=$msuRow['id']?>"><?=h((string)$msuRow['display_name'])?></option><?php endforeach; ?></select></div><div class="col-md-3"><button class="btn btn-outline-primary">Map sender</button></div></form>
    </div>
    <?php endif; ?>
    <?=tb_scope_chain_script()?>
    <script>
    // The adapter switch: only the picked type's credential fieldset stays
    // visible and enabled - the browser posts only those fields, so the
    // server's strict unknown-setting check never sees a field the visitor
    // could not have meant. No dependencies beyond the DOM.
    (function(){
        var sel = document.getElementById('messenger-adapter');
        if (!sel) return;
        function apply() {
            var v = sel.value;
            document.querySelectorAll('[data-messenger-adapter-panel]').forEach(function(panel) {
                var show = panel.getAttribute('data-messenger-adapter-panel') === v;
                panel.hidden = !show;
                panel.querySelectorAll('input,select,textarea').forEach(function(input) { input.disabled = !show; });
            });
        }
        sel.addEventListener('change', apply);
        apply();
    })();
    </script>
    <?php render_footer(); exit;
}

// ---- Activity status periods (#34) ---------------------------------------------------------
// The admin-facing settings page for the dot next to user names: which age
// period renders as which colour or character. One fixed-width form (five
// rows, unused rows dropped on save) keeps the page JavaScript-free, like
// the rest of the admin pages.
if ($page==='presence') {
    $tbMe=(int)user()['id'];
    $tbAdmin=is_admin();
    if (!$tbAdmin && !tb_presence_can_view_own($pdo,$tbMe)) { http_response_code(403); exit('Forbidden.'); }
    $tbPs=tb_presence_settings($pdo);
    $tbTz=new DateTimeZone($tbPs['timezone']);
    $reqUser=(int)($_GET['user'] ?? 0);
    if (!$tbAdmin) {
        if ($reqUser!==0 && $reqUser!==$tbMe) { http_response_code(403); exit('Forbidden.'); }
        $reqUser=$tbMe;
    }
    $tbStrict=isset($_GET['mode']) ? $_GET['mode']==='strict' : $tbPs['mode']==='strict';
    $per=tb_presence_period((string)($_GET['preset'] ?? '7d'), isset($_GET['from'])?(string)$_GET['from']:null, isset($_GET['to'])?(string)$_GET['to']:null, $tbTz);
    $tbDays=tb_presence_days_between($per['from'],$per['to'],$tbTz);
    $tbUsers=user_options($pdo);
    $tbNames=[]; foreach ($tbUsers as $tu) $tbNames[(int)$tu['id']]=$tu;
    if ($reqUser!==0 && !isset($tbNames[$reqUser])) { http_response_code(404); exit('User not found.'); }
    $fmt=fn(int $ts, string $f='M j, H:i'): string => (new DateTimeImmutable('@'.$ts))->setTimezone($tbTz)->format($f);
    render_header('Online time',$config,$error);
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3"><div><h1 class="h3 mb-0">Online time<?=$reqUser?' &middot; '.h($tbNames[$reqUser]['display_name']):''?></h1><p class="muted small mb-0"><?=h($per['label'])?>: <?=h($per['from'])?><?=$per['from']!==$per['to']?' &ndash; '.h($per['to']):''?> &middot; days and times in <?=h($tbPs['timezone'])?> &middot; <?=$tbStrict?'strict mode (only real input)':'standard mode (idle gaps up to '.(int)$tbPs['gap_minutes'].' min filled once the user moves again)'?></p></div></div>
    <?php if (!tb_presence_ready($pdo)): ?><div class="alert alert-danger">The online time tables could not be created automatically. Open Administration &gt; Software updates to see the migration error, or run migrations/20261206120000-presence-tracking.sql once in phpMyAdmin.</div><?php endif; ?>
    <?php if (!$tbPs['enabled']): ?><div class="alert alert-warning">Tracking is switched off, so no new time is being recorded.<?=$tbAdmin?' <a href="?page=activity_settings">Change it</a>.':''?></div><?php endif; ?>
    <form method="get" class="card p-3 mb-3"><input type="hidden" name="page" value="presence"><div class="row g-2 align-items-end">
        <div class="col-md-3"><label class="form-label small mb-1">Period</label><select class="form-select form-select-sm" name="preset"><?php foreach (['today'=>'Today','yesterday'=>'Yesterday','7d'=>'Last 7 days','30d'=>'Last 30 days','week'=>'This week','lastweek'=>'Last week','custom'=>'Custom'] as $pk=>$pl): ?><option value="<?=h($pk)?>" <?=$per['preset']===$pk?'selected':''?>><?=h($pl)?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small mb-1">From (custom)</label><input type="date" class="form-control form-control-sm" name="from" value="<?=h($per['from'])?>"></div>
        <div class="col-md-2"><label class="form-label small mb-1">To (custom)</label><input type="date" class="form-control form-control-sm" name="to" value="<?=h($per['to'])?>"></div>
        <?php if ($tbAdmin): ?><div class="col-md-3"><label class="form-label small mb-1">User</label><select class="form-select form-select-sm" name="user"><option value="0">All users</option><?php foreach ($tbUsers as $tu): ?><option value="<?=(int)$tu['id']?>" <?=$reqUser===(int)$tu['id']?'selected':''?>><?=h($tu['display_name'])?></option><?php endforeach; ?></select></div><?php endif; ?>
        <div class="col-md-2"><label class="form-label small mb-1">Counting</label><select class="form-select form-select-sm" name="mode"><option value="standard" <?=!$tbStrict?'selected':''?>>Standard</option><option value="strict" <?=$tbStrict?'selected':''?>>Strict</option></select></div>
        <div class="col-12"><button class="btn btn-sm btn-primary">Show</button></div>
    </div></form>
    <?php if ($reqUser===0):
        $rep=tb_presence_report($pdo, array_keys($tbNames), $per['from'], $per['to'], $tbStrict, $tbPs);
        $rows=[];
        foreach ($tbNames as $uid=>$tu) {
            $d=$rep[$uid] ?? [];
            $tot=(int)array_sum(array_column($d,'seconds'));
            $rows[]=['u'=>$tu,'total'=>$tot,'days'=>count($d),'first'=>$d?min(array_column($d,'first')):0,'last'=>$d?max(array_column($d,'last')):0];
        }
        usort($rows,fn($a,$b)=>[$b['total'],$a['u']['display_name']] <=> [$a['total'],$b['u']['display_name']]);
        ?>
        <div class="card p-3"><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>User</th><th>Active time</th><th>Active days</th><th>Avg / active day</th><th>First seen</th><th>Last seen</th><th></th></tr></thead><tbody>
        <?php foreach ($rows as $r): ?><tr><td class="fw-semibold"><?=tb_user_with_activity($r['u'])?></td><td><?=h(tb_presence_duration($r['total']))?></td><td><?=(int)$r['days']?> / <?=count($tbDays)?></td><td><?=$r['days']?h(tb_presence_duration(intdiv($r['total'],$r['days']))):'&mdash;'?></td><td class="small"><?=$r['first']?h($fmt($r['first'])):'&mdash;'?></td><td class="small"><?=$r['last']?h($fmt($r['last'])):'&mdash;'?></td><td><a class="btn btn-sm btn-outline-secondary" href="?page=presence&amp;user=<?=(int)$r['u']['id']?>&amp;preset=<?=h($per['preset'])?>&amp;from=<?=h($per['from'])?>&amp;to=<?=h($per['to'])?>&amp;mode=<?=$tbStrict?'strict':'standard'?>">Details</a></td></tr><?php endforeach; ?>
        </tbody></table></div></div>
    <?php else:
        $rep=(tb_presence_report($pdo,[$reqUser],$per['from'],$per['to'],$tbStrict,$tbPs)[$reqUser] ?? []);
        $tot=(int)array_sum(array_column($rep,'seconds'));
        $maxDay=max(1,$rep?max(array_column($rep,'seconds')):1);
        $dayParam=isset($_GET['day'])&&tb_presence_valid_day((string)$_GET['day'])?(string)$_GET['day']:'';
        $qs=fn(array $extra=[]): string => '?'.http_build_query(array_merge(['page'=>'presence','user'=>$tbAdmin?$reqUser:null,'preset'=>$per['preset'],'from'=>$per['from'],'to'=>$per['to'],'mode'=>$tbStrict?'strict':'standard'],$extra));
        ?>
        <div class="row g-3 mb-3">
            <div class="col-md-3"><div class="card p-3"><div class="muted small">Active time</div><div class="h4 mb-0"><?=h(tb_presence_duration($tot))?></div></div></div>
            <div class="col-md-3"><div class="card p-3"><div class="muted small">Active days</div><div class="h4 mb-0"><?=count($rep)?> / <?=count($tbDays)?></div></div></div>
            <div class="col-md-3"><div class="card p-3"><div class="muted small">Average per active day</div><div class="h4 mb-0"><?=$rep?h(tb_presence_duration(intdiv($tot,count($rep)))):'&mdash;'?></div></div></div>
            <div class="col-md-3"><div class="card p-3"><div class="muted small">Longest day</div><div class="h4 mb-0"><?=h(tb_presence_duration($rep?max(array_column($rep,'seconds')):0))?></div></div></div>
        </div>
        <div class="card p-3 mb-3"><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Day</th><th style="width:40%">Active time</th><th>Sessions</th><th>First seen</th><th>Last seen</th><th></th></tr></thead><tbody>
        <?php foreach (array_reverse($tbDays) as $dy): $st=$rep[$dy] ?? null; ?><tr<?=$dayParam===$dy?' class="table-active"':''?>><td class="text-nowrap"><?=h($dy)?> <span class="muted small"><?=h((new DateTimeImmutable($dy,$tbTz))->format('D'))?></span></td><td><div class="d-flex align-items-center gap-2"><div class="progress flex-grow-1" style="height:1rem"><div class="progress-bar" role="progressbar" style="width:<?=$st?round($st['seconds']*100/$maxDay,1):0?>%"></div></div><span class="small text-nowrap" style="min-width:4.5rem"><?=h(tb_presence_duration((int)($st['seconds'] ?? 0)))?></span></div></td><td><?=(int)($st['sessions'] ?? 0)?></td><td class="small"><?=$st?h($fmt($st['first'],'H:i')):'&mdash;'?></td><td class="small"><?=$st?h($fmt($st['last'],'H:i')):'&mdash;'?></td><td><?php if ($st): ?><a class="btn btn-sm btn-outline-secondary" href="<?=h($qs(['day'=>$dy]))?>">Timeline</a><?php endif; ?></td></tr><?php endforeach; ?>
        </tbody></table></div></div>
        <?php if ($dayParam!==''):
            $spans=tb_presence_day_spans($pdo,$reqUser,$dayParam,$tbStrict,$tbPs);
            $ds=tb_presence_day_start($dayParam,$tbTz); $de=tb_presence_day_start(tb_presence_add_days($dayParam,1,$tbTz),$tbTz); $len=max(1,$de-$ds);
            ?>
            <div class="card p-3"><h2 class="h6">Timeline &middot; <?=h($dayParam)?></h2>
            <?php if (!$spans): ?><p class="muted small mb-0">No detailed minutes are stored for this day (the raw minutes were purged after the retention period; the daily total above is kept).</p>
            <?php else: ?>
            <div class="position-relative rounded bg-body-secondary" style="height:28px"><?php foreach ($spans as $sp): ?><div class="position-absolute top-0 bottom-0 bg-primary rounded" style="left:<?=round(($sp[0]-$ds)*100/$len,3)?>%;width:<?=max(0.25,round(($sp[1]-$sp[0])*100/$len,3))?>%" title="<?=h($fmt($sp[0],'H:i').' – '.$fmt($sp[1],'H:i'))?>"></div><?php endforeach; ?></div>
            <div class="d-flex justify-content-between muted small mt-1"><?php foreach ([0,6,12,18,24] as $hr): ?><span><?=sprintf('%02d:00',$hr%24)?></span><?php endforeach; ?></div>
            <ul class="small mt-2 mb-0"><?php foreach ($spans as $sp): ?><li><?=h($fmt($sp[0],'H:i'))?> &ndash; <?=h($fmt($sp[1],'H:i'))?> (<?=h(tb_presence_duration($sp[1]-$sp[0]))?>)</li><?php endforeach; ?></ul>
            <?php endif; ?></div>
        <?php endif; ?>
    <?php endif; ?>
    <?php render_footer(); exit;
}

if ($page==='activity_settings') {
    if (!is_admin()) { http_response_code(403); exit('Forbidden.'); }
    $levels = tb_activity_levels_current();
    $loggedOut = tb_logged_out_indicator_current();
    $styleOptions = [
        'color:green' => 'Dot - green',
        'color:yellow' => 'Dot - yellow',
        'color:red' => 'Dot - red',
        'color:grey' => 'Dot - grey',
        'character' => 'Custom character',
    ];
    // The logged-out indicator shares the period styles plus the disable
    // choice (#106): the built-in default is the grey empty circle, and the
    // empty style switches the feature off (signed-out users keep showing
    // their plain activity dot).
    $loggedOutStyleValue = $loggedOut === null ? '' : (($loggedOut['character'] ?? null) !== null ? 'character' : 'color:' . ($loggedOut['color'] ?? 'grey'));
    render_header('Activity status periods',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Activity status periods</h1><div class="muted">Which time period next to user names renders as which colour or character</div></div><a class="btn btn-outline-secondary" href="?page=admin">Back to administration</a></div>
    <div class="card p-4 mb-4"><h2 class="h5">Current legend</h2><p class="small muted mb-2">These are the periods in effect right now, freshest on the left, longest gone on the right:</p><p class="mb-0"><?php foreach($levels as $i=>$lvl): ?><span class="me-3 text-nowrap"><?=tb_activity_dot_for_bucket((int)$i, $levels)?> <span class="small"><?=h(tb_activity_level_title((int)$i, $levels))?></span></span><?php endforeach; ?></p></div>
    <div class="card p-4"><h2 class="h5">Periods</h2><p class="small muted">List the periods in order: a user falls into the first period whose upper bound still covers how long ago they were last seen. Every period shows a coloured dot or a short character, solid or hollow: untick <em>Filled</em> to render the hollow circle &quot;&#9675;&quot; in the period&rsquo;s colour; the ticked default renders the solid dot &quot;&#9679;&quot;. Leave the minute bound of the last period empty to mean &quot;forever&quot;, and clear a row completely to remove that period.</p>
    <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="save_activity_levels">
    <div class="table-responsive"><table class="table align-middle"><thead><tr><th style="width:2rem">#</th><th style="width:14rem">Up to (minutes ago)</th><th style="width:16rem">Shows</th><th style="width:6rem">Filled</th><th>Character (for &quot;Custom character&quot;)</th></tr></thead><tbody><?php for($i=0;$i<5;$i++): $lvl=$levels[$i]??null; $minutesValue=($lvl!==null&&($lvl['until_minutes']??null)!==null)?(string)(int)$lvl['until_minutes']:''; $styleValue=($lvl!==null&&($lvl['character']??null)!==null)?'character':(($lvl!==null&&($lvl['color']??null)!==null)?'color:'.$lvl['color']:''); $filledChecked=$lvl!==null&&($lvl['color']??null)!==null&&tb_activity_style_filled($lvl); ?><tr><td><?=$i+1?></td><td><label class="visually-hidden" for="lvl-minutes-<?=$i?>">Upper bound of period <?=$i+1?> in minutes</label><input class="form-control" type="number" min="1" max="525600" id="lvl-minutes-<?=$i?>" name="levels[minutes][]" value="<?=$minutesValue?>" placeholder="<?=$i===4?'':'1-525600 or empty on the last period'?>"></td><td><label class="visually-hidden" for="lvl-style-<?=$i?>">Style of period <?=$i+1?></label><select class="form-select" id="lvl-style-<?=$i?>" name="levels[style][]"><option value="">- unused -</option><?php foreach($styleOptions as $sv=>$sl): ?><option value="<?=h($sv)?>" <?=$styleValue===$sv?'selected':''?>><?=h($sl)?></option><?php endforeach; ?></select></td><td><div class="form-check"><input type="hidden" name="levels[filled][<?=$i?>]" value="0"><input class="form-check-input" type="checkbox" value="1" id="lvl-filled-<?=$i?>" name="levels[filled][<?=$i?>]" <?=$filledChecked?'checked':''?>><label class="form-check-label small" for="lvl-filled-<?=$i?>">Filled</label></div></td><td><label class="visually-hidden" for="lvl-character-<?=$i?>">Character of period <?=$i+1?></label><input class="form-control" id="lvl-character-<?=$i?>" name="levels[character][]" maxlength="3" value="<?=h($lvl['character']??'')?>"></td></tr><?php endfor; ?></tbody></table></div>
    <button class="btn btn-primary">Save periods</button>
    </form>
    <form method="post" class="d-inline"><?=csrf_field()?><input type="hidden" name="action" value="reset_activity_levels"><button class="btn btn-outline-danger" onclick="return confirm('Reset the periods to the built-in defaults?')">Reset to defaults</button></form>
    <p class="small muted mt-3">Saved periods take effect immediately for every user of the board. Resetting removes the stored list and restores the built-in 15-minute / 60-minute traffic light.</p></div>
    <div class="card p-4 mb-4"><h2 class="h5">Logged-out indicator</h2><p class="small muted mb-2">Users who signed out through the board&rsquo;s own sign-out button show this instead of their activity dot - never both - until they sign back in. A session that quietly expires does not count as a sign-out, so an idle user keeps ageing through the periods above.</p>
    <p class="mb-3"><span class="me-2">Rendered now for a signed-out user:</span><?=$loggedOut === null ? '<span class="small muted">nothing - the feature is disabled</span>' : tb_logged_out_dot($loggedOut)?></p>
    <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="save_logged_out_indicator">
    <div class="row align-items-end"><div class="col-md-3 mb-2"><label class="form-label" for="lo-style">Shows</label><select class="form-select" id="lo-style" name="style"><?php foreach($styleOptions as $sv=>$sl): ?><option value="<?=h($sv)?>" <?=$loggedOutStyleValue===$sv?'selected':''?>><?=h($sl)?></option><?php endforeach; ?><option value="" <?=$loggedOut===null?'selected':''?>>- disabled (always the activity dot) -</option></select></div><div class="col-md-3 mb-2"><div class="form-check"><input type="hidden" name="filled" value="0"><input class="form-check-input" type="checkbox" value="1" id="lo-filled" name="filled" <?=$loggedOut!==null&&($loggedOut['color']??null)!==null&&tb_activity_style_filled($loggedOut)?'checked':''?>><label class="form-check-label" for="lo-filled">Filled <?=tb_help('Solid dot ● or hollow circle ○')?></label></div></div><div class="col-md-3 mb-2"><label class="form-label" for="lo-character">Character (for &quot;Custom character&quot;)</label><input class="form-control" id="lo-character" name="character" maxlength="3" value="<?=h($loggedOut['character']??'')?>"></div><div class="col-md-3 mb-2"><button class="btn btn-primary">Save logged-out indicator</button></div></div>
    <p class="small muted mb-0 mt-2">Every colour renders solid (&#9679;) by default; untick <em>Filled</em> for the hollow circle &#9675; in that colour - the grey choice keeps its hollow circle unless you tick <em>Filled</em>, which is the grey solid dot. Any 1-3 character glyph works too - pick &quot;Custom character&quot; and type it. Saving without a colour or character (empty custom field) is rejected; the built-in default when nothing is stored is the grey hollow circle.</p>
    </form></div>
    <?php $tbPsCard=tb_presence_settings($pdo); ?>
    <div class="card p-4 mt-4"><h2 class="h5 mb-1">Online time tracking</h2><p class="small muted mb-3">Records a minute whenever a user really does something (clicks, types, scrolls, submits). A tab left open adds nothing. Reports live under <a href="?page=presence">Online time</a>; a regular user only sees their own report when you switch that on on their Edit user page. The cron call (?page=cronjob) rolls closed days up into daily totals and purges old raw minutes.</p>
    <form method="post" action="?page=activity_settings" class="row g-3"><?=csrf_field()?><input type="hidden" name="action" value="save_presence_settings">
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="enabled" value="1" id="presEnabled" <?=$tbPsCard['enabled']?'checked':''?>><label class="form-check-label" for="presEnabled">Track online time</label></div></div>
        <div class="col-md-3"><label class="form-label">Default counting <?=tb_help('Standard fills an idle gap once the user moves again; strict counts only minutes with a real input. Every report can switch between the two.')?></label><select class="form-select" name="mode"><option value="standard" <?=$tbPsCard['mode']==='standard'?'selected':''?>>Standard</option><option value="strict" <?=$tbPsCard['mode']==='strict'?'selected':''?>>Strict</option></select></div>
        <div class="col-md-3"><label class="form-label">Fill gaps up to (minutes) <?=tb_help('Standard mode: when a user moves again after being idle for at most this many minutes, the idle stretch counts as active. Longer breaks never count.')?></label><input class="form-control" type="number" min="1" max="30" name="gap_minutes" value="<?=(int)$tbPsCard['gap_minutes']?>"></div>
        <div class="col-md-3"><label class="form-label">Keep raw minutes (days) <?=tb_help('Empty keeps them forever. Daily totals are always kept; the per-day timeline needs the raw minutes.')?></label><input class="form-control" type="number" min="1" max="3650" name="retention_days" placeholder="forever" value="<?=$tbPsCard['retention_days']===null?'':(int)$tbPsCard['retention_days']?>"></div>
        <div class="col-md-3"><label class="form-label">Timezone of the days <?=tb_help('Days are calendar days in this timezone. Changing it only affects days that were not rolled up yet.')?></label><select class="form-select" name="timezone"><?php foreach (DateTimeZone::listIdentifiers() as $tbZ): ?><option value="<?=h($tbZ)?>" <?=$tbPsCard['timezone']===$tbZ?'selected':''?>><?=h($tbZ)?></option><?php endforeach; ?></select></div>
        <div class="col-12"><button class="btn btn-primary">Save online time settings</button></div>
    </form></div>
    <?php render_footer(); exit;
}

if ($page==='user' && is_admin()) {
    $id=(int)($_GET['id']??0);
    $s=$pdo->prepare('SELECT id,username,display_name,role,created_at,superior_id,max_active_tasks FROM users WHERE id=?'); $s->execute([$id]); $u=$s->fetch();
    if(!$u){ http_response_code(404); exit('User not found.'); }
    // Worker pool predefined (#147 WP-T3): the four optional scope sets the
    // edited account carries (each empty = all) and the pick lists the form
    // offers. The STATUS options follow the EDITED account's visibility rule
    // (the #52 rule applied to the account being edited, not the viewing
    // admin): an administrator sees every status, a non-admin sees the
    // statuses of the workflows filed under their assigned departments. The
    // workflow pick is a courtesy filter - it lists every workflow (the save
    // re-validates every scope id server-side regardless).
    $tbEdScopes=tb_user_scopes($pdo,(int)$u['id']);
    $tbEdProjects=$pdo->query('SELECT id,name FROM projects ORDER BY name')->fetchAll();
    $tbEdWorkflows=workflow_options($pdo);
    if ($u['role']==='admin') {
        $tbEdStatuses=all_statuses($pdo);
    } else {
        $tbEdWf=$pdo->prepare('SELECT department_id FROM user_departments WHERE user_id=?'); $tbEdWf->execute([(int)$u['id']]);
        $tbEdMine=array_map('intval',$tbEdWf->fetchAll(PDO::FETCH_COLUMN));
        if ($tbEdMine) {
            $ph=implode(',',array_fill(0,count($tbEdMine),'?'));
            $tbEdStatuses=$pdo->prepare("SELECT s.id,s.name FROM statuses s JOIN workflow_statuses ws ON ws.status_id=s.id WHERE ws.workflow_id IN ($ph) GROUP BY s.id, s.name ORDER BY MIN(s.sort_order), s.id"); $tbEdStatuses->execute($tbEdMine);
            $tbEdStatuses=$tbEdStatuses->fetchAll();
        } else {
            $tbEdStatuses=[];
        }
    }
    render_header('Edit user',$config,$error); ?>
    <div class="row justify-content-center"><div class="col-md-6"><div class="card p-4"><h2 class="h4">Edit user</h2><p class="muted small mb-3">Account created <?=h(tb_ago($u['created_at']))?>.</p><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="edit_user"><input type="hidden" name="id" value="<?=$u['id']?>"><div class="mb-3"><label class="form-label">Username</label><input class="form-control" name="username" maxlength="80" value="<?=h($u['username'])?>" required></div><div class="mb-3"><label class="form-label">Display name</label><input class="form-control" name="display_name" maxlength="120" value="<?=h($u['display_name'])?>" required></div><div class="mb-3"><label class="form-label">Role <?=tb_help('#188: the manager tier runs the workspace config (workflows, departments, projects, templates, know-hows) without the administration pages; at least one administrator must remain on the board.')?></label><select class="form-select" name="role"><option value="user" <?=$u['role']==='user'?'selected':''?>>User</option><option value="manager" <?=$u['role']==='manager'?'selected':''?>>Manager</option><option value="admin" <?=$u['role']==='admin'?'selected':''?>>Administrator</option></select></div><div class="mb-3"><label class="form-label">Superior <?=tb_help('User hierarchy (#12): the account this user reports to. The picker never offers the user themself, anyone in their own subtree (a pick there would loop the tree) or a blocked account.')?></label><select class="form-select" name="superior_id"><option value="">No superior</option><?php foreach (tb_user_superior_options($pdo, (int)$u['id']) as $tbSupOpt): ?><option value="<?=$tbSupOpt['id']?>" <?=$u['superior_id']!==null&&(int)$u['superior_id']===(int)$tbSupOpt['id']?'selected':''?>><?=h($tbSupOpt['display_name'])?></option><?php endforeach; ?></select></div><div class="mb-3"><label class="form-label">Max active tasks <?=tb_help('#99: workflow automation - the highest number of tasks this account may hold at once. The auto-assignment pool treats a user whose active load is below this as free to pick up queued work. Whole number, 1-100; a fresh account starts with 1.')?></label><input class="form-control" type="number" name="max_active_tasks" min="1" max="100" step="1" value="<?=h((string)($u['max_active_tasks'] ?? 1))?>" required></div><div class="mb-3"><label class="form-label">Departments <?=tb_help('#52: the departments the account is assigned to - the task create/edit forms offer only the assigned departments\' workflows to a non-admin user; administrators see everything regardless. Untick every box to clear the assignments.')?></label><div class="border rounded p-2" style="max-height:8rem;overflow-y:auto"><?php /* #52: the EDITED account's own assignment pre-ticks the boxes - user_department_ids() reads the signed-in viewer, which would render the admin's picks instead. */ $tbUdMine=$pdo->prepare('SELECT department_id FROM user_departments WHERE user_id=?'); $tbUdMine->execute([(int)$u['id']]); $tbUdMine=array_map('intval', $tbUdMine->fetchAll(PDO::FETCH_COLUMN)); foreach(all_departments($pdo) as $tbUd): ?><div class="form-check"><input class="form-check-input" type="checkbox" name="departments[]" value="<?=$tbUd['id']?>" id="ude-<?=$tbUd['id']?>" <?=in_array((int)$tbUd['id'],$tbUdMine,true)?'checked':''?>><label class="form-check-label" for="ude-<?=$tbUd['id']?>"><?=h((string)$tbUd['name'])?></label></div><?php endforeach; if(!all_departments($pdo)): ?><div class="small muted">No departments yet.</div><?php endif; ?></div></div><div class="mb-3"><label class="form-label">Worker pool scopes <?=tb_help('#147: the optional per-scope-type assignments the auto worker pool resolves through. Every list is OPTIONAL and multi-select - leaving a list empty means "all": the account matches every department / project / workflow / status of that type when a status\'s auto pool resolves. Picking entries narrows the account to exactly those. The pool only applies where a status has no explicit worker pool (#99).')?></label>
<div class="row g-2"><?php foreach ([['department','Departments',all_departments($pdo),'scope_departments'],['project','Projects',$tbEdProjects,'scope_projects'],['workflow','Workflows',$tbEdWorkflows,'scope_workflows'],['status','Statuses',$tbEdStatuses,'scope_statuses']] as $tbScopeField): ?><div class="col-md-6"><label class="form-label small mb-1" for="<?=$tbScopeField[3]?>"><?=$tbScopeField[1]?> <span class="muted">(empty = all)</span></label><select class="form-select" name="<?=$tbScopeField[3]?>[]" id="<?=$tbScopeField[3]?>" multiple size="4"><?php foreach($tbScopeField[2] as $tbScopeOpt): ?><option value="<?=$tbScopeOpt['id']?>" <?=in_array((int)$tbScopeOpt['id'],$tbEdScopes[$tbScopeField[0]]??[],true)?'selected':''?>><?=h((string)$tbScopeOpt['name'])?></option><?php endforeach; ?></select></div><?php endforeach; ?></div>
<div class="form-text">Hold Ctrl (Cmd on a Mac) to pick several; clearing a list puts the account back to "all" for that scope type.</div></div><div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="presenceSelfView" name="presence_self_view" value="1" <?=tb_presence_can_view_own($pdo,(int)$u['id'])?'checked':''?>><label class="form-check-label" for="presenceSelfView">May see their own online time report <?=tb_help('Off by default. Administrators can always see every report; a regular user only sees their own when this is on.')?></label></div><div class="mb-3"><label class="form-label">New password (leave empty to keep the current one) <?=tb_help('Minimum 10 characters.')?></label><?=tb_password_input('class="form-control" name="password" autocomplete="new-password"')?></div><button class="btn btn-primary">Save user</button> <a class="btn btn-outline-secondary" href="?page=users">Cancel</a></form></div></div></div>
    <?php render_footer(); exit;
}

if ($page==='edit' || $page==='new') {
    // #309 (v3): a fresh create defaults the Status select to the board's
    // Start default - the status row the is_default_start flag marks, set on
    // the statuses page (and TODO by the seed/backfill). The default is a
    // stored fact now, not an accident of naming or sort order: renaming the
    // default status moves the name and never the default. No flagged row is
    // a configured no-explicit-default state, the form's first option is the
    // fallback the browser takes; a failed save keeps the visitor's pick, an
    // edit or a clone overwrites it.
    $id=(int)($_GET['id']??0); $task=['id'=>0,'title'=>'','description'=>'','status_id'=>(int)(tb_default_start_status_id($pdo) ?? 0),'workflow_id'=>null,'complexity'=>1,'priority'=>1,'parent_id'=>null,'schedule_period'=>null,'schedule_status_id'=>null,'schedule_assignees'=>null,'project_id'=>null,'ticket_type'=>null,'archived_at'=>null]; $selected=[];
    // #128: the edit route answers a mistyped URL with a clear not-found error
    // and never the blank create form - the create form rendering from a bad
    // edit link silently waits to save a NEW task instead of editing the
    // requested one (the #80 silent-failure class). The task= deep-link shape
    // (?page=edit&task=N, the same grammar the task list already resolves per
    // #40) redirects to the canonical ?page=edit&id=N; an unknown id or an
    // edit URL with no id at all 404s. The create route is untouched: ?page=new
    // keeps its own params (clone=N, the #130/#126 autofills) and its own
    // defaults, and never reads task=.
    if ($page==='edit') {
        $tbEditId=(int)($_GET['id'] ?? ($_GET['task'] ?? 0));
        if ($tbEditId<=0 || !find_task($pdo,$tbEditId)) { http_response_code(404); exit('Task not found.'); }
        if (!isset($_GET['id']) && isset($_GET['task'])) { redirect('?page=edit&id=' . $tbEditId); }
        $id=$tbEditId;
    }
    // Workflow (#187): the status options carry their workflow membership in
    // data-wf, so the workflow select can narrow the status list on the
    // client; the membership map is read once per page render.
    $tbWfByStatus=[]; foreach ($pdo->query('SELECT workflow_id, status_id FROM workflow_statuses ORDER BY workflow_id, sort_order') as $tbWfRow) { $tbWfByStatus[(int)$tbWfRow['status_id']][] = (int)$tbWfRow['workflow_id']; }
    $tbScopeMap=tb_status_scope_map($pdo); // #295: the department -> workflow -> status chain data
    if($id){$task=find_task($pdo,$id) ?: $task;$s=$pdo->prepare('SELECT user_id FROM task_assignees WHERE task_id=?');$s->execute([$id]);$selected=array_map('intval',array_column($s->fetchAll(),'user_id'));}
    $tbCurDept=(int)($tbScopeMap['dept'][(int)($task['workflow_id']??0)] ?? 0); // the task's own department preselects the scope helper on edit
    // Clone (#46): ?page=new&clone=N opens the create form prefilled from task
    // N. Everything the form saves rides along (title, description, status,
    // complexity, priority, parent, project, schedule targets, assignees);
    // comments, attachments, history and relationships stay with the original
    // - the clone is a brand-new task created by save_task. The source may be
    // archived: the copy is a fresh, non-archived task.
    $cloneSourceId=(int)($_GET['clone']??0);
    if ($page==='new' && $cloneSourceId>0) {
        $cloneSource=find_task($pdo,$cloneSourceId);
        if(!$cloneSource){http_response_code(404);exit('Task not found.');}
        $task=$cloneSource;unset($task['id'],$task['archived_at']);
        $s=$pdo->prepare('SELECT user_id FROM task_assignees WHERE task_id=?');$s->execute([$cloneSourceId]);$selected=array_map('intval',array_column($s->fetchAll(),'user_id'));
    }
    // #130: a single project picked on a list view (or an open project page)
    // rides in the session and prefills the create form's project selector -
    // a fresh form opens on the project the operator is already working in.
    // A clone and an edit keep their own task's project; a since-deleted
    // project autofills nothing (tb_project_autofill_current re-checks it).
    if ($page==='new' && !$id && !$cloneSourceId) {
        $autofillProject = tb_project_autofill_current($pdo);
        if ($autofillProject !== null) $task['project_id'] = $autofillProject;
        // #126: the workflow twin - the board/filter pick prefills the create
        // form's workflow select (the scope chain script then offers exactly
        // that workflow's statuses). A clone and an edit keep their own task's
        // workflow; a since-deleted or since-hidden workflow autofills nothing.
        $autofillWorkflow = tb_workflow_autofill_current($pdo);
        if ($autofillWorkflow !== null) $task['workflow_id'] = $autofillWorkflow;
        // #125: the kanban column's add-ticket link (?page=new&workflow=W&status=S)
        // prefills the pair after the helper validates it - the explicit URL
        // pick outranks the remembered session pick above (the operator
        // clicked INTO a column), the clone prefill below outranks it (this
        // block never runs for a clone), and a dropped parameter is never
        // silent: the flash names it. The department scope pick follows the
        // workflow the same way an edit's does.
        [$tbColumnWorkflow, $tbColumnStatus] = tb_column_prefill_current($pdo);
        if ($tbColumnWorkflow !== null) { $task['workflow_id'] = $tbColumnWorkflow; $tbCurDept=(int)($tbScopeMap['dept'][$tbColumnWorkflow] ?? 0); }
        if ($tbColumnStatus !== null) $task['status_id'] = $tbColumnStatus;
    }
    // Scheduler targets for the edit form (#31): the stored status id (0 =
    // the empty option = the TODO default) and the stored assignee id list.
    $scheduleStatusStored=(int)($task['schedule_status_id']??0);
    // Ticket type preselect (#299, reshaped by #304 v3): the stored value
    // wins - a managed token preselects its catalog row, a stored legacy
    // word preselects its own legacy option (rendered only for the task
    // that carries it), and NULL is "No ticket type" - the first-class
    // empty pick Admin's 10:18 verdict made of it. The old title-prefix
    // pre-typing is retired: the prefix stays a DISPLAY-side badge rule
    // (the list/kanban/task page/archive keep typing legacy rows by their
    // 'Release patch - ' title), the form never silently types a row a
    // save would then persist.
    $tbFormType=($task['ticket_type'] ?? null);
    // #35: the scheduler area starts expanded when the task already has a schedule
    $schedulerActive=(bool)($task['schedule_period']??false);
    $scheduleSelectedIds=schedule_target_assignees($task['schedule_assignees']??null);
    // Archived tasks (#12) must be restored before they can be edited again.
    if(!empty($task['id']) && task_is_archived($task)) {
        render_header('Edit task',$config,$error); ?>
        <div class="card p-4"><h2 class="h4">This task is archived</h2><p class="muted mb-3">Archived tasks are read-only. Restore task #<?=$task['id']?> from the archive first if you want to edit it.</p><div class="d-flex gap-2"><a class="btn btn-outline-secondary" href="?page=task&id=<?=$task['id']?>">View the task</a><a class="btn btn-outline-primary" href="?page=archive">Open the archive</a><form method="post" class="d-inline"><?=csrf_field()?><input type="hidden" name="action" value="restore_task"><input type="hidden" name="id" value="<?=$task['id']?>"><button class="btn btn-primary">Restore now</button></form></div></div>
        <?php render_footer(); exit;
    }
    // #175: a fresh board seeds nothing - the create composer needs a
    // department, a workflow (with its own statuses) and a project to exist
    // first. The pure create path (never an edit, never a clone - their tasks
    // imply the parents) renders the create-first card naming exactly what is
    // missing, each with its own Administration link, instead of a form whose
    // required selects would hold no options and whose save could only fail.
    if ($page==='new' && !$id && !$cloneSourceId) {
        $tbMissing=[];
        if (!all_departments($pdo)) $tbMissing[]=['create the first department', '?page=department_new'];
        if (!workflow_options($pdo)) $tbMissing[]=['create the first workflow', '?page=workflow_new'];
        if (!$pdo->query('SELECT 1 FROM workflow_statuses LIMIT 1')->fetchColumn()) $tbMissing[]=['add statuses to the workflow (the workflow editor\'s Kanban statuses table)', '?page=workflows'];
        if (!$pdo->query('SELECT 1 FROM projects LIMIT 1')->fetchColumn()) $tbMissing[]=['create the first project', '?page=project_new'];
        if ($tbMissing) {
            render_header('New task', $config, $error); ?>
            <div class="card p-4"><h2 class="h4">Create task</h2><p class="muted mb-3">Fresh boards start empty - a task needs a department, a workflow with its own statuses and a project to live in. Create what is missing first:</p><ul class="mb-3"><?php foreach ($tbMissing as [$tbLabel, $tbHref]): ?><li><a href="<?=$tbHref?>"><?=$tbLabel?></a></li><?php endforeach; ?></ul><p class="muted small mb-0">The composer opens as normal once everything above exists.</p></div>
            <?php render_footer(); exit;
        }
    }
    $users=user_options($pdo);
    // #52 (AC4): the status list scopes to the assigned departments' workflows
    // (admins see all); the task's own status always renders while editing.
    $statuses=task_form_statuses($pdo,(int)($task['status_id']??0));
    $tasks=$pdo->prepare('SELECT id,title FROM tasks WHERE id<>? AND archived_at IS NULL ORDER BY id DESC LIMIT 200');$tasks->execute([$id]);$projects=$pdo->query('SELECT id,name FROM projects ORDER BY name')->fetchAll();$tpls=$id?[]:$pdo->query("SELECT id,name,description FROM templates WHERE type='task' ORDER BY name")->fetchAll();
    render_header($id?'Edit task':'New task',$config,$error); ?>
    <?php $tbKeptAssignees=tb_form_kept_list('assignees'); $tbKeptScheduleAssignees=tb_form_kept_list('schedule_assignees'); // #294: a failed save's re-render keeps the posted multi-selects. ?>
    <div class="card p-4"><h2 class="h4"><?= $id?'Edit task':'Create task' ?></h2><?php if($id && !empty($GLOBALS['TB_TASK_COLLISION']) && (int)$GLOBALS['TB_TASK_COLLISION']['task_id']===$id): // #13: the stale save was refused - the alert names the CURRENT state; the form below keeps the posted values, and the two ways out sit beside the save button. ?><div class="alert alert-warning py-2 px-3 mb-3" data-tb-collision><strong>Ticket changed while you were working.</strong> <?=h((string)$GLOBALS['TB_TASK_COLLISION']['message'])?> <a href="?page=edit&id=<?=$id?>">Reload current values</a> discards your edits, or apply them deliberately with the warning button below.</div><?php endif; ?><form method="post" id="task-form" data-tb-save-guard><?=csrf_field()?><input type="hidden" name="action" value="save_task"><input type="hidden" name="id" value="<?=$id?>"><div class="alert alert-danger py-2 px-3 mb-3" data-tb-save-error hidden></div><?php if($id): // #13: the version token the guard re-checks at the save. A failed POST keeps the token it carried (tb_form_kept) - a save already warned about a collision stays refused until the explicit Apply-anyway or the reload, while a plain GET renders the current composite and re-checks it fresh. ?><input type="hidden" name="task_version" value="<?=h(tb_form_kept('task_version', tb_task_version_token((int)$task['status_id'], $selected, (string)$task['updated_at'])))?>"><?php endif; ?><?php if(!$id && $tpls): ?><div class="mb-3"><label class="form-label">Template <?=tb_help('Choosing a template fills the description below with the template text.')?></label><select class="form-select" id="task-template"><option value="">No template</option><?php foreach($tpls as $tp): ?><option value="<?=$tp['id']?>" data-description="<?=h($tp['description'])?>"><?=h($tp['name'])?></option><?php endforeach; ?></select></div><?php endif; ?><div class="mb-3"><label class="form-label">Title</label><input class="form-control" name="title" maxlength="200" value="<?=h(tb_form_kept('title', (string)$task['title']))?>" required></div><div class="mb-3"><label class="form-label">Description</label><?php tb_markdown_editor_request(); ?><textarea class="form-control" name="description" rows="5" data-tb-mention data-tb-markdown><?=h(tb_form_kept('description', (string)$task['description']))?></textarea></div>    <?php // Workflow (#187): the task records WHICH workflow's status it holds. The workflow select narrows the status list to that workflow's own statuses (the options carry their membership in data-wf); without JS the server-side save guard refuses a foreign status with the same message. Empty = the classic board (every status). ?>
    <div class="row"><div class="col-md-3 mb-3"><label class="form-label">Department scope <?=tb_help('Narrows the workflow and status lists - a pick is a viewing aid, not saved with the task.')?></label><select class="form-select" id="task-department-scope" data-tb-scope="department"><option value="">All departments</option><?php foreach(task_form_departments($pdo) as $tbDeptOpt): ?><option value="<?=$tbDeptOpt['id']?>" <?=$tbCurDept===(int)$tbDeptOpt['id']?'selected':''?>><?=h((string)$tbDeptOpt['name'])?></option><?php endforeach; ?></select></div><div class="col-md-3 mb-3"><label class="form-label" for="task-workflow">Workflow <?=tb_help('Pick the workflow this task belongs to; the Status list below then offers exactly that workflow\'s statuses, and the kanban board shows it on that workflow\'s board. The Department scope pick narrows both lists. See the <a href="?page=workflows">Workflows</a> page.', true)?></label><select class="form-select" name="workflow_id" id="task-workflow" required data-tb-workflow-select data-tb-scope="workflow"><option value=""><?php /* #52: the classic-board branch is retired - a task ALWAYS has a workflow, the form requires the pick. */ ?>Choose a workflow</option><?php foreach(workflow_options_for_task($pdo, (int)($task['workflow_id']??0)) as $wfOpt): ?><option value="<?=$wfOpt['id']?>"<?=tb_workflow_dept_attr($tbScopeMap,(int)$wfOpt['id'])?> <?=tb_form_kept('workflow_id', (string)($task['workflow_id']??''))==(string)$wfOpt['id']?'selected':''?>><?=h($wfOpt['name'])?></option><?php endforeach; ?></select></div><div class="col-md-3 mb-3"><label class="form-label">Status <?=tb_help('With nothing picked every status shows - the classic board\'s own grammar (a classic ticket may hold a parented status); a department narrows to its workflows\' statuses, a workflow to exactly its own.')?></label><select class="form-select" name="status_id" required data-tb-status-for-workflow data-tb-scope="status"><?php foreach($statuses as $st): ?><option value="<?=$st['id']?>" data-wf="<?=h(implode(' ', array_map('strval', $tbWfByStatus[(int)$st['id']] ?? [])))?>" <?=tb_form_kept('status_id', (string)$task['status_id'])==(string)$st['id']?'selected':''?>><?=h($st['name'])?></option><?php endforeach; ?></select></div><div class="col-md-3 mb-3"><label class="form-label" for="task-complexity">Complexity <?=tb_help('How big the task is, 1 is the default. Sets the block width on the waterflow chart.')?></label><input class="form-control" type="number" name="complexity" id="task-complexity" min="1" max="1000" step="1" value="<?=h(tb_form_kept('complexity', (string)max(1,min(1000,(int)($task['complexity'] ?? 1)))))?>"></div><div class="col-md-3 mb-3"><label class="form-label" for="task-priority">Priority <?=tb_help('Ordering weight of the task, 1 is the default. Sorts the Priority column on the task list.')?></label><input class="form-control" type="number" name="priority" id="task-priority" min="1" max="1000" step="1" value="<?=h(tb_form_kept('priority', (string)max(1,min(1000,(int)($task['priority'] ?? 1)))))?>"></div><div class="col-md-3 mb-3"><label class="form-label">Parent task</label><select class="form-select" name="parent_id"><option value="">None</option><?php foreach($tasks->fetchAll() as $t): ?><option value="<?=$t['id']?>" <?=tb_form_kept('parent_id', (string)($task['parent_id']??''))==(string)$t['id']?'selected':''?>>#<?=$t['id']?> - <?=h($t['title'])?></option><?php endforeach; ?></select></div><div class="col-md-3 mb-3"><label class="form-label" for="task-project">Project</label><select class="form-select" name="project_id" id="task-project" required><option value="" disabled>Choose a project</option><?php foreach($projects as $pr): ?><option value="<?=$pr['id']?>" <?=tb_form_kept('project_id', (string)($task['project_id']??''))==(string)$pr['id']?'selected':''?>>#<?=$pr['id']?> - <?=h($pr['name'])?></option><?php endforeach; ?></select></div><div class="col-md-3 mb-3"><label class="form-label" for="task-deadline">Deadline <?=tb_help('When the task should be done. Overdue tasks are flagged red on every list and page.')?></label><input class="form-control" type="date" name="deadline" id="task-deadline" value="<?=h(tb_form_kept('deadline', (string)($task['deadline'] ?? '')))?>"></div><div class="col-md-3 mb-3"><label class="form-label" for="task-ticket-type">Ticket type <?=tb_help('The select is managed by the ticket type catalog - a department\'s types render in their department\'s group and serve every workflow of that department (#44), and No ticket type is a valid pick (a task may carry no type at all). The two legacy words appear only on tickets that already carry them and save back unchanged; a stored Release patch ticket keeps the amber "Release patch" badge on the task list, the kanban card and the task page, and tickets created before this field existed are still typed by their title prefix on those surfaces. The Ticket types button opens the list where the catalog is managed.')?></label><a class="btn btn-sm btn-outline-secondary ms-2 mb-1" href="?page=ticket_types" title="Open the ticket types list">Ticket types</a><select class="form-select" name="ticket_type" id="task-ticket-type"><option value="" <?=$tbFormType===null?'selected':''?>>No ticket type</option><?php if ($tbFormType === TB_TICKET_TYPE_DEVELOPMENT || $tbFormType === TB_TICKET_TYPE_RELEASE): // #304 v3: a stored legacy word rides ONLY its own task's select - the pair left the built-in option list, so the catalog manages what the form offers (Admin's 10:18 verdict) ?><option value="<?=$tbFormType?>" selected><?=$tbFormType===TB_TICKET_TYPE_RELEASE?'Release patch':'Development'?></option><?php endif; ?><?php $tbTicketTypeGroups=ticket_types_all_grouped($pdo); foreach($tbTicketTypeGroups as $tbTtGroup): ?><optgroup label="<?=h((string)$tbTtGroup['department'])?>"><?php foreach($tbTtGroup['types'] as $tbTt): ?><option value="<?=tb_ticket_type_managed_token((int)$tbTt['id'])?>" <?=$tbFormType===tb_ticket_type_managed_token((int)$tbTt['id'])?'selected':''?>><?=h((string)$tbTt['name'])?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></div></div><div class="mb-3"><label class="form-label">Assignees <?php $tbAssigneeInitCount=0; foreach($users as $tbAssigneeUser){ if($tbKeptAssignees!==null?in_array((string)$tbAssigneeUser['id'],$tbKeptAssignees,true):in_array((int)$tbAssigneeUser['id'],$selected,true)) $tbAssigneeInitCount++; } echo tb_assignee_selected_badge($tbAssigneeInitCount); // #167: the live Selected: N count next to the field label - the server renders the stored-roster count, the #134 engine keeps it live. ?> <?=tb_help('Tick a name to assign the task. Untick a name to unassign them - leaving everybody unticked keeps the task unassigned.')?></label><div class="border rounded p-2" style="max-height:12rem;overflow-y:auto"><?php foreach($users as $u): ?><div class="form-check"><input class="form-check-input" type="checkbox" name="assignees[]" value="<?=$u['id']?>" id="assignee-<?=$u['id']?>" <?=($tbKeptAssignees!==null?in_array((string)$u['id'],$tbKeptAssignees,true):in_array((int)$u['id'],$selected,true))?'checked':''?>><label class="form-check-label" for="assignee-<?=$u['id']?>"><?=tb_user_with_activity($u)?></label></div><?php endforeach; if(!$users): ?><div class="small muted">No users can be assigned yet.</div><?php endif; ?></div></div><?php if($id): // #259: an optional comment on the edit form - the editor explains the reason of the change in the same save that makes the change. A create has no change to explain, so the box renders on edits only. ?><div class="mb-3"><label class="form-label">Comment <?=tb_help('Optional - an empty box saves no comment. The text is stored on the task page as a comment explaining the reason of the change, saved together with the task.')?></label><textarea class="form-control" name="comment" rows="3" id="task-edit-comment" placeholder="Explain the reason of this change (optional)..."></textarea></div><?php endif; ?><button class="btn btn-primary">Save task</button><?php if($id && !empty($GLOBALS['TB_TASK_COLLISION']) && (int)$GLOBALS['TB_TASK_COLLISION']['task_id']===$id): // #13: the deliberate-overwrite path the collision alert offers - posts the kept values with force=1, skipping the re-check; the audit rows log it like any save. ?><button type="submit" name="force" value="1" class="btn btn-warning">Apply my changes anyway</button><a class="btn btn-outline-secondary" href="?page=edit&id=<?=$id?>">Reload current values</a><?php endif; ?> <?php if($id): ?> <a class="btn btn-outline-secondary" href="?page=new&clone=<?=$id?>" title="Open the task create page prefilled from this task">Clone</a><?php endif; ?> <a class="btn btn-outline-secondary" href="?">Cancel</a></form></div><?php // ---- Scheduler settings (#35): a separated show/hide area of its own. The three
      // scheduler inputs live OUTSIDE the main <form> (in this card) but stay attached to
      // it through the HTML5 form="task-form" attribute, so the one "Save task" button
      // still persists everything and the POST shape is unchanged. The area hides behind
      // a show/hide toggle; on the edit page it starts expanded when the task already has
      // a schedule. Collapsing only hides the inputs visually - they still submit, so a
      // collapsed save never silently drops the schedule. ?>
    <div class="card p-4 mb-4" id="scheduler-card"><div class="d-flex justify-content-between align-items-center"><button class="btn btn-outline-secondary<?= $schedulerActive ? ' border-primary' : '' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#scheduler-area" aria-expanded="<?= $schedulerActive ? 'true' : 'false' ?>" aria-controls="scheduler-area">Auto-reopen schedule<?= $schedulerActive ? ' <span class="badge text-bg-info ms-1">on</span>' : '' ?></button><span class="small muted">Recurring reopen settings for the auto-scheduler - show, edit or hide <?=tb_help('Saved together with the task by the same "Save task" button above - the section only controls visibility.')?></span></div><div class="collapse<?= $schedulerActive ? ' show' : '' ?>" id="scheduler-area"><div class="pt-3"><div class="row"><div class="col-md-4 mb-3"><label class="form-label" for="schedule-period">Auto-reopen schedule <?=tb_help('When set, the cron job applies the reopen status and assignees below to this task and comments "Reopen by auto-scheduler" if it has not been updated within the selected period.')?></label><select class="form-select" name="schedule_period" form="task-form" id="schedule-period"><option value="">None</option><?php foreach(schedule_periods() as $periodKey=>$periodLabel): ?><option value="<?=h($periodKey)?>" <?=tb_form_kept('schedule_period', (string)($task['schedule_period']??''))===(string)$periodKey?'selected':''?>><?=h($periodLabel)?></option><?php endforeach; ?></select></div><div class="col-md-4 mb-3"><label class="form-label" for="schedule-status">Reopen status <?=tb_help('Status the cron job sets on reopen. Empty = TODO.')?></label><select class="form-select" name="schedule_status_id" form="task-form" id="schedule-status"><option value="" <?=tb_form_kept('schedule_status_id', (string)$scheduleStatusStored)===''?'selected':''?>>Default (TODO)</option><?php foreach($statuses as $st): ?><option value="<?=$st['id']?>" <?=tb_form_kept('schedule_status_id', (string)$scheduleStatusStored)===(string)$st['id']?'selected':''?>><?=h($st['name'])?></option><?php endforeach; ?></select></div><div class="col-md-4 mb-3"><label class="form-label" for="schedule-assignees">Reopen assignees <?=tb_help('Assignees the cron job sets on reopen (Ctrl/Cmd-click for several). Empty = unassigned.')?></label><select class="form-select" name="schedule_assignees[]" form="task-form" id="schedule-assignees" multiple size="4"><?php foreach($users as $u): ?><option value="<?=$u['id']?>" <?=($tbKeptScheduleAssignees!==null?in_array((string)$u['id'],$tbKeptScheduleAssignees,true):in_array((int)$u['id'],$scheduleSelectedIds,true))?'selected':''?>><?=h($u['display_name'])?></option><?php endforeach; ?></select></div></div></div></div></div>
    <?php if(!$id): ?><script>
// #47: saving a NEW task with no Project selected asks for confirmation first.
// The guard sits on the form's onsubmit; a picked project (or a select that is
// not rendered) submits silently, an empty one pops the confirm box - OK saves
// the task without a project, Cancel aborts so a project can be picked. The
// edit form keeps saving as before: there the stored project is visible and
// unsetting it is a deliberate change, not an oversight to warn about.

</script><?php endif; ?>
    <?php if(!$id && $tpls): ?><script>
(function(){
var sel=document.getElementById('task-template');
if(!sel)return;
sel.addEventListener('change',function(){
    var o=sel.options[sel.selectedIndex];
    if(!o||o.value==='')return;
    var d=o.getAttribute('data-description');
    if(d!==null){document.querySelector('textarea[name=description]').value=d;}
});
})();
</script><?php endif; ?>
    <?php /* #295: the #187 workflow->status narrowing script is superseded by
      tb_scope_chain_script() - the same data-wf contract, extended to the
      department -> workflow -> status chain, shared with the filter card.
      The markup pins (data-tb-workflow-select / data-tb-status-for-workflow /
      data-wf) are untouched. */ ?>
    <?=tb_scope_chain_script()?>
    <?=tb_mention_complete_script((string)json_encode(['[data-tb-mention]']))?>
    <?php tb_multiselect_count_assets(); // #134: live selected counts on the assignee roster box and the scheduler reopen assignees select ?>
    <?php render_footer(); exit;
}

if ($page==='task') {
    $id=(int)($_GET['id']??0);$s=$pdo->prepare('SELECT t.*,s.name status_name,s.color status_color,s.is_done,u.display_name creator,u.last_seen_at creator_last_seen,u.logged_out creator_logged_out,prj.name project_name FROM tasks t JOIN statuses s ON s.id=t.status_id LEFT JOIN users u ON u.id=t.created_by LEFT JOIN projects prj ON prj.id=t.project_id WHERE t.id=?');$s->execute([$id]);$t=$s->fetch();
    if(!$t){http_response_code(404);exit('Task not found.');}
    // #142: a comment permalink (?page=task&id=N&comment=ID) resolves to the
    // pagination page that holds the comment and lands on its #comment-ID
    // anchor - since the comments paginate, a bare task URL shows the LATEST
    // page and an anchor on an older page would not exist there. The comment's
    // position is its 1-based place among the task's comments in the render
    // order (oldest first), so the page is ceil(position / 20); a missing
    // (deleted) comment id just falls through to the normal page.
    $tbFindComment=(int)($_GET['comment']??0);
    if ($tbFindComment>0) {
        $s=$pdo->prepare('SELECT created_at FROM comments WHERE id=? AND task_id=?');$s->execute([$tbFindComment,$id]);$tbCAt=$s->fetchColumn();
        if ($tbCAt!==false) {
            // the comment's 1-based place in the exact render order (below:
            // created_at, then id) - the page is ceil(position / 20).
            $s=$pdo->prepare('SELECT COUNT(*) FROM comments WHERE task_id=? AND (created_at<? OR (created_at=? AND id<=?))');$s->execute([$id,$tbCAt,$tbCAt,$tbFindComment]);$tbPos=(int)$s->fetchColumn();
            if ($tbPos>0) {
                redirect('?page=task&id='.$id.'&p='.(int)ceil($tbPos/20).'#comment-'.$tbFindComment);
            }
        }
    }
    $s=$pdo->prepare('SELECT u.id,u.display_name,u.last_seen_at,u.logged_out FROM task_assignees a JOIN users u ON u.id=a.user_id WHERE a.task_id=?');$s->execute([$id]);$assignees=$s->fetchAll();
    // #142: the comments paginate - a FIXED 20-per-page window, the LATEST
    // page by default (a bare task URL and a posted-comment redirect land on
    // the newest entries, #comments anchor intact), the ?p picker pages back
    // in time, junk values clamp inside [1, pages]. The render order keeps
    // the oldest-first reading flow, now with a deterministic id tiebreak so
    // the window math and the rendered rows can never disagree.
    $s=$pdo->prepare('SELECT COUNT(*) FROM comments WHERE task_id=?');$s->execute([$id]);$tbCommentTotal=(int)$s->fetchColumn();
    $tbCommentsWin=tb_paged_window($tbCommentTotal,20,isset($_GET['p'])?(int)$_GET['p']:null);
    $s=$pdo->prepare('SELECT c.*,u.display_name,u.last_seen_at,u.logged_out FROM comments c LEFT JOIN users u ON u.id=c.user_id WHERE c.task_id=? ORDER BY c.created_at, c.id LIMIT ' . (int)$tbCommentsWin['limit'] . ' OFFSET ' . (int)$tbCommentsWin['offset']);$s->execute([$id]);$comments=$s->fetchAll();
    // #65 (v4 item 10): connector tickets render the requester line and the
    // send-to-requester flags - computed once, plain tickets show none of it.
    $tbIsConnector=task_is_connector($t);
    $tbRequester=$tbIsConnector?tb_task_requester($pdo,$t):[];
    $s=$pdo->prepare('SELECT a.*,u.display_name,u.last_seen_at,u.logged_out FROM attachments a LEFT JOIN users u ON u.id=a.user_id WHERE a.task_id=? ORDER BY a.created_at DESC');$s->execute([$id]);$attachments=$s->fetchAll();
    // #142: the full inline history list left the task page - a big release
    // ticket piled up hundreds of rows here. The card keeps ONE compact
    // recent-activity line (the last entry, id as the tiebreak on equal
    // timestamps) and the View history button opens the per-ticket list at
    // ?page=task_history&task=N, where the full trail renders paginated.
    $s=$pdo->prepare('SELECT h.*,u.display_name,u.last_seen_at,u.logged_out FROM task_history h LEFT JOIN users u ON u.id=h.user_id WHERE h.task_id=? ORDER BY h.created_at DESC, h.id DESC LIMIT 1');$s->execute([$id]);$historyRows=$s->fetchAll();
    $s=$pdo->prepare('SELECT l.*,t.title FROM task_links l JOIN tasks t ON t.id=l.related_task_id WHERE l.task_id=? ORDER BY l.link_type');$s->execute([$id]);$links=$s->fetchAll();
    // #238: a link is one row, but the report - the OTHER task must show it
    // too ("no visual clue that the relation exists"). Load the mirror side:
    // rows where this task is the related_task_id, joined for the creator's
    // title, rendered below with the inverse label and without a remove
    // button (the unlink lives on the side that owns the row).
    $s=$pdo->prepare('SELECT l.*,t.title FROM task_links l JOIN tasks t ON t.id=l.task_id WHERE l.related_task_id=? ORDER BY l.link_type, l.task_id');$s->execute([$id]);$incomingLinks=$s->fetchAll();
    $all=$pdo->prepare('SELECT id,title FROM tasks WHERE id<>? AND archived_at IS NULL ORDER BY id DESC LIMIT 200');$all->execute([$id]);
    // #195: the quick card renders only its comment box now - the status and
    // the assignee pickers left it for their own surfaces (#296 badge
    // click-select, #297 assignee typeahead, both saving through dedicated
    // actions), so the picker lookups the #153/#295/#51/#78 card used to run
    // are gone. Only the roster ids remain: they arm the card's task_version
    // token (#13) and the self-assign finish-outcome pick.
    $assigneeIds=array_map('intval',array_column($assignees,'id'));
    $isArchived=task_is_archived($t);
    render_header('Task #'.$id,$config,$error); ?>
    <div class="d-flex justify-content-between align-items-start mb-3 tb-page-head tb-page-head-start"><div><div class="muted">Task #<?=$id?><?=tb_ticket_type_badge($t['ticket_type'] ?? null, (string)$t['title'], true)?> · <?=$isArchived
        ? tb_status_badge((string)$t['status_name'], $t['status_color'] ?? null, $pdo) // #296: the archive is read-only, the badge stays a badge.
        : tb_status_click_select($pdo,$t,tb_status_badge((string)$t['status_name'], $t['status_color'] ?? null, $pdo)) // #296: click-and-select on the task's own badge.
    ?><?=tb_kanban_column_help($pdo,(string)$t['status_name'],(int)$t['status_id'])// #199: the board column '?' next to the status label - the SAME tb_help carrier the kanban headers render (tb_kanban_column_help, the id-keyed lookup so a same-named status row on another workflow can never leak its text here, #73), the same source the columns read (the statuses table, one builder - DRY), the same interaction the render_footer tooltip init wires (hover, focus, click/tap, Escape and outside click close). A status without instructions renders no icon, exactly like the board columns; the content follows the task's status because it renders fresh from the row on every load - after a status change the page shows the new status's how-to. ?><?php if($isArchived): ?> <span class="badge text-bg-secondary">Archived</span><?php endif; if(!empty($t['deadline'])): // #281: the deadline rides the same meta row, red when the task is overdue. ?> <?=tb_deadline_cell((string)$t['deadline'], tb_task_overdue((string)$t['deadline'], $t['is_done'] ?? null))?><?php endif; ?></div><h1 class="h3"><?=h($t['title'])?></h1></div><?php if(!$isArchived): ?><a class="btn btn-primary" href="?page=edit&id=<?=$id?>">Edit task</a><?php endif; ?></div>
    <div class="row g-4"><div class="col-lg-8"><div class="card p-4 mb-4"><div class="prewrap"><?=tb_render_rich_text($pdo,(string)$t['description'])?></div><hr><div class="small muted">Created by <?=tb_user_with_activity(['display_name'=>$t['creator'],'last_seen_at'=>$t['creator_last_seen']??null])?> · <?=h(tb_ago($t['created_at']))?> · Updated <?=h(tb_ago($t['updated_at']))?></div><?=tb_requester_line_html($pdo,$t)?><div class="mt-2"><strong>Assignees:</strong> <?php if ($isArchived): // #297: an archived task is read-only - the plain label, no editor trigger.
$assigneeHtml=[];foreach($assignees as $au){$assigneeHtml[]=tb_user_with_activity($au);}echo implode(', ',$assigneeHtml)?:'Unassigned'; else: ?><?=tb_assignee_pick_trigger((int)$t['id'], $assignees)?><?php endif; ?></div><div><strong>Priority:</strong> <?=h((string)max(1,min(1000,(int)($t['priority'] ?? 1))))?></div><div><strong>Complexity:</strong> <?=h((string)max(1,min(1000,(int)($t['complexity'] ?? 1))))?><?php if((int)($t['complexity'] ?? 1)>1): ?> <span class="small muted">(drives the block width on the <a href="?page=waterflow">waterflow chart</a>)</span><?php endif; ?></div><?php if(!empty($t['schedule_period'])): $schStatusId=(int)($t['schedule_status_id']??0); $schAssignees=schedule_existing_assignees($pdo, schedule_target_assignees($t['schedule_assignees']??null)); $schNames=[]; if($schAssignees){$ph=implode(',',array_fill(0,count($schAssignees),'?'));$sq=$pdo->prepare('SELECT display_name FROM users WHERE id IN ('.$ph.') ORDER BY display_name');$sq->execute($schAssignees);$schNames=array_column($sq->fetchAll(),'display_name');} if($schStatusId){$sq=$pdo->prepare('SELECT name FROM statuses WHERE id=?');$sq->execute([$schStatusId]);$schStatusName=(string)$sq->fetchColumn(); if($schStatusName===''){$schStatusName='TODO';}}else{$schStatusName='TODO';} ?><div><strong>Schedule:</strong> <?=h(schedule_periods()[$t['schedule_period']] ?? $t['schedule_period'])?> <span class="badge text-bg-info">auto-reopen</span> <span class="small muted">· reopens to <?=h($schStatusName)?>, assignees: <?=$schNames?implode(', ', array_map(fn(string $n): string => '<span class="text-nowrap">'.h($n).'</span>', $schNames)):'none'?></span></div><?php endif; ?><?php if($t['parent_id']): ?><div><strong>Parent:</strong> <a href="?page=task&id=<?=$t['parent_id']?>">Task #<?=$t['parent_id']?></a></div><?php endif; ?><?php if($t['project_id']): ?><div><strong>Project:</strong> <a href="?page=project&id=<?=$t['project_id']?>"><?=h($t['project_name'])?></a></div><?php endif; ?></div>
    <div class="card p-4 mb-4" id="comments"><h2 class="h5">Comments<?=($tbCommentTotal>0?' <span class="small muted fw-normal">('.$tbCommentTotal.')</span>':'')?></h2><?php foreach($comments as $c): ?><div class="border-bottom py-3" id="comment-<?=$c['id']?>"><strong><?=tb_user_with_activity($c)?></strong> <span class="small muted"><?=h(tb_ago($c['created_at']))?></span><?php if($tbIsConnector && !empty($c['from_requester'])): // #65: an inbound follow-up comment (#64) - shown with the requester's name, never sent back out (v4 section 8). ?><span class="badge text-bg-info ms-1">Requester<?=($tbRequester['name']??'')!==''?': '.h((string)$tbRequester['name']):''?></span><?php endif; ?><?php if($tbIsConnector && !empty($c['send_to_requester'])): ?><span class="badge text-bg-secondary ms-1">Send to requester</span><?php endif; ?><div class="prewrap mt-1"><?=tb_render_mention_text($pdo,(string)$c['body'])?></div><?php if($tbIsConnector): // #65: the per-comment toggle - staff mark what the reply pipeline may send. ?><form method="post" class="mt-1"><?=csrf_field()?><input type="hidden" name="action" value="toggle_comment_requester"><input type="hidden" name="comment_id" value="<?=$c['id']?>"><button class="btn btn-sm btn-link p-0 <?=empty($c['send_to_requester'])?'text-body':'text-primary'?>" title="Marks this comment for the requester reply (v4 section 8 - connector tickets only)">Send to requester: <?=empty($c['send_to_requester'])?'off':'on'?></button></form><?php endif; ?></div><?php endforeach; if(!$comments): ?><div class="small muted">No comments yet.</div><?php endif; if($tbCommentsWin['pages']>1): // #142: the comment pager - the page picker rides the task URL (?page=task&id=N&p=K), the #comments anchor keeps the reader at the list top on every hop. ?><?=tb_crud_pagination(['ariaLabel'=>'Comment pages','page'=>$tbCommentsWin['page'],'pages'=>$tbCommentsWin['pages'],'url'=>function($x) use ($id){ return '?page=task&id='.(int)$id.'&p='.(int)$x['p'].'#comments'; }])?><?php endif; if($tbCommentsWin['pages']>1): // #142: an old-style permalink (?page=task&id=N#comment-ID, saved before the comments paginated) lands on the latest page where the fragment target may not exist - the one-liner hands such a link to the comment= resolver above, which redirects to the exact page; a fragment already on this page is left alone. ?><script>document.addEventListener('DOMContentLoaded',function(){var m=(location.hash||'').match(/^#comment-(\d+)$/);if(m&&!document.getElementById('comment-'+m[1])){location.replace('?page=task&id=<?=$id?>&comment='+m[1]+'#comment-'+m[1]);}});</script><?php endif; if($isArchived): // #207: on a live task the comment box lives in the Add comment card below (the #195 rename of the Quick changes card), so ONE save button commits the comment, the status and the assignees together. An archived task is read-only for the pickers (the card is not even rendered), but it keeps its comment box - the exact form it rendered before #207, so nothing the page could do before is lost. ?><form method="post" class="mt-3"><?=csrf_field()?><input type="hidden" name="action" value="comment"><input type="hidden" name="task_id" value="<?=$id?>"><textarea class="form-control mb-2" name="body" rows="3" placeholder="Write a comment..." required data-tb-mention></textarea><?php if($tbIsConnector): ?><div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="send_to_requester" value="1" id="tb-archived-send-flag"><label class="form-check-label" for="tb-archived-send-flag">Send to requester<?=tb_help('Marks the comment for the connector reply pipeline - the requester receives it with the ticket result; internal content stays on the board (connector tickets only).')?></label></div><?php endif; ?><button class="btn btn-primary">Add comment</button></form><?php endif; ?></div>
    <?php // Add comment card (#195 renames the #153 v2 Quick changes card):
      // the card sits in the main column right below the Comments card
      // instead of the right sidebar - on a phone the sidebar stacks under
      // the history, which buried the pickers at the very bottom of the
      // page behind every comment, attachment and history row. #207 moved
      // the comment box INTO the card; the pickers have since left for
      // their own surfaces (#296/#297), so the card is what it is named
      // now: a comment box with one save button. ?>
    <?php if(!$isArchived): // #153 v1: archived tasks stay read-only - the card and both actions refuse; the v2 move dropped this guard ?>
    <div class="card p-4 mb-4" id="quick-changes"><h2 class="h5">Add comment</h2><?php if(!empty($GLOBALS['TB_TASK_COLLISION']) && (int)$GLOBALS['TB_TASK_COLLISION']['task_id']===$id): // #13: the stale save was refused - the card names the CURRENT state and offers the two ways out; the pickers below already render the current row. ?><div class="alert alert-warning py-2 px-3 mb-2" data-tb-collision><strong>Ticket changed while you were working.</strong> <?=h((string)$GLOBALS['TB_TASK_COLLISION']['message'])?> The ticket's pickers on this page show the current values - either save again (re-checked) or apply deliberately despite the collision.</div><?php endif; if(!empty($GLOBALS['TB_STATUS_SAVE_ERROR']['message'])): // #196: the failed save is visible where the status is displayed - the pickers below still show the values that are actually saved. ?><div class="alert alert-danger py-2 px-3 mb-2" data-tb-status-save-error><strong>Status save failed:</strong> <?=h((string)$GLOBALS['TB_STATUS_SAVE_ERROR']['message'])?> The ticket's pickers show the values that are actually saved.</div><?php endif; ?><p class="small muted mb-3">Add a comment without opening the edit form - the status and the assignees are set with the ticket's own pickers on this page. The comment saves with one button.</p><form method="post" data-tb-save-guard onsubmit="if(window.TBDragReload){TBDragReload.submit(this);return false;}"<?php // #9: the quick-changes save is a full-reload round-trip too - the shared #2 continuity pair keeps the viewport (both axes) under the curtain; without the assets the plain submit stays. #47: the save rides under the save-guard watchdog - a request that never answers drops the curtain, surfaces the failure on this form and keeps the typed comment for the retry. ?>><?=csrf_field()?><input type="hidden" name="action" value="quick_task_changes"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="task_version" value="<?=h(tb_task_version_token((int)$t['status_id'], $assigneeIds, (string)$t['updated_at']))?>"><div class="alert alert-danger py-2 px-3 mb-2" data-tb-save-error hidden></div><label class="form-label" for="tb-quick-comment">Comment <?=tb_help('Optional - an empty box saves nothing.')?></label><textarea class="form-control mb-2" name="body" rows="3" id="tb-quick-comment" placeholder="Write a comment..." data-tb-mention<?php // #93: the CONFLICT path echoes the typed comment back (tb_form_kept reads the failed POST in the same request, scoped to this task's id) - the collision card's retry re-applies instead of retyping, nothing is lost with no trace. The echo is collision-scoped on purpose: the #207 validation-failure path keeps its renders-nowhere contract (a comment that failed validation must not re-enter the page prefilled), while a version conflict is a field-valid save the user is explicitly invited to re-apply. ?>><?=h(!empty($GLOBALS['TB_TASK_COLLISION']) && (int)$GLOBALS['TB_TASK_COLLISION']['task_id']===$id ? tb_form_kept('body', '', $id) : '')?></textarea><?php if($tbIsConnector): ?><div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="send_to_requester" value="1" id="tb-quick-send-flag"><label class="form-check-label" for="tb-quick-send-flag">Send to requester<?=tb_help('Marks the comment for the connector reply pipeline - the requester receives it with the ticket result; internal content stays on the board (connector tickets only).')?></label></div><?php endif; ?><button class="btn btn-outline-primary mt-2 w-100">Add comment</button><?php if(!empty($GLOBALS['TB_TASK_COLLISION']) && (int)$GLOBALS['TB_TASK_COLLISION']['task_id']===$id): // #13: the one deliberate-overwrite path - a plain Save re-checks the token, this one does not; both log their audit rows like any save. ?><button type="submit" name="force" value="1" class="btn btn-warning mt-2 w-100">Apply my changes anyway</button><a class="btn btn-outline-secondary mt-2 w-100" href="?page=task&id=<?=$id?>">Reload current values</a><?php endif; ?></form></div>
    <?php endif; ?>
    <?php // Task #99 T8: the finish card - the task view's Finish action UI
          // (the doc's "Finish action" section). It renders only for an
          // assignee of the task (or an admin) while the task's CURRENT status
          // has finish options configured, and never on an archived task (the
          // read-only discipline the finish backend itself enforces). The
          // option select drives the comment box: an option that requires a
          // comment marks the box required the moment it is picked (T7's
          // backend refuses an empty one anyway - the marker just makes the
          // rule visible before the submit). The POST rides the same dropped-
          // POST protections the quick save uses (the save-guard watchdog +
          // the #2 continuity pair), because the x10 serving layer mangles
          // browser POST round-trips (#91 family) and a finish is exactly the
          // submit a lost round-trip hurts most.
          $tbFinishOutcomes = (!$isArchived && user() && (is_admin() || in_array((int)user()['id'], $assigneeIds, true)))
              ? get_status_outcomes($pdo, (int)$t['status_id']) : [];
          if ($tbFinishOutcomes): ?>
    <div class="card p-4 mb-4" id="finish"><h2 class="h5">Finish</h2><p class="small muted mb-3">Pick what happens with this task and click Finish - the option decides the next status and the new assignees.</p><form method="post" action="?page=task_finish" data-tb-save-guard onsubmit="if(window.TBDragReload){TBDragReload.submit(this);return false;}"><?=csrf_field()?><input type="hidden" name="action" value="task_finish"><input type="hidden" name="task_id" value="<?=$id?>"><div class="alert alert-danger py-2 px-3 mb-2" data-tb-save-error hidden></div><label class="form-label" for="tb-finish-option">Finish option</label><select class="form-select mb-2" name="outcome_id" id="tb-finish-option" required><option value="">Choose a finish option...</option><?php foreach($tbFinishOutcomes as $o): ?><option value="<?=$o['id']?>" data-tb-finish-require-comment="<?=(int)$o['require_comment']?>"><?=h((string)$o['label'])?></option><?php endforeach; ?></select><label class="form-label" for="tb-finish-comment">Comment <span class="badge text-bg-danger" data-tb-finish-req hidden>required</span> <?=tb_help('Optional unless the chosen option says otherwise.')?></label><textarea class="form-control mb-2" name="comment" rows="3" id="tb-finish-comment" placeholder="Add a note (optional unless required)..." data-tb-mention></textarea><button class="btn btn-primary mt-2 w-100">Finish</button></form><script>(function(){var sel=document.getElementById('tb-finish-option');var box=document.getElementById('tb-finish-comment');var badge=document.querySelector('[data-tb-finish-req]');if(!sel||!box)return;function sync(){var o=sel.options[sel.selectedIndex];var req=o&&o.getAttribute('data-tb-finish-require-comment')==='1';box.required=req;if(badge)badge.hidden=!req;}sel.addEventListener('change',sync);sync();})();</script></div>
    <?php endif; ?>
    <div class="card p-4 mb-4"><h2 class="h5">Attachments</h2><?php foreach($attachments as $a): ?><div class="d-flex justify-content-between border-bottom py-2"><a href="?page=download&id=<?=$a['id']?>" download><?=h($a['original_name'])?><?php if($tbIsConnector && !empty($a['send_to_requester'])): ?><span class="badge text-bg-secondary ms-1">Send to requester</span><?php endif; ?></a><span class="small muted"><?=tb_user_with_activity($a)?> · <?=number_format($a['file_size']/1024,1)?> KB · <?=h(tb_ago($a['created_at']))?></span><?php if($tbIsConnector): // #65: the per-attachment toggle - the reply pipeline sends only marked files. ?><form method="post" class="d-inline"><?=csrf_field()?><input type="hidden" name="action" value="toggle_attachment_requester"><input type="hidden" name="attachment_id" value="<?=$a['id']?>"><button class="btn btn-sm btn-link p-0 <?=empty($a['send_to_requester'])?'text-body':'text-primary'?>" title="Marks this attachment for the requester reply (v4 section 8 - connector tickets only)">Send to requester: <?=empty($a['send_to_requester'])?'off':'on'?></button></form><?php endif; ?><?php if(is_admin()||(int)$a['user_id']===(int)user()['id']): ?><form method="post" class="d-inline" onsubmit="return confirm('Delete this attachment permanently?')"><?=csrf_field()?><input type="hidden" name="action" value="delete_attachment"><input type="hidden" name="attachment_id" value="<?=$a['id']?>"><button class="btn btn-sm btn-link text-danger p-0" title="Delete this attachment">delete</button></form><?php endif; ?></div><?php endforeach; if(!empty($GLOBALS['TB_ATTACH_REFUSAL'])): // Task #90 (the #83 card render kept as the belt): the same-name denial renders where the attachments live, not only as the page toast a scanning eye skips. Request-scoped - the follow-up GET renders honestly. ?><div class="alert alert-danger mb-2" role="alert" data-tb-attach-refusal><?=h((string)$GLOBALS['TB_ATTACH_REFUSAL'])?></div><?php endif; ?><div class="alert alert-danger mb-2 d-none" data-tb-attach-deny></div><form method="post" enctype="multipart/form-data" class="mt-3"<?php // Task #90: the chosen file's name decides client-side whether the upload is DENIED before it goes out - the existing names ride the form as data (data-tb-attach-names), a colliding name blocks the submit and renders the denial with the next free -vN suggestion on the deny hook (data-tb-attach-deny); the POST never fires for a colliding name. The server re-checks the rule itself (the #83 card render stays as the belt): a POST that slips past the client is refused before a byte is stored. ?> data-tb-attach-names="<?=h(implode("\n", array_map(static fn(array $a): string => (string)$a['original_name'], $attachments)))?>" onsubmit="var names=this.getAttribute('data-tb-attach-names')||'';var n=this.file&&this.file.files.length?this.file.files[0].name:'';var deny=this.previousElementSibling&&this.previousElementSibling.hasAttribute('data-tb-attach-deny')?this.previousElementSibling:null;if(deny){deny.classList.add('d-none');deny.textContent=''}if(n&&names.split('\n').indexOf(n)!==-1){var stem=n.replace(/\.[^.]*$/,'')||n;var dot=n.lastIndexOf('.');var ext=dot>0?n.slice(dot):'';var sug='';for(var i=1;i<1000;i++){var cand=stem+'-v'+i+ext;if(names.split('\n').indexOf(cand)===-1){sug=cand;break}}if(deny){deny.textContent='An attachment named &quot;'+n+'&quot; already exists here. Same-name uploads are denied - upload a new version under a fresh name: &quot;'+sug+'&quot; (then -v2, -v3, ...). Nothing was uploaded.';deny.classList.remove('d-none')}return false}"><?=csrf_field()?><input type="hidden" name="action" value="upload"><input type="hidden" name="task_id" value="<?=$id?>"><div class="input-group"><input class="form-control" type="file" name="file" required><button class="btn btn-outline-primary">Upload</button></div><?php if($tbIsConnector): ?><div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="send_to_requester" value="1" id="tb-upload-send-flag"><label class="form-check-label" for="tb-upload-send-flag">Send to requester<?=tb_help('Marks the attachment for the connector reply pipeline - the requester receives it with the ticket result (connector tickets only).')?></label></div><?php endif; ?><?=tb_help('Max '.round($config['max_upload_bytes']/1024/1024).' MB. Allowed by detected content type: common images (JPEG, PNG, GIF), PDF, plain text and the diff subtypes - bare .patch/.diff files, ZIP, DOCX and XLSX - the detected content decides, not the file name; the one tie-break: content that sniffs as a non-allowlisted text type (tag-dense prose sniffs text/html or text/csv) falls back to the file\'s own extension - a .txt/.md/.csv/.log uploads as text/plain, a bare .patch/.diff as the diff subtype, while a real .html/.htm stays refused. Uploading a file whose name already exists on this task is denied (#90) - the previous file stays exactly as it is; upload a new version under a fresh name (report.zip exists -> report-v1.zip, then -v2, ...).')?></form></div>

    <div class="card p-4"><h2 class="h5">History</h2><?php /* #142: the full inline list moved to ?page=task_history&task=N (paginated) - the card keeps one compact recent-activity line, the last entry, and the View history button opens the full trail. */ if($historyRows): $r=$historyRows[0]; ?><div class="py-1"><strong><?=h($r['event'])?></strong> <span class="small muted">by <?=tb_user_with_activity($r)?> · <?=h(tb_ago($r['created_at']))?></span> <a class="small text-decoration-none" href="?page=task_history&id=<?=$r['id']?>" title="Full audit of this entry">details</a></div><?php else: ?><div class="small muted">No history yet.</div><?php endif; ?><a class="btn btn-outline-secondary btn-sm mt-2" href="?page=task_history&task=<?=$id?>">View history</a></div></div>
    <div class="col-lg-4"><div class="card p-4"><h2 class="h5">Relationships</h2><?php foreach($links as $l): ?><div class="border-bottom py-2"><span class="badge text-bg-secondary"><?=h($l['link_type'])?></span> <a href="?page=task&id=<?=$l['related_task_id']?>">#<?=$l['related_task_id']?> <?=h($l['title'])?></a><form method="post" class="d-inline"><?=csrf_field()?><input type="hidden" name="action" value="unlink_task"><input type="hidden" name="task_id" value="<?=$id?>"><input type="hidden" name="related_task_id" value="<?=$l['related_task_id']?>"><input type="hidden" name="link_type" value="<?=h($l['link_type'])?>"><input type="hidden" name="context_task" value="<?=$id?>"><button class="btn btn-sm btn-link text-danger">remove</button></form></div><?php endforeach; ?><?php foreach($incomingLinks as $l): // #238: the mirror side of a link created on the other task, inverse label. #298 (2): the mirror side carries its OWN remove button now - the report reverses the read-only design call, a relation must be deletable from both sides; the form posts the OWNING row's ids (so the same unlink_task delete applies) and names this card (context_task) so the save returns here. ?><div class="border-bottom py-2"><span class="badge text-bg-secondary"><?=h(TASK_BOARD_LINK_INVERSE_TYPES[$l['link_type']] ?? $l['link_type'])?></span> <a href="?page=task&id=<?=$l['task_id']?>">#<?=$l['task_id']?> <?=h($l['title'])?></a><form method="post" class="d-inline"><?=csrf_field()?><input type="hidden" name="action" value="unlink_task"><input type="hidden" name="task_id" value="<?=$l['task_id']?>"><input type="hidden" name="related_task_id" value="<?=$id?>"><input type="hidden" name="link_type" value="<?=h($l['link_type'])?>"><input type="hidden" name="context_task" value="<?=$id?>"><button class="btn btn-sm btn-link text-danger">remove</button></form></div><?php endforeach; ?><form method="post" class="mt-3"><?=csrf_field()?><input type="hidden" name="action" value="link_task"><input type="hidden" name="task_id" value="<?=$id?>"><label class="form-label">Link type</label><select class="form-select mb-2" name="link_type"><?php foreach(TASK_BOARD_LINK_TYPES as $linkTypeValue=>$linkTypeLabel): ?><option value="<?=h($linkTypeValue)?>"><?=h($linkTypeLabel)?></option><?php endforeach; ?></select><label class="form-label">Task</label><div class="tb-task-complete" data-tb-task-complete><input type="search" class="form-control" data-tb-task-search placeholder="Type to filter tasks..." aria-label="Search tasks to link" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="tb-related-task-list" aria-autocomplete="list" aria-describedby="tb-related-task-hint"><div class="list-group tb-task-complete-list" id="tb-related-task-list" data-tb-task-list role="listbox" aria-label="Matching tasks" hidden></div></div><div class="form-text mb-1" id="tb-related-task-hint" data-tb-task-hint aria-live="polite"></div><select class="form-select mb-2" name="related_task_id" required data-tb-task-options aria-label="Task to link"><option value="" disabled hidden selected data-tb-task-empty>No matching tasks</option><?php foreach($all->fetchAll() as $a): ?><option value="<?=$a['id']?>">#<?=$a['id']?> - <?=h($a['title'])?></option><?php endforeach; ?></select><button class="btn btn-outline-primary w-100">Add relationship</button></form></div>
    <div class="card p-4 mt-4"><h2 class="h5">Actions</h2><?php if($isArchived): ?><p class="small muted">This task is archived and hidden from the task list.</p><form method="post" class="mb-2"><?=csrf_field()?><input type="hidden" name="action" value="restore_task"><input type="hidden" name="id" value="<?=$id?>"><button class="btn btn-outline-primary w-100">Restore task</button></form><form method="post" onsubmit="return confirm('Delete this task permanently? This cannot be undone.')"><?=csrf_field()?><input type="hidden" name="action" value="delete_task"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="return" value="?"><button class="btn btn-outline-danger w-100">Delete permanently</button></form><?php else: ?><form method="post" onsubmit="return confirm('Archive this task? It will be hidden from the task list but can be restored from the archive.')"><?=csrf_field()?><input type="hidden" name="action" value="archive_task"><input type="hidden" name="id" value="<?=$id?>"><button class="btn btn-outline-danger w-100">Archive task</button></form><?php endif; ?></div></div></div>
    <style>/* #237: the autocomplete panel is page-scoped so the shared header stylesheet stays untouched. [hidden] is restated because Bootstrap's .list-group display:flex would beat the UA's [hidden]{display:none} */.tb-task-complete{position:relative}.tb-task-complete-list{position:absolute;top:100%;left:0;right:0;z-index:1050;max-height:280px;overflow-y:auto;box-shadow:0 .5rem 1rem rgba(0,0,0,.175)}.tb-task-complete-list[hidden]{display:none}.tb-task-complete-item{cursor:pointer}.tb-task-complete-item.active{color:var(--bs-white,#fff);background:var(--bs-primary,#0d6efd);border-color:var(--bs-primary,#0d6efd)}</style>
    <script>
    // Task #237: the relationship picker is ONE input - an autocomplete
    // combobox. Task #180 delivered a search input that filters the native
    // select's option list, and its v2 opened that select's own dropdown with
    // showPicker() on every keystroke - but while the native popup is open it
    // owns the keyboard, so focus left the search input and the report's
    // typing stopped ("when I start typing something the dropdown select
    // opens and gets active (focus on it) and I can not continue typing").
    // This version removes the native picker from the typing path entirely:
    // the matches render in a custom listbox panel under the SAME input, so
    // every keystroke stays in the input and nothing ever steals the focus.
    // The #180 v1 rules keep their exact semantics: a case-insensitive
    // substring match on "#id - title", exactly one match preselects itself,
    // a filter that hides the picked task resets the selection instead of
    // silently linking an invisible option, an emptied search (Escape)
    // restores the full list, and Enter cannot submit mid-search on an empty
    // selection. The native <select> stays in the form as the real value
    // holder - the JS only drives its value and hides it - so without JS the
    // plain unfiltered dropdown still works, the markup `required` still
    // guards it, and the server-side guards are unchanged.
    (function(){
        var input=document.querySelector('[data-tb-task-search]');
        var select=document.querySelector('[data-tb-task-options]');
        var hint=document.querySelector('[data-tb-task-hint]');
        var panel=document.querySelector('[data-tb-task-list]');
        var wrap=input?input.closest('[data-tb-task-complete]'):null;
        var form=input?input.closest('form'):null;
        if(!input||!select||!hint||!panel||!wrap){return;}
        var options=[].filter.call(select.options,function(o){return !o.hasAttribute('data-tb-task-empty');});
        var total=options.length;
        var matches=[],active=-1;
        // The select is the hidden value holder now. Native validation would
        // try to anchor its "please select" bubble on a display:none control
        // and fail, so the JS owns the empty-pick guard instead: a submit
        // with nothing picked is refused right here, with the reason in the
        // hint. Without JS the select keeps its markup `required` and the
        // native bubble still works.
        select.required=false;
        select.classList.add('d-none');
        input.setAttribute('role','combobox');
        input.setAttribute('aria-autocomplete','list');
        input.setAttribute('aria-controls',panel.id);
        function setExpanded(v){
            panel.hidden=!v;
            input.setAttribute('aria-expanded',v?'true':'false');
            if(!v){active=-1;input.removeAttribute('aria-activedescendant');}
        }
        function setActive(i){
            active=-1;
            var rows=panel.querySelectorAll('[data-tb-task-option]');
            if(i<0||i>=rows.length){input.removeAttribute('aria-activedescendant');return;}
            active=i;
            for(var j=0;j<rows.length;j++){
                var on=(j===i);
                rows[j].classList.toggle('active',on);
                rows[j].setAttribute('aria-selected',on?'true':'false');
            }
            input.setAttribute('aria-activedescendant',rows[i].id);
            if(rows[i].scrollIntoView){try{rows[i].scrollIntoView({block:'nearest'});}catch(e){/* older engines just scroll without options */}}
        }
        function render(){
            var q=input.value.trim().toLowerCase();
            matches=[];
            for(var i=0;i<total;i++){
                var o=options[i];
                if(q===''||o.text.toLowerCase().indexOf(q)!==-1){matches.push(o);}
            }
            var shown=matches.length;
            panel.innerHTML='';
            for(var k=0;k<shown;k++){
                var row=document.createElement('div');
                row.className='list-group-item list-group-item-action tb-task-complete-item';
                row.setAttribute('role','option');
                row.setAttribute('aria-selected','false');
                row.id='tb-related-task-opt-'+k;
                row.setAttribute('data-tb-task-option',matches[k].value);
                row.textContent=matches[k].text;
                panel.appendChild(row);
            }
            if(shown===0&&q!==''){
                var none=document.createElement('div');
                none.className='list-group-item tb-task-complete-item disabled';
                none.setAttribute('aria-disabled','true');
                none.textContent='No matching tasks';
                panel.appendChild(none);
            }
            if(q!==''){
                if(shown===1){select.value=matches[0].value;}
                else{
                    var picked=select.selectedOptions[0];
                    var kept=false;
                    for(var m=0;m<shown;m++){if(matches[m]===picked){kept=true;break;}}
                    if(!picked||!kept||picked.hasAttribute('data-tb-task-empty')){select.value='';}
                }
            }
            if(hint){
                if(total===0){hint.textContent='No other tasks can be linked yet.';}
                else if(q===''){
                    var pickedNow=select.selectedOptions[0];
                    if(pickedNow&&pickedNow.value!==''&&!pickedNow.hasAttribute('data-tb-task-empty')){
                        hint.textContent='Picked: '+pickedNow.text+' - press "Add relationship" to link it.';
                    }else{
                        hint.textContent='Type to filter '+(total===1?'the 1 task':'the '+total+' tasks')+' below.';
                    }
                }
                else if(shown===0){hint.textContent='No task matches your search.';}
                else{hint.textContent=(shown===1?'1 task matches - pick it below.':shown+' of '+total+' tasks match - pick one below.');}
            }
        }
        function pick(i){
            var o=matches[i];
            if(!o){return;}
            select.value=o.value;
            // #273: the pick fills the search input with the full text of the
            // clicked row ("#id - title"), so the box no longer keeps the
            // typed keyword after a pick - the filter shows exactly what is
            // about to be linked. Setting the value programmatically fires no
            // input event, so the panel simply closes and the hidden select
            // keeps the picked value; editing the text afterwards re-filters
            // through the normal input path exactly as before, and Escape
            // still empties the box and restores the full list.
            input.value=o.text;
            setExpanded(false);
            hint.textContent='Picked: '+o.text+' - press "Add relationship" to link it.';
        }
        function openPanel(){
            render();
            if(total===0){return;}
            setExpanded(true);
            setActive(matches.length>0?0:-1);
        }
        input.addEventListener('input',openPanel);
        input.addEventListener('focus',openPanel);
        input.addEventListener('keydown',function(e){
            if(e.key==='ArrowDown'){e.preventDefault();if(!panel.hidden){if(matches.length>0){setActive(Math.min(active+1,matches.length-1));}}else{openPanel();}}
            else if(e.key==='ArrowUp'){e.preventDefault();if(!panel.hidden){if(matches.length>0){setActive(Math.max(active-1,0));}}else{openPanel();}}
            // Enter picks the highlighted match while the panel is open; it
            // only submits once a real task is picked - mid-search it would
            // trip the required validation on an empty selection.
            else if(e.key==='Enter'){if(!panel.hidden&&active>=0){e.preventDefault();pick(active);}else if(select.value===''){e.preventDefault();}}
            else if(e.key==='Escape'){input.value='';render();setExpanded(false);}
        });
        // The pick happens on mousedown and the default is prevented, so the
        // focus never leaves the input - click and touch pick the row without
        // moving the caret (the #237 bug was exactly a focus that moved).
        panel.addEventListener('mousedown',function(e){
            var row=e.target.closest('[data-tb-task-option]');
            if(!row){return;}
            e.preventDefault();
            var rows=panel.querySelectorAll('[data-tb-task-option]');
            for(var j=0;j<rows.length;j++){if(rows[j]===row){pick(j);break;}}
        });
        input.addEventListener('blur',function(){setExpanded(false);});
        document.addEventListener('mousedown',function(e){if(!wrap.contains(e.target)){setExpanded(false);}});
        if(form){
            form.addEventListener('submit',function(e){
                if(select.value===''){
                    e.preventDefault();
                    hint.textContent='No task picked - search and pick a task from the list first.';
                }
            });
        }
        render();
    })();
    </script>
    <?=tb_mention_complete_script((string)json_encode(['[data-tb-mention]']))?>
    <?php if (!$isArchived) tb_assignee_pick_assets($pdo); // #297: the click-and-select assignee editor serves live tasks only ?>
    <?php render_footer(); exit;
}

if ($page==='project_edit' || $page==='project_new') {
    $id=(int)($_GET['id']??0); $project=['id'=>0,'name'=>'','description'=>'']; $selected=[];
    if($id){$found=find_project($pdo,$id);
        if(!$found){http_response_code(404);exit('Project not found.');}
        $project=$found;
        $s=$pdo->prepare('SELECT user_id FROM project_assignees WHERE project_id=?');$s->execute([$id]);$selected=array_map('intval',array_column($s->fetchAll(),'user_id'));}
    $users=user_options($pdo);$ptpls=$id?[]:$pdo->query("SELECT id,name,description FROM templates WHERE type='project' ORDER BY name")->fetchAll();
    render_header($id?'Edit project':'New project',$config,$error); ?>
    <div class="card p-4"><h2 class="h4"><?= $id?'Edit project':'Create project' ?></h2><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="save_project"><input type="hidden" name="id" value="<?=$id?>"><?php if(!$id && $ptpls): ?><div class="mb-3"><label class="form-label">Template <?=tb_help('Choosing a template fills the description below with the template text.')?></label><select class="form-select" id="project-template"><option value="">No template</option><?php foreach($ptpls as $tp): ?><option value="<?=$tp['id']?>" data-description="<?=h($tp['description'])?>"><?=h($tp['name'])?></option><?php endforeach; ?></select></div><?php endif; ?><div class="mb-3"><label class="form-label">Name</label><input class="form-control" name="name" maxlength="200" value="<?=h(tb_form_kept('name', (string)$project['name']))?>" required></div><div class="mb-3"><label class="form-label">Description</label><?php tb_markdown_editor_request(); ?><textarea class="form-control" name="description" rows="5" data-tb-markdown><?=h(tb_form_kept('description', (string)$project['description']))?></textarea></div><div class="mb-3"><label class="form-label">Assignees <?=tb_help('Use Ctrl/Cmd to select multiple people.')?></label><select class="form-select" name="assignees[]" multiple size="5"><?php foreach($users as $u): ?><option value="<?=$u['id']?>" <?=in_array((int)$u['id'], array_map('intval', (array)($GLOBALS['TB_FAILED_POST']['assignees'] ?? $selected)), true)?'selected':''?>><?=h($u['display_name'])?></option><?php endforeach; ?></select></div><button class="btn btn-primary">Save project</button> <a class="btn btn-outline-secondary" href="?page=projects">Cancel</a></form></div>
    <?php if(!$id && $ptpls): ?><script>
(function(){
var sel=document.getElementById('project-template');
if(!sel)return;
sel.addEventListener('change',function(){
    var o=sel.options[sel.selectedIndex];
    if(!o||o.value==='')return;
    var d=o.getAttribute('data-description');
    if(d!==null){document.querySelector('textarea[name=description]').value=d;}
});
})();
</script><?php endif; ?>
    <?php tb_multiselect_count_assets(); // #134: live selected count on the project form's assignees select ?>
    <?php render_footer(); exit;
}

if ($page==='project') {
    $id=(int)($_GET['id']??0);$s=$pdo->prepare('SELECT pr.*,u.display_name creator,u.last_seen_at creator_last_seen,u.logged_out creator_logged_out FROM projects pr LEFT JOIN users u ON u.id=pr.created_by WHERE pr.id=?');$s->execute([$id]);$pr=$s->fetch();
    if(!$pr){http_response_code(404);exit('Project not found.');}
    $s=$pdo->prepare('SELECT u.display_name,u.last_seen_at,u.logged_out FROM project_assignees pa JOIN users u ON u.id=pa.user_id WHERE pa.project_id=?');$s->execute([$id]);$projectAssignees=$s->fetchAll();
    $s=$pdo->prepare('SELECT t.id,t.title,t.updated_at,t.status_id,t.workflow_id,s.name status_name,s.color status_color FROM tasks t JOIN statuses s ON s.id=t.status_id WHERE t.project_id=? ORDER BY t.updated_at DESC');$s->execute([$id]);$projectTasks=$s->fetchAll();
    // Know-how → project link (#184): the project page lists the know-hows
    // assigned to it, newest update first, the same shape the task card uses.
    $s=$pdo->prepare('SELECT d.id,d.title,d.updated_at FROM documents d WHERE d.project_id=? ORDER BY d.updated_at DESC, d.id DESC');$s->execute([$id]);$projectKnowHows=$s->fetchAll();
    // Project attachments (#36): the same fetch shape the task page uses
    // (newest first, uploader activity fields ride along for the byline).
    $s=$pdo->prepare('SELECT pa.*,u.display_name,u.last_seen_at,u.logged_out FROM project_attachments pa LEFT JOIN users u ON u.id=pa.user_id WHERE pa.project_id=? ORDER BY pa.created_at DESC, pa.id DESC');$s->execute([$id]);$projectAttachments=$s->fetchAll();
    render_header('Project #'.$id,$config,$error); ?>
    <div class="d-flex justify-content-between align-items-start mb-3 tb-page-head tb-page-head-start"><div><div class="muted">Project #<?=$id?></div><h1 class="h3"><?=h($pr['name'])?></h1></div><a class="btn btn-primary" href="?page=project_edit&id=<?=$id?>">Edit project</a></div>
    <div class="row g-4"><div class="col-lg-8"><div class="card p-4 mb-4"><div class="prewrap"><?=tb_markdown((string)$pr['description'])?></div><hr><div class="small muted">Created by <?=tb_user_with_activity(['display_name'=>$pr['creator'],'last_seen_at'=>$pr['creator_last_seen']??null])?> · <?=h(tb_ago($pr['created_at']))?> · Updated <?=h(tb_ago($pr['updated_at']))?></div><div class="mt-2"><strong>Assignees:</strong> <?php $assigneeHtml=[];foreach($projectAssignees as $au){$assigneeHtml[]=tb_user_with_activity($au);}echo implode(', ',$assigneeHtml)?:'Unassigned';?></div></div>
    <div class="card p-4 mb-4"><h2 class="h5">Tasks in this project</h2><?php foreach($projectTasks as $pt): ?><div class="border-bottom py-2 d-flex justify-content-between"><a class="text-decoration-none" href="?page=task&id=<?=$pt['id']?>">#<?=$pt['id']?> · <?=h($pt['title'])?></a><?=tb_status_click_select($pdo,$pt,tb_status_badge((string)$pt['status_name'], $pt['status_color'] ?? null, $pdo))?></div><?php endforeach; ?><?php if(!$projectTasks): ?><p class="muted mb-0">No tasks in this project yet.</p><?php endif; ?><div class="mt-3"><a class="btn btn-sm btn-outline-primary" href="?page=tasks&project=<?=$id?>">Tasks…</a> <span class="small muted">Opens the task list filtered to this project.</span></div></div>
    <div class="card p-4 mb-4"><h2 class="h5">Know-hows in this project</h2><?php foreach($projectKnowHows as $pk): ?><div class="border-bottom py-2 d-flex justify-content-between"><a class="text-decoration-none" href="?page=document&id=<?=$pk['id']?>"><?=h($pk['title'])?></a><span class="small muted">updated <?=h(tb_ago($pk['updated_at']))?></span></div><?php endforeach; ?><?php if(!$projectKnowHows): ?><p class="muted mb-0">No know-hows in this project yet.</p><?php endif; ?><div class="mt-3"><a class="btn btn-sm btn-outline-primary" href="?page=documents">Know-hows…</a> <span class="small muted">Opens the knowledge base.</span></div></div>
    <div class="card p-4 mb-4"><h2 class="h5">Attachments</h2><?php foreach($projectAttachments as $pa): ?><div class="d-flex justify-content-between border-bottom py-2"><a href="?page=project_download&id=<?=$pa['id']?>" download><?=h($pa['original_name'])?></a><span class="small muted"><?=tb_user_with_activity($pa)?> · <?=number_format($pa['file_size']/1024,1)?> KB · <?=h(tb_ago($pa['created_at']))?></span><?php if(is_admin()||(int)$pa['user_id']===(int)user()['id']): ?><form method="post" class="d-inline" onsubmit="return confirm('Delete this attachment permanently?')"><?=csrf_field()?><input type="hidden" name="action" value="project_delete_attachment"><input type="hidden" name="attachment_id" value="<?=$pa['id']?>"><button class="btn btn-sm btn-link text-danger p-0" title="Delete this attachment">delete</button></form><?php endif; ?></div><?php endforeach; if(!$projectAttachments): ?><div class="small muted">No attachments yet.</div><?php endif; if(!empty($GLOBALS['TB_ATTACH_REFUSAL'])): // Task #90 (the #83 card render kept as the belt): the project surface carries the same card-level denial render as the task path. ?><div class="alert alert-danger mb-2" role="alert" data-tb-attach-refusal><?=h((string)$GLOBALS['TB_ATTACH_REFUSAL'])?></div><?php endif; ?><div class="alert alert-danger mb-2 d-none" data-tb-attach-deny></div><form method="post" enctype="multipart/form-data" class="mt-3"<?php // Task #90: the project surface's client denial, the task surface's shape aimed at the project - a colliding name blocks the submit and renders the denial with the next free -vN suggestion (data-tb-attach-deny); the POST never fires for a colliding name, and the server re-checks the rule itself (the #83 card render stays as the belt). ?> data-tb-attach-names="<?=h(implode("\n", array_map(static fn(array $pa): string => (string)$pa['original_name'], $projectAttachments)))?>" onsubmit="var names=this.getAttribute('data-tb-attach-names')||'';var n=this.file&&this.file.files.length?this.file.files[0].name:'';var deny=this.previousElementSibling&&this.previousElementSibling.hasAttribute('data-tb-attach-deny')?this.previousElementSibling:null;if(deny){deny.classList.add('d-none');deny.textContent=''}if(n&&names.split('\n').indexOf(n)!==-1){var stem=n.replace(/\.[^.]*$/,'')||n;var dot=n.lastIndexOf('.');var ext=dot>0?n.slice(dot):'';var sug='';for(var i=1;i<1000;i++){var cand=stem+'-v'+i+ext;if(names.split('\n').indexOf(cand)===-1){sug=cand;break}}if(deny){deny.textContent='An attachment named &quot;'+n+'&quot; already exists here. Same-name uploads are denied - upload a new version under a fresh name: &quot;'+sug+'&quot; (then -v2, -v3, ...). Nothing was uploaded.';deny.classList.remove('d-none')}return false}"><?=csrf_field()?><input type="hidden" name="action" value="project_upload"><input type="hidden" name="project_id" value="<?=$id?>"><div class="input-group"><input class="form-control" type="file" name="file" required><button class="btn btn-outline-primary">Upload</button></div><?=tb_help('Max '.round($config['max_upload_bytes']/1024/1024).' MB. Allowed by detected content type: common images (JPEG, PNG, GIF), PDF, plain text, ZIP, DOCX and XLSX - the detected content decides, not the file name; the one tie-break: content that sniffs as a non-allowlisted text type (tag-dense prose sniffs text/html or text/csv) falls back to the file\'s own extension - a .txt/.md/.csv/.log uploads as text/plain, a bare .patch/.diff as the diff subtype, while a real .html/.htm stays refused. Uploading a file whose name already exists on this project is denied (#90) - the previous file stays exactly as it is; upload a new version under a fresh name (report.zip exists -> report-v1.zip, then -v2, ...).')?></form></div></div>
    <div class="col-lg-4"><div class="card p-4"><h2 class="h5">Actions</h2><form method="post" onsubmit="return confirm('Delete this project permanently? The tasks will be kept but lose their project.')"><?=csrf_field()?><input type="hidden" name="action" value="delete_project"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="return" value="?page=projects"><button class="btn btn-outline-danger w-100">Delete project</button></form></div></div></div>
    <?php render_footer(); exit;
}

// ---- Projects list v2 (Task #81, the #57 refactor recipe) -----------------
// The projects list rebuilt on the shared CRUD list engine (src/crud.php):
// the count/page/fetch query, the URL builder, the sortable table skeleton,
// the pagination window and the bulk-select wiring come from the abstraction.
// The list stays unfiltered exactly like before (no search card yet - the
// parity tests pin the same feature set), and the shared sort_header() took
// over from the page's private header copy, so the a11y markup matches the
// other lists from now on.
if ($page === 'projects') {
    $projectsPage = 'projects';
    $list=tb_crud_list([
        'pdo'=>$pdo,
        'table'=>'projects pr',
        'select'=>'pr.id,pr.name,pr.updated_at,pr.created_by,(SELECT COUNT(*) FROM tasks t WHERE t.project_id=pr.id) task_count',
        'where'=>[],
        'params'=>[],
        'sortColumns'=>[
            'name'=>'pr.name {dir}',
            'tasks'=>'task_count {dir}',
            'updated'=>'pr.updated_at {dir}',
        ],
        'defaultSort'=>'updated',
        'defaultDir'=>'desc',
        'orderBySuffix'=>'pr.id {dir}',
    ]);
    $projects=$list['rows'];$projectSort=$list['sort'];$totalProjects=$list['total'];$totalPages=$list['pages'];$projectPage=$list['page'];
    $projectsUrl=tb_crud_url_builder($projectsPage,['sort','dir']);
    $projectAssignees=project_assignees_by_project($pdo, array_column($projects,'id'));
    $projectColumns=[
        ['header'=>'<th class="ps-3" style="width:36px"><input type="checkbox" class="form-check-input" id="check-all-projects" aria-label="Select all projects on this page"></th>','cell'=>fn(array $pr): string => '<td class="ps-3"><input type="checkbox" class="form-check-input project-row-check" name="project_ids[]" value="'.$pr['id'].'" aria-label="Select project #'.$pr['id'].'"></td>'],
        ['label'=>'Project','sortKey'=>'name','sort'=>$projectSort,'url'=>$projectsUrl,'cell'=>fn(array $pr): string => '<td><a class="fw-semibold text-decoration-none" href="?page=project&id='.$pr['id'].'">#'.$pr['id'].' · '.h($pr['name']).'</a></td>'],
        ['label'=>'Assignees','cell'=>function(array $pr) use ($projectAssignees): string {
            $puHtml=[];foreach($projectAssignees[(int)$pr['id']]??[] as $pu){$puHtml[]=tb_user_with_activity($pu);}
            return '<td>'.(implode(', ',$puHtml)?:'—').'</td>';
        }],
        ['label'=>'Tasks','sortKey'=>'tasks','sort'=>$projectSort,'url'=>$projectsUrl,'cell'=>fn(array $pr): string => '<td class="text-nowrap"><span class="me-2">'.$pr['task_count'].' task'.($pr['task_count']===1?'':'s').'</span><a class="btn btn-sm btn-outline-primary" href="?page=tasks&project='.$pr['id'].'">Tasks…</a></td>'],
        ['label'=>'Updated','sortKey'=>'updated','sort'=>$projectSort,'url'=>$projectsUrl,'cell'=>fn(array $pr): string => '<td class="small muted">'.h(tb_ago($pr['updated_at'])).'</td>'],
        ['label'=>'Actions','cell'=>function(array $pr): string {
            $canDelete=is_admin()||(int)$pr['created_by']===(int)user()['id'];
            return '<td class="text-nowrap"><a class="btn btn-sm btn-outline-secondary" href="?page=project_edit&id='.$pr['id'].'">Edit</a>'.($canDelete ? ' <button type="submit" class="btn btn-sm btn-outline-danger" form="delete-project-'.$pr['id'].'">Delete</button>' : '').'</td>';
        }],
    ];
    ob_start(); ?>
<button type="submit" class="btn btn-outline-danger" id="bulk-projects-btn" disabled>Delete selected (<span id="bulk-projects-count">0</span>)</button>
    <?php $bulkControls=trim(ob_get_clean());
    render_header('Projects',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Projects</h1><div class="muted"><?=$totalProjects?> project<?=$totalProjects===1?'':'s'?></div></div><a class="btn btn-primary" href="?page=project_new">+ New project</a></div>
    <form method="post" id="bulk-projects-form" onsubmit="return confirm('Delete all selected projects permanently?')"><?=csrf_field()?><input type="hidden" name="action" value="bulk_delete_projects"><input type="hidden" name="return" value="<?=h($projectsUrl(['p'=>$projectPage]))?>"><?php foreach (['sort','dir'] as $fk): if(($_GET[$fk]??'')!==''): ?><input type="hidden" name="<?=$fk?>" value="<?=h($_GET[$fk])?>"><?php endif; endforeach; ?>
    <div class="card"><?=tb_crud_table(['columns'=>$projectColumns,'rows'=>$projects,'emptyText'=>'No projects yet.','emptyColspan'=>6])?></div>
    <?php echo tb_crud_pagination(['ariaLabel'=>'Project list pages','page'=>$projectPage,'pages'=>$totalPages,'url'=>$projectsUrl,'trailing'=>$bulkControls]), "\n"; ?>
    </form>
    <?php foreach($projects as $pr): if(is_admin()||(int)$pr['created_by']===(int)user()['id']): ?><form method="post" id="delete-project-<?=$pr['id']?>" class="d-none" onsubmit="return confirm('Delete project #<?=$pr['id']?> permanently?')"><?=csrf_field()?><input type="hidden" name="action" value="delete_project"><input type="hidden" name="id" value="<?=$pr['id']?>"><input type="hidden" name="return" value="<?=h($projectsUrl(['p'=>$projectPage]))?>"></form><?php endif; endforeach; ?>
    <?=tb_crud_bulk_select_script(['selectAllId'=>'check-all-projects','rowClass'=>'project-row-check','bulkButtonId'=>'bulk-projects-btn','countId'=>'bulk-projects-count','regionSwapEvent'=>false])?>
    <?php render_footer(); exit;
}


// ---- Templates list (v2 since #82) ----------------------------------------------------------
// The templates list, rebuilt on the shared CRUD list engine (src/crud.php):
// the count/page/fetch query, the URL builder, the sortable table skeleton
// and the pagination window come from the abstraction. The type[] multi-select
// filter stays exactly as it was (filter_values() in, allowlisted bound
// parameters out) and the feature set is otherwise unchanged: no text search
// yet, no bulk actions, no realtime region. The shared sort_header() took
// over from the plain <th> headers, so the a11y markup matches the other
// lists from now on. The parity proof is tests/E2E/CrudAbstractionTest.php:
// it pinned this page feature by feature against the classic ?page=templates
// contract. The generated links carry the canonical page name, so bookmarks
// and saved links survive.
if ($page === 'templates') {
    $templatesPage = 'templates';
    // Multi-select filter (#25): the type dropdown submits type[] as an array,
    // legacy scalar ?type=task links still work through filter_values().
    // Values outside the two real template types are ignored.
    $typeFilter=array_values(array_intersect(filter_values('type'),['task','project']));
    $conds=[]; $params=[];
    if ($typeFilter) {
        $conds[] = 't.type IN ('.tb_in_placeholders(count($typeFilter)).')';
        array_push($params, ...$typeFilter);
    }
    $list=tb_crud_list([
        'pdo'=>$pdo,
        'table'=>'templates t',
        'select'=>'t.id,t.type,t.name,t.description,t.updated_at,t.created_by',
        'where'=>$conds,
        'params'=>$params,
        'sortColumns'=>[
            'name'=>'t.name {dir}',
            'type'=>'t.type {dir}, t.name {dir}',
            'updated'=>'t.updated_at {dir}',
        ],
        'defaultSort'=>'name',
        'defaultDir'=>'asc',
        'orderBySuffix'=>'t.id {dir}',
    ]);
    $templates=$list['rows'];$templateSort=$list['sort'];$totalTemplates=$list['total'];$totalPages=$list['pages'];$templatePage=$list['page'];
    $templatesUrl=tb_crud_url_builder($templatesPage,['type']);
    $templateColumns=[
        ['label'=>'Name','sortKey'=>'name','sort'=>$templateSort,'url'=>$templatesUrl,'cell'=>fn(array $tp): string => '<td><a class="fw-semibold text-decoration-none" href="?page=template_edit&id='.$tp['id'].'">'.h($tp['name']).'</a></td>'],
        ['label'=>'Type','sortKey'=>'type','sort'=>$templateSort,'url'=>$templatesUrl,'cell'=>fn(array $tp): string => '<td><span class="badge text-bg-secondary">'.h($tp['type']).'</span></td>'],
        ['label'=>'Description','cell'=>function(array $tp): string {
            $desc=(string)$tp['description']; $short=preg_replace('/^(.{0,140}).*$/su','$1',$desc);
            return '<td class="small muted" style="max-width:32rem">'.tb_markdown_inline($short).(strlen($desc)>strlen($short)?'&hellip;':'').'</td>';
        }],
        ['label'=>'Updated','sortKey'=>'updated','sort'=>$templateSort,'url'=>$templatesUrl,'cell'=>fn(array $tp): string => '<td class="small muted">'.h(tb_ago($tp['updated_at'])).'</td>'],
        ['label'=>'Actions','cell'=>function(array $tp): string {
            $canDelete=is_admin()||(int)$tp['created_by']===(int)user()['id'];
            return '<td class="text-nowrap"><a class="btn btn-sm btn-outline-secondary" href="?page=template_edit&id='.$tp['id'].'">Edit</a>'.($canDelete ? ' <form method="post" class="d-inline" onsubmit="return confirm(\'Delete this template permanently?\')">'.csrf_field().'<input type="hidden" name="action" value="delete_template"><input type="hidden" name="id" value="'.$tp['id'].'"><button class="btn btn-sm btn-outline-danger">Delete</button></form>' : '').'</td>';
        }],
    ];
    render_header('Templates',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Templates</h1><div class="muted"><?=$totalTemplates?> template<?=$totalTemplates===1?'':'s'?></div></div><a class="btn btn-primary" href="?page=template_new">+ New template</a></div>
    <div class="card p-3 mb-3"><form class="row g-2"><input type="hidden" name="page" value="<?=$templatesPage?>"><div class="col-md-3"><label class="form-label small muted mb-1">Template types <?=tb_help('Hold Ctrl/Cmd to select several.')?></label><select class="form-select" name="type[]" multiple size="2" aria-label="Filter by template types"><option value="task" <?=in_array('task',$typeFilter,true)?'selected':''?>>Task templates</option><option value="project" <?=in_array('project',$typeFilter,true)?'selected':''?>>Project templates</option></select></div><div class="col-md-3 d-grid align-self-end"><button class="btn btn-outline-primary">Filter</button></div></form></div>
    <div class="card"><?=tb_crud_table(['columns'=>$templateColumns,'rows'=>$templates,'emptyText'=>'No templates found.','emptyColspan'=>5])?></div>
    <?php if($totalPages>1): echo tb_crud_pagination(['ariaLabel'=>'Template list pages','page'=>$templatePage,'pages'=>$totalPages,'url'=>$templatesUrl]), "\n"; endif; ?>
    <?php tb_multiselect_count_assets(); // #134: live selected count on the template types filter ?>
    <?php render_footer(); exit;
}

if ($page==='template_new' || $page==='template_edit') {
    $id=(int)($_GET['id']??0); $tpl=['id'=>0,'type'=>'task','name'=>'','description'=>''];
    if($id){$s=$pdo->prepare('SELECT * FROM templates WHERE id=?');$s->execute([$id]);$tpl=$s->fetch() ?: $tpl;}
    render_header($id?'Edit template':'New template',$config,$error); ?>
    <div class="card p-4"><h2 class="h4"><?= $id?'Edit template':'Create template' ?></h2><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="save_template"><input type="hidden" name="id" value="<?=$id?>"><div class="row"><div class="col-md-4 mb-3"><label class="form-label">Type</label><select class="form-select" name="type"><option value="task" <?=tb_form_kept('type', (string)$tpl['type'])==='task'?'selected':''?>>Task</option><option value="project" <?=tb_form_kept('type', (string)$tpl['type'])==='project'?'selected':''?>>Project</option></select></div><div class="col-md-8 mb-3"><label class="form-label">Name</label><input class="form-control" name="name" maxlength="120" value="<?=h(tb_form_kept('name', (string)$tpl['name']))?>" required></div></div><div class="mb-3"><label class="form-label">Description <?=tb_help('Selecting this template on a create page fills the description with this text.')?></label><?php tb_markdown_editor_request(); ?><textarea class="form-control" name="description" rows="6" data-tb-markdown><?=h(tb_form_kept('description', (string)$tpl['description']))?></textarea></div><button class="btn btn-primary">Save template</button> <a class="btn btn-outline-secondary" href="?page=templates">Cancel</a></form></div>
    <?php render_footer(); exit;
}

// ---- Workflows (#187) -------------------------------------------------------------------------
// A workflow is a NAMED KANBAN DEFINITION: it carries its own ordered subset
// of the board's statuses, so the kanban page can render one workflow's board
// at a time and a task can record WHICH workflow's status it holds. The list
// is the shared CRUD engine (search over name/description with the |,%._
// escaping discipline, sortable headers, the 20-row pagination window), the
// create/edit form saves name + description and manages the status members
// with immediate one-click actions (add / remove / up / down), exactly like
// the statuses admin page manages its rows. Viewing needs a signed-in user
// (every page's default); editing and deleting stay creator-or-administrator,
// the same rule the templates page keeps.
if ($page === 'workflows') {
    $workflowsPage = 'workflows';
    // Search (#187): name and description, the same LIKE-escape discipline
    // the know-hows list applies (|, %, _ become escaped literals).
    $conds=[]; $params=[];
    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') {
        $term = str_replace(['|','%','_'],['||','|%','|_'],$q);
        $conds[] = "(w.name LIKE ? ESCAPE '|' OR w.description LIKE ? ESCAPE '|')";
        $params[] = '%' . $term . '%';
        $params[] = '%' . $term . '%';
    }
    // Department filter (#244): the list narrows to one department through
    // the dropdown. The value must be an id of a department that actually
    // exists (validated against the fetched options), so a crafted or stale
    // URL value filters nothing instead of erroring - the same
    // ignore-unknown-values discipline every other list filter keeps.
    $conds[] = tb_workflow_visible_sql('w.'); // #45: WIP workflows are for their creator and admins only
    $departmentOptions=all_departments($pdo);
    $departmentFilter=0;
    $departmentRaw=(string)($_GET['department'] ?? '');
    if ($departmentRaw !== '' && preg_match('/^\d+$/', $departmentRaw)) {
        $candidate=(int)$departmentRaw;
        foreach ($departmentOptions as $departmentOption) {
            if ((int)$departmentOption['id']===$candidate) { $departmentFilter=$candidate; break; }
        }
    }
    if ($departmentFilter) {
        $conds[] = 'w.department_id = ?';
        $params[] = $departmentFilter;
    }
    $list=tb_crud_list([
        'pdo'=>$pdo,
        // The LEFT JOIN (#244) carries each workflow's department name for the
        // Department column; a workflow without a department keeps rendering
        // (the join is nullable), and the COUNT rides the same table clause.
        'table'=>'workflows w LEFT JOIN departments d ON d.id = w.department_id',
        'select'=>'w.id,w.name,w.description,w.sort_order,w.wip,w.updated_at,w.created_by,w.department_id,d.name AS department_name',
        'where'=>$conds,
        'params'=>$params,
        'sortColumns'=>[
            // 'order' is the drag & drop display order (#220): the list's
            // natural order, exactly the one the drop writes. The tie-break
            // rides in each key so pre-#220 rows (sort_order 0) keep id order.
            'order'=>'w.sort_order {dir}, w.id {dir}',
            'name'=>'w.name {dir}, w.id {dir}',
            'department'=>'d.name {dir}, w.name {dir}, w.id {dir}',
            'updated'=>'w.updated_at {dir}, w.id {dir}',
        ],
        'defaultSort'=>'order',
        'defaultDir'=>'asc',
    ]);
    $workflows=$list['rows'];$workflowSort=$list['sort'];$totalWorkflows=$list['total'];$totalPages=$list['pages'];$workflowPageNo=$list['page'];
    // One query for every listed workflow's status members (no N+1): each
    // row's Statuses cell renders the badges in the workflow's own order
    // through the same tb_status_badge helper every other status badge of
    // the board uses, so a stored colour shows here too (#216 - this cell
    // was the last surface still rendering the hard-coded light badge).
    $statusIdsByWorkflow=workflow_status_ids_by_workflow($pdo, array_column($workflows,'id'));
    $statusNames=[]; $statusColors=[];
    foreach (all_statuses($pdo) as $st) {
        $statusNames[(int)$st['id']]=(string)$st['name'];
        $statusColors[(int)$st['id']]=isset($st['color'])?(string)$st['color']:null;
    }
    $workflowsUrl=tb_crud_url_builder($workflowsPage,['q','department']);
    // #220: the drag & drop grip only makes sense in the list's natural
    // order - a name/updated sort or an active search shows a filtered or
    // re-sorted subset, and dragging inside it would move rows the visitor
    // is not even looking at. Outside the natural order the list renders
    // exactly as it did before #220 (no grip, no engine, plain table). The
    // department filter (#244) is a filter like the search: an active one
    // keeps the grip off too - a department-filtered list is a subset, and
    // dragging inside it would reorder rows the visitor is not looking at.
    $wfNaturalOrder=($q==='' && $departmentFilter===0 && $workflowSort['key']==='order' && $workflowSort['dir']==='asc' && $totalWorkflows>0);
    $workflowColumns=[
        // #220: the drag grip + the stored position, only in the natural
        // order (see $wfNaturalOrder above); every other view starts the row
        // with the Name cell like it always did.
        // #232: the Order header joins the shared sortable-header contract -
        // without its sortKey the column rendered a plain th, so once any
        // column sort was active there was NO link back to the natural
        // drag & drop view (Name keeps toggling asc/desc, Updated sorts by
        // date) and the grip was unreachable. Clicking Order now sorts by
        // the natural order (asc brings the grip back, desc is a deliberate
        // reverse view), exactly like every other header of every list.
        ['label'=>'Order','sortKey'=>'order','sort'=>$workflowSort,'url'=>$workflowsUrl,'cell'=>function(array $wf) use ($wfNaturalOrder): string {
            if (!$wfNaturalOrder) return '<td class="small muted">'.$wf['sort_order'].'</td>';
            return '<td class="text-nowrap"><div class="d-flex align-items-center px-2 text-secondary user-select-none" draggable="true" data-tb-workflow-handle title="Drag to reorder" aria-label="Drag to reorder workflow '.h($wf['name']).'"><span aria-hidden="true">&#8942;&#8942;</span></div><span class="small muted ms-1">#'.$wf['sort_order'].'</span></td>';
        }],
        ['label'=>'Name','sortKey'=>'name','sort'=>$workflowSort,'url'=>$workflowsUrl,'cell'=>fn(array $wf): string => '<td><a class="fw-semibold text-decoration-none" href="?page=workflow_edit&id='.$wf['id'].'">'.h($wf['name']).'</a></td>'],
        // #244: the department each workflow is filed under; an unassigned
        // workflow renders the em-dash placeholder the other nullable cells
        // use.
        ['label'=>'Department','sortKey'=>'department','sort'=>$workflowSort,'url'=>$workflowsUrl,'cell'=>fn(array $wf): string => '<td class="small'.((string)($wf['department_name'] ?? '')!==''?'':' muted').'">'.((string)($wf['department_name'] ?? '')!==''?h((string)$wf['department_name']):'&mdash;').'</td>'],
        ['label'=>'Description','cell'=>function(array $wf): string {
            $desc=(string)$wf['description']; $short=preg_replace('/^(.{0,140}).*$/su','$1',$desc);
            return '<td class="small muted" style="max-width:32rem">'.tb_markdown_inline($short).(strlen($desc)>strlen($short)?'&hellip;':'').'</td>';
        }],

        ['label'=>'WIP','cell'=>fn(array $wf): string => '<td class="small">'.((int)($wf['wip'] ?? 0) ? '<span class="badge text-bg-warning" title="Visible to the creator and administrators only">WIP</span>' : '<span class="muted">&mdash;</span>').'</td>'],
        ['label'=>'Kanban statuses','cell'=>function(array $wf) use ($statusIdsByWorkflow,$statusNames,$statusColors,$pdo): string {
            $ids=$statusIdsByWorkflow[(int)$wf['id']] ?? [];
            if (!$ids) return '<td class="small muted">No statuses yet - the workflow has no board.</td>';
            // #264: $pdo must be captured by the use-list like its siblings -
            // an uncaptured read rendered as "Undefined variable $pdo" on the
            // workflow list (the host's display_errors printed the warning
            // inline; the test server logs it, so the suite stayed green) and
            // tb_status_badge fell back to its null-connection form, silently
            // dropping the status instructions tooltip from this cell.
            $badges=array_map(fn(int $sid): string => tb_status_badge($statusNames[$sid] ?? ('#'.$sid), $statusColors[$sid] ?? null, $pdo), $ids);
            return '<td>'.implode(' ',$badges).'</td>';
        }],
        ['label'=>'Updated','sortKey'=>'updated','sort'=>$workflowSort,'url'=>$workflowsUrl,'cell'=>fn(array $wf): string => '<td class="small muted">'.h(tb_ago($wf['updated_at'])).'</td>'],
        ['label'=>'Actions','cell'=>function(array $wf) use ($wfNaturalOrder,$workflows): string {
            $canDelete=is_admin()||(int)$wf['created_by']===(int)user()['id'];
            // #229: the grip's keyboard/AT alternative, only in the natural
            // order (the same scope as the grip - a sorted or searched subset
            // must not submit a partial list) and admin-only like the
            // reorder action itself; sits beside the Edit button exactly like
            // the workflow edit page's own arrows do.
            $arrows=($wfNaturalOrder&&is_admin()) ? tb_reorder_arrow_forms('reorder_workflows', array_map('intval', array_column($workflows,'id')), (int)$wf['id'], (string)$wf['name']) : '';
            return '<td class="text-nowrap"><a class="btn btn-sm btn-outline-secondary" href="?page=workflow_edit&id='.$wf['id'].'">Edit</a>'.($arrows!=='' ? ' '.$arrows : '').($canDelete ? ' <form method="post" class="d-inline">'.csrf_field().'<input type="hidden" name="action" value="toggle_workflow_wip"><input type="hidden" name="id" value="'.$wf['id'].'"><button class="btn btn-sm btn-outline-warning" title="Hide this workflow from everyone but you and administrators while you build it">'.((int)($wf['wip'] ?? 0) ? 'WIP off' : 'WIP on').'</button></form>' : '').($canDelete ? ' <form method="post" class="d-inline" onsubmit="return confirm(\'Delete this workflow? Its tasks keep their statuses and rejoin the classic board.\')">'.csrf_field().'<input type="hidden" name="action" value="delete_workflow"><input type="hidden" name="id" value="'.$wf['id'].'"><button class="btn btn-sm btn-outline-danger">Delete</button></form>' : '').'</td>';
        }],
    ];
    render_header('Workflows',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Workflows</h1><div class="muted"><?=$totalWorkflows?> workflow<?=$totalWorkflows===1?'':'s'?> - a named kanban: pick one on the kanban board to see exactly its columns, and a task scoped to it can only hold one of its statuses</div></div><a class="btn btn-primary" href="?page=workflow_new<?= $departmentFilter ? '&amp;department='.$departmentFilter : '' ?>">+ New workflow</a></div>
    <div class="card p-3 mb-3"><form class="row g-2"><input type="hidden" name="page" value="<?=$workflowsPage?>"><div class="col-md-6"><label class="form-label small muted mb-1" for="wf-search">Search workflows</label><input class="form-control" type="search" name="q" id="wf-search" value="<?=h($q)?>" placeholder="Name or description"></div><div class="col-md-3"><label class="form-label small muted mb-1" for="wf-department">Department</label><select class="form-select" name="department" id="wf-department"><option value="">All departments</option><?php foreach($departmentOptions as $departmentOption): ?><option value="<?=$departmentOption['id']?>" <?=$departmentFilter===(int)$departmentOption['id']?'selected':''?>><?=h((string)$departmentOption['name'])?></option><?php endforeach; ?></select></div><div class="col-md-2 d-grid align-self-end"><button class="btn btn-outline-primary">Search</button></div><div class="col-md-1 d-grid align-self-end"><a class="btn btn-outline-secondary" href="?page=workflows" title="Clear the search and the department filter">Clear</a></div></form></div>
    <div class="card"><?=tb_crud_table(['columns'=>$workflowColumns,'rows'=>$workflows,'emptyText'=>($q!==''||$departmentFilter?'No workflow matches the filters.':'No workflows yet - create the first one to shape a kanban board.'),'emptyColspan'=>7,'rowAttrs'=>($wfNaturalOrder?fn(array $wf): string => 'data-tb-workflow-row data-workflow-id="'.$wf['id'].'"':null),'bodyAttrs'=>($wfNaturalOrder?'data-tb-workflow-list':'')])?></div>
    <?php if($wfNaturalOrder): ?><p class="small muted mt-2">Drag a row by its grip to set the list order - the dashed gap shows exactly where the drop will land. On a phone or tablet press and hold the grip until the row lifts, then move it. Can't drag? The up/down arrows in the Actions column move a row one step. The order here is the natural order of this page; the workflow pickers keep name order.</p><?=tb_reorder_list_style(['overClass'=>'tb-workflow-over','noselectClass'=>'tb-workflow-noselect','gapClass'=>'tb-workflow-gap'])?><?=tb_reorder_list_script([
        'note' => "// Drag & drop ordering of the workflow list (#220): the same engine the\n// statuses page ships for its rows (#156), emitted from the one shared\n// tb_reorder_list_script() source with this page's selectors, attribute\n// names, class names and action - the drop reorders the tbody rows and\n// POSTS their new id order through a plain form, and the server renumbers\n// workflows.sort_order 1..N so the page renders in the dropped order.",
        'listSel' => '[data-tb-workflow-list]',
        'rowAttr' => 'data-tb-workflow-row',
        'idAttr' => 'data-workflow-id',
        'handleAttr' => 'data-tb-workflow-handle',
        'gapAttr' => 'data-tb-workflow-gap',
        'gapTag' => 'tr',
        'gapClass' => 'tb-workflow-gap',
        'dragClass' => 'tb-workflow-dragging',
        'overClass' => 'tb-workflow-over',
        'noselectClass' => 'tb-workflow-noselect',
        'action' => 'reorder_workflows',
    ])?><?php endif; ?>
    <?php if($totalPages>1): echo tb_crud_pagination(['ariaLabel'=>'Workflow list pages','page'=>$workflowPageNo,'pages'=>$totalPages,'url'=>$workflowsUrl]), "\n"; endif; ?>
    <?php render_footer(); exit;
}

if ($page==='workflow_new' || $page==='workflow_edit') {
    $id = $page==='workflow_edit' ? (int)($_GET['id'] ?? 0) : 0;
    $wf = ['id'=>0,'name'=>'','description'=>'','department_id'=>null,'created_by'=>user()['id']];
    if ($id) {
        $wf = find_workflow($pdo, $id) ?: $wf;
        if (!$wf['id'] || !workflow_visible($wf)) { http_response_code(404); exit('Workflow not found.'); }
    }
    $canManage = $id ? workflow_can_manage($wf) : true;
    $wfStatuses = $id ? workflow_statuses($pdo, $id) : [];
    // Departments (#244): the workflow form's picker. The stored department
    // id rides the same save_workflow action as name and description.
    $wDepartments = all_departments($pdo);
    if (!$id) {
        // #267: the create form opens with the department the visitor filtered
        // the workflow list with - the list's + New workflow button carries the
        // active department filter over as ?department=. The value follows the
        // list filter's own validation discipline (#244): digits only, and it
        // must name a department that actually exists, so a crafted, stale or
        // hand-typed URL value pre-selects nothing instead of erroring. The
        // pick is a pre-filled form default only - the save still validates
        // department_id on its own terms, and the edit page never reads the
        // parameter: the stored department always wins there.
        $departmentRaw=(string)($_GET['department'] ?? '');
        if ($departmentRaw !== '' && preg_match('/^\d+$/', $departmentRaw)) {
            $candidate=(int)$departmentRaw;
            foreach ($wDepartments as $wDepartment) {
                if ((int)$wDepartment['id']===$candidate) { $wf['department_id']=$candidate; break; }
            }
        }
    }
    render_header($id?'Edit workflow':'New workflow',$config,$error); ?>
    <div class="card p-4"><h2 class="h4"><?= $id?'Edit workflow':'Create workflow' ?></h2><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="save_workflow"><input type="hidden" name="id" value="<?=$id?>"><div class="mb-3"><label class="form-label" for="workflow-name">Name</label><input class="form-control" name="name" id="workflow-name" maxlength="120" value="<?=h(tb_form_kept('name', (string)$wf['name']))?>" required></div><div class="mb-3"><label class="form-label" for="workflow-department">Department <?=tb_help('Required: which department this workflow is filed under - the department shows on the workflow list and its filter narrows the list to one department. Manage the departments on the <a href="?page=departments">Departments</a> page.', true)?></label><select class="form-select" name="department_id" id="workflow-department" required><option value="">Choose a department</option><?php foreach($wDepartments as $wDepartment): ?><option value="<?=$wDepartment['id']?>" <?=tb_form_kept('department_id', (string)($wf['department_id'] ?? ''))===(string)$wDepartment['id']?'selected':''?>><?=h((string)$wDepartment['name'])?></option><?php endforeach; ?></select></div><div class="mb-3"><label class="form-label" for="workflow-desc">Description <?=tb_help('What this workflow is for - the description shows on the workflow list\'s search.')?></label><?php tb_markdown_editor_request(); ?><textarea class="form-control" name="description" id="workflow-desc" rows="3" data-tb-markdown><?=h(tb_form_kept('description', (string)$wf['description']))?></textarea></div><button class="btn btn-primary">Save workflow</button> <a class="btn btn-outline-secondary" href="?page=workflows">Cancel</a></form></div>
    <?php if ($id): ?>
    <div class="card p-4 mt-3"><h2 class="h5">Kanban statuses</h2><p class="small muted mb-3">The columns this workflow's kanban board renders, in order. A task scoped to this workflow can only hold one of these statuses - on the task form, the quick changes and the kanban drop alike. The statuses themselves stay the global rows their status edit pages own, and each status serves exactly one workflow: the add picker below lists only the statuses no workflow owns yet, and the status edit page moves a status between workflows. Drag a row by its grip to reorder the statuses - while dragging, a landing space shows exactly where the status will drop. The up and down buttons stay for the keyboard; on a phone or tablet press and hold the grip until the row lifts, then move it.</p><?php if ($canManage): ?><style>/* #217: the #156 drag feedback, page-scoped so the shared header stylesheet stays untouched */.tb-status-over{outline:2px dashed var(--bs-primary,#0d6efd);outline-offset:-2px}.tb-status-noselect{-webkit-touch-callout:none;-webkit-user-select:none;user-select:none}.tb-status-gap{height:34px;border:2px dashed var(--bs-primary,#0d6efd);background:rgba(13,110,253,.08);border-radius:4px;list-style:none;pointer-events:none}.tb-status-dropzone{padding-bottom:56px}</style><?php endif; ?>
    <?php if (!$canManage): ?><p class="small muted">Only a manager, administrator or the workflow creator can change the statuses.</p><?php endif; ?>
<?php #218: the statuses render as a table now - each row carries its status instructions (the how-to text the assignees of a task holding the status follow) and an Edit button that lands on the status edit page, where an administrator changes name, colour, order, completion flag and instructions. #217 (release composition): the same table is the drag & drop surface - the tbody is the drop zone (data-tb-status-list), every row is a drag row (data-tb-status-row) and carries the grip handle (draggable="true" data-tb-status-handle, managers only), the landing gap renders as a <tr> placeholder and the drop submits the row order to reorder_workflow_statuses; the up/down buttons stay for the keyboard and no-JS. ?>
    <?php if ($wfStatuses): ?><div class="table-responsive mb-3"><table class="table table-sm align-middle mb-0"><thead><tr><th scope="col" style="width:1%"><span class="visually-hidden">Reorder</span></th><th scope="col" style="width:22%">Status</th><th scope="col">Instructions</th><th scope="col" class="text-end">Actions</th></tr></thead><tbody data-tb-status-list><?php foreach($wfStatuses as $wsRow): ?><tr data-workflow-status-row data-tb-status-row data-status-id="<?=$wsRow['id']?>"><td class="align-middle"><?php if ($canManage): ?><div class="d-flex align-items-center px-2 text-secondary user-select-none" draggable="true" data-tb-status-handle title="Drag to reorder" aria-label="Drag to reorder status <?=h($wsRow['name'])?>"><span aria-hidden="true">&#8942;&#8942;</span></div><?php endif; ?></td><td><?=tb_status_badge((string)$wsRow['name'], $wsRow['color'] ?? null, $pdo)?></td><td><?=tb_status_instructions_cell($wsRow)?></td><td class="text-nowrap text-end"><?php if (is_admin()): ?><a class="btn btn-sm btn-outline-secondary" href="?page=status_edit&amp;id=<?=$wsRow['id']?>" title="Edit <?=h($wsRow['name'])?> - name, colour, order, completion flag and instructions">Edit</a><?php endif; ?><?php if ($canManage): // #2 v2: the pair rides the same onsubmit arm the drop does - a keyboard reorder round-trips the continuity (capture, overlay, restore) exactly like the drag. ?> <form method="post" class="d-inline" onsubmit="if(window.TBDragReload){TBDragReload.submit(this);return false;}"><?=csrf_field()?><input type="hidden" name="action" value="move_workflow_status"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="status_id" value="<?=$wsRow['id']?>"><input type="hidden" name="dir" value="up"><button class="btn btn-sm btn-outline-secondary" title="Move up" aria-label="Move <?=h($wsRow['name'])?> up">&uarr;</button></form><form method="post" class="d-inline" onsubmit="if(window.TBDragReload){TBDragReload.submit(this);return false;}"><?=csrf_field()?><input type="hidden" name="action" value="move_workflow_status"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="status_id" value="<?=$wsRow['id']?>"><input type="hidden" name="dir" value="down"><button class="btn btn-sm btn-outline-secondary" title="Move down" aria-label="Move <?=h($wsRow['name'])?> down">&darr;</button></form><form method="post" class="d-inline" onsubmit="return confirm('Remove this status from the workflow?')"><?=csrf_field()?><input type="hidden" name="action" value="remove_workflow_status"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="status_id" value="<?=$wsRow['id']?>"><button class="btn btn-sm btn-outline-danger">Remove</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php else: ?><p class="small muted">No statuses yet - this workflow has no board until it gets one.</p><?php endif; ?>
    <?php if ($canManage && is_admin()): // #219: a missing status can be created on the spot - global statuses stay admin-gated like the add_status action, and the created row joins this workflow immediately. ?><form method="post" class="row g-2 align-items-end mt-3 pt-3 border-top" ><?=csrf_field()?><input type="hidden" name="action" value="create_workflow_status"><input type="hidden" name="id" value="<?=$id?>"><div class="col-md-4"><label class="form-label small muted mb-1" for="wf-new-status-name">Create a new status and add it to this workflow</label><input class="form-control" name="name" id="wf-new-status-name" maxlength="40" placeholder="New status label" required value="<?=h(tb_form_kept('name'))// #294: a failed save keeps what was typed ?>"></div><div class="col-md-auto"><label class="form-label small muted mb-1" for="wf-new-status-color">Colour</label><input type="color" class="form-control form-control-color" name="color" id="wf-new-status-color" value="<?=h(tb_form_kept('color', '#6c757d'))?>" title="Status colour"></div><div class="col-md-auto form-check mb-0"><input class="form-check-input" type="checkbox" name="is_done" id="wf-new-status-done" <?=tb_form_kept_checked('is_done')?'checked':''?>><label class="form-check-label small" for="wf-new-status-done">Treat as completed</label></div><div class="col-md-auto d-grid"><button class="btn btn-primary">Create status</button></div><div class="col-md-auto d-flex align-items-end pb-1"><?=tb_help('The new status is a global row (its status edit page owns it) and joins this workflow\'s kanban at the end - no detour needed.', true)?></div></form><?php endif; ?>
    </div>
    <?php if ($canManage && $wfStatuses): ?><script>
// Drag & drop ordering of the workflow's kanban statuses (#217): the grip is
// the native HTML5 draggable, the drop reorders the rows and POSTs their new
// id order through a plain form - the same full-reload round-trip the #154
// kanban drop and the #156 statuses reorder use (the form reuses the page
// session csrf input). The server renumbers workflow_statuses sort_order
// 1..N and the reload shows the new order on the workflow's own kanban board.
(function(){
var list=document.querySelector('[data-tb-status-list]');
if(!list)return;
// #217 round 2: the hover and drop events bind to the scroller wrapper
// around the table, not just the tbody - a pointer below the last row used
// to leave the tbody entirely, so the drop there never reached the list and
// the bottom position was unreachable (the report: "I can not move status
// to the bottom (maybe because the bottom position shown is below the list
// with a few pixels?)" - exactly that dead zone). The wrapper gains a
// padding-bottom landing strip, so hovering and dropping below the table
// still bubble to the handlers; a page without a wrapper binds to the list
// itself and behaves exactly as before.
var zone=list.closest('.table-responsive')||list;
if(zone!==list)zone.classList.add('tb-status-dropzone');
var dragged=null;
// The landing gap (the #156 v3 effect, reused): one placeholder <li> that
// sits exactly where a drop would land right now, so the list always shows
// the actual position as the row is dragged over it. It carries no
// data-status-id, so the submitted order never includes it, and the drop
// inserts the dragged row where the gap stands. (Release composition: the
// drop zone is the statuses table's tbody, so the placeholder is a <tr>.)
var gap=document.createElement('tr');
gap.className='tb-status-gap';
gap.setAttribute('data-tb-status-gap','');
gap.setAttribute('aria-hidden','true');
var removeGap=function(){if(gap.parentNode){gap.parentNode.removeChild(gap);}};
list.addEventListener('dragstart',function(e){
    var handle=e.target.closest&&e.target.closest('[data-tb-status-handle]');
    if(!handle)return;
    dragged=handle.closest('[data-tb-status-row]');
    if(!dragged){e.preventDefault();return;}
    dragged.classList.add('tb-status-dragging');
    try{e.dataTransfer.setData('text/plain',dragged.getAttribute('data-status-id')||'');}catch(err){}
    e.dataTransfer.effectAllowed='move';
});
list.addEventListener('dragend',function(){
    removeGap();
    if(dragged){dragged.classList.remove('tb-status-dragging');dragged=null;}
});
zone.addEventListener('dragover',function(e){
    if(!dragged)return;
    e.preventDefault();
    e.dataTransfer.dropEffect='move';
    // The pointer's Y decides the landing position: above a row's midpoint
    // means before it, below means after it, below the last row means the
    // end of the list - the gap moves with the pointer, so the landing space
    // the report asks for is always the exact drop position.
    // #217 round 2: the measurement runs on the PRISTINE layout - the gap
    // leaves the DOM BEFORE the rows are measured, not after. The gap has
    // layout height (34px + borders), so measuring with the old gap still in
    // place shifted every row below it by that height and the next dragover
    // at the same pointer position computed a different target: the gap
    // oscillated under a stationary pointer and an upward drag could end
    // with the gap flipped back beside the dragged row - the reported
    // "moves only down, never up". The same pointer position now always
    // computes the same landing point, however many dragover events fire.
    removeGap();
    var rows=[].filter.call(list.children,function(el){return el!==dragged&&el.hasAttribute&&el.hasAttribute('data-tb-status-row');});
    var y=e.clientY,target=null;
    for(var i=0;i<rows.length;i++){
        var box=rows[i].getBoundingClientRect();
        if(y<box.top+box.height/2){target=rows[i];break;}
    }
    if(target){list.insertBefore(gap,target);}
    else{list.appendChild(gap);}
});
zone.addEventListener('drop',function(e){
    if(!dragged)return;
    e.preventDefault();
    // The drop lands exactly where the gap showed - the gap is replaced by
    // the dragged row, then the current DOM order is submitted.
    if(gap.parentNode){list.insertBefore(dragged,gap);}
    removeGap();
    dragged.classList.remove('tb-status-dragging');
    var ids=[];
    list.querySelectorAll('[data-tb-status-row]').forEach(function(r){ids.push(r.getAttribute('data-status-id'));});
    var form=document.createElement('form');
    form.method='post';
    form.action=window.location.pathname+window.location.search;
    var field=function(name,value){
        var input=document.createElement('input');
        input.type='hidden';input.name=name;input.value=value;
        form.appendChild(input);
    };
    field('csrf',(document.querySelector('input[name="csrf"]')||{}).value||'');
    field('action','reorder_workflow_statuses');
    field('id','<?=$id?>');
    ids.forEach(function(id){field('order[]',id);});
    document.body.appendChild(form);
    // (#2) the drop's full-reload round-trip keeps the viewport: the shared
    // continuity API (the abstracted kanban #175 round 2 + #222 capture pair)
    // stores both scroll axes, raises the blocking overlay and submits - the
    // reader on the fresh page restores exactly once.
    if(window.TBDragReload){window.TBDragReload.submit(form);}else{form.submit();}
});
})();
// Touch support (the #156 v2 path, reused): the native HTML5 drag above never
// fires on phones and tablets - a finger produces pointer/touch events, not
// dragstart/drop - so the grip would do nothing at all on mobile. The touch
// path mirrors it: press and HOLD the grip (~260 ms) to lift the row (a quick
// swipe still scrolls the page like before), the row follows the finger, the
// row under it lights up (tb-status-over) and lifting the finger posts the
// same reorder_workflow_statuses form the desktop drop submits. Only the grip
// starts a touch drag - the row's buttons keep their normal touch behaviour -
// and the mouse keeps the HTML5 path above.
(function(){
var list=document.querySelector('[data-tb-status-list]');
if(!list||!window.PointerEvent)return;
var dragged=null,pressTimer=null,activePointer=null,startX=0,startY=0,startNext=null,swallowClick=0;
var PICK_DELAY=260,MOVE_SLOP=10,FINGER_LIFT=14;
var rowUnder=function(x,y){
    // elementFromPoint above the fingertip - a straight look at (x, y) finds
    // the lifted row itself, so the aim point rides over the finger
    var el=document.elementFromPoint(x,y-FINGER_LIFT);
    return el&&el.closest?el.closest('[data-tb-status-row]'):null;
};
var place=function(x,y){
    // a row detached from the DOM (a re-render mid-gesture) ends the gesture
    if(!dragged.isConnected){stop(false);return;}
    var aim=y-FINGER_LIFT;
    var row=rowUnder(x,y);
    if(row&&row!==dragged&&row.parentElement===list){
        // above or below the row's midpoint decides before/after - so the
        // bottom of the list is reachable by aiming under the last row
        var box=row.getBoundingClientRect();
        list.insertBefore(dragged,aim>box.top+box.height/2?row.nextElementSibling:row);
    } else if(!row){
        var listBox=list.getBoundingClientRect();
        if(aim>listBox.bottom){list.appendChild(dragged);}
    }
};
var submit=function(){
    var ids=[];
    list.querySelectorAll('[data-tb-status-row]').forEach(function(r){ids.push(r.getAttribute('data-status-id'));});
    var form=document.createElement('form');
    form.method='post';
    // the current URL, exactly like the mouse drop above - a failed reorder
    // re-renders the workflow edit page with the error
    form.action=window.location.pathname+window.location.search;
    var field=function(name,value){
        var input=document.createElement('input');
        input.type='hidden';input.name=name;input.value=value;
        form.appendChild(input);
    };
    field('csrf',(document.querySelector('input[name="csrf"]')||{}).value||'');
    field('action','reorder_workflow_statuses');
    field('id','<?=$id?>');
    ids.forEach(function(id){field('order[]',id);});
    document.body.appendChild(form);
    // (#2) the touch lift arms the same continuity pair the mouse drop does.
    if(window.TBDragReload){window.TBDragReload.submit(form);}else{form.submit();}
};
var stop=function(submitChange){
    if(pressTimer){clearTimeout(pressTimer);pressTimer=null;}
    if(dragged){
        dragged.classList.remove('tb-status-dragging');
        // a row put back exactly where it was lifted changes nothing - no
        // form, no reload for a no-op pick
        if(submitChange&&dragged.nextElementSibling!==startNext&&dragged.isConnected){submit();}
        dragged=null;
        swallowClick=Date.now()+400;
    }
    document.querySelectorAll('.tb-status-over').forEach(function(r){r.classList.remove('tb-status-over');});
    document.documentElement.classList.remove('tb-status-noselect');
    activePointer=null;
};
list.addEventListener('pointerdown',function(e){
    // only the grip starts a touch drag; the mouse keeps the HTML5 path above
    if(activePointer!==null||e.pointerType==='mouse')return;
    var handle=e.target.closest&&e.target.closest('[data-tb-status-handle]');
    if(!handle)return;
    var row=handle.closest('[data-tb-status-row]');
    if(!row)return;
    activePointer=e.pointerId;
    startX=e.clientX;startY=e.clientY;
    pressTimer=setTimeout(function(){
        pressTimer=null;
        if(activePointer===null)return;
        dragged=row;
        startNext=row.nextElementSibling;
        row.classList.add('tb-status-dragging');
        document.documentElement.classList.add('tb-status-noselect');
    },PICK_DELAY);
});
list.addEventListener('pointermove',function(e){
    if(e.pointerId!==activePointer)return;
    if(!dragged){
        // the finger is travelling before the pick-up: that is a scroll -
        // give the gesture back to the browser and forget the press
        if(pressTimer&&(Math.abs(e.clientX-startX)>MOVE_SLOP||Math.abs(e.clientY-startY)>MOVE_SLOP)){
            clearTimeout(pressTimer);pressTimer=null;activePointer=null;
        }
        return;
    }
    place(e.clientX,e.clientY);
    document.querySelectorAll('.tb-status-over').forEach(function(r){r.classList.remove('tb-status-over');});
    var row=rowUnder(e.clientX,e.clientY);
    if(row&&row!==dragged){row.classList.add('tb-status-over');}
});
list.addEventListener('pointerup',function(e){
    if(e.pointerId!==activePointer)return;
    stop(!!dragged);
});
list.addEventListener('pointercancel',function(e){
    if(e.pointerId!==activePointer)return;
    stop(false);
});
// the browser only honours preventDefault on a non-passive touchmove that was
// registered before the gesture started: while a row is lifted this keeps the
// page from scrolling under the finger, a plain swipe passes through untouched
list.addEventListener('touchmove',function(e){if(dragged)e.preventDefault();},{passive:false});
// the finger that just dropped a row sits on the row's controls - swallow the
// click the lift would produce so a reorder never saves or removes by accident
document.addEventListener('click',function(e){
    if(Date.now()<swallowClick){e.preventDefault();e.stopPropagation();}
},true);
})();
</script><?php endif; ?>
    <?php endif; ?>
    <?php render_footer(); exit;
}

// ---- Departments (#244) ----------------------------------------------------------------------
// The categories workflows are filed under. The list is the shared CRUD
// engine (search over name/description with the |,%._ escaping discipline,
// sortable headers, the 20-row pagination window), the create/edit form
// saves name + description, and the edit page carries the button that lands
// on the workflow list filtered to this department. Viewing needs a signed-in
// user (every page's default); editing and deleting stay
// creator-or-administrator, the same rule the workflows page keeps.
if ($page === 'departments') {
    $departmentsPage = 'departments';
    // Search: name and description, the same LIKE-escape discipline the
    // workflows list applies (|, %, _ become escaped literals).
    $conds=[]; $params=[];
    $dQ = trim((string)($_GET['q'] ?? ''));
    if ($dQ !== '') {
        $dTerm = str_replace(['|','%','_'],['||','|%','|_'],$dQ);
        $conds[] = "(dp.name LIKE ? ESCAPE '|' OR dp.description LIKE ? ESCAPE '|')";
        $params[] = '%' . $dTerm . '%';
        $params[] = '%' . $dTerm . '%';
    }
    $dList=tb_crud_list([
        'pdo'=>$pdo,
        'table'=>'departments dp',
        'select'=>'dp.id,dp.name,dp.description,dp.updated_at,dp.created_by',
        'where'=>$conds,
        'params'=>$params,
        'sortColumns'=>[
            'name'=>'dp.name {dir}, dp.id {dir}',
            'updated'=>'dp.updated_at {dir}, dp.id {dir}',
        ],
        'defaultSort'=>'name',
        'defaultDir'=>'asc',
        'orderBySuffix'=>'dp.id {dir}',
    ]);
    $departments=$dList['rows'];$departmentSort=$dList['sort'];$totalDepartments=$dList['total'];$departmentPages=$dList['pages'];$departmentPageNo=$dList['page'];
    $departmentsUrl=tb_crud_url_builder($departmentsPage,['q']);
    // The workflows count per department (one grouped query, no N+1): the
    // list's Workflows cell shows how many workflows are filed under each
    // department, and the count doubles as the landing promise of the
    // edit page's filtered-workflows button.
    $workflowCountsByDepartment=[];
    if ($departments) {
        $dcIds=array_map('intval', array_column($departments,'id'));
        $dcPh=tb_in_placeholders(count($dcIds));
        $dc=$pdo->prepare("SELECT department_id, COUNT(*) c FROM workflows WHERE department_id IN ($dcPh) GROUP BY department_id");
        $dc->execute($dcIds);
        foreach ($dc->fetchAll() as $dcRow) $workflowCountsByDepartment[(int)$dcRow['department_id']]=(int)$dcRow['c'];
    }
    $departmentColumns=[
        ['label'=>'Name','sortKey'=>'name','sort'=>$departmentSort,'url'=>$departmentsUrl,'cell'=>fn(array $dp): string => '<td><a class="fw-semibold text-decoration-none" href="?page=department_edit&id='.$dp['id'].'">'.h((string)$dp['name']).'</a></td>'],
        ['label'=>'Description','cell'=>function(array $dp): string {
            $desc=(string)($dp['description'] ?? ''); $short=preg_replace('/^(.{0,140}).*$/su','$1',$desc);
            return '<td class="small muted" style="max-width:32rem">'.tb_markdown_inline($short).(strlen($desc)>strlen($short)?'&hellip;':'').'</td>';
        }],
        ['label'=>'Workflows','cell'=>function(array $dp) use ($workflowCountsByDepartment): string {
            $count=$workflowCountsByDepartment[(int)$dp['id']] ?? 0;
            if (!$count) return '<td class="small muted">No workflows yet.</td>';
            return '<td class="small"><a class="text-decoration-none" href="?page=workflows&amp;department='.(int)$dp['id'].'" title="Open the workflow list filtered to this department">'.$count.' workflow'.($count===1?'':'s').'</a></td>';
        }],
        ['label'=>'Updated','sortKey'=>'updated','sort'=>$departmentSort,'url'=>$departmentsUrl,'cell'=>fn(array $dp): string => '<td class="small muted">'.h(tb_ago($dp['updated_at'])).'</td>'],
        ['label'=>'Actions','cell'=>function(array $dp): string {
            $canDelete=department_can_manage($dp);
            return '<td class="text-nowrap"><a class="btn btn-sm btn-outline-secondary" href="?page=department_edit&id='.$dp['id'].'">Edit</a>'.($canDelete ? ' <form method="post" class="d-inline" onsubmit="return confirm(\'Delete this department? Its workflows keep their statuses and simply have no department.\')">'.csrf_field().'<input type="hidden" name="action" value="delete_department"><input type="hidden" name="id" value="'.$dp['id'].'"><button class="btn btn-sm btn-outline-danger">Delete</button></form>' : '').'</td>';
        }],
    ];
    render_header('Departments',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Departments</h1><div class="muted"><?=$totalDepartments?> department<?=$totalDepartments===1?'':'s'?> - the categories the workflows are filed under; a workflow belongs to one department and the workflow list filters down to one</div></div><a class="btn btn-primary" href="?page=department_new">+ New department</a></div>
    <div class="card p-3 mb-3"><form class="row g-2"><input type="hidden" name="page" value="<?=$departmentsPage?>"><div class="col-md-6"><label class="form-label small muted mb-1" for="dp-search">Search departments</label><input class="form-control" type="search" name="q" id="dp-search" value="<?=h($dQ)?>" placeholder="Name or description"></div><div class="col-md-3 d-grid align-self-end"><button class="btn btn-outline-primary">Search</button></div><div class="col-md-3 d-grid align-self-end"><a class="btn btn-outline-secondary" href="?page=departments">Clear</a></div></form></div>
    <div class="card"><?=tb_crud_table(['columns'=>$departmentColumns,'rows'=>$departments,'emptyText'=>($dQ!==''?'No department matches the search.':'No departments yet - create the first one to categorize the workflows.'),'emptyColspan'=>5])?></div>
    <?php if($departmentPages>1): echo tb_crud_pagination(['ariaLabel'=>'Department list pages','page'=>$departmentPageNo,'pages'=>$departmentPages,'url'=>$departmentsUrl]), "\n"; endif; ?>
    <?php render_footer(); exit;
}

if ($page==='department_new' || $page==='department_edit') {
    $id = $page==='department_edit' ? (int)($_GET['id'] ?? 0) : 0;
    $dp = ['id'=>0,'name'=>'','description'=>'','created_by'=>user()['id']];
    if ($id) {
        $dp = find_department($pdo, $id) ?: $dp;
        if (!$dp['id']) { http_response_code(404); exit('Department not found.'); }
    }
    $canManage = $id ? department_can_manage($dp) : true;
    // The edit page's landing button (#244): the workflow list opened
    // filtered to THIS department. Only meaningful once the department
    // exists - a not-yet-saved department has nothing to filter by.
    $departmentWorkflowsUrl = $id ? '?page=workflows&department=' . $id : '';
    render_header($id?'Edit department':'New department',$config,$error); ?>
    <div class="card p-4"><h2 class="h4"><?= $id?'Edit department':'Create department' ?></h2><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="save_department"><input type="hidden" name="id" value="<?=$id?>"><div class="mb-3"><label class="form-label" for="department-name">Name</label><input class="form-control" name="name" id="department-name" maxlength="120" value="<?=h(tb_form_kept('name', (string)$dp['name']))?>" required></div><div class="mb-3"><label class="form-label" for="department-desc">Description <?=tb_help('What this department groups - the description shows on the department list\'s search.')?></label><?php tb_markdown_editor_request(); ?><textarea class="form-control" name="description" id="department-desc" rows="3" data-tb-markdown><?=h(tb_form_kept('description', (string)($dp['description'] ?? '')))?></textarea></div><button class="btn btn-primary">Save department</button> <a class="btn btn-outline-secondary" href="?page=departments">Cancel</a><?php if ($id): ?> <a class="btn btn-outline-primary" href="<?=h($departmentWorkflowsUrl)?>" title="Open the workflow list filtered to <?=h((string)$dp['name'])?>">Workflows in this department</a><?php endif; ?></form></div>
    <?php if ($id): ?>
    <div class="card p-4 mt-3"><h2 class="h5">Workflows filed under <?=h((string)$dp['name'])?></h2><?php if (!$canManage): ?><p class="small muted mb-1">Only an administrator or the department creator can change this department.</p><?php endif; ?><p class="small muted mb-0">The button above opens the workflow list filtered to this department (the list's Department dropdown comes prefilled), so you can see and reach exactly the workflows filed here. A workflow picks its department on the workflow's own edit page.</p></div>
    <?php endif; ?>
    <?php render_footer(); exit;
}

$statuses=all_statuses($pdo);
$users=user_options($pdo);
$parents=$pdo->query('SELECT DISTINCT t.parent_id, p.title parent_title FROM tasks t JOIN tasks p ON p.id=t.parent_id WHERE t.parent_id IS NOT NULL ORDER BY t.parent_id DESC')->fetchAll();
$projectOptions=$pdo->query('SELECT id,name FROM projects ORDER BY name')->fetchAll();

// ---- Settings (#55) -------------------------------------------------------------------------
// The personal settings page: deliberately minimal for now ("under
// development") - it is the base the future preference screens will build on.
if ($page==='settings') {
    // Timezone preference (#108): every datetime on the board renders in this
    // zone from the stored epoch seconds; the default is UTC (the storage
    // zone), so a fresh user sees exactly the classic board until they pick.
    $tzPref = tb_user_pref_get($pdo, (int)user()['id'], 'timezone', 'UTC');
    if (!in_array($tzPref, DateTimeZone::listIdentifiers(), true)) $tzPref = 'UTC';
    // Date/time format preference (#110): the shape the stamps render in,
    // from the same #66 user_preferences discipline; the default keeps the
    // classic board's exact shape. The preview renders the real current
    // moment in the viewer's zone so the pick is never abstract.
    $fmtPref = tb_user_pref_get($pdo, (int)user()['id'], 'datetime_format', TB_DATETIME_FORMAT_DEFAULT);
    if (!array_key_exists($fmtPref, tb_datetime_formats())) $fmtPref = TB_DATETIME_FORMAT_DEFAULT;
    // Theme on the settings page (#29): the same stored preference the navbar
    // switcher writes (save_theme), so no new persistence path - both
    // selectors render current_theme() and can only ever agree. The action
    // already sends the visitor back to the calling page, which keeps the
    // picker's "applies immediately" promise without new plumbing.
    $tbSettingsTheme = current_theme();
    // Activity URL exclude list (#235, scope #3): the administrator's rules -
    // a request whose URL matches one is never written to the activity log, so
    // the periodic badge poller and other background noise never reach the
    // Activities page. Administrator-only since #3: the read moves behind the
    // same is_admin() gate the card below renders behind, so a non-admin's
    // settings page neither shows the card nor pays the read.
    $excludeRules = is_admin() ? tb_activity_url_excludes($pdo, (int)user()['id']) : [];
    // #230 v2: the board-level default status colour the uncoloured badges
    // follow - the boot-loaded value, rendered into the administrator's form
    // below. The form moved here from the Task statuses page (v1) per the
    // report: the default colour is set on the Settings page.
    $tbStatusDefaultColor = tb_status_default_color_current();
    // Notification flag in Settings (task #28): the SAME per-user preference
    // the notifications page's switch sets ( #100 ) - read here so the
    // settings switch renders the stored state, whichever surface last
    // flipped it. One key, two switches, one behavior: the toggle posts the
    // existing toggle_notification_flag action verbatim, which redirects
    // back to the page the switch was used on, so no new action exists to
    // drift away from the notifications page's.
    $tbNotificationFlagOn = tb_notification_flag_enabled($pdo, (int)user()['id']);
    // #211: the board-wide cron/runtime settings moved here from the
    // Administration hub. The retention forms render the CURRENT setting
    // (#185: the 1-day/30-day defaults before the first save, the stored
    // number after it, empty when forever) and the Cron token card keeps its
    // masked state plus the explicit show_cron_url reveal (the secret itself
    // is never rendered back - no value= on the input, no text node). The
    // reads ride the same is_admin() gate the cards render behind; the saves
    // stay dispatcher-gated by is_admin().
    $activityRetention = is_admin() ? tb_activity_retention_days($pdo) : null;
    $cronLogRetention = is_admin() ? tb_cron_log_retention_days($pdo) : null;
    $cronTokenSource = is_admin() ? tb_cron_token_source($pdo) : '';
    $showCronUrl = is_admin() && isset($_GET['show_cron_url']) && $cronTokenSource !== 'none';
    $cronUrl = '';
    if ($showCronUrl) {
        $cronUrl = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http')
            . '://' . (string)($_SERVER['HTTP_HOST'] ?? '') . '/?page=cronjob&token='
            . urlencode(trim(tb_cron_token_effective($pdo)));
    }
    render_header('Settings',$config,$error); ?>
    <div class="row justify-content-center"><div class="col-lg-7"><div class="card p-4"><h1 class="h4 mb-3">Settings</h1><p class="mb-3">Personal preferences. The theme switch works from the navbar and lives here too; everything else gathers here as it arrives.</p>
    <form method="post" class="row g-2 align-items-end" action="?page=settings"><?=csrf_field()?><input type="hidden" name="action" value="save_theme"><div class="col-md-8"><label class="form-label small muted mb-1" for="settings-theme-select">Theme - the same Light/Dark switch the top navigation carries; choosing here saves right away</label><select class="form-select" id="settings-theme-select" name="theme" onchange="this.form.requestSubmit?this.form.requestSubmit():this.form.submit()"><option value="light" <?=$tbSettingsTheme==='light'?'selected':''?>>Light</option><option value="dark" <?=$tbSettingsTheme==='dark'?'selected':''?>>Dark</option></select><div class="form-text">The save lands back on this page with a confirmation flash; the navbar selector stays in sync because both render the same stored theme.</div></div><div class="col-md-4 d-grid"><button class="btn btn-outline-primary">Save theme</button></div></form>
    <form method="post" class="row g-2 align-items-end" action="?page=settings"><?=csrf_field()?><input type="hidden" name="action" value="save_timezone"><div class="col-md-8"><label class="form-label small muted mb-1" for="timezone-select">Timezone - every date and time on the board shows in this zone (stored times are UTC)</label><select class="form-select" id="timezone-select" name="timezone"><?php foreach (DateTimeZone::listIdentifiers() as $tzName): ?><option value="<?=h($tzName)?>" <?=$tzPref===$tzName?'selected':''?>><?=h($tzName)?></option><?php endforeach; ?></select><div class="form-text">The board stores every moment as a UTC timestamp and renders it in your zone; your current zone renders as <strong><?=h((new DateTime('now', new DateTimeZone($tzPref)))->format($fmtPref))?></strong>.</div></div><div class="col-md-4 d-grid"><button class="btn btn-outline-primary">Save timezone</button></div></form>
    <form method="post" class="row g-2 align-items-end mt-3" action="?page=settings"><?=csrf_field()?><input type="hidden" name="action" value="save_datetime_format"><div class="col-md-8"><label class="form-label small muted mb-1" for="datetime-format-select">Date/time format - the shape every date and time renders in, shown in your timezone with relative "how long ago" notes where a moment has passed</label><select class="form-select" id="datetime-format-select" name="datetime_format"><?php foreach (tb_datetime_formats() as $fmtName => $fmtSample): ?><option value="<?=h($fmtName)?>" <?=$fmtPref===$fmtName?'selected':''?>><?=h($fmtName)?> - e.g. <?=h($fmtSample)?></option><?php endforeach; ?></select><div class="form-text">Every datetime keeps its relative "15 minutes ago" style note next to the formatted time; your format renders the current moment as <strong><?=h((new DateTime('now', new DateTimeZone($tzPref)))->format($fmtPref))?></strong>.</div></div><div class="col-md-4 d-grid"><button class="btn btn-outline-primary">Save format</button></div></form>
    <form method="post" class="row g-2 align-items-end mt-3" action="?page=settings"><?=csrf_field()?><input type="hidden" name="action" value="toggle_notification_flag"><div class="col-md-8"><div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" role="switch" id="settings-notification-flag" aria-label="Red notification marks"<?=$tbNotificationFlagOn?' checked':''?> onchange="this.form.requestSubmit?this.form.requestSubmit():this.form.submit()"><label class="form-check-label small muted" for="settings-notification-flag">Red notification marks - the red counters for unseen notifications in the top menu</label></div><div class="form-text">The same switch the notifications page carries ( #100 ): both read and write one per-user flag, so they always agree; the pick takes effect on the next page load or badge poll and persists across sign-ins. Unseen rows are never touched - only the red marks hide.</div></div><div class="col-md-4 d-grid"><noscript><button class="btn btn-outline-secondary">Apply</button></noscript></div></form>
    </div>
    <?php if (is_admin()): // #235 + #3: the activity URL exclude list is an administrator-only feature - the card (and its forms) render behind the same gate its save actions are dispatcher-gated by; a non-admin's Settings page carries no trace of the feature. ?>
    <div class="card p-4 mt-4"><h2 class="h5 mb-1">Activity URL exclude list</h2><p class="small muted mb-3">An administrator feature - only administrators see this card (#3). A request whose URL matches one of these rules is never written to the activity log, so it never shows on the Activities page - the periodic badge poller and other background noise stay out. An <strong>Exact</strong> rule matches the full stored URL (e.g. <code>/?page=badges</code>); a <strong>Regex</strong> rule matches when the pattern is found anywhere in the URL (PCRE, no delimiters needed). Every rule carries a <strong>Scope</strong>: <strong>Everyone</strong> (the default) silences the URL for every user on the board; <strong>Me</strong> silences only your own requests. A rule applies to requests from the moment it is saved - rows logged earlier age out through the retention setting. Clear a pattern or tick <em>Delete</em> and save to remove a rule.</p>
    <?php if ($excludeRules): ?>
    <form method="post" action="?page=settings"><?=csrf_field()?><input type="hidden" name="action" value="save_activity_excludes">
    <div class="table-responsive"><table class="table align-middle"><thead><tr><th style="width:8rem">Type</th><th style="width:7rem">Scope</th><th>URL or pattern</th><th style="width:6rem">Delete</th></tr></thead><tbody>
    <?php foreach ($excludeRules as $i => $rule): ?>
    <tr><td><label class="visually-hidden" for="exc-type-<?=$i?>">Type of rule <?=$i+1?></label><select class="form-select form-select-sm" id="exc-type-<?=$i?>" name="excludes[type][]"><option value="exact" <?=$rule['type']==='exact'?'selected':''?>>Exact</option><option value="regex" <?=$rule['type']==='regex'?'selected':''?>>Regex</option></select></td><td><label class="visually-hidden" for="exc-scope-<?=$i?>">Scope of rule <?=$i+1?></label><select class="form-select form-select-sm" id="exc-scope-<?=$i?>" name="excludes[scope][]"><option value="everyone" <?=($rule['scope'] ?? 'everyone')==='everyone'?'selected':''?>>Everyone</option><option value="me" <?=($rule['scope'] ?? '')==='me'?'selected':''?>>Me</option></select></td><td><label class="visually-hidden" for="exc-pattern-<?=$i?>">Pattern of rule <?=$i+1?></label><input class="form-control form-control-sm" id="exc-pattern-<?=$i?>" name="excludes[pattern][]" value="<?=h($rule['pattern'])?>" maxlength="300"></td><td><div class="form-check"><input class="form-check-input" type="checkbox" value="<?=$i?>" id="exc-del-<?=$i?>" name="exclude_delete[]"><label class="form-check-label small" for="exc-del-<?=$i?>">Delete</label></div></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <button class="btn btn-primary">Save rules</button>
    </form>
    <?php else: ?>
    <p class="small muted mb-0">No rules yet - every signed-in request is logged.</p>
    <?php endif; ?>
    <form method="post" class="row g-2 align-items-end mt-3" action="?page=settings"><?=csrf_field()?><input type="hidden" name="action" value="add_activity_exclude"><div class="col-md-3"><label class="form-label small muted mb-1" for="exc-new-type">Type</label><select class="form-select form-select-sm" id="exc-new-type" name="new_type"><option value="exact">Exact</option><option value="regex">Regex</option></select></div><div class="col-md-3"><label class="form-label small muted mb-1" for="exc-new-scope">Scope</label><select class="form-select form-select-sm" id="exc-new-scope" name="new_scope"><option value="everyone" selected>Everyone</option><option value="me">Me</option></select></div><div class="col-md-3"><label class="form-label small muted mb-1" for="exc-new-pattern">URL or pattern</label><input class="form-control form-control-sm" id="exc-new-pattern" name="new_pattern" maxlength="300" placeholder="/?page=badges"></div><div class="col-md-3 d-grid"><button class="btn btn-outline-primary">Add new rule</button></div></form>
    </div>
    <?php endif; // end of the admin-only Activity URL exclude list card (#3). ?>
    <?php if (is_admin()): $tbUsage = tb_usage_settings($config); // board-wide, so administrator-only like the cards around it ?>
    <div class="card p-4 mt-4"><h2 class="h5 mb-1">Hosting usage</h2><p class="small muted mb-3">Board-wide settings for the background updates. Lower numbers show changes sooner and use more of the hosting quota. Other open tabs pick up a change on their next reload.</p><form method="post" class="row g-3" action="?page=settings"><?=csrf_field()?><input type="hidden" name="action" value="save_usage_settings"><div class="col-md-6"><label class="form-label small muted mb-1" for="usage-poll-seconds">Seconds between live updates</label><input class="form-control" type="number" id="usage-poll-seconds" name="poll_seconds" min="0" max="3600" required value="<?=$tbUsage['poll_seconds']?>"><div class="form-text">Default 60, minimum 5. 0 turns live updates off.</div></div><div class="col-md-6"><label class="form-label small muted mb-1" for="usage-idle-minutes">Pause after idle minutes</label><input class="form-control" type="number" id="usage-idle-minutes" name="poll_idle_minutes" min="0" max="1440" required value="<?=$tbUsage['poll_idle_minutes']?>"><div class="form-text">Default 5. 0 never pauses.</div></div><div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="usage-log-polls" name="log_poll_requests" value="1"<?=$tbUsage['log_poll_requests']?' checked':''?>><label class="form-check-label" for="usage-log-polls">Write background polls to the activity log</label></div></div><div class="col-12"><button class="btn btn-outline-primary">Save usage settings</button></div></form></div>
    <?php endif; ?>
    <?php if (is_admin()): // #230 v2: the board-level default status colour is a global setting, not a personal preference - the card is administrator-only, the save rides the same is_admin() dispatcher guard. ?>
    <div class="card p-4 mt-4"><h2 class="h5 mb-1">Status default colour</h2><p class="small muted mb-3">The board-wide default colour: every status WITHOUT its own stored colour renders in this colour on every status badge of the board (gray on a fresh board). The per-status colours are managed on each status's edit page and still win over this default; ticking &quot;Classic white badge instead&quot; brings the original white badge look back.</p><form method="post" class="row g-2 align-items-end" action="?page=settings"><?=csrf_field()?><input type="hidden" name="action" value="save_status_default_color"><div class="col-auto"><label class="visually-hidden" for="status-default-color">Default status colour</label><input type="color" class="form-control form-control-color" name="color" id="status-default-color" value="<?=h($tbStatusDefaultColor ?? '#6c757d')?>" title="Default status colour"></div><div class="col-auto form-check mb-0 ms-1"><input class="form-check-input" type="checkbox" name="classic_white" id="status-default-classic" <?=$tbStatusDefaultColor===null?'checked':''?>><label class="form-check-label small" for="status-default-classic">Classic white badge instead</label></div><div class="col-md-4 d-grid"><button class="btn btn-outline-primary">Save default colour</button></div></form></div>
    <?php endif; ?>
    <?php if (is_admin()): // #211: the retention settings are board-wide administrator configuration - they moved here from the Administration hub, the saves ride the same is_admin() dispatcher guards. ?>
    <div class="card p-4 mt-4"><h2 class="h5 mb-1">Activity log retention</h2><p class="small muted mb-3">How many days the activity log keeps a request row before the cron purge deletes it. The default is 1 day; leave the field empty to keep the rows forever. The cron endpoint applies the setting on every call.</p><form method="post" class="row g-2 align-items-end" action="?page=settings"><?=csrf_field()?><input type="hidden" name="action" value="save_activity_retention"><div class="col-6 col-md-4"><label class="form-label small muted mb-1" for="activity-retention-days">Retention (days)</label><input class="form-control" type="number" name="activity_retention_days" id="activity-retention-days" min="1" max="3650" placeholder="1 day default, empty = forever" value="<?=h($activityRetention === null ? '' : (string)$activityRetention)?>"></div><div class="col-6 col-md-auto d-grid"><button class="btn btn-outline-primary">Save retention</button></div></form></div>
    <div class="card p-4 mt-4"><h2 class="h5 mb-1">Cron log retention</h2><p class="small muted mb-3">How many days the cron call log (logs/cron.log) keeps a ?page=cronjob entry before the cron purge truncates it. The default is 30 days; leave the field empty to keep the entries forever. The cron endpoint applies the setting on every call. <?php /* #188/#203: the cron URL needs its secret - the same contract the connector poll has shipped since #69; the Cron token card beside this one holds the secret now, config.php's cron_token stays the fallback. */ ?>Since #188 the cron endpoint is token-protected: set the secret on the Cron token card beside this one (or in config.php) and append <code>&amp;token=&lt;the secret&gt;</code> to the cron URL - a call without it answers 403 and does nothing.</p><form method="post" class="row g-2 align-items-end" action="?page=settings"><?=csrf_field()?><input type="hidden" name="action" value="save_cron_log_retention"><div class="col-6 col-md-4"><label class="form-label small muted mb-1" for="cron-log-retention-days">Retention (days)</label><input class="form-control" type="number" name="cron_log_retention_days" id="cron-log-retention-days" min="1" max="3650" placeholder="30 day default, empty = forever" value="<?=h($cronLogRetention === null ? '' : (string)$cronLogRetention)?>"></div><div class="col-6 col-md-auto d-grid"><button class="btn btn-outline-primary">Save retention</button></div></form></div>
    <div class="card p-4 mt-4"><h2 class="h5 mb-1">Cron token</h2><?php /* #203: the endpoint secret without the config.php deploy (Settings page since #211). The card masks the stored token - the state line names the source only, the input never carries a value= - and the copyable cron URL renders solely on the explicit show_cron_url reveal. */ ?><p class="small muted mb-2">The shared secret the ?page=cronjob endpoint requires (#188), set here so the hosting cron's URL can carry it without a config.php deploy. A value saved here overrides config.php's cron_token; save an empty field to remove the override - config.php governs again, and with no config token either the endpoint stays off. The secret is never rendered back: generate a fresh one or paste your own.</p><p class="small mb-2">Token state: <strong><?php if ($cronTokenSource === 'ui'): ?>set from this page - the saved value governs<?php elseif ($cronTokenSource === 'config'): ?>set in config.php - a save here overrides it<?php else: ?>not set - the endpoint refuses every call<?php endif; ?></strong></p><form method="post" class="row g-2 align-items-end" action="?page=settings"><?=csrf_field()?><input type="hidden" name="action" value="save_cron_token"><div class="col-12 col-md-7"><label class="form-label small muted mb-1" for="cron-token">Cron token (16-255 characters, no whitespace)</label><input class="form-control" type="text" name="cron_token" id="cron-token" autocomplete="off" spellcheck="false" placeholder="paste a secret or press Generate" value=""></div><div class="col-6 col-md-3 d-grid"><button type="button" class="btn btn-outline-secondary" id="cron-token-generate">Generate</button></div><div class="col-6 col-md-2 d-grid"><button class="btn btn-outline-primary">Save token</button></div></form><?php if ($cronTokenSource !== 'none'): ?><p class="small mb-0 mt-2"><a href="?page=settings&amp;show_cron_url=1">Show the cron URL</a> - the address the hosting cron calls, with the effective token appended<?php if ($cronTokenSource === 'config'): ?> (the config.php secret)<?php endif; ?>.</p><?php endif; ?><?php if ($showCronUrl && $cronUrl !== ''): ?><p class="small mb-0 mt-2"><code class="d-block text-break user-select-all"><?=h($cronUrl)?></code><span class="muted">Keep this URL secret - it carries the token.</span></p><?php endif; ?><script>
document.addEventListener('click', function (e) {
    if (e.target && e.target.id === 'cron-token-generate') {
        var bytes = new Uint8Array(32);
        (window.crypto || window.msCrypto).getRandomValues(bytes);
        var hex = Array.prototype.map.call(bytes, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
        var input = document.getElementById('cron-token');
        if (input) input.value = hex;
    }
});
</script></div>
    <?php endif; // end of the #211 moved cron/runtime settings cards. ?>
    </div></div>
    <?php render_footer(); exit;
}

// ---- Know-hows knowledge base (#53) -----------------------------------------
// Documents: standard processes, rule books and every other know-how worth
// keeping, "like a confluence database". CRUD with comments and attachments
// of their own (same shapes and rules as the task page: the same upload MIME
// allowlist, the same uploads folder, creator-or-administrator edit and
// delete). Every signed-in user can read and comment.
if ($page==='document_new' || $page==='document_edit') {
    $id = $page==='document_edit' ? (int)($_GET['id'] ?? 0) : 0;
    $doc = null;
    if ($id > 0) {
        $s=$pdo->prepare('SELECT * FROM documents WHERE id=?'); $s->execute([$id]); $doc=$s->fetch();
        if (!$doc) { http_response_code(404); exit('Document not found.'); }
        if (!document_can_edit($doc)) { http_response_code(403); exit('Forbidden.'); }
    }
    // Project link (#184): the optional project selector lists every project
    // by name, the same query and "#id - name" option shape the task form's
    // dropdown uses.
    $projects=$pdo->query('SELECT id,name FROM projects ORDER BY name')->fetchAll();
    render_header($id?'Edit know-how':'New know-how',$config,$error); ?>
    <div class="row justify-content-center"><div class="col-lg-8"><div class="card p-4"><h2 class="h4"><?=$id?'Edit know-how':'New know-how'?></h2><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="doc_save"><input type="hidden" name="id" value="<?=$id?>"><div class="mb-3"><label class="form-label" for="document-title">Title</label><input class="form-control" name="title" id="document-title" maxlength="200" value="<?=h(tb_form_kept('title', (string)($doc['title'] ?? '')))?>" required></div><div class="mb-3"><label class="form-label" for="document-content">Content <?=tb_help('Markdown; line breaks are kept. Leave empty for an attachment-only entry.')?></label><?php tb_markdown_editor_request(); ?><textarea class="form-control" name="content" id="document-content" rows="14" placeholder="The process, rule or know-how..." data-tb-markdown><?=h(tb_form_kept('content', (string)($doc['content'] ?? '')))?></textarea></div><div class="mb-3"><label class="form-label" for="document-project">Project <?=tb_help('Optional: assign this know-how to a project. The assignment shows on the know-how list, the know-how page and the project page.')?></label><select class="form-select" name="project_id" id="document-project"><option value="">No project</option><?php foreach($projects as $pr): ?><option value="<?=$pr['id']?>" <?=($doc['project_id'] ?? null)==$pr['id']?'selected':''?>>#<?=$pr['id']?> - <?=h($pr['name'])?></option><?php endforeach; ?></select></div><button class="btn btn-primary">Save know-how</button> <a class="btn btn-outline-secondary" href="<?=$id?'?page=document&id='.$id:'?page=documents'?>">Cancel</a></form></div></div></div>
    <?php render_footer(); exit;
}

// ---- Know-hows list (v2 since #83, admin refactor step 6) ----------------------------------
// The know-hows list, rebuilt on the shared CRUD list engine (src/crud.php):
// the count/page/fetch query, the URL builder, the table skeleton and the
// pagination window come from the abstraction; the entity-specific parts (the
// search WHERE, the excerpt/creator/comment/attachment cells, the "+ New
// know-how" entry) stay here as small column definitions. The list keeps its
// classic feature set: the same search with the |, %, _ escaping discipline,
// plain (non-sortable) headers and the fixed recency order - the sort
// allowlist entry carries a fixed DESC fragment without the {dir} placeholder,
// so a crafted ?sort=/&dir= request changes nothing, exactly like before.
// The parity proof is tests/E2E/CrudAbstractionTest.php: it exercises this
// page feature by feature and pins the no-refresh contract (this list has no
// realtime region). The navbar, the back links and the save/delete redirects
// point at ?page=documents, the canonical name of the know-how list.
if ($page === 'documents') {
    $listPage = 'documents';
    $conds=[]; $params=[];
    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') {
        // The same |, %, _ escaping the task search uses, so a search for a
        // literal % or _ cannot turn into a wildcard scan.
        $term = str_replace(['|','%','_'],['||','|%','|_'],$q);
        $conds[] = "(d.title LIKE ? ESCAPE '|' OR d.content LIKE ? ESCAPE '|')";
        $params[] = '%'.$term.'%'; $params[] = '%'.$term.'%';
    }
    $list=tb_crud_list([
        'pdo'=>$pdo,
        'table'=>'documents d LEFT JOIN users u ON u.id=d.created_by LEFT JOIN projects p ON p.id=d.project_id',
        'select'=>'d.id,d.title,d.content,d.updated_at,d.project_id,p.name project_name,u.display_name creator,u.last_seen_at creator_last_seen,(SELECT COUNT(*) FROM document_comments dc WHERE dc.document_id=d.id) comments,(SELECT COUNT(*) FROM document_attachments da WHERE da.document_id=d.id) attachments',
        'where'=>$conds,
        'params'=>$params,
        'sortColumns'=>['updated'=>'d.updated_at DESC'],
        'defaultSort'=>'updated',
        'defaultDir'=>'desc',
        'orderBySuffix'=>'d.id DESC',
    ]);
    $documents=$list['rows'];$totalDocs=$list['total'];
    $docsUrl=tb_crud_url_builder($listPage,['q']);
    $documentColumns=[
        ['header'=>'<th class="ps-3">Title</th>','cell'=>fn(array $d): string => '<td class="ps-3"><a class="fw-semibold text-decoration-none" href="?page=document&id='.$d['id'].'">'.h($d['title']).'</a><div class="small muted">'.h(tb_excerpt((string)$d['content'])).'</div></td>'],
        ['label'=>'Project','cell'=>fn(array $d): string => '<td>'.($d['project_id'] ? '<a class="text-decoration-none" href="?page=project&id='.(int)$d['project_id'].'">#'.(int)$d['project_id'].' · '.h((string)$d['project_name']).'</a>' : '<span class="muted">&mdash;</span>').'</td>'],
        ['label'=>'Updated','cell'=>fn(array $d): string => '<td class="small muted">'.h(tb_ago($d['updated_at'])).'</td>'],
        ['label'=>'Created by','cell'=>fn(array $d): string => '<td>'.tb_user_with_activity(['display_name'=>$d['creator'],'last_seen_at'=>$d['creator_last_seen']??null]).'</td>'],
        ['label'=>'Comments','cell'=>fn(array $d): string => '<td>'.h((string)$d['comments']).'</td>'],
        ['label'=>'Attachments','cell'=>fn(array $d): string => '<td>'.h((string)$d['attachments']).'</td>'],
    ];
    $emptyText = $q!=='' ? 'No know-hows match the search.' : 'No know-hows yet. Write the first one.';
    render_header('Know-hows',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Know-hows</h1><div class="muted"><?=$totalDocs?> document<?=$totalDocs===1?'':'s'?> · standard processes, rules and everything worth writing down</div></div><a class="btn btn-primary" href="?page=document_new">+ New know-how</a></div>
    <form method="get" class="d-flex gap-2 mb-3"><input type="hidden" name="page" value="<?=$listPage?>"><input class="form-control" type="search" name="q" value="<?=h($q)?>" placeholder="Search title and content..." aria-label="Search know-hows"><button class="btn btn-outline-secondary">Search</button><?php if($q!==''): ?><a class="btn btn-link" href="<?=h($docsUrl())?>&amp;clear_search=1">Clear</a><?php endif; ?></form>
    <div class="card"><?=tb_crud_table(['columns'=>$documentColumns,'rows'=>$documents,'emptyText'=>$emptyText,'emptyColspan'=>6])?></div>
    <?=tb_crud_pagination(['ariaLabel'=>'Know-how list pages','page'=>$list['page'],'pages'=>$list['pages'],'url'=>$docsUrl])?>
    <?php render_footer(); exit;
}

if ($page==='document') {
    $id=(int)($_GET['id'] ?? 0);
    $s=$pdo->prepare('SELECT d.*, u.display_name creator, u.last_seen_at creator_last_seen, u.logged_out creator_logged_out, p.name project_name FROM documents d LEFT JOIN users u ON u.id=d.created_by LEFT JOIN projects p ON p.id=d.project_id WHERE d.id=?'); $s->execute([$id]); $doc=$s->fetch();
    if(!$doc){ http_response_code(404); exit('Document not found.'); }
    $cs=$pdo->prepare('SELECT dc.*, u.display_name author, u.last_seen_at author_last_seen, u.logged_out author_logged_out FROM document_comments dc LEFT JOIN users u ON u.id=dc.user_id WHERE dc.document_id=? ORDER BY dc.created_at, dc.id'); $cs->execute([$id]); $docComments=$cs->fetchAll();
    $as=$pdo->prepare('SELECT da.*, u.display_name uploader, u.last_seen_at uploader_last_seen, u.logged_out uploader_logged_out FROM document_attachments da LEFT JOIN users u ON u.id=da.user_id WHERE da.document_id=? ORDER BY da.created_at, da.id'); $as->execute([$id]); $docAttachments=$as->fetchAll();
    render_header('Know-how',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0"><?=h($doc['title'])?></h1><div class="muted">Created by <?=tb_user_with_activity(['display_name'=>$doc['creator'],'last_seen_at'=>$doc['creator_last_seen']??null])?> · <?=h(tb_ago($doc['created_at']))?> · Updated <?=h(tb_ago($doc['updated_at']))?><?php if($doc['project_id']): ?> · Project <a class="text-decoration-none" href="?page=project&id=<?=$doc['project_id']?>">#<?=$doc['project_id']?> · <?=h((string)$doc['project_name'])?></a><?php endif; ?></div></div><div class="d-flex gap-2"><a class="btn btn-outline-secondary" href="?page=documents">All know-hows</a><?php if(document_can_edit($doc)): ?><a class="btn btn-outline-primary" href="?page=document_edit&id=<?=$doc['id']?>">Edit</a><form method="post" class="d-inline" onsubmit="return confirm('Delete this know-how permanently? Its comments and attachments go with it.')"><?=csrf_field()?><input type="hidden" name="action" value="doc_delete"><input type="hidden" name="id" value="<?=$doc['id']?>"><button class="btn btn-outline-danger">Delete</button></form><?php endif; ?></div></div>
    <div class="card p-4 mb-4"><div class="prewrap"><?php $docContent=(string)($doc['content'] ?? ''); if(trim($docContent)===''): ?><span class="muted">No content - see the attachments below.</span><?php else: ?><?=tb_markdown($docContent)?><?php endif; ?></div></div>
    <div class="card p-4 mb-4"><h2 class="h5">Attachments</h2><?php foreach($docAttachments as $a): ?><div class="d-flex justify-content-between border-bottom py-2"><a href="?page=doc_download&id=<?=$a['id']?>" download><?=h($a['original_name'])?></a><span class="small muted"><?=tb_user_with_activity(['display_name'=>$a['uploader'],'last_seen_at'=>$a['uploader_last_seen']??null])?> · <?=number_format($a['file_size']/1024,1)?> KB · <?=h(tb_ago($a['created_at']))?></span><?php if(is_admin()||(int)$a['user_id']===(int)user()['id']): ?><form method="post" class="d-inline" onsubmit="return confirm('Delete this attachment permanently?')"><?=csrf_field()?><input type="hidden" name="action" value="doc_delete_attachment"><input type="hidden" name="attachment_id" value="<?=$a['id']?>"><input type="hidden" name="document_id" value="<?=$doc['id']?>"><button class="btn btn-sm btn-link text-danger p-0" title="Delete this attachment">delete</button></form><?php endif; ?></div><?php endforeach; if(!$docAttachments): ?><div class="small muted">No attachments yet.</div><?php endif; ?><form method="post" enctype="multipart/form-data" class="mt-3"><?=csrf_field()?><input type="hidden" name="action" value="doc_upload"><input type="hidden" name="document_id" value="<?=$doc['id']?>"><div class="input-group"><input class="form-control" type="file" name="file" required><button class="btn btn-outline-primary">Upload</button></div><?=tb_help('Max '.round($config['max_upload_bytes']/1024/1024).' MB. Allowed by detected content type: common images (JPEG, PNG, GIF), PDF, plain text and the diff subtypes - bare .patch/.diff files, ZIP, DOCX and XLSX - the detected content decides, not the file name; the one tie-break: content that sniffs as a non-allowlisted text type (tag-dense prose sniffs text/html or text/csv) falls back to the file\'s own extension - a .txt/.md/.csv/.log uploads as text/plain, a bare .patch/.diff as the diff subtype, while a real .html/.htm stays refused.')?></form></div>
    <div class="card p-4 mb-4" id="comments"><h2 class="h5">Comments</h2><?php foreach($docComments as $c): ?><div class="border-bottom py-3"><strong><?=tb_user_with_activity(['display_name'=>$c['author'],'last_seen_at'=>$c['author_last_seen']??null])?></strong> <span class="small muted"><?=h(tb_ago($c['created_at']))?></span><div class="prewrap mt-1"><?=h($c['body'])?></div></div><?php endforeach; if(!$docComments): ?><div class="small muted">No comments yet.</div><?php endif; ?><form method="post" class="mt-3"><?=csrf_field()?><input type="hidden" name="action" value="doc_comment"><input type="hidden" name="document_id" value="<?=$doc['id']?>"><textarea class="form-control mb-2" name="body" rows="3" placeholder="Write a comment..." required></textarea><button class="btn btn-primary">Add comment</button></form></div>
    <?php render_footer(); exit;
}

// ---- Kanban board (#43) -------------------------------------------------------------------
// A second view of the same tasks: one column per status, every non-archived
// task listed in its status column. The filter card on top is the task list's
// own component (tb_render_task_filter_card) and the WHERE building is the
// task list's own (tb_task_filters_where), so both pages stay in lockstep —
// a filter or saved search behaves the same no matter which view opened it.
if ($page==='kanban') {
    // #206: the poll path releases the session lock. The board poll
    // (?page=kanban&flow=waterflow every poll_seconds) renders the FULL board
    // - 4-8s on the loaded host - and PHP's session file lock makes every
    // same-session request (a ticket click) wait behind it. Every session
    // write (auth, idle stamp, presence, the dispatcher's POSTs) already
    // happened above, the read-only render below writes nothing, and a
    // pending flash keeps the lock open so render_header's consume-unset
    // persists exactly as before. The header carries the contract so the E2E
    // walk can pin the release without a timing assertion.
    if (tb_session_release_allowed($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SESSION)) {
        session_write_close();
        header('X-TB-Session-Released: 1');
    }
    // Workflow picker (#187, re-cut by #50): the kanban page renders
    // workflow boards only - the classic merged all-statuses view is gone.
    // A single pick renders exactly that workflow's own columns (its
    // statuses in the workflow's order) and only the tasks scoped to it;
    // several picks (or several departments picked in search) render the
    // same columns as labeled groups, one per workflow (#48's grouping
    // direction). The classic entry, and with it the merged board, no
    // longer exists anywhere on this page.
    $kbWorkflows = workflow_options($pdo);
    // #42: the workflow= parameter resolves by ID only, and a value that
    // resolves to no visible workflow is an explicit 404 - never a silent
    // fallback. A non-empty scalar must be a pure id form (digits): a name
    // form, a zero, a garbage string or a mixed shape all take the same
    // explicit unknown-workflow refusal the unknown-id path has always
    // given, and a digit id that resolves to no visible workflow keeps
    // that refusal too. #50 re-cuts the array shape: workflow[]=1&workflow[]=2
    // is the multi-workflow board pick (the filter card's multi select
    // submits exactly that), where EVERY element must resolve to a visible
    // workflow - one junk element refuses the whole request, so a crafted
    // set can never silently drop the unresolvable picks and render the
    // rest. #50 re-cuts the absent/empty value too: the bare landing opens
    // the user's FIRST visible workflow's board, deterministically (the
    // picker's own order), with no memory and no redirect - the classic
    // board it used to load is retired, and the #42 round-2 discipline
    // (explicit refusals, nothing silently dropped) carries over to the
    // grouped shapes.
    $kbRaw = $_GET['workflow'] ?? null;
    $kanbanWorkflows = [];
    if ($kbRaw !== null && (is_array($kbRaw) || trim((string)$kbRaw) !== '')) {
        $kbRows = [];
        foreach ((is_array($kbRaw) ? $kbRaw : [$kbRaw]) as $kbOne) {
            $kbOne = trim((string)$kbOne);
            $kbRow = find_workflow($pdo, ctype_digit($kbOne) ? (int)$kbOne : 0);
            if (!workflow_visible($kbRow)) { http_response_code(404); exit('Workflow not found.'); }
            $kbRows[(int)$kbRow['id']] = $kbRow;
        }
        // The groups render in the picker's own order, whatever order the
        // URL carried - the same deterministic sequence every workflow
        // picker on the app renders (#38).
        foreach ($kbWorkflows as $kbwf) if (isset($kbRows[(int)$kbwf['id']])) $kanbanWorkflows[] = $kbRows[(int)$kbwf['id']];
    }
    $kbFromDept = false; // #50 v2: the department-driven grouping badge - set by the expansion below, default false everywhere else.
    if (!$kanbanWorkflows) {
        // No workflow pick: departments selected in search group the same way
        // (#48 AC1) - the picked departments' visible workflows become the
        // board(s), one plain board when the expansion is a single workflow,
        // one labeled group per workflow when several result. The department
        // filter's own WHERE is already in $filters - it scopes exactly these
        // workflows' tasks - so the grouping is a render-side expansion, no
        // extra condition.
        if (($_GET['workflow'] ?? null) === null) {
            $kbDeptIds = filter_split(filter_values('department'), [])['ids'];
            if ($kbDeptIds) {
                $kbDeptSet = array_map('intval', $kbDeptIds);
                $kbDeptWfs = [];
                foreach (workflow_options_with_departments($pdo) as $kbwfRow) {
                    if ((int)($kbwfRow['department_id'] ?? 0) !== 0 && in_array((int)$kbwfRow['department_id'], $kbDeptSet, true)) $kbDeptWfs[(int)$kbwfRow['id']] = $kbwfRow;
                }
                foreach ($kbWorkflows as $kbwf) if (isset($kbDeptWfs[(int)$kbwf['id']])) $kanbanWorkflows[] = find_workflow($pdo, (int)$kbwf['id']);
                $kanbanWorkflows = array_values(array_filter($kanbanWorkflows));
                $kbFromDept = count($kanbanWorkflows) > 1;
            }
        }
        if (!$kanbanWorkflows) {
            // #50: no resolvable workflow requested - the default board. The
            // first workflow in the picker order is the deterministic default:
            // the same board a fresh visit always lands on, with no stored
            // memory and no redirect (the #42 round-2 discipline - the request
            // renders where it is). An account that can see no workflow at all
            // gets the explicit empty state below; the merged view is gone, so
            // there is nothing to fall back to.
            foreach ($kbWorkflows as $kbwf) {
                $kbDefault = find_workflow($pdo, (int)$kbwf['id']);
                if (workflow_visible($kbDefault)) { $kanbanWorkflows = [$kbDefault]; break; }
            }
        }
    }
    $kbGrouped = count($kanbanWorkflows) > 1;
    // The department names the group labels read (id => name), fetched once.
    $kbDeptNames = [];
    foreach (all_departments($pdo) as $kbdn) $kbDeptNames[(int)$kbdn['id']] = (string)$kbdn['name'];
    // The columns read the workflow's own status order; several boards
    // render one group per workflow with exactly its own columns, so the
    // filter card's status list is the union (each group's statuses in its
    // workflow's order).
    $kanbanStatusList = [];
    foreach ($kanbanWorkflows as $kbwf) foreach (workflow_statuses($pdo, (int)$kbwf['id']) as $kbst) $kanbanStatusList[(int)$kbst['id']] = $kbst;
    $kanbanStatusList = array_values($kanbanStatusList);
    $filters=tb_task_filters_where(false);
    // A workflow board shows only its workflow's tasks (the task's
    // workflow_id is what scopes it), on top of the shared filter card's
    // conditions; a grouped board scopes the union the same way. No
    // workflow renders no columns, so nothing may leak onto the page: the
    // empty board is the honest empty state.
    $kbWhereExtra = '';
    if (count($kanbanWorkflows) === 1) { $kbWhereExtra = 't.workflow_id = ?'; $filters['where'][] = $kbWhereExtra; $filters['params'][] = (int)$kanbanWorkflows[0]['id']; }
    elseif (count($kanbanWorkflows) > 1) {
        $kbWhereExtra = 't.workflow_id IN (' . tb_in_placeholders(count($kanbanWorkflows)) . ')';
        $filters['where'][] = $kbWhereExtra;
        foreach ($kanbanWorkflows as $kbwf) $filters['params'][] = (int)$kbwf['id'];
    } else { $filters['where'][] = '1=0'; }
    // Project in focus (#164): the same header badge the task list renders,
    // fed by the same name resolver.
    $projectFilterNames=tb_project_names_by_ids($pdo,$filters['projectIds']);
    $ksql='SELECT t.id,t.title,t.status_id,t.workflow_id,t.priority,t.parent_id,p.title parent_title,t.project_id,pr.name project_name,s.name status_name,s.color status_color,s.is_done,t.deadline,t.ticket_type,t.schedule_period FROM tasks t JOIN statuses s ON s.id=t.status_id LEFT JOIN tasks p ON p.id=t.parent_id LEFT JOIN projects pr ON pr.id=t.project_id WHERE '.implode(' AND ',$filters['where']).' ORDER BY s.sort_order, s.id, (t.kanban_rank = 0) ASC, t.kanban_rank ASC, t.updated_at DESC, t.id DESC';
    $ks=$pdo->prepare($ksql);$ks->execute($filters['params']);$kanbanTasks=$ks->fetchAll();
    $kanbanAssignees=task_assignees_by_task($pdo, array_column($kanbanTasks,'id'));
    // Kanban toggle (#66): the per-user collapsed column list is a preference,
    // so a closed column stays closed across reloads and the list auto-refresh.
    // Closed columns (#97): the card drops the h-100 row stretch, so a closed
    // column renders as its header only - clearly distinct from an empty open
    // group, which keeps its card body with the "No tasks" placeholder.
    $kanbanCollapsed = array_map('intval', array_filter(explode(',', tb_user_pref_get($pdo, (int)user()['id'], 'kanban_collapsed_statuses'))));
    // One column per status in display order; tasks are grouped into it.
    // #105: the status filter is a selection of which groups stay visible -
    // when statuses are picked, only those columns render (the same ids the
    // WHERE clause filtered on, so the board and the task list can never
    // disagree); with no status filter every status column stays, as before.
    // A workflow board (#187) starts from the WORKFLOW's status list instead
    // of the global one - exactly its columns, in its own order.
    $kanbanSelected=$filters['statusIds'] ? array_flip($filters['statusIds']) : null;
    // One column set per workflow (#50): a single board renders exactly its
    // workflow's columns - the same flat set the page always rendered - and
    // several picks render the sets as labeled groups, one per workflow
    // (#48's grouping direction). A status belongs to exactly one workflow
    // (the #268 UNIQUE membership, enforced everywhere since the #51
    // required relations), so every task lands in exactly one group's
    // column set and no status can render twice on the page.
    $kanbanGroups=[];
    foreach ($kanbanWorkflows as $kgw) {
        $kgCols=[];
        foreach (workflow_statuses($pdo, (int)$kgw['id']) as $st) {
            if ($kanbanSelected!==null && !isset($kanbanSelected[(int)$st['id']])) continue;
            $kgCols[(int)$st['id']]=['status'=>$st,'tasks'=>[]];
        }
        $kanbanGroups[]=['workflow'=>$kgw,'columns'=>$kgCols];
    }
    // The collapsed flags are applied AFTER the columns are rebuilt - the
    // 66v2 merge computed them on the array right before this rebuild wiped
    // them, so a closed column never rendered closed (#65 CI fix run).
    foreach ($kanbanGroups as $kgi => $kg) foreach ($kg['columns'] as $kcid => $kcol) $kanbanGroups[$kgi]['columns'][$kcid]['collapsed'] = in_array($kcid, $kanbanCollapsed, true);
    // The task distribution reads through a status index: every task's own
    // column lookup stays O(1) whatever the grouping shape is.
    $kbColByStatus=[]; $kbGroupByWf=[];
    foreach ($kanbanGroups as $kgi => $kg) {
        $kbGroupByWf[(int)$kg['workflow']['id']] = $kgi;
        foreach ($kg['columns'] as $kcid => $kcol) $kbColByStatus[$kcid] = [$kgi, $kcid];
    }
    // #145: the board's OWN column status ids, captured before the honest-
    // fallback columns join below - the stray read covers exactly these (a
    // fallback column is a crafted workflow/status pair, not the #80 shape).
    $kbOwnStatusIds = array_map('intval', array_keys($kbColByStatus));
    foreach ($kanbanTasks as $kt) {
        $sid=(int)$kt['status_id'];
        if (!isset($kbColByStatus[$sid])) {
            // The honest-fallback column the page has always rendered for a
            // task whose status is not one of the board's own (a crafted
            // workflow/status pair): it stays INSIDE the task's own
            // workflow's group now (a single board keeps the same appended
            // column the pre-#50 code rendered).
            $kgi = $kbGroupByWf[(int)($kt['workflow_id'] ?? 0)] ?? (count($kanbanGroups) - 1);
            if (!isset($kanbanGroups[$kgi]['columns'][$sid])) {
                $kanbanGroups[$kgi]['columns'][$sid] = ['status'=>['id'=>$sid,'name'=>$kt['status_name'],'color'=>$kt['status_color']??null],'tasks'=>[]];
                $kbColByStatus[$sid] = [$kgi, $sid];
            }
        }
        [$kgi, $kcid] = $kbColByStatus[$sid];
        $kanbanGroups[$kgi]['columns'][$kcid]['tasks'][]=$kt;
    }
    // Task #229 round 2 (Admin, 2026-12-02: "The kanban page does not have up
    // and down arrow on cards"): every card in a column carries the shared
    // up/down form pair, DRY over tb_reorder_arrow_forms - the pair submits
    // the page's EXISTING move_kanban_task action with the column's visible
    // id order and the card moved one step, exactly what a drop posts (no new
    // endpoint, no new client script). Scope parity with the delivered list
    // arrows: the pair renders only when the column is COMPLETE - the
    // visible cards are every live (non-archived) task of the status - so a
    // filtered, searched or workflow-scoped board never renders arrows that
    // would submit a partial order; the move handler appends the column's
    // hidden tasks behind the ranked visible ones, which a partial arrow
    // submission would corrupt. The drop works for every signed-in user, so
    // the arrows carry no admin gate (they never tease anyone into a 403).
    // A collapsed column renders no cards, so it renders no pairs either.
    $kanbanLiveCounts=[];
    foreach ($pdo->query('SELECT status_id, COUNT(*) c FROM tasks WHERE archived_at IS NULL GROUP BY status_id') as $kblc) {
        $kanbanLiveCounts[(int)$kblc['status_id']] = (int)$kblc['c'];
    }
    $kanbanArrowsAny = false;
    foreach ($kanbanGroups as $kgi => $kg) {
        foreach ($kg['columns'] as $kcid => $kcol) {
            $kbIds = array_map(static fn(array $t): int => (int)$t['id'], $kcol['tasks']);
            $kbOn = $kbIds !== [] && ($kanbanLiveCounts[$kcid] ?? 0) === count($kbIds) && !($kcol['collapsed'] ?? false);
            $kanbanGroups[$kgi]['columns'][$kcid]['arrows_on'] = $kbOn;
            $kanbanGroups[$kgi]['columns'][$kcid]['arrow_ids'] = $kbIds;
            if ($kbOn) $kanbanArrowsAny = true;
        }
    }
    // #145: the stray-count island - one grouped query in the existing render
    // path (no new endpoint, no schema change). A column whose visible set is
    // smaller than its live count because a task of that status sits OUTSIDE
    // the picked workflows (workflow NULL or foreign - the #80 shape) hides
    // its #229 reorder arrows with no hint why; the island carries the
    // per-column stray counts and the client warns once per column per load.
    // User-filter incompleteness stays silent by design (the #132
    // disposition) - the helper counts workflow-scoping misses only, so a
    // filtered board with no strays renders no island and no toast.
    $kanbanStrays = tb_kanban_stray_counts($pdo, $kbOwnStatusIds, array_map(static fn(array $w): int => (int)$w['id'], $kanbanWorkflows));
    // The single-board render keeps the flat column set the page has always
    // rendered (byte-compatible markup, the same JS hooks); only a grouped
    // board walks the groups.
    $kanbanColumns = $kanbanGroups ? $kanbanGroups[0]['columns'] : [];
    $kanbanTotal=count($kanbanTasks);
    $ssq=$pdo->prepare('SELECT id,name,query FROM saved_searches WHERE user_id=? ORDER BY name,id');
    $ssq->execute([user()['id']]);
    $savedSearches=$ssq->fetchAll();
    $kanbanUrl=function(array $override=[]) use ($kanbanWorkflows): string {
        $qs=['page'=>'kanban'];
        // #270: the department filter rides the board links like every other
        // shared filter (the workflow key is NOT here - the picker branch
        // below already carries it, and on kanban it is the picker's key).
        foreach (['q','assignee','status','parent','project','scheduled','department'] as $fk) {if (($fv=filter_query_value($fk))!==null) $qs[$fk]=$fv;}
        // the workflow picker's selection rides every board link (#187), so
        // pagination/filter/saved-search links never leave the picked board;
        // a grouped board carries the whole picked set as the workflow[]
        // array the multi select submits (#50) - ids only, every link.
        if (count($kanbanWorkflows)===1) $qs['workflow']=(int)$kanbanWorkflows[0]['id'];
        elseif (count($kanbanWorkflows)>1) $qs['workflow']=array_map(static fn(array $w): int => (int)$w['id'], $kanbanWorkflows);
        return '?' . http_build_query(array_merge($qs,$override));
    };
    // #125: every column header carries an add-ticket link - the create form
    // opens with that column's workflow and status prefilled. A status owns
    // exactly one workflow (the #268 UNIQUE membership), so the link reads
    // the owning pair straight off workflow_statuses; the honest fallback
    // column the board renders for a crafted pair has no owning row and
    // gets no link - there is no workflow to prefill for it.
    $kbWfByStatus=[];
    foreach ($pdo->query('SELECT status_id, workflow_id FROM workflow_statuses') as $kbPrefillRow) $kbWfByStatus[(int)$kbPrefillRow['status_id']]=(int)$kbPrefillRow['workflow_id'];
    // #196: the drop that just failed (request-scoped, see the dispatcher's catch) — the board renders its
    // message on the very card that did not move, so the column a scanning eye reads is the honest one.
    $tbFailedMove = $GLOBALS['TB_STATUS_SAVE_ERROR'] ?? null;
    render_header('Kanban board',$config,$error); ?>
    <?php if ($kbWorkflows): ?>
    <div class="card p-3 mb-3"><h2 class="h6 mb-2">Which workflow do you want to see? <?=tb_help('A workflow shows exactly its own columns and only the tasks scoped to it; tasks can be scoped on the task form\'s Workflow field. Pick several workflows (or departments) in the filter card to render grouped columns - one labeled group per workflow, each name linking to that workflow\'s own board. Manage the definitions on the <a href="?page=workflows">Workflows</a> page.', true)?></h2><div class="d-flex flex-wrap gap-2 align-items-center tb-wf-picker"><?php foreach($kbWorkflows as $kbwf): $kbActive = !$kbGrouped && (int)($kanbanWorkflows[0]['id'] ?? 0)===(int)$kbwf['id']; ?><a class="btn btn-sm <?=$kbActive?'btn-primary':'btn-outline-secondary'?>" href="<?=h($kanbanUrl(['workflow'=>(int)$kbwf['id']]))?>"><?=h($kbwf['name'])?></a><?php endforeach; ?></div>
    <?php endif; ?>
    <?php if (!$kbWorkflows): // #50: the merged view is gone - with no workflow to open, the page says so instead of rendering a fallback board. ?>
    <div class="alert alert-info py-2 px-3 mb-3"><?= is_admin() ? 'No workflows exist yet - create the first one on the <a href="?page=workflow_new">Workflows</a> page; the board opens it directly.' : 'No workflows are visible to you yet - ask an administrator to create one or unhide theirs.' ?></div>
    <?php endif; ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Kanban board<?= count($kanbanWorkflows)===1 ? ' · '.h((string)$kanbanWorkflows[0]['name']) : (count($kanbanWorkflows)>1 ? ' · '.count($kanbanWorkflows).' workflows' : '') ?></h1><div class="muted"><?=$kanbanTotal?> task<?=$kanbanTotal===1?'':'s'?> across <?=array_sum(array_map(static fn(array $kg): int => count($kg['columns']), $kanbanGroups))?> status column<?=array_sum(array_map(static fn(array $kg): int => count($kg['columns']), $kanbanGroups))===1?'':'s'?><?= $kbGrouped ? ' - grouped board, one labeled group per workflow' : (count($kanbanWorkflows)===1 ? ' - workflow board, its own columns and tasks' : '') ?><?= $kanbanArrowsAny ? ' - cards carry up/down arrows too: the no-drag way to move a task' : '' ?> <?=tb_help('Same filters and saved searches as the task list — the two views share one implementation. Archived tasks only show up in the archive. Drag a card onto another column to change its status, or up and down inside a column to reorder it. On a phone or tablet press and hold a card until it lifts, then move it - a quick swipe still scrolls the board.')?></div><?php if($projectFilterNames): ?><div class="mt-1"><span class="badge text-bg-info">Project<?=count($projectFilterNames)===1?'':'s'?>: <?=h(implode(', ',$projectFilterNames))?></span> <a class="small" href="<?=h($kanbanUrl(['project'=>null]))?>">Show all tasks</a></div><?php endif; ?></div><div class="d-flex gap-2"><span class="badge text-bg-secondary align-self-center" data-tb-kanban-selected-count aria-live="polite" title="Cards held for a group drag - ctrl/cmd-click a card to add it, shift-click selects a range, drag one of the held cards to move the whole group together. The count survives the board's realtime refresh.">Selected: 0</span><a class="btn btn-outline-secondary" href="?page=tasks">Task list</a><a class="btn btn-primary" href="?page=new">+ New task</a></div></div>
    <?php tb_render_task_filter_card(['page'=>'kanban','users'=>$users,'statuses'=>$kanbanStatusList,'parents'=>$parents,'projectOptions'=>$projectOptions,'savedSearches'=>$savedSearches,'fAssignees'=>$filters['fAssignees'],'fCreators'=>$filters['fCreators'],'fStatuses'=>$filters['fStatuses'],'fParents'=>$filters['fParents'],'fProjects'=>$filters['fProjects'],'fDepartments'=>$filters['fDepartments'],'fWorkflows'=>(!$kbFromDept && $kanbanWorkflows) ? array_map(static fn(array $w): string => (string)$w['id'], $kanbanWorkflows) : []/* #270 round 2: the card's workflow select marks the board pick - on a grouped board the whole picked set marks (#50); a department-grouped board marks nothing, the groups came from the departments. The select itself is a multi on kanban (#50): several picks submit workflow[] and render the grouped board. */,'kanbanMultiWorkflow'=>true,'departmentOptions'=>all_departments($pdo),'workflowOptions'=>workflow_options_with_departments($pdo),'scopeMap'=>tb_status_scope_map($pdo),'returnUrl'=>$kanbanUrl()]); ?>
    <div id="tb-list-region" data-tb-refresh="<?=intdiv(tb_poll_ms(), 1000)?>" data-tb-rendered-at="<?=tb_region_render_stamp()?>"><?php // #50: one shared column-grid renderer - a single board and every group of a grouped board render the byte-same column markup, so the drag/drop and count hooks never fork by shape.
    $kbRenderColumns = function(array $kbCols) use ($pdo, $kanbanAssignees, $tbFailedMove, $kbWfByStatus): void { ?><div class="row g-3 row-cols-1 row-cols-md-2 row-cols-xl-3"><?php foreach($kbCols as $col): $st=$col['status']; ?><div class="col"><div class="card<?=$col['collapsed']??false?'':' h-100'?>"><div class="card-header bg-transparent d-flex justify-content-between align-items-center py-2"><div class="d-flex align-items-center gap-2"><?php // #8: the header's instructions live in the shared tb_help() "?" icon (tb_kanban_column_help) - the badge passes null so the hover-only title attribute stays off this surface; every other badge surface keeps its #218 v2 tip. ?><?=tb_status_badge((string)$st['name'], $st['color'] ?? null, null)?><?=tb_kanban_column_help($pdo, (string)$st['name'], (int)$st['id'])// #8: the badge passes null - the how-to rides this ? icon. #73: the lookup is by the row's id, not the name - same-named statuses on different workflows are distinct rows (#294), and whichever same-named row won the name map used to ride every same-named column's tooltip. ?><span class="badge text-bg-secondary" data-tb-kanban-count><?=count($col['tasks'])?></span><?php // #293: the marker lets the drop's in-place count update target THIS badge only - the status label badge beside it must never be overwritten with the number. ?><?php if(isset($kbWfByStatus[(int)$st['id']])): // #125: the column's own add-ticket control, grouped with the column identity - the create form opens with this column's workflow and status prefilled (a real link, keyboard reachable, the title names what it does). ?><a class="btn btn-sm btn-outline-primary py-0 px-2" href="?page=new&workflow=<?=$kbWfByStatus[(int)$st['id']]?>&status=<?=$st['id']?>" title="Add a task to the <?=h((string)$st['name'])?> column - the create form opens with this workflow and status prefilled" aria-label="Add a task to the <?=h((string)$st['name'])?> column">+ Add task</a><?php endif; ?></div><form method="post" class="d-inline"><?=csrf_field()?><input type="hidden" name="action" value="toggle_kanban_column"><input type="hidden" name="status_id" value="<?=$st['id']?>"><button class="btn btn-sm btn-outline-secondary py-0 px-2" aria-label="<?=$col['collapsed']??false?'Expand column':'Collapse column'?>" title="<?=$col['collapsed']??false?'Expand column':'Collapse column'?>"><?=$col['collapsed']??false?'+':'&minus;'?></button></form></div><div class="card-body p-2<?=$col['collapsed']??false?' d-none':''?>" data-status-id="<?=$st['id']?>" data-tb-kanban-column><?php if(!($col['collapsed']??false)): ?><?php foreach($col['tasks'] as $kt): ?><div class="border rounded p-2 mb-2<?=tb_task_overdue(isset($kt['deadline']) ? (string)$kt['deadline'] : null, $kt['is_done'] ?? null)?' border-danger':''?>" draggable="true" data-task-id="<?=$kt['id']?>" data-tb-kanban-card><div class="d-flex justify-content-between align-items-start gap-2"><a class="fw-semibold text-decoration-none" href="?page=task&id=<?=$kt['id']?>">#<?=$kt['id']?> · <?=h($kt['title'])?></a><?=tb_ticket_type_badge($kt['ticket_type'] ?? null, (string)$kt['title'])?><span class="badge text-bg-secondary ms-auto" title="Priority">&times;<?=h((string)max(1,min(1000,(int)($kt['priority'] ?? 1))))?></span><?php // #303: the ms-auto utility pins the priority badge to this row's right edge, top-aligned - justify-content-between used to park it mid-row as the centered middle child (or let it slide with the ticket-type badge), so the badge's horizontal position varied card by card; the badge now sits at the same relative position on every card, the up/down arrows (where the column shows them) keep the very corner. ?><?php if(!empty($col['arrows_on'])): // #229 round 2: the card's own no-drag pair - submits the SAME move_kanban_task a drop posts, with the column's full visible order and this card moved one step. ?><div class="d-inline-flex flex-column gap-1"><?=tb_reorder_arrow_forms('move_kanban_task', $col['arrow_ids'], (int)$kt['id'], '#'.(int)$kt['id'].' · '.(string)$kt['title'], ['id' => (string)(int)$kt['id'], 'status_id' => (string)$col['status']['id']])?></div><?php endif; ?></div><div class="small muted mt-1"><?=tb_assignee_pick_trigger((int)$kt['id'], $kanbanAssignees[(int)$kt['id']]??[])// #297: the card's assignee line is the click-and-select trigger.?><?php if($kt['project_id']): ?> · <a href="?page=project&id=<?=$kt['project_id']?>">#<?=$kt['project_id']?> · <?=h($kt['project_name'])?></a><?php endif; if($kt['parent_id']): ?> · parent <a href="?page=task&id=<?=$kt['parent_id']?>">#<?=$kt['parent_id']?></a><?php endif; if($kt['schedule_period'] !== null && $kt['schedule_period'] !== ''): // #251: the card says the task is scheduled and with what period - the same info-badge the task page and the task list render. ?> · <span class="badge text-bg-info" title="Auto-reopen schedule"><?=h(schedule_periods()[$kt['schedule_period']] ?? $kt['schedule_period'])?></span><?php endif; if(!empty($kt['deadline'])): // #281: the card shows the deadline like the list column does, the red alarm badge when the task is overdue. ?> · <?=tb_deadline_cell(isset($kt['deadline']) ? (string)$kt['deadline'] : null, tb_task_overdue(isset($kt['deadline']) ? (string)$kt['deadline'] : null, $kt['is_done'] ?? null))?><?php endif; ?></div><?php if($tbFailedMove !== null && (int)$tbFailedMove['task_id']===(int)$kt['id']): // #196: the failed drop is visible where the status is displayed - on the very card that did not move (it stayed in this column). ?><div class="alert alert-danger py-1 px-2 mt-2 mb-0 small" data-tb-status-save-error><strong>Move failed:</strong> <?=h((string)$tbFailedMove['message'])?> The card stayed where it was.</div><?php endif; ?></div><?php endforeach; endif; if(!$col['tasks']): ?><div class="text-center muted small py-3">No tasks</div><?php endif; ?></div></div></div><?php endforeach; ?></div><?php };
    if ($kbGrouped): foreach ($kanbanGroups as $kg): // #50: one labeled group per workflow - the group header names the workflow and links its own board (the #48 grouping direction); a department-driven grouping labels the group with the department too. ?>
    <div class="mb-4" data-tb-kanban-group><h2 class="h5 mb-2"><a class="text-decoration-none" href="<?=h($kanbanUrl(['workflow'=>(int)$kg['workflow']['id']]))?>"><?=h((string)$kg['workflow']['name'])?></a><?php if ($kbFromDept && (int)($kg['workflow']['department_id'] ?? 0) !== 0): ?><span class="badge text-bg-info ms-2" title="Department"><?=h((string)($kbDeptNames[(int)$kg['workflow']['department_id']] ?? ''))?></span><?php endif; ?></h2><?php $kbRenderColumns($kg['columns']); ?></div>
    <?php endforeach; else: $kbRenderColumns($kanbanColumns); endif; ?></div>
    <?php if ($kanbanStrays): // #145: the stray island rides OUTSIDE the swapped region (the refresh engine replaces the region's children only), so the once-per-load toast loop below reads the load-time data and the 10s poll can never repeat a toast; the JSON_HEX_* flags make the payload safe inside a raw script block (the #297 island discipline). ?><script type="application/json" data-tb-kanban-strays><?=json_encode($kanbanStrays, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)?></script><?php endif; ?>

    
    <?php tb_render_list_refresh_script(); ?>
    <?php if (user()): ?>
    <style>/* the #228 landing gap, page-scoped so the shared header stylesheet stays untouched */.tb-kanban-gap{height:34px;border:2px dashed var(--bs-primary,#0d6efd);background:rgba(13,110,253,.08);border-radius:4px;margin-bottom:.5rem;pointer-events:none}</style>
    <?=tb_drag_drop_core_script()?>
    <script>
// #228 v2: the drop's fetch path - shared by the mouse and the touch drop
// (one sender, one toast, DRY). The drop no longer reloads the page: the move
// posts through fetch with tb_ajax=1, the server answers a JSON body
// ({ok, message}) instead of the redirect+flash round-trip, the card is
// already where the gap stood, the column count badges update in place and
// the update message shows as a toast (the #272 layer's markup and lifecycle
// - the head <style> ships the rules; when this page runs without #272 the
// same rules inject once below, so the toast looks like a toast in both
// worlds and the composed board finds the real CSS and injects nothing).
// A refused move puts the card back where it was picked up and renders the
// #196 alert on it - the same markup the server renders, still no pageload.
// Without fetch (or on any non-JSON/network answer) the sender returns false
// and the caller falls back to the plain form round-trip - the pre-v2
// behaviour, scroll marker included; no-JS boards never run this at all.
(function(){
if(!window.fetch)return;
var toastCss=function(){
    var has=Array.prototype.some.call(document.querySelectorAll('head style'),function(s){return s.textContent.indexOf('.tb-toast-stack')!==-1;});
    if(has)return;
    var st=document.createElement('style');
    // the fallback copy of the #272 toast rules - identical selectors, so the
    // composed board (which always finds #272's real block first) renders
    // byte-identically with or without this branch
    st.textContent='.tb-toast-stack{position:fixed;top:.75rem;left:50%;transform:translateX(-50%);z-index:1085;display:flex;flex-direction:column;align-items:center;gap:.5rem;width:max-content;max-width:calc(100vw - 1.5rem);pointer-events:none}.tb-toast{pointer-events:auto;margin:0;max-width:min(100%,42rem);box-shadow:0 .5rem 1rem rgba(0,0,0,.15);transition:opacity .2s ease,transform .2s ease}.tb-toast[data-tb-toast="closing"]{opacity:0;transform:translateY(-.25rem)}@media (prefers-reduced-motion:reduce){.tb-toast{transition:none}}';
    document.head.appendChild(st);
};
var updateCounts=function(){
    // #293: the count badge only. The selector grabbed the FIRST .badge in the
    // card header - the status label badge - and overwrote its text with the
    // bare card count: every successful drop turned the column labels into
    // numbers (the report's "the column labels became numbers showing the
    // actual numbers of cards"). The count badge carries its own marker since
    // this patch, so the update can only ever land on it and the status badge
    // keeps its label.
    Array.prototype.forEach.call(document.querySelectorAll('[data-tb-kanban-column]'),function(col){
        var badge=col.closest('.card')?col.closest('.card').querySelector('.card-header [data-tb-kanban-count]'):null;
        if(badge)badge.textContent=String(col.querySelectorAll('[data-tb-kanban-card]').length);
    });
};
var toast=function(message,cls){
    toastCss();
    var stack=document.querySelector('.tb-toast-stack');
    if(!stack){stack=document.createElement('div');stack.className='tb-toast-stack';document.body.appendChild(stack);}
    var t=document.createElement('div');
    t.className='alert '+(cls||'alert-success')+' tb-toast alert-dismissible';
    t.setAttribute('data-tb-toast','auto');
    t.setAttribute('role','status');
    t.appendChild(document.createTextNode(message));
    var b=document.createElement('button');b.type='button';b.className='btn-close';b.setAttribute('data-tb-toast-close','');b.setAttribute('aria-label','Dismiss');
    t.appendChild(b);
    stack.appendChild(t);
    // the same lifecycle #272 gives its page-load toasts: close after 5s,
    // pause while the pointer hovers, dismiss button, 200ms fade (#272's own
    // script binds only the toasts the page rendered, so a toast created
    // after a fetch manages its own)
    var close=function(){if(t.dataset.tbToast==='closing')return;t.dataset.tbToast='closing';setTimeout(function(){t.remove();},200);};
    var timer=setTimeout(close,5000);
    t.addEventListener('mouseenter',function(){clearTimeout(timer);});
    t.addEventListener('mouseleave',function(){timer=setTimeout(close,2500);});
    b.addEventListener('click',function(){close();});
};
// #145: the stray-column warning - the island lists the rendered columns
    // whose live count exceeds the visible cards because of workflow-scoping
    // misses (a task of that status with workflow NULL or foreign to the
    // picked workflows, the #80 shape): the column renders incomplete and its
    // #229 reorder arrows hide with no hint why. One warning toast per column
    // per load through the same factory (the class parameter picks the
    // warning look; every existing success toast rides the untouched
    // default), the #272 lifecycle (5s auto-dismiss, hover pause, manual
    // close) included. The toast fires on the load-time island only: this
    // script sits OUTSIDE the swapped region, so the 10s poll re-render never
    // re-runs it, and the window guard is the belt against a same-status
    // re-fire within one load.
    var strays=[];
    try{var strayIsland=document.querySelector('script[type="application/json"][data-tb-kanban-strays]');if(strayIsland)strays=JSON.parse(strayIsland.textContent||'[]');}catch(e){strays=[];}
    var strayToasted=window.TBKanbanStrayToasted||(window.TBKanbanStrayToasted={});
    Array.prototype.forEach.call(strays,function(s){
        if(strayToasted[s.status_id])return;
        strayToasted[s.status_id]=1;
        var col=document.querySelector('[data-tb-kanban-column][data-status-id="'+String(s.status_id)+'"]');
        var card=col?col.closest('.card'):null;
        var head=card?card.querySelector('.card-header'):null;
        var badge=head?head.querySelector('.badge:not([data-tb-kanban-count])'):null;
        var name=badge?(badge.textContent||'').trim():('Status #'+String(s.status_id));
        toast(name+': '+String(s.count)+' task'+(s.count===1?' sits':'s sit')+' outside the picked workflows (workflow empty or foreign), so this column renders incomplete and its reorder arrows are hidden. Scope the stray task'+(s.count===1?'':'s')+' to a workflow on this board to restore them.','alert-warning');
    });
var showCardAlert=function(card,message){
    // the #196 contract: the failed move is visible ON THE CARD THAT DID NOT
    // MOVE - the exact markup the server renders, built without innerHTML for
    // the message text
    var old=card.querySelector('[data-tb-status-save-error]');
    if(old)old.remove();
    var alert=document.createElement('div');
    alert.className='alert alert-danger py-1 px-2 mt-2 mb-0 small';
    alert.setAttribute('data-tb-status-save-error','');
    var strong=document.createElement('strong');strong.textContent='Move failed: ';
    alert.appendChild(strong);
    alert.appendChild(document.createTextNode(message+' The card stayed where it was.'));
    card.appendChild(alert);
};
window.TBKanbanDrop={
    send:function(dragged,column,ids,origin,fallback){
        if(!window.URLSearchParams||typeof fallback!=='function'){if(typeof fallback==='function')fallback();return;}
        var fields=new URLSearchParams();
        fields.set('csrf',(document.querySelector('input[name="csrf"]')||{}).value||'');
        fields.set('action','move_kanban_task');
        fields.set('id',dragged.getAttribute('data-task-id')||'');
        fields.set('status_id',column.getAttribute('data-status-id')||'');
        fields.set('tb_ajax','1');
        ids.forEach(function(taskId){fields.append('order[]',taskId);});
        // the same URL the plain form posts to (#175) - the fetch never
        // navigates and the ajax branch never redirects
        var dropUrl=window.location.pathname+window.location.search;
        return fetch(dropUrl,{method:'POST',body:fields,credentials:'same-origin',headers:{'Accept':'application/json'}})
            .then(function(res){
                var ct=res.headers.get('content-type')||'';
                if(!res.ok||ct.indexOf('application/json')===-1){fallback();return;}
                return res.json().then(function(data){
                    if(data&&data.ok){
                        // a #51 refresh landing while the move was in flight
                        // already re-rendered the persisted truth - the card
                        // may be detached then; only the toast is owed
                        if(dragged.isConnected)updateCounts();
                        // #129: a card the selection held and dropped alone
                        // leaves the held selection, exactly like a landed
                        // card of a group drop does (the chip follows)
                        if(window.TBKanbanSelection)window.TBKanbanSelection.forget(dragged.getAttribute('data-task-id')||'');
                        toast(data.message);
                        try{sessionStorage.removeItem('tb-kanban-return-scroll');}catch(err){}
                        return;
                    }
                    // refused: the card goes back to where it was picked up
                    // and the #196 alert lands on it - still no pageload
                    if(origin&&origin.parent&&origin.parent.isConnected&&dragged.isConnected){
                        origin.parent.insertBefore(dragged,origin.next&&origin.next.parentNode===origin.parent?origin.next:null);
                    }
                    if(dragged.isConnected)showCardAlert(dragged,(data&&data.message)||'The move was refused.');
                });
            })
            .catch(function(){fallback();});
    },
    // #140: the batched drop - the same fetch contract as send, one POST for
    // the whole group. The answer carries rejected[]: every kept-back card
    // returns to the exact spot it was picked up from (origin captured at
    // dragstart) and the #196 alert lands ON it - the AC's visible partial
    // rejection. The cards that landed keep their spot and lose the
    // selection highlight; a kept-back card stays selected.
    sendMulti:function(cards,column,ids,groupIds,origins,fallback){
        if(!window.URLSearchParams||typeof fallback!=='function'){if(typeof fallback==='function')fallback();return;}
        var fields=new URLSearchParams();
        fields.set('csrf',(document.querySelector('input[name="csrf"]')||{}).value||'');
        fields.set('action','move_kanban_tasks');
        fields.set('status_id',column.getAttribute('data-status-id')||'');
        fields.set('tb_ajax','1');
        groupIds.forEach(function(taskId){fields.append('ids[]',taskId);});
        ids.forEach(function(taskId){fields.append('order[]',taskId);});
        var dropUrl=window.location.pathname+window.location.search;
        return fetch(dropUrl,{method:'POST',body:fields,credentials:'same-origin',headers:{'Accept':'application/json'}})
            .then(function(res){
                var ct=res.headers.get('content-type')||'';
                if(!res.ok||ct.indexOf('application/json')===-1){fallback();return;}
                return res.json().then(function(data){
                    if(data&&data.ok){
                        var rejectedIds=(data.rejected||[]).map(function(r){return String(r.id);});
                        var reasons={};
                        (data.rejected||[]).forEach(function(r){reasons[String(r.id)]=(r&&r.reason)||'The move was refused.';});
                        cards.forEach(function(c){
                            var cid=c.getAttribute('data-task-id')||'';
                            if(rejectedIds.indexOf(cid)>-1){
                                var og=origins.filter(function(o){return o.card===c;})[0];
                                if(og&&og.parent&&og.parent.isConnected&&c.isConnected){
                                    og.parent.insertBefore(c,og.next&&og.next.parentNode===og.parent?og.next:null);
                                }
                                if(c.isConnected)showCardAlert(c,reasons[cid]);
                                return; // a kept-back card stays selected
                            }
                            c.classList.remove('tb-kanban-selected');
                            // #129: the landed card leaves the id-keyed held
                            // selection too (the store drives the highlight,
                            // the chip counts what is still held)
                            if(window.TBKanbanSelection)window.TBKanbanSelection.forget(cid);
                        });
                        if(cards.some(function(c){return c.isConnected;}))updateCounts();
                        toast(data.message);
                        try{sessionStorage.removeItem('tb-kanban-return-scroll');}catch(err){}
                        return;
                    }
                    // refused as a whole: every card goes back to where it
                    // was picked up, the #196 alert lands on each
                    cards.forEach(function(c){
                        var og=origins.filter(function(o){return o.card===c;})[0];
                        if(og&&og.parent&&og.parent.isConnected&&c.isConnected){
                            og.parent.insertBefore(c,og.next&&og.next.parentNode===og.parent?og.next:null);
                        }
                        if(c.isConnected)showCardAlert(c,(data&&data.message)||'The move was refused.');
                    });
                    if(cards.some(function(c){return c.isConnected;}))updateCounts();
                });
            })
            .catch(function(){fallback();});
    }
};
})();
    </script>
    <script>
// Drag & drop on the kanban board (#154): the cards are native HTML5 draggables
// and every column body is a drop zone. The listeners live on the #tb-list-region
// itself with event delegation, so the #51 realtime refresh (which replaces only
// the region's children) never orphans them. A drop places the card where it was
// released, collects the column's new DOM order and posts the move: #228 v2
// sends it through the TBKanbanDrop fetch path first (no pageload - the card
// stays where the gap stood, the counts update, the update message shows as a
// toast) and falls back to the plain form round-trip the column collapse toggle
// uses when fetch is unavailable or the answer is not the JSON contract:
// move_kanban_task writes the status change and the 1..N ranks server side.
(function(){
var region=document.querySelector('#tb-list-region');
if(!region)return;
var dragged=null;
// #228: the landing gap - the same placeholder the reorder lists show
// (statuses #156, workflows #220), now built on the shared window.TBDD core
// this page emits above. While a card is dragged the gap sits exactly where
// the drop would land, column by column; it carries no task id, so the
// submitted order never includes it, and the drop inserts the card where the
// gap stands.
var gap=null;
var removeGap=function(){if(gap&&gap.parentNode){gap.parentNode.removeChild(gap);}};
// #140: the multi-card selection - ctrl/cmd-click toggles a card in the
// selection, shift-click selects the range from the last picked card within
// its column, and a plain click keeps its navigation role untouched (the
// cards are links).
// #129: the selection lives keyed by data-task-id, NOT in the DOM classes
// alone. The #51 realtime refresh per-node patch syncs every card's class
// attribute from the server markup (which never carries the selection), so
// the class-only selection died on the very tick that followed it - the
// group was gone by the time the visitor grabbed a card and only one card
// moved (Admin's reopen on the parent). The id store is the truth: the
// classes are the visual the store re-applies after every region swap (the
// refresh engine announces itself with the tb-list-region:swapped event the
// bulk wiring already listens for), a card whose row vanished from the board
// (archived, filtered away) leaves the held set, and the shift-range anchor
// is keyed by id too so the range survives a swap between the picks. The
// Selected: N chip in the page head (#134 pattern: the server renders the
// zero, the script keeps it live) makes the held selection visible before
// the drag starts; the chip sits OUTSIDE the swapped region so the patch
// never rewrites it.
var selectedIds=[];
var pickedAnchorId=null;
var cardById=function(id){
    if(!id)return null;
    var cards=region.querySelectorAll('[data-tb-kanban-card]');
    for(var i=0;i<cards.length;i++){if(cards[i].getAttribute('data-task-id')===id)return cards[i];}
    return null;
};
var updateChip=function(){
    var chip=document.querySelector('[data-tb-kanban-selected-count]');
    if(!chip)return;
    chip.textContent='Selected: '+selectedIds.length;
};
var selectCard=function(card){
    var id=card.getAttribute('data-task-id')||'';
    if(id&&selectedIds.indexOf(id)===-1)selectedIds.push(id);
    card.classList.add('tb-kanban-selected');
};
var unselectCard=function(card){
    var id=card.getAttribute('data-task-id')||'';
    var ix=selectedIds.indexOf(id);
    if(ix>-1)selectedIds.splice(ix,1);
    card.classList.remove('tb-kanban-selected');
};
// #129: re-apply the held selection to the swapped-in cards and prune the
// ids whose cards no longer render - the store follows the tasks, the classes
// follow the store.
var reapplySelection=function(){
    var live={};
    var cards=region.querySelectorAll('[data-tb-kanban-card]');
    for(var i=0;i<cards.length;i++){
        var id=cards[i].getAttribute('data-task-id')||'';
        if(selectedIds.indexOf(id)>-1){cards[i].classList.add('tb-kanban-selected');live[id]=1;}
    }
    var kept=[];
    for(var k=0;k<selectedIds.length;k++){if(live[selectedIds[k]]===1)kept.push(selectedIds[k]);}
    selectedIds=kept;
    updateChip();
};
document.addEventListener('tb-list-region:swapped',function(){
    // no cards on the board right now (a filtered-to-empty view): keep the
    // held set, the cards may come back with the next filter change
    if(!region.querySelector('[data-tb-kanban-card]'))return;
    reapplySelection();
});
// #129: the drag reads the held group straight from the id store in DOM
// order - the classes are the visual, the store is the truth.
var selectedCards=function(){
    var out=[],cards=region.querySelectorAll('[data-tb-kanban-card]');
    for(var i=0;i<cards.length;i++){if(selectedIds.indexOf(cards[i].getAttribute('data-task-id'))>-1)out.push(cards[i]);}
    return out;
};
var columnCards=function(col){return Array.prototype.filter.call(col.children,function(el){return el.hasAttribute&&el.hasAttribute('data-tb-kanban-card');});};
region.addEventListener('click',function(e){
    var card=e.target.closest&&e.target.closest('[data-tb-kanban-card]');
    if(!card)return;
    if(!(e.ctrlKey||e.metaKey||e.shiftKey))return;
    // a modifier click selects - it must never open the task link a card
    // carries (ctrl+click on a link is the browser's new-tab gesture)
    e.preventDefault();
    e.stopPropagation();
    if(e.shiftKey&&pickedAnchorId){
        var anchor=cardById(pickedAnchorId);
        if(anchor&&anchor.isConnected&&anchor.parentNode===card.parentNode){
            var siblings=columnCards(card.parentNode);
            var a=siblings.indexOf(anchor),b=siblings.indexOf(card);
            if(a>-1&&b>-1){
                siblings.slice(Math.min(a,b),Math.max(a,b)+1).forEach(function(c){
                    var cid=c.getAttribute('data-task-id')||'';
                    if(selectedIds.indexOf(cid)===-1)selectedIds.push(cid);
                    c.classList.add('tb-kanban-selected');
                });
                updateChip();
                return;
            }
        }
    }
    if(selectedIds.indexOf(card.getAttribute('data-task-id'))>-1)unselectCard(card);
    else{selectCard(card);pickedAnchorId=card.getAttribute('data-task-id')||null;}
    updateChip();
});
// #129: the store is reachable from the drop senders - a landed card leaves
// the held set (the multi drop's kept-back cards stay, the single drop's
// held card leaves with its move). Minimal API: forget only, the chip
// exposes the count.
window.TBKanbanSelection={
    forget:function(id){
        var ix=selectedIds.indexOf(id);
        if(ix>-1)selectedIds.splice(ix,1);
        var c=cardById(id);
        if(c)c.classList.remove('tb-kanban-selected');
        updateChip();
    }
};
// #140: the drag carries the whole selection when the picked-up card is part
// of it (DOM order = the group's relative order), else the selection
// collapses to the picked-up card and the single-card path runs exactly as
// before. The drag preview shows how many cards are dragged (a counter chip
// rides as the drag image).
var group=[];
var groupOrigins=[];
region.addEventListener('dragstart',function(e){
    var card=e.target.closest&&e.target.closest('[data-tb-kanban-card]');
    if(!card)return;
    dragged=card;
    group=selectedCards();
    if(group.indexOf(card)===-1){
        group=[card];
    }else{
        group.sort(function(a,b){return (a.compareDocumentPosition(b)&Node.DOCUMENT_POSITION_FOLLOWING)?-1:1;});
    }
    // where every group card came from - a rejected card returns exactly
    // here (the fetch path's rejection branch uses this)
    groupOrigins=group.map(function(c){return{card:c,parent:c.parentNode,next:c.nextSibling};});
    group.forEach(function(c){c.classList.add('tb-kanban-dragging');});
    try{e.dataTransfer.setData('text/plain',card.getAttribute('data-task-id')||'');}catch(err){}
    e.dataTransfer.effectAllowed='move';
    if(group.length>1){
        var chip=document.createElement('div');
        chip.textContent=group.length+' cards';
        chip.style.cssText='position:absolute;top:-1000px;left:-1000px;padding:2px 10px;border-radius:12px;background:#0d6efd;color:#fff;font:600 12px/1.6 sans-serif;';
        document.body.appendChild(chip);
        try{e.dataTransfer.setDragImage(chip,20,12);}catch(err){}
        setTimeout(function(){if(chip.parentNode)chip.parentNode.removeChild(chip);},0);
    }
});
region.addEventListener('dragend',function(){
    removeGap();
    group.forEach(function(c){c.classList.remove('tb-kanban-dragging');});
    if(dragged){dragged.classList.remove('tb-kanban-dragging');dragged=null;}
    group=[];
    groupOrigins=[];
});
region.addEventListener('dragover',function(e){
    if(!dragged)return;
    var column=e.target.closest&&e.target.closest('[data-tb-kanban-column]');
    if(!column)return;
    e.preventDefault();
    e.dataTransfer.dropEffect='move';
    // the gap moves with the pointer: the core's midpoint rule decides
    // before/after the card under it, below the last card means the end of
    // the column.
    if(!gap)gap=TBDD.gap('div','data-tb-kanban-gap','tb-kanban-gap');
    var target=TBDD.target(TBDD.rows(column,'data-tb-kanban-card',dragged),e.clientY);
    removeGap();
    if(target){column.insertBefore(gap,target);}
    else{column.appendChild(gap);}
});
region.addEventListener('drop',function(e){
    if(!dragged)return;
    var column=e.target.closest&&e.target.closest('[data-tb-kanban-column]');
    if(!column&&!(gap&&gap.parentNode))return;
    e.preventDefault();
    // the drop lands exactly where the gap showed - the gap's own column is
    // the one the pointer last hovered, so it wins over the drop event's
    // target. A drop with no gap on screen (released before the first
    // dragover) falls back to the card under the cursor, the pre-#228
    // behaviour; a drop on the moved card itself keeps the DOM order exactly
    // as it is.
    column=(gap&&gap.parentNode)||column;
    // #228 v2: where the card came from - a refused move returns exactly here
    // (the fetch path's failure branch uses this; the DOM move below happens
    // first so the card stands where the gap showed while the move posts).
    var origin={parent:dragged.parentNode,next:dragged.nextSibling};
    var card=e.target.closest&&e.target.closest('[data-tb-kanban-card]');
    // #140: the group lands exactly where the gap showed, in the group's own
    // relative order - the first insert takes the gap's slot, the rest stack
    // after it. Single-card drops keep the pre-#140 inserts untouched.
    if(group.length>1&&groupOrigins.length){
        if(gap&&gap.parentNode===column){group.forEach(function(c){column.insertBefore(c,gap);});}
        else if(card&&card.parentElement===column&&group.indexOf(card)===-1){group.forEach(function(c){column.insertBefore(c,card);});}
        else if(!card||group.indexOf(card)>-1){group.forEach(function(c){column.appendChild(c);});}
    }else{
        if(gap&&gap.parentNode===column){column.insertBefore(dragged,gap);}
        else if(card&&card!==dragged&&card.parentElement===column){column.insertBefore(dragged,card);}
        else if(!card){column.appendChild(dragged);}
    }
    removeGap();
    group.forEach(function(c){c.classList.remove('tb-kanban-dragging');});
    if(dragged)dragged.classList.remove('tb-kanban-dragging');
    var ids=[];
    column.querySelectorAll('[data-tb-kanban-card]').forEach(function(c){ids.push(c.getAttribute('data-task-id'));});
    // #293: the dragend event fires right after the drop and nulls the dragged
    // card variable - but the fallback runs LATER, when the fetch has already
    // failed, and it reads the dragged card's task id across that async
    // boundary. Capture it NOW, while the card is still in hand: on the
    // unfixed tree the fallback died here with "Cannot read properties of
    // null (reading 'getAttribute')" - an unhandled rejection, NO submission
    // at all, the move silently lost (the card sat in its new spot until the
    // next refresh snapped it back).
    var droppedTaskId=dragged.getAttribute('data-task-id')||'';
    // #228 v2: the drop stays on the page - the fetch path answers in place.
    // The plain form round-trip below is the FALLBACK: it runs only when the
    // sender could not handle the drop (no fetch, a non-JSON answer, a network
    // failure) - the pre-v2 behaviour, exactly, scroll marker included.
    var submitFallback=function(){
    var form=document.createElement('form');
    form.method='post';
    // the current URL, so the move returns the visitor to exactly the board
    // (with its filters) they were dragging on - success and failure alike
    // (#175: the redirect rides the same URL, the filter never clears).
    // #175 round 2: the advanced panel state rides along as adv=1/0 - an
    // explicit request key the filter card honours, so the returned board
    // re-opens exactly the panel the visitor dragged on instead of the #48
    // URL-key guess (a filtered board no longer pops the panel open).
    var dropUrl=window.location.pathname+window.location.search;
    try{
        var adv=document.getElementById('advanced-filters');
        dropUrl+=(window.location.search?'&':'?')+'adv='+(adv&&adv.classList.contains('show')?'1':'0');
    }catch(err){}
    form.action=dropUrl;
    // and the scroll position: the plain form round-trip is a full reload that
    // lands at the top of the board, so the cards the visitor was arranging
    // scrolled out of view. Store where they were looking; the reader below
    // restores it once, on the load this submit produces.
    try{sessionStorage.setItem('tb-kanban-return-scroll',String(Math.round(window.scrollY||0)));}catch(err){}
    var field=function(name,value){
        var input=document.createElement('input');
        input.type='hidden';input.name=name;input.value=value;
        form.appendChild(input);
    };
    // every form on the page carries the same session token - the collapse
    // toggles and the filter card render it already, so the drop form reuses it
    field('csrf',(document.querySelector('input[name="csrf"]')||{}).value||'');
    field('action','move_kanban_task');
    field('id',droppedTaskId);
    field('status_id',column.getAttribute('data-status-id')||'');
    ids.forEach(function(taskId){field('order[]',taskId);});
    document.body.appendChild(form);
    // #293: the fallback is the full-reload round-trip, and the #275 preloader
    // must cover it - the report asks for the overlay "until the page
    // refreshes" and points at the one that already exists (DRY). A raw
    // form.submit() bypasses the submit event the preloader listens on, so
    // the round-trip ran with no feedback at all (the report's dead wait,
    // "I can not grab the next card"). requestSubmit() fires the event, the
    // overlay is up from the drop moment until the fresh page lands
    // (pageshow re-arms the board, the 8 s watchdog covers a hung
    // navigation) - the same wiring the messages composer already uses.
    if(typeof form.requestSubmit==='function'){form.requestSubmit();}
    else{form.submit();}
    };
    // #140: the multi-card drop posts the batched action - ids[] is the
    // group's target relative order, order[] the target column's visible
    // order after the optimistic inserts. The fallback form mirrors it (the
    // reloaded board shows the kept-back cards in their own columns, the
    // flash names the counts).
    if(group.length>1&&groupOrigins.length){
        var groupIds=group.map(function(c){return c.getAttribute('data-task-id')||'';});
        var submitMultiFallback=function(){
            var mform=document.createElement('form');
            mform.method='post';
            var dropUrl=window.location.pathname+window.location.search;
            try{
                var adv=document.getElementById('advanced-filters');
                dropUrl+=(window.location.search?'&':'?')+'adv='+(adv&&adv.classList.contains('show')?'1':'0');
            }catch(err){}
            mform.action=dropUrl;
            try{sessionStorage.setItem('tb-kanban-return-scroll',String(Math.round(window.scrollY||0)));}catch(err){}
            var mField=function(name,value){
                var input=document.createElement('input');
                input.type='hidden';input.name=name;input.value=value;
                mform.appendChild(input);
            };
            mField('csrf',(document.querySelector('input[name="csrf"]')||{}).value||'');
            mField('action','move_kanban_tasks');
            mField('status_id',column.getAttribute('data-status-id')||'');
            groupIds.forEach(function(taskId){mField('ids[]',taskId);});
            ids.forEach(function(taskId){mField('order[]',taskId);});
            document.body.appendChild(mform);
            if(typeof mform.requestSubmit==='function'){mform.requestSubmit();}
            else{mform.submit();}
        };
        if(window.TBKanbanDrop&&window.TBKanbanDrop.sendMulti){window.TBKanbanDrop.sendMulti(group,column,ids,groupIds,groupOrigins,submitMultiFallback);return;}
        submitMultiFallback();
        return;
    }
    if(window.TBKanbanDrop){window.TBKanbanDrop.send(dragged,column,ids,origin,submitFallback);return;}
    submitFallback();
});
})();
// #175 round 2: the drop's full-reload round-trip lands the browser at the top
// of the page - the visitor "is no longer there", the cards they were arranging
// scrolled out of view (the 12:24 report: "the whole page refreshes jumping to
// the top"). The drop stored the scroll position right before submitting (the
// tb-kanban-return-scroll marker); this reader restores it exactly once, on the
// load the drop itself produced, and clears the marker so any later manual
// reload keeps the normal top-of-page behaviour. Same guard as the drop paths:
// without the kanban region this script is a no-op.
(function(){
if(!document.querySelector('#tb-list-region'))return;
try{
    var saved=parseInt(sessionStorage.getItem('tb-kanban-return-scroll')||'',10);
    if(isFinite(saved)&&saved>=0){
        sessionStorage.removeItem('tb-kanban-return-scroll');
        // #228: restore INSTANTLY. The page css ships Bootstrap's
        // @media (prefers-reduced-motion: no-preference){:root{scroll-behavior:smooth}},
        // and per the CSSOM spec a two-argument scrollTo follows the scrolling
        // element's computed behavior - so the restore glided from the top of
        // the board down to the saved position as a visible animation (the
        // flicker the report names). behavior:'instant' pins the jump; the
        // inline style flip covers engines without the options form.
        try{window.scrollTo({top:saved,left:0,behavior:'instant'});}
        catch(err){
            var root=document.documentElement;
            var prev=root.style.scrollBehavior;
            root.style.scrollBehavior='auto';
            window.scrollTo(0,saved);
            root.style.scrollBehavior=prev;
        }
    }
}catch(err){}
})();
// Touch support (#154 v2): the native HTML5 drag above never fires on phones
// and tablets - a finger produces pointer/touch events, not dragstart/drop -
// so dragging on the board did nothing at all on mobile. The touch path
// mirrors the mouse path gesture for gesture: press and HOLD a card (~260 ms)
// to pick it up (a quick swipe still scrolls the board like before), the card
// follows the finger, the column under it lights up (tb-kanban-over) and
// lifting the finger posts the same move_kanban_task form the desktop drop
// submits. Mouse dragging stays on the HTML5 path above - nothing changes
// there.
(function(){
var region=document.querySelector('#tb-list-region');
if(!region||!window.PointerEvent)return;
var dragged=null,pressTimer=null,activePointer=null,startX=0,startY=0,startColumn=null,startNext=null,swallowClick=0;
var PICK_DELAY=260,MOVE_SLOP=10,FINGER_LIFT=14;
var columnUnder=function(x,y){
    // elementFromPoint above the fingertip - a straight look at (x, y) finds
    // the dragged card itself, so the aim point rides over the finger
    var el=document.elementFromPoint(x,y-FINGER_LIFT);
    return el&&el.closest?el.closest('[data-tb-kanban-column]'):null;
};
var place=function(column,x,y){
    // the #51 realtime refresh can replace the region mid-drag: a detached
    // card ends the gesture instead of being pushed back into the new DOM
    if(!dragged.isConnected){stop(false);return;}
    if(dragged.parentElement!==column){column.appendChild(dragged);}
    var el=document.elementFromPoint(x,y-FINGER_LIFT);
    var card=el&&el.closest?el.closest('[data-tb-kanban-card]'):null;
    if(card&&card!==dragged&&card.parentElement===column){
        // above or below the card's midpoint decides before/after - so the
        // bottom of a column is reachable by aiming under the last card
        var box=card.getBoundingClientRect();
        column.insertBefore(dragged,y-FINGER_LIFT>box.top+box.height/2?card.nextElementSibling:card);
    }
};
var submit=function(column){
    var ids=[];
    column.querySelectorAll('[data-tb-kanban-card]').forEach(function(c){ids.push(c.getAttribute('data-task-id'));});
    // #293: the same async-boundary capture as the mouse path - stop() nulls
    // the dragged card right after submit() returns, and the fallback only
    // runs when the fetch has already failed, so the id must be in hand.
    var droppedTaskId=dragged.getAttribute('data-task-id')||'';
    // #228 v2: the touch drop stays on the page too - the same fetch sender
    // the mouse drop uses (one sender, DRY), the same in-place toast and the
    // same refusal handling; the origin is the pickup position the gesture
    // already keeps (startColumn/startNext). The plain form round-trip below
    // is the fallback, the pre-v2 behaviour, exactly.
    var origin={parent:startColumn,next:startNext};
    var submitFallback=function(){
    var form=document.createElement('form');
    form.method='post';
    // the current URL, exactly like the mouse drop above - the move returns
    // the visitor to the same view, filters included (#175). #175 round 2
    // rides the same two extras on the touch path: adv=1/0 pins the advanced
    // panel state the visitor dragged on, and the scroll marker restores the
    // viewport the full-reload round-trip would otherwise jump away from.
    var dropUrl=window.location.pathname+window.location.search;
    try{
        var adv=document.getElementById('advanced-filters');
        dropUrl+=(window.location.search?'&':'?')+'adv='+(adv&&adv.classList.contains('show')?'1':'0');
    }catch(err){}
    form.action=dropUrl;
    try{sessionStorage.setItem('tb-kanban-return-scroll',String(Math.round(window.scrollY||0)));}catch(err){}
    var field=function(name,value){
        var input=document.createElement('input');
        input.type='hidden';input.name=name;input.value=value;
        form.appendChild(input);
    };
    field('csrf',(document.querySelector('input[name="csrf"]')||{}).value||'');
    field('action','move_kanban_task');
    field('id',droppedTaskId);
    field('status_id',column.getAttribute('data-status-id')||'');
    ids.forEach(function(taskId){field('order[]',taskId);});
    document.body.appendChild(form);
    // #293: the same preloader wiring as the mouse fallback above - the
    // touch round-trip is the same full reload and gets the same overlay.
    if(typeof form.requestSubmit==='function'){form.requestSubmit();}
    else{form.submit();}
    };
    if(window.TBKanbanDrop){window.TBKanbanDrop.send(dragged,column,ids,origin,submitFallback);return;}
    submitFallback();
};
var stop=function(submitChange){
    if(pressTimer){clearTimeout(pressTimer);pressTimer=null;}
    if(dragged){
        var column=dragged.parentElement;
        dragged.classList.remove('tb-kanban-dragging');
        // a card put back exactly where it was picked up changes nothing -
        // no form, no reload for a no-op pick
        if(submitChange&&(column!==startColumn||dragged.nextElementSibling!==startNext)&&dragged.isConnected){submit(column);}
        dragged=null;
        swallowClick=Date.now()+400;
    }
    document.querySelectorAll('.tb-kanban-over').forEach(function(c){c.classList.remove('tb-kanban-over');});
    document.documentElement.classList.remove('tb-kanban-noselect');
    activePointer=null;
};
region.addEventListener('pointerdown',function(e){
    // the mouse keeps the native HTML5 drag above; touch and pen get this path
    if(activePointer!==null||e.pointerType==='mouse')return;
    var card=e.target.closest&&e.target.closest('[data-tb-kanban-card]');
    if(!card)return;
    activePointer=e.pointerId;
    startX=e.clientX;startY=e.clientY;
    pressTimer=setTimeout(function(){
        pressTimer=null;
        if(activePointer===null)return;
        dragged=card;
        startColumn=card.parentElement;
        startNext=card.nextElementSibling;
        card.classList.add('tb-kanban-dragging');
        document.documentElement.classList.add('tb-kanban-noselect');
    },PICK_DELAY);
});
region.addEventListener('pointermove',function(e){
    if(e.pointerId!==activePointer)return;
    if(!dragged){
        // the finger is travelling before the pick-up: that is a scroll -
        // give the gesture back to the browser and forget the press
        if(pressTimer&&(Math.abs(e.clientX-startX)>MOVE_SLOP||Math.abs(e.clientY-startY)>MOVE_SLOP)){
            clearTimeout(pressTimer);pressTimer=null;activePointer=null;
        }
        return;
    }
    var column=columnUnder(e.clientX,e.clientY);
    if(column){place(column,e.clientX,e.clientY);}
    document.querySelectorAll('.tb-kanban-over').forEach(function(c){c.classList.remove('tb-kanban-over');});
    if(column){column.classList.add('tb-kanban-over');}
});
region.addEventListener('pointerup',function(e){
    if(e.pointerId!==activePointer)return;
    stop(!!dragged);
});
region.addEventListener('pointercancel',function(e){
    if(e.pointerId!==activePointer)return;
    stop(false);
});
// the browser only honours preventDefault on a non-passive touchmove that was
// registered before the gesture started: while a card is picked up this keeps
// the page from scrolling under the finger, a plain swipe (no pick-up yet)
// passes through untouched
region.addEventListener('touchmove',function(e){if(dragged)e.preventDefault();},{passive:false});
// the finger that just dropped a card sits on a link - swallow the click the
// lift would produce so a move never opens the task page by accident
document.addEventListener('click',function(e){
    if(Date.now()<swallowClick){e.preventDefault();e.stopPropagation();}
},true);
})();
</script><?php endif; ?>
    <?php tb_assignee_pick_assets($pdo); // #297: every kanban card's assignee line is the click-and-select trigger ?>
    <?php render_footer(); exit;
}

// ---- Dependency waterflow chart (#44) ------------------------------------------------------
// A third view of the tasks: every non-archived task as a block whose width
// follows its complexity estimation, arranged in dependency levels - level 0
// holds the tasks nothing in the chart depends on, level N the tasks whose
// prerequisites all sit in earlier levels ("depends on" links; edges to
// archived or filtered-out tasks cannot block). The filter card is the task
// list's own shared component, like on the kanban board.
if ($page==='waterflow') {
    $filters=tb_task_filters_where();
    // Project in focus (#164): the same header badge the task list renders,
    // fed by the same name resolver.
    $projectFilterNames=tb_project_names_by_ids($pdo,$filters['projectIds']);
    $wsql='SELECT t.id,t.title,t.status_id,t.workflow_id,t.complexity,t.parent_id,p.title parent_title,t.project_id,pr.name project_name,s.name status_name,s.color status_color,s.is_done,t.deadline FROM tasks t JOIN statuses s ON s.id=t.status_id LEFT JOIN tasks p ON p.id=t.parent_id LEFT JOIN projects pr ON pr.id=t.project_id WHERE '.implode(' AND ',$filters['where']).' ORDER BY t.id DESC';
    $ws=$pdo->prepare($wsql);$ws->execute($filters['params']);$waterTasks=$ws->fetchAll();
    // Dependency edges between tasks that are both inside the chart: who
    // depends on whom ("depends on" links; "blocks" links are their inverse).
    $waterIds=array_map('intval', array_column($waterTasks,'id'));
    $waterDeps=[];
    if ($waterIds) {
        $ph=tb_in_placeholders(count($waterIds));
        $es=$pdo->prepare("SELECT l.task_id, l.related_task_id FROM task_links l JOIN tasks lf ON lf.id=l.task_id JOIN tasks lt ON lt.id=l.related_task_id WHERE l.link_type='depends_on' AND lf.archived_at IS NULL AND lt.archived_at IS NULL AND l.task_id IN ($ph) AND l.related_task_id IN ($ph)");
        $es->execute(array_merge($waterIds,$waterIds));
        foreach ($es->fetchAll() as $edge) {
            $waterDeps[(int)$edge['task_id']][]=(int)$edge['related_task_id'];
        }
    }
    $waterLevels=tb_waterflow_levels($waterIds,$waterDeps);
    // Group the rows by level and compute the width share of every block.
    $waterRows=[];
    foreach ($waterTasks as $wt) {
        $waterRows[(int)($waterLevels[(int)$wt['id']] ?? 0)][]=$wt;
    }
    ksort($waterRows);
    $maxComplexity=1;
    foreach ($waterTasks as $wt) $maxComplexity=max($maxComplexity,(int)($wt['complexity'] ?? 1));
    $waterTotal=count($waterTasks);
    $ssq=$pdo->prepare('SELECT id,name,query FROM saved_searches WHERE user_id=? ORDER BY name,id');
    $ssq->execute([user()['id']]);
    $savedSearches=$ssq->fetchAll();
    $waterUrl=function(array $override=[]): string {
        $qs=['page'=>'waterflow'];
        // #270: the department and workflow filters ride the chart's links
        // like every other shared filter.
        foreach (['q','assignee','status','parent','project','scheduled','department','workflow'] as $fk) {if (($fv=filter_query_value($fk))!==null) $qs[$fk]=$fv;}
        return '?' . http_build_query(array_merge($qs,$override));
    };
    render_header('Dependency waterflow',$config,$error); ?>
    <div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Dependency waterflow</h1><div class="muted"><?=$waterTotal?> task<?=$waterTotal===1?'':'s'?> flowing through <?=count($waterRows)?> level<?=count($waterRows)===1?'':'s'?> · widest block = the largest complexity in view (<?=$maxComplexity?>)</div><?php if($projectFilterNames): ?><div class="mt-1"><span class="badge text-bg-info">Project<?=count($projectFilterNames)===1?'':'s'?>: <?=h(implode(', ',$projectFilterNames))?></span> <a class="small" href="<?=h($waterUrl(['project'=>null]))?>">Show all tasks</a></div><?php endif; ?></div><div class="d-flex gap-2"><a class="btn btn-outline-secondary" href="?page=tasks">Task list</a><a class="btn btn-primary" href="?page=new">+ New task</a></div></div>
    <?php tb_render_task_filter_card(['page'=>'waterflow','users'=>$users,'statuses'=>$statuses,'parents'=>$parents,'projectOptions'=>$projectOptions,'savedSearches'=>$savedSearches,'fAssignees'=>$filters['fAssignees'],'fCreators'=>$filters['fCreators'],'fStatuses'=>$filters['fStatuses'],'fParents'=>$filters['fParents'],'fProjects'=>$filters['fProjects'],'fDepartments'=>$filters['fDepartments'],'fWorkflows'=>$filters['fWorkflows'],'departmentOptions'=>all_departments($pdo),'workflowOptions'=>workflow_options_with_departments($pdo),'scopeMap'=>tb_status_scope_map($pdo),'returnUrl'=>$waterUrl()]); ?>
<div id="tb-list-region" data-tb-refresh="<?=intdiv(tb_poll_ms(), 1000)?>" data-tb-rendered-at="<?=tb_region_render_stamp()?>"><?php if(!$waterRows): ?><div class="card p-4 text-center muted">No tasks match the current filters.</div><?php endif; ?>
    <div class="card p-3 mb-2"><?php foreach($waterRows as $level=>$rows): ?><div class="border-bottom py-2" data-level="<?=$level?>"><div class="d-flex align-items-center gap-2 mb-2"><span class="badge text-bg-secondary">Level <?=$level?></span><span class="small muted"><?=count($rows)?> task<?=count($rows)===1?'':'s'?></span></div><div class="d-flex flex-wrap gap-2"><?php foreach($rows as $wt): $w=max(10,(int)round(((int)($wt['complexity'] ?? 1))/$maxComplexity*100)); ?><div class="border rounded p-2 waterflow-task<?=tb_task_overdue(isset($wt['deadline']) ? (string)$wt['deadline'] : null, $wt['is_done'] ?? null)?' border-danger':''?>" style="width:<?=$w?>%;min-width:14rem"><div class="d-flex justify-content-between align-items-center gap-2"><a class="fw-semibold text-decoration-none" href="?page=task&id=<?=$wt['id']?>">#<?=$wt['id']?> · <?=h($wt['title'])?></a><span class="badge text-bg-secondary" title="Complexity">&times;<?=h((string)max(1,min(1000,(int)($wt['complexity'] ?? 1))))?></span></div><div class="small muted mt-1"><?=tb_status_click_select($pdo,$wt,tb_status_badge((string)$wt['status_name'], $wt['status_color'] ?? null, $pdo))?><?php if(!empty($wt['deadline'])): // #281: the block shows the deadline like the list column does, the red alarm badge when the task is overdue. ?> · <?=tb_deadline_cell(isset($wt['deadline']) ? (string)$wt['deadline'] : null, tb_task_overdue(isset($wt['deadline']) ? (string)$wt['deadline'] : null, $wt['is_done'] ?? null))?><?php endif; ?><?php if($wt['project_id']): ?> · <a href="?page=project&id=<?=$wt['project_id']?>"><?=h($wt['project_name'])?></a><?php endif; if($wt['parent_id']): ?> · parent <a href="?page=task&id=<?=$wt['parent_id']?>">#<?=$wt['parent_id']?></a><?php endif; ?></div></div><?php endforeach; ?></div></div><?php endforeach; ?></div></div>
    <p class="small muted">Every block's width follows the task's complexity estimation (set on the task form, default 1) relative to the widest task in view. Tasks flow from level 0 downwards: a task sits on the first level where all its &quot;Depends on&quot; prerequisites are already placed; dependencies on archived or filtered-out tasks do not block. Tasks in a dependency cycle are parked below the flow.</p>
    <?php tb_render_list_refresh_script(); ?>
    <?php render_footer(); exit;
}

// ---- Task list (on the CRUD engine since #57) -------------------------------
// The task list, rebuilt on the shared CRUD list engine (src/crud.php): the
// count/page/fetch query, the URL builder, the sortable table skeleton, the
// pagination window and the bulk-select wiring come from the abstraction;
// the task-specific parts (the filter WHERE, the assignee map, the row
// cells, the per-row archive forms) stay here as small closures. The admin's
// step 4 parity proof is tests/E2E/CrudAbstractionTest.php: it pinned this
// page feature by feature against the old task list contract (the rendered
// v1 and v2 lists were pinned byte-equal before the links switched). This
// block stays the fall-through end of the page router, so ?page=tasks (and
// any unknown page, as before) renders the task list - the canonical name
// the links point at.
$listPage = 'tasks';
// #40: the board hands out ?page=tasks&task=NN shaped URLs (post-sign-in deep
// links, saved-search returns), and the list ignored the task=NN part - the
// visitor landed on the list and had to find the ticket by hand while the
// canonical ?page=task&id=NN shape worked. Guard first: a known id redirects
// to its canonical detail URL; an unknown, archived-out-of-list or junk id is
// not an error - it falls back to the plain list this block already renders.
if ($page === 'tasks' && isset($_GET['task'])) {
    $tbDeepTaskId = (int)$_GET['task'];
    if ($tbDeepTaskId > 0) {
        $tbDeepTask = $pdo->prepare('SELECT id FROM tasks WHERE id=?');
        $tbDeepTask->execute([$tbDeepTaskId]);
        if ($tbDeepTask->fetchColumn() !== false) {
            redirect('?page=task&id=' . $tbDeepTaskId);
        }
    }
}
// #205: the fall-through render under a non-canonical page name (?page=board
// in the report, a non-admin's ?page=admin, any unknown name) mirrors the
// task list's stored selection: the render replays the 'tasks' view the
// canonical page would replay, so the count the alias advertises and the
// pages its own pagination links reach describe the same set. Before, the
// alias rendered the plain list while its ?page=tasks&p=2 link - a bare
// request, the p key never enters the stored view - replayed the stored
// view and could answer "No tasks found" under a 22-task count. The mirror
// never writes (no capture, no clear): only the canonical names own the
// memory, the #40 deep-link redirect above still runs first, and the record
// bound views never reach this line (their own blocks render and exit).
tb_list_view_mirror_boot($page, $pdo);
$filters=tb_task_filters_where();
    $where=$filters['where'];$params=$filters['params'];
    $fAssignees=$filters['fAssignees'];$fStatuses=$filters['fStatuses'];$fParents=$filters['fParents'];$fProjects=$filters['fProjects'];
    $projectIds=$filters['projectIds'];
    $sortColumns=[
        'id'=>'t.id {dir}',
        'title'=>'t.title {dir}',
        'status'=>'s.sort_order {dir}, s.name {dir}',
        'assignees'=>'(SELECT MIN(a2u.display_name) FROM task_assignees a2 JOIN users a2u ON a2u.id=a2.user_id WHERE a2.task_id=t.id) {dir}',
        'parent'=>'t.parent_id {dir}',
        'project'=>'pr.name {dir}',
        'schedule'=>'t.schedule_period {dir}',
        'deadline'=>'t.deadline {dir}',
        'priority'=>'t.priority {dir}',
        'updated'=>'t.updated_at {dir}',
    ];
    $list=tb_crud_list([
        'pdo'=>$pdo,
        'table'=>'tasks t JOIN statuses s ON s.id=t.status_id LEFT JOIN tasks p ON p.id=t.parent_id LEFT JOIN projects pr ON pr.id=t.project_id',
        'select'=>'t.id,t.title,t.updated_at,t.created_by,t.parent_id,p.title parent_title,t.status_id,t.workflow_id,s.name status_name,s.color status_color,s.is_done,t.priority,t.deadline,t.ticket_type,t.project_id,pr.name project_name,t.schedule_period',
        'where'=>$where,
        'params'=>$params,
        'sortColumns'=>$sortColumns,
        'defaultSort'=>'updated',
        'defaultDir'=>'desc',
        'orderBySuffix'=>'t.id {dir}',
    ]);
    $tasks=$list['rows'];$sort=$list['sort'];$totalTasks=$list['total'];$totalPages=$list['pages'];$taskPage=$list['page'];
    $taskAssignees=task_assignees_by_task($pdo, array_column($tasks,'id'));
    // #270: the department and workflow keys ride the pagination and sort
    // links like every other filter, or paging away would drop them.
    // #99 T10: mine rides the same list - the My tasks view pages and sorts
    // within its own narrowing.
    $listUrl=tb_crud_url_builder($listPage,['q','assignee','status','parent','project','scheduled','mine','department','workflow','sort','dir']);
    // Header badge for the project filter (#164): the shared name resolver
    // feeds the same badge the kanban board and the waterflow chart render.
    $projectFilterNames=tb_project_names_by_ids($pdo,$projectIds);
    // Saved searches (#29): the signed-in user's own stored list-view search
    // links, shown in the dropdown under the filter form.
    $ssq=$pdo->prepare('SELECT id,name,query FROM saved_searches WHERE user_id=? ORDER BY name,id');
    $ssq->execute([user()['id']]);
    $savedSearches=$ssq->fetchAll();
    $taskColumns=[
        ['header'=>'<th class="ps-3" style="width:36px"><input type="checkbox" class="form-check-input" id="check-all" aria-label="Select all tasks on this page"></th>','cell'=>fn(array $t): string => '<td class="ps-3"><input type="checkbox" class="form-check-input row-check" name="task_ids[]" value="'.$t['id'].'" aria-label="Select task #'.$t['id'].'"></td>'],
        ['label'=>'Task','sortKey'=>'id','sort'=>$sort,'url'=>$listUrl,'cell'=>fn(array $t): string => '<td><a class="fw-semibold text-decoration-none" href="?page=task&id='.$t['id'].'">#'.$t['id'].' · '.h($t['title']).'</a>'.tb_ticket_type_badge($t['ticket_type'] ?? null, (string)$t['title'], true).'</td>'],
        ['label'=>'Status','sortKey'=>'status','sort'=>$sort,'url'=>$listUrl,'cell'=>fn(array $t): string => '<td>'.tb_status_click_select($pdo,$t,tb_status_badge((string)$t['status_name'], $t['status_color'] ?? null, $pdo)).'</td>'],
        ['label'=>'Assignees','sortKey'=>'assignees','sort'=>$sort,'url'=>$listUrl,'cell'=>function(array $t) use ($taskAssignees): string {
            // #297: the cell's assignee label is the click-and-select trigger;
            // an empty roster keeps the cell's historical em dash.
            return '<td>'.tb_assignee_pick_trigger((int)$t['id'], $taskAssignees[(int)$t['id']]??[], '—').'</td>';
        }],
        ['label'=>'Parent','sortKey'=>'parent','sort'=>$sort,'url'=>$listUrl,'cell'=>fn(array $t): string => '<td>'.($t['parent_id'] ? '<a class="text-decoration-none" href="?page=task&id='.$t['parent_id'].'">#'.$t['parent_id'].(($t['parent_title']??'')!==''&&$t['parent_title']!==null?' · '.h($t['parent_title']):'').'</a>' : '<span class="muted">—</span>').'</td>'],
        ['label'=>'Project','sortKey'=>'project','sort'=>$sort,'url'=>$listUrl,'cell'=>fn(array $t): string => '<td>'.($t['project_id'] ? '<a class="text-decoration-none" href="?page=project&id='.$t['project_id'].'">#'.$t['project_id'].' · '.h($t['project_name']).'</a>' : '<span class="muted">—</span>').'</td>'],
        // Scheduled + its period on the list (#251): the same info-badge the
        // task page shows for an auto-reopen schedule, the em dash of the
        // Parent/Project cells for an unscheduled task.
        ['label'=>'Schedule','sortKey'=>'schedule','sort'=>$sort,'url'=>$listUrl,'cell'=>function(array $t): string {
            $period=(string)($t['schedule_period'] ?? '');
            return '<td>'.($period !== '' ? '<span class="badge text-bg-info" title="Auto-reopen schedule">'.h(schedule_periods()[$period] ?? $period).'</span>' : '<span class="muted">—</span>').'</td>';
        }],
        // Deadline (#281): the stored date in a plain badge, the red alarm
        // badge when the task is overdue; the em dash of the other empty
        // cells otherwise. Sortable like every other column.
        ['label'=>'Deadline','sortKey'=>'deadline','sort'=>$sort,'url'=>$listUrl,'cell'=>fn(array $t): string => '<td>'.tb_deadline_cell(isset($t['deadline']) ? (string)$t['deadline'] : null, tb_task_overdue(isset($t['deadline']) ? (string)$t['deadline'] : null, $t['is_done'] ?? null)).'</td>'],
        ['label'=>'Priority','sortKey'=>'priority','sort'=>$sort,'url'=>$listUrl,'cell'=>fn(array $t): string => '<td><span class="badge text-bg-secondary" title="Priority">&times;'.h((string)max(1,min(1000,(int)($t['priority'] ?? 1)))).'</span></td>'],
        ['label'=>'Updated','sortKey'=>'updated','sort'=>$sort,'url'=>$listUrl,'cell'=>fn(array $t): string => '<td class="small muted">'.h(tb_ago($t['updated_at'])).'</td>'],
        ['label'=>'Actions','cell'=>function(array $t): string {
            $canArchive=is_admin()||(int)$t['created_by']===(int)user()['id'];
            return '<td class="text-nowrap"><a class="btn btn-sm btn-outline-secondary" href="?page=edit&id='.$t['id'].'">Edit</a>'.($canArchive ? ' <button type="submit" class="btn btn-sm btn-outline-danger" form="archive-'.$t['id'].'">Archive</button>' : '').'</td>';
        }],
    ];
    // The bulk controls live right of the pagination window in the shared
    // footer (tb_crud_pagination takes them as its trailing content).
    // #129 item 2: the stage selects join the Project select - Department
    // scope, Workflow, Status - and the button reads "Move to Status": the
    // selected tasks are emplaced in the picked Department/Workflow/Status/
    // Project in one POST. The trio carries the shared data-tb-scope
    // attributes, so the scope chain script the filter card already renders
    // wires the narrowing (department -> workflow -> status) with no new
    // client code; the server-side sweep validates the (workflow, status)
    // pair per task and names the tasks the target stage does not fit.
    $tbBulkScopeMap = tb_status_scope_map($pdo);
    $tbBulkWfByStatus = $tbBulkScopeMap['wf'];
    // #186: the bulk move's status select is a status-move surface - the
    // statuses of WIP-hidden workflows leave the list for a non-admin
    // non-manager (AC1); no own-pair carve-out here (a bulk move is a real
    // move, the server refuses a crafted WIP target whole).
    $tbBulkStatuses = tb_wip_filter_status_options($pdo, all_statuses($pdo));
    ob_start(); ?>
<div class="d-flex align-items-center gap-2 flex-wrap ms-auto"><select class="form-select" name="bulk_department_id" id="bulk-move-dept" data-tb-scope="department" aria-label="Department scope for the bulk move"><option value="">All departments</option><?php foreach(task_form_departments($pdo) as $tbBd): ?><option value="<?=$tbBd['id']?>"><?=h((string)$tbBd['name'])?></option><?php endforeach; ?></select><select class="form-select" name="bulk_workflow_id" id="bulk-move-workflow" data-tb-scope="workflow" aria-label="Target workflow for the selected tasks"><option value="">Choose workflow&hellip;</option><?php foreach(workflow_options_with_departments($pdo) as $tbBw): ?><option value="<?=$tbBw['id']?>"<?=tb_workflow_dept_attr($tbBulkScopeMap,(int)$tbBw['id'])?>><?=h((string)$tbBw['name'])?></option><?php endforeach; ?></select><select class="form-select" name="bulk_status_id" id="bulk-move-status" data-tb-scope="status" aria-label="Target status for the selected tasks"><option value="">Choose status&hellip;</option><?php foreach($tbBulkStatuses as $tbBs): ?><option value="<?=$tbBs['id']?>" data-wf="<?=h(implode(' ', array_map('strval', $tbBulkWfByStatus[(int)$tbBs['id']] ?? [])))?>"><?=h((string)$tbBs['name'])?></option><?php endforeach; ?></select><select class="form-select" name="project_id" id="bulk-move-project" aria-label="Target project for the selected tasks"><option value="">Choose project&hellip;</option><?php foreach($projectOptions as $po): ?><option value="<?=$po['id']?>">#<?=$po['id']?> &middot; <?=h($po['name'])?></option><?php endforeach; ?></select><button type="submit" class="btn btn-outline-primary" name="action" value="bulk_move_tasks" id="bulk-move-btn" disabled data-confirm="Move all selected tasks to the chosen department/workflow/status/project?">Move to Status</button><button type="submit" class="btn btn-outline-danger" name="action" value="bulk_archive_tasks" id="bulk-delete-btn" disabled data-confirm="Archive all selected tasks? They can be restored from the archive.">Archive selected (<span id="bulk-count">0</span>)</button></div>
    <?php $bulkControls=trim(ob_get_clean());
    render_header('Tasks',$config,$error); ?>
<div class="d-flex justify-content-between align-items-center mb-3 tb-page-head"><div><h1 class="h3 mb-0">Tasks</h1><div class="muted"><?=$totalTasks?> task<?=$totalTasks===1?'':'s'?></div><?php if($projectFilterNames): ?><div class="mt-1"><span class="badge text-bg-info">Project<?=count($projectFilterNames)===1?'':'s'?>: <?=h(implode(', ',$projectFilterNames))?></span> <a class="small" href="<?=h($listUrl(['project'=>null]))?>">Show all tasks</a></div><?php endif; ?></div><div class="d-flex gap-2"><a class="btn btn-outline-secondary" href="?page=archive">Archive</a><a class="btn btn-primary" href="?page=new">+ New task</a></div></div>
    <?php tb_render_task_filter_card(['page'=>$listPage,'users'=>$users,'statuses'=>$statuses,'parents'=>$parents,'projectOptions'=>$projectOptions,'savedSearches'=>$savedSearches,'fAssignees'=>$fAssignees,'fCreators'=>$filters['fCreators'],'fStatuses'=>$fStatuses,'fParents'=>$fParents,'fProjects'=>$fProjects,'fDepartments'=>$filters['fDepartments'],'fWorkflows'=>$filters['fWorkflows'],'departmentOptions'=>all_departments($pdo),'workflowOptions'=>workflow_options_with_departments($pdo),'scopeMap'=>tb_status_scope_map($pdo),'returnUrl'=>$listUrl()]); ?>
<form method="post" id="bulk-form" onsubmit="return confirm((event.submitter&&event.submitter.dataset.confirm)||'Apply this bulk action to all selected tasks?')"><?=csrf_field()?><input type="hidden" name="return" value="<?=h($listUrl(['p'=>$taskPage]))?>"><?php foreach (['q','assignee','status','parent','project','scheduled','department','workflow','sort','dir'] as $fk): foreach (filter_values($fk) as $fv): ?><input type="hidden" name="<?=$fk?>[]" value="<?=h($fv)?>"><?php endforeach; endforeach; if ($filters['fMine']): /* #99 T10: the My tasks narrowing rides the bulk return as its scalar self - the array shapes this loop renders are the multi-value keys' contract, and mine reads only the exact scalar. */ ?><input type="hidden" name="mine" value="1"><?php endif; ?>
<div id="tb-list-region" data-tb-refresh="<?=intdiv(tb_poll_ms(), 1000)?>" data-tb-rendered-at="<?=tb_region_render_stamp()?>"><div class="card"><?=tb_crud_table(['columns'=>$taskColumns,'rows'=>$tasks,'emptyText'=>'No tasks found.','emptyColspan'=>11,'rowAttrs'=>fn(array $t): string => tb_task_overdue(isset($t['deadline']) ? (string)$t['deadline'] : null, $t['is_done'] ?? null) ? 'class="table-danger"' : ''])?></div>
<?=tb_crud_pagination(['ariaLabel'=>'Task list pages','page'=>$taskPage,'pages'=>$totalPages,'url'=>$listUrl,'trailing'=>$bulkControls])?></div>
</form>
<?php foreach($tasks as $t): if(is_admin()||(int)$t['created_by']===(int)user()['id']): ?><form method="post" id="archive-<?=$t['id']?>" class="d-none" onsubmit="return confirm('Archive task #<?=$t['id']?>? It can be restored from the archive.')"><?=csrf_field()?><input type="hidden" name="action" value="archive_task"><input type="hidden" name="id" value="<?=$t['id']?>"><input type="hidden" name="return" value="<?=h($listUrl(['p'=>$taskPage]))?>"></form><?php endif; endforeach; ?>
<?=tb_crud_bulk_select_script(['selectAllId'=>'check-all','rowClass'=>'row-check','bulkButtonId'=>'bulk-delete-btn','countId'=>'bulk-count','moveButtonId'=>'bulk-move-btn','moveSelectId'=>'bulk-move-project'])?>
<?php tb_render_list_refresh_script(); ?>
<?php tb_assignee_pick_assets($pdo); // #297: the Assignees cell is the click-and-select trigger ?>
<?php render_footer(); exit;
