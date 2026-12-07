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
 * Task #24: the inbound intake pipeline (spec v4 section 13 item 8 =
 * section 7) on injected transports - a fake adapter over a real SQLite
 * harness, the pattern the connector tests ride:
 *
 * - classification (section 7 step 4): mapped + "/"-first-line -> command,
 *   plain mapped and outsiders on an accept_outsiders account -> intake,
 *   everything else -> ignored (the commands-only admin bot ignores its
 *   mapped admin's plain chatter exactly like unknown senders),
 * - dedupe: a redelivered external id never opens a second ticket, the
 *   seen row and the ticket share one transaction, a failed message
 *   (refused intake) stays unseen for the next-poll retry,
 * - intake resolution: title fallbacks, the routing chain, the creator
 *   (mapped user, else the configured connector user), the origin triple,
 *   the account's default ticket type as the managed token,
 * - the acknowledgement: "Received as #N" back to the sender, the
 *   adapter's outbound id recorded in messenger_outbound; a failed send
 *   leaves the ledger empty and the ticket already dedupe-safe,
 * - the guards' wiring: automatic mail drops with no ticket and no
 *   reply, the per-sender rate limit counts through #59's origin columns,
 *   the attachments ride the board's own MIME/size rules.
 */
final class ConnectorPipelineTest extends TestCase
{
    private PDO $pdo;
    private string $dbFile;
    /** The routing ids resolved by name (the #52 installer seed owns the low ids). */
    private int $dept;
    private int $wf;
    /** @var string[] uploads/ files the test stored - removed on tear down */
    private array $storedFiles = [];

    protected function setUp(): void
    {
        $this->dbFile = sys_get_temp_dir() . '/tb24-' . getmypid() . '-' . mt_rand() . '.sqlite';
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
        foreach ($this->storedFiles as $file) {
            if (is_file($file)) @unlink($file);
        }
        unset($GLOBALS['TB_CONFIG']['connector_user_id'], $GLOBALS['TB_CONFIG']['max_upload_bytes']);
        $this->pdo = new PDO('sqlite::memory:');
        if (is_file($this->dbFile)) @unlink($this->dbFile);
        parent::tearDown();
    }

    /** The one fixture: a routed intake account, a mapped sender, a connector user.
     * The #52/#44 fold re-cuts: the installer seed owns departments.id=1 and
     * workflows.id=1, and the ticket type catalog is department-scoped -
     * every link resolves by name, never by a hardcoded id. */
    private function seed(): void
    {
        $this->pdo->exec("INSERT INTO users(id, username, password_hash, display_name, role, created_at) VALUES
            (2, 'jane', 'x', 'Jane Doe', 'user', 0),
            (3, 'connector', 'x', 'Connector', 'user', 0)");
        $this->pdo->exec("INSERT INTO departments(name,created_at,updated_at) VALUES('Development',0,0)");
        $this->dept = (int)$this->pdo->query("SELECT id FROM departments WHERE name='Development'")->fetchColumn();
        $this->pdo->exec("INSERT INTO statuses(id, name, sort_order, is_done, is_default_start) VALUES(10, 'TODO', 1, 0, 1), (20, 'DONE', 2, 1, 0)");
        $this->pdo->exec("INSERT INTO workflows(name, dept_scope, department_id, created_at, updated_at) VALUES('Bug flow', 1, $this->dept, 0, 0)");
        $this->wf = (int)$this->pdo->query("SELECT id FROM workflows WHERE name='Bug flow'")->fetchColumn();
        $this->pdo->prepare('INSERT INTO workflow_statuses(workflow_id, status_id, sort_order) VALUES(?, 10, 1), (?, 20, 2)')->execute([$this->wf, $this->wf]);
        $this->pdo->exec("INSERT INTO ticket_types(id, department_id, dept_scope, name, sort_order, created_at) VALUES(7, $this->dept, $this->dept, 'Bug', 1, 0)");
        $this->pdo->exec("INSERT INTO messenger_accounts(id, name, adapter, enabled, credentials, department_id, workflow_id, start_status_id, accept_outsiders, default_ticket_type_id, notify_sender_id, created_at, updated_at)
            VALUES(5, 'bugs@example.com', 'email', 1, '{}', $this->dept, $this->wf, 10, 1, 7, NULL, 0, 0)");
        $this->pdo->exec("INSERT INTO messenger_senders(account_id, address, user_id, created_at) VALUES(5, 'jane@example.org', 2, 0)");
    }

    private function account(): array
    {
        $row = $this->pdo->query('SELECT * FROM messenger_accounts WHERE id = 5')->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row, 'the fixture account exists');
        return $row;
    }

    private function message(array $overrides = []): \MessengerMessage
    {
        return \MessengerMessage::fromArray(array_merge([
            'sender' => 'jane@example.org',
            'subject' => 'The login page 500s',
            'body' => 'Steps: open the page, watch it burn.',
            'attachments' => [],
            'externalId' => '<msg-1@example.org>',
            'originName' => 'Jane Doe',
        ], $overrides));
    }

    /** The scripted transport: the messages it serves, the send verdict, the outbound id it claims. */
    private function adapter(array $messages, bool $sendResult = true, string $outboundId = '<bot-reply@example.org>'): object
    {
        return new class($messages, $sendResult, $outboundId) implements \MessengerInterface {
            /** @var list<array{recipient: string, subject: string, body: string, attachments: array}> */
            public array $sent = [];
            public function __construct(private array $messages, private bool $sendResult, private string $outboundId)
            {
            }
            public function connect(): bool { return true; }
            public function receive(): array { return $this->messages; }
            public function send(string $recipient, string $subject, string $body, array $attachments = []): bool
            {
                $this->sent[] = ['recipient' => $recipient, 'subject' => $subject, 'body' => $body, 'attachments' => $attachments];
                return $this->sendResult;
            }
            public function lastOutboundId(): string { return $this->outboundId; }
        };
    }

    private function walk(\MessengerMessage $message, ?object $adapter = null, ?array $account = null): array
    {
        return tb_connector_process_account($this->pdo, $account ?? $this->account(), $adapter ?? $this->adapter([$message]));
    }

    private function taskRow(int $id): array
    {
        $row = $this->pdo->query('SELECT * FROM tasks WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row, 'the ticket exists');
        return $row;
    }

    private function rememberStoredFiles(): void
    {
        foreach ($this->pdo->query('SELECT stored_name FROM attachments') as $row) {
            $path = dirname(__DIR__, 2) . '/uploads/' . $row['stored_name'];
            if (is_file($path)) $this->storedFiles[] = $path;
        }
    }

    // --- classification ---------------------------------------------------

    public function test_the_classification_routes_each_sender_shape(): void
    {
        $mapped = ['address' => 'jane@example.org', 'user_id' => 2];
        // Mapped + a "/" first line: the command branch (the handler lands with #67).
        $this->assertSame('command', tb_connector_classify(true, $mapped, "/status 12\nrest")['kind']);
        $this->assertSame('command', tb_connector_classify(false, $mapped, '/help')['kind']);
        // A mapped plain message is intake ON an intake account, ignored on a
        // commands-only bot (section 7 step 4's literal order).
        $this->assertSame('intake', tb_connector_classify(true, $mapped, 'plain text')['kind']);
        $this->assertSame('ignore', tb_connector_classify(false, $mapped, 'plain text')['kind']);
        // Outsiders: intake when the account accepts them, ignored otherwise.
        $this->assertSame('intake', tb_connector_classify(true, null, 'hello')['kind']);
        $this->assertSame('ignore', tb_connector_classify(false, null, 'hello')['kind']);
        // The "/" must start the FIRST line - a slash deep in the body is text.
        $this->assertSame('intake', tb_connector_classify(true, $mapped, "hello\n/list")['kind']);
        // The command user rides the verdict: the handler acts as that user.
        $this->assertSame(2, tb_connector_classify(true, $mapped, '/list')['user']['user_id']);
        // The intake creator: the mapped user when mapped, null (connector user) when not.
        $this->assertSame(2, tb_connector_classify(true, $mapped, 'hello')['user']['user_id']);
        $this->assertNull(tb_connector_classify(true, null, 'hello')['user']);
    }

    // --- the intake ticket --------------------------------------------------

    public function test_the_intake_creates_the_ticket_with_origin_type_and_ledger(): void
    {
        $fake = $this->adapter([$this->message()]);
        $report = $this->walk($this->message(), $fake);

        $this->assertSame([], $report['errors'], json_encode($report));
        $this->assertCount(1, $report['tickets']);
        $taskId = $report['tickets'][0];

        $task = $this->taskRow($taskId);
        $this->assertSame('The login page 500s', $task['title']);
        $this->assertSame('Steps: open the page, watch it burn.', $task['description']);
        $this->assertSame('10', (string)$task['status_id'], 'the account start status');
        $this->assertSame((string)$this->wf, (string)$task['workflow_id'], 'the account workflow');
        $this->assertSame('2', (string)$task['created_by'], 'the mapped sender creates as their board user');
        $this->assertSame('5', (string)$task['origin_account_id'], 'the origin account');
        $this->assertSame('jane@example.org', $task['origin_recipient'], 'the folded sender address (the #64 matcher key)');
        $this->assertSame('Jane Doe', $task['origin_name'], 'the requester display name');
        $this->assertSame('tt7', $task['ticket_type'], "the account's default ticket type as the managed token");

        // The seen row and the outbound ledger.
        $seen = $this->pdo->query("SELECT * FROM messenger_seen WHERE account_id = 5 AND external_id = '<msg-1@example.org>'")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($seen, 'the message is marked seen');
        $this->assertSame((string)$taskId, (string)$seen['task_id'], 'the seen row names the ticket it produced');
        $outbound = $this->pdo->query('SELECT * FROM messenger_outbound WHERE task_id = ' . $taskId)->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $outbound, 'the acknowledgement rides the ledger');
        $this->assertSame('<bot-reply@example.org>', $outbound[0]['external_id']);

        // The acknowledgement itself: back to the sender, subject carries the
        // [#N] token every outbound subject includes (section 8).
        $this->assertCount(1, $fake->sent);
        $this->assertSame('jane@example.org', $fake->sent[0]['recipient']);
        $this->assertSame('Re: [#' . $taskId . '] The login page 500s', $fake->sent[0]['subject']);
        $this->assertSame('Received as #' . $taskId, $fake->sent[0]['body']);

        // The ticket's first audit line names the connector path.
        $history = $this->pdo->query("SELECT * FROM task_history WHERE task_id = $taskId AND event = 'Task created'")->fetch(PDO::FETCH_ASSOC);
        $this->assertStringContainsString('via bugs@example.com', (string)$history['details']);
        $this->rememberStoredFiles();
    }

    public function test_an_outsider_ticket_is_created_as_the_connector_user(): void
    {
        $report = $this->walk($this->message(['sender' => 'bob@outsider.example', 'externalId' => '<msg-2@example.org>', 'originName' => 'Bob']));
        $this->assertSame([], $report['errors'], json_encode($report));
        $task = $this->taskRow($report['tickets'][0]);
        $this->assertSame('3', (string)$task['created_by'], 'the configured connector user');
        $this->assertSame('bob@outsider.example', $task['origin_recipient']);
        $this->rememberStoredFiles();
    }

    public function test_a_missing_connector_user_leaves_the_message_unseen_for_retry(): void
    {
        $GLOBALS['TB_CONFIG']['connector_user_id'] = 0;
        $report = $this->walk($this->message(['sender' => 'bob@outsider.example', 'externalId' => '<msg-3@example.org>']));
        $this->assertSame([], $report['tickets'], 'no ticket without a creator');
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM messenger_seen WHERE external_id = '<msg-3@example.org>'")->fetchColumn(), 'the message stays unseen - the retry path');
        $this->assertNotSame('', $report['errors'][0] ?? '', 'the refusal is reported');
        $GLOBALS['TB_CONFIG']['connector_user_id'] = 3;
    }

    public function test_the_title_falls_back_through_the_documented_chain(): void
    {
        $this->assertSame('Subject wins', tb_connector_intake_title($this->message(['subject' => 'Subject wins'])));
        $this->assertSame('First body line', tb_connector_intake_title($this->message(['subject' => '   ', 'body' => "\n First body line \nrest"])));
        $this->assertSame('Message from jane@example.org', tb_connector_intake_title($this->message(['subject' => '', 'body' => '   '])));
        $long = tb_connector_intake_title($this->message(['subject' => str_repeat('x', 300)]));
        $this->assertSame(200, mb_strlen($long), 'the title caps at the task column length');
    }

    // --- dedupe and retry safety -------------------------------------------

    public function test_a_redelivered_external_id_never_opens_a_second_ticket(): void
    {
        $message = $this->message();
        $report = $this->walk($message, $this->adapter([$message, $message]));
        $this->assertCount(1, $report['tickets'], 'one poll, one ticket');
        $this->assertSame(1, $report['skipped'], 'the redelivery is skipped');
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM messenger_outbound')->fetchColumn(), 'and no double acknowledgement');
        $this->rememberStoredFiles();
    }

    public function test_a_broken_routing_chain_refuses_the_intake_without_marking(): void
    {
        $this->pdo->exec('UPDATE messenger_accounts SET start_status_id = NULL WHERE id = 5');
        $report = $this->walk($this->message());
        $this->assertSame([], $report['tickets']);
        $this->assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM messenger_seen')->fetchColumn(), 'the message stays unseen - retried once the chain is repaired');
        $this->assertStringContainsString('chain is incomplete', $report['errors'][0]);
    }

    public function test_a_failed_acknowledgement_never_reaches_the_ledger(): void
    {
        $report = $this->walk($this->message(), $this->adapter([$this->message()], sendResult: false));
        $this->assertCount(1, $report['tickets'], 'the ticket stands');
        $this->assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM messenger_outbound')->fetchColumn(), 'the failed send records nothing');
        $this->assertStringContainsString('acknowledgement send failed', $report['errors'][0]);
        $seen = $this->pdo->query("SELECT task_id FROM messenger_seen WHERE external_id = '<msg-1@example.org>'")->fetchColumn();
        $this->assertNotFalse($seen, 'the message is seen - a poll retry cannot duplicate the ticket');
        $this->rememberStoredFiles();
    }

    // --- the guards ---------------------------------------------------------

    public function test_automatic_mail_drops_without_a_ticket_or_a_reply(): void
    {
        $fake = $this->adapter([$this->message(['autoReplyMarkers' => ['Auto-Submitted' => 'auto-generated']])]);
        $report = $this->walk($this->message(['autoReplyMarkers' => ['Auto-Submitted' => 'auto-generated']]), $fake);
        $this->assertSame([], $report['tickets']);
        $this->assertSame([], $fake->sent, 'no reply to automatic mail');
        $this->assertSame(1, $report['dropped']);
        $seen = $this->pdo->query("SELECT * FROM messenger_seen WHERE external_id = '<msg-1@example.org>'")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($seen, 'the drop is decided - a redelivery cannot re-open it');
        $this->assertSame('', (string)$seen['task_id'], 'and it produced no ticket');
    }

    public function test_the_rate_limit_counts_the_tickets_the_sender_caused(): void
    {
        // Five tickets the sender already caused inside the window (the
        // guard's default limit) - wired through the origin columns.
        for ($i = 1; $i <= 5; $i++) {
            $this->pdo->exec("INSERT INTO tasks(title, status_id, workflow_id, origin_account_id, origin_recipient, created_by, created_at, updated_at)
                VALUES('older $i', 10, $this->wf, 5, 'jane@example.org', 2, " . time() . ', 0)');
        }
        $report = $this->walk($this->message());
        $this->assertSame([], $report['tickets'], 'the sixth ticket in the hour drops');
        $this->assertSame(1, $report['dropped']);
        $this->assertStringContainsString('rate limit dropped', $report['notes'][0]);
        // The drop is decided: the redelivery cannot re-open it, and a
        // different sender on the same account is untouched by jane's count.
        $this->assertSame(1, (int)$this->pdo->query("SELECT COUNT(*) FROM messenger_seen WHERE external_id = '<msg-1@example.org>'")->fetchColumn());
        $report2 = $this->walk($this->message(['sender' => 'bob@outsider.example', 'externalId' => '<msg-9@example.org>']));
        $this->assertCount(1, $report2['tickets'], 'the limit is per sender');
        $this->rememberStoredFiles();
    }

    public function test_attachments_ride_the_board_upload_rules(): void
    {
        $message = $this->message(['attachments' => [
            ['name' => 'trace.txt', 'content' => 'plain bytes', 'content_type' => 'text/plain'],
            ['name' => 'payload.bin', 'content' => "\x00\x01binary-not-on-the-allowlist", 'content_type' => 'application/octet-stream'],
            ['name' => 'huge.txt', 'content' => str_repeat('x', 6 * 1024 * 1024), 'content_type' => 'text/plain'],
            ['name' => 'second.txt', 'content' => 'also fine', 'content_type' => 'text/plain'],
        ]]);
        $report = $this->walk($message, $this->adapter([$message]));
        $this->assertSame([], $report['errors'], json_encode($report));
        $taskId = $report['tickets'][0];

        $rows = $this->pdo->query('SELECT original_name, mime_type, file_size FROM attachments WHERE task_id = ' . $taskId)->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(2, $rows, 'only the allowlisted, size-passing attachments store');
        $this->assertSame('trace.txt', $rows[0]['original_name']);
        $this->assertSame('text/plain', $rows[0]['mime_type']);
        $this->assertSame('second.txt', $rows[1]['original_name']);
        foreach ($rows as $row) {
            $stored = $this->pdo->query("SELECT stored_name FROM attachments WHERE original_name = '" . $row['original_name'] . "'")->fetchColumn();
            $this->assertFileExists(dirname(__DIR__, 2) . '/uploads/' . $stored, 'the bytes are on disk under the stored name');
        }
        $this->rememberStoredFiles();

        $dropped = $this->pdo->query("SELECT details FROM task_history WHERE task_id = $taskId AND event = 'Connector attachments dropped'")->fetchColumn();
        $this->assertStringContainsString('payload.bin', (string)$dropped, 'the refused names join the ticket note');
        $this->assertStringContainsString('huge.txt', (string)$dropped, 'the oversize file joins it too');
        $this->assertStringContainsString('dropped attachments', implode(' ', $report['notes']), 'the walk reports the drops');
    }

    // --- the walk and the factory ------------------------------------------

    public function test_a_connect_failure_reports_and_polls_nothing(): void
    {
        $failing = new class() implements \MessengerInterface {
            public function connect(): bool { return false; }
            public function receive(): array { throw new RuntimeException('must not receive'); }
            public function send(string $recipient, string $subject, string $body, array $attachments = []): bool { throw new RuntimeException('must not send'); }
            public function lastError(): string { return 'the mailbox is unreachable'; }
        };
        $report = tb_connector_process_account($this->pdo, $this->account(), $failing);
        $this->assertFalse($report['connected']);
        $this->assertStringContainsString('the mailbox is unreachable', $report['error']);
        $this->assertSame(0, $report['received']);
    }

    public function test_an_unknown_adapter_type_answers_the_connect_failure_shape(): void
    {
        $account = $this->account();
        $account['adapter'] = 'smoke-signal';
        $report = tb_connector_poll_account($this->pdo, $account);
        $this->assertFalse($report['connected']);
        $this->assertStringContainsString('unknown adapter type', $report['error']);
    }

    public function test_the_factory_builds_the_registry_types(): void
    {
        $this->assertInstanceOf(\EmailAdapter::class, tb_connector_adapter_for($this->account()));
        $account = $this->account();
        $account['adapter'] = 'telegram';
        $this->assertInstanceOf(\TelegramAdapter::class, tb_connector_adapter_for($account));
        $account['adapter'] = 'smoke-signal';
        $this->assertNull(tb_connector_adapter_for($account));
    }
}
