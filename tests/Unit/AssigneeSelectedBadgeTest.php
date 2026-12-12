<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #167: the task form's Assignees label carries a live "Selected: N"
 * badge next to the field label (AC 2), the count equals the number of
 * checked options and zero renders as "Selected: 0", never blank (AC 3),
 * client-side only - the server renders the stored-roster count through
 * tb_assignee_selected_badge() and the #134 engine's delegated change
 * listener keeps it live on every check/uncheck.
 *
 * The suite has no JS runner, so the engine half is pinned at the emitted
 * source (the delegated listener reads assignees[] checkboxes inside the
 * badge's form scope and writes "Selected: N" into the data-tb-assignee-count
 * element); the badge markup half is pinned as the real helper output. The
 * live behavior was verified on the booted app (see the task report).
 */
final class AssigneeSelectedBadgeTest extends TestCase
{
    public function test_the_badge_renders_the_count_with_the_live_pin(): void
    {
        $html = tb_assignee_selected_badge(2);
        $this->assertStringContainsString('id="task-assignee-count"', $html, 'The badge carries the stable id the AC reads.');
        $this->assertStringContainsString('data-tb-assignee-count="1"', $html, 'The badge carries the data pin the delegated listener reads.');
        $this->assertStringContainsString('aria-live="polite"', $html, 'The badge announces updates.');
        $this->assertStringContainsString('>Selected: 2</span>', $html, 'The count renders as Selected: N.');
    }

    public function test_zero_renders_as_zero_never_blank(): void
    {
        $this->assertStringContainsString('>Selected: 0</span>', tb_assignee_selected_badge(0), 'Zero renders as Selected: 0 (AC 3).');
        $this->assertStringNotContainsString('>Selected: </span>', tb_assignee_selected_badge(0), 'The count is never blank.');
    }

    private function countEngineScript(): string
    {
        ob_start();
        tb_multiselect_count_assets();
        $assets = (string)ob_get_clean();
        $start = strpos($assets, '<script data-tb-multi-count-engine>');
        $this->assertNotFalse($start, 'The count engine emits.');
        $end = strpos($assets, '</script>', $start);
        $this->assertNotFalse($end, 'The count engine script closes.');
        return substr($assets, $start, $end - $start);
    }

    public function test_the_engine_ships_the_delegated_badge_updater(): void
    {
        $script = $this->countEngineScript();
        $this->assertStringContainsString("document.addEventListener('change',function(ev){", $script, 'The badge updater is the one delegated listener.');
        $this->assertStringContainsString("(b.getAttribute('name')||'').indexOf('assignees')===-1", $script, 'Only assignees checkboxes drive the badge.');
        $this->assertStringContainsString("scope.querySelector('[data-tb-assignee-count]')", $script, 'The badge is looked up inside the checkbox form scope.');
        $this->assertStringContainsString("badge.textContent='Selected: '+n;", $script, 'The badge text is the checked count.');
        // The #134 per-roster count line is untouched - no regression to the shipped behavior.
        $this->assertStringContainsString("function lineFor(el){", $script, 'The #134 roster count line stays.');
    }
}
