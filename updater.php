<?php
// This file is included by index.php after authentication and authorization.
if (!defined('TASK_BOARD_BOOTSTRAPPED')) {
    http_response_code(404);
    exit('Not found.');
}

const TASK_BOARD_UPDATE_REPO = 'gyulamad/task-board';
const TASK_BOARD_UPDATE_FILES = [
    'index.php',
    'updater.php',
    // index.php requires this file since the helpers were split out of
    // index.php; leaving it off the allowlist installs an application that
    // cannot start (HTTP 500). Keep it in sync with the repository layout.
    'src/helpers.php',
    // The CRUD list engine (#57): index.php requires it right after the
    // helpers, so an update that leaves it off installs an application that
    // cannot start. Keep it in sync with the repository layout.
    'src/crud.php',
    // The messenger abstraction (task #20, connector epic #18): src/messenger.php
    // requires the interface and the inbound message value object at its own
    // boot, and index.php requires src/messenger.php right after the CRUD
    // engine - an update that leaves any of the three off installs an
    // application that cannot start (HTTP 500). Keep them in sync with the
    // repository layout.
    'src/messenger.php',
    'src/MessengerInterface.php',
    'src/MessengerMessage.php',
    // The telegram adapter (#23, connector epic #18): the adapter the
    // messenger registry names and the connector pipelines (#24/#25) require
    // at boot. It is not in the index.php require chain yet, so the
    // boot-reachable walk cannot see it - shipping it on the allowlist now
    // keeps the connector epic's files installable before the first pipeline
    // lands (the #60 rule: every new connector file joins this list in the
    // same commit that adds it; the vendored email client with its license
    // file follows the Parsedown precedent when #62 lands).
    'src/TelegramAdapter.php',
    // The admin command handler (#67, connector epic #18): the inbound
    // pipeline (#24) requires it at its own boot, so the #60 rule carries it
    // in the same commit that wires the dispatch.
    'src/connector_commands.php',
    // The markdown engine (#291) and its license: src/helpers.php requires
    // Parsedown at boot, so an update that leaves the engine off installs an
    // application that cannot start - the 2026-12-02 white-page outage (the
    // update menu installed the new helpers and silently skipped the engine,
    // and the fatal also killed the update page, so the instance could not
    // repair itself). Keep it in sync with the repository layout.
    'src/Parsedown.php',
    'src/Parsedown-LICENSE.md',
    // The first-run installer (#245): it ships with the repository, so an
    // update that forgets it would leave instances installed from the
    // installer with a stale copy. It disables itself after the first
    // account exists, so delivering it to a running board is a no-op.
    'install.php',
    'version.json',
    'schema.sql',
    'README.md',
    'config.example.php',
    '.gitignore',
    'uploads/.htaccess',
    // The favicons (#60) are served by the app itself (?page=favicon reads
    // exactly these bytes), so a first run installed through the #245
    // installer needs them at the document root. Keep it in sync with the
    // repository layout.
    'favicon.ico',
    'favicon.svg',
    // The migrations convention doc (#59/#68) ships with the code; the .sql
    // scripts themselves are instance-local state (uploads + repo checkouts)
    // and are deliberately not replaced by an update.
    'migrations/README.md',
    // The email client (task #62, connector epic #18): the vendored PHPMailer
    // (SMTP send + MIME compose) and the in-house IMAP receive transport.
    // The upcoming email adapter (#22) requires all three PHP files; they are
    // allowlisted now so the #62 deployment carries them from the first
    // update that ships them. Keep them in sync with the repository layout.
    'src/PHPMailer/PHPMailer.php',
    'src/PHPMailer/SMTP.php',
    'src/PHPMailer/Exception.php',
    'src/PHPMailer/LICENSE',
    'src/EmailImapClient.php',
    // The email adapter (#22): the pipelines require it once the connector
    // wires land; it requires the abstraction files above at its own boot.
    'src/EmailAdapter.php',
    // The connector safety guards (#63): the intake pipeline (#24) requires
    // them on every poll; they ride the abstraction files above.
    'src/connector_guards.php',
    // The inbound intake pipeline (#24): the poll controller (#69) requires
    // it on every poll; the file requires the abstraction and the guards at
    // its own boot, so an update that skips it breaks nothing that exists
    // today - but shipping it from this first commit keeps the #60 rule
    // (every new connector file joins the allowlist with its ticket).
    'src/connector_pipeline.php',
    // The outbound reply pipeline (#25): the poll controller (#69) runs it
    // after the inbound walk; it requires the pipeline chain at its own
    // boot, so an update that skips it breaks nothing that exists today -
    // the #60 rule carries it from the first commit all the same.
    'src/connector_outbound.php',
    // The poll controller (#69): the cron entry ?page=messenger_poll walks
    // every enabled account and flushes the pending replies - an update
    // that skips it ships a board whose connector stops moving.
    'src/connector_poll.php',
];

// #97 download hardening: GitHub throttles shared hosting egress IPs, which
// cuts transfers mid-body (2026-12-07 incident: the codeload archive died
// after the HTTP 200 headers arrived, and the one-shot file_get_contents
// reported all three failure modes behind one line - "(HTTP 200), or the
// download exceeded the size limit."). The archive fetch now streams with
// byte accounting, an overall wall-clock deadline and retries on transient
// cuts; the API metadata calls stay one-shot.
const TASK_BOARD_UPDATE_STREAM_TIMEOUT = 30;     // seconds a single stream read may stall
const TASK_BOARD_UPDATE_DEADLINE_SECONDS = 120;  // overall wall-clock budget per attempt
const TASK_BOARD_UPDATE_ARCHIVE_ATTEMPTS = 3;    // 1 attempt + 2 retries on transient failures

/**
 * One streaming GET attempt (#97). Returns the run descriptor:
 * ['mode' => 'ok'|'status'|'connect'|'cut'|'deadline'|'oversize',
 *  'status' => int, 'received' => int, 'expected' => ?int, 'data' => string].
 * Modes: ok = body fully read; status = non-2xx answer; connect = no answer
 * at all; cut = the connection ended before the announced Content-Length was
 * served; deadline = the wall-clock budget ran out mid-body; oversize = more
 * than $maxBytes arrived on the wire.
 */
function tb_update_fetch_once(string $url, int $maxBytes): array {
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => TASK_BOARD_UPDATE_STREAM_TIMEOUT,
            'follow_location' => 0,
            'header' => "User-Agent: PHP-Task-Board-Updater\r\nAccept: application/vnd.github+json\r\n",
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $status = 0;
    $expected = null;
    $stream = @fopen($url, 'rb', false, $context);
    foreach (($http_response_header ?? []) as $header) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $match)) $status = (int)$match[1];
        if (preg_match('#^Content-Length:\s*(\d+)#i', $header, $match)) $expected = (int)$match[1];
    }
    if ($stream === false) {
        return ['mode' => $status >= 400 ? 'status' : 'connect', 'status' => $status, 'received' => 0, 'expected' => $expected, 'data' => ''];
    }
    if ($status > 0 && ($status < 200 || $status >= 300)) {
        fclose($stream);
        return ['mode' => 'status', 'status' => $status, 'received' => 0, 'expected' => $expected, 'data' => ''];
    }
    $deadline = microtime(true) + TASK_BOARD_UPDATE_DEADLINE_SECONDS;
    $data = '';
    while (!feof($stream)) {
        if (strlen($data) > $maxBytes) {
            fclose($stream);
            return ['mode' => 'oversize', 'status' => $status, 'received' => strlen($data), 'expected' => $expected, 'data' => ''];
        }
        if (microtime(true) > $deadline) {
            fclose($stream);
            return ['mode' => 'deadline', 'status' => $status, 'received' => strlen($data), 'expected' => $expected, 'data' => ''];
        }
        $chunk = @fread($stream, 65536);
        if ($chunk === false || $chunk === '') break;
        $data .= $chunk;
    }
    fclose($stream);
    if (strlen($data) > $maxBytes) {
        return ['mode' => 'oversize', 'status' => $status, 'received' => strlen($data), 'expected' => $expected, 'data' => ''];
    }
    if ($expected !== null && strlen($data) < $expected) {
        return ['mode' => 'cut', 'status' => $status, 'received' => strlen($data), 'expected' => $expected, 'data' => ''];
    }
    return ['mode' => 'ok', 'status' => $status, 'received' => strlen($data), 'expected' => $expected, 'data' => $data];
}

/**
 * The trusted-source GET with the #97 retry loop: transient failures
 * (connect / cut / deadline) retry with a short backoff, deterministic ones
 * (status / oversize) fail fast, and every mode throws its own message - the
 * old single line made a mid-body cut indistinguishable from an oversize
 * archive. $fetch and $sleep are injectable so the unit tests can drive the
 * loop without a network. The URL allowlist and the byte cap are unchanged.
 */
function tb_update_http_get(string $url, int $maxBytes, int $attempts = 1, ?callable $fetch = null, ?callable $sleep = null): string {
    if (!str_starts_with($url, 'https://api.github.com/') && !str_starts_with($url, 'https://codeload.github.com/')) {
        throw new RuntimeException('The update source URL is not trusted.');
    }
    $attempts = max(1, $attempts);
    $fetch ??= fn(string $u, int $m): array => tb_update_fetch_once($u, $m);
    $sleep ??= static function (int $seconds): void { sleep(2 * $seconds); };
    $host = (string)(parse_url($url, PHP_URL_HOST) ?: $url);
    for ($attempt = 1; ; $attempt++) {
        $run = $fetch($url, $maxBytes);
        $mode = (string)($run['mode'] ?? 'connect');
        $why = match ($mode) {
            'status' => 'Could not download the update: ' . $host . ' answered HTTP ' . (int)($run['status'] ?? 0) . '.',
            'oversize' => 'Could not download the update: the archive exceeds the ' . (int)ceil($maxBytes / 1048576) . ' MB safety limit (' . (int)($run['received'] ?? 0) . '+ bytes received).',
            'cut' => 'Could not download the update: the transfer from ' . $host . ' ended mid-body after ' . (int)($run['received'] ?? 0)
                . (isset($run['expected']) && $run['expected'] ? ' of ' . (int)$run['expected'] : '') . ' bytes (HTTP ' . (int)($run['status'] ?? 0) . ') after ' . $attempt . ' of ' . $attempts . ' attempt(s).',
            'deadline' => 'Could not download the update: the transfer from ' . $host . ' passed the ' . TASK_BOARD_UPDATE_DEADLINE_SECONDS . ' s deadline after ' . (int)($run['received'] ?? 0) . ' bytes (attempt ' . $attempt . ' of ' . $attempts . ').',
            'connect' => 'Could not download the update: the connection to ' . $host . ' failed'
                . ((int)($run['status'] ?? 0) > 0 ? ' (HTTP ' . (int)$run['status'] . ' before the failure)' : '') . ' (attempt ' . $attempt . ' of ' . $attempts . ').',
            default => 'Could not download the update: ' . $host . ' answered an unexpected transfer mode (' . $mode . ').',
        };
        if ($mode === 'ok') return (string)$run['data'];
        if ($mode === 'status' || $mode === 'oversize' || $attempt >= $attempts) throw new RuntimeException($why);
        $sleep($attempt);
    }
}

