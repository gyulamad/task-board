<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Unit tests for tb_delete_department (#152) - the catalog-safe department
 * delete. The report: the naive move (UPDATE ticket_types SET
 * department_id=NULL, dept_scope=0 WHERE department_id=? ahead of the
 * DELETE) dies with an opaque SQLSTATE UNIQUE(dept_scope, name) whenever the
 * department carries a copy of a name the department-less group already
 * serves - the live board's bootstrap department is gone and its five
 * standing names sit at dept_scope=0, so deleting any fresh department (the
 * #44 seed gives it the same five names) killed the whole action.
 *
 * The merge contract these tests pin: a copy with a same-name standing row
 * retargets its references (the tasks holding its token, the messenger
 * accounts defaulting to it) onto the standing row and drops - no duplicate
 * (0, name) row is created; a copy with no standing twin keeps its own row
 * and moves (the #44 rule, the same id survives); the whole thing is one
 * transaction (a residual failure rolls everything back and answers the
 * typed friendly error, never a raw SQLSTATE); the workflows lose only the
 * department link; and a department-less group with no same-name rows still
 * takes the whole catalog by the plain move (the #44-era shape the rig's
 * fresh databases run under).
 */
final class DepartmentDeleteMergeTest extends TestCase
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

        $this->dbFile = sys_get_temp_dir() . '/task-board-dept-merge-' . getmypid() . '-' . uniqid() . '.sqlite';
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

    /** Two departments, the standing five served by the department-less
     * group (the live-board shape: the bootstrap department is gone and its
     * catalog stayed), a doomed department seeded with the same five names
     * plus one custom type, a workflow of the doomed department, tasks
     * holding the doomed 'Bug' and the custom token, and a messenger
     * account defaulting to the doomed 'Bug'. */
    private function seedLiveShape(): array
    {
        // The schema seeds departments 1 / workflows 1 / statuses 1-3 - the
        // fixtures ride ids well above them.
        $this->pdo->exec("INSERT INTO users(id,username,password_hash,display_name,role) VALUES
            (1,'admin','\$2y\$10\$dummyhashaaaaaaaaaaaaaaaaaaaaaaaaaaa','Administrator','admin')");
        $this->pdo->exec("INSERT INTO departments(id,name,description,created_by,created_at,updated_at) VALUES
            (90,'Doomed','goes away',1,0,0)");
        // The standing catalog at dept_scope=0 (department_id NULL - the
        // rows serve the department-less group).
        $this->pdo->exec("INSERT INTO ticket_types(id,department_id,dept_scope,name) VALUES
            (100,NULL,0,'Bug'),
            (101,NULL,0,'Feature'),
            (102,NULL,0,'Spike'),
            (103,NULL,0,'Release'),
            (104,NULL,0,'Verified')");
        // The doomed department's own catalog: the same five seeded names
        // (tb_seed_department_ticket_types) plus one custom row.
        $this->pdo->exec("INSERT INTO ticket_types(id,department_id,dept_scope,name) VALUES
            (110,90,90,'Bug'),
            (111,90,90,'Feature'),
            (112,90,90,'Spike'),
            (113,90,90,'Release'),
            (114,90,90,'Verified'),
            (115,90,90,'Priority lane')");
        // A workflow of the doomed department (loses only the link) and the
        // tasks riding the doomed catalog's tokens.
        $this->pdo->exec("INSERT INTO workflows(id,name,department_id) VALUES (90,'Doomed Flow',90)");
        $this->pdo->exec("INSERT INTO tasks(id,title,description,status_id,created_by,ticket_type,workflow_id) VALUES
            (190,'Typed rider','x',1,1,'tt110',90),
            (191,'Custom rider','x',1,1,'tt115',90)");
        $this->pdo->exec("INSERT INTO messenger_accounts(id,name,adapter,default_ticket_type_id,created_at,updated_at) VALUES
            (190,'Rig account','email',110,0,0)");
        return ['standingBug' => 100, 'copyBug' => 110, 'custom' => 115];
    }

    public function test_the_merge_retargets_references_and_drops_the_superseded_copies(): void
    {
        $ids = $this->seedLiveShape();

        tb_delete_department($this->pdo, 90);

        // AC1: the department row is gone.
        $this->assertFalse(
            $this->pdo->query('SELECT id FROM departments WHERE id=90')->fetchColumn(),
            'The department row is gone.'
        );
        // AC2: no duplicate (0, name) rows - each of the five names is
        // served by exactly one row, the STANDING one (same id).
        $scopeZero = $this->pdo->query("SELECT name, COUNT(*) AS n FROM ticket_types WHERE dept_scope=0 AND name IN ('Bug','Feature','Spike','Release','Verified') GROUP BY name")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame(5, count($scopeZero), 'All five names are still served.');
        foreach ($scopeZero as $row) {
            $this->assertSame(1, (int)$row['n'], 'No duplicate (0, ' . $row['name'] . ') row was created.');
        }
        $this->assertSame(
            [100, 101, 102, 103, 104],
            array_map('intval', $this->pdo->query("SELECT id FROM ticket_types WHERE dept_scope=0 AND name IN ('Bug','Feature','Spike','Release','Verified') ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)),
            'The standing rows serve the names - the superseded copies are gone.'
        );
        $this->assertFalse(
            $this->pdo->query('SELECT id FROM ticket_types WHERE id=' . $ids['copyBug'])->fetchColumn(),
            'The doomed Bug copy was dropped, not moved.'
        );
        // AC2: the references keep a valid type - the task's token now names
        // the standing row, the messenger default follows.
        $this->assertSame(
            'tt' . $ids['standingBug'],
            $this->pdo->query('SELECT ticket_type FROM tasks WHERE id=190')->fetchColumn(),
            'The task holding the doomed token rides the standing row now.'
        );
        $this->assertSame(
            $ids['standingBug'],
            (int)$this->pdo->query('SELECT default_ticket_type_id FROM messenger_accounts WHERE id=190')->fetchColumn(),
            'The messenger account default retargeted onto the standing row.'
        );
        // AC2 (the save-ability clause, at the resolver level): the
        // retargeted token validates against the department the task's
        // workflow is filed under - the department-less workflow serves the
        // department-less group, the standing row lives there.
        $this->assertSame(
            'tt' . $ids['standingBug'],
            tb_ticket_type_resolve($this->pdo, 'tt' . $ids['standingBug'], 'tt' . $ids['copyBug'], 90),
            'The retargeted pick resolves cleanly on the department-less workflow.'
        );
        // AC3 (the served marker): the scope map reads the department-less
        // workflow as 0, so the served workflow option carries the
        // documented data-dept="0" marker (tb_workflow_dept_attr, the code
        // that renders the attribute).
        $GLOBALS['tb_status_scope_map'] = null;
        $scopeMap = tb_status_scope_map($this->pdo);
        $this->assertSame(0, $scopeMap['dept'][90] ?? -1, 'The scope map serves the department-less workflow as 0.');
        $this->assertSame(' data-dept="0"', tb_workflow_dept_attr($scopeMap, 90), 'The served option carries the documented none marker.');
        $GLOBALS['tb_status_scope_map'] = null;
        // AC3: the workflow keeps its statuses and loses only the link.
        $this->assertSame(
            1,
            (int)$this->pdo->query('SELECT COUNT(*) FROM workflows WHERE id=90 AND department_id IS NULL')->fetchColumn(),
            'The workflow lost only the department link.'
        );
    }

    public function test_a_custom_name_moves_and_keeps_its_row(): void
    {
        $ids = $this->seedLiveShape();

        tb_delete_department($this->pdo, 90);

        // AC2 (the move branch): the custom row has no standing twin - it
        // keeps its own id and moves to the department-less group.
        $row = $this->pdo->query('SELECT department_id, dept_scope, name FROM ticket_types WHERE id=' . $ids['custom'])->fetch();
        $this->assertNotFalse($row, 'The custom row survived the delete.');
        $this->assertNull($row['department_id'], 'The custom row left the department.');
        $this->assertSame(0, (int)$row['dept_scope'], 'The custom row serves the department-less group.');
        $this->assertSame('Priority lane', $row['name'], 'The custom row kept its name.');
        $this->assertSame(
            'tt' . $ids['custom'],
            $this->pdo->query('SELECT ticket_type FROM tasks WHERE id=191')->fetchColumn(),
            'The task holding the custom token kept it - the row it names still exists.'
        );
        // The save-ability clause at the resolver level: the moved row serves
        // the department-less group, the department-less workflow's scope is
        // 0 - the same token still resolves.
        $this->assertSame(
            'tt' . $ids['custom'],
            tb_ticket_type_resolve($this->pdo, 'tt' . $ids['custom'], 'tt' . $ids['custom'], 90),
            'The moved custom type still resolves on the department-less workflow.'
        );
    }

    public function test_a_residual_failure_answers_typed_and_rolls_everything_back(): void
    {
        $ids = $this->seedLiveShape();
        // Poison the substrate: without the accounts table the first merge
        // step's messenger retarget cannot run, so the transaction dies.
        $this->pdo->exec('DROP TABLE messenger_accounts');

        try {
            tb_delete_department($this->pdo, 90);
            $this->fail('The poisoned substrate must surface the typed friendly error.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('could not be deleted', $e->getMessage(), 'The error is the typed friendly one.');
            $this->assertStringNotContainsString('SQLSTATE', $e->getMessage(), 'No opaque SQLSTATE leaks (#294).');
        }

        // The rollback: nothing moved, nothing dropped, nothing deleted.
        $this->assertNotFalse(
            $this->pdo->query('SELECT id FROM departments WHERE id=90')->fetchColumn(),
            'The department row survived the failed delete.'
        );
        $this->assertSame(
            '90',
            (string)$this->pdo->query('SELECT department_id FROM ticket_types WHERE id=' . $ids['copyBug'])->fetchColumn(),
            'The doomed copy still belongs to its department - the merge rolled back.'
        );
        $this->assertSame(
            '90',
            (string)$this->pdo->query('SELECT department_id FROM ticket_types WHERE id=' . $ids['custom'])->fetchColumn(),
            'The custom copy did not move either - the whole round is one transaction.'
        );
        $this->assertSame(
            'tt' . $ids['copyBug'],
            $this->pdo->query('SELECT ticket_type FROM tasks WHERE id=190')->fetchColumn(),
            'The task token is untouched by the failed round.'
        );
        $this->assertSame(
            90,
            (int)$this->pdo->query('SELECT department_id FROM workflows WHERE id=90')->fetchColumn(),
            'The workflow link is untouched by the failed round.'
        );
    }

    public function test_a_catalog_with_no_same_name_rows_still_moves_whole(): void
    {
        // The fresh-board shape (the #44-era contract the rig runs under):
        // no standing rows at all, the doomed department's whole catalog
        // moves - the same ids survive at dept_scope=0.
        $this->pdo->exec("INSERT INTO users(id,username,password_hash,display_name,role) VALUES
            (1,'admin','\$2y\$10\$dummyhashaaaaaaaaaaaaaaaaaaaaaaaaaaa','Administrator','admin')");
        $this->pdo->exec("INSERT INTO departments(id,name,description,created_by,created_at,updated_at) VALUES
            (90,'Doomed','goes away',1,0,0)");
        $this->pdo->exec("INSERT INTO ticket_types(id,department_id,dept_scope,name) VALUES
            (110,90,90,'Bug'),
            (111,90,90,'Feature'),
            (115,90,90,'Priority lane')");
        $this->pdo->exec("INSERT INTO workflows(id,name,department_id) VALUES (90,'Doomed Flow',90)");
        $this->pdo->exec("INSERT INTO tasks(id,title,description,status_id,created_by,ticket_type,workflow_id) VALUES
            (190,'Typed rider','x',1,1,'tt110',90)");

        tb_delete_department($this->pdo, 90);

        $moved = $this->pdo->query('SELECT id, department_id, dept_scope FROM ticket_types ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame(3, count($moved), 'Every catalog row survived.');
        foreach ($moved as $row) {
            $this->assertNull($row['department_id'], 'Row ' . $row['id'] . ' left the department.');
            $this->assertSame(0, (int)$row['dept_scope'], 'Row ' . $row['id'] . ' serves the department-less group.');
        }
        $this->assertSame(
            'tt110',
            $this->pdo->query('SELECT ticket_type FROM tasks WHERE id=190')->fetchColumn(),
            'The token names the same (moved) row - the #44 promise holds.'
        );
        $this->assertSame(
            1,
            (int)$this->pdo->query('SELECT COUNT(*) FROM workflows WHERE id=90 AND department_id IS NULL')->fetchColumn(),
            'The workflow lost only the department link.'
        );
    }
}
