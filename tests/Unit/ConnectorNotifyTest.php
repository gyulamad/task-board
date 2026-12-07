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
 * Task #66: the admin notification on new outsider tickets (spec v4
 * section 13 item 12 = section 6 + section 7 step 8) on injected
 * transports - a fake adapter over a real SQLite harness, the connector
 * test pattern:
 *
 * - exactly once: one outsider intake with a notify target sends ONE
 *   notification, through the TARGET sender's own account (the admin bot
 *   account id 9), never through the intake account id 5,
 * - content: ticket number, title, account name, board link - and nothing
 *   else (the message body and the requester address never leak),
 * - scope: only outsider intake notifies - a mapped sender's plain intake
 *   (created as that user, section 9) sends nothing, and so do a missing
 *   or disabled target and an unknown adapter type on the target account,
 * - isolation: a failing connect or send lands on the report and the
 *   ticket stands - the walk never throws,
 * - the ledger stays requester-only: the ping writes no
 *   messenger_outbound row, the ack's id is the only ledger row.
 */
final class ConnectorNotifyTest extends TestCase
{
    private PDO $pdo;
    private string $dbFile;

    /** @var list<array{recipient: string, subject: string, body: string}> */
    private array $intakeSent = [];

    /** @var list<array{recipient: string, subject: string, body: string}> */
    private array $notifySent = [];

    protected function setUp(): void
    {
        $this->dbFile = sys_get_temp_dir() . '/tb66-' . getmypid() . '-' . mt_rand() . '.sqlite';
        Schema::createSqlite($this->dbFile);
        $this->pdo = new PDO('sqlite:' . $this->dbFile);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA foreign_keys=ON');
        $this->seed();
        $GLOBALS['TB_CONFIG']['connector_user_id'] = 3;
        $GLOBALS['TB_CONFIG']['board_url'] = 'https://board.example.test';
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TB_CONFIG']['connector_user_id'], $GLOBALS['TB_CONFIG']['board_url']);
        $this->pdo = new PDO('sqlite::memory:');
        if (is_file($this->dbFile)) @unlink($this->dbFile);
        parent::tearDown();
    }

    /** The fixture: the routed intake account, the admin bot account, both sender rows. */
    private function seed(): void
    {
        // Fold re-cut (release v23): the release lineage's schema.sql
        // bootstraps one department/workflow/status/project set (#52) and
        // this fixture re-seeds those tables with explicit ids - the bundle's
        // base compose rode a bare schema. The bootstrap rows go first; the
        // fixture's own rows below are the bundle's bytes, unchanged.
        $this->pdo->exec('DELETE FROM projects');
        $this->pdo->exec('DELETE FROM workflow_statuses');
        $this->pdo->exec('DELETE FROM workflows');
        $this->pdo->exec('DELETE FROM statuses');
        $this->pdo->exec('DELETE FROM departments');
        $this->pdo->exec("INSERT INTO users(id, username, password_hash, display_name, role, created_at) VALUES
            (2, 'jane', 'x', 'Jane Doe', 'user', 0),
            (3, 'connector', 'x', 'Connector', 'user', 0)");
        $this->pdo->exec("INSERT INTO departments(id, name, created_at, updated_at) VALUES(1, 'Development', 0, 0)");
        $this->pdo->exec("INSERT INTO statuses(id, name, sort_order, is_done, is_default_start) VALUES(10, 'TODO', 1, 0, 1), (20, 'DONE', 2, 1, 0)");
        $this->pdo->exec("INSERT INTO workflows(id, name, dept_scope, department_id, created_at, updated_at) VALUES(1, 'Bug flow', 1, 1, 0, 0)");
        $this->pdo->exec("INSERT INTO workflow_statuses(workflow_id, status_id, sort_order) VALUES(1, 10, 1), (1, 20, 2)");
        // Fold re-cut (release v23): the #44 department-scope catalog (fold
        // 0027) owns ticket_types here - the type belongs to a DEPARTMENT,
        // not a workflow (the bundle's base compose predates #44). Same
        // semantic row: type 'Bug' available to the account's department.
        $this->pdo->exec("INSERT INTO ticket_types(id, department_id, dept_scope, name, sort_order, created_at) VALUES(7, 1, 1, 'Bug', 1, 0)");
        $this->pdo->exec("INSERT INTO messenger_accounts(id, name, adapter, enabled, credentials, department_id, workflow_id, start_status_id, accept_outsiders, default_ticket_type_id, notify_sender_id, created_at, updated_at) VALUES
            (5, 'bugs@example.com', 'email', 1, '{}', 1, 1, 10, 1, 7, 1, 0, 0),
            (9, '@ExampleAdminBot', 'telegram', 1, '{}', NULL, NULL, NULL, 0, NULL, NULL, 0, 0)");
        // Sender row 1 = the #66 notify target (the admin bot chat), sender row 2 = jane's staff mapping on the intake account.
        $this->pdo->exec("INSERT INTO messenger_senders(id, account_id, address, user_id, created_at) VALUES
            (1, 9, '31337', 2, 0),
            (2, 5, 'jane@example.org', 2, 0)");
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
            'subject' => 'The login page 500s',
            'body' => 'Steps: open the page, watch it burn.',
            'attachments' => [],
            'externalId' => '<msg-1@outsider.example>',
            'originName' => 'Outsider Requester',
        ], $overrides));
    }

