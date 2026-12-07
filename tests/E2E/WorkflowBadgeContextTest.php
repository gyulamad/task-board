<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #264: the workflow list printed "Warning: Undefined variable $pdo in
 * .../index.php on line 3699" on the host. The #216 "Kanban statuses" cell
 * closure passed $pdo into tb_status_badge() but never captured it in its
 * use-list, so every request that reached the badge branch evaluated an
 * undefined variable: a display_errors host prints the warning inline (the
 * report), while the test server boots with display_errors=0 and only LOGS
 * it - which is why the whole suite stayed green for days while the live
 * page leaked. The fix captures $pdo like the sibling closures do.
 *
 * The two pins below catch the same defect from both sides, without needing
 * display_errors: (1) the log delta of the request contains no "Undefined
 * variable" - the suite's own server log is the host's inline output here;
 * (2) the cell's badges carry the status instructions tooltip, which only
 * renders when tb_status_badge receives a REAL connection - with the bug the
 * null fallback silently dropped it (the behavioural shadow of the warning).
 */
final class WorkflowBadgeContextTest extends E2eTestCase
{
    private function createWorkflow(AppSession $session, string $name): int
    {
        $session->get('/?page=workflow_new');
        $response = $session->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'id' => '0', 'name' => $name,
            'description' => 'Created by the test suite',
            'department_id' => (string)$this->fixtureDepartment($session),
        ]);
        $this->assertSame(302, $response->status, 'Workflow creation should redirect to its edit page.');
        $row = TestServer::pdo()->prepare('SELECT id FROM workflows WHERE name=?');
        $row->execute([$name]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The workflow should have been stored.');
        return (int)$id;
    }

    /** Creates the fixture department once and returns its id (#51: every workflow needs one). */
    private function fixtureDepartment(AppSession $session): int
    {
        $existing = TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'")->fetchColumn();
        if ($existing !== false) return (int)$existing;
        $session->get('/?page=department_new');
        $session->post('/?page=department_new', [
            'action' => 'save_department', 'id' => '0', 'name' => 'Fixture dept', 'description' => 'Fixture department.',
        ]);
        $id = TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'")->fetchColumn();
        $this->assertNotFalse($id, 'The fixture department should have been stored.');
        return (int)$id;
    }

    public function test_the_workflow_list_status_cell_gets_the_connection(): void
    {
        $admin = $this->adminSession();

        // A workflow whose statuses cell reaches the badge branch, and a
        // status that carries instructions: the tooltip only renders when
        // tb_status_badge gets the real connection (the #218 data, the #216
        // cell).
        $wf = $this->createWorkflow($admin, 'Badge context flow');
        // #51: the status is created ON the workflow (the seed rows are the
        // General workflow's and cannot join a second workflow) and carries
        // its instructions through the status edit page.
        $admin->post('/?page=workflow_edit&id=' . $wf, [
            'action' => 'create_workflow_status', 'id' => (string)$wf, 'name' => 'TODO',
        ]);
        $st = TestServer::pdo()->prepare('SELECT s.id FROM statuses s JOIN workflow_statuses ws ON ws.status_id=s.id WHERE ws.workflow_id=? AND s.name=?');
        $st->execute([$wf, 'TODO']);
        $statusId = (int)$st->fetchColumn();
        $st->closeCursor();
        $this->assertGreaterThan(0, $statusId, 'The workflow-owned status exists.');
        $admin->post('/?page=status_edit&id=' . $statusId, [
            'action' => 'edit_status', 'id' => (string)$statusId,
            'name' => 'TODO', 'sort_order' => '1',
            'instructions' => 'Pick it up before you leave.',
        ]);

        // The log delta of this one request is the host's inline output: the
        // request must not add an "Undefined variable" warning.
        $log = TestServer::log();
        clearstatcache(true, $log);
        $before = is_file($log) ? filesize($log) : 0;

        $list = $admin->get('/?page=workflows');
        $this->assertSame(200, $list->status);
        $this->assertTrue($list->contains('Badge context flow'), 'The workflow renders on the list.');

        clearstatcache(true, $log);
        $after = is_file($log) ? filesize($log) : 0;
        $delta = '';
        if ($after > $before) {
            $fh = fopen($log, 'r');
            fseek($fh, (int)$before);
            $delta = (string)fread($fh, (int)($after - $before));
            fclose($fh);
        }
        $this->assertStringNotContainsString('Undefined variable', $delta, 'The workflows list request must not raise an undefined-variable warning (the #264 report).');

        // The behavioural shadow: the connection-backed badge renders the
        // instructions tooltip in the list's statuses cell.
        $this->assertTrue(
            $list->contains('title="Instructions: Pick it up before you leave."'),
            'The cell badge is connection-backed - the status instructions tooltip renders.'
        );
    }
}
