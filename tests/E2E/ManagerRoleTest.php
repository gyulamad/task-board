<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #188 (manager user role), end to end on the deployed application:
 * the third role tier between user and administrator. A manager runs the
 * workspace config - workflows, departments, projects, templates and
 * know-hows - while a plain user is refused on the creates and keeps the
 * creator carve-out on their own rows; the administration pages stay
 * admin-only for both. Every direct query this test makes closes its
 * cursor before the next HTTP round-trip (the #281 SQLite discipline: a
 * held read cursor on the harness connection blocks the server's next
 * write, which silently kills the login flow under test).
 */
final class ManagerRoleTest extends E2eTestCase
{
    /** One scalar via a fully-consumed statement (the #281 discipline). */
    private function scalar(string $sql): string
    {
        $st = TestServer::pdo()->query($sql);
        $value = (string)$st->fetchColumn();
        $st->closeCursor();
        return $value;
    }

    /** Creates a user of the given role through the real admin form. */
    private function addUser(string $username, string $password, string $role): AppSession
    {
        $admin = $this->adminSession();
        $admin->post('/?page=admin', [
            'action' => 'add_user',
            'username' => $username,
            'display_name' => ucfirst($username),
            'password' => $password,
            'role' => $role,
        ]);
        $this->assertSame($role, $this->scalar("SELECT role FROM users WHERE username='$username'"), "the $username account carries its role");
        return new AppSession($username, $password);
    }

    private function departmentId(): int
    {
        $admin = $this->adminSession();
        $admin->post('/?page=departments', ['action' => 'save_department', 'name' => 'Ops Dept', 'description' => '']);
        return (int)$this->scalar("SELECT id FROM departments WHERE name='Ops Dept'");
    }

    public function test_a_plain_user_cannot_create_workspace_config_but_a_manager_can(): void
    {
        $admin = $this->adminSession();
        $deptId = $this->departmentId();
        $mallory = $this->addUser('mallory', 'MalloryPass123', 'user');
        $mandy = $this->addUser('mandy', 'MandyPass12345', 'manager');

        // Every create a plain user attempts is refused and stores nothing.
        $mallory->post('/?page=workflow_edit', ['action' => 'save_workflow', 'id' => '0', 'name' => 'Mallory WF', 'department_id' => (string)$deptId, 'description' => '']);
        $mallory->post('/?page=department_edit', ['action' => 'save_department', 'id' => '0', 'name' => 'Mallory Dept', 'description' => '']);
        $mallory->post('/?page=project_edit', ['action' => 'save_project', 'id' => '0', 'name' => 'Mallory Project', 'description' => '']);
        $mallory->post('/?page=template_edit', ['action' => 'save_template', 'id' => '0', 'type' => 'task', 'name' => 'Mallory Tpl', 'description' => '']);
        $mallory->post('/?page=document_edit', ['action' => 'doc_save', 'id' => '0', 'title' => 'Mallory KH', 'content' => 'x', 'project_id' => '0']);
        foreach (['Mallory WF' => 'workflows', 'Mallory Dept' => 'departments', 'Mallory Project' => 'projects', 'Mallory Tpl' => 'templates', 'Mallory KH' => 'documents'] as $name => $table) {
            $col = $table === 'documents' ? 'title' : 'name';
            $this->assertSame('0', $this->scalar("SELECT COUNT(*) FROM $table WHERE $col='$name'"), "no $table row by a plain user");
        }

        // The manager creates the same five rows through the same forms.
        $resp = $mandy->post('/?page=workflow_edit', ['action' => 'save_workflow', 'id' => '0', 'name' => 'Mandy WF', 'department_id' => (string)$deptId, 'description' => '']);
        $this->assertSame(302, $resp->status, 'manager creates workflow');
        $resp = $mandy->post('/?page=department_edit', ['action' => 'save_department', 'id' => '0', 'name' => 'Mandy Dept', 'description' => '']);
        $this->assertSame(302, $resp->status, 'manager creates department');
        $resp = $mandy->post('/?page=project_edit', ['action' => 'save_project', 'id' => '0', 'name' => 'Mandy Project', 'description' => '']);
        $this->assertSame(302, $resp->status, 'manager creates project');
        $resp = $mandy->post('/?page=template_edit', ['action' => 'save_template', 'id' => '0', 'type' => 'task', 'name' => 'Mandy Tpl', 'description' => '']);
        $this->assertSame(302, $resp->status, 'manager creates template');
        $resp = $mandy->post('/?page=document_edit', ['action' => 'doc_save', 'id' => '0', 'title' => 'Mandy KH', 'content' => 'x', 'project_id' => '0']);
        $this->assertSame(302, $resp->status, 'manager creates know-how');
        foreach (['Mandy WF' => 'workflows', 'Mandy Dept' => 'departments', 'Mandy Project' => 'projects', 'Mandy Tpl' => 'templates', 'Mandy KH' => 'documents'] as $name => $table) {
            $col = $table === 'documents' ? 'title' : 'name';
            $this->assertSame('1', $this->scalar("SELECT COUNT(*) FROM $table WHERE $col='$name'"), "the manager created the $table row");
        }

        // The manager reaches the workspace surfaces the plain user cannot:
        // the workflow list drag order (403 for mallory, success for mandy).
        $wfId = (int)$this->scalar("SELECT id FROM workflows WHERE name='Mandy WF'");
        $refused = $mallory->post('/?page=workflows', ['action' => 'reorder_workflows', 'order' => [(string)$wfId]]);
        $this->assertSame(403, $refused->status, 'a plain user cannot reorder the workflow list');
        $ok = $mandy->post('/?page=workflows', ['action' => 'reorder_workflows', 'order' => [(string)$wfId]]);
        $this->assertSame(302, $ok->status, 'the manager reorders the workflow list');
    }

