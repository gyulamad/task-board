<?php
declare(strict_types=1);

require_once __DIR__ . '/MessengerInterface.php';
require_once __DIR__ . '/MessengerMessage.php';
require_once __DIR__ . '/messenger.php';
require_once __DIR__ . '/connector_guards.php';
require_once __DIR__ . '/connector_commands.php';

/**
 * The inbound intake pipeline (task #24, sub-task of the connector epic
 * #18, spec v4 section 13 item 8 = section 7) - the walk one enabled
 * account takes on every poll: connect, receive the normalized
 * MessengerMessage objects the adapters (#22 email, #23 telegram) hand
 * over, and take each message through the SAME five gates in the SAME
 * order:
 *
 *   1. dedupe   - an external id already in messenger_seen is skipped
 *                 (the UNIQUE (account_id, external_id) pair backs it);
 *   2. loop     - automatic mail drops through #63's loop guard with no
 *                 reply and no rate-limit count (the guard is the FIRST
 *                 paid check, per section 10);
 *   3. classify - a mapped sender whose first body line starts with "/"
 *                 routes to the admin command handler (v4 item 13, #67 -
 *                 the branch records and logs, the handler plugs in
 *                 there); a plain mapped message or an outsider on an
 *                 accept_outsiders account is intake; everything else is
 *                 ignored;
 *   3b. followup - before the intake branch runs, the #64 gate (section
 *                  7a) tries the outbound ledger and the [#N] token: a
 *                  requester reply lands as a from_requester comment, a
 *                  final ticket reopens, one short confirmation answers -
 *                  the intake path never runs on a match;
 *   4. intake   - rate limit (the #63 per-sender guard counting through
 *                 #59's origin columns), attachment caps (the #63 size
 *                 guards), then ONE transaction that inserts the ticket
 *                 and its messenger_seen row together - the retry-safety
 *                 shape of the ticket's "never creates a duplicate
 *                 ticket" rule: a poll that dies anywhere before the
 *                 commit leaves the message unseen (retried next poll),
 *                 a poll that dies after it leaves the ticket created and
 *                 the message seen (the next poll skips it, no second
 *                 ticket);
 *   5. ack      - "Received as #N" back to the sender, the outgoing
 *                 message id recorded in messenger_outbound (the ledger
 *                 the follow-up matcher of #64 reads; an adapter without
 *                 the lastOutboundId() accessor records an empty id and
 *                 the matcher simply never matches it).
 *
 *
 *   Between gates 4 and 5 the #66 admin notification fires for OUTSIDER
 *   intake: one short ping (number, title, account, link) to the
 *   account's notify target through the target's own account adapter -
 *   fire-and-log, never on the ticket's path (section 7 step 8).
 * Every decided message ends up in messenger_seen (dropped, ignored,
 * commanded and intake alike), so a redelivered Message-ID or a replayed
 * telegram update can never open a second ticket; only a message whose
 * processing FAILED stays unseen - the retried-on-the-next-poll half of
 * the ticket's dedupe criterion. A message without an external id cannot
 * dedupe at all: it is processed and noted, never marked (email and
 * telegram always carry one in practice).
 *
 * The pipeline is store-and-transport agnostic at the edges: the PDO and
 * the adapter come in from the caller (the poll controller of #69 builds
 * them from the account row; the tests inject a fake adapter over a real
 * SQLite harness), the guards decide, the SQL here accounts. The report
 * array answers the poll controller's plain-text poll report (spec
 * section 11) and carries every drop reason verbatim from the guards.
 */

/** The per-account poll report shape.
 * @return array{account: string, connected: bool, error: string, received: int, skipped: int, dropped: int, ignored: int, commands: int, followups: int, tickets: array<int, int>, notes: list<string>, errors: list<string>}
 */
function tb_connector_process_account(PDO $pdo, array $account, MessengerInterface $adapter): array
{
    $report = [
        'account' => (string)($account['name'] ?? ('#' . (int)($account['id'] ?? 0))),
        'connected' => false,
        'error' => '',
        'received' => 0,
        'skipped' => 0,
        'dropped' => 0,
        'ignored' => 0,
        'commands' => 0,
        'followups' => 0,
        'tickets' => [],
        'notes' => [],
        'errors' => [],
    ];
    if (!$adapter->connect()) {
        $report['error'] = 'connect failed: ' . tb_connector_adapter_error($adapter);
        return $report;
    }
    $report['connected'] = true;

    $messages = $adapter->receive();
    $report['received'] = count($messages);
    foreach ($messages as $message) {
        try {
            tb_connector_process_message($pdo, $account, $adapter, $message, $report);
        } catch (Throwable $e) {
            // One poison message must never wedge the poll (section 7:
            // "a failing message is logged and retried on the next poll"):
            // the failure is handled here - reported and left unseen, the
            // exact retry path the dedupe criterion promises.
            $report['errors'][] = 'message processing failed (retried next poll): ' . $e->getMessage();
        }
    }
    return $report;
}

