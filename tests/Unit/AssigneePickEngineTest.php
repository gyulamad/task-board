<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #133: the assignee popup survives page scrolling. The #297 engine
 * used to close the panel on every scroll event (capture phase - wheel,
 * scrollbar drags, everything), which made names below the fold
 * unreachable: the #130 report, split into this ticket. The engine now
 * RE-ANCHORS the position:fixed panel to its trigger's current rect on
 * every non-self scroll (and on resize), keeping the dismissal contract
 * (outside click, trigger re-click, Escape, Cancel) untouched.
 *
 * The suite has no JS runner, so the contract is pinned at the emitted
 * engine source: the reposition function, the scroll listener that
 * re-anchors and skips the panel's own inner list scroller, the resize
 * re-anchor, the shared placement call from the open path, and the ABSENCE
 * of the old close-on-scroll listener. The live behavior (open -> scroll ->
 * select -> close in a real browser) was verified on the booted app and is
 * recorded on the ticket report.
 */
final class AssigneePickEngineTest extends TestCase
{
    private string $script = '';
    private string $assets = '';

    protected function setUp(): void
    {
        unset($GLOBALS['TB_ASSIGN_PICK_ASSETS']);
        $_SESSION['user'] = ['id' => 1, 'username' => 'admin', 'display_name' => 'Admin', 'role' => 'admin'];
        $_SESSION['csrf'] = 'unit-test-csrf';
        $dbFile = sys_get_temp_dir() . '/task-board-pick-engine-' . getmypid() . '-' . uniqid() . '.sqlite';
        Schema::createSqlite($dbFile);
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec("INSERT INTO users(id, username, display_name, password_hash, role) VALUES(1,'admin','Admin','x','admin')");
        $pdo->exec("INSERT INTO users(id, username, display_name, password_hash, role) VALUES(2,'worker','Worker User','x','user')");
        ob_start();
        tb_assignee_pick_assets($pdo);
        $this->assets = (string)ob_get_clean();
        $start = strpos($this->assets, '<script data-tb-pick-engine>');
        $this->assertNotFalse($start, 'The engine script emits for a signed-in user.');
        $end = strpos($this->assets, '</script>', $start);
        $this->assertNotFalse($end, 'The engine script closes.');
        $this->script = substr($this->assets, $start, $end - $start);
    }

    public function test_the_engine_ships_the_reposition_contract(): void
    {
        // The re-anchor function exists and is the one placement rule.
        $this->assertStringContainsString('function repositionPanel(){', $this->script, 'The engine ships the re-anchor function.');
        $this->assertStringContainsString("if(!trigger.isConnected){closePanel();return;}", $this->script, 'A detached trigger (kanban re-render) closes the panel honestly - no rect to anchor to.');
        // The scroll listener re-anchors in capture phase and skips the panel's own scroller.
        $this->assertStringContainsString("window.addEventListener('scroll',function(ev){", $this->script, 'The scroll listener is the #133 re-anchor one.');
        $this->assertStringContainsString('if(panel.contains(ev.target)||(trigger&&trigger.contains(ev.target))){return;}', $this->script, 'The panel\'s own inner scrolling never counts as a page scroll.');
        $this->assertStringContainsString('repositionPanel();', $this->script, 'A page scroll re-anchors the panel.');
        // The old close-on-scroll listener is gone - the reported defect shape.
        $this->assertStringNotContainsString("addEventListener('scroll',function(){if(panel&&!panel.hidden){closePanel();}},true)", $this->script, 'The old close-on-scroll listener is gone.');
        // Resize is not an outside click: it re-anchors too.
        $this->assertStringContainsString("window.addEventListener('resize',function(){if(panel&&!panel.hidden){repositionPanel();}});", $this->script, 'A resize re-anchors instead of closing.');
        // The open path uses the same placement rule (open and follow never disagree).
        $this->assertSame(4, substr_count($this->script, 'repositionPanel()'), 'One declaration, three call sites: scroll, resize and the open path.');
        // The panel is viewport-fixed - repositioning is the only way it can stay anchored.
        $this->assertStringContainsString('.tb-assignee-pop{position:fixed;', $this->assets, 'The panel is position:fixed (the style block ships beside the engine).');
    }

    /**
     * Task #167: the popup shows a live "Selected: N" counter as its own
     * element - created once with the panel, placed between the search box
     * and the option list, updated on every toggle because render() writes
     * it from the same picked set the hint lead reads, and reading "Selected:
     * 0" before anything is picked (never blank). The save is a full-reload
     * round-trip, so the post-save state is the fresh render - the counter
     * reads the saved roster when the popup reopens.
     */
    public function test_the_panel_ships_the_live_selected_counter(): void
    {
        // The counter element exists, announces itself and never renders blank.
        $this->assertStringContainsString("countEl=document.createElement('div');", $this->script, 'The counter is its own element, not hint copy.');
        $this->assertStringContainsString("countEl.setAttribute('data-tb-assignee-pop-count','1');", $this->script, 'The counter carries the data pin the tests and the AC read.');
        $this->assertStringContainsString("countEl.setAttribute('aria-live','polite');", $this->script, 'The counter announces updates.');
        $this->assertStringContainsString("countEl.textContent='Selected: 0';", $this->script, 'Zero renders as Selected: 0, never blank.');
        // Placement: between the search input and the option list (visible before any typing).
        $inputAt = strpos($this->script, 'panel.appendChild(input);');
        $countAt = strpos($this->script, 'panel.appendChild(countEl);');
        $listAt = strpos($this->script, 'panel.appendChild(list);');
        $this->assertNotFalse($inputAt, 'The search input appends to the panel.');
        $this->assertNotFalse($countAt, 'The counter appends to the panel.');
        $this->assertNotFalse($listAt, 'The option list appends to the panel.');
        $this->assertTrue($inputAt < $countAt && $countAt < $listAt, 'The counter sits between the search box and the option list.');
        // The render path writes the same picked set into the counter - one source of truth, two renderings.
        $this->assertStringContainsString("if(countEl){countEl.textContent='Selected: '+pickedCount;}", $this->script, 'Every toggle updates the counter through render().');
        // The hint lead (the #134 shape) is untouched beside it.
        $this->assertStringContainsString("var pickedLead=pickedCount+' picked';", $this->script, 'The #134 hint lead stays.');
    }
}
