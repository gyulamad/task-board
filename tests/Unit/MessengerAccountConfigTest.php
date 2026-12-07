<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';
require_once dirname(__DIR__, 2) . '/src/messenger.php';

/**
 * Task #61 (connector epic #18, v4 item 3): the account config follow-up -
 * the intake flag, the default ticket type, the notification sender and the
 * sender mapping, validated in tb_messenger_validate_account() so the page,
 * the tests and the pipelines answer the SAME rules.
 *
 * Pinned here, pure (SQLite, no server): the routing chain is required ONLY
 * for intake accounts (accept_outsiders on) while every provided id still
 * gets its consistency checks, the default ticket type must belong to the
 * account's workflow (and needs the workflow picked first), the notification
 * sender must be an existing messenger account, the record carries all three
 * config values to the save, the sender mapping refuses duplicates with the
 * friendly sentence and stays scoped to its account, and routability means
 * intake + full chain.
 */
final class MessengerAccountConfigTest extends TestCase
{
    private PDO $pdo;
    private string $dbFile;
    private array $routing;

    protected function setUp(): void
    {
        $this->dbFile = sys_get_temp_dir() . '/task-board-61-account-config-' . getmypid() . '-' . uniqid() . '.sqlite';
        Schema::createSqlite($this->dbFile);
        $this->pdo = new PDO('sqlite:' . $this->dbFile);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA foreign_keys=ON');
        $this->routing = $this->seedRouting();
    }

    protected function tearDown(): void
    {
        unset($this->pdo);
        @unlink($this->dbFile);
    }

    /** Department "Marketing" + workflow + two member statuses, one of another department. */
    private function seedRouting(): array
    {
        $pdo = $this->pdo;
        $pdo->exec("INSERT INTO departments(name,created_at,updated_at) VALUES('Marketing',0,0)");
        $pdo->exec("INSERT INTO departments(name,created_at,updated_at) VALUES('Operations',0,0)");
        // #52: the installer seed owns the low ids - resolve every link by
        // name, never by a hardcoded id.
        $pdo->exec("INSERT INTO workflows(name,dept_scope,department_id,created_at,updated_at) SELECT 'Marketing kanban',1,id,0,0 FROM departments WHERE name='Marketing'");
        $pdo->exec("INSERT INTO workflows(name,dept_scope,department_id,created_at,updated_at) SELECT 'Ops kanban',2,id,0,0 FROM departments WHERE name='Operations'");
        $pdo->exec("INSERT INTO statuses(name,sort_order,is_default_start) VALUES('Connector inbox',1,1)");
        $pdo->exec("INSERT INTO statuses(name,sort_order) VALUES('Connector working',2)");
        $pdo->exec("INSERT INTO statuses(name,sort_order) VALUES('Ops start',1)");
        $pdo->exec("INSERT INTO ticket_types(department_id,dept_scope,name,sort_order,created_at) SELECT id,id,'Bug',1,0 FROM departments WHERE name='Marketing'");
        $pdo->exec("INSERT INTO ticket_types(department_id,dept_scope,name,sort_order,created_at) SELECT id,id,'Ops request',1,0 FROM departments WHERE name='Operations'");
        $wf = (int)$pdo->query("SELECT id FROM workflows WHERE name='Marketing kanban'")->fetchColumn();
        $start = (int)$pdo->query("SELECT id FROM statuses WHERE name='Connector inbox'")->fetchColumn();
        $pdo->prepare('INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES(?,?,1)')->execute([$wf, $start]);
        return [
            'dept' => (int)$pdo->query("SELECT id FROM departments WHERE name='Marketing'")->fetchColumn(),
            'wf' => $wf, 'start' => $start,
            'otherWf' => (int)$pdo->query("SELECT id FROM workflows WHERE name='Ops kanban'")->fetchColumn(),
            'type' => (int)$pdo->query("SELECT id FROM ticket_types WHERE name='Bug'")->fetchColumn(),
            'foreignType' => (int)$pdo->query("SELECT id FROM ticket_types WHERE name='Ops request'")->fetchColumn(),
        ];
    }

