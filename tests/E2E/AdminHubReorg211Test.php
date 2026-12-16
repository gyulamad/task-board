<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #211: the Administration navigation menu page reorganization, end to
 * end on the DEPLOYED application tree. The hub keeps only the cards that are
 * hub-only (Assign queue, Maintenance) - the pointer cards to the separated
 * administration pages are gone (their content is the Administration menu
 * items' own pages) and the three configuration cards (Activity log
 * retention, Cron log retention, Cron token) live on the Settings page now:
 * they render behind is_admin() there, their saves persist from their new
 * home, a plain user's Settings page carries no trace of them and the
 * dispatcher gates still refuse non-admins.
 */
final class AdminHubReorg211Test extends E2eTestCase
{
    private function plainUser(string $username): AppSession
    {
        $admin = $this->adminSession();
        $admin->post('/?page=admin', [
            'action' => 'add_user',
            'username' => $username,
            'display_name' => ucfirst($username),
            'password' => $username . 'Pass12345',
            'role' => 'user',
        ]);
        return new AppSession($username, $username . 'Pass12345');
    }

    public function test_the_moved_configuration_cards_render_on_settings_for_the_admin(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=settings');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('Activity log retention'), '#211: the activity retention card rides Settings.');
        $this->assertTrue($page->contains('name="activity_retention_days"'), 'the activity retention form renders on Settings.');
        $this->assertTrue($page->contains('Cron log retention'), '#211: the cron log retention card rides Settings.');
        $this->assertTrue($page->contains('name="cron_log_retention_days"'), 'the cron log retention form renders on Settings.');
        $this->assertTrue($page->contains('Cron token'), '#211: the cron token card rides Settings.');
        $this->assertTrue($page->contains('Token state:'), 'the masked state line renders on Settings.');
        $this->assertStringNotContainsString('name="cron_token" value=', $page->body, 'the token input never carries a rendered value - whatever the source is.');
    }

    public function test_the_moved_cards_saves_persist_from_settings(): void
    {
        $admin = $this->adminSession();
        $pdo = TestServer::pdo();
        $response = $admin->post('/?page=settings', ['action' => 'save_activity_retention', 'activity_retention_days' => '45']);
        $this->assertSame(302, $response->status);
        $this->assertSame('45', (string)$pdo->query("SELECT value FROM app_settings WHERE name='activity_retention_days'")->fetchColumn());
        $this->assertTrue($admin->get('/?page=settings')->contains('value="45"'), 'the form renders the stored retention back.');

        $response = $admin->post('/?page=settings', ['action' => 'save_cron_log_retention', 'cron_log_retention_days' => '14']);
        $this->assertSame(302, $response->status);
        $this->assertSame('14', (string)$pdo->query("SELECT value FROM app_settings WHERE name='cron_log_retention_days'")->fetchColumn());
        $this->assertTrue($admin->get('/?page=settings')->contains('value="14"'), 'the form renders the stored retention back.');

        $token = 'e2ereorg0123456789abcdef0123456789abcdef0123456789abcdef0123456789';
        $response = $admin->post('/?page=settings', ['action' => 'save_cron_token', 'cron_token' => $token]);
        $this->assertSame(302, $response->status);
        $this->assertSame($token, (string)$pdo->query("SELECT value FROM app_settings WHERE name='cron_token'")->fetchColumn());
        $page = $admin->get('/?page=settings');
        $this->assertTrue($page->contains('set from this page'), 'the masked state names the UI source after the save.');
        $this->assertStringNotContainsString($token, $page->body, 'the saved secret is never rendered back.');
        $this->assertTrue($page->contains('?page=settings&amp;show_cron_url=1'), 'the reveal link points at the Settings page now.');

        // The reveal rides the moved link target.
        $reveal = $admin->get('/?page=settings&show_cron_url=1');
        $this->assertTrue($reveal->contains('?page=cronjob&amp;token=' . $token), 'the revealed cron URL carries the effective token.');
        $this->assertTrue($reveal->contains('Keep this URL secret'), 'the reveal keeps the keep-secret note.');
    }

    public function test_a_plain_users_settings_page_carries_no_moved_card_and_the_saves_stay_refused(): void
    {
        $plain = $this->plainUser('reorguser');
        $page = $plain->get('/?page=settings');
        $this->assertSame(200, $page->status);
        foreach (['Activity log retention', 'Cron log retention', 'Cron token', 'name="activity_retention_days"', 'name="cron_log_retention_days"', 'name="cron_token"'] as $absent) {
            $this->assertFalse($page->contains($absent), "a plain user's Settings page carries no {$absent}.");
        }

        // The explicitly gated save answers 403 from the new home too.
        $refused = $plain->post('/?page=settings', ['action' => 'save_cron_token', 'cron_token' => 'e2erefused0123456789abcdef0123456789']);
        $this->assertSame(403, $refused->status, 'the cron token save stays admin-gated from the new home.');

        // The retention saves ride the && is_admin() dispatcher gates: a plain
        // user's POST falls through and stores nothing.
        $plain->post('/?page=settings', ['action' => 'save_activity_retention', 'activity_retention_days' => '99']);
        $plain->post('/?page=settings', ['action' => 'save_cron_log_retention', 'cron_log_retention_days' => '99']);
        $pdo = TestServer::pdo();
        $this->assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM app_settings WHERE name='activity_retention_days'")->fetchColumn(), 'the refused activity save stored nothing.');
        $this->assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM app_settings WHERE name='cron_log_retention_days'")->fetchColumn(), 'the refused cron log save stored nothing.');
        $this->assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM app_settings WHERE name='cron_token'")->fetchColumn(), 'the refused token save stored nothing.');
    }

    public function test_the_cron_log_view_points_at_the_settings_page_for_its_retention(): void
    {
        $admin = $this->adminSession();
        $view = $admin->get('/?page=cronlog');
        $this->assertSame(200, $view->status);
        $this->assertTrue($view->contains('the setting lives on the <a href="?page=settings">Settings</a> page'), '#211: the retention note names the Settings page.');
        $this->assertFalse($view->contains('the setting lives on the <a href="?page=admin">Administration</a> page'), 'the old hub pointer is gone.');
    }
}
