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
require_once dirname(__DIR__, 2) . '/src/connector_outbound.php';
require_once dirname(__DIR__, 2) . '/tests/Support/Schema.php';

use TaskBoard\Tests\Support\Schema;

/**
 * Task #25: the outbound reply pipeline (spec v4 section 13 item 11 =
 * section 8) on injected transports - a fake adapter over a real SQLite
 * harness, the connector test pattern:
 *
 * - pending discovery: only still-marked unsent content travels, the
 *   sent_to_requester_at marker (not prose or ledger parsing) decides,
 *   a from_requester import never travels back out even crafted,
 * - reply content: subject "Re: [#N] <title>", the marked texts verbatim
 *   batched oldest first, marked attachments read from the store with
 *   their stored MIME, no unmarked text / author names / board links,
 * - origin detection: a plain ticket (origin_account_id NULL) is never
 *   replied to, an origin-less recipient is skipped with a note,
 * - result notice: ONE generic notice when the ticket reaches a final
 *   (is_done) status, nothing on internal churn, never repeated,
 * - adapter selection: the account row's adapter, disabled and unknown
 *   adapter accounts produce the connected=false report shape,
 * - bookkeeping: the messenger_outbound ledger row and the task history
 *   event ride one transaction after a successful send; a failed send
 *   leaves everything pending for the next flush,
 * - the #25 sent markers ship through the same sources as the #59 flags:
 *   schema.sql for fresh installs, the tb_migrate_schema guarded adds for
 *   upgrading boards - the parity pin holds both together here, the live
 *   SQLite add runs in the E2E suite (ConnectorOutboundTest).
 */
final class ConnectorOutboundTest extends TestCase
{
    private PDO $pdo;
    private string $dbFile;
    /** @var string[] uploads/ files the test stored - removed on tear down */
    private array $storedFiles = [];

    protected function setUp(): void
    {
        $this->dbFile = sys_get_temp_dir() . '/tb25-' . getmypid() . '-' . mt_rand() . '.sqlite';
        Schema::createSqlite($this->dbFile);
        $this->pdo = new PDO('sqlite:' . $this->dbFile);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA foreign_keys=ON');
        $this->seed();
        $GLOBALS['TB_CONFIG']['connector_user_id'] = 3;
    }

    protected function tearDown(): void
    {
        foreach ($this->storedFiles as $file) {
            if (is_file($file)) @unlink($file);
        }
        unset($GLOBALS['TB_CONFIG']['connector_user_id']);
        $this->pdo = new PDO('sqlite::memory:');
        if (is_file($this->dbFile)) @unlink($this->dbFile);
        parent::tearDown();
    }

