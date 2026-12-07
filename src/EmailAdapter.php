<?php
declare(strict_types=1);

require_once __DIR__ . '/MessengerInterface.php';
require_once __DIR__ . '/MessengerMessage.php';
require_once __DIR__ . '/EmailImapClient.php';
require_once __DIR__ . '/PHPMailer/Exception.php';
require_once __DIR__ . '/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/PHPMailer/SMTP.php';

/**
 * The email adapter (task #22, sub-task of the connector epic #18, spec v4
 * items 5+6) - the second concrete implementation of the #20 messenger
 * abstraction, riding the #62 email client: receive() polls the IMAP inbox
 * through EmailImapClient and normalizes MIME into MessengerMessage value
 * objects; send() hands one reply to PHPMailer (SMTP, attachments included).
 *
 * Normalization (the same discipline the telegram adapter applies to Bot
 * API updates): whatever the wire delivered - multipart or single part,
 * base64 or quoted-printable, encoded-word headers - comes out as ONE
 * shape: sender (the From address), subject (decoded), body (the first
 * text/plain part, the first text/* part when no plain one rides, the raw
 * body when the message is not MIME), attachments (decoded bytes with
 * name and content type) and the spec v4 section 5 metadata: externalId
 * (the Message-ID), authResult (raw Authentication-Results) and
 * autoReplyMarkers (raw Auto-Submitted / Precedence / List-Id) as the
 * loop-guard input the pipelines consume, plus In-Reply-To / References
 * for the follow-up matching (v4 item 9, #64).
 *
 * Everything the ticket's acceptance criteria pin:
 * - the account credentials come from the adapter config (the messenger
 *   account's decoded credentials array, validated field-by-field by
 *   src/messenger.php against the registry's 'email' spec),
 * - receive() walks the UNSEEN messages only and marks each one seen
 *   after its bytes are fetched - a malformed message degrades to the
 *   fields its headers carried instead of wedging the mailbox, a message
 *   whose headers cannot be read at all is marked seen and skipped
 *   (logged in lastError) so one poison message can never wedge a poll,
 * - send() composes subject + body + attachments exactly as the caller
 *   passes them (the "Re: [#N] <title>" subject format is the callers'
 *   contract, spec v4 section 8) and rides the injected or default
 *   PHPMailer transport,
 * - the transports are constructor-injected where the transport can take
 *   it (the IMAP wire callable, a mailer factory) so the unit tests
 *   exercise the adapter against a scripted wire and a real loopback SMTP
 *   server with no network and no real mailbox.
 *
 * Deployment requirement: the vendored PHPMailer and the adapter's
 * mb_decode_mimeheader() subject decode make ext-mbstring a real
 * deployment requirement (the board's own helpers avoid it deliberately;
 * it ships in the standard PHP package on the shared hosts in scope).
 *
 * Failure posture mirrors the contract: the adapter NEVER throws for the
 * plain state - an unreachable service, a refused poll or a malformed
 * message degrades to an empty poll ([]) or a false send, and the reason
 * sits in lastError() for the callers to surface.
 */
final class EmailAdapter implements MessengerInterface
{
    private const CRLF = "\r\n";
    private const MAX_MIME_DEPTH = 10;

    private string $lastError = '';

    /** The Message-ID PHPMailer generated for the last successful send ('' before/after a failed one) - the outbound ledger's input (task #24). */
    private string $lastOutboundId = '';

    /** @var array<string, mixed> the account's decoded credentials (the 'email' registry spec) */
    private array $config;

    /** @var callable(string): string[]|null the IMAP wire (tests); null = real socket transport */
    private $imapWire;

    /** @var callable|null the mailer factory: fn(): PHPMailer (tests); null = built */
    private $mailerFactory;

    /** @var EmailImapClient|null the live IMAP session, reused across polls */
    private ?EmailImapClient $client = null;

    /**
     * @param array<string, mixed> $config the account's decoded credentials
     *        (the registry's 'email' fields: imap_host, imap_port, imap_user,
     *        imap_password, imap_mailbox, smtp_host, smtp_port, smtp_user,
     *        smtp_password, from_address)
     * @param callable|null $imapWire the EmailImapClient wire transport
     *        (fn(string $command): string[]); null speaks real sockets.
     * @param callable|null $mailerFactory fn(): \PHPMailer\PHPMailer\PHPMailer
     *        - the factory builds the transport per send(); the default
     *        builds one configured from the account credentials.
     */
    public function __construct(array $config, ?callable $imapWire = null, ?callable $mailerFactory = null)
    {
        $this->config = $config;
        $this->imapWire = $imapWire;
        $this->mailerFactory = $mailerFactory;
    }

