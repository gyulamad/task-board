<?php
declare(strict_types=1);

require_once __DIR__ . '/MessengerInterface.php';
require_once __DIR__ . '/MessengerMessage.php';

/**
 * The messenger abstraction's configuration layer (task #20, sub-task of
 * the connector epic #18).
 *
 * The interface (MessengerInterface.php) and the normalized inbound
 * message (MessengerMessage.php) define WHAT a messenger is; this file
 * defines HOW the board stores and validates the accounts that drive one:
 * the adapter registry (which adapter types exist and which credentials
 * each one needs), the account record validation (credentials checked
 * against the picked adapter's field specs, routing checked against the
 * department -> workflow -> start status chain) and the persistence
 * (messenger_accounts). The admin pages in index.php render and save
 * through the functions here; the pipelines (#24 inbound, #25 outbound)
 * and the adapters (#22 email, #23 telegram) read the same records, so
 * one validation decides what the whole connector may run with.
 *
 * The MVP routing model per the spec draft on #18: one account belongs to
 * one adapter type, carries the credentials that type needs, and routes
 * into exactly one department -> workflow -> start status chain. Multiple
 * accounts per adapter type are the normal state (contact@example.com to
 * Marketing, support@example.com to Operations); routing rules INSIDE one
 * account are deliberately post-MVP.
 */

/**
 * The adapter registry: every adapter type the board can configure, with
 * the credential fields it needs. The adapters themselves land with their
 * own tasks (#22 email, #23 telegram) - the registry is what the config
 * schema validates against TODAY, so an account is always configured for
 * an adapter the board knows about.
 *
 * Field specs: name (the credentials key), label (the form + error text),
 * required, kind (text | email | number | secret - secret fields render
 * as password inputs and are never echoed back), max (character cap) and
 * min/max for numbers. The specs are the single source of truth for the
 * form render, the JS adapter switch, the validation and the tests.
 *
 * @return array<string, array{label: string, fields: array<string, array{label: string, required: bool, kind: string, max: int, min?: int}>}>
 */
function tb_messenger_adapter_types(): array
{
    return [
        'email' => [
            'label' => 'Email (IMAP in / SMTP out)',
            'fields' => [
                'imap_host' => ['label' => 'IMAP host', 'required' => true, 'kind' => 'text', 'max' => 200],
                'imap_port' => ['label' => 'IMAP port', 'required' => true, 'kind' => 'number', 'max' => 5, 'min' => 1],
                'imap_user' => ['label' => 'IMAP user', 'required' => true, 'kind' => 'text', 'max' => 200],
                'imap_password' => ['label' => 'IMAP password', 'required' => true, 'kind' => 'secret', 'max' => 200],
                'imap_mailbox' => ['label' => 'IMAP mailbox', 'required' => false, 'kind' => 'text', 'max' => 200],
                'smtp_host' => ['label' => 'SMTP host', 'required' => true, 'kind' => 'text', 'max' => 200],
                'smtp_port' => ['label' => 'SMTP port', 'required' => true, 'kind' => 'number', 'max' => 5, 'min' => 1],
                'smtp_user' => ['label' => 'SMTP user', 'required' => true, 'kind' => 'text', 'max' => 200],
                'smtp_password' => ['label' => 'SMTP password', 'required' => true, 'kind' => 'secret', 'max' => 200],
                'from_address' => ['label' => 'From address', 'required' => true, 'kind' => 'email', 'max' => 200],
                // The safety-guard limits (task #63, spec v4 section 10):
                // optional numbers with the guard defaults - empty fields
                // keep the defaults, 0 on the rate limit means unlimited.
                'max_tickets_per_hour' => ['label' => 'Intake rate limit (tickets/hour per sender)', 'required' => false, 'kind' => 'number', 'max' => 4, 'min' => 0],
                'max_attachments' => ['label' => 'Max attachments per message', 'required' => false, 'kind' => 'number', 'max' => 3, 'min' => 0],
                'max_attachment_total_mb' => ['label' => 'Max attachment total size (MB)', 'required' => false, 'kind' => 'number', 'max' => 6, 'min' => 0],
            ],
        ],
        'telegram' => [
            'label' => 'Telegram (Bot API)',
            'fields' => [
                'bot_token' => ['label' => 'Bot token', 'required' => true, 'kind' => 'secret', 'max' => 200],
                'poll_interval' => ['label' => 'Poll interval (seconds)', 'required' => false, 'kind' => 'number', 'max' => 5, 'min' => 1],
                'max_tickets_per_hour' => ['label' => 'Intake rate limit (tickets/hour per sender)', 'required' => false, 'kind' => 'number', 'max' => 4, 'min' => 0],
                'max_attachments' => ['label' => 'Max attachments per message', 'required' => false, 'kind' => 'number', 'max' => 3, 'min' => 0],
                'max_attachment_total_mb' => ['label' => 'Max attachment total size (MB)', 'required' => false, 'kind' => 'number', 'max' => 6, 'min' => 0],
            ],
        ],
    ];
}

