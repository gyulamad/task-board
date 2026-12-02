<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Task #248 (round 4): the CI workflow's false-green guards. The MySQL job
 * pipes phpunit into tee for the coverage summary - under GitHub's default
 * `bash -e` the step then exits with TEE's exit code, so a red suite could
 * never fail the job (the exact false green the run #93/#94 badges hid
 * behind). The run line must enable pipefail, and the job must export
 * TEST_SERVER_LOG so TestServer::log() can serve the external server's log
 * to the E2E zero-warning pins (#248 v3's harness contract). Both guards
 * were already lost twice to workflow-file churn (ccc6822, bb6c266), so the
 * contract is pinned like code: red on the unguarded file, green on the
 * restored one, in every environment that runs the suite.
 */
final class CiWorkflowGuardsTest extends TestCase
{
    private function workflow(): string
    {
        $path = dirname(__DIR__, 2) . '/.github/workflows/ci.yml';
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** Extracts one top-level job's YAML block (`  <id:` up to the next `  <id:`). */
    private function jobSection(string $yaml, string $jobId): string
    {
        $lines = preg_split('/\R/', $yaml);
        $start = null;
        $end = count($lines);
        foreach ($lines as $i => $line) {
            if ($line === '  ' . $jobId . ':') {
                $start = $i;
            } elseif ($start !== null && $line !== '' && preg_match('/^  \S/', $line) === 1) {
                $end = $i;
                break;
            }
        }
        self::assertNotNull($start, "the '$jobId' job block was found in ci.yml");

        return implode("\n", array_slice($lines, $start, $end - $start));
    }

    public function test_the_mysql_job_refuses_to_swallow_phpunit_s_exit_code(): void
    {
        $mysql = $this->jobSection($this->workflow(), 'tests-mysql');
        $piped = array_values(preg_grep('/^\s*run: .*phpunit .*\|\s*tee\b/', preg_split('/\R/', $mysql)));
        self::assertCount(1, $piped, 'exactly one piped phpunit run line in the MySQL job');
        self::assertStringStartsWith(
            'run: set -o pipefail && vendor/bin/phpunit',
            ltrim((string) $piped[0], " \t"),
            'pipefail precedes the piped phpunit (the #172/#248 false-green guard)'
        );
    }

    public function test_the_mysql_job_exports_the_external_server_log_for_the_warning_pins(): void
    {
        $mysql = $this->jobSection($this->workflow(), 'tests-mysql');
        self::assertMatchesRegularExpression(
            '/^\s+TEST_SERVER_LOG: server\.log$/m',
            $mysql,
            'TEST_SERVER_LOG exported on the MySQL job (TestServer::log() serves the external server log)'
        );
    }

    public function test_the_sqlite_job_keeps_its_pipe_free_phpunit_run(): void
    {
        $sqlite = $this->jobSection($this->workflow(), 'tests-sqlite');
        $lines = preg_grep('/^\s*run: .*phpunit/', preg_split('/\R/', $sqlite));
        self::assertCount(1, $lines, 'exactly one phpunit run line in the SQLite job');
        self::assertStringStartsWith(
            'run: vendor/bin/phpunit --no-coverage',
            ltrim((string) reset($lines), " \t"),
            'the SQLite run line carries no pipe whose exit code could mask phpunit'
        );
    }
}
