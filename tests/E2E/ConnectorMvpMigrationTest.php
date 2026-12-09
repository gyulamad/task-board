<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use PDOException;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #59 (connector epic #18, v4 §12): the connector MVP schema end to end.
 * The fresh-install path is pinned through the real install flow (the origin
 * columns, the requester flags, the account config columns and the three
 * bookkeeping tables all exist and behave), the upgrade-in-place path through
 * a simulated pre-v4 board: the harness drops the new columns and tables, one
 * request runs the tb_migrate_schema self-heal plus the version-marked
 * migration, and everything is back - the exact contract a deployed board
 * meets on the first request after the update lands. The behaviour pins: the
 * account FK neutralizes a deleted account's ticket origin (ON DELETE SET
 * NULL), the ledgers cascade away with their account, and the two dedupe
 * UNIQUEs refuse a re-import.
 */
final class ConnectorMvpMigrationTest extends E2eTestCase
{
    // Both catalog helpers below branch on the running rig's dialect (#157):
    // the same suite answers on SQLite (the rig every gate runs on) and on
    // MySQL (the CI coverage job), so the catalog reads mirror the app's own
    // tb_table_exists() branching instead of speaking SQLite only.
    private function columns(string $table): array
    {
        return TestServer::dbMode() === 'mysql'
            ? array_column(TestServer::pdo()->query('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '`')->fetchAll(PDO::FETCH_ASSOC), 'Field')
            : array_column(TestServer::pdo()->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC), 'name');
    }

    private function tableExists(string $table): bool
    {
        if (TestServer::dbMode() === 'mysql') {
            return (bool)TestServer::pdo()->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '" . str_replace("'", "", $table) . "'")->fetchColumn();
        }
        $s = TestServer::pdo()->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");
        $s->execute([$table]);
        return (bool)$s->fetchColumn();
    }

    /** The dialect's insert-and-skip-duplicates verb: the dedupe pins ride it. */
    private function ignoreVerb(): string
    {
        return TestServer::dbMode() === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
    }

    /** One routed account row to hang the behaviour pins on. */
    private function seedAccount(string $name = 'contact@example.com'): int
    {
        $pdo = TestServer::pdo();
        $pdo->prepare('INSERT INTO messenger_accounts(name, adapter, enabled, created_at, updated_at) VALUES(?,?,1,0,0)')->execute([$name, 'email']);
        return (int)$pdo->lastInsertId();
    }

    /** One task row carrying the origin trio, straight through the schema. */
    private function seedTaskWithOrigin(int $accountId, int $statusId, int $userId): int
    {
        $pdo = TestServer::pdo();
        $pdo->prepare('INSERT INTO tasks(title, status_id, workflow_id, origin_account_id, origin_recipient, origin_name, created_by, created_at, updated_at) VALUES(?,?,?,?,?,?,?,0,0)')
            ->execute(['Connector probe task', $statusId, null, $accountId, 'support@example.com', 'Requester Name', $userId]);
        return (int)$pdo->lastInsertId();
    }

    public function test_a_fresh_install_carries_the_connector_mvp_schema(): void
    {
        $admin = $this->adminSession();
        $admin->get('/?page=tasks');
        $pdo = TestServer::pdo();
        // The origin trio on tasks, the flags on comments/attachments, the
        // account config columns - and the three bookkeeping tables.
        $this->assertContains('origin_account_id', $this->columns('tasks'));
        $this->assertContains('origin_recipient', $this->columns('tasks'));
        $this->assertContains('origin_name', $this->columns('tasks'));
        $this->assertContains('send_to_requester', $this->columns('comments'));
        $this->assertContains('from_requester', $this->columns('comments'));
        $this->assertContains('send_to_requester', $this->columns('attachments'));
        $this->assertContains('accept_outsiders', $this->columns('messenger_accounts'));
        $this->assertContains('default_ticket_type_id', $this->columns('messenger_accounts'));
        $this->assertContains('notify_sender_id', $this->columns('messenger_accounts'));
        foreach (['messenger_outbound', 'messenger_seen', 'messenger_senders'] as $table) {
            $this->assertTrue($this->tableExists($table), 'Fresh install carries ' . $table . '.');
        }
        // The version-marked migration file ships and registers under its
        // 14-digit version stamp. (The harness deployment carries no
        // migrations/ folder - the scan below runs against the project's
        // real folder; a live deployment records the version on the first
        // request that sees the file, per migrations/README.md.)
        $files = (array)scandir(dirname(__DIR__, 2) . '/migrations');
        $this->assertContains('20261206011500-connector-mvp-tables.sql', $files, 'The connector migration ships under its version stamp (a live deployment records it on the first request that sees the file; the harness deploys no migrations/ folder, so the record itself is pinned at source level in ConnectorMvpSchemaTest).');
        // The default flags: plain board content starts with everything off.
        $userId = (int)$pdo->query("SELECT id FROM users WHERE username='admin'")->fetchColumn();
        $statusId = (int)$pdo->query('SELECT id FROM statuses ORDER BY sort_order LIMIT 1')->fetchColumn();
        $this->seedAccount();
        $taskId = $this->seedTaskWithOrigin(1, $statusId, $userId);
        $admin->createTask('Plain task probe', ['description' => 'no connector here']);
        $plainTaskId = (int)$pdo->query("SELECT id FROM tasks WHERE title='Plain task probe'")->fetchColumn();
        $admin->post('/?page=task&id=' . $plainTaskId, ['action' => 'comment', 'task_id' => (string)$plainTaskId, 'body' => 'plain comment']);
        $row = $pdo->query('SELECT send_to_requester, from_requester FROM comments ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(0, (int)$row['send_to_requester'], 'A plain comment starts with the reply flag off.');
        $this->assertSame(0, (int)$row['from_requester'], 'A plain comment starts with the requester flag off.');
        $task = $pdo->query('SELECT origin_account_id, origin_recipient, origin_name FROM tasks WHERE id=' . $plainTaskId)->fetch(PDO::FETCH_ASSOC);
        $this->assertNull($task['origin_account_id'], 'A manually created task carries no origin.');
        $this->assertNull($task['origin_recipient'], 'A manually created task carries no recipient.');
        $this->assertNull($task['origin_name'], 'A manually created task carries no origin name.');
    }

    public function test_deleting_the_account_neutralizes_the_origin_and_cascades_the_ledgers(): void
    {
        $admin = $this->adminSession();
        $pdo = TestServer::pdo();
        $statusId = (int)$pdo->query('SELECT id FROM statuses ORDER BY sort_order LIMIT 1')->fetchColumn();
        $userId = (int)$pdo->query("SELECT id FROM users WHERE username='admin'")->fetchColumn();
        $accountId = $this->seedAccount('bill@example.com');
        $taskId = $this->seedTaskWithOrigin($accountId, $statusId, $userId);
        $pdo->prepare('INSERT INTO messenger_seen(account_id, external_id, task_id, created_at) VALUES(?,?,?,0)')->execute([$accountId, 'mail-1', $taskId]);
        $pdo->prepare('INSERT INTO messenger_outbound(account_id, external_id, task_id, created_at) VALUES(?,?,?,0)')->execute([$accountId, 'mail-out-1', $taskId]);
        $pdo->prepare('INSERT INTO messenger_senders(account_id, address, user_id, created_at) VALUES(?,?,NULL,0)')->execute([$accountId, 'requester@example.com']);

        // The #59 FK contract: deleting the account must NOT delete the task
        // - the origin link neutralizes instead (the board's SET NULL rule).
        $pdo->exec('DELETE FROM messenger_accounts WHERE id=' . $accountId);
        $origin = $pdo->query('SELECT origin_account_id FROM tasks WHERE id=' . $taskId)->fetchColumn();
        $this->assertNull($origin, 'A deleted account neutralizes the task origin instead of deleting the ticket.');
        $this->assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM messenger_seen')->fetchColumn(), 'The seen ledger cascades away with its account.');
        $this->assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM messenger_outbound')->fetchColumn(), 'The outbound ledger cascades away with its account.');
        $this->assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM messenger_senders')->fetchColumn(), 'The sender mapping cascades away with its account.');
    }

    public function test_the_seen_and_senders_dedupe_uniques_refuse_a_reimport(): void
    {
        $this->adminSession();
        $pdo = TestServer::pdo();
        $accountId = $this->seedAccount('dedupe@example.com');
        $plain = $pdo->prepare('INSERT INTO messenger_seen(account_id, external_id, task_id, created_at) VALUES(?,?,NULL,0)');
        $this->assertTrue($plain->execute([$accountId, 'mail-9']), 'The first seen import lands.');
        // The dedupe: the same external id on the same account is refused -
        // a re-poll (#69) must never double-import the same mail.
        try {
            $plain->execute([$accountId, 'mail-9']);
            $this->fail('The UNIQUE pair refuses the duplicate import.');
        } catch (PDOException $e) {
            $this->assertSame('23000', (string)$e->errorInfo[0], 'The refusal reports the integrity violation.');
        }
        // The pipeline shape (#24/#69): INSERT OR IGNORE makes the re-import a
        // deliberate no-op instead of a failure.
        $ignore = $pdo->prepare($this->ignoreVerb() . ' INTO messenger_seen(account_id, external_id, task_id, created_at) VALUES(?,?,NULL,0)');
        $this->assertTrue($ignore->execute([$accountId, 'mail-9']), 'The ignore import succeeds.');
        $this->assertSame(0, $ignore->rowCount(), 'The ignore import inserts nothing.');
        // A different account may carry the same external id - the dedupe is
        // per account, not global.
        $otherId = $this->seedAccount('dedupe2@example.com');
        $this->assertTrue($plain->execute([$otherId, 'mail-9']), 'The same external id on another account imports.');
        $this->assertSame(2, (int)$pdo->query('SELECT COUNT(*) FROM messenger_seen')->fetchColumn());

        $sender = $pdo->prepare('INSERT INTO messenger_senders(account_id, address, user_id, created_at) VALUES(?,?,NULL,0)');
        $this->assertTrue($sender->execute([$accountId, 'one@example.com']), 'The first sender mapping lands.');
        try {
            $sender->execute([$accountId, 'one@example.com']);
            $this->fail('The sender UNIQUE refuses the duplicate mapping.');
        } catch (PDOException $e) {
            $this->assertSame('23000', (string)$e->errorInfo[0], 'The refusal reports the integrity violation.');
        }
        $this->assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM messenger_senders')->fetchColumn());
    }

    public function test_a_pre_v4_board_self_heals_on_the_first_request(): void
    {
        $admin = $this->adminSession();
        $pdo = TestServer::pdo();
        // Tear the board back to its pre-v4 shape: the three bookkeeping
        // tables go away, and every droppable new column goes with them
        // (SQLite refuses to drop a column its own table's FK clause
        // references, so tasks.origin_account_id stays - its add path is
        // pinned at source level in ConnectorMvpSchemaTest and rides the
        // same guarded section as the columns dropped here).
        $pdo->exec('DROP TABLE messenger_outbound');
        $pdo->exec('DROP TABLE messenger_seen');
        $pdo->exec('DROP TABLE messenger_senders');
        $pdo->exec('ALTER TABLE comments DROP COLUMN send_to_requester');
        $pdo->exec('ALTER TABLE comments DROP COLUMN from_requester');
        $pdo->exec('ALTER TABLE attachments DROP COLUMN send_to_requester');
        $pdo->exec('ALTER TABLE messenger_accounts DROP COLUMN accept_outsiders');
        $pdo->exec('ALTER TABLE messenger_accounts DROP COLUMN default_ticket_type_id');
        $pdo->exec('ALTER TABLE messenger_accounts DROP COLUMN notify_sender_id');
        $this->assertFalse($this->tableExists('messenger_seen'), 'Fixture: the pre-v4 board lacks the ledgers.');

        // One request - the harness config heals every request
        // (schema_check_every_request) - restores the whole shape.
        $admin->get('/?page=tasks');
        $this->assertTrue($this->tableExists('messenger_outbound'));
        $this->assertTrue($this->tableExists('messenger_seen'));
        $this->assertTrue($this->tableExists('messenger_senders'));
        $this->assertContains('send_to_requester', $this->columns('comments'));
        $this->assertContains('from_requester', $this->columns('comments'));
        $this->assertContains('send_to_requester', $this->columns('attachments'));
        $this->assertContains('accept_outsiders', $this->columns('messenger_accounts'));
        $this->assertContains('default_ticket_type_id', $this->columns('messenger_accounts'));
        $this->assertContains('notify_sender_id', $this->columns('messenger_accounts'));
        // The healed board still works: a plain comment round trip keeps the
        // flags at their defaults, and the dedupe UNIQUE is back in force.
        $userId = (int)$pdo->query("SELECT id FROM users WHERE username='admin'")->fetchColumn();
        $statusId = (int)$pdo->query('SELECT id FROM statuses ORDER BY sort_order LIMIT 1')->fetchColumn();
        $accountId = $this->seedAccount('healed@example.com');
        $taskId = $this->seedTaskWithOrigin($accountId, $statusId, $userId);
        // Explicit NULL for task_id: the ledger import rides the same shape the
        // dedupe pins use above, and MySQL's strict binding refuses to leave a
        // placeholder unfilled where SQLite answered NULL (#157).
        $insert = $pdo->prepare($this->ignoreVerb() . ' INTO messenger_seen(account_id, external_id, task_id, created_at) VALUES(?,?,NULL,0)');
        $insert->execute([$accountId, 'mail-h1']);
        $this->assertSame(1, $insert->rowCount(), 'The healed seen ledger accepts the first import.');
        $insert->execute([$accountId, 'mail-h1']);
        $this->assertSame(0, $insert->rowCount(), 'The healed messenger_seen still carries the dedupe UNIQUE (the ignore no-op).');
        $admin->post('/?page=task&id=' . $taskId, ['action' => 'comment', 'task_id' => (string)$taskId, 'body' => 'comment on the healed board']);
        $row = $pdo->query('SELECT send_to_requester, from_requester FROM comments ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(0, (int)$row['send_to_requester'], 'The healed comment flags default to off.');
        $this->assertSame(0, (int)$row['from_requester'], 'The healed comment flags default to off.');
    }
}
