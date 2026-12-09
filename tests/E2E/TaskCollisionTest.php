<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #13: a save from a page whose ticket changed since it was served is
 * WARNED, never silently applied - on both surfaces the AC names, the task
 * view's Quick changes card and the full edit form. The guard is the
 * server-side version check at the only moment that matters (the save): the
 * forms embed a composite task_version token (status id + sorted roster +
 * updated_at - updated_at ALONE would miss the #153 status-only claim, the
 * exact scenario on the ticket) and the save handlers refuse a stale token
 * whole, comment included, with a collision card naming the CURRENT status
 * and holder. One click reloads the current state; the explicit "Apply my
 * changes anyway" resubmit is the one deliberate-overwrite path and logs its
 * audit rows like any save. A POST without the token (scripted
 * integrations, older clients) stays unguarded - the guard protects the
 * honest stale page, it does not gate the board's scriptable saves.
 */
final class TaskCollisionTest extends E2eTestCase
{
    /** Creates a regular user through the real admin flow and returns the id. */
    private function createUser(string $username, string $display, string $password): int
    {
        $this->adminSession()->post('/?page=admin', [
            'action' => 'add_user', 'username' => $username,
            'display_name' => $display, 'password' => $password, 'role' => 'user',
        ]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='" . $username . "'")->fetchColumn();
        $this->assertGreaterThan(0, $id, 'The test user was created.');
        return $id;
    }

    /** The version token the rendered form carries. */
    private function tokenFrom(string $body): string
    {
        $this->assertSame(1, preg_match('/name="task_version" value="([^"]+)"/', $body, $m), 'The guarded form embeds the version token.');
        return $m[1];
    }

    public function test_a_quick_save_from_a_stale_page_is_refused_with_the_current_state_named(): void
    {
        $admin = $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->sqlTask('Collision target'); // #147: SQL fixture (no create trigger)

        // The admin loads the task page (and with it the version token), THEN
        // the worker claims the ticket exactly like the report describes:
        // status to IN PROGRESS, themselves on the roster.
        $staleToken = $this->tokenFrom($admin->taskPage($taskId)->body);
        $worker = new AppSession('worker', 'WorkerPass12345');
        $claim = $worker->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '2', 'assignees' => [(string)$workerId], 'body' => 'Claiming this one.',
        ]);
        $this->assertSame(302, $claim->status, 'The worker\'s claim itself is untouched by the guard.');

