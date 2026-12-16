<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #42: the single Administration page is split into a compact hub
 * (?page=admin) plus separate Users (?page=users) and Task statuses
 * (?page=statuses) pages. The hub links to every administration area and
 * keeps the uploads maintenance action.
 */
final class AdminPagesTest extends E2eTestCase
{
    /** The seeded #52 Delivery workflow's id (#51: every status needs a parent workflow). */
    private function generalWorkflowId(): int
    {
        return (int)TestServer::pdo()->query('SELECT id FROM workflows ORDER BY id LIMIT 1')->fetchColumn();
    }

    public function test_administration_hub_links_to_the_separated_pages(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=admin');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('Administration'));
        // #211: the hub's pointer cards are gone - the Users, Ticket types,
        // Activity status periods, Software updates and Cron log cards each
        // duplicated an Administration menu entry, and the three
        // configuration cards (retentions, cron token) moved to Settings.
        foreach (['Manage users', 'Manage ticket types', 'Configure periods', 'Open software updates', 'Open the cron log', 'Activity log retention', 'Cron log retention', 'Cron token', 'href="?page=statuses"'] as $gone) {
            $this->assertFalse($page->contains($gone), "#211: the hub carries no {$gone} card/link anymore.");
        }
        // Nothing is orphaned: the Administration menu still links every
        // separated page (render_header renders it on this page too).
        foreach (['?page=users', '?page=ticket_types', '?page=activity_settings', '?page=cronlog', '?page=updates'] as $entry) {
            $this->assertTrue($page->contains('href="' . $entry . '"'), "The Administration menu must still link {$entry}.");
        }
        // The hub-only cards stay.
        $this->assertTrue($page->contains('<h2 class="h5">Assign queue</h2>'), 'The queue card stays on the hub.');
        // The maintenance action stays reachable on the hub.
        $this->assertTrue($page->contains('Clean up orphaned attachment files'));
    }

    public function test_users_page_shows_the_user_management_ui(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=users');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('Create user'));
        $this->assertTrue($page->contains('Administrator'));
        $this->assertTrue($page->contains('Last active'));
        $this->assertTrue($page->contains('href="?page=admin"'), 'The page must link back to the hub.');
    }

    public function test_status_edit_page_shows_the_status_with_a_colour_picker(): void
    {
        // #201 re-cut: the editor surface is the status edit page now.
        $admin = $this->adminSession();
        $id = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='TODO'")->fetchColumn();
        $page = $admin->get('/?page=status_edit&id=' . $id);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('TODO'), 'The status renders its own fields.');
        $this->assertTrue($page->contains('type="color"'), 'The page carries a colour picker.');
        $this->assertTrue($page->contains('action" value="edit_status"'));
        $this->assertTrue($page->contains('Back to the workflow'), 'The page links back to the owning workflow\'s editor.');
    }

    public function test_admin_can_add_a_status(): void
    {
        $admin = $this->adminSession();
        $response = $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => 'BLOCKED', 'parent_workflow_id' => (string)$this->generalWorkflowId()]);
        $this->assertSame(302, $response->status);

        $page = $admin->get('/?page=workflow_edit&id=' . $this->generalWorkflowId());
        $this->assertTrue($page->contains('BLOCKED'));
        // #51: the flash names the workflow landing ('Status added to the
        // workflow.') and the save redirects to the workflow edit page - the
        // session flash still renders on this first follow-up page.
        $this->assertTrue($page->contains('Status added to the workflow.'));

        $newTaskPage = $admin->get('/?page=new');
        $this->assertTrue($newTaskPage->contains('BLOCKED'));
    }

    public function test_status_treated_as_done_is_marked_in_the_list(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => 'SHIPPED', 'is_done' => '1', 'parent_workflow_id' => (string)$this->generalWorkflowId()]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM statuses WHERE name='SHIPPED'")->fetchColumn();
        $page = $admin->get('/?page=status_edit&id=' . $id);
        $this->assertTrue($page->contains('SHIPPED'));
        $this->assertTrue($page->contains('Completion status'));
    }

    public function test_empty_status_names_are_rejected(): void
    {
        $admin = $this->adminSession();
        // #51: the parent workflow is refused FIRST ('Choose a workflow.'),
        // so the empty-name post carries one to reach the name check.
        $response = $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => '  ', 'parent_workflow_id' => (string)$this->generalWorkflowId()]);
        $this->assertSame(200, $response->status);
        $this->assertTrue($response->contains('Status name is required.'));
    }

    public function test_admin_can_create_users_who_can_then_log_in(): void
    {
        $admin = $this->adminSession();
        $response = $admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => 'dave',
            'display_name' => 'Dave User',
            'password' => 'DavePass12345',
            'role' => 'user',
        ]);
        $this->assertSame(302, $response->status);
        $this->assertStringContainsString('?page=users', (string)$response->header('location'), 'User actions redirect back to the Users page.');
        $this->assertTrue($admin->get('/?page=users')->contains('Dave User'));

        $dave = new AppSession('dave', 'DavePass12345');
        $tasks = $dave->get('/?');
        $this->assertSame(200, $tasks->status);
        $this->assertTrue($tasks->contains('Dave User'));

        $createdTask = $dave->createTask('Dave creates a task');
        $this->assertTrue($dave->taskPage($createdTask)->contains('Dave creates a task'));
    }

    public function test_user_creation_validates_password_length(): void
    {
        $admin = $this->adminSession();
        $response = $admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => 'eve',
            'display_name' => 'Eve User',
            'password' => 'short',
            'role' => 'user',
        ]);
        $this->assertSame(200, $response->status);
        $this->assertTrue($response->contains('Enter username, display name and a password of at least 10 characters.'));
        $this->assertSame(1, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM users')->fetchColumn());
    }
}