function tb_update_source(string $type, string $branch): array {
    if ($type === 'release') {
        $meta = json_decode(tb_update_http_get('https://api.github.com/repos/' . TASK_BOARD_UPDATE_REPO . '/releases/latest', 1024 * 1024), true);
        if (!is_array($meta) || empty($meta['tag_name'])) throw new RuntimeException('No published GitHub release was found.');
        $tag = (string)$meta['tag_name'];
        if (!preg_match('/^[A-Za-z0-9._-]{1,100}$/', $tag)) throw new RuntimeException('GitHub returned an invalid release tag.');
        $zipUrl = 'https://codeload.github.com/' . TASK_BOARD_UPDATE_REPO . '/zip/refs/tags/' . rawurlencode($tag);
        return ['label' => 'Release ' . $tag, 'ref' => $tag, 'sha' => $tag, 'url' => $zipUrl];
    }
    if ($type !== 'branch' || !preg_match('/^[A-Za-z0-9._\/-]{1,100}$/', $branch) || str_contains($branch, '..') || str_starts_with($branch, '/') || str_ends_with($branch, '/')) {
        throw new RuntimeException('Choose a valid branch name.');
    }
    $encoded = implode('/', array_map('rawurlencode', explode('/', $branch)));
    $meta = json_decode(tb_update_http_get('https://api.github.com/repos/' . TASK_BOARD_UPDATE_REPO . '/commits/' . $encoded, 1024 * 1024), true);
    if (!is_array($meta) || empty($meta['sha'])) throw new RuntimeException('The selected branch could not be found.');
    return [
        'label' => 'Branch ' . $branch . ' (' . substr((string)$meta['sha'], 0, 12) . ')',
        'ref' => (string)$meta['sha'],
        'sha' => (string)$meta['sha'],
        'url' => 'https://codeload.github.com/' . TASK_BOARD_UPDATE_REPO . '/zip/' . rawurlencode((string)$meta['sha']),
    ];
}


function tb_update_pinned_source(string $type, string $ref): array {
    if ($type === 'release' && preg_match('/^[A-Za-z0-9._-]{1,100}$/', $ref)) {
        return ['label' => 'Release ' . $ref, 'ref' => $ref, 'sha' => $ref, 'url' => 'https://codeload.github.com/' . TASK_BOARD_UPDATE_REPO . '/zip/refs/tags/' . rawurlencode($ref)];
    }
    if ($type === 'branch' && preg_match('/^[a-f0-9]{40}$/i', $ref)) {
        return ['label' => 'Branch commit ' . substr($ref, 0, 12), 'ref' => $ref, 'sha' => $ref, 'url' => 'https://codeload.github.com/' . TASK_BOARD_UPDATE_REPO . '/zip/' . rawurlencode($ref)];
    }
    throw new RuntimeException('The checked update reference is invalid. Please check for updates again.');
}

function tb_update_archive_files(string $archiveData): array {
    if (!class_exists(ZipArchive::class)) throw new RuntimeException('The PHP ZIP extension (ZipArchive) is required for updates.');
    $tmp = tempnam(sys_get_temp_dir(), 'tb-update-');
    if ($tmp === false || file_put_contents($tmp, $archiveData, LOCK_EX) === false) throw new RuntimeException('Could not prepare the update archive.');
    $zip = new ZipArchive();
    try {
        if ($zip->open($tmp) !== true) throw new RuntimeException('The downloaded update is not a valid ZIP archive.');
        $files = [];
        $root = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!$stat || !isset($stat['name'])) continue;
            $name = str_replace('\\', '/', (string)$stat['name']);
            if (str_starts_with($name, '/') || preg_match('#(^|/)\.\.(/|$)#', $name)) throw new RuntimeException('The archive contains an unsafe path.');
            $parts = explode('/', trim($name, '/'));
            if (count($parts) < 2) continue;
            if ($root === '') $root = $parts[0];
            if ($parts[0] !== $root) throw new RuntimeException('The archive has an unexpected directory layout.');
            $relative = implode('/', array_slice($parts, 1));
            if ($relative === '' || str_ends_with($name, '/')) continue;
            // #103: every regular archive file is extracted; WHAT actually
            // gets written is decided later, by the allowlist of the
            // archive's own updater.php, so a file that arrived after the
            // running updater shipped (src/crud.php in the 2026-11-24
            // outage) can no longer be silently dropped at this stage.
            if (count($files) >= 2000) throw new RuntimeException('The update archive contains too many files.');
            $opsys = 0; $attributes = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attributes) && $opsys === ZipArchive::OPSYS_UNIX) {
                $mode = ($attributes >> 16) & 0170000;
                if ($mode === 0120000) throw new RuntimeException('The archive contains a symbolic link (' . $name . ').');
            }
            if ((int)$stat['size'] > 5 * 1024 * 1024) throw new RuntimeException('An update file exceeds the 5 MB safety limit.');
            $stream = $zip->getStream($stat['name']);
            if (!$stream) throw new RuntimeException('Could not read an update file.');
            $content = stream_get_contents($stream, 5 * 1024 * 1024 + 1);
            fclose($stream);
            if ($content === false || strlen($content) > 5 * 1024 * 1024) throw new RuntimeException('An update file exceeds the safety limit.');
            $files[$relative] = $content;
        }
        if (!isset($files['index.php']) || !isset($files['updater.php'])) throw new RuntimeException('The archive is missing required application files.');
        return $files;
    } finally {
        $zip->close();
        @unlink($tmp);
    }
}

/**
 * Reads the TASK_BOARD_UPDATE_FILES allowlist out of an updater.php SOURCE
 * (#103, phase 2). The allowlist that decides what an update writes must be
 * the one shipped by the update itself - the allowlist of the updater that
 * is already running on this instance is stale by definition, and that
 * staleness caused the 2026-11-24 outage (its list no longer knew
 * src/crud.php, so installing develop silently skipped the file and the
 * board came up with a broken src/ directory).
 *
 * The definition is read straight from the file text with the tokenizer - no
 * include, no eval, no side effects: the archive updater is never executed
 * during the install decision. Anything unexpected inside the array literal
 * (variables, expressions, double-quoted strings) refuses the whole install,
 * as does a missing definition, an unsafe path or the protected config.php.
 *
 * @return string[] the allowed relative paths, in the order the archive lists them
 */
