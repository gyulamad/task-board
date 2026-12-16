<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #171 - the org chart's data walk and renderer: every superior_id NULL
 * account hangs as a root (one tree per root), stored reports nest under
 * their superior, roots AND children sort by display_name, each node renders
 * the assignee-checkbox name shape (tb_user_with_activity: the live activity
 * dot #30, the logged-out indicator #106 on a signed-out account) with the
 * user-page link for the admin viewer only, and the defensive shapes hold -
 * a stored loop cannot hang the render (seen-set walk, every account exactly
 * once), a blocked account never appears as a parent, and a board with
 * nothing to chart renders the empty-state line. The HTTP surface (route,
 * menu entry, sign-in redirect, served walk) is pinned by the E2E suite.
 *
 * Task #209 - the blocked toggle: the default walk skips blocked accounts
 * entirely (neither roots nor leaves - a report under a blocked parent still
 * hoists to a root), the toggled-on walk ($includeBlocked = true) renders
 * the stored rows with the users-list Blocked badge on every blocked node,
 * and an all-blocked board renders the empty-state line instead of a blank
 * card. Render-level only: no write path anywhere.
 */
final class OrgChartTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $dbFile = '';

    protected function setUp(): void
    {
        $this->dbFile = sys_get_temp_dir() . '/tb-org-' . getmypid() . '-' . random_int(1000, 9999) . '.sqlite';
        $this->pdo = new PDO('sqlite:' . $this->dbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT, display_name TEXT, blocked INTEGER DEFAULT 0, superior_id INTEGER, last_seen_at INTEGER, logged_out INTEGER DEFAULT 0)');
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
        @unlink($this->dbFile);
    }

    private function addUser(string $name, ?int $superiorId = null, int $blocked = 0, int $loggedOut = 0): int
    {
        $s = $this->pdo->prepare('INSERT INTO users (username, display_name, blocked, superior_id, last_seen_at, logged_out) VALUES (?,?,?,?,?,?)');
        $s->execute([strtolower(str_replace(' ', '_', $name)), $name, $blocked, $superiorId, time() - 60, $loggedOut]);
        return (int)$this->pdo->lastInsertId();
    }

    /** Flattens the forest into 'name' lines with one '-' prefix per depth. */
    private function lines(array $forest, array $nodes, int $depth = 0): array
    {
        $out = [];
        foreach ($forest as $node) {
            $out[] = str_repeat('-', $depth) . $nodes[(int)$node['id']];
            if ($node['children']) $out = array_merge($out, $this->lines($node['children'], $nodes, $depth + 1));
        }
        return $out;
    }

    public function test_an_empty_board_renders_the_empty_state_line(): void
    {
        $html = tb_org_chart_html($this->pdo, true);
        $this->assertStringContainsString('No users to chart yet', $html, 'the empty board renders the empty-state line');
        $this->assertStringNotContainsString('<li>', $html, 'no tree markup on an empty board');
        $this->assertSame([], tb_org_tree_nodes($this->pdo), 'the walk answers an empty forest');
    }

    public function test_two_roots_render_two_name_ordered_trees(): void
    {
        $b = $this->addUser('Bob Root');
        $a = $this->addUser('Alice Root');
        $z = $this->addUser('Zed Kid', $a);
        $m = $this->addUser('Mia Kid', $a);

        $forest = tb_org_tree_nodes($this->pdo);
        $names = [1 => 'Bob Root', $b => 'Bob Root', $a => 'Alice Root', $z => 'Zed Kid', $m => 'Mia Kid'];
        $this->assertSame(['Alice Root', '-Mia Kid', '-Zed Kid', 'Bob Root'], $this->lines($forest, $names), 'two roots, children nested and name-ordered, roots name-ordered');

        // The same forest through the renderer: one outer list, four nodes
        // (two roots + two kids) in the walked order - the structure proof
        // stays in the lines() pin above.
        $html = tb_org_chart_html($this->pdo, true);
        $this->assertSame(4, substr_count($html, '<li>'), 'two roots + two kids render as four nodes');
        $this->assertLessThan(strpos($html, 'Bob Root'), strpos($html, 'Alice Root'), 'the root list is name-ordered in the markup too');
        $this->assertLessThan(strpos($html, 'Zed Kid'), strpos($html, 'Mia Kid'), 'the children list is name-ordered in the markup too');
    }

    public function test_a_deep_chain_keeps_every_level(): void
    {
        $a = $this->addUser('A Root');
        $b = $this->addUser('B Mid', $a);
        $c = $this->addUser('C Mid', $b);
        $d = $this->addUser('D Leaf', $c);

        $forest = tb_org_tree_nodes($this->pdo);
        $this->assertCount(1, $forest, 'one tree');
        $this->assertSame((string)$a, (string)$forest[0]['id'], 'the root is the chain head');
        $this->assertSame((string)$b, (string)$forest[0]['children'][0]['id']);
        $this->assertSame((string)$c, (string)$forest[0]['children'][0]['children'][0]['id']);
        $this->assertSame((string)$d, (string)$forest[0]['children'][0]['children'][0]['children'][0]['id']);
        $this->assertSame([], $forest[0]['children'][0]['children'][0]['children'][0]['children'], 'the chain tail is a leaf');
    }

    public function test_a_stored_loop_cannot_hang_and_renders_every_account_once(): void
    {
        $r = $this->addUser('R Root');
        $c = $this->addUser('C Kid', $r);
        $x = $this->addUser('X Loop');
        $y = $this->addUser('Y Loop');
        // The corrupt shape the schema guards against: a mutual reporting loop.
        $this->pdo->exec("UPDATE users SET superior_id=$y WHERE id=$x");
        $this->pdo->exec("UPDATE users SET superior_id=$x WHERE id=$y");

        $forest = tb_org_tree_nodes($this->pdo); // must terminate
        $html = tb_org_chart_html($this->pdo, false);
        $this->assertSame(4, substr_count($html, '<li>'), 'every account renders exactly once (loop members hoisted, no duplicates)');
        foreach (['R Root', 'C Kid', 'X Loop', 'Y Loop'] as $name) {
            $this->assertStringContainsString($name, $html, "$name still renders on a corrupted board");
        }
        $this->assertSame(['R Root', '-C Kid', 'X Loop', '-Y Loop'], $this->lines($forest, [1 => 'R Root', $r => 'R Root', $c => 'C Kid', $x => 'X Loop', $y => 'Y Loop']), 'the healthy tree renders whole; the first cycle member hoists as a root with the second nested under it, the guard skips the re-entry');
    }

    public function test_a_blocked_account_never_appears_as_a_parent(): void
    {
        $b = $this->addUser('Boss Gone', null, 1);
        $k = $this->addUser('Kept Kid', $b); // corrupt shape: a report under a blocked account

        // #209 default: the blocked row never renders at all - neither as a
        // root nor as a parent; the stored report hoists to a root (the
        // parent drops out of the roster, so the pid misses it).
        $forest = tb_org_tree_nodes($this->pdo);
        $names = [1 => 'Boss Gone', $b => 'Boss Gone', $k => 'Kept Kid'];
        $this->assertSame(['Kept Kid'], $this->lines($forest, $names), 'the blocked row skips the default render; its stored report hoists to a root, never under a blocked parent');

        $html = tb_org_chart_html($this->pdo, true);
        $this->assertSame(1, preg_match_all('/>Kept Kid/', $html), 'the hoisted report renders once');
        $this->assertStringNotContainsString('Boss Gone', $html, 'the blocked account stays off the default render');
        $this->assertStringNotContainsString('tb-blocked-badge', $html, 'the default render carries no blocked badge');

        // Toggled on: the blocked account renders again - its stored position
        // is a root (no superior), and it carries the Blocked badge.
        $shown = tb_org_chart_html($this->pdo, true, true);
        $this->assertStringContainsString('Boss Gone', $shown, 'the toggle-on render draws the blocked account again');
        $this->assertSame(1, substr_count($shown, 'tb-blocked-badge'), 'exactly the blocked account carries the badge');
        $this->assertStringContainsString('Kept Kid', $shown, 'the stored report still renders');
        // And the walk answers the same shape the renderer draws.
        $this->assertSame(['Boss Gone', 'Kept Kid'], $this->lines(tb_org_tree_nodes($this->pdo, true), $names), 'the toggle-on walk renders the blocked row as a root with the report hoisted');
    }

    public function test_the_default_walk_skips_blocked_roots_and_blocked_leaves(): void
    {
        $a = $this->addUser('Alice Root');
        $gone = $this->addUser('Gone Root', null, 1); // blocked root: no superior
        $kid = $this->addUser('Kept Kid', $a);
        // A blocked leaf: a blocked account whose superior is still set and
        // active (the block clears ITS reports, never its own superior, #12).
        $leaf = $this->addUser('Lost Leaf', $a);
        $this->pdo->exec("UPDATE users SET blocked=1 WHERE id=$leaf");

        // Default: only the active shapes render - the blocked root drops out
        // of the roots, the blocked leaf drops out of Alice's children.
        $names = [1 => 'Alice Root', $a => 'Alice Root', $gone => 'Gone Root', $kid => 'Kept Kid', $leaf => 'Lost Leaf'];
        $this->assertSame(['Alice Root', '-Kept Kid'], $this->lines(tb_org_tree_nodes($this->pdo), $names), 'the default render keeps the active tree whole and never draws a blocked account');
        $html = tb_org_chart_html($this->pdo, true);
        $this->assertSame(2, substr_count($html, '<li>'), 'exactly the two active nodes render');
        $this->assertStringNotContainsString('Gone Root', $html);
        $this->assertStringNotContainsString('Lost Leaf', $html);

        // Toggled on: the stored position comes back - the blocked root as a
        // root, the blocked leaf nested under its active superior, both badged.
        $shown = tb_org_chart_html($this->pdo, true, true);
        $this->assertSame(4, substr_count($shown, '<li>'), 'the toggle-on render draws every account');
        $this->assertSame(2, substr_count($shown, 'tb-blocked-badge'), 'exactly the two blocked accounts carry the badge');
        $this->assertLessThan(strpos($shown, '>Lost Leaf'), strpos($shown, 'Alice Root'), 'the blocked leaf renders in its stored position, under its superior');
        $this->assertLessThan(strpos($shown, 'Gone Root'), strpos($shown, 'Alice Root'), 'the blocked root renders in the name-ordered root list');
    }

    public function test_an_all_blocked_board_renders_the_empty_state_line_by_default(): void
    {
        $this->addUser('Gone One', null, 1);
        $this->addUser('Gone Two', null, 1);

        // Default: nothing visible - the #171 empty-state line renders, never
        // a blank card (#209 AC4 shape).
        $this->assertSame([], tb_org_tree_nodes($this->pdo), 'the default walk answers an empty forest');
        $html = tb_org_chart_html($this->pdo, true);
        $this->assertStringContainsString('No users to chart yet', $html, 'the all-blocked board renders the visible empty-state line');
        $this->assertStringNotContainsString('<li>', $html, 'no tree markup when nothing is visible');

        // Toggled on: the blocked accounts render, badged.
        $shown = tb_org_chart_html($this->pdo, true, true);
        $this->assertStringContainsString('Gone One', $shown);
        $this->assertStringContainsString('Gone Two', $shown);
        $this->assertSame(2, substr_count($shown, 'tb-blocked-badge'), 'every blocked account carries the badge');
    }

    public function test_the_admin_viewer_gets_user_page_links_and_the_non_admin_plain_names(): void
    {
        $a = $this->addUser('Alice Root');

        $adminHtml = tb_org_chart_html($this->pdo, true);
        $this->assertStringContainsString('href="?page=user&amp;id=' . $a . '"', $adminHtml, 'the admin viewer reads the user-page link on the node');
        $this->assertStringContainsString('Alice Root', $adminHtml);

        $plainHtml = tb_org_chart_html($this->pdo, false);
        $this->assertStringNotContainsString('?page=user&amp;id=', $plainHtml, 'the non-admin viewer carries no user-page link');
        $this->assertStringContainsString('Alice Root', $plainHtml, 'the non-admin viewer still reads the name');
    }

    public function test_nodes_render_the_assignee_checkbox_activity_shape(): void
    {
        $seen = $this->addUser('Seen Now');
        $gone = $this->addUser('Gone Offline');
        $this->pdo->exec("UPDATE users SET logged_out=1 WHERE id=$gone");

        $html = tb_org_chart_html($this->pdo, false);
        $this->assertStringContainsString('<span class="tb-activity-dot', $html, 'the live activity dot rides the node (the #30 shape)');
        $this->assertStringContainsString('title="Signed out"', $html, 'the explicitly signed-out account shows the #106 logged-out indicator instead of the dot');
        $this->assertStringContainsString('<span class="text-nowrap">', $html, 'the name sits in the same no-wrap block the assignee checkboxes use');
    }
}
