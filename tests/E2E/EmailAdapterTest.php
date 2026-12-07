<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PHPMailer\PHPMailer\PHPMailer;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #22: the email adapter, exercised from the DEPLOYED application
 * tree (the telegram adapter's E2E pattern). The unit side pins the
 * behavior in depth against mocked transports; this side pins what the
 * deployment itself ships:
 *
 * - the temp deployment carries src/EmailAdapter.php next to the #62
 *   email client it rides and the #20 abstraction it implements, and the
 *   deployed copy loads clean on top of the running app,
 * - the deployed adapter satisfies the MessengerInterface contract end to
 *   end with the same mocked transports: a multipart message in -> the
 *   normalized model out (sender, subject, body, attachment, externalId,
 *   loop markers), a reply back out through a loopback SMTP server,
 * - the guards (no IMAP config) staying boolean-safe.
 */
final class EmailAdapterTest extends E2eTestCase
{
    /** Requires the adapter chain from the deployed tree, once. */
    private static function requireDeployedAdapter(): void
    {
        $root = TestServer::docRoot();
        if (!interface_exists(\MessengerInterface::class, false)) {
            require_once $root . '/src/MessengerInterface.php';
        }
        if (!class_exists(\MessengerMessage::class, false)) {
            require_once $root . '/src/MessengerMessage.php';
        }
        if (!class_exists(\EmailImapClient::class, false)) {
            require_once $root . '/src/EmailImapClient.php';
        }
        if (!class_exists(\EmailAdapter::class, false)) {
            require_once $root . '/src/EmailAdapter.php';
        }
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

    private function multipartMessage(): string
    {
        return "From: outsider@example.org\r\n"
            . "Subject: Open a ticket for me\r\n"
            . "Message-ID: <u2@example.org>\r\n"
            . "Auto-Submitted: auto-replied\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: multipart/mixed; boundary=\"E2E\"\r\n"
            . "\r\n"
            . "--E2E\r\n"
            . "Content-Type: text/plain\r\n"
            . "\r\n"
            . "Open a ticket for me.\r\n"
            . "--E2E\r\n"
            . "Content-Type: text/plain; name=note.txt\r\n"
            . "Content-Disposition: attachment; filename=note.txt\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . "\r\n"
            . base64_encode('NOTE-BYTES-FROM-DEPLOYED') . "\r\n"
            . "--E2E--\r\n";
    }

    public function test_the_deployed_tree_ships_the_email_adapter(): void
    {
        $this->assertFileExists(TestServer::docRoot() . '/src/EmailAdapter.php', 'the temp deployment carries the adapter like the rest of the src/');
    }

    public function test_the_deployed_adapter_implements_the_contract_end_to_end(): void
    {
        $this->requireDeployedAdapter();

        // receive(): the multipart message normalizes through the deployed copy.
        $commands = [];
        $raw = $this->multipartMessage();
        $adapter = new \EmailAdapter(
            ['imap_host' => 'fake.local', 'imap_user' => 'board@x10.mx', 'imap_password' => 'secret'],
            $this->scriptedWire($raw, $commands)
        );
        $messages = $adapter->receive();
        $this->assertCount(1, $messages);
        $this->assertSame('outsider@example.org', $messages[0]->sender());
        $this->assertSame('Open a ticket for me.', $messages[0]->body());
        $this->assertSame('NOTE-BYTES-FROM-DEPLOYED', $messages[0]->attachments()[0]['content'] ?? '');
        $this->assertSame('<u2@example.org>', $messages[0]->externalId(), 'externalId rides (spec v4 section 5)');
        $this->assertSame(['Auto-Submitted' => 'auto-replied'], $messages[0]->autoReplyMarkers(), 'loop-guard markers ride');
        $this->assertSame('<u2@example.org>', $messages[0]->externalId());

        // send(): the reply rides a real loopback SMTP session.
        $portFile = tempnam(sys_get_temp_dir(), 'tb-smtp-');
        $proc = proc_open(
            [PHP_BINARY, TestServer::projectRoot() . '/tests/bin/fake-smtp-server.php', $portFile],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($proc, 'the fake SMTP server subprocess spawns.');
        $port = 0;
        for ($i = 0; $i < 50; $i++) {
            $port = (int)@file_get_contents($portFile);
            if ($port > 0) break;
            usleep(100000);
        }
        $this->assertGreaterThan(0, $port, 'the fake server reports its listening port.');

        $sender = new \EmailAdapter(['from_address' => 'board@x10.mx'], null, function () use ($port): PHPMailer {
            $mailer = new PHPMailer(true);
            $mailer->isSMTP();
            $mailer->Host = '127.0.0.1';
            $mailer->Port = $port;
            return $mailer;
        });
        $sent = $sender->send('requester@example.org', 'Re: [#12] Open a ticket for me', 'Here is the evidence.', [
            ['name' => 'evidence.txt', 'content' => 'EVIDENCE-BYTES-DEPLOYED', 'content_type' => 'text/plain'],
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

        $this->assertTrue($sent, 'the deployed adapter sends through the vendored client: ' . $sender->lastError());
        $this->assertStringContainsString('Subject: Re: [#12] Open a ticket for me', $payload);
        $this->assertStringContainsString('evidence.txt', $payload);
    }

    public function test_the_deployed_adapter_keeps_the_guards_without_config(): void
    {
        $this->requireDeployedAdapter();

        $adapter = new \EmailAdapter([]);
        $this->assertFalse($adapter->connect(), 'no IMAP config: connect answers false');
        $this->assertSame([], $adapter->receive(), 'no IMAP config: receive answers an empty poll');
        $this->assertFalse($adapter->send('requester@example.org', 'Re: [#1] x', 'body'), 'no from_address: send answers false');
        $this->assertNotSame('', $adapter->lastError(), 'the reasons are recorded');
    }
}
