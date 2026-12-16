<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #178, the reopened scope, end to end on the DEPLOYED application tree:
 * the read-only Cron log view (?page=cronlog) under the Administration menu.
 * The v66 log write is already pinned by CronLogTest/CronTokenTest - this
 * class covers the view: the admin gate, the newest-first rows parsed from
 * the log lines, the empty state for a missing or unreadable log (never an
 * error), the failure-safe parked-path walk, and the entry points (the
 * Administration nav entry and the hub card).
 */
final class CronLogViewTest extends E2eTestCase
{
    private const TOKEN = 'tb-e2e-cron-token';

    private string $logFile;

    protected function setUp(): void
    {
        parent::setUp(); // the harness's fresh database + session per test
        $this->logFile = TestServer::docRoot() . '/logs/cron.log';
        @unlink($this->logFile);
    }

    protected function tearDown(): void
    {
        @unlink($this->logFile);
        parent::tearDown();
    }

    private function plainUser(string $username): AppSession
    {
        $admin = $this->adminSession();
        $admin->post('/?page=admin', [
            'action' => 'add_user',
            'username' => $username,
            'display_name' => ucfirst($username),
            'password' => $username . 'Pass12345',
            'role' => 'user',
        ]);
        return new AppSession($username, $username . 'Pass12345');
    }

    public function test_the_page_is_admin_gated(): void
    {
        // Anonymous visitors ride the #58 silent redirect to the sign-in page
        // (the same shape every signed-page answers them).
        $anon = (new AppSession())->get('/?page=cronlog');
        $this->assertSame(302, $anon->status, 'an anonymous visitor is redirected to the login page');

        $plain = $this->plainUser('cleo');
        $refused = $plain->get('/?page=cronlog');
        $this->assertSame(403, $refused->status, 'the view rides the same is_admin() gate as the retention save');
        $this->assertTrue($refused->contains('Forbidden.'));
    }

    public function test_a_cron_call_lands_on_the_view(): void
    {
        $admin = $this->adminSession();
        $call = $admin->http->get('/?page=cronjob&token=' . self::TOKEN);
        $this->assertSame(200, $call->status, 'the real cron call ran');
        $this->assertFileExists($this->logFile, 'the call appended its log line');

        $view = $admin->get('/?page=cronlog');
        $this->assertSame(200, $view->status);
        $this->assertTrue($view->contains('GET ?page=cronjob'), 'the endpoint column names the bare route');
        $this->assertTrue($view->contains('Auto-scheduler:'), 'the scheduler job result renders');
        $this->assertTrue($view->contains('Assign queue:'), 'the assign queue job result renders');
        $this->assertTrue($view->contains('call'), 'the page carries the row count line');
    }

    public function test_a_missing_log_renders_the_visible_empty_state(): void
    {
        $admin = $this->adminSession();
        @unlink($this->logFile);
        $view = $admin->get('/?page=cronlog');
        $this->assertSame(200, $view->status, 'a missing log is never an error');
        $this->assertTrue($view->contains('No cron log entries'), 'the empty state is visible');
    }

    public function test_entries_render_newest_first(): void
    {
        $admin = $this->adminSession();
        @mkdir(dirname($this->logFile), 0775, true);
        $lines = [
            '[2026-12-13 08:00:00] GET ?page=cronjob | Auto-scheduler reopened 1 task(s): #101. | Assign queue: 0 assigned, 0 dropped, 0 waiting.',
            '[2026-12-14 09:00:00] GET ?page=cronjob | Auto-scheduler reopened 2 task(s): #102, #103. | Assign queue: 1 assigned, 0 dropped, 0 waiting.',
        ];
        file_put_contents($this->logFile, $lines[0] . "\n" . $lines[1] . "\n");

        $view = $admin->get('/?page=cronlog');
        $this->assertSame(200, $view->status);
        $body = $view->body;
        $this->assertTrue($body !== '', 'the page rendered');
        $newer = strpos($body, '#102, #103.');
        $older = strpos($body, '#101.');
        $this->assertNotFalse($newer, 'the newest line renders');
        $this->assertNotFalse($older, 'the older line renders');
        $this->assertLessThan($older, $newer, 'newest first: the 2026-12-14 row lists above the 2026-12-13 row');
    }

