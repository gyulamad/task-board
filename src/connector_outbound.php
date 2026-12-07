<?php
declare(strict_types=1);

require_once __DIR__ . '/MessengerInterface.php';
require_once __DIR__ . '/MessengerMessage.php';
require_once __DIR__ . '/messenger.php';
require_once __DIR__ . '/connector_pipeline.php';

/**
 * The outbound reply pipeline (task #25, sub-task of the connector epic
 * #18, spec v4 section 13 item 11 = section 8) - the half the poll
 * controller (#69) runs after the inbound walk: "then sends pending
 * replies". A requester is an outsider, so internal work never leaks:
 *
 *   - replies are built ONLY from content staff explicitly mark for the
 *     requester (comments.send_to_requester / attachments.send_to_requester,
 *     the #59 columns the #65 surfaces toggle) on connector-originated
 *     tickets (tasks.origin_account_id, the #24 intake stamp);
 *   - the only automatic reply besides the #24 acknowledgement is ONE
 *     generic result notice when the ticket reaches a final (is_done)
 *     status - internal status churn produces nothing;
 *   - each reply: subject "Re: [#N] <title>" (the token every outbound
 *     subject includes), the marked comment texts verbatim (no author
 *     names, no assignee names, no links to the board) and the marked
 *     attachments read back from the store, sent to the original sender
 *     only (no CC);
 *   - from_requester content (the #64 imports) is never sent back out,
 *     even when a crafted flag pair would claim otherwise;
 *   - the result of every send is recorded in task history and in the
 *     messenger_outbound ledger (the follow-up matcher of #64 reads the
 *     same ledger), and the sent content carries its sent_to_requester_at
 *     stamp - the pending set of a later flush never repeats it.
 *
 * Pending discovery rides the #25 sent markers (a NULL
 * sent_to_requester_at on still-marked content), not prose parsing: the
 * flush re-checks the CURRENT flag of every candidate, so a toggle-off
 * between mark and flush silently withdraws the content. A send that
 * fails leaves everything pending (the retried-on-the-next-flush rule;
 * a crash between the send and its bookkeeping can duplicate one reply
 * on the next poll - the same accepted posture the #24 acknowledgement
 * documents, and cheaper than a two-phase ledger).
 *
 * The pipeline is store-and-transport agnostic at the edges, exactly
 * like the inbound walk: the PDO and the adapter come in from the caller
 * (the poll controller builds them from the account row; the tests
 * inject a fake adapter over a real SQLite harness).
 */

/** The per-account outbound report shape.
 * @return array{account: string, connected: bool, error: string, replies: array<int, array{task: int, recipient: string, subject: string, comments: list<int>, attachments: list<string>}>, notices: list<int>, notes: list<string>, errors: list<string>}
 */
