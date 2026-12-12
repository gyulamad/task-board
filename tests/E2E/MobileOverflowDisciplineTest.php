<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #165: the small-screen overflow discipline. The page heads rendered as
 * no-wrap justify-content-between flex rows, so a long unbreakable token in
 * the title (a workflow, project or status name, a task title token) kept the
 * row's min-content wider than a phone viewport - the row could not shrink,
 * the right-side action group (the + New task button included) was pushed
 * past the right screen edge and the whole page scrolled horizontally (the
 * admin's report on the kanban board, 375px-wide display). The fix marks
 * every page's title row with the tb-page-head marker (the task detail's
 * align-items-start variant with tb-page-head-start too) and ships one shared
 * CSS discipline in the header stylesheet: the heads wrap, their text
 * children shrink below their content width, the tokens break anywhere and
 * the wide badges lose their white-space:nowrap min-content pin - so every
 * element stays inside the viewport width and the pages scroll vertically
 * only. The kanban cards (title link, meta line, card-header identity row),
 * the workflow picker buttons, the filter card and the waterflow blocks ride
 * the same discipline. Wide data tables keep their existing in-container
 * horizontal scroll (.table-responsive untouched). The wrap and word-break
 * rules only engage on overflow, so desktop layouts are unchanged when the
 * content already fits.
 *
 * The v2 round extends the same discipline to the messages chat head (the
 * UAT finding: on an open conversation as the admin the chat-head row was
 * still a no-wrap flex row, so the admin-only "Delete conversation" button
 * measured right=400 on a 375px display - 25px clipped off-screen; a
 * pre-existing uncovered shape of the very overflow class #165 fixes, since
 * the row only renders the admin delete controls). The messages-local
 * stylesheet now wraps the head and lets its title shrink, so the admin
 * controls wrap onto their own line instead of pushing the row wide.
 *
 * These pins hold the contract on the served HTML: the marker class on every
 * acceptance-criterion page's head row (and nowhere the unmarked legacy
 * shape), the CSS rules in the head stylesheet, and the two hooks on the
 * kanban picker and the shared filter card. The layout behaviour itself is
 * pinned by the manual 375px browser walk (scrollWidth == clientWidth on all
 * seven acceptance pages with stress data - long unbreakable workflow,
 * project, message and title tokens), evidence attached to #165.
 */
final class MobileOverflowDisciplineTest extends E2eTestCase
{
    /** The acceptance-criterion pages of #165 and the head-row class each
     * must serve with. Every page renders exactly one tb-page-head title
     * row. */
    private const AC_PAGES = [
        '/?page=kanban' => 'd-flex justify-content-between align-items-center mb-3 tb-page-head',
        '/?page=tasks' => 'd-flex justify-content-between align-items-center mb-3 tb-page-head',
        '/?page=archive' => 'd-flex justify-content-between align-items-center mb-3 tb-page-head',
        '/?page=messages' => 'd-flex justify-content-between align-items-center mb-3 tb-page-head tb-chat-intro',
        '/?page=notifications' => 'd-flex justify-content-between align-items-center mb-3 tb-page-head',
    ];

    /** The Settings page renders no flex title row at all - its h1 sits in a
     * centered card column that stacks on narrow screens, so it carries no
     * overflow risk and no marker; it still must never serve an unmarked
     * head row (the never-serves pin walks it too). */
    private const AC_PLAIN_PAGES = ['/?page=settings'];

    /** The one shared CSS discipline block every page's header stylesheet
     * must ship (the exact rule shapes the walk's layout contract rides). */
    private const CSS_RULES = [
        '.tb-page-head{flex-wrap:wrap',
        '.tb-page-head>div:first-child{min-width:0',
        '.tb-page-head h1,.tb-page-head .muted{overflow-wrap:anywhere',
        '.tb-page-head .badge{white-space:normal',
        '[data-tb-kanban-card]>div:first-child{flex-wrap:wrap',
        '[data-tb-kanban-card] a.fw-semibold,[data-tb-kanban-card] .small.muted{overflow-wrap:anywhere',
        '[data-tb-kanban-column] .card-header .d-flex{flex-wrap:wrap',
        '.tb-wf-picker .btn{white-space:normal',
        '.tb-filter-card .badge{white-space:normal',
        '.waterflow-task a.fw-semibold,.waterflow-task .small.muted{overflow-wrap:anywhere',
    ];

    public function test_every_ac_page_head_row_carries_the_tb_page_head_marker(): void
    {
        $admin = $this->adminSession();
        foreach (self::AC_PAGES as $path => $marker) {
            $page = $admin->get($path);
            $this->assertSame(200, $page->status, $path . ' must render.');
            $this->assertTrue($page->contains('class="' . $marker . '"'), $path . ' must mark its title row with the tb-page-head marker.');
        }
        foreach (self::AC_PLAIN_PAGES as $path) {
            $page = $admin->get($path);
            $this->assertSame(200, $page->status, $path . ' must render (its centered card layout stacks on narrow screens - no title row to mark).');
        }
    }

