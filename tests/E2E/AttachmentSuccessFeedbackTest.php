<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #34 - the SUCCESS side of attachment upload feedback (the rejection
 * side ships with #10, tests/E2E/AttachmentUploadFeedbackTest.php).
 *
 * The report (Mad, during the #31 replace UAT, refined live by Gyula on
 * #26): a valid upload lands the row and writes the history entry, but
 * nothing tells the uploader it worked - the rejection path flashes
 * "This file type is not allowed." while the success path is silent, so a
 * success reads exactly like a silent failure. The refinement pinned the
 * mechanics: every upload POST redirects to its surface and the
 * re-rendered page already lists the new attachment - the missing piece
 * on the task surface is only the flash, which ships with #31 v2 (merged:
 * the append path flashes "Attachment uploaded." there, 2 lines + the
 * extended pin). THIS suite pins what #34 owns per the ticket's note:
 *
 * - AC2: after a successful upload the redirect re-render lists the new
 *   attachment with no manual reload, on the task AND the document
 *   surface - the flash-agnostic shape (asserting the listing, not the
 *   toast) so the pin stays green before and after #31 v2 composes in;
 * - AC1 on the document surface: the success flash the surface has
 *   shipped since #53 ("Attachment added.") really renders on the
 *   redirect target;
 * - AC3: the rejection flashes are unchanged on both surfaces (the
 *   negative controls) - a disallowed content type answers in place with
 *   the same wording and stores nothing.
 *
 * The third surface the ticket's AC enumerates ("comment attachments")
 * has no feature behind it: comments are text-only (the comment action
 * takes the body alone, no file input renders on any comment form), so
 * there is nothing to flash and nothing to pin there - the ticket comment
 * records that audit.
 */