    /** The fixture: a routed intake account, a connector-originated ticket. */
    private function seed(): void
    {
        $this->pdo->exec("INSERT INTO users(id, username, password_hash, display_name, role, created_at) VALUES
            (2, 'jane', 'x', 'Jane Doe', 'user', 0),
            (3, 'connector', 'x', 'Connector', 'user', 0)");
        // Non-colliding ids: the #52 installer seed owns departments.id=1 /
        // workflows.id=1 in the Schema fixture (the same re-cut the #24 fold
        // documented), so the routing fixture rides the 2x space.
        $this->pdo->exec("INSERT INTO departments(id, name, created_at, updated_at) VALUES(21, 'Development', 0, 0)");
        $this->pdo->exec("INSERT INTO statuses(id, name, sort_order, is_done, is_default_start) VALUES(10, 'TODO', 1, 0, 1), (20, 'DONE', 2, 1, 0)");
        $this->pdo->exec("INSERT INTO workflows(id, name, dept_scope, department_id, created_at, updated_at) VALUES(21, 'Bug flow', 21, 21, 0, 0)");
        $this->pdo->exec("INSERT INTO workflow_statuses(workflow_id, status_id, sort_order) VALUES(21, 10, 1), (21, 20, 2)");
        $this->pdo->exec("INSERT INTO messenger_accounts(id, name, adapter, enabled, credentials, department_id, workflow_id, start_status_id, accept_outsiders, created_at, updated_at)
            VALUES(5, 'bugs@example.com', 'email', 1, '{}', 21, 21, 10, 1, 0, 0)");
        $this->pdo->exec("INSERT INTO tasks(id, title, description, status_id, workflow_id, created_by, origin_account_id, origin_recipient, origin_name, created_at, updated_at)
            VALUES(100, 'The login page 500s', 'Steps.', 10, 21, 3, 5, 'jane@example.org', 'Jane Doe', 0, 0)");
    }

    private function account(): array
    {
        $row = $this->pdo->query('SELECT * FROM messenger_accounts WHERE id = 5')->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row, 'the fixture account exists');
        return $row;
    }

    /** The scripted transport: the send verdict and the outbound id it claims. */
    private function adapter(bool $sendResult = true, string $outboundId = '<bot-reply@example.org>'): object
    {
        return new class($sendResult, $outboundId) implements \MessengerInterface {
            /** @var list<array{recipient: string, subject: string, body: string, attachments: array}> */
            public array $sent = [];
            public function __construct(private bool $sendResult, private string $outboundId)
            {
            }
            public function connect(): bool { return true; }
            public function receive(): array { return []; }
            public function send(string $recipient, string $subject, string $body, array $attachments = []): bool
            {
                $this->sent[] = ['recipient' => $recipient, 'subject' => $subject, 'body' => $body, 'attachments' => $attachments];
                return $this->sendResult;
            }
            public function lastOutboundId(): string { return $this->outboundId; }
        };
    }

    private function flush(?object $adapter = null, ?array $account = null): array
    {
        return tb_connector_outbound_account($this->pdo, $account ?? $this->account(), $adapter ?? $this->adapter());
    }

    private function markComment(int $taskId, string $body, array $overrides = []): int
    {
        $row = array_merge(['task_id' => $taskId, 'user_id' => 2, 'body' => $body, 'send_to_requester' => 1, 'from_requester' => 0, 'created_at' => 0], $overrides);
        $this->pdo->prepare('INSERT INTO comments(task_id,user_id,body,send_to_requester,from_requester,created_at) VALUES(?,?,?,?,?,?)')
            ->execute([$row['task_id'], $row['user_id'], $row['body'], $row['send_to_requester'], $row['from_requester'], $row['created_at']]);
        return (int)$this->pdo->lastInsertId();
    }

    private function markAttachment(int $taskId, string $name, array $overrides = []): int
    {
        $stored = 'tb25-' . bin2hex(random_bytes(8)) . '.txt';
        $dir = dirname(__DIR__, 2) . '/uploads';
        if (!is_dir($dir)) mkdir($dir, 0750, true);
        file_put_contents($dir . '/' . $stored, 'attachment-bytes-' . $name);
        $this->storedFiles[] = $dir . '/' . $stored;
        $row = array_merge(['task_id' => $taskId, 'user_id' => 2, 'stored_name' => $stored, 'original_name' => $name, 'mime_type' => 'text/plain', 'file_size' => 20, 'send_to_requester' => 1, 'created_at' => 0], $overrides);
        $this->pdo->prepare('INSERT INTO attachments(task_id,user_id,stored_name,original_name,mime_type,file_size,send_to_requester,created_at) VALUES(?,?,?,?,?,?,?,?)')
            ->execute([$row['task_id'], $row['user_id'], $row['stored_name'], $row['original_name'], $row['mime_type'], $row['file_size'], $row['send_to_requester'], $row['created_at']]);
        return (int)$this->pdo->lastInsertId();
    }

    public function test_marked_content_composes_one_reply_and_never_repeats(): void
    {
        $this->markComment(100, 'The fix shipped, please re-check.');
        $attachmentId = $this->markAttachment(100, 'evidence.txt');
        $adapter = $this->adapter();
        $report = $this->flush($adapter);

        $this->assertCount(1, $adapter->sent, 'one reply for the marked batch');
        $send = $adapter->sent[0];
        $this->assertSame('jane@example.org', $send['recipient'], 'the reply goes to the original sender only');
        $this->assertSame('Re: [#100] The login page 500s', $send['subject'], 'the section 8 subject token');
        $this->assertSame('The fix shipped, please re-check.', $send['body'], 'the marked comment text verbatim');
        $this->assertCount(1, $send['attachments'], 'the marked attachment rides along');
        $this->assertSame('evidence.txt', $send['attachments'][0]['name']);
        $this->assertSame('text/plain', $send['attachments'][0]['content_type']);
        $this->assertSame('attachment-bytes-evidence.txt', $send['attachments'][0]['content'], 'the content is read back from the store');

        $this->assertSame(100, $report['replies'][0]['task']);
        $row = $this->pdo->query('SELECT sent_to_requester_at FROM comments WHERE task_id = 100')->fetch(PDO::FETCH_ASSOC);
        $this->assertNotNull($row['sent_to_requester_at'], 'the comment carries its sent marker');
        $row = $this->pdo->query('SELECT sent_to_requester_at FROM attachments WHERE id = ' . $attachmentId)->fetch(PDO::FETCH_ASSOC);
        $this->assertNotNull($row['sent_to_requester_at'], 'the attachment carries its sent marker');

        $second = $this->flush($adapter = $this->adapter());
        $this->assertCount(0, $adapter->sent, 'a flushed ticket stays flushed - the marker, not the ledger, decides');
        $this->assertSame([], $second['replies']);
    }

    public function test_only_still_marked_unsent_content_travels(): void
    {
        $this->markComment(100, 'first marked');
        $this->markComment(100, 'plain board chatter', ['send_to_requester' => 0]);
        $this->markComment(100, 'requester echo, crafted flags', ['from_requester' => 1]);
        $adapter = $this->adapter();
        $this->flush($adapter);

        $this->assertCount(1, $adapter->sent);
        $this->assertSame('first marked', $adapter->sent[0]['body'], 'unmarked and from_requester content never leaves the board');

        // The batch: two more marked comments join the next flush, id order.
        $this->markComment(100, 'second marked');
        $this->markComment(100, 'third marked');
        $this->flush($adapter = $this->adapter());
        $this->assertCount(1, $adapter->sent);
        $this->assertSame("second marked\n\n----\n\nthird marked", $adapter->sent[0]['body'], 'pending comments batch in id order');
    }

    public function test_attachments_only_pending_reply_carries_a_neutral_line(): void
    {
        $this->markAttachment(100, 'screenshot.png', ['mime_type' => 'image/png']);
        $adapter = $this->adapter();
        $this->flush($adapter);

        $this->assertCount(1, $adapter->sent);
        $this->assertSame('Attached files for ticket #100.', $adapter->sent[0]['body'], 'no comment text to send - one neutral line, no board links');
        $this->assertSame('screenshot.png', $adapter->sent[0]['attachments'][0]['name']);
        $this->assertSame('image/png', $adapter->sent[0]['attachments'][0]['content_type']);
    }

    public function test_attachment_missing_from_store_is_skipped_with_a_note(): void
    {
        $id = $this->markAttachment(100, 'gone.txt');
        $row = $this->pdo->query('SELECT stored_name FROM attachments WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        @unlink(dirname(__DIR__, 2) . '/uploads/' . $row['stored_name']);

        $adapter = $this->adapter();
        $report = $this->flush($adapter);
        $this->assertCount(0, $adapter->sent, 'no content, no reply');
        $this->assertCount(1, $report['notes'], 'the skip is visible');
        $this->assertStringContainsString('gone from the store', $report['notes'][0] ?? '');
    }

    public function test_plain_ticket_is_never_replied_to(): void
    {
        // A board-native ticket with the same marked content - the origin
        // columns decide, nothing else can opt a plain ticket into outbound.
        $this->pdo->exec("INSERT INTO tasks(id, title, description, status_id, workflow_id, created_by, created_at, updated_at)
            VALUES(200, 'Internal only', 'd', 10, 21, 2, 0, 0)");
        $this->markComment(200, 'staff text nobody asked for');
        $this->markAttachment(200, 'internal.txt');
        $this->pdo->exec("UPDATE tasks SET status_id = 20 WHERE id = 200");

        $adapter = $this->adapter();
        $report = $this->flush($adapter);
        $this->assertCount(0, $adapter->sent, 'no reply, no notice - the WHERE clause is the criterion');
        $this->assertSame([], $report['replies']);
        $this->assertSame([], $report['notices']);
    }

    public function test_missing_origin_recipient_is_skipped_with_a_note(): void
    {
        $this->pdo->exec("UPDATE tasks SET origin_recipient = '' WHERE id = 100");
        $this->markComment(100, 'undeliverable');
        $adapter = $this->adapter();
        $report = $this->flush($adapter);

        $this->assertCount(0, $adapter->sent);
        $this->assertStringContainsString('no origin sender recorded', $report['notes'][0] ?? '');
    }

    public function test_result_notice_only_once_only_on_final_only_for_connector_tickets(): void
    {
        // Internal churn: a non-final status change produces nothing.
        $this->markComment(100, 'unrelated marked text');
        $adapter = $this->adapter();
        $this->flush($adapter); // drains the marked content first
        $adapter = $this->adapter();
        $report = $this->flush($adapter);
        $this->assertSame([], $report['notices'], 'no notice while the ticket is not final');

        // The ticket reaches the final status: exactly one notice.
        $this->pdo->exec('UPDATE tasks SET status_id = 20 WHERE id = 100');
        $adapter = $this->adapter();
        $report = $this->flush($adapter);
        $this->assertSame([100], $report['notices']);
        $send = $adapter->sent[0] ?? null;
        $this->assertNotNull($send, 'the notice goes out');
        $this->assertSame('jane@example.org', $send['recipient']);
        $this->assertSame('Re: [#100] The login page 500s', $send['subject']);
        $this->assertSame('Ticket #100 (The login page 500s) has been resolved (status: DONE).', $send['body'], 'the generic result notice - no board links, no assignee names');
        $this->assertSame([], $send['attachments'], 'the notice carries no attachments');

        // The history event IS the state: a second flush never repeats it.
        $adapter = $this->adapter();
        $report = $this->flush($adapter);
        $this->assertSame([], $report['notices'], 'one result notice per ticket');
        $this->assertCount(0, $adapter->sent);

        // A non-connector ticket in the same final status gets nothing (the
        // plain-ticket walk above), and a disabled account flushes nothing.
        $this->pdo->exec("UPDATE messenger_accounts SET enabled = 0 WHERE id = 5");
        $flushed = tb_connector_outbound_flush($this->pdo);
        $this->assertSame([], $flushed, 'disabled accounts stay out of the flush');
    }

    public function test_failed_send_leaves_everything_pending(): void
    {
        $this->markComment(100, 'tries twice if needed');
        $this->pdo->exec('UPDATE tasks SET status_id = 20 WHERE id = 100');

        $broken = $this->adapter(false);
        $report = $this->flush($broken);
        $this->assertCount(2, $report['errors'], 'both the reply and the notice are reported');
        $row = $this->pdo->query('SELECT sent_to_requester_at FROM comments WHERE task_id = 100')->fetch(PDO::FETCH_ASSOC);
        $this->assertNull($row['sent_to_requester_at'], 'the content stays pending');
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM messenger_outbound WHERE task_id = 100")->fetchColumn(), 'no ledger row on a failed send');
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM task_history WHERE task_id = 100")->fetchColumn(), 'no history row on a failed send');

        $healthy = $this->adapter();
        $this->flush($healthy);
        $this->assertCount(2, $healthy->sent, 'the next flush retries the reply AND the notice');
        $row = $this->pdo->query('SELECT sent_to_requester_at FROM comments WHERE task_id = 100')->fetch(PDO::FETCH_ASSOC);
        $this->assertNotNull($row['sent_to_requester_at']);
    }

    public function test_bookkeeping_records_ledger_and_history(): void
    {
        $this->markComment(100, 'the recorded reply');
        $this->pdo->exec('UPDATE tasks SET status_id = 20 WHERE id = 100');
        $this->flush($this->adapter());

        $ledger = $this->pdo->query('SELECT account_id, external_id, task_id FROM messenger_outbound WHERE task_id = 100')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(2, $ledger, 'the reply and the notice both land in the ledger');
        $this->assertSame('5', (string)$ledger[0]['account_id']);
        $this->assertSame('<bot-reply@example.org>', $ledger[0]['external_id']);

        $reply = $this->pdo->query("SELECT user_id, event, details FROM task_history WHERE task_id = 100 AND event = 'Requester reply sent'")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($reply, 'the reply result is recorded in task history');
        $this->assertSame('3', (string)$reply['user_id'], 'the connector user is the pipeline actor');
        $this->assertStringContainsString('comments #', (string)$reply['details']);
        $notice = $this->pdo->query("SELECT user_id, event, details FROM task_history WHERE task_id = 100 AND event = 'Requester result notice'")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($notice, 'the notice is recorded too');
    }

    public function test_unknown_adapter_account_answers_the_connected_false_shape(): void
    {
        $this->pdo->exec("INSERT INTO messenger_accounts(id, name, adapter, enabled, credentials, department_id, workflow_id, start_status_id, accept_outsiders, created_at, updated_at)
            VALUES(7, 'weird@example.com', 'smoke-signal', 1, '{}', 1, 1, 10, 1, 0, 0)");
        $this->markComment(100, 'nobody polls this account');
        $flushed = tb_connector_outbound_flush($this->pdo);
        $byAccount = [];
        foreach ($flushed as $r) $byAccount[$r['account']] = $r;
        $this->assertFalse($byAccount['weird@example.com']['connected']);
        $this->assertStringContainsString('unknown adapter type', $byAccount['weird@example.com']['error']);
    }

    public function test_schema_sources_carry_the_outbound_markers_in_parity(): void
    {
        // Source-level parity pin (the ConnectorMvpSchemaTest discipline):
        // schema.sql (fresh installs) and the tb_migrate_schema guarded adds
        // (upgrading boards) must name the same #25 columns - the SQLite add
        // runs for real in the E2E suite, the MySQL string has no live runtime.
        $schemaSql = (string)file_get_contents(dirname(__DIR__, 2) . '/schema.sql');
        $this->assertSame(2, substr_count($schemaSql, 'sent_to_requester_at BIGINT NULL DEFAULT NULL'), 'both tables carry the marker in schema.sql');
        $commentsBlock = substr($schemaSql, strpos($schemaSql, 'CREATE TABLE comments'), strpos($schemaSql, 'CREATE TABLE attachments') - strpos($schemaSql, 'CREATE TABLE comments'));
        $attachmentsBlock = substr($schemaSql, strpos($schemaSql, 'CREATE TABLE attachments'), strpos($schemaSql, 'CREATE TABLE task_history') - strpos($schemaSql, 'CREATE TABLE attachments'));
        $this->assertStringContainsString('sent_to_requester_at', $commentsBlock);
        $this->assertStringContainsString('sent_to_requester_at', $attachmentsBlock);

        $helpers = (string)file_get_contents(dirname(__DIR__, 2) . '/src/helpers.php');
        $this->assertSame(2, substr_count($helpers, "ADD COLUMN sent_to_requester_at BIGINT NULL DEFAULT NULL"), 'the MySQL self-heal add, comments + attachments');
        $this->assertSame(2, substr_count($helpers, "ADD COLUMN sent_to_requester_at INTEGER NULL DEFAULT NULL"), 'the SQLite self-heal add, comments + attachments');
        $this->assertSame(2, substr_count($helpers, "'sent_to_requester_at'"), 'both guarded checks look for the marker');
    }

    public function test_self_heal_adds_the_markers_to_a_pre_25_board(): void
    {
        // The live half of the parity pin: a pre-#25 board (the #59 column
        // set, no sent markers) upgrades in place through tb_migrate_schema.
        $this->pdo->exec('ALTER TABLE comments DROP COLUMN sent_to_requester_at');
        $this->pdo->exec('ALTER TABLE attachments DROP COLUMN sent_to_requester_at');
        tb_migrate_schema($this->pdo);
        $cols = array_column($this->pdo->query('PRAGMA table_info(comments)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        $this->assertContains('sent_to_requester_at', $cols, 'the comments marker is back');
        $cols = array_column($this->pdo->query('PRAGMA table_info(attachments)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        $this->assertContains('sent_to_requester_at', $cols, 'the attachments marker is back');
    }
}
