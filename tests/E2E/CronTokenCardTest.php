<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #203: the Settings page's Cron token card (the Administration hub's
 * card moved there in #211), end to end on the
 * DEPLOYED application tree. The card saves the cron endpoint's shared
 * secret into app_settings without a config.php deploy (Admin's ask on the
 * ticket): a UI save overrides config.php's cron_token, clearing the card
 * reverts to it, the masked state names the source without ever rendering
 * the secret, the copyable cron URL renders solely on the explicit
 * show_cron_url reveal, and the endpoint's #188 contract is unchanged - the
 * effective token is what GET ?page=cronjob&token= must match, an empty
 * effective token keeps the endpoint off, the save is admin-gated.
 */
final class CronTokenCardTest extends E2eTestCase
{
    private const CONFIG_TOKEN = 'tb-e2e-cron-token';
    private const UI_TOKEN = 'e2ecard0123456789abcdef0123456789abcdef0123456789abcdef0123456789';

    private function storedToken(): string
    {
        return (string)TestServer::pdo()->query("SELECT value FROM app_settings WHERE name='cron_token'")->fetchColumn();
    }

    private function blankConfigToken(): array
    {
        $configFile = TestServer::docRoot() . '/config.php';
        $original = (string)file_get_contents($configFile);
        $blanked = str_replace("'cron_token'=>'" . self::CONFIG_TOKEN . "'", "'cron_token'=>''", $original);
        $this->assertNotSame($original, $blanked, 'the harness config carries the cron token this walk blanks');
        file_put_contents($configFile, $blanked);
        return [$configFile, $original];
    }

    public function test_the_save_is_admin_gated_and_stores_nothing_for_a_plain_user(): void
    {
        $plain = new AppSession('cleo', $this->makePlainUser('cleo'));
        $refused = $plain->post('/?page=settings', ['action' => 'save_cron_token', 'cron_token' => self::UI_TOKEN]);
        $this->assertSame(403, $refused->status, 'a plain user cannot save the cron token');
        $this->assertTrue($refused->contains('Forbidden.'));

        // An anonymous POST has no session and no CSRF pair - whatever the
        // app-wide guard answers it with, nothing may be stored.
        $anon = new AppSession();
        $anon->post('/?page=settings', ['action' => 'save_cron_token', 'cron_token' => self::UI_TOKEN]);

        $count = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM app_settings WHERE name='cron_token'")->fetchColumn();
        $this->assertSame(0, $count, 'no refused attempt stored anything');
    }

    public function test_a_saved_ui_token_governs_the_endpoint_and_overrides_the_config(): void
    {
        $admin = $this->adminSession();
        $saved = $admin->post('/?page=settings', ['action' => 'save_cron_token', 'cron_token' => self::UI_TOKEN]);
        $this->assertSame(302, $saved->status, 'the admin save lands');
        $this->assertSame(self::UI_TOKEN, $this->storedToken(), 'the override is stored');

        // The endpoint contract rides the EFFECTIVE token: the saved secret
        // is accepted, the config.php secret is overridden, a missing token
        // is refused as before.
        $report = $admin->get('/?page=cronjob&token=' . self::UI_TOKEN);
        $this->assertSame(200, $report->status, 'the UI-set token runs the endpoint');
        $this->assertTrue($report->contains('Auto-scheduler:'), 'the report renders');

        $overridden = $admin->get('/?page=cronjob&token=' . self::CONFIG_TOKEN);
        $this->assertSame(403, $overridden->status, 'the config.php secret is overridden by the UI save');

        $missing = $admin->get('/?page=cronjob');
        $this->assertSame(403, $missing->status, 'the missing-token refusal is unchanged');

        // AC4: the secret never lands in the cron log line.
        $log = (string)@file_get_contents(TestServer::docRoot() . '/logs/cron.log');
        $this->assertStringNotContainsString(self::UI_TOKEN, $log, 'the UI-set secret never lands in the log');
    }

    public function test_clearing_the_card_restores_the_config_fallback(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=settings', ['action' => 'save_cron_token', 'cron_token' => self::UI_TOKEN]);
        $this->assertSame(403, $admin->get('/?page=cronjob&token=' . self::CONFIG_TOKEN)->status, 'precondition: the override governs');

        $cleared = $admin->post('/?page=settings', ['action' => 'save_cron_token', 'cron_token' => '']);
        $this->assertSame(302, $cleared->status, 'the empty save lands');
        $count = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM app_settings WHERE name='cron_token'")->fetchColumn();
        $this->assertSame(0, $count, 'the clear removes the stored row');

        $fallback = $admin->get('/?page=cronjob&token=' . self::CONFIG_TOKEN);
        $this->assertSame(200, $fallback->status, 'config.php\'s cron_token governs again after the clear');

        $wrong = $admin->get('/?page=cronjob&token=not-the-token-either');
        $this->assertSame(403, $wrong->status, 'a wrong token stays refused after the clear');
    }

