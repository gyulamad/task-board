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
        ]);
        $this->assertSame(302, $response->status, 'Workflow creation should redirect to its edit page.');
        $row = TestServer::pdo()->prepare('SELECT id FROM workflows WHERE name=?');
        $row->execute([$name]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The workflow should have been stored.');
        return (int)$id;
    }

    private function addStatus(AppSession $session, int $workflowId, int $statusId): void
    {
        $session->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'add_workflow_status',
            'id' => (string)$workflowId,
            'status_id' => (string)$statusId,
        ]);
    }

    public function test_the_workflow_list_status_cell_gets_the_connection(): void
    {
        $admin = $this->adminSession();

        // A workflow whose statuses cell reaches the badge branch, and a
        // status that carries instructions: the tooltip only renders when
        // tb_status_badge gets the real connection (the #218 data, the #216
        // cell).
        $wf = $this->createWorkflow($admin, 'Badge context flow');
        $this->addStatus($admin, $wf, 1); // TODO
        $admin->post('/?page=status_edit&id=1', [
            'action' => 'edit_status', 'id' => '1',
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
