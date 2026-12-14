<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\HttpResponse;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #196: the advanced filter set gains a creator filter (tasks.created_by),
 * implemented once on the shared filter layer (tb_task_filters_where +
 * tb_render_task_filter_card) and surfaced on every advanced-filter page - the
 * task list, the kanban board and the waterflow chart. The filter is a
 * multi-select of user ids (every task has exactly one creator, so there is no
 * special keyword), saved searches store and replay it, and no selection means
 * no behavior change.
 */
final class CreatorFilterTest extends E2eTestCase
{
    private int $adminId;
    private int $daveId;

    private function seed(): array
    {
        $admin = $this->adminSession();
        $this->createUser($admin, 'dave', 'Dave Creator', 'DavePass12345');
        $this->adminId = $this->userId('admin');
        $this->daveId = $this->userId('dave');

        // One task per creator, made through the real form by that account, so
        // tasks.created_by carries the maker. Distinct titles keep the
        // contains() assertions free of cross-matches.
        $adminTask = $admin->createTask('Admin made Alpha', ['workflow_id' => $this->generalWfId()]);
        $dave = new AppSession('dave', 'DavePass12345');
        $daveTask = $dave->createTask('Dave made Beta', ['workflow_id' => $this->generalWfId()]);
        return [$admin, $dave, $adminTask, $daveTask];
    }

    private function createUser(AppSession $admin, string $username, string $display, string $password): void
    {
        $response = $admin->post('/?page=admin', [
            'action' => 'add_user',
            'username' => $username,
            'display_name' => $display,
            'password' => $password,
            'role' => 'user',
        ]);
        $this->assertSame(302, $response->status);
    }

    private function userId(string $username): int
    {
        $s = TestServer::pdo()->prepare('SELECT id FROM users WHERE username=?');
        $s->execute([$username]);
        $id = $s->fetchColumn();
        $this->assertNotFalse($id, 'User ' . $username . ' does not exist.');
        return (int)$id;
    }

    public function test_task_list_narrows_to_the_picked_creators(): void
    {
        [, , $adminTask, $daveTask] = $this->seed();

        // One creator picked: only that maker's tasks stay.
        $daveOnly = $this->admin->get('/?page=tasks&creator[]=' . $this->daveId);
        $this->assertSame(200, $daveOnly->status);
        $this->assertTrue($daveOnly->contains('#' . $daveTask . ' · Dave made Beta'));
        $this->assertFalse($daveOnly->contains('#' . $adminTask . ' · Admin made Alpha'), 'The admin-made task is outside the creator filter.');

        // Both creators picked: inside one dropdown values match any of them.
        $both = $this->admin->get('/?page=tasks&creator[]=' . $this->adminId . '&creator[]=' . $this->daveId);
        $this->assertTrue($both->contains('#' . $adminTask . ' · Admin made Alpha'));
        $this->assertTrue($both->contains('#' . $daveTask . ' · Dave made Beta'));

        // A legacy scalar URL (?creator=N) filters the same way.
        $legacy = $this->admin->get('/?page=tasks&creator=' . $this->daveId);
        $this->assertTrue($legacy->contains('#' . $daveTask . ' · Dave made Beta'));
        $this->assertFalse($legacy->contains('#' . $adminTask . ' · Admin made Alpha'));
    }

    public function test_no_creator_pick_keeps_the_list_unfiltered(): void
    {
        [, , $adminTask, $daveTask] = $this->seed();

        $plain = $this->admin->get('/?page=tasks');
        $this->assertTrue($plain->contains('#' . $adminTask . ' · Admin made Alpha'));
        $this->assertTrue($plain->contains('#' . $daveTask . ' · Dave made Beta'));

        // Crafted values are not creator ids: keywords and garbage filter
        // nothing, exactly like every other multi-select ignores them.
        $junk = $this->admin->get('/?page=tasks&creator[]=unassigned&creator[]=none&creator[]=garbage&creator[]=0');
        $this->assertTrue($junk->contains('#' . $adminTask . ' · Admin made Alpha'), 'A crafted creator value filters nothing.');
        $this->assertTrue($junk->contains('#' . $daveTask . ' · Dave made Beta'));
    }

