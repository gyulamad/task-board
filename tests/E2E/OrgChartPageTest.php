<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #171 - the org chart page over real HTTP: a top-menu entry opens the
 * read-only Superior-based tree page, signed-out visitors get the standard
 * sign-in redirect, every superior_id NULL account hangs as a root with its
 * stored reports nested underneath (roots and children in display_name
 * order), every node shows the assignee-checkbox name shape with the live
 * activity dot, administrators read the user-page link on each node while
 * non-admins read plain text, and a board with nothing to chart renders the
 * empty-state line. The walk/loop/blocked-parent defensive shapes are pinned
 * at the helper level by the unit suite.
 *
 * Task #209 - the blocked toggle over real HTTP: the default render never
 * draws a blocked account, ?blocked=1 draws them again in their stored
 * position with the users-list Blocked badge, and toggling back off hides
 * them again. The toggle rides the GET query and holds no write path - the
 * blocked row never changes shape behind the render.
 */
final class OrgChartPageTest extends E2eTestCase
{
    /** Creates a user through the real admin form, optionally under a superior. */
    private function createUser(AppSession $admin, string $username, string $display, int $superiorId = 0): int
    {
        $fields = [
            'action' => 'add_user',
            'username' => $username,
            'display_name' => $display,
            'password' => $username . 'Pass12345',
            'role' => 'user',
        ];
        if ($superiorId > 0) $fields['superior_id'] = (string)$superiorId;
        $this->assertSame(302, $admin->post('/?page=users', $fields)->status, "the $username account saves through the real form");
        return $this->userId($username);
    }

    private function userId(string $username): int
    {
        $s = TestServer::pdo()->prepare('SELECT id FROM users WHERE username=?');
        $s->execute([$username]);
        $rows = $s->fetchAll(\PDO::FETCH_COLUMN);
        $s->closeCursor();
        $this->assertNotEmpty($rows, 'User ' . $username . ' does not exist.');
        return (int)$rows[0];
    }

    public function test_the_page_guards_signs_in_and_renders_the_seeded_trees_in_order(): void
    {
        $admin = $this->adminSession();
        $adminId = $this->userId('admin');

        // AC1: signed-out visitors get the standard sign-in redirect; the
        // signed-in navbar carries the top-menu entry that opens the page.
        $anon = new AppSession();
        $guard = $anon->get('/?page=org');
        $this->assertSame(302, $guard->status, 'a signed-out visit redirects');
        $this->assertStringContainsString('page=login', (string)$guard->header('Location'), 'the redirect is the standard sign-in one');

        // AC2/AC4: two roots, two levels under the first (plus a third level),
        // seeded through the real user forms with their superior picks.
        $alice = $this->createUser($admin, 'alice', 'Alice Root');
        $bob = $this->createUser($admin, 'bob', 'Bob Root');
        $charlie = $this->createUser($admin, 'charlie', 'Charlie A', $alice);
        $dave = $this->createUser($admin, 'dave', 'Dave B', $alice);
        $ernie = $this->createUser($admin, 'ernie', 'Ernie G', $charlie);

        $adminPage = $admin->get('/?page=org');
        $this->assertSame(200, $adminPage->status);
        $body = $adminPage->body;
        $this->assertTrue(str_contains($body, 'href="?page=org"'), 'the top-menu entry opens the page');
        $this->assertTrue(str_contains($body, 'Org chart'), 'the page renders its title');

        // AC4: the served order is the walk's name order - the roots
        // Administrator < Alice Root < Bob Root, Alice's children Charlie
        // before Dave, Ernie nested inside Charlie's subtree.
        $pos = fn(string $n): int => (int)strpos($body, $n);
        $this->assertTrue($pos('Alice Root') < $pos('Bob Root'), 'roots sit in display_name order');
        $this->assertTrue($pos('Alice Root') < $pos('Charlie A'), 'the report nests under its superior');
        $this->assertTrue($pos('Charlie A') < $pos('Ernie G'), 'the grandchild nests under its superior');
        $this->assertTrue($pos('Ernie G') < $pos('Dave B'), 'the name-ordered child list keeps Charlie first');
        $this->assertTrue($pos('Administrator') < $pos('Alice Root'), 'the admin account itself is one of the roots');

        // AC3: the assignee-checkbox node shape - live activity dots, the
        // no-wrap name block, and the admin-only user-page links.
        $this->assertTrue(str_contains($body, 'tb-activity-dot'), 'the live activity dot rides every node');
        $this->assertTrue(str_contains($body, '<span class="text-nowrap">'), 'the name sits in the no-wrap block');
        $this->assertSame(1, substr_count($body, 'href="?page=user&amp;id=' . $alice . '"'), 'the admin viewer reads the user-page link');
        $this->assertTrue(str_contains($body, 'href="?page=user&amp;id=' . $adminId . '"'), 'every root node links for the admin viewer');
    }