function tb_connector_outbound_account(PDO $pdo, array $account, MessengerInterface $adapter): array
{
    $report = [
        'account' => (string)($account['name'] ?? ('#' . (int)($account['id'] ?? 0))),
        'connected' => false,
        'error' => '',
        'replies' => [],
        'notices' => [],
        'notes' => [],
        'errors' => [],
    ];
    if (!$adapter->connect()) {
        $report['error'] = 'connect failed: ' . tb_connector_adapter_error($adapter);
        return $report;
    }
    $report['connected'] = true;

    foreach (tb_connector_outbound_tickets($pdo, (int)($account['id'] ?? 0)) as $task) {
        $taskId = (int)$task['id'];
        $recipient = trim((string)($task['origin_recipient'] ?? ''));
        if ($recipient === '') {
            $report['notes'][] = 'ticket #' . $taskId . ' has no origin sender recorded - nothing to reply to';
            continue;
        }

        // The content reply: every still-marked unsent comment + attachment
        // of the ticket, composed per section 8 and sent as ONE message.
        // The send fires on real content only: a batch whose every
        // attachment vanished from the store (and no comments) sends
        // nothing and stays pending - an empty envelope helps nobody.
        $comments = tb_connector_outbound_pending_comments($pdo, $taskId);
        $attachmentRows = tb_connector_outbound_pending_attachments($pdo, $taskId);
        $attachments = [];
        $includedRows = [];
        foreach ($attachmentRows as $row) {
            $content = tb_connector_outbound_attachment_content($row, $report['notes']);
            if ($content === null) continue;
            $attachments[] = ['name' => (string)$row['original_name'], 'content' => $content, 'content_type' => (string)$row['mime_type']];
            $includedRows[] = $row;
        }
        if ($comments !== [] || $attachments !== []) {
            $subject = 'Re: [#' . $taskId . '] ' . (string)$task['title'];
            if (!$adapter->send($recipient, $subject, tb_connector_outbound_body($taskId, $comments), $attachments)) {
                $report['errors'][] = 'reply send failed for ticket #' . $taskId . ' (retried next flush): ' . tb_connector_adapter_error($adapter);
            } else {
                $commentIds = array_map(static fn(array $c): int => (int)$c['id'], $comments);
                $names = array_map(static fn(array $a): string => (string)$a['original_name'], $includedRows);
                tb_connector_outbound_commit(
                    $pdo, (int)($account['id'] ?? 0), $task, tb_connector_outbound_external_id($adapter),
                    'Requester reply sent',
                    ($commentIds !== [] ? 'comments #' . implode(', #', $commentIds) : 'no comments')
                    . ($names !== [] ? '; attachments ' . implode(', ', $names) : '')
                );
                foreach ($comments as $c) {
                    $pdo->prepare('UPDATE comments SET sent_to_requester_at = ? WHERE id = ?')->execute([time(), (int)$c['id']]);
                }
                foreach ($includedRows as $row) {
                    $pdo->prepare('UPDATE attachments SET sent_to_requester_at = ? WHERE id = ?')->execute([time(), (int)$row['id']]);
                }
                $report['replies'][] = ['task' => $taskId, 'recipient' => $recipient, 'subject' => $subject, 'comments' => $commentIds, 'attachments' => $names];
            }
        }

        // The result notice: ONE generic message when the ticket reached a
        // final status, never on the internal churn that leads there.
        if ((int)($task['is_done'] ?? 0) === 1 && !tb_connector_outbound_notice_sent($pdo, $taskId)) {
            $subject = 'Re: [#' . $taskId . '] ' . (string)$task['title'];
            $body = 'Ticket #' . $taskId . ' (' . (string)$task['title'] . ') has been resolved (status: ' . (string)$task['status_name'] . ').';
            if (!$adapter->send($recipient, $subject, $body)) {
                $report['errors'][] = 'result notice send failed for ticket #' . $taskId . ' (retried next flush): ' . tb_connector_adapter_error($adapter);
            } else {
                tb_connector_outbound_commit(
                    $pdo, (int)($account['id'] ?? 0), $task, tb_connector_outbound_external_id($adapter),
                    'Requester result notice', 'status ' . (string)$task['status_name']
                );
                $report['notices'][] = $taskId;
            }
        }
    }
    return $report;
}

/**
 * The flush entry the poll controller (#69) calls once per poll after the
 * inbound walk ("then sends pending replies", spec section 11): walks
 * every ENABLED account in id order, builds its adapter from the account
 * row and runs the per-account flush above. Accounts whose adapter is
 * unknown answer the connected=false report shape; one account's failure
 * never stops the next (the section 7 posture, mirrored for outbound).
 *
 * @return list<array{account: string, connected: bool, error: string, replies: array, notices: list<int>, notes: list<string>, errors: list<string>}>
 */
function tb_connector_outbound_flush(PDO $pdo): array
{
    $reports = [];
    $accounts = $pdo->query('SELECT * FROM messenger_accounts WHERE enabled = 1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($accounts as $account) {
        $adapter = tb_connector_adapter_for($account);
        if ($adapter === null) {
            $reports[] = [
                'account' => (string)($account['name'] ?? ('#' . (int)($account['id'] ?? 0))),
                'connected' => false,
                'error' => 'unknown adapter type "' . (string)($account['adapter'] ?? '') . '"',
                'replies' => [], 'notices' => [], 'notes' => [], 'errors' => [],
            ];
            continue;
        }
        $reports[] = tb_connector_outbound_account($pdo, $account, $adapter);
    }
    return $reports;
}

/**
 * The connector tickets of one account that owe outbound work: any still
 * unsent marked content, or a final status with no result notice yet.
 * A non-connector ticket can never appear here (origin_account_id keys
 * the walk) - the "tickets not created via a connector are never replied
 * to" criterion is this WHERE clause, not a later check.
 *
 * @return list<array<string, mixed>>
 */
