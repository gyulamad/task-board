<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #8 - the kanban column header's instructions carrier.
 *
 * The column header used to carry the status instructions only as the badge's
 * native title attribute (#218 v2): hover-only, so touch devices never saw
 * the workflow how-to and a keyboard user could not dismiss it. #8 moves that
 * one surface onto the shared tb_help() "?" component (hover + focus +
 * click/tap, Escape and outside click close). The decision-shaped part is
 * pure and pinned here: a status without instructions renders no icon at all
 * (no empty-tooltip noise, the same quietness the badge keeps), the icon is
 * the shared html-mode component with the "Instructions: " prefix the badge
 * tooltip carried, every line of the plain-text instructions is escaped by
 * the helper and the only markup it adds itself is the <br> between the lines
 * (the native title kept the line breaks, the tooltip must too), and the
 * content is never re-typed - it reads the same tb_status_instructions_map
 * the badge tooltips read, so a status edit moves the header with it (DRY).
 * #73 pins the id-keyed lookup: status names are unique per workflow only
 * (#294), so two same-named rows are two distinct how-to texts, and a kanban
 * column renders its OWN row's text (tb_status_instructions_map_by_id) -
 * never the text a same-named row on another workflow carries.
 */
final class KanbanColumnHelpTest extends TestCase
{
    private PDO $pdo;

    private string $dbFile;

    protected function setUp(): void
    {
        // The instructions maps cache per request ($GLOBALS) - each scenario
        // here stands in for a fresh request, so both caches start empty.
        unset($GLOBALS['TB_STATUS_INSTRUCTIONS_MAP'], $GLOBALS['TB_STATUS_INSTRUCTIONS_MAP_BY_ID']);
        $this->dbFile = sys_get_temp_dir() . '/task-board-8-kanban-help-' . getmypid() . '-' . uniqid() . '.sqlite';
        Schema::createSqlite($this->dbFile);
        $this->pdo = new PDO('sqlite:' . $this->dbFile);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TB_STATUS_INSTRUCTIONS_MAP'], $GLOBALS['TB_STATUS_INSTRUCTIONS_MAP_BY_ID'], $this->pdo);
        @unlink($this->dbFile);
    }

    private function setStatusInstructions(string $name, string $instructions): void
    {
        unset($GLOBALS['TB_STATUS_INSTRUCTIONS_MAP'], $GLOBALS['TB_STATUS_INSTRUCTIONS_MAP_BY_ID']);
        $stmt = $this->pdo->prepare('UPDATE statuses SET instructions=? WHERE name=?');
        $stmt->execute([$instructions, $name]);
    }

    /** Stores the text on ONE row - the id-keyed twin of setStatusInstructions. */
    private function setStatusInstructionsById(int $id, string $instructions): void
    {
        unset($GLOBALS['TB_STATUS_INSTRUCTIONS_MAP'], $GLOBALS['TB_STATUS_INSTRUCTIONS_MAP_BY_ID']);
        $stmt = $this->pdo->prepare('UPDATE statuses SET instructions=? WHERE id=?');
        $stmt->execute([$instructions, $id]);
    }

    /** A status without instructions renders no icon - the header stays quiet. */
    public function test_a_status_without_instructions_renders_no_icon(): void
    {
        $this->assertSame('', tb_kanban_column_help($this->pdo, 'TODO'), 'No instructions stored, no help icon - the same quietness the clean badge keeps.');
    }

    /** An unknown status name renders no icon either. */
    public function test_an_unknown_status_renders_no_icon(): void
    {
        $this->assertSame('', tb_kanban_column_help($this->pdo, 'No such status'), 'A name outside the statuses table cannot carry a tooltip.');
    }

    /** The icon is the shared html-mode tb_help component, "Instructions: " prefixed, line breaks kept. */
    public function test_the_icon_is_the_shared_component_with_the_line_breaks_kept(): void
    {
        $this->setStatusInstructions('TODO', "Leave a handoff note.\nPing the next agent.");
        $icon = tb_kanban_column_help($this->pdo, 'TODO');
        $this->assertSame(
            '<span class="tb-help" tabindex="0" role="button" aria-label="Help">'
            . '<span class="tb-help-content" hidden>Instructions: Leave a handoff note.<br>Ping the next agent.</span>?</span>',
            $icon,
            'The exact shared shape: focusable, labelled, the hidden child carries the prefix and the <br> between lines.'
        );
    }

    /** Windows and lone-cr line endings break into lines the same way. */
    public function test_crlf_and_cr_line_endings_break_the_same_way(): void
    {
        $this->setStatusInstructions('TODO', "First.\r\nSecond.\rThird.");
        $icon = tb_kanban_column_help($this->pdo, 'TODO');
        $this->assertTrue(str_contains($icon, 'First.<br>Second.<br>Third.'), 'Every newline shape becomes a <br>, nothing else changes.');
        $this->assertFalse(str_contains($icon, "\r"), 'No raw carriage return lands in the markup.');
        $this->assertFalse(str_contains($icon, "\n"), 'No raw newline lands in the markup - the lines ride the <br>s.');
    }

    /** The instructions are plain text: the helper escapes every line, only the <br>s are its own. */
    public function test_the_instructions_are_escaped_and_only_the_br_is_markup(): void
    {
        $this->setStatusInstructions('TODO', 'Say <b>hi</b> & "go".');
        $icon = tb_kanban_column_help($this->pdo, 'TODO');
        $this->assertTrue(str_contains($icon, 'Say &lt;b&gt;hi&lt;/b&gt; &amp; &quot;go&quot;.'), 'The line is escaped like any h() output.');
        $this->assertFalse(str_contains($icon, '<b>'), 'No raw markup from the stored text survives.');
        $this->assertSame(0, substr_count($icon, '<br>'), 'A single-line text adds no <br> of its own.');
    }

    /** The content follows the statuses table - nothing is copied per column. */
    public function test_the_content_follows_the_status_definitions(): void
    {
        $this->setStatusInstructions('TODO', 'Original how-to.');
        $this->assertTrue(str_contains(tb_kanban_column_help($this->pdo, 'TODO'), 'Original how-to.'), 'The header reads the stored instructions.');

        // The status edit saves new instructions: the next request's header
        // carries them - one source, no per-column copy to go stale.
        $this->setStatusInstructions('TODO', "Revised how-to.\nSecond line.");
        $icon = tb_kanban_column_help($this->pdo, 'TODO');
        $this->assertTrue(str_contains($icon, 'Instructions: Revised how-to.<br>Second line.'), 'The revised text rides the same component.');
        $this->assertFalse(str_contains($icon, 'Original how-to.'), 'The old text is gone from the markup - nothing cached it.');
    }

    /** #73: two same-named statuses are two rows (the duplicate rule is per
     * workflow since #294) - the id-keyed lookup renders each row's own
     * stored text, never the text the other row carries. */
    public function test_same_named_rows_render_their_own_text_by_id(): void
    {
        // The seeded TODO row (workflow A) and a second TODO row (the row
        // another workflow would hold - legal since #294), each with its own
        // how-to text.
        $this->pdo->exec("INSERT INTO statuses (name, sort_order, is_done, is_default_start, instructions) VALUES ('TODO', 9, 0, 0, 'Second workflow how-to.')");
        $firstId = (int)$this->pdo->query("SELECT id FROM statuses WHERE name='TODO' AND sort_order=1")->fetchColumn();
        $secondId = (int)$this->pdo->query("SELECT id FROM statuses WHERE name='TODO' AND sort_order=9")->fetchColumn();
        $this->setStatusInstructionsById($firstId, 'First workflow how-to.');

        $first = tb_kanban_column_help($this->pdo, 'TODO', $firstId);
        $second = tb_kanban_column_help($this->pdo, 'TODO', $secondId);
        $this->assertStringContainsString('Instructions: First workflow how-to.', $first, 'The first row renders its own stored text.');
        $this->assertStringNotContainsString('Second workflow how-to.', $first, 'The other same-named row\'s text never rides this column - the #73 collision is dead.');
        $this->assertStringContainsString('Instructions: Second workflow how-to.', $second, 'The second row renders its own stored text.');
        $this->assertStringNotContainsString('First workflow how-to.', $second, 'Symmetric: the first row\'s text never rides the second column either.');
    }

    /** #73: quietness is decided by THIS row's text - a column stays silent
     * even when a same-named row elsewhere carries instructions. */
    public function test_a_row_without_instructions_stays_quiet_despite_a_same_named_row_carrying_text(): void
    {
        $this->pdo->exec("INSERT INTO statuses (name, sort_order, is_done, is_default_start, instructions) VALUES ('TODO', 9, 0, 0, 'Second workflow how-to.')");
        $firstId = (int)$this->pdo->query("SELECT id FROM statuses WHERE name='TODO' AND sort_order=1")->fetchColumn();

        $this->assertSame('', tb_kanban_column_help($this->pdo, 'TODO', $firstId), 'THIS row stores no instructions, no icon - the same-named row\'s text cannot conjure one.');
        $this->assertSame('', tb_kanban_column_help($this->pdo, 'TODO', 999999), 'An id outside the statuses table renders nothing either.');
    }

    /** The name-keyed fallback keeps the pre-#73 lookup for callers that only
     * know the name (names unique per workflow since #294). */
    public function test_the_name_fallback_keeps_the_name_keyed_lookup(): void
    {
        $this->setStatusInstructions('TODO', 'Name-keyed how-to.');
        $this->assertStringContainsString('Instructions: Name-keyed how-to.', tb_kanban_column_help($this->pdo, 'TODO'), 'A call without the row id reads the name-keyed map exactly as before #73.');
    }
}