/**
 * One inbound message through the five gates, mutating the report. Public
 * for the tests; the walk above is its only production caller.
 * $notifyAdapter - the #66 test seam for the admin notification; the
 * production hook passes null and the real adapter is built from the
 * notify target's own account row.
 */
function tb_connector_process_message(PDO $pdo, array $account, MessengerInterface $adapter, MessengerMessage $message, array &$report, ?MessengerInterface $notifyAdapter = null): void
{
    $accountId = (int)($account['id'] ?? 0);
    $sender = $message->sender();
    $externalId = $message->externalId();

    if ($externalId === '') {
        $report['notes'][] = 'a message without an external id cannot dedupe - processed unmarked';
    } elseif (tb_connector_seen_find($pdo, $accountId, $externalId) !== null) {
        $report['skipped']++;
        return;
    }

    // Gate 2 - the loop guard is the first PAID check: automatic mail
    // costs no ticket, no reply and no rate-limit count (section 10).
    $loop = tb_connector_loop_guard($message);
    if (!$loop['allowed']) {
        tb_connector_seen_mark($pdo, $accountId, $externalId, null);
        $report['dropped']++;
        $report['notes'][] = $loop['reason'];
        return;
    }

    // Gate 3 - classification (section 7 step 4).
    $mapped = tb_connector_mapped_sender($pdo, $accountId, $sender);
    $verdict = tb_connector_classify((int)($account['accept_outsiders'] ?? 0) === 1, $mapped, $message->body());

    // Gate 3b - the email spoofing guard (#68, v4 item 14, section 10): an
    // email command is honoured only when Authentication-Results shows
    // SPF/DKIM pass (tb_connector_email_auth_pass); telegram chat ids are
    // trusted - the gate is scoped to the email adapter. No fail-open: a
    // missing or failed header is an OUTSIDER message - the classification
    // re-runs as if the sender were unmapped (intake when the account
    // accepts outsiders, else ignored) and the refusal is logged.
    if ($verdict['kind'] === 'command'
        && (string)($account['adapter'] ?? '') === 'email'
        && !tb_connector_email_auth_pass($message->authResult())) {
        $verdict = tb_connector_classify((int)($account['accept_outsiders'] ?? 0) === 1, null, $message->body());
        $report['notes'][] = 'command refused (#68): ' . $sender . ' carries no SPF/DKIM pass in Authentication-Results - treated as an outsider message';
    }

    if ($verdict['kind'] === 'ignore') {
        tb_connector_seen_mark($pdo, $accountId, $externalId, null);
        $report['ignored']++;
        $report['notes'][] = 'ignored: ' . $sender . ' is not a mapped sender and the account accepts no outsiders';
        return;
    }
    if ($verdict['kind'] === 'command') {
        tb_connector_seen_mark($pdo, $accountId, $externalId, null);
        $report['commands']++;
        // The command handler (#67, v4 item 13) answers through the same
        // account; the message is already marked seen, so a failed ANSWER
        // send is reported and never retried into a second run. The email
        // authentication gate (v4 item 14, #68) sits in front of this
        // dispatch at classification.
        $answer = tb_connector_command_handle($pdo, $account, (array)$verdict['user'], $message, $adapter);
        $report['notes'][] = $answer['note'];
        if ($answer['error'] !== '') $report['errors'][] = $answer['error'];
        return;
    }

    // Gate 3b - requester follow-ups (task #64, section 7a): before the
    // message becomes a NEW intake ticket, try to match it to an existing
    // ticket of the same account. A match consumes the message (comment,
    // reopen, confirmation) and the intake path never runs; no match
    // falls through to the intake gates untouched.
    if (tb_connector_followup_apply($pdo, $account, $adapter, $message, $report)) {
        return;
    }

    // Gate 4 - intake. The routing chain must be alive (the account form
    // validated it at save; deletes since then are a configuration error
    // the poll reports instead of swallowing - the message stays unseen
    // and retries once the chain is repaired).
    if (!tb_messenger_account_is_routable($account)) {
        $report['errors'][] = 'intake refused (retried next poll): the account\'s department -> workflow -> start status chain is incomplete';
        return;
    }
    $creatorId = $verdict['user'] !== null
        ? (int)$verdict['user']['user_id']
        : tb_connector_user_id();
    if ($creatorId <= 0) {
        $report['errors'][] = 'intake refused (retried next poll): an unmapped sender needs a configured connector user (connector_user_id)';
        return;
    }

    $rate = tb_connector_rate_limit($sender, $account, fn(string $sender, int $windowSeconds): int => tb_connector_rate_count($pdo, $accountId, $sender, $windowSeconds));
    if (!$rate['allowed']) {
        tb_connector_seen_mark($pdo, $accountId, $externalId, null);
        $report['dropped']++;
        $report['notes'][] = $rate['reason'];
        return;
    }

    $dropped = [];
    $taskId = tb_connector_intake_create($pdo, $account, $creatorId, $message, $dropped);
    if ($dropped !== []) {
        $report['notes'][] = 'ticket #' . $taskId . ' notes dropped attachments: ' . implode(', ', $dropped);
    }
    $report['tickets'][] = $taskId;

    // Gate 4b - the admin notification (task #66, section 7 step 8). It
    // fires straight off the intake transaction's success path, BEFORE the
    // ack gate: steps 7 and 8 are independent sends, and a failed requester
    // acknowledgement must never suppress the admin ping. Section 6 scopes
    // the ping to OUTSIDER tickets - a mapped sender's plain intake is
    // created as that user (section 9), pinging the admin about their own
    // message would be noise. Fire-and-log: the helper never throws, the
    // ticket never learns of a notification problem.
    if ($mapped === null) {
        tb_connector_notify_new_ticket($pdo, $account, $taskId, $report, $notifyAdapter);
    }

    // Gate 5 - the acknowledgement. The reply goes to the sender exactly
    // as received; a failed send is logged on the report and never
    // retried into a second ticket (the message is already seen).
    $ackSubject = 'Re: [#' . $taskId . '] ' . tb_connector_intake_title($message);
    if (!$adapter->send($sender, $ackSubject, 'Received as #' . $taskId)) {
        $report['errors'][] = 'acknowledgement send failed for ticket #' . $taskId . ': ' . tb_connector_adapter_error($adapter);
        return;
    }
    $outboundId = tb_connector_outbound_external_id($adapter);
    if ($outboundId !== '') {
        tb_connector_outbound_record($pdo, $accountId, $outboundId, $taskId);
    } else {
        $report['notes'][] = 'the adapter exposes no outbound id - ticket #' . $taskId . ' is not follow-up-matchable';
    }
}
/**
 * Section 7 step 8 - the admin notification (task #66, v4 item 12, sub-task
 * of #18): when the polled account has a notify target configured
 * (messenger_accounts.notify_sender_id, the #61 setting), ONE short message
 * (ticket number, title, account name, link) goes to that mapped sender's
 * address through THAT sender's own account's adapter - typically the admin
 * Telegram bot (the senders row carries its own account_id, the ping does
 * not ride the intake account). Fire-and-log by contract: every refusal or
 * failure lands on the report and the function never throws, so the
 * notification can never fail the message walk or the ticket. Exactly-once
 * rides the intake transaction (ticket + seen commit together - a retried
 * message never reaches this path twice) and the single call site. Not
 * recorded in messenger_outbound: the ledger exists for the requester-facing
 * sends the #64 matcher folds by sender equality - an admin's reply to this
 * ping is a mapped sender's message and classifies on its own (section 7
 * step 4). The adapter comes in from the caller like every transport at the
 * pipeline's edges; the production hook passes null and the real adapter is
 * built from the target's own row (the poll controller of #69 owns no admin
 * adapter either).
 */
