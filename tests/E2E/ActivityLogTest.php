<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #185 - the activity log.
 *
 * Every authenticated request lands as one activities row (method, URL and the
 * POST payload with the secret fields stripped), the activity page lists it
 * newest first with real pagination (own log for every user, any user's log for
 * an administrator through ?user=N), the Users page gains the "Latest activity"
 * column linking to that user's log, the Administration page stores the
 * retention (default 1 day, cleared = forever) and the cron call purges the
 * rows that outlived it.
 */
final class ActivityLogTest extends E2eTestCase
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

    public function test_every_authenticated_request_is_logged_with_its_redacted_post_data(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Logged task creation');

        // The POST that created the task is logged as one row with its payload...
        $row = TestServer::pdo()->query("SELECT method, url, posted FROM activities ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row, 'The task creation must have landed in the activity log.');
        $this->assertSame('POST', $row['method']);
        $this->assertStringContainsString('page=new', (string)$row['url'], 'The logged URL carries the request path and query.');
        $posted = (string)$row['posted'];
        $this->assertStringContainsString('Logged task creation', $posted, 'The non-secret form fields are stored.');
        $this->assertStringNotContainsString('AdminPass1234', $posted, 'A password never reaches the activity log.');
        $this->assertStringNotContainsString('csrf', $posted, 'The CSRF token never reaches the activity log.');

        // ...and a plain GET is logged too.
        $countBefore = (int)TestServer::pdo()->query('SELECT COUNT(*) FROM activities')->fetchColumn();
        $admin->get('/?page=tasks');
        $countAfter = (int)TestServer::pdo()->query('SELECT COUNT(*) FROM activities')->fetchColumn();
        $this->assertSame($countBefore + 1, $countAfter, 'A signed-in GET request must land in the log too.');
        $row = TestServer::pdo()->query("SELECT method, url FROM activities ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('GET', $row['method']);
        $this->assertStringContainsString('page=tasks', (string)$row['url']);
        $this->assertNull(TestServer::pdo()->query("SELECT posted FROM activities ORDER BY id DESC LIMIT 1")->fetchColumn(), 'A GET logs no POST payload.');
    }

    public function test_nested_form_fields_are_flattened_and_never_break_the_redirect(): void
    {
        // The round-1 regression (released with the WIP, 7 suites red): the
        // payload flattener cast nested arrays with strval(), so every form
        // posting nested fields - the activity settings' levels[minutes][]
        // among them - spammed "Array to string conversion" warnings into the
        // response before the redirect header. The post/redirect/get chain
        // broke (200 + "headers already sent" instead of 302) and the stored
        // payload carried literal "Array" strings.
        $admin = $this->adminSession();
        $response = $admin->post('/?page=activity_settings', [
            'action' => 'save_activity_levels',
            'levels' => [
                'minutes' => ['30', '120', '', '', ''],
                'style' => ['color:green', 'color:yellow', '', '', ''],
                'character' => ['', '', '', '', ''],
                'filled' => ['0', '1', '0', '0', '0'],
                'password' => 'nested-secret-value',   // a buried credential field
            ],
        ]);
        $this->assertSame(302, $response->status, 'A nested-array POST must keep its post/redirect/get redirect - no warning may render before the header.');
        $this->assertStringNotContainsString('Array to string conversion', (string)$response->body, 'No array-to-string warning may reach the response body.');

        $posted = (string)TestServer::pdo()->query("SELECT posted FROM activities WHERE url LIKE '%activity_settings%' AND method='POST' ORDER BY id DESC LIMIT 1")->fetchColumn();
        $this->assertStringNotContainsString('"Array"', $posted, 'A nested array is flattened per leaf, never stored as a PHP Array cast.');
        $this->assertStringContainsString('"levels.minutes.0":"30"', $posted, 'The nested leaves store under their dotted paths.');
        $this->assertStringContainsString('"levels.filled.1":"1"', $posted, 'The indexed filled leaves store too.');
        $this->assertStringContainsString('save_activity_levels', $posted, 'The scalar top-level fields keep their plain names.');
        $this->assertStringNotContainsString('nested-secret-value', $posted, 'A credential buried two levels deep never reaches the log.');
        $this->assertStringNotContainsString('levels.password', $posted, 'The buried credential field is not even named.');
    }

    public function test_the_activity_page_shows_your_own_log_newest_first(): void
    {
        $admin = $this->adminSession();
        $admin->get('/?page=tasks');
        $admin->get('/?page=documents');

        $page = $admin->get('/?page=activity');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('logged request'), 'The page renders with its counter.');
        // The row text renders the logged URI with its leading slash, which the
        // navbar's hrefs never carry - so the slash-prefixed needles only match
        // the log rows themselves.
        $this->assertTrue($page->contains('/?page=documents'), 'The newest request is on top.');
        $this->assertTrue($page->contains('/?page=tasks'), 'The older request is below.');
        $this->assertGreaterThan(
            strpos((string)$page->body, '/?page=documents'),
            strpos((string)$page->body, '/?page=tasks'),
            'The rows must render newest first.'
        );
    }

    public function test_a_regular_user_cannot_open_another_users_activity_log(): void
    {
        $admin = $this->adminSession();
        $admin->get('/?page=tasks');   // a request of the admin's to look for
        $erin = $this->createRegularUser($admin, 'erin');
        $erin->get('/?page=documents');   // erin's own newest request

        // Erin asks for the admin's log by id: the forged ?user= is ignored...
        $page = $erin->get('/?page=activity&user=1');
        $this->assertSame(200, $page->status);
        $adminId = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='admin'")->fetchColumn();
        if ($adminId !== 1) {
            $page = $erin->get('/?page=activity&user=' . $adminId);
        }
        $this->assertTrue($page->contains('/?page=documents'), 'Erin sees her own newest request.');
        $this->assertFalse($page->contains('/?page=tasks'), 'The admin\'s requests never render for a non-admin.');

        // ...while the administrator opens exactly the requested user's log.
        $erinId = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='erin'")->fetchColumn();
        $adminView = $admin->get('/?page=activity&user=' . $erinId);
        $this->assertTrue($adminView->contains('page=documents'), 'The admin sees Erin\'s requests through ?user=N.');
        $this->assertTrue($adminView->contains('viewed as an administrator'), 'The admin view says whose log it is.');
    }

    public function test_the_users_page_links_each_users_latest_activity(): void
    {
        $admin = $this->adminSession();
        $frank = $this->createRegularUser($admin, 'frank');
        $frank->get('/?page=documents');   // frank's latest logged request

        $page = $admin->get('/?page=users');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('>Latest activity</th>'), 'The Users page renders the new column.');
        $frankId = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='frank'")->fetchColumn();
        $this->assertTrue(
            $page->contains('href="?page=activity&user=' . $frankId . '"'),
            'The latest-activity cell links to that user\'s activity page.'
        );
        $this->assertTrue($page->contains('page=documents'), 'The cell shows the latest logged URL.');
    }

    public function test_the_retention_setting_and_the_cron_purge_work_together(): void
    {
        $admin = $this->adminSession();
        $pdo = TestServer::pdo();

        // Two rows from 3 days ago (expired at the 1-day default) and one fresh.
        // Note: when the suite drives ?page=cronjob through an admin session the
        // call logs its own row too (a real cron carries no session and logs
        // nothing), so the assertions below always count specific rows, never
        // the whole table.
        $old = time() - 3 * 86400;
        $ins = $pdo->prepare('INSERT INTO activities(user_id,method,url,posted,created_at) VALUES(1,?,?,NULL,?)');
        $ins->execute(['GET', '/?page=tasks&seed=old1', $old]);
        $ins->execute(['GET', '/?page=tasks&seed=old2', $old]);
        $ins->execute(['GET', '/?page=tasks&seed=fresh', time()]);

        // The untouched default is the report's 1 day: the cron call purges
        // exactly the two expired rows and keeps the fresh one.
        $cron = $admin->get('/?page=cronjob&token=tb-e2e-cron-token');
        $this->assertSame(200, $cron->status);
        $this->assertTrue($cron->contains('expired rows purged'), 'The cron reports the purge.');
        $this->assertSame('0', (string)$pdo->query("SELECT COUNT(*) FROM activities WHERE url LIKE '%seed=old1%'")->fetchColumn(), 'The first expired row is gone.');
        $this->assertSame('0', (string)$pdo->query("SELECT COUNT(*) FROM activities WHERE url LIKE '%seed=old2%'")->fetchColumn(), 'The second expired row is gone.');
        $this->assertSame('1', (string)$pdo->query("SELECT COUNT(*) FROM activities WHERE url LIKE '%seed=fresh%'")->fetchColumn(), 'The fresh row survives the default retention.');

        // The Settings page stores the retention (#211: the card moved
        // from the Administration hub); the form shows the stored value back.
        $adminPage = $admin->get('/?page=settings');
        $this->assertTrue($adminPage->contains('Activity log retention'), 'The Settings page carries the retention card.');
        $response = $admin->post('/?page=settings', ['action' => 'save_activity_retention', 'activity_retention_days' => '30']);
        $this->assertSame(302, $response->status);
        $this->assertSame('30', (string)$pdo->query("SELECT value FROM app_settings WHERE name='activity_retention_days'")->fetchColumn());
        $adminPage = $admin->get('/?page=settings');
        $this->assertTrue($adminPage->contains('value="30"'), 'The form renders the stored retention back.');

        // A 30-day retention keeps a 3-day-old row through the next cron call.
        $ins->execute(['GET', '/?page=tasks&seed=three-days', time() - 3 * 86400]);
        $cron = $admin->get('/?page=cronjob&token=tb-e2e-cron-token');
        $this->assertTrue($cron->contains('nothing to purge'), 'The 30-day retention keeps the 3-day-old row.');
        $this->assertSame('1', (string)$pdo->query("SELECT COUNT(*) FROM activities WHERE url LIKE '%seed=three-days%'")->fetchColumn());

        // Clearing the field stores the forever marker: nothing ever purges.
        $response = $admin->post('/?page=settings', ['action' => 'save_activity_retention', 'activity_retention_days' => '']);
        $this->assertSame(302, $response->status);
        $this->assertSame('', (string)$pdo->query("SELECT value FROM app_settings WHERE name='activity_retention_days'")->fetchColumn());
        $ins->execute(['GET', '/?page=tasks&seed=ancient', time() - 400 * 86400]);
        $cron = $admin->get('/?page=cronjob&token=tb-e2e-cron-token');
        $this->assertTrue($cron->contains('nothing to purge'), 'The forever setting purges nothing.');
        $this->assertSame('1', (string)$pdo->query("SELECT COUNT(*) FROM activities WHERE url LIKE '%seed=ancient%'")->fetchColumn());

        // An out-of-range value is rejected with nothing stored.
        $response = $admin->post('/?page=settings', ['action' => 'save_activity_retention', 'activity_retention_days' => '9999']);
        $this->assertSame(200, $response->status);
        $this->assertTrue($response->contains('between 1 and 3650'), 'The guard rejects the out-of-range retention.');
        $this->assertSame('', (string)$pdo->query("SELECT value FROM app_settings WHERE name='activity_retention_days'")->fetchColumn(), 'The rejected save must not touch the stored value.');
    }

    public function test_deleting_a_user_keeps_their_activity_rows(): void
    {
        $admin = $this->adminSession();
        $gina = $this->createRegularUser($admin, 'gina');
        $gina->get('/?page=documents');
        $this->assertSame('1', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM activities a JOIN users u ON u.id=a.user_id WHERE u.username='gina'")->fetchColumn());

        $ginaId = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='gina'")->fetchColumn();
        $response = $admin->post('/?page=users', ['action' => 'delete_user', 'id' => (string)$ginaId]);
        $this->assertSame(302, $response->status);

        $this->assertSame('0', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM users WHERE username='gina'")->fetchColumn(), 'The user is gone.');
        $this->assertSame('1', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM activities WHERE user_id IS NULL AND url LIKE \'%page=documents%\'')->fetchColumn(), 'The log rows survive with the user side cleared.');
    }
}
