<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #1 - the helper texts move into "?" tooltips.
 *
 * The report names the advanced search form's narrowing sentence and a
 * handful of create-form examples, then "so many more" everywhere: every
 * static form-text helper block leaves the visible UI and becomes a small
 * "?" icon (tb_help()) whose text opens as a bootstrap tooltip on hover,
 * focus or click. Nothing is lost - the exact sentences that used to render
 * are pinned here INSIDE their icons (the data-tb-help attribute or the
 * hidden .tb-help-content child that carries a link), and the pre-#1 pins of
 * the other suites keep passing because they read the same strings from the
 * same bodies. The two Settings previews stay visible on purpose: they render
 * the live formatted current time the visitor is picking against - they are
 * the result display, not helper text.
 */
final class HelperTooltipsTest extends \TaskBoard\Tests\E2E\E2eTestCase
{
    /** Creates a task through the real create form and returns its id. */
    private function createTask(AppSession $admin, string $title): int
    {
        $admin->post('/?page=new', [
            'action' => 'save_task', 'id' => '0',
            'title' => $title, 'description' => 'body',
            'status_id' => '1', 'parent_id' => '', 'assignees' => [],
        ]);
        return (int)TestServer::pdo()->query('SELECT MAX(id) FROM tasks')->fetchColumn();
    }

    public function test_the_task_create_form_renders_icons_instead_of_helper_texts(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=new');
        $this->assertSame(200, $page->status);

        // The named examples are gone from the visible markup...
        $this->assertFalse($page->contains('<div class="form-text">Narrows the workflow and status lists'), 'The department scope sentence no longer renders as a form-text block.');
        $this->assertFalse($page->contains('<div class="form-text">Pick the workflow this task belongs to'), 'The workflow sentence no longer renders as a form-text block.');
        $this->assertFalse($page->contains('<div class="form-text">With nothing picked every status shows'), 'The status sentence no longer renders as a form-text block.');

        // ...and survive inside their icons.
        $this->assertTrue($page->contains('data-tb-help="Narrows the workflow and status lists'), 'The department scope sentence rides the icon attribute.');
        $this->assertTrue($page->contains('data-tb-help="With nothing picked every status shows'), 'The status sentence rides the icon attribute.');
        $this->assertTrue($page->contains('data-tb-help="How big the task is'), 'The complexity sentence rides the icon attribute.');
        $this->assertTrue($page->contains('data-tb-help="Ordering weight of the task'), 'The priority sentence rides the icon attribute.');
        $this->assertTrue($page->contains('data-tb-help="When the task should be done.'), 'The deadline sentence rides the icon attribute.');
        $this->assertTrue($page->contains('data-tb-help="The select is managed by the ticket type catalog'), 'The ticket type sentence rides the icon attribute.');
        $this->assertTrue($page->contains('data-tb-help="Tick a name to assign the task.'), 'The assignees sentence rides the icon attribute.');

        // The workflow pick's tooltip keeps its Workflows link (html mode).
        $this->assertTrue($page->contains('tb-help-content" hidden>Pick the workflow this task belongs to'), 'The workflow tooltip carries its markup in the hidden child.');
        $this->assertTrue($page->contains('href="?page=workflows">Workflows</a> page.'), 'The Workflows link survives inside the tooltip.');
    }

    public function test_the_shared_filter_card_uses_icons_on_both_surfaces(): void
    {
        $admin = $this->adminSession();

        // The task list and the kanban board share one renderer: both carry
        // the narrowing sentence as an icon, neither renders the block.
        foreach (['tasks' => 'task list', 'kanban' => 'kanban board'] as $pageName => $surface) {
            $page = $admin->get('/?page=' . $pageName);
            $this->assertSame(200, $page->status);
            $this->assertFalse($page->contains('<div class="form-text small mb-0">The list follows the department'), 'The ' . $surface . ' no longer renders the narrowing block.');
            $this->assertTrue($page->contains('data-tb-help="The list follows the department and workflow picks'), 'The ' . $surface . ' narrowing sentence rides the Statuses icon.');
            $this->assertTrue($page->contains('data-tb-help="Hold Ctrl/Cmd to pick several values in a dropdown'), 'The ' . $surface . ' multi-pick sentence rides the Filter icon.');
        }
    }

    public function test_the_board_footnote_becomes_a_tooltip(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=kanban');
        $this->assertSame(200, $page->status);
        $this->assertFalse($page->contains('<p class="small muted mt-3">Same filters and saved searches'), 'The board footnote paragraph no longer renders under the columns.');
        $this->assertTrue($page->contains('data-tb-help="Same filters and saved searches as the task list'), 'The footnote rides the board icon.');
        $this->assertTrue($page->contains('data-tb-help="Same filters and saved searches as the task list — the two views share one implementation.'), 'The footnote text is preserved word for word.');
    }

    public function test_the_quick_changes_form_moves_its_hints_into_icons(): void
    {
        $admin = $this->adminSession();
        $id = $this->createTask($admin, 'Quick changes helper task');
        $page = $admin->get('/?page=task&id=' . $id);
        $this->assertSame(200, $page->status);
        $this->assertFalse($page->contains('<div class="form-text mb-2">Optional - an empty box saves nothing'), 'The quick comment hint no longer renders as a block.');
        // #47: the reduced card carries the comment alone - the pickers (and
        // their hints) left the card with the #296/#297 click editors.
        $this->assertTrue($page->contains('data-tb-help="Optional - an empty box saves nothing.'), 'The quick comment hint rides the Comment icon.');
        $this->assertFalse($page->contains('data-tb-help="Ctrl/Cmd-click for several; an empty selection unassigns everybody.'), 'The assignees hint left the card with the picker.');
    }

    public function test_the_edit_form_keeps_the_same_sentences_in_icons(): void
    {
        $admin = $this->adminSession();
        $id = $this->createTask($admin, 'Edit form helper task');
        $page = $admin->get('/?page=edit&id=' . $id);
        $this->assertSame(200, $page->status);
        $this->assertFalse($page->contains('<div class="form-text">Optional - an empty box saves no comment.'), 'The edit comment hint no longer renders as a block.');
        $this->assertTrue($page->contains('data-tb-help="Optional - an empty box saves no comment.'), 'The edit comment hint rides the icon.');
        $this->assertTrue($page->contains('data-tb-help="Narrows the workflow and status lists'), 'The edit form carries the department scope icon too.');
    }

    public function test_every_page_ships_the_tooltip_engine_with_the_icon_style(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=kanban');
        $this->assertTrue($page->contains('.tb-help{display:inline-block'), 'The icon style ships in the shared header stylesheet.');
        $this->assertTrue($page->contains("new bootstrap.Tooltip(el,"), 'The init script wires a bootstrap Tooltip per icon.');
        $this->assertTrue($page->contains("trigger:'hover focus click'"), 'The tooltip opens on hover, focus and click.');
        $this->assertTrue($page->contains("e.key==='Escape'"), 'Escape dismisses the open tooltip.');
    }
}
