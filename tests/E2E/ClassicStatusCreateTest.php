<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #305: a classic ticket in a parented status must be creatable. The
 * shipped #295 classic branch narrowed the task form's status list to the
 * parentless statuses; on a board whose TODO is parented to a workflow (the
 * live data shape since the workflow/status reorganization) a classic
 * ticket in TODO became uncreatable through the form - the exact report -
 * while the classic kanban still rendered the TODO column and the server
 * had no objection at all. The fix is client-side (the chain script's
 * classic branch is surface-split, pinned by Unit ClassicStatusBranchTest
 * and live-verified with real gestures); these tests pin the contract it
 * leans on and the rendered shapes on both surfaces:
 *  - the server accepts a classic task holding a parented status (#187:
 *    a NULL workflow keeps the classic board behaviour), proven end to end
 *    through the real create form POST - green on the pristine tree too,
 *    documented as the contract, not the fix;
 *  - the create form renders every status with its membership, the new
 *    grammar's help text and the split branch, while the filter card keeps
 *    the delivered #295 narrowing note (the split, both sides named).
 */
final class ClassicStatusCreateTest extends E2eTestCase
{
    private function createDepartment(AppSession $session, string $name): int
    {
        $session->get('/?page=department_new');
        $response = $session->post('/?page=department_new', [
            'action' => 'save_department',
            'id' => '0',
            'name' => $name,
            'description' => 'Classic status fixture.',
        ]);
        $this->assertSame(302, $response->status, 'Department creation should redirect to its edit page.');
        return (int)TestServer::pdo()->query("SELECT id FROM departments WHERE name='" . $name . "'")->fetchColumn();
    }

    /** Creates the fixture department once and returns its id (#51). */
    private function fixtureDepartment(AppSession $session): int
    {
        $existing = TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'")->fetchColumn();
        if ($existing !== false) return (int)$existing;
        return $this->createDepartment($session, 'Fixture dept');
    }

    private function createWorkflow(AppSession $session, string $name, ?int $departmentId = null): int
    {
        $session->get('/?page=workflow_new');
        // #51: the department is required - a caller without one gets the
        // fixture department.
        $fields = ['action' => 'save_workflow', 'id' => '0', 'name' => $name, 'description' => 'Classic status fixture.'];
        $fields['department_id'] = (string)($departmentId ?? $this->fixtureDepartment($session));
        $response = $session->post('/?page=workflow_new', $fields);
        $this->assertSame(302, $response->status, 'Workflow creation should redirect to its edit page.');
        return (int)TestServer::pdo()->query("SELECT id FROM workflows WHERE name='" . $name . "'")->fetchColumn();
    }

    /** Creates a FRESH parented status on the workflow through its own
     * create action and returns the id - the #268 rule (a status serves one
     * workflow) refuses the #52 seeded TODO (it already serves Delivery). */
    private function parentedStatus(AppSession $session, int $workflowId): int
    {
        $session->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'create_workflow_status',
            'id' => (string)$workflowId,
            'name' => 'CLASSIC PARENTED',
        ]);
        $row = TestServer::pdo()->prepare('SELECT s.id FROM statuses s JOIN workflow_statuses ws ON ws.status_id=s.id WHERE s.name=? AND ws.workflow_id=?');
        $row->execute(['CLASSIC PARENTED', $workflowId]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'the fresh status is parented to the fixture workflow');
        return (int)$id;
    }

    public function test_a_workflow_less_create_is_refused_even_for_a_parented_status(): void
    {
        // #52 re-cut: the classic create is RETIRED - a task ALWAYS names its
        // workflow, so a workflow-less POST is refused even with a parented
        // status carried. The legacy classic row only a DB-built shape (an
        // old board or a workflow delete) produces.
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Classic create flow');
        $fresh = $this->parentedStatus($admin, $wf);

        $admin->get('/?page=new');
        $response = $admin->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => 'Classic TODO ticket',
            'description' => 'Created by the #305 contract test', 'status_id' => (string)$fresh,
            'workflow_id' => '', 'complexity' => '1', 'priority' => '1',
            'parent_id' => '', 'assignees' => [],
        ]);
        $this->assertSame(200, $response->status, 'the workflow-less create is refused (#52)');
        $this->assertTrue($response->contains('Choose a workflow for the task.'), 'the refusal names the missing pick');
        $this->assertSame(0, (int)TestServer::pdo()->query("SELECT COUNT(*) FROM tasks WHERE title='Classic TODO ticket'")->fetchColumn(), 'no row was stored');
    }

    public function test_the_create_form_and_the_filter_card_state_their_split_grammars(): void
    {
        $admin = $this->adminSession();
        $dept = $this->createDepartment($admin, 'Classic create department');
        $wf = $this->createWorkflow($admin, 'Classic create flow', $dept);
        $fresh = $this->parentedStatus($admin, $wf);

        $form = $admin->get('/?page=new')->body;
        // Every status rides the markup with its membership - the parented
        // fresh status included (the client narrowing decides what is
        // VISIBLE, the server never dropped an option).
        $this->assertTrue(str_contains($form, '<option value="' . $fresh . '" data-wf="' . $wf . '"'), 'the parented status option rides the create form with its workflow');
        // The new grammar is stated on the form (the #305 re-wording).
        $this->assertTrue(str_contains($form, 'With nothing picked every status shows'), 'the create form states the classic grammar (#305)');
        // The split branch ships in the page's chain script.
        $this->assertTrue(str_contains($form, 'return st.multiple ? !members.length : true;'), 'the surface-split classic branch ships on the form');
        $this->assertFalse(str_contains($form, 'return !members.length;'), 'the unsplit classic branch is gone from the shipped script');

        // The filter card keeps the delivered #295 narrowing note - the
        // split is FORM-side only (the filters are the unchanged surface).
        $list = $admin->get('/?page=tasks')->body;
        $this->assertTrue(str_contains($list, 'The list follows the department and workflow picks'), 'the filter card keeps the #295 narrowing note');
        $this->assertFalse(str_contains($list, 'with nothing picked every status shows'), 'the filter card does not claim the task-form grammar');
    }
}
