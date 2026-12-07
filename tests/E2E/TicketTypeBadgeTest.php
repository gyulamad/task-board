<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #299: every task is a Development or a Release patch ticket, picked
 * on the create/edit form, and release patch tickets carry the amber
 * "Release patch" badge on the task list row, the kanban card, the task
 * page and the archive list - the standing instruction "development tickets
 * only, NO release patch tickets" becomes checkable at a glance instead of
 * by reading title prefixes.
 *
 * The suite covers: the badge on every surface for a stored release_patch
 * ticket and its absence for a development ticket (no existing markup
 * moves), the create form persisting the picked type (an omitted field
 * stores NO type since #304 v3 - Admin's 10:18 verdict: a task may carry
 * no type at all, the old Development fallback is retired), edits changing
 * the type with the field-level audit row (and an omitted field never
 * wiping a stored type), a forged non-canonical type refused before any
 * write, the legacy fallback (NULL type rows typed by their
 * 'Release patch - ' title prefix, in the list, the kanban, the task page
 * and the archive - a DISPLAY-side rule; since #304 v3 the edit form opens
 * such a row on "No ticket type", the form never pre-types what a save
 * would persist), and the old-board self-heal (the column comes back on
 * the first request after the upgrade lands).
 */
final class TicketTypeBadgeTest extends E2eTestCase
{
    private const BADGE = '<span class="badge text-bg-warning border" title="Release patch ticket">Release patch</span>';

    /** Creates a task through the real form; extra fields ride the POST. */
    private function createTask(AppSession $session, string $title, array $extra = []): int
    {
        $session->get('/?page=new');
        $response = $session->post('/?page=new', array_merge([
            'action' => 'save_task', 'id' => '0', 'title' => $title,
            'description' => 'Ticket type fixture.', 'status_id' => '1',
            // #50: the badge surfaces include the kanban card - fixtures ride
            // the General board the bare landing opens (extra may override).
            'workflow_id' => (string)TestServer::pdo()->query("SELECT id FROM workflows ORDER BY id LIMIT 1")->fetchColumn(),
            'parent_id' => '', 'assignees' => [],
        ], $extra));
        $this->assertSame(302, $response->status, 'The fixture task saves. Body: ' . substr($response->body, 0, 500));
        if (!preg_match('/page=task&id=(\d+)/', (string)$response->header('location'), $m)) {
            $this->fail('Task creation did not redirect to the task page.');
        }
        return (int)$m[1];
    }

    /** The stored ticket type of one task, straight from the database. */
    private function storedType(int $taskId): ?string
    {
        $row = TestServer::pdo()->prepare('SELECT ticket_type FROM tasks WHERE id=?');
        $row->execute([$taskId]);
        $value = $row->fetchColumn();
        $row->closeCursor();
        return $value === false || $value === null || $value === '' ? null : (string)$value;
    }

    /** Inserts a legacy row (created before the field existed) directly. */
    private function insertLegacyTask(string $title, ?string $archivedAt = null): int
    {
        $pdo = TestServer::pdo();
        // #50: the kanban badge surfaces read the workflow boards, so the
        // legacy-shaped rows carry the General workflow the bare landing
        // opens (the list, task page and archive badges are workflow-blind).
        $wf = (int)TestServer::pdo()->query("SELECT id FROM workflows ORDER BY id LIMIT 1")->fetchColumn();
        $ins = $pdo->prepare('INSERT INTO tasks(title,description,status_id,workflow_id,complexity,priority,created_by,created_at,updated_at,archived_at) VALUES(?,?,?,?,?,?,?,?,?,?)');
        $ins->execute([$title, 'Legacy fixture.', 1, $wf, 1, 1, 1, time(), time(), $archivedAt]);
        $id = (int)$pdo->lastInsertId();
        $ins->closeCursor();
        return $id;
    }

