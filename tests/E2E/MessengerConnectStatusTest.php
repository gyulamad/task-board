<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/** #70 (v4 item 16): the admin connection test + the status block on the
 * messenger account pages, end to end: the never-tested state, a real
 * connect() failure recorded without secrets, the OK display, the 403 gate
 * and the list-page column. */
final class MessengerConnectStatusTest extends E2eTestCase
{
    private int $accountId = 0;

    /** An email account pointed at a refused socket - connect() fails fast
     * with a real adapter, no network and no mock at the page level. */
    private function seedAccount(string $credentials): void
    {
        $this->adminSession();
        TestServer::pdo()->prepare('INSERT INTO messenger_accounts(name,adapter,enabled,credentials,created_at,updated_at) VALUES(?,?,?,?,?,?)')
            ->execute(['bugs@example.com', 'email', 1, $credentials, 0, 0]);
        $this->accountId = (int)TestServer::pdo()->query("SELECT id FROM messenger_accounts WHERE name='bugs@example.com'")->fetchColumn();
    }

    private function nonAdminSession(): AppSession
    {
        $admin = $this->adminSession();
        $admin->post('/?page=user_new', [
            'action' => 'add_user', 'id' => '0', 'username' => 'staffer',
            'password' => 'StaffPass1234', 'display_name' => 'Staffer', 'role' => 'user',
        ]);
        return new AppSession('staffer', 'StaffPass1234');
    }

    public function test_a_fresh_account_shows_never_tested_and_never_polled(): void
    {
        $this->seedAccount('{"imap_host":"127.0.0.1","imap_port":1,"imap_user":"bugs@example.com","imap_password":"s3cret-hunter2"}');
        $admin = $this->adminSession();
        $page = $admin->get('/?page=messenger_edit&id=' . $this->accountId);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('Connection status'), 'The status block renders on the edit page.');
        $this->assertTrue($page->contains('never tested'), 'A fresh account was never tested.');
        $this->assertTrue($page->contains('never polled'), 'A fresh account was never polled.');
        $this->assertTrue($page->contains('Test connection'), 'The test action renders.');
    }

    public function test_the_connection_test_records_a_failure_without_secrets(): void
    {
        $this->seedAccount('{"imap_host":"127.0.0.1","imap_port":1,"imap_user":"bugs@example.com","imap_password":"s3cret-hunter2"}');
        $admin = $this->adminSession();
        $run = $admin->post('/?page=messenger_edit&id=' . $this->accountId, [
            'action' => 'test_messenger_connection', 'id' => (string)$this->accountId,
        ]);
        $this->assertSame(302, $run->status, 'The test redirects back to the account.');
        $row = TestServer::pdo()->query('SELECT last_connect_ok, last_connect_at FROM messenger_accounts WHERE id=' . $this->accountId)->fetch();
        $this->assertSame(0, (int)$row['last_connect_ok'], 'The refused socket records a failure.');
        $this->assertGreaterThan(0, (int)$row['last_connect_at'], 'The failure stamps its time.');
        $page = $admin->get('/?page=messenger_edit&id=' . $this->accountId);
        $this->assertTrue($page->contains('text-bg-danger'), 'The FAILED badge renders.');
        $this->assertTrue($page->contains('Connection test FAILED'), 'The flash names the failure.');
        $this->assertFalse($page->contains('s3cret-hunter2'), 'The stored password never renders.');
        // The list page carries the same state, compact.
        $list = $admin->get('/?page=messenger');
        $this->assertSame(200, $list->status);
        $this->assertTrue($list->contains('text-bg-danger'), 'The list page shows the failure badge.');
        $this->assertFalse($list->contains('s3cret-hunter2'), 'No secret on the list page either.');
    }

    public function test_the_status_block_shows_a_recorded_ok(): void
    {
        $this->seedAccount('{"imap_host":"127.0.0.1","imap_port":1,"imap_user":"bugs@example.com","imap_password":"x"}');
        TestServer::pdo()->prepare('UPDATE messenger_accounts SET last_connect_ok=1, last_connect_at=?, last_poll_at=? WHERE id=?')
            ->execute([time() - 3600, time() - 1800, $this->accountId]);
        $admin = $this->adminSession();
        $page = $admin->get('/?page=messenger_edit&id=' . $this->accountId);
        $this->assertTrue($page->contains('text-bg-success'), 'The OK badge renders.');
        $this->assertTrue($page->contains('Last poll:'), 'The last poll line renders.');
        $list = $admin->get('/?page=messenger');
        $this->assertTrue($list->contains('text-bg-success'), 'The list page shows the OK badge.');
        $this->assertTrue($list->contains('polled'), 'The list page shows the poll time.');
    }

    public function test_the_connection_test_is_admin_gated(): void
    {
        $this->seedAccount('{"imap_host":"127.0.0.1","imap_port":1,"imap_user":"u","imap_password":"p"}');
        $staff = $this->nonAdminSession();
        $page = $staff->get('/?page=messenger_edit&id=' . $this->accountId);
        $this->assertSame(403, $page->status, 'The messenger pages stay 403 direct for non-admins (the #20 UAT precedent).');
        $post = $staff->post('/?page=messenger_edit&id=' . $this->accountId, [
            'action' => 'test_messenger_connection', 'id' => (string)$this->accountId,
        ]);
        $this->assertSame(403, $post->status, 'The direct POST is refused too.');
        $row = TestServer::pdo()->query('SELECT last_connect_ok FROM messenger_accounts WHERE id=' . $this->accountId)->fetch();
        $this->assertNull($row['last_connect_ok'], 'The refused run stores nothing.');
    }

    public function test_an_unknown_adapter_type_refuses_the_test(): void
    {
        $this->adminSession();
        TestServer::pdo()->prepare('INSERT INTO messenger_accounts(name,adapter,enabled,credentials,created_at,updated_at) VALUES(?,?,?,?,?,?)')
            ->execute(['smoke@example.com', 'smoke-signals', 1, '{}', 0, 0]);
        $accountId = (int)TestServer::pdo()->query("SELECT id FROM messenger_accounts WHERE name='smoke@example.com'")->fetchColumn();
        $admin = $this->adminSession();
        $refused = $admin->post('/?page=messenger_edit&id=' . $accountId, [
            'action' => 'test_messenger_connection', 'id' => (string)$accountId,
        ]);
        $this->assertSame(200, $refused->status, 'The refusal renders the error page.');
        $this->assertTrue($refused->contains('unknown adapter type'), 'The refusal names the unknown type.');
        $row = TestServer::pdo()->query('SELECT last_connect_ok FROM messenger_accounts WHERE id=' . $accountId)->fetch();
        $this->assertNull($row['last_connect_ok'], 'The refused test stores nothing.');
    }
}
