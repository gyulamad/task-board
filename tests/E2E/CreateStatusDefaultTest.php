<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\TestServer;

/**
 * Task #309 (v3): the task create form (?page=new) defaults the Status select
 * to the board's Start default - the status row the is_default_start flag
 * marks. Before the fix the template carried status_id=0, so NO option
 * rendered the selected attribute and the browser silently fell back to the
 * first option - BACKLOG on the live board, where the process document starts
 * every piece of new work at TODO instead. Round 1 resolved the default by
 * NAME (the shared scheduler resolver) and was bounced for exactly that:
 * renaming TODO would silently move the default to whatever sorted first. V3
 * stores the default on the status ROW: the pins assert the EXPLICIT
 * selection, that the default follows the flag through renames, that exactly
 * one row carries it, and that the seeded/upgraded board keeps TODO as the
 * default. The end-to-end test rebuilds the live shape (a BACKLOG status
 * sorting before TODO) and creates a task with the rendered default exactly
 * as the browser would post it.
 */
final class CreateStatusDefaultTest extends \TaskBoard\Tests\E2E\E2eTestCase
{
    /** Adds a parentless BACKLOG status sorting before every seeded status: the live board's shape. */
    private function addBacklog(): int
    {
        $pdo = TestServer::pdo();
        $pdo->exec("INSERT INTO statuses (name, sort_order, is_done) VALUES ('BACKLOG', 0, 0)");
        return (int)$pdo->query("SELECT id FROM statuses WHERE name='BACKLOG'")->fetchColumn();
    }

    /** @return array<string, array{value: string, selected: bool}> the status select options in document order */
    private function statusOptions(string $body): array
    {
        $this->assertMatchesRegularExpression('/<select[^>]*name="status_id"[^>]*>/s', $body, 'The create form renders the status select.');
        preg_match('/<select[^>]*name="status_id"[^>]*>(.*?)<\/select>/s', $body, $m);
        $options = [];
        if (preg_match_all('/<option\b([^>]*?value="([^"]*)"[^>]*)>([^<]*)<\/option>/i', (string)($m[1] ?? ''), $os, PREG_SET_ORDER)) {
            foreach ($os as $o) {
                $options[trim((string)$o[3])] = [
                    'value' => (string)$o[2],
                    'selected' => preg_match('/\bselected\b/', (string)$o[1]) === 1,
                ];
            }
        }
        return $options;
    }

    /** The flagged status id, or null when no row carries the Start default. */
    private function flaggedStatusId(): ?int
    {
        $v = TestServer::pdo()->query('SELECT id FROM statuses WHERE is_default_start=1 ORDER BY sort_order,id LIMIT 1')->fetchColumn();
        return $v ? (int)$v : null;
    }

    /** The rendered default: TODO carries the selected attribute, BACKLOG stays selectable. */
    public function test_the_create_form_marks_todo_as_the_explicit_default(): void
    {
        $admin = $this->adminSession();
        $backlogId = $this->addBacklog();

        $page = $admin->get('/?page=new');
        $this->assertSame(200, $page->status);
        $options = $this->statusOptions($page->body);

        $this->assertArrayHasKey('TODO', $options, 'The form offers TODO.');
        $this->assertTrue($options['TODO']['selected'], 'TODO is the EXPLICIT default (the selected attribute renders on the option).');
        $this->assertSame($this->flaggedStatusId(), (int)$options['TODO']['value'], 'The selected option IS the flagged Start default row.');
        $this->assertArrayHasKey('BACKLOG', $options, 'BACKLOG stays selectable (scope: only the default moves, not the option list).');
        $this->assertSame((string)$backlogId, $options['BACKLOG']['value'], 'BACKLOG keeps its own option value.');
        $selected = array_filter($options, static fn(array $o): bool => $o['selected']);
        $this->assertCount(1, $selected, 'Exactly one option renders as the default.');
    }

