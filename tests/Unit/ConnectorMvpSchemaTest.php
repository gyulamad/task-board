<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #59 (connector epic #18, v4 §12): the connector MVP schema ships
 * through four DDL sources - schema.sql (fresh installs), the dialect-neutral
 * migration file 20261206011500-connector-mvp-tables.sql (boards upgrading in
 * place) and the two self-heal branches inside tb_migrate_schema (MySQL +
 * SQLite deployments that land without either). Three new tables written by
 * four writers is exactly how a column silently goes missing on one surface
 * only, so this pin holds the sources together: same columns, same order,
 * same NOT NULL spine, same constraint discipline (the account/task cascades,
 * the sender SET NULL, the two dedupe UNIQUEs). The #248-class precedent:
 * source-level pins where no second runtime exists - the MySQL self-heal and
 * migration paths have no live runtime in the harness, their parity is pinned
 * here; the SQLite paths and the guarded column adds run for real in the E2E
 * suite (ConnectorMvpMigrationTest).
 */
final class ConnectorMvpSchemaTest extends TestCase
{
    /** @return string[] the column names of a CREATE TABLE body, in order */
    private function columns(string $ddl): array
    {
        $columns = [];
        foreach ($this->rawColumnLines($ddl) as $line) {
            $parts = preg_split('/\s+/', $line) ?: [];
            $columns[] = trim($parts[0], "`\"'[]");
        }
        return $columns;
    }

    /** The NOT NULL flags of a CREATE TABLE body, keyed by column name. */
    private function notNullMap(string $ddl): array
    {
        $map = [];
        foreach ($this->rawColumnLines($ddl) as $line) {
            $parts = preg_split('/\s+/', trim($line)) ?: [];
            $name = trim($parts[0] ?? '', "`\"'[]");
            if ($name === '') continue;
            $map[$name] = (bool)preg_match('/\bNOT NULL\b/i', $line);
        }
        return $map;
    }

    /** @return string[] the untouched column-definition lines (comments stripped) */
    private function rawColumnLines(string $ddl): array
    {
        if (!preg_match('/CREATE TABLE[^(]*\((.*)\)/is', $ddl, $m)) {
            $this->fail('The DDL carries no CREATE TABLE body.');
        }
        $lines = preg_split('/\s*,\s*/', trim($m[1])) ?: [];
        $out = [];
        foreach ($lines as $line) {
            $line = trim(preg_replace('/^--.*$/m', '', $line) ?? $line);
            if ($line === '' || preg_match('/^(FOREIGN KEY|CONSTRAINT|PRIMARY KEY|UNIQUE|KEY|INDEX|CHECK)\b/i', $line)) continue;
            $out[] = $line;
        }
        return $out;
    }

    private function schemaSql(): string
    {
        return (string)file_get_contents(dirname(__DIR__, 2) . '/schema.sql');
    }

    private function migrationSql(): string
    {
        return (string)file_get_contents(dirname(__DIR__, 2) . '/migrations/20261206011500-connector-mvp-tables.sql');
    }

    private function helpersSource(): string
    {
        return (string)file_get_contents(dirname(__DIR__, 2) . '/src/helpers.php');
    }

    /** Extracts the MySQL self-heal branch's CREATE TABLE body from helpers.php. */
    private function selfHealMysql(string $table, string $source): string
    {
        $this->assertTrue((bool)preg_match('/if \(!tb_table_exists\(\$pdo, \'' . $table . '\'\)\) \{\s*if \(\$isMysql\) \{\s*\$pdo->exec\("CREATE TABLE ' . $table . '\s*\((.*?)\)\s*ENGINE/is', $source, $m), 'The helpers.php MySQL self-heal branch carries the ' . $table . ' CREATE TABLE.');
        return 'CREATE TABLE ' . $table . ' (' . $m[1] . ')';
    }

    /** Extracts the SQLite self-heal branch's CREATE TABLE body from helpers.php. */
    private function selfHealSqlite(string $table, string $source): string
    {
        $pattern = '/\} else \{\s*\$pdo->exec\("CREATE TABLE ' . $table . '\s*\((.*?)\)\s*"\)/is';
        $this->assertTrue((bool)preg_match($pattern, $source, $m), 'The helpers.php SQLite self-heal branch carries the ' . $table . ' CREATE TABLE.');
        return 'CREATE TABLE ' . $table . ' (' . $m[1] . ')';
    }

