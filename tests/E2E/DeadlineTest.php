<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\HttpResponse;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #281: every task carries an optional deadline - set on the create and
 * edit forms through the native date input, rendered on the task page, the
 * task list (a sortable Deadline column), the kanban cards and the waterflow
 * blocks. An overdue task - a deadline before today while the status is not
 * a done one - is flagged with the red alarm badge, and the containers that
 * render the task as a whole (the list row, the kanban card, the waterflow
 * block) add the red-ish border/background, so the alarm reads on every
 * surface a task shows up on.
 *
 * The suite covers: the save path through the real form (create, edit
 * prefill, clearing), the strict date validation (an impossible calendar
 * date is refused, not mangled), the Deadline column with its empty em dash,
 * the sortable header, the overdue alarm on all four surfaces, the done-task
 * exception (a past deadline on a done status is not overdue), the clone
 * prefill, the field-level audit row, and the old-board self-heal (the
 * column comes back on the first request after the upgrade lands).
 */
final class DeadlineTest extends E2eTestCase
{
    /** A date N days from today, in the form the date input submits. */
    private static function dateOffset(int $days): string
    {
        return date('Y-m-d', strtotime($days . ' days'));
    }

    /** Creates a task through the real form; extra fields ride the POST. */
    private function createTask(AppSession $session, string $title, array $extra = []): int
    {
        $session->get('/?page=new');
        $response = $session->post('/?page=new', array_merge([
            'action' => 'save_task', 'id' => '0', 'title' => $title,
            'description' => 'Deadline fixture.', 'status_id' => '1',
            // #50: the deadline flags render on the kanban card too - fixtures
            // ride the General board the bare landing opens (extra may override).
            'workflow_id' => (string)TestServer::pdo()->query("SELECT id FROM workflows ORDER BY id LIMIT 1")->fetchColumn(),
            'parent_id' => '', 'assignees' => [],
        ], $extra));
        $this->assertSame(302, $response->status, 'The fixture task saves. Body: ' . substr($response->body, 0, 500));
        if (!preg_match('/page=task&id=(\d+)/', (string)$response->header('location'), $m)) {
            $this->fail('Task creation did not redirect to the task page.');
        }
        return (int)$m[1];
    }

    /** The stored deadline of one task, straight from the database. */
    private function storedDeadline(int $taskId): ?string
    {
        $row = TestServer::pdo()->prepare('SELECT deadline FROM tasks WHERE id=?');
        $row->execute([$taskId]);
        $value = $row->fetchColumn();
        $row->closeCursor();
        return $value === false || $value === null || $value === '' ? null : (string)$value;
    }

