<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Task #36: the project_attachments table ships through four DDL sources -
 * schema.sql (fresh installs), the dialect-neutral migration file (boards
 * upgrading in place) and the two self-heal branches inside tb_migrate_schema
 * (MySQL + SQLite deployments that land without either). One table and four
 * writers is exactly how a column silently goes missing on one surface only,
 * so this pin reads the shipped sources and holds the four column lists
 * together: same columns, same order, same NOT NULL spine, same FK discipline
 * (the project cascade, the uploader SET NULL). The #248-class precedent:
 * source-level pins where no second runtime exists.
 */
final class ProjectAttachmentsSchemaTest extends TestCase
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
        return (string)file_get_contents(dirname(__DIR__, 2) . '/migrations/20261204141500-project-attachments.sql');
    }

    private function helpersSource(): string
    {
        return (string)file_get_contents(dirname(__DIR__, 2) . '/src/helpers.php');
    }

    /** Extracts the MySQL self-heal branch's CREATE TABLE body from helpers.php. */
    private function selfHealMysql(string $source): string
    {
        $this->assertTrue((bool)preg_match('/if \(\$isMysql\) \{\s*\$pdo->exec\("CREATE TABLE project_attachments\s*\((.*?)\)\s*ENGINE/is', $source, $m), 'The helpers.php MySQL self-heal branch carries the project_attachments CREATE TABLE.');
        return 'CREATE TABLE project_attachments (' . $m[1] . ')';
    }

    /** Extracts the SQLite self-heal branch's CREATE TABLE body from helpers.php. */
    private function selfHealSqlite(string $source): string
    {
        $this->assertTrue((bool)preg_match('/\} else \{\s*\$pdo->exec\("CREATE TABLE project_attachments\s*\((.*?)\)\s*"\s*\)/is', $source, $m), 'The helpers.php SQLite self-heal branch carries the project_attachments CREATE TABLE.');
        return 'CREATE TABLE project_attachments (' . $m[1] . ')';
    }

    public function test_schema_migration_and_both_self_heal_branches_carry_the_same_columns(): void
    {
        $expected = ['id', 'project_id', 'user_id', 'stored_name', 'original_name', 'mime_type', 'file_size', 'created_at'];

        $schema = $this->columns($this->schemaBlock($this->schemaSql()));
        $this->assertSame($expected, $schema, 'schema.sql defines the project_attachments columns in the canonical order.');

        $migration = $this->columns($this->migrationSql());
        $this->assertSame($expected, $migration, 'The migration file defines the same columns in the same order.');

        $source = $this->helpersSource();
        $mysql = $this->columns($this->selfHealMysql($source));
        $this->assertSame($expected, $mysql, 'The MySQL self-heal branch defines the same columns in the same order.');

        $sqlite = $this->columns($this->selfHealSqlite($source));
        $this->assertSame($expected, $sqlite, 'The SQLite self-heal branch defines the same columns in the same order.');
    }

    public function test_the_not_null_spine_is_identical_across_the_four_sources(): void
    {
        $source = $this->helpersSource();
        $schema = $this->notNullMap($this->schemaBlock($this->schemaSql()));
        $migration = $this->notNullMap($this->migrationSql());
        $mysql = $this->notNullMap($this->selfHealMysql($source));
        $sqlite = $this->notNullMap($this->selfHealSqlite($source));

        foreach (['project_id', 'stored_name', 'original_name', 'mime_type', 'file_size', 'created_at'] as $column) {
            $this->assertTrue($schema[$column], "schema.sql: $column is NOT NULL.");
            $this->assertTrue($migration[$column], "The migration: $column is NOT NULL.");
            $this->assertTrue($mysql[$column], "The MySQL self-heal: $column is NOT NULL.");
            $this->assertTrue($sqlite[$column], "The SQLite self-heal: $column is NOT NULL.");
        }
        // The only nullable column: the uploader (ON DELETE SET NULL, the #17
        // convention - the row survives a user deletion as "Deleted user").
        // created_at carries its NOT NULL with DEFAULT 0 in all four sources.
        $this->assertFalse($schema['user_id'], 'schema.sql: user_id stays nullable.');
        $this->assertFalse($migration['user_id'], 'The migration: user_id stays nullable.');
        $this->assertFalse($mysql['user_id'], 'The MySQL self-heal: user_id stays nullable.');
        $this->assertFalse($sqlite['user_id'], 'The SQLite self-heal: user_id stays nullable.');
    }

    public function test_the_fk_discipline_is_identical_across_the_four_sources(): void
    {
        $source = $this->helpersSource();
        foreach ([
            'schema.sql' => $this->schemaBlock($this->schemaSql()),
            'the migration file' => $this->migrationSql(),
            'the MySQL self-heal' => $this->selfHealMysql($source),
            'the SQLite self-heal' => $this->selfHealSqlite($source),
        ] as $label => $ddl) {
            $this->assertSame(1, preg_match('/REFERENCES projects\(id\) ON DELETE CASCADE/i', $ddl), "$label: the project FK cascades with its project.");
            $this->assertSame(1, preg_match('/REFERENCES users\(id\) ON DELETE SET NULL/i', $ddl), "$label: the uploader FK keeps the row on a user deletion.");
        }
    }

    public function test_the_migration_file_is_dialect_neutral_for_the_sqlite_harness(): void
    {
        $sql = $this->migrationSql();
        // The harness and the migration runner apply this file verbatim on
        // SQLite (migrations/README.md); the MySQL-only tail is exactly what
        // schema.sql carries - the translations the test harness performs on
        // schema.sql must stay applicable here.
        $this->assertStringNotContainsString('ENGINE=', $sql, 'No MySQL table options ride the migration file.');
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS', $sql, 'The migration is re-runnable (the runner retry contract).');
    }

    /** Extracts the project_attachments CREATE TABLE block out of schema.sql. */
    private function schemaBlock(string $schemaSql): string
    {
        if (preg_match('/CREATE TABLE project_attachments\s*\((.*?)\)\s*ENGINE/s', $schemaSql, $m)) {
            return 'CREATE TABLE project_attachments (' . $m[1] . ')';
        }
        $this->fail('schema.sql carries no project_attachments CREATE TABLE.');
    }
}
