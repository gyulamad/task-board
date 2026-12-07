<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #229 round 2 (Admin, 2026-12-02: "The kanban page does not have up
 * and down arrow on cards"): the kanban board's cards carry the shared
 * up/down form pair - the same tb_reorder_arrow_forms the two reorderable
 * lists render since #229 v1, grown an extra-fields parameter so the card
 * pair can carry what the move handler reads besides order[] - and the pair
 * submits the page's EXISTING move_kanban_task action with the column's
 * visible id order and the card moved one step, exactly what a drag & drop
 * posts. No new endpoint, no new client script. Scope parity with the
 * delivered list arrows: the pairs render only on COMPLETE columns (every
 * live, non-archived task of the status is visible), so a searched or
 * otherwise filtered board never renders arrows whose partial-order
 * submission would rank the visible cards and append the hidden ones behind
 * them. The move action has no admin gate (plain users drag too), so the
 * arrows carry no admin gate either - gate parity, nobody is teased into a
 * 403. A collapsed column renders no cards, so it renders no pairs.
 */
final class KanbanCardArrowsTest extends E2eTestCase
{
    /** The task ids of one status column, in the board's render order. */
    private function columnOrder(string $body, int $statusId): array
    {
        foreach (explode('<div class="col">', $body) as $chunk) {
            if (!str_contains($chunk, 'data-status-id="' . $statusId . '" data-tb-kanban-column')) continue;
            preg_match_all('/data-task-id="(\d+)" data-tb-kanban-card/', $chunk, $m);
            return array_map('intval', $m[1]);
        }
        return [];
    }

    /** The markup of one card, from its card marker up to the next one. */
    private function cardSegment(string $body, int $taskId): string
    {
        if (!preg_match(
            '/data-task-id="' . $taskId . '" data-tb-kanban-card(.*?)(?=data-task-id="\d+" data-tb-kanban-card|$)/s',
            $body,
            $m
        )) return '';
        return $m[1];
    }

    /** [upPayload, downPayload] order[] values of one card's two forms. */
    private function payloads(string $segment): array
    {
        preg_match('/name="action" value="move_kanban_task"(.*?)aria-label="Move #\d+[^"]* up"/s', $segment, $up);
        preg_match('/aria-label="Move #\d+[^"]* up"(.*?)aria-label="Move #\d+[^"]* down"/s', $segment, $down);
        $vals = static function (string $html): array {
            preg_match_all('/name="order\[\]" value="(\d+)"/', $html, $o);
            return array_map('intval', $o[1]);
        };
        return [$vals($up[1] ?? ''), $vals($down[1] ?? '')];
    }

    /** The column order with $id swapped one step in $direction (edge = unchanged). */
    private function stepped(array $order, int $id, string $direction): array
    {
        $pos = array_search($id, $order, true);
        $this->assertNotFalse($pos, 'The card is part of the column.');
        $out = $order;
        if ($direction === 'up' && $pos > 0) [$out[$pos - 1], $out[$pos]] = [$out[$pos], $out[$pos - 1]];
        if ($direction === 'down' && $pos < count($order) - 1) [$out[$pos + 1], $out[$pos]] = [$out[$pos], $out[$pos + 1]];
        return $out;
    }

