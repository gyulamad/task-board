<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #244: Departments - the categories workflows are filed under. A
 * department is a name + a description; the departments list page owns the
 * full CRUD (search + pagination through the shared engine), the workflow
 * form shows and edits the related department, the workflow list gains a
 * Department column and a department filter, and the department edit page
 * carries the button that lands on the workflow list filtered to the
 * department. Deleting a department keeps its workflows and clears the
 * link (ON DELETE SET NULL, the mirror of the workflow delete rule), and a
 * deployment without the upgrade self-heals it on the first request.
 *
 * The suite covers: the CRUD list lifecycle (create/edit/delete through the
 * real forms), the search + pagination engine, the friendly duplicate-name
 * error, the ownership rule (creator-or-administrator manages, others read),
 * the workflow form's department picker on every save path, the workflow
 * list's department column + filter + grip suppression while filtered, the
 * department edit page's filtered-workflows button, and the self-heal.
 */
final class DepartmentsTest extends E2eTestCase
{
    /** Creates a department through the real form and returns its id. */
    private function createDepartment(AppSession $session, string $name, string $description = 'A workflow category.'): int
    {
        $session->get('/?page=department_new');
        $response = $session->post('/?page=department_new', [
            'action' => 'save_department',
            'id' => '0',
            'name' => $name,
            'description' => $description,
        ]);
        $this->assertSame(302, $response->status, 'Department creation should redirect to its edit page.');
        $row = TestServer::pdo()->prepare('SELECT id FROM departments WHERE name=?');
        $row->execute([$name]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The department should have been stored.');
        return (int)$id;
    }

    /** Creates the fixture department once and returns its id (#51: every workflow needs one). */
    private function fixtureDepartment(AppSession $session): int
    {
        $existing = TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'")->fetchColumn();
        if ($existing !== false) return (int)$existing;
        return $this->createDepartment($session, 'Fixture dept');
    }

    /** Creates a workflow through the real form and returns its id. A caller
     * that passes no department gets the fixture one (#51: the department is
     * required). */
    private function createWorkflow(AppSession $session, string $name, int $departmentId = 0): int
    {
        if (!$departmentId) {
            $departmentId = $this->fixtureDepartment($session);
        }
        $session->get('/?page=workflow_new');
        $response = $session->post('/?page=workflow_new', [
            'action' => 'save_workflow',
            'id' => '0',
            'name' => $name,
            'description' => 'A kanban definition.',
            'department_id' => (string)$departmentId,
        ]);
        $this->assertSame(302, $response->status, 'Workflow creation should redirect to its edit page. Body: ' . substr($response->body, 0, 600));
        $row = TestServer::pdo()->prepare('SELECT id FROM workflows WHERE name=?');
        $row->execute([$name]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The workflow should have been stored.');
        return (int)$id;
    }

    /** Creates a plain (non-admin) user through the real users page and returns their session. */
    private function plainUserSession(AppSession $admin, string $name = 'worker'): AppSession
    {
        $password = 'WorkerPass1234';
        $admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => $name,
            'display_name' => ucfirst($name),
            'password' => $password,
            'role' => 'user',
        ]);
        return new AppSession($name, $password);
    }

