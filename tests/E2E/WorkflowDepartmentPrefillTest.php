<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #267: the workflow create form opens with the department the visitor
 * filtered the workflow list with. The list's department filter (#244) is the
 * context the reported flow starts from: pick a department in the list's
 * dropdown, press "+ New workflow", and the create form's department picker
 * should already hold that department instead of "No department".
 *
 * The suite covers: the + New workflow button carrying the active department
 * filter (and only that - an unfiltered list keeps the plain href), the
 * create form's prefill from the ?department= parameter, the validation
 * discipline (digits only, and the id must name a stored department - a
 * crafted, stale or garbage URL value pre-selects nothing), the prefill
 * surviving the real save path, and the edit form ignoring the parameter
 * (the stored department always wins there).
 */
final class WorkflowDepartmentPrefillTest extends E2eTestCase
{
    /** Creates a department through the real form and returns its id. */
    private function createDepartment(AppSession $session, string $name, string $description = 'A workflow category.'): int
    {
        $session->get('/?page=department_new');
        $response = $session->post('/?page=department_new', [
            'action' => 'save_department',
            'id' => '0',
            'name' => $name,
            'description' => $description,
        ]);
        $this->assertSame(302, $response->status, 'Department creation should redirect to its edit page.');
        $row = TestServer::pdo()->prepare('SELECT id FROM departments WHERE name=?');
        $row->execute([$name]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The department should have been stored.');
        return (int)$id;
    }

    /**
     * The department picker of the workflow form, sliced out of the page so
     * the assertions stay inside the one select (the page also renders the
     * navbar theme select).
     */
    private function departmentSelect(string $body): string
    {
        $start = strpos($body, 'name="department_id"');
        $this->assertNotFalse($start, 'The workflow form renders the department picker.');
        $end = strpos($body, '</select>', $start);
        $this->assertNotFalse($end, 'The department picker closes.');
        return substr($body, $start, $end - $start);
    }

    public function test_the_filtered_list_carries_the_department_to_the_create_form(): void
    {
        $admin = $this->adminSession();
        $ops = $this->createDepartment($admin, 'Prefill Ops');

        // The reported flow: the list filtered to one department, then the
        // + New workflow button - the href now carries the filter over.
        $filtered = $admin->get('/?page=workflows&department=' . $ops);
        $this->assertSame(200, $filtered->status);
        $this->assertTrue(
            $filtered->contains('href="?page=workflow_new&amp;department=' . $ops . '"'),
            'The + New workflow button carries the active department filter.'
        );

        // An unfiltered list keeps the plain href byte-identical: no parameter
        // appears out of nowhere, so every other entry point is untouched.
        $plain = $admin->get('/?page=workflows');
        $this->assertSame(200, $plain->status);
        $this->assertTrue($plain->contains('href="?page=workflow_new">'), 'The unfiltered list keeps the plain href.');
        $this->assertFalse(
            $plain->contains('workflow_new&amp;department'),
            'No department parameter appears without an active filter.'
        );
    }

    public function test_the_create_form_prefills_the_filtered_department(): void
    {
        $admin = $this->adminSession();
        $ops = $this->createDepartment($admin, 'Prefill Ops');
        $dev = $this->createDepartment($admin, 'Prefill Dev');

        $create = $admin->get('/?page=workflow_new&department=' . $ops);
        $this->assertSame(200, $create->status);
        $select = $this->departmentSelect($create->body);
        $this->assertMatchesRegularExpression(
            '/<option value="' . $ops . '" selected>/',
            $select,
            'The filtered department renders preselected on the create form.'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<option value="' . $dev . '" selected>/',
            $select,
            'Only the requested department is preselected.'
        );
        $this->assertStringContainsString('Prefill Ops', $select, 'The requested department is listed.');
        $this->assertStringContainsString('Prefill Dev', $select, 'The other department stays listed.');
    }

    public function test_the_create_form_ignores_unknown_and_garbage_department_values(): void
    {
        $admin = $this->adminSession();
        $ops = $this->createDepartment($admin, 'Prefill Ops');

        // A stale or crafted id that names no stored department (99999) and a
        // non-numeric value pre-select nothing - the same ignore-unknown-values
        // discipline the workflow list's department filter keeps.
        foreach (['99999', 'DROP', '2x', '-1'] as $junk) {
            $page = $admin->get('/?page=workflow_new&department=' . urlencode($junk));
            $this->assertSame(200, $page->status, 'A junk department value renders the form. Value: ' . $junk);
            $select = $this->departmentSelect($page->body);
            $this->assertDoesNotMatchRegularExpression(
                '/<option value="\d+" selected>/',
                $select,
                'No department is preselected from the junk value. Value: ' . $junk
            );
        }

        // The stored department of course still renders selectable.
        $select = $this->departmentSelect($admin->get('/?page=workflow_new&department=' . $ops)->body);
        $this->assertStringContainsString('Prefill Ops', $select);
    }

    public function test_the_prefilled_department_saves_with_the_form(): void
    {
        $admin = $this->adminSession();
        $ops = $this->createDepartment($admin, 'Prefill Ops');

        // The real gesture: open the create form from the filtered list (the
        // prefill renders), then save the form the way the browser submits it
        // - the picker's value rides the POST and the stored workflow is
        // filed under the department the filter carried in.
        $prefilled = $admin->get('/?page=workflow_new&department=' . $ops);
        $this->assertSame(200, $prefilled->status);
        $this->assertMatchesRegularExpression(
            '/<option value="' . $ops . '" selected>/',
            $this->departmentSelect($prefilled->body),
            'The form opens preselected.'
        );
        $save = $admin->post('/?page=workflow_new', [
            'action' => 'save_workflow',
            'id' => '0',
            'name' => 'Prefilled flow',
            'description' => 'A kanban definition.',
            'department_id' => (string)$ops,
        ]);
        $this->assertSame(302, $save->status, 'The prefilled workflow saves through the real form.');
        $row = TestServer::pdo()->query('SELECT department_id FROM workflows WHERE name=\'Prefilled flow\'')->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row, 'The workflow was stored.');
        $this->assertSame($ops, (int)$row['department_id'], 'The prefill reaches the stored workflow.');
    }

    public function test_the_edit_form_keeps_the_stored_department_despite_the_parameter(): void
    {
        $admin = $this->adminSession();
        $ops = $this->createDepartment($admin, 'Prefill Ops');
        $dev = $this->createDepartment($admin, 'Prefill Dev');

        // A workflow filed under Dev; a visitor handing the edit page an
        // ?department=Ops parameter must not see the stored pick replaced -
        // the parameter is create-form context only.
        $admin->get('/?page=workflow_new');
        $admin->post('/?page=workflow_new', [
            'action' => 'save_workflow',
            'id' => '0',
            'name' => 'Stored flow',
            'description' => 'A kanban definition.',
            'department_id' => (string)$dev,
        ]);
        $workflowId = (int)TestServer::pdo()->query('SELECT id FROM workflows WHERE name=\'Stored flow\'')->fetchColumn();
        $this->assertNotSame(0, $workflowId, 'The workflow was stored.');

        $edit = $admin->get('/?page=workflow_edit&id=' . $workflowId . '&department=' . $ops);
        $this->assertSame(200, $edit->status);
        $select = $this->departmentSelect($edit->body);
        $this->assertMatchesRegularExpression(
            '/<option value="' . $dev . '" selected>/',
            $select,
            'The stored department renders preselected on the edit form.'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<option value="' . $ops . '" selected>/',
            $select,
            'The URL parameter does not override the stored department.'
        );
    }
}
