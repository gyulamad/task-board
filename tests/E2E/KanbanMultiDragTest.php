<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use RuntimeException;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #140: the kanban multi-card drag-n-drop. The single-card drop contract
 * (#154) swept over a selection: ctrl/cmd-click toggles a card, shift-click
 * selects the range from the last picked card, and dragging a selected card
 * carries the whole group - one POST (move_kanban_tasks) persists the batch in
 * ONE transaction, the guards run per card exactly as the single drop's (#187
 * membership with the #78 admin/creator bend, archived read-only), and a card
 * the guards keep back comes home in the JSON answer's rejected[] payload so
 * the UI can put it back with the #196 alert. The single-card path posts the
 * unchanged move_kanban_task; the touch path stays single-card by design.
 * The #106 auto-assign trigger rides the same walk: every status-changed
 * card is handed to the engine exactly like the single drop's #99 T6 call.
 */
final class KanbanMultiDragTest extends E2eTestCase
{
    private function ranks(): array
    {
        $rows = TestServer::pdo()->query('SELECT id, status_id, workflow_id, kanban_rank FROM tasks ORDER BY id')->fetchAll();
        $ranks = [];
        foreach ($rows as $row) $ranks[(int)$row['id']] = [(int)$row['status_id'], (int)$row['workflow_id'], (int)$row['kanban_rank']];
        return $ranks;
    }

    private function scalarId(string $sql, array $params, string $message): int
    {
        $row = TestServer::pdo()->prepare($sql);
        $row->execute($params);
        $id = $row->fetchColumn();
        $row->closeCursor(); // the #281 discipline: a held cursor blocks the next HTTP request's write
        $this->assertNotFalse($id, $message);
        return (int)$id;
    }

    /** Creates a department through the real form and returns its id. */
    private function createDepartment(AppSession $session, string $name): int
    {
        $response = $session->post('/?page=department_new', [
            'action' => 'save_department', 'id' => '0', 'name' => $name, 'description' => 'Multi drag fixture department.',
        ]);
        $this->assertSame(302, $response->status, 'The department saves.');
        return $this->scalarId('SELECT id FROM departments WHERE name=?', [$name], 'The department fixture row exists.');
    }

    /** Creates a workflow filed under a department and returns its id. */
    private function createWorkflow(AppSession $session, string $name, int $departmentId): int
    {
        $response = $session->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'id' => '0', 'name' => $name,
            'description' => 'Multi drag fixture workflow.', 'department_id' => (string)$departmentId,
        ]);
        $this->assertSame(302, $response->status, 'The workflow saves.');
        return $this->scalarId('SELECT id FROM workflows WHERE name=?', [$name], 'The workflow fixture row exists.');
    }

    /** Adds a fresh status to a workflow through the model's own action (#268). */
    private function addWorkflowStatus(AppSession $session, int $workflowId, string $name): int
    {
        $response = $session->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'create_workflow_status', 'id' => (string)$workflowId, 'name' => $name,
            'color' => '#6c757d', 'is_done' => '',
        ]);
        $this->assertSame(302, $response->status, 'The fresh status is created and joins the workflow.');
        return $this->scalarId('SELECT s.id FROM statuses s JOIN workflow_statuses ws ON ws.status_id=s.id WHERE s.name=? AND ws.workflow_id=?', [$name, $workflowId], 'The created status belongs to the workflow.');
    }

    public function test_a_multi_drop_moves_the_selection_in_one_batch(): void
    {
        $admin = $this->adminSession();
        $inPlace = $admin->createTask('Batch anchor', ['workflow_id' => $this->generalWfId(), 'status_id' => '2']);
        $first = $admin->createTask('Group one', ['workflow_id' => $this->generalWfId(), 'status_id' => '1']);
        $second = $admin->createTask('Group two', ['workflow_id' => $this->generalWfId(), 'status_id' => '1']);

        // One POST for the whole group: ids[] in the group's target relative
        // order, order[] the target column's visible order after the
        // optimistic inserts (the group leads, the in-place card follows).
        $response = $admin->post('/?page=kanban', [
            'action' => 'move_kanban_tasks', 'tb_ajax' => '1', 'status_id' => '2',
            'ids' => [(string)$first, (string)$second],
            'order' => [(string)$first, (string)$second, (string)$inPlace],
        ]);
        $this->assertSame(200, $response->status, 'The batch answers in place.');
        $this->assertStringContainsString('application/json', (string)$response->header('content-type'));
        $data = json_decode($response->body, true);
        $this->assertSame(['ok' => true, 'message' => 'Kanban board updated.', 'moved' => 2, 'rejected' => []], $data, 'The success payload counts the group.');

        $ranks = $this->ranks();
        $this->assertSame([2, $this->generalWfId(), 1], $ranks[$first], 'The first card leads the target column.');
        $this->assertSame([2, $this->generalWfId(), 2], $ranks[$second], 'The second card follows in the group order.');
        $this->assertSame([2, $this->generalWfId(), 3], $ranks[$inPlace], 'The in-place card is re-ranked behind the group, workflow untouched.');

        // One audit row per moved card, the single drop's sentence shape.
        $rows = TestServer::pdo()->query("SELECT task_id, field FROM task_history WHERE field='status' ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN | \PDO::FETCH_UNIQUE);
        $this->assertSame('status', $rows[$first], 'The first card carries a status audit row.');
        $this->assertSame('status', $rows[$second], 'The second card carries a status audit row.');
        $this->assertArrayNotHasKey($inPlace, $rows, 'A card whose status did not change writes no status row.');
    }

    public function test_a_multi_drop_keeps_back_cards_the_guards_refuse(): void
    {
        // Alice (plain user) drops a mixed selection into a status her second
        // card's workflow holds: her OWN card passes (same-workflow move, and
        // the #78 bend would cover the creator anyway), the admin-owned card
        // from the foreign workflow is kept back with the exact #187 sentence.
        $admin = $this->adminSession();
        $admin->post('/?page=admin', [
            'action' => 'add_user',
            'username' => 'alice',
            'display_name' => 'Alice User',
            'password' => 'AlicePass12345',
            'role' => 'user',
        ]);
        $alice = new AppSession('alice', 'AlicePass12345');

        $dept = $this->createDepartment($admin, 'Multi drag department');
        $foreignWf = $this->createWorkflow($admin, 'Multi drag workflow', $dept);
        $foreignStatus = $this->addWorkflowStatus($admin, $foreignWf, 'Multi drag lane');

        $foreign = $admin->createTask('Admin foreign card', ['workflow_id' => $foreignWf, 'status_id' => $foreignStatus]);
        $own = $alice->createTask('Alice own card', ['workflow_id' => $this->generalWfId(), 'status_id' => '1']);

        $response = $alice->post('/?page=kanban', [
            'action' => 'move_kanban_tasks', 'tb_ajax' => '1', 'status_id' => '2',
            'ids' => [(string)$foreign, (string)$own],
            'order' => [(string)$foreign, (string)$own],
        ]);
        $this->assertSame(200, $response->status);
        $data = json_decode($response->body, true);
        $this->assertSame(true, $data['ok'] ?? null, 'The batch itself answers ok - the guards decide per card.');
        $this->assertSame(1, $data['moved'], 'Exactly the allowed card moved.');
        $this->assertCount(1, $data['rejected'], 'The forbidden card is named in the payload.');
        $this->assertSame($foreign, (int)$data['rejected'][0]['id']);
        $this->assertSame("The chosen status does not belong to the task's workflow.", $data['rejected'][0]['reason']);
        $this->assertSame('1 card moved, 1 stayed.', $data['message'], 'The toast text names both counts.');

        $ranks = $this->ranks();
        $this->assertSame([2, $this->generalWfId(), 1], $ranks[$own], 'The allowed card landed.');
        $this->assertSame([$foreignStatus, $foreignWf, 0], $ranks[$foreign], 'The kept-back card never left its own workflow column.');
    }

    public function test_a_multi_drop_keeps_the_archived_cards_out(): void
    {
        $admin = $this->adminSession();
        $live = $admin->createTask('Live pick', ['workflow_id' => $this->generalWfId(), 'status_id' => '1']);
        $archived = $admin->createTask('Archived pick', ['workflow_id' => $this->generalWfId(), 'status_id' => '1']);
        $admin->post('/?page=task&id=' . $archived, ['action' => 'archive_task', 'id' => (string)$archived]);

        $response = $admin->post('/?page=kanban', [
            'action' => 'move_kanban_tasks', 'tb_ajax' => '1', 'status_id' => '2',
            'ids' => [(string)$archived, (string)$live],
            'order' => [(string)$archived, (string)$live],
        ]);
        $this->assertSame(200, $response->status);
        $data = json_decode($response->body, true);
        $this->assertSame(1, $data['moved'], 'Only the live card moves.');
        $this->assertSame($archived, (int)$data['rejected'][0]['id'], 'The archived card is named in the payload.');
        $this->assertSame('This task is archived and read-only. Restore it from the archive first.', $data['rejected'][0]['reason'], 'The archived refusal keeps the single-drop sentence.');
    }

    public function test_a_multi_drop_refusal_answers_json_in_place(): void
    {
        // The global guards refuse the whole POST the way the single drop's
        // do: the JSON failure contract (#228 v2) rides the batched action too.
        $this->adminSession();
        $response = $this->adminSession()->post('/?page=kanban', [
            'action' => 'move_kanban_tasks', 'tb_ajax' => '1', 'status_id' => '99999',
            'ids' => ['1'], 'order' => ['1'],
        ]);
        $this->assertSame(200, $response->status);
        $data = json_decode($response->body, true);
        $this->assertSame(['ok' => false, 'message' => 'Choose a valid status.'], $data, 'The bad-status refusal names what went wrong.');

        $empty = $this->adminSession()->post('/?page=kanban', [
            'action' => 'move_kanban_tasks', 'tb_ajax' => '1', 'status_id' => '2', 'ids' => [], 'order' => [],
        ]);
        $data = json_decode($empty->body, true);
        $this->assertSame(['ok' => false, 'message' => 'Select at least one card to move.'], $data, 'The empty-selection refusal names it.');
    }

    public function test_the_no_js_multi_drop_round_trips_with_the_summary_flash(): void
    {
        $admin = $this->adminSession();
        $first = $admin->createTask('No js one', ['workflow_id' => $this->generalWfId(), 'status_id' => '1']);
        $second = $admin->createTask('No js two', ['workflow_id' => $this->generalWfId(), 'status_id' => '1']);

        $response = $admin->post('/?page=kanban', [
            'action' => 'move_kanban_tasks', 'status_id' => '2',
            'ids' => [(string)$first, (string)$second],
            'order' => [(string)$first, (string)$second],
        ]);
        $this->assertSame(302, $response->status, 'The fallback round-trips like the single drop.');
        $this->assertStringContainsString('page=kanban', (string)$response->header('location'), 'The redirect returns to the board (#175).');

        $page = $admin->get('/?page=kanban');
        $this->assertStringContainsString('Kanban board updated.', $page->body, 'The flash renders on the board (the same text the single drop carries; the kept-back summary variant rides the mixed answer).');
        $ranks = $this->ranks();
        $this->assertSame([2, $this->generalWfId(), 1], $ranks[$first]);
        $this->assertSame([2, $this->generalWfId(), 2], $ranks[$second]);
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

    /** Creates a worker account through the real admin form (the same
     * fixture shape the #106 trigger pins use). */
    private function createUser(string $username, string $display): int
    {
        $this->admin->post('/?page=admin', [
            'action' => 'add_user', 'username' => $username,
            'display_name' => $display, 'password' => 'WorkerPass12345', 'role' => 'user',
        ]);
        return $this->scalarId('SELECT id FROM users WHERE username=?', [$username], 'The test user was created.');
    }

    /** Explicit worker rows on one status - the pool mode that beats the
     * #147 scope rows (explicit wins, else the auto pool resolves). */
    private function seedPool(int $statusId, int ...$userIds): void
    {
        $st = TestServer::pdo()->prepare('INSERT INTO status_workers(status_id,user_id) VALUES(?,?)');
        foreach ($userIds as $uid) $st->execute([$statusId, $uid]);
    }

    private function assigneeIds(int $taskId): array
    {
        $st = TestServer::pdo()->prepare('SELECT user_id FROM task_assignees WHERE task_id=? ORDER BY user_id');
        $st->execute([$taskId]);
        return array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** The engine's own history rows on the task, in write order. */
    private function autoAssignEvents(int $taskId): array
    {
        $st = TestServer::pdo()->prepare("SELECT event FROM task_history WHERE task_id=? AND (event LIKE 'Auto-assigned to %' OR event='Queued for assignment') ORDER BY id");
        $st->execute([$taskId]);
        return array_map('strval', $st->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function queuedRows(int $taskId): int
    {
        $st = TestServer::pdo()->prepare('SELECT COUNT(*) FROM assign_queue WHERE task_id=?');
        $st->execute([$taskId]);
        return (int)$st->fetchColumn();
    }

    public function test_the_multi_drop_status_move_feeds_every_moved_card_to_the_engine(): void
    {
        $admin = $this->adminSession();
        $w1 = $this->createUser('mdworker1', 'Multi Worker One');
        $w2 = $this->createUser('mdworker2', 'Multi Worker Two');
        // #147: scope everyone out of the start status, so the unassigned
        // fodder queues on its own create trigger instead of auto-assigning -
        // the drop's engine walk is the subject here. The pool is seeded
        // after the creates for the same reason (an earlier pool would let
        // the create trigger hand the fodder over itself).
        $this->scopeAllUsersOutOf($this->startStatusId());
        $first = $admin->createTask('Engine fodder one', ['workflow_id' => $this->generalWfId(), 'status_id' => (string)$this->startStatusId()]);
        $second = $admin->createTask('Engine fodder two', ['workflow_id' => $this->generalWfId(), 'status_id' => (string)$this->startStatusId()]);
        $this->assertSame([], $this->assigneeIds($first), 'The fodder starts unassigned.');
        $this->assertSame([], $this->assigneeIds($second), 'The fodder starts unassigned.');
        $this->seedPool($this->progressStatusId(), $w1, $w2);

        $response = $admin->post('/?page=kanban', [
            'action' => 'move_kanban_tasks', 'status_id' => (string)$this->progressStatusId(),
            'ids' => [(string)$first, (string)$second],
            'order' => [(string)$first, (string)$second],
        ]);
        $this->assertSame(302, $response->status, 'The no-JS batch drop redirects.');

        // #106: the batched drop walks the moved cards exactly like the
        // single drop and the task list bulk move - card one hits the free
        // worker, card two walks on to the next one under the cap, each
        // drop assignment serving the create's queue row.
        $this->assertSame([$w1], $this->assigneeIds($first), 'The first moved card is engine fodder.');
        $this->assertSame(['Queued for assignment', 'Auto-assigned to Multi Worker One'], $this->autoAssignEvents($first), "The create's queue row is served by the drop's assignment.");
        $this->assertSame([$w2], $this->assigneeIds($second), 'The second moved card is engine fodder too - the walk reaches every card, not only the first.');
        $this->assertSame(['Queued for assignment', 'Auto-assigned to Multi Worker Two'], $this->autoAssignEvents($second), "The create's queue row is served by the drop's assignment.");
        $this->assertSame(0, $this->queuedRows($first), 'The served queue row is gone.');
        $this->assertSame(0, $this->queuedRows($second), 'The served queue row is gone.');

        // A reorder-only batch (same status, rank shift only) never calls
        // the engine - the single drop's #99 T6 gate, kept on the swept path.
        $admin->post('/?page=kanban', [
            'action' => 'move_kanban_tasks', 'status_id' => (string)$this->progressStatusId(),
            'ids' => [(string)$first, (string)$second],
            'order' => [(string)$second, (string)$first],
        ]);
        $this->assertSame(['Queued for assignment', 'Auto-assigned to Multi Worker One'], $this->autoAssignEvents($first), 'The reorder-only batch wrote no engine row.');
        $this->assertSame(['Queued for assignment', 'Auto-assigned to Multi Worker Two'], $this->autoAssignEvents($second), 'The reorder-only batch wrote no engine row.');
        $ranks = $this->ranks();
        $this->assertSame([2, $this->generalWfId(), 1], $ranks[$second], 'The reorder landed (the second card now leads).');
        $this->assertSame([2, $this->generalWfId(), 2], $ranks[$first]);
    }

    public function test_the_board_ships_the_multi_drag_selection_wiring(): void
    {
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Selection probe', ['workflow_id' => $this->generalWfId()]);
        $body = $this->adminSession()->get('/?page=kanban')->body;

        $this->assertStringContainsString('.tb-kanban-selected{outline:2px solid', $body, 'The selection visual is defined.');
        $this->assertStringContainsString('e.ctrlKey||e.metaKey||e.shiftKey', $body, 'The modifier-click selection handler ships (click / ctrl-click / shift-click).');
        $this->assertStringContainsString("chip.textContent=group.length+' cards'", $body, 'The drag preview shows how many cards are dragged.');
        $this->assertStringContainsString("fields.set('action','move_kanban_tasks')", $body, 'The batched fetch posts the move_kanban_tasks action.');
        $this->assertStringContainsString("mField('action','move_kanban_tasks')", $body, 'The batched fallback form posts the same action.');
        $this->assertStringContainsString('sendMulti', $body, 'The fetch path carries the batch sender.');
        $this->assertStringContainsString('rejected', $body, 'The client reads the rejection payload (visible partial rejection).');
        $this->assertStringContainsString('draggable="true" data-task-id="' . $taskId . '" data-tb-kanban-card', $body, 'The cards stay HTML5 draggables.');
        // The single-card contract is untouched: the mouse/touch paths still
        // post move_kanban_task when the selection is exactly one card.
        $this->assertStringContainsString("field('action','move_kanban_task')", $body, 'The single-card drop posts move_kanban_task unchanged.');
    }

    /**
     * Task #129 (the parent's AC item 3 reopen): the multi-select gesture
     * worked, but the selection lived in DOM classes only and the #51
     * realtime refresh per-node patch syncs every card's class attribute
     * from the server markup - the held group was wiped by the very tick
     * that followed it, so only one card ever moved. The fix keys the
     * selection by data-task-id (the store is the truth, the classes are
     * the visual), re-applies it after every region swap through the
     * tb-list-region:swapped contract, prunes ids whose cards left the
     * board, keys the shift-range anchor by id too, and makes the held
     * selection visible with the #134-pattern "Selected: N" chip in the
     * page head - outside the swapped region, so the patch never rewrites it.
     */
    public function test_the_held_selection_survives_the_region_swap(): void
    {
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Swap survivor probe', ['workflow_id' => $this->generalWfId()]);
        $body = $this->adminSession()->get('/?page=kanban')->body;

        // The chip: server-rendered "Selected: 0" (the #134 zero shape, never
        // blank), riding the page head - BEFORE the region, so the swap's
        // per-node patch can never rewrite it.
        $chipAt = strpos($body, 'data-tb-kanban-selected-count');
        $regionAt = strpos($body, 'id="tb-list-region"');
        $this->assertNotFalse($chipAt, 'The Selected: N chip renders on the board.');
        $this->assertNotFalse($regionAt, 'The realtime region renders on the board.');
        $this->assertLessThan($regionAt, $chipAt, 'The chip sits OUTSIDE the swapped region (the page head), so the refresh patch never rewrites it.');
        $this->assertStringContainsString('>Selected: 0</span>', $body, 'The chip renders the zero (the #134 pattern: Selected: 0, never blank).');
        $this->assertStringContainsString("chip.textContent='Selected: '+selectedIds.length;", $body, 'The script keeps the chip live on every selection change.');

        // The store: the selection keyed by data-task-id, not DOM classes.
        $this->assertStringContainsString('var selectedIds=[];', $body, 'The held selection is an id-keyed store, not DOM classes alone.');
        $this->assertStringContainsString("selectedIds.indexOf(cards[i].getAttribute('data-task-id'))>-1", $body, 'The drag reads the held group straight from the id store.');

        // The survival: the swap announces itself (the same contract the bulk
        // wiring listens on) and the store re-applies onto the fresh cards.
        $this->assertStringContainsString("document.addEventListener('tb-list-region:swapped'", $body, 'The held selection re-applies after every region swap.');
        $this->assertStringContainsString('reapplySelection', $body, 'The re-apply walks the swapped-in cards from the store.');

        // The shift-range anchor is keyed by id too - a swap between the picks
        // no longer silently kills the range gesture.
        $this->assertStringContainsString('pickedAnchorId', $body, 'The shift-range anchor survives a swap between the picks (id-keyed).');

        // Landed cards leave the held set - the multi drop's kept-back cards
        // stay held, the single drop's held card leaves with its move.
        $this->assertStringContainsString('window.TBKanbanSelection)window.TBKanbanSelection.forget(', $body, 'A landed card leaves the held selection (the chip follows).');

        // The card markup itself is untouched - the store keys on the same
        // data-task-id attribute the cards always carried.
        $this->assertStringContainsString('draggable="true" data-task-id="' . $taskId . '" data-tb-kanban-card', $body, 'The cards keep their id key for the store.');
    }
}