    public function test_a_release_patch_ticket_badges_and_a_development_ticket_does_not(): void
    {
        $admin = $this->adminSession();
        $release = $this->createTask($admin, 'Release patch fixture', ['ticket_type' => 'release_patch']);
        $dev = $this->createTask($admin, 'Development fixture', ['ticket_type' => 'development']);
        $this->assertSame('release_patch', $this->storedType($release), 'the create form persists the picked release type');
        $this->assertSame('development', $this->storedType($dev), 'the create form persists the picked development type');

        // The task page: the release ticket carries the badge in the meta
        // row, the development ticket renders the exact markup it always did.
        $releasePage = $admin->taskPage($release)->body;
        $devPage = $admin->taskPage($dev)->body;
        $this->assertTrue(str_contains($releasePage, self::BADGE), 'the task page badges a release patch ticket');
        $this->assertFalse(str_contains($devPage, self::BADGE), 'a development ticket renders no type badge');

        // The task list row: the badge rides the Task cell of the release
        // ticket only.
        $list = $admin->get('/?page=tasks')->body;
        $this->assertTrue(str_contains($list, self::BADGE), 'the task list badges the release patch ticket');
        $needle = '#' . $dev . ' · Development fixture</a></td>';
        $this->assertTrue(str_contains($list, $needle), 'the development ticket\'s Task cell is byte-identical to the pre-#299 shape');

        // The kanban card: the badge sits between the title link and the
        // priority badge on the release ticket's card.
        $kanban = $admin->get('/?page=kanban')->body;
        $this->assertTrue(str_contains($kanban, self::BADGE), 'the kanban card badges the release patch ticket');
        $devCardNeedle = 'Development fixture</a><span class="badge text-bg-secondary ms-auto" title="Priority">';
        $this->assertTrue(str_contains($kanban, $devCardNeedle), 'a development card renders the exact pre-#299 markup');
    }

    public function test_edits_change_the_type_with_an_audit_row_and_an_omitted_field_never_wipes_it(): void
    {
        $admin = $this->adminSession();
        $id = $this->createTask($admin, 'Type edit fixture', ['ticket_type' => 'release_patch']);

        // The edit form preselects the stored type.
        $form = $admin->get('/?page=edit&id=' . $id)->body;
        $this->assertTrue(str_contains($form, '<option value="release_patch" selected>Release patch</option>'), 'the edit form preselects the stored release type');

        // Changing the type on the edit save persists it and writes the
        // field-level audit row (#54) with the human-readable labels.
        $admin->get('/?page=edit&id=' . $id);
        $response = $admin->post('/?page=edit&id=' . $id, [
            'action' => 'save_task', 'id' => (string)$id, 'title' => 'Type edit fixture',
            'description' => 'Ticket type fixture.', 'status_id' => '1',
            'parent_id' => '', 'assignees' => [], 'ticket_type' => 'development',
        ]);
        $this->assertSame(302, $response->status);
        $this->assertSame('development', $this->storedType($id), 'the edit save persists the changed type');
        $audit = TestServer::pdo()->query("SELECT old_value,new_value FROM task_history WHERE task_id=$id AND field='ticket_type'")->fetch();
        $this->assertNotFalse($audit, 'the type change writes its audit row');
        $this->assertSame('Release patch', (string)$audit['old_value'], 'the from value is the human-readable label');
        $this->assertSame('Development', (string)$audit['new_value'], 'the to value is the human-readable label');

        // A save whose POST does not carry the field at all (a hand-crafted
        // or future quick form) never wipes the stored type - the #218
        // discipline. The title change in the same POST still saves, so the
        // test proves the WHOLE save ran while the type stayed.
        $response = $admin->post('/?page=edit&id=' . $id, [
            'action' => 'save_task', 'id' => (string)$id, 'title' => 'Type edit fixture renamed',
            'description' => 'Ticket type fixture.', 'status_id' => '1',
            'parent_id' => '', 'assignees' => [],
        ]);
        $this->assertSame(302, $response->status);
        $this->assertSame('development', $this->storedType($id), 'an omitted field keeps the stored type');
        $title = TestServer::pdo()->query("SELECT title FROM tasks WHERE id=$id")->fetchColumn();
        $this->assertSame('Type edit fixture renamed', (string)$title, 'the save itself went through');
    }

    public function test_a_forged_type_is_refused_before_any_write(): void
    {
        $admin = $this->adminSession();
        $id = $this->createTask($admin, 'Forged type fixture', ['ticket_type' => 'development']);

        $admin->get('/?page=edit&id=' . $id);
        $bad = $admin->post('/?page=edit&id=' . $id, [
            'action' => 'save_task', 'id' => (string)$id, 'title' => 'Forged type fixture hacked',
            'description' => 'Ticket type fixture.', 'status_id' => '1',
            'parent_id' => '', 'assignees' => [], 'ticket_type' => 'release-patch-ticket',
        ]);
        $this->assertSame(200, $bad->status, 'the refusal renders the form (no redirect)');
        $this->assertTrue($bad->contains('Invalid ticket type.'), 'the refusal names the field');
        $this->assertSame('development', $this->storedType($id), 'nothing was stored');
        $title = TestServer::pdo()->query("SELECT title FROM tasks WHERE id=$id")->fetchColumn();
        $this->assertSame('Forged type fixture', (string)$title, 'the whole save was refused, not just the field');
    }

