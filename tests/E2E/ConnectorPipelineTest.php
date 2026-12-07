<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #24: the inbound intake pipeline, exercised from the DEPLOYED
 * application tree (the connector E2E pattern). The unit side pins the
 * walk in depth against a fake adapter over SQLite; this side pins what
 * the deployment itself ships:
 *
 * - the temp deployment carries src/connector_pipeline.php next to the
 *   abstraction, the adapters and the #63 guards it requires at its own
 *   boot, and the deployed copy loads clean on top of the running app,
 * - the deployed updater allowlist names the pipeline file (the #60 rule:
 *   every new connector file joins TASK_BOARD_UPDATE_FILES with its
 *   ticket - an update that skips it ships a board whose poll controller
 *   (#69) cannot load),
 * - the deployed MessengerMessage carries the #24 requester name,
 * - a full intake walk against the deployed database produces a ticket
 *   the real application serves on its task page.
 */
final class ConnectorPipelineTest extends E2eTestCase
{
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
        if (!function_exists('tb_connector_process_account')) {
            require_once $root . '/src/connector_pipeline.php';
        }
    }

    /** The scripted transport the walk consumes. */
    private function adapter(array $messages, string $outboundId = '<e2e-ack@example.org>'): object
    {
        return new class($messages, $outboundId) implements \MessengerInterface {
            /** @var list<array{recipient: string, subject: string, body: string}> */
            public array $sent = [];
            public function __construct(private array $messages, private string $outboundId)
            {
            }
            public function connect(): bool { return true; }
            public function receive(): array { return $this->messages; }
            public function send(string $recipient, string $subject, string $body, array $attachments = []): bool
            {
                $this->sent[] = ['recipient' => $recipient, 'subject' => $subject, 'body' => $body];
                return true;
            }
            public function lastOutboundId(): string { return $this->outboundId; }
        };
    }

    /** The routing fixture straight through the deployed database. */
    private function seedRouting(): array
    {
        $pdo = TestServer::pdo();
        // Non-colliding ids: the real install flow (adminSession above) has
        // already seeded the board's first-run department and statuses.
        $pdo->exec("INSERT INTO departments(id, name, created_at, updated_at) VALUES(89, 'Connector E2E', 0, 0)");
        $pdo->exec("INSERT INTO statuses(id, name, sort_order, is_done, is_default_start) VALUES(90, 'E2E START', 1, 0, 1)");
        $pdo->exec("INSERT INTO workflows(id, name, dept_scope, department_id, created_at, updated_at) VALUES(90, 'E2E flow', 89, 89, 0, 0)");
        $pdo->exec("INSERT INTO workflow_statuses(workflow_id, status_id, sort_order) VALUES(90, 90, 1)");
        $pdo->exec("INSERT INTO messenger_accounts(id, name, adapter, enabled, credentials, department_id, workflow_id, start_status_id, accept_outsiders, created_at, updated_at)
            VALUES(90, 'e2e@example.com', 'email', 1, '{}', 1, 90, 90, 1, 0, 0)");
        return $pdo->query('SELECT * FROM messenger_accounts WHERE id = 90')->fetch(\PDO::FETCH_ASSOC);
    }

    public function test_the_deployment_carries_the_pipeline_and_its_allowlist_entry(): void
    {
        $root = TestServer::docRoot();
        $this->assertFileExists($root . '/src/connector_pipeline.php', 'the pipeline ships in the deployment');
        $allowlistSource = (string)file_get_contents($root . '/updater.php');
        $this->assertStringContainsString("'src/connector_pipeline.php'", $allowlistSource, 'the #60 rule: the pipeline joins the updater allowlist with its ticket');
        self::requireDeployedPipeline();
        $this->assertTrue(function_exists('tb_connector_process_account'), 'the deployed copy loads clean on top of the running app');
    }

    public function test_the_deployed_message_carries_the_requester_name(): void
    {
        self::requireDeployedPipeline();
        $message = \MessengerMessage::fromArray(['sender' => 'jane@example.org', 'originName' => 'Jane Doe']);
        $this->assertSame('Jane Doe', $message->originName(), 'the #24 requester name rides the deployed value object');
        $round = \MessengerMessage::fromArray($message->toArray());
        $this->assertSame('Jane Doe', $round->originName(), 'and survives the round trip');
    }

    public function test_a_full_intake_walk_produces_a_ticket_the_board_serves(): void
    {
        self::requireDeployedPipeline();
        $admin = $this->adminSession();
        // The deployment's config.php carries no connector keys (the harness
        // writes the minimal set) - a configured deployment does; the
        // installed admin (user 1) acts as the connector user here.
        $GLOBALS['TB_CONFIG']['connector_user_id'] = 1;
        $GLOBALS['TB_CONFIG']['max_upload_bytes'] = 5 * 1024 * 1024;
        $account = $this->seedRouting();

        $message = \MessengerMessage::fromArray([
            'sender' => 'requester@outsider.example',
            'subject' => 'E2E inbound ticket',
            'body' => 'Opened from the deployed tree.',
            'externalId' => '<e2e-msg@example.org>',
            'originName' => 'E2E Requester',
        ]);
        $fake = $this->adapter([$message]);
        $report = \tb_connector_process_account(TestServer::pdo(), $account, $fake);

        $this->assertSame([], $report['errors'], json_encode($report));
        $this->assertCount(1, $report['tickets'], 'the walk opened the ticket');
        $taskId = $report['tickets'][0];

        $row = TestServer::pdo()->query('SELECT * FROM tasks WHERE id = ' . $taskId)->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('requester@outsider.example', $row['origin_recipient'], 'the folded sender rides the origin');
        $this->assertSame('90', (string)$row['status_id'], 'the account start status');
        $seen = TestServer::pdo()->query("SELECT task_id FROM messenger_seen WHERE external_id = '<e2e-msg@example.org>'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame((string)$taskId, (string)$seen['task_id'], 'the seen row carries the ticket');
        $ledger = TestServer::pdo()->query('SELECT external_id FROM messenger_outbound WHERE task_id = ' . $taskId)->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('<e2e-ack@example.org>', (string)$ledger['external_id'], 'the ack id rides the ledger');
        $this->assertCount(1, $fake->sent);
        $this->assertSame('Re: [#' . $taskId . '] E2E inbound ticket', $fake->sent[0]['subject']);

        // The real application serves the connector ticket like any other.
        $page = $admin->taskPage($taskId);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('E2E inbound ticket'), 'the ticket renders on the board');
    }
}
