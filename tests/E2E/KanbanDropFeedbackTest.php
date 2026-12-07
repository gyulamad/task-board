<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

/**
 * Task #293 (kanban drop bug): two defects on the drop's feedback path.
 *
 * 1. The drop's in-place count update selected the FIRST `.badge` in the card
 *    header - the status label badge - and overwrote its text with the bare
 *    card count: every successful drop turned the column labels into numbers
 *    ("the column labels became numbers showing the actual numbers of
 *    cards"). The fix gives the count badge its own data-tb-kanban-count
 *    marker server-side and targets THAT in the update, so the status label
 *    badge beside it is unreachable.
 *
 * 2. The drop's fallback is the full-reload form round-trip, and it submitted
 *    through the raw form.submit() - which does not fire the submit event -
 *    so the #275 preloader (the one that already exists, the report's DRY
 *    ask) never lit up: the round-trip ran with no feedback at all and the
 *    visitor could not tell the drop was happening. The fix submits through
 *    requestSubmit() where the engine has it, which fires the submit event
 *    the preloader listens on - the overlay is up from the drop moment until
 *    the fresh page lands and pageshow re-arms the board.
 *
 * The suite has no JS runner, so these pins carry the implementation text
 * (the established idiom); the live behaviour is verified in a real browser
 * and reported on the task.
 */
final class KanbanDropFeedbackTest extends E2eTestCase
{
    private function board(): string
    {
        return $this->adminSession()->get('/?page=kanban')->body;
    }

    private function columnHeaderPrefix(string $statusName): string
    {
        // The same header shape KanbanBoardTest and KanbanLabelColorTest pin;
        // the marked count badge follows right after the status badge.
        return '<div class="card-header bg-transparent d-flex justify-content-between align-items-center py-2">'
            . '<div class="d-flex align-items-center gap-2"><span class="badge border" style="background-color:#6c757d;color:#ffffff">' . $statusName . '</span>';
    }

    public function test_the_column_count_badge_carries_the_update_marker(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Marker task one', ['workflow_id' => $this->generalWfId()]);
        $admin->createTask('Marker task two', ['workflow_id' => $this->generalWfId()]);

        $body = $this->board();
        $this->assertStringContainsString(
            $this->columnHeaderPrefix('TODO') . '<span class="badge text-bg-secondary" data-tb-kanban-count>2</span>',
            $body,
            'The count badge renders with the data-tb-kanban-count marker right after the status label badge.'
        );
        // The status badge and the count badge stay two separate elements: the
        // count update must never merge into the label badge.
        $this->assertStringContainsString(
            '<span class="badge border" style="background-color:#6c757d;color:#ffffff">TODO</span><span class="badge text-bg-secondary" data-tb-kanban-count>',
            $body,
            'The status label badge keeps its own markup beside the marked count badge.'
        );
    }

    public function test_the_drop_count_update_targets_the_marker_only(): void
    {
        $body = $this->board();
        $this->assertStringContainsString(
            "querySelector('.card-header [data-tb-kanban-count]')",
            $body,
            'The in-place count update selects the marked count badge.'
        );
        // The negative shape: the old first-badge selector is the defect - it
        // grabbed the status label badge and overwrote it with the number.
        $this->assertStringNotContainsString(
            "querySelector('.card-header .badge')",
            $body,
            'The clobbering first-badge selector is gone from the board script.'
        );
    }

    public function test_both_drop_fallbacks_fire_the_submit_event_for_the_preloader(): void
    {
        $body = $this->board();
        // The mouse path and the touch path each carry the requestSubmit
        // wiring - a raw form.submit() bypasses the submit event, which is
        // exactly why the preloader never showed during the fallback.
        $this->assertSame(
            2,
            substr_count($body, "if(typeof form.requestSubmit==='function'){form.requestSubmit();}"),
            'Both drop fallbacks (mouse and touch) submit through requestSubmit.'
        );
        // The raw submit survives ONLY as the requestSubmit-less engine
        // fallback inside the else branches - never as the primary path.
        // #9 adds the assignee picker save's degrade branch to the same
        // shape: a third else, still never a primary path.
        $this->assertSame(
            3,
            substr_count($body, 'else{form.submit();}'),
            'The raw form.submit() remains only inside the engine fallback branch.'
        );
    }

    public function test_the_fallback_reads_the_task_id_captured_before_the_async_boundary(): void
    {
        // The dragend event nulls the dragged card right after the drop, and
        // the fallback only runs when the fetch has already failed - so the
        // fallback read the card through the async boundary and died with
        // "Cannot read properties of null (reading 'getAttribute')": no
        // submission at all, the move silently lost. Both paths now capture
        // the id while the card is still in hand.
        $body = $this->board();
        $this->assertSame(
            2,
            substr_count($body, "var droppedTaskId=dragged.getAttribute('data-task-id')||'';"),
            'Both paths capture the dropped task id before the async boundary.'
        );
        $this->assertSame(
            2,
            substr_count($body, "field('id',droppedTaskId);"),
            'Both fallback forms post the captured id.'
        );
        $this->assertStringNotContainsString(
            "field('id',dragged.getAttribute('data-task-id')||'');",
            $body,
            'The null-dangling read is gone from the board script.'
        );
    }

    public function test_the_board_carries_the_preloader_the_fallback_relies_on(): void
    {
        $body = $this->board();
        // The #275 overlay the report points at ("use the preloader that
        // already exists"): the markup and the document-level submit listener
        // must both be on the board page - the requestSubmit wiring above
        // fires INTO that listener, and pageshow re-arms the board.
        $this->assertStringContainsString('id="tb-preloader" hidden', $body, 'The preloader overlay renders on the board.');
        $this->assertStringContainsString("document.addEventListener('submit'", $body, 'The preloader listens on the submit event.');
        $this->assertStringContainsString("window.addEventListener('pageshow', hide)", $body, 'The preloader re-arms on pageshow.');
    }
}
