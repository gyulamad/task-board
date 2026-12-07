<?php
declare(strict_types=1);

/**
 * The email adapter's IMAP receive transport (task #62, sub-task of the
 * connector epic #18) - the receive-side half of the spec v4 section 5a
 * "vendored email client" decision.
 *
 * WHY IN-HOUSE: the spec asked for a small third-party IMAP/SMTP client.
 * The SMTP/compose half is the vendored PHPMailer (src/PHPMailer/). The
 * IMAP half has no third-party option that fits this deployment: every
 * pure-PHP IMAP client measured (webklex/php-imap, laminas-mail,
 * DirectoryTree/ImapEngine, SSilence/php-imap-client) either requires
 * ext-imap or drags 116-280 dependency files, and the updater's allowlist
 * refuses file lists longer than 200 entries (updater.php,
 * tb_update_allowlist_from_source) - a full vendor could never ship. The
 * client is therefore a compact RFC 3501 subset: one file, zero
 * dependencies, the exact command set the inbound pipeline (#22/#24)
 * polls a mailbox with.
 *
 * Protocol subset: CAPABILITY handshake on connect, LOGIN, STARTTLS (the
 * default socket transport also speaks implicit TLS via ssl://), SELECT,
 * UID SEARCH UNSEEN, UID FETCH BODY.PEEK[] (the raw RFC 822 source, MIME
 * normalization is the adapter's job per spec v4 section 5/13 item 5),
 * UID STORE +FLAGS (\Seen), CLOSE and LOGOUT.
 *
 * Transport injection: the constructor takes an optional wire callable -
 * fn(string $command): string[] - one IMAP command in, the response
 * segments out in wire order: untagged lines ('* ...'), then the exact
 * literal payload of any {N} byte counter, then the tagged completion
 * line. An empty command means "read the server greeting". The default
 * transport speaks real sockets (implicit TLS by default, STARTTLS
 * available), the tests inject a scripted wire and negotiate the whole
 * session without network.
 *
 * Failure posture matches the messenger abstraction's contract: the
 * client NEVER throws for the plain states - a refused command, a NO/BAD
 * completion or a broken socket answers false / [] / null and the
 * reason sits in lastError() for the caller to surface.
 */
final class EmailImapClient
{
    private const CRLF = "\r\n";
    private const READ_TIMEOUT_SECONDS = 15;

    /** @var callable(string): string[]|null the transport; null until connect() wires the socket one */
    private $wire = null;

    /** @var resource|null the live socket (default transport only) */
    private $stream = null;

    private int $tagSeq = 0;
    private string $lastError = '';

    /**
     * @param callable|null $wire the transport: fn(string $command): string[] -
     *        the command rides WITH its client tag (the client prefixes it),
     *        the segments return in wire order with the tagged completion
     *        last. null wires the real socket transport at connect() time.
     */
    public function __construct(?callable $wire = null)
    {
        $this->wire = $wire;
    }

    /**
     * The connection handshake: opens the transport when none is injected,
     * reads the greeting and rounds a CAPABILITY trip - the minimum proof
     * that the far end speaks IMAP. $implicitTls prefixes the host with
     * ssl:// (IMAPS, port 993); a plain 143 host uses starttls() after a
     * tls=false connect.
     */
    public function connect(string $host, int $port = 993, bool $implicitTls = true): bool
    {
        if ($this->wire === null && !$this->openSocket($host, $port, $implicitTls)) return false;
        $greeting = $this->segments('');
        if ($greeting === null) return false;
        $first = $greeting[0] ?? '';
        if (!str_starts_with($first, '* OK') && !str_starts_with($first, '* PREAUTH')) {
            return $this->fail('the server greeted with neither OK nor PREAUTH: ' . $first);
        }
        return $this->capability() !== null;
    }

