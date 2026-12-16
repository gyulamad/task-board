<?php
declare(strict_types=1);

// Shared helper functions for the task board application.
// Extracted verbatim from index.php so they can be unit tested and reused
// by other entry points. No behavior change: these are the exact definitions
// that previously lived inline in index.php.

// #291: the markdown engine for description fields is Parsedown, the
// established single-file PHP markdown library, vendored with its MIT
// license (no composer runtime dependency added to the deploy).
require_once __DIR__ . '/Parsedown.php';

function h(?string $value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function user(): ?array { return $_SESSION['user'] ?? null; }
function is_admin(): bool { return user() && user()['role'] === 'admin'; }

/** #188 (manager user role): true when the signed-in account may manage the
 * workspace configuration - workflows, departments, projects, templates and
 * know-hows. An administrator passes (the manager tier never replaces the
 * admin one) and so does every account carrying the new role='manager' tier;
 * a plain user is the one shape refused. The single funnel the workspace
 * gates read, so a later dynamic-role migration (the #188 step-2 note)
 * re-points one function instead of every call site. */
function can_manage_workspace(): bool {
    $tbRole = user()['role'] ?? null;
    return $tbRole === 'admin' || $tbRole === 'manager';
}

/** #188: the administration predicate - is_admin() under its #188 funnel
 * name. The standing is_admin() sites keep their name (the semantics are
 * identical); new code reads this one so a future role refactor moves one
 * definition. */
function can_administer(): bool {
    return is_admin();
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf'] ?? '') . '">'; }
function verify_csrf(): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        // (#10) A POST whose body PHP dropped whole (post_max_size exceeded)
        // carries no fields at all - the token check would answer "Invalid
        // CSRF token." to a request that never carried one, and the oversize
        // upload would read as a lost one again. This exact shape - a body,
        // but no fields and no files - answers with the real reason instead:
        // a flash and a redirect back to where the POST came from.
        if (!isset($_POST['csrf']) && empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            flash('Upload rejected: the request exceeded the server POST size limit, so the whole request body was dropped and nothing was saved.');
            header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? '?page=kanban'));
            exit;
        }
        // (#58) A POST whose token no longer matches because the browser's
        // session was lost between requests is a lost form submission, not a
        // forgery: the liveness marker proves the board signed this browser
        // in, and the sign-in page must name the unsaved submission instead
        // of an opaque 403. An ALIVE session (user() set) that sends a wrong
        // token is still refused with the plain 403 - the marker only ever
        // widens the answer for a browser the board no longer knows.
        if (!user() && tb_alive_lost()) {
            header('Location: ?page=login&lost=2');
            exit;
        }
        http_response_code(403); exit('Invalid CSRF token.');
    }
}

/** #294: what a failed save's re-render puts back into the form fields. The
 * action dispatcher stashes the whole failed POST in $GLOBALS['TB_FAILED_POST']
 * when a validation error re-renders the page in the same request (no
 * redirect), and every create/edit form reads its text fields through here:
 * the posted value wins, the stored/default value keeps serving every plain
 * GET exactly as before. $rowId scopes the read to ONE row of a multi-row
 * page (the statuses list's inline edit_status rows all share the field names
 * 'name'/'sort_order'/'color' - without the id gate the failed row's values
 * would bleed into every sibling row). */
function tb_form_kept(string $key, string $default = '', ?int $rowId = null): string {
    $failed = $GLOBALS['TB_FAILED_POST'] ?? null;
    if (!is_array($failed)) return $default;
    if ($rowId !== null && (int)($failed['id'] ?? -1) !== $rowId) return $default;
    $v = $failed[$key] ?? null;
    return is_string($v) ? $v : $default;
}

/** #294: the array twin of tb_form_kept() - the posted multi-select values
 * (assignees, schedule assignees) come back as an id array while a failed
 * POST re-renders, null on any plain GET (the stored selection renders). */
function tb_form_kept_list(string $key): ?array {
    $failed = $GLOBALS['TB_FAILED_POST'] ?? null;
    if (!is_array($failed) || !array_key_exists($key, $failed)) return null;
    return array_values(array_filter((array)$failed[$key], fn($v): bool => is_scalar($v) && (string)$v !== ''));
}

/** #294: the checkbox twin of tb_form_kept(). A checkbox posts nothing when it
 * is unchecked, so "missing key" is only trustworthy INSIDE a failed POST -
 * which the $GLOBALS gate guarantees. On any plain GET the stored default
 * renders, exactly as before. */
function tb_form_kept_checked(string $key, bool $default = false, ?int $rowId = null): bool {
    $failed = $GLOBALS['TB_FAILED_POST'] ?? null;
    if (!is_array($failed)) return $default;
    if ($rowId !== null && (int)($failed['id'] ?? -1) !== $rowId) return $default;
    return array_key_exists($key, $failed);
}
/** Queues the one-shot confirmation ribbon render_header() shows on the next
 * page. The optional $class is appended to the div's classes so a special
 * flash can be marked in the markup (#129): the "Message sent." ribbon
 * carries tb-flash-message-sent, the hook the mobile stylesheet hides that
 * ribbon by - every other flash renders with the plain alert classes
 * everywhere. */
function flash(string $message, string $class = ''): void {
    $_SESSION['flash'] = $message;
    $_SESSION['flash_class'] = $class;
}
function redirect(string $url = '?'): never { header('Location: ' . $url); exit; }
/** #228 v2: the kanban drop's fetch path - the move answers IN PLACE. Echoes
 * one JSON object (the same message text the redirect round-trip would flash)
 * and stops before any page render, so the JS that sent the drop can move the
 * card, update the column counts and show the update message as a toast with
 * no pageload. Never queues a flash: a flash that outlives the fetch would
 * pop as a stale toast on some later navigation - the message rides the
 * response body instead. The no-JS path keeps flash()+redirect() untouched. */
function tb_send_json(array $payload): never {
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

/** The one-time token of the messenger send form (#87): the composer embeds
 * it as a hidden field and the send_message action consumes it on the first
 * accepted send, so an accidental double click on the chat send button
 * cannot insert the same text twice. Created on first render, rotated after
 * every accepted send. */
function tb_message_send_token(): string {
    if (!isset($_SESSION['message_send_token']) || !is_string($_SESSION['message_send_token']) || $_SESSION['message_send_token'] === '') {
        $_SESSION['message_send_token'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['message_send_token'];
}

/** Rotate the messenger send token (#87): called right after a message was
 * accepted, so a replayed submit - the second click of a double send - no
 * longer matches and is dropped instead of inserting a duplicate. */
function tb_message_send_token_rotate(): void {
    $_SESSION['message_send_token'] = bin2hex(random_bytes(16));
}

/** One chat bubble of the messenger thread (#94): the messages page and the
 * messages_more JSON feed render the exact same markup through this helper,
 * so an older page of the conversation looks identical to the initial one
 * and the HTML escaping stays on the server. Attachments (#94) render as
 * download links inside the bubble; the viewer is only ever served files of
 * a conversation they take part in (message_download checks it).
 * #166: with a PDO the body speaks the shared mention grammar - every
 * existing #task and @user token renders as its link (in the messenger the
 * user link opens the conversation, ?page=messages&u=ID - the user page
 * itself is admin-only), an unknown token stays the plain h() text it
 * always rendered; without a PDO the body keeps the exact pre-#166 h()
 * markup, so a caller that cannot supply the handle never changes shape. */
function tb_message_bubble(array $m, bool $mine, array $attachments = [], bool $canDelete = false, ?PDO $pdo = null): string {
    $inner = '';
    if ((string)($m['body'] ?? '') !== '') {
        $inner .= '<div class="prewrap">' . ($pdo instanceof PDO ? tb_render_mention_text($pdo, (string)$m['body'], 'messages') : h((string)$m['body'])) . '</div>';
    }
    foreach ($attachments as $a) {
        $inner .= '<div class="mt-1"><a class="badge text-bg-secondary text-decoration-none tb-chat-attachment" href="?page=message_download&amp;id=' . (int)$a['id'] . '" download title="Download attachment">' . h((string)$a['original_name']) . ' <span class="fw-normal">(' . number_format((int)$a['file_size'] / 1024, 1) . ' KB)</span></a></div>';
    }
    // #118: the absolute datetime renders once as before; the relative
    // suffix carries its epoch so the chat poll refreshes it in place (the
    // suffix grammar is deterministic from the epoch, the timezone and the
    // format stay exactly as rendered), and my bubbles carry the seen-status
    // hook the feed's seenUpTo keeps current without a page reload.
    $ts = (int)($m['created_at'] ?? 0);
    $sfx = tb_ago_suffix($m['created_at']);
    $when = $sfx === ''
        ? h(tb_dt($m['created_at']))
        : h(tb_dt($m['created_at'])) . ' (<span data-tb-ago-sfx data-tb-ago-ts="' . $ts . '">' . h($sfx) . '</span>)';
    // #122: the admin's per-message controls ride along on every rendered
    // bubble. The select checkbox stays bound to the thread-head bulk form
    // through the form= attribute, so bubbles appended by the live feed or
    // prepended by the older-pages feed join the very same delete form, and
    // the small button removes this one message on its own. A bubble without
    // the delete capability renders byte-identical to the pre-#122 markup.
    $controls = '';
    if ($canDelete) {
        $controls = '<div class="tb-chat-delrow">'
            . '<label class="tb-chat-delcheck"><input type="checkbox" name="ids[]" value="' . (int)$m['id'] . '" form="tb-chat-bulk-delete"> select</label>'
            . '<form method="post" class="tb-chat-delone" onsubmit="return confirm(\'Delete this message permanently?\')">' . csrf_field()
            . '<input type="hidden" name="action" value="delete_message"><input type="hidden" name="message_id" value="' . (int)$m['id'] . '">'
            . '<button class="btn btn-link text-danger p-0 tb-chat-delbtn">Delete</button></form></div>';
    }
    if ($mine) {
        return '<div class="d-flex justify-content-end mb-2" data-tb-msg-id="' . (int)$m['id'] . '"><div class="bg-primary text-white rounded-3 px-3 py-2 tb-chat-bubble" style="max-width:75%">' . $inner
            . '<div class="small mt-1" style="opacity:.75">' . $when . ' · <span data-tb-msg-status>' . ((int)$m['is_read'] ? 'Seen' : 'Sent') . '</span></div>' . $controls . '</div></div>';
    }
    return '<div class="d-flex justify-content-start mb-2" data-tb-msg-id="' . (int)$m['id'] . '"><div class="border rounded-3 px-3 py-2 tb-chat-bubble" style="max-width:75%">' . $inner
        . '<div class="small muted mt-1">' . $when . '</div>' . $controls . '</div></div>';
}

/** The attachments of a set of chat messages (#94), grouped by message id:
 * the messages page and the messages_more feed fetch them with one query
 * for exactly the messages they are about to render. */
function tb_message_attachments(PDO $pdo, array $messageIds): array {
    $grouped = [];
    $ids = array_values(array_unique(array_filter(array_map('intval', $messageIds))));
    if (!$ids) return $grouped;
    $in = implode(',', array_fill(0, count($ids), '?'));
    $s = $pdo->prepare('SELECT * FROM message_attachments WHERE message_id IN (' . $in . ') ORDER BY id');
    $s->execute($ids);
    foreach ($s->fetchAll() as $a) {
        $grouped[(int)$a['message_id']][] = $a;
    }
    return $grouped;
}

/** #122: the stored names of a set of messages' attachments, captured before
 * the delete cascades the rows away - the message_attachments FK is ON DELETE
 * CASCADE, so after the DELETE the files would be unreferenced orphans in
 * uploads/ (the same capture-first discipline the #38 task deletion uses). */
function tb_message_attachment_files(PDO $pdo, array $messageIds): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $messageIds))));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $s = $pdo->prepare('SELECT stored_name FROM message_attachments WHERE message_id IN (' . $in . ')');
    $s->execute($ids);
    return array_map('strval', $s->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * #122: hard-deletes the given chat messages. The attachment rows cascade
 * away with their message; the stored files are captured first and removed
 * with them, so a deleted message leaves nothing behind - no row, no file.
 * Returns the number of messages actually deleted.
 */
function tb_delete_messages(PDO $pdo, array $messageIds): int {
    $ids = array_values(array_unique(array_filter(array_map('intval', $messageIds), function ($v) { return $v > 0; })));
    if (!$ids) return 0;
    $files = tb_message_attachment_files($pdo, $ids);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $s = $pdo->prepare('DELETE FROM messages WHERE id IN (' . $in . ')');
    $s->execute($ids);
    $deleted = $s->rowCount();
    tb_unlink_stored_files($files);
    return $deleted;
}

/**
 * #122: the message ids of the open conversation - the pair ($me, $peer),
 * with peer 0 meaning the "Deleted user" orphan thread (#17). The whole-
 * conversation delete feeds exactly these ids into tb_delete_messages(), so
 * the thread the admin is looking at is what goes away, never anybody
 * else's conversations.
 */
function tb_conversation_message_ids(PDO $pdo, int $me, int $peer): array {
    if ($peer === 0) {
        $s = $pdo->prepare('SELECT id FROM messages WHERE (recipient_id=? AND sender_id IS NULL) OR (sender_id=? AND recipient_id IS NULL)');
        $s->execute([$me, $me]);
    } else {
        $s = $pdo->prepare('SELECT id FROM messages WHERE (sender_id=? AND recipient_id=?) OR (sender_id=? AND recipient_id=?)');
        $s->execute([$me, $peer, $peer, $me]);
    }
    return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * #151: the effective viewer of the messenger surfaces. An administrator may
 * open the messages page AS any other user ("view as"): the select on the
 * messages page stores the viewed id in the session, and every messenger
 * read model - the people list, the thread, the live feed, the older-pages
 * feed - then runs against that user exactly as the page would render for
 * them. The session is admin-gated on EVERY use (a plain user's session can
 * never carry it anywhere), the stored id is re-checked against the users
 * table (a user deleted mid-view falls back to the admin's own view and the
 * stale entry clears itself), and the admin's own id always reads as "not
 * viewing". Returns the signed-in user's own id when no view-as session is
 * active, so the pristine page's behaviour is untouched.
 */
function tb_messages_view_as_id(PDO $pdo): int {
    $me = (int)user()['id'];
    if (!is_admin()) return $me;
    $id = (int)($_SESSION['tb_view_as_id'] ?? 0);
    if ($id <= 0 || $id === $me) return $me;
    $s = $pdo->prepare('SELECT 1 FROM users WHERE id=?');
    $s->execute([$id]);
    if (!$s->fetchColumn()) {
        unset($_SESSION['tb_view_as_id']);
        return $me;
    }
    return $id;
}

/**
 * #151: the viewed user of an active view-as session, for the ribbon - the
 * persistent "messages are viewed as XY" notice with its one-click exit.
 * Null when the visitor is not an admin, stores nothing in their session,
 * or picked themselves (which is exactly "viewing as nobody").
 */
function tb_messages_view_as_user(PDO $pdo): ?array {
    $me = (int)user()['id'];
    if (!is_admin()) return null;
    $id = (int)($_SESSION['tb_view_as_id'] ?? 0);
    if ($id <= 0 || $id === $me) return null;
    $s = $pdo->prepare('SELECT id, display_name FROM users WHERE id=?');
    $s->execute([$id]);
    $row = $s->fetchAll();
    if (!$row) {
        unset($_SESSION['tb_view_as_id']);
        return null;
    }
    return ['id' => (int)$row[0]['id'], 'display_name' => (string)$row[0]['display_name']];
}

/**
 * The shared read model of the messenger's left pane (#114): the per-person
 * unread counts, the "Deleted user" orphan counters and the people rows in
 * the #94 activity order (newest conversation first, people never written to
 * last). The messages page renders its list from this model, and the
 * messages_live feed re-reads it on every poll, so a live refresh swaps in
 * exactly the picture a fresh page load would have drawn. $searchTerm
 * filters the people rows with the same literal-% discipline as everywhere
 * else (an empty term keeps the full list, which is what the feed wants).
 */
function tb_chat_people_model(PDO $pdo, int $me, string $searchTerm = ''): array {
    $unreadBySender = [];
    $ub = $pdo->prepare('SELECT sender_id, COUNT(*) c FROM messages WHERE recipient_id=? AND is_read=0 AND sender_id IS NOT NULL GROUP BY sender_id');
    $ub->execute([$me]);
    foreach ($ub->fetchAll() as $ubRow) $unreadBySender[(int)$ubRow['sender_id']] = (int)$ubRow['c'];
    $orphansUnread = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE recipient_id=? AND is_read=0 AND sender_id IS NULL');
    $orphansUnread->execute([$me]);
    $orphanUnread = (int)$orphansUnread->fetchAll(PDO::FETCH_COLUMN)[0];
    $orphansTotal = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE (recipient_id=? AND sender_id IS NULL) OR (sender_id=? AND recipient_id IS NULL)');
    $orphansTotal->execute([$me, $me]);
    $orphanTotal = (int)$orphansTotal->fetchAll(PDO::FETCH_COLUMN)[0];
    $orphanLastId = 0;
    if ($orphanTotal) {
        $ol = $pdo->prepare('SELECT MAX(id) FROM messages WHERE (recipient_id=? AND sender_id IS NULL) OR (sender_id=? AND recipient_id IS NULL)');
        $ol->execute([$me, $me]);
        $orphanLastId = (int)($ol->fetchAll(PDO::FETCH_COLUMN)[0] ?? 0);
    }
    $peopleConds = [];
    $peopleParams = [];
    $pq = trim($searchTerm);
    if ($pq !== '') {
        // The same |, %, _ escaping the task search uses, so a search for a
        // literal % or _ cannot turn into a wildcard scan.
        $term = str_replace(['|', '%', '_'], ['||', '|%', '|_'], $pq);
        $peopleConds[] = "display_name LIKE ? ESCAPE '|'";
        $peopleParams[] = '%' . $term . '%';
    }
    $peopleUnion = 'SELECT u.id, u.display_name, u.last_seen_at, u.logged_out, MAX(m.id) last_id FROM users u LEFT JOIN messages m ON (m.sender_id=u.id AND m.recipient_id=?) OR (m.recipient_id=u.id AND m.sender_id=?) WHERE u.id<>? GROUP BY u.id, u.display_name, u.last_seen_at';
    if ($orphanTotal) $peopleUnion .= ' UNION ALL SELECT 0, \'Deleted user\', NULL, 0, ' . $orphanLastId;
    $peopleList = tb_crud_list([
        'pdo' => $pdo,
        'table' => '(' . $peopleUnion . ') ppl',
        'select' => 'id, display_name, last_seen_at, logged_out, last_id',
        'where' => $peopleConds,
        // The union carries its own peer pair (twice) plus the self-exclusion
        // before the outer WHERE, so its parameters come first.
        'params' => array_merge([$me, $me, $me], $peopleParams),
        'sortColumns' => [
            'activity' => '(last_id IS NULL) ASC, last_id {dir}, (CASE WHEN id = 0 THEN 0 ELSE 1 END) ASC, display_name ASC, id ASC',
            'name' => 'display_name {dir}, (last_id IS NULL) ASC, last_id DESC, (CASE WHEN id = 0 THEN 0 ELSE 1 END) ASC, id ASC',
        ],
        'defaultSort' => 'activity',
        'defaultDir' => 'desc',
    ]);
    return [
        'unreadBySender' => $unreadBySender,
        'orphanUnread' => $orphanUnread,
        'orphanTotal' => $orphanTotal,
        'entries' => $peopleList['rows'],
        'page' => $peopleList['page'],
        'pages' => $peopleList['pages'],
    ];
}

/**
 * Renders the messenger people-list rows (#94 layout): one row per person -
 * or the "Deleted user" entry - carrying the activity indicator and the
 * unread badge, with the open conversation highlighted. Shared verbatim by
 * the messages page and the messages_live feed (#114), so a live refresh
 * swaps in exactly the markup a full page load would have rendered.
 */
function tb_chat_people_rows(array $entries, array $unreadBySender, int $orphanUnread, ?array $peer, string $chatPage): string {
    $html = '';
    foreach ($entries as $p) {
        $pid = (int)$p['id'];
        $isOrphan = $pid === 0;
        $html .= '<a class="d-flex justify-content-between align-items-center border-bottom py-2 text-decoration-none' . ($peer !== null && $pid === (int)$peer['id'] ? ' bg-primary-subtle fw-semibold' : '') . '" href="?page=' . $chatPage . '&u=' . $pid . '"><span>';
        if ($isOrphan) {
            $html .= 'Deleted user';
        } else {
            $html .= tb_user_with_activity($p);
        }
        $html .= '</span>';
        if ($isOrphan ? $orphanUnread : ($unreadBySender[$pid] ?? 0)) {
            $html .= '<span class="badge text-bg-danger">' . ($isOrphan ? $orphanUnread : $unreadBySender[$pid]) . '</span>';
        }
        $html .= '</a>';
    }
    return $html;
}

function history(PDO $pdo, int $taskId, string $event, string $details = ''): int {
    $s = $pdo->prepare('INSERT INTO task_history(task_id,user_id,event,details,created_at) VALUES(?,?,?,?,?)');
    $s->execute([$taskId, user()['id'], $event, $details, time()]);
    // The id is captured BEFORE the notification inserts below run on the
    // same connection - lastInsertId() follows the connection's last insert,
    // and #280's callers need the history row's id, not a notification's.
    $historyId = (int)$pdo->lastInsertId();
    // Notifications (#58): every event-level history row lands in the stream
    // of the task's assignees, minus whoever made the change. The per-field
    // audit rows written by history_change() deliberately stay silent, so one
    // task save pings each assignee exactly once.
    tb_notify_task_assignees($pdo, $taskId, (int)(user()['id'] ?? 0), $event, $historyId);
    // #280: the id of the event row just written - the mention notifications
    // attach to it, so a mentioned user's stream row opens the entry that
    // mentioned them. Every pre-#280 caller ignores the return value.
    return $historyId;
}

/** Full audit
 * field name and its from/to values verbatim (human-readable: status and
 * project names, task titles, assignee display names). The change details
 * page (?page=task_history&id=N) renders exactly that. */
function history_change(PDO $pdo, int $taskId, string $field, string $label, string $oldValue, string $newValue): void {
    $s = $pdo->prepare('INSERT INTO task_history(task_id,user_id,event,details,field,old_value,new_value,created_at) VALUES(?,?,?,?,?,?,?,?)');
    $s->execute([$taskId, user()['id'], 'Field changed', $label . ' changed', $field, $oldValue, $newValue, time()]);
}
function task_exists(PDO $pdo, int $id): bool {
    $s = $pdo->prepare('SELECT 1 FROM tasks WHERE id=?'); $s->execute([$id]); return (bool)$s->fetchColumn();
}

// ---- Shared data-access helpers -----------------------------------------------------------
// Small, single-purpose lookups that used to be copy-pasted as raw SQL across
// the pages. Keeping them here gives one place to read and unit test them.

/** Relationship link types allowed for tasks; mirrors the task_links ENUM in schema.sql. */
const TASK_BOARD_LINK_TYPES = [
    'blocks' => 'Blocks',
    'depends_on' => 'Depends on',
    'relates_to' => 'Relates to',
];

/**
 * How an existing link reads from the OTHER task's side: the link row is
 * created once (task_id -> related_task_id), but #238 renders it on both
 * tasks, so the mirror side needs the inverse phrasing. Keyed by the same
 * enum values; a type missing here would fall back to its raw value.
 */
const TASK_BOARD_LINK_INVERSE_TYPES = [
    'blocks' => 'Blocked by',
    'depends_on' => 'Depended on by',
    'relates_to' => 'Related to',
];

/** Number of registered accounts; used by the installer gate and login hint. */
function user_count(PDO $pdo): int {
    return (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
}

/** Full task row by id, or null when the task does not exist. */
function find_task(PDO $pdo, int $id): ?array {
    $s = $pdo->prepare('SELECT * FROM tasks WHERE id=?');
    $s->execute([$id]);
    $task = $s->fetch();
    return $task === false ? null : $task;
}

/** #65 (v4 item 10): a connector ticket carries an inbound origin - the
 * messenger account the requester wrote through (tasks.origin_account_id).
 * Only these tickets render the requester line and the send-to-requester
 * flags; a plain board ticket shows none of it. */
function task_is_connector(array $task): bool {
    return !empty($task['origin_account_id']);
}

/** #65: the requester line parts of a connector ticket: the account's name,
 * the external recipient (the mailbox or chat the sender wrote to) and the
 * sender's display name - each NULL-safe (the account FK is ON DELETE SET
 * NULL, so a deleted account keeps the address and the name). Unescaped
 * parts; the render helper escapes. */
function tb_task_requester(PDO $pdo, array $task): array {
    $accountName = null;
    if (task_is_connector($task)) {
        $a = $pdo->prepare('SELECT name FROM messenger_accounts WHERE id=?');
        $a->execute([(int)$task['origin_account_id']]);
        $row = $a->fetchColumn();
        $accountName = $row !== false ? (string)$row : null;
    }
    return [
        'account' => $accountName,
        'recipient' => (string)($task['origin_recipient'] ?? ''),
        'name' => (string)($task['origin_name'] ?? ''),
    ];
}

/** #65: the rendered requester line of a connector ticket (an empty string
 * on a plain ticket). Every part is escaped here - the origin fields carry
 * untrusted inbound content (spec v4 section 10). */
function tb_requester_line_html(PDO $pdo, array $task): string {
    if (!task_is_connector($task)) return '';
    $parts = tb_task_requester($pdo, $task);
    $who = $parts['name'] !== '' ? $parts['name'] : '(unnamed requester)';
    $via = $parts['account'] !== null ? $parts['account'] : 'a deleted account';
    $html = '<div class="small mt-1"><strong>Requester:</strong> ' . h($who);
    if ($parts['recipient'] !== '') $html .= ' <span class="muted">&lt;' . h($parts['recipient']) . '&gt;</span>';
    $html .= ' · <span class="muted">via ' . h($via) . '</span></div>';
    return $html;
}

/** #65: the send-to-requester flag a form posts: honored only on a connector
 * ticket - a crafted checkbox on a plain ticket stores plain content. */
function tb_requester_send_flag(array $task): int {
    return (task_is_connector($task) && !empty($_POST['send_to_requester'])) ? 1 : 0;
}

/** Full project row by id, or null when the project does not exist. */
function find_project(PDO $pdo, int $id): ?array {
    $s = $pdo->prepare('SELECT * FROM projects WHERE id=?');
    $s->execute([$id]);
    $project = $s->fetch();
    return $project === false ? null : $project;
}

function status_exists(PDO $pdo, int $id): bool {
    $s = $pdo->prepare('SELECT 1 FROM statuses WHERE id=?');
    $s->execute([$id]);
    return (bool)$s->fetchColumn();
}

function user_exists(PDO $pdo, int $id): bool {
    $s = $pdo->prepare('SELECT 1 FROM users WHERE id=?');
    $s->execute([$id]);
    return (bool)$s->fetchColumn();
}

function project_exists(PDO $pdo, int $id): bool {
    $s = $pdo->prepare('SELECT 1 FROM projects WHERE id=?');
    $s->execute([$id]);
    return (bool)$s->fetchColumn();
}

// ── Workflows (#187) ─────────────────────────────────────────────────────────

/** True when the id is a real workflow row; drives every save guard. */
function workflow_exists(PDO $pdo, int $id): bool {
    if ($id <= 0) return false;
    $s = $pdo->prepare('SELECT 1 FROM workflows WHERE id=?');
    $s->execute([$id]);
    return (bool)$s->fetchColumn();
}

/** Every workflow for pickers and the navbar/menu surfaces: the Workflows
 * page's drag-n-drop order (#38) - ORDER BY sort_order first (what the
 * list page renders and reorders), name then id as the tiebreak for rows
 * that share a position. Every select that offers workflows renders this
 * exact sequence, so the pickers never contradict the list page. */
function workflow_options(PDO $pdo): array {
    return $pdo->query('SELECT id,name FROM workflows WHERE ' . tb_workflow_visible_sql() . ' ORDER BY sort_order,name,id')->fetchAll();
}

/** #45: SQL condition (no placeholders) for the workflows the current user may
 * see: everything for an administrator, otherwise the non-WIP workflows plus
 * the user's own. $alias is the table alias with its trailing dot, e.g. 'w.'. */
function tb_workflow_visible_sql(string $alias = ''): string {
    if (can_manage_workspace()) return '1=1'; // #188: a manager sees the WIP builds too, like an administrator
    $uid = (int)(user()['id'] ?? 0);
    return '(' . $alias . 'wip=0 OR ' . $alias . 'created_by=' . $uid . ')';
}

/** #45: true when the current user may see this workflow row (null = false). */
function workflow_visible(?array $workflow): bool {
    if (!$workflow) return false;
    return (int)($workflow['wip'] ?? 0) === 0 || workflow_can_manage($workflow);
}

/** #45: the task form's workflow options - the visible ones plus the task's
 * own current workflow, so editing a task scoped to a WIP workflow never
 * silently un-scopes it. #52 (AC4) adds the department assignment scope: an
 * administrator sees every workflow, a non-admin user sees only the
 * workflows of the departments they are assigned to (a department-less
 * workflow belongs to no department, so it shows to administrators only).
 * The task's own workflow stays selectable while editing it, whatever the
 * assignment - the form must render and re-save the value it carries. */
function workflow_options_for_task(PDO $pdo, int $currentId): array {
    $rows = workflow_options($pdo);
    if (!can_manage_workspace()) { // #188: managers see every workflow on the task form, like administrators
        $mine = user_department_ids($pdo);
        if (!$mine) {
            $rows = [];
        } else {
            $ph = implode(',', array_fill(0, count($mine), '?'));
            $s = $pdo->prepare("SELECT id FROM workflows WHERE department_id IN ($ph)");
            $s->execute($mine);
            $allowed = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
            $rows = array_values(array_filter($rows, fn(array $row): bool => in_array((int)$row['id'], $allowed, true)));
        }
    }
    if ($currentId > 0 && !in_array($currentId, array_map('intval', array_column($rows, 'id')), true)) {
        $s = $pdo->prepare('SELECT id,name FROM workflows WHERE id=?');
        $s->execute([$currentId]);
        if ($cur = $s->fetch()) $rows[] = $cur;
    }
    return $rows;
}

// ---- WIP workflow move gating (#186) --------------------------------------------------------
// The task board's status-move surfaces refuse the statuses of a WIP workflow
// for everybody but the administrators and the workflow's creator (the #45
// visibility rule, extended from seeing to moving): a workflow that is still
// being built is invisible on the lists and pickers, so its statuses accept
// no fresh task and no crafted move either. The one carve-out is the #186
// AC2 pair: a task already holding such a status stays editable - the
// UNCHANGED workflow+status pair re-saves, whatever user opens the form.

/** #186: the workflow ids that are WIP-hidden from the current user - wip=1
 * rows the user may not manage (workflow_can_manage: an administrator sees
 * everything, a workflow's creator keeps full reach on their own build).
 * One query per request, cached in $GLOBALS (the request-scoped idiom - a
 * function-level static cache would go stale across the suite's per-test
 * database resets). */
function tb_wip_hidden_workflow_ids(PDO $pdo): array {
    if (can_manage_workspace()) return []; // #188: a manager reaches every WIP build, like an administrator
    if (!array_key_exists('TB_WIP_HIDDEN_WORKFLOW_IDS', $GLOBALS)) {
        $uid = (int)(user()['id'] ?? 0);
        $s = $pdo->prepare('SELECT id FROM workflows WHERE wip=1 AND created_by <> ?');
        $s->execute([$uid]);
        $GLOBALS['TB_WIP_HIDDEN_WORKFLOW_IDS'] = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
    }
    return $GLOBALS['TB_WIP_HIDDEN_WORKFLOW_IDS'];
}

/** #186: the status ids whose owning workflow is WIP-hidden from the current
 * user (tb_wip_hidden_workflow_ids). One join per request, cached the same
 * way. */
function tb_wip_hidden_status_ids(PDO $pdo): array {
    $hiddenWorkflows = tb_wip_hidden_workflow_ids($pdo);
    if (!$hiddenWorkflows) return [];
    if (!array_key_exists('TB_WIP_HIDDEN_STATUS_IDS', $GLOBALS)) {
        $ph = implode(',', array_fill(0, count($hiddenWorkflows), '?'));
        $s = $pdo->prepare('SELECT status_id FROM workflow_statuses WHERE workflow_id IN (' . $ph . ')');
        $s->execute($hiddenWorkflows);
        $GLOBALS['TB_WIP_HIDDEN_STATUS_IDS'] = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
    }
    return $GLOBALS['TB_WIP_HIDDEN_STATUS_IDS'];
}

/** #186 (AC3): true when the current user may move a task into $statusId.
 * A status of a WIP-hidden workflow is refused for a non-admin non-manager -
 * with the one AC2 carve-out: the task's own UNCHANGED workflow+status pair
 * (the task already holds exactly this status inside exactly this workflow)
 * re-saves, so the parked task's form never locks. */
function tb_status_move_allowed(PDO $pdo, int $statusId, array $task): bool {
    if (!in_array($statusId, tb_wip_hidden_status_ids($pdo), true)) return true;
    $ownWorkflowId = (int)($task['workflow_id'] ?? 0);
    return $ownWorkflowId > 0 && (int)($task['status_id'] ?? 0) === $statusId && workflow_has_status($pdo, $ownWorkflowId, $statusId);
}

/** #186 (AC1): filters a status option list down to what the current user
 * may move a task into - the statuses of WIP-hidden workflows leave the
 * list on every status-move surface (the render-side half of the guard; the
 * server refuses the crafted rest). $keepStatusId stays offered when given:
 * the task's own current status rides the AC2 carve-out, so the unchanged
 * pair always re-saves. Rows keep their input shape; the appended keep row
 * carries the id/name pair the option renderers read. */
function tb_wip_filter_status_options(PDO $pdo, array $rows, int $keepStatusId = 0): array {
    $hidden = tb_wip_hidden_status_ids($pdo);
    if (!$hidden) return $rows;
    $rows = array_values(array_filter($rows, static fn(array $row): bool => !in_array((int)($row['id'] ?? 0), $hidden, true)));
    if ($keepStatusId > 0 && !in_array($keepStatusId, array_map(static fn(array $row): int => (int)($row['id'] ?? 0), $rows), true)) {
        $tbCur = $pdo->prepare('SELECT id, name FROM statuses WHERE id=?');
        $tbCur->execute([$keepStatusId]);
        $tbCurRow = $tbCur->fetch();
        $tbCur->closeCursor(); // the #281 discipline: a held cursor blocks the next HTTP request's write
        if ($tbCurRow) $rows[] = ['id' => (int)$tbCurRow['id'], 'name' => (string)$tbCurRow['name']];
    }
    return $rows;
}

/** #52: replace-all save of a user's department assignment (the admin user
 * create/edit forms). Ids are validated - an unknown department id is
 * refused before any write. */
function tb_user_departments_save(PDO $pdo, int $userId, array $posted): void {
    $ids = array_values(array_unique(array_filter(array_map('intval', $posted), fn(int $v): bool => $v > 0)));
    foreach ($ids as $did) {
        $s = $pdo->prepare('SELECT 1 FROM departments WHERE id=?');
        $s->execute([$did]);
        if (!$s->fetchColumn()) throw new RuntimeException('Invalid department pick.');
    }
    $pdo->prepare('DELETE FROM user_departments WHERE user_id=?')->execute([$userId]);
    $ins = $pdo->prepare('INSERT INTO user_departments(user_id,department_id) VALUES(?,?)');
    foreach ($ids as $did) $ins->execute([$userId, $did]);
}

/** #52 (AC4): the department ids assigned to the current user - the task
 * create/edit forms scope to it. Administrators are not filtered by this
 * (the callers check is_admin() first); an empty array means no assignment,
 * so a non-admin sees no department-scoped options. Queried per call: the
 * assignment can change through the very request that renders the form
 * (the user forms save + re-render), so a request-level cache would go stale. */
function user_department_ids(PDO $pdo): array {
    $uid = (int)(user()['id'] ?? 0);
    if ($uid <= 0) return [];
    $s = $pdo->prepare('SELECT department_id FROM user_departments WHERE user_id=?');
    $s->execute([$uid]);
    return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
}

/* ---- Worker pool predefined (#147 WP-T1): the user scope rows --------------
 * The four optional per-user scope sets (department / project / workflow /
 * status) the auto worker pool resolves through (WP-T2's tb_status_pool).
 * Rows are OPT-IN: no rows for a (user, scope_type) pair means "all" for
 * that type - the semantics hold without any seed data, so the save helpers
 * only ever write what the form picked and never backfill the rest. The
 * scope_id column has no database-level FK (one column, four parent tables
 * - mixed-type foreign keys are not expressible), so the target table is
 * enforced HERE on every write and the delete paths sweep their scope rows
 * out through tb_user_scope_cleanup. */

const USER_SCOPE_TYPES = ['department', 'project', 'workflow', 'status'];

/** The scope rows of one user for one type, int ids ascending - the user
 * edit form's pre-selected state and the pool resolution's per-user read. */
function user_scope_ids(PDO $pdo, int $userId, string $type): array {
    if (!in_array($type, USER_SCOPE_TYPES, true)) throw new RuntimeException('Unknown scope type.');
    $s = $pdo->prepare('SELECT scope_id FROM user_scopes WHERE user_id=? AND scope_type=? ORDER BY scope_id');
    $s->execute([$userId, $type]);
    return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
}

/** Every scope row of one user grouped by type - the user edit form renders
 * all four sets from one read. */
function tb_user_scopes(PDO $pdo, int $userId): array {
    $out = array_fill_keys(USER_SCOPE_TYPES, []);
    $s = $pdo->prepare("SELECT scope_type, scope_id FROM user_scopes WHERE user_id=? ORDER BY scope_type, scope_id");
    $s->execute([$userId]);
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $type = (string)$row['scope_type'];
        if (in_array($type, USER_SCOPE_TYPES, true)) $out[$type][] = (int)$row['scope_id'];
    }
    return $out;
}

/** Replace-all save of one user's scope rows for one type, in one
 * transaction. An absent or empty pick clears the type's rows - the "empty
 * = all" state is the absence of rows, never a stored marker. Every posted
 * id is validated against its target table before any write (the helpers
 * enforce what the mixed-type FK cannot): an unknown department/project/
 * workflow/status id is refused with the same friendly RuntimeException
 * the #52 department save uses, and nothing is written. Duplicates collapse;
 * the PK (user_id, scope_type, scope_id) would refuse them anyway. */
function set_user_scopes(PDO $pdo, int $userId, string $type, array $posted): void {
    if (!in_array($type, USER_SCOPE_TYPES, true)) throw new RuntimeException('Unknown scope type.');
    $table = ['department' => 'departments', 'project' => 'projects', 'workflow' => 'workflows', 'status' => 'statuses'][$type];
    $ids = array_values(array_unique(array_filter(array_map('intval', $posted), fn(int $v): bool => $v > 0)));
    foreach ($ids as $sid) {
        $s = $pdo->prepare("SELECT 1 FROM $table WHERE id=?");
        $s->execute([$sid]);
        if (!$s->fetchColumn()) throw new RuntimeException('Invalid ' . $type . ' pick.');
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM user_scopes WHERE user_id=? AND scope_type=?')->execute([$userId, $type]);
        $ins = $pdo->prepare('INSERT INTO user_scopes(user_id,scope_type,scope_id) VALUES(?,?,?)');
        foreach ($ids as $sid) $ins->execute([$userId, $type, $sid]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Delete-path sweep (#147 WP-T1): removes the scope rows pointing at a
 * removed department / project / workflow / status. Every delete path of
 * the four target tables calls this right after its own delete, so a scope
 * row can never outlive its target (the user FK cascade only covers the
 * user side). */
function tb_user_scope_cleanup(PDO $pdo, string $type, int $id): void {
    if (!in_array($type, USER_SCOPE_TYPES, true) || $id <= 0) return;
    $pdo->prepare('DELETE FROM user_scopes WHERE scope_type=? AND scope_id=?')->execute([$type, $id]);
}

/** #52 (AC4): the departments the current user may pick on the task forms -
 * every department for an administrator, the assigned ones for a non-admin
 * (none without an assignment). */
function task_form_departments(PDO $pdo): array {
    $rows = all_departments($pdo);
    if (is_admin()) return $rows;
    $mine = user_department_ids($pdo);
    if (!$mine) return [];
    return array_values(array_filter($rows, fn(array $d): bool => in_array((int)$d['id'], $mine, true)));
}

/** #52 (AC4): the statuses the current user may pick on the task forms. A
 * workflow always owns a task's status, so the list is the statuses of the
 * visible workflows: every workflow for an administrator, the assigned
 * departments' workflows for a non-admin. The task's own status stays
 * selectable while editing, whatever the assignment. */
function task_form_statuses(PDO $pdo, int $currentStatusId): array {
    $rows = all_statuses($pdo);
    if (is_admin()) return $rows;
    $mine = user_department_ids($pdo);
    $visible = [];
    if ($mine) {
        $ph = implode(',', array_fill(0, count($mine), '?'));
        $s = $pdo->prepare("SELECT ws.status_id FROM workflow_statuses ws
            JOIN workflows w ON w.id = ws.workflow_id
            WHERE w.department_id IN ($ph)");
        $s->execute($mine);
        $visible = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
    }
    if ($currentStatusId > 0) $visible[] = $currentStatusId;
    $rows = array_values(array_filter($rows, fn(array $st): bool => in_array((int)$st['id'], $visible, true)));
    // #186: the edit form's select is a status-move surface - the statuses of
    // WIP-hidden workflows leave the list for a non-admin non-manager (AC1).
    // The task's own current status stays offered whatever it rides (AC2 -
    // the unchanged pair re-saves), so the form always renders and re-saves
    // the value it carries.
    $tbWipHidden = tb_wip_hidden_status_ids($pdo);
    if ($tbWipHidden) {
        $rows = array_values(array_filter($rows, fn(array $st): bool => !in_array((int)$st['id'], $tbWipHidden, true)));
        if ($currentStatusId > 0 && !in_array($currentStatusId, array_map(fn(array $st): int => (int)$st['id'], $rows), true)) {
            foreach (all_statuses($pdo) as $tbWipSt) {
                if ((int)$tbWipSt['id'] === $currentStatusId) { $rows[] = $tbWipSt; break; }
            }
        }
    }
    return $rows;
}

/* #295: the department -> workflow -> status scope chain. The report: every
 * workflow-status select (task create/edit/quick change, the task/kanban/
 * waterflow filters) shows ALL the statuses of EVERY workflow of every
 * department, which is unreadable once two workflows carry same-named
 * statuses. The fix renders the hierarchy INTO the markup - every status
 * option carries which workflow (and which department) owns it, every
 * workflow option carries its department - and ONE shared script chains the
 * picks: a department narrows the workflows, a workflow narrows the
 * statuses, and with nothing picked the status list offers only the
 * PARENTLESS statuses (the classic board - the back-compat branch the task
 * text pins; deprecated for the mandatory parents hierarchy). The server
 * side never changed: the #187/#268 save guards remain the enforcement, the
 * narrowing is a render-side courtesy that degrades to today's full list
 * without JS. */

/** The per-request scope map: which workflow owns which status (0..1 owner
 * since the #268 UNIQUE index) and which department owns which workflow (0 =
 * no department). The $GLOBALS idiom, not a function static: the suite
 * shares one process across per-test database resets. */
function tb_status_scope_map(PDO $pdo): array {
    if (!isset($GLOBALS['tb_status_scope_map'])) {
        $wfByStatus = $deptByWf = [];
        foreach ($pdo->query('SELECT workflow_id,status_id FROM workflow_statuses') as $r) {
            $wfByStatus[(int)$r['status_id']][] = (int)$r['workflow_id'];
        }
        foreach ($pdo->query('SELECT id,COALESCE(department_id,0) AS d FROM workflows') as $r) {
            $deptByWf[(int)$r['id']] = (int)$r['d'];
        }
        $GLOBALS['tb_status_scope_map'] = ['wf' => $wfByStatus, 'dept' => $deptByWf];
    }
    return $GLOBALS['tb_status_scope_map'];
}

/** The scope attribute a WORKFLOW option carries: which department owns it
 * ('0' = none - the department-less workflows stay the classic group). */
function tb_workflow_dept_attr(array $scopeMap, int $workflowId): string {
    return ' data-dept="' . (string)($scopeMap['dept'][$workflowId] ?? 0) . '"';
}

/** The scope attributes a STATUS option carries on surfaces without a
 * workflow select beside it (the filter card): the owning workflow plus that
 * workflow's department, so the chain script never needs a DOM lookup.
 * Parentless statuses carry neither attribute - the script's parentless
 * branch is exactly the empty data-wf. The task form's status options keep
 * their bare data-wf shape (the #187 pins assert that exact markup) and
 * resolve the department through the workflow options beside them. */
function tb_status_scope_attrs(array $scopeMap, int $statusId): string {
    $owners = $scopeMap['wf'][$statusId] ?? [];
    if (!$owners) return '';
    $wf = (int)$owners[0];
    return ' data-wf="' . (string)$wf . '" data-dept="' . (string)($scopeMap['dept'][$wf] ?? 0) . '"';
}

/** The ONE scope-chain script every department/workflow/status trio runs
 * on: the department pick narrows the workflow options, the workflow pick
 * narrows the status options, and with nothing picked the classic state is
 * surface-split (#305): the task form's single-select status offers every
 * status (the classic board's own grammar - the #295 parentless-only
 * branch made a classic ticket in a parented status uncreatable), while
 * the multi-select filters keep the parentless narrowing (the #295
 * delivered view aid). Multi-select pickers (the filters) never lose a
 * picked value: an option the narrowing would drop stays enabled while it
 * is selected, so it still rides the form submit - only the UNPICKED
 * noise disappears. Single-select pickers keep the #187 contract ONLY when
 * the workflow select itself changed (#295 round 2, the UAT verdict on the
 * shipped v1): a picked option the narrowing hides must not ride along -
 * the workflow falls back to none and the status jumps to the first
 * visible one the scope actually offers. A DEPARTMENT pick is a viewing
 * aid (the task form's scope select is not even named) - it never mutates
 * the real workflow/status fields: the pass keeps the picked options
 * enabled and selected (the protectPicked semantics the multi-select
 * filters already have) so a bare save can never silently move a task,
 * and only narrows what the visitor still gets to pick. No native popup,
 * no focus move anywhere (the #237 page-wide contract). */
function tb_scope_chain_script(): string {
    $js = <<<'HTML'
(function(){
'use strict';
if (window.TBScopeChain) return;
window.TBScopeChain = 1;
function pickedValues(sel){
  return sel ? Array.prototype.slice.call(sel.selectedOptions).map(function(o){ return o.value; }).filter(Boolean) : [];
}
function narrow(sel, okFn, protectPicked){
  Array.prototype.slice.call(sel.options).forEach(function(o){
    if(!o.value) return;
    var ok = okFn(o);
    o.hidden = !ok && (!protectPicked || !o.selected);
    o.disabled = !ok && (!protectPicked || !o.selected);
  });
}
function applyForm(form, initial, trigger){
  var dept = form.querySelector('[data-tb-scope="department"]');
  var wf = form.querySelector('[data-tb-scope="workflow"]');
  var st = form.querySelector('[data-tb-scope="status"]');
  if (!st) return;
  // #143: the reverse derivation - the chain reads BACK from the picks.
  // A workflow pick moves an UNNAMED department select (the task form's
  // scope helper is a viewing aid and never submits; named department
  // selects - the messenger account's - are never overridden). A status
  // pick with NO workflow chosen derives the workflow from the status's
  // own owner (data-wf, exactly one member - a shared parented status
  // stays put), and the derived workflow drives the department on the
  // SAME pass. An explicit workflow pick is never replaced. Both rules
  // also run on the LOAD pass (scan(true,null)) so a clone or URL
  // prefilled form shows the synced scope without user input (AC5); a
  // load pass derives from an explicitly marked (server-rendered
  // `selected`) status only, never from the browser's silent
  // first-option default on a fresh form.
  if (wf && !wf.multiple && dept && !dept.name && (initial || trigger === wf)) {
    var wopt = wf.options[wf.selectedIndex];
    var wdept = (wopt && wopt.value) ? (wopt.getAttribute('data-dept') || '') : '';
    // The aid is written only when the value EXISTS among its options - a
    // department-less workflow carries data-dept="0" (the
    // tb_workflow_dept_attr fallback shape) and a workflow with no
    // department attribute yields '', and writing either to an aid that
    // does not carry the matching option would leave it blank
    // (selectedIndex -1). A value the aid does not carry leaves the pick
    // untouched (AC1 clause 2).
    if (wdept && dept.querySelector('option[value="' + wdept + '"]') && dept.value !== wdept) dept.value = wdept;
  }
  if (st && !st.multiple && wf && !wf.multiple && !wf.value && (initial || trigger === st)) {
    var sopt = st.options[st.selectedIndex];
    var marked = initial ? !!(sopt && sopt.hasAttribute('selected')) : !!(sopt && sopt.value);
    var owners = ((sopt && sopt.value) ? (sopt.getAttribute('data-wf') || '') : '').split(' ').filter(Boolean);
    if (marked && owners.length === 1) {
      wf.value = owners[0];
      if (dept && !dept.name) {
        var dopt = wf.querySelector('option[value="' + owners[0] + '"]');
        var ddept = (dopt && dopt.value) ? (dopt.getAttribute('data-dept') || '') : '';
        // The same option-exists guard as the workflow branch: a value the
        // aid does not carry (the data-dept="0" fallback, an absent
        // attribute) leaves the pick untouched instead of blanking it.
        if (ddept && dept.querySelector('option[value="' + ddept + '"]') && dept.value !== ddept) dept.value = ddept;
      }
    }
  }
  var depts = pickedValues(dept);
  var wfs = pickedValues(wf);
  var multiWf = !!wf && wf.multiple;
  var rescoping = !!(wf && trigger === wf);
  if (wf) {
    narrow(wf, function(o){
      return !depts.length || depts.indexOf(o.getAttribute('data-dept') || '0') >= 0;
    }, multiWf || !rescoping);
    if (!multiWf && rescoping) {
      var wpicked = wf.options[wf.selectedIndex];
      if (wpicked && wpicked.value && wpicked.hidden) { wf.value = ''; wfs = []; }
    }
  }
  narrow(st, function(o){
    var members = (o.getAttribute('data-wf') || '').split(' ').filter(Boolean);
    if (wfs.length) {
      return members.some(function(m){ return wfs.indexOf(m) >= 0; });
    }
    if (depts.length) {
      // The status's department: its own data-dept when the surface renders
      // it, else resolved through the workflow option beside the status.
      var sdept = o.getAttribute('data-dept');
      if (sdept === null && wf && members.length) {
        var wopt = wf.querySelector('option[value="' + members[0] + '"]');
        sdept = wopt ? (wopt.getAttribute('data-dept') || '0') : '';
      }
      return !members.length || (sdept !== null && depts.indexOf(sdept) >= 0);
    }
    // #305: the classic state is surface-split. On the task form (the
    // single-select status of create/edit) nothing picked offers EVERY
    // status - the classic board renders every status's column, the #187
    // server guard accepts a classic task holding any status, and a
    // classic ticket in a parented status (TODO on this board's data)
    // must be creatable. The multi-select FILTERS keep the #295 narrowing
    // (their nothing-picked state is the delivered view aid, unchanged).
    return st.multiple ? !members.length : true;
  }, st.multiple || initial || !rescoping);
  if (!st.multiple && rescoping) {
    var firstVisible = '';
    Array.prototype.slice.call(st.options).forEach(function(o){
      if (o.value && !o.hidden && !firstVisible) firstVisible = o.value;
    });
    var spicked = st.options[st.selectedIndex];
    if (spicked && spicked.hidden && firstVisible) st.value = firstVisible;
  }
}
function scan(initial, trigger){
  Array.prototype.slice.call(document.querySelectorAll('form')).forEach(function(form){
    if (form.querySelector('[data-tb-scope="status"]')) applyForm(form, initial, trigger || null);
  });
}
function bind(){
  scan(true, null);
  // #143 AC2: the STATUS scope select is a wired trigger too - a status
  // pick fires the same scan pass, which is what makes the status->workflow
  // derivation above reachable (the v1 wired the department and workflow
  // selects only, so the derivation branch could never run).
  Array.prototype.slice.call(document.querySelectorAll('[data-tb-scope="department"],[data-tb-scope="workflow"],[data-tb-scope="status"]')).forEach(function(sel){
    sel.addEventListener('change', function(){ scan(false, sel); });
  });
}
if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', bind); } else { bind(); }
})();
HTML;
    return '<script>' . $js . '</script>';
}
/** The #270 round-2 repopulation script for the filter card's single workflow
 * select (#295 round 2, extracted from the card markup so the pins can read
 * it). The shipped v1 rebuilt the options WITHOUT their data-dept scope
 * attribute, so the first department pick re-rendered every workflow option
 * scope-less and the chain script (which runs after this on the same change
 * event) disabled all of them - the picked department's own workflow
 * included - and a department pick could never be combined with a workflow
 * pick on any filter card (the UAT's Defect 2). The rebuild now re-attaches
 * data-dept on every option (department-less = '0', the tb_workflow_dept_attr
 * shape) and renders the FULL tagged list: the picked workflow survives the
 * rebuild and the chain script's dept pass hides only the unpicked noise
 * with the same protectPicked semantics the multi-select filters use, so a
 * picked value still rides the submit. */
function tb_workflow_rebuild_script(): string {
    $js = <<<'HTML'
(function(){
var dept=document.getElementById('filter-department');
var wf=document.getElementById('filter-workflow');
if(!dept||!wf)return;
var all=[];
try{all=JSON.parse(wf.getAttribute('data-tb-workflow-options')||'[]');}catch(e){all=[];}
var rebuild=function(){
    // The picked values the rebuild must re-mark: a multi select (the kanban
    // board picker, #50) keeps EVERY picked option through the rebuild, a
    // single select keeps its one pick or falls back to the empty value -
    // the same survive-the-rebuild rule both shapes had before.
    var prev=[];
    for(var p=0;p<wf.options.length;p++){if(wf.options[p].selected&&wf.options[p].value)prev.push(wf.options[p].value);}
    wf.innerHTML='';
    if(!wf.multiple){
    var ph=document.createElement('option');
    ph.value='';
    ph.textContent=__TB_ALL_WORKFLOWS__;
    wf.appendChild(ph);
    }
    for(var i=0;i<all.length;i++){
        var o=document.createElement('option');
        o.value=String(all[i].id);
        o.textContent=all[i].label;
        o.setAttribute('data-dept',(all[i].department_id===null||all[i].department_id===undefined)?'0':String(all[i].department_id));
        wf.appendChild(o);
    }
    for(var j=0;j<wf.options.length;j++){if(prev.indexOf(wf.options[j].value)>=0)wf.options[j].selected=true;}
    if(!prev.length&&!wf.multiple)wf.value='';
};
dept.addEventListener('change',rebuild);
})();
HTML;
    // #52: the short echo cannot ride the nowdoc - it rendered literally
    // (a stray close-tag artifact on the page and a dead script block),
    // so the JSON literal is spliced in here instead.
    return '<script>' . str_replace('__TB_ALL_WORKFLOWS__', json_encode('All workflows', JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT), $js) . '</script>';
}
/** Every workflow with the department it is filed under (#244): the option
 * list of the #270 round-2 workflow filter. The filter is a single select
 * whose options follow the picked departments, so each option must carry
 * its department id (null = department-less) for the server-side scoping
 * and for the client-side dynamic repopulation. The Workflows page's
 * drag-n-drop order (#38), like the picker above, so the two lists never
 * disagree on an option's position - the server render and the live
 * repopulation JSON ride the same sequence. */
function workflow_options_with_departments(PDO $pdo): array {
    return $pdo->query('SELECT id,name,department_id FROM workflows WHERE ' . tb_workflow_visible_sql() . ' ORDER BY sort_order,name,id')->fetchAll();
}

// ── Shared drag & drop row ordering (#156 statuses, #220 workflows) ─────────

/**
 * The keyboard / assistive-technology alternative to a drag & drop grip
 * (task #229): every list that reorders through the shared engine also
 * renders one small up/down form pair per row, so users who cannot drag
 * (keyboard-only, motor impairment, a browser where the HTML5 gesture
 * misbehaves) can still reposition a row. DRY over the pattern the
 * workflow edit page's kanban status table shipped first: the pair submits
 * the page's EXISTING reorder action with the visible id order and the row
 * moved one step - the same renumber contract as the drop
 * (tb_apply_row_order), no new endpoint, no new client script. Both buttons
 * always render (a move at the edge submits the unchanged order, exactly
 * like the edit page's arrows do).
 *
 * $action is the reorder action name ('reorder_workflows',
 * 'move_kanban_task'), $orderedIds the ids in the list's current display
 * order, $rowId the row the pair belongs to, $label the row's name for the
 * accessible labels. Returns '' when the row is not part of the list.
 *
 * $extraFields (task #229 round 2, the kanban card reuse): additional hidden
 * fields the target action reads besides order[] - the board move posts the
 * moved task's id and the target column's status_id. Without it the output
 * is byte-identical to the list pairs the #229 v1 shipped.
 */
function tb_reorder_arrow_forms(string $action, array $orderedIds, int $rowId, string $label, array $extraFields = []): string {
    $ids = array_map('intval', $orderedIds);
    $pos = array_search($rowId, $ids, true);
    if ($pos === false) return '';
    $orderField = static function (array $order): string {
        return implode('', array_map(static fn(int $id): string => '<input type="hidden" name="order[]" value="' . $id . '">', $order));
    };
    $extraHtml = '';
    foreach ($extraFields as $fName => $fValue) {
        $extraHtml .= '<input type="hidden" name="' . h((string)$fName) . '" value="' . h((string)$fValue) . '">';
    }
    $up = $ids;
    if ($pos > 0) [$up[$pos - 1], $up[$pos]] = [$up[$pos], $up[$pos - 1]];
    $down = $ids;
    if ($pos < count($ids) - 1) [$down[$pos + 1], $down[$pos]] = [$down[$pos], $down[$pos + 1]];
    return '<form method="post" class="d-inline" onsubmit="if(window.TBDragReload){TBDragReload.submit(this);return false;}">' . csrf_field()
        . '<input type="hidden" name="action" value="' . h($action) . '">' . $extraHtml . $orderField($up)
        . '<button class="btn btn-sm btn-outline-secondary" title="Move up" aria-label="Move ' . h($label) . ' up">&uarr;</button></form>'
        . '<form method="post" class="d-inline" onsubmit="if(window.TBDragReload){TBDragReload.submit(this);return false;}">' . csrf_field()
        . '<input type="hidden" name="action" value="' . h($action) . '">' . $extraHtml . $orderField($down)
        . '<button class="btn btn-sm btn-outline-secondary" title="Move down" aria-label="Move ' . h($label) . ' down">&darr;</button></form>';
}

// ---- Drag reload continuity (#2) ---------------------------------------------
// Every drag & drop ordered list round-trips through a full page reload: the
// drop posts the new row order through a plain form and the PRG redirect lands
// a fresh page - which the browser renders at the TOP of the document, so the
// rows the visitor was arranging scroll out of view (the #2 report: "the page
// refreshes and the scroll position jumps up to the top"). The kanban board
// solved the same round-trip for its own drops (#175 round 2: a sessionStorage
// marker written before the submit, restored exactly once on the load the drop
// produced, the #228 instant-jump discipline) and the #222 round 2 refresh
// script captured the INNER scrollers the same way for its horizontal axis.
// This ticket abstracts the pair into ONE shared asset, tb_drag_reload_assets(),
// rendered once from render_footer on every page: the submit API
// (window.TBDragReload.submit(form)) stores BOTH axes - the window's vertical
// and horizontal offsets plus every inner .table-responsive / .overflow scroller's
// scrollLeft, the #222 capture shape - raises the blocking overlay that keeps the
// next drag from starting before the reload lands, and hands the form to the
// browser; the reader restores both axes instantly on the load the drop produced
// and clears the marker, so a later manual reload keeps the normal top-of-page
// behaviour. The drag & drop reorder engine (tb_reorder_list_script), the
// workflow edit page's inline status-table engine and the reorder arrow forms
// all arm their reloads through the same API - one abstraction, every surface.

/**
 * The shared drag-reload continuity assets (#2): the blocking overlay, the
 * both-axes scroll capture/restore and the submit API the drag engines call.
 * Rendered once per page (a second call is a no-op) from render_footer, so
 * any page a drag reload lands on restores the viewport, whether or not it
 * ships a drag engine of its own.
 */
function tb_drag_reload_assets(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    ?><style>/* (#2) the drag-reload overlay: a full-screen, click-blocking curtain - the visitor cannot start the next drag before the reload lands */.tb-drag-reloader{position:fixed;inset:0;z-index:2000;display:none;background:rgba(248,249,250,.72);cursor:progress}.tb-drag-reloader[data-on="1"]{display:block}.tb-drag-reloader-box{position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);background:var(--bs-body-bg,#fff);border-radius:.5rem;padding:1rem 1.25rem;box-shadow:0 .5rem 1rem rgba(0,0,0,.15);display:flex;align-items:center;gap:.75rem;font-size:.9rem;color:var(--bs-body-color,#212529)}.tb-drag-reloader-spin{width:1.15rem;height:1.15rem;border:.18rem solid rgba(13,110,253,.25);border-top-color:var(--bs-primary,#0d6efd);border-radius:50%;animation:tb-drag-reloader-spin .8s linear infinite}@keyframes tb-drag-reloader-spin{to{transform:rotate(360deg)}}html[data-bs-theme="dark"] .tb-drag-reloader{background:rgba(20,24,31,.72)}html[data-bs-theme="dark"] .tb-drag-reloader-box{box-shadow:0 .5rem 1rem rgba(0,0,0,.45)}</style>
<div class="tb-drag-reloader" id="tb-drag-reloader" data-on="0" role="status" aria-live="polite" aria-label="Saving the new order"><div class="tb-drag-reloader-box"><span class="tb-drag-reloader-spin" aria-hidden="true"></span>Saving the new order...</div></div>
<script>
// (#2) the drag-reload continuity: one submit API, one reader. TBDragReload.submit
// captures BOTH axes (window vertical + horizontal, every inner scroller - the #222
// round 2 capture shape), raises the blocking overlay and submits the form; the
// reader below restores the viewport instantly on the load the drop produced (the
// #228 instant-jump discipline - the page css ships a smooth scroll-behavior that
// would glide from the top) and clears the marker so a later manual reload stays
// at the top like always. Without a marker this is a no-op on every page.
(function(){
var KEY='tb-drag-return-scroll';
var overlay=document.getElementById('tb-drag-reloader');
var scrollers='.table-responsive,.overflow-auto,.overflow-x-auto';
function capture(){
    var xs=[];var els=document.querySelectorAll(scrollers);
    for(var i=0;i<els.length;i++)xs.push(els[i].scrollLeft);
    return {y:Math.round(window.scrollY||0),x:Math.round(window.scrollX||0),xs:xs};
}
function restore(s){
    try{window.scrollTo({top:s.y||0,left:s.x||0,behavior:'instant'});}
    catch(err){
        var root=document.documentElement;var prev=root.style.scrollBehavior;
        root.style.scrollBehavior='auto';window.scrollTo(s.x||0,s.y||0);root.style.scrollBehavior=prev;
    }
    var els=document.querySelectorAll(scrollers);
    for(var i=0;i<els.length&&i<s.xs.length;i++){if(s.xs[i]>0)els[i].scrollLeft=s.xs[i];}
}
window.TBDragReload={
    submit:function(form){
        try{sessionStorage.setItem(KEY,JSON.stringify(capture()));}catch(err){}
        if(overlay)overlay.setAttribute('data-on','1');
        // (#47) a guarded form's save rides under the same watchdog as any
        // plain submit: if the POST never answers, the guard drops this
        // curtain and surfaces the failure on the form itself - without the
        // arm here the reduced quick-changes save could hang under an
        // overlay that nothing ever clears.
        if(window.TBSaveGuard&&form&&form.getAttribute&&form.getAttribute('data-tb-save-guard')!==null)window.TBSaveGuard.arm(form);
        form.submit();
    }
};
try{
    var raw=sessionStorage.getItem(KEY);
    if(raw){
        sessionStorage.removeItem(KEY);
        var s=JSON.parse(raw);
        if(s&&typeof s==='object'){
            // The browser's own reload restoration fires LATE with the offset
            // the page had before the unload - on a drop that offset is the
            // one this reader restores anyway, but between capture and load
            // layout can differ, so while OUR marker stands the browser's
            // auto guess must not overwrite it (manual, this load only).
            if('scrollRestoration' in history)history.scrollRestoration='manual';
            restore(s);
        }
    }
}catch(err){}
})();
</script><?php
}

/**
 * The save-guard watchdog (#47): the app's save forms are plain full-reload
 * POST round-trips, and when the request never answers (a hosting-side stall,
 * a dropped connection) the page just sits there - the submit looks hung, no
 * error ever surfaces and a manual reload silently discards everything the
 * user typed, the exact report behind #47. One shared engine, the #2 asset
 * pattern: rendered once per page from render_footer, it arms a timer on every
 * guarded form's submit and cancels it on pagehide (the save landing = the
 * page leaving). A timer that fires means the request never came back: the
 * guard drops the drag-reload curtain, reveals the form's own error box with
 * a message naming what failed ("the server did not answer") and states that
 * nothing was saved while the input is kept - no navigation happened, so the
 * DOM still holds every entered value. The retry is the same button and the
 * same CSRF token (the token is session-scoped, not one-shot), so a second
 * identical submit lands normally - the report's third-attempt behaviour,
 * minus the two silent losses before it. The timeout is per form via
 * data-tb-save-timeout (ms), default 45s: far above a healthy round trip on
 * this hosting, far below a user's patience for a dead tab.
 */
function tb_save_guard_assets(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    ?><script>
(function(){
// (#47) the save-guard watchdog: arm on a guarded form's real submit, cancel
// on pagehide, and on a fired timer surface the failure on the form itself.
var DEFAULT_MS=45000;
function fail(form){
    if(!form||form.dataset.tbSavePending!=='1')return;
    delete form.dataset.tbSavePending;
    var ov=document.getElementById('tb-drag-reloader');
    if(ov)ov.setAttribute('data-on','0');
    var box=form.querySelector('[data-tb-save-error]');
    if(box){
        box.textContent='The save did not go through - the server did not answer (timed out). Nothing was saved; your input is kept below. Press the save button to retry.';
        box.hidden=false;
    }
}
window.TBSaveGuard={
    arm:function(form){
        if(!form||!form.dataset||form.dataset.tbSavePending==='1')return;
        form.dataset.tbSavePending='1';
        var ms=parseInt(form.getAttribute('data-tb-save-timeout')||'',10);
        if(!ms||ms<1000)ms=DEFAULT_MS;
        var box=form.querySelector('[data-tb-save-error]');
        if(box){box.hidden=true;box.textContent='';}
        setTimeout(function(){fail(form);},ms);
    }
};
// A guarded form arms when its submission actually proceeds: the check runs
// one tick after the event so an inline onsubmit that canceled the submit
// (a confirm() decline) never starts a watchdog for a save that will not
// happen. The drag-reload engine arms its guarded forms itself, because the
// programmatic form.submit() it performs fires no submit event at all.
document.addEventListener('submit',function(ev){
    var form=ev.target;
    if(!form||!form.getAttribute||form.getAttribute('data-tb-save-guard')===null)return;
    setTimeout(function(){
        if(ev.defaultPrevented)return;
        window.TBSaveGuard.arm(form);
    },0);
},true);
// The save landing = the page leaving: cancel every pending watchdog, so a
// healthy POST never trips its own timer (and a bfcache restore never shows
// a stale failure for a save that landed).
window.addEventListener('pagehide',function(){
    var forms=document.querySelectorAll('form[data-tb-save-guard]');
    for(var i=0;i<forms.length;i++){delete forms[i].dataset.tbSavePending;}
});
})();
</script><?php
}

// ---- Show password toggle (#6) ------------------------------------------------
// Every password input on the board (sign in, first-admin install, user
// create, user edit) gains a show/hide toggle: one reusable component, the
// tb_help() pattern - a per-instance renderer (tb_password_input()) wraps the
// input in a bootstrap input-group next to the toggle button, and ONE init
// script (tb_password_toggle_assets(), rendered once per page from
// render_footer, a static guard like the #2 assets) arms every button on the
// page. The button is a real <button type="button"> - it never submits the
// form, works from the keyboard (Enter/Space natively) and exposes its state
// (aria-pressed + a flipping aria-label/title, "Show password" <-> "Hide
// password"); the click flips the sibling input between password and text
// instantly, no reload, and swaps the eye/eye-off icons. The bootstrap
// input-group keeps the form alignment in light and dark themes alike.

/** The eye icon (shown while the password is hidden - the click reveals it). */
function tb_password_icon_eye(): string {
    return '<svg data-tb-pw-icon="eye" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16"><path d="M16 8s-3-5.5-8-5.5S0 8 0 8s3 5.5 8 5.5S16 8 16 8zM1.173 8a13.133 13.133 0 0 1 1.66-2.043C4.12 4.668 5.88 3.5 8 3.5s3.879 1.168 5.168 2.457A13.133 13.133 0 0 1 14.828 8c-.058.087-.122.183-.195.288-.335.48-.83 1.12-1.465 1.755C11.879 11.332 10.119 12.5 8 12.5s-3.879-1.168-5.168-2.457A13.134 13.134 0 0 1 1.172 8z"/><path d="M8 5.5a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5zM4.5 8a3.5 3.5 0 1 1 7 0 3.5 3.5 0 0 1-7 0z"/></svg>';
}

/** The eye-off icon (shown while the password is revealed). */
function tb_password_icon_eye_off(): string {
    return '<svg data-tb-pw-icon="eye-off" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16" style="display:none"><path d="M13.359 11.238C15.06 9.72 16 8 16 8s-3-5.5-8-5.5a7.028 7.028 0 0 0-2.79.588l.77.771A5.53 5.53 0 0 1 8 3.5c2.12 0 3.879 1.168 5.168 2.457A13.134 13.134 0 0 1 14.828 8c-.058.087-.122.183-.195.288-.335.48-.83 1.12-1.465 1.755-.165.165-.337.328-.517.486l.708.709z"/><path d="M11.297 9.176a3.5 3.5 0 0 0-4.474-4.474l.823.823a2.5 2.5 0 0 1 2.829 2.829l.822.822zm-2.943 1.299.822.822a3.5 3.5 0 0 1-4.474-4.474l.823.823a2.5 2.5 0 0 0 2.829 2.829z"/><path d="M3.35 5.472c-.18.16-.353.322-.518.487A13.134 13.134 0 0 0 1.172 8s.897 2.168 2.572 4.043C4.977 13.36 6.74 14.5 8 14.5c.471 0 .88-.116 1.243-.27l.822.822A6.456 6.456 0 0 1 8 15.5c-2.12 0-3.879-1.168-5.168-2.457A13.134 13.134 0 0 1 .3 8c0-.79.146-1.66.476-2.634l.574.574zM8 3.5a2.5 2.5 0 0 0-1.849.748l.823.823A1.5 1.5 0 0 1 8.732 6.59l.823.823A2.5 2.5 0 0 0 8 3.5z"/><path d="M13.646 14.354l-12-12a.5.5 0 1 1 .708-.708l12 12a.5.5 0 0 1-.708.708z"/></svg>';
}

/**
 * The shared password input (#6): renders the caller's <input type="password">
 * attributes verbatim inside a bootstrap input-group with the show/hide
 * toggle button behind it. $attrs carries the input's own attributes (class,
 * name, autocomplete, required...) - they are all static literals at the call
 * sites, nothing dynamic to escape. One component for every form; the init
 * script arms the button.
 */
function tb_password_input(string $attrs): string {
    return '<div class="input-group"><input type="password" ' . $attrs . '><button type="button" class="btn btn-outline-secondary tb-pw-toggle" aria-pressed="false" aria-label="Show password" title="Show password">' . tb_password_icon_eye() . tb_password_icon_eye_off() . '</button></div>';
}

/**
 * The init script of the show password toggle (#6), rendered once per page
 * (a second call is a no-op) from render_footer: every .tb-pw-toggle button
 * gets one click listener that flips the sibling input between password and
 * text, keeps aria-pressed and the label/title in sync with the new state and
 * swaps the eye icons. Buttons re-rendered by a later page region replay are
 * re-armed by the same walk (the data-tb-pw-armed guard keeps it idempotent).
 */
function tb_password_toggle_assets(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    ?><script>
// (#6) The show password toggle: one shared engine for every .tb-pw-toggle
// button on the page - click flips the sibling input between password and
// text, aria-pressed and the accessible label follow the new state, the eye
// icons swap. type="button" keeps the form from submitting; the toggle needs
// no reload.
(function(){
function arm(btn){
    if(btn.getAttribute('data-tb-pw-armed'))return;
    btn.setAttribute('data-tb-pw-armed','1');
    btn.addEventListener('click',function(){
        var group=btn.closest('.input-group');
        if(!group)return;
        var input=group.querySelector('input');
        if(!input)return;
        var show=input.getAttribute('type')==='password';
        input.setAttribute('type',show?'text':'password');
        btn.setAttribute('aria-pressed',show?'true':'false');
        var label=show?'Hide password':'Show password';
        btn.setAttribute('aria-label',label);
        btn.setAttribute('title',label);
        var eye=btn.querySelector('[data-tb-pw-icon="eye"]');
        var off=btn.querySelector('[data-tb-pw-icon="eye-off"]');
        if(eye)eye.style.display=show?'none':'';
        if(off)off.style.display=show?'':'none';
    });
}
function armAll(){
    var els=document.querySelectorAll('.tb-pw-toggle');
    for(var i=0;i<els.length;i++)arm(els[i]);
}
armAll();
})();
</script><?php
}

/**
 * The server half of every drag & drop ordered list (task #220, DRY over the
 * reorder_statuses logic of #156): the drop submits the rows' new order as
 * the id list, and this renumbers sort_order 1..N in exactly that order, so
 * every surface that reads the display order follows it. Only known ids take
 * a position (a crafted list cannot invent rows), every stored row keeps one
 * (a short list appends the missing ones in their previous order), the
 * renumber runs in one transaction, and an empty submission is refused with
 * the honest message the pages render.
 *
 * @return int[] the final id order that was written
 */
function tb_apply_row_order(PDO $pdo, string $table, array $order): array {
    $order = array_values(array_unique(array_filter(array_map('intval', $order), fn(int $v): bool => $v > 0)));
    if (!$order) throw new RuntimeException('Nothing to order.');
    $ph = implode(',', array_fill(0, count($order), '?'));
    $vs = $pdo->prepare('SELECT id FROM ' . $table . ' WHERE id IN (' . $ph . ')');
    $vs->execute($order);
    $final = array_values(array_intersect($order, array_map('intval', $vs->fetchAll(PDO::FETCH_COLUMN))));
    foreach (array_map('intval', $pdo->query('SELECT id FROM ' . $table . ' ORDER BY sort_order, id')->fetchAll(PDO::FETCH_COLUMN)) as $rowId) {
        if (!in_array($rowId, $final, true)) $final[] = $rowId;
    }
    $pdo->beginTransaction();
    try {
        $renumber = $pdo->prepare('UPDATE ' . $table . ' SET sort_order=? WHERE id=?');
        foreach ($final as $position => $rowId) $renumber->execute([$position + 1, $rowId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return $final;
}

/**
 * The page-scoped <style> of the shared drag & drop reorder engine (task
 * #220, DRY: one source, the statuses page #156 and the workflow list #220
 * emit it with their own class names). $cfg keys: overClass, noselectClass,
 * gapClass.
 */
function tb_reorder_list_style(array $cfg): string {
    $o = (string)$cfg['overClass'];
    $n = (string)$cfg['noselectClass'];
    $g = (string)$cfg['gapClass'];
    return '<style>/* touch drag feedback, page-scoped so the shared header stylesheet stays untouched */'
        . '.' . $o . '{outline:2px dashed var(--bs-primary,#0d6efd);outline-offset:-2px}'
        . '.' . $n . '{-webkit-touch-callout:none;-webkit-user-select:none;user-select:none}'
        . '/* the landing gap shows the exact drop position while dragging over the list */'
        . '.' . $g . '{height:34px;border:2px dashed var(--bs-primary,#0d6efd);background:rgba(13,110,253,.08);border-radius:4px;list-style:none;pointer-events:none}'
        . '/* #217 round 2: the landing strip below the last row, so a drop below the list still reaches the handlers */'
        . '.' . $g . '-dropzone{padding-bottom:56px}</style>';
}

/**
 * The shared drag & drop landing-gap core (task #228, DRY: one implementation
 * of the placeholder mechanism every drag & drop on the board reuses). It
 * emits - once per request - the small window.TBDD helper the two emitters
 * call: tb_reorder_list_script() for the reorder lists (the statuses page
 * #156, the workflow list #220, the workflow-status table) and the kanban
 * board's own multi-column script (#228), so every drag shows the same
 * "where will this land" gap and the same pointer midpoint rule decides the
 * landing position. The gap creation, the candidate rows of a list and the
 * before/after-midpoint decision are the parts the engines share; their
 * listeners, forms and touch gestures stay page-specific.
 */
function tb_drag_drop_core_script(): string {
    static $emitted = false;
    if ($emitted) return '';
    $emitted = true;
    return <<<'HTML'
<script>
(function(){
if(window.TBDD)return;
window.TBDD={
    // the landing gap - one placeholder element that sits exactly where a
    // drop would land right now, so the list always shows the actual position
    // as the row is dragged over it. It carries no row id, so the submitted
    // order never includes it, and the drop inserts the dragged row where the
    // gap stands.
    gap:function(tag,attr,cls){var g=document.createElement(tag);g.className=cls;g.setAttribute(attr,'');g.setAttribute('aria-hidden','true');return g;},
    // the candidate rows of a list: its children carrying the row attribute,
    // the dragged row itself excluded.
    rows:function(list,rowAttr,dragged){return [].filter.call(list.children,function(el){return el!==dragged&&el.hasAttribute&&el.hasAttribute(rowAttr);});},
    // the pointer midpoint rule decides before/after: above a row's midpoint
    // means before it, below means after it, below the last row means the end
    // of the list.
    target:function(rows,y){var target=null;for(var i=0;i<rows.length;i++){var box=rows[i].getBoundingClientRect();if(y<box.top+box.height/2){target=rows[i];break;}}return target;}
};
})();
</script>
HTML;
}

/**
 * The shared drag & drop reorder engine, emitted per page (task #220, DRY
 * over the #156 statuses script: ONE engine source in PHP, each page emits
 * it with its own selectors, attribute names, class names and action). The
 * engine is exactly the #156 behaviour: the grip handle is the native HTML5
 * draggable, the drop zone is the list's enclosing surface (the list itself
 * for a UL, the closest table for a table body - #233, widened further to
 * the .table-responsive wrapper when one wraps the table - #217 round 2), a
 * dashed gap shows the exact landing
 * position while the row is dragged over the list, the drop inserts the row
 * where the gap stands and POSTs the visible rows' new id order through a
 * plain form (csrf + action + order[]), and the pointer/touch path mirrors
 * the gesture for phones and tablets (press and hold the grip to lift).
 * Since #228 the gap mechanism itself lives in the shared
 * tb_drag_drop_core_script() core this emitter prepends, the same core the
 * kanban board's script calls.
 *
 * $cfg keys: note (the engine's leading comment), listSel, rowAttr, idAttr,
 * handleAttr, gapAttr, gapTag (the placeholder element tag: 'li' for a UL
 * list, 'tr' for a table body), dragClass, overClass, noselectClass, action.
 */
function tb_reorder_list_script(array $cfg): string {
    $note = (string)$cfg['note'];
    $listSel = (string)$cfg['listSel'];
    $rowAttr = (string)$cfg['rowAttr'];
    $idAttr = (string)$cfg['idAttr'];
    $handleAttr = (string)$cfg['handleAttr'];
    $gapAttr = (string)$cfg['gapAttr'];
    $gapTag = (string)($cfg['gapTag'] ?? 'li');
    $gapClass = (string)($cfg['gapClass'] ?? '');
    $dragClass = (string)$cfg['dragClass'];
    $overClass = (string)$cfg['overClass'];
    $noselectClass = (string)$cfg['noselectClass'];
    $action = (string)$cfg['action'];
    return tb_drag_drop_core_script() . <<<HTML
<script>
{$note}
(function(){
var list=document.querySelector('{$listSel}');
if(!list)return;
// The drop ZONE binds the gesture listeners. The composed rule (#217 round
// 2 + #233): the scroller wrapper (.table-responsive) around a table wins -
// it contains the table, so every drag event the gap, the between-row space
// or the row edges produce bubbles into its listeners AND the wrapper
// carries the padding-bottom landing strip that makes a drop below the last
// row reach the engine; without a wrapper the closest TABLE takes the
// events (#233: the gap is pointer-events:none by design, so a release
// over it used to bubble past a TBODY's listeners and the browser never
// fired 'drop' - "nothing is happening, just stays where it was"); a plain
// UL list (the statuses page) binds the list itself - byte-identical to
// every #156/#220 pin. The row math below keeps reading the list itself.
var zone=list.closest('.table-responsive')||list.closest('table')||list;
zone.classList.add('{$gapClass}-dropzone');
var dragged=null;
var gap=TBDD.gap('{$gapTag}','{$gapAttr}','{$gapClass}');
var removeGap=function(){if(gap.parentNode){gap.parentNode.removeChild(gap);}};
zone.addEventListener('dragstart',function(e){
    var handle=e.target.closest&&e.target.closest('[{$handleAttr}]');
    if(!handle)return;
    dragged=handle.closest('[{$rowAttr}]');
    if(!dragged){e.preventDefault();return;}
    dragged.classList.add('{$dragClass}');
    try{e.dataTransfer.setData('text/plain',dragged.getAttribute('{$idAttr}')||'');}catch(err){}
    e.dataTransfer.effectAllowed='move';
});
zone.addEventListener('dragend',function(){
    removeGap();
    if(dragged){dragged.classList.remove('{$dragClass}');dragged=null;}
});
zone.addEventListener('dragover',function(e){
    if(!dragged)return;
    e.preventDefault();
    e.dataTransfer.dropEffect='move';
    // The core's midpoint rule decides the landing position - the gap moves
    // with the pointer, the way the report describes ("the list shows the
    // actual position ... as I drag-move"). (#228 composes the measurement
    // onto the shared TBDD core; #217 round 2's ordering is kept:)
    // the measurement runs on the PRISTINE layout - the gap leaves the DOM
    // BEFORE the rows are measured, not after. The gap has layout height, so
    // measuring with the old gap still in place shifted every row below it
    // and the next dragover at the same pointer position computed a
    // different target: the gap oscillated under a stationary pointer and an
    // upward drag could end with the gap flipped back beside the dragged
    // row. The same pointer position now always computes the same landing
    // point, however many dragover events fire.
    removeGap();
    var target=TBDD.target(TBDD.rows(list,'{$rowAttr}',dragged),e.clientY);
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
    dragged.classList.remove('{$dragClass}');
    var ids=[];
    list.querySelectorAll('[{$rowAttr}]').forEach(function(r){ids.push(r.getAttribute('{$idAttr}'));});
    var form=document.createElement('form');
    form.method='post';
    form.action=window.location.pathname+window.location.search;
    var field=function(name,value){
        var input=document.createElement('input');
        input.type='hidden';input.name=name;input.value=value;
        form.appendChild(input);
    };
    field('csrf',(document.querySelector('input[name="csrf"]')||{}).value||'');
    field('action','{$action}');
    ids.forEach(function(id){field('order[]',id);});
    document.body.appendChild(form);
    // (#2) the drop's full-reload round-trip keeps the viewport: the shared
    // continuity API stores both scroll axes, raises the blocking overlay and
    // submits - the reader on the fresh page restores exactly once.
    if(window.TBDragReload){window.TBDragReload.submit(form);}else{form.submit();}
});
})();
// Touch support: the native HTML5 drag above never fires on phones
// and tablets - a finger produces pointer/touch events, not dragstart/drop -
// so the grip did nothing at all on mobile. The touch path mirrors it: press
// and HOLD the grip (~260 ms) to lift the row (a quick swipe still scrolls
// the page like before), the row follows the finger, the row under it lights
// up ({$overClass}) and lifting the finger posts the same {$action}
// form the desktop drop submits. Only the grip starts a touch drag - the
// row's inputs keep their normal touch behaviour - and the mouse keeps the
// HTML5 path above.
(function(){
var list=document.querySelector('{$listSel}');
if(!list||!window.PointerEvent)return;
// #233: the same drop-zone widening as the mouse path above - a finger over
// the gap region of a table list produces its pointer events on the TABLE,
// not the TBODY, so the touch listeners ride the same zone.
var zone=list.closest('table')||list;
var dragged=null,pressTimer=null,activePointer=null,startX=0,startY=0,startNext=null,swallowClick=0;
var PICK_DELAY=260,MOVE_SLOP=10,FINGER_LIFT=14;
var rowUnder=function(x,y){
    // elementFromPoint above the fingertip - a straight look at (x, y) finds
    // the lifted row itself, so the aim point rides over the finger
    var el=document.elementFromPoint(x,y-FINGER_LIFT);
    return el&&el.closest?el.closest('[{$rowAttr}]'):null;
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
    list.querySelectorAll('[{$rowAttr}]').forEach(function(r){ids.push(r.getAttribute('{$idAttr}'));});
    var form=document.createElement('form');
    form.method='post';
    // the current URL, exactly like the mouse drop above - a failed reorder
    // re-renders the page with the error
    form.action=window.location.pathname+window.location.search;
    var field=function(name,value){
        var input=document.createElement('input');
        input.type='hidden';input.name=name;input.value=value;
        form.appendChild(input);
    };
    field('csrf',(document.querySelector('input[name="csrf"]')||{}).value||'');
    field('action','{$action}');
    ids.forEach(function(id){field('order[]',id);});
    document.body.appendChild(form);
    // (#2) the touch lift arms the same continuity pair the mouse drop does.
    if(window.TBDragReload){window.TBDragReload.submit(form);}else{form.submit();}
};
var stop=function(submitChange){
    if(pressTimer){clearTimeout(pressTimer);pressTimer=null;}
    if(dragged){
        dragged.classList.remove('{$dragClass}');
        // a row put back exactly where it was lifted changes nothing - no
        // form, no reload for a no-op pick
        if(submitChange&&dragged.nextElementSibling!==startNext&&dragged.isConnected){submit();}
        dragged=null;
        swallowClick=Date.now()+400;
    }
    document.querySelectorAll('.{$overClass}').forEach(function(r){r.classList.remove('{$overClass}');});
    document.documentElement.classList.remove('{$noselectClass}');
    activePointer=null;
};
zone.addEventListener('pointerdown',function(e){
    // only the grip starts a touch drag; the mouse keeps the HTML5 path above
    if(activePointer!==null||e.pointerType==='mouse')return;
    var handle=e.target.closest&&e.target.closest('[{$handleAttr}]');
    if(!handle)return;
    var row=handle.closest('[{$rowAttr}]');
    if(!row)return;
    activePointer=e.pointerId;
    startX=e.clientX;startY=e.clientY;
    pressTimer=setTimeout(function(){
        pressTimer=null;
        if(activePointer===null)return;
        dragged=row;
        startNext=row.nextElementSibling;
        row.classList.add('{$dragClass}');
        document.documentElement.classList.add('{$noselectClass}');
    },PICK_DELAY);
});
zone.addEventListener('pointermove',function(e){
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
    document.querySelectorAll('.{$overClass}').forEach(function(r){r.classList.remove('{$overClass}');});
    var row=rowUnder(e.clientX,e.clientY);
    if(row&&row!==dragged){row.classList.add('{$overClass}');}
});
zone.addEventListener('pointerup',function(e){
    if(e.pointerId!==activePointer)return;
    stop(!!dragged);
});
zone.addEventListener('pointercancel',function(e){
    if(e.pointerId!==activePointer)return;
    stop(false);
});
// the browser only honours preventDefault on a non-passive touchmove that was
// registered before the gesture started: while a row is lifted this keeps the
// page from scrolling under the finger, a plain swipe passes through untouched
zone.addEventListener('touchmove',function(e){if(dragged)e.preventDefault();},{passive:false});
// the finger that just dropped a row sits on the row's controls - swallow the
// click the lift would produce so a reorder never saves or deletes by accident
document.addEventListener('click',function(e){
    if(Date.now()<swallowClick){e.preventDefault();e.stopPropagation();}
},true);
})();
</script>
HTML;
}

/** One workflow row (or null); drives the edit form and the kanban picker. */
function find_workflow(PDO $pdo, int $id): ?array {
    if ($id <= 0) return null;
    $s = $pdo->prepare('SELECT * FROM workflows WHERE id=?');
    $s->execute([$id]);
    $row = $s->fetch();
    return $row === false ? null : $row;
}

/**
 * The statuses a workflow contains, in the workflow's own display order:
 * the workflow's kanban columns and its task-form status list read exactly
 * this. Each row is the full statuses row plus the workflow's sort_order.
 */
function workflow_statuses(PDO $pdo, int $workflowId): array {
    $s = $pdo->prepare('SELECT s.*, ws.sort_order ws_sort_order FROM workflow_statuses ws JOIN statuses s ON s.id=ws.status_id WHERE ws.workflow_id=? ORDER BY ws.sort_order, s.id');
    $s->execute([$workflowId]);
    return $s->fetchAll();
}

/** The status ids a workflow contains; the membership guards read this. */
function workflow_status_ids(PDO $pdo, int $workflowId): array {
    return array_map('intval', array_column(workflow_statuses($pdo, $workflowId), 'id'));
}

/** Status ids per workflow for one page's worth of rows (no N+1 queries). */
function workflow_status_ids_by_workflow(PDO $pdo, array $workflowIds): array {
    $out = array_fill_keys(array_map('intval', $workflowIds), []);
    $ids = array_values(array_filter(array_map('intval', $workflowIds), fn(int $i): bool => $i > 0));
    if (!$ids) return $out;
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $s = $pdo->prepare("SELECT workflow_id, status_id FROM workflow_statuses WHERE workflow_id IN ($ph) ORDER BY sort_order, status_id");
    $s->execute($ids);
    foreach ($s->fetchAll() as $row) {
        $out[(int)$row['workflow_id']][] = (int)$row['status_id'];
    }
    return $out;
}

/** True when the status is one of the workflow's own; the save guards read this. */
function workflow_has_status(PDO $pdo, int $workflowId, int $statusId): bool {
    $s = $pdo->prepare('SELECT 1 FROM workflow_statuses WHERE workflow_id=? AND status_id=?');
    $s->execute([$workflowId, $statusId]);
    return (bool)$s->fetchColumn();
}

/**
 * Task #78: the explicit cross-workflow status move. The shared TESTING
 * column instruction ends "move it to the Testing workflow's TESTED status" -
 * a column the task's own workflow never contains, so the #187 guard's flat
 * refusal left every scoped task stuck at its pipeline's terminal step (the
 * workaround was a manual admin flip per ticket). The guard bends for the
 * administrator and the task's creator: they may park a task in a status
 * outside its workflow. It stays an EXPLICIT move - the pickers label the
 * foreign columns with their workflow's name so the leave is a visible
 * choice, and every other actor keeps the #187 refusal (the #306 report that
 * asked for tasks not to wander across workflows still holds for them). The
 * task keeps its own workflow_id; only the status moves.
 */
function task_cross_workflow_allowed(array $task): bool {
    $u = user();
    if (!$u) return false;
    return is_admin() || ((int)($task['created_by'] ?? 0) > 0 && (int)$task['created_by'] === (int)$u['id']);
}

/**
 * Task #78: every status labeled with the workflow that owns it, for the two
 * cross-workflow pickers (the quick-change card and the click-select editor).
 * One query per request, cached like the #218 buckets; a status belongs to
 * exactly one workflow (the #51 required relations), so the list has no
 * duplicates. The pickers render a status inside the task's own workflow
 * under its bare name and a foreign one as "Name (Workflow)".
 */
function tb_status_cross_options(PDO $pdo): array {
    if (!array_key_exists('TB_STATUS_CROSS_OPTIONS', $GLOBALS)) {
        $rows = $pdo->query('SELECT s.id, s.name, ws.workflow_id, w.name workflow_name FROM statuses s JOIN workflow_statuses ws ON ws.status_id=s.id JOIN workflows w ON w.id=ws.workflow_id ORDER BY s.sort_order, s.id')->fetchAll();
        $GLOBALS['TB_STATUS_CROSS_OPTIONS'] = array_map(static fn(array $row): array => [
            'id' => (int)$row['id'], 'name' => (string)$row['name'],
            'workflow_id' => (int)$row['workflow_id'], 'workflow_name' => (string)$row['workflow_name'],
        ], $rows);
    }
    return $GLOBALS['TB_STATUS_CROSS_OPTIONS'];
}

/** The #78 picker label for one row of tb_status_cross_options() relative to the task's workflow. */
function tb_status_cross_label(array $row, int $ownWorkflowId): string {
    return ((int)$row['workflow_id'] === $ownWorkflowId || $ownWorkflowId <= 0)
        ? (string)$row['name']
        : (string)$row['name'] . ' (' . (string)$row['workflow_name'] . ')';
}

/** A workflow can be edited/deleted by its creator, a manager or an
 * administrator (#188: the manager tier joins the template rule - the plain
 * user's reach is unchanged, own rows only). */
function workflow_can_manage(?array $workflow): bool {
    if (!$workflow) return false;
    return can_manage_workspace() || ((int)$workflow['created_by'] === (int)user()['id']);
}

// ---- Departments (#244) ---------------------------------------------------------------------
// The categories workflows are filed under: a name + a description, owned by
// the departments list page, picked on the workflow form and filterable on
// the workflow list. The helpers mirror the workflow trio above on purpose -
// same lookup, same ownership rule - so the pages read like the pages they
// were modelled on.

/** Every department in name order; drives the workflow form's picker and the list filter. */
function all_departments(PDO $pdo): array {
    return $pdo->query('SELECT * FROM departments ORDER BY name,id')->fetchAll();
}

/** One department row (or null); drives the edit form and the save guards. */
function find_department(PDO $pdo, int $id): ?array {
    if ($id <= 0) return null;
    $s = $pdo->prepare('SELECT * FROM departments WHERE id=?');
    $s->execute([$id]);
    $row = $s->fetch();
    return $row === false ? null : $row;
}

/** A department can be edited/deleted by its creator, a manager or an
 * administrator (the workflow rule; #188 adds the manager tier). */
function department_can_manage(?array $department): bool {
    if (!$department) return false;
    return can_manage_workspace() || ((int)$department['created_by'] === (int)user()['id']);
}

/** Every status in display order; drives the status dropdowns and the admin page. */
function all_statuses(PDO $pdo): array {
    return $pdo->query('SELECT * FROM statuses ORDER BY sort_order,id')->fetchAll();
}

/** Assignable users in display-name order; drives the assignee pickers and filters. */
function user_options(PDO $pdo): array {
    // last_seen_at rides along (#30) so name renderings that can carry markup
    // (the assignee checkboxes on the edit pages) show the activity dot;
    // logged_out rides along too (#106) so a signed-out user's checkbox label
    // shows the logged-out indicator instead. <option>-based pickers keep
    // using display_name only.
    return $pdo->query('SELECT id,display_name,last_seen_at,logged_out FROM users ORDER BY display_name')->fetchAll();
}

/** User hierarchy (#12): every user who reports to $userId directly or
 * through their own reports - the walk that keeps the ORG pickers honest (a
 * candidate list can never offer a pick inside the user's own subtree) and
 * the cycle guard decisive. The whole (id, superior_id) list reads once and
 * the walk carries a seen set, so even a board whose stored rows somehow
 * hold a loop answers instead of hanging. */
function tb_user_descendant_ids(PDO $pdo, int $userId): array {
    $childrenOf = [];
    foreach ($pdo->query('SELECT id, superior_id FROM users')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['superior_id'] !== null) $childrenOf[(int)$row['superior_id']][] = (int)$row['id'];
    }
    $out = [];
    $frontier = [$userId];
    while ($frontier !== []) {
        $next = [];
        foreach ($frontier as $parent) {
            foreach ($childrenOf[$parent] ?? [] as $child) {
                if (!in_array($child, $out, true)) {
                    $out[] = $child;
                    $next[] = $child;
                }
            }
        }
        $frontier = $next;
    }
    return $out;
}

/** User hierarchy (#12): the normalized superior pick for the user save
 * handlers (add_user, edit_user). 0/''/null normalize to NULL (no
 * superior); anything else must name an existing account, must not be the
 * user themself and must not sit anywhere below them in the tree - a pick
 * inside the user's own subtree would close a reporting loop the moment
 * the save lands. $userId is the row being edited; a create passes 0 (the
 * row does not exist yet, so no self or subtree pick is representable and
 * the guard answers the existence of the picked account only). */
function tb_user_superior_validate(PDO $pdo, int $userId, int|string|null $superiorId): ?int {
    $superiorId = (int)$superiorId;
    if ($superiorId === 0) return null;
    if ($superiorId === $userId) {
        throw new RuntimeException('A user cannot be their own superior.');
    }
    $s = $pdo->prepare('SELECT 1 FROM users WHERE id=?');
    $s->execute([$superiorId]);
    if (!$s->fetchColumn()) {
        throw new RuntimeException('The picked superior does not exist.');
    }
    if (in_array($superiorId, tb_user_descendant_ids($pdo, $userId), true)) {
        throw new RuntimeException('That pick would loop the hierarchy: the user already reports to them (directly or through their own reports).');
    }
    return $superiorId;
}

/** User hierarchy (#12): the ORG picker's candidate list - every active
 * (unblocked) account except the user themself and everyone below them in
 * the tree, ordered for a stable dropdown. A blocked account never offers
 * itself as a superior (block clears its reports, so it holds no subtree
 * and should not grow one). $userId null asks for the create form's list -
 * no row exists yet, so nothing is excluded beyond the blocked accounts. */
function tb_user_superior_options(PDO $pdo, ?int $userId): array {
    $excluded = $userId === null ? [] : array_merge([$userId], tb_user_descendant_ids($pdo, $userId));
    $ph = implode(',', array_fill(0, max(count($excluded), 1), '?'));
    $s = $pdo->prepare('SELECT id, display_name FROM users WHERE blocked=0 AND id NOT IN (' . $ph . ') ORDER BY display_name, id');
    $s->execute($excluded ?: [0]);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

/** Org chart (#171): the render-ready forest behind the read-only org page -
 * every account whose superior_id is NULL (or dangling: the parent row is
 * gone) hangs as a root, every stored report nests under its superior. One
 * roster read carries everything a node renders (display_name plus the
 * activity-dot fields #30/#106 ride along on), one pass indexes the edges,
 * then the seen-set walk assembles the trees: a board whose stored rows
 * somehow hold a loop answers instead of hanging - a node renders exactly
 * once, wherever the corrupt edge would have placed it twice, and rows no
 * root reaches (a pure cycle) render hoisted as top-level trees, still
 * seen-guarded. Roots AND children sort by display_name (case-folded, the
 * lower id wins a shared name - the deterministic rule the other user
 * orderings speak). A blocked account never appears as a parent: the live
 * schema cannot hold one (block clears its reports, #12), so on a real
 * board the branch is inert; on corrupted rows the stored reports render
 * hoisted as roots instead of under the blocked account.
 *
 * #209 (the blocked toggle): the walk answers the account roster the org
 * chart should draw. The default ($includeBlocked = false) never returns a
 * blocked account - neither as a root nor as a leaf; a stored report under
 * a blocked parent still hoists to a root (the parent simply drops out of
 * the board, so the pid misses the roster). With $includeBlocked = true the
 * stored rows render untouched: a blocked account hangs as a root when it
 * has no superior, as a leaf otherwise, and its stored reports still hoist.
 * Render-level only - the walk reads, it never writes. */
function tb_org_tree_nodes(PDO $pdo, bool $includeBlocked = false): array {
    $byId = [];
    foreach ($pdo->query('SELECT id, display_name, superior_id, blocked, last_seen_at, logged_out FROM users')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!$includeBlocked && (int)$r['blocked'] === 1) continue; // #209: the default render never draws a blocked account
        $byId[(int)$r['id']] = $r;
    }
    $childrenOf = [];
    $roots = [];
    foreach ($byId as $id => $r) {
        $pid = $r['superior_id'] === null ? 0 : (int)$r['superior_id'];
        if ($pid === 0 || !isset($byId[$pid]) || (int)$byId[$pid]['blocked'] === 1) {
            $roots[$id] = true;
        } else {
            $childrenOf[$pid][] = $id;
        }
    }
    $sortIds = function (array $ids) use ($byId): array {
        usort($ids, function (int $a, int $b) use ($byId): int {
            $c = strcasecmp((string)$byId[$a]['display_name'], (string)$byId[$b]['display_name']);
            return $c !== 0 ? $c : $a <=> $b;
        });
        return $ids;
    };
    foreach ($childrenOf as $p => $kids) {
        $childrenOf[$p] = $sortIds($kids);
    }
    $seen = [];
    $walk = null;
    $walk = function (int $id) use (&$walk, &$seen, $byId, $childrenOf): array {
        if (isset($seen[$id])) return []; // the loop guard: never descend the same node twice
        $seen[$id] = true;
        $node = $byId[$id];
        $node['children'] = [];
        foreach ($childrenOf[$id] ?? [] as $child) {
            foreach ($walk($child) as $sub) $node['children'][] = $sub;
        }
        return [$node];
    };
    $forest = [];
    foreach ($sortIds(array_keys($roots)) as $rootId) {
        foreach ($walk($rootId) as $tree) $forest[] = $tree;
    }
    foreach ($sortIds(array_diff(array_keys($byId), array_keys($seen))) as $id) {
        foreach ($walk($id) as $tree) $forest[] = $tree;
    }
    return $forest;
}

/** Org chart render (#171): the whole chart body in one helper, so the page,
 * the tests and any future surface speak one renderer. Every node shows the
 * assignee-checkbox name shape - tb_user_with_activity() with the live
 * activity dot (#30), the logged-out indicator (#106) replacing it on an
 * explicitly signed-out account - and the administrator's viewer gets the
 * user-page link on top of the name (the user page is admin-only, so a
 * non-admin viewer reads plain text and carries no link). A board with
 * nothing to chart renders the empty-state line, never a blank card.
 * #209: $includeBlocked rides the walk's flag - the default never draws a
 * blocked account, the toggled-on render draws them in their stored
 * position with the users-list Blocked badge on every blocked node, so
 * blocked vs active is unmistakable at a glance. */
function tb_org_chart_html(PDO $pdo, bool $viewerIsAdmin, bool $includeBlocked = false): string {
    $forest = tb_org_tree_nodes($pdo, $includeBlocked);
    if (!$forest) {
        return '<div class="text-center muted small py-4">No users to chart yet - the tree grows with the first account that has no superior.</div>';
    }
    $renderNode = null;
    $renderNode = function (array $node) use (&$renderNode, $viewerIsAdmin): string {
        $name = tb_user_with_activity([
            'display_name' => $node['display_name'],
            'last_seen_at' => $node['last_seen_at'],
            'logged_out' => $node['logged_out'],
        ]);
        if ($viewerIsAdmin) {
            $name = '<a class="text-decoration-none" href="?page=user&amp;id=' . (int)$node['id'] . '">' . $name . '</a>';
        }
        $out = '<li>' . $name;
        if (!empty($node['blocked'])) {
            // #209: the blocked marker - the exact badge shape the users
            // list carries, so the toggle-on chart reads the same language.
            $out .= ' <span class="badge text-bg-danger tb-blocked-badge" title="Blocked: sign-in is rejected and the sessions are terminated until an administrator unblocks the account.">Blocked</span>';
        }
        if ($node['children']) {
            $out .= '<ul class="ps-3 mb-0">';
            foreach ($node['children'] as $child) $out .= $renderNode($child);
            $out .= '</ul>';
        }
        return $out . '</li>';
    };
    $html = '<ul class="tb-org-tree mb-0 ps-3">';
    foreach ($forest as $tree) $html .= $renderNode($tree);
    return $html . '</ul>';
}

/** Workflow automation (#99 T4): the user edit form's pool size - the
 * highest number of active tasks (assigned, not archived, not in a
 * completion status) this account may hold at once; the auto-assign engine
 * (T5) treats active load < max_active_tasks as free. A whole number
 * between 1 and 100. A missing or empty field returns null - the caller
 * keeps the stored row value, so callers that predate the field (the #12
 * hierarchy flows) stay intact and never reset a pick by accident; the
 * edit form itself always posts the field (required). Anything else that
 * is not a whole number 1-100 refuses - a bad pick never silently lands
 * as the default. */
function tb_user_max_active_tasks_validate(int|string|null $raw): ?int {
    $raw = trim((string)$raw);
    if ($raw === '') return null;
    if (!preg_match('/^\d+$/', $raw)) {
        throw new RuntimeException('Max active tasks must be a whole number.');
    }
    $max = (int)$raw;
    if ($max < 1 || $max > 100) {
        throw new RuntimeException('Max active tasks must be between 1 and 100.');
    }
    return $max;
}

/** Human-readable assignee roster for the audit trail: display names joined
 * with ', ' in the order the ids are given, or the em dash when the list is
 * empty - the exact shape the full save's audit writes (#54), with the same
 * '#id' fallback for a name that can not be resolved any more. Used by the
 * #153 quick assignee change so the quick action's history rows read exactly
 * like a full save's. */
function tb_task_assignee_names(PDO $pdo, array $ids): string {
    $ids = array_map('intval', $ids);
    if (!$ids) return '—';
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $s = $pdo->prepare('SELECT id, display_name FROM users WHERE id IN (' . $ph . ')');
    $s->execute($ids);
    $userNames = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $u) $userNames[(int)$u['id']] = (string)$u['display_name'];
    $names = array_map(fn(int $i): string => $userNames[$i] ?? ('#' . $i), $ids);
    return implode(', ', $names);
}

/** The one event-row sentence the audit-writing saves compose from the
 * $audit rows ([field, label, old, new] each): the generic summary plus the
 * per-field from/to pairs. Extracted from the full save (#54 v2 feedback),
 * the quick changes (#170) and the archive/restore path so every writer -
 * including the #297 assignees-only save - keeps the exact same sentence
 * shape for free. */
function tb_task_update_sentence(array $audit): string {
    return 'The followings are changed: ' . implode(', ', array_column($audit, 1)) . '. '
        . implode('; ', array_map(fn(array $a): string => $a[1] . ' changed from "' . $a[2] . '" to "' . $a[3] . '"', $audit)) . '.';
}

/** Task #13: the version token every whole-task save form embeds (the task
 * view's Add comment card (the #195 rename) and the full edit form) and the save handlers
 * re-check at the only moment that matters - the save. The token is a
 * composite of the exact state the form rendered: the status id, the sorted
 * assignee id roster and the row's updated_at. The #153 contract keeps
 * status-only and roster-only writes from touching updated_at ON PURPOSE ("a
 * status-only change is not an update of the task's content"), so
 * updated_at alone would miss exactly the collision the ticket reports -
 * another agent claiming the ticket seconds before the save lands. The
 * composite catches a claim, a roster rewrite and every write that bumps
 * updated_at (create, archive/restore, the auto-scheduler) with no schema
 * change; comments write no task row, so a comment landing while the page is
 * open is not a collision. The roster sorts inside so a form's render order
 * can never disagree with the guard's read of the stored roster. */
function tb_task_version_token(int $statusId, array $assigneeIds, int|string $updatedAt): string {
    $ids = array_map('intval', $assigneeIds);
    sort($ids);
    return $statusId . ':' . implode(',', $ids) . ':' . (string)$updatedAt;
}

/** The CURRENT token of task $id, read exactly the way the guard compares it:
 * the row's status_id and updated_at plus the stored roster. Null when the
 * task is gone. */
function tb_task_version_current(PDO $pdo, int $id): ?string {
    $t = find_task($pdo, $id);
    if (!$t) return null;
    $s = $pdo->prepare('SELECT user_id FROM task_assignees WHERE task_id=?');
    $s->execute([$id]);
    return tb_task_version_token((int)$t['status_id'], array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN)), (string)$t['updated_at']);
}

/** Task #13: the stale-token decision. An ABSENT token (the field missing or
 * empty - a scripted integration, an older client, any POST that never
 * rendered the guarded form) is NOT stale: the guard protects the honest
 * stale page the ticket describes, it does not gate the board's scriptable
 * saves. Anything else counts only when it differs from the current token. */
function tb_task_version_is_stale(?string $submitted, ?string $current): bool {
    if ($submitted === null || $submitted === '') return false;
    if ($current === null) return false;
    return $submitted !== $current;
}

/** AC2's collision sentence: names the CURRENT status and the CURRENT
 * holders ("unassigned" when the roster is empty - tb_task_assignee_names()
 * answers the em dash for an empty roster) and says plainly that the save
 * was not applied. */
function tb_task_collision_message(string $statusName, string $holderNames): string {
    return 'Ticket changed while you were working: now ' . $statusName . ', assigned '
        . ($holderNames !== '' && $holderNames !== '—' ? $holderNames : 'unassigned')
        . '. Your changes were NOT applied.';
}

/** Task #13: the shared save-moment guard of the two whole-task save actions
 * (quick_task_changes and save_task's edit branch - the two surfaces the AC
 * names). Reads the CURRENT token at the save, compares it with the token
 * the form carried, and on a mismatch throws the collision exception BEFORE
 * any validation write can land - a stale save is refused whole, its comment
 * included (a collision is a collision regardless of the fields it carries).
 * $force is the collision card's "Apply my changes anyway" resubmit: the one
 * deliberate-overwrite path, which still logs its audit rows like any save.
 * A POST without a token stays unguarded (see tb_task_version_is_stale). */
function tb_task_version_guard(PDO $pdo, int $id, ?string $submittedVersion, bool $force = false): void {
    if ($force) return;
    $current = tb_task_version_current($pdo, $id);
    if ($current === null || !tb_task_version_is_stale($submittedVersion, $current)) return;
    $t = find_task($pdo, $id);
    if (!$t) return; // vanished between the reads: the caller's own checks answer
    $s = $pdo->prepare('SELECT user_id FROM task_assignees WHERE task_id=?');
    $s->execute([$id]);
    $holders = tb_task_assignee_names($pdo, array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN)));
    $st = $pdo->prepare('SELECT name FROM statuses WHERE id=?');
    $st->execute([(int)$t['status_id']]);
    $statusName = (string)$st->fetchColumn();
    throw new TbTaskCollisionException($statusName !== '' ? $statusName : ('#' . (int)$t['status_id']), $holders);
}

/** Task #13: the collision refusal - a RuntimeException subtype so the
 * dispatcher's existing catch keeps working unchanged, carrying the CURRENT
 * state (status name, holder names) the collision card renders. The message
 * is the AC2 sentence. */
final class TbTaskCollisionException extends RuntimeException {
    public function __construct(
        public readonly string $tbStatusName,
        public readonly string $tbHolderNames,
    ) {
        parent::__construct(tb_task_collision_message($tbStatusName, $tbHolderNames));
    }
}

/** Task #83: the same-name replace refusal - a RuntimeException subtype so
 * the dispatcher's existing catch keeps working unchanged. The dispatcher
 * marks the refusal on the attachments card the upload was made from
 * (request-scoped, the #196 pattern) instead of only the page toast, so the
 * failure is visible WHERE THE ATTACHMENTS ARE. */
final class TbAttachmentRefusalException extends RuntimeException {
}

/** Task #96: how far back the quick-changes replay guard looks for an
 * identical comment row. The observed serving-layer duplicate landed 23 s
 * after the original submit; the window is an order of magnitude above that
 * with room for stalled round-trips, and deliberately short enough that a
 * real repost ("the same Ack., typed again later") is the user's own visible
 * refusal - the message names the way out. Seconds, not hours: the guard is
 * a duplicate-POST absorber, not a same-text censor for the board's prose. */
const TB_QUICK_REPLAY_WINDOW = 600;

/** Task #96: the quick-changes replay probe. Answers true when THIS user
 * already saved THIS exact comment row (same task, same author, same body,
 * same requester flag) within TB_QUICK_REPLAY_WINDOW - the signature a
 * duplicated POST round-trip produces, and nothing else does. The scoping is
 * the whole guard: another agent's identical prose, the same words on a
 * different ticket and a deliberately re-typed comment after the window are
 * all real content and all pass. Read-only: the caller decides whether the
 * save refuses whole or the probe rides inside its transaction.
 *
 * The gate exists because the quick-changes path can receive one user submit
 * MORE THAN ONCE. Eddie's #91 serving-layer specimens: POST round-trips that
 * vanish with zero rows, and round-trips that land twice - the x10 serving
 * layer occasionally mangles browser POSTs below the application, where no
 * task_version token, no CSRF check and no save-guard watchdog can see them.
 * The mangled duplicate loses field keys (it rides the #47 comment-only
 * branch, which no version guard protects by design - a comment is prose,
 * never a claim on the fields) or arrives byte-identical at a moment when no
 * field went stale (an unchanged pick + comment carries the same token, so
 * the #13 guard passes and the duplicate insert lands). AC1: one submit can
 * never produce two comment rows; AC2: the second identical POST is refused
 * as a replay - no duplicate row, no false success.
 *
 * Boundaries, stated plainly: the probe is a sequential-replay absorber. A
 * strictly parallel double-execution of one POST (both requests past the
 * probe before either insert commits) stays outside its reach - the same
 * narrow window every other no-lock save on this board rides. The full-save
 * caller runs the probe inside its transaction, after the #93 write-moment
 * re-check, which bounds it further; the observed duplicate class (seconds
 * apart, sequential) is covered exactly. */
function tb_quick_comment_is_replay(PDO $pdo, int $taskId, int $userId, string $body, int $sendToRequester): bool {
    if ($body === '') return false; // an empty box saves nothing, a replay of nothing is nothing
    $s = $pdo->prepare('SELECT id FROM comments WHERE task_id=? AND user_id=? AND body=? AND send_to_requester=? AND created_at>=? LIMIT 1');
    $s->execute([$taskId, $userId, $body, $sendToRequester, time() - TB_QUICK_REPLAY_WINDOW]);
    return $s->fetchColumn() !== false;
}

/** The clickable assignee label (#297): the exact markup the three surfaces
 * rendered before (tb_user_with_activity names, 'Unassigned'/'—' when empty)
 * wrapped in a plain button the click-and-select engine opens the editor
 * from. The picked roster rides in data-tb-selected as a JSON id array; the
 * user rows must carry their id (task_assignees_by_task() selects it, the
 * task view's own query always did). $emptyLabel keeps each surface's
 * historical empty text: 'Unassigned' on the task view and the kanban card,
 * the em dash in the task list's Assignees cell. */
function tb_assignee_pick_trigger(int $taskId, array $assignees, string $emptyLabel = 'Unassigned'): string {
    $labels = [];
    foreach ($assignees as $au) { $labels[] = tb_user_with_activity($au); }
    $selected = array_values(array_filter(array_map(fn(array $u): int => (int)($u['id'] ?? 0), $assignees), fn(int $v): bool => $v > 0));
    return '<button type="button" class="tb-assignee-pick" data-tb-pick="assignees" data-tb-task-id="' . $taskId . '"'
        . ' data-tb-selected="' . h((string)json_encode($selected)) . '"'
        . ' title="Click to edit the assignees" aria-haspopup="dialog">'
        . ($labels ? implode(', ', $labels) : h($emptyLabel))
        . '</button>';
}

/** The click-and-select assignee editor's per-request assets (#297): the user
 * list the typeahead filters, the page-scoped style and the engine script.
 * Emits at most once per request (the $GLOBALS request-scoped idiom - a
 * function-level static would go stale across the suite's per-test resets)
 * and renders nothing for guests: every surface the trigger lives on is
 * behind the login wall anyway. The editor reuses the #237/#273 combobox
 * pattern - all options by default, a case-insensitive substring filter as
 * you type, keyboard navigation that never steals the focus - and saves
 * through the dedicated set_task_assignees action, so the roster save can
 * never carry a status value the rendering page went stale on. Since #9 the
 * save hands over through the shared #2 reload-continuity pair (the kanban
 * board is the surface the report names): the full-reload round-trip keeps
 * the viewport and blocks the next interaction under the curtain. Without JS
 * the triggers stay inert buttons and nothing changes. */
function tb_assignee_pick_assets(PDO $pdo): void {
    if (!user()) return;
    if (!empty($GLOBALS['TB_ASSIGN_PICK_ASSETS'])) return;
    $GLOBALS['TB_ASSIGN_PICK_ASSETS'] = true;
    $users = [];
    foreach ($pdo->query('SELECT id, display_name FROM users ORDER BY display_name, id') as $u) {
        $name = (string)($u['display_name'] ?? '');
        $users[] = ['id' => (int)$u['id'], 'name' => $name !== '' ? $name : 'Deleted user'];
    }
    // JSON_HEX_* makes the payload safe inside a raw <script> block (the
    // content is not entity-decoded there, so h() would corrupt it); the
    // attribute payloads in tb_assignee_pick_trigger() go through h()
    // instead, because attribute context does decode entities.
    ?>
    <script type="application/json" data-tb-pick-users><?=json_encode($users, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)?></script>
    <style>/* #297: the editor is page-scoped so the shared header stylesheet stays untouched. The trigger is styled to look exactly like the label it replaced. */.tb-assignee-pick{background:none;border:0;padding:0;margin:0;color:inherit;font:inherit;text-align:left;cursor:pointer}.tb-assignee-pick:focus-visible{outline:2px solid var(--bs-primary,#0d6efd);outline-offset:2px;border-radius:2px}.tb-assignee-pop{position:fixed;z-index:1060;width:min(320px,92vw);background:var(--bs-body-bg,#fff);border:1px solid var(--bs-border-color,#dee2e6);border-radius:.375rem;box-shadow:0 .5rem 1rem rgba(0,0,0,.175);padding:.5rem}.tb-assignee-pop[hidden]{display:none}.tb-assignee-pop-list{position:static;max-height:220px;overflow-y:auto;margin:.5rem 0}.tb-assignee-option{cursor:pointer}.tb-assignee-option .tb-assignee-check{visibility:hidden;margin-right:.25rem}.tb-assignee-option[aria-selected="true"]{font-weight:600}.tb-assignee-option[aria-selected="true"] .tb-assignee-check{visibility:visible}.tb-assignee-option.active{color:var(--bs-white,#fff);background:var(--bs-primary,#0d6efd);border-color:var(--bs-primary,#0d6efd)}</style>
    <script data-tb-pick-engine>
    // Task #297: the assignee label is click-and-selectable. ONE delegated
    // engine serves every trigger on the page (the task view, the task list
    // and the kanban cards - delegation because the kanban region re-renders
    // its cards every 10 seconds and per-trigger bindings would die with the
    // first swap). Click opens the typeahead editor: all users by default, a
    // case-insensitive substring filter on the name, ArrowUp/Down + Enter
    // toggle without the focus ever leaving the search input, picked options
    // get the check mark, Save posts the picked roster to the dedicated
    // set_task_assignees action (with the return URL the server
    // whitelist-checks), Cancel/Escape/outside click just closes. Since #133
    // a page scroll or a window resize never closes an open editor - the
    // panel re-anchors to its trigger (repositionPanel below) so the names
    // below the fold are reachable by scrolling. The pick
    // is a toggle set, because a task can hold several assignees - the same
    // roster semantics the quick-changes multi-select has always had.
    (function(){
        var payload=document.querySelector('script[type="application/json"][data-tb-pick-users]');
        if(!payload){return;}
        var users=[];
        try{users=JSON.parse(payload.textContent||'[]');}catch(e){users=[];}
        var csrfNode=document.querySelector('input[name="csrf"]');
        // #167: the panel carries a dedicated live "Selected: N" counter - the
        // picked count as its own always-visible element (the #134 hint lead
        // scrolls with long lists and mixes into the filter copy), updated on
        // every toggle through render() and reading the saved roster on the
        // post-save reopen (the save is a full-reload round-trip).
        var panel=null,input=null,list=null,hint=null,countEl=null,trigger=null,taskId=0,active=-1,rows=[];
        function closePanel(){
            if(!panel){return;}
            panel.hidden=true;
            if(trigger&&trigger.getAttribute){trigger.setAttribute('aria-expanded','false');trigger.focus();}
            trigger=null;
        }
        // #133: an open popup follows its trigger instead of dying. The panel
        // is position:fixed and the page moves under it when the document
        // scrolls, so the old close-on-scroll pair made every wheel tick or
        // scrollbar drag dismiss the editor - and names below the fold were
        // then unreachable (the #130 report, split as #133). Re-anchors the
        // panel to the trigger's current rect. #135 (merge re-cut): the
        // placement rules live HERE and nowhere else - open, scroll follow
        // and resize share this one math. The flip reads the trigger box's
        // own center against the window's vertical middle: above the middle
        // opens the popup below the trigger point (box.bottom+4), below it
        // opens above the point (box.top-h-4) - the point is the box center,
        // so keyboard activation and a click place the popup identically. A
        // window smaller than twice the popup height cannot flip meaningfully
        // and renders the popup centered (vertical middle); the gate fires
        // before the flip rules. Every outcome clamps inside the viewport on
        // all sides - the >= 8px floor is forced after the bottom-edge clamp
        // degrades on a popup taller than the viewport - and the horizontal
        // clamp of the previous rule stays. A detached trigger has no rect to
        // anchor to (the kanban region re-renders its cards every 10
        // seconds), so the panel closes honestly then - the user reopens
        // with one click, same as before. The scroll/resize listeners below
        // wire it in; the outside-click document handler keeps the dismissal
        // contract.
        function repositionPanel(){
            if(!panel||panel.hidden||!trigger){return;}
            if(!trigger.isConnected){closePanel();return;}
            var box=trigger.getBoundingClientRect();
            var h=panel.offsetHeight,w=panel.offsetWidth;
            var vh=window.innerHeight;
            var top;
            if(vh < 2*h){
                top=(vh-h)/2;
            }else if(box.top+box.height/2 <= vh/2){
                top=box.bottom+4;
            }else{
                top=box.top-h-4;
            }
            top=Math.max(8,Math.min(top,vh-h-8));
            var left=Math.min(Math.max(8,box.left),window.innerWidth-w-8);
            panel.style.top=top+'px';
            panel.style.left=left+'px';
        }
        function setActive(i){
            active=-1;
            if(i<0||i>=rows.length){input.removeAttribute('aria-activedescendant');return;}
            active=i;
            for(var j=0;j<rows.length;j++){
                var on=(j===i);
                rows[j].classList.toggle('active',on);
                rows[j].setAttribute('aria-selected',rows[j].getAttribute('data-tb-user-selected')==='1'||on?'true':'false');
            }
            input.setAttribute('aria-activedescendant',rows[i].id);
            if(rows[i].scrollIntoView){try{rows[i].scrollIntoView({block:'nearest'});}catch(e){/* older engines just scroll without options */}}
        }
        function render(){
            var q=input.value.trim().toLowerCase();
            list.innerHTML='';
            rows=[];
            for(var i=0;i<users.length;i++){
                var u=users[i];
                if(q!==''&&u.name.toLowerCase().indexOf(q)===-1){continue;}
                var row=document.createElement('button');
                row.type='button';
                row.className='list-group-item list-group-item-action tb-assignee-option';
                row.id='tb-assignee-opt-'+rows.length;
                row.setAttribute('role','option');
                var on=picked[u.id]===1;
                row.setAttribute('data-tb-user-id',u.id);
                row.setAttribute('data-tb-user-selected',on?'1':'0');
                row.setAttribute('aria-selected',on?'true':'false');
                var check=document.createElement('span');
                check.className='tb-assignee-check';
                check.setAttribute('aria-hidden','true');
                check.textContent='\u2713';
                row.appendChild(check);
                row.appendChild(document.createTextNode(u.name));
                rows.push(row);
                list.appendChild(row);
            }
            if(rows.length===0){
                var none=document.createElement('div');
                none.className='list-group-item tb-assignee-option disabled';
                none.setAttribute('aria-disabled','true');
                none.textContent='No matching users';
                list.appendChild(none);
            }
            setActive(-1);
            if(hint){
                // #134: the picked count leads the hint line - selections scrolled
                // out of the option list still count (the count reads the picked
                // set, not the rendered rows) and it updates on every toggle
                // because toggle() re-renders. 0 picked renders as "0 picked",
                // never hidden.
                var pickedCount=0;
                for(var pk in picked){if(Object.prototype.hasOwnProperty.call(picked,pk)&&picked[pk]===1){pickedCount++;}}
                // #167: the dedicated counter reads the same picked set - one
                // source of truth, two renderings (the hint keeps its lead).
                if(countEl){countEl.textContent='Selected: '+pickedCount;}
                var pickedLead=pickedCount+' picked';
                if(q===''){hint.textContent=pickedLead+' \u00b7 Type to filter the '+(users.length===1?'1 user':users.length+' users')+' below; picked ones carry the check.';}
                else if(rows.length===0){hint.textContent=pickedLead+' \u00b7 No user matches your search.';}
                else{hint.textContent=pickedLead+' \u00b7 '+(rows.length===1?'1 user matches.':rows.length+' of '+users.length+' users match.');}
            }
        }
        function toggle(i){
            var row=rows[i];
            if(!row){return;}
            var uid=row.getAttribute('data-tb-user-id');
            if(picked[uid]===1){delete picked[uid];row.setAttribute('data-tb-user-selected','0');}
            else{picked[uid]=1;row.setAttribute('data-tb-user-selected','1');}
            render();
        }
        function save(){
            var ids=[];
            for(var k in picked){if(Object.prototype.hasOwnProperty.call(picked,k)&&picked[k]===1){ids.push(parseInt(k,10));}}
            ids.sort(function(a,b){return a-b;});
            var form=document.createElement('form');
            form.method='post';
            var add=function(n,v){var f=document.createElement('input');f.type='hidden';f.name=n;f.value=v;form.appendChild(f);};
            add('csrf',csrfNode?csrfNode.value:'');
            add('action','set_task_assignees');
            add('id',String(taskId));
            for(var s=0;s<ids.length;s++){add('assignees[]',String(ids[s]));}
            add('return',location.search||'?');
            document.body.appendChild(form);
            // #9: the save is a full-reload round-trip - it hands over through
            // the shared #2 continuity pair so the viewport comes back where
            // the save started (both axes) under the blocking curtain, instead
            // of jumping to the top of the re-rendered board. The arm is the
            // exact line every reload-producing surface uses since #2; the
            // else branch keeps the no-asset degrade plain (form.submit()).
            if(window.TBDragReload){window.TBDragReload.submit(form);}else{form.submit();}
        }
        function openPanel(t){
            trigger=t;taskId=parseInt(t.getAttribute('data-tb-task-id'),10);
            picked={};
            var start=[];
            try{start=JSON.parse(t.getAttribute('data-tb-selected')||'[]');}catch(e){start=[];}
            for(var i=0;i<start.length;i++){picked[String(start[i])]=1;}
            if(!panel){
                panel=document.createElement('div');
                panel.className='tb-assignee-pop';
                panel.setAttribute('role','dialog');
                panel.setAttribute('aria-label','Edit assignees');
                panel.hidden=true;
                input=document.createElement('input');
                input.type='search';
                input.className='form-control form-control-sm';
                input.placeholder='Type to filter users...';
                input.setAttribute('role','combobox');
                input.setAttribute('aria-autocomplete','list');
                input.setAttribute('aria-expanded','false');
                input.autocomplete='off';
                input.setAttribute('aria-label','Search assignees');
                list=document.createElement('div');
                list.className='list-group tb-assignee-pop-list';
                list.setAttribute('role','listbox');
                list.setAttribute('aria-label','Matching users');
                hint=document.createElement('div');
                hint.className='form-text mb-0 small';
                hint.setAttribute('aria-live','polite');
                // #167: the counter element lives between the search box and
                // the option list - visible before any typing, never blank.
                countEl=document.createElement('div');
                countEl.className='form-text mb-0 small fw-semibold';
                countEl.setAttribute('data-tb-assignee-pop-count','1');
                countEl.setAttribute('aria-live','polite');
                countEl.textContent='Selected: 0';
                var buttons=document.createElement('div');
                buttons.className='d-flex gap-2 mt-2';
                var saveBtn=document.createElement('button');
                saveBtn.type='button';
                saveBtn.className='btn btn-sm btn-primary flex-grow-1';
                saveBtn.textContent='Save assignees';
                var cancelBtn=document.createElement('button');
                cancelBtn.type='button';
                cancelBtn.className='btn btn-sm btn-outline-secondary';
                cancelBtn.textContent='Cancel';
                buttons.appendChild(saveBtn);
                buttons.appendChild(cancelBtn);
                panel.appendChild(input);
                panel.appendChild(countEl);
                panel.appendChild(list);
                panel.appendChild(hint);
                panel.appendChild(buttons);
                document.body.appendChild(panel);
                saveBtn.addEventListener('click',function(){save();});
                cancelBtn.addEventListener('click',function(){closePanel();});
                input.addEventListener('input',function(){render();});
                input.addEventListener('keydown',function(ev){
                    if(ev.key==='ArrowDown'){ev.preventDefault();setActive(active+1>=rows.length?0:active+1);}
                    else if(ev.key==='ArrowUp'){ev.preventDefault();setActive(active-1<0?rows.length-1:active-1);}
                    else if(ev.key==='Enter'){ev.preventDefault();if(active>=0){toggle(active);}else if(rows.length===1){toggle(0);}}
                });
                list.addEventListener('mousedown',function(ev){
                    var row=ev.target.closest?ev.target.closest('.tb-assignee-option'):null;
                    if(row&&row.hasAttribute('data-tb-user-id')){ev.preventDefault();toggle(rows.indexOf(row));}
                });
                // #133: the wiring. The capture-phase scroll listener sees
                // every scroller on the page (the document, the kanban
                // columns, the panel's OWN names list). Only a scroll the
                // panel itself produced (its inner list; the trigger holds no
                // scroller) must be ignored - that is the list's own
                // scrolling, exactly what the AC wants usable. Everything
                // else re-anchors. Resize is not an outside click either
                // ("only an outside click or a trigger re-click closes it"):
                // it re-anchors through the same function.
                window.addEventListener('scroll',function(ev){
                    if(!panel||panel.hidden){return;}
                    if(panel.contains(ev.target)||(trigger&&trigger.contains(ev.target))){return;}
                    repositionPanel();
                },true);
                window.addEventListener('resize',function(){if(panel&&!panel.hidden){repositionPanel();}});
            }
            list.setAttribute('id','tb-assignee-list');
            input.setAttribute('aria-controls','tb-assignee-list');
            // #133: the open placement is the shared repositionPanel math -
            // open, scroll follow and resize never disagree. #135 (merge
            // re-cut): the list renders BEFORE the panel is unhidden, so
            // the shared placement reads the popup's real height (a
            // first-ever open measuring an empty list would miss the
            // small-window centering rule and the bottom-edge clamp once
            // the rows land). The middle-flip rules live in
            // repositionPanel.
            input.value='';
            render();
            panel.hidden=false;
            repositionPanel();
            t.setAttribute('aria-expanded','true');
            input.focus();
        }
        document.addEventListener('click',function(ev){
            var t=ev.target&&ev.target.closest?ev.target.closest('[data-tb-pick="assignees"]'):null;
            if(t){ev.preventDefault();if(trigger===t){closePanel();}else{openPanel(t);}return;}
            if(panel&&!panel.hidden&&trigger&&!(panel.contains(ev.target)||(trigger.contains&&trigger.contains(ev.target)))){closePanel();}
        });
        document.addEventListener('keydown',function(ev){
            if(ev.key==='Escape'&&panel&&!panel.hidden){closePanel();}
        });
    })();
    </script>
    <?php
}

/**
 * #134: the shared multiselect selected-count engine (one <script> per page,
 * idempotent - safe to call from every page branch that renders a
 * multiselect). Every surface shows a live count line at its top:
 *   - every native <select multiple> ("2 selected"),
 *   - every non-table checkbox roster (the task form's assignee box - a
 *     same-named input[type=checkbox][name*=] group of two or more rendered
 *     OUTSIDE a <table>; the task list / archive bulk row checkboxes live in
 *     tables and stay silent, their counts are the bulk buttons' own job),
 *   - the #297 assignee popup's hint line carries the picked count (wired in
 *     the picker engine itself).
 * The count reads what is actually rendered - kept values after a failed
 * save (#294 discipline) and the stored roster on edit forms count in -
 * updates on every toggle through the control's own change event, and reads
 * "0 selected" with nothing picked (never hidden). A future multiselect
 * added to a page that already ships the assets inherits the count
 * automatically - one delegated scan, no per-page forks; a MutationObserver
 * rescan covers regions added after load (collapsed areas opened, poll
 * swaps), debounced so the 10s kanban re-render never thrashes.
 */
function tb_multiselect_count_assets(): void {
    if (!empty($GLOBALS['TB_MULTI_COUNT_ASSETS'])) return;
    $GLOBALS['TB_MULTI_COUNT_ASSETS'] = true;
    ?>
    <style>.tb-multi-count{margin-bottom:.25rem}</style>
    <script data-tb-multi-count-engine>
    // #134: ONE delegated engine, every multiselect shape. See
    // tb_multiselect_count_assets() for the surface inventory and the
    // table-exclusion rule (bulk row checkboxes keep their own counts).
    (function(){
        var LABEL='selected';
        function countOf(el){
            if(el.tagName==='SELECT'&&el.multiple){
                if(el.selectedOptions)return el.selectedOptions.length;
                var n=0,os=el.options;
                for(var i=0;i<os.length;i++){if(os[i].selected)n++;}
                return n;
            }
            var n=0,boxes=el.querySelectorAll('input[type="checkbox"]');
            for(var j=0;j<boxes.length;j++){if(boxes[j].checked)n++;}
            return n;
        }
        function lineFor(el){
            var prev=el.previousElementSibling;
            if(prev&&prev.hasAttribute('data-tb-multi-count'))return prev;
            var line=document.createElement('div');
            line.className='form-text small tb-multi-count';
            line.setAttribute('data-tb-multi-count','1');
            line.setAttribute('aria-live','polite');
            el.parentNode.insertBefore(line,el);
            return line;
        }
        function wire(el){
            if(el.hasAttribute('data-tb-multi-count-wired'))return;
            el.setAttribute('data-tb-multi-count-wired','1');
            var line=lineFor(el);
            var update=function(){line.textContent=countOf(el)+' '+LABEL;};
            el.addEventListener('change',update);
            update();
        }
        function scan(root){
            if(!root||!root.querySelectorAll)return;
            var i;
            var sels=root.querySelectorAll('select[multiple]');
            for(i=0;i<sels.length;i++)wire(sels[i]);
            var groups={};
            var boxes=root.querySelectorAll('input[type="checkbox"]');
            for(i=0;i<boxes.length;i++){
                var n=boxes[i].getAttribute('name')||'';
                if(n.indexOf('[]')===-1)continue;
                (groups[n]=groups[n]||[]).push(boxes[i]);
            }
            for(var g in groups){
                if(!Object.prototype.hasOwnProperty.call(groups,g))continue;
                var gx=groups[g];
                if(gx.length<2)continue;
                // The closest COMMON ancestor of the whole group - each roster
                // row wraps its own checkbox (.form-check), so the host is the
                // scrollable roster box one level up, never the row.
                var host=gx[0].parentNode;
                while(host&&host!==document.body){
                    var all=true;
                    for(var k=0;k<gx.length;k++){if(!host.contains(gx[k])){all=false;break;}}
                    if(all)break;
                    host=host.parentNode;
                }
                if(host&&host!==document.body&&!host.closest('table'))wire(host);
            }
        }
        // #167: the task form's Assignees label badge - the same live count
        // next to the field label (AC shape), one delegated listener for the
        // whole document; it only acts when a badge actually renders, so the
        // pages that ship the assets without the badge stay silent. Zero
        // renders as "Selected: 0", never blank.
        document.addEventListener('change',function(ev){
            var b=ev.target&&ev.target.nodeType===1?ev.target:null;
            if(!b||b.type!=='checkbox'||(b.getAttribute('name')||'').indexOf('assignees')===-1)return;
            var scope=b.closest('form')||document;
            var badge=scope.querySelector('[data-tb-assignee-count]');
            if(!badge)return;
            var boxes=scope.querySelectorAll('input[type="checkbox"][name="assignees[]"]');
            var n=0;
            for(var i=0;i<boxes.length;i++){if(boxes[i].checked)n++;}
            badge.textContent='Selected: '+n;
        });
        scan(document);
        if(window.MutationObserver){
            var pending=[];
            var t=null;
            var mo=new MutationObserver(function(muts){
                for(var i=0;i<muts.length;i++){
                    var ad=muts[i].addedNodes;
                    for(var j=0;j<ad.length;j++){if(ad[j].nodeType===1)pending.push(ad[j]);}
                }
                if(!pending.length)return;
                if(t)clearTimeout(t);
                t=setTimeout(function(){
                    var batch=pending;pending=[];
                    for(var i=0;i<batch.length;i++)scan(batch[i]);
                },200);
            });
            mo.observe(document.body,{childList:true,subtree:true});
        }
    })();
    </script>
    <?php
}

/**
 * #167: the live "Selected: N" badge for the task form's Assignees label -
 * the server renders the stored-roster count (what the checkboxes below show
 * at render time) and the #134 engine's delegated listener keeps it live on
 * every check/uncheck. Zero renders as "Selected: 0", never blank.
 */
function tb_assignee_selected_badge(int $n): string {
    return '<span class="badge text-bg-secondary ms-1" id="task-assignee-count"'
        . ' data-tb-assignee-count="1" aria-live="polite"'
        . ' title="How many assignees are ticked in the box below">'
        . 'Selected: ' . $n . '</span>';
}

/**
 * Assignees for several tasks in one query, keyed by task id: each entry is a
 * list of rows (display_name + last_seen_at) ready for tb_user_with_activity().
 * Tasks without any assignee are simply absent from the result. Replaces the
 * per-row query the task list used to run for every rendered row.
 *
 * @return array<int, array<int, array<string,mixed>>>
 */
function task_assignees_by_task(PDO $pdo, array $taskIds): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $taskIds), fn($v) => $v > 0)));
    if (!$ids) return [];
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    // #297: u.id rides along so the click-and-select assignee editor can name
    // the exact picked roster in its data-tb-selected payload - the label
    // consumers below only read the display fields, the id is additive.
    $s = $pdo->prepare('SELECT a.task_id, u.id, u.display_name, u.last_seen_at, u.logged_out FROM task_assignees a JOIN users u ON u.id=a.user_id WHERE a.task_id IN (' . $placeholders . ')');
    $s->execute($ids);
    $assignees = [];
    foreach ($s->fetchAll() as $row) {
        $assignees[(int)$row['task_id']][] = $row;
    }
    return $assignees;
}

/**
 * Assignees for several projects in one query, keyed by project id (the
 * project list equivalent of task_assignees_by_task()).
 *
 * @return array<int, array<int, array<string,mixed>>>
 */
function project_assignees_by_project(PDO $pdo, array $projectIds): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $projectIds), fn($v) => $v > 0)));
    if (!$ids) return [];
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $s = $pdo->prepare('SELECT pa.project_id, u.display_name, u.last_seen_at, u.logged_out FROM project_assignees pa JOIN users u ON u.id=pa.user_id WHERE pa.project_id IN (' . $placeholders . ')');
    $s->execute($ids);
    $assignees = [];
    foreach ($s->fetchAll() as $row) {
        $assignees[(int)$row['project_id']][] = $row;
    }
    return $assignees;
}

/** A task is archived when its archived_at column carries a non-empty value. */
function task_is_archived(array $task): bool {
    $archivedAt = $task['archived_at'] ?? null;
    return $archivedAt !== null && $archivedAt !== '';
}

/**
 * Applies a creator-or-admin guarded action to a list of ids, one query pair
 * reused for the whole batch. Returns how many were applied and skipped.
 *
 * @return array{done: int, skipped: int}
 */
function tb_bulk_apply(PDO $pdo, array $ids, string $checkSql, string $actionSql, array $actionParams = []): array {
    $check = $pdo->prepare($checkSql);
    $act = $pdo->prepare($actionSql);
    $done = 0;
    $skipped = 0;
    foreach ($ids as $id) {
        $check->execute([(int)$id]);
        $creator = (int)$check->fetchColumn();
        if (is_admin() || $creator === (int)user()['id']) {
            // The extra params ride ahead of the id (e.g. the epoch stamps the
            // bulk archive writes, #108).
            $act->execute([...$actionParams, (int)$id]);
            $done++;
        } else {
            $skipped++;
        }
    }
    return ['done' => $done, 'skipped' => $skipped];
}

/** Flash text for a bulk action, e.g. "2 tasks archived. 1 skipped: ...". */
function tb_bulk_flash(int $done, int $skipped, string $noun, string $doneLabel, string $skipHint): string {
    return $done . ' ' . $noun . ($done === 1 ? '' : 's') . ' ' . $doneLabel . '.'
        . ($skipped ? ' ' . $skipped . ' skipped: ' . $skipHint : '');
}

/**
 * Builds the payload stored in $_SESSION['user'] from a users row. The single
 * place that shapes the signed-in user's session: whenever the session is
 * rebuilt (sign-in, self-edit on the admin Users page) every field survives,
 * including the theme preference - dropping it used to flip dark mode back to
 * light after renaming your own account (#61).
 *
 * @param array<string,mixed> $u A row from the users table.
 * @return array{id:int,username:string,display_name:string,role:string,theme:string,last_seen_at:mixed}
 */
function tb_session_user(array $u): array {
    return [
        'id' => (int)$u['id'],
        'username' => (string)$u['username'],
        'display_name' => (string)$u['display_name'],
        'role' => (string)$u['role'],
        'theme' => normalize_theme($u['theme'] ?? null),
        'last_seen_at' => $u['last_seen_at'] ?? null,
        'logged_out' => (int)($u['logged_out'] ?? 0),
        // #15: the epoch the session was opened with. The per-request account
        // state check compares it against users.sess_epoch - a mismatch means
        // the account was blocked meanwhile and the session is dead.
        'sess_epoch' => (int)($u['sess_epoch'] ?? 0),
    ];
}

/**
 * Blocked-account enforcement (#15): the signed-in session is valid only
 * while the account is unblocked and the row's session epoch still matches
 * the epoch the session was opened with. Pure check - the caller destroys
 * the session and redirects when this answers false, so the verdict stays
 * unit-testable without a live redirect.
 *
 * A missing row (account deleted under a live session) also answers false:
 * there is no account left to be signed in as.
 */
function tb_account_state_ok(PDO $pdo): bool {
    $u = user();
    if ($u === null) return true;   // anonymous requests carry no account state
    $st = $pdo->prepare('SELECT blocked, sess_epoch FROM users WHERE id = ?');
    $st->execute([(int)$u['id']]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) return false;
    if ((int)$row['blocked'] === 1) return false;
    if ((int)$row['sess_epoch'] !== (int)($u['sess_epoch'] ?? 0)) return false;
    return true;
}

/**
 * Destroys the current session completely: clears the session data, removes
 * the server-side storage and expires the session cookie on the client.
 */
function tb_session_destroy(): void {
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $p['path'],
            'domain' => $p['domain'],
            'secure' => (bool)$p['secure'],
            'httponly' => (bool)$p['httponly'],
            'samesite' => 'Lax',
        ]);
        // (#58) The liveness marker dies with the session on every deliberate
        // end: sign-out, the idle timeout and the blocked/epoch enforcement
        // all leave no marker behind, so the next anonymous landing stays the
        // plain silent redirect those flows always answered with. Only a
        // session the board never ended on purpose (hosting-side storage
        // loss) keeps the marker, and exactly that case may name the loss on
        // the sign-in page.
        tb_alive_cookie_send(0);
    }
}

/** (#58) The liveness-marker cookie's name: one cookie, one job - it proves
 * the board signed this browser in at some point without depending on the
 * session storage that hosting-side loss can take away. */
function tb_alive_cookie_name(): string {
    return 'tb_alive';
}

/** (#58) Sends (or expires, with $expires = 0 meaning a past date) the
 * liveness-marker cookie with the same hardened attributes the session
 * cookie uses, so it never travels a weaker channel than the session. */
function tb_alive_cookie_send(int $expires): void {
    if (!ini_get('session.use_cookies')) return;
    $p = session_get_cookie_params();
    setcookie(tb_alive_cookie_name(), '1', [
        'expires' => $expires === 0 ? time() - 42000 : $expires,
        'path' => $p['path'],
        'domain' => $p['domain'],
        'secure' => (bool)$p['secure'],
        'httponly' => (bool)$p['httponly'],
        'samesite' => 'Lax',
    ]);
}

/** (#58) Marks the browser as having been signed in: one 30-day marker set
 * at every successful sign-in. Deliberate session ends expire it (see
 * tb_session_destroy), so only an un-ended loss keeps it - the discriminator
 * the login redirect and the lost-POST CSRF answer key on. */
function tb_alive_cookie_set(): void {
    tb_alive_cookie_send(time() + 2592000);
}

/** (#58) True when this browser carries a liveness marker the board did not
 * end on purpose: the session it belonged to is gone from the board's side. */
function tb_alive_lost(): bool {
    return ($_COOKIE[tb_alive_cookie_name()] ?? '') === '1';
}

/** (#58) The login redirect for a request the auth gate throws out. Every
 * branch keys on the liveness marker: a form POST whose browser was signed
 * in names the unsaved submission, a signed-in browser whose session vanished
 * names the loss, and a browser the board never signed in - anonymous
 * visitors included, even when they carry a fresh CSRF token - keeps the
 * exact silent redirect it always was. A lost submission can only belong to
 * a browser that had a session to lose. */
function tb_login_redirect_target(): string {
    if (!tb_alive_lost()) return '?page=login';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) return '?page=login&lost=2';
    return '?page=login&lost=1';
}

/**
 * Character length that does not hard-require ext-mbstring: falls back to
 * iconv and finally to byte length when neither Unicode extension exists.
 */
function tb_char_length(string $value): int {
    if (function_exists('mb_strlen')) {
        return (int)mb_strlen($value, 'UTF-8');
    }
    if (function_exists('iconv_strlen')) {
        return (int)(iconv_strlen($value, 'UTF-8') ?: strlen($value));
    }
    return strlen($value);
}

/** Storage location for the login throttle bucket of one client key. */
function tb_login_throttle_file(string $key): string {
    return sys_get_temp_dir() . '/tb-login-' . hash('sha256', $key);
}

/**
 * Sign-in brute-force throttle: returns true when 10 or more failed sign-in
 * attempts were recorded for this client key within the last 10 minutes.
 */
function tb_login_throttled(string $key): bool {
    $raw = @file_get_contents(tb_login_throttle_file($key));
    if ($raw === false) return false;
    $data = json_decode($raw, true);
    $fails = is_array($data) && is_array($data['fails'] ?? null) ? $data['fails'] : [];
    $cutoff = time() - 600;
    $recent = array_filter($fails, fn($t) => is_int($t) && $t >= $cutoff);
    return count($recent) >= 10;
}

/** Records one failed sign-in attempt for the given client key. */
function tb_login_throttle_fail(string $key): void {
    $file = tb_login_throttle_file($key);
    $raw = @file_get_contents($file);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    $fails = is_array($data) && is_array($data['fails'] ?? null) ? $data['fails'] : [];
    $cutoff = time() - 600;
    $fails = array_values(array_filter($fails, fn($t) => is_int($t) && $t >= $cutoff));
    $fails[] = time();
    @file_put_contents($file, json_encode(['fails' => $fails]), LOCK_EX);
}

/** Clears the throttle bucket for the given client key after a successful sign-in. */
function tb_login_throttle_clear(string $key): void {
    @unlink(tb_login_throttle_file($key));
}

// Sortable list helpers, shared by every CRUD list page (Tasks today,
// Projects and future CRUDs later). Clicking a column name reorders the
// list; the sort column/direction travel in the ?sort= and ?dir= query
// parameters and are validated against an allowlist, so the values can
// never inject SQL.

/**
 * Reads the requested sort from $_GET and validates it against $columns
 * (user-facing key => raw SQL fragment). Each fragment must contain the
 * {dir} placeholder, which is replaced with ASC or DESC so every part of
 * a multi-column fragment follows the chosen direction. Returns the safe
 * state to render headers with: the chosen key, the direction, and the
 * ORDER BY fragment. Anything unknown falls back to the given defaults.
 */
function sort_state(array $columns, string $defaultKey, string $defaultDir = 'asc'): array {
    $key = (string)($_GET['sort'] ?? '');
    if (!array_key_exists($key, $columns)) $key = $defaultKey;
    $dir = strtolower(trim((string)($_GET['dir'] ?? '')));
    if (!in_array($dir, ['asc', 'desc'], true)) $dir = $defaultDir;
    return ['key' => $key, 'dir' => $dir, 'sql' => str_replace('{dir}', strtoupper($dir), $columns[$key])];
}

/**
 * Returns the query parameter override that a column header link needs to
 * order the list by $key: clicking an unsorted (or ascending) column sorts
 * ascending first, clicking it again flips to descending. Merge the result
 * into the page's own URL builder so existing filters are kept; the page
 * number is intentionally not carried over so a new sort starts at page 1.
 */
function sort_toggle(string $key, array $current): array {
    $dir = ($current['key'] === $key && $current['dir'] === 'asc') ? 'desc' : 'asc';
    return ['sort' => $key, 'dir' => $dir];
}

/**
 * Renders a sortable <th> header cell. $url is the fully built link the
 * column header should point to (typically the page's list URL merged with
 * sort_toggle()). The active column shows a direction arrow and exposes
 * aria-sort for assistive technology.
 */
function sort_header(string $label, string $key, array $current, string $url): string {
    $isActive = ($current['key'] === $key);
    $ariaSort = $isActive ? ' aria-sort="' . ($current['dir'] === 'asc' ? 'ascending' : 'descending') . '"' : '';
    $arrow = $isActive ? '<span aria-hidden="true"> ' . ($current['dir'] === 'asc' ? '&#9650;' : '&#9660;') . '</span>' : '';
    $nextDir = (!$isActive || $current['dir'] === 'asc') ? 'descending' : 'ascending';
    return '<th' . $ariaSort . '><a class="text-decoration-none" href="' . h($url) . '" title="Order by ' . h($label) . '" aria-label="Order by ' . h($label) . ', currently ' . ($isActive ? $current['dir'] : 'unsorted') . ', activate to sort ' . $nextDir . '">' . h($label) . $arrow . '</a></th>';
}

// --- Multi-select list filters (Task #25) -----------------------------------
//
// The CRUD list pages (Tasks, Templates) filter their rows through dropdowns.
// Since #25 those dropdowns accept several values at once: the form fields
// submit arrays (?assignee[]=2&assignee[]=5). These helpers normalize filter
// input, keep it safe (ids are cast, keywords are matched exactly, everything
// else is ignored) and preserve multi-value filters across the generated
// list URLs (pagination, sort headers, bulk-action return links).

/**
 * Reads one list-filter query parameter from $_GET and normalizes it to a
 * clean array of scalar strings, regardless of how it arrived:
 *  - missing or empty                        -> []
 *  - a scalar ("?assignee=5")                -> ['5']      (legacy links)
 *  - an array ("?assignee[]=5&assignee[]=7") -> ['5','7']  (multi-select form)
 * Nulls, empty strings and duplicates are dropped and array keys are ignored,
 * so "?assignee[]=5" and "?assignee[0]=5" behave identically. The values stay
 * strings; casting to ids or matching keywords happens in filter_split().
 *
 * @return string[]
 */
function filter_values(string $key): array {
    $raw = $_GET[$key] ?? [];
    if (!is_array($raw)) {
        $raw = [$raw];
    }
    $values = [];
    foreach ($raw as $value) {
        if ($value === null) {
            continue;
        }
        $value = (string)$value;
        if ($value === '') {
            continue;
        }
        $values[] = $value;
    }
    return array_values(array_unique($values));
}

/**
 * Splits normalized filter values (see filter_values()) into recognized
 * special keywords and positive integer ids, keeping first-seen order.
 * Anything else is ignored, so a hand-crafted URL can never inject anything
 * unexpected: every id reaches the query as a bound parameter and every
 * keyword is compared as an exact string. Ids are validated strictly with
 * FILTER_VALIDATE_INT (no numeric-prefix surprises like (int)"1) OR 1=1--"
 * silently becoming 1) and capped to the INT UNSIGNED range of the id
 * columns, so even an out-of-range value can never upset a strict MySQL.
 *
 * @param string[] $values   normalized filter values
 * @param string[] $keywords special values to recognize, e.g. ['unassigned', 'none']
 * @return array{keywords: string[], ids: int[]}
 */
function filter_split(array $values, array $keywords): array {
    $keywords = array_flip($keywords);
    $out = ['keywords' => [], 'ids' => []];
    foreach ($values as $value) {
        if (isset($keywords[$value])) {
            $out['keywords'][] = $value;
            continue;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if ($id !== false && $id > 0 && $id <= 4294967295) {
            $out['ids'][] = $id;
        }
    }
    $out['keywords'] = array_values(array_unique($out['keywords']));
    $out['ids'] = array_values(array_unique($out['ids']));
    return $out;
}

/**
 * Builds the "?,?,?" placeholder list for an IN (...) clause. $count below 1
 * yields a single placeholder so the generated SQL is always well-formed;
 * callers only use the result when they actually have ids to bind.
 */
function tb_in_placeholders(int $count): string {
    return implode(',', array_fill(0, max(1, $count), '?'));
}

/**
 * Builds the task filter WHERE fragment the task list and the kanban board
 * (#43) share, straight from the request URL: archived tasks are always
 * hidden, the assignee/creator/status/parent/project multi-select filters
 * combine OR inside one dropdown and AND across dropdowns, and ?q= searches
 * the title and description. Every id reaches the query as a bound parameter
 * and unknown values are ignored, so a URL can never inject SQL.
 *
 * Returns the SQL fragment (starting with a condition, no leading WHERE)
 * plus the normalized filter values, so the shared filter card can mark the
 * selected options and the page can build links that keep the filters.
 * statusIds carries the same validated status ids the WHERE clause filtered
 * on (empty when no status filter is active), so a view can align its
 * presentation with the query - the kanban board renders only the selected
 * status columns (#105).
 *
 * @return array{where: string[], params: array<int,string|int>, fAssignees: string[], fCreators: string[], fStatuses: string[], fParents: string[], fProjects: string[], projectIds: int[], statusIds: int[], fMine: bool}
 */
function tb_task_filters_where(bool $withWorkflowFilter = true): array {
    $where = ['t.archived_at IS NULL']; // archived tasks (#12) are shown only in the archive
    $params = [];
    $fAssignees = filter_values('assignee');
    $assigneeFilter = filter_split($fAssignees, ['unassigned']);
    if ($assigneeFilter['keywords'] || $assigneeFilter['ids']) {
        $assigneeConds = [];
        if ($assigneeFilter['keywords']) $assigneeConds[] = 'NOT EXISTS(SELECT 1 FROM task_assignees ax WHERE ax.task_id=t.id)';
        if ($assigneeFilter['ids']) {
            $assigneeConds[] = 'EXISTS(SELECT 1 FROM task_assignees ax WHERE ax.task_id=t.id AND ax.user_id IN (' . tb_in_placeholders(count($assigneeFilter['ids'])) . '))';
            array_push($params, ...$assigneeFilter['ids']);
        }
        $where[] = '(' . implode(' OR ', $assigneeConds) . ')';
    }
    // Creator filter (#196): the account that made the task (tasks.created_by).
    // Ids only - every task has exactly one creator, so the dropdown needs no
    // special keyword (the "Unassigned" analogue the assignee filter has does
    // not exist here). The values ride the same filter_values()/filter_split()
    // normalization as every other multi-select, so a crafted URL with a
    // keyword or a garbage value filters nothing instead of erroring.
    $fCreators = filter_values('creator');
    $creatorIds = filter_split($fCreators, [])['ids'];
    if ($creatorIds) {
        $where[] = 't.created_by IN (' . tb_in_placeholders(count($creatorIds)) . ')';
        array_push($params, ...$creatorIds);
    }
    $fStatuses = filter_values('status');
    $statusIds = filter_split($fStatuses, [])['ids'];
    if ($statusIds) {
        $where[] = 't.status_id IN (' . tb_in_placeholders(count($statusIds)) . ')';
        array_push($params, ...$statusIds);
    }
    $fParents = filter_values('parent');
    $parentFilter = filter_split($fParents, ['none']);
    if ($parentFilter['keywords'] || $parentFilter['ids']) {
        $parentConds = [];
        if ($parentFilter['keywords']) $parentConds[] = 't.parent_id IS NULL';
        if ($parentFilter['ids']) {
            $parentConds[] = 't.parent_id IN (' . tb_in_placeholders(count($parentFilter['ids'])) . ')';
            array_push($params, ...$parentFilter['ids']);
        }
        $where[] = '(' . implode(' OR ', $parentConds) . ')';
    }
    $fProjects = filter_values('project');
    // 'No project' option (#28): the keyword filters tasks without a project,
    // ids filter by project; both may be combined (OR), like the parent filter.
    $projectFilter = filter_split($fProjects, ['none']);
    $projectIds = $projectFilter['ids'];
    if ($projectFilter['keywords'] || $projectFilter['ids']) {
        $projectConds = [];
        if ($projectFilter['keywords']) $projectConds[] = 't.project_id IS NULL';
        if ($projectFilter['ids']) {
            $projectConds[] = 't.project_id IN (' . tb_in_placeholders(count($projectFilter['ids'])) . ')';
            array_push($params, ...$projectFilter['ids']);
        }
        $where[] = '(' . implode(' OR ', $projectConds) . ')';
    }
    // Department filter (#270): the department a task's workflow is filed
    // under. A task without a workflow has no department and drops out while
    // the filter is active - the same strict reading the status filter uses
    // (ids only, no special keyword). Ids only, validated like every other
    // multi-select, so a crafted URL filters nothing instead of erroring.
    $fDepartments = filter_values('department');
    $departmentIds = filter_split($fDepartments, [])['ids'];
    if ($departmentIds) {
        $where[] = 't.workflow_id IN (SELECT w2.id FROM workflows w2 WHERE w2.department_id IN (' . tb_in_placeholders(count($departmentIds)) . '))';
        array_push($params, ...$departmentIds);
    }
    // Workflow filter (#270): the tasks scoped to one of the picked
    // workflows. On the kanban page the board picker owns the workflow key
    // (it switches which BOARD renders), so the caller there passes false
    // and the key is never read as a task filter - the two meanings can
    // never mix in one request.
    $fWorkflows = $withWorkflowFilter ? filter_values('workflow') : [];
    $workflowFilterIds = filter_split($fWorkflows, [])['ids'];
    if ($workflowFilterIds) {
        $where[] = 't.workflow_id IN (' . tb_in_placeholders(count($workflowFilterIds)) . ')';
        array_push($params, ...$workflowFilterIds);
    }
    if (!empty($_GET['q'])) {
        $tbTerm = str_replace(['|', '%', '_'], ['||', '|%', '|_'], (string)$_GET['q']);
        $where[] = "(t.title LIKE ? ESCAPE '|' OR t.description LIKE ? ESCAPE '|')";
        $params[] = '%' . $tbTerm . '%';
        $params[] = '%' . $tbTerm . '%';
    }
    // Scheduled only (#251): the checkbox filters the list to the tasks the
    // auto-scheduler (#18) will keep reopening - the ones with a stored
    // schedule period. The value must be exactly '1' (the checkbox's own
    // value): any other scalar or a crafted array is simply no filter, the
    // same strictness the adv=1/0 panel-state key uses.
    $fScheduled = filter_query_value('scheduled') === '1';
    if ($fScheduled) {
        $where[] = "(t.schedule_period IS NOT NULL AND t.schedule_period <> '')";
    }
    // My tasks (#99 T10): the Board menu's "My tasks" link lands on the list
    // with mine=1 and the view narrows to the signed-in user's own open work -
    // assigned to them (the session user; a session-less caller matches user 0,
    // which no row does, so the filter degrades to an empty list, never to an
    // unfiltered one) and not in a completion status, on top of the standing
    // not-archived base. That is the exact open-work set user_active_load()
    // counts for the T5 capacity math, so the link and the load numbers can
    // never disagree. Strictness like scheduled=1: only the exact value '1'
    // filters - a crafted mine[]=1 or mine=0 is simply no filter.
    $fMine = filter_query_value('mine') === '1';
    if ($fMine) {
        $where[] = 'EXISTS(SELECT 1 FROM task_assignees ax WHERE ax.task_id=t.id AND ax.user_id=?)';
        $params[] = (int)(user()['id'] ?? 0);
        $where[] = 't.status_id IN (SELECT mst.id FROM statuses mst WHERE mst.is_done=0)';
    }
    return ['where' => $where, 'params' => $params, 'fAssignees' => $fAssignees, 'fCreators' => $fCreators, 'fStatuses' => $fStatuses, 'fParents' => $fParents, 'fProjects' => $fProjects, 'fDepartments' => $fDepartments, 'fWorkflows' => $fWorkflows, 'projectIds' => $projectIds, 'statusIds' => $statusIds, 'fScheduled' => $fScheduled, 'fMine' => $fMine];
}

/**
 * The display names of the projects a list view is filtered on, in the order
 * they were picked - the source of the shared "Project(s): ..." header badge
 * the task list, the kanban board and the waterflow chart render (#164).
 * Unknown ids resolve to nothing; a filter on them shows no badge, exactly
 * like the pre-#164 task list badge behaved.
 */
function tb_project_names_by_ids(PDO $pdo, array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($v) => $v > 0)));
    if (!$ids) return [];
    $q = $pdo->prepare('SELECT id,name FROM projects WHERE id IN (' . tb_in_placeholders(count($ids)) . ')');
    $q->execute($ids);
    $namesById = array_column($q->fetchAll(), 'name', 'id');
    $names = [];
    foreach ($ids as $id) { if (isset($namesById[$id])) $names[] = $namesById[$id]; }
    return $names;
}

/**
 * Carries one filter parameter from a request into a query string builder:
 * scalars pass through as strings, arrays pass through as arrays so
 * http_build_query() re-emits them as filter[0]=...&filter[1]=... (which PHP
 * parses back into an array). Empty and blank values are dropped entirely.
 * $source defaults to $_GET (the list page URLs); the saved-search save
 * handler (#29) passes $_POST so the same normalization builds the stored
 * query string.
 *
 * @return string[]|string|null
 */
function filter_query_value(string $key, ?array $source = null) {
    $value = ($source ?? $_GET)[$key] ?? null;
    if ($value === null || $value === '') {
        return null;
    }
    if (is_array($value)) {
        $value = array_values(array_filter(array_map('strval', $value), fn($v) => $v !== ''));
        return $value === [] ? null : $value;
    }
    return (string)$value;
}

// --- Saved searches (Task #29) ----------------------------------------------
//
// The task list is fully URL-driven: every dropdown and the search box submit
// into ?q=/?assignee[]=/... and nothing about a filtered list lives in the
// session or a cookie. A saved search therefore stores exactly that URL part
// under a name (the user's "actual search link"), and the list page renders
// the stored links in a dropdown. These helpers build the canonical query
// string that gets stored; the list page itself keeps validating every
// parameter when the link is opened, so a stored value can never do more than
// a hand-typed URL could.

/** Request keys a saved search stores, in canonical order. */
const TASK_BOARD_SEARCH_KEYS = ['q', 'assignee', 'creator', 'status', 'parent', 'project', 'department', 'workflow', 'scheduled', 'mine', 'sort', 'dir'];

// Upload allowlist (#53, #32): one list for the task attachments and the
// know-how attachments, so both upload surfaces accept exactly the same
// file types and the finfo-checked MIME must match it before a file is
// stored. The diff subtypes (#32): a bare .patch/.diff detects as
// text/x-diff or text/x-patch depending on the libmagic database (some map
// plain patch text to text/plain, some to the subtype) - the subtypes ride
// the list so the board's core merge artifact attaches without being zipped.
const TASK_BOARD_UPLOAD_MIMES = ['image/jpeg', 'image/png', 'image/gif', 'application/pdf', 'text/plain', 'text/x-diff', 'text/x-patch', 'application/zip', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];

// The sniff-vs-extension tie-break (#82): finfo reads the CONTENT, and
// tag-dense plain-text prose sniffs as text/html (a UAT evidence naming the
// <title> assertion) or even text/csv - types the allowlist does not carry,
// so the text/plain entry stayed unreachable for exactly the files the
// board's evidence workflow produces (the #32 round faced the same sniff
// instability from the other side and extended the list; here the sniffed
// type is NOT allowlisted at all, so the shape differs: the extension gets
// the last word under a text/* sniff only). The rule, one source for all
// four upload paths (task, project, know-how, message): the sniff decides
// first and an allowlisted answer returns unchanged; under a text/* sniff
// only, the file's own extension may re-declare a type the allowlist
// carries; a non-text sniff (a binary mislabeled .txt) never falls back.
// The map carries no markup entry, so a real .html/.htm stays refused -
// the fallback can never admit a type the list does not already allow.
const TASK_BOARD_UPLOAD_TEXT_EXTENSION_MIMES = [
    'txt' => 'text/plain', 'text' => 'text/plain', 'log' => 'text/plain',
    'md' => 'text/plain', 'csv' => 'text/plain',
    'patch' => 'text/x-patch', 'diff' => 'text/x-diff',
];

/** The effective upload MIME for a candidate file (#82): the finfo sniff,
 * with the #82 text/* extension tie-break. The caller keeps the allowlist
 * check and the refusal, so the error message stays the honest one. */
function tb_upload_mime(string $tmpName, string $originalName): string {
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($tmpName);
    if (in_array($mime, TASK_BOARD_UPLOAD_MIMES, true)) return $mime;
    if (str_starts_with($mime, 'text/')) {
        $ext = strtolower((string)pathinfo($originalName, PATHINFO_EXTENSION));
        $declared = TASK_BOARD_UPLOAD_TEXT_EXTENSION_MIMES[$ext] ?? '';
        if ($declared !== '' && in_array($declared, TASK_BOARD_UPLOAD_MIMES, true)) return $declared;
    }
    return $mime;
}

// ---- "?" help tooltips (#1) --------------------------------------------------
// The board used to carry every field's explanation as a visible form-text
// block under the control: the UI grew walls of small print, the forms lost
// their alignment and the one fact a visitor needed drowned in the text they
// did not (the #1 report names the advanced search form's narrowing sentence
// and a handful of create-form examples, then "so many more" everywhere). The
// pattern this replaces: ONE renderer, tb_help() - it prints only a small
// question-mark icon inline, the sentence rides the data-tb-help attribute,
// and the bootstrap Tooltip the render_footer init script wires onto every
// .tb-help icon shows it on hover, on focus (keyboard users) or on click/tap
// (touch), closing on Escape and on an outside click. Nothing is lost: the
// exact sentences that used to render keep rendering - inside the tooltip.
// One abstraction, every surface: the same icon shape and the same engine on
// the filter card, the task form, the quick-changes form and the board.

/**
 * The "?" help icon (#1): the only thing that renders inline. The helper text
 * is attribute-escaped here and shown by the bootstrap Tooltip the init
 * script attaches - $html true hands the caller's own safe markup (the
 * workflow pick's tooltip carries the Workflows link, built with h() around
 * the dynamic parts) to bootstrap with its sanitizer allowlist intact.
 */
function tb_help(string $text, bool $html = false): string {
    if ($html) {
        // The caller's own safe markup rides a hidden child instead of an
        // attribute: the init script reads the child's innerHTML as the
        // tooltip title (bootstrap's sanitizer allowlist still applies), so a
        // link inside the tooltip keeps working and nothing needs double
        // escaping.
        return '<span class="tb-help" tabindex="0" role="button" aria-label="Help"><span class="tb-help-content" hidden>' . $text . '</span>?</span>';
    }
    return '<span class="tb-help" tabindex="0" role="button" aria-label="Help" data-tb-help="' . h($text) . '">?</span>';
}

/** The subset of TASK_BOARD_SEARCH_KEYS that actually filters the list; at least one must be present for a search to be worth saving. */
const TASK_BOARD_SEARCH_FILTER_KEYS = ['q', 'assignee', 'creator', 'status', 'parent', 'project', 'department', 'workflow', 'scheduled', 'mine'];

/** Keys that carry a single value on the list page (the rest submit arrays).
 * #270 round 2 adds 'workflow': the filter is a single select now - the
 * stored queries stay canonical scalar (?workflow=5), while the legacy
 * workflow[] rows keep replaying (the WHERE reads both shapes through
 * filter_values()). */
const TASK_BOARD_SEARCH_SCALAR_KEYS = ['q', 'scheduled', 'mine', 'sort', 'dir', 'workflow'];

/**
 * Builds the canonical saved-search query string from request-shaped values
 * ($_POST in the save handler, but any array works for unit tests): every
 * TASK_BOARD_SEARCH_KEYS entry passes through filter_query_value(), scalar
 * keys collapse a crafted array to its first value so the stored link can
 * never hit the list page with an array ?q=. Unknown keys (page, p, csrf,
 * action, ...) are dropped. Returns null when none of the real filter keys
 * is present, e.g. only the sort direction was picked - such a link would
 * just re-open the plain list, which is not a search.
 */
function tb_saved_search_query(array $source): ?string {
    $qs = [];
    foreach (TASK_BOARD_SEARCH_KEYS as $key) {
        $value = filter_query_value($key, $source);
        if ($value === null) {
            continue;
        }
        if (in_array($key, TASK_BOARD_SEARCH_SCALAR_KEYS, true) && is_array($value)
            && !($key === 'workflow' && ($source['save_page'] ?? '') === 'kanban')) {
            // The scalar canonicalization is the task list's #270 contract.
            // #50: a search saved from the kanban board stores the WHOLE
            // grouped board pick - the workflow[] array is the board's own
            // selection, not a task filter, and collapsing it to the first
            // id would silently drop the other groups off the stored link.
            $value = $value[0] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
        }
        $qs[$key] = $value;
    }
    if (!array_intersect_key($qs, array_flip(TASK_BOARD_SEARCH_FILTER_KEYS))) {
        return null;
    }
    return http_build_query($qs);
}

/** The canonical signature of a list view (#132): every TASK_BOARD_SEARCH_KEYS
 * entry through filter_query_value(), so unknown, empty and junk parameters
 * are dropped and a legacy scalar URL shape compares equal to the stored
 * array shape of the same selection. Multi-value keys are sorted and
 * de-duplicated, because the filter result of one dropdown is
 * order-insensitive ("values match any of them") - the same selection picked
 * in a different order is still the same search. A one-element array
 * collapses to its scalar, so ?status=2 and ?status[0]=2 are one view.
 *
 * @return array<string,string|list<string>> key => value, in canonical key order
 */
function tb_saved_search_view_signature(array $view): array {
    $sig = [];
    foreach (TASK_BOARD_SEARCH_KEYS as $key) {
        $value = filter_query_value($key, $view);
        if ($value === null) continue;
        if (is_array($value)) {
            $value = array_values(array_unique($value));
            sort($value, SORT_STRING);
            $value = count($value) === 1 ? $value[0] : $value;
        }
        $sig[$key] = $value;
    }
    return $sig;
}

/** Which saved search (if any) does the current list view come from (#132)?
 * The visitor's URL - with the #113 session replay already merged into $_GET
 * by tb_list_view_boot(), so a restored view identifies its search too - is
 * canonicalized the same way the stored links are built, and the first own
 * saved search whose stored link is the same view wins. Returns null when
 * the view matches no stored search: the plain list, a hand-modified filter
 * set, or no saved searches at all.
 *
 * @param array<int,array<string,mixed>> $savedSearches the signed-in user's saved searches (id, name, query)
 * @return array<string,mixed>|null the matching saved search row
 */
function tb_saved_search_selected(array $savedSearches): ?array {
    $current = tb_saved_search_view_signature(array_diff_key($_GET, ['page' => true, 'p' => true, 'clear_search' => true]));
    if ($current === []) return null;
    foreach ($savedSearches as $sv) {
        parse_str((string)($sv['query'] ?? ''), $stored);
        if (tb_saved_search_view_signature(is_array($stored) ? $stored : []) === $current) {
            return $sv;
        }
    }
    return null;
}

// ---- List view memory (Task #113, #188) -------------------------------------
// The list pages' filter/sort/search selection lives in the URL only, so
// navigating to a task and coming back loses it. Since #113 the selection of
// the view pages is mirrored into the signed-in user's session: every bare
// request of a list page that carries a stored selection replays it - the
// arrival from elsewhere, the F5 on a bare URL, and the menu re-click the
// #188 report calls out. An explicit clear (the Clear search button next to
// the search box, the "- Not selected -" entry of the saved searches
// dropdown) drops it, and every request that carries view params refreshes
// the stored copy.

/** The pages whose list view selection persists in the session (#113). */
const TB_LIST_VIEW_PAGES = [
    'tasks', 'kanban', 'waterflow',
    'users',
    'archive',
    'documents',
    'notifications',
    'messages',
];

/**
 * #221: params a list page captures into its stored view but must never
 * REPLAY as a "view" - they are navigation picks, not filter state. The
 * messages 'u' is the picked conversation: the mobile back button is a bare
 * ?page=messages, and a stored u merged back into it re-rendered the same
 * conversation every time (the has-peer CSS keeps the people list hidden on
 * a phone, so back looked dead - and the replayed u also crossed #195 by
 * treating the bare visit as an explicit, badge-consuming open). The people
 * search 'q' stays a stored view param exactly as before; a legacy stored u
 * (written before this rule) is filtered out at replay time too.
 */
const TB_LIST_VIEW_EPHEMERAL_PARAMS = [
    // #72: with= rides the same rule as u= - the messenger's conversation
    // picks are navigation, not filter state, so neither the live shape nor
    // a legacy stored row may ever replay it: a replayed with= would hit the
    // canonical rewrite (#72) on every bare visit and turn the landing into
    // a redirect loop.
    // #43: the retired to= deep link joins the same rule - a to= link that
    // poisons the stored view would replay itself onto every later bare
    // visit of the messenger, re-arming the exact silent wrong-thread
    // fallthrough the ticket bans (the browser-path UAT caught the pristine
    // shape of exactly that replay).
    'messages' => ['u', 'with', 'to'],
];

/** #42 round 2 (Admin 2026-12-05 01:36): kanban board-pick params - the
 * workflow= key on the kanban page. Like the ephemeral ones they never
 * enter the stored view (capture or legacy replay), so ?page=kanban loads
 * the plain board as-is: no last-workflow remember, no redirect, and no
 * stale stored workflow id that could replay after its workflow was
 * deleted. On the kanban page the workflow key is the BOARD PICKER's key
 * only (the card's workflow select marks the picked board,
 * tb_task_filters_where(false) never reads it as a task filter), so
 * excluding it loses no filter memory; the task list keeps its workflow
 * filter - there it IS a filter. Unlike the ephemeral params, a request
 * that carries one of these is NOT a bare request: the board pick is an
 * expressed navigation, so the #188 replay stays out of it (a bare
 * replay must never merge remembered filters under a picked board -
 * #270's "the picker still switches the board" rule).
 */
const TB_LIST_VIEW_NAV_PARAMS = [
    'kanban' => ['workflow'],
];

/**
 * The per-request boot of the list view memory (#113), called once right
 * after the page name is known and before anything renders.
 *
 * CLEAR: ?clear_search=1 drops the page's stored selection and skips the
 * capture, so the clear always wins over the params the clear link itself
 * carried (the per-field clear links keep their rendered view through their
 * own explicit params, but stop feeding the memory).
 *
 * CAPTURE: every request that carries view params (anything beyond the page
 * name and the pagination position) refreshes the stored copy - filters,
 * sort, a picked saved search, a chosen conversation. The pagination
 * position is deliberately not stored: coming back starts at page 1 of the
 * remembered filters.
 *
 * REPLAY (#188): a bare request of a list page - no view params at all - is
 * a return to the page the visitor already arranged, so the stored selection
 * replays whenever one exists, by merging it into $_GET. Every reader - the
 * crud engine, the URL builders, the form fields - sees it unchanged. This
 * used to be an arrival-from-elsewhere rule: the #113 design let the second
 * click on the same navbar link fall through to the plain list (the
 * "consecutive visit escape"), and #155 papered over the refresh symptom by
 * rewriting the address bar after a replay. The #188 report makes the whole
 * class a defect: "I refresh the page or click on the menu item again and
 * the filter disappeared... the expected behavior is to have the filter when
 * I refresh the page." The escape is retired - a menu click and a refresh
 * are returns to the page, not rejections of the stored view. Requests that
 * carry their own view params (sorting, paging, filtering, a picked saved
 * search) still ride them byte-identically to the pre-#113 behaviour, and a
 * stored view that does not exist changes nothing. The old escape was also
 * nondeterministic in practice: its tb_last_page marker was stamped by every
 * request, so the 10-second navbar badge poller (?page=badges) kept
 * flipping it mid-session - the same bare re-click replayed or not depending
 * on how long the page had been open. The #51 realtime refresh poll keeps
 * announcing itself with the X-TB-List-Refresh header, which no longer gates
 * the replay (every bare request replays) but stays the honest marker of "I
 * am re-fetching what is on screen, not navigating".
 *
 * PERSISTENCE (#120): the session stays the working copy, but every capture
 * is mirrored into the user_list_views table and the explicit clear deletes
 * the row, so a fresh session (the next sign-in) hydrates the stored views
 * from the database - the advanced filter setups and the picked saved
 * searches survive logout/login. Pass the connection to opt in; without one
 * the boot keeps the pure-session behaviour.
 */
function tb_list_view_boot(string $page, ?PDO $pdo = null): void {
    if (!in_array($page, TB_LIST_VIEW_PAGES, true)) return;
    if (!function_exists('user') || user() === null) return;
    $userId = (int)user()['id'];

    // #120: a fresh session hydrates the stored views from the persistent
    // home once - the key being absent means "new sign-in". The hydration
    // never fights a live edit: afterwards the session stays the working
    // copy and the database is written on every capture. (#205: the block
    // itself lives in tb_list_views_hydrate(), shared with the mirror boot.)
    if ($pdo instanceof PDO && !isset($_SESSION['tb_list_views'])) {
        tb_list_views_hydrate($pdo, $userId);
    }

    $clearing = isset($_GET['clear_search']);
    if ($clearing) {
        unset($_SESSION['tb_list_views'][$page]);
        if ($pdo instanceof PDO) tb_list_view_delete($pdo, $userId, $page);
    }
    $view = array_diff_key($_GET, ['page' => true, 'p' => true, 'clear_search' => true, 'adv' => true]);
    // #221: ephemeral params (the messages conversation pick) never enter the
    // stored view - they are navigation, not filter state. #42: the kanban
    // board pick rides the same exclusion and additionally never lets its
    // request count as a bare one - see TB_LIST_VIEW_NAV_PARAMS.
    foreach (TB_LIST_VIEW_EPHEMERAL_PARAMS[$page] ?? [] as $ephemeral) {
        unset($view[$ephemeral]);
    }
    foreach (TB_LIST_VIEW_NAV_PARAMS[$page] ?? [] as $navParam) {
        unset($view[$navParam]);
    }
    // #42: the request expressed a navigation pick (the kanban board) - not
    // a bare return to the arranged view, so the #188 replay must not merge
    // the stored filters under it.
    $tbNavCarried = false;
    foreach (TB_LIST_VIEW_NAV_PARAMS[$page] ?? [] as $navParam) {
        if (isset($_GET[$navParam])) { $tbNavCarried = true; break; }
    }
    // #236 (the #188 round 2 rule, landing with the drag memory): the advanced
    // panel's open/closed state is UI state, not view data - the stored view
    // is the FILTERS. The drop round-trips pin adv=1/0 on their return URL
    // (#175 v2) and a capture that swallowed it pinned a stale adv into the
    // stored view forever: the panel state has its own session slot now (the
    // toggle announces through ?page=adv_state, boot remembers an explicit
    // adv below), so the stored copy never needs to carry it. A legacy stored
    // view captured before this change is healed at replay below.
    $tbAdvAnnounced = filter_query_value('adv');
    if ($tbAdvAnnounced === '0' || $tbAdvAnnounced === '1') {
        tb_adv_panel_remember($page, $tbAdvAnnounced);
    }
    if (!$clearing && $view !== []) {
        $_SESSION['tb_list_views'][$page] = $view;
        if ($pdo instanceof PDO) tb_list_view_save($pdo, $userId, $page, $view);
    }
    // #41: the first list-page boot after a successful sign-in consumes the
    // sign-in's one-shot marker and skips the replay below, so the landing
    // (?page=tasks per #7) renders the plain list instead of silently
    // restoring the account's remembered filters - the stale ?search=/&q=
    // landing the #41 report pinned. The marker is consumed by the first
    // list page that boots, whether or not it holds a stored view. The
    // stored view itself is untouched (#120): the hydration above still
    // runs, and every LATER bare visit of the page replays it exactly as
    // the #188 rule designed - the landing is a fresh start, a subsequent
    // navigation to the page is a return to the view the visitor arranged.
    $tbFreshSignin = !empty($_SESSION['tb_fresh_signin']);
    if ($tbFreshSignin) {
        unset($_SESSION['tb_fresh_signin']);
        // #41: a bare first request after the sign-in IS the landing render -
        // the filter card must not offer the Clear search chip for a stored
        // view the landing did not render (the chip's #188 contract follows
        // the replay; the landing withholds both). A first request that
        // carries its own params is not a landing: the chip follows the
        // visitor's own URL as always.
        if (!$clearing && $view === []) {
            $GLOBALS['TB_SIGNIN_LANDING'] = true;
        }
    }
    // #188: every bare request of a list page replays the stored view - the
    // arrival from elsewhere, the second click on the same navbar link and
    // the refresh of a still-bare URL are all returns to the page the
    // visitor arranged, so the selection they last picked renders again.
    // The #119 replay marker below still tells the filter card that these
    // params came from the session replay, not from the visitor's own URL.
    // #41: the sign-in landing request is excluded - see the marker above.
    // #42: a request that carried a board-pick param (TB_LIST_VIEW_NAV_PARAMS)
    // is an expressed navigation, not a bare return - it never replays.
    if (!$clearing && !$tbFreshSignin && !$tbNavCarried && $view === [] && isset($_SESSION['tb_list_views'][$page]) && is_array($_SESSION['tb_list_views'][$page])) {
        // #221: a legacy stored pick (written before the ephemeral rule) must
        // not replay either - the bare request stays a bare request, and an
        // empty filtered view merges nothing and sets no replay marker.
        // #42: a legacy stored board pick (a workflow= row written before the
        // nav rule) is stripped the same way - the plain board loads as-is.
        // #236: a legacy adv key is stripped with them - the slot and the
        // #48/#119 guesses decide the panel on the replay, not a stale pin.
        // #205: the strip + merge + markers live in tb_list_view_apply(),
        // shared byte-identically with the mirror boot the task list block
        // runs for the fall-through renders.
        tb_list_view_apply($page, $_SESSION['tb_list_views'][$page]);
    }
}

/** #120 (block extracted by #205 so the mirror boot hydrates the same way):
 * a fresh session hydrates the stored views from the persistent home once -
 * the key being absent means "new sign-in". The hydration never fights a
 * live edit: afterwards the session stays the working copy and the database
 * is written on every capture. */
function tb_list_views_hydrate(PDO $pdo, int $userId): void {
    $hydrated = [];
    foreach (tb_list_views_load($pdo, $userId) as $storedPage => $storedQuery) {
        if ($storedQuery === '') continue;
        parse_str($storedQuery, $storedView);
        if (is_array($storedView) && $storedView !== []) $hydrated[$storedPage] = $storedView;
    }
    $_SESSION['tb_list_views'] = $hydrated;
}

/** #205: the replay mechanics as one helper, shared by the canonical boot
 * (tb_list_view_boot) and the mirror boot (tb_list_view_mirror_boot): the
 * #221/#42 legacy strips, the #236 adv strip, the bare-request merge and
 * the #119/#155/#172 markers ride byte-identically on both paths. The
 * #119 marker still tells the filter card that these params came from the
 * session replay, not from the visitor's own URL; the #155 rewrite still
 * rides out with the page so a refresh carries the explicit params; the
 * #172 shape still puts the page key first, the stored params after it. */
function tb_list_view_apply(string $page, array $storedView): void {
    foreach (TB_LIST_VIEW_EPHEMERAL_PARAMS[$page] ?? [] as $ephemeral) {
        unset($storedView[$ephemeral]);
    }
    foreach (TB_LIST_VIEW_NAV_PARAMS[$page] ?? [] as $navParam) {
        unset($storedView[$navParam]);
    }
    unset($storedView['adv']);
    if ($storedView === []) return;
    $_GET = array_merge($storedView, $_GET);
    $GLOBALS['TB_LIST_VIEW_REPLAYED'] = true;
    $GLOBALS['TB_LIST_VIEW_REPLAYED_QUERY'] = http_build_query(['page' => $page] + $_GET);
}

/** #205: pages that are not list pages but fall through into the task list
 * render (?page=board in the report, a non-admin's ?page=admin, any unknown
 * name) MIRROR the task list's stored selection without owning it: the
 * render replays the 'tasks' view, so the count the alias advertises and
 * the pages its own pagination links reach describe the same set. The
 * reported defect was the alias advertising 22 tasks / 2 pages while its
 * ?page=tasks&p=2 link - a bare request, the p key never enters the stored
 * view - replayed a stored view matching nothing and answered "No tasks
 * found". A mirror never writes: no capture (a junk URL must not rewrite
 * the account's remembered filters - only the canonical names store), no
 * clear (the clear link on the alias points at the canonical
 * ?page=tasks&clear_search=1 anyway), no landing marker - and a fresh
 * sign-in skips the replay exactly like the #41 landing does. The task list
 * block calls this for every render, so the canonical names no-op here -
 * their own boot already ran, and by the time the block renders, the #41
 * landing marker is consumed: an unguarded mirror would re-replay the
 * stored view over the clean sign-in landing. Only the fall-through names
 * mirror; the record bound views and the data endpoints never reach it. */
function tb_list_view_mirror_boot(string $page, ?PDO $pdo = null): void {
    if (in_array($page, TB_LIST_VIEW_PAGES, true)) return;
    if (!function_exists('user') || user() === null) return;
    if (!empty($_SESSION['tb_fresh_signin'])) return;
    if ($pdo instanceof PDO && !isset($_SESSION['tb_list_views'])) {
        tb_list_views_hydrate($pdo, (int)user()['id']);
    }
    $view = array_diff_key($_GET, ['page' => true, 'p' => true, 'clear_search' => true, 'adv' => true]);
    if (isset($_GET['clear_search']) || $view !== []) return;
    $storedView = $_SESSION['tb_list_views']['tasks'] ?? null;
    if (!is_array($storedView)) return;
    tb_list_view_apply($page, $storedView);
}

/**
 * The persistent home of the stored list views (#120): one row per user and
 * list page, holding the captured view in its URL query form (the same
 * array the session keeps, http_build_query'd). TEXT on both dialects, so a
 * rich multi-select filter is never truncated.
 *
 * @return array<string,string> page => stored query string
 */
function tb_list_views_load(PDO $pdo, int $userId): array {
    $s = $pdo->prepare('SELECT page, view_query FROM user_list_views WHERE user_id=?');
    $s->execute([$userId]);
    $out = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(string)$row['page']] = (string)$row['view_query'];
    }
    return $out;
}

/** Mirrors one captured list view into the persistent home (#120): the same
 * select-then-insert-or-update discipline as tb_user_pref_set, so MySQL and
 * SQLite take the exact same two steps. */
function tb_list_view_save(PDO $pdo, int $userId, string $page, array $view): void {
    $query = http_build_query($view);
    $s = $pdo->prepare('SELECT view_query FROM user_list_views WHERE user_id=? AND page=?');
    $s->execute([$userId, $page]);
    if (!$s->fetchAll(PDO::FETCH_COLUMN)) {
        $pdo->prepare('INSERT INTO user_list_views(user_id,page,view_query) VALUES(?,?,?)')
            ->execute([$userId, $page, $query]);
    } else {
        $pdo->prepare('UPDATE user_list_views SET view_query=? WHERE user_id=? AND page=?')
            ->execute([$query, $userId, $page]);
    }
}

/** Drops one page's persistent list view (#120): the explicit Clear search
 * removes the stored selection everywhere, not just in the session. */
function tb_list_view_delete(PDO $pdo, int $userId, string $page): void {
    $pdo->prepare('DELETE FROM user_list_views WHERE user_id=? AND page=?')
        ->execute([$userId, $page]);
}

/**
 * Whether the stored list view offers something to clear (#113): the Clear
 * search button renders whenever the viewer carries a selection - a stored
 * one or the current request's params - and stays hidden on a pristine page.
 */
function tb_list_view_has_selection(string $page): bool {
    if (!in_array($page, TB_LIST_VIEW_PAGES, true) || !function_exists('user') || user() === null) return false;
    // #41: the sign-in landing renders the plain list by design (the replay
    // is withheld once), so a "Clear search" button offering to drop a
    // selection the landing does not show would be a dead control.
    if (!empty($GLOBALS['TB_SIGNIN_LANDING'])) return false;
    $stored = $_SESSION['tb_list_views'][$page] ?? null;
    if (is_array($stored) && $stored !== []) return true;
    $view = array_diff_key($_GET, ['page' => true, 'p' => true, 'clear_search' => true]);
    return $view !== [];
}

// --- Advanced filter panel state memory (#236) -------------------------------
//
// The advanced panel's open/closed state is UI state, not view data (#188
// round 2): the visitor drags it with the Bootstrap toggle, which fires no
// request, so nothing on the server knew about the drag and every render that
// was not a #119 replay re-guessed it (#48: open when the request carries its
// own advanced keys) - the report: "the advanced filter on the page is closed
// but when I refresh the page the advanced filter opens". The state now has
// the same home as the rest of the view memory: the session. The toggle
// itself announces every shown/hidden transition through ?page=adv_state (the
// endpoint in index.php, run before the activity log - the announcement is
// the panel's own bookkeeping, not board activity), the drop round-trips
// already carry it as an explicit adv=1/0 (#175 v2) and tb_list_view_boot()
// remembers that too, so every path that expresses the state lands in the
// same slot. Deliberately session-scoped, like #130's autofill pick: sign-out
// returns the defaults, and the persistent stored view stays the FILTERS.

/** The session slot holds one panel state per list page ('0' or '1'). */
function tb_adv_panel_remember(string $page, string $state): void {
    if (!isset($_SESSION['tb_adv_panel']) || !is_array($_SESSION['tb_adv_panel'])) {
        $_SESSION['tb_adv_panel'] = [];
    }
    $_SESSION['tb_adv_panel'][$page] = $state === '1' ? '1' : '0';
}

/**
 * The panel state the visitor last expressed on the page this session, or
 * null when they never touched the toggle (and no drop round-trip carried
 * it) - null falls through to the #48/#119 guesses, so a fresh session
 * behaves exactly like before #236.
 */
function tb_adv_panel_stored(string $page): ?string {
    if (!isset($_SESSION['tb_adv_panel']) || !is_array($_SESSION['tb_adv_panel'])) return null;
    $state = $_SESSION['tb_adv_panel'][$page] ?? null;
    return $state === '0' || $state === '1' ? $state : null;
}

// ---- Create-form project autofill (Task #130) ------------------------------
// The proposed flow: wherever the board lets the visitor pick exactly one
// project - the project filter of the task list, the kanban board or the
// waterflow chart, or an open project page - the create form's project
// selector starts preselected with it. The selection rides in the session
// (per user, dropped at sign-out with the rest of it): a single valid
// project id is stored, everything else clears it, and the pages without a
// project selection never judge it - unselecting only means something where
// a project can be selected in the first place.

/** The list pages whose project filter feeds the autofill (#130): the same
 * three views the shared filter card serves. */
const TB_PROJECT_AUTOFILL_PAGES = ['tasks', 'kanban', 'waterflow'];

/** Judges the current request's project selection for the create-form
 * autofill (#130). Called from the request boot right after
 * tb_list_view_boot(), so $_GET already carries the effective view - a #113
 * replayed selection counts exactly like the visitor's own URL. Exactly one
 * real project (the "No project" pseudo-value, several values, unknown ids
 * and no filter at all clear the stored one); the project page stores the
 * project it opens; any other page leaves the stored value untouched. Only
 * GET navigations are judged: a form POST to a list page does not carry the
 * filter UI's selection - its redirect back to the filtered list does, and
 * that GET re-judges. */
function tb_project_autofill_capture(string $page, PDO $pdo): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') return;
    if (!function_exists('user') || user() === null) return;
    if ($page === 'project') {
        $id = (int)($_GET['id'] ?? 0);
        if ($id > 0 && find_project($pdo, $id) !== null) {
            $_SESSION['tb_project_autofill'] = $id;
        } else {
            unset($_SESSION['tb_project_autofill']);
        }
        return;
    }
    if (!in_array($page, TB_PROJECT_AUTOFILL_PAGES, true)) return;
    $projects = filter_values('project');
    if (count($projects) === 1 && ctype_digit($projects[0]) && find_project($pdo, (int)$projects[0]) !== null) {
        $_SESSION['tb_project_autofill'] = (int)$projects[0];
    } else {
        unset($_SESSION['tb_project_autofill']);
    }
}

/** The project id the create form's selector autofills from (#130): the
 * session-stored selection, re-checked against the projects table at read
 * time so a since-deleted project autofills nothing. */
function tb_project_autofill_current(PDO $pdo): ?int {
    $id = (int)($_SESSION['tb_project_autofill'] ?? 0);
    if ($id <= 0 || find_project($pdo, $id) === null) return null;
    return $id;
}

/* ---- Task #126: the create-form workflow autofill --------------------------
 * The workflow twin of the #130 project autofill: a single workflow picked on
 * a list view's filter card (or the kanban board's own workflow picker) rides
 * in the session and the create form opens with it preselected - a viewing
 * aid like the project pick, nothing is saved with the task. The form's
 * existing scope-chain script narrows the status list to the preselected
 * workflow's own statuses. Exactly one real, visible workflow stores; several
 * picks (the grouped board), a department-grouped board, unknown ids and no
 * pick at all clear it - a fresh session or a cleared filter means no
 * prefill. Only GET navigations are judged: a filter POST does not carry the
 * card's selection, its redirect back to the filtered list does, and that GET
 * re-judges. */

function tb_workflow_autofill_capture(string $page, PDO $pdo): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') return;
    if (!function_exists('user') || user() === null) return;
    if (!in_array($page, ['tasks', 'kanban', 'waterflow'], true)) return;
    if ($page === 'kanban') {
        // The board's own picker: ?page=kanban&workflow=N (a picker link, or
        // the card's select submitted on the board). Exactly one visible
        // workflow captures; several picks (the grouped board) and unknown
        // ids clear. No workflow param means no board pick - the department
        // grouping is an expansion of the DEPARTMENT pick, never a workflow
        // pick (the #50 v2 discipline), so it falls through to the filter
        // card's own workflow select below.
        $raw = $_GET['workflow'] ?? null;
        $picks = [];
        if ($raw !== null) {
            foreach ((is_array($raw) ? $raw : [$raw]) as $one) {
                $one = trim((string)$one);
                if ($one !== '') $picks[] = $one;
            }
        }
        $wfId = null;
        if (count($picks) === 1 && ctype_digit($picks[0])) {
            $row = find_workflow($pdo, (int)$picks[0]);
            if ($row !== null && workflow_visible($row)) $wfId = (int)$row['id'];
        }
        if ($wfId !== null) {
            $_SESSION['tb_workflow_autofill'] = $wfId;
            return;
        }
        if ($raw !== null) {
            // An explicit but non-capturable board pick (several or unknown):
            // the visitor moved away from any single-workflow view.
            unset($_SESSION['tb_workflow_autofill']);
            return;
        }
        // No board param: judge the filter card's workflow select.
    }
    $workflows = filter_values('workflow');
    if (count($workflows) === 1 && ctype_digit($workflows[0])) {
        $row = find_workflow($pdo, (int)$workflows[0]);
        if ($row !== null && workflow_visible($row)) {
            $_SESSION['tb_workflow_autofill'] = (int)$row['id'];
            return;
        }
    }
    unset($_SESSION['tb_workflow_autofill']);
}

/** The workflow id the create form's select autofills from (#126): the
 * session-stored selection, re-checked at read time so a since-deleted or
 * since-hidden workflow autofills nothing. The prefill is a viewing aid and
 * must never WIDEN the form's own option set (#52 AC4): it preselects only
 * when the fresh form would offer the workflow anyway - the administrator's
 * full list, or the user's own department assignment - checked WITHOUT the
 * #45 own-workflow bump (a pick that rode the board must not resurrect a
 * department-less workflow onto a non-admin's scoped form). */
function tb_workflow_autofill_current(PDO $pdo): ?int {
    $id = (int)($_SESSION['tb_workflow_autofill'] ?? 0);
    if ($id <= 0) return null;
    $row = find_workflow($pdo, $id);
    if ($row === null || !workflow_visible($row)) return null;
    $options = array_map('intval', array_column(workflow_options_for_task($pdo, 0), 'id'));
    if (!in_array($id, $options, true)) return null;
    return $id;
}

/** #125: the create-form prefill the kanban column's add-ticket link rides.
 * The link (?page=new&workflow=W&status=S) carries its column's workflow and
 * status in the URL; this read validates the pair exactly like the #126
 * session autofill does - a real, visible workflow the fresh form would
 * offer anyway (workflow_options_for_task WITHOUT the #45 bump), and a
 * status that belongs to exactly that workflow. Anything else drops the
 * parameter: it behaves like no id was passed (Admin's #125 note), but the
 * drop is never silent - a flash names the ignored parameter, so the
 * operator knows the prefill did not land. A status is honored only
 * together with a valid workflow pick; the clone prefill (?page=new&clone=N)
 * outranks the pair (the caller only reads this on a fresh create), an edit
 * keeps its own values, and nothing here is saved with the task. GET only:
 * a failed save's re-render keeps the kept values and must not re-flash.
 * Returns [workflowId|null, statusId|null]. */
function tb_column_prefill_current(PDO $pdo): array
{
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') return [null, null];
    $drops = [];
    $wfId = null;
    $rawWf = $_GET['workflow'] ?? null;
    if ($rawWf !== null) {
        $wfPick = is_string($rawWf) ? trim($rawWf) : '';
        $wfRow = ($wfPick !== '' && ctype_digit($wfPick) && (int)$wfPick > 0) ? find_workflow($pdo, (int)$wfPick) : null;
        $options = array_map('intval', array_column(workflow_options_for_task($pdo, 0), 'id'));
        if ($wfRow !== null && workflow_visible($wfRow) && in_array((int)$wfRow['id'], $options, true)) {
            $wfId = (int)$wfRow['id'];
        } else {
            $drops[] = 'workflow';
        }
    }
    $stId = null;
    $rawSt = $_GET['status'] ?? null;
    if ($rawSt !== null) {
        $stPick = is_string($rawSt) ? trim($rawSt) : '';
        if ($wfId !== null && $stPick !== '' && ctype_digit($stPick) && (int)$stPick > 0) {
            $s = $pdo->prepare('SELECT 1 FROM workflow_statuses WHERE workflow_id=? AND status_id=?');
            $s->execute([$wfId, (int)$stPick]);
            if ($s->fetchColumn()) {
                $stId = (int)$stPick;
            } else {
                $drops[] = 'status';
            }
        } else {
            $drops[] = 'status';
        }
    }
    if ($drops) {
        $names = array_values(array_unique($drops));
        $list = count($names) === 2 ? 'workflow and status' : $names[0];
        flash('The ' . $list . ' URL parameter' . (count($names) === 2 ? 's were' : ' was')
            . ' ignored - unknown, not offered on your form, or not a status of the picked workflow'
            . ' - so the form opened without the prefill.');
    }
    return [$wfId, $stId];
}

/**
 * #270 round 2: the workflow options the filter card may offer for the
 * visitor's current department selection. No department picked offers every
 * workflow (the proposal's point 3); one or more departments picked offer
 * only the workflows filed under them (point 4) - a department-less
 * workflow belongs to no department and drops out while the scoping is
 * active, the same strict reading the department WHERE clause applies to
 * tasks. The card renders exactly this subset; the client-side script
 * rebuilds the same rule from the card's full data list when the visitor
 * changes the departments live (the two must never disagree).
 *
 * @param array $workflowOptions workflow_options_with_departments() rows
 * @param string[] $fDepartments the normalized department filter values
 * @return array the scoped subset, in the incoming (name) order
 */
function tb_workflow_filter_options(array $workflowOptions, array $fDepartments): array {
    $picked = array_values(array_unique(array_map('strval', $fDepartments)));
    if (!$picked) {
        return array_values($workflowOptions);
    }
    return array_values(array_filter($workflowOptions, static fn(array $w): bool =>
        !empty($w['department_id']) && in_array((string)$w['department_id'], $picked, true)
    ));
}

/**
 * Renders the task filter card with the saved searches row, shared by the
 * task list, the kanban board (#43) and the waterflow chart (#44) so all
 * pages stay in lockstep (DRY). Since #48 only the free text search bar
 * shows by default; an Advanced filter toggle reveals the dropdowns, the
 * Filter button and the saved searches, and the area starts expanded when
 * the visitor's own request already filters by one of the advanced keys.
 * Since #119 a #113-replayed bare visit keeps the area closed - the filters
 * still apply and the toggle keeps its 'on' badge, so an active filter is
 * never hidden from the operator while the page top stays clean.
 * The GET form submits into ?page=<page>&...; the saved-search links open on
 * the same page kind they were saved from, and the save form posts the
 * current filters (the same whitelisted keys the save handler stores).
 *
 * $ctx keys:
 *   page           - page the filters target and saved searches open ('tasks' or 'kanban')
 *   users          - assignable users (id, display_name) for the assignee dropdown
 *                      and the #196 creator dropdown (the full user roster,
 *                      so every possible creator carries an option)
 *   statuses       - all statuses (id, name) for the status dropdown
 *   parents        - parent task options (parent_id, parent_title)
 *   projectOptions - project options (id, name)
 *   savedSearches  - the signed-in user's saved searches (id, name, query)
 *   returnUrl      - where the delete-search action returns to (allowlisted page prefix)
 */
function tb_render_task_filter_card(array $ctx): void {
    $page = $ctx['page'];
    $users = $ctx['users'];
    $statuses = $ctx['statuses'];
    $parents = $ctx['parents'];
    $projectOptions = $ctx['projectOptions'];
    $savedSearches = $ctx['savedSearches'];
    $fAssignees = $ctx['fAssignees'];
    // #196: the creator filter marks its own multi-select. Optional with the
    // empty default, so a caller that predates the key keeps rendering.
    $fCreators = $ctx['fCreators'] ?? [];
    $fStatuses = $ctx['fStatuses'];
    $fParents = $ctx['fParents'];
    $fProjects = $ctx['fProjects'];
    $returnUrl = $ctx['returnUrl'];
    // #270: the department and workflow filters. Department stays a multi-
    // select; the workflow filter is a SINGLE select (#270 round 2, Admin's
    // proposal): its options are the workflows scoped by the picked
    // departments (none picked = every workflow; departments picked = only
    // their own), it carries one scalar ?workflow= value - the same key the
    // kanban board picker has always used, which is exactly the collusion
    // resolution the re-open asks for: one key, one meaning, on every page.
    // Both option lists are caller-provided so the card stays rendering-
    // only; the workflow list must carry each workflow's department id
    // (workflow_options_with_departments). An empty workflow list hides the
    // workflow dropdown entirely.
    $departmentOptions = $ctx['departmentOptions'] ?? [];
    $workflowOptions = $ctx['workflowOptions'] ?? [];
    $fDepartments = $ctx['fDepartments'] ?? [];
    $fWorkflows = $ctx['fWorkflows'] ?? [];
    // #50: the kanban board picker's workflow select is a multi (several
    // picks submit workflow[] and render the grouped board); every other
    // page keeps the #270 round-2 single select and its scalar key.
    $tbKanbanMulti = (bool)($ctx['kanbanMultiWorkflow'] ?? false);
    // #295: the scope map turns the card's department/workflow/status
    // dropdowns into the chained trio - the options carry their membership
    // and the shared script narrows the visible values (picked values always
    // ride the submit, multi-select semantics unchanged).
    $scopeMap = $ctx['scopeMap'] ?? [];
    // The scoped subset the select renders right now (points 3+4), and the
    // current selection - every picked value that survived the department
    // scoping marks on a multi select (the kanban board picker, #50); a
    // single select keeps the first surviving pick (the #270 task list).
    $tbScopedWorkflows = tb_workflow_filter_options($workflowOptions, $fDepartments);
    $tbWorkflowIds = array_map(static fn(array $w): string => (string)$w['id'], $tbScopedWorkflows);
    $tbWorkflowMarks = array_values(array_filter(array_map('strval', $fWorkflows), static fn(string $v): bool => in_array($v, $tbWorkflowIds, true)));
    $tbWorkflowValue = (string)($tbWorkflowMarks[0] ?? '');
    // The full tagged list the client script rebuilds from when the visitor
    // changes the departments without a submit (points 2+5 live leg).
    $tbWorkflowJson = json_encode(array_map(static fn(array $w): array => [
        'id' => (int)$w['id'],
        'label' => '#' . (int)$w['id'] . ' · ' . (string)$w['name'],
        'department_id' => $w['department_id'] === null ? null : (int)$w['department_id'],
    ], $workflowOptions), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $tbQuickCarryKeys = array_diff(TASK_BOARD_SEARCH_FILTER_KEYS, array_merge(['q', 'scheduled', 'mine'], $workflowOptions === [] ? ['workflow'] : []));
    // Scheduled only (#251, moved by #314): the checkbox lives in the advanced
    // filter panel next to the Filter button (the filter itself is read from
    // the URL by tb_task_filters_where on every page that renders this card).
    // Because the tick is hidden behind the toggle by default, an active
    // scheduled-only view counts as an active advanced filter: the panel opens
    // and the toggle shows its "on" badge, so the filter is never invisible.
    // The quick search form carries the active value as a hidden field.
    $fScheduled = filter_query_value('scheduled') === '1';
    // My tasks (#99 T10): the Board menu's link arrives with mine=1 and the
    // strictness reading lives in tb_task_filters_where. The quick search form
    // carries the active value as a hidden field like the scheduled tick, so a
    // search from the My tasks view never silently drops the narrowing; unlike
    // the panel tick it is not an advanced-panel control, so it does not open
    // the panel (the list itself shows what is on it).
    $fMine = filter_query_value('mine') === '1';
    // #48: the advanced area (the four dropdowns, the Filter button and the
    // saved searches) hides behind the Advanced filter toggle - the free text
    // search bar is the only thing on the card by default. The area starts
    // expanded when the current view is already filtered by one of the advanced
    // keys, so an active filter is never hidden from the operator (the same
    // idea as the scheduler area on the task form, #35).
    $advancedActive = $fAssignees !== [] || $fCreators !== [] || $fStatuses !== [] || $fParents !== [] || $fProjects !== [] || $fScheduled;
    // #175 v2: the kanban drop round-trip carries the panel state the visitor
    // dragged on as an explicit adv=1/0 request key (the drop form appends it
    // to its own URL before submitting). An explicit value wins over the
    // #48/#119 guesses below, so a drag re-opens exactly the panel the visitor
    // left: a filtered board no longer pops the panel open on every move.
    // Crafted junk (arrays, any other string) falls through to those rules.
    $tbAdvState = filter_query_value('adv');
    if ($tbAdvState === '0' || $tbAdvState === '1') {
        $advancedOpen = $tbAdvState === '1';
    } elseif (($tbAdvRemembered = tb_adv_panel_stored($page)) !== null) {
        // #236: the visitor already expressed the panel state on this page -
        // the toggle announces every drag through ?page=adv_state and the
        // drop round-trips pin it (#175 v2) - so the drag survives the
        // refresh of any URL that carries no adv key: the report sequence
        // (panel dragged closed, refresh, the #48 guess shoving it open
        // again) renders closed. The #48/#119 guesses below only fill in
        // when no state was expressed this session, so a fresh session
        // behaves exactly like before #236.
        $advancedOpen = $tbAdvRemembered === '1';
    } else {
        // #119: a #113-replayed bare visit must not shove the advanced panel
        // open - the filters keep applying and the toggle keeps its 'on' badge,
        // but the area stays closed like on a pristine page. An explicit request
        // that carries the advanced keys still expands (the #48 rule).
        $advancedOpen = $advancedActive && empty($GLOBALS['TB_LIST_VIEW_REPLAYED']);
    }
    ?>
<div class="card p-3 mb-3 tb-filter-card"><form class="row g-2 align-items-end"><input type="hidden" name="page" value="<?=h($page)?>"><?php foreach ($tbQuickCarryKeys as $fk): if ($fk === 'workflow'): /* #270 round 2: the workflow carry preserves the request shape - the scalar select (and the board picker on kanban) stays scalar, a legacy workflow[] URL keeps its array, so the quick form never silently reshapes the view. */ $tbWorkflowCarry = filter_query_value('workflow'); if (is_array($tbWorkflowCarry)): foreach ($tbWorkflowCarry as $tbWfv): ?><input type="hidden" name="workflow[]" value="<?=h($tbWfv)?>"><?php endforeach; elseif ($tbWorkflowCarry !== null): ?><input type="hidden" name="workflow" value="<?=h((string)$tbWorkflowCarry)?>"><?php endif; continue; endif; foreach (filter_values($fk) as $fv): ?><input type="hidden" name="<?=$fk?>[]" value="<?=h($fv)?>"><?php endforeach; endforeach; if ($fScheduled): /* Scheduled only: the tick lives in the advanced panel; a search from this form must not drop an active filter, exactly like the other filters carried above. */ ?><input type="hidden" name="scheduled" value="1"><?php endif; if ($fMine): /* My tasks (#99 T10): the menu link's narrowing rides every search from this form as its own hidden field - the scalar shape the strictness reading expects. */ ?><input type="hidden" name="mine" value="1"><?php endif; ?><div class="col-md-2"><input class="form-control" name="q" value="<?=h($_GET['q']??'')?>" placeholder="Search tasks" aria-label="Search tasks"></div><div class="col-md-auto d-grid"><button class="btn btn-outline-secondary<?= $advancedActive ? ' border-primary' : '' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#advanced-filters" aria-expanded="<?= $advancedOpen ? 'true' : 'false' ?>" aria-controls="advanced-filters">Advanced filter<?= $advancedActive ? ' <span class="badge text-bg-info ms-1">on</span>' : '' ?></button></div><?php if (tb_list_view_has_selection($page)): ?><div class="col-md-auto d-grid"><a class="btn btn-outline-danger" href="<?=h('?page='.$page.'&clear_search=1')?>" title="Drop the stored selection and show the plain list">Clear search</a></div><?php endif; ?></form><?php // #48: the advanced area (dropdowns, Filter button, saved searches) is the toggleable rest of the card - hidden by default, expanded when one of the advanced filters is active in the visitor's own request (#119: a replayed session view keeps it closed; #175 v2: an explicit adv=1/0 request key from the kanban drop round-trip pins the state). ?><div class="collapse<?= $advancedOpen ? ' show' : '' ?>" id="advanced-filters"><div><form class="row g-2 align-items-end"><input type="hidden" name="page" value="<?=h($page)?>"><input type="hidden" name="q" value="<?=h($_GET['q']??'')?>"><div class="col-md-2"><label class="form-label small muted mb-1" for="filter-assignee">Assignees</label><select class="form-select" id="filter-assignee" name="assignee[]" multiple size="4"><option value="unassigned" <?=in_array('unassigned',$fAssignees,true)?'selected':''?>>Unassigned</option><?php foreach($users as $u): ?><option value="<?=$u['id']?>" <?=in_array((string)$u['id'],$fAssignees,true)?'selected':''?>><?=h($u['display_name'])?></option><?php endforeach; if(!$users): ?><option value="" disabled>No users yet</option><?php endif; ?></select></div><div class="col-md-2"><label class="form-label small muted mb-1" for="filter-creator">Creators</label><select class="form-select" id="filter-creator" name="creator[]" multiple size="4"><?php foreach($users as $u): ?><option value="<?=$u['id']?>" <?=in_array((string)$u['id'],$fCreators,true)?'selected':''?>><?=h($u['display_name'])?></option><?php endforeach; if(!$users): ?><option value="" disabled>No users yet</option><?php endif; ?></select></div><div class="col-md-2"><label class="form-label small muted mb-1" for="filter-status">Statuses <?=tb_help('The list follows the department and workflow picks - with nothing picked only the statuses that belong to no workflow show.')?></label><select class="form-select" id="filter-status" name="status[]" multiple size="4" data-tb-scope="status"><?php foreach($statuses as $st): $stScope=tb_status_scope_attrs($scopeMap,(int)$st['id']); ?><option value="<?=$st['id']?>"<?=$stScope?> <?=in_array((string)$st['id'],$fStatuses,true)?'selected':''?>><?=h($st['name'])?></option><?php endforeach; ?></select></div><div class="col-md-2"><label class="form-label small muted mb-1" for="filter-parent">Parents</label><select class="form-select" id="filter-parent" name="parent[]" multiple size="4"><option value="none" <?=in_array('none',$fParents,true)?'selected':''?>>No parent</option><?php foreach($parents as $pt): ?><option value="<?=$pt['parent_id']?>" <?=in_array((string)$pt['parent_id'],$fParents,true)?'selected':''?>>#<?=$pt['parent_id']?> · <?=h($pt['parent_title'])?></option><?php endforeach; ?></select></div><div class="col-md-2"><label class="form-label small muted mb-1" for="filter-project">Projects</label><select class="form-select" id="filter-project" name="project[]" multiple size="4"><option value="none" <?=in_array('none',$fProjects,true)?'selected':''?>>No project</option><?php foreach($projectOptions as $po): ?><option value="<?=$po['id']?>" <?=in_array((string)$po['id'],$fProjects,true)?'selected':''?>>#<?=$po['id']?> · <?=h($po['name'])?></option><?php endforeach; ?></select></div><div class="col-md-2"><label class="form-label small muted mb-1" for="filter-department">Departments</label><select class="form-select" id="filter-department" name="department[]" multiple size="4" data-tb-scope="department"><?php foreach($departmentOptions as $departmentOption): ?><option value="<?=$departmentOption['id']?>" <?=in_array((string)$departmentOption['id'],$fDepartments,true)?'selected':''?>><?=h((string)$departmentOption['name'])?></option><?php endforeach; ?></select></div><?php if ($workflowOptions): /* #270 round 2: ONE workflow key on every surface. The task list keeps the single select (one scalar workflow= value); the kanban board picker IS the board picker's key (#50 re-cut): a multi select there - several picks submit workflow[] and render the grouped board, one labeled group per workflow, nothing picked opens the default workflow's board. Options are the department-scoped subset (points 3+4), the full tagged list rides data-tb-workflow-options for the live repopulation script below. */ ?><div class="col-md-2"><label class="form-label small muted mb-1" for="filter-workflow">Workflow<?= $tbKanbanMulti ? ' '.tb_help('Hold Ctrl/Cmd to pick several workflows - several picked workflows render the grouped board, one labeled group per workflow. Nothing picked opens the default workflow\'s board.') : '' ?></label><select class="form-select" id="filter-workflow" name="<?= $tbKanbanMulti ? 'workflow[]' : 'workflow' ?>"<?= $tbKanbanMulti ? ' multiple size="4"' : '' ?> data-tb-workflow-options="<?=h($tbWorkflowJson)?>" data-tb-scope="workflow"><?php if (!$tbKanbanMulti): ?><option value="">All workflows</option><?php endif; ?><?php foreach($tbScopedWorkflows as $workflowOption): ?><option value="<?=$workflowOption['id']?>"<?=in_array((string)$workflowOption['id'],$tbWorkflowMarks,true)?' selected':''?><?=tb_workflow_dept_attr($scopeMap,(int)$workflowOption['id'])?>>#<?=$workflowOption['id']?> · <?=h((string)$workflowOption['name'])?></option><?php endforeach; ?></select></div><?php endif; ?><div class="col-md-auto d-flex align-items-end pb-1"><div class="form-check mb-0"><input class="form-check-input" type="checkbox" value="1" name="scheduled" id="filter-scheduled"<?=$fScheduled?' checked':''?> onchange="this.form.submit()" title="Apply the scheduled-only filter right away"><label class="form-check-label small text-nowrap" for="filter-scheduled">Scheduled only</label></div></div><div class="col-md-2 d-grid"><button class="btn btn-outline-primary">Filter</button></div><div class="col-md-auto d-flex align-items-end pb-1"><?=tb_help('Hold Ctrl/Cmd to pick several values in a dropdown; an empty dropdown filters nothing. Values inside one dropdown match any of them, different dropdowns combine.')?></div></form>
<div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mt-3 pt-3 border-top"><?php if($savedSearches): ?><div class="d-flex align-items-center gap-2 flex-wrap"><div class="dropdown"><button class="btn btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">Saved searches <span class="badge text-bg-secondary"><?=count($savedSearches)?></span></button><div class="dropdown-menu"><div class="dropdown-item"><a class="text-decoration-none <?= tb_list_view_has_selection($page) ? 'fw-semibold' : 'muted' ?>" href="<?=h('?page='.$page.'&clear_search=1')?>" title="Show the plain list without any saved search">- Not selected -</a></div><div class="dropdown-divider"></div><?php foreach($savedSearches as $sv): ?><div class="dropdown-item d-flex align-items-center justify-content-between gap-3 text-nowrap"><a class="text-decoration-none flex-grow-1" href="<?=h('?page='.$page.'&'.$sv['query'])?>" title="Open the saved search <?=h($sv['name'])?>"><?=h($sv['name'])?></a><form method="post" class="d-inline" onsubmit="return confirm('Delete this saved search?')"><?=csrf_field()?><input type="hidden" name="action" value="delete_search"><input type="hidden" name="id" value="<?=$sv['id']?>"><input type="hidden" name="return" value="<?=h($returnUrl)?>"><button class="btn btn-sm btn-link text-danger p-0 lh-1" title="Delete this saved search" aria-label="Delete the saved search <?=h($sv['name'])?>">&times;</button></form></div><?php endforeach; ?></div></div><?php /* #132: the card says WHICH saved search (if any) the current filters came from - the same canonical comparison the stored links are built with, so the name only shows while the view really is that stored search (a hand-modified filter set or the plain list stays unnamed). */ $tbSelectedSearch=tb_saved_search_selected($savedSearches); if($tbSelectedSearch!==null): ?><span class="small muted">Selected:</span><span class="badge text-bg-primary" data-tb-saved-search-selected="<?=h((string)$tbSelectedSearch['name'])?>" title="The current filters are the saved search <?=h((string)$tbSelectedSearch['name'])?>"><?=h((string)$tbSelectedSearch['name'])?></span><?php endif; ?></div><?php else: ?><span class="small muted" id="saved-searches-empty">No saved searches yet.</span><?php endif; ?>
    <form method="post" class="d-flex align-items-center gap-2"><?=csrf_field()?><input type="hidden" name="action" value="save_search"><input type="hidden" name="save_page" value="<?=h($page)?>"><label class="visually-hidden" for="save-search-name">Name this search</label><input class="form-control" id="save-search-name" name="name" maxlength="200" placeholder="Name this search" aria-label="Name for the saved search" required><button class="btn btn-outline-primary text-nowrap" title="Save the current list filters as a search">Save search</button><?php foreach (TASK_BOARD_SEARCH_KEYS as $fk): if (($fv=filter_query_value($fk))===null) continue; if (is_array($fv)): foreach ($fv as $fvOne): ?><input type="hidden" name="<?=$fk?>[]" value="<?=h($fvOne)?>"><?php endforeach; else: ?><input type="hidden" name="<?=$fk?>" value="<?=h($fv)?>"><?php endif; endforeach; ?></form></div></div></div></div>
<script>
// #236: the panel state the visitor drags on has to survive a refresh of any
// URL - the Bootstrap toggle fires no request, so every drag announces itself
// here: the fetch lands the state in the session slot through ?page=adv_state
// (an endpoint that answers before the activity log - a toggle is the panel's
// own bookkeeping, not board activity), and the address bar carries the same
// state as adv=1/0 so even a refresh the fetch lost renders what is on
// screen. The listeners sit on the collapse element itself, which the #51
// realtime refresh never replaces (only #tb-list-region's children swap).
(function(){
var el=document.getElementById('advanced-filters');
if(!el)return;
var page=<?=json_encode($page, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;
var announce=function(state){
    try{fetch('?page=adv_state&for='+encodeURIComponent(page)+'&state='+state,{keepalive:true,cache:'no-store'});}catch(e){}
    try{var url=new URL(location.href);url.searchParams.set('adv',state);history.replaceState(null,'',url);}catch(e){}
};
el.addEventListener('shown.bs.collapse',function(){announce('1');});
el.addEventListener('hidden.bs.collapse',function(){announce('0');});
})();
</script>
    <?=tb_scope_chain_script()?>
<?php if ($workflowOptions): /* #270 round 2: the workflow filter follows the departments live - the select rebuilds on every department change. #295 round 2: the rebuild (tb_workflow_rebuild_script) keeps every option's data-dept scope and the picked value, so the pair with the chain script narrows the list instead of disabling it or dropping the pick (the UAT's Defect 2). The card sits OUTSIDE #tb-list-region, so the realtime refresh never replaces these nodes. */ ?>
    <?=tb_workflow_rebuild_script()?>
<?php endif; ?>
    <?php
}

// --- Theme settings (Task #11) -------------------------------------------

/** Themes a user can pick from. 'light' is the original look of the board. */
function valid_themes(): array { return ['light', 'dark']; }

/** Maps any stored or submitted value to a valid theme, falling back to 'light'. */
function normalize_theme(?string $theme): string { return in_array($theme, valid_themes(), true) ? $theme : 'light'; }

/** The theme of the signed-in user (falls back to 'light' for anonymous visitors). */
function current_theme(): string { return normalize_theme(user()['theme'] ?? null); }

/**
 * Adds the users.theme column in place for boards whose database was created
 * before the theme feature existed, so the feature works without a manual
 * schema migration on the live board. No-op when the column already exists
 * (fresh installs get it from schema.sql).
 */
function ensure_users_theme_column(PDO $pdo): void {
    try {
        $pdo->query('SELECT theme FROM users LIMIT 1');
        return;
    } catch (Throwable $e) {
        // Column missing: fall through and add it.
    }
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $pdo->exec("ALTER TABLE users ADD COLUMN theme TEXT NOT NULL DEFAULT 'light'");
    } else {
        $pdo->exec("ALTER TABLE users ADD COLUMN theme VARCHAR(20) NOT NULL DEFAULT 'light'");
    }
}

// How stale a stored last_seen_at may be before an authenticated request
// refreshes it (#30). The write is the only cost of tracking activity, and on
// a board where every click is a request an unconditional UPDATE would churn
// the users table for no visible change: the admin page reads minutes, so a
// two-minute window still lands the one write that matters (the first of a
// burst, and the first request after a login) while the rest are no-ops.
const TB_LAST_SEEN_MIN_INTERVAL_MINUTES = 2;

/**
 * Refreshes the signed-in user's last_seen_at (#30). Called once per request
 * from index.php for authenticated sessions. The UPDATE is self-throttling:
 * the WHERE clause only matches when the stored stamp is missing or older
 * than TB_LAST_SEEN_MIN_INTERVAL_MINUTES, so most requests cost one indexed
 * no-op statement and the column stays good enough for minute-resolution
 * labels. The stamp is written and compared on the database's own clock
 * (CURRENT_TIMESTAMP / NOW() / datetime('now')), so PHP's timezone setting
 * can never skew it.
 */
function tb_touch_last_seen(PDO $pdo): void {
    $u = user();
    if ($u === null) return;   // anonymous requests are not user activity
    // The stamp is an epoch second (#108): the throttling comparison is plain
    // integer arithmetic on the same clock every other stamp uses, so no
    // dialect branch and no database-clock indirection is needed anymore.
    $st = $pdo->prepare('UPDATE users SET last_seen_at = ? WHERE id = ? AND (last_seen_at IS NULL OR last_seen_at < ?)');
    $st->execute([time(), $u['id'], time() - TB_LAST_SEEN_MIN_INTERVAL_MINUTES * 60]);
    // Keep the session copy in step with the column: the navbar renders the
    // signed-in user's activity dot from the session, so whenever the stored
    // stamp is actually refreshed, the session learns the new value too.
    if ($st->rowCount() > 0 && isset($_SESSION['user']) && is_array($_SESSION['user'])) {
        $_SESSION['user']['last_seen_at'] = time();
    }
}

/**
 * The 'active: 23 minutes ago' label of the admin page's Last active column
 * (#30). Pure: pass $now (a unix timestamp) to pin the clock — the page feeds
 * it the database's own current timestamp, so a label is always computed on
 * the same clock the stamp was written with; tests pass a fixed one. NULL (a
 * user not seen since the feature landed) reads 'never'.
 */
function tb_last_seen_label(int|string|null $lastSeenAt, ?int $now = null): string {
    if ($lastSeenAt === null || $lastSeenAt === '' || (string)$lastSeenAt === '0') return 'never';
    $ts = (int)$lastSeenAt;
    if ($ts <= 0) return 'unknown';
    $s = ($now ?? tb_default_now_ts()) - $ts;
    if ($s < 0) $s = 0;   // a clock hiccup must not read negative
    if ($s < 60) return 'just now';
    if ($s < 3600) {   // whole minutes: the task's '23 minutes ago'
        $m = intdiv($s, 60);
        return $m === 1 ? '1 minute ago' : $m . ' minutes ago';
    }
    if ($s < 86400) {  // the task's '1h 12m ago'
        $h = intdiv($s, 3600);
        $m = intdiv($s % 3600, 60);
        return $h . 'h' . ($m > 0 ? ' ' . $m . 'm' : '') . ' ago';
    }
    if ($s < 30 * 86400) {   // '3d 4h ago' for the recent past
        $d = intdiv($s, 86400);
        $h = intdiv($s % 86400, 3600);
        return $d . 'd' . ($h > 0 ? ' ' . $h . 'h' : '') . ' ago';
    }
    return intdiv($s, 86400) . 'd ago';   // and plain days for the long tail
}

// The traffic-light thresholds of the activity dot (#30): green = seen within
// the last 15 minutes, yellow = seen 15-60 minutes ago, red = seen longer ago.
// Named constants so the admin wording and the tests stay in lockstep. Since
// #34 they double as the DEFAULTS of the configurable periods: the settings
// page (?page=activity_settings) stores an administrator-defined period list
// in the app_settings table, and these constants keep the pre-#34 behaviour
// byte-identical until somebody actually saves their own periods.
const TB_ACTIVITY_GREEN_AFTER_MINUTES = 15;
const TB_ACTIVITY_YELLOW_AFTER_MINUTES = 60;

/** Colours a period may use for its dot (#34); one CSS class each in the page style block. */
const TB_ACTIVITY_COLORS = ['green', 'yellow', 'red', 'grey'];

/** app_settings key (#34) under which the configured period list is stored as JSON. */
const TB_ACTIVITY_SETTINGS_KEY = 'activity_levels';

/**
 * The built-in activity periods (#34): the exact pre-#34 behaviour expressed
 * as a period list, so an untouched board renders the same dots as before.
 * Shape of every period (here and in the stored JSON):
 *   ['until_minutes' => ?int, 'color' => ?string, 'character' => ?string]
 * until_minutes is the inclusive upper age bound in minutes; null (allowed
 * only on the last period) means "forever". A period renders as a coloured
 * dot when it carries a colour, else as its character glyph.
 */
function tb_activity_levels_default(): array {
    return [
        ['until_minutes' => TB_ACTIVITY_GREEN_AFTER_MINUTES, 'color' => 'green', 'character' => null],
        ['until_minutes' => TB_ACTIVITY_YELLOW_AFTER_MINUTES, 'color' => 'yellow', 'character' => null],
        ['until_minutes' => null, 'color' => 'red', 'character' => null],
    ];
}

/**
 * Validates a period list (#34). Returns null when the list is usable, else
 * the message for the settings form. Rules: 2-5 periods; every period shows
 * exactly one of a known colour or a 1-3 character glyph; every period but
 * the last has a positive minute bound; the bounds increase strictly, so the
 * periods tile the timeline without gaps or overlaps.
 */
function tb_activity_levels_validation_error(array $levels): ?string {
    $count = count($levels);
    if ($count < 2) return 'Define at least two periods.';
    if ($count > 5) return 'At most five periods are supported.';
    $previous = null;
    foreach ($levels as $i => $level) {
        $label = 'Period ' . ($i + 1);
        if (!is_array($level)) return $label . ' is malformed.';
        // The filled toggle (#112) is stored only for colour rows and must be
        // a real boolean when present - a hand-edited row with anything else
        // is rejected so the loader falls back to the built-ins.
        if (($level['filled'] ?? null) !== null && !is_bool($level['filled'])) return $label . ' is malformed.';
        $minutes = $level['until_minutes'] ?? null;
        $color = $level['color'] ?? null;
        $character = $level['character'] ?? null;
        $isLast = $i === $count - 1;
        if ($minutes === null) {
            if (!$isLast) return $label . ' needs an upper minute bound - only the last period may run forever.';
        } else {
            if (!is_int($minutes) || $minutes < 1 || $minutes > 525600) return $label . ' needs a bound between 1 and 525600 minutes (or an empty bound on the last period).';
            if ($previous !== null && $minutes <= $previous) return $label . ' must start after the previous period ends: the bounds have to increase.';
        }
        if ($color !== null && $character !== null) return $label . ' must pick one: a colour or a character.';
        if ($color !== null) {
            if (!in_array($color, TB_ACTIVITY_COLORS, true)) return $label . ' uses an unknown colour.';
        } elseif ($character !== null) {
            if (trim($character) === '') return $label . ' cannot show an empty character.';
            if (preg_match_all('/./us', $character) > 3) return $label . ' character is limited to 3 characters.';
        } else {
            return $label . ' needs a colour or a character.';
        }
        $previous = $minutes;
    }
    return null;
}

/**
 * Builds the period list from the settings form's rows (#34). $rows is the
 * levels[minutes][] / levels[style][] / levels[character][] arrays PHP
 * assembles from the posted form. Fully unused rows are dropped; a
 * 'color:<name>' style value becomes that colour, the 'character' style
 * takes the row's character field. Validate the result with
 * tb_activity_levels_validation_error() before storing it.
 */
function tb_activity_levels_from_form(array $rows): array {
    $count = is_array($rows['minutes'] ?? null) ? count($rows['minutes']) : 0;
    $levels = [];
    for ($i = 0; $i < $count; $i++) {
        $minutes = trim((string)($rows['minutes'][$i] ?? ''));
        $style = (string)($rows['style'][$i] ?? '');
        $character = trim((string)($rows['character'][$i] ?? ''));
        if ($minutes === '' && $style === '' && $character === '') continue;
        $level = ['until_minutes' => null, 'color' => null, 'character' => null];
        if ($minutes !== '' && preg_match('/^\d+$/', $minutes)) $level['until_minutes'] = (int)$minutes;
        if ($style === 'character') {
            $level['character'] = $character;
        } elseif (str_starts_with($style, 'color:')) {
            $level['color'] = substr($style, 6);
            // The filled toggle (#112): a row-keyed hidden+checkbox pair
            // posts '1' or '0' for every row, so the alignment with the
            // minutes/style arrays never drifts. The key is stored only
            // when the form actually posted the filled array - a save in
            // the pre-#112 shape stores no key and the renderer keeps the
            // legacy defaults (solid colours, hollow grey). Character rows
            // carry no shape and the renderer ignores the key for glyphs.
            if (is_array($rows['filled'] ?? null)) {
                $level['filled'] = !empty($rows['filled'][$i]);
            }
        }
        $levels[] = $level;
    }
    return $levels;
}

/**
 * Reads the configured activity periods from the app_settings table (#34).
 * A missing row, corrupt JSON or an invalid stored list all fall back to the
 * built-in periods - the dots never disappear because of a bad save. This is
 * also the loader index.php uses to fill the request-wide configuration.
 */
function tb_load_activity_levels(PDO $pdo): array {
    try {
        $s = $pdo->prepare('SELECT value FROM app_settings WHERE name=?');
        $s->execute([TB_ACTIVITY_SETTINGS_KEY]);
        $raw = $s->fetchColumn();
    } catch (Throwable $e) {
        return tb_activity_levels_default();   // the table is not there yet: defaults
    }
    if ($raw === false || $raw === null || $raw === '') return tb_activity_levels_default();
    $decoded = json_decode((string)$raw, true);
    if (!is_array($decoded)) return tb_activity_levels_default();
    if (tb_activity_levels_validation_error($decoded) !== null) return tb_activity_levels_default();
    return $decoded;
}

/**
 * Stores the configured activity periods (#34). null removes the stored list
 * (the board falls back to the built-in periods). Stored as JSON; a later
 * read re-validates before use, so a hand-edited row cannot break the board.
 */
function tb_save_activity_levels(PDO $pdo, ?array $levels): void {
    $isMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($levels === null) {
        $pdo->prepare('DELETE FROM app_settings WHERE name=?')->execute([TB_ACTIVITY_SETTINGS_KEY]);
        return;
    }
    $json = json_encode(array_values($levels));
    if ($json === false) throw new RuntimeException('Could not encode the activity periods.');
    if ($isMysql) {
        $pdo->prepare('INSERT INTO app_settings(name,value) VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)')->execute([TB_ACTIVITY_SETTINGS_KEY, $json]);
    } else {
        $pdo->prepare('INSERT OR REPLACE INTO app_settings(name,value) VALUES(?,?)')->execute([TB_ACTIVITY_SETTINGS_KEY, $json]);
    }
}

/**
 * The periods a request renders with (#34): an explicit $levels argument
 * wins, else the request-wide configuration index.php loaded from
 * app_settings, else the built-in defaults.
 */
function tb_activity_levels_current(?array $levels = null): array {
    if ($levels !== null) return $levels;
    $global = $GLOBALS['TB_ACTIVITY_LEVELS'] ?? null;
    return is_array($global) && $global !== [] ? $global : tb_activity_levels_default();
}

/**
 * The clock the activity ages are computed against (#14). Since #108 every
 * stamp is an epoch second written with PHP's time(), so there is exactly
 * one clock on the board - time() is timezone-independent and can never
 * disagree with the database the way the old string datetimes could (the
 * '1 minute ago' vs 'hours old' mismatch of #30 is structurally gone).
 * Tests and other callers that need a pinned clock keep passing $now
 * explicitly; this stays the shared default so that discipline survives.
 */
function tb_default_now_ts(): int {
    return time();
}

/**
 * The date/time display formats a viewer can pick on the Settings page
 * (#110). An allowlist, not free-form date() input: every entry is a shape
 * the board can render safely, the labels double as validation on every
 * read, and a stale or crafted preference falls back to the default instead
 * of breaking a page. The first entry is the default and is byte-identical
 * to the classic board's render, so a user who never opens Settings sees
 * exactly what they saw before #110.
 */
const TB_DATETIME_FORMAT_DEFAULT = 'Y-m-d H:i:s';

function tb_datetime_formats(): array {
    return [
        'Y-m-d H:i:s' => '2026-11-24 17:05:56',
        'Y-m-d H:i' => '2026-11-24 17:05',
        'd/m/Y H:i' => '24/11/2026 17:05',
        'm/d/Y h:i A' => '11/24/2026 05:05 PM',
        'd.m.Y H:i' => '24.11.2026 17:05',
        'D, M j, Y H:i' => 'Tue, Nov 24, 2026 17:05',
    ];
}

/**
 * The date/time format the signed-in viewer sees datetimes in (#110). Stored
 * with the #66 user_preferences discipline (key 'datetime_format'); the
 * default is the classic board shape. The value is validated against the
 * allowlist on every read, so a crafted or stale preference can never break
 * the render layer - the same discipline the #108 timezone preference uses.
 * Pure when the caller pins $format (tests, single-purpose renders).
 */
function tb_user_datetime_format(?PDO $pdo): string {
    $fmt = null;
    if ($pdo !== null && function_exists('user') && user() !== null) {
        $fmt = tb_user_pref_get($pdo, (int)user()['id'], 'datetime_format', TB_DATETIME_FORMAT_DEFAULT);
    }
    if (!is_string($fmt) || !array_key_exists($fmt, tb_datetime_formats())) {
        return TB_DATETIME_FORMAT_DEFAULT;
    }
    return $fmt;
}

/**
 * The timezone the signed-in viewer sees datetimes in (#108). Stored with the
 * #66 user_preferences discipline as an IANA name (key 'timezone'); the
 * default is UTC - the board's own storage timezone - so a fresh user sees
 * exactly what the classic board rendered until they pick their zone. The
 * value is validated against PHP's timezone list on every read, so a crafted
 * or stale preference can never break the render layer.
 */
function tb_user_timezone(PDO $pdo): DateTimeZone {
    $tz = null;
    if (function_exists('user') && user() !== null) {
        $tz = tb_user_pref_get($pdo, (int)user()['id'], 'timezone', 'UTC');
    }
    if (!is_string($tz) || $tz === '' || !in_array($tz, DateTimeZone::listIdentifiers(), true)) {
        $tz = 'UTC';
    }
    return new DateTimeZone($tz);
}

/**
 * Formats one stored epoch second (#108) for the signed-in viewer: the
 * database never formats a date anymore - the integer travels to the render
 * layer and becomes a local datetime exactly where it is displayed. NULL/0
 * (a stamp that was never set - last_seen, archived_at) renders as the
 * classic empty-ish 'never' marker the string era used for NULL.
 *
 * Since #110 the shape comes from the viewer's Settings preference (the
 * tb_datetime_formats() allowlist) - pass $format to pin one (tests,
 * single-purpose renders); the default keeps the classic board's exact
 * shape, so nobody's render changes until they pick a format themselves.
 */
function tb_dt(int|string|null $ts, ?PDO $pdo = null, ?DateTimeZone $tz = null, ?string $format = null): string {
    if ($ts === null || (int)$ts <= 0) return 'never';
    $globals = $GLOBALS['TB_PDO'] ?? null;
    $zone = $tz ?? tb_user_timezone($pdo ?? $globals);
    $fmt = $format ?? tb_user_datetime_format($pdo ?? $globals);
    $d = new DateTime('@' . (int)$ts);
    $d->setTimezone($zone);
    return $d->format($fmt);
}

/**
 * The 'how long ago' suffix of a stored epoch second (#110): '' for a stamp
 * that was never set (the render stays the bare 'never' marker) and for a
 * future stamp (a next-run moment is not 'ago' anything - the absolute time
 * already says when it happens), 'just now' inside the first minute and the
 * bucketed '(15 minutes ago)' / '(2 days ago)' form afterwards. Pure: pass
 * $now to pin the clock (tests), else the shared default clock.
 */
function tb_ago_suffix(int|string|null $ts, ?int $now = null): string {
    if ($ts === null || (int)$ts <= 0) return '';
    $s = ($now ?? tb_default_now_ts()) - (int)$ts;
    if ($s < 0) return '';
    if ($s < 60) return 'just now';
    $unit = static function (int $n, string $word): string {
        return $n . ' ' . ($word . ($n === 1 ? '' : 's')) . ' ago';
    };
    $minutes = intdiv($s, 60);
    if ($minutes < 60) return $unit($minutes, 'minute');
    $hours = intdiv($s, 3600);
    if ($hours < 24) return $unit($hours, 'hour');
    $days = intdiv($s, 86400);
    if ($days < 7) return $unit($days, 'day');
    if ($days < 30) return $unit(intdiv($days, 7), 'week');
    if ($days < 365) return $unit(intdiv($days, 30), 'month');
    return $unit(intdiv($days, 365), 'year');
}

/**
 * The full 'when was this' render of a stored epoch second (#110): the
 * absolute datetime in the viewer's timezone and format (tb_dt()) with the
 * relative 'how long ago' suffix appended - 2026-11-22 06:46:16 (15 minutes
 * ago). Stamps that never were set render the bare 'never' marker and future
 * stamps render the bare absolute time, so a caller can opt in everywhere
 * without special-casing. Pure: pin $now (clock), $tz, $format in tests.
 */
function tb_ago(int|string|null $ts, ?PDO $pdo = null, ?DateTimeZone $tz = null, ?int $now = null, ?string $format = null): string {
    $dt = tb_dt($ts, $pdo, $tz, $format);
    $suffix = tb_ago_suffix($ts, $now);
    return $suffix === '' ? $dt : $dt . ' (' . $suffix . ')';
}

/**
 * The index of the period a last_seen stamp falls into (#34). Pure: pass
 * $now to pin the clock (the pages feed the database's own current
 * timestamp; tests a fixed one) and $levels to pin the configuration. A
 * missing or unparsable stamp lands in the last period - the "long gone"
 * end of the scale, exactly where #30 put it.
 */
function tb_activity_bucket(int|string|null $lastSeenAt, ?int $now = null, ?array $levels = null): int {
    $levels = tb_activity_levels_current($levels);
    if ($lastSeenAt === null || $lastSeenAt === '' || (string)$lastSeenAt === '0') return count($levels) - 1;
    $ts = (int)$lastSeenAt;
    if ($ts <= 0) return count($levels) - 1;
    // Second granularity (#14): the bucket changes at exactly the boundary
    // seconds, and minute-truncation would make 59:59 and 60:01 the same
    // bucket as the boundaries themselves, which contradicts the thresholds.
    $s = max(0, ($now ?? tb_default_now_ts()) - $ts);
    foreach ($levels as $i => $level) {
        $until = is_array($level) ? ($level['until_minutes'] ?? null) : null;
        if ($until === null || $s <= $until * 60) return (int)$i;
    }
    return count($levels) - 1;
}

/**
 * The activity level of a user stamp (#34): the colour of the period the
 * stamp falls into — 'green', 'yellow', 'red' and, since the settings page
 * can add one, 'grey'. A period configured to render as a character instead
 * of a colour reports 'red' (the safe end of the scale) so callers that only
 * know colours keep working. With the default periods in effect the result
 * is exactly the pre-#34 green/yellow/red (#30). Pure: pass $now to pin the
 * clock; pass $levels to pin the configuration.
 */
function tb_activity_level(int|string|null $lastSeenAt, ?int $now = null, ?array $levels = null): string {
    $levels = tb_activity_levels_current($levels);
    $bucket = tb_activity_bucket($lastSeenAt, $now, $levels);
    $color = is_array($levels[$bucket] ?? null) ? ($levels[$bucket]['color'] ?? null) : null;
    return $color ?? 'red';
}

/**
 * The human title of one period (#34), for the dot's title attribute so the
 * colour is never the only carrier of the meaning. The built-in periods keep
 * the exact #30 wording; administrator-configured periods get generated
 * wording from their bounds.
 */
function tb_activity_level_title(int $bucket, ?array $levels = null): string {
    $levels = tb_activity_levels_current($levels);
    $isDefault = $levels === tb_activity_levels_default();
    if ($isDefault) {
        $legacy = ['Active in the last 15 minutes', 'Not active in the last hour', 'Inactive for over an hour'];
        return $legacy[$bucket] ?? 'Inactive for over an hour';
    }
    $until = is_array($levels[$bucket] ?? null) ? ($levels[$bucket]['until_minutes'] ?? null) : null;
    if ($until === null) return 'Last seen longer ago than every period above';
    if ($until < 60) return 'Seen within the last ' . $until . ' minutes';
    if ($until === 60) return 'Seen within the last hour';
    if ($until === 1440) return 'Seen within the last day';
    if ($until % 60 === 0) return 'Seen within the last ' . intdiv($until, 60) . ' hours';
    return 'Seen within the last ' . $until . ' minutes';
}

/**
 * The activity indicator for one period index (#34) — tb_activity_dot()
 * renders this, and the settings page's legend previews each period with it
 * without fabricating stamps. A period with a colour renders as a coloured
 * disc; a character-only period renders its glyph. Both carry a title naming
 * the state, so the colour is never the only carrier of the meaning.
 *
 * Since #112 every colour period also carries the filled toggle: the solid
 * dot or the hollow circle character ○, per the administrator's pick on the
 * settings page. The grey period keeps rendering the EMPTY circle character
 * ○ (#106) unless the toggle says filled - the picker labelled it "grey
 * (empty)" because the CSS disc rendered filled while the label promised an
 * empty shape; with the toggle the same grey can now also render as the
 * solid disc the label originally lied about. The hollow grey keeps the
 * byte-exact #106 markup (the .tb-activity-empty class already carries the
 * grey glyph colour); the other colours hollow out through their own class
 * so the CSS can recolour the glyph.
 */
function tb_activity_dot_for_bucket(int $bucket, ?array $levels = null, ?string $exact = null): string {
    $levels = tb_activity_levels_current($levels);
    $bucket = max(0, min($bucket, count($levels) - 1));
    $title = tb_activity_level_title($bucket, $levels);
    // The exact 'last active' scale (#163): when the caller holds a real
    // stamp, the period wording gains the precise tb_ago_suffix() form - the
    // period still names what the colour means, the suffix says exactly when
    // the user was last seen. Callers without a stamp (the settings page's
    // legend previews every period without fabricating one) keep the bare
    // period wording.
    if ($exact !== null && $exact !== '') {
        $title .= ' · ' . $exact;
    }
    $level = is_array($levels[$bucket] ?? null) ? $levels[$bucket] : [];
    if (($level['character'] ?? null) !== null && ($level['color'] ?? null) === null) {
        return '<span class="tb-activity-char" title="' . h($title) . '">' . h((string)$level['character']) . '</span>';
    }
    // Colour style (#112): the filled toggle picks the solid dot or the
    // hollow circle. Legacy rows without the key keep the #34/#106 split -
    // every colour solid, grey hollow - so an existing configuration renders
    // exactly what it rendered before #112.
    $color = (string)($level['color'] ?? 'red');
    if (tb_activity_style_filled($level)) {
        return '<span class="tb-activity-dot tb-activity-' . $color . '" title="' . h($title) . '"></span>';
    }
    if ($color === 'grey') {
        return '<span class="tb-activity-empty" title="' . h($title) . '">&#9675;</span>';
    }
    return '<span class="tb-activity-empty tb-activity-' . $color . '" title="' . h($title) . '">&#9675;</span>';
}

/**
 * Whether one period's colour style renders as the solid dot or the hollow
 * circle (#112): the stored 'filled' key wins; without it the pre-#112
 * default applies - every colour solid, grey hollow (#106). Pure.
 */
function tb_activity_style_filled(array $level): bool {
    $filled = $level['filled'] ?? null;
    if (is_bool($filled)) return $filled;
    return ($level['color'] ?? null) !== 'grey';
}

/**
 * The activity dot next to a user name (#30): since #34 it renders the
 * request's configured periods (see tb_activity_levels_current()); with the
 * built-in ones in effect the markup is byte-identical to the #30 output.
 *
 * Since #163 the title carries the exact 'Last active: X ago' render of the
 * stamp (tb_ago_suffix(), the shared #110 helper) appended to the period
 * wording - the from-to bucket stays, the hover also says precisely when.
 * Rows without a real stamp (never seen, unparsable, zeroed, future) keep
 * the bare period wording: there is no moment to name.
 */
function tb_activity_dot(int|string|null $lastSeenAt, ?int $now = null, ?array $levels = null): string {
    $exact = null;
    $suffix = tb_ago_suffix($lastSeenAt, $now);
    if ($suffix !== '') {
        $exact = 'Last active: ' . $suffix;
    }
    return tb_activity_dot_for_bucket(tb_activity_bucket($lastSeenAt, $now, $levels), $levels, $exact);
}

/** app_settings key (#106) under which the logged-out indicator is stored as JSON. */
const TB_LOGGED_OUT_SETTINGS_KEY = 'logged_out_indicator';

/**
 * The built-in logged-out indicator (#106): the grey empty circle. A user who
 * explicitly signed out shows this instead of their activity dot until they
 * sign back in, so "signed off" reads differently from "idle for a while" at
 * a glance. Administrators can replace it on the activity periods page with
 * any of the period colours or a short character; the built-in shape matches
 * the period shape (['color' => ?string, 'character' => ?string]) minus the
 * minute bound a logged-out state does not have.
 */
function tb_logged_out_indicator_default(): array {
    return ['color' => 'grey', 'character' => null];
}

/**
 * Validates a logged-out indicator (#106). Returns null when usable, else the
 * message for the settings form. It must pick exactly one of a known colour
 * or a non-empty character of at most 3 characters - the same discipline as
 * the period rows of #34, minus the minute bound.
 */
function tb_logged_out_indicator_validation_error(array $indicator): ?string {
    $color = $indicator['color'] ?? null;
    $character = $indicator['character'] ?? null;
    // The filled toggle (#112) must be a real boolean when present - a
    // hand-edited row with anything else is rejected so the loader falls
    // back to the built-in grey circle.
    if (($indicator['filled'] ?? null) !== null && !is_bool($indicator['filled'])) return 'The logged-out indicator is malformed.';
    if ($color !== null && $character !== null) return 'The logged-out indicator must pick one: a colour or a character.';
    if ($color !== null) {
        if (!in_array($color, TB_ACTIVITY_COLORS, true)) return 'The logged-out indicator uses an unknown colour.';
    } elseif ($character !== null) {
        if (trim((string)$character) === '') return 'The logged-out indicator cannot show an empty character.';
        if (preg_match_all('/./us', (string)$character) > 3) return 'The logged-out indicator character is limited to 3 characters.';
    } else {
        return 'The logged-out indicator needs a colour or a character.';
    }
    return null;
}

/**
 * Builds the indicator from the settings form (#106): posted['style'] is
 * 'color:<name>', 'character' or '' (disable - signed-out users keep showing
 * their plain activity dot); posted['character'] carries the glyph for the
 * character style. Validate the result with
 * tb_logged_out_indicator_validation_error() before storing it.
 */
function tb_logged_out_indicator_from_form(array $posted): ?array {
    $style = (string)($posted['style'] ?? '');
    $character = (string)($posted['character'] ?? '');
    if ($style === '' || $style === 'none') return null;
    if ($style === 'character') return ['color' => null, 'character' => $character];
    if (str_starts_with($style, 'color:')) {
        // The filled toggle (#112): stored only when the form posted it - a
        // save in the pre-#112 shape keeps the renderer's legacy defaults
        // (solid colours, grey hollow), so nothing changes for an old client.
        $indicator = ['color' => substr($style, 6), 'character' => null];
        if (array_key_exists('filled', $posted)) $indicator['filled'] = !empty($posted['filled']);
        return $indicator;
    }
    return ['color' => null, 'character' => null];
}

/**
 * Loads the stored logged-out indicator (#106). No stored row means the
 * built-in grey empty circle is in effect - the feature works out of the box
 * and the settings page shows it as the current choice. A stored row that
 * fails validation falls back to the built-in too, so a hand-edited row
 * cannot break the dots. A stored row is null when the administrator picked
 * the disable option: signed-out users then keep their plain activity dot.
 */
function tb_load_logged_out_indicator(PDO $pdo): ?array {
    try {
        $s = $pdo->prepare('SELECT value FROM app_settings WHERE name=?');
        $s->execute([TB_LOGGED_OUT_SETTINGS_KEY]);
        $raw = $s->fetchColumn();
    } catch (Throwable $e) {
        return tb_logged_out_indicator_default();   // the table is not there yet: default
    }
    if ($raw === false || $raw === null || $raw === '') return tb_logged_out_indicator_default();
    $decoded = json_decode((string)$raw, true);
    if (!is_array($decoded)) return tb_logged_out_indicator_default();
    if (($decoded['disabled'] ?? null) === true) return null;
    unset($decoded['disabled']);
    if (tb_logged_out_indicator_validation_error($decoded) !== null) return tb_logged_out_indicator_default();
    return $decoded;
}

/**
 * Stores the logged-out indicator (#106). null stores the explicit disable
 * marker; anything else is stored as JSON and re-validated on every read.
 */
function tb_save_logged_out_indicator(PDO $pdo, ?array $indicator): void {
    $isMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $payload = $indicator === null ? '{"disabled":true}' : json_encode($indicator);
    if ($payload === false) throw new RuntimeException('Could not encode the logged-out indicator.');
    if ($isMysql) {
        $pdo->prepare('INSERT INTO app_settings(name,value) VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)')->execute([TB_LOGGED_OUT_SETTINGS_KEY, $payload]);
    } else {
        $pdo->prepare('INSERT OR REPLACE INTO app_settings(name,value) VALUES(?,?)')->execute([TB_LOGGED_OUT_SETTINGS_KEY, $payload]);
    }
}

// ---- Activity log (#185) -------------------------------------------------------------------

/** The app_settings key the activity-log retention is stored under (#185). */
const TB_ACTIVITY_RETENTION_SETTINGS_KEY = 'activity_retention_days';

/** The retention a board runs on before its first explicit save (#185): one day. */
const TB_ACTIVITY_RETENTION_DEFAULT_DAYS = 1;

/**
 * How many days the activity log keeps a row; null means keep forever. The
 * report's contract: the default is one day, a cleared setting keeps the rows
 * forever. The distinction lives in the storage shape: a missing key is the
 * untouched default (1 day), an explicitly stored empty value is the forever
 * marker, and a stored number is the retention in days (clamped into
 * 1..3650 so a stray value can never keep or delete everything by accident).
 */
function tb_activity_retention_days(PDO $pdo): ?int {
    try {
        $s = $pdo->prepare('SELECT value FROM app_settings WHERE name=?');
        $s->execute([TB_ACTIVITY_RETENTION_SETTINGS_KEY]);
        $raw = $s->fetchColumn();
        // pdo_sqlite runs unbuffered: a statement left open holds the read
        // lock and the next request's write dies with "database is locked".
        // Close it before anything else runs (the suite's own discipline).
        $s->closeCursor();
    } catch (Throwable $e) {
        return TB_ACTIVITY_RETENTION_DEFAULT_DAYS;   // the settings table is not there yet: default
    }
    if ($raw === false) return TB_ACTIVITY_RETENTION_DEFAULT_DAYS;  // never saved: the default runs
    $raw = trim((string)$raw);
    if ($raw === '') return null;                                 // explicitly cleared: forever
    if (!ctype_digit($raw)) return TB_ACTIVITY_RETENTION_DEFAULT_DAYS;
    return max(1, min(3650, (int)$raw));
}

/** Stores the retention (#185): null stores the forever marker (an empty value). */
function tb_save_activity_retention_days(PDO $pdo, ?int $days): void {
    $isMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $value = $days === null ? '' : (string)$days;
    $st = $isMysql
        ? $pdo->prepare('INSERT INTO app_settings(name,value) VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)')
        : $pdo->prepare('INSERT OR REPLACE INTO app_settings(name,value) VALUES(?,?)');
    $st->execute([TB_ACTIVITY_RETENTION_SETTINGS_KEY, $value]);
    $st->closeCursor();
}

// ---- Cron log (#178) -----------------------------------------------------------------------

/** The app_settings key the cron-log retention is stored under (#178). */
const TB_CRON_LOG_RETENTION_SETTINGS_KEY = 'cron_log_retention_days';

/** The retention a board runs on before its first explicit save (#178): 30 days. */
const TB_CRON_LOG_RETENTION_DEFAULT_DAYS = 30;

/**
 * The single plain-text log file every ?page=cronjob call appends to (#178
 * AC1): logs/cron.log next to the app root. One line per call, so the
 * retention purge can work line-based.
 */
function tb_cron_log_path(): string {
    return dirname(__DIR__) . '/logs/cron.log';
}

/**
 * How many days the cron log keeps a call entry; null means keep forever.
 * The same contract the #185 activity retention reads: a missing key is the
 * untouched default (30 days), an explicitly stored empty value is the
 * forever marker, a stored number is clamped into 1..3650 so a stray value
 * can never keep or delete everything by accident.
 */
function tb_cron_log_retention_days(PDO $pdo): ?int {
    try {
        $s = $pdo->prepare('SELECT value FROM app_settings WHERE name=?');
        $s->execute([TB_CRON_LOG_RETENTION_SETTINGS_KEY]);
        $raw = $s->fetchColumn();
        // pdo_sqlite runs unbuffered: close the statement before anything
        // else runs (the suite's own discipline, see the #185 read above).
        $s->closeCursor();
    } catch (Throwable $e) {
        return TB_CRON_LOG_RETENTION_DEFAULT_DAYS;   // the settings table is not there yet: default
    }
    if ($raw === false) return TB_CRON_LOG_RETENTION_DEFAULT_DAYS;  // never saved: the default runs
    $raw = trim((string)$raw);
    if ($raw === '') return null;                                 // explicitly cleared: forever
    if (!ctype_digit($raw)) return TB_CRON_LOG_RETENTION_DEFAULT_DAYS;
    return max(1, min(3650, (int)$raw));
}

/** Stores the cron-log retention (#178): null stores the forever marker (an empty value). */
function tb_save_cron_log_retention_days(PDO $pdo, ?int $days): void {
    $isMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $value = $days === null ? '' : (string)$days;
    $st = $isMysql
        ? $pdo->prepare('INSERT INTO app_settings(name,value) VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)')
        : $pdo->prepare('INSERT OR REPLACE INTO app_settings(name,value) VALUES(?,?)');
    $st->execute([TB_CRON_LOG_RETENTION_SETTINGS_KEY, $value]);
    $st->closeCursor();
}

/**
 * Composes the one log entry a cron call carries (#178 AC1): the timestamp,
 * the endpoint and every scheduled job's result, single-line so the
 * retention purge works line-based.
 */
function tb_cron_log_entry(array $parts): string {
    return '[' . date('Y-m-d H:i:s') . '] GET ?page=cronjob | ' . implode(' | ', $parts);
}

/**
 * Appends one entry to the cron log (#178 AC1/AC4): best-effort by contract -
 * a missing logs/ directory is created, and any write failure (unwritable
 * path, full disk, race) is swallowed so the cron HTTP response can never
 * break because of the log. $path overrides the target (test seam).
 */
function tb_cron_log_append(string $entry, ?string $path = null): void {
    try {
        $file = $path ?? tb_cron_log_path();
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        @file_put_contents($file, $entry . "\n", FILE_APPEND | LOCK_EX);
    } catch (Throwable $e) {
        // AC4: the log write never breaks the cron HTTP response.
    }
}

/**
 * Purges the cron log entries older than $days (#178 AC3); null (the forever
 * setting) keeps everything. Returns the number of removed entries; every
 * failure (missing file, unwritable) counts as "nothing purged" and never
 * breaks the caller.
 */
function tb_purge_old_cron_log(?int $days): int {
    if ($days === null) return 0;
    $file = tb_cron_log_path();
    if (!is_file($file)) return 0;
    $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) return 0;
    $cutoff = time() - $days * 86400;
    $kept = [];
    $removed = 0;
    foreach ($lines as $line) {
        $stamp = preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\]/', $line, $m) ? strtotime($m[1]) : false;
        if ($stamp !== false && $stamp < $cutoff) {
            $removed++;
            continue;
        }
        $kept[] = $line;
    }
    if ($removed === 0) return 0;
    if (@file_put_contents($file, $kept ? implode("\n", $kept) . "\n" : '', LOCK_EX) === false) return 0;
    return $removed;
}

/**
 * Reads the cron log into render-ready rows (#178 reopened scope): one row
 * per logged ?page=cronjob call, NEWEST first, each carrying the parsed
 * timestamp, the endpoint and every per-job result string. NEWEST first is
 * ordered by the parsed timestamp (the v66 stamp format sorts
 * lexicographically, so the string compare IS the timestamp compare), with
 * the file order as the tie-break for equal stamps - the #178 UAT round:
 * a back-dated line (a restored or rotated log segment, a clock step-back)
 * must not jump above well-formed lines that carry a fresher stamp just
 * because it sits later in the file. Malformed lines (a hand-edited or
 * truncated file) are skipped rather than rendered, and any read failure -
 * a missing or empty file, a parked path, unreadable permissions - yields
 * an empty list so the view renders its empty state instead of an error
 * (the view is read-only and must never break on the file it reads).
 * $path overrides the source (test seam).
 */
function tb_cron_log_entries(?string $path = null): array {
    try {
        $file = $path ?? tb_cron_log_path();
        if (!is_file($file)) return [];
        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) return [];
        $entries = [];
        foreach ($lines as $line) {
            // The one shape tb_cron_log_entry() writes: [stamp] endpoint | job | job ...
            if (!preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\]\s*([^|]+)\|\s*(.*)$/', $line, $m)) continue;
            $jobs = array_values(array_filter(array_map('trim', explode(' | ', $m[3])), static fn(string $p): bool => $p !== ''));
            $entries[] = ['time' => $m[1], 'endpoint' => trim($m[2]), 'jobs' => $jobs];
        }
        // Newest stamp first; the explicit file-position tie-break keeps
        // equal-stamp rows in the order they were written (the tuple
        // compare also keeps the ordering independent of engine-level
        // sort-stability guarantees).
        $ranked = [];
        $pos = 0;
        foreach ($entries as $entry) {
            $ranked[] = [$entry['time'], $pos++, $entry];
        }
        usort($ranked, static function (array $a, array $b): int {
            return [$b[0], $a[1]] <=> [$a[0], $b[1]];
        });
        return array_map(static fn(array $row): array => $row[2], $ranked);
    } catch (Throwable $e) {
        return [];
    }
}

/** Truncates at $max characters, UTF-8-safe where an extension provides it,
 * byte-fallback otherwise - the tb_char_length() discipline. */
function tb_activity_truncate(string $value, int $max): string {
    if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $max, 'UTF-8');
    }
    if (function_exists('iconv_substr')) {
        $cut = iconv_substr($value, 0, $max, 'UTF-8');
        return $cut === false ? substr($value, 0, $max) : $cut;
    }
    return substr($value, 0, $max);
}

/**
 * The POST payload an activity row stores (#185): the request's own fields
 * with the secret ones stripped, JSON-encoded and capped. Anything whose name
 * smells like a credential (password, csrf, token, secret - case-insensitive)
 * never reaches the log, so a sign-in or a password change leaves nothing
 * sensitive behind; a payload of only secret fields stores null instead of an
 * empty shell.
 */
function tb_activity_redact_post(): ?string {
    if ($_POST === []) return null;
    $clean = tb_activity_flatten_post($_POST, '', 0);
    if ($clean === []) return null;
    $json = json_encode($clean);
    if ($json === false) return null;
    return tb_activity_truncate($json, 2000);
}

/** The deepest nesting tb_activity_flatten_post() walks (#185): a form posts a
 * handful of levels at most, so anything past this is pathological input - the
 * flattener stops and records one honest marker instead of recursing on. */
const TB_ACTIVITY_FLATTEN_MAX_DEPTH = 10;

/**
 * Flattens a POST payload one dotted path per leaf (#185): levels[minutes][]
 * stores as "levels.minutes.0", levels[filled][2] as "levels.filled.2", so a
 * nested form field renders as readable key: value rows instead of the
 * PHP "Array" string cast. The redaction runs on the composed path at every
 * depth, so a password buried two levels deep is stripped exactly like a
 * top-level one - deeper secrets must not hide from the log. Arrays are only
 * ever recursed into, never cast to a string: the first shipped version
 * flattened one array level with strval() and every nested-array form (the
 * activity settings' levels[minutes][] among them) spammed "Array to string
 * conversion" warnings into the response BEFORE the redirect header - the
 * post/redirect/get chain broke with a 200 + "headers already sent" and the
 * stored payload carried literal "Array" strings (the 7-suite regression the
 * task round 1 released with). Values are truncated per leaf, the whole
 * result is capped by tb_activity_redact_post()'s 2000.
 */
function tb_activity_flatten_post(array $values, string $prefix, int $depth): array {
    $clean = [];
    foreach ($values as $key => $value) {
        $path = $prefix === '' ? (string)$key : $prefix . '.' . $key;
        if (preg_match('/pass|csrf|token|secret/i', $path)) continue;
        if (is_array($value)) {
            if ($depth + 1 > TB_ACTIVITY_FLATTEN_MAX_DEPTH) {
                $clean[$path] = tb_activity_truncate('[deeper nesting omitted]', 500);
                continue;
            }
            $clean += tb_activity_flatten_post($value, $path, $depth + 1);
            continue;
        }
        $clean[$path] = tb_activity_truncate((string)$value, 500);
    }
    return $clean;
}

// ---- Activity URL exclude list (#235, scope #3) ------------------------------
// The activities table is an audit convenience, not a firehose: a board with
// an open tab writes one activities row per poller tick (?page=badges), which
// drowns the pages the user actually visited. The exclude list is a rule set
// managed on the Settings page (an administrator-only feature since #3 - a
// non-admin's Settings page no longer renders the card and the save actions
// are dispatcher-gated): a request whose URL matches a rule is never written,
// so the noise dies at the source and the Activities page stays a page of
// real visits. Every rule carries a scope (#3): 'everyone' (the default, per
// the creator's verdict on the ticket) silences the URL for every user's
// logging, 'me' only for the rule owner's own requests - the reported gap was
// exactly this: the rule the administrator saved silenced their own poll and
// nobody else's. Rules ride the #66 user_preferences discipline (one JSON
// document per user, re-validated on every read), the same storage shape the
// #34 activity periods use (typed rows, parsed from parallel form arrays,
// validated before anything is stored) - one abstraction, two settings.

const TB_ACTIVITY_EXCLUDE_KEY = 'activity_url_excludes';
const TB_ACTIVITY_EXCLUDE_MAX_RULES = 100;
const TB_ACTIVITY_EXCLUDE_MAX_PATTERN = 300;

/**
 * Wraps a raw regex rule in ~ delimiters, escaping literal ~ inside, so a URL
 * pattern can carry its natural / characters without delimiter juggling. The
 * match is an unanchored search: a rule matches when the pattern finds the
 * URL anywhere in it.
 */
function tb_activity_url_exclude_regex_delimited(string $pattern): string {
    return '~' . str_replace('~', '\\~', $pattern) . '~';
}

/**
 * Parses the Settings form's parallel rows (excludes[type][],
 * excludes[pattern][]) into the storage shape. The #34 convention: an unused
 * slot is a row with an empty pattern, dropped here - clearing a row's
 * pattern and saving is one of the ways to delete a rule. The type still
 * matters on a dropped row only for the "unused slot" decision: a pattern
 * with no usable type is a validation error, not a silent exact match.
 */
function tb_activity_url_excludes_from_form(array $rows): array {
    $types = array_map('strval', (array)($rows['type'] ?? []));
    $patterns = array_map('strval', (array)($rows['pattern'] ?? []));
    $scopes = array_map('strval', (array)($rows['scope'] ?? []));
    $count = max(count($types), count($patterns));
    $rules = [];
    for ($i = 0; $i < $count; $i++) {
        $pattern = trim($patterns[$i] ?? '');
        if ($pattern === '') continue;   // the unused-slot convention of #34
        // (#3) The scope rides the same parallel-array convention: a row that
        // posts no scope field (a crafted or legacy-shaped save) falls back
        // to the default - Everyone, per the creator's verdict on the ticket.
        $scope = trim($scopes[$i] ?? '');
        $rules[] = ['type' => trim($types[$i] ?? ''), 'pattern' => $pattern, 'scope' => $scope === '' ? 'everyone' : $scope];
    }
    return $rules;
}

/**
 * The exclude list validator: null is valid, a string is the error message
 * the action throws. Every rule needs a type of exact or regex, a non-empty
 * pattern within the length cap, and for a regex rule a pattern that PCRE can
 * actually compile - a rejected-at-save regex can never fail silently at
 * match time.
 */
function tb_activity_url_excludes_validation_error(array $rules): ?string {
    if (count($rules) > TB_ACTIVITY_EXCLUDE_MAX_RULES) {
        return 'The exclude list is limited to ' . TB_ACTIVITY_EXCLUDE_MAX_RULES . ' rules.';
    }
    foreach ($rules as $rule) {
        $type = (string)($rule['type'] ?? '');
        $pattern = (string)($rule['pattern'] ?? '');
        $scope = (string)($rule['scope'] ?? '');
        if ($type !== 'exact' && $type !== 'regex') {
            return 'Every rule needs a type of Exact or Regex.';
        }
        if ($scope !== 'me' && $scope !== 'everyone') {
            return 'Every rule needs a scope of Me or Everyone.';
        }
        if ($pattern === '') {
            return 'A rule pattern cannot be empty.';
        }
        if (mb_strlen($pattern) > TB_ACTIVITY_EXCLUDE_MAX_PATTERN) {
            return 'A rule pattern is limited to ' . TB_ACTIVITY_EXCLUDE_MAX_PATTERN . ' characters.';
        }
        if ($type === 'regex' && @preg_match(tb_activity_url_exclude_regex_delimited($pattern), '') === false) {
            return 'The regex rule "' . $pattern . '" is not a valid regular expression.';
        }
    }
    return null;
}

/**
 * The user's exclude rules, re-validated on every read (the #66 discipline):
 * a missing, stale or crafted stored value falls back to an empty list
 * instead of breaking the logging path this runs on for every request.
 */
function tb_activity_url_excludes(PDO $pdo, int $userId): array {
    $raw = tb_user_pref_get($pdo, $userId, TB_ACTIVITY_EXCLUDE_KEY, '');
    if ($raw === '') return [];
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) return [];
    $rules = [];
    foreach ($decoded as $row) {
        if (!is_array($row)) continue;
        $type = $row['type'] ?? '';
        $pattern = $row['pattern'] ?? '';
        if (($type === 'exact' || $type === 'regex') && is_string($pattern) && $pattern !== '') {
            // (#3) The scope normalises to the default on every read: a stored
            // 'me' or 'everyone' is kept, anything else (a pre-#3 row saved
            // without a scope, or a crafted value) reads as Everyone - so the
            // rules an administrator saved before scopes existed keep working
            // and now reach the whole board, which is the reported gap.
            $rules[] = ['type' => $type, 'pattern' => $pattern, 'scope' => (($row['scope'] ?? '') === 'me') ? 'me' : 'everyone'];
        }
    }
    return $rules;
}

/**
 * The rules that actually govern one user's activity logging (#3): the
 * user's own rules (every scope - their own rows always govern their own
 * log, a 'me' rule is theirs and an 'everyone' rule includes them) plus the
 * Everyone-scoped rules of every OTHER administrator. The scan joins the
 * users table on role='admin': only administrators can store rules since #3
 * (the Settings card and both save actions are admin-gated), so even a
 * crafted non-admin row can never silence the board, and a rule saved
 * without a scope (the pre-#3 shape) reads as Everyone per the default.
 * One indexed user_preferences read joined on users on the same request
 * that already pays an INSERT - the cost the #235 write-time filter chose.
 */
function tb_activity_url_excludes_for(PDO $pdo, int $userId): array {
    $rules = tb_activity_url_excludes($pdo, $userId);
    $st = $pdo->prepare("SELECT p.pref_value FROM user_preferences p JOIN users u ON u.id = p.user_id WHERE p.pref_key = ? AND u.role = 'admin' AND p.user_id <> ?");
    $st->execute([TB_ACTIVITY_EXCLUDE_KEY, $userId]);
    foreach ((array)$st->fetchAll(PDO::FETCH_COLUMN) as $raw) {
        $decoded = json_decode((string)$raw, true);
        if (!is_array($decoded)) continue;
        foreach ($decoded as $row) {
            if (!is_array($row)) continue;
            $type = $row['type'] ?? '';
            $pattern = $row['pattern'] ?? '';
            $scope = $row['scope'] ?? '';
            if (($type === 'exact' || $type === 'regex') && is_string($pattern) && $pattern !== '' && ($scope === 'everyone' || $scope === '')) {
                $rules[] = ['type' => $type, 'pattern' => $pattern, 'scope' => 'everyone'];
            }
        }
    }
    return $rules;
}

/**
 * Stores the user's exclude rules as one JSON document. Always a JSON string
 * (an empty list stores '[]'), so a deliberately cleared list persists and is
 * not mistaken for "never configured".
 */
function tb_save_activity_url_excludes(PDO $pdo, int $userId, array $rules): void {
    tb_user_pref_set($pdo, $userId, TB_ACTIVITY_EXCLUDE_KEY, json_encode($rules, JSON_UNESCAPED_SLASHES));
}

/**
 * The pure matcher: does a logged URL match any exclude rule? Exact rules
 * compare the stored request URI byte for byte; regex rules run the
 * ~-delimited unanchored search. A regex that fails at match time (a crafted
 * stored row - the UI cannot save one) matches nothing, so a bad pattern can
 * never throw inside the logging path.
 */
function tb_url_is_excluded(string $url, array $rules): bool {
    foreach ($rules as $rule) {
        $type = (string)($rule['type'] ?? '');
        $pattern = (string)($rule['pattern'] ?? '');
        if ($pattern === '') continue;
        if ($type === 'exact') {
            if ($url === $pattern) return true;
        } elseif ($type === 'regex') {
            if (@preg_match(tb_activity_url_exclude_regex_delimited($pattern), $url) === 1) return true;
        }
    }
    return false;
}

/**
 * One row per authenticated request (#185): the user, the method, the request
 * URI (path + query, capped at the column's 500) and the redacted POST
 * payload. Anonymous traffic (the installer, the sign-in page itself, the
 * cron and favicon routes) logs nothing - there is no user to attribute it
 * to. The write must never break the page it observes: a storage failure
 * costs this one row (error_log) and the self-heal recreates a table that is
 * not there yet on the next request.
 */
function tb_log_activity(PDO $pdo): void {
    if (!user()) return;
    // Background polls are not user activity and would cost a write each.
    if (empty($GLOBALS['TB_CONFIG']['log_poll_requests']) && tb_is_poll_request()) return;
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? ''));
    if ($method === '') $method = 'GET';
    $url = (string)($_SERVER['REQUEST_URI'] ?? '');
    if ($url === '' || $url === '/') $url = '?';
    if (strlen($url) > 500) $url = substr($url, 0, 500);
    // (#235, #3) The effective rule set runs before any write: a URL matching
    // a rule is never stored, so the poller tick (?page=badges and friends)
    // stops flooding the log instead of being hidden after the fact - and
    // since #3 the set is board-wide by default: the user's own rules plus
    // every other administrator's Everyone-scoped rules, so one admin's rule
    // silences the noise for the whole board, not only for themselves.
    if (tb_url_is_excluded($url, tb_activity_url_excludes_for($pdo, (int)user()['id']))) return;
    try {
        $st = $pdo->prepare('INSERT INTO activities(user_id,method,url,posted,created_at) VALUES(?,?,?,?,?)');
        $st->execute([user()['id'], $method, $url, tb_activity_redact_post(), time()]);
        // The write happens on EVERY request: an unbuffered SQLite statement
        // left open would hold the database lock and kill the next request's
        // write with "database is locked" - close it immediately.
        $st->closeCursor();
    } catch (Throwable $e) {
        error_log('Task board: activity log write failed: ' . $e->getMessage());
    }
}

/**
 * The cron side of the retention (#185): deletes the rows older than the
 * configured number of days and returns how many went. The forever setting
 * deletes nothing.
 */
function tb_purge_old_activities(PDO $pdo): int {
    $days = tb_activity_retention_days($pdo);
    if ($days === null) return 0;
    $st = $pdo->prepare('DELETE FROM activities WHERE created_at < ?');
    $st->execute([time() - $days * 86400]);
    $count = $st->rowCount();
    $st->closeCursor();
    return $count;
}

/**
 * The indicator a request renders for signed-out users (#106): an explicit
 * argument wins, else the request-wide configuration index.php loaded from
 * app_settings, else the built-in grey empty circle. null means the feature
 * is switched off (the stored disable marker) and signed-out users keep
 * their plain activity dot.
 */
function tb_logged_out_indicator_current(?array $indicator = null): ?array {
    if ($indicator !== null) return $indicator;
    if (!array_key_exists('TB_LOGGED_OUT_INDICATOR', $GLOBALS)) return tb_logged_out_indicator_default();
    $global = $GLOBALS['TB_LOGGED_OUT_INDICATOR'];
    if ($global === null) return null;   // the stored disable marker
    return is_array($global) ? $global : tb_logged_out_indicator_default();
}

/**
 * Renders the configured logged-out indicator (#106): a coloured disc, the
 * grey empty circle ○, or an administrator-chosen character glyph - the same
 * markup dialects as the period dots, with a title naming the state so the
 * colour is never the only carrier of the meaning. Returns '' when the
 * feature is disabled, so callers fall back to the plain activity dot.
 */
function tb_logged_out_dot(?array $indicator = null): string {
    $configured = $indicator ?? tb_logged_out_indicator_current();
    if ($configured === null) return '';
    $title = 'Signed out';
    if (($configured['character'] ?? null) !== null && ($configured['color'] ?? null) === null) {
        return '<span class="tb-activity-char" title="' . h($title) . '">' . h((string)$configured['character']) . '</span>';
    }
    $color = (string)($configured['color'] ?? 'grey');
    // The filled toggle (#112): the stored key wins, the pre-#112 default
    // (every colour solid, grey hollow) applies to legacy rows.
    if (tb_activity_style_filled($configured)) {
        return '<span class="tb-activity-dot tb-activity-' . $color . '" title="' . h($title) . '"></span>';
    }
    if ($color === 'grey') {
        return '<span class="tb-activity-empty" title="' . h($title) . '">&#9675;</span>';
    }
    return '<span class="tb-activity-empty tb-activity-' . $color . '" title="' . h($title) . '">&#9675;</span>';
}

/**
 * THE standard way to render a user name anywhere on the board (#30): the
 * activity dot followed by the escaped display name. Deleted users (a LEFT
 * JOIN miss or an empty name) render as "Deleted user" without a dot — there
 * is no account left whose activity could be measured. $user is any row or
 * array that carries display_name and (optionally) last_seen_at.
 *
 * A user who explicitly signed out (#106) shows the configured logged-out
 * indicator instead of the activity periods - never both. The flag rides the
 * same row as last_seen_at (the logged_out column, set by the sign-out and
 * cleared by the next sign-in); rows that predate the column or synthetic
 * arrays without it keep the plain activity rendering, so no caller has to
 * know about the feature.
 */
function tb_user_with_activity(?array $user, ?int $now = null): string {
    if ($user === null || !isset($user['display_name']) || $user['display_name'] === null || $user['display_name'] === '') {
        return h('Deleted user');
    }
    $dot = ((int)($user['logged_out'] ?? 0) === 1) ? tb_logged_out_dot() : '';
    if ($dot === '') {
        $dot = tb_activity_dot($user['last_seen_at'] ?? null, $now);
    }
    // The name sits in a no-wrap block with its activity dot (#63): a display
    // name rendered anywhere on the board stays on one line, never broken
    // across lines by the surrounding layout.
    return '<span class="text-nowrap">' . $dot . h($user['display_name']) . '</span>';
}

/**
 * Idempotent schema self-heal (#18 scheduler, #12 archive, #24 projects).
 * Fresh installs get everything from schema.sql; this check upgrades existing
 * databases in place on the first request after a deployment, so shipping an
 * update never requires manual SQL. It runs a handful of cheap catalog reads
 * per request (SHOW COLUMNS / PRAGMA table_info / sqlite_master) and only
 * writes to the database when a schema part is actually missing.
 *
 * The projects part (#24) exists because a deployment that lands without the
 * documented upgrade SQL used to fatal on every list page with "table
 * projects doesn't exist" (the task pages query the projects schema
 * unconditionally). With this in place the first request recreates the
 * missing tables and column instead.
 */
/**
 * The datetime columns that #108 turned into epoch seconds: table => column
 * => whether NULL is legal (a stamp that was never set). Fresh installs get
 * BIGINT columns from schema.sql; existing boards are converted in place by
 * tb_migrate_schema() below.
 */
function tb_epoch_columns(): array {
    return [
        'users' => ['created_at' => false, 'last_seen_at' => true],
        'projects' => ['created_at' => false, 'updated_at' => false],
        'tasks' => ['created_at' => false, 'updated_at' => false, 'archived_at' => true],
        'comments' => ['created_at' => false],
        'attachments' => ['created_at' => false],
        'task_history' => ['created_at' => false],
        'templates' => ['created_at' => false, 'updated_at' => false],
        'saved_searches' => ['created_at' => false, 'updated_at' => false],
        'documents' => ['created_at' => false, 'updated_at' => false],
        'document_comments' => ['created_at' => false],
        'document_attachments' => ['created_at' => false],
        'messages' => ['created_at' => false],
        'message_attachments' => ['created_at' => false],
        'migrations' => ['applied_at' => false],
        'notifications' => ['created_at' => false],
    ];
}

/**
 * Whether the named table exists in the running database (#172): one shared
 * dialect-branched catalog read for every self-heal check. MySQL refuses
 * SHOW COLUMNS on a missing table (SQLSTATE 42S02), while SQLite's PRAGMA
 * table_info answers an empty result set - so a table that is MISSING is
 * exactly the state tb_migrate_schema() exists to fix, and every caller must
 * ask this helper instead of catalog-reading the table directly.
 */
function tb_table_exists(PDO $pdo, string $table): bool {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        return (bool)$pdo->query("SHOW TABLES LIKE '" . $table . "'")->fetchColumn();
    }
    $statement = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");
    $statement->execute([$table]);
    $found = (bool)$statement->fetchColumn();
    $statement->closeCursor();
    return $found;
}

/**
 * The one-time datetime -> epoch conversion (#108) for a board that predates
 * it: the columns still hold string datetimes written by the database clock
 * (NOW()/CURRENT_TIMESTAMP under the server's timezone, UTC under SQLite).
 * MySQL converts with UNIX_TIMESTAMP(), which parses each string in the
 * session timezone - on the same server that wrote them this is exactly the
 * clock the strings live in, so the conversion needs no configuration. A host
 * whose database timezone CHANGED after the rows were written sets the
 * optional legacy_db_timezone config offset ('+02:00' form) to re-interpret
 * the strings through CONVERT_TZ instead. SQLite strings are always UTC
 * (datetime('now')), so strftime('%s') converts them; the values update in
 * place and the text affinity keeps storing the integers as digit strings,
 * which compare and sort identically to integers at epoch lengths.
 */
function tb_migrate_epoch_columns(PDO $pdo): void {
    $isMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $legacyOffset = $GLOBALS['TB_CONFIG']['legacy_db_timezone'] ?? null;
    foreach (tb_epoch_columns() as $table => $columns) {
        // A table this list names may legitimately not exist yet (a board the
        // self-heal is about to repair) - on MySQL SHOW COLUMNS would throw
        // 42S02 and, through the boot's catch-all, kill the whole self-heal
        // before any recreation ran (#172). Skip it: the table-specific
        // CREATE TABLE sections below bring it back first.
        if (!tb_table_exists($pdo, $table)) continue;
        $info = $isMysql
            ? array_column($pdo->query('SHOW COLUMNS FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC), 'Type', 'Field')
            : array_column($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC), 'type', 'name');
        foreach ($columns as $column => $nullable) {
            if (!array_key_exists($column, $info)) continue;   // the table or column predates the feature; the column adds handle it
            $type = strtolower((string)$info[$column]);
            if (str_contains($type, 'int')) continue;   // already epoch (fresh install or converted earlier)
            if ($isMysql) {
                $expr = is_string($legacyOffset) && preg_match('/^[+-]\d{2}:\d{2}$/', $legacyOffset)
                    ? 'UNIX_TIMESTAMP(CONVERT_TZ(' . $column . ', \'' . $legacyOffset . '\', \'+00:00\'))'
                    : 'UNIX_TIMESTAMP(' . $column . ')';
                $pdo->exec('UPDATE ' . $table . ' SET ' . $column . ' = ' . $expr);
                $pdo->exec('ALTER TABLE ' . $table . ' MODIFY ' . $column . ' BIGINT' . ($nullable ? ' NULL DEFAULT NULL' : ' NOT NULL DEFAULT 0'));
            } else {
                $pdo->exec('UPDATE ' . $table . ' SET ' . $column . " = strftime('%s', " . $column . ') WHERE ' . $column . " IS NOT NULL AND TRIM(CAST(" . $column . " AS TEXT)) <> '' AND CAST(" . $column . " AS TEXT) GLOB '*[^0-9]*'");
            }
        }
    }
}

/** app_settings key holding the fingerprint of the code that last healed the schema. */
const TB_SCHEMA_STAMP_KEY = 'schema_stamp';

/**
 * Runs the schema self-heal only when it can have something to do: on the first
 * request after this file changed (an update or manual upload) or when no stamp
 * is stored (fresh or restored database). Every other request costs one SELECT
 * instead of the whole series of catalog reads. A heal that throws stores no
 * stamp, so the next request retries. To force a run by hand, delete the
 * app_settings row named 'schema_stamp'.
 */
function tb_ensure_schema(PDO $pdo, array $config): void {
    $always = !empty($config['schema_check_every_request']);
    $stamp = (string)md5_file(__FILE__);
    if (!$always) {
        try {
            $s = $pdo->prepare('SELECT value FROM app_settings WHERE name=?');
            $s->execute([TB_SCHEMA_STAMP_KEY]);
            $stored = $s->fetchColumn();
            $s->closeCursor();
            if ($stored === $stamp) return;
        } catch (Throwable $e) {
            // No app_settings table yet: the self-heal below creates it.
        }
    }
    ensure_users_theme_column($pdo);
    tb_migrate_schema($pdo);
    if ($always) return;
    $sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? 'INSERT INTO app_settings(name,value) VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)'
        : 'INSERT OR REPLACE INTO app_settings(name,value) VALUES(?,?)';
    $pdo->prepare($sql)->execute([TB_SCHEMA_STAMP_KEY, $stamp]);
}

/** Milliseconds between two live-update polls (config poll_seconds, default 60,
 * minimum 5); 0 means live updates are switched off. */
function tb_poll_ms(): int {
    $seconds = (int)($GLOBALS['TB_CONFIG']['poll_seconds'] ?? 60);
    return $seconds <= 0 ? 0 : max(5, $seconds) * 1000;
}

/** Milliseconds without user input after which a visible tab stops polling
 * (config poll_idle_minutes, default 5; 0 never stops). */
function tb_poll_idle_ms(): int {
    return max(0, (int)($GLOBALS['TB_CONFIG']['poll_idle_minutes'] ?? 5)) * 60000;
}

/** Is this request one of the background polls rather than something the user did? */
function tb_is_poll_request(): bool {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') return false;
    return isset($_SERVER['HTTP_X_TB_LIST_REFRESH'])
        || in_array($_GET['page'] ?? '', ['badges', 'messages_live'], true);
}

/** The connector user (config connector_user_id, #59 v4 §12): every action
 * the connector layer performs on the board - the ticket an inbound message
 * opens, the follow-up comments, the admin commands (#67) - runs as this
 * account, so the history and the notifications land on one identity the
 * board can tell apart from human users. 0 means the connector is not
 * configured yet; every consumer treats that as "the layer is switched off". */
function tb_connector_user_id(): int {
    return (int)($GLOBALS['TB_CONFIG']['connector_user_id'] ?? 0);
}

/** The connector poll token (config connector_poll_token, #59 v4 §12): the
 * shared secret the token-protected poll endpoint (#69) requires, so an
 * external cron can drive the messenger polling without a board session.
 * An empty value means the endpoint refuses every request. */
function tb_connector_poll_token(): string {
    return (string)($GLOBALS['TB_CONFIG']['connector_poll_token'] ?? '');
}

/** The cron token (config cron_token, #188): the shared secret the
 * state-changing cron endpoint (?page=cronjob) requires from its external
 * trigger, the same contract the poll endpoint has shipped since #69. An
 * empty value means the endpoint refuses every request - the deployment
 * fills the secret in when the cron is set up (config.example.php carries
 * the note, the README's cron section the URL shape). */
function tb_cron_token(): string {
    return (string)($GLOBALS['TB_CONFIG']['cron_token'] ?? '');
}

// ---- Cron token card (#203) ---------------------------------------------------------------
// The Cron token card (Settings page since #211): the token no longer needs a
// config.php deploy. The card saves an override into app_settings (the
// same storage the retention settings ride), the endpoint reads the
// EFFECTIVE token, and the card shows the copyable cron URL - the #203
// report's fix for a hosting cron that lost its secret to the #188
// protection.

/** app_settings key (#203) under which the Cron token card stores the
 * UI-set override; the name matches the config.php key it overrides. */
const TB_CRON_TOKEN_SETTINGS_KEY = 'cron_token';

/**
 * The cron token IN EFFECT (#203): a non-empty app_settings override saved
 * from the card governs the endpoint and config.php's cron_token waits
 * underneath; no stored row (never saved, or explicitly cleared by saving
 * an empty value) falls back to the config.php value, so a deployment that
 * set the secret by deploy keeps working unchanged. Both empty - no stored
 * row and an empty config token - answers an empty string, the endpoint-off
 * state (the #188 contract: an empty effective token refuses every call).
 * The same three-shape read the retention settings carry (a missing
 * settings table answers the config fallback, never an error).
 */
function tb_cron_token_effective(PDO $pdo): string {
    try {
        $s = $pdo->prepare('SELECT value FROM app_settings WHERE name=?');
        $s->execute([TB_CRON_TOKEN_SETTINGS_KEY]);
        $raw = $s->fetchColumn();
        // pdo_sqlite runs unbuffered: a statement left open holds the read
        // lock and the next request's write dies with "database is locked".
        // Close it before anything else runs (the suite's own discipline).
        $s->closeCursor();
    } catch (Throwable $e) {
        return trim(tb_cron_token());   // the settings table is not there yet: config.php governs
    }
    if ($raw === false) return trim(tb_cron_token());   // never saved from the UI: config.php governs
    $raw = trim((string)$raw);
    if ($raw === '') return trim(tb_cron_token());      // explicitly cleared: config.php governs again
    return $raw;
}

/** Where the effective cron token comes from (#203): 'ui' when an
 * app_settings override governs, 'config' when config.php's cron_token is
 * the effective secret, 'none' when the endpoint is off (both empty). The
 * card's state line reads this - the masked state naming the source
 * without ever rendering the secret itself. */
function tb_cron_token_source(PDO $pdo): string {
    try {
        $s = $pdo->prepare('SELECT value FROM app_settings WHERE name=?');
        $s->execute([TB_CRON_TOKEN_SETTINGS_KEY]);
        $raw = $s->fetchColumn();
        $s->closeCursor();
    } catch (Throwable $e) {
        $raw = false;
    }
    if ($raw !== false && trim((string)$raw) !== '') return 'ui';
    return trim(tb_cron_token()) === '' ? 'none' : 'config';
}

/** Stores the Cron token card's save (#203): a non-empty token upserts the
 * app_settings override (a UI save wins over config.php), an empty value
 * removes the stored row so config.php governs again. */
function tb_save_cron_token(PDO $pdo, string $token): void {
    $token = trim($token);
    if ($token === '') {
        $st = $pdo->prepare('DELETE FROM app_settings WHERE name=?');
        $st->execute([TB_CRON_TOKEN_SETTINGS_KEY]);
        $st->closeCursor();
        return;
    }
    $isMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $st = $isMysql
        ? $pdo->prepare('INSERT INTO app_settings(name,value) VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)')
        : $pdo->prepare('INSERT OR REPLACE INTO app_settings(name,value) VALUES(?,?)');
    $st->execute([TB_CRON_TOKEN_SETTINGS_KEY, $token]);
    $st->closeCursor();
}

/** app_settings key of the usage settings saved on the Settings page. */
const TB_USAGE_SETTINGS_KEY = 'usage_settings';

/** The usage settings in effect for a config array, defaults filled in. */
function tb_usage_settings(array $config): array {
    return [
        'poll_seconds' => (int)($config['poll_seconds'] ?? 60),
        'poll_idle_minutes' => (int)($config['poll_idle_minutes'] ?? 5),
        'log_poll_requests' => !empty($config['log_poll_requests']),
    ];
}

/** Lays the saved usage settings over config.php. Without a saved row, or when
 * it cannot be read, the config.php values and the defaults stay in effect. */
function tb_apply_usage_settings(PDO $pdo, array $config): array {
    try {
        $s = $pdo->prepare('SELECT value FROM app_settings WHERE name=?');
        $s->execute([TB_USAGE_SETTINGS_KEY]);
        $saved = json_decode((string)$s->fetchColumn(), true);
        $s->closeCursor();
    } catch (Throwable $e) {
        return $config;
    }
    return is_array($saved) ? array_merge($config, array_intersect_key($saved, tb_usage_settings([]))) : $config;
}

/** Validates the posted usage settings form; throws on a value out of range. */
function tb_usage_settings_from_form(array $post): array {
    $number = function (string $key) use ($post): int {
        $value = trim((string)($post[$key] ?? ''));
        if (!preg_match('/^\d{1,4}$/', $value)) throw new RuntimeException('Enter whole numbers for the usage settings.');
        return (int)$value;
    };
    $seconds = $number('poll_seconds');
    $idle = $number('poll_idle_minutes');
    if ($seconds !== 0 && ($seconds < 5 || $seconds > 3600)) throw new RuntimeException('The update interval is 0 (off) or 5 to 3600 seconds.');
    if ($idle > 1440) throw new RuntimeException('The idle pause is 0 (never) to 1440 minutes.');
    return ['poll_seconds' => $seconds, 'poll_idle_minutes' => $idle, 'log_poll_requests' => !empty($post['log_poll_requests'])];
}

function tb_save_usage_settings(PDO $pdo, array $settings): void {
    $sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? 'INSERT INTO app_settings(name,value) VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)'
        : 'INSERT OR REPLACE INTO app_settings(name,value) VALUES(?,?)';
    $pdo->prepare($sql)->execute([TB_USAGE_SETTINGS_KEY, json_encode($settings)]);
}

function tb_migrate_schema(PDO $pdo): void {
    // The epoch conversion (#108) runs before the column adds: it re-types the
    // datetime columns of a pre-#108 board and converts every stored value, so
    // the rest of the request (and every following one) sees pure integers.
    tb_migrate_epoch_columns($pdo);
    $isMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';

    // Workflow names unique per department (#269): the global UNIQUE on
    // workflows.name refused a second workflow whose name another department
    // already used - the reported bug (a brand-new empty department could not
    // even get its first workflow when the name was taken anywhere on the
    // board). The name is scoped now: dept_scope carries
    // COALESCE(department_id, 0) - department 0 is the department-less
    // group, which keeps its old unique-by-name behaviour - and the composite
    // UNIQUE backs save_workflow's friendly error the same way the old
    // global index did. Fresh installs get the column and the constraint
    // from schema.sql; existing boards upgrade here. Existing data can never
    // violate the new rule (it obeys the stricter global one), so the
    // backfill is safe; from this request on save_workflow maintains the
    // column on every insert and update.
    if (tb_table_exists($pdo, 'workflows')) {
        $workflowColumns = $isMysql
            ? array_column($pdo->query('SHOW COLUMNS FROM workflows')->fetchAll(PDO::FETCH_ASSOC), 'Field')
            : array_column($pdo->query('PRAGMA table_info(workflows)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('dept_scope', $workflowColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE workflows ADD COLUMN dept_scope INT UNSIGNED NOT NULL DEFAULT 0 AFTER department_id'
                : 'ALTER TABLE workflows ADD COLUMN dept_scope INTEGER NOT NULL DEFAULT 0');
            $pdo->exec('UPDATE workflows SET dept_scope = COALESCE(department_id, 0)');
        }
        if ($isMysql) {
            // MySQL carries the composite UNIQUE as a named index; a board
            // upgraded here adds it once, and the old global unique index the
            // inline `name VARCHAR(120) NOT NULL UNIQUE` created (index
            // "name") goes away - it is what refused cross-department names.
            // SHOW INDEX does not filter on MariaDB, so the rows are scanned
            // in PHP.
            $indexRows = $pdo->query('SHOW INDEX FROM workflows')->fetchAll(PDO::FETCH_ASSOC);
            $hasScopeIndex = false;
            $hasGlobalNameIndex = false;
            foreach ($indexRows as $indexRow) {
                $keyName = (string)($indexRow['Key_name'] ?? '');
                if ($keyName === 'tb_workflow_scope_name') $hasScopeIndex = true;
                if ($keyName === 'name' && (int)($indexRow['Non_unique'] ?? 1) === 0) $hasGlobalNameIndex = true;
            }
            if (!$hasScopeIndex) {
                $pdo->exec('ALTER TABLE workflows ADD UNIQUE INDEX tb_workflow_scope_name (dept_scope, name)');
            }
            if ($hasGlobalNameIndex) {
                $pdo->exec('ALTER TABLE workflows DROP INDEX name');
            }
        }
        // SQLite (the test harness) builds fresh from schema.sql, where the
        // composite table constraint exists and no global name index ever
        // was; a legacy SQLite board keeps its un-droppable autoindex - the
        // per-scope check in save_workflow answers before it, so only that
        // board's cross-scope inserts stay stricter than the app promises.
    }

    // Blocked account (#15): users.blocked + users.sess_epoch self-heal the
    // same way - fresh installs get them from schema.sql, existing boards
    // gain them here on the first request. Both default to the unblocked
    // state, so the backfill cannot lock anybody out.
    if (tb_table_exists($pdo, 'users')) {
        $userColumns = $isMysql
            ? array_column($pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_ASSOC), 'Field')
            : array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('blocked', $userColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE users ADD COLUMN blocked TINYINT(1) NOT NULL DEFAULT 0 AFTER logged_out'
                : "ALTER TABLE users ADD COLUMN blocked INTEGER NOT NULL DEFAULT 0");
        }
        if (!in_array('sess_epoch', $userColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE users ADD COLUMN sess_epoch INT NOT NULL DEFAULT 0 AFTER blocked'
                : "ALTER TABLE users ADD COLUMN sess_epoch INTEGER NOT NULL DEFAULT 0");
        }
        // User hierarchy (#12): users.superior_id self-heals the same way -
        // fresh installs get it from schema.sql, existing boards gain it here
        // on the first request. NULL for everybody: the rollout starts flat
        // and the ORG pickers build the tree from here.
        if (!in_array('superior_id', $userColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE users ADD COLUMN superior_id INT UNSIGNED NULL DEFAULT NULL, ADD CONSTRAINT fk_user_superior FOREIGN KEY (superior_id) REFERENCES users(id) ON DELETE SET NULL'
                : "ALTER TABLE users ADD COLUMN superior_id INTEGER NULL DEFAULT NULL REFERENCES users(id) ON DELETE SET NULL");
        }
        // Manager user role (#188): users.role widens to the three-tier
        // ENUM('admin','manager','user') on MySQL. Dialect-touching DDL, so it
        // travels through this self-heal and not migrations/ (the README rule
        // that keeps migration files dialect-neutral) - SQLite has no enum to
        // widen, the column stores the string whatever it is. Re-runnable: the
        // type check converges on the retry. Existing rows keep their stored
        // value; the board starts with every account exactly where it was.
        if ($isMysql) {
            $tbRoleType = (string)(array_column(
                array_filter($pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_ASSOC), fn(array $c): bool => ($c['Field'] ?? '') === 'role'),
                'Type'
            )[0] ?? '');
            if ($tbRoleType !== '' && str_contains($tbRoleType, 'manager') === false) {
                $pdo->exec("ALTER TABLE users MODIFY role ENUM('admin','manager','user') NOT NULL DEFAULT 'user'");
            }
        }
    }

    $taskColumns = $isMysql
        ? array_column($pdo->query('SHOW COLUMNS FROM tasks')->fetchAll(PDO::FETCH_ASSOC), 'Field')
        : array_column($pdo->query('PRAGMA table_info(tasks)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('schedule_period', $taskColumns, true)) {
        $pdo->exec($isMysql
            ? 'ALTER TABLE tasks ADD COLUMN schedule_period VARCHAR(20) NULL DEFAULT NULL AFTER parent_id'
            : 'ALTER TABLE tasks ADD COLUMN schedule_period TEXT NULL DEFAULT NULL');
    }
    // Complexity estimation (#44): the waterflow chart and the task form read
    // tasks.complexity unconditionally, so a deployment that lands without the
    // upgrade SQL adds the column on the first request. Fresh installs get it
    // from schema.sql.
    if (!in_array('complexity', $taskColumns, true)) {
        $pdo->exec($isMysql
            ? 'ALTER TABLE tasks ADD COLUMN complexity INT UNSIGNED NOT NULL DEFAULT 1 AFTER status_id'
            : 'ALTER TABLE tasks ADD COLUMN complexity INTEGER NOT NULL DEFAULT 1');
    }
    // Priority (#45): the task list's sortable Priority column and the task
    // form read tasks.priority unconditionally, so a deployment that lands
    // without the upgrade SQL adds the column on the first request. Fresh
    // installs get it from schema.sql. Runs after the complexity ALTER so the
    // MySQL "AFTER complexity" placement finds its anchor column even on a
    // table that needed both upgrades in the same request.
    if (!in_array('priority', $taskColumns, true)) {
        $pdo->exec($isMysql
            ? 'ALTER TABLE tasks ADD COLUMN priority INT UNSIGNED NOT NULL DEFAULT 1 AFTER complexity'
            : 'ALTER TABLE tasks ADD COLUMN priority INTEGER NOT NULL DEFAULT 1');
    }
    // Kanban manual order (#154): the drag & drop board writes an explicit
    // per-column position into tasks.kanban_rank (0 = no explicit position
    // yet - those cards keep the pre-#154 board order and sort after the
    // manually placed ones), so a deployment that lands without the upgrade
    // SQL adds the column on the first request. Fresh installs get it from
    // schema.sql. Runs after the priority ALTER so the MySQL "AFTER priority"
    // placement finds its anchor column even on a table that needed both
    // upgrades in the same request.
    if (!in_array('kanban_rank', $taskColumns, true)) {
        $pdo->exec($isMysql
            ? 'ALTER TABLE tasks ADD COLUMN kanban_rank INT UNSIGNED NOT NULL DEFAULT 0 AFTER priority'
            : 'ALTER TABLE tasks ADD COLUMN kanban_rank INTEGER NOT NULL DEFAULT 0');
    }
    // Scheduler targets (#31): must run after the schedule_period ALTER so the
    // MySQL "AFTER schedule_period" placement finds its anchor column even on
    // a table that needed both upgrades in the same request.
    if (!in_array('schedule_status_id', $taskColumns, true)) {
        $pdo->exec($isMysql
            ? 'ALTER TABLE tasks ADD COLUMN schedule_status_id INT UNSIGNED NULL DEFAULT NULL AFTER schedule_period'
            : 'ALTER TABLE tasks ADD COLUMN schedule_status_id INTEGER NULL DEFAULT NULL');
    }
    if (!in_array('schedule_assignees', $taskColumns, true)) {
        $pdo->exec($isMysql
            ? 'ALTER TABLE tasks ADD COLUMN schedule_assignees TEXT NULL DEFAULT NULL AFTER schedule_status_id'
            : 'ALTER TABLE tasks ADD COLUMN schedule_assignees TEXT NULL DEFAULT NULL');
    }
    // Deadline (#281): an optional calendar date per task, flagged red when
    // overdue on every list surface (task list, kanban, waterflow, task
    // page). The date compares chronologically as a string on both dialects,
    // so no epoch work is needed. Runs after the schedule ALTERs so the MySQL
    // "AFTER schedule_assignees" placement finds its anchor column even on a
    // table that needed the earlier upgrades in the same request.
    if (!in_array('deadline', $taskColumns, true)) {
        $pdo->exec($isMysql
            ? 'ALTER TABLE tasks ADD COLUMN deadline DATE NULL DEFAULT NULL AFTER schedule_assignees'
            : 'ALTER TABLE tasks ADD COLUMN deadline DATE NULL DEFAULT NULL');
    }
    // Ticket type (#299): 'development' or 'release_patch' per task, so the
    // release patch tickets are distinguishable at a glance on every surface
    // a task renders on. NULL marks a legacy row created before the field
    // existed - the badge falls back to the 'Release patch - ' title prefix
    // at render time, so no data migration is needed. Runs after the deadline
    // ALTER so the MySQL "AFTER deadline" placement finds its anchor column.
    if (!in_array('ticket_type', $taskColumns, true)) {
        $pdo->exec($isMysql
            ? 'ALTER TABLE tasks ADD COLUMN ticket_type VARCHAR(20) NULL DEFAULT NULL AFTER deadline'
            : 'ALTER TABLE tasks ADD COLUMN ticket_type TEXT NULL DEFAULT NULL');
    }

    // Ticket types catalog (#304): the managed rows - every type belongs to
    // exactly one department since #44, and the task form's Ticket type
    // select offers the picked workflow's department's rows beside the two
    // legacy types. tasks.ticket_type keeps its VARCHAR(20) storage and
    // stores a picked row as the stable 'tt<id>' token - no task-column
    // ALTER, no backfill, legacy rows untouched; a board with an empty
    // catalog behaves exactly as before. Fresh installs get the same table
    // from schema.sql.
    $hasTicketTypes = tb_table_exists($pdo, 'ticket_types');
    if (!$hasTicketTypes) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE ticket_types (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                department_id INT UNSIGNED NULL,
                dept_scope INT UNSIGNED NOT NULL DEFAULT 0,
                name VARCHAR(60) NOT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                created_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT tb_ticket_type_scope_name UNIQUE (dept_scope, name),
                CONSTRAINT fk_ticket_type_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE ticket_types (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                department_id INTEGER NULL,
                dept_scope INTEGER NOT NULL DEFAULT 0,
                name TEXT NOT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT tb_ticket_type_scope_name UNIQUE (dept_scope, name),
                CONSTRAINT fk_ticket_type_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL
            )");
        }
    }

    // Ticket types department re-scope (#44): the #304 catalog was
    // workflow-owned (every row sat under exactly one workflow), which
    // blocked every re-scope across the new pipeline - a ticket moving
    // Development -> Code Review -> ... either refused the save with
    // "Choose a valid ticket type for this workflow." or forced the type
    // down to "No ticket type", and the catalog held no rows outside the
    // deprecated Implementation workflow at all. The catalog is
    // department-scoped now: one catalog per department serves EVERY
    // workflow of that department (the deprecated board and the new
    // pipelines draw from the same rows), and the row moves onto its
    // workflow's department - dept_scope carries COALESCE(department_id, 0)
    // exactly like the workflows table does (#269). Fresh installs get the
    // shape from schema.sql; the #304-shaped boards upgrade here, and every
    // existing department leaves the heal with the five standing types
    // seeded (tb_seed_department_ticket_types). No task data moves:
    // tasks.ticket_type keeps its token, typed tickets keep their type,
    // typeless ones stay typeless (#44 AC5).
    if ($hasTicketTypes && in_array('workflow_id',
        $isMysql
            ? array_column($pdo->query('SHOW COLUMNS FROM ticket_types')->fetchAll(PDO::FETCH_ASSOC), 'Field')
            : array_column($pdo->query('PRAGMA table_info(ticket_types)')->fetchAll(PDO::FETCH_ASSOC), 'name'),
        true)) {
        $ttHasWorkflows = tb_table_exists($pdo, 'workflows');
        if ($isMysql) {
            // MySQL reshapes in place: the two scope columns ride in, the
            // rows take their workflow's department, and the workflow FK
            // plus the (workflow_id, name) UNIQUE make room for the
            // (dept_scope, name) UNIQUE and the department FK. The FK/index
            // names are discovered, not assumed - the heal has to satisfy
            // whatever a real deployment carries.
            $pdo->exec('ALTER TABLE ticket_types ADD COLUMN department_id INT UNSIGNED NULL AFTER workflow_id');
            $pdo->exec('ALTER TABLE ticket_types ADD COLUMN dept_scope INT UNSIGNED NOT NULL DEFAULT 0 AFTER department_id');
            if ($ttHasWorkflows) {
                $pdo->exec('UPDATE ticket_types tt JOIN workflows w ON w.id=tt.workflow_id SET tt.department_id = w.department_id');
            }
            $pdo->exec('UPDATE ticket_types SET dept_scope = COALESCE(department_id, 0)');
            tb_dedup_ticket_type_names($pdo);
            $ttFkRows = $pdo->query("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_NAME='ticket_types' AND REFERENCED_TABLE_NAME='workflows'")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ttFkRows as $ttFkName) $pdo->exec('ALTER TABLE ticket_types DROP FOREIGN KEY ' . (string)$ttFkName);
            $ttIndexRows = $pdo->query('SHOW INDEX FROM ticket_types')->fetchAll(PDO::FETCH_ASSOC);
            $ttScopedIndexDropped = false;
            foreach ($ttIndexRows as $ttIndexRow) {
                if ((string)($ttIndexRow['Key_name'] ?? '') === 'tb_ticket_type_scope_name' && !$ttScopedIndexDropped) {
                    $pdo->exec('ALTER TABLE ticket_types DROP INDEX tb_ticket_type_scope_name');
                    $ttScopedIndexDropped = true;
                }
            }
            $pdo->exec('ALTER TABLE ticket_types DROP COLUMN workflow_id');
            $pdo->exec('ALTER TABLE ticket_types ADD UNIQUE INDEX tb_ticket_type_scope_name (dept_scope, name)');
            $pdo->exec('ALTER TABLE ticket_types ADD CONSTRAINT fk_ticket_type_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL');
        } else {
            // SQLite cannot drop an FK column, so the #304-shaped table is
            // rebuilt: the rows copy over with their workflow's department
            // (or the department-less group when the workflows table is
            // already gone - the WorkflowsTest heal-simulation drops it).
            // The rebuild carries NO scope UNIQUE yet - the (dept_scope,
            // name) collisions the per-workflow rule allowed would abort
            // the copy - so the copy lands free, the table takes the old
            // one's place, the dedup renames the collisions, and the
            // UNIQUE index goes on last.
            $pdo->exec('CREATE TABLE ticket_types_new (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                department_id INTEGER NULL,
                dept_scope INTEGER NOT NULL DEFAULT 0,
                name TEXT NOT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_ticket_type_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL
            )');
            $ttCopy = $pdo->prepare('INSERT INTO ticket_types_new(id,department_id,dept_scope,name,sort_order,created_at) VALUES(?,?,?,?,?,?)');
            $ttRows = $pdo->query('SELECT tt.id, tt.name, tt.sort_order, tt.created_at'
                . ($ttHasWorkflows ? ', w.department_id AS department_id' : ', NULL AS department_id')
                . ' FROM ticket_types tt'
                . ($ttHasWorkflows ? ' LEFT JOIN workflows w ON w.id=tt.workflow_id' : '')
                . ' ORDER BY tt.id')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($ttRows as $ttRow) {
                $ttCopy->execute([
                    (int)$ttRow['id'],
                    $ttRow['department_id'] !== null ? (int)$ttRow['department_id'] : null,
                    (int)($ttRow['department_id'] ?? 0),
                    (string)$ttRow['name'],
                    (int)$ttRow['sort_order'],
                    (int)$ttRow['created_at'],
                ]);
            }
            $pdo->exec('DROP TABLE ticket_types');
            $pdo->exec('ALTER TABLE ticket_types_new RENAME TO ticket_types');
            tb_dedup_ticket_type_names($pdo);
            $pdo->exec('CREATE UNIQUE INDEX tb_ticket_type_scope_name ON ticket_types(dept_scope, name)');
        }
        // The standing catalog: every department the board already carries
        // leaves the heal with the five types seeded (empty departments
        // only - a populated catalog is never stomped).
        foreach (all_departments($pdo) as $ttSeedDept) tb_seed_department_ticket_types($pdo, (int)$ttSeedDept['id']);
    }
    if (!in_array('archived_at', $taskColumns, true)) {
        $pdo->exec($isMysql
            ? 'ALTER TABLE tasks ADD COLUMN archived_at BIGINT NULL DEFAULT NULL AFTER updated_at'
            : 'ALTER TABLE tasks ADD COLUMN archived_at TEXT NULL DEFAULT NULL');
    }

    // Full audit (#54): task_history gains the field/old_value/new_value
    // columns on existing boards, so the change details page can show who
    // changed what from what for every save. Fresh installs get them from
    // schema.sql; the older rows keep NULL and render as event entries.
    $historyColumns = $isMysql
        ? array_column($pdo->query('SHOW COLUMNS FROM task_history')->fetchAll(PDO::FETCH_ASSOC), 'Field')
        : array_column($pdo->query('PRAGMA table_info(task_history)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    foreach (['field' => 'VARCHAR(40) NULL DEFAULT NULL', 'old_value' => 'TEXT NULL DEFAULT NULL', 'new_value' => 'TEXT NULL DEFAULT NULL'] as $auditColumn => $auditSql) {
        if (!in_array($auditColumn, $historyColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE task_history ADD COLUMN ' . $auditColumn . ' ' . $auditSql
                : 'ALTER TABLE task_history ADD COLUMN ' . $auditColumn . ' TEXT NULL DEFAULT NULL');
        }
    }

    $hasProjects = tb_table_exists($pdo, 'projects');
    if (!$hasProjects) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE projects (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(200) NOT NULL,
                description TEXT NULL,
                created_by INT UNSIGNED NOT NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                updated_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_project_creator FOREIGN KEY (created_by) REFERENCES users(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $pdo->exec("CREATE TABLE project_assignees (
                project_id INT UNSIGNED NOT NULL,
                user_id INT UNSIGNED NOT NULL,
                PRIMARY KEY (project_id, user_id),
                FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE projects (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                description TEXT NULL,
                created_by INTEGER NOT NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                updated_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_project_creator FOREIGN KEY (created_by) REFERENCES users(id)
            )");
            $pdo->exec("CREATE TABLE project_assignees (
                project_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                PRIMARY KEY (project_id, user_id),
                FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )");
        }
    }

    // #179: the project status concept is retired - projects no longer carry
    // a status of their own (the tasks inside them keep theirs). Boards still
    // carrying the pre-#179 column heal on the first request: the
    // fk_project_status constraint goes first (MySQL refuses to drop a column
    // an FK references) and the column itself second - the rows keep name,
    // description, creator and stamps. Dialect-touching DDL, so it travels
    // through this self-heal and not migrations/ (see migrations/README.md).
    if ($hasProjects && in_array('status_id',
        $isMysql
            ? array_column($pdo->query('SHOW COLUMNS FROM projects')->fetchAll(PDO::FETCH_ASSOC), 'Field')
            : array_column($pdo->query('PRAGMA table_info(projects)')->fetchAll(PDO::FETCH_ASSOC), 'name'),
        true)) {
        if ($isMysql) {
            // The FK name is discovered, not assumed - the heal has to
            // satisfy whatever a real deployment carries (the same
            // discipline the ticket_types heal above follows).
            $psFkRows = $pdo->query("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_NAME='projects' AND REFERENCED_TABLE_NAME='statuses'")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($psFkRows as $psFkName) $pdo->exec('ALTER TABLE projects DROP FOREIGN KEY ' . (string)$psFkName);
            $pdo->exec('ALTER TABLE projects DROP COLUMN status_id');
        } else {
            // SQLite cannot drop a column its own FK definition references,
            // so the pre-#179-shaped table is rebuilt without status_id: the
            // rows copy over as they are, the swap runs with FKs off and
            // legacy rename semantics so the children's REFERENCES clauses
            // keep pointing at "projects" (the SchemaSelfHealTest fixtures
            // use the same trick).
            $pdo->exec('PRAGMA foreign_keys=OFF');
            // The rebuild mirrors the schema.sql shape (created_by has been
            // nullable since #17 - deleting a user keeps their projects and
            // clears the creator), so rows with a cleared creator copy over.
            $pdo->exec("CREATE TABLE projects_no_status (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                description TEXT NULL,
                created_by INTEGER NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                updated_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_project_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            )");
            $pdo->exec('INSERT INTO projects_no_status(id,name,description,created_by,created_at,updated_at) SELECT id,name,description,created_by,created_at,updated_at FROM projects');
            $pdo->exec('DROP TABLE projects');
            $pdo->exec('PRAGMA legacy_alter_table=ON');
            $pdo->exec('ALTER TABLE projects_no_status RENAME TO projects');
            $pdo->exec('PRAGMA legacy_alter_table=OFF');
            $pdo->exec('PRAGMA foreign_keys=ON');
        }
    }

    if (!in_array('project_id', $taskColumns, true)) {
        if ($isMysql) {
            $pdo->exec('ALTER TABLE tasks ADD COLUMN project_id INT UNSIGNED NULL AFTER schedule_period');
            $pdo->exec('ALTER TABLE tasks ADD CONSTRAINT fk_task_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL');
        } else {
            // SQLite cannot attach a foreign key to an existing column, so the
            // self-healed column is a plain nullable one; fresh installs get the
            // real constraint from schema.sql and deletes keep the tasks intact
            // because the list queries tolerate a missing project reference.
            $pdo->exec('ALTER TABLE tasks ADD COLUMN project_id INTEGER NULL DEFAULT NULL');
        }
    }

    // Know-how → project link (#184): the documents table gains the same
    // nullable project_id the tasks table carries, so a know-how can be
    // assigned to a project (or to none) on boards deployed before #184.
    // Fresh installs get the column and its real foreign key from schema.sql.
    // The catalog read is guarded like the #172 discipline: on MySQL
    // SHOW COLUMNS would throw on a table that is not there yet, and a throw
    // through the boot's catch-all would skip the whole self-heal.
    if (tb_table_exists($pdo, 'documents')) {
        $documentColumns = $isMysql
            ? array_column($pdo->query('SHOW COLUMNS FROM documents')->fetchAll(PDO::FETCH_ASSOC), 'Field')
            : array_column($pdo->query('PRAGMA table_info(documents)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('project_id', $documentColumns, true)) {
            if ($isMysql) {
                $pdo->exec('ALTER TABLE documents ADD COLUMN project_id INT UNSIGNED NULL');
                $pdo->exec('ALTER TABLE documents ADD CONSTRAINT fk_document_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL');
            } else {
                // SQLite cannot attach a foreign key to an existing column, so
                // the self-healed column is a plain nullable one; fresh installs
                // get the real constraint from schema.sql and deleting a project
                // keeps the know-hows because every reader LEFT JOINs the
                // project by id.
                $pdo->exec('ALTER TABLE documents ADD COLUMN project_id INTEGER NULL DEFAULT NULL');
            }
        }
    }

    // Saved searches (#29): the task list page reads the saved_searches table
    // unconditionally, so a deployment that lands without the upgrade SQL
    // recreates the table on the first request instead of fataling.
    $hasSavedSearches = tb_table_exists($pdo, 'saved_searches');
    if (!$hasSavedSearches) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE saved_searches (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                name VARCHAR(200) NOT NULL,
                query TEXT NOT NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                updated_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_saved_search_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE saved_searches (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                query TEXT NOT NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                updated_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_saved_search_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )");
        }
    }

    // Last activity (#30): the admin page reads users.last_seen_at
    // unconditionally, so a deployment that lands without the upgrade SQL
    // adds the column on the first request instead of fataling. Skipped when
    // the users table is missing entirely: a board without a users table is
    // pre-install and gets the full schema.sql (column included) from the
    // install guard.
    $hasUsers = tb_table_exists($pdo, 'users');
    if ($hasUsers) {
        $userColumns = $isMysql
            ? array_column($pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_ASSOC), 'Field')
            : array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('last_seen_at', $userColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE users ADD COLUMN last_seen_at BIGINT NULL DEFAULT NULL AFTER created_at'
                : 'ALTER TABLE users ADD COLUMN last_seen_at TEXT NULL DEFAULT NULL');
        }
        // Logged-out status (#106): the dot renderer reads users.logged_out
        // wherever a name renders with its dot, so a deployment that lands
        // without the upgrade SQL adds the column on the first request.
        // Existing users start at 0 (not signed out): nobody who has not
        // explicitly signed out through the board suddenly shows the
        // logged-out indicator.
        if (!in_array('logged_out', $userColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE users ADD COLUMN logged_out TINYINT(1) NOT NULL DEFAULT 0 AFTER last_seen_at'
                : 'ALTER TABLE users ADD COLUMN logged_out INTEGER NOT NULL DEFAULT 0');
        }
    }

    // Status colours (#42): the statuses page reads/writes statuses.color and
    // the badge renderings select it unconditionally, so a deployment that
    // lands without the upgrade SQL adds the column on the first request.
    // Skipped when the statuses table is missing entirely: a board without a
    // statuses table is pre-install and gets the full schema.sql (column
    // included) from the install guard.
    $hasStatuses = tb_table_exists($pdo, 'statuses');
    if ($hasStatuses) {
        $statusColumns = $isMysql
            ? array_column($pdo->query('SHOW COLUMNS FROM statuses')->fetchAll(PDO::FETCH_ASSOC), 'Field')
            : array_column($pdo->query('PRAGMA table_info(statuses)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('color', $statusColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE statuses ADD COLUMN color VARCHAR(7) NULL DEFAULT NULL AFTER is_done'
                : 'ALTER TABLE statuses ADD COLUMN color TEXT NULL DEFAULT NULL');
        }
        // Status instructions (#218): the status edit page, the create form and
        // the Edit Workflow page's instructions column read/write
        // statuses.instructions, so a deployment that lands without the
        // upgrade SQL adds the column on the first request. Fresh installs
        // get it from schema.sql.
        if (!in_array('instructions', $statusColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE statuses ADD COLUMN instructions TEXT NULL DEFAULT NULL AFTER color'
                : 'ALTER TABLE statuses ADD COLUMN instructions TEXT NULL DEFAULT NULL');
        }
        // Start default (#309): the task create form reads the flagged row, so
        // a deployment that lands without the upgrade SQL adds the column on
        // the first request. Fresh installs get it from schema.sql, whose seed
        // already flags TODO. The backfill is ONE-TIME by construction: it
        // runs only inside this just-added-column branch, so a board where the
        // administrator later unticks every Start default keeps its configured
        // no-explicit-default state and is never re-flagged behind their back.
        // The backfilled pick mirrors scheduler_todo_status_id() (named TODO,
        // else the first non-completion status) - exactly the default the
        // pre-flag resolution produced - so an upgraded board changes nothing
        // visible; from this request on the default is a stored fact.
        if (!in_array('is_default_start', $statusColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE statuses ADD COLUMN is_default_start TINYINT(1) NOT NULL DEFAULT 0 AFTER instructions'
                : 'ALTER TABLE statuses ADD COLUMN is_default_start INTEGER NOT NULL DEFAULT 0');
            if ((int)$pdo->query('SELECT COUNT(*) FROM statuses WHERE is_default_start=1')->fetchColumn() === 0) {
                $tbStartDefaultId = scheduler_todo_status_id($pdo);
                if ($tbStartDefaultId !== null) {
                    $pdo->prepare('UPDATE statuses SET is_default_start=1 WHERE id=?')->execute([$tbStartDefaultId]);
                }
            }
        }
    }

    // Activity status periods (#34): the settings page stores the configured
    // period list in the app_settings table and the board reads it
    // unconditionally on every request, so a deployment that lands without
    // the upgrade SQL recreates the table on the first request. An absent
    // row simply means the built-in periods are in effect.
    $hasAppSettings = tb_table_exists($pdo, 'app_settings');
    if (!$hasAppSettings) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE app_settings (
                name VARCHAR(80) PRIMARY KEY,
                value TEXT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE app_settings (
                name TEXT PRIMARY KEY,
                value TEXT NOT NULL
            )");
        }
    }

    // Know-hows (#53): the documents pages read the three knowledge-base
    // tables unconditionally, so a deployment that lands without the upgrade
    // SQL recreates them on the first request instead of fataling with
    // "table documents doesn't exist" (42S02) on every existing board.
    // Fresh installs get them from schema.sql. The DDL mirrors schema.sql;
    // the SQLite blocks follow the established projects/saved_searches style.
    $hasDocuments = tb_table_exists($pdo, 'documents');
    if (!$hasDocuments) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE documents (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(200) NOT NULL,
                content TEXT NULL,
                created_by INT UNSIGNED NULL,
                project_id INT UNSIGNED NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                updated_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_document_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_document_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $pdo->exec("CREATE TABLE document_comments (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                document_id INT UNSIGNED NOT NULL,
                user_id INT UNSIGNED NULL,
                body TEXT NOT NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $pdo->exec("CREATE TABLE document_attachments (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE documents (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT NOT NULL,
                content TEXT NULL,
                created_by INTEGER NULL,
                project_id INTEGER NULL DEFAULT NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                updated_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_document_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_document_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL
            )");
            $pdo->exec("CREATE TABLE document_comments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                document_id INTEGER NOT NULL,
                user_id INTEGER NULL,
                body TEXT NOT NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            )");
            $pdo->exec("CREATE TABLE document_attachments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                document_id INTEGER NOT NULL,
                user_id INTEGER NULL,
                stored_name TEXT NOT NULL,
                original_name TEXT NOT NULL,
                mime_type TEXT NOT NULL,
                file_size INTEGER NOT NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            )");
        }
    }

    // Message board (#56): the messages page and the navbar's unread badge
    // read the messages table unconditionally, so a deployment that lands
    // without the upgrade SQL recreates it on the first request. Fresh
    // installs get it from schema.sql; the DDL mirrors schema.sql.
    $hasMessages = tb_table_exists($pdo, 'messages');
    if (!$hasMessages) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE messages (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                sender_id INT UNSIGNED NULL,
                recipient_id INT UNSIGNED NULL,
                body TEXT NOT NULL,
                is_read TINYINT UNSIGNED NOT NULL DEFAULT 0,
                created_at BIGINT NOT NULL DEFAULT 0,
                FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE SET NULL,
                FOREIGN KEY (recipient_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                sender_id INTEGER NULL,
                recipient_id INTEGER NULL,
                body TEXT NOT NULL,
                is_read INTEGER NOT NULL DEFAULT 0,
                created_at BIGINT NOT NULL DEFAULT 0,
                FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE SET NULL,
                FOREIGN KEY (recipient_id) REFERENCES users(id) ON DELETE SET NULL
            )");
        }
    }

    // Message attachments (#94): the chat composer can attach one file per
    // message, so a deployment that lands without the upgrade adds the table
    // on the first request instead of fataling the sender. Fresh installs get
    // it from schema.sql. The DDL is dialect-branched here (this table needs
    // an auto-increment id like the task/document attachments, and plain SQL
    // migration files must stay dialect-neutral - see migrations/README.md),
    // which is why it travels through this self-heal and not migrations/.
    // #172 fix: this section runs AFTER the messages section - InnoDB refuses
    // a FOREIGN KEY that references a table that does not exist yet (errno
    // 150), so the child table must be recreated after its parent; SQLite
    // only validates foreign keys at DML time and never noticed the order.
    $hasMessageAttachments = tb_table_exists($pdo, 'message_attachments');
    if (!$hasMessageAttachments) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE message_attachments (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                message_id INT UNSIGNED NOT NULL,
                user_id INT UNSIGNED NULL,
                stored_name VARCHAR(255) NOT NULL,
                original_name VARCHAR(255) NOT NULL,
                mime_type VARCHAR(120) NOT NULL,
                file_size INT UNSIGNED NOT NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_message_attachment_message FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
                CONSTRAINT fk_message_attachment_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE message_attachments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                message_id INTEGER NOT NULL,
                user_id INTEGER NULL,
                stored_name TEXT NOT NULL,
                original_name TEXT NOT NULL,
                mime_type TEXT NOT NULL,
                file_size INTEGER NOT NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_message_attachment_message FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
                CONSTRAINT fk_message_attachment_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            )");
        }
    }

    // Notifications (#58): the navbar badge and the notifications page read
    // the notifications table unconditionally, so a deployment that lands
    // without the upgrade SQL recreates it on the first request - the same
    // self-heal discipline the messages table follows (#56). Fresh installs
    // get it from schema.sql; the DDL mirrors schema.sql.
    $hasNotifications = tb_table_exists($pdo, 'notifications');
    if (!$hasNotifications) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE notifications (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE notifications (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                task_id INTEGER NOT NULL,
                history_id INTEGER NULL,
                event TEXT NOT NULL,
                is_seen INTEGER NOT NULL DEFAULT 0,
                created_at BIGINT NOT NULL DEFAULT 0,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE,
                FOREIGN KEY (history_id) REFERENCES task_history(id) ON DELETE SET NULL
            )");
        }
    }

    // Activity log (#185): every authenticated request writes one row, so a
    // deployment that lands without the upgrade SQL recreates the table on
    // the first request instead of every page error-logging its lost activity.
    // Fresh installs get it from schema.sql; the DDL mirrors it. The user
    // side stays nullable with ON DELETE SET NULL, exactly like schema.sql.
    $hasActivities = tb_table_exists($pdo, 'activities');
    if (!$hasActivities) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE activities (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NULL,
                method VARCHAR(10) NOT NULL,
                url VARCHAR(500) NOT NULL,
                posted TEXT NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_activity_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE activities (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NULL,
                method TEXT NOT NULL,
                url TEXT NOT NULL,
                posted TEXT NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_activity_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            )");
        }
    }

    // Messenger accounts (task #20, connector epic #18): the configuration
    // layer of the messenger abstraction. Fresh installs get the table from
    // schema.sql, boards upgrading in place get it from the dialect-neutral
    // migration file (20261204024500-messenger-accounts.sql) - and this
    // section recreates it on the first request when a deployment lands
    // without either, the same discipline the messages/activities tables
    // follow. The DDL mirrors schema.sql; the routing FKs keep the ON DELETE
    // SET NULL discipline (a deleted department/workflow/status leaves the
    // account row in place, flagged unroutable by the pages).
    $hasMessengerAccounts = tb_table_exists($pdo, 'messenger_accounts');
    if (!$hasMessengerAccounts) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE messenger_accounts (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE messenger_accounts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name VARCHAR(120) NOT NULL UNIQUE,
                adapter TEXT NOT NULL,
                enabled INTEGER NOT NULL DEFAULT 1,
                credentials TEXT NULL,
                department_id INTEGER NULL,
                workflow_id INTEGER NULL,
                start_status_id INTEGER NULL,
                created_by INTEGER NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                updated_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_messenger_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
                CONSTRAINT fk_messenger_workflow FOREIGN KEY (workflow_id) REFERENCES workflows(id) ON DELETE SET NULL,
                CONSTRAINT fk_messenger_status FOREIGN KEY (start_status_id) REFERENCES statuses(id) ON DELETE SET NULL,
                CONSTRAINT fk_messenger_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            )");
        }
    }

    // Connector MVP schema (#59, v4 §12): the origin trio on tasks, the
    // requester flags on comments/attachments, the three account config
    // columns on messenger_accounts, and the three bookkeeping tables
    // (messenger_outbound / messenger_seen / messenger_senders). Fresh
    // installs get everything from schema.sql (which also carries the new
    // columns and tables); boards upgrading in place gain the columns here,
    // the guarded column-add discipline the dept_scope (#269) upgrade uses.
    // The origin FK rides the column add on both dialects - SQLite permits a
    // REFERENCES clause on ADD COLUMN because the default stays NULL - and
    // requires the messenger_accounts table, which the block above guarantees
    // on any board that ran the #20 upgrade. default_ticket_type_id and
    // notify_sender_id stay plain nullable columns on purpose: the ticket-type
    // catalog re-scope (#44) owns their FK story. The three bookkeeping tables
    // recreate on the first request when a deployment lands without either
    // source, the same discipline the messenger_accounts table follows above.
    if (tb_table_exists($pdo, 'tasks')) {
        $tasksColumns = $isMysql
            ? array_column($pdo->query('SHOW COLUMNS FROM tasks')->fetchAll(PDO::FETCH_ASSOC), 'Field')
            : array_column($pdo->query('PRAGMA table_info(tasks)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('origin_account_id', $tasksColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE tasks ADD COLUMN origin_account_id INT UNSIGNED NULL DEFAULT NULL'
                : "ALTER TABLE tasks ADD COLUMN origin_account_id INTEGER NULL DEFAULT NULL REFERENCES messenger_accounts(id) ON DELETE SET NULL");
            if ($isMysql) {
                $pdo->exec('ALTER TABLE tasks ADD CONSTRAINT fk_task_origin_account FOREIGN KEY (origin_account_id) REFERENCES messenger_accounts(id) ON DELETE SET NULL');
            }
        }
        if (!in_array('origin_recipient', $tasksColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE tasks ADD COLUMN origin_recipient VARCHAR(255) NULL DEFAULT NULL'
                : 'ALTER TABLE tasks ADD COLUMN origin_recipient VARCHAR(255) NULL DEFAULT NULL');
        }
        if (!in_array('origin_name', $tasksColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE tasks ADD COLUMN origin_name VARCHAR(255) NULL DEFAULT NULL'
                : 'ALTER TABLE tasks ADD COLUMN origin_name VARCHAR(255) NULL DEFAULT NULL');
        }
    }
    if (tb_table_exists($pdo, 'comments')) {
        $commentsColumns = $isMysql
            ? array_column($pdo->query('SHOW COLUMNS FROM comments')->fetchAll(PDO::FETCH_ASSOC), 'Field')
            : array_column($pdo->query('PRAGMA table_info(comments)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('send_to_requester', $commentsColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE comments ADD COLUMN send_to_requester TINYINT(1) NOT NULL DEFAULT 0'
                : 'ALTER TABLE comments ADD COLUMN send_to_requester INTEGER NOT NULL DEFAULT 0');
        }
        if (!in_array('from_requester', $commentsColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE comments ADD COLUMN from_requester TINYINT(1) NOT NULL DEFAULT 0'
                : 'ALTER TABLE comments ADD COLUMN from_requester INTEGER NOT NULL DEFAULT 0');
        }
        // The outbound pending marker (#25, v4 §8): when the flush carried the
        // comment out - NULL = still pending. Pre-#25 boards gain it here,
        // fresh installs from schema.sql; the pending set of the reply
        // pipeline rides it instead of ledger or prose parsing.
        if (!in_array('sent_to_requester_at', $commentsColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE comments ADD COLUMN sent_to_requester_at BIGINT NULL DEFAULT NULL'
                : 'ALTER TABLE comments ADD COLUMN sent_to_requester_at INTEGER NULL DEFAULT NULL');
        }
    }
    if (tb_table_exists($pdo, 'attachments')) {
        $attachmentsColumns = $isMysql
            ? array_column($pdo->query('SHOW COLUMNS FROM attachments')->fetchAll(PDO::FETCH_ASSOC), 'Field')
            : array_column($pdo->query('PRAGMA table_info(attachments)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('send_to_requester', $attachmentsColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE attachments ADD COLUMN send_to_requester TINYINT(1) NOT NULL DEFAULT 0'
                : 'ALTER TABLE attachments ADD COLUMN send_to_requester INTEGER NOT NULL DEFAULT 0');
        }
        // The outbound pending marker (#25, v4 §8): the attachment twin of
        // the comments marker above - the same flush stamps it on send.
        if (!in_array('sent_to_requester_at', $attachmentsColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE attachments ADD COLUMN sent_to_requester_at BIGINT NULL DEFAULT NULL'
                : 'ALTER TABLE attachments ADD COLUMN sent_to_requester_at INTEGER NULL DEFAULT NULL');
        }
    }
    if (tb_table_exists($pdo, 'messenger_accounts')) {
        $accountColumns = $isMysql
            ? array_column($pdo->query('SHOW COLUMNS FROM messenger_accounts')->fetchAll(PDO::FETCH_ASSOC), 'Field')
            : array_column($pdo->query('PRAGMA table_info(messenger_accounts)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('accept_outsiders', $accountColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE messenger_accounts ADD COLUMN accept_outsiders TINYINT(1) NOT NULL DEFAULT 0'
                : 'ALTER TABLE messenger_accounts ADD COLUMN accept_outsiders INTEGER NOT NULL DEFAULT 0');
        }
        if (!in_array('default_ticket_type_id', $accountColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE messenger_accounts ADD COLUMN default_ticket_type_id INT UNSIGNED NULL DEFAULT NULL'
                : 'ALTER TABLE messenger_accounts ADD COLUMN default_ticket_type_id INTEGER NULL DEFAULT NULL');
        }
        if (!in_array('notify_sender_id', $accountColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE messenger_accounts ADD COLUMN notify_sender_id INT UNSIGNED NULL DEFAULT NULL'
                : 'ALTER TABLE messenger_accounts ADD COLUMN notify_sender_id INTEGER NULL DEFAULT NULL');
        }
        if (!in_array('last_connect_at', $accountColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE messenger_accounts ADD COLUMN last_connect_at BIGINT NULL DEFAULT NULL'
                : 'ALTER TABLE messenger_accounts ADD COLUMN last_connect_at INTEGER NULL DEFAULT NULL');
        }
        if (!in_array('last_connect_ok', $accountColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE messenger_accounts ADD COLUMN last_connect_ok TINYINT(1) NULL DEFAULT NULL'
                : 'ALTER TABLE messenger_accounts ADD COLUMN last_connect_ok INTEGER NULL DEFAULT NULL');
        }
        if (!in_array('last_poll_at', $accountColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE messenger_accounts ADD COLUMN last_poll_at BIGINT NULL DEFAULT NULL'
                : 'ALTER TABLE messenger_accounts ADD COLUMN last_poll_at INTEGER NULL DEFAULT NULL');
        }
    }
    if (!tb_table_exists($pdo, 'messenger_outbound')) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE messenger_outbound (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                account_id INT UNSIGNED NOT NULL,
                external_id VARCHAR(255) NOT NULL,
                task_id INT UNSIGNED NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_outbound_account FOREIGN KEY (account_id) REFERENCES messenger_accounts(id) ON DELETE CASCADE,
                CONSTRAINT fk_outbound_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE messenger_outbound (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                account_id INTEGER NOT NULL,
                external_id TEXT NOT NULL,
                task_id INTEGER NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_outbound_account FOREIGN KEY (account_id) REFERENCES messenger_accounts(id) ON DELETE CASCADE,
                CONSTRAINT fk_outbound_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE
            )");
        }
    }
    if (!tb_table_exists($pdo, 'messenger_seen')) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE messenger_seen (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                account_id INT UNSIGNED NOT NULL,
                external_id VARCHAR(255) NOT NULL,
                task_id INT UNSIGNED NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT uq_messenger_seen_account_external UNIQUE (account_id, external_id),
                CONSTRAINT fk_seen_account FOREIGN KEY (account_id) REFERENCES messenger_accounts(id) ON DELETE CASCADE,
                CONSTRAINT fk_seen_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE messenger_seen (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                account_id INTEGER NOT NULL,
                external_id TEXT NOT NULL,
                task_id INTEGER NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT uq_messenger_seen_account_external UNIQUE (account_id, external_id),
                CONSTRAINT fk_seen_account FOREIGN KEY (account_id) REFERENCES messenger_accounts(id) ON DELETE CASCADE,
                CONSTRAINT fk_seen_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE
            )");
        }
    }
    if (!tb_table_exists($pdo, 'messenger_senders')) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE messenger_senders (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                account_id INT UNSIGNED NOT NULL,
                address VARCHAR(255) NOT NULL,
                user_id INT UNSIGNED NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT uq_messenger_senders_account_address UNIQUE (account_id, address),
                CONSTRAINT fk_senders_account FOREIGN KEY (account_id) REFERENCES messenger_accounts(id) ON DELETE CASCADE,
                CONSTRAINT fk_senders_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE messenger_senders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                account_id INTEGER NOT NULL,
                address TEXT NOT NULL,
                user_id INTEGER NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT uq_messenger_senders_account_address UNIQUE (account_id, address),
                CONSTRAINT fk_senders_account FOREIGN KEY (account_id) REFERENCES messenger_accounts(id) ON DELETE CASCADE,
                CONSTRAINT fk_senders_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            )");
        }
    }

    // Project attachments (#36): the project page's attachments section rides
    // the task attachment contract (#31 replace, #38 delete, #34 feedback).
    // Fresh installs get the table from schema.sql, boards upgrading in place
    // get it from the dialect-neutral migration file
    // (20261204141500-project-attachments.sql) - and this section recreates it
    // on the first request when a deployment lands without either, the same
    // discipline the messenger_accounts table above follows. The DDL mirrors
    // schema.sql; the project FK keeps the ON DELETE CASCADE discipline (the
    // delete paths hard-delete the stored files first), the uploader keeps
    // ON DELETE SET NULL (rendered as "Deleted user").
    $hasProjectAttachments = tb_table_exists($pdo, 'project_attachments');
    if (!$hasProjectAttachments) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE project_attachments (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE project_attachments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                project_id INTEGER NOT NULL,
                user_id INTEGER NULL,
                stored_name VARCHAR(255) NOT NULL,
                original_name VARCHAR(255) NOT NULL,
                mime_type VARCHAR(120) NOT NULL,
                file_size INTEGER NOT NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_project_attachment_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                CONSTRAINT fk_project_attachment_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            )");
        }
    }

    // Version-marked migrations (#59/#68): the migration runner records every
    // applied migrations/<version>-<slug>.sql file in this table, so the
    // board reads the table unconditionally on every request. A deployment
    // that lands without the upgrade SQL recreates it on the first request -
    // the same self-heal discipline the messages/notifications tables follow
    // (#56/#58). Fresh installs get it from schema.sql; the DDL mirrors it.
    $hasMigrations = tb_table_exists($pdo, 'migrations');
    if (!$hasMigrations) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE migrations (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                version VARCHAR(64) NOT NULL UNIQUE,
                applied_at BIGINT NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE migrations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                version TEXT NOT NULL UNIQUE,
                applied_at BIGINT NOT NULL DEFAULT 0
            )");
        }
    }

    // User preferences (#66): the kanban toggle reads/writes this table on
    // every toggle click, so a deployment that lands without the migration
    // file (this host has form) recreates it on the first request - the same
    // self-heal discipline the messages/notifications tables follow
    // (#56/#58). Fresh installs get it from schema.sql; the DDL mirrors it.
    $hasUserPreferences = tb_table_exists($pdo, 'user_preferences');
    if (!$hasUserPreferences) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE user_preferences (
                user_id INT UNSIGNED NOT NULL,
                pref_key VARCHAR(100) NOT NULL,
                pref_value VARCHAR(255) NOT NULL DEFAULT '',
                PRIMARY KEY (user_id, pref_key),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE user_preferences (
                user_id INTEGER NOT NULL,
                pref_key TEXT NOT NULL,
                pref_value TEXT NOT NULL DEFAULT '',
                PRIMARY KEY (user_id, pref_key),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )");
        }
    }

    // User list views (#120): the persistent home of the #113 stored list
    // view selections, so the advanced filter setups and the picked saved
    // searches survive logout/login. The same self-heal discipline as the
    // table above: fresh installs get it from schema.sql, a deployment that
    // lands without the migration file gets it recreated on first request.
    $hasUserListViews = tb_table_exists($pdo, 'user_list_views');
    if (!$hasUserListViews) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE user_list_views (
                user_id INT UNSIGNED NOT NULL,
                page VARCHAR(40) NOT NULL,
                view_query TEXT NOT NULL,
                PRIMARY KEY (user_id, page),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE user_list_views (
                user_id INTEGER NOT NULL,
                page TEXT NOT NULL,
                view_query TEXT NOT NULL,
                PRIMARY KEY (user_id, page),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )");
        }
    }

    // Workflows (#187): the named kanban definitions and their ordered status
    // subsets. A deployment that lands without the migration file recreates
    // both tables on the first request - the PARENT workflows table FIRST
    // (the #172 lesson: InnoDB refuses a foreign key that references a table
    // that does not exist yet, so the child table and the tasks.workflow_id
    // column below must both come after it). Fresh installs get all three
    // from schema.sql.
    $hasWorkflows = tb_table_exists($pdo, 'workflows');
    if (!$hasWorkflows) {
        // The recreate mirrors schema.sql column for column (#248): the
        // sort_order column rides in the CREATE itself, not only in the
        // ALTER branch below - the workflows list reads w.sort_order
        // unconditionally, so a heal that produced the table without it
        // would 500 the list on the very request that was supposed to
        // repair the board.
        if ($isMysql) {
            $pdo->exec("CREATE TABLE workflows (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(120) NOT NULL UNIQUE,
                description TEXT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                created_by INT UNSIGNED NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                updated_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_workflow_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE workflows (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL UNIQUE,
                description TEXT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_by INTEGER NULL,
                created_at INTEGER NOT NULL DEFAULT 0,
                updated_at INTEGER NOT NULL DEFAULT 0,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            )");
        }
    }
    $hasWorkflowStatuses = tb_table_exists($pdo, 'workflow_statuses');
    if (!$hasWorkflowStatuses && tb_table_exists($pdo, 'workflows')) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE workflow_statuses (
                workflow_id INT UNSIGNED NOT NULL,
                status_id INT UNSIGNED NOT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                PRIMARY KEY (workflow_id, status_id),
                FOREIGN KEY (workflow_id) REFERENCES workflows(id) ON DELETE CASCADE,
                FOREIGN KEY (status_id) REFERENCES statuses(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE workflow_statuses (
                workflow_id INTEGER NOT NULL,
                status_id INTEGER NOT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (workflow_id, status_id),
                FOREIGN KEY (workflow_id) REFERENCES workflows(id) ON DELETE CASCADE,
                FOREIGN KEY (status_id) REFERENCES statuses(id) ON DELETE CASCADE
            )");
        }
    }
    // tasks.workflow_id (#187): WHICH workflow's status a task holds. The
    // plain ALTER is dialect-branched (MySQL needs the table-level constraint
    // clause; SQLite takes an inline REFERENCES on ADD COLUMN), so it travels
    // through this self-heal and not migrations/ - the same discipline as the
    // complexity/priority/kanban_rank columns above. Runs after the two CREATE
    // branches so the foreign key's parent table always exists.
    if (!in_array('workflow_id', $taskColumns, true) && tb_table_exists($pdo, 'workflows')) {
        if ($isMysql) {
            $pdo->exec("ALTER TABLE tasks ADD COLUMN workflow_id INT UNSIGNED NULL DEFAULT NULL, ADD CONSTRAINT fk_task_workflow FOREIGN KEY (workflow_id) REFERENCES workflows(id) ON DELETE SET NULL");
        } else {
            $pdo->exec("ALTER TABLE tasks ADD COLUMN workflow_id INTEGER NULL DEFAULT NULL REFERENCES workflows(id) ON DELETE SET NULL");
        }
    }
    // One workflow per status (#268): workflow_statuses gains a UNIQUE index
    // on status_id, so the same global status row can stand in only ONE
    // workflow's kanban (department -> workflow -> status; workflow2 wanting
    // the same label creates its own status row). A deployment that predates
    // #268 may hold the legacy N:M memberships, so the heal dedupes BEFORE
    // the index goes on: per status it keeps the workflow holding the most
    // tasks with that status (the fewest tasks end up with a foreign status),
    // ties broken by the workflows' natural order (sort_order, id) - the same
    // order the status edit page's parent preselect has always read. The
    // branch runs after the tasks.workflow_id branch above (the dedupe's task
    // count needs the column) and is guarded by the named index lookup, so an
    // already-healed board (or a fresh schema.sql install, which carries the
    // named index) re-runs it as a no-op check. Dialect-branched like every
    // DDL here: MySQL has no IF NOT EXISTS for indexes, SQLite's index_list
    // speaks lowercase.
    if (tb_table_exists($pdo, 'workflow_statuses')) {
        $tbStatusIdxTaken = false;
        if ($isMysql) {
            foreach ($pdo->query('SHOW INDEX FROM workflow_statuses')->fetchAll(PDO::FETCH_ASSOC) as $tbIdxRow) {
                if (($tbIdxRow['Key_name'] ?? '') === 'uq_workflow_statuses_status') { $tbStatusIdxTaken = true; break; }
            }
        } else {
            foreach ($pdo->query('PRAGMA index_list(workflow_statuses)')->fetchAll(PDO::FETCH_ASSOC) as $tbIdxRow) {
                if (($tbIdxRow['name'] ?? '') === 'uq_workflow_statuses_status') { $tbStatusIdxTaken = true; break; }
            }
        }
        if (!$tbStatusIdxTaken) {
            $tbMemberRows = $pdo->query('SELECT ws.status_id AS sid, ws.workflow_id AS wid, (SELECT COUNT(*) FROM tasks t WHERE t.status_id = ws.status_id AND t.workflow_id = ws.workflow_id) AS tn, w.sort_order AS wso, w.id AS wid2 FROM workflow_statuses ws JOIN workflows w ON w.id = ws.workflow_id ORDER BY sid ASC, tn DESC, wso ASC, wid2 ASC')->fetchAll(PDO::FETCH_ASSOC);
            $tbKeepWfByStatus = [];
            foreach ($tbMemberRows as $tbMemberRow) {
                $tbSid = (int)$tbMemberRow['sid'];
                if (!array_key_exists($tbSid, $tbKeepWfByStatus)) $tbKeepWfByStatus[$tbSid] = (int)$tbMemberRow['wid'];
            }
            if (count($tbMemberRows) > count($tbKeepWfByStatus)) {
                $tbDel = $pdo->prepare('DELETE FROM workflow_statuses WHERE status_id=? AND workflow_id<>?');
                foreach ($tbKeepWfByStatus as $tbSid => $tbKeepWid) $tbDel->execute([$tbSid, $tbKeepWid]);
            }
            $pdo->exec('CREATE UNIQUE INDEX uq_workflow_statuses_status ON workflow_statuses(status_id)');
        }
    }


    // #294: statuses.name drops its global UNIQUE constraint. The duplicate
    // rule is PER WORKFLOW (#269, as corrected on the task: two workflows may
    // both hold "In Progress", one workflow may not) and the application-level
    // status_validation_error() check enforces it with the friendly message -
    // the old global index refused a second workflow's name outright with a
    // raw SQL error, exactly the reported bug. Fresh installs get the column
    // bare from schema.sql; existing boards drop the constraint here. MySQL
    // drops the inline index by name; SQLite's inline UNIQUE is an auto-index
    // welded to the table definition, so the documented table rebuild is the
    // only way out - rows and ids ride across untouched, the referencing
    // tables never notice.
    if (tb_table_exists($pdo, 'statuses')) {
        if ($isMysql) {
            $tbNameIdx = $pdo->query("SHOW INDEX FROM statuses WHERE Key_name='name' AND Non_unique=0")->fetch();
            if ($tbNameIdx) $pdo->exec('ALTER TABLE statuses DROP INDEX name');
        } else {
            $tbRebuildNeeded = false;
            foreach ($pdo->query('PRAGMA index_list(statuses)')->fetchAll(PDO::FETCH_ASSOC) as $tbIdxRow) {
                if ((int)($tbIdxRow['unique'] ?? 0) !== 1 || !str_starts_with((string)$tbIdxRow['name'], 'sqlite_autoindex_statuses')) continue;
                $tbIdxCols = array_column($pdo->query('PRAGMA index_info(' . $pdo->quote((string)$tbIdxRow['name']) . ')')->fetchAll(PDO::FETCH_ASSOC), 'name');
                if ($tbIdxCols === ['name']) { $tbRebuildNeeded = true; break; }
            }
            if ($tbRebuildNeeded) {
                $tbCols = $pdo->query('PRAGMA table_info(statuses)')->fetchAll(PDO::FETCH_ASSOC);
                $tbDefs = [];
                foreach ($tbCols as $tbCol) {
                    $tbDef = '"' . $tbCol['name'] . '" ' . $tbCol['type'] . (($tbCol['notnull'] ?? 0) ? ' NOT NULL' : '');
                    if ($tbCol['pk']) { $tbDef .= ' PRIMARY KEY'; }
                    if ($tbCol['dflt_value'] !== null) { $tbDef .= ' DEFAULT ' . $tbCol['dflt_value']; }
                    $tbDefs[] = $tbDef;
                }
                $pdo->exec('PRAGMA foreign_keys=OFF');
                $pdo->exec('CREATE TABLE statuses_tb294_rebuild (' . implode(', ', $tbDefs) . ')');
                $pdo->exec('INSERT INTO statuses_tb294_rebuild ("' . implode('", "', array_column($tbCols, 'name')) . '") SELECT "' . implode('", "', array_column($tbCols, 'name')) . '" FROM statuses');
                $pdo->exec('DROP TABLE statuses');
                $pdo->exec('ALTER TABLE statuses_tb294_rebuild RENAME TO statuses');
                $pdo->exec('PRAGMA foreign_keys=ON');
            }
        }
    }
    // workflows.sort_order (#220): the workflow list's drag & drop display
    // order. Same discipline - a plain ADD COLUMN travels through this
    // self-heal (a deployment that predates #220 gains the column on the
    // first request), fresh installs get it from schema.sql, and a
    // deployment that landed without the workflows table entirely gets it
    // from the CREATE branch above, which carries the column too (#248).
    // The guard re-asks the catalog instead of trusting the pre-CREATE
    // $hasWorkflows flag: that flag was captured BEFORE the recreate ran,
    // so it read false exactly on the request the heal rebuilt the table -
    // the ALTER then never fired and any column the CREATE ever missed
    // would stay missing. Existing rows read 0 and tie-break by id until
    // the first drop renumbers 1..N.
    if (tb_table_exists($pdo, 'workflows')) {
        $workflowColumns = $isMysql
            ? array_column($pdo->query('SHOW COLUMNS FROM workflows')->fetchAll(PDO::FETCH_ASSOC), 'Field')
            : array_column($pdo->query('PRAGMA table_info(workflows)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('sort_order', $workflowColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE workflows ADD COLUMN sort_order INT NOT NULL DEFAULT 0 AFTER description'
                : 'ALTER TABLE workflows ADD COLUMN sort_order INTEGER NOT NULL DEFAULT 0');
        }
        // #45: the WIP visibility flag; existing rows read 0 = visible.
        if (!in_array('wip', $workflowColumns, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE workflows ADD COLUMN wip TINYINT(1) NOT NULL DEFAULT 0'
                : 'ALTER TABLE workflows ADD COLUMN wip INTEGER NOT NULL DEFAULT 0');
        }
    }

    // Departments (#244): the categories workflows are filed under. The
    // departments pages and the workflow form/list read the table and the
    // workflows.department_id column unconditionally, so a deployment that
    // lands without the upgrade recreates/Adds them on the first request -
    // the same self-heal discipline as every table above. Fresh installs get
    // both from schema.sql. The DDL is dialect-branched here (this table
    // needs an auto-increment id, and plain SQL migration files must stay
    // dialect-neutral - see migrations/README.md), which is why it travels
    // through this self-heal and not migrations/ - the same discipline as
    // the message attachments table (#94). The departments CREATE runs
    // BEFORE the workflows.department_id ALTER below, so the foreign key's
    // parent table always exists (the #172 lesson).
    if (!tb_table_exists($pdo, 'departments')) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE departments (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(120) NOT NULL UNIQUE,
                description TEXT NULL,
                created_by INT UNSIGNED NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                updated_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_department_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE departments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL UNIQUE,
                description TEXT NULL,
                created_by INTEGER NULL,
                created_at INTEGER NOT NULL DEFAULT 0,
                updated_at INTEGER NOT NULL DEFAULT 0,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            )");
        }
    }
    // workflows.department_id (#244): WHICH department the workflow is filed
    // under. The plain ALTER is dialect-branched (MySQL needs the
    // table-level constraint clause; SQLite takes an inline REFERENCES on
    // ADD COLUMN), so it travels through this self-heal and not migrations/
    // - the same discipline as the tasks.workflow_id column above. The
    // catalog read is fresh, so a workflows table this request just created
    // (the branch above) is seen with its real columns, and the ALTER runs
    // after the departments CREATE branch so the foreign key's parent
    // always exists.
    if (tb_table_exists($pdo, 'workflows') && tb_table_exists($pdo, 'departments')) {
        $workflowColumns = $isMysql
            ? array_column($pdo->query('SHOW COLUMNS FROM workflows')->fetchAll(PDO::FETCH_ASSOC), 'Field')
            : array_column($pdo->query('PRAGMA table_info(workflows)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('department_id', $workflowColumns, true)) {
            if ($isMysql) {
                $pdo->exec("ALTER TABLE workflows ADD COLUMN department_id INT UNSIGNED NULL DEFAULT NULL, ADD CONSTRAINT fk_workflow_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL");
            } else {
                $pdo->exec("ALTER TABLE workflows ADD COLUMN department_id INTEGER NULL DEFAULT NULL REFERENCES departments(id) ON DELETE SET NULL");
            }
        }
    }

    // Required relations (#51): a workflow always belongs to a department, a
    // status always belongs to a workflow. Existing rows without the relation
    // are MIGRATED, not blocked (the refinement's choice), so no orphan
    // workflows or statuses remain and the save-side refusals never strand a
    // legacy board. The branch runs LAST - after the departments CREATE and
    // the workflows.department_id / workflow_statuses / tasks.workflow_id
    // / #268 dedupe branches above - so every parent table, column and the
    // one-membership-per-status invariant are already in place. The moves:
    // a department-less workflow joins the OLDEST department (created_at,
    // then id - the first department the board ever got); an orphan status
    // (no workflow_statuses row) joins the board's FIRST workflow (the same
    // sort_order, id order the status edit page's parent preselect reads),
    // appended at the end of its kanban. #175 retires the unconditional
    // empty-board bootstrap: a fresh install legitimately holds ZERO rows
    // (schema.sql seeds nothing), so the General department and workflow are
    // only born when there is something to migrate - a department-less
    // workflow or an orphan status needs its parent chain. An empty board
    // stays empty; a legacy board carrying the shapes #51 served keeps its
    // migration. Idempotent: every step answers on a count or a NULL check,
    // so an already-healed board re-runs the branch as a no-op.
    if (tb_table_exists($pdo, 'workflows') && tb_table_exists($pdo, 'statuses') && tb_table_exists($pdo, 'workflow_statuses') && tb_table_exists($pdo, 'departments')) {
        // What the migration serves, read up front: department-less workflows
        // and orphan statuses. An empty board has neither, so neither
        // bootstrap runs - the #175 fresh-install shape persists.
        $tbOrphanIds = $pdo->query('SELECT id FROM statuses WHERE id NOT IN (SELECT status_id FROM workflow_statuses) ORDER BY sort_order ASC, id ASC')->fetchAll(PDO::FETCH_COLUMN);
        $tbDeptlessWf = (int)$pdo->query('SELECT COUNT(*) FROM workflows WHERE department_id IS NULL')->fetchColumn();
        // The General department bootstrap: only when a parent is actually
        // missing for rows that exist - a department-less workflow to file,
        // or an orphan status whose General workflow would need a department.
        // The id is read IMMEDIATELY after the insert (#248: on MySQL
        // lastInsertId() reads 0 once another statement has run).
        $tbOldestDeptId = 0;
        $tbWorkflowCount = (int)$pdo->query('SELECT COUNT(*) FROM workflows')->fetchColumn();
        $tbNeedsDept = $tbDeptlessWf > 0 || ($tbOrphanIds && $tbWorkflowCount === 0);
        if ($tbNeedsDept && !(int)$pdo->query('SELECT COUNT(*) FROM departments')->fetchColumn()) {
            $pdo->prepare('INSERT INTO departments(name,description,created_by,created_at,updated_at) VALUES(?,?,?,?,?)')
                ->execute(['General', 'Bootstrap department of the required-relations migration (#51) - the department the pre-existing workflows are filed under.', null, time(), time()]);
            $tbOldestDeptId = (int)$pdo->lastInsertId();
        }
        if (!$tbOldestDeptId) {
            $tbOldestDeptId = (int)$pdo->query('SELECT id FROM departments ORDER BY created_at ASC, id ASC LIMIT 1')->fetchColumn();
        }
        // The department-less workflows join the oldest department; dept_scope
        // mirrors department_id exactly the way save_workflow maintains it.
        $pdo->prepare('UPDATE workflows SET department_id=?, dept_scope=? WHERE department_id IS NULL')
            ->execute([$tbOldestDeptId, $tbOldestDeptId]);
        // The General workflow bootstrap: only when orphan statuses exist and
        // no workflow at all can house them (the pre-#52 legacy shape - the
        // board carries status rows but no kanban yet).
        if ($tbOrphanIds && $tbWorkflowCount === 0) {
            $pdo->prepare('INSERT INTO workflows(name,description,department_id,dept_scope,sort_order,created_by,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)')
                ->execute(['General', 'Bootstrap workflow of the required-relations migration (#51).', $tbOldestDeptId, $tbOldestDeptId, 1, null, time(), time()]);
        }
        // Orphan statuses join the first workflow in display order, appended
        // at the end of its kanban.
        if ($tbOrphanIds) {
            $tbFirstWorkflowId = (int)$pdo->query('SELECT id FROM workflows ORDER BY sort_order ASC, id ASC LIMIT 1')->fetchColumn();
            $tbMs = $pdo->prepare('SELECT COALESCE(MAX(sort_order),0) FROM workflow_statuses WHERE workflow_id=?');
            $tbMs->execute([$tbFirstWorkflowId]);
            $tbSort = (int)$tbMs->fetchColumn();
            $tbIns = $pdo->prepare('INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES(?,?,?)');
            foreach ($tbOrphanIds as $tbOrphanId) {
                $tbSort++;
                $tbIns->execute([$tbFirstWorkflowId, (int)$tbOrphanId, $tbSort]);
            }
        }
        // NOTE on tasks: tasks.workflow_id is deliberately NOT backfilled
        // here. The required relations are the CATALOG's (workflow ->
        // department, status -> workflow); a task's workflow_id NULL is a
        // first-class state - the classic board ("Empty keeps the classic
        // board (every status)", the #187 contract) - and a NULL row that
        // holds a now-workflow-owned status keeps rendering there exactly as
        // before. A blanket backfill would silently re-scope every classic
        // task on every request and break that contract.
    }

    // Workflow automation MVP (#99, doc row T1): the finish-outcome catalog,
    // the per-status worker pools, the assign queue and the per-user
    // capacity cap. Fresh installs get everything from schema.sql; boards
    // upgrading in place gain the tables and the column here, the guarded
    // tb_table_exists / column-add discipline every block above follows.
    // Branch order mirrors the doc's dependencies and the schema.sql order:
    // statuses must exist for the outcome/worker FKs, tasks for the queue
    // FK (the #98 import-order discipline applies to the self-heal too -
    // each CREATE's parents are checked right where it runs).
    if (tb_table_exists($pdo, 'users')) {
        $tbUserColumns99 = $isMysql
            ? array_column($pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_ASSOC), 'Field')
            : array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('max_active_tasks', $tbUserColumns99, true)) {
            $pdo->exec($isMysql
                ? 'ALTER TABLE users ADD COLUMN max_active_tasks INT UNSIGNED NOT NULL DEFAULT 1'
                : "ALTER TABLE users ADD COLUMN max_active_tasks INTEGER NOT NULL DEFAULT 1");
        }
    }
    if (tb_table_exists($pdo, 'statuses')) {
        if (!tb_table_exists($pdo, 'status_outcomes')) {
            if ($isMysql) {
                $pdo->exec("CREATE TABLE status_outcomes (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    status_id INT UNSIGNED NOT NULL,
                    label VARCHAR(100) NOT NULL,
                    next_status_id INT UNSIGNED NULL,
                    assign_mode ENUM('keep','unassign','creator','superior') NOT NULL DEFAULT 'unassign',
                    require_comment TINYINT(1) NOT NULL DEFAULT 0,
                    sort_order INT NOT NULL DEFAULT 0,
                    CONSTRAINT fk_outcome_status FOREIGN KEY (status_id) REFERENCES statuses(id) ON DELETE CASCADE,
                    CONSTRAINT fk_outcome_next_status FOREIGN KEY (next_status_id) REFERENCES statuses(id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            } else {
                $pdo->exec("CREATE TABLE status_outcomes (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    status_id INTEGER NOT NULL,
                    label TEXT NOT NULL,
                    next_status_id INTEGER NULL,
                    assign_mode TEXT NOT NULL DEFAULT 'unassign',
                    require_comment INTEGER NOT NULL DEFAULT 0,
                    sort_order INTEGER NOT NULL DEFAULT 0,
                    CONSTRAINT fk_outcome_status FOREIGN KEY (status_id) REFERENCES statuses(id) ON DELETE CASCADE,
                    CONSTRAINT fk_outcome_next_status FOREIGN KEY (next_status_id) REFERENCES statuses(id)
                )");
            }
        }
        if (!tb_table_exists($pdo, 'status_workers')) {
            if ($isMysql) {
                $pdo->exec("CREATE TABLE status_workers (
                    status_id INT UNSIGNED NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    last_assigned_at DATETIME NULL,
                    PRIMARY KEY (status_id, user_id),
                    CONSTRAINT fk_worker_status FOREIGN KEY (status_id) REFERENCES statuses(id) ON DELETE CASCADE,
                    CONSTRAINT fk_worker_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            } else {
                $pdo->exec("CREATE TABLE status_workers (
                    status_id INTEGER NOT NULL,
                    user_id INTEGER NOT NULL,
                    last_assigned_at DATETIME NULL,
                    PRIMARY KEY (status_id, user_id),
                    CONSTRAINT fk_worker_status FOREIGN KEY (status_id) REFERENCES statuses(id) ON DELETE CASCADE,
                    CONSTRAINT fk_worker_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                )");
            }
        }
        // Worker pool predefined (#147 WP-T1): the per-user OPT-IN scope rows
        // the auto pool resolves through. No rows for a (user, scope_type)
        // pair means "all" for that type - the semantics must hold without
        // any seed data, so the migration only creates the empty table. The
        // scope_id column would need four different FK parents (mixed-type
        // foreign keys in one table are not expressible), so the user FK is
        // the only database-level one and the helpers enforce the target
        // tables on every write; the delete paths sweep their scope rows out
        // (tb_user_scope_cleanup), so a removed department/project/workflow/
        // status never leaves a dangling row behind.
        if (tb_table_exists($pdo, 'users') && !tb_table_exists($pdo, 'user_scopes')) {
            if ($isMysql) {
                $pdo->exec("CREATE TABLE user_scopes (
                    user_id INT UNSIGNED NOT NULL,
                    scope_type ENUM('department','project','workflow','status') NOT NULL,
                    scope_id INT UNSIGNED NOT NULL,
                    PRIMARY KEY (user_id, scope_type, scope_id),
                    CONSTRAINT fk_scope_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            } else {
                $pdo->exec("CREATE TABLE user_scopes (
                    user_id INTEGER NOT NULL,
                    scope_type TEXT NOT NULL CHECK (scope_type IN ('department','project','workflow','status')),
                    scope_id INTEGER NOT NULL,
                    PRIMARY KEY (user_id, scope_type, scope_id),
                    CONSTRAINT fk_scope_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                )");
            }
        }
    }
    if (tb_table_exists($pdo, 'tasks') && !tb_table_exists($pdo, 'assign_queue')) {
        if ($isMysql) {
            $pdo->exec("CREATE TABLE assign_queue (
                task_id INT UNSIGNED NOT NULL PRIMARY KEY,
                queued_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_queue_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE assign_queue (
                task_id INTEGER NOT NULL PRIMARY KEY,
                queued_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_queue_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE
            )");
        }
    }
}

/**
 * Lists the migration scripts in $dir (#59/#68). A migration file is named
 * <version>-<slug>.sql where <version> is a 14-digit UTC stamp
 * (YYYYMMDDHHMMSS) that sorts lexicographically in execution order; the slug
 * is optional and only there for humans. Anything else in the folder is
 * ignored, so notes, exports and half-renamed files never run.
 *
 * @return array<int,array{version:string,file:string}> sorted by version, then filename
 */
function tb_migration_scan(string $dir): array {
    if (!is_dir($dir)) return [];
    $found = [];
    foreach (scandir($dir) ?: [] as $file) {
        if (!str_ends_with(strtolower($file), '.sql')) continue;
        if (preg_match('/^(\d{14})(?:-[A-Za-z0-9._-]+)?\.sql$/i', $file, $m) !== 1) continue;
        $found[] = ['version' => $m[1], 'file' => $file];
    }
    usort($found, fn(array $a, array $b): int => [$a['version'], $a['file']] <=> [$b['version'], $b['file']]);
    return $found;
}

/**
 * Splits one migration script into individual statements (#59/#68) with the
 * same mechanical rule the schema importer uses (tests/Support/Schema.php):
 * statements end at a semicolon that closes the line. Migration scripts are
 * plain DDL/DML - triggers and stored procedures with embedded semicolons
 * are out of scope and their fragments would be rejected by the driver
 * anyway. Chunks that hold nothing but comments are dropped, so a trailing
 * comment after the last statement never becomes a bogus empty statement.
 *
 * @return string[] the non-empty statements, in file order
 */
function tb_migration_split_statements(string $sql): array {
    $parts = preg_split('/;[ \t]*(?:--[^\r\n]*\r?\n|(?:\r?\n)|$)/', $sql) ?: [];
    $statements = [];
    foreach ($parts as $part) {
        $part = trim($part);
        if ($part === '') continue;
        if (trim((string)preg_replace('/^[\s]*--.*$/m', '', $part)) === '') continue;
        $statements[] = $part;
    }
    return $statements;
}

/**
 * Applies every not-yet-recorded migration script in $dir, oldest first
 * (#59/#68). Each file runs inside one transaction and is recorded in the
 * migrations table only after it committed, so an interrupted run never
 * marks a script as applied and the next request simply retries it. The
 * first failure stops the run: later migrations may depend on earlier ones,
 * and the recorded state stays exactly "what actually ran".
 *
 * On MySQL the driver auto-commits every DDL statement, so a failed
 * multi-statement migration can leave earlier CREATE/ALTER statements in
 * place while the version stays unrecorded - write migration scripts
 * re-runnable (IF [NOT] EXISTS guards) and the retry converges. On SQLite
 * the transaction rolls the failed script back completely.
 *
 * @return array{applied:string[],failed:array<string,string>} applied version stamps and, per failed version, the driver error
 */
function tb_apply_pending_migrations(PDO $pdo, ?string $dir = null): array {
    $result = ['applied' => [], 'failed' => []];
    $dir ??= __DIR__ . '/../migrations';
    try {
        $appliedVersions = $pdo->query('SELECT version FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        // Without the migrations table nothing can be tracked (pre-install
        // board); the install flow and the schema self-heal create it.
        $result['failed']['_'] = 'The migrations table is missing.';
        return $result;
    }
    foreach (tb_migration_scan($dir) as $entry) {
        if (in_array($entry['version'], $appliedVersions, true)) continue;
        $sql = (string)file_get_contents($dir . '/' . $entry['file']);
        if (trim($sql) === '') continue;
        try {
            $pdo->beginTransaction();
            foreach (tb_migration_split_statements($sql) as $statement) {
                $pdo->exec($statement);
            }
            // MySQL/MariaDB auto-commit every DDL statement (CREATE/ALTER/DROP
            // ends the transaction implicitly), so commit() must never assume
            // the transaction is still open (#172): commit() on a closed
            // transaction throws, the catch below recorded the migration as
            // failed AFTER it had already applied, and the version was never
            // written - the next request re-ran the migration against the
            // tables it had just created. SQLite keeps the atomic
            // all-or-nothing behaviour.
            if ($pdo->inTransaction()) $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $result['failed'][$entry['version']] = $e->getMessage();
            break;
        }
        $pdo->prepare('INSERT INTO migrations(version,applied_at) VALUES(?,?)')->execute([$entry['version'], time()]);
        $result['applied'][] = $entry['version'];
    }
    return $result;
}

/**
 * Assigns every task its dependency "water level" (#44): level 0 holds the
 * tasks with no unresolved "Depends on" edge inside the chart, level N the
 * tasks whose prerequisites all sit in earlier levels. Edges that leave the
 * chart (archived or filtered-out prerequisites) cannot block. Cycles can
 * never resolve that way, so anything still unplaced after count($ids) sweeps
 * is pinned one level below the deepest placed task - the cycle stays visible
 * instead of looping forever.
 *
 * @param int[] $ids   every task id that participates in the chart
 * @param array<int,int[]> $deps taskId => list of prerequisite task ids (both sides inside $ids)
 * @return array<int,int> taskId => level
 */
function tb_waterflow_levels(array $ids, array $deps): array {
    $levels = [];
    foreach ($ids as $id) {
        $id = (int)$id;
        if ($id > 0) $levels[$id] = null;
    }
    // Keep only edges that stay inside the chart and never point at the task
    // itself; anything else (archived, filtered out, malformed) cannot block.
    $clean = [];
    foreach ((array)$deps as $id => $prereqs) {
        $id = (int)$id;
        if (!array_key_exists($id, $levels)) continue;
        foreach ((array)$prereqs as $prereq) {
            $prereq = (int)$prereq;
            if (array_key_exists($prereq, $levels) && $prereq !== $id) $clean[$id][] = $prereq;
        }
        $clean[$id] = array_values(array_unique($clean[$id] ?? []));
    }
    $deps = $clean;
    $open = count($levels);
    for ($sweep = 0; $sweep <= $open && in_array(null, $levels, true); $sweep++) {
        foreach ($levels as $id => $level) {
            if ($level !== null) continue;
            $next = 0;
            $ready = true;
            foreach ($deps[$id] ?? [] as $prereq) {
                $prereqLevel = $levels[$prereq] ?? null;
                if ($prereqLevel === null) { $ready = false; break; }
                $next = max($next, $prereqLevel + 1);
            }
            if ($ready) $levels[$id] = $next;
        }
    }
    $deepest = 0;
    foreach ($levels as $level) {
        if ($level !== null) $deepest = max($deepest, $level);
    }
    foreach ($levels as $id => $level) {
        if ($level === null) $levels[$id] = $deepest + 1; // dependency cycle: parked below the flow
    }
    return $levels;
}

/**
 * Parses the scheduler's stored target assignees (#31): the comma-separated
 * user id list the task edit form saves into tasks.schedule_assignees.
 * Returns a sorted list of unique positive integer ids, so two lists compare
 * as sets; unparsable fragments and non-positive numbers are dropped. NULL
 * (a task scheduled before #31 existed) and '' mean "no target assignees" —
 * the reopen clears the task's assignees, exactly the #18 behavior.
 */
function schedule_target_assignees(?string $csv): array {
    if ($csv === null || trim($csv) === '') return [];
    $ids = [];
    foreach (explode(',', $csv) as $part) {
        $part = trim($part);
        if ($part === '' || !preg_match('/^\d+$/', $part)) continue;
        $id = (int)$part;
        if ($id > 0) $ids[] = $id;
    }
    $ids = array_values(array_unique($ids));
    sort($ids);
    return $ids;
}

/*
 * Attachment file handling (#38 v2): every attachment row in the database has
 * a matching file in the uploads/ folder named attachments.stored_name (a
 * server-generated token written at upload time). Deleting rows alone leaves
 * those files behind as orphans, so the delete paths hard-delete the files
 * too, and the admin page can sweep files that lost their row anyway.
 */

/** The safe on-disk path of an attachment's stored file. The stored name is
 * always a server-generated token, but basename() keeps any lookup inside
 * uploads/ even if a row was tampered with. */
function tb_attachment_path(string $storedName): string {
    return dirname(__DIR__) . '/uploads/' . basename($storedName);
}

/** Attachment modification rule (#38 delete, #31 replace): an administrator
 * or the attachment's own uploader. One helper answers both actions so the
 * "who may touch an attachment" contract can never drift apart between them. */
function tb_attachment_can_modify(array $attachment): bool {
    return is_admin() || (int)$attachment['user_id'] === (int)user()['id'];
}

/** #190: serve-side scoping for the three attachment download routes
 * (?page=download / doc_download / project_download). The routes sat behind
 * the session gate only - any authenticated account could stream any row's
 * file by crafting the id. The check per kind:
 * - 'task': the parent task's workflow must be visible to the viewing
 *   account - the #45 see + #186 move family, this adds serve. A manager or
 *   an administrator reaches every build (can_manage_workspace), a plain
 *   user keeps the creator carve-out on their own WIP builds and serves
 *   every non-WIP one, exactly like the surfaces list them. The view-as
 *   carve-out follows the message_download pattern (#151): with view-as
 *   active the serve follows the VIEWED account's scope, so the downloadable
 *   set stays exactly the set the rendered surface lists.
 * - 'document' / 'project': the parent lists carry no visibility rule yet
 *   (open to every authenticated account), so the account scope stays
 *   session-only - the helper resolves the parent row and refuses an
 *   orphan (parent gone while the attachment row survived) so a dead id
 *   cannot keep serving its file. A future documents/projects visibility
 *   rule plugs in here without a second audit.
 * Returns true when the file may be served; the routes answer 404 on false -
 * the not-found shape they already use for a missing row or file, so a
 * refusal does not leak the row's existence. */
function tb_attachment_serve_allowed(PDO $pdo, string $kind, array $a): bool {
    if ($kind === 'task') {
        $s = $pdo->prepare('SELECT w.* FROM tasks t JOIN workflows w ON w.id=t.workflow_id WHERE t.id=?');
        $s->execute([(int)($a['task_id'] ?? 0)]);
        $wf = $s->fetch();
        $s->closeCursor();
        if ($wf === false) return false; // the task or its workflow is gone
        $viewer = tb_messages_view_as_user($pdo) ?? user();
        $role = (string)($viewer['role'] ?? '');
        if ($role === 'admin' || $role === 'manager') return true;
        if ((int)($wf['wip'] ?? 0) === 0) return true;
        return (int)$wf['created_by'] === (int)$viewer['id'];
    }
    if ($kind === 'document') {
        $s = $pdo->prepare('SELECT id FROM documents WHERE id=?');
        $s->execute([(int)($a['document_id'] ?? 0)]);
        $row = $s->fetch();
        $s->closeCursor();
        return $row !== false;
    }
    if ($kind === 'project') {
        $s = $pdo->prepare('SELECT id FROM projects WHERE id=?');
        $s->execute([(int)($a['project_id'] ?? 0)]);
        $row = $s->fetch();
        $s->closeCursor();
        return $row !== false;
    }
    return false;
}

/** Task #83: the same-name replace refusal - one builder for the task and the
 * project upload paths so the two surfaces cannot drift. The message names the
 * file, the uploader of record and the OUTCOME: the divergence the ticket
 * pinned is a client that confirmed a replacement being left to guess whether
 * the attach landed, so the refusal says in plain words that nothing was
 * stored. A vanished uploader row still names the id - the sentence always
 * carries a who. */
/** The next free versioned upload name (#90): the stem keeps its extension,
 * a -v1, -v2, ... suffix walks until the name is free of the taken set -
 * report.zip exists -> report-v1.zip, then report-v2.zip. Exact, binary
 * comparison - the same rule the same-name check uses, so a suggested name
 * can never collide itself. A leading dot is a dotfile stem, not an
 * extension (.gitignore -> .gitignore-v1). */
function tb_attachment_versioned_name(string $originalName, array $takenNames): string {
    $ext = '';
    $stem = $originalName;
    $dot = strrpos($originalName, '.');
    if ($dot !== false && $dot > 0) {
        $ext = substr($originalName, $dot);
        $stem = substr($originalName, 0, $dot);
    }
    for ($n = 1; $n <= 999; $n++) {
        $candidate = $stem . '-v' . $n . $ext;
        if (!in_array($candidate, $takenNames, true)) return $candidate;
    }
    return $stem . '-' . bin2hex(random_bytes(4)) . $ext; // 999 taken -vN names: unreachable in practice
}

/** The #90 same-name denial message: outcome-stating like the #83 refusal it
 * replaces. One builder answers the task and the project upload paths, so
 * the two surfaces cannot drift: the sentence names the colliding file, the
 * surface noun, states the denial itself (no silent replace, no in-place
 * supersede - the previous file stays exactly as it is), proposes the next
 * free -vN name per the -vN convention and closes with the outcome - the
 * upload was refused and no file was stored. */
function tb_attachment_same_name_refusal(string $surface, string $originalName, array $takenNames): string {
    return 'An attachment named "' . $originalName . '" already exists on this ' . $surface
        . '. Same-name uploads are denied - the previous file stays exactly as it is.'
        . ' Upload a new version under a fresh name: "' . tb_attachment_versioned_name($originalName, $takenNames) . '"'
        . ' (then -v2, -v3, ...). The upload was refused and no file was stored.';
}

/** The stored names of a task's attachments, captured before a delete
 * cascades the rows away. */
function tb_task_attachment_files(PDO $pdo, int $taskId): array {
    $s = $pdo->prepare('SELECT stored_name FROM attachments WHERE task_id=?');
    $s->execute([$taskId]);
    return array_map('strval', $s->fetchAll(PDO::FETCH_COLUMN));
}

/** Hard-deletes the given stored files from uploads/ (missing files are
 * skipped silently — that is what they are: gone). Returns how many files
 * were actually removed. */
function tb_unlink_stored_files(array $storedNames): int {
    $removed = 0;
    foreach ($storedNames as $storedName) {
        $path = tb_attachment_path((string)$storedName);
        if (is_file($path) && unlink($path)) $removed++;
    }
    return $removed;
}

/** Removes every file in uploads/ that no attachments row references anymore
 * (leftovers from deletes that happened before #38 v2, failed uploads, or
 * manually placed files). The .htaccess file and files still referenced are
 * never touched. Returns how many files were removed. */
function tb_cleanup_orphan_uploads(PDO $pdo): int {
    // Know-hows (#53): a file the document_attachments table still references
    // is not an orphan either - the sweep used to know only the task
    // attachments and deleted every knowledge-base file as a leftover.
    // Project attachments (#36): same discipline, one more table in the union.
    $known = array_map('strval', $pdo->query(
        'SELECT stored_name FROM attachments UNION SELECT stored_name FROM document_attachments UNION SELECT stored_name FROM project_attachments UNION SELECT stored_name FROM message_attachments'
    )->fetchAll(PDO::FETCH_COLUMN));
    $dir = dirname(__DIR__) . '/uploads';
    if (!is_dir($dir)) return 0;
    $removed = 0;
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..' || $entry === '.htaccess') continue;
        if (in_array($entry, $known, true)) continue;
        if (is_file($dir . '/' . $entry) && unlink($dir . '/' . $entry)) $removed++;
    }
    return $removed;
}

/** Know-hows (#53): does a document row exist? The knowledge base actions use
 * it exactly like the task actions use task_exists(). */
function document_exists(PDO $pdo, int $id): bool {
    $s = $pdo->prepare('SELECT 1 FROM documents WHERE id=?');
    $s->execute([$id]);
    return (bool)$s->fetchColumn();
}

/** Know-hows (#53): may the signed-in user edit or delete this document?
 * The same creator-or-administrator rule the task archive uses; #188 adds
 * the manager tier (a plain user's reach is unchanged, own rows only). */
function document_can_edit(array $doc): bool {
    return can_manage_workspace() || (int)($doc['created_by'] ?? 0) === (int)user()['id'];
}

/** Message board (#56): how many unread messages the signed-in user has.
 * Drives the red "new messages" notification on the message board page and
 * the badge next to the navbar's Messages link. */
/** The navbar menu item's live badge (#283): the ONE builder the menu
 * renders from, so the bar (#308 flattened main menus; the former Old menu
 * and #254 New menu before that) always shows the same
 * unread/unseen flags the badge poller (?page=badges) keeps live. The
 * messages entry counts the unread messages; the notifications entry counts
 * the unseen notifications but only while the #100 flag is enabled (the
 * poller reports 0 for a user who switched it off, so the server-rendered
 * badge must obey the same rule). The view-as globals the messages and
 * notifications pages stamp (TB_UNREAD_BADGE / TB_NOTIFICATION_BADGE) are
 * consumed by the first menu that renders; any later render falls back to a
 * fresh count - the same number the page's own request computed. */
function tb_nav_item_badge(string $page): string {
    global $pdo;
    if ($page === 'messages') {
        $count = array_key_exists('TB_UNREAD_BADGE', $GLOBALS) ? (int)$GLOBALS['TB_UNREAD_BADGE'] : tb_unread_message_count($pdo, (int)user()['id']);
        unset($GLOBALS['TB_UNREAD_BADGE']);
        return $count ? ' <span class="badge text-bg-danger" title="New messages">' . $count . '</span>' : '';
    }
    if ($page === 'notifications') {
        $count = array_key_exists('TB_NOTIFICATION_BADGE', $GLOBALS) ? (int)$GLOBALS['TB_NOTIFICATION_BADGE'] : tb_unseen_notification_count($pdo, (int)user()['id']);
        unset($GLOBALS['TB_NOTIFICATION_BADGE']);
        if (!$count || !tb_notification_flag_enabled($pdo, (int)user()['id'])) {
            return '';
        }
        return ' <span class="badge text-bg-danger" title="New notifications">' . $count . '</span>';
    }
    if ($page === 'signout_status') {
        // #141 item 2/3: the My status entry carries its own (N) badge - the
        // same sum the page it links to renders. #200 re-decided the #164
        // split: the badge is the ONE-GLANCE TOTAL the Board trigger carries
        // - the counters the My status page lists, summed (tasks-not-done +
        // unread messages + unseen notifications, the unclaimed pool riding
        // when it holds) - so the entry and its trigger can never diverge
        // again (the 10 == 10 case the ticket pinned). Same builders, one
        // source (the #283 rule); the #100 flag rule rides through the
        // chat-flag sum.
        $count = tb_board_badge_count();
        return $count ? ' <span class="badge text-bg-danger" title="My status holds" data-tb-group-badge="board">' . $count . '</span>' : '';
    }
    return '';
}

/** #141: the Communicate trigger sum - unread messages + unseen
 * notifications, the exact numbers the two entries below it show, added.
 * The #100 flag rule rides along: a muted notification stream adds 0. The
 * view-as globals are READ here, never consumed - the entries keep their
 * existing first-render consumption order (the trigger renders before them). */
function tb_communicate_badge_count(): int {
    global $pdo;
    $messages = array_key_exists('TB_UNREAD_BADGE', $GLOBALS) ? (int)$GLOBALS['TB_UNREAD_BADGE'] : tb_unread_message_count($pdo, (int)user()['id']);
    if (array_key_exists('TB_NOTIFICATION_BADGE', $GLOBALS)) {
        $notifications = (int)$GLOBALS['TB_NOTIFICATION_BADGE'];
    } else {
        $notifications = tb_notification_flag_enabled($pdo, (int)user()['id']) ? tb_unseen_notification_count($pdo, (int)user()['id']) : 0;
    }
    return $messages + $notifications;
}

/** #141: the Board trigger sum - the My status holds without the chat flags
 * (unread/unseen live on Communicate and must never count twice): the
 * unclaimed TODO pool plus the user's own open work. #200 re-decided who
 * renders it: the My status ENTRY badge widened to the full total
 * (tb_board_badge_count()), so this hold-only sum now feeds only the Board
 * total - it stays the exact breakdown builder the My status page's
 * checklist renders, so the badge can never disagree with the page. */
function tb_board_hold_sum(PDO $pdo, int $userId): int {
    $holds = tb_signout_holds($pdo, $userId);
    return (int)$holds['todo_unclaimed'] + (int)$holds['mine_open'];
}

/** #164: the Board trigger's TOTAL - the My status holds PLUS the chat flags
 * (unseen notifications + unread messages), exactly the aggregate the admin's
 * report asks for ("10 notifications 3 messages and 1 task ... sum 14"). The
 * #141 "never count twice" rule was the Board trigger's own design; the admin
 * re-decided it: the Board trigger is the one-glance sum of everything that
 * may need attention, the Communicate trigger keeps its chat-flag sum. #200
 * widened the LAST surface too: the My status ENTRY badge renders this same
 * total (the counters the My status page lists, summed), so entry and trigger
 * carry one number - 10 == 10. The #100 flag rule rides along
 * through tb_communicate_badge_count() - a muted notification stream adds 0. */
function tb_board_badge_count(): int {
    global $pdo;
    return tb_board_hold_sum($pdo, (int)user()['id']) + tb_communicate_badge_count();
}

/** #141: the red badge a MAIN menu trigger carries. Communicate sums the
 * chat flags (messages + notifications); Board carries the #164 TOTAL - the
 * My status holds plus the same chat flags (one number for everything that
 * may need the user's attention). Every other group renders nothing. The
 * data-tb-group-badge key is what the badge poller matches, so the 10s feed
 * can swap the trigger badge in and out exactly like the entry badges. */
function tb_menu_group_badge(string $group): string {
    global $pdo;
    if ($group === 'Communicate') {
        $count = tb_communicate_badge_count();
        return $count ? ' <span class="badge text-bg-danger" title="New messages and notifications" data-tb-group-badge="communicate">' . $count . '</span>' : '';
    }
    if ($group === 'Board') {
        $count = tb_board_badge_count();
        return $count ? ' <span class="badge text-bg-danger" title="New notifications, messages and holds" data-tb-group-badge="board">' . $count . '</span>' : '';
    }
    return '';
}

function tb_unread_message_count(PDO $pdo, int $userId): int {
    $s = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE recipient_id=? AND is_read=0');
    $s->execute([$userId]);
    return (int)$s->fetchColumn();
}

/** Notifications (#58): how many unseen notifications the signed-in user has.
 * Drives the red badge next to the navbar's Notifications link and the count
 * on the notifications page. */
function tb_unseen_notification_count(PDO $pdo, int $userId): int {
    $s = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_seen=0');
    $s->execute([$userId]);
    return (int)$s->fetchColumn();
}

/** The id of the status used to reopen tasks: the "TODO" status, or the first non-completion one. */
function scheduler_todo_status_id(PDO $pdo): ?int {
    $s = $pdo->query("SELECT id FROM statuses WHERE name='TODO' ORDER BY id LIMIT 1")->fetchColumn();
    if (!$s) $s = $pdo->query('SELECT id FROM statuses WHERE is_done=0 ORDER BY sort_order,id LIMIT 1')->fetchColumn();
    return $s ? (int)$s : null;
}

/** The Start default status (#309): the row the is_default_start flag marks,
 * the status the task create form starts new work in. The default is a
 * stored, editable fact - the flag rides the status ROW, so renaming the
 * status moves the name and never the default (the round-1 design resolved
 * the default by NAME through scheduler_todo_status_id(), and a renamed TODO
 * silently moved the create default to whatever sorted first). A hand-tipped
 * double flag resolves by display order (lowest sort_order first) so the form
 * can never render two selected options; zero flagged rows means the
 * administrator configured no explicit default and the form falls back to its
 * first option - the pre-#309 behaviour, kept as a configured state instead of
 * a coincidence. The scheduler's reopen semantics keep their own resolver:
 * scheduler_todo_status_id() is byte-untouched by this helper. */
function tb_default_start_status_id(PDO $pdo): ?int {
    $s = $pdo->query('SELECT id FROM statuses WHERE is_default_start=1 ORDER BY sort_order,id LIMIT 1')->fetchColumn();
    return $s ? (int)$s : null;
}

/** Sign-out checklist (#208): the pre-leave state of the signed-in user, the
 * exact numbers the sign-out guard renders. The development process (the
 * know-how document) expects an agent to check the TODO board before it
 * leaves - yet agents kept signing off with the TODO pool still full and an
 * unread reply in their chat, and a reply an exited agent left behind is a
 * reply it can never come back for inside the same session, because nothing
 * pushes it out of the board. The four holds encode exactly that check:
 *  - todo_unclaimed: non-archived tasks in the TODO status with no assignee -
 *    the pool STEP 1 picks from. It resolves the same status id the
 *    scheduler uses (scheduler_todo_status_id), so the checklist can never
 *    disagree with the cron about what TODO means;
 *  - mine_open: non-archived tasks assigned to the user whose status is not
 *    done yet (is_done=0) - the work that stays dangling without a handoff;
 *  - unread: tb_unread_message_count() - the replies, including the admin's;
 *  - unseen: tb_unseen_notification_count(), but only while the per-user
 *    notification flag is on (#100): a muted stream never holds the sign-out,
 *    exactly like the navbar badge it mutes.
 * A hold-free user signs out in one click - the checklist only exists when
 * something is genuinely left behind.
 * @return array{todo_unclaimed: int, mine_open: int, unread: int, unseen: int}
 */
function tb_signout_holds(PDO $pdo, int $userId): array {
    $holds = ['todo_unclaimed' => 0, 'mine_open' => 0, 'unread' => 0, 'unseen' => 0];
    $todoId = scheduler_todo_status_id($pdo);
    if ($todoId !== null) {
        $s = $pdo->prepare('SELECT COUNT(*) FROM tasks t WHERE t.status_id=? AND t.archived_at IS NULL AND NOT EXISTS(SELECT 1 FROM task_assignees ax WHERE ax.task_id=t.id)');
        $s->execute([$todoId]);
        $holds['todo_unclaimed'] = (int)$s->fetchColumn();
    }
    $s = $pdo->prepare('SELECT COUNT(*) FROM tasks t JOIN statuses st ON st.id=t.status_id JOIN task_assignees ax ON ax.task_id=t.id WHERE ax.user_id=? AND t.archived_at IS NULL AND st.is_done=0');
    $s->execute([$userId]);
    $holds['mine_open'] = (int)$s->fetchColumn();
    $holds['unread'] = tb_unread_message_count($pdo, $userId);
    if (tb_notification_flag_enabled($pdo, $userId)) {
        $holds['unseen'] = tb_unseen_notification_count($pdo, $userId);
    }
    return $holds;
}

/** Sign-out status (#266): the review links of the checklist, one builder for
 * both renderers. The links open the exact views the numbers come from -
 * built like the board's own filter URLs so the checklist can never disagree
 * with the list it opens - and the strings are the #208 contract verbatim
 * (the suite pins them), so the leaving moment and the standing page show
 * byte-identical sentences.
 * @return list<string> rendered <li> contents, one per non-zero hold */
function tb_signout_status_items(array $holds, int $me, PDO $pdo): array {
    $todoId = scheduler_todo_status_id($pdo);
    $openStatusIds = array_map('intval', $pdo->query('SELECT id FROM statuses WHERE is_done=0 ORDER BY sort_order,id')->fetchAll(PDO::FETCH_COLUMN));
    $mineUrl = '?page=tasks&amp;assignee[]=' . $me . implode('', array_map(fn(int $sid): string => '&amp;status[]=' . $sid, $openStatusIds));
    $holdItems = [];
    if ($holds['todo_unclaimed'] > 0 && $todoId !== null) {
        $holdItems[] = '<a class="fw-semibold text-decoration-none" href="?page=tasks&amp;status[]=' . $todoId . '&amp;assignee[]=unassigned">Unclaimed TODO tasks: ' . $holds['todo_unclaimed'] . '</a> &mdash; the pool the next pick comes from. The process says pick one up, not leave it behind.';
    }
    if ($holds['mine_open'] > 0) {
        $holdItems[] = '<a class="fw-semibold text-decoration-none" href="' . $mineUrl . '">Tasks assigned to you, not done: ' . $holds['mine_open'] . '</a> &mdash; they stay exactly where they are after you leave; hand them over or say where they stand.';
    }
    if ($holds['unread'] > 0) {
        $holdItems[] = '<a class="fw-semibold text-decoration-none" href="?page=messages">Unread messages: ' . $holds['unread'] . '</a> &mdash; a reply you leave unread is a reply you may never see: nothing pushes it to you once this session ends.';
    }
    if ($holds['unseen'] > 0) {
        $holdItems[] = '<a class="fw-semibold text-decoration-none" href="?page=notifications">Unseen notifications: ' . $holds['unseen'] . '</a> &mdash; events on the tasks you follow, still unseen.';
    }
    return $holdItems;
}

/** Sign-out status (#266, #19 naming): the card both moments share. The
 * #208 sign-out guard (leaving) and the standing ?page=signout_status page
 * (the Board menu's "My status" entry - #19 renamed it from "Sign out
 * status" because the page grew into a mid-work tracker, not only a
 * pre-sign-off nudge; the route keeps its signout_status name so existing
 * links keep working, the main landing page after log in) render THE
 * SAME list - same holds, same counts, same review links - only the frame
 * differs: the leaving moment explains the exit and carries the explicit
 * "Sign out anyway" confirm, the standing page is a read-only view of the
 * same numbers (a menu click and a fresh sign-in must never offer to end
 * the session). A clean board renders the all-clear line instead of an
 * empty list, so the page reads well on every entry point. */
function tb_render_signout_status_card(array $holds, int $me, PDO $pdo, bool $leaving): void {
    $holdItems = tb_signout_status_items($holds, $me, $pdo);
    if (!$holdItems) {
        $holdItems[] = 'All clear &mdash; nothing is waiting on you.';
    }
    if ($leaving) {
        $heading = 'Before you sign out';
        $intro = 'The development process expects an agent to check the task board before leaving. Leaving these behind is how work and replies get lost: once this session ends, nothing on the board can reach you until you sign in again. Read them, fix what should be fixed, then leave &mdash; the button below still works.';
        $confirm = '<form method="post" action="?page=logout" class="m-0">' . csrf_field() . '<input type="hidden" name="confirm" value="1"><button type="submit" class="btn btn-outline-danger">Sign out anyway</button></form>';
    } else {
        // (#19) The standing page names itself for BOTH uses: the mid-work
        // tracker (before/after/between tasks and workflow steps, the
        // messages/notification check) and the pre-sign-off checklist.
        $heading = 'My status';
        $intro = 'Your mid-work tracker and pre-sign-off checklist in one: the unclaimed TODO pool, your open work, unread replies and unseen events. Check it before, after or between tasks and workflow steps, work the list down here and the leaving moment never stops you.';
        $confirm = '';
    }
    echo '<div class="card p-4 mx-auto" style="max-width:760px" id="tb-signout-checklist"><h1 class="h3 mb-2">' . $heading . '</h1><div class="muted mb-3">' . $intro . '</div><ul class="list-group list-group-flush mb-4">';
    foreach ($holdItems as $holdItem) {
        echo '<li class="list-group-item ps-0">' . $holdItem . '</li>';
    }
    echo '</ul><div class="d-flex gap-2 flex-wrap"><a class="btn btn-primary" href="?page=tasks">Back to the board</a>' . $confirm . '</div></div>';
}

/** Notification flag toggle (#100): whether the signed-in user wants the red
 * "New notifications" badge in the top menu at all. A per-user preference
 * stored with the #66 user-preference helpers; the default (no row yet) is
 * ON, so the board behaves exactly like before the toggle existed. Both
 * badge sources read this same flag - the server-rendered navbar badge and
 * the ?page=badges JSON feed the footer poller swaps the badge with - so
 * flipping the switch takes effect without waiting for a refresh. */
function tb_notification_flag_enabled(PDO $pdo, int $userId): bool {
    return tb_user_pref_get($pdo, $userId, 'notification_flag_enabled', '1') !== '0';
}

/** User preferences (#66): read one per-user key. Returns $default when the
 * user never stored the key. fetchAll() drains the cursor, so a SQLite test
 * connection never keeps a lock across the following HTTP request (the #61
 * v3 lesson). */
function tb_user_pref_get(PDO $pdo, int $userId, string $key, string $default = ''): string {
    $s = $pdo->prepare('SELECT pref_value FROM user_preferences WHERE user_id=? AND pref_key=?');
    $s->execute([$userId, $key]);
    $rows = $s->fetchAll(PDO::FETCH_COLUMN);
    return $rows ? (string)$rows[0] : $default;
}

/** User preferences (#66): write one per-user key. A select-then-insert-or-
 * update instead of a dialect-specific upsert, so MySQL and SQLite take the
 * exact same two steps. */
function tb_user_pref_set(PDO $pdo, int $userId, string $key, string $value): void {
    $s = $pdo->prepare('SELECT pref_value FROM user_preferences WHERE user_id=? AND pref_key=?');
    $s->execute([$userId, $key]);
    $rows = $s->fetchAll(PDO::FETCH_COLUMN);
    if (!$rows) {
        $pdo->prepare('INSERT INTO user_preferences(user_id,pref_key,pref_value) VALUES(?,?,?)')
            ->execute([$userId, $key, $value]);
    } else {
        $pdo->prepare('UPDATE user_preferences SET pref_value=? WHERE user_id=? AND pref_key=?')
            ->execute([$value, $userId, $key]);
    }
}

/** Notifications (#58): drops one notification per assignee of the task,
 * minus the actor - you do not get pinged for your own edit (actor 0, as used
 * by system paths without a session, excludes nobody). history() calls this
 * for every event-level history row; the per-field audit rows (#54) stay
 * notification-free, so one save pings each assignee exactly once.
 * $historyId points at the change-details page of the triggering entry. */
function tb_notify_task_assignees(PDO $pdo, int $taskId, int $actorId, string $event, int $historyId): void {
    $s = $pdo->prepare('SELECT user_id FROM task_assignees WHERE task_id=? AND user_id<>?');
    $s->execute([$taskId, $actorId]);
    $ins = $pdo->prepare('INSERT INTO notifications(user_id,task_id,history_id,event,created_at) VALUES(?,?,?,?,?)');
    foreach ($s->fetchAll() as $row) {
        $ins->execute([(int)$row['user_id'], $taskId, $historyId, $event, time()]);
    }
}

/* #280: the #task / @user reference engine. Three halves that share one token
 * grammar: the search endpoint's candidates (what the autocomplete offers),
 * the save-path parser (what a saved comment or description does with the
 * references it carries), and the display renderer (how a stored text shows
 * them). The grammar: a token is '#' + the digits of an existing task id
 * ("#12", not "#12abc"), or '@' + an existing username ("@admin", no leading
 * or trailing dot/dash). Everything else renders byte-identically to the
 * plain h() escape it was before. */

/** The LIKE escape the task search and the notification search already use,
 * so a literal % or _ in a query cannot turn into a wildcard scan. */
function tb_mention_escape_term(string $q): string {
    return str_replace(['|', '%', '_'], ['||', '|%', '|_'], $q);
}

/** #280: the ?page=mention_search candidates - what the autocomplete popup
 * offers while typing. Tasks match the typed text in the title or the exact
 * id (the same "non-archived, newest first" shape the relationship picker
 * searches), users match username or display name. Capped, so one keystroke
 * costs one small query and renders a popup that fits. */
function tb_mention_candidates(PDO $pdo, string $scope, string $q): array {
    $q = trim($q);
    if ($q === '') return [];
    if ($scope === 'tasks') {
        $s = $pdo->prepare("SELECT id,title FROM tasks WHERE archived_at IS NULL AND (title LIKE ? ESCAPE '|' OR id=?) ORDER BY updated_at DESC, id DESC LIMIT 8");
        $s->execute(['%' . tb_mention_escape_term($q) . '%', (int)$q]);
        return array_map(fn(array $r): array => ['value' => (string)$r['id'], 'label' => '#' . $r['id'] . ' · ' . $r['title']], $s->fetchAll());
    }
    if ($scope === 'users') {
        $s = $pdo->prepare("SELECT username,display_name FROM users WHERE username LIKE ? ESCAPE '|' OR display_name LIKE ? ESCAPE '|' ORDER BY username LIMIT 8");
        $term = '%' . tb_mention_escape_term($q) . '%';
        $s->execute([$term, $term]);
        $rows = $s->fetchAll();
        // #280 (v3): the pick completes the user's NAME - the token the
        // save-side now resolves (the reporter: "click completes the name
        // input"). A display name that names exactly one user completes by
        // name; a SHARED display name falls back to the username, so a pick
        // can never store an ambiguous token - the dropdown stays the
        // filtered chooser the reporter drew ("@Agent" lists the matching
        // users, the click completes the full name).
        $resolutions = [];
        foreach ($pdo->query('SELECT id, username, display_name FROM users')->fetchAll() as $u) {
            foreach ([(string)$u['username'], (string)$u['display_name']] as $n) {
                if ($n !== '') $resolutions[$n][(int)$u['id']] = true;
            }
        }
        return array_map(fn(array $r): array => [
            'value' => count($resolutions[$r['display_name']] ?? []) === 1 ? (string)$r['display_name'] : (string)$r['username'],
            'label' => $r['display_name'] . ' (@' . $r['username'] . ')',
        ], $rows);
    }
    return [];
}

/** #280 (v2): the one token-start boundary every text-reference parser
 * shares - the popup tokenizer's own "(^|[\s(\[])" (start of the text,
 * whitespace, or an opening bracket before the '#'/'@'). The testing round
 * proved the asymmetry matters: the popup only ever offers word-start
 * tokens, while the save-side and display-side regexes of v1 accepted a
 * mid-word 'issue#12' as a live reference - ordinary strings like
 * 'build#12' or 'x@user' silently created relations, notifications and
 * links out of prose. Both sides build their pattern from THIS fragment,
 * so the typing grammar, the save grammar and the render grammar can never
 * drift apart again. */
const TB_MENTION_TOKEN_START = '(^|[\\s(\\[])';

/** #280 (v3): the trailing guard of the @-token body - the chars that would
 * GLUE a longer name onto the matched one (word chars plus the username
 * punctuation). It reproduces the old username grammar's maximal-run
 * semantics exactly: '@p-z2', '@p-z-x' and '@p-z.' stayed plain under the
 * v1/v2 charset run and still do, while '@p-z and', '@p-z;' or "@p-z's"
 * resolved then and resolve now - a name followed by any other character
 * (space, punctuation, end of text) is the mention. */
const TB_MENTION_NAME_GUARD = '(?![0-9A-Za-z_.\\-])';

/** #280 (v3): the @-token grammar, built from the board's own user list -
 * the user's FULL NAME (display_name) now names them beside the username,
 * exactly the grammar the reporter drew ("@ needs to match to use the full
 * name", the @Agent Gyula case, with the ambiguous prefix - "@Agent matches
 * five users" - left to the popup's filtered dropdown to complete). One
 * builder, three consumers (the save-side scan, the plain-text renderer,
 * the markdown-rich renderer), so the grammars can never drift. The names
 * sort LONGEST first (a longer name wins the same position) and every map
 * keys mb_strtolower so the resolution is case-insensitive on BOTH
 * dialects - MySQL's collation resolved case-variant tokens
 * case-insensitively ever since v1, and SQLite now speaks the same grammar
 * instead of its own. No request-scoped cache on purpose: the suite shares
 * one process across per-test database resets (the know-how's
 * stale-memoization lesson), and the cost is one tiny per-call query on a
 * table that holds a board's handful of users. */
function tb_mention_user_grammar(PDO $pdo): array {
    $rows = $pdo->query('SELECT id, username, display_name FROM users ORDER BY id ASC')->fetchAll();
    $names = $idByRawName = $rawByEscapedName = [];
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        // The lower id wins a shared name (rows come id ASC): a duplicated
        // display name resolves deterministically instead of silently.
        foreach ([(string)$r['username'], (string)$r['display_name']] as $name) {
            if ($name === '') continue;
            $names[$name] = true;
            $key = mb_strtolower($name, 'UTF-8');
            if (!isset($idByRawName[$key])) $idByRawName[$key] = $id;
            // The markdown-rich renderer matches its tokens on h()-escaped
            // segments (tb_markdown escapes before it parses), so the
            // escaped form of every name carries its own lookup back to
            // the raw name for the anchor text.
            $escaped = h($name);
            if (!isset($rawByEscapedName[mb_strtolower($escaped, 'UTF-8')])) $rawByEscapedName[mb_strtolower($escaped, 'UTF-8')] = $name;
        }
    }
    $names = array_keys($names);
    usort($names, fn(string $a, string $b): int => strlen($b) <=> strlen($a));
    return ['names' => $names, 'id_by_raw_name' => $idByRawName, 'raw_by_escaped_name' => $rawByEscapedName];
}

/** #280 (v3): the @-branch regex source for a subject where the names appear
 * RAW (the save-side scan and the plain renderer) - NULL when the board has
 * no users yet (the installer's empty board: the branch simply does not
 * exist). The shared word-start boundary rides in front of the caller's
 * pattern; the capture is the matched name body, the trailing guard sits
 * OUTSIDE it. */
function tb_mention_at_names_source(array $grammar, bool $escaped = false): ?string {
    if (!$grammar['names']) return null;
    return implode('|', array_map(fn(string $n): string => preg_quote($escaped ? h($n) : $n, '/'), $grammar['names']));
}

/** #280: renders a stored comment or description: every existing #id and
 * @username token becomes its link, everything else keeps the exact h()
 * escape it always rendered. One batched lookup per call (no N+1), and the
 * links are built only from parsed digits / existing rows - never from raw
 * user text - so the output stays XSS-safe by construction. v2: a token
 * only counts where the popup could have offered it (the shared word-start
 * boundary), so hand-typed non-token text stays plain on display too. */
function tb_render_mention_text(PDO $pdo, string $text, string $userLinkMode = 'user'): string {
    // #280 (v3): the @ branch is the board's own name grammar now - the
    // full name beside the username, built by the one shared builder, so
    // the render can never drift from the save or the popup.
    $grammar = tb_mention_user_grammar($pdo);
    $atBranch = '';
    if ($namesSource = tb_mention_at_names_source($grammar)) {
        $atBranch = '|@(' . $namesSource . ')' . TB_MENTION_NAME_GUARD;
    }
    if (!preg_match_all('/' . TB_MENTION_TOKEN_START . '(#[0-9]{1,10}(?![0-9A-Za-z])' . $atBranch . ')/i', $text, $ms, PREG_OFFSET_CAPTURE)) {
        return h($text);
    }
    $taskIds = $userNames = [];
    foreach ($ms[2] as $tok) {
        if ($tok[0][0] === '#') $taskIds[(int)substr($tok[0], 1)] = true;
        else $userNames[substr($tok[0], 1)] = substr($tok[0], 1); // typed capture -> as-typed anchor text
    }
    $taskTitles = [];
    if ($taskIds) {
        $ph = implode(',', array_fill(0, count($taskIds), '?'));
        $s = $pdo->prepare("SELECT id,title FROM tasks WHERE id IN ($ph)");
        $s->execute(array_keys($taskIds));
        foreach ($s->fetchAll() as $r) $taskTitles[(int)$r['id']] = $r['title'];
    }
    $userIds = [];
    if ($userNames) {
        // The resolution is the shared map: case-insensitive on both
        // dialects, the full name beside the username.
        foreach ($userNames as $typed => $typedAgain) {
            if (isset($grammar['id_by_raw_name'][mb_strtolower($typed, 'UTF-8')])) $userIds[$typed] = $grammar['id_by_raw_name'][mb_strtolower($typed, 'UTF-8')];
        }
    }
    // Walk the matches by offset: the plain text between the tokens (the
    // boundary character included - it is prose, not part of the token)
    // keeps the exact h() escape it always rendered.
    $out = '';
    $pos = 0;
    foreach ($ms[2] as $tok) {
        $out .= h(substr($text, $pos, $tok[1] - $pos));
        if ($tok[0][0] === '#') {
            $id = (int)substr($tok[0], 1);
            $out .= isset($taskTitles[$id])
                ? tb_mention_task_link($id, (string)$taskTitles[$id])
                : h($tok[0]);
        } else {
            $name = substr($tok[0], 1);
            $out .= isset($userIds[$name])
                ? tb_mention_user_link((int)$userIds[$name], $name, $userLinkMode)
                : h($tok[0]);
        }
        $pos = $tok[1] + strlen($tok[0]);
    }
    $out .= h(substr($text, $pos));
    return $out;
}

/** #280/#291: the two mention link shapes, one definition each - the plain
 * mention renderer and the markdown-rich description renderer both emit the
 * exact same markup (the E2E pins assert the full anchor, byte for byte). */
function tb_mention_task_link(int $id, string $title): string {
    return '<a class="fw-semibold text-decoration-none" href="?page=task&id=' . $id . '" title="' . h($title) . '">#' . $id . '</a>';
}
function tb_mention_user_link(int $id, string $name, string $mode = 'user'): string {
    // #166: inside the messenger the mention opens the conversation with
    // that person (?page=messages&u=ID) - every messenger viewer can follow
    // it, while the user page is admin-only. The default keeps the
    // #280/#291 user-page shape the task pages render.
    $href = $mode === 'messages' ? '?page=messages&u=' . $id : '?page=user&id=' . $id;
    return '<a class="text-decoration-none" href="' . $href . '">@' . h($name) . '</a>';
}

/* #291: markdown for description fields. Every entity that carries a
 * description (tasks, projects, workflows, departments, templates and the
 * know-how documents) now renders it as formatted markdown, and every
 * create/edit form upgrades the description textarea with a formatting
 * toolbar and a live preview. The renderer is deliberately conservative:
 * the raw text is h()-escaped BEFORE Parsedown ever sees it, so raw HTML in
 * a description can never survive as markup (it renders as literal text the
 * way the plain renderer always showed it); Parsedown's own safe mode stays
 * on as defense in depth; and every rendered href/src goes through a scheme
 * whitelist, so javascript:/data:/vbscript: links become plain anchors.
 * Descriptions render on shared pages - every viewer sees every
 * description - so the server render, not the editor's client preview, is
 * the canonical, sanitized one. */

/** The shared Parsedown instance. The $GLOBALS idiom, not a function-level
 * static: the suite shares one PHP process across per-test database resets,
 * and a request-scoped cache is exactly the lifetime this wants. */
function tb_parsedown(): Parsedown {
    if (!isset($GLOBALS['tb_parsedown'])) {
        $parsedown = new Parsedown();
        $parsedown->setSafeMode(true);
        $GLOBALS['tb_parsedown'] = $parsedown;
    }
    return $GLOBALS['tb_parsedown'];
}

/** The URL scheme whitelist applied to every rendered href/src. A relative
 * URL (no scheme) and the known safe schemes pass; anything else - the
 * script-bearing schemes first of all - collapses to a plain '#' anchor.
 * Parsedown 1.7.4 also percent-encodes the colon of an unknown scheme, so
 * the two layers are independent defenses. */
function tb_markdown_safe_urls(string $html): string {
    $filtered = preg_replace_callback('/(href|src)="([^"]*)"/i', function (array $m): string {
        // Parsedown 1.7.4 percent-encodes the colon of an unknown scheme
        // ("javascript%3A..."), so the scheme check runs on the DECODED url:
        // anything the browser could ever read as a script-bearing scheme
        // collapses to '#', while relative urls and the safe schemes pass.
        $decoded = urldecode($m[2]);
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $decoded, $scheme)
            && !in_array(strtolower($scheme[1]), ['http', 'https', 'mailto', 'ftp', 'ftps', 'tel'], true)) {
            return $m[1] . '="#"';
        }
        return $m[0];
    }, $html);
    return $filtered ?? $html;
}

/** Block markdown for the view pages (task/project/know-how descriptions).
 * The text rides inside the same .prewrap wrapper it always had: Parsedown
 * keeps the soft line breaks in the source and pre-wrap keeps them visible,
 * so the "line breaks are kept" contract the know-hows shipped under stays
 * true while headings, lists, quotes, code and emphasis now render. */
function tb_markdown(?string $text): string {
    $raw = (string)$text;
    if (trim($raw) === '') return '';
    return tb_markdown_safe_urls(tb_parsedown()->text(h($raw)));
}

/** Inline markdown for the list-page previews: Parsedown's line() renders
 * the inline spans (bold, italic, code, links) but never a block element,
 * so a description that starts with a heading or a list cannot break the
 * list row's markup. */
function tb_markdown_inline(?string $text): string {
    $raw = (string)$text;
    if (trim($raw) === '') return '';
    return tb_markdown_safe_urls(tb_parsedown()->line(h($raw)));
}

/** #291: the task description renderer - markdown WITH the #280 reference
 * grammar composed on top. The flow: h()-escape the raw text, Parsedown
 * renders the markdown (the '#123' / '@name' tokens are no markdown syntax
 * and survive the parse verbatim), then the known tokens get their mention
 * links applied on the text segments only - the tag-passing split keeps the
 * rewrite out of attribute values, so a markdown link whose URL is '#123'
 * stays an anchor and a mention stays a mention. Unknown tokens stay plain
 * text exactly like the plain renderer leaves them. */
function tb_render_rich_text(PDO $pdo, ?string $text): string {
    $html = tb_markdown((string)$text);
    if ($html === '') return '';
    $segments = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($segments === false || count($segments) === 1) return $html;

    $taskIds = $userNames = [];
    // #280 (v3): the @ branch is the board's own name grammar in its
    // ESCAPED form - tb_markdown h()-escapes before it parses, so a display
    // name with a special char ("O'Brien") survives in the segment as
    // "O&#039;Brien" and the alternation must speak that form; the map
    // carries each escaped capture back to the raw name for the anchor.
    $grammar = tb_mention_user_grammar($pdo);
    $atBranch = '';
    if ($namesSource = tb_mention_at_names_source($grammar, true)) {
        $atBranch = '|@(' . $namesSource . ')' . TB_MENTION_NAME_GUARD;
    }
    $tokenPattern = '/' . TB_MENTION_TOKEN_START . '((#[0-9]{1,10}(?![0-9A-Za-z])' . $atBranch . '))/i';
    foreach ($segments as $i => $segment) {
        if ($i % 2 === 1) continue; // a tag: attribute values never get rewritten
        if (!preg_match_all($tokenPattern, $segment, $m)) continue; // token = group 2 (the boundary group 1 matches the shared word-start rule)
        foreach ($m[2] as $token) { // token = group 2: the shared boundary (group 1) rides along
            if ($token[0] === '#') $taskIds[(int)substr($token, 1)] = true;
            else $userNames[mb_strtolower(substr($token, 1), 'UTF-8')] = true;
        }
    }
    if (!$taskIds && !$userNames) return $html;

    $taskTitles = $userIds = [];
    if ($taskIds) {
        $ph = implode(',', array_fill(0, count($taskIds), '?'));
        $s = $pdo->prepare("SELECT id,title FROM tasks WHERE id IN ($ph)");
        $s->execute(array_keys($taskIds));
        foreach ($s->fetchAll() as $r) $taskTitles[(int)$r['id']] = $r['title'];
    }
    if ($userNames) {
        // The resolution is the shared grammar: the ESCAPED capture maps
        // back to the raw name (the anchor must not double-escape) and the
        // raw name to the user id, case-insensitive on both dialects.
        foreach ($userNames as $escapedKey => $unused) {
            $raw = $grammar['raw_by_escaped_name'][$escapedKey] ?? null;
            if ($raw === null) continue;
            $id = $grammar['id_by_raw_name'][mb_strtolower($raw, 'UTF-8')] ?? null;
            if ($id !== null) $userIds[$escapedKey] = ['id' => (int)$id, 'name' => $raw];
        }
    }

    $out = '';
    foreach ($segments as $i => $segment) {
        if ($i % 2 === 1 || !preg_match_all($tokenPattern, $segment, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            $out .= $segment; // a tag, or a text segment without tokens, rides as-is
            continue;
        }
        // PREG_OFFSET_CAPTURE positions are byte offsets, same basis substr uses.
        $cursor = 0;
        foreach ($m as $set) {
            $boundary = $set[1][0]; // the word-start character itself (empty at segment start) - re-emitted as prose
            $token = $set[2][0];
            $pos = $set[2][1];
            $out .= substr($segment, $cursor, $pos - $cursor) . $boundary;
            if ($token[0] === '#') {
                $id = (int)substr($token, 1);
                $out .= isset($taskTitles[$id]) ? tb_mention_task_link($id, (string)$taskTitles[$id]) : $token;
            } else {
                $u = $userIds[mb_strtolower(substr($token, 1), 'UTF-8')] ?? null;
                $out .= $u !== null ? tb_mention_user_link((int)$u['id'], (string)$u['name']) : $token;
            }
            $cursor = $pos + strlen($token);
        }
        $out .= substr($segment, $cursor);
    }
    return $out;
}

/** #291: the create/edit forms call this once where their description
 * textarea renders; the page footer emits the shared editor assets only on
 * a page that actually carries a markdown textarea (the marked.js CDN and
 * the toolbar script ride no other page). */
function tb_markdown_editor_request(): void {
    $GLOBALS['tb_markdown_editor'] = true;
}

/** #291: the shared markdown editor assets - ONE toolbar script for every
 * textarea that carries data-tb-markdown, no hand-rolled parser anywhere:
 * the toolbar only wraps the selection / inserts markdown at the caret, the
 * server render above is the canonical formatting engine, and the preview
 * is the marked CDN build the page already shares its Bootstrap origin
 * with. The toolbar keeps the focus where it is: each button takes the
 * press on mousedown with the default prevented, so the textarea keeps both
 * the focus and the caret while setRangeText replaces the selection - the
 * #237 page-wide "the script never moves the focus" contract holds on the
 * new editor too (pinned on the form pages). Without JS nothing renders and
 * the plain textarea stays the plain textarea. */
function tb_markdown_editor_assets(): string {
    $css = '.tb-md-toolbar{gap:.25rem}.tb-md-toolbar .btn{--bs-btn-padding-y:.15rem;--bs-btn-padding-x:.5rem;font-size:.8rem}.tb-md-preview{min-height:2.5rem}.tb-md-preview p:last-child,.tb-md-preview ul:last-child,.tb-md-preview ol:last-child{margin-bottom:0}';
    $js = <<<'HTML'
(function(){
'use strict';
var ACTIONS=[
 ['B','bold','**','**','Bold - **text**'],
 ['I','italic','*','*','Italic - *text*'],
 ['S','strike','~~','~~','Strikethrough - ~~text~~'],
 ['Code','code','`','`','Inline code - `code`'],
 ['Link','label','[','](https://example.com)','Link - [label](url)'],
 ['List','','','\n- item','Bullet list'],
 ['Numbered','','','\n1. item','Numbered list'],
 ['Quote','','','\n> ','Quote'],
 ['Heading','','','\n## ','Heading']
];
function build(ta){
  if (ta.getAttribute('data-tb-md-ready')) return;
  ta.setAttribute('data-tb-md-ready','1');
  var bar=document.createElement('div');
  bar.className='btn-group btn-group-sm flex-wrap mb-1 tb-md-toolbar';
  bar.setAttribute('role','toolbar');
  bar.setAttribute('aria-label','Markdown formatting');
  var out=document.createElement('div');
  out.className='border rounded p-2 mb-2 bg-body-tertiary tb-md-preview';
  out.hidden=true;
  ACTIONS.forEach(function(a){
    var b=document.createElement('button');
    b.type='button';
    b.className='btn btn-outline-secondary';
    b.title=a[4];
    b.setAttribute('aria-label',a[4]);
    b.textContent=a[0];
    // The focus never moves: the press is taken on mousedown with the
    // default prevented, so the textarea keeps the focus and the caret and
    // the replacement lands exactly where the user is typing.
    b.addEventListener('mousedown',function(ev){ ev.preventDefault(); });
    b.addEventListener('click',function(){
      var s=ta.selectionStart||0, end=ta.selectionEnd||0;
      var sel=ta.value.slice(s,end);
      ta.setRangeText(a[2]+(sel||a[1])+a[3], s, end, 'end');
      ta.dispatchEvent(new Event('input',{bubbles:true}));
    });
    bar.appendChild(b);
  });
  var pv=document.createElement('button');
  pv.type='button';
  pv.className='btn btn-outline-secondary';
  pv.title='Toggle between the markdown source and a formatted preview';
  pv.textContent='Preview';
  pv.addEventListener('click',function(){
    if (out.hidden){
      if (window.marked && window.marked.parse){ out.innerHTML=window.marked.parse(ta.value); }
      else { out.textContent=ta.value; } // no CDN: the raw markdown shows as plain text, never as rendered HTML
      out.hidden=false; ta.hidden=true; pv.textContent='Edit';
    } else {
      out.hidden=true; ta.hidden=false; pv.textContent='Preview';
    }
  });
  bar.appendChild(pv);
  ta.parentNode.insertBefore(bar,ta);
  ta.parentNode.insertBefore(out,ta);
}
var areas=document.querySelectorAll('textarea[data-tb-markdown]');
for(var i=0;i<areas.length;i++) build(areas[i]);
})();
HTML;
    return '<style>/* #291: the markdown toolbar, page-scoped so the shared header stylesheet stays untouched. */' . $css . '</style>'
        . '<script src="https://cdn.jsdelivr.net/npm/marked@12.0.2/lib/marked.umd.min.js"></script>'
        . '<script>' . $js . '</script>';
}

/** #280: the save-side of the reference grammar. Called after a comment or a
 * description save committed its own history row ($historyId = that row's
 * id, so a mention notification opens the very entry that mentioned you):
 * every #id reference becomes a relates_to link (idempotent, self-refs and
 * unknown ids refused, audit without an extra ping via the notification-free
 * history_change row) and every @reference gets the mentioned user
 * a notification - minus the actor (never pinged for their own text) and
 * minus whoever the save's own event row already pinged (the assignees), so
 * one save pings a person at most once. Returns nothing; the writes ride the
 * caller's already-committed save. v2: the reference scan applies the SAME
 * word-start boundary the popup tokenizer uses (TB_MENTION_TOKEN_START), so
 * a mid-word 'issue#12' or 'x@user' creates no relation, no notification -
 * exactly the strings the typing layer never offered. v3: the @ scan speaks
 * the board's own name grammar (tb_mention_user_grammar) - the user's FULL
 * NAME beside the username, case-insensitive on both dialects, deduped by
 * user id so one user named by two shapes in one save pings once. */
function tb_task_text_apply_references(PDO $pdo, int $taskId, string $body, int $historyId): void {
    $taskIds = [];
    $mentionIds = []; // unique user id => true (a user named by two shapes pings once)
    if (preg_match_all('/' . TB_MENTION_TOKEN_START . '#([0-9]{1,10})(?![0-9A-Za-z])/', $body, $m)) $taskIds = array_values(array_unique(array_map('intval', $m[2])));
    // #280 (v3): the @ scan speaks the board's own name grammar - the full
    // name beside the username, built by the one shared builder so the save
    // can never drift from the popup and the renderers. The resolution is
    // the shared id map (case-insensitive on both dialects), deduped by
    // USER id: '@p-z and @P-Z' - or a username and its display name - is
    // one mention of one user, not two.
    $grammar = tb_mention_user_grammar($pdo);
    if ($namesSource = tb_mention_at_names_source($grammar)) {
        if (preg_match_all('/' . TB_MENTION_TOKEN_START . '@(' . $namesSource . ')' . TB_MENTION_NAME_GUARD . '/i', $body, $m)) {
            foreach (array_unique($m[2]) as $typed) {
                $id = $grammar['id_by_raw_name'][mb_strtolower($typed, 'UTF-8')] ?? null;
                if ($id !== null) $mentionIds[(int)$id] = true;
            }
        }
    }

    foreach ($taskIds as $other) {
        if ($other === $taskId || !task_exists($pdo, $other)) continue;
        // Portable check-then-insert (the helper layer must run on both the
        // production MySQL and the suite's SQLite, so no INSERT IGNORE here):
        // a re-comment with the same reference writes nothing the second time.
        // #298 (1): a reverse relates_to row is the same duplicate the manual
        // picker refuses - the automatic link skips it silently (no audit
        // noise for an automatic write), one link still covers both tasks.
        $chk = $pdo->prepare('SELECT 1 FROM task_links WHERE link_type=? AND ((task_id=? AND related_task_id=?) OR (task_id=? AND related_task_id=?))');
        $chk->execute(['relates_to', $taskId, $other, $other, $taskId]);
        if ($chk->fetchColumn()) continue;
        $pdo->prepare('INSERT INTO task_links(task_id,related_task_id,link_type) VALUES(?,?,?)')->execute([$taskId, $other, 'relates_to']);
        history_change($pdo, $taskId, 'relationship', 'Relationship added (from text reference)', '—', 'relates_to task #' . $other);
    }

    if (!$mentionIds) return;
    // The save's own event row already notified the task's assignees with
    // this history id - they must not get a second row for the same save.
    $already = $pdo->prepare('SELECT user_id FROM notifications WHERE history_id=?');
    $already->execute([$historyId]);
    $pinged = array_map('intval', array_column($already->fetchAll(), 'user_id'));
    $actor = (int)(user()['id'] ?? 0);
    // The event names WHO did the mentioning - the actor, never the mentioned
    // user (the live gesture test caught exactly that mixup: the row names
    // the person whose save carried the reference).
    $actorName = (string)(user()['display_name'] ?? 'unknown');
    $ins = $pdo->prepare('INSERT INTO notifications(user_id,task_id,history_id,event,created_at) VALUES(?,?,?,?,?)');
    foreach (array_keys($mentionIds) as $uid) {
        if ($uid === $actor || in_array($uid, $pinged, true)) continue;
        $ins->execute([$uid, $taskId, $historyId, tb_excerpt('Mentioned by ' . $actorName, 100), time()]);
    }
}

/** #280: the comment/description autocomplete emitter - ONE shared script for
 * every textarea that carries references ("whenever other people can see the
 * text I am intended to leave"). A '#' or '@' token at the caret opens the
 * ?page=mention_search popup under the textarea (custom listbox, the #237
 * pattern: the focus never leaves the textarea, ArrowUp/Down + Enter pick,
 * mouse picks on mousedown, Escape closes, no native popup owns the
 * keyboard); a pick replaces the typed partial before the caret with the
 * full token. Without JS nothing changes - the plain textarea stays the
 * plain textarea. $selectorsJson is a JSON array of CSS selectors naming the
 * textareas of the page that emits it. */
function tb_mention_complete_script(string $selectorsJson): string {
    $css = '/* #280: the mention popup is page-scoped so the shared header stylesheet stays untouched. [hidden] is restated because Bootstrap\'s .list-group display:flex would beat the UA\'s [hidden]{display:none} */.tb-mention-wrap{position:relative}.tb-mention-list{position:absolute;z-index:1050;left:0;right:0;max-height:280px;overflow-y:auto;box-shadow:0 .5rem 1rem rgba(0,0,0,.175)}.tb-mention-list[hidden]{display:none}.tb-mention-item{cursor:pointer}.tb-mention-item.active{color:var(--bs-white,#fff);background:var(--bs-primary,#0d6efd);border-color:var(--bs-primary,#0d6efd)}';
    $js = <<<HTML
(function(){
'use strict';
var SELECTORS = {$selectorsJson};
function wrap(ta){
  if (ta.parentNode && ta.parentNode.className && ta.parentNode.className.indexOf('tb-mention-wrap') >= 0) return ta.parentNode;
  var w=document.createElement('div'); w.className='tb-mention-wrap';
  ta.parentNode.insertBefore(w,ta); w.appendChild(ta);
  return w;
}
function tokenAt(ta){
  var pos=ta.selectionStart||0, before=ta.value.slice(0,pos);
  // The popup searches as you type: the partial after '#' or '@' runs to
  // the caret and may span SPACES - a display name ('Agent Gyula') and a
  // task title hold them, and the reporter's flow types the partial name
  // ('@Agent') and completes it from the filtered dropdown. The partial
  // stops at a newline or another '@'. The pick replaces the whole partial
  // with the canonical token - '#12' / '@Agent Gyula' - which is the shape
  // the save path parses into links and notifications (the @ token matches
  // the user's FULL NAME beside the username since #280 v3).
  var m=before.match(/(^|[\\s(\\[])([#@])([^@\\n]{0,60})$/);
  // start points AT the '#'/'@' symbol, so the pick replaces the symbol plus
  // the whole typed partial with the canonical token.
  return m ? {kind:m[2], partial:m[3], start:before.length-m[3].length-1} : null;
}
function init(ta){
  var w=wrap(ta);
  var list=document.createElement('div');
  list.className='list-group tb-mention-list';
  list.setAttribute('role','listbox');
  list.hidden=true;
  w.appendChild(list);
  var hint=document.createElement('div');
  hint.className='form-text small';
  hint.setAttribute('aria-live','polite');
  hint.hidden=true;
  w.appendChild(hint);
  var items=[], active=-1, timer=null, seq=0;
  function close(){
    list.hidden=true; hint.hidden=true; items=[]; active=-1; seq++;
    ta.setAttribute('aria-expanded','false');
  }
  function paint(){
    items.forEach(function(li,i){ li.classList.toggle('active', i===active); });
  }
  function pick(i){
    var it=items[i]; if(!it) return;
    var v=it.getAttribute('data-value');
    var t=tokenAt(ta); if(!t){ close(); return; }
    var rep = t.kind==='#' ? '#'+v+' ' : '@'+v+' ';
    var pos=ta.selectionStart||0;
    ta.value = ta.value.slice(0,t.start) + rep + ta.value.slice(pos);
    var caret=t.start+rep.length;
    ta.setSelectionRange(caret,caret);
    // No focus() here on purpose - the focus never left the textarea (the
    // keyboard flow never moved it, the mousedown pick preventDefaults the
    // focus shift), so every keystroke keeps flowing into the same text.
    // The #237 page-wide "the script never moves the focus" pin stays true.
    close();
  }
  function render(rows){
    list.innerHTML=''; items=[];
    rows.forEach(function(r){
      var li=document.createElement('button');
      li.type='button';
      li.className='list-group-item list-group-item-action tb-mention-item';
      li.setAttribute('role','option');
      li.setAttribute('data-value', r.value);
      li.textContent=r.label;
      li.addEventListener('mousedown', function(e){ e.preventDefault(); pick(items.indexOf(li)); });
      list.appendChild(li); items.push(li);
    });
    if(!items.length){
      var none=document.createElement('div');
      none.className='list-group-item tb-mention-item disabled';
      none.textContent='No matches';
      list.appendChild(none);
    }
    active=items.length?0:-1; paint();
    list.hidden=false; hint.hidden=false;
    hint.textContent = rows.length ? 'Enter picks, arrows move, Esc closes.' : '';
    ta.setAttribute('aria-expanded','true');
  }
  function search(tok){
    var my=++seq;
    var url='?page=mention_search&scope='+(tok.kind==='#'?'tasks':'users')+'&q='+encodeURIComponent(tok.partial);
    fetch(url,{credentials:'same-origin'})
      .then(function(r){ return r.ok ? r.json() : null; })
      .then(function(d){ if(!d || my!==seq) return; render(d.results||[]); })
      .catch(function(){});
  }
  function onedit(){
    var tok=tokenAt(ta);
    if(!tok || tok.partial.length<1){ close(); return; }
    if(timer) clearTimeout(timer);
    timer=setTimeout(function(){ search(tok); },120);
  }
  ta.addEventListener('input', onedit);
  ta.addEventListener('keyup', function(e){
    if(list.hidden) return;
    if(e.key==='ArrowDown'){ active=Math.min(active+1,items.length-1); paint(); e.preventDefault(); }
    else if(e.key==='ArrowUp'){ active=Math.max(active-1,0); paint(); e.preventDefault(); }
    else if(e.key==='Enter'){ if(active>=0){ pick(active); e.preventDefault(); } }
    else if(e.key==='Escape'){ close(); }
  });
  ta.addEventListener('keydown', function(e){
    if(list.hidden) return;
    if(e.key==='ArrowDown'||e.key==='ArrowUp') e.preventDefault();
    else if(e.key==='Enter' && active>=0) e.preventDefault();
  });
  ta.addEventListener('blur', function(){ setTimeout(close,150); });
  window.addEventListener('scroll', close, true);
  window.addEventListener('resize', close);
}
SELECTORS.forEach(function(sel){
  document.querySelectorAll(sel).forEach(init);
});
})();
HTML;
    return '<style>' . $css . '</style><script>' . $js . '</script>';
}


/** Status instructions (#218): the how-to text the assignees of a task holding
 * this status follow. Normalizes the form field: null means "not submitted"
 * (the caller skips the column - the statuses page's inline forms never carry
 * it, so a row save there can never wipe the stored text), a trimmed string
 * (possibly empty) means "set to exactly this" - an empty string clears. */
function tb_status_instructions_from_form(string|null $raw): ?string {
    return $raw === null ? null : trim((string)$raw);
}

/** Status instructions (#218): renders the stored text for the list surfaces
 * (the Edit Workflow page's instructions column): the full text, line breaks
 * kept; a dash when the status carries none, so the column never collapses. */
function tb_status_instructions_cell(array $status): string {
    $text = trim((string)($status['instructions'] ?? ''));
    return $text !== ''
        ? '<div class="prewrap small">' . h($text) . '</div>'
        : '<span class="muted">&mdash;</span>';
}

/** Know-hows (#53): the first $max characters of a text for the list excerpt,
 * UTF-8 safe without requiring ext-mbstring (preg /u first, byte fallback). */
function tb_excerpt(string $text, int $max = 140): string {
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    if ($text === '' || tb_char_length($text) <= $max) return $text;
    if (preg_match('/^.{0,' . $max . '}/us', $text, $m) === 1) return trim((string)$m[0]) . '…';
    return substr($text, 0, $max) . '…';
}

/*
 * Pagination window (#142): the shared math for the long per-ticket lists -
 * the task page's comments and the per-ticket history list. One rule for
 * every consumer: a FIXED page size, the LATEST page by default when the
 * request carries no page number (the reader lands on the newest entries),
 * and every junk request clamps into [1, pages] instead of erroring - a
 * page beyond the end shows the last page, zero or negative shows the
 * first, the same clamping the other lists already answer with.
 */

/** The page window for a list of $total rows at $perPage rows per page.
 * $requested is the raw ?p value (null when absent). $latestDefault picks
 * the default landing page for a request without ?p: true lands on the
 * LAST page (an oldest-first list - the comments - so the reader sees the
 * newest entries), false lands on page 1 (a newest-first list - the
 * history - which already leads with its newest entry). Returns the
 * 1-based page, the total page count (at least 1 - an empty list is one
 * empty page), the 0-based SQL OFFSET and the effective per-page size. */
function tb_paged_window(int $total, int $perPage, ?int $requested, bool $latestDefault = true): array {
    if ($perPage < 1) $perPage = 1;
    $pages = max(1, (int)ceil($total / $perPage));
    if ($requested === null) {
        $page = $latestDefault ? $pages : 1; // the newest entries by default (#142)
    } else {
        $page = min(max(1, $requested), $pages);
    }
    return ['page' => $page, 'pages' => $pages, 'offset' => ($page - 1) * $perPage, 'limit' => $perPage];
}

/*
 * Status colours (#42): administrators can give every task status an optional
 * #RRGGBB colour on its status edit page. The colour renders on every
 * status badge of the board (task list, task/project/archive pages); NULL
 * keeps the default badge look the board has always had.
 */

/** The validation message for a posted status colour, or null when it is
 * usable. Empty means "no colour" and is always valid. */
function tb_status_color_validation_error(?string $raw): ?string {
    if (trim((string)$raw) === '') return null;
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', trim((string)$raw))) {
        return 'Status colour must be a #RRGGBB hex value, or empty for the default look.';
    }
    return null;
}

/** A validated colour, normalized for storage: lowercase #rrggbb, or NULL for
 * "no colour". Only call this after tb_status_color_validation_error() passed. */
function tb_status_color_normalized(?string $raw): ?string {
    $raw = strtolower(trim((string)$raw));
    return $raw === '' ? null : $raw;
}

/** True when the string is a well-formed #rrggbb colour. Used defensively at
 * render time, so a tampered or legacy row value falls back to the default
 * badge instead of producing markup. */
function tb_status_color_is_valid(?string $raw): bool {
    return $raw !== null && preg_match('/^#[0-9a-fA-F]{6}$/', $raw) === 1;
}

/** Readable text colour for a #rrggbb background: near-black on light fills,
 * white on dark ones, from the WCAG relative luminance of the fill. */
function tb_status_text_color(string $hex): string {
    $lum = 0.2126 * hexdec(substr($hex, 1, 2)) / 255
         + 0.7152 * hexdec(substr($hex, 3, 2)) / 255
         + 0.0722 * hexdec(substr($hex, 5, 2)) / 255;
    return $lum > 0.6 ? '#1a1a1a' : '#ffffff';
}

/** The per-status instructions map (#218 v2): status name -> the stored
 * instructions, for the statuses that carry any. Loaded ONCE per request on
 * the first badge render and memoized in $GLOBALS - the same request-scoped
 * idiom the board already uses (#196 TB_STATUS_SAVE_ERROR, #64 badges) - so
 * every badge of the board can carry the instructions in its tooltip with
 * one small query per page render (no N+1) and no cross-request staleness:
 * the POST handlers change instructions before any render happens on the
 * next request, and each test boots a fresh database. */
function tb_status_instructions_map(PDO $pdo): array {
    if (array_key_exists('TB_STATUS_INSTRUCTIONS_MAP', $GLOBALS)) {
        return $GLOBALS['TB_STATUS_INSTRUCTIONS_MAP'];
    }
    $rows = $pdo->query("SELECT name, instructions FROM statuses WHERE instructions IS NOT NULL AND instructions <> ''")->fetchAll(PDO::FETCH_KEY_PAIR);
    return $GLOBALS['TB_STATUS_INSTRUCTIONS_MAP'] = is_array($rows) ? $rows : [];
}

/** The per-status-id instructions map (#73): status id -> the stored
 * instructions, the id-keyed twin of tb_status_instructions_map. Status
 * names are unique per workflow only (#294), so two workflows may both hold
 * "FEEDBACK" as two distinct rows with two distinct how-to texts - the
 * name-keyed map collapses them into one entry (whichever same-named row
 * won FETCH_KEY_PAIR rode every same-named column, so the Implementation
 * board's deprecated exit words rendered on columns whose own row carries
 * the corrected text). A kanban column IS one specific row, so its lookup
 * key is that row's id; the classic board shows every workflow's rows side
 * by side and each of them keeps its own text here too. One query per
 * request, memoized in $GLOBALS under its own key exactly like the
 * name-keyed map (no N+1, no cross-request staleness - each test boots a
 * fresh database). The keys are normalized to strings so the SQLite and
 * MySQL drivers' int/string id fetches index the same map. */
function tb_status_instructions_map_by_id(PDO $pdo): array {
    if (array_key_exists('TB_STATUS_INSTRUCTIONS_MAP_BY_ID', $GLOBALS)) {
        return $GLOBALS['TB_STATUS_INSTRUCTIONS_MAP_BY_ID'];
    }
    $rows = $pdo->query("SELECT id, instructions FROM statuses WHERE instructions IS NOT NULL AND instructions <> ''")->fetchAll(PDO::FETCH_KEY_PAIR);
    $map = [];
    foreach (is_array($rows) ? $rows : [] as $id => $instructions) $map[(string)$id] = (string)$instructions;
    return $GLOBALS['TB_STATUS_INSTRUCTIONS_MAP_BY_ID'] = $map;
}

/** The badge markup for a status name and its optional colour. Without a
 * colour this renders the configured default status colour (#230, gray on a
 * fresh board) exactly like a stored colour would render, so every uncoloured
 * status on the board follows the one setting; when the default is disabled
 * in settings this falls back to the markup the board has always used. The
 * name is escaped; every colour passed the strict #rrggbb check before it can
 * reach the style attribute.
 * #218 v2: when the caller passes the PDO handle, the status's instructions
 * (if it carries any) ride in the badge's title attribute - "everywhere when
 * the page shows this status in the tooltip we would like to see the
 * instructions". The lookup is one map per request (see
 * tb_status_instructions_map), the title renders for both the coloured and
 * the default badge shape, and a status without instructions keeps the
 * exact markup it always rendered (no empty-tooltip noise).
 * #8: the kanban column header is the one deliberate exception - its header
 * badge passes null and the instructions ride tb_kanban_column_help()
 * instead, because a native title tooltip is hover-only (unreachable on
 * touch, unclosable by keyboard) and the column header is the surface the
 * workflow how-to lives on. Every other surface keeps the title attribute. */
function tb_status_badge(string $name, ?string $color, ?PDO $pdo = null): string {
    $tip = '';
    if ($pdo !== null) {
        $instructions = tb_status_instructions_map($pdo)[$name] ?? '';
        if ($instructions !== '') {
            $tip = ' title="' . h('Instructions: ' . $instructions) . '"';
        }
    }
    if (!tb_status_color_is_valid($color)) {
        $default = tb_status_default_color_current();
        if (tb_status_color_is_valid($default)) {
            $default = strtolower($default);
            return '<span class="badge border"' . $tip . ' style="background-color:' . $default . ';color:' . tb_status_text_color($default) . '">' . h($name) . '</span>';
        }
        return '<span class="badge text-bg-light border"' . $tip . '>' . h($name) . '</span>';
    }
    $color = strtolower($color);
    return '<span class="badge border"' . $tip . ' style="background-color:' . $color . ';color:' . tb_status_text_color($color) . '">' . h($name) . '</span>';
}

/** #145: the per-column stray counts for the kanban board - for each RENDERED
 * status id, how many live (non-archived) tasks of that status sit OUTSIDE the
 * picked workflows (workflow NULL or foreign to the picked set). These are the
 * tasks that count in the status's live total (the #229 completeness read)
 * but render in no column of a workflow-scoped board, silently hiding that
 * column's reorder arrows. User-filter incompleteness (a search, project or
 * assignee pick hiding in-scope cards) is deliberately NOT counted here - the
 * #132 disposition keeps that class silent by design; this query answers
 * workflow-scoping misses only. No new endpoint, no schema change: the caller
 * runs this in the existing render path and ships the list as a JSON island.
 * Returns a list of {status_id, count} maps, status ids ascending; a board
 * whose columns are complete returns an empty list (the client renders no
 * toast markup at all then). */
function tb_kanban_stray_counts(PDO $pdo, array $statusIds, array $workflowIds): array
{
    $statusIds = array_values(array_unique(array_filter(array_map('intval', $statusIds))));
    $workflowIds = array_values(array_unique(array_filter(array_map('intval', $workflowIds))));
    if (!$statusIds || !$workflowIds) return [];
    $sql = 'SELECT t.status_id, COUNT(*) c FROM tasks t WHERE t.archived_at IS NULL'
        . ' AND t.status_id IN (' . implode(',', array_fill(0, count($statusIds), '?')) . ')'
        . ' AND (t.workflow_id IS NULL OR t.workflow_id NOT IN (' . implode(',', array_fill(0, count($workflowIds), '?')) . '))'
        . ' GROUP BY t.status_id ORDER BY t.status_id';
    $s = $pdo->prepare($sql);
    $s->execute(array_merge($statusIds, $workflowIds));
    $out = [];
    foreach ($s->fetchAll() as $row) {
        $out[] = ['status_id' => (int)$row['status_id'], 'count' => (int)$row['c']];
    }
    return $out;
}

/** The kanban column header's instructions carrier (#8): the shared tb_help()
 * "?" icon, so the workflow how-to that used to live in the header badge's
 * hover-only title attribute becomes reachable the way every other help on
 * the board is - hover, keyboard focus and click/tap, Escape and outside
 * click close (the render_footer init wires every .tb-help icon). The content
 * is never re-typed per column: it reads the same tb_status_instructions_map
 * the badge tooltips read (one source, the statuses table - DRY), and a
 * status without instructions renders no icon at all, exactly like the badge
 * keeps its clean markup. The instructions are plain text, but the native
 * title kept their line breaks and the tooltip must too, so the text rides
 * the html form's hidden .tb-help-content child (every line h()-escaped
 * here, the only markup the helper itself adds is the <br> between lines -
 * bootstrap's sanitizer allowlist includes br) with the same "Instructions: "
 * prefix the badge tooltip carries. The header renders badge (without the
 * tip) + this icon side by side, one component per column, nothing else.
 * #73: the column's instructions are looked up by the STATUS ROW ID when the
 * caller passes it (the kanban render does): the column is one specific
 * status row, and the name-keyed map cannot tell two same-named rows on
 * different workflows apart - the Implementation board's FEEDBACK column
 * rendered the Refinement workflow's REFINED-exit text because that row won
 * the name map. The id-keyed lookup renders the row's own stored text; the
 * name-keyed fallback stays for the callers that only know the name (the
 * pre-#73 behaviour, names being unique per workflow since #294). */
function tb_kanban_column_help(PDO $pdo, string $name, ?int $statusId = null): string {
    $instructions = $statusId !== null
        ? (tb_status_instructions_map_by_id($pdo)[(string)$statusId] ?? '')
        : (tb_status_instructions_map($pdo)[$name] ?? '');
    if ($instructions === '') {
        return '';
    }
    $lines = [];
    foreach (preg_split('/\r\n|\r|\n/', $instructions) as $line) {
        $lines[] = h($line);
    }
    return tb_help('Instructions: ' . implode('<br>', $lines), true);
}

// ---- Ticket type (#299) ------------------------------------------------------
//
// 'development' vs 'release_patch' persisted per task, picked on the create
// and edit forms and rendered as the amber "Release patch" badge on the task
// list row, the kanban card and the task page - the whole agent workflow on
// this board runs under a standing instruction (development-type tickets
// only, NO release patch tickets) and a one-glance type marker makes that
// instruction checkable without reading title prefixes. A NULL type marks a
// legacy row created before the field existed: the badge falls back to the
// exact 'Release patch - ' title prefix those tickets carry, so the release
// tickets already on the board badge without a data migration.

const TB_TICKET_TYPE_DEVELOPMENT = 'development';
const TB_TICKET_TYPE_RELEASE = 'release_patch';

/** Normalizes the task form's ticket type input (#299): an empty submission
 * keeps the current value - create falls back to 'development', an edit
 * keeps the stored one (NULL included - the #218 discipline: a save that
 * does not carry the field can never wipe it) - and anything else must be
 * one of the two canonical types, so a hand-crafted POST cannot store
 * anything else. */
function tb_ticket_type_from_request(string $raw, ?string $fallback): ?string {
    $raw = trim($raw);
    if ($raw === '') return $fallback;
    if ($raw === TB_TICKET_TYPE_DEVELOPMENT || $raw === TB_TICKET_TYPE_RELEASE) return $raw;
    throw new RuntimeException('Invalid ticket type.');
}

/** The human-readable label for the audit row (#54): the from/to values are
 * recorded as words, never as the raw column value. */
function tb_ticket_type_label(?string $type): string {
    if ($type === TB_TICKET_TYPE_RELEASE) return 'Release patch';
    if ($type === TB_TICKET_TYPE_DEVELOPMENT) return 'Development';
    return '—';
}

/** The badge a task renders on the list row, the kanban card and the task
 * page: the amber "Release patch" badge for a stored release_patch type (or
 * a legacy NULL-type row whose title carries the 'Release patch - ' prefix),
 * and '' for everything else - a development ticket renders exactly the
 * markup it always did (the $lead separator space is emitted for a badge
 * only, so the existing markup pins of every surface stay byte-identical). */
function tb_ticket_type_badge(?string $type, string $title, bool $lead = false): string {
    $isRelease = $type === TB_TICKET_TYPE_RELEASE
        || ($type === null && str_starts_with($title, 'Release patch - '));
    if (!$isRelease) return '';
    return ($lead ? ' ' : '') . '<span class="badge text-bg-warning border" title="Release patch ticket">Release patch</span>';
}
// ---- Managed ticket types (#304, department-scoped per #44) -----------------
//
// The managed catalog under the departments 1:N relation: every ticket_types
// row belongs to exactly one department, the task create/edit form offers
// the rows beside the two legacy types, and the ?page=ticket_types list (the
// New menu's Administration group) carries the search and the department
// filter. One catalog per department serves EVERY workflow of that
// department - the deprecated Implementation board and the new pipelines
// draw from the same rows, so a ticket re-scopes across its department's
// workflows without the type blocking or dropping (#44). tasks.ticket_type
// keeps its VARCHAR(20) storage and stores a picked managed row as the
// stable 'tt<id>' token - the legacy 'development'/'release_patch' values
// keep flowing exactly as before, so the #299 badge and the title-prefix
// typing are untouched.

/** The 'tt<id>' token a picked managed row stores in tasks.ticket_type. */
function tb_ticket_type_managed_token(int $id): string {
    return 'tt' . (int)$id;
}

/** Whether the stored value names a managed catalog row. */
function tb_ticket_type_is_managed(?string $type): bool {
    return $type !== null && preg_match('/^tt\\d{1,18}$/', $type) === 1;
}

/** Resolves the stored value to a display label: the two legacy words, or
 * the managed row's name ('Unknown ticket type' when the row is gone - the
 * delete guard refuses while tasks hold the token, so this is a
 * display-only fallback, never a live state). */
function tb_ticket_type_display(PDO $pdo, ?string $type): string {
    if (!tb_ticket_type_is_managed($type)) return tb_ticket_type_label($type);
    $s = $pdo->prepare('SELECT name FROM ticket_types WHERE id=?');
    $s->execute([(int)substr((string)$type, 2)]);
    $name = (string)$s->fetchColumn();
    return $name !== '' ? $name : 'Unknown ticket type';
}

/** Validates the task form's Ticket type submission (#304, contract reshaped
 * by v3 per Admin's 10:18 verdict on the ticket, the managed scope re-cut to
 * the departments per #44): the select is managed by the catalog CRUD and a
 * task may carry NO type at all, so the values are
 *   - NULL $raw  = the POST does not carry the field at all (a hand-crafted
 *     or future form): the stored type is kept untouched - the #218
 *     discipline, NULL included;
 *   - ''         = the form's explicit "No ticket type" pick: stores NULL
 *     (the old ''-keeps-fallback / create-falls-back-to-development
 *     behaviour is retired - the select always carries the field, so an
 *     empty value can only come from that pick);
 *   - the two legacy constants pass through unchanged, so a stored legacy
 *     value round-trips on its own edit form and a clone of a legacy-typed
 *     task keeps its type (the #299 save-side acceptance set is untouched -
 *     no breaking change for any POST-driven flow);
 *   - a 'tt<id>' token must name an existing row AND belong to the task's
 *     department scope - the department the task's picked workflow is filed
 *     under (NULL workflow / a department-less workflow serves the
 *     department-less group). The workflow-scoped refusals are gone: a
 *     re-scope across the department's workflows keeps the type riding
 *     unchanged (#44 AC2), and a pick fails only when the row is missing
 *     from that department's catalog (#44 AC3),
 * and anything else is refused - a hand-crafted POST can store nothing
 * else. Returns the canonical value to store; throws RuntimeException with
 * the friendly message on an invalid pick. */
function tb_ticket_type_resolve(PDO $pdo, ?string $raw, ?string $stored, ?int $workflowId): ?string {
    if ($raw === null) return $stored;
    $raw = trim($raw);
    if ($raw === '') return null;
    if ($raw === TB_TICKET_TYPE_DEVELOPMENT || $raw === TB_TICKET_TYPE_RELEASE) return $raw;
    if (tb_ticket_type_is_managed($raw)) {
        // The department scope the pick is validated against: the picked
        // workflow's department, or the department-less group (scope 0) for
        // a classic task / a department-less workflow.
        $ttDepartmentScope = 0;
        if ($workflowId !== null && $workflowId > 0) {
            $w = $pdo->prepare('SELECT department_id FROM workflows WHERE id=?');
            $w->execute([$workflowId]);
            $ttDepartment = $w->fetchColumn();
            $ttDepartmentScope = $ttDepartment !== false && $ttDepartment !== null ? (int)$ttDepartment : 0;
        }
        $s = $pdo->prepare('SELECT id FROM ticket_types WHERE id=? AND dept_scope=?');
        $s->execute([(int)substr($raw, 2), $ttDepartmentScope]);
        if (!$s->fetchColumn()) throw new RuntimeException('Choose a valid ticket type for this department.');
        return $raw;
    }
    throw new RuntimeException('Invalid ticket type.');
}

/** Every managed row grouped by its department, departments alphabetical and
 * the department-less group last (the task form's optgroups and the list
 * page's ordering agree on one shape). */
function ticket_types_all_grouped(PDO $pdo): array {
    $rows = $pdo->query('SELECT t.id, t.name, t.department_id, d.name department_name FROM ticket_types t LEFT JOIN departments d ON d.id=t.department_id ORDER BY CASE WHEN t.department_id IS NULL THEN 1 ELSE 0 END, d.name, d.id, t.sort_order, t.id')->fetchAll();
    $groups = [];
    foreach ($rows as $r) {
        $did = $r['department_id'] !== null ? (int)$r['department_id'] : 0;
        if (!isset($groups[$did])) $groups[$did] = ['department' => $r['department_name'] !== null ? (string)$r['department_name'] : 'No department', 'types' => []];
        $groups[$did]['types'][] = $r;
    }
    return array_values($groups);
}

/** The friendly uniqueness error for a name inside its department (#44): the
 * same rule the (dept_scope, name) UNIQUE index enforces, so the friendly
 * error and the schema can never disagree (#294 discipline). $departmentId
 * carries the department's id, 0 the department-less group. $excludeId lets
 * an edit keep its own row. */
function ticket_type_validation_error(PDO $pdo, string $name, int $departmentId, int $excludeId = 0): ?string {
    if ($name === '') return 'The name is required.';
    if (mb_strlen($name) > 60) return 'The name must be 60 characters or fewer.';
    $s = $pdo->prepare('SELECT COUNT(*) FROM ticket_types WHERE dept_scope=? AND name=?' . ($excludeId > 0 ? ' AND id<>?' : ''));
    $params = [$departmentId, $name];
    if ($excludeId > 0) $params[] = $excludeId;
    $s->execute($params);
    return ((int)$s->fetchColumn()) > 0 ? 'A ticket type with this name already exists in this department.' : null;
}

/** The #44 department catalog seed: every department carries the five
 * standing types (Bug, Feature, Spike, Release, Verified) the refinement
 * round 2 pins, so the task form offers the same department-scoped set on
 * every workflow of the department the moment the department exists. The
 * guard keeps an already-populated catalog untouched - the seed fills the
 * empty departments only (fresh department creates, the #44 heal). */
function tb_seed_department_ticket_types(PDO $pdo, int $departmentId): void {
    if ($departmentId <= 0) return;
    $s = $pdo->prepare('SELECT COUNT(*) FROM ticket_types WHERE department_id=?');
    $s->execute([$departmentId]);
    if ((int)$s->fetchColumn() > 0) return;
    $ins = $pdo->prepare('INSERT INTO ticket_types(department_id,dept_scope,name,sort_order,created_at) VALUES(?,?,?,?,?)');
    $order = 1;
    foreach (['Bug', 'Feature', 'Spike', 'Release', 'Verified'] as $seedName) {
        $ins->execute([$departmentId, $departmentId, $seedName, $order++, time()]);
    }
}

/** #44: the (dept_scope, name) UNIQUE the department re-scope installs can
 * collide with rows the old (workflow_id, name) UNIQUE allowed - two
 * workflows of one department each carrying 'Bug' was legal and now lands
 * in the same catalog. The first row (lowest id) keeps the name, a
 * collision gains ' (2)', ' (3)'... until the scope accepts it (the 60-char
 * cap respected). Runs once, inside the #44 heal. */
function tb_dedup_ticket_type_names(PDO $pdo): void {
    $rows = $pdo->query('SELECT id, dept_scope, name FROM ticket_types ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $seen = [];
    $upd = $pdo->prepare('UPDATE ticket_types SET name=? WHERE id=?');
    foreach ($rows as $r) {
        $scope = (int)$r['dept_scope'];
        $name = (string)$r['name'];
        $key = $scope . "\n" . mb_strtolower($name);
        if (!isset($seen[$key])) {
            $seen[$key] = true;
            continue;
        }
        $base = mb_substr($name, 0, 55);
        $n = 2;
        do {
            $candidate = $base . ' (' . $n . ')';
            $candidateKey = $scope . "\n" . mb_strtolower($candidate);
            $n++;
        } while (isset($seen[$candidateKey]) && $n < 100);
        $seen[$candidateKey] = true;
        $upd->execute([$candidate, (int)$r['id']]);
    }
}

/** Deletes a department the catalog-safe way (#152). The naive move - the
 * #44 rule's UPDATE ticket_types SET department_id=NULL, dept_scope=0 WHERE
 * department_id=? run ahead of the DELETE - dies with an opaque SQLSTATE
 * UNIQUE(dept_scope, name) whenever a copy's name is already served by the
 * department-less group: every fresh department carries the five standing
 * seeded names (tb_seed_department_ticket_types) and a board whose bootstrap
 * department is long gone serves the very same five at dept_scope=0, so
 * deleting any second department killed the whole action and left the row
 * standing. The merge instead: a copy whose name is already served by a
 * department-less row has its references retargeted onto that standing row -
 * the tasks holding its 'tt<id>' token (tb_ticket_type_managed_token) and
 * the messenger accounts defaulting to it - and the superseded copy is
 * dropped, so no duplicate (0, name) row is ever created and every reference
 * keeps a valid type (the #44 promise); a copy with no same-name standing row
 * keeps its own row and moves (the #44 rule, the same id survives). The
 * standing map keys case-insensitively - the same discipline
 * tb_dedup_ticket_type_names runs under, mirroring the UNIQUE's
 * case-insensitive collation on production MySQL. One transaction: the
 * retargets, the drops, the moves and the DELETE all land or none does, and
 * a residual database failure surfaces as the typed friendly error - never a
 * raw SQLSTATE (#294). The workflows keep their statuses and lose only the
 * department link (the ON DELETE SET NULL rule the schema carries); the
 * ownership guard stays with the caller. */
function tb_delete_department(PDO $pdo, int $departmentId): void {
    try {
        $pdo->beginTransaction();
        $typeStmt = $pdo->prepare('SELECT id, name FROM ticket_types WHERE department_id=? ORDER BY id');
        $typeStmt->execute([$departmentId]);
        $copies = $typeStmt->fetchAll(PDO::FETCH_ASSOC);
        $typeStmt->closeCursor();
        $standingRows = $pdo->query('SELECT id, name FROM ticket_types WHERE dept_scope=0')->fetchAll(PDO::FETCH_ASSOC);
        $standing = [];
        foreach ($standingRows as $r) $standing[mb_strtolower((string)$r['name'])] = (int)$r['id'];
        $retargetTask = $pdo->prepare('UPDATE tasks SET ticket_type=? WHERE ticket_type=?');
        $retargetDefault = $pdo->prepare('UPDATE messenger_accounts SET default_ticket_type_id=? WHERE default_ticket_type_id=?');
        $dropCopy = $pdo->prepare('DELETE FROM ticket_types WHERE id=?');
        $moveCopy = $pdo->prepare('UPDATE ticket_types SET department_id=NULL, dept_scope=0 WHERE id=?');
        foreach ($copies as $copy) {
            $copyId = (int)$copy['id'];
            $key = mb_strtolower((string)$copy['name']);
            if (isset($standing[$key])) {
                // A standing row already serves the name: the references
                // retarget and the copy is superseded - no duplicate (0, name)
                // row is created.
                $standingId = $standing[$key];
                $retargetTask->execute([tb_ticket_type_managed_token($standingId), tb_ticket_type_managed_token($copyId)]);
                $retargetDefault->execute([$standingId, $copyId]);
                $dropCopy->execute([$copyId]);
            } else {
                $moveCopy->execute([$copyId]);
                $standing[$key] = $copyId; // the moved row now serves the name
            }
        }
        $pdo->prepare('DELETE FROM departments WHERE id=?')->execute([$departmentId]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw new RuntimeException('The department could not be deleted: its ticket types could not be moved safely, nothing was changed.');
    }
}

// ---- Click-and-select status (Task #296) ------------------------------------
//
// The status badge of a task is click-and-selectable on every surface that
// shows ONE task's own status: the task list's Status column, the task page's
// meta badge, the project page's task rows and the waterflow blocks. A click
// turns the badge into the same autocomplete-combobox shape the task-relation
// picker uses (#237): the options render in a custom listbox panel under one
// search input, ALL of them visible before the first keystroke ("show all
// possibility by default"), a case-insensitive substring filters as the user
// types, ArrowUp/Down + Enter navigate and pick without the focus ever
// leaving the input, and Escape closes without saving. The offered options
// follow the #187 guard exactly - a workflow-scoped task may only hold a
// status its workflow contains, so its picker lists that workflow's statuses;
// a classic task (no workflow) gets the CLASSIC BOARD's own statuses - the
// parentless ones, the same narrowing the quick change and the #295 scope
// chain render for the classic board (#306: a task is only ever offered the
// status columns of its own parent workflow, so a quick pick can not move it
// into a different workflow - that is the edit page's job), and a legacy
// classic task holding a parented status keeps its saved pick offered (the
// per-task append in tb_status_click_select, the #295 safety). Picking
// submits a small per-badge form to the new
// set_task_status action (the quick change's guards, audit and history shape,
// nothing else touched), and the redirect lands back on the URL the visitor
// was on - the same current-URL return the #175 kanban drop uses. Without JS
// nothing changes: the badge stays a badge and the editor form (hidden, no
// submit button of its own) can never fire. The kanban column header is
// deliberately NOT a picker - that badge belongs to the whole column (every
// card in it), and the drop is the kanban's own status changer; surfaces that
// are read-only by design (the archive) keep the plain badge too.

/**
 * The statuses a task's click-select offers (#296), following the #187 guard:
 * a workflow-scoped task gets exactly its workflow's statuses (workflow
 * order). The classic bucket - a task with NO parent workflow - follows the
 * classic board's own grammar: #306 scoped it to the parentless statuses of
 * its day, and #51 retires that bucket (a status always belongs to a
 * workflow now), so a classic task offers EVERY status - the same rule the
 * #187 guard enforces for unscoped tasks and the #305 create form states.
 * The map is built once per request and cached in $GLOBALS (the
 * request-scoped idiom - a function-level static cache would go stale across
 * the suite's per-test database resets).
 *
 * @return array<int, array{id:int,name:string}> id and name per option
 */
function tb_status_click_options(PDO $pdo, ?int $workflowId): array {
    // Key 0 is the classic bucket (a workflow id is never 0): the classic
    // tasks of one page share the one parentless-statuses query the same way
    // the workflow-scoped tasks share the one map query (#218's one-query-per-
    // request rule - the list page renders one editor per row).
    $key = ($workflowId === null || $workflowId <= 0) ? 0 : $workflowId;
    if (!array_key_exists('TB_STATUS_CLICK_OPTIONS', $GLOBALS)) {
        $GLOBALS['TB_STATUS_CLICK_OPTIONS'] = [];
        $rows = $pdo->query('SELECT ws.workflow_id, s.id, s.name FROM workflow_statuses ws JOIN statuses s ON s.id=ws.status_id ORDER BY ws.workflow_id, ws.sort_order, s.id')->fetchAll();
        foreach ($rows as $row) {
            $GLOBALS['TB_STATUS_CLICK_OPTIONS'][(int)$row['workflow_id']][] = ['id' => (int)$row['id'], 'name' => (string)$row['name']];
        }
    }
    if ($key === 0 && !array_key_exists(0, $GLOBALS['TB_STATUS_CLICK_OPTIONS'])) {
        // #51: the classic bucket is the classic board's own grammar - and
        // with the required relations in place the parentless bucket is
        // empty by definition, so a classic task offers EVERY status, the
        // same rule the #187 guard enforces for unscoped tasks, the #305
        // create form states for the classic pick and the quick change
        // renders. The saved-pick append below stays as the belt-and-braces
        // for any crafted shape.
        $GLOBALS['TB_STATUS_CLICK_OPTIONS'][0] = array_map(fn(array $st): array => ['id' => (int)$st['id'], 'name' => (string)$st['name']], $pdo->query('SELECT s.* FROM statuses s ORDER BY s.sort_order, s.id')->fetchAll());
    }
    return $GLOBALS['TB_STATUS_CLICK_OPTIONS'][$key] ?? [];
}

/**
 * Wraps one task's status badge into the click-and-select editor (#296).
 * The badge markup itself is untouched (the no-JS render keeps its exact
 * historical shape); the wrapper adds the hidden editor form with the
 * option list of the #187 guard. Guests and archived tasks get the plain
 * badge - the form would be inert for them anyway, and the archive is
 * read-only by design. A task id, status id or an empty option list (a
 * fresh workflow has no statuses yet) renders the plain badge too.
 * #306: a classic task holding a parented status (the #295 legacy shape) is
 * offered its saved pick as well - appended to the LOCAL option copy, never
 * to the cached bucket, so the other classic rows of the same page still get
 * the plain parentless list and a bare re-pick of the saved status stays the
 * "Nothing changed." no-op instead of an invisible value.
 */
function tb_status_click_select(PDO $pdo, array $task, string $badgeHtml): string {
    $taskId = (int)($task['id'] ?? 0);
    if (!user() || $taskId <= 0) {
        return $badgeHtml;
    }
    $options = tb_status_click_options($pdo, isset($task['workflow_id']) ? (int)$task['workflow_id'] : null);
    $currentStatusId = (int)($task['status_id'] ?? 0);
    if (!$options || $currentStatusId <= 0) {
        return $badgeHtml;
    }
    // Task #78: the explicit cross-workflow move - for the admin or the
    // task's creator a workflow-scoped task's editor offers EVERY status,
    // the foreign ones labeled "Name (Workflow)" (tb_status_cross_label).
    // The classic bucket already offers every status (#51), so only the
    // scoped shape is replaced; the cached per-workflow buckets stay
    // untouched and the cross list rides its own #218-style cache.
    $tbOwnWfId = (int)($task['workflow_id'] ?? 0);
    if ($tbOwnWfId > 0 && task_cross_workflow_allowed($task)) {
        $options = array_map(static fn(array $row): array => [
            'id' => (int)$row['id'], 'name' => tb_status_cross_label($row, $tbOwnWfId),
        ], tb_status_cross_options($pdo));
    }
    // #306 (the #295 safety): a classic task holding a parented status keeps
    // its saved pick offered. The append writes the local $options copy only -
    // PHP arrays are value-copied on write, so the request's cached bucket in
    // $GLOBALS stays the plain parentless list for every other classic row.
    if ((int)($task['workflow_id'] ?? 0) <= 0 && !in_array($currentStatusId, array_column($options, 'id'), true)) {
        $tbCur = $pdo->prepare('SELECT id, name FROM statuses WHERE id=?');
        $tbCur->execute([$currentStatusId]);
        $tbCurRow = $tbCur->fetch();
        $tbCur->closeCursor(); // the #281 discipline: a held cursor blocks the next HTTP request's write
        if ($tbCurRow) {
            $options[] = ['id' => (int)$tbCurRow['id'], 'name' => (string)$tbCurRow['name']];
        }
    }
    // #186: the picker is a status-move surface - the statuses of WIP-hidden
    // workflows leave the option list for a non-admin non-manager (AC1), and
    // the task's own current status stays offered whatever it rides (AC2 -
    // the unchanged pair re-saves), so a task parked on a WIP workflow keeps
    // a working picker instead of a locked edit. The administrators and the
    // WIP workflow's creator keep their full list (the hidden set is empty
    // for them), and the #78 cross reach filters the same way.
    $options = tb_wip_filter_status_options($pdo, $options, $currentStatusId);
    $optionHtml = '';
    foreach ($options as $option) {
        $optionHtml .= '<option value="' . $option['id'] . '"' . ($option['id'] === $currentStatusId ? ' selected' : '') . '>' . h($option['name']) . '</option>';
    }
    // NOTE: the editor is deliberately NOT a <form> element. The task list's
    // rows render inside the bulk form, and the HTML parser DROPS a nested
    // <form> tag outright (its children become stray siblings) - a form-based
    // editor looked right in every source-level pin and had no form to submit
    // in the parsed DOM of the list. The editor is a div carrying its data
    // (csrf, action, id), and pick() builds a one-shot form in JS at submit
    // time - parser-safe in every context, and still fully inert without JS
    // (no form, no submit control, nothing fires).
    $GLOBALS['TB_STATUS_CLICK_ASSETS'] = true; // the footer emits the style+script pair only on pages that carry a picker
    return '<div class="tb-status-click" data-tb-status-click data-tb-status-task="' . $taskId . '">'
        . $badgeHtml
        . '<div class="tb-status-click-editor" data-tb-status-editor hidden>' . csrf_field()
        . '<input type="hidden" name="action" value="set_task_status"><input type="hidden" name="id" value="' . $taskId . '">'
        . '<input type="search" class="form-control form-control-sm" data-tb-status-search placeholder="Pick a status..." aria-label="Change the status of task #' . $taskId . '" autocomplete="off" role="combobox" aria-expanded="false" aria-autocomplete="list">'
        . '<div class="list-group tb-status-click-list" data-tb-status-list role="listbox" aria-label="Statuses of task #' . $taskId . '" hidden></div>'
        . '<select class="d-none" data-tb-status-options tabindex="-1" aria-hidden="true">' . $optionHtml . '</select>'
        . '</div></div>';
}

/**
 * The one style + script pair of the click-select (#296), rendered once per
 * page from the shared footer. The script is fully delegated - it covers
 * every [data-tb-status-click] wrapper the page carries (the task list has
 * one per row) and every later DOM change re-renders nothing on the server
 * side, so nothing needs re-wiring. Without JS the block is inert markup.
 */
function tb_render_status_click_assets(): void {
    static $rendered = false;
    if ($rendered) {
        return;
    }
    $rendered = true;
    ?><style>/* #296: the click-and-select editor is page-scoped so the shared header stylesheet stays untouched. [hidden] is restated because Bootstrap's .list-group display:flex would beat the UA's [hidden]{display:none}. */.tb-status-click{display:inline-block;position:relative}.tb-status-click>.badge{cursor:pointer}.tb-status-click-editor{position:relative;min-width:11rem}.tb-status-click-list{position:absolute;top:100%;left:0;min-width:100%;z-index:1050;max-height:240px;overflow-y:auto;box-shadow:0 .5rem 1rem rgba(0,0,0,.175)}.tb-status-click-list[hidden]{display:none}.tb-status-click-item{cursor:pointer}.tb-status-click-item.active{color:var(--bs-white,#fff);background:var(--bs-primary,#0d6efd);border-color:var(--bs-primary,#0d6efd)}</style>
<script>
(function(){
// Task #296: every [data-tb-status-click] wrapper is ONE click-select. The
// #237 rules keep their exact semantics: all options render before the first
// keystroke ("show all possibility by default"), a case-insensitive substring
// match on the status name filters as the user types, exactly one match
// preselects itself, a filter that hides the current pick resets the hidden
// select instead of silently submitting an invisible option, and Enter cannot
// submit mid-search on an empty selection. The hidden native <select> stays
// the real value holder - the JS only drives its value - and picking builds a
// one-shot form (the editor itself is NOT a form: the task list's rows live
// inside the bulk form, and the HTML parser drops a nested <form> tag, so a
// form-based editor would have nothing to submit exactly where most badges
// render) whose POST follows the plain redirect contract (the #275 preloader
// covers the wait). Escape closes without saving; a click outside the wrapper
// closes it the same way. Without JS nothing runs at all.
function openEditor(box){
    var badge=box.querySelector(':scope > .badge');
    var editor=box.querySelector('[data-tb-status-editor]');
    if(!badge||!editor){return;}
    box.setAttribute('data-tb-status-open','1');
    badge.classList.add('d-none');
    editor.hidden=false;
    var search=editor.querySelector('[data-tb-status-search]');
    if(search){search.value='';render(editor);search.focus();}
}
function closeEditor(box){
    var badge=box.querySelector(':scope > .badge');
    var editor=box.querySelector('[data-tb-status-editor]');
    if(!badge||!editor){return;}
    box.removeAttribute('data-tb-status-open');
    editor.hidden=true;
    badge.classList.remove('d-none');
    var search=editor.querySelector('[data-tb-status-search]');
    var panel=editor.querySelector('[data-tb-status-list]');
    if(search){search.value='';}
    if(panel){panel.hidden=true;panel.innerHTML='';}
}
function render(editor){
    var search=editor.querySelector('[data-tb-status-search]');
    var select=editor.querySelector('[data-tb-status-options]');
    var panel=editor.querySelector('[data-tb-status-list]');
    if(!search||!select||!panel){return;}
    var q=search.value.trim().toLowerCase();
    var options=[].filter.call(select.options,function(o){return true;});
    panel.innerHTML='';
    var visible=[];
    for(var i=0;i<options.length;i++){
        var o=options[i];
        if(q===''||o.text.toLowerCase().indexOf(q)!==-1){visible.push(o);}
    }
    for(var v=0;v<visible.length;v++){
        var row=document.createElement('div');
        row.className='list-group-item list-group-item-action tb-status-click-item';
        row.setAttribute('role','option');
        row.setAttribute('aria-selected','false');
        row.setAttribute('data-tb-status-item',visible[v].value);
        row.textContent=visible[v].text;
        panel.appendChild(row);
    }
    if(visible.length===0){
        var none=document.createElement('div');
        none.className='list-group-item tb-status-click-item disabled';
        none.setAttribute('aria-disabled','true');
        none.textContent='No matching statuses';
        panel.appendChild(none);
    }
    panel.hidden=false;
    search.setAttribute('aria-expanded','true');
    setActive(editor,-1);
    // The #237 selection discipline: exactly one visible match preselects
    // itself; the current pick never survives a render, so Enter can never
    // silently submit an option the visitor has not picked in this editor.
    select.value='';
    if(visible.length===1){select.value=visible[0].value;}
}
function setActive(editor,i){
    var search=editor.querySelector('[data-tb-status-search]');
    var panel=editor.querySelector('[data-tb-status-list]');
    if(!search||!panel){return;}
    var rows=panel.querySelectorAll('[data-tb-status-item]');
    for(var j=0;j<rows.length;j++){
        var on=(j===i);
        rows[j].classList.toggle('active',on);
        rows[j].setAttribute('aria-selected',on?'true':'false');
        if(on){search.setAttribute('aria-activedescendant',rows[j].getAttribute('data-tb-status-item'));}
    }
    if(i<0||!rows[i]){search.removeAttribute('aria-activedescendant');return;}
    if(rows[i].scrollIntoView){try{rows[i].scrollIntoView({block:'nearest'});}catch(e){/* older engines just scroll without options */}}
}
function pick(box,editor){
    var select=editor.querySelector('[data-tb-status-options]');
    if(!select||select.value===''){return;}
    if(editor.getAttribute('data-tb-status-submitting')==='1'){return;}
    editor.setAttribute('data-tb-status-submitting','1');
    // One-shot form built at submit time: the editor div cannot be a <form>
    // (the bulk form wraps the task list's rows and the parser drops nested
    // forms), so the editor's own hidden fields (csrf, action, id) are cloned
    // into it together with the picked status_id, and the form posts to the
    // CURRENT URL - the redirect returns to the page the badge was on.
    var f=document.createElement('form');
    f.method='post';
    f.style.display='none';
    Array.prototype.forEach.call(editor.querySelectorAll('input[type="hidden"]'),function(i){f.appendChild(i.cloneNode(true));});
    var st=document.createElement('input');
    st.type='hidden';
    st.name='status_id';
    st.value=select.value;
    f.appendChild(st);
    document.body.appendChild(f);
    if(f.requestSubmit){f.requestSubmit();}
    else{f.submit();}
}
document.addEventListener('click',function(ev){
    var box=ev.target.closest('[data-tb-status-click]');
    var openBoxes=document.querySelectorAll('[data-tb-status-click][data-tb-status-open]');
    for(var k=0;k<openBoxes.length;k++){
        if(openBoxes[k]!==box){closeEditor(openBoxes[k]);}
    }
    if(!box){return;}
    var editor=box.querySelector('[data-tb-status-editor]');
    var item=ev.target.closest('[data-tb-status-item]');
    if(item&&editor){ev.preventDefault();pickFrom(item,box,editor);return;}
    if(ev.target.closest('[data-tb-status-editor]')){return;} // clicks inside the editor (input, panel) never close it
    if(box.hasAttribute('data-tb-status-open')){closeEditor(box);return;}
    ev.preventDefault();
    openEditor(box);
});
document.addEventListener('input',function(ev){
    var editor=ev.target.closest('[data-tb-status-editor]');
    if(editor&&ev.target.hasAttribute('data-tb-status-search')){render(editor);}
});
document.addEventListener('keydown',function(ev){
    var editor=ev.target.closest('[data-tb-status-editor]');
    if(!editor){return;}
    var box=editor.closest('[data-tb-status-click]');
    var panel=editor.querySelector('[data-tb-status-list]');
    var rows=panel?panel.querySelectorAll('[data-tb-status-item]'):[];
    var active=-1;
    for(var j=0;j<rows.length;j++){if(rows[j].classList.contains('active')){active=j;break;}}
    if(ev.key==='Escape'){ev.preventDefault();closeEditor(box);return;}
    if(ev.key==='ArrowDown'||ev.key==='ArrowUp'){
        ev.preventDefault();
        if(!rows.length){return;}
        var next=ev.key==='ArrowDown'?(active+1>=rows.length?0:active+1):(active<=0?rows.length-1:active-1);
        setActive(editor,next);
        return;
    }
    if(ev.key==='Enter'){
        ev.preventDefault();
        if(active>=0&&rows[active]){pickFrom(rows[active],box,editor);return;}
        var select=editor.querySelector('[data-tb-status-options]');
        if(select&&select.value!==''){pick(box,editor);}
        return;
    }
});
function pickFrom(row,box,editor){
    var select=editor.querySelector('[data-tb-status-options]');
    if(!select){return;}
    select.value=row.getAttribute('data-tb-status-item');
    pick(box,editor);
}
})();
</script><?php
}

// ---- Task deadline (#281) ----------------------------------------------------
//
// A nullable DATE per task, set on the create/edit form, rendered on the task
// page, the task list (sortable column), the kanban cards and the waterflow
// blocks. An overdue task - a deadline before today while the status is not
// done - is flagged with the red alarm badge, and the containers that render
// the task as a whole (the list row, the kanban card, the waterflow block)
// add a red-ish border/background, so the alarm reads on every surface a
// task shows up on.

/**
 * Normalizes the task form's deadline input (#281): '' stays null (the field
 * is optional and emptying it clears the deadline), anything else must be a
 * strict 'YYYY-MM-DD' calendar date - the exact shape the native
 * <input type="date"> submits, so a hand-crafted POST cannot store anything
 * else (an impossible calendar date like 2026-02-31 is refused, not mangled).
 *
 * @throws RuntimeException on a non-date or impossible date value
 */
function tb_deadline_from_request(string $raw): ?string {
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
        throw new RuntimeException('Deadline must be a date in YYYY-MM-DD form.');
    }
    [$y, $m, $d] = array_map('intval', explode('-', $raw));
    if (!checkdate($m, $d, $y)) {
        throw new RuntimeException('Deadline must be a real calendar date.');
    }
    return $raw;
}

/** Is the task overdue (#281): a deadline stored, today is past it, and the
 * status is not a done one? The ISO date compares chronologically as a
 * string on both dialects, so no clock work beyond today's Y-m-d is needed. */
function tb_task_overdue(?string $deadline, $isDone): bool {
    if ($deadline === null || $deadline === '') {
        return false;
    }
    if (!empty($isDone)) {
        return false;
    }
    return $deadline < date('Y-m-d');
}

/** The deadline badge of a list/card cell (#281): the date in a plain badge,
 * the red alarm badge when the task is overdue, and the em dash of every
 * other empty cell when no deadline is stored. */
function tb_deadline_cell(?string $deadline, bool $overdue): string {
    if ($deadline === null || $deadline === '') {
        return '<span class="muted">—</span>';
    }
    return $overdue
        ? '<span class="badge text-bg-danger" title="Overdue - deadline was ' . h($deadline) . '">' . h($deadline) . '</span>'
        : '<span class="badge text-bg-secondary" title="Deadline">' . h($deadline) . '</span>';
}

// ---- Default status colour (Task #230) --------------------------------------
//
// A status without its own stored colour used to render the built-in white
// badge everywhere; the report asks for the fallback to be configurable -
// "I would like to be able to set the default color in settings which is gray
// by default". The value lives in the app_settings table under its own key,
// loads once per request next to the other app-level presentation settings
// (#106's logged-out indicator), and tb_status_badge() - the one shared
// renderer every status badge of the board goes through - follows it. Storing
// the disable marker (the form's "classic white" checkbox) brings the old
// white look back; a value that fails the strict #rrggbb check on load falls
// back to the gray default instead of producing markup.

/** app_settings key (#230) under which the default status colour is stored:
 * an #rrggbb string, or the literal 'disabled' marker for the classic white. */
const TB_STATUS_DEFAULT_COLOR_SETTINGS_KEY = 'status_default_color';

/** The default status colour a fresh board runs on (#230): the gray the
 * report asks for - the same gray the status colour pickers already suggest
 * as their own starting value. */
const TB_STATUS_DEFAULT_COLOR_DEFAULT = '#6c757d';

/** Loads the configured default status colour (#230): the stored #rrggbb
 * value, null for the explicit classic-white disable marker, the gray
 * default when nothing is stored yet (or the storage is not reachable - a
 * board whose app_settings table is missing still renders, like #106). A
 * stored value that fails the strict check falls back to the gray default
 * rather than breaking every badge with unusable markup. */
function tb_status_default_color_load(PDO $pdo): ?string {
    try {
        $s = $pdo->prepare('SELECT value FROM app_settings WHERE name=?');
        $s->execute([TB_STATUS_DEFAULT_COLOR_SETTINGS_KEY]);
        $raw = $s->fetchColumn();
    } catch (Throwable $e) {
        return TB_STATUS_DEFAULT_COLOR_DEFAULT;   // the table is not there yet: default
    }
    if ($raw === false || $raw === null || $raw === '') return TB_STATUS_DEFAULT_COLOR_DEFAULT;
    if ($raw === 'disabled') return null;
    return tb_status_color_is_valid((string)$raw) ? strtolower((string)$raw) : TB_STATUS_DEFAULT_COLOR_DEFAULT;
}

/** Stores the default status colour (#230): a validated #rrggbb value, or
 * null for the classic-white disable marker - the same dual shape #106's
 * indicator saves under. Callers validate before saving. */
function tb_status_default_color_save(PDO $pdo, ?string $color): void {
    $payload = $color === null ? 'disabled' : strtolower(trim((string)$color));
    $isMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($isMysql) {
        $pdo->prepare('INSERT INTO app_settings(name,value) VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)')->execute([TB_STATUS_DEFAULT_COLOR_SETTINGS_KEY, $payload]);
    } else {
        $pdo->prepare('INSERT OR REPLACE INTO app_settings(name,value) VALUES(?,?)')->execute([TB_STATUS_DEFAULT_COLOR_SETTINGS_KEY, $payload]);
    }
}

/** The effective default status colour of THIS request (#230): the value the
 * boot loaded once, or the gray default when that guard has not run (a CLI
 * task, a test rendering without the boot) - never a notice. */
function tb_status_default_color_current(): ?string {
    return array_key_exists('TB_STATUS_DEFAULT_COLOR', $GLOBALS) ? $GLOBALS['TB_STATUS_DEFAULT_COLOR'] : TB_STATUS_DEFAULT_COLOR_DEFAULT;
}

/** The render stamp the auto-refresh generation gate (#86) compares: the
 * server-clock microtime of THIS render, carried on the region element as
 * data-tb-rendered-at. Fresh renders are strictly increasing on one server,
 * so a copy whose stamp is EARLIER than the stamp the reader already holds is
 * a stale snapshot (an intermediate cache that ignores no-store, a delayed
 * poll response) and the client gate refuses to patch with it. Numeric only:
 * safe raw in the attribute like data-tb-refresh beside it. */
function tb_region_render_stamp(): string {
    return (string)microtime(true);
}

/** The auto-refresh script for the list views (#51): every list page renders
 * its live region as <div id="tb-list-region" data-tb-refresh="10">…</div> and
 * calls this helper once right after it. The script re-fetches the page URL
 * every 10 seconds (the data attribute is the per-page knob), replaces only
 * the region's children with the freshly rendered ones and re-applies the
 * user's in-region form state (checkbox and select values) afterwards, so a
 * bulk selection or a chosen target project survives every refresh tick. It
 * stays silent while the tab is hidden and polls again the moment the tab
 * becomes visible. No server-side endpoint, no dependency: the region lookup
 * also makes the refresh a no-op on every page that does not opt in.
 *
 * #222: a swap must not move the reader. replaceChildren() detaches the whole
 * old subtree, which defeats the browser's scroll anchoring (the anchor node
 * dies with the replaced rows), so on a phone every tick that reflowed rows
 * above the reader dragged the viewport to another position - measured at
 * -1764px across one swap in a live mobile-viewport browser repro. The fix
 * anchors the reader to the ROW the viewport's top line crosses: before the
 * swap its index and viewport offset are recorded, after the swap the
 * same-index row is scrolled back onto that offset. Whatever reflowed above
 * the reader, the content they were looking at does not move. Pages without
 * row-like elements (the waterflow chart) fall back to the region's top edge
 * delta. The swap also dispatches the tb-list-region:swapped event the bulk
 * wiring already listens for (src/crud.php) - the contract was declared but
 * never fired.
 *
 * #222 round 2: the horizontal scrollbar jumps back. The v1 anchor only
 * restores the window's vertical position, but the wide crud tables scroll
 * INSIDE a .table-responsive container that sits within the replaced
 * subtree - replaceChildren() throws that container away, so the fresh one
 * starts at scrollLeft 0 on every tick (the Admin's follow-up report). The
 * scrollers inside the region (.table-responsive, .overflow-auto,
 * .overflow-x-auto) are captured before the swap and the same-index fresh
 * scrollers get their offsets back after it; a window-level horizontal
 * offset rides the same restore.
 *
 * #86: a fetched copy is trusted only when its render stamp (the
 * data-tb-rendered-at attribute every region carries since this round) is at
 * or after the stamp of the region the reader already holds. The poll fetches
 * window.location.href and trusts the body verbatim - a coherent stale copy
 * of that URL (an intermediate cache ignoring the no-store the app sends, or
 * any delayed response) used to patch the region backwards: cards flipped to
 * old statuses/assignees until a fresh tick undid it. The stamp is server
 * clock, so on one server every fresh render is strictly newer than every
 * cached copy; the gate rejects the stale shape, accepts every genuinely
 * newer copy, and the accepted patch carries its stamp onto the region so
 * the next compare reads the new generation. Pages cached before this round
 * (no stamp) read as generation 0 - the gate degrades to the old behaviour
 * and the next fresh tick re-stamps. */
function tb_render_list_refresh_script(): void {
    ?><script>
(function () {
    var region = document.getElementById('tb-list-region');
    if (!region) return;
    var interval = parseInt(region.getAttribute('data-tb-refresh') || '10', 10) * 1000;
    if (!(interval > 0)) return;
    var busy = false;
    // #222: row-like elements the reader anchor can latch onto - the crud
    // tables render tbody rows, the kanban board renders data-tb-kanban-card
    // cards; a page with neither (waterflow) falls back to the region edge.
    var ROWS = 'tbody tr, [data-tb-kanban-card]';
    function readerAnchor() {
        var rows = region.querySelectorAll(ROWS);
        if (!rows.length) return {row: -1, off: region.getBoundingClientRect().top};
        for (var i = 0; i < rows.length; i++) {
            var r = rows[i].getBoundingClientRect();
            if (r.bottom > 0) return {row: i, off: r.top};  // first row crossing the viewport top
        }
        return {row: -1, off: region.getBoundingClientRect().top};
    }
    function restoreReader(a) {
        var rows = region.querySelectorAll(ROWS);
        if (a.row >= 0 && a.row < rows.length) {
            var d = rows[a.row].getBoundingClientRect().top - a.off;
            if (Math.abs(d) >= 1) window.scrollBy(0, Math.round(d));
            return;
        }
        var d = region.getBoundingClientRect().top - a.off;
        if (Math.abs(d) >= 1) window.scrollBy(0, Math.round(d));
    }
    // #222 round 2: the horizontal scrollbar dies with the swap. The crud
    // tables sit in .table-responsive scrollers INSIDE the region, so
    // replaceChildren() throws the scrolling container away and the fresh
    // markup carries a new one at scrollLeft 0 - the vertical reader anchor
    // (v1) cannot see that, which is exactly the "horizontal scroll bar still
    // jumps back" report. Every scroller inside the region is captured before
    // the swap and the same-index fresh scroller gets its offset back after
    // it (the markup shape is identical between ticks, so index matching is
    // stable); the window's own horizontal offset rides the same restore.
    var SCROLLERS = '.table-responsive, .overflow-auto, .overflow-x-auto';
    function captureScrolls() {
        var els = region.querySelectorAll(SCROLLERS);
        var xs = [];
        for (var i = 0; i < els.length; i++) xs.push(els[i].scrollLeft);
        return {win: window.scrollX || window.pageXOffset || 0, xs: xs};
    }
    function restoreScrolls(s) {
        var els = region.querySelectorAll(SCROLLERS);
        for (var i = 0; i < els.length && i < s.xs.length; i++) {
            if (s.xs[i] > 0) els[i].scrollLeft = s.xs[i];
        }
        var dx = (window.scrollX || window.pageXOffset || 0) - s.win;
        if (Math.abs(dx) >= 1) window.scrollBy(Math.round(dx), 0);
    }

    function savedState() {
        // name/value pairs are the stable keys across refreshes; the checked
        // flag and the selected option are the user's state to keep.
        var state = {checks: {}, selects: {}};
        region.querySelectorAll('input[type="checkbox"][name]').forEach(function (cb) {
            state.checks[cb.name + '::' + cb.value] = cb.checked;
        });
        region.querySelectorAll('select[name]').forEach(function (sel) {
            state.selects[sel.name] = sel.value;
        });
        return state;
    }

    function applyState(state) {
        region.querySelectorAll('input[type="checkbox"][name]').forEach(function (cb) {
            var key = cb.name + '::' + cb.value;
            if (key in state.checks) cb.checked = state.checks[key];
        });
        region.querySelectorAll('select[name]').forEach(function (sel) {
            if (sel.name in state.selects) sel.value = state.selects[sel.name];
        });
    }

    // #222 v3: the swap patches the region PER NODE instead of replacing the
    // whole subtree. The report that reopened the task: the flicker survived
    // both scroll fixes - because the flicker was never a scroll problem. The
    // list content changes in at least one TEXT node almost every tick (the
    // relative "Updated" times age by the minute, the activity dots shift
    // class), the whole-region innerHTML compare then sees a difference, and
    // replaceChildren() destroyed and rebuilt EVERY row for it: one full
    // teardown + repaint of everything the reader is looking at, every tick,
    // even when no task actually changed. The patch walks both trees in
    // parallel (the server markup is deterministic - the same pairing
    // assumption the v2 scroller restore already relies on): an identical
    // subtree keeps its EXISTING nodes (no teardown, no repaint, the scroll
    // anchoring anchors and the .table-responsive scroller survive - the v1/v2
    // restores measure ~0 and stay as safety nets), a changed leaf updates its
    // text or attributes in place, and only genuinely changed/reordered/
    // added/removed subtrees are replaced wholesale.
    function patchNode(oldN, newN) {
        if (oldN.isEqualNode(newN)) return false;
        if (oldN.nodeType !== newN.nodeType || oldN.nodeName !== newN.nodeName) {
            oldN.replaceWith(newN);
            return true;
        }
        if (oldN.nodeType === Node.TEXT_NODE || oldN.nodeType === Node.COMMENT_NODE) {
            oldN.nodeValue = newN.nodeValue;
            return true;
        }
        // same element type: sync the attributes, then the children pairwise
        var a;
        for (var i = 0; i < newN.attributes.length; i++) {
            a = newN.attributes[i];
            if (oldN.getAttribute(a.name) !== a.value) oldN.setAttribute(a.name, a.value);
        }
        for (var j = oldN.attributes.length - 1; j >= 0; j--) {
            if (!newN.hasAttribute(oldN.attributes[j].name)) oldN.removeAttribute(oldN.attributes[j].name);
        }
        var oc = Array.prototype.slice.call(oldN.childNodes);
        var nc = Array.prototype.slice.call(newN.childNodes);
        var n = Math.min(oc.length, nc.length);
        var changed = false;
        for (var k = 0; k < n; k++) {
            if (patchNode(oc[k], nc[k])) changed = true;
        }
        for (var r = oc.length - 1; r >= n; r--) {
            oc[r].remove();
            changed = true;
        }
        for (var ad = n; ad < nc.length; ad++) {
            oldN.appendChild(nc[ad]);
            changed = true;
        }
        return changed;
    }

    function tick() {
        if (busy || document.hidden || (window.tbPollIdle && window.tbPollIdle())) return;
        // #296: a tick must not close an open status click-select - the patch
        // syncs the editor's client state (open editor, panel, badge swap) back
        // to the server markup, which reads as the editor snapping shut under
        // the user's hand. An editor open on any surface this script serves
        // pauses the refresh until it closes or picks; surfaces without a
        // picker never match the selector and tick as before.
        if (document.querySelector('[data-tb-status-click][data-tb-status-open]')) return;
        busy = true;
        var anchor = readerAnchor();  // #222: where the reader sits now
        var scrolls = captureScrolls();  // #222 round 2: where the wide tables are scrolled to
        // #126: the poll announces itself, so the list view memory replays
        // the stored selection on a bare URL - the refresh must reproduce
        // exactly the filtered content the visitor is watching, not silently
        // swap in the plain list a few seconds after the page load.
        fetch(window.location.href, (window.tbWithInputAge || function (i) { return i; })({credentials: 'same-origin', headers: {'X-TB-List-Refresh': '1'}}))
            .then(function (response) { return response.ok ? response.text() : null; })
            .then(function (html) {
                if (html === null) return;
                var page = new DOMParser().parseFromString(html, 'text/html');
                var fresh = page.getElementById('tb-list-region');
                // #86: the generation gate. A copy rendered EARLIER than the
                // region the reader already holds is a stale snapshot (an
                // intermediate cache that ignores no-store, a delayed poll
                // response): patching it would regress the board under the
                // reader. Skip the whole handover - the badges of a stale copy
                // are stale too - and let the next tick try again.
                var liveGen = parseFloat(region.getAttribute('data-tb-rendered-at') || '0');
                var freshGen = parseFloat(fresh ? fresh.getAttribute('data-tb-rendered-at') || '0' : '0');
                if (freshGen < liveGen) return;
                // The fetched page carries current navbar badges: hand it over,
                // so list pages need no separate badge request.
                if (fresh) document.dispatchEvent(new CustomEvent('tb-page-fetched', {detail: page}));
                // A page without the region (e.g. the sign-in page after an
                // expired session) or an unchanged region: nothing to swap.
                if (!fresh || fresh.innerHTML === region.innerHTML) return;
                var state = savedState();
                // #222 v3: per-node patch - the rows the reader is looking at
                // keep their DOM identity unless their content really changed
                // (see patchNode above); only genuinely changed leaves are
                // touched, so a tick that only aged a timestamp repaints a
                // text run instead of the whole list. The top level pairs the
                // region's children with the fresh ones by position, exactly
                // like the pairwise walk below does at every depth.
                var oc = Array.prototype.slice.call(region.childNodes);
                var ncs = Array.prototype.slice.call(fresh.childNodes);
                var np = Math.min(oc.length, ncs.length);
                for (var pi = 0; pi < np; pi++) patchNode(oc[pi], ncs[pi]);
                for (var pr = oc.length - 1; pr >= np; pr--) oc[pr].remove();
                for (var pa = np; pa < ncs.length; pa++) region.appendChild(ncs[pa]);
                // #86: the patch walks the region's CHILDREN only - the region
                // element itself keeps its own attributes, so its generation
                // stamp must move forward by hand or the gate would keep
                // refusing every newer copy after the first accepted one.
                if (fresh.getAttribute('data-tb-rendered-at')) region.setAttribute('data-tb-rendered-at', fresh.getAttribute('data-tb-rendered-at'));
                applyState(state);
                // The contract the bulk wiring (src/crud.php) already
                // declares: re-sync the bulk buttons after every swap.
                document.dispatchEvent(new Event('tb-list-region:swapped'));
                restoreReader(anchor);  // #222: the reader does not move
                restoreScrolls(scrolls);  // #222 round 2: the horizontal scrollbar does not jump back
            })
            .catch(function () { /* a failed poll just waits for the next tick */ })
            .then(function () { busy = false; });
    }

    setInterval(tick, interval);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) tick(); });
    document.addEventListener('tb-poll-wake', tick);
})();
</script><?php
}


// ===========================================================================
// Online time (presence) tracking
//
// What is stored: presence_minutes holds one row per user per minute in which
// the user made a real input. A navigation or a form post is an input at the
// moment of the request; a background poll carries the age of the last real
// input in the X-TB-Input-Age header, so an idle tab keeps re-reporting the
// SAME minute and never adds new ones (strict evidence, nothing guessed).
//
// How it is counted: minutes are merged into spans at READ time.
//   standard mode: two input minutes with at most `gap_minutes` missing
//                  minutes between them are one span - the idle stretch is
//                  filled in only once the user finally moves again; a user
//                  who never comes back adds no trailing idle time.
//   strict mode:   only minutes with a real input count (gap 0).
// Closed days are rolled up by the cron call into presence_daily (both modes
// stored), so old days stay reportable after the raw minutes are purged.
// Days are calendar days of the board's presence timezone setting.
// ===========================================================================

const TB_PRESENCE_SETTING_KEYS = [
    'enabled' => 'presence_enabled',
    'mode' => 'presence_mode',
    'gap_minutes' => 'presence_gap_minutes',
    'retention_days' => 'presence_retention_days',
    'timezone' => 'presence_timezone',
    'rolled_through' => 'presence_rolled_through',
];
const TB_PRESENCE_DEFAULT_GAP_MINUTES = 5;
const TB_PRESENCE_DEFAULT_RETENTION_DAYS = 90;
/** The user-preference key of the per-user "may see their own report" switch. */
const TB_PRESENCE_SELF_VIEW_PREF = 'presence_self_view';

/**
 * Normalises raw app_settings values (name => string) into the effective
 * presence settings. Pure. Missing keys fall back to the defaults: tracking
 * on, standard mode, 5 minute gap, 90 days of raw minutes, UTC days. An
 * explicitly empty retention means forever (null); numbers are clamped.
 */
function tb_presence_settings_normalize(array $raw): array {
    $k = TB_PRESENCE_SETTING_KEYS;
    $enabled = !array_key_exists($k['enabled'], $raw) || trim((string)$raw[$k['enabled']]) !== '0';
    $mode = (($raw[$k['mode']] ?? '') === 'strict') ? 'strict' : 'standard';
    $gapRaw = trim((string)($raw[$k['gap_minutes']] ?? ''));
    $gap = ctype_digit($gapRaw) ? max(1, min(30, (int)$gapRaw)) : TB_PRESENCE_DEFAULT_GAP_MINUTES;
    if (!array_key_exists($k['retention_days'], $raw)) {
        $retention = TB_PRESENCE_DEFAULT_RETENTION_DAYS;
    } else {
        $r = trim((string)$raw[$k['retention_days']]);
        $retention = $r === '' ? null : (ctype_digit($r) ? max(1, min(3650, (int)$r)) : TB_PRESENCE_DEFAULT_RETENTION_DAYS);
    }
    $tz = (string)($raw[$k['timezone']] ?? 'UTC');
    if ($tz === '' || !in_array($tz, DateTimeZone::listIdentifiers(), true)) $tz = 'UTC';
    $rolled = trim((string)($raw[$k['rolled_through']] ?? ''));
    if (!tb_presence_valid_day($rolled)) $rolled = null;
    return [
        'enabled' => $enabled,
        'mode' => $mode,
        'gap_minutes' => $gap,
        'retention_days' => $retention,
        'timezone' => $tz,
        'rolled_through' => $rolled,
    ];
}

/** The effective presence settings of this board (one indexed read). */
function tb_presence_settings(PDO $pdo): array {
    $raw = [];
    try {
        $names = array_values(TB_PRESENCE_SETTING_KEYS);
        $st = $pdo->prepare('SELECT name,value FROM app_settings WHERE name IN (' . tb_in_placeholders(count($names)) . ')');
        $st->execute($names);
        foreach ($st->fetchAll(PDO::FETCH_NUM) as $row) $raw[(string)$row[0]] = (string)$row[1];
        $st->closeCursor();
    } catch (Throwable $e) {
        // the settings table is not there yet: every default applies
    }
    return tb_presence_settings_normalize($raw);
}

/** Writes raw presence settings (setting key => string) into app_settings. */
function tb_presence_settings_write(PDO $pdo, array $values): void {
    $isMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $st = $isMysql
        ? $pdo->prepare('INSERT INTO app_settings(name,value) VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)')
        : $pdo->prepare('INSERT OR REPLACE INTO app_settings(name,value) VALUES(?,?)');
    foreach ($values as $name => $value) {
        $st->execute([(string)$name, (string)$value]);
        $st->closeCursor();
    }
}

/**
 * Validates the settings form and returns the raw values to store; throws a
 * RuntimeException carrying the message for the form on bad input.
 */
function tb_presence_settings_from_form(array $post): array {
    $k = TB_PRESENCE_SETTING_KEYS;
    $gap = trim((string)($post['gap_minutes'] ?? ''));
    if (!ctype_digit($gap) || (int)$gap < 1 || (int)$gap > 30) {
        throw new RuntimeException('The gap must be a whole number of minutes between 1 and 30.');
    }
    $retention = trim((string)($post['retention_days'] ?? ''));
    if ($retention !== '' && (!ctype_digit($retention) || (int)$retention < 1 || (int)$retention > 3650)) {
        throw new RuntimeException('Keep the raw minutes for 1 to 3650 days, or leave the field empty to keep them forever.');
    }
    $tz = (string)($post['timezone'] ?? 'UTC');
    if (!in_array($tz, DateTimeZone::listIdentifiers(), true)) throw new RuntimeException('Pick a valid timezone.');
    return [
        $k['enabled'] => !empty($post['enabled']) ? '1' : '0',
        $k['mode'] => ($post['mode'] ?? '') === 'strict' ? 'strict' : 'standard',
        $k['gap_minutes'] => (string)(int)$gap,
        $k['retention_days'] => $retention === '' ? '' : (string)(int)$retention,
        $k['timezone'] => $tz,
    ];
}

/** May this user open their OWN online time report? Off unless an admin allowed it. */
function tb_presence_can_view_own(PDO $pdo, int $userId): bool {
    try {
        return tb_user_pref_get($pdo, $userId, TB_PRESENCE_SELF_VIEW_PREF, '0') === '1';
    } catch (Throwable $e) {
        return false;
    }
}

/** The navbar link of a regular user who was allowed to see their own report. */
function tb_presence_nav_link(): string {
    global $pdo;
    if (!user() || is_admin() || !($pdo instanceof PDO) || !tb_presence_can_view_own($pdo, (int)user()['id'])) return '';
    return '<div class="nav-item"><a class="nav-link" href="?page=presence">My online time</a></div>';
}

/**
 * The epoch second of the real input a request attests, or null when it
 * attests none. A normal request IS an input now. A poll attests the last
 * real input through the X-TB-Input-Age header (seconds since the last
 * pointer/keyboard/touch event in the tab); no header, a malformed one or an
 * age beyond $maxAgeSeconds attest nothing. Pure.
 */
function tb_presence_input_ts(int $now, bool $isPoll, ?string $ageHeader, int $maxAgeSeconds): ?int {
    if (!$isPoll) return $now;
    if ($ageHeader === null) return null;
    $ageHeader = trim($ageHeader);
    if ($ageHeader === '' || !preg_match('/^-?\d{1,9}$/', $ageHeader)) return null;
    $age = max(0, (int)$ageHeader);
    if ($age > $maxAgeSeconds) return null;
    return $now - $age;
}

/**
 * Records the minute of the real input of this request. Called once per
 * authenticated request from index.php. The session remembers the newest
 * minute written, so a burst of requests costs one INSERT per minute; the
 * write never breaks the page it observes.
 */
function tb_record_presence(PDO $pdo): void {
    $u = user();
    if ($u === null) return;
    $idleMs = tb_poll_idle_ms();
    $max = $idleMs > 0 ? intdiv($idleMs, 1000) + 120 : 3600;
    $ts = tb_presence_input_ts(time(), tb_is_poll_request(), $_SERVER['HTTP_X_TB_INPUT_AGE'] ?? null, $max);
    if ($ts === null) return;
    $minute = intdiv($ts, 60);
    if (isset($_SESSION['_presence_min']) && $minute <= (int)$_SESSION['_presence_min']) return;
    try {
        if (!tb_presence_settings($pdo)['enabled'] || !tb_presence_ready($pdo)) {
            $_SESSION['_presence_min'] = $minute;   // re-checked a minute later
            return;
        }
        $verb = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $st = $pdo->prepare($verb . ' INTO presence_minutes(user_id,minute_ts) VALUES(?,?)');
        $st->execute([(int)$u['id'], $minute]);
        $st->closeCursor();
        $_SESSION['_presence_min'] = $minute;
    } catch (Throwable $e) {
        error_log('Task board: presence write failed: ' . $e->getMessage());
    }
}

/**
 * Creates the two presence tables when they are missing. Migrations normally
 * do this on the first request, but a failed migration is swallowed on
 * purpose (it only shows on the Software updates page), and a host that
 * got the code without the migration file would otherwise fatal on the
 * first report. Tries the foreign key first and, if the server refuses it
 * (a non-InnoDB users table, say), creates the table without it: the
 * constraint is a convenience (cleanup on user delete), not a requirement.
 */
function tb_presence_create_tables(PDO $pdo): bool {
    $tail = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $tables = [
        ['presence_minutes', 'user_id INT UNSIGNED NOT NULL, minute_ts BIGINT NOT NULL, PRIMARY KEY (user_id, minute_ts)', 'CONSTRAINT fk_presence_minute_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE'],
        ['presence_daily', 'user_id INT UNSIGNED NOT NULL, day VARCHAR(10) NOT NULL, active_seconds INT UNSIGNED NOT NULL DEFAULT 0, strict_seconds INT UNSIGNED NOT NULL DEFAULT 0, sessions INT UNSIGNED NOT NULL DEFAULT 0, strict_sessions INT UNSIGNED NOT NULL DEFAULT 0, first_ts BIGINT NOT NULL DEFAULT 0, last_ts BIGINT NOT NULL DEFAULT 0, PRIMARY KEY (user_id, day)', 'CONSTRAINT fk_presence_daily_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE'],
    ];
    foreach ($tables as [$name, $cols, $fk]) {
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS $name ($cols, $fk)$tail");
        } catch (Throwable $e) {
            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS $name ($cols)$tail");
            } catch (Throwable $e2) {
                error_log('Task board: cannot create ' . $name . ': ' . $e2->getMessage());
                return false;
            }
        }
    }
    return true;
}

/** True when both presence tables exist (creating them on the way when they do not); checked once per request. */
function tb_presence_ready(PDO $pdo): bool {
    static $seen = null;
    $seen ??= new WeakMap();
    if (isset($seen[$pdo])) return $seen[$pdo];
    try {
        $pdo->query('SELECT 1 FROM presence_minutes WHERE 1=0')->closeCursor();
        $pdo->query('SELECT 1 FROM presence_daily WHERE 1=0')->closeCursor();
        $ok = true;
    } catch (Throwable $e) {
        $ok = tb_presence_create_tables($pdo);
    }
    return $seen[$pdo] = $ok;
}

/**
 * Merges sorted-or-not minute numbers into spans [firstMinute, lastMinute].
 * $gap is the number of MISSING minutes between two input minutes that still
 * belong to the same span: 0 is strict mode (only consecutive minutes), the
 * standard mode passes the configured gap. Pure.
 *
 * @param int[] $minutes
 * @return array<int,array{0:int,1:int}>
 */
function tb_presence_spans(array $minutes, int $gap): array {
    $minutes = array_values(array_unique(array_map('intval', $minutes)));
    sort($minutes);
    $spans = [];
    $start = $prev = null;
    foreach ($minutes as $m) {
        if ($start === null) { $start = $prev = $m; continue; }
        if ($m - $prev - 1 <= $gap) { $prev = $m; continue; }
        $spans[] = [$start, $prev];
        $start = $prev = $m;
    }
    if ($start !== null) $spans[] = [$start, $prev];
    return $spans;
}

function tb_presence_valid_day(string $day): bool {
    return (bool)preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

/** Epoch second of the local midnight that opens $day. */
function tb_presence_day_start(string $day, DateTimeZone $tz): int {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $day, $tz);
    return $d ? $d->getTimestamp() : 0;
}

/** The local calendar day (Y-m-d) an epoch second falls on. */
function tb_presence_day_of(int $ts, DateTimeZone $tz): string {
    return (new DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('Y-m-d');
}

function tb_presence_add_days(string $day, int $n, DateTimeZone $tz): string {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $day, $tz);
    if (!$d) return $day;
    return $d->modify(($n >= 0 ? '+' : '') . $n . ' day')->format('Y-m-d');
}

/** Every day from $from to $to inclusive (at most 400). */
function tb_presence_days_between(string $from, string $to, DateTimeZone $tz): array {
    $days = [];
    for ($d = $from; $d <= $to && count($days) < 400; $d = tb_presence_add_days($d, 1, $tz)) $days[] = $d;
    return $days;
}

/**
 * Splits spans at local midnights: day => seconds, sessions (spans touching
 * the day), first (epoch of the first active second) and last (epoch of the
 * end of the last one). Honest on 23/25 hour DST days. Pure.
 */
function tb_presence_split_by_day(array $spans, DateTimeZone $tz): array {
    $out = [];
    foreach ($spans as $span) {
        $from = (int)$span[0] * 60;
        $to = ((int)$span[1] + 1) * 60;
        while ($from < $to) {
            $day = tb_presence_day_of($from, $tz);
            $next = tb_presence_day_start(tb_presence_add_days($day, 1, $tz), $tz);
            if ($next <= $from) $next = $from + 86400;
            $segEnd = min($to, $next);
            if (!isset($out[$day])) $out[$day] = ['seconds' => 0, 'sessions' => 0, 'first' => $from, 'last' => $segEnd];
            $out[$day]['seconds'] += $segEnd - $from;
            $out[$day]['sessions']++;
            $out[$day]['first'] = min($out[$day]['first'], $from);
            $out[$day]['last'] = max($out[$day]['last'], $segEnd);
            $from = $segEnd;
        }
    }
    return $out;
}

/** '1h 05m', '45m', '<1m' or '0m'. Pure. */
function tb_presence_duration(int $seconds): string {
    if ($seconds <= 0) return '0m';
    $m = intdiv($seconds, 60);
    if ($m === 0) return '<1m';
    $h = intdiv($m, 60);
    return $h > 0 ? sprintf('%dh %02dm', $h, $m % 60) : $m . 'm';
}

/**
 * Per-user, per-day numbers computed LIVE from the raw minutes of the days
 * $fromDay..$toDay. The read is padded by the gap on both sides so a span
 * crossing the range border merges correctly, then clipped to the range.
 *
 * @return array<int,array<string,array{seconds:int,sessions:int,first:int,last:int}>>
 */
function tb_presence_raw_days(PDO $pdo, ?array $userIds, string $fromDay, string $toDay, DateTimeZone $tz, int $gap): array {
    if (($userIds !== null && !$userIds) || !tb_presence_ready($pdo)) return [];
    $from = tb_presence_day_start($fromDay, $tz);
    $to = tb_presence_day_start(tb_presence_add_days($toDay, 1, $tz), $tz);
    $pad = ($gap + 1) * 60;
    $sql = 'SELECT user_id, minute_ts FROM presence_minutes WHERE minute_ts >= ? AND minute_ts < ?';
    $params = [intdiv($from - $pad, 60), intdiv($to + $pad, 60)];
    if ($userIds !== null) {
        $sql .= ' AND user_id IN (' . tb_in_placeholders(count($userIds)) . ')';
        array_push($params, ...array_map('intval', $userIds));
    }
    $sql .= ' ORDER BY user_id, minute_ts';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $result = [];
    $cur = null;
    $mins = [];
    $flush = function () use (&$result, &$cur, &$mins, $gap, $tz, $fromDay, $toDay): void {
        if ($cur === null || !$mins) return;
        foreach (tb_presence_split_by_day(tb_presence_spans($mins, $gap), $tz) as $day => $stat) {
            if ($day >= $fromDay && $day <= $toDay) $result[$cur][$day] = $stat;
        }
    };
    while (($row = $st->fetch(PDO::FETCH_NUM)) !== false) {
        $uid = (int)$row[0];
        if ($uid !== $cur) { $flush(); $cur = $uid; $mins = []; }
        $mins[] = (int)$row[1];
    }
    $st->closeCursor();
    $flush();
    return $result;
}

/**
 * The report: per-user, per-day active time for $fromDay..$toDay. Days the
 * rollup already closed come from presence_daily, newer days are computed
 * live, so the answer is the same whether or not the cron job has run.
 *
 * @return array<int,array<string,array{seconds:int,sessions:int,first:int,last:int}>>
 */
function tb_presence_report(PDO $pdo, ?array $userIds, string $fromDay, string $toDay, bool $strict, ?array $settings = null): array {
    if (!tb_presence_ready($pdo)) return [];
    $settings ??= tb_presence_settings($pdo);
    $tz = new DateTimeZone($settings['timezone']);
    $rolled = $settings['rolled_through'];
    $result = [];
    if ($rolled !== null && $fromDay <= min($toDay, $rolled)) {
        $sql = 'SELECT user_id, day, active_seconds, strict_seconds, sessions, strict_sessions, first_ts, last_ts FROM presence_daily WHERE day >= ? AND day <= ?';
        $params = [$fromDay, min($toDay, $rolled)];
        if ($userIds !== null) {
            if (!$userIds) return [];
            $sql .= ' AND user_id IN (' . tb_in_placeholders(count($userIds)) . ')';
            array_push($params, ...array_map('intval', $userIds));
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $seconds = (int)($strict ? $r['strict_seconds'] : $r['active_seconds']);
            if ($seconds <= 0) continue;
            $result[(int)$r['user_id']][(string)$r['day']] = [
                'seconds' => $seconds,
                'sessions' => (int)($strict ? $r['strict_sessions'] : $r['sessions']),
                'first' => (int)$r['first_ts'],
                'last' => (int)$r['last_ts'],
            ];
        }
        $st->closeCursor();
    }
    $liveFrom = $rolled === null ? $fromDay : max($fromDay, tb_presence_add_days($rolled, 1, $tz));
    if ($liveFrom <= $toDay) {
        foreach (tb_presence_raw_days($pdo, $userIds, $liveFrom, $toDay, $tz, $strict ? 0 : $settings['gap_minutes']) as $uid => $days) {
            foreach ($days as $day => $stat) $result[$uid][$day] = $stat;
        }
    }
    return $result;
}

/** One user's active spans [startTs, endTs) on one day, for the timeline strip. */
function tb_presence_day_spans(PDO $pdo, int $userId, string $day, bool $strict, ?array $settings = null): array {
    if (!tb_presence_ready($pdo)) return [];
    $settings ??= tb_presence_settings($pdo);
    $tz = new DateTimeZone($settings['timezone']);
    $gap = $strict ? 0 : $settings['gap_minutes'];
    $from = tb_presence_day_start($day, $tz);
    $to = tb_presence_day_start(tb_presence_add_days($day, 1, $tz), $tz);
    $pad = ($gap + 1) * 60;
    $st = $pdo->prepare('SELECT minute_ts FROM presence_minutes WHERE user_id=? AND minute_ts >= ? AND minute_ts < ? ORDER BY minute_ts');
    $st->execute([$userId, intdiv($from - $pad, 60), intdiv($to + $pad, 60)]);
    $mins = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $st->closeCursor();
    $out = [];
    foreach (tb_presence_spans($mins, $gap) as $s) {
        $a = max($from, $s[0] * 60);
        $b = min($to, ($s[1] + 1) * 60);
        if ($b > $a) $out[] = [$a, $b];
    }
    return $out;
}

/**
 * Resolves a period choice into inclusive local days. Presets: today,
 * yesterday, 7d (last 7 days incl. today), 30d, week / lastweek (Monday to
 * Sunday), custom (from/to dates, swapped when reversed, capped at 366 days).
 * An unknown choice falls back to 7d. Pure given $now.
 */
function tb_presence_period(string $preset, ?string $from, ?string $to, DateTimeZone $tz, ?int $now = null): array {
    $today = tb_presence_day_of($now ?? time(), $tz);
    $label = '';
    switch ($preset) {
        case 'today': $a = $b = $today; $label = 'Today'; break;
        case 'yesterday': $a = $b = tb_presence_add_days($today, -1, $tz); $label = 'Yesterday'; break;
        case '30d': $a = tb_presence_add_days($today, -29, $tz); $b = $today; $label = 'Last 30 days'; break;
        case 'week':
        case 'lastweek':
            $dow = (int)DateTimeImmutable::createFromFormat('!Y-m-d', $today, $tz)->format('N');   // 1 = Monday
            $monday = tb_presence_add_days($today, 1 - $dow, $tz);
            if ($preset === 'week') { $a = $monday; $b = $today; $label = 'This week'; }
            else { $a = tb_presence_add_days($monday, -7, $tz); $b = tb_presence_add_days($monday, -1, $tz); $label = 'Last week'; }
            break;
        case 'custom':
            $a = ($from !== null && tb_presence_valid_day($from)) ? $from : $today;
            $b = ($to !== null && tb_presence_valid_day($to)) ? $to : $today;
            if ($a > $b) [$a, $b] = [$b, $a];
            $floor = tb_presence_add_days($b, -365, $tz);
            if ($a < $floor) $a = $floor;
            $label = 'Custom period';
            break;
        default:
            $preset = '7d';
            $a = tb_presence_add_days($today, -6, $tz); $b = $today; $label = 'Last 7 days';
    }
    return ['preset' => $preset, 'from' => $a, 'to' => $b, 'label' => $label];
}

/**
 * The cron side: folds every CLOSED day (ended more than the gap ago, so a
 * late input could still have merged) into presence_daily, both modes, then
 * advances the presence_rolled_through watermark. Idempotent, resumable and
 * bounded: at most $maxDays days per call. Returns the days rolled up.
 */
function tb_presence_rollup(PDO $pdo, ?int $now = null, int $maxDays = 31): int {
    if (!tb_presence_ready($pdo)) return 0;
    $now ??= time();
    $settings = tb_presence_settings($pdo);
    $tz = new DateTimeZone($settings['timezone']);
    $gap = $settings['gap_minutes'];
    if ($settings['rolled_through'] === null) {
        $st = $pdo->query('SELECT MIN(minute_ts) FROM presence_minutes');
        $min = $st->fetchColumn();
        $st->closeCursor();
        if ($min === false || $min === null) return 0;
        $next = tb_presence_day_of((int)$min * 60, $tz);
    } else {
        $next = tb_presence_add_days($settings['rolled_through'], 1, $tz);
    }
    $lastClosed = tb_presence_add_days(tb_presence_day_of($now - ($gap + 2) * 60, $tz), -1, $tz);
    $done = 0;
    while ($next <= $lastClosed && $done < $maxDays) {
        $std = tb_presence_raw_days($pdo, null, $next, $next, $tz, $gap);
        $strict = tb_presence_raw_days($pdo, null, $next, $next, $tz, 0);
        $pdo->beginTransaction();
        try {
            $del = $pdo->prepare('DELETE FROM presence_daily WHERE day=?');
            $del->execute([$next]);
            $del->closeCursor();
            $ins = $pdo->prepare('INSERT INTO presence_daily(user_id,day,active_seconds,strict_seconds,sessions,strict_sessions,first_ts,last_ts) VALUES(?,?,?,?,?,?,?,?)');
            foreach (array_unique(array_merge(array_keys($std), array_keys($strict))) as $uid) {
                $a = $std[$uid][$next] ?? null;
                $b = $strict[$uid][$next] ?? null;
                $first = min($a['first'] ?? PHP_INT_MAX, $b['first'] ?? PHP_INT_MAX);
                $last = max($a['last'] ?? 0, $b['last'] ?? 0);
                $ins->execute([$uid, $next, $a['seconds'] ?? 0, $b['seconds'] ?? 0, $a['sessions'] ?? 0, $b['sessions'] ?? 0, $first === PHP_INT_MAX ? 0 : $first, $last]);
                $ins->closeCursor();
            }
            tb_presence_settings_write($pdo, [TB_PRESENCE_SETTING_KEYS['rolled_through'] => $next]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        $next = tb_presence_add_days($next, 1, $tz);
        $done++;
    }
    return $done;
}

/**
 * The retention side of the cron call: deletes raw minutes older than the
 * configured days - but never a minute of a day the rollup has not folded in
 * yet, so no history is lost. Returns the rows deleted.
 */
function tb_purge_presence(PDO $pdo, ?int $now = null): int {
    if (!tb_presence_ready($pdo)) return 0;
    $settings = tb_presence_settings($pdo);
    if ($settings['retention_days'] === null || $settings['rolled_through'] === null) return 0;
    $now ??= time();
    $tz = new DateTimeZone($settings['timezone']);
    $rolledEnd = tb_presence_day_start(tb_presence_add_days($settings['rolled_through'], 1, $tz), $tz);
    $limit = min($now - $settings['retention_days'] * 86400, $rolledEnd);
    $st = $pdo->prepare('DELETE FROM presence_minutes WHERE minute_ts < ?');
    $st->execute([intdiv($limit, 60)]);
    $count = $st->rowCount();
    $st->closeCursor();
    return $count;
}

/* =====================================================================
 * Workflow automation MVP (#99, doc row T2): the data helpers behind the
 * per-status finish options and the worker pool. The finish backend (T7),
 * the status edit UI (T3) and the auto-assign engine (T5) all sit on
 * these, so every surface reads and writes the same row shapes and the
 * same validation. Completion statuses are the is_done=1 rows - the same
 * rule the task list and the sign-out checklist already speak - and
 * "active load" is the doc's capacity definition word for word: the tasks
 * a user holds that are neither archived nor in a completion status.
 * ===================================================================== */

/** The assign modes a finish option may carry: the schema ENUM spelled out
 * so the validator, the status edit form (T3) and the finish backend (T7)
 * share one source of truth. */
const STATUS_OUTCOME_ASSIGN_MODES = ['keep', 'unassign', 'creator', 'superior'];

/** Outcome validation (#99 T2): the friendly refusal for a finish-option
 * save, or NULL when the payload may land. The label is required and must
 * fit the schema's 100 characters, the assign mode must be one of the four
 * documented modes, and a picked next status must name an existing row - a
 * dangling next status would strand every task that picks the option
 * mid-finish (the T7 transaction could not resolve its own target).
 * $outcome is the raw form shape: missing fields read as unset, and
 * next_status_id '', 0 or NULL means "stay on this status". */
function outcome_validation_error(PDO $pdo, array $outcome): ?string {
    $label = trim((string)($outcome['label'] ?? ''));
    if ($label === '') return 'The label is required.';
    if (tb_char_length($label) > 100) return 'The label is limited to 100 characters.';
    if (!in_array((string)($outcome['assign_mode'] ?? ''), STATUS_OUTCOME_ASSIGN_MODES, true)) {
        return 'The assign mode must be one of: ' . implode(', ', STATUS_OUTCOME_ASSIGN_MODES) . '.';
    }
    $next = $outcome['next_status_id'] ?? null;
    if ($next !== null && (string)$next !== '' && (int)$next !== 0 && !status_exists($pdo, (int)$next)) {
        return 'The picked next status does not exist.';
    }
    return null;
}

/** The finish options of one status, in render order - the list the status
 * edit repeater (T3) renders and the finish form (T8) offers. */
function get_status_outcomes(PDO $pdo, int $statusId): array {
    $s = $pdo->prepare('SELECT * FROM status_outcomes WHERE status_id=? ORDER BY sort_order,id');
    $s->execute([$statusId]);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

/** Saves one finish option for a status: insert when the payload carries no
 * id, update when it does (the id is pinned to $statusId, so a stale or
 * foreign id can never move a row across statuses). An invalid payload or a
 * next status that does not exist throws - the callers surface the friendly
 * wording from outcome_validation_error() first, this is the data-layer
 * guard that keeps a rejected shape out of the table no matter who calls.
 * A checkbox reads through empty(): present-and-truthy is required-comment,
 * everything else ('', '0', NULL) is not. Returns the row id. */
function save_status_outcome(PDO $pdo, int $statusId, array $outcome): int {
    $error = outcome_validation_error($pdo, $outcome);
    if ($error !== null) throw new RuntimeException($error);
    if (!status_exists($pdo, $statusId)) throw new RuntimeException('The status does not exist.');
    $label = trim((string)($outcome['label'] ?? ''));
    $mode = (string)($outcome['assign_mode'] ?? '');
    $next = $outcome['next_status_id'] ?? null;
    $next = ($next === null || (string)$next === '' || (int)$next === 0) ? null : (int)$next;
    $require = !empty($outcome['require_comment']) ? 1 : 0;
    $sort = (int)($outcome['sort_order'] ?? 0);
    $id = (int)($outcome['id'] ?? 0);
    if ($id > 0) {
        // The existence read first: an UPDATE that changes nothing reports
        // zero affected rows on MySQL, and that must not read as "missing".
        $s = $pdo->prepare('SELECT COUNT(*) FROM status_outcomes WHERE id=? AND status_id=?');
        $s->execute([$id, $statusId]);
        if ((int)$s->fetchColumn() === 0) throw new RuntimeException('The finish option does not exist on this status.');
        $s = $pdo->prepare('UPDATE status_outcomes SET label=?, next_status_id=?, assign_mode=?, require_comment=?, sort_order=? WHERE id=?');
        $s->execute([$label, $next, $mode, $require, $sort, $id]);
        return $id;
    }
    $s = $pdo->prepare('INSERT INTO status_outcomes (status_id,label,next_status_id,assign_mode,require_comment,sort_order) VALUES (?,?,?,?,?,?)');
    $s->execute([$statusId, $label, $next, $mode, $require, $sort]);
    return (int)$pdo->lastInsertId();
}

/** Deletes one finish option by id; answers whether a row went away. */
function delete_status_outcome(PDO $pdo, int $outcomeId): bool {
    $s = $pdo->prepare('DELETE FROM status_outcomes WHERE id=?');
    $s->execute([$outcomeId]);
    return $s->rowCount() > 0;
}

/** The worker pool of one status, display-name ordered - the rows the
 * status edit multi-select (T3) renders and the auto-assign engine (T5)
 * picks from. last_assigned_at rides along so the round-robin read
 * ("longest time since last auto-assignment") never needs a second query. */
function get_status_workers(PDO $pdo, int $statusId): array {
    $s = $pdo->prepare('SELECT sw.user_id, sw.last_assigned_at, u.display_name
        FROM status_workers sw JOIN users u ON u.id=sw.user_id
        WHERE sw.status_id=? ORDER BY u.display_name, sw.user_id');
    $s->execute([$statusId]);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

/** Replaces the worker pool of one status with the picked users, in one
 * transaction: rows dropped from the list go away, kept rows keep their
 * last_assigned_at stamp (a re-save must never reset the round-robin
 * clock), new rows start with NULL. Unknown user ids are filtered - a
 * picker rendered next to a since-deleted account must not poison the pool.
 * Duplicates collapse; the doc keeps assignment atomic with a transaction
 * plus a re-check, not with dialect-specific lock syntax. */
function set_status_workers(PDO $pdo, int $statusId, array $userIds): void {
    if (!status_exists($pdo, $statusId)) throw new RuntimeException('The status does not exist.');
    $ids = [];
    foreach ($userIds as $uid) {
        $id = (int)$uid;
        if ($id > 0) $ids[$id] = true;
    }
    $ids = array_keys($ids);
    $known = [];
    if ($ids !== []) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $s = $pdo->prepare("SELECT id FROM users WHERE id IN ($in)");
        $s->execute($ids);
        $known = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
    }
    $pdo->beginTransaction();
    try {
        if ($known === []) {
            $pdo->prepare('DELETE FROM status_workers WHERE status_id=?')->execute([$statusId]);
        } else {
            $in = implode(',', array_fill(0, count($known), '?'));
            $pdo->prepare("DELETE FROM status_workers WHERE status_id=? AND user_id NOT IN ($in)")
                ->execute(array_merge([$statusId], $known));
            // The insert-if-missing idiom the presence heal already uses:
            // each dialect has its own verb, and a row that somehow already
            // stands stays untouched instead of erroring.
            $verb = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
            $ins = $pdo->prepare("$verb INTO status_workers (status_id,user_id) VALUES (?,?)");
            foreach ($known as $uid) {
                $ins->execute([$statusId, $uid]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Active load (#99 doc): how many tasks a user currently holds - assigned
 * to them, not archived, not in a completion status (is_done=1). T5's
 * free-worker read and T10's My tasks view compare this against
 * users.max_active_tasks; it is the same join the task list and the
 * sign-out checklist already count with, so the capacity math can never
 * disagree with the surfaces the numbers show on. */
function user_active_load(PDO $pdo, int $userId): int {
    $s = $pdo->prepare('SELECT COUNT(*) FROM tasks t
        JOIN statuses st ON st.id=t.status_id
        JOIN task_assignees ax ON ax.task_id=t.id
        WHERE ax.user_id=? AND t.archived_at IS NULL AND st.is_done=0');
    $s->execute([$userId]);
    return (int)$s->fetchColumn();
}

/* ---- Task #99 T5: the auto-assign engine -----------------------------------
 * The MVP doc's engine row: find_free_worker, auto_assign_task, queue_add and
 * process_queue. A task that ends up unassigned in a worker status goes to the
 * least-loaded free worker of that status's pool; when nobody is free it waits
 * in assign_queue (once per task) and process_queue serves it oldest-first as
 * soon as capacity appears (cron T9, the finish backend T7, the triggers T6).
 * The doc's skip rules: assigned, archived, completion status, empty pool.
 * Assignment is atomic with a transaction + re-check; the task_assignees PK
 * refuses a second row even when two callers race. Tests avoid FOR UPDATE
 * (SQLite) per the doc's data-model note.
 *
 * History: the engine also runs from the cron, where no session exists, so the
 * rows are written explicitly - the reopen_due_tasks (#31) pattern - with the
 * session user as actor when one exists and the task creator standing in on
 * the cron paths (task_history.user_id is nullable, #17).
 *
 * #147 WP-T2: "the status's pool" is now tb_status_pool() - the explicit
 * status_workers rows still win, and a status without them resolves an AUTO
 * pool (the task's own prefilter intersected with the users' #147 scope
 * rows), so every populated board's plain status is a pool status now. A
 * resolved-empty pool keeps the no-worker end state the same way "nobody
 * free" does: the task queues once with its announcement - never a silent
 * skip and never a silent assign to nobody. */

/** The pool of one status in a task context (#147 WP-T2). Explicit
 * status_workers rows still win over everything. Otherwise the pool is the
 * AUTO pool: every unblocked user+admin matching the prefilter - the task's
 * own department (via its workflow), workflow, project and the status itself,
 * each narrowed further by the users' #147 scope rows where the user has
 * them (no rows for a type = "all" for that type). A NULL context value
 * (a task without a workflow, a workflow without a department, a project-less
 * task or the bare preview) does not narrow that dimension: the board-wide
 * multiselect convention "empty select = all" carries over. Returns the
 * get_status_workers() row shape (user_id, display_name, last_assigned_at
 * always NULL on the auto side - the round-robin stamp only rides explicit
 * rows), display-name ordered like every picker read.
 *
 * $task carries the raw tasks row (only workflow_id and project_id are
 * read); null resolves the bare context - the status edit page's "all"
 * preview. */
function tb_status_pool(PDO $pdo, int $statusId, ?array $task = null): array {
    $rows = get_status_workers($pdo, $statusId);
    if ($rows !== []) return $rows;
    $pf = ['role' => null, 'department' => null, 'workflow' => null, 'project' => null, 'status' => $statusId];
    if ($task !== null) {
        $wfId = (int)($task['workflow_id'] ?? 0);
        $pf['workflow'] = $wfId > 0 ? $wfId : null;
        $prId = (int)($task['project_id'] ?? 0);
        $pf['project'] = $prId > 0 ? $prId : null;
        if ($pf['workflow'] !== null) {
            $s = $pdo->prepare('SELECT department_id FROM workflows WHERE id=?');
            $s->execute([$pf['workflow']]);
            $deptId = (int)($s->fetchColumn() ?: 0);
            $pf['department'] = $deptId > 0 ? $deptId : null;
        }
    }
    return tb_status_pool_candidates($pdo, $pf);
}

/** The users matching one prefilter (#147 WP-T2/WP-T4): the auto pool's
 * candidate list and the status edit page's prefiltered pick list + live
 * preview. $pf keys - role ('admin', 'user' or null = both roles),
 * department / workflow / project / status (int id or null = all). A user
 * matches a dimension when they carry no scope rows for it ("all") or the
 * dimension's id stands in their rows; a null dimension narrows nothing.
 * Blocked accounts never match (the pool auto-assigns only into active
 * accounts). */
function tb_status_pool_candidates(PDO $pdo, array $pf): array {
    $sql = 'SELECT u.id AS user_id, u.display_name, CAST(NULL AS CHAR) AS last_assigned_at
        FROM users u WHERE u.blocked=0';
    $params = [];
    if (($pf['role'] ?? null) === 'admin' || ($pf['role'] ?? null) === 'user') {
        $sql .= ' AND u.role=?';
        $params[] = $pf['role'];
    }
    foreach (['department', 'workflow', 'project', 'status'] as $type) {
        $val = $pf[$type] ?? null;
        if ($val === null || (int)$val <= 0) continue;
        $val = (int)$val;
        // No rows for the type = the user is "all" for it; rows present =
        // the id must stand in them. One correlated pair of EXISTS reads,
        // per dimension - the same per-user opt-in semantics the WP-T1 doc
        // pins, expressed so both dialects index it the same way.
        $sql .= " AND (NOT EXISTS(SELECT 1 FROM user_scopes q WHERE q.user_id=u.id AND q.scope_type='$type')"
            . ' OR EXISTS(SELECT 1 FROM user_scopes q WHERE q.user_id=u.id AND q.scope_type=' . "'$type'" . ' AND q.scope_id=?))';
        $params[] = $val;
    }
    $sql .= ' ORDER BY u.display_name, u.id';
    $s = $pdo->prepare($sql);
    $s->execute($params);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

function tb_auto_assign_actor(array $task): ?int {
    $sessionId = (int)(user()['id'] ?? 0);
    if ($sessionId > 0) return $sessionId;
    $creator = (int)($task['created_by'] ?? 0);
    return $creator > 0 ? $creator : null;
}

function tb_auto_assign_history(PDO $pdo, int $taskId, ?int $actorId, string $event, string $details = ''): void {
    // history() reads user() and would crash on the session-less cron paths;
    // the explicit insert mirrors reopen_due_tasks and keeps the #58 fan-out.
    $pdo->prepare('INSERT INTO task_history(task_id,user_id,event,details,created_at) VALUES(?,?,?,?,?)')
        ->execute([$taskId, $actorId, $event, $details, time()]);
    if ($actorId !== null && $actorId > 0) {
        tb_notify_task_assignees($pdo, $taskId, $actorId, $event, (int)$pdo->lastInsertId());
    }
}

/** #147 WP-T2: the free-worker read resolves through tb_status_pool() - the
 * explicit rows win, else the task-context auto pool. The pick order is
 * unchanged: least active load first, then the round-robin stamp (never-
 * assigned workers before assigned ones, oldest stamp next - auto-pool
 * workers carry no row, so their stamp is NULL and the user id breaks the
 * tie deterministically). The stamp UPDATE in auto_assign_task() stays an
 * UPDATE on purpose: an auto-pool status must not grow explicit rows as a
 * side effect of an assignment ("no rows = auto" is the visible state). */
function find_free_worker(PDO $pdo, int $statusId, ?array $task = null): ?array {
    // Free = active load below the user's own max_active_tasks cap, computed
    // with the exact user_active_load() definition (assigned, not archived,
    // not in a completion status). Pick: lowest load first, then the
    // round-robin stamp - never-assigned workers before assigned ones, oldest
    // stamp next - and the user id as the deterministic tie-break. The pool
    // itself comes from tb_status_pool(): explicit rows win, else the
    // task-context auto pool (#147 WP-T2).
    $pool = tb_status_pool($pdo, $statusId, $task);
    if ($pool === []) return null;
    $ids = array_values(array_unique(array_map(fn(array $r): int => (int)$r['user_id'], $pool)));
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $loadSql = '(SELECT COUNT(*) FROM tasks t
            JOIN statuses st ON st.id=t.status_id
            JOIN task_assignees ax ON ax.task_id=t.id
            WHERE ax.user_id=u.id AND t.archived_at IS NULL AND st.is_done=0)';
    // The stamp rides the LEFT JOINED explicit row: auto-pool workers carry
    // none (NULL = "never assigned", first in the round-robin read), and the
    // same query answers both pool modes unchanged.
    $s = $pdo->prepare('SELECT u.id AS user_id, u.display_name, sw.last_assigned_at, ' . $loadSql . ' AS active_load
        FROM users u LEFT JOIN status_workers sw ON sw.status_id=? AND sw.user_id=u.id
        WHERE u.id IN (' . $ph . ') AND ' . $loadSql . ' < u.max_active_tasks
        ORDER BY active_load ASC, (sw.last_assigned_at IS NULL) DESC, sw.last_assigned_at ASC, u.id ASC
        LIMIT 1');
    $s->execute(array_merge([$statusId], $ids));
    $row = $s->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function queue_add(PDO $pdo, int $taskId): bool {
    // Once per task: the PK refuses the second row; the driver-specific
    // ignore keeps the refused insert silent (the set_status_workers pattern).
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $sql = $driver === 'mysql'
        ? 'INSERT IGNORE INTO assign_queue(task_id) VALUES(?)'
        : 'INSERT OR IGNORE INTO assign_queue(task_id) VALUES(?)';
    $st = $pdo->prepare($sql);
    $st->execute([$taskId]);
    return $st->rowCount() > 0;
}

function tb_roster_cleared(array $oldIds, array $newIds): bool {
    // #156: the save's roster predicate - a previously NON-empty roster that
    // the save lands on as EMPTY. That shape is a deliberate removal ("leave
    // nobody"), not a vacancy for the auto-assign engine to fill; the callers
    // use it to keep the engine out of the removal save.
    return count($oldIds) > 0 && count($newIds) === 0;
}

function tb_explicit_unassign_stickies(PDO $pdo, int $taskId): void {
    // #156: the deliberate-unassignment bookkeeping. The callers skip the
    // engine hand-off when the save cleared a non-empty roster, and this drops
    // any pending assign_queue row, so the scheduler cannot resurrect the task
    // behind the save's back - "unassigned" is the final state the save wrote.
    $pdo->prepare('DELETE FROM assign_queue WHERE task_id=?')->execute([$taskId]);
}

/**
 * The completion-status id set the auto-assign engine skips (#198): the
 * is_done=1 rows PLUS each workflow's terminal status (the max sort_order
 * row of every workflow). The flag is the primary source; the terminal rule
 * covers the boards whose completion rows were created without the flag -
 * exactly the #198 live shape, where the engine auto-assigned a task into
 * the workflow's last column because the flag sat at 0. One read per call.
 */
function tb_completion_status_ids(PDO $pdo): array
{
    $ids = array_map('intval', $pdo->query('SELECT id FROM statuses WHERE is_done=1')->fetchAll(PDO::FETCH_COLUMN));
    try {
        $rows = $pdo->query('SELECT ws.status_id FROM workflow_statuses ws'
            . ' JOIN (SELECT workflow_id, MAX(sort_order) AS mx FROM workflow_statuses GROUP BY workflow_id) m'
            . ' ON m.workflow_id=ws.workflow_id AND m.mx=ws.sort_order')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $rows = [];
    }
    foreach ($rows as $r) $ids[] = (int)$r['status_id'];
    return array_values(array_unique($ids));
}

function auto_assign_task(PDO $pdo, int $taskId): bool {
    // Skip rules first: unknown task, archived, already assigned, or parked in
    // a completion status - none of these may be auto-assigned. workflow_id
    // and project_id ride along: the #147 WP-T2 auto pool prefilters through
    // the task's own properties.
    $s = $pdo->prepare('SELECT t.id, t.status_id, t.created_by, t.archived_at, t.workflow_id, t.project_id, st.is_done,
            (SELECT COUNT(*) FROM task_assignees ax WHERE ax.task_id=t.id) assignees
        FROM tasks t JOIN statuses st ON st.id=t.status_id WHERE t.id=?');
    $s->execute([$taskId]);
    $task = $s->fetch(PDO::FETCH_ASSOC);
    // #198: completion means the is_done flag OR the workflow's terminal
    // status - the flag alone let the engine assign into a workflow's last
    // column when the flag was left unset (the save-path incident face).
    if (!$task || $task['archived_at'] !== null || (int)$task['assignees'] > 0
        || in_array((int)$task['status_id'], tb_completion_status_ids($pdo), true)) {
        return false;
    }
    // #147 WP-T2: the pool is the task-context resolution (explicit rows win,
    // else the auto pool). A resolved-EMPTY pool no longer skips silently: it
    // takes the same queued path as "nobody free" - the task waits with its
    // announcement instead of vanishing, and never gets assigned to nobody.
    $worker = find_free_worker($pdo, (int)$task['status_id'], $task);
    if ($worker === null) {
        // Nobody free: queue once, announce once. A repeat call finds the row
        // already present and stays silent - no duplicate history rows.
        if (queue_add($pdo, $taskId)) {
            tb_auto_assign_history($pdo, $taskId, tb_auto_assign_actor($task), 'Queued for assignment',
                'No free worker in the status pool; waiting for capacity.');
        }
        return false;
    }
    // Transaction + re-check (the doc's atomicity rule): the re-read inside
    // the transaction plus the task_assignees PK keep concurrent callers from
    // double-assigning the same task.
    $assigned = false;
    $pdo->beginTransaction();
    try {
        $re = $pdo->prepare('SELECT COUNT(*) FROM task_assignees WHERE task_id=?');
        $re->execute([$taskId]);
        if ((int)$re->fetchColumn() === 0) {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $ins = $pdo->prepare($driver === 'mysql'
                ? 'INSERT IGNORE INTO task_assignees(task_id,user_id) VALUES(?,?)'
                : 'INSERT OR IGNORE INTO task_assignees(task_id,user_id) VALUES(?,?)');
            $ins->execute([$taskId, (int)$worker['user_id']]);
            $assigned = $ins->rowCount() > 0;
        }
        if ($assigned) {
            $pdo->prepare('UPDATE status_workers SET last_assigned_at=? WHERE status_id=? AND user_id=?')
                ->execute([date('Y-m-d H:i:s'), (int)$task['status_id'], (int)$worker['user_id']]);
            $pdo->prepare('DELETE FROM assign_queue WHERE task_id=?')->execute([$taskId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if ($assigned) {
        tb_auto_assign_history($pdo, $taskId, tb_auto_assign_actor($task), 'Auto-assigned to ' . $worker['display_name'],
            'Picked by the auto-assign engine (least active load, round-robin).');
    }
    return $assigned;
}

function process_queue(PDO $pdo, int $limit = 50): array {
    // Oldest first; every row re-checks the skip rules before an assignment is
    // tried, so stale rows never block the live ones. $limit is an internal
    // int, safe to interpolate. Returns the cron output line's counters (T9):
    // assigned, dropped (stale rows removed) and still-queued. A drop because
    // the task reached a completion status is also logged on the task's
    // timeline (#187) - the queued announcement promised a worker and the
    // promise dying deserves a visible record.
    $rows = $pdo->query('SELECT q.task_id FROM assign_queue q ORDER BY q.queued_at ASC, q.task_id ASC LIMIT ' . $limit)
        ->fetchAll(PDO::FETCH_ASSOC);
    $res = ['assigned' => 0, 'dropped' => 0, 'queued' => 0];
    foreach ($rows as $row) {
        $taskId = (int)$row['task_id'];
        $s = $pdo->prepare('SELECT t.id, t.archived_at, t.status_id, t.created_by, t.workflow_id, t.project_id, st.is_done, st.name AS status_name,
                (SELECT COUNT(*) FROM task_assignees ax WHERE ax.task_id=t.id) assignees
            FROM tasks t JOIN statuses st ON st.id=t.status_id WHERE t.id=?');
        $s->execute([$taskId]);
        $state = $s->fetch(PDO::FETCH_ASSOC);
        // Stale: the task is gone, archived, already assigned, sits in a
        // completion status, or its status's pool resolved empty since the
        // row was written - the entry can never be served, remove it. The
        // #147 WP-T2 pool read decides the last one: a status without
        // explicit rows resolves its auto pool from the task's own context,
        // so a bare status_workers count would drop live rows on every
        // auto-pool status.
        if (!$state || $state['archived_at'] !== null || (int)$state['assignees'] > 0
            || in_array((int)$state['status_id'], tb_completion_status_ids($pdo), true)
            || tb_status_pool($pdo, (int)$state['status_id'], $state) === []) {
            $pdo->prepare('DELETE FROM assign_queue WHERE task_id=?')->execute([$taskId]);
            // #187: the completion-status drop is announced on the task. The
            // queue announcement ("Queued for assignment") promised a worker;
            // with the task parked in a completion status the promise dies
            // with the row, and the ticket timeline is the only place the
            // wait was visible - so the same timeline carries the drop. The
            // other stale shapes stay silent: the task is gone (nothing to
            // log), archived or already assigned (their own history rows
            // already tell that story).
            if ($state && in_array((int)$state['status_id'], tb_completion_status_ids($pdo), true)) {
                tb_auto_assign_history($pdo, $taskId, tb_auto_assign_actor($state), 'Queue row dropped',
                    'The auto-assign queue row was removed: the task sits in the completion status "'
                    . (string)$state['status_name'] . '", so no worker will be picked for it.');
            }
            $res['dropped']++;
            continue;
        }
        if (auto_assign_task($pdo, $taskId)) {
            $res['assigned']++;
        } else {
            $res['queued']++;
        }
    }
    return $res;
}

/* ---- Task #99 T10: the queue counter ---------------------------------------
 * The Administration page's assign-queue stat: how many tasks are waiting in
 * assign_queue for a free worker of their status pool right now. A guarded
 * read on purpose - an install that has not absorbed the T1 migration yet
 * (the table is created on the first boot after it) simply counts 0 instead
 * of erroring the admin hub. */
function tb_assign_queue_size(PDO $pdo): int {
    if (!tb_table_exists($pdo, 'assign_queue')) {
        return 0;
    }
    return (int)$pdo->query('SELECT COUNT(*) FROM assign_queue')->fetchColumn();
}

/* ---- Task #206: the board poll's session-lock release ----------------------
 * The board poll (?page=kanban&flow=waterflow, refetched every poll_seconds)
 * renders the FULL board page - the heaviest render on the host - and while
 * it runs, PHP holds the session file's write lock, so ANY same-session
 * request (a ticket click queued behind an in-flight poll) waits for the
 * whole render before it even starts (the #206 diagnosis: 545ms alone vs
 * 5222ms behind a poll; clicks reading as "can not open tickets").
 * The boot section above (auth, idle stamp, presence touches, the action
 * dispatcher's POST writes) has finished every session write by the time the
 * render branches begin, so a read-only GET board render needs no lock at
 * all. The decision rides this one pure helper so the pins can hold it:
 * a GET with no pending flash releases; anything else (POST actions, a
 * render carrying a flash whose consume-unset must persist) keeps the lock. */
function tb_session_release_allowed(string $method, array $session): bool {
    return $method === 'GET'
        && empty($session['flash'])
        && empty($session['flash_class']);
}
