<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #50: the kanban page renders workflow boards only - the classic
 * merged all-statuses view is retired. The bare landing opens the FIRST
 * visible workflow's board, deterministically, with no memory and no
 * redirect; several workflow picks (or several departments picked in
 * search) render the same columns as labeled groups - one group per
 * workflow, the group header naming the workflow and linking its own board
 * (the approved #48 grouping direction). Unscoped tasks render on no board
 * (the merged view was their only board surface; the task list still shows
 * them and #52 retires the state).
 */
final class KanbanGroupedBoardsTest extends E2eTestCase
{
    private function createDepartment(AppSession $session, string $name): int
    {
        $session->post('/?page=department_new', [
            'action' => 'save_department', 'id' => '0', 'name' => $name, 'description' => 'Grouped board fixture department.',
        ]);
        $row = TestServer::pdo()->prepare('SELECT id FROM departments WHERE name=?');
        $row->execute([$name]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The department fixture row exists.');
        return (int)$id;
    }

    private function createWorkflow(AppSession $session, string $name, int $departmentId): int
    {
        $response = $session->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'id' => '0', 'name' => $name,
            'description' => 'Grouped board fixture workflow.', 'department_id' => (string)$departmentId,
        ]);
        $this->assertSame(302, $response->status, 'The workflow saves. Body: ' . substr($response->body, 0, 400));
        $row = TestServer::pdo()->prepare('SELECT id FROM workflows WHERE name=?');
        $row->execute([$name]);
        return (int)$row->fetchColumn();
    }

    private function createWorkflowStatus(AppSession $session, int $workflowId, string $name): int
    {
        $session->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'create_workflow_status', 'id' => (string)$workflowId, 'name' => $name,
            'color' => '#6c757d', 'is_done' => '',
        ]);
        $row = TestServer::pdo()->prepare('SELECT s.id FROM statuses s JOIN workflow_statuses ws ON ws.status_id=s.id WHERE s.name=? AND ws.workflow_id=?');
        $row->execute([$name, $workflowId]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The created status belongs to the workflow.');
        return (int)$id;
    }

    private function createScopedTask(AppSession $session, string $title, int $workflowId, int $statusId): int
    {
        $session->get('/?page=new');
        $response = $session->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => $title,
            'description' => 'Grouped board fixture.', 'status_id' => (string)$statusId,
            'workflow_id' => (string)$workflowId, 'complexity' => '1', 'priority' => '1',
            'parent_id' => '', 'assignees' => [],
        ]);
        $this->assertSame(302, $response->status, 'The fixture task saves. Body: ' . substr($response->body, 0, 500));
        return (int)TestServer::pdo()->query('SELECT MAX(id) FROM tasks')->fetchColumn();
    }

    /** The rendered group sections: everything after each group marker, in
     * render order. The group header's link rides whatever filters are
     * active (department picks etc.), so the tests slice the body instead
     * of pinning one exact URL shape. */
    private static function groupSections(string $body): array
    {
        $parts = explode('data-tb-kanban-group', $body);
        return array_slice($parts, 1);
    }

    public function test_the_bare_landing_opens_the_first_visible_workflow_deterministically(): void
    {
        $admin = $this->adminSession();
        $g = $this->generalWfId();
        $dev = $this->createDepartment($admin, 'Group Dev');
        $other = $this->createWorkflow($admin, 'Zed flow', $dev);
        $status = $this->createWorkflowStatus($admin, $other, 'ZED');
        $this->createScopedTask($admin, 'Zed task', $other, $status);

        $bare = $admin->get('/?page=kanban');
        $this->assertSame(200, $bare->status, 'The bare landing renders directly.');
        $this->assertNull($bare->header('Location'), 'No redirect rewrites the bare kanban URL.');
        $this->assertTrue($bare->contains('Kanban board · Delivery'), 'The bare landing opens the first picker row (Delivery, the boot bootstrap).');
        $this->assertFalse($bare->contains('Zed task'), 'The default board shows only its own workflow tasks.');
        $this->assertFalse($bare->contains('All statuses (classic board)'), 'The classic entry is retired.');
        $again = $admin->get('/?page=kanban');
        $this->assertTrue($again->contains('Kanban board · Delivery'), 'The default is deterministic - the same board every bare visit opens (the boot bootstrap workflow).');
        $this->assertFalse($again->contains('Kanban board · Zed flow'), 'The default never inherits a previous visit\'s pick.');
    }

    public function test_unscoped_tasks_render_on_no_board_but_stay_on_the_task_list(): void
    {
        $admin = $this->adminSession();
        $g = $this->generalWfId();
        // The unscoped state is retired at CREATE by #52 (the form requires
        // workflow+status+project) - the rows that still carry it are the
        // pre-#52 legacy rows, so the fixture inserts one the way that old
        // data looks: no workflow, no project.
        $pdo = TestServer::pdo();
        $pdo->exec("INSERT INTO tasks(title, description, status_id, complexity, priority, created_by, created_at, updated_at) VALUES('Orphan classic task', 'the pre-#52 legacy shape', 1, 1, 1, 1, 0, 0)");
        $unscopedId = (int)$pdo->lastInsertId();

        $bare = $admin->get('/?page=kanban');
        $this->assertFalse($bare->contains('Orphan classic task'), 'The default board shows only its workflow\'s tasks.');
        $picked = $admin->get('/?page=kanban&workflow=' . $g);
        $this->assertFalse($picked->contains('Orphan classic task'), 'A picked board never renders unscoped tasks.');
        $list = $admin->get('/?page=tasks');
        $this->assertTrue($list->contains('Orphan classic task'), 'The task list still shows the unscoped task (#52 retires the state).');
    }

    public function test_several_workflow_picks_render_labeled_groups_linking_their_own_boards(): void
    {
        $admin = $this->adminSession();
        $dev = $this->createDepartment($admin, 'Group Dev');
        $ops = $this->createDepartment($admin, 'Group Ops');
        $alpha = $this->createWorkflow($admin, 'Alpha flow', $dev);
        $beta = $this->createWorkflow($admin, 'Beta flow', $ops);
        $alphaStatus = $this->createWorkflowStatus($admin, $alpha, 'ALPHA GO');
        $betaStatus = $this->createWorkflowStatus($admin, $beta, 'BETA GO');
        $alphaTask = $this->createScopedTask($admin, 'Alpha task', $alpha, $alphaStatus);
        $betaTask = $this->createScopedTask($admin, 'Beta task', $beta, $betaStatus);

        $board = $admin->get('/?page=kanban&workflow[]=' . $alpha . '&workflow[]=' . $beta);
        $this->assertSame(200, $board->status, 'A valid multi pick renders the grouped board.');
        $this->assertTrue($board->contains('grouped board, one labeled group per workflow'), 'The grouped board announces its shape.');
        $this->assertTrue($board->contains('data-tb-kanban-group'), 'The groups render as labeled groups.');
        // The group headers: one per picked workflow, in the picker's order,
        // each naming the workflow and linking its own board (ids only).
        $sections = self::groupSections($board->body);
        $this->assertCount(2, $sections, 'Exactly one group per picked workflow renders.');
        $this->assertTrue(str_contains($sections[0], 'workflow=' . $alpha . '"'), 'The first group header links Alpha\'s own board (id only).');
        $this->assertTrue(str_contains($sections[0], '>Alpha flow</a>'), 'The first group header names the workflow.');
        $this->assertTrue(str_contains($sections[1], 'workflow=' . $beta . '"'), 'The second group header links Beta\'s own board (id only).');
        $this->assertTrue(str_contains($sections[1], '>Beta flow</a>'), 'The second group header names the workflow.');
        // Each task renders inside its own group with its workflow's columns.
        $this->assertTrue(str_contains($sections[0], 'href="?page=task&id=' . $alphaTask), 'The Alpha task renders inside the Alpha group.');
        $this->assertTrue(str_contains($sections[0], 'ALPHA GO'), 'The Alpha group renders Alpha\'s own column.');
        $this->assertFalse(str_contains($sections[0], 'href="?page=task&id=' . $betaTask), 'The Beta task stays out of the Alpha group.');
        $this->assertTrue(str_contains($sections[1], 'href="?page=task&id=' . $betaTask), 'The Beta task renders inside the Beta group.');
        $this->assertTrue(str_contains($sections[1], 'BETA GO'), 'The Beta group renders Beta\'s own column.');
        $this->assertFalse(str_contains($sections[1], 'ALPHA GO'), 'The Alpha column never renders inside the Beta group.');
        // The single-board announce never renders on a grouped board.
        $this->assertFalse($board->contains('Kanban board · Alpha flow'), 'The grouped board is not a single workflow board.');
        // The filter card carries the whole picked set on its submit (ids,
        // the workflow[] form the multi select posts) - the shape a grouped
        // board link always rides.
        $this->assertTrue($board->contains('name="workflow[]" value="' . $alpha . '"'), 'The filter card carries the first picked id.');
        $this->assertTrue($board->contains('name="workflow[]" value="' . $beta . '"'), 'The filter card carries the second picked id.');
    }

    public function test_a_single_element_array_pick_renders_the_plain_board(): void
    {
        $admin = $this->adminSession();
        $dev = $this->createDepartment($admin, 'Group Dev');
        $solo = $this->createWorkflow($admin, 'Solo flow', $dev);
        $status = $this->createWorkflowStatus($admin, $solo, 'SOLO');
        $this->createScopedTask($admin, 'Solo task', $solo, $status);

        $board = $admin->get('/?page=kanban&workflow[]=' . $solo);
        $this->assertSame(200, $board->status, 'The single-element array pick renders.');
        $this->assertTrue($board->contains('Kanban board · Solo flow'), 'The single-element array renders that plain board.');
        $this->assertTrue($board->contains('workflow board, its own columns and tasks'), 'The plain board announces its scope.');
        $this->assertFalse($board->contains('data-tb-kanban-group'), 'No group chrome renders on a single board.');
        $this->assertTrue($board->contains('Solo task'), 'The board renders its own task.');
    }

    public function test_department_selections_group_the_departments_workflows(): void
    {
        $admin = $this->adminSession();
        $dev = $this->createDepartment($admin, 'Group Dev');
        $ops = $this->createDepartment($admin, 'Group Ops');
        $alpha = $this->createWorkflow($admin, 'Alpha flow', $dev);
        $beta = $this->createWorkflow($admin, 'Beta flow', $ops);
        $alphaStatus = $this->createWorkflowStatus($admin, $alpha, 'ALPHA GO');
        $betaStatus = $this->createWorkflowStatus($admin, $beta, 'BETA GO');
        $alphaTask = $this->createScopedTask($admin, 'Alpha task', $alpha, $alphaStatus);
        $betaTask = $this->createScopedTask($admin, 'Beta task', $beta, $betaStatus);

        // Several departments picked in search: the departments' visible
        // workflows become the groups, each labeled with its department.
        $board = $admin->get('/?page=kanban&department[]=' . $dev . '&department[]=' . $ops);
        $this->assertSame(200, $board->status, 'The multi-department search renders the grouped board.');
        $this->assertTrue($board->contains('data-tb-kanban-group'), 'The department expansion groups by workflow (#48).');
        $this->assertTrue($board->contains('>Alpha flow</a>'), 'The group header names the workflow.');
        $this->assertTrue($board->contains('>Beta flow</a>'), 'The group header names the workflow.');
        // The badge markup pins the LABEL SOURCE: 'Group Dev' alone also
        // matches the filter card's department option, which is how a dead
        // badge flag once slipped through (#50 v2 review finding).
        $this->assertTrue($board->contains('<span class="badge text-bg-info ms-2" title="Department">Group Dev</span>'), 'The department badge rides the group header.');
        $this->assertTrue($board->contains('<span class="badge text-bg-info ms-2" title="Department">Group Ops</span>'), 'The department badge rides the group header.');
        $sections = self::groupSections($board->body);
        $this->assertCount(2, $sections, 'Exactly one group per expanded workflow renders.');
        $this->assertTrue(str_contains($sections[0], 'workflow=' . $alpha . '"'), 'The first group header links Alpha\'s own board.');
        $this->assertTrue(str_contains($sections[1], 'workflow=' . $beta . '"'), 'The second group header links Beta\'s own board.');
        $this->assertTrue(str_contains($sections[0], 'href="?page=task&id=' . $alphaTask), 'The Alpha task renders inside the Alpha group.');
        $this->assertTrue(str_contains($sections[1], 'href="?page=task&id=' . $betaTask), 'The Beta task renders inside the Beta group.');
        // No workflow pick marks the card's workflow select (the groups came
        // from the departments); the multi select still renders.
        $this->assertTrue($board->contains('name="workflow[]" multiple'), 'The workflow multi select still renders.');
    }

    public function test_a_search_saved_from_the_grouped_board_stores_the_whole_pick(): void
    {
        $admin = $this->adminSession();
        $dev = $this->createDepartment($admin, 'Group Dev');
        $alpha = $this->createWorkflow($admin, 'Alpha flow', $dev);
        $beta = $this->createWorkflow($admin, 'Beta flow', $dev);
        $alphaStatus = $this->createWorkflowStatus($admin, $alpha, 'ALPHA GO');
        $betaStatus = $this->createWorkflowStatus($admin, $beta, 'BETA GO');
        $this->createScopedTask($admin, 'Alpha task', $alpha, $alphaStatus);
        $this->createScopedTask($admin, 'Beta task', $beta, $betaStatus);

        $csrf = $admin->csrf();
        $saved = $admin->postWithCsrf('/?page=kanban', [
            'action' => 'save_search', 'save_page' => 'kanban', 'name' => 'Grouped pair',
            'workflow' => [(string)$alpha, (string)$beta],
        ], $csrf);
        $this->assertSame(302, $saved->status, 'The grouped board save redirects to the board. Body: ' . substr($saved->body, 0, 400));
        $row = TestServer::pdo()->query("SELECT query FROM saved_searches WHERE name='Grouped pair'")->fetchColumn();
        $this->assertNotFalse($row, 'The stored row exists.');
        parse_str((string)$row, $stored);
        $this->assertSame([(string)$alpha, (string)$beta], (array)($stored['workflow'] ?? []), 'The stored query carries the WHOLE grouped pick, not the first id (#50).');
        $reopened = $admin->get('/?page=kanban&' . (string)$row);
        $this->assertSame(200, $reopened->status, 'The stored link opens the grouped board.');
        $this->assertTrue($reopened->contains('data-tb-kanban-group'), 'The stored link renders the grouped board.');
        $this->assertTrue($reopened->contains('Alpha task'), 'The stored link renders both groups\' tasks.');
        $this->assertTrue($reopened->contains('Beta task'), 'The stored link renders both groups\' tasks.');
    }
}