    public function test_department_crud_lifecycle(): void
    {
        $admin = $this->adminSession();

        // Create: the redirect lands on the department's own edit page.
        $id = $this->createDepartment($admin, 'Operations', 'The run-the-board workflows.');
        $list = $admin->get('/?page=departments');
        $this->assertSame(200, $list->status);
        $this->assertTrue($list->contains('Operations'), 'The list shows the department.');
        $this->assertTrue($list->contains('The run-the-board workflows.'), 'The description renders on the list.');

        // Edit: rename + rewrite the description.
        $editPage = $admin->get('/?page=department_edit&id=' . $id);
        $this->assertSame(200, $editPage->status);
        $this->assertTrue($editPage->contains('Operations'));
        $this->assertTrue($editPage->contains('Workflows in this department'), 'The edit page carries the filtered-workflows button.');
        $renamed = $admin->post('/?page=department_edit&id=' . $id, [
            'action' => 'save_department',
            'id' => (string)$id,
            'name' => 'Operations v2',
            'description' => 'Updated description.',
        ]);
        $this->assertSame(302, $renamed->status);
        $row = TestServer::pdo()->query('SELECT name, description FROM departments WHERE id=' . $id)->fetch();
        $this->assertSame('Operations v2', $row['name']);
        $this->assertSame('Updated description.', $row['description']);

        // The list shows the new name, not the old one.
        $list = $admin->get('/?page=departments');
        $this->assertTrue($list->contains('Operations v2'));
        $this->assertFalse($list->contains('The run-the-board workflows.'), 'The replaced description is gone from the list.');

        // Delete through the list's form: the row goes away.
        $deleted = $admin->post('/?page=departments', [
            'action' => 'delete_department',
            'id' => (string)$id,
        ]);
        $this->assertSame(302, $deleted->status);
        // The read is inline on purpose (the suite's style): a statement kept
        // in a variable stays active on the shared test connection and blocks
        // the server's next write on SQLite, so every read either completes
        // inline or closes its cursor explicitly.
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM departments WHERE id=' . $id)->fetchColumn(), 'The department row is gone.');
        $list = $admin->get('/?page=departments');
        $this->assertFalse($list->contains('Operations v2'), 'The deleted department no longer renders.');
    }

    public function test_department_list_searches_name_and_description(): void
    {
        $admin = $this->adminSession();
        $this->createDepartment($admin, 'Alpha department', 'First category.');
        $this->createDepartment($admin, 'Beta department', 'The relay category.');
        $this->createDepartment($admin, 'Gamma department', 'Third category.');

        // Name search.
        $searched = $admin->get('/?page=departments&q=Beta');
        $this->assertSame(200, $searched->status);
        $this->assertTrue($searched->contains('Beta department'));
        $this->assertFalse($searched->contains('Alpha department'), 'The name search filters the list.');

        // Description search hits a department its name would not.
        $searched = $admin->get('/?page=departments&q=relay');
        $this->assertTrue($searched->contains('Beta department'));
        $this->assertFalse($searched->contains('Gamma department'), 'The description search filters the list.');

        // LIKE metacharacters are escaped literals, the list discipline.
        $this->createDepartment($admin, 'Percent % department', 'Literal note.');
        $searched = $admin->get('/?page=departments&q=%');
        $this->assertTrue($searched->contains('Percent % department'), 'The % search finds the literal row.');
        $this->assertFalse($searched->contains('Alpha department'), 'The escaped % does not match everything.');
    }

    public function test_department_list_paginates(): void
    {
        $admin = $this->adminSession();
        for ($i = 1; $i <= 25; $i++) {
            $this->createDepartment($admin, sprintf('Department %02d', $i));
        }

        $page1 = $admin->get('/?page=departments');
        $this->assertSame(200, $page1->status);
        $this->assertTrue($page1->contains('Department 01'), 'The first page holds the first rows.');
        $this->assertFalse($page1->contains('Department 25'), 'The first page stops at 20 rows.');

        $page2 = $admin->get('/?page=departments&p=2');
        $this->assertSame(200, $page2->status);
        $this->assertTrue($page2->contains('Department 25'), 'The second page holds the rest.');
        $this->assertFalse($page2->contains('Department 01'), 'The second page starts past the first 20.');
    }

    public function test_department_names_are_unique_with_a_friendly_error(): void
    {
        $admin = $this->adminSession();
        $this->createDepartment($admin, 'Dup department');

        $dup = $admin->post('/?page=department_new', [
            'action' => 'save_department',
            'id' => '0',
            'name' => 'Dup department',
            'description' => '',
        ]);
        $this->assertSame(200, $dup->status, 'A duplicate name renders the form with the error banner.');
        $this->assertTrue($dup->contains('A department with this name already exists.'), 'The friendly duplicate error shows.');

        $this->assertSame(1, (int)TestServer::pdo()->query("SELECT COUNT(*) FROM departments WHERE name='Dup department'")->fetchColumn(), 'No second row was stored.');
    }

