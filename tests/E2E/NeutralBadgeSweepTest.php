<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #292: every neutral label renders the app's gray badge, not white -
 * "On the task page the priority is white. We need the same gray as is on
 * the kanban page. This should be true for all the previously white labely
 * things everywhere. bake it into the css and be DRY."
 *
 * Task #284 v2 already made the KANBAN's neutral labels gray: both swapped
 * to text-bg-secondary, the app's neutral-badge idiom (the Archived,
 * link-type and saved-search-count badges) and the same #6c757d gray the
 * default status badge (#230) renders - gray in both themes with no
 * theme-scoped CSS. This sweep extends that one shared token to every
 * remaining white text-bg-light badge: the task list's Priority column
 * badge (the reported one), the waterflow complexity badge, the templates
 * list's Type badge, the activity page's method badge, the chat attachment
 * badge and the non-overdue deadline badge of tb_deadline_cell.
 *
 * One deliberate exception, flagged on the ticket for Admin's veto: the
 * status badge fallback that still renders text-bg-light is #230's
 * CLASSIC-WHITE opt-out (the Settings checkbox stores the disable marker;
 * StatusDefaultColorTest pins it both ways) - a tested feature contract,
 * not a stray neutral label. Untouched here.
 */
final class NeutralBadgeSweepTest extends E2eTestCase
{
    private function assertNoWhiteBadge(string $body, string $surface): void
    {
        $this->assertStringNotContainsString('badge text-bg-light', $body, $surface . ': no white text-bg-light badge survives the #292 sweep.');
    }

    /** Creates a task through the real form; extra fields (priority, complexity, deadline) ride the POST. */
    private function createTask(AppSession $session, string $title, array $extra = []): int
    {
        $session->get('/?page=new');
        $response = $session->post('/?page=new', array_merge([
            'action' => 'save_task', 'id' => '0', 'title' => $title,
            'description' => 'Sweep fixture.', 'status_id' => '1',
            'parent_id' => '', 'assignees' => [],
        ], $extra));
        $this->assertSame(302, $response->status, 'The fixture task saves. Body: ' . substr($response->body, 0, 500));
        if (!preg_match('/page=task&id=(\d+)/', (string)$response->header('location'), $m)) {
            $this->fail('Task creation did not redirect to the task page.');
        }
        return (int)$m[1];
    }

    public function test_the_task_list_priority_badge_is_gray(): void
    {
        $admin = $this->adminSession();
        $this->createTask($admin, 'Priority label task', ['priority' => '7']);

        $page = $admin->get('/?page=tasks');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('<span class="badge text-bg-secondary" title="Priority">&times;7</span>', $page->body, 'The reported white priority badge renders the kanban gray now.');
        $this->assertNoWhiteBadge($page->body, 'Task list');
    }

    public function test_the_waterflow_complexity_badge_is_gray(): void
    {
        $admin = $this->adminSession();
        $this->createTask($admin, 'Complexity label task', ['complexity' => '3']);

        $page = $admin->get('/?page=waterflow');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('<span class="badge text-bg-secondary" title="Complexity">&times;3</span>', $page->body, 'The waterflow block\'s complexity label renders the neutral gray.');
        $this->assertNoWhiteBadge($page->body, 'Waterflow');
    }

    public function test_the_activity_method_badge_is_gray(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Activity label task'); // every authenticated request lands in the log
        $page = $admin->get('/?page=activity');
        $this->assertSame(200, $page->status);
        $this->assertTrue((bool)preg_match('/<span class="badge text-bg-secondary">POST<\/span>/', $page->body), 'The request method badge renders the neutral gray.');
        $this->assertNoWhiteBadge($page->body, 'Activity');
    }

    public function test_the_templates_type_badge_is_gray(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=template_new', [
            'action' => 'save_template', 'id' => '0', 'type' => 'task',
            'name' => 'Sweep fixture template', 'description' => 'Fixture description.',
        ]);

        $page = $admin->get('/?page=templates');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('<span class="badge text-bg-secondary">task</span>', $page->body, 'The template type badge renders the neutral gray.');
        $this->assertNoWhiteBadge($page->body, 'Templates');
    }

    public function test_the_deadline_badges_are_gray(): void
    {
        $admin = $this->adminSession();
        $id = $this->createTask($admin, 'Deadline label task', ['deadline' => '2030-01-01']);

        $task = $admin->get('/?page=task&id=' . $id);
        $this->assertStringContainsString('<span class="badge text-bg-secondary" title="Deadline">2030-01-01</span>', $task->body, 'The task page\'s non-overdue deadline badge renders the neutral gray.');
        $list = $admin->get('/?page=tasks');
        $this->assertStringContainsString('<td><span class="badge text-bg-secondary" title="Deadline">2030-01-01</span></td>', $list->body, 'The list\'s deadline cell renders the neutral gray.');
        $this->assertNoWhiteBadge($task->body, 'Task page');
        $this->assertNoWhiteBadge($list->body, 'Task list');
    }

    public function test_the_chat_attachment_badge_is_gray(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=admin', [
            'action' => 'add_user',
            'username' => 'sweeppeer',
            'display_name' => 'Sweep Peer',
            'password' => 'SweepPeerPass1',
            'role' => 'user',
        ]);
        $alice = new AppSession('sweeppeer', 'SweepPeerPass1');
        $aliceId = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='sweeppeer'")->fetchColumn();

        // The composer carries the one-time send token (#87): open the
        // conversation first, read the token, then send with it.
        $composer = $admin->get('/?page=messages&u=' . $aliceId);
        $this->assertSame(1, preg_match('/name="send_token" value="([^"]+)"/', $composer->body, $token), 'The composer renders the one-time send token (#87).');

        $file = tempnam(sys_get_temp_dir(), 'sweep-');
        file_put_contents($file, 'attachment payload');
        $response = $admin->upload('/?page=messages', [
            'action' => 'send_message',
            'recipient_id' => (string)$aliceId,
            'body' => 'Sweep fixture attachment',
            'send_token' => $token[1],
        ], 'attachment', $file, 'sweep-fixture.txt', 'text/plain');
        unlink($file);
        $this->assertSame(302, $response->status);

        $page = $admin->get('/?page=messages&u=' . $aliceId); // #195: the explicit ?u= open (the param carries the peer's user id)
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('badge text-bg-secondary text-decoration-none tb-chat-attachment', $page->body, 'The chat attachment badge renders the neutral gray.');
        $this->assertNoWhiteBadge($page->body, 'Messages');
    }
}
