<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

/**
 * Task #51 - realtime list views.
 *
 * The task list, the Kanban board, the waterflow chart and the Users page
 * render their live content inside one <div id="tb-list-region"
 * data-tb-refresh="10"> and emit the shared auto-refresh script once. These
 * tests pin the region placement (it must wrap exactly the list content and
 * nothing else) and the script emission, which is what the client-side
 * refresh depends on; the refresh itself is a browser behaviour.
 */
final class RealtimeListTest extends E2eTestCase
{
    private const REGION = 'id="tb-list-region"';
    private const SCRIPT = "document.getElementById('tb-list-region')";

    public function test_the_task_list_carries_the_refresh_region_around_the_bulk_table(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?');

        $this->assertSame(200, $page->status);
        $this->assertSame(1, substr_count($page->body, self::REGION), 'The task list must have exactly one refresh region.');
        $this->assertSame(1, substr_count($page->body, self::SCRIPT), 'The shared refresh script must be emitted once.');
        $this->assertTrue($page->contains('data-tb-refresh="10"'), 'The region carries the 10 second default.');

        // The region sits inside the bulk form and wraps the table with the
        // row checkboxes - the form itself, its CSRF field and the hidden
        // filter inputs stay outside and are never swapped. The first
        // </form> after the region start is the bulk form's own close (the
        // navbar and filter forms all close before the region starts).
        $form = strpos($page->body, 'id="bulk-form"');
        $region = (int)strpos($page->body, self::REGION);
        $checkAll = (int)strpos($page->body, 'id="check-all"');
        $formEnd = strpos($page->body, '</form>', $region);
        $this->assertNotFalse($form);
        $this->assertNotFalse($formEnd);
        $this->assertTrue($form < $region && $region < $checkAll && $checkAll < $formEnd, 'The region must wrap the task table inside the bulk form.');

        // The bulk wiring must be swap-safe: delegated listeners and a re-sync
        // on the region swap event instead of element-bound listeners.
        $this->assertTrue($page->contains("e.target.id==='check-all'"), 'Select-all must be delegated so it survives a swap.');
        $this->assertTrue($page->contains("tb-list-region:swapped"), 'The bulk buttons must re-sync after every swap.');
    }

    public function test_the_kanban_board_carries_the_refresh_region_around_the_columns(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Kanban refresh task', ['description' => 'Realtime payload 51', 'workflow_id' => $this->generalWfId()]);
        $page = $admin->get('/?page=kanban');

        $this->assertSame(200, $page->status);
        $this->assertSame(1, substr_count($page->body, self::REGION), 'The Kanban board must have exactly one refresh region.');
        $this->assertSame(1, substr_count($page->body, self::SCRIPT), 'The shared refresh script must be emitted once.');
        $region = (int)strpos($page->body, self::REGION);
        $columns = (int)strpos($page->body, 'row-cols-xl-3');
        $this->assertTrue($region !== 0 && $columns > $region, 'The region must sit before the status columns it wraps.');
        $this->assertTrue($page->contains('Kanban refresh task'), 'The board renders the tasks inside the region.');
    }

    public function test_the_waterflow_chart_carries_the_refresh_region_around_the_chart(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Waterflow refresh task', ['description' => 'Realtime payload 51']);
        $page = $admin->get('/?page=waterflow');

        $this->assertSame(200, $page->status);
        $this->assertSame(1, substr_count($page->body, self::REGION), 'The waterflow chart must have exactly one refresh region.');
        $this->assertSame(1, substr_count($page->body, self::SCRIPT), 'The shared refresh script must be emitted once.');
        $region = (int)strpos($page->body, self::REGION);
        // An empty chart renders the "no tasks" card, a non-empty one the
        // level badges - either way inside the region that opens before it.
        $chart = strpos($page->body, 'No tasks match the current filters.');
        if ($chart === false) {
            $chart = strpos($page->body, 'Level 0');
        }
        $this->assertNotFalse($chart);
        $this->assertTrue($chart > $region, 'The region must start before the chart content it wraps.');
    }

