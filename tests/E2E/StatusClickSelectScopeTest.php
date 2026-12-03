<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use RuntimeException;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #306: the click-select status picker is filtered for the task's PARENT
 * WORKFLOW on every surface where the status label is shown and
 * click-to-editable - the task list, the task page, the project page and the
 * waterflow chart. The report: a task must not be movable around quickly into
 * DIFFERENT WORKFLOWS, only into different status columns of its own parent
 * workflow ("for more specific edit we need to open the task edit page").
 * The #296 editor already scopes a workflow task to exactly its workflow's
 * statuses; the gap was the classic bucket, which offered EVERY status -
 * every workflow's columns included - so one quick pick moved a classic task
 * into a foreign workflow's status column. The fix follows the grammar every
 * other workflow-status select on the board already speaks (#295's chain, the
 * quick change's narrowing): the classic bucket is the classic board's OWN
 * statuses (the parentless ones), and a legacy classic task holding a
 * parented status keeps its saved pick offered (the #295 safety) so a bare
 * re-pick stays the "Nothing changed." no-op. The server side never changed:
 * the #187/#268 save guards remain the enforcement, the narrowing is a
 * render-side courtesy that degrades to the #296 behavior without JS.
 *
 * The suite covers: the parentless narrowing on all four surfaces, the legacy
 * saved-pick append (offered, selected, row-local - never leaking into the
 * other classic rows of the same page through the shared cache), the
 * workflow-scoped editor staying exactly its workflow's statuses on the two
 * surfaces #296's own file does not option-pin (project, waterflow), and the
 * no-op re-pick of the appended saved pick.
 */
final class StatusClickSelectScopeTest extends E2eTestCase
{
    /** Creates a department through the real form and returns its id. */
    private function createDepartment(AppSession $session, string $name): int
    {
        $response = $session->post('/?page=department_new', [
            'action' => 'save_department', 'id' => '0', 'name' => $name, 'description' => 'Scope fixture department.',
        ]);
        $this->assertSame(302, $response->status, 'The department saves. Body: ' . substr($response->body, 0, 400));
        return $this->scalarId('SELECT id FROM departments WHERE name=?', [$name], 'The department fixture row exists.');
    }

    /** Creates a workflow filed under a department and returns its id. */
    private function createWorkflow(AppSession $session, string $name, int $departmentId): int
    {
        $response = $session->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'id' => '0', 'name' => $name,
            'description' => 'Scope fixture workflow.', 'department_id' => (string)$departmentId,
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

    /** Creates a task and returns its id; $statusId rides the real form (the #187 guard passes a classic task for any status). */
    private function createTaskAt(AppSession $session, string $title, int $workflowId = 0, ?int $statusId = null, int $projectId = 0): int
    {
        $session->get('/?page=new');
        $response = $session->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => $title,
            'description' => 'Scope fixture.', 'status_id' => (string)($statusId ?? 1),
            'workflow_id' => (string)$workflowId, 'project_id' => (string)$projectId,
            'complexity' => '1', 'priority' => '1', 'parent_id' => '', 'assignees' => [],
        ]);
        $this->assertSame(302, $response->status, 'The fixture task saves. Body: ' . substr($response->body, 0, 500));
        if (!preg_match('/page=task&id=(\d+)/', (string)$response->header('location'), $m)) {
            $this->fail('Task creation did not redirect to the task page.');
        }
        return (int)$m[1];
    }

    /** Creates a project through the real form and returns its id. */
    private function createProject(AppSession $session, string $name): int
    {
        $response = $session->post('/?page=project_new', [
            'action' => 'save_project', 'id' => '0', 'name' => $name,
            'description' => 'Scope fixture project.', 'status_id' => '1', 'assignees' => [],
        ]);
        $this->assertSame(302, $response->status, 'The project fixture saves. Body: ' . substr($response->body, 0, 400));
        return $this->scalarId('SELECT id FROM projects WHERE name=?', [$name], 'The project fixture row exists.');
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

    /** The hidden option list of one #296 click-select wrapper as name strings. */
    private static function editorOptions(string $html, int $taskId): array
    {
        if (!preg_match('/<div class="tb-status-click" data-tb-status-click data-tb-status-task="' . $taskId . '">.*?<select class="d-none" data-tb-status-options[^>]*>(.*?)<\/select>/s', $html, $m)) {
            throw new RuntimeException('No click-select editor rendered for task #' . $taskId . '.');
        }
        preg_match_all('/<option value="\d+"[^>]*>([^<]*)<\/option>/', $m[1], $o);
        return $o[1];
    }

    public function testClassicEditorOffersOnlyTheParentlessStatusesOnEverySurface(): void
    {
        $admin = $this->adminSession();
        $deptId = $this->createDepartment($admin, 'Scope dept');
        $wfA = $this->createWorkflow($admin, 'Scope workflow A', $deptId);
        $this->addWorkflowStatus($admin, $wfA, 'Alpha scope status');
        $this->addWorkflowStatus($admin, $wfA, 'Beta scope status');
        $wfB = $this->createWorkflow($admin, 'Scope workflow B', $deptId);
        $this->addWorkflowStatus($admin, $wfB, 'Gamma scope status');
        $projectId = $this->createProject($admin, 'Scope project');
        $classicId = $this->createTaskAt($admin, 'Classic scope task', 0, null, $projectId);

        // The task list row (the surface the report names first).
        $list = $admin->get('/?page=tasks&clear_search=1');
        $this->assertSame(200, $list->status);
        $listOptions = self::editorOptions($list->body, $classicId);
        $this->assertEqualsCanonicalizing(['TODO', 'IN PROGRESS', 'DONE'], $listOptions, 'The classic editor offers exactly the parentless statuses on the task list (#306).');

        // The task page meta badge.
        $page = $admin->taskPage($classicId);
        $this->assertEqualsCanonicalizing(['TODO', 'IN PROGRESS', 'DONE'], self::editorOptions($page->body, $classicId), 'The classic editor offers exactly the parentless statuses on the task page (#306).');

        // The project page task row.
        $projectPage = $admin->get('/?page=project&id=' . $projectId);
        $this->assertSame(200, $projectPage->status);
        $this->assertEqualsCanonicalizing(['TODO', 'IN PROGRESS', 'DONE'], self::editorOptions($projectPage->body, $classicId), 'The classic editor offers exactly the parentless statuses on the project page (#306).');

        // The waterflow block.
        $waterflow = $admin->get('/?page=waterflow&clear_search=1');
        $this->assertSame(200, $waterflow->status);
        $this->assertEqualsCanonicalizing(['TODO', 'IN PROGRESS', 'DONE'], self::editorOptions($waterflow->body, $classicId), 'The classic editor offers exactly the parentless statuses on the waterflow chart (#306).');
    }

    public function testLegacyClassicTaskKeepsItsSavedParentedPickOffered(): void
    {
        $admin = $this->adminSession();
        $deptId = $this->createDepartment($admin, 'Legacy dept');
        $wfA = $this->createWorkflow($admin, 'Legacy workflow A', $deptId);
        $alphaId = $this->addWorkflowStatus($admin, $wfA, 'Alpha legacy status');
        $wfB = $this->createWorkflow($admin, 'Legacy workflow B', $deptId);
        $this->addWorkflowStatus($admin, $wfB, 'Gamma legacy status');
        // The legacy shape: a CLASSIC task holding a PARENTED status. The real
        // form POST saves it - the #187 guard passes a classic task for any
        // status (the documented legacy shape the #295 safety exists for).
        $legacyId = $this->createTaskAt($admin, 'Legacy classic task', 0, $alphaId);
        $row = TestServer::pdo()->prepare('SELECT workflow_id, status_id FROM tasks WHERE id=?');
        $row->execute([$legacyId]);
        $legacy = $row->fetch() ?: [];
        $row->closeCursor();
        $this->assertNull($legacy['workflow_id'], 'The task stayed classic (no workflow).');
        $this->assertSame($alphaId, (int)$legacy['status_id'], 'The task holds the parented status.');

        $page = $admin->taskPage($legacyId);
        $options = self::editorOptions($page->body, $legacyId);
        // The parentless statuses plus the saved pick - and no OTHER foreign
        // workflow status: the append is the saved pick only, never the bucket.
        $this->assertEqualsCanonicalizing(['TODO', 'IN PROGRESS', 'DONE', 'Alpha legacy status'], $options, 'The legacy classic task keeps its saved pick offered beside the parentless statuses (#306, the #295 safety).');

        // The saved pick preselects itself in the value holder.
        $this->assertMatchesRegularExpression('/<option value="' . $alphaId . '"[^>]* selected>/', $page->body, 'The appended saved pick is the selected value.');

        // Re-picking the saved status is the no-op it must stay: no history
        // row, "Nothing changed." - the append never opens a new move.
        $st = TestServer::pdo()->prepare('SELECT COUNT(*) FROM task_history WHERE task_id=?');
        $st->execute([$legacyId]);
        $historyBefore = (int)$st->fetchColumn();
        $st->closeCursor();
        $response = $admin->post('/?page=task&id=' . $legacyId, [
            'action' => 'set_task_status', 'id' => (string)$legacyId, 'status_id' => (string)$alphaId,
        ]);
        $this->assertSame(302, $response->status);
        $after = $admin->taskPage($legacyId);
        $this->assertStringContainsString('Nothing changed.', $after->body, 'The re-pick of the saved status is the no-op.');
        $st = TestServer::pdo()->prepare('SELECT COUNT(*) FROM task_history WHERE task_id=?');
        $st->execute([$legacyId]);
        $historyAfter = (int)$st->fetchColumn();
        $st->closeCursor();
        $this->assertSame($historyBefore, $historyAfter, 'The no-op re-pick writes no history row.');
    }

    public function testTheSavedPickAppendIsRowLocalOnOneList(): void
    {
        $admin = $this->adminSession();
        $deptId = $this->createDepartment($admin, 'Row-local dept');
        $wfA = $this->createWorkflow($admin, 'Row-local workflow A', $deptId);
        $alphaId = $this->addWorkflowStatus($admin, $wfA, 'Alpha row-local status');
        $legacyId = $this->createTaskAt($admin, 'Row-local legacy task', 0, $alphaId);
        $plainId = $this->createTaskAt($admin, 'Row-local classic task');

        $list = $admin->get('/?page=tasks&clear_search=1');
        $this->assertSame(200, $list->status);
        $legacyOptions = self::editorOptions($list->body, $legacyId);
        $plainOptions = self::editorOptions($list->body, $plainId);
        $this->assertContains('Alpha row-local status', $legacyOptions, 'The legacy row keeps its saved pick.');
        $this->assertNotContains('Alpha row-local status', $plainOptions, 'The plain classic row of the SAME page never sees the appended pick - the append stays row-local, the cached bucket is not polluted.');
        $this->assertEqualsCanonicalizing(['TODO', 'IN PROGRESS', 'DONE'], $plainOptions, 'The plain classic row offers exactly the parentless statuses.');
    }

    public function testWorkflowEditorStaysExactlyItsWorkflowOnProjectAndWaterflow(): void
    {
        $admin = $this->adminSession();
        $deptId = $this->createDepartment($admin, 'Pinned dept');
        $wfA = $this->createWorkflow($admin, 'Pinned workflow A', $deptId);
        $alphaPinnedId = $this->addWorkflowStatus($admin, $wfA, 'Alpha pinned status');
        $this->addWorkflowStatus($admin, $wfA, 'Beta pinned status');
        $wfB = $this->createWorkflow($admin, 'Pinned workflow B', $deptId);
        $this->addWorkflowStatus($admin, $wfB, 'Gamma pinned status');
        $projectId = $this->createProject($admin, 'Pinned project');
        $scopedId = $this->createTaskAt($admin, 'Pinned scoped task', $wfA, $alphaPinnedId, $projectId);

        // The scoped editor offers exactly its workflow's statuses on the
        // project page and the waterflow chart - the two surfaces #296's own
        // file wraps but does not option-pin. The classic TODO and the other
        // workflow's status are both absent: the task can only be moved
        // within its parent workflow's columns (#306).
        $projectPage = $admin->get('/?page=project&id=' . $projectId);
        $this->assertSame(200, $projectPage->status);
        $this->assertEqualsCanonicalizing(['Alpha pinned status', 'Beta pinned status'], self::editorOptions($projectPage->body, $scopedId), 'The scoped editor offers exactly its workflow on the project page.');

        $waterflow = $admin->get('/?page=waterflow&clear_search=1');
        $this->assertSame(200, $waterflow->status);
        $this->assertEqualsCanonicalizing(['Alpha pinned status', 'Beta pinned status'], self::editorOptions($waterflow->body, $scopedId), 'The scoped editor offers exactly its workflow on the waterflow chart.');
    }
}
