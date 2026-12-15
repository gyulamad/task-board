<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #141: the MAIN menu triggers carry the red badges the report asks
 * for - the Communicate toggle sums the two chat flags (unread messages +
 * unseen notifications, the #100 flag rule riding along), and the My status
 * entry carries its own (N) badge with the same hold sum it links to.
 * Task #164 re-decided the Board trigger: it carries the TOTAL - the My
 * status holds PLUS the same chat flags (the admin's aggregate, "10
 * notifications 3 messages and 1 task ... sum 14") under its own title.
 * Task #200 re-decided the LAST surface: the My status entry badge widens
 * to the same one-glance total - the counters the My status page lists,
 * summed - so the entry and its trigger can never diverge again (the
 * 10 == 10 case). Server render and the ?page=badges poller read the same
 * builders, so the 10s feed and the bar can never disagree.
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
        // (#164) The Board trigger carries the TOTAL: the hold sum (1) plus
        // the same chat flags (1 + 1) = 3, under its own title - the admin's
        // aggregate. (#200) The My status entry carries the SAME total - the
        // counters the My status page lists, summed.
        $this->assertTrue(
            $page->contains('aria-expanded="false">Board <span class="badge text-bg-danger" title="New notifications, messages and holds" data-tb-group-badge="board">3</span></a>'),
            'The Board trigger carries the holds + chat flags total (#164).'
        );
        $this->assertTrue(
            $page->contains('href="?page=signout_status">My status <span class="badge text-bg-danger" title="My status holds" data-tb-group-badge="board">3</span></a>'),
            'The My status entry carries the same one-glance total as its trigger (#200).'
        );
        $this->assertSame(1, substr_count($page->body, 'title="My status holds"'), 'The hold badge renders exactly once: the My status entry (the trigger title moved to the #164 total).');
        $this->assertSame(1, substr_count($page->body, 'title="New notifications, messages and holds"'), 'The Board total badge renders exactly once: the trigger.');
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
        $this->assertFalse($page->contains('title="New notifications, messages and holds"'), 'A hold-free, chat-quiet user gets no Board trigger total badge (#164).');
        $this->assertFalse($page->contains('title="My status holds"'), 'A hold-free user gets no My status entry badge.');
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
        // (#164) The Board total follows the same rule: holds (1) + message (1)
        // + muted notifications (0) = 2 - the muted stream adds nothing.
        $this->assertTrue(
            $page->contains('title="New notifications, messages and holds" data-tb-group-badge="board">2</span>'),
            'The Board total follows the #100 flag rule: the muted stream adds 0.'
        );
        // The feed obeys the same rule (the poller can never re-create what
        // the server omitted).
        $data = json_decode($nora->get('/?page=badges')->body, true);
        $this->assertSame(0, $data['notifications'], 'The feed reports 0 notifications for a muted user (#100).');
        $this->assertSame(1, $data['communicate'], 'The Communicate feed sum follows the flag rule (#141).');
        $this->assertSame(2, $data['holds'], 'The holds feed sum widens to the page-counter total: the open work plus the unread message (#200).');
        $this->assertSame(2, $data['board'], 'The Board feed total follows the flag rule (#164).');
        // #200: the entry badge on the bar carries the same widened number -
        // the muted stream adds 0, so entry == trigger == 2.
        $this->assertTrue(
            $nora->get('/?page=tasks')->contains('href="?page=signout_status">My status <span class="badge text-bg-danger" title="My status holds" data-tb-group-badge="board">2</span></a>'),
            'The My status entry badge follows the #100 flag rule with the widened total (#200).'
        );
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
        $this->assertSame($before['board'] + 1, $afterPool['board'], 'The same task enters the Board trigger total (#164 - the feed keys move together).');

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
        $this->assertTrue($page->contains("applyGroup('board_trigger','New notifications, messages and holds',d.board|0)"), 'The Board trigger follows the #164 total feed sum.');
        $this->assertTrue($page->contains("applyGroup('board','My status holds',d.holds|0)"), 'The My status entry follows the holds feed sum.');
        $this->assertTrue($page->contains('a.dropdown-item[href="?page=signout_status"]'), 'The My status entry is part of the group lookup.');
        // (review v2) The selector shape itself is pinned on both sides: the corrected lookups must ship and the malformed shapes the v1 review round saw in the served JS must never render again - the transport-corruption regression pin.
        $this->assertTrue($page->contains('a[href="?page=messages"]'), 'The Communicate panel lookup carries the corrected shape.');
        $this->assertTrue($page->contains('a[href="?page=signout_status"]'), 'The Board panel lookup carries the corrected shape.');
        $this->assertTrue($page->contains('a.dropdown-item[href="?page=\'+k[0]+\'"]'), 'The fetched-fragment pass-through lookup carries the corrected shape.');
        foreach (['aref="?page=', 'nav-linkref', 'dropdown-itemref'] as $malformed) {
            $this->assertFalse($page->contains($malformed), 'The served poller never renders a malformed selector shape.');
        }
    }

    /** #164: the aggregate itself, with UNEVEN counters so the pin cannot
     * pass by coincidence: 2 notifications (two task creations) + 2 unread
     * messages + 2 holds = 6 on the Board trigger. #200 widens the My status
     * entry to the same 6, while Communicate stays at 4 - the chat-flag sum
     * is the only surface that keeps its own number. */
    public function test_the_board_trigger_sums_the_three_counters(): void
    {
        $admin = $this->adminSession();
        $nora = $this->createRegularUser($admin, 'nora');
        $admin->createTask('Sum task one', ['assignees' => [$this->userId('nora')]]);
        $admin->createTask('Sum task two', ['assignees' => [$this->userId('nora')]]);
        $this->sendMessageFrom($admin, $this->userId('nora'), 'Sum ping one');
        $this->sendMessageFrom($admin, $this->userId('nora'), 'Sum ping two');

        $data = json_decode($nora->get('/?page=badges')->body, true);
        $this->assertSame(2, $data['notifications'], 'Two task creations notified the assignee twice.');
        $this->assertSame(2, $data['messages'], 'Two unread messages sit in the inbox.');
        $this->assertSame(6, $data['holds'], 'The widened My status sum is the page-counter total: 2 holds + 2 messages + 2 notifications (#200).');
        $this->assertSame(6, $data['board'], 'The Board total is the sum of the three counters (#164); entry == trigger (#200).');

        $page = $nora->get('/?page=tasks');
        $this->assertSame(200, $page->status);
        $this->assertTrue(
            $page->contains('aria-expanded="false">Board <span class="badge text-bg-danger" title="New notifications, messages and holds" data-tb-group-badge="board">6</span></a>'),
            'The Board trigger renders the 2+2+2 aggregate (#164).'
        );
        $this->assertTrue(
            $page->contains('href="?page=signout_status">My status <span class="badge text-bg-danger" title="My status holds" data-tb-group-badge="board">6</span></a>'),
            'The My status entry carries the same 2+2+2 total as its trigger (#200).'
        );
        $this->assertTrue(
            $page->contains('aria-expanded="false">Communicate <span class="badge text-bg-danger" title="New messages and notifications" data-tb-group-badge="communicate">4</span></a>'),
            'The Communicate trigger keeps its chat-flag 4.'
        );
    }

    /** #200, the ticket's own repro shape with UNEVEN counters: 3 open
     * assigned tasks + 1 unread message + 3 unseen notifications = 7 - the
     * My status entry badge and the Board trigger badge must read the same
     * 7 (the 10 == 10 case, generalized), while the Communicate trigger
     * keeps its chat-flag 4. The entry badge decrements as a group is
     * consumed (AC 3): reading the message drops every surface by 1. */
    public function test_the_my_status_entry_badge_matches_the_board_total(): void
    {
        $admin = $this->adminSession();
        $nora = $this->createRegularUser($admin, 'nora');
        $admin->createTask('Entry task one', ['assignees' => [$this->userId('nora')]]);
        $admin->createTask('Entry task two', ['assignees' => [$this->userId('nora')]]);
        $admin->createTask('Entry task three', ['assignees' => [$this->userId('nora')]]);
        $this->sendMessageFrom($admin, $this->userId('nora'), 'Entry ping');

        $page = $nora->get('/?page=tasks');
        $this->assertSame(200, $page->status);
        $this->assertTrue(
            $page->contains('aria-expanded="false">Board <span class="badge text-bg-danger" title="New notifications, messages and holds" data-tb-group-badge="board">7</span></a>'),
            'The Board trigger reads 3 tasks + 1 message + 3 notifications = 7.'
        );
        $this->assertTrue(
            $page->contains('href="?page=signout_status">My status <span class="badge text-bg-danger" title="My status holds" data-tb-group-badge="board">7</span></a>'),
            'The My status entry badge equals the Board total (the 10 == 10 repro case, generalized to 7 == 7).'
        );
        $this->assertSame(1, substr_count($page->body, 'title="My status holds"'), 'The My status entry badge still renders exactly once.');

        // AC 3: consuming the message decrements the whole sum everywhere.
        $nora->get('/?page=messages&u=' . $this->userId('admin'));
        $data = json_decode($nora->get('/?page=badges')->body, true);
        $this->assertSame(6, $data['holds'], 'The widened holds sum drops to 6 with the message read.');
        $this->assertSame(6, $data['board'], 'The Board total drops with it.');
        $this->assertTrue(
            $nora->get('/?page=tasks')->contains('href="?page=signout_status">My status <span class="badge text-bg-danger" title="My status holds" data-tb-group-badge="board">6</span></a>'),
            'The My status entry badge decrements with the consumed group (#200 AC 3).'
        );
    }
}
