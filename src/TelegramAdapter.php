<?php
declare(strict_types=1);

require_once __DIR__ . '/MessengerInterface.php';
require_once __DIR__ . '/MessengerMessage.php';

/**
 * The Telegram Bot API adapter (task #23, sub-task of the connector epic
 * #18) - the first concrete implementation of the #20 messenger
 * abstraction.
 *
 * The contract (MessengerInterface) in one line: connect(), receive()
 * normalized MessengerMessage objects and send() one reply to one
 * recipient, attachments carried in BOTH directions. This adapter speaks
 * the Bot API over HTTPS: getUpdates long-polling inbound (text and
 * document messages), sendMessage / sendDocument outbound, getFile plus
 * the file endpoint for downloading inbound documents.
 *
 * Everything the ticket's acceptance criteria pins:
 * - the bot token and the polling interval come from the adapter config
 *   (the messenger account's credentials array, validated field-by-field
 *   by src/messenger.php against the registry's 'telegram' spec),
 * - inbound getUpdates polling maps text and document messages onto the
 *   normalized message model - chat id as sender (the reply target),
 *   subject '' (telegram carries none), the text (or the document's
 *   caption) as body and the document as a name/bytes/content-type
 *   attachment fetched through getFile + the file endpoint,
 * - outbound sendMessage / sendDocument ride the same attachment shape
 *   the interface fixes, so a reply can carry back exactly what arrived,
 * - the Bot API is a constructor-injected transport callable, so the unit
 *   tests exercise the adapter against a mocked Bot API with no network.
 *
 * Failure posture mirrors the contract: the adapter NEVER throws for the
 * plain state - an unreachable service, a rejected poll or a malformed
 * update degrades to an empty poll ([]) or a false send, and the callers
 * branch on the boolean / empty list. A document whose bytes cannot be
 * fetched arrives as a body-only message (its caption is preserved)
 * instead of dropping the whole update: the pipeline (#24) can still
 * answer the sender, it just answers without the file.
 */
final class TelegramAdapter implements MessengerInterface
{
    /** The Bot API rejects captions longer than this (characters). */
    private const CAPTION_MAX = 1024;

    /** getUpdates long-poll ceiling the Bot API accepts (seconds). */
    private const LONG_POLL_MAX = 50;

    /** The poll interval used when the config carries none (seconds). */
    private const DEFAULT_POLL_INTERVAL = 5;

    private string $botToken = '';
    private int $pollInterval = self::DEFAULT_POLL_INTERVAL;
    private ?int $offset = null;

    /** The message_id the Bot API returned for the last successful send ('' before/after a failed one) - the outbound ledger's input (task #24). */
    private string $lastOutboundId = '';

    /** @var callable(string, array, array): ?array Bot API transport: [$method, $fields, $files] -> decoded response | null */
    private $api;

    /** @var callable(string): ?string file transport: remote path -> bytes | null */
    private $files;

    /**
     * @param array<string, mixed> $config the account's decoded credentials
     *        (the registry's 'telegram' fields: bot_token, poll_interval)
     * @param callable|null $api the Bot API transport; the default speaks
     *        HTTPS against api.telegram.org. Signature:
     *        fn(string $method, array $fields, array $files): ?array with
     *        $files a map of field name -> ['name' => ..., 'content' => ...].
     * @param callable|null $files the file-endpoint transport; the default
     *        downloads through api.telegram.org/file/bot<token>/. Signature:
     *        fn(string $remotePath): ?string.
     */
    public function __construct(array $config, ?callable $api = null, ?callable $files = null)
    {
        $token = $config['bot_token'] ?? '';
        $this->botToken = is_string($token) ? trim($token) : '';
        $interval = $config['poll_interval'] ?? null;
        if (is_int($interval) && $interval >= 1) {
            $this->pollInterval = $interval;
        } elseif (is_string($interval) && ctype_digit($interval) && (int)$interval >= 1) {
            $this->pollInterval = (int)$interval;
        }
        $this->api = $api ?? fn(string $method, array $fields, array $files): ?array
            => self::defaultApi($this->botToken, $method, $fields, $files);
        $this->files = $files ?? fn(string $remotePath): ?string
            => self::defaultFileDownload($this->botToken, $remotePath);
    }

