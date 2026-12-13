<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #99 T11: the end-to-end pool test - the MVP checklist driven through
 * the REAL surfaces, no direct table writes for the behaviour under test:
 *
 *   - the admin configures the finish options and the worker pool on the
 *     status edit UI (T3's actions) and the worker caps on the user edit UI
 *     (T4's field);
 *   - three tasks created in the pooled status leave the save-path trigger
 *     (T6) with two assigned and one queued;
 *   - a worker finishes through the task view's finish card (T8) posting the
 *     real backend (T7): the freed capacity serves the queued task;
 *   - the "Needs feedback" path saves the comment, moves the status and
 *     hands the task to its creator;
 *   - the cron call (T9) processes the queue after the reopen step and its
 *     output line carries the assigned/queued counts.
 */
final class WorkflowPoolE2eTest extends E2eTestCase
{
    private int $adminId;
    private int $w1;
    private int $w2;
    private AppSession $w1Session;
    private AppSession $w2Session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->adminSession();
        $this->adminId = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='admin'")->fetchColumn();
        $this->w1 = $this->createUser('poolone', 'Pool One', 'poolonePass12345');
        $this->w2 = $this->createUser('pooltwo', 'Pool Two', 'pooltwoPass12345');
        $this->w1Session = new AppSession('poolone', 'poolonePass12345');
        $this->w2Session = new AppSession('pooltwo', 'pooltwoPass12345');
        // The pool: status 1 (the seeded TODO) carries two finish options and
        // the two-worker pool - configured through the REAL admin surfaces.
        $this->addOutcomeViaUi(1, 'Done', 2, 'unassign', false);
        $this->addOutcomeViaUi(1, 'Needs feedback', 2, 'creator', true);
        $this->setWorkersViaUi(1, [$this->w1, $this->w2]);
    }

    private function createUser(string $username, string $display, string $password): int
    {
        $this->admin->post('/?page=admin', [
            'action' => 'add_user', 'username' => $username,
            'display_name' => $display, 'password' => $password, 'role' => 'user',
        ]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='" . $username . "'")->fetchColumn();
        $this->assertGreaterThan(0, $id, 'The test user was created.');
        return $id;
    }

    /** T3's add-status-outcome action on the status edit UI. */
    private function addOutcomeViaUi(int $statusId, string $label, ?int $nextStatusId, string $mode, bool $requireComment): void
    {
        $r = $this->admin->post('/?page=status_edit&id=' . $statusId, [
            'action' => 'add_status_outcome', 'id' => (string)$statusId,
            'label' => $label, 'next_status_id' => $nextStatusId !== null ? (string)$nextStatusId : '',
            'assign_mode' => $mode, 'require_comment' => $requireComment ? '1' : '', 'sort_order' => '0',
        ]);
        $this->assertSame(302, $r->status, 'The finish option "' . $label . '" saved through the status edit UI.');
    }

    /** T3's worker-pool save on the status edit UI. */
    private function setWorkersViaUi(int $statusId, array $userIds): void
    {
        $r = $this->admin->post('/?page=status_edit&id=' . $statusId, [
            'action' => 'save_status_workers', 'id' => (string)$statusId,
            'workers' => array_map('strval', $userIds),
        ]);
        $this->assertSame(302, $r->status, 'The worker pool saved through the status edit UI.');
    }

    /** T4's user edit form - raises the account's active-task cap. */
    private function setMaxActiveTasksViaUi(int $userId, int $cap, string $username, string $display): void
    {
        $r = $this->admin->post('/?page=user&id=' . $userId, [
            'action' => 'edit_user', 'id' => (string)$userId,
            'username' => $username, 'display_name' => $display, 'role' => 'user',
            'superior_id' => '', 'max_active_tasks' => (string)$cap, 'departments' => [],
        ]);
        $this->assertSame(302, $r->status, 'The user edit form saved the new cap.');
        $this->assertSame($cap, (int)TestServer::pdo()->query('SELECT max_active_tasks FROM users WHERE id=' . $userId)->fetchColumn(), 'The cap persisted.');
    }

    private function assigneesOf(int $taskId): array
    {
        $s = TestServer::pdo()->prepare('SELECT user_id FROM task_assignees WHERE task_id=? ORDER BY user_id');
        $s->execute([$taskId]);
        return array_map('intval', array_column($s->fetchAll(), 'user_id'));
    }

    private function queuedTasks(): array
    {
        return array_map('intval', array_column(TestServer::pdo()->query('SELECT task_id FROM assign_queue ORDER BY queued_at, task_id')->fetchAll(), 'task_id'));
    }

    private function eventsOf(int $taskId): array
    {
        $s = TestServer::pdo()->prepare('SELECT event FROM task_history WHERE task_id=? AND event<>\'Task created\' ORDER BY id');
        $s->execute([$taskId]);
        return array_column($s->fetchAll(), 'event');
    }

    /** The option id the worker's finish card offers for $label (the card the
     * worker actually saw - the E2E drives the rendered form). */
    private function optionIdFromCard(string $body, string $label): int
    {
        $this->assertSame(1, preg_match('/<option value="(\d+)"[^>]*>' . preg_quote($label, '/') . '</', $body, $m), 'The finish card renders the "' . $label . '" option.');
        return (int)$m[1];
    }

    private function finishViaCard(AppSession $worker, int $taskId, string $label, string $comment): \TaskBoard\Tests\Support\HttpResponse
    {
        $page = $worker->get('/?page=task&id=' . $taskId)->body;
        $optionId = $this->optionIdFromCard($page, $label);
        return $worker->post('/?page=task_finish', [
            'action' => 'task_finish', 'task_id' => (string)$taskId,
            'outcome_id' => (string)$optionId, 'comment' => $comment,
        ]);
    }

    public function test_pool_of_two_workers_three_tasks_then_finish_drives_the_queue(): void
    {
        // Three tasks land in the pooled status: the save-path trigger (T6)
        // hands two to the two free workers and queues the third - the MVP
        // checklist's "pool of 2 workers, 3 tasks -> 2 assigned, 1 queued".
        $taskA = $this->admin->createTask('Pool task A', ['status_id' => '1']);
        $taskB = $this->admin->createTask('Pool task B', ['status_id' => '1']);
        $taskC = $this->admin->createTask('Pool task C', ['status_id' => '1']);
        $this->assertSame([$this->w1], $this->assigneesOf($taskA), 'The first task auto-assigned to the first worker.');
        $this->assertSame([$this->w2], $this->assigneesOf($taskB), 'The second task auto-assigned to the second worker.');
        $this->assertSame([], $this->assigneesOf($taskC), 'The third task found nobody free.');
        $this->assertSame([$taskC], $this->queuedTasks(), 'The third task sits in the queue once.');
        $this->assertSame(['Auto-assigned to Pool One'], $this->eventsOf($taskA));
        $this->assertSame(['Auto-assigned to Pool Two'], $this->eventsOf($taskB));
        $this->assertSame(['Queued for assignment'], $this->eventsOf($taskC));

        // The worker finishes task A through the real card + backend: the
        // task leaves the pool (Done -> IN PROGRESS), the finisher frees up,
        // and the queue serves the waiting task. #147: status 2 resolves an
        // AUTO pool - scope everyone out of it, so the unassigned finished
        // task queues (and process_queue drops the row: nobody matches).
        $this->scopeAllUsersOutOf(2);
        $r = $this->finishViaCard($this->w1Session, $taskA, 'Done', 'Shipped.');
        $this->assertSame(302, $r->status, 'The finish landed through the card.');
        $this->assertSame(2, (int)TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $taskA)->fetchColumn(), 'The finish moved the task to the option\'s next status.');
        $this->assertSame([], $this->assigneesOf($taskA), 'Unassign cleared the finished task.');
        $this->assertSame([$this->w1], $this->assigneesOf($taskC), 'The freed capacity pulled the queued task.');
        $this->assertSame([], $this->queuedTasks(), 'The queue drained.');
        $this->assertSame(['Queued for assignment', 'Auto-assigned to Pool One'], $this->eventsOf($taskC), 'The queued task carries its own life story: queued, then served when capacity freed.');
        $this->assertSame(['Auto-assigned to Pool One', 'Finished: Done', 'Queued for assignment'], $this->eventsOf($taskA), 'The finished task carries its assignment, its finish row and the #147 queue announcement (the empty auto pool then drops the row).');

        // The "Needs feedback" path: comment saved, status moved, task to the
        // creator - the doc's second checklist row.
        $r2 = $this->finishViaCard($this->w2Session, $taskB, 'Needs feedback', 'Blocked on the spec - creator, please advise.');
        $this->assertSame(302, $r2->status);
        $this->assertSame(2, (int)TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $taskB)->fetchColumn(), 'The feedback status was set.');
        $this->assertSame([$this->adminId], $this->assigneesOf($taskB), 'Creator mode handed the task to its creator.');
        $s = TestServer::pdo()->prepare('SELECT COUNT(*) FROM comments WHERE task_id=? AND body=?');
        $s->execute([$taskB, 'Blocked on the spec - creator, please advise.']);
        $this->assertSame(1, (int)$s->fetchColumn(), 'The finish comment is saved.');
        $this->assertSame(['Auto-assigned to Pool Two', 'Finished: Needs feedback'], $this->eventsOf($taskB), 'The assignment row and one finish row - the doc\'s step 6.');
    }

    public function test_the_cron_serves_the_queue_and_reports_the_counts(): void
    {
        // The pool runs full on purpose: two workers at the default cap, so
        // two fresh tasks queue (one per worker at cap)...
        $taskA = $this->admin->createTask('Cron pool A', ['status_id' => '1']);
        $taskB = $this->admin->createTask('Cron pool B', ['status_id' => '1']);
        $this->assertSame([$this->w1], $this->assigneesOf($taskA));
        $this->assertSame([$this->w2], $this->assigneesOf($taskB));
        $queued = $this->admin->createTask('Cron queued', ['status_id' => '1']);
        $this->assertSame([$queued], $this->queuedTasks(), 'Nobody free: the task queues.');
        // ...and nothing moves while nobody is free: the cron re-checks, the
        // task stays queued, the output line still reports honestly.
        $cron = $this->w1Session->get('/?page=cronjob&token=tb-e2e-cron-token');
        $this->assertSame(200, $cron->status, 'The cron endpoint answers.');
        $this->assertSame([$queued], $this->queuedTasks(), 'No free worker: the cron leaves the task queued.');

        // The cap rises through the REAL user edit UI (T4): the worker below
        // the new cap is free, and the next cron call serves the queue.
        $this->setMaxActiveTasksViaUi($this->w1, 2, 'poolone', 'Pool One');
        $cron2 = $this->w1Session->get('/?page=cronjob&token=tb-e2e-cron-token');
        $this->assertSame(200, $cron2->status);
        $this->assertSame([], $this->queuedTasks(), 'The cron call served the queued task to the freed worker.');
        $this->assertSame([$this->w1], $this->assigneesOf($queued), 'The freed worker received the queued task.');
        $this->assertStringContainsString('assign', strtolower($cron2->body), 'The cron output line carries the queue counters (T9).');
        $this->assertSame(['Queued for assignment', 'Auto-assigned to Pool One'], $this->eventsOf($queued), 'The engine announcements rode the cron path too.');
    }
}
