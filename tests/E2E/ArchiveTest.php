<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * End-to-end coverage for the task archive (#12).
 *
 * Deleting a task now archives it first: archived tasks disappear from the task
 * list but stay viewable on an archive page where they can be restored or, by an
 * administrator or the creator, deleted permanently.
 */
final class ArchiveTest extends E2eTestCase
{
    private function archive(AppSession $session, int $taskId, string $return = ''): \TaskBoard\Tests\Support\HttpResponse
    {
        return $session->post('/?page=task&id=' . $taskId, array_filter([
            'action' => 'archive_task',
            'id' => (string)$taskId,
            'return' => $return,
        ], fn($v) => $v !== ''));
    }

    private function restore(AppSession $session, int $taskId): \TaskBoard\Tests\Support\HttpResponse
    {
        return $session->post('/?page=task&id=' . $taskId, ['action' => 'restore_task', 'id' => (string)$taskId]);
    }

    private function archivedAt(int $taskId): ?int
    {
        $v = TestServer::pdo()->query('SELECT archived_at FROM tasks WHERE id=' . $taskId)->fetchColumn();
        return ($v === false || $v === null) ? null : (int)$v;
    }

    private function createScheduledDoneTask(AppSession $admin, string $title, string $period): int
    {
        $id = $admin->createTask($title);
        $response = $admin->post('/?page=edit&id=' . $id, [
            'action' => 'save_task',
            'id' => (string)$id,
            'title' => $title,
            'description' => '',
            'status_id' => '3',
            'parent_id' => '',
            'schedule_period' => $period,
            'assignees' => [],
        ]);
        $this->assertSame(302, $response->status);
        return $id;
    }

    private function backdateTask(int $taskId, string $sqliteModifier): void
    {
        // #172 fix: bind a plain epoch integer instead of the dialect clock.
        // The MySQL branch wrote DATE_SUB(NOW(), ...) - a DATETIME - into the
        // epoch BIGINT column, which the driver stored as the number
        // 20261127... (a stamp far in the future, i.e. never overdue). The
        // assertions here never noticed because the cron skips archived tasks
        // regardless of age; the same integer bind as SchedulerTest keeps the
        // fixture honest for both dialects.
        TestServer::pdo()
            ->prepare('UPDATE tasks SET updated_at = ? WHERE id = ?')
            ->execute([time() - 7200, $taskId]);
    }

    public function test_archiving_hides_task_from_list_but_it_stays_viewable(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('To be archived');

        $response = $this->archive($admin, $id);
        $this->assertSame(302, $response->status);
        $this->assertStringContainsString('page=task&id=' . $id, (string)$response->header('location'));

        $list = $admin->get('/?');
        $this->assertFalse($list->contains('#' . $id . ' · To be archived'));
        $this->assertNotNull($this->archivedAt($id));

        $page = $admin->taskPage($id);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('To be archived'));
        $this->assertTrue($page->contains('Archived'));
        $this->assertTrue($page->contains('Restore task'));
        $this->assertFalse($page->contains('Edit task</a>'), 'An archived task must not offer the Edit button.');
    }

    public function test_archive_page_lists_archived_tasks_and_empty_state(): void
    {
        $admin = $this->adminSession();
        $empty = $admin->get('/?page=archive');
        $this->assertTrue($empty->contains('The archive is empty.'));

        $first = $admin->createTask('Archived one');
        $second = $admin->createTask('Archived two');
        $this->archive($admin, $first);
        $this->archive($admin, $second);

        $page = $admin->get('/?page=archive');
        $this->assertTrue($page->contains('2 archived tasks'));
        $this->assertTrue($page->contains('#' . $first . ' · Archived one'));
        $this->assertTrue($page->contains('#' . $second . ' · Archived two'));
        $this->assertTrue($page->contains('Restore'));
        $this->assertFalse($page->contains('The archive is empty.'));
    }

    public function test_restore_returns_task_to_the_list(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Restorable task');
        $this->archive($admin, $id);

        $response = $this->restore($admin, $id);
        $this->assertSame(302, $response->status);
        $this->assertStringContainsString('page=task&id=' . $id, (string)$response->header('location'));

        $page = $admin->taskPage($id);
        $this->assertTrue($page->contains('Task restored.'));
        $this->assertFalse($page->contains('>Archived</span>'));
        $this->assertNull($this->archivedAt($id));
        $this->assertTrue($admin->get('/?')->contains('#' . $id . ' · Restorable task'));
    }

    public function test_hard_delete_requires_archive_and_permissions(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Delete me later');

        // Hard delete on an active task must be refused: archive first.
        $refused = $admin->post('/?page=task&id=' . $id, ['action' => 'delete_task', 'id' => (string)$id, 'return' => '?page=archive']);
        $this->assertTrue($refused->contains('Archive the task before deleting it permanently.'));
        $this->assertSame('1', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM tasks WHERE id=' . $id)->fetchColumn());

        $this->archive($admin, $id);

        // A non-creator, non-admin user cannot hard delete it either.
        $admin->post('/?page=admin', [
            'action' => 'add_user',
            'username' => 'carol',
            'display_name' => 'Carol User',
            'password' => 'CarolPass12345',
            'role' => 'user',
        ]);
        $carol = new AppSession('carol', 'CarolPass12345');
        $denied = $carol->post('/?page=task&id=' . $id, ['action' => 'delete_task', 'id' => (string)$id, 'return' => '?page=archive']);
        $this->assertTrue($denied->contains('Only an administrator or task creator can delete this task.'));
        $this->assertSame('1', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM tasks WHERE id=' . $id)->fetchColumn());

        // Carol cannot archive somebody else's task either.
        $carolsView = $admin->createTask('Admins own task');
        $deniedArchive = $carol->post('/?page=task&id=' . $carolsView, ['action' => 'archive_task', 'id' => (string)$carolsView]);
        $this->assertTrue($deniedArchive->contains('Only an administrator or task creator can archive this task.'));

        // The creator deletes it permanently from the archive and stays there.
        $deleted = $admin->post('/?page=task&id=' . $id, ['action' => 'delete_task', 'id' => (string)$id, 'return' => '?page=archive']);
        $this->assertSame(302, $deleted->status);
        $this->assertSame('?page=archive', (string)$deleted->header('location'));
        $after = $admin->get('/?page=archive');
        $this->assertTrue($after->contains('Task deleted permanently.'));
        $this->assertSame('0', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM tasks WHERE id=' . $id)->fetchColumn());
        $this->assertSame('0', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM comments WHERE task_id=' . $id)->fetchColumn());
    }

    public function test_bulk_archive_moves_selected_tasks_to_the_archive(): void
    {
        $admin = $this->adminSession();
        $first = $admin->createTask('Bulk one');
        $second = $admin->createTask('Bulk two');
        $third = $admin->createTask('Stays visible');

        $response = $admin->post('/?', [
            'action' => 'bulk_archive_tasks',
            'return' => '?',
            'task_ids' => [(string)$first, (string)$second],
        ]);
        $this->assertSame(302, $response->status);
        $this->assertSame('?', (string)$response->header('location'));

        $list = $admin->get('/?');
        $this->assertTrue($list->contains('2 tasks archived.'));
        $this->assertFalse($list->contains('#' . $first . ' · Bulk one'));
        $this->assertFalse($list->contains('#' . $second . ' · Bulk two'));
        $this->assertTrue($list->contains('#' . $third . ' · Stays visible'));

        $archive = $admin->get('/?page=archive');
        $this->assertTrue($archive->contains('#' . $first . ' · Bulk one'));
        $this->assertTrue($archive->contains('#' . $second . ' · Bulk two'));
    }

    public function test_archived_tasks_are_excluded_from_picklists(): void
    {
        $admin = $this->adminSession();
        $parent = $admin->createTask('Archived parent');
        $child = $admin->createTask('Child task');
        $this->archive($admin, $parent);

        $newPage = $admin->get('/?page=new');
        $this->assertFalse($newPage->contains('#' . $parent . ' - Archived parent</option>'), 'Archived tasks must not be selectable as parent.');

        $taskPage = $admin->taskPage($child);
        $this->assertFalse($taskPage->contains('#' . $parent . ' - Archived parent</option>'), 'Archived tasks must not be selectable as relationship target.');
    }

    public function test_archived_task_cannot_be_edited_until_restored(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Read only once archived');
        $this->archive($admin, $id);

        $editPage = $admin->get('/?page=edit&id=' . $id);
        $this->assertTrue($editPage->contains('This task is archived'));
        $this->assertTrue($editPage->contains('Restore now'));
        $this->assertFalse($editPage->contains('name="title"'));

        // Restore directly from the edit page, then the form renders again.
        $restore = $admin->post('/?page=edit&id=' . $id, ['action' => 'restore_task', 'id' => (string)$id]);
        $this->assertSame(302, $restore->status);
        $editAgain = $admin->get('/?page=edit&id=' . $id);
        $this->assertTrue($editAgain->contains('name="title"'));
        $this->assertTrue($editAgain->contains('Read only once archived'));
    }

    public function test_scheduler_ignores_archived_scheduled_tasks(): void
    {
        $admin = $this->adminSession();
        $id = $this->createScheduledDoneTask($admin, 'Scheduled and archived', 'hourly');
        $this->backdateTask($id, '-2 hours');

        // Archived: the cron must not reopen it, not even though it is overdue.
        $this->archive($admin, $id);
        $cron = $admin->get('/?page=cronjob&token=tb-e2e-cron-token');
        $this->assertStringContainsStringIgnoringCase('nothing to reopen', $cron->body);
        $this->assertSame('3', (string)TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $id)->fetchColumn());
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM comments WHERE task_id=' . $id)->fetchColumn());

        // After restoring, the refreshed updated_at keeps it safe from the cron too.
        $this->restore($admin, $id);
        $cron = $admin->get('/?page=cronjob&token=tb-e2e-cron-token');
        $this->assertStringContainsStringIgnoringCase('nothing to reopen', $cron->body);
        $this->assertSame('3', (string)TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $id)->fetchColumn());
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM comments WHERE task_id=' . $id)->fetchColumn());
    }

    public function test_archiving_and_restoring_records_history(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('History check');
        $this->archive($admin, $id);
        $this->restore($admin, $id);

        $page = $admin->taskPage($id);
        $this->assertTrue($page->contains('Task restored'), 'The compact recent-activity line shows the last entry (#142).');
        $list = $admin->get('/?page=task_history&task=' . $id);
        $this->assertTrue($list->contains('Task archived'), 'The per-ticket history list carries the full trail (#142).');
        $this->assertTrue($list->contains('Task restored'));
        $events = TestServer::pdo()->query("SELECT event FROM task_history WHERE task_id={$id} ORDER BY id")->fetchAll();
        $this->assertContains('Task archived', array_column($events, 'event'));
        $this->assertContains('Task restored', array_column($events, 'event'));
    }

    public function test_archive_renders_the_bulk_delete_selection_wiring(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Selectable archived task');
        $this->archive($admin, $id);

        $page = $admin->get('/?page=archive');
        $this->assertTrue($page->contains('id="check-all-archive"'), 'The select-all header checkbox must render.');
        $this->assertTrue($page->contains('archive-row-check'), 'Every archived row carries a selection checkbox.');
        $this->assertTrue($page->contains('name="task_ids[]"'), 'The row checkboxes post task_ids[].');
        $this->assertTrue($page->contains('id="bulk-archive-btn" disabled'), 'Delete selected renders disabled until a row is picked.');
        $this->assertTrue($page->contains('id="bulk-archive-count"'), 'The selected-count badge renders.');
        $this->assertTrue($page->contains('value="bulk_delete_tasks"'), 'The bulk form targets the bulk delete handler.');
        $this->assertTrue($page->contains('data-confirm="Delete all selected archived tasks permanently? This cannot be undone."'), 'The bulk delete asks for confirmation before it fires (#138 moved the ask onto the button - one form, two actions, per-button confirm).');
        $this->assertTrue($page->contains('event.submitter&&event.submitter.dataset.confirm'), 'The form reads the clicked button\'s confirm text, so Restore selected fires without a dialog.');
        $this->assertTrue($page->contains('btn.disabled=n===0'), 'The wiring keeps Delete selected disabled while nothing is picked.');
    }

    public function test_bulk_delete_removes_selected_tasks_with_full_cascade(): void
    {
        $admin = $this->adminSession();
        $first = $admin->createTask('Bulk gone one');
        $second = $admin->createTask('Bulk gone two');
        $keeper = $admin->createTask('Bulk keeper');
        $this->archive($admin, $first);
        $this->archive($admin, $second);
        $this->archive($admin, $keeper);

        // A comment, a history row and a real uploaded attachment ride the
        // first task, so the cascade and the uploads/ sweep have something to
        // prove themselves against.
        $commented = $admin->post('/?page=task&id=' . $first, ['action' => 'comment', 'task_id' => (string)$first, 'body' => 'Gone with the task']);
        $this->assertSame(302, $commented->status);
        $file = tempnam(sys_get_temp_dir(), 'tb49');
        file_put_contents($file, 'bulk delete sweep evidence');
        $uploaded = $admin->upload('/?page=task&id=' . $first, ['action' => 'upload', 'task_id' => (string)$first], 'file', $file, 'sweep.txt', 'text/plain');
        $this->assertSame(302, $uploaded->status);
        $storedName = (string)TestServer::pdo()->query('SELECT stored_name FROM attachments WHERE task_id=' . $first)->fetchColumn();
        $this->assertNotSame('', $storedName);
        $this->assertFileExists(TestServer::docRoot() . '/uploads/' . $storedName);

        $response = $admin->post('/?page=archive', [
            'action' => 'bulk_delete_tasks',
            'return' => '?page=archive',
            'task_ids' => [(string)$first, (string)$second],
        ]);
        $this->assertSame(302, $response->status);
        $this->assertSame('?page=archive', (string)$response->header('location'));

        $after = $admin->get('/?page=archive');
        $this->assertTrue($after->contains('2 tasks deleted permanently.'));
        $this->assertTrue($after->contains('1 archived task'), 'The counter refreshes after the delete.');
        $this->assertTrue($after->contains('#' . $keeper . ' · Bulk keeper'), 'Unticked rows survive.');
        $this->assertFalse($after->contains('#' . $first . ' · Bulk gone one'));
        $this->assertFalse($after->contains('#' . $second . ' · Bulk gone two'));
        $this->assertSame('0', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM tasks WHERE id IN (' . $first . ',' . $second . ')')->fetchColumn());
        $this->assertSame('0', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM comments WHERE task_id IN (' . $first . ',' . $second . ')')->fetchColumn(), 'Comments cascade away with the task.');
        $this->assertSame('0', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM task_history WHERE task_id IN (' . $first . ',' . $second . ')')->fetchColumn(), 'History cascades away with the task.');
        $this->assertSame('0', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM attachments WHERE task_id IN (' . $first . ',' . $second . ')')->fetchColumn(), 'Attachment rows cascade away with the task.');
        $this->assertFileDoesNotExist(TestServer::docRoot() . '/uploads/' . $storedName, 'The attachment file is swept from uploads/.');
    }

    public function test_select_all_then_delete_leaves_an_empty_archive(): void
    {
        $admin = $this->adminSession();
        $ids = [];
        foreach (['Select all one', 'Select all two', 'Select all three'] as $title) {
            $id = $admin->createTask($title);
            $this->archive($admin, $id);
            $ids[] = $id;
        }

        $page = $admin->get('/?page=archive');
        $this->assertTrue($page->contains('3 archived tasks'));
        foreach ($ids as $id) {
            $this->assertTrue($page->contains('archive-row-check" name="task_ids[]" value="' . $id . '"'), 'Row #' . $id . ' offers its checkbox.');
        }

        // The select-all path posts every id the header checkbox ticked.
        $response = $admin->post('/?page=archive', [
            'action' => 'bulk_delete_tasks',
            'return' => '?page=archive',
            'task_ids' => array_map('strval', $ids),
        ]);
        $this->assertSame(302, $response->status);

        $after = $admin->get('/?page=archive');
        $this->assertTrue($after->contains('3 tasks deleted permanently.'));
        $this->assertTrue($after->contains('The archive is empty.'), 'The empty state renders after the whole archive is deleted.');
        $this->assertSame('0', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM tasks WHERE archived_at IS NOT NULL')->fetchColumn());
    }

    public function test_bulk_delete_skips_foreign_tasks_and_names_ignored_active_ids(): void
    {
        $admin = $this->adminSession();
        $foreign = $admin->createTask('Admin owns this archived task');
        $this->archive($admin, $foreign);
        $active = $admin->createTask('Still active task');

        $admin->post('/?page=admin', [
            'action' => 'add_user',
            'username' => 'dora',
            'display_name' => 'Dora User',
            'password' => 'DoraPass123456',
            'role' => 'user',
        ]);
        $dora = new AppSession('dora', 'DoraPass123456');

        // A forged selection: the archived foreign task (permission skip), an
        // active id and an unknown id (both ignored, never reported deleted).
        $response = $dora->post('/?page=archive', [
            'action' => 'bulk_delete_tasks',
            'return' => '?page=archive',
            'task_ids' => [(string)$foreign, (string)$active, '999999'],
        ]);
        $this->assertSame(302, $response->status);

        $herView = $dora->get('/?page=archive');
        $this->assertTrue($herView->contains('0 tasks deleted permanently.'));
        $this->assertTrue($herView->contains('1 skipped: only administrators or the task creator can delete a task.'), 'The permission refusal stays loud.');
        $this->assertTrue($herView->contains('2 ignored: archive the task before deleting it permanently.'), 'Active and unknown ids are named, never silently swallowed.');
        $this->assertSame('1', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM tasks WHERE id=' . $foreign)->fetchColumn());
        $this->assertSame('1', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM tasks WHERE id=' . $active)->fetchColumn());

        // The creator still deletes the same archived task through the bulk path.
        $ownerDelete = $admin->post('/?page=archive', [
            'action' => 'bulk_delete_tasks',
            'return' => '?page=archive',
            'task_ids' => [(string)$foreign],
        ]);
        $this->assertSame(302, $ownerDelete->status);
        $this->assertTrue($admin->get('/?page=archive')->contains('1 task deleted permanently.'));
        $this->assertSame('0', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM tasks WHERE id=' . $foreign)->fetchColumn());
    }

    public function test_empty_bulk_delete_is_rejected(): void
    {
        $admin = $this->adminSession();
        $response = $admin->post('/?page=archive', ['action' => 'bulk_delete_tasks', 'task_ids' => []]);
        $this->assertTrue($response->contains('Select at least one archived task to delete.'));
    }

    public function test_archive_markup_has_no_nested_forms(): void
    {
        // #49 v2: the v1 markup wrapped the whole card - and with it every
        // row's Restore and Delete forms - inside the bulk form. The HTML5
        // tree builder ignores a <form> start tag while a form is open and
        // hands the first inner </form> to the OPEN form, so the row forms
        // re-owned the selection controls and the Delete selected button
        // fired restore_task on the last row (UAT repro: tick 1+2 of
        // [1,2,3] -> #3 restored, redirect to its task page). The whole
        // archive page must parse with zero nested-form events, whatever
        // the archive holds.
        $admin = $this->adminSession();
        $this->archive($admin, $admin->createTask('Nested form probe'));

        $page = $admin->get('/?page=archive');
        $this->assertTrue((bool)preg_match_all('/<form\b[^>]*>|<\/form\s*>/i', $page->body, $tokens), 'The archive page renders forms.');
        $depth = 0;
        foreach ($tokens[0] as $token) {
            if ($token[1] === '/') {
                $depth = max(0, $depth - 1);
                continue;
            }
            $this->assertSame(0, $depth, 'A <form> opened inside another <form>: the parser re-owns the following controls - the exact #49 v1 bug.');
            $depth = 1;
        }
        $this->assertSame(0, $depth, 'Unbalanced <form> tags on the archive page.');
    }

    public function test_archive_bulk_form_owns_the_button_and_nothing_else(): void
    {
        // #49 v2: the selection checkboxes stay in the table but are tied to
        // the bulk form by the form= attribute; the bulk form itself lives in
        // the pagination trailing slot and wraps only its button. A DOM click
        // on Delete selected therefore posts bulk_delete_tasks with exactly
        // the ticked ids - not the last row's restore_task - while the row
        // Restore/Delete forms remain siblings of the bulk form.
        $admin = $this->adminSession();
        $id = $admin->createTask('Form-associated probe');
        $this->archive($admin, $id);

        $page = $admin->get('/?page=archive');
        $this->assertTrue($page->contains('name="task_ids[]" value="' . $id . '" form="bulk-archive-form"'), 'The row checkbox is form-associated with the bulk form by the form= attribute.');
        $start = strpos($page->body, '<form method="post" id="bulk-archive-form"');
        $this->assertNotFalse($start, 'The bulk form renders on the archive page.');
        $openTagEnd = strpos($page->body, '>', $start);
        $this->assertNotFalse($openTagEnd, 'The bulk form opening tag closes.');
        $end = strpos($page->body, '</form>', $openTagEnd);
        $this->assertNotFalse($end, 'The bulk form closes.');
        $block = substr($page->body, $openTagEnd + 1, $end - $openTagEnd - 1);
        $this->assertStringNotContainsString('<form', $block, 'No form nests inside the bulk form - that nesting was the #49 v1 bug.');
        $this->assertStringNotContainsString('value="restore_task"', $block, 'The single-row restore action never rides the bulk form (#138 adds the bulk_restore_tasks button, which is a different action).');
        $this->assertStringNotContainsString('delete_task\'', $block, 'The single-row delete action never rides the bulk form.');
        $this->assertStringNotContainsString('archive-row-check', $block, 'The row checkboxes are not children of the bulk form element - the form= association carries them instead.');
        $this->assertTrue($page->contains('value="bulk_delete_tasks"'), 'The bulk form still posts the bulk delete action.');
        $this->assertTrue($page->contains('value="bulk_restore_tasks"'), 'The bulk form posts the bulk restore action too (#138).');
        $this->assertTrue($page->contains('data-confirm="Delete all selected archived tasks permanently? This cannot be undone."'), 'The bulk delete still asks for confirmation before it fires (#138: per-button data-confirm).');
        $this->assertTrue($page->contains('id="bulk-archive-btn" disabled'), 'Delete selected still renders disabled until a row is picked.');
    }

    // ---- #138: the archive's bulk restore ------------------------------------

    public function test_archive_renders_the_bulk_restore_selection_wiring(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Restorable selection probe');
        $this->archive($admin, $id);

        $page = $admin->get('/?page=archive');
        $this->assertTrue($page->contains('value="bulk_restore_tasks" id="bulk-restore-btn" disabled'), 'Restore selected renders next to Delete selected and starts disabled.');
        $this->assertTrue($page->contains('Restore selected (<span id="bulk-restore-count">0</span>)'), 'The restore button carries its own selected-count badge.');
        $this->assertTrue($page->contains("getElementById('bulk-restore-btn');if(moveBtn)moveBtn.disabled=n===0;"), 'The shared wiring keeps Restore selected disabled while nothing is picked.');
        $this->assertTrue($page->contains("getElementById('bulk-restore-count');if(moveCnt)moveCnt.textContent=String(n);"), 'The restore count badge mirrors the picked rows.');
        $this->assertTrue($page->contains('Restore selected to bring several back at once'), 'The page intro names the bulk restore.');
    }

    public function test_bulk_restore_returns_selected_tasks_to_the_list(): void
    {
        $admin = $this->adminSession();
        $first = $admin->createTask('Bulk back one');
        $second = $admin->createTask('Bulk back two');
        $staysArchived = $admin->createTask('Stays archived');
        $this->archive($admin, $first);
        $this->archive($admin, $second);
        $this->archive($admin, $staysArchived);

        $response = $admin->post('/?page=archive', [
            'action' => 'bulk_restore_tasks',
            'return' => '?page=archive',
            'task_ids' => [(string)$first, (string)$second],
        ]);
        $this->assertSame(302, $response->status);
        $this->assertSame('?page=archive', (string)$response->header('location'));

        $after = $admin->get('/?page=archive');
        $this->assertTrue($after->contains('2 tasks restored.'), 'The flash names the restored count.');
        $this->assertTrue($after->contains('1 archived task'), 'The archive counter refreshes after the restore.');
        $this->assertFalse($after->contains('#' . $first . ' · Bulk back one'), 'Restored rows leave the archive list.');
        $this->assertFalse($after->contains('#' . $second . ' · Bulk back two'));
        $this->assertTrue($after->contains('#' . $staysArchived . ' · Stays archived'), 'Unticked rows stay archived.');

        $list = $admin->get('/?');
        $this->assertTrue($list->contains('#' . $first . ' · Bulk back one'), 'Restored tasks are back on the task list.');
        $this->assertTrue($list->contains('#' . $second . ' · Bulk back two'));
        $this->assertNull($this->archivedAt($first), 'The restored task holds no archived stamp.');
        $this->assertNull($this->archivedAt($second));
        $this->assertNotNull($this->archivedAt($staysArchived));
    }

    public function test_bulk_restore_writes_one_history_row_per_task(): void
    {
        $admin = $this->adminSession();
        $first = $admin->createTask('Bulk history one');
        $second = $admin->createTask('Bulk history two');
        $this->archive($admin, $first);
        $this->archive($admin, $second);

        $response = $admin->post('/?page=archive', [
            'action' => 'bulk_restore_tasks',
            'return' => '?page=archive',
            'task_ids' => [(string)$first, (string)$second],
        ]);
        $this->assertSame(302, $response->status);
        foreach ([$first, $second] as $id) {
            $events = TestServer::pdo()->query("SELECT event FROM task_history WHERE task_id={$id} ORDER BY id")->fetchAll();
            $this->assertContains('Task restored', array_column($events, 'event'), 'Task #' . $id . ' carries its own restored history row.');
        }
    }

    public function test_bulk_restore_ignores_active_and_unknown_ids(): void
    {
        $admin = $this->adminSession();
        $archived = $admin->createTask('Bulk restore archived');
        $this->archive($admin, $archived);
        $active = $admin->createTask('Bulk restore still active');

        // A forged selection: the live id and an unknown id are ignored, never
        // reported restored - the single restore never offered them either.
        $response = $admin->post('/?page=archive', [
            'action' => 'bulk_restore_tasks',
            'return' => '?page=archive',
            'task_ids' => [(string)$archived, (string)$active, '999999'],
        ]);
        $this->assertSame(302, $response->status);

        $after = $admin->get('/?page=archive');
        $this->assertTrue($after->contains('1 task restored.'), 'Only the archived row counts as restored.');
        $this->assertTrue($after->contains('2 ignored: only archived tasks can be restored.'), 'Active and unknown ids are named, never silently swallowed.');
        $this->assertNull($this->archivedAt($active), 'A live task is untouched by the restore sweep.');
        $this->assertSame('1', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM tasks WHERE id=' . $archived)->fetchColumn(), 'The restored task still exists - restore never deletes.');
        $this->assertSame('1', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM tasks WHERE id=' . $active)->fetchColumn());
    }

    public function test_bulk_restore_skipped_by_forged_ids_only_once_each(): void
    {
        // Duplicate ids in a hand-crafted POST collapse to one restore: the
        // selection dedupes before the sweep, so a repeated id cannot double
        // the count.
        $admin = $this->adminSession();
        $id = $admin->createTask('Bulk restore dedupe');
        $this->archive($admin, $id);

        $response = $admin->post('/?page=archive', [
            'action' => 'bulk_restore_tasks',
            'return' => '?page=archive',
            'task_ids' => [(string)$id, (string)$id],
        ]);
        $this->assertSame(302, $response->status);
        $this->assertTrue($admin->get('/?page=archive')->contains('1 task restored.'), 'A duplicated id restores once.');
    }

    public function test_empty_bulk_restore_is_rejected(): void
    {
        $admin = $this->adminSession();
        $response = $admin->post('/?page=archive', ['action' => 'bulk_restore_tasks', 'task_ids' => []]);
        $this->assertTrue($response->contains('Select at least one archived task to restore.'));
    }
}
