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
require_once dirname(__DIR__, 2) . '/src/connector_commands.php';
require_once dirname(__DIR__, 2) . '/src/connector_pipeline.php';
require_once dirname(__DIR__, 2) . '/tests/Support/Schema.php';

use TaskBoard\Tests\Support\Schema;

/**
 * Task #67: the admin command handler (spec v4 section 13 item 13 =
 * section 9) on injected transports - the same fake-adapter-over-SQLite
 * harness the pipeline tests ride:
 *
 * - the five commands answer through the same account the command
 *   arrived on (recipient = the sender, always),
 * - permission parity with the web UI per command: /list is the user's
 *   open assigned tasks (latest 10, done and archived excluded),
 *   /status and /comment demand an existing task (+ non-empty text),
 *   /new rides the intake defaults on an intake account and the classic
 *   default (first non-done status) on a commands-only bot,
 * - the #280 reference pass runs on a command comment exactly like the
 *   web comment path (#task references link, @mentions ping, the actor
 *   is the mapped user),
 * - an unknown command (and the bare "/") answers the help text, a
 *   dangling sender mapping (no board user) refuses the command,
 * - a failed ANSWER send lands on the poll's error list while the
 *   command's side effect stays (the message is already seen - no
 *   retry would double-run it).
 */
final class ConnectorCommandsTest extends TestCase
{
    private PDO $pdo;
    private string $dbFile;
    /** The routing ids resolved by name (the #52 installer seed owns the low ids). */
    private int $dept;
    private int $wf;