    public function test_the_default_render_masks_the_secret_and_names_the_source(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=settings');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('Cron token'), 'the card rides the Settings page (#211: moved from the Administration hub)');
        $this->assertTrue($page->contains('Token state:'), 'the masked state line renders');
        $this->assertTrue($page->contains('set in config.php'), 'the config.php source is named while no override is saved');
        $this->assertStringNotContainsString(self::CONFIG_TOKEN, $page->body, 'the config.php secret is never rendered');
        $this->assertStringNotContainsString('name="cron_token" value=', $page->body, 'the input never carries a rendered value');

        $admin->post('/?page=settings', ['action' => 'save_cron_token', 'cron_token' => self::UI_TOKEN]);
        $page2 = $admin->get('/?page=settings');
        $this->assertTrue($page2->contains('set from this page'), 'the UI source is named after the save');
        $this->assertStringNotContainsString(self::UI_TOKEN, $page2->body, 'the saved secret is never rendered');
        $this->assertTrue($page2->contains('Show the cron URL'), 'the reveal link renders once a token is effective');
    }

    public function test_the_reveal_renders_the_cron_url_with_the_effective_token(): void
    {
        $admin = $this->adminSession();
        // No override saved: the effective token is the config.php one, and
        // the reveal renders it (AC3 - the URL is what the hosting cron needs).
        $configReveal = $admin->get('/?page=settings&show_cron_url=1');
        $this->assertSame(200, $configReveal->status);
        $this->assertTrue($configReveal->contains('?page=cronjob&amp;token=' . self::CONFIG_TOKEN), 'the config.php secret rides the revealed URL');

        // With a UI override: the revealed URL carries the saved secret.
        $admin->post('/?page=settings', ['action' => 'save_cron_token', 'cron_token' => self::UI_TOKEN]);
        $reveal = $admin->get('/?page=settings&show_cron_url=1');
        $this->assertTrue($reveal->contains('?page=cronjob&amp;token=' . self::UI_TOKEN), 'the saved secret rides the revealed URL');
        $this->assertTrue($reveal->contains('Keep this URL secret'), 'the reveal carries the keep-secret note');

        // The endpoint answers the revealed URL's contract: the token in the
        // URL is the token the endpoint accepts.
        $called = $admin->get('/?page=cronjob&token=' . self::UI_TOKEN);
        $this->assertSame(200, $called->status, 'the revealed URL is the working cron address');
    }

    public function test_the_off_state_hides_the_reveal_and_the_url(): void
    {
        $admin = $this->adminSession();
        [$configFile, $original] = $this->blankConfigToken();
        try {
            // No override, empty config: the endpoint-off state. The card
            // names it and neither the link nor the URL renders.
            $page = $admin->get('/?page=settings');
            $this->assertTrue($page->contains('not set - the endpoint refuses every call'), 'the off state is named');
            $this->assertStringNotContainsString('Show the cron URL', $page->body, 'no reveal link while the endpoint is off');
            $revealed = $admin->get('/?page=settings&show_cron_url=1');
            $this->assertStringNotContainsString('?page=cronjob&amp;token=', $revealed->body, 'no URL renders while the endpoint is off');

            $off = $admin->get('/?page=cronjob&token=' . self::CONFIG_TOKEN);
            $this->assertSame(403, $off->status, 'the empty effective token keeps the endpoint off');
        } finally {
            file_put_contents($configFile, $original);
        }
    }

    private function makePlainUser(string $username): string
    {
        $admin = $this->adminSession();
        $admin->post('/?page=admin', [
            'action' => 'add_user',
            'username' => $username,
            'display_name' => ucfirst($username),
            'password' => $username . 'Pass12345',
            'role' => 'user',
        ]);
        return $username . 'Pass12345';
    }

    protected function tearDown(): void
    {
        // The same discipline CronLogViewTest carries: the walks fire real
        // cron calls, so the log file the served app appended must not leak
        // into the next class in the same process (CronTokenTest pins the
        // refused-call log absence).
        @unlink(TestServer::docRoot() . '/logs/cron.log');
        parent::tearDown();
    }
}