    /** A full valid intake input (the #20 email fixture with the #61 flags). */
    private function intakeInput(): array
    {
        return [
            'name' => 'contact@example.com',
            'adapter' => 'email',
            'enabled' => true,
            'accept_outsiders' => '1',
            'credentials' => [
                'imap_host' => 'imap.example.com', 'imap_port' => '993', 'imap_user' => 'contact@example.com',
                'imap_password' => 'secret-pass', 'smtp_host' => 'smtp.example.com', 'smtp_port' => '587',
                'smtp_user' => 'contact@example.com', 'smtp_password' => 'secret-pass', 'from_address' => 'contact@example.com',
            ],
            'department_id' => (string)$this->routing['dept'],
            'workflow_id' => (string)$this->routing['wf'],
            'start_status_id' => (string)$this->routing['start'],
            'default_ticket_type_id' => '0',
            'notify_sender_id' => '0',
        ];
    }

    private function seedAccount(string $name = 'notify@example.com'): int
    {
        $record = tb_messenger_validate_account($this->pdo, [
            'name' => $name, 'adapter' => 'telegram', 'enabled' => true,
            'credentials' => ['bot_token' => '123:abc'],
        ], 0)['record'];
        return tb_messenger_account_save($this->pdo, $record, 0);
    }

    public function test_an_intake_account_requires_the_whole_routing_chain(): void
    {
        $input = $this->intakeInput();
        $input['department_id'] = '0'; $input['workflow_id'] = '0'; $input['start_status_id'] = '0';
        $errors = tb_messenger_validate_account($this->pdo, $input, 0)['errors'];
        $this->assertStringContainsString('Pick the department the account routes into (required for an intake account - accept outsiders is on).', implode(' ', $errors));
        $this->assertStringContainsString('Pick the workflow that receives the tickets (required for an intake account - accept outsiders is on).', implode(' ', $errors));
        $this->assertStringContainsString('Pick the start status the tickets land in (required for an intake account - accept outsiders is on).', implode(' ', $errors));
    }

    public function test_a_non_intake_account_saves_chain_free_and_the_provided_ids_still_check(): void
    {
        // No accept_outsiders key = the outbound-only shape: the chain may be
        // empty and nothing complains.
        $input = $this->intakeInput();
        unset($input['accept_outsiders'], $input['department_id'], $input['workflow_id'], $input['start_status_id']);
        $validated = tb_messenger_validate_account($this->pdo, $input, 0);
        $this->assertSame([], $validated['errors'], 'A non-intake account needs no chain.');
        $this->assertSame(0, $validated['record']['accept_outsiders']);
        $this->assertNull($validated['record']['department_id']);

        // A foreign workflow still refuses, intake or not: the ids that ARE
        // provided keep their consistency checks.
        $input['department_id'] = (string)$this->routing['dept'];
        $input['workflow_id'] = (string)$this->routing['otherWf'];
        $this->assertContains('The picked workflow is not filed under the picked department.', tb_messenger_validate_account($this->pdo, $input, 0)['errors']);
    }

    public function test_the_default_ticket_type_must_belong_to_the_workflows_types(): void
    {
        $input = $this->intakeInput();
        $input['default_ticket_type_id'] = (string)$this->routing['foreignType'];
        $this->assertContains('The picked default ticket type does not belong to the picked department.', tb_messenger_validate_account($this->pdo, $input, 0)['errors']);

        $input['default_ticket_type_id'] = '424242';
        $this->assertContains('The picked default ticket type does not exist.', tb_messenger_validate_account($this->pdo, $input, 0)['errors']);

        $typeOnly = $this->intakeInput();
        unset($typeOnly['department_id'], $typeOnly['workflow_id'], $typeOnly['start_status_id'], $typeOnly['accept_outsiders']);
        $typeOnly['default_ticket_type_id'] = (string)$this->routing['type'];
        $this->assertContains("Pick the department before the default ticket type - the type must belong to the account's department.", tb_messenger_validate_account($this->pdo, $typeOnly, 0)['errors']);
    }

    public function test_the_notify_target_must_be_an_existing_mapped_sender_and_the_record_carries_all_three(): void
    {
        $input = $this->intakeInput();
        $input['notify_sender_id'] = '424242';
        $this->assertContains('The picked notification sender mapping does not exist.', tb_messenger_validate_account($this->pdo, $input, 0)['errors']);

        // The #66 reconcile (option (a)): the notify target is a mapped
        // sender row - the unit pick rides a messenger_senders row (the
        // row the #66 helper joins), not the account id.
        $notifyAccountId = $this->seedAccount('notify-rider@example.com');
        $this->pdo->exec('INSERT INTO messenger_senders(account_id, address, user_id, created_at) VALUES(' . $notifyAccountId . ", 'admin-notify@example.com', NULL, 0)");
        $notifyId = (int)$this->pdo->query("SELECT id FROM messenger_senders WHERE address = 'admin-notify@example.com'")->fetchColumn();
        $input['notify_sender_id'] = (string)$notifyId;
        $input['default_ticket_type_id'] = (string)$this->routing['type'];
        $validated = tb_messenger_validate_account($this->pdo, $input, 0);
        $this->assertSame([], $validated['errors'], 'A full valid intake config answers clean. Errors: ' . implode(' ', $validated['errors']));
        $id = tb_messenger_account_save($this->pdo, $validated['record'], 0);
        $row = tb_messenger_account_find($this->pdo, $id);
        $this->assertSame(1, (int)$row['accept_outsiders'], 'The intake flag stores.');
        $this->assertSame($this->routing['type'], (int)$row['default_ticket_type_id'], 'The default ticket type stores.');
        $this->assertSame($notifyId, (int)$row['notify_sender_id'], 'The notify target stores.');
    }

