<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\HttpResponse;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #270: the task list, the kanban board and the waterflow chart gain a
 * department and a workflow filter in the shared advanced filter card.
 * A task's department is the department its workflow is filed under (#244);
 * a task without a workflow has no department and drops out while a
 * department filter is active - the same strict reading every other id
 * multi-select uses.
 *
 * Round 2 (the re-open's proposal) reshapes the contract: the department
 * filter stays a multi-select, but the workflow filter is a SINGLE select
 * whose options are dynamically scoped by the picked departments (none
 * picked = every workflow; departments picked = only their own; a
 * department-less workflow drops out while the scoping is active) and an
 * orphaned selection clears - live on a department change (the card's
 * script) and at render time (a scoped-out stored workflow renders
 * unselected). The single select carries the scalar ?workflow= key - THE
 * SAME key the kanban board picker has always owned, which resolves the
 * URL-parameter collusion the re-open names: one key, one meaning on every
 * page, so the card now renders the workflow control on kanban too (it
 * switches the board there, exactly like the picker buttons above it).
 * The WHERE layer reads both the scalar and the legacy workflow[] shapes
 * through filter_values(), so pre-round-2 links and stored searches keep
 * filtering, and a stored query canonicalizes to the scalar shape
 * (TASK_BOARD_SEARCH_SCALAR_KEYS).
 *
 * The suite covers: the list narrowing per key (scalar shape and the legacy
 * array multi-select shape), the AND-combination across dropdowns, the
 * crafted-id discipline (unknown values filter nothing, garbage values
 * filter nothing in), the kanban board narrowing by department with the
 * picker kept and the card's workflow select unified on the picker's key,
 * the waterflow chart narrowing with both dropdowns rendered, the
 * render-side scoping + orphan rules (the proposal's points 1-5), the
 * client-side repopulation script shape, the quick-form and bulk-form
 * hidden carries and the sort links keeping the new keys, the saved-search
 * save/store/reopen round trip with the canonical scalar workflow (#132),
 * and the stored-view replay + explicit clear (#188) for the new keys.
 */
final class DepartmentWorkflowFiltersTest extends E2eTestCase
{
    /** The lowest seeded status id (TODO on a fresh install). */
    private function firstStatusId(): int
    {
        return (int)TestServer::pdo()->query('SELECT id FROM statuses ORDER BY id LIMIT 1')->fetchColumn();
    }

    /** Creates a department through the real form and returns its id. */
    private function createDepartment(AppSession $session, string $name): int
    {
        $response = $session->post('/?page=department_new', [
            'action' => 'save_department', 'id' => '0', 'name' => $name, 'description' => 'Filter fixture department.',
        ]);
        $this->assertSame(302, $response->status, 'The department saves. Body: ' . substr($response->body, 0, 400));
        $row = TestServer::pdo()->prepare('SELECT id FROM departments WHERE name=?');
        $row->execute([$name]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The department fixture row exists.');
        return (int)$id;
    }

    /** Creates a workflow (optionally filed under a department) and returns its id. */
    private function createWorkflow(AppSession $session, string $name, int $departmentId = 0): int
    {
        $response = $session->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'id' => '0', 'name' => $name,
            'description' => 'Filter fixture workflow.', 'department_id' => (string)$departmentId,
        ]);
        $this->assertSame(302, $response->status, 'The workflow saves. Body: ' . substr($response->body, 0, 400));
        $row = TestServer::pdo()->prepare('SELECT id FROM workflows WHERE name=?');
        $row->execute([$name]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The workflow fixture row exists.');
        return (int)$id;
    }

    /** Adds a status to a workflow through the real form action - a fresh workflow has no statuses, and a workflow-scoped task may only hold a status its workflow contains (#187). */
    private function addWorkflowStatus(AppSession $session, int $workflowId, int $statusId = null): int
    {
        // Release-round re-cut (#268 composition): the old attach of the global
        // default status is now refused by the one-status-per-workflow rule (#268),
        // so the fixture uses the model's own path - the workflow page's
        // create_workflow_status action makes the workflow its OWN fresh status
        // and the scoped tasks hold it. The $statusId argument is kept for call-site
        // compatibility and ignored.
        $name = 'Filter status ' . $workflowId;
        $response = $session->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'create_workflow_status', 'id' => (string)$workflowId, 'name' => $name,
            'color' => '#6c757d', 'is_done' => '',
        ]);
        $this->assertSame(302, $response->status, 'The fresh status is created and joins the workflow. Body: ' . substr($response->body, 0, 400));
        $row = TestServer::pdo()->prepare('SELECT s.id FROM statuses s JOIN workflow_statuses ws ON ws.status_id=s.id WHERE s.name=? AND ws.workflow_id=?');
        $row->execute([$name, $workflowId]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The created status belongs to the workflow.');
        return (int)$id;
    }

    /** Strips the workflow from a task row - the legacy classic shape. #52 retired the workflow-less create (the form always names a workflow), so the fixture builds it in the DB. */
    private function makeLegacyClassic(int $taskId): void
    {
        TestServer::pdo()->exec('UPDATE tasks SET workflow_id=NULL WHERE id=' . (int)$taskId);
    }

    /** Creates a task scoped to a workflow (0 = classic board) and returns its id. */
    private function createScopedTask(AppSession $session, string $title, int $workflowId, int $statusId = null): int
    {
        $session->get('/?page=new');
        $response = $session->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => $title,
            'description' => 'Filter fixture.', 'status_id' => (string)($statusId ?? $this->firstStatusId()),
            'workflow_id' => (string)$workflowId, 'complexity' => '1', 'priority' => '1',
            'parent_id' => '', 'assignees' => [],
        ]);
        $this->assertSame(302, $response->status, 'The fixture task saves. Body: ' . substr($response->body, 0, 500));
        if (!preg_match('/page=task&id=(\d+)/', (string)$response->header('location'), $m)) {
            $this->fail('Task creation did not redirect to the task page.');
        }
        return (int)$m[1];
    }

    /** The list page anchor text of one fixture task (#id · title), the markup the Task column renders. */
    private static function taskAnchor(int $id, string $title): string
    {
        return '#' . $id . ' · ' . $title;
    }

    /** The bulk action form, sliced out of the page so the carries are pinned inside THAT form. */
    private function bulkFormSlice(HttpResponse $page): string
    {
        $start = strpos($page->body, 'id="bulk-form"');
        $this->assertNotFalse($start, 'The task list renders the bulk form.');
        $end = strpos($page->body, '</form>', $start);
        $this->assertNotFalse($end, 'The bulk form closes.');
        return substr($page->body, $start, $end - $start);
    }

    public function test_the_list_narrows_by_department_and_workflow_multiselect(): void
    {
        $admin = $this->adminSession();
        $ops = $this->createDepartment($admin, 'Filter Ops');
        $dev = $this->createDepartment($admin, 'Filter Dev');
        // #51: workflows always belong to a department, so the third fixture
        // rides its own department - its task is the one outside the two
        // picked departments.
        $free = $this->createDepartment($admin, 'Filter Free');
        $opsFlow = $this->createWorkflow($admin, 'Ops flow', $ops);
        $devFlow = $this->createWorkflow($admin, 'Dev flow', $dev);
        $freeFlow = $this->createWorkflow($admin, 'Free flow', $free);
        foreach ([$opsFlow, $devFlow, $freeFlow] as $wf) {
            $wfStatus[$wf] = $this->addWorkflowStatus($admin, $wf);
        }
        $opsTask = $this->createScopedTask($admin, 'Filter fixture: ops task', $opsFlow, $wfStatus[$opsFlow]);
        $devTask = $this->createScopedTask($admin, 'Filter fixture: dev task', $devFlow, $wfStatus[$devFlow]);
        $freeTask = $this->createScopedTask($admin, 'Filter fixture: free task', $freeFlow, $wfStatus[$freeFlow]);
        $classicTask = $this->createScopedTask($admin, 'Filter fixture: classic task', $opsFlow, $opsStatus ?? $wfStatus[$opsFlow]);
        $this->makeLegacyClassic($classicTask);

        // One department narrows to its own workflow's tasks; the classic
        // (workflow-less) task has no department and drops out.
        $page = $admin->get('/?page=tasks&department=' . $ops);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains(self::taskAnchor($opsTask, 'Filter fixture: ops task')), 'The department filter keeps its own workflow\'s tasks.');
        $this->assertFalse($page->contains(self::taskAnchor($devTask, 'Filter fixture: dev task')), 'The other department\'s task is filtered off.');
        $this->assertFalse($page->contains(self::taskAnchor($classicTask, 'Filter fixture: classic task')), 'A workflow-less task has no department and drops out.');

        // The array multi-select shape and the legacy scalar shape filter
        // alike; values inside one dropdown match any of them (OR).
        $both = $admin->get('/?page=tasks&department[]=' . $ops . '&department[]=' . $dev);
        $this->assertTrue($both->contains(self::taskAnchor($opsTask, 'Filter fixture: ops task')), 'The multi-select keeps the first department\'s task.');
        $this->assertTrue($both->contains(self::taskAnchor($devTask, 'Filter fixture: dev task')), 'The multi-select keeps the second department\'s task.');
        $this->assertFalse($both->contains(self::taskAnchor($freeTask, 'Filter fixture: free task')), 'The third department\'s task is outside both picked departments.');
        $scalar = $admin->get('/?page=tasks&department=' . $dev);
        $this->assertTrue($scalar->contains(self::taskAnchor($devTask, 'Filter fixture: dev task')), 'A scalar legacy URL filters like a one-element array.');
        $this->assertFalse($scalar->contains(self::taskAnchor($opsTask, 'Filter fixture: ops task')));

        // The workflow key narrows by the task's own workflow, on both shapes.
        $wf = $admin->get('/?page=tasks&workflow=' . $freeFlow);
        $this->assertTrue($wf->contains(self::taskAnchor($freeTask, 'Filter fixture: free task')), 'The workflow filter keeps the scoped task.');
        $this->assertFalse($wf->contains(self::taskAnchor($opsTask, 'Filter fixture: ops task')));
        $wfBoth = $admin->get('/?page=tasks&workflow[]=' . $opsFlow . '&workflow[]=' . $freeFlow);
        $this->assertTrue($wfBoth->contains(self::taskAnchor($opsTask, 'Filter fixture: ops task')), 'Two workflows combine OR (first).');
        $this->assertTrue($wfBoth->contains(self::taskAnchor($freeTask, 'Filter fixture: free task')), 'Two workflows combine OR (second).');
        $this->assertFalse($wfBoth->contains(self::taskAnchor($devTask, 'Filter fixture: dev task')));

        // Different dropdowns combine AND: ops department + dev workflow is
        // empty; a consistent pair still matches.
        $cross = $admin->get('/?page=tasks&department=' . $ops . '&workflow=' . $devFlow);
        $this->assertTrue($cross->contains('No tasks found.'), 'The AND combination of disjoint picks renders the empty state.');
        $this->assertFalse($cross->contains('Filter fixture:'), 'No fixture task survives the disjoint pair.');
        $match = $admin->get('/?page=tasks&department=' . $ops . '&workflow=' . $opsFlow);
        $this->assertTrue($match->contains(self::taskAnchor($opsTask, 'Filter fixture: ops task')), 'A consistent department+workflow pair still matches.');

        // Crafted ids filter everything out (no fatal, no rows); non-numeric
        // junk is ignored - the strict id split renders the plain list.
        $junk = $admin->get('/?page=tasks&department=99999');
        $this->assertTrue($junk->contains('No tasks found.'), 'An unknown department id filters everything out, not in.');
        $garbage = $admin->get('/?page=tasks&department=DROP&workflow=x');
        $this->assertSame(200, $garbage->status);
        $this->assertTrue($garbage->contains(self::taskAnchor($opsTask, 'Filter fixture: ops task')), 'Non-numeric values filter nothing - the plain list renders (1/4).');
        $this->assertTrue($garbage->contains(self::taskAnchor($devTask, 'Filter fixture: dev task')), 'Non-numeric values filter nothing - the plain list renders (2/4).');
        $this->assertTrue($garbage->contains(self::taskAnchor($freeTask, 'Filter fixture: free task')), 'Non-numeric values filter nothing - the plain list renders (3/4).');
        $this->assertTrue($garbage->contains(self::taskAnchor($classicTask, 'Filter fixture: classic task')), 'Non-numeric values filter nothing - the plain list renders (4/4).');
    }

    public function test_the_kanban_board_narrows_by_department_and_keeps_its_picker(): void
    {
        $admin = $this->adminSession();
        $ops = $this->createDepartment($admin, 'Filter Ops');
        $dev = $this->createDepartment($admin, 'Filter Dev');
        $opsFlow = $this->createWorkflow($admin, 'Ops flow', $ops);
        $devFlow = $this->createWorkflow($admin, 'Dev flow', $dev);
        foreach ([$opsFlow, $devFlow] as $wf) {
            $wfStatus[$wf] = $this->addWorkflowStatus($admin, $wf);
        }
        $opsTask = $this->createScopedTask($admin, 'Filter fixture: ops task', $opsFlow, $wfStatus[$opsFlow]);
        $devTask = $this->createScopedTask($admin, 'Filter fixture: dev task', $devFlow, $wfStatus[$devFlow]);

        // The department filter narrows the board to the ops tasks (#50:
        // with one department picked, the bare URL opens that department's
        // single workflow board - the classic merged board is retired).
        $board = $admin->get('/?page=kanban&department=' . $ops);
        $this->assertSame(200, $board->status);
        $this->assertTrue($board->contains('Kanban board · Ops flow'), 'A single department renders its single workflow as a plain board.');
        $this->assertTrue($board->contains(self::taskAnchor($opsTask, 'Filter fixture: ops task')), 'The board shows the ops task.');
        $this->assertFalse($board->contains(self::taskAnchor($devTask, 'Filter fixture: dev task')), 'The dev task is filtered off the board.');
        $this->assertTrue($board->contains('name="department[]"'), 'The card renders the department dropdown on kanban.');
        // The board links keep the active department filter (#270): every
        // board link rides it like every other shared filter, so switching
        // boards never drops the narrowing; on the single board the pick
        // itself rides too (#187, #50).
        $this->assertTrue(
            $board->contains('href="?page=kanban&amp;department=' . $ops . '&amp;workflow=' . $opsFlow . '"'),
            'The board-switching link carries the department filter and the board pick.'
        );

        // The workflow key stays the BOARD PICKER on kanban: it switches the
        // board and is never read as a task filter - the dev board still
        // renders with the dev task when the URL carries the dev workflow.
        // #270 round 2: the card RENDERS the workflow control on kanban now
        // - a single select driving the SAME key the picker owns (one key,
        // one meaning: the collusion the re-open names is gone), the picked
        // board marks the select, and the picker row above the card stays.
        $picker = $admin->get('/?page=kanban&workflow=' . $devFlow);
        $this->assertSame(200, $picker->status);
        $this->assertTrue($picker->contains(self::taskAnchor($devTask, 'Filter fixture: dev task')), 'The board picker still switches the board.');
        $this->assertFalse($picker->contains(self::taskAnchor($opsTask, 'Filter fixture: ops task')), 'The picker narrows the board to its own workflow\'s tasks only.');
        // #50 re-cut: the card's workflow control is the board picker as a
        // MULTI on kanban - several picks submit workflow[] and render the
        // grouped board; one pick still renders its plain board and marks
        // the select. The task list keeps the #270 single select.
        $this->assertTrue($picker->contains('name="workflow[]" multiple'), 'The card renders the workflow multi select on kanban - the board picker\'s own key (#50).');
        $this->assertTrue($picker->contains('value="' . $devFlow . '" selected'), 'The picked board marks the card\'s workflow select.');
        $this->assertTrue($picker->contains('name="department[]"'), 'The department dropdown still renders on a workflow board.');
        $this->assertFalse($picker->contains('All statuses (classic board)'), 'The retired classic board entry never renders (#50).');
        $this->assertTrue($picker->contains('data-tb-workflow-options='), 'The full tagged option list still rides the select for the live repopulation.');
        // The card's select offers the department-scoped subset: with no
        // department picked every workflow offers, the picked board included.
        $this->assertTrue($picker->contains('#' . $opsFlow . ' · '), 'The card\'s select offers the other workflow while no department is picked.');
    }

    public function test_the_waterflow_chart_narrows_and_renders_both_dropdowns(): void
    {
        $admin = $this->adminSession();
        $ops = $this->createDepartment($admin, 'Filter Ops');
        $opsFlow = $this->createWorkflow($admin, 'Ops flow', $ops);
        $opsStatus = $this->addWorkflowStatus($admin, $opsFlow);
        $opsTask = $this->createScopedTask($admin, 'Filter fixture: ops task', $opsFlow, $opsStatus);
        $classicTask = $this->createScopedTask($admin, 'Filter fixture: classic task', $opsFlow, $opsStatus ?? $wfStatus[$opsFlow]);
        $this->makeLegacyClassic($classicTask);

        // The chart renders both dropdowns (the workflow key is a task filter
        // here) and the department filter narrows it. #270 round 2: the
        // workflow dropdown is the single select now.
        $page = $admin->get('/?page=waterflow&department=' . $ops);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('name="department[]"'), 'The waterflow card renders the department dropdown.');
        $this->assertTrue($page->contains('name="workflow" data-tb-workflow-options='), 'The waterflow card renders the workflow single select.');
        $this->assertFalse($page->contains('name="workflow[]"'), 'The workflow multi-select shape is gone from the waterflow card.');
        $this->assertTrue($page->contains(self::taskAnchor($opsTask, 'Filter fixture: ops task')), 'The chart shows the ops task.');
        $this->assertFalse($page->contains(self::taskAnchor($classicTask, 'Filter fixture: classic task')), 'The workflow-less task has no department and drops off the chart.');

        // The workflow key filters the chart as a task filter here.
        $byWorkflow = $admin->get('/?page=waterflow&workflow=' . $opsFlow);
        $this->assertTrue($byWorkflow->contains(self::taskAnchor($opsTask, 'Filter fixture: ops task')), 'The workflow filter narrows the chart.');
        $this->assertFalse($byWorkflow->contains(self::taskAnchor($classicTask, 'Filter fixture: classic task')), 'The classic task is not scoped to the workflow.');
    }

    public function test_the_carries_saved_searches_and_stored_view_ridethe_new_keys(): void
    {
        $admin = $this->adminSession();
        $ops = $this->createDepartment($admin, 'Filter Ops');
        $opsFlow = $this->createWorkflow($admin, 'Ops flow', $ops);
        $opsStatus = $this->addWorkflowStatus($admin, $opsFlow);
        $opsTask = $this->createScopedTask($admin, 'Filter fixture: ops task', $opsFlow, $opsStatus);
        $classicTask = $this->createScopedTask($admin, 'Filter fixture: classic task', $opsFlow, $opsStatus ?? $wfStatus[$opsFlow]);
        $this->makeLegacyClassic($classicTask);

        // The always-visible quick search form carries the active department
        // filter as hidden inputs (the #251 lesson: a filter survives the
        // quick form only as a carried input, never as a hidden duplicate of
        // its own control).
        $filtered = $admin->get('/?page=tasks&department=' . $ops);
        $this->assertTrue(
            $filtered->contains('<input type="hidden" name="department[]" value="' . $ops . '">'),
            'The quick form carries the department filter.'
        );

        // The bulk action form carries the new filters too, so a bulk action
        // applied to a filtered selection lands back on the same view.
        $bulk = $this->bulkFormSlice($filtered);
        $this->assertStringContainsString('name="department[]" value="' . $ops . '"', $bulk, 'The bulk form carries the department filter.');

        // The sort header links keep the new keys, so sorting a filtered list
        // never drops the filter (the shared tb_crud_url_builder).
        $this->assertStringContainsString('department=' . $ops . '&amp;sort=', $filtered->body, 'The sort links carry the department filter.');

        // A saved search with a department filter stores the key and reopens
        // the same narrowed view (#132).
        $csrf = $admin->csrf();
        $saved = $admin->postWithCsrf('/?page=tasks', [
            'action' => 'save_search', 'save_page' => 'tasks', 'name' => 'Ops only',
            'department' => (string)$ops,
        ], $csrf);
        $this->assertSame(302, $saved->status, 'The search save redirects back to the list. Body: ' . substr($saved->body, 0, 400));
        $this->assertSame('?page=tasks&department=' . $ops, (string)$saved->header('location'), 'The save redirects to the stored query.');
        $listed = $admin->get('/?page=tasks&department=' . $ops);
        $this->assertTrue($listed->contains('Ops only'), 'The saved search lists in the dropdown.');
        $row = TestServer::pdo()->query("SELECT query FROM saved_searches WHERE name='Ops only'")->fetchColumn();
        $this->assertNotFalse($row, 'The stored row exists.');
        parse_str((string)$row, $stored);
        $this->assertSame((string)$ops, (string)($stored['department'] ?? ''), 'The stored query carries the department key.');
        $reopened = $admin->get('/?page=tasks&' . (string)$row);
        $this->assertTrue($reopened->contains(self::taskAnchor($opsTask, 'Filter fixture: ops task')), 'The saved search reopens the narrowed view.');
        $this->assertFalse($reopened->contains(self::taskAnchor($classicTask, 'Filter fixture: classic task')), 'The saved search still excludes the unscoped task.');

        // The stored view replays on a bare request (#188) and the explicit
        // clear drops it - the new keys ride the same memory.
        $admin->get('/?page=tasks&department=' . $ops);
        $replay = $admin->get('/?page=tasks');
        $this->assertSame(200, $replay->status);
        $this->assertTrue($replay->contains(self::taskAnchor($opsTask, 'Filter fixture: ops task')), 'The bare request replays the stored department filter.');
        $this->assertFalse($replay->contains(self::taskAnchor($classicTask, 'Filter fixture: classic task')), 'The replayed filter still excludes the unscoped task.');
        $admin->get('/?page=tasks&clear_search=1');
        $cleared = $admin->get('/?page=tasks');
        $this->assertTrue($cleared->contains(self::taskAnchor($opsTask, 'Filter fixture: ops task')), 'After the clear the ops task is back.');
        $this->assertTrue($cleared->contains(self::taskAnchor($classicTask, 'Filter fixture: classic task')), 'After the clear the classic task is back too.');
    }

    public function test_the_card_renders_the_single_select_scoped_by_departments(): void
    {
        $admin = $this->adminSession();
        $ops = $this->createDepartment($admin, 'Filter Ops');
        $dev = $this->createDepartment($admin, 'Filter Dev');
        // #51: the third workflow rides its own department.
        $free = $this->createDepartment($admin, 'Filter Free');
        $opsFlow = $this->createWorkflow($admin, 'Ops flow', $ops);
        $devFlow = $this->createWorkflow($admin, 'Dev flow', $dev);
        $freeFlow = $this->createWorkflow($admin, 'Free flow', $free);

        // Point 1: the department filter stays a multi-select. Point 2: the
        // workflow filter is a single select with the tagged option list.
        $page = $admin->get('/?page=tasks');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('name="department[]" multiple'), 'The department filter stays a multi-select (point 1).');
        $this->assertTrue($page->contains('<select class="form-select" id="filter-workflow" name="workflow" data-tb-workflow-options='), 'The workflow filter renders a single select with the tagged option list (point 2).');
        $this->assertFalse($page->contains('name="workflow[]"'), 'The workflow multi-select shape is gone from the card.');
        $this->assertTrue($page->contains('>All workflows</option>'), 'The select carries the All-workflows placeholder.');

        // Point 3: no department picked -> every workflow offers, including
        // the third department's one.
        foreach ([$opsFlow, $devFlow, $freeFlow] as $wf) {
            $this->assertTrue($page->contains('#' . $wf . ' · '), 'Every workflow offers while no department is picked (point 3, workflow ' . $wf . ').');
        }

        // Point 4: departments picked -> only their own workflows; a
        // workflow of another department drops out.
        $scoped = $admin->get('/?page=tasks&department=' . $ops);
        $this->assertTrue($scoped->contains('#' . $opsFlow . ' · '), 'The picked department\'s own workflow offers (point 4).');
        $this->assertFalse($scoped->contains('#' . $devFlow . ' · '), 'The other department\'s workflow is scoped off (point 4).');
        $this->assertFalse($scoped->contains('#' . $freeFlow . ' · '), 'A third department\'s workflow drops out while departments are picked (point 4).');
        $both = $admin->get('/?page=tasks&department[]=' . $ops . '&department[]=' . $dev);
        $this->assertTrue($both->contains('#' . $opsFlow . ' · '), 'The union renders the first department\'s workflow (point 4).');
        $this->assertTrue($both->contains('#' . $devFlow . ' · '), 'The union renders the second department\'s workflow (point 4).');
        $this->assertFalse($both->contains('#' . $freeFlow . ' · '), 'The union still drops the third department\'s workflow (point 4).');

        // Point 5, render leg: a stored/legacy workflow outside the scoped
        // set renders unselected; a consistent one stays selected.
        $orphan = $admin->get('/?page=tasks&department=' . $ops . '&workflow=' . $devFlow);
        $this->assertFalse($orphan->contains('value="' . $devFlow . '" selected'), 'An orphaned workflow renders unselected (point 5).');
        $this->assertTrue($orphan->contains('<option value="">All workflows</option>'), 'The orphaned view falls back to the All-workflows placeholder.');
        $kept = $admin->get('/?page=tasks&department=' . $ops . '&workflow=' . $opsFlow);
        $this->assertTrue($kept->contains('value="' . $opsFlow . '" selected'), 'A consistent workflow stays selected.');
    }

    public function test_the_card_ships_the_repopulation_script_and_canonical_scalar_saves(): void
    {
        $admin = $this->adminSession();
        $ops = $this->createDepartment($admin, 'Filter Ops');
        $opsFlow = $this->createWorkflow($admin, 'Ops flow', $ops);

        // The full tagged workflow list rides the select (the script
        // rebuilds from it), the script mirrors the server's scoping rule
        // and keeps a picked selection on the department change (#295
        // round 2: the rebuild re-attaches data-dept and never pre-drops
        // an option - the chain script narrows, so the pick survives).
        $page = $admin->get('/?page=tasks&department=' . $ops);
        $this->assertTrue($page->contains('data-tb-workflow-options="[{&quot;id&quot;'), 'The full tagged workflow list rides the select as JSON.');
        // #50: the rebuild is shape-aware - a multi select (the kanban board
        // picker) re-marks EVERY picked option, a single select keeps its one
        // pick or falls back to the empty value (the same #295 round-2
        // survival rule, both shapes).
        $this->assertTrue($page->contains('if(prev.indexOf(wf.options[j].value)>=0)wf.options[j].selected=true;'), 'A picked selection restores on the department change (the #295 round-2 survival rule).');
        $this->assertTrue($page->contains("if(!prev.length&&!wf.multiple)wf.value='';"), 'A single select falls back to the empty value when the pick did not survive.');
        $this->assertTrue($page->contains("dept.addEventListener('change',rebuild)"), 'The repopulation listens on the department select.');
        // #295 round 2 re-cut (was the rebuild's own `if(!depts.length)return true;`
        // guard, removed with the client-side pre-filter): no department picked
        // keeps every workflow - the chain script carries the rule now, and the
        // rebuild ships every option with its data-dept instead of excluding.
        $this->assertTrue($page->contains("return !depts.length || depts.indexOf(o.getAttribute('data-dept') || '0') >= 0;"), 'No department picked keeps every workflow (point 3, now in the chain script).');
        $this->assertTrue($page->contains("setAttribute('data-dept'"), 'The rebuilt options re-attach their data-dept scope (#295 round 2, UAT defect 2).');

        // #270 round 2: the single select stores canonically scalar - the
        // saved-search round trip carries ?workflow=<id> (the
        // TASK_BOARD_SEARCH_SCALAR_KEYS contract), not the legacy array.
        $csrf = $admin->csrf();
        $saved = $admin->postWithCsrf('/?page=tasks', [
            'action' => 'save_search', 'save_page' => 'tasks', 'name' => 'Ops flow only',
            'department' => (string)$ops, 'workflow' => (string)$opsFlow,
        ], $csrf);
        $this->assertSame(302, $saved->status, 'The search save redirects back to the list. Body: ' . substr($saved->body, 0, 400));
        $this->assertSame('?page=tasks&department=' . $ops . '&workflow=' . $opsFlow, (string)$saved->header('location'), 'The save redirects to the stored scalar query.');
        $row = TestServer::pdo()->query("SELECT query FROM saved_searches WHERE name='Ops flow only'")->fetchColumn();
        $this->assertNotFalse($row, 'The stored row exists.');
        parse_str((string)$row, $stored);
        $this->assertSame((string)$opsFlow, (string)($stored['workflow'] ?? ''), 'The stored query carries the workflow key as a scalar.');
        $reopened = $admin->get('/?page=tasks&' . (string)$row);
        $this->assertTrue($reopened->contains('value="' . $opsFlow . '" selected'), 'The saved search reopens with the workflow marked on the single select.');
    }
}
