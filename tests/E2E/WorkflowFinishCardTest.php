<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #99 T8: the task view's finish card - option select + comment box +
 * Finish button, rendered only for an assignee (or admin) while the task's
 * current status has finish options, hidden on archived tasks and from
 * everyone else. The comment box carries the required marker for an option
 * that demands one (the card's own data attribute drives it). The two end-
 * to-end flows drive the RENDERED form - the option id is read out of the
 * page HTML the worker actually saw - through the real T7 endpoint:
 * "Done" moves the status and frees the task, "Needs feedback" saves the
 * comment and sends the task to its creator.
 */
final class WorkflowFinishCardTest extends E2eTestCase
{
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->adminSession();
        $this->adminId = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='admin'")->fetchColumn();
    }

    private function createUser(string $username, string $display, string $password): int
    {
        $this->admin->post('/?page=admin', [
            'action' => 'add_user', 'username' => $username,
            'display_name' => $display, 'password' => $password, 'role' => 'user',
        ]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='" . $username . "'")->fetchColumn();
        $this->assertGreaterThan(0, $id, 'The test user was created.');
        return $id;
    }

    private function worker(string $name = 'worker'): array
    {
        $id = $this->createUser($name, ucfirst($name) . ' User', $name . 'Pass12345');
        return ['id' => $id, 'session' => new AppSession($name, $name . 'Pass12345')];
    }

    private function addOutcome(int $statusId, string $label, string $mode, ?int $nextStatusId, bool $requireComment = false): int
    {
        $pdo = TestServer::pdo();
        $s = $pdo->prepare('INSERT INTO status_outcomes(status_id,label,next_status_id,assign_mode,require_comment,sort_order) VALUES(?,?,?,?,?,?)');
        $s->execute([$statusId, $label, $nextStatusId, $mode, $requireComment ? 1 : 0, 0]);
        return (int)$pdo->lastInsertId();
    }

    /** The option id a real worker would submit: read out of the card HTML. */
    private function optionIdFromCard(string $body, string $label): int
    {
        $this->assertSame(1, preg_match('/<option value="(\d+)"[^>]*>' . preg_quote($label, '/') . '</', $body, $m), 'The card renders the "' . $label . '" option.');
        return (int)$m[1];
    }

    public function test_finish_card_renders_for_assignee_when_the_status_has_options(): void
    {
        $worker = $this->worker();
        $taskId = $this->admin->createTask('With options', ['assignees' => [(string)$worker['id']]]);
        $this->addOutcome(1, 'Done', 'unassign', 2);
        $this->addOutcome(1, 'Needs feedback', 'creator', 2, true);

        $page = $worker['session']->get('/?page=task&id=' . $taskId)->body;
        $this->assertStringContainsString('id="finish"', $page, 'The finish card renders for the assignee.');
        $this->assertStringContainsString('id="tb-finish-option"', $page, 'The option select is there.');
        $this->assertStringContainsString('>Done</option>', $page);
        $this->assertStringContainsString('>Needs feedback</option>', $page);
        $this->assertStringContainsString('name="comment"', $page, 'The comment box is there.');
        $this->assertStringContainsString('>Finish</button>', $page, 'The Finish button is there.');
        // The required marker rides the option that demands a comment.
        $this->assertSame(1, preg_match('/<option value="\d+" data-tb-finish-require-comment="1">Needs feedback</', $page), 'The require-comment attribute marks the demanding option.');
        $this->assertSame(1, preg_match('/<option value="\d+" data-tb-finish-require-comment="0">Done</', $page), 'The free option carries the 0 flag.');
        $this->assertStringContainsString('data-tb-finish-req', $page, 'The required badge hook is rendered.');
        // The form posts the real endpoint with the real fields.
        $this->assertSame(1, preg_match('/<form method="post" action="\?page=task_finish"/', $page), 'The card posts to page=task_finish.');
        $this->assertStringContainsString('name="action" value="task_finish"', $page);
        $this->assertStringContainsString('name="task_id" value="' . $taskId . '"', $page);
    }

    public function test_finish_card_hidden_when_the_status_has_no_options(): void
    {
        $worker = $this->worker();
        $taskId = $this->admin->createTask('No options here', ['assignees' => [(string)$worker['id']]]);
        // Status 1 has no outcomes: nobody sees the card - not even the admin.
        $page = $worker['session']->get('/?page=task&id=' . $taskId)->body;
        $this->assertStringNotContainsString('id="finish"', $page, 'No options, no card.');
        $pageAdmin = $this->admin->get('/?page=task&id=' . $taskId)->body;
        $this->assertStringNotContainsString('id="finish"', $pageAdmin, 'The admin sees no card either.');
    }

    public function test_finish_card_hidden_from_non_assignees_but_visible_to_admin(): void
    {
        $worker = $this->worker();
        $outsider = $this->worker('outsider');
        $taskId = $this->admin->createTask('Not yours to finish', ['assignees' => [(string)$worker['id']]]);
        $this->addOutcome(1, 'Done', 'unassign', 2);

        $page = $outsider['session']->get('/?page=task&id=' . $taskId)->body;
        $this->assertStringNotContainsString('id="finish"', $page, 'A non-assignee, non-admin sees no card.');
        $pageAdmin = $this->admin->get('/?page=task&id=' . $taskId)->body;
        $this->assertStringContainsString('id="finish"', $pageAdmin, 'The admin sees the card without being an assignee (the doc\'s "or admin").');
    }

    public function test_finish_card_hidden_on_an_archived_task(): void
    {
        $worker = $this->worker();
        $taskId = $this->admin->createTask('Archived work', ['assignees' => [(string)$worker['id']]]);
        $this->addOutcome(1, 'Done', 'unassign', 2);
        $this->admin->post('/?page=task&id=' . $taskId, ['action' => 'archive_task', 'id' => (string)$taskId]);

        $page = $this->admin->get('/?page=task&id=' . $taskId)->body;
        $this->assertStringNotContainsString('id="finish"', $page, 'Archived tasks are read-only: no finish card.');
    }

    public function test_done_flow_end_to_end_through_the_rendered_form(): void
    {
        $worker = $this->worker();
        $taskId = $this->admin->createTask('Done via the card', ['assignees' => [(string)$worker['id']]]);
        $this->addOutcome(1, 'Done', 'unassign', 2);

        // The worker reads the option off the card they were shown.
        $page = $worker['session']->get('/?page=task&id=' . $taskId)->body;
        $doneId = $this->optionIdFromCard($page, 'Done');
        // #147: the unassign finish hands the task to the next status's auto
        // pool - scope everyone out of it, so the roster lands empty.
        $this->scopeAllUsersOutOf(2);
        $r = $worker['session']->post('/?page=task_finish', [
            'action' => 'task_finish', 'task_id' => (string)$taskId,
            'outcome_id' => (string)$doneId, 'comment' => 'Shipped.',
        ]);
        $this->assertSame(302, $r->status);
        $after = $worker['session']->get('/?page=task&id=' . $taskId)->body;
        $this->assertStringContainsString('Finished: Done.', $after, 'The flash confirms the finish.');
        $this->assertSame(2, (int)TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $taskId)->fetchColumn(), 'The task moved to the option\'s next status.');
        $s = TestServer::pdo()->prepare('SELECT COUNT(*) FROM task_assignees WHERE task_id=?');
        $s->execute([$taskId]);
        $this->assertSame(0, (int)$s->fetchColumn(), 'Unassign cleared the roster.');
    }

    public function test_needs_feedback_flow_end_to_end_through_the_rendered_form(): void
    {
        $worker = $this->worker();
        $taskId = $this->admin->createTask('Feedback via the card', ['assignees' => [(string)$worker['id']]]);
        $this->addOutcome(1, 'Needs feedback', 'creator', 2, true);

        $page = $worker['session']->get('/?page=task&id=' . $taskId)->body;
        $fbId = $this->optionIdFromCard($page, 'Needs feedback');
        $r = $worker['session']->post('/?page=task_finish', [
            'action' => 'task_finish', 'task_id' => (string)$taskId,
            'outcome_id' => (string)$fbId, 'comment' => 'Blocked on the spec - creator, please advise.',
        ]);
        $this->assertSame(302, $r->status);
        $after = $worker['session']->get('/?page=task&id=' . $taskId)->body;
        $this->assertStringContainsString('Finished: Needs feedback.', $after);
        $this->assertSame(2, (int)TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $taskId)->fetchColumn(), 'The task sits in the feedback status.');
        $s = TestServer::pdo()->prepare('SELECT user_id FROM task_assignees WHERE task_id=?');
        $s->execute([$taskId]);
        $this->assertSame([$this->adminId], array_map('intval', array_column($s->fetchAll(), 'user_id')), 'Creator mode sent the task to its creator.');
        $s = TestServer::pdo()->prepare('SELECT COUNT(*) FROM comments WHERE task_id=? AND body=?');
        $s->execute([$taskId, 'Blocked on the spec - creator, please advise.']);
        $this->assertSame(1, (int)$s->fetchColumn(), 'The finish comment is saved.');
    }
}
