<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\TestServer;

/**
 * Task #206: the board poll's session-lock release, end to end on the
 * DEPLOYED application tree. The poll (?page=kanban&flow=waterflow, refetched
 * every poll_seconds) renders the full board - the heaviest render on the
 * host - and PHP's per-session file lock used to make every same-session
 * request (a ticket click) wait behind it (the #206 report: clicks reading
 * as "can not open tickets", 545ms alone vs 5222ms behind a poll). The fix:
 * the read-only board GET releases the lock before the render (the boot
 * section's session writes are done; the header carries the contract so the
 * walk pins the release without a timing assertion), a pending flash keeps
 * the lock so the consume-unset persists exactly as before, and the POST
 * paths re-lock per request as always - the #51 poll contract (full board
 * render) is unchanged.
 */
final class BoardPollSessionReleaseTest extends E2eTestCase
{
    public function test_the_board_poll_render_releases_the_session_lock(): void
    {
        $admin = $this->adminSession();
        $taskId = $this->sqlTask('Board release fixture');

        $poll = $admin->get('/?page=kanban&flow=waterflow');
        $this->assertSame(200, $poll->status, 'the board poll renders');
        $this->assertSame('1', $poll->header('x-tb-session-released'), 'the poll render releases the session write lock');
        $this->assertTrue($poll->contains('data-tb-kanban-card'), 'the full board render still rides the poll (#51 contract unchanged)');

        // The plain board GET rides the same branch and releases too.
        $board = $admin->get('/?page=kanban');
        $this->assertSame(200, $board->status);
        $this->assertSame('1', $board->header('x-tb-session-released'), 'the plain board render releases as well');

        // A ticket click right behind the released poll: the task page is its
        // own render and carries no release marker of its own - only the board
        // branch has one.
        $task = $admin->get('/?page=task&id=' . $taskId);
        $this->assertSame(200, $task->status, 'the ticket page answers');
        $this->assertNull($task->header('x-tb-session-released'), 'the release marker rides the board branch only');
    }

    public function test_a_flash_carrying_board_render_keeps_the_lock_and_consumes_once(): void
    {
        $admin = $this->adminSession();
        $admin->get('/?page=kanban');

        // The theme save redirects back with a pending flash - the render that
        // consumes it must NOT release (the unset has to persist).
        $theme = $admin->post('/?page=kanban', ['action' => 'save_theme', 'theme' => 'dark']);
        $this->assertSame(302, $theme->status, 'the theme save redirects back to the board');

        $flashy = $admin->get('/?page=kanban&flow=waterflow');
        $this->assertSame(200, $flashy->status);
        $this->assertNull($flashy->header('x-tb-session-released'), 'a pending flash keeps the session lock');
        $this->assertTrue($flashy->contains('Theme saved.'), 'the pending flash renders on the board');

        // The next poll releases again, and the flash is gone exactly once -
        // the consume persisted through the kept-lock render.
        $next = $admin->get('/?page=kanban&flow=waterflow');
        $this->assertSame('1', $next->header('x-tb-session-released'), 'the following poll releases again');
        $this->assertFalse($next->contains('Theme saved.'), 'the flash was consumed exactly once');
    }

    public function test_the_board_post_path_still_persists_after_a_released_poll(): void
    {
        $admin = $this->adminSession();
        $statusId = (int)TestServer::pdo()->query(
            'SELECT ws.status_id FROM workflow_statuses ws ORDER BY ws.sort_order, ws.status_id LIMIT 1'
        )->fetchColumn();

        $poll = $admin->get('/?page=kanban&flow=waterflow');
        $this->assertSame('1', $poll->header('x-tb-session-released'), 'precondition: the poll released');

        // A POST after a released GET re-locks per request and saves: the
        // column toggle lands in user_preferences.
        $toggle = $admin->post('/?page=kanban', ['action' => 'toggle_kanban_column', 'status_id' => (string)$statusId]);
        $this->assertSame(302, $toggle->status, 'the toggle POST lands');
        $count = (int)TestServer::pdo()->query(
            "SELECT COUNT(*) FROM user_preferences WHERE pref_key = 'kanban_collapsed_statuses'"
        )->fetchColumn();
        $this->assertGreaterThan(0, $count, 'the toggle persisted past the released poll');

        // The board renders the collapsed column on the next poll.
        $after = $admin->get('/?page=kanban&flow=waterflow');
        $this->assertSame(200, $after->status);
        $this->assertTrue($after->contains('Expand column'), 'the collapsed column state renders');
    }
}