function tb_connector_notify_new_ticket(PDO $pdo, array $account, int $taskId, array &$report, ?MessengerInterface $notifyAdapter = null): void
{
    try {
        $notifyId = (int)($account['notify_sender_id'] ?? 0);
        if ($notifyId <= 0 || $taskId <= 0) return; // the optional setting - empty sends nothing

        $s = $pdo->prepare('SELECT ss.address AS sender_address, a.name AS notify_name, a.adapter AS notify_adapter, a.credentials AS notify_credentials, a.enabled AS notify_enabled FROM messenger_senders ss JOIN messenger_accounts a ON a.id = ss.account_id WHERE ss.id = ?');
        $s->execute([$notifyId]);
        $target = $s->fetch(PDO::FETCH_ASSOC);
        if (!$target) {
            $report['notes'][] = 'admin notification skipped for ticket #' . $taskId . ': notify target #' . $notifyId . ' has no senders row';
            return;
        }
        if (!(int)$target['notify_enabled']) {
            $report['notes'][] = 'admin notification skipped for ticket #' . $taskId . ': the notify account is disabled';
            return;
        }
        $adapter = $notifyAdapter;
        if ($adapter === null) {
            $adapter = tb_connector_adapter_for(['adapter' => (string)$target['notify_adapter'], 'credentials' => (string)$target['notify_credentials']]);
        }
        if ($adapter === null) {
            $report['notes'][] = 'admin notification skipped for ticket #' . $taskId . ': the notify account runs an unknown adapter type';
            return;
        }
        if (!$adapter->connect()) {
            $report['errors'][] = 'admin notification connect failed for ticket #' . $taskId . ': ' . tb_connector_adapter_error($adapter);
            return;
        }
        $t = $pdo->prepare('SELECT title FROM tasks WHERE id = ?');
        $t->execute([$taskId]);
        $title = (string)$t->fetchColumn();
        $body = 'New ticket #' . $taskId . ' - ' . $title
            . "\n" . 'Account: ' . (string)($account['name'] ?? ('#' . (int)($account['id'] ?? 0)));
        $boardUrl = trim((string)($GLOBALS['TB_CONFIG']['board_url'] ?? ''));
        if ($boardUrl !== '') $body .= "\n" . rtrim($boardUrl, '/') . '/?page=task&id=' . $taskId;
        if (!$adapter->send((string)$target['sender_address'], 'New ticket #' . $taskId, $body)) {
            $report['errors'][] = 'admin notification send failed for ticket #' . $taskId . ': ' . tb_connector_adapter_error($adapter);
            return;
        }
        $report['notes'][] = 'admin notification sent for ticket #' . $taskId . ' via the notify account';
    } catch (Throwable $e) {
        $report['errors'][] = 'admin notification failed for ticket #' . $taskId . ': ' . $e->getMessage();
    }
}


