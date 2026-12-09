<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #69: the poll controller route (?page=messenger_poll), end to end on
 * the DEPLOYED application tree - the connector E2E pattern. The unit side
 * pins the walk in depth against fake adapters over SQLite; this side pins
 * what the deployment itself serves:
 *
 * - the temp deployment carries src/connector_poll.php next to the pipeline
 *   chain the route loads on the first authorized call, and the updater
 *   allowlist names it (the #60 rule: an update that skips it ships a board
 *   whose connector stops moving),
 * - the route needs no board session and answers the token-protected
 *   contract of v4 section 10/section 11: a missing or wrong token answers
 *   HTTP 403 and stores nothing, the right token answers the plain-text
 *   report and stamps the per-account state (last_poll_at, the #70 connect
 *   pair) - a real adapter over a refused socket fails fast, no network,
 * - the credential-byte scrub (section 10) holds on the cron output: the
 *   report names the failure, never the password,
 * - GET is the only request shape, enforced by the route itself: a signed-in
 *   POST with a valid CSRF field and an action field falls through the
 *   dispatcher and dies at the route's own plain-text Forbidden. guard; a
 *   CSRF-less POST dies earlier at the app-wide verify_csrf() gate - both
 *   pinned (the UAT round-2 finding),
 * - the telegram poll_interval gap is enforced on the deployed walk too.
 */
final class ConnectorPollTest extends E2eTestCase
{
    private const TOKEN = 'tb-e2e-poll-token';

    /** An enabled email account pointed at a refused socket - connect()
     * fails fast with a real adapter, no network and no mock. */
    private function seedAccount(string $name = 'bugs@example.com', string $adapter = 'email', string $credentials = '{"imap_host":"127.0.0.1","imap_port":1,"imap_user":"bugs@example.com","imap_password":"s3cret-hunter2"}'): int
    {
        TestServer::pdo()->prepare('INSERT INTO messenger_accounts(name,adapter,enabled,credentials,created_at,updated_at) VALUES(?,?,?,?,?,?)')
            ->execute([$name, $adapter, 1, $credentials, 0, 0]);
        return (int)TestServer::pdo()->query('SELECT id FROM messenger_accounts WHERE name=' . TestServer::pdo()->quote($name))->fetchColumn();
    }

    private function anonGet(string $query): \TaskBoard\Tests\Support\HttpResponse
    {
        // A session that never signed in: the route must answer without one.
        return (new AppSession())->get('/?' . $query);
    }

    public function test_the_deployment_carries_the_poll_controller_and_the_allowlist_names_it(): void
    {
        $deployed = TestServer::docRoot() . '/src/connector_poll.php';
        $this->assertFileExists($deployed, 'the temp deployment ships the poll module next to its chain');
        $this->assertSame(
            file_get_contents(dirname(__DIR__, 2) . '/src/connector_poll.php'),
            file_get_contents($deployed),
            'the deployed copy is the repository copy, byte for byte'
        );
        $updater = file_get_contents(TestServer::docRoot() . '/updater.php');
        $this->assertTrue(str_contains($updater, "'src/connector_poll.php'"), 'the #60 rule: the allowlist carries the new connector file');
    }

    public function test_a_missing_or_wrong_token_is_refused_and_stores_nothing(): void
    {
        $accountId = $this->seedAccount();
        $missing = $this->anonGet('page=messenger_poll');
        $this->assertSame(403, $missing->status, 'no token, no poll (v4 section 10)');
        $this->assertTrue($missing->contains('Forbidden.'), 'the refusal is plain text, no board HTML');

        $wrong = $this->anonGet('page=messenger_poll&token=not-the-token');
        $this->assertSame(403, $wrong->status, 'a wrong token is refused the same way');

        // Both POST shapes are refused, each at its own gate (the UAT round
        // 2 finding): a CSRF-less POST dies at the app-wide verify_csrf()
        // gate before routing, and a signed-in POST with a valid CSRF field
        // plus an action field falls through the dispatcher with the token
        // in the query - the route's own GET-only guard answers the
        // plain-text Forbidden. before any token check.
        $csrfPost = (new AppSession())->post('/?page=messenger_poll&token=' . self::TOKEN, ['action' => 'tb_none']);
        $this->assertSame(403, $csrfPost->status, 'the signed-in POST shape is refused by the route GET-only guard');
        $this->assertTrue($csrfPost->contains('Forbidden.'), 'the route refusal is the plain-text poll answer, not a board page');
        $barePost = (new AppSession())->postWithoutCsrf('/?page=messenger_poll', ['token' => self::TOKEN]);
        $this->assertSame(403, $barePost->status, 'the CSRF-less POST dies at the app-wide verify_csrf gate before routing');
        $this->assertTrue($barePost->contains('Invalid CSRF token.'), 'the CSRF gate answers before the route sees the request');

        $row = TestServer::pdo()->query('SELECT last_poll_at, last_connect_at, last_connect_ok FROM messenger_accounts WHERE id=' . $accountId)->fetch();
        $this->assertNull($row['last_poll_at'], 'a refused call polls nothing');
        $this->assertNull($row['last_connect_at'], 'a refused call connects nowhere');
        $this->assertNull($row['last_connect_ok']);
    }

