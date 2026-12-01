<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;

/**
 * Task #32: mobile friendly navigation.
 *
 * On small screens the whole menu (links, theme switcher, sign-out) lives in a
 * Bootstrap collapse container that drops down only when the hamburger toggler
 * is pressed; from the lg breakpoint up the bar stays expanded exactly as
 * before. The toggle itself is powered by the bootstrap.bundle.min.js script
 * that render_footer() already loads, so the tests pin the markup contract:
 * toggler wired to the collapsible container, every entry inside it, and no
 * toggler at all for anonymous visitors (nothing to collapse).
 *
 * Task #192: the navigation redesign safety scaffold. The bar now carries
 * exactly two menu items - "Old menu" (a dropdown holding EVERY current
 * entry: same hrefs, same server-rendered badges, the admin group still
 * gated by is_admin() behind its own divider) and "New menu". The theme
 * switcher, the user text and Sign out are not menu items and stay on the
 * bar itself. The badge poller's lookup learned the dropdown-item shape so
 * the live badge swap keeps working on the moved entries.
 *
 * Task #254: the New menu is no longer a placeholder - it lists every
 * standalone page the router serves (each id-less ?page= route index.php
 * handles), grouped the way the pages group themselves, with the
 * Administration group behind the same is_admin() gate as the Old menu's
 * admin entries. The record-bound views (?page=task&id=… and friends) and
 * the data endpoints answer 404 or stream bytes on a bare request, so a
 * menu link can not open them and they stay off the list.
 */
final class NavbarTest extends E2eTestCase
{
    /** Creates a plain (non-admin) user through the real admin form and logs them in. */
    private function createRegularUser(AppSession $admin, string $username): AppSession
    {
        $admin->post('/?page=users', [
            'action' => 'add_user',
            'username' => $username,
            'display_name' => ucfirst($username),
            'password' => $username . 'Pass12345',
            'role' => 'user',
        ]);
        return new AppSession($username, $username . 'Pass12345');
    }

    public function test_signed_in_pages_render_a_hamburger_toggler_and_a_collapsible_menu(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=tasks');
        $this->assertSame(200, $page->status);

        // The toggler: a real button wired to the collapsible container.
        $this->assertTrue($page->contains('<button class="navbar-toggler ms-auto" type="button"'), 'The hamburger button must be rendered.');
        $this->assertTrue($page->contains('data-bs-toggle="collapse"'));
        $this->assertTrue($page->contains('data-bs-target="#tb-navbar"'));
        $this->assertTrue($page->contains('aria-controls="tb-navbar"'));
        $this->assertTrue($page->contains('aria-label="Toggle navigation"'));
        $this->assertTrue($page->contains('<span class="navbar-toggler-icon"></span>'));

        // The whole menu lives inside the collapsible container.
        $this->assertTrue($page->contains('<div class="collapse navbar-collapse" id="tb-navbar">'));
        $this->assertTrue($page->contains('href="?page=tasks">Tasks</a>'));  // #57: the menu entry opens the canonical task list page; #192 moved it into the Old menu dropdown, the href target is unchanged.
        $this->assertTrue($page->contains('href="?page=projects">Projects</a>'));  // #81: the menu entry opens the projects page.
        $this->assertTrue($page->contains('href="?page=templates">Templates</a>'));  // #82: the menu entry opens the templates page.
        $this->assertTrue($page->contains('href="?page=messages">Messages</a>'));  // #85: the menu entry opens the messenger page.
        $this->assertTrue($page->contains('href="?page=notifications">Notifications</a>'));  // #85: the menu entry opens the notification stream.

        // From lg up the bar must keep its always-expanded behaviour.
        $this->assertTrue($page->contains('navbar navbar-expand-lg navbar-dark bg-dark'));

        // The toggler is inert without the bundle script; render_footer loads it.
        $this->assertTrue($page->contains('bootstrap.bundle.min.js'));
    }

