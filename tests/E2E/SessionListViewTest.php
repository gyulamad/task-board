<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #113: the list view selection lives in the session. Every bare request
 * of a list page that carries a stored selection replays it (#188: the menu
 * re-click and the refresh of a bare URL included - a second load is a return
 * to the page, not a rejection of the stored view); requests that carry their
 * own view params ride them byte-identically; the Clear search button and the
 * "- Not selected -" dropdown entry drop the stored selection.
 */
final class SessionListViewTest extends E2eTestCase
{
    public function test_the_filter_selection_survives_a_round_trip(): void
    {
        $admin = $this->adminSession();
        $alpha = $admin->createTask('Alpha search token');
        $beta = $admin->createTask('Beta item');

        // Apply a filter (the same GET navigation the search box produces).
        $filtered = $admin->get('/?page=tasks&q=Alpha+search');
        $this->assertTrue($filtered->contains('#' . $alpha . ' · Alpha search token'));
        $this->assertFalse($filtered->contains('#' . $beta . ' · Beta item'));
        $this->assertTrue($filtered->contains('Clear search'), 'A selection makes the clear button appear.');

        // Walk to a task page and come back to the bare list.
        $admin->taskPage($alpha);
        $back = $admin->get('/?page=tasks');
        $this->assertSame(200, $back->status);
        $this->assertTrue($back->contains('value="Alpha search"'), 'The search box carries the remembered term.');
        $this->assertTrue($back->contains('#' . $alpha . ' · Alpha search token'), 'The remembered filter renders again.');
        $this->assertFalse($back->contains('#' . $beta . ' · Beta item'), 'The remembered filter really filters.');
    }

    public function test_the_stored_views_survive_a_logout_login_cycle(): void
    {
        // #120: the session stays the working copy, but every capture is
        // mirrored into the user_list_views table and a fresh session
        // hydrates from it on the first list-page request - the advanced
        // filter setups and the picked saved search survive logout/login.
        // A new AppSession is exactly the fresh-sign-in state: empty session,
        // same user.
        $admin = $this->adminSession();
        $this->createTaskRow();

        $admin->get('/?page=tasks&assignee[]=unassigned&sort=id&dir=asc');
        $row = (string)TestServer::pdo()->query("SELECT view_query FROM user_list_views WHERE page='tasks'")->fetchColumn();
        $this->assertTrue(str_contains($row, 'assignee'), 'The capture is mirrored into the persistent home.');
        $this->assertTrue(str_contains($row, 'dir=asc'), 'The stored query carries the whole view, not just the filters.');

        // A brand-new session (the next sign-in) hydrates the stored view,
        // but the SIGN-IN LANDING renders clean (#41): the first list-page
        // request after the sign-in consumes the fresh-sign-in marker and
        // skips the replay, so the account's remembered filters do not ride
        // the ?page=tasks landing as a stale ?search=/?q= param.
        $fresh = new AppSession('admin', 'AdminPass1234');
        $landing = $fresh->get('/?page=tasks');
        $this->assertFalse($landing->contains('<input type="hidden" name="assignee[]"'), 'The sign-in landing carries no remembered filter (#41).');
        $this->assertFalse($landing->contains('Clear search'), 'The landing list is unfiltered - no clear chip (#41).');
        $this->assertFalse($landing->contains('TB_LIST_VIEW_REPLAYED_QUERY'), 'The landing does not rewrite the address bar to a stored view (#41).');

        // The stored view itself survives the sign-in cycle (#120): the very
        // next bare visit of the page replays it exactly as #188 designed -
        // the landing is a fresh start, a later navigation is a return to
        // the view the visitor arranged.
        $replayed = $fresh->get('/?page=tasks');
        $this->assertTrue($replayed->contains('<input type="hidden" name="assignee[]" value="unassigned">'), 'The stored view survives the sign-in cycle.');
        $this->assertTrue($replayed->contains('value="asc"'), 'The remembered sort direction rides along.');

        // The explicit clear drops it everywhere, session and persistent home.
        $fresh->get('/?page=tasks&clear_search=1');
        $left = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM user_list_views WHERE page='tasks'")->fetchColumn();
        $this->assertSame(0, $left, 'The clear deletes the persistent row too.');
        $plain = (new AppSession('admin', 'AdminPass1234'))->get('/?page=tasks');
        $this->assertFalse($plain->contains('<input type="hidden" name="assignee[]"'), 'The next sign-in starts from the plain list.');
    }

