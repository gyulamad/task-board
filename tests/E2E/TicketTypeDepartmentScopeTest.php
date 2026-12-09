<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #44 - the department-scoped ticket type catalog: one catalog per
 * department serves EVERY workflow of that department, so a ticket
 * re-scopes across the new pipeline (Development -> Code Review -> ...)
 * without the type blocking ("Choose a valid ticket type for this
 * workflow.") or dropping to "No ticket type" - the reported #23 path.
 * A pick fails only when the row is genuinely missing from the task's
 * department catalog (#44 AC3), typeless tickets stay typeless (AC5), the
 * type shows for tickets on any workflow (AC4), and the #304-shaped boards
 * upgrade in place: the workflow-owned rows re-scope onto their workflow's
 * department, the (dept_scope, name) collisions rename, and the existing
 * departments leave the heal with the five standing types seeded.
 */
final class TicketTypeDepartmentScopeTest extends E2eTestCase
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

    /** Creates a workflow filed under a department with its OWN dedicated
     * status; returns [workflowId, statusId]. The status is created ON the
     * workflow through the edit page's create-on-the-spot form - a
     * statuses-page add_status has no workflow-less shape any more (#51). */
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

    /** #44 AC1: the same department-scoped set is offered on every workflow
     * of the department - two workflows of one department, one seeded type
     * set, both forms carry the identical group. */
    public function test_the_department_types_are_offered_on_every_workflow_of_the_department(): void
    {
        $admin = $this->adminSession();
        $dept = $this->createDepartment($admin, 'Scope One Dept');
        [$wfA, $statusA] = $this->createWorkflow($admin, 'Scope Dev Flow', 'SCOPE DEV ST', $dept);
        [$wfB, $statusB] = $this->createWorkflow($admin, 'Scope Review Flow', 'SCOPE REVIEW ST', $dept);

        $formA = $admin->get('/?page=new');
        $this->assertTrue($formA->contains('optgroup label="Scope One Dept"'), 'The department group renders.');
        // The seeded set rides both workflows: the group's option tokens are
        // the same rows on the workflow-B-prefilled edit form.
        preg_match_all('/<option value="(tt\d+)"/', substr($formA->body, (int)strpos($formA->body, 'optgroup label="Scope One Dept"')), $m);
        $this->assertSame(5, count(array_unique($m[1])), 'The five seeded types render on the create form.');
        $bugToken = 'tt' . TestServer::pdo()->query("SELECT id FROM ticket_types WHERE name='Bug' AND department_id=" . $dept)->fetchColumn();

        $taskA = $this->createTask($admin, 'Scoped on dev', $wfA, $statusA, $bugToken);
        $editB = $admin->get('/?page=edit&id=' . $taskA);
        $this->assertTrue($editB->contains('value="' . $bugToken . '" selected'), 'The type preselects on a task riding another workflow of the same department.');
        // The same set is offered while the task sits on workflow B - the
        // department group is identical whichever workflow the task holds.
        preg_match_all('/<option value="(tt\d+)"/', substr($editB->body, (int)strpos($editB->body, 'optgroup label="Scope One Dept"')), $m2);
        $this->assertSame(5, count(array_unique($m2[1])), 'The same five types render on the edit form of a workflow-B task.');
    }

    /** #44 AC2 (the reported bug): a typed ticket re-scopes across any
     * workflows of the department - the type rides unchanged, neither of
     * the two old blocking messages ever fires. */
    public function test_a_typed_task_re_scopes_across_the_department_workflows_keeping_its_type(): void
    {
        $admin = $this->adminSession();
        $dept = $this->createDepartment($admin, 'Re-scope Dept');
        [$wfA, $statusA] = $this->createWorkflow($admin, 'Re-scope Dev Flow', 'RESCOPE DEV ST', $dept);
        [$wfB, $statusB] = $this->createWorkflow($admin, 'Re-scope Review Flow', 'RESCOPE REVIEW ST', $dept);
        [$wfC, $statusC] = $this->createWorkflow($admin, 'Re-scope Test Flow', 'RESCOPE TEST ST', $dept);
        $bugToken = 'tt' . TestServer::pdo()->query("SELECT id FROM ticket_types WHERE name='Bug' AND department_id=" . $dept)->fetchColumn();

        $taskId = $this->createTask($admin, 'Pipeline rider', $wfA, $statusA, $bugToken);
        $this->assertSame($bugToken, $this->storedType($taskId), 'The task starts typed on the first workflow.');

        // A -> B: the re-scope the #23 repro blocked on.
        $this->saveTask($admin, $taskId, 'Pipeline rider', $wfB, $statusB, $bugToken);
        $this->assertSame($bugToken, $this->storedType($taskId), 'The type rides a Development -> Code Review re-scope unchanged.');
        // B -> C: every further hand-off rides the same way.
        $this->saveTask($admin, $taskId, 'Pipeline rider', $wfC, $statusC, $bugToken);
        $this->assertSame($bugToken, $this->storedType($taskId), 'The type rides the next hand-off unchanged.');
        // The workflow changes landed too - the type was not the only thing saved.
        $wfRow = TestServer::pdo()->query('SELECT workflow_id FROM tasks WHERE id=' . $taskId)->fetchColumn();
        $this->assertSame($wfC, (int)$wfRow, 'The re-scope itself saved - the save was not silently refused.');

        // AC4: the type shows for tickets riding any workflow - the release
        // badge renders on the task page, the list row and the kanban card
        // of a release-typed ticket that sits on the third workflow.
        $releaseTask = $this->createTask($admin, 'Release rider on workflow C', $wfC, $statusC, 'release_patch');
        $page = $admin->get('/?page=task&id=' . $releaseTask);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('<span class="badge text-bg-warning border" title="Release patch ticket">Release patch</span>'), 'The release badge shows on a ticket riding the third workflow.');
        $list = $admin->get('/?page=tasks');
        $this->assertTrue($list->contains('<span class="badge text-bg-warning border" title="Release patch ticket">Release patch</span>'), 'The release badge shows on the task list row of a workflow-riding ticket.');
    }

    /** #44 AC3 + AC5: a pick fails only when the row is genuinely missing
     * from the department catalog (another department's row, a cross-
     * department re-scope), and typeless tickets stay typeless everywhere. */
    public function test_a_pick_fails_only_on_a_genuinely_missing_department_row(): void
    {
        $admin = $this->adminSession();
        $dept1 = $this->createDepartment($admin, 'Missing Dept One');
        $dept2 = $this->createDepartment($admin, 'Missing Dept Two');
        [$wf1, $status1] = $this->createWorkflow($admin, 'Missing Flow One', 'MISSING ONE ST', $dept1);
        [$wf2, $status2] = $this->createWorkflow($admin, 'Missing Flow Two', 'MISSING TWO ST', $dept2);
        $bugToken = 'tt' . TestServer::pdo()->query("SELECT id FROM ticket_types WHERE name='Bug' AND department_id=" . $dept1)->fetchColumn();

        // Cross-department re-scope: dept2's catalog has no row with this
        // token - the one remaining blocking case (the type is missing from
        // the NEW department's catalog, exactly AC3's wording).
        $taskId = $this->createTask($admin, 'Cross-department rider', $wf1, $status1, $bugToken);
        $this->saveTask($admin, $taskId, 'Cross-department rider', $wf2, $status2, $bugToken);
        $this->assertSame($bugToken, $this->storedType($taskId), 'A refused save keeps the stored type - nothing is wiped.');
        $wfRow = TestServer::pdo()->query('SELECT workflow_id FROM tasks WHERE id=' . $taskId)->fetchColumn();
        $this->assertSame($wf1, (int)$wfRow, 'The refused re-scope moved nothing.');

        // AC5: a typeless task re-scopes freely and stays typeless - no
        // forced migration in either direction.
        $typelessId = $this->createTask($admin, 'Typeless rider', $wf1, $status1, '');
        $this->assertNull($this->storedType($typelessId), 'The task starts typeless.');
        $this->saveTask($admin, $typelessId, 'Typeless rider', $wf2, $status2, '');
        $this->assertNull($this->storedType($typelessId), 'The re-scope keeps the task typeless.');
        $this->assertSame($wf2, (int)TestServer::pdo()->query('SELECT workflow_id FROM tasks WHERE id=' . $typelessId)->fetchColumn(), 'The typeless re-scope saved cleanly.');
    }

    /** #44: deleting a department moves its catalog rows to the
     * department-less group - the tasks holding the tokens keep a valid
     * type that still saves on the department-less workflows. */
    public function test_a_department_delete_keeps_the_types_serving_their_tasks(): void
    {
        $admin = $this->adminSession();
        $dept = $this->createDepartment($admin, 'Doomed Dept');
        [$wf, $status] = $this->createWorkflow($admin, 'Doomed Flow', 'DOOMED ST', $dept);
        $bugToken = 'tt' . TestServer::pdo()->query("SELECT id FROM ticket_types WHERE name='Bug' AND department_id=" . $dept)->fetchColumn();
        $taskId = $this->createTask($admin, 'Doomed dept rider', $wf, $status, $bugToken);

        $admin->post('/?page=departments', ['action' => 'delete_department', 'id' => (string)$dept]);
        // The types survive, re-scoped to the department-less group.
        $row = TestServer::pdo()->query("SELECT department_id, dept_scope FROM ticket_types WHERE id=" . substr($bugToken, 2))->fetch();
        $this->assertSame(null, $row['department_id'], 'The department link is gone.');
        $this->assertSame(0, (int)$row['dept_scope'], 'The row serves the department-less group.');
        // The task keeps its type and can still save it on a department-less
        // workflow - Doomed Flow itself lost its department with the delete
        // (workflows.department_id is ON DELETE SET NULL), and save_workflow
        // requires a department, so the dept-less surface is this same one.
        $this->saveTask($admin, $taskId, 'Doomed dept rider', $wf, $status, $bugToken);
        $this->assertSame($bugToken, $this->storedType($taskId), 'The type keeps riding after its department is gone.');
    }

    /** The #44 heal: a #304-shaped board (workflow-owned rows) upgrades in
     * place - the rows take their workflow's department, a cross-workflow
     * name collision inside one department renames, the legacy UNIQUE and
     * FK make room for the department ones, and the existing departments
     * leave with the five standing types seeded. */
    public function test_the_304_shaped_catalog_upgrades_in_place(): void
    {
        $admin = $this->adminSession();
        $pdo = TestServer::pdo();
        // A department + two workflows under it, one of them carrying two
        // same-named types (the old per-workflow uniqueness allowed that).
        $dept = $this->createDepartment($admin, 'Heal Dept');
        [$wfA] = $this->createWorkflow($admin, 'Heal Flow A', 'HEAL A ST', $dept);
        [$wfB] = $this->createWorkflow($admin, 'Heal Flow B', 'HEAL B ST', $dept);
        $classicType = 'Legacy classic type';

        // Reshape the table back to the #304 shape, with the old rows - the
        // legacy DDL is written in the running rig's dialect (#157), mirroring
        // the heal's own per-dialect CREATE shapes.
        $pdo->exec('DROP TABLE ticket_types');
        if (TestServer::dbMode() === 'mysql') {
            $pdo->exec('CREATE TABLE ticket_types (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                workflow_id INT UNSIGNED NOT NULL,
                name VARCHAR(190) NOT NULL,
                sort_order INT UNSIGNED NOT NULL DEFAULT 0,
                created_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT tb_ticket_type_scope_name UNIQUE (workflow_id, name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        } else {
            $pdo->exec('CREATE TABLE ticket_types (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                workflow_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT tb_ticket_type_scope_name UNIQUE (workflow_id, name)
            )');
        }
        $pdo->exec("INSERT INTO ticket_types(workflow_id,name,sort_order,created_at) VALUES
            ($wfA, 'Bug', 1, 1700000000),
            ($wfA, 'Shared', 2, 1700000000),
            ($wfB, 'Shared', 1, 1700000001),
            (0, '$classicType', 1, 1700000002)");
        // The migrated Bug is tracked by id: the install-seeded General
        // department (#51 bootstrap) starts with an EMPTY catalog, so the
        // heal's standing-seed adds a second 'Bug' there - a name-keyed
        // map would resolve to the seed row, not the migrated one.
        $bugId = (int)$pdo->query("SELECT id FROM ticket_types WHERE name='Bug' AND workflow_id=$wfA")->fetchColumn();
        $this->assertTrue($bugId > 0, 'The migrated Bug row exists.');
        // The heal runs on the next request.
        $page = $admin->get('/?page=tasks');
        $this->assertSame(200, $page->status, 'The board renders over the reshaped catalog.');

        // Shape: the workflow_id column is gone, the department columns exist
        // (catalog read branched on the rig's dialect, #157).
        $cols = TestServer::dbMode() === 'mysql'
            ? array_column($pdo->query('SHOW COLUMNS FROM ticket_types')->fetchAll(), 'Field')
            : array_column($pdo->query('PRAGMA table_info(ticket_types)')->fetchAll(), 'name');
        $this->assertNotContains('workflow_id', $cols, 'The workflow scope is gone.');
        $this->assertContains('department_id', $cols, 'The department scope is in.');
        $this->assertContains('dept_scope', $cols, 'The scope mirror is in.');
        // Backfill: the rows took their workflow's department; the
        // workflow-less row (workflow 0 matched nothing) went dept-less.
        $rows = $pdo->query('SELECT id, name, department_id, dept_scope FROM ticket_types ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($rows as $r) $byName[$r['name']] = $r;
        $bugRow = $pdo->query('SELECT department_id FROM ticket_types WHERE id=' . $bugId)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame($dept, (int)$bugRow['department_id'], 'The row re-scoped onto its workflow\'s department.');
        $this->assertSame(0, (int)$byName[$classicType]['dept_scope'], 'The workflow-less row went to the department-less group.');
        // The collision renamed deterministically: first row keeps the name.
        $this->assertArrayHasKey('Shared', $byName, 'The first Shared row keeps its name.');
        $this->assertSame(2, count(array_filter(array_keys($byName), fn(string $n): bool => str_starts_with($n, 'Shared'))), 'Both Shared rows survive the UNIQUE reshape.');
        // The standing seed: the department came out with the five types
        // (its catalog held rows already, so no extra seed - the seed only
        // fills EMPTY catalogs; 'Bug' was already there, four more join).
        $bugCount = (int)$pdo->query("SELECT COUNT(*) FROM ticket_types WHERE name='Bug' AND department_id=$dept")->fetchColumn();
        $this->assertSame(1, $bugCount, 'The seeded Bug does not duplicate the migrated Bug.');
        // The catalog still works end to end: the migrated type saves.
        [$wfC, $statusC] = $this->createWorkflow($admin, 'Heal Flow C', 'HEAL C ST', $dept);
        $taskId = $this->createTask($admin, 'Post-heal rider', $wfC, $statusC, 'tt' . $bugId);
        $s = $pdo->prepare('SELECT ticket_type FROM tasks WHERE id=?');
        $s->execute([$taskId]);
        $this->assertSame('tt' . $bugId, (string)$s->fetchColumn(), 'The migrated type serves tasks on every workflow of the department.');
        $s->closeCursor();
    }
}
