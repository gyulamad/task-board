<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;

/**
 * End-to-end coverage for the toast layer (Task #272).
 *
 * Success flashes and header errors used to render as in-flow ribbons at the
 * top of <main>: every POST-redirect load pushed the whole page down and the
 * next navigation pulled it back up, so clickable elements moved under the
 * visitor. Both now render OUTSIDE <main> into a fixed, top-centered toast
 * stack - the layout never shifts.
 *
 * The assertions pin the exact served markup (the suite has no JS runner, so
 * the behavioural contract lives in the markup and in the shipped dismissal
 * script text, the same way #118/#129 pinned theirs).
 */
final class ToastMessagesTest extends E2eTestCase
{
    private const STACK = '<div class="tb-toast-stack">';
    private const SUCCESS_TOAST_CSS_SHAPE = '<div class="alert alert-success tb-toast alert-dismissible"';
    private const DANGER_TOAST_SHAPE = '<div class="alert alert-danger tb-toast alert-dismissible" data-tb-toast="sticky" role="alert">';
    private const DISMISS_BUTTON = '<button type="button" class="btn-close" data-tb-toast-close aria-label="Dismiss"></button>';

    public function test_the_flash_renders_as_a_fixed_top_toast_outside_the_content_flow(): void
    {
        // The install flow flashes 'Administrator created. Please sign in.'
        // onto the login page - the same queued flash() the old ribbon used.
        $installer = new AppSession();
        $response = $installer->installAdmin('admin', 'AdminPass1234', 'Administrator');
        $this->assertSame(302, $response->status);
        $body = $installer->get('/?page=login')->body;

        $this->assertTrue(str_contains($body, self::STACK), 'The toast stack renders when a flash is queued.');
        $this->assertTrue(
            str_contains($body, self::SUCCESS_TOAST_CSS_SHAPE . ' data-tb-toast="auto" role="status">Administrator created. Please sign in.' . self::DISMISS_BUTTON . '</div>'),
            'The flash renders as the auto-dismiss success toast with its dismiss button.'
        );
        $this->assertSame(1, substr_count($body, 'alert alert-success'), 'Exactly one success alert renders - the ribbon is gone, the toast replaced it.');

        // The structural fix: the stack sits between </nav> and <main>, not
        // inside the content flow. A fixed-position element can not push the
        // page content down, an in-flow one always does.
        $this->assertLessThan(
            strpos($body, '<main class="container py-4">'),
            (int)strpos($body, self::STACK),
            'The toast stack renders before <main> opens - it is outside the content flow.'
        );

        // The stack is fixed and top-centered: the CSS contract that keeps
        // the message from shifting the layout, whatever its length.
        $this->assertTrue(str_contains($body, '.tb-toast-stack{position:fixed;top:.75rem;left:50%;transform:translateX(-50%)'), 'The stack is fixed and top-centered.');
        $this->assertTrue(str_contains($body, 'z-index:1085'), 'The stack floats above the page chrome.');
        $this->assertTrue(str_contains($body, '.tb-toast[data-tb-toast="closing"]{opacity:0'), 'The closing state fades the toast out.');
        $this->assertTrue(str_contains($body, '@media (prefers-reduced-motion:reduce){.tb-toast{transition:none}}'), 'Reduced-motion users get no slide/fade transition.');
    }

    public function test_a_signed_in_flash_toast_dismisses_itself_and_the_session_consumes_it(): void
    {
        // A signed-in POST flow (archive a task) flashes onto the redirect
        // target - the load type where the old ribbon made the page jump.
        $admin = $this->adminSession();
        $id = $admin->createTask('Toast me');
        $archive = $admin->post('/?page=task&id=' . $id, ['action' => 'archive_task', 'id' => (string)$id]);
        $this->assertSame(302, $archive->status);
        $body = $admin->get('/?page=task&id=' . $id)->body;

        $this->assertTrue(
            str_contains($body, self::SUCCESS_TOAST_CSS_SHAPE . ' data-tb-toast="auto" role="status">Task archived. Find it under Archive.' . self::DISMISS_BUTTON . '</div>'),
            'The signed-in flash renders as the auto-dismiss success toast.'
        );

        // The dismissal script ships with the stack: auto toasts close
        // themselves, pause on hover, and every toast closes on its button.
        $this->assertTrue(str_contains($body, 'function tbToastClose(t)'), 'The dismissal script ships with the toast.');
        $this->assertTrue(str_contains($body, 'setTimeout(function(){tbToastClose(t)},5000)'), 'Auto toasts carry the five-second timer.');
        $this->assertTrue(str_contains($body, "b.closest('.tb-toast')"), 'The dismiss button closes its own toast.');

        // The no-JS fallback: without a script runner the auto toast fades
        // out by CSS alone and the dead close button is not rendered usable.
        $this->assertTrue(str_contains($body, '@keyframes tb-toast-noscript'), 'The no-JS CSS fade exists.');
        $this->assertTrue(str_contains($body, '.tb-toast .btn-close{display:none}'), 'The no-JS fallback hides the dead close button.');

        // flash() stays one-shot: the next render of the same page carries no
        // toast at all, so nothing stale lingers into later navigations.
        $again = $admin->get('/?page=task&id=' . $id)->body;
        $this->assertFalse(str_contains($again, self::STACK), 'The flash is consumed - the next render carries no toast layer.');
        $this->assertFalse(str_contains($again, 'tbToastClose'), 'The dismissal script only ships when a toast exists.');
    }

