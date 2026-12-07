<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use RuntimeException;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #78: the explicit cross-workflow status move. The shared TESTING
 * column instruction ends "move it to the Testing workflow's TESTED status" -
 * a column the task's own workflow never contains, so the #187 guard's flat
 * refusal left every scoped task stuck at its pipeline's terminal step: #42
 * (Implementation scope) offers exactly its own statuses in the pickers and
 * the TESTED flip was the only blocked UAT step, with a manual admin flip per
 * ticket as the workaround. The fix pins Maggie's path (a): the #187 guard
 * bends for the ADMINISTRATOR or the TASK'S CREATOR on every status-move
 * surface (the quick change, the click-select editor, the kanban drop), the
 * two pickers render the foreign columns labeled "Name (Workflow)" so the
 * leave is a visible choice, and every other actor keeps the exact #187
 * refusal - the #306 report that asked for tasks not to wander across
 * workflows still holds for them. The task keeps its own workflow_id; only
 * the status moves (the board shows the task in the foreign column on the
 * all-statuses classic board).
 *
 * The suite covers: the admin and creator moves land on the foreign status
 * through the quick change and the click-select POST, the foreign options
 * render labeled for the capable actors only, the plain user's move is
 * refused on every surface with the #187 sentence, and the task's workflow_id
 * never moves with the status.
 */
final class CrossWorkflowStatusMoveTest extends E2eTestCase
{
    /** Creates a department through the real form and returns its id. */
    private function createDepartment(AppSession $session, string $name): int
    {
        $response = $session->post('/?page=department_new', [
            'action' => 'save_department', 'id' => '0', 'name' => $name, 'description' => 'Cross fixture department.',
        ]);
        $this->assertSame(302, $response->status, 'The department saves. Body: ' . substr($response->body, 0, 400));
        return $this->scalarId('SELECT id FROM departments WHERE name=?', [$name], 'The department fixture row exists.');
    }

