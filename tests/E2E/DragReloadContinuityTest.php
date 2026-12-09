<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #2 - the drag-reload continuity.
 *
 * The report: on the Edit workflow page a drag & drop reorder stores the new
 * order properly but the page reloads to the TOP, and nothing stops the next
 * drag from starting mid-reload. The kanban board had already solved the same
 * full-reload round-trip for its own drops (#175 round 2: a sessionStorage
 * marker written before the submit, restored exactly once on the load the drop
 * produced, the #228 instant-jump discipline) and the #222 round 2 refresh
 * script captured inner scrollers for the horizontal axis. This ticket
 * abstracts the pair into ONE shared asset - tb_drag_reload_assets(), rendered
 * once from render_footer: the submit API stores BOTH axes (window vertical +
 * horizontal plus every inner scroller's scrollLeft), raises the blocking
 * overlay that keeps the next drag from starting before the reload lands, and
 * the reader restores instantly on the fresh page and clears the marker. The
 * drag & drop reorder engine (the shared tb_reorder_list_script source), the
 * workflow edit page's inline status-table engine and the reorder arrow forms
 * all arm their reloads through it. No JS runner exists in the suite (the
 * #248-class precedent): these pins read the shipped script text; the RUNTIME
 * behaviour was verified live with real gestures in a real browser on the UAT
 * repro - hover-to-reload, the overlay visible during the round-trip, the
 * viewport back on the dropped row after the reload.
 */
final class DragReloadContinuityTest extends E2eTestCase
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
        $row = TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'");
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The fixture department should have been stored.');
        return (int)$id;
    }

    /** Creates a workflow through the real form and returns its id. */
    private function createWorkflow(AppSession $session, string $name): int
    {
        $session->get('/?page=workflow_new');
        $session->post('/?page=workflow_new', [
            'action' => 'save_workflow',
            'id' => '0',
            'name' => $name,
            'description' => 'A kanban definition.',
            'department_id' => (string)$this->fixtureDepartment($session),
        ]);
        $row = TestServer::pdo()->prepare('SELECT id FROM workflows WHERE name=?');
        $row->execute([$name]);
        return (int)$row->fetchColumn();
    }

    /** Adds one global status to a workflow through the edit page's action. */
    private function addStatus(AppSession $session, int $workflowId, int $statusId): void
    {
        $session->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'add_workflow_status',
            'id' => (string)$workflowId,
            'status_id' => (string)$statusId,
        ]);
    }

    /** Creates a fresh status INSIDE the workflow through the on-the-spot
     * form (#51: a status always belongs to a workflow - the seeded rows
     * live in the boot-time General workflow). Returns the new status id. */
    private function createStatusIn(AppSession $session, int $workflowId, string $name): int
    {
        $session->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'create_workflow_status',
            'id' => (string)$workflowId,
            'name' => $name,
        ]);
        $row = TestServer::pdo()->prepare('SELECT s.id FROM statuses s JOIN workflow_statuses ws ON ws.status_id=s.id WHERE ws.workflow_id=? AND s.name=? ORDER BY s.id DESC LIMIT 1');
        $row->execute([$workflowId, $name]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'the workflow-owned status exists');
        return (int)$id;
    }

    public function test_the_continuity_assets_ship_once_on_the_workflow_edit_page(): void
    {
        $admin = $this->adminSession();
        $id = $this->createWorkflow($admin, 'Reload flow');
        $this->createStatusIn($admin, $id, 'TODO');
        $page = $admin->get('/?page=workflow_edit&id=' . $id);
        $this->assertSame(200, $page->status);
        // One overlay, one reader, one submit API - the shared asset renders
        // exactly once no matter how many engines the page carries.
        $this->assertSame(1, substr_count($page->body, 'id="tb-drag-reloader"'), 'The blocking overlay renders exactly once.');
        $this->assertSame(1, substr_count($page->body, "var KEY='tb-drag-return-scroll';"), 'The continuity reader renders exactly once.');
        $this->assertTrue($page->contains('window.TBDragReload={'), 'The submit API is on the page.');
    }

    public function test_the_workflow_edit_drop_and_touch_lift_both_arm_the_reload(): void
    {
        $admin = $this->adminSession();
        $id = $this->createWorkflow($admin, 'Armed flow');
        $this->createStatusIn($admin, $id, 'IN PROGRESS');
        $this->createStatusIn($admin, $id, 'TODO');
        $page = $admin->get('/?page=workflow_edit&id=' . $id);
        // Both submit paths of the inline status-table engine hand the form to
        // the shared continuity API - the plain form.submit() is only the
        // fallback for a page that somehow ships without the assets.
        $this->assertSame(2, substr_count($page->body, 'if(window.TBDragReload){window.TBDragReload.submit(form);}else{form.submit();}'), 'The mouse drop and the touch lift both arm the reload.');
        $this->assertTrue($page->contains("field('action','reorder_workflow_statuses')"), 'The reorder action still posts exactly as before.');
    }

    public function test_the_workflow_edit_arrow_pair_arms_the_reload(): void
    {
        // #2 v2 (review round): the workflow edit page's own up/down pair
        // (move_workflow_status) is hand-rendered beside the grip - not the
        // tb_reorder_arrow_forms() helper the other surfaces use - and posted
        // without the arm, so a keyboard reorder on the reported page still
        // reloaded to the top. The pair rides the same onsubmit arm now: a
        // keyboard reorder round-trips the continuity exactly like the drag.
        $admin = $this->adminSession();
        $id = $this->createWorkflow($admin, 'Arrow flow');
        $this->createStatusIn($admin, $id, 'IN PROGRESS');
        $this->createStatusIn($admin, $id, 'TODO');
        $page = $admin->get('/?page=workflow_edit&id=' . $id);
        // Two status rows, each carrying the up AND the down form: 2 x 2 = 4
        // armed forms, one per button.
        $this->assertSame(4, substr_count($page->body, 'onsubmit="if(window.TBDragReload){TBDragReload.submit(this);return false;}"'), 'Every up/down button of the page\'s own pair arms the same reload.');
        $this->assertSame(4, substr_count($page->body, 'name="action" value="move_workflow_status"'), 'The pair keeps posting the move_workflow_status action.');
    }

    public function test_the_shared_engine_and_the_arrow_forms_arm_the_reload(): void
    {
        $admin = $this->adminSession();
        // The statuses page emits the shared reorder engine AND the arrow
        // forms: every reload-producing surface arms through the same API.
        $page = $admin->get('/?page=statuses');
        $this->assertSame(200, $page->status);
        $this->assertSame(2, substr_count($page->body, 'if(window.TBDragReload){window.TBDragReload.submit(form);}else{form.submit();}'), 'The shared engine arms both of its submit paths.');
        $this->assertTrue($page->contains('onsubmit="if(window.TBDragReload){TBDragReload.submit(this);return false;}"'), 'The arrow forms arm the same reload.');

        // The workflow list page emits the same shared source with its own
        // action - the engine renders once the list has rows to order.
        foreach (['One workflow', 'Two workflow'] as $name) {
            $admin->post('/?page=workflow_new', ['action' => 'save_workflow', 'name' => $name, 'description' => 'Fixture.']);
        }
        $page = $admin->get('/?page=workflows');
        $this->assertSame(200, $page->status);
        $this->assertSame(2, substr_count($page->body, 'if(window.TBDragReload){window.TBDragReload.submit(form);}else{form.submit();}'), 'The workflow list arms both of its submit paths too.');
        $this->assertTrue($page->contains("field('action','reorder_workflows')"), 'The reorder action is unchanged.');
    }

    public function test_the_reader_restores_both_axes_and_clears_the_marker(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=kanban');
        $this->assertSame(200, $page->status);
        // The restore is instant on BOTH axes (the #228 discipline: the page
        // css ships a smooth scroll-behavior that would glide from the top),
        // the inner scrollers get their scrollLeft back (the #222 round 2
        // capture shape) and the marker is consumed exactly once - a later
        // manual reload keeps the normal top-of-page behaviour.
        $this->assertTrue($page->contains("window.scrollTo({top:s.y||0,left:s.x||0,behavior:'instant'})"), 'Both axes restore instantly.');
        $this->assertTrue($page->contains('els[i].scrollLeft=s.xs[i]'), 'The inner scrollers restore their horizontal offset.');
        $this->assertTrue($page->contains('sessionStorage.removeItem(KEY)'), 'The marker is consumed on the restore.');
        $this->assertSame(1, substr_count($page->body, "var KEY='tb-drag-return-scroll';"), 'The shared asset renders once here too.');
    }

    public function test_the_overlay_blocks_interaction_until_the_reload_lands(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=statuses');
        // The blocking curtain: full-screen, above everything, click-through
        // impossible (cursor:progress over the whole viewport) while it shows.
        $this->assertTrue($page->contains('.tb-drag-reloader{position:fixed;inset:0;z-index:2000;display:none'), 'The overlay is a full-screen fixed curtain.');
        $this->assertTrue($page->contains('.tb-drag-reloader[data-on="1"]{display:block}'), 'The submit raises the curtain.');
        $this->assertTrue($page->contains("if(overlay)overlay.setAttribute('data-on','1');"), 'The submit arms the curtain before handing the form over.');
        $this->assertTrue($page->contains('Saving the new order'), 'The overlay names what is happening.');
    }

    public function test_the_kanban_round_trip_stays_untouched(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=kanban');
        // The kanban's own #175 round 2 marker and its ajax drop path keep
        // working byte-identically - the shared asset only ADDS the continuity
        // pair for the reload-producing surfaces; the kanban ajax success path
        // clears its own marker and never shows an overlay (no reload happens
        // there). #9 arms exactly ONE kanban surface - the card assignee
        // picker's save, a full-reload round-trip by design - so the pin moves
        // from "zero arms" to "the one assignee arm and nothing else".
        // #140: three drop paths carry the marker now - the mouse single
        // drop, the multi drop's fallback form and the touch path.
        $this->assertSame(3, substr_count($page->body, "sessionStorage.setItem('tb-kanban-return-scroll',String(Math.round(window.scrollY||0)));"), 'The kanban drop paths keep their own scroll marker.');
        $this->assertSame(1, substr_count($page->body, "window.TBDragReload.submit(form);"), '#9 arms only the assignee picker save - the ajax drop never reloads and stays unarmed.');
    }
}
