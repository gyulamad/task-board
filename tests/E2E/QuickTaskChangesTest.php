<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #170: the Quick changes card carries ONE form with ONE save button -
 * the status select and the assignees multi-select post together as the
 * quick_task_changes action, so the two values can be changed in a single
 * save (#153 shipped them as two separate forms that could never be saved
 * together). The combined action keeps the full save's server-side
 * discipline: the same validation, one field-level audit row per changed
 * field and one event row in the same sentence shape a full save composes
 * for several fields, no row at all on an unchanged pick, and archived
 * tasks stay read-only.
 */
final class QuickTaskChangesTest extends E2eTestCase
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

    public function test_the_task_view_offers_one_quick_form_with_a_single_save_button(): void
    {
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Quick target', ['assignees' => [(string)$workerId]]);

        $page = $this->adminSession()->taskPage($taskId);
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('id="quick-changes"', $page->body, 'The Quick changes card is rendered.');
        $this->assertStringContainsString('name="action" value="quick_task_changes"', $page->body, 'The card posts the combined quick action.');
        // #47: the card is comment-only now - the pickers left it (the status
        // and the roster are set with the ticket's #296/#297 click editors).
        $this->assertStringNotContainsString('name="status_id" id="tb-quick-status"', $page->body, 'The status select left the card.');
        $this->assertStringNotContainsString('name="assignees[]" id="tb-quick-assignees"', $page->body, 'The assignees picker left the card.');
        $this->assertStringContainsString('status and the assignees are set with the ticket', $page->body, 'The card intro names the successor surfaces.');
        // #195: the card is named for what it does - the heading and the one
        // save button both say "Add comment".
        $this->assertStringContainsString('<h2 class="h5">Add comment</h2>', $page->body, 'The card heading says Add comment.');
        $this->assertStringContainsString('>Add comment</button>', $page->body, 'One save button serves the comment box, labeled for the action.');
        $this->assertSame(1, substr_count($page->body, '>Add comment</button>'), 'Exactly one save button renders on a live task page.');
        $this->assertStringNotContainsString('Save changes', $page->body, 'The generic Save changes label is gone from the card.');
        $this->assertStringContainsString('name="body" rows="3" id="tb-quick-comment"', $page->body, 'The #207 comment box lives in the card.');
        $this->assertStringContainsString('Optional - an empty box saves nothing.', $page->body, 'The comment box is optional and says so.');
        $this->assertStringContainsString('data-tb-save-guard', $page->body, 'The #47 save-guard watchdog arms the card\'s save.');
        $this->assertStringContainsString('data-tb-save-error', $page->body, 'The card carries the #47 failure box.');
        $this->assertStringNotContainsString('quick_task_status', $page->body, 'The #153 status-only form is gone.');
        $this->assertStringNotContainsString('quick_task_assignees', $page->body, 'The #153 assignees-only form is gone.');
        $this->assertStringNotContainsString('name="action" value="comment"', $page->body, 'The standalone #153 comment form is gone from a live task - the card is the only save (#207).');
        $cardStart = (int)strpos($page->body, 'id="quick-changes"');
        $cardEnd = (int)strpos($page->body, '<h2 class="h5">Attachments</h2>');
        $card = substr($page->body, $cardStart, $cardEnd - $cardStart);
        $this->assertSame(1, substr_count($card, '<form'), 'Exactly one form lives in the card.');
        $this->assertSame(1, substr_count($card, 'type="submit"') + substr_count($card, '<button'), 'Exactly one save button lives in the card.');
        $this->assertSame(0, substr_count($card, '<select'), 'No picker select renders in the card anymore.');
    }

    public function test_the_quick_changes_card_carries_the_comment_box_and_keeps_its_place(): void
    {
        // #153 v2: on a phone the right sidebar stacks UNDER the main column,
        // so the pickers buried at the very bottom of the page behind every
        // comment, attachment and history row. The card lives in the main
        // column immediately after the Comments card - the DOM order pins the
        // placement. #170 merged the two pickers into one form; #207 moves
        // the comment box into the same form, so the order becomes
        // Comments card (list only) -> Quick changes (comment + pickers,
        // one save) -> Attachments, and the sidebar (Relationships) comes
        // after the card again. An archived task keeps the old comment-only
        // form in the Comments card, because its Quick changes card is not
        // rendered at all - no capability the page had before #207 is lost.
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Placement probe');

        $page = $this->adminSession()->taskPage($taskId);
        $this->assertSame(200, $page->status);
        $commentsCardAt = strpos($page->body, 'id="comments"');
        $commentBoxAt = strpos($page->body, 'id="tb-quick-comment"');
        $quickChangesAt = strpos($page->body, 'id="quick-changes"');
        $attachmentsAt = strpos($page->body, '<h2 class="h5">Attachments</h2>');
        $relationshipsAt = strpos($page->body, '<h2 class="h5">Relationships</h2>');
        $this->assertNotFalse($commentsCardAt, 'The Comments card renders.');
        $this->assertNotFalse($commentBoxAt, 'The comment box renders inside the card.');
        $this->assertNotFalse($quickChangesAt, 'The Quick changes card renders.');
        $this->assertNotFalse($attachmentsAt, 'The Attachments card renders.');
        $this->assertNotFalse($relationshipsAt, 'The Relationships card renders.');
        $this->assertGreaterThan($commentsCardAt, $quickChangesAt, 'The card is below the Comments card.');
        $this->assertGreaterThan($quickChangesAt, $commentBoxAt, 'The comment box lives inside the card.');
        $this->assertGreaterThan($quickChangesAt, $attachmentsAt, 'The card stays before the Attachments card.');
        $this->assertGreaterThan($quickChangesAt, $relationshipsAt, 'The card is out of the right sidebar: Relationships renders after it.');
        $this->assertStringNotContainsString('card p-4 mt-4" id="quick-changes"', $page->body, 'The card no longer rides the sidebar spacing.');

        // The archived page is the one place the old comment-only form still
        // renders (the read-only card is gone there) - and it is still the
        // only form on that page.
        $admin = $this->adminSession();
        $archivedId = $admin->createTask('Archived placement');
        $admin->post('/?page=task&id=' . $archivedId, ['action' => 'archive_task', 'id' => (string)$archivedId, 'return' => '?']);
        $archivedPage = $admin->taskPage($archivedId);
        $this->assertStringNotContainsString('id="quick-changes"', $archivedPage->body, 'The card is not rendered on an archived task.');
        $this->assertStringNotContainsString('id="tb-quick-comment"', $archivedPage->body, 'The merged comment box renders only with the card.');
        $this->assertStringContainsString('name="action" value="comment"', $archivedPage->body, 'The archived task keeps its comment box.');
        $this->assertSame(1, substr_count($archivedPage->body, 'Add comment'), 'Exactly one comment form renders on the archived page - the same one it had before #207.');
        $this->assertStringNotContainsString('name="action" value="quick_task_changes"', $archivedPage->body, 'No quick card save renders on the archived page.');
    }

    public function test_one_save_moves_status_and_roster_together(): void
    {
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $peerId = $this->createUser('peer', 'Peer User', 'PeerPass123456');
        $taskId = $this->adminSession()->createTask('One save', ['assignees' => [(string)$workerId]]);

        $response = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '2', 'assignees' => [(string)$peerId, (string)$workerId],
        ]);
        $this->assertSame(302, $response->status, 'The quick save redirects back to the task.');
        $this->assertStringContainsString('page=task&id=' . $taskId, (string)$response->header('location'));

        $page = $this->adminSession()->taskPage($taskId);
        $this->assertStringContainsString('Status and assignees updated.', $page->body, 'The confirmation ribbon renders.');
        $this->assertStringContainsString('The followings are changed: Status, Assignees.', $this->adminSession()->get('/?page=task_history&task=' . $taskId)->body, 'The event summary renders on the per-ticket history list (#142).');
        $eventDetails = (string)TestServer::pdo()->query("SELECT details FROM task_history WHERE task_id=$taskId AND event='Task updated' AND field IS NULL ORDER BY id")->fetchColumn();
        $this->assertSame('The followings are changed: Status, Assignees. Status changed from "TODO" to "IN PROGRESS"; Assignees changed from "Worker User" to "Peer User, Worker User".', $eventDetails, 'The event sentence matches the full save shape for several fields - pinned on the audit row, the page cuts details at 100 chars (#80).');

        $rows = TestServer::pdo()->query("SELECT event, field, old_value, new_value FROM task_history WHERE task_id=$taskId AND id > 1 ORDER BY id")->fetchAll();
        $this->assertCount(3, $rows, 'Exactly one event row and one field row per changed field are written.');
        $this->assertSame('Task updated', $rows[0]['event']);
        $this->assertSame('status', $rows[1]['field']);
        $this->assertSame('TODO', $rows[1]['old_value']);
        $this->assertSame('IN PROGRESS', $rows[1]['new_value']);
        $this->assertSame('assignees', $rows[2]['field']);
        $this->assertSame('Worker User', $rows[2]['old_value']);
        $this->assertSame('Peer User, Worker User', $rows[2]['new_value'], 'The new roster is recorded in pick order.');
        $this->assertSame('IN PROGRESS', (string)TestServer::pdo()->query("SELECT s.name FROM tasks t JOIN statuses s ON s.id=t.status_id WHERE t.id=$taskId")->fetchColumn(), 'The status really moved.');
        $this->assertSame('2', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM task_assignees WHERE task_id=$taskId")->fetchColumn(), 'Both assignees are stored.');

        $notifications = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM notifications WHERE user_id=$peerId AND task_id=$taskId")->fetchColumn();
        $this->assertGreaterThan(0, $notifications, 'The fresh assignee is notified (#58), like a full save would.');
    }

    public function test_a_status_only_quick_save_keeps_the_single_field_sentence(): void
    {
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Status only', ['assignees' => [(string)$workerId]]);

        $response = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '2', 'assignees' => [(string)$workerId],
        ]);
        $this->assertSame(302, $response->status);
        $page = $this->adminSession()->taskPage($taskId);
        $this->assertStringContainsString('Status updated.', $page->body, 'The confirmation names the field that moved.');
        $tbList = $this->adminSession()->get('/?page=task_history&task=' . $taskId);
        $this->assertStringContainsString('The followings are changed: Status. Status changed from &quot;TODO&quot; to &quot;IN PROGRESS&quot;.', $tbList->body, 'The single-field event sentence is byte-identical to the pre-#170 quick move, on the per-ticket history list (#142).');
        $this->assertStringContainsString('Field &quot;status&quot;: from &quot;TODO&quot; to &quot;IN PROGRESS&quot;', $tbList->body, 'The field-level audit row renders on the per-ticket history list (#142).');

        $rows = TestServer::pdo()->query("SELECT event, field FROM task_history WHERE task_id=$taskId AND id > 1 ORDER BY id")->fetchAll();
        $this->assertCount(2, $rows, 'Exactly the event row and the status field row are written.');
        $this->assertSame('status', $rows[1]['field']);
        $this->assertSame('1', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM task_assignees WHERE task_id=$taskId AND user_id=$workerId")->fetchColumn(), 'An unchanged roster is not rewritten.');
    }

    public function test_an_assignees_only_quick_save_rewrites_the_roster(): void
    {
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $peerId = $this->createUser('peer', 'Peer User', 'PeerPass123456');
        $taskId = $this->adminSession()->createTask('Roster rewrite', ['assignees' => [(string)$workerId]]);

        $response = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '1', 'assignees' => [(string)$peerId, (string)$workerId],
        ]);
        $this->assertSame(302, $response->status);
        $page = $this->adminSession()->taskPage($taskId);
        $this->assertStringContainsString('Assignees updated.', $page->body);
        $this->assertSame('TODO', (string)TestServer::pdo()->query("SELECT s.name FROM tasks t JOIN statuses s ON s.id=t.status_id WHERE t.id=$taskId")->fetchColumn(), 'An unchanged status is not rewritten.');

        $rows = TestServer::pdo()->query("SELECT field, old_value, new_value FROM task_history WHERE task_id=$taskId AND field IS NOT NULL ORDER BY id")->fetchAll();
        $this->assertCount(1, $rows, 'One field-level audit row records the roster change.');
        $this->assertSame('assignees', $rows[0]['field']);
        $this->assertSame('Worker User', $rows[0]['old_value']);
        $this->assertSame('Peer User, Worker User', $rows[0]['new_value'], 'The new roster is recorded in pick order.');

        // Unassigning everybody: an empty multi-select submission (no key at
        // all) leaves the task unassigned and the audit says so. #147: the
        // unassigning save hands the task to the auto pool - scope every
        // account out of this status, so the resolved pool is empty and the
        // roster really lands empty.
        $stNow = (int)TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $taskId)->fetchColumn();
        $stOther = (int)TestServer::pdo()->query('SELECT MAX(id) FROM statuses')->fetchColumn();
        $stOther = $stOther === $stNow ? $stOther - 1 : $stOther;
        $scopeIns = TestServer::pdo()->prepare('INSERT INTO user_scopes(user_id,scope_type,scope_id) VALUES(?,?,?)');
        foreach ([$workerId, $peerId, 1] as $uid) { $scopeIns->execute([$uid, 'status', $stOther]); }
        $response = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId, 'status_id' => '1',
        ]);
        $this->assertSame(302, $response->status);
        $page = $this->adminSession()->taskPage($taskId);
        $this->assertStringContainsString('Unassigned', $page->body);
        $this->assertSame('0', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM task_assignees WHERE task_id=$taskId")->fetchColumn());
        $rows = TestServer::pdo()->query("SELECT old_value, new_value FROM task_history WHERE task_id=$taskId AND field='assignees' ORDER BY id")->fetchAll();
        // The unassign records the roster AS STORED: the pick order of the
        // previous change lives only in that row's sentence, the table itself
        // keeps the rows in its (task_id, user_id) primary-key order - the
        // same table-order read the full save's audit uses for old names.
        $this->assertSame('Worker User, Peer User', $rows[1]['old_value']);
        $this->assertSame('—', $rows[1]['new_value'], 'The empty roster is recorded as the em dash, like a full save writes it.');
    }

    public function test_the_assignees_only_quick_save_notifies_the_new_assignee(): void
    {
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Notify the pick');

        $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '1', 'assignees' => [(string)$workerId],
        ]);

        $notifications = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM notifications WHERE user_id=$workerId AND task_id=$taskId")->fetchColumn();
        $this->assertGreaterThan(0, $notifications, 'The fresh assignee is notified (#58), like a full save would.');
    }

    public function test_an_unchanged_quick_save_writes_no_history_row(): void
    {
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Steady pick', ['assignees' => [(string)$workerId]]);

        $before = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM task_history WHERE task_id=$taskId")->fetchColumn();
        $response = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '1', 'assignees' => [(string)$workerId],
        ]);
        $this->assertSame(302, $response->status);
        $page = $this->adminSession()->taskPage($taskId);
        $this->assertStringContainsString('Nothing changed.', $page->body, 'The no-op says so honestly.');
        $after = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM task_history WHERE task_id=$taskId")->fetchColumn();
        $this->assertSame($before, $after, 'A no-op writes no row.');
    }

    public function test_one_save_commits_the_comment_and_the_field_changes_together(): void
    {
        // #207: the report - filling the comment box and changing the status
        // and the assignee saved EITHER the comment OR the fields, because
        // the page carried two forms with two save buttons. The merged card
        // posts one request: the comment row writes inside the very
        // transaction that moves the status and the roster, the history
        // keeps both events (the comment's own row plus the full save's
        // sentence), the ribbon names both and the redirect lands on the
        // comment anchor.
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $peerId = $this->createUser('peer', 'Peer User', 'PeerPass123456');
        $taskId = $this->adminSession()->createTask('One save, everything', ['assignees' => [(string)$workerId]]);

        $response = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => 'Ship it after the status move - recorded in the same save.',
            'status_id' => '2', 'assignees' => [(string)$peerId, (string)$workerId],
        ]);
        $this->assertSame(302, $response->status, 'The combined save redirects back to the task.');
        $this->assertStringContainsString('page=task&id=' . $taskId . '#comments', (string)$response->header('location'), 'A save that carried a comment lands on the comment anchor.');

        $page = $this->adminSession()->taskPage($taskId);
        $this->assertStringContainsString('Comment added, status and assignees updated.', $page->body, 'The ribbon names the comment and the fields.');
        $this->assertStringContainsString('Ship it after the status move - recorded in the same save.', $page->body, 'The comment renders in the thread.');

        $comment = TestServer::pdo()->query("SELECT user_id, body FROM comments WHERE task_id=$taskId ORDER BY id")->fetchAll();
        $this->assertCount(1, $comment, 'Exactly one comment row was written by the combined save.');
        $this->assertSame('Ship it after the status move - recorded in the same save.', $comment[0]['body']);

        $events = TestServer::pdo()->query("SELECT event, field FROM task_history WHERE task_id=$taskId AND id > 1 ORDER BY id")->fetchAll();
        $this->assertCount(4, $events, 'The comment event, the save event and one field row per changed field.');
        $this->assertSame('Comment added', $events[0]['event'], 'The comment event is written first.');
        $this->assertSame('Task updated', $events[1]['event'], 'The full save event keeps the #170 sentence shape.');
        $this->assertSame('status', $events[2]['field']);
        $this->assertSame('assignees', $events[3]['field']);
        $this->assertSame('IN PROGRESS', (string)TestServer::pdo()->query("SELECT s.name FROM tasks t JOIN statuses s ON s.id=t.status_id WHERE t.id=$taskId")->fetchColumn(), 'The status really moved in the same save.');
        $this->assertSame('2', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM task_assignees WHERE task_id=$taskId")->fetchColumn(), 'The roster really moved in the same save.');

        $notifications = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM notifications WHERE user_id=$peerId AND task_id=$taskId")->fetchColumn();
        $this->assertGreaterThan(0, $notifications, 'The fresh assignee still gets the #58 ping from the combined save.');
    }

    public function test_a_comment_only_quick_save_saves_without_touching_the_fields(): void
    {
        // #207: an unchanged pick WITH a comment is a real save (the
        // comment) - the pre-#207 "Nothing changed." no-op applies only to a
        // fully empty save. No field row is written, the pickers' values
        // stay exactly as they were.
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Just the comment', ['assignees' => [(string)$workerId]]);

        $response = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => 'Status stays TODO, but this note is saved.',
            'status_id' => '1', 'assignees' => [(string)$workerId],
        ]);
        $this->assertSame(302, $response->status);
        $this->assertStringContainsString('#comments', (string)$response->header('location'));

        $page = $this->adminSession()->taskPage($taskId);
        $this->assertStringContainsString('Comment added.', $page->body, 'A comment-only save says exactly what it saved.');
        $this->assertStringNotContainsString('Status updated.', $page->body, 'No field ribbon for an untouched pick.');
        $this->assertStringContainsString('Status stays TODO, but this note is saved.', $page->body, 'The comment renders in the thread.');

        $events = TestServer::pdo()->query("SELECT event, field FROM task_history WHERE task_id=$taskId AND id > 1 ORDER BY id")->fetchAll();
        $this->assertCount(1, $events, 'Exactly the comment event is written.');
        $this->assertSame('Comment added', $events[0]['event']);
        $this->assertSame('TODO', (string)TestServer::pdo()->query("SELECT s.name FROM tasks t JOIN statuses s ON s.id=t.status_id WHERE t.id=$taskId")->fetchColumn(), 'The status is untouched.');
        $this->assertSame('1', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM task_assignees WHERE task_id=$taskId")->fetchColumn(), 'The roster is untouched.');
    }

    public function test_a_blank_comment_with_unchanged_pickers_is_still_a_no_op(): void
    {
        // #207: whitespace-only is still empty (the comment handler's trim
        // discipline) - the no-op contract bends by one case only: a real
        // comment. A blank box changes nothing and says so.
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Blank body', ['assignees' => [(string)$workerId]]);

        $before = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM task_history WHERE task_id=$taskId")->fetchColumn();
        $response = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => '   ', 'status_id' => '1', 'assignees' => [(string)$workerId],
        ]);
        $this->assertSame(302, $response->status);
        $page = $this->adminSession()->taskPage($taskId);
        $this->assertStringContainsString('Nothing changed.', $page->body, 'The blank box stays a no-op.');
        $after = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM task_history WHERE task_id=$taskId")->fetchColumn();
        $this->assertSame($before, $after, 'No row is written.');
        $this->assertSame('0', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM comments WHERE task_id=$taskId")->fetchColumn(), 'No comment row is written.');
    }

    public function test_a_failed_quick_save_leaves_no_comment_behind(): void
    {
        // #207: "saves all together" is atomic - a save that fails
        // validation (here: an unknown status) must not sneak the comment
        // into the thread while the fields refuse to move. The comment row
        // writes inside the same transaction as the field writes, and the
        // validation throws before any write starts.
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('No partial saves', ['assignees' => [(string)$workerId]]);

        $response = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => 'This must not survive a failed save.',
            'status_id' => '999', 'assignees' => [(string)$workerId],
        ]);
        $this->assertSame(200, $response->status, 'The failure re-renders the task page with the error.');
        $this->assertStringContainsString('Choose a valid status.', $response->body);
        $this->assertSame('0', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM comments WHERE task_id=$taskId")->fetchColumn(), 'No comment row survives a failed save.');
        $this->assertStringNotContainsString('This must not survive a failed save.', $response->body, 'The unsaved comment renders nowhere.');
        $this->assertSame('TODO', (string)TestServer::pdo()->query("SELECT s.name FROM tasks t JOIN statuses s ON s.id=t.status_id WHERE t.id=$taskId")->fetchColumn(), 'The status is untouched.');
        $this->assertSame('1', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM task_assignees WHERE task_id=$taskId")->fetchColumn(), 'The roster is untouched.');
    }

    public function test_the_quick_form_refuses_an_unknown_status(): void
    {
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Bad status', ['assignees' => [(string)$workerId]]);

        $response = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '999', 'assignees' => [(string)$workerId],
        ]);
        $this->assertSame(200, $response->status, 'The failure re-renders the task page with the error.');
        $this->assertStringContainsString('alert alert-danger', $response->body);
        $this->assertStringContainsString('Choose a valid status.', $response->body);
        $this->assertSame('TODO', (string)TestServer::pdo()->query("SELECT s.name FROM tasks t JOIN statuses s ON s.id=t.status_id WHERE t.id=$taskId")->fetchColumn(), 'The status is untouched.');
        $this->assertSame('1', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM task_assignees WHERE task_id=$taskId")->fetchColumn(), 'The roster is untouched.');
    }

    public function test_the_quick_form_refuses_invalid_assignees(): void
    {
        $this->adminSession();
        // #147: SQL fixture - the form create would auto-assign the task and
        // this test pins the refused save's untouched EMPTY roster.
        $taskId = $this->sqlTask('Bad roster');

        $response = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '2', 'assignees' => ['999'],
        ]);
        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('alert alert-danger', $response->body);
        $this->assertStringContainsString('Choose valid assignees.', $response->body);
        $this->assertSame('TODO', (string)TestServer::pdo()->query("SELECT s.name FROM tasks t JOIN statuses s ON s.id=t.status_id WHERE t.id=$taskId")->fetchColumn(), 'The status is untouched when the roster fails validation.');
        $this->assertSame('0', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM task_assignees WHERE task_id=$taskId")->fetchColumn(), 'The roster is untouched.');
    }

    public function test_archived_tasks_stay_read_only_for_the_quick_form(): void
    {
        $admin = $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $admin->createTask('Archived quick', ['assignees' => [(string)$workerId]]);

        $admin->post('/?page=task&id=' . $taskId, ['action' => 'archive_task', 'id' => (string)$taskId, 'return' => '?']);
        $page = $admin->taskPage($taskId);
        $this->assertStringNotContainsString('id="quick-changes"', $page->body, 'The card is not rendered on an archived task.');
        $this->assertStringNotContainsString('name="status_id" id="tb-quick-status"', $page->body);

        $response = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '2', 'assignees' => ['1'],
        ]);
        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('This task is archived and read-only. Restore it from the archive first.', $response->body, 'The server-side guard refuses the save.');
        $this->assertSame('TODO', (string)TestServer::pdo()->query("SELECT s.name FROM tasks t JOIN statuses s ON s.id=t.status_id WHERE t.id=$taskId")->fetchColumn());
        $this->assertSame('1', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM task_assignees WHERE task_id=$taskId")->fetchColumn());
    }

    public function test_a_plain_user_can_use_the_quick_form_like_the_edit_form(): void
    {
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Plain powers');

        $worker = new AppSession('worker', 'WorkerPass12345');
        $page = $worker->taskPage($taskId);
        $this->assertStringContainsString('id="quick-changes"', $page->body, 'The quick powers mirror the edit form: every signed-in user gets them.');

        $response = $worker->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '2', 'assignees' => [(string)$workerId],
        ]);
        $this->assertSame(302, $response->status);
        $this->assertSame('IN PROGRESS', (string)TestServer::pdo()->query("SELECT s.name FROM tasks t JOIN statuses s ON s.id=t.status_id WHERE t.id=$taskId")->fetchColumn());
        $this->assertSame('1', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM task_assignees WHERE task_id=$taskId AND user_id=$workerId")->fetchColumn());
    }

    public function test_the_quick_form_refuses_an_unknown_task(): void
    {
        $admin = $this->adminSession();
        $response = $admin->post('/?page=task&id=9999', [
            'action' => 'quick_task_changes', 'id' => '9999',
            'status_id' => '2', 'assignees' => ['1'],
        ]);
        $this->assertSame(404, $response->status, 'The re-rendered task page 404s for a missing task.');
        $this->assertStringContainsString('Task not found.', $response->body);
    }

    public function test_a_failed_quick_save_is_visible_where_the_status_is_displayed(): void
    {
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Failed save marker');

        $response = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '999', 'assignees' => [],
        ]);
        $this->assertSame(200, $response->status, 'The failure re-renders the task page as before.');
        $this->assertStringContainsString('Choose a valid status.', $response->body);
        // #196: the failure must be visible WHERE THE STATUS IS DISPLAYED - inside the Quick changes
        // card, right above the pickers that still show the saved values, not only in the page banner.
        $this->assertStringContainsString('data-tb-status-save-error', $response->body, 'The card carries the failure marker.');
        $cardPos = strpos($response->body, 'id="quick-changes"');
        $markerPos = strpos($response->body, 'data-tb-status-save-error');
        $bannerPos = strpos($response->body, 'Status save failed:');
        $this->assertNotFalse($cardPos);
        $this->assertNotFalse($markerPos);
        $this->assertNotFalse($bannerPos);
        $this->assertTrue($cardPos < $markerPos && $markerPos < $bannerPos, 'The marker renders inside the Quick changes card, before its failure message body.');
        $this->assertStringContainsString('The ticket\'s pickers show the values that are actually saved.', $response->body);
        $this->assertSame('TODO', (string)TestServer::pdo()->query("SELECT s.name FROM tasks t JOIN statuses s ON s.id=t.status_id WHERE t.id=$taskId")->fetchColumn(), 'The status is untouched.');

        // The marker is the failed request's own: a follow-up GET renders the page honestly, no stale
        // failure can survive a refresh (agents scanning the board read the CURRENT state, always).
        $page = $this->adminSession()->get('/?page=task&id=' . $taskId);
        $this->assertStringNotContainsString('data-tb-status-save-error', $page->body, 'No stale marker on a fresh page load.');
    }

    public function test_a_successful_quick_save_shows_no_failure_marker(): void
    {
        $this->adminSession();
        // Release composition of #196 (its first-ever suite run caught the
        // fixture): the empty selection only counts as an assignee change
        // when the task actually had one - an empty-to-empty save changes
        // nothing and honestly flashes 'Status updated.' (the handler's
        // changed-fields contract). The worker is assigned first, so this
        // save really changes both pickers and the combined flash is the
        // honest expectation.
        $workerId = $this->createUser('cleanmarker', 'Clean Marker Worker', 'CleanMarkerPass123');
        $taskId = $this->adminSession()->createTask('Clean save marker', ['assignees' => [(string)$workerId]]);

        $response = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '2', 'assignees' => [],
        ]);
        $this->assertSame(302, $response->status);
        $page = $this->adminSession()->get('/?page=task&id=' . $taskId);
        $this->assertStringNotContainsString('data-tb-status-save-error', $page->body, 'A successful save never shows a failure marker.');
        $this->assertStringContainsString('Status and assignees updated.', $page->body);
    }

    public function test_the_reduced_card_post_saves_the_comment_alone(): void
    {
        // #47: the reduced card posts the comment alone - no status_id and no
        // assignees key at all. The save writes exactly the comment row plus
        // its history event; the status and the roster stay untouched, and no
        // field ribbon claims otherwise.
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Reduced card save', ['assignees' => [(string)$workerId]]);

        $response = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => 'The reduced card posts exactly this and nothing else.',
        ]);
        $this->assertSame(302, $response->status, 'The comment-only save redirects back to the task.');
        $this->assertStringContainsString('page=task&id=' . $taskId . '#comments', (string)$response->header('location'), 'A save that carried a comment lands on the comment anchor.');

        $page = $this->adminSession()->taskPage($taskId);
        $this->assertStringContainsString('Comment added.', $page->body, 'The ribbon names exactly what saved.');
        $this->assertStringNotContainsString('Status updated.', $page->body, 'No field ribbon for a save that carried no fields.');
        $this->assertStringContainsString('The reduced card posts exactly this and nothing else.', $page->body, 'The comment renders in the thread.');

        $events = TestServer::pdo()->query("SELECT event, field FROM task_history WHERE task_id=$taskId AND id > 1 ORDER BY id")->fetchAll();
        $this->assertCount(1, $events, 'Exactly the comment event is written.');
        $this->assertSame('Comment added', $events[0]['event']);
        $this->assertSame('TODO', (string)TestServer::pdo()->query("SELECT s.name FROM tasks t JOIN statuses s ON s.id=t.status_id WHERE t.id=$taskId")->fetchColumn(), 'The status is untouched.');
        $this->assertSame('1', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM task_assignees WHERE task_id=$taskId")->fetchColumn(), 'The roster is untouched.');
    }

    public function test_a_concurrent_field_change_never_refuses_the_comment_only_save(): void
    {
        // #47: a comment is prose ABOUT the ticket, never a claim on its
        // fields - the comment-only save runs without the #13 version guard,
        // so a status move another agent lands while our page sits open can
        // never refuse (and silently cost) the comment. The full-save path
        // keeps its guard (pinned in TaskCollisionTest).
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Concurrent comment', ['assignees' => [(string)$workerId]]);

        $worker = new AppSession('worker', 'WorkerPass12345');
        $claim = $worker->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '2', 'assignees' => [(string)$workerId],
        ]);
        $this->assertSame(302, $claim->status, 'The concurrent claim lands first.');

        $response = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => 'Prose survives the concurrent field move.',
        ]);
        $this->assertSame(302, $response->status, 'The comment-only save is NOT refused by the concurrent change.');
        $page = $this->adminSession()->taskPage($taskId);
        $this->assertStringContainsString('Prose survives the concurrent field move.', $page->body, 'The comment landed.');
        $this->assertSame('IN PROGRESS', (string)TestServer::pdo()->query("SELECT s.name FROM tasks t JOIN statuses s ON s.id=t.status_id WHERE t.id=$taskId")->fetchColumn(), 'The concurrent field change stands.');
    }

    public function test_a_blank_reduced_card_save_is_still_a_no_op(): void
    {
        // #47: the reduced card's empty box changes nothing and says so -
        // the no-op contract of #170/#207 applies to the comment-only shape.
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Blank reduced save');

        $before = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM task_history WHERE task_id=$taskId")->fetchColumn();
        $response = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => '   ',
        ]);
        $this->assertSame(302, $response->status);
        $page = $this->adminSession()->taskPage($taskId);
        $this->assertStringContainsString('Nothing changed.', $page->body, 'The blank box stays a no-op.');
        $after = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM task_history WHERE task_id=$taskId")->fetchColumn();
        $this->assertSame($before, $after, 'No row is written.');
        $this->assertSame('0', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM comments WHERE task_id=$taskId")->fetchColumn(), 'No comment row is written.');
    }

    public function test_the_immediate_retry_after_a_failed_save_lands(): void
    {
        // #47 AC: an immediate retry after a failure works - no brick, fresh
        // page state handled, a second identical submit lands normally (the
        // report's third-attempt behaviour). The simulated failure here is a
        // validation refusal (the same 200 re-render a network-level failure
        // leaves the user on); the retry is the same button and the same
        // session-scoped CSRF token.
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Retry after failure');

        $failed = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'status_id' => '999', 'assignees' => ['1'],
        ]);
        $this->assertSame(200, $failed->status, 'The failure re-renders the page.');
        $this->assertStringContainsString('Choose a valid status.', $failed->body);

        $retry = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => 'The retry after the refused attempt lands normally.',
        ]);
        $this->assertSame(302, $retry->status, 'The second submit lands - no brick, no token regeneration needed.');
        $page = $this->adminSession()->taskPage($taskId);
        $this->assertStringContainsString('The retry after the refused attempt lands normally.', $page->body, 'The retried save wrote its comment.');
    }

    public function test_the_renamed_card_walks_the_comment_add_path(): void
    {
        // #195: the card is an "Add comment" card now (the heading and the
        // button label match the action); this walk covers the comment-add
        // path end to end on the renamed card - open the task, save a
        // comment through the card's own reduced shape (no status and no
        // assignees key ride the POST, the #47 comment-alone contract), and
        // find the comment on the page.
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Renamed card walk');

        $page = $this->adminSession()->taskPage($taskId);
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('<h2 class="h5">Add comment</h2>', $page->body, 'The card heading is renamed.');
        $this->assertStringContainsString('>Add comment</button>', $page->body, 'The save button is labeled for the action.');
        $this->assertStringNotContainsString('<h2 class="h5">Quick changes</h2>', $page->body, 'The old heading is gone.');
        $this->assertStringNotContainsString('Save changes', $page->body, 'The old button label is gone.');
        $this->assertStringContainsString('Add a comment without opening the edit form - the status and the assignees are set with the ticket', $page->body, 'The helper text stays accurate.');

        $save = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => 'Comment saved through the renamed Add comment card.',
        ]);
        $this->assertSame(302, $save->status, 'The comment-only save redirects back to the task.');
        $stored = (string)TestServer::pdo()->query("SELECT COUNT(*) FROM comments WHERE task_id=$taskId AND body LIKE '%renamed Add comment card%'")->fetchColumn();
        $this->assertSame('1', $stored, 'The comment row is stored once.');
        $after = $this->adminSession()->taskPage($taskId);
        $this->assertStringContainsString('Comment saved through the renamed Add comment card.', $after->body, 'The comment renders on the task page.');
    }
}