    /** Creating a task with the rendered default lands it in TODO - the live shape, posted like the browser posts it. */
    public function test_creating_with_the_rendered_default_lands_the_task_in_todo(): void
    {
        $admin = $this->adminSession();
        $this->addBacklog();

        $page = $admin->get('/?page=new');
        $options = $this->statusOptions($page->body);
        $default = null;
        foreach ($options as $name => $info) {
            if ($info['selected']) {
                $default = $name;
                break;
            }
        }
        if ($default === null && $options !== []) {
            $first = array_key_first($options); // no selected attribute: the browser takes the first option
            $default = (string)$first;
        }
        $this->assertNotNull($default, 'The form has an effective default.');
        $this->assertSame('TODO', $default, 'The effective default the browser would post is TODO.');

        $admin->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => 'Default-status probe',
            'description' => 'Created with the form defaults (#309)', 'status_id' => $options[$default]['value'],
            'parent_id' => '', 'assignees' => [],
        ]);
        $row = TestServer::pdo()->query(
            "SELECT s.name FROM tasks t JOIN statuses s ON s.id=t.status_id WHERE t.title='Default-status probe'"
        )->fetchColumn();
        $this->assertNotFalse($row, 'The task was created.');
        $this->assertSame('TODO', (string)$row, 'A task created with the form defaults starts in TODO - the process document grammar.');
    }

    /** THE BOUNDED SCENARIO, END TO END: renaming the default status through the real row form moves the NAME and never the default. */
    public function test_renaming_the_default_status_never_moves_the_default(): void
    {
        $admin = $this->adminSession();
        $this->addBacklog();
        $todoId = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='TODO'")->fetchColumn();
        $this->assertSame($todoId, $this->flaggedStatusId(), 'The seed flags TODO.');

        // The admin renames TODO through the statuses page's inline row form -
        // the form renders the Start default checkbox from the stored state,
        // so the rename-save carries it exactly as the real gesture does.
        $rename = $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$todoId, 'name' => 'QUEUE',
            'sort_order' => '1', 'color' => '', 'color_default' => 'on', 'is_default_start' => 'on',
        ]);
        $this->assertSame(302, $rename->status, 'The rename save redirects (no error page).');

        $this->assertSame($todoId, $this->flaggedStatusId(), 'The flag rides the ROW: the same status id stays flagged after the rename.');
        $page = $admin->get('/?page=new');
        $this->assertSame(200, $page->status);
        $options = $this->statusOptions($page->body);
        $this->assertArrayNotHasKey('TODO', $options, 'The old name is gone from the form.');
        $this->assertArrayHasKey('QUEUE', $options, 'The renamed status is offered.');
        $this->assertTrue($options['QUEUE']['selected'], 'The renamed status is STILL the explicit default - the round-1 defect (the default silently following a rename) is impossible now.');
    }

    /** Ticking Start default on a row moves the flag there: exactly one row carries it, the create form follows. */
    public function test_ticking_start_default_moves_the_flag_and_the_default(): void
    {
        $admin = $this->adminSession();
        $backlogId = $this->addBacklog();
        $todoId = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='TODO'")->fetchColumn();

        $move = $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$backlogId, 'name' => 'BACKLOG',
            'sort_order' => '0', 'color' => '', 'color_default' => 'on', 'is_default_start' => 'on',
        ]);
        $this->assertSame(302, $move->status, 'The save redirects.');

        $pdo = TestServer::pdo();
        $this->assertSame('1', (string)$pdo->query("SELECT is_default_start FROM statuses WHERE id=$backlogId")->fetchColumn(), 'BACKLOG carries the flag now.');
        $this->assertSame('0', (string)$pdo->query("SELECT is_default_start FROM statuses WHERE id=$todoId")->fetchColumn(), 'The previous holder unflagged - the EXACTLY-ONE invariant.');
        $this->assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM statuses WHERE is_default_start=1')->fetchColumn(), 'Exactly one row is flagged.');

        $options = $this->statusOptions($admin->get('/?page=new')->body);
        $this->assertTrue($options['BACKLOG']['selected'], 'The create form defaults to the newly flagged row.');
        $this->assertFalse($options['TODO']['selected'], 'TODO is no longer the default.');
    }

    /** Unticking the flag everywhere is a CONFIGURED state: no explicit default, no option is selected, and no backfill ever re-flags behind the admin's back. */
    public function test_unflagging_every_row_is_a_configured_no_default_state(): void
    {
        $admin = $this->adminSession();
        $backlogId = $this->addBacklog();

        // Move the flag to BACKLOG first, then untick it there.
        $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$backlogId, 'name' => 'BACKLOG',
            'sort_order' => '0', 'color' => '', 'color_default' => 'on', 'is_default_start' => 'on',
        ]);
        $untick = $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$backlogId, 'name' => 'BACKLOG',
            'sort_order' => '0', 'color' => '', 'color_default' => 'on',
        ]);
        $this->assertSame(302, $untick->status, 'The untick save redirects.');

        $this->assertNull($this->flaggedStatusId(), 'No row carries the flag - the configured no-explicit-default state.');

        $options = $this->statusOptions($admin->get('/?page=new')->body);
        $selected = array_filter($options, static fn(array $o): bool => $o['selected']);
        $this->assertCount(0, $selected, 'No option renders selected: the browser falls back to the first option, now as a configured state instead of a coincidence.');

        // One more request must NOT re-flag anything: the one-time backfill
        // runs only when the column itself is added, never again.
        $admin->get('/?page=statuses');
        $this->assertNull($this->flaggedStatusId(), 'The configured no-default state survives later requests.');
    }

    /** The add-status path: a new status created with Start default flagged takes the flag from the previous holder in one save. */
    public function test_add_status_with_start_default_flags_the_new_row(): void
    {
        $admin = $this->adminSession();
        $todoId = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='TODO'")->fetchColumn();
        // #51: a status always belongs to a workflow - the fixture creates a
        // department + workflow to hold the new row.
        $admin->get('/?page=department_new');
        $admin->post('/?page=department_new', ['action' => 'save_department', 'id' => '0', 'name' => 'Start default dept', 'description' => '']);
        $deptId = (int)TestServer::pdo()->query("SELECT id FROM departments WHERE name='Start default dept'")->fetchColumn();
        $admin->get('/?page=workflow_new');
        $admin->post('/?page=workflow_new', ['action' => 'save_workflow', 'id' => '0', 'name' => 'Start default flow', 'description' => '', 'department_id' => (string)$deptId]);
        $wfId = (int)TestServer::pdo()->query("SELECT id FROM workflows WHERE name='Start default flow'")->fetchColumn();

        $add = $admin->post('/?page=statuses', [
            'action' => 'add_status', 'name' => 'START HERE', 'is_default_start' => 'on',
            'parent_workflow_id' => (string)$wfId,
        ]);
        $this->assertSame(302, $add->status, 'The add redirects to the workflow edit page.');

        $newId = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='START HERE'")->fetchColumn();
        $this->assertNotSame(0, $newId, 'The status row was created.');
        $this->assertSame('1', (string)TestServer::pdo()->query("SELECT is_default_start FROM statuses WHERE id=$newId")->fetchColumn(), 'The new row carries the flag.');
        $this->assertSame('0', (string)TestServer::pdo()->query("SELECT is_default_start FROM statuses WHERE id=$todoId")->fetchColumn(), 'The seed holder unflagged by the same save.');
        $this->assertSame(1, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM statuses WHERE is_default_start=1')->fetchColumn(), 'Exactly one row is flagged.');

        $options = $this->statusOptions($admin->get('/?page=new')->body);
        $this->assertTrue($options['START HERE']['selected'], 'The create form defaults to the freshly created status.');
    }
}