    public function test_department_ownership_creator_or_administrator(): void
    {
        $admin = $this->adminSession();
        $id = $this->createDepartment($admin, 'Admin-only department');
        $worker = $this->plainUserSession($admin, 'deptworker');

        // A plain user sees the list and the edit page (read is for everyone)
        // but cannot save or delete somebody else's department.
        $list = $worker->get('/?page=departments');
        $this->assertSame(200, $list->status);
        $this->assertTrue($list->contains('Admin-only department'));

        $save = $worker->post('/?page=department_edit&id=' . $id, [
            'action' => 'save_department',
            'id' => (string)$id,
            'name' => 'Hijacked name',
            'description' => '',
        ]);
        $this->assertSame(200, $save->status);
        $this->assertTrue($save->contains('Only a manager, administrator or department creator'), 'A foreign save is refused with the message.');

        $delete = $worker->post('/?page=departments', [
            'action' => 'delete_department',
            'id' => (string)$id,
        ]);
        $this->assertSame(200, $delete->status);
        $this->assertTrue($delete->contains('Only a manager, administrator or department creator'), 'A foreign delete is refused with the message.');

        $row = TestServer::pdo()->query('SELECT name FROM departments WHERE id=' . $id)->fetch();
        $this->assertSame('Admin-only department', $row['name'], 'The department was not changed.');

        // The creator (the admin here) still manages it.
        $save = $admin->post('/?page=department_edit&id=' . $id, [
            'action' => 'save_department',
            'id' => (string)$id,
            'name' => 'Admin-only department v2',
            'description' => '',
        ]);
        $this->assertSame(302, $save->status, 'The creator saves their own department.');
    }

