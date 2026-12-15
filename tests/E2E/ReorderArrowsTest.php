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
 * same contract the drop posts, no new endpoint - and the pattern is the one
 * the workflow edit page's kanban status table shipped first (that page's own
 * pair stays pinned by WorkflowsTest's edit flow). Task #201 retired the
 * statuses page: the status rows' arrows live on the workflow editor now
 * (move_workflow_status), the workflows list keeps reorder_workflows.
 * Verified in a real browser as well: clicking "Move TODO down" swaps the
 * first two statuses and flashes the order message, clicking "Move Beta
 * workflow up" swaps the first two workflows; both lists renumber 1..N and
 * keep rendering in the natural order afterwards.
 */
final class ReorderArrowsTest extends E2eTestCase
{
    /** Creates the fixture department once and returns its id (#51: every workflow needs one). */
    private function fixtureDepartment(AppSession $session): int
    {
        $existing = TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'")->fetchColumn();
        if ($existing !== false) return (int)$existing;
        $session->get('/?page=department_new');
        $session->post('/?page=department_new', [
            'action' => 'save_department', 'id' => '0', 'name' => 'Fixture dept', 'description' => 'Fixture department.',
        ]);
        $id = TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'")->fetchColumn();
        $this->assertNotFalse($id, 'The fixture department should have been stored.');
        return (int)$id;
    }

    /** All order[] values in document order - the form payloads of the whole list. */
    private function orderValues(string $body): array
    {
        preg_match_all('/name="order\[\]" value="(\d+)"/', $body, $m);
        return array_map('intval', $m[1]);
    }

