<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\TestServer;

final class RelationshipsTest extends E2eTestCase
{
    public function test_tasks_can_be_linked_and_unlinked(): void
    {
        $admin = $this->adminSession();
        $blocker = $admin->createTask('Blocker task');
        $blocked = $admin->createTask('Blocked task');

        $link = $admin->post('/?page=task&id=' . $blocker, [
            'action' => 'link_task',
            'task_id' => (string)$blocker,
            'related_task_id' => (string)$blocked,
            'link_type' => 'blocks',
        ]);
        $this->assertSame(302, $link->status);

        $page = $admin->taskPage($blocker);
        $this->assertTrue($page->contains('blocks'));
        $this->assertTrue($page->contains('#' . $blocked . ' Blocked task'));
        $this->assertTrue($page->contains('Relationship added'));

        $links = TestServer::pdo()->query('SELECT COUNT(*) FROM task_links WHERE task_id=' . $blocker)->fetchColumn();
        $this->assertSame('1', (string)$links);

        $unlink = $admin->post('/?page=task&id=' . $blocker, [
            'action' => 'unlink_task',
            'task_id' => (string)$blocker,
            'related_task_id' => (string)$blocked,
            'link_type' => 'blocks',
        ]);
        $this->assertSame(302, $unlink->status);
        $pageAfter = $admin->taskPage($blocker);
        $this->assertFalse($pageAfter->contains('#' . $blocked . ' Blocked task'));
        $linksAfter = TestServer::pdo()->query('SELECT COUNT(*) FROM task_links WHERE task_id=' . $blocker)->fetchColumn();
        $this->assertSame('0', (string)$linksAfter);
    }

    public function test_all_three_link_types_are_supported(): void
    {
        $admin = $this->adminSession();
        $main = $admin->createTask('Main task');
        $other1 = $admin->createTask('Other one');
        $other2 = $admin->createTask('Other two');
        $other3 = $admin->createTask('Other three');

        foreach ([[$other1, 'blocks'], [$other2, 'depends_on'], [$other3, 'relates_to']] as [$other, $type]) {
            $admin->post('/?page=task&id=' . $main, [
                'action' => 'link_task',
                'task_id' => (string)$main,
                'related_task_id' => (string)$other,
                'link_type' => $type,
            ]);
        }
        $types = TestServer::pdo()->query('SELECT link_type FROM task_links WHERE task_id=' . $main)->fetchAll();
        $this->assertCount(3, $types);
    }

    public function test_linking_a_task_to_itself_is_rejected(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Lonely task');

        $response = $admin->post('/?page=task&id=' . $id, [
            'action' => 'link_task',
            'task_id' => (string)$id,
            'related_task_id' => (string)$id,
            'link_type' => 'blocks',
        ]);
        $this->assertSame(200, $response->status);
        $this->assertTrue($response->contains('Invalid task relationship.'));
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM task_links')->fetchColumn());
    }

    public function test_unknown_link_types_are_rejected(): void
    {
        $admin = $this->adminSession();
        $first = $admin->createTask('First');
        $second = $admin->createTask('Second');

        $response = $admin->post('/?page=task&id=' . $first, [
            'action' => 'link_task',
            'task_id' => (string)$first,
            'related_task_id' => (string)$second,
            'link_type' => 'marries',
        ]);
        $this->assertTrue($response->contains('Invalid task relationship.'));
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM task_links')->fetchColumn());
    }

