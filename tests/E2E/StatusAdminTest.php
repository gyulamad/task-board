<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #8: statuses are editable and deletable. Task #42 moved the editor
 * from the single Administration page to its own Task statuses page
 * (?page=statuses) and added the per-status colour - this suite keeps pinning
 * the edit/delete/validate behaviour. Task #201 retired the ?page=statuses
 * page: the edit surface is the status edit page (?page=status_edit&id=N),
 * the delete rides that page with the same guard rails, the create form lives
 * on the workflow editor, and every edit/delete POST keeps answering through
 * the same actions (the redirects land on routes that exist).
 */
final class StatusAdminTest extends E2eTestCase
{
    /** Adds a status through the real Task statuses form and returns its id. */
    private function addStatus(AppSession $admin, string $name, bool $done = false, ?int $workflowId = null): int
    {
        // #51: a status always belongs to a workflow - the fixture files the
        // status under the shared fixture workflow unless told otherwise.
        $workflowId = $workflowId ?: $this->fixtureWorkflow($admin);
        $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => $name, 'parent_workflow_id' => (string)$workflowId] + ($done ? ['is_done' => '1'] : []));
        $q = TestServer::pdo()->prepare('SELECT id FROM statuses WHERE name=?');
        $q->execute([$name]);
        $id = $q->fetchColumn();
        $q->closeCursor(); // release the read lock before the next app write
        $this->assertNotFalse($id, 'Status ' . $name . ' should exist after add_status');
        return (int)$id;
    }

    /**
     * Creates a FRESH status through the workflow edit page's create action
     * and joins it to the workflow, returning the status id. The #268 rule
     * (a status serves exactly one workflow) refuses the #52 seeded TODO /
     * IN PROGRESS / DONE rows - they already serve Delivery - so fixtures
     * that need a working member status build their own.
     */
    private function createStatus(AppSession $admin, int $workflowId, string $name): int
    {
        $admin->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'create_workflow_status', 'id' => (string)$workflowId, 'name' => $name,
        ]);
        $q = TestServer::pdo()->prepare('SELECT s.id FROM statuses s JOIN workflow_statuses ws ON ws.status_id=s.id WHERE s.name=? AND ws.workflow_id=?');
        $q->execute([$name, $workflowId]);
        $id = $q->fetchColumn();
        $q->closeCursor();
        $this->assertNotFalse($id, 'Fresh status ' . $name . ' should have joined workflow ' . $workflowId);
        return (int)$id;
    }

    private function statusName(int $id): ?string
    {
        $q = TestServer::pdo()->prepare('SELECT name FROM statuses WHERE id=?');
        $q->execute([$id]);
        $name = $q->fetchColumn() ?: null;
        $q->closeCursor();
        return $name;
    }

    private function isDone(int $id): int
    {
        $q = TestServer::pdo()->prepare('SELECT is_done FROM statuses WHERE id=?');
        $q->execute([$id]);
        $done = (int)$q->fetchColumn();
        $q->closeCursor();
        return $done;
    }

    public function test_the_statuses_route_answers_like_an_unknown_page(): void
    {
        // #201: the ?page=statuses route is gone - it falls through to the
        // task list exactly like any unknown page, for an administrator and a
        // plain user alike, and the status editor's markup is nowhere on it.
        $admin = $this->adminSession();
        $page = $admin->get('/?page=statuses');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('id="tb-list-region"'), 'The unknown-page fall-through renders the task list.');
        $this->assertFalse($page->contains('action" value="edit_status"'), 'No status editor markup on the fall-through page.');
        $this->assertFalse($page->contains('action" value="delete_status"'), 'No delete forms on the fall-through page.');
        $this->assertFalse($page->contains('Labels, display order, completion flag and colour'), 'The retired page head is gone.');
        $admin->post('/?page=users', [
            'action' => 'add_user', 'username' => 'ray', 'display_name' => 'Ray User',
            'password' => 'RayPass1234567', 'role' => 'user',
        ]);
        $plain = (new AppSession('ray', 'RayPass1234567'))->get('/?page=statuses');
        $this->assertSame(200, $plain->status, 'The route answers like an unknown page for a plain user too (no 403 gate anymore).');
        $this->assertTrue($plain->contains('id="tb-list-region"'), 'A plain user lands on the task list as well.');
    }

    public function test_the_status_edit_page_offers_edit_and_delete_for_its_status(): void
    {
        // #201 re-cut: the edit + delete surfaces live on the status edit page.
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Surface flow');
        $id = $this->createStatus($admin, $wf, 'BLOCKED');

        $page = $admin->get('/?page=status_edit&id=' . $id);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('action" value="edit_status"'), 'The edit form rides the page.');
        $this->assertTrue($page->contains('action" value="delete_status"'), 'The delete rides the page with the same guard rails.');
        $this->assertTrue($page->contains('value="BLOCKED"'), 'The status renders its own fields.');

        // The workflow editor's kanban statuses table links every member here.
        $wfPage = $admin->get('/?page=workflow_edit&id=' . $wf);
        $this->assertTrue($wfPage->contains('href="?page=status_edit&amp;id=' . $id . '"'), 'The workflow statuses table links the edit page.');
    }

    public function test_admin_can_rename_a_status(): void
    {
        $admin = $this->adminSession();
        $id = $this->addStatus($admin, 'BLOCKED');

        $response = $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$id,
            'name' => 'STOPPED', 'sort_order' => '4',
        ]);
        $this->assertSame(302, $response->status);
        $this->assertStringContainsString('?page=status_edit&id=' . $id, (string)$response->header('location'), '#201: the fallback redirect (no parent field) lands on the status edit page.');

        $page = $admin->get('/?page=status_edit&id=' . $id);
        $this->assertTrue($page->contains('Status updated.'));
        $this->assertTrue($page->contains('value="STOPPED"'));
        $this->assertFalse($page->contains('value="BLOCKED"'));
        $this->assertSame('STOPPED', $this->statusName($id));
    }

    public function test_renamed_status_keeps_its_tasks(): void
    {
        $admin = $this->adminSession();
        // #52 grammar: a task may only hold a status its workflow contains,
        // so the fixture builds a workflow + a fresh BLOCKED member.
        $wf = $this->createWorkflow($admin, 'Rename flow');
        $id = $this->createStatus($admin, $wf, 'BLOCKED');
        $taskId = $admin->createTask('Rename survivor', ['status_id' => (string)$id, 'workflow_id' => (string)$wf]);

        $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$id,
            'name' => 'STOPPED', 'sort_order' => '4',
        ]);

        $this->assertTrue($admin->taskPage($taskId)->contains('STOPPED'));
        $editForm = $admin->get('/?page=edit&id=' . $taskId);
        $this->assertTrue($editForm->contains('STOPPED'));
    }

    public function test_duplicate_status_names_are_rejected(): void
    {
        $admin = $this->adminSession();
        $id = $this->addStatus($admin, 'BLOCKED');
        $this->addStatus($admin, 'IN REVIEW');

        $response = $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$id,
            'name' => 'IN REVIEW', 'sort_order' => '4',
        ]);
        $this->assertSame(200, $response->status);
        $this->assertTrue($response->contains('A status with this name already exists in this workflow.'), 'The per-workflow duplicate error shows.');
        $this->assertSame('BLOCKED', $this->statusName($id));

        // A name another workflow already holds is no conflict (#294): the
        // seeded legacy DONE lives in the General workflow, not here.
        $cross = $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$id,
            'name' => 'DONE', 'sort_order' => '4',
        ]);
        $this->assertSame(302, $cross->status);
        $this->assertSame('DONE', $this->statusName($id));

        // Keeping its own name while editing must not count as a duplicate.
        $response = $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$id,
            'name' => 'BLOCKED', 'sort_order' => '7',
        ]);
        $this->assertSame(302, $response->status);
        $q = TestServer::pdo()->prepare('SELECT sort_order FROM statuses WHERE id=?');
        $q->execute([$id]);
        $this->assertSame('7', (string)$q->fetchColumn());
    }

    public function test_empty_and_too_long_status_names_are_rejected(): void
    {
        $admin = $this->adminSession();
        $id = $this->addStatus($admin, 'BLOCKED');

        $empty = $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$id, 'name' => '   ', 'sort_order' => '4',
        ]);
        $this->assertSame(200, $empty->status);
        $this->assertTrue($empty->contains('Status name is required.'));

        $tooLong = $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$id,
            'name' => str_repeat('x', 41), 'sort_order' => '4',
        ]);
        $this->assertSame(200, $tooLong->status);
        $this->assertTrue($tooLong->contains('Status name must be 40 characters or fewer.'));
        $this->assertSame('BLOCKED', $this->statusName($id));
    }

    public function test_completion_flag_can_be_toggled(): void
    {
        $admin = $this->adminSession();
        $id = $this->addStatus($admin, 'SHIPPED', true);
        $this->assertSame(1, $this->isDone($id));

        // Unmark: post without the is_done checkbox.
        $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$id,
            'name' => 'SHIPPED', 'sort_order' => '4',
        ]);
        $this->assertSame(0, $this->isDone($id));

        // Mark again.
        $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$id,
            'name' => 'SHIPPED', 'sort_order' => '4', 'is_done' => '1',
        ]);
        $this->assertSame(1, $this->isDone($id));
        $this->assertTrue($admin->get('/?page=status_edit&id=' . $id)->contains('Status updated.'), '#201: the flash renders on the fallback landing (the status edit page).');
    }

    public function test_sort_order_controls_the_display_order(): void
    {
        $admin = $this->adminSession();
        $inProgressId = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='IN PROGRESS'")->fetchColumn();

        $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$inProgressId,
            'name' => 'IN PROGRESS', 'sort_order' => '0',
        ]);

        $newTaskPage = $admin->get('/?page=new');
        $this->assertSame(200, $newTaskPage->status);
        $this->assertTrue(
            (bool)preg_match('/name="status_id"[^>]*><option value="\d+"[^>]*>IN PROGRESS</', $newTaskPage->body),
            'IN PROGRESS (sort_order 0) should be the first status option'
        );
    }

    public function test_status_used_by_tasks_cannot_be_deleted(): void
    {
        $admin = $this->adminSession();
        // #52 grammar: the task holds a fresh workflow member, not a
        // parentless status.
        $wf = $this->createWorkflow($admin, 'Delete guard flow');
        $id = $this->createStatus($admin, $wf, 'BLOCKED');
        $taskId = $admin->createTask('Still blocked', ['status_id' => (string)$id, 'workflow_id' => (string)$wf]);

        $response = $admin->post('/?page=statuses', ['action' => 'delete_status', 'id' => (string)$id]);
        $this->assertSame(200, $response->status);
        // Quotes are HTML-escaped in the rendered alert.
        $this->assertTrue($response->contains('&#039;BLOCKED&#039;: 1 task still uses this status.'));
        $this->assertSame('BLOCKED', $this->statusName($id));
        $this->assertTrue($admin->taskPage($taskId)->contains('Still blocked'));
    }

    public function test_unused_status_can_be_deleted(): void
    {
        $admin = $this->adminSession();
        $id = $this->addStatus($admin, 'BLOCKED');

        $response = $admin->post('/?page=statuses', ['action' => 'delete_status', 'id' => (string)$id]);
        $this->assertSame(302, $response->status);
        $this->assertStringContainsString('?page=workflow_edit&id=', (string)$response->header('location'), '#201: the delete lands on the owning workflow\'s edit page.');

        $page = $admin->get((string)$response->header('location'));
        $this->assertTrue($page->contains('Status deleted.'), 'The flash renders on the workflow editor.');
        $this->assertNull($this->statusName($id));
    }

    public function test_last_remaining_status_cannot_be_deleted(): void
    {
        $admin = $this->adminSession();
        $ids = [];
        foreach (['DONE', 'IN PROGRESS'] as $name) {
            $q = TestServer::pdo()->prepare('SELECT id FROM statuses WHERE name=?');
            $q->execute([$name]);
            $ids[$name] = (int)$q->fetchColumn();
            $q->closeCursor();
        }

        $this->assertSame(302, $admin->post('/?page=statuses', ['action' => 'delete_status', 'id' => (string)$ids['DONE']])->status);
        $this->assertSame(302, $admin->post('/?page=statuses', ['action' => 'delete_status', 'id' => (string)$ids['IN PROGRESS']])->status);

        $q = TestServer::pdo()->query("SELECT id FROM statuses WHERE name='TODO'");
        $todoId = (int)$q->fetchColumn();
        $q->closeCursor();
        $response = $admin->post('/?page=statuses', ['action' => 'delete_status', 'id' => (string)$todoId]);
        $this->assertSame(200, $response->status);
        $this->assertTrue($response->contains('at least one status must remain.'));
        $this->assertSame('TODO', $this->statusName($todoId));

        // The board stays usable with the one remaining status.
        $taskId = $admin->createTask('Last status works');
        $this->assertTrue($admin->taskPage($taskId)->contains('TODO'));
    }

    public function test_deleting_an_unknown_status_is_an_error(): void
    {
        $admin = $this->adminSession();
        $response = $admin->post('/?page=statuses', ['action' => 'delete_status', 'id' => '999']);
        $this->assertSame(200, $response->status);
        $this->assertTrue($response->contains('Status not found.'));
    }

    public function test_regular_users_cannot_edit_or_delete_statuses(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=statuses', [
            'action' => 'add_user',
            'username' => 'carl', 'display_name' => 'Carl User',
            'password' => 'CarlPass123456', 'role' => 'user',
        ]);
        $carl = new AppSession('carl', 'CarlPass123456');

        $carl->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => '1', 'name' => 'HACKED', 'sort_order' => '0',
        ]);
        $carl->post('/?page=statuses', ['action' => 'delete_status', 'id' => '1']);

        $this->assertSame('TODO', $this->statusName(1));
        $this->assertSame(
            3,
            (int)TestServer::pdo()->query('SELECT COUNT(*) FROM statuses')->fetchColumn()
        );
    }

    public function test_no_surface_links_the_statuses_page_anymore(): void
    {
        // #201: every entry point to the retired route is gone - the kanban
        // header button, the Administration hub card and the navigation menu
        // entry. No rendered page names the removed route at all.
        $admin = $this->adminSession();
        $admin->createTask('Kanban statuses button task');

        $board = $admin->get('/?page=kanban');
        $this->assertSame(200, $board->status);
        $this->assertFalse($board->contains('href="?page=statuses"'), 'The kanban header no longer links the statuses page.');

        $hub = $admin->get('/?page=admin');
        $this->assertFalse($hub->contains('href="?page=statuses"'), 'The administration hub no longer links the statuses page.');

        $list = $admin->get('/?page=tasks');
        $this->assertFalse($list->contains('href="?page=statuses"'), 'The navigation dropdown no longer carries the Task statuses entry.');

        $admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => 'dora', 'display_name' => 'Dora User',
            'password' => 'DoraPass123456', 'role' => 'user',
        ]);
        $dora = new AppSession('dora', 'DoraPass123456');
        $userBoard = $dora->get('/?page=kanban');
        $this->assertSame(200, $userBoard->status);
        $this->assertFalse($userBoard->contains('href="?page=statuses"'), 'Non-admins never see a link to the removed route either.');
    }

    // ── status instructions (#218) ──

    private function statusRow(int $id): array
    {
        $q = TestServer::pdo()->prepare('SELECT name, instructions FROM statuses WHERE id=?');
        $q->execute([$id]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);
        $q->closeCursor();
        $this->assertNotFalse($row, 'Status ' . $id . ' should exist.');
        return $row;
    }

    public function test_a_status_can_be_created_with_instructions(): void
    {
        $admin = $this->adminSession();

        // Creating with instructions stores them (the add_status contract
        // survives #201 - the form lives on the workflow editor now).
        $admin->post('/?page=statuses', [
            'action' => 'add_status',
            'name' => 'In review',
            'parent_workflow_id' => (string)$this->fixtureWorkflow($admin),
            'instructions' => "Two peers review the diff.\nBoth must approve.",
        ]);
        $row = $this->statusRow((int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='In review'")->fetchColumn());
        $this->assertSame("Two peers review the diff.\nBoth must approve.", $row['instructions'], 'The instructions store with line breaks kept.');

        // Creating without the field keeps the column empty (the plain look).
        $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => 'Plain status', 'parent_workflow_id' => (string)$this->fixtureWorkflow($admin)]);
        $row = $this->statusRow((int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Plain status'")->fetchColumn());
        $this->assertSame('', (string)$row['instructions'], 'No instructions field means no stored text.');

        // The stored text renders back on the status edit page (#201: the
        // one edit surface).
        $id = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='In review'")->fetchColumn();
        $page = $admin->get('/?page=status_edit&id=' . $id);
        $this->assertTrue($page->contains('Two peers review the diff.'), 'The instructions render on the edit page.');
    }

    public function test_the_status_edit_page_renders_and_saves_the_instructions(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => 'Docs pass', 'parent_workflow_id' => (string)$this->fixtureWorkflow($admin), 'instructions' => 'Update the README first.']);
        $id = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Docs pass'")->fetchColumn();

        // The Edit Workflow page's Edit button lands here (the href shape is
        // pinned on the workflow page; this page is its target).
        $page = $admin->get('/?page=status_edit&id=' . $id);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('name="action" value="edit_status"'), 'The page saves through the shared edit_status action.');
        $this->assertTrue($page->contains('id="status-edit-instructions"'), 'The page renders the instructions textarea.');
        $this->assertTrue($page->contains('Update the README first.'), 'The stored instructions render back into the textarea.');
        $this->assertTrue($page->contains('id="status-edit-name"'), 'The page carries the name field.');
        $this->assertTrue($page->contains('id="status-edit-sort"'), 'The page carries the display order field.');
        $this->assertTrue($page->contains('id="status-edit-color"'), 'The page carries the colour field.');
        $this->assertTrue($page->contains('id="status-edit-done"'), 'The page carries the completion flag.');

        // Saving rewrites the instructions and the other fields in one POST.
        $save = $admin->post('/?page=status_edit&id=' . $id, [
            'action' => 'edit_status',
            'id' => (string)$id,
            'name' => 'Docs pass v2',
            'sort_order' => '2',
            'color' => '#198754',
            'instructions' => 'Update the README and the changelog.',
        ]);
        $this->assertSame(302, $save->status, 'A valid save redirects to the owning workflow\'s edit page.');
        $row = $this->statusRow($id);
        $this->assertSame('Docs pass v2', $row['name']);
        $this->assertSame('Update the README and the changelog.', $row['instructions']);

        // An explicitly emptied textarea clears the stored text.
        $admin->post('/?page=status_edit&id=' . $id, [
            'action' => 'edit_status',
            'id' => (string)$id,
            'name' => 'Docs pass v2',
            'sort_order' => '2',
            'color_default' => '1',
            'instructions' => '',
        ]);
        $this->assertSame('', (string)$this->statusRow($id)['instructions'], 'An empty save clears the instructions.');
    }

    public function test_the_inline_row_save_never_wipes_the_instructions(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => 'Handoff', 'parent_workflow_id' => (string)$this->fixtureWorkflow($admin), 'instructions' => 'Leave a handoff note on the task.']);
        $id = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Handoff'")->fetchColumn();

        // A save without the instructions field (the retired statuses page's
        // inline row shape, still the action's contract) must keep the stored
        // text - only the status edit page posts the field.
        $admin->post('/?page=statuses', [
            'action' => 'edit_status',
            'id' => (string)$id,
            'name' => 'Handoff v2',
            'sort_order' => '1',
        ]);
        $row = $this->statusRow($id);
        $this->assertSame('Handoff v2', $row['name'], 'The inline save still updates the carried fields.');
        $this->assertSame('Leave a handoff note on the task.', $row['instructions'], 'The inline save must not touch the instructions.');
    }

    public function test_the_status_edit_page_is_admin_only_and_404s_on_unknown_ids(): void
    {
        $admin = $this->adminSession();
        $this->admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => 'dora', 'display_name' => 'Dora User',
            'password' => 'DoraPass123456', 'role' => 'user',
        ]);
        $dora = new AppSession('dora', 'DoraPass123456');

        $this->assertSame(403, $dora->get('/?page=status_edit&id=1')->status, 'A non-admin gets the 403 the other dedicated admin pages answer.');
        $this->assertSame(404, $admin->get('/?page=status_edit&id=999')->status, 'An unknown status is a 404, not a form.');
    }

    // ── status parent workflow (#231, required since #51) ──

    private function createDepartment(AppSession $admin, string $name): int
    {
        $admin->get('/?page=department_new');
        $admin->post('/?page=department_new', [
            'action' => 'save_department', 'id' => '0', 'name' => $name, 'description' => 'Fixture department.',
        ]);
        $q = TestServer::pdo()->prepare('SELECT id FROM departments WHERE name=?');
        $q->execute([$name]);
        $id = $q->fetchColumn();
        $q->closeCursor();
        $this->assertNotFalse($id, 'Department ' . $name . ' should exist.');
        return (int)$id;
    }

    private function fixtureDepartment(AppSession $admin): int
    {
        $existing = TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'")->fetchColumn();
        if ($existing !== false) return (int)$existing;
        return $this->createDepartment($admin, 'Fixture dept');
    }

    private function createWorkflow(AppSession $admin, string $name): int
    {
        // #51: a workflow always belongs to a department - the fixture files
        // the workflow under the shared fixture department.
        $departmentId = $this->fixtureDepartment($admin);
        $admin->get('/?page=workflow_new');
        $admin->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'id' => '0', 'name' => $name, 'description' => 'A kanban definition.',
            'department_id' => (string)$departmentId,
        ]);
        $q = TestServer::pdo()->prepare('SELECT id FROM workflows WHERE name=?');
        $q->execute([$name]);
        $id = $q->fetchColumn();
        $q->closeCursor();
        $this->assertNotFalse($id, 'Workflow ' . $name . ' should exist.');
        return (int)$id;
    }

    private function fixtureWorkflow(AppSession $admin): int
    {
        // One shared fixture workflow: every addStatus fixture status joins
        // it, so page-text assertions never trip over fixture workflow names.
        $existing = TestServer::pdo()->query("SELECT id FROM workflows WHERE name='Fixture flow'")->fetchColumn();
        if ($existing !== false) return (int)$existing;
        return $this->createWorkflow($admin, 'Fixture flow');
    }

    private function membershipCount(int $workflowId, int $statusId): int
    {
        $q = TestServer::pdo()->prepare('SELECT COUNT(*) FROM workflow_statuses WHERE workflow_id=? AND status_id=?');
        $q->execute([$workflowId, $statusId]);
        $n = (int)$q->fetchColumn();
        $q->closeCursor();
        return $n;
    }

    public function test_the_workflow_editor_creates_and_the_edit_page_carries_the_parent_pick(): void
    {
        // #201 re-cut of the #231 pin: the statuses page's create form is
        // gone - the workflow editor's "Create status" row needs no parent
        // pick (the workflow is implicit), and the status edit page carries
        // the REQUIRED parent workflow select with the placeholder opening.
        $admin = $this->adminSession();
        $this->createWorkflow($admin, 'Alpha flow');

        $wfPage = $admin->get('/?page=workflow_edit&id=' . $this->fixtureWorkflow($admin));
        $this->assertSame(200, $wfPage->status);
        $this->assertTrue($wfPage->contains('name="action" value="create_workflow_status"'), 'The workflow editor carries the create-status form.');
        $this->assertFalse($wfPage->contains('name="parent_workflow_id" id="new-status-workflow"'), 'The retired statuses create form is gone.');

        $wfId = $this->fixtureWorkflow($admin);
        $admin->post('/?page=workflow_edit&id=' . $wfId, ['action' => 'create_workflow_status', 'id' => (string)$wfId, 'name' => 'Alpha gate']);
        $id = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Alpha gate'")->fetchColumn();
        $page = $admin->get('/?page=status_edit&id=' . $id);
        $this->assertTrue($page->contains('name="parent_workflow_id" id="status-edit-workflow"'), 'The edit page carries the parent workflow select.');
        $this->assertTrue($page->contains('<option value="">Choose a workflow</option>'), 'The select opens on the required placeholder.');
        $this->assertTrue($page->contains('id="status-edit-workflow" required'), 'The select is HTML required.');
        $this->assertFalse($page->contains('No parent workflow'), 'The parentless option is gone.');
        $this->assertTrue($page->contains('>Fixture flow</option>'), 'The workflows list in the select is by name order.');
    }

    public function test_a_status_created_for_a_parent_workflow_lands_on_the_workflow_edit_page(): void
    {
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Alpha flow');

        // With a parent: the status joins the workflow's kanban and the save
        // returns to the workflow edit page (the report's ask).
        $save = $admin->post('/?page=statuses', [
            'action' => 'add_status', 'name' => 'Blocked',
            'parent_workflow_id' => (string)$wf,
        ]);
        $statusId = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Blocked'")->fetchColumn();
        $this->assertSame(302, $save->status, 'A valid save redirects.');
        $this->assertStringContainsString('page=workflow_edit&id=' . $wf, (string)$save->header('location'), 'The save lands on the parent workflow edit page.');
        $this->assertSame(1, $this->membershipCount($wf, $statusId), 'The new status sits in the parent workflow kanban.');
        $workflowPage = $admin->get('/?page=workflow_edit&id=' . $wf);
        $this->assertTrue($workflowPage->contains('Status added to the workflow.'));
        $this->assertTrue($workflowPage->contains('href="?page=status_edit&amp;id=' . $statusId . '"'), 'The new status renders as a row of the workflow kanban statuses table.');

        // #51: without a parent the save is refused - a status always
        // belongs to a workflow, so nothing is written at all.
        $plain = $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => 'Plain row']);
        $this->assertSame(200, $plain->status, 'The parentless save answers in place with the error banner.');
        $this->assertTrue($plain->contains('Choose a workflow.'), 'The refusal names the missing parent workflow.');
        $this->assertFalse(TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Plain row'")->fetchColumn(), 'No status row is written without a parent workflow.');
    }

    public function test_the_status_edit_page_saves_the_parent_workflow_and_lands_on_it(): void
    {
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Beta flow');
        $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => 'Review gate', 'parent_workflow_id' => (string)$wf]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Review gate'")->fetchColumn();

        // The edit page renders the select; the status's current workflow
        // preselects itself (#51: every status has a workflow).
        $page = $admin->get('/?page=status_edit&id=' . $id);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('name="parent_workflow_id" id="status-edit-workflow"'), 'The edit page carries the parent workflow select.');
        $this->assertTrue($page->contains('value="' . $wf . '" selected'), 'The current parent preselects itself.');
        $this->assertTrue($page->contains('id="status-edit-workflow" required'), 'The edit select is HTML required.');
        $this->assertFalse($page->contains('No parent workflow'), 'The parentless option is gone.');

        // Saving again with the same parent: the membership is kept as-is
        // (never duplicated), the save still lands on the workflow.
        $again = $admin->post('/?page=status_edit&id=' . $id, [
            'action' => 'edit_status', 'id' => (string)$id,
            'name' => 'Review gate', 'sort_order' => '9',
            'parent_workflow_id' => (string)$wf,
        ]);
        $this->assertSame(302, $again->status);
        $this->assertStringContainsString('page=workflow_edit&id=' . $wf, (string)$again->header('location'));
        $this->assertSame(1, $this->membershipCount($wf, $id), 'An existing membership is never duplicated.');

        // The preselect follows the stored parent now.
        $pageAfter = $admin->get('/?page=status_edit&id=' . $id);
        $this->assertTrue($pageAfter->contains('value="' . $wf . '" selected'), 'The current parent preselects itself on the edit page.');
    }

    public function test_the_inline_row_save_never_touches_the_parent_workflow(): void
    {
        // The statuses page's inline row forms never carry the field - the
        // same contract the #218 instructions use - so a row save can never
        // change a membership or move the redirect.
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Gamma flow');
        $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => 'Handoff', 'parent_workflow_id' => (string)$wf]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Handoff'")->fetchColumn();
        $this->assertSame(1, $this->membershipCount($wf, $id));

        $row = $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$id,
            'name' => 'Handoff v2', 'sort_order' => '3',
        ]);
        $this->assertSame(302, $row->status);
        $this->assertStringContainsString('?page=status_edit&id=' . $id, (string)$row->header('location'), '#201: a save without the parent field keeps the status edit page landing.');
        $this->assertSame(1, $this->membershipCount($wf, $id), 'A save without the field never touches the membership.');
        $this->assertSame('Handoff v2', $this->statusName($id), 'The inline save still updates the carried fields.');

        // #51: an edit-page save that carries the parent field EMPTY is
        // refused - a status always belongs to a workflow. The membership
        // and the stored fields stay exactly as they were.
        $empty = $admin->post('/?page=status_edit&id=' . $id, [
            'action' => 'edit_status', 'id' => (string)$id,
            'name' => 'Handoff v3', 'sort_order' => '3', 'parent_workflow_id' => '',
        ]);
        $this->assertSame(200, $empty->status, 'The empty parent pick answers in place with the error banner.');
        $this->assertTrue($empty->contains('Choose a workflow.'), 'The refusal names the missing parent workflow.');
        $this->assertSame(1, $this->membershipCount($wf, $id), 'The refused save never touches the membership.');
        $this->assertSame('Handoff v2', $this->statusName($id), 'The refused save never touches the stored fields.');
    }

    public function test_an_unknown_parent_workflow_is_rejected_without_writes(): void
    {
        $admin = $this->adminSession();

        $create = $admin->post('/?page=statuses', [
            'action' => 'add_status', 'name' => 'Ghost row', 'parent_workflow_id' => '999',
        ]);
        $this->assertSame(200, $create->status);
        $this->assertTrue($create->contains('Choose a valid workflow.'), 'The invalid pick is refused with a friendly message.');
        $this->assertNull($this->statusName((int)TestServer::pdo()->query("SELECT COALESCE(MAX(id),0) FROM statuses WHERE name='Ghost row'")->fetchColumn()), 'The status row is not written when the parent is invalid.');

        $wf = $this->createWorkflow($admin, 'Delta flow');
        $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => 'Real row', 'parent_workflow_id' => (string)$wf]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Real row'")->fetchColumn();
        $edit = $admin->post('/?page=status_edit&id=' . $id, [
            'action' => 'edit_status', 'id' => (string)$id,
            'name' => 'Real row', 'sort_order' => '2', 'parent_workflow_id' => '999',
        ]);
        $this->assertSame(200, $edit->status);
        $this->assertTrue($edit->contains('Choose a valid workflow.'));
        $this->assertSame(1, $this->membershipCount($wf, $id), 'The stored membership survives the refused edit.');
    }

    // ── status instructions in the badge tooltips (#218 v2) ──

    public function test_status_instructions_ride_in_the_badge_tooltip_everywhere(): void
    {
        // The reopen feedback: "This is working but everywhere when the page
        // shows this status in the tooltip we would like to see the
        // instructions." Every status badge of the board renders through
        // tb_status_badge - when the caller passes the PDO handle, a status
        // that carries instructions shows them in the badge's title.
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Tooltip flow');
        $admin->post('/?page=statuses', [
            'action' => 'add_status', 'name' => 'Handoff',
            'parent_workflow_id' => (string)$wf,
            'instructions' => "Leave a handoff note.\nPing the next agent.",
        ]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Handoff'")->fetchColumn();
        // #52 grammar: the task must be scoped to a workflow that holds the
        // status, so the member workflow comes first.
        $wf = $this->createWorkflow($admin, 'Tooltip flow');
        $admin->post('/?page=workflow_edit&id=' . $wf, ['action' => 'add_workflow_status', 'id' => (string)$wf, 'status_id' => (string)$id]);
        $task = $admin->createTask('Tooltip task', ['status_id' => (string)$id, 'workflow_id' => (string)$wf]);

        $tooltip = 'title="Instructions: Leave a handoff note.' . "\n" . 'Ping the next agent."';
        // The task page header badge (the default, uncoloured badge shape).
        $taskPage = $admin->taskPage($task);
        $this->assertTrue($taskPage->contains($tooltip), 'The task page badge carries the instructions tooltip, line break kept.');
        // #8: the kanban column header is the deliberate exception - the
        // hover-only title left that surface, the shared ? icon carries the
        // instructions there instead (see KanbanColumnHelpTest). The other
        // three surfaces keep the badge tooltip.
        // The statuses page row badge.
        $this->assertTrue($admin->get('/?page=statuses')->contains($tooltip), 'The statuses page row badge carries the instructions tooltip.');
        // The workflow edit page's kanban statuses table badge (the status
        // was created straight into the workflow - #51: a status always
        // belongs to a workflow, so no attach-detour exists any more).
        $this->assertTrue($admin->get('/?page=workflow_edit&id=' . $wf)->contains($tooltip), 'The workflow statuses table badge carries the instructions tooltip.');

        // A coloured status keeps the tooltip too - the title sits beside the
        // stored colour, in the same markup shape (the statuses page row).
        $admin->post('/?page=status_edit&id=' . $id, [
            'action' => 'edit_status', 'id' => (string)$id, 'name' => 'Handoff',
            'sort_order' => '5', 'color' => '#6f42c1', 'instructions' => 'Colour tooltip check.',
        ]);
        $this->assertTrue($admin->get('/?page=statuses')->contains('<span class="badge border" title="Instructions: Colour tooltip check." style="background-color:#6f42c1;color:#ffffff">Handoff</span>'), 'A coloured badge carries the tooltip beside the colour style.');
    }

    public function test_a_status_without_instructions_keeps_the_clean_badge(): void
    {
        // No instructions means no tooltip noise: the badge renders exactly
        // the markup it always had - on the default shape and the coloured
        // shape alike.
        $admin = $this->adminSession();
        $task = $admin->createTask('Clean badge task');

        $page = $admin->taskPage($task);
        // Release composition note (#218 v2 x #230): #230 changed the
        // uncoloured badge's default shape from the classic white badge to the
        // board's default status colour (gray on a fresh board), so this
        // guard's first expectation follows the composed contract - the gray
        // default shape - while the guard's own point (no instructions stored
        // = no tooltip anywhere, stable markup) is asserted unchanged.
        $this->assertTrue($page->contains('<span class="badge border" style="background-color:#6c757d;color:#ffffff">TODO</span>'), 'The uncoloured badge without instructions renders the default-colour shape (#230) without a title attribute.');
        $this->assertFalse($page->contains('title="Instructions:'), 'No badge on the page shows an instructions tooltip when nothing is stored.');
    }
}
