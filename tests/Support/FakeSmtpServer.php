<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Support;

/**
 * A one-shot fake SMTP server, run as its own subprocess (task #62).
 *
 * The vendored PHPMailer speaks real sockets and cannot take an injected
 * transport, so the smoke test drives an honest loopback TCP session:
 * tests/E2E/EmailClientTest.php spawns this helper with
 * proc_open(PHP_BINARY, [tests/bin/fake-smtp-server.php, <portfile>]),
 * reads the listening port back from the port file, points PHPMailer at
 * 127.0.0.1:<port> and asserts on the DATA payload the helper records.
 *
 * A SUBPROCESS, deliberately not a fork: the PHPUnit process holds the
 * TestServer's SQLite connection, and a forked child's exit releases the
 * POSIX locks the parent relies on (the suite went "unable to open
 * database file" in one run). A fresh php process shares nothing.
 *
 * The helper serves ONE connection with the RFC 5321 state machine -
 * greeting, EHLO, MAIL, RCPT, DATA, QUIT - writes the received message
 * payload to <portfile>.payload and exits. No network leaves the machine.
 */
final class FakeSmtpServer
{
    /** Run the server to completion. Called from the bin script only. */
    public static function run(string $portFile): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) exit(1);
        $name = stream_socket_get_name($server, false);
        $port = (int)substr($name, strrpos($name, ':') + 1);
        file_put_contents($portFile, (string)$port);

        self::serve($server, $portFile . '.payload');
        fclose($server);
    }

    /** One connection, the RFC 5321 state machine, payload to disk, exit. */
    private static function serve($server, string $payloadFile): void
    {
        $conn = stream_socket_accept($server, 15);
        if ($conn === false) return;
        fwrite($conn, "220 fake ESMTP ready\r\n");
        $inData = false;
        $payload = '';
        while (true) {
            $line = fgets($conn);
            if ($line === false) break;
            $line = rtrim($line, "\r\n");
            if ($inData) {
                if ($line === '.') {
                    file_put_contents($payloadFile, $payload);
                    fwrite($conn, "250 OK queued as 1234\r\n");
                    $inData = false;
                    continue;
                }
                $payload .= $line . "\r\n";
                continue;
            }
            $verb = strtoupper(strtok($line, ' ') ?: '');
            switch ($verb) {
                case 'EHLO':
                case 'HELO':
                    fwrite($conn, "250 fake greets you\r\n");
                    break;
                case 'MAIL':
                case 'RCPT':
                    fwrite($conn, "250 OK accepted\r\n");
                    break;
                case 'DATA':
                    $inData = true;
                    $payload = '';
                    fwrite($conn, "354 send the message, end with <CRLF>.<CRLF>\r\n");
                    break;
                case 'QUIT':
                    fwrite($conn, "221 fake closing channel\r\n");
                    break 2;
                default:
                    fwrite($conn, "500 unknown command\r\n");
            }
        }
        fclose($conn);
    }
}
