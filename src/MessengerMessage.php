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
     */
    public function __construct(
        private string $sender,
        private string $subject,
        private string $body,
        private array $attachments = []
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
        return new self(
            isset($data['sender']) && is_string($data['sender']) ? $data['sender'] : '',
            isset($data['subject']) && is_string($data['subject']) ? $data['subject'] : '',
            isset($data['body']) && is_string($data['body']) ? $data['body'] : '',
            $attachments
        );
    }

    /**
     * The plain array shape the send() contract takes (and the tests pin):
     * the round trip fromArray() -> toArray() carries sender, subject,
     * body and every attachment through unchanged.
     *
     * @return array{sender: string, subject: string, body: string, attachments: array<int, array{name: string, content: string, content_type?: string}>}
     */
    public function toArray(): array
    {
        return [
            'sender' => $this->sender,
            'subject' => $this->subject,
            'body' => $this->body,
            'attachments' => $this->attachments,
        ];
    }
}
