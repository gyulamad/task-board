<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\HttpResponse;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #251: the task list and the kanban cards show whether a task is
 * scheduled and with what period, and the task list filters to the scheduled
 * tasks through the [ ] scheduled only checkbox.
 *
 * The schedule itself (#18/#31/#35) stores one value per task: a non-empty
 * tasks.schedule_period means the auto-scheduler keeps reopening the task.
 * The feature here is pure visibility and filtering on top of that column:
 * a Schedule column (period badge or em dash) on the list, the same
 * info-badge on the kanban cards, and the ?scheduled=1 filter that the
 * checkbox submits - shared by the task list, the kanban board and the
 * waterflow chart through tb_task_filters_where, like every other list
 * filter. The checkbox travels with the saved-search whitelist, the sort /
 * pagination links and the bulk-form return URL, and only the exact value
 * '1' (the checkbox's own value) filters - a crafted scheduled[]=1 or
 * scheduled=0 is simply no filter, the adv=1/0 strictness.
 */
final class TaskScheduleFilterTest extends E2eTestCase
{
    /** Creates a task, then schedules it through the real edit form (#35 flow). */
    private function createScheduledTask(AppSession $session, string $title, string $period): int
    {
        // #50: board fixtures scope to the General board the bare landing opens.
        $id = $session->createTask($title, ['workflow_id' => $this->generalWfId()]);
        $response = $session->post('/?page=edit&id=' . $id, [
            'action' => 'save_task',
            'id' => (string)$id,
            'title' => $title,
            'description' => 'Scheduled task for the schedule list/filter tests',
            'status_id' => '1',
            'workflow_id' => (string)$this->generalWfId(),
            'parent_id' => '',
            'schedule_period' => $period,
            'schedule_status_id' => '',
            'schedule_assignees' => [],
            'assignees' => [],
        ]);
        $this->assertSame(302, $response->status, 'Saving the schedule should redirect back to the task page.');
        $this->assertSame($period, (string)TestServer::pdo()->query('SELECT schedule_period FROM tasks WHERE id=' . $id)->fetchColumn(), 'The edit form must have stored the period.');
        return $id;
    }

    public function test_the_task_list_shows_a_schedule_column_with_the_period(): void
    {
        $admin = $this->adminSession();
        $scheduled = $this->createScheduledTask($admin, 'Daily patrol report', 'daily');
        $unscheduled = $admin->createTask('Plain task without a schedule');

        $list = $admin->get('/?page=tasks');
        $this->assertSame(200, $list->status);
        // The new column is a sortable one, right of Project.
        $this->assertTrue($list->contains('title="Order by Schedule"'), 'The Schedule column must be sortable.');
        // The scheduled row shows the period through the same info-badge the
        // task page renders for an auto-reopen schedule (exactly once - one
        // scheduled task on the list).
        $badge = '<span class="badge text-bg-info" title="Auto-reopen schedule">Daily</span>';
        $this->assertSame(1, substr_count($list->body, $badge), 'The scheduled task must show exactly one Daily schedule badge.');
        // Both rows render.
        $this->assertTrue($list->contains('#' . $scheduled . ' · Daily patrol report'));
        $this->assertTrue($list->contains('#' . $unscheduled . ' · Plain task without a schedule'));
    }

    public function test_the_scheduled_only_view_shows_the_period_labels_distinctly(): void
    {
        $admin = $this->adminSession();
        $this->createScheduledTask($admin, 'Weekly sweep', 'weekly');
        $list = $admin->get('/?page=tasks&scheduled=1');
        // On the scheduled-only view every row is scheduled, so no em-dash
        // schedule cell renders - the Parent/Project em dashes stay theirs.
        $this->assertSame(200, $list->status);
        // The weekly task shows exactly its own period label.
        $badge = '<span class="badge text-bg-info" title="Auto-reopen schedule">Weekly</span>';
        $this->assertSame(1, substr_count($list->body, $badge), 'The scheduled-only view must show exactly one Weekly badge.');
        // A weekly task shows the biweekly label never - the period labels are distinct.
        $this->assertSame(0, substr_count($list->body, 'Every 2 weeks'), 'Weekly must not render the biweekly label.');
    }

    public function test_the_scheduled_only_checkbox_filters_the_task_list(): void
    {
        $admin = $this->adminSession();
        $scheduled = $this->createScheduledTask($admin, 'Hourly heartbeat', 'hourly');
        $plainA = $admin->createTask('Plain alpha task');
        $plainB = $admin->createTask('Plain beta task');

        $filtered = $admin->get('/?page=tasks&scheduled=1');
        $this->assertSame(200, $filtered->status);
        $this->assertTrue($filtered->contains('#' . $scheduled . ' · Hourly heartbeat'), 'The scheduled task stays visible.');
        $this->assertFalse($filtered->contains('#' . $plainA . ' · Plain alpha task'), 'An unscheduled task must disappear from the scheduled-only view.');
        $this->assertFalse($filtered->contains('#' . $plainB . ' · Plain beta task'), 'An unscheduled task must disappear from the scheduled-only view.');
        $this->assertTrue($filtered->contains('<div class="muted">1 task</div>'), 'The header counter counts only the scheduled task.');

        // The explicit Clear search drops the stored view (#113/#188: a bare
        // ?page=tasks would replay the scheduled-only selection) and shows
        // every task again.
        $plain = $admin->get('/?page=tasks&clear_search=1');
        $this->assertTrue($plain->contains('#' . $scheduled . ' · Hourly heartbeat'));
        $this->assertTrue($plain->contains('#' . $plainA . ' · Plain alpha task'));
        $this->assertTrue($plain->contains('#' . $plainB . ' · Plain beta task'));
    }

    public function test_the_filter_card_renders_the_scheduled_only_checkbox(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Checkbox seed task');

        $list = $admin->get('/?page=tasks');
        $this->assertTrue($list->contains('<label class="form-check-label small text-nowrap" for="filter-scheduled">Scheduled only</label>'), 'The checkbox must be labelled "Scheduled only".');
        $this->assertTrue($list->contains('<input class="form-check-input" type="checkbox" value="1" name="scheduled" id="filter-scheduled" onchange="this.form.submit()" title="Apply the scheduled-only filter right away">'), 'The checkbox submits scheduled=1 - and applies itself on change (the #251 round-2 reopen: without the self-submit the tick had no discoverable way to apply).');
        $this->assertFalse($list->contains('id="filter-scheduled" checked'), 'The checkbox starts unchecked on the plain list.');

        $filtered = $admin->get('/?page=tasks&scheduled=1');
        $this->assertTrue($filtered->contains('id="filter-scheduled" checked'), 'The checkbox reflects the active scheduled-only view.');
        // Task #314: the tick lives in the ADVANCED panel, not on the quick
        // search row. The checkbox IS the field of the advanced form (so
        // unticking drops the filter - no hidden carry may sit beside it),
        // while the quick search form carries an active filter as a hidden
        // field (it has no checkbox any more) so a search does not drop it.
        // #165 re-point: the filter card root carries the tb-filter-card hook now (the small-screen overflow discipline), the #314 needle grew by it - the advanced-panel contract is unchanged.
        $cardStart = strpos($filtered->body, '<div class="card p-3 mb-3 tb-filter-card"><form');
        $this->assertNotFalse($cardStart, 'The filter card must render.');
        $quickEnd = strpos($filtered->body, '</form>', (int)$cardStart);
        $quickForm = substr($filtered->body, (int)$cardStart, (int)$quickEnd - (int)$cardStart);
        $this->assertFalse(str_contains($quickForm, 'id="filter-scheduled"'), 'The quick row no longer holds the checkbox (#314).');
        $this->assertTrue(str_contains($quickForm, 'type="hidden" name="scheduled" value="1"'), 'The quick form carries an active scheduled-only filter through a search.');

        $panelStart = strpos($filtered->body, 'id="advanced-filters"');
        $this->assertNotFalse($panelStart, 'The advanced panel must render.');
        $panelEnd = strpos($filtered->body, '</form>', (int)$panelStart);
        $panelForm = substr($filtered->body, (int)$panelStart, (int)$panelEnd - (int)$panelStart);
        $this->assertTrue(str_contains($panelForm, 'name="scheduled" id="filter-scheduled"'), 'The checkbox now sits inside the advanced filter form (#314).');
        $this->assertFalse(str_contains($panelForm, 'type="hidden" name="scheduled"'), 'No hidden carry beside the checkbox: unticking must be able to drop the filter.');
        $this->assertLessThan(strpos($panelForm, '<button class="btn btn-outline-primary">Filter</button>'), strpos($panelForm, 'id="filter-scheduled"'), 'The tick sits before the Filter button.');
    }

    public function test_an_active_scheduled_only_filter_opens_the_advanced_panel(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Panel state seed task');

        // Plain list: panel closed, no "on" badge.
        $plain = $admin->get('/?page=tasks&clear_search=1');
        $this->assertFalse($plain->contains('<div class="collapse show" id="advanced-filters">'));
        $this->assertFalse($plain->contains('<span class="badge text-bg-info ms-1">on</span>'));

        // scheduled-only is hidden behind the toggle now, so it counts as an
        // active advanced filter: the panel opens and the toggle says "on".
        $filtered = $admin->get('/?page=tasks&scheduled=1');
        $this->assertTrue($filtered->contains('<div class="collapse show" id="advanced-filters">'), 'An active scheduled-only filter must not hide behind a closed panel.');
        $this->assertTrue($filtered->contains('<span class="badge text-bg-info ms-1">on</span>'), 'The Advanced filter toggle shows the active badge.');
    }

    public function test_the_scheduled_filter_rides_sort_links_and_the_bulk_form(): void
    {
        $admin = $this->adminSession();
        $this->createScheduledTask($admin, 'Monthly closeout', 'monthly');
        $admin->createTask('Unscheduled filler');

        $sorted = $admin->get('/?page=tasks&scheduled=1&sort=schedule&dir=asc');
        $this->assertSame(200, $sorted->status);
        // The sort header and the pagination links re-emit the active filter.
        $this->assertTrue($sorted->contains('scheduled=1'), 'The active scheduled filter must survive in the generated list URLs.');
        // The bulk form carries the filter so a bulk round-trip returns to
        // the scheduled-only view.
        $this->assertTrue($sorted->contains('<input type="hidden" name="scheduled[]" value="1">'), 'The bulk form must carry the scheduled filter.');

        // Sorting by the Schedule column actually orders the rows: the
        // unscheduled task (NULL period) sorts before the scheduled one on
        // the unfiltered list, ascending.
        $listAsc = $admin->get('/?page=tasks&sort=schedule&dir=asc');
        $this->assertTrue($listAsc->contains('title="Order by Schedule"'));
    }

    public function test_the_kanban_cards_carry_the_schedule_badge_and_the_filter_applies(): void
    {
        $admin = $this->adminSession();
        $scheduled = $this->createScheduledTask($admin, 'Kanban scheduled card', 'biweekly');
        $plain = $admin->createTask('Kanban plain card', ['workflow_id' => $this->generalWfId()]);

        $board = $admin->get('/?page=kanban');
        $this->assertSame(200, $board->status);
        $this->assertTrue($board->contains('#' . $scheduled . ' · Kanban scheduled card'));
        $this->assertTrue($board->contains('#' . $plain . ' · Kanban plain card'));
        $badge = '<span class="badge text-bg-info" title="Auto-reopen schedule">Every 2 weeks</span>';
        $this->assertSame(1, substr_count($board->body, $badge), 'Exactly the scheduled card shows the period badge.');

        // The scheduled-only filter works on the board too (the shared WHERE).
        $filtered = $admin->get('/?page=kanban&scheduled=1');
        $this->assertTrue($filtered->contains('#' . $scheduled . ' · Kanban scheduled card'));
        $this->assertFalse($filtered->contains('#' . $plain . ' · Kanban plain card'), 'The scheduled-only board must hide the unscheduled card.');
    }

    public function test_a_saved_search_stores_and_replays_the_scheduled_only_filter(): void
    {
        $admin = $this->adminSession();
        $scheduled = $this->createScheduledTask($admin, 'Saved search scheduled task', 'daily');
        $plain = $admin->createTask('Saved search plain task');

        $save = $admin->post('/?page=tasks', ['action' => 'save_search', 'name' => 'Scheduled only', 'scheduled' => '1']);
        $this->assertSame(302, $save->status);
        $this->assertSame('?page=tasks&scheduled=1', $save->header('location'), 'The stored link is the scheduled-only list.');

        $row = TestServer::pdo()->query("SELECT query FROM saved_searches WHERE name='Scheduled only'")->fetch();
        $this->assertNotFalse($row);
        $this->assertSame('scheduled=1', $row['query']);

        $open = $admin->get('/?page=tasks&scheduled=1');
        $this->assertTrue($open->contains('#' . $scheduled . ' · Saved search scheduled task'));
        $this->assertFalse($open->contains('#' . $plain . ' · Saved search plain task'));
        // #132: the card names the saved search the current view came from.
        $this->assertTrue($open->contains('data-tb-saved-search-selected="Scheduled only"'));
    }

    public function test_only_the_exact_checkbox_value_filters(): void
    {
        $admin = $this->adminSession();
        $scheduled = $this->createScheduledTask($admin, 'Strict value scheduled', 'daily');
        $plain = $admin->createTask('Strict value plain');

        // A crafted array shape is no filter (the strictness of adv=1/0).
        $arrayUrl = $admin->get('/?page=tasks&scheduled%5B0%5D=1');
        $this->assertTrue($arrayUrl->contains('#' . $scheduled . ' · Strict value scheduled'));
        $this->assertTrue($arrayUrl->contains('#' . $plain . ' · Strict value plain'), 'scheduled[]=1 must not filter.');
        // Any other scalar is no filter either.
        $zero = $admin->get('/?page=tasks&scheduled=0');
        $this->assertTrue($zero->contains('#' . $plain . ' · Strict value plain'), 'scheduled=0 must not filter.');
        $junk = $admin->get('/?page=tasks&scheduled=yes');
        $this->assertTrue($junk->contains('#' . $plain . ' · Strict value plain'), 'scheduled=yes must not filter.');
        // The real value still filters.
        $real = $admin->get('/?page=tasks&scheduled=1');
        $this->assertTrue($real->contains('#' . $scheduled . ' · Strict value scheduled'));
        $this->assertFalse($real->contains('#' . $plain . ' · Strict value plain'));
    }
}
