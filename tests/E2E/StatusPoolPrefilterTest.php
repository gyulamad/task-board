<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #147 WP-T4: the status edit page's pool prefilter + the optional
 * pool multiselect. The pins are the sub-task's Done-when list: the five
 * prefilter selects render (and a ?task= context prefills them from the
 * task's own properties - department from its workflow, the workflow, the
 * project, the status itself), the live preview count is the WP-T2 helper's
 * resolution for the same context, saving with nothing selected keeps the
 * AUTO pool (the "no rows = auto" state is visible, not silent), selecting
 * users saves explicit status_workers rows, and the explicit rows win over
 * the auto pool on the engine path.
 */
final class StatusPoolPrefilterTest extends E2eTestCase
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
        self::requirePoolHelpers();
    }

    private function createUser(string $username, string $display): int
    {
        $this->admin->post('/?page=admin', [
            'action' => 'add_user', 'username' => $username,
            'display_name' => $display, 'password' => 'PoolPass12345', 'role' => 'user',
        ]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='" . $username . "'")->fetchColumn();
        $this->assertGreaterThan(0, $id, 'The test user was created.');
        return $id;
    }

    private function statusEditUrl(int $statusId, ?int $taskId = null): string
    {
        return '/?page=status_edit&id=' . $statusId . ($taskId ? '&task=' . $taskId : '');
    }

    /** The bootstrap start status (TODO) - the default create target. */
    private function startStatusId(): int
    {
        return (int)TestServer::pdo()->query('SELECT id FROM statuses WHERE is_default_start=1')->fetchColumn();
    }

    /** The bootstrap IN PROGRESS status (is_done=0, not the create default). */
    private function progressStatusId(): int
    {
        return (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='IN PROGRESS'")->fetchColumn();
    }

    public function test_the_page_renders_the_prefilter_selects_and_the_resolved_preview(): void
    {
        $statusId = (int)TestServer::pdo()->query('SELECT id FROM statuses ORDER BY id LIMIT 1')->fetchColumn();
        $page = $this->admin->get($this->statusEditUrl($statusId));
        $this->assertSame(200, $page->status);
        foreach (['pool_role', 'pool_department', 'pool_workflow', 'pool_project', 'pool_status'] as $field) {
            $this->assertStringContainsString('name="' . $field . '"', $page->body, 'The ' . $field . ' prefilter select renders.');
        }
        // The bare page resolves the auto pool through the WP-T2 helper and
        // prints the count - here it equals every unblocked account.
        $expected = count(tb_status_pool(TestServer::pdo(), $statusId, null));
        $this->assertMatchesRegularExpression(
            '/Auto pool - no explicit rows stand\. The resolved pool for this context: ' . $expected . '/',
            $page->body,
            'The preview line prints the WP-T2 resolution count.'
        );
    }

    public function test_the_task_context_prefills_the_prefilter_from_the_task(): void
    {
        $w1 = $this->createUser('pooler1', 'Pool One');
        $taskId = $this->admin->createTask('Prefill fodder', ['status_id' => (string)$this->progressStatusId(), 'assignees' => [(string)$w1]]);
        $row = TestServer::pdo()->query('SELECT workflow_id, project_id FROM tasks WHERE id=' . $taskId)->fetch(PDO::FETCH_ASSOC);
        $statusId = (int)TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $taskId)->fetchColumn();
        $page = $this->admin->get($this->statusEditUrl($statusId, $taskId));
        $this->assertSame(200, $page->status);
        $this->assertMatchesRegularExpression(
            '/name="pool_workflow"[^>]*>\s*<option value="0">All<\/option>\s*<option value="' . (int)$row['workflow_id'] . '" selected/',
            $page->body,
            'The workflow prefilter prefills from the task\'s workflow.'
        );
        $this->assertMatchesRegularExpression(
            '/name="pool_project"[^>]*>\s*<option value="0">All<\/option>\s*<option value="' . (int)$row['project_id'] . '" selected/',
            $page->body,
            'The project prefilter prefills from the task\'s project.'
        );
        // The served preview count equals the helper's resolution for the
        // same context - computed independently here over the same database.
        $task = ['id' => $taskId, 'workflow_id' => $row['workflow_id'], 'project_id' => $row['project_id']];
        $expected = count(tb_status_pool(TestServer::pdo(), $statusId, $task));
        $this->assertMatchesRegularExpression(
            '/The resolved pool for this context: ' . $expected . '/',
            $page->body,
            'The live preview count matches the WP-T2 resolution.'
        );
    }

    public function test_empty_save_returns_the_status_to_the_visible_auto_pool(): void
    {
        $statusId = (int)TestServer::pdo()->query('SELECT id FROM statuses ORDER BY id LIMIT 1')->fetchColumn();
        $w1 = $this->createUser('pooler2', 'Pool Two');
        // An explicit pool first...
        $response = $this->admin->post('/?page=status_edit&id=' . $statusId, [
            'action' => 'save_status_workers', 'id' => (string)$statusId, 'workers' => [(string)$w1],
        ]);
        $this->assertSame(302, $response->status);
        $rows = TestServer::pdo()->query('SELECT COUNT(*) FROM status_workers WHERE status_id=' . $statusId)->fetchColumn();
        $this->assertSame(1, (int)$rows, 'The explicit pick saved its row.');
        // ...then the empty save clears it and the auto state is VISIBLE.
        $response = $this->admin->post('/?page=status_edit&id=' . $statusId, [
            'action' => 'save_status_workers', 'id' => (string)$statusId,
        ]);
        $this->assertSame(302, $response->status);
        $rows = TestServer::pdo()->query('SELECT COUNT(*) FROM status_workers WHERE status_id=' . $statusId)->fetchColumn();
        $this->assertSame(0, (int)$rows, 'The empty pick holds no rows.');
        $page = $this->admin->get($this->statusEditUrl($statusId));
        $this->assertStringContainsString('Auto pool - no explicit rows stand.', $page->body, 'The auto state renders, not silently.');
        $this->assertStringContainsString('Auto pool active - saving the empty pick keeps it', $page->body, 'The save-state line names the auto pool.');
    }

    public function test_the_explicit_rows_win_over_the_auto_pool(): void
    {
        $w1 = $this->createUser('pooler3', 'Pool Three');
        $w2 = $this->createUser('pooler4', 'Pool Four');
        $statusId = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='IN PROGRESS'")->fetchColumn();
        $this->admin->post('/?page=status_edit&id=' . $statusId, [
            'action' => 'save_status_workers', 'id' => (string)$statusId, 'workers' => [(string)$w1],
        ]);
        // The resolution carries exactly the explicit row - the auto pool
        // (which would list both users) is overridden.
        $pool = tb_status_pool(TestServer::pdo(), $statusId, ['id' => 0, 'workflow_id' => null, 'project_id' => null]);
        $this->assertSame([$w1], array_map('intval', array_column($pool, 'user_id')), 'The explicit rows are the whole resolution.');
        // The engine honors it on the served path: a task parked in the
        // status picks the explicit worker, never an auto-pool user. The
        // fodder starts assigned (an unassigned create is auto-assigned
        // under the #147 auto pool) and hands back to the engine through
        // the dedicated unassign editor.
        $taskId = $this->admin->createTask('Explicit win', ['status_id' => (string)$statusId, 'assignees' => [(string)$w2]]);
        $this->fillLoad($w2);
        $this->admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_assignees', 'id' => (string)$taskId,
        ]);
        $assignees = array_map('intval', TestServer::pdo()->query('SELECT user_id FROM task_assignees WHERE task_id=' . $taskId)->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame([$w1], $assignees, 'The explicit-pool worker got the task - the auto pool (where admin would win the tie-break) never surfaces.');
    }

    /** One extra active task on the user - the load reaches the default cap (1). */
    private function fillLoad(int $userId): void
    {
        $this->admin->createTask('Load filler for ' . $userId, ['assignees' => [(string)$userId]]);
    }
}
