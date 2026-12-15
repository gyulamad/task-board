<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #198: the completion-status skip must hold on the SAVE path too, and
 * it must not depend on the is_done flag alone. The #198 live face: a
 * workflow's terminal status carried is_done=0 (the flag was never set on
 * that board), so a save that parked an unassigned task into it still fed
 * the engine - a free worker got picked and the ticket was auto-assigned
 * into a completion status. The fix: completion = the is_done flag OR the
 * workflow's terminal status (max sort_order row of the workflow), read by
 * tb_completion_status_ids() and applied to the engine skip and the queue
 * drop alike.
 */
final class CompletionStatusSkipTest extends E2eTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->adminSession();
    }

    /**
     * A second workflow whose END status deliberately keeps is_done=0 - the
     * #198 live shape. Returns [workflowId, startId, endId].
     */
    private function seedFlaglessWorkflow(): array
    {
        $pdo = TestServer::pdo();
        $pdo->exec("INSERT INTO workflows (name, dept_scope, description, department_id, sort_order) VALUES ('Flagless', (SELECT dept_scope FROM workflows LIMIT 1), '#198 fixture workflow', (SELECT department_id FROM workflows LIMIT 1), 9)");
        $wf = (int)$pdo->query("SELECT id FROM workflows WHERE name='Flagless'")->fetchColumn();
        $pdo->exec("INSERT INTO statuses (name, sort_order, is_done, is_default_start) VALUES ('W2 START', 20, 0, 0), ('W2 END', 21, 0, 0)");
        $start = (int)$pdo->query("SELECT id FROM statuses WHERE name='W2 START'")->fetchColumn();
        $end = (int)$pdo->query("SELECT id FROM statuses WHERE name='W2 END'")->fetchColumn();
        $ins = $pdo->prepare('INSERT INTO workflow_statuses (workflow_id, status_id, sort_order) VALUES(?,?,?)');
        $ins->execute([$wf, $start, 1]);
        $ins->execute([$wf, $end, 2]);
        return [$wf, $start, $end];
    }

    private function seedPool(int $statusId, int $userId): void
    {
        TestServer::pdo()->prepare('INSERT INTO status_workers(status_id,user_id) VALUES(?,?)')->execute([$statusId, $userId]);
    }

    private function workerUser(): int
    {
        $this->admin->post('/?page=admin', [
            'action' => 'add_user', 'username' => 'endworker',
            'display_name' => 'End Worker', 'password' => 'WorkerPass12345', 'role' => 'user',
        ]);
        return (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='endworker'")->fetchColumn();
    }

    private function assigneeIds(int $taskId): array
    {
        $st = TestServer::pdo()->prepare('SELECT user_id FROM task_assignees WHERE task_id=? ORDER BY user_id');
        $st->execute([$taskId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    private function queueRows(int $taskId): int
    {
        $st = TestServer::pdo()->prepare('SELECT COUNT(*) FROM assign_queue WHERE task_id=?');
        $st->execute([$taskId]);
        return (int)$st->fetchColumn();
    }

    private function seedQueueRow(int $taskId): void
    {
        TestServer::pdo()->prepare('INSERT INTO assign_queue (task_id, queued_at) VALUES (?, ?)')->execute([$taskId, '2026-12-13 14:00:00']);
    }

    private function historyEvents(int $taskId): array
    {
        $st = TestServer::pdo()->prepare('SELECT event FROM task_history WHERE task_id=? ORDER BY id DESC');
        $st->execute([$taskId]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    }

    public function test_a_save_into_a_flagless_terminal_status_does_not_auto_assign(): void
    {
        [$wf, $start, $end] = $this->seedFlaglessWorkflow();
        $worker = $this->workerUser();
        $this->seedPool($end, $worker);

        // Unassigned task in the workflow's start status + the stale queue row
        // the incident carried (queued earlier, never served).
        $taskId = $this->sqlTask('#198 save-path face', ['status_id' => $start, 'workflow_id' => $wf]);
        $this->seedQueueRow($taskId);
        $this->assertSame([], $this->assigneeIds($taskId), 'The fixture starts unassigned.');

        // The incident save: the quick status popup parks the task in the
        // workflow's terminal status (is_done still 0 on the row).
        $response = $this->admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_status', 'id' => (string)$taskId, 'status_id' => (string)$end,
        ]);
        $this->assertSame(302, $response->status, 'The status save lands.');

        $st = (int)TestServer::pdo()->query("SELECT status_id FROM tasks WHERE id=$taskId")->fetchColumn();
        $this->assertSame($end, $st, 'The task sits in the terminal status.');
        $this->assertSame([], $this->assigneeIds($taskId), 'The save must not auto-assign into a completion status even without the is_done flag (#198).');
    }

    public function test_the_queue_row_of_a_flagless_terminal_task_drops_with_the_pin(): void
    {
        [$wf, $start, $end] = $this->seedFlaglessWorkflow();
        $worker = $this->workerUser();
        $this->seedPool($end, $worker);
        $taskId = $this->sqlTask('#198 queue drop face', ['status_id' => $start, 'workflow_id' => $wf]);
        $this->seedQueueRow($taskId);

        // Park the task in the terminal status (no flag), then let the cron
        // serve the queue: the stale row dies with the visible pin.
        $this->admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_status', 'id' => (string)$taskId, 'status_id' => (string)$end,
        ]);
        $this->assertSame([], $this->assigneeIds($taskId));

        $cron = $this->session->get('/?page=cronjob&token=tb-e2e-cron-token');
        $this->assertSame(200, $cron->status, 'The cron call answers.');
        $this->assertSame(0, $this->queueRows($taskId), 'The queue row is gone after the cron serves.');
        $this->assertContains('Queue row dropped', $this->historyEvents($taskId), 'The drop announces on the task timeline (#187 discipline).');
    }

    public function test_the_flagged_completion_shape_still_skips(): void
    {
        // The rig's own DONE row carries is_done=1 - the standing rule holds.
        $done = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='DONE'")->fetchColumn();
        $worker = $this->workerUser();
        $this->seedPool($done, $worker);
        $taskId = $this->sqlTask('#198 flagged shape', ['status_id' => 1, 'workflow_id' => $this->generalWfId()]);
        $this->seedQueueRow($taskId);

        $this->admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_status', 'id' => (string)$taskId, 'status_id' => (string)$done,
        ]);
        $this->assertSame([], $this->assigneeIds($taskId), 'The is_done=1 skip is unchanged.');
        $cron = $this->session->get('/?page=cronjob&token=tb-e2e-cron-token');
        $this->assertSame(200, $cron->status, 'The cron call answers.');
        $this->assertSame(0, $this->queueRows($taskId), 'The flagged row still drops.');
    }

    public function test_a_non_terminal_status_still_feeds_the_engine(): void
    {
        [$wf, $start, $end] = $this->seedFlaglessWorkflow();
        $worker = $this->workerUser();
        $this->seedPool($end, $worker);
        // No queue row here: an unassigned task SAVED into a plain work status
        // of the same workflow keeps the standing auto-assign behavior.
        $taskId = $this->sqlTask('#198 work status fodder', ['status_id' => $start, 'workflow_id' => $wf]);
        $this->assertSame([], $this->assigneeIds($taskId));

        // The completion rule only widens the skip - the engine on a WORK
        // status still assigns a free worker, exactly the standing shape
        // (#99 T6 fodder): the save into the start-status task's own mid
        // column keeps feeding the engine.
        $this->seedPool($start, $worker);
        if (!function_exists('tb_status_pool')) {
            require_once TestServer::docRoot() . '/src/helpers.php';
        }
        $assigned = auto_assign_task(TestServer::pdo(), $taskId);
        $this->assertTrue($assigned, 'A work status still feeds the engine - the completion rule never narrows it.');
        $this->assertSame([$worker], $this->assigneeIds($taskId), 'The worker lands on the work-status task.');
    }
}
