<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #280 (v3): the @-token matches the user's FULL NAME (display_name)
 * beside the username - the reporter's grammar ("@ needs to match to use
 * the full name", the @Agent Gyula case) with the ambiguous prefix left to
 * the popup's filtered dropdown ("@Agent" lists the matching users, the
 * click completes the name input, save fires the notification). One
 * grammar, three consumers: the save-side scan, the plain-text renderer
 * and the markdown-rich renderer all speak the same
 * tb_mention_user_grammar alternation, longest name first, behind the
 * shared word-start boundary, with the strict maximal-run trailing guard
 * (a glued word char refuses - '@Full Name User2' is prose).
 */
final class MentionFullNameTest extends E2eTestCase
{
    /** Creates a user whose display name holds the shape under test. */
    private function createNamedUser(AppSession $admin, string $username, string $display): AppSession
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

    public function test_a_full_name_mention_notifies_and_renders_as_the_user_link(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Full name mention task');
        $this->createNamedUser($admin, 'fullname', 'Full Name User');

        $response = $admin->post('/?page=task&id=' . $id, [
            'action' => 'comment', 'task_id' => (string)$id,
            'body' => 'Welcome aboard @Full Name User, see the board.',
        ]);
        $this->assertSame(302, $response->status, 'the comment saves');

        $row = TestServer::pdo()->query("SELECT user_id,event,history_id FROM notifications WHERE task_id=$id AND event LIKE 'Mentioned by%'")->fetchAll();
        $this->assertCount(1, $row, 'the full-name mention fired exactly one mention notification');
        $this->assertSame((string)$this->userId('fullname'), (string)$row[0]['user_id'], 'the notification went to the user the full name resolves to');
        $this->assertSame('Mentioned by Administrator', $row[0]['event'], 'the event still names the ACTOR, never the mentioned user');

        // The stored token renders as the user link, as typed.
        $page = $admin->taskPage($id);
        $this->assertTrue(
            $page->contains('<a class="text-decoration-none" href="?page=user&id=' . $this->userId('fullname') . '">@Full Name User</a>'),
            'the full-name token renders as the mentioned user\'s link'
        );

        // The mentioned user's stream holds the row with the task link.
        $named = new AppSession('fullname', 'fullnamePass12345');
        $stream = $named->get('/?page=notifications');
        $this->assertTrue($stream->contains('Mentioned by Administrator'), 'the mention lands in the mentioned user\'s stream');
        $this->assertTrue($stream->contains('#' . $id . ' · Full name mention task'), 'the stream row links the task it came from');
    }

    public function test_the_username_still_resolves_beside_the_full_name_and_pings_once(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Two shapes one user');
        $this->createNamedUser($admin, 'fullname', 'Full Name User');

        // Both shapes of the SAME user in one save: one notification, not
        // two (the v3 resolution dedupes by user id, not by token text).
        $response = $admin->post('/?page=task&id=' . $id, [
            'action' => 'comment', 'task_id' => (string)$id,
            'body' => 'Ping @fullname and @Full Name User in one comment.',
        ]);
        $this->assertSame(302, $response->status);

        $rows = TestServer::pdo()->query("SELECT user_id FROM notifications WHERE task_id=$id AND event LIKE 'Mentioned by%'")->fetchAll();
        $this->assertCount(1, $rows, 'a user named by both shapes in one save pings exactly once');
        $this->assertSame((string)$this->userId('fullname'), (string)$rows[0]['user_id']);
    }

    public function test_an_ambiguous_prefix_or_glued_tail_stays_prose(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Ambiguity strictness task');
        $this->createNamedUser($admin, 'fullname', 'Full Name User');

        // The reporter's own ambiguity case: the partial '@Full' matches
        // five-shaped users on the real board - the dropdown completes it,
        // the grammar never resolves a prefix on its own.
        $response = $admin->post('/?page=task&id=' . $id, [
            'action' => 'comment', 'task_id' => (string)$id,
            'body' => 'Prose shapes: @Full alone, @Full Name User2 glued digit, @Full Name Userx glued letter, x@Full Name User mid-word.',
        ]);
        $this->assertSame(302, $response->status);

        $rows = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM notifications WHERE task_id=$id AND event LIKE 'Mentioned by%'")->fetchColumn();
        $this->assertSame(0, $rows, 'a prefix, a glued tail or a mid-word full name is prose - no mention fires');

        $page = $admin->taskPage($id);
        $this->assertTrue(str_contains($page->body, '@Full alone'), 'the ambiguous prefix survives as plain text');
        $this->assertFalse(str_contains($page->body, '>@Full Name User</a>'), 'none of the prose shapes renders as a user link');
    }

