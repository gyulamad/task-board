<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';
require_once dirname(__DIR__, 2) . '/src/messenger.php';
require_once dirname(__DIR__, 2) . '/src/TelegramAdapter.php';

/**
 * Task #23: the Telegram Bot API adapter - the first concrete
 * implementation of the #20 messenger abstraction (connector epic #18).
 * The unit side exercises the adapter against a MOCKED Bot API (the
 * ticket's own acceptance criterion): a recording transport callable
 * stands in for api.telegram.org, so every test pins exactly what the
 * adapter would send on the wire and how the answers are normalized.
 *
 * The suite covers:
 * - connect(): the getMe handshake answers true for an accepted token,
 *   false for a rejected one, a transport failure or a missing token -
 *   and a token-less adapter never reaches the transport at all,
 * - receive(): text updates and document updates land as normalized
 *   MessengerMessage objects (chat id sender, subject '', body, the
 *   document fetched through getFile + the file endpoint as a
 *   name/bytes/content-type attachment), the poll acks what it consumed
 *   by carrying offset = max update_id + 1 on the next poll, and every
 *   malformed input (transport failure, not-ok answer, non-message
 *   update, chat-less message, photo-only message, undownloadable
 *   document) degrades per the contract - skipped or body-only, never a
 *   throw,
 * - send(): the composed reply rides sendMessage when text-only, a
 *   single sendDocument carries text + one attachment (caption, capped
 *   at the Bot API's 1024), several attachments go out as a text message
 *   plus one sendDocument each, and the method answers true only when
 *   the Bot API accepted every call - with the guards (no token, no
 *   recipient, nothing to send) answering false without touching the
 *   transport,
 * - the contract shape: receive() returns real MessengerMessage value
 *   objects and the attachment arrays match the shape the interface
 *   fixes for the pipelines (#24 inbound, #25 outbound).
 */
final class TelegramAdapterTest extends TestCase
{
    /** The recording transport: every call is appended here as [method, fields, files]. */
    private array $calls = [];
    private array $responses = [];

    /** Builds an adapter wired to the recording mock (tearDown resets the shared state between tests). */
    private function adapter(array $config = [], ?callable $files = null): \TelegramAdapter
    {
        $this->calls = [];
        $self = $this;
        $api = function (string $method, array $fields, array $files) use ($self): ?array {
            $self->calls[] = ['method' => $method, 'fields' => $fields, 'files' => $files];
            if (!array_key_exists($method, $self->responses)) return null;
            $answer = $self->responses[$method];
            return is_object($answer) && $answer instanceof \Throwable ? throw $answer : $answer;
        };
        return new \TelegramAdapter($config === [] ? ['bot_token' => 'TEST-TOKEN'] : $config, $api, $files);
    }

    /** The methods the recording transport answered with so far. */
    private function methods(): array
    {
        return array_map(fn(array $call): string => $call['method'], $this->calls);
    }

    private function respond(string $method, array $response): void
    {
        $this->responses[$method] = $response;
    }

    /** One Bot API update shape (message flavour). */
    private static function update(int $id, array $message): array
    {
        return ['update_id' => $id, 'message' => $message];
    }

    protected function tearDown(): void
    {
        $this->calls = [];
        $this->responses = [];
    }

    // ------------------------------------------------------------------
    // connect()
    // ------------------------------------------------------------------

    public function test_connect_accepts_a_valid_token(): void
    {
        $this->respond('getMe', ['ok' => true, 'result' => ['id' => 42, 'username' => 'board_bot']]);
        $adapter = $this->adapter();
        $this->assertTrue($adapter->connect());
        $this->assertSame(['getMe'], $this->methods());
    }

    public function test_connect_rejects_an_invalid_token(): void
    {
        $this->respond('getMe', ['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized']);
        $this->assertFalse($this->adapter()->connect());
    }

    public function test_connect_survives_a_transport_failure(): void
    {
        // No canned answer for getMe: the mock returns null (curl died).
        $this->assertFalse($this->adapter()->connect());
    }

    public function test_connect_without_a_token_never_touches_the_transport(): void
    {
        $this->assertFalse($this->adapter(['bot_token' => '   '])->connect());
        $this->assertFalse($this->adapter(['bot_token' => ''])->connect());
        $this->assertSame([], $this->calls, 'a token-less adapter must not send anything');
    }

    // ------------------------------------------------------------------
    // receive(): the inbound normalization
    // ------------------------------------------------------------------

