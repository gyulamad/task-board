<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #229: every list that reorders through the shared drag & drop engine
 * also ships one up/down form pair per row, so users who cannot drag
 * (keyboard-only, motor impairment, an engine where the HTML5 gesture
 * misbehaves) can still reposition. The pairs submit the page's EXISTING
 * reorder action with the visible id order and the row moved one step - the
 * same tb_apply_row_order contract the drop posts, no new endpoint - and the
 * pattern is the one the workflow edit page's kanban status table shipped
 * first (that page's own pair stays pinned by WorkflowsTest's edit flow).
 * Verified in a real browser as well: clicking "Move TODO down" swaps the
 * first two statuses and flashes 'Status order updated.', clicking
 * "Move Beta workflow up" swaps the first two workflows; both lists renumber
 * 1..N and keep rendering in the natural order afterwards.
 */
final class ReorderArrowsTest extends E2eTestCase
{
    /** All order[] values in document order - the six form payloads of a three-row list. */
    private function orderValues(string $body): array
    {
        preg_match_all('/name="order\[\]" value="(\d+)"/', $body, $m);
        return array_map('intval', $m[1]);
    }

    public function test_the_status_rows_ship_up_down_arrow_forms_on_the_existing_contract(): void
    {
        $admin = $this->adminSession();
        // The schema seeds TODO / IN PROGRESS / DONE as ids 1, 2, 3.
        $page = $admin->get('/?page=statuses');
        $this->assertSame(200, $page->status);

        $this->assertTrue($page->contains('aria-label="Move TODO up"'), 'Every row carries an accessible up control.');
        $this->assertTrue($page->contains('aria-label="Move TODO down"'), 'Every row carries an accessible down control.');
        $this->assertTrue($page->contains('title="Move up"'), 'The buttons keep the workflow edit page\'s titles.');
        $this->assertTrue($page->contains('&uarr;'), 'The arrow glyph matches the existing pattern.');
        $this->assertTrue($page->contains('name="action" value="reorder_statuses"'), 'The pairs submit the SAME action the drop posts - no new endpoint (#229).');

        // Three rows, six forms: the payloads are the visible order with the
        // row moved one step (an edge move submits the unchanged order).
        $this->assertSame(
            [1, 2, 3, 2, 1, 3, 2, 1, 3, 1, 3, 2, 1, 3, 2, 1, 2, 3],
            $this->orderValues($page->body),
            'TODO-up [1,2,3], TODO-down [2,1,3], IN PROGRESS-up [2,1,3], IN PROGRESS-down [1,3,2], DONE-up [1,3,2], DONE-down [1,2,3] (edge no-ops included).'
        );

        // Following the TODO-down pair swaps the first two rows through the
        // existing action, and the page renumbers 1..N.
        $response = $admin->post('/?page=statuses', [
            'action' => 'reorder_statuses', 'order' => ['2', '1', '3'],
        ]);
        $this->assertSame(302, $response->status);
        $rows = TestServer::pdo()->query('SELECT id, sort_order FROM statuses ORDER BY sort_order')->fetchAll();
        $this->assertSame('2', (string)$rows[0]['id'], 'IN PROGRESS moved to the top.');
        $this->assertSame('1', (string)$rows[1]['id'], 'TODO moved down one step.');
        $this->assertSame('3', (string)$rows[2]['id'], 'DONE stays.');
        $this->assertSame([1, 2, 3], array_map('intval', array_column($rows, 'sort_order')), 'The renumber stays 1..N.');
    }

    public function test_the_workflow_list_ships_arrow_forms_in_the_actions_column(): void
    {
        $admin = $this->adminSession();
        foreach (['Alpha workflow', 'Beta workflow', 'Gamma workflow'] as $i => $name) {
            $admin->post('/?page=workflow_new', [
                'action' => 'save_workflow', 'name' => $name,
                'description' => 'Fixture workflow ' . ($i + 1),
            ]);
        }

        $page = $admin->get('/?page=workflows');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('aria-label="Move Alpha workflow up"'), 'The rows carry the accessible up control in the natural order.');
        $this->assertTrue($page->contains('aria-label="Move Beta workflow down"'), 'The rows carry the accessible down control.');
        $this->assertTrue($page->contains('name="action" value="reorder_workflows"'), 'The pairs submit the SAME action the drop posts (#229).');
        // #2 re-cut: the arrow forms gained the drag-reload onsubmit arm (the
        // same full-reload round-trip the drop makes, now keeping the viewport),
        // so the pin keeps its intent - the arrows sit right after the Edit
        // button, like the workflow edit page's own pair - while matching the
        // armed form tag only up to the attribute the arm adds.
        $this->assertTrue($page->contains('>Edit</a> <form method="post" class="d-inline" onsubmit="if(window.TBDragReload){TBDragReload.submit(this);return false;}">'), 'The arrows sit right after the Edit button, like the workflow edit page\'s own pair, and arm the same reload the drop does (#2).');

