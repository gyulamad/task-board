<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #99 T3: the status edit page's finish options repeater and worker
 * pool multi-select, wired to the T2 data helpers, plus the delete guard
 * that refuses a status named as a finish option's next status - the
 * friendly face of the RESTRICT FK the T1 schema ships. The acceptance
 * criterion is the admin round-trip: add/edit/remove outcomes, set the
 * worker pool, and every value persists (read back through the page and
 * the database both).
 */
final class StatusEditWorkflowAutomationTest extends E2eTestCase
{
    private function statusEdit(int $statusId): \TaskBoard\Tests\Support\HttpResponse
    {
        return $this->adminSession()->get('/?page=status_edit&id=' . $statusId);
    }

    public function test_the_status_edit_page_carries_the_repeater_and_the_worker_pool(): void
    {
        $page = $this->statusEdit(1); // TODO - the seeded start default.
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('Finish options'));
        $this->assertTrue($page->contains('Worker pool'));
        $this->assertTrue($page->contains('action" value="add_status_outcome"'));
        $this->assertTrue($page->contains('action" value="save_status_workers"'));
        $this->assertTrue($page->contains('Stay on this status'), 'The next-status pick offers the stay option.');
        $this->assertTrue($page->contains('No finish options yet'), 'The seeded status starts with an empty repeater.');
        foreach (['Keep assignees', 'Unassign', 'Creator', 'Creator&#039;s superior'] as $modeLabel) {
            $this->assertTrue($page->contains($modeLabel), 'The assign-mode picker offers ' . $modeLabel . '.');
        }
    }

    public function test_admin_can_add_edit_and_remove_an_outcome_and_it_persists(): void
    {
        $admin = $this->adminSession();
        $add = $admin->post('/?page=status_edit&id=1', ['action' => 'add_status_outcome', 'id' => '1', 'label' => 'Done', 'next_status_id' => '3', 'assign_mode' => 'unassign', 'sort_order' => '2']);
        $this->assertSame(302, $add->status);
        $page = $this->statusEdit(1);
        $this->assertTrue($page->contains('value="Done"'), 'The saved option renders back on the repeater.');
        $this->assertFalse($page->contains('No finish options yet'), 'The empty state is gone once an option exists.');
        $row = TestServer::pdo()->query("SELECT id, next_status_id, assign_mode, sort_order FROM status_outcomes WHERE status_id=1 AND label='Done'")->fetch();
        $this->assertNotFalse($row, 'The option persisted.');
        $this->assertSame('3', (string)$row['next_status_id']);
        $this->assertSame('unassign', $row['assign_mode']);
        $this->assertSame('2', (string)$row['sort_order']);

        $edit = $admin->post('/?page=status_edit&id=1', ['action' => 'edit_status_outcome', 'id' => '1', 'outcome_id' => (string)$row['id'], 'label' => 'Needs feedback', 'next_status_id' => '2', 'assign_mode' => 'creator', 'require_comment' => '1', 'sort_order' => '0']);
        $this->assertSame(302, $edit->status);
        $row2 = TestServer::pdo()->query('SELECT * FROM status_outcomes WHERE id=' . (int)$row['id'])->fetch();
        $this->assertSame('Needs feedback', $row2['label']);
        $this->assertSame('creator', $row2['assign_mode']);
        $this->assertSame('1', (string)$row2['require_comment'], 'The required-comment checkbox persisted.');
        $this->assertSame('2', (string)$row2['next_status_id']);
        $page = $this->statusEdit(1);
        $this->assertTrue($page->contains('value="Needs feedback"'));

        $del = $admin->post('/?page=status_edit&id=1', ['action' => 'delete_status_outcome', 'id' => '1', 'outcome_id' => (string)$row['id']]);
        $this->assertSame(302, $del->status);
        $this->assertSame('0', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM status_outcomes WHERE status_id=1')->fetchColumn());
        $this->assertTrue($this->statusEdit(1)->contains('No finish options yet'));
    }

    public function test_an_invalid_option_is_refused_and_writes_nothing(): void
    {
        $admin = $this->adminSession();
        $blank = $admin->post('/?page=status_edit&id=1', ['action' => 'add_status_outcome', 'id' => '1', 'label' => '   ', 'assign_mode' => 'unassign']);
        $this->assertSame(200, $blank->status);
        $this->assertTrue($blank->contains('The label is required.'));
        $badMode = $admin->post('/?page=status_edit&id=1', ['action' => 'add_status_outcome', 'id' => '1', 'label' => 'Done', 'assign_mode' => 'explode']);
        $this->assertTrue($badMode->contains('The assign mode must be one of'));
        $dangling = $admin->post('/?page=status_edit&id=1', ['action' => 'add_status_outcome', 'id' => '1', 'label' => 'Done', 'assign_mode' => 'unassign', 'next_status_id' => '999']);
        $this->assertTrue($dangling->contains('The picked next status does not exist.'));
        $this->assertSame('0', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM status_outcomes WHERE status_id=1')->fetchColumn(), 'None of the refused saves wrote a row.');
    }

    public function test_admin_can_set_the_worker_pool_and_it_persists(): void
    {
        $admin = $this->adminSession();
        $this->assertSame(302, $admin->post('/?page=users', [
            'action' => 'add_user', 'username' => 'dave', 'display_name' => 'Dave User', 'password' => 'DavePass12345', 'role' => 'user',
        ])->status);
        $save = $admin->post('/?page=status_edit&id=1', ['action' => 'save_status_workers', 'id' => '1', 'workers' => ['1', '2']]);
        $this->assertSame(302, $save->status);
        $this->assertSame(['1', '2'], array_map('strval', TestServer::pdo()->query('SELECT user_id FROM status_workers WHERE status_id=1 ORDER BY user_id')->fetchAll(PDO::FETCH_COLUMN)), 'Both picks persisted.');
        $page = $this->statusEdit(1);
        $this->assertTrue($page->contains('In the pool: Administrator, Dave User'), 'The saved pool renders back on the page with both workers.');

        // The pool replace is a replace: a second save with one pick drops
        // the other, and an unknown id never poisons the pool.
        $this->assertSame(302, $admin->post('/?page=status_edit&id=1', ['action' => 'save_status_workers', 'id' => '1', 'workers' => ['1', '999']])->status);
        $this->assertSame(['1'], array_map('strval', TestServer::pdo()->query('SELECT user_id FROM status_workers WHERE status_id=1 ORDER BY user_id')->fetchAll(PDO::FETCH_COLUMN)), 'The unknown id was filtered, the keep-list replaced the pool.');

        $this->assertSame(302, $admin->post('/?page=status_edit&id=1', ['action' => 'save_status_workers', 'id' => '1'])->status);
        $this->assertSame([], array_map('strval', TestServer::pdo()->query('SELECT user_id FROM status_workers WHERE status_id=1')->fetchAll(PDO::FETCH_COLUMN)), 'An empty pick clears the pool.');
    }

    public function test_a_status_used_as_a_next_status_cannot_be_deleted(): void
    {
        $admin = $this->adminSession();
        $this->assertSame(302, $admin->post('/?page=status_edit&id=1', ['action' => 'add_status_outcome', 'id' => '1', 'label' => 'Ship it', 'next_status_id' => '3', 'assign_mode' => 'unassign'])->status);
        $response = $admin->post('/?page=statuses', ['action' => 'delete_status', 'id' => '3']);
        $this->assertSame(200, $response->status, 'The delete is refused, not silently lost.');
        $this->assertTrue($response->contains('finish option'), 'The friendly guard names the finish-option rule.');
        $this->assertTrue($response->contains('as a next status'));
        $this->assertSame('1', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM statuses WHERE id=3')->fetchColumn(), 'The status survived the refused delete.');

        // The constraint is the OPTION, not the status: removing the option
        // unlocks the very same delete again.
        TestServer::pdo()->exec('DELETE FROM status_outcomes WHERE status_id=1');
        $this->assertSame(302, $admin->post('/?page=statuses', ['action' => 'delete_status', 'id' => '3'])->status);
    }

    public function test_non_admin_cannot_touch_the_outcomes_or_the_pool(): void
    {
        $admin = $this->adminSession();
        $this->assertSame(302, $admin->post('/?page=users', [
            'action' => 'add_user', 'username' => 'dave', 'display_name' => 'Dave User', 'password' => 'DavePass12345', 'role' => 'user',
        ])->status);
        $dave = new \TaskBoard\Tests\Support\AppSession('dave', 'DavePass12345');
        // The status_edit page is admin-only (#57): the page gate answers 403
        // before the action dispatch is ever reached.
        $this->assertSame(403, $dave->post('/?page=status_edit&id=1', ['action' => 'add_status_outcome', 'id' => '1', 'label' => 'Sneaky', 'assign_mode' => 'keep'])->status, 'The gate refuses, the action never runs.');
        $this->assertSame('0', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM status_outcomes')->fetchColumn(), 'The non-admin save wrote nothing.');
        $this->assertSame(403, $dave->post('/?page=status_edit&id=1', ['action' => 'save_status_workers', 'id' => '1', 'workers' => ['1']])->status);
        $this->assertSame('0', (string)TestServer::pdo()->query('SELECT COUNT(*) FROM status_workers')->fetchColumn(), 'The non-admin pool save wrote nothing.');
    }
}
