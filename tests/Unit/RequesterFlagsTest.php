<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PDO;
use TaskBoard\Tests\Support\Schema;

/** #65 (v4 item 10): the requester display helpers - connector detection,
 * the NULL-safe origin parts, the escaped requester line and the form-flag
 * guard that keeps a crafted checkbox powerless on a plain ticket. */
final class RequesterFlagsTest extends TestCase
{
    private PDO $pdo;
    private string $dbFile;

    protected function setUp(): void
    {
        $this->dbFile = sys_get_temp_dir() . '/task-board-65-requester-' . getmypid() . '-' . uniqid() . '.sqlite';
        Schema::createSqlite($this->dbFile);
        $this->pdo = new PDO('sqlite:' . $this->dbFile);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    protected function tearDown(): void
    {
        unset($this->pdo);
        @unlink($this->dbFile);
    }

    /** A connector account + two tasks: one with the inbound origin, one plain. */
    private function seedTasks(): array
    {
        $this->pdo->exec("INSERT INTO messenger_accounts(name,adapter,enabled,credentials,created_at,updated_at) VALUES('bugs@example.com','email',1,'{}',0,0)");
        $accountId = (int)$this->pdo->query("SELECT id FROM messenger_accounts WHERE name='bugs@example.com'")->fetchColumn();
        $this->pdo->exec("INSERT INTO statuses(name,sort_order) VALUES('Start',1)");
        $statusId = (int)$this->pdo->query("SELECT id FROM statuses WHERE name='Start'")->fetchColumn();
        $now = 1700000000;
        $ins = $this->pdo->prepare('INSERT INTO tasks(title,description,status_id,origin_account_id,origin_recipient,origin_name,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)');
        $ins->execute(['From outside', 'connector ticket', $statusId, $accountId, 'bugs@example.com', 'Outside Radek', $now, $now]);
        $connector = (int)$this->pdo->lastInsertId();
        $ins = $this->pdo->prepare('INSERT INTO tasks(title,description,status_id,created_at,updated_at) VALUES(?,?,?,?,?)');
        $ins->execute(['Plain board task', 'staff-made', $statusId, $now, $now]);
        $plain = (int)$this->pdo->lastInsertId();
        return [$connector, $plain, $accountId];
    }

    private function taskRow(int $id): array
    {
        $s = $this->pdo->prepare('SELECT * FROM tasks WHERE id=?');
        $s->execute([$id]);
        return (array)$s->fetch();
    }

    public function test_connector_detection_rides_the_origin_account(): void
    {
        [$connector, $plain] = $this->seedTasks();
        $this->assertTrue(task_is_connector($this->taskRow($connector)));
        $this->assertFalse(task_is_connector($this->taskRow($plain)));
    }

    public function test_the_requester_parts_carry_account_recipient_and_name(): void
    {
        [$connector, $plain, $accountId] = $this->seedTasks();
        $parts = tb_task_requester($this->pdo, $this->taskRow($connector));
        $this->assertSame('bugs@example.com', $parts['account']);
        $this->assertSame('bugs@example.com', $parts['recipient']);
        $this->assertSame('Outside Radek', $parts['name']);
        // A plain ticket answers empty parts, never an account lookup.
        $plainParts = tb_task_requester($this->pdo, $this->taskRow($plain));
        $this->assertNull($plainParts['account']);
        $this->assertSame('', $plainParts['recipient']);
        $this->assertSame('', $plainParts['name']);
    }

    public function test_a_deleted_account_keeps_the_address_and_the_name(): void
    {
        [$connector, , $accountId] = $this->seedTasks();
        // The FK discipline: deleting the account neutralizes the link, the
        // stored origin fields stay readable.
        $this->pdo->exec('DELETE FROM messenger_accounts WHERE id=' . $accountId);
        $parts = tb_task_requester($this->pdo, $this->taskRow($connector));
        $this->assertNull($parts['account']);
        $this->assertSame('bugs@example.com', $parts['recipient']);
        $this->assertSame('Outside Radek', $parts['name']);
        $html = tb_requester_line_html($this->pdo, $this->taskRow($connector));
        $this->assertStringContainsString('via a deleted account', $html);
    }

    public function test_the_requester_line_renders_escaped_or_not_at_all(): void
    {
        [$connector, $plain, $accountId] = $this->seedTasks();
        // Untrusted inbound content: the origin fields render escaped.
        $this->pdo->prepare('UPDATE tasks SET origin_name=?, origin_recipient=? WHERE id=?')
            ->execute(['<script>alert(1)</script>', 'in@valid.example', $connector]);
        $html = tb_requester_line_html($this->pdo, $this->taskRow($connector));
        $this->assertStringNotContainsString('<script>', $html, 'The requester name is escaped on output.');
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('in@valid.example', $html);
        $this->assertStringContainsString('via bugs@example.com', $html);
        // A plain ticket renders no requester line at all.
        $this->assertSame('', tb_requester_line_html($this->pdo, $this->taskRow($plain)));
    }

    public function test_an_unnamed_requester_gets_the_placeholder(): void
    {
        [$connector] = $this->seedTasks();
        $this->pdo->prepare('UPDATE tasks SET origin_name=NULL WHERE id=?')->execute([$connector]);
        $html = tb_requester_line_html($this->pdo, $this->taskRow($connector));
        $this->assertStringContainsString('(unnamed requester)', $html);
    }

    public function test_the_form_flag_is_powerless_on_a_plain_ticket(): void
    {
        [$connector, $plain] = $this->seedTasks();
        $_POST['send_to_requester'] = '1';
        try {
            $this->assertSame(1, tb_requester_send_flag($this->taskRow($connector)), 'The checkbox flags connector content.');
            $this->assertSame(0, tb_requester_send_flag($this->taskRow($plain)), 'A crafted checkbox on a plain ticket stores plain content.');
            unset($_POST['send_to_requester']);
            $this->assertSame(0, tb_requester_send_flag($this->taskRow($connector)), 'No checkbox, no flag - the default stays plain.');
        } finally {
            unset($_POST['send_to_requester']);
        }
    }
}
