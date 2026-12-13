<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #45: the per-workflow WIP switch. WIP on = the workflow is visible to
 * its creator and administrators only, on every workflow surface (kanban
 * picker and board, task form Workflow field, Workflows list/edit page).
 * WIP off (the default, so existing workflows change nothing) = visible to
 * everyone. Tasks scoped to a WIP workflow keep rendering for everyone.
 */
final class WorkflowWipTest extends E2eTestCase
{
    /** Creates the fixture department once and returns its id (#51: every
     * workflow needs one). Direct SQL since #188: workspace-config creates
     * are manager/admin gated, and this fixture's subject is the WIP
     * visibility switch, not the create gate. */
    private function fixtureDepartment(): int
    {
        $existing = TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'")->fetchColumn();
        if ($existing !== false) return (int)$existing;
        TestServer::pdo()->exec("INSERT INTO departments(name,description,created_by,created_at,updated_at) VALUES('Fixture dept','Fixture department.',1," . time() . ',' . time() . ')');
        $row = TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'");
        $id = $row->fetchColumn();
        $row->closeCursor();
        $this->assertNotFalse($id, 'The fixture department should have been stored.');
        return (int)$id;
    }

    private function createUser(string $username): AppSession
    {
        $this->adminSession();
        $response = $this->admin->post('/?page=users', [
            'action' => 'add_user', 'username' => $username, 'display_name' => ucfirst($username),
            'password' => $username . 'Pass12345', 'role' => 'user',
        ]);
        $this->assertSame(302, $response->status, 'Creating the test user must succeed.');
        return new AppSession($username, $username . 'Pass12345');
    }

    /** Creates the fixture workflow with $username as its creator (the #45
     * owner-reach axis the WIP tests pin). Direct SQL since #188: the
     * workflow CREATE is manager/admin gated, and these fixtures need a
     * plain-user CREATOR - the legacy pre-#188 row shape - to keep the
     * owner-reach assertions honest. */
    private function createWorkflow(string $username, string $name): int
    {
        // #51: the department is required - the fixture files every workflow
        // under the one fixture department.
        $dept = $this->fixtureDepartment();
        $pdo = TestServer::pdo();
        $s = $pdo->prepare('SELECT id FROM users WHERE username=?');
        $s->execute([$username]);
        $creatorId = (int)$s->fetchColumn();
        $s->closeCursor();
        $this->assertGreaterThan(0, $creatorId, 'The fixture creator exists.');
        $pdo->prepare('INSERT INTO workflows(name,description,department_id,dept_scope,sort_order,created_by,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)')
            ->execute([$name, 'WIP fixture.', $dept, $dept, 99, $creatorId, time(), time()]);
        $s = $pdo->prepare('SELECT id FROM workflows WHERE name=?');
        $s->execute([$name]);
        return (int)$s->fetchColumn();
    }

    private function toggle(AppSession $session, int $id): int
    {
        return $session->post('/?page=workflows', ['action' => 'toggle_workflow_wip', 'id' => (string)$id])->status;
    }

    private function wip(int $id): int
    {
        return (int)TestServer::pdo()->query('SELECT wip FROM workflows WHERE id=' . $id)->fetchColumn();
    }

    public function test_a_new_workflow_is_visible_to_everyone_by_default(): void
    {
        $admin = $this->adminSession();
        $bob = $this->createUser('bob');
        $wf = $this->createWorkflow('admin', 'Plain flow');
        $this->assertSame(0, $this->wip($wf), 'The default is WIP off.');
        $this->assertTrue($bob->get('/?page=kanban')->contains('Plain flow'), 'The picker offers it to everyone.');
        $this->assertSame(200, $bob->get('/?page=kanban&workflow=' . $wf)->status, 'Its board opens for everyone.');
        $this->assertTrue($bob->get('/?page=workflows')->contains('Plain flow'), 'The list shows it to everyone.');
        // #52 (AC4): the task create/edit forms scope to the assigned
        // departments - a department-less workflow offers itself to
        // administrators only, and bob (no assignment) gets an empty workflow
        // select on the create form.
        $this->assertFalse($bob->get('/?page=new')->contains('Plain flow'), 'The department-less workflow stays off a non-admin\'s task form (AC4).');
        $this->assertTrue($admin->get('/?page=new')->contains('Plain flow'), 'The task form offers it to the administrator.');
    }

    public function test_the_column_self_heals_with_a_visible_default_on_existing_workflows(): void
    {
        $admin = $this->adminSession();
        $bob = $this->createUser('bob');
        $wf = $this->createWorkflow('admin', 'Legacy flow');
        $pdo = TestServer::pdo();
        $pdo->exec('UPDATE workflows SET wip=0');
        $this->assertTrue($bob->get('/?page=kanban')->contains('Legacy flow'), 'WIP off keeps the pre-#45 behaviour.');
        $this->assertSame(0, $this->wip($wf));
    }

