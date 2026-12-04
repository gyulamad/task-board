<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #16 (parent #14) - the admin UI half of the block feature: the user
 * management page renders a Block control per user row with the force-logout
 * flag (default on, matching #14's "logout and block" wish), an Unblock
 * control and a visible Blocked badge once blocked, and never offers the
 * block on the acting administrator's own row (the #15 self-block guard
 * would refuse it, so the UI never offers what the server rejects).
 *
 * The controls post the #15 enforcement contract (block_user / unblock_user
 * with the row id) and both forms ride the shared #2 reload-continuity arm -
 * the save's full-reload round-trip keeps the viewport like every other
 * armed surface, with the plain submit as the degrade path. The enforcement
 * itself (login rejection, session termination, guard reasons) is pinned by
 * the #15 suite; the flow pins here prove the UI state: the badge appears
 * on block, disappears on unblock, and a blocked account's sign-in is
 * rejected until the unblock happens through the same controls.
 */
final class BlockUserUiTest extends E2eTestCase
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

    public function test_the_users_page_offers_block_with_force_logout_and_never_on_the_own_row(): void
    {
        $admin = $this->adminSession();
        $id = $this->createUser($admin, 'blockable');
        $page = $admin->get('/?page=users');
        $this->assertSame(200, $page->status);
        // One Block control for the one blockable row: the form posts the #15
        // block_user contract with the row id, carries the force-logout flag
        // checked by default, asks for a confirm and rides the shared #2
        // continuity arm.
        $this->assertSame(1, substr_count($page->body, 'value="block_user"'), 'Exactly the blockable row renders a Block control.');
        $this->assertSame(1, substr_count($page->body, 'name="force_logout" value="1" checked'), 'The force-logout flag ships checked by default.');
        $this->assertTrue($page->contains('if(!confirm(\'Block this user? Their sessions are terminated immediately and sign-in is rejected until unblocked.\')){return false;} if(window.TBDragReload){TBDragReload.submit(this);return false;}'), 'The block form confirms and then arms the shared reload-continuity pair.');
        // The acting administrator's own row offers no block control: the #15
        // self-block guard would refuse it, so the UI never renders it.
        $me = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='admin'")->fetchColumn();
        $this->assertStringNotContainsString('name="id" value="' . $me . '"><label class="form-check-label small text-nowrap"', $page->body, 'The own row never carries the block control.');
        $this->assertSame(0, substr_count($page->body, 'value="unblock_user"'), 'No row is blocked yet, so no Unblock control renders.');
        $this->assertSame(0, substr_count($page->body, '>Blocked</span>'), 'Nobody is blocked, so no Blocked badge renders.');
    }

    public function test_blocking_through_the_ui_shows_the_badge_and_rejects_signin_until_unblock(): void
    {
        $admin = $this->adminSession();
        $id = $this->createUser($admin, 'uiblock');
        $worker = new AppSession('uiblock', 'uiblockPass12345');
        $this->assertSame(200, $worker->get('/?page=signout_status')->status, 'The fresh account works before the block.');

        // The exact POST the row's Block form builds: the #15 contract with
        // the force-logout flag on.
        $response = $admin->post('/?page=users', ['action' => 'block_user', 'id' => (string)$id, 'force_logout' => '1']);
        $this->assertSame(302, $response->status, 'The block action answers with its redirect.');
        $page = $admin->get('/?page=users');
        $this->assertSame(1, substr_count($page->body, '>Blocked</span>'), 'The blocked state is visible in the list.');
        $this->assertSame(1, substr_count($page->body, 'value="unblock_user"'), 'The blocked row offers the Unblock control instead.');
        $this->assertSame(0, substr_count($page->body, 'value="block_user"'), 'The blocked row drops the Block control.');

        // The enforcement the flag promises: the next request kills the
        // session and a fresh sign-in is rejected until the unblock.
        $this->assertSame(302, $worker->get('/?page=signout_status')->status, 'The blocked session is terminated on the next request.');
        $retry = new AppSession();
        $this->assertTrue($retry->login('uiblock', 'uiblockPass12345')->contains('Your account is blocked. Contact an administrator.'), 'Sign-in names the block.');

        // The Unblock control restores: badge gone, sign-in works again.
        $admin->post('/?page=users', ['action' => 'unblock_user', 'id' => (string)$id]);
        $page = $admin->get('/?page=users');
        $this->assertSame(0, substr_count($page->body, '>Blocked</span>'), 'The badge is gone after the unblock.');
        $this->assertSame(1, substr_count($page->body, 'value="block_user"'), 'The row offers the Block control again.');
        $back = new AppSession('uiblock', 'uiblockPass12345');
        $this->assertSame(200, $back->get('/?page=signout_status')->status, 'Unblocking restores sign-in.');
    }

    public function test_blocking_another_admin_through_the_ui_keeps_the_board_governable(): void
    {
        // The last-admin property through the UI path: the actor is an active
        // administrator, so blocking every OTHER admin still leaves the board
        // with a working administrator - the users page keeps rendering and
        // the actor keeps governing it.
        $admin = $this->adminSession();
        $other = $this->createUser($admin, 'secondadmin', 'admin');
        $response = $admin->post('/?page=users', ['action' => 'block_user', 'id' => (string)$other, 'force_logout' => '1']);
        $this->assertSame(302, $response->status);
        $page = $admin->get('/?page=users');
        $this->assertSame(200, $page->status, 'The acting admin still governs the board.');
        $this->assertSame(1, substr_count($page->body, '>Blocked</span>'), 'The blocked second admin carries the badge.');
        $this->assertSame(1, (int)TestServer::pdo()->query("SELECT COUNT(*) FROM users WHERE role='admin' AND blocked=0")->fetchColumn(), 'Exactly the acting admin remains active.');
    }
}
