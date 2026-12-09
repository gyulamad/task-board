<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #145: the kanban stray warning. A column whose live count exceeds its
 * visible cards because a task of that status sits OUTSIDE the picked
 * workflows (workflow NULL or foreign - the #80 shape) hides its #229
 * reorder arrows with no hint why. The render path ships a JSON island
 * (tb_kanban_stray_counts, one grouped query, no new endpoint, no schema
 * change) and the client warns once per column per load through the #272
 * toast factory, which grows one class parameter (default untouched). The
 * suite has no JS runner, so the client rules ride served-text pins (the
 * #295 round-2 precedent); the runtime walk (island -> one warning toast,
 * poll never repeats) rides the UAT in a real browser on the suite-booted
 * app. User-filter incompleteness stays silent by design (the #132
 * disposition): a filtered board with no strays ships no island at all.
 */
final class KanbanStrayToastTest extends E2eTestCase
{
    /** The stray island payload of a board body, decoded. */
    private function island(string $body): array
    {
        if (!preg_match('/<script type="application\/json" data-tb-kanban-strays>(.*?)<\/script>/s', $body, $m)) {
            return [];
        }
        $decoded = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
        return is_array($decoded) ? $decoded : [];
    }

    public function test_a_stray_task_puts_its_column_on_the_island_and_hides_the_arrows(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Scoped one', ['workflow_id' => $this->generalWfId()]);
        $stray = $admin->createTask('Stray one', ['workflow_id' => $this->generalWfId()]);
        // the #80 shape: the task keeps a rendered status but loses its
        // workflow - it counts in the live total, renders in no column.
        TestServer::pdo()->exec('UPDATE tasks SET workflow_id=NULL WHERE id=' . (int)$stray);

        $page = $admin->get('/?page=kanban');
        $this->assertSame(200, $page->status);
        $this->assertSame(
            [['status_id' => 1, 'count' => 1]],
            $this->island($page->body),
            'The island lists exactly the incomplete column with its stray count.'
        );
        $this->assertStringNotContainsString('name="action" value="move_kanban_task"', $page->body, 'The incomplete column renders no reorder pairs (the #229 completeness gate - the silent state the toast now explains).');
    }

    public function test_a_clean_board_renders_no_island_at_all(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Clean one', ['workflow_id' => $this->generalWfId()]);
        $admin->createTask('Clean two', ['workflow_id' => $this->generalWfId()]);

        $page = $admin->get('/?page=kanban');
        $this->assertSame(200, $page->status);
        $this->assertSame([], $this->island($page->body), 'A complete board ships no stray island.');
        $this->assertStringNotContainsString('<script type="application/json" data-tb-kanban-strays>', $page->body, 'No island markup at all - the client has nothing to warn about (the hook string inside the client script always ships, the island tag does not).');
    }

    public function test_a_user_filter_never_creates_a_stray(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Filter hit uniqueword', ['workflow_id' => $this->generalWfId()]);
        $admin->createTask('Filter hidden uniqueword', ['workflow_id' => $this->generalWfId()]);

        // the search narrows the visible cards (user-filter incompleteness),
        // but every task stays workflow-scoped: no island, no toast (AC2 - the
        // #132 disposition keeps this class silent).
        $page = $admin->get('/?page=kanban&q=uniqueword');
        $this->assertSame(200, $page->status);
        $this->assertSame([], $this->island($page->body), 'Filter-missed in-scope cards are not strays.');
        $this->assertStringNotContainsString('<script type="application/json" data-tb-kanban-strays>', $page->body, 'No island on a filtered, stray-free board.');
    }

    public function test_a_foreign_workflow_task_is_a_stray_until_the_pick_covers_it(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Board one', ['workflow_id' => $this->generalWfId()]);
        $foreign = $admin->createTask('Foreign one', ['workflow_id' => $this->generalWfId()]);
        // a second, real workflow; the task keeps its rendered status but its
        // workflow points at the workflow the board does not pick.
        $admin->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'id' => '0', 'name' => 'Side channel 148test',
            'description' => 'stray fixture', 'department_id' => '1',
        ]);
        $wf2 = (int)TestServer::pdo()->query("SELECT id FROM workflows WHERE name='Side channel 148test'")->fetchColumn();
        $this->assertGreaterThan(0, $wf2, 'The fixture workflow exists.');
        TestServer::pdo()->exec('UPDATE tasks SET workflow_id=' . $wf2 . ' WHERE id=' . (int)$foreign);

        $single = $admin->get('/?page=kanban');
        $this->assertSame(
            [['status_id' => 1, 'count' => 1]],
            $this->island($single->body),
            'On the single board the foreign-workflow task is a stray.'
        );

        // picking both workflows scopes the task: the stray clears.
        $both = $admin->get('/?page=kanban&workflow[]=1&workflow[]=' . $wf2);
        $this->assertSame(200, $both->status);
        $this->assertSame([], $this->island($both->body), 'The stray clears exactly when the picked set covers its workflow.');
    }

    /** The character position where the #tb-list-region element closes. */
    private function regionClose(string $body): int
    {
        $start = strpos($body, '<div id="tb-list-region"');
        $this->assertNotFalse($start, 'The board region renders.');
        $depth = 0;
        preg_match_all('/<div\b|<\/div>/', $body, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as [$tag, $pos]) {
            if ($pos < $start) continue;
            $depth += $tag === '<div' ? 1 : -1;
            if ($depth === 0) return $pos + strlen($tag);
        }
        $this->fail('The region element never closes.');
    }

    public function test_the_served_client_carries_the_warning_shape_and_the_once_per_load_guard(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Shape one', ['workflow_id' => $this->generalWfId()]);
        $stray = $admin->createTask('Shape stray', ['workflow_id' => $this->generalWfId()]);
        TestServer::pdo()->exec('UPDATE tasks SET workflow_id=NULL WHERE id=' . (int)$stray);
        $body = $admin->get('/?page=kanban')->body;

        // the factory's class parameter, the default untouched (AC4)
        $this->assertStringContainsString('var toast=function(message,cls)', $body, 'The factory grows the class parameter.');
        $this->assertStringContainsString("t.className='alert '+(cls||'alert-success')+' tb-toast alert-dismissible'", $body, 'The default class stays the success look - existing toasts unchanged.');
        // the warning ride + the naming/fix text fragments (AC1's b and c)
        $this->assertStringContainsString('reorder arrows are hidden', $body, 'The warning explains the hidden arrows.');
        $this->assertStringContainsString('Scope the stray task', $body, 'The warning says how to fix it.');
        $this->assertStringContainsString("'alert-warning'", $body, 'The stray toast picks the warning look.');
        // the once-per-column-per-load guard + the island hook (AC1/AC3)
        $this->assertStringContainsString('TBKanbanStrayToasted', $body, 'The per-load guard ships.');
        $this->assertStringContainsString('data-tb-kanban-strays', $body, 'The island hook ships.');

        // the island and the loop live OUTSIDE the swapped region (AC3: the
        // 10s poll re-render can never repeat a toast): the island tag sits
        // after the region element's close - the refresh engine replaces the
        // region's children only, so a swap can never touch or re-fire it.
        $regionEnd = $this->regionClose($body);
        $islandPos = strpos($body, '<script type="application/json" data-tb-kanban-strays>');
        $this->assertNotFalse($islandPos, 'The island tag renders for the stray.');
        $this->assertGreaterThan($regionEnd, $islandPos, 'The island sits outside the swapped region - a poll swap never touches or re-fires it.');
        $this->assertStringContainsString('poll re-render never', $body, 'The script documents the never-repeat rule.');
    }
}
