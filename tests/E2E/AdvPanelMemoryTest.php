<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #236: the advanced filter panel's open/closed state is the visitor's
 * UI state and survives a refresh of any URL. The report: "Tested on Tasks
 * list and Kanban page, the advanced filter on the page is closed but when I
 * refresh the page the advanced filter opens. (This should be fixed
 * everywhere, re-use the same filter abstraction be DRY)".
 *
 * The drag itself fires no request (the Bootstrap toggle is client-side), so
 * the state now lives in a session slot per list page: the toggle announces
 * every shown/hidden transition through ?page=adv_state (an endpoint that
 * answers before the activity log), the drop round-trips feed the same slot
 * with their pinned adv=1/0 (#175 v2) through tb_list_view_boot(), and the
 * shared filter card renders the remembered state whenever the request
 * carries no explicit adv key. The stored list view keeps holding the FILTERS
 * only (the panel state left the stored copy, so a stale pinned key can never
 * replay), and a fresh session without an expressed state keeps the #48/#119
 * guesses - the pre-#236 behaviour is only ever a fallback now.
 */
final class AdvPanelMemoryTest extends E2eTestCase
{
    private function userId(string $username): int
    {
        $s = TestServer::pdo()->prepare('SELECT id FROM users WHERE username=?');
        $s->execute([$username]);
        $rows = $s->fetchAll(\PDO::FETCH_COLUMN);
        $s->closeCursor();
        $this->assertNotEmpty($rows, 'User ' . $username . ' does not exist.');
        return (int)$rows[0];
    }

    public function test_the_report_sequence_keeps_the_dragged_closed_panel_closed(): void
    {
        // The report on the tasks list: a filter is applied, the panel is
        // dragged closed, a refresh of the very same URL shoves it open again.
        $admin = $this->adminSession();

        $filtered = $admin->get('/?page=tasks&status[]=2');
        $this->assertTrue($filtered->contains('class="collapse show" id="advanced-filters"'), 'precondition: the applied filter opens the area (the #48 rule)');

        // The toggle's announcement: the drag to closed lands in the session.
        $announced = $admin->get('/?page=adv_state&for=tasks&state=0');
        $this->assertSame(200, $announced->status);
        $this->assertTrue($announced->contains('{"ok":true}'), 'the announcement answers ok');

        // The report's refresh: the same filtered URL, no adv key on it.
        $refreshed = $admin->get('/?page=tasks&status[]=2');
        $this->assertTrue($refreshed->contains('<div class="collapse" id="advanced-filters"'), 'the dragged-closed panel stays closed on the refresh');
        $this->assertFalse($refreshed->contains('class="collapse show" id="advanced-filters"'), 'no #48 reopen once the visitor dragged the panel');
        $this->assertTrue($refreshed->contains('badge text-bg-info ms-1">on</span>'), 'the toggle still shows that an advanced filter is on');
        $this->assertTrue($refreshed->contains('aria-expanded="false"'), 'the toggle reports the closed state');
        $this->assertTrue($refreshed->contains('<input type="hidden" name="status[]" value="2">'), 'the filter itself still applies - the panel only hides the inputs');

        // The same sequence on the kanban board - the shared card, one rule,
        // its own page slot: the drag there is announced for the board.
        $admin->get('/?page=adv_state&for=kanban&state=0');
        $kanban = $admin->get('/?page=kanban&status[]=2');
        $this->assertTrue($kanban->contains('<div class="collapse" id="advanced-filters"'), 'the dragged-closed panel stays closed on the kanban refresh too');
        $this->assertFalse($kanban->contains('class="collapse show" id="advanced-filters"'), 'no reopen on the kanban board');
    }

    public function test_the_dragged_open_panel_survives_a_bare_menu_reclick(): void
    {
        // The reverse drag: with the filters stored, the visitor drags the
        // panel open; the menu re-click replays the stored view (#188) and
        // the remembered drag wins over the #119 guess.
        $admin = $this->adminSession();

        $admin->get('/?page=tasks&assignee[]=unassigned');
        $admin->get('/?page=adv_state&for=tasks&state=1');

        $replayed = $admin->get('/?page=tasks');
        $this->assertTrue($replayed->contains('class="collapse show" id="advanced-filters"'), 'the remembered open state renders the replayed view with the panel open');
        $this->assertTrue($replayed->contains('aria-expanded="true"'), 'the toggle reports the open state');
        $this->assertTrue($replayed->contains('<input type="hidden" name="assignee[]" value="unassigned">'), 'the replayed filter still applies');
    }

    public function test_the_drop_round_trip_keeps_the_panel_memory_fresh(): void
    {
        // The drop round-trip pins adv=1/0 on its own URL (#175 v2); boot now
        // remembers that state, so the next render that carries no key follows
        // it even without a toggle announcement (no-JS toggles never existed -
        // the collapse itself is JS - but a lost fetch heals from the drop).
        $admin = $this->adminSession();

        $dropped = $admin->get('/?page=tasks&status[]=2&adv=0');
        $this->assertTrue($dropped->contains('<div class="collapse" id="advanced-filters"'), 'the explicit adv=0 still pins the drop round-trip render');

        $refreshed = $admin->get('/?page=tasks&status[]=2');
        $this->assertTrue($refreshed->contains('<div class="collapse" id="advanced-filters"'), 'the remembered drop state keeps the panel closed on the refresh');
        $this->assertFalse($refreshed->contains('class="collapse show" id="advanced-filters"'), 'no #48 reopen after a drop with the panel closed');
    }

    public function test_the_explicit_adv_key_still_wins_and_refreshes_the_memory(): void
    {
        // #175 v2's contract is untouched: an explicit adv=1/0 on the request
        // beats everything - and it now also refreshes the remembered state.
        $admin = $this->adminSession();

        $admin->get('/?page=adv_state&for=tasks&state=0');
        $pinned = $admin->get('/?page=tasks&status[]=2&adv=1');
        $this->assertTrue($pinned->contains('class="collapse show" id="advanced-filters"'), 'the explicit adv=1 wins over the remembered closed state');

        $after = $admin->get('/?page=tasks&status[]=2');
        $this->assertTrue($after->contains('class="collapse show" id="advanced-filters"'), 'the adv=1 request refreshed the memory - the next keyless render follows it');
    }

    public function test_the_panel_memory_is_per_page(): void
    {
        // One session slot per list page: the state the visitor expressed on
        // the tasks list never decides the kanban board's panel.
        $admin = $this->adminSession();

        $admin->get('/?page=adv_state&for=tasks&state=0');
        $kanban = $admin->get('/?page=kanban&status[]=1');
        $this->assertTrue($kanban->contains('class="collapse show" id="advanced-filters"'), 'the tasks memory does not leak to the kanban board');

        $admin->get('/?page=adv_state&for=kanban&state=0');
        $kanbanClosed = $admin->get('/?page=kanban&status[]=1');
        $this->assertTrue($kanbanClosed->contains('<div class="collapse" id="advanced-filters"'), 'the kanban board follows its own remembered state');
        $this->assertFalse($kanbanClosed->contains('class="collapse show" id="advanced-filters"'), 'no reopen on the kanban board with its own closed state');
    }

    public function test_a_fresh_session_falls_back_to_the_guesses(): void
    {
        // The slot is session-scoped UI state (like the #130 autofill pick):
        // sign-out drops it, a fresh sign-in renders the #48/#119 guesses.
        $admin = $this->adminSession();
        $admin->get('/?page=adv_state&for=tasks&state=0');
        $admin->logout();

        $fresh = new AppSession('admin', 'AdminPass1234');
        $page = $fresh->get('/?page=tasks&status[]=2');
        $this->assertTrue($page->contains('class="collapse show" id="advanced-filters"'), 'a session that never expressed a state keeps the #48 guess');
    }

    public function test_a_legacy_stored_view_carrying_adv_replays_without_it(): void
    {
        // A stored view captured before the panel state left the stored copy
        // must not replay the stale pinned key (the #188 round 2 heal): the
        // filters replay, the panel decides from the slot/guesses, and the
        // address-bar rewrite carries no adv key.
        $admin = $this->adminSession();
        TestServer::pdo()->prepare('INSERT INTO user_list_views(user_id,page,view_query) VALUES(?,?,?)')
            ->execute([$this->userId('admin'), 'tasks', 'status%5B%5D=2&adv=0']);

        // #41: the sign-in landing withholds the replay once - consume it,
        // then the legacy heal shows on the next bare visit exactly as before.
        $landing = $admin->get('/?page=tasks');
        $this->assertFalse($landing->contains('<input type="hidden" name="status[]"'), 'the landing renders clean (#41)');

        $replayed = $admin->get('/?page=tasks');
        $this->assertTrue($replayed->contains('<input type="hidden" name="status[]" value="2">'), 'the legacy stored filter still replays');
        $this->assertTrue($replayed->contains('<div class="collapse" id="advanced-filters"'), 'the replay renders the #119 closed guess without a remembered drag');
        $this->assertFalse($replayed->contains('class="collapse show" id="advanced-filters"'), 'the legacy adv=0 no longer re-pins the panel');
        $this->assertTrue($replayed->contains('var q="page=tasks\u0026status%5B0%5D=2"'), 'the #155 rewrite carries the filters');
        $this->assertTrue((bool)preg_match('/var q="([^"]*)"/', $replayed->body, $m) && !str_contains($m[1], 'adv='), 'the rewrite query carries no adv key');
    }

    public function test_the_announcement_endpoint_guards_its_inputs(): void
    {
        $admin = $this->adminSession();

        $this->assertSame(400, $admin->get('/?page=adv_state&for=tasks&state=2')->status, 'a junk state is refused');
        $this->assertSame(400, $admin->get('/?page=adv_state&for=evil&state=1')->status, 'an unknown page is refused');
        $this->assertSame(400, $admin->get('/?page=adv_state&for=tasks')->status, 'a missing state is refused');

        $guest = new AppSession();
        $this->assertSame(403, $guest->get('/?page=adv_state&for=tasks&state=0')->status, 'anonymous visitors have no panel to announce');
    }

    public function test_the_announcement_does_not_write_an_activity_row(): void
    {
        // #235 is exactly about poll-ish requests flooding the Activities
        // page - the announcement is the panel's own bookkeeping and lands
        // before tb_log_activity, so a toggle never shows up in the list.
        $admin = $this->adminSession();
        $admin->get('/?page=tasks'); // the control: a page visit logs one row
        $before = (int)TestServer::pdo()->query('SELECT COUNT(*) FROM activities')->fetchColumn();
        $this->assertSame(1, $before, 'precondition: the page visit logged exactly one row');

        $admin->get('/?page=adv_state&for=tasks&state=0');
        $admin->get('/?page=adv_state&for=tasks&state=1');
        $after = (int)TestServer::pdo()->query('SELECT COUNT(*) FROM activities')->fetchColumn();
        $this->assertSame($before, $after, 'the announcements logged nothing');
    }

    public function test_the_card_emits_the_announcement_script(): void
    {
        // The suite cannot click the Bootstrap toggle, so the client half is
        // pinned by its emitted shape: every card surface announces both
        // transitions to the endpoint and keeps the address bar honest.
        $admin = $this->adminSession();

        foreach (['tasks', 'kanban', 'waterflow'] as $surface) {
            $page = $admin->get('/?page=' . $surface);
            $this->assertSame(200, $page->status);
            $this->assertTrue($page->contains('?page=adv_state&for='), 'the ' . $surface . ' card emits the announcement fetch');
            $this->assertTrue($page->contains("addEventListener('shown.bs.collapse'"), 'the ' . $surface . ' card announces the open drag');
            $this->assertTrue($page->contains("addEventListener('hidden.bs.collapse'"), 'the ' . $surface . ' card announces the close drag');
            $this->assertTrue($page->contains("searchParams.set('adv'"), 'the ' . $surface . ' card keeps the address bar carrying the state');
        }
    }
}
