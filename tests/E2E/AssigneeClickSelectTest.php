<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #297: the assignee label is click-and-selectable. On the task view,
 * the task list and the kanban cards the label is a button now; clicking it
 * opens the typeahead search select (the #237/#273 combobox pattern: all
 * options by default, a case-insensitive substring filter, keyboard
 * navigation that never steals the focus) and the save posts the picked
 * roster to the dedicated set_task_assignees action - assignees-only, so the
 * save can never carry (and rewrite) a status value the rendering page went
 * stale on. The save keeps the quick save's (#170) full discipline: the same
 * validation, the sorted-roster no-op guard, one transaction, the audit row
 * plus the event sentence in the full save's shape, history after the commit
 * so the notified roster is the final one, and archived tasks stay read-only.
 *
 * The suite has no JS runner, so the editor's markup is pinned here: the
 * trigger shape on every surface, the one-per-request engine assets and the
 * users payload; the save contract is driven server-side through the real
 * POST. The JS behaviours themselves are verified live in a real browser on
 * the suite-booted app (see the task report).
 */
final class AssigneeClickSelectTest extends E2eTestCase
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

    private function assign(int $taskId, int $userId): void
    {
        $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_assignees', 'id' => (string)$taskId, 'assignees' => [(string)$userId],
        ]);
    }

    public function test_the_task_view_label_is_the_click_and_select_trigger_with_the_engine_served_once(): void
    {
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Pick target', ['assignees' => [(string)$workerId]]);

        $page = $this->adminSession()->taskPage($taskId);
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('<button type="button" class="tb-assignee-pick" data-tb-pick="assignees" data-tb-task-id="' . $taskId . '" data-tb-selected="[' . $workerId . ']"', $page->body, 'The Assignees label is the editor trigger carrying the picked roster.');
        $this->assertStringContainsString('title="Click to edit the assignees"', $page->body, 'The trigger explains itself.');
        $this->assertStringContainsString('aria-haspopup="dialog"', $page->body, 'The trigger announces the editor it opens.');
        $this->assertStringContainsString('Worker User</span></button>', $page->body, 'The label markup inside the trigger is unchanged.');
        // The #170 quick card is untouched - the combined comment+status+assignees save keeps its only home.
        $this->assertStringContainsString('name="action" value="quick_task_changes"', $page->body, 'The quick-changes card still renders.');
        $this->assertStringNotContainsString('quick_task_assignees', $page->body, 'The #153 assignees-only form stays gone (#170 pin).');
        // One engine per request: the users payload and the engine script emit exactly once.
        // The needle is the full opening tag - the engine script's own querySelector
        // mentions data-tb-pick-users too, and that text occurrence must not count.
        $this->assertSame(1, substr_count($page->body, '<script type="application/json" data-tb-pick-users>'), 'The users payload emits exactly once.');
        $this->assertSame(1, substr_count($page->body, '<script data-tb-pick-engine>'), 'The engine script emits exactly once.');
        $this->assertStringContainsString('"id":' . $workerId . ',"name":"Worker User"', $page->body, 'The typeahead payload names every user.');
    }

    public function test_the_kanban_card_label_is_the_trigger_too(): void
    {
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Card pick', ['assignees' => [(string)$workerId], 'workflow_id' => $this->generalWfId()]);
        $bareId = $this->sqlTask('Bare card pick', ['workflow_id' => $this->generalWfId()]); // #147: SQL fixture keeps the card genuinely unassigned

        $board = $this->adminSession()->get('/?page=kanban');
        $this->assertSame(200, $board->status);
        $this->assertSame(1, substr_count($board->body, '<script type="application/json" data-tb-pick-users>'), 'The engine emits once per board render.');
        $this->assertSame(1, substr_count($board->body, '<script data-tb-pick-engine>'), 'The engine script emits once per board render.');
        $cardStart = (int)strpos($board->body, 'data-task-id="' . $taskId . '"');
        $this->assertGreaterThan(0, $cardStart, 'The task card renders.');
        $cardEnd = (int)strpos($board->body, 'data-task-id="' . $bareId . '"');
        $card = substr($board->body, $cardStart, ($cardEnd > $cardStart ? $cardEnd : $cardStart + 3000) - $cardStart);
        $this->assertStringContainsString('data-tb-pick="assignees" data-tb-task-id="' . $taskId . '" data-tb-selected="[' . $workerId . ']"', $card, 'The card\'s assignee line is the trigger with the picked roster.');
        $this->assertStringContainsString('Worker User</span></button>', $card, 'The names render inside the trigger.');
        $bareStart = (int)strpos($board->body, 'data-task-id="' . $bareId . '"');
        $bare = substr($board->body, $bareStart, $bareStart + 3000);
        $this->assertStringContainsString('data-tb-pick="assignees" data-tb-task-id="' . $bareId . '" data-tb-selected="[]"', $bare, 'An unassigned card is triggerable too.');
        $this->assertStringContainsString('>Unassigned</button>', $bare, 'The unassigned card keeps its historical label.');
    }

    public function test_the_task_list_cell_is_the_trigger_and_keeps_the_em_dash_when_empty(): void
    {
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('List pick', ['assignees' => [(string)$workerId]]);
        $bareId = $this->sqlTask('Bare list pick'); // #147: SQL fixture

        $list = $this->adminSession()->get('/?page=tasks&clear_search=1');
        $this->assertSame(200, $list->status);
        $this->assertSame(1, substr_count($list->body, '<script type="application/json" data-tb-pick-users>'), 'The engine emits once per list render.');
        $this->assertStringContainsString('data-tb-pick="assignees" data-tb-task-id="' . $taskId . '" data-tb-selected="[' . $workerId . ']"', $list->body, 'The Assignees cell is the trigger.');
        $this->assertStringContainsString('data-tb-pick="assignees" data-tb-task-id="' . $bareId . '" data-tb-selected="[]"', $list->body, 'An unassigned row is triggerable too.');
        $this->assertStringContainsString('>—</button>', $list->body, 'An empty cell keeps its historical em dash.');
    }

    public function test_the_save_rewrites_the_roster_through_the_dedicated_action(): void
    {
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $peerId = $this->createUser('peer', 'Peer User', 'PeerPass123456');
        $taskId = $this->adminSession()->createTask('Roster pick', ['assignees' => [(string)$workerId]]);
        $updatedAtBefore = (string)TestServer::pdo()->query("SELECT updated_at FROM tasks WHERE id=$taskId")->fetchColumn();

        $response = $this->adminSession()->post('/?page=kanban', [
            'action' => 'set_task_assignees', 'id' => (string)$taskId,
            'assignees' => [(string)$peerId, (string)$workerId], 'return' => '?page=kanban',
        ]);
        $this->assertSame(302, $response->status, 'The save redirects.');
        $this->assertStringContainsString('?page=kanban', (string)$response->header('location'), 'The whitelisted return URL wins - the editor returns to the surface it opened on.');

        $page = $this->adminSession()->taskPage($taskId);
        $this->assertStringContainsString('Assignees updated.', $page->body, 'The confirmation names the field.');
        $storedNames = TestServer::pdo()->query("SELECT u.display_name FROM task_assignees a JOIN users u ON u.id=a.user_id WHERE a.task_id=$taskId")->fetchAll(\PDO::FETCH_COLUMN);
        sort($storedNames);
        $this->assertSame(['Peer User', 'Worker User'], $storedNames, 'Both assignees are stored.');
        $this->assertSame('1', (string)TestServer::pdo()->query("SELECT status_id FROM tasks WHERE id=$taskId")->fetchColumn(), 'The save is assignees-only: the status is never touched.');
        $this->assertSame($updatedAtBefore, (string)TestServer::pdo()->query("SELECT updated_at FROM tasks WHERE id=$taskId")->fetchColumn(), 'The roster save leaves updated_at exactly as the quick save does.');
        $rows = TestServer::pdo()->query("SELECT event, field, old_value, new_value FROM task_history WHERE task_id=$taskId AND id > 1 ORDER BY id")->fetchAll();
        $this->assertCount(2, $rows, 'Exactly one event row and one field row are written.');
        $this->assertSame('Task updated', $rows[0]['event']);
        $this->assertSame('assignees', $rows[1]['field']);
        $this->assertSame('Worker User', $rows[1]['old_value']);
        $this->assertSame('Peer User, Worker User', $rows[1]['new_value'], 'The new roster is recorded in pick order.');
        $eventDetails = (string)TestServer::pdo()->query("SELECT details FROM task_history WHERE task_id=$taskId AND event='Task updated' AND field IS NULL ORDER BY id")->fetchColumn();
        $this->assertSame('The followings are changed: Assignees. Assignees changed from "Worker User" to "Peer User, Worker User".', $eventDetails, 'The event sentence is the full save\'s shape, composed by the shared sentence builder.');
        $notifications = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM notifications WHERE user_id=$peerId AND task_id=$taskId")->fetchColumn();
        $this->assertGreaterThan(0, $notifications, 'The fresh assignee is notified (#58), like a full save would.');
    }

    public function test_unassigning_everybody_records_the_em_dash(): void
    {
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Empty the roster', ['assignees' => [(string)$workerId]]);
        // #147: the unassigning pick hands the task to the auto pool - scope
        // both accounts out of this status (their status scope names another
        // status), so the resolved pool is empty and the roster stays empty.
        $otherStatus = (int)TestServer::pdo()->query('SELECT MAX(id) FROM statuses')->fetchColumn();
        $ins = TestServer::pdo()->prepare('INSERT INTO user_scopes(user_id,scope_type,scope_id) VALUES(?,?,?)');
        foreach ([$workerId, 1] as $uid) { $ins->execute([$uid, 'status', $otherStatus === (int)TestServer::pdo()->query("SELECT status_id FROM tasks WHERE id=$taskId")->fetchColumn() ? $otherStatus - 1 : $otherStatus]); }

        $response = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_assignees', 'id' => (string)$taskId,
        ]);
        $this->assertSame(302, $response->status);
        $this->assertSame('0', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM task_assignees WHERE task_id=$taskId")->fetchColumn(), 'An empty pick unassigns everybody - and the empty auto pool keeps it that way.');
        $rows = TestServer::pdo()->query("SELECT old_value, new_value FROM task_history WHERE task_id=$taskId AND field='assignees' ORDER BY id")->fetchAll();
        $this->assertSame('—', $rows[0]['new_value'], 'The empty roster is recorded as the em dash, like a full save writes it.');
        $page = $this->adminSession()->taskPage($taskId);
        $this->assertStringContainsString('>Unassigned</button>', $page->body, 'The task view labels the empty roster as before.');
    }

    public function test_an_unchanged_pick_writes_no_history_row(): void
    {
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Steady roster', ['assignees' => [(string)$workerId]]);

        $before = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM task_history WHERE task_id=$taskId")->fetchColumn();
        $response = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_assignees', 'id' => (string)$taskId, 'assignees' => [(string)$workerId],
        ]);
        $this->assertSame(302, $response->status);
        $page = $this->adminSession()->taskPage($taskId);
        $this->assertStringContainsString('Nothing changed.', $page->body, 'The no-op says so honestly.');
        $after = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM task_history WHERE task_id=$taskId")->fetchColumn();
        $this->assertSame($before, $after, 'A no-op save leaves no row behind either.');
    }

    public function test_an_invalid_assignee_is_refused_and_the_roster_stays(): void
    {
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Guarded roster', ['assignees' => [(string)$workerId]]);

        $response = $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_assignees', 'id' => (string)$taskId, 'assignees' => ['999999'],
        ]);
        $this->assertSame(200, $response->status, 'A refused save answers in place.');
        $this->assertStringContainsString('Choose valid assignees.', $response->body, 'The refusal names the reason.');
        $this->assertSame([(string)$workerId], array_map('strval', TestServer::pdo()->query("SELECT user_id FROM task_assignees WHERE task_id=$taskId")->fetchAll(\PDO::FETCH_COLUMN)), 'The roster is untouched.');
    }

    public function test_an_archived_task_stays_read_only(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Archived roster');
        $admin->post('/?page=task&id=' . $taskId, ['action' => 'archive_task', 'id' => (string)$taskId, 'return' => '?']);

        $response = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_assignees', 'id' => (string)$taskId, 'assignees' => [],
        ]);
        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('This task is archived and read-only. Restore it from the archive first.', $response->body, 'The archived refusal matches the quick save\'s wording.');
        $page = $admin->taskPage($taskId);
        $this->assertStringNotContainsString('data-tb-pick="assignees"', $page->body, 'An archived task renders the plain label - no editor trigger on a read-only page.');
        $this->assertStringNotContainsString('data-tb-pick-engine', $page->body, 'The archived page carries no engine either.');
    }

    public function test_a_missing_task_and_a_foreign_return_are_refused(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Return guard');

        $missing = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_assignees', 'id' => '999999', 'assignees' => [],
        ]);
        $this->assertSame(200, $missing->status);
        $this->assertStringContainsString('Task not found.', $missing->body, 'A missing task is refused.');

        $foreign = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_assignees', 'id' => (string)$taskId, 'assignees' => [], 'return' => 'https://evil.example/exploit',
        ]);
        $this->assertSame(302, $foreign->status);
        $this->assertStringContainsString('?page=task&id=' . $taskId, (string)$foreign->header('location'), 'A foreign return URL falls back to the task page - the archive_task whitelist idiom.');

        $offList = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_assignees', 'id' => (string)$taskId, 'assignees' => [], 'return' => '?page=secret',
        ]);
        $this->assertSame(302, $offList->status);
        $this->assertStringContainsString('?page=task&id=' . $taskId, (string)$offList->header('location'), 'A return outside the three surfaces falls back too.');
    }

    public function test_the_editor_save_is_not_a_comment_channel(): void
    {
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('No comment pick');

        $this->assign($taskId, $workerId);
        $comments = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM comments WHERE task_id=$taskId")->fetchColumn();
        $this->assertSame(0, $comments, 'The roster save writes no comment - the quick card owns comment saves.');
    }

    public function test_the_engine_and_triggers_render_for_a_non_admin_user_too(): void
    {
        $admin = $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $admin->createTask('User pick', ['assignees' => [(string)$workerId]]);
        (new AppSession('worker', 'WorkerPass12345'));
        $worker = new AppSession('worker', 'WorkerPass12345');

        $page = $worker->taskPage($taskId);
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('data-tb-pick="assignees" data-tb-task-id="' . $taskId . '"', $page->body, 'The trigger renders for a plain user.');
        $this->assertSame(1, substr_count($page->body, 'data-tb-pick-engine'), 'The engine serves every logged-in user, not only admins.');

        $guest = new AppSession();
        $guestPage = $guest->get('/?page=login');
        $this->assertStringNotContainsString('data-tb-pick-engine', $guestPage->body, 'A guest page renders no engine.');
    }

    public function test_the_engine_reanchors_instead_of_closing_on_page_scroll_133(): void
    {
        // #133: the popup must survive page scrolling. The old engine closed
        // the panel on every scroll event (capture phase), so a wheel tick or
        // a scrollbar drag dismissed it and the names below the fold were
        // unreachable - the #130 report, split into this ticket. The served
        // engine now ships the re-anchor contract; the suite has no JS
        // runner, so the shipped source is pinned here and the live behavior
        // (open -> scroll -> select -> close in a real browser) is recorded
        // on the ticket report.
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Scroll pick', ['assignees' => [(string)$workerId]]);

        $page = $this->adminSession()->taskPage($taskId);
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('function repositionPanel(){', $page->body, 'The served engine ships the re-anchor function.');
        $this->assertStringContainsString("window.addEventListener('scroll',function(ev){", $page->body, 'The scroll listener is the #133 re-anchor one.');
        $this->assertStringContainsString('if(panel.contains(ev.target)||(trigger&&trigger.contains(ev.target))){return;}', $page->body, 'The panel\'s own names-list scrolling is never mistaken for a page scroll.');
        $this->assertStringContainsString("window.addEventListener('resize',function(){if(panel&&!panel.hidden){repositionPanel();}});", $page->body, 'A resize re-anchors instead of closing.');
        $this->assertStringNotContainsString("addEventListener('scroll',function(){if(panel&&!panel.hidden){closePanel();}},true)", $page->body, 'The old close-on-scroll listener is gone from the served engine.');
        // The dismissal contract is untouched: outside click, re-click, Escape, Cancel.
        $this->assertStringContainsString("if(panel&&!panel.hidden&&trigger&&!(panel.contains(ev.target)||(trigger.contains&&trigger.contains(ev.target)))){closePanel();}", $page->body, 'The outside-click dismissal stays.');

        $board = $this->adminSession()->get('/?page=kanban');
        $this->assertSame(200, $board->status);
        $this->assertStringContainsString('function repositionPanel(){', $board->body, 'The board serves the re-anchor engine too.');
        $this->assertStringNotContainsString("addEventListener('scroll',function(){if(panel&&!panel.hidden){closePanel();}},true)", $board->body, 'The old close-on-scroll listener is gone from the board.');
    }
}