    public function test_the_users_page_carries_the_refresh_region_around_the_user_table(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=users');

        $this->assertSame(200, $page->status);
        $this->assertSame(1, substr_count($page->body, self::REGION), 'The Users page must have exactly one refresh region.');
        $this->assertSame(1, substr_count($page->body, self::SCRIPT), 'The shared refresh script must be emitted once.');
        $this->assertTrue($page->contains('data-tb-refresh="10"'), 'The region carries the 10 second default.');

        // The create-user form with its text inputs must stay OUTSIDE the
        // swapped region - only the "All users" table refreshes.
        $createForm = (int)strpos($page->body, 'value="add_user"');
        $region = (int)strpos($page->body, self::REGION);
        $table = (int)strpos($page->body, 'All users');
        $this->assertTrue($createForm !== 0 && $createForm < $region && $region < $table, 'The region must wrap the user table only, not the create form.');
    }

    /**
     * #222: the swap must not move the reader. The browser-side mechanics
     * (a live mobile-viewport repro against the shipped script) measured a
     * +1764px content jump across one swap on an engine without scroll
     * anchoring (Safari) and 0px after the fix - the fix anchors the reader
     * to the row the viewport's top line crosses and scrolls the same-index
     * row back onto that offset after the swap. These pins hold the script
     * shape the repro drives; the pixel measurements live in the task
     * report, not in a PHP suite.
     */
    public function test_the_refresh_swap_keeps_the_reader_anchored_and_fires_the_swap_event(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?');

        // The reader anchor: the row the viewport top crosses is recorded
        // before the swap and the same-index row is restored after it.
        $this->assertTrue($page->contains('function readerAnchor'), 'The anchor capture must exist (#222).');
        $this->assertTrue($page->contains('function restoreReader'), 'The restore must exist (#222).');
        $this->assertTrue($page->contains('var anchor = readerAnchor()'), 'The anchor is captured per tick, before the fetch.');
        $this->assertTrue($page->contains('restoreReader(anchor)'), 'The restore runs after the swap.');
        $this->assertTrue($page->contains('window.scrollBy(0, Math.round(d))'), 'The restore scrolls by the measured drift.');

        // The anchor covers the row-like content of every list page: the crud
        // tables' rows and the kanban board's cards.
        $this->assertTrue($page->contains("'tbody tr, [data-tb-kanban-card]'"), 'The anchor query covers tables and kanban cards.');

        // The swap fires the event the bulk wiring (src/crud.php) already
        // listens for - the contract was declared but never fired before #222.
        $this->assertTrue($page->contains("new Event('tb-list-region:swapped')"), 'The swap dispatches the declared swap event.');
    }

    /**
     * #222 round 2: the horizontal scrollbar must not jump back either. The
     * v1 anchor restores the window's vertical position only, but the wide
     * crud tables scroll inside a .table-responsive container that sits
     * within the replaced subtree - replaceChildren() throws that container
     * away, so the fresh one starts at scrollLeft 0 on every tick (the
     * Admin's 22:41 follow-up). The scrollers are captured before the swap
     * and the same-index fresh scrollers get their offsets back after it,
     * with the window's own horizontal offset riding the same restore. The
     * live pixel evidence (a narrow-viewport repro: scroll the wide task
     * table right, wait a tick, scrollLeft unchanged) lives in the task
     * report; the suite pins the script shape, per the RealtimeListTest
     * contract.
     */
    public function test_the_refresh_swap_keeps_the_horizontal_scroll_position(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=tasks');

        // The scroller capture and restore exist and run in the swap path.
        $this->assertTrue($page->contains('function captureScrolls'), 'The horizontal scroll capture must exist (#222 round 2).');
        $this->assertTrue($page->contains('function restoreScrolls'), 'The horizontal scroll restore must exist (#222 round 2).');
        $this->assertTrue($page->contains('var scrolls = captureScrolls()'), 'The scrollers are captured per tick, before the fetch.');
        $this->assertTrue($page->contains('restoreScrolls(scrolls)'), 'The horizontal restore runs after the swap.');

        // The scroller query covers the containers that actually own the
        // horizontal scrollbars of the board's wide tables.
        $this->assertTrue(
            $page->contains("'.table-responsive, .overflow-auto, .overflow-x-auto'"),
            'The scroller query covers the table-responsive and overflow scrollers.'
        );

        // The restore writes the captured offsets back and compensates a
        // window-level horizontal drift too.
        $this->assertTrue($page->contains('els[i].scrollLeft = s.xs[i]'), 'The captured scrollLeft is written back onto the fresh scroller.');
        $this->assertTrue($page->contains('window.scrollBy(Math.round(dx), 0)'), 'A window-level horizontal drift is compensated.');
    }

