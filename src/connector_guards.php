<?php
declare(strict_types=1);

require_once __DIR__ . '/MessengerMessage.php';

/**
 * The connector safety guards (task #63, sub-task of the connector epic
 * #18, spec v4 item 7 = section 10) - the intake pipeline's (#24) bouncer:
 * three verdict functions a poll walks every inbound MessengerMessage
 * through BEFORE anything touches a ticket.
 *
 * Store-agnostic by design: the guards decide, the caller accounts. The
 * per-sender rate limit takes a counting callable (fn(string $sender,
 * int $windowSeconds): int - the tickets the sender already caused inside
 * the window), so the pipeline wires its own SQL (#59's origin fields)
 * and the tests inject an in-memory counter; no schema rides this patch.
 *
 * The per-account limits read the account's credentials array through
 * the tb_messenger_adapter_types() registry fields added with this task
 * (optional numbers with the documented defaults - an account that never
 * typed them runs on the defaults):
 *   max_tickets_per_hour      default 5   - the per-sender intake window
 *   max_attachments           default 10  - attachments per message
 *   max_attachment_total_mb   default 20  - total attachment bytes (MiB)
 *
 * Verdict shape (why not booleans): the pipeline logs WHAT it dropped and
 * WHY (section 10: "dropped and logged"), so every guard answers a
 * ['allowed' => bool, 'reason' => string] pair - the reason text is the
 * log line and the ticket note, one source.
 *
 * The loop guard is deliberately the FIRST check (an automatic mail must
 * cost nothing - no ticket, no auto-reply, not even a rate-limit count),
 * per section 10: Auto-Submitted present with anything but 'no',
 * Precedence bulk/junk/list/no-reply, a List-Id header, or a sender that
 * smells like a daemon (mailer-daemon, noreply, no-reply, donotreply,
 * postmaster, bounce, returns) -> automatic mail.
 */
function tb_connector_loop_guard(\MessengerMessage $message): array
{
    $markers = $message->autoReplyMarkers();
    $autoSubmitted = strtolower(trim($markers['Auto-Submitted'] ?? ''));
    if ($autoSubmitted !== '' && $autoSubmitted !== 'no') {
        return ['allowed' => false, 'reason' => 'automatic mail dropped: Auto-Submitted: ' . $autoSubmitted];
    }
    $precedence = strtolower(trim($markers['Precedence'] ?? ''));
    if (in_array($precedence, ['bulk', 'junk', 'list', 'no-reply'], true)) {
        return ['allowed' => false, 'reason' => 'automatic mail dropped: Precedence: ' . $precedence];
    }
    if (trim($markers['List-Id'] ?? '') !== '') {
        return ['allowed' => false, 'reason' => 'automatic mail dropped: List-Id header present'];
    }
    $sender = strtolower($message->sender());
    $local = explode('@', $sender)[0] ?? '';
    $daemonHints = ['mailer-daemon', 'noreply', 'no-reply', 'donotreply', 'do-not-reply', 'postmaster', 'bounce', 'returns'];
    foreach ($daemonHints as $hint) {
        if ($local !== '' && str_contains($local, $hint)) {
            return ['allowed' => false, 'reason' => 'automatic mail dropped: daemon-like sender ' . $sender];
        }
    }
    return ['allowed' => true, 'reason' => ''];
}

/**
 * The per-sender intake rate limit: true when the sender's ticket count
 * inside the window (default one hour) is still under the account's
 * limit. The counting callable owns "tickets caused by this sender" -
 * the pipeline counts through #59's origin fields, so a reply thread the
 * pipeline itself opened never counts against the requester's fresh
 * intake unless the caller says so.
 */
function tb_connector_rate_limit(string $sender, array $accountConfig, callable $countTickets): array
{
    $limit = (int)($accountConfig['max_tickets_per_hour'] ?? 5);
    if ($limit <= 0) return ['allowed' => true, 'reason' => ''];
    $count = (int)$countTickets($sender, 3600);
    if ($count >= $limit) {
        return ['allowed' => false, 'reason' => 'rate limit dropped: ' . $sender . ' already caused ' . $count . ' tickets in the last hour (limit ' . $limit . ')'];
    }
    return ['allowed' => true, 'reason' => ''];
}

/**
 * The attachment caps: splits the message's attachments into the ones
 * that ride and the ones the ticket notes as dropped. Count cap first
 * (the cheapest cut), then the total-size cap over the remainder in the
 * message's own order - the earliest attachments win, the ticket note
 * carries every dropped name.
 *
 * @param array<int, array{name: string, content: string, content_type?: string}> $attachments
 * @return array{keep: array<int, array{name: string, content: string, content_type?: string}>, dropped: array<int, string>}
 */
function tb_connector_attachment_caps(array $attachments, array $accountConfig): array
{
    $maxCount = (int)($accountConfig['max_attachments'] ?? 10);
    $maxTotalBytes = ((int)($accountConfig['max_attachment_total_mb'] ?? 20)) * 1024 * 1024;
    $keep = [];
    $dropped = [];
    $total = 0;
    foreach (array_values($attachments) as $i => $attachment) {
        // A malformed entry cannot ride (the same discipline the message VO
        // applies in fromArray): skip it, nothing throws.
        if (!is_array($attachment) || !is_string($attachment['name'] ?? null) || !is_string($attachment['content'] ?? null)) continue;
        $name = $attachment['name'];
        $bytes = strlen($attachment['content']);
        if (count($keep) >= $maxCount) {
            $dropped[] = $name . ' (attachment limit ' . $maxCount . ')';
            continue;
        }
        if ($total + $bytes > $maxTotalBytes) {
            $dropped[] = $name . ' (total size limit ' . $maxTotalBytes . ' bytes)';
            continue;
        }
        $total += $bytes;
        $keep[] = $attachment;
    }
    return ['keep' => $keep, 'dropped' => $dropped];
}
