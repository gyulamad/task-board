<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPMailer\PHPMailer\PHPMailer;
use TaskBoard\Tests\Support\FakeSmtpServer;

require_once dirname(__DIR__, 2) . '/src/helpers.php';
require_once dirname(__DIR__, 2) . '/src/messenger.php';
require_once dirname(__DIR__, 2) . '/src/EmailAdapter.php';
require_once dirname(__DIR__, 2) . '/tests/Support/FakeSmtpServer.php';

/**
 * Task #22: the email adapter, exercised against mocked transports (the
 * telegram adapter's pattern - the CI needs no real mailbox and no real
 * mail server):
 *
 * - receive() polls a scripted IMAP wire: a full multipart message
 *   (quoted-printable text + base64 PDF attachment) normalizes into the
 *   one MessengerMessage shape the pipelines consume, with the spec v4
 *   section 5 metadata riding (externalId, authResult, autoReplyMarkers,
 *   In-Reply-To/References) and each fetched message marked seen,
 * - send() hands one reply to PHPMailer against a real loopback SMTP
 *   server (the #62 fake subprocess): subject, body and the string
 *   attachment land in the DATA payload byte for byte,
 * - the guards stay boolean-safe: a dead IMAP session answers [] and
 *   reconnects on the next poll, a refused LOGIN answers false, a failed
 *   SMTP send answers false with the reason in lastError().
 */
final class EmailAdapterTest extends \PHPUnit\Framework\TestCase
{
    /** A full multipart message with the loop-guard and follow-up headers. */
    private function multipartMessage(): string
    {
        $pdf = 'PDF-BYTES-FROM-THE-STORE';
        return "From: Outsider <outsider@example.org>\r\n"
            . "To: board@x10.mx\r\n"
            . "Subject: =?UTF-8?B?" . base64_encode('Open a ticket for me') . "?=\r\n"
            . "Message-ID: <u1@example.org>\r\n"
            . "Authentication-Results: mx.example.org; spf=pass smtp.mailfrom=example.org\r\n"
            . "Auto-Submitted: auto-generated\r\n"
            . "In-Reply-To: <board-12@x10.mx>\r\n"
            . "References: <board-12@x10.mx>\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: multipart/mixed; boundary=\"XYZ\"\r\n"
            . "\r\n"
            . "--XYZ\r\n"
            . "Content-Type: text/plain; charset=utf-8\r\n"
            . "Content-Transfer-Encoding: quoted-printable\r\n"
            . "\r\n"
            . "Please open a tick=65t for me.\r\n"
            . "--XYZ\r\n"
            . "Content-Type: application/pdf; name=evidence.pdf\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . "Content-Disposition: attachment; filename=evidence.pdf\r\n"
            . "\r\n"
            . chunk_split(base64_encode($pdf))
            . "--XYZ--\r\n";
    }

    /** A scripted IMAP wire serving one unseen multipart message. */
    private function scriptedWire(string $raw, array &$commands): callable
    {
        return function (string $command) use ($raw, &$commands): array {
            $commands[] = $command;
            if ($command === '') return ['* OK fake IMAP4rev1 ready'];
            $tag = strtok($command, ' ');
            if (str_contains($command, ' CAPABILITY')) return ['* CAPABILITY IMAP4rev1', $tag . ' OK done'];
            if (str_contains($command, ' LOGIN')) return [$tag . ' OK logged in'];
            if (str_contains($command, ' SELECT')) return ['* 1 EXISTS', $tag . ' OK selected'];
            if (str_contains($command, ' SEARCH')) return ['* SEARCH 7', $tag . ' OK done'];
            if (str_contains($command, ' FETCH')) {
                return ['* 1 FETCH (UID 7 BODY[] {' . strlen($raw) . '})', $raw, $tag . ' OK fetched'];
            }
            return [$tag . ' OK done'];
        };
    }