    public function test_workflow_form_shows_and_edits_the_related_department(): void
    {
        $admin = $this->adminSession();
        $departmentId = $this->createDepartment($admin, 'Form department', 'The picker test.');

        // Create: the form lists the departments and the pick stores on the
        // new workflow.
        $newPage = $admin->get('/?page=workflow_new');
        $this->assertSame(200, $newPage->status);
        $this->assertTrue($newPage->contains('workflow-department'), 'The workflow form carries the department picker.');
        $this->assertTrue($newPage->contains('Form department'), 'The picker lists the stored departments.');

        $workflowId = $this->createWorkflow($admin, 'Picked flow', $departmentId);
        $row = TestServer::pdo()->query('SELECT department_id FROM workflows WHERE id=' . $workflowId)->fetch();
        $this->assertSame($departmentId, (int)$row['department_id'], 'The picked department was stored on create.');

        // Edit: the form preselects the stored department; saving without the
        // field keeps it; saving another department replaces it.
        $editPage = $admin->get('/?page=workflow_edit&id=' . $workflowId);
        $this->assertTrue($editPage->contains('Form department'), 'The edit form lists the departments.');
        $this->assertMatchesRegularExpression(
            '/<option value="' . $departmentId . '" selected>/',
            $editPage->body,
            'The stored department renders preselected.'
        );

        $otherId = $this->createDepartment($admin, 'Other department');
        $admin->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'save_workflow',
            'id' => (string)$workflowId,
            'name' => 'Picked flow',
            'description' => 'A kanban definition.',
            'department_id' => (string)$otherId,
        ]);
        $row = TestServer::pdo()->query('SELECT department_id FROM workflows WHERE id=' . $workflowId)->fetch();
        $this->assertSame($otherId, (int)$row['department_id'], 'The department was replaced through the edit form.');

        // #51: clearing the picker (empty submission) is refused - a workflow
        // always belongs to a department, so the link stays.
        $admin->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'save_workflow',
            'id' => (string)$workflowId,
            'name' => 'Picked flow',
            'description' => 'A kanban definition.',
            'department_id' => '',
        ]);
        $row = TestServer::pdo()->query('SELECT department_id FROM workflows WHERE id=' . $workflowId)->fetch();
        $this->assertNotNull($row['department_id'], 'The empty picker no longer clears the department.');
        $this->assertSame($otherId, (int)$row['department_id'], 'The refused clear kept the stored department.');

        // A crafted department_id that names no stored row is refused, not stored.
        $save = $admin->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'save_workflow',
            'id' => (string)$workflowId,
            'name' => 'Picked flow',
            'description' => 'A kanban definition.',
            'department_id' => '99999',
        ]);
        $this->assertSame(200, $save->status);
        $this->assertTrue($save->contains('Choose a valid department.'), 'The unknown department id is refused with the message.');
    }

    public function test_workflow_list_shows_the_department_column_and_filters_by_it(): void
    {
        $admin = $this->adminSession();
        $ops = $this->createDepartment($admin, 'Ops department');
        $dev = $this->createDepartment($admin, 'Dev department');
        $opsFlow = $this->createWorkflow($admin, 'Ops flow', $ops);
        $devFlow = $this->createWorkflow($admin, 'Dev flow', $dev);
        $freeFlow = $this->createWorkflow($admin, 'Free flow');

        // The Department column renders each workflow's department; an
        // unassigned workflow keeps rendering (the join is nullable).
        $list = $admin->get('/?page=workflows');
        $this->assertSame(200, $list->status);
        $this->assertTrue($list->contains('Ops department'), 'The department name renders in the list.');
        $this->assertTrue($list->contains('Dev department'));
        $this->assertTrue($list->contains('Free flow'), 'A workflow without a department still renders.');

        // The filter narrows the list to one department; the workflow-list
        // links that keep the filter carry the department param.
        $filtered = $admin->get('/?page=workflows&department=' . $ops);
        $this->assertSame(200, $filtered->status);
        $this->assertTrue($filtered->contains('Ops flow'), 'The department filter keeps its own workflows.');
        $this->assertFalse($filtered->contains('Dev flow'), 'The department filter drops the other workflows.');
        $this->assertFalse($filtered->contains('Free flow'), 'The department filter drops the unassigned workflows.');
        $this->assertTrue($filtered->contains('<option value="' . $ops . '" selected>'), 'The dropdown comes prefilled.');

        // A workflow-less department filters down to the empty state, and a
        // crafted unknown department id filters nothing (ignored, not fatal).
        $empty = $admin->get('/?page=workflows&department=' . $dev);
        $this->assertFalse($empty->contains('Ops flow'), 'A department without workflows shows none.');
        $this->assertTrue($empty->contains('Dev flow'));
        $junk = $admin->get('/?page=workflows&department=99999');
        $this->assertSame(200, $junk->status, 'An unknown department id renders the full list.');
        $this->assertTrue($junk->contains('Ops flow'), 'The unknown department id filters nothing.');
        $this->assertTrue($junk->contains('Free flow'));
        $garbage = $admin->get('/?page=workflows&department=DROP');
        $this->assertSame(200, $garbage->status, 'A non-numeric department value renders the full list.');
        $this->assertTrue($garbage->contains('Ops flow'));

        // The sortable department column orders by the department name.
        $sorted = $admin->get('/?page=workflows&sort=department&dir=asc');
        $this->assertSame(200, $sorted->status);
        $this->assertTrue($sorted->contains('Dev department'), 'The department sort renders the list.');

        // A department-filtered list is a subset: the drag grip stays off
        // (the #220 rule - no reordering inside a filtered view).
        $this->assertStringNotContainsString('data-tb-workflow-handle', $filtered->body, 'A department-filtered list has no grip.');
        $natural = $admin->get('/?page=workflows');
        $this->assertStringContainsString('data-tb-workflow-handle', $natural->body, 'The natural order keeps the grip.');
        // #52: the installer seeds the Delivery workflow ahead of the fixtures - the sanity pin counts it in (first row of the natural list).
        $seedWf = (int)TestServer::pdo()->query('SELECT id FROM workflows ORDER BY id LIMIT 1')->fetchColumn();
        $this->assertSame([$seedWf, $opsFlow, $devFlow, $freeFlow], $this->workflowIdsInListOrder($natural->body), 'Sanity: the seeded workflow leads, then the three fixtures.');

        // Deleting a department keeps its workflows and clears the link (the
        // ON DELETE SET NULL mirror of the workflow delete rule).
        $deleted = $admin->post('/?page=departments', [
            'action' => 'delete_department',
            'id' => (string)$ops,
        ]);
        $this->assertSame(302, $deleted->status);
        $row = TestServer::pdo()->query('SELECT department_id, name FROM workflows WHERE id=' . $opsFlow)->fetch();
        $this->assertNull($row['department_id'], 'The workflow lost only the department link.');
        $stillListed = $admin->get('/?page=workflows');
        $this->assertTrue($stillListed->contains('Ops flow'), 'The workflow itself survives the department delete.');
    }

    /** The workflow ids in the order the natural list renders them. */
    private function workflowIdsInListOrder(string $body): array
    {
        preg_match_all('/data-tb-workflow-row data-workflow-id="(\d+)"/', $body, $m);
        return array_map('intval', $m[1] ?? []);
    }

    public function test_department_edit_page_button_lands_on_the_filtered_workflow_list(): void
    {
        $admin = $this->adminSession();
        $departmentId = $this->createDepartment($admin, 'Button department');

        // The edit page carries the button with the filtered URL (the
        // &amp;-escaped href the page renders); the create page (no
        // department yet) does not.
        $editPage = $admin->get('/?page=department_edit&id=' . $departmentId);
        $this->assertSame(200, $editPage->status);
        $this->assertTrue(
            $editPage->contains('href="?page=workflows&amp;department=' . $departmentId . '"'),
            'The edit page button lands on the workflow list filtered to this department.'
        );
        $newPage = $admin->get('/?page=department_new');
        $this->assertFalse($newPage->contains('Workflows in this department'), 'The create page has no department to filter by yet.');

        // The button's target renders the real filtered list: workflows filed
        // under this department and the prefilled dropdown.
        $ops = $this->createDepartment($admin, 'Ops department two');
        $this->createWorkflow($admin, 'Landed flow', $ops);
        $this->createWorkflow($admin, 'Elsewhere flow');
        $landing = $admin->get('/?page=workflows&department=' . $ops);
        $this->assertSame(200, $landing->status);
        $this->assertTrue($landing->contains('Landed flow'), 'The filtered list shows the department\'s workflows.');
        $this->assertFalse($landing->contains('Elsewhere flow'), 'The filtered list hides the other workflows.');
    }

    /** Whether the workflows table carries the named column (dialect-branched). */
    private function workflowsColumns(PDO $pdo): array
    {
        if (TestServer::dbMode() === 'mysql') {
            return array_column($pdo->query('SHOW COLUMNS FROM workflows')->fetchAll(PDO::FETCH_ASSOC), 'Field');
        }
        return array_column($pdo->query('PRAGMA table_info(workflows)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    }

    public function test_a_deployment_without_the_upgrade_self_heals_on_the_first_request(): void
    {
        // A deployment that predates #244 has no departments table and no
        // workflows.department_id; the first request's schema self-heal
        // creates both (the same discipline as the message attachments
        // table #94 and the tasks.workflow_id column #187 - the auto-
        // increment DDL and the FK-carrying ALTER cannot ride a dialect-
        // neutral migration file), and the departments pages then work
        // without any manual upgrade step.
        $pdo = TestServer::pdo();
        if (TestServer::dbMode() === 'mysql') {
            // MySQL refuses to drop a column a constraint references, so the
            // foreign key goes first.
            $pdo->exec('ALTER TABLE workflows DROP FOREIGN KEY fk_workflow_department');
            $pdo->exec('ALTER TABLE workflows DROP COLUMN department_id');
            // messenger_accounts (fk_messenger_department) references it too.
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            $pdo->exec('DROP TABLE departments');
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        } else {
            // SQLite refuses to drop a column a foreign key definition
            // references, so the pre-#244 workflows shape is rebuilt the
            // classic way (copy aside, drop, rename) with the enforcement
            // parked while the surgery runs.
            $pdo->exec('PRAGMA foreign_keys=OFF');
            $pdo->exec('DROP TABLE departments');
            $pdo->exec('CREATE TABLE workflows_pre244 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name VARCHAR(120) NOT NULL UNIQUE,
                description TEXT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                created_by INT UNSIGNED NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                updated_at BIGINT NOT NULL DEFAULT 0,
                CONSTRAINT fk_workflow_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            )');
            $pdo->exec('INSERT INTO workflows_pre244 (id,name,description,sort_order,created_by,created_at,updated_at) SELECT id,name,description,sort_order,created_by,created_at,updated_at FROM workflows');
            $pdo->exec('DROP TABLE workflows');
            $pdo->exec('ALTER TABLE workflows_pre244 RENAME TO workflows');
            $pdo->exec('PRAGMA foreign_keys=ON');
        }
        $admin = $this->adminSession();

        $page = $admin->get('/?page=departments');
        $this->assertSame(200, $page->status, 'The self-healed departments page renders.');

        if (TestServer::dbMode() === 'mysql') {
            $tables = $pdo->query("SHOW TABLES LIKE 'departments'")->fetchAll(PDO::FETCH_COLUMN);
        } else {
            $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='departments'")->fetchAll(PDO::FETCH_COLUMN);
        }
        $this->assertSame(['departments'], $tables, 'The self-heal created the departments table.');
        $this->assertContains('department_id', $this->workflowsColumns($pdo), 'The self-heal added the workflows.department_id column back.');

        // The healed board works for real: create a department, file a
        // workflow under it, filter the list.
        $id = $this->createDepartment($admin, 'Healed department');
        $this->createWorkflow($admin, 'Healed flow', $id);
        $filtered = $admin->get('/?page=workflows&department=' . $id);
        $this->assertSame(200, $filtered->status);
        $this->assertTrue($filtered->contains('Healed flow'), 'The healed board stores and filters department membership.');
    }

    /** Task #153: the create redirect must carry the CREATED department's id.
     * The create branch seeds the five standing ticket types AFTER the insert,
     * so a lastInsertId() read at redirect time answered the last seeded
     * TYPE's id and the admin landed on a 404 "Department not found." page
     * right after a successful create. The fix captures the department id
     * before the seeding; the redirect is then independent of it. */
    public function test_a_created_department_redirects_to_its_own_edit_page(): void
    {
        $admin = $this->adminSession();
        $admin->get('/?page=department_new');
        $response = $admin->post('/?page=department_new', [
            'action' => 'save_department', 'id' => '0',
            'name' => 'Redirect dept 153', 'description' => 'The redirect target fixture.',
        ]);
        $this->assertSame(302, $response->status, 'The create redirects.');
        // The row lookup runs through a prepared statement that must be
        // RELEASED before the next HTTP request: an open PDO statement keeps
        // the sqlite shared READ lock on the test database, and the landing
        // GET's first write then busy-waits on it forever (the request times
        // out at the client while the server sleeps in the busy handler).
        // Nulling the statement variable finalizes it and drops the lock -
        // the same scope-exit release the createDepartment() helper gets.
        $row = TestServer::pdo()->prepare('SELECT id FROM departments WHERE name=?');
        $row->execute(['Redirect dept 153']);
        $id = (int)$row->fetchColumn();
        $row = null;
        $this->assertGreaterThan(0, $id, 'The department row exists.');
        $location = (string)$response->header('location');
        $this->assertStringContainsString('page=department_edit&id=' . $id, $location, 'The redirect carries the created department id, not the last seeded type id (#153).');
        $landing = $admin->get($location);
        $this->assertSame(200, $landing->status, 'The landing renders (no 404).');
        $this->assertTrue($landing->contains('Redirect dept 153'), 'The landing renders the created department edit page.');
        $this->assertStringNotContainsString('Department not found', $landing->body, 'The dead end is gone.');
    }
}
