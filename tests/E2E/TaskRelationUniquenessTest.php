<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #298: a relationship between two tasks exists ONCE regardless of
 * direction, and it is deletable from BOTH sides.
 *
 * The report - "Is it possible to relate two task to each other twice. for
 * examle task A related to task B and task B related to task A in the same
 * time but it is obviously duplicates. 1 - relation between task can happens
 * only once from both direction. 2 - the relation can be deleted only from
 * one side - this is wrong. I need delete link/button on both side."
 *
 * The suite covers: the reverse link refused on the manual picker (symmetric
 * and directional types, with the existing link named), no over-refusal
 * (different pairs and different types still link freely), the mirror
 * remove button deleting the owning row and returning to the card it came
 * from, and the text-reference auto-link skipping a reverse duplicate
 * silently (one link covers both tasks, no audit noise).
 */
final class TaskRelationUniquenessTest extends E2eTestCase
{
    /** Counts task_links rows between two tasks in BOTH directions. */
    private function linkCount(int $a, int $b): int
    {
        $q = TestServer::pdo()->prepare('SELECT COUNT(*) FROM task_links WHERE (task_id=? AND related_task_id=?) OR (task_id=? AND related_task_id=?)');
        $q->execute([$a, $b, $b, $a]);
        $count = (int)$q->fetchColumn();
        $q->closeCursor();
        return $count;
    }

    public function test_a_reverse_link_is_refused_as_a_duplicate(): void
    {
        $admin = $this->adminSession();
        $a = $admin->createTask('Relation anchor');
        $b = $admin->createTask('Relation mirror');

        $admin->post('/?page=task&id=' . $a, [
            'action' => 'link_task', 'task_id' => (string)$a, 'related_task_id' => (string)$b, 'link_type' => 'relates_to',
        ]);
        $this->assertSame(1, $this->linkCount($a, $b), 'the forward link exists');

        // The reverse of the same type is the duplicate the report names:
        // refused with the existing link named, nothing stored.
        $reverse = $admin->post('/?page=task&id=' . $b, [
            'action' => 'link_task', 'task_id' => (string)$b, 'related_task_id' => (string)$a, 'link_type' => 'relates_to',
        ]);
        $this->assertSame(200, $reverse->status, 'the refusal renders the task page (no redirect)');
        $this->assertTrue($reverse->contains('This relationship already exists in the other direction'), 'the refusal names the direction');
        $this->assertTrue($reverse->contains('relates_to'), 'the refusal names the existing link type');
        $this->assertSame(1, $this->linkCount($a, $b), 'no second row was created');

        // The same rule for a directional type: A blocks B already - B
        // blocks A is the same nonsense duplicate.
        $admin->post('/?page=task&id=' . $a, [
            'action' => 'link_task', 'task_id' => (string)$a, 'related_task_id' => (string)$b, 'link_type' => 'blocks',
        ]);
        $reverseBlocks = $admin->post('/?page=task&id=' . $b, [
            'action' => 'link_task', 'task_id' => (string)$b, 'related_task_id' => (string)$a, 'link_type' => 'blocks',
        ]);
        $this->assertSame(200, $reverseBlocks->status);
        $this->assertTrue($reverseBlocks->contains('already exists in the other direction'), 'the directional reverse is refused too');
        $this->assertSame(2, $this->linkCount($a, $b), 'exactly the relates_to and the forward blocks rows exist');
    }

