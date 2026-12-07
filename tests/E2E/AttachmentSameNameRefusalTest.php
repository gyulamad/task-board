<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #90 (the #83 card render re-cut to the denial contract) - a same-name
 * upload is refused against ANY attachment regardless of owner - the owner
 * and an administrator included - and the refusal renders ON the attachments
 * card the upload was made from (data-tb-attach-refusal, request-scoped)
 * with a message that states the outcome: the file, the denial itself, the
 * next free -vN name and "the upload was refused and no file was stored".
 * The client-side surface carries the denial hook (data-tb-attach-deny) and
 * the existing names (data-tb-attach-names); the #31/#36 replace confirm and
 * the replaceable-names attribute are retired - the client denies instead of
 * asking, and the server re-checks the rule itself.
 */
final class AttachmentSameNameRefusalTest extends E2eTestCase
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

    /** Uploads payload under name onto the task as the given session. */
    private function upload(AppSession $who, int $taskId, string $name, string $payload)
    {
        $file = tempnam(sys_get_temp_dir(), 'refusal-');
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
    private function projectUpload(AppSession $who, int $projectId, string $name, string $payload)
    {
        $file = tempnam(sys_get_temp_dir(), 'refusal-proj-');
        file_put_contents($file, $payload);
        try {
            return $who->upload('/?page=project&id=' . $projectId, [
                'action' => 'project_upload',
                'project_id' => (string)$projectId,
            ], 'file', $file, $name, 'text/plain');
        } finally {
            unlink($file);
        }
    }

    public function test_a_same_name_upload_by_another_agent_refuses_visibly_on_the_attachments_card(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Same name refusal');
        $uploader = $this->regularUserSession('1');
        $other = $this->regularUserSession('2');

        $first = $this->upload($uploader, $id, 'evidence.txt', 'the first agent payload');
        $this->assertSame(302, $first->status, 'The first upload stores normally.');
        $before = TestServer::pdo()->query('SELECT id,stored_name,file_size,user_id FROM attachments WHERE task_id=' . $id)->fetch();

        // The same name from a DIFFERENT agent: refused, visibly, on the card.
        $attempt = $this->upload($other, $id, 'evidence.txt', 'the second agent payload');
        $this->assertSame(200, $attempt->status, 'The refusal answers in place, not with a redirect.');

        // The card-level refusal: the message names the file, states the
        // denial, proposes the -vN convention and states the outcome.
        $this->assertTrue($attempt->contains('data-tb-attach-refusal'), 'The refusal renders on the attachments card.');
        $this->assertTrue($attempt->contains('An attachment named &quot;evidence.txt&quot; already exists on this task. Same-name uploads are denied - the previous file stays exactly as it is.'), 'The refusal names the file and states the denial.');
        $this->assertTrue($attempt->contains('Upload a new version under a fresh name: &quot;evidence-v1.txt&quot; (then -v2, -v3, ...).'), 'The refusal proposes the next free -vN name.');
        $this->assertTrue($attempt->contains('The upload was refused and no file was stored.'), 'The refusal states the outcome - no silent divergence.');
        $this->assertFalse($attempt->contains('uploaded by Worker1'), 'The owner of record is no longer part of the story - nobody may replace, so the who-may rule is gone.');

        // No success story anywhere: no append flash, no replace flash.
        $this->assertFalse($attempt->contains('Attachment uploaded.'), 'The append flash never fires for a refused upload.');
        $this->assertFalse($attempt->contains('Attachment replaced'), 'The replace flash never fires for a refused upload.');

        // Server side: nothing was stored, nothing drifted.
        $after = TestServer::pdo()->query('SELECT id,stored_name,file_size,user_id FROM attachments WHERE task_id=' . $id)->fetch();
        $this->assertSame($before['stored_name'], $after['stored_name'], 'The stored file token still belongs to the original upload.');
        $this->assertSame((int)$before['file_size'], (int)$after['file_size'], 'The stored size still belongs to the original upload.');
        $this->assertSame((int)$before['user_id'], (int)$after['user_id'], 'The uploader of record is unchanged.');
        $this->assertSame(1, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM attachments WHERE task_id=' . $id)->fetchColumn(), 'Exactly one attachment row - no duplicate entry.');
        $this->assertSame(1, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM task_history WHERE task_id=' . $id . " AND event='Attachment added'")->fetchColumn(), 'No second attachment-add history row for the refused attempt.');
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM task_history WHERE task_id=' . $id . " AND event='Attachment replaced'")->fetchColumn(), 'No replace history row for the refused attempt.');
    }

    public function test_the_refusal_marker_is_request_scoped_and_a_follow_up_get_renders_clean(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Refusal marker scoping');
        $uploader = $this->regularUserSession('1');
        $other = $this->regularUserSession('3');
        $this->upload($uploader, $id, 'evidence.txt', 'payload');
        $this->upload($other, $id, 'evidence.txt', 'refused payload');

        // A follow-up GET (the refused client reloading the page) renders no
        // stale refusal - the marker rode the one failed POST only.
        $page = $other->get('/?page=task&id=' . $id);
        $this->assertSame(200, $page->status);
        $this->assertFalse($page->contains('data-tb-attach-refusal'), 'No stale refusal marker survives a refresh (the #196 request-scoped discipline).');
        $this->assertTrue($page->contains('evidence.txt'), 'The attachment itself still lists.');
    }

    public function test_the_client_surface_carries_the_denial_hook_and_no_replace_confirm(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Denial honesty');
        $uploader = $this->regularUserSession('4');
        $other = $this->regularUserSession('5');

        $this->upload($uploader, $id, 'mine.txt', 'uploader owned payload');
        $this->upload($admin, $id, 'admins.txt', 'admin owned payload');

        // Every viewer sees the same client surface: the names for the
        // denial, the deny hook, and no replace promise anywhere.
        $adminPage = $admin->taskPage($id);
        $this->assertTrue($adminPage->contains('data-tb-attach-names='), 'The form carries the existing names for the client-side denial.');
        $this->assertTrue($adminPage->contains('data-tb-attach-deny'), 'The deny hook rides the form.');
        $this->assertFalse($adminPage->contains('data-tb-attach-replaceable'), 'The replaceable-names attribute is retired.');
        $this->assertFalse($adminPage->contains('Upload this file as its replacement?'), 'The replace confirm is gone.');

        $uploaderPage = $uploader->taskPage($id);
        $this->assertTrue($uploaderPage->contains('data-tb-attach-deny'), 'The deny hook rides for the uploader too.');
        $this->assertFalse($uploaderPage->contains('Upload this file as its replacement?'), 'No replace confirm for the uploader.');

        $otherPage = $other->taskPage($id);
        $this->assertTrue($otherPage->contains('data-tb-attach-deny'), 'The deny hook rides for a stranger too.');
        $this->assertFalse($otherPage->contains('Upload this file as its replacement?'), 'No replace confirm for a stranger.');
    }

    public function test_the_project_surface_refuses_the_same_way(): void
    {
        $admin = $this->adminSession();
        $id = $this->createProject($admin, 'Refusal project');
        $uploader = $this->regularUserSession('6');
        $other = $this->regularUserSession('7');

        $this->projectUpload($uploader, $id, 'spec.txt', 'the first payload');
        $attempt = $this->projectUpload($other, $id, 'spec.txt', 'the refused payload');
        $this->assertSame(200, $attempt->status, 'The project refusal answers in place.');
        $this->assertTrue($attempt->contains('data-tb-attach-refusal'), 'The project card renders the refusal.');
        $this->assertTrue($attempt->contains('An attachment named &quot;spec.txt&quot; already exists on this project. Same-name uploads are denied - the previous file stays exactly as it is.'), 'The refusal names the project surface and states the denial.');
        $this->assertTrue($attempt->contains('Upload a new version under a fresh name: &quot;spec-v1.txt&quot; (then -v2, -v3, ...).'), 'The refusal proposes the next free -vN name.');
        $this->assertTrue($attempt->contains('The upload was refused and no file was stored.'), 'The outcome is stated.');
        $this->assertFalse($attempt->contains('uploaded by Worker6'), 'The owner of record is no longer part of the story.');
        $this->assertSame(1, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM project_attachments WHERE project_id=' . $id)->fetchColumn(), 'No duplicate-name entry on the project surface.');
        $row = TestServer::pdo()->query('SELECT user_id,file_size FROM project_attachments WHERE project_id=' . $id)->fetch();
        $this->assertSame(strlen('the first payload'), (int)$row['file_size'], 'The stored size still belongs to the original upload.');

        $followUp = $other->get('/?page=project&id=' . $id);
        $this->assertSame(200, $followUp->status, 'The follow-up GET renders clean.');
        $this->assertFalse($followUp->contains('data-tb-attach-refusal'), 'No stale refusal marker survives a refresh.');
    }

    public function test_no_viewer_sees_a_replace_path_any_more(): void
    {
        // The regression guard for the #90 flip: even the viewer classes the
        // #31/#36 rule used to allow - the owner and an administrator - get
        // the denial now. Nobody replaces; the original file stays exactly
        // as it is.
        $admin = $this->adminSession();
        $id = $admin->createTask('Owner denied too');
        $uploader = $this->regularUserSession('8');

        $this->upload($uploader, $id, 'report.txt', 'version one');
        $second = $this->upload($uploader, $id, 'report.txt', 'version two, longer payload');
        $this->assertSame(200, $second->status, 'The owner is denied on their own name.');
        $this->assertTrue($second->contains('data-tb-attach-refusal'), 'The denial card renders for the owner.');

        $adminTry = $this->upload($admin, $id, 'report.txt', 'admin version, the longest payload yet');
        $this->assertSame(200, $adminTry->status, 'The administrator is denied too.');
        $this->assertTrue($adminTry->contains('data-tb-attach-refusal'), 'The denial card renders for the admin.');
        $this->assertCount(1, TestServer::pdo()->query('SELECT id FROM attachments WHERE task_id=' . $id)->fetchAll(), 'Still exactly one entry per name.');
        $row = TestServer::pdo()->query('SELECT file_size FROM attachments WHERE task_id=' . $id)->fetch();
        $this->assertSame(strlen('version one'), (int)$row['file_size'], 'The original upload is untouched.');
    }
}