    /**
     * #222 v3: the swap patches the region PER NODE instead of replacing the
     * whole subtree. The reopen report: the flicker survived both scroll
     * fixes - because the flicker was never a scroll problem. The list
     * content changes in at least one TEXT node almost every tick (the
     * relative "Updated" times age by the minute, the activity dots shift
     * class), the whole-region innerHTML compare then sees a difference, and
     * the old replaceChildren() destroyed and rebuilt EVERY row for it: one
     * full teardown + repaint of everything the reader is looking at, every
     * tick, even when no task actually changed. The patch walks both trees in
     * parallel: an identical subtree keeps its EXISTING nodes (no teardown, no
     * repaint - the scroll anchoring anchors and the .table-responsive
     * scroller survive; the v1/v2 restores measure ~0 and stay as safety
     * nets), a changed leaf updates its text or attributes in place, and only
     * genuinely changed/reordered/added/removed subtrees are replaced
     * wholesale. The live pixel evidence (a booted app, an instrumented tick:
     * zero row elements replaced for a timestamp-only change, row identity
     * preserved across the swap, a real change flows through; the unfixed
     * tree replaces every row each tick) lives in the task report; the suite
     * pins the script shape, per the RealtimeListTest contract.
     */
    public function test_the_refresh_swap_patches_per_node_instead_of_rebuilding(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?');

        // The per-node patcher exists and the swap path pairs the region's
        // children with the fresh ones through it.
        $this->assertTrue($page->contains('function patchNode'), 'The per-node patcher must exist (#222 v3).');
        $this->assertTrue($page->contains('patchNode(oc[pi], ncs[pi])'), 'The swap pairs the region children with the fresh ones pairwise.');
        $this->assertTrue($page->contains('region.appendChild(ncs[pa])'), 'Fresh children beyond the old count are appended.');
        // The wholesale teardown is gone from the swap path - it IS the
        // flicker the reopen report names (the word survives in comments; the
        // pin means the call).
        $this->assertFalse($page->contains('replaceChildren.apply'), 'The whole-subtree replaceChildren call is gone from the swap path.');

        // The patch keeps identical subtrees (their existing DOM nodes), updates
        // changed text leaves in place (the aged-timestamp case), syncs element
        // attributes and replaces only genuinely different subtrees.
        $this->assertTrue($page->contains('oldN.isEqualNode(newN)'), 'An identical subtree keeps its existing nodes - no teardown, no repaint.');
        $this->assertTrue($page->contains('oldN.nodeValue = newN.nodeValue'), 'A changed text leaf updates in place - the aged-timestamp case.');
        $this->assertTrue($page->contains('oldN.setAttribute(a.name, a.value)'), 'Changed element attributes sync in place.');
        $this->assertTrue($page->contains('oldN.replaceWith(newN)'), 'A genuinely changed subtree is replaced wholesale.');
    }

    public function test_pages_without_a_list_do_not_refresh(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Detail page task', ['description' => 'Realtime payload 51']);

        foreach (['/?page=task&id=' . $taskId, '/?page=projects', '/?page=new', '/?page=admin'] as $url) {
            $page = $admin->get($url);
            $this->assertSame(200, $page->status);
            $this->assertSame(0, substr_count($page->body, 'tb-list-region'), "No region and no script may leak onto {$url}.");
        }
    }

