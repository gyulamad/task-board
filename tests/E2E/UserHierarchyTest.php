<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #12 - user hierarchy, the HTTP surface: the Users page renders a
 * Superior column, the create and edit forms carry the ORG picker (the edit
 * picker never offers the user themself or anyone in their own subtree, and
 * it preselects the stored pick), the save guard refuses a self pick, a
 * missing account and every subtree pick with the loop message instead of
 * writing, and the delete and block handlers clear their reports' pick so a
 * removed superior never leaves a dangling reference behind. The tree logic
 * underneath is pinned by the unit suite.
 */
final class UserHierarchyTest extends E2eTestCase
{
    /** Creates a user through the real Users page and returns their id. */
    private function createUser(AppSession $admin, string $username, string $role = 'user', int|string $superiorId = ''): int
    {
        $admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => $username,
            'display_name' => ucfirst($username) . ' Name',
            'password' => $username . 'Pass12345',
            'role' => $role,
            'superior_id' => (string)$superiorId,
        ]);
        return (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='" . $username . "'")->fetchColumn();
    }

    private function superiorOf(int $id): ?int
    {
        $v = TestServer::pdo()->query('SELECT superior_id FROM users WHERE id=' . $id)->fetchColumn();
        return $v === null || $v === false ? null : (int)$v;
    }

    public function test_create_with_superior_shows_on_the_user_list(): void
    {
        $admin = $this->adminSession();
        $boss = $this->createUser($admin, 'bossman');
        $worker = $this->createUser($admin, 'orgworker', superiorId: $boss);
        $this->assertSame($boss, $this->superiorOf($worker), 'The create stored the ORG pick.');

        $page = $admin->get('/?page=users');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('<th>Superior</th>', $page->body, 'The list carries the Superior column.');
        $this->assertStringContainsString('<td>Bossman Name</td>', $page->body, 'The report row names the picked account.');
        // The root's Superior cell renders as a dash - anchored to the admin
        // row's own cell sequence (Role badge then the Superior cell), the
        // latest-activity column renders the same dash for fresh rows.
        $this->assertStringContainsString('<span class="badge text-bg-secondary">admin</span></td><td class="small muted">&mdash;</td>', $page->body, 'A root (no superior picked) renders the em dash in the Superior column.');
    }

    public function test_edit_form_picks_superior_preselects_and_the_list_follows(): void
    {
        $admin = $this->adminSession();
        $boss = $this->createUser($admin, 'bossman');
        $worker = $this->createUser($admin, 'orgworker');

        // The edit picker preselects nothing yet, then the pick through the
        // real edit page form lands and the list column follows.
        $editPage = $admin->get('/?page=user&id=' . $worker);
        $this->assertSame(200, $editPage->status);
        $this->assertStringContainsString('name="superior_id"', $editPage->body, 'The edit form carries the ORG picker.');
        $this->assertStringNotContainsString('<option value="' . $boss . '" selected>', $editPage->body, 'Nothing is preselected before the pick.');
        $this->assertStringNotContainsString('<option value="' . $worker . '"', $editPage->body, 'The picker never offers the user themself.');

        $response = $admin->post('/?page=user&id=' . $worker, [
            'action' => 'edit_user',
            'id' => (string)$worker,
            'username' => 'orgworker',
            'display_name' => 'Orgworker Name',
            'role' => 'user',
            'password' => '',
            'superior_id' => (string)$boss,
        ]);
        $this->assertSame(302, $response->status, 'The pick saves through the edit form.');
        $this->assertSame($boss, $this->superiorOf($worker));

        $editPage = $admin->get('/?page=user&id=' . $worker);
        $this->assertStringContainsString('<option value="' . $boss . '" selected>', $editPage->body, 'The stored pick preselects on the next render.');
        $page = $admin->get('/?page=users');
        $this->assertStringContainsString('<td>Bossman Name</td>', $page->body, 'The list column follows the stored pick.');
    }

    public function test_the_picker_excludes_the_users_own_subtree(): void
    {
        $admin = $this->adminSession();
        $boss = $this->createUser($admin, 'bossman');
        $mid = $this->createUser($admin, 'orgmid', superiorId: $boss);
        $worker = $this->createUser($admin, 'orgworker', superiorId: $mid);
        $adminId = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='admin'")->fetchColumn();

        // Boss's picker: mid (direct report) and worker (report through mid)
        // never offer - a pick there would close a loop through the save
        // guard; the UI keeps offering only what the server accepts.
        $editPage = $admin->get('/?page=user&id=' . $boss);
        $this->assertStringNotContainsString('<option value="' . $mid . '"', $editPage->body, 'The direct report never offers.');
        $this->assertStringNotContainsString('<option value="' . $worker . '"', $editPage->body, 'The indirect report never offers.');
        $this->assertStringContainsString('<option value="' . $adminId . '"', $editPage->body, 'An account outside the subtree offers.');
    }

    public function test_self_missing_and_subtree_saves_are_refused_without_writing(): void
    {
        $admin = $this->adminSession();
        $boss = $this->createUser($admin, 'bossman');
        $mid = $this->createUser($admin, 'orgmid', superiorId: $boss);
        $worker = $this->createUser($admin, 'orgworker', superiorId: $mid);
        $fields = fn(int $id, string|int $superior): array => [
            'action' => 'edit_user',
            'id' => (string)$id,
            'username' => 'bossman',
            'display_name' => 'Bossman Name',
            'role' => 'user',
            'password' => '',
            'superior_id' => (string)$superior,
        ];

        // The self pick refuses with its own sentence.
        $self = $admin->post('/?page=user&id=' . $boss, $fields($boss, $boss));
        $this->assertSame(200, $self->status, 'The refusal re-renders the edit page in place.');
        $this->assertTrue($self->contains('A user cannot be their own superior.'));
        // The missing account refuses.
        $missing = $admin->post('/?page=user&id=' . $boss, $fields($boss, 424242));
        $this->assertTrue($missing->contains('The picked superior does not exist.'));
        // The subtree pick (worker sits below boss through mid) refuses with
        // the loop sentence.
        $loop = $admin->post('/?page=user&id=' . $boss, $fields($boss, $worker));
        $this->assertTrue($loop->contains('loop the hierarchy'));
        // Nothing was written by any of the three refusals.
        $this->assertNull($this->superiorOf($boss), 'The refused saves stored no pick.');
        $this->assertSame($boss, $this->superiorOf($mid), 'The refused saves left the existing tree untouched.');
        $this->assertSame($mid, $this->superiorOf($worker), 'The refused saves left the existing tree untouched.');
    }

    public function test_deleting_a_superior_clears_the_reports_pick(): void
    {
        $admin = $this->adminSession();
        $boss = $this->createUser($admin, 'bossman');
        $worker = $this->createUser($admin, 'orgworker', superiorId: $boss);
        $this->assertSame($boss, $this->superiorOf($worker));

        $response = $admin->post('/?page=users', ['action' => 'delete_user', 'id' => (string)$boss]);
        $this->assertSame(302, $response->status);
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM users WHERE id=' . $boss)->fetchColumn(), 'The account is gone.');
        $this->assertNull($this->superiorOf($worker), 'The report\'s pick cleared - no dangling reference.');
        $page = $admin->get('/?page=users');
        $this->assertStringContainsString('<td class="small muted">&mdash;</td>', $page->body, 'The list renders the root as a dash.');
    }

    public function test_blocking_a_superior_clears_the_reports_pick(): void
    {
        $admin = $this->adminSession();
        $boss = $this->createUser($admin, 'bossman');
        $worker = $this->createUser($admin, 'orgworker', superiorId: $boss);
        $this->assertSame($boss, $this->superiorOf($worker));

        $response = $admin->post('/?page=users', ['action' => 'block_user', 'id' => (string)$boss, 'force_logout' => '1']);
        $this->assertSame(302, $response->status);
        $this->assertSame(1, (int)TestServer::pdo()->query('SELECT blocked FROM users WHERE id=' . $boss)->fetchColumn(), 'The account is blocked.');
        $this->assertNull($this->superiorOf($worker), 'The block cleared the report\'s pick - a blocked account holds no subtree.');
    }
}
