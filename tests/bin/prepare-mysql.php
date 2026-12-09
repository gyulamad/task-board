<?php
declare(strict_types=1);

// Prepares a MySQL/MariaDB environment for the test suite (used by CI):
//  1. imports schema.sql into the TEST_DB_* database (dropping the old one),
//  2. writes config.php at the project root so the application under test
//     connects to that database.
// Run with: php tests/bin/prepare-mysql.php

// Load the Composer autoloader first: this script is executed directly by
// PHP (not through PHPUnit), and the test bootstrap requires E2eTestCase,
// which extends PHPUnit\Framework\TestCase and therefore depends on it.
require __DIR__ . '/../../vendor/autoload.php';

require __DIR__ . '/../bootstrap.php';

use TaskBoard\Tests\Support\Schema;
use TaskBoard\Tests\Support\TestServer;

$name = getenv('TEST_DB_NAME') ?: 'task_board_test';
$host = getenv('TEST_DB_HOST') ?: '127.0.0.1';
$user = getenv('TEST_DB_USER') ?: 'root';
$pass = getenv('TEST_DB_PASS') ?: '';

putenv("TEST_DB_MODE=mysql");
putenv("TEST_DB_NAME={$name}");
putenv("TEST_DB_HOST={$host}");
putenv("TEST_DB_USER={$user}");
putenv("TEST_DB_PASS={$pass}");

TestServer::resetDatabase();

$config = "<?php\nreturn [\n    'db_host' => " . var_export($host, true) . ",\n"
    . "    'db_name' => " . var_export($name, true) . ",\n"
    . "    'db_user' => " . var_export($user, true) . ",\n"
    . "    'db_pass' => " . var_export($pass, true) . ",\n"
    . "    'app_name' => 'Task Board',\n"
    . "    'max_upload_bytes' => 5 * 1024 * 1024,\n"
    . "    'schema_check_every_request' => true,\n    'poll_seconds' => 10,\n    'log_poll_requests' => true,\n"
    // #157: the connector keys ride every harness config - the SQLite
    // harness config (TestServer::bootSqlite) writes the same pair, and the
    // poll endpoint reads connector_poll_token to answer the authorized cron
    // call. Omitting them left the endpoint refusing the suite's token with
    // 403 and the empty-token pin asserting against a config that never
    // carried the token at all.
    . "    'connector_user_id' => 0,\n    'connector_poll_token' => 'tb-e2e-poll-token',\n];\n";
file_put_contents(TestServer::projectRoot() . '/config.php', $config);

echo "MySQL test database '{$name}' imported and config.php written.\n";
