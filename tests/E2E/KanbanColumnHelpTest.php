<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\TestServer;

/**
 * Task #8 - the kanban column header exposes its instructions through the
 * shared "?" component.
 *
 * The workflow how-to lived in the column header badge's native title
 * attribute (#218 v2): hover-only. On a phone or tablet there is no hover,
 * so the whole working rhythm of the board was unreachable on touch, and a
 * keyboard user could open the tooltip only by focus and could never dismiss
 * it. #8 renders that one surface through the shared tb_help() component
 * (#1's pattern): hover + focus + click/tap to open, Escape and outside
 * click to close, the same icon shape and engine every other help on the
 * board rides. The content stays DRY - the icon reads the status definitions
 * (tb_status_instructions_map), nothing is copied per column, and the badge
 * itself drops the hover-only attribute here (the other surfaces keep it,
 * pinned in StatusAdminTest).
 *
 * The suite has no JS runner, so the component's markup and wiring are
 * pinned here exactly like the #297 editor was: the icon shape beside the
 * header badge, the quietness of a column without instructions, the engine
 * line that gives the tooltip its hover/focus/click triggers, and the
 * content following a status edit. The JS behaviours themselves (tap to
 * open, Escape / outside click to close) are verified live in a real
 * browser on the suite-booted app (see the task report).
 */
final class KanbanColumnHelpTest extends E2eTestCase
{
    /** Adds a classic-board status with the given instructions and returns its id. */
    private function addStatus(string $name, string $instructions): int
    {
        $admin = $this->adminSession();
        $admin->post('/?page=statuses', [
            'action' => 'add_status', 'name' => $name, 'instructions' => $instructions,
        ]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='" . $name . "'")->fetchColumn();
        $this->assertGreaterThan(0, $id, 'The test status was created.');
        return $id;
    }

    /** A column whose status carries instructions renders the shared ? icon beside its badge. */
    public function test_the_column_header_carries_the_instructions_through_the_shared_component(): void
    {
        $this->addStatus('Handoff', "Leave a handoff note.\nPing the next agent.");
        $board = $this->adminSession()->get('/?page=kanban');

        // The header row: the status badge, immediately the ? icon (the exact
        // shared shape, content from the status definitions, the line breaks
        // the native title kept), immediately the count badge.
        $this->assertTrue(
            $board->contains('Handoff</span><span class="tb-help" tabindex="0" role="button" aria-label="Help"><span class="tb-help-content" hidden>Instructions: Leave a handoff note.<br>Ping the next agent.</span>?</span><span class="badge text-bg-secondary" data-tb-kanban-count>'),
            'The header carries badge + ? icon + count, the icon content read from the status definitions.'
        );
        // The hover-only carrier left this surface with the ? taking over:
        // no native instructions tooltip anywhere on the board.
        $this->assertFalse($board->contains('title="Instructions:'), 'The board no longer hides the how-to behind a hover-only attribute.');
    }

    /** Every instruction-carrying column gets the icon - not just the first. */
    public function test_every_instruction_carrying_column_gets_the_icon(): void
    {
        $this->addStatus('Handoff', 'First how-to.');
        $this->addStatus('Escalate', 'Second how-to.');
        $board = $this->adminSession()->get('/?page=kanban');

        $this->assertTrue($board->contains('Handoff</span><span class="tb-help" tabindex="0" role="button" aria-label="Help"><span class="tb-help-content" hidden>Instructions: First how-to.</span>?</span>'), 'The first carrying column renders its icon.');
        $this->assertTrue($board->contains('Escalate</span><span class="tb-help" tabindex="0" role="button" aria-label="Help"><span class="tb-help-content" hidden>Instructions: Second how-to.</span>?</span>'), 'The second carrying column renders its icon - one component per column, no copies.');
    }

    /** A column whose status has no instructions stays quiet - no icon noise. */
    public function test_a_column_without_instructions_stays_quiet(): void
    {
        $this->addStatus('Queue', '');
        $board = $this->adminSession()->get('/?page=kanban');

        $this->assertTrue(
            $board->contains('Queue</span><span class="badge text-bg-secondary" data-tb-kanban-count>'),
            'The badge flows straight into the count badge - no icon between, the header renders nothing the status does not carry.'
        );
    }

    /** The component rides the shared engine: focusable, labelled, click/tap + hover + focus triggers. */
    public function test_the_icon_rides_the_shared_engine(): void
    {
        $this->addStatus('Handoff', 'Reachable how-to.');
        $board = $this->adminSession()->get('/?page=kanban');

        // The icon itself: keyboard-focusable (tabindex), announced as a Help
        // button (role + aria-label), a click/tap target - the touch and
        // keyboard reach the AC asks for.
        $this->assertTrue($board->contains('<span class="tb-help" tabindex="0" role="button" aria-label="Help">'), 'The icon is focusable and announced as a Help button.');
        // The render_footer init wires every .tb-help icon: hover, focus and
        // click/tap open it; Escape and outside click close it.
        $this->assertTrue($board->contains("trigger:'hover focus click'"), 'The board page boots the shared tooltip engine over the icon.');
    }

    /** The content follows a status edit - the header can never go stale against the definitions. */
    public function test_the_header_content_follows_a_status_edit(): void
    {
        $admin = $this->adminSession();
        $id = $this->addStatus('Handoff', 'First how-to.');
        $this->assertTrue($admin->get('/?page=kanban')->contains('Instructions: First how-to.'), 'The header starts with the stored instructions.');

        // The status edit page saves new instructions (the real POST, not a
        // SQL shortcut - the whole write path is what moves the header).
        $admin->post('/?page=status_edit&id=' . $id, [
            'action' => 'edit_status', 'id' => (string)$id, 'name' => 'Handoff',
            'sort_order' => '5', 'instructions' => "Revised how-to.\nSecond line.",
        ]);
        $board = $admin->get('/?page=kanban');
        $this->assertTrue($board->contains('Instructions: Revised how-to.<br>Second line.'), 'The revised instructions ride the header icon.');
        $this->assertFalse($board->contains('First how-to.'), 'The old text is gone - no per-column copy kept it alive.');
    }
}
