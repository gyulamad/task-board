<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #40: the board hands out ?page=tasks&task=NN shaped deep links (the
 * post-sign-in destination and the saved-search return both ride the task
 * list URL), and the list ignored the task=NN part - every deep link dropped
 * the visitor on the plain list and the ticket had to be found by hand,
 * while the canonical ?page=task&id=NN shape worked. The fix redirects a
 * known id to its canonical detail URL; an unknown or junk id is not an
 * error and falls back to the plain list this page already renders.
 */
final class TaskDeepLinkTest extends E2eTestCase
{
    public function test_known_task_id_redirects_to_the_canonical_detail_url(): void
    {
        $user = $this->adminSession();
        $taskId = $user->createTask('Deep link target #40');

        $response = $user->get('/?page=tasks&task=' . $taskId);
        $this->assertSame(302, $response->status, 'A known id must redirect to the canonical task URL.');
        $this->assertSame('?page=task&id=' . $taskId, (string)$response->header('location'));

        $detail = $user->get('/?page=task&id=' . $taskId);
        $this->assertSame(200, $detail->status);
        $this->assertTrue($detail->contains('Task #' . $taskId));
        $this->assertTrue($detail->contains('Deep link target #40'));
    }

    public function test_unknown_task_id_falls_back_to_the_plain_list_without_error(): void
    {
        $user = $this->adminSession();
        $user->createTask('List filler for the fallback');

        $missing = $user->get('/?page=tasks&task=999999');
        $this->assertSame(200, $missing->status, 'A missing id falls back to the list, no redirect, no error.');
        $this->assertFalse($missing->contains('999999'));
        $this->assertTrue($missing->contains('List filler for the fallback'));

        $junk = $user->get('/?page=tasks&task=abc');
        $this->assertSame(200, $junk->status, 'A junk id falls back to the plain list too.');
        $this->assertTrue($junk->contains('List filler for the fallback'));
    }
}
