<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #309: the task create form (?page=new) defaults the Status select to
 * the board's TODO - the process document's starting status - instead of
 * leaking whatever status happens to sort first. The default is resolved by
 * scheduler_todo_status_id(), the same resolver the auto-reopen scheduler and
 * the sign-out checklist share, so every consumer keeps agreeing on what
 * "TODO" means on this board. The source pin holds the create path to the
 * shared resolver (a hardcoded id or a first-option default regresses both).
 */
final class CreateStatusDefaultTest extends TestCase
{
    /** The create-path task template must resolve its default through the shared TODO resolver. */
    public function test_the_create_path_defaults_the_status_through_the_shared_todo_resolver(): void
    {
        $src = (string)file_get_contents(dirname(__DIR__, 2) . '/index.php');

        $this->assertStringContainsString(
            "'status_id'=>(int)(scheduler_todo_status_id(\$pdo) ?? 0)",
            $src,
            'The create/edit page task template resolves the fresh-create default through scheduler_todo_status_id().'
        );
        $this->assertStringNotContainsString(
            "'status_id'=>0,'workflow_id'=>null",
            $src,
            'The old bare zero default is gone - no option was marked selected and the browser silently fell back to the first option (BACKLOG on the live board).'
        );
    }

    /** The shared resolver: TODO by name, else the first non-completion status, else null. */
    public function test_scheduler_todo_status_id_prefers_todo_then_first_non_completion(): void
    {
        $dbFile = sys_get_temp_dir() . '/task-board-309-resolver-' . getmypid() . '-' . uniqid() . '.sqlite';
        Schema::createSqlite($dbFile);
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // The seed layout: TODO (sort 1), IN PROGRESS (sort 2), DONE (sort 3, completion).
        $todoId = (int)$pdo->query("SELECT id FROM statuses WHERE name='TODO'")->fetchColumn();
        $this->assertSame($todoId, scheduler_todo_status_id($pdo), 'The named TODO status is the resolver answer.');

        // TODO renamed away: the first non-completion status by sort order takes over.
        $pdo->exec("UPDATE statuses SET name='QUEUE' WHERE id=" . $todoId);
        $firstOpenId = (int)$pdo->query('SELECT id FROM statuses WHERE is_done=0 ORDER BY sort_order,id LIMIT 1')->fetchColumn();
        $this->assertSame($firstOpenId, scheduler_todo_status_id($pdo), 'Without a TODO the first non-completion status is the answer.');

        // No statuses at all: null, and the create form falls back to no explicit default.
        $pdo->exec('DELETE FROM statuses');
        $this->assertNull(scheduler_todo_status_id($pdo), 'An empty status table resolves to null (the form keeps the first-option fallback).');

        unset($pdo);
        @unlink($dbFile);
    }
}
