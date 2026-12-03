<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #309 (v3): the task create form (?page=new) defaults the Status select
 * to the board's Start default - the status row the is_default_start flag
 * marks (statuses page checkbox / status edit page), not an accident of sort
 * order or naming. Round 1 resolved the default by NAME through
 * scheduler_todo_status_id() and Admin's TESTING verdict bounced it: renaming
 * TODO would silently move the create default to whatever sorted first. V3 is
 * the flagged-row design: the default rides the ROW, renames move the name and
 * never the default. The scheduler's own resolver is byte-untouched (the
 * scheduler and the sign-out checklist keep their "what TODO means" contract);
 * only the create form reads the flag.
 */
final class CreateStatusDefaultTest extends TestCase
{
    /** The create-path task template must resolve its default through the flagged Start default row. */
    public function test_the_create_path_defaults_the_status_through_the_flagged_start_default_row(): void
    {
        $src = (string)file_get_contents(dirname(__DIR__, 2) . '/index.php');

        $this->assertStringContainsString(
            "'status_id'=>(int)(tb_default_start_status_id(\$pdo) ?? 0)",
            $src,
            'The create/edit page task template resolves the fresh-create default through tb_default_start_status_id().'
        );
        $this->assertStringNotContainsString(
            "'status_id'=>(int)(scheduler_todo_status_id(\$pdo) ?? 0)",
            $src,
            'The round-1 name-based default is gone - a renamed TODO must never move the create default.'
        );
        $this->assertStringNotContainsString(
            "'status_id'=>0,'workflow_id'=>null",
            $src,
            'The old bare zero default is gone - no option was marked selected and the browser silently fell back to the first option (BACKLOG on the live board).'
        );
    }

    /** The shared scheduler resolver: TODO by name, else the first non-completion status, else null. */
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

    /** The Start default resolver: the flagged row wins, regardless of name or sort order. */
    public function test_the_flagged_row_is_the_start_default_answer(): void
    {
        $dbFile = sys_get_temp_dir() . '/task-board-309-start-default-' . getmypid() . '-' . uniqid() . '.sqlite';
        Schema::createSqlite($dbFile);
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // The seed flags TODO - the fresh-install default is the process's starting status.
        $todoId = (int)$pdo->query("SELECT id FROM statuses WHERE name='TODO'")->fetchColumn();
        $this->assertSame($todoId, tb_default_start_status_id($pdo), 'The seed-flagged TODO row is the answer.');

        // THE BOUNCED SCENARIO: renaming TODO must not move the default.
        $pdo->exec("UPDATE statuses SET name='QUEUE' WHERE id=" . $todoId);
        $this->assertSame($todoId, tb_default_start_status_id($pdo), 'The flag rides the row: the renamed status is still the default.');
    }

    /** A hand-tipped double flag resolves by display order - never two selected options. */
    public function test_a_double_flag_resolves_by_display_order(): void
    {
        $dbFile = sys_get_temp_dir() . '/task-board-309-double-flag-' . getmypid() . '-' . uniqid() . '.sqlite';
        Schema::createSqlite($dbFile);
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // Flag TODO and DONE both: DONE sorts later, TODO (sort 1) must win.
        $todoId = (int)$pdo->query("SELECT id FROM statuses WHERE name='TODO'")->fetchColumn();
        $doneId = (int)$pdo->query("SELECT id FROM statuses WHERE name='DONE'")->fetchColumn();
        $pdo->exec("UPDATE statuses SET is_default_start=1 WHERE id IN ($todoId,$doneId)");
        $this->assertSame($todoId, tb_default_start_status_id($pdo), 'The lowest sort_order flagged row is the answer.');

        // Flag the pair the other way round in sort order: give DONE the lower sort.
        $pdo->exec("UPDATE statuses SET sort_order=CASE WHEN id=$doneId THEN 0 ELSE sort_order END");
        $this->assertSame($doneId, tb_default_start_status_id($pdo), 'The re-sorted lowest flagged row is the answer.');
    }

    /** Zero flagged rows is a configured state: no explicit default, the form falls back to its first option. */
    public function test_no_flagged_row_resolves_to_null(): void
    {
        $dbFile = sys_get_temp_dir() . '/task-board-309-no-flag-' . getmypid() . '-' . uniqid() . '.sqlite';
        Schema::createSqlite($dbFile);
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $pdo->exec('UPDATE statuses SET is_default_start=0');
        $this->assertNull(tb_default_start_status_id($pdo), 'Nothing flagged = no explicit default (the configured first-option fallback).');

        // An empty status table answers null too.
        $pdo->exec('DELETE FROM statuses');
        $this->assertNull(tb_default_start_status_id($pdo), 'An empty status table resolves to null.');
    }
}
