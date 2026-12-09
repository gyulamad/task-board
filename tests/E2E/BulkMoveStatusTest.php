<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * End-to-end coverage for the task list's bulk stage move (#129 item 2).
 *
 * The list bottom gains Department / Workflow / Status selects beside the
 * Project select and the button reads "Move to Status": one POST emplaces the
 * selected tasks into the picked Department/Workflow/Status/Project. The
 * (workflow, status) pair is validated up front; a stage pick without its
 * partner must fit the task's OWN workflow - tasks it does not fit are
 * skipped and the flash names the count (#78's single-move rule swept over
 * the selection). The project-only path keeps the #23 contract verbatim.
 */
final class BulkMoveStatusTest extends E2eTestCase
{
    /** A second workflow holding one extra status (id 4), plus that status. */
    private function seedSideWorkflow(): void
    {
        $pdo = TestServer::pdo();
        $pdo->exec("INSERT INTO workflows (name, dept_scope, description, department_id, sort_order) VALUES ('Side flow', 0, 'Fixture workflow', NULL, 2)");
        $pdo->exec("INSERT INTO statuses (name, sort_order, is_done, is_default_start) VALUES ('SIDE NEW', 4, 0, 0)");
        $pdo->exec("INSERT INTO workflow_statuses (workflow_id, status_id, sort_order) VALUES (2, 4, 1)");
    }

    private function taskRow(int $id): array
    {
        $row = TestServer::pdo()->query('SELECT workflow_id, status_id, project_id, updated_at FROM tasks WHERE id=' . $id)->fetch();
        $this->assertNotFalse($row, 'Task #' . $id . ' exists.');
        return $row;
    }

    public function test_the_list_bottom_renders_the_stage_selects_and_the_renamed_button(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?');
        $this->assertTrue($page->contains('name="bulk_department_id" id="bulk-move-dept" data-tb-scope="department"'), 'The Department scope select renders.');
        $this->assertTrue($page->contains('name="bulk_workflow_id" id="bulk-move-workflow" data-tb-scope="workflow"'), 'The Workflow select renders.');
        $this->assertTrue($page->contains('name="bulk_status_id" id="bulk-move-status" data-tb-scope="status"'), 'The Status select renders.');
        $this->assertTrue($page->contains('id="bulk-move-project"'), 'The Project select stays beside the new stage picks.');
        $this->assertTrue($page->contains('>Move to Status</button>'), 'The button reads Move to Status.');
        $this->assertTrue($page->contains('data-confirm="Move all selected tasks to the chosen department/workflow/status/project?"'), 'The move asks before it fires.');
        $this->assertTrue($page->contains('data-wf='), 'The status options carry the workflow membership attributes the scope chain narrows by.');
        $this->assertTrue($page->contains("getElementById('bulk-move-project');if(moveSelect)moveSelect.disabled=n===0;"), 'The shared wiring still enables the stage controls with the selection.');
    }

    public function test_bulk_move_places_selected_tasks_in_workflow_status_and_project(): void
    {
        $admin = $this->adminSession();
        $first = $admin->createTask('Stage move one');
        $second = $admin->createTask('Stage move two');
        $stays = $admin->createTask('Stage stays');
        $before = $this->taskRow($first);
        // Backdate so the stage move's updated_at refresh is observable.
        TestServer::pdo()->prepare('UPDATE tasks SET updated_at=? WHERE id=?')->execute([time() - 7200, $first]);
        $before = $this->taskRow($first);

        $response = $admin->post('/?', [
            'action' => 'bulk_move_tasks',
            'return' => '?',
            'task_ids' => [(string)$first, (string)$second],
            'bulk_workflow_id' => '1',
            'bulk_status_id' => '3',
            'project_id' => '1',
        ]);
        $this->assertSame(302, $response->status);
        $list = $admin->get('/?');
        $this->assertTrue($list->contains('2 tasks moved to workflow Delivery / status DONE / project General.'), 'The flash names every moved target part.');

        foreach ([$first, $second] as $id) {
            $row = $this->taskRow($id);
            $this->assertSame('3', (string)$row['status_id'], 'Task #' . $id . ' holds the picked status.');
            $this->assertSame('1', (string)$row['workflow_id'], 'Task #' . $id . ' holds the picked workflow.');
            $this->assertSame('1', (string)$row['project_id'], 'Task #' . $id . ' holds the picked project.');
            $this->assertGreaterThan((int)$before['updated_at'], (int)$row['updated_at'], 'A stage move refreshes updated_at.');
            $events = TestServer::pdo()->query("SELECT event FROM task_history WHERE task_id={$id} ORDER BY id")->fetchAll();
            $this->assertContains('Task moved to status', array_column($events, 'event'), 'Task #' . $id . ' carries the stage-move history row.');
        }
        $this->assertSame('1', (string)$this->taskRow($stays)['status_id'], 'Unticked tasks are untouched.');
    }

    public function test_status_without_workflow_moves_only_fitting_tasks(): void
    {
        $admin = $this->adminSession();
        $this->seedSideWorkflow();
        $fits = $admin->createTask('Fits the target status', ['workflow_id' => '2', 'status_id' => '4']);
        $never = $admin->createTask('Never leaves TODO');

        // Status 4 belongs to the Side flow only: a status-only move must
        // place the tasks whose own workflow holds it and skip the rest.
        $response = $admin->post('/?', [
            'action' => 'bulk_move_tasks',
            'return' => '?',
            'task_ids' => [(string)$fits, (string)$never],
            'bulk_status_id' => '4',
        ]);
        $this->assertSame(302, $response->status);
        $list = $admin->get('/?');
        $this->assertTrue($list->contains('1 task moved to status SIDE NEW.'), 'Only the fitting task is reported moved.');
        $this->assertTrue($list->contains('1 skipped: their workflow does not hold the target stage.'), 'The skip stays loud.');
        $this->assertSame('4', (string)$this->taskRow($fits)['status_id']);
        $this->assertSame('1', (string)$this->taskRow($never)['status_id'], 'The unfitted task keeps its stage.');
    }