    /**
     * The connection handshake: IMAP connect + LOGIN (the SMTP side is
     * per-send, PHPMailer connects when send() runs). True when the
     * mailbox accepts the credentials; the session stays open for the
     * polls.
     */
    public function connect(): bool
    {
        $this->lastError = '';
        $client = $this->openClient();
        if ($client === null) return false;
        return true;
    }

    public function receive(): array
    {
        $this->lastError = '';
        $client = $this->client ?? $this->openClient();
        if ($client === null) return [];

        $uids = $client->searchUnseen();
        if ($uids === null) {
            // The session is likely dead - drop it so the next poll reconnects.
            $this->lastError = $client->lastError();
            $this->client = null;
            return [];
        }

        $messages = [];
        foreach ($uids as $uid) {
            $raw = $client->fetchRaw($uid);
            if ($raw === null) {
                $this->lastError = $client->lastError();
                continue;
            }
            $client->markSeen($uid);
            $message = $this->normalize($raw);
            if ($message !== null) $messages[] = $message;
        }
        return $messages;
    }

    public function send(string $recipient, string $subject, string $body, array $attachments = []): bool
    {
        $this->lastError = '';
        $this->lastOutboundId = '';
        if ($recipient === '') return $this->fail('send refused: the recipient is empty.');
        if ((string)($this->config['from_address'] ?? '') === '') return $this->fail('send refused: the account carries no from_address.');
        if (trim($body) === '' && $attachments === []) return $this->fail('send refused: no body and no attachments.');
        $mailer = $this->buildMailer();
        try {
            $mailer->setFrom((string)($this->config['from_address'] ?? ''));
            $mailer->addAddress($recipient);
            $mailer->Subject = $subject;
            $mailer->Body = $body;
            $mailer->CharSet = 'UTF-8';
            $mailer->isHTML(false);
            foreach ($attachments as $attachment) {
                if (!is_array($attachment) || !isset($attachment['name'], $attachment['content'])
                    || !is_string($attachment['name']) || !is_string($attachment['content'])) continue;
                $mailer->addStringAttachment(
                    $attachment['content'],
                    $attachment['name'],
                    'base64',
                    is_string($attachment['content_type'] ?? null) && $attachment['content_type'] !== ''
                        ? $attachment['content_type'] : 'application/octet-stream'
                );
            }
            if (!$mailer->send()) return $this->fail('SMTP send failed: ' . $mailer->ErrorInfo);
            // The generated Message-ID is what a reply names in In-Reply-To /
            // References - the follow-up matcher's (#64) recorded-side key.
            $this->lastOutboundId = $mailer->getLastMessageID();
            return true;
        } catch (\PHPMailer\PHPMailer\Exception $e) {
            return $this->fail('SMTP send failed: ' . $e->getMessage());
        } catch (\Throwable $e) {
            return $this->fail('SMTP send failed: ' . $e->getMessage());
        }
    }

    /** The Message-ID of the last successful send ('' when none) - task #24's outbound ledger input. */
    public function lastOutboundId(): string
    {
        return $this->lastOutboundId;
    }

    /** The reason the last false / [] answer happened ('' when none). */
    public function lastError(): string
    {
        return $this->lastError;
    }

    /** Opens, logs into and selects the mailbox; null (and lastError) on failure. */
    private function openClient(): ?EmailImapClient
    {
        $host = (string)($this->config['imap_host'] ?? '');
        $user = (string)($this->config['imap_user'] ?? '');
        if ($host === '' || $user === '') return $this->failNull('the account config carries no IMAP host or user.');
        $client = new EmailImapClient($this->imapWire);
        $port = (int)($this->config['imap_port'] ?? 993);
        if (!$client->connect($host, $port > 0 ? $port : 993, true)) {
            $this->lastError = 'IMAP connect failed: ' . $client->lastError();
            return null;
        }
        if (!$client->login($user, (string)($this->config['imap_password'] ?? ''))) {
            $this->lastError = 'IMAP login failed: ' . $client->lastError();
            return null;
        }
        $mailbox = (string)($this->config['imap_mailbox'] ?? '') ?: 'INBOX';
        if (!$client->select($mailbox)) {
            $this->lastError = 'IMAP select failed: ' . $client->lastError();
            return null;
        }
        $this->client = $client;
        return $client;
    }

