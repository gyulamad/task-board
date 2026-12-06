<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use TaskBoard\Tests\Support\Schema;

require_once __DIR__ . '/../../src/helpers.php';

/**
 * Online time tracking: the pure counting rules, the input attestation of
 * polls, the period presets and - against an in-memory copy of schema.sql -
 * the invariant that the daily rollup answers exactly like the raw minutes.
 */
final class PresenceTest extends TestCase
{
    private function db(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys=ON');
        $pdo->exec(Schema::toSqlite((string)file_get_contents(Schema::schemaPath())));
        $pdo->exec("INSERT INTO users(id,username,display_name,password_hash,role) VALUES (1,'a','A','x','user'),(2,'b','B','x','user')");
        return $pdo;
    }

    private function minutes(PDO $pdo, int $uid, int $fromTs, int $count, int $step = 1): void
    {
        $st = $pdo->prepare('INSERT OR IGNORE INTO presence_minutes(user_id,minute_ts) VALUES(?,?)');
        for ($i = 0; $i < $count; $i++) $st->execute([$uid, intdiv($fromTs, 60) + $i * $step]);
    }

    public function test_spans_merge_only_within_the_gap(): void
    {
        $this->assertSame([], tb_presence_spans([], 5));
        $this->assertSame([[10, 10]], tb_presence_spans([10], 5));
        $this->assertSame([[0, 6]], tb_presence_spans([0, 6], 5));      // 5 missing minutes: still one span
        $this->assertSame([[0, 0], [7, 7]], tb_presence_spans([0, 7], 5)); // 6 missing: two spans
        $this->assertSame([[0, 2]], tb_presence_spans([2, 0, 1, 1], 0));   // unsorted + duplicates
    }

    public function test_strict_mode_counts_only_consecutive_minutes(): void
    {
        $this->assertSame([[0, 0], [2, 2]], tb_presence_spans([0, 2], 0));
    }

    public function test_input_attestation_of_requests_and_polls(): void
    {
        $this->assertSame(1000, tb_presence_input_ts(1000, false, null, 420));
        $this->assertSame(1000, tb_presence_input_ts(1000, false, '999', 420));   // a normal request ignores the header
        $this->assertNull(tb_presence_input_ts(1000, true, null, 420));           // a poll without proof attests nothing
        $this->assertNull(tb_presence_input_ts(1000, true, 'abc', 420));
        $this->assertSame(970, tb_presence_input_ts(1000, true, '30', 420));
        $this->assertSame(1000, tb_presence_input_ts(1000, true, '-5', 420));
        $this->assertNull(tb_presence_input_ts(1000, true, '421', 420));          // older than the idle limit
    }

    public function test_duration_labels(): void
    {
        $this->assertSame('0m', tb_presence_duration(0));
        $this->assertSame('<1m', tb_presence_duration(30));
        $this->assertSame('45m', tb_presence_duration(2700));
        $this->assertSame('1h 00m', tb_presence_duration(3600));
        $this->assertSame('2h 05m', tb_presence_duration(7500));
    }

    public function test_a_span_is_split_at_local_midnight(): void
    {
        $tz = new DateTimeZone('UTC');
        $mid = strtotime('2026-12-02 00:00:00 UTC') / 60;
        $out = tb_presence_split_by_day([[$mid - 30, $mid + 29]], $tz);   // 23:30 .. 00:30
        $this->assertSame(1800, $out['2026-12-01']['seconds']);
        $this->assertSame(1800, $out['2026-12-02']['seconds']);
    }

    public function test_a_dst_day_is_25_hours_long(): void
    {
        $tz = new DateTimeZone('Europe/Budapest');   // DST ends 2026-10-25
        $start = tb_presence_day_start('2026-10-25', $tz) / 60;
        $end = tb_presence_day_start('2026-10-26', $tz) / 60;
        $out = tb_presence_split_by_day([[$start, $end - 1]], $tz);
        $this->assertSame(25 * 3600, $out['2026-10-25']['seconds']);
    }