final class AttachmentSuccessFeedbackTest extends E2eTestCase
{
    /** A small valid text file: the .txt probe the report itself used. */
    private function probeFile(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'upload-ok-');
        file_put_contents($file, "attachment upload success probe\n");
        return $file;
    }

    public function test_a_successful_task_upload_redirects_and_the_re_render_lists_the_attachment(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Upload success task');
        $file = $this->probeFile();
        $response = $admin->upload('/?page=task&id=' . $id, [
            'action' => 'upload',
            'task_id' => (string)$id,
        ], 'file', $file, 'success-probe.txt', 'text/plain');
        unlink($file);

        // The redirect IS the feedback mechanic (AC2): the POST answers with
        // the task page's own address, and the re-render carries the file.
        $this->assertSame(302, $response->status, 'A successful upload redirects to the task page.');
        $this->assertStringContainsString('?page=task&id=' . $id, (string)$response->header('location'));
        $page = $admin->get('/?page=task&id=' . $id);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('success-probe.txt'), 'The re-rendered task page lists the new attachment - no manual reload needed.');
        $this->assertTrue($page->contains('Attachment added'), 'The history records the upload.');
        $row = TestServer::pdo()->prepare('SELECT original_name, stored_name FROM attachments WHERE task_id=?');
        $row->execute([$id]);
        $stored = $row->fetch();
        $row->closeCursor();
        $this->assertNotFalse($stored, 'The attachment row landed.');
        $this->assertSame('success-probe.txt', $stored['original_name']);
        $this->assertFileExists(TestServer::docRoot() . '/uploads/' . $stored['stored_name'], 'The stored file exists on disk.');
    }

    public function test_a_successful_document_upload_redirects_and_flashes_the_outcome(): void
    {
        $admin = $this->adminSession();
        $docId = $this->createDocument($admin, 'Upload feedback doc');
        $file = $this->probeFile();
        $response = $admin->upload('/?page=document&id=' . $docId, [
            'action' => 'doc_upload',
            'document_id' => (string)$docId,
        ], 'file', $file, 'doc-probe.txt', 'text/plain');
        unlink($file);

        $this->assertSame(302, $response->status, 'A successful document upload redirects to the document page.');
        $this->assertStringContainsString('?page=document&id=' . $docId, (string)$response->header('location'));
        // AC1 on the document surface: the success flash the surface ships
        // renders on the redirect target - the outcome is NAMED, symmetric
        // with the rejection toasts.
        $page = $admin->get('/?page=document&id=' . $docId);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('Attachment added.'), 'The success flash names the outcome on the redirect target.');
        $this->assertTrue($page->contains('doc-probe.txt'), 'The re-rendered document page lists the new attachment (AC2).');
        $row = TestServer::pdo()->prepare('SELECT COUNT(*) FROM document_attachments WHERE document_id=?');
        $row->execute([$docId]);
        $count = (int)$row->fetchColumn();
        $row->closeCursor();
        $this->assertSame(1, $count, 'Exactly the one attachment was stored.');
    }

    public function test_a_disallowed_task_upload_is_rejected_in_place_unchanged(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Upload rejection task');
        $file = tempnam(sys_get_temp_dir(), 'upload-no-');
        file_put_contents($file, "\x4D\x5A" . str_repeat("\x00", 64));   // MZ header: application/octet-stream content
        $response = $admin->upload('/?page=task&id=' . $id, [
            'action' => 'upload',
            'task_id' => (string)$id,
        ], 'file', $file, 'probe.bin', 'application/octet-stream');
        unlink($file);

        // AC3 negative control: the rejection flash is exactly what it was
        // before this ticket - same wording, same in-place render, no row.
        $this->assertSame(200, $response->status, 'The rejection answers in place, not with a redirect.');
        $this->assertTrue($response->contains('This file type is not allowed.'), 'The rejection flash is unchanged.');
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM attachments WHERE task_id=' . $id)->fetchColumn(), 'Nothing was stored.');
    }

    public function test_a_disallowed_document_upload_is_rejected_in_place_unchanged(): void
    {
        $admin = $this->adminSession();
        $docId = $this->createDocument($admin, 'Upload rejection doc');
        $file = tempnam(sys_get_temp_dir(), 'upload-no-');
        file_put_contents($file, "\x4D\x5A" . str_repeat("\x00", 64));
        $response = $admin->upload('/?page=document&id=' . $docId, [
            'action' => 'doc_upload',
            'document_id' => (string)$docId,
        ], 'file', $file, 'probe.bin', 'application/octet-stream');
        unlink($file);

        $this->assertSame(200, $response->status, 'The rejection answers in place.');
        $this->assertTrue($response->contains('This file type is not allowed.'), 'The rejection flash is unchanged on the document surface.');
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM document_attachments WHERE document_id=' . $docId)->fetchColumn(), 'Nothing was stored.');
    }

    public function test_a_failed_document_upload_still_lands_nothing_on_the_document_page(): void
    {
        // The empty-file branch of the document surface ("Choose a file.")
        // keeps its wording too - the #10 discipline holds on every upload
        // action, and this pin travels with the success pins so the pair
        // cannot drift apart silently.
        $admin = $this->adminSession();
        $docId = $this->createDocument($admin, 'Upload empty doc');
        $response = $admin->post('/?page=document&id=' . $docId, [
            'action' => 'doc_upload',
            'document_id' => (string)$docId,
        ]);
        $this->assertSame(200, $response->status, 'The missing file answers in place.');
        $this->assertTrue($response->contains('Choose a file.'), 'The empty-file rejection is unchanged.');
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM document_attachments WHERE document_id=' . $docId)->fetchColumn(), 'Nothing was stored.');
    }

    /** Creates a know-how through the real form and returns its id. */
    private function createDocument(AppSession $admin, string $title): int
    {
        $admin->get('/?page=document_new');
        $response = $admin->post('/?page=document_new', [
            'action' => 'doc_save',
            'id' => '0',
            'title' => $title,
            'content' => 'A know-how to attach the probe to.',
        ]);
        $this->assertSame(302, $response->status, 'The know-how create redirects.');
        $row = TestServer::pdo()->prepare('SELECT id FROM documents WHERE title=?');
        $row->execute([$title]);
        $id = $row->fetchColumn();
        $row->closeCursor();
        $this->assertNotFalse($id, 'The document should have been stored.');
        return (int)$id;
    }
}
