<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #186: the WIP move guard end to end, through the real HTTP forms.
 * The statuses of a wip=1 workflow leave every status-move surface for a
 * non-admin non-manager (AC1: the badge click-select, the edit form select,
 * the bulk move), the server refuses the crafted rest (AC3: set_task_status,
 * the quick change, the kanban drop, the bulk move, a crafted create), and
 * the one AC2 carve-out keeps a task already holding such a status editable
 * - the unchanged workflow+status pair re-saves, the original repro's
 * locked-edit shape dies. The administrators and the workflow's creator keep
 * full reach, and the #78 creator cross-workflow move stays intact for the
 * non-WIP workflows (AC4).
 */
final class WorkflowWipMoveGuardTest extends E2eTestCase
{
    /** Creates the fixture department once and returns its id (#51: every
     * workflow needs one). Direct SQL since #188: workspace-config creates
     * are manager/admin gated, and this fixture's subject is the move guard,
     * not the create gate. */
    private function fixtureDepartment(): int
    {
        $existing = TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'")->fetchColumn();
        if ($existing !== false) return (int)$existing;
        TestServer::pdo()->exec("INSERT INTO departments(name,description,created_by,created_at,updated_at) VALUES('Fixture dept','Fixture department.',1," . time() . ',' . time() . ')');
        $id = TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'")->fetchColumn();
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
     * creator-reach assertions honest. */
    private function createWorkflow(string $username, string $name): int
    {
        $dept = $this->fixtureDepartment();
        $pdo = TestServer::pdo();
        $s = $pdo->prepare('SELECT id FROM users WHERE username=?');
        $s->execute([$username]);
        $creatorId = (int)$s->fetchColumn();
        $s->closeCursor();
        $this->assertGreaterThan(0, $creatorId, 'The fixture creator exists.');
        $pdo->prepare('INSERT INTO workflows(name,description,department_id,dept_scope,sort_order,created_by,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)')
            ->execute([$name, 'WIP move fixture.', $dept, $dept, 99, $creatorId, time(), time()]);
        $s = $pdo->prepare('SELECT id FROM workflows WHERE name=?');
        $s->execute([$name]);
        return (int)$s->fetchColumn();
    }

    private function toggle(AppSession $session, int $id): int
    {
        return $session->post('/?page=workflows', ['action' => 'toggle_workflow_wip', 'id' => (string)$id])->status;
    }

    private function addStatus(AppSession $session, int $wf, string $name): int
    {
        $session->post('/?page=workflow_edit&id=' . $wf, [
            'action' => 'create_workflow_status', 'id' => (string)$wf, 'name' => $name, 'color' => '#6c757d', 'is_done' => '',
        ]);
        $s = TestServer::pdo()->prepare('SELECT id FROM statuses WHERE name=?');
        $s->execute([$name]);
        $id = (int)$s->fetchColumn();
        $this->assertGreaterThan(0, $id, 'The fixture status should have been stored.');
        return $id;
    }

    public function test_the_parked_wip_task_stays_editable_and_the_form_hides_the_other_wip_status(): void
    {
        // AC2 + AC1 (the edit form select) - the original repro's shape.
        $admin = $this->adminSession();
        $bob = $this->createUser('bob');
        $carol = $this->createUser('carol');
        $wf = $this->createWorkflow('bob', 'Secret build');
        $sid = $this->addStatus($admin, $wf, 'Secret status');
        $sid2 = $this->addStatus($admin, $wf, 'Draft status');
        $this->toggle($bob, $wf);
        $task = $bob->createTask('Draft carrier', ['workflow_id' => (string)$wf, 'status_id' => (string)$sid]);

        // carol's edit form: the task's own pair renders (AC2)...
        $form = $carol->get('/?page=edit&id=' . $task)->body;
        $this->assertMatchesRegularExpression('/<option value="' . $wf . '"[^>]*selected/', $form, 'The task\'s own WIP workflow stays offered (AC2).');
        $this->assertMatchesRegularExpression('/<option value="' . $sid . '"[^>]*selected/', $form, 'The task\'s own WIP status stays offered (AC2).');
        // ...but the workflow's OTHER status is not offered (AC1).
        $this->assertFalse(str_contains($form, '>Draft status<'), 'The other WIP status leaves the edit select (AC1).');

        // The unchanged pair re-saves: the locked-edit repro dies. The harness
        // auto-fills the stored composite, so the POST carries the exact
        // workflow+status pair the task holds.
        $carol->get('/?page=edit&id=' . $task);
        $save = $carol->post('/?page=edit&id=' . $task, [
            'action' => 'save_task', 'id' => (string)$task, 'title' => 'Draft carrier',
            'description' => 'Created by the test suite',
        ]);
        $this->assertSame(302, $save->status, 'AC2: the unchanged pair re-saves. Body: ' . substr($save->body, 0, 300));
        $row = TestServer::pdo()->query('SELECT workflow_id, status_id FROM tasks WHERE id=' . $task)->fetch();
        $this->assertSame([(string)$wf, (string)$sid], [(string)$row['workflow_id'], (string)$row['status_id']], 'the pair is untouched');
    }

    public function test_the_move_guards_refuse_a_crafted_wip_pick_and_the_admin_moves_freely(): void
    {
        // AC3 (+ the admin's full reach as the control). The crafted picks
        // ride the PARKED task - a task already on the WIP workflow - moving
        // it to the workflow's OTHER status: the #187 membership guard
        // passes (the status belongs to the task's own workflow), so the
        // refusal that fires is the #186 WIP one.
        $admin = $this->adminSession();
        $bob = $this->createUser('bob');
        $carol = $this->createUser('carol');
        $wf = $this->createWorkflow('bob', 'Secret build');
        $sid = $this->addStatus($admin, $wf, 'Secret status');
        $sid2 = $this->addStatus($admin, $wf, 'Draft status');
        $this->toggle($bob, $wf);
        $task = $admin->createTask('Parked fixture', ['workflow_id' => (string)$wf, 'status_id' => (string)$sid]);

        // the badge click-select: a crafted set_task_status to the other WIP status
        $carol->get('/?page=task&id=' . $task);
        $bad = $carol->post('/?page=task&id=' . $task, ['action' => 'set_task_status', 'id' => (string)$task, 'status_id' => (string)$sid2]);
        $this->assertSame(200, $bad->status, 'the refusal renders');
        $this->assertTrue($bad->contains('WIP workflow'), 'the refusal names the WIP rule');
        $this->assertSame($sid, (int)TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $task)->fetchColumn(), 'no move happened');

        // the quick change: the same refusal
        $bad2 = $carol->post('/?page=task&id=' . $task, ['action' => 'quick_task_changes', 'id' => (string)$task, 'status_id' => (string)$sid2, 'assignees' => []]);
        $this->assertSame(200, $bad2->status);
        $this->assertTrue($bad2->contains('WIP workflow'), 'the quick change refuses the WIP pick');

        // the kanban drop: the same refusal
        $bad3 = $carol->post('/?page=kanban', ['action' => 'move_kanban_task', 'id' => (string)$task, 'status_id' => (string)$sid2, 'order' => [(string)$task]]);
        $this->assertSame(200, $bad3->status);
        $this->assertTrue($bad3->contains('WIP workflow'), 'the drop refuses the WIP column');
        $this->assertSame($sid, (int)TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $task)->fetchColumn(), 'the drop moved nothing');