    public function test_period_presets(): void
    {
        $tz = new DateTimeZone('UTC');
        $now = strtotime('2026-12-09 10:00:00 UTC');   // a Wednesday
        $this->assertSame(['2026-12-09', '2026-12-09'], array_values(array_intersect_key(tb_presence_period('today', null, null, $tz, $now), ['from' => 1, 'to' => 1])));
        $y = tb_presence_period('yesterday', null, null, $tz, $now);
        $this->assertSame('2026-12-08', $y['from']);
        $w = tb_presence_period('7d', null, null, $tz, $now);
        $this->assertSame(['2026-12-03', '2026-12-09'], [$w['from'], $w['to']]);
        $week = tb_presence_period('week', null, null, $tz, $now);
        $this->assertSame(['2026-12-07', '2026-12-09'], [$week['from'], $week['to']]);
        $last = tb_presence_period('lastweek', null, null, $tz, $now);
        $this->assertSame(['2026-11-30', '2026-12-06'], [$last['from'], $last['to']]);
        $c = tb_presence_period('custom', '2026-12-05', '2026-12-01', $tz, $now);   // reversed: swapped
        $this->assertSame(['2026-12-01', '2026-12-05'], [$c['from'], $c['to']]);
        $this->assertSame('7d', tb_presence_period('nonsense', null, null, $tz, $now)['preset']);
    }

    public function test_settings_normalisation(): void
    {
        $d = tb_presence_settings_normalize([]);
        $this->assertTrue($d['enabled']);
        $this->assertSame('standard', $d['mode']);
        $this->assertSame(5, $d['gap_minutes']);
        $this->assertSame(90, $d['retention_days']);
        $this->assertSame('UTC', $d['timezone']);
        $this->assertNull($d['rolled_through']);
        $n = tb_presence_settings_normalize(['presence_enabled' => '0', 'presence_mode' => 'strict', 'presence_gap_minutes' => '99', 'presence_retention_days' => '', 'presence_timezone' => 'Europe/Budapest', 'presence_rolled_through' => '2026-12-01']);
        $this->assertFalse($n['enabled']);
        $this->assertSame('strict', $n['mode']);
        $this->assertSame(30, $n['gap_minutes']);
        $this->assertNull($n['retention_days']);
        $this->assertSame('Europe/Budapest', $n['timezone']);
        $this->assertSame('2026-12-01', $n['rolled_through']);
        $this->assertSame('UTC', tb_presence_settings_normalize(['presence_timezone' => 'Mars/Base'])['timezone']);
    }

    public function test_settings_form_validation(): void
    {
        $ok = tb_presence_settings_from_form(['enabled' => '1', 'mode' => 'strict', 'gap_minutes' => '7', 'retention_days' => '', 'timezone' => 'UTC']);
        $this->assertSame('1', $ok['presence_enabled']);
        $this->assertSame('', $ok['presence_retention_days']);
        $this->expectException(\RuntimeException::class);
        tb_presence_settings_from_form(['gap_minutes' => '0', 'timezone' => 'UTC']);
    }

