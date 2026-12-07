<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #26: the spec v4 section 13 item 17 E2E walk suite - the three use
 * cases threaded END TO END through the deployed tree on injected
 * transports (no real mail server, no Telegram account - the #23 adapter
 * pattern). The individual gates carry their own suites (the #24 intake,
 * #64 follow-up, #25 outbound, #66 notify, #67 command rounds); this side
 * pins the WHOLE journey the spec promises, in one story per use case:
 *
 * - U2 bug report via email: intake with an attachment -> ticket with the
 *   account's default ticket type in the routed start status -> the admin
 *   ping through the notify target's own account -> the requester's
 *   follow-up -> the staff answer marked send-to-requester through the REAL
 *   quick change save -> the batch reply flush -> the final-status result
 *   notice - the internal comment stays inside the board the whole time,
 * - U1 contact via Telegram: a real TelegramAdapter over a scripted Bot
 *   API - the update normalizes to the message model, the intake opens on
 *   the routing chain, the ack and the marked reply ride sendMessage on the
 *   same chat,
 * - U3 admin commands: the mapped sender's /status and /comment answer in
 *   the same chat, the comment lands as the mapped user,
 * - the safety nets the walk must not cross: an unroutable account reports
 *   and retries without a ticket, a foreign reply never enters someone
 *   else's ticket, automatic mail is dropped without any reply, an email
 *   command without an SPF/DKIM pass is treated as an outsider message
 *   (the #68 gate) while the authenticated same command answers.
 */
final class ConnectorE2eWalkTest extends E2eTestCase
{
    /** @var list<int> task ids the walks opened - removed on tear down */
    private array $taskIds = [];

    /** @var list<string> evidence store files this suite wrote - unlinked on tear down */
    private array $evidenceFiles = [];

    /**
     * Brings the whole connector chain into the process exactly once (the
     * ConnectorPipelineTest loading discipline): a pristine process loads
     * the DEPLOYED copies (the poll-boot context, helpers first); a process
     * that already carries connector symbols (the unit suite preloaded the
     * same sources from the repository root) never re-loads the deployed
     * files - every chain file requires its siblings by absolute path, so
     * a second copy would double-declare.
     */
    private static function requireDeployedConnector(): void
    {
        $root = TestServer::docRoot();
        if (!function_exists('tb_connector_user_id')) {
            require_once $root . '/src/helpers.php';
        }
        if (!interface_exists(\MessengerInterface::class, false)) {
            require_once $root . '/src/MessengerInterface.php';
        }
        if (!class_exists(\MessengerMessage::class, false)) {
            require_once $root . '/src/MessengerMessage.php';
        }
        if (!class_exists(\EmailAdapter::class, false)) {
            require_once $root . '/src/EmailAdapter.php';
        }
        if (!class_exists(\TelegramAdapter::class, false)) {
            require_once $root . '/src/TelegramAdapter.php';
        }
        if (!function_exists('tb_connector_loop_guard')) {
            require_once $root . '/src/connector_guards.php';
        }
        if (!function_exists('tb_messenger_adapter_types')) {
            require_once $root . '/src/messenger.php';
        }
        if (!function_exists('tb_connector_process_message')) {
            require_once $root . '/src/connector_pipeline.php';
        }
        if (!function_exists('tb_connector_outbound_account')) {
            require_once $root . '/src/connector_outbound.php';
        }
        if (!function_exists('tb_connector_command_handle')) {
            require_once $root . '/src/connector_commands.php';
        }
    }

    /**
     * The routing fixture straight through the deployed database. Non
     * colliding ids: the real install flow (adminSession) has already
     * seeded the board's first-run department and statuses, and every
     * other connector E2E class seeds its own range - this suite rides
     * 110+ only. All three accounts share one department -> workflow ->
     * start/final chain; the email intake and the two bots stay fully
     * routed (the FK-carrying columns stay filled - the deployed install
     * does not allow NULLs there, the #66 E2E pattern).
     */
    private function seedWalkRouting(): array
    {
        $pdo = TestServer::pdo();
        $pdo->exec("INSERT INTO departments(id, name, created_at, updated_at) VALUES(110, 'Connector Walk E2E', 0, 0)");
        $pdo->exec("INSERT INTO statuses(id, name, sort_order, is_done, is_default_start) VALUES(110, 'WALK START', 1, 0, 1), (112, 'WALK RESOLVED', 2, 1, 0)");
        $pdo->exec("INSERT INTO workflows(id, name, dept_scope, department_id, created_at, updated_at) VALUES(110, 'Walk flow', 110, 110, 0, 0)");
        $pdo->exec("INSERT INTO workflow_statuses(workflow_id, status_id, sort_order) VALUES(110, 110, 1), (110, 112, 2)");
        // The v4 item 3 catalog shape (#44): department-scoped "Bug" type.
        $pdo->exec("INSERT INTO ticket_types(department_id, dept_scope, name, sort_order, created_at) VALUES(110, 110, 'Bug', 1, 0)");
        $pdo->exec("INSERT INTO messenger_accounts(id, name, adapter, enabled, credentials, department_id, workflow_id, start_status_id, accept_outsiders, default_ticket_type_id, notify_sender_id, created_at, updated_at)
            VALUES(110, 'walk-u2@example.com', 'email', 1, '{}', 110, 110, 110, 1, NULL, NULL, 0, 0),
            (111, '@WalkU1Bot', 'telegram', 1, '{}', 110, 110, 110, 1, NULL, NULL, 0, 0),
            (112, '@WalkU3Bot', 'telegram', 1, '{}', 110, 110, 110, 0, NULL, NULL, 0, 0)");
        // 110: the U2 admin ping target - a mapped sender row on the ADMIN
        //      bot's account (the ping rides THAT account, #66 section 6).
        // 111: the U3 admin sender - chat id 777 mapped to the installed
        //      admin (user 1), the web-parity permission carrier.
        // 112: a mapped sender on the EMAIL account for the #68 gate walk.
        $pdo->exec("INSERT INTO messenger_senders(id, account_id, address, user_id, created_at)
            VALUES(110, 111, '90210', NULL, 0), (111, 112, '777', 1, 0), (112, 110, 'staff@example.org', 1, 0)");
        return $pdo->query('SELECT * FROM messenger_accounts WHERE id = 110')->fetch(\PDO::FETCH_ASSOC);
    }

    /** The post-save row of an account (the UI writer re-cut reads it back). */
    private function accountRow(int $id): array
    {
        return TestServer::pdo()->query('SELECT * FROM messenger_accounts WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
    }

    /** The walk's base report shape (the pipeline mutates it). */
    private function report(string $accountName): array
    {
        return ['account' => $accountName, 'connected' => true, 'error' => '', 'received' => 1, 'skipped' => 0, 'dropped' => 0, 'ignored' => 0, 'commands' => 0, 'followups' => 0, 'tickets' => [], 'notes' => [], 'errors' => []];
    }

    /**
     * A scripted email transport: nothing inbound (the walk feeds
     * process_message directly, the #66 pattern), every send recorded.
     */
    private function emailAdapter(string $outboundId): object
    {
        return new class($outboundId) implements \MessengerInterface {
            /** @var list<array{recipient: string, subject: string, body: string, attachments: array}> */
            public array $sent = [];
            private string $outboundId;
            public function __construct(string $outboundId) { $this->outboundId = $outboundId; }
            public function connect(): bool { return true; }
            public function receive(): array { return []; }
            public function send(string $recipient, string $subject, string $body, array $attachments = []): bool
            {
                $this->sent[] = ['recipient' => $recipient, 'subject' => $subject, 'body' => $body, 'attachments' => $attachments];
                return true;
            }
            public function lastOutboundId(): string { return $this->outboundId; }
        };
    }

    /**
     * A recording in-memory Bot API over which the REAL deployed
     * TelegramAdapter runs - the #23 E2E pattern, stateful on getUpdates
     * so a second poll of the same adapter sees an empty queue.
     */
    private function botApi(array $updates, array &$calls): callable
    {
        $served = false;
        return function (string $method, array $fields, array $sentFiles) use ($updates, &$calls, &$served): ?array {
            $calls[] = ['method' => $method, 'fields' => $fields, 'files' => $sentFiles];
            if ($method === 'getMe') {
                return ['ok' => true, 'result' => ['id' => 1, 'username' => 'walk_bot']];
            }
            if ($method === 'getUpdates') {
                if ($served) return ['ok' => true, 'result' => []];
                $served = true;
                return ['ok' => true, 'result' => $updates];
            }
            if ($method === 'sendMessage' || $method === 'sendDocument') {
                return ['ok' => true, 'result' => ['message_id' => 500 + count($calls)]];
            }
            return null;
        };
    }

    /** The store root the LOADED connector chain reads and writes. */
    private static function storeRoot(): string
    {
        $ref = new \ReflectionFunction('tb_connector_outbound_attachment_content');
        return dirname($ref->getFileName(), 2) . '/uploads';
    }

    protected function tearDown(): void
    {
        $pdo = TestServer::pdo();
        foreach ($this->taskIds as $taskId) {
            // The store files the walk created (the intake attachment rides
            // the loaded chain's root too) - removed with the rows.
            $stored = $pdo->query('SELECT stored_name FROM attachments WHERE task_id = ' . (int)$taskId)->fetchAll(\PDO::FETCH_COLUMN);
            foreach ($stored as $name) {
                if (is_string($name) && $name !== '' && is_file(self::storeRoot() . '/' . $name)) {
                    @unlink(self::storeRoot() . '/' . $name);
                }
            }
            $pdo->exec('DELETE FROM messenger_seen WHERE task_id = ' . (int)$taskId);
            $pdo->exec('DELETE FROM messenger_outbound WHERE task_id = ' . (int)$taskId);
            $pdo->exec('DELETE FROM comments WHERE task_id = ' . (int)$taskId);
            $pdo->exec('DELETE FROM task_history WHERE task_id = ' . (int)$taskId);
            $pdo->exec('DELETE FROM attachments WHERE task_id = ' . (int)$taskId);
            $pdo->exec('DELETE FROM task_assignees WHERE task_id = ' . (int)$taskId);
            $pdo->exec('DELETE FROM tasks WHERE id = ' . (int)$taskId);
        }
        $pdo->exec('DELETE FROM messenger_senders WHERE id IN (110, 111, 112)');
        $pdo->exec('DELETE FROM messenger_accounts WHERE id IN (110, 111, 112)');
        $pdo->exec('DELETE FROM ticket_types WHERE dept_scope = 110');
        $pdo->exec('DELETE FROM workflow_statuses WHERE workflow_id = 110');
        $pdo->exec('DELETE FROM workflows WHERE id = 110');
        $pdo->exec('DELETE FROM statuses WHERE id IN (110, 112)');
        $pdo->exec('DELETE FROM departments WHERE id = 110');
        foreach ($this->evidenceFiles as $name) {
            if (is_file(self::storeRoot() . '/' . $name)) @unlink(self::storeRoot() . '/' . $name);
        }
        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // U2 - the bug report email walk (spec section 13 item 17, use case U2)
    // ---------------------------------------------------------------------

    public function test_u2_email_bug_report_walk_runs_the_full_spec_journey(): void
    {
        self::requireDeployedConnector();
        // The connector user rides the real install flow (user 1): the
        // intake's created_by FK and connector_user_id share it, the #24
        // E2E pattern.
        $admin = $this->adminSession();
        $GLOBALS['TB_CONFIG']['connector_user_id'] = 1;
        $GLOBALS['TB_CONFIG']['board_url'] = 'https://board.example.test';
        $GLOBALS['TB_CONFIG']['max_upload_bytes'] = 5 * 1024 * 1024;
        $this->seedWalkRouting();
        $pdo = TestServer::pdo();
        $typeId = (int)$pdo->query("SELECT id FROM ticket_types WHERE dept_scope = 110 AND name = 'Bug'")->fetchColumn();

        // The per-account settings (default ticket type + notify target)
        // are produced by the REAL UI writer - the account edit save, the
        // #66 AC5/AC7 pattern - never by a direct column seed.
        $editPost = $admin->post('/?page=messenger_edit', [
            'action' => 'save_messenger_account',
            'id' => '110',
            'name' => 'walk-u2@example.com',
            'adapter' => 'email',
            'enabled' => '1',
            'accept_outsiders' => '1',
            'credentials[imap_host]' => '127.0.0.1',
            'credentials[imap_port]' => '993',
            'credentials[imap_user]' => 'walk-u2@example.com',
            'credentials[imap_password]' => 'walk-imap-pass',
            'credentials[smtp_host]' => '127.0.0.1',
            'credentials[smtp_port]' => '587',
            'credentials[smtp_user]' => 'walk-u2@example.com',
            'credentials[smtp_password]' => 'walk-smtp-pass',
            'credentials[from_address]' => 'walk-u2@example.com',
            'department_id' => '110',
            'workflow_id' => '110',
            'start_status_id' => '110',
            'default_ticket_type_id' => (string)$typeId,
            'notify_sender_id' => '110',
        ]);
        $this->assertSame(302, $editPost->status, 'The account edit save redirects. Body: ' . substr($editPost->body, 0, 400));
        $account = $this->accountRow(110);
        $this->assertSame($typeId, (int)$account['default_ticket_type_id'], 'the UI writer stored the default ticket type');
        $this->assertSame(110, (int)$account['notify_sender_id'], 'the UI writer stored the notify target as the senders row id');

        // Gate 4 - the bug report arrives with an attachment.
        $logBytes = 'TypeError: notes is undefined\n    at save (notes.js:42)';
        $intake = $this->emailAdapter('<walk-u2-ack@example.org>');
        $notify = $this->emailAdapter('<walk-u2-ping@example.org>');
        $report = $this->report('walk-u2@example.com');
        \tb_connector_process_message($pdo, $account, $intake, \MessengerMessage::fromArray([
            'sender' => 'rita@outsider.example',
            'subject' => 'Cannot save the release notes',
            'body' => 'The save button does nothing on the notes page.',
            'externalId' => '<walk-u2-in@example.org>',
            'originName' => 'Rita Requester',
            'attachments' => [['name' => 'console.log', 'content' => $logBytes, 'content_type' => 'text/plain']],
        ]), $report, $notify);
        $this->assertSame([], $report['errors'], json_encode($report));
        $this->assertCount(1, $report['tickets'], 'the walk opened the ticket');
        $taskId = $report['tickets'][0];
        $this->taskIds[] = $taskId;

        // The ticket rides the routing chain, the default type and the origin.
        // The type rides the managed catalog token (#44): 'tt<id>'.
        $task = $pdo->query('SELECT * FROM tasks WHERE id = ' . $taskId)->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(110, (int)$task['status_id'], 'the routed start status');
        $this->assertSame(110, (int)$task['workflow_id'], 'the routed workflow');
        $this->assertSame('tt' . $typeId, (string)$task['ticket_type'], 'the account default ticket type applied (the managed catalog token)');
        $typeName = $pdo->query('SELECT name FROM ticket_types WHERE id = ' . $typeId)->fetchColumn();
        $this->assertSame('Bug', (string)$typeName);
        $this->assertSame('rita@outsider.example', (string)$task['origin_recipient'], 'the origin sender saved for the replies');
        $this->assertSame('Rita Requester', (string)$task['origin_name'], 'the requester display name saved');
        $attachment = $pdo->query('SELECT original_name, mime_type, file_size FROM attachments WHERE task_id = ' . $taskId)->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($attachment, 'the intake attachment stored as a normal task attachment');
        $this->assertSame('console.log', (string)$attachment['original_name']);
        $this->assertSame(strlen($logBytes), (int)$attachment['file_size']);

        // Gate 4b - the admin ping through the notify target's account.
        $this->assertCount(1, $notify->sent, 'exactly one admin ping');
        $this->assertSame('90210', $notify->sent[0]['recipient'], 'the ping rides the mapped admin chat id');
        $this->assertStringContainsString('New ticket #' . $taskId, $notify->sent[0]['body']);
        $this->assertStringContainsString('Account: walk-u2@example.com', $notify->sent[0]['body']);
        $this->assertStringContainsString('?page=task&id=' . $taskId, $notify->sent[0]['body'], 'the board link');

        // Gate 5 - the acknowledgement, ledgered for follow-up matching.
        $this->assertCount(1, $intake->sent, 'the ack is the intake transport\'s only send');
        $this->assertSame('rita@outsider.example', $intake->sent[0]['recipient']);
        $this->assertSame('Re: [#' . $taskId . '] Cannot save the release notes', $intake->sent[0]['subject']);
        $this->assertSame('Received as #' . $taskId, $intake->sent[0]['body']);
        $ack = $pdo->query("SELECT external_id FROM messenger_outbound WHERE task_id = " . $taskId . " AND external_id = '<walk-u2-ack@example.org>'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($ack, 'the ack id joined the ledger');

        // Gate 3b - the requester replies to the ack: a follow-up, no second ticket.
        $reply = $this->emailAdapter('<walk-u2-confirm@example.org>');
        $replyReport = $this->report('walk-u2@example.com');
        \tb_connector_process_message($pdo, $account, $reply, \MessengerMessage::fromArray([
            'sender' => 'rita@outsider.example',
            'subject' => 'Re: [#' . $taskId . '] Cannot save the release notes',
            'body' => 'It also breaks when the notes contain a semicolon.',
            'externalId' => '<walk-u2-reply@example.org>',
            'inReplyTo' => '<walk-u2-ack@example.org>',
        ]), $replyReport);
        $this->assertSame([], $replyReport['errors'], json_encode($replyReport));
        $this->assertSame(1, $replyReport['followups'], 'the reply matched through the ledger');
        $this->assertSame([], $replyReport['tickets'], 'no second ticket');
        $followup = $pdo->query('SELECT body, from_requester FROM comments WHERE task_id = ' . $taskId)->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('It also breaks when the notes contain a semicolon.', (string)$followup['body']);
        $this->assertSame(1, (int)$followup['from_requester'], 'flagged from_requester');
        $this->assertCount(1, $reply->sent, 'the Added to #N confirmation');

        // Staff answers through the REAL quick change save: one marked
        // comment for the requester, one internal comment that must stay
        // inside the board (section 8: internal work never leaks).
        $marked = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => 'The fix is in, evidence attached.',
            'send_to_requester' => '1',
        ]);
        $this->assertSame(302, $marked->status, 'The marked staff answer saves. Body: ' . substr($marked->body, 0, 400));
        $internal = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => 'Internal: the mime parser needs a re-cut before the next release.',
        ]);
        $this->assertSame(302, $internal->status, 'The internal comment saves. Body: ' . substr($internal->body, 0, 400));
        $flags = $pdo->query('SELECT body, send_to_requester FROM comments WHERE task_id = ' . $taskId . ' ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame(1, (int)$flags[1]['send_to_requester'], 'the marked answer rides the send flag');
        $this->assertSame(0, (int)$flags[2]['send_to_requester'], 'the internal comment stays unmarked');

        // Staff evidence joins the ticket through the marked store row (the
        // #25 E2E pattern: the fixture file lands in the store root the
        // LOADED connector chain reads - in the full-suite shape the repo
        // copy serves the walk while the HTTP server deploys its own tree,
        // so the row and its bytes must share the chain's root). Section 8:
        // attachments staff added and marked ride the reply; Rita's own
        // intake attachment stays unmarked - the store never auto-sends
        // content back out.
        $evidenceBytes = 'Fix verified: the notes save succeeds again.';
        $storeRoot = self::storeRoot();
        $stored = 'tb26-e2e-' . bin2hex(random_bytes(8)) . '.txt';
        file_put_contents($storeRoot . '/' . $stored, $evidenceBytes);
        $this->assertFileExists($storeRoot . '/' . $stored, 'the evidence bytes are in the loaded chain\'s store');
        $this->evidenceFiles[] = $stored;
        $pdo->prepare('INSERT INTO attachments(task_id,user_id,stored_name,original_name,mime_type,file_size,send_to_requester,created_at) VALUES(?,?,?,?,?,?,1,?)')
            ->execute([$taskId, 1, $stored, 'fix-evidence.txt', 'text/plain', strlen($evidenceBytes), time()]);

        // One flush: the marked content (comment + attachment) leaves as
        // ONE batch reply; the internal comment never does.
        $outbound = $this->emailAdapter('<walk-u2-reply-out@example.org>');
        $outReport = \tb_connector_outbound_account($pdo, $account, $outbound);
        $this->assertSame([], $outReport['errors'], json_encode($outReport));
        $this->assertCount(1, $outReport['replies'], 'one batch reply');
        $send = $outbound->sent[0];
        $this->assertSame('rita@outsider.example', $send['recipient']);
        $this->assertSame('Re: [#' . $taskId . '] Cannot save the release notes', $send['subject']);
        $this->assertStringContainsString('The fix is in, evidence attached.', $send['body']);
        $this->assertStringNotContainsString('mime parser needs a re-cut', $send['body'], 'the internal comment never leaks');
        $this->assertCount(1, $send['attachments'], 'exactly the staff-marked evidence rides the reply');
        $this->assertSame('fix-evidence.txt', $send['attachments'][0]['name']);
        $this->assertSame($evidenceBytes, $send['attachments'][0]['content']);
        $stamped = $pdo->query('SELECT original_name, sent_to_requester_at FROM attachments WHERE task_id = ' . $taskId . ' ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame(0, (int)($stamped[0]['sent_to_requester_at'] !== null), 'the unmarked intake attachment never rides');
        $this->assertNotNull($stamped[1]['sent_to_requester_at'], 'the marked evidence stamped as sent');
        $stampedComments = $pdo->query('SELECT sent_to_requester_at FROM comments WHERE task_id = ' . $taskId . ' ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertNotNull($stampedComments[1]['sent_to_requester_at'], 'the marked comment stamped as sent');
        $this->assertNull($stampedComments[2]['sent_to_requester_at'], 'the internal comment stays unsent');
        $history = $pdo->query("SELECT event FROM task_history WHERE task_id = " . $taskId . " AND event = 'Requester reply sent'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($history, 'the reply history row is written');

        // The final status: the result notice is the ONLY new send, the
        // internal churn that led here never reached the requester.
        $move = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId, 'status_id' => '112',
        ]);
        $this->assertSame(302, $move->status, 'The final status move saves. Body: ' . substr($move->body, 0, 400));
        $noticeReport = \tb_connector_outbound_account($pdo, $account, $outbound);
        $this->assertSame([], $noticeReport['errors'], json_encode($noticeReport));
        $this->assertSame([$taskId], $noticeReport['notices'], 'one result notice');
        $notice = $outbound->sent[1];
        $this->assertSame('rita@outsider.example', $notice['recipient']);
        $this->assertSame('Re: [#' . $taskId . '] Cannot save the release notes', $notice['subject']);
        $this->assertStringContainsString('has been resolved (status: WALK RESOLVED)', $notice['body']);
        $noticeHistory = $pdo->query("SELECT event FROM task_history WHERE task_id = " . $taskId . " AND event = 'Requester result notice'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($noticeHistory, 'the result notice history row is written');

        // The real application serves the connector ticket like any other.
        $page = $admin->taskPage($taskId);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('Cannot save the release notes'), 'the ticket renders on the board');
    }

    // ---------------------------------------------------------------------
    // U1 - the contact Telegram walk (spec section 13 item 17, use case U1)
    // ---------------------------------------------------------------------

    public function test_u1_telegram_contact_walk_normalizes_intakes_and_answers(): void
    {
        self::requireDeployedConnector();
        $admin = $this->adminSession();
        $GLOBALS['TB_CONFIG']['connector_user_id'] = 1;
        $GLOBALS['TB_CONFIG']['max_upload_bytes'] = 5 * 1024 * 1024;
        $this->seedWalkRouting();
        $pdo = TestServer::pdo();
        $account = $this->accountRow(111);

        // The outsider's first contact message arrives as a Bot API update.
        $calls = [];
        $api = $this->botApi([
            ['update_id' => 100, 'message' => ['message_id' => 1, 'chat' => ['id' => 4242], 'text' => 'Hello, my invoice #4711 is wrong']],
        ], $calls);
        $telegram = new \TelegramAdapter(['bot_token' => 'WALK-TOKEN', 'poll_interval' => '2'], $api);
        $report = \tb_connector_process_account($pdo, $account, $telegram);

        $this->assertSame([], $report['errors'], json_encode($report));
        $this->assertSame(1, $report['received'], 'the deployed adapter normalized the update');
        $this->assertCount(1, $report['tickets'], 'the intake opened the ticket');
        $taskId = $report['tickets'][0];
        $this->taskIds[] = $taskId;

        // The ticket rides the routing chain, creator = the connector user
        // (the chat id is an outsider), origin = the chat id.
        $task = $pdo->query('SELECT title, status_id, workflow_id, created_by, origin_recipient FROM tasks WHERE id = ' . $taskId)->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('Hello, my invoice #4711 is wrong', (string)$task['title'], 'the first body line is the intake title (no subject on Telegram)');
        $this->assertSame(110, (int)$task['status_id'], 'the routed start status');
        $this->assertSame(110, (int)$task['workflow_id']);
        $this->assertSame(1, (int)$task['created_by'], 'the connector user created it');
        $this->assertSame('4242', (string)$task['origin_recipient'], 'the chat id rides the origin');

        // The ack rode sendMessage on the same chat, ledgered by the
        // adapter's own outbound id.
        $acks = array_values(array_filter($calls, static fn(array $c): bool => $c['method'] === 'sendMessage'));
        $this->assertCount(1, $acks, 'exactly one sendMessage: the ack');
        $this->assertSame('4242', (string)$acks[0]['fields']['chat_id']);
        $this->assertStringContainsString('Received as #' . $taskId, (string)$acks[0]['fields']['text']);
        $ledger = $pdo->query('SELECT external_id FROM messenger_outbound WHERE task_id = ' . $taskId)->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $ledger, 'the ack id joined the ledger');
        $this->assertNotSame('', (string)$ledger[0]['external_id'], 'the Telegram adapter exposes its outbound id');

        // Staff answers marked for the requester; the flush rides the same
        // Bot API shape (a second poll sees an empty queue).
        $calls2 = [];
        $api2 = $this->botApi([], $calls2);
        $telegram2 = new \TelegramAdapter(['bot_token' => 'WALK-TOKEN', 'poll_interval' => '2'], $api2);
        $pdo->prepare('INSERT INTO comments(task_id,user_id,body,send_to_requester,from_requester,created_at) VALUES(?,?,?,1,0,?)')
            ->execute([$taskId, 1, 'The corrected invoice is on its way.', time()]);
        $outReport = \tb_connector_outbound_account($pdo, $account, $telegram2);
        $this->assertSame([], $outReport['errors'], json_encode($outReport));
        $this->assertCount(1, $outReport['replies'], 'the marked reply flushed');
        $sends = array_values(array_filter($calls2, static fn(array $c): bool => $c['method'] === 'sendMessage'));
        $this->assertCount(1, $sends, 'exactly one sendMessage: the marked reply');
        $this->assertSame('4242', (string)$sends[0]['fields']['chat_id']);
        $this->assertStringContainsString('The corrected invoice is on its way.', (string)$sends[0]['fields']['text']);

        // The real application serves the connector ticket like any other.
        $page = $admin->taskPage($taskId);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('Hello, my invoice #4711 is wrong'), 'the ticket renders on the board');
    }

    // ---------------------------------------------------------------------
    // U3 - the admin command walk (spec section 13 item 17, use case U3)
    // ---------------------------------------------------------------------

    public function test_u3_admin_commands_answer_in_the_same_chat_and_act_as_the_user(): void
    {
        self::requireDeployedConnector();
        $admin = $this->adminSession();
        $GLOBALS['TB_CONFIG']['connector_user_id'] = 1;
        $this->seedWalkRouting();
        $pdo = TestServer::pdo();
        $account = $this->accountRow(112);

        // The board ticket the commands act on, created through the real UI.
        $targetId = $admin->createTask('Walk target ticket');
        $this->taskIds[] = $targetId;

        // The mapped admin (chat 777 -> user 1) runs /status then /comment.
        $calls = [];
        $api = $this->botApi([
            ['update_id' => 200, 'message' => ['message_id' => 10, 'chat' => ['id' => 777], 'text' => '/status ' . $targetId]],
            ['update_id' => 201, 'message' => ['message_id' => 11, 'chat' => ['id' => 777], 'text' => '/comment ' . $targetId . ' Verified on staging, closing the round.']],
        ], $calls);
        $telegram = new \TelegramAdapter(['bot_token' => 'WALK-TOKEN', 'poll_interval' => '2'], $api);
        $report = \tb_connector_process_account($pdo, $account, $telegram);

        $this->assertSame([], $report['errors'], json_encode($report));
        $this->assertSame(2, $report['received']);
        $this->assertSame(2, $report['commands'], 'both updates classified as admin commands');
        $this->assertSame([], $report['tickets'], 'commands never open tickets');

        // Both answers rode the SAME chat the commands came from.
        $answers = array_values(array_filter($calls, static fn(array $c): bool => $c['method'] === 'sendMessage'));
        $this->assertCount(2, $answers, 'one answer per command');
        $this->assertSame('777', (string)$answers[0]['fields']['chat_id']);
        $this->assertSame('777', (string)$answers[1]['fields']['chat_id']);

        // /status answers the board state of the ticket.
        $statusAnswer = (string)$answers[0]['fields']['text'];
        $this->assertStringContainsString('#' . $targetId . ' Walk target ticket', $statusAnswer);
        $this->assertStringContainsString('Status: TODO', $statusAnswer, 'the bootstrap start status name');
        $this->assertStringContainsString('Assignees:', $statusAnswer);
        $this->assertStringContainsString('Last comment:', $statusAnswer);

        // /comment landed as the mapped user (user 1 = admin), the answer
        // confirms, and the board shows it.
        $comment = $pdo->query('SELECT body, user_id FROM comments WHERE task_id = ' . $targetId . ' ORDER BY id')->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($comment, 'the command comment landed on the ticket');
        $this->assertSame('Verified on staging, closing the round.', (string)$comment['body']);
        $this->assertSame(1, (int)$comment['user_id'], 'the comment acts as the mapped user');
        $commentAnswer = (string)$answers[1]['fields']['text'];
        $this->assertStringContainsString('#' . $targetId, $commentAnswer, 'the confirmation names the ticket');

        $page = $admin->taskPage($targetId);
        $this->assertTrue($page->contains('Verified on staging, closing the round.'), 'the board serves the command comment');
    }

    // ---------------------------------------------------------------------
    // The safety nets the walks must not cross (spec section 10)
    // ---------------------------------------------------------------------

    public function test_an_unroutable_account_reports_and_leaves_the_message_unseen(): void
    {
        self::requireDeployedConnector();
        $this->adminSession();
        $GLOBALS['TB_CONFIG']['connector_user_id'] = 1;
        $this->seedWalkRouting();
        $pdo = TestServer::pdo();
        // Break the routing chain under the seeded account the house way
        // (the #61 unit pattern): NULL the account's start status link -
        // the chain is checked live at intake through the account columns.
        $pdo->exec('UPDATE messenger_accounts SET start_status_id = NULL WHERE id = 110');
        $account = $this->accountRow(110);

        $intake = $this->emailAdapter('<walk-unroutable@example.org>');
        $report = $this->report('walk-u2@example.com');
        \tb_connector_process_message($pdo, $account, $intake, \MessengerMessage::fromArray([
            'sender' => 'rita@outsider.example',
            'subject' => 'Unroutable intake',
            'body' => 'The routing chain is broken.',
            'externalId' => '<walk-unroutable-in@example.org>',
        ]), $report);

        $this->assertSame([], $report['tickets'], 'no ticket without a routing chain');
        $this->assertCount(1, $report['errors'], 'the configuration error is reported, not swallowed');
        $this->assertStringContainsString('intake refused', (string)$report['errors'][0]);
        $this->assertStringContainsString('retried next poll', (string)$report['errors'][0]);
        $this->assertCount(0, $intake->sent, 'no ack left the board');
        $seen = $pdo->query("SELECT COUNT(*) FROM messenger_seen WHERE external_id = '<walk-unroutable-in@example.org>'")->fetchColumn();
        $this->assertSame(0, (int)$seen, 'the message stays unseen - it retries once the chain is repaired');
    }

    public function test_a_foreign_reply_opens_its_own_ticket_never_someone_elses(): void
    {
        self::requireDeployedConnector();
        $this->adminSession();
        $GLOBALS['TB_CONFIG']['connector_user_id'] = 1;
        $this->seedWalkRouting();
        $pdo = TestServer::pdo();
        $account = $this->accountRow(110);

        // Rita's intake opens ticket #N, the ack joins the ledger.
        $intake = $this->emailAdapter('<walk-foreign-ack@example.org>');
        $report = $this->report('walk-u2@example.com');
        \tb_connector_process_message($pdo, $account, $intake, \MessengerMessage::fromArray([
            'sender' => 'rita@outsider.example',
            'subject' => 'Foreign reply fixture',
            'body' => 'Rita opens the ticket.',
            'externalId' => '<walk-foreign-in@example.org>',
        ]), $report);
        $this->assertSame([], $report['errors'], json_encode($report));
        $taskId = $report['tickets'][0];
        $this->taskIds[] = $taskId;

        // A DIFFERENT sender replies with the exact ack reference: the
        // sender equality rule (section 7a) refuses the match - it is a
        // NEW intake ticket, never a comment inside Rita's ticket.
        $foreign = $this->emailAdapter('<walk-foreign-confirm@example.org>');
        $foreignReport = $this->report('walk-u2@example.com');
        \tb_connector_process_message($pdo, $account, $foreign, \MessengerMessage::fromArray([
            'sender' => 'mallory@outsider.example',
            'subject' => 'Re: [#' . $taskId . '] Foreign reply fixture',
            'body' => 'Trying to write into someone else\'s ticket.',
            'externalId' => '<walk-foreign-reply@example.org>',
            'inReplyTo' => '<walk-foreign-ack@example.org>',
        ]), $foreignReport);
        $this->assertSame([], $foreignReport['errors'], json_encode($foreignReport));
        $this->assertSame(0, $foreignReport['followups'], 'the foreign reply never matched');
        $this->assertCount(1, $foreignReport['tickets'], 'it opened its own ticket');
        $foreignId = $foreignReport['tickets'][0];
        $this->taskIds[] = $foreignId;
        $this->assertNotSame($taskId, $foreignId);
        $comments = $pdo->query('SELECT COUNT(*) FROM comments WHERE task_id = ' . $taskId)->fetchColumn();
        $this->assertSame(0, (int)$comments, 'Rita\'s ticket carries no foreign comment');
        $origin = $pdo->query('SELECT origin_recipient FROM tasks WHERE id = ' . $foreignId)->fetchColumn();
        $this->assertSame('mallory@outsider.example', (string)$origin, 'the foreign ticket rides its own sender');
    }

    public function test_automatic_mail_is_dropped_without_any_reply(): void
    {
        self::requireDeployedConnector();
        $this->adminSession();
        $GLOBALS['TB_CONFIG']['connector_user_id'] = 1;
        $this->seedWalkRouting();
        $pdo = TestServer::pdo();
        $account = $this->accountRow(110);

        $intake = $this->emailAdapter('<walk-loop@example.org>');
        $report = $this->report('walk-u2@example.com');
        \tb_connector_process_message($pdo, $account, $intake, \MessengerMessage::fromArray([
            'sender' => 'list-runner@lists.example.org',
            'subject' => 'Monthly digest',
            'body' => 'Nothing to act on.',
            'externalId' => '<walk-loop-in@example.org>',
            'autoReplyMarkers' => ['Auto-Submitted' => 'auto-generated'],
        ]), $report);

        $this->assertSame(1, $report['dropped'], 'the loop guard dropped the message');
        $this->assertSame([], $report['tickets'], 'no ticket');
        $this->assertSame([], $report['errors']);
        $this->assertCount(0, $intake->sent, 'never auto-reply to automatic mail');
        $seen = $pdo->query("SELECT task_id FROM messenger_seen WHERE external_id = '<walk-loop-in@example.org>'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($seen, 'the message is marked seen (dropped mail never retries)');
        $this->assertNull($seen['task_id']);
    }

    public function test_an_email_command_without_an_auth_pass_is_treated_as_outsider(): void
    {
        self::requireDeployedConnector();
        $admin = $this->adminSession();
        $GLOBALS['TB_CONFIG']['connector_user_id'] = 1;
        $this->seedWalkRouting();
        $pdo = TestServer::pdo();
        $account = $this->accountRow(110);
        $targetId = $admin->createTask('Auth gate fixture');
        $this->taskIds[] = $targetId;

        // The mapped sender runs a command over EMAIL without an
        // Authentication-Results pass: the #68 gate re-classifies the
        // message as an outsider intake - the command never runs.
        $refused = $this->emailAdapter('<walk-auth-refused@example.org>');
        $refusedReport = $this->report('walk-u2@example.com');
        \tb_connector_process_message($pdo, $account, $refused, \MessengerMessage::fromArray([
            'sender' => 'staff@example.org',
            'subject' => 'Status check',
            'body' => '/status ' . $targetId,
            'externalId' => '<walk-auth-refused-in@example.org>',
            'authResult' => '',
        ]), $refusedReport);
        $this->assertSame([], $refusedReport['errors'], json_encode($refusedReport));
        $this->assertSame(0, $refusedReport['commands'], 'the command was refused');
        $this->assertCount(1, $refusedReport['tickets'], 'the message became an outsider intake instead');
        $refusedId = $refusedReport['tickets'][0];
        $this->taskIds[] = $refusedId;
        $notes = implode("\n", $refusedReport['notes']);
        $this->assertStringContainsString('command refused (#68)', $notes);
        $this->assertStringContainsString('Authentication-Results', $notes);

        // The SAME command WITH an SPF pass runs: the answer leaves through
        // the email account, addressed to the mapped sender.
        $allowed = $this->emailAdapter('<walk-auth-allowed@example.org>');
        $allowedReport = $this->report('walk-u2@example.com');
        \tb_connector_process_message($pdo, $account, $allowed, \MessengerMessage::fromArray([
            'sender' => 'staff@example.org',
            'subject' => 'Status check',
            'body' => '/status ' . $targetId,
            'externalId' => '<walk-auth-allowed-in@example.org>',
            'authResult' => 'example.org; spf=pass smtp.mailfrom=staff@example.org',
        ]), $allowedReport);
        $this->assertSame([], $allowedReport['errors'], json_encode($allowedReport));
        $this->assertSame(1, $allowedReport['commands'], 'the authenticated command ran');
        $this->assertSame([], $allowedReport['tickets'], 'and it never opened a ticket');
        $this->assertCount(1, $allowed->sent, 'the /status answer');
        $this->assertSame('staff@example.org', $allowed->sent[0]['recipient'], 'the answer rides the same account to the sender');
        $this->assertStringContainsString('#' . $targetId . ' Auth gate fixture', $allowed->sent[0]['body']);
    }
}
