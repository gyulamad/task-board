<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TaskBoard\Tests\Support\Schema;

/**
 * Task #98: the MySQL import-order discipline. InnoDB resolves a foreign
 * key's target at CREATE time, so a schema.sql statement naming a table that
 * is only created later fails the whole import with SQLSTATE 1824 "Failed to
 * open the referenced table" - the exact death the CI MySQL job hit after the
 * v31 rebase placed messenger_outbound + messenger_seen (both referencing
 * tasks(id)) ahead of the tasks CREATE while SQLite (check deferred to DML
 * time, parents exist by then) sailed through. The v31 payload's original
 * ordering cannot be restored by moving the bookkeeping block alone either:
 * tasks itself references messenger_accounts (fk_task_origin_account), so the
 * only cycle-free order is accounts -> tasks -> outbound/seen/senders - the
 * one the file carries now. This pin walks every CREATE TABLE in schema.sql
 * in statement order and requires each REFERENCES target to be declared
 * earlier (self-references excepted), so any future re-edition of the dump
 * that re-creates the forward reference fails right here instead of on the
 * CI MySQL service - red on the broken file, green on the fixed one, in
 * every environment that runs the suite.
 */
final class SchemaImportOrderTest extends TestCase
{
    /** @return array<string, int> table name -> its first CREATE TABLE position */
    private function tableOrder(string $ddl): array
    {
        $order = [];
        if (preg_match_all('/CREATE\s+TABLE\s+`?([A-Za-z_][A-Za-z0-9_]*)`?/i', $ddl, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as [$name, $offset]) {
                if (!array_key_exists($name, $order)) {
                    $order[$name] = $offset;
                }
            }
        }
        return $order;
    }

    /** Strips `--` comment lines so offsets align across parses. */
    private function statementDdl(string $ddl): string
    {
        return (string) preg_replace('/^[\t ]*--.*$/m', '', $ddl);
    }

    public function test_every_fk_target_is_created_before_the_tables_that_reference_it(): void
    {
        $ddl = $this->statementDdl((string) file_get_contents(Schema::schemaPath()));
        $order = $this->tableOrder($ddl);
        self::assertGreaterThan(0, count($order), 'schema.sql carries no CREATE TABLE statements.');

        $violations = [];
        if (preg_match_all('/REFERENCES\s+`?([A-Za-z_][A-Za-z0-9_]*)`?/i', $ddl, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as [$target, $offset]) {
                if (!isset($order[$target])) {
                    continue; // not a table this dump creates (none today)
                }
                // The CREATE TABLE the reference sits in: the last table
                // declared at or before this offset.
                $holder = null;
                $holderPos = -1;
                foreach ($order as $name => $pos) {
                    if ($pos <= $offset && $pos > $holderPos) {
                        $holder = $name;
                        $holderPos = $pos;
                    }
                }
                if ($holder !== null && $holder !== $target && $order[$target] > $holderPos) {
                    $violations[] = sprintf('%s references %s which is created later', $holder, $target);
                }
            }
        }

        self::assertSame([], $violations, 'Forward FK references in schema.sql (MySQL import order): ' . implode('; ', $violations));
    }

    public function test_the_task_fk_chain_keeps_the_only_cycle_free_order(): void
    {
        $ddl = (string) file_get_contents(Schema::schemaPath());
        $order = $this->tableOrder($ddl);
        foreach (['messenger_accounts', 'tasks', 'messenger_outbound', 'messenger_seen', 'messenger_senders'] as $table) {
            self::assertArrayHasKey($table, $order, 'schema.sql no longer creates ' . $table . '.');
        }
        self::assertLessThan($order['tasks'], $order['messenger_accounts'], 'tasks references messenger_accounts (fk_task_origin_account): accounts must come first.');
        self::assertGreaterThan($order['tasks'], $order['messenger_outbound'], 'messenger_outbound references tasks: it must come after the tasks CREATE.');
        self::assertGreaterThan($order['tasks'], $order['messenger_seen'], 'messenger_seen references tasks: it must come after the tasks CREATE.');
    }
}
