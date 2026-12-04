<?php
declare(strict_types=1);

/**
 * Task #245 - the standalone first-run installer.
 *
 * The installer turns the documented manual install (upload the repository,
 * create config.php by hand, import schema.sql in phpMyAdmin, come back for
 * `?page=install`) into a guided first-run process that mirrors the Software
 * updates page (#245's own brief):
 *
 *   1. Source step - ask where the application comes from: a Git branch, tag
 *      or commit on GitHub (the same trees a subversion checkout of the
 *      repository would export, served through the GitHub archive endpoint
 *      because the SVN bridge was retired), the latest GitHub release, or an
 *      uploaded ZIP. The chosen archive is validated and installed with the
 *      updater's own two-phase engine.
 *   2. Setup step - ask for the database credentials and the first
 *      administrator, import schema.sql on an empty database, write
 *      config.php, create the administrator.
 *   3. Done - the installer disables itself: while the board holds at least
 *      one account every request answers 404, exactly like the in-app
 *      `?page=install` guard. Every failure renders the error details and
 *      re-renders the step's form so the process restarts from where it
 *      failed.
 *
 * The update machinery is reused, not duplicated (#245, DRY): tb_update_source
 * (GitHub-only source resolution, no arbitrary URLs), tb_update_archive_files
 * (traversal, symlink, size and required-file validation) and tb_update_install
 * (two-phase allowlist install with backup and rollback) live in updater.php,
 * which is definitions-only when included with the boot constant defined - the
 * same contract the unit tests already rely on. The installer therefore ships
 * exactly the file set an update ships (the archive's own allowlist decides),
 * and config.php - written by THIS file, never by the archive engine - stays
 * protected by the same TASK_BOARD_PACK_FORBIDDEN_PATHS rule.
 *
 * The installer also carries the version.json record the same way the
 * Software updates page does (#11): the updater's fail-fast rule refuses to
 * install an archive that lacks version.json when the installation does not
 * have one either, and the repository trees the source step installs (a git
 * branch, tag or commit, the release zip, a plain source zip) never carry
 * the instance-local file - so every fresh install refused with "the result
 * could not boot (nothing was written)" before the injection existed. An
 * archive that carries its own version.json still wins, unchanged.
 *
 * The installer is deliberately self-contained: it must run on a web root that
 * holds nothing but this file (plus updater.php for the shared engine), before
 * config.php, src/ or the schema exist. It loads no src/helpers.php and no
 * index.php; the few render helpers it needs are defined below.
 */

if (!defined('TASK_BOARD_BOOTSTRAPPED')) {
    define('TASK_BOARD_BOOTSTRAPPED', true);
}
// updater.php exits with 404 without the boot constant; with it defined the
// file only declares functions and constants (its page render lives inside
// task_board_update_page() and is never called from here).
require_once __DIR__ . '/updater.php';

const TASK_BOARD_INSTALL_ZIP_MAX_BYTES = 20 * 1024 * 1024; // same archive limit as the GitHub update install

// ---- small render/session helpers (standalone - helpers.php is not loaded) ------------------

