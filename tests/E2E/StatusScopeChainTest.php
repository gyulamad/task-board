<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/** Task #295: status selects with workflows.
 *
 * Every workflow-status select follows the department -> workflow -> status
 * hierarchy instead of listing every status of every workflow of every
 * department (unreadable once two workflows carry same-named statuses). The
 * markup carries the membership (status options: data-wf / data-dept,
 * workflow options: data-dept) and ONE shared script narrows the visible
 * options: a department shows its workflows' statuses, a workflow shows
 * exactly its own, and with nothing picked only the PARENTLESS statuses
 * show - the classic board back-compat branch, deprecated for the mandatory
 * parents hierarchy. The server never changed: the #187/#268 save guards
 * remain the enforcement, so without JS today's full lists still render and
 * every save still validates.
 */
final class StatusScopeChainTest extends E2eTestCase
{
    private function createDepartment(AppSession $session, string $name): int
    {
        $session->get('/?page=department_new');
        $response = $session->post('/?page=department_new', [
            'action' => 'save_department',
            'id' => '0',
            'name' => $name,
            'description' => 'Scope chain fixture.',
        ]);
        $this->assertSame(302, $response->status, 'Department creation should redirect to its edit page.');
        return (int)TestServer::pdo()->query("SELECT id FROM departments WHERE name='" . $name . "'")->fetchColumn();
    }

    private function createWorkflow(AppSession $session, string $name, ?int $departmentId = null): int
    {
        $session->get('/?page=workflow_new');
        $fields = ['action' => 'save_workflow', 'id' => '0', 'name' => $name, 'description' => 'Scope chain fixture.'];
        if ($departmentId !== null) $fields['department_id'] = (string)$departmentId;
        $response = $session->post('/?page=workflow_new', $fields);
        $this->assertSame(302, $response->status, 'Workflow creation should redirect to its edit page.');
        return (int)TestServer::pdo()->query("SELECT id FROM workflows WHERE name='" . $name . "'")->fetchColumn();
    }