/**
 * Section 7a - the requester follow-up gate (task #64, v4 item 9, sub-task
 * of #18): before a message becomes a NEW intake ticket, try to match it
 * to an existing ticket of the same account. Matching, in the section's
 * literal order:
 *
 *   - Telegram: the message's replyTo id hits a messenger_outbound row of
 *     this account - the bot's own outbound ledger, where #24's ack and
 *     every requester-facing send record their ids;
 *   - Email: the In-Reply-To / References ids hit the same ledger; else
 *     the subject carries the [#N] token every outgoing subject includes
 *     ("Re: [#N] <title>", section 8);
 *   - then the ticket must belong to THIS account (its origin_account_id)
 *     and the sender must equal the ticket's folded origin sender - the
 *     same fold the intake stores (#24), so a forwarded or foreign reply
 *     never writes into someone else's ticket and falls through to NEW
 *     intake (section 7a's sender-equality rule).
 *
 * On a match: the body lands as a comment flagged from_requester (shown
 * with the requester's name, never sent back out - section 8's
 * staff-mark rule), the attachments ride the same #63 caps and store
 * rules as intake, a ticket in a final status (statuses.is_done) moves
 * back to the account's start status (the section 14.1 reopen-vs-append
 * call stays open - reopen per section 7a until told otherwise), and ONE
 * short "Added to #N" confirmation answers the sender through the SAME
 * account adapter - a requester-facing send, so its id joins the outbound
 * ledger for future matching. No second "Received as #N" acknowledgement
 * (section 7a). The message is seen-marked with the ticket id (dedupe)
 * and the walk returns true; the intake path never runs. No match returns
 * false and the intake gates proceed untouched.
 *
 * Every refusal inside a match is graceful: the gate consumes the message
 * either way (seen-marked or retried-by-design), so a broken follow-up can
 * never become a duplicate ticket.
 */
