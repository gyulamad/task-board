<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #64: the requester follow-up gate, exercised from the DEPLOYED
 * application tree (the connector E2E pattern). The unit side pins the
 * matcher in depth against fake adapters over SQLite; this side pins what
 * the deployment itself ships:
 *
 * - the deployed connector_pipeline.php carries the follow-up gate (the
 *   function loads clean on top of the running app),
 * - no new updater allowlist entry - #64 ships no new src file, the
 *   pipeline entry the #24 round carries is the one it edits,
 * - a full deployed round trip: the intake walk opens the ticket and the
 *   ack joins the ledger, the requester's reply matches through it, the
 *   body lands flagged from_requester on a ticket the real application
 *   serves, the confirmation joins the ledger - and no second ticket.
 */
final class ConnectorFollowupTest extends E2eTestCase
{
    /** @var list<int> task ids the walks opened - removed on tear down */
    private array $taskIds = [];

    /** Requires the pipeline chain from the deployed tree, once. */
    private static function requireDeployedPipeline(): void
    {
        $root = TestServer::docRoot();
        // A real poll runs inside the application boot (helpers.php first);
        // the walk below replicates exactly that context.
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
        if (!function_exists('tb_connector_loop_guard')) {
            require_once $root . '/src/connector_guards.php';
        }
        if (!function_exists('tb_messenger_adapter_types')) {
            require_once $root . '/src/messenger.php';
        }
        if (!function_exists('tb_connector_followup_apply')) {
            require_once $root . '/src/connector_pipeline.php';
        }
    }