    public function test_the_right_token_answers_the_plain_text_report_without_a_session(): void
    {
        $accountId = $this->seedAccount();
        $report = $this->anonGet('page=messenger_poll&token=' . self::TOKEN);

        $this->assertSame(200, $report->status, 'the authorized cron call polls');
        $body = $report->body;
        $this->assertTrue(str_starts_with(trim($body), 'Connector poll:'), 'the answer is the plain-text report, not a board page');
        $this->assertTrue($report->contains('Account bugs@example.com: connect failed'), 'the refused socket is reported per account');
        $this->assertFalse($report->contains('s3cret-hunter2'), 'section 10: the report names the failure, never the password (the scrub pins byte-level in the unit suite)');
        $this->assertTrue($report->contains('Summary: tickets created 0, replies sent 0, result notices 0, errors 1.'), 'the summary line closes the report');

        $row = TestServer::pdo()->query('SELECT last_poll_at, last_connect_ok FROM messenger_accounts WHERE id=' . $accountId)->fetch();
        $this->assertGreaterThan(0, (int)$row['last_poll_at'], 'the attempt is stamped');
        $this->assertSame(0, (int)$row['last_connect_ok'], 'the connect failure is recorded on the account');
    }

    public function test_the_poll_interval_gap_holds_on_the_deployed_walk(): void
    {
        $this->seedAccount('@ExampleBugBot', 'telegram', '{"bot_token":"t1","poll_interval":300}');
        TestServer::pdo()->exec('UPDATE messenger_accounts SET last_poll_at=' . (time() - 10) . " WHERE name='@ExampleBugBot'");
        $storedBefore = (int)TestServer::pdo()->query("SELECT last_poll_at FROM messenger_accounts WHERE name='@ExampleBugBot'")->fetchColumn();

        $report = $this->anonGet('page=messenger_poll&token=' . self::TOKEN);
        $this->assertSame(200, $report->status);
        $this->assertTrue($report->contains('Account @ExampleBugBot: skipped - poll_interval (300s) not elapsed'), 'the gap is enforced on the deployed walk');

        $storedAfter = (int)TestServer::pdo()->query("SELECT last_poll_at FROM messenger_accounts WHERE name='@ExampleBugBot'")->fetchColumn();
        $this->assertSame($storedBefore, $storedAfter, 'a skipped account keeps its stamp - no poll happened');
    }

    public function test_an_empty_config_token_keeps_the_endpoint_switched_off(): void
    {
        // The config.php comment's own rule: an empty token means every
        // request is refused - even one that sends an empty token back.
        $this->seedAccount();
        $configFile = TestServer::docRoot() . '/config.php';
        $original = (string)file_get_contents($configFile);
        // The strip tolerates both harness config writers (the compact SQLite
        // one-liner and the spaced MySQL template, #157): the pin is the
        // token's PRESENCE, not one file's arrow style.
        $stripped = (string)preg_replace("/'connector_poll_token'\s*=>\s*'.*?'/", "'connector_poll_token'=>''", $original, 1);
        $this->assertNotSame($original, $stripped, 'the test config carries the token this test strips');
        file_put_contents($configFile, $stripped);
        try {
            $empty = $this->anonGet('page=messenger_poll&token=');
            $this->assertSame(403, $empty->status, 'an empty configured token refuses everything');
            $still = (int)TestServer::pdo()->query('SELECT COUNT(*) c FROM messenger_accounts WHERE last_poll_at IS NOT NULL')->fetchColumn();
            $this->assertSame(0, $still, 'nothing was polled while the endpoint was off');
        } finally {
            file_put_contents($configFile, $original);
        }
    }
}
