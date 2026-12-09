<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #145: the kanban stray-count helper - for each rendered status, how
 * many live (non-archived) tasks of that status sit OUTSIDE the picked
 * workflows (workflow NULL or foreign to the picked set). These are the
 * tasks that count in the status's live total (the #229 completeness read)
 * but render in no column of a workflow-scoped board, silently hiding the
 * column's reorder arrows - the #80 shape the toast warns about. The helper
 * answers workflow-scoping misses ONLY: user-filter incompleteness stays
 * silent by design (the #132 disposition), so this query never reads the
 * search/project/assignee filters.
 */
final class KanbanStrayCountsTest extends TestCase
{
    private PDO $pdo;
    private string $dbFile;

    protected function setUp(): void
    {
        // no session_start here on purpose: the helper reads no session state,
        // and starting one after the suite's earlier output would only add the
        // headers-already-sent warning the session-ful fixtures already carry.
        $_SESSION = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $this->dbFile = sys_get_temp_dir() . '/task-board-stray-counts-' . getmypid() . '-' . uniqid() . '.sqlite';
        Schema::createSqlite($this->dbFile);
        $this->pdo = new PDO('sqlite:' . $this->dbFile);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA foreign_keys=ON');
    }

    protected function tearDown(): void
    {
        unset($this->pdo);
        if (is_file($this->dbFile)) @unlink($this->dbFile);
    }

    /** The schema bootstrap (one workflow, statuses 1-3) + the stray shapes. */
    private function seed(): int
    {
        // a second, real workflow for the foreign-workflow shape (the FK needs the row)
        $this->pdo->exec("INSERT INTO workflows(name,dept_scope,description,department_id,sort_order) VALUES
            ('Side channel', 0, 'second workflow', (SELECT id FROM departments WHERE name='Software Development'), 2)");
        $wf2 = (int)$this->pdo->query("SELECT id FROM workflows WHERE name='Side channel'")->fetchColumn();
        $this->pdo->exec("INSERT INTO users(id,username,password_hash,display_name,role) VALUES
            (1,'admin','\$2y\$10\$dummyhashaaaaaaaaaaaaaaaaaaaaaaaaaaa','Administrator','admin')");
        // t10 scoped, t11 stray (NULL), t12 stray (foreign to workflow 2),
        // t13 stray on another rendered status, t14 stray but archived.
        $this->pdo->exec("INSERT INTO tasks(id,title,description,status_id,workflow_id,created_by,archived_at) VALUES
            (10,'Scoped one','x',1,1,1,NULL),
            (11,'Stray null','x',1,NULL,1,NULL),
            (12,'Stray foreign','x',1,{$wf2},1,NULL),
            (13,'Stray other column','x',2,NULL,1,NULL),
            (14,'Archived stray','x',3,NULL,1,'2026-01-02 03:04:05')");
        return $wf2;
    }

    public function test_counts_only_the_workflow_scoping_misses_of_the_rendered_statuses(): void
    {
        $this->seed();
        // statuses 1-3 rendered, the board picks workflow 1: the NULL and the
        // foreign strays count, the scoped and the archived do not.
        $this->assertSame(
            [
                ['status_id' => 1, 'count' => 2],
                ['status_id' => 2, 'count' => 1],
            ],
            tb_kanban_stray_counts($this->pdo, [1, 2, 3], [1]),
            'The stray read counts live workflow-scoping misses per rendered status, ids ascending.'
        );
    }

    public function test_picking_the_foreign_workflow_clears_its_strays(): void
    {
        $wf2 = $this->seed();
        // the board picks BOTH workflows: the foreign task is scoped now, the
        // NULL-workflow task stays a stray.
        $this->assertSame(
            [['status_id' => 1, 'count' => 1]],
            tb_kanban_stray_counts($this->pdo, [1], [1, $wf2]),
            'A stray clears exactly when the picked set covers its workflow.'
        );
    }

    public function test_a_status_outside_the_rendered_set_is_never_counted(): void
    {
        $this->seed();
        // the board renders only the TODO column: the status-2 stray is not
        // this board's business (its column does not render here).
        $this->assertSame(
            [['status_id' => 1, 'count' => 2]],
            tb_kanban_stray_counts($this->pdo, [1], [1]),
            'Unrendered statuses stay out of the read.'
        );
    }

    public function test_empty_inputs_answer_an_empty_list(): void
    {
        $this->seed();
        $this->assertSame([], tb_kanban_stray_counts($this->pdo, [], [1]), 'No rendered statuses, no read.');
        $this->assertSame([], tb_kanban_stray_counts($this->pdo, [1], []), 'No picked workflows, no read.');
    }
}
