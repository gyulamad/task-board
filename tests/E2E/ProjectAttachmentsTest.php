<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #36 - the project page (?page=project&id=N) gains an attachments
 * section that rides the same shared code path the task attachments use, so
 * the two surfaces cannot drift:
 *
 * - AC1: the section accepts uploads under the same rules as the task
 *   attachments (the detected-content allow-list, the same size limit, the
 *   same refusal messages word for word) and lists what it stored;
 * - AC2 (the #90 denial contract): a same-name upload is DENIED - one
 *   current entry per name, the original row and its stored bytes stay
 *   exactly as they are, refused before a byte is stored no matter WHO
 *   uploads, the refusal names the file and the next free -vN name, and
 *   the deny hook rides the form (data-tb-attach-names + data-tb-attach-deny)
 *   like the task surface's does;
 * - AC3: the delete carries the same contract (admins + uploader, confirmed);
 * - AC4: every successful upload/replace/delete flashes its outcome (#34
 *   symmetry) and the re-render lists the change without a manual reload;
 * - AC5: this file is the pin. Negative controls ride inline: the
 *   disallowed-content-type refusal and the refused replace/delete prove the
 *   section answers exactly like the task surface and stores nothing.
 *
 * The AC's task-surface "history row" clause has no project-side home: the
 * projects (like the know-hows) keep no history surface of their own, so the
 * observable trail on this section is the flash + the re-rendered list (the
 * current uploader + size ride the row) plus the activities audit - the
 * ticket comment records that reading.
 */
final class ProjectAttachmentsTest extends E2eTestCase
{
    /** Creates a worker account through the real admin form and logs in as them. */
    private function regularUserSession(string $suffix = ''): AppSession
    {
        $admin = $this->adminSession();
        $admin->post('/?page=admin', [
            'action' => 'add_user',
            'username' => 'worker' . $suffix,
            'display_name' => 'Worker' . $suffix,
            'password' => 'WorkerPass1234',
            'role' => 'user',
        ]);
        return new AppSession('worker' . $suffix, 'WorkerPass1234');
    }

    /** Creates a project through the real form and returns its id. */
    private function createProject(AppSession $session, string $name): int
    {
        $session->get('/?page=project_new');
        $response = $session->post('/?page=project_new', [
            'action' => 'save_project',
            'id' => '0',
            'name' => $name,
            'description' => 'Created by the test suite',
            'status_id' => '1',
            'assignees' => [],
        ]);
        if (!preg_match('/page=project&id=(\d+)/', (string)$response->header('location'), $m)) {
            throw new \RuntimeException('Project creation did not redirect to the project page.');
        }
        return (int)$m[1];
    }

    /** Uploads payload under name onto the project as the given session. */
    private function upload(AppSession $who, int $projectId, string $name, string $payload, string $mime = 'text/plain')
    {
        $file = tempnam(sys_get_temp_dir(), 'proj-attach-');
        file_put_contents($file, $payload);
        try {
            return $who->upload('/?page=project&id=' . $projectId, [
                'action' => 'project_upload',
                'project_id' => (string)$projectId,
            ], 'file', $file, $name, $mime);
        } finally {
            unlink($file);
        }
    }

    /** The one attachment row of a project, keyed assertions ride on it. */
    private function rows(int $projectId): array
    {
        return TestServer::pdo()->query('SELECT id,stored_name,file_size,user_id,original_name FROM project_attachments WHERE project_id=' . $projectId)->fetchAll();
    }

    public function test_a_project_upload_stores_lists_and_confirms_itself(): void
    {
        $admin = $this->adminSession();
        $id = $this->createProject($admin, 'Attachment target');

        $response = $this->upload($admin, $id, 'spec.txt', 'project payload');
        $this->assertSame(302, $response->status, 'The upload redirects back to the project page.');
        $this->assertStringContainsString('page=project&id=' . $id, (string)$response->header('location'), 'The redirect lands on the project the upload went to.');

        $rows = $this->rows($id);
        $this->assertCount(1, $rows, 'Exactly one attachment row was stored.');
        $this->assertSame('spec.txt', $rows[0]['original_name'], 'The real name rides the row.');
        $this->assertSame(strlen('project payload'), (int)$rows[0]['file_size'], 'The stored size is the payload\'s.');
        $this->assertTrue(is_file(TestServer::docRoot() . '/uploads/' . $rows[0]['stored_name']), 'The stored file exists under uploads/.');

        $page = $admin->get('/?page=project&id=' . $id);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('Attachments'), 'The project page carries the attachments section.');
        $this->assertTrue($page->contains('spec.txt'), 'The re-render lists the new attachment - no manual reload needed.');
        $this->assertTrue($page->contains('Attachment uploaded.'), 'The flash confirms the upload (#34 symmetry).');
        $this->assertTrue($page->contains('0.0 KB'), 'The size rides the listing.');
        $this->assertTrue($page->contains('project_download&id=' . $rows[0]['id']), 'The listing links the project download route.');
    }

    public function test_a_same_name_upload_is_denied_on_the_project_surface(): void
    {
        $admin = $this->adminSession();
        $id = $this->createProject($admin, 'Denial target');
        $worker = $this->regularUserSession();

        $first = $this->upload($worker, $id, 'report.txt', 'version one payload');
        $this->assertSame(302, $first->status, 'The first upload stores normally.');
        $rowBefore = $this->rows($id)[0];

        $second = $this->upload($admin, $id, 'report.txt', 'version two, longer payload');
        $this->assertSame(200, $second->status, 'A same-name upload is refused in place - the admin included.');

        // One current entry per name, and it is still the ORIGINAL upload.
        $rows = $this->rows($id);
        $this->assertCount(1, $rows, 'No duplicate-name entry exists - the project keeps exactly one current report.txt.');
        $this->assertSame((int)$rowBefore['id'], (int)$rows[0]['id'], 'The row keeps its id.');
        $this->assertSame(strlen('version one payload'), (int)$rows[0]['file_size'], 'The stored size still belongs to the original upload.');
        $this->assertSame($rowBefore['stored_name'], $rows[0]['stored_name'], 'The stored file token still belongs to the original upload.');
        $this->assertTrue(is_file(TestServer::docRoot() . '/uploads/' . $rowBefore['stored_name']), 'The refused upload deleted no stored file - the old bytes are NOT shadowed.');

        // The download serves the ORIGINAL content under the same id.
        $download = $admin->get('/?page=project_download&id=' . $rows[0]['id']);
        $this->assertSame('version one payload', $download->body, 'The same download id still serves the original version.');

        // The refusal card renders on the POST response (request-scoped):
        // the file, the denial and the -vN suggestion.
        $this->assertTrue($second->contains('An attachment named &quot;report.txt&quot; already exists on this project. Same-name uploads are denied - the previous file stays exactly as it is.'), 'The denial renders with the #90 wording.');
        $this->assertTrue($second->contains('Upload a new version under a fresh name: &quot;report-v1.txt&quot; (then -v2, -v3, ...).'), 'The -vN suggestion rides the project refusal.');
        $this->assertFalse($second->contains('Attachment uploaded.'), 'No success flash on a refused upload.');
        $this->assertFalse($second->contains('Attachment replaced'), 'No replace flash anywhere - the rule is retired.');
        // The follow-up GET renders clean: the original entry lists, no stale refusal.
        $page = $admin->get('/?page=project&id=' . $id);
        $this->assertTrue($page->contains('report.txt'), 'The original entry lists under the same name.');
        $this->assertFalse($page->contains('data-tb-attach-refusal'), 'No stale refusal marker survives a refresh.');
    }

    public function test_a_project_replace_is_refused_for_a_non_owner_non_admin(): void
    {
        $admin = $this->adminSession();
        $id = $this->createProject($admin, 'Replace permission');
        $this->upload($admin, $id, 'report.txt', 'admin owned payload');
        $rowBefore = $this->rows($id)[0];

        $worker = $this->regularUserSession();
        $attempt = $this->upload($worker, $id, 'report.txt', 'worker smuggled payload');
        $this->assertSame(200, $attempt->status, 'A non-owner non-admin replace is refused in place, not redirected.');
        $this->assertTrue($attempt->contains('An attachment named &quot;report.txt&quot; already exists on this project. Same-name uploads are denied - the previous file stays exactly as it is. Upload a new version under a fresh name: &quot;report-v1.txt&quot; (then -v2, -v3, ...). The upload was refused and no file was stored.'), 'The refusal names the file, the denial, the -vN convention and the outcome (#90) - the task surface\'s exact wording.');

        $rowAfter = $this->rows($id)[0];
        $this->assertSame($rowBefore['stored_name'], $rowAfter['stored_name'], 'The existing row is untouched.');
        $this->assertSame((int)$rowBefore['file_size'], (int)$rowAfter['file_size'], 'The stored size still belongs to the original upload.');
        $this->assertSame((int)$rowBefore['user_id'], (int)$rowAfter['user_id'], 'The uploader of record is unchanged.');
        $this->assertTrue(is_file(TestServer::docRoot() . '/uploads/' . $rowBefore['stored_name']), 'The refused upload deleted no stored file.');
    }

    public function test_the_project_uploader_is_denied_on_their_own_name_too(): void
    {
        $admin = $this->adminSession();
        $id = $this->createProject($admin, 'Own name denied');
        $worker = $this->regularUserSession();

        $this->upload($worker, $id, 'report.txt', 'worker version one');
        $second = $this->upload($worker, $id, 'report.txt', 'worker version two is longer here');
        $this->assertSame(200, $second->status, 'The uploader is denied on their own name - nobody replaces on the project surface either.');
        $this->assertTrue($second->contains('data-tb-attach-refusal'), 'The denial card renders.');
        $this->assertCount(1, $this->rows($id), 'Still exactly one entry.');

        $row = $this->rows($id)[0];
        $this->assertSame(strlen('worker version one'), (int)$row['file_size'], 'The current version is still the ORIGINAL upload.');
        $download = $this->adminSession()->get('/?page=project_download&id=' . $row['id']);
        $this->assertSame('worker version one', $download->body, 'The download serves the original content.');
    }

    public function test_a_different_name_still_appends_a_new_project_attachment(): void
    {
        $admin = $this->adminSession();
        $id = $this->createProject($admin, 'Different name appends');
        $this->upload($admin, $id, 'report.txt', 'first file');
        $second = $this->upload($admin, $id, 'notes.txt', 'second file');
        $this->assertSame(302, $second->status, 'A different name stores normally.');
        $this->assertCount(2, $this->rows($id), 'Both attachments exist side by side.');
        $page = $admin->get('/?page=project&id=' . $id);
        $this->assertTrue($page->contains('report.txt'), 'The first entry still lists.');
        $this->assertTrue($page->contains('notes.txt'), 'The second entry lists.');
        $this->assertTrue($page->contains('Attachment uploaded.'), 'A plain upload confirms itself with a flash.');
        $this->assertFalse($page->contains('Attachment replaced'), 'No replace event fired for a plain append - the append flash is the only outcome.');
    }

    public function test_a_disallowed_project_upload_is_rejected_in_place_unchanged(): void
    {
        $admin = $this->adminSession();
        $id = $this->createProject($admin, 'Rejection control');
        // MZ header: real application/octet-stream content - the detected
        // content decides, a text payload would detect as text/plain and sail
        // through the allow-list (the task surface's negative control does
        // exactly the same).
        $response = $this->upload($admin, $id, 'probe.bin', "\x4D\x5A" . str_repeat("\x00", 64), 'application/octet-stream');

        // Negative control (AC1): the rejection answers in place with the
        // task surface's exact wording and stores nothing.
        $this->assertSame(200, $response->status, 'The rejection answers in place, not with a redirect.');
        $this->assertTrue($response->contains('This file type is not allowed.'), 'The refusal message is the shared one - the detected content decides, not the file name.');
        $this->assertCount(0, $this->rows($id), 'Nothing was stored.');
    }

    public function test_the_project_uploader_can_delete_their_attachment(): void
    {
        $admin = $this->adminSession();
        $id = $this->createProject($admin, 'Delete target');
        $worker = $this->regularUserSession();
        $this->upload($worker, $id, 'draft.txt', 'worker draft payload');
        $row = $this->rows($id)[0];

        $delete = $worker->post('/?page=project&id=' . $id, [
            'action' => 'project_delete_attachment',
            'attachment_id' => (string)$row['id'],
        ]);
        $this->assertSame(302, $delete->status, 'The uploader deletes their own attachment.');
        $this->assertCount(0, $this->rows($id), 'The row is gone.');
        $this->assertFalse(is_file(TestServer::docRoot() . '/uploads/' . $row['stored_name']), 'The stored file is hard-deleted with the row.');
        $page = $worker->get('/?page=project&id=' . $id);
        $this->assertTrue($page->contains('Attachment deleted.'), 'The flash confirms the delete.');
        $this->assertTrue($page->contains('No attachments yet.'), 'The section falls back to the empty state.');
    }

    public function test_a_project_attachment_delete_is_refused_for_a_non_owner_non_admin(): void
    {
        $admin = $this->adminSession();
        $id = $this->createProject($admin, 'Delete permission');
        $worker = $this->regularUserSession();
        $this->upload($worker, $id, 'draft.txt', 'worker owned payload');
        $row = $this->rows($id)[0];

        $stranger = $this->regularUserSession('2');
        $attempt = $stranger->post('/?page=project&id=' . $id, [
            'action' => 'project_delete_attachment',
            'attachment_id' => (string)$row['id'],
        ]);
        $this->assertSame(200, $attempt->status, 'A non-owner non-admin delete is refused in place.');
        $this->assertTrue($attempt->contains('Only an administrator or the uploader can delete an attachment.'), 'The refusal names the rule - the task surface\'s exact wording.');
        $this->assertCount(1, $this->rows($id), 'The row survives the refused attempt.');
        $this->assertTrue(is_file(TestServer::docRoot() . '/uploads/' . $row['stored_name']), 'The refused attempt deleted no stored file.');
    }

    public function test_the_project_upload_form_carries_the_denial_hook_and_no_replace_confirm(): void
    {
        $admin = $this->adminSession();
        $id = $this->createProject($admin, 'Denial markup');
        $this->upload($admin, $id, 'report.txt', 'payload');
        $page = $admin->get('/?page=project&id=' . $id);
        $this->assertTrue($page->contains('data-tb-attach-names='), 'The upload form carries the existing names for the client-side denial.');
        $this->assertTrue($page->contains('data-tb-attach-deny'), 'The form carries the deny hook the colliding name renders into.');
        $this->assertTrue($page->contains('report.txt'), 'The existing name is among them.');
        $this->assertFalse($page->contains('data-tb-attach-replaceable'), 'The replaceable-names attribute is retired - nobody may replace.');
        $this->assertFalse($page->contains('Upload this file as its replacement?'), 'The replace confirm is gone - the client denies instead of asking.');
        $this->assertTrue($page->contains('Uploading a file whose name already exists on this project is denied (#90)'), 'The help text documents the denial for this surface.');
        $this->assertTrue($page->contains('report-v1.zip'), 'The help text documents the -vN convention.');
    }

    public function test_deleting_a_project_hard_deletes_its_attachment_files(): void
    {
        $admin = $this->adminSession();
        $id = $this->createProject($admin, 'Doomed project');
        $this->upload($admin, $id, 'doomed.txt', 'goes with the project');
        $row = $this->rows($id)[0];
        $this->assertTrue(is_file(TestServer::docRoot() . '/uploads/' . $row['stored_name']), 'The file exists before the delete.');

        $delete = $admin->post('/?page=project&id=' . $id, [
            'action' => 'delete_project',
            'id' => (string)$id,
            'return' => '?page=projects',
        ]);
        $this->assertSame(302, $delete->status, 'The project deletes.');
        clearstatcache(); // is_file() above was cached before the server process unlinked the file
        $this->assertCount(0, TestServer::pdo()->query('SELECT stored_name FROM project_attachments WHERE project_id=' . $id)->fetchAll(), 'The attachment rows cascade away.');
        $this->assertFalse(is_file(TestServer::docRoot() . '/uploads/' . $row['stored_name']), 'The stored file does not survive the project - the uploads/ folder keeps no orphans.');
    }

    public function test_a_bulk_delete_sweeps_only_the_projects_that_really_went(): void
    {
        $admin = $this->adminSession();
        // The admin-owned project is the one the worker may NOT delete: the
        // bulk deletes the worker's own and SKIPS the admin's - the skipped
        // project's attachment must survive untouched.
        $kept = $this->createProject($admin, 'Bulk kept');
        $this->upload($admin, $kept, 'kept.txt', 'survives the skip');
        $keptRow = $this->rows($kept)[0];

        $worker = $this->regularUserSession();
        // #188: the plain-user create is gated - SQL row with created_by=worker.
        $tbIns = TestServer::pdo()->prepare('INSERT INTO projects(name,description,created_by,created_at,updated_at) VALUES(?,?,?,?,?)');
        $tbIns->execute(['Bulk doomed', 'Created by the test suite', (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='worker'")->fetchColumn(), time(), time()]);
        $doomed = (int)TestServer::pdo()->query("SELECT id FROM projects WHERE name='Bulk doomed'")->fetchColumn();
        $this->upload($worker, $doomed, 'doomed.txt', 'goes with the bulk');
        $doomedRow = $this->rows($doomed)[0];

        $bulk = $worker->post('/?page=projects', [
            'action' => 'bulk_delete_projects',
            'project_ids' => [(string)$doomed, (string)$kept],
            'return' => '?page=projects',
        ]);
        $this->assertSame(302, $bulk->status, 'The bulk runs.');

        $this->assertCount(0, TestServer::pdo()->query('SELECT stored_name FROM project_attachments WHERE project_id=' . $doomed)->fetchAll(), 'The deleted project\'s rows are gone.');
        $this->assertFalse(is_file(TestServer::docRoot() . '/uploads/' . $doomedRow['stored_name']), 'The deleted project\'s stored file is hard-deleted.');
        $keptRows = $this->rows($kept);
        $this->assertCount(1, $keptRows, 'The skipped project keeps its attachment row.');
        $this->assertSame($keptRow['stored_name'], $keptRows[0]['stored_name'], 'The skipped project\'s stored file token is untouched.');
        $this->assertTrue(is_file(TestServer::docRoot() . '/uploads/' . $keptRow['stored_name']), 'The skipped project\'s stored file survives.');
    }
}
