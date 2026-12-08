<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;

// updater.php refuses to run outside the application boot (404 "Not found."),
// so the unit test declares the boot constant before loading the engine.
if (!defined('TASK_BOARD_BOOTSTRAPPED')) define('TASK_BOARD_BOOTSTRAPPED', true);
require_once dirname(__DIR__, 2) . '/src/helpers.php';
require_once dirname(__DIR__, 2) . '/updater.php';

/**
 * Task #97 - the update archive download hardening. The old one-shot
 * file_get_contents reported three failure modes behind a single line
 * ("Could not download the update (HTTP 200), or the download exceeded the
 * size limit."), so the 2026-12-07 live incident (a GitHub throttle cutting
 * the codeload transfer mid-body on a shared hosting egress IP) read as a
 * size-limit problem while the archive was 1.29 MB against a 20 MB cap.
 *
 * The engine now streams with byte accounting (tb_update_fetch_once) and
 * retries transient failures behind one entry point (tb_update_http_get),
 * throwing a dedicated message per mode. The tests drive the loop with an
 * injected fetch descriptor fake and an injected no-op sleep - no server,
 * no GitHub - plus data:// streams for the real streaming guard rails.
 */
final class UpdateDownloadTest extends TestCase
{
    private const URL = 'https://codeload.github.com/gyulamad/task-board/zip/9d47836d95e756059e63d619f8139cd1971a7971';
    private const CAP = 20 * 1024 * 1024;

    /** A run descriptor like tb_update_fetch_once returns. */
    private function descriptor(string $mode, int $status = 200, int $received = 0, ?int $expected = null, string $data = ''): array
    {
        return ['mode' => $mode, 'status' => $status, 'received' => $received, 'expected' => $expected, 'data' => $data];
    }

    /** A fetch fake returning the queued descriptors; records url, cap and attempt count. */
    private function fakeFetch(array $queue, array &$log): callable
    {
        $log = ['urls' => [], 'caps' => [], 'calls' => 0];
        $last = null;
        return function (string $url, int $maxBytes) use (&$log, &$queue, &$last) {
            $log['urls'][] = $url;
            $log['caps'][] = $maxBytes;
            $log['calls']++;
            $next = array_shift($queue);
            if ($next === null) $next = $last;
            else $last = $next;
            // an exhausted queue repeats the last descriptor: "always fails like this"
            return $next;
        };
    }

    private function noSleep(array &$log): callable
    {
        $log['sleeps'] = [];
        return function (int $attempt) use (&$log): void {
            $log['sleeps'][] = $attempt;
        };
    }

    public function testUntrustedUrlIsRefusedBeforeAnyFetch(): void
    {
        $calls = 0;
        try {
            tb_update_http_get('https://evil.example/task-board.zip', 1024, 3, function () use (&$calls) { $calls++; return $this->descriptor('ok', data: 'x'); });
            $this->fail('The untrusted URL must be refused.');
        } catch (RuntimeException $e) {
            $this->assertSame('The update source URL is not trusted.', $e->getMessage());
            $this->assertSame(0, $calls, 'no fetch may run for an untrusted URL');
        }
    }

    public function testHttpErrorFailsFastWithTheStatusCode(): void
    {
        $log = [];
        try {
            tb_update_http_get(self::URL, self::CAP, 3, $this->fakeFetch([$this->descriptor('status', 403)], $log), $this->noSleep($log));
            $this->fail('The 403 must throw.');
        } catch (RuntimeException $e) {
            $this->assertSame('Could not download the update: codeload.github.com answered HTTP 403.', $e->getMessage());
            $this->assertSame(1, $log['calls'], 'a deterministic HTTP error must not retry');
            $this->assertSame([], $log['sleeps']);
        }
    }

    public function testOversizeFailsFastAndNamesTheCapAndBytes(): void
    {
        $log = [];
        try {
            tb_update_http_get(self::URL, self::CAP, 3, $this->fakeFetch([$this->descriptor('oversize', 200, 20971521)], $log), $this->noSleep($log));
            $this->fail('The oversize archive must throw.');
        } catch (RuntimeException $e) {
            $this->assertSame('Could not download the update: the archive exceeds the 20 MB safety limit (20971521+ bytes received).', $e->getMessage());
            $this->assertSame(1, $log['calls'], 'an oversize archive must not retry');
        }
    }

