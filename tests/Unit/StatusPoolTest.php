<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #147 WP-T2: the pool resolution - tb_status_pool(),
 * tb_status_pool_candidates() and the engine's switch to them. The pins are
 * the WP-T2 Done-when list verbatim: explicit status_workers rows win; an
 * empty selection (no explicit rows) = all matching users; per-type opt-in
 * narrowing (department / project / workflow / status each filter, a type
 * the user carries no rows for stays "all"); the task's own properties drive
 * the prefilter; blocked accounts never match; a resolved-empty pool takes
 * the queued path (announced, once) and never assigns to nobody. The fixture
 * is a throwaway SQLite database built from schema.sql - no web server, no
 * session, the same shape the #99 T5 engine tests use.
 */
final class StatusPoolTest extends TestCase
{
    private PDO $pdo;
    private string $dbFile;

    protected function setUp(): void
    {
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $this->dbFile = sys_get_temp_dir() . '/task-board-pool-' . getmypid() . '-' . uniqid() . '.sqlite';
        Schema::createSqlite($this->dbFile);
        $this->pdo = new PDO('sqlite:' . $this->dbFile);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA foreign_keys=ON');
    }

    protected function tearDown(): void
    {
        unset($this->pdo);
        if (is_file($this->dbFile)) {
            @unlink($this->dbFile);
        }
        parent::tearDown();
    }

