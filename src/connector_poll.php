<?php
declare(strict_types=1);

require_once __DIR__ . '/MessengerInterface.php';
require_once __DIR__ . '/MessengerMessage.php';
require_once __DIR__ . '/messenger.php';
require_once __DIR__ . '/connector_pipeline.php';
require_once __DIR__ . '/connector_outbound.php';

/**
 * The poll controller (task #69, sub-task of the connector epic #18, spec v4
 * section 13 item 15 = section 11) - the half the external cron drives:
 *
 *   GET ?page=messenger_poll&token=<connector_poll_token>
 *
 * The route itself lives in index.php (no login, token-protected per section
 * 10, plain-text report); this module owns the walk and the report shape so
 * both stay testable on injected transports. One call:
 *
 *   1. walks every ENABLED messenger account once, in id order (section 11:
 *      "each call polls every enabled account once") - the inbound intake
 *      walk of #24 (connect, receive, the five gates) and, on a connected
 *      account, the outbound reply flush of #25 (the pending-replies half);
 *   2. stamps the per-account state the board surfaces: last_poll_at on
 *      every attempt (the poll_interval gap counts from the attempt, not
 *      the success) and the #70 last_connect pair from the inbound connect
 *      outcome - a connect() failure is recorded on the account and the
 *      next account continues (section 7 step 1);
 *   3. enforces the telegram poll_interval (the account's credentials,
 *      adapter default 5s): the minimum gap between two polls of one
 *      account - an account inside its gap is skipped for this call, its
 *      pending replies ride its next poll;
 *   4. answers the report array the route renders as plain text - the
 *      report persistence/logging the #24 README left to this task is
 *      exactly this shape (the cron output) plus the account stamps.
 *
 * The factory seam stays with the caller: tb_messenger_adapter_for() builds
 * the real transports by default, the tests inject fakes per account (the
 * #22/#23/#24/#25 connector test pattern). One account's failure - connect,
 * unknown adapter, a thrown walk - never stops the next one.
 */

/**
 * The enabled accounts of one poll, in id order (section 11), reusing the
 * shared account query (the #61 join shape).
 *
 * @return array<int, array<string, mixed>>
 */
function tb_connector_poll_accounts(PDO $pdo): array
{
    $accounts = array_values(array_filter(
        tb_messenger_accounts_list($pdo),
        static fn(array $account): bool => (int)($account['enabled'] ?? 0) === 1
    ));
    usort($accounts, static fn(array $a, array $b): int => ((int)$a['id']) <=> ((int)$b['id']));
    return $accounts;
}

/**
 * The poll_interval of one account in seconds: the telegram credentials'
 * value (the adapter's own default, 5s) clamped to >= 0; every other
 * adapter has no gap - each cron call polls it.
 */
function tb_connector_poll_interval_seconds(array $account): int
{
    if ((string)($account['adapter'] ?? '') !== 'telegram') return 0;
    $credentials = tb_messenger_credentials_decode((string)($account['credentials'] ?? ''));
    if (!is_array($credentials)) $credentials = [];
    return max(0, (int)($credentials['poll_interval'] ?? 5));
}

/**
 * The credential-byte scrub the #70 flash uses (tb_messenger_connect_failure),
 * applied to report strings: every stored credential value whose key names a
 * secret is replaced with *** before the text reaches the cron log.
 */
function tb_connector_poll_scrub(string $text, array $credentials): string
{
    foreach ($credentials as $credKey => $credValue) {
        if (is_string($credValue) && $credValue !== '' && (bool)preg_match('/password|secret|token/i', (string)$credKey)) {
            $text = str_replace($credValue, '***', $text);
        }
    }
    return $text;
}

/**
 * One account's poll: stamp the attempt, run the inbound walk, record the
 * connect outcome, run the outbound half on a connected account.
 *
 * @return array{account: string, id: int, polled: bool, inbound: array, outbound: ?array, notes: list<string>, errors: list<string>}
 */