    /** Extracts one CREATE TABLE body out of the migration file. */
    private function migrationTable(string $table): string
    {
        if (!preg_match('/CREATE TABLE IF NOT EXISTS ' . $table . '\s*\((.*?)\);/is', $this->migrationSql(), $m)) {
            $this->fail('The migration file carries the ' . $table . ' CREATE TABLE.');
        }
        return 'CREATE TABLE ' . $table . ' (' . $m[1] . ')';
    }

    /** Extracts one CREATE TABLE body out of schema.sql. */
    private function schemaTable(string $table): string
    {
        if (!preg_match('/CREATE TABLE ' . $table . '\s*\((.*?)\)\s*ENGINE/is', $this->schemaSql(), $m)) {
            $this->fail('schema.sql carries the ' . $table . ' CREATE TABLE.');
        }
        return 'CREATE TABLE ' . $table . ' (' . $m[1] . ')';
    }

    public function test_the_three_bookkeeping_tables_match_across_all_four_sources(): void
    {
        $tables = ['messenger_outbound', 'messenger_seen', 'messenger_senders'];
        $source = $this->helpersSource();
        foreach ($tables as $table) {
            $schema = $this->columns($this->schemaTable($table));
            $migration = $this->columns($this->migrationTable($table));
            $healMysql = $this->columns($this->selfHealMysql($table, $source));
            $healSqlite = $this->columns($this->selfHealSqlite($table, $source));
            $this->assertSame($schema, $migration, $table . ': schema.sql and the migration file carry the same column order.');
            $this->assertSame($schema, $healMysql, $table . ': schema.sql and the MySQL self-heal carry the same column order.');
            $this->assertSame($schema, $healSqlite, $table . ': schema.sql and the SQLite self-heal carry the same column order.');
        }
    }

    public function test_the_not_null_spine_is_identical_across_the_four_sources(): void
    {
        $tables = ['messenger_outbound', 'messenger_seen', 'messenger_senders'];
        $source = $this->helpersSource();
        foreach ($tables as $table) {
            $schema = $this->notNullMap($this->schemaTable($table));
            foreach ([$this->migrationTable($table), $this->selfHealMysql($table, $source), $this->selfHealSqlite($table, $source)] as $i => $ddl) {
                $this->assertSame($schema, $this->notNullMap($ddl), $table . ': NOT NULL flags diverge in source #' . $i);
            }
        }
        // The account_id leg is the NOT NULL spine every table shares; the
        // task leg stays nullable only on the two task-bound ledgers.
        foreach ($tables as $table) {
            $map = $this->notNullMap($this->schemaTable($table));
            $this->assertTrue($map['account_id'], $table . ': account_id is NOT NULL.');
        }
        foreach (['messenger_outbound', 'messenger_seen'] as $table) {
            $map = $this->notNullMap($this->schemaTable($table));
            $this->assertFalse($map['task_id'] ?? true, $table . ': task_id stays nullable (the board SET NULL discipline).');
        }
    }

    public function test_the_dedupe_uniques_are_pinned_on_every_source(): void
    {
        $source = $this->helpersSource();
        $pins = [
            'messenger_seen' => 'uq_messenger_seen_account_external',
            'messenger_senders' => 'uq_messenger_senders_account_address',
        ];
        foreach ($pins as $table => $constraint) {
            $this->assertStringContainsString($constraint, $this->schemaTable($table), $table . ': schema.sql pins the dedupe UNIQUE.');
            $this->assertStringContainsString($constraint, $this->migrationSql(), $table . ': the migration file pins the dedupe UNIQUE.');
            $this->assertStringContainsString($constraint, $this->selfHealMysql($table, $source), $table . ': the MySQL self-heal pins the dedupe UNIQUE.');
            $this->assertStringContainsString($constraint, $this->selfHealSqlite($table, $source), $table . ': the SQLite self-heal pins the dedupe UNIQUE.');
        }
        // messenger_outbound deliberately carries NO dedupe unique: the
        // outbound ledger may record several external legs per target.
        $this->assertStringNotContainsString('UNIQUE', $this->schemaTable('messenger_outbound'));
    }

