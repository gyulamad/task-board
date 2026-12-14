<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;

/**
 * Task #205: a page that is not a list page but falls through into the task
 * list render (?page=board in the report, a non-admin's ?page=admin, any
 * unknown name) used to render the plain, unfiltered list, because the list
 * view memory (#113/#188) keys on the canonical page names and an unknown
 * page is in none of them. That alias render was coherent on its own but
 * its links were not: every pagination, sort and filter link the list emits
 * carries the canonical ?page=tasks name, so paging the alias view landed
 * on the canonical page, which replayed the account's stored view - a
 * different selection than the alias had just advertised. The reported
 * shape: the alias list advertises 22 tasks / 2 pages, its own page-2 link
 * is a bare ?page=tasks&p=2 (the p key never enters the stored view) and
 * the replayed stored view answers "No tasks found".
 *
 * The fix mirrors: the fall-through render replays the 'tasks' stored view
 * exactly like the canonical page would, without owning it (no capture, no
 * clear), so both URLs always describe the same set and every pinned
 * fall-through contract (?page=tasks-v2 as any unknown page,
 * ?page=user&id=N and ?page=admin for a non-admin) keeps rendering 200.
 */
final class UnknownPageListMirrorTest extends E2eTestCase
{
    public function test_the_fallthrough_list_renders_the_view_the_canonical_page_renders(): void
    {
        $admin = $this->adminSession();
        $alpha = $admin->createTask('Alpha mirror token');
        $admin->createTask('Beta outsider');

        // The stored view narrows to the Alpha row, like a picked saved search.
        $admin->get('/?page=tasks&q=Alpha');
        $admin->taskPage($alpha);

        $alias = $admin->get('/?page=board');
        $canonical = $admin->get('/?page=tasks');
        $this->assertSame(200, $alias->status, 'The unknown page still renders the task list (the pinned fall-through).');
        $this->assertTrue($alias->contains('#' . $alpha . ' · Alpha mirror token'), 'The mirrored view carries the stored filter.');
        $this->assertFalse(str_contains($alias->body, 'Beta outsider'), 'The row outside the stored view never renders on the alias.');
        $this->assertTrue($alias->contains('value="Alpha"'), 'The alias render states the filter it replayed.');
        // Same view: identical minus the realtime region's render timestamp
        // and the #155 rewrite's own page key (each page names itself there).
        $strip = function (string $b): string {
            $b = preg_replace('/data-tb-rendered-at="[0-9.]+"/', '', $b);
            return preg_replace('/var q="page=(tasks|board)\\\\u0026/', 'var q="page=LIST\\\\u0026', $b);
        };
        $this->assertSame($strip($canonical->body), $strip($alias->body), 'Alias and canonical render the same replayed view.');
    }

    public function test_the_mirror_never_captures_and_never_clears(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Alpha memory token');

        // The account's stored view stays what the canonical page arranged.
        $admin->get('/?page=tasks&q=Alpha');
        $admin->taskPage(1);

        // An expressed filter on the alias renders filtered but must not
        // refresh the stored copy - a junk URL never rewrites the memory.
        $junk = $admin->get('/?page=board&q=zzz-nomatch');
        $this->assertSame(200, $junk->status);
        $this->assertTrue($junk->contains('No tasks found'), 'The expressed junk filter renders its own empty list.');
        $this->assertTrue($admin->get('/?page=tasks')->contains('Alpha memory token'), 'The stored view survives the alias visit untouched.');

        // clear_search on the alias renders plain without deleting anything:
        // only the canonical clear owns the stored copy.
        $cleared = $admin->get('/?page=board&clear_search=1');
        $this->assertSame(200, $cleared->status);
        $this->assertTrue($cleared->contains('Alpha memory token'), 'The plain list renders.');
        $this->assertTrue($admin->get('/?page=tasks')->contains('value="Alpha"'), 'The stored view survives the alias clear.');
    }

    public function test_paging_the_replayed_view_shows_the_remaining_rows(): void
    {
        // The canonical paged flow this fix must not disturb (AC1): the
        // stored view matches 21 tasks, page 2 carries exactly the one
        // remaining row - the advertised total and the paged rows agree.
        $admin = $this->adminSession();
        for ($i = 1; $i <= 21; $i++) {
            $admin->createTask('Alpha row ' . $i);
        }
        $admin->createTask('Beta outsider');

        $admin->get('/?page=tasks&q=Alpha');
        $admin->taskPage(1);

        $page2 = $admin->get('/?page=tasks&p=2');
        $this->assertSame(200, $page2->status);
        $this->assertFalse(str_contains($page2->body, 'No tasks found'), 'The 21-row view has a non-empty page 2.');
        $this->assertTrue($page2->contains('21 tasks'), 'The advertised total rides the paged URL too.');
        $this->assertSame(1, substr_count($page2->body, 'Alpha row '), 'Page 2 carries exactly the one remaining row.');
        $this->assertFalse(str_contains($page2->body, 'Beta outsider'), 'The row outside the stored view never renders.');
    }

    public function test_the_alias_no_longer_advertises_a_set_it_cannot_page(): void
    {
        // The reported mismatch end to end: with a stored view that matches
        // nothing, the alias used to render the plain 22-task list (2 pages)
        // while its own page-2 link replayed the stored view and answered
        // "No tasks found". With the mirror the alias IS the replayed view:
        // the same empty set, no phantom count, on either URL.
        $admin = $this->adminSession();
        $admin->createTask('Alpha visible token');

        $admin->get('/?page=tasks&q=zzz-nomatch');
        $admin->taskPage(1);

        $alias = $admin->get('/?page=board');
        $this->assertSame(200, $alias->status);
        $this->assertTrue($alias->contains('No tasks found'), 'The mirrored stored view says so on the alias.');
        $this->assertTrue($alias->contains('0 tasks'), 'The advertised total matches the replayed view, not the plain list.');

        $page2 = $admin->get('/?page=tasks&p=2');
        $this->assertTrue($page2->contains('No tasks found'), 'The same view on the canonical paged URL: no rows either side.');
    }
}
