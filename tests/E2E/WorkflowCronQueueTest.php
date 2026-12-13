<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #99 T9: the cron serves the assign queue. The ?page=cronjob route
 * runs process_queue right after the scheduler reopen step and its output
 * line reports the counters the T5 engine returned (assigned / dropped
 * stale rows / still waiting). The pin rides the real cron GET: a task the
 * engine queued because nobody had capacity is assigned on the next cron
 * call the moment a worker frees up; a queue row whose task went stale
 * meanwhile is dropped; the line covers all three counters together.
 * The queue state is built through the T6 triggers (the engine's own
 * queue-on-nobody-free path), not by hand-inserted rows.
 */
final class WorkflowCronQueueTest extends E2eTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->adminSession();
    }

    private function startStatusId(): int
    {
        return (int)TestServer::pdo()->query('SELECT id FROM statuses WHERE is_default_start=1')->fetchColumn();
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

    private function queuedRows(int $taskId): int
    {
        $st = TestServer::pdo()->prepare('SELECT COUNT(*) FROM assign_queue WHERE task_id=?');
        $st->execute([$taskId]);
        return (int)$st->fetchColumn();
    }

    public function test_a_queued_task_is_served_on_the_next_cron_call_once_a_worker_frees_up(): void
    {
        $w1 = $this->createUser('worker1', 'Worker One');
        $w2 = $this->createUser('worker2', 'Worker Two');
        $this->seedPool($this->startStatusId(), $w1, $w2);
        $this->fillLoad($w1);
        $this->fillLoad($w2);

        // Nobody free: the engine queues the unassigned create (once, announced once).
        $taskId = $this->admin->createTask('Queue fodder');
        $this->assertSame([], $this->assigneeIds($taskId), 'The task waits unassigned.');
        $this->assertSame(1, $this->queuedRows($taskId), 'The engine queued it.');

        // A worker frees up: the filler is archived, the load drops to zero.
        $fillerId = (int)TestServer::pdo()->query("SELECT id FROM tasks WHERE title='Load filler for " . $w1 . "'")->fetchColumn();
        $this->admin->post('/?page=task&id=' . $fillerId, ['action' => 'archive_task', 'id' => (string)$fillerId]);

        $cron = $this->session->get('/?page=cronjob&token=tb-e2e-cron-token');
        $this->assertSame(200, $cron->status);
        $this->assertStringContainsString('Assign queue: 1 assigned, 0 dropped, 0 waiting.', $cron->body, 'The cron line reports the served queue.');

        $this->assertSame([$w1], $this->assigneeIds($taskId), 'The queued task is assigned on the next cron call.');
        $this->assertSame(0, $this->queuedRows($taskId), 'The served row left the queue.');
    }

    public function test_the_cron_line_reports_dropped_stale_rows(): void
    {
        $w1 = $this->createUser('worker1', 'Worker One');
        $this->seedPool($this->startStatusId(), $w1);
        $this->fillLoad($w1);

        $taskId = $this->admin->createTask('Stale fodder');
        $this->assertSame(1, $this->queuedRows($taskId));

        // The task goes stale while queued: archived, the engine's skip rule
        // drops the row instead of assigning it.
        $this->admin->post('/?page=task&id=' . $taskId, ['action' => 'archive_task', 'id' => (string)$taskId]);

        $cron = $this->session->get('/?page=cronjob&token=tb-e2e-cron-token');
        $this->assertStringContainsString('Assign queue: 0 assigned, 1 dropped, 0 waiting.', $cron->body, 'The stale row is dropped and counted.');

        $this->assertSame(0, $this->queuedRows($taskId), 'The stale row left the queue.');
        $this->assertSame([], $this->assigneeIds($taskId), 'An archived task is never assigned.');
    }

    public function test_the_counts_line_covers_assigned_and_waiting_together(): void
    {
        $w1 = $this->createUser('worker1', 'Worker One');
        $w2 = $this->createUser('worker2', 'Worker Two');
        $this->seedPool($this->startStatusId(), $w1, $w2);
        $this->fillLoad($w1);
        $this->fillLoad($w2);

        $first = $this->admin->createTask('Queue first');
        $second = $this->admin->createTask('Queue second');
        $this->assertSame(1, $this->queuedRows($first));
        $this->assertSame(1, $this->queuedRows($second));

        // One worker frees up: the oldest queued row is served, the other waits.
        $fillerId = (int)TestServer::pdo()->query("SELECT id FROM tasks WHERE title='Load filler for " . $w1 . "'")->fetchColumn();
        $this->admin->post('/?page=task&id=' . $fillerId, ['action' => 'archive_task', 'id' => (string)$fillerId]);

        $cron = $this->session->get('/?page=cronjob&token=tb-e2e-cron-token');
        $this->assertStringContainsString('Assign queue: 1 assigned, 0 dropped, 1 waiting.', $cron->body, 'The line carries the assigned and waiting counts together.');

        $this->assertSame([$w1], $this->assigneeIds($first), 'The oldest queued task is served first.');
        $this->assertSame([], $this->assigneeIds($second), 'The second task stays queued.');
        $this->assertSame(1, $this->queuedRows($second), 'The waiting row stays in the queue.');
    }
}
