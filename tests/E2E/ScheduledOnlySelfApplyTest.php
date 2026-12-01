<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #251 round 2 (Admin's reopen): "The scheduled only filter tick does
 * nothing over the Task list." and "Update: ... also over the Kanban page."
 *
 * Reproduced live on the tip before the fix with real gestures: the quick
 * filter form has NO submit button (its only button is the Advanced toggle,
 * type=button), so a ticked checkbox never submits by itself; Enter with the
 * focus on the checkbox does nothing (a checkbox does not trigger implicit
 * submission), and the Advanced -> Filter path DROPS the unsubmitted tick
 * (the advanced form carries the scheduled hidden only when the filter is
 * already in the URL). The one working path - Enter INSIDE the search box -
 * is undiscoverable, which is exactly the report. The filter mechanics are
 * fine (the URL contract filters, Mad's pins hold); the affordance is the
 * bug.
 *
 * THE FIX: the checkbox applies itself on change - onchange="this.form.submit()",
 * the same self-submitting idiom the navbar theme select already uses. One
 * attribute on the shared card fixes all three surfaces (task list, kanban,
 * waterflow) at once; without JS the old paths still work, and since the tick
 * is submitted immediately the advanced form's hidden scheduled=1 carrier now
 * always sees the submitted state.
 *
 * The suite has no JS runner, so the pin here is the attribute line itself on
 * both pages (the implementation-text pin idiom); the real-gesture behaviour
 * (tick -> the board filters immediately, untick -> it returns) is verified in
 * a real browser and the screenshots ride the task report.
 */
final class ScheduledOnlySelfApplyTest extends E2eTestCase
{
    /** The self-apply attribute the quick-form checkbox must carry. */
    private const SELF_APPLY = 'onchange="this.form.submit()"';

    private function scheduledCardCheckbox(string $body): ?string
    {
        // The quick form's checkbox markup, extracted so the pin reads the
        // real render: <input class="form-check-input" type="checkbox" ...
        // name="scheduled" id="filter-scheduled" ...>
        if (preg_match('/<input class="form-check-input" type="checkbox" value="1" name="scheduled" id="filter-scheduled"[^>]*>/', $body, $m)) {
            return $m[0];
        }
        return null;
    }

    public function test_the_scheduled_only_checkbox_applies_itself_on_change(): void
    {
        $admin = $this->adminSession();
        $scheduled = $admin->createTask('Self apply scheduled task');
        $admin->post('/?page=edit&id=' . $scheduled, [
            'action' => 'save_task', 'id' => (string)$scheduled, 'title' => 'Self apply scheduled task',
            'description' => 'Created by the test suite', 'status_id' => '1',
            'parent_id' => '', 'schedule_period' => 'daily', 'schedule_status_id' => '',
            'schedule_assignees' => [], 'assignees' => [],
        ]);
        $admin->createTask('Self apply plain task');

        foreach (['tasks', 'kanban', 'waterflow'] as $page) {
            $view = $admin->get('/?page=' . $page);
            $this->assertSame(200, $view->status);
            $checkbox = $this->scheduledCardCheckbox($view->body);
            $this->assertNotNull($checkbox, 'The ' . $page . ' page renders the Scheduled only checkbox.');
            $this->assertStringContainsString(self::SELF_APPLY, $checkbox, 'The ' . $page . ' checkbox must submit its form on change - without it the tick has no discoverable way to apply itself (the #251 round-2 report).');
        }

        // The submitted-state contract stays intact: an active filter renders
        // the checkbox checked (and the self-apply attribute still on it).
        $filtered = $admin->get('/?page=tasks&scheduled=1');
        $checkbox = $this->scheduledCardCheckbox($filtered->body);
        $this->assertNotNull($checkbox);
        $this->assertStringContainsString(' checked', $checkbox, 'The active filter state still shows on the checkbox.');
        $this->assertStringContainsString(self::SELF_APPLY, $checkbox);
        $this->assertTrue($filtered->contains('Self apply scheduled task'), 'The scheduled-only URL still filters.');
    }
}
