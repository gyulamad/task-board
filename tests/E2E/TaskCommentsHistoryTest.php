<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #142: the task page's long lists paginate. The comments load with a
 * fixed 20-per-page window, the LATEST page by default (a bare task URL and
 * a posted-comment redirect land on the newest entries with the #comments
 * anchor intact), the pager pages back in time through ?p, and a comment
 * permalink (?page=task&id=N&comment=ID - the shape the requester-flag
 * toggle issues and the page's own fallback script hands old #comment-ID
 * fragments to) resolves to the exact page holding the comment. The full
 * inline history list leaves the task page: the card keeps one compact
 * recent-activity line (the last entry) and a View history button opening
 * the per-ticket list ?page=task_history&task=N, newest first, paginated,
 * every entry still linking into the unchanged per-entry audit route
 * ?page=task_history&id=N. No data changes - the rows are read differently.
 */
final class TaskCommentsHistoryTest extends E2eTestCase
{
    /** Posts $n distinct comments through the real comment action; each one
     * also writes its 'Comment added' history row, so the history list
     * grows with the comments. */
    private function seedComments(AppSession $admin, int $taskId, int $n): void
    {
        for ($i = 1; $i <= $n; $i++) {
            $body = sprintf('comment-%02d body', $i);
            $admin->post('/?page=task&id=' . $taskId, [
                'action' => 'comment', 'task_id' => (string)$taskId, 'body' => $body,
            ]);
        }
    }

    public function test_the_comments_show_the_latest_page_by_default_and_page_back_in_time_142(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Paged comments');
        $this->seedComments($admin, $taskId, 25);

        // The bare task URL lands on the LATEST page: the newest comments are
        // rendered, the oldest are not, the pager is there.
        $page = $admin->taskPage($taskId);
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('comment-25 body', $page->body, 'The latest page shows the newest comment.');
        $this->assertStringNotContainsString('comment-01 body', $page->body, 'The latest page does not load the oldest comments.');
        $this->assertStringContainsString('Page 2 of 2', $page->body, 'The pager announces the pages.');
        $this->assertStringContainsString('?page=task&amp;id=' . $taskId . '&amp;p=1#comments', $page->body, 'The pager links carry the task URL state and the #comments anchor.');
        $this->assertStringContainsString('(25)', $page->body, 'The heading carries the total comment count.');

        // Page 1 holds the oldest entries.
        $first = $admin->get('/?page=task&id=' . $taskId . '&p=1');
        $this->assertStringContainsString('comment-01 body', $first->body, 'Page 1 shows the oldest comment.');
        $this->assertStringNotContainsString('comment-25 body', $first->body, 'Page 1 does not load the newest comments.');

        // Junk pages clamp: beyond the end is the last page, zero is the first.
        $over = $admin->get('/?page=task&id=' . $taskId . '&p=99');
        $this->assertStringContainsString('comment-25 body', $over->body, 'A page beyond the end clamps to the last page.');
        $zero = $admin->get('/?page=task&id=' . $taskId . '&p=0');
        $this->assertStringContainsString('comment-01 body', $zero->body, 'A zero page clamps to the first page.');
    }

