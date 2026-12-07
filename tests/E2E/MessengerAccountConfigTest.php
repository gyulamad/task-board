<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #61 (connector epic #18, v4 item 3): the account config follow-up end
 * to end through the real admin forms - the intake flag (default on on the
 * create form, stored), the default ticket type and the notification sender
 * (both optional, both validated against the account's own workflow / the
 * other accounts), and the sender mapping CRUD (address or chat id -> board
 * user, the UNIQUE pair answering with the friendly sentence, the remove
 * scoped to its account). The admin gate holds on the new actions; the
 * secrets discipline is untouched (pinned by MessengerAccountsTest).
 */
final class MessengerAccountConfigTest extends E2eTestCase
{
    /** Department "Marketing" + workflow + statuses + one ticket type for the workflow. */
    private function seedRouting(): array
    {
        $pdo = TestServer::pdo();
        // The #51 required-relations world: the boot-time General bootstrap
        // occupies the low ids, so the fixtures read every id back instead of
        // assuming 1/2 (the same re-cut MessengerAccountsTest needed).
        $pdo->exec("INSERT INTO departments(name,created_at,updated_at) VALUES('Marketing',0,0)");
        $pdo->exec("INSERT INTO departments(name,created_at,updated_at) VALUES('Operations',0,0)");
        $deptM = (int)$pdo->query("SELECT id FROM departments WHERE name='Marketing'")->fetchColumn();
        $deptO = (int)$pdo->query("SELECT id FROM departments WHERE name='Operations'")->fetchColumn();
        $pdo->prepare("INSERT INTO workflows(name,dept_scope,department_id,created_at,updated_at) VALUES('Marketing kanban',?,?,0,0)")->execute([$deptM, $deptM]);
        $pdo->prepare("INSERT INTO workflows(name,dept_scope,department_id,created_at,updated_at) VALUES('Ops kanban',?,?,0,0)")->execute([$deptO, $deptO]);
        $wf = (int)$pdo->query("SELECT id FROM workflows WHERE name='Marketing kanban'")->fetchColumn();
        $pdo->exec("INSERT INTO statuses(name,sort_order,is_default_start) VALUES('Connector inbox',1,1)");
        $pdo->exec("INSERT INTO statuses(name,sort_order) VALUES('Connector working',2)");
        $pdo->exec("INSERT INTO statuses(name,sort_order) VALUES('Ops start',1)");
        $start = (int)$pdo->query("SELECT id FROM statuses WHERE name='Connector inbox'")->fetchColumn();
        $pdo->prepare('INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES(?,?,1)')->execute([$wf, $start]);
        $pdo->prepare("INSERT INTO ticket_types(department_id,dept_scope,name,sort_order,created_at) VALUES(?,?,'Bug',1,0)")->execute([$deptM, $deptM]);
        return [
            'dept' => $deptM, 'wf' => $wf, 'start' => $start,
            'type' => (int)$pdo->query("SELECT id FROM ticket_types WHERE name='Bug'")->fetchColumn(),
        ];
    }

    /** A complete email account form payload (the #20 fixture). */
    private function emailPayload(array $routing, string $name = 'contact@example.com', array $overrides = []): array
    {
        return $overrides + [
            'action' => 'save_messenger_account',
            'id' => '0',
            'name' => $name,
            'adapter' => 'email',
            'enabled' => '1',
            'accept_outsiders' => '1',
            'credentials[imap_host]' => 'imap.example.com',
            'credentials[imap_port]' => '993',
            'credentials[imap_user]' => 'contact@example.com',
            'credentials[imap_password]' => 'email-secret-pass',
            'credentials[smtp_host]' => 'smtp.example.com',
            'credentials[smtp_port]' => '587',
            'credentials[smtp_user]' => 'contact@example.com',
            'credentials[smtp_password]' => 'smtp-secret-pass',
            'credentials[from_address]' => $name,
            'department_id' => (string)$routing['dept'],
            'workflow_id' => (string)$routing['wf'],
            'start_status_id' => (string)$routing['start'],
            'default_ticket_type_id' => (string)$routing['type'],
        ];
    }

