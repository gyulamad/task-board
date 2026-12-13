<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #217: the workflow edit page orders its kanban statuses by drag & drop
 * - the #156 effect reused: a grip handle is the native HTML5 draggable, a
 * landing gap shows the exact drop position while the row is dragged over
 * the list, the drop reorders the rows and POSTs their new id order through
 * a plain form, and the reorder_workflow_statuses action renumbers
 * workflow_statuses sort_order 1..N in exactly that order (the same display
 * order the workflow's kanban board always read). Only member status ids
 * take a position - unknown AND foreign (non-member) ids are dropped - every
 * member keeps one (a short list appends the missing ones in their previous
 * order), and the action is manager-only like the rest of the page, while
 * the up/down buttons stay for the keyboard and a no-JS pass.
 */
final class WorkflowStatusDragDropTest extends E2eTestCase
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

    /** Creates a workflow through the real form and returns its id. */
    private function createWorkflow(AppSession $session, string $name, string $description = 'A kanban definition.'): int
    {
        $session->get('/?page=workflow_new');
        $response = $session->post('/?page=workflow_new', [
            'action' => 'save_workflow',
            'id' => '0',
            'name' => $name,
            'description' => $description,
            'department_id' => (string)$this->fixtureDepartment($session),
        ]);
        $this->assertSame(302, $response->status, 'Workflow creation should redirect to its edit page.');
        $row = TestServer::pdo()->prepare('SELECT id FROM workflows WHERE name=?');
        $row->execute([$name]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The workflow should have been stored.');
        return (int)$id;
    }

    /**
     * Creates a fresh status through the edit page's own create action and
     * joins it to the workflow, returning the status id. The #268 rule (a
     * status serves exactly one workflow) refuses the schema's seeded TODO /
     * IN PROGRESS / DONE rows - they already serve the #52 Delivery
     * workflow - so every fixture of this file builds its own statuses.
     */
    private function addStatus(AppSession $session, int $workflowId, string $name): int
    {
        $session->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'create_workflow_status',
            'id' => (string)$workflowId,
            'name' => $name,
        ]);
        $row = TestServer::pdo()->prepare('SELECT s.id FROM statuses s JOIN workflow_statuses ws ON ws.status_id=s.id WHERE s.name=? AND ws.workflow_id=?');
        $row->execute([$name, $workflowId]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The fresh status should have joined the workflow.');
        return (int)$id;
    }

    /** The status ids of a workflow, in the workflow's own order. */
    private function statusOrder(int $workflowId): array
    {
        $rows = TestServer::pdo()->prepare('SELECT status_id FROM workflow_statuses WHERE workflow_id=? ORDER BY sort_order, status_id');
        $rows->execute([$workflowId]);
        return array_map('intval', $rows->fetchAll(PDO::FETCH_COLUMN));
    }

    /** The stored sort_order column of a workflow, in display order. */
    private function sortOrders(int $workflowId): array
    {
        $rows = TestServer::pdo()->prepare('SELECT sort_order FROM workflow_statuses WHERE workflow_id=? ORDER BY sort_order');
        $rows->execute([$workflowId]);
        return array_map('intval', $rows->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Creates a plain (non-admin) user through the real users page and returns their session. */
    private function plainUserSession(AppSession $admin, string $name = 'dragworker'): AppSession
    {
        $password = 'WorkerPass1234';
        $admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => $name,
            'display_name' => ucfirst($name),
            'password' => $password,
            'role' => 'user',
        ]);
        return new AppSession($name, $password);
    }

    public function test_the_workflow_edit_page_renders_draggable_rows_with_grip_handles(): void
    {
        $admin = $this->adminSession();
        $id = $this->createWorkflow($admin, 'Drag flow');
        $second = $this->addStatus($admin, $id, 'DOING');
        $this->addStatus($admin, $id, 'READY');

        $page = $admin->get('/?page=workflow_edit&id=' . $id);
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('data-tb-status-list', $page->body, 'The list is the drop zone.');
        $this->assertStringContainsString('data-tb-status-row data-status-id="' . $second . '"', $page->body, 'The rows carry their status id.');
        $this->assertStringContainsString('draggable="true" data-tb-status-handle', $page->body, 'The grip handle is the draggable.');
        $this->assertStringContainsString("field('action','reorder_workflow_statuses')", $page->body, 'The drop script posts the workflow reorder action.');
        $this->assertStringContainsString("field('id','" . $id . "')", $page->body, 'The drop names the workflow it reorders.');
        $this->assertStringContainsString('.tb-status-dragging{opacity:.45}', $page->body, 'The dragging visual is defined.');
        $this->assertStringContainsString('Drag a row by its grip', $page->body, 'The hint explains the gesture.');
        // The pre-#217 row mechanics stay: the per-row up/down forms keep
        // working beside the gesture, for the keyboard and without JS.
        $this->assertStringContainsString('value="move_workflow_status"', $page->body);
        $this->assertStringContainsString('aria-label="Move', $page->body);
    }

    public function test_the_page_ships_the_touch_drag_path_for_phones_and_tablets(): void
    {
        // The #156 v2 path, reused: the native HTML5 drag never fires on
        // touch devices, so the page ships a pointer/touch path beside it -
        // press and hold on the grip lifts the row, the row under the finger
        // lights up and the same reorder_workflow_statuses form is submitted
        // on lift. Only the grip starts a touch drag and the mouse keeps the
        // HTML5 path, so the row's buttons and desktop behaviour are unchanged.
        $admin = $this->adminSession();
        $id = $this->createWorkflow($admin, 'Touch flow');
        $this->addStatus($admin, $id, 'READY');

        $page = $admin->get('/?page=workflow_edit&id=' . $id);
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString("e.pointerType==='mouse')return", $page->body, 'The mouse keeps the native HTML5 drag path.');
        $this->assertStringContainsString('PICK_DELAY', $page->body, 'The press-and-hold pick-up delay is defined.');
        $this->assertStringContainsString('[data-tb-status-handle]', $page->body, 'Only the grip starts a touch drag.');
        $this->assertStringContainsString("field('action','reorder_workflow_statuses')", $page->body, 'The touch lift submits the same workflow reorder action.');
        $this->assertStringContainsString('.tb-status-over{outline:2px dashed', $page->body, 'The row highlight visual is defined.');
        $this->assertStringContainsString('.tb-status-noselect{-webkit-touch-callout:none', $page->body, 'The pick-up suppresses the long-press callout.');
        $this->assertStringContainsString('{passive:false}', $page->body, 'The touchmove scroll blocker is registered non-passive.');
        $this->assertStringContainsString('press and hold the grip', $page->body, 'The hint explains the touch gesture.');
    }

    public function test_the_page_shows_the_landing_gap_while_dragging(): void
    {
        // The #156 v3 effect, reused: the desktop drag carries a placeholder
        // gap that sits at the exact landing position while the row is
        // dragged over the list (above a row's midpoint = before it, below =
        // after it, below the last row = the end), the drop inserts the
        // dragged row where the gap stands, and the gap leaves with the drag.
        // The gap carries no data-status-id, so the submitted order only ever
        // lists real rows.
        $admin = $this->adminSession();
        $id = $this->createWorkflow($admin, 'Gap flow');
        $this->addStatus($admin, $id, 'READY');
        $this->addStatus($admin, $id, 'FINISH');

        $page = $admin->get('/?page=workflow_edit&id=' . $id);
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString("gap.setAttribute('data-tb-status-gap','')", $page->body, 'The landing gap is a dedicated placeholder element.');
        $this->assertStringContainsString('.tb-status-gap{height:34px;border:2px dashed', $page->body, 'The gap visual is defined page-scoped.');
        $this->assertStringContainsString('if(y<box.top+box.height/2){target=rows[i];break;}', $page->body, 'The pointer midpoint rule decides before/after.');
        $this->assertStringContainsString('if(target){list.insertBefore(gap,target);}', $page->body, 'The gap moves with the pointer.');
        $this->assertStringContainsString('if(gap.parentNode){list.insertBefore(dragged,gap);}', $page->body, 'The drop lands exactly where the gap showed.');
        $this->assertStringContainsString('var removeGap=function(){if(gap.parentNode){gap.parentNode.removeChild(gap);}};', $page->body, 'The gap leaves with the drag (dragend and drop).');
        $this->assertStringContainsString("list.querySelectorAll('[data-tb-status-row]')", $page->body, 'The submitted order collects only real rows, never the gap.');
    }

    /**
     * #217 round 2 - the two 22:51 bugs: "I can not move status upward only
     * to down" and "I can not move status to the bottom (maybe because the
     * bottom position shown is below the list with a few pixels?)".
     *
     * Root cause one: the landing gap has layout height (34px + borders), and
     * the dragover handler measured the rows WITH the old gap still in the
     * DOM - every gap insertion shifted the rows below it, so the next
     * dragover at the same pointer position computed a different target and
     * the gap oscillated under a stationary pointer (an upward drag could end
     * with the gap flipped back beside the dragged row). The fix measures on
     * the pristine layout: removeGap() runs BEFORE the rows are read.
     *
     * Root cause two: the hover/drop listeners sat on the tbody, but a
     * pointer below the last row leaves the tbody entirely - the drop there
     * never reached the list, so the bottom position was unreachable. The fix
     * binds the listeners to the scroller wrapper (.table-responsive) and
     * gives it a padding-bottom landing strip.
     *
     * The suite pins the script shape per the RealtimeListTest contract; the
     * live real-drag measurements (gap stable at a stationary pointer, the
     * bottom drop landing the row at the end) live in the task report.
     */
    public function test_the_drag_engine_measures_pristine_and_reaches_the_bottom(): void
    {
        $admin = $this->adminSession();
        $id = $this->createWorkflow($admin, 'Round 2 flow');
        $this->addStatus($admin, $id, 'READY');
        $this->addStatus($admin, $id, 'DOING');
        $this->addStatus($admin, $id, 'FINISH');

        $page = $admin->get('/?page=workflow_edit&id=' . $id);
        $this->assertSame(200, $page->status);

        // Root cause one: the pristine measurement ordering.
        $dragoverStart = strpos((string)$page->body, "zone.addEventListener('dragover'");
        $this->assertNotFalse($dragoverStart, 'The dragover listener binds to the zone (the wrapper drop surface).');
        $removeGap = strpos((string)$page->body, 'removeGap();', $dragoverStart);
        $measure = strpos((string)$page->body, 'getBoundingClientRect', $dragoverStart);
        $this->assertNotFalse($removeGap, 'The dragover removes the gap first.');
        $this->assertNotFalse($measure, 'The dragover measures the row boxes.');
        $this->assertLessThan($measure, $removeGap, 'The gap must leave the DOM BEFORE the rows are measured - the #217 round-2 oscillation fix.');

        // Root cause two: the wrapper zone and its landing strip.
        $this->assertStringContainsString("list.closest('.table-responsive')||list", $page->body, 'The zone falls back to the list when no wrapper exists.');
        $this->assertStringContainsString("zone.classList.add('tb-status-dropzone')", $page->body, 'The wrapper carries the landing-strip class.');
        $this->assertStringContainsString('.tb-status-dropzone{padding-bottom:56px}', $page->body, 'The landing strip below the last row is styled page-scoped.');
        $this->assertStringContainsString("zone.addEventListener('drop'", $page->body, 'The drop listener also binds to the zone, so a drop below the table submits.');

        // The same fix rides the shared engine: the statuses page (#156) and
        // the workflow list (#220) emit tb_reorder_list_script with their own
        // gap class names - both surfaces get the pristine measurement and a
        // landing strip of their own.
        $statuses = $admin->get('/?page=statuses');
        $this->assertSame(200, $statuses->status);
        $this->assertStringContainsString("zone.addEventListener('dragover'", $statuses->body, 'The shared engine on the statuses page binds to the zone.');
        $this->assertStringContainsString('.tb-status-gap-dropzone{padding-bottom:56px}', $statuses->body, 'The statuses page carries its landing strip style.');
        $this->assertStringContainsString('removeGap();', $statuses->body, 'The shared engine removes the gap in its dragover.');
        $statusDragover = strpos((string)$statuses->body, "zone.addEventListener('dragover'");
        $statusRemove = strpos((string)$statuses->body, 'removeGap();', $statusDragover);
        $statusMeasure = strpos((string)$statuses->body, 'getBoundingClientRect', $statusDragover);
        $this->assertLessThan($statusMeasure, $statusRemove, 'The shared engine also measures the pristine layout.');

        $workflows = $admin->get('/?page=workflows');
        $this->assertSame(200, $workflows->status);
        $this->assertStringContainsString('.tb-workflow-gap-dropzone{padding-bottom:56px}', $workflows->body, 'The workflow list carries its landing strip style.');
    }

    public function test_a_non_manager_gets_no_grip_and_no_drag_script(): void
    {
        $admin = $this->adminSession();
        $id = $this->createWorkflow($admin, 'Read only flow');
        $first = $this->addStatus($admin, $id, 'READY');
        $worker = $this->plainUserSession($admin);

        // The creator/administrator keeps the full drag UI.
        $creator = $admin->get('/?page=workflow_edit&id=' . $id);
        $this->assertSame(200, $creator->status);
        $this->assertStringContainsString('draggable="true" data-tb-status-handle', $creator->body, 'The manager sees the grips.');

        // A plain user sees the list and its order, with nothing to drag:
        // no grip, no reorder script, no page-scoped drag styles.
        $page = $worker->get('/?page=workflow_edit&id=' . $id);
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('data-tb-status-row data-status-id="' . $first . '"', $page->body, 'The list itself stays visible with its order.');
        $this->assertStringContainsString('Only a manager, administrator or the workflow creator can change the statuses.', $page->body);
        $this->assertStringNotContainsString('data-tb-status-handle', $page->body, 'No grip handle for a non-manager.');
        $this->assertStringNotContainsString('reorder_workflow_statuses', $page->body, 'No drag script for a non-manager.');
        $this->assertStringNotContainsString('.tb-status-gap{', $page->body, 'No drag styles for a non-manager.');
    }

    public function test_a_drop_renumbers_the_workflow_status_order_in_the_submitted_order(): void
    {
        $admin = $this->adminSession();
        $id = $this->createWorkflow($admin, 'Drop flow');
        $progress = $this->addStatus($admin, $id, 'DOING');
        $todo = $this->addStatus($admin, $id, 'READY');
        $done = $this->addStatus($admin, $id, 'FINISH');
        $this->assertSame([$progress, $todo, $done], $this->statusOrder($id), 'The fixture joins last, one by one.');

        // Drop READY on top, FINISH between it and DOING.
        $response = $admin->post('/?page=workflow_edit&id=' . $id, [
            'action' => 'reorder_workflow_statuses', 'id' => (string)$id, 'order' => [(string)$todo, (string)$done, (string)$progress],
        ]);
        $this->assertSame(302, $response->status);
        $this->assertStringContainsString('page=workflow_edit&id=' . $id, (string)$response->header('location'));

        $this->assertSame([$todo, $done, $progress], $this->statusOrder($id), 'The submitted order is the stored order.');
        $this->assertSame([1, 2, 3], $this->sortOrders($id), 'The renumber is a gapless 1..N.');

        $page = $admin->get('/?page=workflow_edit&id=' . $id);
        $this->assertStringContainsString('Workflow order updated.', $page->body, 'The confirmation ribbon renders.');
        $todoPos = strpos($page->body, 'data-status-id="' . $todo . '"');
        $donePos = strpos($page->body, 'data-status-id="' . $done . '"');
        $progressPos = strpos($page->body, 'data-status-id="' . $progress . '"');
        $this->assertTrue($todoPos < $donePos && $donePos < $progressPos, 'The rows render in the dropped order.');
    }

    public function test_a_crafted_order_drops_unknown_and_foreign_ids_and_appends_the_missing_ones(): void
    {
        $admin = $this->adminSession();
        $id = $this->createWorkflow($admin, 'Crafted drop flow');
        $first = $this->addStatus($admin, $id, 'READY');
        $second = $this->addStatus($admin, $id, 'DOING'); // FINISH stays OUT.

        // Unknown ids and statuses the workflow does not hold cannot take a
        // position; the submitted member leads and the missing member follows
        // in its previous order - every row keeps one, nothing snuck in. The
        // 3 is the #52 seeded DONE row: a real status that belongs to the
        // Delivery workflow, exactly the foreign case the guard names.
        $response = $admin->post('/?page=workflow_edit&id=' . $id, [
            'action' => 'reorder_workflow_statuses', 'id' => (string)$id, 'order' => ['999', '3', (string)$second],
        ]);
        $this->assertSame(302, $response->status);
        $this->assertSame([$second, $first], $this->statusOrder($id), 'The known member leads, the missing one follows appended.');
        $this->assertSame([1, 2], $this->sortOrders($id), 'The renumber stays gapless.');

        // An empty order list is refused honestly.
        $response = $admin->post('/?page=workflow_edit&id=' . $id, [
            'action' => 'reorder_workflow_statuses', 'id' => (string)$id,
        ]);
        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('Nothing to order.', $response->body);
        $this->assertSame([$second, $first], $this->statusOrder($id), 'The refusal changed nothing.');
    }

    public function test_only_a_manager_can_reorder(): void
    {
        $admin = $this->adminSession();
        $id = $this->createWorkflow($admin, 'Guarded order flow');
        $first = $this->addStatus($admin, $id, 'READY');
        $second = $this->addStatus($admin, $id, 'DOING');
        $worker = $this->plainUserSession($admin, 'orderworker');

        // A plain user's POST is refused by the same guard the other
        // workflow-status actions keep, and the order stays untouched.
        $response = $worker->post('/?page=workflow_edit&id=' . $id, [
            'action' => 'reorder_workflow_statuses', 'id' => (string)$id, 'order' => [(string)$second, (string)$first],
        ]);
        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('Only a manager, administrator or workflow creator can edit this workflow.', $response->body);
        $this->assertSame([$first, $second], $this->statusOrder($id), 'The stored order is untouched by the plain user.');

        // An unknown workflow id is a 404 - the same honest answer the #187
        // edit page gives every other request for a workflow that is not there.
        $response = $admin->post('/?page=workflow_edit&id=999999', [
            'action' => 'reorder_workflow_statuses', 'id' => '999999', 'order' => ['2', '1'],
        ]);
        $this->assertSame(404, $response->status);
        $this->assertStringContainsString('Workflow not found.', $response->body);
    }
}
