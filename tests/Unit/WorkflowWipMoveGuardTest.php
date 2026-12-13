<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #186: the WIP move guard at the helper level, against a real
 * (SQLite) database. The statuses of a wip=1 workflow leave every
 * status-move surface for a non-admin non-manager (AC1), the server refuses
 * the crafted rest (AC3) - and the one AC2 carve-out keeps a task already
 * holding such a status editable: the unchanged workflow+status pair
 * re-saves, so the parked task's form never locks. The administrators and
 * the workflow's creator keep full reach (the #45 visibility rule extended
 * from seeing to moving).
 *
 * The renderer surfaces are pinned end to end by E2E/WorkflowWipMoveGuardTest.
 */
final class WorkflowWipMoveGuardTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        // The request-scoped caches would go stale across the per-test
        // databases - every test starts with a clean slate.
        unset($GLOBALS['TB_WIP_HIDDEN_WORKFLOW_IDS'], $GLOBALS['TB_WIP_HIDDEN_STATUS_IDS'], $GLOBALS['TB_STATUS_CLICK_OPTIONS'], $GLOBALS['TB_STATUS_CROSS_OPTIONS']);
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('
            CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, role TEXT);
            CREATE TABLE departments (id INTEGER PRIMARY KEY, name TEXT);
            CREATE TABLE workflows (id INTEGER PRIMARY KEY, name TEXT, department_id INTEGER, wip INTEGER DEFAULT 0, created_by INTEGER DEFAULT 0, sort_order INTEGER DEFAULT 0);
            CREATE TABLE statuses (id INTEGER PRIMARY KEY, name TEXT, sort_order INTEGER DEFAULT 0);
            CREATE TABLE workflow_statuses (workflow_id INTEGER, status_id INTEGER, sort_order INTEGER DEFAULT 0);
            CREATE TABLE user_departments (user_id INTEGER, department_id INTEGER, PRIMARY KEY (user_id, department_id));
        ');
        $this->pdo->exec("INSERT INTO users (id, username, role) VALUES (1, 'admin', 'admin'), (2, 'bob', 'user'), (3, 'carol', 'user')");
        $this->pdo->exec("INSERT INTO departments (id, name) VALUES (1, 'Dev')");
        // Workflow 12 is WIP and bob (2) created it; carol (3) manages nothing.
        $this->pdo->exec("INSERT INTO workflows (id, name, department_id, wip, created_by, sort_order) VALUES (11, 'Delivery', 1, 0, 1, 1), (12, 'Secret build', 1, 1, 2, 2)");
        $this->pdo->exec("INSERT INTO statuses (id, name, sort_order) VALUES (101, 'TO DO', 1), (102, 'TESTING', 2), (201, 'DRAFT', 1), (202, 'SECRET', 2)");
        $this->pdo->exec("INSERT INTO workflow_statuses (workflow_id, status_id, sort_order) VALUES (11, 101, 1), (11, 102, 2), (12, 201, 1), (12, 202, 2)");
    }

    private function beAdmin(): void
    {
        $_SESSION['user'] = ['id' => 1, 'username' => 'admin', 'role' => 'admin'];
    }

    private function beUser(int $id): void
    {
        $_SESSION['user'] = ['id' => $id, 'username' => $id === 2 ? 'bob' : 'carol', 'role' => 'user'];
    }

    protected function tearDown(): void
    {
        unset($_SESSION['user']);
        parent::tearDown();
    }

    // ---- the hidden sets ----

    public function test_the_administrator_gets_empty_hidden_sets(): void
    {
        $this->beAdmin();
        $this->assertSame([], tb_wip_hidden_workflow_ids($this->pdo));
        $this->assertSame([], tb_wip_hidden_status_ids($this->pdo));
    }

    public function test_a_non_manager_gets_the_wip_workflow_and_its_statuses(): void
    {
        $this->beUser(3); // carol: neither an administrator nor the WIP workflow's creator
        $this->assertSame([12], tb_wip_hidden_workflow_ids($this->pdo));
        $this->assertSame([201, 202], tb_wip_hidden_status_ids($this->pdo), 'every status the WIP workflow owns is hidden');
    }

    public function test_the_wip_workflow_s_creator_keeps_full_reach(): void
    {
        $this->beUser(2); // bob created workflow 12
        $this->assertSame([], tb_wip_hidden_workflow_ids($this->pdo), 'the creator\'s own build stays reachable');
        $this->assertSame([], tb_wip_hidden_status_ids($this->pdo));
    }

    // ---- tb_status_move_allowed (AC3 + the AC2 carve-out) ----

    public function test_the_unchanged_pair_of_a_parked_task_stays_allowed(): void
    {
        $this->beUser(3);
        $this->assertTrue(
            tb_status_move_allowed($this->pdo, 201, ['workflow_id' => 12, 'status_id' => 201]),
            'AC2: the task\'s own unchanged workflow+status pair re-saves'
        );
    }

    public function test_a_changed_move_into_a_wip_status_is_refused(): void
    {
        $this->beUser(3);
        // the same WIP workflow, the OTHER status: still a real move
        $this->assertFalse(tb_status_move_allowed($this->pdo, 202, ['workflow_id' => 12, 'status_id' => 201]));
        // a task of the visible workflow reaching into the WIP workflow
        $this->assertFalse(tb_status_move_allowed($this->pdo, 201, ['workflow_id' => 11, 'status_id' => 101]));
        // an unscoped task (no workflow) has no pair to carve out
        $this->assertFalse(tb_status_move_allowed($this->pdo, 201, ['workflow_id' => 0, 'status_id' => 0]));
    }

    public function test_a_non_wip_status_stays_freely_reachable(): void
    {
        $this->beUser(3);
        $this->assertTrue(tb_status_move_allowed($this->pdo, 101, ['workflow_id' => 11, 'status_id' => 101]));
        $this->assertTrue(tb_status_move_allowed($this->pdo, 102, ['workflow_id' => 11, 'status_id' => 201]), 'AC4: the cross-workflow move into a non-WIP status is not the #186 guard\'s business');
    }

    public function test_the_administrator_and_the_creator_move_freely(): void
    {
        $this->beAdmin();
        $this->assertTrue(tb_status_move_allowed($this->pdo, 202, ['workflow_id' => 11, 'status_id' => 101]), 'the administrator keeps full reach');
        $this->beUser(2);
        $this->assertTrue(tb_status_move_allowed($this->pdo, 202, ['workflow_id' => 11, 'status_id' => 101]), 'the WIP workflow\'s creator keeps full reach');
    }

    // ---- tb_wip_filter_status_options (AC1) ----

    public function test_the_filter_drops_the_wip_statuses_and_keeps_the_own_pick(): void
    {
        $this->beUser(3);
        $rows = [['id' => 101, 'name' => 'TO DO'], ['id' => 102, 'name' => 'TESTING'], ['id' => 201, 'name' => 'DRAFT'], ['id' => 202, 'name' => 'SECRET']];
        $this->assertSame([['id' => 101, 'name' => 'TO DO'], ['id' => 102, 'name' => 'TESTING']], tb_wip_filter_status_options($this->pdo, $rows), 'AC1: the WIP statuses leave the list');
        $kept = tb_wip_filter_status_options($this->pdo, $rows, 202);
        $this->assertSame([101, 102, 202], array_map(fn(array $r): int => (int)$r['id'], $kept), 'the task\'s own current status stays offered (AC2), the visible ones stay too');
    }

    public function test_the_filter_is_a_no_op_for_full_reach_users(): void
    {
        $rows = [['id' => 101, 'name' => 'TO DO'], ['id' => 201, 'name' => 'DRAFT']];
        $this->beAdmin();
        $this->assertSame($rows, tb_wip_filter_status_options($this->pdo, $rows));
        $this->beUser(2); // the WIP workflow's creator
        $this->assertSame($rows, tb_wip_filter_status_options($this->pdo, $rows));
    }

    // ---- task_form_statuses (AC1 + the AC2 carve-out on the edit form) ----

    public function test_the_edit_form_offers_the_own_wip_status_and_no_other(): void
    {
        $this->beUser(3);
        $rows = task_form_statuses($this->pdo, 201);
        $this->assertSame([201], array_map(fn(array $r): int => (int)$r['id'], $rows), 'the parked task\'s form carries exactly its own status');
        $this->assertSame([], array_map(fn(array $r): int => (int)$r['id'], task_form_statuses($this->pdo, 0)), 'a fresh form offers no WIP status');
        $this->beAdmin();
        $this->assertSame([101, 201, 102, 202], array_map(fn(array $r): int => (int)$r['id'], task_form_statuses($this->pdo, 0)), 'the administrator\'s form stays full (sort_order, id order)');
    }

    // ---- tb_status_click_select (AC1 + the AC2 carve-out on the badge picker) ----

    public function test_the_badge_picker_of_a_parked_wip_task_offers_only_the_own_status(): void
    {
        $this->beUser(3);
        $html = tb_status_click_select($this->pdo, ['id' => 7, 'workflow_id' => 12, 'status_id' => 201], '<span class="badge">DRAFT</span>');
        $this->assertSame(1, preg_match('/data-tb-status-options.*<\/select>/s', $html, $m), 'the editor markup renders');
        $this->assertTrue(str_contains($m[0], '<option value="201" selected'), 'the own status stays offered and selected (AC2)');
        $this->assertFalse(str_contains($m[0], 'value="202"'), 'the other WIP status leaves the picker (AC1)');
        $this->assertFalse(str_contains($m[0], 'value="101"'), 'a foreign non-WIP status stays off the scoped picker (#295/#306 narrowing, not the #186 filter)');
    }

    public function test_the_badge_picker_filters_the_wip_statuses_on_a_classic_task(): void
    {
        $this->beUser(3);
        // a classic task (no workflow) offers every status - the WIP ones drop out
        $html = tb_status_click_select($this->pdo, ['id' => 8, 'workflow_id' => 0, 'status_id' => 101], '<span class="badge">TO DO</span>');
        $this->assertSame(1, preg_match('/data-tb-status-options.*<\/select>/s', $html, $m));
        $this->assertTrue(str_contains($m[0], 'value="101"'));
        $this->assertFalse(str_contains($m[0], 'value="201"'), 'the WIP statuses leave the classic picker (AC1)');
        $this->assertFalse(str_contains($m[0], 'value="202"'));
    }

    public function test_the_administrator_s_badge_picker_stays_full(): void
    {
        $this->beAdmin();
        // the admin of a workflow-scoped task rides the #78 cross list - full reach, WIP rows included
        $html = tb_status_click_select($this->pdo, ['id' => 9, 'workflow_id' => 11, 'status_id' => 101], '<span class="badge">TO DO</span>');
        $this->assertSame(1, preg_match('/data-tb-status-options.*<\/select>/s', $html, $m));
        $this->assertTrue(str_contains($m[0], 'value="202"'), 'full reach keeps the WIP status offered');
    }
}
