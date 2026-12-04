<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #31 - attachment replace on task attachments: an upload whose file
 * name already exists on the task takes the existing row's place (one
 * current entry per name, the superseded stored file hard-deleted like a
 * delete does), the rule is the #38 delete rule - an administrator or the
 * existing attachment's uploader - the replacer becomes the current
 * uploader, and the task history records what was replaced and by whom.
 * A different name still appends a NEW attachment exactly as before.
 */
final class AttachmentReplaceTest extends E2eTestCase
{
    /** Creates the worker account through the real admin form and logs in as them. */
    private function regularUserSession(): AppSession
    {
        $admin = $this->adminSession();
        $admin->post('/?page=admin', [
            'action' => 'add_user',
            'username' => 'worker',
            'display_name' => 'Worker',
            'password' => 'WorkerPass1234',
            'role' => 'user',
        ]);
        return new AppSession('worker', 'WorkerPass1234');
    }

    /** Uploads payload under name onto the task as the given session. */
    private function upload(AppSession $who, int $taskId, string $name, string $payload)
    {
        $file = tempnam(sys_get_temp_dir(), 'replace-');
        file_put_contents($file, $payload);
        try {
            return $who->upload('/?page=task&id=' . $taskId, [
                'action' => 'upload',
                'task_id' => (string)$taskId,
            ], 'file', $file, $name, 'text/plain');
        } finally {
            unlink($file);
        }
    }

    public function test_a_same_name_upload_replaces_the_existing_attachment(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Replace round trip');
        $worker = $this->regularUserSession();

        $first = $this->upload($worker, $id, 'report.txt', 'version one payload');
        $this->assertSame(302, $first->status, 'The first upload stores normally.');
        $rowBefore = TestServer::pdo()->query('SELECT id,stored_name,file_size,user_id FROM attachments WHERE task_id=' . $id)->fetch();

        $second = $this->upload($admin, $id, 'report.txt', 'version two, longer payload');
        $this->assertSame(302, $second->status, 'A same-name upload by an administrator is accepted as a replace.');

        // One current entry per name: the row updated in place, not appended.
        $rows = TestServer::pdo()->query('SELECT id,stored_name,file_size,user_id FROM attachments WHERE task_id=' . $id)->fetchAll();
        $this->assertCount(1, $rows, 'No duplicate-name entry exists - the task keeps exactly one current report.txt.');
        $this->assertSame((int)$rowBefore['id'], (int)$rows[0]['id'], 'The row keeps its id - the download link keeps pointing at the current version.');
        $this->assertSame(strlen('version two, longer payload'), (int)$rows[0]['file_size'], 'The stored size is the new version\'s.');
        $this->assertNotSame($rowBefore['stored_name'], $rows[0]['stored_name'], 'The stored file token is the new upload\'s.');

        // The superseded stored file is hard-deleted, the old bytes are gone.
        $this->assertFalse(is_file(TestServer::docRoot() . '/uploads/' . $rowBefore['stored_name']), 'The superseded stored file does not survive the replace.');
        $this->assertTrue(is_file(TestServer::docRoot() . '/uploads/' . $rows[0]['stored_name']), 'The new version\'s stored file exists.');

        // The download serves the NEW content under the same id.
        $download = $admin->get('/?page=download&id=' . $rows[0]['id']);
        $this->assertSame('version two, longer payload', $download->body, 'The same download id serves the current version.');

        // Auditable: what was replaced, and by whom (the admin, not the original uploader).
        $page = $admin->taskPage($id);
        $this->assertTrue($page->contains('Attachment replaced'), 'The history records the replace event.');
        $this->assertTrue($page->contains('0.0 KB replaced by'), 'The history records the sizes - the old version replaced by the new one.');
        $this->assertTrue($page->contains('Administrator'), 'The acting user rides the history row.');
        $this->assertTrue($page->contains('Attachment replaced: the current version is now the new upload.'), 'The flash confirms the replace.');
    }