function tb_connector_poll_walk_account(PDO $pdo, array $account, MessengerInterface $adapter): array
{
    $accountId = (int)($account['id'] ?? 0);
    $entry = [
        'account' => (string)($account['name'] ?? ('#' . $accountId)),
        'id' => $accountId,
        'polled' => true,
        'inbound' => null,
        'outbound' => null,
        'notes' => [],
        'errors' => [],
    ];
    // The gap counts from the attempt (a poll that connected nowhere still
    // happened): the stamp lands BEFORE the walk, whatever it produces.
    $pdo->prepare('UPDATE messenger_accounts SET last_poll_at=? WHERE id=?')->execute([time(), $accountId]);

    $credentials = tb_messenger_credentials_decode((string)($account['credentials'] ?? ''));
    if (!is_array($credentials)) $credentials = [];

    $inbound = tb_connector_process_account($pdo, $account, $adapter);
    $inbound['error'] = tb_connector_poll_scrub((string)$inbound['error'], $credentials);
    $inbound['errors'] = array_map(static fn(string $e): string => tb_connector_poll_scrub($e, $credentials), $inbound['errors']);
    $entry['inbound'] = $inbound;

    // The connect outcome rides the #70 pair - the failure is recorded on
    // the account (section 7 step 1), the account page shows it (v4 item 16).
    $pdo->prepare('UPDATE messenger_accounts SET last_connect_at=?, last_connect_ok=? WHERE id=?')
        ->execute([time(), $inbound['connected'] ? 1 : 0, $accountId]);

    if (!$inbound['connected']) {
        // The adapter cannot talk - the flush would fail the same connect:
        // skip the outbound half, keep the failure isolated to this account.
        $entry['errors'][] = 'outbound not attempted: ' . $inbound['error'];
        return $entry;
    }
    $outbound = tb_connector_outbound_account($pdo, $account, $adapter);
    $outbound['error'] = tb_connector_poll_scrub((string)$outbound['error'], $credentials);
    $outbound['errors'] = array_map(static fn(string $e): string => tb_connector_poll_scrub($e, $credentials), $outbound['errors']);
    $entry['outbound'] = $outbound;
    return $entry;
}

/**
 * The whole poll: every enabled account once, in id order. The adapter
 * factory defaults to the real transports (tb_messenger_adapter_for); the
 * tests inject fakes. Returns the report array the route renders.
 *
 * @param callable|null $adapterFactory fn(array $account): ?MessengerInterface
 * @return array{started_at: int, enabled: int, polled: int, skipped: int, errors: int, accounts: list<array>}
 */
function tb_connector_poll_run(PDO $pdo, ?callable $adapterFactory = null): array
{
    $factory = $adapterFactory ?? static fn(array $account): ?\MessengerInterface => tb_messenger_adapter_for($account);
    $accounts = tb_connector_poll_accounts($pdo);
    $report = ['started_at' => time(), 'enabled' => count($accounts), 'polled' => 0, 'skipped' => 0, 'errors' => 0, 'accounts' => []];

    foreach ($accounts as $account) {
        $accountId = (int)($account['id'] ?? 0);
        $interval = tb_connector_poll_interval_seconds($account);
        $lastPoll = (int)($account['last_poll_at'] ?? 0);
        $now = time();
        if ($interval > 0 && $lastPoll > 0 && $lastPoll + $interval > $now) {
            $report['accounts'][] = [
                'account' => (string)($account['name'] ?? ('#' . $accountId)),
                'id' => $accountId,
                'polled' => false,
                'skipped' => 'poll_interval (' . $interval . 's) not elapsed - next in ' . ($lastPoll + $interval - $now) . 's',
                'inbound' => null,
                'outbound' => null,
                'notes' => [],
                'errors' => [],
            ];
            $report['skipped']++;
            continue;
        }

        try {
            $adapter = $factory($account);
            $factoryError = null;
        } catch (Throwable $e) {
            $adapter = null;
            $factoryError = 'adapter factory failed: ' . $e->getMessage();
        }
        if ($adapter === null) {
            // An unknown adapter type is a configuration error, not a connect
            // attempt: the gap counts (the attempt is stamped), the connect
            // pair stays untouched - nothing tried to connect.
            $pdo->prepare('UPDATE messenger_accounts SET last_poll_at=? WHERE id=?')->execute([time(), $accountId]);
            $entry = [
                'account' => (string)($account['name'] ?? ('#' . $accountId)),
                'id' => $accountId,
                'polled' => false,
                'skipped' => null,
                'inbound' => null,
                'outbound' => null,
                'notes' => [],
                'errors' => [$factoryError ?? 'unknown adapter type "' . (string)($account['adapter'] ?? '') . '" - no adapter to poll with'],
            ];
            $report['accounts'][] = $entry;
            $report['errors']++;
            continue;
        }

        try {
            $entry = tb_connector_poll_walk_account($pdo, $account, $adapter);
        } catch (Throwable $e) {
            // The belt-and-braces isolation (section 11: "one account's
            // failure never stops the next"): the pipelines isolate their
            // own gates, a walk that still threw is reported and the walk
            // moves on.
            $entry = [
                'account' => (string)($account['name'] ?? ('#' . $accountId)),
                'id' => $accountId,
                'polled' => false,
                'skipped' => null,
                'inbound' => null,
                'outbound' => null,
                'notes' => [],
                'errors' => ['poll failed: ' . $e->getMessage()],
            ];
        }
        $report['accounts'][] = $entry;
        $report['polled']++;
        $report['errors'] += count($entry['errors']);
    }
    return $report;
}

