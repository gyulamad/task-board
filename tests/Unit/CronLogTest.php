<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Unit tests for the #178 cron log: the one-entry-per-call append, the
 * never-throw write contract (AC4), the app_settings retention read/write
 * with the #185 clamp contract, and the line-based retention purge (AC3).
 * They run against a throwaway SQLite database built from schema.sql - no
 * web server is booted; the log writes go through the $path test seam.
 */
final class CronLogTest extends TestCase
{
    private PDO $pdo;
    private string $dbFile;
    private string $logFile;

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $this->dbFile = sys_get_temp_dir() . '/task-board-cron-log-' . getmypid() . '-' . uniqid() . '.sqlite';
        Schema::createSqlite($this->dbFile);
        $this->pdo = new PDO('sqlite:' . $this->dbFile);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA foreign_keys=ON');
        $this->logFile = sys_get_temp_dir() . '/task-board-cron-log-' . getmypid() . '-' . uniqid() . '.log';
    }

    protected function tearDown(): void
    {
        unset($this->pdo);
        if (is_file($this->dbFile)) {
            @unlink($this->dbFile);
        }
        if (is_file($this->logFile)) {
            @unlink($this->logFile);
        }
        parent::tearDown();
    }

    public function test_the_entry_composes_the_timestamp_the_endpoint_and_every_job(): void
    {
        // AC1: one entry per call - timestamp, endpoint, per-job name + result.
        $entry = tb_cron_log_entry([
            'Auto-scheduler: nothing to reopen.',
            'Assign queue: 0 assigned, 0 dropped, 0 waiting.',
            'Activity log: nothing to purge.',
            'Online time: nothing to roll up.',
        ]);
        $this->assertMatchesRegularExpression(
            '/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] GET \?page=cronjob \| Auto-scheduler: nothing to reopen\. \| Assign queue: 0 assigned, 0 dropped, 0 waiting\. \| Activity log: nothing to purge\. \| Online time: nothing to roll up\.$/',
            $entry
        );
    }

    public function test_append_writes_one_line_and_creates_the_directory(): void
    {
        $dir = sys_get_temp_dir() . '/task-board-cron-log-dir-' . getmypid() . '-' . uniqid() . '/logs';
        $file = $dir . '/cron.log';
        try {
            tb_cron_log_append(tb_cron_log_entry(['Job one: ok.']), $file);
            tb_cron_log_append(tb_cron_log_entry(['Job two: ok.']), $file);
            $this->assertFileExists($file);
            $lines = file($file, FILE_IGNORE_NEW_LINES);
            $this->assertCount(2, $lines, 'one line per call (AC1)');
            $this->assertMatchesRegularExpression('/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] GET \?page=cronjob \| Job two: ok\.$/', $lines[1]);
        } finally {
            @unlink($file);
            @rmdir($dir);
            @rmdir(dirname($dir));
        }
    }

    public function test_a_write_failure_never_throws_and_never_breaks_the_caller(): void
    {
        // AC4: the append is best-effort by contract. A path whose parent is
        // a regular file can never be written - the call must still return.
        $blocker = sys_get_temp_dir() . '/task-board-cron-log-blocker-' . getmypid() . '-' . uniqid();
        file_put_contents($blocker, 'not a directory');
        try {
            tb_cron_log_append(tb_cron_log_entry(['Job: ok.']), $blocker . '/logs/cron.log');
            $this->assertTrue(true, 'the append returned without throwing');
        } finally {
            @unlink($blocker);
        }
    }

    public function test_retention_round_trips_with_the_clamp_and_the_forever_marker(): void
    {
        // Never saved: the default runs.
        $this->assertSame(30, tb_cron_log_retention_days($this->pdo));
        tb_save_cron_log_retention_days($this->pdo, 7);
        $this->assertSame(7, tb_cron_log_retention_days($this->pdo));
        // The clamp contract (#185): 1..3650 on every read.
        tb_save_cron_log_retention_days($this->pdo, 0);
        $this->assertSame(1, tb_cron_log_retention_days($this->pdo));
        tb_save_cron_log_retention_days($this->pdo, 99999);
        $this->assertSame(3650, tb_cron_log_retention_days($this->pdo));
        // Cleared: the forever marker.
        tb_save_cron_log_retention_days($this->pdo, null);
        $this->assertNull(tb_cron_log_retention_days($this->pdo));
        $this->assertSame('', (string)$this->pdo->query("SELECT value FROM app_settings WHERE name='cron_log_retention_days'")->fetchColumn());
    }

    public function test_the_purge_removes_only_the_entries_past_retention(): void
    {
        $old = '[' . date('Y-m-d H:i:s', time() - 40 * 86400) . '] GET ?page=cronjob | old entry';
        $borderline = '[' . date('Y-m-d H:i:s', time() - 31 * 86400) . '] GET ?page=cronjob | borderline entry';
        $fresh = '[' . date('Y-m-d H:i:s') . '] GET ?page=cronjob | fresh entry';
        file_put_contents($this->logFile, $old . "\n" . $borderline . "\n" . $fresh . "\n");
        // The log lives under the helper's own path: redirect the read by
        // pointing the seam is not available to the purge (it reads the real
        // path), so run the purge against the default path after parking the
        // fixture there and cleaning up afterwards.
        $real = tb_cron_log_path();
        $dir = dirname($real);
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $backup = is_file($real) ? (string)file_get_contents($real) : null;
        file_put_contents($real, $old . "\n" . $borderline . "\n" . $fresh . "\n");
        try {
            $removed = tb_purge_old_cron_log(30);
            $this->assertSame(2, $removed, 'both entries older than 30 days go');
            $left = (string)file_get_contents($real);
            $this->assertStringNotContainsString('old entry', $left);
            $this->assertStringNotContainsString('borderline entry', $left);
            $this->assertStringContainsString('fresh entry', $left);
            // The forever setting purges nothing.
            file_put_contents($real, $old . "\n" . $fresh . "\n");
            $this->assertSame(0, tb_purge_old_cron_log(null));
            $this->assertStringContainsString('old entry', (string)file_get_contents($real));
            // A missing file is a no-op.
            @unlink($real);
            $this->assertSame(0, tb_purge_old_cron_log(30));
        } finally {
            if ($backup === null) {
                @unlink($real);
            } else {
                file_put_contents($real, $backup);
            }
        }
    }
}
