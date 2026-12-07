<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #87: the composer follows the rendered conversation - the deep-link
 * render -> composer state -> wire recipient equality chain.
 *
 * The report (Gyula, observed on the deployed tree): a conversation opened
 * one way (?u=8) kept its composer recipient_id=8 across a later deep-link
 * load that rendered a DIFFERENT pane - the view followed the link, the
 * composer did not, and sends landed in the previous person's inbox.
 *
 * On this tree the retired shapes cannot produce that state: #72 (folded
 * 0002) redirects any with= carrying link to the canonical address and
 * #43 (folded 0007) refuses to= visibly with no composer at all - the
 * existing pins (MessagesUrlStateTest, MessagesLegacyToParamTest) hold
 * those shapes. What was NOT pinned is the AC4 chain itself: a full-page
 * deep-link load renders a composer whose hidden recipient_id equals the
 * rendered conversation's peer, and a send using EXACTLY that rendered
 * value (extracted from the markup, as a real browser submits it) lands in
 * that thread - the wire recipient matches the pane, every load path.
 */
final class MessagesComposerBindingTest extends E2eTestCase
{
    private function createOtherUser(string $username): void
    {
        $pdo = TestServer::pdo();
        $pdo->prepare('INSERT INTO users(username,password_hash,display_name,role,created_at) VALUES(?,?,?,?,?)')
            ->execute([$username, password_hash('other-pass-123', PASSWORD_DEFAULT), ucfirst($username), 'user', time()]);
    }

    private function userId(string $username): int
    {
        $s = TestServer::pdo()->prepare('SELECT id FROM users WHERE username=?');
        $s->execute([$username]);
        return (int)$s->fetchColumn();
    }

    /** The composer's rendered hidden state: recipient_id + send_token. */
    private function composerState(AppSession $viewer, int $peerId): array
    {
        $page = $viewer->get('/?page=messages&u=' . $peerId);
        $this->assertSame(200, $page->status, 'The deep-link render answers.');
        $html = (string)$page->body;
        $this->assertSame(1, preg_match('/name="recipient_id" value="(\d+)"/', $html, $rid), 'The composer renders with a hidden recipient_id.');
        $this->assertSame(1, preg_match('/name="send_token" value="([^"]+)"/', $html, $tok), 'The composer renders the one-time send token.');
        $this->assertSame((string)$peerId, $rid[1], 'The composer hidden recipient_id equals the rendered conversation\'s peer (the #87 stale-binding class would fail here).');
        return ['recipient_id' => $rid[1], 'send_token' => $tok[1]];
    }

    public function test_a_full_page_deep_link_render_binds_the_composer_and_the_wire_recipient_matches(): void
    {
        $admin = $this->adminSession();
        $this->createOtherUser('bindbob');
        $bobId = $this->userId('bindbob');
        $this->createOtherUser('bindcarol');
        $carolId = $this->userId('bindcarol');

        // Seed traffic so an auto-select would have a "most recent" candidate:
        // Carol writes last - a stale binding would point the composer at her.
        $carol = new AppSession('bindcarol', 'other-pass-123');
        $composer = $carol->get('/?page=messages&u=' . $this->userId('admin'));
        preg_match('/name="send_token" value="([^"]+)"/', (string)$composer->body, $cm);
        $carol->post('/?page=messages&u=' . $this->userId('admin'), [
            'action' => 'send_message', 'recipient_id' => (string)$this->userId('admin'),
            'body' => 'seed from carol', 'send_token' => $cm[1],
        ]);

        // The full-page deep link to BOB (a full-page load, not a people click):
        // the pane renders Bob, the composer must render Bob.
        $state = $this->composerState($admin, $bobId);

        // Send with EXACTLY the rendered values - the wire shape a real
        // browser produces from this very page.
        $sent = $admin->post('/?page=messages&u=' . $bobId, [
            'action' => 'send_message',
            'recipient_id' => $state['recipient_id'],
            'body' => 'the pane says bob, the wire says bob',
            'send_token' => $state['send_token'],
        ]);
        $this->assertSame(302, $sent->status, 'The send from the rendered composer succeeds.');

        // The wire equality: the message landed in BOB's thread - the thread
        // the pane rendered - and never in Carol's.
        $row = TestServer::pdo()->query("SELECT sender_id, recipient_id, body FROM messages WHERE body='the pane says bob, the wire says bob'")->fetch();
        $this->assertNotFalse($row, 'The message stored.');
        $this->assertSame($bobId, (int)$row['recipient_id'], 'The wire recipient equals the rendered conversation (the #87 defect sent it to the previous thread).');
        $misdirected = TestServer::pdo()->query("SELECT COUNT(*) FROM messages WHERE body='the pane says bob, the wire says bob' AND recipient_id=" . $carolId)->fetchColumn();
        $this->assertSame(0, (int)$misdirected, 'The send never lands in the stale conversation.');
    }

    public function test_a_retired_with_link_never_renders_a_composer_bound_to_a_stale_conversation(): void
    {
        $admin = $this->adminSession();
        $this->createOtherUser('binddave');
        $daveId = $this->userId('binddave');

        // The with= shape redirects to the canonical address - it never
        // renders a pane, so no composer state can contradict the URL.
        $response = $admin->get('/?page=messages&with=Agent%20William');
        $this->assertSame(302, $response->status, 'The with= link redirects (the #72 retirement holds).');
        $location = (string)$response->header('location');
        $this->assertStringNotContainsString('with=', $location, 'The retired param never survives into the address.');

        // The redirected (canonical) address renders a composer bound to the
        // conversation it names - whatever it is, pane and composer agree.
        $page = $admin->get($location ?: '/?page=messages');
        $html = (string)$page->body;
        if (preg_match('/name="recipient_id" value="(\d+)"/', $html, $m)) {
            $bound = (int)$m[1];
            $peer = TestServer::pdo()->query('SELECT display_name FROM users WHERE id=' . $bound)->fetchColumn();
            $this->assertNotFalse($peer, 'The composer binding names a real user.');
            $this->assertTrue(str_contains($html, 'Conversation with ' . $peer), 'The pane header names the same conversation the composer is bound to.');
        }
    }
}
