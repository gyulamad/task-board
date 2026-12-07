<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PDO;

require_once dirname(__DIR__, 2) . '/src/helpers.php';
require_once dirname(__DIR__, 2) . '/src/messenger.php';
require_once dirname(__DIR__, 2) . '/src/connector_guards.php';
require_once dirname(__DIR__, 2) . '/src/EmailAdapter.php';
require_once dirname(__DIR__, 2) . '/src/TelegramAdapter.php';
require_once dirname(__DIR__, 2) . '/src/connector_pipeline.php';
require_once dirname(__DIR__, 2) . '/tests/Support/Schema.php';

use TaskBoard\Tests\Support\Schema;

/**
 * Task #64: the requester follow-up gate (spec v4 section 13 item 9 =
 * section 7a) on injected transports - a fake adapter over a real SQLite
 * harness, the connector test pattern:
 *
 * - matching: telegram reply-to through the #24 outbound ledger, email
 *   In-Reply-To/References, then the [#N] subject token,
 * - the sender-equality guard: a foreign or forwarded reply is NEW intake
 *   and never writes into another sender's ticket,
 * - the match: one from_requester comment, attachments through the #63
 *   caps and the store rules, a final-status ticket reopened to the
 *   account's start status (the §14.1 default),
 * - exactly one "Added to #N" confirmation through the same account, the
 *   id joining the outbound ledger; no second acknowledgement,
 * - rate limit + dedupe apply; every broken follow-up is consumed
 *   gracefully, never a duplicate ticket.
 */
final class ConnectorFollowupTest extends TestCase
{
    private PDO $pdo;
    private string $dbFile;
    private int $ticketId = 0;
    private int $dept = 0;
    private int $wf = 0;

    protected function setUp(): void
    {
        $this->dbFile = sys_get_temp_dir() . '/tb64-' . getmypid() . '-' . mt_rand() . '.sqlite';
        Schema::createSqlite($this->dbFile);
        $this->pdo = new PDO('sqlite:' . $this->dbFile);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA foreign_keys=ON');
        $this->seed();
        $GLOBALS['TB_CONFIG']['connector_user_id'] = 3;
        $GLOBALS['TB_CONFIG']['max_upload_bytes'] = 5 * 1024 * 1024;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TB_CONFIG']['connector_user_id'], $GLOBALS['TB_CONFIG']['max_upload_bytes']);
        $this->pdo = new PDO('sqlite::memory:');
        if (is_file($this->dbFile)) @unlink($this->dbFile);
        parent::tearDown();
    }

