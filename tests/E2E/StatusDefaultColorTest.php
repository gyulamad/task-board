<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #230: the default status colour becomes a board setting - a status
 * without its own stored colour renders in the configured default (gray on a
 * fresh board) on every badge of the board, instead of the built-in white
 * the board has always used. The report: "Each kanban statuses can have a
 * selected color but the default is white. I would like to be able to set the
 * default color in settings which is gray by default."
 *
 * The one shared renderer (tb_status_badge, #216) reads the app_settings
 * value, so the setting covers every surface at once; the statuses page
 * (where the per-status colours are managed) carries the form, the
 * classic-white checkbox stores the #106-style disable marker and brings the
 * old look back; a stored per-status colour still wins over the default.
 */
final class StatusDefaultColorTest extends E2eTestCase
{
    public function test_an_uncoloured_status_renders_the_gray_default(): void
    {
        // A fresh board: no setting stored, so the report's gray default is
        // in force - the TODO badge on the task list renders exactly like a
        // stored #6c757d status would.
        $admin = $this->adminSession();
        $admin->createTask('Default colour task');

        $list = $admin->get('/?page=tasks');
        $this->assertSame(200, $list->status);
        $this->assertTrue($list->contains('<span class="badge border" style="background-color:#6c757d;color:#ffffff">TODO</span>'), 'the uncoloured TODO badge renders the gray default (#230)');
        $this->assertFalse($list->contains('<span class="badge text-bg-light border">TODO</span>'), 'the classic white badge is gone from the status cell');

        // The kanban board and the waterflow chart go through the same
        // helper, so the same badge markup covers them without any per-page
        // branch.
        $kanban = $admin->get('/?page=kanban');
        $this->assertTrue($kanban->contains('<span class="badge border" style="background-color:#6c757d;color:#ffffff">TODO</span>'), 'the kanban column header follows the same default');
        $waterflow = $admin->get('/?page=waterflow');
        $this->assertTrue($waterflow->contains('<span class="badge border" style="background-color:#6c757d;color:#ffffff">TODO</span>'), 'the waterflow legend follows the same default');
    }

    public function test_a_stored_per_status_colour_still_wins(): void
    {
        // #42's contract is untouched: the status's own colour renders as
        // before; only the fallback changed.
        $admin = $this->adminSession();
        $admin->post('/?page=statuses', [
            'action' => 'edit_status', 'id' => '1',
            'name' => 'TODO', 'sort_order' => '1', 'color' => '#0D6EFD',
        ]);
        $admin->createTask('Coloured task');

        $list = $admin->get('/?page=tasks');
        $this->assertTrue($list->contains('<span class="badge border" style="background-color:#0d6efd;color:#ffffff">TODO</span>'), 'the stored status colour renders as before');
        $this->assertFalse($list->contains('background-color:#6c757d'), 'no gray default leaks onto a coloured status');
    }

    public function test_the_settings_form_saves_a_new_default(): void
    {
        // The Default colour form on the Task statuses page: save a blue
        // default through the real POST, every uncoloured badge follows it,
        // and the picker re-renders the stored value.
        $admin = $this->adminSession();

        $page = $admin->get('/?page=statuses');
        $this->assertTrue($page->contains('name="action" value="save_status_default_color"'), 'the statuses page carries the Default colour form');
        $this->assertTrue($page->contains('id="status-default-color" value="#6c757d"'), 'the picker starts at the gray default');

        $saved = $admin->post('/?page=statuses', [
            'action' => 'save_status_default_color', 'color' => '#0D6EFD',
        ]);
        $this->assertSame(302, $saved->status);
        $this->assertSame('#0d6efd', TestServer::pdo()->query("SELECT value FROM app_settings WHERE name='status_default_color'")->fetchColumn(), 'the value is stored normalized lowercase');

        $admin->createTask('Blue default task');
        $list = $admin->get('/?page=tasks');
        $this->assertTrue($list->contains('<span class="badge border" style="background-color:#0d6efd;color:#ffffff">TODO</span>'), 'the uncoloured badges follow the saved default');

        $again = $admin->get('/?page=statuses');
        $this->assertTrue($again->contains('id="status-default-color" value="#0d6efd"'), 'the form renders the stored value');
    }

    public function test_the_classic_white_checkbox_stores_the_disable_marker(): void
    {
        // The escape hatch: ticking the checkbox brings the pre-#230 white
        // badge back - the same dual shape #106's indicator saves under.
        $admin = $this->adminSession();

        $saved = $admin->post('/?page=statuses', [
            'action' => 'save_status_default_color', 'color' => '#0D6EFD', 'classic_white' => '1',
        ]);
        $this->assertSame(302, $saved->status);
        $this->assertSame('disabled', TestServer::pdo()->query("SELECT value FROM app_settings WHERE name='status_default_color'")->fetchColumn(), 'the disable marker is stored');

        $admin->createTask('White again task');
        $list = $admin->get('/?page=tasks');
        $this->assertTrue($list->contains('<span class="badge text-bg-light border">TODO</span>'), 'the classic white badge renders again');
        $this->assertFalse($list->contains('background-color:#6c757d'), 'no gray default leaks through the disable marker');

        $page = $admin->get('/?page=statuses');
        $this->assertTrue($page->contains('id="status-default-classic" checked'), 'the checkbox re-renders the disabled state');
    }

    public function test_a_junk_stored_value_falls_back_to_the_default(): void
    {
        // A tampered or legacy row must never produce unusable badge markup:
        // the loader falls back to the gray default instead.
        $admin = $this->adminSession();
        // #248: the upsert is dialect-branched - INSERT OR REPLACE is the
        // SQLite idiom (the production writers branch the same way), MySQL
        // takes ON DUPLICATE KEY UPDATE.
        $upsert = TestServer::dbMode() === 'mysql'
            ? 'INSERT INTO app_settings(name,value) VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)'
            : 'INSERT OR REPLACE INTO app_settings(name,value) VALUES(?,?)';
        TestServer::pdo()->prepare($upsert)->execute(['status_default_color', '<script>']);
        $admin->createTask('Junk setting task');
        $list = $admin->get('/?page=tasks');
        $this->assertTrue($list->contains('<span class="badge border" style="background-color:#6c757d;color:#ffffff">TODO</span>'), 'the junk value renders the gray default, never the junk');

        TestServer::pdo()->prepare('UPDATE app_settings SET value=? WHERE name=?')->execute(['#ABC', 'status_default_color']);
        $list = $admin->get('/?page=tasks');
        $this->assertTrue($list->contains('background-color:#6c757d'), 'a malformed hex falls back to the gray default too');
    }

    public function test_the_default_colour_form_is_admin_only(): void
    {
        // The statuses page is admin-gated, so a non-admin never sees the
        // form; the save action itself rides the same dispatcher guard as
        // every admin action - a non-admin POST falls through and touches
        // nothing.
        $admin = $this->adminSession();

        $worker = new AppSession();
        $workerUser = 'worker' . substr(md5((string)mt_rand()), 0, 6);
        $admin->post('/?page=admin', ['action' => 'add_user', 'username' => $workerUser, 'display_name' => 'Worker', 'password' => 'WorkerPass12345', 'role' => 'user']);
        $worker->post('/?page=login', ['username' => $workerUser, 'password' => 'WorkerPass12345']);

        $this->assertSame(403, $worker->get('/?page=statuses')->status, 'the statuses page stays admin-only');
        $this->assertSame(200, $worker->post('/?page=tasks', ['action' => 'save_status_default_color', 'color' => '#FF0000'])->status, 'a non-admin POST falls through to the page render like every other admin action');
        $this->assertSame(0, (int)TestServer::pdo()->query("SELECT COUNT(*) FROM app_settings WHERE name='status_default_color'")->fetchColumn(), 'the refused save wrote nothing');
    }

    public function test_an_invalid_colour_is_refused_with_a_visible_error(): void
    {
        // The house validation shape: a bad value throws the same visible
        // RuntimeException flash the other forms use, and nothing is stored.
        $admin = $this->adminSession();
        $saved = $admin->post('/?page=statuses', [
            'action' => 'save_status_default_color', 'color' => 'red',
        ]);
        $this->assertSame(200, $saved->status, 'the error renders instead of a redirect');
        $this->assertTrue($saved->contains('Status colour must be a #RRGGBB hex value'), 'the exact validation message renders');
        $this->assertSame(0, (int)TestServer::pdo()->query("SELECT COUNT(*) FROM app_settings WHERE name='status_default_color'")->fetchColumn(), 'nothing was stored');
    }
}
