<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/** #65 (v4 item 10): requester display + send-to-requester flags on connector
 * tickets, end to end through the real app: the requester line, the flag
 * checkbox on the comment box and the upload form, the per-row toggles with
 * their history rows, the from_requester badge, the plain-ticket refusals and
 * the escaped untrusted origin. */
final class RequesterFlagsTest extends E2eTestCase
{
    private int $accountId = 0;
    private int $connectorTaskId = 0;
    private int $plainTaskId = 0;
    private int $workflowId = 0;
    private int $startStatusId = 0;

    /** The #51 world through the real forms + the #59 origin contract. The
     * intake pipeline (#24) does not exist yet, so the connector tickets seed
     * their origin fields directly - the display surface reads exactly those
     * columns. */
    private function seedConnectorWorld(): void
    {
        $admin = $this->adminSession();
        $pdo = TestServer::pdo();
        $admin->post('/?page=department_new', ['action' => 'save_department', 'id' => '0', 'name' => 'Requester Dept', 'description' => '#65 fixture.']);
        $dept = (int)$pdo->query("SELECT id FROM departments WHERE name='Requester Dept'")->fetchColumn();
        $admin->post('/?page=workflow_new', ['action' => 'save_workflow', 'id' => '0', 'name' => 'Requester Flow', 'description' => '#65 fixture.', 'department_id' => (string)$dept]);
        $this->workflowId = (int)$pdo->query("SELECT id FROM workflows WHERE name='Requester Flow'")->fetchColumn();
        $admin->post('/?page=workflow_edit&id=' . $this->workflowId, ['action' => 'create_workflow_status', 'id' => (string)$this->workflowId, 'name' => 'REQ START']);
        $this->startStatusId = (int)$pdo->query("SELECT s.id FROM statuses s JOIN workflow_statuses ws ON ws.status_id=s.id WHERE ws.workflow_id={$this->workflowId} AND s.name='REQ START'")->fetchColumn();

        $pdo->prepare('INSERT INTO messenger_accounts(name,adapter,enabled,credentials,department_id,workflow_id,start_status_id,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')
            ->execute(['bugs@example.com', 'email', 1, '{}', $dept, $this->workflowId, $this->startStatusId, 0, 0]);
        $this->accountId = (int)$pdo->query("SELECT id FROM messenger_accounts WHERE name='bugs@example.com'")->fetchColumn();
        $now = time();
        $ins = $pdo->prepare('INSERT INTO tasks(title,description,status_id,workflow_id,origin_account_id,origin_recipient,origin_name,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)');
        $ins->execute(['Bug from the outside', 'Reported through the connector', $this->startStatusId, $this->workflowId, $this->accountId, 'bugs@example.com', 'Outside Radek', $now, $now]);
        $this->connectorTaskId = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare('INSERT INTO tasks(title,description,status_id,workflow_id,created_at,updated_at) VALUES(?,?,?,?,?,?)');
        $ins->execute(['Plain board task', 'Staff-made, no origin', $this->startStatusId, $this->workflowId, $now, $now]);
        $this->plainTaskId = (int)$pdo->lastInsertId();
    }

