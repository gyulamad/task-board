<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use PDO;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #220: the workflow list page orders its rows by drag & drop - the
 * same engine the statuses page ships for its rows (#156), emitted from the
 * ONE shared tb_reorder_list_script()/tb_reorder_list_style() source with
 * this page's selectors, attribute names, class names and action. A drop
 * reorders the tbody rows and POSTs their new id order through a plain form,
 * and the reorder_workflows action renumbers workflows.sort_order 1..N in
 * exactly that order (the shared tb_apply_row_order() helper). Only known
 * workflow ids take a position, every stored workflow keeps one (a short
 * list appends the missing ones in their previous order), the grip only
 * renders in the list's natural order, and the action is administrator-only
 * like the statuses reorder.
 */
final class WorkflowDragDropTest extends E2eTestCase
{
    /** The fixture workflow ids (the boot-time General workflow is row 1, the fixtures follow). */
    private int $alphaId = 0;
    private int $betaId = 0;
    private int $gammaId = 0;
    private int $generalId = 0;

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

    protected function setUp(): void
    {
        parent::setUp();
        // The boot-time General workflow (#51 bootstrap) sits in front; the
        // three fixtures are created in order behind it - the COALESCE(MAX)+1
        // insert puts each new one at the end of the drag & drop list.
        $admin = $this->adminSession();
        foreach (['Alpha workflow', 'Beta workflow', 'Gamma workflow'] as $i => $name) {
            $response = $admin->post('/?page=workflow_new', [
                'action' => 'save_workflow', 'name' => $name,
                'description' => 'Fixture workflow ' . ($i + 1),
                'department_id' => (string)$this->fixtureDepartment($admin),
            ]);
            $this->assertSame(302, $response->status, 'Workflow creation should redirect.');
        }
        $rows = TestServer::pdo()->query('SELECT id, name FROM workflows')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            if ($row['name'] === 'Alpha workflow') $this->alphaId = (int)$row['id'];
            if ($row['name'] === 'Beta workflow') $this->betaId = (int)$row['id'];
            if ($row['name'] === 'Gamma workflow') $this->gammaId = (int)$row['id'];
            if ($row['name'] === 'Delivery') $this->generalId = (int)$row['id'];
        }
        $this->assertTrue($this->alphaId > 0 && $this->betaId > 0 && $this->gammaId > 0 && $this->generalId > 0, 'The fixture workflows (and the #52 Delivery seed) exist.');
    }

    private function orders(): array
    {
        $rows = TestServer::pdo()->query('SELECT id, sort_order FROM workflows ORDER BY id')->fetchAll();
        $out = [];
        foreach ($rows as $row) $out[(int)$row['id']] = (int)$row['sort_order'];
        return $out;
    }

    public function test_the_workflows_page_renders_draggable_rows_with_grip_handles(): void
    {
        $admin = $this->adminSession();

        $page = $admin->get('/?page=workflows');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('data-tb-workflow-list', $page->body, 'The tbody is the drop zone.');
        $this->assertStringContainsString('data-tb-workflow-row data-workflow-id="' . $this->alphaId . '"', $page->body, 'The rows carry their workflow id.');
        $this->assertStringContainsString('draggable="true" data-tb-workflow-handle', $page->body, 'The grip handle is the draggable.');
        $this->assertStringContainsString("field('action','reorder_workflows')", $page->body, 'The drop script posts the reorder action.');
        $this->assertStringContainsString('.tb-workflow-dragging{opacity:.45}', $page->body, 'The dragging visual is defined.');
        $this->assertStringContainsString('>#1</span>', $page->body, 'The stored position renders beside the grip.');
        $this->assertStringContainsString('Drag a row by its grip to set the list order', $page->body, 'The hint explains the gesture and the natural-order scope.');
    }

    public function test_the_workflows_page_ships_the_touch_drag_path_for_phones_and_tablets(): void
    {
        $admin = $this->adminSession();

        $page = $admin->get('/?page=workflows');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString("e.pointerType==='mouse')return", $page->body, 'The mouse keeps the native HTML5 drag path.');
        $this->assertStringContainsString('PICK_DELAY', $page->body, 'The press-and-hold pick-up delay is defined.');
        $this->assertStringContainsString('[data-tb-workflow-handle]', $page->body, 'Only the grip starts a touch drag.');
        $this->assertStringContainsString("field('action','reorder_workflows')", $page->body, 'The touch drop submits the same reorder_workflows action.');
        $this->assertStringContainsString('.tb-workflow-over{outline:2px dashed', $page->body, 'The row highlight visual is defined.');
        $this->assertStringContainsString('.tb-workflow-noselect{-webkit-touch-callout:none', $page->body, 'The pick-up suppresses the long-press callout.');
        $this->assertStringContainsString('{passive:false}', $page->body, 'The touchmove scroll blocker is registered non-passive.');
        $this->assertStringContainsString('press and hold the grip', $page->body, 'The hint explains the touch gesture.');
    }

    public function test_the_workflows_page_shows_the_landing_gap_while_dragging(): void
    {
        // The #156 v3 landing gap, from the same engine source: the dashed
        // gap sits at the exact landing position while the row is dragged
        // over the list (above a row's midpoint = before it, below = after
        // it, below the last row = the end), the drop inserts the dragged row
        // where the gap stands, and the gap leaves with the drag. The gap
        // carries no data-workflow-id, so the submitted order only ever lists
        // real rows.
        $admin = $this->adminSession();

        $page = $admin->get('/?page=workflows');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString("TBDD.gap('tr','data-tb-workflow-gap','tb-workflow-gap')", $page->body, 'The landing gap is a dedicated placeholder element, built through the shared #228 core with this page\'s tag, attribute and class.');
        $this->assertStringContainsString('gap:function(tag,attr,cls){var g=document.createElement(tag)', $page->body, 'The gap is built by the shared core - one placeholder mechanism for every drag & drop on the board.');
        $this->assertStringContainsString('.tb-workflow-gap{height:34px;border:2px dashed', $page->body, 'The gap visual is defined page-scoped.');
        $this->assertStringContainsString('if(y<box.top+box.height/2){target=rows[i];break;}', $page->body, 'The pointer midpoint rule decides before/after.');
        $this->assertStringContainsString('if(target){list.insertBefore(gap,target);}', $page->body, 'The gap moves with the pointer.');
        $this->assertStringContainsString('if(gap.parentNode){list.insertBefore(dragged,gap);}', $page->body, 'The drop lands exactly where the gap showed.');
        $this->assertStringContainsString('var removeGap=function(){if(gap.parentNode){gap.parentNode.removeChild(gap);}};', $page->body, 'The gap leaves with the drag (dragend and drop).');
        $this->assertStringContainsString("list.querySelectorAll('[data-tb-workflow-row]')", $page->body, 'The submitted order collects only real rows, never the gap.');
    }

    public function test_a_drop_renumbers_the_workflows_in_the_submitted_order(): void
    {
        $admin = $this->adminSession();

        // Fresh fixtures behind the General bootstrap: Alpha, Beta, Gamma.
        // Drop Gamma on top, keep the fixture order, General trails last.
        $response = $admin->post('/?page=workflows', [
            'action' => 'reorder_workflows',
            'order' => [(string)$this->gammaId, (string)$this->alphaId, (string)$this->betaId, (string)$this->generalId],
        ]);
        $this->assertSame(302, $response->status);
        $this->assertStringContainsString('page=workflows', (string)$response->header('location'));

        $orders = $this->orders();
        $this->assertSame(1, $orders[$this->gammaId], 'The first submitted row takes position 1.');
        $this->assertSame(2, $orders[$this->alphaId], 'The second takes position 2.');
        $this->assertSame(3, $orders[$this->betaId], 'The third takes position 3.');
        $this->assertSame(4, $orders[$this->generalId], 'The fourth takes position 4.');

        $page = $admin->get('/?page=workflows');
        $this->assertStringContainsString('Workflow order updated.', $page->body, 'The confirmation ribbon renders.');
        $gammaPos = strpos($page->body, 'data-workflow-id="' . $this->gammaId . '"');
        $alphaPos = strpos($page->body, 'data-workflow-id="' . $this->alphaId . '"');
        $betaPos = strpos($page->body, 'data-workflow-id="' . $this->betaId . '"');
        $this->assertTrue($gammaPos < $alphaPos && $alphaPos < $betaPos, 'The rows render in the dropped order.');
    }

    public function test_a_crafted_order_drops_unknown_ids_and_appends_the_missing_ones(): void
    {
        $admin = $this->adminSession();

        // Unknown ids cannot take a position; workflows missing from the list
        // follow appended in their previous order - every row keeps one.
        // Only Beta is submitted; General, Alpha and Gamma (in their previous
        // order) take the positions behind it.
        $response = $admin->post('/?page=workflows', [
            'action' => 'reorder_workflows', 'order' => ['999', (string)$this->betaId],
        ]);
        $this->assertSame(302, $response->status);
        $orders = $this->orders();
        $this->assertSame(1, $orders[$this->betaId], 'The submitted known row leads.');
        $this->assertSame(2, $orders[$this->generalId], 'The first missing row follows in its previous order.');
        $this->assertSame(3, $orders[$this->alphaId], 'The second missing row keeps the tail.');
        $this->assertSame(4, $orders[$this->gammaId], 'The last missing row closes the list.');

        // An empty order list is refused honestly.
        $response = $admin->post('/?page=workflows', ['action' => 'reorder_workflows']);
        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('Nothing to order.', $response->body);
        $this->assertSame(1, $this->orders()[$this->betaId], 'The refusal changed nothing.');
    }

    public function test_only_an_administrator_can_reorder(): void
    {
        $this->adminSession();
        $admin = $this->adminSession();
        $admin->post('/?page=admin', [
            'action' => 'add_user', 'username' => 'worker220',
            'display_name' => 'Worker 220', 'password' => 'WorkerPass22022', 'role' => 'user',
        ]);
        $worker = new AppSession('worker220', 'WorkerPass22022');

        $response = $worker->post('/?page=workflows', [
            'action' => 'reorder_workflows', 'order' => ['3', '2', '1'],
        ]);
        $this->assertSame(403, $response->status, 'The workflows page answers 403 to everyone but an administrator.');
        $this->assertStringContainsString('Forbidden.', $response->body);
        // #52: the seeded Delivery workflow keeps its row beside the three fixtures.
        $this->assertSame([1, 2, 3, 4], array_values($this->orders()), 'The stored order is untouched by the plain user.');
    }

    public function test_the_grip_only_renders_in_the_lists_natural_order(): void
    {
        // Dragging inside a name-sorted or searched subset would move rows
        // the visitor is not looking at, so everything #220 adds disappears
        // outside the natural order and the list renders exactly like the
        // pre-#220 one (a plain sortable table).
        $admin = $this->adminSession();

        $sorted = $admin->get('/?page=workflows&sort=name&dir=asc');
        $this->assertSame(200, $sorted->status);
        $this->assertStringNotContainsString('data-tb-workflow-handle', $sorted->body, 'A name-sorted list has no grip.');
        $this->assertStringNotContainsString('data-tb-workflow-list', $sorted->body, 'A name-sorted list is not a drop zone.');
        $this->assertStringNotContainsString("field('action','reorder_workflows')", $sorted->body, 'A name-sorted list ships no engine.');
        $this->assertStringContainsString('Alpha workflow', $sorted->body, 'The rows still render.');

        $searched = $admin->get('/?page=workflows&q=Beta');
        $this->assertSame(200, $searched->status);
        $this->assertStringNotContainsString('data-tb-workflow-handle', $searched->body, 'A searched list has no grip.');
        $this->assertStringNotContainsString("field('action','reorder_workflows')", $searched->body, 'A searched list ships no engine.');
        $this->assertStringContainsString('Beta workflow', $searched->body, 'The search itself keeps working.');

        $natural = $admin->get('/?page=workflows');
        $this->assertStringContainsString('data-tb-workflow-handle', $natural->body, 'The natural order keeps the grip.');
    }

    public function test_a_deployment_without_the_column_self_heals_it_on_the_first_request(): void
    {
        // A deployment that predates #220 has no workflows.sort_order; the
        // first request's schema self-heal adds it (the same discipline as
        // the complexity/priority/kanban_rank columns), and the reorder then
        // works without any manual upgrade step.
        $pdo = TestServer::pdo();
        $pdo->exec('ALTER TABLE workflows DROP COLUMN sort_order');
        $admin = $this->adminSession();

        $page = $admin->get('/?page=workflows');
        $this->assertSame(200, $page->status, 'The self-healed page renders.');
        // The catalog read is dialect-branched (#248): PRAGMA table_info is
        // SQLite-only syntax and dies with error 1064 on the MySQL job.
        $columns = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? array_column($pdo->query('SHOW COLUMNS FROM workflows')->fetchAll(PDO::FETCH_ASSOC), 'Field')
            : array_column($pdo->query('PRAGMA table_info(workflows)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        $this->assertContains('sort_order', $columns, 'The self-heal added the column back.');

        $response = $admin->post('/?page=workflows', [
            'action' => 'reorder_workflows',
            'order' => [(string)$this->gammaId, (string)$this->alphaId, (string)$this->betaId, (string)$this->generalId],
        ]);
        $this->assertSame(302, $response->status, 'The reorder works right after the heal.');
        $this->assertSame(1, $this->orders()[$this->gammaId], 'The dropped order persisted.');
    }

    // Task #233: "workflow list drag and drop is not working, when I drop the
    // item into a new position nothing is happening". Root cause, reproduced
    // in a real Chromium against the tip before the fix: the engine bound
    // dragover/drop to the TBODY, but the landing gap is pointer-events:none
    // BY DESIGN, so a release over the gap - the exact place the page hint
    // tells the user to aim - hit-tested to the surrounding TABLE and bubbled
    // PAST the tbody's listeners; the last dragover stayed unprevented and the
    // browser never fired 'drop' at all. The HTTP suite cannot drive real drag
    // events, so this pin holds the emitted source: the listeners ride the
    // widened drop zone (closest table for a table list, the list itself for a
    // UL), verified in a real browser on both paths (workflow list reorders
    // and flashes 'Workflow order updated.', the statuses list is unchanged).
    public function test_the_engine_binds_its_drag_listeners_to_the_widened_drop_zone(): void
    {
        $admin = $this->adminSession();

        $page = $admin->get('/?page=workflows');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString("var zone=list.closest('table')||list;", $page->body, 'The engine widens the drop zone to the closest table when the list lives inside one (#233).');
        $this->assertStringContainsString("zone.addEventListener('dragover'", $page->body, 'dragover is prevented on the widened zone - a release over the gap or the between-row space must land.');
        $this->assertStringContainsString("zone.addEventListener('drop'", $page->body, 'The drop handler sits on the widened zone, so a drop that hit-tests to the TABLE still reaches the engine.');
        $this->assertStringContainsString("zone.addEventListener('pointermove'", $page->body, 'The touch path rides the same widened zone - a finger over the gap produces its pointer events on the TABLE too.');
        $this->assertStringNotContainsString("list.addEventListener('drop'", $page->body, 'The tbody-bound drop listener is gone - a drop released on the gap never reached it.');
        $this->assertStringNotContainsString("list.addEventListener('pointermove'", $page->body, 'The tbody-bound touch listener is gone for the same reason.');
    }
}
