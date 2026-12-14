<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #201: the Administration/Task statuses page (?page=statuses) is
 * retired - the per-workflow surfaces already covered rename, colour,
 * reorder, the start default and the parent workflow, so the only capability
 * the page uniquely carried (status DELETION) is re-pointed to the status
 * edit page with the exact same guards, and every entry point is gone.
 *
 * This suite pins the removal itself:
 *  - the route answers like an unknown page (the task list fall-through) for
 *    every account, and the status editor markup is nowhere on it;
 *  - the retired entry points render nowhere (hub card, nav entry, kanban
 *    head button) and no rendered surface names the removed route;
 *  - the delete re-point: the status edit page carries the delete button,
 *    the same delete_status action with the same guard rails (a status tasks
 *    still use, one named as a finish option's next status and the last
 *    remaining status cannot be deleted), the finish-option cleanup rides
 *    the DB cascade, and a successful delete lands on the owning workflow's
 *    editor;
 *  - the reorder_statuses action is retired with its page (a crafted POST
 *    answers the plain fall-through and changes nothing);
 *  - the two user-visible texts that still named the page are reworded (the
 *    workflow editor's create-status flash, the Settings default-colour
 *    note).
 */
final class StatusPageRemovalTest extends E2eTestCase
{
    /** Creates the fixture department once and returns its id (#51: every workflow needs one). */
    private function fixtureDepartment(AppSession $session): int
    {
        $existing = TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'")->fetchColumn();
        if ($existing !== false) return (int)$existing;
        $session->get('/?page=department_new');
        $session->post('/?page=department_new', [
            'action' => 'save_department', 'id' => '0', 'name' => 'Fixture dept', 'description' => 'Fixture department.',
        ]);
        $id = TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'")->fetchColumn();
        $this->assertNotFalse($id, 'The fixture department should have been stored.');
        return (int)$id;
    }

