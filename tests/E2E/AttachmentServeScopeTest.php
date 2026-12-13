<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #190 (attachment downloads unscoped), end to end on the deployed
 * application: the three download routes (?page=download / doc_download /
 * project_download) sat behind the session gate only - any authenticated
 * account could stream any row's file by crafting the id. The serve now
 * rides the shared tb_attachment_serve_allowed helper: a task attachment
 * follows the parent workflow's visibility (#45 see + #186 move family,
 * this adds serve - manager/administrator reach through can_manage_workspace,
 * the plain user's creator carve-out kept), a document/project attachment
 * keeps its session-only scope but refuses an orphaned parent, and the
 * view-as mode scopes the serve to the viewed account (the message_download
 * pattern). Every direct query this test makes closes its cursor before the
 * next HTTP round-trip (the #281 SQLite discipline).
 */
final class AttachmentServeScopeTest extends E2eTestCase
{
    /** One scalar via a fully-consumed statement (the #281 discipline). */
    private function scalar(string $sql): string
    {
        $st = TestServer::pdo()->query($sql);
        $value = (string)$st->fetchColumn();
        $st->closeCursor();
        return $value;
    }

    /** Creates a user of the given role through the real admin form. */
    private function addUser(string $username, string $password, string $role): AppSession
    {
        $admin = $this->adminSession();
        $admin->post('/?page=admin', [
            'action' => 'add_user',
            'username' => $username,
            'display_name' => ucfirst($username),
            'password' => $password,
            'role' => $role,
        ]);
        $this->assertSame($role, $this->scalar("SELECT role FROM users WHERE username='$username'"), "the $username account carries its role");
        return new AppSession($username, $password);
    }

    /** A WIP workflow owned by $createdBy, straight SQL (the #188 fixture
     * discipline: the legacy row shape the owner-reach pins need). */
    private function sqlWorkflow(string $name, int $createdBy, int $wip = 1): int
    {
        $pdo = TestServer::pdo();
        $s = $pdo->prepare('INSERT INTO workflows(name,wip,created_by,created_at,updated_at) VALUES(?,?,?,?,0)');
        $s->execute([$name, $wip, $createdBy, time()]);
        $s->closeCursor();
        return (int)$pdo->lastInsertId();
    }

    /** Uploads a text attachment as $who and returns the new row id. */
    private function uploadTaskAttachment(AppSession $who, int $taskId, string $name): int
    {
        $file = tempnam(sys_get_temp_dir(), 'serve-');
        file_put_contents($file, 'serve scope payload ' . $name);
        $response = $who->upload('/?page=task&id=' . $taskId, [
            'action' => 'upload',
            'task_id' => (string)$taskId,
        ], 'file', $file, $name, 'text/plain');
        $this->assertSame(302, $response->status, 'the upload lands');
        unlink($file);
        return (int)$this->scalar(
            "SELECT id FROM attachments WHERE original_name='" . $name . "' ORDER BY id DESC LIMIT 1"
        );
    }

    public function test_a_wip_workflow_attachment_refuses_a_plain_user_and_serves_creator_manager_admin(): void
    {
        $admin = $this->adminSession();
        $marta = $this->addUser('marta', 'MartaPass12345', 'user');
        $mallory = $this->addUser('mallory', 'MalloryPass123', 'user');
        $mandy = $this->addUser('mandy', 'MandyPass12345', 'manager');

        $martaId = (int)$this->scalar("SELECT id FROM users WHERE username='marta'");
        $wfId = $this->sqlWorkflow('Stealth Build', $martaId, 1);
        $this->assertSame('1', $this->scalar("SELECT wip FROM workflows WHERE id=$wfId"));
        $taskId = $this->sqlTask('WIP build task', ['workflow_id' => $wfId]);
        $attachmentId = $this->uploadTaskAttachment($marta, $taskId, 'build-spec.txt');

        // A plain user outside the build: refused with the route's 404 shape.
        $this->assertSame(404, $mallory->get('/?page=download&id=' . $attachmentId)->status);
        // The creator keeps their carve-out on their own build.
        $creatorDownload = $marta->get('/?page=download&id=' . $attachmentId);
        $this->assertSame(200, $creatorDownload->status);
        $this->assertSame('serve scope payload build-spec.txt', $creatorDownload->body);
        // #188: a manager reaches every WIP build, like an administrator.
        $this->assertSame(200, $mandy->get('/?page=download&id=' . $attachmentId)->status);
        $this->assertSame(200, $admin->get('/?page=download&id=' . $attachmentId)->status);
    }

    public function test_view_as_scopes_the_task_attachment_serve_to_the_viewed_account(): void
    {
        $admin = $this->adminSession();
        $marta = $this->addUser('marta2', 'Marta2Pass12345', 'user');
        $mallory = $this->addUser('mallory2', 'Mallory2Pass123', 'user');

        $martaId = (int)$this->scalar("SELECT id FROM users WHERE username='marta2'");
        $malloryId = (int)$this->scalar("SELECT id FROM users WHERE username='mallory2'");
        $wfId = $this->sqlWorkflow('Shadow Build', $martaId, 1);
        $taskId = $this->sqlTask('Shadow build task', ['workflow_id' => $wfId]);
        $attachmentId = $this->uploadTaskAttachment($marta, $taskId, 'shadow-spec.txt');

        // Without view-as the administrator's own reach serves the file.
        $this->assertSame(200, $admin->get('/?page=download&id=' . $attachmentId)->status);

        // Viewing the board as mallory, the serve follows mallory's scope -
        // the downloaded set stays exactly the set the rendered surface lists.
        $admin->post('/?page=messages', ['action' => 'view_as_enter', 'user_id' => (string)$malloryId]);
        $this->assertSame(404, $admin->get('/?page=download&id=' . $attachmentId)->status);

        // Viewing as the creator serves it again, then the exit restores the
        // administrator's own reach.
        $admin->post('/?page=messages', ['action' => 'view_as_enter', 'user_id' => (string)$martaId]);
        $this->assertSame(200, $admin->get('/?page=download&id=' . $attachmentId)->status);
        $admin->post('/?page=messages', ['action' => 'view_as_exit']);
        $this->assertSame(200, $admin->get('/?page=download&id=' . $attachmentId)->status);
    }

    public function test_a_non_wip_attachment_serves_any_account_with_its_headers_byte_identical(): void
    {
        $this->addUser('mallory3', 'Mallory3Pass123', 'user');
        $mallory = new AppSession('mallory3', 'Mallory3Pass123');
        $admin = $this->adminSession();

        $taskId = $admin->createTask('Open task');
        $file = tempnam(sys_get_temp_dir(), 'serve-');
        file_put_contents($file, 'open attachment payload');
        $upload = $mallory->upload('/?page=task&id=' . $taskId, [
            'action' => 'upload',
            'task_id' => (string)$taskId,
        ], 'file', $file, 'report.txt', 'text/plain');
        $this->assertSame(302, $upload->status);
        unlink($file);
        $attachmentId = (int)$this->scalar("SELECT id FROM attachments WHERE original_name='report.txt'");

        // A plain user other than the uploader serves the non-WIP file, and
        // the response carries exactly the headers the route always sent -
        // the scoping must not bend the download shape on allowed paths.
        $download = $mallory->get('/?page=download&id=' . $attachmentId);
        $this->assertSame(200, $download->status);
        $this->assertSame('open attachment payload', $download->body);
        $this->assertStringContainsString('text/plain', (string)$download->header('content-type'));
        $this->assertSame('attachment; filename="report.txt"', (string)$download->header('content-disposition'));
    }

    public function test_orphaned_document_project_and_task_attachments_404(): void
    {
        $admin = $this->adminSession();
        $file = tempnam(sys_get_temp_dir(), 'serve-');
        file_put_contents($file, 'orphan scope payload');

        // A document attachment whose parent know-how row vanishes.
        $pdo = TestServer::pdo();
        $s = $pdo->prepare('INSERT INTO documents(title,content,created_by,created_at,updated_at) VALUES(?,?,?,?,0)');
        $s->execute(['Orphan doc', 'kb body', 1, time()]);
        $s->closeCursor();
        $docId = (int)$pdo->lastInsertId();
        $docUpload = $admin->upload('/?page=document&id=' . $docId, [
            'action' => 'doc_upload',
            'document_id' => (string)$docId,
        ], 'file', $file, 'kb-handbook.txt', 'text/plain');
        $this->assertSame(302, $docUpload->status);
        $docAttachmentId = (int)$this->scalar("SELECT id FROM document_attachments WHERE original_name='kb-handbook.txt'");
        $this->assertSame(200, $admin->get('/?page=doc_download&id=' . $docAttachmentId)->status);
        $del = $pdo->exec('DELETE FROM documents WHERE id=' . $docId);
        $this->assertSame(1, $del);
        $this->assertSame(404, $admin->get('/?page=doc_download&id=' . $docAttachmentId)->status);

        // A task attachment whose parent task row vanishes, plus the plain
        // missing ids on all three routes.
        $taskId = $admin->createTask('Doomed task');
        $taskAttachmentId = $this->uploadTaskAttachment($admin, $taskId, 'doomed.txt');
        $this->assertSame(200, $admin->get('/?page=download&id=' . $taskAttachmentId)->status);
        $del = $pdo->prepare('DELETE FROM tasks WHERE id=?');
        $del->execute([$taskId]);
        $del->closeCursor();
        $this->assertSame(404, $admin->get('/?page=download&id=' . $taskAttachmentId)->status);
        $this->assertSame(404, $admin->get('/?page=download&id=999991')->status);
        $this->assertSame(404, $admin->get('/?page=doc_download&id=999992')->status);
        $this->assertSame(404, $admin->get('/?page=project_download&id=999993')->status);

        // A project attachment whose parent project row vanishes - LAST,
        // because the default project row feeds every later createTask in
        // this test. The harness runs with the FK enforcement off (the same
        // shape a tampered live table can reach), so the attachment row
        // survives the parent delete and the serve check catches it.
        $projectId = (int)$this->scalar('SELECT id FROM projects ORDER BY id LIMIT 1');
        $projectUpload = $admin->upload('/?page=project&id=' . $projectId, [
            'action' => 'project_upload',
            'project_id' => (string)$projectId,
        ], 'file', $file, 'project-plan.txt', 'text/plain');
        $this->assertSame(302, $projectUpload->status);
        $projectAttachmentId = (int)$this->scalar("SELECT id FROM project_attachments WHERE original_name='project-plan.txt'");
        $this->assertSame(200, $admin->get('/?page=project_download&id=' . $projectAttachmentId)->status);
        $del = $pdo->prepare('DELETE FROM projects WHERE id=?');
        $del->execute([$projectId]);
        $del->closeCursor();
        // Orphan (row survived the parent delete) or cascade (row gone): both
        // shapes answer the route's 404.
        $this->assertSame(404, $admin->get('/?page=project_download&id=' . $projectAttachmentId)->status);

        unlink($file);
    }
}
