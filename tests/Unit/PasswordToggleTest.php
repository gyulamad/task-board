<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #6 - the shared show password toggle component.
 *
 * One reusable component for every password input on the board (the tb_help()
 * pattern): tb_password_input() wraps the caller's input attributes in a
 * bootstrap input-group with the toggle button behind it, and the shared init
 * script arms every button on the page. Everything decision-shaped about the
 * markup is pure here (the input-group shape, the button's accessible state,
 * the attribute pass-through); the end-to-end behaviour of the toggle runs in
 * PasswordToggleTest against the real server, and the runtime flip is
 * verified live in a real browser (no JS runner in the suite, the #248-class
 * precedent).
 */
final class PasswordToggleTest extends TestCase
{
    public function test_password_input_wraps_the_input_with_the_toggle(): void
    {
        $html = tb_password_input('class="form-control" name="password" autocomplete="current-password" required');
        $this->assertStringStartsWith('<div class="input-group"><input type="password" ', $html, 'The input rides the input-group wrapper with its type fixed to password.');
        $this->assertStringContainsString('<input type="password" class="form-control" name="password" autocomplete="current-password" required>', $html, 'The caller attributes ride the input verbatim.');
        $this->assertStringEndsWith('</button></div>', $html, 'The toggle button closes the input-group.');
        $this->assertSame(1, substr_count($html, '<input '), 'Exactly one input renders - the caller\'s.');
    }

    public function test_the_toggle_button_is_a_real_button_with_its_initial_state(): void
    {
        $html = tb_password_input('class="form-control" name="password"');
        $this->assertStringContainsString('<button type="button" class="btn btn-outline-secondary tb-pw-toggle" aria-pressed="false" aria-label="Show password" title="Show password">', $html, 'The button never submits the form and exposes the hidden state.');
        $this->assertStringContainsString('data-tb-pw-icon="eye"', $html, 'The eye icon renders visible (the password is hidden).');
        $this->assertStringContainsString('data-tb-pw-icon="eye-off"', $html, 'The eye-off icon renders with it (the engine swaps them).');
        $this->assertMatchesRegularExpression('/data-tb-pw-icon="eye-off"[^>]*style="display:none"/', $html, 'The eye-off icon starts hidden.');
        $this->assertStringContainsString('aria-hidden="true"', $html, 'The icons are decorative - the accessible name lives on the button.');
    }

    public function test_every_call_site_renders_the_same_component(): void
    {
        // DRY: the four password inputs of the app (sign in, first-admin
        // install, user create, user edit) call the same renderer - their
        // outputs differ only in the caller's own input attributes.
        $a = tb_password_input('class="form-control" name="password" autocomplete="current-password" required');
        $b = tb_password_input('class="form-control" name="password" minlength="10" required');
        $c = tb_password_input('class="form-control" name="password" autocomplete="new-password"');
        foreach ([$a, $b, $c] as $html) {
            $this->assertStringContainsString('class="btn btn-outline-secondary tb-pw-toggle"', $html, 'Every instance carries the same toggle button.');
        }
        $this->assertStringContainsString('minlength="10"', $b, 'The caller\'s own constraints ride the input.');
        $this->assertStringContainsString('autocomplete="new-password"', $c, 'The edit form\'s autocomplete hint rides the input.');
    }
}
