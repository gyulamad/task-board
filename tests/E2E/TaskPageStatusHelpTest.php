<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #199: the task view page exposes the current status's instructions
 * through the SAME "?" component the kanban column headers render (#8's
 * pattern). The board's columns carry the how-to next to every status
 * label; the task page - the place an assignee actually works from - used
 * to render the status badge bare, so the how-to was one navigation away.
 * The icon reuses the board's own builder (tb_kanban_column_help, the
 * id-keyed lookup the #73 re-cut gave the columns) - one source, the
 * statuses table, nothing re-typed, and a status without instructions
 * renders no icon exactly like the columns. The content follows the
 * task's status because it renders fresh from the row on every load: after
 * a status change the page shows the new status's how-to.
 *
 * The suite has no JS runner (the #237 discipline): the markup and the
 * id-keyed content are pinned here exactly like the #8 column pins; the
 * interaction itself (hover/focus/click to open, Escape and outside click
 * to close) is the shared engine the footer already wires for every
 * .tb-help icon on every page.
 */
final class TaskPageStatusHelpTest extends E2eTestCase
{
    /** Adds a status (in the seeded #52 Delivery workflow - #51 required relations) with the given instructions and returns its id. */
    private function addStatus(string $name, string $instructions): int
    {
        $admin = $this->adminSession();
        $wfId = (int)TestServer::pdo()->query('SELECT id FROM workflows ORDER BY id LIMIT 1')->fetchColumn();
        $admin->post('/?page=statuses', [
            'action' => 'add_status', 'name' => $name, 'instructions' => $instructions,
            'parent_workflow_id' => (string)$wfId,
        ]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='" . $name . "'")->fetchColumn();
        $this->assertGreaterThan(0, $id, 'The test status was created.');
        return $id;
    }

    public function test_the_task_view_carries_the_status_instructions_beside_the_label(): void
    {
        $statusId = $this->addStatus('Handoff', "Leave a handoff note.\nPing the next agent.");
        $taskId = $this->adminSession()->createTask('Help probe task', ['workflow_id' => $this->generalWfId(), 'status_id' => (string)$statusId]);

        $page = $this->adminSession()->get('/?page=task&id=' . $taskId);
        $this->assertSame(200, $page->status);

        // The icon rides IMMEDIATELY after the status label (the #296
        // click-select wrapper closes right before it), the exact shared
        // shape the kanban column headers render, content from the status
        // definitions with the line breaks kept (the hidden child).
        $this->assertTrue(
            $page->contains('</div></div><span class="tb-help" tabindex="0" role="button" aria-label="Help"><span class="tb-help-content" hidden>Instructions: Leave a handoff note.<br>Ping the next agent.</span>?</span>'),
            'The ? icon rides next to the status label on the task view, the content from the status definitions (the board pattern).'
        );
    }

    public function test_a_status_without_instructions_renders_no_icon_content(): void
    {
        $quietId = $this->addStatus('Quiet lane', '');
        $taskId = $this->adminSession()->createTask('Quiet probe task', ['workflow_id' => $this->generalWfId(), 'status_id' => (string)$quietId]);

        $page = $this->adminSession()->get('/?page=task&id=' . $taskId);
        $this->assertSame(200, $page->status);
        $this->assertFalse(
            $page->contains('tb-help-content" hidden>Instructions:'),
            'A status without instructions renders no instructions icon on the task view (the columns render none either).'
        );
    }

    public function test_the_icon_content_follows_the_status_change(): void
    {
        $first = $this->addStatus('First lane', 'First how-to.');
        $second = $this->addStatus('Second lane', 'Second how-to.');
        $taskId = $this->adminSession()->createTask('Follow probe task', ['workflow_id' => $this->generalWfId(), 'status_id' => (string)$first]);

        $page = $this->adminSession()->get('/?page=task&id=' . $taskId);
        $this->assertTrue($page->contains('hidden>Instructions: First how-to.</span>'), 'The icon shows the current status how-to before the move.');

        // The same POST the #296 click-select editor builds - the page
        // re-renders from the row and the icon follows the new status.
        $this->adminSession()->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_status', 'id' => (string)$taskId, 'status_id' => (string)$second,
        ]);
        $page = $this->adminSession()->get('/?page=task&id=' . $taskId);
        $this->assertTrue($page->contains('hidden>Instructions: Second how-to.</span>'), 'After the status change the icon shows the new status how-to.');
        $this->assertFalse($page->contains('First how-to.'), 'The previous status how-to is gone from the page.');
    }
}