    public function test_creator_filter_combines_with_other_dropdowns(): void
    {
        [, , $adminTask, $daveTask] = $this->seed();

        // Dave's task sits on the bootstrap workflow's first status; the
        // admin-created Alpha holds the same status, so the status pick alone
        // keeps both while adding the creator pick narrows to Dave's task.
        $statusId = (int)TestServer::pdo()->query('SELECT status_id FROM tasks WHERE id=' . $daveTask)->fetchColumn();
        $statusOnly = $this->admin->get('/?page=tasks&status[]=' . $statusId);
        $this->assertTrue($statusOnly->contains('#' . $daveTask . ' · Dave made Beta'));
        $this->assertTrue($statusOnly->contains('#' . $adminTask . ' · Admin made Alpha'), 'The status pick alone keeps both makers tasks.');

        $combined = $this->admin->get('/?page=tasks&status[]=' . $statusId . '&creator[]=' . $this->daveId);
        $this->assertTrue($combined->contains('#' . $daveTask . ' · Dave made Beta'));
        $this->assertFalse($combined->contains('#' . $adminTask . ' · Admin made Alpha'), 'A different dropdown (status) and the creator dropdown combine with AND.');
    }

    public function test_kanban_and_waterflow_narrow_by_creator(): void
    {
        [, , $adminTask, $daveTask] = $this->seed();

        // The kanban board shares the filter layer: the creator pick narrows
        // the cards and keeps the option marked.
        $board = $this->admin->get('/?page=kanban&creator[]=' . $this->daveId)->body;
        $this->assertStringContainsString('href="?page=task&id=' . $daveTask . '">#' . $daveTask . ' · Dave made Beta</a>', $board);
        $this->assertStringNotContainsString('Admin made Alpha', $board);
        $this->assertStringContainsString('value="' . $this->daveId . '" selected', $board);

        $water = $this->admin->get('/?page=waterflow&creator[]=' . $this->daveId);
        $this->assertSame(200, $water->status);
        $this->assertTrue($water->contains('Dave made Beta'));
        $this->assertFalse($water->contains('Admin made Alpha'), 'The waterflow chart narrows by creator too.');
    }

    public function test_the_filter_card_renders_the_creator_dropdown_and_opens_active(): void
    {
        $this->seed();

        // The dropdown renders from the shared card on every surface, empty
        // pick included.
        foreach (['tasks', 'kanban', 'waterflow'] as $surf) {
            $page = $this->admin->get('/?page=' . $surf);
            $this->assertSame(200, $page->status);
            $this->assertTrue($page->contains('id="filter-creator"'), 'The ' . $surf . ' card renders the creator dropdown.');
            $this->assertTrue($page->contains('name="creator[]"'), 'The creator dropdown submits the creator[] multi key.');
        }

        // An active creator pick opens the advanced area and marks the option.
        $active = $this->admin->get('/?page=tasks&creator[]=' . $this->adminId);
        $this->assertTrue($active->contains('class="collapse show" id="advanced-filters"'), 'An applied creator filter opens the area.');
        $this->assertTrue($active->contains('<span class="badge text-bg-info ms-1">on</span>'), 'The toggle marks the advanced area as on.');
        $this->assertTrue($active->contains('<option value="' . $this->adminId . '" selected>'), 'The picked creator stays marked in the dropdown.');

        // The quick search form carries the active creator filter as hidden
        // fields, so a search never drops the narrowing.
        $this->assertTrue($active->contains('<input type="hidden" name="creator[]" value="' . $this->adminId . '">'));
    }

    public function test_saved_searches_store_and_replay_the_creator_filter(): void
    {
        [, , $adminTask, $daveTask] = $this->seed();

        // Saving a search with a creator pick stores the whitelisted creator
        // part of the URL and redirects to the stored link.
        $save = $this->admin->post('/?page=tasks', ['action' => 'save_search', 'name' => 'Dave made', 'creator' => [(string)$this->daveId]]);
        $this->assertSame(302, $save->status);
        $this->assertSame('?page=tasks&creator%5B0%5D=' . $this->daveId, $save->header('location'), 'The redirect is the stored search link.');

        $row = TestServer::pdo()->query("SELECT query FROM saved_searches WHERE name='Dave made'")->fetch();
        $this->assertNotFalse($row, 'The saved search is stored.');
        $this->assertSame('creator%5B0%5D=' . $this->daveId, $row['query'], 'The stored query keeps the creator filter.');

        // Opening the stored link narrows the list to the stored creator.
        $open = $this->admin->get('/?page=tasks&creator%5B0%5D=' . $this->daveId);
        $this->assertTrue($open->contains('#' . $daveTask . ' · Dave made Beta'));
        $this->assertFalse($open->contains('#' . $adminTask . ' · Admin made Alpha'));

        // The card names the saved search the current view came from (#132).
        $this->assertTrue($open->contains('data-tb-saved-search-selected="Dave made"'), 'The creator-only view is recognized as the stored search.');
    }
}
