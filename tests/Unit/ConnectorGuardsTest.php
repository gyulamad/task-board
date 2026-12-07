<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';
require_once dirname(__DIR__, 2) . '/src/messenger.php';
require_once dirname(__DIR__, 2) . '/src/connector_guards.php';

/**
 * Task #63: the connector safety guards (spec v4 section 10), every guard
 * on injected messages:
 *
 * - the loop guard honours each marker (Auto-Submitted other than 'no',
 *   Precedence bulk/junk/list/no-reply, List-Id, daemon-like senders) and
 *   lets real mail through ('no' explicitly passes, markers absent pass),
 * - the rate limit is per sender, per account, window-shaped: under the
 *   limit passes, at the limit drops with a reason that names the numbers,
 *   0 disables it, the counting callable decides what counts,
 * - the attachment caps cut by count first then by total size, the
 *   dropped names ride the verdict for the ticket note, defaults apply
 *   when the account never typed the fields.
 */
final class ConnectorGuardsTest extends TestCase
{
    private function message(array $overrides = []): \MessengerMessage
    {
        return \MessengerMessage::fromArray(array_merge([
            'sender' => 'jane@example.org',
            'subject' => 'Open a ticket for me',
            'body' => 'Please.',
            'attachments' => [],
            'autoReplyMarkers' => [],
        ], $overrides));
    }

    // --- loop guard -------------------------------------------------------

    public function test_the_loop_guard_honours_each_auto_mail_marker(): void
    {
        $cases = [
            [['autoReplyMarkers' => ['Auto-Submitted' => 'auto-generated']], 'Auto-Submitted'],
            [['autoReplyMarkers' => ['Auto-Submitted' => 'auto-replied']], 'Auto-Submitted'],
            [['autoReplyMarkers' => ['Precedence' => 'bulk']], 'Precedence'],
            [['autoReplyMarkers' => ['Precedence' => 'junk']], 'Precedence'],
            [['autoReplyMarkers' => ['Precedence' => 'list']], 'Precedence'],
            [['autoReplyMarkers' => ['Precedence' => 'no-reply']], 'Precedence'],
            [['autoReplyMarkers' => ['List-Id' => '<sales.example.org>']], 'List-Id'],
            [['sender' => 'mailer-daemon@example.org'], 'daemon-like sender'],
            [['sender' => 'noreply@x10.mx'], 'daemon-like sender'],
            [['sender' => 'No-Reply@x10.mx'], 'daemon-like sender'],
            [['sender' => 'donotreply@svc.org'], 'daemon-like sender'],
            [['sender' => 'postmaster@example.org'], 'daemon-like sender'],
        ];
        foreach ($cases as [$overrides, $needle]) {
            $verdict = tb_connector_loop_guard($this->message($overrides));
            $this->assertFalse($verdict['allowed'], 'expected a drop for ' . json_encode($overrides));
            $this->assertStringContainsString($needle, $verdict['reason']);
        }
    }

    public function test_real_mail_passes_the_loop_guard(): void
    {
        // 'no' is the explicit "a human sent this" - it passes.
        $verdict = tb_connector_loop_guard($this->message(['autoReplyMarkers' => ['Auto-Submitted' => 'no']]));
        $this->assertTrue($verdict['allowed']);
        // No markers at all, a normal sender: passes with an empty reason.
        $verdict = tb_connector_loop_guard($this->message());
        $this->assertTrue($verdict['allowed']);
        $this->assertSame('', $verdict['reason']);
        // A sender whose NAME merely contains the hint inside the domain stays in.
        $verdict = tb_connector_loop_guard($this->message(['sender' => 'jane@noreply-observer.example.org']));
        $this->assertTrue($verdict['allowed'], 'only the LOCAL part is checked for daemon hints');
    }

    // --- rate limit -------------------------------------------------------

    public function test_the_rate_limit_is_per_sender_and_window_shaped(): void
    {
        $calls = [];
        $counts = ['jane@example.org' => 3];
        $count = function (string $sender, int $window) use (&$calls, &$counts): int {
            $calls[] = [$sender, $window];
            return $counts[$sender] ?? 0;
        };
        $account = ['max_tickets_per_hour' => 5];

        $verdict = tb_connector_rate_limit('jane@example.org', $account, $count);
        $this->assertTrue($verdict['allowed'], '3 < 5: passes');
        $this->assertSame([['jane@example.org', 3600]], $calls, 'the counter asks exactly the one-hour window');

        $counts = ['jane@example.org' => 5];
        $verdict = tb_connector_rate_limit('jane@example.org', $account, $count);
        $this->assertFalse($verdict['allowed'], '5 >= 5: drops');
        $this->assertStringContainsString('already caused 5 tickets', $verdict['reason']);
        $this->assertStringContainsString('limit 5', $verdict['reason']);

        // Per sender: the same account, a different sender, still under.
        $counts = ['jane@example.org' => 9, 'bob@example.org' => 0];
        $this->assertFalse(tb_connector_rate_limit('jane@example.org', $account, $count)['allowed']);
        $this->assertTrue(tb_connector_rate_limit('bob@example.org', $account, $count)['allowed'], 'the limit is per sender, not per account');
    }

