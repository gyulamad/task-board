<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;

/**
 * Task #265: the kanban card meta line rendered a stray PHP close tag after
 * the last meta segment (project name, parent or schedule badge - and even on
 * a bare card, since the stray sits after the last endif). The typo rode in
 * with the #251 card-badge markup: the template closed the schedule endif and
 * then emitted a literal ' ? ' + ' > ' pair before the closing </div>, so
 * every card printed the characters the board user reported. (This docblock
 * spells the pair out instead of writing it verbatim - a literal close tag
 * inside a PHP comment ends PHP mode, the very hazard this ticket is about.)
 * The fix removes the stray close tag; the pin here is page-level - a board
 * with a project card, a scheduled card and a bare card must not contain the
 * characters anywhere, while the legitimate meta segments render exactly as
 * before. (The schedule badge itself stays pinned by TaskScheduleFilterTest -
 * that file belongs to the open #251 ticket, so this pin lives in its own
 * file to keep the tickets' patches disjoint.)
 */
final class KanbanCardMarkupTest extends E2eTestCase
{
    private function createProject(AppSession $session, string $name): int
    {
        $session->get('/?page=project_new');
        $response = $session->post('/?page=project_new', [
            'action' => 'save_project', 'id' => '0', 'name' => $name,
            'description' => 'Created by the test suite', 'status_id' => '1', 'assignees' => [],
        ]);
        if (!preg_match('/page=project&id=(\d+)/', (string)$response->header('location'), $m)) {
            throw new \RuntimeException('Project creation did not redirect to the project page.');
        }
        return (int)$m[1];
    }

    public function test_the_kanban_card_meta_renders_no_stray_close_tag(): void
    {
        $admin = $this->adminSession();
        $projectId = $this->createProject($admin, 'Markup project');
        $inProject = $admin->createTask('Project card task', ['workflow_id' => $this->generalWfId()]);
        $admin->get('/?page=edit&id=' . $inProject);
        $admin->post('/?page=edit&id=' . $inProject, [
            'action' => 'save_task', 'id' => (string)$inProject, 'title' => 'Project card task',
            'description' => 'Created by the test suite', 'status_id' => '1',
            'workflow_id' => (string)$this->generalWfId(),
            'parent_id' => '', 'project_id' => (string)$projectId, 'assignees' => [],
        ]);
        $scheduled = $admin->createTask('Scheduled card task', ['workflow_id' => $this->generalWfId()]);
        $admin->post('/?page=edit&id=' . $scheduled, [
            'action' => 'save_task', 'id' => (string)$scheduled, 'title' => 'Scheduled card task',
            'description' => 'Created by the test suite', 'status_id' => '1',
            'workflow_id' => (string)$this->generalWfId(),
            'parent_id' => '', 'schedule_period' => 'daily', 'schedule_status_id' => '',
            'schedule_assignees' => [], 'assignees' => [],
        ]);
        $bare = $admin->createTask('Bare card task', ['workflow_id' => $this->generalWfId()]);

        $board = $admin->get('/?page=kanban');
        $this->assertSame(200, $board->status);
        // The legitimate segments render exactly as before: the project link,
        // the schedule badge, the bare card's Unassigned line.
        $this->assertTrue($board->contains(' · <a href="?page=project&id=' . $projectId . '">#' . $projectId . ' · Markup project</a>'), 'The project segment renders.');
        $this->assertTrue($board->contains('<span class="badge text-bg-info" title="Auto-reopen schedule">Daily</span>'), 'The schedule badge renders.');
        $this->assertTrue($board->contains('#' . $bare . ' · Bare card task'), 'The bare card renders.');
        // The report's stray: no PHP close tag anywhere on the board - not
        // after the project name, not after the schedule badge, not on the
        // bare card. The needle is built by concatenation: a literal close
        // tag inside this test's own string would end PHP mode mid-file.
        $stray = '?' . '>';
        $this->assertStringNotContainsString($stray, $board->body, 'The kanban board must not render a stray PHP close tag.');
    }
}
