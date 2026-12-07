<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #66: the admin notification on new outsider tickets, exercised from
 * the DEPLOYED application tree (the connector E2E pattern). The unit side
 * pins the notify step in depth against fake adapters over SQLite; this
 * side pins what the deployment itself ships:
 *
 * - the deployed connector_pipeline.php carries the #66 notify step (the
 *   function loads clean on top of the running app),
 * - the updater allowlist needs NO new entry - #66 ships no new src file,
 *   the pipeline entry the #24 round already carries is the one it edits,
 * - a full walk with both transports injected notifies the admin bot
 *   exactly once with the documented fields, and the ticket the walk
 *   opened is served by the real application (cleaned up on tear down).
 */
final class ConnectorNotifyTest extends E2eTestCase
{
    /** @var list<int> task ids the walk opened - removed on tear down */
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
        if (!function_exists('tb_connector_process_message')) {
            require_once $root . '/src/connector_pipeline.php';
        }
    }

    /** The routing fixture straight through the deployed database. */
    private function seedRouting(): array
    {
        $pdo = TestServer::pdo();
        // Non-colliding ids: the real install flow (the admin session above)
        // has already seeded the board's first-run department and statuses.
        $pdo->exec("INSERT INTO departments(id, name, created_at, updated_at) VALUES(89, 'Connector E2E', 0, 0)");
        $pdo->exec("INSERT INTO statuses(id, name, sort_order, is_done, is_default_start) VALUES(90, 'E2E START', 1, 0, 1)");
        $pdo->exec("INSERT INTO workflows(id, name, dept_scope, department_id, created_at, updated_at) VALUES(90, 'E2E flow', 89, 89, 0, 0)");
        $pdo->exec("INSERT INTO workflow_statuses(workflow_id, status_id, sort_order) VALUES(90, 90, 1)");
        // Both accounts fully routed - the FK-carrying columns stay filled
        // and ride exactly the routing rows seeded above (an unrouted admin
        // bot would need the schema to allow NULLs on department/workflow/
        // start, the deployed install does not).
        // The notify column starts NULL on purpose (AC7, #66): the notify
        // target state is produced by the REAL UI writer below (the account
        // edit save), never by a direct column seed.
        $pdo->exec("INSERT INTO messenger_accounts(id, name, adapter, enabled, credentials, department_id, workflow_id, start_status_id, accept_outsiders, default_ticket_type_id, notify_sender_id, created_at, updated_at)
            VALUES(90, 'e2e-notify@example.com', 'email', 1, '{}', 89, 90, 90, 1, NULL, NULL, 0, 0),
            (91, '@E2EAdminBot', 'telegram', 1, '{}', 89, 90, 90, 0, NULL, NULL, 0, 0)");
        $pdo->exec("INSERT INTO messenger_senders(id, account_id, address, user_id, created_at) VALUES(90, 91, '90210', NULL, 0)");
        return $pdo->query('SELECT * FROM messenger_accounts WHERE id = 90')->fetch(\PDO::FETCH_ASSOC);
    }

    /** The post-save row of the intake account (the UI writer re-cut reads it back). */
    private function seedRoutingRow(): array
    {
        return TestServer::pdo()->query('SELECT * FROM messenger_accounts WHERE id = 90')->fetch(\PDO::FETCH_ASSOC);
    }

    protected function tearDown(): void
    {
        $pdo = TestServer::pdo();
        foreach ($this->taskIds as $taskId) {
            $pdo->exec('DELETE FROM messenger_seen WHERE task_id = ' . (int)$taskId);
            $pdo->exec('DELETE FROM messenger_outbound WHERE task_id = ' . (int)$taskId);
            $pdo->exec('DELETE FROM task_history WHERE task_id = ' . (int)$taskId);
            $pdo->exec('DELETE FROM attachments WHERE task_id = ' . (int)$taskId);
            $pdo->exec('DELETE FROM tasks WHERE id = ' . (int)$taskId);
        }
        $pdo->exec('DELETE FROM messenger_senders WHERE id IN (90)');
        $pdo->exec('DELETE FROM messenger_accounts WHERE id IN (90, 91)');
        $pdo->exec('DELETE FROM workflow_statuses WHERE workflow_id = 90');
        $pdo->exec('DELETE FROM workflows WHERE id = 90');
        $pdo->exec('DELETE FROM statuses WHERE id = 90');
        $pdo->exec('DELETE FROM departments WHERE id = 89');
        parent::tearDown();
    }

    public function test_the_deployment_carries_the_notify_step_and_needs_no_new_allowlist_entry(): void
    {
        $root = TestServer::docRoot();
        $this->assertFileExists($root . '/src/connector_pipeline.php', 'the pipeline ships in the deployment');
        $allowlistSource = (string)file_get_contents($root . '/updater.php');
        $this->assertStringContainsString("'src/connector_pipeline.php'", $allowlistSource, 'the #60 rule: the pipeline entry stays on the allowlist');
        self::requireDeployedPipeline();
        $this->assertTrue(function_exists('tb_connector_notify_new_ticket'), 'the deployed copy carries the #66 notify step and loads clean on the running app');
    }

    public function test_a_deployed_walk_notifies_the_admin_bot_once(): void
    {
        self::requireDeployedPipeline();
        // The connector user rides the real install flow: adminSession()
        // creates user 1, whose id the intake INSERT stores as created_by
        // (fk_task_creator) - an empty users table fails the walk's first
        // transaction, the #24 E2E pattern.
        $admin = $this->adminSession();
        // The deployment's config.php carries no connector keys (the harness
        // writes the minimal set) - a configured deployment does; the
        // installed admin (user 1) acts as the connector user here.
        $GLOBALS['TB_CONFIG']['connector_user_id'] = 1;
        $GLOBALS['TB_CONFIG']['board_url'] = 'https://board.example.test';
        $account = $this->seedRouting();

        // AC7 + AC5 (#66): the notify target state is produced by the REAL
        // UI writer - the account edit save carrying notify_sender_id=90
        // (the senders row the #66 helper joins) - and the stored value is
        // exactly that senders row id.
        $editPost = $admin->post('/?page=messenger_edit', [
            'action' => 'save_messenger_account', // the action-less POST guard refuses to store without it
            'id' => '90', // the seeded account - without it the save is a create and the name-unique rule refuses
            'name' => 'e2e-notify@example.com',
            'adapter' => 'email',
            'enabled' => '1',
            'accept_outsiders' => '1',
            'credentials[imap_host]' => '127.0.0.1',
            'credentials[imap_port]' => '993',
            'credentials[imap_user]' => 'e2e-notify@example.com',
            'credentials[imap_password]' => 'e2e-imap-pass',
            'credentials[smtp_host]' => '127.0.0.1',
            'credentials[smtp_port]' => '587',
            'credentials[smtp_user]' => 'e2e-notify@example.com',
            'credentials[smtp_password]' => 'e2e-smtp-pass',
            'credentials[from_address]' => 'e2e-notify@example.com',
            'department_id' => '89',
            'workflow_id' => '90',
            'start_status_id' => '90',
            'default_ticket_type_id' => '0',
            'notify_sender_id' => '90',
        ]);
        $this->assertSame(302, $editPost->status, 'The account edit save with the notify pick redirects. Body: ' . substr($editPost->body, 0, 400));
        $this->assertSame(90, (int)TestServer::pdo()->query('SELECT notify_sender_id FROM messenger_accounts WHERE id = 90')->fetchColumn(), 'AC5: the UI writer stores the senders row id the #66 helper reads.');
        $account = $this->seedRoutingRow();

        $message = \MessengerMessage::fromArray([
            'sender' => 'requester@outsider.example',
            'subject' => 'E2E notify ticket',
            'body' => 'Opened from the deployed tree.',
            'externalId' => '<e2e-notify@example.org>',
            'originName' => 'E2E Requester',
        ]);
        $intake = new class('<e2e-ack@example.org>') implements \MessengerInterface {
            public array $sent = [];
            public function connect(): bool { return true; }
            public function receive(): array { return []; }
            public function send(string $recipient, string $subject, string $body, array $attachments = []): bool
            {
                $this->sent[] = ['recipient' => $recipient, 'subject' => $subject, 'body' => $body];
                return true;
            }
            public function lastOutboundId(): string { return '<e2e-ack@example.org>'; }
        };
        $notify = new class() implements \MessengerInterface {
            /** @var list<array{recipient: string, subject: string, body: string}> */
            public array $sent = [];
            public function connect(): bool { return true; }
            public function receive(): array { return []; }
            public function send(string $recipient, string $subject, string $body, array $attachments = []): bool
            {
                $this->sent[] = ['recipient' => $recipient, 'subject' => $subject, 'body' => $body];
                return true;
            }
            public function lastOutboundId(): string { return '<e2e-notify@example.org>'; }
        };
        $report = ['account' => (string)$account['name'], 'connected' => true, 'error' => '', 'received' => 1, 'skipped' => 0, 'dropped' => 0, 'ignored' => 0, 'commands' => 0, 'tickets' => [], 'notes' => [], 'errors' => []];
        \tb_connector_process_message(TestServer::pdo(), $account, $intake, $message, $report, $notify);

        $this->assertSame([], $report['errors'], json_encode($report));
        $this->assertCount(1, $report['tickets'], 'the walk opened the ticket');
        $taskId = $report['tickets'][0];
        $this->taskIds[] = $taskId;

        $this->assertCount(1, $notify->sent, 'exactly one admin ping for the deployed outsider ticket');
        $this->assertSame('90210', $notify->sent[0]['recipient'], 'the ping rides the mapped admin chat id');
        $this->assertStringContainsString('New ticket #' . $taskId, $notify->sent[0]['body'], 'the ticket number');
        $this->assertStringContainsString('Account: e2e-notify@example.com', $notify->sent[0]['body'], 'the account name');
        $this->assertStringContainsString('?page=task&id=' . $taskId, $notify->sent[0]['body'], 'the board link');
        $this->assertCount(1, $intake->sent, 'the ack is the intake transport\'s only send');

        $row = TestServer::pdo()->query('SELECT title, status_id FROM tasks WHERE id = ' . $taskId)->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('E2E notify ticket', (string)$row['title'], 'the ticket the real application serves');
        $this->assertSame('90', (string)$row['status_id'], 'the account start status');
    }
}