        // the bulk move: a crafted WIP target refuses the whole move
        $bad4 = $carol->post('/?page=tasks', ['action' => 'bulk_move_tasks', 'task_ids' => [(string)$task], 'bulk_status_id' => (string)$sid2]);
        $this->assertSame(200, $bad4->status);
        $this->assertTrue($bad4->contains('WIP workflow'), 'the bulk move refuses the WIP target');
        $this->assertSame($sid, (int)TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $task)->fetchColumn(), 'the bulk move moved nothing');

        // the control: the administrator moves the parked task to the other WIP status
        $admin->get('/?page=task&id=' . $task);
        $ok = $admin->post('/?page=task&id=' . $task, ['action' => 'set_task_status', 'id' => (string)$task, 'status_id' => (string)$sid2]);
        $this->assertSame(302, $ok->status, 'the administrator keeps full reach');
        $this->assertSame($sid2, (int)TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $task)->fetchColumn(), 'the admin\'s move landed');
    }

    public function test_a_crafted_wip_create_is_refused(): void
    {
        // AC3: the create leg - a WIP workflow's statuses accept no fresh task
        // for a non-admin non-manager.
        $admin = $this->adminSession();
        $bob = $this->createUser('bob');
        $carol = $this->createUser('carol');
        $wf = $this->createWorkflow('bob', 'Secret build');
        $sid = $this->addStatus($admin, $wf, 'Secret status');
        $this->toggle($bob, $wf);

        $carol->get('/?page=new');
        $bad = $carol->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => 'Crafted onto WIP',
            'description' => 'should be refused', 'workflow_id' => (string)$wf, 'status_id' => (string)$sid,
        ]);
        $this->assertSame(200, $bad->status, 'the refusal renders the create form');
        $this->assertTrue($bad->contains('WIP workflow'), 'the refusal names the WIP rule');
        $this->assertSame(0, (int)TestServer::pdo()->query("SELECT COUNT(*) FROM tasks WHERE title='Crafted onto WIP'")->fetchColumn(), 'no task row was written');
    }

    public function test_the_render_surfaces_drop_the_wip_statuses_for_a_non_manager(): void
    {
        // AC1: the task list's bulk move select and the row badge pickers -
        // the two move surfaces on the list page. (The FILTER card is a
        // viewing aid, not a status-move surface, and keeps its full list.)
        $admin = $this->adminSession();
        $bob = $this->createUser('bob');
        $carol = $this->createUser('carol');
        $wf = $this->createWorkflow('bob', 'Secret build');
        $sid = $this->addStatus($admin, $wf, 'Secret status');
        $this->toggle($bob, $wf);
        $task = $admin->createTask('Normal fixture');

        $list = $carol->get('/?page=tasks')->body;
        $this->assertSame(1, preg_match('/name="bulk_status_id".*?<\/select>/s', $list, $m), 'the bulk move select renders');
        $this->assertFalse(str_contains($m[0], 'Secret status'), 'AC1: the bulk move select drops the WIP status');
        $this->assertSame(1, preg_match_all('/data-tb-status-options.*?<\/select>/s', $list, $ms), 'the row badge editors render');
        foreach ($ms[0] as $opts) {
            $this->assertFalse(str_contains($opts, 'Secret status'), 'AC1: the badge picker drops the WIP status');
        }

        preg_match('/name="bulk_status_id".*?<\/select>/s', $admin->get('/?page=tasks')->body, $am);
        $this->assertTrue(str_contains($am[0], 'Secret status'), 'the administrator\'s bulk select keeps the full reach');
    }

    public function test_the_creator_cross_workflow_move_stays_intact_for_non_wip_workflows(): void
    {
        // AC4: the #78 cross-workflow move survives the #186 guard.
        $bob = $this->createUser('bob');
        $admin = $this->adminSession();
        $foreign = $this->createWorkflow('admin', 'Plain flow');
        $foreignStatus = $this->addStatus($admin, $foreign, 'Plain status');
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT wip FROM workflows WHERE id=' . $foreign)->fetchColumn(), 'the foreign workflow is not WIP (fresh default)');
        $task = $bob->createTask('Bob fixture'); // the seeded Delivery workflow

        $bob->get('/?page=task&id=' . $task);
        $moved = $bob->post('/?page=task&id=' . $task, ['action' => 'set_task_status', 'id' => (string)$task, 'status_id' => (string)$foreignStatus]);
        $this->assertSame(302, $moved->status, 'the task creator\'s cross-workflow move lands (#78 intact)');
        $this->assertSame($foreignStatus, (int)TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $task)->fetchColumn());
    }
}