function tb_update_allowlist_from_source(string $updaterSource): array {
    $refuse = fn(string $why): RuntimeException => new RuntimeException('Could not read the file list (TASK_BOARD_UPDATE_FILES) from the updater.php in the update - ' . $why . ' Nothing was written.');
    $tokens = token_get_all($updaterSource);
    $total = count($tokens);
    // Locate `const TASK_BOARD_UPDATE_FILES` (the next non-trivial token
    // after a const keyword must be the name).
    $cursor = null;
    for ($i = 0; $i < $total; $i++) {
        $token = $tokens[$i];
        if (!is_array($token) || $token[0] !== T_CONST) continue;
        for ($j = $i + 1; $j < $total; $j++) {
            $next = $tokens[$j];
            if (is_array($next) && in_array($next[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) continue;
            if (is_array($next) && $next[0] === T_STRING && strcasecmp($next[1], 'TASK_BOARD_UPDATE_FILES') === 0) $cursor = $j;
            break;
        }
        if ($cursor !== null) break;
    }
    if ($cursor === null) throw $refuse('the updater does not declare it.');
    // The value of the const is the first '[' after the name; between them
    // only '=' and trivia can appear, so nothing can be missed here.
    while ($cursor < $total && $tokens[$cursor] !== '[') $cursor++;
    if ($cursor >= $total) throw $refuse('no TASK_BOARD_UPDATE_FILES definition found.');
    $cursor++;
    $list = [];
    $depth = 1;
    for (; $cursor < $total && $depth > 0; $cursor++) {
        $token = $tokens[$cursor];
        if (is_array($token)) {
            if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) continue;
            if ($token[0] !== T_CONSTANT_ENCAPSED_STRING) throw $refuse('the file list contains something that is not a plain string.');
            $literal = $token[1];
            if ($literal[0] !== "'") throw $refuse('the file list entries must be single-quoted strings.');
            $value = str_replace(["\\'", '\\\\'], ["'", '\\'], substr($literal, 1, -1));
            if ($value === '' || str_contains($value, '\\') || str_starts_with($value, '/') || str_ends_with($value, '/') || preg_match('#(^|/)\.\.(/|$)#', $value) || str_contains($value, "\0")) {
                throw $refuse('the file list contains an unsafe path (' . $value . ').');
            }
            if (in_array($value, TASK_BOARD_PACK_FORBIDDEN_PATHS, true)) {
                throw $refuse('the file list targets a protected file (' . $value . ').');
            }
            $list[] = $value;
            continue;
        }
        if ($token === '[') { $depth++; continue; }
        if ($token === ']') { $depth--; continue; }
        if ($token === ',') { continue; }
        throw $refuse('the file list contains something that is not a plain string.');
    }
    if ($depth !== 0) throw $refuse('the file list is not closed.');
    if (count($list) > 200) throw $refuse('the file list is unreasonably long.');
    if (count($list) !== count(array_unique($list))) throw $refuse('the file list contains duplicates.');
    if (!in_array('index.php', $list, true) || !in_array('updater.php', $list, true)) {
        throw $refuse('it does not allow installing index.php and updater.php.');
    }
    return $list;
}

/**
 * Installs an extracted update in two phases (#103):
 *
 *   Phase 1 - the archive's updater.php is written first, so the file list
 *   that governs the rest of the install is the one the update ships.
 *   Phase 2 - every remaining archive file that the NEW allowlist covers is
 *   written with the same tempnam+rename mechanics as before.
 *
 * Before anything is written the update fails fast when the new allowlist
 * names a file that is neither contained in the archive nor already present
 * on this installation - installing it would produce a tree that cannot
 * boot. The existing mechanics are unchanged: full validation, a private
 * backup of every replaced file and a reverse-order rollback when any write
 * fails (including the phase-1 updater.php replacement).
 *
 * @param array<string,string> $files relative path => content (from tb_update_archive_files)
 * @param string|null $appDir application root; defaults to this deployment (__DIR__)
 */
function tb_update_install(array $files, ?string $appDir = null): string {
    $root = $appDir ?? __DIR__;
    if (!isset($files['updater.php']) || !is_string($files['updater.php'])) throw new RuntimeException('The update archive is missing updater.php.');
    // Phase-2 allowlist: read from the archive's own updater.php source, not
    // from the updater that is already running on this instance (#103).
    $allowlist = tb_update_allowlist_from_source($files['updater.php']);
    $installable = [];
    foreach ($allowlist as $relative) {
        if (!isset($files[$relative]) && !is_file($root . '/' . $relative)) {
            throw new RuntimeException('The update does not contain ' . $relative . ' and this installation does not have it either. Refusing to install: the result could not boot (nothing was written).');
        }
        if (isset($files[$relative])) $installable[$relative] = $files[$relative];
    }
    $backupDir = sys_get_temp_dir() . '/task-board-backup-' . bin2hex(random_bytes(12));
    if (!mkdir($backupDir, 0700)) throw new RuntimeException('Could not create a private update backup.');
    $backedUp = [];
    $written = [];
    try {
        foreach ($installable as $relative => $content) {
            $target = $root . '/' . $relative;
            $parent = dirname($target);
            // Post-split versions may introduce sub-directories (e.g. src/)
            // that do not exist on installations made before the split, so an
            // update has to be able to bootstrap them.
            if (!is_dir($parent) && !@mkdir($parent, 0775, true) && !is_dir($parent)) {
                throw new RuntimeException('The hosting account cannot create the directory needed for ' . $relative . '.');
            }
            if (!is_writable($parent)) throw new RuntimeException('The hosting account cannot write to ' . $relative . '.');
            if (is_link($target)) throw new RuntimeException('A symbolic link target was rejected.');
            if (is_file($target)) {
                $backup = $backupDir . '/' . str_replace('/', '__', $relative);
                if (!copy($target, $backup)) throw new RuntimeException('Could not back up ' . $relative . '.');
                $backedUp[$relative] = $backup;
            } else {
                $backedUp[$relative] = null;
            }
        }
        $write = function (string $relative, string $content) use ($root, &$written): void {
            $target = $root . '/' . $relative;
            $tmp = tempnam(dirname($target), '.tb-update-');
            if ($tmp === false || file_put_contents($tmp, $content, LOCK_EX) !== strlen($content)) throw new RuntimeException('Could not write ' . $relative . '.');
            $mode = is_file($target) ? (fileperms($target) & 0777) : 0644;
            @chmod($tmp, $mode);
            if (!@rename($tmp, $target)) { @unlink($tmp); throw new RuntimeException('Could not replace ' . $relative . '.'); }
            $written[] = $relative;
        };
        // Phase 1 (#103): the archive's updater.php lands first, so from here
        // on the file list that governs the install is the update's own.
        $write('updater.php', $installable['updater.php']);
        // Phase 2 (#103): everything else the NEW allowlist covers.
        foreach ($installable as $relative => $content) {
            if ($relative === 'updater.php') continue;
            $write($relative, $content);
        }
        return $backupDir;
    } catch (Throwable $e) {
        foreach (array_reverse($written) as $relative) {
            $backup = $backedUp[$relative] ?? null;
            $target = $root . '/' . $relative;
            if ($backup && is_file($backup)) @copy($backup, $target);
            elseif (is_file($target)) @unlink($target);
        }
        throw new RuntimeException($e->getMessage() . ' Any files already replaced were rolled back where possible.');
    }
}

/** Re-checks the signed-in administrator's current password for the page's sensitive actions (#49). */
function tb_update_verify_admin_password(PDO $pdo, string $password): bool {
    $admin = $pdo->prepare('SELECT password_hash FROM users WHERE id=? AND role=\'admin\'');
    $admin->execute([user()['id']]);
    $hash = $admin->fetchColumn();
    return $hash !== false && (string)$hash !== '' && password_verify($password, (string)$hash);
}

// ---- Full backup download (#49) -----------------------------------------------------------
// A full backup before applying an update: one ZIP with (a) the complete
// application code as served from this directory, (b) every uploaded
// attachment file and (c) an SQL dump of the whole database.
//
// Everything lives in updater.php on purpose: the updater only ever replaces
// the allowlisted TASK_BOARD_UPDATE_FILES, so a brand-new src/backup.php could
// never reach installations that update through this page (the running old
// updater would skip it and the next request would fatal on the missing
// require). Keeping the code inside updater.php — which IS on the allowlist —
// makes the feature deployable through the updater itself.
const TASK_BOARD_BACKUP_SKIP_DIRS = ['.git', 'vendor', 'uploads'];
const TASK_BOARD_BACKUP_SKIP_ROOT_SUFFIXES = ['.zip', '.sqlite'];

/** Collects the relative paths of all files under $dir that the backup includes (#49). */
function tb_backup_list_files(string $dir): array {
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($iterator as $file) {
        /** @var SplFileInfo $file */
        if (!$file->isFile() || !$file->isReadable()) continue;
        $relative = str_replace('\\', '/', substr(str_replace('\\', '/', (string)$file), strlen(rtrim($dir, '/')) + 1));
        if ($relative === '' || str_contains($relative, '..')) continue; // cannot happen from the filesystem, kept as a guard
        $parts = explode('/', $relative);
        if (in_array($parts[0], TASK_BOARD_BACKUP_SKIP_DIRS, true)) continue;
        // A backup ZIP or SQLite file that someone parked in the document root
        // must not be folded into the next backup (backup-of-backup growth).
        if (count($parts) === 1) {
            foreach (TASK_BOARD_BACKUP_SKIP_ROOT_SUFFIXES as $suffix) {
                if (str_ends_with(strtolower($relative), $suffix)) continue 2;
            }
        }
        $files[] = $relative;
    }
    sort($files);
    return $files;
}

/** Quotes a PHP value as a SQL literal for the active database driver (#49). */
function tb_backup_sql_literal(PDO $pdo, mixed $value): string {
    if ($value === null) return 'NULL';
    if (is_int($value) || is_float($value)) return (string)$value;
    return $pdo->quote((string)$value);
}

/** The identifier $name quoted for the active database driver (#49). */
function tb_backup_quote_identifier(string $driver, string $name): string {
    if ($driver === 'mysql') return '`' . str_replace('`', '``', $name) . '`';
    return '"' . str_replace('"', '""', $name) . '"';
}

/** The base tables of the current database, sorted by name (#49). */
function tb_backup_table_list(PDO $pdo, string $driver): array {
    if ($driver === 'mysql') {
        $rows = $pdo->query("SHOW FULL TABLES WHERE Table_type='BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
        $tables = array_map(fn(array $row): string => (string)$row[0], $rows);
    } else {
        $rows = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_NUM);
        $tables = array_map(fn(array $row): string => (string)$row[0], $rows);
    }
    sort($tables, SORT_STRING);
    return $tables;
}

/** The CREATE statement of one table for the active database driver (#49). */
function tb_backup_table_schema(PDO $pdo, string $driver, string $table): string {
    if ($driver === 'mysql') {
        $row = $pdo->query('SHOW CREATE TABLE ' . tb_backup_quote_identifier($driver, $table))->fetch(PDO::FETCH_NUM);
        if (!$row || !isset($row[1])) throw new RuntimeException('Could not read the schema of table ' . $table . '.');
        return (string)$row[1];
    }
    $stmt = $pdo->prepare("SELECT sql FROM sqlite_master WHERE type='table' AND name=?");
    $stmt->execute([$table]);
    $sql = $stmt->fetchColumn();
    if ($sql === false || trim((string)$sql) === '') throw new RuntimeException('Could not read the schema of table ' . $table . '.');
    return (string)$sql;
}

/** Writes the schema + data dump of the whole database to $dumpPath (#49). Returns [tables, rows]. */
function tb_backup_write_dump(PDO $pdo, string $dumpPath): array {
    $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $handle = fopen($dumpPath, 'wb');
    if ($handle === false) throw new RuntimeException('Could not create the SQL dump file.');
    $tables = tb_backup_table_list($pdo, $driver);
    $rows = 0;
    try {
        fwrite($handle, "-- Task Board full database dump (#49)\n-- Generated (UTC): " . gmdate('c') . "\n-- Driver: {$driver}\n\n");
        if ($driver === 'mysql') {
            fwrite($handle, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");
        } else {
            fwrite($handle, "PRAGMA foreign_keys=OFF;\nBEGIN TRANSACTION;\n\n");
        }
        foreach ($tables as $table) {
            $quoted = tb_backup_quote_identifier($driver, $table);
            fwrite($handle, "-- Table: {$table}\nDROP TABLE IF EXISTS {$quoted};\n");
            fwrite($handle, tb_backup_table_schema($pdo, $driver, $table) . ";\n");
            $stmt = $pdo->query('SELECT * FROM ' . $quoted);
            if ($stmt === false) throw new RuntimeException('Could not read the rows of table ' . $table . '.');
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                if ($row === []) continue;
                $columns = implode(', ', array_map(fn(string $c): string => tb_backup_quote_identifier($driver, $c), array_keys($row)));
                $values = implode(', ', array_map(fn(mixed $v): string => tb_backup_sql_literal($pdo, $v), array_values($row)));
                fwrite($handle, "INSERT INTO {$quoted} ({$columns}) VALUES ({$values});\n");
                $rows++;
            }
            fwrite($handle, "\n");
        }
        if ($driver === 'mysql') {
            fwrite($handle, "SET FOREIGN_KEY_CHECKS=1;\n");
        } else {
            fwrite($handle, "COMMIT;\n");
        }
    } finally {
        fclose($handle);
    }
    return [count($tables), $rows];
}

/** Builds the MANIFEST.txt that documents what the archive contains (#49). */
function tb_backup_manifest(string $driver, array $codeFiles, array $uploadFiles, int $tables, int $rows, string $dumpName): string {
    $installed = is_file(__DIR__ . '/version.json') ? (json_decode((string)file_get_contents(__DIR__ . '/version.json'), true) ?: []) : [];
    $lines = [
        'Task Board full backup',
        'Generated (UTC): ' . gmdate('c'),
        'PHP: ' . PHP_VERSION . ' · Database driver: ' . $driver,
        'Installed source: ' . ($installed['source'] ?? 'unknown') . ' · ref: ' . ($installed['ref'] ?? 'not recorded') . ' · installed at: ' . ($installed['installed_at'] ?? 'unknown'),
        '',
        'Contents:',
        '  code/       the complete application directory as served (includes config.php; excludes .git, vendor/ and the uploads/ folder)',
        '  uploads/    the uploads folder exactly as stored on disk, including its .htaccess (' . count($uploadFiles) . ' file' . (count($uploadFiles) === 1 ? '' : 's') . ')',
        "  database/   full SQL dump (schema + data) of every table: {$tables} table" . ($tables === 1 ? '' : 's') . ", {$rows} row" . ($rows === 1 ? '' : 's') . ' (' . $dumpName . ')',
        '  ' . count($codeFiles) . ' code file' . (count($codeFiles) === 1 ? '' : 's') . ' included',
        '',
        'Restore hints:',
        '  1. Restore code/ into the web root (config.php is included and is needed for the database credentials).',
        '  2. Recreate the empty database and import database/' . $dumpName . ' (the MySQL dump wraps the import in SET FOREIGN_KEY_CHECKS=0/1; the SQLite dump in PRAGMA foreign_keys=OFF / COMMIT).',
        '  3. Copy uploads/ back over the uploads directory.',
        '  This archive contains credentials (config.php and password hashes): keep it in a safe place.',
    ];
    return implode("\n", $lines) . "\n";
}

/** Builds the full backup ZIP in a private temp file. Returns [path, dump, name, driver]. */
function tb_backup_build(PDO $pdo): array {
    if (!class_exists(ZipArchive::class)) throw new RuntimeException('The PHP ZIP extension (ZipArchive) is required for the full backup.');
    $stamp = gmdate('Ymd-His');
    $name = 'task-board-backup-' . $stamp . '.zip';
    $dumpName = 'task-board-dump-' . $stamp . '.sql';
    $zipPath = tempnam(sys_get_temp_dir(), 'tb-backup-');
    $dumpPath = tempnam(sys_get_temp_dir(), 'tb-dump-');
    if ($zipPath === false || $dumpPath === false) throw new RuntimeException('Could not create the temporary backup files.');
    try {
        [$tables, $rows] = tb_backup_write_dump($pdo, $dumpPath);
        $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $codeFiles = tb_backup_list_files(__DIR__);
        $uploadDir = __DIR__ . '/uploads';
        $uploadFiles = is_dir($uploadDir) ? tb_backup_list_files($uploadDir) : [];

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the backup ZIP archive.');
        }
        try {
            foreach ($codeFiles as $relative) {
                if (!$zip->addFile(__DIR__ . '/' . $relative, 'code/' . $relative)) {
                    throw new RuntimeException('Could not add ' . $relative . ' to the backup ZIP.');
                }
            }
            foreach ($uploadFiles as $relative) {
                if (!$zip->addFile($uploadDir . '/' . $relative, 'uploads/' . $relative)) {
                    throw new RuntimeException('Could not add the uploaded file ' . $relative . ' to the backup ZIP.');
                }
            }
            if (!$zip->addFile($dumpPath, 'database/' . $dumpName)) {
                throw new RuntimeException('Could not add the SQL dump to the backup ZIP.');
            }
            if ($zip->addFromString('MANIFEST.txt', tb_backup_manifest($driver, $codeFiles, $uploadFiles, $tables, $rows, $dumpName)) !== true) {
                throw new RuntimeException('Could not add the backup manifest to the ZIP.');
            }
            if ($zip->close() !== true) {
                throw new RuntimeException('Could not finish the backup ZIP archive.');
            }
        } catch (Throwable $e) {
            $zip->close();
            throw $e;
        }
        return ['path' => $zipPath, 'dump' => $dumpPath, 'name' => $name];
    } catch (Throwable $e) {
        @unlink($zipPath);
        @unlink($dumpPath);
        throw $e;
    }
}

