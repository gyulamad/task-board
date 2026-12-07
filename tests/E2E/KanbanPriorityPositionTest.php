<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

/**
 * Task #303: the kanban card's priority badge sits top right at the same
 * relative position on every card. justify-content-between used to park the
 * badge mid-row - the centered middle child between the title and the arrows,
 * its slot sliding with the ticket-type badge - so the number's horizontal
 * position varied card by card. The badge now carries the ms-auto utility: it
 * hugs the row's right edge, top-aligned, on every card (the up/down arrows
 * keep the very corner where the column shows them). The suite has no JS
 * runner, so the contract is pinned from the markup shape: the ms-auto class
 * on the kanban badge, the old mid-row shape gone from the whole board, and
 * the task list's Priority cell byte-identical to its pre-#303 shape (the pin
 * is kanban-scoped on purpose - the list column was never misaligned).
 */
final class KanbanPriorityPositionTest extends E2eTestCase
{
    public function test_the_kanban_priority_badge_pins_to_the_card_row_right_edge(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Priority edge task', ['workflow_id' => $this->generalWfId()]);
        $admin->post('/?page=edit&id=' . $taskId, [
            'action' => 'save_task', 'id' => (string)$taskId, 'title' => 'Priority edge task',
            'description' => 'Created by the test suite', 'status_id' => '1',
            'workflow_id' => (string)$this->generalWfId(),
            'parent_id' => '', 'priority' => '7', 'assignees' => [],
        ]);

        $body = $admin->get('/?page=kanban')->body;
        $this->assertStringContainsString(
            '#' . $taskId . ' · Priority edge task</a><span class="badge text-bg-secondary ms-auto" title="Priority">&times;7</span>',
            $body,
            'The card priority badge carries the ms-auto right-edge pin.'
        );
        $this->assertStringNotContainsString(
            '<span class="badge text-bg-secondary" title="Priority">',
            $body,
            'The old mid-row shape is gone from the board - every kanban card badge carries the pin.'
        );
    }

    public function test_the_task_list_priority_cell_keeps_its_pre_303_shape(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('List cell task', ['workflow_id' => $this->generalWfId()]);
        $admin->post('/?page=edit&id=' . $taskId, [
            'action' => 'save_task', 'id' => (string)$taskId, 'title' => 'List cell task',
            'description' => 'Created by the test suite', 'status_id' => '1',
            'workflow_id' => (string)$this->generalWfId(),
            'parent_id' => '', 'priority' => '5', 'assignees' => [],
        ]);

        $body = $admin->get('/?page=tasks')->body;
        $this->assertStringContainsString(
            '<td><span class="badge text-bg-secondary" title="Priority">&times;5</span></td>',
            $body,
            'The task list Priority column is byte-identical to the pre-#303 shape - the pin is kanban-scoped.'
        );
    }
}