    public function test_a_posted_comment_redirects_to_the_latest_page_and_a_permalink_resolves_to_its_page_142(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Paged comment redirects');
        $this->seedComments($admin, $taskId, 25);

        // Posting a comment redirects to the bare task URL + #comments - the
        // default render is the latest page, so the new comment is visible.
        $r = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'comment', 'task_id' => (string)$taskId, 'body' => 'the newest one',
        ]);
        $this->assertSame(302, $r->status, 'A posted comment redirects.');
        $this->assertSame('?page=task&id=' . $taskId . '#comments', $r->header('Location'), 'The redirect lands on the latest page.');
        $page = $admin->get($r->header('Location'));
        $this->assertStringContainsString('the newest one', $page->body, 'The posted comment renders on the landing page.');

        // A permalink through the comment= resolver: comment-07 sits on page
        // 1 (oldest first) - the redirect carries the page AND the anchor.
        // The lookup is a temporary statement expression: a kept-open cursor
        // would hold a SQLite read lock and stall the served request's own
        // writes (the repo's test lookups follow the same shape).
        $cid = (int)TestServer::pdo()->query("SELECT id FROM comments WHERE body='comment-07 body'")->fetchColumn();
        $this->assertGreaterThan(0, $cid, 'The seeded comment exists.');
        $jump = $admin->get('/?page=task&id=' . $taskId . '&comment=' . $cid);
        $this->assertSame(302, $jump->status, 'The comment= permalink resolves.');
        $this->assertSame('?page=task&id=' . $taskId . '&p=1#comment-' . $cid, $jump->header('Location'), 'The resolver redirects to the page holding the comment, with the anchor.');
        // The served page keeps the fallback for old-style #comment-ID
        // fragments (saved permalinks from before the pagination): it hands
        // them to the same resolver when the anchor is not on this page.
        $withScript = $admin->get('/?page=task&id=' . $taskId);
        $this->assertStringContainsString("location.replace('?page=task&id=" . $taskId . "&comment='+m[1]+'#comment-'+m[1]);", $withScript->body, 'The old-fragment fallback script is served.');
    }

    public function test_the_full_history_list_lives_on_its_own_page_behind_the_view_history_button_142(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('History trail');
        $this->seedComments($admin, $taskId, 25);
        // One more, older-titled state: a rename writes a Task updated row
        // with the field line the old inline list rendered on the task page.
        $admin->post('/?page=edit&id=' . $taskId, ['action' => 'save_task', 'id' => (string)$taskId, 'title' => 'Renamed ticket']);

        // The task page: exactly ONE history details link (the compact
        // recent-activity line) - the full inline list is gone.
        $page = $admin->taskPage($taskId);
        $this->assertSame(1, substr_count($page->body, '?page=task_history&id='), 'The task page renders only the last entry\'s details link.');
        $this->assertStringNotContainsString('History trail', $page->body, 'The rename\'s field line (old inline shape) no longer renders on the task page.');
        $this->assertStringContainsString('?page=task_history&task=' . $taskId, $page->body, 'The View history button links the per-ticket list.');

        // The list page: newest first, paginated, entries link into the
        // per-entry audit route.
        $list = $admin->get('/?page=task_history&task=' . $taskId);
        $this->assertSame(200, $list->status);
        $this->assertStringContainsString('Renamed ticket', $list->body, 'The newest entry (the rename) leads the list.');
        $this->assertStringContainsString('Page 1 of 2', $list->body, 'The history list paginates and leads with its newest page.');
        $this->assertSame(20, substr_count($list->body, '?page=task_history&id='), 'Each rendered entry links into the per-entry audit route.');
        $this->assertStringNotContainsString('comment-01 body', $list->body, 'The oldest entries sit on the last page.');

        // The last page holds the oldest entries; the pager carries state.
        $last = $admin->get('/?page=task_history&task=' . $taskId . '&p=2');
        $this->assertStringContainsString('comment-01 body', $last->body, 'The oldest history entries render on the last page.');

        // The per-entry audit route is unchanged.
        $entryId = (int)TestServer::pdo()->query("SELECT id FROM task_history WHERE task_id=" . $taskId . " AND event='Comment added' ORDER BY id LIMIT 1")->fetchColumn();
        $detail = $admin->get('/?page=task_history&id=' . $entryId);
        $this->assertSame(200, $detail->status);
        $this->assertStringContainsString('Change details', $detail->body, 'The per-entry audit view stays as it was.');

        // A bare history route still answers 404 (a menu link can not open it).
        $bare = $admin->get('/?page=task_history');
        $this->assertSame(404, $bare->status, 'A bare ?page=task_history stays a record-bound 404.');
        // A list for a missing task 404s like the task page does.
        $missing = $admin->get('/?page=task_history&task=424242');
        $this->assertSame(404, $missing->status, 'An unknown task\'s history list 404s.');
    }

    public function test_a_short_task_stays_exactly_as_it_was_142(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Short task');

        $page = $admin->taskPage($taskId);
        $this->assertSame(200, $page->status);
        $this->assertStringNotContainsString('aria-label="Comment pages"', $page->body, 'No pager renders for a task with no comments.');
        $this->assertStringContainsString('No comments yet.', $page->body, 'The empty comment state is intact.');
        $this->assertStringContainsString('View history', $page->body, 'The View history button renders on every task.');
        $list = $admin->get('/?page=task_history&task=' . $taskId);
        $this->assertSame(200, $list->status, 'The history list opens even when it is empty.');
        $this->assertStringNotContainsString('aria-label="History pages"', $list->body, 'A single-page history renders no pager.');
    }
}