    public function test_the_creator_carve_out_and_manager_full_reach_on_edit_paths(): void
    {
        $admin = $this->adminSession();
        $mallory = $this->addUser('mallory', 'MalloryPass123', 'user');
        $mandy = $this->addUser('mandy', 'MandyPass12345', 'manager');
        $adminId = (int)$this->scalar("SELECT id FROM users WHERE username='admin'");
        $malloryId = (int)$this->scalar("SELECT id FROM users WHERE username='mallory'");

        // Pre-gate rows (the shapes an upgrade inherits): one project,
        // one template, one know-how created by the plain user.
        $pdo = TestServer::pdo();
        $pdo->prepare('INSERT INTO projects(name,description,created_by,created_at,updated_at) VALUES(?,?,?,?,?)')
            ->execute(['Legacy Project', '', $malloryId, time(), time()]);
        $legacyProject = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO templates(type,name,description,created_by,created_at,updated_at) VALUES(?,?,?,?,?,?)')
            ->execute(['task', 'Legacy Tpl', '', $malloryId, time(), time()]);
        $legacyTpl = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO documents(title,content,project_id,created_by,created_at,updated_at) VALUES(?,?,?,?,?,?)')
            ->execute(['Legacy KH', 'x', null, $malloryId, time(), time()]);
        $legacyKh = (int)$pdo->lastInsertId();
        // And an admin-created project the plain user must NOT edit.
        $pdo->prepare('INSERT INTO projects(name,description,created_by,created_at,updated_at) VALUES(?,?,?,?,?)')
            ->execute(['Admin Project', '', $adminId, time(), time()]);
        $adminProject = (int)$pdo->lastInsertId();

        // A plain user still edits their OWN rows (the creator carve-out).
        $own = $mallory->post('/?page=project_edit&id=' . $legacyProject, ['action' => 'save_project', 'id' => (string)$legacyProject, 'name' => 'Legacy Project v2', 'description' => '']);
        $this->assertSame(302, $own->status, 'the creator keeps their project (a save redirects)');
        $this->assertSame('1', $this->scalar("SELECT COUNT(*) FROM projects WHERE name='Legacy Project v2'"));
        $mallory->post('/?page=template_edit&id=' . $legacyTpl, ['action' => 'save_template', 'id' => (string)$legacyTpl, 'type' => 'task', 'name' => 'Legacy Tpl v2', 'description' => '']);
        $this->assertSame('1', $this->scalar("SELECT COUNT(*) FROM templates WHERE name='Legacy Tpl v2'"), 'the creator keeps their template');
        $mallory->post('/?page=document_edit&id=' . $legacyKh, ['action' => 'doc_save', 'id' => (string)$legacyKh, 'title' => 'Legacy KH v2', 'content' => 'x', 'project_id' => '0']);
        $this->assertSame('1', $this->scalar("SELECT COUNT(*) FROM documents WHERE title='Legacy KH v2'"), 'the creator keeps their know-how');

        // A plain user cannot edit somebody else's project.
        $mallory->post('/?page=project_edit&id=' . $adminProject, ['action' => 'save_project', 'id' => (string)$adminProject, 'name' => 'Hijacked', 'description' => '']);
        $this->assertSame('0', $this->scalar("SELECT COUNT(*) FROM projects WHERE name='Hijacked'"), 'no cross-user project edit for a plain user');

        // The manager edits AND deletes another user's workflow (full reach).
        $deptId = $this->departmentId();
        $admin->post('/?page=workflow_edit', ['action' => 'save_workflow', 'id' => '0', 'name' => 'Admin WF', 'department_id' => (string)$deptId, 'description' => '']);
        $wfId = (int)$this->scalar("SELECT id FROM workflows WHERE name='Admin WF'");
        $mandy->post('/?page=workflow_edit&id=' . $wfId, ['action' => 'save_workflow', 'id' => (string)$wfId, 'name' => 'Admin WF v2', 'department_id' => (string)$deptId, 'description' => '']);
        $this->assertSame('1', $this->scalar("SELECT COUNT(*) FROM workflows WHERE name='Admin WF v2'"), "the manager edits another user's workflow");
        $delete = $mandy->post('/?page=workflows', ['action' => 'delete_workflow', 'id' => (string)$wfId]);
        $this->assertSame(302, $delete->status, "the manager deletes another user's workflow");
        $this->assertSame('0', $this->scalar("SELECT COUNT(*) FROM workflows WHERE id=$wfId"));

        // The plain user still cannot delete somebody else's workflow.
        $admin->post('/?page=workflow_edit', ['action' => 'save_workflow', 'id' => '0', 'name' => 'Admin WF 2', 'department_id' => (string)$deptId, 'description' => '']);
        $wf2 = (int)$this->scalar("SELECT id FROM workflows WHERE name='Admin WF 2'");
        $mallory->post('/?page=workflows', ['action' => 'delete_workflow', 'id' => (string)$wf2]);
        $this->assertSame('1', $this->scalar("SELECT COUNT(*) FROM workflows WHERE id=$wf2"), 'no cross-user workflow delete for a plain user');
    }