    public function test_a_back_dated_line_renders_beneath_the_newest_one(): void
    {
        // The Mad UAT finding (uat178-order.png + tb178-uat2-mad.txt): the
        // view's "newest first" was reverse FILE order, so appending a
        // well-formed line with an OLDER timestamp (a restored or rotated
        // segment, a clock step-back) put it on top while the AC and the
        // page caption promise newest-first by the parsed Time. The repro
        // shape: the 2026-12-13 line lands in the file AFTER the 2026-12-14
        // line, and the 12-14 row must still render above it.
        $admin = $this->adminSession();
        @mkdir(dirname($this->logFile), 0775, true);
        $lines = [
            '[2026-12-14 14:23:03] GET ?page=cronjob | Auto-scheduler: nothing to reopen. | Assign queue: 0 assigned, 0 dropped, 0 waiting.',
            '[2026-12-13 08:00:00] GET ?page=cronjob | Auto-scheduler reopened 1 task(s): #77. | Assign queue: 0 assigned, 0 dropped, 0 waiting.',
        ];
        file_put_contents($this->logFile, $lines[0] . "\n" . $lines[1] . "\n");

        $view = $admin->get('/?page=cronlog');
        $this->assertSame(200, $view->status);
        $body = $view->body;
        $newer = strpos($body, '14:23:03');
        $backDated = strpos($body, '#77.');
        $this->assertNotFalse($newer, 'the newest line renders');
        $this->assertNotFalse($backDated, 'the back-dated line still renders');
        $this->assertLessThan($backDated, $newer, 'the parsed Time orders the rows: the back-dated 2026-12-13 line stays beneath the 2026-12-14 line it follows in the file');
    }

    public function test_an_unreadable_log_never_breaks_the_page(): void
    {
        $admin = $this->adminSession();
        // The Mad UAT parked-file shape: a FILE sits where the logs/ directory
        // belongs, so logs/cron.log cannot exist. The page must still answer
        // 200 with the empty state (AC9), and the fixture restores the path.
        $logsDir = dirname($this->logFile);
        $backup = null;
        if (is_dir($logsDir)) {
            $backup = $logsDir . '.bak-' . getmypid();
            rename($logsDir, $backup);
        }
        file_put_contents($logsDir, 'parked: not a directory');
        try {
            $view = $admin->get('/?page=cronlog');
            $this->assertSame(200, $view->status, 'a parked logs path never breaks the render');
            $this->assertTrue($view->contains('No cron log entries'), 'the empty state renders instead of an error');
        } finally {
            unlink($logsDir);
            if ($backup !== null) {
                rename($backup, $logsDir);
            }
        }
    }

    public function test_the_menu_entry_links_the_view_after_the_hub_card_got_removed(): void
    {
        $admin = $this->adminSession();
        $hub = $admin->get('/?page=admin');
        $this->assertSame(200, $hub->status);
        $this->assertTrue($hub->contains('href="?page=cronlog"'), 'the Administration menu entry links the view (#211: the hub card is gone, the menu entry stays)');
        $this->assertFalse($hub->contains('Open the cron log'), '#211: the hub carries no cron log pointer card anymore');
        // The view names the retention setting's new home (the Settings page).
        $view = $admin->get('/?page=cronlog');
        $this->assertSame(200, $view->status);
        $this->assertTrue($view->contains('href="?page=settings"'), '#211: the cron log page points its retention note at the Settings page.');

        $plain = $this->plainUser('cleo2');
        $tasks = $plain->get('/?page=tasks');
        $this->assertSame(200, $tasks->status);
        $this->assertFalse($tasks->contains('page=cronlog'), 'a plain user never sees the entry point');
    }
}
