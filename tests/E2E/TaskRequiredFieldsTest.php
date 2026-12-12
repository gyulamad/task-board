<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #52: the task create/edit forms require the workflow, a status of it
 * and a project (AC1), the status picker scoping follows the workflow (AC2)
 * and the forms scope to the account's department assignment (AC4).
 * #175 retired the fresh-install bootstrap: schema.sql seeds nothing, so the
 * classic set this class works on is the HARNESS WORKSPACE FIXTURE
 * (Schema::seedClassicWorkspace in TestServer::resetDatabase) - the usable
 * board pin below guards the fixture itself, and the pristine empty install
 * shape is pinned by FreshInstallEmptyTest.
 *
 * The flow is the real one: the installer creates the first admin, the admin
 * form creates the extra accounts (with and without department picks), the
 * task form posts exactly what the browser would, and every refusal is
 * checked against the database (no row) plus the rendered flash naming why.
 */
final class TaskRequiredFieldsTest extends \TaskBoard\Tests\E2E\E2eTestCase
{
    /** @return array{id: int, status: int} the harness workspace's Delivery workflow and one of its statuses */
    private function bootstrap(): array
    {
        $pdo = TestServer::pdo();
        $wf = (int)$pdo->query("SELECT id FROM workflows WHERE name='Delivery'")->fetchColumn();
        $st = (int)$pdo->query("SELECT ws.status_id FROM workflow_statuses ws JOIN workflows w ON w.id=ws.workflow_id WHERE w.id=$wf ORDER BY ws.sort_order, ws.status_id")->fetchColumn();
        $pr = (int)$pdo->query("SELECT id FROM projects WHERE name='General'")->fetchColumn();
        return ['id' => $wf, 'status' => $st, 'project' => $pr];
    }

    private function postTask(AppSession $s, array $overrides = []): \TaskBoard\Tests\Support\HttpResponse
    {
        $b = $this->bootstrap();
        $fields = [
            'action' => 'save_task', 'id' => '0', 'title' => 'UAT52 required fields',
            'description' => 'Created by TaskRequiredFieldsTest',
            'workflow_id' => (string)$b['id'], 'status_id' => (string)$b['status'],
            'project_id' => (string)$b['project'], 'parent_id' => '', 'assignees' => [],
        ];
        $fields = array_merge($fields, $overrides); // overrides must win - '+' keeps the left array's values
        return $s->post('/?page=new', $fields);
    }

    private function taskCount(): int
    {
        return (int)TestServer::pdo()->query('SELECT COUNT(*) FROM tasks')->fetchColumn();
    }

    private function flashOn(string $path, AppSession $s): string
    {
        $body = $s->get($path)->body;
        preg_match('/<div class="alert[^"]*"[^>]*>(.*?)<\/div>/s', $body, $m);
        return trim(strip_tags((string)($m[1] ?? '')));
    }

    // ---- the harness workspace fixture (the #175 replacement of the #52
    // fresh-install bootstrap; the pristine empty install is
    // FreshInstallEmptyTest's territory) ----

    public function test_the_harness_workspace_is_a_usable_board(): void
    {
        $pdo = TestServer::pdo();
        $dept = $pdo->query("SELECT id FROM departments WHERE name='Software Development'")->fetchColumn();
        $this->assertNotFalse($dept, 'the workspace fixture department exists');
        $wf = $pdo->query('SELECT id FROM workflows WHERE name=\'Delivery\' AND department_id=' . (int)$dept)->fetchColumn();
        $this->assertNotFalse($wf, 'the workspace workflow belongs to the workspace department');
        $statuses = (int)$pdo->query('SELECT COUNT(*) FROM workflow_statuses WHERE workflow_id=' . (int)$wf)->fetchColumn();
        $this->assertSame(3, $statuses, 'the workspace workflow holds TODO/IN PROGRESS/DONE');
        $this->assertNotFalse($pdo->query("SELECT id FROM projects WHERE name='General'")->fetchColumn(), 'the workspace project exists - the task form requires one');
        // the first sign-in can immediately create a task through the real form
        $s = $this->adminSession();
        $tid = $s->createTask('First task on the workspace board');
        $row = TestServer::pdo()->query('SELECT workflow_id, project_id FROM tasks WHERE id=' . $tid)->fetch();
        $this->assertNotFalse($row, 'the first task saves');
        $this->assertSame($wf, (int)$row['workflow_id'], 'the first task carries the workspace workflow');
    }

