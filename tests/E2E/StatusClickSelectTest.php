<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use RuntimeException;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\HttpResponse;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #296: the status badge of a task is click-and-selectable on every
 * surface that shows ONE task's own status - the task list's Status column,
 * the task page's meta badge, the project page's task rows and the waterflow
 * blocks. The badge markup itself is untouched (the no-JS render keeps its
 * exact historical shape); the wrapper adds a hidden editor form whose
 * options follow the #187 guard: a workflow-scoped task gets exactly its
 * workflow's statuses; #306 narrows the classic task (no workflow) to the
 * classic board's own grammar - the parentless statuses, the same list the
 * quick change and the #295 scope chain render for the classic board - so a
 * quick pick can never move it into a different workflow's status column
 * (a legacy classic task holding a parented status keeps its saved pick
 * offered, the #295 safety). Picking submits the new set_task_status
 * action - the quick change's guards, transaction, audit and history shape
 * with nothing else touched (the assignees and updated_at stay, a refused or
 * no-op save writes nothing). The kanban column header is deliberately not a
 * picker (that badge belongs to the whole column, the drop is the kanban's
 * own status changer) and the archive stays read-only, so both surfaces keep
 * the plain badge.
 *
 * The suite covers: the wrapper shapes on all four surfaces (workflow-scoped
 * and classic option lists, the inert no-JS form), the guests-see-nothing
 * contract, the archived task's plain badge, the save path through the real
 * POST (status change, audit rows, untouched roster, same-page return) and
 * every refusal (invalid status, archived task, unchanged pick) plus the #78
 * capability split - the admin's foreign pick is the explicit cross-workflow
 * move and saves, a plain user's keeps the #187 refusal.
 */
final class StatusClickSelectTest extends E2eTestCase
{
    /** Creates a department through the real form and returns its id. */
    private function createDepartment(AppSession $session, string $name): int
    {
        $response = $session->post('/?page=department_new', [
            'action' => 'save_department', 'id' => '0', 'name' => $name, 'description' => 'Click-select fixture department.',
        ]);
        $this->assertSame(302, $response->status, 'The department saves. Body: ' . substr($response->body, 0, 400));
        $row = TestServer::pdo()->prepare('SELECT id FROM departments WHERE name=?');
        $row->execute([$name]);
        $id = $row->fetchColumn();
        $row->closeCursor(); // the #281 discipline: a held cursor blocks the next HTTP request's write
        $this->assertNotFalse($id, 'The department fixture row exists.');
        return (int)$id;
    }

    /** Creates a workflow filed under a department and returns its id. */
    private function createWorkflow(AppSession $session, string $name, int $departmentId): int
    {
        $response = $session->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'id' => '0', 'name' => $name,
            'description' => 'Click-select fixture workflow.', 'department_id' => (string)$departmentId,
        ]);
        $this->assertSame(302, $response->status, 'The workflow saves. Body: ' . substr($response->body, 0, 400));
        $row = TestServer::pdo()->prepare('SELECT id FROM workflows WHERE name=?');
        $row->execute([$name]);
        $id = $row->fetchColumn();
        $row->closeCursor(); // the #281 discipline: a held cursor blocks the next HTTP request's write
        $this->assertNotFalse($id, 'The workflow fixture row exists.');
        return (int)$id;
    }

    /** Adds a fresh status to a workflow through the model's own action (#268): a workflow-scoped task may only hold a status its workflow contains (#187). */
    private function addWorkflowStatus(AppSession $session, int $workflowId, string $name): int
    {
        $response = $session->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'create_workflow_status', 'id' => (string)$workflowId, 'name' => $name,
            'color' => '#6c757d', 'is_done' => '',
        ]);
        $this->assertSame(302, $response->status, 'The fresh status is created and joins the workflow. Body: ' . substr($response->body, 0, 400));
        $row = TestServer::pdo()->prepare('SELECT s.id FROM statuses s JOIN workflow_statuses ws ON ws.status_id=s.id WHERE s.name=? AND ws.workflow_id=?');
        $row->execute([$name, $workflowId]);
        $id = $row->fetchColumn();
        $row->closeCursor(); // the #281 discipline: a held cursor blocks the next HTTP request's write
        $this->assertNotFalse($id, 'The created status belongs to the workflow.');
        return (int)$id;
    }

    /** Creates a task (optionally scoped to a workflow and a project) and returns its id. */
    private function createTaskAt(AppSession $session, string $title, int $workflowId = 0, ?int $statusId = null, int $projectId = 0): int
    {
        // #52: a task always carries a workflow and a project - the 0
        // defaults resolve to the installer's bootstrap set (its workflow,
        // the start-default status of it, the General project).
        $boot = TestServer::pdo()->query(
            'SELECT (SELECT id FROM workflows ORDER BY id LIMIT 1) AS wf,'
            . ' (SELECT ws.status_id FROM workflow_statuses ws JOIN statuses s ON s.id = ws.status_id'
            . '   JOIN workflows w ON w.id = ws.workflow_id WHERE w.id = (SELECT id FROM workflows ORDER BY id LIMIT 1)'
            . '   ORDER BY s.is_default_start DESC, ws.sort_order, ws.status_id LIMIT 1) AS st,'
            . ' (SELECT id FROM projects ORDER BY id LIMIT 1) AS pr'
        )->fetch();
        $workflowId = $workflowId ?: (int)$boot['wf'];
        $projectId = $projectId ?: (int)$boot['pr'];
        if ($statusId === null) $statusId = (int)$boot['st'];
        $session->get('/?page=new');
        $response = $session->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => $title,
            'description' => 'Click-select fixture.', 'status_id' => (string)$statusId,
            'workflow_id' => (string)$workflowId, 'project_id' => (string)$projectId,
            'complexity' => '1', 'priority' => '1', 'parent_id' => '', 'assignees' => [],
        ]);
        $this->assertSame(302, $response->status, 'The fixture task saves. Body: ' . substr($response->body, 0, 500));
        if (!preg_match('/page=task&id=(\d+)/', (string)$response->header('location'), $m)) {
            $this->fail('Task creation did not redirect to the task page.');
        }
        return (int)$m[1];
    }

    /** The editor substring of one wrapper: everything from the wrapper opening to its closing divs. */
    private static function editorOf(string $html, int $taskId): string
    {
        if (!preg_match('/<div class="tb-status-click" data-tb-status-click data-tb-status-task="' . $taskId . '">.*?<\/div><\/div>/s', $html, $m)) {
            throw new RuntimeException('No click-select wrapper rendered for task #' . $taskId . '.');
        }
        return $m[0];
    }

    /** The current status_id and updated_at of one task, for the untouched-columns pins. */
    private function taskRow(int $id): array
    {
        $row = TestServer::pdo()->prepare('SELECT status_id, workflow_id, updated_at FROM tasks WHERE id=?');
        $row->execute([$id]);
        $data = $row->fetch() ?: [];
        $row->closeCursor(); // the #281 discipline: a held cursor blocks the next HTTP request's write
        return $data;
    }

    public function testTaskListWrapsTheBadgeWithWorkflowScopedAndClassicOptions(): void
    {
        $admin = $this->adminSession();
        $deptId = $this->createDepartment($admin, 'Click-select dept');
        $wfA = $this->createWorkflow($admin, 'Click-select workflow A', $deptId);
        $statusA = $this->addWorkflowStatus($admin, $wfA, 'Alpha status A');
        $this->addWorkflowStatus($admin, $wfA, 'Beta status A');
        $wfB = $this->createWorkflow($admin, 'Click-select workflow B', $deptId);
        $statusB = $this->addWorkflowStatus($admin, $wfB, 'Gamma status B');
        $scopedId = $this->createTaskAt($admin, 'Scoped click-select task', $wfA, $statusA);
        // #52 retired the workflow-less create: the helper's 0 default resolves
        // to the bootstrap set, so the legacy classic shape is built by
        // stripping the workflow row in the catalog after a bootstrap save.
        $classicId = $this->createTaskAt($admin, 'Classic click-select task');
        TestServer::pdo()->exec('UPDATE tasks SET workflow_id=NULL WHERE id=' . $classicId);

        $list = $admin->get('/?page=tasks&clear_search=1');
        $this->assertSame(200, $list->status);

        // Both rows render the wrapper with the inert editor inside.
        $scoped = self::editorOf($list->body, $scopedId);
        $classic = self::editorOf($list->body, $classicId);
        $this->assertStringContainsString('name="action" value="set_task_status"', $scoped, 'The editor carries the new action.');
        $this->assertStringContainsString('name="csrf"', $scoped, 'The editor carries the CSRF field like every POST.');
        $this->assertStringContainsString('hidden', $scoped, 'The editor renders hidden.');
        $this->assertStringNotContainsString('<button', $scoped, 'No submit control of its own: without JS nothing can fire.');
        // The editor is deliberately NOT a <form> element: the task list's rows
        // render inside the bulk form, and the HTML parser drops a nested
        // <form> tag outright (its children become stray siblings) - a
        // form-based editor looked right in every source-level pin and had no
        // form to submit in the parsed DOM of the list. The pin keeps the
        // parser-safety rule.
        $this->assertStringNotContainsString('<form', $scoped, 'The editor is a div, never a nested form (the bulk form wraps the rows).');
        $this->assertStringContainsString('<div class="tb-status-click-editor" data-tb-status-editor hidden>', $scoped);

        // The #187 option discipline: the scoped task's picker offers exactly
        // its workflow's statuses; the other workflow's status is not there.
        $this->assertStringContainsString('>Alpha status A</option>', $scoped);
        $this->assertStringContainsString('>Beta status A</option>', $scoped);
        $this->assertStringNotContainsString('>Gamma status B</option>', $scoped);
        $this->assertStringNotContainsString('>TODO</option>', $scoped, 'A workflow-scoped task cannot hold a classic status.');
        // #51 re-cut (the pin's intent, documented): the classic task's picker
        // follows the classic board's grammar. #306 scoped it to the
        // parentless statuses of its day; #51 retires the parentless bucket
        // (a status always belongs to a workflow), so a classic task is
        // offered EVERY status - the same rule the #187 guard enforces for
        // unscoped tasks server-side and the #305 create form states for the
        // classic pick.
        $this->assertStringContainsString('>TODO</option>', $classic);
        $this->assertStringContainsString('>IN PROGRESS</option>', $classic);
        $this->assertStringContainsString('>DONE</option>', $classic);
        $this->assertStringContainsString('>Alpha status A</option>', $classic, 'A classic task is offered every status (#51 classic grammar).');
        $this->assertStringContainsString('>Gamma status B</option>', $classic, 'A classic task is offered every status (#51 classic grammar).');

        // The badge itself stays the historical markup inside the wrapper (the
        // no-JS render is untouched) and the picker shapes are all present.
        $this->assertStringContainsString('<div class="tb-status-click" data-tb-status-click data-tb-status-task="' . $scopedId . '"><span class="badge', $scoped);
        $this->assertStringContainsString('data-tb-status-search', $scoped);
        $this->assertStringContainsString('data-tb-status-list', $scoped);
        $this->assertStringContainsString('data-tb-status-options', $scoped);
        // The current status preselects itself in the value holder.
        $this->assertMatchesRegularExpression('/<option value="' . $statusA . '"[^>]* selected>/', $scoped);

        // The one style + script pair rides the page footer exactly once.
        $this->assertSame(1, substr_count($list->body, 'Task #296: every [data-tb-status-click] wrapper'), 'The delegated script renders once per page.');
        $this->assertSame(1, substr_count($list->body, '.tb-status-click{display:inline-block'), 'The page-scoped style renders once per page.');
    }

    public function testTaskPageWrapsAndArchivedStaysPlain(): void
    {
        $admin = $this->adminSession();
        $taskId = $this->createTaskAt($admin, 'Task page click-select');

        $page = $admin->taskPage($taskId);
        $editor = self::editorOf($page->body, $taskId);
        $this->assertStringContainsString('name="action" value="set_task_status"', $editor);
        $this->assertStringContainsString('>TODO</option>', $editor, 'A classic task offers the classic board\'s own statuses on the task page too (#306).');

        // The archive is read-only: the badge stays a badge, no wrapper renders.
        // The pin uses the wrapper's own task marker - the footer script mentions
        // data-tb-status-click on every page, but only the wrapper names the task.
        $archive = $admin->post('/?page=task&id=' . $taskId, ['action' => 'archive_task', 'id' => (string)$taskId]);
        $this->assertSame(302, $archive->status);
        $archived = $admin->taskPage($taskId);
        $this->assertStringNotContainsString('data-tb-status-task="' . $taskId . '"', $archived->body, 'The archived task page renders no editor.');
        $this->assertStringContainsString('<span class="badge', $archived->body, 'The status badge itself still renders.');
        $this->assertStringContainsString('Archived', $archived->body);
    }

    public function testGuestsAreLoginWalledSoNoEditorEverRendersForThem(): void
    {
        $admin = $this->adminSession();
        $taskId = $this->createTaskAt($admin, 'Guest click-select task');
        $guest = new AppSession(); // no login

        // The board is login-guarded: every task surface answers a guest with
        // the sign-in redirect, so no editor form (and no CSRF-bearing POST
        // surface) can ever reach an anonymous visitor.
        $page = $guest->get('/?page=task&id=' . $taskId);
        $this->assertSame(302, $page->status, 'A guest is redirected away from the task page.');
        $this->assertSame('?page=login', (string)$page->header('location'));

        $list = $guest->get('/?page=tasks&clear_search=1');
        $this->assertSame(302, $list->status, 'A guest is redirected away from the task list.');

        // The waterflow chart (the one surface a guest's redirect came through)
        // is guarded the same way.
        $waterflow = $guest->get('/?page=waterflow');
        $this->assertSame(302, $waterflow->status);
    }

    public function testProjectAndWaterflowRenderTheEditor(): void
    {
        $admin = $this->adminSession();
        $response = $admin->post('/?page=project_new', [
            'action' => 'save_project', 'id' => '0', 'name' => 'Click-select project',
            'description' => 'Click-select fixture project.', 'status_id' => '1', 'assignees' => [],
        ]);
        $this->assertSame(302, $response->status, 'The project fixture saves. Body: ' . substr($response->body, 0, 400));
        $row = TestServer::pdo()->prepare('SELECT id FROM projects WHERE name=?');
        $row->execute(['Click-select project']);
        $projectId = (int)$row->fetchColumn();
        $row->closeCursor(); // the #281 discipline: this cursor would sit open across the next HTTP request and deadlock it

        $taskId = $this->createTaskAt($admin, 'Project click-select task', 0, null, $projectId);

        $projectPage = $admin->get('/?page=project&id=' . $projectId);
        $editor = self::editorOf($projectPage->body, $taskId);
        $this->assertStringContainsString('name="action" value="set_task_status"', $editor, 'The project page task rows carry the editor.');

        $waterflow = $admin->get('/?page=waterflow');
        $waterEditor = self::editorOf($waterflow->body, $taskId);
        $this->assertStringContainsString('name="action" value="set_task_status"', $waterEditor, 'The waterflow blocks carry the editor.');
    }

    public function testSetTaskStatusChangesStatusWithTheFullAudit(): void
    {
        $admin = $this->adminSession();
        // #52: a task always carries a workflow, and the #187 guard holds on
        // every path - the picked status rides the task's own (bootstrap)
        // workflow instead of a foreign one.
        $wf = (int)TestServer::pdo()->query('SELECT id FROM workflows ORDER BY id LIMIT 1')->fetchColumn();
        $statusA = $this->addWorkflowStatus($admin, $wf, 'Save status alpha');
        $taskId = $this->createTaskAt($admin, 'Save path task');

        $before = $this->taskRow($taskId);
        $historyBefore = (int)TestServer::pdo()->query('SELECT COUNT(*) FROM task_history WHERE task_id=' . $taskId)->fetchColumn();

        // The editor form posts to the current URL (no action attribute), so the
        // return lands exactly where the badge was clicked (#175's contract).
        $response = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_status', 'id' => (string)$taskId, 'status_id' => (string)$statusA,
        ]);
        $this->assertSame(302, $response->status, 'The save follows the redirect contract. Body: ' . substr($response->body, 0, 400) . ' ...FLASH: ' . (preg_match('/alert-danger[^>]*>([^<]*)/', $response->body, $mm) ? $mm[1] : '(none found)'));
        $this->assertSame('/?page=task&id=' . $taskId, (string)$response->header('location'), 'The pick returns to the page the badge was on (the editor posts to the current URL, so the REQUEST_URI return keeps it).');

        $after = $admin->taskPage($taskId);
        $this->assertStringContainsString('Status updated.', $after->body, 'The flash names the change like the quick change does.');

        // The database moved, and ONLY the status did.
        $row = $this->taskRow($taskId);
        $this->assertSame($statusA, (int)$row['status_id'], 'The task holds the picked status.');
        $this->assertSame((string)$before['updated_at'], (string)$row['updated_at'], 'A status-only change does not bump updated_at (the #153 contract).');

        // The audit: the same event sentence and the same field row the quick
        // change writes, one comment-free save.
        $event = TestServer::pdo()->prepare("SELECT details FROM task_history WHERE task_id=? AND event='Task updated' ORDER BY id DESC LIMIT 1");
        $event->execute([$taskId]);
        $eventDetails = (string)$event->fetchColumn();
        $event->closeCursor();
        $this->assertStringContainsString('Status changed from "TODO" to "Save status alpha"', $eventDetails, 'The event sentence matches the quick change shape.');
        $field = TestServer::pdo()->prepare("SELECT old_value, new_value FROM task_history WHERE task_id=? AND field='status' ORDER BY id DESC LIMIT 1");
        $field->execute([$taskId]);
        $fieldRow = $field->fetch();
        $field->closeCursor();
        $this->assertNotFalse($fieldRow, 'The field-level audit row exists.');
        $this->assertSame('TODO', $fieldRow['old_value']);
        $this->assertSame('Save status alpha', $fieldRow['new_value']);
        $comments = TestServer::pdo()->prepare('SELECT COUNT(*) FROM comments WHERE task_id=?');
        $comments->execute([$taskId]);
        $commentCount = (int)$comments->fetchColumn();
        $comments->closeCursor();
        $this->assertSame(0, $commentCount, 'A status-only pick writes no comment.');
        $historyAfter = (int)TestServer::pdo()->query('SELECT COUNT(*) FROM task_history WHERE task_id=' . $taskId)->fetchColumn();
        $this->assertSame($historyBefore + 2, $historyAfter, 'Exactly the event row and the field row are added.');
    }

    public function testSetTaskStatusFollowsTheCrossWorkflowCapability(): void
    {
        $admin = $this->adminSession();
        $deptId = $this->createDepartment($admin, 'Guard dept');
        $wfA = $this->createWorkflow($admin, 'Guard workflow A', $deptId);
        $statusA = $this->addWorkflowStatus($admin, $wfA, 'Guard status A');
        $wfB = $this->createWorkflow($admin, 'Guard workflow B', $deptId);
        $statusB = $this->addWorkflowStatus($admin, $wfB, 'Guard status B');
        $taskId = $this->createTaskAt($admin, 'Guarded task', $wfA, $statusA);

        // #78 re-cut: for the admin the foreign pick is the explicit
        // cross-workflow move - it saves, the task keeps its workflow.
        $response = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_status', 'id' => (string)$taskId, 'status_id' => (string)$statusB,
        ]);
        $this->assertSame(302, $response->status, 'The admin\'s cross-workflow pick saves (the #78 move). Body: ' . substr($response->body, 0, 400));
        $this->assertSame($statusB, (int)$this->taskRow($taskId)['status_id'], 'The pick landed on the foreign status.');

        // A plain non-admin non-creator keeps the #187 refusal.
        $this->adminSession()->post('/?page=admin', [
            'action' => 'add_user', 'username' => 'guarduser', 'display_name' => 'Guard User',
            'password' => 'GuardUserPass12345', 'role' => 'user',
        ]);
        $plain = new AppSession('guarduser', 'GuardUserPass12345');
        $refused = $plain->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_status', 'id' => (string)$taskId, 'status_id' => (string)$statusB,
        ]);
        $this->assertSame(200, $refused->status, 'A refusal renders the page with the message.');
        // The message renders through h(), so the apostrophe is escaped - the
        // pin stops before it (the WorkflowsTest #187 idiom).
        $this->assertTrue($refused->contains('does not belong to the task'));
        $this->assertSame($statusB, (int)$this->taskRow($taskId)['status_id'], 'A refused pick writes nothing.');
    }

    public function testSetTaskStatusRefusesInvalidAndArchived(): void
    {
        $admin = $this->adminSession();
        $taskId = $this->createTaskAt($admin, 'Refusal task');

        $invalid = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_status', 'id' => (string)$taskId, 'status_id' => '99999',
        ]);
        $this->assertSame(200, $invalid->status);
        $this->assertStringContainsString('Choose a valid status.', $invalid->body, 'An unknown status is refused with the quick change\'s exact message.');

        $archived = $admin->post('/?page=task&id=' . $taskId, ['action' => 'archive_task', 'id' => (string)$taskId]);
        $this->assertSame(302, $archived->status);
        $frozen = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_status', 'id' => (string)$taskId, 'status_id' => '2',
        ]);
        $this->assertSame(200, $frozen->status);
        $this->assertStringContainsString('This task is archived and read-only.', $frozen->body, 'The archive stays read-only behind the POST too.');
    }

    public function testUnchangedPickIsTheNoOp(): void
    {
        $admin = $this->adminSession();
        $taskId = $this->createTaskAt($admin, 'No-op task');
        $before = $this->taskRow($taskId);
        $historyBefore = (int)TestServer::pdo()->query('SELECT COUNT(*) FROM task_history WHERE task_id=' . $taskId)->fetchColumn();

        $response = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_status', 'id' => (string)$taskId, 'status_id' => (string)$before['status_id'],
        ]);
        $this->assertSame(302, $response->status);
        $page = $admin->taskPage($taskId);
        $this->assertStringContainsString('Nothing changed.', $page->body, 'The #170 no-op message.');
        $this->assertSame((string)$before['status_id'], (string)$this->taskRow($taskId)['status_id']);
        $historyAfter = (int)TestServer::pdo()->query('SELECT COUNT(*) FROM task_history WHERE task_id=' . $taskId)->fetchColumn();
        $this->assertSame($historyBefore, $historyAfter, 'A no-op save writes no history rows.');
    }

    public function testAFreshWorkflowWithoutStatusesStaysPlain(): void
    {
        $admin = $this->adminSession();
        $deptId = $this->createDepartment($admin, 'Empty dept');
        $wf = $this->createWorkflow($admin, 'Empty workflow', $deptId);
        $status = $this->addWorkflowStatus($admin, $wf, 'Doomed status');
        $taskId = $this->createTaskAt($admin, 'Empty workflow task', $wf, $status);

        // A workflow that lost every status offers nothing to pick - the task
        // holds a status no workflow contains anymore, the picker would be an
        // empty list, so the plain badge renders instead. Crafted directly in
        // the database: the real forms can never detach a used status.
        TestServer::pdo()->exec('DELETE FROM workflow_statuses WHERE workflow_id=' . $wf);

        $list = $admin->get('/?page=tasks&clear_search=1');
        $this->assertStringNotContainsString('data-tb-status-task="' . $taskId . '"', $list->body, 'No editor renders for a statusless workflow task.');
        $taskPage = $admin->taskPage($taskId);
        $this->assertStringNotContainsString('data-tb-status-task="' . $taskId . '"', $taskPage->body, 'The task page falls back to the plain badge too.');
    }
}