    public function test_the_task_origin_fk_and_the_flags_ship_on_the_column_level(): void
    {
        $schema = $this->schemaSql();
        // tasks: the origin trio plus the FK to the messenger account.
        $this->assertMatchesRegularExpression('/origin_account_id INT UNSIGNED NULL DEFAULT NULL/', $schema);
        $this->assertMatchesRegularExpression('/origin_recipient VARCHAR\(255\) NULL DEFAULT NULL/', $schema);
        $this->assertMatchesRegularExpression('/origin_name VARCHAR\(255\) NULL DEFAULT NULL/', $schema);
        $this->assertStringContainsString('CONSTRAINT fk_task_origin_account FOREIGN KEY (origin_account_id) REFERENCES messenger_accounts(id) ON DELETE SET NULL', $schema);
        // comments: the two requester flags, attachments: the reply flag.
        $comments = $this->schemaTable('comments');
        $this->assertMatchesRegularExpression('/send_to_requester TINYINT\(1\) NOT NULL DEFAULT 0/', $comments);
        $this->assertMatchesRegularExpression('/from_requester TINYINT\(1\) NOT NULL DEFAULT 0/', $comments);
        $attachments = $this->schemaTable('attachments');
        $this->assertMatchesRegularExpression('/send_to_requester TINYINT\(1\) NOT NULL DEFAULT 0/', $attachments);
        // messenger_accounts: the three config columns.
        $accounts = $this->schemaTable('messenger_accounts');
        $this->assertMatchesRegularExpression('/accept_outsiders TINYINT\(1\) NOT NULL DEFAULT 0/', $accounts);
        $this->assertMatchesRegularExpression('/default_ticket_type_id INT UNSIGNED NULL DEFAULT NULL/', $accounts);
        $this->assertMatchesRegularExpression('/notify_sender_id INT UNSIGNED NULL DEFAULT NULL/', $accounts);
        // The self-heal mirrors every guarded column add on both dialects.
        $source = $this->helpersSource();
        foreach (['origin_account_id', 'origin_recipient', 'origin_name'] as $col) {
            $this->assertStringContainsString("ADD COLUMN " . $col, $source, 'The self-heal guards the tasks.' . $col . ' add.');
        }
        foreach (['send_to_requester', 'from_requester'] as $col) {
            $this->assertSame(1, substr_count($source, 'ALTER TABLE comments ADD COLUMN ' . $col . ' TINYINT(1) NOT NULL DEFAULT 0'), 'The self-heal guards the comments.' . $col . ' add on MySQL.');
            $this->assertSame(1, substr_count($source, 'ALTER TABLE comments ADD COLUMN ' . $col . ' INTEGER NOT NULL DEFAULT 0'), 'The self-heal guards the comments.' . $col . ' add on SQLite.');
        }
        $this->assertStringContainsString('ALTER TABLE attachments ADD COLUMN send_to_requester TINYINT(1) NOT NULL DEFAULT 0', $source);
        foreach (['accept_outsiders', 'default_ticket_type_id', 'notify_sender_id'] as $col) {
            $this->assertStringContainsString('ALTER TABLE messenger_accounts ADD COLUMN ' . $col, $source, 'The self-heal guards the messenger_accounts.' . $col . ' add.');
        }
    }

    public function test_schema_moves_messenger_accounts_before_tasks_for_the_fk(): void
    {
        // InnoDB refuses a forward FK reference at CREATE TABLE time, so
        // messenger_accounts must be defined before tasks in schema.sql - the
        // mechanical guard that keeps the origin FK creatable on MySQL.
        $schema = $this->schemaSql();
        $accountsPos = strpos($schema, 'CREATE TABLE messenger_accounts');
        $tasksPos = strpos($schema, 'CREATE TABLE tasks');
        $this->assertTrue($accountsPos !== false && $tasksPos !== false && $accountsPos < $tasksPos, 'schema.sql defines messenger_accounts before tasks.');
    }

    public function test_the_config_helpers_read_the_connector_keys(): void
    {
        $GLOBALS['TB_CONFIG'] = ['connector_user_id' => '7', 'connector_poll_token' => 'tok-1'];
        $this->assertSame(7, tb_connector_user_id());
        $this->assertSame('tok-1', tb_connector_poll_token());

        $GLOBALS['TB_CONFIG'] = [];
        $this->assertSame(0, tb_connector_user_id(), 'No config means the connector layer is switched off.');
        $this->assertSame('', tb_connector_poll_token(), 'No token keeps the poll endpoint switched off.');

        $GLOBALS['TB_CONFIG'] = ['connector_user_id' => 'not-a-number', 'connector_poll_token' => null];
        $this->assertSame(0, tb_connector_user_id(), 'A junk id degrades to the off state.');
        $this->assertSame('', tb_connector_poll_token(), 'A null token degrades to the off state.');
    }

    public function test_the_config_example_documents_the_connector_keys(): void
    {
        $example = (string)file_get_contents(dirname(__DIR__, 2) . '/config.example.php');
        $this->assertStringContainsString("'connector_user_id' => 0", $example);
        $this->assertStringContainsString("'connector_poll_token' => ''", $example);
    }
}
