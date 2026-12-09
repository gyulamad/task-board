<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #152 - the department delete dies on an opaque SQLSTATE UNIQUE
 * violation when the seeded type copies move to the department-less group.
 * The live-board shape: the bootstrap department is long gone and its five
 * standing names (Bug/Feature/Spike/Release/Verified) sit at dept_scope=0,
 * so deleting any fresh department - every one of them is seeded with the
 * same five names (#44) - ran the naive re-scope UPDATE into the
 * UNIQUE(dept_scope, name) wall and the whole action answered the raw
 * SQLSTATE page with nothing deleted.
 *
 * The fix (tb_delete_department): a copy whose name is already served by a
 * department-less row merges onto that standing row - the tasks holding its
 * token retarget, the copy drops, no duplicate (0, name) row is created - a
 * copy with no standing twin keeps its row and moves, all in one
 * transaction. These pins walk the real forms: the standing group is built
 * the way the live board got it (a first department is created and
 * deleted, its catalog moves to the department-less group), then a second
 * department with the same seeded names is deleted through the real
 * delete form - the reported flow - and everything the ACs promise must
 * hold: the delete succeeds with the friendly flash (no SQLSTATE anywhere),
 * the names stay served by exactly one row each, the tokens stay valid and
 * saveable, the workflow keeps its statuses and carries the documented
 * data-dept="0" marker on the served option.
 */
final class DepartmentDeleteTypeMergeTest extends E2eTestCase
{
    /** Creates a department through the real form and returns its id. */
    private function createDepartment(AppSession $admin, string $name): int
    {
        $admin->get('/?page=department_new');
        $response = $admin->post('/?page=department_new', [
            'action' => 'save_department', 'id' => '0', 'name' => $name,
            'description' => 'Created by the test suite',
        ]);
        $this->assertSame(302, $response->status, 'Department creation should redirect.');
        $row = TestServer::pdo()->prepare('SELECT id FROM departments WHERE name=?');
        $row->execute([$name]);
        $id = (int)$row->fetchColumn();
        $row->closeCursor();
        return $id;
    }

    /** Deletes a department through the real list form. */
    private function deleteDepartment(AppSession $admin, int $departmentId): void
    {
        $response = $admin->post('/?page=departments', [
            'action' => 'delete_department', 'id' => (string)$departmentId,
        ]);
        $this->assertSame(302, $response->status, 'The delete must succeed through the friendly path - a 200 would be the error page, a 500 the opaque SQLSTATE.');
    }

    /** Builds the live-board standing group the honest way: a first
     * department is created (the #44 seed gives it the five standing names)
     * and deleted - the naive move runs clean here because the group is
     * empty, and its catalog lands at dept_scope=0, exactly the rows the
     * live board's deleted bootstrap department left behind. */
    private function buildStandingGroup(AppSession $admin): void
    {
        $alpha = $this->createDepartment($admin, 'Alpha Dept');
        $this->deleteDepartment($admin, $alpha);
        $names = TestServer::pdo()->query("SELECT name FROM ticket_types WHERE dept_scope=0 AND name IN ('Bug','Feature','Spike','Release','Verified')")->fetchAll(PDO::FETCH_COLUMN);
        sort($names);
        $this->assertSame(['Bug', 'Feature', 'Release', 'Spike', 'Verified'], array_values($names), 'The standing group serves the five names.');
    }

    /** Creates a workflow filed under a department with its OWN dedicated
     * status; returns [workflowId, statusId] (the #187 guard: a status
     * stands in exactly one workflow). */
    private function createWorkflow(AppSession $admin, string $name, string $statusName, int $departmentId): array
    {
        $admin->get('/?page=workflow_new');
        $response = $admin->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'id' => '0', 'name' => $name,
            'description' => 'Created by the test suite',
            'department_id' => (string)$departmentId,
        ]);
        $this->assertSame(302, $response->status, 'Workflow creation should redirect.');
        $row = TestServer::pdo()->prepare('SELECT id FROM workflows WHERE name=?');
        $row->execute([$name]);
        $id = (int)$row->fetchColumn();
        $row->closeCursor();
        $admin->post('/?page=workflow_edit&id=' . $id, [
            'action' => 'create_workflow_status', 'id' => (string)$id, 'name' => $statusName,
        ]);
        $st = TestServer::pdo()->prepare('SELECT s.id FROM statuses s JOIN workflow_statuses ws ON ws.status_id=s.id WHERE ws.workflow_id=? AND s.name=?');
        $st->execute([$id, $statusName]);
        $statusId = (int)$st->fetchColumn();
        $st->closeCursor();
        $this->assertTrue($statusId > 0, 'The workflow-owned status exists.');
        return [$id, $statusId];
    }

    /** Creates a task through the real form; returns the new id. */
    private function createTask(AppSession $admin, string $title, int $workflowId, int $statusId, string $ticketType = ''): int
    {
        $admin->get('/?page=new');
        $response = $admin->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => $title,
            'description' => 'Created by the test suite', 'status_id' => (string)$statusId,
            'workflow_id' => (string)$workflowId, 'parent_id' => '',
            'ticket_type' => $ticketType, 'assignees' => [],
        ]);
        $this->assertSame(302, $response->status, 'The task saves. Body: ' . substr($response->body, 0, 400));
        preg_match('/page=task&id=(\d+)/', (string)$response->header('location'), $m);
        return (int)$m[1];
    }

    /** Saves an existing task through the real edit form. */
    private function saveTask(AppSession $admin, int $taskId, string $title, int $workflowId, int $statusId, string $ticketType): void
    {
        $admin->get('/?page=edit&id=' . $taskId);
        $admin->post('/?page=edit&id=' . $taskId, [
            'action' => 'save_task', 'id' => (string)$taskId, 'title' => $title,
            'description' => 'Created by the test suite', 'status_id' => (string)$statusId,
            'workflow_id' => (string)$workflowId, 'parent_id' => '',
            'ticket_type' => $ticketType, 'assignees' => [],
        ]);
    }

    /** The stored ticket type of one task, straight from the database. */
    private function storedType(int $taskId): ?string
    {
        $s = TestServer::pdo()->prepare('SELECT ticket_type FROM tasks WHERE id=?');
        $s->execute([$taskId]);
        $type = $s->fetchColumn();
        $s->closeCursor();
        return $type !== false && $type !== null ? (string)$type : null;
    }

    /** The ids of a department's own catalog rows. */
    private function departmentTypeIds(int $departmentId): array
    {
        $rows = TestServer::pdo()->query('SELECT id FROM ticket_types WHERE department_id=' . $departmentId)->fetchAll(PDO::FETCH_COLUMN);
        return array_map('strval', $rows);
    }

    /** #152 AC1+AC2+AC3+AC5: deleting a department that owns the five seeded
     * names succeeds, the copies merge onto the standing rows (no duplicate
     * (0, name) rows), the task riding a doomed token keeps a valid type, the
     * workflow loses only the link and keeps its status. The workflow-link
     * and status reads happen STRAIGHT after the delete POST: this rig sets
     * schema_check_every_request, so the very next HTTP request re-runs the
     * #51 heal - and that heal re-files a department-less workflow under the
     * OLDEST department (its documented migration rule), which makes the
     * department-less state transient on the rig. The live board runs the
     * heal once per deploy, so the link stays cleared until then; the
     * department-less serving itself (the data-dept="0" marker, the scope-0
     * save-ability) is pinned at the builder/resolver level by
     * DepartmentDeleteMergeTest, where no per-request heal runs. */
    public function test_deleting_a_second_department_merges_its_seeded_copies_into_the_standing_group(): void
    {
        $admin = $this->adminSession();
        $this->buildStandingGroup($admin);

        // The doomed department: the same five seeded names, its own
        // workflow, and a task riding its 'Bug' token.
        $beta = $this->createDepartment($admin, 'Beta Dept');
        [$wf, $status] = $this->createWorkflow($admin, 'Beta Flow', 'BETA ST', $beta);
        $betaTypeIds = $this->departmentTypeIds($beta);
        $this->assertCount(5, $betaTypeIds, 'The seed gave the department the five standing names.');
        $standingBug = (int)TestServer::pdo()->query("SELECT id FROM ticket_types WHERE dept_scope=0 AND name='Bug'")->fetchColumn();
        $copyBug = (int)TestServer::pdo()->query("SELECT id FROM ticket_types WHERE department_id=$beta AND name='Bug'")->fetchColumn();
        $taskId = $this->createTask($admin, 'Merge rider', $wf, $status, 'tt' . $copyBug);
        $this->assertSame('tt' . $copyBug, $this->storedType($taskId), 'The task starts on the department copy.');

        // The reported flow, through the real delete form.
        $this->deleteDepartment($admin, $beta);

        // AC3: read STRAIGHT after the delete POST - before ANY further HTTP
        // request, because this rig sets schema_check_every_request and the
        // very next request re-runs the #51 heal, which re-files a
        // department-less workflow under the OLDEST department (its
        // documented migration rule - see the method docblock). The delete
        // itself cleared the link; the live board keeps it cleared until the
        // next deploy's heal pass.
        $row = TestServer::pdo()->query('SELECT department_id FROM workflows WHERE id=' . $wf)->fetch();
        $this->assertNull($row['department_id'], 'The workflow lost only the department link.');
        $st = TestServer::pdo()->prepare('SELECT COUNT(*) FROM statuses s JOIN workflow_statuses ws ON ws.status_id=s.id WHERE ws.workflow_id=?');
        $st->execute([$wf]);
        $this->assertSame(1, (int)$st->fetchColumn(), 'The workflow keeps its status.');
        $st->closeCursor();

        // The friendly flash renders - no opaque SQLSTATE anywhere.
        $list = $admin->get('/?page=departments');
        $this->assertTrue($list->contains('Department deleted.'), 'The friendly flash renders - no opaque SQLSTATE anywhere.');

        // AC1: the department row is gone.
        $row = TestServer::pdo()->query('SELECT id FROM departments WHERE id=' . $beta)->fetch();
        $this->assertFalse($row, 'The department row is gone.');

        // AC2: the five names are served by exactly one row each - the
        // standing ones; the superseded copies are dropped.
        foreach (['Bug', 'Feature', 'Spike', 'Release', 'Verified'] as $name) {
            $s = TestServer::pdo()->prepare('SELECT COUNT(*) FROM ticket_types WHERE dept_scope=0 AND name=?');
            $s->execute([$name]);
            $this->assertSame(1, (int)$s->fetchColumn(), 'Exactly one (0, ' . $name . ') row - no duplicate.');
            $s->closeCursor();
        }
        $standingIds = TestServer::pdo()->query("SELECT id FROM ticket_types WHERE dept_scope=0 AND name IN ('Bug','Feature','Spike','Release','Verified')")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($betaTypeIds as $copyId) {
            $this->assertNotContains($copyId, $standingIds, 'Copy ' . $copyId . ' is gone - merged, not duplicated.');
        }
        $this->assertSame([], $this->departmentTypeIds($beta), 'No row still points at the deleted department.');

        // AC2: the task riding the doomed token keeps a valid type - the
        // standing Bug now serves it (the retarget the merge ran).
        $this->assertSame('tt' . $standingBug, $this->storedType($taskId), 'The token retargeted onto the standing row.');

        // The board still lists the workflow - it survives the delete (the
        // next request's #51 heal re-files it under the oldest department,
        // the documented migration rule; the workflow itself is never lost).
        $workflows = $admin->get('/?page=workflows');
        $this->assertTrue($workflows->contains('Beta Flow'), 'The workflow itself survives the department delete.');
    }

    /** #152 AC2 (the move branch) + AC1: a copy with no same-name standing
     * row keeps its own row and moves - the #44 rule rides unchanged next to
     * the merge. The custom token stays valid for the department-less
     * workflow (pinned at the resolver level by the unit test). */
    public function test_a_custom_type_moves_to_the_department_less_group_with_its_row_intact(): void
    {
        $admin = $this->adminSession();
        $this->buildStandingGroup($admin);

        $gamma = $this->createDepartment($admin, 'Gamma Dept');
        [$wf, $status] = $this->createWorkflow($admin, 'Gamma Flow', 'GAMMA ST', $gamma);
        // The custom row through the real catalog form.
        $admin->get('/?page=ticket_types');
        $added = $admin->post('/?page=ticket_types', [
            'action' => 'add_ticket_type', 'name' => 'Priority lane', 'department_id' => (string)$gamma,
        ]);
        $this->assertSame(302, $added->status, 'The custom type saves.');
        $customId = (int)TestServer::pdo()->query("SELECT id FROM ticket_types WHERE name='Priority lane' AND department_id=$gamma")->fetchColumn();
        $this->assertTrue($customId > 0, 'The custom row exists in the department catalog.');
        $taskId = $this->createTask($admin, 'Custom rider', $wf, $status, 'tt' . $customId);

        $this->deleteDepartment($admin, $gamma);

        // AC3: read STRAIGHT after the delete POST, before the next HTTP
        // request re-runs the rig's per-request #51 heal (see test 1's
        // docblock).
        $row = TestServer::pdo()->query('SELECT department_id FROM workflows WHERE id=' . $wf)->fetch();
        $this->assertNull($row['department_id'], 'The workflow lost only the department link.');

        $list = $admin->get('/?page=departments');
        $this->assertTrue($list->contains('Department deleted.'), 'The friendly flash renders.');

        // The custom row: same id, department-less.
        $row = TestServer::pdo()->query('SELECT department_id, dept_scope, name FROM ticket_types WHERE id=' . $customId)->fetch();
        $this->assertNotFalse($row, 'The custom row survived the delete.');
        $this->assertNull($row['department_id'], 'The custom row left the department.');
        $this->assertSame(0, (int)$row['dept_scope'], 'The custom row serves the department-less group.');
        $this->assertSame('Priority lane', $row['name'], 'The custom row kept its name.');
        // The task riding it keeps its token - the row it names still exists
        // (the same id, now serving the department-less group).
        $this->assertSame('tt' . $customId, $this->storedType($taskId), 'The custom token is untouched.');

        // The five seeded names merged (no duplicates, no orphans) while the
        // custom row moved - both branches in one delete.
        foreach (['Bug', 'Feature', 'Spike', 'Release', 'Verified'] as $name) {
            $s = TestServer::pdo()->prepare('SELECT COUNT(*) FROM ticket_types WHERE dept_scope=0 AND name=?');
            $s->execute([$name]);
            $this->assertSame(1, (int)$s->fetchColumn(), 'The seeded ' . $name . ' merged onto the standing row.');
            $s->closeCursor();
        }
        $this->assertSame([], $this->departmentTypeIds($gamma), 'No row still points at the deleted department.');
    }
}