    public function test_task_detail_head_is_marked_on_both_variants(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Long unbreakable token task title SupercalifragilisticexpialidociousTokenWithoutAnyBreakableCharacterSetInsideTheTitleAtAll');
        $page = $admin->get('/?page=task&id=' . $id);
        $this->assertSame(200, $page->status);
        // The task detail head is the align-items-start variant - the token
        // title is exactly the shape that used to blow the row out.
        $this->assertTrue(
            $page->contains('class="d-flex justify-content-between align-items-start mb-3 tb-page-head tb-page-head-start"'),
            'The task detail title row must carry the align-items-start tb-page-head marker.'
        );
        $this->assertTrue($page->contains('tb-page-head h1,.tb-page-head .muted{overflow-wrap:anywhere'), 'The stylesheet must ship the title word-break rule on the task detail page too.');
    }

    public function test_the_unmarked_legacy_head_shape_never_serves(): void
    {
        $admin = $this->adminSession();
        foreach (array_keys(self::AC_PAGES) as $path) {
            $page = $admin->get($path);
            $this->assertFalse(
                $page->contains('class="d-flex justify-content-between align-items-center mb-3"'),
                $path . ' must not serve the unmarked head row - a future head without tb-page-head re-opens the #165 overflow on narrow screens.'
            );
            $this->assertFalse(
                $page->contains('class="d-flex justify-content-between align-items-start mb-3"'),
                $path . ' must not serve the unmarked align-items-start head row either.'
            );
        }
    }

    public function test_the_header_stylesheet_ships_the_overflow_discipline_rules(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=kanban');
        $this->assertSame(200, $page->status);
        foreach (self::CSS_RULES as $rule) {
            $this->assertTrue($page->contains($rule), 'The header stylesheet must carry the #165 rule ' . $rule);
        }
    }

    public function test_kanban_marks_the_workflow_picker_and_shares_the_filter_card_hook(): void
    {
        $admin = $this->adminSession();
        $kanban = $admin->get('/?page=kanban');
        $this->assertSame(200, $kanban->status);
        $this->assertTrue($kanban->contains('tb-wf-picker'), 'The kanban workflow picker row must carry the tb-wf-picker hook - the picker buttons render the workflow names and a long name used to push them past the viewport.');
        $this->assertTrue($kanban->contains('tb-filter-card'), 'The shared filter card must carry the tb-filter-card hook (kanban).');
        $tasks = $admin->get('/?page=tasks');
        $this->assertTrue($tasks->contains('tb-filter-card'), 'The shared filter card must carry the tb-filter-card hook (task list).');
    }

    /** #165 v2 (the UAT finding on the open-conversation admin shape): the
     * messages chat head must ship the overflow discipline on the exact view
     * that renders the admin-only delete controls - the row wraps, the title
     * shrinks below its content width and the admin controls render, so the
     * row can never push past a phone viewport again. The chat-head rules
     * live in the messages-local stylesheet (not the shared header block the
     * CSS_RULES pin walks on kanban), so this pin walks the conversation
     * itself. */
    public function test_messages_chat_head_ships_the_admin_delete_controls_discipline(): void
    {
        // The install round runs FIRST - the first-run installer refuses any
        // page once a user row exists, so the fixture peer inserts after it.
        $admin = $this->adminSession();
        $pdo = TestServer::pdo();
        $pdo->prepare('INSERT INTO users(username,password_hash,display_name,role,created_at) VALUES(?,?,?,?,?)')
            ->execute(['chatpeer', password_hash('peer-pass-123', PASSWORD_DEFAULT), 'Chat Peer', 'user', time()]);
        $peerId = (int)$pdo->query("SELECT id FROM users WHERE username='chatpeer'")->fetchColumn();

        $page = $admin->get('/?page=messages&u=' . $peerId);
        $this->assertSame(200, $page->status, 'The open-conversation render answers.');

        // The offender controls render on this exact shape (the admin-only
        // delete forms in the chat head).
        $this->assertTrue($page->contains('tb-chat-bulk-delete'), 'The admin bulk-delete form must render on the open conversation.');
        $this->assertTrue($page->contains('Delete conversation'), 'The admin delete-conversation control must render (the clipped offender).');

        // The discipline: the head wraps and the title shrinks, so the admin
        // controls wrap onto their own line on a phone viewport.
        foreach ([
            '.tb-chat-head{flex:0 0 auto;flex-wrap:wrap',
            '.tb-chat-head h2{margin-bottom:0;overflow-wrap:anywhere;min-width:0}',
        ] as $rule) {
            $this->assertTrue($page->contains($rule), 'The messages stylesheet must carry the #165 chat-head rule ' . $rule);
        }
    }
}
