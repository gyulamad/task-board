<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\TestServer;

/**
 * Task #154: the kanban board cards are native HTML5 draggables and every
 * column body is a drop zone - a drop changes the card's status (across
 * columns) or its order inside the column. The JS only places the card and
 * submits the column's new DOM order; the move_kanban_task action does the
 * real work server-side: the submitted visible order ranks 1..N, the hidden
 * (filtered-out) tasks of the column follow appended in their previous board
 * order, the status move writes the same audit rows the #153 quick change
 * writes, the reorder writes a kanban_order row with human-readable
 * positions, and a drop that changes nothing writes nothing at all. Since
 * #175 the move redirects back to the very URL the drop came from, so the
 * board's active filter survives every drag.
 */
final class KanbanDragDropTest extends E2eTestCase
{
    private function board(string $suffix = ''): string
    {
        return $this->adminSession()->get('/?page=kanban' . $suffix)->body;
    }

    private function columnHeader(string $statusName): string
    {
        return '<div class="card-header bg-transparent d-flex justify-content-between align-items-center py-2">'
            . '<div class="d-flex align-items-center gap-2"><span class="badge border" style="background-color:#6c757d;color:#ffffff">' . $statusName . '</span>';
    }

    private function taskCardLink(int $taskId, string $title): string
    {
        return 'href="?page=task&id=' . $taskId . '">#' . $taskId . ' · ' . $title . '</a>';
    }

    private function ranks(): array
    {
        $rows = TestServer::pdo()->query('SELECT id, status_id, kanban_rank FROM tasks ORDER BY id')->fetchAll();
        $ranks = [];
        foreach ($rows as $row) $ranks[(int)$row['id']] = [(int)$row['status_id'], (int)$row['kanban_rank']];
        return $ranks;
    }

    public function test_the_board_renders_draggable_cards_and_drop_zone_columns(): void
    {
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Draggable item', ['workflow_id' => $this->generalWfId()]);

        $body = $this->board();
        $this->assertStringContainsString('draggable="true" data-task-id="' . $taskId . '" data-tb-kanban-card', $body, 'The cards are HTML5 draggables carrying their task id.');
        $this->assertStringContainsString('data-status-id="1" data-tb-kanban-column', $body, 'The column bodies are drop zones carrying their status id.');
        $this->assertStringContainsString("field('csrf',(document.querySelector('input[name=\"csrf\"]')||{}).value||'')", $body, 'The drop form reuses the page session CSRF token.');
        $this->assertStringContainsString("field('action','move_kanban_task')", $body, 'The drop script posts the move_kanban_task action.');
        $this->assertStringContainsString('.tb-kanban-dragging{opacity:.45}', $body, 'The dragging visual is defined.');
        $this->assertStringContainsString('Drag a card onto another column', $body, 'The footer hint explains the gesture.');
        // The collapse toggle (pre-#154 behaviour) stays untouched.
        $this->assertStringContainsString('name="action" value="toggle_kanban_column"', $body);
    }

    public function test_the_board_ships_the_touch_drag_path_for_phones_and_tablets(): void
    {
        // #154 v2: the native HTML5 drag never fires on touch devices, so the
        // board ships a pointer/touch path beside it - press and hold picks the
        // card up, the card follows the finger, the column under it lights up
        // and the same move_kanban_task form is submitted on lift. The mouse
        // keeps the HTML5 path, so desktop behaviour is unchanged.
        $this->adminSession();
        $body = $this->board();
        $this->assertStringContainsString("e.pointerType==='mouse')return", $body, 'The mouse keeps the native HTML5 drag path.');
        $this->assertStringContainsString('PICK_DELAY', $body, 'The press-and-hold pick-up delay is defined.');
        $this->assertStringContainsString("field('action','move_kanban_task')", $body, 'The touch drop submits the same move_kanban_task action.');
        $this->assertStringContainsString("field('status_id',column.getAttribute('data-status-id')||'')", $body, 'The touch drop carries the target column status id.');
        $this->assertStringContainsString('.tb-kanban-over{outline:2px dashed', $body, 'The column highlight visual is defined.');
        $this->assertStringContainsString(".tb-kanban-noselect{-webkit-touch-callout:none", $body, 'The pick-up suppresses the long-press callout.');
        $this->assertStringContainsString('{passive:false}', $body, 'The touchmove scroll blocker is registered non-passive.');
        $this->assertStringContainsString('press and hold a card', $body, 'The footer hint explains the touch gesture.');
    }

