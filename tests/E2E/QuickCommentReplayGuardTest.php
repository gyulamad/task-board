<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #96: the quick-changes replay guard. One user submit can reach the
 * quick_task_changes action MORE THAN ONCE - the x10 serving layer
 * occasionally mangles browser POST round-trips (the #91 specimen family:
 * submits that vanish, submits that land twice), below every token, CSRF
 * check and save-guard watchdog the application owns. The report's evidence:
 * ONE combined save on #93 landed two identical comment rows 23 s apart with
 * no status drift. Two doors let the duplicate through:
 *
 *  - the #47 comment-only branch (a mangled duplicate loses its field keys;
 *    the branch runs without the #13 version guard on purpose - a comment is
 *    prose, never a claim on the fields), and
 *  - the full branch with an UNCHANGED pick + comment (the byte-identical
 *    duplicate carries the same task_version token - nothing went stale: the
 *    field writes are value-idempotent and touch no updated_at - so the #13
 *    guard passes it straight through and only the comment insert repeats,
 *    exactly the reported specimen: two rows, one status change).
 *
 * The guard: an identical comment row (same task, same author, same body,
 * same requester flag) saved within TB_QUICK_REPLAY_WINDOW seconds marks the
 * submit as a replay. The save refuses whole - no duplicate row, no field
 * write, no success ribbon - and the refusal is visible on the Quick changes
 * card (#196 marker). The scoping keeps every legitimate comment landable:
 * another agent's identical prose, the same words on a different ticket and
 * a deliberately re-typed comment after the window all pass (AC2's release
 * valve, pinned below).
 */
final class QuickCommentReplayGuardTest extends E2eTestCase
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

    /** The version token the Quick changes card embeds for $taskId. */
    private function quickVersionToken(int $taskId): string
    {
        $body = $this->adminSession()->taskPage($taskId)->body;
        $this->assertSame(1, preg_match('/name="task_version" value="([^"]+)"/', $body, $m), 'The quick card embeds the version token.');
        return $m[1];
    }

    private function commentCount(int $taskId): int
    {
        return (int)TestServer::pdo()->query("SELECT COUNT(*) FROM comments WHERE task_id=$taskId")->fetchColumn();
    }

    private function eventCount(int $taskId): int
    {
        return (int)TestServer::pdo()->query("SELECT COUNT(*) FROM task_history WHERE task_id=$taskId AND id > 1")->fetchColumn();
    }

    public function test_a_duplicated_comment_only_submit_writes_one_row_and_refuses_the_replay(): void
    {
        // The #47 reduced card's own shape - and the door a mangled serving
        // layer duplicate rides (field keys dropped, no version guard by
        // design). The first submit lands; the identical bytes a second time
        // are a replay: refused whole, visibly, with nothing written.
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Replay probe');

        $first = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => 'One submit, one row - the guard exists because this POST can arrive twice.',
        ]);
        $this->assertSame(302, $first->status, 'The first submit lands normally.');
        $this->assertSame(1, $this->commentCount($taskId), 'The first submit wrote its comment row.');
        $eventsAfterFirst = $this->eventCount($taskId);
        // #147: the create's auto-assign event rides before the comment's own row.
        $this->assertSame(2, $eventsAfterFirst, 'The first submit wrote exactly its comment event (after the create engine event).');
        // Follow the real round-trip: the browser lands on the redirect, which
        // consumes the first save's success flash - without this GET the stale
        // ribbon would ride the refusal render and blur the no-false-success pin.
        $this->adminSession()->get('/?page=task&id=' . $taskId);

        $replay = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => 'One submit, one row - the guard exists because this POST can arrive twice.',
        ]);
        $this->assertSame(200, $replay->status, 'The replay does not redirect - the save was refused.');
        $this->assertStringContainsString('refused as an idempotent replay', $replay->body, 'The refusal names what happened.');
        $this->assertStringContainsString('Status save failed:', $replay->body, 'The refusal is the #196 marker - no false success.');
        $cardPos = strpos($replay->body, 'id="quick-changes"');
        $markerPos = strpos($replay->body, 'data-tb-status-save-error');
        $bannerPos = strpos($replay->body, 'refused as an idempotent replay', $cardPos);
        $this->assertNotFalse($cardPos);
        $this->assertNotFalse($markerPos);
        $this->assertNotFalse($bannerPos);
        $this->assertTrue($cardPos < $markerPos && $markerPos < $bannerPos, 'The refusal renders inside the Quick changes card.');
        $this->assertStringNotContainsString('Comment added.', $replay->body, 'No success ribbon for the refused replay.');

        $this->assertSame(1, $this->commentCount($taskId), 'AC1: one submit can never produce two comment rows.');
        $this->assertSame($eventsAfterFirst, $this->eventCount($taskId), 'The replay wrote no history row either.');

        // The marker is the failed request's own: a follow-up GET renders honestly.
        $page = $this->adminSession()->get('/?page=task&id=' . $taskId);
        $this->assertStringNotContainsString('data-tb-status-save-error', $page->body, 'No stale refusal survives a refresh.');

        // The guard does not stick: different prose from the same author lands normally.
        $second = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => 'Different prose lands right after the refusal.',
        ]);
        $this->assertSame(302, $second->status, 'A different comment is real content, not a replay.');
        $this->assertSame(2, $this->commentCount($taskId), 'The different comment wrote its row.');
    }

    public function test_a_replayed_unchanged_pick_with_comment_refuses_inside_the_full_save(): void
    {
        // The #96 specimen's exact byte shape on the full branch: a combined
        // save whose pickers already match the ticket (status + roster
        // unchanged) plus the comment. The token it carries stays CURRENT
        // after the save (nothing the write touches goes stale), so the #13
        // guard passes a byte-identical duplicate straight through - without
        // the probe the duplicate insert is exactly the reported evidence:
        // two identical rows, one status change... which here is no change
        // at all, because the first save already moved nothing.
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Unchanged pick replay', ['assignees' => [(string)$workerId]]);
        $token = $this->quickVersionToken($taskId);

        $fields = [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => 'Unchanged pick + comment - the shape the reported duplicate rode.',
            'status_id' => '1', 'assignees' => [(string)$workerId],
            'task_version' => $token,
        ];
        $first = $this->adminSession()->post('/?page=task&id=' . $taskId, $fields);
        $this->assertSame(302, $first->status, 'The unchanged pick with a comment is a real save (#207).');
        $this->assertSame(1, $this->commentCount($taskId), 'The first save wrote its comment row.');
        $this->adminSession()->get('/?page=task&id=' . $taskId); // consume the first save's flash, like the redirect's landing GET does

        $replay = $this->adminSession()->post('/?page=task&id=' . $taskId, $fields);
        $this->assertSame(200, $replay->status, 'The byte-identical duplicate is refused.');
        $this->assertStringContainsString('refused as an idempotent replay', $replay->body, 'The refusal names the replay.');
        $this->assertSame(1, $this->commentCount($taskId), 'No duplicate comment row.');
        $this->assertSame(1, $this->eventCount($taskId), 'No duplicate history event.');

        // The refusal must not eat a legitimate next step: fresh prose with
        // the SAME (still current) pick lands normally.
        $fields['body'] = 'A fresh note rides the same pick and lands.';
        $next = $this->adminSession()->post('/?page=task&id=' . $taskId, $fields);
        $this->assertSame(302, $next->status, 'A new comment with the same pick is not a replay.');
        $this->assertSame(2, $this->commentCount($taskId), 'The fresh comment wrote its row.');
    }

    public function test_a_replayed_combined_save_never_repeats_the_status_event(): void
    {
        // A full save that DID move a field, replayed without the token (the
        // scripted-integration shape, and the mangled duplicate's shape when
        // only the version key is lost): the save lands once, the replay is
        // refused by the probe inside the transaction - one comment row, one
        // status event, exactly the AC2 pin.
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Combined replay', ['assignees' => [(string)$workerId]]);

        $fields = [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => 'Status move with a note - the duplicate must not repeat either.',
            'status_id' => '2', 'assignees' => [(string)$workerId],
        ];
        $first = $this->adminSession()->post('/?page=task&id=' . $taskId, $fields);
        $this->assertSame(302, $first->status, 'The combined save lands.');
        $this->assertSame(1, $this->commentCount($taskId), 'One comment row.');
        $this->assertSame(3, $this->eventCount($taskId), 'Comment event + save sentence + the status field row - the roster pick was unchanged, no assignees row.');
        $this->adminSession()->get('/?page=task&id=' . $taskId); // consume the first save's flash, like the redirect's landing GET does

        $replay = $this->adminSession()->post('/?page=task&id=' . $taskId, $fields);
        $this->assertSame(200, $replay->status, 'The replay is refused.');
        $this->assertStringContainsString('refused as an idempotent replay', $replay->body, 'The refusal is visible.');
        $this->assertSame(1, $this->commentCount($taskId), 'AC2: the second identical POST writes no duplicate row.');
        $this->assertSame(3, $this->eventCount($taskId), 'No duplicate status event, no duplicate comment event.');
        $this->assertSame('IN PROGRESS', (string)TestServer::pdo()->query("SELECT s.name FROM tasks t JOIN statuses s ON s.id=t.status_id WHERE t.id=$taskId")->fetchColumn(), 'The status sits exactly where the first save left it.');
        $this->assertStringNotContainsString('Comment added, status and assignees updated.', $replay->body, 'No false success ribbon for the refused replay.');
    }

    public function test_the_replay_guard_is_scoped_to_task_author_body_and_window(): void
    {
        // The three scopes that keep real content landable, plus the window
        // release valve: another agent's identical prose, the same words on a
        // different ticket, different prose from the same author - and the
        // deliberately re-typed identical comment once the window has passed.
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Scope probe', ['assignees' => [(string)$workerId]]);
        $otherId = $this->adminSession()->createTask('Scope probe, other ticket');
        $body = 'Ack.';

        $first = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId, 'body' => $body,
        ]);
        $this->assertSame(302, $first->status, 'The original lands.');

        // Another author's identical prose on the same ticket is real content.
        $worker = new AppSession('worker', 'WorkerPass12345');
        $fromWorker = $worker->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId, 'body' => $body,
        ]);
        $this->assertSame(302, $fromWorker->status, 'The same words from another author are not a replay.');
        $this->assertSame(2, $this->commentCount($taskId), 'The second author wrote their row.');

        // The same author, same words, different ticket - not a replay either.
        $onOther = $this->adminSession()->post('/?page=task&id=' . $otherId, [
            'action' => 'quick_task_changes', 'id' => (string)$otherId, 'body' => $body,
        ]);
        $this->assertSame(302, $onOther->status, 'The guard is scoped to the ticket.');
        $this->assertSame(1, $this->commentCount($otherId), 'The other ticket got its own row.');

        // Window release valve: rewind the author's row past the window and
        // the identical text is a deliberate repost - it lands as its own row.
        TestServer::pdo()->exec('UPDATE comments SET created_at=' . (time() - 601) . ' WHERE task_id=' . $taskId . ' AND user_id=1');
        $reposted = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId, 'body' => $body,
        ]);
        $this->assertSame(302, $reposted->status, 'Outside the window the identical text is a deliberate repost.');
        $this->assertSame(3, $this->commentCount($taskId), 'The deliberate repost wrote its own row.');
    }
}