    protected function setUp(): void
    {
        $this->dbFile = sys_get_temp_dir() . '/tb67-' . getmypid() . '-' . mt_rand() . '.sqlite';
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

    /** The fixture: an intake account with a mapped sender (jane), a second user (mark), tickets to command against.
     * The #52/#44 fold re-cut: the installer seed owns departments.id=1 and
     * workflows.id=1, and the ticket type catalog is department-scoped -
     * every link resolves by name, never by a hardcoded id; the tt7 pin
     * is unchanged, the account-workflow pin follows the fixture. */
    private function seed(): void
    {
        $this->pdo->exec("INSERT INTO users(id, username, password_hash, display_name, role, created_at) VALUES
            (2, 'jane', 'x', 'Jane Doe', 'user', 0),
            (3, 'connector', 'x', 'Connector', 'user', 0),
            (4, 'mark', 'x', 'Mark Sharp', 'admin', 0)");
        $this->pdo->exec("INSERT INTO departments(name,created_at,updated_at) VALUES('Development',0,0)");
        $this->dept = (int)$this->pdo->query("SELECT id FROM departments WHERE name='Development'")->fetchColumn();
        $this->pdo->exec("INSERT INTO statuses(id, name, sort_order, is_done, is_default_start) VALUES(10, 'TODO', 1, 0, 1), (20, 'DONE', 2, 1, 0), (30, 'IN REVIEW', 3, 0, 0)");
        $this->pdo->exec("INSERT INTO workflows(name, dept_scope, department_id, created_at, updated_at) VALUES('Bug flow', 1, $this->dept, 0, 0)");
        $this->wf = (int)$this->pdo->query("SELECT id FROM workflows WHERE name='Bug flow'")->fetchColumn();
        $this->pdo->prepare('INSERT INTO workflow_statuses(workflow_id, status_id, sort_order) VALUES(?, 10, 1), (?, 20, 2), (?, 30, 3)')->execute([$this->wf, $this->wf, $this->wf]);
        $this->pdo->exec("INSERT INTO ticket_types(id, department_id, dept_scope, name, sort_order, created_at) VALUES(7, $this->dept, $this->dept, 'Bug', 1, 0)");
        $this->pdo->exec("INSERT INTO messenger_accounts(id, name, adapter, enabled, credentials, department_id, workflow_id, start_status_id, accept_outsiders, default_ticket_type_id, notify_sender_id, created_at, updated_at)
            VALUES(5, 'bugs@example.com', 'email', 1, '{}', $this->dept, $this->wf, 10, 1, 7, NULL, 0, 0)");
        $this->pdo->exec("INSERT INTO messenger_senders(account_id, address, user_id, created_at) VALUES(5, 'jane@example.org', 2, 0)");
        // The tickets the commands act against: two open for jane (101 the
        // most recently updated), one done, one archived, one assigned to
        // mark only, and one carrying mark's comment for /status.
        $this->pdo->exec("INSERT INTO tasks(id, title, status_id, workflow_id, created_by, created_at, updated_at) VALUES
            (100, 'Fix the login loop', 10, $this->wf, 4, 900, 1000),
            (101, 'Write the docs', 30, $this->wf, 4, 900, 2000),
            (102, 'Old done task', 20, $this->wf, 4, 900, 1500),
            (103, 'Someone else task', 10, $this->wf, 4, 900, 2500),
            (104, 'Archived task', 10, $this->wf, 4, 900, 3000),
            (105, 'Task with comment', 10, $this->wf, 4, 900, 1100)");
        $this->pdo->exec('UPDATE tasks SET archived_at = 3000 WHERE id = 104');
        $this->pdo->exec("INSERT INTO task_assignees(task_id, user_id) VALUES(100, 2), (101, 2), (102, 2), (104, 2), (105, 2)");
        $this->pdo->exec("INSERT INTO comments(task_id, user_id, body, created_at) VALUES(105, 4, 'Looks fine to me here.', 5000)");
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
            'sender' => 'jane@example.org',
            'subject' => 'Re: morning notes',
            'body' => '/help',
            'attachments' => [],
            'externalId' => '<cmd-1@example.org>',
            'originName' => 'Jane Doe',
            // #68: the email spoofing guard sits in front of the dispatch -
            // the command walks carry a passing Authentication-Results so
            // the gate's own refusal shapes are pinned by the dedicated
            // tests below, not by every transport test silently.
            'authResult' => 'mail.example.org; spf=pass smtp.mailfrom=example.org; dkim=none',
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

    private function answerOf(array $report, object $adapter, int $index = 0): array
    {
        $this->assertSame([], $report['errors'], json_encode($report));
        $this->assertSame(1, $report['commands'], 'the message counts as a command');
        /** @var array{recipient: string, subject: string, body: string} $sent */
        $sent = $adapter->sent[$index] ?? null;
        $this->assertNotNull($sent, 'an answer was sent');
        return $sent;
    }

    // --- the command set ---------------------------------------------------

    public function test_help_answers_the_five_command_list(): void
    {
        $fake = $this->adapter([$this->message()]);
        $report = $this->walk($this->message(), $fake);
        $answer = $this->answerOf($report, $fake);
        $this->assertSame('jane@example.org', $answer['recipient'], 'the answer rides the same account back to the sender');
        foreach (['/help', '/list', '/status', '/comment', '/new'] as $needle) {
            $this->assertStringContainsString($needle, $answer['body']);
        }
        $this->assertStringContainsString('admin command from jane@example.org: /help answered', $report['notes'][0]);
    }

    public function test_an_unknown_command_gets_the_help_text(): void
    {
        $fake = $this->adapter([$this->message(['body' => '/frobnicate all the things', 'externalId' => '<cmd-x@example.org>'])]);
        $this->walk($this->message(['body' => '/frobnicate all the things', 'externalId' => '<cmd-x@example.org>']), $fake);
        $this->assertStringContainsString('/help - this list', $fake->sent[0]['body']);
        // The bare "/" is the same unknown shape.
        $bare = $this->adapter([$this->message(['body' => '/', 'externalId' => '<cmd-y@example.org>'])]);
        $this->walk($this->message(['body' => '/', 'externalId' => '<cmd-y@example.org>']), $bare);
        $this->assertStringContainsString('/list - your open tasks', $bare->sent[0]['body']);
    }

    public function test_list_returns_the_users_open_assigned_tasks_latest_10(): void
    {
        $fake = $this->adapter([$this->message(['body' => '/list'])]);
        $report = $this->walk($this->message(['body' => '/list']), $fake);
        $answer = $this->answerOf($report, $fake);
        $this->assertStringContainsString('Your open tasks (latest 10):', $answer['body']);
        // Jane's open, non-archived tasks, latest update first; the done
        // (102), archived (104) and mark-only (103) tickets stay out.
        $this->assertStringContainsString('#101 Write the docs [IN REVIEW]', $answer['body']);
        $this->assertStringContainsString('#100 Fix the login loop [TODO]', $answer['body']);
        $this->assertStringContainsString('#105 Task with comment [TODO]', $answer['body']);
        $this->assertLessThan((int)strpos($answer['body'], '#100'), (int)strpos($answer['body'], '#101'), 'latest update first');
        $this->assertStringNotContainsString('Old done task', $answer['body']);
        $this->assertStringNotContainsString('Archived task', $answer['body']);
        $this->assertStringNotContainsString('Someone else task', $answer['body']);
    }

    public function test_status_reports_title_status_assignees_and_last_comment(): void
    {
        $fake = $this->adapter([$this->message(['body' => '/status 105'])]);
        $report = $this->walk($this->message(['body' => '/status 105']), $fake);
        $answer = $this->answerOf($report, $fake);
        $this->assertSame('[#105] Task with comment', $answer['subject'], 'ticket answers carry the [#N] token');
        $this->assertStringContainsString('Status: TODO', $answer['body']);
        $this->assertStringContainsString('Assignees: Jane Doe', $answer['body']);
        $this->assertStringContainsString('Last comment: Mark Sharp', $answer['body']);
        $this->assertStringContainsString('Looks fine to me here.', $answer['body']);

        // A task with no assignee and no comment answers the none shapes.
        $empty = $this->adapter([$this->message(['body' => '/status 103', 'externalId' => '<s0@example.org>'])]);
        $this->walk($this->message(['body' => '/status 103', 'externalId' => '<s0@example.org>']), $empty);
        $this->assertStringContainsString('Assignees: none', $empty->sent[0]['body']);
        $this->assertStringContainsString('Last comment: none', $empty->sent[0]['body']);
    }

    public function test_status_on_a_missing_or_unnumbered_task_answers_not_found_or_usage(): void
    {
        $fake = $this->adapter([
            $this->message(['body' => '/status 999', 'externalId' => '<s1@example.org>']),
            $this->message(['body' => '/status not-a-number', 'externalId' => '<s2@example.org>']),
        ]);
        $report = $this->walk($this->message(['body' => '/status 999', 'externalId' => '<s1@example.org>']), $fake);
        $this->assertStringContainsString('Task #999 not found.', $fake->sent[0]['body']);
        $report = $this->walk($this->message(['body' => '/status not-a-number', 'externalId' => '<s2@example.org>']), $fake);
        $this->assertStringContainsString('Usage: /status <id>', $fake->sent[1]['body']);
    }

    public function test_comment_adds_the_comment_as_the_mapped_user(): void
    {
        $fake = $this->adapter([$this->message(['body' => "/comment 105 Confirmed on my side\nwith details from the chat"])]);
        $report = $this->walk($this->message(['body' => "/comment 105 Confirmed on my side\nwith details from the chat"]), $fake);
        $answer = $this->answerOf($report, $fake);
        $this->assertSame('Comment added to #105.', $answer['body']);

        $comment = $this->pdo->query('SELECT user_id, body FROM comments WHERE task_id = 105 ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('2', (string)$comment['user_id'], 'the comment rides the mapped user');
        $this->assertSame("Confirmed on my side\nwith details from the chat", $comment['body'], 'the first-line text and the rest join');
        $history = $this->pdo->query("SELECT user_id, event, details FROM task_history WHERE task_id = 105 AND event = 'Comment added' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('2', (string)$history['user_id'], 'the history actor is the mapped user (no web session exists)');
        $this->assertStringContainsString('Confirmed on my side', (string)$history['details']);
    }

    public function test_a_command_comment_runs_the_same_reference_pass_as_the_web(): void
    {
        $fake = $this->adapter([$this->message(['body' => '/comment 100 related to #101, ping @Mark Sharp'])]);
        $this->walk($this->message(['body' => '/comment 100 related to #101, ping @Mark Sharp']), $fake);
        $link = $this->pdo->query("SELECT task_id, related_task_id, link_type FROM task_links WHERE task_id = 100 AND related_task_id = 101")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($link, 'the #280 task reference became a relates_to link');
        $this->assertSame('relates_to', (string)$link['link_type']);
        $ping = $this->pdo->query('SELECT user_id, event FROM notifications WHERE task_id = 100')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('4', (string)$ping['user_id'], 'the mention pings mark');
        $this->assertStringContainsString('Mentioned by Jane Doe', (string)$ping['event'], 'the event names the actor, not the mentioned user');
    }

    public function test_comment_refuses_a_missing_task_and_an_empty_text(): void
    {
        $fake = $this->adapter([
            $this->message(['body' => '/comment 999 hello', 'externalId' => '<c1@example.org>']),
            $this->message(['body' => '/comment 100', 'externalId' => '<c2@example.org>']),
        ]);
        $this->walk($this->message(['body' => '/comment 999 hello', 'externalId' => '<c1@example.org>']), $fake);
        $this->assertStringContainsString('Task #999 not found.', $fake->sent[0]['body']);
        $before = (int)$this->pdo->query('SELECT COUNT(*) FROM comments')->fetchColumn();
        $this->walk($this->message(['body' => '/comment 100', 'externalId' => '<c2@example.org>']), $fake);
        $this->assertSame($before, (int)$this->pdo->query('SELECT COUNT(*) FROM comments')->fetchColumn(), 'an id without text writes nothing');
        $this->assertStringContainsString('Comment cannot be empty.', $fake->sent[1]['body']);
    }

    public function test_new_creates_the_ticket_like_an_intake_message(): void
    {
        $fake = $this->adapter([$this->message(['body' => "/new The cron endpoint 500s\nsteps to reproduce follow"])]);
        $report = $this->walk($this->message(['body' => "/new The cron endpoint 500s\nsteps to reproduce follow"]), $fake);
        $answer = $this->answerOf($report, $fake);
        $this->assertMatchesRegularExpression('/^Ticket created as #\d+\.$/', $answer['body']);
        $id = (int)filter_var($answer['body'], FILTER_SANITIZE_NUMBER_INT);
        $task = $this->pdo->query('SELECT * FROM tasks WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('The cron endpoint 500s', (string)$task['title']);
        $this->assertSame('steps to reproduce follow', (string)$task['description'], 'the rest of the body is the description');
        $this->assertSame('10', (string)$task['status_id'], 'the account start status');
        $this->assertSame((string)$this->wf, (string)$task['workflow_id'], 'the account workflow');
        $this->assertSame('tt7', (string)$task['ticket_type'], "the account's default ticket type");
        $this->assertSame('2', (string)$task['created_by'], 'the ticket rides the mapped user');
        $this->assertSame('', (string)$task['origin_recipient'], 'no origin triple - a command ticket is not a requester ticket');
        $this->assertSame('', (string)$task['origin_account_id'], 'no origin account either');
        $history = $this->pdo->query("SELECT user_id, event, details FROM task_history WHERE task_id = $id AND event = 'Task created'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('2', (string)$history['user_id']);
        $this->assertStringContainsString('via /new on bugs@example.com', (string)$history['details']);
    }

    public function test_new_on_a_commands_only_account_falls_back_to_the_classic_default(): void
    {
        $account = $this->account(['accept_outsiders' => 0, 'workflow_id' => 0, 'start_status_id' => 0, 'default_ticket_type_id' => 0]);
        $message = $this->message(['body' => '/new Scratch the idea', 'externalId' => '<n2@example.org>']);
        $fake = $this->adapter([$message]);
        $this->walk($message, $fake, $account);
        $id = (int)filter_var($fake->sent[0]['body'], FILTER_SANITIZE_NUMBER_INT);
        $task = $this->pdo->query('SELECT * FROM tasks WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        // The classic default is the first non-done status of the board,
        // whichever id the seed gave it - the query the create form runs.
        $expected = (string)$this->pdo->query('SELECT id FROM statuses WHERE is_done=0 ORDER BY sort_order,id LIMIT 1')->fetchColumn();
        $this->assertSame($expected, (string)$task['status_id'], 'the first non-done status');
        $this->assertSame('0', (string)(int)$this->pdo->query('SELECT is_done FROM statuses WHERE id = ' . $task['status_id'])->fetchColumn(), 'that default is an open status');
        $this->assertSame('', (string)$task['workflow_id'], 'classic board - no workflow');
        $this->assertSame('', (string)$task['ticket_type'], 'no default type without one');
    }

    public function test_new_without_a_title_answers_the_usage(): void
    {
        $fake = $this->adapter([$this->message(['body' => '/new'])]);
        $this->walk($this->message(['body' => '/new']), $fake);
        $this->assertStringContainsString('Usage: /new <title>', $fake->sent[0]['body']);
        $this->assertSame(6, (int)$this->pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn(), 'no ticket was created');
    }

    // --- the refusals and the failure posture ------------------------------

    public function test_a_dangling_sender_mapping_refuses_the_commands(): void
    {
        $this->pdo->exec("INSERT INTO messenger_senders(account_id, address, user_id, created_at) VALUES(5, 'ghost@example.org', NULL, 0)");
        $fake = $this->adapter([$this->message(['sender' => 'ghost@example.org', 'body' => '/comment 105 sabotage', 'externalId' => '<g1@example.org>'])]);
        $report = $this->walk($this->message(['sender' => 'ghost@example.org', 'body' => '/comment 105 sabotage', 'externalId' => '<g1@example.org>']), $fake);
        $this->assertStringContainsString('not mapped to a board user', $fake->sent[0]['body']);
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM comments')->fetchColumn(), 'nothing was written (the fixture carries one comment)');
        $this->assertSame([], $report['errors']);
    }

    public function test_a_failed_answer_send_is_reported_while_the_side_effect_stays(): void
    {
        $fake = $this->adapter([$this->message(['body' => '/comment 105 the send dies after this'])], sendResult: false);
        $report = $this->walk($this->message(['body' => '/comment 105 the send dies after this']), $fake);
        $this->assertSame(2, (int)$this->pdo->query('SELECT COUNT(*) FROM comments')->fetchColumn(), 'the command itself landed (fixture comment + the new one)');
        $this->assertCount(1, $report['errors'], json_encode($report));
        $this->assertStringContainsString('command answer send failed', $report['errors'][0]);
        $this->assertSame(1, count($fake->sent), 'exactly one send attempt - the failure is not retried');
    }

    // --- the transports ----------------------------------------------------

    public function test_email_and_telegram_shapes_get_the_same_answers(): void
    {
        // Email: the command is the FIRST body line, later lines are content.
        $emailFake = $this->adapter([$this->message(['body' => "/status 100\nfooter text is not part of the command"])]);
        $emailReport = $this->walk($this->message(['body' => "/status 100\nfooter text is not part of the command"]), $emailFake);
        $this->assertSame(['#100 Fix the login loop', 'Status: TODO'], [
            trim(explode("\n", $emailFake->sent[0]['body'])[0]),
            trim(explode("\n", $emailFake->sent[0]['body'])[1]),
        ], 'the email answer leads with the ticket line and the status line');
        $this->assertSame([], $emailReport['errors']);

        // Telegram: the plain one-line command shape, numeric outbound id.
        $telegramFake = $this->adapter([$this->message(['body' => '/status 100', 'externalId' => '424242'])], outboundId: '998877');
        $telegramReport = $this->walk($this->message(['body' => '/status 100', 'externalId' => '424242']), $telegramFake);
        $this->assertSame($emailFake->sent[0]['body'], $telegramFake->sent[0]['body'], 'the transports answer identically');
        $this->assertSame([], $telegramReport['errors']);
    }

    // --- the email spoofing guard (#68, v4 item 14, section 10) ------------

    /** The Authentication-Results parser shapes: pass / fail / missing. */
    public function test_the_auth_parser_answers_pass_only_on_an_spf_or_dkim_pass(): void
    {
        // The pass shapes: either mechanism, case-insensitive, with dmarc noise.
        $this->assertTrue(tb_connector_email_auth_pass('mail.example.org; spf=pass smtp.mailfrom=example.org'), 'spf=pass passes');
        $this->assertTrue(tb_connector_email_auth_pass('mail.example.org; spf=fail smtp.mailfrom=attacker.test; dkim=pass header.d=example.org'), 'dkim=pass passes while spf fails (the forwarding shape)');
        $this->assertTrue(tb_connector_email_auth_pass('MAIL.EXAMPLE.ORG; SPF=PASS; DKIM=PASS; dmarc=pass'), 'the parser is case-insensitive');
        // The refusal shapes: no fail-open anywhere.
        $this->assertFalse(tb_connector_email_auth_pass(''), 'a missing header refuses (AC2)');
        $this->assertFalse(tb_connector_email_auth_pass('mail.example.org; spf=fail smtp.mailfrom=attacker.test; dkim=fail header.d=attacker.test'), 'both mechanisms failing refuses');
        $this->assertFalse(tb_connector_email_auth_pass('mail.example.org; spf=softfail; dkim=none'), 'softfail/none refuse');
        $this->assertFalse(tb_connector_email_auth_pass('junk header without any mechanism token'), 'a junk header refuses');
        $this->assertFalse(tb_connector_email_auth_pass('mail.example.org; dmarc=pass'), 'dmarc alone is not the section 10 pass');
        // The mechanism token boundary: spfresult= is not spf=.
        $this->assertFalse(tb_connector_email_auth_pass('mail.example.org; spfresult=pass; dkimresult=none'), 'a lookalike token does not match');
    }

    public function test_a_spoofed_email_command_is_treated_as_an_outsider_message(): void
    {
        // The mapped sender's command WITHOUT a passing header: no dispatch,
        // no command count - the message re-classifies as an outsider (the
        // intake account takes it as an intake ticket created by the
        // connector user, the origin triple still names the sender) and the
        // refusal is logged on the report (AC2).
        $fake = $this->adapter([$this->message(['body' => '/new The cron endpoint 500s\nsteps follow', 'authResult' => ''])]);
        $report = $this->walk($this->message(['body' => '/new The cron endpoint 500s\nsteps follow', 'authResult' => '']));
        $this->assertSame(0, $report['commands'], 'no command dispatch happened');
        $this->assertCount(1, $report['tickets'], 'the message lands as an outsider intake');
        $taskId = (int)$report['tickets'][0];
        $task = $this->pdo->query('SELECT * FROM tasks WHERE id = ' . $taskId)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('3', (string)$task['created_by'], 'the outsider intake creates as the connector user, never as the mapped admin');
        $this->assertSame('jane@example.org', (string)$task['origin_recipient'], 'the origin triple names the actual sender');
        $this->assertStringContainsString('command refused (#68)', $report['notes'][0], 'the refusal is logged');
        $this->assertSame(0, count($fake->sent), 'no answer goes out for a refused command');
    }

    public function test_an_authenticated_email_command_dispatches_normally(): void
    {
        $fake = $this->adapter([$this->message(['body' => '/list'])]);
        $report = $this->walk($this->message(['body' => '/list']), $fake);
        $this->assertSame(1, $report['commands'], 'the spf=pass header dispatches the command');
        $this->assertSame([], $report['tickets'], 'no intake ticket');
        $this->assertCount(1, $fake->sent, 'the answer rides the same account');
        $this->assertSame([], $report['errors']);
    }

    public function test_a_telegram_command_is_trusted_without_any_auth_header(): void
    {
        // Telegram chat ids are trusted (no change) - the gate is scoped to
        // the email adapter, so a telegram command with NO authResult
        // dispatches exactly as before #68.
        $telegram = $this->account(['adapter' => 'telegram']);
        $fake = $this->adapter([$this->message(['body' => '/list', 'externalId' => '424242', 'authResult' => ''])], outboundId: '998877');
        $report = $this->walk($this->message(['body' => '/list', 'externalId' => '424242', 'authResult' => '']), $fake, $telegram);
        $this->assertSame(1, $report['commands'], 'the telegram command dispatches without any auth header');
        $this->assertCount(1, $fake->sent, 'the answer rides the bot');
        $this->assertSame([], $report['errors']);
    }
}