    /** One walk of one message through the pipeline. $injectNotify=false exercises the real factory path (the notify adapter builds from the target row). */
    private function walk(array $accountOverrides = [], bool $connectResult = true, bool $sendResult = true, ?\MessengerMessage $message = null, bool $injectNotify = true): array
    {
        $intake = new class('<ack-1@example.org>') implements \MessengerInterface {
            /** @var list<array{recipient: string, subject: string, body: string}> */
            public array $sent = [];
            public function __construct(private string $outboundId)
            {
            }
            public function connect(): bool { return true; }
            public function receive(): array { return []; }
            public function send(string $recipient, string $subject, string $body, array $attachments = []): bool
            {
                $this->sent[] = ['recipient' => $recipient, 'subject' => $subject, 'body' => $body];
                return true;
            }
            public function lastOutboundId(): string { return $this->outboundId; }
        };
        $notify = $injectNotify ? new Tb66NotifyAdapterFake($connectResult, $sendResult) : null;
        $report = ['account' => 'bugs@example.com', 'connected' => true, 'error' => '', 'received' => 1, 'skipped' => 0, 'dropped' => 0, 'ignored' => 0, 'commands' => 0, 'tickets' => [], 'notes' => [], 'errors' => []];
        \tb_connector_process_message($this->pdo, $this->account($accountOverrides), $intake, $message ?? $this->message(), $report, $notify);
        $this->intakeSent = $intake->sent;
        $this->notifySent = $injectNotify ? $notify->sent : [];
        return $report;
    }

    public function test_one_outsider_ticket_notifies_exactly_once_through_the_targets_own_account(): void
    {
        $report = $this->walk();
        $this->assertCount(1, $report['tickets'], 'the outsider intake opened its ticket');
        $taskId = $report['tickets'][0];
        $this->assertCount(1, $this->notifySent, 'exactly ONE notification per new outsider ticket');
        $send = $this->notifySent[0];
        $this->assertSame('31337', $send['recipient'], 'the ping rides the mapped sender address of the TARGET row, not the requester');
        $this->assertSame('New ticket #' . $taskId, $send['subject']);
        $this->assertCount(1, $this->intakeSent, 'the ack is the intake account\'s only send');
        $this->assertSame('requester@outsider.example', $this->intakeSent[0]['recipient'], 'the ack still answers the requester');
    }

    public function test_the_notification_content_carries_only_the_documented_fields(): void
    {
        $report = $this->walk();
        $taskId = $report['tickets'][0];
        $body = $this->notifySent[0]['body'];
        $this->assertStringContainsString('New ticket #' . $taskId, $body, 'the ticket number');
        $this->assertStringContainsString('The login page 500s', $body, 'the ticket title');
        $this->assertStringContainsString('Account: bugs@example.com', $body, 'the intake account name');
        $this->assertStringContainsString('https://board.example.test/?page=task&id=' . $taskId, $body, 'the board link');
        $this->assertStringNotContainsString('watch it burn', $body, 'no internal content leaks - the message body stays off the ping');
        $this->assertStringNotContainsString('requester@outsider.example', $body, 'no requester address in the ping body');
    }

    public function test_no_notify_target_sends_nothing(): void
    {
        $report = $this->walk(['notify_sender_id' => null]);
        $this->assertCount(1, $report['tickets'], 'the ticket opens normally');
        $this->assertCount(0, $this->notifySent, 'an empty notify target sends nothing');
        $this->assertSame([], array_values(array_filter($report['notes'], fn(string $n): bool => str_contains($n, 'admin notification'))), 'and logs no notification line');
    }

