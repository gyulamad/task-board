<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #99 T4 - the user edit form's max active tasks field: the input
 * carries the stored value (a fresh account renders the column default 1),
 * an admin's whole-number pick 1-100 persists through the real edit form,
 * garbage and out-of-range picks refuse with their own sentences and store
 * nothing, and the #12 self-superior guard keeps refusing beside the new
 * field - one save that breaks the ORG rule writes nothing, pool size
 * included.
 */
final class UserMaxActiveTasksTest extends E2eTestCase
{
    /** Creates a user through the real Users page and returns their id. */
    private function createUser(AppSession $admin, string $username): int
    {
        $admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => $username,
            'display_name' => ucfirst($username) . ' Name',
            'password' => $username . 'Pass12345',
            'role' => 'user',
            'superior_id' => '',
        ]);
        return (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='" . $username . "'")->fetchColumn();
    }

    private function poolSizeOf(int $id): int
    {
        return (int)TestServer::pdo()->query('SELECT max_active_tasks FROM users WHERE id=' . $id)->fetchColumn();
    }

    /** The edit form's full field set, ready for one save. */
    private function editFields(int $id, string $username, string|int $maxActive, int|string $superiorId = ''): array
    {
        return [
            'action' => 'edit_user',
            'id' => (string)$id,
            'username' => $username,
            'display_name' => ucfirst($username) . ' Name',
            'role' => 'user',
            'password' => '',
            'superior_id' => (string)$superiorId,
            'max_active_tasks' => (string)$maxActive,
        ];
    }

    public function test_fresh_account_renders_and_keeps_the_default_one(): void
    {
        $admin = $this->adminSession();
        $worker = $this->createUser($admin, 'poolworker');
        $this->assertSame(1, $this->poolSizeOf($worker), 'The column default lands on create - the create path is untouched.');

        $editPage = $admin->get('/?page=user&id=' . $worker);
        $this->assertSame(200, $editPage->status);
        $this->assertStringContainsString('name="max_active_tasks"', $editPage->body, 'The edit form carries the pool size input.');
        $this->assertStringContainsString('value="1"', $editPage->body, 'The stored default preselects the field.');
    }

    public function test_admin_pick_persists_and_rerenders(): void
    {
        $admin = $this->adminSession();
        $worker = $this->createUser($admin, 'poolworker');

        $save = $admin->post('/?page=user&id=' . $worker, $this->editFields($worker, 'poolworker', 3));
        $this->assertSame(302, $save->status, 'The pool size saves through the edit form.');
        $this->assertSame(3, $this->poolSizeOf($worker), 'The pick landed in the users row.');

        $editPage = $admin->get('/?page=user&id=' . $worker);
        $this->assertStringContainsString('value="3"', $editPage->body, 'The stored pick preselects on the next render.');

        $top = $admin->post('/?page=user&id=' . $worker, $this->editFields($worker, 'poolworker', 100));
        $this->assertSame(302, $top->status, 'The upper bound saves.');
        $this->assertSame(100, $this->poolSizeOf($worker), 'The boundary value persists.');
    }

    public function test_garbage_and_out_of_range_refuse_without_writing(): void
    {
        $admin = $this->adminSession();
        $worker = $this->createUser($admin, 'poolworker');

        $garbage = $admin->post('/?page=user&id=' . $worker, $this->editFields($worker, 'poolworker', 'abc'));
        $this->assertSame(200, $garbage->status, 'The refusal re-renders the edit page in place.');
        $this->assertTrue($garbage->contains('Max active tasks must be a whole number.'));

        $zero = $admin->post('/?page=user&id=' . $worker, $this->editFields($worker, 'poolworker', 0));
        $this->assertTrue($zero->contains('Max active tasks must be between 1 and 100.'));
        $over = $admin->post('/?page=user&id=' . $worker, $this->editFields($worker, 'poolworker', 101));
        $this->assertTrue($over->contains('Max active tasks must be between 1 and 100.'));

        $this->assertSame(1, $this->poolSizeOf($worker), 'No refused save touched the stored value.');

        // A save that omits the field (the shape the #12 hierarchy flows post)
        // keeps the stored value - legacy callers never reset a pick.
        $set = $admin->post('/?page=user&id=' . $worker, $this->editFields($worker, 'poolworker', 4));
        $this->assertSame(302, $set->status);
        $legacy = $admin->post('/?page=user&id=' . $worker, [
            'action' => 'edit_user',
            'id' => (string)$worker,
            'username' => 'poolworker',
            'display_name' => 'Poolworker Name',
            'role' => 'user',
            'password' => '',
            'superior_id' => '',
        ]);
        $this->assertSame(302, $legacy->status, 'The field-less save still goes through.');
        $this->assertSame(4, $this->poolSizeOf($worker), 'The omitted field keeps the stored pool size.');
    }

    public function test_self_superior_guard_refuses_beside_the_new_field(): void
    {
        $admin = $this->adminSession();
        $worker = $this->createUser($admin, 'poolworker');

        // One save breaking the #12 rule: the whole save refuses, the pool
        // size the same post carried never lands.
        $self = $admin->post('/?page=user&id=' . $worker, $this->editFields($worker, 'poolworker', 5, $worker));
        $this->assertSame(200, $self->status);
        $this->assertTrue($self->contains('A user cannot be their own superior.'), 'The ORG guard keeps its sentence.');
        $this->assertSame(1, $this->poolSizeOf($worker), 'The refused save stored no pool size.');

        // The happy path stays one save: ORG pick and pool size land together.
        $adminId = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='admin'")->fetchColumn();
        $ok = $admin->post('/?page=user&id=' . $worker, $this->editFields($worker, 'poolworker', 5, $adminId));
        $this->assertSame(302, $ok->status);
        $this->assertSame(5, $this->poolSizeOf($worker));
        $this->assertSame($adminId, (int)TestServer::pdo()->query('SELECT superior_id FROM users WHERE id=' . $worker)->fetchColumn());
    }
}
