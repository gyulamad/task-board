<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #134: the shared multiselect selected-count engine is emitted by
 * tb_multiselect_count_assets() - one idempotent <script> carrying the
 * delegated scan (native select[multiple], non-table checkbox rosters), the
 * aria-live count line contract and the "N selected" wording. The client
 * behavior itself is pinned by the served-page E2E assertions plus the live
 * browser walk on the ticket; this file pins the emitted asset contract.
 */
final class MultiselectCountAssetsTest extends TestCase
{
    /** Captures what the helper echoes. */
    private function emit(): string
    {
        ob_start();
        tb_multiselect_count_assets();
        return (string)ob_get_clean();
    }

    protected function setUp(): void
    {
        unset($GLOBALS['TB_MULTI_COUNT_ASSETS']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TB_MULTI_COUNT_ASSETS']);
    }

    public function test_the_engine_ships_its_markers_exactly_once_per_call(): void
    {
        $out = $this->emit();
        $this->assertSame(1, substr_count($out, 'data-tb-multi-count-engine'), 'one engine script tag per emit');
        $this->assertStringContainsString("select[multiple]", $out, 'the scan covers native multiselects');
        $this->assertStringContainsString('input[type="checkbox"]', $out, 'the scan covers checkbox rosters');
        $this->assertStringContainsString("closest('table')", $out, 'bulk row checkboxes inside tables are excluded by the scan rule');
        $this->assertStringContainsString("var LABEL='selected'", $out, 'the count line reads "N selected"');
        $this->assertStringContainsString('aria-live', $out, 'the count line announces updates politely');
        $this->assertStringContainsString('data-tb-multi-count-wired', $out, 'wiring is idempotent per element');
        $this->assertStringContainsString('MutationObserver', $out, 'regions added after load are rescanned');
    }

    public function test_a_second_call_emits_nothing(): void
    {
        $this->emit();
        $this->assertSame('', $this->emit(), 'the GLOBALS guard makes repeat calls byte-empty - call-site count cannot duplicate the engine');
    }

    public function test_the_engine_script_is_standalone_without_user_data(): void
    {
        $out = $this->emit();
        $this->assertStringNotContainsString('<option', $out, 'the engine carries no option payload - the counts are computed client-side from the rendered controls');
        $this->assertStringContainsString('addEventListener(\'change\'', $out, 'updates ride the control\'s own change event - no polling, no reload');
    }
}
