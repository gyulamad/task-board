<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #167: the live "Selected: N" assignee count on both editing surfaces.
 *
 * - The task edit/create form shows the count next to the Assignees field
 *   label: the server renders the stored-roster count through
 *   tb_assignee_selected_badge() (the badge reads "Selected: 0" on a bare
 *   create - zero is never blank) and the #134 engine's delegated change
 *   listener keeps it live while boxes are ticked.
 * - The assignee quick-change popup ships a dedicated counter element
 *   (data-tb-assignee-pop-count) between the search box and the option list,
 *   written from the same picked set on every toggle; the save is a
 *   full-reload round-trip, so the post-save reopen reads the saved roster.
 *
 * The suite has no JS runner: the served pages pin the badge markup and the
 * initial counts; the engine scripts pin the counter element and the update
 * path. The live toggle/save behavior was verified in a real browser on the
 * suite-booted app (see the task report).
 */
final class AssigneeSelectedCountTest extends E2eTestCase
{
    private function createUser(string $username, string $display, string $password): int
    {
        $this->adminSession()->post('/?page=admin', [
            'action' => 'add_user', 'username' => $username,
            'display_name' => $display, 'password' => $password, 'role' => 'user',
        ]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM users WHERE username='" . $username . "'")->fetchColumn();
        $this->assertGreaterThan(0, $id, 'The test user was created.');
        return $id;
    }

    private function assertBadgeCount(string $body, int $expected, string $why): void
    {
        $this->assertStringContainsString('id="task-assignee-count"', $body, 'The Assignees label badge renders on the task form.');
        $this->assertStringContainsString('>Selected: ' . $expected . '</span>', $body, $why);
    }

    public function test_the_edit_form_label_carries_the_stored_roster_count(): void
    {
        $admin = $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $admin->createTask('Count target', ['assignees' => ['1', (string)$workerId]]);

        $page = $admin->get('/?page=edit&id=' . $taskId);
        $this->assertSame(200, $page->status);
        $this->assertBadgeCount($page->body, 2, 'The badge reads the stored roster (AC 1/2: the count equals the checked options).');
        // The badge sits NEXT TO the field label, inside the label element.
        $this->assertMatchesRegularExpression(
            '/<label class="form-label">Assignees <span class="badge[^"]*" id="task-assignee-count"/',
            $page->body,
            'The badge renders next to the field label (AC 2).'
        );
        // Exactly the two stored assignees render checked - the badge cannot drift from the boxes at render time.
        $this->assertStringContainsString('id="assignee-1" checked>', $page->body, 'The stored admin assignee renders checked.');
        $this->assertStringContainsString('id="assignee-' . $workerId . '" checked>', $page->body, 'The stored worker assignee renders checked.');
        $checked = preg_match_all('/name="assignees\[\]" value="\d+" id="assignee-\d+" checked>/', $page->body);
        $this->assertSame(2, $checked, 'Exactly the stored roster renders checked.');
        // The delegated updater ships with the form - the badge stays live while boxes toggle.
        $this->assertStringContainsString('<script data-tb-multi-count-engine>', $page->body, 'The #134 count engine ships on the task form.');
        $this->assertStringContainsString("badge.textContent='Selected: '+n;", $page->body, 'The delegated listener keeps the badge live (AC 2).');
    }

    public function test_the_create_form_renders_zero_never_blank(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=new');
        $this->assertSame(200, $page->status);
        $this->assertBadgeCount($page->body, 0, 'A bare create reads Selected: 0 - zero renders, never blank (AC 3).');
    }

    public function test_the_quick_change_popup_ships_the_counter_element(): void
    {
        $admin = $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $taskId = $admin->createTask('Popup count target', ['assignees' => [(string)$workerId]]);

        $page = $admin->taskPage($taskId);
        $this->assertSame(200, $page->status);
        // The popup engine serves on the task page with the dedicated counter.
        $this->assertStringContainsString('<script data-tb-pick-engine>', $page->body, 'The assignee popup engine serves on the task page.');
        $this->assertStringContainsString("countEl.setAttribute('data-tb-assignee-pop-count','1');", $page->body, 'The counter element is its own pin (AC 1).');
        $this->assertStringContainsString("countEl.textContent='Selected: 0';", $page->body, 'The counter starts at Selected: 0, never blank (AC 3).');
        $this->assertStringContainsString("if(countEl){countEl.textContent='Selected: '+pickedCount;}", $page->body, 'Every toggle writes the picked set into the counter (AC 1).');
        // The trigger and its roster payload are untouched - no regression to the #297/#156 save flow (AC 4).
        $this->assertStringContainsString('<button type="button" class="tb-assignee-pick" data-tb-pick="assignees" data-tb-task-id="' . $taskId . '"', $page->body, 'The trigger markup is unchanged.');
        $this->assertStringContainsString("'action','set_task_assignees'", $page->body, 'The save posts the dedicated assignees-only action (the engine-built form).');
    }

    public function test_the_post_save_round_trip_reads_the_saved_roster(): void
    {
        $admin = $this->adminSession();
        $workerId = $this->createUser('worker', 'Worker User', 'WorkerPass12345');
        $thirdId = $this->createUser('third', 'Third User', 'ThirdPass123456');
        $taskId = $admin->createTask('Round trip target', ['assignees' => ['1']]);

        // The popup save posts the picked roster to the dedicated action (the #297 flow).
        $save = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'set_task_assignees', 'id' => (string)$taskId,
            'assignees' => ['1', (string)$workerId, (string)$thirdId],
        ]);
        $this->assertSame(302, $save->status, 'The assignees-only save redirects like every quick save.');

        // The post-save render: the popup's data-tb-selected payload and the
        // edit-form badge both read the saved three-roster.
        $taskPage = $admin->taskPage($taskId);
        $this->assertSame(200, $taskPage->status);
        $this->assertMatchesRegularExpression('/data-tb-selected="\[1,' . $workerId . ',' . $thirdId . '\]"/', $taskPage->body, 'The popup reopen reads the saved roster (AC 1: updated after the save).');

        $editPage = $admin->get('/?page=edit&id=' . $taskId);
        $this->assertSame(200, $editPage->status);
        $this->assertBadgeCount($editPage->body, 3, 'The edit-form badge reads the saved roster after the round trip.');
        $checked = preg_match_all('/name="assignees\[\]" value="\d+" id="assignee-\d+" checked>/', $editPage->body);
        $this->assertSame(3, $checked, 'Exactly the saved three render checked.');
    }
}
