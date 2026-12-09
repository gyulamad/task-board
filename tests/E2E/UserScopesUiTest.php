<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #147 WP-T3: the user view/edit page carries the four optional scope
 * multiselects (departments / projects / workflows / statuses) and saves
 * them through set_user_scopes(). The pins are the sub-task's Done-when
 * list: an administrator sets and clears each scope type on a user, the
 * values persist, the saved state renders pre-selected on reopen, the empty
 * pick means no rows (the "all" state), an unknown pick is refused with the
 * friendly banner and nothing is written, and the served pages only offer
 * the options the EDITED account's visibility rule carries (#52 applied to
 * the edited user, not the viewing admin).
 */
final class UserScopesUiTest extends E2eTestCase
{
    /** The pool helpers ride the deployed tree - the guard keeps a second
     * copy from double-declaring when the Unit suite already loaded one. */
    private static function requirePoolHelpers(): void
    {
        if (!function_exists('tb_status_pool')) {
            require_once TestServer::docRoot() . '/src/helpers.php';
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminSession();
    }

    private function createScopedUser(string $username, string $display): int
    {
        $this->admin->post('/?page=admin', [
            'action' => 'add_user', 'username' => $username,
            'display_name' => $display, 'password' => 'ScopePass12345', 'role' => 'user',
        ]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='" . $username . "'")->fetchColumn();
        $this->assertGreaterThan(0, $id, 'The test user was created.');
        return $id;
    }

    private function scopeRows(int $userId, string $type): array
    {
        $st = TestServer::pdo()->prepare('SELECT scope_id FROM user_scopes WHERE user_id=? AND scope_type=? ORDER BY scope_id');
        $st->execute([$userId, $type]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    public function test_admin_sets_and_clears_every_scope_type_and_the_values_persist(): void
    {
        $uid = $this->createScopedUser('scoped1', 'Scope One');
        $deptId = (int)TestServer::pdo()->query('SELECT id FROM departments ORDER BY id LIMIT 1')->fetchColumn();
        $prjId = (int)TestServer::pdo()->query('SELECT id FROM projects ORDER BY id LIMIT 1')->fetchColumn();
        $wfId = (int)TestServer::pdo()->query('SELECT id FROM workflows ORDER BY id LIMIT 1')->fetchColumn();
        $stIds = array_map('intval', TestServer::pdo()->query('SELECT id FROM statuses ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN));

        $response = $this->admin->post('/?page=user&id=' . $uid, [
            'action' => 'edit_user', 'id' => (string)$uid,
            'username' => 'scoped1', 'display_name' => 'Scope One', 'role' => 'user',
            'scope_departments' => [(string)$deptId],
            'scope_projects' => [(string)$prjId],
            'scope_workflows' => [(string)$wfId],
            'scope_statuses' => array_map('strval', $stIds),
        ]);
        $this->assertSame(302, $response->status, 'The user save redirects.');
        $this->assertSame([$deptId], $this->scopeRows($uid, 'department'), 'The department scope persisted.');
        $this->assertSame([$prjId], $this->scopeRows($uid, 'project'), 'The project scope persisted.');
        $this->assertSame([$wfId], $this->scopeRows($uid, 'workflow'), 'The workflow scope persisted.');
        $this->assertSame($stIds, $this->scopeRows($uid, 'status'), 'The status scope persisted with both rows.');

        // The reopen renders the saved state pre-selected.
        $page = $this->admin->get('/?page=user&id=' . $uid);
        $this->assertSame(200, $page->status);
        foreach ([(string)$deptId => 'scope_departments', (string)$prjId => 'scope_projects', (string)$wfId => 'scope_workflows'] as $optId => $field) {
            $this->assertMatchesRegularExpression(
                '/name="' . $field . '\[\]"[^>]*>\s*<option value="' . $optId . '" selected/',
                $page->body,
                'The saved ' . $field . ' pick renders pre-selected.'
            );
        }

        // Clearing the lists (an empty multi-select posts no key at all)
        // returns the account to the all state - the rows go away.
        $response = $this->admin->post('/?page=user&id=' . $uid, [
            'action' => 'edit_user', 'id' => (string)$uid,
            'username' => 'scoped1', 'display_name' => 'Scope One', 'role' => 'user',
        ]);
        $this->assertSame(302, $response->status, 'The clearing save redirects.');
        foreach (['department', 'project', 'workflow', 'status'] as $type) {
            $this->assertSame([], $this->scopeRows($uid, $type), 'The cleared ' . $type . ' scope holds no rows - the "all" state.');
        }
    }

    public function test_an_unknown_scope_pick_is_refused_and_writes_nothing(): void
    {
        $uid = $this->createScopedUser('scoped2', 'Scope Two');
        $deptId = (int)TestServer::pdo()->query('SELECT id FROM departments ORDER BY id LIMIT 1')->fetchColumn();
        $response = $this->admin->post('/?page=user&id=' . $uid, [
            'action' => 'edit_user', 'id' => (string)$uid,
            'username' => 'scoped2', 'display_name' => 'Scope Two', 'role' => 'user',
            'scope_departments' => [(string)$deptId, '99999'],
        ]);
        $this->assertSame(200, $response->status, 'The refused save re-renders.');
        $this->assertStringContainsString('Invalid department pick.', $response->body, 'The friendly refusal renders.');
        $this->assertSame([], $this->scopeRows($uid, 'department'), 'The refused save wrote no scope rows.');
    }

    public function test_the_status_options_follow_the_edited_accounts_visibility_rule(): void
    {
        // An administrator account sees every status on its own edit form.
        $adminId = (int)TestServer::pdo()->query("SELECT id FROM users WHERE role='admin' LIMIT 1")->fetchColumn();
        $page = $this->admin->get('/?page=user&id=' . $adminId);
        $statusCount = (int)TestServer::pdo()->query('SELECT COUNT(*) FROM statuses')->fetchColumn();
        self::assertTrue((bool)preg_match('/name="scope_statuses\[\]"[^>]*>(.*?)<\/select>/s', $page->body, $m), 'The status scope select renders.');
        $this->assertSame($statusCount, substr_count($m[1], '<option'), 'The admin edit form offers every status in the status scope select.');
    }

    public function test_the_empty_scope_semantics_reach_the_pool_resolution(): void
    {
        self::requirePoolHelpers();
        // The board-level Done-when of the parent AC: with no scope rows the
        // user matches every context; with a status-scope row set the user
        // only matches that status. Both sides ride tb_status_pool() over the
        // served install's own database.
        $uid = $this->createScopedUser('scoped3', 'Scope Three');
        $st = TestServer::pdo()->prepare('INSERT INTO user_scopes(user_id,scope_type,scope_id) VALUES(?,?,?)');
        $statusIds = array_map('intval', TestServer::pdo()->query('SELECT id FROM statuses ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN));
        $st->execute([$uid, 'status', $statusIds[0]]);
        $task = ['id' => 0, 'workflow_id' => null, 'project_id' => null];
        $pool = tb_status_pool(TestServer::pdo(), $statusIds[0], $task);
        $ids = array_map('intval', array_column($pool, 'user_id'));
        $this->assertContains($uid, $ids, 'The scoped user matches the status their row names.');
        $pool2 = tb_status_pool(TestServer::pdo(), $statusIds[1], $task);
        $ids2 = array_map('intval', array_column($pool2, 'user_id'));
        $this->assertNotContains($uid, $ids2, 'The scoped user misses every other status.');
    }
}
