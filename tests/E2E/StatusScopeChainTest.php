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
        // #51: the department is required - a caller without one gets the fixture department.
        if ($departmentId !== null) $fields['department_id'] = (string)$departmentId;
        else {
            $this->createDepartment($session, 'Fixture dept');
            $fields['department_id'] = (string)TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'")->fetchColumn();
        }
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

    /** Creates a fresh status INSIDE the workflow through the on-the-spot
     * form (#51: a status always belongs to a workflow - the seeded rows
     * live in the #52 installer's Delivery workflow). Returns the new status id. */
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

    private function createScopedTask(AppSession $session, string $title, int $workflowId, int $statusId): int
    {
        $session->get('/?page=new');
        // #52: the form requires a project - the installer's seed project
        // rides every fixture save unless the caller needs a specific one.
        $projectId = (int)TestServer::pdo()->query('SELECT id FROM projects ORDER BY id LIMIT 1')->fetchColumn();
        $response = $session->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => $title,
            'description' => 'Created by the test suite', 'status_id' => (string)$statusId,
            'workflow_id' => (string)$workflowId, 'project_id' => (string)$projectId,
            'complexity' => '1', 'priority' => '1',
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
        $todo = $this->createStatusIn($admin, $wf, 'TODO');
        $taskId = $this->createScopedTask($admin, 'Scope task', $wf, $todo);

        $edit = $admin->get('/?page=edit&id=' . $taskId)->body;
        // The three scoped selects of the trio, on one form.
        $this->assertTrue(str_contains($edit, 'id="task-department-scope" data-tb-scope="department"'), 'the department scope helper select is on the form');
        $this->assertTrue(str_contains($edit, 'data-tb-workflow-select data-tb-scope="workflow"'), 'the workflow select is a scope pick');
        $this->assertTrue(str_contains($edit, 'data-tb-status-for-workflow data-tb-scope="status"'), 'the status select is the scope target');
        // The membership rides the options: the workflow carries its
        // department, the statuses keep their exact #187 data-wf shape.
        $this->assertTrue(str_contains($edit, 'data-dept="' . $dept . '"'), 'the workflow options carry their department');
        $this->assertTrue(str_contains($edit, 'data-wf="' . $wf . '"'), 'the member statuses carry their workflow');
        // #51: no parentless status exists any more - the seeded rows live in
        // the #52 installer's Delivery workflow, so a status OUTSIDE this
        // workflow carries THAT membership (the #187 markup unchanged).
        $seedWf = (int)TestServer::pdo()->query('SELECT ws.workflow_id FROM workflow_statuses ws WHERE ws.status_id=3')->fetchColumn();
        $this->assertTrue(str_contains($edit, 'value="3" data-wf="' . $seedWf . '"'), 'a foreign status carries its own workflow membership (the #187 markup unchanged)');
        // The edit form opens scoped to the task's own department.
        $this->assertTrue(preg_match('/<option value="' . $dept . '" selected>/', $edit) === 1, 'the task\'s own department preselects the scope helper on edit');
        // The shared chain script rides the form.
        $this->assertTrue(str_contains($edit, 'window.TBScopeChain'), 'the shared scope-chain script is on the form');
        $this->assertFalse(str_contains($edit, '.focus('), 'the chain script never moves the focus (the #237 contract)');
        $this->assertFalse(str_contains($edit, 'showPicker'), 'the chain script opens no native popup either');
    }

    /** The markup of the task view's status click-editor (#296) alone - the
     * successor of the removed quick-change status select (the #47 card
     * reduction), carrying the same #187 scoped option contract. Bounded so
     * the assertions can never read another task's editor. */
    private function taskViewStatusEditor(string $page, int $taskId): string
    {
        $start = strpos($page, 'data-tb-status-task="' . $taskId . '"');
        $this->assertNotFalse($start, 'the task view status click-editor renders');
        $optStart = strpos($page, 'data-tb-status-options', $start);
        $this->assertNotFalse($optStart, 'the editor carries its status options');
        $end = strpos($page, '</select>', $optStart);
        $this->assertNotFalse($end, 'the editor options select closes');
        return substr($page, $optStart, $end - $optStart);
    }

    public function test_the_quick_change_offers_only_the_task_own_scope(): void
    {
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Quick scope flow');
        $todo = $this->createStatusIn($admin, $wf, 'TODO');
        $inProgress = $this->createStatusIn($admin, $wf, 'IN PROGRESS');
        $scoped = $this->createScopedTask($admin, 'Scoped quick task', $wf, $todo);

        // #78 actor rule on the #47 surface: the admin (the task's creator
        // too) is the capable actor - the click-editor offers every status,
        // the foreign ones labeled with their workflow; the own-workflow
        // statuses keep their bare names. (The series step is rebased onto
        // the #47 card reduction - the contract rides the #296 click-editor.)
        $quick = $this->taskViewStatusEditor($admin->taskPage($scoped)->body, $scoped);
        $this->assertTrue(str_contains($quick, '<option value="' . $todo . '" selected>'), 'the saved status is selected');
        $this->assertTrue(str_contains($quick, '<option value="' . $inProgress . '">'), 'the second workflow status is offered');
        $seedName = (string)TestServer::pdo()->query('SELECT w.name FROM workflows w JOIN workflow_statuses ws ON ws.workflow_id=w.id WHERE ws.status_id=1')->fetchColumn();
        $this->assertTrue(str_contains($quick, '<option value="1">TODO (' . $seedName . ')</option>'), 'the foreign seed TODO is offered, labeled with its workflow (#78)');
        $this->assertTrue(str_contains($quick, '<option value="3">DONE (' . $seedName . ')</option>'), 'the foreign seed DONE is offered labeled too');
        $this->assertFalse(str_contains($quick, '(Quick scope flow)'), 'the own-workflow statuses keep their bare names');

        // A plain user (neither admin nor creator) keeps the #187 grammar:
        // exactly the own workflow's statuses, nothing foreign.
        $this->adminSession()->post('/?page=admin', [
            'action' => 'add_user', 'username' => 'quickscopeuser', 'display_name' => 'Quick Scope User',
            'password' => 'QuickScopePass12345', 'role' => 'user',
        ]);
        $plain = new AppSession('quickscopeuser', 'QuickScopePass12345');
        $plainQuick = $this->taskViewStatusEditor($plain->taskPage($scoped)->body, $scoped);
        $this->assertTrue(str_contains($plainQuick, '<option value="' . $todo . '" selected>'), 'the plain user sees the saved status selected');
        $this->assertTrue(str_contains($plainQuick, '<option value="' . $inProgress . '">'), 'the plain user sees the second workflow status');
        $this->assertFalse(str_contains($plainQuick, '<option value="1"'), 'no foreign status for the plain user (the seeded TODO)');
        $this->assertFalse(str_contains($plainQuick, '<option value="3"'), 'no foreign status for the plain user either (the seeded DONE)');

        // A classic task without a workflow offers EVERY status now (the #51
        // classic grammar - the parentless bucket the old narrowing read is
        // gone, every status is workflow-owned). #52 retired the classic
        // create, so the legacy shape is built through a scoped save whose
        // workflow row is then stripped in the catalog.
        $classicScoped = $this->createScopedTask($admin, 'Classic quick task', $wf, $todo);
        TestServer::pdo()->exec('UPDATE tasks SET workflow_id=NULL WHERE id=' . $classicScoped);
        $classic = $classicScoped;
        $classicQuick = $this->taskViewStatusEditor($admin->taskPage($classic)->body, $classic);
        $this->assertTrue(str_contains($classicQuick, '<option value="1"'), 'the classic task sees every status (the seeded TODO)');
        $this->assertTrue(str_contains($classicQuick, '<option value="2"'), 'the classic task sees every status (the seeded IN PROGRESS)');
        $this->assertTrue(str_contains($classicQuick, '<option value="3"'), 'the classic task sees every status (the seeded DONE)');
        $this->assertTrue(str_contains($classicQuick, '<option value="' . $todo . '"'), 'the classic task sees the foreign workflow status too');

        // A classic task holding a PARENTED status keeps its saved pick
        // offered - a bare save can never silently move the status.
        $legacy = $this->createScopedTask($admin, 'Legacy classic task', $wf, $todo);
        TestServer::pdo()->exec('UPDATE tasks SET workflow_id=NULL WHERE id=' . $legacy);
        $legacyQuick = $this->taskViewStatusEditor($admin->taskPage($legacy)->body, $legacy);
        $this->assertTrue(str_contains($legacyQuick, '<option value="' . $todo . '" selected>'), "the legacy task's saved parented status stays selected");
        $this->assertTrue(str_contains($legacyQuick, '<option value="3"'), 'the classic grammar offers every status for the legacy task');
    }

    public function test_the_filter_cards_carry_the_chained_scope(): void
    {
        $admin = $this->adminSession();
        $dept = $this->createDepartment($admin, 'Filter scope department');
        $wf = $this->createWorkflow($admin, 'Filter scope flow', $dept);
        $todo = $this->createStatusIn($admin, $wf, 'TODO');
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
        $this->assertTrue(str_contains($list, '<option value="' . $todo . '" data-wf="' . $wf . '" data-dept="' . $dept . '"'), 'the workflow status option carries workflow and department');
        $this->assertTrue(str_contains($list, '<option value="3" data-wf="' . (int)TestServer::pdo()->query('SELECT ws.workflow_id FROM workflow_statuses ws WHERE ws.status_id=3')->fetchColumn() . '"'), 'a foreign status option carries its own workflow membership (#51) - the parentless shape is gone');
        $this->assertTrue(str_contains($list, 'window.TBScopeChain'), 'the shared chain script rides the card');
        $this->assertTrue(str_contains($list, 'The list follows the department and workflow picks'), 'the card explains the narrowing');

        // The kanban card (#50 re-cut): the bare landing opens the DEFAULT
        // workflow's board, so the card's status options are the rendered
        // board's own statuses (the union of the groups), each carrying its
        // membership; the workflow picker on kanban IS the card's multi
        // select now - several picks submit workflow[] and render the
        // grouped board (#48's grouping direction).
        $kanban = $admin->get('/?page=kanban')->body;
        $this->assertTrue(str_contains($kanban, 'data-tb-scope="status"'), 'the kanban card status picker is scoped');
        $generalWf = (int)TestServer::pdo()->query("SELECT id FROM workflows ORDER BY id LIMIT 1")->fetchColumn();
        $this->assertTrue(str_contains($kanban, '<option value="3" data-wf="' . $generalWf . '"'), 'the default board\'s status options carry their membership');
        $this->assertTrue(str_contains($kanban, 'name="workflow[]" multiple'), 'the kanban card\'s workflow picker is the board multi select (#50)');
        $picked = $admin->get('/?page=kanban&workflow=' . $wf)->body;
        $this->assertTrue(str_contains($picked, '<option value="' . $todo . '" data-wf="' . $wf . '" data-dept="' . $dept . '"'), 'the picked board\'s status options carry their membership');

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
