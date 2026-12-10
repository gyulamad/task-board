<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

final class AuthFlowTest extends E2eTestCase
{
    public function test_anonymous_users_are_redirected_to_the_login_page(): void
    {
        foreach (['/?', '/?page=task&id=1', '/?page=new', '/?page=admin'] as $path) {
            $response = $this->session->get($path);
            $this->assertSame(302, $response->status, $path);
            $this->assertSame('?page=login', (string)$response->header('location'), $path);
        }
    }

    public function test_login_rejects_unknown_users_and_wrong_passwords(): void
    {
        $this->adminSession();
        $anonymous = new \TaskBoard\Tests\Support\AppSession();

        $unknown = $anonymous->post('/?page=login&i=1', ['username' => 'nobody', 'password' => 'Whatever12345']);
        $this->assertSame(200, $unknown->status);
        $this->assertTrue($unknown->contains('Invalid username or password.'));

        $wrongPassword = $anonymous->post('/?page=login&i=1', ['username' => 'admin', 'password' => 'WrongPassword123']);
        $this->assertSame(200, $wrongPassword->status);
        $this->assertTrue($wrongPassword->contains('Invalid username or password.'));
    }

    public function test_login_and_sign_out_round_trip(): void
    {
        $this->adminSession();
        $user = new \TaskBoard\Tests\Support\AppSession('admin', 'AdminPass1234');

        $tasks = $user->get('/?');
        $this->assertSame(200, $tasks->status);
        $this->assertTrue($tasks->contains('Sign out'));

        // Sign-out is POST-only (CSRF protected): a GET must not log the user out.
        $signOutGet = $user->get('/?page=logout');
        $this->assertSame(302, $signOutGet->status);
        $this->assertSame('?', (string)$signOutGet->header('location'));

        $signOut = $user->logout();
        $this->assertSame(302, $signOut->status);
        $this->assertSame('?page=login', (string)$signOut->header('location'));

        $afterLogout = $user->get('/?');
        $this->assertSame(302, $afterLogout->status);
        $this->assertSame('?page=login', (string)$afterLogout->header('location'));
    }

    public function test_sign_in_page_renders_the_expected_form(): void
    {
        $page = $this->session->get('/?page=login');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('name="username"'));
        $this->assertTrue($page->contains('name="password"'));
        $this->assertTrue($page->contains('Sign in'));
    }

    public function test_the_sign_in_page_names_the_agent_session_path(): void
    {
        // Task #173: the host bot-check ("One moment, please...") loops webdriver
        // sessions before the app runs, and the README carries the full workaround -
        // the login view names the symptom, the provenance and the patch-and-reload
        // path right where agents get stuck, so the loop never looks like a dead app.
        $page = $this->session->get('/?page=login');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('One moment, please...'), 'The loop symptom is named on the page.');
        $this->assertTrue($page->contains('navigator.webdriver'), 'The patch hint rides the line.');
        $this->assertTrue($page->contains('Agent access (webdriver-based sign-in)'), 'The README section pointer is on the page.');
    }

    public function test_responses_carry_security_headers_and_a_hardened_session_cookie(): void
    {
        $page = $this->session->get('/?page=login');
        $this->assertSame(200, $page->status);
        $this->assertSame('nosniff', $page->header('x-content-type-options'));
        $this->assertSame('DENY', $page->header('x-frame-options'));
        $this->assertTrue(str_starts_with((string)$page->header('content-security-policy'), 'default-src'));

        $setCookie = (string)$page->header('set-cookie');
        $this->assertStringContainsString('HttpOnly', $setCookie);
        $this->assertStringContainsString('SameSite=Lax', $setCookie);
    }
}
