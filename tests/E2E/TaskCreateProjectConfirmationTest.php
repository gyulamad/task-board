<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #47 (re-cut under #52): the create-time "no project" confirm is
 * retired - a task ALWAYS has a project, so the create form carries a
 * required select with a disabled placeholder and the server refuses a
 * forged project-less POST. The edit form keeps saving without a dialog -
 * there the stored project is visible on the form and unsetting it is a
 * deliberate change.
 */
final class TaskCreateProjectConfirmationTest extends E2eTestCase
{
    public function test_the_create_form_requires_the_project_pick(): void
    {
        // #52 re-cut: the #47 confirm is retired - a task ALWAYS has a
        // project, so the create form carries a required select with a
        // disabled placeholder instead of the client dialog.
        $admin = $this->adminSession();
        $page = $admin->get('/?page=new');
        $this->assertSame(200, $page->status);

        $this->assertFalse($page->contains('tb_confirm_no_project'), 'the #52 required pick retires the create-time confirm');
        $this->assertTrue($page->contains('<select class="form-select" name="project_id" id="task-project" required>'), 'the project select is a required pick');
        $this->assertTrue($page->contains('<option value="" disabled>Choose a project</option>'), 'the placeholder is disabled - the browser blocks an empty submit');
        $this->assertTrue($page->contains('<label class="form-label" for="task-project">Project</label>'));
    }

    public function test_the_edit_form_keeps_saving_without_a_dialog(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Guard lives on the create form only');

        $edit = $admin->get('/?page=edit&id=' . $id);
        $this->assertSame(200, $edit->status);
        $this->assertFalse($edit->contains('tb_confirm_no_project'), 'the edit page renders no confirmation guard');
        // the select still gets the id (shared form markup), just without a guard around it
        $this->assertTrue($edit->contains('name="project_id" id="task-project"'));
    }

    public function test_a_forged_project_less_save_is_refused(): void
    {
        // #52 re-cut: the dialog is gone; a POST that still arrives without
        // a project (the browser cannot send one past the disabled
        // placeholder) is refused server-side - the AC1 refusal pins keep
        // their shape.
        $admin = $this->adminSession();
        $response = $admin->post('/?page=new', [
            'action' => 'save_task',
            'id' => '0',
            'title' => 'Created after confirming the empty project',
            'description' => 'Saved with the confirm box answered OK',
            'status_id' => '1',
            'parent_id' => '',
            'project_id' => '',
            'assignees' => [],
        ]);
        $this->assertSame(200, $response->status, 'the empty project save is refused (#52)');
        $this->assertTrue($response->contains('Choose a project for the task.'), 'the refusal names the missing pick');
        $this->assertSame(0, (int)TestServer::pdo()->query("SELECT COUNT(*) FROM tasks WHERE title='Created after confirming the empty project'")->fetchColumn(), 'no row was stored');
    }

    public function test_creating_with_a_project_selected_stays_the_happy_path(): void
    {
        // A picked project never triggers the dialog (the helper returns early),
        // so the classic create-into-a-project flow must behave exactly as before.
        $admin = $this->adminSession();

        $admin->get('/?page=project_new');
        $projectResponse = $admin->post('/?page=project_new', [
            'action' => 'save_project',
            'id' => '0',
            'name' => 'Confirmed project',
            'description' => 'Created by the test suite',
            'status_id' => '1',
            'assignees' => [],
        ]);
        $this->assertSame(302, $projectResponse->status);
        preg_match('/page=project&id=(\d+)/', (string)$projectResponse->header('location'), $pm);
        $projectId = (int)$pm[1];

        $response = $admin->post('/?page=new', [
            'action' => 'save_task',
            'id' => '0',
            'title' => 'Created into a picked project',
            'description' => 'No dialog on this path',
            'status_id' => '1',
            'parent_id' => '',
            'project_id' => (string)$projectId,
            'assignees' => [],
        ]);
        $this->assertSame(302, $response->status);
        preg_match('/page=task&id=(\d+)/', (string)$response->header('location'), $m);

        $task = $admin->taskPage((int)$m[1]);
        $this->assertTrue($task->contains('<strong>Project:</strong> <a href="?page=project&id=' . $projectId . '">Confirmed project</a>'));
    }
}
