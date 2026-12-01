<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #280: references in the free text - while a comment or a description
 * is being typed, a '#' token offers a task autocomplete and an '@' token a
 * user autocomplete (the ?page=mention_search feed + the shared popup); on
 * save, the comment's/description's #id references become relates_to links
 * and its @username references notify the mentioned users with a link to
 * where they were mentioned; on display, the stored tokens render as their
 * links and everything else keeps the exact plain escape it always had.
 */
final class TaskTextReferencesTest extends E2eTestCase
{
    private function createRegularUser(AppSession $admin, string $username): AppSession
    {
        $admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => $username,
            'display_name' => ucfirst($username),
            'password' => $username . 'Pass12345',
            'role' => 'user',
        ]);
        return new AppSession($username, $username . 'Pass12345');
    }

    public function test_the_mention_feed_serves_tasks_and_users_and_refuses_guests(): void
    {
        // A guest gets the same 403 JSON the other feeds answer with - the
        // textareas it serves never render for anonymous visitors.
        $guest = new AppSession();
        $refused = $guest->get('/?page=mention_search&scope=tasks&q=anything');
        $this->assertSame(403, $refused->status, 'the feed is login-guarded');

        $admin = $this->adminSession();
        $alpha = $admin->createTask('Alpha widget task');
        $this->createRegularUser($admin, 'mentionee');

        $tasks = json_decode($admin->get('/?page=mention_search&scope=tasks&q=widget')->body, true);
        $this->assertSame(200, $admin->get('/?page=mention_search&scope=tasks&q=widget')->status);
        $labels = array_column($tasks['results'] ?? [], 'label');
        $this->assertContains('#' . $alpha . ' · Alpha widget task', $labels, 'the task autocomplete finds tasks by their title');

        $byId = json_decode($admin->get('/?page=mention_search&scope=tasks&q=' . $alpha)->body, true);
        $this->assertSame([(string)$alpha], array_column($byId['results'] ?? [], 'value'), 'a numeric query matches the exact task id too');

        $users = json_decode($admin->get('/?page=mention_search&scope=users&q=mention')->body, true);
        $this->assertSame(['mentionee'], array_column($users['results'] ?? [], 'value'), 'the user autocomplete finds users by their username');

        // A junk scope and an empty query answer an empty result list - the
        // popup stays closed, the endpoint never becomes an error page.
        $junk = json_decode($admin->get('/?page=mention_search&scope=junk&q=x')->body, true);
        $this->assertSame([], $junk['results'], 'a junk scope serves no rows');
        $empty = json_decode($admin->get('/?page=mention_search&scope=tasks&q=')->body, true);
        $this->assertSame([], $empty['results'], 'an empty query serves no rows');
    }

    public function test_a_comment_task_reference_creates_the_relates_to_link(): void
    {
        $admin = $this->adminSession();
        $source = $admin->createTask('Referencing task');
        $other = $admin->createTask('Referenced task');

        $response = $admin->post('/?page=task&id=' . $source, [
            'action' => 'comment', 'task_id' => (string)$source,
            'body' => 'Blocked context lives in #' . $other . ' and in #999999 which does not exist.',
        ]);
        $this->assertSame(302, $response->status, 'the comment saves');

        $links = TestServer::pdo()->query("SELECT task_id,related_task_id,link_type FROM task_links WHERE task_id=$source")->fetchAll();
        $this->assertCount(1, $links, 'the existing reference became exactly one relates_to link');
        $this->assertSame((string)$source, (string)$links[0]['task_id']);
        $this->assertSame((string)$other, (string)$links[0]['related_task_id']);
        $this->assertSame('relates_to', (string)$links[0]['link_type']);

        // The relationships card shows the new link (the anchor carries the
        // referenced task's title), and the unknown id left no row behind.
        $page = $admin->taskPage($source);
        $this->assertTrue($page->contains('>relates_to</span> <a href="?page=task&id=' . $other . '">#' . $other . ' Referenced task</a>'), 'the relationships card renders the auto link');

        // The reference is idempotent: re-commenting the same id writes no
        // second row.
        $admin->post('/?page=task&id=' . $source, [
            'action' => 'comment', 'task_id' => (string)$source,
            'body' => 'Again: #' . $other,
        ]);
        $count = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM task_links WHERE task_id=$source AND related_task_id=$other")->fetchColumn();
        $this->assertSame(1, $count, 'the same reference never duplicates the link');
    }

    public function test_a_comment_user_reference_notifies_the_mentioned_user(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Mentioning task');
        $this->createRegularUser($admin, 'pinged');

        $response = $admin->post('/?page=task&id=' . $id, [
            'action' => 'comment', 'task_id' => (string)$id,
            'body' => 'Heads up @pinged and @pinged again, plus @nobody who does not exist.',
        ]);
        $this->assertSame(302, $response->status);

        $rows = TestServer::pdo()->query("SELECT user_id,event,history_id FROM notifications WHERE task_id=$id AND event LIKE 'Mentioned by%'")->fetchAll();
        $this->assertCount(1, $rows, 'one mention notification per mentioned user, none for the unknown name');
        $this->assertSame('Mentioned by Administrator', $rows[0]['event'], 'the event names the ACTOR who did the mentioning, never the mentioned user (the live gesture test caught that exact mixup)');
        $this->assertNotSame('0', (string)$rows[0]['history_id'], 'the notification points at the history entry that mentioned them');

        // The mentioned user sees it in their own stream with the link to
        // where they were mentioned; the actor does not ping themselves.
        $pinged = new AppSession('pinged', 'pingedPass12345');
        $stream = $pinged->get('/?page=notifications');
        $this->assertTrue($stream->contains('Mentioned by Administrator'), 'the mention lands in the mentioned user\'s stream');
        $this->assertTrue($stream->contains('#' . $id . ' · Mentioning task'), 'the stream row links the task it came from');
        $actorRows = TestServer::pdo()->query("SELECT COUNT(*) FROM notifications n JOIN users u ON u.id=n.user_id WHERE n.task_id=$id AND u.username='admin'")->fetchColumn();
        $this->assertSame('0', (string)$actorRows, 'the actor never gets a mention row for their own text');
    }

    public function test_an_assignee_mention_is_not_pinged_twice_for_one_save(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Assignee mention task', ['assignees' => []]);
        $this->createRegularUser($admin, 'assignedmate');
        $this->createRegularUser($admin, 'bystander');
        $mateId = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='assignedmate'")->fetchColumn();
        $admin->post('/?page=task&id=' . $id, ['action' => 'quick_task_changes', 'id' => (string)$id, 'status_id' => '1', 'assignees' => [(string)$mateId]]);

        // The same save adds the mate as an assignee AND mentions them in the
        // comment; a bystander is mentioned in the very same comment, so the
        // test carries its own positive control - the mention engine is
        // proven live, and the mate's dedupe is proven beside it.
        $admin->post('/?page=task&id=' . $id, [
            'action' => 'quick_task_changes', 'id' => (string)$id, 'status_id' => '2',
            'assignees' => [(string)$mateId], 'body' => 'Welcome @assignedmate, and @bystander for the record',
        ]);
        $bystanderId = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='bystander'")->fetchColumn();
        $bystanderRows = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM notifications WHERE task_id=$id AND user_id=$bystanderId AND event LIKE 'Mentioned by%'")->fetchColumn();
        $this->assertSame(1, $bystanderRows, 'the bystander mention in the same save pinged exactly once - the engine is live');
        $mentionRows = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM notifications WHERE task_id=$id AND user_id=$mateId AND event LIKE 'Mentioned by%'")->fetchColumn();
        $this->assertSame(0, $mentionRows, 'an assignee covered by the save\'s own pings gets no duplicate mention row');
    }

    public function test_a_description_reference_links_and_notifies_on_save(): void
    {
        $admin = $this->adminSession();
        $other = $admin->createTask('Referenced by description');
        $this->createRegularUser($admin, 'described');

        $admin->get('/?page=new');
        $response = $admin->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => 'Task with references',
            'description' => 'Follows #' . $other . ', owner is @described', 'status_id' => '1',
            'parent_id' => '', 'assignees' => [],
        ]);
        $this->assertSame(302, $response->status);
        $id = (int)TestServer::pdo()->query("SELECT id FROM tasks WHERE title='Task with references'")->fetchColumn();

        $link = TestServer::pdo()->query("SELECT link_type FROM task_links WHERE task_id=$id AND related_task_id=$other")->fetchColumn();
        $this->assertSame('relates_to', $link, 'the description reference became a relates_to link');

        $rows = TestServer::pdo()->query("SELECT event FROM notifications WHERE task_id=$id AND event LIKE 'Mentioned by%'")->fetchAll();
        $this->assertCount(1, $rows, 'the description mention notified the mentioned user');
    }

    public function test_the_stored_references_render_as_links_and_junk_stays_escaped(): void
    {
        $admin = $this->adminSession();
        $other = $admin->createTask('Rendered reference target');
        $id = $admin->createTask('Rendering task');

        $admin->post('/?page=task&id=' . $id, [
            'action' => 'comment', 'task_id' => (string)$id,
            'body' => 'See #' . $other . ' and @admin; ignore #999999, @nobody, glued #12' . $id . 'x, markup <b>bold</b> and a lone # and @.',
        ]);
        $page = $admin->taskPage($id);

        $this->assertTrue(
            $page->contains('<a class="fw-semibold text-decoration-none" href="?page=task&id=' . $other . '" title="Rendered reference target">#' . $other . '</a>'),
            'the existing task reference renders as its link'
        );
        $this->assertTrue($page->contains('>@admin</a>'), 'the existing user reference renders as its link');
        $this->assertTrue($page->contains('#999999'), 'an unknown id stays plain text');
        $this->assertTrue($page->contains('@nobody'), 'an unknown username stays plain text');
        $this->assertTrue($page->contains('&lt;b&gt;bold&lt;/b&gt;'), 'markup stays escaped');
        $this->assertFalse(str_contains($page->body, '<b>bold'), 'no raw HTML from a comment body');
    }

    public function test_the_autocomplete_is_wired_on_every_reference_surface(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Wiring task');

        // The task page: the quick-change comment box and the archived comment
        // box carry the marker, the shared popup engine and its feed URL ride
        // the page.
        $taskPage = $admin->taskPage($id)->body;
        $this->assertTrue(str_contains($taskPage, 'name="body" rows="3" id="tb-quick-comment" placeholder="Write a comment..." data-tb-mention'), 'the quick-change comment box is marked for the autocomplete');
        $this->assertTrue(str_contains($taskPage, 'tb-mention-list'), 'the shared popup engine is on the task page');
        $this->assertTrue(str_contains($taskPage, '?page=mention_search&scope='), 'the engine queries the mention feed');
        $this->assertFalse(str_contains($taskPage, '.focus('), 'the mention popup never moves the focus either - every keystroke stays in the textarea (the #237 contract, extended to the new engine)');

        // The create/edit form: the description textarea carries the marker
        // and the same engine.
        $formPage = $admin->get('/?page=new')->body;
        $this->assertTrue(str_contains($formPage, 'name="description" rows="5" data-tb-mention'), 'the description textarea is marked for the autocomplete');
        $this->assertTrue(str_contains($formPage, 'tb-mention-list'), 'the shared popup engine is on the create form');

        // The messages composer is NOT a reference surface - its textarea
        // stays unmarked (chat is not a task text).
        $messages = $admin->get('/?page=messages')->body;
        $this->assertFalse(str_contains($messages, 'data-tb-mention'), 'the messages composer stays outside the reference grammar');
    }
}
