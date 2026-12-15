<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Unit tests for the #178 cron-log VIEW parser (the reopened scope): the
 * tb_cron_log_entries() reader that turns the one-line-per-call log into the
 * render-ready rows the ?page=cronlog page lists - timestamp, endpoint and
 * every per-job result, newest first. Read-only by contract: a missing file,
 * an empty file and a parked path all yield an empty list (the page renders
 * its empty state), malformed lines are skipped rather than rendered, and no
 * failure ever throws into the page. No server is booted; every read goes
 * through the $path test seam.
 */
final class CronLogParseTest extends TestCase
{
    private string $logFile;

    protected function setUp(): void
    {
        $this->logFile = sys_get_temp_dir() . '/task-board-cron-log-view-' . getmypid() . '-' . uniqid() . '.log';
        @unlink($this->logFile);
    }

    protected function tearDown(): void
    {
        @unlink($this->logFile);
    }

    public function test_a_well_formed_line_parses_into_time_endpoint_and_jobs(): void
    {
        file_put_contents($this->logFile, "[2026-12-14 10:00:00] GET ?page=cronjob | Auto-scheduler reopened 2 task(s): #12, #13. | Assign queue: 1 assigned, 0 dropped, 2 waiting. | Activity log: nothing to purge. | Online time: nothing to roll up. | Online time: nothing to purge.\n");
        $entries = tb_cron_log_entries($this->logFile);
        $this->assertCount(1, $entries, 'one row per logged call');
        $this->assertSame('2026-12-14 10:00:00', $entries[0]['time']);
        $this->assertSame('GET ?page=cronjob', $entries[0]['endpoint']);
        $this->assertSame([
            'Auto-scheduler reopened 2 task(s): #12, #13.',
            'Assign queue: 1 assigned, 0 dropped, 2 waiting.',
            'Activity log: nothing to purge.',
            'Online time: nothing to roll up.',
            'Online time: nothing to purge.',
        ], $entries[0]['jobs'], 'every per-job result is split out of the single line');
    }

    public function test_entries_render_newest_first(): void
    {
        $lines = [
            "[2026-12-13 08:00:00] GET ?page=cronjob | Auto-scheduler: nothing to reopen.\n",
            "[2026-12-14 09:30:00] GET ?page=cronjob | Auto-scheduler: nothing to reopen.\n",
            "[2026-12-14 10:15:00] GET ?page=cronjob | Auto-scheduler: nothing to reopen.\n",
        ];
        file_put_contents($this->logFile, implode('', $lines));
        $entries = tb_cron_log_entries($this->logFile);
        $this->assertCount(3, $entries);
        $this->assertSame('2026-12-14 10:15:00', $entries[0]['time'], 'the freshest call lists first');
        $this->assertSame('2026-12-14 09:30:00', $entries[1]['time']);
        $this->assertSame('2026-12-13 08:00:00', $entries[2]['time'], 'the oldest call lists last');
    }

    public function test_a_back_dated_line_renders_beneath_the_fresher_stamp(): void
    {
        // The Mad UAT finding (tb178-uat2-mad.txt): "newest first" used to be
        // reverse FILE order, so a well-formed line with an OLDER timestamp -
        // a restored or rotated log segment, a clock step-back - rendered on
        // top of fresher lines. The order must follow the parsed stamp.
        $lines = [
            "[2026-12-14 14:23:03] GET ?page=cronjob | Auto-scheduler: nothing to reopen.\n",
            "[2026-12-13 08:00:00] GET ?page=cronjob | Auto-scheduler reopened 1 task(s): #77.\n",
        ];
        file_put_contents($this->logFile, implode('', $lines));
        $entries = tb_cron_log_entries($this->logFile);
        $this->assertCount(2, $entries);
        $this->assertSame('2026-12-14 14:23:03', $entries[0]['time'], 'the fresher stamp lists first regardless of file position');
        $this->assertSame('2026-12-13 08:00:00', $entries[1]['time'], 'the back-dated line stays beneath the newest one');
    }

    public function test_equal_stamps_keep_the_file_order(): void
    {
        // The tie-break is the file order: two calls sharing a stamp render
        // in the order they were written, newest-first does not reshuffle
        // rows the stamp cannot separate.
        $lines = [
            "[2026-12-14 10:00:00] GET ?page=cronjob | Auto-scheduler: nothing to reopen. | Assign queue: 0 assigned, 0 dropped, 0 waiting.\n",
            "[2026-12-14 10:00:00] GET ?page=cronjob | Auto-scheduler reopened 1 task(s): #5. | Assign queue: 1 assigned, 0 dropped, 0 waiting.\n",
        ];
        file_put_contents($this->logFile, implode('', $lines));
        $entries = tb_cron_log_entries($this->logFile);
        $this->assertCount(2, $entries);
        $this->assertSame('2026-12-14 10:00:00', $entries[0]['time']);
        $this->assertSame('2026-12-14 10:00:00', $entries[1]['time']);
        $this->assertSame('Auto-scheduler: nothing to reopen. | Assign queue: 0 assigned, 0 dropped, 0 waiting.', implode(' | ', $entries[0]['jobs']), 'the first-written line of a shared stamp lists first');
        $this->assertSame('Auto-scheduler reopened 1 task(s): #5. | Assign queue: 1 assigned, 0 dropped, 0 waiting.', implode(' | ', $entries[1]['jobs']), 'the second-written line of a shared stamp lists second');
    }

    public function test_malformed_lines_are_skipped_and_not_rendered(): void
    {
        $lines = [
            "not a cron log line at all\n",
            "[2026-12-14 10:00:00] GET ?page=cronjob | Auto-scheduler: nothing to reopen.\n",
            "[garbage-timestamp] GET ?page=cronjob | broken\n",
            "\n",
        ];
        file_put_contents($this->logFile, implode('', $lines));
        $entries = tb_cron_log_entries($this->logFile);
        $this->assertCount(1, $entries, 'only the well-formed line survives');
        $this->assertSame('2026-12-14 10:00:00', $entries[0]['time']);
    }

    public function test_a_missing_or_empty_file_yields_an_empty_list(): void
    {
        $this->assertSame([], tb_cron_log_entries($this->logFile), 'a missing log renders the empty state');
        file_put_contents($this->logFile, '');
        $this->assertSame([], tb_cron_log_entries($this->logFile), 'an empty log renders the empty state');
    }

    public function test_a_parked_path_yields_an_empty_list_and_never_throws(): void
    {
        // The Mad UAT parked-file shape: a FILE sits where the logs/ directory
        // belongs, so logs/cron.log cannot exist - the reader answers empty.
        $parked = sys_get_temp_dir() . '/task-board-cron-log-view-parked-' . getmypid() . '-' . uniqid();
        file_put_contents($parked, 'not a directory');
        try {
            $this->assertSame([], tb_cron_log_entries($parked . '/cron.log'), 'a parked logs path reads as empty');
        } finally {
            @unlink($parked);
        }
    }
}
