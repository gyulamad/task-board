<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Task #301 hotfix: the round-25 release composition dropped the closing
 * `?>` of the #293 in-template comment inside the kanban column header, and
 * a PHP one-line comment runs to the first `?>` - so the comment swallowed
 * the `</div>` that closed the header's badge group, the collapse toggle's
 * whole `<form method="post" class="d-inline">` open tag and the
 * `csrf_field()` call. The served card-header markup never closed, the
 * browser's error recovery nested every following column inside the first
 * card, and the whole board rendered as ONE giant column
 * ("everything shown in one row" - the user's report).
 *
 * Source-level string pins cannot see this defect class: the emitted STRING
 * still contains every expected substring - it is the browser's parser that
 * reinterprets it (the #272/#296 lesson, now pinned for the kanban board).
 * These tests parse the SERVED page with a real HTML parser and assert the
 * DOM the browser will actually build:
 *  - one sibling .col per status column under the board row, and no column
 *    nests inside another column's card (the recovery shape),
 *  - .card-body is a child of .card, never of .card-header,
 *  - every column header carries exactly the badge group plus the collapse
 *    toggle form WITH its CSRF hidden field and toggle button (the tags the
 *    runaway comment swallowed).
 */
final class KanbanColumnStructureTest extends E2eTestCase
{
    /** Parses the served HTML the way the browser does. */
    private function parse(string $html): DOMDocument
    {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        try {
            $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
        } finally {
            libxml_clear_errors();
        }
        return $doc;
    }

    /** The status columns directly under the kanban board row. */
    private function boardColumns(DOMDocument $doc)
    {
        $xp = new DOMXPath($doc);
        return $xp->query('//div[@id="tb-list-region"]/div[contains(concat(" ", normalize-space(@class), " "), " row ")]/div[contains(concat(" ", normalize-space(@class), " "), " col ")]');
    }

    public function test_the_board_renders_one_sibling_column_per_status_and_none_nests_inside_a_card(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Structure witness');
        $doc = $this->parse($admin->get('/?page=kanban')->body);

        // The fresh schema ships three statuses (TODO, IN PROGRESS, DONE):
        // the board row must carry all three as SIBLING columns.
        $cols = $this->boardColumns($doc);
        $this->assertSame(3, $cols->length, 'The board row renders one sibling .col per status column - the round-25 markup defect nested every column after the first inside the first card.');

        // The exact defect shape: a .col that is a DESCENDANT of another
        // column's .card (the parser's recovery for the unclosed header).
        $xp = new DOMXPath($doc);
        $nested = $xp->query('//div[@id="tb-list-region"]/div[contains(concat(" ", normalize-space(@class), " "), " row ")]/div[contains(concat(" ", normalize-space(@class), " "), " col ")]/div[contains(concat(" ", normalize-space(@class), " "), " card ")]//div[contains(concat(" ", normalize-space(@class), " "), " col ")]');
        $this->assertSame(0, $nested->length, 'No status column may nest inside another column\'s card - that is the unclosed card-header recovery shape (#301).');
    }

    public function test_every_card_body_is_a_child_of_the_card_not_of_the_header(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Body witness');
        $doc = $this->parse($admin->get('/?page=kanban')->body);
        $xp = new DOMXPath($doc);

        $cards = $xp->query('//div[@id="tb-list-region"]//div[contains(concat(" ", normalize-space(@class), " "), " card ")]');
        $this->assertGreaterThan(0, $cards->length, 'The board renders the status cards.');
        foreach ($cards as $card) {
            $this->assertInstanceOf(DOMElement::class, $card);
            $bodies = $xp->query('div[contains(concat(" ", normalize-space(@class), " "), " card-body ")]', $card);
            $this->assertSame(1, $bodies->length, 'Every kanban card carries exactly one .card-body as a DIRECT child (a body inside the header is the unclosed-header recovery shape).');
        }

        $misplaced = $xp->query('//div[@id="tb-list-region"]//div[contains(concat(" ", normalize-space(@class), " "), " card-header ")]//div[contains(concat(" ", normalize-space(@class), " "), " card-body ")]');
        $this->assertSame(0, $misplaced->length, 'A .card-body inside a .card-header is the unclosed-header recovery shape (#301).');
    }

    public function test_every_column_header_carries_the_collapse_form_with_its_csrf_field(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Form witness');
        $doc = $this->parse($admin->get('/?page=kanban')->body);
        $xp = new DOMXPath($doc);

        $headers = $xp->query('//div[@id="tb-list-region"]//div[contains(concat(" ", normalize-space(@class), " "), " card-header ")]');
        $this->assertGreaterThan(0, $headers->length, 'The board renders the column headers.');
        foreach ($headers as $header) {
            $this->assertInstanceOf(DOMElement::class, $header);
            $groups = $xp->query('div[contains(concat(" ", normalize-space(@class), " "), " d-flex ")]', $header);
            $this->assertSame(1, $groups->length, 'The header holds the badge group div as a child (the #293 comment must not swallow its closing tag).');
            $forms = $xp->query('form[contains(concat(" ", normalize-space(@class), " "), " d-inline ")]', $header);
            $this->assertSame(1, $forms->length, 'The collapse toggle form is rendered inside the header (the #293 comment must not swallow its open tag).');
            $csrf = $xp->query('form//input[@name="csrf"]', $header);
            $this->assertSame(1, $csrf->length, 'The collapse form carries its CSRF hidden field (csrf_field() was swallowed together with the form tag).');
            $csrfValue = trim((string)$csrf->item(0)->getAttribute('value'));
            $this->assertNotSame('', $csrfValue, 'The CSRF field is not empty.');
            $action = $xp->query('form//input[@name="action" and @value="toggle_kanban_column"]', $header);
            $this->assertSame(1, $action->length, 'The collapse form targets the toggle_kanban_column action.');
            $button = $xp->query('form//button', $header);
            $this->assertSame(1, $button->length, 'The collapse toggle button sits inside the form, so clicking it submits the toggle.');
        }
    }
}
