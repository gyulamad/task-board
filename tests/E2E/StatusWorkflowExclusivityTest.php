<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use PDOException;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #268: one workflow per status. The department -> workflow -> status
 * hierarchy: each status is assigned to only ONE workflow (workflow2 wanting
 * the same label creates its own status row), and each workflow is filed
 * under only ONE department (the single workflows.department_id column).
 *
 * The suite covers: the attach refusal when a status already serves another
 * workflow (the friendly error names the owner), the attach picker listing
 * only the statuses no workflow owns, the status edit page's parent pick
 * MOVING the status between workflows (the straggler tasks stay untouched,
 * the same contract the workflow edit page's Remove button keeps), the
 * UNIQUE index that backs the rule at the schema level, the self-heal that
 * dedupes a legacy N:M board before the index goes on (keeping the workflow
 * that holds the most tasks, ties by the workflows' natural order), and the
 * single-department pick on the workflow form.
 */
final class StatusWorkflowExclusivityTest extends E2eTestCase
{
    /** Creates a workflow through the real form and returns its id. */
    private function createWorkflow(AppSession $session, string $name): int
    {
        $session->get('/?page=workflow_new');
        $response = $session->post('/?page=workflow_new', [
            'action' => 'save_workflow',
            'id' => '0',
            'name' => $name,
            'description' => 'A kanban definition.',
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
        $row = TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'");
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The fixture department should have been stored.');
        return (int)$id;
    }

    /** Creates a fresh status INSIDE the workflow through the on-the-spot
     * form (#51: a status always belongs to a workflow). Returns the id. */
    private function createStatusIn(AppSession $admin, int $workflowId, string $name): int
    {
        $admin->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'create_workflow_status', 'id' => (string)$workflowId, 'name' => $name,
        ]);
        $row = TestServer::pdo()->prepare('SELECT s.id FROM statuses s JOIN workflow_statuses ws ON ws.status_id=s.id WHERE ws.workflow_id=? AND s.name=? ORDER BY s.id DESC LIMIT 1');
        $row->execute([$workflowId, $name]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The status should have been stored in workflow ' . $workflowId . '.');
        return (int)$id;
    }

    /** Adds one status to a workflow through the edit page's action. */
    private function addStatus(AppSession $session, int $workflowId, int $statusId): void
    {
        $session->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'add_workflow_status',
            'id' => (string)$workflowId,
            'status_id' => (string)$statusId,
        ]);
    }

    /** Creates a global status through the statuses page and returns its id. */
    private function createStatus(AppSession $admin, string $name): int
    {
        $save = $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => $name]);
        $this->assertSame(302, $save->status, 'The status saves.');
        $row = TestServer::pdo()->prepare('SELECT id FROM statuses WHERE name=?');
        $row->execute([$name]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The status should have been stored.');
        return (int)$id;
    }

    /** The workflows a status currently serves, as ids (at most one since #268). */
    private function ownerWorkflows(int $statusId): array
    {
        $rows = TestServer::pdo()->prepare('SELECT workflow_id FROM workflow_statuses WHERE status_id=?');
        $rows->execute([$statusId]);
        return array_map('intval', $rows->fetchAll(PDO::FETCH_COLUMN));
    }

    public function test_a_status_already_in_another_workflow_is_refused_on_attach(): void
    {
        $admin = $this->adminSession();
        $wf1 = $this->createWorkflow($admin, 'Owner flow');
        $wf2 = $this->createWorkflow($admin, 'Rival flow');
        $todo = $this->createStatusIn($admin, $wf1, 'TODO'); // TODO joins the owner flow.

        $refused = $admin->post('/?page=workflow_edit&id=' . $wf2, [
            'action' => 'add_workflow_status', 'id' => (string)$wf2, 'status_id' => (string)$todo,
        ]);
        $this->assertSame(200, $refused->status, 'A cross-workflow attach is refused with the error page.');
        $this->assertTrue($refused->contains('already belongs to workflow'), 'The friendly error names the situation.');
        $this->assertTrue($refused->contains('Owner flow'), 'The friendly error names the owning workflow.');
        $this->assertSame([$wf1], $this->ownerWorkflows($todo), 'The membership is untouched: the status still serves only the owner flow.');

        // The same refusal when the pick arrives crafted (no picker option
        // carried it - the server-side guard is the real wall).
        $this->assertFalse($admin->get('/?page=workflow_edit&id=' . $wf2)->contains('<option value="' . $todo . '">TODO</option>'), 'The picker never offers an owned status.');
    }

    /** #319: the attach picker is GONE from the workflow edit page - the
     * report asked for the "Add a status to the workflow" form to be removed,
     * the create-status form and the status edit page's parent-workflow
     * picker are the ways a status joins a kanban. The old pin walked the
     * picker's option list; the re-cut pin holds the removal itself on every
     * view, and the exclusivity CONTRACT the old test documented (one
     * workflow per status) still runs through the server-side guard the
     * cross-workflow refusal test above drives - the picker was a view aid,
     * the guard is the wall. */
    public function test_the_attach_picker_is_gone_from_the_workflow_edit_page(): void
    {
        $admin = $this->adminSession();
        $wf1 = $this->createWorkflow($admin, 'First flow');
        $this->createStatusIn($admin, $wf1, 'TODO'); // TODO is owned now.

        $second = $this->createWorkflow($admin, 'Second flow');
        $page = $admin->get('/?page=workflow_edit&id=' . $second);
        $this->assertSame(200, $page->status);
        $this->assertFalse($page->contains('Add a status to the workflow'), '#319: the attach form is gone.');
        $this->assertFalse($page->contains('name="status_id" id="wf-status"'), 'The picker select is gone with it.');
        $this->assertFalse($page->contains('<option value="2">IN PROGRESS</option>'), 'No status option list renders at all - no picker, no options.');
        $this->assertTrue($page->contains('wf-new-status-name'), 'The create-status form stays (the admin view).');

        // The owner flow's own page: same removal, create form present.
        $own = $admin->get('/?page=workflow_edit&id=' . $wf1);
        $this->assertSame(200, $own->status);
        $this->assertFalse($own->contains('Add a status to the workflow'), '#319: the removal is view-independent.');
        $this->assertTrue($own->contains('wf-new-status-name'), 'The create-status form stays on the owner\'s page too.');
    }

    public function test_picking_a_different_parent_workflow_moves_the_status(): void
    {
        $admin = $this->adminSession();
        $wf1 = $this->createWorkflow($admin, 'Old flow');
        $wf2 = $this->createWorkflow($admin, 'New flow');
        $inProgress = $this->createStatusIn($admin, $wf1, 'IN PROGRESS'); // serves the old flow.
        // A straggler task holds the status inside the old workflow.
        $admin->get('/?page=new');
        $admin->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => 'Straggler task',
            'description' => 'Created by the test suite', 'status_id' => (string)$inProgress,
            'workflow_id' => (string)$wf1, 'complexity' => '1', 'priority' => '1', 'parent_id' => '', 'assignees' => [],
        ]);
        $taskId = (int)TestServer::pdo()->query('SELECT MAX(id) FROM tasks')->fetchColumn();

        $save = $admin->post('/?page=status_edit&id=' . $inProgress, [
            'action' => 'edit_status', 'id' => (string)$inProgress, 'name' => 'IN PROGRESS',
            'sort_order' => '2', 'parent_workflow_id' => (string)$wf2,
        ]);
        $this->assertSame(302, $save->status, 'The save redirects.');
        $this->assertStringContainsString('page=workflow_edit&id=' . $wf2, (string)$save->header('location'), 'The save lands on the new workflow edit page.');

        $newFlow = $admin->get('/?page=workflow_edit&id=' . $wf2);
        $this->assertTrue($newFlow->contains('Status updated and moved to the workflow.'), 'The move is flashed distinctly from the plain add.');
        $this->assertTrue($newFlow->contains('data-status-id="' . $inProgress . '"'), 'The status renders as a row of the new workflow.');
        $this->assertSame([$wf2], $this->ownerWorkflows($inProgress), 'The status now serves exactly the new workflow.');

        $oldFlow = $admin->get('/?page=workflow_edit&id=' . $wf1);
        $this->assertFalse($oldFlow->contains('data-status-id="' . $inProgress . '"'), 'The old workflow no longer lists the status.');

        // The straggler task is not touched by the move - the same contract
        // the workflow edit page's Remove button keeps.
        $row = TestServer::pdo()->query('SELECT workflow_id, status_id FROM tasks WHERE id=' . $taskId)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame($wf1, (int)$row['workflow_id'], 'The straggler task keeps its workflow.');
        $this->assertSame($inProgress, (int)$row['status_id'], 'The straggler task keeps its status.');

        // The edit page preselects the new owner now.
        $edit = $admin->get('/?page=status_edit&id=' . $inProgress);
        $this->assertTrue($edit->contains('value="' . $wf2 . '" selected'), 'The current owner preselects itself.');
    }

    public function test_the_unique_index_backs_the_rule_at_the_schema_level(): void
    {
        $admin = $this->adminSession();
        $wf1 = $this->createWorkflow($admin, 'Index flow one');
        $wf2 = $this->createWorkflow($admin, 'Index flow two');
        // A fresh probe status written straight into the catalog (the seeded
        // legacy rows already belong to the boot-time General workflow, so a
        // probe row keeps the schema-level replay self-contained).
        TestServer::pdo()->exec("INSERT INTO statuses(name,sort_order,is_done) VALUES('Index probe',99,0)");
        $probe = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Index probe'")->fetchColumn();

        $caught = null;
        try {
            TestServer::pdo()->exec("INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES($wf2,$probe,1)");
            TestServer::pdo()->exec("INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES($wf1,$probe,1)");
        } catch (PDOException $e) {
            $caught = $e;
        }
        $this->assertNotNull($caught, 'A second membership for the same status violates the UNIQUE index.');
        $this->assertSame([$wf2], $this->ownerWorkflows($probe), 'Only the first membership exists.');
    }

    public function test_the_self_heal_dedupes_legacy_memberships_then_creates_the_index(): void
    {
        $admin = $this->adminSession();
        $wf1 = $this->createWorkflow($admin, 'Legacy flow one');
        $wf2 = $this->createWorkflow($admin, 'Legacy flow two');
        // The legacy N:M board: one probe status stands in BOTH workflows,
        // and the second workflow holds the tasks (so it is the one to
        // keep). The probe rows are written straight into the catalog - the
        // seeded legacy rows already belong to the boot-time General
        // workflow (#51). The unique index is dropped to replay the pre-#268
        // state.
        // #248: the index statements are dialect-branched - MySQL names the
        // table in the DROP INDEX statement (a bare DROP INDEX is error 1064
        // near '' on the MySQL CI job) and reads the catalog with SHOW INDEX
        // instead of the SQLite-only PRAGMA index_list. MySQL 8.0 also
        // refuses to drop the only status_id index while the statuses FK
        // needs it (error 1553), so the constraint is dropped for the legacy
        // replay and restored after the heal.
        $pdo = TestServer::pdo();
        $pdo->exec("INSERT INTO statuses(name,sort_order,is_done) VALUES('Legacy probe one',98,0)");
        $probeOne = (int)$pdo->query("SELECT id FROM statuses WHERE name='Legacy probe one'")->fetchColumn();
        $pdo->exec("INSERT INTO statuses(name,sort_order,is_done) VALUES('Legacy probe two',99,0)");
        $probeTwo = (int)$pdo->query("SELECT id FROM statuses WHERE name='Legacy probe two'")->fetchColumn();
        $isMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $fkName = null;
        if ($isMysql) {
            $fkName = $pdo->query("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'workflow_statuses' AND COLUMN_NAME = 'status_id' AND REFERENCED_TABLE_NAME = 'statuses' LIMIT 1")->fetchColumn();
            if ($fkName !== false && $fkName !== null) {
                $pdo->exec("ALTER TABLE workflow_statuses DROP FOREIGN KEY `{$fkName}`");
            } else {
                $fkName = null;
            }
            $pdo->exec('DROP INDEX uq_workflow_statuses_status ON workflow_statuses');
        } else {
            $pdo->exec('DROP INDEX uq_workflow_statuses_status');
        }
        $pdo->exec("INSERT INTO tasks(title,description,status_id,workflow_id) VALUES('Legacy task one','legacy',$probeOne,$wf2)");
        $pdo->exec("INSERT INTO tasks(title,description,status_id,workflow_id) VALUES('Legacy task two','legacy',$probeOne,$wf2)");
        $pdo->exec("INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES($wf1,$probeOne,1)");
        $pdo->exec("INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES($wf2,$probeOne,1)");
        // A tie case: the other probe stands in both workflows with no tasks
        // on either side - the workflows' natural order keeps the first.
        $pdo->exec("INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES($wf2,$probeTwo,1)");
        $pdo->exec("INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES($wf1,$probeTwo,2)");

        \tb_migrate_schema(TestServer::pdo());

        // #248: the statuses FK dropped for the legacy replay comes back -
        // the heal restored the index the constraint needs.
        if ($isMysql && $fkName !== null) {
            $pdo->exec("ALTER TABLE workflow_statuses ADD CONSTRAINT `{$fkName}` FOREIGN KEY (status_id) REFERENCES statuses(id) ON DELETE CASCADE");
        }

        $this->assertSame([$wf2], $this->ownerWorkflows($probeOne), 'The workflow holding the most tasks keeps the status.');
        $this->assertSame([$wf1], $this->ownerWorkflows($probeTwo), 'The tie-break follows the workflows natural order (sort_order, id).');
        $indexRows = $isMysql
            ? $pdo->query('SHOW INDEX FROM workflow_statuses')->fetchAll(PDO::FETCH_ASSOC)
            : $pdo->query('PRAGMA index_list(workflow_statuses)')->fetchAll(PDO::FETCH_ASSOC);
        $names = array_map(
            fn (array $r): string => (string)($r[$isMysql ? 'Key_name' : 'name'] ?? ''),
            $indexRows
        );
        $this->assertContains('uq_workflow_statuses_status', $names, 'The heal re-creates the UNIQUE index.');
        $caught = null;
        try {
            TestServer::pdo()->exec("INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES($wf2,1,2)");
        } catch (PDOException $e) {
            $caught = $e;
        }
        $this->assertNotNull($caught, 'After the heal the schema enforces one workflow per status again.');
    }

    public function test_the_workflow_form_keeps_a_single_department_pick(): void
    {
        // The department -> workflow side of the hierarchy: a workflow is
        // filed under at most ONE department - the form renders a single
        // select (no multi, no array name).
        $admin = $this->adminSession();
        $page = $admin->get('/?page=workflow_new');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('name="department_id"'), 'The workflow form carries the department pick.');
        $this->assertFalse($page->contains('name="department_id[]"'), 'The department pick is not an array field.');
        $this->assertStringNotContainsString('<select class="form-select" name="department_id" multiple', $page->body, 'The department pick is not a multi-select.');
    }
}
