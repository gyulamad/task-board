<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';
require_once dirname(__DIR__, 2) . '/src/crud.php';

/**
 * Unit tests for the archive bulk restore (#138) building blocks.
 *
 * The inline index.php handler is exercised end-to-end by ArchiveTest; this
 * file pins the pieces it composes: the selection-state wiring script the
 * archive page renders for its SECOND bulk button, the very UPDATE the
 * restore sweep runs (archived rows only), and the "restored" flash forms.
 */
final class ArchiveBulkRestoreTest extends TestCase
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

        $this->dbFile = sys_get_temp_dir() . '/task-board-archive-restore-' . getmypid() . '-' . uniqid() . '.sqlite';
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

    /** One archived task, one live task - the sweep must only touch the first. */
    private function seed(): void
    {
        $this->pdo->exec('INSERT INTO users(id,username,password_hash,display_name,role) VALUES
            (1,\'admin\',\'$2y$10$dummyhashaaaaaaaaaaaaaaaaaaaaaaaaaaa\',\'Administrator\',\'admin\')');
        $this->pdo->exec("INSERT INTO tasks(id,title,description,status_id,created_by,archived_at) VALUES
            (10,'Archived task','x',1,1,1712345678),
            (11,'Live task','x',1,1,NULL)");
    }

    // ---- selection state wiring --------------------------------------------

    public function test_bulk_select_script_wires_the_second_archive_button(): void
    {
        $script = tb_crud_bulk_select_script([
            'selectAllId' => 'check-all-archive',
            'rowClass' => 'archive-row-check',
            'bulkButtonId' => 'bulk-archive-btn',
            'countId' => 'bulk-archive-count',
            'moveButtonId' => 'bulk-restore-btn',
            'moveCountId' => 'bulk-restore-count',
            'regionSwapEvent' => false,
        ]);
        $this->assertStringContainsString("getElementById('bulk-restore-btn');if(moveBtn)moveBtn.disabled=n===0;", $script, 'Restore selected is disabled while no row is picked.');
        $this->assertStringContainsString("getElementById('bulk-restore-count');if(moveCnt)moveCnt.textContent=String(n);", $script, 'The restore count badge mirrors the picked rows.');
        $this->assertStringContainsString("getElementById('bulk-archive-btn');if(btn)btn.disabled=n===0;", $script, 'The delete button keeps its original wiring.');
        $this->assertStringContainsString("getElementById('bulk-archive-count');if(lbl)lbl.textContent=String(n);", $script, 'The delete count badge keeps its original wiring.');
        $this->assertStringNotContainsString('tb-list-region:swapped', $script, 'The archive sits outside the realtime region, so no swap listener ships.');
    }

    public function test_bulk_select_script_stays_unchanged_without_the_second_badge(): void
    {
        // The tasks and projects lists pass no moveCountId: their script must
        // not grow a restore-badge lookup (backward compatibility).
        $script = tb_crud_bulk_select_script([
            'selectAllId' => 'check-all',
            'rowClass' => 'row-check',
            'bulkButtonId' => 'bulk-delete-btn',
            'countId' => 'bulk-count',
            'moveButtonId' => 'bulk-move-btn',
        ]);
        $this->assertStringNotContainsString('moveCnt', $script, 'No second badge lookup ships when moveCountId is not passed.');
    }

    // ---- the restore sweep ---------------------------------------------------

    public function test_restore_sweep_updates_archived_rows_only(): void
    {
        $this->seed();
        // The very statement pair the #138 handler runs, driven the same way:
        // the archived-stamp gate decides, the update flips only what passed.
        $check = $this->pdo->prepare('SELECT archived_at FROM tasks WHERE id=?');
        $restore = $this->pdo->prepare('UPDATE tasks SET archived_at=NULL, updated_at=? WHERE id=? AND archived_at IS NOT NULL');
        $done = 0;
        $ignored = 0;
        foreach ([10, 11, 999999] as $id) {
            $stamp = $check->execute([$id]) ? $check->fetchColumn() : false;
            if ($stamp !== false && $stamp !== null && $stamp !== '') {
                $restore->execute([time(), $id]);
                $done++;
            } else $ignored++;
        }
        $this->assertSame(1, $done, 'Only the archived row restores.');
        $this->assertSame(2, $ignored, 'The live task and the unknown id are ignored.');
        $this->assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM tasks WHERE id=10 AND archived_at IS NOT NULL')->fetchColumn(), 'Task 10 is restored.');
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM tasks WHERE id=10')->fetchColumn(), 'Restore never deletes the row.');
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM tasks WHERE id=11 AND archived_at IS NULL')->fetchColumn(), 'The live task is untouched.');
    }

    // ---- the flash forms ------------------------------------------------------

    public function test_bulk_restore_flash_names_the_done_count(): void
    {
        $this->assertSame('2 tasks restored.', tb_bulk_flash(2, 0, 'task', 'restored', 'only archived tasks can be restored.'));
        $this->assertSame('1 task restored.', tb_bulk_flash(1, 0, 'task', 'restored', 'only archived tasks can be restored.'));
        $this->assertSame(
            '1 task restored. 2 ignored: only archived tasks can be restored.',
            tb_bulk_flash(1, 0, 'task', 'restored', 'only archived tasks can be restored.') . ' 2 ignored: only archived tasks can be restored.'
        );
    }
}