    public function test_the_sign_in_landing_renders_clean_and_stays_stable(): void
    {
        // #41: the sign-in landing contract is CLEAN. The list view memory
        // (#113/#120) survives logout/login, so the bare ?page=tasks landing
        // used to replay the account's remembered filters - the stale
        // ?search=Activity / ?q=%237 landing the report pinned (two repro
        // shapes, one path: the #188 replay of a stored view). The landing
        // is a fresh start; the memory keeps serving later navigations.
        $admin = $this->adminSession();
        $alpha = $admin->createTask('Alpha landing token');
        $beta = $admin->createTask('Beta landing item');
        $admin->get('/?page=tasks&q=Alpha+landing');

        // Sign out and sign back in: the landing renders the plain list -
        // no remembered search box term, no clear chip, no address-bar
        // rewrite, both tasks visible.
        $admin->logout();
        $fresh = new AppSession('admin', 'AdminPass1234');
        $landing = $fresh->get('/?page=tasks');
        $this->assertTrue($landing->contains('#' . $alpha . ' · Alpha landing token'), 'The landing list is unfiltered - the search is gone.');
        $this->assertTrue($landing->contains('#' . $beta . ' · Beta landing item'), 'The landing shows the whole list.');
        $this->assertFalse($landing->contains('Clear search'), 'The landing offers no clear chip - nothing to clear (#41).');
        $this->assertFalse($landing->contains('TB_LIST_VIEW_REPLAYED_QUERY'), 'The landing does not rewrite the address bar to a stored view (#41).');

        // The legacy repro shape: a stored view under the old search= key
        // (nothing on the board reads that key today - a legacy capture) is
        // equally withheld from the landing.
        $userId = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='admin'")->fetchColumn();
        TestServer::pdo()->prepare('DELETE FROM user_list_views WHERE user_id=? AND page=?')->execute([$userId, 'tasks']);
        TestServer::pdo()->prepare('INSERT INTO user_list_views(user_id, page, view_query) VALUES(?,?,?)')
            ->execute([$userId, 'tasks', 'search=Activity']);
        $legacy = new AppSession('admin', 'AdminPass1234');
        $legacyLanding = $legacy->get('/?page=tasks');
        $this->assertFalse($legacyLanding->contains('Clear search'), 'The legacy search= stored view does not filter the landing either (#41).');
        $this->assertFalse($legacyLanding->contains('TB_LIST_VIEW_REPLAYED_QUERY'), 'The legacy shape stays off the landing URL too (#41).');

        // Stability: a repeat sign-in/sign-out cycle lands clean again.
        $legacy->logout();
        $again = new AppSession('admin', 'AdminPass1234');
        $secondLanding = $again->get('/?page=tasks');
        $this->assertFalse($secondLanding->contains('Clear search'), 'Every fresh sign-in lands clean (#41, AC3).');

        // And the memory is not harmed: the same session's next bare visit
        // replays the stored view exactly as #188 designed.
        $replayed = $again->get('/?page=tasks');
        $this->assertTrue($replayed->contains('Clear search'), 'The next bare visit replays the stored view (#188 untouched).');
    }

