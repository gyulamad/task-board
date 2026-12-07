<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #38 - every workflow picker renders the Workflows-page order.
 *
 * The report: the Workflows list page renders and reorders its rows by
 * sort_order (the #220 drag-n-drop), but every workflow SELECT on the board
 * (kanban picker, task create/edit, status parent-workflow, ticket-type
 * filter+form, the messenger account form, the shared filter card and its
 * live repopulation JSON) read the rows ORDER BY name,id - so a department
 * that arranged its pipelines on the list page saw the pickers contradict
 * that order. The whole fix is one ordering pair: workflow_options() and
 * workflow_options_with_departments() (the #295 scope twin whose rows feed
 * the filter card's server render AND the client-side repopulation) now
 * sort by the Workflows page's sort_order first, name then id as the
 * tiebreak, and the messenger form's select rides the same sequence.
 *
 * Pinned here, pure: sort_order wins over name order (the negative shape
 * the pristine tree renders), equal positions tie on name then id - the
 * id tiebreak is reachable because names are unique only PER DEPARTMENT
 * (#269), so two department-separated rows may share a name and must then
 * fall back to their id order - and the department twin carries the same
 * sequence with its department_id payload so the two lists can never
 * disagree on an option's position.
 */
final class WorkflowPickerOrderTest extends TestCase
{
    private PDO $pdo;

    private string $dbFile;

    protected function setUp(): void
    {
        $this->dbFile = sys_get_temp_dir() . '/task-board-38-picker-order-' . getmypid() . '-' . uniqid() . '.sqlite';
        Schema::createSqlite($this->dbFile);
        $this->pdo = new PDO('sqlite:' . $this->dbFile);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA foreign_keys=ON');
        // The #52 bootstrap rows (the Delivery workflow and its memberships)
        // are cleared: this file pins the ordering of the rows the fixture
        // inserts, and the installer's sort_order 1 row would tie into every
        // expected sequence.
        $this->pdo->exec('DELETE FROM workflow_statuses');
        $this->pdo->exec('DELETE FROM workflows');
    }

    protected function tearDown(): void
    {
        unset($this->pdo);
        @unlink($this->dbFile);
    }

    /** Inserts a workflow row directly; $sortOrder drives the list-page order. */
    private function addWorkflow(string $name, int $sortOrder, ?int $departmentId = null): int
    {
        $ins = $this->pdo->prepare(
            'INSERT INTO workflows(name,dept_scope,department_id,sort_order,created_at,updated_at) VALUES(?,?,?,?,?,?)'
        );
        $ins->execute([$name, $departmentId === null ? 0 : $departmentId, $departmentId, $sortOrder, time(), time()]);
        return (int)$this->pdo->lastInsertId();
    }

    public function test_workflow_options_follow_the_workflows_page_sort_order(): void
    {
        // The sort_order sequence deliberately contradicts the name order:
        // name order would answer Alpha, Mid, Zeta - the pristine shape the
        // negative control fails at.
        $zeta = $this->addWorkflow('Zeta', 1);
        $alpha = $this->addWorkflow('Alpha', 2);
        $mid = $this->addWorkflow('Mid', 3);

        $rows = workflow_options($this->pdo);

        $this->assertSame(
            [$zeta, $alpha, $mid],
            array_map(static fn(array $r): int => (int)$r['id'], $rows),
            'workflow_options() renders the Workflows-page drag-n-drop order, not name order (#38).'
        );
        $this->assertSame(
            ['Zeta', 'Alpha', 'Mid'],
            array_map(static fn(array $r): string => (string)$r['name'], $rows)
        );
    }

    public function test_equal_positions_tie_on_name_then_id(): void
    {
        // Two rows share sort_order 2: the name breaks the tie (Alpha before
        // Beta) while Zeta keeps the lead on its lower position.
        $zeta = $this->addWorkflow('Zeta', 1);
        $beta = $this->addWorkflow('Beta', 2);
        $alpha = $this->addWorkflow('Alpha', 2);

        $rows = workflow_options($this->pdo);

        $this->assertSame(
            [$zeta, $alpha, $beta],
            array_map(static fn(array $r): int => (int)$r['id'], $rows),
            'Rows sharing a position tie on name asc (#38).'
        );
    }

    public function test_same_name_in_two_departments_ties_on_id(): void
    {
        // Names are unique only per department (#269): two "Kanban" rows in
        // two departments may exist and must then fall back to id order -
        // the sort_order tiebreak's last resort.
        $this->pdo->exec("INSERT INTO departments(name,created_at,updated_at) VALUES('Dept A',0,0)");
        $this->pdo->exec("INSERT INTO departments(name,created_at,updated_at) VALUES('Dept B',0,0)");
        $depA = (int)$this->pdo->query("SELECT id FROM departments WHERE name='Dept A'")->fetchColumn();
        $depB = (int)$this->pdo->query("SELECT id FROM departments WHERE name='Dept B'")->fetchColumn();

        $first = $this->addWorkflow('Kanban', 5, $depA);
        $second = $this->addWorkflow('Kanban', 5, $depB);
        $this->assertGreaterThan($first, $second, 'The fixture inserts the two same-named rows in id order.');

        $rows = workflow_options($this->pdo);

        $this->assertSame(
            [$first, $second],
            array_map(static fn(array $r): int => (int)$r['id'], $rows),
            'Same-name rows in different departments tie on id (#38).'
        );
    }

    public function test_department_twin_rides_the_same_order_with_its_payload(): void
    {
        // The #295 scope twin feeds the filter card's server render AND the
        // client-side repopulation JSON - it must answer the exact sequence
        // workflow_options() answers, carrying each row's department id.
        $this->pdo->exec("INSERT INTO departments(name,created_at,updated_at) VALUES('Ops',0,0)");
        $ops = (int)$this->pdo->query("SELECT id FROM departments WHERE name='Ops'")->fetchColumn();

        $zeta = $this->addWorkflow('Zeta', 1);
        $alpha = $this->addWorkflow('Alpha', 2, $ops);

        $picker = workflow_options($this->pdo);
        $twin = workflow_options_with_departments($this->pdo);

        $this->assertSame(
            array_map(static fn(array $r): int => (int)$r['id'], $picker),
            array_map(static fn(array $r): int => (int)$r['id'], $twin),
            'The department twin never disagrees with the picker on an option position (#38).'
        );
        $this->assertSame(
            [$zeta, $alpha],
            array_map(static fn(array $r): int => (int)$r['id'], $twin),
            'The twin renders the Workflows-page order too (#38).'
        );
        $this->assertSame(
            [null, $ops],
            array_map(static fn(array $r): ?int => $r['department_id'] === null ? null : (int)$r['department_id'], $twin),
            'Each twin row still carries its department id for the scoping (#244).'
        );
    }
}