    public function test_cards_in_a_complete_column_ship_the_move_pair(): void
    {
        $admin = $this->adminSession();
        $t1 = $admin->createTask('Arrow one', ['workflow_id' => $this->generalWfId()]);
        $t2 = $admin->createTask('Arrow two', ['workflow_id' => $this->generalWfId()]);
        $t3 = $admin->createTask('Arrow three', ['workflow_id' => $this->generalWfId()]);

        $page = $admin->get('/?page=kanban');
        $this->assertSame(200, $page->status);
        $order = $this->columnOrder($page->body, 1);
        $this->assertCount(3, $order, 'All three fixture tasks render in the TODO column.');
        $this->assertSame([$t1, $t2, $t3], array_flip($order) ? array_intersect([$t1, $t2, $t3], $order) : [], 'Exactly the fixture cards.');

        foreach ($order as $id) {
            $segment = $this->cardSegment($page->body, $id);
            $this->assertNotSame('', $segment, 'Every card can be isolated.');
            $this->assertSame(2, substr_count($segment, 'name="action" value="move_kanban_task"'), 'The card carries exactly the up/down pair, submitting the SAME action a drop posts - no new endpoint (#229 round 2).');
            $this->assertSame(2, substr_count($segment, 'name="id" value="' . $id . '"'), 'Both forms carry the moved task id the move handler reads.');
            $this->assertSame(2, substr_count($segment, 'name="status_id" value="1"'), 'Both forms carry the target column status.');
            $this->assertTrue((bool)preg_match('/aria-label="Move #' . $id . '[^"]* up"/', $segment), 'The up control names the card.');
            $this->assertTrue((bool)preg_match('/aria-label="Move #' . $id . '[^"]* down"/', $segment), 'The down control names the card.');
            [$up, $down] = $this->payloads($segment);
            $this->assertSame($this->stepped($order, $id, 'up'), $up, 'The up payload is the column order with the card moved one step (an edge move submits the unchanged order).');
            $this->assertSame($this->stepped($order, $id, 'down'), $down, 'The down payload is the column order with the card moved one step.');
        }

        $this->assertTrue(str_contains($page->body, 'cards carry up/down arrows too'), 'The board hint names the no-drag alternative.');
    }