    private function accountIdByName(string $name): int
    {
        $s = TestServer::pdo()->prepare('SELECT id FROM messenger_accounts WHERE name=?');
        $s->execute([$name]);
        return (int)$s->fetchColumn();
    }

    public function test_the_create_form_defaults_accept_outsiders_on(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=messenger_edit');
        $this->assertSame(200, $page->status);
        // The #61 default: a NEW account is an intake account unless the
        // admin unticks the box (the stored rows of a pre-#61 board keep
        // their conservative 0 and the admin flips them explicitly).
        $this->assertTrue($page->contains('name="accept_outsiders"'), 'The intake flag renders on the account form.');
        $this->assertTrue((bool)preg_match('/name="accept_outsiders"[^>]*checked/', $page->body), 'The intake flag defaults to checked on a create.');
        $this->assertTrue($page->contains('name="default_ticket_type_id"'), 'The default ticket type picker renders.');
        $this->assertTrue($page->contains('name="notify_sender_id"'), 'The notification sender picker renders.');
    }

    public function test_a_full_intake_config_saves_through_the_real_form(): void
    {
        $admin = $this->adminSession();
        $routing = $this->seedRouting();
        $admin->post('/?page=messenger_edit', $this->emailPayload($routing, 'notify-bot@example.com', [
            'accept_outsiders' => '', 'department_id' => '0', 'workflow_id' => '0', 'start_status_id' => '0', 'default_ticket_type_id' => '0',
        ]));
        // The #66 reconcile (option (a)): the notify target is a mapped
        // sender row - the fixture maps a sender on the bot account through
        // the real UI action and the edit save stores that row id (AC5).
        $notifyBotId = $this->accountIdByName('notify-bot@example.com');
        $mapped = $admin->post('/?page=messenger_edit&id=' . $notifyBotId, [
            'action' => 'add_messenger_sender', 'id' => (string)$notifyBotId,
            'address' => 'admin-notify@example.com', 'user_id' => '1',
        ]);
        $this->assertSame(302, $mapped->status, 'The bot sender mapping redirects. Body: ' . substr($mapped->body, 0, 300));
        $notifyId = (int)TestServer::pdo()->query("SELECT id FROM messenger_senders WHERE account_id = " . $notifyBotId . " AND address = 'admin-notify@example.com'")->fetchColumn();
        $this->assertGreaterThan(0, $notifyId, 'The bot senders row exists for the notify pick.');

        $admin->get('/?page=messenger_edit');
        $created = $admin->post('/?page=messenger_edit', $this->emailPayload($routing) + ['notify_sender_id' => (string)$notifyId]);
        $this->assertSame(302, $created->status, 'A valid intake config redirects. Body: ' . substr($created->body, 0, 400));
        $id = $this->accountIdByName('contact@example.com');
        $row = TestServer::pdo()->query('SELECT * FROM messenger_accounts WHERE id=' . $id)->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(1, (int)$row['accept_outsiders'], 'The intake flag stores.');
        $this->assertSame($routing['type'], (int)$row['default_ticket_type_id'], 'The default ticket type stores.');
        $this->assertSame($notifyId, (int)$row['notify_sender_id'], 'The notify target stores.');

        // The edit page renders the stored picks and the notify picker
        // excludes the account itself (no self-notification).
        $edit = $admin->get('/?page=messenger_edit&id=' . $id);
        $this->assertTrue($edit->contains('value="' . $routing['type'] . '" selected'), 'The stored ticket type rides back.');
        $this->assertTrue($edit->contains('value="' . $notifyId . '" selected'), 'The stored notify target rides back.');
        // The notify picker (scoped to its own <select>) never offers a
        // sender row that rides the account itself - no self-notification
        // loop (the #66 reconcile: the options are mapped sender rows now).
        $selfMap = $admin->post('/?page=messenger_edit&id=' . $id, [
            'action' => 'add_messenger_sender', 'id' => (string)$id,
            'address' => 'self-ride@example.com', 'user_id' => '1',
        ]);
        $this->assertSame(302, $selfMap->status, 'The own-account sender mapping redirects.');
        $selfRowId = (int)TestServer::pdo()->query("SELECT id FROM messenger_senders WHERE account_id = " . $id . " AND address = 'self-ride@example.com'")->fetchColumn();
        $edit = $admin->get('/?page=messenger_edit&id=' . $id);
        $selStart = (int)strpos($edit->body, 'id="messenger-notify"');
        $selEnd = (int)strpos($edit->body, '</select>', $selStart);
        $notifySelect = substr($edit->body, $selStart, $selEnd - $selStart);
        $this->assertStringNotContainsString('value="' . $selfRowId . '"', $notifySelect, 'The account never offers its own senders rows as its notify target.');
        $this->assertStringContainsString('value="' . $notifyId . '"', $notifySelect, 'The bot senders row stays offered for the stored pick.');
        $this->assertTrue($edit->contains('Bug'), 'The workflow ticket type renders in the picker.');
    }