    public function testTransientCutRetriesAndThenSucceeds(): void
    {
        $log = [];
        $fetch = $this->fakeFetch([
            $this->descriptor('cut', 200, 500000, 1289727),
            $this->descriptor('cut', 200, 900000, 1289727),
            $this->descriptor('ok', 200, 1289727, 1289727, 'ZIP-BYTES'),
        ], $log);
        $out = tb_update_http_get(self::URL, self::CAP, 3, $fetch, $this->noSleep($log));
        $this->assertSame('ZIP-BYTES', $out);
        $this->assertSame(3, $log['calls'], 'two cuts, then the ok run');
        $this->assertSame([1, 2], $log['sleeps'], 'backoff fires between attempts only');
        $this->assertSame([self::URL, self::URL, self::URL], $log['urls']);
        $this->assertSame([self::CAP, self::CAP, self::CAP], $log['caps']);
    }

    public function testCutExhaustingAttemptsReportsProgressAndCounts(): void
    {
        $log = [];
        try {
            tb_update_http_get(self::URL, self::CAP, 3, $this->fakeFetch([$this->descriptor('cut', 200, 500000, 1289727)], $log), $this->noSleep($log));
            $this->fail('The exhausted cuts must throw.');
        } catch (RuntimeException $e) {
            $this->assertSame('Could not download the update: the transfer from codeload.github.com ended mid-body after 500000 of 1289727 bytes (HTTP 200) after 3 of 3 attempt(s).', $e->getMessage());
            $this->assertSame(3, $log['calls']);
            $this->assertSame([1, 2], $log['sleeps']);
        }
    }

    public function testDeadlineFailureRetriesAndReportsTheBudget(): void
    {
        $log = [];
        try {
            tb_update_http_get(self::URL, self::CAP, 2, $this->fakeFetch([$this->descriptor('deadline', 200, 700000)], $log), $this->noSleep($log));
            $this->fail('The exhausted deadline runs must throw.');
        } catch (RuntimeException $e) {
            $this->assertSame('Could not download the update: the transfer from codeload.github.com passed the 120 s deadline after 700000 bytes (attempt 2 of 2).', $e->getMessage());
            $this->assertSame(2, $log['calls']);
        }
    }

    public function testConnectFailureRetriesAndReportsTheHost(): void
    {
        $log = [];
        try {
            tb_update_http_get(self::URL, self::CAP, 2, $this->fakeFetch([$this->descriptor('connect', 0)], $log), $this->noSleep($log));
            $this->fail('The exhausted connect failures must throw.');
        } catch (RuntimeException $e) {
            $this->assertSame('Could not download the update: the connection to codeload.github.com failed (attempt 2 of 2).', $e->getMessage());
            $this->assertSame(2, $log['calls']);
        }
    }

    public function testAttemptsFloorAtOne(): void
    {
        $log = [];
        try {
            tb_update_http_get(self::URL, self::CAP, 0, $this->fakeFetch([$this->descriptor('cut', 200, 10, 1000)], $log), $this->noSleep($log));
            $this->fail('A cut with attempts floored to one must throw.');
        } catch (RuntimeException $e) {
            $this->assertSame(1, $log['calls'], 'attempts=0 must behave as a single attempt');
        }
    }

    /** The real streaming attempt against a data:// stream: no network involved. */
    public function testRealStreamReadsTheBodyWhole(): void
    {
        $run = tb_update_fetch_once('data://text/plain,hello-task-board', 1000);
        $this->assertSame('ok', $run['mode']);
        $this->assertSame('hello-task-board', $run['data']);
        $this->assertSame(16, $run['received']);
    }

    /** The real streaming attempt refuses more bytes than the cap allows. */
    public function testRealStreamStopsAtTheCap(): void
    {
        $run = tb_update_fetch_once('data://text/plain,' . str_repeat('x', 300), 200);
        $this->assertSame('oversize', $run['mode']);
        $this->assertGreaterThan(200, $run['received']);
    }

    /** The default entry point keeps the API calls one-shot and the archive call retried (call-site contract). */
    public function testDefaultAttemptsIsOneShot(): void
    {
        $log = [];
        try {
            tb_update_http_get(self::URL, self::CAP, 1, $this->fakeFetch([$this->descriptor('cut', 200, 5, 100)], $log), $this->noSleep($log));
            $this->fail('A single-attempt cut must throw.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('after 1 of 1 attempt(s).', $e->getMessage());
            $this->assertSame(1, $log['calls']);
        }
    }
}
