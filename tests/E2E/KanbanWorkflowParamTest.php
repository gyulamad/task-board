<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #42: the kanban board's workflow= parameter resolves by ID only and
 * never fails silently. A value that does not resolve to a visible workflow
 * id — a name form ('testing', what the deployed last-workflow redirect used
 * to store), a zero, a garbage string, a legacy array shape — is an explicit
 * 404, the same refusal an unknown id has always given. The old (int) cast
 * turned every non-numeric value into "no pick" and rendered the full
 * classic board under the scoped-looking URL, which is the silent fallback
 * this ticket forbids. The bare ?page=kanban request loads the plain board
 * as-is — no last-workflow remember or redirect exists on this path (round 2
 * direction, Admin 2026-12-05 01:36) — and every picker link emits the id
 * form, so nothing refers to a workflow by name.
 */
final class KanbanWorkflowParamTest extends E2eTestCase
{
    private function createWorkflow(AppSession $session, string $name): int
    {
        // #51: a workflow always belongs to a department - the boot-time
        // General department bootstrap is the fixture parent (the same
        // read-back shape the other post-#51 fixtures use).
        $deptId = (int)TestServer::pdo()->query('SELECT id FROM departments ORDER BY id ASC LIMIT 1')->fetchColumn();
        $this->assertGreaterThan(0, $deptId, 'The #51 General department bootstrap exists.');
        $session->get('/?page=workflow_new');
        $response = $session->post('/?page=workflow_new', [
            'action' => 'save_workflow', 'id' => '0', 'name' => $name,
            'description' => 'Created by the test suite', 'department_id' => (string)$deptId,
        ]);
        $this->assertSame(302, $response->status, 'Workflow creation should redirect to its edit page.');
        $row = TestServer::pdo()->prepare('SELECT id FROM workflows WHERE name=?');
        $row->execute([$name]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The workflow should have been stored.');
        return (int)$id;
    }

    /** Creates a fresh status INSIDE the workflow through the on-the-spot
     * form (#51: a status serves exactly one workflow, the seeded rows are
     * General-owned, so the attach-a-seed shape this test used pre-#51 is
     * gone - the fixture creates its own statuses now). */
    private function addStatus(AppSession $session, int $workflowId, string $name): int
    {
        $session->post('/?page=workflow_edit&id=' . $workflowId, [
            'action' => 'create_workflow_status', 'id' => (string)$workflowId, 'name' => $name,
        ]);
        $row = TestServer::pdo()->prepare('SELECT s.id FROM statuses s JOIN workflow_statuses ws ON ws.status_id=s.id WHERE ws.workflow_id=? AND s.name=? ORDER BY s.id DESC LIMIT 1');
        $row->execute([$workflowId, $name]);
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The workflow-owned status exists.');
        return (int)$id;
    }

    private function createScopedTask(AppSession $session, string $title, int $workflowId, int $statusId): int
    {
        $session->get('/?page=new');
        $response = $session->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => $title,
            'description' => 'Created by the test suite', 'status_id' => (string)$statusId,
            'workflow_id' => (string)$workflowId, 'complexity' => '1', 'priority' => '1',
            'parent_id' => '', 'assignees' => [],
        ]);
        $this->assertSame(302, $response->status, 'A workflow-scoped task saves through the real form.');
        return (int)TestServer::pdo()->query('SELECT MAX(id) FROM tasks')->fetchColumn();
    }

    /** Strings only the unscoped classic board renders — the silent fallback's fingerprint. */
    private function classicFingerprints(): array
    {
        // The classic board keeps every status column (the workflow board
        // renders exactly its own) and lists the unscoped tasks.
        return ['data-status-id="3"', 'data-status-id="2"'];
    }

    public function test_a_valid_id_renders_exactly_that_workflow_board(): void
    {
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Param flow');
        $todo = $this->addStatus($admin, $wf, 'TODO');
        $scopedId = $this->createScopedTask($admin, 'Param scoped task', $wf, $todo);
        $plainId = $admin->createTask('Param classic task');

        $board = $admin->get('/?page=kanban&workflow=' . $wf);
        $this->assertSame(200, $board->status, 'A valid id renders the workflow board.');
        $this->assertTrue($board->contains('Kanban board · Param flow'), 'The board header names the workflow.');
        $this->assertTrue($board->contains('workflow board, its own columns and tasks'), 'The scoped board announces its scope.');
        $this->assertTrue($board->contains('href="?page=task&id=' . $scopedId), 'The scoped task renders.');
        $this->assertFalse($board->contains('Param classic task'), 'Unscoped tasks stay off the workflow board.');
        $this->assertFalse($board->contains('data-status-id="3"'), 'A status the workflow does not contain renders no column.');
    }

    public function test_a_name_form_value_is_an_explicit_error_never_the_silent_classic_board(): void
    {
        // THE reported bug: the deployed last-workflow redirect stored the
        // name form ('testing'); the old (int) cast read it as "no pick" and
        // rendered the full classic board under the scoped-looking URL.
        $admin = $this->adminSession();
        $plainId = $admin->createTask('Param classic task');

        $bad = $admin->get('/?page=kanban&workflow=testing');
        $this->assertSame(404, $bad->status, 'A name-form workflow= value is an explicit error.');
        $this->assertTrue($bad->contains('Workflow not found.'), 'The refusal names the problem.');
        $this->assertFalse($bad->contains('Param classic task'), 'No silent fallback renders the classic board\'s tasks.');
        foreach ($this->classicFingerprints() as $marker) {
            $this->assertFalse($bad->contains($marker), 'No silent fallback: the classic board markup never renders under the scoped-looking URL (' . $marker . ').');
        }
    }

    public function test_zero_garbage_mixed_and_array_shapes_all_error_explicitly(): void
    {
        $admin = $this->adminSession();
        // One workflow exists, so the classic board renders the picker card
        // and the blank-shape assertion below can tell the two boards apart.
        $wf = $this->createWorkflow($admin, 'Shape flow');
        $this->addStatus($admin, $wf, 'TODO');
        // #50 re-cut: the workflow[] shapes are the multi-workflow board
        // pick. A junk ELEMENT refuses the whole request; a valid set
        // renders (the single-element form renders that plain board; the
        // grouped board's own pins live in KanbanGroupedBoardsTest).
        $shapes = [
            'zero' => '/?page=kanban&workflow=0',
            'garbage' => '/?page=kanban&workflow=abc',
            'mixed' => '/?page=kanban&workflow=1abc',
            'negative' => '/?page=kanban&workflow=-5',
            'junk array element' => '/?page=kanban&workflow[]=1&workflow[]=abc',
            'empty array element' => '/?page=kanban&workflow[]=&workflow[]=1',
        ];
        foreach ($shapes as $label => $url) {
            $bad = $admin->get($url);
            $this->assertSame(404, $bad->status, 'The ' . $label . ' workflow= shape is an explicit error, not a silent fallback.');
            $this->assertTrue($bad->contains('Workflow not found.'), 'The ' . $label . ' refusal names the problem.');
        }
        // A single-element digit array is a plain board pick - the same
        // board the scalar form renders (#50; the array is the multi
        // select's submit shape).
        $array = $admin->get('/?page=kanban&workflow[]=' . $wf);
        $this->assertSame(200, $array->status, 'A single-element digit array renders the board.');
        $this->assertTrue($array->contains('Kanban board · Shape flow'), 'The array pick renders exactly that workflow board.');
        // An empty VALUE requests no scope: the default board opens - the
        // first visible workflow (Delivery, the boot bootstrap's first picker
        // row), never the retired classic board (#50).
        $blank = $admin->get('/?page=kanban&workflow=');
        $this->assertSame(200, $blank->status, 'An empty workflow= value is no scope, the default board opens.');
        $this->assertTrue($blank->contains('Kanban board · Delivery'), 'The blank value opens the first workflow board (the deterministic default).');
        $this->assertTrue($blank->contains('Which workflow do you want to see?'), 'The picker still renders on the default board.');
        $this->assertFalse($blank->contains('All statuses (classic board)'), 'The retired classic entry never renders.');
    }

    public function test_an_unknown_id_keeps_the_explicit_404(): void
    {
        $admin = $this->adminSession();
        $missing = $admin->get('/?page=kanban&workflow=99999');
        $this->assertSame(404, $missing->status, 'An unknown id keeps the explicit error.');
        $this->assertTrue($missing->contains('Workflow not found.'), 'The refusal names the problem.');
        $this->assertFalse($missing->contains('Which workflow do you want to see?'), 'No silent fallback board.');
    }

    public function test_the_bare_kanban_request_loads_as_is_with_no_last_workflow_memory(): void
    {
        // #50 re-cut: the last-workflow remember/redirect is gone (round 2)
        // AND the bare landing opens the FIRST visible workflow's board - the
        // deterministic default (Delivery, the boot bootstrap's first picker
        // row). Two consecutive bare requests render exactly that board with
        // a 200 and never a redirect, and neither inherits the workflow a
        // previous visit picked (Memory flow was picked explicitly before).
        $admin = $this->adminSession();
        $generalWf = (int)TestServer::pdo()->query("SELECT id FROM workflows ORDER BY id LIMIT 1")->fetchColumn();
        $wf = $this->createWorkflow($admin, 'Memory flow');
        $todo = $this->addStatus($admin, $wf, 'TODO');
        $this->createScopedTask($admin, 'Memory scoped task', $wf, $todo);

        $first = $admin->get('/?page=kanban&workflow=' . $wf);
        $this->assertSame(200, $first->status, 'The explicit pick renders the picked board.');
        $this->assertTrue($first->contains('Kanban board · Memory flow'), 'The picked board is Memory flow\'s.');
        $scoped = $admin->get('/?page=kanban');
        $this->assertSame(200, $scoped->status, 'A bare request renders directly, no redirect.');
        $this->assertNull($scoped->header('Location'), 'No last-workflow redirect rewrites the bare kanban URL.');
        $this->assertTrue($scoped->contains('Kanban board · Delivery'), 'The bare landing opens the deterministic default board, not the previous pick.');
        $this->assertFalse($scoped->contains('Kanban board · Memory flow'), 'The bare board never silently inherits the previous visit\'s workflow.');
        $this->assertTrue($scoped->contains('Which workflow do you want to see?'), 'The picker still renders on the default board.');
        $again = $admin->get('/?page=kanban');
        $this->assertSame(200, $again->status, 'The second bare request also renders directly.');
        $this->assertNull($again->header('Location'), 'No remembered view replays a scoped URL.');
        $this->assertTrue($again->contains('Kanban board · Delivery'), 'The default board is deterministic - the same board every bare visit opens.');
        $this->assertFalse($again->contains('Memory scoped task'), 'The default board shows only its own workflow\'s tasks.');
        $this->assertSame($generalWf, (int)TestServer::pdo()->query("SELECT id FROM workflows ORDER BY id LIMIT 1")->fetchColumn(), 'The boot first workflow row stays put.');
    }

    public function test_a_board_pick_request_never_merges_the_remembered_filters(): void
    {
        // #270's rule on top of round 2: a board pick is an expressed
        // navigation - the #188 replay of the remembered filters must not
        // merge under it, while a genuinely bare request still replays them.
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Merge flow');
        $todo = $this->addStatus($admin, $wf, 'TODO');
        $scopedId = $this->createScopedTask($admin, 'Merge scoped task', $wf, $todo);
        $admin->createTask('Merge done task', ['status_id' => '3', 'workflow_id' => (int)TestServer::pdo()->query("SELECT id FROM workflows ORDER BY id LIMIT 1")->fetchColumn()]);

        // Arrange a remembered filter: only the DONE column (status 3).
        $admin->get('/?page=kanban&status[]=3');
        // The board pick must render its own board - the remembered status
        // filter stays out of it, so the workflow's TODO task is visible.
        $picked = $admin->get('/?page=kanban&workflow=' . $wf);
        $this->assertSame(200, $picked->status);
        $this->assertTrue($picked->contains('href="?page=task&id=' . $scopedId), 'The picked board renders its own task, unmerged with the remembered filter.');
        $this->assertFalse($picked->contains('Merge done task'), 'The remembered DONE-only filter did not merge under the picked board.');
        // The pick also never re-enters the stored view: the bare request
        // replays the remembered status filter on the DEFAULT board (#188
        // intact for the real filters), with no workflow remembered - the
        // done task lives on the General board, so the narrowed default
        // board shows its DONE column with that task.
        $bare = $admin->get('/?page=kanban');
        $this->assertSame(200, $bare->status);
        $this->assertTrue($bare->contains('Kanban board · Delivery'), 'The bare request opens the default board.');
        $this->assertFalse($bare->contains('data-status-id="1"'), 'The remembered DONE-only filter replays on the bare request.');
        $this->assertFalse($bare->contains('data-status-id="2"'), 'The replayed filter leaves only the DONE column.');
        $this->assertTrue($bare->contains('data-status-id="3"'), 'The replayed filter narrows the default board to DONE.');
        $this->assertTrue($bare->contains('Merge done task'), 'The replayed filter still renders the matching scoped task.');
    }

    public function test_every_picker_link_emits_the_id_form_of_the_workflow(): void
    {
        // Nothing refers to a workflow by name in any link path: the picker
        // links the workflow boards with the workflow=NN id form only.
        $admin = $this->adminSession();
        $wf = $this->createWorkflow($admin, 'Emitter flow');
        $this->addStatus($admin, $wf, 'TODO');

        $body = $admin->get('/?page=kanban')->body;
        if (preg_match_all('/page=kanban&amp;workflow=([^"&<]+)/', $body, $m)) {
            foreach ($m[1] as $value) {
                $this->assertMatchesRegularExpression('/^[0-9]+$/', $value, 'Every picker link emits the id form (got ' . $value . ').');
            }
        }
        $this->assertTrue((bool)preg_match('/page=kanban&amp;workflow=[0-9]+/', $body), 'The picker links the created workflow by id.');
        $this->assertDoesNotMatchRegularExpression('/page=kanban&amp;workflow=[^"&<0-9]/', $body, 'No picker link carries a name-form value.');
        $this->assertFalse($admin->get('/?page=kanban')->contains('All statuses (classic board)'), 'The retired classic board entry never renders in the picker (#50).');
    }
}