    public function test_a_connector_ticket_shows_the_requester_and_a_plain_one_shows_none(): void
    {
        $this->seedConnectorWorld();
        $admin = $this->adminSession();
        $page = $admin->get('/?page=task&id=' . $this->connectorTaskId);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('<strong>Requester:</strong> Outside Radek'), 'The requester line renders with the display name.');
        $this->assertTrue($page->contains('&lt;bugs@example.com&gt;'), 'The sender address/chat id renders with the name.');
        $this->assertTrue($page->contains('via bugs@example.com'), 'The origin account renders as the via line.');
        $plain = $admin->get('/?page=task&id=' . $this->plainTaskId);
        $this->assertSame(200, $plain->status);
        $this->assertFalse($plain->contains('<strong>Requester:</strong>'), 'A plain ticket shows no requester line.');
        $this->assertFalse($plain->contains('Send to requester'), 'A plain ticket carries neither flag UI nor badges.');
    }

    public function test_the_comment_flag_saves_from_the_quick_box_and_toggles(): void
    {
        $this->seedConnectorWorld();
        $admin = $this->adminSession();
        // The checkbox renders on the connector ticket's comment box only.
        $page = $admin->get('/?page=task&id=' . $this->connectorTaskId);
        $this->assertTrue($page->contains('name="send_to_requester"'), 'The comment box carries the checkbox on a connector ticket.');
        // A comment saved with the checkbox lands flagged; the badge shows.
        $flagged = $admin->post('/?page=task&id=' . $this->connectorTaskId, [
            'action' => 'quick_task_changes', 'id' => (string)$this->connectorTaskId,
            'body' => 'Please ship the fix today', 'send_to_requester' => '1',
        ]);
        $this->assertSame(302, $flagged->status, 'The quick save redirects.');
        $row = TestServer::pdo()->query('SELECT send_to_requester FROM comments WHERE task_id=' . $this->connectorTaskId)->fetchColumn();
        $this->assertSame(1, (int)$row, 'The checkbox state stores with the comment.');
        $page = $admin->get('/?page=task&id=' . $this->connectorTaskId);
        $this->assertTrue($page->contains('Send to requester: on'), 'The per-comment toggle shows the flagged state.');
        $this->assertTrue($page->contains('text-bg-secondary'), 'The flagged badge renders.');
        // The toggle flips it off and writes the audit row.
        $commentId = (int)TestServer::pdo()->query('SELECT id FROM comments WHERE task_id=' . $this->connectorTaskId)->fetchColumn();
        $off = $admin->post('/?page=task&id=' . $this->connectorTaskId, [
            'action' => 'toggle_comment_requester', 'comment_id' => (string)$commentId,
        ]);
        $this->assertSame(302, $off->status);
        $row = (int)TestServer::pdo()->query('SELECT send_to_requester FROM comments WHERE id=' . $commentId)->fetchColumn();
        $this->assertSame(0, $row, 'The toggle turns the flag off.');
        $this->assertSame(1, (int)TestServer::pdo()->query("SELECT COUNT(*) FROM task_history WHERE task_id={$this->connectorTaskId} AND event='Comment requester flag'")->fetchColumn(), 'The flag flip leaves its audit row.');
        // A comment without the checkbox stores plain.
        $plain = $admin->post('/?page=task&id=' . $this->connectorTaskId, [
            'action' => 'quick_task_changes', 'id' => (string)$this->connectorTaskId, 'body' => 'internal note',
        ]);
        $this->assertSame(302, $plain->status);
        $row = TestServer::pdo()->query("SELECT send_to_requester FROM comments WHERE task_id={$this->connectorTaskId} AND body='internal note'")->fetchColumn();
        $this->assertSame(0, (int)$row, 'No checkbox, no flag.');
        // The full-save path (a status pick riding the same save) carries the
        // flag too - the comment saves with the field changes in one request.
        $withStatus = $admin->post('/?page=task&id=' . $this->connectorTaskId, [
            'action' => 'quick_task_changes', 'id' => (string)$this->connectorTaskId,
            'status_id' => (string)$this->startStatusId, 'body' => 'marked with the status save', 'send_to_requester' => '1',
        ]);
        $this->assertSame(302, $withStatus->status);
        $row = TestServer::pdo()->query("SELECT send_to_requester FROM comments WHERE task_id={$this->connectorTaskId} AND body='marked with the status save'")->fetchColumn();
        $this->assertSame(1, (int)$row, 'The flag stores on the status-carrying save too.');
    }

    public function test_the_archived_ticket_comment_form_still_flags(): void
    {
        $this->seedConnectorWorld();
        $admin = $this->adminSession();
        $admin->post('/?page=task&id=' . $this->connectorTaskId, ['action' => 'archive_task', 'id' => (string)$this->connectorTaskId]);
        $page = $admin->get('/?page=task&id=' . $this->connectorTaskId);
        $this->assertTrue($page->contains('id="tb-archived-send-flag"'), 'The archived ticket keeps its comment form with the checkbox.');
        $saved = $admin->post('/?page=task&id=' . $this->connectorTaskId, [
            'action' => 'comment', 'task_id' => (string)$this->connectorTaskId,
            'body' => 'flagged from the archive', 'send_to_requester' => '1',
        ]);
        $this->assertSame(302, $saved->status);
        $row = TestServer::pdo()->query("SELECT send_to_requester FROM comments WHERE task_id={$this->connectorTaskId} AND body='flagged from the archive'")->fetchColumn();
        $this->assertSame(1, (int)$row, 'The archived form flags through the same guard.');
    }

    public function test_a_crafted_flag_post_stores_plain_content_on_a_plain_ticket(): void
    {
        $this->seedConnectorWorld();
        $admin = $this->adminSession();
        // The plain ticket renders no checkbox; a crafted POST stores a plain
        // comment (the guard keeps the flag connector-only).
        $page = $admin->get('/?page=task&id=' . $this->plainTaskId);
        $this->assertFalse($page->contains('name="send_to_requester"'), 'No checkbox renders on a plain ticket.');
        $crafted = $admin->post('/?page=task&id=' . $this->plainTaskId, [
            'action' => 'quick_task_changes', 'id' => (string)$this->plainTaskId,
            'body' => 'trying to flag', 'send_to_requester' => '1',
        ]);
        $this->assertSame(302, $crafted->status);
        $row = TestServer::pdo()->query("SELECT send_to_requester FROM comments WHERE task_id={$this->plainTaskId}")->fetchColumn();
        $this->assertSame(0, (int)$row, 'The crafted flag is ignored on a plain ticket.');
    }

    public function test_flag_actions_refuse_on_a_plain_ticket(): void
    {
        $this->seedConnectorWorld();
        $admin = $this->adminSession();
        $admin->post('/?page=task&id=' . $this->plainTaskId, ['action' => 'quick_task_changes', 'id' => (string)$this->plainTaskId, 'body' => 'a comment to try to flag']);
        $commentId = (int)TestServer::pdo()->query("SELECT id FROM comments WHERE task_id={$this->plainTaskId}")->fetchColumn();
        $refused = $admin->post('/?page=task&id=' . $this->plainTaskId, ['action' => 'toggle_comment_requester', 'comment_id' => (string)$commentId]);
        $this->assertSame(200, $refused->status, 'The toggle is refused with the error page.');
        $this->assertTrue($refused->contains('Requester flags exist only on connector tickets.'), 'The refusal names the connector-only rule.');
        $row = (int)TestServer::pdo()->query("SELECT send_to_requester FROM comments WHERE id={$commentId}")->fetchColumn();
        $this->assertSame(0, $row, 'The refusal stores nothing.');
    }

    public function test_attachments_carry_and_toggle_the_flag(): void
    {
        $this->seedConnectorWorld();
        $admin = $this->adminSession();
        $tmp = tempnam(sys_get_temp_dir(), 'tb65') . '.txt';
        file_put_contents($tmp, 'the fix, shipped');
        try {
            // The upload form carries the checkbox on a connector ticket; a
            // flagged upload stores flagged.
            $page = $admin->get('/?page=task&id=' . $this->connectorTaskId);
            $this->assertTrue($page->contains('id="tb-upload-send-flag"'), 'The upload form carries the checkbox.');
            $up = $admin->upload('/?page=task&id=' . $this->connectorTaskId,
                ['action' => 'upload', 'task_id' => (string)$this->connectorTaskId, 'send_to_requester' => '1'],
                'file', $tmp, 'the-fix.txt', 'text/plain');
            $this->assertSame(302, $up->status, 'The upload redirects.');
            $row = TestServer::pdo()->query('SELECT send_to_requester, original_name FROM attachments WHERE task_id=' . $this->connectorTaskId)->fetch();
            $this->assertSame(1, (int)$row['send_to_requester'], 'The checkbox state stores with the attachment.');
            $page = $admin->get('/?page=task&id=' . $this->connectorTaskId);
            $this->assertTrue($page->contains('Send to requester: on'), 'The per-attachment toggle shows the flagged state.');
            // The toggle flips it off with its audit row.
            $attachmentId = (int)TestServer::pdo()->query('SELECT id FROM attachments WHERE task_id=' . $this->connectorTaskId)->fetchColumn();
            $off = $admin->post('/?page=task&id=' . $this->connectorTaskId, ['action' => 'toggle_attachment_requester', 'attachment_id' => (string)$attachmentId]);
            $this->assertSame(302, $off->status);
            $this->assertSame(0, (int)TestServer::pdo()->query("SELECT send_to_requester FROM attachments WHERE id={$attachmentId}")->fetchColumn());
            $this->assertSame(1, (int)TestServer::pdo()->query("SELECT COUNT(*) FROM task_history WHERE task_id={$this->connectorTaskId} AND event='Attachment requester flag'")->fetchColumn(), 'The attachment flag flip leaves its audit row.');
            // A plain ticket's upload ignores the crafted flag.
            $upPlain = $admin->upload('/?page=task&id=' . $this->plainTaskId,
                ['action' => 'upload', 'task_id' => (string)$this->plainTaskId, 'send_to_requester' => '1'],
                'file', $tmp, 'plain.txt', 'text/plain');
            $this->assertSame(302, $upPlain->status);
            $this->assertSame(0, (int)TestServer::pdo()->query("SELECT send_to_requester FROM attachments WHERE task_id={$this->plainTaskId}")->fetchColumn(), 'The crafted flag is ignored on a plain ticket.');
        } finally {
            @unlink($tmp);
        }
    }

    public function test_from_requester_comments_show_with_the_requesters_name(): void
    {
        $this->seedConnectorWorld();
        $admin = $this->adminSession();
        // The follow-up pipeline (#64) writes these; the display side (#65)
        // renders them - seeded here per the #59 contract.
        TestServer::pdo()->prepare('INSERT INTO comments(task_id,user_id,body,from_requester,created_at) VALUES(?,?,?,?,?)')
            ->execute([$this->connectorTaskId, null, 'any news on this?', 1, time()]);
        $page = $admin->get('/?page=task&id=' . $this->connectorTaskId);
        $this->assertTrue($page->contains('text-bg-info'), 'The requester badge renders on a from_requester comment.');
        $this->assertTrue($page->contains('Requester: Outside Radek'), 'The badge carries the requester\'s display name.');
    }

    public function test_untrusted_origin_content_renders_escaped(): void
    {
        $this->seedConnectorWorld();
        // The origin fields carry untrusted inbound content (v4 section 10).
        TestServer::pdo()->prepare('UPDATE tasks SET origin_name=? WHERE id=?')
            ->execute(['<script>alert(1)</script>', $this->connectorTaskId]);
        $admin = $this->adminSession();
        $page = $admin->get('/?page=task&id=' . $this->connectorTaskId);
        $this->assertSame(200, $page->status);
        $this->assertFalse($page->contains('<script>alert(1)</script>'), 'The raw script never renders.');
        $this->assertTrue($page->contains('&lt;script&gt;'), 'The name renders escaped.');
    }
}
