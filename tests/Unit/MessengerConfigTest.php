<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';
require_once dirname(__DIR__, 2) . '/src/messenger.php';

/**
 * Task #20: the messenger abstraction's interface and accounts/routing
 * config - the contract the connector epic (#18) builds on. The unit side
 * pins the pieces the pipelines and adapters will be written against:
 *
 * - the adapter registry: which adapter types exist and which credential
 *   fields each one declares (the single source the form, the validation
 *   and the tests share),
 * - the interface contract: connect / receive / send with attachments on
 *   BOTH directions, exercised through a real implementing double (not a
 *   mock: the messages actually flow through the contract),
 * - MessengerMessage: the normalized inbound shape fromArray -> toArray
 *   round-trips, and malformed adapter payloads degrade to empty fields
 *   instead of blowing up the inbound pipeline (#24),
 * - the account validation: credentials checked field-by-field against
 *   the picked adapter's specs (required, unknown keys, email shape,
 *   numeric bounds, length caps) and the routing chain checked against
 *   the real department -> workflow -> start status tables - every rule
 *   answering with its exact friendly message, because the admin form
 *   shows them verbatim and the #294-style keep-the-input pass leans on
 *   them being complete,
 * - the start-status resolver: the flagged Start default when it belongs
 *   to the workflow, else the workflow's first column by display order.
 */
