<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #99 T1: the workflow-automation schema (status_outcomes,
 * status_workers, assign_queue, users.max_active_tasks). Four DDL homes must
 * stay in lockstep the way the connector/attachment schema pins do: the
 * schema.sql CREATE (fresh installs), the two self-heal branches in
 * tb_migrate_schema (boards upgrading in place, MySQL and SQLite dialects),
 * and the runtime behavior itself - the heal re-runs as a no-op on a board
 * that already carries the schema (#99's AC "migration runs twice without
 * error") and rebuilds the missing pieces on an upgraded DB that predates
 * the feature. The upgraded-DB leg strips the new sections from the
 * translated schema instead of DROP COLUMN, so the pin does not depend on a
 * SQLite build level for a DDL feature the heal itself owns.
 */
final class WorkflowAutomationSchemaTest extends TestCase
{
    /** @var string[] the tables this ticket owns */
    private const TABLES = ['status_outcomes', 'status_workers', 'assign_queue', 'user_scopes'];

    /** The column names of one CREATE TABLE body, keyed per table, from any SQL source. */
    private function columnsOf(string $ddl, string $table): array
    {
        self::assertTrue((bool) preg_match('/CREATE TABLE\s+' . $table . '\s*\((.*?)\n?\)\s*(ENGINE|;|\Z)/is', $ddl, $m), 'The source carries a ' . $table . ' CREATE TABLE.');
        $body = $m[1];
        $cols = [];
        foreach (preg_split('/\n\s*/', trim($body)) ?: [] as $line) {
            $line = trim((string) preg_replace('/^--.*$/m', '', $line));
            if ($line === '' || preg_match('/^(FOREIGN KEY|CONSTRAINT|PRIMARY KEY|UNIQUE|KEY|INDEX|CHECK)\b/i', $line)) {
                continue;
            }
            if (preg_match('/^(\w+)/', $line, $w)) {
                $cols[] = $w[1];
            }
        }
        return $cols;
    }

    /** The MySQL self-heal branch of one CREATE, straight out of helpers.php. */
    private function healBranch(string $table): string
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/helpers.php');
        self::assertTrue(
            (bool) preg_match('/if \(\$isMysql\) \{\s*\$pdo->exec\("CREATE TABLE ' . $table . '\s*\((.*?)\)\s*ENGINE/is', $source, $m),
            'The helpers.php MySQL self-heal branch carries the ' . $table . ' CREATE TABLE.'
        );
        return 'CREATE TABLE ' . $table . " (\n" . $m[1] . ')';
    }

    private function assertDocColumns(string $ddl, string $table, array $expected): void
    {
        $cols = $this->columnsOf($ddl, $table);
        self::assertSame(
            $expected,
            $cols,
            $table . ' columns must match the MVP doc verbatim (order included): expected ' . implode(', ', $expected) . ' but found ' . implode(', ', $cols)
        );
    }

    public function test_schema_sql_carries_the_doc_tables_and_the_capacity_column(): void
    {
        $ddl = (string) file_get_contents(Schema::schemaPath());
        $this->assertDocColumns($ddl, 'status_outcomes', ['id', 'status_id', 'label', 'next_status_id', 'assign_mode', 'require_comment', 'sort_order']);
        $this->assertDocColumns($ddl, 'status_workers', ['status_id', 'user_id', 'last_assigned_at']);
        $this->assertDocColumns($ddl, 'assign_queue', ['task_id', 'queued_at']);
        $this->assertDocColumns($ddl, 'user_scopes', ['user_id', 'scope_type', 'scope_id']);
        self::assertMatchesRegularExpression('/scope_type\s+ENUM\(.department.,.project.,.workflow.,.status.\) NOT NULL/', $ddl, 'user_scopes.scope_type carries the four-value ENUM (#147 WP-T1).');
        self::assertMatchesRegularExpression('/max_active_tasks\s+INT UNSIGNED NOT NULL DEFAULT 1/', $ddl, 'users.max_active_tasks rides the users CREATE with the doc default.');
        self::assertDoesNotMatchRegularExpression('/superior_id INT UNSIGNED NULL DEFAULT NULL,\s*superior_id/i', $ddl, 'superior_id ships exactly once (the #99 note: it already exists on develop).');
    }

    public function test_the_self_heal_branches_match_schema_sql_column_for_column(): void
    {
        $schema = (string) file_get_contents(Schema::schemaPath());
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/helpers.php');
        foreach (self::TABLES as $table) {
            $schemaCols = $this->columnsOf($schema, $table);
            $healCols = $this->columnsOf($this->healBranch($table), $table);
            self::assertSame($schemaCols, $healCols, 'The ' . $table . ' self-heal branch must mirror schema.sql column for column.');
            // The guard discipline: each heal CREATE sits behind a
            // tb_table_exists probe, so an already-healed board re-runs it
            // as a no-op.
            self::assertMatchesRegularExpression('/tb_table_exists\(\$pdo, \'' . $table . '\'\)/', $source, 'The ' . $table . ' heal branch is guarded by tb_table_exists.');
        }
        self::assertMatchesRegularExpression('/ALTER TABLE users ADD COLUMN max_active_tasks INT UNSIGNED NOT NULL DEFAULT 1/', $source, 'The users capacity column self-heals on MySQL.');
        self::assertMatchesRegularExpression('/ALTER TABLE users ADD COLUMN max_active_tasks INTEGER NOT NULL DEFAULT 1/', $source, 'The users capacity column self-heals on SQLite.');
    }

    /** Builds the SQLite test schema with this ticket's own statements stripped out. */
    private function preT1Database(): PDO
    {
        $translated = Schema::toSqlite((string) file_get_contents(Schema::schemaPath()));
        $statements = [];
        foreach (preg_split('/;\s*(?:\n|$)/', $translated) ?: [] as $statement) {
            $statement = trim($statement);
            if ($statement === '') {
                continue;
            }
            // Statement chunks open with their doc-comment lines - match the
            // bare DDL under them.
            $bare = (string) preg_replace('/^(?:\s*--[^\n]*\n)+/', '', $statement);
            if (preg_match('/^CREATE TABLE (status_outcomes|status_workers|assign_queue|user_scopes)\b/i', $bare)) {
                continue;
            }
            // The users CREATE carries the new capacity column - strip the
            // line and its comment, keep the table (the upgraded-board
            // fixture is a full schema that predates T1, not one without
            // users).
            if (preg_match('/^CREATE TABLE users\b/i', $bare)) {
                $statement = (string) preg_replace('/(?:^|\n)(?:\s*--[^\n]*\n){5}\s*max_active_tasks[^,\n]*,/', '', $statement);
                self::assertDoesNotMatchRegularExpression('/max_active_tasks/', $statement, 'The pre-T1 users fixture really lacks the column.');
            }
            $statements[] = $statement;
        }
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys=ON');
        foreach ($statements as $statement) {
            $pdo->exec($statement . ';');
        }
        return $pdo;
    }

    private function assertSchemaPresent(PDO $pdo, string $label): void
    {
        foreach (self::TABLES as $table) {
            $cols = array_column($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC), 'name');
            self::assertNotSame([], $cols, $label . ': the ' . $table . ' table exists.');
        }
        $userCols = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        self::assertContains('max_active_tasks', $userCols, $label . ': users.max_active_tasks exists.');
    }

    public function test_the_heal_rebuilds_an_upgraded_board_and_runs_twice_without_error(): void
    {
        $pdo = $this->preT1Database();
        // An upgraded board: the schema predates T1.
        foreach (self::TABLES as $table) {
            $all = array_column($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC), 'name');
            self::assertSame([], $all, 'The pre-T1 fixture really lacks ' . $table . '.');
        }
        tb_migrate_schema($pdo);
        $this->assertSchemaPresent($pdo, 'After the first heal');
        // AC: migration runs twice without error - the second pass is a no-op.
        tb_migrate_schema($pdo);
        $this->assertSchemaPresent($pdo, 'After the second heal');
    }

    public function test_a_fresh_install_still_heals_as_a_no_op(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys=ON');
        $pdo->exec(Schema::toSqlite((string) file_get_contents(Schema::schemaPath())));
        $this->assertSchemaPresent($pdo, 'Fresh schema.sql install');
        tb_migrate_schema($pdo);
        $this->assertSchemaPresent($pdo, 'Fresh install after a full heal pass');
    }
}
