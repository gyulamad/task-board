<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #10 - attachment uploads never reject silently.
 *
 * The report: an upload failed with a reload, no message and nothing saved -
 * "silent rejection reads as a lost upload". Three mechanisms answer it here:
 * every reject branch of the upload action throws and the dispatcher renders
 * the reason as the header error toast on the re-rendered page (server-side
 * only, the task page passes $error to render_header); the hint text states
 * the rule the handler ACTUALLY enforces (files are judged by their detected
 * content type, not by name - Gyula's reject-probe.exe probe passed because it
 * carried text/plain content, which is correct behaviour that the old hint
 * overstated); and the whole-body drop (a POST over the server's post_max_size
 * leaves $_POST and $_FILES empty, so the action dispatcher never fires - the
 * truly silent path) is answered by an explicit guard that flashes and
 * redirects instead of re-rendering quietly.
 */
final class AttachmentUploadFeedbackTest extends E2eTestCase
{
    public function test_an_oversized_upload_is_rejected_with_a_visible_message(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Upload feedback big');
        $file = tempnam(sys_get_temp_dir(), 'big-');
        file_put_contents($file, str_repeat('x', (int)$this->maxBytes() + 1024));
        $response = $admin->upload('/?page=task&id=' . $id, [
            'action' => 'upload',
            'task_id' => (string)$id,
        ], 'file', $file, 'too-big.txt', 'text/plain');
        unlink($file);
        // No redirect: the dispatcher renders the task page again with the
        // reason in the header error toast. The 5 MB+ payload is beyond the
        // server's per-file upload_max_filesize, so PHP refuses the file
        // itself and the refused-file branch names what happened.
        $this->assertSame(200, $response->status, 'A rejected upload answers in place, not with a redirect.');
        $this->assertTrue($response->contains('Upload rejected: the server refused the file'), 'The rejection names its reason.');
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM attachments WHERE task_id=' . $id)->fetchColumn(), 'Nothing was stored.');
    }

    public function test_a_binary_executable_is_rejected_by_content(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Upload feedback exe');
        $file = tempnam(sys_get_temp_dir(), 'exe-');
        file_put_contents($file, "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xFF\xFF\x00\x00binary-payload");
        $response = $admin->upload('/?page=task&id=' . $id, [
            'action' => 'upload',
            'task_id' => (string)$id,
        ], 'file', $file, 'real.exe', 'application/x-dosexec');
        unlink($file);
        $this->assertSame(200, $response->status, 'The rejection answers in place.');
        $this->assertTrue($response->contains('This file type is not allowed.'), 'The rejection names the type rule.');
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM attachments WHERE task_id=' . $id)->fetchColumn(), 'Nothing was stored.');
    }

    public function test_a_text_file_carrying_an_exe_name_is_judged_by_content(): void
    {
        // The hint used to promise a name-based allow-list; the handler judges
        // the DETECTED content type - a text payload named .exe stores fine
        // (Gyula's reject-probe.exe probe behaved exactly like this) and the
        // hint now documents that the content decides.
        $admin = $this->adminSession();
        $id = $admin->createTask('Upload feedback fake exe');
        $file = tempnam(sys_get_temp_dir(), 'fake-');
        file_put_contents($file, 'plain text wearing an exe name');
        $response = $admin->upload('/?page=task&id=' . $id, [
            'action' => 'upload',
            'task_id' => (string)$id,
        ], 'file', $file, 'reject-probe.exe', 'text/plain');
        unlink($file);
        $this->assertSame(302, $response->status, 'The text payload passes the content check.');
        $this->assertSame(1, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM attachments WHERE task_id=' . $id)->fetchColumn(), 'The attachment stored.');
    }

    public function test_the_hints_document_the_content_based_rule(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Upload feedback hint');
        $page = $admin->taskPage($id);
        $this->assertTrue($page->contains('Allowed by detected content type'), 'The task page hint states the real rule.');
        $this->assertTrue($page->contains('the detected content decides, not the file name'), 'The hint says content decides, not the name.');
    }

    public function test_a_whole_body_drop_is_answered_with_a_flash(): void
    {
        // The truly silent path: a POST over the server's post_max_size drops
        // $_POST and $_FILES entirely, so the action dispatcher never fires.
        // The guard flashes and redirects instead of re-rendering quietly.
        $admin = $this->adminSession();
        $id = $admin->createTask('Upload feedback body drop');
        $limit = $this->postMaxSizeBytes();
        if ($limit <= 0) {
            $this->markTestSkipped('post_max_size not measurable.');
        }
        $file = tempnam(sys_get_temp_dir(), 'huge-');
        file_put_contents($file, str_repeat('x', $limit + 1024 * 1024));
        $response = $admin->upload('/?page=task&id=' . $id, [
            'action' => 'upload',
            'task_id' => (string)$id,
        ], 'file', $file, 'body-drop.bin', 'application/octet-stream');
        unlink($file);
        // The guard flashes and redirects (no referer header from the client,
        // so the fallback target); the flash renders on the next GET and
        // nothing was stored.
        $this->assertSame(302, $response->status, 'The guard answers with its redirect.');
        $page = $admin->get('/?page=kanban');
        $this->assertTrue($page->contains('Upload rejected: the request exceeded the server POST size limit'), 'The whole-body drop flashes its reason.');
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM attachments WHERE task_id=' . $id)->fetchColumn(), 'Nothing was stored.');
    }

    /** The configured upload size limit in bytes (from the boot config). */
    private function maxBytes(): int
    {
        return 5 * 1024 * 1024;
    }

    /** The test server's post_max_size in bytes, or -1 when unknown. */
    private function postMaxSizeBytes(): int
    {
        $raw = trim((string)ini_get('post_max_size'));
        if ($raw === '' || !preg_match('/^(\d+)([KMG]?)$/i', $raw, $m)) {
            return -1;
        }
        $value = (int)$m[1];
        $unit = strtoupper($m[2]);
        return $unit === 'G' ? $value * 1024 * 1024 * 1024 : ($unit === 'M' ? $value * 1024 * 1024 : ($unit === 'K' ? $value * 1024 : $value));
    }
}
