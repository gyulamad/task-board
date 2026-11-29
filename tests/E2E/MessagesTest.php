<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\HttpResponse;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #56: a message board - users leave messages to each other and a red
 * notification shows the number of NEW (unread) messages, both at the top of
 * the page and as a badge next to the navbar's Messages link.
 * Task #195: an alert is consumed by OPENING the sender's conversation (an
 * explicit ?u= pick) and by nothing else - a bare visit to the board, the
 * auto-selected preview thread included, keeps every badge until the
 * operator actually clicks the person.
 * Task #65: the board renders as a messenger - every other user on the left
 * with their unread count, the thread with the selected person as chat
 * bubbles on the right (mine carry the sending time and the Seen/Sent
 * status), the sender form under the thread, and a "Deleted user" entry that
 * keeps the #17 convention readable.
 */
final class MessagesTest extends E2eTestCase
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

    private function userId(string $username): int
    {
        $s = TestServer::pdo()->prepare('SELECT id FROM users WHERE username=?');
        $s->execute([$username]);
        $rows = $s->fetchAll(\PDO::FETCH_COLUMN);
        $s->closeCursor();
        $this->assertNotEmpty($rows, 'User ' . $username . ' does not exist.');
        return (int)$rows[0];
    }

    /** Sends a message the way the composer does (#87): renders the thread
     * form, extracts its one-time send token and posts with it. */
    private function sendMessageFrom(AppSession $sender, int $recipientId, string $body): HttpResponse
    {
        $composer = $sender->get('/?page=messages&u=' . $recipientId);
        $this->assertSame(1, preg_match('/name="send_token" value="([^"]+)"/', $composer->body, $m), 'The composer renders the one-time send token (#87).');
        return $sender->post('/?page=messages&u=' . $recipientId, [
            'action' => 'send_message',
            'recipient_id' => (string)$recipientId,
            'body' => $body,
            'send_token' => $m[1],
        ]);
    }

    public function test_the_messenger_round_trips_a_message_with_seen_status(): void
    {
        $admin = $this->adminSession();
        $bob = $this->createRegularUser($admin, 'bobby');
        $bobId = $this->userId('bobby');

        // The left people list offers every other user with their activity
        // dot; the sender form is bound to the selected person.
        $compose = $admin->get('/?page=messages');
        $this->assertSame(200, $compose->status);
        $this->assertTrue($compose->contains('href="?page=messages&u=' . $bobId . '"'), 'The people list links the other user.');
        $this->assertTrue($compose->contains('Bobby'), 'The people list shows the other users.');
        $this->assertTrue($compose->contains('name="recipient_id" value="' . $bobId . '"'), 'The thread form is bound to the selected person.');

        $this->assertSame(302, $this->sendMessageFrom($admin, $bobId, 'Welcome to the board, Bobby!')->status);

        // The recipient's default thread is the newest unread sender's: the
        // message shows as their bubble with the sending time.
        $inbox = $bob->get('/?page=messages');
        $this->assertTrue($inbox->contains('Conversation with Administrator'));
        $this->assertTrue($inbox->contains('Welcome to the board, Bobby!'));

        // Release composition of #195: the bare visit above is a preview and
        // reads nothing - opening the sender's conversation explicitly is
        // what consumes it, and that is what flips the sender's bubble from
        // Sent to Seen (#65, #118 status hook) in the sender's own thread.
        $opened = $bob->get('/?page=messages&u=' . $this->userId('admin'));
        $this->assertTrue($opened->contains('Welcome to the board, Bobby!'), 'The explicitly opened thread shows the message.');

        $sent = $admin->get('/?page=messages&u=' . $bobId);
        $this->assertTrue($sent->contains('Welcome to the board, Bobby!'));
        $this->assertTrue($sent->contains('data-tb-msg-status>Seen</span>'), 'The sender sees the message was read (the #118 status hook).');
        $this->assertTrue($sent->contains('justify-content-end'), 'Own messages sit on the right like chat bubbles.');
    }

    public function test_a_double_submitted_send_form_cannot_insert_the_message_twice(): void
    {
        $admin = $this->adminSession();
        $erna = $this->createRegularUser($admin, 'erna');
        $ernaId = $this->userId('erna');

        // The composer embeds a one-time send token (#87); the first accepted
        // send consumes it, so an accidental second click on the chat send
        // button cannot insert the same text twice.
        $composer = $admin->get('/?page=messages&u=' . $ernaId);
        $this->assertSame(1, preg_match('/name="send_token" value="([^"]+)"/', $composer->body, $m), 'The composer embeds the one-time send token.');
        $token = $m[1];

        $fields = ['action' => 'send_message', 'recipient_id' => (string)$ernaId, 'body' => 'Once only.', 'send_token' => $token];
        $this->assertSame(302, $admin->post('/?page=messages&u=' . $ernaId, $fields)->status, 'The first submit sends.');

        // The replayed submit (the same form, the already consumed token) is
        // dropped and answered with a redirect back to the thread, not an
        // error page - and it inserts no second row.
        $this->assertSame(302, $admin->post('/?page=messages&u=' . $ernaId, $fields)->status, 'The replay is answered with a redirect, not a duplicate.');
        $s = TestServer::pdo()->prepare('SELECT COUNT(*) FROM messages WHERE recipient_id=?');
        $s->execute([$ernaId]);
        $this->assertSame(1, (int)$s->fetchColumn(), 'The double submit inserted exactly one message.');
        $s->closeCursor();

        // A fresh composer issues a fresh token and the next real message
        // goes through normally.
        $composer = $admin->get('/?page=messages&u=' . $ernaId);
        $this->assertSame(1, preg_match('/name="send_token" value="([^"]+)"/', $composer->body, $m2));
        $this->assertNotSame($token, $m2[1], 'The consumed token was rotated.');
        $this->assertSame(302, $admin->post('/?page=messages&u=' . $ernaId, [
            'action' => 'send_message', 'recipient_id' => (string)$ernaId, 'body' => 'Second message.', 'send_token' => $m2[1],
        ])->status, 'The next real message still sends.');
        $this->assertSame(2, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM messages WHERE recipient_id=' . $ernaId)->fetchColumn(), 'Both real messages are in the thread.');
    }

    public function test_the_red_notification_counts_new_messages_until_seen(): void
    {
        $admin = $this->adminSession();
        $carl = $this->createRegularUser($admin, 'carl');
        $carlId = $this->userId('carl');
        $adminId = $this->userId('admin');

        // Two unread messages: the red badge says 2 on the page and in the navbar.
        $this->sendMessageFrom($admin, $carlId, 'First note.');
        $this->sendMessageFrom($admin, $carlId, 'Second note.');

        $page = $carl->get('/?page=messages');
        $this->assertTrue($page->contains('<span class="badge text-bg-danger fs-6" data-tb-chat-newcount>2 new messages</span>'), 'The red notification shows the new message count.');
        $this->assertTrue($page->contains('badge text-bg-danger" title="New messages">2</span>'), 'The navbar badge shows the same count.');
        $this->assertTrue($page->contains('<span class="badge text-bg-danger">2</span>'), 'The people list counts the unread messages per person.');

        // #195: LOOKING at the board does not consume the alerts - a bare
        // visit (the auto-selected thread is a preview) keeps every badge,
        // on this load and on the next one. This is the exact report: the
        // old bulk mark consumed the alerts on any visit without the
        // operator ever clicking the sender.
        $again = $carl->get('/?page=messages');
        $this->assertTrue($again->contains('<span class="badge text-bg-danger fs-6" data-tb-chat-newcount>2 new messages</span>'), 'A bare visit keeps the page badge.');
        $this->assertTrue($again->contains('badge text-bg-danger" title="New messages">2</span>'), 'A bare visit keeps the navbar badge.');
        $this->assertSame('0', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM messages WHERE recipient_id=' . $carlId . ' AND is_read=1')->fetchColumn(), 'A bare visit reads nothing.');
        $third = $carl->get('/?page=messages');
        $this->assertTrue($third->contains('data-tb-chat-newcount>2 new messages</span>'), 'The badge persists across bare visits.');
        $this->assertTrue($third->contains('data-tb-chat-explicit="0"'), 'A bare visit renders the explicit-open flag as 0 for the poll.');

        // Opening the sender's conversation explicitly is what reads them:
        // the badges reset, the thread stays, the poll flag flips.
        $opened = $carl->get('/?page=messages&u=' . $adminId);
        $this->assertTrue($opened->contains('<span class="badge text-bg-danger fs-6" data-tb-chat-newcount>0 new messages</span>'), 'The explicit open clears the page badge.');
        $this->assertFalse($opened->contains('badge text-bg-danger" title="New messages"'), 'The navbar badge disappears once the conversation was opened.');
        $this->assertTrue($opened->contains('First note.'), 'The messages themselves stay in the thread.');
        $this->assertTrue($opened->contains('data-tb-chat-explicit="1"'), 'An explicit open renders the poll flag as 1.');
        $this->assertSame('2', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM messages WHERE recipient_id=' . $carlId . ' AND is_read=1')->fetchColumn(), 'The opened conversation is read.');
    }

    public function test_an_explicit_open_consumes_only_that_conversation(): void
    {
        $admin = $this->adminSession();
        $hilda = $this->createRegularUser($admin, 'hilda');
        $hildaId = $this->userId('hilda');
        $marco = $this->createRegularUser($admin, 'marco');
        $marcoId = $this->userId('marco');
        $this->sendMessageFrom($admin, $hildaId, 'For Hilda.');
        $this->sendMessageFrom($marco, $hildaId, 'For Hilda from Marco.');

        // Opening Marco's conversation reads exactly that thread; the
        // Administrator's unread message keeps its badge.
        $opened = $hilda->get('/?page=messages&u=' . $marcoId);
        $this->assertTrue($opened->contains('For Hilda from Marco.'), 'The opened thread renders.');
        $this->assertSame('1', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM messages WHERE recipient_id=' . $hildaId . ' AND is_read=1')->fetchColumn(), 'Exactly the opened conversation is read.');
        $this->assertSame('1', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM messages WHERE recipient_id=' . $hildaId . ' AND is_read=0')->fetchColumn(), 'The other conversation stays unread.');
        $this->assertTrue($opened->contains('badge text-bg-danger" title="New messages">1</span>'), 'The navbar badge counts only the still-unread conversation.');
    }

    public function test_the_thread_opens_on_the_conversation_with_recent_activity(): void
    {
        $admin = $this->adminSession();
        $helga = $this->createRegularUser($admin, 'helga');
        $ingrid = $this->createRegularUser($admin, 'ingrid');
        $this->sendMessageFrom($admin, $this->userId('helga'), 'For Helga.');

        // The newest unread sender wins the default thread, even though
        // Helga sorts before Ingrid... and Ingrid before nobody. Helga opens
        // her board: the unread one is from Administrator.
        $helgaBoard = $helga->get('/?page=messages');
        $this->assertTrue($helgaBoard->contains('Conversation with Administrator'), 'The default thread is the newest unread sender.');
        $this->assertTrue($helgaBoard->contains('For Helga.'));

        // A visitor with no messages at all lands on the first person.
        $board = $ingrid->get('/?page=messages');
        $this->assertTrue($board->contains('No messages here yet'), 'An empty thread says so instead of rendering nothing.');
    }

    public function test_marking_read_is_per_recipient(): void
    {
        $admin = $this->adminSession();
        $dora = $this->createRegularUser($admin, 'dora');
        $this->sendMessageFrom($admin, $this->userId('dora'), 'For Dora only.');

        // The sender viewing their own board must not consume the recipient's
        // unread count.
        $admin->get('/?page=messages');
        $remaining = (int)TestServer::pdo()->query('SELECT COUNT(*) FROM messages WHERE recipient_id=' . $this->userId('dora') . ' AND is_read=0')->fetchColumn();
        $this->assertSame(1, $remaining, 'The recipient\'s badge is untouched by other people\'s visits.');
    }

    public function test_sending_requires_a_real_recipient_and_a_body(): void
    {
        $admin = $this->adminSession();
        $frank = $this->createRegularUser($admin, 'frank');
        $frankId = $this->userId('frank');

        $empty = $admin->post('/?page=messages', ['action' => 'send_message', 'recipient_id' => (string)$frankId, 'body' => '   ']);
        $this->assertTrue($empty->contains('The message cannot be empty.'));

        $unknown = $admin->post('/?page=messages', ['action' => 'send_message', 'recipient_id' => '99999', 'body' => 'Hello?']);
        $this->assertTrue($unknown->contains('Pick a recipient.'));

        $self = $admin->post('/?page=messages', ['action' => 'send_message', 'recipient_id' => (string)$this->userId('admin'), 'body' => 'A note to myself.']);
        $this->assertTrue($self->contains('Pick another user to message.'));
        $this->assertSame('0', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM messages')->fetchColumn(), 'Nothing was stored by the rejected sends.');
    }

    public function test_messages_survive_user_deletion_as_deleted_user(): void
    {
        $admin = $this->adminSession();
        $erin = $this->createRegularUser($admin, 'erin');
        $erinId = $this->userId('erin');
        $this->sendMessageFrom($admin, $erinId, 'Erin, please archive the old notes.');
        // Erin never opens the board: viewing it consumes her unread messages
        // (the page-view mark-seen), which would legitimately flip the bubble
        // to Seen before the deletion. The Sent-forever pin below is only
        // meaningful for a message the recipient never consumed.

        $admin->post('/?page=users', ['action' => 'delete_user', 'id' => (string)$erinId]);
        // The messenger keeps the conversation with the #17 convention: a
        // "Deleted user" entry appears and the thread stays readable, with
        // the sender's own bubble stuck on Sent forever.
        $board = $admin->get('/?page=messages');
        $this->assertTrue($board->contains('>Deleted user</span>'), 'The people list carries the Deleted user entry.');
        $thread = $admin->get('/?page=messages&u=0');
        $this->assertTrue($thread->contains('Conversation with Deleted user') || $thread->contains('<h2 class="h5">Deleted user</h2>'), 'The deleted-user thread opens.');
        $this->assertTrue($thread->contains('Erin, please archive the old notes.'));
        $this->assertTrue($thread->contains('data-tb-msg-status>Sent</span>'), 'A deleted recipient can never mark the message seen (the #118 status hook).');
    }
}
