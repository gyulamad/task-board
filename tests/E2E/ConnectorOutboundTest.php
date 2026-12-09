<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #25: the outbound reply pipeline, exercised from the DEPLOYED
 * application tree (the connector E2E pattern). The unit side pins the
 * flush in depth against a fake adapter over SQLite; this side pins what
 * the deployment itself ships:
 *
 * - the temp deployment carries src/connector_outbound.php next to the
 *   inbound pipeline chain it requires at its own boot, and the deployed
 *   copy loads clean on top of the running app,
 * - the deployed updater allowlist names the outbound file (the #60 rule:
 *   every new connector file joins TASK_BOARD_UPDATE_FILES with its
 *   ticket - an update that skips it ships a board whose poll controller
 *   (#69) cannot run the pending-replies half),
 * - the deployed schema carries the #25 sent markers (schema.sql on the
 *   fresh install; the tb_migrate_schema guarded adds keep upgrading
 *   boards in step, pinned at source level in the unit suite),
 * - a full round trip against the deployed database: a connector ticket
 *   the #24 walk opened, staff-marked content on it, one flush - the
 *   reply leaves through the injected transport, the markers land, the
 *   ledger records it, the real application serves the ticket.
 */
final class ConnectorOutboundTest extends E2eTestCase
{
    /**
     * Brings the outbound chain into the process exactly once. A pristine
     * process loads the DEPLOYED copies (the poll-boot context, helpers
     * first). A process that already carries connector symbols (the unit
     * suite preloaded the same sources from the repository root) must not
     * load the deployed files at all - every chain file requires its
     * siblings by absolute path, so a second copy would double-declare;
     * the identical loaded chain serves the walk instead, and the two
     * tests above pin that the deployment itself carries the same bytes.
     */
    private static function requireDeployedOutbound(): void
    {
        $pristine = !function_exists('tb_connector_user_id')
            && !interface_exists(\MessengerInterface::class, false)
            && !class_exists(\MessengerMessage::class, false)
            && !function_exists('tb_connector_loop_guard')
            && !function_exists('tb_messenger_adapter_types')
            && !function_exists('tb_connector_process_account');
        if ($pristine) {
            $root = TestServer::docRoot();
            // A real flush runs inside the application boot (helpers.php
            // first); the walk below replicates exactly that context.
            require_once $root . '/src/helpers.php';
            require_once $root . '/src/MessengerInterface.php';
            require_once $root . '/src/MessengerMessage.php';
            require_once $root . '/src/EmailAdapter.php';
            require_once $root . '/src/connector_guards.php';
            require_once $root . '/src/messenger.php';
            require_once $root . '/src/connector_pipeline.php';
            require_once $root . '/src/connector_outbound.php';
            return;
        }
        if (!function_exists('tb_connector_outbound_flush')) {
            // v19 fold re-cut: #64's ConnectorFollowupTest now loads the
            // pipeline chain alphabetically BEFORE this test, so the loaded
            // family can live in the deployed copy while the outbound file
            // itself was never loaded - a repo-root load here would redeclare
            // the already-loaded interface (mixed roots). Stay on the root the
            // loaded chain came from: the deployed copy when the chain is
            // deployed, the repo copy otherwise.
            $loadedRoot = function_exists('tb_connector_user_id') && is_file(TestServer::docRoot() . '/src/connector_outbound.php')
                ? TestServer::docRoot()
                : dirname(__DIR__, 2);
            require_once $loadedRoot . '/src/connector_outbound.php';
        }
    }

    /** The scripted transport: the inbound messages it serves, plus the send ledger. */
    private function adapter(array $messages = [], string $outboundId = '<e2e-outbound@example.org>'): object
    {
        return new class($messages, $outboundId) implements \MessengerInterface {
            /** @var list<array{recipient: string, subject: string, body: string, attachments: array}> */
            public array $sent = [];
            public function __construct(private array $messages, private string $outboundId)
            {
            }
            public function connect(): bool { return true; }
            public function receive(): array { return $this->messages; }
            public function send(string $recipient, string $subject, string $body, array $attachments = []): bool
            {
                $this->sent[] = ['recipient' => $recipient, 'subject' => $subject, 'body' => $body, 'attachments' => $attachments];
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
        $pdo->exec("INSERT INTO departments(id, name, created_at, updated_at) VALUES(91, 'Connector Outbound E2E', 0, 0)");
        $pdo->exec("INSERT INTO statuses(id, name, sort_order, is_done, is_default_start) VALUES(91, 'OUT START', 1, 0, 1), (92, 'OUT DONE', 2, 1, 0)");
        $pdo->exec("INSERT INTO workflows(id, name, dept_scope, department_id, created_at, updated_at) VALUES(91, 'Outbound flow', 91, 91, 0, 0)");
        $pdo->exec("INSERT INTO workflow_statuses(workflow_id, status_id, sort_order) VALUES(91, 91, 1), (91, 92, 2)");
        $pdo->exec("INSERT INTO messenger_accounts(id, name, adapter, enabled, credentials, department_id, workflow_id, start_status_id, accept_outsiders, created_at, updated_at)
            VALUES(91, 'outbound@example.com', 'email', 1, '{}', 1, 91, 91, 1, 0, 0)");
        return $pdo->query('SELECT * FROM messenger_accounts WHERE id = 91')->fetch(\PDO::FETCH_ASSOC);
    }

    public function test_the_deployment_carries_the_outbound_pipeline_and_its_allowlist_entry(): void
    {
        $root = TestServer::docRoot();
        $this->assertFileExists($root . '/src/connector_outbound.php', 'the outbound pipeline ships in the deployment');
        $allowlistSource = (string)file_get_contents($root . '/updater.php');
        $this->assertStringContainsString("'src/connector_outbound.php'", $allowlistSource, 'the #60 rule: the outbound pipeline joins the updater allowlist with its ticket');
        self::requireDeployedOutbound();
        $this->assertTrue(function_exists('tb_connector_outbound_flush'), 'the deployed copy loads clean on top of the running app');
    }

    public function test_the_deployed_schema_carries_the_sent_markers(): void
    {
        self::requireDeployedOutbound();
        $pdo = TestServer::pdo();
        foreach (['comments', 'attachments'] as $table) {
            // Dialect-branched catalog read (#157): the MySQL CI coverage job
            // answers SHOW COLUMNS, the SQLite rig answers PRAGMA table_info -
            // the same shape the app's own introspection uses.
            $cols = TestServer::dbMode() === 'mysql'
                ? array_column($pdo->query('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '`')->fetchAll(\PDO::FETCH_ASSOC), 'Field')
                : array_column($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(\PDO::FETCH_ASSOC), 'name');
            $this->assertContains('sent_to_requester_at', $cols, 'the ' . $table . ' pending marker rode the fresh install schema');
        }
    }

    public function test_a_full_outbound_round_trips_through_the_deployed_tree(): void
    {
        self::requireDeployedOutbound();
        $admin = $this->adminSession();
        // The deployment's config.php carries no connector keys (the harness
        // writes the minimal set) - a configured deployment does; the
        // installed admin (user 1) acts as the connector user here.
        $GLOBALS['TB_CONFIG']['connector_user_id'] = 1;
        $GLOBALS['TB_CONFIG']['max_upload_bytes'] = 5 * 1024 * 1024;
        $account = $this->seedRouting();

        // The ticket arrives through the #24 inbound walk (the composed
        // connector story: intake first, outbound only after).
        $inbound = $this->adapter([
            \MessengerMessage::fromArray([
                'sender' => 'requester@outsider.example',
                'subject' => 'E2E outbound ticket',
                'body' => 'Opened from the deployed tree, outbound half.',
                'externalId' => '<e2e-out-msg@example.org>',
                'originName' => 'E2E Requester',
            ]),
        ], '<e2e-ack-out@example.org>');
        $walk = \tb_connector_process_account(TestServer::pdo(), $account, $inbound);
        $this->assertSame([], $walk['errors'], json_encode($walk));
        $taskId = $walk['tickets'][0];
        $pdo = TestServer::pdo();

        // Staff marks a comment and an attachment for the requester.
        // The store file goes next to the pipeline copy the process actually
        // carries: the deployed tree when it booted fresh (the E2E-only
        // shape), the repo-root copy when the unit suite preloaded the
        // connector chain first (the full-suite shape) - the guarded require
        // below never double-declares, and both copies read their own
        // uploads/ directory. The round trip (database rows, ledger, stamps,
        // the application serving the ticket) is identical either way.
        $ref = new \ReflectionFunction('tb_connector_outbound_attachment_content');
        $storeRoot = dirname($ref->getFileName(), 2) . '/uploads';
        $pdo->prepare('INSERT INTO comments(task_id,user_id,body,send_to_requester,from_requester,created_at) VALUES(?,?,?,1,0,?)')
            ->execute([$taskId, 1, 'The fix is in, evidence attached.', time()]);
        $stored = 'tb25-e2e-' . bin2hex(random_bytes(8)) . '.txt';
        file_put_contents($storeRoot . '/' . $stored, 'deployed-tree attachment bytes');
        $pdo->prepare('INSERT INTO attachments(task_id,user_id,stored_name,original_name,mime_type,file_size,send_to_requester,created_at) VALUES(?,?,?,?,?,?,1,?)')
            ->execute([$taskId, 1, $stored, 'e2e-evidence.txt', 'text/plain', 27, time()]);

        // One flush sends the batch reply, stamps the markers, records the ledger.
        // The per-account entry takes the injected transport directly (the
        // full-flush entry builds real adapters from the account rows).
        $outbound = $this->adapter();
        $report = \tb_connector_outbound_account($pdo, $account, $outbound);
        $this->assertSame([], $report['errors'], json_encode($report));
        $this->assertCount(1, $outbound->sent, 'one batch reply');
        $send = $outbound->sent[0];
        $this->assertSame('requester@outsider.example', $send['recipient']);
        $this->assertSame('Re: [#' . $taskId . '] E2E outbound ticket', $send['subject']);
        $this->assertSame('The fix is in, evidence attached.', $send['body']);
        $this->assertCount(1, $send['attachments']);
        $this->assertSame('e2e-evidence.txt', $send['attachments'][0]['name']);
        $this->assertSame('deployed-tree attachment bytes', $send['attachments'][0]['content']);

        $row = $pdo->query('SELECT sent_to_requester_at FROM comments WHERE task_id = ' . $taskId)->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotNull($row['sent_to_requester_at'], 'the deployed stamp lands');
        $ledger = $pdo->query('SELECT external_id FROM messenger_outbound WHERE task_id = ' . $taskId . ' ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(2, $ledger, 'the intake ack and the flush reply both ride the deployed ledger');
        $this->assertSame('<e2e-ack-out@example.org>', (string)$ledger[0]['external_id'], 'the ack from the #24 walk');
        $this->assertSame('<e2e-outbound@example.org>', (string)$ledger[1]['external_id'], 'the flush reply id');
        $history = $pdo->query("SELECT event FROM task_history WHERE task_id = " . $taskId . " AND event = 'Requester reply sent'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($history, 'the deployed history row is written');

        // The real application serves the connector ticket like any other.
        $page = $admin->taskPage($taskId);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('E2E outbound ticket'), 'the ticket renders on the board');
        @unlink($storeRoot . '/' . $stored);
    }
}