/**
 * The plain-text report the route answers (section 11): one line per
 * account, the summary last. Deterministic - the tests pin it.
 */
function tb_connector_poll_report_text(array $report): string
{
    $lines = ['Connector poll: ' . (int)($report['enabled'] ?? 0) . ' enabled, '
        . (int)($report['polled'] ?? 0) . ' polled, '
        . (int)($report['skipped'] ?? 0) . ' skipped.'];
    $tickets = 0;
    $replies = 0;
    $notices = 0;
    foreach ($report['accounts'] ?? [] as $entry) {
        $name = (string)($entry['account'] ?? ('#' . (int)($entry['id'] ?? 0)));
        if (!empty($entry['skipped'])) {
            $lines[] = 'Account ' . $name . ': skipped - ' . $entry['skipped'] . '.';
            continue;
        }
        if ($entry['inbound'] === null && $entry['outbound'] === null) {
            $line = 'Account ' . $name . ': not polled.';
            $line .= empty($entry['errors']) ? '' : ' errors: ' . implode('; ', $entry['errors']) . '.';
            $lines[] = $line;
            continue;
        }
        $in = $entry['inbound'] ?? [];
        $out = $entry['outbound'] ?? [];
        $parts = [];
        $parts[] = !empty($in['connected']) ? 'connected' : 'connect failed';
        if (!empty($in)) {
            $parts[] = 'received ' . (int)($in['received'] ?? 0);
            $created = array_map(static fn(int $id): string => '#' . $id, (array)($in['tickets'] ?? []));
            $parts[] = 'tickets ' . ($created === [] ? '0' : implode(', ', $created));
            $parts[] = 'skipped ' . (int)($in['skipped'] ?? 0)
                . ', dropped ' . (int)($in['dropped'] ?? 0)
                . ', ignored ' . (int)($in['ignored'] ?? 0)
                . ', commands ' . (int)($in['commands'] ?? 0);
        }
        if (!empty($out)) {
            $parts[] = 'replies ' . count((array)($out['replies'] ?? []));
            $parts[] = 'notices ' . count((array)($out['notices'] ?? []));
        }
        $line = 'Account ' . $name . ': ' . implode('; ', $parts) . '.';
        $notes = array_merge((array)($in['notes'] ?? []), (array)($out['notes'] ?? []), (array)($entry['notes'] ?? []));
        if ($notes !== []) $line .= ' notes: ' . implode('; ', $notes) . '.';
        $errors = array_merge((array)($in['errors'] ?? []), (array)($out['errors'] ?? []), (array)($entry['errors'] ?? []));
        if ($errors !== []) $line .= ' errors: ' . implode('; ', $errors) . '.';
        $lines[] = $line;
        $tickets += count((array)($in['tickets'] ?? []));
        $replies += count((array)($out['replies'] ?? []));
        $notices += count((array)($out['notices'] ?? []));
    }
    $lines[] = 'Summary: tickets created ' . $tickets . ', replies sent ' . $replies
        . ', result notices ' . $notices . ', errors ' . (int)($report['errors'] ?? 0) . '.';
    return implode("\n", $lines) . "\n";
}
