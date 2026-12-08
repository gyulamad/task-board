<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\TestServer;

/**
 * Task #128: the edit route ignored the task= deep-link shape - every
 * ?page=edit&task=N URL silently rendered a blank Create-task form (the #80
 * silent-failure class): the task= param was never read, $id fell to 0 and the
 * route fell through to the create form, so saving such a page silently created
 * a NEW task instead of editing the requested one. The edit route now resolves
 * the id from either param - the task= shape redirects to the canonical
 * ?page=edit&id=N (the #40 grammar the task list already uses) - and a mistyped
 * edit URL (unknown id, no id at all, junk id) answers a clear not-found error.
 * The create route is untouched.
 */
final class EditRouteTaskParamTest extends E2eTestCase
{
    public function test_task_param_redirects_to_the_canonical_edit_url_with_the_form_prefilled(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Edit me through the task param');

        $deep = $admin->get('/?page=edit&task=' . $taskId);
        $this->assertSame(302, $deep->status, 'The task= shape redirects to the canonical edit URL.');
        $this->assertSame('?page=edit&id=' . $taskId, (string)$deep->header('location'));

        $canonical = $admin->get('/?page=edit&id=' . $taskId);
        $this->assertSame(200, $canonical->status);
        $this->assertTrue($canonical->contains('Edit task'), 'The canonical URL renders the edit page.');
        $this->assertTrue($canonical->contains('value="Edit me through the task param"'), 'The form is prefilled from the requested task.');
        $this->assertTrue($canonical->contains('name="id" value="' . $taskId . '"'), 'The form saves back to the requested task, not a new one.');
        $this->assertFalse($canonical->contains('name="id" value="0"'), 'No create-form id survives on the edit route.');
    }

    public function test_a_mistyped_edit_url_answers_not_found_and_never_the_create_form(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Existing task for the 404 walk');

        foreach (['/?page=edit&task=999999', '/?page=edit&id=999999', '/?page=edit&task=abc', '/?page=edit'] as $bad) {
            $resp = $admin->get($bad);
            $this->assertSame(404, $resp->status, $bad . ' must answer a clear not-found error.');
            $this->assertTrue($resp->contains('Task not found'), $bad . ' must name the problem.');
            $this->assertFalse($resp->contains('name="action" value="save_task"'), $bad . ' must never render the task form.');
            $this->assertFalse($resp->contains('Create task'), $bad . ' must never render the create form.');
        }
    }

    public function test_submitting_the_form_reached_through_the_task_param_edits_the_task_and_creates_no_duplicate(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Original title #128');

        // The form a visitor reaches through ?page=edit&task=N posts id=N - the
        // save is an edit, never a silent create.
        $saved = $admin->post('/?page=edit&task=' . $taskId, [
            'action' => 'save_task', 'id' => (string)$taskId, 'title' => 'Edited title #128',
            'description' => 'Created by the test suite',
            'workflow_id' => (string)$this->generalWfId(),
            'status_id' => (string)TestServer::pdo()->query('SELECT ws.status_id FROM workflow_statuses ws JOIN workflows w ON w.id = ws.workflow_id ORDER BY w.id, ws.sort_order, ws.status_id LIMIT 1')->fetchColumn(),
            'project_id' => (string)TestServer::pdo()->query('SELECT id FROM projects ORDER BY id LIMIT 1')->fetchColumn(),
            'parent_id' => '', 'assignees' => [],
        ]);
        $this->assertSame(302, $saved->status, 'The save lands as an edit.');
        $this->assertTrue((bool)preg_match('/page=task&id=' . $taskId . '$/', (string)$saved->header('location')), 'The save redirects to the SAME task id.');

        $rows = TestServer::pdo()->query('SELECT id, title FROM tasks ORDER BY id')->fetchAll();
        $this->assertCount(1, $rows, 'No duplicate task was created by the task=-shaped edit.');
        $this->assertSame($taskId, (int)$rows[0]['id']);
        $this->assertSame('Edited title #128', $rows[0]['title']);
    }

    public function test_the_create_route_keeps_its_own_params_untouched(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Unrelated task #128');

        // ?page=new never reads task= (and keeps the clone= / autofill params it
        // already owns): a stray task= on a create URL must not turn it into an
        // edit of that task.
        $fresh = $admin->get('/?page=new&task=' . $taskId);
        $this->assertSame(200, $fresh->status);
        $this->assertTrue($fresh->contains('Create task'), 'The create route still renders the create form.');
        $this->assertTrue($fresh->contains('name="id" value="0"'), 'The create form still creates.');
        $this->assertFalse($fresh->contains('value="Unrelated task #128"'), 'A stray task= prefills nothing on the create route.');

        $count = (int)TestServer::pdo()->query('SELECT COUNT(*) FROM tasks')->fetchColumn();
        $this->assertSame(1, $count, 'Nothing was created or changed by the probe.');
    }
}