    public function test_replace_is_refused_for_a_non_owner_non_admin(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Replace permission');
        $this->upload($admin, $id, 'report.txt', 'admin owned payload');
        $rowBefore = TestServer::pdo()->query('SELECT stored_name,file_size,user_id FROM attachments WHERE task_id=' . $id)->fetch();

        $worker = $this->regularUserSession();
        $attempt = $this->upload($worker, $id, 'report.txt', 'worker smuggled payload');
        $this->assertSame(200, $attempt->status, 'A non-owner non-admin replace is refused in place, not redirected.');
        $this->assertTrue($attempt->contains('Only an administrator or the uploader of the existing file can replace it.'), 'The refusal names the rule.');

        $rowAfter = TestServer::pdo()->query('SELECT stored_name,file_size,user_id FROM attachments WHERE task_id=' . $id)->fetch();
        $this->assertSame($rowBefore['stored_name'], $rowAfter['stored_name'], 'The existing row is untouched.');
        $this->assertSame((int)$rowBefore['file_size'], (int)$rowAfter['file_size'], 'The stored size still belongs to the original upload.');
        $this->assertSame((int)$rowBefore['user_id'], (int)$rowAfter['user_id'], 'The uploader of record is unchanged.');
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM task_history WHERE task_id=' . $id . " AND event='Attachment replaced'")->fetchColumn(), 'No replace history row was written for a refused attempt.');
        $this->assertTrue(is_file(TestServer::docRoot() . '/uploads/' . $rowBefore['stored_name']), 'The refused upload deleted no stored file.');
    }

    public function test_the_uploader_can_replace_their_own_file(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Replace own file');
        $worker = $this->regularUserSession();

        $this->upload($worker, $id, 'report.txt', 'worker version one');
        $second = $this->upload($worker, $id, 'report.txt', 'worker version two is longer here');
        $this->assertSame(302, $second->status, 'The uploader replaces their own file without an administrator.');
        $this->assertCount(1, TestServer::pdo()->query('SELECT id FROM attachments WHERE task_id=' . $id)->fetchAll(), 'Still exactly one entry.');
        $this->assertTrue($this->adminSession()->taskPage($id)->contains('Worker'), 'The replacer is the current uploader of record.');
    }

    public function test_a_different_name_still_appends_a_new_attachment(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Different name appends');
        $this->upload($admin, $id, 'report.txt', 'first file');
        $second = $this->upload($admin, $id, 'notes.txt', 'second file');
        $this->assertSame(302, $second->status, 'A different name stores normally.');
        $this->assertSame(2, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM attachments WHERE task_id=' . $id)->fetchColumn(), 'Both attachments exist side by side.');
        $page = $admin->taskPage($id);
        $this->assertTrue($page->contains('report.txt'), 'The first entry still lists.');
        $this->assertTrue($page->contains('notes.txt'), 'The second entry lists.');
        $this->assertTrue($page->contains('Attachment uploaded.'), 'A plain upload confirms itself with a flash (#31 v2: the append path no longer redirects silently).');
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM task_history WHERE task_id=' . $id . " AND event='Attachment replaced'")->fetchColumn(), 'No replace event fired for a plain append.');
    }

    public function test_the_upload_form_announces_the_existing_names_for_the_confirm(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Confirm markup');
        $this->upload($admin, $id, 'report.txt', 'payload');
        $page = $admin->taskPage($id);
        $this->assertTrue($page->contains('data-tb-attach-names='), 'The upload form carries the existing names for the client-side confirm.');
        $this->assertTrue($page->contains('report.txt'), 'The existing name is among them.');
        $this->assertTrue($page->contains('Upload this file as its replacement?'), 'The confirm asks before a replacing POST goes out.');
        $this->assertTrue($page->contains('Uploading a file whose name already exists on this task replaces that attachment'), 'The help text documents the replace rule.');
    }
}
