<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #99 T2: the data helpers behind the workflow-automation tables -
 * outcome CRUD per status, the worker pool get/set, the active-load count
 * and the outcome validation. They run against a throwaway SQLite database
 * built from schema.sql - no web server is booted - and pin the contracts
 * the finish backend (T7), the status edit UI (T3) and the auto-assign
 * engine (T5) build on: insert/update/delete round-trips in render order,
 * a pool re-save that keeps the round-robin stamp and drops stale users,
 * and a load count that speaks the doc's capacity definition word for word
 * (assigned, not archived, not in a completion status).
 */
final class WorkflowAutomationHelpersTest extends TestCase
{
    private PDO $pdo;
    private string $dbFile;

    protected function setUp(): void
    {
        // No session work here: the T2 helpers are session-free data access,
        // and a guarded session_start() after output would only add one more
        // of the warnings the session-driven sibling tests already carry.
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $this->dbFile = sys_get_temp_dir() . '/task-board-wfa-helpers-' . getmypid() . '-' . uniqid() . '.sqlite';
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

    /** Two users, one archived and one open task for user 2 on a done and an
     * open status; schema.sql seeds statuses 1=TODO, 2=IN PROGRESS, 3=DONE
     * (is_done=1). */
    private function seed(): void
    {
        $this->pdo->exec('INSERT INTO users(id,username,password_hash,display_name,role) VALUES
            (1,\'admin\',\'$2y$10$dummyhashaaaaaaaaaaaaaaaaaaaaaaaaaaa\',\'Administrator\',\'admin\'),
            (2,\'zita\',\'$2y$10$dummyhashbbbbbbbbbbbbbbbbbbbbbbbbbbb\',\'Zita User\',\'user\'),
            (3,\'bob\',\'$2y$10$dummyhashccccccccccccccccccccccccccc\',\'Bob Helper\',\'user\')');
        $this->pdo->exec("INSERT INTO tasks(id,title,description,status_id,created_by,archived_at) VALUES
            (10,'Open assigned task','x',1,1,NULL),
            (11,'Done assigned task','x',3,1,NULL),
            (12,'Archived assigned task','x',1,1,'2026-01-02 03:04:05'),
            (13,'Someone elses task','x',1,1,NULL)");
        $this->pdo->exec("INSERT INTO task_assignees(task_id,user_id) VALUES (10,2),(11,2),(12,2),(13,3)");
    }

    public function test_outcome_saves_inserts_updates_lists_in_render_order_and_deletes(): void
    {
        $this->seed();
        $idA = save_status_outcome($this->pdo, 1, ['label' => 'Done', 'assign_mode' => 'unassign', 'sort_order' => 2]);
        $idB = save_status_outcome($this->pdo, 1, ['label' => 'Needs feedback', 'assign_mode' => 'creator', 'next_status_id' => 2, 'require_comment' => '1', 'sort_order' => 1]);
        $this->assertSame(1, $idA);
        $this->assertSame(2, $idB);

        $outcomes = get_status_outcomes($this->pdo, 1);
        $this->assertSame(['Needs feedback', 'Done'], array_column($outcomes, 'label'), 'sort_order drives the render order.');
        $this->assertSame(2, (int)$outcomes[0]['next_status_id']);
        $this->assertSame('creator', $outcomes[0]['assign_mode']);
        $this->assertSame(1, (int)$outcomes[0]['require_comment'], "The '1' checkbox string reads as required.");
        $this->assertNull($outcomes[1]['next_status_id'], 'A missing next status stores NULL (stay).');
        $this->assertSame(0, (int)$outcomes[1]['require_comment']);

        save_status_outcome($this->pdo, 1, ['id' => $idA, 'label' => 'Done for now', 'assign_mode' => 'keep', 'sort_order' => 0]);
        $outcomes = get_status_outcomes($this->pdo, 1);
        $this->assertSame(['Done for now', 'Needs feedback'], array_column($outcomes, 'label'), 'The re-sorted update reorders the render.');
        $this->assertSame('keep', $outcomes[0]['assign_mode']);

        $this->assertTrue(delete_status_outcome($this->pdo, $idB));
        $this->assertFalse(delete_status_outcome($this->pdo, $idB), 'A second delete finds nothing.');
        $this->assertSame(['Done for now'], array_column(get_status_outcomes($this->pdo, 1), 'label'));
    }

    public function test_outcome_validation_error_reports_the_documented_refusals(): void
    {
        $this->seed();
        $this->assertSame('The label is required.', outcome_validation_error($this->pdo, ['label' => '   ', 'assign_mode' => 'unassign']));
        $this->assertSame('The label is required.', outcome_validation_error($this->pdo, ['assign_mode' => 'unassign']));
        $this->assertSame('The label is limited to 100 characters.', outcome_validation_error($this->pdo, ['label' => str_repeat('x', 101), 'assign_mode' => 'unassign']));
        $this->assertNull(outcome_validation_error($this->pdo, ['label' => str_repeat('x', 100), 'assign_mode' => 'unassign']), 'Exactly 100 characters fits the schema.');
        $this->assertSame('The assign mode must be one of: keep, unassign, creator, superior.', outcome_validation_error($this->pdo, ['label' => 'Done', 'assign_mode' => 'delete-all']));
        $this->assertSame('The picked next status does not exist.', outcome_validation_error($this->pdo, ['label' => 'Done', 'assign_mode' => 'unassign', 'next_status_id' => 999]));
        foreach (['keep', 'unassign', 'creator', 'superior'] as $mode) {
            $this->assertNull(outcome_validation_error($this->pdo, ['label' => 'Done', 'assign_mode' => $mode]), $mode . ' is one of the four modes.');
        }
        $this->assertNull(outcome_validation_error($this->pdo, ['label' => 'Done', 'assign_mode' => 'unassign', 'next_status_id' => 3]));
        $this->assertNull(outcome_validation_error($this->pdo, ['label' => 'Done', 'assign_mode' => 'unassign', 'next_status_id' => '']));
        $this->assertNull(outcome_validation_error($this->pdo, ['label' => 'Done', 'assign_mode' => 'unassign', 'next_status_id' => 0]));
        $this->assertNull(outcome_validation_error($this->pdo, ['label' => 'Done', 'assign_mode' => 'unassign', 'next_status_id' => null]));
    }

    public function test_outcome_save_refuses_an_invalid_payload_and_writes_nothing(): void
    {
        $this->seed();
        try {
            save_status_outcome($this->pdo, 1, ['label' => '', 'assign_mode' => 'unassign']);
            $this->fail('The save must refuse a payload without a label.');
        } catch (RuntimeException $e) {
            $this->assertSame('The label is required.', $e->getMessage());
        }
        $this->assertSame([], get_status_outcomes($this->pdo, 1), 'The refused save wrote nothing.');
    }

    public function test_outcome_save_refuses_an_unknown_status_and_a_foreign_stale_id(): void
    {
        $this->seed();
        $id = save_status_outcome($this->pdo, 1, ['label' => 'Done', 'assign_mode' => 'unassign']);

        try {
            save_status_outcome($this->pdo, 999, ['label' => 'Done', 'assign_mode' => 'unassign']);
            $this->fail('The save must refuse an unknown status.');
        } catch (RuntimeException $e) {
            $this->assertSame('The status does not exist.', $e->getMessage());
        }

        // A stale edit form against another status: the id is pinned to the
        // status the save names, so the row can never move across statuses.
        try {
            save_status_outcome($this->pdo, 2, ['id' => $id, 'label' => 'Hijacked', 'assign_mode' => 'keep']);
            $this->fail('The save must refuse a foreign id.');
        } catch (RuntimeException $e) {
            $this->assertSame('The finish option does not exist on this status.', $e->getMessage());
        }
        $rows = get_status_outcomes($this->pdo, 1);
        $this->assertSame('Done', $rows[0]['label'], 'The refused cross-status save left the row untouched.');

        // The identical-value update must not read as missing (MySQL reports
        // zero affected rows for a no-change UPDATE).
        save_status_outcome($this->pdo, 1, ['id' => $id, 'label' => 'Done', 'assign_mode' => 'unassign']);
        $this->assertSame('Done', get_status_outcomes($this->pdo, 1)[0]['label']);
    }

    public function test_worker_pool_replaces_keeps_stamps_and_filters_unknown_users(): void
    {
        $this->seed();
        set_status_workers($this->pdo, 1, [2, 3]);
        $workers = get_status_workers($this->pdo, 1);
        $this->assertSame([3, 2], array_map(fn (array $w): int => (int)$w['user_id'], $workers), 'Display-name order: Bob Helper before Zita User.');
        $this->assertSame(['Bob Helper', 'Zita User'], array_column($workers, 'display_name'));
        $this->assertNull($workers[0]['last_assigned_at']);

        // The pool keeps working while rows gain round-robin stamps; a re-save
        // that keeps user 2 must not reset the stamp, and user 3 leaves.
        $this->pdo->exec("UPDATE status_workers SET last_assigned_at='2026-01-02 03:04:05' WHERE status_id=1 AND user_id=2");
        set_status_workers($this->pdo, 1, ['2', 2, 999, 0]);
        $workers = get_status_workers($this->pdo, 1);
        $this->assertSame([2], array_map(fn (array $w): int => (int)$w['user_id'], $workers), 'Duplicates collapse, unknown ids are filtered.');
        $this->assertSame('2026-01-02 03:04:05', $workers[0]['last_assigned_at'], 'The kept row keeps its round-robin stamp.');

        set_status_workers($this->pdo, 1, []);
        $this->assertSame([], get_status_workers($this->pdo, 1), 'An empty pick clears the pool.');
    }

    public function test_worker_pool_refuses_an_unknown_status(): void
    {
        $this->seed();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The status does not exist.');
        set_status_workers($this->pdo, 999, [2]);
    }

    public function test_active_load_counts_assigned_open_tasks_only(): void
    {
        $this->seed();
        // User 2 holds tasks 10 (open), 11 (DONE status) and 12 (archived):
        // only the open one loads the user. User 3 holds the open task 13.
        $this->assertSame(1, user_active_load($this->pdo, 2));
        $this->assertSame(1, user_active_load($this->pdo, 3));
        $this->assertSame(0, user_active_load($this->pdo, 1));

        // The DONE status is the completion marker: an extra open task lifts
        // the load, an extra done-status task does not.
        $this->pdo->exec("INSERT INTO tasks(id,title,description,status_id,created_by,archived_at) VALUES (14,'Second open task','x',2,1,NULL)");
        $this->pdo->exec('INSERT INTO task_assignees(task_id,user_id) VALUES (14,2)');
        $this->assertSame(2, user_active_load($this->pdo, 2));
        $this->pdo->exec("INSERT INTO tasks(id,title,description,status_id,created_by,archived_at) VALUES (15,'Second done task','x',3,1,NULL)");
        $this->pdo->exec('INSERT INTO task_assignees(task_id,user_id) VALUES (15,2)');
        $this->assertSame(2, user_active_load($this->pdo, 2), 'A completion-status task never loads the user.');

        // Unassigning frees the capacity - the relation drives the count.
        $this->pdo->exec('DELETE FROM task_assignees WHERE task_id=10 AND user_id=2');
        $this->assertSame(1, user_active_load($this->pdo, 2));
    }
}
