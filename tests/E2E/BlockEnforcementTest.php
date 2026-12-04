<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Block enforcement (#15, parent #14): a blocked account cannot sign in, its
 * live sessions die on the very next request, unblocking restores access,
 * and the guards answer with visible reasons. Enforcement lands here; the
 * row UI lands with #16.
 */
final class BlockEnforcementTest extends E2eTestCase
{
    /** Creates a user through the real Users page and returns their id. */
    private function createUser(AppSession $admin, string $username, string $role = 'user'): int
    {
        $admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => $username,
            'display_name' => ucfirst($username) . ' Name',
            'password' => $username . 'Pass12345',
            'role' => $role,
        ]);
        return (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='" . $username . "'")->fetchColumn();
    }

    public function test_blocked_user_session_dies_and_signin_is_rejected_until_unblock(): void
    {
        $admin = $this->adminSession();
        $id = $this->createUser($admin, 'blockme');

        // The user signs in and works: a normal request answers 200.
        $worker = new AppSession('blockme', 'blockmePass12345');
        $this->assertSame(200, $worker->get('/?page=signout_status')->status, 'The fresh session works before the block.');

        // Admin blocks the account. The action returns to the Users page.
        $response = $admin->post('/?page=users', ['action' => 'block_user', 'id' => (string)$id]);
        $this->assertSame(302, $response->status, 'The block action redirects with its flash.');

        // The user's very next request is thrown out: the session is dead
        // (the epoch no longer matches), landing on the login page.
        $after = $worker->get('/?page=signout_status');
        $this->assertSame(302, $after->status, 'The blocked session is terminated on the next request.');
        $this->assertStringContainsString('page=login', (string)($after->header('Location') ?? ''), 'The dead session lands on the login page.');

        // A fresh sign-in attempt answers with the plain block message and
        // still opens no session.
        $retry = new AppSession();
        $attempt = $retry->login('blockme', 'blockmePass12345');
        $this->assertTrue($attempt->contains('Your account is blocked. Contact an administrator.'), 'The sign-in does not name the block.');
        $this->assertSame(302, $retry->get('/?page=signout_status')->status, 'A blocked sign-in opens no session.');

        // Unblock restores access: the user signs in again and works.
        $admin->post('/?page=users', ['action' => 'unblock_user', 'id' => (string)$id]);
        $back = new AppSession('blockme', 'blockmePass12345');
        $this->assertSame(200, $back->get('/?page=signout_status')->status, 'Unblocking restores sign-in.');
    }

    public function test_admin_cannot_block_their_own_account(): void
    {
        $admin = $this->adminSession();
        $me = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='admin'")->fetchColumn();
        $response = $admin->post('/?page=users', ['action' => 'block_user', 'id' => (string)$me]);
        $this->assertTrue($response->contains('You cannot block your own account.'), 'The self-block guard does not answer.');
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM users WHERE blocked=1')->fetchColumn());
    }

    public function test_block_and_unblock_answer_with_visible_reasons(): void
    {
        $admin = $this->adminSession();
        $id = $this->createUser($admin, 'reasons');

        // Blocking twice: the second block names the state instead of being
        // silent or SQL-erroring.
        $admin->post('/?page=users', ['action' => 'block_user', 'id' => (string)$id]);
        $again = $admin->post('/?page=users', ['action' => 'block_user', 'id' => (string)$id]);
        $this->assertTrue($again->contains('This account is already blocked.'), 'The double block does not name the state.');

        // Unblocking a non-blocked account names the state too.
        $id2 = $this->createUser($admin, 'neverblocked');
        $unblock = $admin->post('/?page=users', ['action' => 'unblock_user', 'id' => (string)$id2]);
        $this->assertTrue($unblock->contains('This account is not blocked.'), 'The pointless unblock does not name the state.');
    }

    public function test_blocking_the_other_admin_keeps_the_board_governable(): void
    {
        // The "at least one active admin always remains" property: the actor
        // is themselves an active admin, so blocking every OTHER admin still
        // leaves the board with a working administrator (the actor).
        $admin = $this->adminSession();
        $other = $this->createUser($admin, 'secondadmin', 'admin');
        $admin->post('/?page=users', ['action' => 'block_user', 'id' => (string)$other]);
        $this->assertSame(1, (int)TestServer::pdo()->query("SELECT COUNT(*) FROM users WHERE role='admin' AND blocked=0")->fetchColumn(), 'Exactly the acting admin remains active.');
        $this->assertSame(200, $admin->get('/?page=users')->status, 'The remaining admin still governs the board.');
    }
}