    private function addStatus(AppSession $session, int $workflowId, int $statusId): void
    {
        $session->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'add_workflow_status',
            'id' => (string)$workflowId,
            'status_id' => (string)$statusId,
        ]);
    }

    private function createScopedTask(AppSession $session, string $title, int $workflowId, int $statusId): int
    {
        $session->get('/?page=new');
        $response = $session->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => $title,
            'description' => 'Created by the test suite', 'status_id' => (string)$statusId,
            'workflow_id' => (string)$workflowId, 'complexity' => '1', 'priority' => '1',
            'parent_id' => '', 'assignees' => [],
        ]);
        $this->assertSame(302, $response->status, 'The scoped task saves through the real form.');
        return (int)TestServer::pdo()->query("SELECT id FROM tasks WHERE title='" . $title . "'")->fetchColumn();
    }

    public function test_the_task_form_renders_the_chained_scope_trio(): void
    {
        $admin = $this->adminSession();
        $dept = $this->createDepartment($admin, 'Scope department');
        $wf = $this->createWorkflow($admin, 'Scope flow', $dept);
        $this->addStatus($admin, $wf, 1); // TODO (parentless seed status joins the workflow)
        $taskId = $this->createScopedTask($admin, 'Scope task', $wf, 1);

        $edit = $admin->get('/?page=edit&id=' . $taskId)->body;
        // The three scoped selects of the trio, on one form.
        $this->assertTrue(str_contains($edit, 'id="task-department-scope" data-tb-scope="department"'), 'the department scope helper select is on the form');
        $this->assertTrue(str_contains($edit, 'data-tb-workflow-select data-tb-scope="workflow"'), 'the workflow select is a scope pick');
        $this->assertTrue(str_contains($edit, 'data-tb-status-for-workflow data-tb-scope="status"'), 'the status select is the scope target');
        // The membership rides the options: the workflow carries its
        // department, the statuses keep their exact #187 data-wf shape.
        $this->assertTrue(str_contains($edit, 'data-dept="' . $dept . '"'), 'the workflow options carry their department');
        $this->assertTrue(str_contains($edit, 'data-wf="' . $wf . '"'), 'the member statuses carry their workflow');
        $this->assertTrue(str_contains($edit, 'value="3" data-wf=""'), 'a parentless status carries no membership (the #187 markup unchanged)');
        // The edit form opens scoped to the task's own department.
        $this->assertTrue(preg_match('/<option value="' . $dept . '" selected>/', $edit) === 1, 'the task\'s own department preselects the scope helper on edit');
        // The shared chain script rides the form.
        $this->assertTrue(str_contains($edit, 'window.TBScopeChain'), 'the shared scope-chain script is on the form');
        $this->assertFalse(str_contains($edit, '.focus('), 'the chain script never moves the focus (the #237 contract)');
        $this->assertFalse(str_contains($edit, 'showPicker'), 'the chain script opens no native popup either');
    }

    /** The markup of the quick-change status select alone - bounded so the
     * assertions can never read the assignee picker's user-id options. */
    private function quickStatusSelect(string $page): string
    {
        $start = strpos($page, 'id="tb-quick-status"');
        $end = $start !== false ? strpos($page, '</select>', $start) : false;
        $this->assertNotFalse($start, 'the quick change status picker renders');
        $this->assertNotFalse($end, 'the quick change status select closes');
        return substr($page, $start, $end - $start);
    }

    public function test_the_quick_change_offers_only_the_task_own_scope(): void
    {
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Quick scope flow');
        $this->addStatus($admin, $wf, 1); // TODO
        $this->addStatus($admin, $wf, 2); // IN PROGRESS
        $scoped = $this->createScopedTask($admin, 'Scoped quick task', $wf, 1);

        $quick = $this->quickStatusSelect($admin->taskPage($scoped)->body);
        // The workflow task sees exactly its workflow's statuses - the
        // parentless DONE status is NOT offered (the report's confusion, gone).
        $this->assertTrue(str_contains($quick, '<option value="1" selected>'), 'the saved status is selected');
        $this->assertTrue(str_contains($quick, '<option value="2" >'), 'the second workflow status is offered');
        $this->assertFalse(str_contains($quick, '<option value="3" >'), 'the parentless DONE status is not offered on a workflow task');
        $this->assertFalse(str_contains($quick, '<option value="4" >'), 'no status outside the workflow is offered either');

        // A classic task without a workflow keeps the parentless statuses.
        $classic = $admin->createTask('Classic quick task');
        $classicQuick = $this->quickStatusSelect($admin->taskPage($classic)->body);
        $this->assertTrue(str_contains($classicQuick, '<option value="3" >'), 'the parentless DONE status shows on a classic task');
        $this->assertFalse(str_contains($classicQuick, '<option value="1" >'), 'the workflow statuses are not offered on a classic task');
        $this->assertFalse(str_contains($classicQuick, '<option value="2" >'), 'the second workflow status is not offered either');

        // A legacy classic task holding a PARENTED status keeps its saved
        // pick offered - a bare save can never silently move the status.
        $legacy = $this->createScopedTask($admin, 'Legacy classic task', $wf, 1);
        TestServer::pdo()->exec('UPDATE tasks SET workflow_id=NULL WHERE id=' . $legacy);
        $legacyQuick = $this->quickStatusSelect($admin->taskPage($legacy)->body);
        $this->assertTrue(str_contains($legacyQuick, '<option value="1" selected>'), 'the legacy task\'s saved parented status stays selected');
        $this->assertTrue(str_contains($legacyQuick, '<option value="3" >'), 'the parentless statuses show for the legacy task');
    }

    public function test_the_filter_cards_carry_the_chained_scope(): void
    {
        $admin = $this->adminSession();
        $dept = $this->createDepartment($admin, 'Filter scope department');
        $wf = $this->createWorkflow($admin, 'Filter scope flow', $dept);
        $this->addStatus($admin, $wf, 1);
        $admin->createTask('Filter scope task');

        // The task list card: the three pickers are scoped and the options
        // carry their membership, so the shared script can chain them.
        $list = $admin->get('/?page=tasks')->body;
        $this->assertTrue(str_contains($list, 'id="filter-department" name="department[]" multiple size="4" data-tb-scope="department"'), 'the department filter is a scope pick');
        // Re-cut under #270 round 2: the card's workflow picker is the single
        // scalar select now - the #295 scope contract rides on it unchanged
        // (the scope attribute stays on the select, its options carry data-dept).
        $this->assertTrue((bool)preg_match('/id="filter-workflow"[^>]*data-tb-scope="workflow"/', $list), 'the workflow filter is a scope pick');
        $this->assertTrue(str_contains($list, 'id="filter-status" name="status[]" multiple size="4" data-tb-scope="status"'), 'the status filter is the scope target');
        $this->assertTrue(str_contains($list, '<option value="' . $wf . '" data-dept="' . $dept . '"'), 'the workflow filter options carry their department');
        $this->assertTrue(str_contains($list, '<option value="1" data-wf="' . $wf . '" data-dept="' . $dept . '"'), 'the workflow status option carries workflow and department');
        $this->assertTrue(str_contains($list, '<option value="3" >'), 'a parentless status option carries no scope attributes');
        $this->assertTrue(str_contains($list, 'window.TBScopeChain'), 'the shared chain script rides the card');
        $this->assertTrue(str_contains($list, 'The list follows the department and workflow picks'), 'the card explains the narrowing');

        // The kanban card renders without the workflow picker (the board
        // picker above the card owns that key), but the status options still
        // carry their membership so the department pick can narrow them.
        $kanban = $admin->get('/?page=kanban')->body;
        $this->assertTrue(str_contains($kanban, 'data-tb-scope="status"'), 'the kanban card status picker is scoped');
        $this->assertTrue(str_contains($kanban, '<option value="1" data-wf="' . $wf . '" data-dept="' . $dept . '"'), 'the kanban status options carry their membership');
        // Re-cut under #270 round 2: the card's workflow picker is the single
        // scalar select that IS the board picker's key now (the collusion the
        // re-open names is resolved by unification) - what stays true of the
        // #295 intent is that no workflow MULTIselect renders on kanban.
        $this->assertFalse(str_contains($kanban, 'name="workflow[]"'), 'the kanban card keeps no workflow multiselect; the single select is #270 round 2\'s unified board-picker key');

        // The waterflow card carries the same chain.
        $water = $admin->get('/?page=waterflow')->body;
        $this->assertTrue(str_contains($water, 'data-tb-scope="workflow"'), 'the waterflow card chains its workflow picker');
        $this->assertTrue(str_contains($water, 'window.TBScopeChain'), 'the shared chain script rides the waterflow card');
    }

    public function test_the_shared_script_keeps_picked_values_and_the_legacy_state(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Script contract task');

        $form = $admin->get('/?page=new')->body;
        // Multi-select semantics: a picked value the narrowing would drop
        // stays enabled so it still rides the form submit - the filters can
        // never lose a saved pick to the visibility rule.
        $this->assertTrue(str_contains($form, '!ok && (!protectPicked || !o.selected)'), 'picked options are protected exactly where the submit needs them');
        // Single-select jump: the #187 contract (a picked status the narrowing
        // hides must not ride along) fires ONLY when the WORKFLOW select itself
        // changed - #295 round 2 re-cut the discriminator (was `!initial`,
        // which still fired the jump on every department pick and silently
        // reset a task's real fields - the UAT's defect 1); the initial
        // render and every department-driven pass protect the saved pick so
        // a bare save can never silently move a task.
        $this->assertTrue(str_contains($form, 'st.multiple || initial || !rescoping'), 'the initial render and department passes protect the saved pick');
        $this->assertTrue(str_contains($form, '!st.multiple && rescoping'), 'the jump fires on workflow-triggered rescopes only, never on load or a department pick');
        $this->assertTrue(str_contains($form, "if (window.TBScopeChain) return;"), 'the script is idempotent against double emission');
    }
}
