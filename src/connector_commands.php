<?php
declare(strict_types=1);

require_once __DIR__ . '/MessengerInterface.php';
require_once __DIR__ . '/MessengerMessage.php';

/**
 * The admin command handler (task #67, sub-task of the connector epic #18,
 * spec v4 section 13 item 13 = section 9) - the fixed MVP command set a
 * mapped sender runs through the connector, permission-checked against the
 * SAME rules the web UI enforces and answered through the SAME account the
 * command arrived on:
 *
 *   /help              - the command list (also the unknown-command answer)
 *   /list              - the user's open tasks, latest 10 (id, title, status)
 *   /status <id>       - title, status, assignees, last comment
 *   /comment <id> <text> - adds a comment as the user (the web parity:
 *                        task exists + non-empty text, the #280 reference
 *                        pass runs on the body - #task references become
 *                        relates_to links, @mentions ping)
 *   /new <title>       - creates a ticket like an intake message: the
 *                        account's routing chain when the account is an
 *                        intake account, the classic default (first
 *                        non-done status) on a commands-only bot; the
 *                        account's default ticket type when set
 *
 * Permission parity (section 9): the board shows every task to every
 * signed-in user, so /list (assigned to the user), /status (exists) and
 * /comment (exists + non-empty) mirror exactly the web guards; /new rides
 * the same defaults the create form resolves. Everything runs as the
 * mapped user - the verdict the classifier hands over carries the
 * messenger_senders row and its user_id.
 *
 * The email authentication gate (v4 item 14, section 10) lands BEFORE this
 * dispatch: item 14's check turns an unauthenticated email command into an
 * outsider message at classification, so the handler itself trusts the
 * verdict it receives.
 *
 * Failure posture: a command that cannot run answers its reason (not
 * found, empty text, unmapped sender); a failed ANSWER send is reported on
 * the poll's error list and never retried - the message is already marked
 * seen by the pipeline, a resend would double-run the command.
 */

/** The command list - the /help answer and the unknown-command fallback. */
function tb_connector_commands_help(): string
{
    return "Commands:\n"
        . "/help - this list\n"
        . "/list - your open tasks (latest 10)\n"
        . "/status <id> - ticket summary\n"
        . "/comment <id> <text> - comment as you\n"
        . "/new <title> - create a ticket";
}

/**
 * Splits the command line (section 9: the command is the first body line):
 * the lowercase word after the leading "/", the remainder of that line as
 * the argument and the rest of the body for the multi-line commands.
 * kind 'none' when the body carries no command (the caller only dispatches
 * classified commands, so this answers an already-slash'd first line).
 *
 * @return array{kind: string, cmd: string, arg: string, rest: string}
 */
function tb_connector_command_parse(string $body): array
{
    $lines = preg_split('/\r\n|\r|\n/', $body) ?: [];
    $first = trim((string)($lines[0] ?? ''));
    $rest = trim(implode("\n", array_slice($lines, 1)));
    if ($first === '' || !str_starts_with($first, '/')) {
        return ['kind' => 'none', 'cmd' => '', 'arg' => '', 'rest' => ''];
    }
    $slashless = ltrim(substr($first, 1));
    if ($slashless === '') {
        return ['kind' => 'unknown', 'cmd' => '', 'arg' => '', 'rest' => $rest];
    }
    $parts = preg_split('/\s+/', $slashless, 2) ?: [$slashless];
    return [
        'kind' => 'known',
        'cmd' => mb_strtolower((string)$parts[0]),
        'arg' => trim((string)($parts[1] ?? '')),
        'rest' => $rest,
    ];
}

/**
 * Runs one classified command and answers the sender through the same
 * account. Returns the poll note plus an error text when the ANSWER send
 * failed (the command's side effects, if any, have already happened).
 *
 * @param array<string, mixed> $account the messenger_accounts row
 * @param array<string, mixed> $mappedUser the messenger_senders row of the sender
 * @return array{note: string, error: string}
 */