    public function test_the_rate_limit_configures_and_disables_per_account(): void
    {
        $count = fn(string $sender, int $window): int => 2;
        // A tighter limit on one account drops what another allows.
        $this->assertFalse(tb_connector_rate_limit('jane@example.org', ['max_tickets_per_hour' => 2], $count)['allowed']);
        $this->assertTrue(tb_connector_rate_limit('jane@example.org', ['max_tickets_per_hour' => 3], $count)['allowed']);
        // 0 disables the guard entirely (the counter is never consulted).
        $never = static fn(string $sender, int $window): int => throw new RuntimeException('must not count when disabled');
        $this->assertTrue(tb_connector_rate_limit('jane@example.org', ['max_tickets_per_hour' => 0], $never)['allowed']);
        // No field at all: the documented default (5) applies.
        $this->assertTrue(tb_connector_rate_limit('jane@example.org', [], $count)['allowed']);
    }

    // --- attachment caps ---------------------------------------------------

    private function attachments(int $count, int $bytesEach): array
    {
        $out = [];
        for ($i = 1; $i <= $count; $i++) {
            $out[] = ['name' => 'file' . $i . '.bin', 'content' => str_repeat('x', $bytesEach), 'content_type' => 'application/octet-stream'];
        }
        return $out;
    }

    public function test_the_attachment_count_cap_cuts_the_tail_and_names_the_dropped(): void
    {
        $verdict = tb_connector_attachment_caps($this->attachments(4, 100), ['max_attachments' => 2, 'max_attachment_total_mb' => 20]);
        $this->assertCount(2, $verdict['keep'], 'the earliest attachments win');
        $this->assertSame('file1.bin', $verdict['keep'][0]['name']);
        $this->assertSame(['file3.bin (attachment limit 2)', 'file4.bin (attachment limit 2)'], $verdict['dropped'], 'the ticket note carries every dropped name');
    }

    public function test_the_total_size_cap_cuts_across_the_cumulative_budget(): void
    {
        // 3 MiB total budget, 1 MiB each: the first three fit, the rest drop.
        $verdict = tb_connector_attachment_caps($this->attachments(5, 1024 * 1024), ['max_attachments' => 10, 'max_attachment_total_mb' => 3]);
        $this->assertCount(3, $verdict['keep']);
        $this->assertSame('file4.bin (total size limit 3145728 bytes)', $verdict['dropped'][0]);
        $this->assertSame('file5.bin (total size limit 3145728 bytes)', $verdict['dropped'][1]);
    }

    public function test_the_caps_default_when_the_account_never_typed_them(): void
    {
        // 11 attachments, tiny: the default count cap (10) cuts exactly one.
        $verdict = tb_connector_attachment_caps($this->attachments(11, 10), []);
        $this->assertCount(10, $verdict['keep']);
        $this->assertSame('file11.bin (attachment limit 10)', $verdict['dropped'][0]);
        // 30 MB of one attachment: the default total (20 MB) drops it whole.
        $verdict = tb_connector_attachment_caps($this->attachments(1, 30 * 1024 * 1024), []);
        $this->assertCount(0, $verdict['keep']);
        $this->assertSame('file1.bin (total size limit 20971520 bytes)', $verdict['dropped'][0]);
    }

    public function test_empty_and_malformed_attachments_stay_safe(): void
    {
        $verdict = tb_connector_attachment_caps([], []);
        $this->assertSame(['keep' => [], 'dropped' => []], $verdict);
        $verdict = tb_connector_attachment_caps([['bogus' => true], ['name' => 'ok.txt', 'content' => 'x']], ['max_attachments' => 1, 'max_attachment_total_mb' => 20]);
        $this->assertCount(1, $verdict['keep'], 'a malformed entry degrades to a named-but-empty slot, nothing throws');
        $this->assertSame('ok.txt', $verdict['keep'][0]['name']);
    }
}