    public function test_receive_maps_a_text_message(): void
    {
        $this->respond('getUpdates', ['ok' => true, 'result' => [
            self::update(11, ['message_id' => 1, 'chat' => ['id' => 777], 'text' => 'Hello board']),
        ]]);
        $messages = $this->adapter()->receive();
        $this->assertCount(1, $messages);
        $message = $messages[0];
        $this->assertInstanceOf(\MessengerMessage::class, $message);
        $this->assertSame('777', $message->sender());
        $this->assertSame('', $message->subject(), 'telegram carries no subject');
        $this->assertSame('Hello board', $message->body());
        $this->assertSame([], $message->attachments());
        // The poll shape: long-poll with the message filter, no offset yet.
        $this->assertSame('getUpdates', $this->calls[0]['method']);
        $this->assertArrayNotHasKey('offset', $this->calls[0]['fields']);
        $this->assertSame(['message'], $this->calls[0]['fields']['allowed_updates']);
    }

    public function test_receive_maps_a_document_message_with_its_attachment(): void
    {
        $this->respond('getUpdates', ['ok' => true, 'result' => [
            self::update(12, ['message_id' => 2, 'chat' => ['id' => 555], 'caption' => 'the report',
                'document' => ['file_id' => 'F1', 'file_name' => 'report.pdf', 'mime_type' => 'application/pdf']]),
        ]]);
        $this->respond('getFile', ['ok' => true, 'result' => ['file_id' => 'F1', 'file_path' => 'documents/F1/report.pdf']]);
        $bytes = '%PDF-1.7 fake bytes';
        $messages = $this->adapter(['bot_token' => 'TEST-TOKEN'], fn(string $path): ?string => $path === 'documents/F1/report.pdf' ? $bytes : null)->receive();
        $this->assertCount(1, $messages);
        $this->assertSame('555', $messages[0]->sender());
        $this->assertSame('the report', $messages[0]->body(), 'the caption is the body');
        $attachments = $messages[0]->attachments();
        $this->assertCount(1, $attachments);
        $this->assertSame('report.pdf', $attachments[0]['name']);
        $this->assertSame($bytes, $attachments[0]['content']);
        $this->assertSame('application/pdf', $attachments[0]['content_type']);
        // The document legs: getFile on the API, the bytes on the file endpoint.
        $this->assertSame(['getUpdates', 'getFile'], $this->methods());
    }

    public function test_receive_drops_a_document_whose_bytes_cannot_be_fetched_but_keeps_the_message(): void
    {
        $this->respond('getUpdates', ['ok' => true, 'result' => [
            self::update(13, ['message_id' => 3, 'chat' => ['id' => 556], 'caption' => 'lost file',
                'document' => ['file_id' => 'F2', 'file_name' => 'lost.bin']]),
        ]]);
        $this->respond('getFile', ['ok' => true, 'result' => ['file_path' => 'documents/F2/lost.bin']]);
        $messages = $this->adapter(['bot_token' => 'TEST-TOKEN'], fn(string $path): ?string => null)->receive();
        $this->assertCount(1, $messages, 'the message degrades to body-only, it is not dropped');
        $this->assertSame('lost file', $messages[0]->body());
        $this->assertSame([], $messages[0]->attachments());
    }

    public function test_receive_acks_consumed_updates_through_the_offset(): void
    {
        $this->respond('getUpdates', ['ok' => true, 'result' => [
            self::update(20, ['chat' => ['id' => 1], 'text' => 'a']),
            self::update(21, ['chat' => ['id' => 2], 'text' => 'b']),
        ]]);
        $transport = $this->adapter();
        $transport->receive();
        $this->respond('getUpdates', ['ok' => true, 'result' => []]);
        $transport->receive();
        $this->assertSame(22, $this->calls[1]['fields']['offset'], 'the next poll acks max update_id + 1');
    }

    public function test_receive_skips_updates_it_does_not_map(): void
    {
        $this->respond('getUpdates', ['ok' => true, 'result' => [
            ['update_id' => 30],                                                        // no message at all
            self::update(31, ['chat' => ['id' => 3], 'photo' => [['file_id' => 'P1']]]), // photo-only: not text, not document
            self::update(32, ['chat' => ['id' => 4], 'text' => 'kept']),                // the one that survives
            self::update(33, ['text' => 'no chat id, no reply target']),                // chat-less
            self::update(34, ['chat' => ['id' => 5], 'document' => ['file_id' => 'F3']]), // document with no caption: body '', attachment rides
            'not-an-array',                                                             // garbage entry
        ]]);
        $this->respond('getFile', ['ok' => true, 'result' => ['file_path' => 'd/F3'] ]);
        $messages = $this->adapter(['bot_token' => 'TEST-TOKEN'], fn(): ?string => 'bytes')->receive();
        $this->assertCount(2, $messages);
        $this->assertSame('kept', $messages[0]->body());
        $this->assertSame('4', $messages[0]->sender());
        $this->assertSame('', $messages[1]->body());
        $this->assertCount(1, $messages[1]->attachments(), 'a caption-less document still delivers its attachment');
        $this->assertSame('F3', $messages[1]->attachments()[0]['name'], 'the file endpoint path names the download');
    }