    /** Four accounts: one admin + three users; Ada is blocked to pin the
     * active-only rule. schema.sql seeds statuses 1=TODO, 2=IN PROGRESS,
     * 3=DONE (is_done=1). */
    private function seedUsers(): void
    {
        $this->pdo->exec('INSERT INTO users(id,username,password_hash,display_name,role,blocked) VALUES
            (1,\'admin\',\'$2y$10$dummyhashaaaaaaaaaaaaaaaaaaaaaaaaaaa\',\'Administrator\',\'admin\',0),
            (2,\'zita\',\'$2y$10$dummyhashbbbbbbbbbbbbbbbbbbbbbbbbbbb\',\'Zita User\',\'user\',0),
            (3,\'bob\',\'$2y$10$dummyhashccccccccccccccccccccccccccc\',\'Bob Helper\',\'user\',0),
            (4,\'ada\',\'$2y$10$dummyhashddddddddddddddddddddddddddd\',\'Ada Pool\',\'user\',1)');
    }

    private function seedOrg(): void
    {
        // schema.sql already seeds department 1 (Software Development),
        // workflow 1 (Delivery, filed under it), statuses 1-3 (all in the
        // workflow, the #268 UNIQUE) and project 1 (General) - the prefilter
        // targets resolve against those. The second department's workflow
        // needs its OWN status (one workflow per status), so a fresh status
        // row rides in with it.
        $this->pdo->exec("INSERT INTO departments(id,name,description) VALUES(2,'Dep B','Second department')");
        $this->pdo->exec("INSERT INTO statuses(id,name,sort_order,is_done) VALUES(4,'REVIEW',4,0)");
        $this->pdo->exec("INSERT INTO workflows(id,name,dept_scope,description,department_id,sort_order) VALUES(2,'Flow B',2,'Second workflow',2,2)");
        $this->pdo->exec('INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES(2,4,1)');
    }

    private function poolIds(int $statusId, ?array $task = null): array
    {
        return array_map('intval', array_column(tb_status_pool($this->pdo, $statusId, $task), 'user_id'));
    }

    private function addTask(int $id, int $statusId = 1, ?int $workflowId = null, ?int $projectId = null): void
    {
        $s = $this->pdo->prepare('INSERT INTO tasks(id,title,description,status_id,workflow_id,project_id,created_by) VALUES(?,?,?,?,?,?,1)');
        $s->execute([$id, 'Task ' . $id, 'x', $statusId, $workflowId, $projectId]);
    }

    private function scope(int $userId, string $type, int $id): void
    {
        $s = $this->pdo->prepare('INSERT INTO user_scopes(user_id,scope_type,scope_id) VALUES(?,?,?)');
        $s->execute([$userId, $type, $id]);
    }

    private function workerRow(int $statusId, int $userId): void
    {
        $s = $this->pdo->prepare('INSERT INTO status_workers(status_id,user_id) VALUES(?,?)');
        $s->execute([$statusId, $userId]);
    }

    private function historyEvents(int $taskId): array
    {
        $s = $this->pdo->prepare('SELECT event FROM task_history WHERE task_id=? ORDER BY id');
        $s->execute([$taskId]);
        return array_column($s->fetchAll(), 'event');
    }

    public function test_explicit_rows_win_over_the_auto_pool(): void
    {
        $this->seedUsers();
        $this->seedOrg();
        // Bob is the ONLY explicit worker - even though the auto pool would
        // resolve three accounts for a bare task.
        $this->workerRow(1, 3);
        $this->addTask(10, 1, 1, 1);
        $this->assertSame([3], $this->poolIds(1, $this->taskRow(10)), 'The explicit rows are the whole pool.');
    }

    private function taskRow(int $id): array
    {
        $s = $this->pdo->prepare('SELECT id, status_id, workflow_id, project_id FROM tasks WHERE id=?');
        $s->execute([$id]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    public function test_empty_selection_resolves_all_active_users(): void
    {
        $this->seedUsers();
        $this->seedOrg();
        $this->addTask(10, 1, 1, 1);
        // No explicit rows, no scope rows anywhere: the bare prefilter
        // (department via the workflow, the workflow, the project, the
        // status) matches every account with no rows - and the blocked one
        // stays out. Display-name ordered: Administrator, Bob Helper,
        // Zita User.
        $this->assertSame([1, 3, 2], $this->poolIds(1, $this->taskRow(10)), 'All unblocked accounts match, Ada (blocked) does not.');
    }

    public function test_department_scope_narrows_the_pool(): void
    {
        $this->seedUsers();
        $this->seedOrg();
        // Zita opts into department 1 only; Bob stays "all".
        $this->scope(2, 'department', 1);
        $this->addTask(10, 1, 1, 1); // workflow 1 -> department 1 (the seeded Delivery/Software Development pair)
        $this->assertSame([1, 3, 2], $this->poolIds(1, $this->taskRow(10)), 'Zita still matches the task\'s department.');
        // The second department's workflow: Zita (scoped to dep 1) must drop
        // out of THAT pool.
        $this->addTask(11, 4, 2, null);
        $this->assertSame([1, 3], $this->poolIds(2, $this->taskRow(11)), 'The dep-1-only user misses a dep-2 task\'s pool.');
    }

    public function test_project_and_workflow_scopes_narrow_the_pool(): void
    {
        $this->seedUsers();
        $this->seedOrg();
        $this->scope(2, 'project', 1);
        $this->scope(3, 'workflow', 1);
        $this->addTask(10, 1, 1, 1);
        $this->assertSame([1, 3, 2], $this->poolIds(1, $this->taskRow(10)), 'Both opt-ins match this task\'s project and workflow.');
        $this->addTask(11, 1, 1, null); // project-less task: the project dimension does not narrow
        $this->assertSame([1, 3, 2], $this->poolIds(1, $this->taskRow(11)), 'A NULL context value leaves the dimension open.');
    }

    public function test_status_scope_narrows_the_pool(): void
    {
        $this->seedUsers();
        // Zita opts into status 1 only.
        $this->scope(2, 'status', 1);
        $this->addTask(10, 1);
        $this->assertSame([1, 3, 2], $this->poolIds(1, $this->taskRow(10)), 'Status 1 pool still carries Zita.');
        $this->addTask(11, 2);
        $this->assertSame([1, 3], $this->poolIds(2, $this->taskRow(11)), 'The status-1-only user misses the status-2 pool.');
    }

    public function test_the_role_prefilter_narrows_by_role(): void
    {
        $this->seedUsers();
        $admins = array_map('intval', array_column(
            tb_status_pool_candidates($this->pdo, ['role' => 'admin', 'department' => null, 'workflow' => null, 'project' => null, 'status' => 1]),
            'user_id'
        ));
        $this->assertSame([1], $admins, 'The admin prefilter keeps the administrator only.');
        $users = array_map('intval', array_column(
            tb_status_pool_candidates($this->pdo, ['role' => 'user', 'department' => null, 'workflow' => null, 'project' => null, 'status' => 1]),
            'user_id'
        ));
        $this->assertSame([3, 2], $users, 'The user prefilter keeps the unblocked users, display-name ordered (Bob Helper before Zita User).');
    }

    public function test_resolved_empty_pool_queues_and_never_assigns(): void
    {
        $this->seedUsers();
        // Every account blocked: the auto pool resolves to nobody.
        $this->pdo->exec('UPDATE users SET blocked=1');
        $this->addTask(10, 1);
        $this->assertFalse(auto_assign_task($this->pdo, 10), 'Nobody matches - nothing is assigned.');
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM assign_queue WHERE task_id=10')->fetchColumn(), 'The task waits in the queue.');
        $this->assertSame(['Queued for assignment'], $this->historyEvents(10), 'The queue path announces itself once.');
        // The repeat call stays silent about the queue (once per task).
        $this->assertFalse(auto_assign_task($this->pdo, 10));
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM assign_queue WHERE task_id=10')->fetchColumn());
    }

    public function test_find_free_worker_picks_from_the_auto_pool_with_the_load_filter(): void
    {
        $this->seedUsers();
        $this->addTask(10, 1);
        // Admin carries an active assignment (at cap, default 1): the first
        // free worker in the auto pool is the lowest-id unblocked user.
        $this->pdo->exec('INSERT INTO task_assignees(task_id,user_id) VALUES(10,1)');
        $worker = find_free_worker($this->pdo, 1, $this->taskRow(10));
        $this->assertNotNull($worker);
        $this->assertSame(2, (int)$worker['user_id'], 'Zita (id 2) is the deterministic first free pick.');
    }

    public function test_set_user_scopes_refuses_unknown_ids_and_writes_cleanly(): void
    {
        $this->seedUsers();
        $this->seedOrg();
        set_user_scopes($this->pdo, 2, 'department', [1, 1, 0, 'x']);
        $this->assertSame([1], user_scope_ids($this->pdo, 2, 'department'), 'Duplicates collapse and junk never lands.');
        try {
            set_user_scopes($this->pdo, 2, 'department', [999]);
            $this->fail('An unknown department id must be refused.');
        } catch (RuntimeException $e) {
            $this->assertSame('Invalid department pick.', $e->getMessage());
        }
        $this->assertSame([1], user_scope_ids($this->pdo, 2, 'department'), 'The refused save wrote nothing.');
        set_user_scopes($this->pdo, 2, 'department', []);
        $this->assertSame([], user_scope_ids($this->pdo, 2, 'department'), 'The empty pick clears the rows - the "all" state.');
    }

    public function test_the_delete_sweep_removes_the_scope_rows_of_a_removed_target(): void
    {
        $this->seedUsers();
        $this->seedOrg();
        $this->scope(2, 'department', 1);
        $this->scope(2, 'project', 1);
        tb_user_scope_cleanup($this->pdo, 'department', 1);
        $this->assertSame([], user_scope_ids($this->pdo, 2, 'department'), 'The removed department\'s rows are gone.');
        $this->assertSame([1], user_scope_ids($this->pdo, 2, 'project'), 'The untouched type keeps its rows.');
    }
}