    // ---- AC1: the required fields, server side ----

    public function test_a_create_without_a_workflow_is_refused(): void
    {
        $s = $this->adminSession();
        $before = $this->taskCount();
        $r = $this->postTask($s, ['workflow_id' => '']);
        $this->assertSame(200, $r->status, 'the refusal re-renders the form (200), it never saves');
        $this->assertSame($before, $this->taskCount(), 'no task row is created');
        $this->assertStringContainsString('Choose a workflow for the task.', $r->body, 'the page names the missing workflow');
    }

    public function test_a_create_without_a_project_is_refused(): void
    {
        $s = $this->adminSession();
        $before = $this->taskCount();
        $r = $this->postTask($s, ['project_id' => '']);
        $this->assertSame(200, $r->status, 'the refusal re-renders the form (200), it never saves');
        $this->assertSame($before, $this->taskCount(), 'no task row is created');
        $this->assertStringContainsString('Choose a project for the task.', $r->body, 'the page names the missing project');
    }

    public function test_a_create_with_a_status_outside_the_workflow_is_refused(): void
    {
        $s = $this->adminSession();
        // A status FOREIGN to the bootstrap workflow - created under a second
        // workflow's membership. A bare orphan INSERT would be migrated into
        // the first workflow by the #51 heal on the next request (the create
        // would then be a legal save), so the membership rides with the row.
        $pdo = TestServer::pdo();
        $pdo->exec("INSERT INTO workflows(name,dept_scope,department_id,sort_order,created_at,updated_at) SELECT 'FOREIGN FLOW',1,id,9,0,0 FROM departments ORDER BY id LIMIT 1");
        $wf2 = (int)$pdo->query("SELECT id FROM workflows WHERE name='FOREIGN FLOW'")->fetchColumn();
        $pdo->exec("INSERT INTO statuses (name, sort_order, is_done) VALUES ('FOREIGN', 9, 0)");
        $foreign = (int)$pdo->query("SELECT id FROM statuses WHERE name='FOREIGN'")->fetchColumn();
        $pdo->exec("INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES($wf2,$foreign,1)");
        $before = $this->taskCount();
        $r = $this->postTask($s, ['status_id' => (string)$foreign]);
        $this->assertSame(200, $r->status, 'the refusal re-renders the form (200), it never saves');
        $this->assertSame($before, $this->taskCount(), 'no task row is created');
        $this->assertStringContainsString('does not belong to the selected workflow', $r->body, 'the page names the foreign status');
    }

    public function test_a_create_with_all_three_required_picks_saves(): void
    {
        $s = $this->adminSession();
        $b = $this->bootstrap();
        $r = $this->postTask($s);
        $this->assertSame(302, $r->status);
        $row = TestServer::pdo()->query('SELECT workflow_id, status_id, project_id FROM tasks ORDER BY id DESC LIMIT 1')->fetch();
        $this->assertNotFalse($row);
        $this->assertSame($b['id'], (int)$row['workflow_id']);
        $this->assertSame($b['status'], (int)$row['status_id']);
        $this->assertSame($b['project'], (int)$row['project_id']);
    }

