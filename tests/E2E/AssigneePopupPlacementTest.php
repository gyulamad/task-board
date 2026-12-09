<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\TestServer;

/**
 * Task #135 (#130 item 3): the assignee popup placement flips by the SCREEN
 * MIDDLE, not by the overflow check. AC1: a trigger above the window's
 * vertical middle opens the popup BELOW the trigger point (box.bottom+4), a
 * trigger below it opens the popup ABOVE the point (box.top-h-4); the old
 * open-below-until-it-overflows rule is gone. AC2: a window smaller than
 * twice the popup height renders the popup centered in the window (vertical
 * middle). AC3: every outcome clamps inside the viewport on all sides and
 * the width rule stays the CSS min(320px,92vw). AC4: the rules live in the
 * ONE delegated engine (the #297 openPanel), so every surface - task view,
 * task list, kanban cards - picks them up and the kanban 10s re-render
 * carries them unchanged.
 *
 * The suite has no JS runner, so the placement rules are pinned on the
 * served engine text (the #295 round-2/#297 precedent); the runtime walk -
 * above-middle click opens below, below-middle click opens above, a short
 * window centers, mobile width included - rides the UAT in a real browser
 * on the suite-booted app (see the task report).
 */
final class AssigneePopupPlacementTest extends E2eTestCase
{
    /** The served engine text carries the whole flip rule set. */
    public function test_the_served_engine_flips_by_the_screen_middle(): void
    {
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Placement target');
        $page = $this->adminSession()->taskPage($taskId);
        $this->assertSame(200, $page->status);
        // AC1: the flip gate reads the trigger box's own center against the
        // window's vertical middle (keyboard activation places the popup
        // identically to a click).
        $this->assertStringContainsString('box.top+box.height/2 <= vh/2', $page->body, 'The flip gate is the trigger box center against the window middle (AC1).');
        $this->assertStringContainsString('top=box.bottom+4;', $page->body, 'Above the middle the popup opens BELOW the trigger point (AC1).');
        $this->assertStringContainsString('top=box.top-h-4;', $page->body, 'Below the middle the popup opens ABOVE the trigger point (AC1).');
        // The v1-era overflow-only flip is gone: opening below no longer
        // depends on the popup hitting the viewport bottom.
        $this->assertStringNotContainsString('if(top+h>window.innerHeight-8)', $page->body, 'The old overflow-only flip rule is gone (AC1).');
    }

    public function test_a_short_window_centers_the_popup_and_every_outcome_clamps(): void
    {
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Placement clamp target');
        $page = $this->adminSession()->taskPage($taskId);
        $this->assertSame(200, $page->status);
        // AC2: the small-window rule takes precedence - a window shorter
        // than twice the popup height centers the popup (vertical middle).
        $this->assertStringContainsString('if(vh < 2*h){', $page->body, 'The small-window gate fires before the flip rules (AC2).');
        $this->assertStringContainsString('top=(vh-h)/2;', $page->body, 'A window smaller than twice the popup height centers the popup (AC2).');
        // AC3: the all-sides viewport clamp - the bottom-edge clamp runs
        // first and the >= 8px floor is forced after it, so even a popup
        // taller than the viewport never renders off the top edge.
        $this->assertStringContainsString('top=Math.max(8,Math.min(top,vh-h-8));', $page->body, 'Every outcome clamps inside the viewport on all sides (AC3).');
        $this->assertStringContainsString('var left=Math.min(Math.max(8,box.left),window.innerWidth-w-8);', $page->body, 'The horizontal clamp of the current rule stays (AC3).');
        // AC3: the placement measures the popup's REAL height - the list
        // renders before the panel is unhidden and measured, so a
        // first-ever open cannot understate h and miss the centering rule
        // or the bottom clamp once the rows land. (v46 merge re-cut, #135
        // onto the #133 stack: the measure itself moved into the shared
        // repositionPanel - the open path renders, unhides and calls it,
        // so the sequence still guarantees the list exists before the
        // panel's real height is read; the one-math-source rule of #133
        // is kept, see the bundle README.)
        $this->assertMatchesRegularExpression('/input\.value=\'\';\s*render\(\);\s*panel\.hidden=false;\s*repositionPanel\(\);/', $page->body, 'The list renders before the measurement - the placement reads the real popup height (AC2/AC3).');
        // AC3: the width rule is untouched CSS - min(320px,92vw).
        $this->assertStringContainsString('width:min(320px,92vw)', $page->body, 'The width rule stays min(320px,92vw) (AC3).');
    }

    /** AC4: one delegated engine serves every surface - the kanban board
     * page carries the same placement code, so the 10s card re-render rides
     * the new rules unchanged. */
    public function test_the_kanban_board_serves_the_same_placement_engine(): void
    {
        $this->adminSession();
        $this->adminSession()->createTask('Placement card', ['workflow_id' => $this->generalWfId()]);
        $board = $this->adminSession()->get('/?page=kanban');
        $this->assertSame(200, $board->status);
        $this->assertStringContainsString('box.top+box.height/2 <= vh/2', $board->body, 'The kanban serves the same flip gate (AC4 - one engine, every surface).');
        $this->assertStringContainsString('top=(vh-h)/2;', $board->body, 'The kanban serves the same small-window centering (AC4).');
        $this->assertStringNotContainsString('if(top+h>window.innerHeight-8)', $board->body, 'The kanban serves no old overflow-only flip (AC4).');
    }
}