function tb_connector_command_handle(PDO $pdo, array $account, array $mappedUser, MessengerMessage $message, MessengerInterface $adapter): array
{
    $sender = $message->sender();
    $parsed = tb_connector_command_parse($message->body());

    $userId = (int)($mappedUser['user_id'] ?? 0);
    $user = $userId > 0 ? tb_connector_user_row($pdo, $userId) : null;
    if ($user === null) {
        return tb_connector_command_answer(
            $adapter,
            $sender,
            'Task board commands',
            'Your sender address is not mapped to a board user, so commands are not available.',
            'admin command from ' . $sender . ' refused: the sender row maps to no board user',
            ''
        );
    }

    if ($parsed['kind'] !== 'known') {
        return tb_connector_command_answer(
            $adapter,
            $sender,
            'Task board commands',
            tb_connector_commands_help(),
            'admin command from ' . $sender . ': unknown command, help sent',
            ''
        );
    }

    switch ($parsed['cmd']) {
        case 'help':
            return tb_connector_command_answer(
                $adapter, $sender, 'Task board commands', tb_connector_commands_help(),
                'admin command from ' . $sender . ': /help answered', ''
            );
        case 'list':
            return tb_connector_command_list($pdo, $adapter, $message, $user);
        case 'status':
            return tb_connector_command_status($pdo, $adapter, $message, $user, $parsed['arg']);
        case 'comment':
            return tb_connector_command_comment($pdo, $adapter, $message, $user, $parsed['arg'], $parsed['rest'], (string)($account['name'] ?? 'connector'));
        case 'new':
            return tb_connector_command_new($pdo, $adapter, $message, $user, $account, $parsed['arg'], $parsed['rest']);
        default:
            return tb_connector_command_answer(
                $adapter,
                $sender,
                'Task board commands',
                tb_connector_commands_help(),
                'admin command from ' . $sender . ': unknown command /' . $parsed['cmd'] . ', help sent',
                ''
            );
    }
}

/** Sends one answer; folds the send verdict into the returned note/error. */
function tb_connector_command_answer(MessengerInterface $adapter, string $recipient, string $subject, string $body, string $note, string $sendErrorNote): array
{
    if (!$adapter->send($recipient, $subject, $body)) {
        return [
            'note' => $sendErrorNote !== '' ? $sendErrorNote : $note,
            'error' => 'command answer send failed: ' . tb_connector_adapter_error($adapter),
        ];
    }
    return ['note' => $note, 'error' => ''];
}

/** The email spoofing guard (#68, v4 item 14, section 10): an email admin
 * command is honoured only when the receiving server's Authentication-Results
 * header shows SPF/DKIM pass. The raw header rides MessengerMessage from the
 * email adapter (#22); telegram chat ids are trusted and never reach this
 * check (the caller gates on the account's adapter type). Fail-closed on
 * purpose: a missing header, a junk header, or spf/dkim at fail/softfail/
 * none all answer false - the caller treats the message as an outsider.
 * FLAGGED JUDGMENT CALL: "SPF/DKIM pass" is read as EITHER mechanism
 * passing - a strict AND would refuse a legitimately forwarded admin mail
 * (forwarding breaks SPF, DKIM survives), and both mechanisms failing (or
 * one failing while the other never ran) still refuses, so the guard is
 * fail-closed on every shape the header can take. */
function tb_connector_email_auth_pass(string $authResult): bool
{
    $authResult = strtolower(trim($authResult));
    if ($authResult === '') return false;
    foreach (['spf', 'dkim'] as $mechanism) {
        if (preg_match('/[;\s]' . $mechanism . '=pass(?=[;\s]|$)/', $authResult) === 1) return true;
    }
    return false;
}

/** The board user row the commands act as; null when the mapping dangles. */
function tb_connector_user_row(PDO $pdo, int $userId): ?array
{
    if ($userId <= 0) return null;
    $s = $pdo->prepare('SELECT id, username, display_name, role FROM users WHERE id = ?');
    $s->execute([$userId]);
    $row = $s->fetch();
    return $row === false ? null : $row;
}

/** /list - the user's open tasks, latest 10 (id, title, status). */
function tb_connector_command_list(PDO $pdo, MessengerInterface $adapter, MessengerMessage $message, array $user): array
{
    $s = $pdo->prepare('SELECT t.id, t.title, st.name AS status_name FROM tasks t '
        . 'JOIN statuses st ON st.id = t.status_id '
        . 'JOIN task_assignees ax ON ax.task_id = t.id '
        . 'WHERE ax.user_id = ? AND t.archived_at IS NULL AND st.is_done = 0 '
        . 'ORDER BY t.updated_at DESC, t.id DESC LIMIT 10');
    $s->execute([(int)$user['id']]);
    $rows = $s->fetchAll(PDO::FETCH_ASSOC);

    if ($rows === []) {
        return tb_connector_command_answer(
            $adapter, $message->sender(), 'Open tasks',
            'No open tasks assigned to you.',
            'admin command from ' . $message->sender() . ': /list answered (none)', ''
        );
    }
    $lines = [];
    foreach ($rows as $row) {
        $lines[] = '#' . (int)$row['id'] . ' ' . (string)$row['title'] . ' [' . (string)$row['status_name'] . ']';
    }
    return tb_connector_command_answer(
        $adapter, $message->sender(), 'Open tasks',
        "Your open tasks (latest 10):\n" . implode("\n", $lines),
        'admin command from ' . $message->sender() . ': /list answered (' . count($rows) . ' tasks)', ''
    );
}