    public function test_a_consecutive_bare_fetch_replays_the_stored_view(): void
    {
        // Task #188: the second load of the same list page - the menu item
        // clicked again, the F5 on the still-bare URL - is a return to the
        // page the visitor arranged, so the stored selection renders again
        // instead of silently showing the plain list. The #113 escape that
        // let consecutive bare visits fall through is retired.
        $admin = $this->adminSession();
        $alpha = $admin->createTask('Alpha search token');
        $beta = $admin->createTask('Beta item');

        $admin->get('/?page=tasks&q=Alpha+search');
        // The very next request of the same page is the menu item clicked
        // again: the remembered filter renders, exactly like a return from
        // elsewhere does.
        $again = $admin->get('/?page=tasks');
        $this->assertTrue($again->contains('value="Alpha search"'), 'The search box carries the remembered term on the second load.');
        $this->assertTrue($again->contains('#' . $alpha . ' · Alpha search token'), 'The remembered filter renders again.');
        $this->assertFalse($again->contains('#' . $beta . ' · Beta item'), 'The remembered filter really filters on the second load.');
        $this->assertTrue($again->contains('Clear search'), 'The second load still offers the clear button.');

        // And the refresh of the still-bare URL (the address bar the rewrite
        // may not have reached yet) keeps the filter too - every bare load
        // replays, so the view cannot fall out by reloading.
        $refreshed = $admin->get('/?page=tasks');
        $this->assertTrue($refreshed->contains('#' . $alpha . ' · Alpha search token'), 'The bare refresh keeps the remembered filter (#188).');
        $this->assertFalse($refreshed->contains('#' . $beta . ' · Beta item'), 'The bare refresh really filters.');
    }

    public function test_the_clear_button_drops_the_stored_selection(): void
    {
        $admin = $this->adminSession();
        $this->createTaskRow();

        $admin->get('/?page=tasks&q=Alpha+search');
        $cleared = $admin->get('/?page=tasks&clear_search=1');
        $this->assertSame(200, $cleared->status);
        $this->assertFalse($cleared->contains('Clear search'), 'A pristine view offers no clear button.');
        $this->assertTrue($cleared->contains('Beta item'), 'The cleared view renders the plain list.');

        // The stored selection is really gone: the return from elsewhere
        // shows the plain list again.
        $admin->taskPage(1);
        $back = $admin->get('/?page=tasks');
        $this->assertTrue($back->contains('Beta item'), 'After the clear the plain list stays.');
        $this->assertFalse($back->contains('value="Alpha search"'), 'The remembered term is gone.');
    }

    public function test_the_saved_search_dropdown_carries_the_not_selected_entry(): void
    {
        $admin = $this->adminSession();
        $this->createTaskRow();

        $admin->post('/?page=tasks', [
            'action' => 'save_search',
            'save_page' => 'tasks',
            'name' => 'Alpha by title',
            'q' => 'Alpha search',
        ]);
        $list = $admin->get('/?page=tasks');
        $this->assertTrue($list->contains('- Not selected -'), 'The dropdown carries the not-selected entry.');
        $this->assertTrue($list->contains('href="?page=tasks&amp;clear_search=1"'), 'The entry points at the clear endpoint.');

        // Opening a saved search stores it: the return from elsewhere
        // re-opens the saved search's view.
        $admin->get('/?page=tasks&q=Alpha+search');
        $admin->taskPage(1);
        $back = $admin->get('/?page=tasks');
        $this->assertTrue($back->contains('value="Alpha search"'), 'The picked saved search rides the session.');
        $this->assertFalse($back->contains('Beta item'), 'The picked saved search really filters.');

        // - Not selected - clears it.
        $admin->get('/?page=tasks&clear_search=1');
        $admin->taskPage(1);
        $plain = $admin->get('/?page=tasks');
        $this->assertTrue($plain->contains('Beta item'), 'After the not-selected pick the plain list renders.');
    }

    public function test_the_kanban_status_filter_survives_a_round_trip(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Todo item');
        $admin->createTask('Progress item', ['status_id' => '2']);

        $filtered = $admin->get('/?page=kanban&status[]=1');
        $this->assertTrue($filtered->contains($this->columnHeader('TODO')));
        $this->assertFalse($filtered->contains($this->columnHeader('IN PROGRESS')), 'The unselected column is gone.');

        $admin->taskPage(1);
        $back = $admin->get('/?page=kanban');
        $this->assertTrue($back->contains($this->columnHeader('TODO')));
        $this->assertFalse($back->contains($this->columnHeader('IN PROGRESS')), 'The remembered status filter renders again.');
        // #52: the status options carry their workflow scope attrs before the mark.
        $tbSeedWf = (int)TestServer::pdo()->query('SELECT id FROM workflows ORDER BY id LIMIT 1')->fetchColumn();
        $tbSeedDept = (int)TestServer::pdo()->query('SELECT department_id FROM workflows WHERE id=' . $tbSeedWf)->fetchColumn();
        $this->assertTrue($back->contains('value="1" data-wf="' . $tbSeedWf . '" data-dept="' . $tbSeedDept . '" selected'), 'The filter dropdown marks the remembered pick.');
    }

