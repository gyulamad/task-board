<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #266: the sign-out status page. The #208 leaving checklist showed the
 * board's "what is waiting on you" view exactly once - on the way out. The
 * ask: a menu item that shows the same tasks-statuses checklist any time.
 * (#7) The post-login landing moved to the task list; the checklist keeps its
 * Board menu entry and the leaving moment. Both entry points share the #208
 * renderer (the same holds, counts and review
 * links - the strings the SignOutChecklistTest pins), so the standing page can
 * never drift away from the checklist the leaving moment shows. The standing
 * page is read-only on purpose: it consumes nothing and never offers the
 * "Sign out anyway" confirm - ending the session stays the exclusive right of
 * the real sign-out POST.
 */
final class SignOutStatusPageTest extends E2eTestCase
{
    private function createOtherUser(string $username): AppSession
    {
        $this->adminSession();
        $response = $this->admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => $username,
            'display_name' => ucfirst($username),
            'password' => $username . 'Pass12345',
            'role' => 'user',
        ]);
        $this->assertSame(302, $response->status, 'Creating the test user must succeed.');
        return new AppSession($username, $username . 'Pass12345');
    }

    private function userId(string $username): int
    {
        $s = TestServer::pdo()->prepare('SELECT id FROM users WHERE username=?');
        $s->execute([$username]);
        $id = $s->fetchColumn();
        $this->assertNotFalse($id, 'User ' . $username . ' does not exist.');
        return (int)$id;
    }

    /** Sends a chat message through the real composer (one-time send token #87). */
    private function sendMessage(AppSession $sender, int $recipientId, string $body): void
    {
        $composer = $sender->get('/?page=messages&u=' . $recipientId);
        $this->assertSame(200, $composer->status);
        $this->assertSame(1, preg_match('/name="send_token" value="([^"]+)"/', $composer->body, $m), 'The composer renders the one-time send token (#87).');
        $response = $sender->post('/?page=messages&u=' . $recipientId, [
            'action' => 'send_message',
            'recipient_id' => (string)$recipientId,
            'body' => $body,
            'send_token' => $m[1],
        ]);
        $this->assertSame(302, $response->status, 'The message must send.');
    }

    /** The TODO status id the fresh schema seeds (the same row the scheduler resolves). */
    private function todoStatusId(): int
    {
        return (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='TODO'")->fetchColumn();
    }

    // ── the standing page shows the same checklist the sign-out shows ──

    public function test_the_standing_page_renders_the_same_checklist_the_sign_out_shows(): void
    {
        $bob = $this->createOtherUser('bob');
        $bobId = $this->userId('bob');

        // The full set of holds, built exactly like the #208 suite builds it:
        // an unclaimed TODO task, bob's own claimed task, two unread replies
        // and one unseen notification.
        $this->sqlTask('Unclaimed pool task'); // #147: SQL fixture keeps it genuinely unclaimed
        $bobTaskId = $this->admin->createTask('Bob claimed task', ['assignees' => [$bobId]]);
        $this->sendMessage($this->admin, $bobId, 'First reply');
        $this->sendMessage($this->admin, $bobId, 'Second reply');
        $this->admin->post('/?page=task&id=' . $bobTaskId, ['action' => 'comment', 'task_id' => (string)$bobTaskId, 'body' => 'Handoff note']);

        $page = $bob->get('/?page=signout_status');
        $this->assertSame(200, $page->status, 'The Board menu page opens for a regular user.');
        $this->assertTrue($page->contains('tb-signout-checklist'), 'The shared checklist card renders.');
        $this->assertTrue($page->contains('<h1 class="h3 mb-2">My status</h1>'), 'The standing page carries its own heading (#19 renamed it).');
        // The same sentences and counts the leaving moment renders (#208 pins).
        $this->assertTrue($page->contains('Unclaimed TODO tasks: 1'), 'The pool hold renders with its count.');
        $this->assertTrue($page->contains('Tasks assigned to you, not done: 1'), 'The own-work hold renders with its count.');
        $this->assertTrue($page->contains('Unread messages: 2'), 'The reply hold renders with its count.');
        $this->assertTrue($page->contains('Unseen notifications: 2'), 'The stream hold renders with its count.');
        // The review links open the exact views the numbers come from.
        $this->assertTrue($page->contains('href="?page=tasks&amp;status[]=' . $this->todoStatusId() . '&amp;assignee[]=unassigned"'), 'The pool link filters the unclaimed TODO tasks.');
        $this->assertTrue($page->contains('href="?page=tasks&amp;assignee[]=' . $bobId . '&amp;status[]='), 'The own-work link filters bob and the open statuses.');
        $this->assertTrue($page->contains('href="?page=messages"'), 'The reply link opens the messenger.');
        $this->assertTrue($page->contains('href="?page=notifications"'), 'The stream link opens the notifications.');
        // Read-only on purpose: no confirm form, no leaving intro.
        $this->assertStringNotContainsString('Sign out anyway', $page->body, 'The standing page must never offer to end the session.');
        $this->assertStringNotContainsString('the button below still works', $page->body, 'The leaving intro is the sign-out flow\'s, not the standing page\'s.');
        $this->assertTrue($page->contains('href="?page=tasks">Back to the board</a>'), 'The board stays one click away.');
    }

    public function test_the_standing_page_consumes_nothing(): void
    {
        $bob = $this->createOtherUser('bob');
        $bobId = $this->userId('bob');
        $this->sqlTask('Unclaimed pool task'); // #147: SQL fixture keeps it genuinely unclaimed
        $this->sendMessage($this->admin, $bobId, 'Reply that must stay unread');

        $page = $bob->get('/?page=signout_status');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('Unread messages: 1'));

        // The session survived and the page consumed nothing: the reply is
        // still unread, the sign-out flag untouched - a menu click and a
        // landing page are reads, not the leaving moment.
        $board = $bob->get('/?');
        $this->assertSame(200, $board->status);
        $this->assertTrue($board->contains('Sign out'), 'Bob is still signed in after reading the standing page.');
        $pdo = TestServer::pdo();
        $this->assertSame('1', (string)$pdo->query('SELECT COUNT(*) FROM messages WHERE recipient_id=' . $bobId . ' AND is_read=0')->fetchColumn(), 'The standing page must not mark messages read.');
        $this->assertSame('0', (string)$pdo->query('SELECT logged_out FROM users WHERE id=' . $bobId)->fetchColumn(), 'Reading the standing page is not a sign-out.');
    }

    // ── the landing contract (#7): sign-in opens the task list ──

    public function test_sign_in_lands_on_the_task_list(): void
    {
        $this->adminSession();
        $user = new AppSession(); // anonymous on purpose: the login POST is the contract under test
        $this->sqlTask('Pool task waiting for the first pick'); // #147: SQL fixture

        $login = $user->login('admin', 'AdminPass1234');
        $this->assertSame(302, $login->status, 'A successful sign-in redirects.');
        $this->assertSame('?page=tasks', (string)$login->header('location'), 'The main landing page after log in is the task list, not the sign-out checklist (#7).');

        $landing = $user->get('/?page=tasks');
        $this->assertSame(200, $landing->status);
        $this->assertTrue($landing->contains('Sign out'), 'The landing page is the signed-in task list.');
    }

    public function test_a_clean_board_shows_the_all_clear_line_on_the_checklist(): void
    {
        $this->adminSession();
        $user = new AppSession(); // anonymous, the login POST provides the session
        $login = $user->login('admin', 'AdminPass1234');
        $this->assertSame('?page=tasks', (string)$login->header('location'), 'Sign-in lands on the task list (#7).');

        // The checklist keeps its standing page: opened from the Board menu,
        // a hold-free board renders the all-clear line, not an empty list.
        $landing = $user->get('/?page=signout_status');
        $this->assertSame(200, $landing->status);
        $this->assertTrue($landing->contains('All clear'), 'A hold-free board renders the all-clear line on the standing checklist.');
    }

    // ── the neighbours keep their contracts ──

    public function test_anonymous_visitors_are_redirected_to_sign_in(): void
    {
        $response = $this->session->get('/?page=signout_status');
        $this->assertSame(302, $response->status);
        $this->assertSame('?page=login', (string)$response->header('location'), 'The standing page is login-guarded like every page.');
    }

    public function test_the_sign_out_flow_keeps_its_own_checklist(): void
    {
        $bob = $this->createOtherUser('bob');
        $this->sqlTask('Unclaimed pool task'); // #147: SQL fixture keeps it genuinely unclaimed

        $checklist = $bob->post('/?page=logout', []);
        $this->assertSame(200, $checklist->status, 'The leaving moment still renders the checklist.');
        $this->assertTrue($checklist->contains('<h1 class="h3 mb-2">Before you sign out</h1>'), 'The leaving heading is unchanged.');
        $this->assertTrue($checklist->contains('Unclaimed TODO tasks: 1'), 'The leaving list shows the same holds.');
        $this->assertTrue($checklist->contains('Sign out anyway'), 'The explicit confirm stays on the leaving page only.');
        $this->assertTrue($checklist->contains('the button below still works'), 'The leaving intro is unchanged by the shared renderer.');
    }

    public function test_the_new_menu_lists_the_sign_out_status_for_every_role(): void
    {
        $admin = $this->adminSession();
        $adminPage = $admin->get('/?page=tasks');
        $this->assertTrue(
            $adminPage->contains('<a class="dropdown-item" href="?page=signout_status">My status</a>'),
            'The Board menu lists the renamed My status page for an admin (#19).'
        );

        $nora = $this->createOtherUser('nora');
        $noraPage = $nora->get('/?page=tasks');
        $this->assertTrue(
            $noraPage->contains('<a class="dropdown-item" href="?page=signout_status">My status</a>'),
            'The Board menu lists the renamed My status page for a regular user (#19).'
        );
    }

    public function test_the_rename_covers_both_uses_and_keeps_the_route(): void
    {
        // Task #19: the menu item and the page title carry a name that covers
        // both uses (pre-sign-off checklist and mid-work tracker), the intro
        // is re-phrased for both, and the rename is naming-only: the route,
        // the checklist content and the existing links keep working.
        $bob = $this->createOtherUser('bob');
        $this->sqlTask('Pool task for the rename walk'); // #147: SQL fixture

        // The menu item carries the proposed name on the exact same route.
        // (#141) the entry can ride a hold-sum badge - this fixture leaves
        // one unclaimed TODO task, so the item renders "My status 1"; the
        // pin is the route + label prefix, the badge suffix is the #141 hook.
        $menu = $bob->get('/?page=tasks');
        $this->assertTrue($menu->contains('<a class="dropdown-item" href="?page=signout_status">My status'), 'AC1: the menu item reads My status.');
        $this->assertStringNotContainsString('?page=signout_status">Sign out status</a>', $menu->body, 'The old label is gone from the menu.');

        // The page title tag and the heading carry it too, and the intro
        // describes both uses.
        $page = $bob->get('/?page=signout_status');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('<title>My status - '), 'AC1: the page title tag reads My status.');
        $this->assertTrue($page->contains('<h1 class="h3 mb-2">My status</h1>'), 'AC1: the page heading reads My status.');
        $this->assertTrue($page->contains('mid-work tracker and pre-sign-off checklist in one'), 'AC2: the intro names both uses.');
        $this->assertTrue($page->contains('before, after or between tasks and workflow steps'), 'AC2: the intro covers the mid-work use.');
        $this->assertStringNotContainsString('The same checklist the sign-out flow shows before leaving', $page->body, 'AC2: the old intro is gone.');

        // AC3, naming only: the route, the content and the links keep working.
        $this->assertTrue($page->contains('tb-signout-checklist'), 'The checklist card renders on the same route.');
        $this->assertTrue($page->contains('Unclaimed TODO tasks: 1'), 'The holds still render with their counts.');
        $this->assertTrue($page->contains('href="?page=tasks">Back to the board</a>'), 'The existing links keep working.');

        // The sign-in landing is the task list (#7/#41); the rename leaves it alone.
        $fresh = new AppSession();
        $login = $fresh->login('bob', 'bobPass12345');
        $this->assertSame('?page=tasks', (string)$login->header('location'), 'The sign-in landing is the task list (#7).');
    }
}
