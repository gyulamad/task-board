<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #235 - the activity URL exclude list.
 *
 * The Settings page carries a per-user rule list (Exact or Regex rules, an
 * "Add new rule" form, rows that are editable, deletable by the Delete box or
 * by clearing the pattern - the #34 unused-slot convention). A request whose
 * URL matches a rule is never written to the activities table, so the periodic
 * badge poller (?page=badges) and other background noise stop flooding the
 * Activities page at the source; the SQL of every other list stays untouched.
 * Rules ride the #66 user_preferences discipline: re-validated on read, so a
 * stale or crafted stored value falls back to an empty list.
 */
final class ActivityUrlExcludeTest extends E2eTestCase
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

    /** Counts the activities rows whose URL contains the needle. */
    private function activityRowCount(string $needle): int
    {
        $st = TestServer::pdo()->prepare("SELECT COUNT(*) FROM activities WHERE url LIKE ?");
        $st->execute(['%' . $needle . '%']);
        return (int)$st->fetchColumn();
    }

    public function test_the_settings_page_renders_the_exclude_list_card(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=settings');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('Activity URL exclude list'), 'The exclude list card renders on the Settings page.');
        $this->assertTrue($page->contains('Add new rule'), 'The add form carries its button.');
        $this->assertTrue($page->contains('No rules yet'), 'The empty state names the default behaviour.');
        // The #34/#110 discipline: the card rides the same page the other
        // preferences live on, without disturbing them.
        $this->assertTrue($page->contains('id="timezone-select"'), 'The timezone preference still renders.');
    }

    public function test_an_exact_rule_stops_logging_that_url(): void
    {
        $admin = $this->adminSession();
        // Note: no badge poll happens before the rule - the unfiltered
        // logging baseline is pinned by ActivityLogTest (#185) and by the
        // non-matching-URL assertions below, and a pre-rule badge row would
        // legitimately render on the Activities page (rules apply from the
        // moment they are saved, rows logged earlier age out by retention).

        // The add form stores the rule immediately and redirects (PRG).
        $response = $admin->post('/?page=settings', [
            'action' => 'add_activity_exclude',
            'new_type' => 'exact',
            'new_pattern' => '/?page=badges',
        ]);
        $this->assertSame(302, $response->status, 'The add must keep its post/redirect/get redirect.');

        // The rule renders back on the settings page, editable.
        $page = $admin->get('/?page=settings');
        $this->assertTrue($page->contains('value="/?page=badges"'), 'The rule pattern renders back into the list.');
        $this->assertTrue($page->contains('name="excludes[type][]"'), 'The rule row carries its type selector.');

        // The excluded request is never written: the poller tick dies here.
        $before = $this->activityRowCount('/?page=badges');
        $admin->get('/?page=badges');
        $admin->get('/?page=badges');
        $this->assertSame($before, $this->activityRowCount('/?page=badges'), 'A URL matching an exact rule must not be logged.');

        // A non-matching request still logs (the guard is not a blanket off).
        $tasksBefore = $this->activityRowCount('/?page=tasks');
        $admin->get('/?page=tasks');
        $this->assertSame($tasksBefore + 1, $this->activityRowCount('/?page=tasks'), 'A URL that matches no rule must still be logged.');

        // And the Activities page itself: no row renders the excluded URL.
        // (The needle pins the row's URL cell - the rule-defining POST's own
        // redacted payload legitimately shows the pattern string inside its
        // posted field, that row is a real visit to the settings page.)
        $activity = $admin->get('/?page=activity');
        $this->assertSame(200, $activity->status);
        $this->assertFalse($activity->contains('>/?page=badges</div>'), 'The excluded URL never reaches the Activities page as a logged row.');
        $this->assertTrue($activity->contains('>/?page=tasks</div>'), 'The regular requests still render there.');
    }

    public function test_a_regex_rule_matches_anywhere_in_the_url(): void
    {
        $admin = $this->adminSession();
        $response = $admin->post('/?page=settings', [
            'action' => 'add_activity_exclude',
            'new_type' => 'regex',
            'new_pattern' => 'page=badges',
        ]);
        $this->assertSame(302, $response->status);

        // The bare poll and a poll with extra query both match the unanchored
        // search; a real page does not.
        $before = $this->activityRowCount('page=badges');
        $admin->get('/?page=badges');
        $admin->get('/?page=badges&via=nav');
        $this->assertSame($before, $this->activityRowCount('page=badges'), 'A regex rule matches anywhere in the URL.');

        $tasksBefore = $this->activityRowCount('/?page=tasks');
        $admin->get('/?page=tasks');
        $this->assertSame($tasksBefore + 1, $this->activityRowCount('/?page=tasks'), 'Non-matching URLs are unaffected.');
    }

    public function test_an_exact_rule_never_matches_a_different_query(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=settings', [
            'action' => 'add_activity_exclude',
            'new_type' => 'exact',
            'new_pattern' => '/?page=badges',
        ]);

        // The exact rule is byte-equality on the stored URI: the same page
        // with one more query parameter is a different URL and still logs.
        $before = $this->activityRowCount('page=badges');
        $admin->get('/?page=badges&extra=1');
        $this->assertSame($before + 1, $this->activityRowCount('page=badges'), 'An exact rule must not swallow URLs it does not equal.');
    }

    public function test_rules_are_editable_through_the_list_form(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=settings', [
            'action' => 'add_activity_exclude',
            'new_type' => 'exact',
            'new_pattern' => '/?page=old-noise',
        ]);

        // Edit the stored row in place: new pattern and a type flip to regex.
        $response = $admin->post('/?page=settings', [
            'action' => 'save_activity_excludes',
            'excludes' => [
                'type' => ['regex'],
                'pattern' => ['page=old-noise'],
            ],
        ]);
        $this->assertSame(302, $response->status, 'The save must keep its post/redirect/get redirect.');
        $this->assertTrue($admin->get('/?page=settings')->contains('value="page=old-noise"'), 'The edited pattern renders back.');

        // The edited rule behaves like its new type: unanchored regex match.
        $before = $this->activityRowCount('page=old-noise');
        $admin->get('/?page=old-noise&deep=1');
        $this->assertSame($before, $this->activityRowCount('page=old-noise'), 'The edited regex rule matches with its new semantics.');
    }

    public function test_the_delete_box_and_the_cleared_pattern_both_remove_rules(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=settings', [
            'action' => 'add_activity_exclude',
            'new_type' => 'exact',
            'new_pattern' => '/?page=badges',
        ]);
        $admin->post('/?page=settings', [
            'action' => 'add_activity_exclude',
            'new_type' => 'exact',
            'new_pattern' => '/?page=metrics',
        ]);

        // Tick the Delete box of row 0 and save: that rule is gone, the other
        // survives, and logging for the deleted rule resumes.
        $response = $admin->post('/?page=settings', [
            'action' => 'save_activity_excludes',
            'excludes' => [
                'type' => ['exact', 'exact'],
                'pattern' => ['/?page=badges', '/?page=metrics'],
            ],
            'exclude_delete' => ['0'],
        ]);
        $this->assertSame(302, $response->status);
        $page = $admin->get('/?page=settings');
        $this->assertFalse($page->contains('value="/?page=badges"'), 'The delete-ticked rule is removed from the list.');
        $this->assertTrue($page->contains('value="/?page=metrics"'), 'The other rule survives.');

        $before = $this->activityRowCount('/?page=badges');
        $admin->get('/?page=badges');
        $this->assertSame($before + 1, $this->activityRowCount('/?page=badges'), 'Deleting the rule resumes logging for its URL.');
        $before = $this->activityRowCount('/?page=metrics');
        $admin->get('/?page=metrics');
        $this->assertSame($before, $this->activityRowCount('/?page=metrics'), 'The surviving rule still excludes its URL.');

        // The #34 unused-slot convention: saving the row with a cleared
        // pattern drops it too.
        $response = $admin->post('/?page=settings', [
            'action' => 'save_activity_excludes',
            'excludes' => [
                'type' => ['exact'],
                'pattern' => [''],
            ],
        ]);
        $this->assertSame(302, $response->status);
        $this->assertTrue($admin->get('/?page=settings')->contains('No rules yet'), 'A fully cleared list renders its empty state again.');
        $before = $this->activityRowCount('/?page=metrics');
        $admin->get('/?page=metrics');
        $this->assertSame($before + 1, $this->activityRowCount('/?page=metrics'), 'The cleared rule no longer excludes its URL.');
    }

    public function test_an_invalid_regex_is_rejected_and_nothing_is_stored(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=settings', [
            'action' => 'add_activity_exclude',
            'new_type' => 'exact',
            'new_pattern' => '/?page=badges',
        ]);

        // An uncompilable regex is refused with the validator's message and
        // the stored list stays exactly as it was.
        $response = $admin->post('/?page=settings', [
            'action' => 'add_activity_exclude',
            'new_type' => 'regex',
            'new_pattern' => 'page=badges(',
        ]);
        $this->assertSame(200, $response->status, 'A rejected add must not redirect.');
        $this->assertTrue($response->contains('not a valid regular expression'), 'The validator names the broken regex.');

        $page = $admin->get('/?page=settings');
        $this->assertTrue($page->contains('value="/?page=badges"'), 'The previous rule is untouched.');
        $this->assertFalse($page->contains('value="page=badges("'), 'The rejected rule never reaches the list.');
    }

    public function test_an_empty_add_is_refused(): void
    {
        $admin = $this->adminSession();
        $response = $admin->post('/?page=settings', [
            'action' => 'add_activity_exclude',
            'new_type' => 'exact',
            'new_pattern' => '   ',
        ]);
        $this->assertSame(200, $response->status, 'An empty pattern must not redirect.');
        $this->assertTrue($response->contains('Enter the URL or pattern'), 'The guard asks for a pattern.');
        $this->assertTrue($admin->get('/?page=settings')->contains('No rules yet'), 'Nothing was stored.');
    }

    public function test_the_exclude_list_is_per_user(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=settings', [
            'action' => 'add_activity_exclude',
            'new_type' => 'exact',
            'new_pattern' => '/?page=badges',
        ]);

        // The admin's own poll is silenced...
        $before = $this->activityRowCount('/?page=badges');
        $admin->get('/?page=badges');
        $this->assertSame($before, $this->activityRowCount('/?page=badges'), 'The admin\'s excluded URL is not logged.');

        // ...while another user without rules still logs theirs: the rules
        // are a personal preference, not a board-wide silencer.
        $erin = $this->createRegularUser($admin, 'exerin');
        $erinBefore = $this->activityRowCount('/?page=badges');
        $erin->get('/?page=badges');
        $this->assertSame($erinBefore + 1, $this->activityRowCount('/?page=badges'), 'Another user\'s request must still be logged.');
    }

    public function test_a_crafted_stored_value_falls_back_to_an_empty_list(): void
    {
        $admin = $this->adminSession();
        $adminId = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='admin'")->fetchColumn();

        // The #66 re-validate-on-read discipline: a hand-crafted preference
        // value must degrade to "no rules", never break the logging path.
        $st = TestServer::pdo()->prepare('UPDATE user_preferences SET pref_value = ? WHERE user_id = ? AND pref_key = ?');
        $st->execute(['not-json-at-all', $adminId, 'activity_url_excludes']);
        $before = $this->activityRowCount('/?page=craft');
        $admin->get('/?page=craft');
        $this->assertSame($before + 1, $this->activityRowCount('/?page=craft'), 'A corrupt stored list must not silence logging.');

        $st->execute(['[{"type":"weird","pattern":"x"},{"type":"exact"}]', $adminId, 'activity_url_excludes']);
        $before = $this->activityRowCount('/?page=craft2');
        $admin->get('/?page=craft2');
        $this->assertSame($before + 1, $this->activityRowCount('/?page=craft2'), 'Rows with unknown types or missing patterns are dropped on read.');
    }

    public function test_anonymous_traffic_still_logs_nothing(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=settings', [
            'action' => 'add_activity_exclude',
            'new_type' => 'exact',
            'new_pattern' => '/?page=badges',
        ]);
        // The anonymous session logs nothing either way (#185 baseline).
        $anonymous = new AppSession();
        $before = $this->activityRowCount('/?page=badges');
        $anonymous->get('/?page=badges');
        $this->assertSame($before, $this->activityRowCount('/?page=badges'), 'Anonymous requests stay unlogged with rules present.');
    }
}