    public function test_the_sender_mapping_round_trips_through_the_real_forms(): void
    {
        $admin = $this->adminSession();
        $routing = $this->seedRouting();
        $admin->post('/?page=messenger_edit', $this->emailPayload($routing));
        $id = $this->accountIdByName('contact@example.com');

        $mapped = $admin->post('/?page=messenger_edit&id=' . $id, [
            'action' => 'add_messenger_sender', 'id' => (string)$id,
            'address' => 'Requester@Example.com', 'user_id' => '1',
        ]);
        $this->assertSame(302, $mapped->status, 'A valid mapping redirects. Body: ' . substr($mapped->body, 0, 300));
        $edit = $admin->get('/?page=messenger_edit&id=' . $id);
        $this->assertTrue($edit->contains('requester@example.com'), 'The mapping renders on the account page.');
        $this->assertTrue($edit->contains('Administrator'), 'The mapped user renders.');

        // The duplicate answers the friendly sentence on a 200 re-render.
        $dup = $admin->post('/?page=messenger_edit&id=' . $id, [
            'action' => 'add_messenger_sender', 'id' => (string)$id,
            'address' => 'requester@example.com', 'user_id' => '1',
        ]);
        $this->assertSame(200, $dup->status);
        $this->assertTrue($dup->contains('This address is already mapped for this account.'), 'The friendly duplicate message renders.');

        // The remove deletes exactly its own mapping.
        $senderId = (int)TestServer::pdo()->query('SELECT id FROM messenger_senders WHERE account_id=' . $id)->fetchColumn();
        $removed = $admin->post('/?page=messenger_edit&id=' . $id, [
            'action' => 'delete_messenger_sender', 'id' => (string)$id, 'sender_id' => (string)$senderId,
        ]);
        $this->assertSame(302, $removed->status);
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM messenger_senders WHERE account_id=' . $id)->fetchColumn(), 'The mapping is gone.');
    }

    public function test_the_admin_gate_holds_on_the_new_actions_and_pages(): void
    {
        $admin = $this->adminSession();
        $routing = $this->seedRouting();
        $admin->post('/?page=messenger_edit', $this->emailPayload($routing));
        $id = $this->accountIdByName('contact@example.com');

        $bob = $this->createUser('bob');
        $page = $bob->get('/?page=messenger_edit');
        $this->assertSame(403, $page->status, 'The account page stays admin-only.');
        $denied = $bob->post('/?page=messenger_edit&id=' . $id, [
            'action' => 'add_messenger_sender', 'id' => (string)$id, 'address' => 'x@example.com', 'user_id' => '1',
        ]);
        $this->assertSame(403, $denied->status, 'The add action refuses a non-admin before any work.');
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM messenger_senders')->fetchColumn(), 'Nothing was mapped.');
    }

    private function createUser(string $username): AppSession
    {
        $this->adminSession();
        $response = $this->admin->post('/?page=users', [
            'action' => 'add_user', 'username' => $username, 'display_name' => ucfirst($username),
            'password' => $username . 'Pass12345', 'role' => 'user',
        ]);
        $this->assertSame(302, $response->status, 'Creating the test user must succeed.');
        return new AppSession($username, $username . 'Pass12345');
    }
}
