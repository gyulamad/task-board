<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Blocked-account enforcement (#15): tb_session_user() carries the session
 * epoch, tb_account_state_ok() answers the per-request verdict, and the
 * schema self-heal adds the users columns to a legacy board.
 */
final class BlockAccountStateTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $dbFile = '';

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) session_start();
        $_SESSION = [];
        $this->dbFile = sys_get_temp_dir() . '/tb-block-' . getmypid() . '-' . random_int(1000, 9999) . '.sqlite';
        $this->pdo = new PDO('sqlite:' . $this->dbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        // A LEGACY users table (pre-#15): no blocked, no sess_epoch.
        $this->pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT, role TEXT DEFAULT \'user\')');
        $this->pdo->exec("INSERT INTO users(id, username, role) VALUES(1, 'admin', 'admin'), (2, 'worker', 'user')");
        // Minimal stubs for the other tables tb_migrate_schema scans.
        $this->pdo->exec('CREATE TABLE tasks (id INTEGER PRIMARY KEY AUTOINCREMENT, parent_id INTEGER, complexity INTEGER DEFAULT 1, schedule_period TEXT, workflow_id INTEGER, department_id INTEGER, sort_order INTEGER DEFAULT 0)');
        $this->pdo->exec('CREATE TABLE workflows (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, department_id INTEGER)');
        $this->pdo->exec("INSERT INTO workflows(id, name, department_id) VALUES(1, 'Default', 0)");
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
        @unlink($this->dbFile);
        $_SESSION = [];
    }

    private function setSessionUser(array $u): void
    {
        $_SESSION['user'] = $u;
    }

    public function test_session_payload_carries_the_epoch(): void
    {
        $payload = tb_session_user(['id' => '7', 'username' => 'root', 'display_name' => 'Root', 'role' => 'admin', 'theme' => 'dark', 'sess_epoch' => '3']);
        $this->assertSame(3, $payload['sess_epoch'], 'the epoch the session opened with travels in the session');
        $legacy = tb_session_user(['id' => '7', 'username' => 'root', 'display_name' => 'Root', 'role' => 'admin']);
        $this->assertSame(0, $legacy['sess_epoch'], 'rows predating the column default to epoch 0');
    }

    public function test_anonymous_requests_carry_no_account_state(): void
    {
        $_SESSION = [];
        $this->assertTrue(tb_account_state_ok($this->pdo));
    }

    public function test_unblocked_matching_epoch_is_ok(): void
    {
        $this->pdo->exec('ALTER TABLE users ADD COLUMN blocked INTEGER NOT NULL DEFAULT 0'); $this->pdo->exec('ALTER TABLE users ADD COLUMN sess_epoch INTEGER NOT NULL DEFAULT 0');
        $this->setSessionUser(['id' => 2, 'sess_epoch' => 0]);
        $this->assertTrue(tb_account_state_ok($this->pdo));
    }

    public function test_blocked_account_fails_the_check(): void
    {
        $this->pdo->exec('ALTER TABLE users ADD COLUMN blocked INTEGER NOT NULL DEFAULT 0'); $this->pdo->exec('ALTER TABLE users ADD COLUMN sess_epoch INTEGER NOT NULL DEFAULT 0');
        $this->pdo->exec('UPDATE users SET blocked=1 WHERE id=2');
        $this->setSessionUser(['id' => 2, 'sess_epoch' => 0]);
        $this->assertFalse(tb_account_state_ok($this->pdo), 'a blocked account is out regardless of the epoch');
    }

    public function test_stale_epoch_fails_the_check(): void
    {
        $this->pdo->exec('ALTER TABLE users ADD COLUMN blocked INTEGER NOT NULL DEFAULT 0'); $this->pdo->exec('ALTER TABLE users ADD COLUMN sess_epoch INTEGER NOT NULL DEFAULT 0');
        $this->pdo->exec('UPDATE users SET sess_epoch=4 WHERE id=2');
        $this->setSessionUser(['id' => 2, 'sess_epoch' => 0]);
        $this->assertFalse(tb_account_state_ok($this->pdo), 'a session opened before the bump is dead');
        $this->setSessionUser(['id' => 2, 'sess_epoch' => 4]);
        $this->assertTrue(tb_account_state_ok($this->pdo), 'a session opened after the bump survives');
    }

    public function test_missing_account_row_fails_the_check(): void
    {
        $this->pdo->exec('ALTER TABLE users ADD COLUMN blocked INTEGER NOT NULL DEFAULT 0'); $this->pdo->exec('ALTER TABLE users ADD COLUMN sess_epoch INTEGER NOT NULL DEFAULT 0');
        $this->setSessionUser(['id' => 99, 'sess_epoch' => 0]);
        $this->assertFalse(tb_account_state_ok($this->pdo), 'a session without an account row is dead');
    }
}
