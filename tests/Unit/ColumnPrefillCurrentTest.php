<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #125: the create-form prefill the kanban column's add-ticket link
 * rides. The link (?page=new&workflow=W&status=S) carries the column's
 * workflow and status in the URL; tb_column_prefill_current validates the
 * pair exactly like the #126 session autofill (real + visible + offered on
 * the fresh form, the status owned by the picked workflow) and drops a
 * tampered or mismatched parameter like "no id passed" - but with a visible
 * flash naming it (Admin's #125 note: the dropped prefill must not be
 * swallowed silently). GET only: a failed save's re-render keeps the kept
 * values and re-flashes nothing.
 */
final class ColumnPrefillCurrentTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $dbFile = sys_get_temp_dir() . '/task-board-column-prefill-' . getmypid() . '-' . uniqid() . '.sqlite';
        Schema::createSqlite($dbFile);
        $this->pdo = new PDO('sqlite:' . $dbFile);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // The bootstrap seed (department 1 / Delivery workflow 1 / statuses
        // 1..3) rides schema.sql; a second workflow in the same department
        // with its own status, and a department-less WIP-free one, widen the
        // matrix. row 4 belongs to nobody's department except the admin's
        // full list.
        $this->pdo->exec("INSERT INTO workflows (id, name, dept_scope, description, department_id, sort_order, created_by) VALUES
            (2, 'Ops flow', 1, 'x', 1, 2, 1),
            (3, 'Lonely flow', 0, 'x', NULL, 3, 1)");
        $this->pdo->exec("INSERT INTO statuses (id, name, sort_order, is_done, is_default_start) VALUES (11, 'TRIAGE', 1, 0, 1)");
        $this->pdo->exec('INSERT INTO workflow_statuses (workflow_id, status_id, sort_order) VALUES (2, 11, 1)');
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = [];
        unset($_SESSION['flash'], $_SESSION['flash_class']);
    }

    private function beAdmin(): void
    {
        $_SESSION['user'] = ['id' => 1, 'username' => 'admin', 'role' => 'admin'];
    }

    private function beUser(int $id, array $departments = []): void
    {
        $_SESSION['user'] = ['id' => $id, 'username' => 'user' . $id, 'role' => 'user'];
        foreach ($departments as $d) {
            $this->pdo->prepare('INSERT INTO user_departments (user_id, department_id) VALUES (?, ?)')->execute([$id, $d]);
        }
    }

    protected function tearDown(): void
    {
        unset($_SESSION['user'], $_SESSION['flash'], $_SESSION['flash_class']);
        parent::tearDown();
    }

    private function flash(): string
    {
        return (string)($_SESSION['flash'] ?? '');
    }

    public function test_a_valid_pair_prefills_both(): void
    {
        $this->beAdmin();
        $_GET = ['workflow' => '1', 'status' => '2'];
        $this->assertSame([1, 2], tb_column_prefill_current($this->pdo), 'The column link\'s own pair preselects.');
        $this->assertSame('', $this->flash(), 'A valid pair flashes nothing.');
        $_GET = ['workflow' => '2', 'status' => '11'];
        $this->assertSame([2, 11], tb_column_prefill_current($this->pdo), 'The second workflow\'s own status preselects too.');
        $this->assertSame('', $this->flash());
    }

    public function test_no_parameters_prefill_nothing_and_stay_quiet(): void
    {
        $this->beAdmin();
        $this->assertSame([null, null], tb_column_prefill_current($this->pdo), 'A bare ?page=new opens unchanged.');
        $this->assertSame('', $this->flash());
        $_GET = ['workflow' => '1'];
        $this->assertSame([1, null], tb_column_prefill_current($this->pdo), 'A workflow without a status prefills the workflow only.');
        $this->assertSame('', $this->flash());
    }

    public function test_an_unknown_workflow_drops_with_a_named_flash(): void
    {
        $this->beAdmin();
        $_GET = ['workflow' => '999999'];
        $this->assertSame([null, null], tb_column_prefill_current($this->pdo), 'An unknown workflow prefills nothing.');
        $this->assertStringContainsString('workflow URL parameter was ignored', $this->flash(), 'The flash names the ignored parameter.');
    }

    public function test_a_garbage_or_array_shape_drops_like_an_unknown_id(): void
    {
        $this->beAdmin();
        $_GET = ['workflow' => 'abc'];
        $this->assertSame([null, null], tb_column_prefill_current($this->pdo));
        $this->assertStringContainsString('workflow URL parameter was ignored', $this->flash());
        $_GET = ['workflow' => ['1', '2']];
        $this->assertSame([null, null], tb_column_prefill_current($this->pdo), 'An array shape is a tampered pick, not a pair.');
        $this->assertStringContainsString('workflow URL parameter was ignored', $this->flash());
        $_GET = ['workflow' => '1', 'status' => 'x'];
        $this->assertSame([1, null], tb_column_prefill_current($this->pdo));
        $this->assertStringContainsString('status URL parameter was ignored', $this->flash());
    }

    public function test_a_foreign_status_drops_but_the_workflow_stays(): void
    {
        $this->beAdmin();
        // Status 11 belongs to workflow 2 only - a link pairing it with
        // workflow 1 drops the STATUS alone (Admin: an invalid id behaves
        // like no id passed, per parameter) and flashes its name.
        $_GET = ['workflow' => '1', 'status' => '11'];
        $this->assertSame([1, null], tb_column_prefill_current($this->pdo), 'The valid workflow prefill survives a foreign status.');
        $this->assertStringContainsString('status URL parameter was ignored', $this->flash(), 'The dropped status is named, not swallowed.');
    }

    public function test_a_status_without_a_workflow_is_dropped(): void
    {
        $this->beAdmin();
        $_GET = ['status' => '2'];
        $this->assertSame([null, null], tb_column_prefill_current($this->pdo), 'A status is honored only with its workflow.');
        $this->assertStringContainsString('status URL parameter was ignored', $this->flash());
    }

    public function test_both_drops_share_one_flash(): void
    {
        $this->beAdmin();
        $_GET = ['workflow' => 'abc', 'status' => '11'];
        $this->assertSame([null, null], tb_column_prefill_current($this->pdo));
        $flash = $this->flash();
        $this->assertStringContainsString('workflow and status URL parameters were ignored', $flash, 'One flash names both dropped parameters.');
        $this->assertStringNotContainsString('workflow URL parameter was ignored', $flash);
    }

    public function test_the_prefill_never_widens_a_scoped_form(): void
    {
        // #52 AC4 (the #126 lesson): a non-admin's fresh form offers only
        // their departments' workflows. A column link is honest on the
        // board, but a crafted or reshared URL carrying a workflow the form
        // would not offer must drop - and name itself.
        $this->beUser(7, [1]);
        $_GET = ['workflow' => '3'];
        $this->assertSame([null, null], tb_column_prefill_current($this->pdo), 'The department-less workflow never rides a scoped form.');
        $this->assertStringContainsString('workflow URL parameter was ignored', $this->flash());
        $_GET = ['workflow' => '3', 'status' => '11'];
        $this->assertSame([null, null], tb_column_prefill_current($this->pdo), 'With the workflow dropped, the status drops with it.');
        $this->assertStringContainsString('workflow and status URL parameters were ignored', $this->flash(), 'One flash names both dropped parameters.');
        unset($_SESSION['flash'], $_SESSION['flash_class']);
        $_GET = ['workflow' => '2', 'status' => '11'];
        $this->assertSame([2, 11], tb_column_prefill_current($this->pdo), 'The own-department workflow prefills normally.');
        $this->assertSame('', $this->flash());
    }

    public function test_a_wip_workflow_drops_for_a_non_admin(): void
    {
        $this->beUser(7, [1]);
        $this->pdo->exec("UPDATE workflows SET wip=1 WHERE id=2");
        $_GET = ['workflow' => '2'];
        $this->assertSame([null, null], tb_column_prefill_current($this->pdo), 'An invisible (WIP) workflow drops.');
        $this->assertStringContainsString('workflow URL parameter was ignored', $this->flash());
    }

    public function test_a_post_render_reads_nothing(): void
    {
        $this->beAdmin();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET = ['workflow' => '1', 'status' => '2'];
        $this->assertSame([null, null], tb_column_prefill_current($this->pdo), 'A failed save\'s re-render keeps the kept values.');
        $this->assertSame('', $this->flash(), 'The re-render never re-flashes the prefill.');
    }
}