    public function test_role_writes_whitelist_and_the_last_admin_guard_holds(): void
    {
        $admin = $this->adminSession();
        $this->addUser('mandy', 'MandyPass12345', 'manager');
        $mallory = $this->addUser('mallory', 'MalloryPass123', 'user');
        $malloryId = (int)$this->scalar("SELECT id FROM users WHERE username='mallory'");
        $adminId = (int)$this->scalar("SELECT id FROM users WHERE username='admin'");

        // edit_user promotes a user to manager and a crafted value lands on
        // the plain user default (the whitelist, not a pass-through).
        $admin->post('/?page=user&id=' . $malloryId, [
            'action' => 'edit_user', 'id' => (string)$malloryId, 'username' => 'mallory',
            'display_name' => 'Mallory', 'role' => 'manager', 'max_active_tasks' => '1',
        ]);
        $this->assertSame('manager', $this->scalar("SELECT role FROM users WHERE id=$malloryId"), 'the promote lands');
        $admin->post('/?page=user&id=' . $malloryId, [
            'action' => 'edit_user', 'id' => (string)$malloryId, 'username' => 'mallory',
            'display_name' => 'Mallory', 'role' => 'boss', 'max_active_tasks' => '1',
        ]);
        $this->assertSame('user', $this->scalar("SELECT role FROM users WHERE id=$malloryId"), 'a crafted role falls back to the plain user');

        // The last-admin guard is untouched by the manager tier: demoting
        // the only admin is refused even while managers exist.
        $refused = $admin->post('/?page=user&id=' . $adminId, [
            'action' => 'edit_user', 'id' => (string)$adminId, 'username' => 'admin',
            'display_name' => 'Administrator', 'role' => 'manager', 'max_active_tasks' => '1',
        ]);
        $this->assertTrue($refused->contains('At least one administrator must remain.'), 'a manager cannot replace the last administrator');
        $this->assertSame('admin', $this->scalar("SELECT role FROM users WHERE id=$adminId"));

        // A manager account does NOT open the administration pages and
        // cannot create users - the admin gate stays is_admin().
        $mandy = new AppSession('mandy', 'MandyPass12345');
        $updates = $mandy->get('/?page=updates');
        $this->assertSame(403, $updates->status, 'no software updates for a manager');
        $mandy->post('/?page=admin', ['action' => 'add_user', 'username' => 'evil2', 'display_name' => 'Evil', 'password' => 'EvilPass123456', 'role' => 'admin']);
        $this->assertSame('0', $this->scalar("SELECT COUNT(*) FROM users WHERE username='evil2'"), 'no user management for a manager');
    }