/** Streams the finished backup ZIP as a download and stops the request (#49). */
function tb_backup_send(array $backup): never {
    try {
        while (ob_get_level() > 0) ob_end_clean();
        $size = filesize($backup['path']);
        if ($size === false) throw new RuntimeException('Could not read the finished backup ZIP.');
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $backup['name'] . '"');
        header('Content-Length: ' . $size);
        header('Cache-Control: no-store, max-age=0');
        if (!readfile($backup['path'])) throw new RuntimeException('Could not stream the backup ZIP.');
    } finally {
        @unlink($backup['path']);
        @unlink($backup['dump']);
    }
    exit;
}

// ---- End full backup download (#49) --------------------------------------------------------

// ---- SQL migration upload (#59/#68) --------------------------------------------------------
// Requirement 1 of the upgrade packs: a database change that has to run on this
// instance can be uploaded as a plain .sql file right here. The file is stored
// version-marked in migrations/ (the same tracked, once-only flow the repo
// migrations use) and applied immediately, so "upload + run" is one step. The
// code lives in updater.php on purpose (see the backup section above): the
// running updater only ever replaces allowlisted files, and this page IS one.
const TASK_BOARD_MIGRATION_MAX_BYTES = 1024 * 1024;

/** Stores the uploaded .sql as a version-marked migration and applies it. Returns the confirmation message. */
function tb_update_upload_migration(PDO $pdo): string {
    $file = $_FILES['migration_file'] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Choose a .sql file to upload.');
    }
    if ((int)($file['size'] ?? 0) > TASK_BOARD_MIGRATION_MAX_BYTES) {
        throw new RuntimeException('The migration script exceeds the 1 MB limit.');
    }
    $original = (string)($file['name'] ?? '');
    if (!str_ends_with(strtolower($original), '.sql')) {
        throw new RuntimeException('Only .sql files are accepted.');
    }
    $sql = (string)file_get_contents((string)$file['tmp_name']);
    if (trim($sql) === '') throw new RuntimeException('The uploaded file is empty.');
    if (tb_migration_split_statements($sql) === []) {
        throw new RuntimeException('The uploaded file contains no SQL statements.');
    }
    $dir = __DIR__ . '/migrations';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create the migrations directory.');
    }
    // A human-readable slug may ride along, but the version stamp is what the
    // runner keys on: UTC time to the second keeps uploads ordered and unique.
    $slug = trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '-', pathinfo($original, PATHINFO_FILENAME)), '-._');
    if ($slug === '') $slug = 'uploaded';
    $slug = substr($slug, 0, 80);
    $target = $dir . '/' . gmdate('YmdHis') . '-' . $slug . '.sql';
    if (file_exists($target)) {
        throw new RuntimeException('A migration with this timestamp already exists; try again in a second.');
    }
    if (!@move_uploaded_file((string)$file['tmp_name'], $target) && !@rename((string)$file['tmp_name'], $target) && file_put_contents($target, $sql, LOCK_EX) === false) {
        throw new RuntimeException('Could not store the migration script in migrations/.');
    }
    $result = tb_apply_pending_migrations($pdo, $dir);
    if (!empty($result['failed'])) {
        // A script the driver rejected must not linger: the runner would retry
        // it on every request. Drop the file and let the admin fix and re-upload.
        @unlink($target);
        throw new RuntimeException('The migration failed to apply and was not kept: ' . $result['failed'][array_key_first($result['failed'])]);
    }
    return 'Migration ' . basename($target) . ' uploaded and applied'
        . (empty($result['applied']) ? '' : ' (' . implode(', ', $result['applied']) . ' applied in total).')
        . ' It is now part of the migrations/ history and will never run again on this instance.';
}

/**
 * The migration state of this instance for the Software updates page (#59/#68):
 * every migration file with its applied timestamp, plus versions that were
 * applied on this instance but whose file is no longer present (deployed from
 * a tree that dropped the file).
 *
 * @return array<int,array{version:string,file:string,applied_at:?string}> or null when the migrations table does not exist yet
 */
function tb_update_migration_status(PDO $pdo, string $dir): ?array {
    try {
        $applied = $pdo->query('SELECT version, applied_at FROM migrations')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return null;
    }
    $byVersion = [];
    foreach ($applied as $row) $byVersion[(string)$row['version']] = (string)$row['applied_at'];
    $rows = [];
    foreach (tb_migration_scan($dir) as $entry) {
        $rows[] = ['version' => $entry['version'], 'file' => $entry['file'], 'applied_at' => $byVersion[$entry['version']] ?? null];
        unset($byVersion[$entry['version']]);
    }
    foreach ($byVersion as $version => $appliedAt) {
        $rows[] = ['version' => $version, 'file' => '(file no longer present)', 'applied_at' => $appliedAt];
    }
    usort($rows, fn(array $a, array $b): int => [$a['version'], $a['file']] <=> [$b['version'], $b['file']]);
    return $rows;
}

// ---- Upgrade packs (#59/#69) ---------------------------------------------------------------
// A pack upgrades an instance without GitHub: one ZIP holding the patched or
// new application files under files/, an optional deletions.json (files to
// remove), an optional migration.sql (stored version-marked in migrations/
// and applied through the #68 migration engine, so it is recorded once and
// never runs twice) and a pack.json whose previous_version must equal the
// running instance's recorded version hash before the pack is accepted. The
// engine lives in updater.php on purpose (same reason as the #49 backup and
// the #68 upload): the updater only ever replaces the allowlisted files, so
// pack code placed anywhere else could never reach installations that update
// through this page.

