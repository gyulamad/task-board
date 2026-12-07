<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #20: the messenger accounts admin area - the configuration layer of
 * the messenger abstraction (connector epic #18). The pages are the only
 * surface the config lives through: the list with the routing chain and
 * the credentials summary per row, the create/edit form with the adapter
 * registry's credential fields and the department -> workflow -> start
 * status routing, both behind the same is_admin() gate the other
 * Administration entries sit behind.
 *
 * The suite covers: the CRUD lifecycle through the real forms (create ->
 * edit page, list renders the routing chain, rename, disable, delete),
 * the validation answers (missing credentials, unknown adapter, foreign
 * department's workflow, non-member status) with the input kept (#294),
 * the secret discipline (a stored secret is never echoed back, an empty
 * secret field on edit keeps the stored value), the admin-only gate on
 * the pages and on the save/delete actions, and the schema self-heal.
 */
final class MessengerAccountsTest extends E2eTestCase
{
    /**
     * Seeds the routing chain directly (this task's subject is the account
     * config, not the department/workflow CRUD those pages own): department
     * "Marketing" with workflow "Marketing kanban" carrying To Do (the
     * flagged start) and In Progress, plus a second department "Operations"
     * with its own workflow and status for the foreign-pick refusals.
     *
     * @return array{dept: int, wf: int, start: int, progress: int, otherDept: int, otherWf: int, otherStatus: int}
     */
    private function seedRouting(): array
    {
        $pdo = TestServer::pdo();
        $pdo->exec("INSERT INTO departments(name,created_at,updated_at) VALUES('Marketing',0,0)");
        $dept = (int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO departments(name,created_at,updated_at) VALUES('Operations',0,0)");
        $otherDept = (int)$pdo->lastInsertId();
        // #52: the installer owns ids 1.. - the department link resolves by
        // name, not by a hardcoded id (the seed's ids are not the fixture's).
        $pdo->exec("INSERT INTO workflows(name,dept_scope,department_id,created_at,updated_at) SELECT 'Marketing kanban',1,id,0,0 FROM departments WHERE name='Marketing'");
        $pdo->exec("INSERT INTO workflows(name,dept_scope,department_id,created_at,updated_at) SELECT 'Ops kanban',2,id,0,0 FROM departments WHERE name='Operations'");
        $pdo->exec("INSERT INTO statuses(name,sort_order,is_default_start) VALUES('Connector inbox',1,1)");
        $pdo->exec("INSERT INTO statuses(name,sort_order) VALUES('Connector working',2)");
        $pdo->exec("INSERT INTO statuses(name,sort_order) VALUES('Ops start',1)");
        $wf = (int)$pdo->query("SELECT id FROM workflows WHERE name='Marketing kanban'")->fetchColumn();
        $start = (int)$pdo->query("SELECT id FROM statuses WHERE name='Connector inbox'")->fetchColumn();
        $progress = (int)$pdo->query("SELECT id FROM statuses WHERE name='Connector working'")->fetchColumn();
        $otherWf = (int)$pdo->query("SELECT id FROM workflows WHERE name='Ops kanban'")->fetchColumn();
        $otherStatus = (int)$pdo->query("SELECT id FROM statuses WHERE name='Ops start'")->fetchColumn();
        $pdo->prepare('INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES(?,?,1)')->execute([$wf, $start]);
        $pdo->prepare('INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES(?,?,2)')->execute([$wf, $progress]);
        $pdo->prepare('INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES(?,?,1)')->execute([$otherWf, $otherStatus]);
        return ['dept' => $dept, 'wf' => $wf, 'start' => $start, 'progress' => $progress, 'otherDept' => $otherDept, 'otherWf' => $otherWf, 'otherStatus' => $otherStatus];
    }

    /** A complete email account form payload routed into the seeded chain. */
    private function emailPayload(array $routing, string $name = 'contact@example.com'): array
    {
        return [
            'action' => 'save_messenger_account',
            'id' => '0',
            'name' => $name,
            'adapter' => 'email',
            'enabled' => '1',
            'credentials[imap_host]' => 'imap.example.com',
            'credentials[imap_port]' => '993',
            'credentials[imap_user]' => 'contact@example.com',
            'credentials[imap_password]' => 'email-secret-pass',
            'credentials[smtp_host]' => 'smtp.example.com',
            'credentials[smtp_port]' => '587',
            'credentials[smtp_user]' => 'contact@example.com',
            'credentials[smtp_password]' => 'smtp-secret-pass',
            'credentials[from_address]' => 'contact@example.com',
            'department_id' => (string)$routing['dept'],
            'workflow_id' => (string)$routing['wf'],
            'start_status_id' => (string)$routing['start'],
        ];
    }

    private function accountIdByName(string $name): int
    {
        $row = TestServer::pdo()->prepare('SELECT id FROM messenger_accounts WHERE name=?');
        $row->execute([$name]);
        $id = $row->fetchColumn();
        $row->closeCursor();   // drain: release the read lock before the next HTTP round-trip
        $this->assertNotFalse($id, 'The account should have been stored.');
        return (int)$id;
    }

    public function test_the_crud_lifecycle_through_the_real_forms(): void
    {
        $admin = $this->adminSession();
        $routing = $this->seedRouting();

        // The administration menu carries the entry for the admins.
        $board = $admin->get('/?page=kanban');
        $this->assertSame(200, $board->status);
        $this->assertTrue($board->contains('Messenger accounts'), 'The Administration menu lists the new page.');

        // Create: the redirect lands on the account's edit page.
        $admin->get('/?page=messenger_edit');
        $created = $admin->post('/?page=messenger_edit', $this->emailPayload($routing));
        $this->assertSame(302, $created->status, 'A valid create redirects to the edit page. Body: ' . substr($created->body, 0, 400));
        $id = $this->accountIdByName('contact@example.com');

        // The edit page renders the stored state; the secrets stay hidden.
        $edit = $admin->get('/?page=messenger_edit&id=' . $id);
        $this->assertSame(200, $edit->status);
        $this->assertTrue($edit->contains('contact@example.com'));
        $this->assertTrue($edit->contains('imap.example.com'), 'Non-secret settings ride back into the fields.');
        $this->assertFalse($edit->contains('email-secret-pass'), 'A stored secret is never echoed back.');
        $this->assertTrue($edit->contains('leave empty on a save to keep the stored value'), 'The edit form says the secret-keeping contract.');

        // The list renders the routing chain and the credentials summary.
        $list = $admin->get('/?page=messenger');
        $this->assertSame(200, $list->status);
        $this->assertTrue($list->contains('contact@example.com'));
        $this->assertTrue($list->contains('Email (IMAP in / SMTP out)'), 'The adapter label renders.');
        $this->assertTrue($list->contains('Marketing'), 'The routing chain renders: department');
        $this->assertTrue($list->contains('Marketing kanban'), '... workflow');
        $this->assertTrue($list->contains('Connector inbox'), '... start status.');
        $this->assertTrue($list->contains('9 of 9 required settings stored'), 'The credentials summary counts the required settings.');

        // Edit: rename, disable - the secret fields stay empty on purpose.
        $renamed = $admin->post('/?page=messenger_edit&id=' . $id, [
            'action' => 'save_messenger_account',
            'id' => (string)$id,
            'name' => 'support@example.com',
            'adapter' => 'email',
            'credentials[imap_host]' => 'imap.example.com',
            'credentials[imap_port]' => '993',
            'credentials[imap_user]' => 'support@example.com',
            'credentials[imap_password]' => '',
            'credentials[smtp_host]' => 'smtp.example.com',
            'credentials[smtp_port]' => '587',
            'credentials[smtp_user]' => 'support@example.com',
            'credentials[smtp_password]' => '',
            'credentials[from_address]' => 'support@example.com',
            'department_id' => (string)$routing['dept'],
            'workflow_id' => (string)$routing['wf'],
            'start_status_id' => (string)$routing['start'],
        ]);
        $this->assertSame(302, $renamed->status, 'The edit save with empty secrets passes - they keep the stored values.');
        $row = TestServer::pdo()->prepare('SELECT name, credentials FROM messenger_accounts WHERE id=?');
        $row->execute([$id]);
        $stored = $row->fetch();
        $row->closeCursor();   // drain: an open SELECT statement holds the SQLite read lock, and the next server-side write would wait on it
        $this->assertSame('support@example.com', $stored['name']);
        $this->assertStringContainsString('email-secret-pass', (string)$stored['credentials'], 'The stored secrets survived the save that re-typed nothing.');
        $this->assertStringContainsString('support@example.com', (string)$stored['credentials'], 'The re-typed non-secret settings saved.');

        // Delete: the row goes, nothing else is touched.
        $deleted = $admin->post('/?page=messenger', ['action' => 'delete_messenger_account', 'id' => (string)$id]);
        $this->assertSame(302, $deleted->status);
        $gone = TestServer::pdo()->prepare('SELECT COUNT(*) FROM messenger_accounts WHERE id=?');
        $gone->execute([$id]);
        $this->assertSame(0, (int)$gone->fetchColumn(), 'The delete removed the account row.');
        $gone->closeCursor();   // drain: the next GET carries server-side writes (last_seen refresh) that need the write lock
        $list = $admin->get('/?page=messenger');
        $this->assertFalse($list->contains('support@example.com'), 'The list no longer shows the deleted account.');
    }

    public function test_the_form_answers_with_the_friendly_validation_errors_and_keeps_the_input(): void
    {
        $admin = $this->adminSession();
        $routing = $this->seedRouting();

        // Nothing filled, INTAKE on (the create form's default, #61): the
        // routing trio is answered in one pass, each sentence naming why the
        // chain is required - the intake flag is what demands it.
        $admin->get('/?page=messenger_edit');
        $failed = $admin->post('/?page=messenger_edit', [
            'action' => 'save_messenger_account',
            'id' => '0',
            'name' => '',
            'adapter' => 'email',
            'accept_outsiders' => '1',
        ]);
        $this->assertSame(200, $failed->status, 'A failed save re-renders the form (no redirect).');
        $this->assertTrue($failed->contains('The account name is required.'), 'The identity error renders.');
        $this->assertTrue($failed->contains('Pick the department the account routes into (required for an intake account - accept outsiders is on).'), 'The routing errors render with the #61 intake wording.');
        $this->assertTrue($failed->contains('The IMAP host setting is required for the email adapter.'), 'The credential errors render.');

        // The same blank create as a NON-intake account (#61): the routing
        // chain becomes optional - no routing sentence fires, the identity
        // and credential errors stay.
        $outbound = $admin->post('/?page=messenger_edit', [
            'action' => 'save_messenger_account',
            'id' => '0',
            'name' => '',
            'adapter' => 'email',
        ]);
        $this->assertSame(200, $outbound->status);
        $this->assertTrue($outbound->contains('The account name is required.'));
        $this->assertFalse($outbound->contains('Pick the department the account routes into'), 'A non-intake account is not asked for the routing chain (#61).');

        // A half-filled create keeps the typed values on the re-render (#294);
        // INTAKE on (the form's default) so the chain question still fires.
        $half = $admin->post('/?page=messenger_edit', [
            'action' => 'save_messenger_account',
            'id' => '0',
            'name' => 'kept-name@example.com',
            'adapter' => 'email',
            'credentials[imap_host]' => 'imap.example.com',
            'department_id' => (string)$routing['dept'],
            'accept_outsiders' => '1',
        ]);
        $this->assertTrue($half->contains('value="kept-name@example.com"'), 'The typed name rides back.');
        $this->assertTrue($half->contains('value="imap.example.com"'), 'The typed non-secret credential rides back.');
        $this->assertTrue($half->contains('Pick the workflow that receives the tickets (required for an intake account - accept outsiders is on).'), 'The missing workflow is answered (#61 intake wording).');

        // The foreign-pick refusals: a workflow of another department, a
        // status of another workflow.
        $foreign = $admin->post('/?page=messenger_edit', [
            'action' => 'save_messenger_account',
            'id' => '0',
            'name' => 'foreign@example.com',
            'adapter' => 'email',
            'credentials[imap_host]' => 'imap.example.com',
            'credentials[imap_port]' => '993',
            'credentials[imap_user]' => 'u',
            'credentials[imap_password]' => 'p',
            'credentials[smtp_host]' => 'smtp.example.com',
            'credentials[smtp_port]' => '587',
            'credentials[smtp_user]' => 'u',
            'credentials[smtp_password]' => 'p',
            'credentials[from_address]' => 'foreign@example.com',
            'department_id' => (string)$routing['dept'],
            'workflow_id' => (string)$routing['otherWf'],
            'start_status_id' => (string)$routing['start'],
        ]);
        $this->assertTrue($foreign->contains('The picked workflow is not filed under the picked department.'), 'A foreign department\'s workflow is refused.');
        $foreignStatus = $admin->post('/?page=messenger_edit', [
            'action' => 'save_messenger_account',
            'id' => '0',
            'name' => 'foreign@example.com',
            'adapter' => 'email',
            'credentials[imap_host]' => 'imap.example.com',
            'credentials[imap_port]' => '993',
            'credentials[imap_user]' => 'u',
            'credentials[imap_password]' => 'p',
            'credentials[smtp_host]' => 'smtp.example.com',
            'credentials[smtp_port]' => '587',
            'credentials[smtp_user]' => 'u',
            'credentials[smtp_password]' => 'p',
            'credentials[from_address]' => 'foreign@example.com',
            'department_id' => (string)$routing['dept'],
            'workflow_id' => (string)$routing['wf'],
            'start_status_id' => (string)$routing['otherStatus'],
        ]);
        $this->assertTrue($foreignStatus->contains('The picked status does not belong to the picked workflow.'), 'A foreign workflow\'s status is refused.');

        // An unknown adapter type answers with the registry's known set.
        $unknown = $admin->post('/?page=messenger_edit', [
            'action' => 'save_messenger_account',
            'id' => '0',
            'name' => 'sms-account',
            'adapter' => 'sms',
        ]);
        $this->assertTrue($unknown->contains('Choose a known adapter type (one of: email, telegram).'), 'The unknown adapter names the known set.');

        // The duplicate name is refused with the friendly message.
        $admin->post('/?page=messenger_edit', $this->emailPayload($routing));
        $dup = $admin->post('/?page=messenger_edit', $this->emailPayload($routing, 'contact@example.com'));
        $this->assertTrue($dup->contains('A messenger account with this name already exists.'), 'The duplicate answers with the friendly message.');

        // None of the failed posts stored anything but the one valid create.
        $count = TestServer::pdo()->query('SELECT COUNT(*) FROM messenger_accounts')->fetchColumn();
        $this->assertSame(1, (int)$count, 'Exactly the valid create persisted.');
    }

    public function test_only_administrators_reach_the_pages_and_the_actions(): void
    {
        $admin = $this->adminSession();
        $routing = $this->seedRouting();
        $admin->post('/?page=messenger_edit', $this->emailPayload($routing));

        // The plain user's menu carries no messenger entry and the pages 403.
        $worker = $this->plainUserSession($admin);
        $board = $worker->get('/?page=kanban');
        $this->assertFalse($board->contains('Messenger accounts'), 'The Administration entry stays admin-only.');
        $list = $worker->get('/?page=messenger');
        $this->assertSame(403, $list->status);
        $edit = $worker->get('/?page=messenger_edit');
        $this->assertSame(403, $edit->status);

        // The save action refuses a non-admin POST too: the action throws,
        // and the page gate answers 403 before anything renders - nothing
        // stores either way.
        $worker->get('/?page=kanban');
        $smuggled = $worker->post('/?page=messenger_edit', $this->emailPayload($routing, 'smuggled@example.com'));
        $this->assertSame(403, $smuggled->status, 'The page gate answers 403 to a non-admin.');
        $count = TestServer::pdo()->prepare('SELECT COUNT(*) FROM messenger_accounts WHERE name=?');
        $count->execute(['smuggled@example.com']);
        $this->assertSame(0, (int)$count->fetchColumn(), 'The smuggled create stored nothing.');
        $count->closeCursor();
    }

    public function test_a_deployment_without_the_table_self_heals_on_the_first_request(): void
    {
        $admin = $this->adminSession();
        $routing = $this->seedRouting();

        // The pre-#20 deployment shape: no messenger_accounts table at all.
        $pdo = TestServer::pdo();
        if (TestServer::dbMode() === 'mysql') {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            $pdo->exec('DROP TABLE messenger_accounts');
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        } else {
            $pdo->exec('PRAGMA foreign_keys=OFF');
            $pdo->exec('DROP TABLE messenger_accounts');
            $pdo->exec('PRAGMA foreign_keys=ON');
        }

        // The first request recreates the table (the schema self-heal) and
        // the pages then work without any manual upgrade step.
        $list = $admin->get('/?page=messenger');
        $this->assertSame(200, $list->status, 'The self-healed board renders the accounts page.');
        if (TestServer::dbMode() !== 'mysql') {
            $exists = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='messenger_accounts'")->fetchColumn();
            $this->assertSame('messenger_accounts', (string)$exists, 'The self-heal recreated the table.');
        }
        $created = $admin->post('/?page=messenger_edit', $this->emailPayload($routing, 'after-heal@example.com'));
        $this->assertSame(302, $created->status, 'The self-healed config accepts a create.');
    }

    /** Creates a plain (non-admin) user through the real users page and returns their session. */
    private function plainUserSession(AppSession $admin, string $name = 'worker'): AppSession
    {
        $password = 'WorkerPass1234';
        $admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => $name,
            'display_name' => ucfirst($name),
            'password' => $password,
            'role' => 'user',
        ]);
        return new AppSession($name, $password);
    }
}