    private function buildMailer(): \PHPMailer\PHPMailer\PHPMailer
    {
        if ($this->mailerFactory !== null) return ($this->mailerFactory)();
        $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mailer->isSMTP();
        $mailer->Host = (string)($this->config['smtp_host'] ?? '');
        $mailer->Port = (int)($this->config['smtp_port'] ?? 587);
        $user = (string)($this->config['smtp_user'] ?? '');
        $pass = (string)($this->config['smtp_password'] ?? '');
        if ($user !== '') {
            $mailer->SMTPAuth = true;
            $mailer->Username = $user;
            $mailer->Password = $pass;
        }
        return $mailer;
    }

    /**
     * One raw RFC 822 message -> one MessengerMessage, or null when even
     * the headers cannot be read (the poison-message escape: the message
     * stays seen, the poll moves on).
     */
    private function normalize(string $raw): ?MessengerMessage
    {
        $split = $this->splitHeaders($raw);
        if ($split === null) return $this->failNull('a fetched message carries no header block.');
        [$headerBlock, $bodyBlock] = $split;
        $headers = $this->parseHeaders($headerBlock);
        $sender = $this->firstAddress($headers['from'] ?? '');
        $subject = $this->decodeHeader((string)($headers['subject'] ?? ''));
        $parsed = $this->parseBody($bodyBlock, $headers, 0);
        // The poison-message escape: a message whose headers carried nothing
        // readable cannot reach a pipeline - mark seen, skip, log.
        if (($headers['from'] ?? '') === '' && ($headers['subject'] ?? '') === '' && ($headers['message-id'] ?? '') === '') {
            return $this->failNull('a fetched message carries no usable headers.');
        }
        return MessengerMessage::fromArray([
            'sender' => $sender,
            'subject' => $subject,
            'body' => $parsed['body'],
            'attachments' => $parsed['attachments'],
            'externalId' => trim((string)($headers['message-id'] ?? '')),
            'authResult' => trim((string)($headers['authentication-results'] ?? '')),
            'autoReplyMarkers' => array_filter([
                'Auto-Submitted' => trim((string)($headers['auto-submitted'] ?? '')),
                'Precedence' => trim((string)($headers['precedence'] ?? '')),
                'List-Id' => trim((string)($headers['list-id'] ?? '')),
            ], fn(string $v): bool => $v !== ''),
            'inReplyTo' => trim((string)($headers['in-reply-to'] ?? '')),
            'references' => trim((string)($headers['references'] ?? '')),
            'originName' => $this->displayName($headers['from'] ?? ''),
        ]);
    }

    /** Splits the raw message into [headers, body] at the first blank line. */
    private function splitHeaders(string $raw): ?array
    {
        foreach (["\r\n\r\n", "\n\n"] as $sep) {
            $pos = strpos($raw, $sep);
            if ($pos !== false) return [substr($raw, 0, $pos), substr($raw, $pos + strlen($sep))];
        }
        // Headers only, no body (an RFC 822 corner): treat the rest as headers.
        return $raw === '' ? null : [$raw, ''];
    }

