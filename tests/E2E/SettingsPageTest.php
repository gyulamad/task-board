<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
/**
 * Task #55 - the personal Settings page.
 *
 * The page is deliberately minimal ("under development"): it exists as the
 * base the future preference screens will grow into. These tests pin the
 * navbar entry, the notice text and the sign-in requirement.
 *
 * #29 pins the theme picker on the page: the same stored preference the
 * navbar switcher writes (save_theme), so the picker adds no persistence
 * path of its own - the pins cover the select's presence, the calling-page
 * redirect and the "both selectors always agree" contract.
 */
final class SettingsPageTest extends E2eTestCase
{
    private const HTML_LIGHT = '<html lang="en" data-bs-theme="light">';
    private const HTML_DARK = '<html lang="en" data-bs-theme="dark">';

    public function test_the_navbar_links_to_settings(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?');
        $this->assertTrue($page->contains('href="?page=settings">Settings</a>'), 'The navbar must carry the Settings link.');
    }

    public function test_the_settings_page_carries_the_timezone_preference(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=settings');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('Settings'), 'The page must carry its title.');
        $this->assertTrue($page->contains('Personal preferences'), 'The page must explain what lives here.');
        // #108: the timezone select renders the IANA list and defaults to UTC.
        $this->assertTrue($page->contains('id="timezone-select"'), 'The timezone select renders.');
        $this->assertTrue($page->contains('<option value="UTC" selected>UTC</option>'), 'The default zone is UTC (the storage zone).');
        $this->assertTrue($page->contains('value="Europe/Budapest"'), 'The IANA zone list renders.');
    }

    public function test_anonymous_users_are_pushed_to_sign_in(): void
    {
        $anonymous = new AppSession();
        $this->assertSame(302, $anonymous->get('/?page=settings')->status);
    }

    public function test_the_settings_page_renders_the_theme_picker_with_the_stored_choice(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=settings');
        // The picker renders with both themes offered and the stored one
        // (a fresh user's default is light) preselected.
        $this->assertTrue($page->contains('id="settings-theme-select"'), 'The settings theme select renders.');
        $this->assertTrue($page->contains('name="action" value="save_theme"'), 'The form posts the same action the navbar switcher writes.');
        $this->assertTrue($page->contains('<option value="light" selected>Light</option>'), 'The stored theme is preselected on the settings page.');
        $this->assertTrue($page->contains('<option value="dark"'), 'Both themes are offered.');
        // The navbar switcher stays: one page, two selectors, one stored value.
        $this->assertSame(2, substr_count($page->body, 'name="theme"'), 'The navbar switcher keeps rendering next to the settings picker.');
    }

    public function test_the_settings_picker_saves_and_returns_to_the_settings_page(): void
    {
        $admin = $this->adminSession();
        $this->assertTrue($admin->get('/?page=settings')->contains(self::HTML_LIGHT));

        // Posting from the settings page keeps the visitor there: the
        // save_theme return honors the calling page (the REQUEST_URI rule).
        $response = $admin->post('/?page=settings', ['action' => 'save_theme', 'theme' => 'dark']);
        $this->assertSame(302, $response->status, 'Saving the theme redirects.');
        $this->assertSame('/?page=settings', (string)$response->header('location'), 'The save lands back on the settings page.');

        // The dark theme renders immediately with the confirmation flash,
        // and BOTH selectors - settings and navbar - show the stored choice:
        // they render the same current_theme(), they can only ever agree.
        $page = $admin->get('/?page=settings');
        $this->assertTrue($page->contains(self::HTML_DARK), 'The picked theme applies immediately.');
        $this->assertTrue($page->contains('Theme saved.'), 'The confirmation flash shows.');
        $this->assertTrue($page->contains('<option value="dark" selected>Dark</option>'), 'The settings select reflects the stored choice.');
        $this->assertSame(2, substr_count($page->body, '<option value="dark" selected>'), 'Exactly the two selectors - settings and navbar - carry the stored choice: they agree.');

        // Switching back through the same form restores the light theme.
        $admin->post('/?page=settings', ['action' => 'save_theme', 'theme' => 'light']);
        $page = $admin->get('/?page=settings');
        $this->assertTrue($page->contains(self::HTML_LIGHT), 'The picker switches back to light.');
        $this->assertTrue($page->contains('<option value="light" selected>Light</option>'), 'The settings select reflects the restored choice.');
    }
}
