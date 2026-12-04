<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\TestServer;

/**
 * Task #32 - a bare .patch/.diff attaches: the finfo-detected text/x-diff
 * subtype is allowlisted, so the merge artifact goes onto a ticket without
 * being zipped first, the download round-trips the exact patch bytes, and
 * the hint texts say so. The executable refusal (AC2) is pinned by
 * AttachmentUploadFeedbackTest::test_a_binary_executable_is_rejected_by_content.
 */
final class PatchAttachmentTest extends E2eTestCase
{
    public function test_a_bare_patch_file_attaches_and_round_trips(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Patch attach');
        $patch = "diff --git a/index.php b/index.php\nindex 111111..222222 100644\n--- a/index.php\n+++ b/index.php\n@@ -1,2 +1,2 @@\n-old line\n+new line\n context stays\n";
        $file = tempnam(sys_get_temp_dir(), 'patch-');
        file_put_contents($file, $patch);
        try {
            $response = $admin->upload('/?page=task&id=' . $id, [
                'action' => 'upload',
                'task_id' => (string)$id,
            ], 'file', $file, '0001-task.patch', 'application/octet-stream');
        } finally {
            unlink($file);
        }
        $this->assertSame(302, $response->status, 'The bare .patch stores - no "This file type is not allowed." refusal.');

        $page = $admin->taskPage($id);
        $this->assertTrue($page->contains('0001-task.patch'), 'The patch lists on the task.');
        $this->assertTrue($page->contains('Attachment added'), 'The history carries the add event.');

        $row = TestServer::pdo()->query('SELECT id,mime_type,file_size FROM attachments WHERE task_id=' . $id)->fetch();
        $this->assertSame(strlen($patch), (int)$row['file_size'], 'The stored size is the patch\'s own byte count.');

        $download = $admin->get('/?page=download&id=' . $row['id']);
        $this->assertSame(200, $download->status);
        $this->assertSame($patch, $download->body, 'The download round-trips the exact patch bytes.');
    }

    public function test_the_hint_texts_mention_patch_support(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Patch hint');
        $page = $admin->taskPage($id);
        $this->assertTrue($page->contains('bare .patch/.diff files'), 'The task attachment hint says bare .patch/.diff files are allowed.');
        $this->assertTrue($page->contains('the detected content decides, not the file name'), 'The detection-first rule stays stated.');
    }
}