    public function test_an_edit_refuses_a_foreign_status_and_keeps_the_row(): void
    {
        $s = $this->adminSession();
        $tid = $s->createTask('Edit scope probe');
        // Same foreign shape as the create test: the status joins a second
        // workflow, so the #51 heal never re-homes it before the save.
        $pdo = TestServer::pdo();
        $pdo->exec("INSERT INTO workflows(name,dept_scope,department_id,sort_order,created_at,updated_at) SELECT 'FOREIGN FLOW',1,id,9,0,0 FROM departments ORDER BY id LIMIT 1");
        $wf2 = (int)$pdo->query("SELECT id FROM workflows WHERE name='FOREIGN FLOW'")->fetchColumn();
        $pdo->exec("INSERT INTO statuses (name, sort_order, is_done) VALUES ('FOREIGN', 9, 0)");
        $foreign = (int)$pdo->query("SELECT id FROM statuses WHERE name='FOREIGN'")->fetchColumn();
        $pdo->exec("INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES($wf2,$foreign,1)");
        $b = $this->bootstrap();
        $r = $s->post('/?page=edit&id=' . $tid, [
            'action' => 'save_task', 'id' => (string)$tid, 'title' => 'Edit scope probe',
            'description' => 'Created by the test suite', 'workflow_id' => (string)$b['id'],
            'status_id' => (string)$foreign, 'project_id' => (string)$b['project'],
            'parent_id' => '', 'assignees' => [],
        ]);
        $this->assertSame(200, $r->status, 'the refusal re-renders the edit form, it never saves');
        $row = TestServer::pdo()->query('SELECT status_id, title FROM tasks WHERE id=' . $tid)->fetch();
        $this->assertSame($b['status'], (int)$row['status_id'], 'the foreign status was refused - the row keeps its status');
    }

    // ---- AC1 UI side: the form carries the required attributes ----

    public function test_the_create_form_requires_workflow_status_and_project(): void
    {
        $s = $this->adminSession();
        $body = $s->get('/?page=new')->body;
        $this->assertMatchesRegularExpression('/name="workflow_id"[^>]*required/s', $body, 'the workflow select is required');
        $this->assertMatchesRegularExpression('/name="status_id"[^>]*required/s', $body, 'the status select is required');
        $this->assertMatchesRegularExpression('/name="project_id"[^>]*required/s', $body, 'the project select is required');
        $this->assertStringNotContainsString('None (classic board)', $body, 'the classic-board escape is retired from the task form');
        $this->assertStringNotContainsString('tb_confirm_no_project', $body, 'the no-project confirm is gone - the field is required');
    }

    // ---- AC2/AC4: what the forms offer ----

    public function test_the_status_list_carries_the_workflow_membership_data(): void
    {
        $s = $this->adminSession();
        $body = $s->get('/?page=new')->body;
        preg_match('/<select[^>]*name="status_id"[^>]*>(.*?)<\/select>/s', $body, $m);
        $this->assertNotEmpty($m, 'the status select renders');
        $this->assertMatchesRegularExpression('/data-wf="\d+/', (string)$m[1], 'every status option carries its workflow membership (the picker narrows client-side)');
    }

    public function test_admin_sees_every_workflow_and_department_on_the_form(): void
    {
        $s = $this->adminSession();
        // a second department + workflow the admin is not assigned to
        TestServer::pdo()->exec("INSERT INTO departments (name) VALUES ('Ops')");
        $d2 = (int)TestServer::pdo()->query("SELECT id FROM departments WHERE name='Ops'")->fetchColumn();
        TestServer::pdo()->exec('INSERT INTO workflows (name, department_id, sort_order) VALUES (\'Operations\', ' . $d2 . ', 2)');
        $body = $s->get('/?page=new')->body;
        preg_match('/<select[^>]*name="workflow_id"[^>]*>(.*?)<\/select>/s', $body, $m);
        $this->assertMatchesRegularExpression('/Delivery/', (string)$m[1], 'the bootstrap workflow is offered');
        $this->assertMatchesRegularExpression('/Operations/', (string)$m[1], 'an administrator sees every workflow (AC4)');
        preg_match('/<select[^>]*id="task-department-scope"[^>]*>(.*?)<\/select>/s', $body, $dm);
        $this->assertMatchesRegularExpression('/Ops/', (string)$dm[1], 'an administrator sees every department (AC4)');
    }

