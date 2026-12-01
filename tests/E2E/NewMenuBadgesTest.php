<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\HttpResponse;

/**
 * Task #283: the New menu carries the same live notification flags the Old
 * menu renders - the messages item counts the unread messages, the
 * notifications item the unseen notifications, server-rendered on every page
 * load and kept live by the ?page=badges poller, which now updates EVERY
 * matching menu item instead of only the first one in the DOM.
 */
final class NewMenuBadgesTest extends E2eTestCase
{
    /** Creates a user through the real admin form and returns the session. */
    private function createUser(string $username): AppSession
    {
        $admin = $this->adminSession();
        $response = $admin->post('/?page=admin', [
            'action' => 'add_user', 'username' => $username,
            'display_name' => ucfirst($username) . ' Menu', 'password' => $username . 'Pass12345', 'role' => 'user',
        ]);
        $this->assertSame(302, $response->status);
        return new AppSession($username, $username . 'Pass12345');
    }

    /** Sends a message through the real composer (one-time send token, #87). */
    private function sendMessage(AppSession $sender, int $recipientId, string $body): HttpResponse
    {
        $composer = $sender->get('/?page=messages&u=' . $recipientId);
        $this->assertSame(1, preg_match('/name="send_token" value="([^"]+)"/', $composer->body, $m), 'The composer renders the one-time send token.');
        return $sender->post('/?page=messages&u=' . $recipientId, [
            'action' => 'send_message', 'recipient_id' => (string)$recipientId, 'body' => $body, 'send_token' => $m[1],
        ]);
    }

    public function test_the_new_menu_renders_the_same_live_badges_as_the_old_one(): void
    {
        $admin = $this->adminSession();
        $dave = $this->createUser('dave');
        $this->sendMessage($dave, 1, 'Menu badge fixture: one');
        $this->sendMessage($dave, 1, 'Menu badge fixture: two');

        // The admin's navbar now renders the unread badge on BOTH menus -
        // the Old menu entry and the New menu entry show the same count.
        $page = $admin->get('/?page=tasks');
        $this->assertSame(200, $page->status);
        $this->assertSame(2, substr_count($page->body, '<span class="badge text-bg-danger" title="New messages">2</span>'), 'Both menus carry the unread badge with the same count.');

        // The poller keeps every matching item live: the apply() lookup
        // selects ALL matching links now (the #237 discipline - the suite
        // has no JS runner, so the pin is the implementation text).
        $this->assertTrue($page->contains("document.querySelectorAll('a.nav-link[href=\"?page='+kind+'\"],a.dropdown-item[href=\"?page='+kind+'\"]')"), 'The poller updates every matching menu item.');
        $this->assertFalse($page->contains("var link=document.querySelector('a.nav-link[href=\"?page='+kind+'\""), 'The first-match-only lookup is gone.');

        // Opening the sender's conversation consumes the alert (#195): the
        // next page render shows NO badge in either menu.
        $admin->get('/?page=messages&u=2');
        $after = $admin->get('/?page=tasks');
        $this->assertSame(0, substr_count($after->body, 'title="New messages"'), 'The consumed alert clears both menus.');
    }
}