function tb_connector_followup_apply(PDO $pdo, array $account, MessengerInterface $adapter, MessengerMessage $message, array &$report): bool
{
    $accountId = (int)($account['id'] ?? 0);
    if ($accountId <= 0) return false;
    $sender = $message->sender();
    $externalId = $message->externalId();

    $taskId = 0;
    $how = '';

    // Telegram: the reply-to id the adapter normalized (the update's
    // reply_to_message message_id - task #64's MessengerMessage.replyTo).
    $replyTo = $message->replyTo();
    if ($replyTo !== '') {
        $s = $pdo->prepare('SELECT task_id FROM messenger_outbound WHERE account_id = ? AND external_id = ? ORDER BY id DESC LIMIT 1');
        $s->execute([$accountId, $replyTo]);
        $found = $s->fetchColumn();
        if ($found !== false) {
            $taskId = (int)$found;
            $how = 'telegram reply-to ' . $replyTo;
        }
    }

    // Email: In-Reply-To and every References id against the same ledger.
    if ($taskId === 0) {
        $ids = [];
        if ($message->inReplyTo() !== '') $ids[] = $message->inReplyTo();
        foreach (preg_split('/\s+/', trim($message->references())) ?: [] as $reference) {
            if (is_string($reference) && trim($reference) !== '') $ids[] = trim($reference);
        }
        if ($ids !== []) {
            $in = implode(', ', array_fill(0, count($ids), '?'));
            $s = $pdo->prepare('SELECT task_id FROM messenger_outbound WHERE account_id = ? AND external_id IN (' . $in . ') ORDER BY id DESC LIMIT 1');
            $s->execute(array_merge([$accountId], $ids));
            $found = $s->fetchColumn();
            if ($found !== false) {
                $taskId = (int)$found;
                $how = 'email reference ' . $message->inReplyTo();
            }
        }
    }

    // The [#N] subject token (section 8: every outgoing subject includes
    // it) - the fallback when the thread headers are gone.
    if ($taskId === 0 && preg_match('/\[#(\d+)\]/', $message->subject(), $m) === 1) {
        $taskId = (int)$m[1];
        $how = 'subject token [#' . $taskId . ']';
    }

    if ($taskId === 0) return false;

    // The ticket must belong to this account, the sender to the ticket -
    // section 7a's sender-equality rule on the folded pair the intake
    // stores (#59 origin columns, #24 intake).
    $s = $pdo->prepare('SELECT origin_account_id, origin_recipient, title, status_id FROM tasks WHERE id = ?');
    $s->execute([$taskId]);
    $ticket = $s->fetch(PDO::FETCH_ASSOC);
    if (!$ticket || (int)($ticket['origin_account_id'] ?? 0) !== $accountId) return false;
    if (mb_strtolower(trim($sender)) !== mb_strtolower(trim((string)($ticket['origin_recipient'] ?? '')))) return false;

    $mapped = tb_connector_mapped_sender($pdo, $accountId, $sender);
    $commentUserId = $mapped !== null && (int)($mapped['user_id'] ?? 0) > 0 ? (int)$mapped['user_id'] : tb_connector_user_id();
    if ($commentUserId <= 0) {
        $report['errors'][] = 'follow-up refused (retried next poll): a follow-up comment needs a configured connector user (connector_user_id)';
        return true;
    }

    // The rate limit applies (section 10) - the follow-up creates no
    // ticket, the count stays the sender's own ticket count, the same
    // gate the intake rides refuses an over-limit sender.
    $rate = tb_connector_rate_limit($sender, $account, fn(string $s2, int $windowSeconds): int => tb_connector_rate_count($pdo, $accountId, $s2, $windowSeconds));
    if (!$rate['allowed']) {
        tb_connector_seen_mark($pdo, $accountId, $externalId, $taskId);
        $report['dropped']++;
        $report['notes'][] = $rate['reason'];
        return true;
    }

    $caps = tb_connector_attachment_caps($message->attachments(), $account);
    $dropped = [];
    try {
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO comments(task_id, user_id, body, from_requester, created_at) VALUES(?,?,?,?,?)')
            ->execute([$taskId, $commentUserId, $message->body(), 1, time()]);
        foreach ($caps['keep'] as $attachment) {
            if (!tb_connector_store_attachment($pdo, $taskId, $commentUserId, (string)$attachment['name'], (string)$attachment['content'])) {
                $dropped[] = (string)$attachment['name'];
            }
        }
        $dropped = array_values(array_unique(array_merge($dropped, $caps['dropped'])));
        if ($dropped !== []) {
            $pdo->prepare('INSERT INTO task_history(task_id,user_id,event,details,created_at) VALUES(?,?,?,?,?)')
                ->execute([$taskId, $commentUserId, 'Connector attachments dropped', implode(', ', $dropped), time()]);
        }
        // The reopen (section 7a): a final-status ticket moves back to the
        // account's start status when the requester answers. Raul's 18:56
        // ruling guards the broken-chain shape: the account's start status
        // is gone since intake - the comment still lands (never lose the
        // message) and the FAILED reopen is noted in history, not skipped
        // silently.
        $startStatusId = (int)($account['start_status_id'] ?? 0);
        $s = $pdo->prepare('SELECT is_done FROM statuses WHERE id = ?');
        $s->execute([(int)$ticket['status_id']]);
        $ticketIsFinal = (int)$s->fetchColumn() === 1;
        if ($ticketIsFinal && $startStatusId > 0 && (int)$ticket['status_id'] !== $startStatusId) {
            $pdo->prepare('UPDATE tasks SET status_id = ?, updated_at = ? WHERE id = ?')
                ->execute([$startStatusId, time(), $taskId]);
            $pdo->prepare('INSERT INTO task_history(task_id,user_id,event,details,created_at) VALUES(?,?,?,?,?)')
                ->execute([$taskId, $commentUserId, 'Status changed', 'Reopened by requester follow-up (section 7a) - back to the account start status', time()]);
            $report['notes'][] = 'ticket #' . $taskId . ' reopened by the follow-up';
        } elseif ($ticketIsFinal && $startStatusId <= 0) {
            $pdo->prepare('INSERT INTO task_history(task_id,user_id,event,details,created_at) VALUES(?,?,?,?,?)')
                ->execute([$taskId, $commentUserId, 'Reopen failed', "The requester follow-up landed but the reopen did not: the account's start status is missing (the routing chain broke since intake) - the comment stands, the ticket stays in its final status until the chain is repaired", time()]);
            $report['notes'][] = 'ticket #' . $taskId . ' reopen failed: the account start status is missing - the follow-up comment stands';
        }
        tb_connector_seen_mark($pdo, $accountId, $externalId, $taskId);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $report['errors'][] = 'follow-up failed (retried next poll): ' . $e->getMessage();
        return true;
    }
    $report['followups']++;

    // The confirmation - one short "Added to #N" through the SAME account
    // adapter; its id joins the ledger so later replies match through it.
    if (!$adapter->send($sender, 'Re: [#' . $taskId . '] ' . (string)$ticket['title'], 'Added to #' . $taskId)) {
        $report['errors'][] = 'follow-up confirmation send failed for ticket #' . $taskId . ': ' . tb_connector_adapter_error($adapter);
        return true;
    }
    $outboundId = tb_connector_outbound_external_id($adapter);
    if ($outboundId !== '') {
        tb_connector_outbound_record($pdo, $accountId, $outboundId, $taskId);
    }
    $report['notes'][] = 'follow-up added to ticket #' . $taskId . ' (' . $how . '), confirmation sent';
    return true;
}

