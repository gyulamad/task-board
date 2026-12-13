<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #188: the cron endpoint (?page=cronjob) is token-protected, end to
 * end on the DEPLOYED application tree - the ConnectorPollTest (#69)
 * pattern. The route is state-changing (auto-scheduler reopen, assign
 * queue, activity + cron log purge) and answers without a board session,
 * so it carries the same contract the poll route has shipped since #69:
 *
 * - a missing or wrong token answers HTTP 403 and runs nothing,
 * - an empty config cron_token keeps the endpoint switched off (the
 *   config.example.php comment's own rule) - every request is refused,
 * - the right token answers the plain-text cron report,
 * - GET is the only request shape, enforced by the route itself: a
 *   signed-in POST with a valid CSRF field and an action field falls
 *   through the dispatcher with the token in the query - the route's own
 *   plain-text Forbidden. answers before any work happens (the same Mad
 *   UAT finding the poll route guards).
 */
final class CronTokenTest extends E2eTestCase
{
    private const TOKEN = 'tb-e2e-cron-token';

    private function anonGet(string $query): \TaskBoard\Tests\Support\HttpResponse
    {
        // A session that never signed in: the route must answer without one.
        return (new AppSession())->get('/?' . $query);
    }

    public function test_a_missing_or_wrong_token_is_refused_and_runs_nothing(): void
    {
        $missing = $this->anonGet('page=cronjob');
        $this->assertSame(403, $missing->status, 'no token, no cron (#188)');
        $this->assertTrue($missing->contains('Forbidden.'), 'the refusal is plain text, no board HTML');

        $wrong = $this->anonGet('page=cronjob&token=not-the-token');
        $this->assertSame(403, $wrong->status, 'a wrong token is refused the same way');

        // Nothing ran: no cron log line was appended by either refused call.
        $log = TestServer::docRoot() . '/logs/cron.log';
        $this->assertFileDoesNotExist($log, 'a refused cron call logs nothing');
    }

    public function test_an_empty_config_token_keeps_the_endpoint_switched_off(): void
    {
        $configFile = TestServer::docRoot() . '/config.php';
        $original = (string)file_get_contents($configFile);
        $blanked = str_replace("'cron_token'=>'tb-e2e-cron-token'", "'cron_token'=>''", $original);
        $this->assertNotSame($original, $blanked, 'the harness config carries the cron token this test blanks');
        file_put_contents($configFile, $blanked);
        try {
            $off = $this->anonGet('page=cronjob&token=' . self::TOKEN);
            $this->assertSame(403, $off->status, 'empty config token: even the right token is refused');
            $this->assertTrue($off->contains('Forbidden.'));
        } finally {
            file_put_contents($configFile, $original);
        }
    }

    public function test_the_right_token_answers_the_plain_text_report(): void
    {
        $report = $this->anonGet('page=cronjob&token=' . self::TOKEN);
        $this->assertSame(200, $report->status);
        $this->assertTrue($report->contains('Auto-scheduler:'), 'the reopen line renders');
        $this->assertTrue($report->contains('Assign queue:'), 'the assign queue line renders (the #99 T9 report)');

        // The cron log keeps its fixed ?page=cronjob shape (#178): the log
        // entry is a literal, so the token in the URL never leaks into it.
        $log = (string)@file_get_contents(TestServer::docRoot() . '/logs/cron.log');
        $this->assertMatchesRegularExpression('/\] GET \?page=cronjob \| /', $log, 'the log line names the bare route');
        $this->assertStringNotContainsString(self::TOKEN, $log, 'the secret never lands in the log');
    }

    public function test_post_is_refused_even_with_a_valid_token_and_csrf(): void
    {
        $admin = $this->adminSession();
        // An action the dispatcher does not know (the ConnectorPollTest shape):
        // the POST falls through the dispatcher with the token in the query
        // and the cron route's own GET-only guard answers before any token check.
        $posted = $admin->post('/?page=cronjob&token=' . self::TOKEN, ['action' => 'tb_none']);
        $this->assertSame(403, $posted->status, 'a signed-in POST falls through the dispatcher - the route refuses it');
        $this->assertTrue($posted->contains('Forbidden.'), 'the GET-only guard answers plain text before any token check');
    }
}