        // Alpha-up is an edge no-op [1,2,3]; Beta-up swaps the first two.
        $this->assertSame([1, 2, 3, 2, 1, 3, 2, 1, 3, 1, 3, 2, 1, 3, 2, 1, 2, 3], $this->orderValues($page->body));

        $response = $admin->post('/?page=workflows', [
            'action' => 'reorder_workflows', 'order' => ['2', '1', '3'],
        ]);
        $this->assertSame(302, $response->status);
        $rows = TestServer::pdo()->query('SELECT id, sort_order FROM workflows ORDER BY sort_order')->fetchAll();
        $this->assertSame('2', (string)$rows[0]['id'], 'Beta moved to the top.');
        $this->assertSame('1', (string)$rows[1]['id'], 'Alpha moved down one step.');
        $this->assertSame([1, 2, 3], array_map('intval', array_column($rows, 'sort_order')), 'The renumber stays 1..N.');
    }

    public function test_the_arrow_scope_matches_the_grip_scope(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'name' => 'Scope fixture', 'description' => 'Fixture.',
        ]);

        // A sorted view hides the grip (#220) and must hide the arrows too:
        // their payload is the VISIBLE order, and a sorted or searched subset
        // would corrupt the natural order of the rows the visitor cannot see.
        $sorted = $admin->get('/?page=workflows&sort=name&dir=asc');
        $this->assertFalse($sorted->contains('aria-label="Move Scope fixture up"'), 'No arrows in a sorted view - same scope as the grip.');
        $searched = $admin->get('/?page=workflows&q=nomatch');
        $this->assertFalse($searched->contains('aria-label="Move Scope fixture up"'), 'No arrows in a searched subset either.');

        // The reorder action is administrator-only; the arrows do not tease a
        // plain user into a 403.
        $admin->post('/?page=admin', [
            'action' => 'add_user', 'username' => 'worker',
            'display_name' => 'Worker User', 'password' => 'WorkerPass12345', 'role' => 'user',
        ]);
        $worker = new AppSession('worker', 'WorkerPass12345');
        $plain = $worker->get('/?page=workflows');
        $this->assertFalse($plain->contains('aria-label="Move Scope fixture up"'), 'No arrows for a plain user - the reorder action answers 403 to them.');
    }

    public function test_the_status_arrow_journey_renders_without_any_php_warning(): void
    {
        // #229 v2, the testing FAIL that reopened the task: the live board
        // leaked a raw PHP warning into the workflows list on EVERY view
        // ("Warning: Undefined variable ... index.php on line 3699"), and the
        // leak sat exactly where the tester looked for the arrows, so the
        // failure read as "the arrows block dies silently". The leak's root
        // cause is the #218 badge-cell closure - the fix rides that task (v3);
        // THIS pin closes the #229 side of the same gap: the arrow surfaces
        // must render with ZERO PHP warnings - the output-before-markup bug
        // class that already bit #185, #197 and #218, pinned on the surface
        // this task ships, across the full arrow journey (render -> move ->
        // re-render). The harness demonstrably catches the leak class: the
        // same mark-and-compare pattern pointed at the pristine tip's
        // workflows list fails on first contact with exactly the #218
        // $pdo warning (demonstrated in the task report; the workflows list
        // itself turns warning-free when the #218 v3 fix composes).
        $log = TestServer::log();
        $this->assertFileExists($log, 'The E2E server log exists - the warning pin reads it.');
        $problemsBefore = $this->phpLogProblems($log);

        $admin = $this->adminSession();
        $page = $admin->get('/?page=statuses');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('aria-label="Move TODO down"'), 'The arrows render on the statuses page.');

        // One arrow move through the real action, then a re-render in the
        // new order - every step of the journey must stay warning-free.
        $response = $admin->post('/?page=statuses', [
            'action' => 'reorder_statuses', 'order' => ['2', '1', '3'],
        ]);
        $this->assertSame(302, $response->status);
        $again = $admin->get('/?page=statuses');
        $this->assertSame(200, $again->status);
        $this->assertTrue($again->contains('aria-label="Move TODO down"'), 'The arrows render after the move, in the new order.');

        $problemsAfter = $this->phpLogProblems($log);
        $newProblems = array_slice($problemsAfter, count($problemsBefore));
        $this->assertSame([], $newProblems, 'The arrow journey must render without any PHP warning/notice/deprecation. New log lines: ' . implode(' | ', array_slice($newProblems, 0, 3)));
    }

    /** The PHP problem lines (Warning / Notice / Deprecated / Fatal) the server logged. The built-in server prefixes every log line with its own date stamp, so the class marker is matched anywhere in the line - never anchored. */
    private function phpLogProblems(string $logFile): array
    {
        $lines = file($logFile, FILE_IGNORE_NEW_LINES) ?: [];
        return array_values(array_filter($lines, fn(string $l): bool => (bool) preg_match('/PHP (Warning|Notice|Deprecated|Fatal error):/', $l)));
    }
}