/**
 * The sender classification (section 7 step 4), pure so the tests pin it:
 * a mapped sender whose first body line starts with "/" is a command, a
 * mapped sender's plain message is intake as that user, an outsider is
 * intake when the account accepts outsiders, and everything else is
 * ignored.
 *
 * @param array<string, mixed>|null $mapped the messenger_senders row when the sender is mapped
 * @return array{kind: string, user: array<string, mixed>|null}
 */
function tb_connector_classify(bool $acceptOutsiders, ?array $mapped, string $body): array
{
    if ($mapped !== null) {
        $firstLine = strtok(trim($body), "\r\n") ?: '';
        if (str_starts_with($firstLine, '/')) {
            return ['kind' => 'command', 'user' => $mapped];
        }
    }
    // Section 7 step 4's literal order: intake is the accept_outsiders
    // branch - a mapped sender's PLAIN message on a commands-only account
    // (accept_outsiders off, the admin bot) is ignored, exactly like an
    // unknown sender's. The mapped user still matters on an intake
    // account: the ticket is created as that user (section 9).
    if ($acceptOutsiders) {
        return ['kind' => 'intake', 'user' => $mapped];
    }
    return ['kind' => 'ignore', 'user' => null];
}

/** The ticket title (section 7 step 5): the subject, else the first body
 * line, else "Message from <sender>" - never empty, capped at the task
 * column's 200 characters. */
function tb_connector_intake_title(MessengerMessage $message): string
{
    $title = trim($message->subject());
    if ($title === '') {
        foreach (preg_split('/\r\n|\r|\n/', $message->body()) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $title = $line;
                break;
            }
        }
    }
    if ($title === '') $title = 'Message from ' . $message->sender();
    return mb_strimwidth($title, 0, 200, '');
}

/**
 * The sender mapping lookup: messenger_senders addresses are stored
 * lower-case (the #61 discipline) and compare case-insensitively, so the
 * inbound sender is folded the same way before the match.
 *
 * @return array<string, mixed>|null
 */
function tb_connector_mapped_sender(PDO $pdo, int $accountId, string $sender): ?array
{
    if ($accountId <= 0 || trim($sender) === '') return null;
    $s = $pdo->prepare('SELECT * FROM messenger_senders WHERE account_id = ? AND address = ?');
    $s->execute([$accountId, mb_strtolower(trim($sender))]);
    $row = $s->fetch();
    return $row === false ? null : $row;
}

/** The dedupe lookup: the seen row of one external id on one account,
 * null when the message was never decided. */
function tb_connector_seen_find(PDO $pdo, int $accountId, string $externalId): ?array
{
    if ($accountId <= 0 || $externalId === '') return null;
    $s = $pdo->prepare('SELECT * FROM messenger_seen WHERE account_id = ? AND external_id = ?');
    $s->execute([$accountId, $externalId]);
    $row = $s->fetch();
    return $row === false ? null : $row;
}

/**
 * Records a message as decided. A task id rides when the decision
 * produced one - the retry-safety key: the seen row and the ticket insert
 * share one transaction inside tb_connector_intake_create(), so the pair
 * can never half-land. A message without an external id cannot be marked
 * (nothing to key the UNIQUE on) - the caller noted it instead.
 */
function tb_connector_seen_mark(PDO $pdo, int $accountId, string $externalId, ?int $taskId): void
{
    if ($accountId <= 0 || $externalId === '') return;
    $pdo->prepare('INSERT INTO messenger_seen(account_id, external_id, task_id, created_at) VALUES(?,?,?,?)')
        ->execute([$accountId, $externalId, $taskId, time()]);
}

