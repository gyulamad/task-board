<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #294: (A) a failed save must not clear the form - the reported
 * departments/workflows/status creates threw the friendly error on a
 * re-render and every typed field was gone; the dispatcher now stashes the
 * failed POST ($GLOBALS['TB_FAILED_POST']) and every create/edit form reads
 * its values back through tb_form_kept() / tb_form_kept_checked() /
 * tb_form_kept_list() (row-scoped where a page carries many same-named rows).
 * (B) the status-name duplicate rule is PER WORKFLOW (#269, as corrected):
 * two workflows may both hold "In Progress", one workflow may not - the old
 * global rule (backed by the statuses.name UNIQUE index, which schema.sql and
 * the self-heal now drop) refused a second workflow's name outright.
 */
final class KeepFormValuesTest extends E2eTestCase
{
    /** Creates a workflow through the real form, returns its id. */
    private function createWorkflow(AppSession $admin, string $name): int
    {
        $admin->http->get('/?page=workflow_new');
        // #51: the department is required - the fixture files every workflow
        // under the one fixture department.
        $admin->http->get('/?page=department_new');
        $admin->post('/?page=department_new', ['action' => 'save_department', 'id' => '0', 'name' => 'Fixture dept', 'description' => '']);
        $deptId = (int)TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'")->fetchColumn();
        $resp = $admin->post('/?page=workflow_new', ['action' => 'save_workflow', 'id' => '0', 'name' => $name, 'description' => '', 'department_id' => (string)$deptId]);
        preg_match('/id=(\d+)/', (string)$resp->header('location'), $m);
        if (!isset($m[1])) throw new \RuntimeException('Workflow create did not redirect: ' . substr($resp->body, 0, 300));
        return (int)$m[1];
    }

    public function test_a_failed_department_save_keeps_the_typed_name_and_description(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=department_edit', ['action' => 'save_department', 'id' => '0', 'name' => 'Dup Dept', 'description' => 'First text.']);
        $dup = $admin->post('/?page=department_edit', ['action' => 'save_department', 'id' => '0', 'name' => 'Dup Dept', 'description' => 'Second attempt text.']);
        $this->assertSame(200, $dup->status);
        $this->assertTrue($dup->contains('A department with this name already exists.'), 'The friendly duplicate error shows.');
        $this->assertTrue($dup->contains('id="department-name" maxlength="120" value="Dup Dept"'), 'The name field carries the typed value.');
        $this->assertTrue($dup->contains('Second attempt text.</textarea>'), 'The description field carries the typed text - the exact report.');
    }

    public function test_a_failed_workflow_save_keeps_the_typed_fields(): void
    {
        $admin = $this->adminSession();
        $this->createWorkflow($admin, 'Existing flow');
        $deptId = (int)TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'")->fetchColumn();
        $dup = $admin->post('/?page=workflow_new', ['action' => 'save_workflow', 'id' => '0', 'name' => 'Existing flow', 'description' => 'Typed workflow description.', 'department_id' => (string)$deptId]);
        $this->assertTrue($dup->contains('A workflow with this name already exists in this department.'), 'The duplicate error shows (it names the department, #269).');
        $this->assertTrue($dup->contains('Typed workflow description.</textarea>'), 'The description survives the failed save (#294).');
        $this->assertTrue($dup->contains('id="workflow-name" maxlength="120" value="Existing flow"'), 'The typed name survives too.');
    }

    public function test_a_failed_status_create_keeps_the_typed_fields_on_both_create_surfaces(): void
    {
        $admin = $this->adminSession();
        $wfId = $this->createWorkflow($admin, 'Keep flow');
        $admin->post('/?page=workflow_edit&id=' . $wfId, ['action' => 'create_workflow_status', 'id' => (string)$wfId, 'name' => 'Review', 'is_done' => '1']);
        $again = $admin->post('/?page=workflow_edit&id=' . $wfId, ['action' => 'create_workflow_status', 'id' => (string)$wfId, 'name' => 'Review', 'is_done' => '1']);
        $this->assertTrue($again->contains('A status with this name already exists in this workflow.'), 'The per-workflow duplicate rule names the scope.');
        $this->assertTrue($again->contains('placeholder="New status label" required value="Review"'), 'The typed name survives (#294).');
        $this->assertTrue($again->contains('id="wf-new-status-done" checked'), 'The ticked checkbox survives the failed save.');
        $dup = $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => 'Review', 'instructions' => 'Typed instructions text.', 'parent_workflow_id' => (string)$wfId]);
        $this->assertTrue($dup->contains('A status with this name already exists in this workflow.'), 'The scoped duplicate is refused on the statuses page too.');
        $this->assertTrue($dup->contains('value="Review"'), 'The typed name renders back.');
        $this->assertTrue($dup->contains('Typed instructions text.</textarea>'), 'The instructions survive.');
        $this->assertTrue($dup->contains('value="' . $wfId . '" selected'), 'The chosen parent workflow survives.');
    }

    public function test_a_failed_status_row_save_keeps_only_the_failed_rows_values(): void
    {
        $admin = $this->adminSession();
        $statusesPage = $admin->get('/?page=statuses');
        preg_match_all('/data-tb-status-row data-status-id="(\d+)"/', $statusesPage->body, $m);
        $rowA = (int)$m[1][0];
        $rowB = (int)$m[1][1];
        $nameB = (string)TestServer::pdo()->query("SELECT name FROM statuses WHERE id=$rowB")->fetchColumn();
        $failed = $admin->post('/?page=statuses', ['action' => 'edit_status', 'id' => (string)$rowA, 'name' => $nameB, 'sort_order' => '42']);
        // #52: the seed's statuses all belong to the seeded workflow, so the
        // rename hits the per-workflow rule's scoped message (the global
        // wording is the parentless bucket's).
        $this->assertTrue($failed->contains('A status with this name already exists in this workflow.'), 'The duplicate rename is refused (the scoped rule names its workflow).');
        $this->assertTrue($failed->contains('id="status-name-' . $rowA . '" value="' . $nameB . '"'), 'The FAILED row carries the typed name (#294).');
        $this->assertTrue($failed->contains('id="status-sort-' . $rowA . '" value="42"'), 'The failed row\'s sort order survives.');
        $this->assertTrue($failed->contains('id="status-name-' . $rowB . '" value="' . $nameB . '"'), 'The sibling row keeps its own name - no bleed across rows.');
    }

    public function test_the_task_create_form_keeps_every_field_on_a_failed_save(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=admin', ['action' => 'add_user', 'username' => 'keeper', 'display_name' => 'Keeper User', 'password' => 'KeeperPass12345', 'role' => 'user']);
        $workerId = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='keeper'")->fetchColumn();
        $failed = $admin->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => str_repeat('t', 201),
            'description' => 'The task description that must survive.', 'status_id' => '1',
            'complexity' => '7', 'priority' => '9', 'deadline' => '2027-01-31',
            'assignees' => [(string)$workerId],
        ]);
        $this->assertSame(200, $failed->status);
        $this->assertTrue($failed->contains('Task title must be 200 characters or fewer.'), 'The validation error shows. DBG-ERR: ' . (preg_match('/role="alert">([^<]*)/', $failed->body, $d1) ? $d1[1] : 'none'));
        $this->assertTrue($failed->contains('The task description that must survive.</textarea>'), 'The description survives (#294). DBG: ' . substr($failed->body, (int)strpos($failed->body, 'name="description"'), 260));
        $this->assertTrue($failed->contains('id="task-complexity" min="1" max="1000" step="1" value="7"'), 'The complexity survives.');
        $this->assertTrue($failed->contains('id="task-priority" min="1" max="1000" step="1" value="9"'), 'The priority survives.');
        $this->assertTrue($failed->contains('id="task-deadline" value="2027-01-31"'), 'The deadline survives.');
        $this->assertTrue($failed->contains('id="assignee-' . $workerId . '" checked'), 'The ticked assignee survives.');
    }

    public function test_the_project_template_document_and_user_forms_keep_their_fields(): void
    {
        $admin = $this->adminSession();
        $proj = $admin->post('/?page=project_new', ['action' => 'save_project', 'id' => '0', 'name' => '', 'description' => 'Project description text.', 'status_id' => '1']);
        $this->assertTrue($proj->contains('Project name is required.'), 'The project validation fires.');
        $this->assertTrue($proj->contains('Project description text.</textarea>'), 'The project description survives.');
        $tpl = $admin->post('/?page=template_new', ['action' => 'save_template', 'id' => '0', 'type' => 'task', 'name' => '', 'description' => 'Template description text.']);
        $this->assertTrue($tpl->contains('Template description text.</textarea>'), 'The template description survives its failed save.');
        $doc = $admin->post('/?page=document_new', ['action' => 'doc_save', 'id' => '0', 'title' => '', 'content' => 'Know-how content text.']);
        $this->assertTrue($doc->contains('Know-how content text.</textarea>'), 'The know-how content survives its failed save.');
        $admin->post('/?page=users', ['action' => 'add_user', 'username' => 'taken', 'display_name' => 'First Take', 'password' => 'WhateverPass123', 'role' => 'user']);
        // The create-user form lives on the users page and posts there - a failed
        // create re-renders THAT page (the Administration landing has no form).
        $dupUser = $admin->post('/?page=users', ['action' => 'add_user', 'username' => 'taken', 'display_name' => 'Taken Name', 'password' => 'WhateverPass123', 'role' => 'admin']);
        $this->assertSame(200, $dupUser->status, 'A refused add_user answers in place.');
        $this->assertTrue($dupUser->contains('This username is already taken.'), 'The duplicate username is refused with the friendly field error (#294) - not the raw UNIQUE SQLSTATE.');
        $this->assertTrue($dupUser->contains('value="taken"'), 'The username survives.');
        $this->assertTrue($dupUser->contains('value="Taken Name"'), 'The display name survives.');
        $this->assertStringNotContainsString('WhateverPass123', $dupUser->body, 'The password never echoes back into the form.');
    }

    public function test_status_names_are_unique_per_workflow_not_globally(): void
    {
        $admin = $this->adminSession();
        $wfA = $this->createWorkflow($admin, 'Scope flow A');
        $wfB = $this->createWorkflow($admin, 'Scope flow B');
        $admin->post('/?page=workflow_edit&id=' . $wfA, ['action' => 'create_workflow_status', 'id' => (string)$wfA, 'name' => 'In Review']);
        // The SAME name in ANOTHER workflow is legal now - the exact report.
        $crossWf = $admin->post('/?page=workflow_edit&id=' . $wfB, ['action' => 'create_workflow_status', 'id' => (string)$wfB, 'name' => 'In Review']);
        $this->assertSame(302, $crossWf->status, 'The second workflow\'s "In Review" is created - the per-workflow rule (#269 corrected).');
        $this->assertSame('2', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM statuses WHERE name='In Review'")->fetchColumn(), 'Both workflows hold their own row.');
        // A clean rename succeeds; a rename onto the own workflow's taken name is refused.
        $reviewA = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='In Review' AND EXISTS(SELECT 1 FROM workflow_statuses ws WHERE ws.status_id=statuses.id AND ws.workflow_id=$wfA)")->fetchColumn();
        $rename = $admin->post('/?page=statuses', ['action' => 'edit_status', 'id' => (string)$reviewA, 'name' => 'Zebra Unique', 'sort_order' => '2']);
        $this->assertSame(302, $rename->status, 'A clean rename redirects.');
        $renamedPage = $admin->get('/?page=statuses');
        $this->assertTrue($renamedPage->contains('Status updated.'), 'A clean rename succeeds.');
        $this->assertSame('Zebra Unique', (string)TestServer::pdo()->query("SELECT name FROM statuses WHERE id=$reviewA")->fetchColumn(), 'The renamed row is stored.');
        // The rename side of the SAME rule: renaming reviewA back to 'In Review'
        // stays legal even though wfB holds that name - refusing it here would
        // re-introduce the global rule the corrected #269 replaces (the exact
        // "other status in an other workflow" case the report pins).
        $back = $admin->post('/?page=statuses', ['action' => 'edit_status', 'id' => (string)$reviewA, 'name' => 'In Review', 'sort_order' => '2']);
        $this->assertSame(302, $back->status, 'The rename onto a name held by ANOTHER workflow succeeds - the per-workflow rule (#269 corrected).');
        $this->assertSame('In Review', (string)TestServer::pdo()->query("SELECT name FROM statuses WHERE id=$reviewA")->fetchColumn(), 'The rename is stored.');
        // The own-workflow duplicate rename is the one that is refused.
        $admin->post('/?page=workflow_edit&id=' . $wfA, ['action' => 'create_workflow_status', 'id' => (string)$wfA, 'name' => 'Delta Own']);
        $own = $admin->post('/?page=statuses', ['action' => 'edit_status', 'id' => (string)$reviewA, 'name' => 'Delta Own', 'sort_order' => '2']);
        $this->assertSame(200, $own->status, 'A refused rename answers in place.');
        $this->assertTrue($own->contains('A status with this name already exists in this workflow.'), 'The own workflow\'s duplicate rename is refused.');
        // #52: the seeded TODO belongs to the seeded Delivery workflow, so a
        // name the seeded rows hold is no conflict for another workflow's own
        // fresh row; the parentless save itself is refused outright (the
        // required-parent message below).
        $parentless = $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => 'TODO']);
        $this->assertTrue($parentless->contains('Choose a workflow.'), 'The parentless save is refused with the required-parent message.');
        $cross = $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => 'TODO', 'parent_workflow_id' => (string)$wfB]);
        $this->assertSame(302, $cross->status, 'A TODO for another workflow saves - the seeded row is no conflict.');
        $this->assertSame('2', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM statuses WHERE name='TODO'")->fetchColumn(), 'Both the seeded TODO and the fresh row exist.');
    }
}
