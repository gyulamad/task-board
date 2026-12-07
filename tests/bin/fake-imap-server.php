<?php
declare(strict_types=1);

// Task #62 test helper: runs the one-shot fake IMAP server (see
// tests/Support/FakeImapServer.php for the why). The E2E test spawns this
// script with proc_open(PHP_BINARY, [<this file>, <portfile>]).
//
// Run with: php tests/bin/fake-imap-server.php <portfile-path>

require __DIR__ . '/../Support/FakeImapServer.php';

use TaskBoard\Tests\Support\FakeImapServer;

$portFile = $argv[1] ?? '';
if ($portFile === '') {
    fwrite(STDERR, "usage: php tests/bin/fake-imap-server.php <portfile-path>\n");
    exit(1);
}
FakeImapServer::run($portFile);
