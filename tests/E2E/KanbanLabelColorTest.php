<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;

/**
 * Task #284: the kanban board's neutral labels are gray, not white - the
 * column header's task-count badge and the card's x-priority badge rendered
 * the white text-bg-light badge, which on the dark theme glared as a white
 * pill between the dark surfaces ("the task numbers in the column and the
 * task priority on the task card shown white. it needs to be gray").
 *
 * Both now render the app's neutral-badge idiom, text-bg-secondary - the
 * same class the Archived, link-type and saved-search-count badges already
 * use, and the same #6c757d gray the default status badge (#230) renders -
 * so the labels are gray in both themes with no theme-scoped CSS.
 *
 * The pins live in their own file: the priority composite pin itself is
 * updated in KanbanBoardTest (#72's shape, only the class changed), and this
 * file adds the board-level label-colour contract so the two labels cannot
 * quietly drift back to the white badge.
 */
final class KanbanLabelColorTest extends E2eTestCase
{
    private function board(AppSession $session): string
    {
        return $session->get('/?page=kanban')->body;
    }

    private function columnHeader(string $statusName): string
    {
        // The same header shape KanbanBoardTest pins (#66 markup); the count
        // badge follows right after the status badge.
        return '<div class="card-header bg-transparent d-flex justify-content-between align-items-center py-2">'
            . '<div class="d-flex align-items-center gap-2"><span class="badge border" style="background-color:#6c757d;color:#ffffff">' . $statusName . '</span>';
    }

    public function test_the_column_count_badge_is_gray_not_white(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Count label task A', ['workflow_id' => $this->generalWfId()]);
        $admin->createTask('Count label task B', ['workflow_id' => $this->generalWfId()]);

        $body = $this->board($admin);
        // The TODO column header carries the task-count badge right after the
        // status badge - two tasks were created and both default to TODO.
        // #293: the count badge also carries the data-tb-kanban-count marker
        // the drop's in-place count update targets; the pin follows the markup.
        $this->assertStringContainsString(
            $this->columnHeader('TODO') . '<span class="badge text-bg-secondary" data-tb-kanban-count>2</span>',
            $body,
            'The column header shows the task count in the gray badge.'
        );

        // The old white count badge is gone from the board - a numeric badge
        // in the light shape would be the report's white pill again. Status
        // names are words, so a numeric text-bg-light badge can only be a
        // count badge.
        $this->assertDoesNotMatchRegularExpression(
            '/<span class="badge text-bg-light border">\d+<\/span>/',
            $body,
            'No numeric count badge renders in the white text-bg-light shape.'
        );
    }

    public function test_the_card_priority_badge_is_gray_not_white(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Gray priority task', ['workflow_id' => $this->generalWfId()]);
        $admin->post('/?page=edit&id=' . $taskId, [
            'action' => 'save_task', 'id' => (string)$taskId, 'title' => 'Gray priority task',
            'description' => 'Created by the test suite', 'status_id' => '1',
            'workflow_id' => (string)$this->generalWfId(),
            'parent_id' => '', 'priority' => '9', 'assignees' => [],
        ]);

        $body = $this->board($admin);
        $this->assertStringContainsString(
            '#' . $taskId . ' · Gray priority task</a><span class="badge text-bg-secondary ms-auto" title="Priority">&times;9</span>',
            $body,
            'The card priority badge renders the gray text-bg-secondary shape.'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<span class="badge text-bg-light border" title="Priority">/',
            $body,
            'The white priority badge shape is gone from the board.'
        );
    }
}
