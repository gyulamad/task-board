<?php
declare(strict_types=1);

/**
 * The messenger abstraction's adapter contract (task #20, sub-task of the
 * connector epic #18).
 *
 * The spec draft on #18 (spec_connector_mvp.md) fixes the shape: ONE
 * interface, the adapters behind it (email - IMAP in / SMTP out, telegram -
 * Bot API getUpdates in / sendMessage + sendDocument out), inbound messages
 * and outbound replies BOTH carrying attachments. Everything the pipelines
 * (#24 inbound, #25 outbound) and the adapters themselves (#22, #23) need
 * from a messenger is expressed here, so the pipelines can be written
 * against the contract before any real adapter exists.
 *
 * The contract in one line: an adapter CONNECTS to its service, RECEIVEs
 * normalized inbound messages (attachments included) and SENDs a reply to
 * one recipient (attachments included). Nothing more - no chat commands, no
 * sender identity mapping, no routing inside the adapter; those are
 * deliberately post-MVP per the spec, and the routing itself is the
 * account configuration this task stores (src/messenger.php).
 *
 *receive() returns MessengerMessage value objects so a malformed remote
 * payload can never leak raw shape into the pipelines: the adapters
 * normalize, the pipelines consume.
 */
interface MessengerInterface
{
    /**
     * Establishes the adapter's connection to its service (IMAP+SMTP
     * login for the email adapter, a getUpdates handshake for the
     * telegram one). Returns true when the service is reachable and the
     * credentials were accepted; false when it is not. An adapter that
     * cannot connect never throws for the plain state - the callers
     * branch on the boolean and surface the account's own error text.
     */
    public function connect(): bool;

    /**
     * Polls the adapter's inbound stream once and returns the new
     * messages as a list of MessengerMessage value objects - sender,
     * subject, body and every attachment with its name, bytes and content
     * type. An empty poll answers [] (no new messages is a normal state,
     * not an error). The adapter owns the normalization: whatever the
     * service delivered (MIME parts, telegram documents) comes out here
     * in the one shape the pipelines know.
     *
     * @return MessengerMessage[]
     */
    public function receive(): array;

    /**
     * Sends one outbound message to one recipient through the adapter's
     * service: subject and body as text, attachments as a list of
     * ['name' => string, 'content' => string (bytes), 'content_type' =>
     * string] arrays - the same attachment shape MessengerMessage
     * carries inbound, so a reply can return exactly what arrived.
     * Returns true when the service accepted the message; false when it
     * did not (unreachable service, rejected recipient or attachment).
     *
     * @param array<int, array{name: string, content: string, content_type?: string}> $attachments
     */
    public function send(string $recipient, string $subject, string $body, array $attachments = []): bool;
}
