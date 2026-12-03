<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #6 - the show password toggle on the live server.
 *
 * Every password input on the board (sign in, first-admin install, user
 * create, user edit) renders through ONE shared component: the input rides a
 * bootstrap input-group with the toggle button behind it, and the shared init
 * script ships once per page from render_footer. These pins read the rendered
 * pages (no JS runner in the suite, the #248-class precedent): the input-group
 * shape, the button's accessible state, the engine shipping exactly once. The
 * runtime flip (click, type change, aria swap, no reload) is verified live
 * with a real browser in the UAT pass.
 */
final class PasswordToggleTest extends E2eTestCase
{
    public function test_the_login_form_carries_the_toggle(): void
    {
        $page = $this->session->get('/?page=login');
        $this->assertSame(200, $page->status);
        // The input-group + the toggle: the shared component's shape, the
        // input stays type=password and keeps its own attributes.
        $this->assertTrue($page->contains('<div class="input-group"><input type="password" class="form-control" name="password" autocomplete="current-password" required>'), 'The login password input rides the shared component with its attributes intact.');
        $this->assertTrue($page->contains('<button type="button" class="btn btn-outline-secondary tb-pw-toggle" aria-pressed="false" aria-label="Show password" title="Show password">'), 'The toggle button exposes the hidden state and never submits.');
        $this->assertTrue($page->contains('data-tb-pw-icon="eye-off"'), 'The eye-off icon rides the button for the engine to swap.');
    }

    public function test_the_user_forms_carry_the_toggle(): void
    {
        $admin = $this->adminSession();
        // The create-user form (the Users page) and the edit-user form: the
        // two further surfaces the ticket names, same component, no copies.
        $page = $admin->get('/?page=users');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('<div class="input-group"><input type="password" class="form-control" name="password" placeholder="Password (10+ characters)" minlength="10" aria-label="Password (10+ characters)" required>'), 'The create-user password input rides the shared component.');

        $admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => 'pwerin',
            'display_name' => 'Pwerin',
            'password' => 'pwerinPass12345',
            'role' => 'user',
        ]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='pwerin'")->fetchColumn();
        $page = $admin->get('/?page=user&id=' . $id);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('<div class="input-group"><input type="password" class="form-control" name="password" autocomplete="new-password">'), 'The edit-user password input rides the shared component.');
    }

    public function test_the_engine_ships_once_per_page(): void
    {
        $page = $this->session->get('/?page=login');
        // One init script per page no matter how many toggles a page carries -
        // the static guard of the shared assets (the #2 pattern). The arm
        // guard rides the same one engine (its two mentions are the guard's
        // read and write inside this single script).
        $this->assertSame(1, substr_count($page->body, 'function armAll()'), 'The toggle engine renders exactly once.');
        $this->assertSame(1, substr_count($page->body, 'function arm(btn)'), 'One arm walk per page - no second engine copy.');
    }

    public function test_the_first_admin_install_form_carries_the_toggle(): void
    {
        // The in-app first-admin form (?page=install, reachable only while no
        // user exists): the same component - the installer is where the first
        // password of the board is typed.
        TestServer::resetDatabase();
        $page = $this->session->get('/?page=install');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('<div class="input-group"><input type="password" class="form-control" name="password" minlength="10" required>'), 'The first-admin password input rides the shared component.');
        $this->assertTrue($page->contains('tb-pw-toggle'), 'Its toggle renders.');
    }
}
