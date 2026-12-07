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
 * into a foreign workflow's status column. The fix followed the grammar every
 * other workflow-status select on the board already speaks (#295's chain, the
 * quick change's narrowing): the classic bucket was the classic board's OWN
 * statuses (the parentless ones), and a legacy classic task holding a
 * parented status kept its saved pick offered (the #295 safety) so a bare
 * re-pick stayed the "Nothing changed." no-op. #51 then retired the
 * parentless bucket itself - a status always belongs to a workflow, so the
 * bucket is empty by definition - and the classic task's own grammar became
 * the classic board's: EVERY status is offered (the same rule the #187 guard
 * enforces for unscoped tasks and the #305 create form states), the saved-pick
 * append only surviving as the belt-and-braces for a crafted shape. The
 * server side never changed: the #187/#268 save guards remain the
 * enforcement, the narrowing is a render-side courtesy that degrades to the
 * #296 behavior without JS.
 *
 * The suite covers: the every-status classic bucket on all four surfaces, the
 * legacy saved-pick staying offered and no-op (the #295 safety), the
 * workflow-scoped editor staying exactly its workflow's statuses on the two
 * surfaces #296's own file does not option-pin (project, waterflow), and the
 * no-op re-pick of the saved pick.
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

    /** Creates a task and returns its id. #52 made workflow/status/project
     * required, so the fixture save always carries the trio: the status
     * defaults to the workflow's own first column and the project to the
     * installer's seed project. A fixture CLASSIC row (no workflow) is built
     * by a scoped save whose workflow row is then stripped (makeLegacyClassicAt). */
    private function createTaskAt(AppSession $session, string $title, int $workflowId = 0, ?int $statusId = null, int $projectId = 0): int
    {
        $session->get('/?page=new');
        if ($projectId <= 0) {
            $projectId = (int)TestServer::pdo()->query('SELECT id FROM projects ORDER BY id LIMIT 1')->fetchColumn();
        }
        if ($statusId === null) {
            $statusId = (int)TestServer::pdo()->query('SELECT ws.status_id FROM workflow_statuses ws WHERE ws.workflow_id=' . max(1, $workflowId) . ' ORDER BY ws.sort_order, ws.status_id LIMIT 1')->fetchColumn();
        }
        $response = $session->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => $title,
            'description' => 'Scope fixture.', 'status_id' => (string)$statusId,
            'workflow_id' => (string)$workflowId, 'project_id' => (string)$projectId,
            'complexity' => '1', 'priority' => '1', 'parent_id' => '', 'assignees' => [],
        ]);
        $this->assertSame(302, $response->status, 'The fixture task saves. Body: ' . substr($response->body, 0, 500));
        if (!preg_match('/page=task&id=(\d+)/', (string)$response->header('location'), $m)) {
            $this->fail('Task creation did not redirect to the task page.');
        }
        return (int)$m[1];
    }

    /** Strips the workflow row from a task - the legacy classic shape the
     * #52-retired create can no longer produce through the form. */
    private function makeLegacyClassicAt(int $taskId): void
    {
        TestServer::pdo()->exec('UPDATE tasks SET workflow_id=NULL WHERE id=' . (int)$taskId);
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

    public function testClassicEditorOffersEveryStatusOnEverySurface(): void
    {
        $admin = $this->adminSession();
        $deptId = $this->createDepartment($admin, 'Scope dept');
        $wfA = $this->createWorkflow($admin, 'Scope workflow A', $deptId);
        $this->addWorkflowStatus($admin, $wfA, 'Alpha scope status');
        $this->addWorkflowStatus($admin, $wfA, 'Beta scope status');
        $wfB = $this->createWorkflow($admin, 'Scope workflow B', $deptId);
        $this->addWorkflowStatus($admin, $wfB, 'Gamma scope status');
        $projectId = $this->createProject($admin, 'Scope project');
        // #52 retired the classic create - the legacy row comes from a scoped
        // save whose workflow is stripped in the catalog.
        $classicId = $this->createTaskAt($admin, 'Classic scope task', $wfA, null, $projectId);
        $this->makeLegacyClassicAt($classicId);

        // #51: the parentless bucket is empty by definition, so the classic
        // editor's grammar is the classic board's - EVERY status, the seed
        // columns and every workflow's rows alike (#305/#187).
        $everyStatus = ['TODO', 'IN PROGRESS', 'DONE', 'Alpha scope status', 'Beta scope status', 'Gamma scope status'];

        // The task list row (the surface the report names first).
        $list = $admin->get('/?page=tasks&clear_search=1');
        $this->assertSame(200, $list->status);
        $listOptions = self::editorOptions($list->body, $classicId);
        $this->assertEqualsCanonicalizing($everyStatus, $listOptions, 'The classic editor offers every status on the task list (#51 classic grammar).');

        // The task page meta badge.
        $page = $admin->taskPage($classicId);
        $this->assertEqualsCanonicalizing($everyStatus, self::editorOptions($page->body, $classicId), 'The classic editor offers every status on the task page (#51 classic grammar).');

        // The project page task row.
        $projectPage = $admin->get('/?page=project&id=' . $projectId);
        $this->assertSame(200, $projectPage->status);
        $this->assertEqualsCanonicalizing($everyStatus, self::editorOptions($projectPage->body, $classicId), 'The classic editor offers every status on the project page (#51 classic grammar).');

        // The waterflow block.
        $waterflow = $admin->get('/?page=waterflow&clear_search=1');
        $this->assertSame(200, $waterflow->status);
        $this->assertEqualsCanonicalizing($everyStatus, self::editorOptions($waterflow->body, $classicId), 'The classic editor offers every status on the waterflow chart (#51 classic grammar).');
    }

    public function testLegacyClassicTaskKeepsItsSavedParentedPickOffered(): void
    {
        $admin = $this->adminSession();
        $deptId = $this->createDepartment($admin, 'Legacy dept');
        $wfA = $this->createWorkflow($admin, 'Legacy workflow A', $deptId);
        $alphaId = $this->addWorkflowStatus($admin, $wfA, 'Alpha legacy status');
        $wfB = $this->createWorkflow($admin, 'Legacy workflow B', $deptId);
        $this->addWorkflowStatus($admin, $wfB, 'Gamma legacy status');
        // The legacy shape: a CLASSIC task holding a PARENTED status. #52
        // retired the workflow-less create, so the documented shape is built
        // through a scoped save whose workflow row is then stripped.
        $legacyId = $this->createTaskAt($admin, 'Legacy classic task', $wfA, $alphaId);
        $this->makeLegacyClassicAt($legacyId);
        $row = TestServer::pdo()->prepare('SELECT workflow_id, status_id FROM tasks WHERE id=?');
        $row->execute([$legacyId]);
        $legacy = $row->fetch() ?: [];
        $row->closeCursor();
        $this->assertNull($legacy['workflow_id'], 'The task stayed classic (no workflow).');
        $this->assertSame($alphaId, (int)$legacy['status_id'], 'The task holds the parented status.');

        $page = $admin->taskPage($legacyId);
        $options = self::editorOptions($page->body, $legacyId);
        // #51: the every-status bucket already carries the saved pick - the
        // append stays silent belt-and-braces, and no OTHER status is missing:
        // the legacy task sees the seed columns and both workflows' rows.
        $this->assertEqualsCanonicalizing(
            ['TODO', 'IN PROGRESS', 'DONE', 'Alpha legacy status', 'Gamma legacy status'],
            $options,
            'The legacy classic task keeps its saved pick offered inside the every-status bucket (#51 classic grammar).'
        );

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
        $legacyId = $this->createTaskAt($admin, 'Row-local legacy task', $wfA, $alphaId);
        $this->makeLegacyClassicAt($legacyId);
        $plainId = $this->createTaskAt($admin, 'Row-local classic task', $wfA, $alphaId);
        $this->makeLegacyClassicAt($plainId);

        $list = $admin->get('/?page=tasks&clear_search=1');
        $this->assertSame(200, $list->status);
        $legacyOptions = self::editorOptions($list->body, $legacyId);
        $plainOptions = self::editorOptions($list->body, $plainId);
        $this->assertContains('Alpha row-local status', $legacyOptions, 'The legacy row keeps its saved pick.');
        // #51: the classic bucket offers EVERY status, so the plain classic
        // row offers the workflow rows too - one shared every-status bucket,
        // no per-row append deciding what the other rows see.
        $this->assertContains('Alpha row-local status', $plainOptions, 'The plain classic row offers the workflow rows too - the shared bucket serves both rows.');
        $this->assertEqualsCanonicalizing(
            ['TODO', 'IN PROGRESS', 'DONE', 'Alpha row-local status'],
            $plainOptions,
            'The plain classic row offers exactly the every-status bucket.'
        );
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
        // The seed trio's owner workflow name for the #78 foreign labels.
        $seedName = (string)TestServer::pdo()->query('SELECT w.name FROM workflows w JOIN workflow_statuses ws ON ws.workflow_id=w.id WHERE ws.status_id=1')->fetchColumn();

        // The editor follows the #78 actor rule on every surface it wraps:
        // for the admin (or the task's creator) the scoped editor offers
        // EVERY status, the foreign ones labeled with their workflow - the
        // explicit cross-workflow move reaches the project page and the
        // waterflow chart too. The own-workflow statuses keep their bare
        // names; the classic TODO and the other workflow's status ride the
        // shared labeled list (one grammar, no per-surface divergence).
        $projectPage = $admin->get('/?page=project&id=' . $projectId);
        $this->assertSame(200, $projectPage->status);
        $this->assertEqualsCanonicalizing(
            ['Alpha pinned status', 'Beta pinned status', 'Gamma pinned status (Pinned workflow B)', 'TODO (' . $seedName . ')', 'IN PROGRESS (' . $seedName . ')', 'DONE (' . $seedName . ')'],
            self::editorOptions($projectPage->body, $scopedId),
            'The capable actor\'s editor offers the labeled every-status list on the project page.'
        );

        $waterflow = $admin->get('/?page=waterflow&clear_search=1');
        $this->assertSame(200, $waterflow->status);
        $this->assertEqualsCanonicalizing(
            ['Alpha pinned status', 'Beta pinned status', 'Gamma pinned status (Pinned workflow B)', 'TODO (' . $seedName . ')', 'IN PROGRESS (' . $seedName . ')', 'DONE (' . $seedName . ')'],
            self::editorOptions($waterflow->body, $scopedId),
            'The capable actor\'s editor offers the labeled every-status list on the waterflow chart.'
        );

        // A plain user keeps the exact #187 grammar on the same surfaces:
        // the scoped editor offers exactly its workflow, nothing foreign.
        $this->adminSession()->post('/?page=admin', [
            'action' => 'add_user', 'username' => 'pinneduser', 'display_name' => 'Pinned User',
            'password' => 'PinnedUserPass123', 'role' => 'user',
        ]);
        $mallory = new AppSession('pinneduser', 'PinnedUserPass123');
        $malloryPage = $mallory->get('/?page=project&id=' . $projectId);
        $this->assertSame(200, $malloryPage->status);
        $this->assertEqualsCanonicalizing(['Alpha pinned status', 'Beta pinned status'], self::editorOptions($malloryPage->body, $scopedId), 'The scoped editor offers exactly its workflow on the project page for a plain user.');
    }
}