    public function test_a_header_error_renders_as_a_sticky_danger_toast(): void
    {
        // A failed sign-in re-renders the login page with the header $error -
        // the other half of the old top-ribbon pair. Errors stay sticky: an
        // auto-dismissing error could vanish before it is read.
        $admin = $this->adminSession();
        $bad = new AppSession();
        $body = $bad->post('/?page=login', ['username' => 'admin', 'password' => 'not-the-password'])->body;

        $this->assertTrue(
            str_contains($body, self::DANGER_TOAST_SHAPE . 'Invalid username or password.' . self::DISMISS_BUTTON . '</div>'),
            'The header error renders as the sticky danger toast.'
        );
        $this->assertTrue(str_contains($body, self::STACK), 'The toast stack renders for the error.');
        // Release-round re-cut (#272 x #275): the pin's proxy marker
        // role="status" now also matches the #275 preloader overlay, which
        // legitimately renders role="status" aria-live="polite" on every
        // page. The intent - an error page never renders an AUTO-DISMISS
        // toast - is pinned on the auto toast's own marker instead.
        $this->assertFalse(str_contains($body, 'data-tb-toast="auto" role="status"'), 'An error page never renders an auto-dismiss toast - errors stay sticky.');
    }

    public function test_a_page_renders_to_the_end_of_the_lifecycle_with_no_source_leak(): void
    {
        // #272's first draft closed the toast block with a literal PHP
        // closing tag and orphaned the closing brace of render_header() and
        // the whole render_footer() DEFINITION into literal HTML output:
        // every page then fataled at the render_footer() call AFTER its body
        // content had rendered. The suite stayed green because no test
        // asserted the page tail - the defect only surfaced in a real
        // browser as raw PHP source above the content. These pins hold the
        // whole lifecycle: the page runs to its closing tag, the footer
        // badge poller really rendered, and no PHP source or fatal text
        // leaks into the body.
        $admin = $this->adminSession();
        $body = $admin->get('/?page=tasks')->body;
        $this->assertTrue(str_contains($body, '</body>'), 'The page renders to its closing tag - the footer lifecycle completed.');
        $this->assertTrue(str_contains($body, 'setInterval(tick,10000)'), 'The footer badge poller rendered - render_footer() really ran.');
        $this->assertSame(1, substr_count($body, '</main>'), 'Exactly one </main> closes the content - a mis-ordered render emitted it early.');
        $this->assertFalse(str_contains($body, 'render_footer(): void'), 'No PHP source text leaks into the body.');
        $this->assertFalse(str_contains($body, 'Fatal error'), 'No fatal error text renders.');
    }

    public function test_a_page_without_messages_renders_no_toast_layer(): void
    {
        // Zero footprint: a clean page renders neither the stack, nor the
        // dismissal script, nor any toast chrome - its DOM is what it was
        // before #272 (the shared <style> block always carried the CSS).
        $page = $this->session->get('/?page=login');
        $this->assertSame(200, $page->status);
        $body = $page->body;
        $this->assertFalse(str_contains($body, self::STACK), 'No toast stack renders without a queued message.');
        $this->assertFalse(str_contains($body, 'data-tb-toast-close'), 'No toast behaviour attributes render without a message.');
        $this->assertFalse(str_contains($body, 'tbToastClose'), 'No dismissal script renders without a message.');
    }
}