    public function test_the_realtime_refresh_poll_replays_the_stored_view(): void
    {
        // Task #126: the #51 refresh poll re-fetches the bare kanban URL the
        // visitor is sitting on. A poll is not a navigation - without the
        // replay it swapped the filtered board for the plain one a few
        // seconds after the page load, so the board "forgot" the saved
        // search's status filter while the user was hanging on it.
        $admin = $this->adminSession();
        $admin->createTask('Todo item');
        $admin->createTask('Progress item', ['status_id' => '2']);

        $admin->get('/?page=kanban&status[]=1');
        $admin->taskPage(1);
        $loaded = $admin->get('/?page=kanban');
        $this->assertTrue($loaded->contains($this->columnHeader('TODO')), 'The page loads filtered, as reported.');

        // The poll the browser sends every refresh interval (#51) carries the
        // marker header now: the stored view replays and the swapped region
        // keeps exactly the columns the visitor was watching.
        $poll = $admin->http->getWithHeaders('/?page=kanban', ['X-TB-List-Refresh: 1']);
        $this->assertTrue($poll->contains($this->columnHeader('TODO')), 'The poll renders the filtered board (#126).');
        $this->assertFalse($poll->contains($this->columnHeader('IN PROGRESS')), 'The unselected column never comes back through the poll.');

        // The refresh script really sends the marker (pin the contract).
        $this->assertTrue($loaded->contains("headers: {'X-TB-List-Refresh': '1'}"), 'The refresh fetch announces itself.');

        // #188: the marker no longer gates anything server-side - a bare
        // request of a list page replays with or without it, the plain board
        // the old consecutive-visit escape produced is gone.
        $bare = $admin->get('/?page=kanban');
        $this->assertTrue($bare->contains($this->columnHeader('TODO')), 'A bare navigation replays the stored board (#188).');
        $this->assertFalse($bare->contains($this->columnHeader('IN PROGRESS')), 'The unselected column stays gone without the marker too.');
    }

    public function test_the_replayed_view_pagination_keeps_the_filters(): void
    {
        $admin = $this->adminSession();
        for ($i = 1; $i <= 25; $i++) {
            $admin->createTask('Alpha search token ' . $i);
        }

        $admin->get('/?page=tasks&q=Alpha+search');
        $admin->taskPage(1);
        $back = $admin->get('/?page=tasks');
        $this->assertTrue($back->contains('Page 1 of 2'), 'The remembered filter paginates.');
        $this->assertTrue((bool)preg_match('/href="\?page=tasks&amp;q=Alpha\+search&amp;p=2"/', $back->body), 'The pagination links carry the remembered filters.');
    }

    public function test_the_users_page_round_trips_its_filters(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=admin', [
            'action' => 'add_user',
            'username' => 'worker',
            'display_name' => 'Worker',
            'password' => 'WorkerPass12345',
            'role' => 'user',
        ]);

        $filtered = $admin->get('/?page=users&q=worker');
        $this->assertTrue($filtered->contains('Worker'));
        $admin->taskPage(1);
        $back = $admin->get('/?page=users');
        $this->assertTrue($back->contains('value="worker"'), 'The users search carries the remembered term.');
        $this->assertTrue($back->contains('Clear search'), 'The users page offers the clear button.');
        $admin->get('/?page=users&clear_search=1');
        $admin->taskPage(1);
        $plain = $admin->get('/?page=users');
        $this->assertFalse($plain->contains('value="worker"'), 'The clear dropped the users selection.');
    }

    private function createTaskRow(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Alpha search token');
        $admin->createTask('Beta item');
    }

    private function columnHeader(string $statusName): string
    {
        // The same header shape KanbanBoardTest pins (#66 markup).
        return '<div class="card-header bg-transparent d-flex justify-content-between align-items-center py-2">'
            . '<div class="d-flex align-items-center gap-2"><span class="badge border" style="background-color:#6c757d;color:#ffffff">' . $statusName . '</span>';
    }
}