    public function test_a_shared_display_name_falls_back_to_the_username_pick_and_resolves(): void
    {
        $admin = $this->adminSession();
        $this->createNamedUser($admin, 'twin1', 'Twin Name');
        $this->createNamedUser($admin, 'twin2', 'Twin Name');

        // The feed: a display name shared by two users can never be the
        // pick value - both rows complete by their username instead, so a
        // picked token always resolves to exactly one user.
        $feed = json_decode($admin->get('/?page=mention_search&scope=users&q=Twin')->body, true);
        $this->assertSame(['twin1', 'twin2'], array_column($feed['results'] ?? [], 'value'), 'a shared display name completes by the username, never ambiguously');

        // The save-side: the shared name token resolves deterministically
        // to the lower id (rows come id ASC) - the mention fires, once,
        // for the first twin.
        $id = $admin->createTask('Shared name task');
        $response = $admin->post('/?page=task&id=' . $id, [
            'action' => 'comment', 'task_id' => (string)$id,
            'body' => 'Heads up @Twin Name, whoever you are.',
        ]);
        $this->assertSame(302, $response->status);
        $rows = TestServer::pdo()->query("SELECT user_id FROM notifications WHERE task_id=$id AND event LIKE 'Mentioned by%'")->fetchAll();
        $this->assertCount(1, $rows, 'the shared name mentions exactly one user');
        $this->assertSame((string)$this->userId('twin1'), (string)$rows[0]['user_id'], 'the lower id wins a shared name (deterministic, documented)');
    }

    public function test_the_full_name_mention_works_in_the_markdown_description_too(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Rich renderer task');
        $this->createNamedUser($admin, 'fullname', 'Full Name User');

        $descSave = $admin->post('/?page=task&id=' . $id, [
            'action' => 'save_task', 'id' => (string)$id, 'title' => 'Rich renderer task',
            'description' => "Owner is @Full Name User - the **markdown** stays.",
            'status_id' => '1', 'parent_id' => '', 'assignees' => [],
        ]);
        $this->assertSame(302, $descSave->status);

        // The rich renderer: the token renders as the link inside the
        // markdown output, the bold stays bold, and the save notified.
        $page = $admin->taskPage($id);
        $this->assertTrue(
            $page->contains('<a class="text-decoration-none" href="?page=user&id=' . $this->userId('fullname') . '">@Full Name User</a>'),
            'the full-name token renders through the markdown-rich description renderer'
        );
        $this->assertTrue($page->contains('<strong>markdown</strong>'), 'the markdown around the mention still renders');
        $rows = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM notifications WHERE task_id=$id AND event LIKE 'Mentioned by%'")->fetchColumn();
        $this->assertSame(1, $rows, 'the description save fired the mention notification');
    }

    public function test_the_popup_completes_the_name_and_the_grammar_stays_shared(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Popup grammar task');
        $this->createNamedUser($admin, 'fullname', 'Full Name User');

        // The filtered dropdown: a partial first name offers the matching
        // user's NAME as the completion value (the reporter's "@Agent
        // filtered for Agent" flow, walked live on the deployed app).
        $feed = json_decode($admin->get('/?page=mention_search&scope=users&q=Full')->body, true);
        $this->assertSame([['value' => 'Full Name User', 'label' => 'Full Name User (@fullname)']], $feed['results'] ?? [], 'the dropdown offers the full name the pick completes');

        // One grammar, three consumers: the popup tokenizer still carries
        // the shared word-start boundary, and its partial now spans spaces
        // (the shape that lets '@Agent Gy' reach the full name).
        $body = $admin->taskPage($id)->body;
        $this->assertTrue(str_contains($body, '(^|[\\s(\\[])([#@])([^@\\n]{0,60})$'), 'the popup tokenizer: the shared word-start boundary plus the space-spanning partial');
        $this->assertTrue(str_contains($body, 'Enter picks, arrows move, Esc closes.'), 'the popup hint is untouched');
        $mentionStart = strpos($body, 'var SELECTORS = ');
        $mentionEnd = strpos($body, '</script>', $mentionStart);
        $this->assertFalse(str_contains(substr($body, $mentionStart, $mentionEnd - $mentionStart), '.focus('), 'the mention popup still never moves the focus');
    }

    /** Reads a user id by username through the test PDO. */
    private function userId(string $username): int
    {
        $s = TestServer::pdo()->prepare('SELECT id FROM users WHERE username=?');
        $s->execute([$username]);
        $id = (int)$s->fetchColumn();
        $s->closeCursor();
        return $id;
    }
}
