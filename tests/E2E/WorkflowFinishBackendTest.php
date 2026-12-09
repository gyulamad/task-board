<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #99 T7: the finish backend - page=task_finish, POST + CSRF, the MVP
 * doc's Finish action in ONE transaction. The pins follow the ticket's AC
 * list: every assign mode (keep / unassign / creator / superior, with the
 * doc's creator-deleted and no-superior fallbacks), the required-comment
 * error, the wrong user and the wrong-status option refused, the history
 * row written - plus the after-commit engine leg: the task that ends up
 * unassigned runs through auto_assign_task, then process_queue.
 *
 * The outcomes and worker pools here are seeded directly (the T3 admin UI
 * is its own subtask); the endpoint under test is the real HTTP route with
 * the real CSRF gate, sessions and database.
 */
final class WorkflowFinishBackendTest extends E2eTestCase
{
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->adminSession();
        $this->adminId = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='admin'")->fetchColumn();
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

    private function worker(string $name = 'worker'): array
    {
        $id = $this->createUser($name, ucfirst($name) . ' User', $name . 'Pass12345');
        return ['id' => $id, 'session' => new AppSession($name, $name . 'Pass12345')];
    }

    /** An outcome on $statusId; returns its id. */
    private function addOutcome(int $statusId, string $label, string $mode, ?int $nextStatusId, bool $requireComment = false): int
    {
        $pdo = TestServer::pdo();
        $s = $pdo->prepare('INSERT INTO status_outcomes(status_id,label,next_status_id,assign_mode,require_comment,sort_order) VALUES(?,?,?,?,?,?)');
        $s->execute([$statusId, $label, $nextStatusId, $mode, $requireComment ? 1 : 0, 0]);
        return (int)$pdo->lastInsertId();
    }

    private function addWorker(int $statusId, int $userId, ?string $stamp = null): void
    {
        $s = TestServer::pdo()->prepare('INSERT INTO status_workers(status_id,user_id,last_assigned_at) VALUES(?,?,?)');
        $s->execute([$statusId, $userId, $stamp]);
    }

    private function setStatus(int $taskId, int $statusId): void
    {
        TestServer::pdo()->prepare('UPDATE tasks SET status_id=? WHERE id=?')->execute([$statusId, $taskId]);
    }

    private function assign(int $taskId, int $userId): void
    {
        TestServer::pdo()->prepare('INSERT INTO task_assignees(task_id,user_id) VALUES(?,?)')->execute([$taskId, $userId]);
    }

    private function assigneesOf(int $taskId): array
    {
        $s = TestServer::pdo()->prepare('SELECT user_id FROM task_assignees WHERE task_id=? ORDER BY user_id');
        $s->execute([$taskId]);
        return array_map('intval', array_column($s->fetchAll(), 'user_id'));
    }

    private function statusOf(int $taskId): int
    {
        return (int)TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $taskId)->fetchColumn();
    }

    private function eventsOf(int $taskId): array
    {
        $s = TestServer::pdo()->prepare('SELECT event FROM task_history WHERE task_id=? AND event<>\'Task created\' ORDER BY id');
        $s->execute([$taskId]);
        return array_column($s->fetchAll(), 'event');
    }

    private function finish(AppSession $session, int $taskId, int $outcomeId, string $comment = ''): \TaskBoard\Tests\Support\HttpResponse
    {
        return $session->post('/?page=task_finish', [
            'action' => 'task_finish', 'task_id' => (string)$taskId,
            'outcome_id' => (string)$outcomeId, 'comment' => $comment,
        ]);
    }

    /** The flash belongs to the session that POSTed (the redirect lands in
     * its own browser), so the follow-up GET rides that same session. */
    private function flashOf(AppSession $session, int $taskId): string
    {
        return $session->get('/?page=task&id=' . $taskId)->body;
    }

    public function test_unassign_finish_moves_status_clears_roster_and_writes_history(): void
    {
        $worker = $this->worker();
        $taskId = $this->admin->createTask('Finish me', ['assignees' => [(string)$worker['id']]]);
        $outcomeId = $this->addOutcome(1, 'Done', 'unassign', 2);
        // #147: the next status resolves an AUTO pool - scope everyone out of
        // it, so the unassigned finish really lands with an empty roster (the
        // resolved-empty pool queues the task and process_queue drops the
        // row, since nobody matches).
        $this->scopeAllUsersOutOf(2);

        $r = $this->finish($worker['session'], $taskId, $outcomeId, 'Work is complete.');
        $this->assertSame(302, $r->status, 'A valid finish redirects back to the task.');
        $page = $this->flashOf($worker['session'], $taskId);
        $this->assertStringContainsString('Finished: Done.', $page, 'The success flash names the option label.');

        $this->assertSame(2, $this->statusOf($taskId), 'The next status was set.');
        $this->assertSame([], $this->assigneesOf($taskId), 'Unassign clears the roster.');
        $s = TestServer::pdo()->prepare('SELECT COUNT(*) FROM comments WHERE task_id=? AND body=?');
        $s->execute([$taskId, 'Work is complete.']);
        $this->assertSame(1, (int)$s->fetchColumn(), 'The finish comment is saved.');
        // #147: the resolved-empty auto pool adds the queue announcement
        // after the finish row (process_queue drops the row - nobody matches).
        $this->assertSame(['Finished: Done', 'Queued for assignment'], $this->eventsOf($taskId), 'The finish row + the #147 queue announcement.');
        $s = TestServer::pdo()->prepare('SELECT user_id, details FROM task_history WHERE task_id=? AND event=?');
        $s->execute([$taskId, 'Finished: Done']);
        $row = $s->fetch();
        $this->assertSame($worker['id'], (int)$row['user_id'], 'The finishing user is the actor.');
        $this->assertSame('Status set to IN PROGRESS. Assignees removed.', (string)$row['details']);
        // Status 2's auto pool resolves empty: the engine queues the task
        // (announced) and process_queue drops the row - nobody matches.
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM assign_queue')->fetchColumn());
        $this->assertSame(['Finished: Done', 'Queued for assignment'], $this->eventsOf($taskId), 'The queue announcement rides the #147 resolved-empty pool.');
    }

    public function test_creator_mode_sends_the_task_to_the_creator(): void
    {
        $worker = $this->worker();
        $taskId = $this->admin->createTask('Feedback please', ['assignees' => [(string)$worker['id']]]);
        // The doc's example: "Needs feedback" -> FEEDBACK status, assigned to
        // creator. The seeded trio stands in (1=TODO, 2=IN PROGRESS, 3=DONE).
        $outcomeId = $this->addOutcome(1, 'Needs feedback', 'creator', 2);

        $r = $this->finish($worker['session'], $taskId, $outcomeId);
        $this->assertSame(302, $r->status);
        $this->assertSame([$this->adminId], $this->assigneesOf($taskId), 'Creator mode replaces the roster with the task creator.');
        $this->assertSame(2, $this->statusOf($taskId));
    }

    public function test_creator_deleted_falls_back_to_unassign(): void
    {
        $worker = $this->worker();
        // A task whose creator row is gone: users.user_id SET NULL keeps the
        // task, and the creator fallback must not resurrect a stale id.
        $taskId = $this->admin->createTask('Orphaned creator', ['assignees' => [(string)$worker['id']]]);
        TestServer::pdo()->prepare('UPDATE tasks SET created_by=NULL WHERE id=?')->execute([$taskId]);
        $outcomeId = $this->addOutcome(1, 'Send back', 'creator', null);
        // #147: the fallback unassign hands the task to the status's auto
        // pool - scope everyone out so the roster lands empty.
        $this->scopeAllUsersOutOf(1);

        $r = $this->finish($worker['session'], $taskId, $outcomeId);
        $this->assertSame(302, $r->status);
        $this->assertSame([], $this->assigneesOf($taskId), 'A deleted creator falls back to unassign.');
        $this->assertSame(1, $this->statusOf($taskId), 'No next status: the task stays.');
    }

    public function test_superior_mode_sends_the_task_to_the_finishing_users_superior(): void
    {
        $worker = $this->worker();
        $super = $this->worker('super');
        TestServer::pdo()->prepare('UPDATE users SET superior_id=? WHERE id=?')->execute([$super['id'], $worker['id']]);
        $taskId = $this->admin->createTask('Escalate', ['assignees' => [(string)$worker['id']]]);
        $outcomeId = $this->addOutcome(1, 'Escalate', 'superior', null);

        $r = $this->finish($worker['session'], $taskId, $outcomeId);
        $this->assertSame(302, $r->status);
        $this->assertSame([$super['id']], $this->assigneesOf($taskId), 'Superior mode assigns the finishing user\'s superior.');
    }

    public function test_superior_without_a_superior_falls_back_to_unassign(): void
    {
        $worker = $this->worker();
        $taskId = $this->admin->createTask('No boss', ['assignees' => [(string)$worker['id']]]);
        $outcomeId = $this->addOutcome(1, 'Escalate', 'superior', null);
        // #147: scope everyone out of the status pool - the fallback
        // unassign leaves the roster empty.
        $this->scopeAllUsersOutOf(1);

        $r = $this->finish($worker['session'], $taskId, $outcomeId);
        $this->assertSame(302, $r->status);
        $this->assertSame([], $this->assigneesOf($taskId), 'The doc\'s fallback: no superior -> unassign.');
    }

    public function test_keep_mode_leaves_the_roster_untouched(): void
    {
        $worker = $this->worker();
        $taskId = $this->admin->createTask('Keep it', ['assignees' => [(string)$worker['id']]]);
        $outcomeId = $this->addOutcome(1, 'Close', 'keep', null);

        $r = $this->finish($worker['session'], $taskId, $outcomeId);
        $this->assertSame(302, $r->status);
        $this->assertSame([$worker['id']], $this->assigneesOf($taskId), 'Keep mode writes no roster change.');
        $this->assertSame('Finished: Close', $this->eventsOf($taskId)[0]);
        $s = TestServer::pdo()->prepare('SELECT details FROM task_history WHERE task_id=? AND event=?');
        $s->execute([$taskId, 'Finished: Close']);
        $this->assertSame('', (string)$s->fetchColumn(), 'No status or roster change: the details sentence stays empty.');
    }

    public function test_required_comment_refuses_and_saves_nothing(): void
    {
        $worker = $this->worker();
        $taskId = $this->admin->createTask('Needs prose', ['assignees' => [(string)$worker['id']]]);
        $outcomeId = $this->addOutcome(1, 'Needs feedback', 'creator', 2, true);

        $r = $this->finish($worker['session'], $taskId, $outcomeId, '   ');
        $this->assertSame(302, $r->status, 'The refusal redirects back to the task.');
        $page = $this->flashOf($worker['session'], $taskId);
        $this->assertStringContainsString('This finish option requires a comment.', $page, 'The refusal names the rule.');
        $this->assertSame(1, $this->statusOf($taskId), 'Nothing was saved: the status did not move.');
        $this->assertSame([$worker['id']], $this->assigneesOf($taskId));
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM comments WHERE task_id=' . $taskId)->fetchColumn(), 'No comment row.');
        $this->assertSame([], $this->eventsOf($taskId), 'No history row for the refused finish.');
    }

    public function test_non_assignee_is_refused_and_admin_may_finish(): void
    {
        $worker = $this->worker();
        $outsider = $this->worker('outsider');
        $taskId = $this->admin->createTask('Not yours', ['assignees' => [(string)$worker['id']]]);
        $outcomeId = $this->addOutcome(1, 'Done', 'unassign', 2);

        $r = $this->finish($outsider['session'], $taskId, $outcomeId);
        $this->assertSame(302, $r->status);
        $this->assertStringContainsString('Only an assignee of this task (or an admin) can finish it.', $this->flashOf($outsider['session'], $taskId));
        $this->assertSame(1, $this->statusOf($taskId), 'The wrong user saved nothing.');
        $this->assertSame([$worker['id']], $this->assigneesOf($taskId));
        $this->assertSame([], $this->eventsOf($taskId));

        // The admin surface: an admin who is not an assignee may still finish.
        $r2 = $this->finish($this->admin, $taskId, $outcomeId);
        $this->assertSame(302, $r2->status);
        $this->assertSame(2, $this->statusOf($taskId), 'The admin finish went through.');
        $this->assertSame('Finished: Done', $this->eventsOf($taskId)[0]);
    }

    public function test_option_from_another_status_is_refused(): void
    {
        $worker = $this->worker();
        $taskId = $this->admin->createTask('Wrong shelf', ['assignees' => [(string)$worker['id']]]);
        // The option lives on DONE (3), the task sits on TODO (1).
        $outcomeId = $this->addOutcome(3, 'Done', 'unassign', 2);

        $r = $this->finish($worker['session'], $taskId, $outcomeId);
        $this->assertSame(302, $r->status);
        // The possessive renders HTML-escaped (&#039;) - assert the escaped
        // shape the real page carries.
        $this->assertStringContainsString('belongs to the task&#039;s current status.', $this->flashOf($worker['session'], $taskId));
        $this->assertSame(1, $this->statusOf($taskId), 'Nothing moved.');
        $this->assertSame([$worker['id']], $this->assigneesOf($taskId));
        $this->assertSame([], $this->eventsOf($taskId));

        // A garbage option id answers the same refusal.
        $r2 = $this->finish($worker['session'], $taskId, 99999);
        $this->assertSame(302, $r2->status);
        $this->assertStringContainsString('belongs to the task&#039;s current status.', $this->flashOf($worker['session'], $taskId));
    }

    public function test_finish_auto_assigns_the_freed_task(): void
    {
        $w1 = $this->worker('wone');
        $w2 = $this->worker('wtwo');
        // The round-robin stamps decide the pick between two zero-load
        // workers: w1 carries a stamp, w2 never worked - the engine's own
        // tie-break (never-assigned first) must hand the freed task to w2.
        $this->addWorker(1, $w1['id'], '2026-01-02 10:00:00');
        $this->addWorker(1, $w2['id']);
        $taskId = $this->admin->createTask('Hand back to the pool', ['assignees' => [(string)$w1['id']]]);
        $outcomeId = $this->addOutcome(1, 'Done', 'unassign', 1); // stay in the pooled status

        $r = $this->finish($w1['session'], $taskId, $outcomeId);
        $this->assertSame(302, $r->status);
        $this->assertSame([$w2['id']], $this->assigneesOf($taskId), 'The freed task is auto-assigned to the never-assigned free worker.');
        $this->assertSame(['Finished: Done', 'Auto-assigned to Wtwo User'], $this->eventsOf($taskId), 'The engine announcement follows the finish row.');
        $s = TestServer::pdo()->prepare('SELECT last_assigned_at FROM status_workers WHERE status_id=1 AND user_id=?');
        $s->execute([$w2['id']]);
        $this->assertNotNull($s->fetchColumn(), 'The round-robin stamp lands on the assigned worker.');
    }

    public function test_finish_queues_when_nobody_is_free_after_the_commit(): void
    {
        $w1 = $this->worker('wone');
        $w2 = $this->worker('wtwo');
        $this->addWorker(1, $w1['id']);
        $this->addWorker(1, $w2['id']);
        // Both workers sit at their default cap of 1 - and w1 carries TWO
        // tasks, so finishing one still leaves them over the cap.
        $taskId = $this->admin->createTask('First of two', ['assignees' => [(string)$w1['id']]]);
        $this->setStatus($taskId, 1);
        $extra1 = $this->admin->createTask('wone extra');
        $this->assign($extra1, $w1['id']);
        $extra2 = $this->admin->createTask('wtwo extra');
        $this->assign($extra2, $w2['id']);
        $outcomeId = $this->addOutcome(1, 'Done', 'unassign', 1);

        $r = $this->finish($w1['session'], $taskId, $outcomeId);
        $this->assertSame(302, $r->status);
        $this->assertSame([], $this->assigneesOf($taskId), 'Nobody free: the task waits unassigned.');
        $s = TestServer::pdo()->prepare('SELECT COUNT(*) FROM assign_queue WHERE task_id=?');
        $s->execute([$taskId]);
        $this->assertSame(1, (int)$s->fetchColumn(), 'The task is queued once.');
        $this->assertSame(['Finished: Done', 'Queued for assignment'], $this->eventsOf($taskId), 'The queue announcement is written.');
    }
}
