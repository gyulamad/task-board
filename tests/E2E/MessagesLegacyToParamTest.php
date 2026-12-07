<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #43: the retired to= messenger deep link fails visibly.
 *
 * Nothing on develop emits or reads to= - it survives only in agent-authored
 * text (the report's own links) - and names are not unique (Admin 00:17), so
 * a to= link never resolves to a thread. What it must never do is silently
 * open ANOTHER thread: on the pristine tree a to=-only URL falls through to
 * the landing auto-select and the visitor reads - and can post to - a
 * conversation the link never named (the cross-post the report opens with).
 * With to= in the query the auto-select is suppressed, an explicit note
 * renders, the thread column stays empty, and the canonical ?u=<id> link
 * keeps working unchanged.
 */
final class MessagesLegacyToParamTest extends E2eTestCase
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
    private function sendMessageFrom(AppSession $sender, int $recipientId, string $body): void
    {
        $composer = $sender->get('/?page=messages&u=' . $recipientId);
        $this->assertSame(1, preg_match('/name="send_token" value="([^"]+)"/', $composer->body, $m), 'The composer renders the one-time send token (#87).');
        $this->assertSame(302, $sender->post('/?page=messages&u=' . $recipientId, [
            'action' => 'send_message',
            'recipient_id' => (string)$recipientId,
            'body' => $body,
            'send_token' => $m[1],
        ])->status);
    }

    public function test_a_to_link_never_silently_opens_a_thread(): void
    {
        $admin = $this->adminSession();
        $bob = $this->createRegularUser($admin, 'bobby');
        $bobId = $this->userId('bobby');
        $carol = $this->createRegularUser($admin, 'carol');
        $this->userId('carol');

        // Bob writes to the admin, so the bare landing would auto-select HIS
        // thread - the to= link must not open it behind the visitor's back.
        $this->sendMessageFrom($bob, $this->userId('admin'), 'to= links must not reach my thread');
        $this->sendMessageFrom($carol, $bobId, 'carol to bob - unrelated traffic');

        $page = $admin->get('/?page=messages&to=Bobby');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('data-tb-legacy-to-note'), 'The retired to= link renders the explicit note instead of a thread.');
        $this->assertFalse($page->contains('Conversation with Bobby'), 'The named person is not opened - names are not unique, there is no name-resolve (Admin 00:17).');
        $this->assertFalse($page->contains('to= links must not reach my thread'), 'The auto-selected newest-unread thread never opens behind a to= link - that was the silent cross-post the report opens with.');
        $this->assertTrue($page->contains('data-tb-chat-autoselect="0"'), 'The client-side auto-select is suppressed with the server-side one.');
        $this->assertFalse($page->contains('name="recipient_id"'), 'No composer renders - nothing can be posted to an unnamed thread.');
        $this->assertTrue($page->contains('No conversation selected'), 'The thread column renders the explicit empty state.');
    }

    public function test_an_empty_or_unknown_to_value_fails_the_same_way(): void
    {
        $admin = $this->adminSession();
        $bob = $this->createRegularUser($admin, 'bobby');
        $this->sendMessageFrom($bob, $this->userId('admin'), 'landing bait');

        foreach (['?page=messages&to=', '?page=messages&to=Nobody%20Atall', '?page=messages&to=Admin'] as $link) {
            $page = $admin->get($link);
            $this->assertSame(200, $page->status);
            $this->assertTrue($page->contains('data-tb-legacy-to-note'), 'Every to= shape renders the note: ' . $link);
            $this->assertFalse($page->contains('Conversation with Bobby'), 'No thread opens silently: ' . $link);
            $this->assertFalse($page->contains('landing bait'), 'The auto-selected thread never leaks: ' . $link);
            $this->assertTrue($page->contains('No conversation selected'), 'The empty thread state renders: ' . $link);
        }
    }

    public function test_a_canonical_u_pick_wins_over_a_retired_to_and_still_opens(): void
    {
        $admin = $this->adminSession();
        $bob = $this->createRegularUser($admin, 'bobby');
        $bobId = $this->userId('bobby');
        $this->sendMessageFrom($bob, $this->userId('admin'), 'hello from bob');

        $page = $admin->get('/?page=messages&u=' . $bobId . '&to=Bobby');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('Conversation with Bobby'), 'The canonical u=<id> pick opens exactly that conversation.');
        $this->assertTrue($page->contains('data-tb-legacy-to-note'), 'The retired to= rider is named on the page - the URL and the rendered conversation cannot contradict silently.');
        $this->assertTrue($page->contains('name="recipient_id" value="' . $bobId . '"'), 'The composer is bound to the canonical pick.');
        $this->assertTrue($page->contains('hello from bob'), 'The opened thread is the canonical one.');
    }

    public function test_the_canonical_u_link_and_the_bare_landing_keep_their_contract(): void
    {
        $admin = $this->adminSession();
        $bob = $this->createRegularUser($admin, 'bobby');
        $bobId = $this->userId('bobby');
        $carol = $this->createRegularUser($admin, 'carol');
        $this->sendMessageFrom($bob, $this->userId('admin'), 'welcome');
        $this->sendMessageFrom($carol, $bobId, 'carol to bob');

        // AC2 regression guard: the canonical deep link renders that person's
        // conversation on a fresh load.
        $deep = $admin->get('/?page=messages&u=' . $bobId);
        $this->assertSame(200, $deep->status);
        $this->assertTrue($deep->contains('Conversation with Bobby'), 'The u=<id> deep link renders the named conversation.');
        $this->assertTrue($deep->contains('welcome'), 'The thread content rides the canonical link.');
        $this->assertFalse($deep->contains('data-tb-legacy-to-note'), 'No retired-param note on a canonical link.');

        // The bare landing keeps the #188/#94 contract: it auto-selects the
        // newest unread sender, which is exactly what the to= link must NOT do.
        $landing = $admin->get('/?page=messages');
        $this->assertTrue($landing->contains('data-tb-chat-autoselect="1"'), 'The bare landing still carries the auto-select contract.');
        $this->assertTrue($landing->contains('Conversation with Bobby'), 'The bare landing auto-selects the newest unread sender as before.');

        // Bob's own landing auto-selects his newest unread sender (carol) -
        // the to= suppression must not touch this either.
        $bobsLanding = $bob->get('/?page=messages');
        $this->assertTrue($bobsLanding->contains('Conversation with Carol'), 'Another account lands the same way.');
    }

    public function test_a_to_visit_never_poisons_the_stored_list_view(): void
    {
        $admin = $this->adminSession();
        $bob = $this->createRegularUser($admin, 'bobby');
        $bobId = $this->userId('bobby');
        $this->sendMessageFrom($bob, $this->userId('admin'), 'landing bait');

        $this->assertSame(200, $admin->get('/?page=messages&to=Bobby')->status);

        // The bare visit right after a to= deep link is a fresh landing: the
        // retired param rides the ephemeral rule (navigation, not filter
        // state), so the #188 stored view neither captures nor replays it -
        // on the pristine tree the to= link poisoned the memory and replayed
        // itself onto every later bare visit, re-arming the silent
        // wrong-thread fallthrough on each one.
        $landing = $admin->get('/?page=messages');
        $this->assertFalse($landing->contains('to=Bobby'), 'The retired to= param never replays from the stored view.');
        $this->assertFalse($landing->contains('data-tb-legacy-to-note'), 'A bare visit after a to= link is a clean landing, not a to= failure page.');
        $this->assertTrue($landing->contains('Conversation with Bobby'), 'The landing auto-select still runs (#188/#94 contract).');
        $this->assertTrue($landing->contains('landing bait'), 'The auto-selected thread is the real one.');
    }
}
