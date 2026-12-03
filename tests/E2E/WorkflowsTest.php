<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #187: Workflows - a named kanban definition. A workflow carries its
 * own ordered subset of the board's statuses; the kanban page renders one
 * workflow's board at a time (the required picker BEFORE the board), and a
 * task records WHICH workflow's status it holds: the task form's Workflow
 * field narrows the status list, and the save, the quick change and the
 * kanban drop all refuse a status the task's workflow does not contain.
 *
 * The suite covers: the CRUD list (search + pagination engine), the status
 * membership management (add / remove / reorder), the workflow-qualified
 * status guards on every path that sets a status, the kanban workflow board
 * and the un-scoping semantics of deleting a workflow.
 */
final class WorkflowsTest extends E2eTestCase
{
    /** Creates a workflow through the real form and returns its id. */
    private function createWorkflow(AppSession $session, string $name, string $description = 'A kanban definition.'): int
    {
        $session->get('/?page=workflow_new');
        $response = $session->post('/?page=workflow_new', [
            'action' => 'save_workflow',
            'id' => '0',
            'name' => $name,
            'description' => $description,
        ]);
        $this->assertSame(302, $response->status, 'Workflow creation should redirect to its edit page.');
        $row = TestServer::pdo()->prepare('SELECT id FROM workflows WHERE name=?');
        $row->execute([$name]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The workflow should have been stored.');
        return (int)$id;
    }

    /** Adds one status to a workflow through the edit page's action. */
    private function addStatus(AppSession $session, int $workflowId, int $statusId): void
    {
        $session->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'add_workflow_status',
            'id' => (string)$workflowId,
            'status_id' => (string)$statusId,
        ]);
    }

    /** The status ids of a workflow, in the workflow's own order. */
    private function statusOrder(int $workflowId): array
    {
        $rows = TestServer::pdo()->prepare('SELECT status_id FROM workflow_statuses WHERE workflow_id=? ORDER BY sort_order, status_id');
        $rows->execute([$workflowId]);
        return array_map('intval', $rows->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Creates a task scoped to a workflow through the real task form. */
    private function createScopedTask(AppSession $session, string $title, int $workflowId, int $statusId): int
    {
        $session->get('/?page=new');
        $response = $session->post('/?page=new', [
            'action' => 'save_task',
            'id' => '0',
            'title' => $title,
            'description' => 'Created by the test suite',
            'status_id' => (string)$statusId,
            'workflow_id' => (string)$workflowId,
            'complexity' => '1',
            'priority' => '1',
            'parent_id' => '',
            'assignees' => [],
        ]);
        $this->assertSame(302, $response->status, 'A workflow-scoped task saves through the real form. Body: ' . substr($response->body, 0, 800));
        return (int)TestServer::pdo()->query('SELECT MAX(id) FROM tasks')->fetchColumn();
    }

    /** Creates a plain (non-admin) user through the real users page and returns their session. */
    private function plainUserSession(AppSession $admin, string $name = 'worker'): AppSession
    {
        $password = 'WorkerPass1234';
        $admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => $name,
            'display_name' => ucfirst($name),
            'password' => $password,
            'role' => 'user',
        ]);
        return new AppSession($name, $password);
    }

    public function test_workflow_crud_lifecycle(): void
    {
        $admin = $this->adminSession();

        // Create: the redirect lands on the workflow's own edit page.
        $id = $this->createWorkflow($admin, 'Feature flow', 'From idea to shipped feature.');
        $list = $admin->get('/?page=workflows');
        $this->assertSame(200, $list->status);
        $this->assertTrue($list->contains('Feature flow'), 'The list shows the workflow.');
        $this->assertTrue($list->contains('From idea to shipped feature.'));

        // Edit: rename + rewrite the description.
        $editPage = $admin->get('/?page=workflow_edit&id=' . $id);
        $this->assertSame(200, $editPage->status);
        $this->assertTrue($editPage->contains('Feature flow'));
        $this->assertFalse($editPage->contains('Add a status to the workflow'), '#319: the attach form is gone - the membership surfaces are the create-status form and the status edit page\'s parent-workflow picker.');
        $renamed = $admin->post('/?page=workflow_edit&id=' . $id, [
            'action' => 'save_workflow',
            'id' => (string)$id,
            'name' => 'Feature flow v2',
            'description' => 'Updated description.',
        ]);
        $this->assertSame(302, $renamed->status);
        $row = TestServer::pdo()->query('SELECT name, description FROM workflows WHERE id=' . $id)->fetch();
        $this->assertSame('Feature flow v2', $row['name']);
        $this->assertSame('Updated description.', $row['description']);

        // The name is unique: a second workflow with the same name is refused.
        $dup = $admin->post('/?page=workflow_new', ['action' => 'save_workflow', 'id' => '0', 'name' => 'Feature flow v2', 'description' => '']);
        $this->assertSame(200, $dup->status);
        $this->assertTrue($dup->contains('already exists'), 'The duplicate name is refused with a friendly message.');

        // Delete: the workflow disappears, the tasks keep their statuses.
        $delete = $admin->post('/?page=workflows', ['action' => 'delete_workflow', 'id' => (string)$id]);
        $this->assertSame(302, $delete->status);
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM workflows WHERE id=' . $id)->fetchColumn());
        $this->assertTrue($admin->get('/?page=workflows')->contains('Workflow deleted.'));
    }

    public function test_workflow_list_searches_name_and_description(): void
    {
        $admin = $this->adminSession();
        $this->createWorkflow($admin, 'Release flow', 'Everything a release needs.');
        $this->createWorkflow($admin, 'Chore flow', 'Small maintenance work.');

        $hit = $admin->get('/?page=workflows&q=release');
        $this->assertTrue($hit->contains('Release flow'));
        $this->assertFalse($hit->contains('Chore flow'), 'The search filters the list.');

        // The description is searched too.
        $descHit = $admin->get('/?page=workflows&q=maintenance%20work');
        $this->assertTrue($descHit->contains('Chore flow'));
        $wild = $admin->get('/?page=workflows&q=%25');
        $this->assertFalse($wild->contains('Release flow'), 'A bare % must not match everything.');

        // An empty search shows both again (the Clear link's target).
        $all = $admin->get('/?page=workflows');
        $this->assertTrue($all->contains('Release flow') && $all->contains('Chore flow'));
    }

    public function test_the_workflow_list_renders_the_status_badges_with_their_stored_colours(): void
    {
        // #216: the list's "Kanban statuses" cell was the last surface still
        // rendering the hard-coded light badge; it now goes through the same
        // tb_status_badge helper as every other status badge of the board,
        // so a stored colour shows on the list too and a cleared one falls
        // back to the built-in look.
        $admin = $this->adminSession();

        // The colour is stored through the real statuses form (the #42 contract).
        $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => '1',
            'name' => 'TODO', 'sort_order' => '1', 'color' => '#0D6EFD',
        ]);

        $wf = $this->createWorkflow($admin, 'Coloured list flow');
        $this->addStatus($admin, $wf, 1); // TODO - carries the stored colour
        $this->addStatus($admin, $wf, 3); // DONE - keeps the default look

        $list = $admin->get('/?page=workflows');
        $this->assertSame(200, $list->status);
        $this->assertTrue($list->contains('Coloured list flow'), 'The workflow renders on the list.');

        // Dark fill: white text for readability, the exact markup the task
        // list and the kanban columns render for the same status.
        $this->assertStringContainsString(
            '<span class="badge border" style="background-color:#0d6efd;color:#ffffff">TODO</span>',
            $list->body,
            'The coloured status shows its stored colour in the list\'s statuses cell.'
        );
        $this->assertStringNotContainsString(
            'text-bg-light border">TODO',
            $list->body,
            'The coloured status no longer renders the hard-coded light badge.'
        );

        // #230: a status without a stored colour follows the configured default
        $this->assertStringContainsString(
            '<span class="badge border" style="background-color:#6c757d;color:#ffffff">DONE</span>',
            $list->body,
            'The uncoloured status renders the #230 default-colour badge - gray on a fresh board.'
        );

        // Clearing the colour ("Default colour" checkbox) restores the light
        // badge on the list - the helper's fallback path, pinned here.
        $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => '1',
            'name' => 'TODO', 'sort_order' => '1', 'color' => '#0D6EFD', 'color_default' => '1',
        ]);
        $cleared = $admin->get('/?page=workflows');
        $this->assertStringContainsString(
            '<span class="badge border" style="background-color:#6c757d;color:#ffffff">TODO</span>',
            $cleared->body,
            'The cleared colour falls back to the #230 default-colour badge.'
        );
    }

    public function test_workflow_edit_manages_add_remove_and_reorder(): void
    {
        $admin = $this->adminSession();
        $id = $this->createWorkflow($admin, 'Order test flow');

        // Add three statuses: they join last, sort_order 1..3.
        $this->addStatus($admin, $id, 2); // IN PROGRESS
        $this->addStatus($admin, $id, 1); // TODO
        $this->addStatus($admin, $id, 3); // DONE
        $this->assertSame([2, 1, 3], $this->statusOrder($id), 'Each added status appends at the end.');

        // The same status twice is refused (the PK backs the friendly error).
        $dup = $admin->post('/?page=workflow_edit&id=' . $id, [
            'action' => 'add_workflow_status', 'id' => (string)$id, 'status_id' => '1',
        ]);
        $this->assertTrue($dup->contains('already in the workflow'));

        // Reorder: TODO (position 2) moves up to the head of the board.
        $admin->post('/?page=workflow_edit&id=' . $id, [
            'action' => 'move_workflow_status', 'id' => (string)$id, 'status_id' => '1', 'dir' => 'up',
        ]);
        $this->assertSame([1, 2, 3], $this->statusOrder($id));

        // Moving the first row up keeps everything where it was (friendly no-op).
        $admin->post('/?page=workflow_edit&id=' . $id, [
            'action' => 'move_workflow_status', 'id' => (string)$id, 'status_id' => '1', 'dir' => 'up',
        ]);
        $this->assertSame([1, 2, 3], $this->statusOrder($id));

        // Remove TODO: the remaining rows renumber 1..N without gaps.
        $admin->post('/?page=workflow_edit&id=' . $id, [
            'action' => 'remove_workflow_status', 'id' => (string)$id, 'status_id' => '1',
        ]);
        $this->assertSame([2, 3], $this->statusOrder($id));
        $orders = TestServer::pdo()->prepare('SELECT sort_order FROM workflow_statuses WHERE workflow_id=? ORDER BY sort_order');
        $orders->execute([$id]);
        $this->assertSame([1, 2], array_map('intval', $orders->fetchAll(PDO::FETCH_COLUMN)), 'The removal leaves a gapless 1..N order.');

        // An unknown status id is refused by the add action.
        $bad = $admin->post('/?page=workflow_edit&id=' . $id, [
            'action' => 'add_workflow_status', 'id' => (string)$id, 'status_id' => '999',
        ]);
        $this->assertTrue($bad->contains('Choose a valid status.'));
    }

    public function test_the_workflow_edit_page_creates_a_status_on_the_spot(): void
    {
        $admin = $this->adminSession();
        $id = $this->createWorkflow($admin, 'Create-on-spot flow');
        $before = (int)TestServer::pdo()->query('SELECT COUNT(*) FROM statuses')->fetchColumn();

        $page = $admin->get('/?page=workflow_edit&id=' . $id);
        $this->assertTrue($page->contains('wf-new-status-name'), 'The admin sees the create-status form.');
        $this->assertTrue($page->contains('Create status'), 'The create button renders.');

        $response = $admin->post('/?page=workflow_edit&id=' . $id, [
            'action' => 'create_workflow_status', 'id' => (string)$id,
            'name' => 'Waiting QA', 'color' => '#123456', 'is_done' => '1',
        ]);
        $this->assertSame(302, $response->status, 'The create redirects back to the workflow edit page.');
        $follow = $admin->get('/?page=workflow_edit&id=' . $id);
        $this->assertTrue($follow->contains('Status created and added to the workflow.'));
        $this->assertTrue($follow->contains('Waiting QA'), 'The created status renders in the kanban statuses list.');

        // A full global row: the statuses page owns it (name, colour, done).
        // The statement is closed immediately (closeCursor) - an unbuffered
        // SELECT left open would hold the SQLite read lock and stall the
        // next HTTP request's writes (the helpers.php unbuffered note).
        $row = TestServer::pdo()->prepare('SELECT id, is_done, color FROM statuses WHERE name=?');
        $row->execute(['Waiting QA']);
        $created = $row->fetch(PDO::FETCH_ASSOC);
        $row->closeCursor();
        $this->assertNotFalse($created, 'The created status is a global statuses row.');
        $createdId = (int)$created['id'];
        $this->assertSame(1, (int)$created['is_done'], 'The treat-as-completed flag rides the form.');
        $this->assertSame('#123456', strtolower((string)$created['color']), 'The colour rides the form.');
        $this->assertSame($before + 1, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM statuses')->fetchColumn(), 'Exactly one status was created.');

        // It joined this workflow's kanban at the last position.
        $this->assertSame([$createdId], $this->statusOrder($id), 'The created status is the workflow\'s only column so far.');

        // #268 (one workflow per status): the created row is a global status
        // row the statuses page owns, but it now serves THIS workflow only -
        // another workflow attaching the same row is refused with the
        // friendly error naming the owner (a workflow wanting the same label
        // creates its own status).
        $second = $this->createWorkflow($admin, 'Second flow');
        $attach = $admin->post('/?page=workflow_edit&id=' . $second, [
            'action' => 'add_workflow_status', 'id' => (string)$second, 'status_id' => (string)$createdId,
        ]);
        $this->assertSame(200, $attach->status, 'The cross-workflow attach is refused (#268).');
        $this->assertTrue($attach->contains('already belongs to workflow'), 'The refusal names the situation.');
        $this->assertSame([], $this->statusOrder($second), 'The second workflow gains no membership.');
        $this->assertSame([$createdId], $this->statusOrder($id), 'The owner workflow keeps the status.');
    }

    public function test_the_create_status_button_stays_admin_only(): void
    {
        $admin = $this->adminSession();
        $worker = $this->plainUserSession($admin, 'flowcreator');
        // A non-admin workflow creator can manage their own workflow's
        // membership - but global statuses stay an admin resource.
        $wf = $this->createWorkflow($worker, 'Worker owned flow');
        $before = (int)TestServer::pdo()->query('SELECT COUNT(*) FROM statuses')->fetchColumn();

        $page = $worker->get('/?page=workflow_edit&id=' . $wf);
        $this->assertFalse($page->contains('wf-new-status-name'), 'The create-status form is admin-only.');
        $this->assertFalse($page->contains('Add a status to the workflow'), '#319: the attach form is gone for creators too - a non-admin creator has no membership form on this page (flagged on the task; the add_workflow_status action stays server-side and permission-gated for scripted flows).');

        // The same workflow, viewed by an administrator: the form IS there,
        // so the absence above is the permission gate, not a missing feature.
        $adminPage = $admin->get('/?page=workflow_edit&id=' . $wf);
        $this->assertTrue($adminPage->contains('wf-new-status-name'), 'The admin sees the create-status form on the same workflow.');

        $post = $worker->post('/?page=workflow_edit&id=' . $wf, [
            'action' => 'create_workflow_status', 'id' => (string)$wf, 'name' => 'Sneaky',
        ]);
        $this->assertFalse($post->contains('Status created and added to the workflow.'), 'No creation flash for a non-admin.');
        $this->assertSame($before, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM statuses')->fetchColumn(), 'The refused request created nothing.');
        $this->assertSame(1, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM workflows WHERE id=' . $wf)->fetchColumn(), 'The workflow itself is untouched.');
    }

    public function test_the_workflow_create_status_action_validates_like_the_statuses_page(): void
    {
        $admin = $this->adminSession();
        $id = $this->createWorkflow($admin, 'Validated flow');
        $before = (int)TestServer::pdo()->query('SELECT COUNT(*) FROM statuses')->fetchColumn();

        // #294: the duplicate rule is PER WORKFLOW (#269, as corrected on the
        // task: "Multiple status can exists with the same name but not int the
        // same workflow"). The parentless board TODO no longer blocks this
        // workflow's own fresh row - that cross-workflow refusal was exactly
        // the bug the task reports.
        $crossWf = $admin->post('/?page=workflow_edit&id=' . $id, [
            'action' => 'create_workflow_status', 'id' => (string)$id, 'name' => 'TODO',
        ]);
        // A legal create REDIRECTS (302) - the flash rides the next GET, the
        // refused saves render their banner in place, exactly like #170.
        $this->assertSame(302, $crossWf->status, 'The legal cross-workflow create redirects.');
        $crossPage = $admin->get('/?page=workflow_edit&id=' . $id);
        $this->assertTrue($crossPage->contains('Status created and added to the workflow.'), 'A name another workflow holds is no conflict - the workflow gets its own row.');
        $this->assertSame($before + 1, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM statuses')->fetchColumn(), 'The legal cross-workflow create wrote its row.');

        // The SAME workflow holding the name already refuses a second one.
        $dup = $admin->post('/?page=workflow_edit&id=' . $id, [
            'action' => 'create_workflow_status', 'id' => (string)$id, 'name' => 'TODO',
        ]);
        $this->assertTrue($dup->contains('A status with this name already exists in this workflow.'), 'The per-workflow duplicate rule applies within the workflow.');

        $empty = $admin->post('/?page=workflow_edit&id=' . $id, [
            'action' => 'create_workflow_status', 'id' => (string)$id, 'name' => '   ',
        ]);
        $this->assertTrue($empty->contains('Status name is required.'));

        // A name beyond the 40-character budget is refused too.
        $long = $admin->post('/?page=workflow_edit&id=' . $id, [
            'action' => 'create_workflow_status', 'id' => (string)$id, 'name' => str_repeat('x', 41),
        ]);
        $this->assertTrue($long->contains('Status name must be 40 characters or fewer.'));

        $this->assertSame($before + 1, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM statuses')->fetchColumn(), 'The refused requests created no rows beyond the one legal create.');
        $this->assertCount(1, $this->statusOrder($id), 'The workflow holds exactly the one legally created column.');
    }

    public function test_the_workflow_status_guards_cover_save_quick_change_and_kanban_drop(): void
    {
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Guarded flow');
        $this->addStatus($admin, $wf, 1); // TODO
        $this->addStatus($admin, $wf, 2); // IN PROGRESS - DONE (3) stays OUT.

        // A task scoped to the workflow with one of its statuses saves fine.
        $taskId = $this->createScopedTask($admin, 'Scoped task', $wf, 1);
        $row = TestServer::pdo()->query('SELECT workflow_id, status_id FROM tasks WHERE id=' . $taskId)->fetch();
        $this->assertSame($wf, (int)$row['workflow_id']);

        // The edit form preselects the workflow and marks the options' membership.
        $editPage = $admin->get('/?page=edit&id=' . $taskId);
        $this->assertTrue($editPage->contains('data-tb-workflow-select'), 'The workflow select is on the form.');
        $this->assertTrue($editPage->contains('data-tb-status-for-workflow'), 'The status select is the narrowing target.');
        $this->assertTrue($editPage->contains('data-wf="1"'), 'The IN-workflow statuses carry their membership (workflow 1 holds both).');
        $this->assertTrue($editPage->contains('value="3" data-wf=""'), 'DONE (not a member) carries no membership.');
        $this->assertTrue($editPage->contains('Guarded flow'), 'The task\'s workflow is preselected.');

        // Editing the scoped task to a status INSIDE the workflow saves.
        $ok = $admin->post('/?page=edit&id=' . $taskId, [
            'action' => 'save_task', 'id' => (string)$taskId, 'title' => 'Scoped task',
            'description' => 'Created by the test suite', 'status_id' => '2',
            'workflow_id' => (string)$wf, 'complexity' => '1', 'priority' => '1',
            'parent_id' => '', 'assignees' => [],
        ]);
        $this->assertSame(302, $ok->status, 'A workflow-member status saves.');

        // Editing it to a status OUTSIDE the workflow is refused - the exact
        // "I also have to tell which workflow's status it is" rule.
        $foreign = $admin->post('/?page=edit&id=' . $taskId, [
            'action' => 'save_task', 'id' => (string)$taskId, 'title' => 'Scoped task',
            'description' => 'Created by the test suite', 'status_id' => '3',
            'workflow_id' => (string)$wf, 'complexity' => '1', 'priority' => '1',
            'parent_id' => '', 'assignees' => [],
        ]);
        $this->assertSame(200, $foreign->status);
        $this->assertTrue($foreign->contains('does not belong to the selected workflow'));

        // The quick change carries the same guard (the apostrophe renders
        // escaped through h(), so the pin stops before it).
        $quickForeign = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId, 'status_id' => '3', 'assignees' => [],
        ]);
        $this->assertTrue($quickForeign->contains('does not belong to the task'));
        $quickOk = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId, 'status_id' => '2', 'assignees' => [],
        ]);
        $this->assertSame(302, $quickOk->status, 'A quick change inside the workflow saves.');

        // The kanban drop carries the same guard.
        $dropForeign = $admin->post('/?page=kanban&workflow=' . $wf, [
            'action' => 'move_kanban_task', 'id' => (string)$taskId, 'status_id' => '3', 'order' => [(string)$taskId],
        ]);
        $this->assertTrue($dropForeign->contains('does not belong to the task'));
        $statusNow = (int)TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $taskId)->fetchColumn();
        $this->assertSame(2, $statusNow, 'The refused drop changed nothing.');

        // A task WITHOUT a workflow keeps the classic board behaviour: every
        // status stays reachable through the quick change.
        $plainId = $admin->createTask('Plain task');
        $plainQuick = $admin->post('/?page=task&id=' . $plainId, [
            'action' => 'quick_task_changes', 'id' => (string)$plainId, 'status_id' => '3', 'assignees' => [],
        ]);
        $this->assertSame(302, $plainQuick->status, 'An unscoped task ignores the workflow guard.');
    }

    public function test_the_kanban_page_renders_the_workflow_picker_and_the_workflow_board(): void
    {
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Tiny flow');
        $this->addStatus($admin, $wf, 1); // TODO
        $this->addStatus($admin, $wf, 3); // DONE - IN PROGRESS (2) stays OUT.
        $scopedId = $this->createScopedTask($admin, 'Workflow task', $wf, 1);
        $plainId = $admin->createTask('Classic task');

        // The picker comes BEFORE the board (the required part): every
        // workflow renders as a choice, and the classic board is the default.
        $classic = $admin->get('/?page=kanban');
        $this->assertTrue($classic->contains('Which workflow do you want to see?'));
        $this->assertTrue($classic->contains('Tiny flow'), 'The picker lists the workflow.');
        $this->assertTrue($classic->contains('page=kanban&amp;workflow=' . $wf), 'The choice links the workflow board.');
        $this->assertTrue($classic->contains('Classic task'), 'The classic board shows unscoped tasks.');
        $this->assertTrue($classic->contains('Workflow task'), 'The classic board still shows scoped tasks.');
        $this->assertTrue($classic->contains('data-status-id="2"'), 'The classic board keeps every column.');

        // The workflow board: exactly its columns, only its tasks.
        $board = $admin->get('/?page=kanban&workflow=' . $wf);
        $this->assertSame(200, $board->status);
        $this->assertTrue($board->contains('Tiny flow'), 'The board names the workflow.');
        $this->assertTrue($board->contains('Workflow task'), 'The scoped task renders.');
        $this->assertFalse($board->contains('Classic task'), 'Unscoped tasks stay on the classic board.');
        $this->assertTrue($board->contains('data-status-id="1"') && $board->contains('data-status-id="3"'), 'The workflow\'s own columns render.');
        $this->assertFalse($board->contains('data-status-id="2"'), 'A status the workflow does not contain renders no column.');

        // An unknown workflow id is a 404, not a broken board.
        $missing = $admin->get('/?page=kanban&workflow=99999');
        $this->assertSame(404, $missing->status);
    }

    public function test_workflow_management_stays_creator_or_admin(): void
    {
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Locked flow');
        $worker = $this->plainUserSession($admin, 'flowworker');

        // A non-admin, non-creator can VIEW the list and the edit page...
        $view = $worker->get('/?page=workflows');
        $this->assertSame(200, $view->status);
        $this->assertTrue($view->contains('Locked flow'), 'Every signed-in user can see the workflows.');

        // ...but not save, delete or manage the statuses.
        $save = $worker->post('/?page=workflow_edit&id=' . $wf, [
            'action' => 'save_workflow', 'id' => (string)$wf, 'name' => 'Hijacked', 'description' => '',
        ]);
        $this->assertTrue($save->contains('Only an administrator or workflow creator'));
        $add = $worker->post('/?page=workflow_edit&id=' . $wf, [
            'action' => 'add_workflow_status', 'id' => (string)$wf, 'status_id' => '1',
        ]);
        $this->assertTrue($add->contains('Only an administrator or workflow creator'));
        $delete = $worker->post('/?page=workflows', ['action' => 'delete_workflow', 'id' => (string)$wf]);
        $this->assertTrue($delete->contains('Only an administrator or workflow creator'));
        $this->assertSame(1, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM workflows WHERE id=' . $wf)->fetchColumn(), 'Nothing was changed by the refused requests.');

        // The edit page hides the management controls from them.
        $editPage = $worker->get('/?page=workflow_edit&id=' . $wf);
        $this->assertFalse($editPage->contains('Add a status to the workflow'));
        $this->assertTrue($editPage->contains('Only an administrator or the workflow creator can change the statuses.'));
    }

    public function test_deleting_a_workflow_unscopes_its_tasks(): void
    {
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Doomed flow');
        $this->addStatus($admin, $wf, 1);
        $taskId = $this->createScopedTask($admin, 'Survivor task', $wf, 1);

        $admin->post('/?page=workflows', ['action' => 'delete_workflow', 'id' => (string)$wf]);
        $row = TestServer::pdo()->query('SELECT workflow_id, status_id FROM tasks WHERE id=' . $taskId)->fetch();
        $this->assertSame('', (string)$row['workflow_id'], 'tasks.workflow_id is SET NULL on workflow delete.');
        $this->assertSame(1, (int)$row['status_id'], 'The task keeps its global status.');
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM workflow_statuses WHERE workflow_id=' . $wf)->fetchColumn(), 'The status membership cascades away.');

        // The task still edits and quick-changes freely on the classic board.
        $quick = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId, 'status_id' => '2', 'assignees' => [],
        ]);
        $this->assertSame(302, $quick->status, 'The unscoped task behaves exactly as before #187.');
    }

    public function test_the_workflow_schema_self_heals_on_a_deployment_that_lands_without_it(): void
    {
        // The #94 discipline: tables that need an auto-increment id travel
        // through the tb_migrate_schema self-heal (a plain SQL migration file
        // cannot stay dialect-neutral with an AUTO_INCREMENT id), so a
        // deployment landing without them recreates everything on the first
        // request - the parent workflows table FIRST (InnoDB refuses a
        // foreign key that references a table that does not exist yet, the
        // #172 lesson), the child table next, then the tasks.workflow_id
        // column where the dialect can drop it.
        $pdo = TestServer::pdo();
        $isMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $this->createWorkflow($this->adminSession(), 'Pre-drop flow'); // the tables hold a row before the drop
        if ($isMysql) {
            $pdo->exec('ALTER TABLE tasks DROP FOREIGN KEY fk_task_workflow');
            $pdo->exec('ALTER TABLE tasks DROP COLUMN workflow_id');
        }
        $pdo->exec('DROP TABLE workflow_statuses');
        if ($isMysql) {
            // #304 v2 gave the ticket_types catalog a foreign key into
            // workflows, so the parent no longer drops while a child
            // constraint references it (MySQL error 3730 - the #108 CI red
            // the round-5 tree predates). A real deployment CAN lose the
            // parent while the catalog stays - dropping the parent with the
            // FK checks off is exactly how an administrator does it - so the
            // simulation drops it the same legal way, leaving ticket_types
            // (and its constraint) in place for the heal to re-satisfy.
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            $pdo->exec('DROP TABLE workflows');
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        } else {
            $pdo->exec('DROP TABLE workflows');
        }
        if ($isMysql) {
            $this->assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_name='workflows'")->fetchColumn());
            $cols = $pdo->query('SHOW COLUMNS FROM tasks')->fetchAll(PDO::FETCH_ASSOC);
            $this->assertNotContains('workflow_id', array_column($cols, 'Field'));
        }

        // The first request rebuilds everything (page renders fine afterwards).
        $admin = $this->adminSession();
        $page = $admin->get('/?page=workflows');
        $this->assertSame(200, $page->status);
        if ($isMysql) {
            $this->assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_name='workflows'")->fetchColumn());
            $cols = $pdo->query('SHOW COLUMNS FROM tasks')->fetchAll(PDO::FETCH_ASSOC);
            $this->assertContains('workflow_id', array_column($cols, 'Field'), 'tasks.workflow_id comes back with the rest of the schema.');
        } else {
            // On SQLite the tasks.workflow_id column cannot be dropped without
            // a full table rebuild (the FK rides the table definition), so the
            // heal covers exactly what a deployment loses: the two tables.
            $this->assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='workflows'")->fetchColumn());
            $this->assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='workflow_statuses'")->fetchColumn());
        }

        // And the rebuilt schema actually works: a workflow + a scoped task,
        // which also exercises the recreated parent under the FK checks.
        $wf = $this->createWorkflow($admin, 'Healed flow');
        $this->addStatus($admin, $wf, 1);
        $taskId = $this->createScopedTask($admin, 'Healed task', $wf, 1);
        $row = TestServer::pdo()->query('SELECT workflow_id FROM tasks WHERE id=' . $taskId)->fetch();
        $this->assertSame($wf, (int)$row['workflow_id']);
    }

    public function test_the_kanban_statuses_table_shows_instructions_and_links_the_status_edit_page(): void
    {
        $admin = $this->adminSession();
        $id = $this->createWorkflow($admin, 'Instructed flow');

        // Give TODO instructions through the real create form; IN PROGRESS
        // and DONE carry none - the column must show the dash for them.
        $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => 'BLOCKED', 'instructions' => "Name the blocker on the task.\nPing the creator."]);
        $blockedId = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='BLOCKED'")->fetchColumn();
        $this->addStatus($admin, $id, 1); // TODO
        $this->addStatus($admin, $id, 2); // IN PROGRESS
        $this->addStatus($admin, $id, $blockedId); // BLOCKED, with instructions

        $page = $admin->get('/?page=workflow_edit&id=' . $id);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('<th scope="col">Instructions</th>'), 'The kanban statuses render as a table with an instructions column.');
        $this->assertTrue($page->contains('Name the blocker on the task.'), 'The stored instructions render on the status row.');
        $this->assertTrue($page->contains('Ping the creator.'), 'The instructions render in full.');
        // Every status row links its own status edit page; the status without
        // instructions shows the dash instead of an empty cell.
        $this->assertSame(3, preg_match_all('/href="\?page=status_edit&amp;id=(\d+)"/', $page->body, $m), 'Each status row carries its Edit link.');
        $this->assertSame(['1', '2', (string)$blockedId], $m[1], 'The Edit links target the workflow\'s three statuses.');
        $this->assertTrue($page->contains('data-workflow-status-row'), 'The rows stay addressable for the reorder scripts.');

        // The Edit button lands on the status edit page, where the stored
        // instructions are editable (#218).
        $editPage = $admin->get('/?page=status_edit&id=' . $blockedId);
        $this->assertSame(200, $editPage->status);
        $this->assertTrue($editPage->contains('Name the blocker on the task.'), 'The status edit page renders the stored instructions for editing.');
    }

    // Task #232: "When I order the workflows list page by clicking on the
    // header column name the drag and drop order disappears... I never get
    // back the un-ordered drag and drop list. When I click on the Order
    // column I want the list to forget the ordering and order by drag and
    // drop Order again." Root cause: the Order column rendered a plain th -
    // it carried no sortKey - so once any column sort was active every
    // header kept a sort alive (Name toggles asc/desc, Updated sorts by
    // date) and the natural drag & drop view was unreachable through the
    // UI. The fix opts the Order column INTO the shared sortable-header
    // contract (the abstraction level the report asks for: every CRUD list
    // that offers a drag-orderable natural view does it through the same
    // sort_header/sort_toggle machinery, no page-specific hack). Verified
    // in a real browser: clicking the Order header from a name sort returns
    // to ?sort=order&dir=asc and the grip, the engine and the drop all work
    // again.
    public function test_the_order_header_is_the_way_back_to_the_drag_and_drop_view(): void
    {
        $admin = $this->adminSession();
        $this->createWorkflow($admin, 'Order header fixture');

        // A column sort hides the grip (the #220 natural-order scope) - and
        // before the fix the Order header offered no way back at all.
        $sorted = $admin->get('/?page=workflows&sort=name&dir=asc');
        $this->assertSame(200, $sorted->status);
        $this->assertFalse($sorted->contains('data-tb-workflow-handle'), 'A column sort hides the grip.');
        $this->assertTrue($sorted->contains('page=workflows&amp;sort=order&amp;dir=asc'), 'The Order header is a link back to the natural drag & drop order (#232).');

        // Following it restores the natural view: grip, engine, active sort.
        $restored = $admin->get('/?page=workflows&sort=order&dir=asc');
        $this->assertSame(200, $restored->status);
        $this->assertTrue($restored->contains('data-tb-workflow-handle'), 'The Order link brings the grip back.');
        $this->assertTrue($restored->contains("field('action','reorder_workflows')"), 'The reorder engine comes back with it.');
        $this->assertTrue($restored->contains('aria-sort="ascending"'), 'The natural order shows as the active sort.');

        // From the natural view the Order header toggles to a deliberate
        // descending sort like every other column (and the grip goes away).
        $natural = $admin->get('/?page=workflows');
        $this->assertTrue($natural->contains('page=workflows&amp;sort=order&amp;dir=desc'), 'The Order header toggles like any sortable column.');

        $desc = $admin->get('/?page=workflows&sort=order&dir=desc');
        $this->assertFalse($desc->contains('data-tb-workflow-handle'), 'The deliberate descending sort is a sorted view - no grip.');
        $this->assertTrue($desc->contains('page=workflows&amp;sort=order&amp;dir=asc'), 'And it offers the one-click way back to the natural order.');
    }

    public function test_the_workflow_list_badges_carry_the_instructions_tooltip(): void
    {
        // #218 v3, the testing FAIL that reopened the task: on ?page=workflows
        // the "Kanban statuses" cells rendered their badges WITHOUT the
        // instructions tooltip - the one v2 surface the v2 suite missed (it
        // pinned the workflow edit page's table, not this list). The cell is
        // a classic closure, and its badge call referenced $pdo without
        // capturing it, so tb_status_badge() received null and could never
        // look the instructions up. The pin: the list badge renders the exact
        // tb_status_badge markup every other badge surface renders -
        // tooltip included, coloured and default shape alike - and a status
        // without instructions keeps the clean badge on this surface too.
        $admin = $this->adminSession();
        $admin->post('/?page=statuses', [
            'action' => 'add_status', 'name' => 'Handoff',
            'instructions' => "Leave a handoff note.\nPing the next agent.",
        ]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Handoff'")->fetchColumn();
        $tooltip = 'title="Instructions: Leave a handoff note.' . "\n" . 'Ping the next agent."';

        $wf = $this->createWorkflow($admin, 'List tooltip flow');
        $this->addStatus($admin, $wf, $id); // Handoff - carries the instructions
        $this->addStatus($admin, $wf, 3);   // DONE - carries none

        $list = $admin->get('/?page=workflows');
        $this->assertSame(200, $list->status);
        $this->assertTrue($list->contains('List tooltip flow'), 'The workflow renders on the list.');
        $this->assertTrue($list->contains($tooltip), 'The list\'s Kanban statuses badge carries the instructions tooltip, line break kept.');

        // The coloured shape keeps the tooltip beside the stored colour - the
        // same markup shape the workflow edit page's table renders.
        $admin->post('/?page=status_edit&id=' . $id, [
            'action' => 'edit_status', 'id' => (string)$id, 'name' => 'Handoff',
            'sort_order' => '9', 'color' => '#6f42c1', 'instructions' => 'Colour tooltip check.',
        ]);
        $this->assertTrue(
            $admin->get('/?page=workflows')->contains('<span class="badge border" title="Instructions: Colour tooltip check." style="background-color:#6f42c1;color:#ffffff">Handoff</span>'),
            'A coloured list badge carries the tooltip beside the colour style.'
        );

        // The clean-badge guard on this surface: a status without
        // instructions renders the exact markup it always had - no empty
        // tooltip noise anywhere on the list.
        $this->assertTrue(
            $admin->get('/?page=workflows')->contains('<span class="badge border" style="background-color:#6c757d;color:#ffffff">DONE</span>'),
            'The uncoloured badge without instructions renders the default-colour shape (#230) without a title attribute.'
        );
    }
}
