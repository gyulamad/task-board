<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #99 T5: the auto-assign engine - find_free_worker, auto_assign_task,
 * queue_add and process_queue. They run against a throwaway SQLite database
 * built from schema.sql - no web server is booted, no session exists, which
 * also exercises the cron actor path (the task creator stands in). The pins
 * follow the MVP doc's Done-when list: least-loaded pick, max_active_tasks
 * respected, queue-on-none-free (once per task, announced once), stale rows
 * dropped, no double assignment, oldest-first serving.
 */
final class WorkflowAutoAssignEngineTest extends TestCase
{
    private PDO $pdo;
    private string $dbFile;

    protected function setUp(): void
    {
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $this->dbFile = sys_get_temp_dir() . '/task-board-wfa-engine-' . getmypid() . '-' . uniqid() . '.sqlite';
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

    /** Three workers on status 1 (TODO, is_done=0); schema.sql seeds statuses
     * 1=TODO, 2=IN PROGRESS, 3=DONE (is_done=1). max_active_tasks defaults to
     * 1 per user. */
    private function seedWorkers(array $stamps = []): void
    {
        $this->pdo->exec('INSERT INTO users(id,username,password_hash,display_name,role) VALUES
            (1,\'admin\',\'$2y$10$dummyhashaaaaaaaaaaaaaaaaaaaaaaaaaaa\',\'Administrator\',\'admin\'),
            (2,\'zita\',\'$2y$10$dummyhashbbbbbbbbbbbbbbbbbbbbbbbbbbb\',\'Zita User\',\'user\'),
            (3,\'bob\',\'$2y$10$dummyhashccccccccccccccccccccccccccc\',\'Bob Helper\',\'user\'),
            (4,\'ada\',\'$2y$10$dummyhashddddddddddddddddddddddddddd\',\'Ada Pool\',\'user\')');
        $st = $this->pdo->prepare('INSERT INTO status_workers(status_id,user_id,last_assigned_at) VALUES(1,?,?)');
        foreach ([2, 3, 4] as $uid) {
            $st->execute([$uid, $stamps[$uid] ?? null]);
        }
    }

    private function addTask(int $id, int $statusId = 1, ?string $archivedAt = null, int $createdBy = 1): void
    {
        $s = $this->pdo->prepare('INSERT INTO tasks(id,title,description,status_id,created_by,archived_at) VALUES(?,?,?,?,?,?)');
        $s->execute([$id, 'Task ' . $id, 'x', $statusId, $createdBy, $archivedAt]);
    }

    private function assign(int $taskId, int $userId): void
    {
        $this->pdo->prepare('INSERT INTO task_assignees(task_id,user_id) VALUES(?,?)')->execute([$taskId, $userId]);
    }

    private function loadOf(int $userId): int
    {
        return user_active_load($this->pdo, $userId);
    }

    private function historyEvents(int $taskId): array
    {
        $s = $this->pdo->prepare('SELECT event FROM task_history WHERE task_id=? ORDER BY id');
        $s->execute([$taskId]);
        return array_column($s->fetchAll(), 'event');
    }

    public function test_find_free_worker_picks_least_loaded(): void
    {
        $this->seedWorkers();
        $this->addTask(10);
        $this->assign(10, 3); // Bob carries one active task, Zita none.
        $worker = find_free_worker($this->pdo, 1);
        $this->assertNotNull($worker);
        $this->assertSame(2, (int)$worker['user_id'], 'The zero-load worker wins over the loaded one.');
        $this->assertSame(0, (int)$worker['active_load']);
    }

    public function test_find_free_worker_respects_max_active_tasks(): void
    {
        $this->seedWorkers();
        $this->addTask(10);
        $this->assign(10, 2); // Zita at her default cap of 1.
        $this->addTask(11);
        $this->assign(11, 4); // Ada at her cap too.
        // Bob is the only worker below the cap.
        $worker = find_free_worker($this->pdo, 1);
        $this->assertNotNull($worker);
        $this->assertSame(3, (int)$worker['user_id']);
        // Everyone at the cap: no free worker at all.
        $this->addTask(12);
        $this->assign(12, 3);
        $this->assertNull(find_free_worker($this->pdo, 1), 'A fully loaded pool offers nobody.');
        // Raising Bob's cap frees him again.
        $this->pdo->exec('UPDATE users SET max_active_tasks=2 WHERE id=3');
        $worker = find_free_worker($this->pdo, 1);
        $this->assertNotNull($worker);
        $this->assertSame(3, (int)$worker['user_id']);
    }

    public function test_find_free_worker_round_robin_tie_break(): void
    {
        // Equal load: the never-assigned worker comes first, then the oldest
        // stamp, then the newer stamp, then the id.
        $this->seedWorkers([3 => '2026-01-02 10:00:00', 4 => '2026-01-01 10:00:00']);
        $worker = find_free_worker($this->pdo, 1);
        $this->assertSame(2, (int)$worker['user_id'], 'NULL last_assigned_at outranks any stamp.');
        $this->pdo->exec('DELETE FROM status_workers WHERE user_id=2');
        $worker = find_free_worker($this->pdo, 1);
        $this->assertSame(4, (int)$worker['user_id'], 'The older stamp outranks the newer one.');
        $this->pdo->exec('DELETE FROM status_workers WHERE user_id=4');
        $worker = find_free_worker($this->pdo, 1);
        $this->assertSame(3, (int)$worker['user_id']);
    }

    public function test_auto_assign_task_assigns_stamps_and_announces(): void
    {
        $this->seedWorkers();
        $this->addTask(10, 1, null, 1);
        $this->assertTrue(auto_assign_task($this->pdo, 10));
        $s = $this->pdo->prepare('SELECT user_id FROM task_assignees WHERE task_id=10');
        $s->execute();
        $this->assertSame([2], array_map('intval', array_column($s->fetchAll(), 'user_id')));
        $stamp = $this->pdo->query('SELECT last_assigned_at FROM status_workers WHERE status_id=1 AND user_id=2')->fetchColumn();
        $this->assertNotNull($stamp, 'The round-robin stamp is written on assignment.');
        $this->assertSame(['Auto-assigned to Zita User'], $this->historyEvents(10));
        // No session in unit tests: the creator (admin, id 1) is the actor.
        $actor = $this->pdo->query('SELECT user_id FROM task_history WHERE task_id=10')->fetchColumn();
        $this->assertSame(1, (int)$actor);
        // The queue must not hold the served task.
        $this->assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM assign_queue')->fetchColumn());
    }

    public function test_auto_assign_task_queues_once_when_nobody_free(): void
    {
        $this->seedWorkers();
        $this->addTask(10);
        $this->assign(10, 2);
        $this->addTask(11);
        $this->assign(11, 3);
        $this->addTask(12);
        $this->assign(12, 4); // All three workers at cap.
        $this->addTask(20);   // Unassigned, nobody free.
        $this->assertFalse(auto_assign_task($this->pdo, 20));
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM assign_queue WHERE task_id=20')->fetchColumn());
        $this->assertSame(['Queued for assignment'], $this->historyEvents(20));
        // The repeat call must neither duplicate the row nor the announcement.
        $this->assertFalse(auto_assign_task($this->pdo, 20));
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM assign_queue WHERE task_id=20')->fetchColumn());
        $this->assertSame(['Queued for assignment'], $this->historyEvents(20));
    }

    public function test_auto_assign_task_skips_assigned_archived_done_and_empty_pool(): void
    {
        $this->seedWorkers();
        // Already assigned.
        $this->addTask(10);
        $this->assign(10, 2);
        $this->assertFalse(auto_assign_task($this->pdo, 10));
        // Archived.
        $this->addTask(11, 1, '2026-01-02 03:04:05');
        $this->assertFalse(auto_assign_task($this->pdo, 11));
        // Completion status (DONE, is_done=1).
        $this->addTask(12, 3);
        $this->assertFalse(auto_assign_task($this->pdo, 12));
        // #147 WP-T2: a status without explicit rows runs the AUTO pool - a
        // bare status is a pool status now, so the doc's "empty pool" skip
        // is the RESOLVED-EMPTY pool: block every account, the resolution
        // comes back empty and the task takes the queued path (announced,
        // once) - never a silent skip and never an assignment to nobody.
        $this->pdo->exec('UPDATE users SET blocked=1');
        $this->addTask(13, 2);
        $this->assertFalse(auto_assign_task($this->pdo, 13));
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM assign_queue WHERE task_id=13')->fetchColumn());
        $this->assertSame(['Queued for assignment'], $this->historyEvents(13), 'The resolved-empty pool queues the task once.');
        // None of the skip paths left an assignment behind: task 10 keeps
        // its seeded roster, the queue holds exactly the resolved-empty row.
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM task_assignees WHERE task_id=10')->fetchColumn());
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM assign_queue')->fetchColumn());
        foreach ([10, 11, 12] as $id) {
            $this->assertSame([], $this->historyEvents($id), 'Skip paths stay silent.');
        }
    }

    public function test_no_double_assignment_on_repeated_call(): void
    {
        $this->seedWorkers();
        $this->addTask(10);
        $this->assertTrue(auto_assign_task($this->pdo, 10));
        $this->assertFalse(auto_assign_task($this->pdo, 10), 'The second call sees the assignee and skips.');
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM task_assignees WHERE task_id=10')->fetchColumn());
        $this->assertSame(['Auto-assigned to Zita User'], $this->historyEvents(10), 'One assignment, one announcement.');
    }

    public function test_process_queue_serves_oldest_first_and_drops_stale_rows(): void
    {
        $this->seedWorkers();
        $this->pdo->exec('UPDATE users SET max_active_tasks=1');
        // Nobody free: three unassigned tasks queue up (oldest first by stamp).
        $this->addTask(10);
        $this->assign(10, 2);
        $this->addTask(11);
        $this->assign(11, 3);
        $this->addTask(12);
        $this->assign(12, 4);
        $this->addTask(20);
        $this->addTask(21);
        $this->addTask(22);   // Will be archived while queued (stale row).
        $this->addTask(23);   // Will be assigned elsewhere meanwhile (stale row).
        $this->pdo->exec("INSERT INTO assign_queue(task_id,queued_at) VALUES
            (20,'2026-01-01 10:00:00'),
            (21,'2026-01-02 10:00:00'),
            (22,'2026-01-03 10:00:00'),
            (23,'2026-01-04 10:00:00')");
        $this->addTask(24, 3); // Completion status - stale even while unassigned.
        $this->pdo->exec("INSERT INTO assign_queue(task_id,queued_at) VALUES(24,'2026-01-05 10:00:00')");
        // Stale the two rows while they sit in the queue.
        $this->pdo->exec("UPDATE tasks SET archived_at='2026-01-06 00:00:00' WHERE id=22");
        $this->assign(23, 2);
        $res = process_queue($this->pdo);
        $this->assertSame(0, $res['assigned'], 'Nobody is free yet: everything live stays queued.');
        $this->assertSame(3, $res['dropped'], 'The archived task, the meanwhile-assigned task and the DONE-status row drop.');
        $this->assertSame(2, $res['queued']);
        $this->assertSame(2, (int)$this->pdo->query('SELECT COUNT(*) FROM assign_queue')->fetchColumn());
        // Capacity appears: the oldest live row (20) is served first, 21 waits.
        $this->pdo->exec('DELETE FROM task_assignees WHERE user_id=2'); // Zita free again.
        $res = process_queue($this->pdo);
        $this->assertSame(1, $res['assigned']);
        $this->assertSame(1, $res['queued']);
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM task_assignees WHERE task_id=20')->fetchColumn());
        $this->assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM task_assignees WHERE task_id=21')->fetchColumn());
        $this->assertSame(
            ['Auto-assigned to Zita User'],
            $this->historyEvents(20),
            'The served task carries the engine announcement.'
        );
    }

    public function test_queue_add_is_once_per_task(): void
    {
        $this->seedWorkers();
        $this->addTask(10);
        $this->assertTrue(queue_add($this->pdo, 10));
        $this->assertFalse(queue_add($this->pdo, 10), 'The PK refuses the second row.');
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM assign_queue WHERE task_id=10')->fetchColumn());
    }

    /** #187: serve-skips-completed-status. The live misfire shape: the row is
     * written while the task sits unassigned in a work status with nobody
     * free, the task later reaches a completion status (the live board's
     * VERIFIED is the workflow equivalent of DONE - any is_done=1 row is a
     * completion status, not one fixed id), and the stale row keeps waiting.
     * The engine must never serve it: the T6 trigger's direct
     * auto_assign_task call skips the completed task (a worker freed by an
     * unassignment is not parked onto a done ticket), the queue pass drops
     * the row and counts it, and the drop is logged on the task's timeline -
     * the queued announcement promised a worker, so the drop cannot stay
     * silent. */
    public function test_serve_skips_completed_status_rows(): void
    {
        $this->seedWorkers();
        $this->pdo->exec('UPDATE users SET max_active_tasks=1');
        // A second completion status beside DONE - the workflow equivalent.
        $this->pdo->exec("INSERT INTO statuses(name,sort_order,is_done) VALUES('VERIFIED',90,1)");
        $verifiedId = (int)$this->pdo->lastInsertId();
        // Everyone at cap, the unassigned task queues once with its promise.
        $this->addTask(10);
        $this->assign(10, 2);
        $this->addTask(11);
        $this->assign(11, 3);
        $this->addTask(12);
        $this->assign(12, 4);
        $this->addTask(20);   // Unassigned, nobody free.
        $this->assertFalse(auto_assign_task($this->pdo, 20), 'Nobody is free: the task queues once.');
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM assign_queue WHERE task_id=20')->fetchColumn());
        $this->assertSame(['Queued for assignment'], $this->historyEvents(20));
        // The task completes while it waits (the live pipeline: VERIFIED since
        // 12-09, the persisted row still served 12-12 without the skip).
        $this->pdo->exec('UPDATE tasks SET status_id=' . $verifiedId . ' WHERE id=20');
        // The freed-worker trigger shape (T6 fires auto_assign_task on every
        // save): capacity reappeared, the engine is called on the task again.
        $this->pdo->exec('DELETE FROM task_assignees WHERE user_id=2');
        $this->assertFalse(auto_assign_task($this->pdo, 20), 'A completed ticket is never engine fodder.');
        $this->assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM task_assignees WHERE task_id=20')->fetchColumn());
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM assign_queue WHERE task_id=20')->fetchColumn());
        $this->assertSame(['Queued for assignment'], $this->historyEvents(20), 'The skip stays silent - no second promise.');
        // The queue pass: the stale row drops, is counted, and is logged.
        $res = process_queue($this->pdo);
        $this->assertSame(0, $res['assigned']);
        $this->assertSame(1, $res['dropped'], 'The persisted row for the completed task drops.');
        $this->assertSame(0, $res['queued']);
        $this->assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM assign_queue')->fetchColumn());
        $this->assertSame(['Queued for assignment', 'Queue row dropped'], $this->historyEvents(20), 'The drop is logged on the ticket timeline.');
        // A live work-status row would still serve: the drop log never fires
        // for the other stale shapes (archived, assigned) - those stay silent.
        $this->addTask(30);
        $this->assertTrue(queue_add($this->pdo, 30));
        $this->addTask(31);
        $this->assertTrue(queue_add($this->pdo, 31));
        $this->pdo->exec("UPDATE tasks SET archived_at='2026-01-06 00:00:00' WHERE id=31");
        $res = process_queue($this->pdo);
        $this->assertSame(1, $res['assigned'], 'The live row serves to the freed worker.');
        $this->assertSame(1, $res['dropped'], 'The archived row drops without a log.');
        $this->assertSame(['Auto-assigned to Zita User'], $this->historyEvents(30), 'The served task carries only the engine announcement.');
        $this->assertSame([], $this->historyEvents(31), 'The non-completion drop stays silent.');
    }
}