    public function test_the_signed_in_navbar_renders_the_old_menu_and_new_menu_items(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=tasks');
        $this->assertSame(200, $page->status);

        // #192 step 1: both new menu items exist, wired as Bootstrap dropdowns.
        $this->assertTrue($page->contains('data-bs-toggle="dropdown" aria-expanded="false">Old menu</a>'), 'The Old menu item must be rendered.');
        $this->assertTrue($page->contains('data-bs-toggle="dropdown" aria-expanded="false">New menu</a>'), 'The New menu item must be rendered.');
        $this->assertSame(2, substr_count($page->body, '<div class="nav-item dropdown">'), 'Exactly the two menu dropdowns are on the bar.');
        $this->assertSame(2, substr_count($page->body, 'class="dropdown-menu dropdown-menu-dark"'), 'Both dropdowns render their panel in the dark navbar style.');
    }

    public function test_the_old_menu_dropdown_carries_every_current_entry(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=tasks');

        // #192 step 2: nothing lost - every current navigation entry is a
        // dropdown item now, same href, same label.
        $entries = [
            'tasks' => 'Tasks',
            'kanban' => 'Kanban',
            'waterflow' => 'Waterflow',
            'projects' => 'Projects',
            'templates' => 'Templates',
            'documents' => 'Know-hows',
            'messages' => 'Messages',
            'notifications' => 'Notifications',
            'settings' => 'Settings',
        ];
        foreach ($entries as $slug => $label) {
            $this->assertTrue(
                $page->contains('<a class="dropdown-item" href="?page=' . $slug . '">' . $label . '</a>'),
                'The ' . $label . ' entry must move into the Old menu dropdown unchanged.'
            );
        }
        $this->assertTrue($page->contains('<h6 class="dropdown-header">Everything from the current navigation</h6>'), 'The dropdown labels its contents.');
    }

    public function test_the_admin_entries_live_in_the_old_menu_dropdown_gated_by_is_admin(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/');
        $this->assertTrue($page->contains('<a class="dropdown-item" href="?page=admin">Administration</a>'));
        $this->assertTrue($page->contains('<a class="dropdown-item" href="?page=activity_settings">Activity periods</a>'));
        $this->assertTrue($page->contains('<a class="dropdown-item" href="?page=updates">Software updates</a>'));
        $this->assertTrue($page->contains('<hr class="dropdown-divider">'), 'The admin group stays visually separated inside the dropdown.');
    }

    public function test_non_admin_users_get_the_menus_but_not_the_admin_entries(): void
    {
        $admin = $this->adminSession();
        $nora = $this->createRegularUser($admin, 'nora');
        $page = $nora->get('/?page=tasks');
        $this->assertSame(200, $page->status);

        // The two menu items are for everybody...
        $this->assertTrue($page->contains('data-bs-toggle="dropdown" aria-expanded="false">Old menu</a>'));
        $this->assertTrue($page->contains('data-bs-toggle="dropdown" aria-expanded="false">New menu</a>'));
        $this->assertTrue($page->contains('<a class="dropdown-item" href="?page=settings">Settings</a>'));
        // ...the admin group is not (the same is_admin() gate as before #192).
        $this->assertFalse($page->contains('href="?page=admin">Administration</a>'), 'Non-admins must not see the Administration entry.');
        $this->assertFalse($page->contains('href="?page=activity_settings">Activity periods</a>'));
        $this->assertFalse($page->contains('href="?page=updates">Software updates</a>'));
    }