    public function test_the_workflow_status_rows_ship_up_down_arrow_forms_on_the_existing_contract(): void
    {
        // #201 re-cut: the statuses page is retired - the status rows' arrow
        // pairs live on the workflow edit page's kanban statuses table, and
        // they submit that page's move_workflow_status action.
        $admin = $this->adminSession();
        $deptId = $this->fixtureDepartment($admin);
        $admin->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'name' => 'Arrow flow', 'description' => 'Fixture workflow.',
            'department_id' => (string)$deptId,
        ]);
        $wfId = (int)TestServer::pdo()->query("SELECT id FROM workflows WHERE name='Arrow flow'")->fetchColumn();
        foreach (['Alpha status', 'Beta status'] as $name) {
            $admin->post('/?page=workflow_edit&id=' . $wfId, ['action' => 'create_workflow_status', 'id' => (string)$wfId, 'name' => $name]);
        }

        $page = $admin->get('/?page=workflow_edit&id=' . $wfId);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('aria-label="Move Alpha status up"'), 'Every row carries an accessible up control.');
        $this->assertTrue($page->contains('aria-label="Move Alpha status down"'), 'Every row carries an accessible down control.');
        $this->assertTrue($page->contains('title="Move up"'), 'The buttons keep their titles.');
        $this->assertTrue($page->contains('&uarr;'), 'The arrow glyph matches the existing pattern.');
        $this->assertTrue($page->contains('name="action" value="move_workflow_status"'), 'The pair submits the page\'s existing move action - no new endpoint (#229).');

        // Following the first row's down pair swaps the two rows through the
        // existing action, and the page renumbers 1..N.
        $alphaId = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Alpha status'")->fetchColumn();
        $betaId = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Beta status'")->fetchColumn();
        $response = $admin->post('/?page=workflow_edit&id=' . $wfId, [
            'action' => 'move_workflow_status', 'id' => (string)$wfId, 'status_id' => (string)$alphaId, 'dir' => 'down',
        ]);
        $this->assertSame(302, $response->status);
        $rows = TestServer::pdo()->prepare('SELECT status_id, sort_order FROM workflow_statuses WHERE workflow_id=? ORDER BY sort_order');
        $rows->execute([$wfId]);
        $list = $rows->fetchAll();
        $this->assertSame((string)$betaId, (string)$list[0]['status_id'], 'Beta moved to the top.');
        $this->assertSame((string)$alphaId, (string)$list[1]['status_id'], 'Alpha moved down one step.');
        $this->assertSame([1, 2], array_map('intval', array_column($list, 'sort_order')), 'The renumber stays 1..N.');
    }

    public function test_the_workflow_list_ships_arrow_forms_in_the_actions_column(): void
    {
        $admin = $this->adminSession();
        $deptId = $this->fixtureDepartment($admin);
        foreach (['Alpha workflow', 'Beta workflow', 'Gamma workflow'] as $i => $name) {
            $admin->post('/?page=workflow_new', [
                'action' => 'save_workflow', 'name' => $name,
                'description' => 'Fixture workflow ' . ($i + 1),
                'department_id' => (string)$deptId,
            ]);
        }
        // #52: the seeded Delivery workflow leads the natural order and the
        // fixtures follow: Delivery, Alpha, Beta, Gamma.
        $rows = TestServer::pdo()->query('SELECT id, name, sort_order FROM workflows ORDER BY sort_order')->fetchAll();
        $natural = [];
        foreach ($rows as $row) {
            $natural[(string)$row['name']] = (int)$row['id'];
        }
        $bootId = $natural['Delivery'];
        $alphaId = $natural['Alpha workflow'];
        $betaId = $natural['Beta workflow'];
        $gammaId = $natural['Gamma workflow'];
        $this->assertTrue($bootId > 0 && $alphaId > 0 && $betaId > 0 && $gammaId > 0, 'The four workflows exist.');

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

        // #52: the seeded Delivery workflow leads the list (row 1), the three
        // fixtures follow - four rows, each carrying the up/down pair whose
        // payload is the full order AFTER that exact move: row 1 up is the
        // edge no-op, its down swaps rows 1-2, and so on to row 4's no-op.
        $this->assertSame(
            [1, 2, 3, 4, 2, 1, 3, 4, 2, 1, 3, 4, 1, 3, 2, 4, 1, 3, 2, 4, 1, 2, 4, 3, 1, 2, 4, 3, 1, 2, 3, 4],
            $this->orderValues($page->body)
        );

        // Beta to the top, Alpha follows, the seeded workflow and Gamma keep
        // the tail - every stored row keeps exactly one position.
        $response = $admin->post('/?page=workflows', [
            'action' => 'reorder_workflows', 'order' => ['3', '2', '1', '4'],
        ]);
        $this->assertSame(302, $response->status);
        $rows = TestServer::pdo()->query('SELECT id, sort_order FROM workflows ORDER BY sort_order')->fetchAll();
        $this->assertSame('3', (string)$rows[0]['id'], 'Beta moved to the top.');
        $this->assertSame('2', (string)$rows[1]['id'], 'Alpha moved down one step.');
        $this->assertSame([1, 2, 3, 4], array_map('intval', array_column($rows, 'sort_order')), 'The renumber stays 1..N.');
    }

    public function test_the_arrow_scope_matches_the_grip_scope(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'name' => 'Scope fixture', 'description' => 'Fixture.',
            'department_id' => (string)$this->fixtureDepartment($admin),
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

    public function test_the_arrow_journey_renders_without_any_php_warning(): void
    {
        // #229 v2, the testing FAIL that reopened the task: the live board
        // leaked a raw PHP warning into the workflows list on EVERY view
        // ("Warning: Undefined variable ... index.php on line 3699"), and the
        // leak sat exactly where the tester looked for the arrows, so the
        // failure read as "the arrows block dies silently". The leak's root
        // cause is the #218 badge-cell closure - the fix rides that task (v3);
        // THIS pin closes the #229 side of the same gap: the arrow surfaces
        // must render with ZERO PHP warnings - the output-before-markup bug
        // class that already bit #185, #197 and #218, pinned on the workflow
        // editor's status table (#201: the statuses page this pin originally
        // walked is retired), across the full arrow journey (render -> move
        // -> re-render). The harness demonstrably catches the leak class: the
        // same mark-and-compare pattern pointed at the pristine tip's
        // workflows list fails on first contact with exactly the #218
        // $pdo warning (demonstrated in the task report; the workflows list
        // itself turns warning-free when the #218 v3 fix composes).
        $log = TestServer::log();
        $this->assertFileExists($log, 'The E2E server log exists - the warning pin reads it.');
        $problemsBefore = $this->phpLogProblems($log);

        $admin = $this->adminSession();
        $deptId = $this->fixtureDepartment($admin);
        $admin->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'name' => 'Journey flow', 'description' => 'Fixture workflow.',
            'department_id' => (string)$deptId,
        ]);
        $wfId = (int)TestServer::pdo()->query("SELECT id FROM workflows WHERE name='Journey flow'")->fetchColumn();
        $admin->post('/?page=workflow_edit&id=' . $wfId, ['action' => 'create_workflow_status', 'id' => (string)$wfId, 'name' => 'Alpha status']);
        $admin->post('/?page=workflow_edit&id=' . $wfId, ['action' => 'create_workflow_status', 'id' => (string)$wfId, 'name' => 'Beta status']);
        $alphaId = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Alpha status'")->fetchColumn();

        $page = $admin->get('/?page=workflow_edit&id=' . $wfId);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('aria-label="Move Alpha status down"'), 'The arrows render on the workflow editor.');

        // One arrow move through the real action, then a re-render in the
        // new order - every step of the journey must stay warning-free.
        $response = $admin->post('/?page=workflow_edit&id=' . $wfId, [
            'action' => 'move_workflow_status', 'id' => (string)$wfId, 'status_id' => (string)$alphaId, 'dir' => 'down',
        ]);
        $this->assertSame(302, $response->status);
        $again = $admin->get('/?page=workflow_edit&id=' . $wfId);
        $this->assertSame(200, $again->status);
        $this->assertTrue($again->contains('aria-label="Move Alpha status down"'), 'The arrows render after the move, in the new order.');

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
