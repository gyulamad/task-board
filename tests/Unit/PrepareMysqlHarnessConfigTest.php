<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Regression pin (CI incident, #157): tests/bin/prepare-mysql.php - the CI
 * MySQL coverage job's config writer - shipped a config.php template without
 * the connector keys. The SQLite harness config (TestServer::bootSqlite)
 * writes 'connector_user_id' and 'connector_poll_token' on every board it
 * deploys, and the poll endpoint reads connector_poll_token to authorize the
 * cron call, so on the MySQL rig every authorized poll answered 403 and the
 * empty-token pin had no token to strip at all.
 *
 * The two configs must carry the same connector pair, and the pair must name
 * the same token the E2E poll pins send (ConnectorPollTest::TOKEN). The pin
 * reads both writers' sources, so a template edit cannot quietly drop the
 * keys again and the two writers cannot drift apart on the token value.
 */
final class PrepareMysqlHarnessConfigTest extends TestCase
{
    public function test_the_mysql_prep_config_carries_both_connector_keys(): void
    {
        $source = (string)file_get_contents(dirname(__DIR__, 2) . '/tests/bin/prepare-mysql.php');
        $this->assertStringContainsString("'connector_user_id' => 0", $source, 'the MySQL prep config carries the connector user (the SQLite harness config writes the same key)');
        $this->assertStringContainsString("'connector_poll_token' => 'tb-e2e-poll-token'", $source, 'the MySQL prep config carries the poll token the suite sends');
    }

    public function test_both_harness_config_writers_write_the_same_token(): void
    {
        $sqlite = (string)file_get_contents(dirname(__DIR__, 2) . '/tests/Support/TestServer.php');
        $mysql = (string)file_get_contents(dirname(__DIR__, 2) . '/tests/bin/prepare-mysql.php');
        // The token the poll E2E pins (ConnectorPollTest::TOKEN) must be the
        // one both harnesses deploy - one literal, two writers. The compact
        // comparison ignores arrow spacing: the SQLite writer emits a one-line
        // config, the MySQL prep template formats its keys.
        foreach ([$sqlite, $mysql] as $writer) {
            $this->assertStringContainsString("'connector_poll_token'=>'tb-e2e-poll-token'", str_replace(' ', '', $writer), 'the harness config writer deploys the pinned poll token');
        }
    }
}
