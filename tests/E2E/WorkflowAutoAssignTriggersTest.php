<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #99 T6: the auto-assign triggers. auto_assign_task is called on every
 * path that leaves a task unassigned in a pool status or changes its status -
 * the full task save (create and edit), the quick card's combined save, the
 * dedicated assignees editor, the status editor, the kanban drop's status
 * move, the bulk project move (the shipped bulk set's one live-task surface:
 * archive parks the task behind the engine's archived skip, delete removes
 * the row) and the scheduler reopen. The engine's own skip rules self-guard
 * the already-assigned, archived and completion-status cases, so those paths
 * stay silent no-ops. Every pin drives the real POST (or the real cron GET)
 * against the suite-booted app and reads the assignment state back from the
 * same SQLite file.
 *
 * Task #156 bends exactly one shape: an edit-path save that CLEARS a
 * non-empty roster (the full edit form, the quick card, the dedicated
 * assignees editor on every surface it serves) is a deliberate unassignment
 * - "leave nobody" must stick, so the engine stays out of that save and the
 * pending queue row dies with the removal. Saves that keep or land on an
 * already-empty roster (no removal), creates, status moves, bulk moves and
 * the scheduler reopen keep feeding the engine like any other vacancy.
 */
final class WorkflowAutoAssignTriggersTest extends E2eTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->adminSession();
    }

    /** The bootstrap start status (TODO) - the default create target. */
    private function startStatusId(): int
    {
        return (int)TestServer::pdo()->query('SELECT id FROM statuses WHERE is_default_start=1')->fetchColumn();
    }

    /** The bootstrap IN PROGRESS status (is_done=0, not the create default). */
    private function progressStatusId(): int
    {
        return (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='IN PROGRESS'")->fetchColumn();
    }

    private function createUser(string $username, string $display): int
    {
        $this->admin->post('/?page=admin', [
            'action' => 'add_user', 'username' => $username,
            'display_name' => $display, 'password' => 'WorkerPass12345', 'role' => 'user',
        ]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='" . $username . "'")->fetchColumn();
        $this->assertGreaterThan(0, $id, 'The test user was created.');
        return $id;
    }

    private function seedPool(int $statusId, int ...$userIds): void
    {
        $st = TestServer::pdo()->prepare('INSERT INTO status_workers(status_id,user_id) VALUES(?,?)');
        foreach ($userIds as $uid) $st->execute([$statusId, $uid]);
    }

    /** One extra active task on the user - the load reaches the default cap (1). */
    private function fillLoad(int $userId): void
    {
        $this->admin->createTask('Load filler for ' . $userId, ['assignees' => [(string)$userId]]);
    }

    private function assigneeIds(int $taskId): array
    {
        $st = TestServer::pdo()->prepare('SELECT user_id FROM task_assignees WHERE task_id=? ORDER BY user_id');
        $st->execute([$taskId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** The engine's own history rows on the task, in write order. */
    private function autoAssignEvents(int $taskId): array
    {
        $st = TestServer::pdo()->prepare("SELECT event FROM task_history WHERE task_id=? AND (event LIKE 'Auto-assigned to %' OR event='Queued for assignment') ORDER BY id");
        $st->execute([$taskId]);
        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    private function queuedRows(int $taskId): int
    {
        $st = TestServer::pdo()->prepare('SELECT COUNT(*) FROM assign_queue WHERE task_id=?');
        $st->execute([$taskId]);
        return (int)$st->fetchColumn();
    }

    private function statusOf(int $taskId): int
    {
        return (int)TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $taskId)->fetchColumn();
    }

    public function test_a_create_that_lands_unassigned_in_a_pool_status_is_auto_assigned(): void
    {
        $w1 = $this->createUser('worker1', 'Worker One');
        $this->seedPool($this->startStatusId(), $w1);

        $taskId = $this->admin->createTask('Create trigger');

        $this->assertSame([$w1], $this->assigneeIds($taskId), 'The unassigned create is auto-assigned to the pool worker.');
        $this->assertSame(['Auto-assigned to Worker One'], $this->autoAssignEvents($taskId), 'The engine writes its announcement once.');
        $this->assertSame(0, $this->queuedRows($taskId), 'A served task carries no queue row.');
    }

    public function test_an_edit_save_that_clears_the_roster_leaves_the_task_unassigned(): void
    {
        $w1 = $this->createUser('worker1', 'Worker One');
        $w2 = $this->createUser('worker2', 'Worker Two');
        $this->seedPool($this->startStatusId(), $w1, $w2);
        $taskId = $this->admin->createTask('Edit unassign', ['assignees' => [(string)$w1]]);
        $this->fillLoad($w1);

        // The edit form posts the roster: an absent key is the empty roster.
        // #156: the removal is deliberate ("leave nobody") - the task must end
        // up unassigned, with no engine assignment and no queue row behind it.
        $response = $this->admin->post('/?page=task&id=' . $taskId, [
            'action' => 'save_task', 'id' => (string)$taskId,
            'title' => 'Edit unassign', 'description' => 'Unassigned by the edit save.',
        ]);
        $this->assertSame(302, $response->status, 'The edit save redirects.');

        $this->assertSame([], $this->assigneeIds($taskId), 'The cleared roster stays empty - the engine did not refill it.');
        $this->assertSame([], $this->autoAssignEvents($taskId), 'The engine stayed out of the removal save.');
        $this->assertSame(0, $this->queuedRows($taskId), 'No queue row rides behind the removal.');
    }

    public function test_the_quick_card_save_clearing_the_roster_leaves_the_task_unassigned(): void
    {
        $w1 = $this->createUser('worker1', 'Worker One');
        $w2 = $this->createUser('worker2', 'Worker Two');
        $this->seedPool($this->startStatusId(), $w1, $w2);
        $taskId = $this->admin->createTask('Quick unassign', ['assignees' => [(string)$w1]]);
        $this->fillLoad($w1);

        // The quick card posts status_id with an empty roster multi-select
        // (an empty select submits no assignees key at all). #156: the clear
        // is the deliberate unassignment - no engine refill, no queue row.
        $response = $this->admin->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => (string)$this->startStatusId(),
        ]);
        $this->assertSame(302, $response->status, 'The quick save redirects.');

        $this->assertSame([], $this->assigneeIds($taskId), 'The cleared roster stays empty.');
        $this->assertSame([], $this->autoAssignEvents($taskId), 'The engine stayed out of the removal save.');
        $this->assertSame(0, $this->queuedRows($taskId), 'No queue row rides behind the removal.');
    }

    public function test_the_assignees_editor_clear_is_a_deliberate_unassignment(): void
    {
        $w1 = $this->createUser('worker1', 'Worker One');
        $w2 = $this->createUser('worker2', 'Worker Two');
        $this->seedPool($this->startStatusId(), $w1, $w2);
        $taskId = $this->admin->createTask('Editor unassign', ['assignees' => [(string)$w1]]);
        $this->fillLoad($w1);

        // The #297 editor posts the picked roster: an absent key clears it.
        // #156: the editor serves the task view, the task list AND the kanban
        // cards - every one of those removals must stick the same way.
        $response = $this->admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_assignees', 'id' => (string)$taskId,
        ]);
        $this->assertSame(302, $response->status, 'The roster save redirects.');

        $this->assertSame([], $this->assigneeIds($taskId), 'The cleared roster stays empty - no engine refill.');
        $this->assertSame([], $this->autoAssignEvents($taskId), 'The engine stayed out of the removal save.');
        $this->assertSame(0, $this->queuedRows($taskId), 'No queue row rides behind the removal.');
    }

    public function test_a_save_that_lands_on_an_already_empty_roster_still_feeds_the_engine(): void
    {
        $w1 = $this->createUser('worker1', 'Worker One');
        // #147: scope everyone out of the start status - the unassigned create
        // queues instead of auto-assigning, so the save below starts from a
        // roster that was already empty BEFORE it was posted.
        $this->scopeAllUsersOutOf($this->startStatusId());
        $taskId = $this->admin->createTask('Vacancy save');
        $this->assertSame([], $this->assigneeIds($taskId), 'The task starts unassigned.');
        $this->assertSame(1, $this->queuedRows($taskId), 'The create queued it - nobody was free.');

        // A worker frees up, then the creator edits the title: the posted
        // roster is empty, but NO removal happened (it was empty before). The
        // engine keeps serving that vacancy exactly like any other.
        $this->seedPool($this->startStatusId(), $w1);
        $response = $this->admin->post('/?page=task&id=' . $taskId, [
            'action' => 'save_task', 'id' => (string)$taskId,
            'title' => 'Vacancy save, renamed', 'description' => 'No removal - the roster was already empty.',
        ]);
        $this->assertSame(302, $response->status, 'The edit save redirects.');

        $this->assertSame([$w1], $this->assigneeIds($taskId), 'The no-removal save still hands the vacancy to the engine.');
        $this->assertSame(['Queued for assignment', 'Auto-assigned to Worker One'], $this->autoAssignEvents($taskId));
        $this->assertSame(0, $this->queuedRows($taskId), 'The engine assignment served the queue row.');
    }

    public function test_a_removal_save_drops_a_pending_queue_row(): void
    {
        $w1 = $this->createUser('worker1', 'Worker One');
        // Everyone scoped out + nobody free: the create queues the task.
        $this->scopeAllUsersOutOf($this->startStatusId());
        $taskId = $this->admin->createTask('Queued then cleared');
        $this->assertSame(1, $this->queuedRows($taskId), 'The task waits in the queue.');

        // A manual assignment does not touch the queue (only the engine
        // assignment serves rows), so the pending row rides behind the roster.
        $this->admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_assignees', 'id' => (string)$taskId, 'assignees' => [(string)$w1],
        ]);
        $this->assertSame([$w1], $this->assigneeIds($taskId), 'The manual assignment landed.');
        $this->assertSame(1, $this->queuedRows($taskId), 'The queue row is still pending behind the manual roster.');

        // #156: the removal save must also kill the pending queue row - the
        // deliberate unassignment is final, the scheduler may not resurrect it.
        $this->admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_assignees', 'id' => (string)$taskId,
        ]);
        $this->assertSame([], $this->assigneeIds($taskId), 'The removal sticks.');
        $this->assertSame(0, $this->queuedRows($taskId), 'The pending queue row died with the removal.');
        $this->assertSame(['Queued for assignment'], $this->autoAssignEvents($taskId), 'Only the create\'s queue announcement stands - no assignment row around the manual pair of saves.');
    }

    public function test_a_replacement_roster_that_never_empties_stays_engine_silent(): void
    {
        $w1 = $this->createUser('worker1', 'Worker One');
        $w2 = $this->createUser('worker2', 'Worker Two');
        $this->seedPool($this->startStatusId(), $w1, $w2);
        $taskId = $this->admin->createTask('Roster swap', ['assignees' => [(string)$w1]]);

        // #156 boundary: a save that REPLACES the roster without emptying it
        // is no removal - the engine is irrelevant anyway (the task stays
        // assigned), and no clear semantics may leak into this shape.
        $response = $this->admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_assignees', 'id' => (string)$taskId, 'assignees' => [(string)$w2],
        ]);
        $this->assertSame(302, $response->status, 'The roster save redirects.');

        $this->assertSame([$w2], $this->assigneeIds($taskId), 'The replacement roster landed.');
        $this->assertSame([], $this->autoAssignEvents($taskId), 'The engine stayed silent - the task was never unassigned.');
        $this->assertSame(0, $this->queuedRows($taskId));
    }

    public function test_a_status_move_into_a_pool_status_picks_a_worker(): void
    {
        $w1 = $this->createUser('worker1', 'Worker One');
        $this->seedPool($this->progressStatusId(), $w1);
        // #147: the start status resolves an AUTO pool - scope everyone out
        // of it, so the unassigned create waits in the queue instead of
        // auto-assigning, and the move into the pooled status feeds the engine.
        $this->scopeAllUsersOutOf($this->startStatusId());
        $taskId = $this->admin->createTask('Status move', ['status_id' => (string)$this->startStatusId()]);
        $this->assertSame([], $this->assigneeIds($taskId), 'The task starts unassigned outside the pool.');

        $response = $this->admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_status', 'id' => (string)$taskId,
            'status_id' => (string)$this->progressStatusId(),
        ]);
        $this->assertSame(302, $response->status, 'The status save redirects.');

        $this->assertSame($this->progressStatusId(), $this->statusOf($taskId));
        $this->assertSame([$w1], $this->assigneeIds($taskId), 'Parking the task in the pool status hands it to the engine.');
        // #147: the create's resolved-empty pool queued the task first - its
        // announcement precedes the engine's assignment row, and the queue
        // row is served (deleted) by the same assignment.
        $this->assertSame(['Queued for assignment', 'Auto-assigned to Worker One'], $this->autoAssignEvents($taskId));
    }

    public function test_the_kanban_drop_status_move_picks_a_worker_and_a_reorder_only_drop_stays_silent(): void
    {
        $w1 = $this->createUser('worker1', 'Worker One');
        $this->seedPool($this->progressStatusId(), $w1);
        // #147: scope everyone out of the start status - the unassigned
        // create queues instead of auto-assigning.
        $this->scopeAllUsersOutOf($this->startStatusId());
        $taskId = $this->admin->createTask('Drop trigger', ['status_id' => (string)$this->startStatusId()]);

        $response = $this->admin->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'id' => (string)$taskId,
            'status_id' => (string)$this->progressStatusId(), 'order' => [(string)$taskId],
        ]);
        $this->assertSame(302, $response->status, 'The no-JS drop redirects.');
        $this->assertSame([$w1], $this->assigneeIds($taskId), 'The drop into the pool column is engine fodder.');
        // #147: the create's queue announcement rides before the assignment.
        $this->assertSame(2, count($this->autoAssignEvents($taskId)));

        // A reorder-only drop (same status) never calls the engine again.
        $this->admin->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'id' => (string)$taskId,
            'status_id' => (string)$this->progressStatusId(), 'order' => [(string)$taskId],
        ]);
        $this->assertSame(2, count($this->autoAssignEvents($taskId)), 'The reorder-only drop wrote no engine row.');
        $this->assertSame([$w1], $this->assigneeIds($taskId));
    }

    public function test_the_bulk_project_move_feeds_unassigned_pool_tasks_to_the_engine_and_assigned_ones_stay_silent(): void
    {
        $w1 = $this->createUser('worker1', 'Worker One');
        $w2 = $this->createUser('worker2', 'Worker Two');
        // The pool is seeded after the creates: a pool seeded earlier would
        // auto-assign the unassigned task on its own create trigger. #147:
        // even without explicit rows the AUTO pool would - scope everyone out
        // of the start status, so the unassigned fodder waits in the queue.
        $this->scopeAllUsersOutOf($this->startStatusId());
        $unassignedId = $this->admin->createTask('Bulk fodder');
        $assignedId = $this->admin->createTask('Bulk assigned', ['assignees' => [(string)$w1]]);
        $this->fillLoad($w1);
        $this->seedPool($this->startStatusId(), $w1, $w2);

        $response = $this->admin->post('/?page=project', [
            'action' => 'save_project', 'id' => '0',
            'name' => 'Bulk target', 'description' => 'The bulk move target.',
            'status_id' => (string)$this->startStatusId(),
        ]);
        $this->assertSame(302, $response->status, 'The project is created.');
        $projectId = (int)TestServer::pdo()->query("SELECT id FROM projects WHERE name='Bulk target'")->fetchColumn();

        $board = $this->admin->get('/?page=tasks');
        $this->admin->post('/?page=tasks', [
            'action' => 'bulk_move_tasks',
            'task_ids' => [(string)$unassignedId, (string)$assignedId],
            'project_id' => (string)$projectId,
        ]);

        $this->assertSame([$w2], $this->assigneeIds($unassignedId), 'The bulk path left the task unassigned in a pool status - the engine picked the free worker.');
        // #147: the create's queue announcement precedes the assignment row.
        $this->assertSame(['Queued for assignment', 'Auto-assigned to Worker Two'], $this->autoAssignEvents($unassignedId));
        $this->assertSame([$w1], $this->assigneeIds($assignedId), 'The assigned bulk move keeps its roster.');
        $this->assertSame([], $this->autoAssignEvents($assignedId), 'The assigned bulk move is a silent no-op.');
    }

    public function test_the_scheduler_reopen_hands_the_reopened_task_to_the_engine(): void
    {
        $w1 = $this->createUser('worker1', 'Worker One');
        $w2 = $this->createUser('worker2', 'Worker Two');
        $this->seedPool($this->progressStatusId(), $w1, $w2);
        // #147: scope everyone out of the start status - the scheduled
        // fixtures wait in the queue unassigned instead of auto-assigning.
        $this->scopeAllUsersOutOf($this->startStatusId());

        // Two scheduled tasks: one reopens unassigned (the engine's fodder),
        // one re-applies its schedule assignees (the engine stays silent).
        $openResponse = $this->admin->post('/?page=new', [
            'action' => 'save_task', 'id' => '0',
            'title' => 'Cron fodder', 'description' => 'Reopens unassigned.',
            'schedule_period' => 'daily', 'schedule_status_id' => (string)$this->progressStatusId(),
        ]);
        $this->assertSame(302, $openResponse->status, 'The scheduled task is created.');
        preg_match('/page=task&id=(\d+)/', (string)$openResponse->header('location'), $m);
        $openId = (int)$m[1];

        $keptResponse = $this->admin->post('/?page=new', [
            'action' => 'save_task', 'id' => '0',
            'title' => 'Cron keeps assignee', 'description' => 'Reopens with its schedule assignees.',
            'schedule_period' => 'daily', 'schedule_status_id' => (string)$this->progressStatusId(),
            'schedule_assignees' => [(string)$w2],
        ]);
        preg_match('/page=task&id=(\d+)/', (string)$keptResponse->header('location'), $m);
        $keptId = (int)$m[1];

        $st = TestServer::pdo()->prepare('UPDATE tasks SET updated_at=? WHERE id IN (?,?)');
        $st->execute([time() - 100000, $openId, $keptId]);

        $cron = $this->session->get('/?page=cronjob&token=tb-e2e-cron-token');
        $this->assertSame(200, $cron->status);
        $this->assertStringContainsString('Auto-scheduler reopened 2 task(s)', $cron->body, 'The cron reopened both tasks.');

        $this->assertSame($this->progressStatusId(), $this->statusOf($openId), 'The reopen applied the scheduled status.');
        $this->assertSame([$w1], $this->assigneeIds($openId), 'The reopened unassigned task is auto-assigned.');
        // #147: the create's queue announcement precedes the reopen's assignment.
        $this->assertSame(['Queued for assignment', 'Auto-assigned to Worker One'], $this->autoAssignEvents($openId), 'The engine row rides the reopen.');
        $this->assertSame([$w2], $this->assigneeIds($keptId), 'The re-applied schedule assignees keep the task assigned.');
        // #147: only the create's queue announcement stands - the engine skips the re-applied assignee.
        $this->assertSame(['Queued for assignment'], $this->autoAssignEvents($keptId), 'The engine skips the re-applied assignee.');
    }

    public function test_an_assigned_task_moving_between_pool_statuses_stays_silent(): void
    {
        $w1 = $this->createUser('worker1', 'Worker One');
        $w2 = $this->createUser('worker2', 'Worker Two');
        $this->seedPool($this->startStatusId(), $w1, $w2);
        $this->seedPool($this->progressStatusId(), $w1, $w2);
        $taskId = $this->admin->createTask('Assigned mover', ['assignees' => [(string)$w1]]);

        $this->admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_status', 'id' => (string)$taskId,
            'status_id' => (string)$this->progressStatusId(),
        ]);

        $this->assertSame([$w1], $this->assigneeIds($taskId), 'The roster is untouched.');
        $this->assertSame([], $this->autoAssignEvents($taskId), 'The engine self-skips the assigned task.');
        $this->assertSame(0, $this->queuedRows($taskId));
    }

    public function test_nobody_free_queues_once_per_task_across_trigger_paths(): void
    {
        $w1 = $this->createUser('worker1', 'Worker One');
        $this->fillLoad($w1);
        // #156: the roster-clear saves no longer feed the engine, so the
        // queue-once contract rides the still-live triggers: the create (the
        // task lands unassigned with nobody free) and the bulk move.
        $this->seedPool($this->startStatusId(), $w1);
        $taskId = $this->admin->createTask('Queue once');
        $this->assertSame([], $this->assigneeIds($taskId), 'Nobody was free at create time.');

        $response = $this->admin->post('/?page=project', [
            'action' => 'save_project', 'id' => '0',
            'name' => 'Queue target', 'description' => 'The second bulk target.',
            'status_id' => (string)$this->startStatusId(),
        ]);
        $projectId = (int)TestServer::pdo()->query("SELECT id FROM projects WHERE name='Queue target'")->fetchColumn();

        // First trigger: the create - nobody free, the task queues.
        $this->assertSame(['Queued for assignment'], $this->autoAssignEvents($taskId), 'Queued once, announced once.');
        $this->assertSame(1, $this->queuedRows($taskId));

        // Second trigger: the bulk move calls the engine again - the queue row
        // exists, so the repeat call stays silent.
        $this->admin->post('/?page=tasks', [
            'action' => 'bulk_move_tasks', 'task_ids' => [(string)$taskId], 'project_id' => (string)$projectId,
        ]);
        $this->assertSame(['Queued for assignment'], $this->autoAssignEvents($taskId), 'No duplicate announcement.');
        $this->assertSame(1, $this->queuedRows($taskId), 'The queue holds one row per task.');
        $this->assertSame([], $this->assigneeIds($taskId), 'Nobody was assigned - the task waits in the queue.');
    }
}