/** The human label of one adapter type, or '' for an unknown one. */
function tb_messenger_adapter_label(string $type): string
{
    $types = tb_messenger_adapter_types();
    return $types[$type]['label'] ?? '';
}

/**
 * Renders one adapter's credential fieldset: one input per registry field
 * spec, grouped under data-adapter so the edit page's adapter switch can
 * show only the picked type's fields (and the browser only posts those -
 * disabled inputs ride no submit, so the server's strict unknown-key
 * check never fires on a field the visitor could not have meant). Secret
 * fields render as password inputs and are NEVER echoed back - a failed
 * POST re-render keeps the typed text fields but always leaves the
 * secrets empty (the board's password discipline). An empty secret on a
 * save of an EXISTING account keeps the stored value (the save handler
 * merges it back before validating), so credentials do not need re-typing
 * on every unrelated edit; on a create the validation answers with the
 * friendly required-setting message when a secret was never typed.
 *
 * @param array<string, string> $values the stored (or kept) credentials of THIS adapter only
 */
function tb_messenger_credentials_fields_html(string $adapter, array $values): string
{
    $types = tb_messenger_adapter_types();
    if (!isset($types[$adapter])) return '';
    $html = '';
    foreach ($types[$adapter]['fields'] as $key => $spec) {
        $value = isset($values[$key]) && is_string($values[$key]) ? $values[$key] : '';
        $secret = $spec['kind'] === 'secret';
        $id = 'messenger-cred-' . $adapter . '-' . $key;
        $requiredAttr = !$secret && $spec['required'] ? ' required' : '';   // secrets are optional in markup: empty on edit keeps the stored one, and the validation (not the browser) answers for a create that never typed one
        $valueAttr = $secret ? '' : ' value="' . h($value) . '"';
        $kindAttrs = match ($spec['kind']) {
            'number' => ' inputmode="numeric" min="1"',
            'email' => ' inputmode="email"',
            default => '',
        };
        $help = $secret
            ? ($value !== '' || $values !== []
                ? 'Stored once, never shown again - leave empty on a save to keep the stored value.'
                : 'Stored once, never shown again.')
            : '';
        $html .= '<div class="col-md-6 mb-2">'
            . '<label class="form-label" for="' . $id . '">' . h($spec['label']) . ($spec['required'] ? '' : ' <span class="small muted">(optional)</span>') . '</label>'
            . '<input class="form-control" type="' . ($secret ? 'password' : 'text') . '" autocomplete="off" name="credentials[' . h($key) . ']" id="' . $id . '" maxlength="' . $spec['max'] . '"' . $valueAttr . $kindAttrs . $requiredAttr . '>'
            . ($help !== '' ? '<div class="form-text">' . h($help) . '</div>' : '')
            . '</div>';
    }
    return $html;
}

/**
 * Decodes a stored / posted credentials JSON payload into the plain
 * string-keyed array the validation works on. Returns null for anything
 * that is not a JSON object (invalid JSON, a bare scalar, a list) - the
 * caller turns null into the friendly "invalid JSON" error instead of
 * letting malformed config reach the adapters.
 *
 * @return array<string, string>|null
 */
function tb_messenger_credentials_decode(?string $json): ?array
{
    if ($json === null || trim($json) === '') return [];
    try {
        $decoded = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return null;
    }
    if (!is_array($decoded)) return null;
    $credentials = [];
    foreach ($decoded as $key => $value) {
        if (!is_string($key)) return null;
        $credentials[$key] = is_scalar($value) ? (string)$value : '';
    }
    return $credentials;
}