    public function test_a_manager_reaches_wip_builds_a_plain_user_does_not(): void
    {
        $admin = $this->adminSession();
        $deptId = $this->departmentId();
        $admin->post('/?page=workflow_edit', ['action' => 'save_workflow', 'id' => '0', 'name' => 'Secret build', 'department_id' => (string)$deptId, 'description' => '']);
        $wfId = (int)$this->scalar("SELECT id FROM workflows WHERE name='Secret build'");
        // Two statuses join the WIP workflow (admin-only create), then WIP goes on.
        $admin->post('/?page=workflow_edit&id=' . $wfId, ['action' => 'create_workflow_status', 'id' => (string)$wfId, 'name' => 'SECRET', 'color' => '']);
        $admin->post('/?page=workflow_edit&id=' . $wfId, ['action' => 'create_workflow_status', 'id' => (string)$wfId, 'name' => 'DRAFT', 'color' => '']);
        $admin->post('/?page=workflows', ['action' => 'toggle_workflow_wip', 'id' => (string)$wfId]);
        $this->assertSame('1', $this->scalar("SELECT wip FROM workflows WHERE id=$wfId"), 'the fixture workflow is WIP');
        $sid = (int)$this->scalar("SELECT id FROM statuses WHERE name='SECRET'");
        $sid2 = (int)$this->scalar("SELECT id FROM statuses WHERE name='DRAFT'");

        $mandy = $this->addUser('mandy', 'MandyPass12345', 'manager');
        $mallory = $this->addUser('mallory', 'MalloryPass123', 'user');

        // The workflows list shows the WIP build to the manager, not to the
        // plain user (tb_workflow_visible_sql: 1=1 for a manager).
        $managerList = $mandy->get('/?page=workflows');
        $this->assertSame(200, $managerList->status, 'the manager list renders');
        $this->assertTrue($managerList->contains('Secret build'), 'the manager sees the WIP workflow');
        $userList = $mallory->get('/?page=workflows');
        $this->assertSame(200, $userList->status, 'the plain user list renders');
        $this->assertFalse($userList->contains('Secret build'), 'the plain user does not see the WIP workflow');

        // The #186 move guard: a task parked on the WIP workflow moves to its
        // OTHER status - the membership guard passes, the WIP one fires. The
        // plain user is refused, the manager moves freely (the new reach).
        $taskId = $admin->createTask('Parked fixture', ['workflow_id' => (string)$wfId, 'status_id' => (string)$sid]);
        $refused = $mallory->post('/?page=task&id=' . $taskId, ['action' => 'set_task_status', 'id' => (string)$taskId, 'status_id' => (string)$sid2]);
        $this->assertTrue($refused->contains('WIP workflow'), 'the plain user is refused by the WIP guard');
        $this->assertSame($sid, (int)$this->scalar('SELECT status_id FROM tasks WHERE id=' . $taskId), 'no move happened');
        $mandy->post('/?page=task&id=' . $taskId, ['action' => 'set_task_status', 'id' => (string)$taskId, 'status_id' => (string)$sid2]);
        $this->assertSame($sid2, (int)$this->scalar('SELECT status_id FROM tasks WHERE id=' . $taskId), 'the manager moves the same task');
    }
}
