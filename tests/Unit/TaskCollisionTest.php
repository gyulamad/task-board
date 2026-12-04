<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Unit tests for the task #13 collision guard's pure pieces: the composite
 * version token (tb_task_version_token), the stale decision
 * (tb_task_version_is_stale) and the AC2 refusal sentence
 * (tb_task_collision_message).
 *
 * The composite is the load-bearing design: the #153 contract keeps
 * status-only and roster-only writes from touching updated_at ON PURPOSE ("a
 * status-only change is not an update of the task's content"), so a bare
 * updated_at token would miss exactly the collision the ticket reports -
 * another agent claiming the ticket (a status change, nothing else) seconds
 * before the save lands. The token therefore carries the status id and the
 * sorted roster beside updated_at, and the roster sorts INSIDE the builder so
 * a form's render order can never disagree with the guard's read of the
 * stored roster.
 *
 * These run without any server or database.
 */
final class TaskCollisionTest extends TestCase
{
    public function test_the_token_carries_status_roster_and_updated_at(): void
    {
        $this->assertSame('2:3,7:1733251200', tb_task_version_token(2, [3, 7], '1733251200'), 'status, roster and updated_at ride the token');
        $this->assertSame('1::1733251200', tb_task_version_token(1, [], '1733251200'), 'an empty roster rides as the empty middle segment');
    }

    public function test_the_roster_sorts_inside_the_builder_so_render_order_never_disagrees_with_the_stored_roster(): void
    {
        $this->assertSame(
            tb_task_version_token(2, [7, 3, 15], '1733251200'),
            tb_task_version_token(2, [15, 3, 7], '1733251200'),
            'the same roster in any order yields the same token'
        );
        $this->assertSame(
            tb_task_version_token(2, ['7', '3'], '1733251200'),
            tb_task_version_token(2, [3, 7], 1733251200),
            'string ids from a render and int ids from a fetch compare equal'
        );
    }

    public function test_a_changed_state_changes_the_token(): void
    {
        $base = tb_task_version_token(1, [], '1733251200');
        $this->assertNotSame($base, tb_task_version_token(2, [], '1733251200'), 'a status move changes the token - the #153 contract keeps updated_at frozen on a claim, so the status must ride the token itself');
        $this->assertNotSame($base, tb_task_version_token(1, [3], '1733251200'), 'a roster change changes the token');
        $this->assertNotSame($base, tb_task_version_token(1, [], '1733251300'), 'an updated_at bump changes the token');
    }

    public function test_an_absent_token_is_not_stale_so_scripted_saves_stay_unguarded(): void
    {
        $current = '2:3:1733251200';
        $this->assertFalse(tb_task_version_is_stale(null, $current), 'no field - the POST never rendered the guarded form');
        $this->assertFalse(tb_task_version_is_stale('', $current), 'an empty field is the same no-token case');
        $this->assertFalse(tb_task_version_is_stale('anything', null), 'a vanished task has nothing to compare against');
    }

    public function test_only_a_difference_counts_as_stale(): void
    {
        $current = '2:3,7:1733251200';
        $this->assertTrue(tb_task_version_is_stale('1::1733251200', $current), 'a different token is stale');
        $this->assertFalse(tb_task_version_is_stale($current, $current), 'the exact current token is fresh');
    }

    public function test_the_collision_message_names_the_current_status_and_holder(): void
    {
        $message = tb_task_collision_message('IN PROGRESS', 'Worker User');
        $this->assertSame('Ticket changed while you were working: now IN PROGRESS, assigned Worker User. Your changes were NOT applied.', $message, 'AC2: the current status and the current holder, and the plain NOT-applied sentence');
    }

    public function test_the_collision_message_names_unassigned_when_the_roster_emptied(): void
    {
        $message = tb_task_collision_message('READY', '—');
        $this->assertSame('Ticket changed while you were working: now READY, assigned unassigned. Your changes were NOT applied.', $message, 'tb_task_assignee_names() answers the em dash for an empty roster - the sentence says unassigned');
        $this->assertStringContainsString('unassigned', tb_task_collision_message('READY', ''), 'an empty names string reads the same way');
    }
}