    public function test_the_migration_is_rerunnable_and_matches_the_schema(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        $sql = (string)file_get_contents(__DIR__ . '/../../migrations/20261206120000-presence-tracking.sql');
        foreach ([1, 2] as $run) {
            foreach (tb_migration_split_statements($sql) as $stmt) $pdo->exec($stmt);
        }
        $cols = array_column($pdo->query('PRAGMA table_info(presence_daily)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        $this->assertContains('strict_seconds', $cols);
        $this->assertSame(['user_id', 'minute_ts'], array_column($pdo->query('PRAGMA table_info(presence_minutes)')->fetchAll(PDO::FETCH_ASSOC), 'name'));
    }

    public function test_the_report_reads_raw_minutes_in_both_modes(): void
    {
        $pdo = $this->db();
        $base = strtotime('2026-12-01 09:00:00 UTC');
        $this->minutes($pdo, 1, $base, 30);                  // 09:00-09:29 (30 min)
        $this->minutes($pdo, 1, $base + 33 * 60, 30);        // gap of 3 missing minutes, then 30 more
        $std = tb_presence_report($pdo, [1], '2026-12-01', '2026-12-01', false)[1]['2026-12-01'];
        $strict = tb_presence_report($pdo, [1], '2026-12-01', '2026-12-01', true)[1]['2026-12-01'];
        $this->assertSame(63 * 60, $std['seconds']);          // the gap is filled once the user moved again
        $this->assertSame(1, $std['sessions']);
        $this->assertSame(60 * 60, $strict['seconds']);       // only real input minutes
        $this->assertSame(2, $strict['sessions']);
    }

    public function test_a_user_who_never_returns_adds_no_trailing_time(): void
    {
        $pdo = $this->db();
        $this->minutes($pdo, 1, strtotime('2026-12-01 09:00:00 UTC'), 10);   // last input 09:09, then nothing
        $r = tb_presence_report($pdo, [1], '2026-12-01', '2026-12-01', false)[1]['2026-12-01'];
        $this->assertSame(600, $r['seconds']);
    }

    public function test_rollup_answers_exactly_like_the_raw_minutes_and_purge_keeps_history(): void
    {
        $pdo = $this->db();
        $d1 = strtotime('2026-12-01 09:00:00 UTC');
        $d2 = strtotime('2026-12-02 23:50:00 UTC');
        $this->minutes($pdo, 1, $d1, 45);
        $this->minutes($pdo, 1, $d1 + 3 * 3600, 20, 2);       // sparse: every second minute
        $this->minutes($pdo, 2, $d1 + 3600, 15);
        $this->minutes($pdo, 1, $d2, 25);                      // crosses midnight into 12-03
        $now = strtotime('2026-12-06 12:00:00 UTC');

        $before = [false => tb_presence_report($pdo, null, '2026-12-01', '2026-12-04', false), true => tb_presence_report($pdo, null, '2026-12-01', '2026-12-04', true)];
        $rolled = tb_presence_rollup($pdo, $now);
        $this->assertSame(5, $rolled);                                          // 12-01 .. 12-05 are closed
        $this->assertSame('2026-12-05', tb_presence_settings($pdo)['rolled_through']);
        $this->assertSame(0, tb_presence_rollup($pdo, $now));                   // idempotent
        $this->assertSame($before[false], tb_presence_report($pdo, null, '2026-12-01', '2026-12-04', false));
        $this->assertSame($before[true], tb_presence_report($pdo, null, '2026-12-01', '2026-12-04', true));

        // purge: 90 day default keeps everything; a 1-day retention deletes the rolled-up minutes
        $this->assertSame(0, tb_purge_presence($pdo, $now));
        tb_presence_settings_write($pdo, ['presence_retention_days' => '1']);
        $this->assertGreaterThan(0, tb_purge_presence($pdo, $now));
        $this->assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM presence_minutes')->fetchColumn());
        $this->assertSame($before[false], tb_presence_report($pdo, null, '2026-12-01', '2026-12-04', false));   // history survives
    }

    public function test_purge_never_deletes_a_day_that_was_not_rolled_up(): void
    {
        $pdo = $this->db();
        $this->minutes($pdo, 1, strtotime('2026-12-01 09:00:00 UTC'), 5);
        tb_presence_settings_write($pdo, ['presence_retention_days' => '1']);
        $this->assertSame(0, tb_purge_presence($pdo, strtotime('2027-03-01 00:00:00 UTC')));   // nothing rolled yet
        $this->assertSame(5, (int)$pdo->query('SELECT COUNT(*) FROM presence_minutes')->fetchColumn());
    }

    public function test_missing_tables_are_created_on_demand_instead_of_fataling(): void
    {
        $pdo = $this->db();
        $pdo->exec('DROP TABLE presence_daily');
        $pdo->exec('DROP TABLE presence_minutes');
        $this->assertSame([], tb_presence_report($pdo, [1], '2026-12-01', '2026-12-07', false));   // no exception
        $this->assertTrue(tb_presence_ready($pdo));
        $this->minutes($pdo, 1, strtotime('2026-12-01 09:00:00 UTC'), 3);                          // the tables are really there now
        $this->assertSame(180, tb_presence_report($pdo, [1], '2026-12-01', '2026-12-01', false)[1]['2026-12-01']['seconds']);
        $this->assertSame(1, tb_presence_rollup($pdo, strtotime('2026-12-06 12:00:00 UTC'), 1));
    }

    public function test_deleting_a_user_removes_their_presence_rows(): void
    {
        $pdo = $this->db();
        $this->minutes($pdo, 2, strtotime('2026-12-01 09:00:00 UTC'), 5);
        $pdo->exec('DELETE FROM users WHERE id=2');
        $this->assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM presence_minutes')->fetchColumn());
    }
}