    public function test_a_wip_workflow_is_hidden_from_other_users_on_every_workflow_surface(): void
    {
        $admin = $this->adminSession();
        $bob = $this->createUser('bob');
        $carol = $this->createUser('carol');
        $wf = $this->createWorkflow('bob', 'Bobs draft');
        $this->toggle($bob, $wf);
        $this->assertSame(1, $this->wip($wf), 'The creator switches WIP on.');

        // Owner and admin still see and open it everywhere (the create form
        // follows the AC4 department scope - pinned separately below).
        foreach ([$bob, $admin] as $who) {
            $this->assertTrue($who->get('/?page=kanban')->contains('Bobs draft'), 'Picker for owner/admin.');
            $this->assertSame(200, $who->get('/?page=kanban&workflow=' . $wf)->status, 'Board for owner/admin.');
            $this->assertTrue($who->get('/?page=workflows')->contains('Bobs draft'), 'List for owner/admin.');
            $this->assertSame(200, $who->get('/?page=workflow_edit&id=' . $wf)->status, 'Edit page for owner/admin.');
        }
        // #52 (AC4): on the create form the department scope wins - bob holds
        // no department assignment, so his form offers no workflow at all; the
        // administrator's form still offers the WIP pick.
        $this->assertFalse($bob->get('/?page=new')->contains('Bobs draft'), 'The create form scopes bob\'s options to his (empty) assignment (AC4).');
        $this->assertTrue($admin->get('/?page=new')->contains('Bobs draft'), 'Task form for the administrator.');
        // The owner keeps the workflow where it acts: a task scoped to it stays
        // editable - the edit form re-offers the task's own workflow whatever
        // the assignment.
        $admin->post('/?page=workflow_edit&id=' . $wf, [
            'action' => 'create_workflow_status', 'id' => (string)$wf, 'name' => 'Draft status',
        ]);
        $draftStatus = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Draft status'")->fetchColumn();
        $carrier = $admin->createTask('Draft carrier', ['workflow_id' => (string)$wf, 'status_id' => (string)$draftStatus]);
        $this->assertTrue($bob->get('/?page=edit&id=' . $carrier)->contains('Bobs draft'), 'The task\'s own workflow stays selectable on the edit form (owner rescue).');

        // Any other user sees none of it.
        $this->assertFalse($carol->get('/?page=kanban')->contains('Bobs draft'), 'Picker hides it.');
        $this->assertSame(404, $carol->get('/?page=kanban&workflow=' . $wf)->status, 'Board is not reachable.');
        $this->assertFalse($carol->get('/?page=new')->contains('Bobs draft'), 'Task form hides it.');
        $this->assertFalse($carol->get('/?page=workflows')->contains('Bobs draft'), 'List hides it.');
        $this->assertSame(404, $carol->get('/?page=workflow_edit&id=' . $wf)->status, 'Edit page is not reachable.');
    }

    public function test_the_toggle_is_owner_or_admin_only_and_reversible(): void
    {
        $admin = $this->adminSession();
        $bob = $this->createUser('bob');
        $carol = $this->createUser('carol');
        $wf = $this->createWorkflow('bob', 'Bobs flow');

        $this->assertSame(200, $this->toggle($carol, $wf), 'A stranger gets the error page.');
        $this->assertSame(0, $this->wip($wf), 'A stranger cannot toggle it.');
        $this->toggle($admin, $wf);
        $this->assertSame(1, $this->wip($wf), 'An administrator can.');
        $this->toggle($bob, $wf);
        $this->assertSame(0, $this->wip($wf), 'The owner switches it back off.');
        $this->assertTrue($carol->get('/?page=kanban')->contains('Bobs flow'), 'Visible to everyone again.');
    }

    public function test_tasks_in_a_wip_workflow_stay_reachable_for_everyone(): void
    {
        $admin = $this->adminSession();
        $bob = $this->createUser('bob');
        $carol = $this->createUser('carol');
        $wf = $this->createWorkflow('bob', 'Hidden flow');
        $status = $admin->post('/?page=workflow_edit&id=' . $wf, [
            'action' => 'create_workflow_status', 'id' => (string)$wf, 'name' => 'Hidden status', 'color' => '#6c757d', 'is_done' => '',
        ]);
        $this->assertSame(302, $status->status);
        $sid = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Hidden status'")->fetchColumn();
        $created = $bob->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => 'Task in WIP flow', 'description' => 'x',
            'status_id' => (string)$sid, 'workflow_id' => (string)$wf, 'parent_id' => '', 'assignees' => [],
        ]);
        $this->assertSame(302, $created->status, 'The task saves. Body: ' . substr($created->body, 0, 300));
        preg_match('/page=task&id=(\d+)/', (string)$created->header('location'), $m);
        $taskId = (int)$m[1];
        $this->toggle($bob, $wf);

        $page = $carol->taskPage($taskId);
        $this->assertSame(200, $page->status, 'The task page still renders for others - no dead link.');
        $this->assertTrue($page->contains('Task in WIP flow'));
        $this->assertTrue($carol->get('/?page=tasks')->contains('Task in WIP flow'), 'Still on the task list.');

        // Editing as the owner keeps the workflow scope on the form.
        $edit = $bob->get('/?page=edit&id=' . $taskId);
        $this->assertMatchesRegularExpression('/<option value="' . $wf . '"[^>]*selected/', $edit->body, 'The owner form keeps the workflow selected.');
        // An editor who cannot see the workflow still gets its current value, so saving never un-scopes the task.
        $other = $carol->get('/?page=edit&id=' . $taskId);
        $this->assertMatchesRegularExpression('/<option value="' . $wf . '"[^>]*selected/', $other->body, 'The current workflow stays selected for another editor.');
    }
}