    /**
     * The connection handshake: getMe answers ok for a token the Bot API
     * accepts and false otherwise. getMe is the right handshake for a
     * polling adapter - unlike a getUpdates probe it consumes nothing, so
     * a connect() can never cost the inbound stream its pending updates.
     */
    public function connect(): bool
    {
        if ($this->botToken === '') return false;
        $response = ($this->api)('getMe', [], []);
        return is_array($response) && ($response['ok'] ?? false) === true;
    }

    public function receive(): array
    {
        if ($this->botToken === '') return [];
        $fields = ['timeout' => min($this->pollInterval, self::LONG_POLL_MAX), 'allowed_updates' => ['message']];
        if ($this->offset !== null) $fields['offset'] = $this->offset;
        $response = ($this->api)('getUpdates', $fields, []);
        if (!is_array($response) || ($response['ok'] ?? false) !== true || !isset($response['result']) || !is_array($response['result'])) return [];

        $messages = [];
        foreach ($response['result'] as $update) {
            if (!is_array($update)) continue;
            $updateId = $update['update_id'] ?? null;
            if (is_int($updateId) && ($this->offset === null || $updateId >= $this->offset)) {
                $this->offset = $updateId + 1;
            }
            $message = $this->normalizeUpdate($update);
            if ($message !== null) $messages[] = $message;
        }
        return $messages;
    }

    public function send(string $recipient, string $subject, string $body, array $attachments = []): bool
    {
        if ($this->botToken === '' || $recipient === '') return false;
        $this->lastOutboundId = '';
        $text = $subject !== '' ? $subject . "\n\n" . $body : $body;
        $files = $this->attachmentList($attachments);
        if ($files === [] && trim($text) === '') return false;

        if ($files === []) return $this->sendMessage($recipient, $text);
        if (count($files) === 1) {
            // One document carries the reply on its own: the composed text
            // rides as the caption, so the single-send path stays one call.
            return $this->sendDocument($recipient, mb_substr($text, 0, self::CAPTION_MAX), ['document' => $files[0]]);
        }
        if (trim($text) !== '' && !$this->sendMessage($recipient, $text)) return false;
        foreach ($files as $file) {
            if (!$this->sendDocument($recipient, '', ['document' => $file])) return false;
        }
        return true;
    }

    /**
     * One raw update -> one MessengerMessage, or null when the update is
     * not one this adapter maps (guard chain, first match wins):
     * non-message updates, messages without a chat id (no reply target)
     * and messages that are neither text nor document are skipped.
     *
     * @param array<string, mixed> $update
     */
    private function normalizeUpdate(array $update): ?MessengerMessage
    {
        $message = $update['message'] ?? null;
        if (!is_array($message)) return null;
        $chatId = is_array($message['chat'] ?? null) ? ($message['chat']['id'] ?? null) : null;
        if (!is_int($chatId) && !is_string($chatId)) return null;

        $document = $message['document'] ?? null;
        $attachments = [];
        if (is_array($document) && isset($document['file_id']) && is_string($document['file_id'])) {
            $attachment = $this->fetchDocument($document);
            if ($attachment !== null) $attachments[] = $attachment;
            $body = is_string($message['caption'] ?? null) ? $message['caption'] : '';
        } else {
            $body = is_string($message['text'] ?? null) ? $message['text'] : '';
        }
        // Neither text nor a deliverable document: nothing to normalize.
        if ($body === '' && $attachments === []) return null;

        // The sender's display name (task #24's requester origin): the
        // telegram from-names, when the update carries them.
        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        $originName = trim(
            (is_string($from['first_name'] ?? null) ? $from['first_name'] : '') . ' '
            . (is_string($from['last_name'] ?? null) ? $from['last_name'] : '')
        );

        // The reply-to id (task #64): the update's reply_to_message
        // message_id when the inbound message replies to one of the bot's
        // messages - the follow-up gate's ledger match key (section 7a).
        $replyTo = is_array($message['reply_to_message'] ?? null)
            ? (string)($message['reply_to_message']['message_id'] ?? '')
            : '';

        return MessengerMessage::fromArray([
            'sender' => (string)$chatId,
            'subject' => '',
            'body' => $body,
            'attachments' => $attachments,
            'originName' => $originName,
            'replyTo' => $replyTo,
        ]);
    }

