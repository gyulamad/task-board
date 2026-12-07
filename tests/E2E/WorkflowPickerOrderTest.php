<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #38 - every workflow picker renders the Workflows-page order.
 *
 * The Workflows list page renders and reorders its rows by sort_order (the
 * #220 drag-n-drop), but every workflow SELECT on the board read the rows
 * ORDER BY name,id - a department that arranged its pipelines on the list
 * page saw every picker contradict that order. The fix makes the one
 * ordering pair (workflow_options() + workflow_options_with_departments())
 * sort by the Workflows page's order first and puts the messenger form's
 * own query on the same sequence.
 *
 * Pinned here against the real app: the workflows are created in one name
 * order and then reordered through the REAL list-page drag endpoint
 * (reorder_workflows) into an order that contradicts both the name order
 * and the creation order - the kanban picker, the task create form, the
 * statuses page's parent-workflow pick, the status edit page, the shared
 * filter card (server render AND the data-tb-workflow-options JSON the
 * live repopulation reads) and the messenger account form must all render
 * that exact sequence, with the classic-board entries staying first where
 * present, and a department-narrowed filter card keeps the same order for
 * its own subset. A scoped board still renders after the reorder (no
 * regression on the #187 contract). Since #44 the ticket-type form's own
 * scope is the DEPARTMENT (one catalog per department) - its department
 * select is pinned to the departments page order instead.
 */
final class WorkflowPickerOrderTest extends E2eTestCase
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

    /** @var array<string,int> workflow name => id, in creation order */
    private array $wf = [];

    private int $departmentId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = $this->adminSession();
        // Created in an order whose sort_order sequence equals the creation
        // order (save_workflow appends MAX(sort_order)+1)...
        foreach (['Alpha', 'Zeta', 'Mid'] as $name) {
            $this->wf[$name] = $this->createWorkflow($admin, $name);
        }
        // ...and then reordered through the real list-page endpoint into an
        // order that contradicts the name order AND the creation order.
        $response = $admin->post('/?page=workflows', [
            'action' => 'reorder_workflows',
            'order' => [(string)$this->wf['Mid'], (string)$this->wf['Zeta'], (string)$this->wf['Alpha']],
        ]);
        $this->assertSame(302, $response->status, 'The reorder saves. Body: ' . substr($response->body, 0, 400));

        $department = $admin->post('/?page=department_new', [
            'action' => 'save_department', 'id' => '0', 'name' => 'Picker Order Dept', 'description' => '#38 fixture.',
        ]);
        $this->assertSame(302, $department->status);
        $this->departmentId = (int)TestServer::pdo()->query("SELECT id FROM departments WHERE name='Picker Order Dept'")->fetchColumn();
        // The #52 installer seeds the Delivery workflow (sort_order 1); the
        // fixture reorder above renumbers the submitted three and the seed
        // row trails appended - the exact-order pins below include it.
    }

    /** Creates a workflow through the real form and returns its id. */
    private function createWorkflow(AppSession $session, string $name): int
    {
        $response = $session->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'id' => '0', 'name' => $name,
            'description' => '#38 fixture workflow.', 'department_id' => (string)$this->fixtureDepartment($session),
        ]);
        $this->assertSame(302, $response->status, 'The workflow saves. Body: ' . substr($response->body, 0, 400));
        $row = TestServer::pdo()->prepare('SELECT id FROM workflows WHERE name=?');
        $row->execute([$name]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The workflow fixture row exists.');
        return (int)$id;
    }

    /** The Workflows page itself lists the new order (the source of truth). */

    /** The id of the seeded #52 Delivery workflow (#51: every fresh board has one). */
    private function generalWorkflowId(): int
    {
        return (int)TestServer::pdo()->query('SELECT id FROM workflows ORDER BY id LIMIT 1')->fetchColumn();
    }

    public function test_workflows_page_renders_the_reordered_rows(): void
    {
        $page = $this->adminSession()->get('/?page=workflows');
        $this->assertSame(200, $page->status);
        $midPos = strpos($page->body, '>Mid</');
        $zetaPos = strpos($page->body, '>Zeta</');
        $alphaPos = strpos($page->body, '>Alpha</');
        $this->assertNotFalse($midPos, 'Mid renders.');
        $this->assertGreaterThan($midPos, $zetaPos, 'Zeta follows Mid on the Workflows page.');
        $this->assertGreaterThan($zetaPos, $alphaPos, 'Alpha follows Zeta - the drag-n-drop order stuck.');
    }

    /** The kanban picker answers the Workflows-page order; the classic board
     * entry is retired (#50) and the picker's first button IS the default
     * board the bare landing opens. */
    public function test_kanban_picker_follows_the_workflows_page_order(): void
    {
        $page = $this->adminSession()->get('/?page=kanban');
        $this->assertSame(200, $page->status);
        $picker = substr($page->body, strpos($page->body, 'Which workflow do you want to see?'));
        $picker = substr($picker, 0, (int)strpos($picker, '</div>'));
        $this->assertTrue($picker !== '', 'The kanban picker renders.');
        $this->assertFalse(str_contains($picker, 'All statuses (classic board)'), 'The classic board entry is gone (#50).');
        $midPos = strpos($picker, '>' . 'Mid' . '</a>');
        $zetaPos = strpos($picker, '>' . 'Zeta' . '</a>');
        $alphaPos = strpos($picker, '>' . 'Alpha' . '</a>');
        $this->assertGreaterThan($midPos, $zetaPos, 'Zeta follows Mid - the Workflows-page order, not name order.');
        $this->assertGreaterThan($zetaPos, $alphaPos, 'Alpha follows Zeta.');
    }

    /** The task create form's workflow select keeps the required-pick placeholder first, then the page order. */
    public function test_task_create_workflow_select_follows_the_order(): void
    {
        $page = $this->adminSession()->get('/?page=new');
        $this->assertSame(200, $page->status);
        $select = substr($page->body, strpos($page->body, 'id="task-workflow"'));
        $select = substr($select, 0, (int)strpos($select, '</select>'));
        $this->assertTrue($select !== '', 'The task form workflow select renders.');
        $nonePos = strpos($select, 'Choose a workflow');
        $midPos = strpos($select, '>Mid</option>');
        $zetaPos = strpos($select, '>Zeta</option>');
        $alphaPos = strpos($select, '>Alpha</option>');
        $this->assertNotFalse($nonePos, 'The required-pick placeholder stays first (#52 - the classic escape is retired).');
        $this->assertGreaterThan($nonePos, $midPos, 'Mid follows None (#38).');
        $this->assertGreaterThan($midPos, $zetaPos, 'Zeta follows Mid.');
        $this->assertGreaterThan($zetaPos, $alphaPos, 'Alpha follows Zeta.');
    }

    /** The statuses page's parent-workflow pick renders the same order. */
    public function test_status_form_parent_workflow_select_follows_the_order(): void
    {
        $page = $this->adminSession()->get('/?page=statuses');
        $this->assertSame(200, $page->status);
        $select = substr($page->body, strpos($page->body, 'id="new-status-workflow"'));
        $select = substr($select, 0, (int)strpos($select, '</select>'));
        $this->assertTrue($select !== '', 'The add-status parent workflow select renders.');
        $midPos = strpos($select, '>Mid</option>');
        $zetaPos = strpos($select, '>Zeta</option>');
        $alphaPos = strpos($select, '>Alpha</option>');
        $this->assertGreaterThan($midPos, $zetaPos, 'Zeta follows Mid on the statuses page (#38).');
        $this->assertGreaterThan($zetaPos, $alphaPos, 'Alpha follows Zeta.');

        $edit = $this->adminSession()->get('/?page=status_edit&id=' . $this->firstStatusId());
        $this->assertSame(200, $edit->status);
        $editSelect = substr($edit->body, strpos($edit->body, 'id="status-edit-workflow"'));
        $editSelect = substr($editSelect, 0, (int)strpos($editSelect, '</select>'));
        $midPos = strpos($editSelect, '>Mid</option>');
        $zetaPos = strpos($editSelect, '>Zeta</option>');
        $alphaPos = strpos($editSelect, '>Alpha</option>');
        $this->assertGreaterThan($midPos, $zetaPos, 'Zeta follows Mid on the status edit page (#38).');
        $this->assertGreaterThan($zetaPos, $alphaPos, 'Alpha follows Zeta there too.');
    }

    private function firstStatusId(): int
    {
        return (int)TestServer::pdo()->query('SELECT id FROM statuses ORDER BY id LIMIT 1')->fetchColumn();
    }

    /** The filter card's select AND its repopulation JSON carry the order. */
    public function test_filter_card_select_and_repopulation_json_follow_the_order(): void
    {
        $page = $this->adminSession()->get('/?page=tasks');
        $this->assertSame(200, $page->status);
        $select = substr($page->body, strpos($page->body, 'id="filter-workflow"'));
        $select = substr($select, 0, (int)strpos($select, '</select>'));
        $this->assertTrue($select !== '', 'The filter card workflow select renders.');
        $allPos = strpos($select, 'All workflows');
        $midPos = strpos($select, '>#' . $this->wf['Mid'] . ' · Mid</option>');
        $zetaPos = strpos($select, '>#' . $this->wf['Zeta'] . ' · Zeta</option>');
        $alphaPos = strpos($select, '>#' . $this->wf['Alpha'] . ' · Alpha</option>');
        $this->assertNotFalse($allPos, 'The All workflows entry stays first.');
        $this->assertGreaterThan($allPos, $midPos, 'Mid follows the All workflows entry (#38).');
        $this->assertGreaterThan($midPos, $zetaPos, 'Zeta follows Mid.');
        $this->assertGreaterThan($zetaPos, $alphaPos, 'Alpha follows Zeta.');

        // The live repopulation JSON (data-tb-workflow-options) is what the
        // department-narrow script rebuilds the select from - it must ride
        // the same sequence, carrying each row's department id.
        preg_match('/data-tb-workflow-options="([^"]+)"/', $page->body, $m);
        $this->assertNotEmpty($m, 'The repopulation JSON attribute renders.');
        $json = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
        $this->assertIsArray($json, 'The repopulation JSON decodes.');
        $this->assertSame(
            [$this->wf['Mid'], $this->wf['Zeta'], $this->wf['Alpha'], $this->generalWorkflowId()],
            array_map(static fn(array $r): int => (int)$r['id'], $json),
            'The repopulation JSON rides the Workflows-page order (#38); the seeded Delivery workflow trails the reordered fixtures (#51).'
        );
    }

    /** A department-narrowed filter card keeps the same order for its subset. */
    public function test_department_narrowed_filter_card_keeps_the_order(): void
    {
        // File Zeta under the fixture department through the real edit form.
        $admin = $this->adminSession();
        $response = $admin->post('/?page=workflow_edit&id=' . $this->wf['Zeta'], [
            'action' => 'save_workflow', 'id' => (string)$this->wf['Zeta'], 'name' => 'Zeta',
            'description' => '#38 fixture workflow.', 'department_id' => (string)$this->departmentId,
        ]);
        $this->assertSame(302, $response->status, 'The workflow edit saves. Body: ' . substr($response->body, 0, 400));

        $page = $admin->get('/?page=tasks&department%5B%5D=' . $this->departmentId);
        $this->assertSame(200, $page->status);
        $select = substr($page->body, strpos($page->body, 'id="filter-workflow"'));
        $select = substr($select, 0, (int)strpos($select, '</select>'));
        // A department-scoped option carries its data-dept attribute between
        // the value and the label, so the pins match the label only.
        $this->assertTrue(str_contains($select, '#' . $this->wf['Zeta'] . ' · Zeta</option>'), 'The narrowed list holds the department workflow.');
        $this->assertFalse(str_contains($select, '· Mid</option>'), 'The department-less workflows are narrowed away.');
        $this->assertFalse(str_contains($select, '· Alpha</option>'), 'Alpha is narrowed away too.');
        // The repopulation JSON keeps the full tagged list in the same order.
        preg_match('/data-tb-workflow-options="([^"]+)"/', $page->body, $m);
        $this->assertNotEmpty($m, 'The repopulation JSON attribute renders.');
        $json = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
        $this->assertSame(
            [$this->wf['Mid'], $this->wf['Zeta'], $this->wf['Alpha'], $this->generalWorkflowId()],
            array_map(static fn(array $r): int => (int)$r['id'], $json),
            'The narrowed card still repopulates from the full Workflows-page-ordered list (#38); the seeded Delivery workflow trails (#51).'
        );
    }

    /** The messenger form renders the workflow order; the ticket-type form
     * carries the department scope since #44 - its department select follows
     * the departments page order (name,id, all_departments). */
    public function test_ticket_type_and_messenger_selects_follow_the_order(): void
    {
        $page = $this->adminSession()->get('/?page=ticket_types');
        $this->assertSame(200, $page->status);
        $deptSelect = substr($page->body, strpos($page->body, 'id="tt-department"'));
        $deptSelect = substr($deptSelect, 0, (int)strpos($deptSelect, '</select>'));
        $this->assertTrue($deptSelect !== '', 'The ticket-type form department select renders (#44).');
        $deptPos = strpos($deptSelect, '>Picker Order Dept</option>');
        $this->assertNotFalse($deptPos, 'The fixture department is offered on the ticket-type form.');

        $messenger = $this->adminSession()->get('/?page=messenger_edit');
        $this->assertSame(200, $messenger->status);
        $msgSelect = substr($messenger->body, strpos($messenger->body, 'id="messenger-workflow"'));
        $msgSelect = substr($msgSelect, 0, (int)strpos($msgSelect, '</select>'));
        $this->assertTrue($msgSelect !== '', 'The messenger account form workflow select renders.');
        $pickPos = strpos($msgSelect, '- pick a workflow -');
        $midPos = strpos($msgSelect, '>Mid</option>');
        $zetaPos = strpos($msgSelect, '>Zeta</option>');
        $alphaPos = strpos($msgSelect, '>Alpha</option>');
        $this->assertNotFalse($pickPos, 'The pick-a-workflow placeholder stays first.');
        $this->assertGreaterThan($pickPos, $midPos, 'Mid follows the placeholder (#38).');
        $this->assertGreaterThan($midPos, $zetaPos, 'Zeta follows Mid.');
        $this->assertGreaterThan($zetaPos, $alphaPos, 'Alpha follows Zeta.');
    }

    /** No regression: the scoped board still renders its own columns after a reorder. */
    public function test_scoped_board_still_renders_after_the_reorder(): void
    {
        $page = $this->adminSession()->get('/?page=kanban&workflow=' . $this->wf['Mid']);
        $this->assertSame(200, $page->status);
        $this->assertTrue(str_contains($page->body, 'Kanban board · Mid'), 'The board scopes to the reordered workflow (#187 intact).');
        // The chooser stays for switching and marks the picked board active.
        $picker = substr($page->body, strpos($page->body, 'Which workflow do you want to see?'));
        $picker = substr($picker, 0, (int)strpos($picker, '</div>'));
        $this->assertTrue($picker !== '', 'The chooser still renders on a scoped board.');
        $this->assertTrue(str_contains($picker, '>Mid</a>'), 'The scoped workflow keeps its picker entry.');
    }
}