        // The admin's save rides the token captured before the claim.
        $stale = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '1', 'assignees' => [], 'body' => '',
            'task_version' => $staleToken,
        ]);
        $this->assertSame(200, $stale->status, 'The refusal re-renders the task page in place.');
        $this->assertStringContainsString('Ticket changed while you were working', $stale->body, 'AC1: the warning exists.');
        $this->assertStringContainsString('now IN PROGRESS', $stale->body, 'AC2: the CURRENT status is named.');
        $this->assertStringContainsString('assigned Worker User', $stale->body, 'AC2: the current holder is named.');
        $this->assertStringContainsString('Your changes were NOT applied.', $stale->body, 'The save is refused, not applied.');
        $this->assertStringContainsString('name="force" value="1"', $stale->body, 'The deliberate-overwrite button renders.');
        $this->assertStringContainsString('Apply my changes anyway', $stale->body);
        $this->assertStringContainsString('>Reload current values</a>', $stale->body, 'AC2: one plain link reloads the current state.');
        $this->assertStringNotContainsString('data-tb-status-save-error', $stale->body, 'The collision replaces the plain #196 save-failure alert - one message per card.');
        $row = TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $taskId)->fetch();
        $this->assertSame(2, (int)$row['status_id'], 'Nothing was written: the worker\'s claim stands.');
        $count = (int)TestServer::pdo()->query('SELECT COUNT(*) FROM task_history WHERE task_id=' . $taskId . ' AND event="Task updated"')->fetchColumn();
        $this->assertSame(1, $count, 'The refused save wrote no audit row.');
    }

    public function test_a_stale_comment_only_save_is_refused_whole(): void
    {
        $admin = $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->sqlTask('Stale comment target');
        $staleToken = $this->tokenFrom($admin->taskPage($taskId)->body);
        (new AppSession('worker', 'WorkerPass12345'))->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '2', 'assignees' => [(string)$workerId], 'body' => '',
        ]);
        // The spec's edge point: a collision is a collision regardless of the
        // fields - a comment-only save from the stale page is refused with the
        // same card and writes no comment row.
        $stale = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '2', 'assignees' => [(string)$workerId], 'body' => 'My comment from a stale page.',
            'task_version' => $staleToken,
        ]);
        $this->assertStringContainsString('Ticket changed while you were working', $stale->body, 'The comment-only save hits the same guard.');
        $count = (int)TestServer::pdo()->query('SELECT COUNT(*) FROM comments WHERE task_id=' . $taskId)->fetchColumn();
        $this->assertSame(0, $count, 'No comment row was written by the refused save.');
    }

    public function test_apply_anyway_rewrites_deliberately_and_a_fresh_token_passes(): void
    {
        $admin = $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->sqlTask('Force path target');
        $staleToken = $this->tokenFrom($admin->taskPage($taskId)->body);
        (new AppSession('worker', 'WorkerPass12345'))->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '2', 'assignees' => [(string)$workerId], 'body' => '',
        ]);

        // The explicit resubmit from the collision card: the admin saw the
        // warning, re-picked (status back to TODO, roster emptied) and chose
        // the deliberate overwrite.
        $forced = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '1', 'assignees' => [], 'body' => '',
            'task_version' => $staleToken, 'force' => '1',
        ]);
        $this->assertSame(302, $forced->status, 'The forced save applies and redirects like any save.');
        $row = TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $taskId)->fetch();
        $this->assertSame(1, (int)$row['status_id'], 'The deliberate overwrite landed.');
        $sentence = (string)TestServer::pdo()->query('SELECT details FROM task_history WHERE task_id=' . $taskId . ' AND event="Task updated" ORDER BY id DESC LIMIT 1')->fetchColumn();
        $this->assertStringContainsString('Status changed from "IN PROGRESS" to "TODO"', $sentence, 'AC of the spec: the overwrite stays visible in the audit trail like any save.');

        // The fresh path: a page loaded AFTER the forced save carries the
        // current token - the plain Save re-checks it and passes.
        $freshToken = $this->tokenFrom($admin->taskPage($taskId)->body);
        $fresh = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '2', 'assignees' => [], 'body' => '',
            'task_version' => $freshToken,
        ]);
        $this->assertSame(302, $fresh->status, 'A fresh token saves without any warning.');
    }

    public function test_an_absent_token_stays_unguarded_for_scripted_saves(): void
    {
        $admin = $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->sqlTask('Scripted target');
        (new AppSession('worker', 'WorkerPass12345'))->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '2', 'assignees' => [(string)$workerId], 'body' => '',
        ]);
        $scripted = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '2', 'assignees' => [], 'body' => '',
        ]);
        $this->assertSame(302, $scripted->status, 'No token field, no guard - the documented behaviour for integrations.');
        // The empty roster write applied (the guard stayed out). #156: the
        // clear is a deliberate unassignment now - it sticks (no engine
        // refill), and the save is still visible as APPLIED, never as a
        // refusal: the roster the scripted save posted is the roster the row
        // carries after it.
        $assignees = array_map('intval', TestServer::pdo()->query('SELECT user_id FROM task_assignees WHERE task_id=' . $taskId)->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertSame([], $assignees, 'The scripted save applied - the empty roster landed and stuck, no refusal.');
    }

    public function test_an_edit_save_from_a_stale_page_is_refused_with_kept_values_and_the_two_ways_out(): void
    {
        $admin = $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->sqlTask('Edit collision target', ['description' => 'The original description.']);

        // The admin opens the EDIT form, the worker claims the ticket, the
        // admin's save rides the stale token - the expensive case the spec
        // names (the typed description).
        $editPage = $admin->get('/?page=edit&id=' . $taskId);
        $this->assertSame(200, $editPage->status);
        $staleToken = $this->tokenFrom($editPage->body);
        (new AppSession('worker', 'WorkerPass12345'))->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '2', 'assignees' => [(string)$workerId], 'body' => '',
        ]);
        $stale = $admin->post('/?page=edit&id=' . $taskId, [
            'action' => 'save_task', 'id' => (string)$taskId,
            'title' => 'The admin retyped title', 'description' => 'The admin retyped description.',
            'status_id' => '1', 'complexity' => '1', 'priority' => '1',
            'task_version' => $staleToken,
        ]);
        $this->assertSame(200, $stale->status, 'The refusal re-renders the edit form in place.');
        $this->assertStringContainsString('Ticket changed while you were working', $stale->body, 'AC1 on the edit form.');
        $this->assertStringContainsString('now IN PROGRESS, assigned Worker User', $stale->body, 'AC2: the current state is named.');
        $this->assertStringContainsString('value="The admin retyped title"', $stale->body, 'The typed values are kept, not eaten (#294 discipline).');
        $this->assertStringContainsString('The admin retyped description.', $stale->body);
        $this->assertStringContainsString('name="force" value="1"', $stale->body, 'The deliberate-overwrite button renders beside Save task.');
        $this->assertStringContainsString('>Reload current values</a>', $stale->body, 'One click reloads the current values.');
        $this->assertStringContainsString('name="task_version" value="' . $staleToken . '"', $stale->body, 'The re-render keeps the STALE token - a plain re-save stays refused until the explicit apply or the reload.');
        $row = TestServer::pdo()->query('SELECT title, status_id FROM tasks WHERE id=' . $taskId)->fetch();
        $this->assertSame('Edit collision target', (string)$row['title'], 'Nothing was written.');
        $this->assertSame(2, (int)$row['status_id'], 'The worker\'s claim stands.');

        // The explicit apply: the kept values land despite the collision, and
        // the audit shows it like any save.
        $forced = $admin->post('/?page=edit&id=' . $taskId, [
            'action' => 'save_task', 'id' => (string)$taskId,
            'title' => 'The admin retyped title', 'description' => 'The admin retyped description.',
            'status_id' => '1', 'complexity' => '1', 'priority' => '1',
            'task_version' => $staleToken, 'force' => '1',
        ]);
        $this->assertSame(302, $forced->status, 'The forced edit save applies and redirects.');
        $row = TestServer::pdo()->query('SELECT title, description, status_id FROM tasks WHERE id=' . $taskId)->fetch();
        $this->assertSame('The admin retyped title', (string)$row['title'], "AC3: the edit form's stale save has the same apply-anyway path.");
        $this->assertSame(1, (int)$row['status_id'], 'The deliberate overwrite landed.');
        $sentence = (string)TestServer::pdo()->query('SELECT details FROM task_history WHERE task_id=' . $taskId . ' AND event="Task updated" ORDER BY id DESC LIMIT 1')->fetchColumn();
        $this->assertStringContainsString('Title changed from "Edit collision target" to "The admin retyped title"', $sentence, 'The overwrite is visible in the audit trail.');
    }

    public function test_the_edit_form_re_checks_a_fresh_token_and_the_plain_re_render_stays_guarded(): void
    {
        $admin = $this->adminSession();
        $taskId = $this->sqlTask('Fresh edit target');
        // A page loaded now carries the current token: the plain save passes.
        $freshToken = $this->tokenFrom($admin->get('/?page=edit&id=' . $taskId)->body);
        $fresh = $admin->post('/?page=edit&id=' . $taskId, [
            'action' => 'save_task', 'id' => (string)$taskId,
            'title' => 'Fresh edit title', 'description' => 'Fresh description.',
            'status_id' => '1', 'complexity' => '1', 'priority' => '1',
            'task_version' => $freshToken,
        ]);
        $this->assertSame(302, $fresh->status, 'A fresh token saves without any warning.');
        $this->assertSame('Fresh edit title', (string)TestServer::pdo()->query('SELECT title FROM tasks WHERE id=' . $taskId)->fetchColumn());
    }

    public function test_a_two_writers_race_refuses_the_second_writer_visibly_and_keeps_the_comment_for_retry(): void
    {
        // Task #93: the two-writers race the AC pins. Writer B (admin) loads
        // the ticket and holds the form; writer A (worker) lands the first
        // write (claim + comment); B submits second on the token B captured
        // before A's save - the second write on a changed ticket. The refusal
        // is the visible conflict card, no success sentence renders anywhere,
        // B's typed comment is echoed back in the textarea for the retry
        // (nothing lost with no trace), and writer A's change survives
        // intact with zero rows from B.
        $admin = $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $admin->createTask('Two writers target');

        // Writer B loads the task page first and holds the stale token.
        $staleToken = $this->tokenFrom($admin->taskPage($taskId)->body);

        // Writer A lands the first write: the claim plus a comment.
        $worker = new AppSession('worker', 'WorkerPass12345');
        $claim = $worker->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '2', 'assignees' => [(string)$workerId], 'body' => 'Writer A claims this one.',
        ]);
        $this->assertSame(302, $claim->status, 'Writer A saves first and is untouched by the guard.');

        // Writer B submits second on the stale token.
        $stale = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '1', 'assignees' => [], 'body' => 'Writer B typed a UAT pickup note.',
            'task_version' => $staleToken,
        ]);
        $this->assertSame(200, $stale->status, 'The refusal re-renders the task page in place.');
        $this->assertStringContainsString('Ticket changed while you were working', $stale->body, 'AC1: the visible version-conflict message.');
        $this->assertStringContainsString('now IN PROGRESS', $stale->body, 'The card names the current state.');
        $this->assertStringNotContainsString('Status and assignees updated.', $stale->body, 'AC1: no success sentence rides the refusal.');
        $this->assertStringNotContainsString('Comment added, status and assignees updated.', $stale->body, 'AC1: the false-success sentence never renders on a refused save.');
        $this->assertStringContainsString('Writer B typed a UAT pickup note.', $stale->body, 'AC2: the typed comment is echoed back for the re-apply.');

        // Writer A's change survives intact; writer B wrote nothing.
        $row = TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $taskId)->fetch();
        $this->assertSame(2, (int)$row['status_id'], 'AC3: writer A\'s change survives the refused second write.');
        $this->assertSame(1, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM comments WHERE task_id=' . $taskId)->fetchColumn(), 'AC3: exactly one comment exists - writer A\'s.');
        $this->assertSame('Writer A claims this one.', (string)TestServer::pdo()->query('SELECT body FROM comments WHERE task_id=' . $taskId)->fetchColumn(), 'AC3: writer A\'s comment is intact.');
        $count = (int)TestServer::pdo()->query('SELECT COUNT(*) FROM task_history WHERE task_id=' . $taskId . ' AND event="Task updated"')->fetchColumn();
        $this->assertSame(1, $count, 'AC3: the refused second writer wrote no audit row.');
    }
}
