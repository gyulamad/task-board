<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\HttpResponse;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #166 - task and people references linkify inside the messenger:
 * a bubble body renders an existing #task token as the task link and an
 * existing @user token as the conversation link (?page=messages&u=ID - the
 * grammar, the matching and the escaping are the shared mention renderer's,
 * the same path the comments use), unknown tokens stay plain text and raw
 * markup stays escaped. The renderer is ONE code path for every surface the
 * messenger serves: the thread page, the live poll feed and the older-pages
 * feed all speak through tb_message_bubble, and the seen-status, delete and
 * attachment markup rides along unchanged.
 */
final class MessagesMentionLinksTest extends E2eTestCase
{
    private function createRegularUser(AppSession $admin, string $username, string $display): AppSession
    {
        $admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => $username,
            'display_name' => $display,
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

    public function test_a_bubble_renders_task_and_people_references_and_keeps_unknowns_plain(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Mention target task');
        $mia = $this->createRegularUser($admin, 'mia', 'Mia Stone');
        $miaId = $this->userId('mia');

        $body = 'See #' . $taskId . ' and ping @Mia Stone, unknown: #99999, @Nobody Here and <script>alert(1)</script>';
        $this->assertSame(302, $this->sendMessageFrom($admin, $miaId, $body)->status, 'the composer send accepts the tokens');

        // The thread page (admin viewer): the existing tokens render as
        // their links, the unknowns and the raw markup stay escaped text.
        $thread = $admin->get('/?page=messages&u=' . $miaId);
        $this->assertSame(200, $thread->status);
        $this->assertTrue(
            $thread->contains('<a class="fw-semibold text-decoration-none" href="?page=task&id=' . $taskId . '" title="Mention target task">#' . $taskId . '</a>'),
            'the task reference renders as the task link inside the bubble'
        );
        $this->assertTrue(
            $thread->contains('<a class="text-decoration-none" href="?page=messages&u=' . $miaId . '">@Mia Stone</a>'),
            'the people reference renders as the conversation link'
        );
        $this->assertFalse($thread->contains('href="?page=task&id=99999"'), 'an unknown #token never renders as a link');
        $this->assertFalse($thread->contains('>@Nobody Here</a>'), 'an unknown @name never renders as a link');
        $this->assertTrue($thread->contains('#99999'), 'the unknown #token stays visible plain text');
        $this->assertTrue($thread->contains('@Nobody Here'), 'the unknown @name stays visible plain text');
        $this->assertFalse($thread->contains('<script>alert(1)</script>'), 'raw script never survives the bubble render');
        $this->assertTrue($thread->contains('&lt;script&gt;'), 'the markup attempt stays h()-escaped');

        // The non-admin viewer sees the exact same links - the conversation
        // link is the one surface both roles can follow (the user page is
        // admin-only, the messenger is not).
        $miaThread = $mia->get('/?page=messages&u=' . $this->userId('admin'));
        $this->assertSame(200, $miaThread->status);
        $this->assertTrue(
            $miaThread->contains('<a class="text-decoration-none" href="?page=messages&u=' . $miaId . '">@Mia Stone</a>'),
            'the non-admin viewer reads the same conversation link'
        );
        $this->assertTrue(
            $miaThread->contains('<a class="fw-semibold text-decoration-none" href="?page=task&id=' . $taskId . '" title="Mention target task">#' . $taskId . '</a>'),
            'the non-admin viewer reads the same task link'
        );

        // The messenger's own markup rides along unchanged (#94/#114/#122):
        // bubbles stay keyed and the sender's mine-status line stays.
        $this->assertTrue($thread->contains('<span data-tb-msg-status>'), 'the seen-status hook is unchanged on the sender\'s bubbles');
    }

    public function test_the_live_feed_and_the_older_pages_feed_use_the_same_renderer(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Feed renderer task');
        $mia = $this->createRegularUser($admin, 'miaf', 'Mia Feed');
        $miaId = $this->userId('miaf');

        $this->assertSame(302, $this->sendMessageFrom($admin, $miaId, 'First page #' . $taskId . ' with @Mia Feed around')->status);
        $this->assertSame(302, $this->sendMessageFrom($admin, $miaId, 'Second page #99999 stays plain with @Nobody Here around')->status);

        // The live poll feed: the appended bubbles carry the exact same
        // link markup (AC: live-feed appended bubbles use the same renderer).
        $liveBody = (string)$admin->get('/?page=messages_live&u=' . $miaId . '&after=0')->body;
        $live = json_decode($liveBody, true);
        $this->assertIsArray($live, 'the live feed answers JSON');
        $this->assertStringContainsString('href="?page=task&id=' . $taskId . '" title="Feed renderer task"', (string)($live['html'] ?? ''), 'the live feed renders the task link through the same bubble renderer');
        $this->assertStringContainsString('href="?page=messages&u=' . $miaId . '">@Mia Feed</a>', (string)($live['html'] ?? ''), 'the live feed renders the conversation link');
        $this->assertStringNotContainsString('href="?page=task&id=99999"', (string)($live['html'] ?? ''), 'the unknown token stays plain in the live feed too');

        // The older-pages feed (infinity scroll): same one renderer.
        $olderBody = (string)$admin->get('/?page=messages_more&u=' . $miaId . '&before=' . (int)($live['lastId'] ?? 0))->body;
        $older = json_decode($olderBody, true);
        $this->assertIsArray($older, 'the older-pages feed answers JSON');
        $this->assertStringContainsString('href="?page=task&id=' . $taskId . '" title="Feed renderer task"', (string)($older['html'] ?? ''), 'the older page renders the task link through the same bubble renderer');
        $this->assertStringContainsString('href="?page=messages&u=' . $miaId . '">@Mia Feed</a>', (string)($older['html'] ?? ''), 'the older page renders the conversation link');
        $this->assertStringNotContainsString('href="?page=task&id=99999"', (string)($older['html'] ?? ''), 'the unknown token stays plain on the older page too');
    }
}
