<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * The #58 session-loss contract: a session the board never ended on purpose
 * (hosting-side storage loss between requests) must never eat a form
 * submission silently, and the sign-in page must name what was lost.
 *
 * The loss is simulated two ways:
 *  - the account-enforcement leg (epoch bump) - the same server-side verdict
 *    the board reaches when the session no longer matches its account row;
 *  - a browser that keeps its cookies while the session id it carries no
 *    longer exists server-side (HttpClient::orphanSessionCookie) - exactly
 *    what a hosting-side session-storage wipe looks like to the app.
 */
final class SessionLossTest extends E2eTestCase
{
    public function test_session_loss_between_requests_is_named_on_the_login_page(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Session loss target');
        $this->assertSame(200, $admin->taskPage($taskId)->status, 'The session works before the loss.');

        // The hosting-side loss: the session storage this browser's cookie
        // points at is gone. The browser keeps every cookie - the session id
        // and the #58 liveness marker alike.
        $admin->http->orphanSessionCookie();

        // A plain authenticated GET mid-flow lands on the sign-in page with
        // the loss named - never a silent redirect.
        $after = $admin->get('/?page=edit&id=' . $taskId);
        $this->assertSame(302, $after->status, 'The lost session is thrown out as before.');
        $this->assertSame('?page=login&lost=1', (string)$after->header('location'), 'The GET names the loss on the sign-in redirect.');

        $loginPage = $admin->get('/?page=login&lost=1');
        $this->assertSame(200, $loginPage->status);
        $this->assertTrue($loginPage->contains('Your session has ended - sign in again.'), 'The sign-in page names the ended session.');
    }

    public function test_edit_post_without_a_session_is_never_silently_dropped(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Unsaved POST target');

        // The stale form POST: the form was rendered while the session lived,
        // the session storage died before the submit reached the board. The
        // posted token no longer matches anything, but the liveness marker
        // proves this browser was signed in - the answer names the lost form
        // instead of an opaque 403.
        $admin->http->orphanSessionCookie();
        $stale = $admin->postWithCsrf('/?page=edit&id=' . $taskId, [
            'action' => 'save_task',
            'id' => (string)$taskId,
            'title' => 'Edited under a dead session',
            'description' => 'This edit must never land silently.',
            'status_id' => '1',
        ], str_repeat('0', 64));
        $this->assertSame(302, $stale->status, 'The lost-session POST is answered, not dropped.');
        $this->assertSame('?page=login&lost=2', (string)$stale->header('location'), 'The POST redirects to the sign-in naming the unsaved submission.');

        $loginPage = $admin->get('/?page=login&lost=2');
        $this->assertSame(200, $loginPage->status);
        $this->assertTrue($loginPage->contains('the submission was not stored'), 'The sign-in page names the unsaved form.');

        // The flow survives the loss the way the ticket asks: a fresh
        // sign-in opens a working session again and the task shows the
        // ORIGINAL content - the dead POST stored nothing, nothing corrupted.
        $back = new AppSession('admin', 'AdminPass1234');
        $taskPage = $back->taskPage($taskId);
        $this->assertSame(200, $taskPage->status, 'A fresh sign-in works again after the loss.');
        $this->assertTrue($taskPage->contains('Created by the test suite'), 'The dead POST stored nothing.');
        $this->assertFalse($taskPage->contains('Edited under a dead session'), 'The dead POST stored nothing.');
    }

    public function test_epoch_enforcement_names_the_unsaved_post(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Epoch loss target');

        // The account-state leg (#15): the session the form was rendered
        // under stops matching its account row (epoch bumped under it - the
        // same verdict the board reaches after hosting-side account churn).
        // The very POST the ticket died on must answer with the explicit
        // "not saved" redirect, not the silent login bounce.
        TestServer::pdo()->prepare('UPDATE users SET sess_epoch = sess_epoch + 1 WHERE username = ?')->execute(['admin']);

        $stale = $admin->postWithCsrf('/?page=edit&id=' . $taskId, [
            'action' => 'save_task',
            'id' => (string)$taskId,
            'title' => 'Edited after the epoch bump',
            'description' => 'This POST must name the loss.',
            'status_id' => '1',
        ], $admin->csrf());
        $this->assertSame(302, $stale->status, 'The dead-session POST is answered.');
        $this->assertSame('?page=login&lost=2', (string)$stale->header('location'), 'The unsaved submission is named.');
        $this->assertTrue($admin->get('/?page=login&lost=2')->contains('the submission was not stored'));
    }

    public function test_anonymous_visits_and_deliberate_ends_stay_silent(): void
    {
        // A browser the board never signed in: the exact silent redirect the
        // board always answered with - no marker, no loss notice.
        $anonymous = new AppSession();
        $plain = $anonymous->get('/?page=tasks');
        $this->assertSame(302, $plain->status);
        $this->assertSame('?page=login', (string)$plain->header('location'), 'A never-signed-in browser gets no loss notice.');
        $this->assertFalse($anonymous->get('/?page=login')->contains('Your session has ended'), 'The plain sign-in page carries no loss notice.');

        // Even an anonymous browser holding a fresh CSRF token (the sign-in
        // page hands one out on every load) is never-signed-in: its action
        // POST keeps the plain silent redirect, no unsaved-submission story.
        $anonPost = $anonymous->post('/?', ['action' => 'save_theme', 'theme' => 'dark']);
        $this->assertSame(302, $anonPost->status);
        $this->assertSame('?page=login', (string)$anonPost->header('location'), 'An anonymous action POST gets no loss notice.');

        // A deliberate end (sign-out) expires the marker: the post-logout
        // landing stays the plain redirect too.
        $admin = $this->adminSession();
        $admin->logout();
        $afterLogout = $admin->get('/?page=tasks');
        $this->assertSame(302, $afterLogout->status);
        $this->assertSame('?page=login', (string)$afterLogout->header('location'), 'A signed-out browser gets no loss notice.');
    }

    public function test_alive_session_with_a_bad_token_still_gets_the_plain_403(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Forge target');

        // An ALIVE session sending a wrong token is a forgery, not a loss:
        // the plain 403 contract (AccessControlTest) stays untouched.
        $badToken = $admin->postWithCsrf('/?page=edit&id=' . $taskId, [
            'action' => 'save_task',
            'id' => (string)$taskId,
            'title' => 'Forged',
            'status_id' => '1',
        ], str_repeat('0', 64));
        $this->assertSame(403, $badToken->status);
        $this->assertTrue($badToken->contains('Invalid CSRF token.'));
    }
}