const TASK_BOARD_PACK_MAX_BYTES = 20 * 1024 * 1024; // same archive limit as the GitHub update install
const TASK_BOARD_PACK_FORBIDDEN_PATHS = ['config.php'];
const TASK_BOARD_PACK_UNDELETABLE = ['index.php', 'updater.php', 'src/helpers.php'];

/**
 * True when $relative is a path an upgrade pack may add or modify (#59/#69).
 * config.php (credentials) and uploads/ (instance data) are untouchable; the
 * boot files ARE modifiable — a pack must be able to deliver the same changes
 * a GitHub update carries (#70, the generator emits them).
 */
function tb_pack_path_is_allowed(string $relative): bool {
    if ($relative === '' || str_starts_with($relative, '/') || str_contains($relative, '\\')) return false;
    if (preg_match('#(^|/)\.\.(/|$)#', $relative)) return false;
    if (in_array($relative, TASK_BOARD_PACK_FORBIDDEN_PATHS, true)) return false;
    return $relative !== 'uploads' && !str_starts_with($relative, 'uploads/');
}

/**
 * True when $relative is a path an upgrade pack may delete (#59/#69): a pack
 * can replace the boot files, but deleting index.php, updater.php or
 * src/helpers.php would brick the installation, so deletions of them are
 * refused while everything else follows the same rules as file changes.
 */
function tb_pack_deletion_is_allowed(string $relative): bool {
    return tb_pack_path_is_allowed($relative) && !in_array($relative, TASK_BOARD_PACK_UNDELETABLE, true);
}

/** The recorded version hash of this installation (version.json "sha"), or null when nothing is recorded (#59/#69). */
function tb_pack_current_version_hash(?string $appDir = null): ?string {
    $path = ($appDir ?? __DIR__) . '/version.json';
    if (!is_file($path)) return null;
    $installed = json_decode((string)file_get_contents($path), true);
    $sha = is_array($installed) ? (string)($installed['sha'] ?? '') : '';
    return $sha !== '' ? $sha : null;
}

/**
 * Reads and validates an uploaded upgrade pack (#59/#69). Returns
 * [previous_version, new_version, files => [relative => content],
 * deletions => string[], migration => ?string]. Every path is checked with
 * tb_pack_path_is_allowed(), so a pack cannot touch config.php, uploads/ or
 * escape the application directory.
 */
function tb_pack_read(string $zipData): array {
    if (!class_exists(ZipArchive::class)) throw new RuntimeException('The PHP ZIP extension (ZipArchive) is required for upgrade packs.');
    if (strlen($zipData) > TASK_BOARD_PACK_MAX_BYTES) throw new RuntimeException('The upgrade pack exceeds the 20 MB limit.');
    $tmp = tempnam(sys_get_temp_dir(), 'tb-pack-');
    if ($tmp === false || file_put_contents($tmp, $zipData, LOCK_EX) === false) throw new RuntimeException('Could not prepare the upgrade pack.');
    $zip = new ZipArchive();
    $opened = false;
    try {
        if ($zip->open($tmp) !== true) throw new RuntimeException('The upgrade pack is not a valid ZIP archive.');
        $opened = true;
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!$stat || !isset($stat['name'])) continue;
            $name = str_replace('\\', '/', (string)$stat['name']);
            $name = implode('/', array_filter(explode('/', trim($name, '/')), fn(string $part): bool => $part !== ''));
            if ($name === '') continue;
            if (str_starts_with($name, '/') || preg_match('#(^|/)\.\.(/|$)#', $name)) throw new RuntimeException('The upgrade pack contains an unsafe path.');
            $opsys = 0; $attributes = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attributes) && $opsys === ZipArchive::OPSYS_UNIX) {
                $mode = ($attributes >> 16) & 0170000;
                if ($mode === 0120000) throw new RuntimeException('The upgrade pack contains a symbolic link (' . $name . ').');
            }
            if ((int)$stat['size'] > 5 * 1024 * 1024) throw new RuntimeException('An upgrade pack file exceeds the 5 MB safety limit.');
            $stream = $zip->getStream($stat['name']);
            if (!$stream) throw new RuntimeException('Could not read an upgrade pack file.');
            $content = stream_get_contents($stream, 5 * 1024 * 1024 + 1);
            fclose($stream);
            if ($content === false || strlen($content) > 5 * 1024 * 1024) throw new RuntimeException('An upgrade pack file exceeds the safety limit.');
            $entries[$name] = $content;
        }
        // The entries may sit at the archive root or inside one top directory
        // (the wrapper zip tools and GitHub archives produce). When pack.json
        // is not at the root but every entry shares one top directory, strip
        // that wrapper; anything else is an unexpected layout.
        if (!isset($entries['pack.json'])) {
            $roots = [];
            foreach (array_keys($entries) as $entryName) {
                $parts = explode('/', $entryName, 2);
                if (count($parts) === 2) $roots[$parts[0]] = true;
            }
            if (count($roots) === 1) {
                $root = (string)array_key_first($roots);
                $stripped = [];
                foreach ($entries as $entryName => $content) {
                    if (!str_starts_with($entryName, $root . '/')) throw new RuntimeException('The upgrade pack has an unexpected directory layout.');
                    $stripped[substr($entryName, strlen($root) + 1)] = $content;
                }
                $entries = $stripped;
            }
        }
        if (!isset($entries['pack.json'])) throw new RuntimeException('The upgrade pack is missing its pack.json metadata (expected pack.json with previous_version and new_version).');
        $meta = null;
        $deletions = [];
        $migration = null;
        $files = [];
        foreach ($entries as $name => $content) {
            if ($name === 'pack.json') {
                $meta = json_decode($content, true);
                if (!is_array($meta)) throw new RuntimeException('The pack.json of the upgrade pack is not valid JSON.');
            } elseif ($name === 'deletions.json') {
                $deletions = json_decode($content, true);
                if (!is_array($deletions)) throw new RuntimeException('The deletions.json of the upgrade pack is not valid JSON.');
            } elseif ($name === 'migration.sql') {
                $migration = $content;
            } elseif (str_starts_with($name, 'files/')) {
                $relative = substr($name, strlen('files/'));
                if ($relative === '') continue;
                if ($relative === 'pack.json' || $relative === 'deletions.json' || $relative === 'migration.sql' || str_starts_with($relative, 'files/')) {
                    throw new RuntimeException('The upgrade pack file name ' . $relative . ' is reserved by the pack format.');
                }
                if (!tb_pack_path_is_allowed($relative)) throw new RuntimeException('The upgrade pack file ' . $relative . ' is outside the allowed application paths.');
                $files[$relative] = $content;
            }
            // anything else in the archive is ignored, like unknown GitHub archive entries
        }
        if (!is_array($meta)) throw new RuntimeException('The pack.json of the upgrade pack is not valid JSON.');
        $previous = trim((string)($meta['previous_version'] ?? ''));
        $new = trim((string)($meta['new_version'] ?? ''));
        foreach ([$previous, $new] as $version) {
            if ($version === '' || !preg_match('/^[A-Za-z0-9._-]{1,128}$/', $version)) throw new RuntimeException('The pack.json must carry a previous_version and a new_version hash.');
        }
        $cleanDeletions = [];
        foreach ((array)$deletions as $entry) {
            $relative = ltrim(str_replace('\\', '/', (string)$entry), '/');
            if ($relative === '') continue;
            if (!tb_pack_deletion_is_allowed($relative)) throw new RuntimeException('The upgrade pack deletion ' . $relative . ' is not allowed: uploads/ and config.php are untouchable and the boot files cannot be deleted.');
            $cleanDeletions[] = $relative;
        }
        if (!$files && !$cleanDeletions && $migration === null) throw new RuntimeException('The upgrade pack is empty: it carries no files, deletions or migration.');
        return ['previous_version' => $previous, 'new_version' => $new, 'files' => $files, 'deletions' => array_values(array_unique($cleanDeletions)), 'migration' => $migration];
    } finally {
        if ($opened) $zip->close();
        @unlink($tmp);
    }
}

/**
 * Stores the pack's migration.sql in migrations/ under the #68 convention
 * (<14-digit-UTC-stamp>-upgrade_pack.sql) so the engine scans, applies and
 * records it exactly like an uploaded script. The stamp is what the runner
 * keys on, so a name conflict (two packs within the same second) waits for
 * the next second instead of creating two files with the same version.
 */
function tb_pack_store_migration(string $sql, string $migDir): string {
    if (!is_dir($migDir) && !@mkdir($migDir, 0775, true) && !is_dir($migDir)) {
        throw new RuntimeException('Could not create the migrations directory for the pack migration.');
    }
    $target = null;
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $candidate = $migDir . '/' . gmdate('YmdHis') . '-upgrade_pack.sql';
        if (!file_exists($candidate)) {
            $target = $candidate;
            break;
        }
        if ($attempt < 2) sleep(1);
    }
    if ($target === null) throw new RuntimeException('Could not reserve a migration file name in migrations/.');
    if (file_put_contents($target, $sql, LOCK_EX) === false) {
        throw new RuntimeException('Could not store the pack migration in migrations/.');
    }
    return $target;
}

/**
 * Applies a validated upgrade pack (#59/#69): backs up everything it is about
 * to change, writes the pack files, deletes the listed files, stores the pack
 * migration in migrations/ and applies pending migrations through the #68
 * engine, then records the pack's new_version in version.json. Any failure
 * rolls the file changes back where possible (and removes a stored migration
 * that never applied, so it cannot auto-apply on a later request against
 * rolled-back code). Returns the report parts for the page message.
 */