/** /status <id> - title, status, assignees, last comment. */
function tb_connector_command_status(PDO $pdo, MessengerInterface $adapter, MessengerMessage $message, array $user, string $arg): array
{
    $id = (int)$arg;
    if ($id <= 0) {
        return tb_connector_command_answer(
            $adapter, $message->sender(), 'Task board commands',
            "Usage: /status <id>\n" . tb_connector_commands_help(),
            'admin command from ' . $message->sender() . ': /status without an id, usage sent', ''
        );
    }
    if (!task_exists($pdo, $id)) {
        return tb_connector_command_answer(
            $adapter, $message->sender(), 'Task board commands',
            'Task #' . $id . ' not found.',
            'admin command from ' . $message->sender() . ': /status ' . $id . ' - not found', ''
        );
    }
    $task = $pdo->query('SELECT t.id, t.title, t.archived_at, st.name AS status_name FROM tasks t JOIN statuses st ON st.id = t.status_id WHERE t.id = ' . $id)->fetch(PDO::FETCH_ASSOC);
    $assignees = $pdo->prepare('SELECT u.display_name FROM task_assignees ax JOIN users u ON u.id = ax.user_id WHERE ax.task_id = ? ORDER BY u.display_name');
    $assignees->execute([$id]);
    $names = array_column($assignees->fetchAll(PDO::FETCH_ASSOC), 'display_name');
    $last = $pdo->prepare('SELECT c.body, c.created_at, u.display_name AS author FROM comments c LEFT JOIN users u ON u.id = c.user_id WHERE c.task_id = ? ORDER BY c.created_at DESC, c.id DESC LIMIT 1');
    $last->execute([$id]);
    $comment = $last->fetch(PDO::FETCH_ASSOC);

    $body = '#' . $id . ' ' . (string)$task['title']
        . ($task['archived_at'] !== null ? ' (archived)' : '') . "\n"
        . 'Status: ' . (string)$task['status_name'] . "\n"
        . 'Assignees: ' . ($names === [] ? 'none' : implode(', ', $names));
    if ($comment !== false) {
        $when = date('Y-m-d H:i', (int)$comment['created_at']);
        $author = (string)($comment['author'] ?? 'Deleted user');
        $body .= "\nLast comment: " . $author . ' (' . $when . '): ' . tb_excerpt((string)$comment['body'], 300);
    } else {
        $body .= "\nLast comment: none";
    }
    return tb_connector_command_answer(
        $adapter, $message->sender(),
        '[#' . $id . '] ' . (string)$task['title'],
        $body,
        'admin command from ' . $message->sender() . ': /status ' . $id . ' answered', ''
    );
}

/**
 * /comment <id> <text> - adds a comment as the user under the web parity:
 * the task must exist, the text must not be empty, the #280 reference pass
 * runs on the body. The history row is written directly (no web session
 * exists on a poll) with the mapped user as the actor.
 */
