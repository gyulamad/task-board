<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;

/**
 * Task #273: picking a task in the relationship picker fills the search box
 * with the full text of the clicked element. Before this change the pick
 * landed in the hidden select and the hint ("Picked: ...") but the search
 * input itself kept the typed keyword - the box went on showing the filter
 * fragment instead of the task the visitor actually chose.
 *
 * The suite has no JS runner, so the pin is the implementation text (the
 * same discipline the #237 pins in RelationshipsTest keep): the pick step
 * must write the clicked row's full text ("#id - title") into the search
 * input exactly once, right after the hidden select takes the value - and
 * the surrounding pick flow (the hidden value holder, the focus-free
 * mousedown pick, the Escape restore) stays byte-identical.
 */
final class RelationshipPickerPickFillTest extends E2eTestCase
{
    public function test_the_relationship_pick_fills_the_search_input_with_the_picked_text(): void
    {
        $admin = $this->adminSession();
        $source = $admin->createTask('Alpha pick-fill source');
        $target = $admin->createTask('Beta pick-fill target');

        $page = $admin->taskPage($source);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('Beta pick-fill target'), 'The picker offers the other task.');

        // #273: the pick writes the clicked row's full text into the search
        // input. Exactly once - the single place the fill may happen is the
        // pick step, so a stray copy elsewhere in the script fails this pin.
        $this->assertSame(1, substr_count($page->body, 'input.value=o.text;'), 'The pick fills the input exactly once - inside the pick step.');

        // The fill sits inside the pick step, immediately after the hidden
        // select takes the picked value - the input mirrors what is about to
        // be linked, then the panel closes.
        $this->assertMatchesRegularExpression(
            "/function pick\(i\)\{[\s\S]*?select\.value=o\.value;[\s\S]*?input\.value=o\.text;/",
            $page->body,
            'The fill happens inside the pick step, right after the hidden select takes the value.'
        );

        // Guards: the fill must not disturb the pick flow it joined - the
        // hidden value holder, the focus-free mousedown pick, the Escape
        // restore and the hint confirmation all stay byte-identical.
        $this->assertStringContainsString('select.value=o.value;', $page->body, 'The hidden value holder still takes the picked id.');
        $this->assertStringContainsString("panel.addEventListener('mousedown',function(e){", $page->body, 'Mouse and touch still pick on mousedown without moving the focus.');
        $this->assertStringContainsString("else if(e.key==='Escape'){input.value='';render();setExpanded(false);}", $page->body, 'Escape still empties the box and restores the full list.');
        $this->assertStringContainsString("'Picked: '+o.text+", $page->body, 'The hint still confirms the pick.');
    }
}
