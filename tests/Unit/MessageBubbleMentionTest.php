<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #166 - the messenger bubble body speaks the shared mention grammar:
 * an existing #task token renders as the task link (the #280 shape), an
 * existing @user token renders as the conversation link (?page=messages&u=ID
 * - the messenger serves every viewer, the user page is admin-only), an
 * unknown token stays the plain h() text it always rendered, and the render
 * stays escape-safe (the h() escape and the prewrap whitespace handling are
 * the same path the comment renderer uses). Without a PDO the bubble keeps
 * the exact pre-#166 markup, so a caller without the handle never changes
 * shape. The HTTP surface (thread page, live feed, older-pages feed, seen
 * status, delete controls) is pinned by the E2E suite.
 */
final class MessageBubbleMentionTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $dbFile = '';

    protected function setUp(): void
    {
        $this->dbFile = sys_get_temp_dir() . '/tb-bubble-mention-' . getmypid() . '-' . random_int(1000, 9999) . '.sqlite';
        $this->pdo = new PDO('sqlite:' . $this->dbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT, display_name TEXT)');
        $this->pdo->exec('CREATE TABLE tasks (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT)');
        $this->pdo->exec("INSERT INTO users (username, display_name) VALUES ('admin', 'Administrator')");
        $this->pdo->exec("INSERT INTO users (username, display_name) VALUES ('mia', 'Mia Stone')");
        $this->pdo->exec("INSERT INTO tasks (title) VALUES ('Fix the thing')");
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
        @unlink($this->dbFile);
    }

    /** Renders one bubble body through the helper exactly as the page does. */
    private function bubbleBody(string $body, ?PDO $pdo): string
    {
        $html = tb_message_bubble(['id' => 1, 'body' => $body, 'created_at' => 0], false, [], false, $pdo);
        $this->assertSame(1, preg_match('/<div class="prewrap">(.*?)<\/div>/s', $html, $m), 'the body rides the prewrap div');
        return $m[1];
    }

    public function test_an_existing_task_token_renders_as_the_task_link(): void
    {
        $out = $this->bubbleBody('See #1 today.', $this->pdo);
        $this->assertSame('See <a class="fw-semibold text-decoration-none" href="?page=task&id=1" title="Fix the thing">#1</a> today.', $out);
    }

    public function test_an_unknown_task_token_stays_plain_text(): void
    {
        $out = $this->bubbleBody('Unknown: #99999 and #0.', $this->pdo);
        $this->assertSame('Unknown: #99999 and #0.', $out);
    }

    public function test_a_user_mention_renders_the_conversation_link(): void
    {
        $out = $this->bubbleBody('Ping @Mia Stone please.', $this->pdo);
        $this->assertSame('Ping <a class="text-decoration-none" href="?page=messages&u=2">@Mia Stone</a> please.', $out);
    }

    public function test_an_unknown_user_mention_stays_plain_text(): void
    {
        $out = $this->bubbleBody('Who is @Nobody Here?', $this->pdo);
        $this->assertSame('Who is @Nobody Here?', $out);
    }

    public function test_the_word_start_boundary_still_applies_in_bubbles(): void
    {
        // The shared boundary: a glued token is prose, a start-of-text one is not.
        $out = $this->bubbleBody('x#1 and #1', $this->pdo);
        $this->assertSame('x#1 and <a class="fw-semibold text-decoration-none" href="?page=task&id=1" title="Fix the thing">#1</a>', $out);
    }

    public function test_the_bubble_speaks_the_same_trailing_guard_as_comments(): void
    {
        // The shared grammar's maximal-run guard: '@Mia Stone.' refuses the
        // full name (the dot sits in the refused class) and falls back to
        // the username shape the same grammar offers - exactly what a
        // comment renders on the same text. One grammar, no fork.
        $out = $this->bubbleBody('Ping @Mia Stone.', $this->pdo);
        $this->assertSame('Ping <a class="text-decoration-none" href="?page=messages&u=2">@Mia</a> Stone.', $out);
    }

    public function test_the_body_stays_escape_safe_with_prewrap_whitespace(): void
    {
        $body = "<script>alert(1)</script>\n<b>bold?</b> #1";
        $out = $this->bubbleBody($body, $this->pdo);
        $this->assertStringNotContainsString('<script>', $out, 'raw script never survives the render');
        $this->assertStringNotContainsString('<b>', $out, 'raw markup never survives the render');
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $out, 'the escape is the h() one');
        $this->assertStringContainsString("\n", $out, 'the newline rides the prewrap handling');
        $this->assertStringContainsString('href="?page=task&id=1"', $out, 'the token beside the prose still renders');
    }

    public function test_without_a_pdo_the_body_keeps_the_plain_h_markup(): void
    {
        $out = $this->bubbleBody('See #1 and @Mia Stone.', null);
        $this->assertSame('See #1 and @Mia Stone.', $out, 'the pre-#166 shape: no anchor without the handle');
    }
}