    /**
     * getFile + the file endpoint -> one attachment array, or null when
     * either leg fails (the message degrades to body-only, see the class
     * docblock).
     *
     * @param array<string, mixed> $document
     * @return array{name: string, content: string, content_type: string}|null
     */
    private function fetchDocument(array $document): ?array
    {
        $fileId = is_string($document['file_id'] ?? null) ? $document['file_id'] : '';
        if ($fileId === '') return null;
        $response = ($this->api)('getFile', ['file_id' => $fileId], []);
        $remotePath = is_array($response) && ($response['ok'] ?? false) === true && is_array($response['result'] ?? null)
            ? ($response['result']['file_path'] ?? null)
            : null;
        if (!is_string($remotePath) || $remotePath === '') return null;
        $content = ($this->files)($remotePath);
        if (!is_string($content)) return null;
        $name = isset($document['file_name']) && is_string($document['file_name']) && $document['file_name'] !== ''
            ? $document['file_name']
            : basename($remotePath);
        return [
            'name' => $name,
            'content' => $content,
            'content_type' => isset($document['mime_type']) && is_string($document['mime_type']) && $document['mime_type'] !== ''
                ? $document['mime_type']
                : 'application/octet-stream',
        ];
    }

    /**
     * Filters the interface's attachment arrays into the plain list the
     * send paths upload: one entry per attachment with a non-empty byte
     * string. Invalid entries are dropped, not fatal - a malformed
     * attachment degrades like every other malformed input.
     *
     * @param array<int, array<string, mixed>> $attachments
     * @return array<int, array{name: string, content: string}>
     */
    private function attachmentList(array $attachments): array
    {
        $list = [];
        foreach ($attachments as $attachment) {
            if (!is_array($attachment)) continue;
            $name = isset($attachment['name']) && is_string($attachment['name']) && $attachment['name'] !== ''
                ? $attachment['name']
                : 'document';
            $content = $attachment['content'] ?? null;
            if (!is_string($content) || $content === '') continue;
            $list[] = ['name' => $name, 'content' => $content];
        }
        return $list;
    }

    private function sendMessage(string $recipient, string $text): bool
    {
        $response = ($this->api)('sendMessage', ['chat_id' => $recipient, 'text' => $text], []);
        $this->captureOutboundId($response);
        return is_array($response) && ($response['ok'] ?? false) === true;
    }

    /**
     * @param array<string, array{name: string, content: string}> $files
     */
    private function sendDocument(string $recipient, string $caption, array $files): bool
    {
        $fields = ['chat_id' => $recipient];
        if ($caption !== '') $fields['caption'] = $caption;
        $response = ($this->api)('sendDocument', $fields, $files);
        $this->captureOutboundId($response);
        return is_array($response) && ($response['ok'] ?? false) === true;
    }

    /** Keeps the last successful send's message_id - a follow-up (#64) reaches a bot message through this recorded id. */
    private function captureOutboundId($response): void
    {
        $id = is_array($response) && ($response['ok'] ?? false) === true && is_array($response['result'] ?? null)
            ? ($response['result']['message_id'] ?? null)
            : null;
        if (is_int($id) || is_string($id) && $id !== '') $this->lastOutboundId = (string)$id;
    }

    /** The message id of the last successful send ('' when none) - task #24's outbound ledger input. */
    public function lastOutboundId(): string
    {
        return $this->lastOutboundId;
    }

    /** The default Bot API transport: urlencoded POST, multipart when files ride. */
    private static function defaultApi(string $token, string $method, array $fields, array $files): ?array
    {
        if ($token === '') return null;
        $ch = curl_init('https://api.telegram.org/bot' . $token . '/' . rawurlencode($method));
        if ($ch === false) return null;
        $payload = $fields;
        foreach ($files as $field => $file) {
            $payload[$field] = new \CURLStringFile($file['content'], $file['name'], 'application/octet-stream');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $files === [] ? http_build_query($fields) : $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
        ]);
        $raw = curl_exec($ch);
        $error = curl_errno($ch);
        curl_close($ch);
        if ($error || !is_string($raw) || $raw === '') return null;
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    private static function defaultFileDownload(string $token, string $remotePath): ?string
    {
        if ($token === '' || $remotePath === '') return null;
        $ch = curl_init('https://api.telegram.org/file/bot' . $token . '/' . ltrim($remotePath, '/'));
        if ($ch === false) return null;
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
        $raw = curl_exec($ch);
        $error = curl_errno($ch);
        curl_close($ch);
        return !$error && is_string($raw) && $raw !== '' ? $raw : null;
    }
}
