<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #98: the harness server's ini contract. UsageReductionTest rewrites
 * config.php between requests and asserts the app reads the rewritten values
 * back - which a long-lived opcode cache silently breaks by serving the
 * config compiled at suite boot (the CI-only red: setup-php ships opcache on,
 * the SQLite job's 4 UsageReductionTest failures were exactly the boot values
 * in effect). The spawned built-in server therefore boots opcache-free, and
 * this pin keeps the contract in the spawn args: any refactor that drops the
 * -d pair from TestServer::serverIniArgs() fails here, before it can fail
 * only on an opcache-equipped CI image again.
 */
final class TestServerHarnessArgsTest extends TestCase
{
    public function test_the_harness_server_boots_with_opcache_disabled(): void
    {
        $args = TestServer::serverIniArgs();
        $ini = [];
        for ($i = 0; $i < count($args) - 1; $i++) {
            if ($args[$i] === '-d') {
                [$name, $value] = array_pad(explode('=', $args[$i + 1], 2), 2, '');
                $ini[$name] = $value;
            }
        }
        self::assertSame('0', $ini['opcache.enable'] ?? null, 'The harness server must boot with opcache.enable=0.');
        self::assertSame('0', $ini['opcache.enable_cli'] ?? null, 'The harness server must boot with opcache.enable_cli=0.');
        self::assertSame('0', $ini['display_errors'] ?? null, 'The existing quiet-output pair must survive the change.');
        self::assertSame('1', $ini['log_errors'] ?? null, 'The existing error-log pair must survive the change.');
    }

    public function test_the_ci_workflow_spawns_its_harness_server_opcache_free_too(): void
    {
        $path = dirname(__DIR__, 2) . '/.github/workflows/ci.yml';
        self::assertFileExists($path);
        $yaml = (string) file_get_contents($path);
        // The MySQL job's server is spawned by the workflow line, not by
        // TestServer - the same UsageReductionTest contract rides it.
        self::assertMatchesRegularExpression(
            '/^\s*run: php -S 127\.0\.0\.1:8099 -t \. -d opcache\.enable=0 -d opcache\.enable_cli=0 > server\.log 2>&1 &$/m',
            $yaml,
            'The workflow-spawned harness server boots with opcache off (the #98 pair).'
        );
    }
}
