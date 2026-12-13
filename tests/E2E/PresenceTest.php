<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Online time tracking over real HTTP: what a request records, what a poll
 * may and may not claim, the report page and its access rules (per-user
 * self-view switch, default off), the settings card, the Users column and the
 * cron rollup + purge.
 */
final class PresenceTest extends E2eTestCase
{
    private function createRegularUser(AppSession $admin, string $username): AppSession
    {
        $admin->post('/?page=users', ['action' => 'add_user', 'username' => $username, 'display_name' => ucfirst($username), 'password' => $username . 'Pass12345', 'role' => 'user']);
        return new AppSession($username, $username . 'Pass12345');
    }

    private function userId(string $username): int
    {
        $st = TestServer::pdo()->prepare('SELECT id FROM users WHERE username=?');
        $st->execute([$username]);
        return (int)$st->fetchColumn();
    }

    private function rows(int $uid): int
    {
        $st = TestServer::pdo()->prepare('SELECT COUNT(*) FROM presence_minutes WHERE user_id=?');
        $st->execute([$uid]);
        return (int)$st->fetchColumn();
    }

    private function clear(): void
    {
        TestServer::pdo()->exec('DELETE FROM presence_minutes');
    }

    public function test_requests_record_at_most_one_minute_row_per_minute(): void
    {
        $admin = $this->adminSession();
        $this->clear();
        for ($i = 0; $i < 5; $i++) $admin->get('/?page=kanban');
        $n = $this->rows($this->userId('admin'));
        $this->assertGreaterThanOrEqual(1, $n);
        $this->assertLessThanOrEqual(2, $n);   // two only if the minute rolled over mid-test
    }

    public function test_every_page_ships_the_input_age_helper_the_polls_use(): void
    {
        $body = $this->adminSession()->get('/?page=kanban')->body;
        $this->assertStringContainsString('window.tbWithInputAge=function', $body);
        $this->assertStringContainsString("'X-TB-Input-Age'", $body);
        $this->assertStringContainsString("(window.tbWithInputAge||function(i){return i;})({credentials:'same-origin'})", $body);   // the badges poll
    }

    public function test_a_poll_needs_proof_of_input_and_records_the_input_minute(): void
    {
        $admin = $this->adminSession();
        $uid = $this->userId('admin');
        $this->clear();
        $admin->http->getWithHeaders('/?page=badges', []);                                   // no proof
        $admin->http->getWithHeaders('/?page=badges', ['X-TB-Input-Age: 99999']);            // far too old
        $this->assertSame(0, $this->rows($uid));
        $admin->http->getWithHeaders('/?page=badges', ['X-TB-Input-Age: 120']);              // input 2 minutes ago
        $st = TestServer::pdo()->prepare('SELECT minute_ts FROM presence_minutes WHERE user_id=?');
        $st->execute([$uid]);
        $minute = (int)$st->fetchColumn();
        $this->assertEqualsWithDelta(intdiv(time() - 120, 60), $minute, 1);
    }

    public function test_switching_tracking_off_stops_recording(): void
    {
        $admin = $this->adminSession();
        $res = $admin->post('/?page=activity_settings', ['action' => 'save_presence_settings', 'mode' => 'standard', 'gap_minutes' => '5', 'retention_days' => '90', 'timezone' => 'UTC']);
        $this->assertSame(302, $res->status);
        $fresh = new AppSession('admin', 'AdminPass1234');
        $this->clear();
        $fresh->get('/?page=kanban');
        $this->assertSame(0, $this->rows($this->userId('admin')));
    }

    public function test_invalid_settings_are_rejected(): void
    {
        $admin = $this->adminSession();
        $res = $admin->post('/?page=activity_settings', ['action' => 'save_presence_settings', 'enabled' => '1', 'gap_minutes' => '0', 'retention_days' => '', 'timezone' => 'UTC']);
        $this->assertStringContainsString('between 1 and 30', $res->body);
    }

    public function test_a_regular_user_is_locked_out_until_an_admin_allows_it(): void
    {
        $admin = $this->adminSession();
        $bob = $this->createRegularUser($admin, 'bob');
        $bobId = $this->userId('bob');
        $this->assertSame(403, $bob->get('/?page=presence')->status);                         // default: off
        $this->assertStringNotContainsString('My online time', $bob->get('/?page=kanban')->body);

        $admin->post('/?page=users', ['action' => 'edit_user', 'id' => (string)$bobId, 'username' => 'bob', 'display_name' => 'Bob', 'role' => 'user', 'presence_self_view' => '1']);
        $ok = $bob->get('/?page=presence');
        $this->assertSame(200, $ok->status);
        $this->assertStringContainsString('My online time', $bob->get('/?page=kanban')->body);
        $this->assertStringContainsString('Online time', $ok->body);
        $this->assertSame(403, $bob->get('/?page=presence&user=' . $this->userId('admin'))->status);   // never someone else's

        $admin->post('/?page=users', ['action' => 'edit_user', 'id' => (string)$bobId, 'username' => 'bob', 'display_name' => 'Bob', 'role' => 'user']);   // box unchecked
        $this->assertSame(403, $bob->get('/?page=presence')->status);
    }

