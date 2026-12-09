<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #134: every multiselect shows a live selected count at its top -
 * "N selected" - computed by ONE shared engine (tb_multiselect_count_assets,
 * the served <script data-tb-multi-count-engine>) over three shapes: native
 * <select multiple>, the task form's checkbox roster and the #297 assignee
 * popup's hint line. The counts are computed client-side from what is
 * actually rendered, so the served-source pins here assert the engine and
 * every shape co-exist per page (the real toggling walk ran in a live
 * browser and is attached to the ticket as UAT evidence); pages without any
 * multiselect stay byte-silent.
 */
final class MultiselectCountTest extends \TaskBoard\Tests\E2E\E2eTestCase
{
    /** The engine marker must appear exactly once on a page, whatever the surface count. */
    private function engineCount(string $body): int
    {
        return substr_count($body, 'data-tb-multi-count-engine');
    }

    // ---- the task form: the checkbox roster + the scheduler reopen assignees select ----

    public function test_the_task_form_ships_one_engine_for_its_roster_and_scheduler_shapes(): void
    {
        $s = $this->adminSession();
        $tid = $s->createTask('UAT134 multiselect counts');
        $body = $s->get('/?page=edit&id=' . $tid)->body;
        $this->assertSame(1, $this->engineCount($body), 'the engine ships exactly once even with two multiselect surfaces on the page');
        $this->assertStringContainsString('name="assignees[]"', $body, 'the checkbox roster (task assignees) is on the page');
        $this->assertStringContainsString('name="schedule_assignees[]"', $body, 'the scheduler reopen assignees select multiple is on the page');
        // the engine's roster rule targets same-named checkbox groups outside tables
        $this->assertStringContainsString("input[type=\"checkbox\"]", $body, 'the served engine carries the checkbox scan');
    }

    public function test_the_task_create_form_ships_the_engine_too(): void
    {
        $s = $this->adminSession();
        $body = $s->get('/?page=new')->body;
        $this->assertSame(1, $this->engineCount($body), 'create and edit forms both carry the engine');
        $this->assertStringContainsString('name="assignees[]"', $body, 'the roster box is on the create form');
    }

    // ---- the project form: native select multiple ----

    public function test_the_project_form_ships_the_engine_over_its_assignees_select(): void
    {
        $s = $this->adminSession();
        $body = $s->get('/?page=project_new')->body;
        $this->assertSame(1, $this->engineCount($body), 'the project form carries the engine');
        $this->assertStringContainsString('name="assignees[]" multiple', $body, 'the project assignees select multiple is on the page');
    }

    // ---- the filter surfaces ----

    public function test_the_activity_users_filter_ships_the_engine(): void
    {
        $s = $this->adminSession();
        $body = $s->get('/?page=activity')->body;
        $this->assertSame(1, $this->engineCount($body), 'the activity page carries the engine');
        $this->assertStringContainsString('name="users[]" multiple', $body, 'the activity users filter select multiple is on the page');
    }

    public function test_the_admin_user_role_filter_ships_the_engine(): void
    {
        $s = $this->adminSession();
        $body = $s->get('/?page=users')->body;
        $this->assertSame(1, $this->engineCount($body), 'the users page carries the engine');
        $this->assertStringContainsString('name="role[]" multiple', $body, 'the user role filter select multiple is on the page');
    }

    public function test_the_templates_type_filter_ships_the_engine(): void
    {
        $s = $this->adminSession();
        $body = $s->get('/?page=templates')->body;
        $this->assertSame(1, $this->engineCount($body), 'the templates page carries the engine');
        $this->assertStringContainsString('name="type[]" multiple', $body, 'the template types filter select multiple is on the page');
    }

    public function test_the_status_worker_pool_ships_the_engine(): void
    {
        $s = $this->adminSession();
        $st = (int)TestServer::pdo()->query('SELECT id FROM statuses ORDER BY id LIMIT 1')->fetchColumn();
        $body = $s->get('/?page=status_edit&id=' . $st)->body;
        $this->assertSame(1, $this->engineCount($body), 'the status edit page carries the engine');
        $this->assertStringContainsString('name="workers[]"', $body, 'the worker pool select multiple is on the page');
    }

    // ---- silence where there is nothing to count ----

    public function test_pages_without_multiselects_ship_no_engine(): void
    {
        $s = $this->adminSession();
        foreach (['/?page=messages', '/?page=workflows'] as $path) {
            $body = $s->get($path)->body;
            $this->assertSame(0, $this->engineCount($body), $path . ' renders no multiselect and ships no engine');
        }
    }

    // ---- the #297 popup: the picked count rides the hint line ----

    public function test_the_assignee_popup_hint_leads_with_the_picked_count(): void
    {
        $s = $this->adminSession();
        $tid = $s->createTask('UAT134 popup picked count');
        $body = $s->get('/?page=task&id=' . $tid)->body;
        $this->assertStringContainsString('data-tb-pick-engine', $body, 'the #297 picker engine serves the task view');
        $this->assertStringContainsString("pickedCount+' picked'", $body, 'the hint line leads with the live picked count (picked rows scrolled out of view still count)');
        $this->assertSame(0, $this->engineCount($body), 'the task view has no native multiselect and ships no count engine - the popup count is the picker\'s own');
    }
}