    public function test_duplicate_links_are_ignored(): void
    {
        $admin = $this->adminSession();
        $first = $admin->createTask('First');
        $second = $admin->createTask('Second');

        for ($i = 0; $i < 3; $i++) {
            $response = $admin->post('/?page=task&id=' . $first, [
                'action' => 'link_task',
                'task_id' => (string)$first,
                'related_task_id' => (string)$second,
                'link_type' => 'relates_to',
            ]);
            $this->assertSame(302, $response->status);
        }
        $this->assertSame(1, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM task_links')->fetchColumn());
    }

    // Task #180: the relationship picker is a search select - a search input
    // filters the native select's option list while the select itself stays
    // the real, required form control (no-JS fallback intact), an honest
    // empty option replaces the silent newest-task default, and a live hint
    // reports the match count.
    public function test_relationship_picker_is_a_search_select(): void
    {
        $admin = $this->adminSession();
        $main = $admin->createTask('Picker main');
        $alpha = $admin->createTask('Alpha reticle');

        $page = $admin->taskPage($main);

        $this->assertTrue($page->contains('data-tb-task-search'), 'The search input renders above the picker.');
        $this->assertTrue($page->contains('placeholder="Type to filter tasks..."'));
        $this->assertTrue($page->contains('aria-label="Search tasks to link"'));
        $this->assertTrue($page->contains('name="related_task_id" required data-tb-task-options'), 'The native select stays the real, required form control.');
        $this->assertTrue($page->contains('<option value="" disabled hidden selected data-tb-task-empty>No matching tasks</option>'), 'The picker starts empty instead of silently preselecting the newest task - the placeholder must carry selected, because the native default skips disabled options and would preselect the newest task.');
        $this->assertTrue($page->contains('id="tb-related-task-hint" data-tb-task-hint aria-live="polite"'), 'A live region reports the match count.');
        $this->assertTrue($page->contains('aria-describedby="tb-related-task-hint"'));
        $this->assertTrue($page->contains('value="' . $alpha . '">#' . $alpha . ' - Alpha reticle</option>'), 'Every linkable task is still an option.');
        // #237: the two inputs of the #180 pair (search text + native select)
        // are combined into ONE autocomplete combobox - the search input owns
        // a custom listbox panel, the select stays in the form as the hidden
        // value holder (and the no-JS dropdown).
        $this->assertTrue($page->contains('data-tb-task-complete'), 'The picker renders inside the combobox wrapper (#237).');
        $this->assertTrue($page->contains('role="combobox"'), 'The search input is the combobox - the single visible input of the picker (#237).');
        $this->assertTrue($page->contains('aria-controls="tb-related-task-list"'), 'The combobox owns the custom listbox panel.');
        $this->assertTrue($page->contains('id="tb-related-task-list" data-tb-task-list role="listbox" aria-label="Matching tasks" hidden'), 'The matches render in a custom listbox panel that starts closed.');
        $this->assertTrue($page->contains('aria-expanded="false"'), 'The combobox starts collapsed.');
    }

    public function test_relationship_picker_excludes_the_page_task_and_archived_tasks(): void
    {
        $admin = $this->adminSession();
        $main = $admin->createTask('Picker main');
        $visible = $admin->createTask('Picker visible');
        $archived = $admin->createTask('Picker archived');
        $admin->post('/?page=task&id=' . $archived, ['action' => 'archive_task', 'id' => (string)$archived]);

        $page = $admin->taskPage($main);
        $this->assertTrue($page->contains('value="' . $visible . '">#' . $visible . ' - Picker visible</option>'));
        $this->assertFalse($page->contains('#' . $main . ' - Picker main</option>'), 'The page task never offers itself as a relationship.');
        $this->assertFalse($page->contains('#' . $archived . ' - Picker archived</option>'), 'Archived tasks stay out of the picker.');

        $archivedPage = $admin->taskPage($archived);
        $this->assertTrue($archivedPage->contains('data-tb-task-search'), 'The picker renders with its search on archived task pages too - linking stays allowed there.');
    }

    public function test_relationship_picker_script_filters_matches_and_restores_the_list(): void
    {
        $admin = $this->adminSession();
        $main = $admin->createTask('Script main');

        $body = $admin->taskPage($main)->body;

        $this->assertStringContainsString("o.text.toLowerCase().indexOf(q)!==-1", $body, 'The filter is a case-insensitive substring match on "#id - title".');
        $this->assertStringContainsString("row.setAttribute('data-tb-task-option',matches[k].value);", $body, 'The matches render as panel rows carrying the option value - the native options themselves are never touched.');
        $this->assertStringContainsString('select.value=matches[0].value;', $body, 'Exactly one match preselects itself.');
        $this->assertStringContainsString("if(!picked||!kept||picked.hasAttribute('data-tb-task-empty')){select.value='';}", $body, 'A filter that hides the picked task resets the selection instead of silently linking an invisible option.');
        $this->assertStringContainsString("none.textContent='No matching tasks';", $body, 'The honest empty state renders in the panel when nothing matches.');
        $this->assertStringContainsString("'No task matches your search.'", $body);
        $this->assertStringContainsString("else if(e.key==='Escape'){input.value='';render();setExpanded(false);}", $body, 'Escape empties the search and restores the full list.');
        $this->assertStringContainsString("else if(select.value===''){e.preventDefault();}", $body, 'Enter cannot submit mid-search on an empty selection.');
        $this->assertStringContainsString("q===''||o.text.toLowerCase()", $body, 'An emptied search restores every option.');
        $this->assertStringContainsString("'Picked: '+o.text+", $body, 'The pick is confirmed in the hint - the hidden value holder stays honest.');
    }

    public function test_relationship_picker_typing_never_leaves_the_input(): void
    {
        // #237: the report - "when I start typing something the dropdown
        // select opens and gets active (focus on it) and I can not continue
        // typing". The #180 v2 opener (showPicker on the native select) is
        // the root cause: while the native popup is open it owns the
        // keyboard, so the caret left the search input on every keystroke.
        // The fix removes the native picker from the typing path entirely -
        // the matches render in a custom panel under the SAME input, so the
        // page neither opens a native popup nor moves the focus anywhere.
        $admin = $this->adminSession();
        $main = $admin->createTask('Picker focus main');

        $body = $admin->taskPage($main)->body;

        $this->assertStringNotContainsString('select.showPicker', $body, 'The native open CALL is gone from the typing path - the showPicker popup owning the keyboard was the #237 root cause (only the history comment may still name it).');
        // #237 pinned the WHOLE page body: no '.focus(' anywhere, because the
        // picker's typing path must never move the focus. #297 adds the
        // assignee editor to this page - a dialog that intentionally manages
        // focus (opening moves it into the editor, Escape returns it), which
        // never runs while anyone types in the relation input - so the pin
        // scopes to the picker's own script region: typing in the relation
        // input still never leaves the input.
        $pickerStart = strpos($body, 'Task #237: the relationship picker is ONE input');
        $this->assertNotFalse($pickerStart, 'The picker script renders.');
        $pickerEnd = strpos($body, '</script>', $pickerStart);
        $this->assertNotFalse($pickerEnd, 'The picker script ends.');
        $this->assertStringNotContainsString('.focus(', substr($body, $pickerStart, $pickerEnd - $pickerStart), 'The script never moves the focus anywhere - every keystroke stays in the input.');
        // #296's click-select editor and #297's assignee engine are the only
        // scripts on the page allowed to move the focus: the editor focuses its
        // search input when opened; the engine focuses the input on open and
        // returns the focus to the trigger on close. No script besides those
        // three calls may move the focus anywhere.
        $this->assertSame(3, substr_count($body, '.focus('), 'The only focus calls on the page are the #296 editor\'s open-focus and the #297 engine\'s open + close-return; the picker still never moves the focus.');
        $this->assertStringContainsString('function openPanel(){', $body, 'The open step is its own function beside the render step.');
        $this->assertStringContainsString("input.addEventListener('input',openPanel);", $body, 'Every input event re-filters AND re-opens the panel - the matches are visible as they narrow, with no native popup involved.');
        $this->assertStringContainsString('select.required=false;', $body, 'The JS owns the empty-pick guard so the hidden value holder cannot trap native validation.');
        $this->assertStringContainsString("select.classList.add('d-none');", $body, 'The native select hides only when JS runs - without JS the plain dropdown still works.');
        $this->assertStringContainsString("panel.addEventListener('mousedown',function(e){", $body, 'Mouse and touch pick rows on mousedown with the default prevented - picking never moves the focus.');
        $this->assertStringContainsString("e.key==='ArrowDown'", $body, 'ArrowDown navigates the panel from the input keydown - no focus move.');
        $this->assertStringContainsString("e.key==='ArrowUp'", $body, 'ArrowUp navigates the panel from the input keydown - no focus move.');
        $this->assertStringContainsString("input.setAttribute('aria-expanded',v?'true':'false');", $body, 'The combobox exposes its open state for assistive tech.');
        $this->assertStringContainsString("form.addEventListener('submit',function(e){", $body, 'An empty pick is refused on submit with the reason in the hint.');
        $this->assertStringContainsString("'No task picked - search and pick a task from the list first.'", $body, 'The refused submit tells the user why.');
    }

    // Task #238: a relationship is ONE row in task_links, but the task view
    // only queried the side that created it - opening the OTHER task showed
    // no trace of the relation ("no visual clue that the relation to the
    // other task I just created exists"). The Relationships card must render
    // relations on BOTH sides: the incoming rows read their inverse meaning
    // (Blocked by / Depended on by / Related to), and the remove button stays
    // on the side that owns the link row.
    public function test_a_relation_created_on_one_task_is_visible_on_the_other_task(): void
    {
        $admin = $this->adminSession();
        $a = $admin->createTask('Relation source');
        $b = $admin->createTask('Relation target');

        $link = $admin->post('/?page=task&id=' . $a, [
            'action' => 'link_task',
            'task_id' => (string)$a,
            'related_task_id' => (string)$b,
            'link_type' => 'relates_to',
        ]);
        $this->assertSame(302, $link->status);

        $sourcePage = $admin->taskPage($a);
        $this->assertTrue($sourcePage->contains('>#' . $b . ' Relation target</a>'), 'The creating side still shows the linked task.');

        $targetPage = $admin->taskPage($b);
        $this->assertTrue($targetPage->contains('>#' . $a . ' Relation source</a>'), 'The other task must show the relation too - this is the #238 report.');
        $this->assertTrue($targetPage->contains('<span class="badge text-bg-secondary">Related to</span>'), 'The incoming row reads the inverse label, not the raw enum.');
    }

    public function test_incoming_directional_links_show_the_inverse_meaning(): void
    {
        $admin = $this->adminSession();
        $blocker = $admin->createTask('The blocker');
        $blocked = $admin->createTask('The blocked');
        $dependency = $admin->createTask('The dependency');
        $dependent = $admin->createTask('The dependent');

        $admin->post('/?page=task&id=' . $blocker, [
            'action' => 'link_task', 'task_id' => (string)$blocker, 'related_task_id' => (string)$blocked, 'link_type' => 'blocks',
        ]);
        $admin->post('/?page=task&id=' . $dependent, [
            'action' => 'link_task', 'task_id' => (string)$dependent, 'related_task_id' => (string)$dependency, 'link_type' => 'depends_on',
        ]);

        $blockedPage = $admin->taskPage($blocked);
        $this->assertTrue($blockedPage->contains('<span class="badge text-bg-secondary">Blocked by</span>'), 'A blocks-link reads "Blocked by" on the blocked task.');
        $this->assertTrue($blockedPage->contains('>#' . $blocker . ' The blocker</a>'));

        $dependencyPage = $admin->taskPage($dependency);
        $this->assertTrue($dependencyPage->contains('<span class="badge text-bg-secondary">Depended on by</span>'), 'A depends_on-link reads "Depended on by" on the prerequisite.');
        $this->assertTrue($dependencyPage->contains('>#' . $dependent . ' The dependent</a>'));

        // The creating sides keep their own rendering byte-identical.
        $this->assertTrue($admin->taskPage($blocker)->contains('>blocks</span>'));
        $this->assertTrue($admin->taskPage($dependent)->contains('>depends_on</span>'));
    }

    // #298 (2) reversed the #238 design call this pin froze: the report -
    // "the relation can be deleted only from one side - this is wrong. I
    // need delete link/button on both side." The mirror side now carries
    // its own remove button (posting the owning row's ids), while the
    // owner-side form is unchanged.
    public function test_the_incoming_side_lists_the_link_with_its_own_remove_button(): void
    {
        $admin = $this->adminSession();
        $a = $admin->createTask('Owner side');
        $b = $admin->createTask('Mirror side');

        $admin->post('/?page=task&id=' . $a, [
            'action' => 'link_task', 'task_id' => (string)$a, 'related_task_id' => (string)$b, 'link_type' => 'relates_to',
        ]);

        $this->assertTrue($admin->taskPage($a)->contains('value="unlink_task"'), 'The owning side keeps its remove button.');
        $mirror = $admin->taskPage($b);
        $this->assertTrue($mirror->contains('value="unlink_task"'), 'The mirror side carries its own remove button now (the #298 report).');
        $this->assertTrue($mirror->contains('value="' . $a . '"><input type="hidden" name="related_task_id" value="' . $b . '"'), 'The mirror remove form posts the OWNING row\'s ids, so the same unlink delete applies.');
    }

    public function test_removing_the_link_clears_it_on_both_sides(): void
    {
        $admin = $this->adminSession();
        $a = $admin->createTask('Owner side');
        $b = $admin->createTask('Mirror side');

        $admin->post('/?page=task&id=' . $a, [
            'action' => 'link_task', 'task_id' => (string)$a, 'related_task_id' => (string)$b, 'link_type' => 'relates_to',
        ]);
        $this->assertTrue($admin->taskPage($b)->contains('>#' . $a . ' Owner side</a>'), 'Sanity: the mirror row is there before the removal.');

        $admin->post('/?page=task&id=' . $a, [
            'action' => 'unlink_task', 'task_id' => (string)$a, 'related_task_id' => (string)$b, 'link_type' => 'relates_to',
        ]);

        $this->assertFalse($admin->taskPage($a)->contains('#' . $b . ' Mirror side</a>'), 'The owning side drops the row.');
        $this->assertFalse($admin->taskPage($b)->contains('#' . $a . ' Owner side</a>'), 'The mirror side drops the row too.');
    }
}