    public function test_a_mapped_senders_plain_intake_does_not_notify(): void
    {
        // jane is mapped on the intake account: her plain message is intake
        // created AS HER (section 9) - the admin ping never fires.
        $report = $this->walk(message: $this->message(['sender' => 'jane@example.org', 'externalId' => '<msg-2@example.org>', 'originName' => 'Jane Doe']));
        $this->assertCount(1, $report['tickets'], 'the mapped plain intake still opens its ticket');
        $this->assertCount(0, $this->notifySent, 'a staff ticket never pings the admin channel');
    }

    public function test_a_failing_send_is_logged_and_the_ticket_stands(): void
    {
        $report = $this->walk(sendResult: false);
        $this->assertCount(1, $report['tickets'], 'the ticket is unaffected by the notification failure');
        $taskId = $report['tickets'][0];
        $row = $this->pdo->query('SELECT id FROM tasks WHERE id = ' . $taskId)->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row, 'the ticket exists in the store');
        $other = array_values(array_filter($report['errors'], fn(string $e): bool => !str_contains($e, 'admin notification')));
        $this->assertSame([], $other, 'no non-notification errors on the walk');
        $this->assertSame(1, count(array_filter($report['errors'], fn(string $e): bool => str_contains($e, 'admin notification send failed'))), 'the send failure is logged');
    }

    public function test_a_failing_connect_is_also_isolated(): void
    {
        $report = $this->walk(connectResult: false);
        $this->assertCount(1, $report['tickets'], 'the ticket is unaffected');
        $this->assertSame(1, count(array_filter($report['errors'], fn(string $e): bool => str_contains($e, 'admin notification connect failed'))), 'the connect failure is logged');
        $this->assertCount(0, $this->notifySent, 'nothing is sent on a failed connect');
    }

    public function test_an_unknown_adapter_type_on_the_target_account_skips_cleanly(): void
    {
        $this->pdo->exec("UPDATE messenger_accounts SET adapter = 'pigeon' WHERE id = 9");
        // No injected notify transport: the notification must build its own
        // adapter from the TARGET row for this refusal to be reachable.
        $report = $this->walk(injectNotify: false);
        $this->assertCount(1, $report['tickets'], 'the ticket is unaffected');
        $this->assertSame([], $this->notifySent, 'an unknown adapter type on the TARGET account sends nothing');
        $this->assertSame(1, count(array_filter($report['notes'], fn(string $n): bool => str_contains($n, 'unknown adapter type'))), 'the refusal is noted, not an error');
    }

    public function test_a_disabled_target_account_skips_cleanly(): void
    {
        $this->pdo->exec('UPDATE messenger_accounts SET enabled = 0 WHERE id = 9');
        $report = $this->walk(injectNotify: false);
        $this->assertCount(1, $report['tickets'], 'the ticket is unaffected');
        $this->assertCount(0, $this->notifySent, 'a disabled notify account sends nothing');
        $this->assertSame(1, count(array_filter($report['notes'], fn(string $n): bool => str_contains($n, 'notify account is disabled'))), 'the refusal is noted');
    }

    public function test_the_ping_writes_no_outbound_ledger_row(): void
    {
        $report = $this->walk();
        $taskId = $report['tickets'][0];
        $rows = $this->pdo->query('SELECT external_id FROM messenger_outbound WHERE task_id = ' . $taskId)->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows, 'only the ack rides the ledger');
        $this->assertSame('<ack-1@example.org>', (string)$rows[0]['external_id'], 'the ledger row is the ack id, never the admin ping');
    }
}

/**
 * The scripted notify transport shared by the notification tests - the
 * connector fake pattern (a fake adapter over the real SQLite harness).
 */
class Tb66NotifyAdapterFake implements \MessengerInterface
{
    /** @var list<array{recipient: string, subject: string, body: string}> */
    public array $sent = [];
    public function __construct(private bool $connectResult, private bool $sendResult)
    {
    }
    public function connect(): bool { return $this->connectResult; }
    public function receive(): array { return []; }
    public function send(string $recipient, string $subject, string $body, array $attachments = []): bool
    {
        $this->sent[] = ['recipient' => $recipient, 'subject' => $subject, 'body' => $body];
        return $this->sendResult;
    }
    public function lastOutboundId(): string { return '<notify-1@example.org>'; }
}
