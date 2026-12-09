<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #208: the sign-out checklist. The development process (the know-how
 * document) expects an agent to check the TODO board before it leaves, yet
 * agents kept signing off with the TODO pool still full and an unread admin
 * reply in their chat - and a reply an exited agent left behind is a reply
 * it can never come back for inside the same session, because nothing pushes
 * it out of the board. The leaving moment itself now shows the check: the
 * first sign-out POST of a user with unfinished business renders the
 * checklist page (the session survives, nothing is consumed, the user is not
 * marked signed out) and only the explicit "Sign out anyway" confirm reaches
 * the session destroy. A user with nothing left behind never sees the page -
 * a hold-free sign-out stays the one-click flow it was before (#106 GET/POST
 * and logged-out flag contracts included).
 */
final class SignOutChecklistTest extends E2eTestCase
{
    private function createOtherUser(string $username): AppSession
    {
        $this->adminSession();
        $response = $this->admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => $username,
            'display_name' => ucfirst($username),
            'password' => $username . 'Pass12345',
            'role' => 'user',
        ]);
        $this->assertSame(302, $response->status, 'Creating the test user must succeed.');
        return new AppSession($username, $username . 'Pass12345');
    }

    private function userId(string $username): int
    {
        $s = TestServer::pdo()->prepare('SELECT id FROM users WHERE username=?');
        $s->execute([$username]);
        $id = $s->fetchColumn();
        $this->assertNotFalse($id, 'User ' . $username . ' does not exist.');
        return (int)$id;
    }

    /** Sends a chat message through the real composer (one-time send token #87). */
    private function sendMessage(AppSession $sender, int $recipientId, string $body): void
    {
        $composer = $sender->get('/?page=messages&u=' . $recipientId);
        $this->assertSame(200, $composer->status);
        $this->assertSame(1, preg_match('/name="send_token" value="([^"]+)"/', $composer->body, $m), 'The composer renders the one-time send token (#87).');
        $response = $sender->post('/?page=messages&u=' . $recipientId, [
            'action' => 'send_message',
            'recipient_id' => (string)$recipientId,
            'body' => $body,
            'send_token' => $m[1],
        ]);
        $this->assertSame(302, $response->status, 'The message must send.');
    }

    /** The TODO status id the fresh schema seeds (the same row the scheduler resolves). */
    private function todoStatusId(): int
    {
        return (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='TODO'")->fetchColumn();
    }

    // ── the count definitions (helper-level pin) ──

    public function test_the_hold_counts_follow_the_board_definitions(): void
    {
        $pdo = TestServer::pdo();
        $this->adminSession();
        $bob = $this->createOtherUser('bob');
        $bobId = $this->userId('bob');

        // An empty board holds nobody: every count is zero.
        $this->assertSame(['todo_unclaimed' => 0, 'mine_open' => 0, 'unread' => 0, 'unseen' => 0], tb_signout_holds($pdo, $bobId));

        // An unclaimed TODO task fills exactly the pool hold.
        $unclaimedId = $this->sqlTask('Unclaimed pool task'); // #147: SQL fixture keeps it genuinely unclaimed
        $this->assertSame(1, tb_signout_holds($pdo, $bobId)['todo_unclaimed']);
        $this->assertSame(0, tb_signout_holds($pdo, $bobId)['mine_open']);

        // A task assigned to bob in TODO status moves the hold onto him: the
        // pool count drops back (claimed TODOs are not unclaimed) and the
        // own-work hold rises.
        $claimedId = $this->admin->createTask('Bob claimed task', ['assignees' => [$bobId]]);
        $holds = tb_signout_holds($pdo, $bobId);
        $this->assertSame(1, $holds['todo_unclaimed']);
        $this->assertSame(1, $holds['mine_open']);

        // DONE work (is_done=1) is never an own-work hold.
        $this->admin->createTask('Bob finished task', ['assignees' => [$bobId], 'status_id' => '3']);
        $this->assertSame(1, tb_signout_holds($pdo, $bobId)['mine_open']);

        // An unread message is the reply hold.
        $this->sendMessage($this->admin, $bobId, 'Reply you must not leave behind');
        $this->assertSame(1, tb_signout_holds($pdo, $bobId)['unread']);
        $pdo->prepare('UPDATE messages SET is_read=1 WHERE recipient_id=?')->execute([$bobId]);
        $this->assertSame(0, tb_signout_holds($pdo, $bobId)['unread']);

        // A comment by another user on bob's task lands a notification (the
        // creations above each notified bob too - one history row each, so
        // those rows are cleared first to pin exactly the comment's effect).
        $pdo->prepare('DELETE FROM notifications WHERE user_id=?')->execute([$bobId]);
        $this->admin->post('/?page=task&id=' . $claimedId, ['action' => 'comment', 'task_id' => (string)$claimedId, 'body' => 'Handoff note']);
        $this->assertSame(1, tb_signout_holds($pdo, $bobId)['unseen']);
        $pdo->prepare('UPDATE notifications SET is_seen=1 WHERE user_id=?')->execute([$bobId]);
        $this->assertSame(0, tb_signout_holds($pdo, $bobId)['unseen']);

        // An archived task leaves the pool hold: the archive is not the TODO board.
        $this->admin->post('/?page=tasks', ['action' => 'archive_task', 'id' => (string)$unclaimedId, 'return' => '/?page=tasks']);
        $this->assertSame(0, tb_signout_holds($pdo, $bobId)['todo_unclaimed']);
        $this->assertSame(['todo_unclaimed' => 0, 'mine_open' => 1, 'unread' => 0, 'unseen' => 0], tb_signout_holds($pdo, $bobId));
    }

    // ── the leaving moment over the real sign-out flow ──

    public function test_a_user_with_nothing_left_signs_out_in_one_click(): void
    {
        $this->adminSession();
        $adminId = $this->userId('admin');

        // Fresh board, no tasks, no messages: the first POST destroys the
        // session straight away - no checklist, no extra click.
        $response = $this->admin->post('/?page=logout', []);
        $this->assertSame(302, $response->status, 'A hold-free sign-out must not render the checklist.');
        $this->assertSame('?page=login', (string)$response->header('location'));
        $this->assertSame('1', (string)TestServer::pdo()->query('SELECT logged_out FROM users WHERE id=' . $adminId)->fetchColumn());

        $afterLogout = $this->admin->get('/?');
        $this->assertSame(302, $afterLogout->status);
        $this->assertSame('?page=login', (string)$afterLogout->header('location'));
    }

    public function test_every_hold_renders_on_the_checklist_and_consumes_nothing(): void
    {
        $bob = $this->createOtherUser('bob');
        $bobId = $this->userId('bob');

        // The full set of holds: an unclaimed TODO task, bob's own claimed
        // task, two unread replies and one unseen notification (the admin's
        // comment on bob's task).
        $this->sqlTask('Unclaimed pool task'); // #147: SQL fixture keeps it genuinely unclaimed
        $bobTaskId = $this->admin->createTask('Bob claimed task', ['assignees' => [$bobId]]);
        $this->sendMessage($this->admin, $bobId, 'First reply');
        $this->sendMessage($this->admin, $bobId, 'Second reply');
        $this->admin->post('/?page=task&id=' . $bobTaskId, ['action' => 'comment', 'task_id' => (string)$bobTaskId, 'body' => 'Handoff note']);
        // The stream hold: the creation of bob's task and the comment each
        // landed one notification for him (#58 - one history row per event).
        $this->assertSame('2', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM notifications WHERE user_id=' . $bobId . ' AND is_seen=0')->fetchColumn());

        $first = $bob->post('/?page=logout', []);
        $this->assertSame(200, $first->status, 'A leaving user with holds gets the checklist page, not a redirect.');
        $this->assertTrue($first->contains('tb-signout-checklist'), 'The checklist card renders.');
        $this->assertTrue($first->contains('Unclaimed TODO tasks: 1'), 'The pool hold renders with its count.');
        $this->assertTrue($first->contains('Tasks assigned to you, not done: 1'), 'The own-work hold renders with its count.');
        $this->assertTrue($first->contains('Unread messages: 2'), 'The reply hold renders with its count.');
        $this->assertTrue($first->contains('Unseen notifications: 2'), 'The stream hold renders with its count.');
        $this->assertTrue($first->contains('Sign out anyway'), 'The explicit confirm button renders.');
        $this->assertTrue($first->contains('Back to the board'), 'The stay button renders.');
        // The review links open the exact views the numbers come from - the
        // pool link filters unclaimed TODOs, the own-work link filters bob's
        // open statuses, built like the board's own filter URLs.
        $this->assertTrue($first->contains('href="?page=tasks&amp;status[]=' . $this->todoStatusId() . '&amp;assignee[]=unassigned"'), 'The pool link filters the unclaimed TODO tasks.');
        $this->assertTrue($first->contains('href="?page=tasks&amp;assignee[]=' . $bobId . '&amp;status[]='), 'The own-work link filters bob and the open statuses.');
        $this->assertTrue($first->contains('href="?page=messages"'), 'The reply link opens the messenger.');
        $this->assertTrue($first->contains('href="?page=notifications"'), 'The stream link opens the notifications.');

        // The session survived: bob browses on as the same signed-in user.
        $board = $bob->get('/?');
        $this->assertSame(200, $board->status);
        $this->assertTrue($board->contains('Sign out'), 'Bob is still signed in after reading the checklist.');

        // The checklist consumed nothing: the messages are still unread, the
        // notification unseen and bob is not marked signed out.
        $pdo = TestServer::pdo();
        $this->assertSame('2', (string)$pdo->query('SELECT COUNT(*) FROM messages WHERE recipient_id=' . $bobId . ' AND is_read=0')->fetchColumn(), 'The checklist must not mark messages read.');
        $this->assertSame('2', (string)$pdo->query('SELECT COUNT(*) FROM notifications WHERE user_id=' . $bobId . ' AND is_seen=0')->fetchColumn(), 'The checklist must not mark notifications seen.');
        $this->assertSame('0', (string)$pdo->query('SELECT logged_out FROM users WHERE id=' . $bobId)->fetchColumn(), 'Reading the checklist is not a sign-out.');

        // The GET contract is untouched: a GET sign-out still cannot log out.
        $get = $bob->get('/?page=logout');
        $this->assertSame(302, $get->status);
        $this->assertSame('?', (string)$get->header('location'));
        $this->assertSame(200, $bob->get('/?')->status, 'Bob is still signed in.');
    }

    public function test_sign_out_anyway_destroys_the_session_and_marks_the_sign_out(): void
    {
        $bob = $this->createOtherUser('bob');
        $bobId = $this->userId('bob');
        $this->sqlTask('Unclaimed pool task'); // #147: SQL fixture keeps it genuinely unclaimed
        $this->sendMessage($this->admin, $bobId, 'Reply you must not leave behind');

        $checklist = $bob->post('/?page=logout', []);
        $this->assertSame(200, $checklist->status);

        // The explicit confirm is the only path to the destroy: the session
        // dies, the login redirect lands and the #106 flag is set.
        $confirmed = $bob->post('/?page=logout', ['confirm' => '1']);
        $this->assertSame(302, $confirmed->status);
        $this->assertSame('?page=login', (string)$confirmed->header('location'));
        $this->assertSame('1', (string)TestServer::pdo()->query('SELECT logged_out FROM users WHERE id=' . $bobId)->fetchColumn());
        $this->assertSame(302, $bob->get('/?')->status);
        $this->assertSame('?page=login', (string)$bob->get('/?')->header('location'));
    }

    public function test_own_open_work_alone_holds_the_sign_out(): void
    {
        $bob = $this->createOtherUser('bob');
        $bobId = $this->userId('bob');
        // Only bob's own claimed TODO task: no pool, no replies, no stream.
        $this->admin->createTask('Bob claimed task', ['assignees' => [$bobId]]);
        // The creation itself notified bob (#58); reading the stream marks it
        // seen, so the own-work hold is the only one left.
        $this->assertSame(200, $bob->get('/?page=notifications')->status);

        $checklist = $bob->post('/?page=logout', []);
        $this->assertSame(200, $checklist->status);
        $this->assertTrue($checklist->contains('tb-signout-checklist'));
        $this->assertTrue($checklist->contains('Tasks assigned to you, not done: 1'));
        $this->assertStringNotContainsString('Unclaimed TODO tasks:', $checklist->body, 'A claimed TODO is not an unclaimed hold.');
        $this->assertStringNotContainsString('Unread messages:', $checklist->body);
        $this->assertStringNotContainsString('Unseen notifications:', $checklist->body);

        $confirmed = $bob->post('/?page=logout', ['confirm' => '1']);
        $this->assertSame(302, $confirmed->status);
        $this->assertSame('?page=login', (string)$confirmed->header('location'));
    }

    public function test_a_muted_notification_stream_never_holds_the_sign_out(): void
    {
        $bob = $this->createOtherUser('bob');
        $bobId = $this->userId('bob');
        // Finished work: the only hold left is the unseen notification the
        // creation landed in bob's stream (#58) - mine_open stays 0.
        $this->admin->createTask('Bob finished task', ['assignees' => [$bobId], 'status_id' => '3']);

        // With the flag on (the default) the unseen notification holds.
        $held = $bob->post('/?page=logout', []);
        $this->assertSame(200, $held->status);
        $this->assertTrue($held->contains('Unseen notifications: 1'));

        // #100: the same muted stream the navbar honours never holds the
        // sign-out either - bob silences the flag and the unseen count stops
        // being a hold, so the sign-out completes in one click again.
        $this->assertSame(302, $bob->post('/?page=notifications', ['action' => 'toggle_notification_flag'])->status);
        $response = $bob->post('/?page=logout', []);
        $this->assertSame(302, $response->status, 'A muted stream must not hold the sign-out.');
        $this->assertSame('?page=login', (string)$response->header('location'));
        $this->assertSame('1', (string)TestServer::pdo()->query('SELECT logged_out FROM users WHERE id=' . $bobId)->fetchColumn());
    }

    public function test_done_work_does_not_hold_the_sign_out(): void
    {
        $bob = $this->createOtherUser('bob');
        $bobId = $this->userId('bob');
        // Finished work (DONE, is_done=1) assigned to bob: nothing is left
        // behind. The creation's notification is read through the real
        // stream page (#79 page-open clear), so no hold remains at all.
        $this->admin->createTask('Bob finished task', ['assignees' => [$bobId], 'status_id' => '3']);
        $this->assertSame(200, $bob->get('/?page=notifications')->status);

        $response = $bob->post('/?page=logout', []);
        $this->assertSame(302, $response->status, 'Done work must not hold the sign-out.');
        $this->assertSame('?page=login', (string)$response->header('location'));
    }
}