/** Encodes a credentials array back to the storage JSON. */
function tb_messenger_credentials_encode(array $credentials): string
{
    return json_encode($credentials, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * Validates one messenger account input against the registry and the
 * routing chain. Returns ['record' => normalized row, 'errors' => list
 * of full-sentence problems]; an empty errors list means the record is
 * safe to persist. Every check answers with one clear message so the
 * admin can fix the form in one pass (the board's friendly-error
 * discipline - the departments duplicate rule, the status scoped-name
 * rule) - and the unit tests pin each message.
 *
 * $input keys: name, adapter, enabled (bool), credentials (array<string,
 * string>), department_id, workflow_id, start_status_id. $id is the
 * edited account's id (0 on create) so the name-uniqueness check can
 * pass the row itself.
 *
 * @return array{record: array{name: string, adapter: string, enabled: int, credentials: string, department_id: int|null, workflow_id: int|null, start_status_id: int|null}, errors: string[]}
 */
function tb_messenger_validate_account(PDO $pdo, array $input, int $id = 0): array
{
    $errors = [];

    // --- identity ---
    $name = trim((string)($input['name'] ?? ''));
    if ($name === '') {
        $errors[] = 'The account name is required.';
    } elseif (tb_char_length($name) > 120) {
        $errors[] = 'The account name must be 120 characters or fewer.';
    } else {
        $dup = $pdo->prepare('SELECT id FROM messenger_accounts WHERE name = ? AND id <> ?');
        $dup->execute([$name, $id]);
        if ($dup->fetchColumn() !== false) {
            $errors[] = 'A messenger account with this name already exists.';
        }
    }

    // --- adapter type + credentials (checked against the picked type's specs) ---
    $types = tb_messenger_adapter_types();
    $adapter = (string)($input['adapter'] ?? '');
    if (!isset($types[$adapter])) {
        $errors[] = 'Choose a known adapter type (one of: ' . implode(', ', array_keys($types)) . ').';
        $adapter = '';
    }
    $credentials = $input['credentials'] ?? [];
    if (!is_array($credentials)) $credentials = [];
    $credentials = array_map(fn(mixed $v): string => is_scalar($v) ? trim((string)$v) : '', $credentials);
    $credentials = array_filter($credentials, fn(string $v): bool => $v !== '');
    if ($adapter !== '') {
        $specs = $types[$adapter]['fields'];
        foreach (array_diff(array_keys($credentials), array_keys($specs)) as $unknown) {
            $errors[] = 'The ' . $adapter . ' adapter does not know the setting "' . $unknown . '".';
        }
        foreach ($specs as $key => $spec) {
            $value = trim((string)($credentials[$key] ?? ''));
            if ($value === '') {
                if ($spec['required']) {
                    $errors[] = 'The ' . $spec['label'] . ' setting is required for the ' . $adapter . ' adapter.';
                }
                continue;   // an empty optional field stores nothing, never an error
            }
            if (tb_char_length($value) > $spec['max']) {
                $errors[] = 'The ' . $spec['label'] . ' setting must be ' . $spec['max'] . ' characters or fewer.';
            }
            if ($spec['kind'] === 'number') {
                if (!preg_match('/^\d+$/', $value) || (int)$value < $spec['min']) {
                    $errors[] = 'The ' . $spec['label'] . ' setting must be a whole number of at least ' . $spec['min'] . '.';
                }
            } elseif ($spec['kind'] === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'The ' . $spec['label'] . ' setting must be a valid email address.';
            }
        }
    }

    // --- routing: department -> workflow -> start status ---
    // #61 (v4 item 3): the chain is required ONLY for intake accounts -
    // accept_outsiders on means a message from anyone may open a ticket, so
    // the tickets need somewhere to land. A non-intake account (outbound
    // only: the notification sender of #66) may leave the chain empty; the
    // poller skips it without an error (tb_messenger_account_is_routable
    // answers false). Every id that IS provided still gets the consistency
    // checks, intake or not.
    $acceptOutsiders = !empty($input['accept_outsiders']) ? 1 : 0;
    $departmentId = (int)($input['department_id'] ?? 0);
    $workflowId = (int)($input['workflow_id'] ?? 0);
    $startStatusId = (int)($input['start_status_id'] ?? 0);
    if ($acceptOutsiders === 1 && $departmentId <= 0) {
        $errors[] = 'Pick the department the account routes into (required for an intake account - accept outsiders is on).';
        $departmentId = 0;
    }
    if ($acceptOutsiders === 1 && $workflowId <= 0) {
        $errors[] = 'Pick the workflow that receives the tickets (required for an intake account - accept outsiders is on).';
        $workflowId = 0;
    }
    if ($acceptOutsiders === 1 && $startStatusId <= 0) {
        $errors[] = 'Pick the start status the tickets land in (required for an intake account - accept outsiders is on).';
        $startStatusId = 0;
    }
    if ($departmentId > 0 && $workflowId > 0) {
        $wf = $pdo->prepare('SELECT department_id FROM workflows WHERE id = ?');
        $wf->execute([$workflowId]);
        $wfDepartment = $wf->fetchColumn();
        if ($wfDepartment === false) {
            $errors[] = 'The picked workflow does not exist.';
        } elseif ((int)$wfDepartment !== $departmentId) {
            $errors[] = 'The picked workflow is not filed under the picked department.';
        }
    }
    if ($workflowId > 0 && $startStatusId > 0) {
        $member = $pdo->prepare('SELECT 1 FROM workflow_statuses WHERE workflow_id = ? AND status_id = ?');
        $member->execute([$workflowId, $startStatusId]);
        if ($member->fetchColumn() === false) {
            $errors[] = 'The picked status does not belong to the picked workflow.';
        }
    }

    // --- connector config (#61, v4 item 3): default ticket type + notify target ---
    // default_ticket_type_id: optional; when set it must belong to the
    // account's routing department's catalog (the #44 department scope - the
    // exact rule tb_ticket_type_resolve enforces on the task form: the row's
    // dept_scope must equal the account's department, the department-less
    // group serving the department-less accounts). A type outside that
    // catalog is a validation error, not a silent fallback - the routed
    // ticket would carry a type its department does not offer.
    $defaultTicketTypeId = (int)($input['default_ticket_type_id'] ?? 0);
    if ($defaultTicketTypeId > 0) {
        $type = $pdo->prepare('SELECT dept_scope FROM ticket_types WHERE id = ?');
        $type->execute([$defaultTicketTypeId]);
        $typeScope = $type->fetchColumn();
        if ($typeScope === false) {
            $errors[] = 'The picked default ticket type does not exist.';
        } elseif ((int)$typeScope !== $departmentId && $departmentId > 0) {
            $errors[] = 'The picked default ticket type does not belong to the picked department.';
        } elseif ((int)$typeScope !== $departmentId) {
            $errors[] = "Pick the department before the default ticket type - the type must belong to the account's department.";
        }
    } else {
        $defaultTicketTypeId = 0;
    }
    // notify_sender_id: optional; when set it must name an existing mapped
    // sender row - the admin notification goes TO that mapped sender THROUGH
    // that sender's account (section 6; the creator decision on #66,
    // 2026-12-07, option (a)). The v4 draft's "FK messenger_senders" reading
    // stands: the #66 helper joins messenger_senders, so the UI stores the
    // same row id the helper reads - one storage semantic across the two
    // halves (AC5).
    $notifySenderId = (int)($input['notify_sender_id'] ?? 0);
    if ($notifySenderId > 0) {
        $notify = $pdo->prepare('SELECT ss.id FROM messenger_senders ss WHERE ss.id = ?');
        $notify->execute([$notifySenderId]);
        if ($notify->fetchColumn() === false) {
            $errors[] = 'The picked notification sender mapping does not exist.';
        }
    } else {
        $notifySenderId = 0;
    }

    $enabled = !empty($input['enabled']) ? 1 : 0;
    $record = [
        'name' => $name,
        'adapter' => $adapter,
        'enabled' => $enabled,
        'credentials' => tb_messenger_credentials_encode($credentials),
        'department_id' => $departmentId ?: null,
        'workflow_id' => $workflowId ?: null,
        'start_status_id' => $startStatusId ?: null,
        'accept_outsiders' => $acceptOutsiders,
        'default_ticket_type_id' => $defaultTicketTypeId ?: null,
        'notify_sender_id' => $notifySenderId ?: null,
    ];
    return ['record' => $record, 'errors' => $errors];
}

/**
 * Persists one validated account. The caller ran tb_messenger_validate_account()
 * first (the pages re-validate through it); the UNIQUE index still backs
 * the name rule here - two admins saving the same name in parallel get
 * the same friendly message instead of a PDO trace.
 *
 * @param array<string, mixed> $record the normalized record validate_account returned
 * @return int the account id (the new one on create)
 */
function tb_messenger_account_save(PDO $pdo, array $record, int $id): int
{
    if ($id > 0) {
        try {
            $pdo->prepare('UPDATE messenger_accounts SET name=?,adapter=?,enabled=?,credentials=?,department_id=?,workflow_id=?,start_status_id=?,accept_outsiders=?,default_ticket_type_id=?,notify_sender_id=?,updated_at=? WHERE id=?')
                ->execute([$record['name'], $record['adapter'], $record['enabled'], $record['credentials'], $record['department_id'], $record['workflow_id'], $record['start_status_id'], $record['accept_outsiders'], $record['default_ticket_type_id'], $record['notify_sender_id'], time(), $id]);
        } catch (PDOException) {
            throw new RuntimeException('A messenger account with this name already exists.');
        }
        return $id;
    }
    try {
        $pdo->prepare('INSERT INTO messenger_accounts(name,adapter,enabled,credentials,department_id,workflow_id,start_status_id,accept_outsiders,default_ticket_type_id,notify_sender_id,created_by,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$record['name'], $record['adapter'], $record['enabled'], $record['credentials'], $record['department_id'], $record['workflow_id'], $record['start_status_id'], $record['accept_outsiders'], $record['default_ticket_type_id'], $record['notify_sender_id'], user()['id'] ?? null, time(), time()]);
    } catch (PDOException) {
        throw new RuntimeException('A messenger account with this name already exists.');
    }
    return (int)$pdo->lastInsertId();
}

/** One account by id, null when missing or out of range. */
function tb_messenger_account_find(PDO $pdo, int $id): ?array
{
    if ($id <= 0) return null;
    $row = $pdo->prepare('SELECT * FROM messenger_accounts WHERE id = ?');
    $row->execute([$id]);
    $account = $row->fetch();
    return $account === false ? null : $account;
}

/**
 * The accounts list with the routing chain resolved to names, for the
 * admin list page. A routing id that no longer exists (the department or
 * workflow or status was deleted after the account was saved - the FKs
 * clear the link, ON DELETE SET NULL) renders as an empty name, and
 * tb_messenger_account_is_routable() flags the row.
 *
 * @return array<int, array<string, mixed>>
 */
function tb_messenger_accounts_list(PDO $pdo): array
{
    return $pdo->query(
        'SELECT ma.*, dp.name department_name, wf.name workflow_name, st.name start_status_name, st.sort_order start_status_sort'
        . ' FROM messenger_accounts ma'
        . ' LEFT JOIN departments dp ON dp.id = ma.department_id'
        . ' LEFT JOIN workflows wf ON wf.id = ma.workflow_id'
        . ' LEFT JOIN statuses st ON st.id = ma.start_status_id'
        . ' ORDER BY ma.name, ma.id'
    )->fetchAll();
}

/** Whether every link of the account's routing chain is still in place. */
function tb_messenger_account_is_routable(array $account): bool
{
    // #61 (v4 item 3): only an INTAKE account (accept_outsiders on) routes
    // inbound tickets, and it needs its whole chain in place. A non-intake
    // account (outbound only - the notification sender of #66) is not an
    // intake route: the poller skips it without an error, no matter how much
    // of the chain survived the deletes.
    if ((int)($account['accept_outsiders'] ?? 0) !== 1) return false;
    return (int)($account['department_id'] ?? 0) > 0
        && (int)($account['workflow_id'] ?? 0) > 0
        && (int)($account['start_status_id'] ?? 0) > 0;
}

/**
 * The sender mappings of one account (messenger_senders, #61 v4 item 3):
 * external address or telegram chat id -> the board user the follow-ups
 * (#64) reply as and the admin commands (#67) trust. Oldest first - the
 * list is short and stable ordering keeps the admin page calm.
 *
 * @return array<int, array<string, mixed>>
 */
function tb_messenger_senders_for(PDO $pdo, int $accountId): array
{
    $rows = $pdo->prepare('SELECT ms.*, u.display_name AS user_display_name FROM messenger_senders ms'
        . ' LEFT JOIN users u ON u.id = ms.user_id'
        . ' WHERE ms.account_id = ? ORDER BY ms.id');
    $rows->execute([$accountId]);
    return $rows->fetchAll();
}

/**
 * Adds one sender mapping with the friendly duplicate message (the
 * UNIQUE (account_id, address) pair backs it - two admins saving the same
 * address in parallel get the sentence, not a PDO trace). The address is
 * stored trimmed and lower-cased: mailbox addresses and chat ids compare
 * case-insensitively everywhere the follow-up matcher looks.
 */
function tb_messenger_sender_add(PDO $pdo, int $accountId, string $address, int $userId): void
{
    $address = mb_strtolower(trim($address));
    if ($address === '') throw new RuntimeException('The sender address is required.');
    if (mb_strlen($address) > 255) throw new RuntimeException('The sender address must be 255 characters or fewer.');
    if ($userId <= 0) throw new RuntimeException('Pick the board user this sender maps to.');
    $user = $pdo->prepare('SELECT id FROM users WHERE id = ?');
    $user->execute([$userId]);
    if ($user->fetchColumn() === false) throw new RuntimeException('The picked board user does not exist.');
    try {
        $pdo->prepare('INSERT INTO messenger_senders(account_id, address, user_id, created_at) VALUES(?,?,?,?)')
            ->execute([$accountId, $address, $userId, time()]);
    } catch (PDOException) {
        throw new RuntimeException('This address is already mapped for this account.');
    }
}

/** Removes one sender mapping of one account; the id is scoped so a stale
 * form can never delete another account's mapping. */
function tb_messenger_sender_delete(PDO $pdo, int $id, int $accountId): void
{
    if ($id <= 0 || $accountId <= 0) return;
    $pdo->prepare('DELETE FROM messenger_senders WHERE id = ? AND account_id = ?')->execute([$id, $accountId]);
}

/** Removes one account; nothing else is touched (no history to keep - the
 * audit of the connector lives in the pipelines' own logs, post-MVP). */
function tb_messenger_account_delete(PDO $pdo, int $id): void
{
    $pdo->prepare('DELETE FROM messenger_accounts WHERE id = ?')->execute([$id]);
}

/**
 * Resolves the status a workflow starts new work in: the board's flagged
 * Start default when it belongs to THIS workflow, else the workflow's
 * first member by display order (sort_order, tiebreak id). Returns 0 for
 * a workflow without statuses - the caller decides whether that is an
 * error (the account form) or a graceful empty (the picker preselect).
 *
 * The spec's "workflow start status" is exactly this: the same status the
 * task create form starts in, derived from stored facts instead of naming
 * conventions - a workflow may rename or reorder freely without the
 * accounts following blindly, because the resolver re-reads the flag and
 * the order on every save.
 */
function tb_messenger_start_status_for(PDO $pdo, int $workflowId): int
{
    if ($workflowId <= 0) return 0;
    $flagged = $pdo->prepare(
        'SELECT s.id FROM statuses s JOIN workflow_statuses ws ON ws.status_id = s.id'
        . ' WHERE ws.workflow_id = ? AND s.is_default_start = 1 ORDER BY s.id LIMIT 1'
    );
    $flagged->execute([$workflowId]);
    $statusId = $flagged->fetchColumn();
    if ($statusId !== false) return (int)$statusId;
    $first = $pdo->prepare(
        'SELECT status_id FROM workflow_statuses WHERE workflow_id = ?'
        . ' ORDER BY sort_order, status_id LIMIT 1'
    );
    $first->execute([$workflowId]);
    $statusId = $first->fetchColumn();
    return $statusId === false ? 0 : (int)$statusId;
}

/** #70 (v4 item 16): the account -> adapter factory the connection test (and
 * later the poll controller, #69) builds on. Resolves the registry's adapter
 * type against the account's DECODED credentials - the real transports ride
 * by default, the callers that need injected transports build the adapter
 * themselves (the #22/#23 test pattern). Returns null for an unknown type -
 * the caller refuses instead of guessing. */
function tb_messenger_adapter_for(array $account): ?\MessengerInterface
{
    // The adapters ride the deployment (updater allowlist, #60) but the app
    // did not load them before this factory - require them at the first use.
    require_once __DIR__ . '/EmailAdapter.php';
    require_once __DIR__ . '/TelegramAdapter.php';
    $type = (string)($account['adapter'] ?? '');
    $credentials = tb_messenger_credentials_decode((string)($account['credentials'] ?? ''));
    if (!is_array($credentials)) $credentials = [];
    return match ($type) {
        'email' => new \EmailAdapter($credentials),
        'telegram' => new \TelegramAdapter($credentials),
        default => null,
    };
}

/** #70: the failure reason the connection test surfaces - the adapter's own
 * lastError() when it speaks it, a generic line when not, with every stored
 * credential VALUE scrubbed out (a driver message that echoes a password
 * loses the byte: the reason names the failure, never the credentials). */
function tb_messenger_connect_failure(\MessengerInterface $adapter, array $credentials = []): string
{
    $reason = method_exists($adapter, 'lastError') ? trim((string)$adapter->lastError()) : '';
    if ($reason === '') $reason = 'the adapter reported no reason';
    foreach ($credentials as $credKey => $credValue) {
        if (is_string($credValue) && $credValue !== '' && (bool)preg_match('/password|secret|token/i', (string)$credKey)) {
            $reason = str_replace($credValue, '***', $reason);
        }
    }
    return $reason;
}
