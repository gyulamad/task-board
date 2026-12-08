<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #126: the create form's workflow select preselects the workflow the
 * operator is currently working in - a single pick on the kanban board's own
 * workflow picker (?page=kanban&workflow=N) or on a list view's filter card
 * (workflow[] in the query) rides in the session, exactly like the #130
 * project autofill. Everything that is not a single real, visible workflow
 * clears it (the grouped board, a cleared filter, no pick at all), a clone
 * and an edit keep their own task's workflow, and the form's existing scope
 * chain (the data-wf markers the script narrows on load) offers exactly the
 * preselected workflow's statuses.
 */
final class WorkflowFromFilterTest extends E2eTestCase
{
    private function createUser(string $username, string $display, string $password): int
    {
        $admin = $this->adminSession();
        $admin->post('/?page=admin', [
            'action' => 'add_user', 'username' => $username,
            'display_name' => $display, 'password' => $password, 'role' => 'user',
        ]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='" . $username . "'")->fetchColumn();
        $this->assertGreaterThan(0, $id, 'The test user was created.');
        return $id;
    }

    private function createWorkflow(AppSession $session, string $name): int
    {
        $session->get('/?page=workflow_new');
        // #51: the department is required - the fixture uses the bootstrap
        // department the installer seeds.
        $deptId = (int)TestServer::pdo()->query('SELECT id FROM departments ORDER BY id LIMIT 1')->fetchColumn();
        $response = $session->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'id' => '0', 'name' => $name,
            'description' => 'Created by the test suite.', 'department_id' => (string)$deptId,
        ]);
        if (!preg_match('/page=workflow_edit&id=(\d+)/', (string)$response->header('location'), $m)) {
            throw new \RuntimeException('Workflow creation did not redirect. Status: ' . $response->status . ' Body: ' . substr($response->body, 0, 400));
        }
        return (int)$m[1];
    }

    private function formBody(AppSession $session, string $url = '/?page=new'): string
    {
        $page = $session->get($url);
        $this->assertSame(200, $page->status);
        return $page->body;
    }

    /** The workflow id the create form's select preselects, or null. */
    private function selectedWorkflow(string $body): ?string
    {
        // Lazy capture: the workflow select closes BEFORE the status select,
        // whose own default-start option carries a selected marker that must
        // never leak into this reading.
        if (preg_match('/name="workflow_id"[^>]*id="task-workflow"[^>]*>(.*?)<\/select>/s', $body, $m)) {
            if (preg_match('/<option value="(\d+)"[^>]* selected>/', $m[1], $o)) {
                return $o[1];
            }
        }
        return null;
    }

    public function test_a_single_workflow_pick_prefills_the_create_form(): void
    {
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Autofill flow');

        // A pristine visitor gets no preselection at all.
        $this->assertNull($this->selectedWorkflow($this->formBody($admin)), 'No workflow preselected without a pick.');

        // The kanban board's own picker is a pick.
        $this->assertSame(200, $admin->get('/?page=kanban&workflow=' . $wf)->status);
        $this->assertSame((string)$wf, $this->selectedWorkflow($this->formBody($admin)), 'The board picker pick preselects the create form.');

        // The filter card on the task list is the same surface.
        $this->assertSame(200, $admin->get('/?page=tasks&workflow%5B0%5D=' . $wf)->status);
        $this->assertSame((string)$wf, $this->selectedWorkflow($this->formBody($admin)), 'The list filter pick preselects the create form.');

        // The waterflow filter feeds the same session pick.
        $this->assertSame(200, $admin->get('/?page=waterflow&workflow%5B0%5D=' . $wf)->status);
        $this->assertSame((string)$wf, $this->selectedWorkflow($this->formBody($admin)), 'The waterflow filter is the same pick.');
    }

    public function test_grouped_board_and_cleared_filter_clear_the_pick(): void
    {
        $admin = $this->adminSession();
        $one = $this->createWorkflow($admin, 'Cleared flow one');
        $two = $this->createWorkflow($admin, 'Cleared flow two');

        // Several board picks render the grouped board - not a single-workflow
        // view, nothing to prefill.
        $this->assertSame(200, $admin->get('/?page=kanban&workflow=' . $one)->status);
        $this->assertSame((string)$one, $this->selectedWorkflow($this->formBody($admin)));
        $this->assertSame(200, $admin->get('/?page=kanban&workflow%5B0%5D=' . $one . '&workflow%5B1%5D=' . $two)->status, 'The grouped board renders.');
        $this->assertNull($this->selectedWorkflow($this->formBody($admin)), 'A grouped board clears the pick.');

        // A cleared filter (the card's Clear search drop) clears the stored
        // pick - the bare list is not a clear: it replays the stored view
        // (#113), the same behavior the #130 project autofill pins.
        $this->assertSame(200, $admin->get('/?page=tasks&workflow%5B0%5D=' . $one)->status);
        $this->assertSame((string)$one, $this->selectedWorkflow($this->formBody($admin)));
        $this->assertSame(200, $admin->get('/?page=tasks&clear_search=1')->status, 'The Clear search drop clears the filter.');
        $this->assertNull($this->selectedWorkflow($this->formBody($admin)), 'A cleared filter means no prefill.');

        // An unknown board pick 404s on the board and clears the stored one.
        $this->assertSame(200, $admin->get('/?page=tasks&workflow%5B0%5D=' . $one)->status);
        $admin->get('/?page=kanban&workflow=999999');
        $this->assertNull($this->selectedWorkflow($this->formBody($admin)), 'An unknown pick clears instead of prefilling.');
    }

    public function test_a_clone_and_an_edit_keep_their_own_workflow(): void
    {
        $admin = $this->adminSession();
        $other = $this->createWorkflow($admin, 'Other flow');
        $taskId = $admin->createTask('Clone source'); // rides the seeded workflow (1)

        // Pick the other workflow first: the session now carries it.
        $this->assertSame(200, $admin->get('/?page=kanban&workflow=' . $other)->status);

        // The clone keeps its own task's workflow - the autofill never wins.
        $body = $this->formBody($admin, '/?page=new&clone=' . $taskId);
        $this->assertSame('1', $this->selectedWorkflow($body), 'The clone prefill outranks the session pick.');

        // The edit form carries the task's own workflow untouched.
        $body = $this->formBody($admin, '/?page=edit&id=' . $taskId);
        $this->assertSame('1', $this->selectedWorkflow($body), 'The edit form keeps the task\'s workflow.');
    }

    public function test_the_status_wiring_marks_the_prefilled_workflow(): void
    {
        $admin = $this->adminSession();
        // The seeded Delivery workflow owns the seeded statuses - its id is
        // the data-wf marker the status options carry.
        $wf = (int)TestServer::pdo()->query('SELECT id FROM workflows ORDER BY id LIMIT 1')->fetchColumn();
        $this->assertSame(200, $admin->get('/?page=kanban&workflow=' . $wf)->status);
        $body = $this->formBody($admin);

        // The workflow select carries the preselect...
        $this->assertSame((string)$wf, $this->selectedWorkflow($body));
        // ...and the status options carry the data-wf markers the form's
        // existing scope chain narrows on load - exactly the preselected
        // workflow's statuses once the script runs.
        if (preg_match('/name="status_id"[^>]*>(.*)<\/select>/s', $body, $m)) {
            $this->assertSame(1, preg_match('/data-wf="' . $wf . '"/', $m[1]), 'Status options carry the preselected workflow\'s scope marker.');
        } else {
            $this->fail('The status select is missing.');
        }
    }

    public function test_the_prefill_never_widens_a_scoped_forms_options(): void
    {
        // #52 AC4: the task form scopes a non-admin's workflow options to
        // their department assignment. A board pick of a department-less
        // workflow rides bob's session, but his fresh form offers no
        // workflows at all - the prefill must not resurrect the pick onto
        // it (the #45 own-workflow bump stays reserved for edits and
        // clones).
        $admin = $this->adminSession();
        $this->createUser('bobwf', 'Bob Wf', 'bobwfPass12345');
        $wf = $this->createWorkflow($admin, 'Scoped flow');
        $bob = new AppSession('bobwf', 'bobwfPass12345');
        $this->assertSame(200, $bob->get('/?page=kanban&workflow=' . $wf)->status, 'Bob can open the board (the wip gate, not the form scope).');
        $body = $this->formBody($bob);
        $this->assertStringNotContainsString('Scoped flow', $body, 'The department-less workflow stays off bob\'s scoped create form (AC4).');
        $this->assertNull($this->selectedWorkflow($body));
        // The administrator's form keeps the prefill: the admin makes the
        // same board pick, and their unscoped form preselects it.
        $this->assertSame(200, $admin->get('/?page=kanban&workflow=' . $wf)->status);
        $this->assertSame((string)$wf, $this->selectedWorkflow($this->formBody($admin)), 'The admin form prefills the pick.');
    }
}
