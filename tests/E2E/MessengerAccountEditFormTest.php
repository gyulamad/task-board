<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\HttpResponse;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #85: the messenger account edit surface renders ONE form per surface.
 * The account form closes before the sender-mapping card, so the Save account
 * button stays inside its own form whether or not the account already carries
 * sender mappings - the nested <form> markup (the per-mapping remove forms and
 * the add form used to render inside the account form) closed the outer form
 * early at the parser level, the Save account button ended up outside its form
 * and submitted nothing on every account that already carried a mapping (no
 * POST, no DB write, the #66 UAT repro). The mapping add/remove actions keep
 * their own endpoints and still work after the restructure.
 */
final class MessengerAccountEditFormTest extends E2eTestCase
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

    /** An admin, one saved email account and one mapped sender - the state in
     * which the #85 defect fired (the mapping sub-forms rendered). */
    private function accountWithMapping(): array
    {
        $admin = $this->adminSession();
        $routing = $this->seedRouting();
        $admin->post('/?page=messenger_edit', $this->emailPayload($routing));
        $id = $this->accountIdByName('contact@example.com');
        $this->assertGreaterThan(0, $id, 'The fixture account saves.');
        $mapped = $admin->post('/?page=messenger_edit&id=' . $id, [
            'action' => 'add_messenger_sender', 'id' => (string)$id,
            'address' => 'mapped-sender@example.com', 'user_id' => '1',
        ]);
        $this->assertSame(302, $mapped->status, 'The sender mapping adds through its own endpoint.');
        $senderId = (int)TestServer::pdo()->query("SELECT id FROM messenger_senders WHERE account_id = " . $id . " AND address = 'mapped-sender@example.com'")->fetchColumn();
        $this->assertGreaterThan(0, $senderId, 'The mapped sender row exists.');
        return [$admin, $id, $senderId, $routing];
    }

    /** The account edit render (the raw response). */
    private function editPage(AppSession $admin, int $id): HttpResponse
    {
        $page = $admin->get('/?page=messenger_edit&id=' . $id);
        $this->assertSame(200, $page->status, 'The account edit page renders.');
        return $page;
    }

    /** The account edit render as a DOM document (libxml noise suppressed -
     * loadHTML only needs the tree, not validity). */
    private function editDom(AppSession $admin, int $id): DOMDocument
    {
        $dom = new DOMDocument();
        $prior = libxml_use_internal_errors(true);
        $dom->loadHTML($this->editPage($admin, $id)->body);
        libxml_clear_errors();
        libxml_use_internal_errors($prior);
        return $dom;
    }

    /** The one form whose hidden action is save_messenger_account. */
    private function accountForm(DOMDocument $dom): DOMElement
    {
        $xpath = new DOMXPath($dom);
        $forms = $xpath->query('//form[.//input[@name="action" and @value="save_messenger_account"]]');
        $this->assertSame(1, $forms->length, 'Exactly one account form renders on the edit page.');
        /** @var DOMElement $form */
        $form = $forms->item(0);
        return $form;
    }

    private function formContains(DOMNode $outer, DOMNode $candidate): bool
    {
        foreach ($outer->getElementsByTagName('form') as $nested) {
            if ($nested->isSameNode($candidate)) return true;
        }
        return false;
    }

    /** AC1, markup half: the account form nests no <form> - the HTML parser
     * closes an open form at the first nested form open tag, so any nested
     * markup detached the Save account button that followed. */
    public function test_the_edit_render_nests_no_form_inside_the_account_form(): void
    {
        [$admin, $id] = $this->accountWithMapping();
        $this->assertTrue($this->editPage($admin, $id)->contains('mapped-sender@example.com'), 'The mapping row renders on the edit page (the defect fired exactly once the mapping sub-forms rendered).');
        $dom = $this->editDom($admin, $id);

        $accountForm = $this->accountForm($dom);
        $this->assertSame(0, $accountForm->getElementsByTagName('form')->length, 'No nested <form> inside the account form - nested markup closed the outer form early and detached the Save account button (the #85 defect).');

        // Page-wide: no form nests inside any form anywhere on the surface.
        foreach ($dom->getElementsByTagName('form') as $form) {
            $this->assertSame(0, $form->getElementsByTagName('form')->length, 'No form nests inside another form anywhere on the account edit render.');
        }

        // The mapping surface renders as the account form's sibling, not a child.
        $xpath = new DOMXPath($dom);
        $addForm = $xpath->query('//form[.//input[@name="action" and @value="add_messenger_sender"]]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $addForm, 'The add-mapping form renders on the edit page.');
        $this->assertFalse($this->formContains($accountForm, $addForm), 'The add-mapping form is not the account form\'s child.');
    }

    /** AC1, ownership half: the Save account button belongs to the account
     * form (a real browser would fire the save POST from it). */
    public function test_the_save_account_button_belongs_to_the_account_form(): void
    {
        [$admin, $id] = $this->accountWithMapping();
        $dom = $this->editDom($admin, $id);
        $accountForm = $this->accountForm($dom);
        $save = null;
        foreach ($accountForm->getElementsByTagName('button') as $button) {
            if (trim($button->textContent) === 'Save account') { $save = $button; break; }
        }
        $this->assertInstanceOf(DOMElement::class, $save, 'The Save account button renders INSIDE the account form (it submitted nothing when the nested mapping markup detached it).');
        // The action endpoints stay where they belong: the mapping add form
        // and the per-mapping remove forms carry their own <form> elements.
        $xpath = new DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//form[.//input[@name="action" and @value="add_messenger_sender"]]')->length, 'The add-mapping form renders exactly once.');
        $this->assertSame(1, $xpath->query('//form[.//input[@name="action" and @value="delete_messenger_sender"]]')->length, 'The mapped sender\'s remove form renders with its own form element.');
    }

    /** AC1, DB half + AC2: the save POST really updates the row on an account
     * that already carries a mapping, and the mapping endpoints keep working
     * after the restructure. */
    public function test_saving_an_account_that_already_carries_a_mapping_updates_the_row(): void
    {
        [$admin, $id, $senderId, $routing] = $this->accountWithMapping();
        $renamed = $admin->post('/?page=messenger_edit', $this->emailPayload($routing, 'renamed@example.com', ['id' => (string)$id]));
        $this->assertSame(302, $renamed->status, 'The account save POST fires and redirects with a mapping present. Body: ' . substr($renamed->body, 0, 300));
        $row = TestServer::pdo()->query('SELECT name, enabled, accept_outsiders FROM messenger_accounts WHERE id=' . $id)->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('renamed@example.com', (string)$row['name'], 'The account row really updates (the #85 defect silently dropped the save).');
        $this->assertSame(1, (int)$row['enabled'], 'The enabled flag survives the restructured save.');
        $this->assertSame(1, (int)$row['accept_outsiders'], 'The intake flag survives the restructured save.');
        $this->assertSame(1, (int)TestServer::pdo()->query("SELECT COUNT(*) FROM messenger_senders WHERE id=" . $senderId)->fetchColumn(), 'The existing mapping survives the account save.');

        // AC2: the remove endpoint keeps working after the restructure.
        $removed = $admin->post('/?page=messenger_edit&id=' . $id, [
            'action' => 'delete_messenger_sender', 'id' => (string)$id, 'sender_id' => (string)$senderId,
        ]);
        $this->assertSame(302, $removed->status, 'The remove endpoint answers.');
        $this->assertSame(0, (int)TestServer::pdo()->query("SELECT COUNT(*) FROM messenger_senders WHERE id=" . $senderId)->fetchColumn(), 'The remove endpoint really deletes the mapping row.');

        // AC2: the add endpoint keeps working after the restructure.
        $reAdded = $admin->post('/?page=messenger_edit&id=' . $id, [
            'action' => 'add_messenger_sender', 'id' => (string)$id,
            'address' => 'second-sender@example.com', 'user_id' => '1',
        ]);
        $this->assertSame(302, $reAdded->status, 'The add endpoint answers after the remove.');
        $this->assertSame(1, (int)TestServer::pdo()->query("SELECT COUNT(*) FROM messenger_senders WHERE account_id=" . $id . " AND address = 'second-sender@example.com'")->fetchColumn(), 'The add endpoint really inserts the mapping row.');
    }
}