function tb_install_h(?string $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** UTF-8 aware character count without a hard mbstring dependency (#245). */
function tb_install_char_length(string $value): int {
    if (function_exists('mb_strlen')) return (int)mb_strlen($value);
    $count = preg_match_all('/./us', $value);
    return $count === false ? strlen($value) : $count;
}

/** The hardened session start, mirroring index.php's own cookie parameters. */
function tb_install_session(): void {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strcasecmp((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''), 'https') === 0;
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
    if (empty($_SESSION['tb_install_csrf'])) $_SESSION['tb_install_csrf'] = bin2hex(random_bytes(32));
}

function tb_install_csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . tb_install_h($_SESSION['tb_install_csrf'] ?? '') . '">';
}

/** Every installer POST carries the session token; anything else is rejected like the app rejects it. */
function tb_install_verify_csrf(): void {
    if (!hash_equals($_SESSION['tb_install_csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Invalid CSRF token.');
    }
}

/**
 * Renders one standalone installer page and exits. The markup uses the same
 * Bootstrap CDN build and the same security headers the application sends,
 * so the first-run experience looks like the board it installs.
 */
function tb_install_page(string $title, string $body, int $status = 200): never {
    http_response_code($status);
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; img-src 'self' data:; font-src 'self' https://cdn.jsdelivr.net; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
    header('Cache-Control: no-store, max-age=0');
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?=tb_install_h($title)?> - Task Board installer</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-body-tertiary">
<div class="container py-4 py-md-5">
<div class="row justify-content-center"><div class="col-md-9 col-lg-7 col-xl-6">
<h1 class="h3 mb-1">Task Board installer</h1>
<p class="text-muted small">First-run installation. This installer disables itself once the board is installed; the Software updates page takes over from there.</p>
<?=$body?>
</div></div>
</div>
</body>
</html><?php
    exit;
}

/** Renders the failure state the brief asks for: the error details and the way back. */
function tb_install_error_page(string $message, string $title = 'Installation error'): never {
    $body = '<div class="card p-4 mb-3 border-danger-subtle"><h2 class="h5 text-danger-emphasis">' . tb_install_h($title) . '</h2>'
        . '<p class="mb-2">' . tb_install_h($message) . '</p>'
        . '<p class="small text-muted mb-0">Nothing is lost: fix the cause and restart the install process - the installer re-runs the step and keeps what already succeeded.</p></div>'
        . '<a class="btn btn-outline-secondary" href="install.php">Restart the install process</a>';
    tb_install_page($title, $body, 500);
}

// ---- installation steps ---------------------------------------------------------------------

/**
 * The MySQL connection. The DSN is built from the submitted credentials; the
 * literal matches index.php's own boot DSN so the SQLite test deployment can
 * patch this file with the same mechanical replacement it applies there.
 */
function tb_install_connect(string $host, string $name, string $user, string $pass): PDO {
    return new PDO(
        "mysql:host={$host};dbname={$name};charset=utf8mb4",
        $user,
        $pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
}

/**
 * Where the installation stands. Only three facts decide the step:
 * config.php missing -> the source step (a web root can be just this file);
 * config.php present but the database holds no users -> the setup step
 * (schema import happens inside it); one account or more -> installed, and
 * the installer disables itself.
 *
 * @return array{step: string, config: ?array<string,mixed>}
 */
function tb_install_detect_state(string $root, ?PDO $pdo): array {
    $configFile = $root . '/config.php';
    if (!is_file($configFile)) return ['step' => 'source', 'config' => null];
    $config = require $configFile;
    if (!is_array($config)) return ['step' => 'config', 'config' => null];
    if ($pdo === null) return ['step' => 'config', 'config' => $config]; // connection failed: ask for credentials again
    try {
        $count = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    } catch (Throwable) {
        return ['step' => 'config', 'config' => $config]; // schema missing or partial: the setup step imports it
    }
    if ($count > 0) return ['step' => 'disabled', 'config' => null];
    return ['step' => 'config', 'config' => $config];
}

/**
 * Splits schema.sql into statements with the repo's own rule (the migration
 * engine and Schema::mysqlStatements use it): a statement ends at a
 * semicolon that closes the line.
 *
 * @return string[]
 */
function tb_install_schema_statements(string $schemaSql): array {
    $parts = preg_split('/;\s*(?:\r?\n|$)/', $schemaSql) ?: [];
    return array_values(array_filter(array_map('trim', $parts), fn(string $part): bool => $part !== ''));
}

/** True when the connection points at an empty database (no users table yet). */
function tb_install_users_table_missing(PDO $pdo): bool {
    try {
        $pdo->query('SELECT COUNT(*) FROM users');
        return false;
    } catch (Throwable) {
        return true;
    }
}

/** Imports schema.sql on the current connection. Returns the statement count. */
function tb_install_import_schema(PDO $pdo, string $schemaSql): int {
    $statements = tb_install_schema_statements($schemaSql);
    if ($statements === []) throw new RuntimeException('schema.sql contained no statements.');
    foreach ($statements as $statement) $pdo->exec($statement);
    return count($statements);
}

/** Creates the first administrator with the exact columns and rules the app's own installer uses. */
function tb_install_create_admin(PDO $pdo, string $username, string $displayName, string $password): void {
    $statement = $pdo->prepare("INSERT INTO users(username,password_hash,display_name,role,created_at) VALUES(?,?,?,'admin',?)");
    $statement->execute([$username, password_hash($password, PASSWORD_DEFAULT), $displayName, time()]);
}

/** Writes config.php atomically (tempnam + rename) with the same keys config.example.php ships. */
function tb_install_write_config(string $root, array $config): void {
    $target = $root . '/config.php';
    $source = "<?php\n// Written by install.php (#245). Edit by hand only when the board is not running.\nreturn " . var_export($config, true) . ";\n";
    $tmp = tempnam($root, '.tb-install-');
    if ($tmp === false || file_put_contents($tmp, $source, LOCK_EX) === false) {
        throw new RuntimeException('Could not write config.php into the application directory. Check the write permission for the web root and restart the install process.');
    }
    @chmod($tmp, 0640);
    if (!@rename($tmp, $target)) {
        @unlink($tmp);
        throw new RuntimeException('Could not put config.php in place. Check the write permission for the application directory and restart the install process.');
    }
}

/**
 * Resolves the requested source into [label, archive bytes, version]. GitHub
 * refs go through the updater's own resolution (HTTPS, api.github.com /
 * codeload.github.com only); an uploaded ZIP arrives as-is and is validated
 * by the archive reader one step later. "version" carries the provenance the
 * version.json record is built from (#11): the pinned ref and commit for a
 * GitHub source, null for an uploaded ZIP (the record then says "zip" and
 * honestly leaves ref/sha empty - no pin is known for a hand-picked file).
 *
 * @return array{label: string, data: string, version: ?array{source: string, ref: string, sha: string}}
 */
function tb_install_resolve_source(string $type, string $ref, string $zipData = ''): array {
    if ($type === 'zip') {
        if ($zipData === '') throw new RuntimeException('The uploaded ZIP did not arrive. Choose a ZIP file and try again.');
        if (strlen($zipData) > TASK_BOARD_INSTALL_ZIP_MAX_BYTES) throw new RuntimeException('The uploaded ZIP exceeds the 20 MB safety limit.');
        return ['label' => 'Uploaded ZIP (' . number_format(strlen($zipData)) . ' bytes)', 'data' => $zipData, 'version' => null];
    }
    if ($type === 'release') {
        $source = tb_update_source('release', '');
        return ['label' => $source['label'], 'data' => tb_update_http_get($source['url'], TASK_BOARD_INSTALL_ZIP_MAX_BYTES), 'version' => ['source' => 'release', 'ref' => (string)$source['ref'], 'sha' => (string)$source['sha']]];
    }
    if ($type !== 'github') throw new RuntimeException('Choose an installation source.');
    $ref = trim($ref);
    if ($ref === '') throw new RuntimeException('Enter the branch, tag or commit to install.');
    // A full commit SHA is pinned as-is (the updater's pinned-source rule);
    // anything else resolves through the GitHub API and installs the exact
    // commit the name points at right now.
    $source = preg_match('/^[a-f0-9]{40}$/i', $ref)
        ? tb_update_pinned_source('branch', $ref)
        : tb_update_source('branch', $ref);
    return ['label' => $source['label'], 'data' => tb_update_http_get($source['url'], TASK_BOARD_INSTALL_ZIP_MAX_BYTES), 'version' => ['source' => 'github', 'ref' => (string)$source['ref'], 'sha' => (string)$source['sha']]];
}

/**
 * The version.json record a fresh install writes (#11), or null when the
 * archive already carries one and it must survive untouched. Mirrors the
 * Software updates page's install_update injection (same JSON shape: source,
 * ref, sha, installed_at) so both entry points produce the same file.
 *
 * @param array<string,string> $files the archive files about to be installed
 */
function tb_install_version_record(?array $version, array $files): ?string {
    if (isset($files['version.json'])) return null; // the archive's own record wins
    return json_encode([
        'source' => (string)($version['source'] ?? 'zip'),
        'ref' => (string)($version['ref'] ?? ''),
        'sha' => (string)($version['sha'] ?? ''),
        'installed_at' => gmdate('c'),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}

/**
 * Installs the application files from resolved archive bytes through the
 * updater's engine, injecting the version.json record first (#11): without
 * it the fail-fast rule refuses every repository-shaped archive (no
 * version.json inside, none on the fresh installation) and step 1 can never
 * succeed. $appDir defaults to this deployment and is a test seam only.
 *
 * @param array{source: string, ref: string, sha: string}|null $version
 */
function tb_install_files(string $archiveData, ?array $version = null, ?string $appDir = null): string {
    $files = tb_update_archive_files($archiveData);
    $record = tb_install_version_record($version, $files);
    if ($record !== null) $files['version.json'] = $record;
    tb_update_install($files, $appDir ?? __DIR__);
    return implode(', ', array_keys($files));
}

// ---- the state machine ----------------------------------------------------------------------

/**
 * The whole installer flow: detect the state, run the matching POST action,
 * render the matching step. Every Throwable from an action becomes the error
 * page with the details and the restart link; every form error re-renders
 * the step with the details inline, so the process restarts from where it
 * failed without losing what already succeeded.
 */
function tb_install_run(): void {
    // Disable the installer the moment the board holds an account - protect
    // GET and POST alike, exactly like the in-app ?page=install guard. A
    // failed connection cannot disable the installer (config.php exists but
    // the database may be empty), so the check runs on a real connection.
    $configFile = __DIR__ . '/config.php';
    $pdo = null;
    $config = null;
    if (is_file($configFile)) {
        $loaded = require $configFile;
        if (is_array($loaded)) {
            $config = $loaded;
            try {
                $pdo = tb_install_connect((string)($config['db_host'] ?? ''), (string)($config['db_name'] ?? ''), (string)($config['db_user'] ?? ''), (string)($config['db_pass'] ?? ''));
            } catch (Throwable) {
                $pdo = null; // the setup step below re-asks for the credentials with the error shown
            }
        }
        try {
            if ($pdo !== null && (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) {
                http_response_code(404);
                exit('Not found.');
            }
        } catch (Throwable) {
            // schema missing/partial: keep going, the setup step imports it
        }
    }

    $action = (string)($_POST['action'] ?? '');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        tb_install_verify_csrf();
        if ($action === 'install_source') {
            tb_install_run_source_step();
        }
        if ($action === 'install_finish') {
            tb_install_run_finish_step();
        }
        tb_install_error_page('Unknown installer action.');
    }

    // GET: render the current step.
    if (is_file($configFile)) {
        tb_install_render_finish_step($config, null, $pdo);
    }
    if (!empty($_SESSION['tb_install_files_done'])) {
        // The files are in place (this or a previous request); go on to setup.
        tb_install_render_finish_step(null, (string)$_SESSION['tb_install_files_done'], null);
    }
    tb_install_render_source_step();
}

/** Source step POST: resolve, validate and install the application files, then move to setup. */
function tb_install_run_source_step(): void {
    try {
        $resolved = tb_install_resolve_source(
            (string)($_POST['source_type'] ?? ''),
            (string)($_POST['source_ref'] ?? ''),
            tb_install_uploaded_zip()
        );
        $written = tb_install_files($resolved['data'], $resolved['version'] ?? null);
        $_SESSION['tb_install_files_done'] = $resolved['label'];
        $_SESSION['tb_install_files_written'] = $written;
        $_SESSION['tb_install_flash'] = 'Installed ' . $resolved['label'] . ' - the application files are in place. Now finish the setup.';
    } catch (Throwable $e) {
        tb_install_render_source_step($e->getMessage());
    }
    // Post/redirect/get: the next GET renders the setup step from the session markers.
    header('Location: install.php');
    exit;
}

/** Reads the uploaded ZIP from the source step, if any. */
function tb_install_uploaded_zip(): string {
    $file = $_FILES['source_zip'] ?? null;
    if (!is_array($file)) return '';
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return '';
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
        throw new RuntimeException('The ZIP upload failed (PHP upload error ' . (string)($file['error'] ?? '?') . '). Choose the file again and restart the install process.');
    }
    return (string)file_get_contents((string)$file['tmp_name']);
}

/** Setup step POST: connect, import the schema when needed, write config.php, create the administrator. */
function tb_install_run_finish_step(): void {
    $host = trim((string)($_POST['db_host'] ?? ''));
    $name = trim((string)($_POST['db_name'] ?? ''));
    $user = trim((string)($_POST['db_user'] ?? ''));
    $pass = (string)($_POST['db_pass'] ?? '');
    $adminUser = trim((string)($_POST['admin_username'] ?? ''));
    $adminDisplay = trim((string)($_POST['admin_display_name'] ?? ''));
    $adminPass = (string)($_POST['admin_password'] ?? '');

    // The form error path re-renders the step with the details; config.php is
    // only written once the connection succeeded, so a wrong credential can
    // never take a working configuration down.
    $fail = fn(string $message) => tb_install_render_finish_step(
        is_file(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : null,
        $_SESSION['tb_install_files_done'] ?? null,
        null,
        $message,
        ['db_host' => $host, 'db_name' => $name, 'db_user' => $user]
    );

    if ($host === '' || $name === '' || $user === '') $fail('Enter the database host, database name and database user.');
    if ($adminUser === '' || $adminDisplay === '') $fail('Enter the administrator username and display name.');
    if (tb_install_char_length($adminUser) > 80) $fail('Username must be 80 characters or fewer.');
    if (tb_install_char_length($adminDisplay) > 120) $fail('Display name must be 120 characters or fewer.');
    if (strlen($adminPass) < 10) $fail('Use a password with at least 10 characters.');

    try {
        $pdo = tb_install_connect($host, $name, $user, $pass);
    } catch (Throwable $e) {
        $fail('Database connection failed: ' . $e->getMessage());
    }

    // schema.sql is imported only when the database is empty; an existing
    // board's tables must never be re-created over real data.
    try {
        $imported = 0;
        if (tb_install_users_table_missing($pdo)) {
            if (!is_file(__DIR__ . '/schema.sql')) {
                $fail('The application files are not installed yet: schema.sql is missing from the application directory. Complete step 1 (install the application files) first, then restart the install process.');
            }
            $imported = tb_install_import_schema($pdo, (string)file_get_contents(__DIR__ . '/schema.sql'));
        }
    } catch (Throwable $e) {
        $fail('Could not import schema.sql: ' . $e->getMessage());
    }

    // config.php before the administrator: if anything after this point
    // fails, the board is reachable with the right credentials and the setup
    // step re-runs (an empty database still lands here) instead of the
    // installer locking itself out with a half-written configuration.
    try {
        tb_install_write_config(__DIR__, [
            'db_host' => $host,
            'db_name' => $name,
            'db_user' => $user,
            'db_pass' => $pass,
            'app_name' => 'Task Board',
            'max_upload_bytes' => 5 * 1024 * 1024,
        ]);
    } catch (Throwable $e) {
        $fail($e->getMessage());
    }

    try {
        tb_install_create_admin($pdo, $adminUser, $adminDisplay, $adminPass);
    } catch (Throwable $e) {
        error_log('Task board installer: administrator insert failed: ' . $e->getMessage());
        $fail('Could not create the administrator account: ' . $e->getMessage() . ' The username may already be taken in this database.');
    }

    session_regenerate_id(true);
    $label = (string)($_SESSION['tb_install_files_done'] ?? '');
    unset($_SESSION['tb_install_files_done'], $_SESSION['tb_install_files_written'], $_SESSION['tb_install_flash']);
    $body = '<div class="card p-4 mb-3"><h2 class="h5 text-success-emphasis">Installation complete</h2>'
        . '<p class="mb-1">The database is set up, config.php is written, and the administrator <strong>' . tb_install_h($adminUser) . '</strong> can sign in.</p>'
        . ($label !== '' ? '<p class="small text-muted mb-0">Installed source: ' . tb_install_h($label) . ($imported > 0 ? ' - schema.sql imported (' . $imported . ' statements).' : '.') . '</p>' : '')
        . '<p class="small text-muted mb-0">This installer is now disabled: from here on it answers HTTP 404, and application updates run through the Software updates page in the navigation bar.</p></div>'
        . '<a class="btn btn-primary" href="./">Open the board</a>';
    tb_install_page('Installation complete', $body);
}

// ---- the step renderers ---------------------------------------------------------------------

/** The source step: where the application comes from. $error carries the previous attempt's details. */
function tb_install_render_source_step(string $error = ''): never {
    $errorBlock = $error === '' ? '' : '<div class="alert alert-danger"><strong>The installation of the application files failed.</strong><br>' . tb_install_h($error) . '</div>';
    $body = $errorBlock . <<<HTML
<div class="card p-4 mb-3">
<h2 class="h5">Step 1 of 2 - install the application files</h2>
<p class="small text-muted">Pick where the application comes from. GitHub sources are resolved and downloaded through the updater's own trusted endpoints (api.github.com and codeload.github.com, HTTPS only); the installed file set is the one the source's own updater declares, with the same validation, backup and rollback the Software updates page uses. A branch, tag or commit installs the exact commit it points at right now.</p>
<form method="post" enctype="multipart/form-data">
{csrf}
<input type="hidden" name="action" value="install_source">
<div class="mb-3">
<label class="form-label" for="source_type">Source</label>
<select class="form-select" id="source_type" name="source_type">
<option value="github">Git branch, tag or commit on GitHub (the trees a subversion checkout would export)</option>
<option value="release">Latest GitHub release</option>
<option value="zip">Upload a ZIP file</option>
</select>
</div>
<div class="mb-3">
<label class="form-label" for="source_ref">Branch, tag or full commit SHA</label>
<input class="form-control font-monospace" id="source_ref" name="source_ref" value="develop" maxlength="100" placeholder="develop">
<div class="form-text">Used for the GitHub source; a full 40-character SHA is installed exactly as given.</div>
</div>
<div class="mb-3">
<label class="form-label" for="source_zip">ZIP file (max 20 MB)</label>
<input class="form-control" type="file" id="source_zip" name="source_zip" accept=".zip">
<div class="form-text">Used for the ZIP source - for example a release archive downloaded from GitHub or an export of the repository.</div>
</div>
<button class="btn btn-primary">Install application files</button>
</form>
</div>
HTML;
    $body = str_replace('{csrf}', tb_install_csrf_field(), $body);
    tb_install_page('Install application files', $body);
}

/** The setup step: database credentials and the first administrator. */
function tb_install_render_finish_step(?array $config, ?string $sourceLabel, ?PDO $pdo, string $error = '', array $prefill = []): never {
    if ($pdo !== null) {
        try {
            if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) {
                http_response_code(404);
                exit('Not found.');
            }
        } catch (Throwable) {
            // schema missing: the form below imports it on submit
        }
    }
    $flash = '';
    if (!empty($_SESSION['tb_install_flash'])) {
        $flash = '<div class="alert alert-success">' . tb_install_h((string)$_SESSION['tb_install_flash']) . '</div>';
        unset($_SESSION['tb_install_flash']);
    }
    $errorBlock = $error === '' ? '' : '<div class="alert alert-danger"><strong>The setup step did not complete.</strong><br>' . tb_install_h($error) . '</div>';
    $host = tb_install_h((string)($prefill['db_host'] ?? $config['db_host'] ?? 'localhost'));
    $name = tb_install_h((string)($prefill['db_name'] ?? $config['db_name'] ?? ''));
    $dbUser = tb_install_h((string)($prefill['db_user'] ?? $config['db_user'] ?? ''));
    $sourceLine = $sourceLabel === null ? '' : '<p class="small text-muted">Application source: ' . tb_install_h($sourceLabel) . '</p>';
    $body = $flash . $errorBlock . <<<HTML
<div class="card p-4 mb-3">
<h2 class="h5">Step 2 of 2 - database and administrator</h2>
<p class="small text-muted">The database credentials go into config.php, which this step writes after the connection succeeds. On an empty database schema.sql is imported automatically; an existing board's tables are never re-created. The first account becomes the administrator.</p>
{source}
<form method="post">
{csrf}
<input type="hidden" name="action" value="install_finish">
<div class="row g-2">
<div class="col-md-4"><label class="form-label" for="db_host">Database host</label><input class="form-control" id="db_host" name="db_host" value="$host" required></div>
<div class="col-md-4"><label class="form-label" for="db_name">Database name</label><input class="form-control" id="db_name" name="db_name" value="$name" required></div>
<div class="col-md-4"><label class="form-label" for="db_user">Database user</label><input class="form-control" id="db_user" name="db_user" value="$dbUser" required></div>
<div class="col-md-4"><label class="form-label" for="db_pass">Database password</label><input class="form-control" type="password" id="db_pass" name="db_pass" autocomplete="new-password"></div>
</div>
<hr>
<div class="row g-2">
<div class="col-md-4"><label class="form-label" for="admin_username">Administrator username</label><input class="form-control" id="admin_username" name="admin_username" maxlength="80" required></div>
<div class="col-md-4"><label class="form-label" for="admin_display_name">Display name</label><input class="form-control" id="admin_display_name" name="admin_display_name" maxlength="120" required></div>
<div class="col-md-4"><label class="form-label" for="admin_password">Password (10+ characters)</label><input class="form-control" type="password" id="admin_password" name="admin_password" minlength="10" autocomplete="new-password" required></div>
</div>
<button class="btn btn-primary mt-3">Finish installation</button>
</form>
</div>
HTML;
    $body = str_replace(['{csrf}', '{source}'], [tb_install_csrf_field(), $sourceLine], $body);
    tb_install_page('Database and administrator', $body);
}

// ---- standalone boot ------------------------------------------------------------------------
// Runs only when this file is the HTTP entry point; the tests include the
// file with TASK_BOARD_INSTALL_TEST defined and call the functions directly.

if (!defined('TASK_BOARD_INSTALL_TEST')) {
    ini_set('display_errors', '0'); // the installer reports its own errors with the details the brief asks for
    try {
        tb_install_session();
        tb_install_run();
    } catch (Throwable $e) {
        tb_install_error_page($e->getMessage());
    }
}