    public function test_the_sender_mapping_is_scoped_and_refuses_duplicates(): void
    {
        $this->pdo->exec("INSERT INTO users(username, password_hash, display_name, role, created_at) VALUES('admin', 'x', 'Administrator', 'admin', 0)");
        $this->seedAccount('mapped@example.com');
        $accountId = $this->seedAccount('owner@example.com');
        tb_messenger_sender_add($this->pdo, $accountId, 'Requester@Example.com', 1);
        $rows = tb_messenger_senders_for($this->pdo, $accountId);
        $this->assertCount(1, $rows);
        $this->assertSame('requester@example.com', $rows[0]['address'], 'The address stores lower-cased: the follow-up matcher compares case-insensitively.');
        $this->assertSame('Administrator', $rows[0]['user_display_name']);

        try {
            tb_messenger_sender_add($this->pdo, $accountId, 'requester@example.com', 1);
            $this->fail('The UNIQUE pair must refuse a duplicate with the friendly sentence.');
        } catch (RuntimeException $e) {
            $this->assertSame('This address is already mapped for this account.', $e->getMessage());
        }

        // The blank and oversize addresses answer sentences, not PDO traces.
        try { tb_messenger_sender_add($this->pdo, $accountId, '   ', 1); $this->fail('An empty address refuses.'); }
        catch (RuntimeException $e) { $this->assertSame('The sender address is required.', $e->getMessage()); }
        try { tb_messenger_sender_add($this->pdo, $accountId, str_repeat('x', 256), 1); $this->fail('An oversize address refuses.'); }
        catch (RuntimeException $e) { $this->assertSame('The sender address must be 255 characters or fewer.', $e->getMessage()); }
        try { tb_messenger_sender_add($this->pdo, $accountId, 'other@example.com', 424242); $this->fail('An unknown user refuses.'); }
        catch (RuntimeException $e) { $this->assertSame('The picked board user does not exist.', $e->getMessage()); }

        // The delete is scoped to its account: a wrong account id removes
        // nothing.
        tb_messenger_sender_delete($this->pdo, (int)$rows[0]['id'], $accountId + 123);
        $this->assertCount(1, tb_messenger_senders_for($this->pdo, $accountId), 'A foreign account id cannot delete the mapping.');
        tb_messenger_sender_delete($this->pdo, (int)$rows[0]['id'], $accountId);
        $this->assertCount(0, tb_messenger_senders_for($this->pdo, $accountId));
    }

    public function test_routability_means_intake_plus_full_chain(): void
    {
        $input = $this->intakeInput();
        $id = tb_messenger_account_save($this->pdo, tb_messenger_validate_account($this->pdo, $input, 0)['record'], 0);
        $this->assertTrue(tb_messenger_account_is_routable(tb_messenger_account_find($this->pdo, $id)), 'An intake account with its full chain routes.');

        // The same chain with the intake flag off is NOT an intake route.
        $input['name'] = 'outbound@example.com';
        $input['accept_outsiders'] = '';
        $outboundId = tb_messenger_account_save($this->pdo, tb_messenger_validate_account($this->pdo, $input, 0)['record'], 0);
        $this->assertFalse(tb_messenger_account_is_routable(tb_messenger_account_find($this->pdo, $outboundId)), 'A non-intake account is skipped by the poller by design (#61).');

        // An intake account whose chain lost a link is unroutable (the FK
        // cleared it) - the skip stays silent, never an error.
        $this->pdo->exec('UPDATE messenger_accounts SET start_status_id = NULL WHERE id = ' . $id);
        $this->assertFalse(tb_messenger_account_is_routable(tb_messenger_account_find($this->pdo, $id)), 'An incomplete chain skips the account, not an error.');
    }
}