final class MessengerConfigTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $dbFile = '';

    protected function tearDown(): void
    {
        $this->pdo = null;
        if ($this->dbFile !== '' && is_file($this->dbFile)) {
            unlink($this->dbFile);
        }
        $this->dbFile = '';
    }

    /** The real schema in a throwaway SQLite file (FKs on, the harness's own converter). */
    private function pdo(): PDO
    {
        if ($this->pdo === null) {
            $this->dbFile = sys_get_temp_dir() . '/tb-messenger-unit-' . getmypid() . '-' . bin2hex(random_bytes(3)) . '.sqlite';
            Schema::createSqlite($this->dbFile);
            $this->pdo = new PDO('sqlite:' . $this->dbFile);
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->pdo->exec('PRAGMA foreign_keys=ON');
        }
        return $this->pdo;
    }

    /**
     * Seeds two departments, two workflows and three statuses (each status
     * belongs to exactly one workflow - the #268 rule) on top of the fresh
     * schema. The schema's own seed rows (TODO / IN PROGRESS / DONE, and the
     * #52 General project that references them) are cleared first: a unit
     * test for the resolver wants a board it built itself, not the
     * installer's defaults. Returns the captured ids.
     *
     * @return array{dept: int, wf: int, start: int, progress: int, otherDept: int, otherWf: int, otherStart: int}
     */
    private function seedRouting(): array
    {
        $pdo = $this->pdo();
        $pdo->exec('DELETE FROM workflow_statuses');
        $pdo->exec('DELETE FROM projects');
        $pdo->exec('DELETE FROM statuses');
        $pdo->exec("INSERT INTO departments(name,created_at,updated_at) VALUES('Marketing',0,0)");
        $pdo->exec("INSERT INTO departments(name,created_at,updated_at) VALUES('Operations',0,0)");
        // The #52 bootstrap department occupies id 1, so the seeded rows file
        // themselves by captured id - a hardcoded department_id would file
        // the workflow under the wrong department and the routing validator
        // would refuse the chain.
        $dept = (int)$pdo->query("SELECT id FROM departments WHERE name='Marketing'")->fetchColumn();
        $otherDept = (int)$pdo->query("SELECT id FROM departments WHERE name='Operations'")->fetchColumn();
        $pdo->prepare("INSERT INTO workflows(name,dept_scope,department_id,created_at,updated_at) VALUES('Marketing kanban',1,?,0,0)")->execute([$dept]);
        $pdo->prepare("INSERT INTO workflows(name,dept_scope,department_id,created_at,updated_at) VALUES('Ops kanban',2,?,0,0)")->execute([$otherDept]);
        $wf = (int)$pdo->query("SELECT id FROM workflows WHERE name='Marketing kanban'")->fetchColumn();
        $otherWf = (int)$pdo->query("SELECT id FROM workflows WHERE name='Ops kanban'")->fetchColumn();
        $pdo->exec("INSERT INTO statuses(name,sort_order,is_default_start) VALUES('To Do',1,1)");
        $pdo->exec("INSERT INTO statuses(name,sort_order) VALUES('In Progress',2)");
        $pdo->exec("INSERT INTO statuses(name,sort_order) VALUES('Other Start',1)");
        $start = (int)$pdo->query("SELECT id FROM statuses WHERE name='To Do'")->fetchColumn();
        $progress = (int)$pdo->query("SELECT id FROM statuses WHERE name='In Progress'")->fetchColumn();
        $otherStart = (int)$pdo->query("SELECT id FROM statuses WHERE name='Other Start'")->fetchColumn();
        $pdo->prepare('INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES(?,?,1)')->execute([$wf, $start]);
        $pdo->prepare('INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES(?,?,2)')->execute([$wf, $progress]);
        $pdo->prepare('INSERT INTO workflow_statuses(workflow_id,status_id,sort_order) VALUES(?,?,1)')->execute([$otherWf, $otherStart]);
        return ['dept' => $dept, 'wf' => $wf, 'start' => $start, 'progress' => $progress, 'otherDept' => $otherDept, 'otherWf' => $otherWf, 'otherStart' => $otherStart];
    }

    /** A complete email account input routed into the seeded chain. */
    private function emailInput(array $routing): array
    {
        return [
            'name' => 'contact@example.com',
            'adapter' => 'email',
            'enabled' => true,
            'credentials' => [
                'imap_host' => 'imap.example.com',
                'imap_port' => '993',
                'imap_user' => 'contact@example.com',
                'imap_password' => 'secret-pass',
                'smtp_host' => 'smtp.example.com',
                'smtp_port' => '587',
                'smtp_user' => 'contact@example.com',
                'smtp_password' => 'secret-pass',
                'from_address' => 'contact@example.com',
            ],
            'department_id' => $routing['dept'],
            'workflow_id' => $routing['wf'],
            'start_status_id' => $routing['start'],
            // #61: these fixture accounts are intake accounts (accept
            // outsiders on, the form's default) - the routability contract
            // this suite pins is intake + full chain.
            'accept_outsiders' => '1',
        ];
    }

    // --- the adapter registry ---

    public function test_the_registry_declares_email_and_telegram(): void
    {
        $types = tb_messenger_adapter_types();
        $this->assertSame(['email', 'telegram'], array_keys($types), 'The MVP spec fixes exactly two adapters.');
        $this->assertSame('Email (IMAP in / SMTP out)', $types['email']['label']);
        $this->assertSame('Telegram (Bot API)', $types['telegram']['label']);
    }

    public function test_email_declares_the_full_imap_smtp_field_set(): void
    {
        $fields = tb_messenger_adapter_types()['email']['fields'];
        foreach (['imap_host', 'imap_port', 'imap_user', 'imap_password', 'smtp_host', 'smtp_port', 'smtp_user', 'smtp_password', 'from_address'] as $requiredKey) {
            $this->assertTrue($fields[$requiredKey]['required'] ?? false, $requiredKey . ' is required for the email adapter.');
        }
        $this->assertFalse($fields['imap_mailbox']['required'], 'The mailbox defaults (INBOX) server-side, so the field stays optional.');
        $this->assertSame('secret', $fields['imap_password']['kind'], 'Passwords render as password inputs and never echo back.');
        $this->assertSame('email', $fields['from_address']['kind'], 'The From address is format-checked.');
    }

    public function test_telegram_declares_token_and_optional_interval(): void
    {
        $fields = tb_messenger_adapter_types()['telegram']['fields'];
        $this->assertTrue($fields['bot_token']['required']);
        $this->assertFalse($fields['poll_interval']['required'], 'The adapter ships a default interval; the config may tune it.');
    }

    // --- the interface contract (a real double, messages actually flow) ---

    public function test_the_interface_contract_connect_receive_send_with_attachments(): void
    {
        $adapter = new class implements \MessengerInterface {
            public bool $connected = false;
            /** @var list<array<string, mixed>> */
            public array $inbound = [];
            /** @var list<array<string, mixed>> */
            public array $sent = [];

            public function connect(): bool
            {
                $this->connected = true;
                return true;
            }

            public function receive(): array
            {
                if (!$this->connected) return [];
                $messages = $this->inbound;
                $this->inbound = [];
                return array_map(fn(array $m): \MessengerMessage => \MessengerMessage::fromArray($m), $messages);
            }

            public function send(string $recipient, string $subject, string $body, array $attachments = []): bool
            {
                if (!$this->connected) return false;
                $this->sent[] = ['recipient' => $recipient, 'subject' => $subject, 'body' => $body, 'attachments' => $attachments];
                return true;
            }
        };

        $this->assertFalse($adapter->receive() !== [] || $adapter->send('a@b.c', 's', 'b') === true, 'Nothing flows before connect().');
        $adapter->inbound[] = ['sender' => 'jane@example.org', 'subject' => 'Fixture order', 'body' => 'Two gizmos, see attached.', 'attachments' => [['name' => 'order.txt', 'content' => '2x gizmo', 'content_type' => 'text/plain']]];

        $this->assertTrue($adapter->connect());
        $received = $adapter->receive();
        $this->assertCount(1, $received, 'The poll hands out the queued messages.');
        $this->assertInstanceOf(\MessengerMessage::class, $received[0]);
        $this->assertSame('jane@example.org', $received[0]->sender());
        $this->assertSame('order.txt', $received[0]->attachments()[0]['name'], 'Inbound attachments ride the message.');
        $this->assertSame([], $adapter->receive(), 'A drained poll answers empty - no new messages is a normal state.');

        $ok = $adapter->send('jane@example.org', 'Re: Fixture order', 'Received as #42.', [['name' => 'receipt.txt', 'content' => 'ok', 'content_type' => 'text/plain']]);
        $this->assertTrue($ok, 'Outbound send with attachments succeeds on a connected adapter.');
        $this->assertSame('jane@example.org', $adapter->sent[0]['recipient']);
        $this->assertSame('receipt.txt', $adapter->sent[0]['attachments'][0]['name'], 'Outbound attachments ride the send - the same shape inbound carries back.');
    }

    public function test_the_interface_signature_matches_the_spec(): void
    {
        $reflection = new \ReflectionClass(\MessengerInterface::class);
        $receive = $reflection->getMethod('receive');
        $this->assertSame([], $receive->getParameters(), 'receive() takes no arguments - one poll, the adapter owns its stream.');
        $send = $reflection->getMethod('send');
        $this->assertSame(['recipient', 'subject', 'body', 'attachments'], array_map(fn($p): string => $p->getName(), $send->getParameters()), 'The spec fixes send(recipient, subject, body, attachments).');
        $this->assertSame('bool', (string)$send->getReturnType(), 'send() answers true/false - adapters never throw for the plain rejected state.');
        $this->assertSame('bool', (string)$reflection->getMethod('connect')->getReturnType());
        $this->assertTrue($reflection->getMethod('receive')->hasReturnType());
    }

    // --- MessengerMessage normalization ---

    public function test_messenger_message_round_trips_with_attachments(): void
    {
        $message = new \MessengerMessage('jane@example.org', 'Subject', 'Body', [['name' => 'a.txt', 'content' => 'A', 'content_type' => 'text/plain']]);
        $array = $message->toArray();
        $this->assertSame(['sender' => 'jane@example.org', 'subject' => 'Subject', 'body' => 'Body', 'attachments' => [['name' => 'a.txt', 'content' => 'A', 'content_type' => 'text/plain']], 'externalId' => '', 'authResult' => '', 'autoReplyMarkers' => [], 'inReplyTo' => '', 'references' => '', 'originName' => ''], $array, 'the v4 section 5 metadata keys ride with empty defaults on a bare message (task #22; the #24 requester name joins the shape)');
        $rebuilt = \MessengerMessage::fromArray($array);
        $this->assertSame($array, $rebuilt->toArray(), 'fromArray -> toArray carries every field through unchanged.');
    }

    public function test_messenger_message_round_trips_the_v4_metadata(): void
    {
        // Task #22 (spec v4 section 5): externalId, the raw authentication
        // result, the loop-guard markers and the follow-up headers ride the
        // value object and survive the fromArray -> toArray round trip.
        $data = [
            'sender' => 'jane@example.org',
            'subject' => 'Subject',
            'body' => 'Body',
            'attachments' => [],
            'externalId' => '<u1@example.org>',
            'authResult' => 'mx; spf=pass',
            'autoReplyMarkers' => ['Auto-Submitted' => 'auto-generated', 'bad' => 42],
            'inReplyTo' => '<board-12@x10.mx>',
            'references' => '<board-12@x10.mx>',
            'originName' => '',
        ];
        $rebuilt = \MessengerMessage::fromArray($data);
        $this->assertSame('<u1@example.org>', $rebuilt->externalId());
        $this->assertSame('mx; spf=pass', $rebuilt->authResult());
        $this->assertSame(['Auto-Submitted' => 'auto-generated'], $rebuilt->autoReplyMarkers(), 'non-string or empty marker entries drop');
        $this->assertSame('<board-12@x10.mx>', $rebuilt->inReplyTo());
        $this->assertSame('<board-12@x10.mx>', $rebuilt->references());
        unset($data['autoReplyMarkers']['bad']);
        $this->assertSame($data, $rebuilt->toArray(), 'the metadata round trips unchanged (the bad marker entry dropped)');
    }

    public function test_messenger_message_degrades_malformed_payloads_to_empty_fields(): void
    {
        $message = \MessengerMessage::fromArray(['sender' => 42, 'subject' => null, 'attachments' => 'not-a-list']);
        $this->assertSame('', $message->sender(), 'A non-string sender degrades to empty instead of a TypeError in the pipeline.');
        $this->assertSame('', $message->subject());
        $this->assertSame('', $message->body());
        $this->assertSame([], $message->attachments());
        $message = \MessengerMessage::fromArray(['attachments' => [['name' => 'ok.txt', 'content' => 'x'], ['bogus' => true], 'string-entry']]);
        $this->assertCount(1, $message->attachments(), 'Attachment entries without name+content drop; the well-formed one survives.');
    }

    // --- credentials decode/encode ---

    public function test_credentials_decode_answers_null_for_non_object_json(): void
    {
        $this->assertSame([], tb_messenger_credentials_decode(null), 'No stored payload means no settings, not an error.');
        $this->assertSame([], tb_messenger_credentials_decode(''));
        $this->assertSame(['imap_host' => 'h'], tb_messenger_credentials_decode('{"imap_host":"h"}'));
        $this->assertNull(tb_messenger_credentials_decode('{broken'), 'Invalid JSON is the caller\'s friendly error, never a warning.');
        $this->assertNull(tb_messenger_credentials_decode('"scalar"'));
        $this->assertNull(tb_messenger_credentials_decode('[1,2]'), 'A list is not a credentials object.');
    }

    // --- account validation ---

    public function test_a_valid_email_account_passes_and_normalizes(): void
    {
        $routing = $this->seedRouting();
        $result = tb_messenger_validate_account($this->pdo(), $this->emailInput($routing), 0);
        $this->assertSame([], $result['errors'], 'A complete account validates clean: ' . implode(' | ', $result['errors']));
        $this->assertSame('contact@example.com', $result['record']['name']);
        $this->assertSame(1, $result['record']['enabled']);
        $this->assertSame($routing['dept'], $result['record']['department_id']);
        $stored = tb_messenger_credentials_decode($result['record']['credentials']);
        $this->assertSame('imap.example.com', $stored['imap_host'], 'The credentials ride the record as the storage JSON.');
    }

    public function test_a_valid_telegram_account_needs_only_the_token(): void
    {
        $routing = $this->seedRouting();
        $result = tb_messenger_validate_account($this->pdo(), [
            'name' => 'alerts-bot',
            'adapter' => 'telegram',
            'enabled' => false,
            'credentials' => ['bot_token' => '12345:AA-test-token'],
            'department_id' => $routing['dept'],
            'workflow_id' => $routing['wf'],
            'start_status_id' => $routing['start'],
        ], 0);
        $this->assertSame([], $result['errors'], 'The optional interval stays out of the record when not set: ' . implode(' | ', $result['errors']));
        $this->assertSame(0, $result['record']['enabled'], 'enabled=false stores 0.');
    }

    public function test_each_missing_required_credential_answers_its_own_message(): void
    {
        $routing = $this->seedRouting();
        $input = $this->emailInput($routing);
        unset($input['credentials']['imap_host'], $input['credentials']['smtp_port']);
        $input['credentials']['from_address'] = '';
        $result = tb_messenger_validate_account($this->pdo(), $input, 0);
        $this->assertContains('The IMAP host setting is required for the email adapter.', $result['errors']);
        $this->assertContains('The SMTP port setting is required for the email adapter.', $result['errors']);
        $this->assertContains('The From address setting is required for the email adapter.', $result['errors']);
        $this->assertCount(3, $result['errors'], 'Exactly the three dropped settings are reported.');
    }

    public function test_unknown_credential_keys_are_rejected_with_the_key_named(): void
    {
        $routing = $this->seedRouting();
        $input = $this->emailInput($routing);
        $input['credentials']['host'] = 'typo-target';
        $result = tb_messenger_validate_account($this->pdo(), $input, 0);
        $this->assertContains('The email adapter does not know the setting "host".', $result['errors'], 'A typo silently dropped would configure an adapter that never sees the value.');
    }

    public function test_credential_shapes_are_checked(): void
    {
        $routing = $this->seedRouting();
        $input = $this->emailInput($routing);
        $input['credentials']['imap_port'] = 'not-a-number';
        $input['credentials']['from_address'] = 'not-an-email';
        $input['credentials']['imap_user'] = str_repeat('x', 201);
        $result = tb_messenger_validate_account($this->pdo(), $input, 0);
        $this->assertContains('The IMAP port setting must be a whole number of at least 1.', $result['errors']);
        $this->assertContains('The From address setting must be a valid email address.', $result['errors']);
        $this->assertContains('The IMAP user setting must be 200 characters or fewer.', $result['errors']);
    }

    public function test_the_identity_rules(): void
    {
        $routing = $this->seedRouting();
        $pdo = $this->pdo();
        $input = $this->emailInput($routing);
        $input['name'] = '';
        $this->assertContains('The account name is required.', tb_messenger_validate_account($pdo, $input, 0)['errors']);
        $input['name'] = str_repeat('n', 121);
        $this->assertContains('The account name must be 120 characters or fewer.', tb_messenger_validate_account($pdo, $input, 0)['errors']);
        $input['name'] = 'contact@example.com';
        tb_messenger_account_save($pdo, tb_messenger_validate_account($pdo, $input, 0)['record'], 0);
        $this->assertContains('A messenger account with this name already exists.', tb_messenger_validate_account($pdo, $input, 0)['errors']);
        $this->assertNotContains('A messenger account with this name already exists.', tb_messenger_validate_account($pdo, $input, 1)['errors'], 'The row itself passes the uniqueness check on edit.');
        $input['adapter'] = 'sms';
        $this->assertContains('Choose a known adapter type (one of: email, telegram).', tb_messenger_validate_account($pdo, $input, 1)['errors']);
    }

    public function test_the_routing_chain_is_validated_against_the_real_tables(): void
    {
        $routing = $this->seedRouting();
        $pdo = $this->pdo();
        $input = $this->emailInput($routing);
        $input['department_id'] = 0; $input['workflow_id'] = 0; $input['start_status_id'] = 0;
        $this->assertSame(
            ['Pick the department the account routes into (required for an intake account - accept outsiders is on).', 'Pick the workflow that receives the tickets (required for an intake account - accept outsiders is on).', 'Pick the start status the tickets land in (required for an intake account - accept outsiders is on).'],
            tb_messenger_validate_account($pdo, $input, 0)['errors'],
            'An empty chain on an intake account answers all three picks at once (#61 wording).'
        );
        $input = $this->emailInput($routing);
        $input['department_id'] = $routing['otherDept'];
        $this->assertContains('The picked workflow is not filed under the picked department.', tb_messenger_validate_account($pdo, $input, 0)['errors'], 'An account pointed at a foreign department\'s workflow would route tickets nowhere the account claims.');
        $input = $this->emailInput($routing);
        $input['start_status_id'] = $routing['otherStart'];
        $this->assertContains('The picked status does not belong to the picked workflow.', tb_messenger_validate_account($pdo, $input, 0)['errors'], 'A status of another workflow is never a start status of this one.');
        $input = $this->emailInput($routing);
        $input['department_id'] = 999; $input['workflow_id'] = 999;
        $result = tb_messenger_validate_account($pdo, $input, 0);
        $this->assertContains('The picked workflow does not exist.', $result['errors']);
    }

    // --- persistence + the start status resolver ---

    public function test_save_find_list_delete_round_trip(): void
    {
        $routing = $this->seedRouting();
        $pdo = $this->pdo();
        $id = tb_messenger_account_save($pdo, tb_messenger_validate_account($pdo, $this->emailInput($routing), 0)['record'], 0);
        $this->assertGreaterThan(0, $id);
        $found = tb_messenger_account_find($pdo, $id);
        $this->assertSame('contact@example.com', $found['name']);
        $this->assertNull(tb_messenger_account_find($pdo, 0), 'Out-of-range ids answer null.');
        $list = tb_messenger_accounts_list($pdo);
        $this->assertCount(1, $list);
        $this->assertSame('Marketing', $list[0]['department_name'], 'The list resolves the routing chain to names.');
        $this->assertSame('To Do', $list[0]['start_status_name']);
        $this->assertTrue(tb_messenger_account_is_routable($list[0]));
        tb_messenger_account_delete($pdo, $id);
        $this->assertNull(tb_messenger_account_find($pdo, $id));
    }

    public function test_a_deleted_routing_target_leaves_the_row_unroutable(): void
    {
        $routing = $this->seedRouting();
        $pdo = $this->pdo();
        $id = tb_messenger_account_save($pdo, tb_messenger_validate_account($pdo, $this->emailInput($routing), 0)['record'], 0);
        $pdo->exec('DELETE FROM statuses WHERE id = ' . $routing['start']);
        $row = tb_messenger_account_find($pdo, $id);
        $this->assertNull($row['start_status_id'], 'The FK clears the link (ON DELETE SET NULL) - the row survives.');
        $this->assertFalse(tb_messenger_account_is_routable($row), 'The list flags the account until an admin re-points it.');
    }

    public function test_the_start_status_resolver_prefers_the_flag_then_the_first_column(): void
    {
        $routing = $this->seedRouting();
        $pdo = $this->pdo();
        $this->assertSame($routing['start'], tb_messenger_start_status_for($pdo, $routing['wf']), 'The board\'s flagged Start default (a member of THIS workflow) wins.');
        $pdo->exec('UPDATE statuses SET is_default_start = 0 WHERE id = ' . $routing['start']);
        $this->assertSame($routing['start'], tb_messenger_start_status_for($pdo, $routing['wf']), 'No flag: the workflow\'s first column by display order is the start.');
        $pdo->exec('UPDATE workflow_statuses SET sort_order = 5 WHERE status_id = ' . $routing['start']);
        $this->assertSame($routing['progress'], tb_messenger_start_status_for($pdo, $routing['wf']), 'The order is the stored display order, not the id.');
        $this->assertSame(0, tb_messenger_start_status_for($pdo, 999), 'A workflow without statuses has no start; 0 lets the caller answer gracefully.');
        $this->assertSame(0, tb_messenger_start_status_for($pdo, 0));
    }

    // --- the credential fieldset renderer ---

    public function test_the_credential_renderer_hides_secrets_and_types_the_rest(): void
    {
        $html = tb_messenger_credentials_fields_html('email', ['imap_host' => 'imap.example.com', 'imap_password' => 'TOPSECRET', 'smtp_port' => '587']);
        $this->assertStringContainsString('type="password"', $html, 'Secret fields render as password inputs.');
        $this->assertStringNotContainsString('TOPSECRET', $html, 'A stored secret is never echoed back.');
        $this->assertStringContainsString('value="imap.example.com"', $html, 'Non-secret stored values ride the field back.');
        $this->assertStringContainsString('name="credentials[imap_host]"', $html, 'The fields post under the credentials[...] shape the save handler reads.');
        $this->assertStringContainsString('required', $html, 'Non-secret required fields carry the browser check.');
        $this->assertStringContainsString('Stored once, never shown again', $html);
    }

    public function test_the_credential_renderer_answers_empty_for_an_unknown_adapter(): void
    {
        $this->assertSame('', tb_messenger_credentials_fields_html('carrier-pigeon', []));
    }
}
