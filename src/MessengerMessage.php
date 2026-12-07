<?php
declare(strict_types=1);

/**
 * One normalized inbound messenger message (task #20, sub-task of #18).
 *
 * The value object the MessengerInterface::receive() contract returns, so
 * the inbound pipeline (#24) consumes one shape no matter which adapter
 * produced the message: an email with MIME parts and a telegram update
 * both arrive as sender + subject + body + attachments. Attachments ride
 * in memory as raw bytes with their file name and content type - the
 * pipeline hands them to the same attachment store the board's own
 * uploads use, and the outbound pipeline (#25) packs them again in the
 * ['name', 'content', 'content_type'] shape MessengerInterface::send()
 * takes, so a reply can carry back exactly what arrived.
 */
final class MessengerMessage
{
    /**
     * @param string $sender   the address / chat identifier the reply goes back to
     * @param string $subject  the message subject ('' when the service has none - telegram)
     * @param string $body     the message text body
     * @param array<int, array{name: string, content: string, content_type?: string}> $attachments
     * @param string $externalId      the adapter's stable message id (email Message-ID,
     *                                telegram update id) - spec v4 section 5
     * @param string $authResult      the raw Authentication-Results header the email
     *                                adapter received (loop-guard input, spec v4 section 10)
     * @param array<string, string> $autoReplyMarkers the raw auto-mail headers the email
     *                                adapter received (Auto-Submitted, Precedence, List-Id -
     *                                loop-guard input, spec v4 section 10)
     * @param string $inReplyTo      the raw In-Reply-To header (follow-up matching, v4 item 9)
     * @param string $references     the raw References header (follow-up matching, v4 item 9)
     * @param string $originName     the sender's display name when the service carries one
     *                                (email From display name, telegram first/last name) - the
     *                                "Requester" origin the intake pipeline (#24, v4 item 9)
     *                                stores with the ticket; '' when the service has none
     * @param string $replyTo       the inbound reply-to id the service carries (the
     *                                telegram reply_to_message message_id) - the follow-up
     *                                gate's ledger match key (task #64, v4 item 9). Rides
     *                                fromArray-only: the v4 section 5 toArray shape stays
     *                                pinned and unchanged
     */
    public function __construct(
        private string $sender,
        private string $subject,
        private string $body,
        private array $attachments = [],
        private string $externalId = '',
        private string $authResult = '',
        private array $autoReplyMarkers = [],
        private string $inReplyTo = '',
        private string $references = '',
        private string $originName = '',
        private string $replyTo = ''
    ) {
    }

    public function sender(): string
    {
        return $this->sender;
    }

    public function subject(): string
    {
        return $this->subject;
    }

    public function body(): string
    {
        return $this->body;
    }

    /** @return array<int, array{name: string, content: string, content_type?: string}> */
    public function attachments(): array
    {
        return $this->attachments;
    }

    /** The adapter's stable message id ('' when the service has none). */
    public function externalId(): string
    {
        return $this->externalId;
    }

    /** The raw Authentication-Results header ('' when the service has none). */
    public function authResult(): string
    {
        return $this->authResult;
    }

    /** The raw auto-mail headers the message carries ([] when none). */
    public function autoReplyMarkers(): array
    {
        return $this->autoReplyMarkers;
    }

    /** The raw In-Reply-To header ('' when none - follow-up matching, v4 item 9). */
    public function inReplyTo(): string
    {
        return $this->inReplyTo;
    }

    /** The raw References header ('' when none - follow-up matching, v4 item 9). */
    public function references(): string
    {
        return $this->references;
    }

    /** The sender's display name when the service carries one ('' when none - task #24). */
    public function originName(): string
    {
        return $this->originName;
    }

    /** The inbound reply-to id the service carries ('' when none - task #64): the telegram reply_to_message message_id, the follow-up gate's ledger match key. */
    public function replyTo(): string
    {
        return $this->replyTo;
    }

    /**
     * Builds the message from an adapter's raw normalized array - the
     * shape the field docs above describe. Unknown keys are ignored (an
     * adapter carrying extra metadata stays compatible), missing keys
     * fall back to empty, and a non-array attachments field becomes no
     * attachments: a malformed inbound payload degrades to an empty
     * field instead of a TypeError in the pipeline.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $attachments = isset($data['attachments']) && is_array($data['attachments'])
            ? array_values(array_filter(
                $data['attachments'],
                fn(mixed $a): bool => is_array($a) && isset($a['name'], $a['content']) && is_string($a['name']) && is_string($a['content'])
            ))
            : [];
        $markers = isset($data['autoReplyMarkers']) && is_array($data['autoReplyMarkers'])
            ? array_filter(
                $data['autoReplyMarkers'],
                fn(mixed $v, mixed $k): bool => is_string($v) && is_string($k) && $v !== '' && $k !== '',
                ARRAY_FILTER_USE_BOTH
            )
            : [];
        return new self(
            isset($data['sender']) && is_string($data['sender']) ? $data['sender'] : '',
            isset($data['subject']) && is_string($data['subject']) ? $data['subject'] : '',
            isset($data['body']) && is_string($data['body']) ? $data['body'] : '',
            $attachments,
            isset($data['externalId']) && is_string($data['externalId']) ? $data['externalId'] : '',
            isset($data['authResult']) && is_string($data['authResult']) ? $data['authResult'] : '',
            $markers,
            isset($data['inReplyTo']) && is_string($data['inReplyTo']) ? $data['inReplyTo'] : '',
            isset($data['references']) && is_string($data['references']) ? $data['references'] : '',
            isset($data['originName']) && is_string($data['originName']) ? $data['originName'] : '',
            isset($data['replyTo']) && is_string($data['replyTo']) ? $data['replyTo'] : ''
        );
    }

    /**
     * The plain array shape the send() contract takes (and the tests pin):
     * the round trip fromArray() -> toArray() carries sender, subject,
     * body, every attachment and the v4 section 5 metadata through
     * unchanged.
     *
     * @return array{sender: string, subject: string, body: string, attachments: array<int, array{name: string, content: string, content_type?: string}>, externalId: string, authResult: string, autoReplyMarkers: array<string, string>, inReplyTo: string, references: string, originName: string}
     */
    public function toArray(): array
    {
        return [
            'sender' => $this->sender,
            'subject' => $this->subject,
            'body' => $this->body,
            'attachments' => $this->attachments,
            'externalId' => $this->externalId,
            'authResult' => $this->authResult,
            'autoReplyMarkers' => $this->autoReplyMarkers,
            'inReplyTo' => $this->inReplyTo,
            'references' => $this->references,
            'originName' => $this->originName,
        ];
    }
}