    public function test_the_new_menu_lists_every_standalone_page_the_router_serves(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=tasks');
        $this->assertSame(200, $page->status);

        // #254: every standalone ?page= route index.php handles is reachable
        // from the New menu, grouped the way the pages group themselves.
        // (#266) the sign-out status checklist joins the Board group.
        $groups = [
            'Board' => ['tasks' => 'Tasks', 'kanban' => 'Kanban', 'waterflow' => 'Waterflow', 'archive' => 'Archive', 'activity' => 'Activity', 'signout_status' => 'Sign out status'],
            'Create' => ['new' => 'New task', 'project_new' => 'New project', 'template_new' => 'New template', 'workflow_new' => 'New workflow', 'document_new' => 'New know-how'],
            'Manage' => ['projects' => 'Projects', 'templates' => 'Templates', 'workflows' => 'Workflows', 'documents' => 'Know-hows'],
            'Communicate' => ['messages' => 'Messages', 'notifications' => 'Notifications', 'settings' => 'Settings'],
        ];
        foreach ($groups as $group => $entries) {
            $this->assertTrue($page->contains('<h6 class="dropdown-header">' . $group . '</h6>'), 'The New menu labels the ' . $group . ' group.');
            foreach ($entries as $slug => $label) {
                $this->assertTrue(
                    $page->contains('<a class="dropdown-item" href="?page=' . $slug . '">' . $label . '</a>'),
                    'The New menu must list the ' . $label . ' page.'
                );
            }
        }
        // The Administration group renders for an admin, behind the same
        // is_admin() gate the Old menu's admin entries use.
        $this->assertTrue($page->contains('<h6 class="dropdown-header">Administration</h6>'), 'The admin group is labelled too.');
        foreach (['admin' => 'Administration', 'users' => 'Users', 'statuses' => 'Task statuses', 'activity_settings' => 'Activity periods', 'updates' => 'Software updates'] as $slug => $label) {
            $this->assertTrue(
                $page->contains('<a class="dropdown-item" href="?page=' . $slug . '">' . $label . '</a>'),
                'The New menu must list the ' . $label . ' page for an admin.'
            );
        }
        $this->assertFalse($page->contains('Nothing here yet'), 'The empty-placeholder wording must not survive the populated menu.');

        // The record-bound views answer 404 on a bare request and the data
        // endpoints stream bytes or run cron - neither can open from a bare
        // menu link, so none of them may appear as one.
        foreach (['task', 'edit', 'project', 'project_edit', 'template_edit', 'workflow_edit', 'document', 'document_edit', 'status_edit', 'user', 'task_history', 'cronjob', 'badges', 'favicon', 'messages_live', 'messages_more', 'notification_seen', 'download', 'doc_download', 'message_download', 'login', 'install'] as $never) {
            $this->assertFalse(
                $page->contains('<a class="dropdown-item" href="?page=' . $never . '"'),
                'The ?page=' . $never . ' route must not appear as a bare menu entry.'
            );
        }
    }

    public function test_every_new_menu_target_renders_for_the_role_it_is_gated_to(): void
    {
        // #254: the menu promises access from every route - the promise is only
        // honest if every entry it renders actually opens for the role that
        // sees it.
        $admin = $this->adminSession();
        foreach (['tasks', 'kanban', 'waterflow', 'archive', 'activity', 'signout_status', 'new', 'project_new', 'template_new', 'workflow_new', 'document_new', 'projects', 'templates', 'workflows', 'documents', 'messages', 'notifications', 'settings', 'admin', 'users', 'statuses', 'activity_settings', 'updates'] as $slug) {
            $this->assertSame(200, $admin->get('/?page=' . $slug)->status, '?page=' . $slug . ' must render for an admin.');
        }

        $nora = $this->createRegularUser($admin, 'nora');
        foreach (['tasks', 'kanban', 'waterflow', 'archive', 'activity', 'signout_status', 'new', 'project_new', 'template_new', 'workflow_new', 'document_new', 'projects', 'templates', 'workflows', 'documents', 'messages', 'notifications', 'settings'] as $slug) {
            $this->assertSame(200, $nora->get('/?page=' . $slug)->status, '?page=' . $slug . ' must render for a regular user.');
        }
        // The pages the menu hides from a non-admin keep answering 403 to a
        // hand-typed URL too (?page=admin keeps its pre-#42 fall-through to the
        // task list, the access-control suite pins that).
        foreach (['users', 'statuses', 'status_edit', 'activity_settings', 'updates'] as $slug) {
            $this->assertSame(403, $nora->get('/?page=' . $slug)->status, '?page=' . $slug . ' must stay admin-only.');
        }
    }

