<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;
use PDO;

/**
 * Task #90 - the same-name upload DENIAL on task attachments (the #31
 * replace contract retired): an upload whose file name already exists on
 * the task is refused before a byte is stored, no matter WHO uploads it -
 * the owner, an administrator, a stranger (the #83-class guard, owner
 * included). The refusal names the colliding file and the next free -vN
 * name (report.txt exists -> report-v1.txt, then -v2, ...), the previous
 * file stays exactly as it is, and nothing is written anywhere. A DIFFERENT
 * name still appends a NEW attachment exactly as before - including the
 * -v1 suffixed name the refusal proposes.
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

    public function test_a_same_name_upload_is_denied_even_for_an_administrator(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Denial round trip');
        $worker = $this->regularUserSession();

        $first = $this->upload($worker, $id, 'report.txt', 'version one payload');
        $this->assertSame(302, $first->status, 'The first upload stores normally.');
        $rowBefore = TestServer::pdo()->query('SELECT id,stored_name,file_size,user_id FROM attachments WHERE task_id=' . $id)->fetch();

        // The same name from an ADMINISTRATOR: denied - the #31/#83
        // owner-scoped replace is retired, nobody replaces any more.
        $second = $this->upload($admin, $id, 'report.txt', 'version two, longer payload');
        $this->assertSame(200, $second->status, 'A same-name upload is refused in place, not redirected.');
        $this->assertTrue($second->contains('data-tb-attach-refusal'), 'The denial renders on the attachments card.');
        $this->assertTrue($second->contains('An attachment named &quot;report.txt&quot; already exists on this task. Same-name uploads are denied - the previous file stays exactly as it is.'), 'The refusal names the file and states the denial.');
        $this->assertTrue($second->contains('Upload a new version under a fresh name: &quot;report-v1.txt&quot; (then -v2, -v3, ...).'), 'The refusal proposes the next free -vN name.');
        $this->assertTrue($second->contains('The upload was refused and no file was stored.'), 'The refusal states the outcome.');
        $this->assertFalse($second->contains('Attachment uploaded.'), 'No success flash on a refused upload.');
        $this->assertFalse($second->contains('Attachment replaced'), 'No replace flash anywhere - the rule is gone.');

        // One current entry per name, and it is still the ORIGINAL upload.
        $rows = TestServer::pdo()->query('SELECT id,stored_name,file_size,user_id FROM attachments WHERE task_id=' . $id)->fetchAll();
        $this->assertCount(1, $rows, 'No duplicate-name entry exists - the task keeps exactly one current report.txt.');
        $this->assertSame((int)$rowBefore['id'], (int)$rows[0]['id'], 'The row keeps its id.');
        $this->assertSame(strlen('version one payload'), (int)$rows[0]['file_size'], 'The stored size still belongs to the original upload.');
        $this->assertSame($rowBefore['stored_name'], $rows[0]['stored_name'], 'The stored file token still belongs to the original upload.');
        $this->assertTrue(is_file(TestServer::docRoot() . '/uploads/' . $rowBefore['stored_name']), 'The refused upload deleted no stored file - the old bytes are NOT shadowed.');
        $download = $admin->get('/?page=download&id=' . $rows[0]['id']);
        $this->assertSame('version one payload', $download->body, 'The download still serves the ORIGINAL content.');
        $this->assertSame(1, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM task_history WHERE task_id=' . $id . " AND event='Attachment added'")->fetchColumn(), 'No second attachment-add history row.');
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM task_history WHERE task_id=' . $id . " AND event='Attachment replaced'")->fetchColumn(), 'No replace history row - the event is retired.');
    }

    public function test_replace_is_refused_for_a_non_owner_non_admin(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Replace permission');
        $this->upload($admin, $id, 'report.txt', 'admin owned payload');
        $rowBefore = TestServer::pdo()->query('SELECT stored_name,file_size,user_id FROM attachments WHERE task_id=' . $id)->fetch();

        $worker = $this->regularUserSession();
        $attempt = $this->upload($worker, $id, 'report.txt', 'worker smuggled payload');
        $this->assertSame(200, $attempt->status, 'A same-name upload is refused in place, not redirected.');
        $this->assertTrue($attempt->contains('An attachment named &quot;report.txt&quot; already exists on this task. Same-name uploads are denied - the previous file stays exactly as it is. Upload a new version under a fresh name: &quot;report-v1.txt&quot; (then -v2, -v3, ...). The upload was refused and no file was stored.'), 'The refusal names the file, the denial, the -vN convention and the outcome (#90).');

        $rowAfter = TestServer::pdo()->query('SELECT stored_name,file_size,user_id FROM attachments WHERE task_id=' . $id)->fetch();
        $this->assertSame($rowBefore['stored_name'], $rowAfter['stored_name'], 'The existing row is untouched.');
        $this->assertSame((int)$rowBefore['file_size'], (int)$rowAfter['file_size'], 'The stored size still belongs to the original upload.');
        $this->assertSame((int)$rowBefore['user_id'], (int)$rowAfter['user_id'], 'The uploader of record is unchanged.');
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM task_history WHERE task_id=' . $id . " AND event='Attachment replaced'")->fetchColumn(), 'No replace history row was written for a refused attempt.');
        $this->assertTrue(is_file(TestServer::docRoot() . '/uploads/' . $rowBefore['stored_name']), 'The refused upload deleted no stored file.');
    }

    public function test_the_uploader_is_denied_on_their_own_name_too(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Own name denied');
        $worker = $this->regularUserSession();

        $this->upload($worker, $id, 'report.txt', 'worker version one');
        $second = $this->upload($worker, $id, 'report.txt', 'worker version two is longer here');
        $this->assertSame(200, $second->status, 'The uploader is denied on their own name - nobody replaces, not even the owner.');
        $this->assertTrue($second->contains('data-tb-attach-refusal'), 'The denial renders on the card.');
        $this->assertTrue($second->contains('Upload a new version under a fresh name: &quot;report-v1.txt&quot;'), 'The -vN suggestion rides the own-name denial too.');
        $this->assertCount(1, TestServer::pdo()->query('SELECT id FROM attachments WHERE task_id=' . $id)->fetchAll(), 'Still exactly one entry.');
        $download = $this->adminSession()->get('/?page=download&id=' . (int)TestServer::pdo()->query('SELECT id FROM attachments WHERE task_id=' . $id)->fetchColumn());
        $this->assertSame('worker version one', $download->body, 'The download still serves the original upload.');
    }

    public function test_a_versioned_suffixed_name_uploads_as_a_new_attachment(): void
    {
        // The positive path the denial proposes: the -vN name the refusal
        // suggests is a DIFFERENT name, and a different name appends.
        $admin = $this->adminSession();
        $id = $admin->createTask('Versioned name appends');
        $this->upload($admin, $id, 'report.txt', 'version one payload');
        $second = $this->upload($admin, $id, 'report-v1.txt', 'version two payload');
        $this->assertSame(302, $second->status, 'A -v1 suffixed name uploads normally.');
        $this->assertSame(2, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM attachments WHERE task_id=' . $id)->fetchColumn(), 'Both attachments exist side by side.');
        $names = TestServer::pdo()->query('SELECT original_name FROM attachments WHERE task_id=' . $id . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['report.txt', 'report-v1.txt'], $names, 'The original keeps its name, the suffixed upload lists beside it.');
        $page = $admin->taskPage($id);
        $this->assertTrue($page->contains('Attachment uploaded.'), 'The append flash confirms the suffixed upload.');
        $download = $admin->get('/?page=download&id=' . (int)TestServer::pdo()->query("SELECT id FROM attachments WHERE task_id=" . $id . " AND original_name='report-v1.txt'")->fetchColumn());
        $this->assertSame('version two payload', $download->body, 'The suffixed entry serves its own bytes.');
    }

    public function test_the_refusal_suggests_the_next_free_versioned_suffix(): void
    {
        // The suggestion walks: report.txt AND report-v1.txt taken -> the
        // refusal proposes report-v2.txt.
        $admin = $this->adminSession();
        $id = $admin->createTask('Suffix walk');
        $this->upload($admin, $id, 'report.txt', 'first');
        $this->upload($admin, $id, 'report-v1.txt', 'second');
        $attempt = $this->upload($admin, $id, 'report.txt', 'third attempt');
        $this->assertSame(200, $attempt->status, 'The same-name attempt is refused.');
        $this->assertTrue($attempt->contains('Upload a new version under a fresh name: &quot;report-v2.txt&quot; (then -v2, -v3, ...).'), 'The suggestion skips the taken -v1 and names the next free suffix.');
        $this->assertSame(2, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM attachments WHERE task_id=' . $id)->fetchColumn(), 'The refused attempt stored nothing.');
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

    public function test_the_upload_form_carries_the_denial_hook_and_no_replace_confirm(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Denial markup');
        $this->upload($admin, $id, 'report.txt', 'payload');
        $page = $admin->taskPage($id);
        $this->assertTrue($page->contains('data-tb-attach-names='), 'The upload form carries the existing names for the client-side denial.');
        $this->assertTrue($page->contains('data-tb-attach-deny'), 'The form carries the deny hook the colliding name renders into.');
        $this->assertTrue($page->contains('report.txt'), 'The existing name is among them.');
        $this->assertFalse($page->contains('data-tb-attach-replaceable'), 'The replaceable-names attribute is retired - nobody may replace.');
        $this->assertFalse($page->contains('Upload this file as its replacement?'), 'The replace confirm is gone - the client denies instead of asking.');
        $this->assertTrue($page->contains('Uploading a file whose name already exists on this task is denied (#90)'), 'The help text documents the denial.');
        $this->assertTrue($page->contains('report-v1.zip'), 'The help text documents the -vN convention.');
    }
}