    public function test_the_report_shows_active_time_per_day_in_both_modes(): void
    {
        $admin = $this->adminSession();
        $this->createRegularUser($admin, 'carol');
        $uid = $this->userId('carol');
        $pdo = TestServer::pdo();
        $day = gmdate('Y-m-d', time() - 86400);
        $base = (int)(strtotime($day . ' 09:00:00 UTC') / 60);
        $ins = $pdo->prepare('INSERT INTO presence_minutes(user_id,minute_ts) VALUES(?,?)');
        foreach (array_merge(range(0, 29), range(33, 62)) as $off) $ins->execute([$uid, $base + $off]);   // 3 missing minutes between

        $std = $admin->get('/?page=presence&preset=yesterday&user=' . $uid . '&mode=standard');
        $this->assertStringContainsString('1h 03m', $std->body);
        $strict = $admin->get('/?page=presence&preset=yesterday&user=' . $uid . '&mode=strict');
        $this->assertStringContainsString('1h 00m', $strict->body);
        $this->assertStringNotContainsString('1h 03m', $strict->body);
        $timeline = $admin->get('/?page=presence&preset=yesterday&user=' . $uid . '&mode=standard&day=' . $day);
        $this->assertStringContainsString('09:00', $timeline->body);

        $all = $admin->get('/?page=presence&preset=yesterday&mode=standard');
        $this->assertStringContainsString('Carol', $all->body);
        $this->assertStringContainsString('1h 03m', $all->body);
        $this->assertStringContainsString('1h 03m', $admin->get('/?page=users')->body);   // the Users column: today / 7d, yesterday is inside the 7 days
    }

    public function test_a_board_without_the_tables_heals_itself_instead_of_crashing(): void
    {
        $admin = $this->adminSession();
        $pdo = TestServer::pdo();
        $pdo->exec('DROP TABLE presence_daily');
        $pdo->exec('DROP TABLE presence_minutes');
        $users = $admin->get('/?page=users');
        $this->assertSame(200, $users->status);
        $this->assertStringContainsString('Online time', $users->body);
        $this->assertSame(200, $admin->get('/?page=presence')->status);
        // Dialect-branched catalog read (#157): the heal's recreation count
        // comes from sqlite_master on the SQLite rig and from
        // information_schema.tables on the MySQL CI coverage job.
        $healedTables = TestServer::dbMode() === 'mysql'
            ? (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('presence_minutes','presence_daily')")->fetchColumn()
            : (int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name IN ('presence_minutes','presence_daily')")->fetchColumn();
        $this->assertSame(2, $healedTables);
    }

    public function test_the_users_page_has_the_online_time_column(): void
    {
        $admin = $this->adminSession();
        $body = $admin->get('/?page=users')->body;
        $this->assertStringContainsString('Online time', $body);
        $this->assertStringContainsString('page=presence&amp;user=', $body);
    }

    public function test_cron_rolls_up_closed_days_and_purges_old_minutes(): void
    {
        $admin = $this->adminSession();
        $this->createRegularUser($admin, 'dave');
        $uid = $this->userId('dave');
        $pdo = TestServer::pdo();
        $old = (int)(strtotime(gmdate('Y-m-d', time() - 5 * 86400) . ' 10:00:00 UTC') / 60);
        $ins = $pdo->prepare('INSERT INTO presence_minutes(user_id,minute_ts) VALUES(?,?)');
        for ($i = 0; $i < 20; $i++) $ins->execute([$uid, $old + $i]);
        $admin->post('/?page=activity_settings', ['action' => 'save_presence_settings', 'enabled' => '1', 'mode' => 'standard', 'gap_minutes' => '5', 'retention_days' => '1', 'timezone' => 'UTC']);

        $cron = $this->session->get('/?page=cronjob&token=tb-e2e-cron-token');
        $this->assertStringContainsString('Online time:', $cron->body);
        $day = gmdate('Y-m-d', time() - 5 * 86400);
        $row = $pdo->prepare('SELECT active_seconds, strict_seconds FROM presence_daily WHERE user_id=? AND day=?');
        $row->execute([$uid, $day]);
        $daily = $row->fetch(PDO::FETCH_ASSOC);
        $row->closeCursor();   // an open cursor would keep a SQLite read lock and block the server's next write
        $this->assertSame([1200, 1200], array_map('intval', array_values($daily)));
        $this->assertSame(0, $this->rows($uid));                     // purged after the rollup
        $rep = $admin->get('/?page=presence&preset=custom&from=' . $day . '&to=' . $day . '&user=' . $uid);
        $this->assertStringContainsString('20m', $rep->body);        // the daily total outlives the raw minutes
        $this->assertStringContainsString('No detailed minutes', $admin->get('/?page=presence&preset=custom&from=' . $day . '&to=' . $day . '&user=' . $uid . '&day=' . $day)->body);
    }
}