    public function test_non_admin_users_get_every_page_but_not_the_administration_group_in_the_new_menu(): void
    {
        $admin = $this->adminSession();
        $nora = $this->createRegularUser($admin, 'nora');
        $page = $nora->get('/?page=tasks');
        $this->assertSame(200, $page->status);

        // #254: a regular user sees every page they can open - including the
        // create forms and the archive/activity pages the Old menu does not
        // carry...
        foreach (['new' => 'New task', 'project_new' => 'New project', 'template_new' => 'New template', 'workflow_new' => 'New workflow', 'document_new' => 'New know-how', 'archive' => 'Archive', 'activity' => 'Activity', 'signout_status' => 'Sign out status'] as $slug => $label) {
            $this->assertTrue(
                $page->contains('<a class="dropdown-item" href="?page=' . $slug . '">' . $label . '</a>'),
                'The New menu must list the ' . $label . ' page for a regular user.'
            );
        }
        // ...and the Administration group is not rendered for them at all - no
        // entries, no divider, no header.
        foreach (['admin' => 'Administration', 'users' => 'Users', 'statuses' => 'Task statuses', 'activity_settings' => 'Activity periods', 'updates' => 'Software updates'] as $slug => $label) {
            $this->assertFalse(
                $page->contains('<a class="dropdown-item" href="?page=' . $slug . '">' . $label . '</a>'),
                'Non-admins must not see the ' . $label . ' entry in the New menu.'
            );
        }
        $this->assertFalse($page->contains('<h6 class="dropdown-header">Administration</h6>'), 'The Administration group header is admin-only too.');
    }

    public function test_the_badge_poller_still_finds_the_entries_inside_the_dropdown(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/');
        // #192: the entries render as dropdown items now, so the poller's
        // lookup must cover both shapes - without it the live badge swap
        // would go dark the moment the entries moved.
        $this->assertTrue(
            $page->contains('a.nav-link[href="?page=\'+kind+\'"],a.dropdown-item[href="?page=\'+kind+\'"]'),
            'The poller lookup covers the dropdown-item shape.'
        );
        $this->assertTrue($page->contains("apply('messages','New messages',d.messages|0);apply('notifications','New notifications',d.notifications|0)"), 'The poller still targets the two canonical badge entries.');
    }

    public function test_theme_switcher_and_sign_out_stay_in_the_menu(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/');
        $this->assertTrue($page->contains('name="theme"'), 'The theme switcher must stay reachable in the menu.');
        $this->assertTrue($page->contains('action="?page=logout"'), 'Sign out must stay reachable in the menu.');
        $this->assertTrue($page->contains('navbar-text mx-2'), 'The signed-in user name stays in the menu.');
    }

    public function test_the_brand_link_opens_the_kanban_board(): void
    {
        // Task #203: "On the top header the Task Board should link to the
        // kanban board" — the brand is the bar's most prominent click target,
        // and the operator's home surface is the kanban board, so the brand
        // anchor now carries the kanban href instead of the bare "?"
        // (which resolves to the plain task list). The two "Back to …" buttons
        // on the Archive and Activity pages keep their href="?" back-to-list
        // behaviour — this pins the BRAND anchor only, both by the positive
        // shape and by the absence of the old bare brand link.
        $admin = $this->adminSession();
        $page = $admin->get('/?page=tasks');
        $this->assertSame(200, $page->status);
        $this->assertTrue(
            $page->contains('<a class="navbar-brand" href="?page=kanban">'),
            'The brand link must open the kanban board.'
        );
        $this->assertFalse(
            $page->contains('<a class="navbar-brand" href="?">'),
            'The brand must not fall back to the bare task-list link.'
        );
    }

    public function test_anonymous_pages_render_no_toggler(): void
    {
        $page = $this->session->get('/?page=login');
        $this->assertSame(200, $page->status);
        $this->assertFalse($page->contains('navbar-toggler'), 'Without a signed-in user there is nothing to collapse.');
        $this->assertFalse($page->contains('tb-navbar'));
        $this->assertTrue($page->contains('navbar navbar-expand-lg navbar-dark bg-dark'), 'The bar itself still renders for the brand.');
    }

    public function test_anonymous_pages_render_no_old_or_new_menu(): void
    {
        $page = $this->session->get('/?page=login');
        // #192: the menus live inside the user() gate like every entry before them.
        $this->assertFalse($page->contains('Old menu'), 'Anonymous visitors get no menu items.');
        $this->assertFalse($page->contains('New menu'), 'Anonymous visitors get no menu items.');
    }
}