function tb_connector_command_comment(PDO $pdo, MessengerInterface $adapter, MessengerMessage $message, array $user, string $arg, string $rest, string $accountName): array
{
    $id = 0;
    $text = '';
    if (preg_match('/^(\d{1,10})\b\s*(.*)$/s', $arg, $m)) {
        $id = (int)$m[1];
        $text = trim(trim($m[2]) . ($rest !== '' ? ($m[2] !== '' ? "\n" : '') . $rest : ''));
    }
    if ($id <= 0) {
        return tb_connector_command_answer(
            $adapter, $message->sender(), 'Task board commands',
            "Usage: /comment <id> <text>\n" . tb_connector_commands_help(),
            'admin command from ' . $message->sender() . ': /comment without an id, usage sent', ''
        );
    }
    if (!task_exists($pdo, $id)) {
        return tb_connector_command_answer(
            $adapter, $message->sender(), 'Task board commands',
            'Task #' . $id . ' not found.',
            'admin command from ' . $message->sender() . ': /comment ' . $id . ' - not found', ''
        );
    }
    if ($text === '') {
        return tb_connector_command_answer(
            $adapter, $message->sender(), 'Task board commands',
            'Comment cannot be empty.',
            'admin command from ' . $message->sender() . ': /comment ' . $id . ' refused empty text', ''
        );
    }

    $userId = (int)$user['id'];
    $pdo->prepare('INSERT INTO comments(task_id,user_id,body,created_at) VALUES(?,?,?,?)')
        ->execute([$id, $userId, $text, time()]);
    // The id is captured BEFORE the history insert below re-runs
    // lastInsertId on the same connection (the pipeline's own discipline).
    $commentId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO task_history(task_id,user_id,event,details,created_at) VALUES(?,?,?,?,?)')
        ->execute([$id, $userId, 'Comment added', $text, time()]);
    $historyId = (int)$pdo->lastInsertId();

    // The reference pass is the web comment path's own step; it reads the
    // acting user from the session, so the mapped user rides the session
    // for the call and the previous value comes back after it.
    $prior = $_SESSION['user'] ?? null;
    try {
        $_SESSION['user'] = ['id' => $userId, 'username' => (string)$user['username'], 'display_name' => (string)$user['display_name'], 'role' => (string)$user['role']];
        tb_task_text_apply_references($pdo, $id, $text, $historyId);
    } finally {
        if ($prior === null) unset($_SESSION['user']);
        else $_SESSION['user'] = $prior;
    }

    return tb_connector_command_answer(
        $adapter, $message->sender(),
        '[#' . $id . '] ' . (string)$pdo->query('SELECT title FROM tasks WHERE id = ' . $id)->fetchColumn(),
        'Comment added to #' . $id . '.',
        'admin command from ' . $message->sender() . ': /comment ' . $id . ' added (comment ' . $commentId . ', via ' . $accountName . ')',
        ''
    );
}

/**
 * /new <title> - creates a ticket like an intake message: the account's
 * routing chain on an intake account, the classic default (first non-done
 * status) on a commands-only bot, the account's default ticket type when
 * set. No origin triple: a board user's command ticket is not a requester
 * ticket (the #64 matcher keys on the origin it does not have).
 */
function tb_connector_command_new(PDO $pdo, MessengerInterface $adapter, MessengerMessage $message, array $user, array $account, string $arg, string $rest): array
{
    if ($arg === '') {
        return tb_connector_command_answer(
            $adapter, $message->sender(), 'Task board commands',
            "Usage: /new <title>\n" . tb_connector_commands_help(),
            'admin command from ' . $message->sender() . ': /new without a title, usage sent', ''
        );
    }
    $title = mb_strimwidth($arg, 0, 200, '');
    $description = $rest !== '' ? $rest : null;
    $userId = (int)$user['id'];

    if ((int)($account['accept_outsiders'] ?? 0) === 1 && (int)($account['start_status_id'] ?? 0) > 0) {
        $statusId = (int)$account['start_status_id'];
        $workflowId = (int)($account['workflow_id'] ?? 0) ?: null;
    } else {
        $statusId = (int)$pdo->query('SELECT id FROM statuses WHERE is_done=0 ORDER BY sort_order,id LIMIT 1')->fetchColumn();
        $workflowId = null;
    }
    if ($statusId <= 0) {
        return tb_connector_command_answer(
            $adapter, $message->sender(), 'Task board commands',
            'No status to create the ticket in - the board has no open status.',
            'admin command from ' . $message->sender() . ': /new refused - no open status on the board', ''
        );
    }
    $type = (int)($account['default_ticket_type_id'] ?? 0) > 0
        ? tb_ticket_type_managed_token((int)$account['default_ticket_type_id'])
        : null;

    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO tasks(title,description,status_id,workflow_id,complexity,priority,deadline,ticket_type,parent_id,schedule_period,schedule_status_id,schedule_assignees,project_id,origin_account_id,origin_recipient,origin_name,created_by,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([
                $title, $description, $statusId, $workflowId, 1, 1, null, $type,
                null, null, null, null, null, null, null, null,
                $userId, time(), time(),
            ]);
        $taskId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO task_history(task_id,user_id,event,details,created_at) VALUES(?,?,?,?,?)')
            ->execute([$taskId, $userId, 'Task created', $title . ' - via /new on ' . (string)($account['name'] ?? 'connector'), time()]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw new RuntimeException('/new transaction failed: ' . $e->getMessage(), 0, $e);
    }

    return tb_connector_command_answer(
        $adapter, $message->sender(),
        '[#' . $taskId . '] ' . $title,
        'Ticket created as #' . $taskId . '.',
        'admin command from ' . $message->sender() . ': /new created ticket #' . $taskId, ''
    );
}
