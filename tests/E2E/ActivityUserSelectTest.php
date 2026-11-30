<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #234 - the user multiselect on the activity page.
 *
 * The activity page used to fix "whose log" in its header line: a user saw
 * their own requests and an administrator could open one account at a time
 * through the legacy ?user=N link the Users page builds. The administrator
 * asked for a multiselect instead: pick which user or users' activity the
 * list shows. The multiselect (?users[]=ID, repeatable) renders for
 * administrators only and its selection is honoured for administrators only -
 * a regular user keeps the byte-identical own-log page with no control and
 * any forged users[] falls back to their own log exactly like a forged
 * ?user= always did. The ids go through filter_values() + filter_split(), so
 * junk ids are dropped silently and every id reaches the query as a bound
 * parameter; an empty selection means "my own activity" (the pre-#234
 * default), the legacy ?user= deep link keeps working and users[] wins when
 * both arrive, and the selection rides the pagination links.
 */
final class ActivityUserSelectTest extends E2eTestCase
{
    /** Creates a regular user through the real Users form and logs them in. */
    private function createRegularUser(AppSession $admin, string $username): AppSession
    {
        $admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => $username,
            'display_name' => ucfirst($username),
            'password' => $username . 'Pass12345',
            'role' => 'user',
        ]);
        return new AppSession($username, $username . 'Pass12345');
    }

    private function userId(string $username): int
    {
        return (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='" . $username . "'")->fetchColumn();
    }

    /** Drives one uniquely-marked GET request through a session's activity log. */
    private function leaveRequest(AppSession $who, string $seed): void
    {
        $who->get('/?page=documents&seed=' . $seed);
    }

    public function test_the_admin_activity_page_shows_the_user_multiselect_with_every_account(): void
    {
        $admin = $this->adminSession();
        $this->createRegularUser($admin, 'erin');
        $this->createRegularUser($admin, 'frank');
        $adminId = $this->userId('admin');

        $page = $admin->get('/?page=activity');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('id="activity-user-filter"'), 'The multiselect card renders on the activity page.');
        $this->assertTrue($page->contains('name="users[]"'), 'The multiselect submits the users[] filter.');
        $this->assertTrue($page->contains('id="filter-activity-users"'), 'The multiselect carries its label target.');
        $this->assertTrue($page->contains('<option value="' . $adminId . '" selected'), 'The default view (own log) marks the signed-in admin selected.');
        $this->assertTrue($page->contains('>Erin</option>'), 'Every account renders as an option.');
        $this->assertTrue($page->contains('>Frank</option>'), 'The second account renders as an option too.');
        $this->assertTrue($page->contains('Hold Ctrl/Cmd'), 'The form explains the multi-pick.');
    }

    public function test_an_administrator_picks_several_users_and_sees_only_their_rows(): void
    {
        $admin = $this->adminSession();
        $erin = $this->createRegularUser($admin, 'erin');
        $frank = $this->createRegularUser($admin, 'frank');
        $gina = $this->createRegularUser($admin, 'gina');
        $this->leaveRequest($erin, 'erin-needle');
        $this->leaveRequest($frank, 'frank-needle');
        $this->leaveRequest($gina, 'gina-needle');
        $this->leaveRequest($admin, 'admin-needle');

        $page = $admin->get('/?page=activity&users[]=' . $this->userId('erin') . '&users[]=' . $this->userId('frank'));
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('seed=erin-needle'), 'Erin\'s requests render in the combined list.');
        $this->assertTrue($page->contains('seed=frank-needle'), 'Frank\'s requests render in the combined list.');
        $this->assertFalse($page->contains('seed=gina-needle'), 'A third user\'s requests stay out.');
        $this->assertFalse($page->contains('seed=admin-needle'), 'The admin\'s own requests stay out when they are not picked.');
        $this->assertTrue($page->contains('Erin and Frank'), 'The header names the picked accounts.');
        $this->assertTrue($page->contains('these accounts'), 'The multi-selection wording is used.');
        $this->assertFalse($page->contains('viewed as an administrator'), 'The single-view suffix does not leak into the multi wording.');

        // The multiselect keeps the picked pair selected for the next round.
        $this->assertTrue($page->contains('<option value="' . $this->userId('erin') . '" selected'), 'Erin stays selected.');
        $this->assertTrue($page->contains('<option value="' . $this->userId('frank') . '" selected'), 'Frank stays selected.');
    }

    public function test_a_regular_user_gets_no_multiselect_and_cannot_pick_others(): void
    {
        $admin = $this->adminSession();
        $erin = $this->createRegularUser($admin, 'erin');
        $this->leaveRequest($erin, 'erin-needle');
        $this->leaveRequest($admin, 'admin-needle');
        $adminId = $this->userId('admin');

        $page = $erin->get('/?page=activity');
        $this->assertSame(200, $page->status);
        $this->assertFalse($page->contains('name="users[]"'), 'No multiselect renders for a regular user.');
        $this->assertFalse($page->contains('filter-activity-users'), 'No filter control renders for a regular user.');
        $this->assertTrue($page->contains('seed=erin-needle'), 'Erin still sees her own log.');

        // A forged users[] with the admin's id is ignored, not honoured.
        $forged = $erin->get('/?page=activity&users[]=' . $adminId);
        $this->assertSame(200, $forged->status);
        $this->assertTrue($forged->contains('seed=erin-needle'), 'The forged request still shows Erin\'s own log.');
        $this->assertFalse($forged->contains('seed=admin-needle'), 'The admin\'s requests never render for a non-admin.');
        $this->assertFalse($forged->contains('these accounts'), 'The multi-selection wording never renders for a non-admin.');
    }

    public function test_the_legacy_single_user_link_still_opens_that_users_log(): void
    {
        $admin = $this->adminSession();
        $erin = $this->createRegularUser($admin, 'erin');
        $gina = $this->createRegularUser($admin, 'gina');
        $this->leaveRequest($erin, 'erin-needle');
        $this->leaveRequest($gina, 'gina-needle');
        $erinId = $this->userId('erin');

        $page = $admin->get('/?page=activity&user=' . $erinId);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('seed=erin-needle'), 'The Users-page deep link still opens Erin\'s log.');
        $this->assertTrue($page->contains('viewed as an administrator'), 'The single-view wording stays for the legacy link.');
        $this->assertTrue($page->contains('<option value="' . $erinId . '" selected'), 'The multiselect shows the deep-linked user as the current selection.');

        // users[] wins over the legacy ?user= when both arrive: it is what the
        // new control itself submits.
        $both = $admin->get('/?page=activity&user=' . $this->userId('gina') . '&users[]=' . $erinId);
        $this->assertTrue($both->contains('seed=erin-needle'), 'The users[] selection wins over the legacy user=.');
        $this->assertFalse($both->contains('seed=gina-needle'), 'The legacy user= account is not merged in.');
    }

    public function test_the_pagination_links_carry_the_user_selection(): void
    {
        $admin = $this->adminSession();
        $erin = $this->createRegularUser($admin, 'erin');
        $erinId = $this->userId('erin');

        // 25 rows for Erin: one full page (20) plus five, so page 2 exists.
        $ins = TestServer::pdo()->prepare('INSERT INTO activities(user_id,method,url,posted,created_at) VALUES(?,?,?,NULL,?)');
        for ($i = 1; $i <= 25; $i++) {
            $ins->execute([$erinId, 'GET', '/?page=tasks&seed=pick-page-row-' . $i, time()]);
        }

        $page = $admin->get('/?page=activity&users[]=' . $erinId . '&p=2');
        $this->assertSame(200, $page->status);
        // The request's own activity row lands newest of all, so the inserted
        // 25 rows start on page 1 and the oldest five sit on page 2.
        $this->assertTrue($page->contains('seed=pick-page-row-2'), 'Page 2 shows the older half of Erin\'s rows.');
        $this->assertFalse($page->contains('seed=pick-page-row-25"'), 'The newest rows stay on page 1.');
        $this->assertTrue(
            $page->contains('users%5B0%5D=' . $erinId),
            'The pagination links carry the users[] selection.'
        );
        $this->assertTrue($page->contains('p=1'), 'The pagination links point back to the other pages.');
    }

    public function test_unknown_ids_and_an_empty_selection_fall_back_to_the_own_log(): void
    {
        $admin = $this->adminSession();
        $erin = $this->createRegularUser($admin, 'erin');
        $this->leaveRequest($erin, 'erin-needle');
        $this->leaveRequest($admin, 'admin-needle');

        // Only unknown ids: the own log, the pre-#234 default.
        $junk = $admin->get('/?page=activity&users[]=999999&users[]=abc');
        $this->assertSame(200, $junk->status);
        $this->assertTrue($junk->contains('seed=admin-needle'), 'A selection of unknown ids falls back to the own log.');
        $this->assertFalse($junk->contains('seed=erin-needle'), 'No other user\'s rows leak through unknown ids.');

        // A valid id next to the junk is still honoured.
        $mixed = $admin->get('/?page=activity&users[]=999999&users[]=' . $this->userId('erin'));
        $this->assertTrue($mixed->contains('seed=erin-needle'), 'The valid id survives the junk next to it.');

        // A scalar users= normalizes to one entry - the same legacy-link
        // contract the tasks page's assignee= filter follows - and shows the
        // picked user's rows.
        $scalar = $admin->get('/?page=activity&users=' . $this->userId('erin'));
        $this->assertTrue($scalar->contains('seed=erin-needle'), 'A scalar users= behaves like one users[] entry.');

        // An empty selection means "my own activity" - the pre-#234 default.
        $empty = $admin->get('/?page=activity');
        $this->assertTrue($empty->contains('seed=admin-needle'), 'The empty selection keeps the own-log default.');
    }
}