    public function test_receive_answers_an_empty_poll_when_the_service_says_no(): void
    {
        $this->respond('getUpdates', ['ok' => false, 'error_code' => 409, 'description' => 'Conflict: terminated by other getUpdates request']);
        $this->assertSame([], $this->adapter()->receive());
    }

    public function test_receive_answers_an_empty_poll_when_the_transport_fails(): void
    {
        $this->assertSame([], $this->adapter()->receive(), 'no canned answer = transport failure = empty poll, not a throw');
    }

    public function test_receive_without_a_token_answers_an_empty_poll_without_calls(): void
    {
        $this->assertSame([], $this->adapter(['bot_token' => ''])->receive());
        $this->assertSame([], $this->calls);
    }

    public function test_receive_uses_the_configured_poll_interval_as_the_long_poll_timeout(): void
    {
        $this->respond('getUpdates', ['ok' => true, 'result' => []]);
        $this->adapter(['bot_token' => 'T', 'poll_interval' => 17])->receive();
        $this->assertSame(17, $this->calls[0]['fields']['timeout']);
    }

    public function test_receive_clamps_the_long_poll_to_the_bot_api_ceiling(): void
    {
        $this->respond('getUpdates', ['ok' => true, 'result' => []]);
        $this->adapter(['bot_token' => 'T', 'poll_interval' => 999999])->receive();
        $this->assertSame(50, $this->calls[0]['fields']['timeout'], 'the Bot API accepts at most 50s');
    }

    public function test_receive_defaults_to_a_five_second_poll(): void
    {
        $this->respond('getUpdates', ['ok' => true, 'result' => []]);
        $this->adapter()->receive();
        $this->assertSame(5, $this->calls[0]['fields']['timeout']);
    }

    // ------------------------------------------------------------------
    // send(): the outbound path
    // ------------------------------------------------------------------

    public function test_send_texts_through_send_message(): void
    {
        $this->respond('sendMessage', ['ok' => true, 'result' => ['message_id' => 9]]);
        $this->assertTrue($this->adapter()->send('777', '', 'Ticket #12 updated'));
        $this->assertSame(['sendMessage'], $this->methods());
        $this->assertSame(['chat_id' => '777', 'text' => 'Ticket #12 updated'], $this->calls[0]['fields']);
        $this->assertSame([], $this->calls[0]['files']);
    }

    public function test_send_prefixes_a_subject_the_service_has_no_field_for(): void
    {
        $this->respond('sendMessage', ['ok' => true, 'result' => []]);
        $this->assertTrue($this->adapter()->send('777', 'Status changed', 'Ticket #12 moved to DONE'));
        $this->assertSame("Status changed\n\nTicket #12 moved to DONE", $this->calls[0]['fields']['text']);
    }

    public function test_send_refuses_a_blank_reply_without_touching_the_transport(): void
    {
        $this->assertFalse($this->adapter()->send('777', '   ', '   '));
        $this->assertSame([], $this->calls);
    }

    public function test_send_guards_the_recipient_and_the_token(): void
    {
        $this->respond('sendMessage', ['ok' => true, 'result' => []]);
        $this->assertFalse($this->adapter()->send('', '', 'body'), 'no recipient, no send');
        $this->assertFalse($this->adapter(['bot_token' => ''])->send('777', '', 'body'), 'no token, no send');
        $this->assertSame([], $this->calls);
    }

    public function test_send_carries_one_attachment_as_a_document_with_the_text_as_caption(): void
    {
        $this->respond('sendDocument', ['ok' => true, 'result' => []]);
        $ok = $this->adapter()->send('777', '', 'the result', [
            ['name' => 'result.pdf', 'content' => 'PDFBYTES', 'content_type' => 'application/pdf'],
        ]);
        $this->assertTrue($ok);
        $this->assertSame(['sendDocument'], $this->methods());
        $this->assertSame('the result', $this->calls[0]['fields']['caption']);
        $this->assertSame('result.pdf', $this->calls[0]['files']['document']['name']);
        $this->assertSame('PDFBYTES', $this->calls[0]['files']['document']['content']);
    }

    public function test_send_caps_the_caption_at_the_bot_api_limit(): void
    {
        $this->respond('sendDocument', ['ok' => true, 'result' => []]);
        $this->adapter()->send('777', '', str_repeat('x', 1200), [
            ['name' => 'a.bin', 'content' => 'B'],
        ]);
        $this->assertSame(1024, mb_strlen($this->calls[0]['fields']['caption']));
    }

