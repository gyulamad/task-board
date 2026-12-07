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
require_once dirname(__DIR__, 2) . '/src/connector_poll.php';
require_once dirname(__DIR__, 2) . '/tests/Support/Schema.php';

use TaskBoard\Tests\Support\Schema;

/**
 * Task #69: the poll controller (spec v4 section 13 item 15 = section 11)
 * on injected transports - a fake adapter per account over a real SQLite
 * harness, the connector test pattern. The pins:
 *
 * - one call = every enabled account once, in id order (section 11); the
 *   inbound walk of #24 and the pending-replies flush of #25 ride the same
 *   adapter per account,
 * - the telegram poll_interval is the minimum gap between two polls of one
 *   account: inside the gap the account is skipped with no stamp at all,
 *   after it the poll stamps last_poll_at; email accounts have no gap,
 * - a connect() failure is recorded on the account (the #70 last_connect
 *   pair), the outbound half is not attempted for it, its reason is
 *   scrubbed of credential bytes (section 10) and the next account still
 *   polls - one account's failure never stops the next,
 * - an unknown adapter type is a configuration error: the attempt is
 *   stamped, the connect pair stays untouched,
 * - the plain-text report renders the walk deterministically (the cron
 *   output the route answers).
 */
final class ConnectorPollTest extends TestCase
{
    private PDO $pdo;
    private string $dbFile;
    /** @var list<string> every account id the factory was asked about, in ask order */
    private array $factoryCalls = [];

    protected function setUp(): void
    {
        $this->dbFile = sys_get_temp_dir() . '/tb69-' . getmypid() . '-' . mt_rand() . '.sqlite';
        Schema::createSqlite($this->dbFile);
        $this->pdo = new PDO('sqlite:' . $this->dbFile);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA foreign_keys=ON');
        $this->seed();
        $GLOBALS['TB_CONFIG']['connector_user_id'] = 3;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TB_CONFIG']['connector_user_id']);
        $this->pdo = new PDO('sqlite::memory:');
        if (is_file($this->dbFile)) @unlink($this->dbFile);
        parent::tearDown();
    }

