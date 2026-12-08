<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\HttpResponse;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #99 T10: the "My tasks" menu link and the assign-queue size on the
 * Administration page.
 *
 * The Board menu gains the My tasks entry: it opens the standing task list
 * narrowed to the signed-in user's own open work through the ?mine=1 request
 * key - assigned to them, not archived (the list's standing base where) and
 * not in a completion status, the exact open-work set user_active_load()
 * counts. The narrowing rides every surface the other list filters ride: the
 * quick search form, the bulk form's return, the sort and pagination links and
 * the saved-search whitelist. The strictness is the scheduled=1 contract: only
 * the exact scalar '1' filters, a crafted mine[]=1 or mine=0 is simply no
 * filter. The Administration hub shows the assign-queue size - the tasks
 * waiting in assign_queue for a free worker right now (the T5 engine's
 * holding area) - behind the same is_admin() gate the page already keeps.
 */
final class MyTasksMenuAndQueueSizeTest extends E2eTestCase
{
    /** Creates a regular user through the real Users form and logs them in. */
    private function createRegularUser(AppSession $admin, string $username): int
    {
        $admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => $username,
            'display_name' => ucfirst($username) . ' Name',
            'password' => $username . 'Pass12345',
            'role' => 'user',
        ]);
        return (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='" . $username . "'")->fetchColumn();
    }

    /** Creates a task assigned to one user, optionally moved to a status after. */
    private function assignedTask(AppSession $actor, string $title, int $assigneeId, ?int $statusId = null): int
    {
        $id = $actor->createTask($title, ['assignees' => [$assigneeId]]);
        if ($statusId !== null) {
            $response = $actor->post('/?page=edit&id=' . $id, [
                'action' => 'save_task',
                'id' => (string)$id,
                'title' => $title,
                'description' => 'Created by the test suite',
                'status_id' => (string)$statusId,
                'workflow_id' => (string)$this->generalWfId(),
                'parent_id' => '',
                'assignees' => [$assigneeId],
            ]);
            $this->assertSame(302, $response->status, 'Moving the task to the status should redirect back to the task page.');
        }
        return $id;
    }

    public function test_the_board_menu_offers_my_tasks_with_the_mine_link(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=tasks');
        $this->assertSame(200, $page->status);
        // The new Board entry carries the narrowing key on its link, and it is
        // the only menu entry that opens a filtered view instead of a bare route.
        $this->assertSame(1, substr_count($page->body, '<a class="dropdown-item" href="?page=tasks&amp;mine=1">My tasks</a>'), 'The Board menu must list exactly one My tasks entry with the mine=1 link.');
        // The plain Tasks entry stays bare - the two views must stay distinct.
        $this->assertTrue($page->contains('<a class="dropdown-item" href="?page=tasks">Tasks</a>'), 'The plain Tasks entry stays its bare route.');
        $this->assertFalse($page->contains('href="?page=my_tasks'), 'My tasks is not a route of its own - no bare ?page=my_tasks link may render.');
    }

    public function test_the_my_tasks_view_shows_only_my_open_tasks(): void
    {
        $admin = $this->adminSession();
        $noraId = $this->createRegularUser($admin, 'nora');
        $olafId = $this->createRegularUser($admin, 'olaf');
        $nora = new AppSession('nora', 'noraPass12345');

        $mine = $this->assignedTask($nora, 'Nora open duty', $noraId);
        $olafs = $this->assignedTask($admin, 'Olaf open duty', $olafId);
        $nobodys = $nora->createTask('Unassigned open duty');
        $done = $this->assignedTask($nora, 'Nora finished duty', $noraId, $this->doneStatusId());

        $view = $nora->get('/?page=tasks&mine=1');
        $this->assertSame(200, $view->status);
        $this->assertTrue($view->contains('#' . $mine . ' · Nora open duty'), 'My own open task shows on the My tasks view.');
        $this->assertFalse($view->contains('#' . $olafs . ' · Olaf open duty'), 'Another user\'s task never shows on my view.');
        $this->assertFalse($view->contains('#' . $nobodys . ' · Unassigned open duty'), 'An unassigned task never shows on my view.');
        $this->assertFalse($view->contains('#' . $done . ' · Nora finished duty'), 'My task in a completion status is not open work.');
        // The list header's own counter agrees with the rows.
        $this->assertTrue($view->contains('<div class="muted">1 task</div>'), 'The header counter counts exactly the one open task of mine.');
    }

    public function test_the_plain_list_stays_unfiltered(): void
    {
        $admin = $this->adminSession();
        $noraId = $this->createRegularUser($admin, 'nora');
        $olafId = $this->createRegularUser($admin, 'olaf');
        $nora = new AppSession('nora', 'noraPass12345');

        $mine = $this->assignedTask($nora, 'Nora plain duty', $noraId);
        $olafs = $this->assignedTask($admin, 'Olaf plain duty', $olafId);

        $plain = $nora->get('/?page=tasks');
        $this->assertSame(200, $plain->status);
        $this->assertTrue($plain->contains('#' . $mine . ' · Nora plain duty'), 'The plain list shows my task.');
        $this->assertTrue($plain->contains('#' . $olafs . ' · Olaf plain duty'), 'The plain list shows the other user\'s task too.');
    }

    public function test_crafted_mine_shapes_are_no_filter(): void
    {
        $admin = $this->adminSession();
        $noraId = $this->createRegularUser($admin, 'nora');
        $olafId = $this->createRegularUser($admin, 'olaf');
        $nora = new AppSession('nora', 'noraPass12345');

        $mine = $this->assignedTask($nora, 'Nora shaped duty', $noraId);
        $olafs = $this->assignedTask($admin, 'Olaf shaped duty', $olafId);

        // Only the exact scalar '1' filters - the scheduled=1 strictness.
        foreach (['?page=tasks&mine[]=1', '?page=tasks&mine=0', '?page=tasks&mine=2'] as $url) {
            $page = $nora->get($url);
            $this->assertSame(200, $page->status);
            $this->assertTrue($page->contains('#' . $olafs . ' · Olaf shaped duty'), 'A crafted mine value must not filter (' . $url . ').');
        }
        // The exact '1' still does.
        $filtered = $nora->get('/?page=tasks&mine=1');
        $this->assertFalse($filtered->contains('#' . $olafs . ' · Olaf shaped duty'), 'The exact mine=1 filters.');
    }

    public function test_the_narrowing_rides_the_search_form_the_bulk_form_and_the_sort_links(): void
    {
        $admin = $this->adminSession();
        $noraId = $this->createRegularUser($admin, 'nora');
        $nora = new AppSession('nora', 'noraPass12345');
        $this->assignedTask($nora, 'Nora riding duty', $noraId);

        $view = $nora->get('/?page=tasks&mine=1');
        $this->assertSame(200, $view->status);
        // The quick search form, the saved-search form and the bulk form each
        // carry the scalar (the three forms the list renders).
        $this->assertSame(3, substr_count($view->body, '<input type="hidden" name="mine" value="1">'), 'The quick search, saved-search and bulk forms must all carry the mine scalar.');
        // The sort links rebuild with the narrowing kept (the hrefs are
        // HTML-escaped, so the separator rides as &amp;).
        $this->assertTrue($view->contains('mine=1&amp;sort='), 'The generated sort links must keep the mine filter.');
    }

    public function test_the_administration_page_shows_the_queue_count(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=admin');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('<h2 class="h5">Assign queue</h2>'), 'The Administration hub carries the queue card.');
        $this->assertTrue($page->contains('<span class="badge text-bg-primary fs-6">0 tasks queued</span>'), 'The empty queue counts 0.');

        // Queue a real task: a row in assign_queue, the T5 engine's holding area.
        $taskId = $admin->createTask('Queued queue size probe');
        TestServer::pdo()->prepare('INSERT INTO assign_queue(task_id) VALUES(?)')->execute([$taskId]);
        $page = $admin->get('/?page=admin');
        $this->assertTrue($page->contains('<span class="badge text-bg-primary fs-6">1 task queued</span>'), 'One queued task shows as 1.');
    }

    public function test_the_queue_card_stays_admin_only(): void
    {
        $admin = $this->adminSession();
        $this->createRegularUser($admin, 'nora');
        $nora = new AppSession('nora', 'noraPass12345');
        // ?page=admin keeps its pre-#42 fall-through to the task list for a
        // non-admin - and the task list carries no queue card.
        $page = $nora->get('/?page=admin');
        $this->assertSame(200, $page->status);
        $this->assertFalse($page->contains('Assign queue'), 'The queue card never renders for a non-admin.');
    }

    private function doneStatusId(): int
    {
        return (int)TestServer::pdo()->query('SELECT id FROM statuses WHERE is_done=1 ORDER BY id LIMIT 1')->fetchColumn();
    }
}