    public function test_following_the_down_form_moves_the_card_one_step(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Follow one', ['workflow_id' => $this->generalWfId()]);
        $admin->createTask('Follow two', ['workflow_id' => $this->generalWfId()]);
        $admin->createTask('Follow three', ['workflow_id' => $this->generalWfId()]);

        $body = $admin->get('/?page=kanban')->body;
        $order = $this->columnOrder($body, 1);
        $moved = $order[0];
        [, $down] = $this->payloads($this->cardSegment($body, $moved));
        $this->assertSame($this->stepped($order, $moved, 'down'), $down, 'The posted payload is the form the card ships.');

        $response = $admin->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'id' => (string)$moved, 'status_id' => '1',
            'order' => array_map('strval', $down),
        ]);
        $this->assertSame(302, $response->status);
        $this->assertStringContainsString('page=kanban', (string)$response->header('location'), 'The plain-form move returns to the board (the #175 same-URL redirect).');

        $rows = TestServer::pdo()->query('SELECT id, kanban_rank FROM tasks WHERE status_id=1 AND archived_at IS NULL ORDER BY (kanban_rank = 0) ASC, kanban_rank ASC, updated_at DESC, id DESC')->fetchAll();
        $this->assertSame($down, array_map('intval', array_column($rows, 'id')), 'The column reads in exactly the submitted order.');
        $this->assertSame(['1', '2', '3'], array_map('strval', array_column($rows, 'kanban_rank')), 'The renumber stays 1..N.');

        $this->assertSame($down, $this->columnOrder($admin->get('/?page=kanban')->body, 1), 'The board re-renders in the moved order.');
    }

    public function test_an_edge_move_reports_that_nothing_changed(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Edge one', ['workflow_id' => $this->generalWfId()]);
        $admin->createTask('Edge two', ['workflow_id' => $this->generalWfId()]);

        $body = $admin->get('/?page=kanban')->body;
        $order = $this->columnOrder($body, 1);
        [$up] = $this->payloads($this->cardSegment($body, $order[0]));
        $this->assertSame($order, $up, 'The first card\'s up form submits the unchanged column order.');

        $response = $admin->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'id' => (string)$order[0], 'status_id' => '1',
            'order' => array_map('strval', $up),
        ]);
        $this->assertSame(302, $response->status);
        $page = $admin->get('/?page=kanban');
        $this->assertTrue(str_contains($page->body, 'The kanban board did not change.'), 'The honest no-change flash, the same one an edge drop gets.');
        $this->assertSame($order, $this->columnOrder($page->body, 1), 'The column order is untouched.');
    }

    public function test_a_single_card_column_ships_two_noop_pairs(): void
    {
        $admin = $this->adminSession();
        $t = $admin->createTask('Lone card', ['workflow_id' => $this->generalWfId()]);

        $body = $admin->get('/?page=kanban')->body;
        [$up, $down] = $this->payloads($this->cardSegment($body, $t));
        $this->assertSame([[$t], [$t]], [$up, $down], 'A one-card column: both arrows submit the unchanged single-item order.');

        $response = $admin->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'id' => (string)$t, 'status_id' => '1', 'order' => [(string)$t],
        ]);
        $this->assertSame(302, $response->status);
        $this->assertTrue(str_contains($admin->get('/?page=kanban')->body, 'The kanban board did not change.'), 'Both arrows of a one-card column are honest no-ops.');
    }

    public function test_a_searched_board_hides_the_pairs_on_the_incomplete_column(): void
    {
        $admin = $this->adminSession();
        $a1 = $admin->createTask('alpha target one', ['workflow_id' => $this->generalWfId()]);
        $a2 = $admin->createTask('alpha target two', ['workflow_id' => $this->generalWfId()]);
        $admin->createTask('delta outlier', ['workflow_id' => $this->generalWfId()]);

        $page = $admin->get('/?page=kanban&q=alpha');
        $this->assertSame(200, $page->status);
        $visible = $this->columnOrder($page->body, 1);
        $this->assertCount(2, $visible, 'The search narrows the column to the two matching cards.');
        $this->assertEqualsCanonicalizing([$a1, $a2], $visible, 'Exactly the matching cards.');

        $this->assertStringNotContainsString('name="action" value="move_kanban_task"', $page->body, 'The incomplete column renders NO card pairs - a partial-order submission would rank the visible cards and append the hidden one behind them.');
        $this->assertStringNotContainsString('aria-label="Move #', $page->body, 'No card pair controls on the searched board.');
        $this->assertStringNotContainsString('cards carry up/down arrows too', $page->body, 'No hint while no column shows pairs.');

        // A bare navigation replays the stored view (#113/#188), so dropping the
        // selection is explicit: clear_search=1 is the board's own way out.
        $this->assertStringContainsString('name="action" value="move_kanban_task"', $admin->get('/?page=kanban&clear_search=1')->body, 'The unfiltered board renders the pairs again.');
    }

    public function test_a_plain_user_sees_and_uses_the_pairs(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Plain one', ['workflow_id' => $this->generalWfId()]);
        $admin->createTask('Plain two', ['workflow_id' => $this->generalWfId()]);
        $admin->post('/?page=admin', [
            'action' => 'add_user',
            'username' => 'alice',
            'display_name' => 'Alice User',
            'password' => 'AlicePass12345',
            'role' => 'user',
        ]);
        $alice = new AppSession('alice', 'AlicePass12345'); // plain, non-admin account

        $body = $alice->get('/?page=kanban')->body;
        $this->assertStringContainsString('name="action" value="move_kanban_task"', $body, 'Gate parity: the drop works for every signed-in user, so the pairs render for a plain user too.');
        $order = $this->columnOrder($body, 1);
        $this->assertCount(2, $order);
        [, $down] = $this->payloads($this->cardSegment($body, $order[0]));

        $response = $alice->post('/?page=kanban', [
            'action' => 'move_kanban_task', 'id' => (string)$order[0], 'status_id' => '1',
            'order' => array_map('strval', $down),
        ]);
        $this->assertSame(302, $response->status, 'The plain user\'s arrow move goes through - no admin gate, exactly like the drop.');
        $this->assertSame($down, $this->columnOrder($alice->get('/?page=kanban')->body, 1), 'The move landed.');
    }

    public function test_a_collapsed_column_renders_no_pairs(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Hidden one', ['workflow_id' => $this->generalWfId()]);
        $admin->createTask('Hidden two', ['workflow_id' => $this->generalWfId()]);

        $admin->post('/?page=kanban', ['action' => 'toggle_kanban_column', 'status_id' => '1']);
        $page = $admin->get('/?page=kanban');
        $this->assertTrue(str_contains($page->body, "data-tb-kanban-column\" class=\"card-body p-2 d-none\"") || str_contains($page->body, "p-2 d-none"), 'The column is collapsed.');
        $this->assertStringNotContainsString('aria-label="Move #', $page->body, 'A collapsed column renders no cards, so no pairs either.');
        $this->assertStringNotContainsString('cards carry up/down arrows too', $page->body, 'No hint while no column shows pairs.');

        $admin->post('/?page=kanban', ['action' => 'toggle_kanban_column', 'status_id' => '1']);
        $this->assertStringContainsString('aria-label="Move #', $admin->get('/?page=kanban')->body, 'Re-opening the column brings the pairs back.');
    }
}
