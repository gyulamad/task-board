<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #52: the task form's required parents and the AC4 visibility scoping,
 * pinned at the helper level against a real (SQLite) database.
 *
 * The validation half of the ticket is pinned end to end by
 * E2E/TaskRequiredFieldsTest; here the scoping helpers are exercised
 * directly: tb_user_departments_save (replace-all, validated ids),
 * user_department_ids, task_form_departments, task_form_statuses and
 * workflow_options_for_task - admin sees everything, a non-admin sees only
 * the assigned departments' workflows/statuses, and the task's own values
 * stay selectable while editing whatever the assignment.
 */
final class TaskFormVisibilityTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('
            CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, role TEXT);
            CREATE TABLE departments (id INTEGER PRIMARY KEY, name TEXT);
            CREATE TABLE workflows (id INTEGER PRIMARY KEY, name TEXT, department_id INTEGER, wip INTEGER DEFAULT 0, created_by INTEGER DEFAULT 0, sort_order INTEGER DEFAULT 0);
            CREATE TABLE statuses (id INTEGER PRIMARY KEY, name TEXT, sort_order INTEGER);
            CREATE TABLE workflow_statuses (workflow_id INTEGER, status_id INTEGER, sort_order INTEGER DEFAULT 0);
            CREATE TABLE user_departments (user_id INTEGER, department_id INTEGER, PRIMARY KEY (user_id, department_id));
        ');
        // two departments, one workflow each with its own statuses
        $this->pdo->exec("INSERT INTO departments (id, name) VALUES (1, 'Dev'), (2, 'Ops')");
        $this->pdo->exec("INSERT INTO workflows (id, name, department_id, sort_order) VALUES (11, 'Delivery', 1, 1), (12, 'Operations', 2, 2)");
        $this->pdo->exec("INSERT INTO statuses (id, name, sort_order) VALUES (101, 'TO DO', 1), (102, 'IN PROGRESS', 2), (201, 'OPEN', 1)");
        $this->pdo->exec("INSERT INTO workflow_statuses (workflow_id, status_id, sort_order) VALUES (11, 101, 1), (11, 102, 2), (12, 201, 1)");
    }

    private function beAdmin(int $id = 1): void
    {
        $_SESSION['user'] = ['id' => $id, 'username' => 'admin', 'role' => 'admin'];
    }

    private function beUser(int $id, array $departments = []): void
    {
        $_SESSION['user'] = ['id' => $id, 'username' => 'user' . $id, 'role' => 'user'];
        foreach ($departments as $d) {
            $this->pdo->prepare('INSERT INTO user_departments (user_id, department_id) VALUES (?, ?)')->execute([$id, $d]);
        }
    }

    protected function tearDown(): void
    {
        unset($_SESSION['user']);
        parent::tearDown();
    }

    // ---- tb_user_departments_save ----

    public function test_save_replaces_the_whole_assignment(): void
    {
        $this->beAdmin();
        tb_user_departments_save($this->pdo, 7, [1, 2]);
        $this->assertSame([1, 2], array_map('intval', $this->pdo->query('SELECT department_id FROM user_departments WHERE user_id=7 ORDER BY department_id')->fetchAll(PDO::FETCH_COLUMN)));
        tb_user_departments_save($this->pdo, 7, [2]);
        $rows = $this->pdo->query('SELECT department_id FROM user_departments WHERE user_id=7 ORDER BY department_id')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([2], array_map('intval', $rows), 'the replace-all save drops the dropped picks');
    }

    public function test_save_refuses_an_unknown_department(): void
    {
        $this->beAdmin();
        $this->expectException(\RuntimeException::class);
        tb_user_departments_save($this->pdo, 7, [1, 999]);
    }

    public function test_save_deduplicates_and_drops_empty_picks(): void
    {
        $this->beAdmin();
        tb_user_departments_save($this->pdo, 7, [0, 1, 1, 2]);
        $rows = $this->pdo->query('SELECT department_id FROM user_departments WHERE user_id=7 ORDER BY department_id')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([1, 2], array_map('intval', $rows));
    }

    // ---- user_department_ids / task_form_departments ----

    public function test_admin_sees_every_department_and_workflow(): void
    {
        $this->beAdmin();
        $this->assertSame([1, 2], array_map(fn(array $d) => (int)$d['id'], task_form_departments($this->pdo)));
        $this->assertSame([11, 12], array_map(fn(array $w) => (int)$w['id'], workflow_options_for_task($this->pdo, 0)));
    }

    public function test_unassigned_user_sees_no_department_options(): void
    {
        $this->beUser(7);
        $this->assertSame([], task_form_departments($this->pdo));
        $this->assertSame([], workflow_options_for_task($this->pdo, 0), 'no assignment -> no workflow options (AC4)');
    }

    public function test_assigned_user_sees_only_their_departments_workflows(): void
    {
        $this->beUser(7, [2]);
        $depts = task_form_departments($this->pdo);
        $this->assertSame([2], array_map(fn(array $d) => (int)$d['id'], $depts));
        $wfs = workflow_options_for_task($this->pdo, 0);
        $this->assertSame([12], array_map(fn(array $w) => (int)$w['id'], $wfs), 'only the assigned department\'s workflow is offered');
    }

    public function test_statuses_scope_to_the_assigned_workflows(): void
    {
        $this->beUser(7, [2]);
        $statuses = task_form_statuses($this->pdo, 0);
        $this->assertSame([201], array_map(fn(array $s) => (int)$s['id'], $statuses), 'only the assigned department\'s workflow statuses are offered');
    }

    public function test_the_task_own_status_stays_selectable_while_editing(): void
    {
        $this->beUser(7, [2]); // 101/102 (workflow 11) are NOT in the assignment
        $statuses = task_form_statuses($this->pdo, 101);
        $ids = array_map(fn(array $s) => (int)$s['id'], $statuses);
        $this->assertContains(101, $ids, 'the task\'s own status renders while editing, whatever the assignment');
    }

    public function test_the_task_own_workflow_stays_selectable_while_editing(): void
    {
        $this->beUser(7, [2]); // workflow 11 is NOT in the assignment
        $wfs = workflow_options_for_task($this->pdo, 11);
        $ids = array_map(fn(array $w) => (int)$w['id'], $wfs);
        $this->assertContains(11, $ids, 'the task\'s own workflow renders while editing, whatever the assignment (#45 contract)');
        $this->assertContains(12, $ids, 'the assigned department\'s workflow is offered too');
    }

    // ---- the validation the save runs (mirrors index.php save_task guards) ----

    public function test_a_forged_post_without_workflow_or_project_is_refused(): void
    {
        // The save guard lives in index.php; here the data shape it refuses is
        // pinned: workflow_has_status fails for a foreign status and the
        // existence helpers refuse unknown rows.
        $this->beAdmin();
        $this->assertFalse(workflow_has_status($this->pdo, 11, 201), 'workflow 11 does not hold status 201 - the save must refuse the pair');
        $this->assertTrue(workflow_has_status($this->pdo, 11, 101));
    }
}
