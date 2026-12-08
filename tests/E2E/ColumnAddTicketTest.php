<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #125: every kanban status column header carries an add-ticket link
 * (?page=new&workflow=W&status=S) and the create form honors it - the
 * column's workflow AND status preselect, the department scope pick follows
 * the workflow, a task created through that path holds exactly the pair, a
 * tampered or mismatched parameter drops like "no id passed" with a visible
 * flash naming it (Admin's 23:24 note), and the clone prefill outranks the
 * link. The read never widens a scoped form (#52 AC4, the #126 lesson).
 */
final class ColumnAddTicketTest extends E2eTestCase
{
    private function createUser(string $username, string $display, string $password): int
    {
        $admin = $this->adminSession();
        $admin->post('/?page=admin', [
            'action' => 'add_user', 'username' => $username,
            'display_name' => $display, 'password' => $password, 'role' => 'user',
        ]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='" . $username . "'")->fetchColumn();
        $this->assertGreaterThan(0, $id, 'The test user was created.');
        return $id;
    }

    private function createWorkflow(AppSession $session, string $name): int
    {
        $session->get('/?page=workflow_new');
        $deptId = (int)TestServer::pdo()->query('SELECT id FROM departments ORDER BY id LIMIT 1')->fetchColumn();
        $response = $session->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'id' => '0', 'name' => $name,
            'description' => 'Created by the test suite.', 'department_id' => (string)$deptId,
        ]);
        if (!preg_match('/page=workflow_edit&id=(\d+)/', (string)$response->header('location'), $m)) {
            throw new \RuntimeException('Workflow creation did not redirect. Status: ' . $response->status . ' Body: ' . substr($response->body, 0, 400));
        }
        return (int)$m[1];
    }

    /** The selected workflow id in the create form's workflow select, or null. */
    private function selectedWorkflow(string $body): ?string
    {
        if (preg_match('/name="workflow_id"[^>]*id="task-workflow"[^>]*>(.*?)<\/select>/s', $body, $m)) {
            if (preg_match('/<option value="(\d+)"[^>]* selected>/', $m[1], $o)) {
                return $o[1];
            }
        }
        return null;
    }

    /** The selected status id in the create form's status select, or null. */
    private function selectedStatus(string $body): ?string
    {
        if (preg_match('/name="status_id"[^>]*>(.*?)<\/select>/s', $body, $m)) {
            if (preg_match('/<option value="(\d+)"[^>]* selected>/', $m[1], $o)) {
                return $o[1];
            }
        }
        return null;
    }

    /** The department scope pick preselected on the create form, or null. */
    private function selectedDepartment(string $body): ?string
    {
        if (preg_match('/id="task-department-scope"[^>]*>(.*?)<\/select>/s', $body, $m)) {
            if (preg_match('/<option value="(\d+)"\s*selected>/', $m[1], $o)) {
                return $o[1];
            }
        }
        return null;
    }

    public function test_every_column_header_carries_the_add_ticket_link(): void
    {
        $admin = $this->adminSession();
        $board = $admin->get('/?page=kanban');
        $this->assertSame(200, $board->status);
        // The default board is the seeded Delivery workflow (1): its three
        // seeded statuses render three columns, each with its own link.
        $found = preg_match_all('/<a class="btn btn-sm btn-outline-primary py-0 px-2" href="\?page=new&workflow=1&status=(\d+)" title="Add a task to the ([^"]+) column/', $board->body, $m);
        $this->assertSame(3, $found, 'Every status column header carries the link. Body: ' . substr($board->body, 0, 0) . $found);
        $this->assertSame(['1', '2', '3'], $m[1], 'The links carry the columns\' own status ids.');
        $this->assertContains('TODO', $m[2], 'The title names what the control does (the column).');
        // A real link: an <a href> is keyboard reachable by nature - no
        // button-inside-form the tab order skips.
        $this->assertStringContainsString('aria-label="Add a task to the TODO column"', $board->body);
    }

    public function test_the_link_prefills_workflow_status_and_department_scope(): void
    {
        $admin = $this->adminSession();
        // The seeded pair: workflow 1 owns statuses 1..3, department 1.
        $page = $admin->get('/?page=new&workflow=1&status=2');
        $this->assertSame(200, $page->status);
        $this->assertSame('1', $this->selectedWorkflow($page->body), 'The column\'s workflow preselects.');
        $this->assertSame('2', $this->selectedStatus($page->body), 'The column\'s status preselects.');
        $this->assertSame('1', $this->selectedDepartment($page->body), 'The department scope pick follows the workflow\'s department.');
        $this->assertStringNotContainsString('URL parameter', $page->body, 'A valid pair flashes nothing.');
    }

    public function test_a_task_created_through_the_column_holds_the_pair(): void
    {
        $admin = $this->adminSession();
        // The click: open the form through the column link, then save it.
        $admin->get('/?page=new&workflow=1&status=3');
        $projectId = (int)TestServer::pdo()->query('SELECT id FROM projects ORDER BY id LIMIT 1')->fetchColumn();
        $saved = $admin->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => 'Column-born ticket',
            'description' => 'Created through the #125 column link.', 'workflow_id' => '1',
            'status_id' => '3', 'project_id' => (string)$projectId, 'complexity' => '1',
            'priority' => '1', 'parent_id' => '', 'assignees' => [],
        ]);
        $this->assertSame(302, $saved->status, 'The create saves.');
        if (!preg_match('/page=task&id=(\d+)/', (string)$saved->header('location'), $m)) {
            $this->fail('The create did not redirect to the task page.');
        }
        $row = TestServer::pdo()->query('SELECT workflow_id, status_id FROM tasks WHERE id=' . (int)$m[1])->fetch();
        $this->assertSame('1', (string)$row['workflow_id'], 'The task holds exactly the picked workflow.');
        $this->assertSame('3', (string)$row['status_id'], 'The task holds exactly the picked status.');
    }

    public function test_a_tampered_parameter_drops_with_a_named_flash(): void
    {
        $admin = $this->adminSession();
        // Unknown workflow: plain form, no preselect, the flash names it.
        $page = $admin->get('/?page=new&workflow=999999');
        $this->assertSame(200, $page->status);
        $this->assertNull($this->selectedWorkflow($page->body), 'An unknown workflow prefills nothing.');
        $this->assertStringContainsString('The workflow URL parameter was ignored', $page->body, 'The drop is visible, not swallowed.');

        // Garbage shape: the same drop.
        $page = $admin->get('/?page=new&workflow=abc');
        $this->assertNull($this->selectedWorkflow($page->body));
        $this->assertStringContainsString('The workflow URL parameter was ignored', $page->body);

        // A status foreign to the picked workflow: the workflow stays, the
        // status drops and the flash names it. Status 11 is built below on
        // the other workflow - a seeded status id (1..3) rides workflow 1.
        $other = $this->createWorkflow($admin, 'Foreign status flow');
        TestServer::pdo()->exec("INSERT INTO statuses (id, name, sort_order, is_done, is_default_start) VALUES (11, 'TRIAGE', 1, 0, 1)");
        TestServer::pdo()->exec("INSERT INTO workflow_statuses (workflow_id, status_id, sort_order) VALUES ($other, 11, 1)");
        $page = $admin->get('/?page=new&workflow=1&status=11');
        $this->assertSame('1', $this->selectedWorkflow($page->body), 'The valid workflow prefill survives a foreign status.');
        $this->assertSame('1', $this->selectedStatus($page->body), 'The foreign status never preselects - the default start stays.');
        $this->assertStringContainsString('The status URL parameter was ignored', $page->body, 'The dropped status is named.');

        // A status without a workflow cannot be honored either.
        $page = $admin->get('/?page=new&status=2');
        $this->assertNull($this->selectedWorkflow($page->body));
        $this->assertStringContainsString('The status URL parameter was ignored', $page->body);
    }

    public function test_the_clone_prefill_outranks_the_column_link(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Clone beats link'); // seeded workflow 1, default start status
        $other = $this->createWorkflow($admin, 'Clone beats link flow');
        $page = $admin->get('/?page=new&clone=' . $taskId . '&workflow=' . $other . '&status=2');
        $this->assertSame(200, $page->status);
        $this->assertSame('1', $this->selectedWorkflow($page->body), 'The clone\'s own workflow wins.');
        $this->assertStringNotContainsString('URL parameter', $page->body, 'The outranked link drops no parameter - nothing to flash.');
    }

    public function test_the_grouped_board_links_carry_each_columns_owner(): void
    {
        $admin = $this->adminSession();
        $other = $this->createWorkflow($admin, 'Grouped flow');
        TestServer::pdo()->exec("INSERT INTO statuses (id, name, sort_order, is_done, is_default_start) VALUES (12, 'REVIEW', 1, 0, 1)");
        TestServer::pdo()->exec("INSERT INTO workflow_statuses (workflow_id, status_id, sort_order) VALUES ($other, 12, 1)");
        $board = $admin->get('/?page=kanban&workflow%5B0%5D=1&workflow%5B1%5D=' . $other);
        $this->assertSame(200, $board->status, 'The grouped board renders.');
        $this->assertStringContainsString('href="?page=new&workflow=1&status=1"', $board->body, 'The first group\'s columns carry workflow 1.');
        $this->assertStringContainsString('href="?page=new&workflow=' . $other . '&status=12"', $board->body, 'The second group\'s columns carry their own workflow.');
    }

    public function test_the_link_never_widens_a_scoped_form(): void
    {
        // #52 AC4: bob's form offers only his departments' workflows. A
        // department-less workflow's link pair (or a reshared URL) must drop
        // on his form - visibly, like any tampered pick.
        $this->createUser('bobcol', 'Bob Col', 'bobcolPass12345');
        TestServer::pdo()->exec("INSERT INTO workflows (id, name, dept_scope, description, department_id, sort_order, created_by, wip) VALUES (50, 'Lonely column flow', 0, 'x', NULL, 9, 1, 0)");
        TestServer::pdo()->exec("INSERT INTO statuses (id, name, sort_order, is_done, is_default_start) VALUES (51, 'LONELY', 1, 0, 1)");
        TestServer::pdo()->exec('INSERT INTO workflow_statuses (workflow_id, status_id, sort_order) VALUES (50, 51, 1)');
        $bob = new AppSession('bobcol', 'bobcolPass12345');
        $page = $bob->get('/?page=new&workflow=50');
        $this->assertSame(200, $page->status);
        $this->assertNull($this->selectedWorkflow($page->body), 'The department-less workflow never preselects a scoped form.');
        $this->assertStringContainsString('The workflow URL parameter was ignored', $page->body, 'The drop names itself.');
        $page = $bob->get('/?page=new&workflow=50&status=51');
        $this->assertNull($this->selectedWorkflow($page->body));
        $this->assertStringContainsString('The workflow and status URL parameters were ignored', $page->body, 'With the workflow dropped, the status drops with it - one flash names both.');
        $this->assertStringNotContainsString('Lonely column flow', $page->body, 'The form\'s option set is not widened.');
        // The admin's unscoped form honors the same pair.
        $admin = $this->adminSession();
        $page = $admin->get('/?page=new&workflow=50&status=51');
        $this->assertSame('50', $this->selectedWorkflow($page->body), 'The admin form honors the pair.');
        $this->assertSame('51', $this->selectedStatus($page->body));
    }
}