    public function test_receive_normalizes_multipart_mail_into_the_contract_shape(): void
    {
        $commands = [];
        $adapter = new \EmailAdapter(
            ['imap_host' => 'fake.local', 'imap_port' => 993, 'imap_user' => 'board@x10.mx', 'imap_password' => 'secret', 'imap_mailbox' => 'INBOX'],
            $this->scriptedWire($this->multipartMessage(), $commands)
        );

        $messages = $adapter->receive();
        $this->assertCount(1, $messages);
        $message = $messages[0];
        $this->assertInstanceOf(\MessengerMessage::class, $message);
        $this->assertSame('outsider@example.org', $message->sender());
        $this->assertSame('Open a ticket for me', $message->subject(), 'encoded-word subjects decode');
        $this->assertSame('Please open a ticket for me.', $message->body(), 'quoted-printable text decodes');
        $this->assertSame([[
            'name' => 'evidence.pdf',
            'content' => 'PDF-BYTES-FROM-THE-STORE',
            'content_type' => 'application/pdf',
        ]], $message->attachments(), 'the base64 attachment decodes with its name and type');
        $this->assertSame('<u1@example.org>', $message->externalId(), 'externalId = the Message-ID (spec v4 section 5)');
        $this->assertSame('mx.example.org; spf=pass smtp.mailfrom=example.org', $message->authResult(), 'the raw authentication result rides (spec v4 section 10)');
        $this->assertSame(['Auto-Submitted' => 'auto-generated'], $message->autoReplyMarkers(), 'the loop-guard markers ride');
        $this->assertSame('<board-12@x10.mx>', $message->inReplyTo(), 'In-Reply-To rides for the follow-up matching (v4 item 9)');
        $this->assertSame('<board-12@x10.mx>', $message->references(), 'References ride for the follow-up matching (v4 item 9)');
        $this->assertSame('', $adapter->lastError());

        // The session drove exactly the receive command set, seen-flag included.
        $sent = array_values(array_map(static fn(string $c): string => preg_replace('/^a\d+ /', '', $c), array_filter($commands, static fn(string $c): bool => $c !== '')));
        $this->assertSame(['CAPABILITY', 'LOGIN "board@x10.mx" "secret"', 'SELECT "INBOX"', 'UID SEARCH UNSEEN', 'UID FETCH 7 (UID BODY.PEEK[])', 'UID STORE 7 +FLAGS (\Seen)'], $sent);
    }

    public function test_a_second_receive_reuses_the_session_and_marks_the_mailbox_empty(): void
    {
        $commands = [];
        $raw = $this->multipartMessage();
        $wire = function (string $command) use ($raw, &$commands): array {
            $commands[] = $command;
            if ($command === '') return ['* OK fake IMAP4rev1 ready'];
            $tag = strtok($command, ' ');
            if (str_contains($command, ' CAPABILITY')) return ['* CAPABILITY IMAP4rev1', $tag . ' OK done'];
            if (str_contains($command, ' LOGIN')) return [$tag . ' OK logged in'];
            if (str_contains($command, ' SELECT')) return ['* 1 EXISTS', $tag . ' OK selected'];
            if (str_contains($command, ' SEARCH')) return [$tag . ' OK done'];
            return [$tag . ' OK done'];
        };
        $adapter = new \EmailAdapter(['imap_host' => 'fake.local', 'imap_user' => 'u', 'imap_password' => 'p'], $wire);

        $this->assertSame([], $adapter->receive(), 'an empty mailbox is a normal poll');
        $this->assertSame([], $adapter->receive(), 'the second poll rides the SAME session (no re-login)');
        $logins = array_filter($commands, static fn(string $c): bool => str_contains($c, ' LOGIN'));
        $this->assertCount(1, $logins, 'one login, not one per poll');
    }

