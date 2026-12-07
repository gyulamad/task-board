<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PHPMailer\PHPMailer\PHPMailer;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #62: the email client, exercised from the DEPLOYED application
 * tree. The spec v4 section 5a decision splits the client in two halves -
 * the vendored PHPMailer (SMTP send + MIME compose, src/PHPMailer/) and
 * the in-house IMAP receive transport (src/EmailImapClient.php) - and
 * this E2E side pins what the deployment itself ships:
 *
 * - the temp deployment carries both halves next to the #20 abstraction
 *   they serve, license file included, and they load clean on top of the
 *   running app,
 * - PHPMailer negotiates a full SMTP session against a fake in-process
 *   server (stream wrapper, no network): greeting, EHLO, MAIL, RCPT,
 *   DATA with the composed MIME message and its string attachment, QUIT -
 *   the exact shape the email adapter's send() (#22) will ride,
 * - the IMAP transport negotiates a full mailbox session against a
 *   scripted wire: greeting, CAPABILITY, LOGIN, SELECT, UID SEARCH
 *   UNSEEN, UID FETCH BODY.PEEK[] with its {N} literal, UID STORE
 *   +FLAGS (\Seen), CLOSE - the exact command set the inbound pipeline
 *   (#24) will drive, and the guards (NO completion, broken transport)
 *   staying boolean-safe per the messenger contract.
 *
 * Loading guard: the unit suite already declares classes from the working
 * tree when the whole suite runs in one process, and the deployed copies
 * are byte-identical (TestServer copies them), so the requires here are
 * guarded - a standalone E2E run loads the deployed files, a combined run
 * reuses what an earlier test loaded.
 */
final class EmailClientTest extends E2eTestCase
{
    /** Requires the email client classes from the deployed tree, once. */
    private static function requireDeployedEmailClient(): void
    {
        $root = TestServer::docRoot();
        // PHPMailer's require chain is explicit: the Exception class first,
        // then the two classes that throw and speak SMTP (no autoloader -
        // the deployment ships the files, the loading point wires them).
        if (!class_exists(PHPMailer::class, false)) {
            require_once $root . '/src/PHPMailer/Exception.php';
            require_once $root . '/src/PHPMailer/PHPMailer.php';
            require_once $root . '/src/PHPMailer/SMTP.php';
        }
        if (!class_exists(\EmailImapClient::class, false)) {
            require_once $root . '/src/EmailImapClient.php';
        }
    }

    public function test_the_deployed_tree_ships_the_email_client(): void
    {
        $root = TestServer::docRoot();
        $this->assertFileExists($root . '/src/PHPMailer/PHPMailer.php', 'the deployment carries the vendored PHPMailer');
        $this->assertFileExists($root . '/src/PHPMailer/SMTP.php', 'the deployment carries PHPMailer\'s SMTP engine');
        $this->assertFileExists($root . '/src/PHPMailer/Exception.php', 'the deployment carries PHPMailer\'s exception class');
        $this->assertFileExists($root . '/src/PHPMailer/LICENSE', 'the vendored library ships with its license file (section 5a, the Parsedown precedent)');
        $this->assertFileExists($root . '/src/EmailImapClient.php', 'the deployment carries the IMAP receive transport');
    }

    public function test_the_deployed_phpmailer_negotiates_smtp_with_a_fake_server(): void
    {
        $this->requireDeployedEmailClient();
        // A real loopback socket, server in its own subprocess (tests/bin/
        // fake-smtp-server.php): the vendored client sees an honest TCP
        // peer, and the suite's SQLite locks stay untouched.
        $portFile = tempnam(sys_get_temp_dir(), 'tb-smtp-');
        $proc = proc_open(
            [PHP_BINARY, TestServer::projectRoot() . '/tests/bin/fake-smtp-server.php', $portFile],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($proc, 'the fake SMTP server subprocess spawns.');

        // Wait until the helper has written its listening port.
        $port = 0;
        for ($i = 0; $i < 50; $i++) {
            $port = (int)@file_get_contents($portFile);
            if ($port > 0) break;
            usleep(100000);
        }
        $this->assertGreaterThan(0, $port, 'the fake server reports its listening port.');

        $mailer = new PHPMailer(true);
        $mailer->isSMTP();
        $mailer->Host = '127.0.0.1';
        $mailer->Port = $port;
        $mailer->CharSet = 'UTF-8';
        $mailer->setFrom('board@x10.mx', 'Task Board');
        $mailer->addAddress('requester@example.org');
        $mailer->Subject = 'Re: ticket #12';
        $mailer->Body = 'Here is the evidence.';
        $mailer->addStringAttachment('PDF-BYTES-FROM-THE-STORE', 'evidence.txt', 'base64', 'text/plain');

        $this->assertTrue($mailer->send(), 'the vendored client sends through a full SMTP negotiation: ' . $mailer->ErrorInfo);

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

        $this->assertStringContainsString('Subject: Re: ticket #12', $payload, 'the subject rides the composed message');
        $this->assertStringContainsString('Here is the evidence.', $payload, 'the body rides the composed message');
        $this->assertStringContainsString('evidence.txt', $payload, 'the attachment name rides the composed message');
        $this->assertStringContainsString(chunk_split(base64_encode('PDF-BYTES-FROM-THE-STORE')), $payload, 'the attachment bytes ride base64-encoded');
        $this->assertStringContainsString('multipart/mixed', $payload, 'body + attachment compose a multipart MIME message');
    }

    public function test_the_deployed_imap_transport_negotiates_a_full_mailbox_session(): void
    {
        $this->requireDeployedEmailClient();

        $message = "From: outsider@example.org\r\n"
            . "Subject: Open a ticket for me\r\n"
            . "Message-ID: <u1@example.org>\r\n\r\n"
            . "Please open a ticket.\r\n";
        $commands = [];
        // The fake server replies in real IMAP shape: untagged lines first,
        // then the tagged completion "<tag> OK <text>".
        $wire = function (string $command) use (&$commands, $message): array {
            $commands[] = $command;
            if ($command === '') return ['* OK fake IMAP4rev1 ready'];
            $tag = strtok($command, ' ');
            if (str_contains($command, ' CAPABILITY')) return ['* CAPABILITY IMAP4rev1 STARTTLS', $tag . ' OK done'];
            if (str_contains($command, ' LOGIN')) return [$tag . ' OK logged in'];
            if (str_contains($command, ' SELECT')) return ['* 2 EXISTS', $tag . ' OK [READ-WRITE] selected'];
            if (str_contains($command, ' SEARCH')) return ['* SEARCH 7 11', $tag . ' OK search done'];
            if (str_contains($command, ' FETCH')) {
                $line = '* 1 FETCH (UID 7 BODY[] {' . strlen($message) . '})';
                return [$line, $message, $tag . ' OK fetched'];
            }
            return [$tag . ' OK done'];
        };

        $client = new \EmailImapClient($wire);
        $this->assertTrue($client->connect('fake.local', 993), 'the handshake (greeting + CAPABILITY) completes: ' . $client->lastError());
        $this->assertTrue($client->login('board@x10.mx', 'secret'), 'LOGIN completes');
        $this->assertTrue($client->select('INBOX'), 'SELECT completes');
        $this->assertSame([7, 11], $client->searchUnseen(), 'UID SEARCH UNSEEN parses the uid list');
        $this->assertSame($message, $client->fetchRaw(7), 'UID FETCH BODY.PEEK[] returns the exact literal bytes');
        $this->assertTrue($client->markSeen(7), 'UID STORE +FLAGS completes');
        $this->assertTrue($client->close(), 'CLOSE completes');
        $this->assertTrue($client->logout(), 'LOGOUT completes');
        $this->assertSame('', $client->lastError(), 'a full session leaves no error behind');

        $sent = array_values(array_map(static fn(string $c): string => preg_replace('/^a\d+ /', '', $c), array_filter($commands, static fn(string $c): bool => $c !== '')));
        $this->assertSame(['CAPABILITY', 'LOGIN "board@x10.mx" "secret"', 'SELECT "INBOX"', 'UID SEARCH UNSEEN', 'UID FETCH 7 (UID BODY.PEEK[])', 'UID STORE 7 +FLAGS (\Seen)', 'CLOSE', 'LOGOUT'], $sent, 'the session drives exactly the RFC 3501 subset, tagged per command');
    }

    public function test_the_real_socket_transport_reads_a_chunked_literal_fully(): void
    {
        // The review finding this pins (task #62): a blocking fread may
        // return fewer bytes than asked - a mail with attachments is
        // routinely bigger than one read. A real loopback IMAP server (its
        // own subprocess, the literal written in TWO chunks with a gap
        // between them) forces the read loop - not a lucky single fread -
        // to assemble the literal.
        $this->requireDeployedEmailClient();
        $portFile = tempnam(sys_get_temp_dir(), 'tb-imap-');
        $proc = proc_open(
            [PHP_BINARY, TestServer::projectRoot() . '/tests/bin/fake-imap-server.php', $portFile],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($proc, 'the fake IMAP server subprocess spawns.');
        $port = 0;
        for ($i = 0; $i < 50; $i++) {
            $port = (int)@file_get_contents($portFile);
            if ($port > 0) break;
            usleep(100000);
        }
        $this->assertGreaterThan(0, $port, 'the fake server reports its listening port.');

        $imap = new \EmailImapClient();
        $this->assertTrue($imap->connect('127.0.0.1', $port, false), 'the real socket handshake completes: ' . $imap->lastError());
        $this->assertTrue($imap->login('board@x10.mx', 'secret'));
        $this->assertTrue($imap->select('INBOX'));
        $this->assertSame([7], $imap->searchUnseen());
        $this->assertSame('IMAP-SOCKET-PATH-LITERAL-WRITTEN-IN-TWO-CHUNKS', $imap->fetchRaw(7), 'the literal assembles fully across the two socket writes');
        $this->assertTrue($imap->markSeen(7));
        $this->assertTrue($imap->logout());

        proc_terminate($proc);
        proc_close($proc);
        @unlink($portFile);
        @unlink($portFile . '.payload');
    }

    public function test_the_imap_client_refuses_control_characters_before_they_reach_the_wire(): void
    {
        // The review finding this pins (task #62): CR/LF in a quoted string
        // would inject wire commands - refuse before anything is composed.
        $this->requireDeployedEmailClient();
        $commands = [];
        $wire = function (string $command) use (&$commands): array {
            $commands[] = $command;
            if ($command === '') return ['* OK fake IMAP4rev1 ready'];
            return [strtok($command, ' ') . ' OK done'];
        };
        $imap = new \EmailImapClient($wire);

        $this->assertFalse($imap->login('user@example.org', "secret\r\nNOOP injected"), 'a CR/LF password refuses');
        $this->assertStringContainsString('carries control characters', $imap->lastError());
        $this->assertFalse($imap->select("INBOX\nNOOP injected"), 'a CR/LF mailbox refuses');
        $this->assertStringContainsString('carries control characters', $imap->lastError());
        $injected = array_values(array_filter($commands, static fn(string $c): bool => str_contains($c, 'NOOP')));
        $this->assertSame([], $injected, 'no injected command ever reaches the wire');
    }

    public function test_the_deployed_imap_transport_stays_boolean_safe_on_failures(): void
    {
        $this->requireDeployedEmailClient();

        // A server that refuses LOGIN: the NO completion answers false and
        // the reason lands in lastError() - never a throw.
        $client = new \EmailImapClient(function (string $command): array {
            if ($command === '') return ['* OK fake IMAP4rev1 ready'];
            $tag = strtok($command, ' ');
            if (str_contains($command, ' LOGIN')) return [$tag . ' NO bad credentials'];
            if (str_contains($command, ' CAPABILITY')) return ['* CAPABILITY IMAP4rev1', $tag . ' OK done'];
            return [$tag . ' OK done'];
        });
        $this->assertTrue($client->connect('fake.local', 993));
        $this->assertFalse($client->login('board@x10.mx', 'wrong'), 'a NO completion answers false');
        $this->assertStringEndsWith(' NO bad credentials', $client->lastError(), 'the reason is the server line');

        // A transport that dies after the handshake: same posture, no throw.
        $dead = new \EmailImapClient(function (string $command): ?array {
            if ($command === '') return ['* OK fake IMAP4rev1 ready'];
            if (str_contains($command, ' CAPABILITY')) return ['* CAPABILITY IMAP4rev1', strtok($command, ' ') . ' OK done'];
            return null;
        });
        $this->assertTrue($dead->connect('fake.local', 993), 'the scripted handshake still completes');
        $this->assertFalse($dead->select('INBOX'), 'a broken transport answers false');
        $this->assertNotSame('', $dead->lastError(), 'the breakage is recorded');

        // A BYE greeting: connect refuses before any command.
        $bye = new \EmailImapClient(fn(string $command): array => ['* BYE gone']);
        $this->assertFalse($bye->connect('fake.local', 993), 'a BYE greeting refuses the connection');
        $this->assertStringContainsString('BYE gone', $bye->lastError(), 'the refusal names the greeting');
    }
}
