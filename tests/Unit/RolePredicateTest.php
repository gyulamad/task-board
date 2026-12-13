<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #188 (manager user role): the predicate layer at the helper level.
 * can_manage_workspace() is the one funnel the workspace gates read - an
 * administrator and the new manager tier pass, a plain user (and a signed-
 * out visitor) is refused; can_administer() stays is_admin() so the
 * administration surfaces keep their exact audience. The creator helpers
 * gain the manager tier without touching the plain user's own-row reach,
 * and the #186 WIP hidden-set helpers answer empty for a manager (the
 * manager sees every WIP build, like an administrator).
 */
final class RolePredicateTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        unset($GLOBALS['TB_WIP_HIDDEN_WORKFLOW_IDS'], $GLOBALS['TB_WIP_HIDDEN_STATUS_IDS']);
    }

    protected function tearDown(): void
    {
        unset($_SESSION['user']);
        unset($GLOBALS['TB_WIP_HIDDEN_WORKFLOW_IDS'], $GLOBALS['TB_WIP_HIDDEN_STATUS_IDS']);
    }

    private function beRole(?string $role, int $id = 1): void
    {
        if ($role === null) unset($_SESSION['user']);
        else $_SESSION['user'] = ['id' => $id, 'username' => 'u' . $id, 'role' => $role];
    }

    public function test_can_manage_workspace_covers_admin_and_manager_only(): void
    {
        $this->beRole(null);
        $this->assertFalse(can_manage_workspace(), 'a signed-out visitor manages nothing');
        $this->beRole('user');
        $this->assertFalse(can_manage_workspace(), 'a plain user manages nothing');
        $this->beRole('manager');
        $this->assertTrue(can_manage_workspace(), 'the manager tier passes');
        $this->beRole('admin');
        $this->assertTrue(can_manage_workspace(), 'the administrator passes');
    }

    public function test_can_administer_is_exactly_is_admin(): void
    {
        foreach ([null, 'user', 'manager', 'admin'] as $role) {
            $this->beRole($role);
            $this->assertSame(is_admin(), can_administer(), "the funnel matches is_admin for role=" . ($role ?? 'null'));
        }
    }

    public function test_the_creator_helpers_gain_the_manager_tier(): void
    {
        $wf = ['id' => 5, 'created_by' => 9];
        $this->beRole('manager');
        $this->assertTrue(workflow_can_manage($wf), 'a manager manages any workflow');
        $this->assertTrue(department_can_manage(['id' => 5, 'created_by' => 9]), 'a manager manages any department');
        $this->assertTrue(document_can_edit(['id' => 5, 'created_by' => 9]), 'a manager edits any know-how');
        $this->assertFalse(workflow_can_manage(null), 'a missing row manages nothing');

        $this->beRole('user', 9);
        $this->assertTrue(workflow_can_manage($wf), 'the creator keeps their own workflow');
        $this->beRole('user', 8);
        $this->assertFalse(workflow_can_manage($wf), 'a plain user cannot manage somebody else\'s workflow');
    }

    public function test_the_wip_hidden_set_is_empty_for_a_manager(): void
    {
        // The hidden set answers before any query runs, so an untouched
        // in-memory database is enough - the manager leg is the early return.
        $this->beRole('manager');
        $this->assertSame([], tb_wip_hidden_workflow_ids($this->pdo), 'a manager sees every WIP build');
        $this->assertSame([], tb_wip_hidden_status_ids($this->pdo), 'so no WIP status is hidden');

        $this->assertSame('1=1', tb_workflow_visible_sql('w.'), 'the visible-SQL shortcut covers managers too');
        $this->beRole('user', 7);
        $this->assertSame('(w.wip=0 OR w.created_by=7)', tb_workflow_visible_sql('w.'), 'a plain user keeps the own-row + non-WIP rule');
    }
}