    /**
     * Unfolds continuation lines and lowercases the keys: one header name
     * -> its raw value; a repeated header keeps the LAST occurrence (the
     * RFC 5322 order the senders rely on).
     *
     * @return array<string, string>
     */
    private function parseHeaders(string $block): array
    {
        $headers = [];
        foreach (preg_split('/\r\n|\n/', $block) ?: [] as $line) {
            if ($line === '') continue;
            if (($line[0] === ' ' || $line[0] === "\t") && $headers !== []) {
                $last = array_key_last($headers);
                $headers[$last] .= ' ' . trim($line);
                continue;
            }
            $colon = strpos($line, ':');
            if ($colon === false) continue;
            $headers[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
        }
        return $headers;
    }

    /** The Content-Type header -> [type, params] (boundary, charset, name). */
    private function contentTypeOf(string $header): array
    {
        $parts = explode(';', $header);
        $type = strtolower(trim(array_shift($parts) ?: ''));
        $params = [];
        foreach ($parts as $part) {
            $eq = strpos($part, '=');
            if ($eq === false) continue;
            $key = strtolower(trim(substr($part, 0, $eq)));
            $value = trim(substr($part, $eq + 1), " \t\"");
            if ($key !== '') $params[$key] = $value;
        }
        return [$type, $params];
    }

    /**
     * Walks one MIME body: a multipart container splits on its boundary and
     * recurses (depth-capped), a leaf decodes (base64 / quoted-printable)
     * and lands as the text body or an attachment.
     *
     * @return array{body: string, attachments: array<int, array{name: string, content: string, content_type?: string}>}
     */
    private function parseBody(string $body, array $headers, int $depth): array
    {
        $out = ['body' => '', 'attachments' => []];
        if ($depth > self::MAX_MIME_DEPTH) return $out;
        [$type, $params] = $this->contentTypeOf($headers['content-type'] ?? '');
        if (str_starts_with($type, 'multipart/') && isset($params['boundary'])) {
            foreach ($this->splitParts($body, $params['boundary']) as $part) {
                $partSplit = $this->splitHeaders($part);
                if ($partSplit === null) continue;
                [$partHeaderBlock, $partBody] = $partSplit;
                $partHeaders = $this->parseHeaders($partHeaderBlock);
                $inner = $this->parseBody($partBody, $partHeaders, $depth + 1);
                if ($out['body'] === '') $out['body'] = $inner['body'];
                $out['attachments'] = array_merge($out['attachments'], $inner['attachments']);
            }
            return $out;
        }

        $encoding = strtolower(trim(explode(';', (string)($headers['content-transfer-encoding'] ?? ''))[0] ?? ''));
        $decoded = $this->decodeBody($body, $encoding);
        [$disposition, $dispositionParams] = $this->contentTypeOf($headers['content-disposition'] ?? '');
        $filename = $dispositionParams['filename'] ?? ($params['name'] ?? '');
        $isAttachment = $disposition === 'attachment' || $filename !== '';
        if ($isAttachment) {
            $out['attachments'][] = [
                'name' => $filename !== '' ? $filename : 'attachment',
                'content' => $decoded,
                'content_type' => $type !== '' ? $type : 'application/octet-stream',
            ];
            return $out;
        }
        if (str_starts_with($type, 'text/') && $out['body'] === '') {
            $out['body'] = $decoded;
        }
        return $out;
    }

    /** Splits a multipart body on its boundary into the raw part strings. */
    private function splitParts(string $body, string $boundary): array
    {
        $lines = preg_split('/\r\n|\n/', $body) ?: [];
        $parts = [];
        $current = null;
        $open = '--' . $boundary;
        $close = $open . '--';
        foreach ($lines as $line) {
            // RFC 2046: the delimiter is the WHOLE line - '--'boundary or
            // '--'boundary'--', optionally followed by linear whitespace
            // only. A line that merely STARTS with the delimiter ('--XYZX'
            // under boundary 'XYZ' - attacker-chosen on hostile inbound
            // mail) is body text, never a split point (task #22 review).
            $probe = rtrim($line);
            if ($probe === $open || $probe === $close) {
                if ($current !== null) $parts[] = implode(self::CRLF, $current);
                $current = [];
                if ($probe === $close) break;
                continue;
            }
            if ($current !== null) $current[] = $line;
        }
        if ($current !== null && $current !== []) $parts[] = implode(self::CRLF, $current);
        return $parts;
    }

    /** Decodes one leaf body per its Content-Transfer-Encoding. */
    private function decodeBody(string $body, string $encoding): string
    {
        if ($encoding === 'base64') return base64_decode(preg_replace('/\s+/', '', $body) ?: '', true) ?: '';
        if ($encoding === 'quoted-printable') return quoted_printable_decode($body);
        return $body;
    }

    /** The first address out of a From-style header (display names dropped). */
    private function firstAddress(string $header): string
    {
        if (preg_match('/<([^>]+)>/', $header, $m) === 1) return trim($m[1]);
        $header = trim(explode(',', $header)[0] ?? '');
        return $header;
    }

    /** The display name out of a From-style header ('' when it names no display name) - the intake pipeline's requester name (task #24). */
    private function displayName(string $header): string
    {
        if (preg_match('/^\s*"?([^"<]+?)"?\s*<[^>]*>\s*$/', $header, $m) === 1) return trim($m[1]);
        return '';
    }

    /** Decodes RFC 2047 encoded-words (=?UTF-8?B?...?=) into plain text. */
    private function decodeHeader(string $value): string
    {
        $decoded = mb_decode_mimeheader($value);
        return $decoded === false || $decoded === null ? $value : $decoded;
    }

    private function fail(string $reason): bool
    {
        $this->lastError = $reason;
        return false;
    }

    private function failNull(string $reason): ?MessengerMessage
    {
        $this->lastError = $reason;
        return null;
    }
}