    public function test_a_drop_into_another_column_moves_the_task_with_the_full_audit_trail(): void
    {
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Moving item', ['workflow_id' => $this->generalWfId()]);

        $response = $this->adminSession()->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'id' => (string)$taskId, 'status_id' => '2', 'order' => [(string)$taskId],
        ]);
        $this->assertSame(302, $response->status, 'The drop redirects back to the board.');
        $this->assertStringContainsString('page=kanban', (string)$response->header('location'));

        $ranks = $this->ranks();
        $this->assertSame([2, 1], $ranks[$taskId], 'The task moved to IN PROGRESS with rank 1.');

        $page = $this->adminSession()->get('/?page=task&id=' . $taskId);
        $this->assertStringContainsString('Kanban board updated.', $page->body, 'The confirmation ribbon renders.');
        $tbList = $this->adminSession()->get('/?page=task_history&task=' . $taskId);
        $this->assertStringContainsString('The followings are changed: Status. Status changed from &quot;TODO&quot; to &quot;IN PROGRESS&quot;.', $tbList->body, 'The event sentence matches the full save shape, on the per-ticket history list (#142).');
        $this->assertStringContainsString('Field &quot;status&quot;: from &quot;TODO&quot; to &quot;IN PROGRESS&quot;', $tbList->body, 'The status audit row renders on the per-ticket history list (#142).');
        $this->assertStringNotContainsString('Field &quot;kanban_order&quot;', $page->body . $tbList->body, 'A 1-to-1 column move changes no position, so no kanban_order row exists.');
    }

    public function test_a_reorder_inside_a_column_ranks_the_column_and_writes_the_kanban_order_row(): void
    {
        $this->adminSession();
        $first = $this->adminSession()->createTask('First item', ['workflow_id' => $this->generalWfId()]);
        $second = $this->adminSession()->createTask('Second item', ['workflow_id' => $this->generalWfId()]);

        // Pre-drop the column renders in its updated_at DESC order, so the
        // newer Second item sits at position 1 and the First item at position
        // 2. The drop lifts the First card above it: the submitted column
        // order (the same order the #154 drop JS collects from the DOM)
        // ranks 1..N, so the dragged card takes position 1 and the reorder
        // writes the kanban_order audit row naming both positions.
        $response = $this->adminSession()->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'id' => (string)$first, 'status_id' => '1', 'order' => [(string)$first, (string)$second],
        ]);
        $this->assertSame(302, $response->status);
        $ranks = $this->ranks();
        $this->assertSame([1, 1], $ranks[$first], 'The dragged card now leads the column.');
        $this->assertSame([1, 2], $ranks[$second], 'The second card follows it.');

        $body = $this->board();
        $this->assertTrue(
            strpos($body, $this->taskCardLink($first, 'First item')) < strpos($body, $this->taskCardLink($second, 'Second item')),
            'The board renders the manual order.'
        );

        // The reorder's audit, read straight from the table: one field row
        // naming both positions (the rendered-sentence shape is pinned by the
        // cross-column move test above).
        $rows = TestServer::pdo()->query("SELECT field, old_value, new_value FROM task_history WHERE task_id=$first AND field IS NOT NULL ORDER BY id")->fetchAll();
        $this->assertCount(1, $rows, 'Only the kanban_order field row - a pure reorder writes no status row.');
        $this->assertSame('kanban_order', $rows[0]['field']);
        $this->assertSame('position 2 in TODO', $rows[0]['old_value']);
        $this->assertSame('position 1 in TODO', $rows[0]['new_value']);
    }

    public function test_a_drop_that_changes_nothing_writes_no_history_row(): void
    {
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Steady item', ['workflow_id' => $this->generalWfId()]);

        $before = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM task_history WHERE task_id=$taskId")->fetchColumn();
        $response = $this->adminSession()->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'id' => (string)$taskId, 'status_id' => '1', 'order' => [(string)$taskId],
        ]);
        $this->assertSame(302, $response->status);
        $page = $this->adminSession()->get('/?page=kanban');
        $this->assertStringContainsString('The kanban board did not change.', $page->body, 'The no-op says so honestly.');
        $after = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM task_history WHERE task_id=$taskId")->fetchColumn();
        $this->assertSame($before, $after, 'A no-op drop writes no row.');
    }

    public function test_a_drop_under_filters_appends_the_hidden_tasks_after_the_arranged_row(): void
    {
        $this->adminSession();
        $workerId = $this->createWorker('worker', 'Worker User', 'WorkerPass12345');
        $moved = $this->adminSession()->createTask('Filtered move', ['assignees' => ['1'], 'workflow_id' => $this->generalWfId()]);
        $visible = $this->adminSession()->createTask('Visible peer', ['status_id' => '2', 'assignees' => ['1'], 'workflow_id' => $this->generalWfId()]);
        $hidden = $this->adminSession()->createTask('Hidden peer', ['status_id' => '2', 'assignees' => [(string)$workerId], 'workflow_id' => $this->generalWfId()]);

        // The assignee filter shows only the admin-assigned cards, so the
        // submitted IN PROGRESS order can only name the visible peer - the
        // worker's card stays hidden and must not interleave.
        $response = $this->adminSession()->post('/?page=kanban&assignee=1', [
            'action' => 'move_kanban_task', 'id' => (string)$moved, 'status_id' => '2', 'order' => [(string)$visible],
        ]);
        $this->assertSame(302, $response->status);
        $ranks = $this->ranks();
        $this->assertSame([2, 1], $ranks[$visible], 'The visible peer keeps the arranged first position.');
        $this->assertSame([2, 2], $ranks[$moved], 'The dragged card lands right behind it.');
        $this->assertSame([2, 3], $ranks[$hidden], 'The hidden peer follows appended - never interleaved into the arranged row.');
    }

    public function test_a_drop_returns_the_visitor_to_the_filtered_board_they_dragged_on(): void
    {
        // #175: kanban drag drop to another column clears the filter. The drop
        // posts to the current URL, but the move action redirected to the bare
        // ?page=kanban - a consecutive bare visit the #113 replay rules never
        // restore - so every drag silently dropped the active filter. The move
        // now redirects to the very URL the drop came from, filters included.
        // The admin session is taken from adminSession() directly, so this
        // case works on trees without the #172 test-side session fixes.
        $admin = $this->adminSession();
        $moved = $admin->createTask('Filtered drag alpha', ['workflow_id' => $this->generalWfId()]);
        $other = $admin->createTask('Filtered drag beta', ['workflow_id' => $this->generalWfId()]);

        $response = $admin->post('/?page=kanban&q=alpha', [
            'action' => 'move_kanban_task', 'id' => (string)$moved, 'status_id' => '2', 'order' => [(string)$moved],
        ]);
        $this->assertSame(302, $response->status);
        $this->assertSame('/?page=kanban&q=alpha', (string)$response->header('location'), 'The move redirects back to the filtered board, not the plain one.');

        $body = $admin->get('/?page=kanban&q=alpha')->body;
        $this->assertStringContainsString($this->taskCardLink($moved, 'Filtered drag alpha'), $body, 'The moved card renders on the returned board.');
        $this->assertStringContainsString('Kanban board updated.', $body, 'The confirmation ribbon renders on the filtered board.');
        $this->assertStringNotContainsString($this->taskCardLink($other, 'Filtered drag beta'), $body, 'The q filter survived the drop - the non-matching card stays hidden.');
    }

    public function test_the_no_change_drop_keeps_the_filter_too(): void
    {
        // #175: the no-op exit used the same bare redirect, so even a drop that
        // changed nothing cleared the filter. It returns to the filtered board
        // as well, with its honest ribbon.
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Steady filtered card', ['workflow_id' => $this->generalWfId()]);

        $response = $admin->post('/?page=kanban&q=steady', [
            'action' => 'move_kanban_task', 'id' => (string)$taskId, 'status_id' => '1', 'order' => [(string)$taskId],
        ]);
        $this->assertSame(302, $response->status);
        $this->assertSame('/?page=kanban&q=steady', (string)$response->header('location'), 'The no-change move redirects back to the filtered board.');
        $this->assertStringContainsString('The kanban board did not change.', $admin->get('/?page=kanban&q=steady')->body);
    }

    public function test_a_drop_round_trip_keeps_the_advanced_panel_closed_when_it_was_closed(): void
    {
        // #175 round 2 (the 12:24 report): "Also the filter opens (which is
        // wrong, it should stay closed)". The v1 fix redirects to the very URL
        // the drop came from, but that explicit request carries the advanced
        // keys - so the #48 rule popped the panel open on every drag, even
        // though the visitor dragged with it closed. The drop form now appends
        // adv=1/0 (the panel state the visitor dragged on) and the filter card
        // pins the area state to an explicit adv before the #48/#119 guesses.
        $admin = $this->adminSession();
        $moved = $admin->createTask('Panel closed drag', ['assignees' => ['1'], 'workflow_id' => $this->generalWfId()]);
        // The peer must NOT match the assignee=1 filter - the 12:24 report's
        // "non-matching card stays hidden" is only true for a card outside the
        // filter. The v2 authoring fixture assigned it user 1 as well, which
        // made the card legitimately visible and its own pin impossible
        // (caught by the release suite run, documented on the task).
        $other = $admin->createTask('Panel closed peer', ['workflow_id' => $this->generalWfId()]);

        $response = $admin->post('/?page=kanban&assignee=1&adv=0', [
            'action' => 'move_kanban_task', 'id' => (string)$moved, 'status_id' => '2', 'order' => [(string)$moved],
        ]);
        $this->assertSame(302, $response->status);
        $this->assertSame('/?page=kanban&assignee=1&adv=0', (string)$response->header('location'), 'The redirect rides the same URL including the pinned panel state.');

        $body = $admin->get('/?page=kanban&assignee=1&adv=0')->body;
        $this->assertStringContainsString('<div class="collapse" id="advanced-filters">', $body, 'The advanced area stays closed - the state the visitor dragged on.');
        $this->assertStringNotContainsString('<div class="collapse show" id="advanced-filters">', $body, 'No auto-expansion on the returned board.');
        $this->assertStringContainsString('<span class="badge text-bg-info ms-1">on</span>', $body, 'The toggle keeps its honest "on" badge - the filter itself still applies (#119 idea).');
        $this->assertStringContainsString($this->taskCardLink($moved, 'Panel closed drag'), $body, 'The moved card renders - the assignee filter survived.');
        $this->assertStringNotContainsString($this->taskCardLink($other, 'Panel closed peer'), $body, 'The non-matching card stays hidden.');

        // #236: a request that carries the advanced keys but no adv key now
        // follows the panel state the visitor expressed (the adv=0 drop above
        // remembered "closed" in the session slot) instead of re-guessing it
        // open. The #48 guess itself remains the fresh-session fallback - no
        // state expressed this session - and that fallback is pinned by
        // AdvancedFilterToggleTest::test_active_advanced_filters_open_the_area_expanded.
        $plain = $admin->post('/?page=kanban&assignee=1', [
            'action' => 'move_kanban_task', 'id' => (string)$moved, 'status_id' => '2', 'order' => [(string)$moved],
        ]);
        $this->assertSame(302, $plain->status);
        $this->assertSame('/?page=kanban&assignee=1', (string)$plain->header('location'));
        $body = $admin->get('/?page=kanban&assignee=1')->body;
        $this->assertStringContainsString('<div class="collapse" id="advanced-filters">', $body, 'No adv param: the keyless render follows the remembered closed state (#236) - the report\'s refresh sequence.');
        $this->assertStringNotContainsString('<div class="collapse show" id="advanced-filters">', $body, 'The #48 guess no longer shoves the panel open after a drag expressed the state.');
        $this->assertStringContainsString('<span class="badge text-bg-info ms-1">on</span>', $body, 'The toggle keeps its honest "on" badge - the filter itself still applies.');
    }

    public function test_a_drop_round_trip_with_the_panel_open_keeps_it_open(): void
    {
        // The mirror case: a visitor dragging with the panel open must not see
        // it collapse on the returned board - adv=1 pins it open.
        $admin = $this->adminSession();
        $moved = $admin->createTask('Panel open drag', ['assignees' => ['1'], 'workflow_id' => $this->generalWfId()]);

        $response = $admin->post('/?page=kanban&assignee=1&adv=1', [
            'action' => 'move_kanban_task', 'id' => (string)$moved, 'status_id' => '2', 'order' => [(string)$moved],
        ]);
        $this->assertSame(302, $response->status);
        $this->assertSame('/?page=kanban&assignee=1&adv=1', (string)$response->header('location'));

        $body = $admin->get('/?page=kanban&assignee=1&adv=1')->body;
        $this->assertStringContainsString('<div class="collapse show" id="advanced-filters">', $body, 'The advanced area stays open - the state the visitor dragged on.');
    }

    public function test_a_replayed_stored_view_remembers_the_panel_state(): void
    {
        // The #236 contract: the panel state lives in its own session slot,
        // written from the drop round-trip's pinned adv=1/0 (#175 v2) by
        // tb_list_view_boot() and from the toggle's ?page=adv_state
        // announcements - the stored view keeps holding the FILTERS only, so
        // a bare replay decides the panel from the slot: the drag to open
        // survives the menu re-click (the pre-#236 #119 replay rule would
        // have kept it closed and the open state would have been lost).
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Replay panel drag', ['assignees' => ['1'], 'workflow_id' => $this->generalWfId()]);

        // A no-op drop is enough: boot remembers adv=1 in the slot and the
        // capture refreshes the stored view with assignee=1 (no adv in it).
        $response = $admin->post('/?page=kanban&assignee=1&adv=1', [
            'action' => 'move_kanban_task', 'id' => (string)$taskId, 'status_id' => '1', 'order' => [(string)$taskId],
        ]);
        $this->assertSame(302, $response->status);

        $admin->get('/?page=tasks');
        $body = $admin->get('/?page=kanban')->body;
        $this->assertStringContainsString('<div class="collapse show" id="advanced-filters">', $body, 'The replayed view pins the panel open - the remembered drag beats the #119 replay rule.');
        $stored = TestServer::pdo()->prepare("SELECT view_query FROM user_list_views WHERE page='kanban' AND user_id=?");
        $stored->execute([$this->userId('admin')]);
        $this->assertStringNotContainsString('adv=', (string)$stored->fetchColumn(), 'The stored view holds the filters only - the panel state never rides in it.');
    }

    public function test_the_drop_scripts_carry_the_scroll_and_panel_state_fixes(): void
    {
        // The scroll half of the 12:24 report: "when I drag a task the whole
        // page refreshes jumping to the top so it's no longer there what I
        // want to see". The E2E harness drives the HTTP round-trip, not the
        // browser, so the client-side half is pinned by markup: both drop
        // paths build the drop URL with the adv append, both store the scroll
        // position before submitting, and the reader restores it once.
        $this->adminSession();
        $body = $this->board();
        $this->assertStringContainsString("dropUrl+=(window.location.search?'&':'?')+'adv='+(adv&&adv.classList.contains('show')?'1':'0')", $body, 'The mouse drop appends the advanced panel state.');
        $this->assertStringContainsString("sessionStorage.setItem('tb-kanban-return-scroll',String(Math.round(window.scrollY||0)))", $body, 'The mouse drop stores the scroll position.');
        $this->assertStringContainsString("if(!document.querySelector('#tb-list-region'))return", $body, 'The scroll reader is a kanban-scoped no-op elsewhere.');
        $this->assertStringContainsString("sessionStorage.getItem('tb-kanban-return-scroll')", $body, 'The reader restores the stored position.');
        $this->assertStringContainsString('window.scrollTo(0,saved)', $body, 'The restore scrolls the returned board back.');
        // #140: three drop paths now store the markers - the mouse single
        // drop, the multi drop's fallback form and the touch path. The count
        // pin grew with the multi fallback; the reader still restores once.
        $this->assertSame(3, substr_count($body, "sessionStorage.setItem('tb-kanban-return-scroll'"), 'All three drop paths (mouse single, multi, touch) store the scroll position.');
        $this->assertSame(3, substr_count($body, "+'adv='+(adv&&adv.classList.contains('show')?'1':'0')"), 'All three drop paths pin the advanced panel state.');
    }

    public function test_the_kanban_drag_shows_the_landing_gap_and_the_restore_is_instant(): void
    {
        // Task #228: "We need a placeholder shown where we will drop the item"
        // and the post-drop reload must not glide. The E2E harness cannot run
        // the drag, so the client-side half is pinned by markup: the mouse
        // drop path builds the gap through the shared TBDD core (the same
        // placeholder the reorder lists show), moves it per column with the
        // midpoint rule, the drop lands the card exactly where the gap stood,
        // and the #175 scroll restore pins behavior:'instant' - the page css
        // ships Bootstrap's :root{scroll-behavior:smooth}, which made the
        // two-argument scrollTo animate the whole glide on every return.
        $this->adminSession();
        $body = $this->board();
        $this->assertStringContainsString('window.TBDD', $body, 'The kanban page emits the shared drag & drop core (#228).');
        $this->assertStringContainsString("if(!gap)gap=TBDD.gap('div','data-tb-kanban-gap','tb-kanban-gap')", $body, 'The mouse drag builds the landing gap through the shared core.');
        $this->assertStringContainsString('.tb-kanban-gap{height:34px;border:2px dashed', $body, 'The gap visual is defined page-scoped.');
        $this->assertStringContainsString('var target=TBDD.target(TBDD.rows(column,\'data-tb-kanban-card\',dragged),e.clientY);', $body, 'The gap follows the pointer per column with the shared midpoint rule.');
        $this->assertStringContainsString('if(gap&&gap.parentNode===column){column.insertBefore(dragged,gap);}', $body, 'The drop lands exactly where the gap showed.');
        $this->assertStringContainsString('removeGap();', $body, 'The gap leaves with the drag (dragend and drop).');
        $this->assertStringContainsString("window.scrollTo({top:saved,left:0,behavior:'instant'})", $body, 'The scroll restore pins an instant jump - no smooth glide on the returned board.');
        $this->assertStringContainsString("root.style.scrollBehavior='auto'", $body, 'The fallback path flips the computed smooth behavior off for the jump.');
        $this->assertStringContainsString('.tb-kanban-dragging{opacity:.45}', $body, 'The dragging visual is unchanged.');
    }

    public function test_an_archived_task_is_refused_by_the_move_action(): void
    {
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Archived move', ['workflow_id' => $this->generalWfId()]);
        $this->adminSession()->post('/?page=task&id=' . $taskId, ['action' => 'archive_task', 'id' => (string)$taskId, 'return' => '?']);

        $response = $this->adminSession()->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'id' => (string)$taskId, 'status_id' => '2', 'order' => [(string)$taskId],
        ]);
        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('This task is archived and read-only. Restore it from the archive first.', $response->body);
        $this->assertSame([1, 0], $this->ranks()[$taskId], 'The archived task keeps its status and rank.');
    }

    public function test_the_move_action_refuses_an_unknown_status_and_a_malformed_order(): void
    {
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Bad move', ['workflow_id' => $this->generalWfId()]);

        $response = $this->adminSession()->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'id' => (string)$taskId, 'status_id' => '999', 'order' => [(string)$taskId],
        ]);
        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('alert alert-danger', $response->body);
        $this->assertStringContainsString('Choose a valid status.', $response->body);
        $this->assertSame([1, 0], $this->ranks()[$taskId]);

        // Archived ids in a crafted order list are dropped, not ranked: the
        // move itself still lands for the live task.
        $peer = $this->adminSession()->createTask('Live peer', ['workflow_id' => $this->generalWfId()]);
        $this->adminSession()->post('/?page=task&id=' . $peer, ['action' => 'archive_task', 'id' => (string)$peer, 'return' => '?']);
        $response = $this->adminSession()->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'id' => (string)$taskId, 'status_id' => '2', 'order' => [(string)$peer, (string)$taskId],
        ]);
        $this->assertSame(302, $response->status);
        $ranks = $this->ranks();
        $this->assertSame([2, 1], $ranks[$taskId], 'The live task took the first real position.');
        $this->assertSame(1, $ranks[$peer][0], 'The archived peer is not moved by a crafted list.');
    }

    public function test_a_failed_drop_names_the_failure_on_the_card_that_did_not_move(): void
    {
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Failed drop marker', ['workflow_id' => $this->generalWfId()]);

        $response = $this->adminSession()->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'id' => (string)$taskId, 'status_id' => '999', 'order' => [(string)$taskId],
        ]);
        $this->assertSame(200, $response->status, 'The failure re-renders the board as before.');
        $this->assertStringContainsString('alert alert-danger', $response->body);
        $this->assertStringContainsString('Choose a valid status.', $response->body);
        // #196: the failure must be visible WHERE THE STATUS IS DISPLAYED - on the very card that failed
        // to move (it stayed in its column), not only in the page banner a scanning eye skips past.
        // #228 v2 re-cut: the needle is the RENDERED marker's div-open shape, not the bare attribute
        // name - the board's shipped in-place alert builder (the fetch path's refusal branch) legitimately
        // carries the attribute name in its source, and the pin's intent is the RENDERED marker.
        $this->assertStringContainsString('mb-0 small" data-tb-status-save-error>', $response->body, 'The board carries the rendered failure marker.');
        $cardPos = strpos($response->body, 'data-task-id="' . $taskId . '"');
        $markerPos = strpos($response->body, 'mb-0 small" data-tb-status-save-error>');
        $this->assertNotFalse($cardPos);
        $this->assertNotFalse($markerPos);
        $this->assertTrue($cardPos < $markerPos, 'The marker renders on the very card that failed to move.');
        $this->assertStringContainsString('Move failed:', $response->body);
        $this->assertStringContainsString('The card stayed where it was.', $response->body);
        $this->assertSame([1, 0], $this->ranks()[$taskId], 'The card stayed in its column.');

        // The marker is the failed request's own: a follow-up GET renders the board honestly.
        // (#228 v2 re-cut: the rendered-marker needle, see the note above.)
        $page = $this->adminSession()->get('/?page=kanban');
        $this->assertStringNotContainsString('mb-0 small" data-tb-status-save-error>', $page->body, 'No stale marker on a fresh board load.');
    }

    public function test_a_successful_drop_shows_no_failure_marker(): void
    {
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Clean drop marker', ['workflow_id' => $this->generalWfId()]);

        $response = $this->adminSession()->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'id' => (string)$taskId, 'status_id' => '2', 'order' => [(string)$taskId],
        ]);
        $this->assertSame(302, $response->status);
        $page = $this->adminSession()->get('/?page=kanban');
        // #228 v2 re-cut: the rendered-marker needle - the shipped in-place alert builder carries the
        // attribute name in its source; this pin's intent is the rendered marker, absent on a clean board.
        $this->assertStringNotContainsString('mb-0 small" data-tb-status-save-error>', $page->body, 'A successful drop never shows a failure marker.');
        $this->assertSame([2, 1], $this->ranks()[$taskId], 'The move itself landed.');
    }

    public function test_the_move_action_refuses_an_unknown_task(): void
    {
        $this->adminSession();
        $response = $this->adminSession()->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'id' => '9999', 'status_id' => '2', 'order' => ['9999'],
        ]);
        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('Task not found.', $response->body);
    }

    public function test_fresh_installs_carry_the_kanban_rank_column(): void
    {
        $this->adminSession();
        $pdo = TestServer::pdo();
        $isMysql = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
        $names = $isMysql
            ? array_map(fn(array $c): string => (string)$c['Field'], $pdo->query('SHOW COLUMNS FROM tasks')->fetchAll(\PDO::FETCH_ASSOC))
            : array_map(fn(array $c): string => (string)$c['name'], $pdo->query('PRAGMA table_info(tasks)')->fetchAll(\PDO::FETCH_ASSOC));
        $this->assertContains('kanban_rank', $names, 'schema.sql creates the kanban_rank column (and the boot-time self-heal adds it on upgraded boards).');
    }

    private function userId(string $username): int
    {
        $s = TestServer::pdo()->prepare('SELECT id FROM users WHERE username=?');
        $s->execute([$username]);
        $rows = $s->fetchAll(\PDO::FETCH_COLUMN);
        $s->closeCursor();
        $this->assertNotEmpty($rows, 'User ' . $username . ' does not exist.');
        return (int)$rows[0];
    }

    private function createWorker(string $username, string $display, string $password): int
    {
        $admin = $this->adminSession();
        $admin->post('/?page=admin', [
            'action' => 'add_user', 'username' => $username,
            'display_name' => $display, 'password' => $password, 'role' => 'user',
        ]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='" . $username . "'")->fetchColumn();
        $this->assertGreaterThan(0, $id, 'The test user was created.');
        return $id;
    }

    public function test_a_fetch_drop_answers_json_in_place_and_leaves_no_stale_flash(): void
    {
        // #228 v2: the drop no longer reloads the page - the JS sends the move
        // with tb_ajax=1 and the action answers ONE JSON body instead of the
        // redirect+flash round-trip. The message text is the same the
        // round-trip would flash, the move and its audit rows land exactly as
        // before, and no flash is queued afterwards: one that outlived the
        // fetch would pop as a stale toast on some later navigation - the
        // message was delivered in the response body, nowhere else.
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Fetch moved item', ['workflow_id' => $this->generalWfId()]);
        $eventsBefore = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM task_history WHERE task_id=$taskId AND field IS NULL")->fetchColumn();

        $response = $this->adminSession()->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'tb_ajax' => '1', 'id' => (string)$taskId, 'status_id' => '2', 'order' => [(string)$taskId],
        ]);
        $this->assertSame(200, $response->status, 'The fetch path answers in place - no redirect.');
        $this->assertStringContainsString('application/json', (string)$response->header('content-type'), 'The body is JSON.');
        $data = json_decode($response->body, true);
        $this->assertSame(['ok' => true, 'message' => 'Kanban board updated.'], $data, 'The success payload carries the same text the flash would carry.');

        $ranks = $this->ranks();
        $this->assertSame([2, 1], $ranks[$taskId], 'The move persisted exactly like the form path.');

        // The bookkeeping is unchanged - only the ANSWER differs.
        $rows = TestServer::pdo()->query("SELECT field FROM task_history WHERE task_id=$taskId AND field IS NOT NULL")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['status'], $rows, 'The status audit row exists.');
        $events = TestServer::pdo()->query("SELECT COUNT(*) FROM task_history WHERE task_id=$taskId AND field IS NULL")->fetchColumn();
        $this->assertSame(1, (int)$events - $eventsBefore, 'One event row lands for the move, as before.');

        // No stale flash: a later navigation renders no success toast and no
        // message text anywhere.
        $page = $this->adminSession()->get('/?page=kanban');
        $this->assertStringNotContainsString('data-tb-toast="auto"', $page->body, 'No success toast renders on a later navigation.');
        $this->assertStringNotContainsString('Kanban board updated.', $page->body, 'The message text lingers nowhere.');
    }

    public function test_a_fetch_drop_refusal_answers_json_and_stays_put(): void
    {
        // The refusal answers in place too: the payload names what went wrong
        // (the text the #196 round-trip carries), the task keeps its column,
        // and the session stays clean - the client reverts the DOM move and
        // renders the alert on the card from the response body.
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Refused fetch move', ['workflow_id' => $this->generalWfId()]);

        $response = $this->adminSession()->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'tb_ajax' => '1', 'id' => (string)$taskId, 'status_id' => '99999', 'order' => [(string)$taskId],
        ]);
        $this->assertSame(200, $response->status, 'The refusal answers in place - no redirect.');
        $this->assertStringContainsString('application/json', (string)$response->header('content-type'));
        $data = json_decode($response->body, true);
        $this->assertSame(['ok' => false, 'message' => 'Choose a valid status.'], $data, 'The refusal payload names what went wrong.');

        $ranks = $this->ranks();
        $this->assertSame([1, 0], $ranks[$taskId], 'The task keeps its column.');

        // The session stays clean after a refusal as well (the rendered-shape
        // needles: the shipped JS source mentions the toast/alert names, the
        // pins mean the RENDERED markers).
        $page = $this->adminSession()->get('/?page=kanban');
        $this->assertStringNotContainsString('class="tb-toast-stack"', $page->body, 'No toast renders on a later navigation.');
        $this->assertStringNotContainsString('mb-0 small" data-tb-status-save-error>', $page->body, 'No stale failure marker renders - the alert rode the fetch response.');
    }

    public function test_a_fetch_drop_that_changes_nothing_answers_the_no_change_payload(): void
    {
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Fetch steady item', ['workflow_id' => $this->generalWfId()]);

        $response = $this->adminSession()->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'tb_ajax' => '1', 'id' => (string)$taskId, 'status_id' => '1', 'order' => [(string)$taskId],
        ]);
        $this->assertSame(200, $response->status);
        $data = json_decode($response->body, true);
        $this->assertSame(['ok' => true, 'message' => 'The kanban board did not change.'], $data, 'The no-op payload matches the flash text.');
    }

    public function test_the_board_ships_the_fetch_drop_path_and_the_in_place_toast(): void
    {
        // The shape pin: the board carries the shared sender, the ajax marker
        // it sets, the call with the form fallback and the in-place pieces -
        // the toast surface (the #272 rules, or the fallback copy when this
        // page runs without #272) and the #196 alert builder.
        $this->adminSession();
        $body = $this->board();
        $this->assertStringContainsString('window.TBKanbanDrop', $body, 'The shared drop sender is defined once for both paths.');
        $this->assertStringContainsString("fields.set('tb_ajax','1')", $body, 'The fetch carries the marker the action answers.');
        $this->assertStringContainsString('window.TBKanbanDrop.send(dragged,column,ids,origin,submitFallback)', $body, 'The mouse drop path calls the sender with the form fallback.');
        $this->assertStringContainsString('.tb-toast-stack{position:fixed', $body, 'The toast stack ships fixed-position rules on this page.');
        $this->assertStringContainsString('Move failed: ', $body, 'The #196 in-place alert builder ships for the refusal path.');
    }
}