/** Records one sent message in the outbound ledger (section 7 step 7). */
function tb_connector_outbound_record(PDO $pdo, int $accountId, string $externalId, int $taskId): void
{
    if ($accountId <= 0 || $externalId === '' || $taskId <= 0) return;
    $pdo->prepare('INSERT INTO messenger_outbound(account_id, external_id, task_id, created_at) VALUES(?,?,?,?)')
        ->execute([$accountId, $externalId, $taskId, time()]);
}

/**
 * The adapter's last-error text: the interface's failure posture ("the
 * reason sits in lastError() for the callers to surface") is documented on
 * the adapters, not declared on the contract - so the accessor is probed
 * and an adapter without it answers a neutral unknown.
 */
function tb_connector_adapter_error(MessengerInterface $adapter): string
{
    if (!method_exists($adapter, 'lastError')) return 'unknown reason';
    $error = $adapter->lastError();
    return is_string($error) && $error !== '' ? $error : 'unknown reason';
}

/**
 * The outbound external id of the last send, when the adapter exposes
 * one: both in-tree adapters carry lastOutboundId() (the email Message-ID
 * the reply matching of #64 reads from In-Reply-To, the telegram message
 * id a reply_to_message names). The contract (MessengerInterface) stays
 * untouched - an adapter without the accessor answers '' and the ledger
 * simply records nothing.
 */
function tb_connector_outbound_external_id(MessengerInterface $adapter): string
{
    if (!method_exists($adapter, 'lastOutboundId')) return '';
    $id = $adapter->lastOutboundId();
    return is_string($id) ? $id : '';
}

/**
 * The rate-limit counter wired to #59's origin columns: the tickets the
 * sender already caused on this account inside the window. origin_recipient
 * stores the folded sender address (the #7 step-6 origin triple), so the
 * count matches case-insensitively by construction.
 */
function tb_connector_rate_count(PDO $pdo, int $accountId, string $sender, int $windowSeconds): int
{
    $s = $pdo->prepare('SELECT COUNT(*) FROM tasks WHERE origin_account_id = ? AND origin_recipient = ? AND created_at >= ?');
    $s->execute([$accountId, mb_strtolower(trim($sender)), time() - max(0, $windowSeconds)]);
    return (int)$s->fetchColumn();
}

/**
 * The adapter factory (section 7 step 1): the account row's decoded
 * credentials behind its registry type. Null for an unknown type - the
 * validation refuses such an account at save, so this is the display-only
 * fallback, never a live state.
 */
function tb_connector_adapter_for(array $account): ?MessengerInterface
{
    $credentials = tb_messenger_credentials_decode((string)($account['credentials'] ?? ''));
    if ($credentials === null) $credentials = [];
    return match ((string)($account['adapter'] ?? '')) {
        'email' => new EmailAdapter($credentials),
        'telegram' => new TelegramAdapter($credentials),
        default => null,
    };
}

/**
 * The poll-ready entry the poll controller (#69) calls per enabled
 * account: builds the adapter from the account row and walks it. An
 * account with an unknown adapter answers a connected=false report, the
 * walk's own connect failure shape.
 *
 * @return array{account: string, connected: bool, error: string, received: int, skipped: int, dropped: int, ignored: int, commands: int, followups: int, tickets: array<int, int>, notes: list<string>, errors: list<string>}
 */
function tb_connector_poll_account(PDO $pdo, array $account): array
{
    $adapter = tb_connector_adapter_for($account);
    if ($adapter === null) {
        return [
            'account' => (string)($account['name'] ?? ('#' . (int)($account['id'] ?? 0))),
            'connected' => false,
            'error' => 'unknown adapter type "' . (string)($account['adapter'] ?? '') . '"',
            'received' => 0, 'skipped' => 0, 'dropped' => 0, 'ignored' => 0,
            'commands' => 0, 'followups' => 0, 'tickets' => [], 'notes' => [], 'errors' => [],
        ];
    }
    return tb_connector_process_account($pdo, $account, $adapter);
}

/**
 * The intake ticket (section 7 steps 5+6): title, description, the
 * account's routing chain, the creator (the mapped user or the connector
 * user - resolved by the caller), the attachments through the caps and
 * the store rules, the origin triple and the account's default ticket
 * type. The task insert and the messenger_seen row share ONE transaction:
 * the dedupe criterion's "never creates a duplicate ticket" is this
 * atomicity, not hope.
 *
 * Attachment discipline: the #63 caps split keep/drop FIRST (their
 * verdict is the ticket note), then every kept attachment rides the same
 * rules the board's own upload form enforces (the MIME allowlist and the
 * configured per-file size cap) - a rule-refused attachment joins the
 * dropped names instead of failing the ticket.
 *
 * @param array<string, mixed> $account the messenger_accounts row
 * @param list<string> $dropped names the #63 caps already refused (extended in place with the store-rule refusals)
 */