    /** Creates a workflow through the real form and returns its id. */
    private function createWorkflow(AppSession $session, string $name): int
    {
        $session->get('/?page=workflow_new');
        $session->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'id' => '0', 'name' => $name,
            'description' => 'A kanban definition.', 'department_id' => (string)$this->fixtureDepartment($session),
        ]);
        $id = TestServer::pdo()->query("SELECT id FROM workflows WHERE name='$name'")->fetchColumn();
        $this->assertNotFalse($id, 'The workflow should have been stored.');
        return (int)$id;
    }

    /** Creates a fresh status through the workflow editor and returns its id. */
    private function createStatus(AppSession $session, int $workflowId, string $name): int
    {
        $session->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'create_workflow_status', 'id' => (string)$workflowId, 'name' => $name,
        ]);
        $q = TestServer::pdo()->prepare('SELECT s.id FROM statuses s JOIN workflow_statuses ws ON ws.status_id=s.id WHERE s.name=? AND ws.workflow_id=?');
        $q->execute([$name, $workflowId]);
        $id = $q->fetchColumn();
        $q->closeCursor();
        $this->assertNotFalse($id, 'Fresh status ' . $name . ' should have joined workflow ' . $workflowId);
        return (int)$id;
    }

    public function test_the_route_answers_like_an_unknown_page_for_every_account(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=users', [
            'action' => 'add_user', 'username' => 'remover',
            'display_name' => 'Remover User', 'password' => 'RemoverPass12345', 'role' => 'user',
        ]);

        foreach ([['admin', 'AdminPass1234'], ['remover', 'RemoverPass12345']] as [$u, $p]) {
            $page = (new AppSession($u, $p))->get('/?page=statuses');
            $this->assertSame(200, $page->status, $u . ' gets the unknown-page fall-through, not a 403 or an editor.');
            $this->assertTrue($page->contains('id="tb-list-region"'), $u . ' lands on the task list, exactly like ?page=nonexistent.');
            $this->assertFalse($page->contains('id="status-edit-name"'), 'No editor markup on the fall-through.');
            $this->assertFalse($page->contains('Labels, display order, completion flag and colour'), 'The retired page head is nowhere.');
        }

        // The control: a genuinely unknown page renders the same list.
        $unknown = $admin->get('/?page=nonexistent');
        $this->assertSame(200, $unknown->status);
        $this->assertTrue($unknown->contains('id="tb-list-region"'));
    }

    public function test_no_rendered_surface_names_the_removed_route(): void
    {
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Removal flow');
        $statusId = $this->createStatus($admin, $wf, 'PINNED');

        foreach (['/?page=tasks', '/?page=kanban', '/?page=admin', '/?page=settings',
                  '/?page=workflow_edit&id=' . $wf, '/?page=status_edit&id=' . $statusId,
                  '/?page=statuses', '/?page=workflows'] as $url) {
            $page = $admin->get($url);
            $this->assertSame(200, $page->status, $url . ' renders.');
            $this->assertStringNotContainsString('page=statuses&', $page->body, $url . ' carries no statuses-page link with params.');
            $this->assertStringNotContainsString('href="?page=statuses"', $page->body, $url . ' carries no link to the removed route.');
            $this->assertStringNotContainsString('href="?page=statuses&amp;"', $page->body, $url . ' carries no escaped link to the removed route.');
        }
    }

    public function test_the_delete_rides_the_status_edit_page_with_its_guards(): void
    {
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Delete repoint flow');
        $statusId = $this->createStatus($admin, $wf, 'DELETE ME');

        // The page renders the delete form (the ONE deletion surface now).
        $page = $admin->get('/?page=status_edit&id=' . $statusId);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('name="action" value="delete_status"'), 'The delete form rides the status edit page.');
        $this->assertTrue($page->contains('Delete status'), 'The delete button renders.');

        // The same in-use guard: a task holding the status refuses the delete.
        $taskId = $admin->createTask('Guard task', ['workflow_id' => (string)$wf, 'status_id' => (string)$statusId]);
        $refused = $admin->post('/?page=status_edit&id=' . $statusId, ['action' => 'delete_status', 'id' => (string)$statusId]);
        $this->assertSame(200, $refused->status);
        $this->assertTrue($refused->contains('&#039;DELETE ME&#039;: 1 task still uses this status.'), 'The guard message is unchanged on the new surface.');
        $this->assertSame('1', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM statuses WHERE id=' . $statusId)->fetchColumn(), 'The status survived.');

        // Move the task away (archiving keeps the row and the guard honest),
        // then delete again: the 302 lands on the owning workflow.
        $parkingId = $this->createStatus($admin, $wf, 'PARKING');
        $moved = $admin->post('/?page=edit&id=' . $taskId, [
            'action' => 'save_task', 'id' => (string)$taskId,
            'title' => 'Guard task', 'description' => 'Created by the test suite',
            'workflow_id' => (string)$wf, 'status_id' => (string)$parkingId,
            'project_id' => (string)TestServer::pdo()->query('SELECT id FROM projects ORDER BY id LIMIT 1')->fetchColumn(),
        ]);
        $this->assertSame(302, $moved->status, 'The move away succeeds.');
        $deleted = $admin->post('/?page=status_edit&id=' . $statusId, ['action' => 'delete_status', 'id' => (string)$statusId]);
        $this->assertSame(302, $deleted->status);
        $this->assertStringContainsString('?page=workflow_edit&id=' . $wf, (string)$deleted->header('location'), 'The delete lands on the owning workflow\'s editor.');
        $landing = $admin->get((string)$deleted->header('location'));
        $this->assertTrue($landing->contains('Status deleted.'), 'The flash renders on the workflow editor.');
        $this->assertSame('0', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM statuses WHERE id=' . $statusId)->fetchColumn(), 'The status row is gone.');
    }

    public function test_the_delete_cleans_the_finish_options_and_respects_the_next_status_guard(): void
    {
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Cleanup flow');
        $statusId = $this->createStatus($admin, $wf, 'OPTION HOLDER');

        // A finish option on the status + one naming another status as its
        // next target: the delete must refuse while the next-status reference
        // stands, then clean both the status and its own options (the DB
        // cascade the same save always rode).
        $admin->post('/?page=status_edit&id=' . $statusId, [
            'action' => 'add_status_outcome', 'id' => (string)$statusId,
            'label' => 'Ship it', 'next_status_id' => '3', 'assign_mode' => 'unassign',
        ]);
        $this->assertSame('1', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM status_outcomes WHERE status_id=' . $statusId)->fetchColumn(), 'The fixture option stored.');

        $refused = $admin->post('/?page=status_edit&id=' . $statusId, ['action' => 'delete_status', 'id' => '3']);
        $this->assertSame(200, $refused->status);
        $this->assertTrue($refused->contains('finish option'), 'The next-status guard still names the finish option.');

        // Free the reference, delete the holder: its own options ride along.
        TestServer::pdo()->exec('DELETE FROM status_outcomes WHERE status_id=1');
        $deleted = $admin->post('/?page=status_edit&id=' . $statusId, ['action' => 'delete_status', 'id' => (string)$statusId]);
        $this->assertSame(302, $deleted->status);
        $this->assertSame('0', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM status_outcomes WHERE status_id=' . $statusId)->fetchColumn(), 'The finish options never outlive their status.');
        $this->assertSame('0', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM status_workers WHERE status_id=' . $statusId)->fetchColumn(), 'The worker pool never outlives its status.');
    }

    public function test_the_last_remaining_status_cannot_be_deleted_from_the_edit_page(): void
    {
        $admin = $this->adminSession();
        // The fresh schema seeds TODO / IN PROGRESS / DONE. Delete two of
        // them through the new surface, then refuse the last one.
        $ids = array_map('intval', TestServer::pdo()->query('SELECT id FROM statuses ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertGreaterThanOrEqual(3, count($ids), 'The seeded board holds at least three statuses.');

        foreach (array_slice($ids, 1) as $id) {
            $deleted = $admin->post('/?page=status_edit&id=' . $id, ['action' => 'delete_status', 'id' => (string)$id]);
            $this->assertSame(302, $deleted->status, 'An unused seeded status deletes through the new surface.');
        }
        $last = $ids[0];
        $this->assertSame('1', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM statuses')->fetchColumn(), 'Exactly one status remains.');

        $refused = $admin->post('/?page=status_edit&id=' . $last, ['action' => 'delete_status', 'id' => (string)$last]);
        $this->assertSame(200, $refused->status);
        $this->assertTrue($refused->contains('at least one status must remain.'), 'The last-remaining guard rides the new surface.');
        $this->assertSame('1', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM statuses')->fetchColumn(), 'The last status survived.');
    }

    public function test_the_reorder_statuses_action_is_retired_with_its_page(): void
    {
        $admin = $this->adminSession();
        $before = TestServer::pdo()->query('SELECT id, sort_order FROM statuses ORDER BY id')->fetchAll();

        // A crafted POST to the retired action: no branch matches anymore, so
        // the request falls through to the task list and changes nothing.
        $response = $admin->post('/?page=statuses', ['action' => 'reorder_statuses', 'order' => ['3', '2', '1']]);
        $this->assertSame(200, $response->status, 'The action is gone - the request falls through to the unknown-page render.');
        $this->assertTrue($response->contains('id="tb-list-region"'), 'The fall-through renders the task list.');
        $after = TestServer::pdo()->query('SELECT id, sort_order FROM statuses ORDER BY id')->fetchAll();
        $this->assertSame($before, $after, 'The stored order is untouched by the retired action.');
    }

    public function test_the_texts_no_longer_name_the_removed_page(): void
    {
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Wording flow');

        // The workflow editor's create-status flash points at the status
        // edit page now.
        $admin->post('/?page=workflow_edit&id=' . $wf, ['action' => 'create_workflow_status', 'id' => (string)$wf, 'name' => 'WORDED']);
        $landing = $admin->get('/?page=workflow_edit&id=' . $wf);
        $this->assertTrue($landing->contains('its status edit page can rename or colour it'), 'The flash reworded (#201).');
        $this->assertFalse($landing->contains('the statuses page can rename'), 'The old flash wording is gone.');

        // The Settings default-colour note points at the status edit pages.
        $settings = $admin->get('/?page=settings');
        $this->assertTrue($settings->contains("managed on each status's edit page"), 'The Settings note reworded (#201).');
        $this->assertFalse($settings->contains('managed on the Task statuses page'), 'The old note is gone.');
    }
}
