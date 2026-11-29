<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #8: statuses are editable and deletable. Task #42 moved the editor
 * from the single Administration page to its own Task statuses page
 * (?page=statuses) and added the per-status colour — this suite keeps pinning
 * the edit/delete/validate behaviour, now against the new page.
 */
final class StatusAdminTest extends E2eTestCase
{
    /** Adds a status through the real Task statuses form and returns its id. */
    private function addStatus(AppSession $admin, string $name, bool $done = false): int
    {
        $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => $name] + ($done ? ['is_done' => '1'] : []));
        $q = TestServer::pdo()->prepare('SELECT id FROM statuses WHERE name=?');
        $q->execute([$name]);
        $id = $q->fetchColumn();
        $q->closeCursor(); // release the read lock before the next app write
        $this->assertNotFalse($id, 'Status ' . $name . ' should exist after add_status');
        return (int)$id;
    }

    private function statusName(int $id): ?string
    {
        $q = TestServer::pdo()->prepare('SELECT name FROM statuses WHERE id=?');
        $q->execute([$id]);
        $name = $q->fetchColumn() ?: null;
        $q->closeCursor();
        return $name;
    }

    private function isDone(int $id): int
    {
        $q = TestServer::pdo()->prepare('SELECT is_done FROM statuses WHERE id=?');
        $q->execute([$id]);
        $done = (int)$q->fetchColumn();
        $q->closeCursor();
        return $done;
    }

    public function test_statuses_page_offers_edit_and_delete_for_every_status(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=statuses');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('action" value="edit_status"'));
        $this->assertTrue($page->contains('action" value="delete_status"'));
        foreach (['TODO', 'IN PROGRESS', 'DONE'] as $name) {
            $this->assertTrue($page->contains('value="' . $name . '"'));
        }
        $this->assertFalse($page->contains('cannot currently be renamed or deleted'));
    }

    public function test_admin_can_rename_a_status(): void
    {
        $admin = $this->adminSession();
        $id = $this->addStatus($admin, 'BLOCKED');

        $response = $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$id,
            'name' => 'STOPPED', 'sort_order' => '4',
        ]);
        $this->assertSame(302, $response->status);

        $page = $admin->get('/?page=statuses');
        $this->assertTrue($page->contains('Status updated.'));
        $this->assertTrue($page->contains('STOPPED'));
        $this->assertFalse($page->contains('BLOCKED'));
        $this->assertSame('STOPPED', $this->statusName($id));
    }

    public function test_renamed_status_keeps_its_tasks(): void
    {
        $admin = $this->adminSession();
        $id = $this->addStatus($admin, 'BLOCKED');
        $taskId = $admin->createTask('Rename survivor', ['status_id' => (string)$id]);

        $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$id,
            'name' => 'STOPPED', 'sort_order' => '4',
        ]);

        $this->assertTrue($admin->taskPage($taskId)->contains('STOPPED'));
        $editForm = $admin->get('/?page=edit&id=' . $taskId);
        $this->assertTrue($editForm->contains('STOPPED'));
    }

    public function test_duplicate_status_names_are_rejected(): void
    {
        $admin = $this->adminSession();
        $id = $this->addStatus($admin, 'BLOCKED');

        $response = $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$id,
            'name' => 'DONE', 'sort_order' => '4',
        ]);
        $this->assertSame(200, $response->status);
        $this->assertTrue($response->contains('A status with this name already exists.'));
        $this->assertSame('BLOCKED', $this->statusName($id));

        // Keeping its own name while editing must not count as a duplicate.
        $response = $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$id,
            'name' => 'BLOCKED', 'sort_order' => '7',
        ]);
        $this->assertSame(302, $response->status);
        $q = TestServer::pdo()->prepare('SELECT sort_order FROM statuses WHERE id=?');
        $q->execute([$id]);
        $this->assertSame('7', (string)$q->fetchColumn());
    }

    public function test_empty_and_too_long_status_names_are_rejected(): void
    {
        $admin = $this->adminSession();
        $id = $this->addStatus($admin, 'BLOCKED');

        $empty = $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$id, 'name' => '   ', 'sort_order' => '4',
        ]);
        $this->assertSame(200, $empty->status);
        $this->assertTrue($empty->contains('Status name is required.'));

        $tooLong = $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$id,
            'name' => str_repeat('x', 41), 'sort_order' => '4',
        ]);
        $this->assertSame(200, $tooLong->status);
        $this->assertTrue($tooLong->contains('Status name must be 40 characters or fewer.'));
        $this->assertSame('BLOCKED', $this->statusName($id));
    }

    public function test_completion_flag_can_be_toggled(): void
    {
        $admin = $this->adminSession();
        $id = $this->addStatus($admin, 'SHIPPED', true);
        $this->assertSame(1, $this->isDone($id));

        // Unmark: post without the is_done checkbox.
        $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$id,
            'name' => 'SHIPPED', 'sort_order' => '4',
        ]);
        $this->assertSame(0, $this->isDone($id));

        // Mark again.
        $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$id,
            'name' => 'SHIPPED', 'sort_order' => '4', 'is_done' => '1',
        ]);
        $this->assertSame(1, $this->isDone($id));
        $this->assertTrue($admin->get('/?page=statuses')->contains('Status updated.'));
    }

    public function test_sort_order_controls_the_display_order(): void
    {
        $admin = $this->adminSession();
        $inProgressId = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='IN PROGRESS'")->fetchColumn();

        $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => (string)$inProgressId,
            'name' => 'IN PROGRESS', 'sort_order' => '0',
        ]);

        $newTaskPage = $admin->get('/?page=new');
        $this->assertSame(200, $newTaskPage->status);
        $this->assertTrue(
            (bool)preg_match('/name="status_id"[^>]*><option value="\d+"[^>]*>IN PROGRESS</', $newTaskPage->body),
            'IN PROGRESS (sort_order 0) should be the first status option'
        );
    }

    public function test_status_used_by_tasks_cannot_be_deleted(): void
    {
        $admin = $this->adminSession();
        $id = $this->addStatus($admin, 'BLOCKED');
        $taskId = $admin->createTask('Still blocked', ['status_id' => (string)$id]);

        $response = $admin->post('/?page=statuses', ['action' => 'delete_status', 'id' => (string)$id]);
        $this->assertSame(200, $response->status);
        // Quotes are HTML-escaped in the rendered alert.
        $this->assertTrue($response->contains('&#039;BLOCKED&#039;: 1 task still uses this status.'));
        $this->assertSame('BLOCKED', $this->statusName($id));
        $this->assertTrue($admin->taskPage($taskId)->contains('Still blocked'));
    }

    public function test_unused_status_can_be_deleted(): void
    {
        $admin = $this->adminSession();
        $id = $this->addStatus($admin, 'BLOCKED');

        $response = $admin->post('/?page=statuses', ['action' => 'delete_status', 'id' => (string)$id]);
        $this->assertSame(302, $response->status);

        $page = $admin->get('/?page=statuses');
        $this->assertTrue($page->contains('Status deleted.'));
        $this->assertFalse($page->contains('BLOCKED'));
        $this->assertNull($this->statusName($id));
    }

    public function test_last_remaining_status_cannot_be_deleted(): void
    {
        $admin = $this->adminSession();
        $ids = [];
        foreach (['DONE', 'IN PROGRESS'] as $name) {
            $q = TestServer::pdo()->prepare('SELECT id FROM statuses WHERE name=?');
            $q->execute([$name]);
            $ids[$name] = (int)$q->fetchColumn();
            $q->closeCursor();
        }

        $this->assertSame(302, $admin->post('/?page=statuses', ['action' => 'delete_status', 'id' => (string)$ids['DONE']])->status);
        $this->assertSame(302, $admin->post('/?page=statuses', ['action' => 'delete_status', 'id' => (string)$ids['IN PROGRESS']])->status);

        $q = TestServer::pdo()->query("SELECT id FROM statuses WHERE name='TODO'");
        $todoId = (int)$q->fetchColumn();
        $q->closeCursor();
        $response = $admin->post('/?page=statuses', ['action' => 'delete_status', 'id' => (string)$todoId]);
        $this->assertSame(200, $response->status);
        $this->assertTrue($response->contains('at least one status must remain.'));
        $this->assertSame('TODO', $this->statusName($todoId));

        // The board stays usable with the one remaining status.
        $taskId = $admin->createTask('Last status works');
        $this->assertTrue($admin->taskPage($taskId)->contains('TODO'));
    }

    public function test_deleting_an_unknown_status_is_an_error(): void
    {
        $admin = $this->adminSession();
        $response = $admin->post('/?page=statuses', ['action' => 'delete_status', 'id' => '999']);
        $this->assertSame(200, $response->status);
        $this->assertTrue($response->contains('Status not found.'));
    }

    public function test_regular_users_cannot_edit_or_delete_statuses(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=statuses', [
            'action' => 'add_user',
            'username' => 'carl', 'display_name' => 'Carl User',
            'password' => 'CarlPass123456', 'role' => 'user',
        ]);
        $carl = new AppSession('carl', 'CarlPass123456');

        $carl->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => '1', 'name' => 'HACKED', 'sort_order' => '0',
        ]);
        $carl->post('/?page=statuses', ['action' => 'delete_status', 'id' => '1']);

        $this->assertSame('TODO', $this->statusName(1));
        $this->assertSame(
            3,
            (int)TestServer::pdo()->query('SELECT COUNT(*) FROM statuses')->fetchColumn()
        );
    }

    public function test_the_kanban_board_links_the_admin_to_the_task_statuses_page(): void
    {
        // #186: the Kanban header carries a button straight to the status
        // editor. The editor is admin-only (403 to everyone else), so the
        // button renders for administrators only - a regular user gets the
        // same header without a link that would only land on a 403.
        $admin = $this->adminSession();
        $admin->createTask('Kanban statuses button task');

        $board = $admin->get('/?page=kanban');
        $this->assertSame(200, $board->status);
        $this->assertTrue($board->contains('<a class="btn btn-outline-secondary" href="?page=statuses">Task statuses</a>'), 'The Kanban header must link the admin to the Task statuses page.');

        $admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => 'dora', 'display_name' => 'Dora User',
            'password' => 'DoraPass123456', 'role' => 'user',
        ]);
        $dora = new AppSession('dora', 'DoraPass123456');
        $userBoard = $dora->get('/?page=kanban');
        $this->assertSame(200, $userBoard->status);
        $this->assertFalse($userBoard->contains('href="?page=statuses"'), 'Non-admins must not see a link to the admin-only statuses page.');
    }

    // ── status instructions (#218) ──

    private function statusRow(int $id): array
    {
        $q = TestServer::pdo()->prepare('SELECT name, instructions FROM statuses WHERE id=?');
        $q->execute([$id]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);
        $q->closeCursor();
        $this->assertNotFalse($row, 'Status ' . $id . ' should exist.');
        return $row;
    }

    public function test_a_status_can_be_created_with_instructions(): void
    {
        $admin = $this->adminSession();

        // The create form renders the instructions field (#218).
        $page = $admin->get('/?page=statuses');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('name="instructions" id="new-status-instructions"'), 'The create form carries the instructions field.');

        // Creating with instructions stores them.
        $admin->post('/?page=statuses', [
            'action' => 'add_status',
            'name' => 'In review',
            'instructions' => "Two peers review the diff.\nBoth must approve.",
        ]);
        $row = $this->statusRow((int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='In review'")->fetchColumn());
        $this->assertSame("Two peers review the diff.\nBoth must approve.", $row['instructions'], 'The instructions store with line breaks kept.');

        // Creating without the field keeps the column empty (the plain look).
        $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => 'Plain status']);
        $row = $this->statusRow((int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Plain status'")->fetchColumn());
        $this->assertSame('', (string)$row['instructions'], 'No instructions field means no stored text.');
    }

    public function test_the_status_edit_page_renders_and_saves_the_instructions(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => 'Docs pass', 'instructions' => 'Update the README first.']);
        $id = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Docs pass'")->fetchColumn();

        // The Edit Workflow page's Edit button lands here (the href shape is
        // pinned on the workflow page; this page is its target).
        $page = $admin->get('/?page=status_edit&id=' . $id);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('name="action" value="edit_status"'), 'The page saves through the shared edit_status action.');
        $this->assertTrue($page->contains('id="status-edit-instructions"'), 'The page renders the instructions textarea.');
        $this->assertTrue($page->contains('Update the README first.'), 'The stored instructions render back into the textarea.');
        $this->assertTrue($page->contains('id="status-edit-name"'), 'The page carries the name field.');
        $this->assertTrue($page->contains('id="status-edit-sort"'), 'The page carries the display order field.');
        $this->assertTrue($page->contains('id="status-edit-color"'), 'The page carries the colour field.');
        $this->assertTrue($page->contains('id="status-edit-done"'), 'The page carries the completion flag.');

        // Saving rewrites the instructions and the other fields in one POST.
        $save = $admin->post('/?page=status_edit&id=' . $id, [
            'action' => 'edit_status',
            'id' => (string)$id,
            'name' => 'Docs pass v2',
            'sort_order' => '2',
            'color' => '#198754',
            'instructions' => 'Update the README and the changelog.',
        ]);
        $this->assertSame(302, $save->status, 'A valid save redirects back to the statuses page.');
        $row = $this->statusRow($id);
        $this->assertSame('Docs pass v2', $row['name']);
        $this->assertSame('Update the README and the changelog.', $row['instructions']);

        // An explicitly emptied textarea clears the stored text.
        $admin->post('/?page=status_edit&id=' . $id, [
            'action' => 'edit_status',
            'id' => (string)$id,
            'name' => 'Docs pass v2',
            'sort_order' => '2',
            'color_default' => '1',
            'instructions' => '',
        ]);
        $this->assertSame('', (string)$this->statusRow($id)['instructions'], 'An empty save clears the instructions.');
    }

    public function test_the_inline_row_save_never_wipes_the_instructions(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => 'Handoff', 'instructions' => 'Leave a handoff note on the task.']);
        $id = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='Handoff'")->fetchColumn();

        // The statuses page's inline row form posts name/order/colour/done but
        // never the instructions field - that save must keep the stored text.
        $admin->post('/?page=statuses', [
            'action' => 'edit_status',
            'id' => (string)$id,
            'name' => 'Handoff v2',
            'sort_order' => '1',
        ]);
        $row = $this->statusRow($id);
        $this->assertSame('Handoff v2', $row['name'], 'The inline save still updates the carried fields.');
        $this->assertSame('Leave a handoff note on the task.', $row['instructions'], 'The inline save must not touch the instructions.');
    }

    public function test_the_status_edit_page_is_admin_only_and_404s_on_unknown_ids(): void
    {
        $admin = $this->adminSession();
        $this->admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => 'dora', 'display_name' => 'Dora User',
            'password' => 'DoraPass123456', 'role' => 'user',
        ]);
        $dora = new AppSession('dora', 'DoraPass123456');

        $this->assertSame(403, $dora->get('/?page=status_edit&id=1')->status, 'A non-admin gets the 403 the other dedicated admin pages answer.');
        $this->assertSame(404, $admin->get('/?page=status_edit&id=999')->status, 'An unknown status is a 404, not a form.');
    }
}