    /** The fixture: a routed intake account, an unroutable-but-enabled one, plus extras per test. */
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
    }

    private function account(int $id): array
    {
        $row = $this->pdo->query('SELECT * FROM messenger_accounts WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row, 'the fixture account ' . $id . ' exists');
        return $row;
    }

    private function addAccount(int $id, string $name, string $adapter, string $credentials, int $enabled = 1, int $lastPollAt = 0): void
    {
        $q = $this->pdo->prepare('INSERT INTO messenger_accounts(id, name, adapter, enabled, credentials, department_id, workflow_id, start_status_id, accept_outsiders, last_poll_at, created_at, updated_at)
            VALUES(?, ?, ?, ?, ?, 21, 21, 10, 1, ?, 0, 0)');
        $q->execute([$id, $name, $adapter, $enabled, $credentials, $lastPollAt ?: null]);
    }

    /**
     * The scripted transport: the connect verdict, the messages it serves,
     * the send verdict, the error it claims and the outbound id.
     */
    private function adapter(
        bool $connectOk = true,
        array $messages = [],
        bool $sendResult = true,
        string $error = '',
        string $outboundId = '<bot-reply@example.org>'
    ): object {
        return new class($connectOk, $messages, $sendResult, $error, $outboundId) implements \MessengerInterface {
            /** @var list<array{recipient: string, subject: string, body: string, attachments: array}> */
            public array $sent = [];
            public function __construct(
                private bool $connectOk,
                private array $messages,
                private bool $sendResult,
                private string $error,
                private string $outboundId
            ) {
            }
            public function connect(): bool { return $this->connectOk; }
            public function receive(): array { return $this->messages; }
            public function send(string $recipient, string $subject, string $body, array $attachments = []): bool
            {
                $this->sent[] = ['recipient' => $recipient, 'subject' => $subject, 'body' => $body, 'attachments' => $attachments];
                return $this->sendResult;
            }
            public function lastError(): string { return $this->error; }
            public function lastOutboundId(): string { return $this->outboundId; }
        };
    }

    /** A factory that records which accounts it was asked about, keyed by id. */
    private function factory(?object $answer, array $byId = []): callable
    {
        $this->factoryCalls = [];
        return function (array $account) use ($answer, $byId): ?object {
            $id = (int)($account['id'] ?? 0);
            $this->factoryCalls[] = $id;
            return $byId[$id] ?? $answer;
        };
    }

    private function poll(?callable $factory = null): array
    {
        return tb_connector_poll_run($this->pdo, $factory ?? $this->factory($this->adapter()));
    }

    private function message(array $overrides = []): \MessengerMessage
    {
        return \MessengerMessage::fromArray(array_merge([
            'sender' => 'jane@example.org',
            'subject' => 'The login page 500s',
            'body' => 'Steps: open the page, watch it burn.',
            'attachments' => [],
            'externalId' => '<msg-' . mt_rand() . '@example.org>',
            'originName' => 'Jane Doe',
        ], $overrides));
    }

    private function stamps(int $accountId): array
    {
        $row = $this->pdo->query('SELECT last_poll_at, last_connect_at, last_connect_ok FROM messenger_accounts WHERE id = ' . $accountId)->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row, 'the account exists');
        return $row;
    }

    public function test_an_account_inside_its_poll_interval_gap_is_skipped_without_any_stamp(): void
    {
        $this->addAccount(6, '@ExampleBugBot', 'telegram', '{"bot_token":"t1","poll_interval":300}', 1, time() - 10);
        $storedBefore = (int)$this->stamps(6)['last_poll_at'];
        $report = $this->poll($this->factory(null));

        $this->assertSame([5], $this->factoryCalls, 'the gated account never reaches the factory');
        $this->assertSame(1, $report['skipped']);
        $entry = $report['accounts'][1];
        $this->assertFalse($entry['polled']);
        $this->assertSame('poll_interval (300s) not elapsed - next in 290s', $entry['skipped']);
        $stamps = $this->stamps(6);
        $this->assertSame($storedBefore, (int)$stamps['last_poll_at'], 'a skipped poll stamps nothing - last_poll_at keeps its old value');
        $this->assertNull($stamps['last_connect_at'], 'no attempt, no connect stamp');
        $this->assertNull($stamps['last_connect_ok']);
    }

    public function test_the_gap_elapsed_telegram_account_polls_and_stamps(): void
    {
        $this->addAccount(6, '@ExampleBugBot', 'telegram', '{"bot_token":"t1","poll_interval":300}', 1, time() - 301);
        $report = $this->poll($this->factory($this->adapter()));

        $this->assertSame([5, 6], $this->factoryCalls, 'both accounts poll, id order');
        $this->assertSame(0, $report['skipped']);
        $stamps = $this->stamps(6);
        $this->assertGreaterThan(0, (int)$stamps['last_poll_at'], 'the attempt is stamped');
        $this->assertSame(1, (int)$stamps['last_connect_ok'], 'the connect outcome rides the #70 pair');
        $this->assertGreaterThan(0, (int)$stamps['last_connect_at']);
    }

    public function test_email_accounts_have_no_gap_between_polls(): void
    {
        $this->pdo->exec('UPDATE messenger_accounts SET last_poll_at=' . time() . ' WHERE id = 5');
        $first = $this->poll($this->factory($this->adapter()));
        $second = $this->poll($this->factory($this->adapter()));

        $this->assertSame(0, $first['skipped']);
        $this->assertSame(0, $second['skipped'], 'an email account polls on every call - poll_interval is a telegram credential');
        $this->assertSame([5], $this->factoryCalls, 'the second call polled the account again, no gap in between');
    }

    public function test_the_interval_reads_the_credentials_with_the_adapter_default(): void
    {
        $this->assertSame(5, tb_connector_poll_interval_seconds(['adapter' => 'telegram', 'credentials' => '{}']), 'the telegram adapter default');
        $this->assertSame(60, tb_connector_poll_interval_seconds(['adapter' => 'telegram', 'credentials' => '{"poll_interval":60}']));
        $this->assertSame(0, tb_connector_poll_interval_seconds(['adapter' => 'telegram', 'credentials' => '{"poll_interval":0}']), '0 disables the gap');
        $this->assertSame(0, tb_connector_poll_interval_seconds(['adapter' => 'telegram', 'credentials' => '{"poll_interval":-3}']), 'a negative clamps to 0');
        $this->assertSame(0, tb_connector_poll_interval_seconds($this->account(5)), 'an email account never gates, whatever its credentials carry');
    }

    public function test_a_connect_failure_is_recorded_on_the_account_and_the_next_account_continues(): void
    {
        // The credential byte the scrub must catch: the account stores the
        // password the adapter will echo in its lastError().
        $this->addAccount(6, 'other@example.com', 'email', '{}', 1);
        $this->pdo->exec("UPDATE messenger_accounts SET credentials='{\"imap_password\":\"s3cret-hunter2\"}' WHERE id = 5");
        $broken = $this->adapter(false, [], true, 'IMAP login failed for user bugs@example.com: s3cret-hunter2 rejected');
        $healthy = $this->adapter(true, [$this->message()]);
        $report = $this->poll($this->factory(null, [5 => $broken, 6 => $healthy]));

        $this->assertSame([5, 6], $this->factoryCalls, 'the next account continues after the failure');
        $this->assertSame(1, $report['errors'], 'the failure is counted, not swallowed');

        $stamps = $this->stamps(5);
        $this->assertSame(0, (int)$stamps['last_connect_ok'], 'the connect failure is recorded on the account (section 7 step 1)');
        $this->assertGreaterThan(0, (int)$stamps['last_connect_at']);
        $this->assertGreaterThan(0, (int)$stamps['last_poll_at']);
        $entry = $report['accounts'][0];
        $this->assertNull($entry['outbound'], 'the outbound half is not attempted for a failed connect');
        $this->assertNotEmpty($entry['errors']);
        $this->assertTrue((bool)array_filter($entry['errors'], fn(string $e): bool => str_contains($e, '***')), 'the credential byte is scrubbed from the report');
        $this->assertFalse((bool)array_filter($entry['errors'], fn(string $e): bool => str_contains($e, 's3cret-hunter2')), 'section 10: secrets never reach the log');

        $this->assertSame(1, count($healthy->sent), 'the healthy account still created its ticket and acked it');
        $this->assertSame('Received as #' . $report['accounts'][1]['inbound']['tickets'][0], $healthy->sent[0]['body']);
    }

    public function test_one_call_polls_and_flushes_the_pending_replies_of_the_same_account(): void
    {
        // Pending reply state: a connector-originated ticket with one marked comment.
        $this->pdo->exec("INSERT INTO tasks(id, title, description, status_id, workflow_id, created_by, origin_account_id, origin_recipient, origin_name, created_at, updated_at)
            VALUES(100, 'The login page 500s', 'Steps.', 10, 21, 3, 5, 'jane@example.org', 'Jane Doe', 0, 0)");
        $this->pdo->exec("INSERT INTO comments(task_id,user_id,body,send_to_requester,from_requester,created_at) VALUES(100, 2, 'The fix shipped, please re-check.', 1, 0, 0)");

        $shared = $this->adapter(true, [$this->message()]);
        $report = $this->poll($this->factory($shared));

        $this->assertCount(2, $shared->sent, 'the ack of the new ticket and the pending reply leave through the same adapter');
        $this->assertSame('Received as #' . $report['accounts'][0]['inbound']['tickets'][0], $shared->sent[0]['body'], 'the inbound half first');
        $this->assertSame('Re: [#100] The login page 500s', $shared->sent[1]['subject'], 'the outbound flush second, the section 8 subject');
        $this->assertSame('The fix shipped, please re-check.', $shared->sent[1]['body']);

        $entry = $report['accounts'][0];
        $this->assertSame(1, count($entry['inbound']['tickets']));
        $this->assertSame(1, count($entry['outbound']['replies']));
        $seen = $this->pdo->query('SELECT COUNT(*) c FROM messenger_seen WHERE account_id = 5')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(1, (int)$seen['c'], 'the inbound message is marked seen - the next poll skips it');
    }

    public function test_a_disabled_account_never_polls(): void
    {
        $this->addAccount(6, 'off@example.com', 'email', '{}', 0);
        $this->poll($this->factory($this->adapter()));
        $this->assertSame([5], $this->factoryCalls, 'enabled accounts only (section 11)');
    }

    public function test_accounts_walk_in_id_order(): void
    {
        $this->addAccount(9, 'c@example.com', 'email', '{}');
        $this->addAccount(7, 'a@example.com', 'email', '{}');
        $this->addAccount(8, 'b@example.com', 'email', '{}');
        $report = $this->poll($this->factory($this->adapter()));
        $this->assertSame([5, 7, 8, 9], array_map(fn(array $e): int => $e['id'], $report['accounts']));
        $this->assertSame([5, 7, 8, 9], $this->factoryCalls);
    }

    public function test_an_unknown_adapter_type_is_a_configuration_error_without_a_connect_stamp(): void
    {
        $this->pdo->exec("INSERT INTO messenger_accounts(id, name, adapter, enabled, credentials, department_id, workflow_id, start_status_id, accept_outsiders, created_at, updated_at)
            VALUES(6, 'sms@example.com', 'sms', 1, '{}', 21, 21, 10, 1, 0, 0)");
        $report = $this->poll($this->factory(null, [5 => $this->adapter()]));

        $entry = $report['accounts'][1];
        $this->assertFalse($entry['polled']);
        $this->assertStringContainsString('unknown adapter type "sms"', $entry['errors'][0]);
        $stamps = $this->stamps(6);
        $this->assertGreaterThan(0, (int)$stamps['last_poll_at'], 'the attempt is stamped - the gap counts');
        $this->assertNull($stamps['last_connect_at'], 'nothing attempted a connect - the #70 pair stays NULL');
        $this->assertNull($stamps['last_connect_ok']);
        $this->assertSame(1, $report['errors']);
    }

    public function test_a_thrown_walk_is_reported_and_the_next_account_continues(): void
    {
        $this->addAccount(6, 'after@example.com', 'email', '{}');
        $exploding = new class implements \MessengerInterface {
            public function connect(): bool { throw new \RuntimeException('storage exploded'); }
            public function receive(): array { return []; }
            public function send(string $recipient, string $subject, string $body, array $attachments = []): bool { return false; }
        };
        $report = $this->poll($this->factory(null, [5 => $exploding, 6 => $this->adapter(true, [$this->message()])]));

        $this->assertSame('poll failed: storage exploded', $report['accounts'][0]['errors'][0]);
        $this->assertSame([5, 6], $this->factoryCalls, 'the walk moves on');
        $this->assertSame(1, count($report['accounts'][1]['inbound']['tickets']), 'the next account walked');
    }

    public function test_the_result_notice_rides_the_same_call_when_the_ticket_is_final(): void
    {
        $this->pdo->exec("INSERT INTO tasks(id, title, description, status_id, workflow_id, created_by, origin_account_id, origin_recipient, origin_name, created_at, updated_at)
            VALUES(100, 'The login page 500s', 'Steps.', 20, 21, 3, 5, 'jane@example.org', 'Jane Doe', 0, 0)");
        $report = $this->poll($this->factory($this->adapter()));

        $entry = $report['accounts'][0];
        $this->assertSame([], $entry['outbound']['replies'], 'no pending content - no content reply');
        $this->assertSame([100], $entry['outbound']['notices'], 'the one-shot result notice fires on the is_done ticket');
        $this->assertStringContainsString('notices 1', tb_connector_poll_report_text($report));
    }

    public function test_the_report_text_renders_the_walk_deterministically(): void
    {
        $this->addAccount(6, '@ExampleBugBot', 'telegram', '{"bot_token":"t1","poll_interval":300}', 1, time() - 10);
        $this->pdo->exec("INSERT INTO tasks(id, title, description, status_id, workflow_id, created_by, origin_account_id, origin_recipient, origin_name, created_at, updated_at)
            VALUES(100, 'The login page 500s', 'Steps.', 10, 21, 3, 5, 'jane@example.org', 'Jane Doe', 0, 0)");
        $this->pdo->exec("INSERT INTO comments(task_id,user_id,body,send_to_requester,from_requester,created_at) VALUES(100, 2, 'The fix shipped, please re-check.', 1, 0, 0)");
        $report = $this->poll($this->factory($this->adapter(true, [$this->message()])));
        $text = tb_connector_poll_report_text($report);

        $lines = explode("\n", trim($text));
        $this->assertCount(4, $lines, 'header, one line per account, summary');
        $this->assertStringStartsWith('Connector poll: 2 enabled, 1 polled, 1 skipped.', $lines[0]);
        $this->assertStringStartsWith('Account bugs@example.com: connected; received 1; tickets #', $lines[1]);
        $this->assertStringContainsString('replies 1', $lines[1]);
        $this->assertStringContainsString('Account @ExampleBugBot: skipped - poll_interval (300s) not elapsed', $lines[2]);
        $this->assertStringStartsWith('Summary: tickets created 1, replies sent 1, result notices 0, errors 0.', $lines[3]);
        $this->assertTrue((bool)preg_match('/\n$/', $text), 'the report ends with a newline - cron-log friendly');
    }
}
