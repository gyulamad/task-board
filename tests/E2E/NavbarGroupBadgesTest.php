<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #141: the MAIN menu triggers carry the red badges the report asks
 * for - the Communicate toggle sums the two chat flags (unread messages +
 * unseen notifications, the #100 flag rule riding along), the Board toggle
 * sums the My status holds (todo_unclaimed + mine_open; the chat flags are
 * never counted here so they cannot show up twice), and the My status entry
 * carries its own (N) badge with the same hold sum it links to. Server
 * render and the ?page=badges poller read the same builders, so the 10s
 * feed and the bar can never disagree.
 */
final class NavbarGroupBadgesTest extends E2eTestCase
{
    private function createRegularUser(AppSession $admin, string $username): AppSession
    {
        $admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => $username,
            'display_name' => ucfirst($username),
            'password' => $username . 'Pass12345',
            'role' => 'user',
        ]);
        return new AppSession($username, $username . 'Pass12345');
    }

    private function userId(string $username): int
    {
        $s = TestServer::pdo()->prepare('SELECT id FROM users WHERE username=?');
        $s->execute([$username]);
        $id = $s->fetchColumn();
        $this->assertNotFalse($id, 'User ' . $username . ' does not exist.');
        $s->closeCursor();
        return (int)$id;
    }

    /** Sends a message the way the composer does (#87): renders the thread
     * form, extracts its one-time send token and posts with it. */
    private function sendMessageFrom(AppSession $sender, int $recipientId, string $body): void
    {
        $composer = $sender->get('/?page=messages&u=' . $recipientId);
        $this->assertSame(1, preg_match('/name="send_token" value="([^"]+)"/', $composer->body, $m), 'The composer renders the one-time send token.');
        $sender->post('/?page=messages&u=' . $recipientId, [
            'action' => 'send_message',
            'recipient_id' => (string)$recipientId,
            'body' => $body,
            'send_token' => $m[1],
        ]);
    }

    public function test_the_group_triggers_carry_the_live_sums(): void
    {
        $admin = $this->adminSession();
        $nora = $this->createRegularUser($admin, 'nora');
        // One open assigned task: a notification for nora (#58) and one
        // mine_open hold - the two sides of the sums in a single fixture.
        $admin->createTask('Group badge task', ['assignees' => [$this->userId('nora')]]);
        // One unread message on top: the Communicate sum must add it.
        $this->sendMessageFrom($admin, $this->userId('nora'), 'Group badge ping');

        $page = $nora->get('/?page=tasks');
        $this->assertSame(200, $page->status);

        // The Communicate trigger: unread (1) + unseen (1) = 2, rendered
        // inside the trigger anchor the #308 flattening carries on the bar.
        $this->assertTrue(
            $page->contains('aria-expanded="false">Communicate <span class="badge text-bg-danger" title="New messages and notifications" data-tb-group-badge="communicate">2</span></a>'),
            'The Communicate trigger carries the chat-flag sum.'
        );
        // The Board trigger and the My status entry: the hold sum (1), both
        // surfaces, and unread/unseen stay out of it.
        $this->assertTrue(
            $page->contains('aria-expanded="false">Board <span class="badge text-bg-danger" title="My status holds" data-tb-group-badge="board">1</span></a>'),
            'The Board trigger carries the My status hold sum.'
        );
        $this->assertTrue(
            $page->contains('href="?page=signout_status">My status <span class="badge text-bg-danger" title="My status holds" data-tb-group-badge="board">1</span></a>'),
            'The My status entry carries its own hold-sum badge.'
        );
        $this->assertSame(2, substr_count($page->body, 'title="My status holds"'), 'The hold badge renders exactly twice: trigger + entry.');
        // The entry badges the menu already carried stay untouched.
        $this->assertStringContainsString('title="New messages">1</span>', $page->body, 'The Messages entry badge still renders its own count.');
        $this->assertStringContainsString('title="New notifications">1</span>', $page->body, 'The Notifications entry badge still renders its own count.');
    }

    public function test_zero_counts_render_no_group_badges(): void
    {
        $admin = $this->adminSession();
        $this->createRegularUser($admin, 'nola');
        $page = $this->createRegularUser($admin, 'nina')->get('/?page=tasks');
        $this->assertSame(200, $page->status);
        $this->assertFalse($page->contains('title="New messages and notifications"'), 'A hold-free, chat-quiet user gets no Communicate trigger badge.');
        $this->assertFalse($page->contains('title="My status holds"'), 'A hold-free user gets no Board trigger badge and no My status entry badge.');
        // The structural shape the navbar pins rely on is untouched by the
        // new hook: an empty group renders the exact pre-#141 trigger markup.
        $this->assertTrue($page->contains('aria-expanded="false">Board</a>'), 'The Board trigger keeps its bare shape at zero.');
        $this->assertTrue($page->contains('aria-expanded="false">Communicate</a>'), 'The Communicate trigger keeps its bare shape at zero.');
        $this->assertTrue($page->contains('<a class="dropdown-item" href="?page=signout_status">My status</a>'), 'The My status entry keeps its bare shape at zero.');
    }

    public function test_the_flag_toggle_rules_the_communicate_sum(): void
    {
        $admin = $this->adminSession();
        $nora = $this->createRegularUser($admin, 'nora');
        $admin->createTask('Muted flag task', ['assignees' => [$this->userId('nora')]]);
        $this->sendMessageFrom($admin, $this->userId('nora'), 'Muted ping');

        // Mute the notification stream (#100) - the same toggle the
        // notifications page carries, posted without ever opening the page
        // (opening it would mark the stream seen and clear the fixture).
        $nora->post('/?page=notifications', ['action' => 'toggle_notification_flag']);

        $page = $nora->get('/?page=tasks');
        $this->assertTrue(
            $page->contains('title="New messages and notifications" data-tb-group-badge="communicate">1</span>'),
            'A muted notification stream adds 0: the Communicate sum counts the unread message only.'
        );
        $this->assertFalse($page->contains('title="New notifications"'), 'The muted notifications entry badge stays hidden (the #100 rule).');
        // The feed obeys the same rule (the poller can never re-create what
        // the server omitted).
        $data = json_decode($nora->get('/?page=badges')->body, true);
        $this->assertSame(0, $data['notifications'], 'The feed reports 0 notifications for a muted user (#100).');
        $this->assertSame(1, $data['communicate'], 'The Communicate feed sum follows the flag rule (#141).');
    }

    public function test_the_todo_pool_and_own_work_move_the_board_sum(): void
    {
        $admin = $this->adminSession();
        $nora = $this->createRegularUser($admin, 'nora');
        $before = json_decode($nora->get('/?page=badges')->body, true);
        $this->assertSame(0, $before['holds'], 'A fresh user holds nothing.');

        // The unclaimed TODO pool: a task sitting in the TODO status with no
        // assignee - the exact rows tb_signout_holds counts (the same status
        // resolver the scheduler uses, so the badge can never disagree with
        // the checklist).
        $todoId = TestServer::pdo()->query("SELECT id FROM statuses WHERE name='TODO' ORDER BY id LIMIT 1")->fetchColumn();
        $this->assertNotFalse($todoId, 'The bootstrap set carries a TODO status.');
        // #147 merge round: a create-form task in a pool status is AUTO-
        // ASSIGNED by the engine on the save trigger, so it is never unclaimed
        // - the genuinely-unclaimed fixture is the sqlTask row insert (no
        // engine trigger), the same pattern the #147 re-points documented.
        $taskId = $this->sqlTask('Pool task', ['status_id' => (int)$todoId]);
        $afterPool = json_decode($nora->get('/?page=badges')->body, true);
        $this->assertSame($before['holds'] + 1, $afterPool['holds'], 'An unclaimed TODO task enters the Board sum.');

        // Own open work: assigning the pool task to nora converts the hold
        // (todo_unclaimed -> mine_open, the sum stays 1) - and done work
        // leaves it.
        $admin->post('/?page=edit&task=' . $taskId, ['action' => 'save_task', 'assignees' => [(string)$this->userId('nora')]]);
        $afterAssign = json_decode($nora->get('/?page=badges')->body, true);
        $this->assertSame($afterPool['holds'], $afterAssign['holds'], 'The hold moves from the pool to the assignee, the sum stays.');
    }

    public function test_the_poller_lookup_covers_the_triggers(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=tasks');
        $this->assertSame(200, $page->status);
        // The suite has no JS runner (the #237 discipline): the pin is the
        // implementation text - the poller swaps the group badges through
        // applyGroup with the two feed keys, and the lookup stays structural
        // (trigger found by its panel carrying the entry, no new markup).
        $this->assertTrue($page->contains('function applyGroup(kind,title,count)'), 'The group badge swap helper ships with the poller.');
        $this->assertTrue($page->contains("applyGroup('communicate','New messages and notifications',d.communicate|0)"), 'The Communicate trigger follows the feed sum.');
        $this->assertTrue($page->contains("applyGroup('board','My status holds',d.holds|0)"), 'The Board trigger follows the holds sum.');
        $this->assertTrue($page->contains('a.dropdown-item[href="?page=signout_status"]'), 'The My status entry is part of the group lookup.');
        // (review v2) The selector shape itself is pinned on both sides: the corrected lookups must ship and the malformed shapes the v1 review round saw in the served JS must never render again - the transport-corruption regression pin.
        $this->assertTrue($page->contains('a[href="?page=messages"]'), 'The Communicate panel lookup carries the corrected shape.');
        $this->assertTrue($page->contains('a[href="?page=signout_status"]'), 'The Board panel lookup carries the corrected shape.');
        $this->assertTrue($page->contains('a.dropdown-item[href="?page=\'+k[0]+\'"]'), 'The fetched-fragment pass-through lookup carries the corrected shape.');
        foreach (['aref="?page=', 'nav-linkref', 'dropdown-itemref'] as $malformed) {
            $this->assertFalse($page->contains($malformed), 'The served poller never renders a malformed selector shape.');
        }
    }
}