function tb_pack_apply(PDO $pdo, array $pack, ?string $appDir = null): array {
    $appDir = $appDir ?? __DIR__;
    $current = tb_pack_current_version_hash($appDir);
    if ($current === null) {
        throw new RuntimeException('This instance has no recorded version hash (version.json is missing or empty), so the pack cannot verify it upgrades the right installation. Install an update once, or record the current hash in version.json.');
    }
    if (!hash_equals($current, (string)$pack['previous_version'])) {
        throw new RuntimeException('The pack expects to upgrade an instance at version "' . $pack['previous_version'] . '", but this installation is at "' . $current . '". The pack does not fit.');
    }
    $backupDir = sys_get_temp_dir() . '/task-board-pack-backup-' . bin2hex(random_bytes(12));
    if (!mkdir($backupDir, 0700)) throw new RuntimeException('Could not create a private pack backup.');
    $backedUp = [];
    $written = [];
    $deleted = [];
    $migrationFile = null;
    $migrationApplied = false;
    try {
        foreach ((array)$pack['files'] as $relative => $content) {
            if (!tb_pack_path_is_allowed((string)$relative)) throw new RuntimeException('The upgrade pack file ' . $relative . ' is outside the allowed application paths.');
            $target = $appDir . '/' . $relative;
            $parent = dirname($target);
            if (!is_dir($parent) && !@mkdir($parent, 0775, true) && !is_dir($parent)) throw new RuntimeException('Could not create the directory needed for ' . $relative . '.');
            if (is_link($target)) throw new RuntimeException('A symbolic link target was rejected.');
            if (is_file($target)) {
                $backup = $backupDir . '/' . str_replace('/', '__', (string)$relative);
                if (!copy($target, $backup)) throw new RuntimeException('Could not back up ' . $relative . '.');
                $backedUp[(string)$relative] = $backup;
            } else {
                $backedUp[(string)$relative] = null;
            }
        }
        foreach ((array)$pack['deletions'] as $relative) {
            if (!tb_pack_deletion_is_allowed((string)$relative)) throw new RuntimeException('The upgrade pack deletion ' . $relative . ' is not allowed: uploads/ and config.php are untouchable and the boot files cannot be deleted.');
            $target = $appDir . '/' . $relative;
            if (is_link($target)) throw new RuntimeException('A symbolic link target was rejected.');
            if (is_file($target)) {
                $backup = $backupDir . '/' . str_replace('/', '__', (string)$relative);
                if (!copy($target, $backup)) throw new RuntimeException('Could not back up ' . $relative . '.');
                $backedUp[(string)$relative] = $backup;
            }
        }
        // Files first, then deletions, then the migration: a pack that swaps
        // application code and migrates the schema lands completely or not at
        // all (the migration keeps its own record in the migrations table).
        foreach ((array)$pack['files'] as $relative => $content) {
            $target = $appDir . '/' . $relative;
            $tmp = tempnam(dirname($target), '.tb-pack-');
            if ($tmp === false || file_put_contents($tmp, $content, LOCK_EX) !== strlen($content)) throw new RuntimeException('Could not write ' . $relative . '.');
            $mode = is_file($target) ? (fileperms($target) & 0777) : 0644;
            @chmod($tmp, $mode);
            if (!rename($tmp, $target)) { @unlink($tmp); throw new RuntimeException('Could not replace ' . $relative . '.'); }
            $written[] = (string)$relative;
        }
        foreach ((array)$pack['deletions'] as $relative) {
            $target = $appDir . '/' . $relative;
            if (is_file($target) && !@unlink($target)) throw new RuntimeException('Could not delete ' . $relative . '.');
            $deleted[] = (string)$relative;
        }
        if ((string)($pack['migration'] ?? '') !== '') {
            $migrationFile = tb_pack_store_migration((string)$pack['migration'], $appDir . '/migrations');
        }
        $migrations = tb_apply_pending_migrations($pdo, $appDir . '/migrations');
        // 'applied' holds the recorded version stamps; ours is the 14-digit
        // stamp that leads the stored file name.
        $migrationApplied = $migrationFile !== null
            && in_array(substr(basename($migrationFile), 0, 14), $migrations['applied'], true);
        // The migration engine reports failures instead of throwing; a pack
        // whose migration fails is an incomplete upgrade, so fail the pack
        // (the failed migration stays unrecorded and the files roll back).
        if (!empty($migrations['failed'])) {
            throw new RuntimeException('The migration run failed for ' . implode(', ', array_keys($migrations['failed'])) . ': ' . (string)reset($migrations['failed']));
        }
        // The pack's new_version becomes the recorded hash, so the next pack
        // (or GitHub update) verifies against what this pack produced.
        $installed = is_file($appDir . '/version.json') ? (json_decode((string)file_get_contents($appDir . '/version.json'), true) ?: []) : [];
        $installed = ['source' => 'upgrade-pack', 'ref' => 'pack', 'sha' => (string)$pack['new_version'], 'installed_at' => gmdate('c')] + $installed;
        $tmpJson = tempnam($appDir, '.tb-version-');
        if ($tmpJson === false || file_put_contents($tmpJson, json_encode($installed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) === false) throw new RuntimeException('Could not record the new version.');
        if (!rename($tmpJson, $appDir . '/version.json')) throw new RuntimeException('Could not record the new version.');
        return [
            'files_changed' => $written,
            'files_deleted' => $deleted,
            'migration_file' => $migrationFile,
            'migrations' => $migrations,
            'new_version' => (string)$pack['new_version'],
        ];
    } catch (Throwable $e) {
        // A stored migration that never applied must not linger: with the file
        // changes rolled back it would auto-apply on the first next request
        // against the rolled-back code. An applied one stays recorded.
        if ($migrationFile !== null && !$migrationApplied) @unlink($migrationFile);
        foreach (array_reverse($written) as $relative) {
            $target = $appDir . '/' . $relative;
            $backup = $backedUp[$relative] ?? null;
            if ($backup && is_file($backup)) @copy($backup, $target);
            elseif (is_file($target)) @unlink($target);
        }
        foreach (array_reverse($deleted) as $relative) {
            $backup = $backedUp[$relative] ?? null;
            if ($backup && is_file($backup)) @copy($backup, $appDir . '/' . $relative);
        }
        throw new RuntimeException($e->getMessage() . ' The file changes of this pack were rolled back where possible; check the Software updates page for pending migrations.');
    }
}

/** One-line human summary of a tb_pack_apply() result (#59/#69). */
function tb_pack_result_text(array $report): string {
    $parts = [];
    if ($report['files_changed']) $parts[] = count($report['files_changed']) . ' file' . (count($report['files_changed']) === 1 ? '' : 's') . ' written (' . implode(', ', $report['files_changed']) . ')';
    if ($report['files_deleted']) $parts[] = count($report['files_deleted']) . ' file' . (count($report['files_deleted']) === 1 ? '' : 's') . ' deleted (' . implode(', ', $report['files_deleted']) . ')';
    if ($report['migration_file'] !== null) $parts[] = 'pack migration stored as ' . basename((string)$report['migration_file']);
    $migrations = $report['migrations'] ?? ['applied' => [], 'failed' => []];
    if (!empty($migrations['applied'])) {
        $parts[] = 'migrations applied: ' . implode(', ', $migrations['applied']);
    } elseif (empty($migrations['failed'])) {
        $parts[] = 'no pending migrations were found';
    }
    $parts[] = 'instance is now at version "' . $report['new_version'] . '"';
    return implode('; ', $parts) . '.';
}

// ---- Upgrade pack generator (#59/#70) ------------------------------------------------------
// Builds a #69 upgrade pack from this installation: the running tree is
// diffed against a chosen base version (a GitHub commit SHA or release tag)
// and everything that differs — changed or added files, files that are gone,
// and the migrations/ scripts — is emitted as the pack ZIP, so another
// instance can upgrade to this one without GitHub access. The base fetch
// reuses the updater's trusted GitHub source; the pack itself carries no
// credentials (config.php and uploads/ are never included).

const TASK_BOARD_PACK_GENERATOR_SKIP_DIRS = ['.git', 'uploads'];
const TASK_BOARD_PACK_GENERATOR_SKIP_ROOT = ['config.php', 'version.json', 'pack.json', 'deletions.json', 'migration.sql'];
const TASK_BOARD_PACK_GENERATOR_SKIP_ROOT_SUFFIXES = ['.zip', '.sqlite'];

/**
 * The application files an upgrade pack may carry, as [relative => content]
 * (#59/#70): everything under the application directory except the credentials,
 * the instance identity (version.json), the uploaded attachments, the pack
 * format's reserved names and local artifacts.
 */
function tb_pack_generator_tree(?string $appDir = null): array {
    $appDir = $appDir ?? __DIR__;
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($appDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($iterator as $file) {
        /** @var SplFileInfo $file */
        if (!$file->isFile() || !$file->isReadable() || is_link($file->getPathname())) continue;
        $relative = str_replace('\\', '/', substr(str_replace('\\', '/', (string)$file), strlen(rtrim($appDir, '/')) + 1));
        if ($relative === '' || str_contains($relative, '..')) continue;
        $parts = explode('/', $relative);
        if (in_array($parts[0], TASK_BOARD_PACK_GENERATOR_SKIP_DIRS, true)) continue;
        if (count($parts) === 1) {
            if (in_array($relative, TASK_BOARD_PACK_GENERATOR_SKIP_ROOT, true)) continue;
            foreach (TASK_BOARD_PACK_GENERATOR_SKIP_ROOT_SUFFIXES as $suffix) {
                if (str_ends_with(strtolower($relative), $suffix)) continue 2;
            }
        }
        $content = file_get_contents((string)$file);
        if ($content === false || strlen($content) > 5 * 1024 * 1024) continue; // oversized local files cannot travel in a pack
        $files[$relative] = $content;
    }
    ksort($files, SORT_STRING);
    return $files;
}

/**
 * Extracts the base version tree from a GitHub archive (#59/#70):
 * [relative => content] with the single top directory stripped, unsafe
 * entries and symlinks rejected — the same safety rules the update installer
 * applies.
 */
function tb_pack_generator_base_tree(string $archiveData): array {
    if (!class_exists(ZipArchive::class)) throw new RuntimeException('The PHP ZIP extension (ZipArchive) is required for the pack generator.');
    $tmp = tempnam(sys_get_temp_dir(), 'tb-packbase-');
    if ($tmp === false || file_put_contents($tmp, $archiveData, LOCK_EX) === false) throw new RuntimeException('Could not prepare the base version archive.');
    $zip = new ZipArchive();
    $opened = false;
    try {
        if ($zip->open($tmp) !== true) throw new RuntimeException('The base version archive is not a valid ZIP archive.');
        $opened = true;
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!$stat || !isset($stat['name'])) continue;
            $name = str_replace('\\', '/', (string)$stat['name']);
            $name = implode('/', array_filter(explode('/', trim($name, '/')), fn(string $part): bool => $part !== ''));
            if ($name === '') continue;
            if (str_starts_with($name, '/') || preg_match('#(^|/)\.\.(/|$)#', $name)) throw new RuntimeException('The base version archive contains an unsafe path.');
            $opsys = 0; $attributes = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attributes) && $opsys === ZipArchive::OPSYS_UNIX) {
                $mode = ($attributes >> 16) & 0170000;
                if ($mode === 0120000) throw new RuntimeException('The base version archive contains a symbolic link (' . $name . ').');
            }
            if ((int)$stat['size'] > 5 * 1024 * 1024) throw new RuntimeException('A base version file exceeds the safety limit.');
            $stream = $zip->getStream($stat['name']);
            if (!$stream) throw new RuntimeException('Could not read a base version file.');
            $content = stream_get_contents($stream, 5 * 1024 * 1024 + 1);
            fclose($stream);
            if ($content === false) throw new RuntimeException('Could not read a base version file.');
            $entries[$name] = $content;
        }
        // GitHub archives wrap everything in one top directory; strip it.
        $stripped = [];
        foreach ($entries as $name => $content) {
            $slash = strpos($name, '/');
            if ($slash === false) continue; // a stray root-level entry (docs of the wrapper) is not application code
            if (!isset($strippedRoot)) $strippedRoot = substr($name, 0, $slash);
            if (substr($name, 0, $slash) !== $strippedRoot) throw new RuntimeException('The base version archive has an unexpected directory layout.');
            $stripped[substr($name, $slash + 1)] = $content;
        }
        return $stripped;
    } finally {
        if ($opened) $zip->close();
        @unlink($tmp);
    }
}