function tb_connector_outbound_tickets(PDO $pdo, int $accountId): array
{
    if ($accountId <= 0) return [];
    $s = $pdo->prepare(
        'SELECT t.*, st.is_done, st.name AS status_name
         FROM tasks t
         JOIN statuses st ON st.id = t.status_id
         WHERE t.origin_account_id = ?
           AND (
               EXISTS (SELECT 1 FROM comments c WHERE c.task_id = t.id AND c.send_to_requester = 1 AND c.sent_to_requester_at IS NULL AND c.from_requester = 0)
               OR EXISTS (SELECT 1 FROM attachments a WHERE a.task_id = t.id AND a.send_to_requester = 1 AND a.sent_to_requester_at IS NULL)
               OR (st.is_done = 1 AND NOT EXISTS (SELECT 1 FROM task_history h WHERE h.task_id = t.id AND h.event = ?))
           )
         ORDER BY t.id'
    );
    $s->execute([$accountId, TB_CONNECTOR_OUTBOUND_NOTICE_EVENT]);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

/** The event name the result-notice bookkeeping rides (task_history.event). */
const TB_CONNECTOR_OUTBOUND_NOTICE_EVENT = 'Requester result notice';

/**
 * The ticket's still-marked unsent comments, oldest first, the #64
 * imports (from_requester) excluded by the WHERE clause - they came FROM
 * the requester and never travel back out (spec section 7a).
 *
 * @return list<array<string, mixed>>
 */
function tb_connector_outbound_pending_comments(PDO $pdo, int $taskId): array
{
    $s = $pdo->prepare(
        'SELECT id, body FROM comments
         WHERE task_id = ? AND send_to_requester = 1 AND sent_to_requester_at IS NULL AND from_requester = 0
         ORDER BY id'
    );
    $s->execute([$taskId]);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

/** The ticket's still-marked unsent attachments, oldest first.
 * @return list<array<string, mixed>>
 */
function tb_connector_outbound_pending_attachments(PDO $pdo, int $taskId): array
{
    $s = $pdo->prepare(
        'SELECT id, stored_name, original_name, mime_type FROM attachments
         WHERE task_id = ? AND send_to_requester = 1 AND sent_to_requester_at IS NULL
         ORDER BY id'
    );
    $s->execute([$taskId]);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Reads one marked attachment back from the store (the same uploads
 * directory the inbound store and the web download route use). A missing
 * file (cleanup removed it since the mark) is skipped with a note - one
 * lost file never fails the reply.
 */
function tb_connector_outbound_attachment_content(array $row, array &$notes): ?string
{
    $stored = trim((string)($row['stored_name'] ?? ''));
    if ($stored === '' || str_contains($stored, '/') || str_contains($stored, '\\') || str_contains($stored, '..')) {
        return null;
    }
    $path = dirname(__DIR__) . '/uploads/' . $stored;
    if (!is_file($path)) {
        $notes[] = 'marked attachment "' . (string)($row['original_name'] ?? $stored) . '" is gone from the store - skipped';
        return null;
    }
    $content = file_get_contents($path);
    return $content === false ? null : $content;
}

/** The reply body (section 8): the marked comment texts verbatim, joined;
 * an attachments-only reply carries one neutral line - no author names,
 * no board links, nothing internal. */
function tb_connector_outbound_body(int $taskId, array $comments): string
{
    $parts = [];
    foreach ($comments as $c) {
        $text = trim((string)$c['body']);
        if ($text !== '') $parts[] = $text;
    }
    if ($parts === []) return 'Attached files for ticket #' . $taskId . '.';
    return implode("\n\n----\n\n", $parts);
}

/** Whether the ticket's generic result notice already went out - the
 * history event IS the state (append-only audit, code-controlled name). */
function tb_connector_outbound_notice_sent(PDO $pdo, int $taskId): bool
{
    $s = $pdo->prepare('SELECT COUNT(*) FROM task_history WHERE task_id = ? AND event = ?');
    $s->execute([$taskId, TB_CONNECTOR_OUTBOUND_NOTICE_EVENT]);
    return (int)$s->fetchColumn() > 0;
}

/**
 * The post-send bookkeeping, one transaction: the ledger row (the
 * follow-up matcher of #64 reads it) and the history row (the "result is
 * recorded in task history" rule), written as the connector user when one
 * is configured, else the ticket's creator - the pipeline has no session.
 */
function tb_connector_outbound_commit(PDO $pdo, int $accountId, array $task, string $externalId, string $event, string $details): void
{
    $taskId = (int)$task['id'];
    $actor = tb_connector_user_id();
    if ($actor <= 0) $actor = (int)($task['created_by'] ?? 0);
    $pdo->beginTransaction();
    try {
        if ($externalId !== '') {
            tb_connector_outbound_record($pdo, $accountId, $externalId, $taskId);
        }
        $pdo->prepare('INSERT INTO task_history(task_id,user_id,event,details,created_at) VALUES(?,?,?,?,?)')
            ->execute([$taskId, $actor > 0 ? $actor : null, $event, $details, time()]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw new RuntimeException('outbound bookkeeping failed: ' . $e->getMessage(), 0, $e);
    }
}
