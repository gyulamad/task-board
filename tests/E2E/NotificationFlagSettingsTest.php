<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #28: the notification flag gains its Settings-page switch - the SAME
 * per-user preference the notifications page's switch sets ( #100 ), so the
 * board carries one flag with two switches that always agree.
 *
 * The AC pins:
 * - AC1: the Settings page offers the toggle with the same behavior as the
 *   notifications page's - the existing toggle_notification_flag action is
 *   reused verbatim (no second action that could drift), so toggling from
 *   either surface flips the one flag and returns to the page the switch
 *   was used on.
 * - AC3: the default value carries over the notifications-page state - one
 *   stored key read by both surfaces, pinned in both directions (flip it on
 *   the notifications page, the settings switch follows; flip it on the
 *   settings page, the notifications switch follows).
 * - AC2: toggling off hides the notification red marks everywhere they
 *   render - the server-rendered navbar badge AND the ?page=badges feed
 *   (both gated since #100) - while the unseen rows survive untouched and
 *   the messages badge stays visible (the #100 scope guard: only the
 *   notification marks are switched, the messages badge is a different
 *   surface). The Communicate counter (#27) reads the same flag when it
 *   lands - noted on the ticket for that task's reviewer, nothing to pin
 *   here until the feature exists.
 * - The setting persists across a fresh sign-in (the #66 preference
 *   discipline).
 */
final class NotificationFlagSettingsTest extends E2eTestCase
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
        $id = $s->fetchColumn();
        $s->closeCursor();
        $this->assertNotFalse($id, 'User ' . $username . ' does not exist.');
        return (int)$id;
    }

    private function feed(AppSession $session): array
    {
        $response = $session->get('/?page=badges');
        $this->assertSame(200, $response->status);
        return json_decode($response->body, true);
    }

    public function test_the_settings_toggle_renders_and_stays_in_sync_with_the_notifications_switch(): void
    {
        $admin = $this->adminSession();
        $mira = $this->createRegularUser($admin, 'mira');
        $admin->createTask('Sync task', ['assignees' => [$this->userId('mira')]]);

        // Default: ON on both surfaces - one flag, two switches.
        $settings = $mira->get('/?page=settings');
        $this->assertSame(200, $settings->status);
        $this->assertTrue($settings->contains('id="settings-notification-flag"'), 'The settings switch renders.');
        $this->assertTrue($settings->contains('Red notification marks'), 'The switch is labelled with the outcome it controls.');
        $this->assertMatchesRegularExpression('/id="settings-notification-flag"[^>]*checked/', $settings->body, 'The default state is ON, carried over the notifications page\'s default.');
        $notifications = $mira->get('/?page=notifications');
        $this->assertMatchesRegularExpression('/id="notification-flag-toggle"[^>]*checked/', $notifications->body, 'The notifications switch reads the same ON flag.');

        // Flip on the notifications page: the settings switch follows (AC3).
        $mira->post('/?page=notifications', ['action' => 'toggle_notification_flag']);
        $settings = $mira->get('/?page=settings');
        $this->assertDoesNotMatchRegularExpression('/id="settings-notification-flag"[^>]*checked/', $settings->body, 'After the notifications page switched off, the settings switch renders OFF.');

        // Flip on the settings page: the notifications switch follows, and
        // the toggle returns to the settings page (the redirect-back contract).
        $response = $mira->post('/?page=settings', ['action' => 'toggle_notification_flag']);
        $this->assertSame(302, $response->status);
        $this->assertStringContainsString('page=settings', (string)$response->header('location'), 'The settings switch returns to the settings page.');
        $notifications = $mira->get('/?page=notifications');
        $this->assertMatchesRegularExpression('/id="notification-flag-toggle"[^>]*checked/', $notifications->body, 'After the settings page switched on, the notifications switch renders ON.');

        // Exactly ONE stored key drives both - no second preference row.
        $s = TestServer::pdo()->prepare('SELECT pref_value FROM user_preferences WHERE user_id=? AND pref_key=?');
        $s->execute([$this->userId('mira'), 'notification_flag_enabled']);
        $value = $s->fetchColumn();
        $s->closeCursor();
        $this->assertSame('1', (string)$value, 'One stored flag, last write wins, both switches agree.');
    }

    public function test_toggling_off_from_settings_hides_the_notification_marks_everywhere(): void
    {
        $admin = $this->adminSession();
        $nora = $this->createRegularUser($admin, 'nora-settings');
        $admin->createTask('Hide marks task', ['assignees' => [$this->userId('nora-settings')]]);
        $uid = $this->userId('nora-settings');

        // Baseline: the badge shows in the top menu and the feed reports it.
        $tasks = $nora->get('/?page=tasks-v2');
        $this->assertTrue($tasks->contains('title="New notifications"'), 'With the flag on, the red notification mark renders.');
        $this->assertSame(1, $this->feed($nora)['notifications'], 'The feed reports the unseen notification.');

        // AC2: the settings switch hides the red marks everywhere they
        // render - navbar badge and badges feed alike (#100 gated both).
        $nora->post('/?page=settings', ['action' => 'toggle_notification_flag']);
        $tasks = $nora->get('/?page=tasks-v2');
        $this->assertFalse($tasks->contains('title="New notifications"'), 'The top menu renders no notification mark while the flag is off.');
        $this->assertSame(0, $this->feed($nora)['notifications'], 'The feed stops reporting the badge while the flag is off.');

        // The unseen rows survive - only the marks hide (the #100 semantics).
        $this->assertSame(1, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM notifications WHERE user_id=' . $uid . ' AND is_seen=0')->fetchColumn(), 'Toggling off never touches the unseen rows.');
        $stream = $nora->get('/?page=notifications');
        $this->assertTrue($stream->contains('new notification'), 'The notifications page keeps its own stream count.');

        // The messages badge is NOT a notification mark - the #100 scope
        // guard holds no matter which switch was used.
        $composer = $admin->get('/?page=messages&u=' . $uid);
        $this->assertSame(1, preg_match('/name="send_token" value="([^"]+)"/', $composer->body, $m), 'The composer renders the send token.');
        $admin->post('/?page=messages&u=' . $uid, [
            'action' => 'send_message',
            'recipient_id' => (string)$uid,
            'body' => 'Unrelated to the notification flag',
            'send_token' => $m[1],
        ]);
        $tasks = $nora->get('/?page=tasks-v2');
        $this->assertTrue($tasks->contains('title="New messages"'), 'The messages badge stays visible while the notification flag is off.');
    }

    public function test_the_setting_persists_across_a_fresh_sign_in(): void
    {
        $admin = $this->adminSession();
        $petra = $this->createRegularUser($admin, 'petra-settings');
        $admin->createTask('Persist task', ['assignees' => [$this->userId('petra-settings')]]);

        $petra->post('/?page=settings', ['action' => 'toggle_notification_flag']);
        $tasks = $petra->get('/?page=tasks-v2');
        $this->assertFalse($tasks->contains('title="New notifications"'), 'The marks hide right away.');

        // A fresh sign-in (new session, same account) keeps the pick (#66).
        $petra->logout();
        $petra = new AppSession('petra-settings', 'petra-settingsPass12345');
        $tasks = $petra->get('/?page=tasks-v2');
        $this->assertFalse($tasks->contains('title="New notifications"'), 'The hidden marks stay hidden after a new sign-in.');
        $settings = $petra->get('/?page=settings');
        $this->assertDoesNotMatchRegularExpression('/id="settings-notification-flag"[^>]*checked/', $settings->body, 'The settings switch renders the persisted OFF state.');
    }
}