    public function test_send_rides_phpmailer_through_a_loopback_smtp_session(): void
    {
        // The same subprocess fake the E2E side uses: proc_open the bin
        // script, read the port, point the mailer at it, read the payload.
        $portFile = tempnam(sys_get_temp_dir(), 'tb-smtp-');
        $proc = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/tests/bin/fake-smtp-server.php', $portFile],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $port = 0;
        for ($i = 0; $i < 50; $i++) {
            $port = (int)@file_get_contents($portFile);
            if ($port > 0) break;
            usleep(100000);
        }
        $this->assertGreaterThan(0, $port, 'the fake server reports its listening port.');
        $adapter = new \EmailAdapter(['from_address' => 'board@x10.mx'], null, function () use ($port): PHPMailer {
            $mailer = new PHPMailer(true);
            $mailer->isSMTP();
            $mailer->Host = '127.0.0.1';
            $mailer->Port = $port;
            return $mailer;
        });

        $sent = $adapter->send('requester@example.org', 'Re: [#12] Open a ticket for me', 'Here is the evidence.', [
            ['name' => 'evidence.txt', 'content' => 'EVIDENCE-BYTES', 'content_type' => 'text/plain'],
        ]);
        $payload = '';
        for ($i = 0; $i < 30; $i++) {
            $payload = @file_get_contents($portFile . '.payload') ?: '';
            if ($payload !== '') break;
            usleep(100000);
        }
        proc_terminate($proc);
        proc_close($proc);
        @unlink($portFile);
        @unlink($portFile . '.payload');
        $this->assertTrue($sent, 'the adapter sends through the vendored client: ' . $adapter->lastError());
        $this->assertStringContainsString('Subject: Re: [#12] Open a ticket for me', $payload, 'the caller\'s subject format rides untouched');
        $this->assertStringContainsString('Here is the evidence.', $payload);
        $this->assertStringContainsString('evidence.txt', $payload);
        $this->assertStringContainsString(chunk_split(base64_encode('EVIDENCE-BYTES')), $payload);
        $this->assertStringContainsString('From: board@x10.mx', $payload, 'the account\'s from_address is the sender');
    }

    public function test_the_guards_stay_boolean_safe(): void
    {
        // A refused LOGIN: connect() answers false, the reason is recorded.
        $adapter = new \EmailAdapter(['imap_host' => 'fake.local', 'imap_user' => 'u', 'imap_password' => 'wrong'], function (string $command): array {
            if ($command === '') return ['* OK fake IMAP4rev1 ready'];
            $tag = strtok($command, ' ');
            if (str_contains($command, ' LOGIN')) return [$tag . ' NO bad credentials'];
            if (str_contains($command, ' CAPABILITY')) return ['* CAPABILITY IMAP4rev1', $tag . ' OK done'];
            return [$tag . ' OK done'];
        });
        $this->assertFalse($adapter->connect(), 'a refused login answers false');
        $this->assertStringEndsWith(' NO bad credentials', $adapter->lastError());

        // A session that dies after the handshake: receive answers [] and
        // the next poll reconnects (no throw, no wedged adapter).
        $polls = 0;
        $dying = new \EmailAdapter(['imap_host' => 'fake.local', 'imap_user' => 'u', 'imap_password' => 'p'], function (string $command) use (&$polls): ?array {
            if ($command === '') return ['* OK fake IMAP4rev1 ready'];
            $tag = strtok($command, ' ');
            if (str_contains($command, ' CAPABILITY')) return ['* CAPABILITY IMAP4rev1', $tag . ' OK done'];
            if (str_contains($command, ' LOGIN')) return [$tag . ' OK logged in'];
            if (str_contains($command, ' SELECT')) return ['* 1 EXISTS', $tag . ' OK selected'];
            if (str_contains($command, ' SEARCH')) {
                $polls++;
                return $polls === 1 ? null : ['* SEARCH 7', $tag . ' OK done'];
            }
            return [$tag . ' OK done'];
        });
        $this->assertSame([], $dying->receive(), 'a dead session answers an empty poll');
        $this->assertSame([], $dying->receive(), 'the next poll reconnects and answers normally');

        // An SMTP failure: send answers false with the reason, never throws.
        $mailer = new \EmailAdapter([], null, function (): PHPMailer {
            $mailer = new PHPMailer(true);
            $mailer->isSMTP();
            $mailer->Host = '127.0.0.1';
            $mailer->Port = 1; // nothing listens here
            $mailer->Timeout = 2;
            return $mailer;
        });
        $this->assertFalse($mailer->send('requester@example.org', 'Re: [#1] x', 'body'), 'a failed SMTP send answers false');
        $this->assertNotSame('', $mailer->lastError(), 'the failure reason is recorded');

        // A message with no header block at all: marked seen, skipped, poll moves on.
        $commands = [];
        $poison = new \EmailAdapter(['imap_host' => 'fake.local', 'imap_user' => 'u', 'imap_password' => 'p'], $this->scriptedWire("\r\n\r\n", $commands));
        $this->assertSame([], $poison->receive(), 'a poison message degrades to an empty poll, not an error');
        $stores = array_values(array_filter($commands, static fn(string $c): bool => str_contains($c, ' UID STORE 7 +FLAGS (\Seen)')));
        $this->assertCount(1, $stores, 'the poison message stays seen so the mailbox cannot wedge');
    }

