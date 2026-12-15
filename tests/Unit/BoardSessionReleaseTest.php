<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Unit tests for the #206 board poll's session-lock release decision: the
 * pure helper the kanban branch consults before it drops the session write
 * lock for the read-only board render. A GET with no pending flash releases
 * (the poll shape - the fetch that used to hold the lock for the whole
 * 4-8s render and queued every same-session ticket click behind it); a POST
 * keeps the lock (the action dispatcher's writes); a GET carrying a pending
 * flash or flash class keeps the lock so render_header's consume-unset
 * persists exactly the pre-#206 way. Pure: no server, no session, no config.
 */
final class BoardSessionReleaseTest extends TestCase
{
    public function test_a_get_without_a_pending_flash_releases_the_lock(): void
    {
        $this->assertTrue(tb_session_release_allowed('GET', ['user' => ['id' => 2], 'csrf' => 'x']));
    }

    public function test_a_post_never_releases_the_lock(): void
    {
        $this->assertFalse(tb_session_release_allowed('POST', []));
        $this->assertFalse(tb_session_release_allowed('PUT', []));
    }

    public function test_a_get_carrying_a_pending_flash_keeps_the_lock(): void
    {
        $this->assertFalse(tb_session_release_allowed('GET', ['flash' => 'Saved.', 'flash_class' => 'alert-success']));
    }

    public function test_a_get_carrying_only_a_flash_class_keeps_the_lock(): void
    {
        $this->assertFalse(tb_session_release_allowed('GET', ['flash_class' => 'alert-danger']));
    }
}
