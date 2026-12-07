<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';
require_once dirname(__DIR__, 2) . '/src/crud.php';

/**
 * Unit tests for the archive bulk delete (#49) building blocks.
 *
 * The inline index.php handler is exercised end-to-end by ArchiveTest; this
 * file pins the pieces it composes: the selection-state wiring script the
 * archive page renders, the shared tb_bulk_apply sweep with the very DELETE
 * the handler runs, and the "deleted permanently" flash forms.
 */
final class ArchiveBulkDeleteTest extends TestCase
{
    private PDO $pdo;
    private string $dbFile;

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $this->dbFile = sys_get_temp_dir() . '/task-board-archive-bulk-' . getmypid() . '-' . uniqid() . '.sqlite';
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

    /** Two archived tasks (one per creator), one active and one attachment row. */
    private function seed(): void
    {
        $this->pdo->exec('INSERT INTO users(id,username,password_hash,display_name,role) VALUES
            (1,\'admin\',\'$2y$10$dummyhashaaaaaaaaaaaaaaaaaaaaaaaaaaa\',\'Administrator\',\'admin\'),
            (2,\'zita\',\'$2y$10$dummyhashbbbbbbbbbbbbbbbbbbbbbbbbbbb\',\'Zita User\',\'user\')');
        $this->pdo->exec("INSERT INTO tasks(id,title,description,status_id,created_by,archived_at) VALUES
            (10,'Archived admin task','x',1,1,'2026-01-02 03:04:05'),
            (11,'Archived zita task','x',1,2,'2026-01-02 03:04:06'),
            (12,'Active task','x',1,2,NULL)");
        $this->pdo->exec("INSERT INTO attachments(task_id,user_id,original_name,stored_name,file_size,mime_type) VALUES
            (10,1,'evidence.txt','stored-evidence.txt',24,'text/plain')");
    }

    // ---- selection state wiring --------------------------------------------

    public function test_bulk_select_script_wires_the_archive_selection_state(): void
    {
        $script = tb_crud_bulk_select_script([
            'selectAllId' => 'check-all-archive',
            'rowClass' => 'archive-row-check',
            'bulkButtonId' => 'bulk-archive-btn',
            'countId' => 'bulk-archive-count',
            'regionSwapEvent' => false,
        ]);
        $this->assertStringContainsString("getElementById('check-all-archive')", $script, 'The header checkbox drives the page selection.');
        $this->assertStringContainsString("querySelectorAll('.archive-row-check')", $script, 'The row checkboxes are the selection.');
        $this->assertStringContainsString("getElementById('bulk-archive-btn');if(btn)btn.disabled=n===0;", $script, 'Delete selected is disabled while no row is picked.');
        $this->assertStringContainsString("all.checked=n>0&&n===bs.length;all.indeterminate=n>0&&n<bs.length;", $script, 'The header box shows all/indeterminate/none selection state.');
        $this->assertStringContainsString("lbl.textContent=String(n);", $script, 'The count badge mirrors the picked rows.');
        $this->assertStringContainsString("classList.contains('archive-row-check')", $script, 'Single-row picks re-sync the state.');
        $this->assertStringNotContainsString('tb-list-region:swapped', $script, 'The archive sits outside the realtime region, so no swap listener ships.');
    }

    // ---- the bulk delete sweep ----------------------------------------------

    public function test_bulk_delete_sweep_grants_administrators_every_archived_id(): void
    {
        $this->seed();
        $_SESSION['user'] = ['id' => 1, 'username' => 'admin', 'display_name' => 'Administrator', 'role' => 'admin'];
        $result = tb_bulk_apply(
            $this->pdo,
            [10, 11],
            'SELECT created_by FROM tasks WHERE id=?',
            'DELETE FROM tasks WHERE id=?'
        );
        $this->assertSame(['done' => 2, 'skipped' => 0], $result);
        $this->assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM tasks WHERE id IN (10,11)')->fetchColumn());
        // The cascade wiped the archived task's attachment row with it.
        $this->assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM attachments WHERE task_id=10')->fetchColumn());
        // The active task is never in the archive selection, so it survives.
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM tasks WHERE id=12')->fetchColumn());
    }

    public function test_bulk_delete_sweep_skips_tasks_the_user_does_not_own(): void
    {
        $this->seed();
        $_SESSION['user'] = ['id' => 2, 'username' => 'zita', 'display_name' => 'Zita User', 'role' => 'user'];
        $result = tb_bulk_apply(
            $this->pdo,
            [10, 11],
            'SELECT created_by FROM tasks WHERE id=?',
            'DELETE FROM tasks WHERE id=?'
        );
        $this->assertSame(['done' => 1, 'skipped' => 1], $result, 'Only the creator\'s own archived task goes.');
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM tasks WHERE id=10')->fetchColumn());
        $this->assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM tasks WHERE id=11')->fetchColumn());
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM attachments WHERE task_id=10')->fetchColumn(), 'A skipped task keeps its rows and its attachment.');
    }

    public function test_bulk_delete_flash_names_the_done_and_skip_counts(): void
    {
        $this->assertSame('2 tasks deleted permanently.', tb_bulk_flash(2, 0, 'task', 'deleted permanently', 'only administrators or the task creator can delete a task.'));
        $this->assertSame('1 task deleted permanently.', tb_bulk_flash(1, 0, 'task', 'deleted permanently', 'only administrators or the task creator can delete a task.'));
        $this->assertSame(
            '0 tasks deleted permanently. 1 skipped: only administrators or the task creator can delete a task.',
            tb_bulk_flash(0, 1, 'task', 'deleted permanently', 'only administrators or the task creator can delete a task.')
        );
    }
}
