<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #304: the managed ticket-type catalog - the CRUD under the workflows
 * 1:N relation (every type belongs to exactly ONE workflow), the New menu's
 * Administration item opening the list with the search and the department and
 * workflow filter, the button next to the task form's Ticket type select that
 * opens the list, and the select itself offering a workflow's rows (v3: the
 * select is managed BY the catalog - the ad-hoc legacy pair left the option
 * list and "No ticket type" is a first-class pick, per Admin's 10:18 verdict).
 * Storage stays tasks.ticket_type (VARCHAR(20)): a picked row stores the
 * stable 'tt<id>' token, a stored legacy value round-trips on its own task,
 * so the #299 badge and the title-prefix typing are untouched, and the audit
 * row displays the row's name, not the token.
 */
final class TicketTypesTest extends E2eTestCase
{
    /** Creates a workflow through the real form plus its OWN dedicated status
     * (the #268 unique index lets a status stand in exactly one workflow, so
     * every workflow gets its own) - returned as [workflowId, statusId] so a
     * task can legally hold that status inside that workflow (#187 guard).
     * The attach form itself is covered by WorkflowsTest. */
    private function createWorkflow(AppSession $admin, string $name, string $statusName): array
    {
        $admin->get('/?page=workflow_new');
        $response = $admin->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'id' => '0', 'name' => $name,
            'description' => 'Created by the test suite',
        ]);
        $this->assertSame(302, $response->status, 'Workflow creation should redirect.');
        $row = TestServer::pdo()->prepare('SELECT id FROM workflows WHERE name=?');
        $row->execute([$name]);
        $id = (int)$row->fetchColumn();
        $row->closeCursor();
        $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => $statusName]);
        $st = TestServer::pdo()->prepare('SELECT id FROM statuses WHERE name=?');
        $st->execute([$statusName]);
        $statusId = (int)$st->fetchColumn();
        $st->closeCursor();
        TestServer::pdo()->prepare('INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES(?,?,1)')
            ->execute([$id, $statusId]);
        return [$id, $statusId];
    }

    /** Adds a ticket type through the list page's real form and returns its id. */
    private function createType(AppSession $admin, string $name, int $workflowId): int
    {
        $admin->get('/?page=ticket_types');
        $response = $admin->post('/?page=ticket_types', [
            'action' => 'add_ticket_type', 'name' => $name,
            'workflow_id' => (string)$workflowId,
        ]);
        $this->assertSame(302, $response->status, 'Ticket type creation should redirect.');
        $row = TestServer::pdo()->prepare('SELECT id FROM ticket_types WHERE name=? AND workflow_id=?');
        $row->execute([$name, $workflowId]);
        $id = (int)$row->fetchColumn();
        $row->closeCursor();
        return $id;
    }

    /** Creates a task through the real form with an explicit workflow and
     * ticket type; returns the new id. */
    private function createTypedTask(AppSession $admin, string $title, int $workflowId, int $statusId, string $ticketType): int
    {
        $admin->get('/?page=new');
        $response = $admin->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => $title,
            'description' => 'Created by the test suite', 'status_id' => (string)$statusId,
            'workflow_id' => (string)$workflowId, 'parent_id' => '',
            'ticket_type' => $ticketType, 'assignees' => [],
        ]);
        $this->assertSame(302, $response->status, 'The typed task saves. Body: ' . substr($response->body, 0, 400));
        preg_match('/page=task&id=(\d+)/', (string)$response->header('location'), $m);
        return (int)$m[1];
    }

    public function test_an_admin_manages_the_catalog_and_uniqueness_is_per_workflow(): void
    {
        $admin = $this->adminSession();
        [$wf, $statusA] = $this->createWorkflow($admin, 'TT Alpha Workflow', 'TT ALPHA STATUS');
        $this->createType($admin, 'Bug fix', $wf);
        $this->createType($admin, 'Feature work', $wf);

        $list = $admin->get('/?page=ticket_types');
        $this->assertSame(200, $list->status);
        $this->assertTrue($list->contains('Bug fix'), 'The list shows the created rows.');
        $this->assertTrue($list->contains('Feature work'), 'The list shows the created rows.');
        $this->assertTrue($list->contains('TT Alpha Workflow'), 'Every row names its workflow (the 1:N relation).');

        // The same name inside the SAME workflow is refused with the friendly
        // error the (workflow_id, name) UNIQUE index enforces (#294 discipline).
        $dup = $admin->post('/?page=ticket_types', [
            'action' => 'add_ticket_type', 'name' => 'Bug fix', 'workflow_id' => (string)$wf,
        ]);
        $this->assertTrue($dup->contains('A ticket type with this name already exists in this workflow.'), 'The friendly duplicate error renders.');
        // The same name in ANOTHER workflow is none of this row's business.
        [$wf2, $statusB] = $this->createWorkflow($admin, 'TT Beta Workflow', 'TT BETA STATUS');
        $this->createType($admin, 'Bug fix', $wf2);
        $countStmt = TestServer::pdo()->query("SELECT COUNT(*) FROM ticket_types WHERE name='Bug fix'");
        $count = (int)$countStmt->fetchColumn();
        $countStmt->closeCursor();
        $this->assertSame(2, (int)$count, 'Uniqueness is scoped per workflow.');
    }

    public function test_the_list_filters_narrow_the_rows(): void
    {
        $admin = $this->adminSession();
        [$wf1, $statusF1] = $this->createWorkflow($admin, 'TT Filter One', 'TT FILTER ONE ST');
        [$wf2, $statusF2] = $this->createWorkflow($admin, 'TT Filter Two', 'TT FILTER TWO ST');
        $this->createType($admin, 'Searchable One', $wf1);
        $this->createType($admin, 'Searchable Two', $wf2);
        // The department fixture rides the departments table directly - the
        // department-workflow assignment forms are covered by DepartmentsTest
        // and WorkflowsTest; this test exercises the FILTER, not that link.
        TestServer::pdo()->exec("INSERT INTO departments(name) VALUES ('TT Filter Dept')");
        $deptId = (int)TestServer::pdo()->query("SELECT id FROM departments WHERE name='TT Filter Dept'")->fetchColumn();
        TestServer::pdo()->prepare('UPDATE workflows SET department_id=? WHERE id=?')->execute([$deptId, $wf1]);

        // The search narrows by name...
        $one = $admin->get('/?page=ticket_types&q=One');
        $this->assertTrue($one->contains('Searchable One'), 'The search keeps the matching row.');
        $this->assertFalse($one->contains('Searchable Two'), 'The search hides the other row.');
        // ...and a literal % matches itself, never everything (#294 class).
        $wild = $admin->get('/?page=ticket_types&q=%25');
        $this->assertTrue($wild->contains('No ticket types match.'), 'A literal percent is escaped, not a wildcard.');
        // The workflow filter narrows to one workflow's rows.
        $byWf = $admin->get('/?page=ticket_types&workflow=' . $wf1);
        $this->assertTrue($byWf->contains('Searchable One'));
        $this->assertFalse($byWf->contains('Searchable Two'));
        // The department filter narrows to the workflows filed under it.
        $byDept = $admin->get('/?page=ticket_types&department=' . $deptId);
        $this->assertTrue($byDept->contains('Searchable One'));
        $this->assertFalse($byDept->contains('Searchable Two'));
        // The clear link resets the view.
        $this->assertTrue($byDept->contains('href="?page=ticket_types">Clear</a>'), 'The explicit clear link is on the page.');
    }

    public function test_the_task_form_offers_the_workflow_rows_and_the_pick_saves(): void
    {
        $admin = $this->adminSession();
        [$wf, $statusT] = $this->createWorkflow($admin, 'TT Typed Workflow', 'TT TYPED STATUS');
        $typeId = $this->createType($admin, 'Bug fix', $wf);
        $token = 'tt' . $typeId;

        // The create form carries the workflow's rows in their workflow's
        // group, plus the button that opens the list.
        $form = $admin->get('/?page=new');
        $this->assertTrue($form->contains('value="' . $token . '"'), 'The workflow row is offered on the create form.');
        $this->assertTrue($form->contains('optgroup label="TT Typed Workflow"'), 'The rows render in their workflow\'s group.');
        $this->assertTrue($form->contains('href="?page=ticket_types" title="Open the ticket types list"'), 'The button opens the ticket list.');

        // Picking the row stores the stable token, and the edit form preselects it.
        $taskId = $this->createTypedTask($admin, 'Typed task', $wf, $statusT, $token);
        $stored = TestServer::pdo()->prepare('SELECT ticket_type FROM tasks WHERE id=?');
        $stored->execute([$taskId]);
        $storedType = $stored->fetchColumn();
        $stored->closeCursor();
        $this->assertSame($token, $storedType, 'The picked row stores its tt<id> token.');
        $edit = $admin->get('/?page=edit&id=' . $taskId);
        $this->assertTrue($edit->contains('value="' . $token . '" selected'), 'The edit form preselects the picked row.');

        // Changing the type writes the audit row with HUMAN-READABLE names -
        // the token never surfaces (#54 discipline, resolved through #304).
        $admin->post('/?page=edit&id=' . $taskId, [
            'action' => 'save_task', 'id' => (string)$taskId, 'title' => 'Typed task',
            'description' => 'Created by the test suite', 'status_id' => (string)$statusT,
            'workflow_id' => (string)$wf, 'parent_id' => '',
            'ticket_type' => 'release_patch', 'assignees' => [],
        ]);
        $audit = TestServer::pdo()->prepare("SELECT old_value, new_value FROM task_history WHERE task_id=? AND field='ticket_type' ORDER BY id DESC LIMIT 1");
        $audit->execute([$taskId]);
        $row = $audit->fetch();
        $audit->closeCursor();
        $this->assertSame(['Bug fix', 'Release patch'], [$row['old_value'], $row['new_value']], 'The audit shows the managed row\'s name, not the token.');
    }

    public function test_a_managed_pick_is_guarded(): void
    {
        $admin = $this->adminSession();
        [$wf1, $statusG1] = $this->createWorkflow($admin, 'TT Guard One', 'TT GUARD ONE ST');
        [$wf2, $statusG2] = $this->createWorkflow($admin, 'TT Guard Two', 'TT GUARD TWO ST');
        $type1 = $this->createType($admin, 'Guard Type One', $wf1);
        $type2 = $this->createType($admin, 'Guard Type Two', $wf2);

        // Another workflow's row is refused.
        $foreign = $admin->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => 'Foreign pick',
            'description' => 'Created by the test suite',
            'workflow_id' => (string)$wf1, 'status_id' => (string)$statusG1, 'parent_id' => '',
            'ticket_type' => 'tt' . $type2, 'assignees' => [],
        ]);
        $this->assertTrue($foreign->contains('Choose a valid ticket type for this workflow.'), 'A foreign row is refused.');
        // A nonexistent row is refused the same way.
        $missing = $admin->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => 'Missing pick',
            'description' => 'Created by the test suite',
            'workflow_id' => (string)$wf1, 'status_id' => (string)$statusG1, 'parent_id' => '',
            'ticket_type' => 'tt999999', 'assignees' => [],
        ]);
        $this->assertTrue($missing->contains('Choose a valid ticket type for this workflow.'), 'A nonexistent row is refused.');
        // A classic task (no workflow) cannot hold a workflow-owned type.
        $classic = $admin->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => 'Classic pick',
            'description' => 'Created by the test suite', 'status_id' => '1',
            'workflow_id' => '', 'parent_id' => '',
            'ticket_type' => 'tt' . $type1, 'assignees' => [],
        ]);
        $this->assertTrue($classic->contains('A managed ticket type belongs to a workflow - pick the workflow first.'), 'The classic path is refused for managed picks.');
        // A hand-crafted non-token value is refused exactly like before #304.
        $junk = $admin->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => 'Junk pick',
            'description' => 'Created by the test suite',
            'workflow_id' => (string)$wf1, 'status_id' => (string)$statusG1, 'parent_id' => '',
            'ticket_type' => 'garbage', 'assignees' => [],
        ]);
        $this->assertTrue($junk->contains('Invalid ticket type.'), 'A hand-crafted value is refused.');
        $countStmt = TestServer::pdo()->query("SELECT COUNT(*) FROM tasks WHERE title IN ('Foreign pick','Missing pick','Classic pick','Junk pick')");
        $count = (int)$countStmt->fetchColumn();
        $countStmt->closeCursor();
        $this->assertSame(0, (int)$count, 'A refused pick writes nothing.');
    }

    public function test_delete_guards_tasks_still_using_the_type(): void
    {
        $admin = $this->adminSession();
        [$wf, $statusD] = $this->createWorkflow($admin, 'TT Delete Workflow', 'TT DELETE STATUS');
        $typeId = $this->createType($admin, 'Used Type', $wf);
        $taskId = $this->createTypedTask($admin, 'Delete guard task', $wf, $statusD, 'tt' . $typeId);
        $this->createType($admin, 'Unused Type', $wf);

        $refused = $admin->post('/?page=ticket_types', [
            'action' => 'delete_ticket_type', 'id' => (string)$typeId,
        ]);
        $this->assertTrue($refused->contains('still uses this ticket type'), 'The in-use delete is refused.');
        $still = TestServer::pdo()->prepare('SELECT COUNT(*) FROM ticket_types WHERE id=?');
        $still->execute([$typeId]);
        $stillCount = (int)$still->fetchColumn();
        $still->closeCursor();
        $this->assertSame(1, $stillCount, 'The in-use row stays.');

        $unusedId = (int)TestServer::pdo()->query("SELECT id FROM ticket_types WHERE name='Unused Type'")->fetchColumn();
        $gone = $admin->post('/?page=ticket_types', [
            'action' => 'delete_ticket_type', 'id' => (string)$unusedId,
        ]);
        $this->assertSame(302, $gone->status, 'The unused delete redirects.');
        $leftStmt = TestServer::pdo()->query('SELECT COUNT(*) FROM ticket_types');
        $left = (int)$leftStmt->fetchColumn();
        $leftStmt->closeCursor();
        $this->assertSame(1, (int)$left, 'Only the used row remains.');
    }

    public function test_the_menu_item_and_the_admin_card_exist(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=tasks');
        $this->assertTrue($page->contains('<a class="dropdown-item" href="?page=ticket_types">Ticket types</a>'), 'The flattened Administration main menu (#308) carries the item.');
        $adminPage = $admin->get('/?page=admin');
        $this->assertTrue($adminPage->contains('href="?page=ticket_types">Manage ticket types</a>'), 'The Administration page carries the card link.');
    }

    public function test_a_non_admin_is_forbidden(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=admin', [
            'action' => 'add_user', 'username' => 'ttalice',
            'display_name' => 'Ticket Alice', 'password' => 'AlicePass12345', 'role' => 'user',
        ]);
        $alice = new AppSession('ttalice', 'AlicePass12345');

        $list = $alice->get('/?page=ticket_types');
        $this->assertSame(403, $list->status);
        $this->assertTrue($list->contains('Forbidden.'));
        $post = $alice->post('/?page=ticket_types', [
            'action' => 'add_ticket_type', 'name' => 'Nope', 'workflow_id' => '1',
        ]);
        $this->assertSame(403, $post->status, 'The non-admin POST cannot reach the action.');
    }

    /** #304 v3 (Admin's 10:18 verdict): the task form's Ticket type select is
     * managed BY the catalog CRUD - the ad-hoc built-in legacy pair left the
     * option list (it was never a pre-requested feature), and "No ticket
     * type" is a first-class pick: a task may carry no type at all. A stored
     * legacy word rides only its own task's select so an edit save can never
     * silently re-type it. */
    public function test_the_select_is_catalog_driven_and_no_type_is_a_first_class_pick(): void
    {
        $admin = $this->adminSession();

        // The fresh create form: the empty pick preselected, NO legacy
        // constants in the option list, no optgroups on an empty catalog.
        $form = $admin->get('/?page=new');
        $this->assertTrue($form->contains('<option value="" selected>No ticket type</option>'), 'The create form opens on No ticket type.');
        $this->assertFalse($form->contains('<option value="development"'), 'The ad-hoc Development constant left the select (the catalog manages what it offers).');
        $this->assertFalse($form->contains('<option value="release_patch"'), 'The ad-hoc Release patch constant left the select.');
        $this->assertFalse($form->contains('<optgroup'), 'An empty catalog offers no groups - the select has exactly the empty pick.');

        // A managed row renders the moment the catalog holds it.
        [$wf, $statusT] = $this->createWorkflow($admin, 'TT v3 Workflow', 'TT V3 STATUS');
        $typeId = $this->createType($admin, 'Probe type', $wf);
        $token = 'tt' . $typeId;
        $form = $admin->get('/?page=new');
        $this->assertTrue($form->contains('<option value="" selected>No ticket type</option>'), 'The empty pick stays the create default beside the catalog rows.');
        $this->assertTrue($form->contains('value="' . $token . '"'), 'The catalog row is offered.');

        // Creating with the empty pick stores NULL - no type at all.
        $taskId = $this->createTypedTask($admin, 'Untyped probe', $wf, $statusT, '');
        $stored = TestServer::pdo()->prepare('SELECT ticket_type FROM tasks WHERE id=?');
        $stored->execute([$taskId]);
        $storedType = $stored->fetchColumn();
        $stored->closeCursor();
        $this->assertNull($storedType, 'The No ticket type pick stores NULL - a task may carry no type at all.');

        // Picking "No ticket type" on an edit wipes an existing type
        // deliberately, with the human-readable audit row.
        $typedId = $this->createTypedTask($admin, 'Typed then untyped', $wf, $statusT, $token);
        $admin->get('/?page=edit&id=' . $typedId);
        $admin->post('/?page=edit&id=' . $typedId, [
            'action' => 'save_task', 'id' => (string)$typedId, 'title' => 'Typed then untyped',
            'description' => 'Created by the test suite', 'status_id' => (string)$statusT,
            'workflow_id' => (string)$wf, 'parent_id' => '',
            'ticket_type' => '', 'assignees' => [],
        ]);
        $stored->execute([$typedId]);
        $wiped = $stored->fetchColumn();
        $stored->closeCursor();
        $this->assertNull($wiped, 'The explicit empty pick clears the stored type.');
        $audit = TestServer::pdo()->prepare("SELECT old_value, new_value FROM task_history WHERE task_id=? AND field='ticket_type' ORDER BY id DESC LIMIT 1");
        $audit->execute([$typedId]);
        $auditRow = $audit->fetch();
        $audit->closeCursor();
        $this->assertSame(['Probe type', '—'], [$auditRow['old_value'], $auditRow['new_value']], 'The audit shows the human-readable labels (the row\'s name, then the em dash).');

        // A stored legacy word rides ONLY its own task's select and saves
        // back unchanged - an edit save can never silently re-type it, and
        // no fresh create can pick it.
        $legacyId = $this->createTypedTask($admin, 'Legacy typed probe', $wf, $statusT, 'release_patch');
        $edit = $admin->get('/?page=edit&id=' . $legacyId);
        $this->assertTrue($edit->contains('<option value="release_patch" selected>Release patch</option>'), 'The stored legacy word renders as the task\'s own selected option.');
        $this->assertFalse((bool)preg_match('/<option value="release_patch"(?! selected)/', $edit->body), 'The legacy word appears exactly once - only as the stored pick.');
        $this->assertFalse($edit->contains('<option value="development"'), 'The OTHER legacy word never renders on a task that does not store it.');
    }
}