function tb_connector_intake_create(PDO $pdo, array $account, int $creatorId, MessengerMessage $message, array &$dropped): int
{
    $caps = tb_connector_attachment_caps($message->attachments(), $account);
    $accountId = (int)($account['id'] ?? 0);
    $title = tb_connector_intake_title($message);
    $description = $message->body();

    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO tasks(title,description,status_id,workflow_id,complexity,priority,deadline,ticket_type,parent_id,schedule_period,schedule_status_id,schedule_assignees,project_id,origin_account_id,origin_recipient,origin_name,created_by,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([
                $title,
                $description,
                (int)($account['start_status_id'] ?? 0),
                (int)($account['workflow_id'] ?? 0) ?: null,
                1, 1,
                null,
                (int)($account['default_ticket_type_id'] ?? 0) > 0
                    ? tb_ticket_type_managed_token((int)$account['default_ticket_type_id'])
                    : null,
                null, null, null, null,
                null,
                $accountId ?: null,
                mb_strtolower(trim($message->sender())),
                trim($message->originName()) !== '' ? trim($message->originName()) : null,
                $creatorId,
                time(), time(),
            ]);
        $taskId = (int)$pdo->lastInsertId();
        tb_connector_seen_mark($pdo, $accountId, $message->externalId(), $taskId);

        // The history rows ride the same transaction: the ticket's very
        // first audit line names the connector path it arrived through,
        // written as the creator (no web session exists on a poll).
        $pdo->prepare('INSERT INTO task_history(task_id,user_id,event,details,created_at) VALUES(?,?,?,?,?)')
            ->execute([$taskId, $creatorId, 'Task created', $title . ' - via ' . (string)($account['name'] ?? 'connector'), time()]);

        foreach ($caps['keep'] as $attachment) {
            if (!tb_connector_store_attachment($pdo, $taskId, $creatorId, (string)$attachment['name'], (string)$attachment['content'])) {
                $dropped[] = (string)$attachment['name'];
            }
        }
        $dropped = array_values(array_unique(array_merge($dropped, $caps['dropped'])));
        if ($dropped !== []) {
            $pdo->prepare('INSERT INTO task_history(task_id,user_id,event,details,created_at) VALUES(?,?,?,?,?)')
                ->execute([$taskId, $creatorId, 'Connector attachments dropped', implode(', ', $dropped), time()]);
        }
        $pdo->commit();
        return $taskId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw new RuntimeException('intake transaction failed: ' . $e->getMessage(), 0, $e);
    }
}

/**
 * Stores one inbound attachment through the board's own upload rules
 * (the MIME allowlist TASK_BOARD_UPLOAD_MIMES via a finfo probe and the
 * configured per-file size cap), the same stored-name discipline the
 * upload form uses. False (with the name joining the ticket note) when a
 * rule refuses the file - the ticket never fails for one bad attachment.
 */
function tb_connector_store_attachment(PDO $pdo, int $taskId, int $userId, string $name, string $content): bool
{
    if ($taskId <= 0 || $name === '' || $content === '') return false;
    if (strlen($content) > (int)($GLOBALS['TB_CONFIG']['max_upload_bytes'] ?? 5 * 1024 * 1024)) return false;

    // The MIME probe needs bytes on disk - finfo's buffer constant is not
    // always compiled in, and a tmpfile dies with the request anyway.
    $probe = tempnam(sys_get_temp_dir(), 'tb-conn');
    if ($probe === false) return false;
    try {
        file_put_contents($probe, $content);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($probe);
    } finally {
        @unlink($probe);
    }
    if (!is_string($mime) || !in_array($mime, TASK_BOARD_UPLOAD_MIMES, true)) return false;

    $dir = dirname(__DIR__) . '/uploads';
    if (!is_dir($dir)) mkdir($dir, 0750, true);
    $stored = bin2hex(random_bytes(20));
    if (file_put_contents($dir . '/' . $stored, $content) === false) return false;

    try {
        $pdo->prepare('INSERT INTO attachments(task_id,user_id,stored_name,original_name,mime_type,file_size,created_at) VALUES(?,?,?,?,?,?,?)')
            ->execute([$taskId, $userId, $stored, basename($name), $mime, strlen($content), time()]);
        $pdo->prepare('INSERT INTO task_history(task_id,user_id,event,details,created_at) VALUES(?,?,?,?,?)')
            ->execute([$taskId, $userId, 'Attachment added', basename($name), time()]);
        return true;
    } catch (Throwable $e) {
        @unlink($dir . '/' . $stored);
        throw new RuntimeException('attachment store failed: ' . $e->getMessage(), 0, $e);
    }
}
