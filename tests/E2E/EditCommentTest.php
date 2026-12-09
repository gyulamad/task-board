<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #259: the task edit form carries an optional Comment box - the editor
 * explains the reason of the change in the very save that makes the change.
 * The comment is a regular comment row (with the same "Comment added"
 * history event every other comment writes), it commits inside the very
 * transaction as the field writes and the roster rewrite (the #207 contract
 * carried over to the full form), an empty box saves no comment and the
 * edit behaves exactly as before, and the create form has no such box - a
 * forged comment field on the create path writes nothing.
 */
final class EditCommentTest extends E2eTestCase
{
    private function createUser(string $username, string $display, string $password): int
    {
        $admin = $this->adminSession();
        $admin->post('/?page=admin', [
            'action' => 'add_user', 'username' => $username,
            'display_name' => $display, 'password' => $password, 'role' => 'user',
        ]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='" . $username . "'")->fetchColumn();
        $this->assertGreaterThan(0, $id, 'The test user was created.');
        return $id;
    }

    /** Posts the edit form the way the browser submits it. */
    private function postEdit(int $taskId, array $overrides = []): \TaskBoard\Tests\Support\HttpResponse
    {
        $fields = array_merge([
            'action' => 'save_task', 'id' => (string)$taskId,
            'title' => 'Edited title', 'description' => 'Edited description',
            'status_id' => '1', 'complexity' => '1', 'priority' => '1',
            'parent_id' => '', 'assignees' => [],
        ], $overrides);
        return $this->adminSession()->post('/?page=edit&id=' . $taskId, $fields);
    }

    public function test_the_edit_form_offers_an_optional_comment_box_and_create_does_not(): void
    {
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('Edit comment box');

        $page = $this->adminSession()->get('/?page=edit&id=' . $taskId);
        $this->assertSame(200, $page->status, 'The edit page renders.');
        $this->assertStringContainsString('name="comment" rows="3" id="task-edit-comment"', $page->body, 'The #259 comment box lives on the edit form.');
        $this->assertStringContainsString('Explain the reason of this change (optional)...', $page->body, 'The placeholder names what the box is for.');
        $this->assertStringContainsString('Optional - an empty box saves no comment.', $page->body, 'The box says it is optional.');
        // The box sits inside the task form, before its Save button - one
        // save button commits the fields and the comment together.
        $formAt = strpos($page->body, 'id="task-form"');
        $boxAt = strpos($page->body, 'id="task-edit-comment"');
        $saveAt = strpos($page->body, 'Save task</button>');
        $this->assertNotFalse($formAt);
        $this->assertNotFalse($boxAt);
        $this->assertNotFalse($saveAt);
        $this->assertGreaterThan($formAt, $boxAt, 'The comment box is part of the task form.');
        $this->assertGreaterThan($boxAt, $saveAt, 'The comment box sits before the one Save button.');

        $create = $this->adminSession()->get('/?page=new');
        $this->assertSame(200, $create->status, 'The create page renders.');
        $this->assertStringNotContainsString('id="task-edit-comment"', $create->body, 'The create form has no change to explain - no comment box.');
        $this->assertStringNotContainsString('name="comment"', $create->body, 'No comment field rides the create form.');
    }

    public function test_an_edit_save_with_a_comment_stores_comment_fields_and_history_in_one_save(): void
    {
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('Before the edit', ['assignees' => [(string)$workerId]]);
        $adminId = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='admin'")->fetchColumn();

        $response = $this->postEdit($taskId, [
            'title' => 'After the edit', 'description' => 'Created by the test suite',
            'status_id' => '2', 'assignees' => [(string)$workerId],
            'comment' => 'Status moved because the analysis is done - recorded with the save.',
        ]);
        $this->assertSame(302, $response->status, 'The edit save redirects to the task.');
        $this->assertStringContainsString('page=task&id=' . $taskId . '#comments', (string)$response->header('location'), 'A save that carried a comment lands on the comment anchor.');

        $page = $this->adminSession()->taskPage($taskId);
        $this->assertStringContainsString('Comment added.', $page->body, 'The ribbon names the comment.');
        $this->assertStringContainsString('Status moved because the analysis is done - recorded with the save.', $page->body, 'The comment renders in the thread.');
        $this->assertStringContainsString('<h1 class="h3">After the edit</h1>', $page->body, 'The field change really landed in the same save.');

        $comment = TestServer::pdo()->query("SELECT user_id, body FROM comments WHERE task_id=$taskId ORDER BY id")->fetchAll();
        $this->assertCount(1, $comment, 'Exactly one comment row was written by the edit save.');
        $this->assertSame('Status moved because the analysis is done - recorded with the save.', $comment[0]['body']);
        $this->assertSame($adminId, (int)$comment[0]['user_id'], 'The comment belongs to the editor who saved.');

        $events = TestServer::pdo()->query("SELECT event, field FROM task_history WHERE task_id=$taskId AND id > 1 ORDER BY id")->fetchAll();
        $this->assertCount(4, $events, 'The save event, one field row per changed field and the comment event.');
        $this->assertSame('Task updated', $events[0]['event'], 'The full save event keeps the #54 sentence shape.');
        $this->assertSame('title', $events[1]['field']);
        $this->assertSame('status', $events[2]['field']);
        $this->assertSame('Comment added', $events[3]['event'], 'The comment event rides the same save.');
        $this->assertSame('IN PROGRESS', (string)TestServer::pdo()->query("SELECT s.name FROM tasks t JOIN statuses s ON s.id=t.status_id WHERE t.id=$taskId")->fetchColumn(), 'The status really moved in the same save.');
        $this->assertSame('1', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM task_assignees WHERE task_id=$taskId")->fetchColumn(), 'The roster really moved in the same save.');
    }

    public function test_an_edit_save_without_a_comment_behaves_exactly_as_before(): void
    {
        $this->adminSession();
        $taskId = $this->adminSession()->createTask('No comment edit');

        // The field omitted entirely (a pre-#259 client or a forged POST).
        // The description stays as created, so the only changed field is the
        // title and the audit stays exactly two rows per save.
        // #147: the roster rides explicitly (admin) - a save without the
        // assignees field would clear it and hand the task to the auto pool,
        // which is the #147 engine's documented path, not this test's subject.
        $response = $this->postEdit($taskId, ['title' => 'Edited once', 'description' => 'Created by the test suite', 'assignees' => ['1']]);
        $this->assertSame(302, $response->status, 'The edit save redirects to the task.');
        $this->assertStringNotContainsString('#comments', (string)$response->header('location'), 'A save without a comment does not land on the comment anchor.');
        $this->assertSame('0', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM comments WHERE task_id=$taskId")->fetchColumn(), 'No comment row is written.');
        $this->assertSame('Edited once', (string)TestServer::pdo()->query("SELECT title FROM tasks WHERE id=$taskId")->fetchColumn(), 'The field change landed as before.');

        // A whitespace-only box is still an empty box (the trim rule).
        $response = $this->postEdit($taskId, ['title' => 'Edited twice', 'description' => 'Created by the test suite', 'comment' => '   ', 'assignees' => ['1']]);
        $this->assertSame(302, $response->status);
        $this->assertStringNotContainsString('#comments', (string)$response->header('location'));
        $this->assertSame('0', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM comments WHERE task_id=$taskId")->fetchColumn(), 'A whitespace-only box saves no comment.');

        $events = TestServer::pdo()->query("SELECT event, field FROM task_history WHERE task_id=$taskId AND id > 1 ORDER BY id")->fetchAll();
        // The create's #147 auto-assign event rides before the two saves;
        // each save still writes exactly its own two rows.
        $this->assertCount(5, $events, 'The create auto-assign event + two saves x (the save event + the title row), no comment event.');
        $this->assertMatchesRegularExpression('/^Auto-assigned to/', (string)$events[0]['event'], 'The engine announcement is the create own event.');
        $this->assertSame('Task updated', $events[1]['event']);
        $this->assertSame('title', $events[2]['field']);
        $this->assertSame('Task updated', $events[3]['event']);
        $this->assertSame('title', $events[4]['field']);
    }

    public function test_a_comment_field_on_the_create_path_writes_nothing(): void
    {
        $this->adminSession();
        $response = $this->adminSession()->post('/?page=new', [
            'action' => 'save_task', 'id' => '0',
            'title' => 'Forged comment on create', 'description' => 'Created by the test suite',
            'status_id' => '1', 'comment' => 'This must not become a comment.',
        ]);
        $this->assertSame(302, $response->status, 'The create save redirects to the task.');
        preg_match('/page=task&id=(\d+)/', (string)$response->header('location'), $m);
        $taskId = (int)($m[1] ?? 0);
        $this->assertGreaterThan(0, $taskId, 'The task was created.');
        $this->assertSame('0', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM comments WHERE task_id=$taskId")->fetchColumn(), 'A forged comment field on the create path writes no comment row.');
        $this->assertStringNotContainsString('#comments', (string)$response->header('location'), 'The create redirect keeps its historical shape.');
    }

    public function test_a_failed_edit_save_leaves_no_comment_and_no_field_change_behind(): void
    {
        $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $this->adminSession()->createTask('No partial saves', ['assignees' => [(string)$workerId]]);

        $response = $this->postEdit($taskId, [
            'title' => 'Must not land', 'status_id' => '999',
            'comment' => 'This must not survive a failed save.',
        ]);
        $this->assertSame(200, $response->status, 'The failure re-renders the edit page with the error.');
        $this->assertStringContainsString('Choose a valid status.', $response->body);
        $this->assertSame('0', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM comments WHERE task_id=$taskId")->fetchColumn(), 'No comment row survives a failed save.');
        $this->assertStringNotContainsString('This must not survive a failed save.', $response->body, 'The unsaved comment renders nowhere.');
        $this->assertSame('No partial saves', (string)TestServer::pdo()->query("SELECT title FROM tasks WHERE id=$taskId")->fetchColumn(), 'The title is untouched.');
        $this->assertSame('TODO', (string)TestServer::pdo()->query("SELECT s.name FROM tasks t JOIN statuses s ON s.id=t.status_id WHERE t.id=$taskId")->fetchColumn(), 'The status is untouched.');
        $this->assertSame('1', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM task_assignees WHERE task_id=$taskId")->fetchColumn(), 'The roster is untouched.');
    }
}