    public function test_different_pairs_and_different_types_still_link_freely(): void
    {
        $admin = $this->adminSession();
        $a = $admin->createTask('Chain one');
        $b = $admin->createTask('Chain two');
        $c = $admin->createTask('Chain three');

        // The reverse refusal must not over-fire: a chain of different pairs
        // and different types on the same pair both stay allowed.
        $chain1 = $admin->post('/?page=task&id=' . $a, ['action' => 'link_task', 'task_id' => (string)$a, 'related_task_id' => (string)$b, 'link_type' => 'blocks']);
        $this->assertSame(302, $chain1->status, 'a chain of DIFFERENT pairs links freely');
        $chain2 = $admin->post('/?page=task&id=' . $b, ['action' => 'link_task', 'task_id' => (string)$b, 'related_task_id' => (string)$c, 'link_type' => 'blocks']);
        $this->assertSame(302, $chain2->status);
        $admin->post('/?page=task&id=' . $a, ['action' => 'link_task', 'task_id' => (string)$a, 'related_task_id' => (string)$b, 'link_type' => 'depends_on']);
        $types = TestServer::pdo()->query('SELECT link_type FROM task_links WHERE task_id=' . $a . ' AND related_task_id=' . $b)->fetchAll();
        $this->assertCount(2, $types, 'two DIFFERENT types between the same pair are two different relations, not duplicates');
        $this->assertSame(2, $this->linkCount($a, $b), 'blocks + depends_on between one pair: exactly two rows');
        $this->assertSame(1, $this->linkCount($b, $c), 'the chain pair is untouched');
    }

    public function test_the_mirror_remove_deletes_the_owning_row_and_returns_to_the_mirror_card(): void
    {
        $admin = $this->adminSession();
        $a = $admin->createTask('Owned from there');
        $b = $admin->createTask('Removed from here');

        $admin->post('/?page=task&id=' . $a, [
            'action' => 'link_task', 'task_id' => (string)$a, 'related_task_id' => (string)$b, 'link_type' => 'relates_to',
        ]);
        $this->assertSame(1, $this->linkCount($a, $b));

        // The remove from B's card posts the OWNING row's ids and names the
        // card it came from - the delete applies to the same row and the
        // redirect returns to B (not teleporting to the owner's page).
        $remove = $admin->post('/?page=task&id=' . $b, [
            'action' => 'unlink_task', 'task_id' => (string)$a, 'related_task_id' => (string)$b,
            'link_type' => 'relates_to', 'context_task' => (string)$b,
        ]);
        $this->assertSame(302, $remove->status);
        $this->assertSame('?page=task&id=' . $b, (string)$remove->header('location'), 'the save returns to the card the button lived on');
        $this->assertSame(0, $this->linkCount($a, $b), 'the one row is gone from both sides');

        // The removal is audited on the owning task's history (the row's
        // home), exactly as the owner-side removal always did.
        $audit = TestServer::pdo()->query("SELECT COUNT(*) FROM task_history WHERE task_id=$a AND event='Relationship removed'")->fetchColumn();
        $this->assertSame('1', (string)$audit, 'the removal writes its history row on the owning task');
    }

    public function test_the_text_reference_auto_link_skips_a_reverse_duplicate(): void
    {
        $admin = $this->adminSession();
        $a = $admin->createTask('Auto link anchor');
        $b = $admin->createTask('Auto link mirror');

        // A relates_to B exists (created from A's side).
        $admin->post('/?page=task&id=' . $a, [
            'action' => 'link_task', 'task_id' => (string)$a, 'related_task_id' => (string)$b, 'link_type' => 'relates_to',
        ]);

        // A comment on B referencing A would auto-create the reverse row in
        // the pre-298 world - now it must skip silently: one link covers
        // both tasks, and the reference itself still renders as its link.
        $response = $admin->post('/?page=task&id=' . $b, [
            'action' => 'comment', 'task_id' => (string)$b,
            'body' => 'Same context as #' . $a . ', no second relation please.',
        ]);
        $this->assertSame(302, $response->status);
        $this->assertSame(1, $this->linkCount($a, $b), 'no reverse duplicate row from the auto link');
        $rows = TestServer::pdo()->query("SELECT task_id,related_task_id FROM task_links WHERE (task_id=$a AND related_task_id=$b) OR (task_id=$b AND related_task_id=$a)")->fetchAll();
        $this->assertSame([(string)$a], [(string)$rows[0]['task_id']], 'the surviving row is the original forward one');

        // The forward auto-link still works for a pair that has no relation
        // yet - the skip must not over-fire.
        $c = $admin->createTask('Auto link fresh');
        $admin->post('/?page=task&id=' . $b, [
            'action' => 'comment', 'task_id' => (string)$b,
            'body' => 'Fresh pair: #' . $c . ' gets its link.',
        ]);
        $this->assertSame(1, $this->linkCount($b, $c), 'a pair without any relation still auto-links');
    }
}
