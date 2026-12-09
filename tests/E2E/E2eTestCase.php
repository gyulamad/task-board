<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Base class for end-to-end tests: every test gets a freshly created
 * database (schema only, no users) and a fresh anonymous session.
 */
abstract class E2eTestCase extends \PHPUnit\Framework\TestCase
{
    protected function setUp(): void
    {
        TestServer::ensureRunning();
        TestServer::resetDatabase();
        $this->session = new AppSession();
        $this->admin = null;
    }

    protected function tearDown(): void
    {
        unset($this->session, $this->admin);
        parent::tearDown();
    }

    /** The boot bootstrap's first picker row (Delivery on this schema), so
     * it is the board the bare ?page=kanban landing opens (#50). Board
     * fixtures scope to it through the real create form. */
    protected function generalWfId(): int
    {
        return (int)TestServer::pdo()->query('SELECT id FROM workflows ORDER BY id LIMIT 1')->fetchColumn();
    }

    /** Creates the first admin through the real install flow and logs in as them. */
    protected function adminSession(): AppSession
    {
        if ($this->admin === null) {
            $installer = new AppSession();
            $response = $installer->installAdmin('admin', 'AdminPass1234', 'Administrator');
            $this->assertSame(302, $response->status);
            $this->admin = new AppSession('admin', 'AdminPass1234');
            // Reuse the installer session as the admin session is fine too, but a
            // fresh login also covers the login flow on every test that needs admin.
        }
        return $this->admin;
    }

    /** #147 WP-T2 fixture helper: inserts the task row directly, so no form
     * trigger runs and the task stays unassigned exactly as posted. Since
     * #147 every plain status resolves an AUTO worker pool, and the create
     * form's trigger hands an unassigned create to the engine - the tests
     * whose subject is not the create flow use this to keep a genuinely
     * unassigned fixture without pinning the engine side effect. */
    protected function sqlTask(string $title, array $overrides = []): int
    {
        $pdo = TestServer::pdo();
        $defaults = $pdo->query(
            "SELECT (SELECT id FROM workflows ORDER BY id LIMIT 1) AS wf,"
            . " (SELECT ws.status_id FROM workflow_statuses ws JOIN workflows w ON w.id = ws.workflow_id ORDER BY w.id, ws.sort_order, ws.status_id LIMIT 1) AS st,"
            . " (SELECT id FROM projects ORDER BY id LIMIT 1) AS pr"
        )->fetch();
        $statusId = (int)($overrides['status_id'] ?? (int)$defaults['st']);
        $workflowId = (int)($overrides['workflow_id'] ?? (int)$defaults['wf']);
        $projectId = (int)($overrides['project_id'] ?? (int)$defaults['pr']);
        $s = $pdo->prepare('INSERT INTO tasks(title,description,status_id,workflow_id,project_id,created_by) VALUES(?,?,?,?,?,1)');
        $s->execute([$title, $overrides['description'] ?? 'SQL fixture task', $statusId, $workflowId, $projectId]);
        return (int)$pdo->lastInsertId();
    }

    /** #147 WP-T2 fixture helper: scopes EVERY account out of one status's
     * auto pool (each user's status scope names a different status), so the
     * resolved pool for $statusId comes back empty - unassign paths leave
     * the roster genuinely empty and unassigned creates wait in the queue
     * instead of auto-assigning the administrator. */
    protected function scopeAllUsersOutOf(int $statusId): void
    {
        $other = (int)TestServer::pdo()->query('SELECT MAX(id) FROM statuses')->fetchColumn();
        $other = $other === $statusId ? $other - 1 : $other;
        $ins = TestServer::pdo()->prepare('INSERT INTO user_scopes(user_id,scope_type,scope_id) VALUES(?,?,?)');
        foreach (TestServer::pdo()->query('SELECT id FROM users')->fetchAll(\PDO::FETCH_COLUMN) as $uid) {
            $ins->execute([(int)$uid, 'status', $other]);
        }
    }

    protected AppSession $session;
    protected ?AppSession $admin = null;
}
