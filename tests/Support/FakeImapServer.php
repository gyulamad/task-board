<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Support;

/**
 * A one-shot fake IMAP server, run as its own subprocess (task #62).
 *
 * The EmailImapClient's REAL socket transport is what the review asked
 * the suite to exercise (a blocking fread may return fewer bytes than
 * asked - the read loop has to assemble big literals). The E2E test
 * spawns this helper with proc_open(PHP_BINARY,
 * [tests/bin/fake-imap-server.php, <portfile>]), reads the listening
 * port, points a default-transport client at 127.0.0.1:<port> and walks
 * the whole session: greeting, CAPABILITY, LOGIN, SELECT, UID SEARCH,
 * UID FETCH - whose {N} literal the helper writes in TWO separate chunks
 * with a gap between them, so a single fread can never satisfy the
 * counter - UID STORE, CLOSE.
 *
 * A SUBPROCESS, deliberately not a fork: the PHPUnit process holds the
 * TestServer's SQLite connection, and a forked child's exit releases the
 * POSIX locks the parent relies on. A fresh php process shares nothing.
 */
final class FakeImapServer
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

    /** One connection, the RFC 3501 subset, the fetched literal to disk. */
    private static function serve($server, string $payloadFile): void
    {
        $conn = stream_socket_accept($server, 15);
        if ($conn === false) return;
        fwrite($conn, "* OK fake IMAP4rev1 ready\r\n");
        $literal = 'IMAP-SOCKET-PATH-LITERAL-WRITTEN-IN-TWO-CHUNKS';
        while (true) {
            $line = fgets($conn);
            if ($line === false) break;
            $line = rtrim($line, "\r\n");
            $tag = strtok($line, ' ');
            if ($line === '' || $tag === false) continue;
            if (str_contains($line, ' CAPABILITY')) {
                fwrite($conn, "* CAPABILITY IMAP4rev1 STARTTLS\r\n" . $tag . " OK done\r\n");
                continue;
            }
            if (str_contains($line, ' SEARCH')) {
                fwrite($conn, "* SEARCH 7\r\n" . $tag . " OK search done\r\n");
                continue;
            }
            if (str_contains($line, ' FETCH')) {
                fwrite($conn, "* 1 FETCH (UID 7 BODY[] {" . strlen($literal) . "})\r\n");
                // Two writes with a gap: a single fread can never satisfy
                // the counter, only the read loop can.
                fwrite($conn, substr($literal, 0, 10));
                usleep(30000);
                fwrite($conn, substr($literal, 10));
                fwrite($conn, "\r\n" . $tag . " OK fetched\r\n");
                continue;
            }
            fwrite($conn, $tag . " OK done\r\n");
            if (str_contains($line, ' LOGOUT')) break;
        }
        file_put_contents($payloadFile, $literal);
        fclose($conn);
    }
}
