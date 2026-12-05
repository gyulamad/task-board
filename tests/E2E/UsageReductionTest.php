<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\TestServer;

/**
 * Hosting usage: with the default settings the schema self-heal runs only when
 * needed, polls are slower and they stay out of the activity log. The shared
 * test config switches these off, so each test here runs with them removed.
 */
final class UsageReductionTest extends E2eTestCase
{
    private ?string $savedConfig = null;

    protected function setUp(): void
    {
        parent::setUp();
        $file = TestServer::docRoot() . '/config.php';
        $this->savedConfig = (string)file_get_contents($file);
        file_put_contents($file, (string)preg_replace("/\s*'(schema_check_every_request|poll_seconds|log_poll_requests)'\s*=>\s*\w+,?/", '', $this->savedConfig));
    }

    protected function tearDown(): void
    {
        file_put_contents(TestServer::docRoot() . '/config.php', (string)$this->savedConfig);
        parent::tearDown();
    }

    public function test_the_schema_is_checked_again_only_when_the_stamp_is_missing_or_old(): void
    {
        $admin = $this->adminSession();
        $pdo = TestServer::pdo();
        $admin->get('/?page=tasks');
        $stamp = fn() => $pdo->query("SELECT value FROM app_settings WHERE name='schema_stamp'")->fetchColumn();
        $this->assertSame(32, strlen((string)$stamp()));
        $columns = fn(): bool => $this->tableReadable('user_list_views');

        $pdo->exec('DROP TABLE user_list_views');
        $admin->get('/?page=admin');
        $this->assertFalse($columns(), 'A current stamp skips the self-heal.');

        $pdo->exec("UPDATE app_settings SET value='old' WHERE name='schema_stamp'");
        $admin->get('/?page=admin');
        $this->assertTrue($columns(), 'An old stamp runs the self-heal.');
        $this->assertSame(32, strlen((string)$stamp()));
    }

    public function test_default_pages_poll_every_minute(): void
    {
        $page = $this->adminSession()->get('/?page=kanban');
        $this->assertTrue($page->contains('setInterval(tick,60000)'));
        $this->assertTrue($page->contains('data-tb-refresh="60"'));
        $this->assertTrue($page->contains('window.tbPollIdle=function'));
    }

    public function test_polls_are_not_written_to_the_activity_log(): void
    {
        $admin = $this->adminSession();
        $pdo = TestServer::pdo();
        $count = fn(): int => (int)$pdo->query('SELECT COUNT(*) FROM activities')->fetchColumn();
        $admin->get('/?page=tasks');
        $before = $count();
        $admin->get('/?page=badges');
        $admin->http->getWithHeaders('/?page=kanban', ['X-TB-List-Refresh: 1']);
        $this->assertSame($before, $count());
        $admin->get('/?page=kanban');
        $this->assertSame($before + 1, $count());
    }

    public function test_an_administrator_saves_the_usage_settings(): void
    {
        $admin = $this->adminSession();
        $this->assertTrue($admin->get('/?page=settings')->contains('name="poll_seconds" min="0" max="3600" required value="60"'));

        $admin->post('/?page=settings', ['action' => 'save_usage_settings', 'poll_seconds' => '120', 'poll_idle_minutes' => '3', 'log_poll_requests' => '1']);
        $page = $admin->get('/?page=kanban');
        $this->assertTrue($page->contains('setInterval(tick,120000)'));
        $this->assertTrue($page->contains('var limit=180000'));
        $count = fn(): int => (int)TestServer::pdo()->query('SELECT COUNT(*) FROM activities')->fetchColumn();
        $before = $count();
        $admin->get('/?page=badges');
        $this->assertSame($before + 1, $count(), 'Poll logging was switched on.');

        $admin->post('/?page=settings', ['action' => 'save_usage_settings', 'poll_seconds' => '0', 'poll_idle_minutes' => '0']);
        $page = $admin->get('/?page=kanban');
        $this->assertFalse($page->contains('setInterval(tick,120000)'));
        $this->assertTrue($page->contains('data-tb-refresh="0"'));

        $admin->post('/?page=settings', ['action' => 'save_usage_settings', 'poll_seconds' => '2', 'poll_idle_minutes' => '3']);
        $this->assertTrue($admin->get('/?page=settings')->contains('name="poll_seconds" min="0" max="3600" required value="0"'), 'An out of range value is refused.');
    }

    public function test_other_users_cannot_see_or_change_the_usage_settings(): void
    {
        $this->adminSession();
        TestServer::pdo()->prepare('INSERT INTO users(username,display_name,password_hash,role,created_at) VALUES(?,?,?,?,?)')
            ->execute(['bob', 'Bob', password_hash('BobPass1234', PASSWORD_DEFAULT), 'user', time()]);
        $bob = new \TaskBoard\Tests\Support\AppSession('bob', 'BobPass1234');
        $this->assertFalse($bob->get('/?page=settings')->contains('save_usage_settings'));
        $bob->post('/?page=settings', ['action' => 'save_usage_settings', 'poll_seconds' => '5', 'poll_idle_minutes' => '0']);
        $this->assertFalse(TestServer::pdo()->query("SELECT value FROM app_settings WHERE name='usage_settings'")->fetchColumn());
    }

    private function tableReadable(string $table): bool
    {
        try {
            TestServer::pdo()->query('SELECT 1 FROM ' . $table)->closeCursor();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