/** The pinned base source for the pack generator: a commit SHA or a release tag (#59/#70). */
function tb_pack_generator_source(string $ref): array {
    if (preg_match('/^[a-f0-9]{40}$/i', $ref)) return tb_update_pinned_source('branch', $ref);
    if (preg_match('/^[A-Za-z0-9._-]{1,100}$/', $ref)) return tb_update_pinned_source('release', $ref);
    throw new RuntimeException('The base version must be a commit SHA or a release tag.');
}

/**
 * Builds the upgrade pack from the running tree vs the base version (#59/#70).
 * Returns [path, name, previous_version, new_version, added, changed, deleted].
 * $baseFetcher defaults to the trusted GitHub download and is injectable for
 * tests.
 */
function tb_pack_generate(string $baseRef, ?string $appDir = null, ?callable $baseFetcher = null): array {
    if (!class_exists(ZipArchive::class)) throw new RuntimeException('The PHP ZIP extension (ZipArchive) is required for the pack generator.');
    $appDir = $appDir ?? __DIR__;
    $source = tb_pack_generator_source(trim($baseRef));
    $newVersion = tb_pack_current_version_hash($appDir);
    if ($newVersion === null) {
        throw new RuntimeException('This instance has no recorded version hash (version.json is missing or empty). Install an update once, or record the current hash in version.json — a pack can only be generated when the version it brings is known.');
    }
    $fetch = $baseFetcher ?? fn(string $url): string => tb_update_http_get($url, 20 * 1024 * 1024, TASK_BOARD_UPDATE_ARCHIVE_ATTEMPTS);
    $base = tb_pack_generator_base_tree((string)$fetch($source['url']));
    $running = tb_pack_generator_tree($appDir);
    $added = [];
    $changed = [];
    $deleted = [];
    foreach ($running as $relative => $content) {
        if (!array_key_exists($relative, $base)) $added[] = $relative;
        elseif (!hash_equals((string)$base[$relative], (string)$content)) $changed[] = $relative;
    }
    foreach (array_keys($base) as $relative) {
        if (!array_key_exists($relative, $running) && tb_pack_deletion_is_allowed($relative)) $deleted[] = $relative;
    }
    if (!$added && !$changed && !$deleted) {
        throw new RuntimeException('The running tree matches the base version ' . $source['label'] . ' exactly — there is nothing to pack.');
    }
    sort($added, SORT_STRING);
    sort($changed, SORT_STRING);
    sort($deleted, SORT_STRING);
    $zipPath = tempnam(sys_get_temp_dir(), 'tb-packgen-');
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Could not create the upgrade pack archive.');
    try {
        $zip->addFromString('pack.json', json_encode(['previous_version' => trim($baseRef), 'new_version' => $newVersion], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        if ($deleted) $zip->addFromString('deletions.json', json_encode($deleted, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        foreach ($running as $relative => $content) {
            if (in_array($relative, $added, true) || in_array($relative, $changed, true)) {
                if ($zip->addFromString('files/' . $relative, $content) !== true) throw new RuntimeException('Could not add ' . $relative . ' to the upgrade pack.');
            }
        }
        if ($zip->close() !== true) throw new RuntimeException('Could not finish the upgrade pack archive.');
    } catch (Throwable $e) {
        $zip->close();
        @unlink($zipPath);
        throw $e;
    }
    return [
        'path' => $zipPath,
        'name' => 'upgrade-pack-' . gmdate('Ymd-His') . '.zip',
        'previous_version' => trim($baseRef),
        'new_version' => (string)$newVersion,
        'added' => $added,
        'changed' => $changed,
        'deleted' => $deleted,
    ];
}

/** Streams the generated pack ZIP as a download and stops the request (#59/#70). */
function tb_pack_generator_send(array $pack): never {
    try {
        while (ob_get_level() > 0) ob_end_clean();
        $size = filesize($pack['path']);
        if ($size === false) throw new RuntimeException('Could not read the finished upgrade pack.');
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $pack['name'] . '"');
        header('Content-Length: ' . $size);
        header('Cache-Control: no-store, max-age=0');
        if (!readfile($pack['path'])) throw new RuntimeException('Could not stream the upgrade pack.');
    } finally {
        @unlink($pack['path']);
    }
    exit;
}

function task_board_update_page(PDO $pdo, array $config): void {
    $error = '';
    $message = '';
    $selectedType = $_POST['source_type'] ?? 'release';
    $selectedBranch = trim($_POST['branch'] ?? 'master');
    $sourceInfo = null;

    // Full backup download (#49): the restore point an administrator takes
    // before installing an update. Sensitive payload (code incl. config.php,
    // uploaded files, whole SQL dump), so it re-checks the admin password like
    // the install action does; the zip streams to the browser and no copy is
    // kept on the server beyond the request.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'download_backup') {
        if (!tb_update_verify_admin_password($pdo, (string)($_POST['current_password'] ?? ''))) {
            $error = 'Your current administrator password was not accepted.';
        } else {
            try {
                tb_backup_send(tb_backup_build($pdo));
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        }
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'install_update') {
        $admin = $pdo->prepare('SELECT password_hash FROM users WHERE id=? AND role=\'admin\'');
        $admin->execute([user()['id']]);
        $hash = $admin->fetchColumn();
        if (!$hash || !tb_update_verify_admin_password($pdo, (string)($_POST['current_password'] ?? ''))) {
            $error = 'Your current administrator password was not accepted.';
        } else {
            try {
                $sourceInfo = tb_update_pinned_source($selectedType, trim($_POST['source_ref'] ?? ''));
                $archive = tb_update_http_get($sourceInfo['url'], 20 * 1024 * 1024, TASK_BOARD_UPDATE_ARCHIVE_ATTEMPTS);
                $files = tb_update_archive_files($archive);
                $files['version.json'] = json_encode(['source' => $selectedType, 'ref' => $sourceInfo['ref'], 'sha' => $sourceInfo['sha'], 'installed_at' => gmdate('c')], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
                $installedLabel = $sourceInfo['label'];
                $backup = tb_update_install($files);
                // Version-marked migrations (#59/#68): after the files land,
                // every pending migrations/*.sql applies automatically, so a
                // release that carries schema changes no longer needs hand-run
                // SQL. The install already happened, so a failing migration is
                // reported in the message instead of failing the update.
                $migrations = tb_apply_pending_migrations($pdo);
                $sourceInfo = null;
                $message = 'Update installed from ' . $installedLabel . '. A private backup was saved temporarily at ' . $backup . '. '
                    . (empty($migrations['applied'])
                        ? 'No pending database migrations were found.'
                        : 'Database migrations applied automatically: ' . implode(', ', $migrations['applied']) . '.')
                    . (empty($migrations['failed'])
                        ? ''
                        : ' FAILED migrations (not recorded, they will retry): ' . implode(' | ', array_map(fn(string $v, string $m): string => $v . ': ' . $m, array_keys($migrations['failed']), $migrations['failed'])));
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        }
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_migration') {
        if (!tb_update_verify_admin_password($pdo, (string)($_POST['current_password'] ?? ''))) {
            $error = 'Your current administrator password was not accepted.';
        } else {
            try {
                $message = tb_update_upload_migration($pdo);
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        }
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'apply_pack') {
        // Runs pack files and SQL against this installation, so it re-checks
        // the administrator password like the install and upload actions (#59/#69).
        if (!tb_update_verify_admin_password($pdo, (string)($_POST['current_password'] ?? ''))) {
            $error = 'Your current administrator password was not accepted.';
        } else {
            try {
                if (!isset($_FILES['pack_zip']) || !is_array($_FILES['pack_zip']) || (int)($_FILES['pack_zip']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    throw new RuntimeException('Choose an upgrade pack ZIP to apply.');
                }
                $pack = tb_pack_read((string)file_get_contents((string)$_FILES['pack_zip']['tmp_name']));
                $packReport = tb_pack_apply($pdo, $pack);
                $message = 'Upgrade pack applied: ' . tb_pack_result_text($packReport);
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        }
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'generate_pack') {
        // The pack carries the application code (minus credentials), so it
        // re-checks the administrator password like the backup download (#59/#70).
        if (!tb_update_verify_admin_password($pdo, (string)($_POST['current_password'] ?? ''))) {
            $error = 'Your current administrator password was not accepted.';
        } else {
            try {
                tb_pack_generator_send(tb_pack_generate((string)($_POST['base_version'] ?? '')));
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        }
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'check_update') {
        try {
            $sourceInfo = tb_update_source($selectedType, $selectedBranch);
            $installed = is_file(__DIR__ . '/version.json') ? (json_decode((string)file_get_contents(__DIR__ . '/version.json'), true) ?: []) : [];
            if (!empty($installed['sha']) && hash_equals((string)$installed['sha'], (string)$sourceInfo['sha'])) {
                $message = 'This exact source is already installed (' . $sourceInfo['label'] . ').';
                $sourceInfo = null;
            } else {
                $message = 'Update found: ' . $sourceInfo['label'] . '. Confirm the source and enter your current administrator password to install it.';
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }

    $installed = [];
    if (is_file(__DIR__ . '/version.json')) $installed = json_decode((string)file_get_contents(__DIR__ . '/version.json'), true) ?: [];
    $migrationRows = tb_update_migration_status($pdo, __DIR__ . '/migrations');
    render_header('Software updates', $config); ?>
    <div class="card p-4">
        <h2 class="h4">Software updates</h2>
        <p class="small muted">Installed source: <?=h((string)($installed['source'] ?? 'unknown'))?> · <?=h((string)($installed['ref'] ?? 'not recorded'))?> · Installed at <?=h((string)($installed['installed_at'] ?? 'unknown'))?></p>
        <p class="muted">Download application files from the official <a href="https://github.com/gyulamad/task-board" target="_blank" rel="noopener">Task Board repository</a>. Releases are recommended for normal updates; branches are intended for testing.</p>
        <?php if ($error): ?><div class="alert alert-danger"><?=h($error)?></div><?php endif; ?>
        <?php if ($message): ?><div class="alert alert-info"><?=h($message)?></div><?php endif; ?>
        <form method="post" class="mb-3"><?=csrf_field()?>
            <input type="hidden" name="action" value="check_update">
            <div class="mb-3"><label class="form-label" for="source_type">Update source</label>
                <select class="form-select" id="source_type" name="source_type" onchange="document.getElementById('branch-wrap').hidden=this.value!=='branch'">
                    <option value="release" <?=$selectedType==='release'?'selected':''?>>Latest published release (recommended)</option>
                    <option value="branch" <?=$selectedType==='branch'?'selected':''?>>Selected branch (advanced)</option>
                </select>
            </div>
            <div class="mb-3" id="branch-wrap" <?=$selectedType==='branch'?'':'hidden'?>><label class="form-label" for="branch">Branch name</label><input class="form-control" id="branch" name="branch" value="<?=h($selectedBranch)?>" maxlength="100" placeholder="master"></div>
            <button class="btn btn-outline-primary">Check source</button>
        </form>
        <?php if ($sourceInfo): ?>
            <?php // #90: the confirm-and-install step belongs to the check above, so it renders directly under the Check source form in a red-bordered callout - the new area and its install button stay in view instead of hiding at the bottom of the page. ?>
            <div class="border border-danger-subtle rounded-3 p-3 mt-3" id="pending-install" role="region" aria-label="Pending update install">
                <h3 class="h6 text-danger">Install <?=h($sourceInfo['label'])?></h3>
                <p class="small muted">The updater changes only the application's allowlisted files. It never overwrites config.php or uploaded files, deletes files, executes SQL, or runs downloaded scripts as part of extraction. A private backup is created first. Make your own database backup before updating — the full backup download below is exactly that.</p>
                <form method="post" onsubmit="return confirm('Install this update now? Make sure you have a database backup.')"><?=csrf_field()?>
                    <input type="hidden" name="action" value="install_update">
                    <input type="hidden" name="source_type" value="<?=h($selectedType)?>">
                    <input type="hidden" name="branch" value="<?=h($selectedBranch)?>">
                    <input type="hidden" name="source_ref" value="<?=h($sourceInfo['ref'])?>">
                    <div class="mb-3"><label class="form-label" for="current_password">Current administrator password</label><input class="form-control" type="password" id="current_password" name="current_password" autocomplete="current-password" required></div>
                    <button class="btn btn-danger">Back up and install update</button>
                </form>
            </div>
        <?php endif; ?>
        <hr><h3 class="h6">Download a full backup</h3>
        <p class="small muted">One ZIP package with the complete application code (including <span class="font-monospace">config.php</span>), every uploaded attachment file and an SQL dump of the whole database — the restore point to keep before installing an update. The archive holds credentials, so keep the downloaded file safe; nothing is stored on the server.</p>
        <form method="post" class="mb-3" onsubmit="return confirm('Prepare and download the full backup ZIP now?')"><?=csrf_field()?>
            <input type="hidden" name="action" value="download_backup">
            <div class="mb-3"><label class="form-label" for="backup_password">Current administrator password</label><input class="form-control" type="password" id="backup_password" name="current_password" autocomplete="current-password" required></div>
            <button class="btn btn-outline-secondary">Download full backup (code, uploads, SQL dump)</button>
        </form>
        <hr><h3 class="h6">Upload a SQL migration</h3>
        <p class="small muted">A database change for this instance (requirement 1 of the upgrade packs, #59): upload a <span class="font-monospace">.sql</span> file (max 1 MB) and it is stored version-marked in <span class="font-monospace">migrations/</span> and applied immediately — recorded once, never re-run. Statements end at a semicolon that closes the line; write scripts re-runnable (<span class="font-monospace">IF [NOT] EXISTS</span> guards) because MySQL auto-commits DDL. Every pending file in <span class="font-monospace">migrations/</span> — uploaded or shipped with the code — also applies automatically on the first request after a deployment.</p>
        <form method="post" enctype="multipart/form-data" class="mb-3" onsubmit="return confirm('Upload and apply this migration now? Make sure you have a database backup.')"><?=csrf_field()?>
            <input type="hidden" name="action" value="upload_migration">
            <div class="mb-3"><input class="form-control" type="file" name="migration_file" accept=".sql" required></div>
            <div class="mb-3"><label class="form-label" for="migration_password">Current administrator password</label><input class="form-control" type="password" id="migration_password" name="current_password" autocomplete="current-password" required></div>
            <button class="btn btn-outline-primary">Upload and apply migration</button>
        </form>
        <hr><h3 class="h6">Apply an upgrade pack</h3>
        <p class="small muted">A pack upgrades this instance without GitHub. The ZIP carries <span class="font-monospace">pack.json</span> (<span class="font-monospace">previous_version</span> = the hash this instance must be at, <span class="font-monospace">new_version</span> = the hash it becomes), the patched or new application files under <span class="font-monospace">files/</span>, an optional <span class="font-monospace">deletions.json</span> (array of files to remove) and an optional <span class="font-monospace">migration.sql</span> that runs through the same migration engine the upload above uses (#68). The pack is accepted only when <span class="font-monospace">previous_version</span> matches this installation's recorded hash; <span class="font-monospace">config.php</span> and <span class="font-monospace">uploads/</span> are untouchable, the boot files can be replaced but never deleted, and everything the pack changes is backed up and rolled back when the pack fails.</p>
        <form method="post" enctype="multipart/form-data" class="row g-2 align-items-end" onsubmit="return confirm('Apply this upgrade pack now? Make sure you have a database backup.')"><?=csrf_field()?>
            <input type="hidden" name="action" value="apply_pack">
            <div class="col-md-5"><label class="form-label" for="pack_zip">Upgrade pack ZIP (max 20 MB)</label><input class="form-control" type="file" id="pack_zip" name="pack_zip" accept=".zip" required></div>
            <div class="col-md-3"><label class="form-label" for="pack_password">Current administrator password</label><input class="form-control" type="password" id="pack_password" name="current_password" autocomplete="current-password" required></div>
            <div class="col-md-2"><button class="btn btn-outline-primary">Validate and apply pack</button></div>
        </form>
        <p class="small muted mt-2">This installation is at version hash: <span class="font-monospace"><?=h(tb_pack_current_version_hash() ?? 'not recorded (version.json missing or empty)')?></span></p>
        <hr><h3 class="h6">Generate an upgrade pack</h3>
        <p class="small muted">Build a pack from this installation for another instance: the running tree is diffed against a base version (a commit SHA or a release tag of the <a href="https://github.com/gyulamad/task-board" target="_blank" rel="noopener">repository</a>), and the ZIP lands in the exact format the pack apply section above consumes — changed or added files under <span class="font-monospace">files/</span>, a <span class="font-monospace">deletions.json</span> for files that are gone, and the <span class="font-monospace">migrations/</span> scripts travel as files so the receiving instance's migration engine applies only the ones it is missing. The pack never carries <span class="font-monospace">config.php</span> or uploaded files; the receiving instance records the pack's <span class="font-monospace">new_version</span> (this installation's hash) when it applies.</p>
        <form method="post" class="row g-2 align-items-end" onsubmit="return confirm('Generate the upgrade pack ZIP now? This downloads the base version from GitHub and streams the pack.')"><?=csrf_field()?>
            <input type="hidden" name="action" value="generate_pack">
            <div class="col-md-4"><label class="form-label" for="base_version">Base version (commit SHA or release tag)</label><input class="form-control font-monospace" id="base_version" name="base_version" maxlength="100" placeholder="3b0e45f… (full commit SHA) or v1.2.3" required></div>
            <div class="col-md-3"><label class="form-label" for="generate_password">Current administrator password</label><input class="form-control" type="password" id="generate_password" name="current_password" autocomplete="current-password" required></div>
            <div class="col-md-2"><button class="btn btn-outline-primary">Generate pack ZIP</button></div>
        </form>
        <?php if ($migrationRows !== null): ?>
            <h3 class="h6">Migration state</h3>
            <div class="table-responsive"><table class="table table-sm table-bordered align-middle mb-3"><thead><tr><th scope="col">Version</th><th scope="col">File</th><th scope="col">Applied</th></tr></thead><tbody>
            <?php foreach ($migrationRows as $row): ?><tr><td class="font-monospace"><?=h($row['version'])?></td><td><?=h($row['file'])?></td><td><?php if ($row['applied_at'] !== null): ?><?=h($row['applied_at'])?><?php else: ?><span class="badge text-bg-warning text-dark">pending</span><?php endif; ?></td></tr><?php endforeach; ?>
            <?php if (!$migrationRows): ?><tr><td colspan="3" class="text-center muted py-3">No migration files yet. Pending scripts appear here before they run; the table fills as migrations apply.</td></tr><?php endif; ?>
            </tbody></table></div>
        <?php endif; ?>
    </div>
    <?php render_footer();
}
