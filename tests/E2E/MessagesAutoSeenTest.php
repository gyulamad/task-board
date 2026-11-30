<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\HttpResponse;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #242: the conversation the messenger's picker chose for the visitor is
 * ON SCREEN - the visitor is reading it - so its unread flags clear themselves
 * a couple of seconds after the page shows the thread, without a click on the
 * person's name. The #195 protection keeps its point everywhere else: an
 * explicitly opened thread (?u=) consumed itself server-side long before this,
 * the auto-selected one is consumed ONLY by the new chat_mark_seen action the
 * page's own JS fires for the thread it rendered (never for anything the page
 * did not show), and a view-as session (#151) still reads without consuming -
 * the action refuses it outright.
 */
final class MessagesAutoSeenTest extends E2eTestCase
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

    private function unreadCount(int $recipientId): int
    {
        return (int)TestServer::pdo()->query('SELECT COUNT(*) FROM messages WHERE recipient_id=' . $recipientId . ' AND is_read=0')->fetchColumn();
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

    public function test_the_auto_selected_thread_flags_itself_and_the_explicit_one_does_not(): void
    {
        $admin = $this->adminSession();
        $bob = $this->createRegularUser($admin, 'automark');
        $adminId = $this->userId('admin');

        $this->sendMessageFrom($admin, $this->userId('automark'), 'The picker will open this thread for you.');

        // A bare visit (no ?u=) auto-selects the newest unread sender's thread:
        // the page still shows the flags (the visitor may be reading), and the
        // chat root carries the autoselect flag the page's JS acts on.
        $preview = $bob->get('/?page=messages');
        $this->assertSame(200, $preview->status);
        $this->assertTrue($preview->contains('data-tb-chat-autoselect="1"'), 'The auto-selected conversation tells the page JS to clear its own flags.');
        $this->assertTrue($preview->contains('The picker will open this thread for you.'), 'The auto-selected thread is on screen.');
        $this->assertSame(1, $this->unreadCount($this->userId('automark')), 'A bare visit itself reads nothing (#195) - the flag clears through the timed mark only.');

        // An explicitly opened thread marked itself server-side (#195): the
        // flag is 0 - the page JS must not mark anything there.
        $explicit = $bob->get('/?page=messages&u=' . $adminId);
        $this->assertTrue($explicit->contains('data-tb-chat-autoselect="0"'), 'An explicitly opened conversation was already consumed server-side (#195).');
        $this->assertSame(0, $this->unreadCount($this->userId('automark')), 'The explicit pick consumed the message the way it always did.');
    }

    public function test_the_mark_action_consumes_exactly_the_thread_it_is_given(): void
    {
        $admin = $this->adminSession();
        $bob = $this->createRegularUser($admin, 'markall');
        $bobId = $this->userId('markall');
        $adminId = $this->userId('admin');
        $erna = $this->createRegularUser($admin, 'markother');
        $ernaId = $this->userId('markother');

        $this->sendMessageFrom($admin, $bobId, 'First, from the admin.');
        $this->sendMessageFrom($erna, $bobId, 'Second, from Erna.');

        // The page's JS posts the action for the ONE thread the page showed.
        // The JSON answer carries the count AFTER the mark, so the navbar badge
        // can be updated in place without a reload.
        $r = $bob->post('/?page=messages', ['action' => 'chat_mark_seen', 'u' => (string)$ernaId]);
        $this->assertSame(200, $r->status);
        $this->assertTrue($r->contains('"ok":true'), 'The mark answers JSON.');
        $this->assertTrue($r->contains('"newCount":1'), 'The count after the mark names the OTHER conversation, not the marked one.');
        $marked = TestServer::pdo()->query('SELECT COUNT(*) FROM messages WHERE recipient_id=' . $bobId . ' AND sender_id=' . $ernaId . ' AND is_read=1')->fetchColumn();
        $this->assertSame('1', (string)$marked, 'Exactly the given sender\'s thread is consumed.');
        $kept = TestServer::pdo()->query('SELECT COUNT(*) FROM messages WHERE recipient_id=' . $bobId . ' AND sender_id=' . $adminId . ' AND is_read=0')->fetchColumn();
        $this->assertSame('1', (string)$kept, 'The other sender\'s conversation stays unread - the mark is per thread, not a wipe.');

        // A hand-crafted submit without a conversation is a validation error,
        // not a wipe: nothing changes.
        $r2 = $bob->post('/?page=messages', ['action' => 'chat_mark_seen', 'u' => '-1']);
        $this->assertSame(200, $r2->status);
        $this->assertTrue($r2->contains('Pick a conversation to mark read.'), 'A missing conversation is refused with the reason.');
        $this->assertSame(1, $this->unreadCount($bobId), 'The refusal consumed nothing.');
    }

    public function test_the_mark_action_covers_the_deleted_user_thread(): void
    {
        $admin = $this->adminSession();
        $bob = $this->createRegularUser($admin, 'orphanmark');
        $bobId = $this->userId('orphanmark');
        $carl = $this->createRegularUser($admin, 'orphanmarksrc');
        $carlId = $this->userId('orphanmarksrc');

        $this->sendMessageFrom($carl, $bobId, 'From someone about to be deleted.');
        $admin->post('/?page=users', ['action' => 'delete_user', 'id' => (string)$carlId]);
        $this->assertSame(1, $this->unreadCount($bobId), 'The message survives the deletion as the orphan thread\'s alert (#17).');

        // u=0 is the "Deleted user" thread (#17): the page's JS can open it
        // auto-selected, so the action marks it the same way.
        $r = $bob->post('/?page=messages', ['action' => 'chat_mark_seen', 'u' => '0']);
        $this->assertSame(200, $r->status);
        $this->assertTrue($r->contains('"ok":true'), 'The orphan thread marks like any other.');
        $this->assertTrue($r->contains('"newCount":0'), 'And the fleet-wide count goes to zero.');
        $this->assertSame(0, $this->unreadCount($bobId), 'The orphan alert is consumed.');
    }

    public function test_a_view_as_session_cannot_consume_the_viewed_users_messages(): void
    {
        $admin = $this->adminSession();
        $bob = $this->createRegularUser($admin, 'viewasmark');
        $bobId = $this->userId('viewasmark');
        $adminId = $this->userId('admin');

        $this->sendMessageFrom($admin, $bobId, 'Sent to Bobby.');

        // The admin reads the board AS Bobby (#151) and hand-crafts the mark
        // the page JS would never fire there: refused, Bobby's flag untouched.
        $admin->post('/?page=messages', ['action' => 'view_as_enter', 'user_id' => (string)$bobId]);
        $r = $admin->post('/?page=messages', ['action' => 'chat_mark_seen', 'u' => (string)$adminId]);
        $this->assertTrue($r->contains('Marking read is disabled while viewing the board as another user.'), 'View-as refuses the mark (#151: reading without consuming).');
        $this->assertSame(1, $this->unreadCount($bobId), 'The viewed user\'s alert is not consumed by the admin\'s session.');
        $admin->post('/?page=messages', ['action' => 'view_as_exit']);
    }
}
