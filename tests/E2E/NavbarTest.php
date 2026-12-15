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
 *
 * Task #308: the navigation is flattened. The #192 scaffold is dismantled -
 * the "Old menu" dropdown is removed (the #254 New menu was a strict
 * superset of it: same hrefs, same server-rendered badges, the admin group)
 * and the New menu's group map is flattened into MAIN menus on the bar -
 * Board, Create, Manage, Communicate and the is_admin()-gated Administration
 * - each opening its own SUB-menu of the exact entries the #254 panel
 * carried.
 *
 * Task #30: Settings is not a communication page, so it left the Communicate
 * sub-menu and renders as its own plain top-level item on the bar, right
 * after Communicate - same route, same badge hook, for admins and regular
 * users alike; Communicate holds exactly Messages and Notifications.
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
        $this->assertTrue($page->contains('href="?page=tasks">Tasks</a>'));  // #57: the menu entry opens the canonical task list page; #308 renders it in the Board sub-menu, the href target is unchanged.
        $this->assertTrue($page->contains('href="?page=projects">Projects</a>'));  // #81: the menu entry opens the projects page.
        $this->assertTrue($page->contains('href="?page=templates">Templates</a>'));  // #82: the menu entry opens the templates page.
        $this->assertTrue($page->contains('href="?page=messages">Messages</a>'));  // #85: the menu entry opens the messenger page.
        $this->assertTrue($page->contains('href="?page=notifications">Notifications</a>'));  // #85: the menu entry opens the notification stream.

        // From lg up the bar must keep its always-expanded behaviour.
        $this->assertTrue($page->contains('navbar navbar-expand-lg navbar-dark bg-dark'));

        // The toggler is inert without the bundle script; render_footer loads it.
        $this->assertTrue($page->contains('bootstrap.bundle.min.js'));
    }

    public function test_the_signed_in_navbar_renders_the_flattened_main_menus(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=tasks');
        $this->assertSame(200, $page->status);

        // #308: the #192 scaffold is gone - no "Old menu" dropdown, no single
        // "New menu" mega panel; the group map renders as MAIN menus on the
        // bar, each wired as a Bootstrap dropdown, and for an admin exactly
        // the four groups plus the gated Administration menu are on the bar.
        $this->assertFalse($page->contains('Old menu'), 'The Old menu dropdown must be removed.');
        $this->assertFalse($page->contains('New menu'), 'The single New menu toggle must be replaced by the flattened main menus.');
        foreach (['Board', 'Create', 'Manage', 'Communicate', 'Administration'] as $menu) {
            $this->assertTrue(
                $page->contains('data-bs-toggle="dropdown" aria-expanded="false">' . $menu . '</a>'),
                'The ' . $menu . ' main menu must be rendered.'
            );
        }
        $this->assertSame(5, substr_count($page->body, '<div class="nav-item dropdown">'), 'Exactly the flattened main menus are on the bar.');
        $this->assertSame(5, substr_count($page->body, 'class="dropdown-menu dropdown-menu-dark"'), 'Every main menu renders its panel in the dark navbar style.');
    }

    public function test_the_removed_old_menu_entries_all_survive_in_the_sub_menus(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=tasks');

        // #308: nothing lost by the removal - every entry the Old menu
        // carried renders as a dropdown item in the flattened main menus,
        // same href, same label, same dropdown-item shape.
        $this->assertFalse($page->contains('Everything from the current navigation'), 'The Old menu header is gone with the menu.');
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
            if ($slug === 'settings') {
                // (#30) Settings left the Communicate sub-menu: it is a plain
                // top-level item on the bar now, not a dropdown entry.
                $this->assertTrue(
                    $page->contains('<a class="nav-link" href="?page=settings">Settings</a>'),
                    'The Settings entry must be a top-level nav item after #30.'
                );
                continue;
            }
            $this->assertTrue(
                $page->contains('<a class="dropdown-item" href="?page=' . $slug . '">' . $label . '</a>'),
                'The ' . $label . ' entry must survive the flatten in a sub-menu.'
            );
        }
    }

    public function test_the_admin_entries_live_in_the_administration_main_menu_gated_by_is_admin(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/');
        $this->assertTrue($page->contains('data-bs-toggle="dropdown" aria-expanded="false">Administration</a>'), 'The Administration main menu is a dropdown on the bar.');
        $this->assertTrue($page->contains('<a class="dropdown-item" href="?page=admin">Administration</a>'));
        $this->assertTrue($page->contains('<a class="dropdown-item" href="?page=activity_settings">Activity periods</a>'));
        $this->assertTrue($page->contains('<a class="dropdown-item" href="?page=updates">Software updates</a>'));
    }

    public function test_non_admin_users_get_the_flattened_menus_but_not_the_administration_menu(): void
    {
        $admin = $this->adminSession();
        $nora = $this->createRegularUser($admin, 'nora');
        $page = $nora->get('/?page=tasks');
        $this->assertSame(200, $page->status);

        // The four group menus are for everybody...
        foreach (['Board', 'Create', 'Manage', 'Communicate'] as $menu) {
            $this->assertTrue(
                $page->contains('data-bs-toggle="dropdown" aria-expanded="false">' . $menu . '</a>'),
                'The ' . $menu . ' main menu must render for a regular user.'
            );
        }
        $this->assertSame(4, substr_count($page->body, '<div class="nav-item dropdown">'), 'A regular user sees exactly the four group menus.');
        $this->assertTrue($page->contains('<a class="nav-link" href="?page=settings">Settings</a>'), 'Settings is a top-level item for regular users too (#30).');
        // ...the Administration menu is not (the same is_admin() gate as before).
        $this->assertFalse($page->contains('data-bs-toggle="dropdown" aria-expanded="false">Administration</a>'), 'Non-admins must not see the Administration main menu.');
        $this->assertFalse($page->contains('href="?page=admin">Administration</a>'), 'Non-admins must not see the Administration entry.');
        $this->assertFalse($page->contains('href="?page=activity_settings">Activity periods</a>'));
        $this->assertFalse($page->contains('href="?page=updates">Software updates</a>'));
    }

    public function test_the_flattened_menus_list_every_standalone_page_the_router_serves(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=tasks');
        $this->assertSame(200, $page->status);

        // #254: every standalone ?page= route index.php handles is reachable
        // from the menus; #308 flattens the group map into main menus with
        // these entries as their sub-menus. (#266) the sign-out status
        // checklist stays in the Board group.
        $groups = [
            'Board' => ['tasks' => 'Tasks', 'kanban' => 'Kanban', 'waterflow' => 'Waterflow', 'archive' => 'Archive', 'activity' => 'Activity', 'signout_status' => 'My status'],
            'Create' => ['new' => 'New task', 'project_new' => 'New project', 'template_new' => 'New template', 'workflow_new' => 'New workflow', 'document_new' => 'New know-how'],
            'Manage' => ['projects' => 'Projects', 'templates' => 'Templates', 'workflows' => 'Workflows', 'documents' => 'Know-hows'],
            'Communicate' => ['messages' => 'Messages', 'notifications' => 'Notifications'],
        ];
        foreach ($groups as $group => $entries) {
            $this->assertTrue($page->contains('data-bs-toggle="dropdown" aria-expanded="false">' . $group . '</a>'), 'The flattened bar carries the ' . $group . ' main menu.');
            foreach ($entries as $slug => $label) {
                $this->assertTrue(
                    $page->contains('<a class="dropdown-item" href="?page=' . $slug . '">' . $label . '</a>'),
                    'The ' . $group . ' sub-menu must list the ' . $label . ' page.'
                );
            }
        }
        // (#30) Settings is no longer a Communicate entry - it is its own
        // plain top-level item on the bar, between Communicate and the
        // Administration menu.
        $this->assertTrue($page->contains('<a class="nav-link" href="?page=settings">Settings</a>'), 'The Settings top-level item must be on the bar (#30).');
        // The Administration menu renders for an admin, behind the same
        // is_admin() gate the Old menu's admin entries used. #201: the Task
        // statuses entry is gone with the retired ?page=statuses route.
        $this->assertTrue($page->contains('data-bs-toggle="dropdown" aria-expanded="false">Administration</a>'), 'The Administration main menu is on the bar too.');
        foreach (['admin' => 'Administration', 'users' => 'Users', 'activity_settings' => 'Activity periods', 'updates' => 'Software updates'] as $slug => $label) {
            $this->assertTrue(
                $page->contains('<a class="dropdown-item" href="?page=' . $slug . '">' . $label . '</a>'),
                'The Administration sub-menu must list the ' . $label . ' page for an admin.'
            );
        }
        $this->assertFalse($page->contains('<a class="dropdown-item" href="?page=statuses"'), '#201: the Administration sub-menu carries no Task statuses entry anymore.');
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

    public function test_every_flattened_menu_target_renders_for_the_role_it_is_gated_to(): void
    {
        // #254: the menus promise access from every route - the promise is only
        // honest if every entry they render actually opens for the role that
        // sees it. (#308) the flattened main menus carry the same route list.
        $admin = $this->adminSession();
        foreach (['tasks', 'kanban', 'waterflow', 'archive', 'activity', 'signout_status', 'new', 'project_new', 'template_new', 'workflow_new', 'document_new', 'projects', 'templates', 'workflows', 'documents', 'messages', 'notifications', 'settings', 'admin', 'users', 'activity_settings', 'updates'] as $slug) {
            $this->assertSame(200, $admin->get('/?page=' . $slug)->status, '?page=' . $slug . ' must render for an admin.');
        }
        // #201: ?page=statuses retired - the removed route answers like an
        // unknown page (the task list fall-through), so it renders 200 for
        // both roles and no longer belongs in the admin-only list.
        $this->assertSame(200, $admin->get('/?page=statuses')->status, 'The removed route falls through like an unknown page (#201).');

        $nora = $this->createRegularUser($admin, 'nora');
        foreach (['tasks', 'kanban', 'waterflow', 'archive', 'activity', 'signout_status', 'new', 'project_new', 'template_new', 'workflow_new', 'document_new', 'projects', 'templates', 'workflows', 'documents', 'messages', 'notifications', 'settings'] as $slug) {
            $this->assertSame(200, $nora->get('/?page=' . $slug)->status, '?page=' . $slug . ' must render for a regular user.');
        }
        // The pages the menu hides from a non-admin keep answering 403 to a
        // hand-typed URL too (?page=admin keeps its pre-#42 fall-through to the
        // task list, the access-control suite pins that; #201 removed
        // ?page=statuses from the gate list - the route falls through like an
        // unknown page).
        foreach (['users', 'status_edit', 'activity_settings', 'updates'] as $slug) {
            $this->assertSame(403, $nora->get('/?page=' . $slug)->status, '?page=' . $slug . ' must stay admin-only.');
        }
        $this->assertSame(200, $nora->get('/?page=statuses')->status, 'The removed ?page=statuses route answers like an unknown page for a plain user too (#201).');
    }

    public function test_non_admin_users_get_every_page_but_not_the_administration_menu(): void
    {
        $admin = $this->adminSession();
        $nora = $this->createRegularUser($admin, 'nora');
        $page = $nora->get('/?page=tasks');
        $this->assertSame(200, $page->status);

        // #254: a regular user sees every page they can open - including the
        // create forms and the archive/activity pages the removed Old menu
        // never carried (#308)...
        foreach (['new' => 'New task', 'project_new' => 'New project', 'template_new' => 'New template', 'workflow_new' => 'New workflow', 'document_new' => 'New know-how', 'archive' => 'Archive', 'activity' => 'Activity', 'signout_status' => 'My status'] as $slug => $label) {
            $this->assertTrue(
                $page->contains('<a class="dropdown-item" href="?page=' . $slug . '">' . $label . '</a>'),
                'The flattened menus must list the ' . $label . ' page for a regular user.'
            );
        }
        // ...and the Administration menu is not rendered for them at all - no
        // toggle, no entries, no header.
        foreach (['admin' => 'Administration', 'users' => 'Users', 'statuses' => 'Task statuses', 'activity_settings' => 'Activity periods', 'updates' => 'Software updates'] as $slug => $label) {
            $this->assertFalse(
                $page->contains('<a class="dropdown-item" href="?page=' . $slug . '">' . $label . '</a>'),
                'Non-admins must not see the ' . $label . ' entry in the menus.'
            );
        }
        $this->assertFalse($page->contains('data-bs-toggle="dropdown" aria-expanded="false">Administration</a>'), 'The Administration main menu is admin-only too.');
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

    public function test_settings_is_a_top_level_item_and_communicate_holds_only_communication(): void
    {
        $admin = $this->adminSession();
        $nora = $this->createRegularUser($admin, 'nora30');

        foreach (['admin' => $admin, 'regular user' => $nora] as $who => $session) {
            $page = $session->get('/?page=tasks');
            $this->assertSame(200, $page->status);

            // (#30) Settings renders as its own plain top-level item on the
            // bar - a nav-link directly on it, NOT a dropdown entry anywhere.
            $this->assertTrue(
                $page->contains('<div class="nav-item"><a class="nav-link" href="?page=settings">Settings</a></div>'),
                'The ' . $who . ' sees the Settings top-level item.'
            );
            $this->assertFalse(
                $page->contains('<a class="dropdown-item" href="?page=settings">Settings</a>'),
                'The ' . $who . ' must not see Settings inside any dropdown.'
            );

            // The Communicate menu holds exactly Messages and Notifications.
            $communicate = substr($page->body, strpos($page->body, 'data-bs-toggle="dropdown" aria-expanded="false">Communicate</a>'));
            $communicate = substr($communicate, 0, (int)strpos($communicate, '</ul>'));
            $this->assertTrue($communicate !== '', 'The Communicate menu renders.');
            $this->assertTrue(str_contains($communicate, '<a class="dropdown-item" href="?page=messages">Messages</a>'), 'Communicate keeps Messages (#30).');
            $this->assertTrue(str_contains($communicate, '<a class="dropdown-item" href="?page=notifications">Notifications</a>'), 'Communicate keeps Notifications (#30).');
            $this->assertFalse(str_contains($communicate, 'page=settings'), 'Communicate must not carry Settings anymore (#30).');
        }

        // The route and the page keep working from the new entry point: the
        // link opens the Settings page, no dead link, no 404.
        $page = $nora->get('/?page=settings');
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('tb-settings') || $page->contains('Settings'), 'The Settings page still renders behind its own top-level item (#30).');
    }

    public function test_anonymous_pages_render_no_menu_items_at_all(): void
    {
        $page = $this->session->get('/?page=login');
        // #192/#308: the menus live inside the user() gate like every entry
        // before them - the flattened main menus included.
        $this->assertFalse($page->contains('Old menu'), 'Anonymous visitors get no menu items.');
        $this->assertFalse($page->contains('New menu'), 'Anonymous visitors get no menu items.');
        foreach (['Board', 'Create', 'Manage', 'Communicate', 'Administration'] as $menu) {
            $this->assertFalse(
                $page->contains('aria-expanded="false">' . $menu . '</a>'),
                'Anonymous visitors get no ' . $menu . ' main menu.'
            );
        }
    }
}