    public function test_send_splits_several_attachments_into_a_text_plus_documents(): void
    {
        $this->respond('sendMessage', ['ok' => true, 'result' => []]);
        $this->respond('sendDocument', ['ok' => true, 'result' => []]);
        $ok = $this->adapter()->send('777', 'Subject line', 'the results', [
            ['name' => 'one.txt', 'content' => 'A'],
            ['name' => 'two.txt', 'content' => 'B'],
        ]);
        $this->assertTrue($ok);
        $this->assertSame(['sendMessage', 'sendDocument', 'sendDocument'], $this->methods());
        $this->assertSame("Subject line\n\nthe results", $this->calls[0]['fields']['text']);
        $this->assertSame('one.txt', $this->calls[1]['files']['document']['name'], 'each document uploads under its own field');
        $this->assertSame('two.txt', $this->calls[2]['files']['document']['name']);
        $this->assertArrayNotHasKey('caption', $this->calls[1]['fields'], 'the follow-up documents carry no caption');
    }

    public function test_send_answers_false_when_a_leg_is_rejected(): void
    {
        $this->respond('sendMessage', ['ok' => true, 'result' => []]);
        $this->respond('sendDocument', ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: file too big']);
        $ok = $this->adapter()->send('777', '', 'the results', [
            ['name' => 'one.txt', 'content' => 'A'],
            ['name' => 'two.txt', 'content' => 'B'],
        ]);
        $this->assertFalse($ok, 'the reply is only sent when EVERY leg was accepted');
    }

    public function test_send_answers_false_when_the_transport_fails(): void
    {
        // No canned answers: every call dies at the transport.
        $this->assertFalse($this->adapter()->send('777', '', 'body'));
    }

    public function test_send_drops_invalid_attachments_but_still_sends_the_rest(): void
    {
        $this->respond('sendDocument', ['ok' => true, 'result' => []]);
        $ok = $this->adapter()->send('777', '', 'body', [
            'garbage',                                       // not an array
            ['name' => 'empty.bin', 'content' => ''],        // empty bytes
            ['name' => 'good.txt', 'content' => 'DATA'],     // valid
        ]);
        $this->assertTrue($ok);
        $this->assertSame(['sendDocument'], $this->methods(), 'one surviving attachment rides the document path, caption = text');
        $this->assertSame('good.txt', $this->calls[0]['files']['document']['name']);
        $this->assertSame('body', $this->calls[0]['fields']['caption']);
    }

    // ------------------------------------------------------------------
    // The contract shape
    // ------------------------------------------------------------------

    public function test_the_adapter_is_a_messenger_implementation(): void
    {
        $this->assertInstanceOf(\MessengerInterface::class, $this->adapter());
    }

    public function test_receive_round_trips_through_the_normalized_model(): void
    {
        $this->respond('getUpdates', ['ok' => true, 'result' => [
            self::update(40, ['chat' => ['id' => 900], 'text' => 'with attachment later']),
        ]]);
        $messages = $this->adapter()->receive();
        $toArray = $messages[0]->toArray();
        $this->assertSame(['sender', 'subject', 'body', 'attachments', 'externalId', 'authResult', 'autoReplyMarkers', 'inReplyTo', 'references', 'originName'], array_keys($toArray), 'the exact shape send() and the pipelines take (the v4 section 5 metadata rides empty on telegram, task #22; the #24 requester name joins the shape)');
        $restored = \MessengerMessage::fromArray($toArray + ['attachments' => [['name' => 'n', 'content' => 'c']]]);
        $this->assertSame($messages[0]->sender(), $restored->sender());
    }

    // ------------------------------------------------------------------
    // The default transports (no network: the guards run, the calls die)
    // ------------------------------------------------------------------

    public function test_the_default_transports_stay_off_without_a_token(): void
    {
        $reflection = new \ReflectionMethod(\TelegramAdapter::class, 'defaultApi');
        $reflection->setAccessible(true);
        $this->assertNull($reflection->invoke(null, '', 'getMe', [], []));
        $files = new \ReflectionMethod(\TelegramAdapter::class, 'defaultFileDownload');
        $files->setAccessible(true);
        $this->assertNull($files->invoke(null, '', 'x'));
    }

    // ------------------------------------------------------------------
    // The config the account record carries
    // ------------------------------------------------------------------

    public function test_the_config_reads_like_the_registry_stores_it(): void
    {
        // The credentials JSON the messenger accounts page saves for a
        // telegram account decodes exactly into the array the adapter takes.
        $this->respond('getUpdates', ['ok' => true, 'result' => []]);
        $decoded = \tb_messenger_credentials_decode(json_encode([
            'bot_token' => '123456:AaBbCc',
            'poll_interval' => '9',
        ]));
        $this->assertNotNull($decoded);
        $this->adapter($decoded)->receive();
        $this->assertSame(9, $this->calls[0]['fields']['timeout']);
        // getMe stays unmocked here: the transport failure answers false -
        // the adapter keeps its boolean contract on an account's real config.
        $this->assertFalse($this->adapter($decoded)->connect());
    }
}