    public function test_legacy_rows_fall_back_to_the_title_prefix(): void
    {
        $admin = $this->adminSession();
        $legacyRelease = $this->insertLegacyTask('Release patch - Project #1 Task Board: 2 source patches (round 25)');
        $legacyDev = $this->insertLegacyTask('A plain legacy development ticket');
        $archivedRelease = $this->insertLegacyTask('Release patch - Project #3 espwifinet: 1 source patch (round 14)', (string)time());

        // The task page: the prefix-typed legacy row badges, the plain one
        // does not.
        $this->assertTrue(str_contains($admin->taskPage($legacyRelease)->body, self::BADGE), 'a legacy prefix-titled row badges on the task page');
        $this->assertFalse(str_contains($admin->taskPage($legacyDev)->body, self::BADGE), 'a plain legacy row stays badge-free');

        // The list and the kanban badge the legacy release rows; the plain
        // rows render byte-identically to before.
        $list = $admin->get('/?page=tasks')->body;
        $kanban = $admin->get('/?page=kanban')->body;
        $this->assertTrue(str_contains($list, self::BADGE), 'the list badges the legacy prefix row');
        $this->assertTrue(str_contains($kanban, self::BADGE), 'the kanban badges the legacy prefix row');
        $this->assertTrue(str_contains($list, '#' . $legacyDev . ' · A plain legacy development ticket</a></td>'), 'the plain legacy row\'s Task cell is byte-identical to the pre-#299 shape');

        // The archive list badges the archived legacy release ticket.
        $archive = $admin->get('/?page=archive')->body;
        $this->assertTrue(str_contains($archive, self::BADGE), 'the archive list badges the archived legacy release ticket');

        // The edit form of a legacy prefix row opens on "No ticket type"
        // (#304 v3, Admin's 10:18 verdict: a task may carry no type at all
        // and the select is managed by the catalog - the form no longer
        // pre-types a NULL row that a save would then persist). The prefix
        // stays a DISPLAY-side rule: the same row still badges everywhere,
        // which the assertions above pin on the live pages.
        $form = $admin->get('/?page=edit&id=' . $legacyRelease)->body;
        $this->assertTrue(str_contains($form, '<option value="" selected>No ticket type</option>'), 'a NULL-type legacy row opens the edit form on No ticket type (#304 v3)');
        $this->assertFalse(str_contains($form, '<option value="release_patch"'), 'the legacy words left the built-in option list - they render only on a task that stores them');
    }

    public function test_the_ticket_type_column_self_heals(): void
    {
        $admin = $this->adminSession();
        $id = $this->createTask($admin, 'Self-heal type fixture', ['ticket_type' => 'release_patch']);
        $this->assertSame('release_patch', $this->storedType($id));

        // Drop the column: the exact legacy shape (on SQLite this is the
        // whole upgrade; on real MySQL boards the self-heal runs the
        // equivalent ADD COLUMN).
        $pdo = TestServer::pdo();
        // Column introspection is dialect-aware, the suite's established
        // idiom (SchemaSelfHealTest, UserActivityTest): SHOW COLUMNS speaks
        // MySQL, PRAGMA speaks SQLite - a hard-coded PRAGMA errored 1064 on
        // the tests-mysql job and turned the whole job red (#248 round 5).
        $taskColumns = fn (): array => TestServer::dbMode() === 'mysql'
            ? array_column($pdo->query('SHOW COLUMNS FROM tasks')->fetchAll(PDO::FETCH_ASSOC), 'Field')
            : array_column($pdo->query('PRAGMA table_info(tasks)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        $pdo->exec('ALTER TABLE tasks DROP COLUMN ticket_type');
        $this->assertNotContains('ticket_type', $taskColumns(), 'the legacy shape has no ticket_type column.');

        // Any request runs the boot-time self-heal: the column comes back
        // (NULL for the rows that predate it) and the board keeps working.
        $this->assertSame(200, $admin->get('/?page=tasks')->status);
        $this->assertContains('ticket_type', $taskColumns(), 'the self-heal added the ticket_type column.');
        $this->assertNull($this->storedType($id), 'the self-heal starts the rows empty - the prefix fallback takes over');
    }
}
