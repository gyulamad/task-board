<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\TestServer;

/**
 * Task #178: every ?page=cronjob call appends one plain-text log entry
 * (timestamp, endpoint, per-job name + result) to logs/cron.log next to the
 * app (AC1/AC2), the retention is an Administration page parameter the cron
 * call applies (AC3), and a log write failure never breaks the cron HTTP
 * response (AC4). The deployed temp docroot gives the suite its own log file
 * per run (TestServer copies the app into a per-pid docroot), so the asserts
 * below read exactly the file the served endpoint wrote.
 */
final class CronLogTest extends E2eTestCase
{
    /** The cron log file the deployed app writes. */
    private function logFile(): string
    {
        return TestServer::docRoot() . '/logs/cron.log';
    }

    public function test_the_cron_call_appends_one_entry_with_every_job(): void
    {
        @unlink($this->logFile());
        $admin = $this->adminSession();

        $cron = $admin->get('/?page=cronjob&token=tb-e2e-cron-token');
        $this->assertSame(200, $cron->status);
        // AC2: all four scheduled jobs report into the entry.
        $this->assertTrue($cron->contains('Auto-scheduler'), 'reopen job reported');
        $this->assertTrue($cron->contains('Assign queue'), 'queue job reported');
        $this->assertTrue($cron->contains('Activity log'), 'activity purge reported');
        $this->assertTrue($cron->contains('Online time'), 'presence job reported');
        $this->assertTrue($cron->contains('Cron log'), 'the log purge reports its own line');

        // AC1: exactly one entry, timestamped, naming the endpoint and the jobs.
        $this->assertFileExists($this->logFile(), 'the cron log exists after the call');
        $lines = file($this->logFile(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertNotEmpty($lines);
        $last = end($lines);
        $this->assertMatchesRegularExpression('/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] GET \?page=cronjob /', $last, 'one timestamped line per call');
        $this->assertTrue(str_contains($last, 'Auto-scheduler'), 'the entry carries the job results (AC2)');

        // One call = one entry: a second call appends, never rewrites.
        $admin->get('/?page=cronjob&token=tb-e2e-cron-token');
        $lines2 = file($this->logFile(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertCount(count($lines) + 1, $lines2, 'each call appends exactly one entry');
    }

    public function test_the_retention_setting_and_the_log_purge_work_together(): void
    {
        $admin = $this->adminSession();
        // The Settings page carries the card (AC3; #211 moved it from the
        // Administration hub) next to the activity one.
        $adminPage = $admin->get('/?page=settings');
        $this->assertTrue($adminPage->contains('Cron log retention'), 'the Settings page carries the retention card.');
        $response = $admin->post('/?page=settings', ['action' => 'save_cron_log_retention', 'cron_log_retention_days' => '30']);
        $this->assertSame(302, $response->status);
        $pdo = TestServer::pdo();
        $this->assertSame('30', (string)$pdo->query("SELECT value FROM app_settings WHERE name='cron_log_retention_days'")->fetchColumn());
        $this->assertTrue($admin->get('/?page=settings')->contains('value="30"'), 'the form renders the stored retention back.');

        // Empty stores the forever marker (the #185 contract).
        $response = $admin->post('/?page=settings', ['action' => 'save_cron_log_retention', 'cron_log_retention_days' => '']);
        $this->assertSame(302, $response->status);
        $this->assertSame('', (string)$pdo->query("SELECT value FROM app_settings WHERE name='cron_log_retention_days'")->fetchColumn());

        // A 1-day retention purges an expired entry on the next cron call (AC3):
        // park an old entry next to a fresh one, store the retention, call cron.
        $response = $admin->post('/?page=settings', ['action' => 'save_cron_log_retention', 'cron_log_retention_days' => '1']);
        $this->assertSame(302, $response->status);
        $logFile = $this->logFile();
        $dir = dirname($logFile);
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $old = '[' . date('Y-m-d H:i:s', time() - 3 * 86400) . '] GET ?page=cronjob | seeded expired entry';
        $fresh = '[' . date('Y-m-d H:i:s') . '] GET ?page=cronjob | seeded fresh entry';
        file_put_contents($logFile, $old . "\n" . $fresh . "\n");
        $cron = $admin->get('/?page=cronjob&token=tb-e2e-cron-token');
        $this->assertSame(200, $cron->status);
        $this->assertTrue($cron->contains('Cron log: 1 expired entry purged.'), 'the purge reports its own result');
        $left = (string)file_get_contents($logFile);
        $this->assertStringNotContainsString('seeded expired entry', $left, 'AC3: the expired entry is gone');
        $this->assertStringContainsString('seeded fresh entry', $left);
    }

    public function test_a_log_write_failure_never_breaks_the_cron_response(): void
    {
        // AC4: park a regular FILE where the log directory should be - the
        // append can then neither create its directory nor write the file -
        // and the cron call must still answer its full job report.
        $admin = $this->adminSession();
        $logFile = $this->logFile();
        $dir = dirname($logFile);
        $parked = false;
        if (!is_file($dir)) {
            @unlink($logFile);
            @rmdir($dir);
            if (@file_put_contents($dir, 'not a directory') !== false) {
                $parked = true;
            }
        }
        try {
            $cron = $admin->get('/?page=cronjob&token=tb-e2e-cron-token');
            $this->assertSame(200, $cron->status, 'AC4: the cron response survives the log failure');
            $this->assertTrue($cron->contains('Auto-scheduler'), 'the job report is intact');
            $this->assertTrue($cron->contains('Cron log'), 'the log lines still render');
        } finally {
            if ($parked) {
                @unlink($dir);
            }
        }
    }
}