    /** The fixture: the routed intake account, its ticket from the intake round, the outbound ledger. */
    private function seed(): void
    {
        $this->pdo->exec("INSERT INTO users(id, username, password_hash, display_name, role, created_at) VALUES
            (2, 'jane', 'x', 'Jane Doe', 'user', 0),
            (3, 'connector', 'x', 'Connector', 'user', 0)");
        // Non-colliding ids: the #52 bootstrap already seeded department 1,
        // its Delivery workflow and the TODO/IN PROGRESS/DONE statuses - the
        // connector harness pattern inserts its own rows next to them.
        $this->pdo->exec("INSERT INTO departments(name, created_at, updated_at) VALUES('Connector Development', 0, 0)");
        $this->dept = (int)$this->pdo->query("SELECT id FROM departments WHERE name = 'Connector Development'")->fetchColumn();
        $this->pdo->exec("INSERT INTO statuses(id, name, sort_order, is_done, is_default_start) VALUES(10, 'TODO', 1, 0, 1), (20, 'DONE', 2, 1, 0)");
        $this->pdo->exec("INSERT INTO workflows(name, dept_scope, department_id, created_at, updated_at) VALUES('Bug flow', {$this->dept}, {$this->dept}, 0, 0)");
        $this->wf = (int)$this->pdo->query("SELECT id FROM workflows WHERE name = 'Bug flow'")->fetchColumn();
        $this->pdo->prepare("INSERT INTO workflow_statuses(workflow_id, status_id, sort_order) VALUES(?, 10, 1), (?, 20, 2)")->execute([$this->wf, $this->wf]);
        $this->pdo->exec("INSERT INTO ticket_types(id, department_id, dept_scope, name, sort_order, created_at) VALUES(7, {$this->dept}, {$this->dept}, 'Bug', 1, 0)");
        $this->pdo->exec("INSERT INTO messenger_accounts(id, name, adapter, enabled, credentials, department_id, workflow_id, start_status_id, accept_outsiders, default_ticket_type_id, notify_sender_id, created_at, updated_at)
            VALUES(5, 'bugs@example.com', 'email', 1, '{}', {$this->dept}, {$this->wf}, 10, 1, 7, NULL, 0, 0)");
        $this->pdo->exec("INSERT INTO messenger_senders(account_id, address, user_id, created_at) VALUES(5, 'jane@example.org', 2, 0)");
        // The intake round's ticket: the origin the #24 pipeline stores, plus
        // the ledger rows the ack and a telegram reply carry.
        $this->pdo->exec("INSERT INTO tasks(title, status_id, workflow_id, origin_account_id, origin_recipient, origin_name, created_by, created_at, updated_at)
            VALUES('The login page 500s', 10, {$this->wf}, 5, 'requester@outsider.example', 'Outsider Requester', 3, 0, 0)");
        $this->ticketId = (int)$this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO messenger_outbound(account_id, external_id, task_id, created_at) VALUES
            (5, '<ack-1@example.org>', " . $this->ticketId . ", 0),
            (5, 'tg-100', " . $this->ticketId . ", 0)");
    }

    private function account(array $overrides = []): array
    {
        $row = $this->pdo->query('SELECT * FROM messenger_accounts WHERE id = 5')->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row, 'the fixture account exists');
        return array_merge($row, $overrides);
    }

    private function message(array $overrides = []): \MessengerMessage
    {
        return \MessengerMessage::fromArray(array_merge([
            'sender' => 'requester@outsider.example',
            'subject' => 'Re: [#' . $this->ticketId . '] The login page 500s',
            'body' => 'Still burning on the staging box.',
            'attachments' => [],
            'externalId' => '<followup-1@outsider.example>',
            'originName' => 'Outsider Requester',
        ], $overrides));
    }

    /** One walk with both transports scripted; returns [report, intakeSent]. */
    private function walk(?\MessengerMessage $message = null, bool $confirmSendResult = true): array
    {
        $intake = new class('<intake-ack@example.org>') implements \MessengerInterface {
            /** @var list<array{recipient: string, subject: string, body: string}> */
            public array $sent = [];
            public bool $sendResult = true;
            private string $outboundId;
            public function __construct(string $outboundId) { $this->outboundId = $outboundId; }
            public function connect(): bool { return true; }
            public function receive(): array { return []; }
            public function send(string $recipient, string $subject, string $body, array $attachments = []): bool
            {
                $this->sent[] = ['recipient' => $recipient, 'subject' => $subject, 'body' => $body];
                return $this->sendResult;
            }
            public function lastOutboundId(): string { return $this->outboundId; }
        };
        // The confirmation rides the SAME account adapter (section 7a) - the
        // intake fake doubles as the confirmation transport.
        $intake->sendResult = $confirmSendResult;
        $report = ['account' => 'bugs@example.com', 'connected' => true, 'error' => '', 'received' => 1, 'skipped' => 0, 'dropped' => 0, 'ignored' => 0, 'commands' => 0, 'followups' => 0, 'tickets' => [], 'notes' => [], 'errors' => []];
        \tb_connector_process_message($this->pdo, $this->account(), $intake, $message ?? $this->message(), $report);
        return [$report, $intake->sent];
    }

    public function test_a_telegram_reply_matches_through_the_outbound_ledger(): void
    {
        [$report, $sent] = $this->walk($this->message([
            'subject' => '',
            'body' => 'Any update on this?',
            'externalId' => 'tg-200',
            'replyTo' => 'tg-100',
        ]));
        $this->assertSame(1, $report['followups'], 'the reply matched the ledger');
        $this->assertSame([], $report['tickets'], 'no second ticket - the follow-up is not an intake');
        $comment = $this->pdo->query('SELECT body, from_requester, user_id FROM comments WHERE task_id = ' . $this->ticketId)->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($comment, 'the body landed on the ticket');
        $this->assertSame(1, (int)$comment['from_requester'], 'flagged from_requester');
        $this->assertSame('Any update on this?', $comment['body']);
        $seen = $this->pdo->query("SELECT task_id FROM messenger_seen WHERE external_id = 'tg-200'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame((string)$this->ticketId, (string)$seen['task_id'], 'the follow-up is seen-marked with its ticket (dedupe)');
        $this->assertCount(1, $sent, 'one confirmation, no second acknowledgement');
        $this->assertSame('Added to #' . $this->ticketId, $sent[0]['body']);
        $this->assertCount(3, $this->ledgerExternalIds(), 'the confirmation id joins the outbound ledger');
    }

    public function test_email_in_reply_to_and_references_match_the_ledger(): void
    {
        [$report] = $this->walk($this->message(['inReplyTo' => '<ack-1@example.org>']));
        $this->assertSame(1, $report['followups'], 'In-Reply-To matches the ack id');
        [$report2] = $this->walk($this->message([
            'inReplyTo' => '',
            'references' => '<other@x> <ack-1@example.org>',
            'externalId' => '<followup-2@outsider.example>',
        ]));
        $this->assertSame(1, $report2['followups'], 'References hits the same ledger');
    }

    public function test_the_subject_token_catches_a_lost_thread(): void
    {
        [$report] = $this->walk($this->message(['inReplyTo' => '', 'references' => '']));
        $this->assertSame(1, $report['followups'], 'the [#N] token every outgoing subject carries matches on its own');
    }

    public function test_a_foreign_senders_reply_becomes_a_new_intake(): void
    {
        [$report, $sent] = $this->walk($this->message(['sender' => 'someother@outsider.example']));
        $this->assertSame(0, $report['followups'], 'sender equality refuses the match');
        $this->assertCount(1, $report['tickets'], 'the reply is NEW intake (section 7a)');
        $newId = $report['tickets'][0];
        $this->assertNotSame($this->ticketId, $newId, 'never writes into another sender\'s ticket');
        $comments = $this->pdo->query('SELECT COUNT(*) FROM comments WHERE task_id = ' . $this->ticketId)->fetchColumn();
        $this->assertSame(0, (int)$comments, 'the original ticket stays untouched');
    }

    public function test_a_final_ticket_reopens_to_the_account_start_status(): void
    {
        $this->pdo->exec('UPDATE tasks SET status_id = 20 WHERE id = ' . $this->ticketId);
        [$report] = $this->walk();
        $this->assertSame(1, $report['followups']);
        $status = $this->pdo->query('SELECT status_id FROM tasks WHERE id = ' . $this->ticketId)->fetchColumn();
        $this->assertSame(10, (int)$status, 'the §14.1 default: reopen to the account start status');
        $history = $this->pdo->query("SELECT event, details FROM task_history WHERE task_id = " . $this->ticketId . " AND event = 'Status changed'")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($history, 'the reopen rides the history');
    }

    public function test_attachments_ride_the_caps_and_land_on_the_ticket(): void
    {
        [$report] = $this->walk($this->message(['attachments' => [
            ['name' => 'trace.log', 'content' => 'the trace', 'content_type' => 'text/plain'],
            ['name' => 'huge.bin', 'content' => str_repeat('x', 6 * 1024 * 1024), 'content_type' => 'application/octet-stream'],
        ]]));
        $this->assertSame(1, $report['followups']);
        $stored = $this->pdo->query('SELECT COUNT(*) FROM attachments WHERE task_id = ' . $this->ticketId)->fetchColumn();
        $this->assertSame(1, (int)$stored, 'the small attachment lands');
        $dropped = $this->pdo->query("SELECT details FROM task_history WHERE task_id = " . $this->ticketId . " AND event = 'Connector attachments dropped'")->fetchColumn();
        $this->assertStringContainsString('huge.bin', (string)$dropped, 'the oversize one joins the drop note');
    }

    public function test_a_failed_confirmation_is_logged_and_the_comment_stands(): void
    {
        [$report, $sent] = $this->walk(null, false);
        $this->assertSame(1, $report['followups'], 'the follow-up itself landed');
        $this->assertCount(2, $this->ledgerExternalIds(), 'a failed send records no ledger row - the seed ack stays the last one');
        $this->assertSame(1, count(array_filter($report['errors'], fn(string $e): bool => str_contains($e, 'confirmation send failed'))), 'the failure is logged');
        $comment = $this->pdo->query('SELECT COUNT(*) FROM comments WHERE task_id = ' . $this->ticketId)->fetchColumn();
        $this->assertSame(1, (int)$comment, 'the comment stands');
    }

    public function test_another_accounts_ticket_token_falls_through_to_intake(): void
    {
        // A second account's ticket with the same [#N] number carved into a
        // subject - the origin_account_id guard refuses the match.
        $this->pdo->exec("INSERT INTO messenger_accounts(id, name, adapter, enabled, credentials, department_id, workflow_id, start_status_id, accept_outsiders, created_at, updated_at)
            VALUES(9, 'admin@x', 'telegram', 1, '{}', NULL, NULL, NULL, 0, 0, 0)");
        $this->pdo->exec("INSERT INTO tasks(title, status_id, workflow_id, origin_account_id, origin_recipient, created_by, created_at, updated_at)
            VALUES('Foreign ticket', 10, {$this->wf}, 9, 'admin@x', 3, 0, 0)");
        $foreignId = (int)$this->pdo->lastInsertId();
        [$report] = $this->walk($this->message(['subject' => 'Re: [#' . $foreignId . '] Foreign ticket', 'inReplyTo' => '', 'references' => '']));
        $this->assertSame(0, $report['followups'], 'the token of another account\'s ticket never matches');
        $this->assertCount(1, $report['tickets'], 'the message is NEW intake on its own account');
    }

    public function test_the_rate_limit_drops_a_follow_up_of_an_over_limit_sender(): void
    {
        // The sender just caused the §10 default of five tickets inside the
        // window: the same gate the intake rides refuses the follow-up too.
        for ($i = 0; $i < 4; $i++) {
            $this->pdo->exec("INSERT INTO tasks(title, status_id, workflow_id, origin_account_id, origin_recipient, created_by, created_at, updated_at)
                VALUES('Filler ticket $i', 10, 1, 5, 'requester@outsider.example', 3, " . time() . ", " . time() . ")");
        }
        $this->pdo->exec('UPDATE tasks SET created_at = ' . time() . ' WHERE id = ' . $this->ticketId);
        [$report] = $this->walk();
        $this->assertSame(0, $report['followups'], 'the rate-limited follow-up is dropped');
        $this->assertSame(1, $report['dropped']);
        $comments = $this->pdo->query('SELECT COUNT(*) FROM comments WHERE task_id = ' . $this->ticketId)->fetchColumn();
        $this->assertSame(0, (int)$comments, 'no comment on a dropped follow-up');
    }

    public function test_a_broken_chain_lands_the_comment_and_notes_the_failed_reopen(): void
    {
        // Raul's 18:56 guard: the account's start status is gone since the
        // ticket was intaken - the comment lands (never lose the message),
        // the FAILED reopen is noted in history, the ticket stays put.
        $this->pdo->exec('UPDATE messenger_accounts SET start_status_id = NULL WHERE id = 5');
        $this->pdo->exec('UPDATE tasks SET status_id = 20 WHERE id = ' . $this->ticketId);
        [$report, $sent] = $this->walk();
        $this->assertSame(1, $report['followups'], 'the follow-up lands on the broken chain');
        $status = $this->pdo->query('SELECT status_id FROM tasks WHERE id = ' . $this->ticketId)->fetchColumn();
        $this->assertSame(20, (int)$status, 'the ticket stays in its final status - nothing to reopen to');
        $comment = $this->pdo->query('SELECT COUNT(*) FROM comments WHERE task_id = ' . $this->ticketId)->fetchColumn();
        $this->assertSame(1, (int)$comment, 'the message is never lost - the comment stands');
        $history = $this->pdo->query("SELECT event, details FROM task_history WHERE task_id = " . $this->ticketId . " AND event = 'Reopen failed'")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($history, 'the failed reopen is noted in history');
        $this->assertStringContainsString('start status is missing', (string)$history['details']);
        $this->assertCount(1, $sent, 'the Added-to-#N confirmation still answers');
        $note = array_values(array_filter($report['notes'], fn(string $n): bool => str_contains($n, 'reopen failed')));
        $this->assertCount(1, $note, 'the walk reports the failed reopen');
    }

    /** @return list<string> */
    private function ledgerExternalIds(): array
    {
        return array_map(
            fn(array $r): string => (string)$r['external_id'],
            $this->pdo->query('SELECT external_id FROM messenger_outbound ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)
        );
    }
}