    /** Creates a workflow filed under a department and returns its id. */
    private function createWorkflow(AppSession $session, string $name, int $departmentId): int
    {
        $response = $session->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'id' => '0', 'name' => $name,
            'description' => 'Cross fixture workflow.', 'department_id' => (string)$departmentId,
        ]);
        $this->assertSame(302, $response->status, 'The workflow saves. Body: ' . substr($response->body, 0, 400));
        return $this->scalarId('SELECT id FROM workflows WHERE name=?', [$name], 'The workflow fixture row exists.');
    }

    /** Adds a fresh status to a workflow through the model's own action (#268). */
    private function addWorkflowStatus(AppSession $session, int $workflowId, string $name): int
    {
        $response = $session->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'create_workflow_status', 'id' => (string)$workflowId, 'name' => $name,
            'color' => '#6c757d', 'is_done' => '',
        ]);
        $this->assertSame(302, $response->status, 'The fresh status is created and joins the workflow. Body: ' . substr($response->body, 0, 400));
        return $this->scalarId('SELECT s.id FROM statuses s JOIN workflow_statuses ws ON ws.status_id=s.id WHERE s.name=? AND ws.workflow_id=?', [$name, $workflowId], 'The created status belongs to the workflow.');
    }

    /** Creates a task and returns its id; $statusId rides the real form.
     * #52: the form requires workflow, status and project - the project
     * defaults to the installer's seed project, the status to the workflow's
     * own first column when the caller does not pin one. */
    private function createTaskAt(AppSession $session, string $title, int $workflowId = 0, ?int $statusId = null): int
    {
        $session->get('/?page=new');
        if ($statusId === null) {
            $statusId = (int)TestServer::pdo()->query('SELECT ws.status_id FROM workflow_statuses ws WHERE ws.workflow_id=' . max(1, $workflowId) . ' ORDER BY ws.sort_order, ws.status_id LIMIT 1')->fetchColumn();
        }
        $projectId = (int)TestServer::pdo()->query('SELECT id FROM projects ORDER BY id LIMIT 1')->fetchColumn();
        $response = $session->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => $title,
            'description' => 'Cross fixture.', 'status_id' => (string)$statusId,
            'workflow_id' => (string)$workflowId, 'project_id' => (string)$projectId,
            'complexity' => '1', 'priority' => '1', 'parent_id' => '', 'assignees' => [],
        ]);
        $this->assertSame(302, $response->status, 'The fixture task saves. Body: ' . substr($response->body, 0, 500));
        if (!preg_match('/page=task&id=(\d+)/', (string)$response->header('location'), $m)) {
            $this->fail('Task creation did not redirect to the task page.');
        }
        return (int)$m[1];
    }

    /** Adds a plain (non-admin) user through the admin's real form. */
    private function addUser(string $username): AppSession
    {
        $this->adminSession()->post('/?page=admin', [
            'action' => 'add_user', 'username' => $username, 'display_name' => ucfirst($username),
            'password' => $username . 'Pass12345', 'role' => 'user',
        ]);
        return new AppSession($username, $username . 'Pass12345');
    }

    private function scalarId(string $sql, array $params, string $message): int
    {
        $row = TestServer::pdo()->prepare($sql);
        $row->execute($params);
        $id = $row->fetchColumn();
        $row->closeCursor(); // the #281 discipline: a held cursor blocks the next HTTP request's write
        $this->assertNotFalse($id, $message);
        return (int)$id;
    }

    /** The current status_id and workflow_id of one task row. */
    private function taskRow(int $taskId): array
    {
        $row = TestServer::pdo()->prepare('SELECT status_id, workflow_id FROM tasks WHERE id=?');
        $row->execute([$taskId]);
        $values = $row->fetch();
        $row->closeCursor();
        $this->assertNotFalse($values, 'The task row exists.');
        return [(int)$values['status_id'], (int)$values['workflow_id']];
    }

    /** The hidden option list of one #296 click-select wrapper as name strings.
     * (The series step rides the #47 card reduction: the quick-changes card
     * carries no status picker anymore, so the labeled-options contract is
     * pinned on the click-select editor alone.) */
    private static function editorOptions(string $html, int $taskId): array
    {
        if (!preg_match('/<div class="tb-status-click" data-tb-status-click data-tb-status-task="' . $taskId . '">.*?<select class="d-none" data-tb-status-options[^>]*>(.*?)<\/select>/s', $html, $m)) {
            throw new RuntimeException('No click-select editor rendered for task #' . $taskId . '.');
        }
        preg_match_all('/<option value="\d+"[^>]*>([^<]*)<\/option>/', $m[1], $o);
        return $o[1];
    }

    public function test_admin_quick_change_moves_a_scoped_task_into_a_foreign_workflow_status(): void
    {
        $admin = $this->adminSession();
        $deptId = $this->createDepartment($admin, 'Cross dept');
        $wfA = $this->createWorkflow($admin, 'Cross workflow A', $deptId);
        $testing = $this->addWorkflowStatus($admin, $wfA, 'Alpha Testing');
        $wfB = $this->createWorkflow($admin, 'Cross workflow B', $deptId);
        $tested = $this->addWorkflowStatus($admin, $wfB, 'Beta Tested');
        $taskId = $this->createTaskAt($admin, 'Cross move fixture', $wfA, $testing);

        // The AC1 shape: the task scoped to workflow A reaches workflow B's
        // terminal column through the quick change - no admin flip in the
        // database, no per-ticket workaround.
        $response = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => (string)$tested, 'body' => 'Pipeline terminal step.',
        ]);
        $this->assertSame(302, $response->status, 'The cross-workflow quick change saves. Body: ' . substr($response->body, 0, 400));
        $page = $admin->get('/?page=task&id=' . $taskId);
        $this->assertTrue($page->contains('status updated.'), 'The save answers its confirmation.');
        [$statusId, $workflowId] = $this->taskRow($taskId);
        $this->assertSame($tested, $statusId, 'The task holds the foreign status.');
        $this->assertSame($wfA, $workflowId, 'The task keeps its own workflow - only the status moved.');
    }

    public function test_creator_quick_change_moves_cross_workflow_without_admin(): void
    {
        $admin = $this->adminSession();
        $deptId = $this->createDepartment($admin, 'Creator dept');
        $wfA = $this->createWorkflow($admin, 'Creator workflow A', $deptId);
        $testing = $this->addWorkflowStatus($admin, $wfA, 'Creator Testing');
        $wfB = $this->createWorkflow($admin, 'Creator workflow B', $deptId);
        $tested = $this->addWorkflowStatus($admin, $wfB, 'Creator Tested');

        $nia = $this->addUser('nia');
        $taskId = $this->createTaskAt($nia, 'Creator cross fixture', $wfA, $testing);
        $creatorId = $this->scalarId('SELECT created_by FROM tasks WHERE id=?', [$taskId], 'The fixture task exists.');
        $niaId = $this->scalarId('SELECT id FROM users WHERE username=?', ['nia'], 'The user fixture exists.');
        $this->assertSame($niaId, $creatorId, 'The fixture task is nia\'s own creation.');

        $response = $nia->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId, 'status_id' => (string)$tested,
        ]);
        $this->assertSame(302, $response->status, 'The creator\'s cross-workflow move saves. Body: ' . substr($response->body, 0, 400));
        [$statusId, ] = $this->taskRow($taskId);
        $this->assertSame($tested, $statusId, 'The creator reaches the foreign status.');
    }

    public function test_plain_user_cross_workflow_move_is_refused_on_every_surface(): void
    {
        $admin = $this->adminSession();
        $deptId = $this->createDepartment($admin, 'Refusal dept');
        $wfA = $this->createWorkflow($admin, 'Refusal workflow A', $deptId);
        $testing = $this->addWorkflowStatus($admin, $wfA, 'Refusal Testing');
        $wfB = $this->createWorkflow($admin, 'Refusal workflow B', $deptId);
        $tested = $this->addWorkflowStatus($admin, $wfB, 'Refusal Tested');
        $taskId = $this->createTaskAt($admin, 'Refusal fixture', $wfA, $testing);

        $mallory = $this->addUser('mallory');

        // Quick change: refused, the row stays put.
        $quick = $mallory->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId, 'status_id' => (string)$tested,
        ]);
        $this->assertSame(200, $quick->status, 'The refusal re-renders the page (no redirect).');
        // the banner html-escapes the sentence - assert the apostrophe-free prefix
        $this->assertTrue($quick->contains('The chosen status does not belong to the task'), 'The #187 sentence is the refusal. Body: ' . substr($quick->body, 0, 400));
        [$statusId, ] = $this->taskRow($taskId);
        $this->assertSame($testing, $statusId, 'The quick change did not write.');

        // Click-select POST: the same refusal.
        $click = $mallory->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_status', 'id' => (string)$taskId, 'status_id' => (string)$tested,
        ]);
        $this->assertTrue($click->contains('The chosen status does not belong to the task'), 'The click-select refusal carries the #187 sentence.');
        [$statusId, ] = $this->taskRow($taskId);
        $this->assertSame($testing, $statusId, 'The click-select move did not write.');

        // Kanban drop: the same refusal.
        $drop = $mallory->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'id' => (string)$taskId, 'status_id' => (string)$tested, 'order' => [(string)$taskId],
        ]);
        $this->assertSame(200, $drop->status, 'The drop refusal re-renders the board.');
        $this->assertTrue($drop->contains('The chosen status does not belong to the task'), 'The drop refusal carries the #187 sentence.');
        [$statusId, ] = $this->taskRow($taskId);
        $this->assertSame($testing, $statusId, 'The drop did not write.');
    }

    public function test_click_select_move_and_labeled_options_follow_the_capability(): void
    {
        $admin = $this->adminSession();
        $deptId = $this->createDepartment($admin, 'Picker dept');
        $wfA = $this->createWorkflow($admin, 'Picker workflow A', $deptId);
        $testing = $this->addWorkflowStatus($admin, $wfA, 'Picker Testing');
        $wfB = $this->createWorkflow($admin, 'Picker workflow B', $deptId);
        $tested = $this->addWorkflowStatus($admin, $wfB, 'Picker Tested');
        $taskId = $this->createTaskAt($admin, 'Picker fixture', $wfA, $testing);

        // The admin's editor lists the foreign column labeled with its workflow...
        $adminPage = $admin->get('/?page=task&id=' . $taskId);
        $adminOptions = self::editorOptions($adminPage->body, $taskId);
        $this->assertContains('Picker Tested (Picker workflow B)', $adminOptions, 'The foreign option is labeled for the admin.');
        $this->assertContains('Picker Testing', $adminOptions, 'The own-workflow option keeps its bare name.');
        // (The series step is rebased onto the #47 card reduction - the
        // quick-changes card no longer renders a status picker, so the
        // labeled-options contract is pinned on the click-select editor.)

        // The click-select POST lands on the foreign status.
        $response = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_status', 'id' => (string)$taskId, 'status_id' => (string)$tested,
        ]);
        $this->assertSame(302, $response->status, 'The click-select cross move saves. Body: ' . substr($response->body, 0, 400));
        [$statusId, ] = $this->taskRow($taskId);
        $this->assertSame($tested, $statusId, 'The editor\'s pick moved the task.');

        // A plain user sees exactly the own-workflow list on the editor.
        $mallory = $this->addUser('perry');
        $malloryPage = $mallory->get('/?page=task&id=' . $taskId);
        $malloryOptions = self::editorOptions($malloryPage->body, $taskId);
        $this->assertNotContains('Picker Tested (Picker workflow B)', $malloryOptions, 'The foreign option is hidden without the capability.');
        $this->assertEquals(['Picker Testing'], $malloryOptions, 'The scoped editor keeps the #306 grammar for a plain user.');
    }

    public function test_kanban_drop_lands_on_a_foreign_column_for_the_admin(): void
    {
        $admin = $this->adminSession();
        $deptId = $this->createDepartment($admin, 'Drop dept');
        $wfA = $this->createWorkflow($admin, 'Drop workflow A', $deptId);
        $testing = $this->addWorkflowStatus($admin, $wfA, 'Drop Testing');
        $wfB = $this->createWorkflow($admin, 'Drop workflow B', $deptId);
        $tested = $this->addWorkflowStatus($admin, $wfB, 'Drop Tested');
        $taskId = $this->createTaskAt($admin, 'Drop fixture', $wfA, $testing);

        $response = $admin->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'id' => (string)$taskId, 'status_id' => (string)$tested, 'order' => [(string)$taskId],
        ]);
        $this->assertSame(302, $response->status, 'The drop redirects back to the board. Body: ' . substr($response->body, 0, 400));
        [$statusId, $workflowId] = $this->taskRow($taskId);
        $this->assertSame($tested, $statusId, 'The card landed in the foreign column.');
        $this->assertSame($wfA, $workflowId, 'The card\'s workflow never moved with the drop.');
    }
}
