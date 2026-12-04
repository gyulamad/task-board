<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;

/**
 * Task #9 - the kanban assignee change keeps the viewport across its reload.
 *
 * The report: changing the assignee(s) on a kanban card and saving refreshes
 * the page and the scroll jumps back to the top. The ticket asks for the
 * preloader during the reload and the scroll position kept (vertical AND
 * horizontal), reusing the task-list solution as shared code (DRY). The
 * shared #2 pair - tb_drag_reload_assets(): the TBDragReload submit API
 * (captures BOTH window axes plus every inner scroller's scrollLeft into the
 * tb-drag-return-scroll marker), the blocking curtain and the instant
 * both-axes reader - already ships on every page, so the fix arms the two
 * assignee-save surfaces with the exact arm lines the reorder surfaces use
 * and invents no new code path: (1) the click-and-select assignee picker's
 * save() builds its form programmatically (no submit event fires), so its
 * bare form.submit() becomes the shared arm line; (2) the task page's
 * quick-changes form arms through its onsubmit attribute exactly like the
 * reorder arrow forms do. No JS runner exists in the suite (the #248-class
 * precedent): these pins read the shipped script text; the RUNTIME behaviour
 * (the vertical restore at scrollY 700, the horizontal restore with x>0 and
 * a scrolled inner container, the curtain during the round-trip, the degrade
 * path and the phone-viewport/touch surfaces) was verified live with real
 * saves in a real browser on the UAT repro - evidence attached to the ticket.
 */
final class AssigneeContinuityTest extends E2eTestCase
{
    public function test_the_card_picker_save_arms_the_shared_continuity_api(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=kanban');
        $this->assertSame(200, $page->status);
        // The picker engine serves the kanban page (delegation, because the
        // cards re-render every 10 seconds) and its save is the exact arm
        // line every reload-producing surface uses since #2 - one arm, the
        // degrade branch intact.
        $this->assertTrue($page->contains('data-tb-pick-engine'), 'The assignee picker engine renders on the kanban page.');
        $this->assertSame(1, substr_count($page->body, 'if(window.TBDragReload){window.TBDragReload.submit(form);}else{form.submit();}'), 'The picker save arms the shared API exactly once, with the degrade branch.');
        // The arm and its engine coexist on the same page: the API the save
        // calls is defined by the shared assets on that very page.
        $this->assertTrue($page->contains('window.TBDragReload={'), 'The TBDragReload submit API ships beside the arm.');
    }

    public function test_the_quick_changes_save_arms_the_shared_continuity_api(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Assignee continuity');
        $page = $admin->get('/?page=task&id=' . $id);
        $this->assertSame(200, $page->status);
        // The quick-changes form is a real <form> now: it arms through the
        // same onsubmit hook the reorder arrow forms use (no submit event
        // fires from TBDragReload's own programmatic submit, so no loop), it
        // keeps posting the exact same quick_task_changes contract, and
        // without the assets the attribute degrades to the plain submit.
        $this->assertSame(1, substr_count($page->body, 'onsubmit="if(window.TBDragReload){TBDragReload.submit(this);return false;}"'), 'The quick-changes form arms the shared reload - exactly one armed form on the task page.');
        $this->assertTrue($page->contains("value=\"quick_task_changes\""), 'The quick-changes contract is unchanged.');
        // The shared assets ship on the task page too: the capture (both
        // window axes plus the inner scrollers) and the reader that restores
        // them and consumes the marker exactly once.
        $this->assertTrue($page->contains("var KEY='tb-drag-return-scroll';"), 'The continuity reader ships on the task page.');
        $this->assertTrue($page->contains('window.TBDragReload={'), 'The TBDragReload submit API ships on the task page.');
        $this->assertTrue($page->contains("window.scrollTo({top:s.y||0,left:s.x||0,behavior:'instant'})"), 'Both window axes restore instantly after the assignee save reload.');
        $this->assertTrue($page->contains('els[i].scrollLeft=s.xs[i]'), 'The inner scrollers restore their horizontal offset after the save reload.');
    }

    public function test_the_curtain_covers_the_assignee_save_round_trip(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=kanban');
        // The report asks to SEE that something happens: the shared blocking
        // curtain (the #2 preloader) covers the picker save's reload - the
        // same overlay, no kanban-only copy (DRY).
        $this->assertTrue($page->contains('.tb-drag-reloader{position:fixed;inset:0;z-index:2000;display:none'), 'The curtain is the shared full-screen overlay.');
        $this->assertTrue($page->contains("if(overlay)overlay.setAttribute('data-on','1');"), 'The save raises the curtain before handing the form over.');
    }
}