    public function test_a_user_without_assignment_sees_no_scoped_options(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=users', [
            'action' => 'add_user', 'username' => 'plain', 'display_name' => 'Plain',
            'password' => 'UserPass12345', 'role' => 'user', 'superior_id' => '', 'departments' => [],
        ]);
        $plain = new AppSession('plain', 'UserPass12345');
        $body = $plain->get('/?page=new')->body;
        preg_match('/<select[^>]*name="workflow_id"[^>]*>(.*?)<\/select>/s', $body, $m);
        $this->assertNotFalse($m, 'the workflow select renders');
        preg_match_all('/<option value="(\d+)"/', (string)$m[1], $os);
        $this->assertSame([], array_map('intval', $os[1] ?? []), 'no workflow ids are offered to an account with no department assignment (AC4)');
        preg_match('/<select[^>]*id="task-department-scope"[^>]*>(.*?)<\/select>/s', $body, $dm);
        preg_match_all('/<option value="(\d+)"/', (string)($dm[1] ?? ''), $ds);
        $this->assertSame([], array_map('intval', $ds[1] ?? []), 'no department ids are offered (AC4)');
    }

    public function test_a_user_sees_only_their_assigned_departments_workflows(): void
    {
        $admin = $this->adminSession();
        TestServer::pdo()->exec("INSERT INTO departments (name) VALUES ('Ops')");
        $d2 = (int)TestServer::pdo()->query("SELECT id FROM departments WHERE name='Ops'")->fetchColumn();
        TestServer::pdo()->exec('INSERT INTO workflows (name, department_id, sort_order) VALUES (\'Operations\', ' . $d2 . ', 2)');
        TestServer::pdo()->exec("INSERT INTO statuses (name, sort_order, is_done) VALUES ('OPS-OPEN', 1, 0)");
        $st2 = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='OPS-OPEN'")->fetchColumn();
        TestServer::pdo()->exec('INSERT INTO workflow_statuses (workflow_id, status_id) SELECT id, ' . $st2 . ' FROM workflows WHERE name=\'Operations\'');
        // the admin assigns ONLY Dev (department 1) on the user form
        $dev = (int)TestServer::pdo()->query("SELECT id FROM departments WHERE name='Software Development'")->fetchColumn();
        $admin->post('/?page=users', [
            'action' => 'add_user', 'username' => 'dev', 'display_name' => 'Dev',
            'password' => 'UserPass12345', 'role' => 'user', 'superior_id' => '',
            'departments' => [(string)$dev],
        ]);
        $uid = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='dev'")->fetchColumn();
        $saved = TestServer::pdo()->query('SELECT department_id FROM user_departments WHERE user_id=' . $uid)->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([$dev], array_map('intval', $saved), 'the create form\'s department picks save');
        $dev_session = new AppSession('dev', 'UserPass12345');
        $body = $dev_session->get('/?page=new')->body;
        preg_match('/<select[^>]*name="workflow_id"[^>]*>(.*?)<\/select>/s', $body, $m);
        $this->assertMatchesRegularExpression('/Delivery/', (string)$m[1], 'the assigned department\'s workflow is offered');
        $this->assertDoesNotMatchRegularExpression('/Operations/', (string)$m[1], 'the other department\'s workflow is NOT offered (AC4)');
        preg_match('/<select[^>]*name="status_id"[^>]*>(.*?)<\/select>/s', $body, $sm);
        $this->assertDoesNotMatchRegularExpression('/OPS-OPEN/', (string)$sm[1], 'the other workflow\'s status is NOT offered (AC4)');
    }

    public function test_the_user_edit_form_round_trips_the_assignment(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=users', [
            'action' => 'add_user', 'username' => 'roundtrip', 'display_name' => 'RT',
            'password' => 'UserPass12345', 'role' => 'user', 'superior_id' => '', 'departments' => [],
        ]);
        $uid = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='roundtrip'")->fetchColumn();
        $dev = (int)TestServer::pdo()->query("SELECT id FROM departments WHERE name='Software Development'")->fetchColumn();
        $admin->post('/?page=user&id=' . $uid, [
            'action' => 'edit_user', 'id' => (string)$uid, 'username' => 'roundtrip',
            'display_name' => 'RT', 'role' => 'user', 'superior_id' => '',
            'departments' => [(string)$dev],
        ]);
        $this->assertSame([$dev], array_map('intval', TestServer::pdo()->query('SELECT department_id FROM user_departments WHERE user_id=' . $uid)->fetchAll(\PDO::FETCH_COLUMN)), 'the edit form\'s department picks save');
        // and the edit form pre-ticks the saved picks
        $body = $admin->get('/?page=user&id=' . $uid)->body;
        $this->assertMatchesRegularExpression('/name="departments\[\]" value="' . $dev . '"[^>]*checked/', $body, 'the saved assignment renders pre-ticked');
    }
}
