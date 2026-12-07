<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #269: the workflow name is unique PER DEPARTMENT - the reported bug
 * refused a brand-new empty department's first workflow whenever its name
 * was already taken anywhere on the board, because the old global UNIQUE on
 * workflows.name knew nothing about departments. The rule set this task
 * fixes and pins:
 *   - department names stay unique (globally, rule 1 - already true, pinned
 *     here too so the whole rule set reads in one place);
 *   - workflow names are unique inside one department and among the
 *     department-less workflows (their own group, the pre-#244 behaviour),
 *     but the same name may live in two different departments (rule 2);
 *   - status names are unique per workflow (rule 3): a workflow can never
 *     hold two same-named statuses - structurally guaranteed today because
 *     the global status rows carry unique names, and pinned by the existing
 *     create-status duplicate tests (WorkflowsTest); letting two workflows
 *     in different departments each own their own same-named status ROW is
 *     the #268 model question and deliberately not decided here.
 *
 * The dept_scope column (COALESCE(department_id, 0), maintained by
 * save_workflow) carries the scope; the composite UNIQUE constraint backs
 * the friendly error. Existing boards upgrade through tb_migrate_schema(),
 * and the legacy-shape test below proves the upgrade: column add, one-time
 * backfill, and the fixed behaviour on the upgraded board.
 */
final class WorkflowNameScopeTest extends E2eTestCase
{
    /** Creates a department through the real form and returns its id. */
    private function createDepartment(AppSession $session, string $name, string $description = 'A workflow category.'): int
    {
        $session->get('/?page=department_new');
        $response = $session->post('/?page=department_new', [
            'action' => 'save_department',
            'id' => '0',
            'name' => $name,
            'description' => $description,
        ]);
        $this->assertSame(302, $response->status, 'Department creation should redirect to its edit page.');
        $row = TestServer::pdo()->prepare('SELECT id FROM departments WHERE name=?');
        $row->execute([$name]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The department should have been stored.');
        return (int)$id;
    }

    /** Creates a workflow through the real form; returns the response. */
    private function saveWorkflow(AppSession $session, string $name, int $departmentId = 0, int $id = 0): \TaskBoard\Tests\Support\HttpResponse
    {
        return $session->post('/?page=workflow_new', [
            'action' => 'save_workflow',
            'id' => (string)$id,
            'name' => $name,
            'description' => 'A kanban definition.',
            'department_id' => (string)$departmentId,
        ]);
    }

    public function test_the_same_workflow_name_is_allowed_in_different_departments(): void
    {
        $admin = $this->adminSession();
        $ops = $this->createDepartment($admin, 'Scope Ops');
        $dev = $this->createDepartment($admin, 'Scope Dev');

        // The reported flow: a brand-new, empty department gets its first
        // workflow even though the name is already taken in another one.
        $first = $this->saveWorkflow($admin, 'Production line', $ops);
        $this->assertSame(302, $first->status, 'The first workflow saves. Body: ' . substr($first->body, 0, 600));
        $second = $this->saveWorkflow($admin, 'Production line', $dev);
        $this->assertSame(302, $second->status, 'The same name in ANOTHER department saves - the reported bug. Body: ' . substr($second->body, 0, 600));

        $rows = TestServer::pdo()->query('SELECT COUNT(*) FROM workflows WHERE name=\'Production line\'')->fetchColumn();
        $this->assertSame(2, (int)$rows, 'Both same-named workflows exist.');
        $filed = TestServer::pdo()->query('SELECT DISTINCT department_id FROM workflows WHERE name=\'Production line\' ORDER BY department_id')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([(int)$ops, (int)$dev], array_map('intval', $filed), 'Each department holds its own workflow.');
    }

    public function test_the_same_workflow_name_is_refused_inside_one_department(): void
    {
        $admin = $this->adminSession();
        $ops = $this->createDepartment($admin, 'Scope Ops');

        $first = $this->saveWorkflow($admin, 'Production line', $ops);
        $this->assertSame(302, $first->status);

        // The same name inside the SAME department stays refused - and the
        // message names the department now.
        $dup = $this->saveWorkflow($admin, 'Production line', $ops);
        $this->assertSame(200, $dup->status, 'The duplicate renders the form with the error banner.');
        $this->assertTrue($dup->contains('A workflow with this name already exists in this department.'), 'The per-department duplicate error shows.');
        $this->assertSame(1, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM workflows WHERE name=\'Production line\'')->fetchColumn(), 'Nothing was stored for the refused save.');
    }

    public function test_a_workflow_without_a_department_is_refused(): void
    {
        $admin = $this->adminSession();

        // #51: a workflow always belongs to a department - the department-less
        // group no longer accepts new rows. The refusal names the missing
        // department and nothing is stored.
        $refused = $this->saveWorkflow($admin, 'Free flow');
        $this->assertSame(200, $refused->status);
        $this->assertTrue($refused->contains('Choose a department.'), 'The empty department is refused.');
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM workflows WHERE name=\'Free flow\'')->fetchColumn(), 'Nothing was stored for the refused save.');

        // A crafted or stale department id is refused the same way.
        $unknown = $this->saveWorkflow($admin, 'Free flow', 999);
        $this->assertSame(200, $unknown->status);
        $this->assertTrue($unknown->contains('Choose a valid department.'), 'A crafted department id is refused.');
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM workflows WHERE name=\'Free flow\'')->fetchColumn(), 'Still nothing stored.');
    }

    public function test_moving_a_workflow_between_departments_respects_the_target_scope(): void
    {
        $admin = $this->adminSession();
        $ops = $this->createDepartment($admin, 'Scope Ops');
        $dev = $this->createDepartment($admin, 'Scope Dev');

        $opsFlow = $this->saveWorkflow($admin, 'Line flow', $ops);
        $this->assertSame(302, $opsFlow->status);
        $opsFlowId = (int)TestServer::pdo()->query('SELECT id FROM workflows WHERE name=\'Line flow\' AND dept_scope=' . $ops)->fetchColumn();
        $this->assertNotSame(0, $opsFlowId, 'The workflow row carries its department scope.');

        // Moving it into a department that already holds that name is
        // refused - the target scope's uniqueness.
        $devFlow = $this->saveWorkflow($admin, 'Line flow', $dev);
        $this->assertSame(302, $devFlow->status);
        $clash = $admin->post('/?page=workflow_edit&id=' . $opsFlowId, [
            'action' => 'save_workflow',
            'id' => (string)$opsFlowId,
            'name' => 'Line flow',
            'description' => 'A kanban definition.',
            'department_id' => (string)$dev,
        ]);
        $this->assertSame(200, $clash->status);
        $this->assertTrue($clash->contains('A workflow with this name already exists in this department.'), 'The move into a taken scope is refused.');
        $row = TestServer::pdo()->query('SELECT department_id FROM workflows WHERE id=' . $opsFlowId)->fetch();
        $this->assertSame($ops, (int)$row['department_id'], 'The refused move changed nothing.');

        // Moving it into a FREE department succeeds and re-scopes the row.
        $third = $this->createDepartment($admin, 'Scope Third');
        $move = $admin->post('/?page=workflow_edit&id=' . $opsFlowId, [
            'action' => 'save_workflow',
            'id' => (string)$opsFlowId,
            'name' => 'Line flow',
            'description' => 'A kanban definition.',
            'department_id' => (string)$third,
        ]);
        $this->assertSame(302, $move->status, 'The move into a free department saves.');
        $row = TestServer::pdo()->query('SELECT department_id, dept_scope FROM workflows WHERE id=' . $opsFlowId)->fetch();
        $this->assertSame($third, (int)$row['department_id'], 'The workflow is filed under the new department.');
        $this->assertSame($third, (int)$row['dept_scope'], 'The scope column follows the department on update.');

        // #51: unassigning (No department) is refused - a workflow always
        // belongs to a department, so the row keeps its department.
        $clear = $admin->post('/?page=workflow_edit&id=' . $opsFlowId, [
            'action' => 'save_workflow',
            'id' => (string)$opsFlowId,
            'name' => 'Line flow',
            'description' => 'A kanban definition.',
            'department_id' => '',
        ]);
        $this->assertSame(200, $clear->status, 'The unassigning save is refused.');
        $this->assertTrue($clear->contains('Choose a department.'), 'The empty department is refused on edit, too.');
        $row = TestServer::pdo()->query('SELECT department_id, dept_scope FROM workflows WHERE id=' . $opsFlowId)->fetch();
        $this->assertSame($third, (int)$row['department_id'], 'The refused clear changed nothing.');
        $this->assertSame($third, (int)$row['dept_scope'], 'The scope stayed with the department.');
    }

    public function test_department_names_stay_globally_unique(): void
    {
        $admin = $this->adminSession();

        // Rule 1 of the #269 set: department names are unique - globally,
        // exactly as they were (#244).
        $first = $admin->post('/?page=department_new', [
            'action' => 'save_department', 'id' => '0', 'name' => 'Scoped department', 'description' => '',
        ]);
        $this->assertSame(302, $first->status);
        $dup = $admin->post('/?page=department_new', [
            'action' => 'save_department', 'id' => '0', 'name' => 'Scoped department', 'description' => '',
        ]);
        $this->assertSame(200, $dup->status);
        $this->assertTrue($dup->contains('A department with this name already exists.'), 'The department duplicate is refused.');
        $this->assertSame(1, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM departments WHERE name=\'Scoped department\'')->fetchColumn());
    }

    public function test_an_old_board_gains_the_dept_scope_column_and_its_backfill(): void
    {
        $admin = $this->adminSession();
        $pdo = TestServer::pdo();
        $ops = $this->createDepartment($admin, 'Scope Ops');
        $this->saveWorkflow($admin, 'Legacy flow', $ops);
        // #51: the form refuses a department-less workflow, so the legacy
        // fixture row is written directly - the shape an old board carries
        // when the deployment lands.
        $pdo->exec("INSERT INTO workflows(name,description,department_id,dept_scope,sort_order,created_by,created_at,updated_at) VALUES('Legacy free flow','A kanban definition.',NULL,0,3,NULL," . time() . ',' . time() . ')');

        // Reshape the table into its pre-#269 form: no dept_scope column, no
        // composite constraint - the shape an existing production board has
        // when this deployment lands. The canonical rebuild (create new,
        // copy, drop, rename) with the FK enforcement paused. The legacy
        // fixture carries no global name UNIQUE: on real (MySQL) boards the
        // migration drops that index (tb_migrate_schema), and the SQLite
        // harness has no dialect to model a dropped index with - the
        // un-droppable autoindex of a rebuilt SQLite table would keep the
        // old strictness forever, which is exactly the documented edge the
        // comment in the self-heal notes (production is MySQL; SQLite is the
        // test harness building fresh from schema.sql).
        // #248: the rebuild is dialect-branched - the SQLite statements
        // (PRAGMA, AUTOINCREMENT DDL) die with error 1064 on the MySQL CI
        // job; the MySQL branch mirrors schema.sql's workflows shape (the
        // production dialect) minus dept_scope and the composite UNIQUE.
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            $pdo->exec('CREATE TABLE workflows_legacy (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(120) NOT NULL,
                description TEXT NULL,
                department_id INT UNSIGNED NULL,
                sort_order INT NOT NULL DEFAULT 0,
                created_by INT UNSIGNED NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                updated_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_workflow_creator_legacy FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_workflow_department_legacy FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $pdo->exec('INSERT INTO workflows_legacy(id,name,description,department_id,sort_order,created_by,created_at,updated_at)
                SELECT id,name,description,department_id,sort_order,created_by,created_at,updated_at FROM workflows');
            $pdo->exec('DROP TABLE workflows');
            $pdo->exec('ALTER TABLE workflows_legacy RENAME TO workflows');
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        } else {
            $pdo->exec('PRAGMA foreign_keys=OFF');
            $pdo->exec('CREATE TABLE workflows_legacy (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                description TEXT NULL,
                department_id INTEGER NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_by INTEGER NULL,
                created_at INTEGER NOT NULL DEFAULT 0,
                updated_at INTEGER NOT NULL DEFAULT 0,
                CONSTRAINT fk_workflow_creator_legacy FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_workflow_department_legacy FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL
            )');
            $pdo->exec('INSERT INTO workflows_legacy(id,name,description,department_id,sort_order,created_by,created_at,updated_at)
                SELECT id,name,description,department_id,sort_order,created_by,created_at,updated_at FROM workflows');
            $pdo->exec('DROP TABLE workflows');
            $pdo->exec('ALTER TABLE workflows_legacy RENAME TO workflows');
            $pdo->exec('PRAGMA foreign_keys=ON');
        }

        // #248: the catalog reads are dialect-branched (PRAGMA table_info is
        // SQLite-only syntax).
        $workflowColumns = static function () use ($pdo): array {
            return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? array_column($pdo->query('SHOW COLUMNS FROM workflows')->fetchAll(PDO::FETCH_ASSOC), 'Field')
                : array_column($pdo->query('PRAGMA table_info(workflows)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        };
        $this->assertNotContains('dept_scope', $workflowColumns(), 'The legacy shape has no dept_scope column.');

        // Any request runs the boot-time self-heal: the column comes back
        // and the one-time backfill scopes every row to its department.
        $this->assertSame(200, $admin->get('/?page=workflows')->status);

        $this->assertContains('dept_scope', $workflowColumns(), 'The self-heal added the dept_scope column.');
        $filed = $pdo->query('SELECT dept_scope FROM workflows WHERE name=\'Legacy flow\'')->fetchColumn();
        $this->assertSame($ops, (int)$filed, 'The filed workflow was backfilled to its department.');
        // #51: the department-less legacy workflow is MIGRATED to the oldest
        // department (created_at, then id - on this board the boot-time
        // General bootstrap predates every fixture department).
        $oldestDept = (int)$pdo->query('SELECT id FROM departments ORDER BY created_at ASC, id ASC LIMIT 1')->fetchColumn();
        $free = $pdo->query('SELECT department_id, dept_scope FROM workflows WHERE name=\'Legacy free flow\'')->fetch();
        $this->assertSame($oldestDept, (int)$free['department_id'], 'The department-less legacy workflow joined the oldest department.');
        $this->assertSame($oldestDept, (int)$free['dept_scope'], 'Its scope column follows the healed department.');

        // And the upgraded board behaves by the new rules: the same name
        // saves in another department, refuses in the same one.
        $dev = $this->createDepartment($admin, 'Scope Dev');
        $cross = $this->saveWorkflow($admin, 'Legacy flow', $dev);
        $this->assertSame(302, $cross->status, 'The upgraded board allows the same name in another department. Body: ' . substr($cross->body, 0, 600));
        $same = $this->saveWorkflow($admin, 'Legacy flow', $ops);
        $this->assertSame(200, $same->status);
        $this->assertTrue($same->contains('A workflow with this name already exists in this department.'), 'The upgraded board refuses the same name in the same department.');
    }
}
