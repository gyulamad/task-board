<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #174: the E2E harness hang - AppSession GETs of some pages (/?page=new,
 * the composer) hung past the 20s client timeout on a fresh 2-user harness
 * while the same URL via curl right after answered in 0.02s. Root cause: on
 * SQLite the PDO busy timeout defaults to 60 seconds, so a render whose
 * per-request tb_touch_last_seen write meets a foreign write-transaction
 * holder (the seeding connection, or any second client mid-transaction)
 * parks up to a silent minute; the single-process dev server queues every
 * other request behind it, so one blocked render eats a whole harness walk.
 * Fix: both SQLite connections bound the lock wait to 3s - index.php applies
 * the pragma by driver check (MySQL keeps its own lock semantics), the
 * harness-side TestServer::pdo() carries the same bound. Pinned here: a
 * render meeting a foreign write lock answers in bounded time (no hang), and
 * the same flow answers normally right after the holder releases.
 */
final class HarnessLockBoundTest extends E2eTestCase
{
    public function test_a_render_meeting_a_foreign_write_lock_answers_within_the_bound(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=users', [
            'action' => 'add_user', 'username' => 'boblock', 'display_name' => 'Boblock',
            'password' => 'boblockPass12345', 'role' => 'user',
        ]);
        $bobId = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='boblock'")->fetchColumn();

        // The touch write only fires when the stamp is stale (2-minute
        // throttle), so backdate the admin's stamp first - on the harness
        // connection, BEFORE the foreign transaction opens.
        $pdo = TestServer::pdo();
        $pdo->exec('UPDATE users SET last_seen_at=' . (time() - 180) . " WHERE username='admin'");

        // The hang shape: a foreign connection holds an uncommitted write
        // transaction while the walk's AppSession GET fires.
        $pdo->beginTransaction();
        try {
            $pdo->exec('UPDATE users SET display_name=display_name WHERE id=' . $bobId);
            $t0 = microtime(true);
            $response = $admin->get('/?page=messages&u=' . $bobId);
            $elapsed = microtime(true) - $t0;
            // Pre-#174 this render parked up to the 60s driver default - the
            // 20s client timeout fired first and the request threw. With the
            // 3s busy bound the render answers in bounded time: far under the
            // client timeout, and the bounded write failure must not take the
            // page down into a hang.
            $this->assertLessThan(10.0, $elapsed, 'A locked render answers within the busy bound, not the 20s client timeout.');
            $this->assertContains($response->status, [200, 500], 'The render completes - a bounded failure is acceptable, a hang is not.');
        } finally {
            $pdo->commit();
        }

        // Self-heal: the same URL right after the holder releases answers 200,
        // fast - the shape Maggie reported (curl 0.02s right after).
        $t0 = microtime(true);
        $response = $admin->get('/?page=messages&u=' . $bobId);
        $this->assertSame(200, $response->status, 'The same flow answers normally right after the lock holder releases.');
        $this->assertLessThan(2.0, microtime(true) - $t0, 'The released flow is fast again.');
    }
}
