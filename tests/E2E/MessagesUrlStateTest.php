<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #72: the messages URL state. u=<id> is the single param model the
 * messenger honors; the retired with=<name> shape is dropped from the
 * vocabulary entirely - never read, never emitted - and a link that still
 * carries it is redirected to the canonical address instead of rendering a
 * conversation the URL does not describe. An explicit u that names no
 * openable conversation (an unknown id, the viewer's own id) never silently
 * opens a DIFFERENT thread: the request falls through to the plain people
 * list with a visible "no conversation selected" note (the no-silent-failure
 * rule #42 round 2 applied to the messenger). A people-list click keeps the
 * URL in sync with the rendered conversation, so a reload or a share of the
 * address reproduces exactly that thread.
 */
final class MessagesUrlStateTest extends E2eTestCase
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
        $this->assertSame(302, $response->status, 'The message send must succeed.');
    }

    public function test_a_with_param_is_redirected_to_the_canonical_address_and_never_read(): void
    {
        $gyula = $this->createOtherUser('gyula');
        $gyulaId = $this->userId('gyula');
        $this->sendMessage($gyula, $this->userId('admin'), 'Hello from Gyula');

        // The retired with=<name> shape is dropped: the GET never renders with
        // it - the response IS the redirect - and the Location carries only
        // the canonical params (no with=, nothing else riding the link).
        $response = $this->admin->get('/?page=messages&with=Agent%20Gyula');
        $this->assertSame(302, $response->status, 'A with= carrying link is redirected, never rendered.');
        $location = (string)$response->header('Location');
        $this->assertSame('?page=messages', $location, 'Nothing else to canonicalize: the Location is the bare page.');
        $this->assertStringNotContainsString('with=', $location, 'The retired param never survives into the address.');

        // Mixed state: with= riding an otherwise valid u= pick - the u wins
        // visibly and the address says so (no self-contradictory URL left).
        $mixed = $this->admin->get('/?page=messages&with=Agent%20Gyula&u=' . $gyulaId);
        $this->assertSame(302, $mixed->status);
        $this->assertSame('?page=messages&u=' . $gyulaId, (string)$mixed->header('Location'), 'The canonical rewrite keeps u= and drops with= in one step.');

        // The rewritten address is shareable: loading it reproduces exactly
        // the conversation the URL describes.
        $rendered = $this->admin->get('/' . (string)$mixed->header('Location'));
        $this->assertSame(200, $rendered->status);
        $this->assertTrue($rendered->contains('Conversation with Gyula'), 'The rewritten URL renders the conversation it describes.');
        $this->assertTrue($rendered->contains('Hello from Gyula'), 'The thread body rides the canonical URL.');

        // The redirect target itself never says with= either, so a client that
        // follows it cannot inherit the retired shape anywhere.
        $followed = $this->admin->get('/?page=messages&with=Agent%20Gyula&u=0');
        $this->assertSame('?page=messages&u=0', (string)$followed->header('Location'), 'The u=0 orphan thread is honored while with= is dropped.');
        $orphan = $this->admin->get('/?page=messages&u=0');
        $this->assertTrue($orphan->contains('Deleted user'), 'Following the rewritten link opens the u=0 orphan thread, not the with= name.');
        $this->assertFalse($orphan->contains('Hello from Gyula'), 'The with= name never leaked into the rendered conversation.');
    }

    public function test_an_unresolvable_u_falls_through_to_the_plain_people_list(): void
    {
        $gyula = $this->createOtherUser('gyula');
        $gyulaId = $this->userId('gyula');
        $adminId = $this->userId('admin');
        $this->sendMessage($gyula, $adminId, 'Hello from Gyula');

        // An unknown id: the auto-select WOULD have opened Gyula (the newest
        // conversation) - the pin is that it does not. The request renders the
        // plain people list: no thread class, no conversation head, no
        // auto-select consumption flag, and the visible fall-through note.
        $unknown = $this->admin->get('/?page=messages&u=99999');
        $this->assertSame(200, $unknown->status, 'The page itself still renders - the failure is visible, not a crash.');
        $this->assertTrue($unknown->contains('No conversation selected'), 'The unresolved pick says so instead of opening another thread.');
        $this->assertFalse($unknown->contains('Hello from Gyula'), 'The auto-select thread never rode in through the dead link.');
        $this->assertDoesNotMatchRegularExpression('/class="row g-4 tb-chat has-peer"/', $unknown->body, 'No conversation is open, so the mobile single-pane peer state stays off.');
        $this->assertTrue($unknown->contains('data-tb-chat-autoselect="0"'), 'The auto-select mark stays off: nothing was opened, nothing is consumed.');
        $this->assertTrue($unknown->contains('href="?page=messages&u=' . $gyulaId . '"'), 'The people list still renders normally.');

        // The viewer's own id gets the same treatment - a crafted self pick
        // must not silently open somebody else's conversation either.
        $self = $this->admin->get('/?page=messages&u=' . $adminId);
        $this->assertSame(200, $self->status);
        $this->assertTrue($self->contains('No conversation selected'), 'A self pick falls through visibly.');
        $this->assertFalse($self->contains('Hello from Gyula'), 'A crafted self pick never opens the newest other thread.');
        $this->assertTrue($self->contains('data-tb-chat-autoselect="0"'), 'The self pick consumes nothing.');

        // The regression guard: without an explicit u the auto-select still
        // picks the newest conversation exactly as designed.
        $landing = $this->admin->get('/?page=messages');
        $this->assertTrue($landing->contains('Hello from Gyula'), 'The bare landing still auto-selects the newest conversation.');
        $this->assertTrue($landing->contains('data-tb-chat-autoselect="1"'), 'The auto-select consumption flag stays on for the auto-picked preview.');
    }

    public function test_a_people_click_syncs_the_url_and_a_reload_reproduces_the_conversation(): void
    {
        $gyula = $this->createOtherUser('gyula');
        $gyulaId = $this->userId('gyula');
        $this->sendMessage($gyula, $this->userId('admin'), 'Hello from Gyula');

        // The people row is a plain anchor whose href IS the address bar after
        // the click - u=<id> lands in the URL with no page script involved.
        $landing = $this->admin->get('/?page=messages');
        $this->assertSame(200, $landing->status);
        $this->assertSame(1, preg_match('/href="[^"]*page=messages&u=' . $gyulaId . '"/', $landing->body), 'The people row carries the picked u in its address.');

        // The clicked address renders exactly the conversation it names, and a
        // reload (the same URL again) reproduces it byte for byte in shape.
        $clicked = $this->admin->get('/?page=messages&u=' . $gyulaId);
        $this->assertSame(200, $clicked->status);
        $this->assertTrue($clicked->contains('Conversation with Gyula'), 'The picked u opens that conversation.');
        $this->assertTrue($clicked->contains('Hello from Gyula'), 'The thread renders.');
        $this->assertTrue($clicked->contains('data-tb-chat-explicit="1"'), 'An explicit pick consumes its own new bubbles - the URL and the read state agree.');
        $reloaded = $this->admin->get('/?page=messages&u=' . $gyulaId);
        $this->assertTrue($reloaded->contains('Conversation with Gyula'), 'The reload of the shared address reproduces the conversation.');
        $this->assertTrue($reloaded->contains('data-tb-chat-explicit="1"'), 'The explicit pick state survives the reload.');
    }

    /** #87: the composer state follows the rendered conversation on EVERY
     * full-page load path. The defect class the deployed tree showed: a deep
     * link rendered one conversation while the composer's hidden
     * recipient_id kept the PREVIOUS conversation's peer - the visible send
     * landed in a thread the user was not looking at. The pin walks the
     * chain end to end: deep-link render -> the composer's rendered hidden
     * recipient_id -> a send through that exact rendered state -> the wire
     * row lands in the thread the pane rendered. Covers the two load paths
     * that render a composer: the explicit ?u= deep link (twice, to
     * DIFFERENT conversations - the stale-state shape needs a previous
     * conversation to regress against) and the auto-select (no u=), whose
     * composer must bind to the peer the page auto-selected. The with=
     * shape never renders a composer at all (the #72 redirect - pinned in
     * the first test of this file and in MessagesComposerBindingTest). */
    public function test_the_composer_state_matches_the_rendered_conversation_on_every_load(): void
    {
        $alice = $this->createOtherUser('alice87');
        $bob = $this->createOtherUser('bob87');
        $aliceId = $this->userId('alice87');
        $bobId = $this->userId('bob87');
        $adminId = $this->userId('admin');

        // Seed both threads so a stale binding would have a real previous
        // conversation to misdirect into.
        $this->sendMessage($alice, $adminId, 'Seed from Alice');
        $this->sendMessage($bob, $adminId, 'Seed from Bob');

        $composerPeer = function (string $body): int {
            $this->assertSame(1, preg_match('/name="recipient_id" value="(\d+)"/', $body, $m), 'The composer renders its hidden recipient_id.');
            return (int)$m[1];
        };

        // Path 1: the explicit ?u= deep link - the composer binds to the
        // rendered conversation's peer.
        $first = $this->admin->get('/?page=messages&u=' . $aliceId);
        $this->assertSame(200, $first->status);
        $this->assertTrue($first->contains('Conversation with Alice87'), 'The pane renders Alice\'s conversation.');
        $this->assertSame($aliceId, $composerPeer($first->body), 'The composer recipient is the rendered conversation\'s peer.');

        // A second full-page deep link to a DIFFERENT conversation - the
        // stale-state regression shape: the composer must follow the pane,
        // never keep the previous conversation's recipient.
        $second = $this->admin->get('/?page=messages&u=' . $bobId);
        $this->assertSame(200, $second->status);
        $this->assertTrue($second->contains('Conversation with Bob87'), 'The pane renders Bob\'s conversation.');
        $this->assertSame($bobId, $composerPeer($second->body), 'The composer follows the new conversation - never the previous one.');

        // The wire leg: a send through the exact rendered state (the send
        // token + the recipient id the composer rendered) lands in the
        // thread the pane rendered - and in nothing else.
        $this->assertSame(1, preg_match('/name="send_token" value="([^"]+)"/', $second->body, $m), 'The composer renders the one-time send token.');
        $sent = $this->admin->post('/?page=messages&u=' . $bobId, [
            'action' => 'send_message',
            'recipient_id' => (string)$bobId,
            'body' => 'Landed in Bob\'s thread (#87 wire leg)',
            'send_token' => $m[1],
        ]);
        $this->assertSame(302, $sent->status, 'The send succeeds.');
        $row = TestServer::pdo()->query('SELECT sender_id, recipient_id, body FROM messages WHERE body="Landed in Bob\'s thread (#87 wire leg)"')->fetch();
        $this->assertNotFalse($row, 'The sent message is stored.');
        $this->assertSame($adminId, (int)$row['sender_id']);
        $this->assertSame($bobId, (int)$row['recipient_id'], 'The wire recipient equals the rendered conversation - the #87 misdirect is dead.');
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM messages WHERE recipient_id=' . $aliceId . ' AND body LIKE \'%#87 wire leg%\'')->fetchColumn(), 'Nothing lands in the previous conversation.');

        // Path 2: the auto-select (no u=) - the composer binds to the peer
        // the page auto-selected, and the pane header names that same
        // conversation, so the pane and the composer can never disagree.
        $auto = $this->admin->get('/?page=messages');
        $this->assertSame(200, $auto->status);
        $autoPeer = $composerPeer($auto->body);
        $this->assertTrue(in_array($autoPeer, [$aliceId, $bobId], true), 'The auto-select renders a real conversation.');
        $name = (string)TestServer::pdo()->query('SELECT display_name FROM users WHERE id=' . $autoPeer)->fetchColumn();
        $this->assertTrue($auto->contains('Conversation with ' . $name), 'The pane renders the conversation the composer binds to.');
        $this->assertTrue($auto->contains('name="recipient_id" value="' . $autoPeer . '"'), 'The composer binds to the auto-selected peer.');
    }

    /** #87 (the belt): a send whose posted recipient contradicts the
     * conversation the address names is refused before anything is written
     * and before the one-time token is consumed. The composer posts to the
     * address it was rendered on; on this lineage that address always names
     * the rendered conversation (?u=<id>), so a mismatched POST is the wire
     * shape of the stale-composer defect even if a render-side regression
     * ever reintroduces it. The refusal sends the visitor back to the
     * conversation the address names with a visible note, delivers nothing,
     * and leaves the token usable - the corrected submit goes through with
     * the same token. */
    public function test_a_send_whose_recipient_contradicts_the_rendered_conversation_is_refused(): void
    {
        $alice = $this->createOtherUser('alice87b');
        $bob = $this->createOtherUser('bob87b');
        $aliceId = $this->userId('alice87b');
        $bobId = $this->userId('bob87b');
        $adminId = $this->userId('admin');
        $this->sendMessage($alice, $adminId, 'Seed from Alice');

        // The composer on Alice's load renders Alice as the recipient.
        $composer = $this->admin->get('/?page=messages&u=' . $aliceId);
        $this->assertSame(200, $composer->status);
        $this->assertTrue($composer->contains('name="recipient_id" value="' . $aliceId . '"'), 'The composer binds to the rendered conversation.');
        $this->assertSame(1, preg_match('/name="send_token" value="([^"]+)"/', $composer->body, $m), 'The composer renders the one-time send token.');
        $token = $m[1];

        // The stale shape on the wire: the address says Alice, the posted
        // recipient says Bob - exactly what a composer that kept a previous
        // conversation's state would submit.
        $refused = $this->admin->post('/?page=messages&u=' . $aliceId, [
            'action' => 'send_message',
            'recipient_id' => (string)$bobId,
            'body' => 'Must never land anywhere (#87 belt)',
            'send_token' => $token,
        ]);
        $this->assertSame(302, $refused->status, 'The mismatched send is answered with a redirect, not a delivery.');
        $this->assertSame('?page=messages&u=' . $aliceId, (string)$refused->header('Location'), 'The visitor is sent back to the conversation the address names.');

        // Nothing was written - not to Bob, not to anybody.
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM messages WHERE body="Must never land anywhere (#87 belt)"')->fetchColumn(), 'The refused send delivers nothing.');

        // The refusal consumed no one-time token: the follow-up load renders
        // the SAME token, the visible note explains the stop, and the
        // corrected submit with that token delivers.
        $after = $this->admin->get('/?page=messages&u=' . $aliceId);
        $this->assertTrue($after->contains('This send was stopped'), 'The refusal renders its visible note on the conversation it sent the visitor back to.');
        $this->assertTrue($after->contains('name="send_token" value="' . $token . '"'), 'The refused send consumed no token - it stays usable.');
        $corrected = $this->admin->post('/?page=messages&u=' . $aliceId, [
            'action' => 'send_message',
            'recipient_id' => (string)$aliceId,
            'body' => 'Delivered after the corrected submit (#87 belt)',
            'send_token' => $token,
        ]);
        $this->assertSame(302, $corrected->status, 'The corrected send succeeds with the same token.');
        $row = TestServer::pdo()->query('SELECT recipient_id FROM messages WHERE body="Delivered after the corrected submit (#87 belt)"')->fetch();
        $this->assertNotFalse($row, 'The corrected message is stored.');
        $this->assertSame($aliceId, (int)$row['recipient_id'], 'The corrected send lands in the conversation the address names.');
    }
}
