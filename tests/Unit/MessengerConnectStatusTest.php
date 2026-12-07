<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use EmailAdapter;
use TelegramAdapter;
use TaskBoard\Tests\Support\Schema;

/** #70 (v4 item 16): the adapter factory and the secret-scrubbed failure
 * reason the connection test surfaces. */
final class MessengerConnectStatusTest extends TestCase
{
    private PDO $pdo;
    private string $dbFile;

    protected function setUp(): void
    {
        $this->dbFile = sys_get_temp_dir() . '/task-board-70-connect-' . getmypid() . '-' . uniqid() . '.sqlite';
        Schema::createSqlite($this->dbFile);
        $this->pdo = new PDO('sqlite:' . $this->dbFile);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    protected function tearDown(): void
    {
        unset($this->pdo);
        @unlink($this->dbFile);
    }

    public function test_the_factory_resolves_the_registered_adapter_types(): void
    {
        $email = tb_messenger_adapter_for(['adapter' => 'email', 'credentials' => '{"imap_host":"m.example","imap_port":993,"imap_user":"u","imap_password":"p"}']);
        $this->assertInstanceOf(EmailAdapter::class, $email);
        $telegram = tb_messenger_adapter_for(['adapter' => 'telegram', 'credentials' => '{"bot_token":"123:abc"}']);
        $this->assertInstanceOf(TelegramAdapter::class, $telegram);
        $this->assertNull(tb_messenger_adapter_for(['adapter' => 'smoke-signals', 'credentials' => '{}']), 'An unknown adapter type refuses instead of guessing.');
        $this->assertNull(tb_messenger_adapter_for([]), 'A missing adapter type refuses too.');
    }

    public function test_the_failure_reason_scrubs_credential_values(): void
    {
        $adapter = new EmailAdapter([]);
        $secret = 's3cret-hunter2';
        $r = new ReflectionProperty($adapter, 'lastError');
        $r->setValue($adapter, 'IMAP login failed: [' . $secret . '] invalid credentials');
        $reason = tb_messenger_connect_failure($adapter, ['imap_password' => $secret, 'imap_user' => 'bugs@example.com']);
        $this->assertStringNotContainsString($secret, $reason, 'The password byte never reaches the output.');
        $this->assertStringContainsString('***', $reason, 'The scrubbed slot is visible.');
        $this->assertStringContainsString('IMAP login failed', $reason, 'The reason still names the failure.');
    }

    public function test_the_failure_reason_falls_back_without_a_reported_error(): void
    {
        $adapter = new EmailAdapter([]);
        $reason = tb_messenger_connect_failure($adapter, ['imap_password' => 'x']);
        $this->assertStringContainsString('no reason', $reason, 'An adapter without a reported error still answers a line.');
    }

    public function test_the_connect_status_columns_exist_on_the_account(): void
    {
        $cols = array_column($this->pdo->query('PRAGMA table_info(messenger_accounts)')->fetchAll(), 'name');
        $this->assertContains('last_connect_at', $cols, 'The connection test stamps the time.');
        $this->assertContains('last_connect_ok', $cols, 'The connection test stamps the verdict.');
        $this->assertContains('last_poll_at', $cols, 'The poll controller (#69) stamps the poll time.');
    }
}
