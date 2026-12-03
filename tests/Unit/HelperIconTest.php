<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #1 - the "?" help icon renderer.
 *
 * The whole tooltip feature is one renderer plus one engine: tb_help() prints
 * the icon and rides the helper text, the render_footer script wires a
 * bootstrap Tooltip onto every icon. The decision-shaped part is pure and
 * pinned here: the plain icon escapes its text into the data-tb-help
 * attribute, the html icon carries the caller's own safe markup in a hidden
 * .tb-help-content child instead (so a link inside a tooltip keeps working
 * and nothing needs double escaping), and both render the same minimal inline
 * shape - a question mark, focusable, labelled, nothing else.
 */
final class HelperIconTest extends TestCase
{
    public function test_the_plain_icon_rides_the_escaped_text_attribute(): void
    {
        $icon = tb_help('Narrows the workflow and status lists.');
        $this->assertSame(
            '<span class="tb-help" tabindex="0" role="button" aria-label="Help" data-tb-help="Narrows the workflow and status lists.">?</span>',
            $icon,
            'The plain icon is the question mark and the escaped attribute, nothing else.'
        );
    }

    public function test_the_text_is_attribute_escaped(): void
    {
        $icon = tb_help('says "hi" & <leaves>');
        $this->assertTrue(str_contains($icon, 'data-tb-help="says &quot;hi&quot; &amp; &lt;leaves&gt;"'), 'Quotes, ampersands and angles are escaped for the attribute.');
        $this->assertFalse(str_contains($icon, '<leaves>'), 'Raw markup never lands in the attribute.');
    }

    public function test_the_html_icon_carries_a_hidden_content_child(): void
    {
        $markup = 'See the <a href="?page=workflows">Workflows</a> page.';
        $icon = tb_help('Pick the workflow; ' . $markup, true);
        $this->assertTrue(str_contains($icon, '<span class="tb-help-content" hidden>Pick the workflow; ' . $markup . '</span>?'), 'The markup rides the hidden child verbatim.');
        $this->assertFalse(str_contains($icon, 'data-tb-help'), 'The html icon carries no escaped-text attribute.');
        $this->assertTrue(str_contains($icon, 'href="?page=workflows"'), 'The link inside the tooltip survives.');
    }

    public function test_both_shapes_render_the_same_inline_icon(): void
    {
        $plain = tb_help('text');
        $html = tb_help('<strong>text</strong>', true);
        $this->assertTrue(str_contains($plain, '<span class="tb-help" tabindex="0" role="button" aria-label="Help"'), 'The plain icon opens with the shared shape.');
        $this->assertTrue(str_contains($html, '<span class="tb-help" tabindex="0" role="button" aria-label="Help">'), 'The html icon opens with the shared shape.');
        $this->assertTrue(str_ends_with($plain, '>?</span>'), 'The plain icon shows the question mark.');
        $this->assertTrue(str_ends_with($html, '>?</span>'), 'The html icon shows the question mark too.');
    }
}