    /** The tasks table's column names. The statement is closed explicitly:
     * an unfinalized PRAGMA handle holds the SQLite shared read lock, and
     * the next HTTP request's boot-time self-heal (the DDL of this very
     * test) would then wait on the lock past the client timeout. */
    private function taskColumns(): array
    {
        $pdo = TestServer::pdo();
        // #248: the catalog read is dialect-branched - PRAGMA table_info is
        // SQLite-only syntax and dies with error 1064 on the MySQL CI job
        // (the same class the WorkflowDragDropTest fixture already fixed).
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            return array_column($pdo->query('SHOW COLUMNS FROM tasks')->fetchAll(PDO::FETCH_ASSOC), 'Field');
        }
        $stmt = $pdo->query('PRAGMA table_info(tasks)');
        $names = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'name');
        $stmt->closeCursor();
        return $names;
    }

    public function test_the_deadline_saves_renders_and_flags_overdue_on_every_surface(): void
    {
        $admin = $this->adminSession();
        $future = self::dateOffset(10);
        $past = self::dateOffset(-5);
        $fresh = $this->createTask($admin, 'Deadline fixture: future', ['deadline' => $future]);
        $late = $this->createTask($admin, 'Deadline fixture: overdue', ['deadline' => $past]);
        $done = $this->createTask($admin, 'Deadline fixture: done', ['deadline' => $past, 'status_id' => '3']);
        $none = $this->createTask($admin, 'Deadline fixture: none');

        // The database stores exactly the submitted calendar date.
        $this->assertSame($future, $this->storedDeadline($fresh), 'The future deadline is stored.');
        $this->assertSame($past, $this->storedDeadline($late), 'The past deadline is stored.');
        $this->assertNull($this->storedDeadline($none), 'No deadline stays null.');

        // The task page shows the deadline badge; the overdue task renders
        // the red alarm badge, the future one the plain badge. #292: the
        // plain badge follows the app's neutral gray idiom now.
        $page = $admin->get('/?page=task&id=' . $fresh);
        $this->assertTrue($page->contains('<span class="badge text-bg-secondary" title="Deadline">' . $future . '</span>'), 'The task page shows the deadline badge.');
        $latePage = $admin->get('/?page=task&id=' . $late);
        $this->assertTrue($latePage->contains('<span class="badge text-bg-danger" title="Overdue - deadline was ' . $past . '">' . $past . '</span>'), 'The overdue task page shows the red alarm badge.');

        // The task list: the Deadline column renders both shapes, the overdue
        // row carries the red background, the done task with a past deadline
        // is NOT overdue, and the no-deadline row keeps the em dash.
        $list = $admin->get('/?page=tasks');
        $this->assertTrue($list->contains('href="?page=tasks&amp;sort=deadline'), 'The Deadline column header is sortable.');
        $this->assertTrue($list->contains('<td><span class="badge text-bg-secondary" title="Deadline">' . $future . '</span></td>'), 'The list shows the future deadline.');
        $this->assertTrue($list->contains('<td><span class="badge text-bg-danger" title="Overdue - deadline was ' . $past . '">' . $past . '</span></td>'), 'The list shows the red alarm badge.');
        $this->assertTrue($list->contains('<tr class="table-danger">'), 'The overdue row carries the red background.');
        $this->assertTrue($list->contains('<td><span class="muted">&mdash;</span></td>') || $list->contains('<td><span class="muted">—</span></td>'), 'The no-deadline cell keeps the em dash.');
        $this->assertSame(1, substr_count((string)$list->body, '<tr class="table-danger">'), 'Exactly the one overdue row is highlighted (the done task is not).');

        // The kanban card: the badge on the meta row, the red border on the
        // overdue card only.
        $board = $admin->get('/?page=kanban');
        $this->assertTrue($board->contains('title="Deadline">' . $future . '</span>'), 'The kanban card shows the deadline.');
        $this->assertTrue($board->contains('border rounded p-2 mb-2 border-danger" draggable="true" data-task-id="' . $late . '"'), 'The overdue card carries the red border.');
        $this->assertFalse($board->contains('border rounded p-2 mb-2 border-danger" draggable="true" data-task-id="' . $fresh . '"'), 'The future card stays plain.');
        $this->assertTrue($board->contains('title="Overdue - deadline was ' . $past . '"'), 'The overdue card shows the red alarm badge.');

        // The waterflow block: the same two shapes.
        $water = $admin->get('/?page=waterflow');
        $this->assertTrue($water->contains('waterflow-task border-danger" style='), 'The overdue block carries the red border.');
        $this->assertTrue($water->contains('title="Deadline">' . $future . '</span>'), 'The waterflow block shows the deadline.');

        // The edit form prefills the stored date; clearing it empties the
        // column again; the audit trail records the change.
        $edit = $admin->get('/?page=edit&id=' . $fresh);
        $this->assertTrue($edit->contains('<input class="form-control" type="date" name="deadline" id="task-deadline" value="' . $future . '">'), 'The edit form prefills the deadline.');
        $admin->get('/?page=edit&id=' . $fresh);
        // #52: save_task refuses workflow_id 0 - the POST carries no workflow
        // key and the harness backfills the task's own workflow/status/project;
        // the edit only clears the deadline.
        $cleared = $admin->post('/?page=edit&id=' . $fresh, [
            'action' => 'save_task', 'id' => (string)$fresh, 'title' => 'Deadline fixture: future',
            'description' => 'Deadline fixture.', 'status_id' => '1',
            'complexity' => '1', 'priority' => '1',
            'parent_id' => '', 'assignees' => [], 'deadline' => '',
        ]);
        $this->assertSame(302, $cleared->status, 'The cleared deadline saves.');
        $this->assertNull($this->storedDeadline($fresh), 'The cleared deadline is gone from the database.');
        $audit = TestServer::pdo()->prepare("SELECT COUNT(*) FROM task_history WHERE task_id=? AND field='deadline'");
        $audit->execute([$fresh]);
        $this->assertGreaterThanOrEqual(1, (int)$audit->fetchColumn(), 'The deadline change is audited like every other field.');
        $audit->closeCursor();
    }

    public function test_the_deadline_validates_strictly_and_the_clone_prefills(): void
    {
        $admin = $this->adminSession();
        $source = $this->createTask($admin, 'Deadline fixture: clone source', ['deadline' => self::dateOffset(3)]);

        // An impossible calendar date is refused with the exact message and
        // nothing is stored - the strict form of every other field check.
        $before = (int)TestServer::pdo()->query('SELECT COUNT(*) FROM tasks')->fetchColumn();
        $admin->get('/?page=new');
        $bad = $admin->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => 'Deadline fixture: bad date',
            'description' => 'Deadline fixture.', 'status_id' => '1',
            'parent_id' => '', 'assignees' => [], 'deadline' => '2026-02-31',
        ]);
        $this->assertSame(200, $bad->status, 'The refusal renders the form (no redirect).');
        $this->assertTrue($bad->contains('Deadline must be a real calendar date.'), 'The impossible date is named.');
        $this->assertSame($before, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM tasks')->fetchColumn(), 'Nothing was stored.');

        // A non-date string cannot smuggle itself in either.
        $admin->get('/?page=new');
        $junk = $admin->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => 'Deadline fixture: junk date',
            'description' => 'Deadline fixture.', 'status_id' => '1',
            'parent_id' => '', 'assignees' => [], 'deadline' => 'not-a-date',
        ]);
        $this->assertSame(200, $junk->status);
        $this->assertTrue($junk->contains('Deadline must be a date in YYYY-MM-DD form.'), 'The non-date shape is named.');

        // The clone (#46) prefills the deadline like every other saved field.
        $clone = $admin->get('/?page=new&clone=' . $source);
        $this->assertTrue(
            $clone->contains('<input class="form-control" type="date" name="deadline" id="task-deadline" value="' . self::dateOffset(3) . '">'),
            'The clone form prefills the source deadline.'
        );
    }

    public function test_an_old_board_gains_the_deadline_column_by_itself(): void
    {
        $admin = $this->adminSession();
        $pdo = TestServer::pdo();
        $source = $this->createTask($admin, 'Deadline fixture: legacy board', ['deadline' => self::dateOffset(2)]);

        // Reshape the table into its pre-#281 form - the shape an existing
        // production board has when this deployment lands. The deadline has
        // no index and no constraint, so dropping it is the whole legacy
        // shape; on real (MySQL) boards the self-heal runs the equivalent
        // ADD COLUMN. (The canonical create-copy-drop-rename rebuild of the
        // #269 fixture is not needed: a plain DROP COLUMN leaves every other
        // column, index and FK untouched.)
        $pdo->exec('ALTER TABLE tasks DROP COLUMN deadline');
        $this->assertNotContains('deadline', $this->taskColumns(), 'The legacy shape has no deadline column.');

        // Any request runs the boot-time self-heal: the column comes back
        // and the stored data is still there (the self-heal adds an empty
        // column; the data that existed before the drop is not resurrected -
        // the legacy board simply starts with empty deadlines, exactly what
        // the ADD COLUMN DEFAULT NULL produces on production).
        $this->assertSame(200, $admin->get('/?page=tasks')->status);

        $this->assertContains('deadline', $this->taskColumns(), 'The self-heal added the deadline column.');
        // storedDeadline() closes its statement: a variable-held, active
        // SELECT keeps the SQLite read transaction open, and the next HTTP
        // request's activity-log INSERT would wait on that lock past the
        // client timeout (the exact hang this test had on its first draft).
        $this->assertNull($this->storedDeadline($source), 'The healed column starts empty.');
        $list = $admin->get('/?page=tasks');
        $this->assertSame(200, $list->status, 'The list renders on the healed schema.');
        $this->assertTrue($list->contains('sort=deadline'), 'The Deadline column rides the healed schema.');
    }
}