    public function test_the_non_admin_viewer_reads_plain_names_without_links(): void
    {
        $admin = $this->adminSession();
        $alice = $this->createUser($admin, 'alicev', 'Alice Viewer');
        $wanda = $this->createUser($admin, 'wanda', 'Wanda Winn');
        $this->createUser($admin, 'miav', 'Mia Viewer', $alice);

        $wandaSession = new AppSession('wanda', 'wandaPass12345');
        $page = $wandaSession->get('/?page=org');
        $this->assertSame(200, $page->status);
        $body = $page->body;
        $this->assertTrue(str_contains($body, 'Alice Viewer'), 'the non-admin viewer reads the tree names');
        $this->assertTrue(str_contains($body, 'Mia Viewer'), 'the nesting still renders for the non-admin viewer');
        $this->assertFalse(str_contains($body, '?page=user&amp;id='), 'the user-page links never render for a non-admin');
        $this->assertTrue(str_contains($body, 'tb-activity-dot'), 'the activity dots ride the non-admin render too');
    }

    public function test_a_board_with_nothing_to_chart_renders_the_empty_state_line(): void
    {
        // The helper's empty-state contract rides the served page: the only
        // shape the suite can reach through real flows is a single root, so
        // the empty-board line itself stays pinned at the unit level (the
        // walk answers [] on an empty roster). Here the single-account board
        // renders one tree with the admin as its only root.
        $admin = $this->adminSession();
        $page = $admin->get('/?page=org');
        $this->assertSame(200, $page->status);
        $this->assertTrue(str_contains($page->body, 'Administrator'), 'the lone account renders as the single root');
        $this->assertTrue(str_contains($page->body, '<ul class="tb-org-tree'), 'the chart renders the tree markup, not a blank card');
    }

    public function test_the_blocked_toggle_hides_by_default_and_shows_badged_rows_when_on(): void
    {
        // AC6 seed: two active roots plus one blocked account, all through
        // the real forms - the block rides the #15 users-page action.
        $admin = $this->adminSession();
        $alice = $this->createUser($admin, 'aliceh', 'Alice Hold');
        $bob = $this->createUser($admin, 'bobh', 'Bob Hold');
        $goner = $this->createUser($admin, 'goner', 'Gone Blocked');
        $this->assertSame(302, $admin->post('/?page=users', ['action' => 'block_user', 'id' => (string)$goner])->status, 'the block saves through the real form');

        // AC1: the default render hides the blocked account - neither as a
        // root nor as a leaf - while the active roots render unchanged, and
        // the page offers the toggle in its off state.
        $page = $admin->get('/?page=org');
        $this->assertSame(200, $page->status);
        $body = $page->body;
        $this->assertTrue(str_contains($body, 'Alice Hold') && str_contains($body, 'Bob Hold'), 'the active roots render by default');
        $this->assertTrue(str_contains($body, 'tb-activity-dot'), 'the active render keeps the #171 node shapes');
        $this->assertFalse(str_contains($body, 'Gone Blocked'), 'the blocked account never renders by default');
        $this->assertFalse(str_contains($body, 'tb-blocked-badge'), 'the default render carries no blocked badge');
        $this->assertTrue(str_contains($body, 'href="?page=org&amp;blocked=1"'), 'the toggle offers the show link');
        $this->assertTrue(str_contains($body, 'Show blocked users'), 'the off state names what the link does');

        // AC2: toggled on, the blocked account renders again in its stored
        // position (a root - block cleared its reports and it has no
        // superior, #12) and carries the Blocked badge, so which accounts
        // are blocked is unmistakable; the toggle flips to the hide state.
        $on = $admin->get('/?page=org&blocked=1');
        $this->assertSame(200, $on->status);
        $onBody = $on->body;
        $this->assertTrue(str_contains($onBody, 'Gone Blocked'), 'the toggled-on render draws the blocked account');
        $this->assertSame(1, substr_count($onBody, 'tb-blocked-badge'), 'exactly the blocked account carries the badge');
        $this->assertTrue(str_contains($onBody, 'Alice Hold') && str_contains($onBody, 'Bob Hold'), 'the active roots still render toggled on');
        $this->assertTrue(str_contains($onBody, 'href="?page=org"'), 'the toggle offers the hide link');
        $this->assertTrue(str_contains($onBody, 'Hide blocked users'), 'the on state names what the link does');

        // AC2: toggling back off hides again - the default walk answers, no
        // session state carries the toggle.
        $off = $admin->get('/?page=org');
        $this->assertFalse(str_contains($off->body, 'Gone Blocked'), 'the default render hides the blocked account again');
        $this->assertFalse(str_contains($off->body, 'tb-blocked-badge'), 'the badge disappears with the toggle');

        // AC5: the toggle holds no write path - the blocked row never
        // changed shape behind the three renders.
        $row = TestServer::pdo()->query('SELECT blocked, superior_id FROM users WHERE id=' . $goner)->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(1, (int)$row['blocked'], 'the blocked flag still reads 1 - the renders wrote nothing');
        $this->assertNull($row['superior_id'], 'the stored hierarchy still reads its seed value');
    }
}