    /** The routing fixture straight through the deployed database. */
    private function seedRouting(): array
    {
        $pdo = TestServer::pdo();
        // Non-colliding ids: the real install flow (the admin session above)
        // has already seeded the board's first-run department and statuses.
        $pdo->exec("INSERT INTO departments(id, name, created_at, updated_at) VALUES(94, 'Connector E2E', 0, 0)");
        $pdo->exec("INSERT INTO statuses(id, name, sort_order, is_done, is_default_start) VALUES(95, 'E2E START', 1, 0, 1)");
        $pdo->exec("INSERT INTO workflows(id, name, dept_scope, department_id, created_at, updated_at) VALUES(95, 'E2E flow', 94, 94, 0, 0)");
        $pdo->exec("INSERT INTO workflow_statuses(workflow_id, status_id, sort_order) VALUES(95, 95, 1)");
        $pdo->exec("INSERT INTO messenger_accounts(id, name, adapter, enabled, credentials, department_id, workflow_id, start_status_id, accept_outsiders, created_at, updated_at)
            VALUES(95, 'e2e-followup@example.com', 'email', 1, '{}', 94, 95, 95, 1, 0, 0)");
        return $pdo->query('SELECT * FROM messenger_accounts WHERE id = 95')->fetch(\PDO::FETCH_ASSOC);
    }

    /** The scripted transport the walks consume. */
    private function adapter(string $outboundId): object
    {
        return new class($outboundId) implements \MessengerInterface {
            /** @var list<array{recipient: string, subject: string, body: string}> */
            public array $sent = [];
            private string $outboundId;
            public function __construct(string $outboundId) { $this->outboundId = $outboundId; }
            public function connect(): bool { return true; }
            public function receive(): array { return []; }
            public function send(string $recipient, string $subject, string $body, array $attachments = []): bool
            {
                $this->sent[] = ['recipient' => $recipient, 'subject' => $subject, 'body' => $body];
                return true;
            }
            public function lastOutboundId(): string { return $this->outboundId; }
        };
    }

    private function report(): array
    {
        return ['account' => 'e2e-followup@example.com', 'connected' => true, 'error' => '', 'received' => 1, 'skipped' => 0, 'dropped' => 0, 'ignored' => 0, 'commands' => 0, 'followups' => 0, 'tickets' => [], 'notes' => [], 'errors' => []];
    }

    protected function tearDown(): void
    {
        $pdo = TestServer::pdo();
        foreach ($this->taskIds as $taskId) {
            $pdo->exec('DELETE FROM messenger_seen WHERE task_id = ' . (int)$taskId);
            $pdo->exec('DELETE FROM messenger_outbound WHERE task_id = ' . (int)$taskId);
            $pdo->exec('DELETE FROM comments WHERE task_id = ' . (int)$taskId);
            $pdo->exec('DELETE FROM task_history WHERE task_id = ' . (int)$taskId);
            $pdo->exec('DELETE FROM attachments WHERE task_id = ' . (int)$taskId);
            $pdo->exec('DELETE FROM tasks WHERE id = ' . (int)$taskId);
        }
        $pdo->exec('DELETE FROM messenger_accounts WHERE id = 95');
        $pdo->exec('DELETE FROM workflow_statuses WHERE workflow_id = 95');
        $pdo->exec('DELETE FROM workflows WHERE id = 95');
        $pdo->exec('DELETE FROM statuses WHERE id = 95');
        $pdo->exec('DELETE FROM departments WHERE id = 94');
        parent::tearDown();
    }

    public function test_the_deployment_carries_the_follow_up_gate_and_needs_no_new_allowlist_entry(): void
    {
        $root = TestServer::docRoot();
        $this->assertFileExists($root . '/src/connector_pipeline.php', 'the pipeline ships in the deployment');
        $allowlistSource = (string)file_get_contents($root . '/updater.php');
        $this->assertStringContainsString("'src/connector_pipeline.php'", $allowlistSource, 'the #60 rule: the pipeline entry stays on the allowlist');
        self::requireDeployedPipeline();
        $this->assertTrue(function_exists('tb_connector_followup_apply'), 'the deployed copy carries the follow-up gate and loads clean on the running app');
    }

    public function test_a_deployed_reply_round_matches_confirms_and_never_reopens_a_second_ticket(): void
    {
        self::requireDeployedPipeline();
        // The connector user rides the real install flow (user 1): the
        // intake's created_by FK and the connector_user_id config share it,
        // the #24 E2E pattern.
        $admin = $this->adminSession();
        $GLOBALS['TB_CONFIG']['connector_user_id'] = 1;
        $GLOBALS['TB_CONFIG']['max_upload_bytes'] = 5 * 1024 * 1024;
        $account = $this->seedRouting();

        // Round one: the intake walk opens the ticket, the ack joins the ledger.
        $intake = $this->adapter('<e2e-ack-64@example.org>');
        $report = $this->report();
        \tb_connector_process_message(TestServer::pdo(), $account, $intake, \MessengerMessage::fromArray([
            'sender' => 'requester@outsider.example',
            'subject' => 'E2E followup ticket',
            'body' => 'Opened from the deployed tree.',
            'externalId' => '<e2e-msg-64@example.org>',
            'originName' => 'E2E Requester',
        ]), $report);
        $this->assertSame([], $report['errors'], json_encode($report));
        $this->assertCount(1, $report['tickets'], 'the intake round opened the ticket');
        $taskId = $report['tickets'][0];
        $this->taskIds[] = $taskId;

        // Round two: the requester replies to the ack - a follow-up, no new ticket.
        $reply = $this->adapter('<e2e-confirm-64@example.org>');
        $replyReport = $this->report();
        \tb_connector_process_message(TestServer::pdo(), $account, $reply, \MessengerMessage::fromArray([
            'sender' => 'requester@outsider.example',
            'subject' => 'Re: [#' . $taskId . '] E2E followup ticket',
            'body' => 'Replying to the acknowledgement from the deployed tree.',
            'externalId' => '<e2e-reply-64@example.org>',
            'inReplyTo' => '<e2e-ack-64@example.org>',
            'originName' => 'E2E Requester',
        ]), $replyReport);
        $this->assertSame([], $replyReport['errors'], json_encode($replyReport));
        $this->assertSame(1, $replyReport['followups'], 'the reply matched through the ledger');
        $this->assertSame([], $replyReport['tickets'], 'no second ticket');

        $comment = TestServer::pdo()->query('SELECT body, from_requester FROM comments WHERE task_id = ' . $taskId)->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($comment, 'the reply landed on the ticket the real application serves');
        $this->assertSame(1, (int)$comment['from_requester'], 'flagged from_requester');
        $this->assertSame('Replying to the acknowledgement from the deployed tree.', (string)$comment['body']);

        $ledger = TestServer::pdo()->query('SELECT external_id FROM messenger_outbound WHERE task_id = ' . $taskId)->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(2, $ledger, 'the ack and the confirmation both ride the ledger');
        $this->assertSame('<e2e-confirm-64@example.org>', (string)$ledger[1]['external_id'], 'the confirmation id joined for future matching');
        $this->assertCount(1, $reply->sent, 'exactly one confirmation');
        $this->assertSame('Added to #' . $taskId, $reply->sent[0]['body']);
    }
}