    public function test_a_status_foreign_to_the_picked_workflow_is_refused(): void
    {
        $admin = $this->adminSession();
        $this->seedSideWorkflow();
        $id = $admin->createTask('Pair guard probe');

        $response = $admin->post('/?', [
            'action' => 'bulk_move_tasks',
            'return' => '?',
            'task_ids' => [(string)$id],
            'bulk_workflow_id' => '1',
            'bulk_status_id' => '4',
        ]);
        $this->assertTrue($response->contains('The chosen status does not belong to the selected workflow - pick the workflow that contains it.'), 'The pair is validated before any row moves.');
        $this->assertSame('1', (string)$this->taskRow($id)['status_id'], 'Nothing moved.');
    }

    public function test_a_workflow_only_move_skips_tasks_whose_status_it_does_not_hold(): void
    {
        $admin = $this->adminSession();
        $this->seedSideWorkflow();
        $id = $admin->createTask('Workflow-only probe');

        // The task's TODO does not belong to the Side flow, so a workflow-only
        // move would strand it in a foreign stage - it is skipped, loudly.
        $response = $admin->post('/?', [
            'action' => 'bulk_move_tasks',
            'return' => '?',
            'task_ids' => [(string)$id],
            'bulk_workflow_id' => '2',
        ]);
        $this->assertSame(302, $response->status);
        $list = $admin->get('/?');
        $this->assertTrue($list->contains('0 tasks moved to workflow Side flow.'), 'Nothing is reported moved.');
        $this->assertTrue($list->contains('1 skipped: their workflow does not hold the target stage.'), 'The skip is named.');
        $this->assertSame('1', (string)$this->taskRow($id)['workflow_id'], 'The task keeps its workflow.');
    }

    public function test_a_fitting_workflow_only_move_goes_through(): void
    {
        $admin = $this->adminSession();
        $this->seedSideWorkflow();
        // The task already holds the Side flow's own status, so the
        // workflow-only move fits and goes through, status riding along.
        $id = $admin->createTask('Workflow-only fit probe', ['workflow_id' => '2', 'status_id' => '4']);

        $response = $admin->post('/?', [
            'action' => 'bulk_move_tasks',
            'return' => '?',
            'task_ids' => [(string)$id],
            'bulk_workflow_id' => '2',
        ]);
        $this->assertSame(302, $response->status);
        $this->assertTrue($admin->get('/?')->contains('1 task moved to workflow Side flow.'), 'The move goes through.');
        $this->assertSame('2', (string)$this->taskRow($id)['workflow_id'], 'The task holds the picked workflow.');
        $this->assertSame('4', (string)$this->taskRow($id)['status_id'], 'The status rides along unchanged.');
    }

    public function test_a_department_alone_or_an_empty_pick_is_refused(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Refusal probe');

        $deptOnly = $admin->post('/?', [
            'action' => 'bulk_move_tasks',
            'return' => '?',
            'task_ids' => [(string)$id],
            'bulk_department_id' => '1',
        ]);
        $this->assertTrue($deptOnly->contains('A department narrows the pick only - choose a workflow, status or project to move to.'), 'A department is a scope filter, never a target by itself.');

        $empty = $admin->post('/?', [
            'action' => 'bulk_move_tasks',
            'return' => '?',
            'task_ids' => [(string)$id],
        ]);
        $this->assertTrue($empty->contains('Choose a department, workflow, status or project to move to.'), 'A bare selection is refused.');
        $this->assertSame('1', (string)$this->taskRow($id)['status_id'], 'Nothing moved.');
    }

    public function test_a_project_only_move_keeps_the_23_contract(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Project-only probe');

        $response = $admin->post('/?', [
            'action' => 'bulk_move_tasks',
            'return' => '?',
            'task_ids' => [(string)$id],
            'project_id' => '1',
        ]);
        $this->assertSame(302, $response->status);
        $this->assertTrue($admin->get('/?')->contains('1 task moved to project General.'), 'The project-only wording is unchanged.');
        $events = TestServer::pdo()->query("SELECT event FROM task_history WHERE task_id={$id} ORDER BY id")->fetchAll();
        $this->assertContains('Task moved to project', array_column($events, 'event'), 'The project-only history event is unchanged.');
    }

    public function test_an_unknown_workflow_or_status_is_refused(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Unknown target probe');

        $badWf = $admin->post('/?', [
            'action' => 'bulk_move_tasks',
            'return' => '?',
            'task_ids' => [(string)$id],
            'bulk_workflow_id' => '999',
        ]);
        $this->assertTrue($badWf->contains('Choose a valid workflow.'), 'An unknown workflow is refused.');

        $badSt = $admin->post('/?', [
            'action' => 'bulk_move_tasks',
            'return' => '?',
            'task_ids' => [(string)$id],
            'bulk_status_id' => '999',
        ]);
        $this->assertTrue($badSt->contains('Choose a valid status.'), 'An unknown status is refused.');
    }
}