    /**
     * #86: every region carries its render generation (data-tb-rendered-at,
     * the server-clock microtime of the render). The gate compares the
     * fetched copy's stamp against the region's stamp and refuses to patch
     * with an EARLIER one - that shape is a stale snapshot (an intermediate
     * cache ignoring the no-store the app sends, a delayed poll response)
     * and patching with it regressed the board under the reader.
     */
    public function test_every_list_region_carries_a_numeric_render_stamp(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Stamp surface task', ['description' => 'Realtime payload 86']);

        foreach (['/', '/?page=kanban', '/?page=waterflow', '/?page=users'] as $url) {
            $page = $admin->get($url);
            $this->assertSame(200, $page->status);
            $this->assertSame(1, substr_count($page->body, 'data-tb-rendered-at="'), "The {$url} region carries exactly one render stamp.");
            $this->assertSame(1, preg_match('/data-tb-rendered-at="([^"]+)"/', $page->body, $m), "The {$url} stamp is parseable.");
            $stamp = $m[1];
            $this->assertMatchesRegularExpression('/^\d+\.\d+$/', $stamp, "The {$url} stamp is a plain numeric microtime string.");
            $this->assertTrue(abs((float)$stamp - $this->nowish()) < 300, "The {$url} stamp is the render's server time, not a placeholder.");
        }
    }

    /**
     * #86: the gate rides inside the shared refresh script ahead of the
     * badge handover and the swap; an accepted patch carries the fetched
     * stamp onto the region so the next compare reads the new generation.
     * Script-shape pins, per the RealtimeListTest contract.
     */
    public function test_the_refresh_script_gates_on_the_render_generation(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?');

        $this->assertTrue($page->contains("parseFloat(region.getAttribute('data-tb-rendered-at') || '0')"), 'The live region stamp is read for the compare.');
        $this->assertTrue($page->contains("parseFloat(fresh ? fresh.getAttribute('data-tb-rendered-at') || '0' : '0')"), 'The fetched copy stamp is read for the compare.');
        $gate = strpos($page->body, 'if (freshGen < liveGen) return;');
        $this->assertNotFalse($gate, 'The stale-copy reject branch exists.');
        $handover = strpos($page->body, "tb-page-fetched");
        $this->assertTrue($gate !== false && $handover !== false && $gate < $handover, 'The gate sits BEFORE the badge handover - a stale copy hands over nothing.');
        $this->assertTrue($page->contains("region.setAttribute('data-tb-rendered-at', fresh.getAttribute('data-tb-rendered-at'))"), 'An accepted patch carries the fetched stamp onto the region.');
    }

    /**
     * #86: the stamps really order snapshots on a live app - a copy fetched
     * before a change carries an EARLIER stamp than a copy fetched after it,
     * which is exactly the shape the gate rejects; and consecutive loads
     * never go backwards, so the AC1 walk (loads and ticks always render the
     * current state) holds on the stamp level for every surface.
     */
    public function test_region_stamps_order_snapshots_and_never_go_backwards(): void
    {
        $admin = $this->adminSession();

        $before = $admin->get('/?page=kanban');
        $this->assertSame(1, preg_match('/data-tb-rendered-at="([^"]+)"/', $before->body, $m1));
        $stampBefore = (float)$m1[1];
        $this->assertFalse(strpos($before->body, 'Stamp ordering task'), 'The pre-change copy does not hold the task.');

        $admin->createTask('Stamp ordering task', ['description' => 'Realtime payload 86']);

        $after = $admin->get('/?page=kanban');
        $this->assertSame(1, preg_match('/data-tb-rendered-at="([^"]+)"/', $after->body, $m2));
        $stampAfter = (float)$m2[1];
        $this->assertGreaterThan($stampBefore, $stampAfter, 'The post-change copy is stamped LATER - the gate reads the pre-change copy as stale.');
        $this->assertTrue(strpos($after->body, 'Stamp ordering task') !== false, 'The post-change copy holds the task - the copies are genuinely different generations.');

        // Ten consecutive fresh loads (mixed surfaces): stamps never regress,
        // so no load can serve a copy older than what the reader just saw.
        $last = 0.0;
        foreach (['/', '/?page=kanban', '/?page=tasks', '/?page=waterflow', '/?page=users', '/', '/?page=kanban', '/?page=tasks', '/?page=waterflow', '/'] as $url) {
            $page = $admin->get($url);
            $this->assertSame(1, preg_match('/data-tb-rendered-at="([^"]+)"/', $page->body, $mm));
            $this->assertGreaterThanOrEqual($last, (float)$mm[1], "The stamp never goes backwards across consecutive loads ({$url}).");
            $last = (float)$mm[1];
        }
    }

    private function nowish(): float
    {
        return (float)microtime(true);
    }
}