    /**
     * Explicit STARTTLS on a plain-text connection: the STARTTLS command,
     * then the TLS handshake on the live socket. Only the socket transport
     * can negotiate TLS - an injected wire has no stream to enable.
     */
    public function starttls(): bool
    {
        if ($this->stream === null) return $this->fail('STARTTLS needs the socket transport.');
        if (!$this->command('STARTTLS')) return false;
        $enabled = stream_socket_enable_crypto($this->stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        if ($enabled !== true) return $this->fail('the TLS handshake failed after STARTTLS.');
        return true;
    }

    public function login(string $user, string $pass): bool
    {
        // The quoted form is enough for the connector's own accounts: the
        // credentials come from the account config, never free user input.
        foreach (['user' => $user, 'password' => $pass] as $what => $value) {
            if (preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                return $this->fail('LOGIN refused: the ' . $what . ' carries control characters (RFC 3501 forbids CR/LF in quoted strings - they would inject wire commands).');
            }
        }
        $escape = static fn(string $value): string => str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
        return $this->command('LOGIN "' . $escape($user) . '" "' . $escape($pass) . '"');
    }

    public function select(string $mailbox = 'INBOX'): bool
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $mailbox) === 1) {
            return $this->fail('SELECT refused: the mailbox name carries control characters (RFC 3501 forbids CR/LF in quoted strings - they would inject wire commands).');
        }
        $escape = static fn(string $value): string => str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
        return $this->command('SELECT "' . $escape($mailbox) . '"');
    }

    /**
     * The message numbers the mailbox holds unseen, as returned by
     * UID SEARCH UNSEEN - [] is a normal empty mailbox, not an error.
     *
     * @return int[]|null null when the exchange failed
     */
    public function searchUnseen(): ?array
    {
        $segments = $this->exchange('UID SEARCH UNSEEN');
        if ($segments === null) return null;
        $uids = [];
        foreach ($segments as $segment) {
            if (!str_starts_with($segment, '* SEARCH')) continue;
            foreach (preg_split('/\s+/', trim(substr($segment, 8))) as $uid) {
                if ($uid !== '' && ctype_digit($uid)) $uids[] = (int)$uid;
            }
        }
        return $uids;
    }

    /**
     * The raw RFC 822 source of one message (BODY.PEEK[] - the fetch never
     * disturbs the unread state; the caller marks seen explicitly).
     *
     * @return string|null null when the exchange failed
     */
    public function fetchRaw(int $uid): ?string
    {
        $segments = $this->exchange('UID FETCH ' . $uid . ' (UID BODY.PEEK[])');
        if ($segments === null) return null;
        $total = count($segments);
        for ($i = 0; $i < $total; $i++) {
            // The RFC 3501 literal counter always ends the line: ... BODY[] {61})
            if (preg_match('/\{(\d+)\}\)?$/', $segments[$i], $m) !== 1) continue;
            // The literal payload rides as the next segment(s) - the socket
            // transport can hand a big literal over in several reads, the
            // segment list carries it chunked. Accumulate to the counter.
            $need = (int)$m[1];
            $bytes = '';
            for ($j = $i + 1; $j < $total && strlen($bytes) < $need; $j++) $bytes .= $segments[$j];
            if (strlen($bytes) < $need) return $this->failNull('the FETCH literal is short.');
            return substr($bytes, 0, $need);
        }
        return $this->failNull('the FETCH answer carries no BODY[] literal.');
    }

    public function markSeen(int $uid): bool
    {
        return $this->command('UID STORE ' . $uid . ' +FLAGS (\Seen)');
    }

    public function close(): bool
    {
        return $this->command('CLOSE');
    }

    public function logout(): bool
    {
        return $this->command('LOGOUT');
    }

    /** The reason the last false / [] / null answer happened ('' when none). */
    public function lastError(): string
    {
        return $this->lastError;
    }

    /** One command, boolean answer - the plain-state helper the callers use. */
    private function command(string $command): bool
    {
        return $this->exchange($command) !== null;
    }

    /**
     * Sends one command and validates the tagged completion. Returns the
     * response segments (untagged lines + literal payloads, tagged line
     * last) or null when the transport broke, the completion is NO/BAD or
     * the tag never came back.
     *
     * @return string[]|null
     */
    private function exchange(string $command): ?array
    {
        $this->lastError = '';
        $tag = 'a' . (++$this->tagSeq);
        $segments = ($this->wire)($tag . ' ' . $command);
        if (!is_array($segments)) return $this->failNull('the transport broke.');
        $status = $this->taggedStatus($segments, $tag);
        if ($status === null) return $this->failNull('no tagged completion for ' . $tag . '.');
        if ($status !== 'OK') return $this->failNull($segments[count($segments) - 1]);
        return $segments;
    }

    /** CAPABILITY round-trip -> the capability string, null on failure. */
    private function capability(): ?string
    {
        $segments = $this->exchange('CAPABILITY');
        if ($segments === null) return null;
        foreach ($segments as $segment) {
            if (str_starts_with($segment, '* CAPABILITY')) return trim(substr($segment, 13));
        }
        return $this->failNull('the CAPABILITY answer carries no * CAPABILITY line.');
    }

    /**
     * The tagged line's verdict: OK / NO / BAD, null when the segments
     * never carry the tag (a broken exchange).
     */
    private function taggedStatus(array $segments, string $tag): ?string
    {
        $last = $segments[count($segments) - 1] ?? '';
        if (!str_starts_with($last, $tag . ' ')) return null;
        $verdict = strtoupper(substr($last, strlen($tag) + 1));
        foreach (['OK', 'NO', 'BAD'] as $known) {
            if (str_starts_with($verdict, $known)) return $known;
        }
        return null;
    }

    /** Reads the greeting segment list (the wire's empty-command form). */
    private function segments(string $command): ?array
    {
        $this->lastError = '';
        $segments = ($this->wire)($command);
        if (!is_array($segments)) return $this->failNull('the transport broke.');
        return $segments;
    }

    private function openSocket(string $host, int $port, bool $implicitTls): bool
    {
        $transport = ($implicitTls ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $stream = @stream_socket_client($transport, $errno, $errstr, self::READ_TIMEOUT_SECONDS);
        if ($stream === false) return $this->fail('the socket to ' . $transport . ' failed: ' . $errstr);
        stream_set_timeout($stream, self::READ_TIMEOUT_SECONDS);
        $this->stream = $stream;
        $this->wire = fn(string $command): array => $this->socketExchange($command);
        return true;
    }

    /**
     * The default socket transport: writes one command, reads untagged
     * lines and literal payloads until this command's tagged line.
     * An empty command just reads the greeting.
     *
     * @return string[]
     */
    private function socketExchange(string $command): array
    {
        $segments = [];
        if ($command === '') {
            $line = fgets($this->stream);
            if ($line !== false) $segments[] = rtrim($line, "\r\n");
            return $segments;
        }
        fwrite($this->stream, $command . self::CRLF);
        $tag = strtok($command, ' ');
        while (true) {
            $line = fgets($this->stream);
            if ($line === false) return array_merge($segments, [$tag . ' BAD stream closed']);
            $line = rtrim($line, "\r\n");
            if (preg_match('/\{(\d+)\}\)?$/', $line, $m) === 1) {
                $segments[] = $line;
                // A blocking fread may still return fewer bytes than asked
                // (a socket read returns what the kernel buffer holds) - a
                // mail with attachments is routinely bigger than one read.
                // Accumulate until the counter is met or the stream dies.
                $need = (int)$m[1];
                $bytes = '';
                while (strlen($bytes) < $need) {
                    $chunk = fread($this->stream, $need - strlen($bytes));
                    if ($chunk === false || $chunk === '') break;
                    $bytes .= $chunk;
                }
                $segments[] = $bytes;
                continue;
            }
            $segments[] = $line;
            if (str_starts_with($line, $tag . ' ')) return $segments;
        }
    }

    private function fail(string $reason): bool
    {
        $this->lastError = $reason;
        return false;
    }

    /** The fail() twin for the nullable answers - records the reason, answers null. */
    private function failNull(string $reason): ?bool
    {
        $this->lastError = $reason;
        return null;
    }
}