    public function test_a_line_that_merely_starts_with_the_boundary_never_splits_the_parts(): void
    {
        // The review pin (task #22): RFC 2046 makes the delimiter the WHOLE
        // line - '--'boundary or '--'boundary'--', optionally followed by
        // linear whitespace only. A body line that merely STARTS with the
        // delimiter ('--XYZX', '--XYZY', '--XYZ --' under boundary 'XYZ' -
        // attacker-chosen on hostile inbound mail) is body text; matching
        // it by prefix would split the message at attacker-chosen
        // positions and shift body/attachment attribution.
        $raw = "From: Outsider <outsider@example.org>\r\n"
            . "To: board@x10.mx\r\n"
            . "Subject: hostile boundary\r\n"
            . "Message-ID: <u2@example.org>\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: multipart/mixed; boundary=\"XYZ\"\r\n"
            . "\r\n"
            . "--XYZ\r\n"
            . "Content-Type: text/plain; charset=utf-8\r\n"
            . "\r\n"
            . "line one\r\n"
            . "--XYZX\r\n"
            . "--XYZY\r\n"
            . "--XYZ --\r\n"
            . "line two\r\n"
            . "--XYZ \r\n" // a real open delimiter: trailing LWSP is allowed (RFC 2046)
            . "Content-Type: application/pdf; name=evidence.pdf\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . "Content-Disposition: attachment; filename=evidence.pdf\r\n"
            . "\r\n"
            . chunk_split(base64_encode('PDF-BYTES-FROM-THE-STORE'))
            . "--XYZ--\r\n";
        $commands = [];
        $adapter = new \EmailAdapter(
            ['imap_host' => 'fake.local', 'imap_port' => 993, 'imap_user' => 'board@x10.mx', 'imap_password' => 'secret', 'imap_mailbox' => 'INBOX'],
            $this->scriptedWire($raw, $commands)
        );

        $messages = $adapter->receive();
        $this->assertCount(1, $messages, 'the message splits exactly on the real delimiters');
        $message = $messages[0];
        $this->assertSame(
            "line one\r\n--XYZX\r\n--XYZY\r\n--XYZ --\r\nline two",
            $message->body(),
            "the '--XYZX'/'--XYZY'/'--XYZ --' lines stay body text - no attacker-chosen split"
        );
        $this->assertSame([[
            'name' => 'evidence.pdf',
            'content' => 'PDF-BYTES-FROM-THE-STORE',
            'content_type' => 'application/pdf',
        ]], $message->attachments(), 'the real attachment still lands after the hostile lines');
    }
}
