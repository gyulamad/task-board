<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\TestServer;

/**
 * Task #23: the Telegram Bot API adapter, exercised from the DEPLOYED
 * application tree. The unit suite (tests/Unit/TelegramAdapterTest.php)
 * pins the adapter's behavior against a mocked Bot API in depth; this E2E
 * side pins what the deployment itself ships:
 *
 * - the temp deployment carries src/TelegramAdapter.php next to the #20
 *   abstraction it implements (the file the pipelines #24/#25 will wire
 *   in), and the deployed copy loads clean on top of the running app,
 * - the deployed adapter satisfies the MessengerInterface contract end to
 *   end with a mocked Bot API: a text update in -> a reply back out with
 *   an attachment riding sendDocument, the exact message model the
 *   pipelines consume, and the guards (no token) staying boolean-safe.
 *
 * The Bot API stays mocked here too - the adapter's own acceptance
 * criterion ("unit tests with a mocked Bot API") is about never needing a
 * real bot; the E2E value is the deployed-artifact wiring, not network.
 *
 * Loading guard: the unit suite already declares the abstraction classes
 * from the working tree when the whole suite runs in one process, and the
 * deployed copies are byte-identical (TestServer copies them), so the
 * requires here are guarded - a standalone E2E run loads the deployed
 * files, a combined run reuses what the unit side loaded.
 */
final class TelegramAdapterTest extends E2eTestCase
{
    /** Requires the abstraction classes from the deployed tree, once. */
    private static function requireDeployedAdapter(): void
    {
        $root = TestServer::docRoot();
        if (!interface_exists(\MessengerInterface::class, false)) {
            require_once $root . '/src/MessengerInterface.php';
        }
        if (!class_exists(\MessengerMessage::class, false)) {
            require_once $root . '/src/MessengerMessage.php';
        }
        if (!class_exists(\TelegramAdapter::class, false)) {
            require_once $root . '/src/TelegramAdapter.php';
        }
    }
    /** A recording in-memory Bot API: answers per method, records every call. */
    private function mockApi(array &$calls, array $answers, ?callable $files = null): callable
    {
        return function (string $method, array $fields, array $sentFiles) use (&$calls, $answers, $files): ?array {
            $calls[] = ['method' => $method, 'fields' => $fields, 'files' => $sentFiles];
            if (!array_key_exists($method, $answers)) return null;
            return $answers[$method];
        };
    }

    public function test_the_deployed_tree_ships_the_adapter(): void
    {
        $deployed = TestServer::docRoot() . '/src/TelegramAdapter.php';
        $this->assertFileExists($deployed, 'the temp deployment carries the adapter like the rest of the src/');
    }

    public function test_the_deployed_adapter_implements_the_contract_end_to_end(): void
    {
        // Load the DEPLOYED files, not the working tree: the running app is
        // what has to satisfy the contract.
        $this->requireDeployedAdapter();

        $calls = [];
        $documentBytes = 'PDFBYTES-FROM-DEPLOYED';
        $api = $this->mockApi($calls, [
            'getMe' => ['ok' => true, 'result' => ['id' => 1, 'username' => 'board_bot']],
            'getUpdates' => ['ok' => true, 'result' => [
                ['update_id' => 100, 'message' => [
                    'message_id' => 1,
                    'chat' => ['id' => 4242],
                    'text' => 'Open a ticket for me',
                ]],
            ]],
            'sendMessage' => ['ok' => true, 'result' => ['message_id' => 2]],
            'sendDocument' => ['ok' => true, 'result' => ['message_id' => 3]],
        ], fn(string $path): ?string => $documentBytes);

        $adapter = new \TelegramAdapter(['bot_token' => 'E2E-TOKEN', 'poll_interval' => '2'], $api);

        // connect() through the deployed class.
        $this->assertTrue($adapter->connect());

        // receive() -> the normalized model, exactly what the inbound
        // pipeline (#24) will consume.
        $messages = $adapter->receive();
        $this->assertCount(1, $messages);
        $this->assertInstanceOf(\MessengerMessage::class, $messages[0]);
        $this->assertSame('4242', $messages[0]->sender());
        $this->assertSame('Open a ticket for me', $messages[0]->body());

        // send() -> the reply (attachments included) rides sendDocument with
        // the composed text as caption, the shape the outbound pipeline
        // (#25) will produce.
        $sent = $adapter->send($messages[0]->sender(), 'Re: ticket', 'Here is the evidence', [
            ['name' => 'evidence.txt', 'content' => $documentBytes, 'content_type' => 'text/plain'],
        ]);
        $this->assertTrue($sent);

        $this->assertSame(['getMe', 'getUpdates', 'sendDocument'], array_map(fn(array $c): string => $c['method'], $calls));
        $this->assertSame(2, $calls[1]['fields']['timeout'], 'the configured poll interval drives the long poll');
        $this->assertSame('evidence.txt', $calls[2]['files']['document']['name']);
        $this->assertSame($documentBytes, $calls[2]['files']['document']['content']);
        $this->assertSame("Re: ticket\n\nHere is the evidence", $calls[2]['fields']['caption']);
    }

    public function test_the_deployed_adapter_keeps_the_guards_without_a_token(): void
    {
        $this->requireDeployedAdapter();

        $calls = [];
        $api = $this->mockApi($calls, []);
        $adapter = new \TelegramAdapter([], $api);
        $this->assertFalse($adapter->connect());
        $this->assertSame([], $adapter->receive());
        $this->assertFalse($adapter->send('4242', '', 'body'));
        $this->assertSame([], $calls, 'a token-less adapter never reaches the transport');
    }
}
