<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #24: a deployment that lands without the documented upgrade SQL used
 * to fatal on every list page with "table projects doesn't exist" (42S02),
 * because the task pages query the projects schema unconditionally. The
 * idempotent self-heal in tb_migrate_schema() must recreate the missing
 * schema parts on the first request, exactly like the scheduler (#18) and
 * archive (#12) column upgrades already do.
 */
final class SchemaSelfHealTest extends E2eTestCase
{
    /** Removes the whole projects schema to simulate a pre-#9 database. */
    private function dropProjectsSchema(): void
    {
        $pdo = TestServer::pdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            // MySQL refuses to drop a table that another table's FK still
            // references, so the tasks-side FK/column must go first.
            $pdo->exec('ALTER TABLE tasks DROP FOREIGN KEY fk_task_project');
            $pdo->exec('ALTER TABLE tasks DROP COLUMN project_id');
            $pdo->exec('DROP TABLE IF EXISTS project_assignees');
            // #184 gave the documents table its own projects(id) FK; without
            // dropping it first MySQL 3730 refuses DROP TABLE projects and
            // the fixture dies before the heal ever runs (#248).
            $pdo->exec('ALTER TABLE documents DROP FOREIGN KEY fk_document_project');
            // Later tables (project_attachments, ...) also reference projects(id).
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            $pdo->exec('DROP TABLE IF EXISTS projects');
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
            return;
        }
        // SQLite cannot drop a column that its own table's FK definition
        // references, so rebuild the tasks table exactly like the pre-#9
        // schema.sql had it (same columns minus project_id / fk_task_project).
        $pdo->exec('PRAGMA foreign_keys=OFF');
        // A modern-SQLite RENAME rewrites REFERENCES clauses in the OTHER
        // tables (comments, task_history, ...) to point at tasks_pre9, which
        // this fixture drops at the end - later INSERTs would then die with
        // "no such table: main.tasks_pre9". Legacy rename semantics keep the
        // references pointing at "tasks", the table recreated right below.
        $pdo->exec('PRAGMA legacy_alter_table=ON');
        $pdo->exec('DROP TABLE IF EXISTS project_assignees');
        $pdo->exec('DROP TABLE IF EXISTS projects');
        $pdo->exec('ALTER TABLE tasks RENAME TO tasks_pre9');
        $pdo->exec('PRAGMA legacy_alter_table=OFF');
        $pdo->exec("CREATE TABLE tasks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title VARCHAR(200) NOT NULL,
            description TEXT NULL,
            status_id INTEGER NOT NULL,
            parent_id INTEGER NULL,
            schedule_period VARCHAR(20) NULL DEFAULT NULL,
            created_by INTEGER NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            archived_at TIMESTAMP NULL DEFAULT NULL,
            CONSTRAINT fk_task_status FOREIGN KEY (status_id) REFERENCES statuses(id),
            CONSTRAINT fk_task_parent FOREIGN KEY (parent_id) REFERENCES tasks(id) ON DELETE SET NULL,
            CONSTRAINT fk_task_creator FOREIGN KEY (created_by) REFERENCES users(id)
        )");
        $pdo->exec('INSERT INTO tasks(id,title,description,status_id,parent_id,schedule_period,created_by,created_at,updated_at,archived_at)
            SELECT id,title,description,status_id,parent_id,schedule_period,created_by,created_at,updated_at,archived_at FROM tasks_pre9');
        $pdo->exec('DROP TABLE tasks_pre9');
        $pdo->exec('PRAGMA foreign_keys=ON');
    }

    public function test_first_request_after_a_partial_deployment_recreates_the_projects_schema(): void
    {
        $this->dropProjectsSchema();
        $pdo = TestServer::pdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $this->assertFalse((bool)$pdo->query("SHOW TABLES LIKE 'projects'")->fetchColumn());
        } else {
            $this->assertFalse((bool)$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='projects'")->fetchColumn());
        }

        // The very next request (the installer page here) must self-heal the
        // schema instead of fataling, and the board must work normally after it.
        $admin = $this->adminSession();

        $page = $admin->get('/?page=tasks');
        $this->assertSame(200, $page->status);
        // #25 replaced the placeholder option with a labeled multi-select, so
        // the project filter is now rendered as id="filter-project".
        $this->assertTrue($page->contains('id="filter-project"'), 'The project filter must be back after the self-heal.');

        $response = $admin->post('/?page=project_new', [
            'action' => 'save_project',
            'id' => '0',
            'name' => 'Self healed project',
            'description' => 'Created right after the schema self-heal',
            'assignees' => [],
        ]);
        $this->assertSame(302, $response->status, 'Project creation must work on the recreated tables.');
        $this->assertTrue($admin->get('/?page=projects')->contains('Self healed project'));

        $row = TestServer::pdo()->query('SELECT COUNT(*) FROM project_assignees')->fetchColumn();
        $this->assertSame('0', (string)$row);
    }

    public function test_healthy_database_is_left_untouched_by_the_self_heal(): void
    {
        $admin = $this->adminSession();
        $page = $admin->get('/?page=tasks');
        $this->assertSame(200, $page->status);
        // #25 replaced the placeholder option with a labeled multi-select, so
        // the project filter is now rendered as id="filter-project".
        $this->assertTrue($page->contains('id="filter-project"'));

        $pdo = TestServer::pdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $columns = $pdo->query('SHOW COLUMNS FROM tasks')->fetchAll(PDO::FETCH_ASSOC);
            $names = array_column($columns, 'Field');
        } else {
            $columns = $pdo->query('PRAGMA table_info(tasks)')->fetchAll(PDO::FETCH_ASSOC);
            $names = array_column($columns, 'name');
        }
        $this->assertContains('schedule_period', $names);
        $this->assertContains('archived_at', $names);
        $this->assertContains('project_id', $names);
        $this->assertContains('schedule_status_id', $names, 'The #31 scheduler target columns must exist on a healthy database.');
        $this->assertContains('schedule_assignees', $names, 'The #31 scheduler target columns must exist on a healthy database.');
        // The seed data must not be disturbed.
        $this->assertSame('3', (string)$pdo->query('SELECT COUNT(*) FROM statuses')->fetchColumn());
    }

    public function test_the_scheduler_target_columns_are_self_healed(): void
    {
        // The pre-#9 tasks table this fixture rebuilds carries neither the
        // #31 target columns (SQLite mode strips the whole tasks table back to
        // its 2024 shape) nor the projects schema, so one heal must restore
        // everything and the scheduler targets must be usable immediately.
        $this->dropProjectsSchema();
        $admin = $this->adminSession();   // the first request runs the self-heal

        // #52 grammar: a task create needs a project to select, and the heal
        // restores the projects table but not the installer's bootstrap row -
        // seed one so the required pick has something to offer.
        TestServer::pdo()->exec("INSERT INTO projects(name,description,created_by) VALUES('Heal project','Seeded by the fixture',1)");

        $id = $admin->createTask('Post heal schedule');
        $response = $admin->post('/?page=edit&id=' . $id, [
            'action' => 'save_task',
            'id' => (string)$id,
            'title' => 'Post heal schedule',
            'description' => '',
            'status_id' => '1',
            'parent_id' => '',
            'schedule_period' => 'hourly',
            'schedule_status_id' => '2',
            'schedule_assignees' => ['1'],
            'assignees' => [],
        ]);
        $this->assertSame(302, $response->status, 'Storing scheduler targets must work right after the self-heal.');

        $row = TestServer::pdo()->query('SELECT schedule_status_id, schedule_assignees FROM tasks WHERE id=' . $id)->fetch();
        $this->assertSame(2, (int)$row['schedule_status_id']);
        $this->assertSame('1', (string)$row['schedule_assignees']);
    }

    /** Rebuilds the statuses table without its color column to simulate a
     * pre-#42 database (task #42's status colours). */
    private function dropColorColumn(): void
    {
        $pdo = TestServer::pdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $pdo->exec('ALTER TABLE statuses DROP COLUMN color');
            return;
        }
        // SQLite: rebuild the table in its pre-#42 shape. A modern-SQLite
        // RENAME rewrites the other tables' REFERENCES clauses to the temp
        // name, and since #52 the schema carries live children of statuses
        // (the Delivery workflow_statuses rows, the General project) - the
        // old rename-first trick left them dangling on a dropped table and
        // the DROP died on its implicit DELETE. Build the short-shaped table
        // under a new name and swap it in with FKs off: the children's
        // clauses keep pointing at "statuses" and resolve to the renamed
        // table again.
        $pdo->exec('PRAGMA foreign_keys=OFF');
        $pdo->exec("CREATE TABLE statuses_pre42 (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name VARCHAR(40) NOT NULL UNIQUE,
            sort_order INTEGER NOT NULL DEFAULT 0,
            is_done INTEGER NOT NULL DEFAULT 0
        )");
        $pdo->exec('INSERT INTO statuses_pre42(id,name,sort_order,is_done) SELECT id,name,sort_order,is_done FROM statuses');
        $pdo->exec('DROP TABLE statuses');
        $pdo->exec('ALTER TABLE statuses_pre42 RENAME TO statuses');
        $pdo->exec('PRAGMA foreign_keys=ON');
    }

    /** Rebuilds the projects table in its pre-#179 shape (status_id column
     * + fk_project_status) to simulate an older database. */
    private function restoreProjectStatusColumn(): void
    {
        $pdo = TestServer::pdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $pdo->exec('ALTER TABLE projects ADD COLUMN status_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER description');
            $pdo->exec('ALTER TABLE projects ADD CONSTRAINT fk_project_status FOREIGN KEY (status_id) REFERENCES statuses(id)');
            return;
        }
        // SQLite cannot re-add an FK column in place, so rebuild the table in
        // the pre-#179 shape the same way the fixtures above swap shapes:
        // legacy rename semantics keep the children's REFERENCES clauses
        // pointing at "projects", the copy fills the retired column with the
        // TODO seed id the old installer would have picked.
        $pdo->exec('PRAGMA foreign_keys=OFF');
        $pdo->exec('PRAGMA legacy_alter_table=ON');
        $pdo->exec('ALTER TABLE projects RENAME TO projects_post179');
        $pdo->exec('PRAGMA legacy_alter_table=OFF');
        $pdo->exec("CREATE TABLE projects (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            description TEXT NULL,
            status_id INTEGER NOT NULL,
            created_by INTEGER NOT NULL,
            created_at BIGINT NOT NULL DEFAULT 0,
            updated_at BIGINT NOT NULL DEFAULT 0,
            CONSTRAINT fk_project_status FOREIGN KEY (status_id) REFERENCES statuses(id),
            CONSTRAINT fk_project_creator FOREIGN KEY (created_by) REFERENCES users(id)
        )");
        $pdo->exec('INSERT INTO projects(id,name,description,status_id,created_by,created_at,updated_at) SELECT id,name,description,1,COALESCE(created_by,0),created_at,updated_at FROM projects_post179');
        $pdo->exec('DROP TABLE projects_post179');
        $pdo->exec('PRAGMA foreign_keys=ON');
    }

    public function test_the_project_status_column_is_self_healed_away(): void
    {
        // #179 retired the project status concept: a board still carrying the
        // pre-#179 projects.status_id (and its fk_project_status) heals on the
        // first request - the column and its FK go, every stored project keeps
        // its name, description, creator and stamps.
        $this->restoreProjectStatusColumn();
        $pdo = TestServer::pdo();

        $admin = $this->adminSession(); // the first request runs the self-heal
        $this->assertSame(200, $admin->get('/?page=tasks')->status);

        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $columns = array_column($pdo->query('SHOW COLUMNS FROM projects')->fetchAll(PDO::FETCH_ASSOC), 'Field');
        } else {
            $columns = array_column($pdo->query('PRAGMA table_info(projects)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        }
        $this->assertNotContains('status_id', $columns, 'The #179 heal must drop projects.status_id.');

        // The stored rows survive the swap with everything but the status.
        $general = $pdo->query("SELECT name, description, created_at, updated_at FROM projects WHERE name='General'")->fetch();
        $this->assertNotFalse($general);
        $this->assertSame('Bootstrap project created by the installer (#52).', (string)$general['description']);

        // The list renders no Status column/sort anymore and saving works
        // without any status input.
        $projectsList = $admin->get('/?page=projects');
        $this->assertFalse($projectsList->contains('Order by Status'), 'The projects list renders no Status column/sort anymore (#179).');
        $response = $admin->post('/?page=project_new', [
            'action' => 'save_project',
            'id' => '0',
            'name' => 'Post heal no status',
            'description' => '',
            'assignees' => [],
        ]);
        $this->assertSame(302, $response->status, 'Project creation works on the healed table without any status input.');
        $this->assertTrue($admin->get('/?page=projects')->contains('Post heal no status'));
    }

    public function test_the_status_colour_column_is_self_healed(): void
    {
        $this->dropColorColumn();
        $admin = $this->adminSession();   // the first request runs the self-heal

        $pdo = TestServer::pdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $names = array_column($pdo->query('SHOW COLUMNS FROM statuses')->fetchAll(PDO::FETCH_ASSOC), 'Field');
        } else {
            $names = array_column($pdo->query('PRAGMA table_info(statuses)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        }
        $this->assertContains('color', $names, 'The #42 colour column must be back after the self-heal.');
        // The heal keeps the seed rows, and the stored names/order are intact.
        $this->assertSame('3', (string)$pdo->query('SELECT COUNT(*) FROM statuses')->fetchColumn());

        // The healed column is immediately usable through the real form
        // (#51: the create form's parent workflow pick is required).
        $generalWfId = (int)TestServer::pdo()->query("SELECT id FROM workflows ORDER BY id LIMIT 1")->fetchColumn();
        $response = $admin->post('/?page=statuses', ['action' => 'add_status', 'name' => 'POSTHEAL', 'color' => '#112233', 'parent_workflow_id' => (string)$generalWfId]);
        $this->assertSame(302, $response->status, 'Storing a colour must work right after the self-heal. Body: ' . substr($response->body, 0, 600));
        $row = TestServer::pdo()->query("SELECT color FROM statuses WHERE name='POSTHEAL'")->fetch();
        $this->assertSame('#112233', (string)$row['color']);
    }

    /** Removes the whole know-hows schema to simulate a pre-#53 database. */
    private function dropDocumentsSchema(): void
    {
        $pdo = TestServer::pdo();
        // Children first, parents last (MySQL refuses to drop a referenced table).
        $pdo->exec('DROP TABLE IF EXISTS document_attachments');
        $pdo->exec('DROP TABLE IF EXISTS document_comments');
        $pdo->exec('DROP TABLE IF EXISTS documents');
    }

    /** Rebuilds the statuses table without its is_default_start column to
     * simulate a board between #218 and #309 (colour + instructions healed,
     * the Start default flag not shipped yet). */
    private function dropDefaultStartColumn(): void
    {
        $pdo = TestServer::pdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $pdo->exec('ALTER TABLE statuses DROP COLUMN is_default_start');
            return;
        }
        // SQLite: rebuild the table in its pre-#309 shape. Same swap-under-a-
        // new-name discipline as dropColorColumn() above: a modern-SQLite
        // RENAME would rewrite the live #52 children of statuses onto a
        // dropped table, so keep their "statuses" clauses untouched instead.
        $pdo->exec('PRAGMA foreign_keys=OFF');
        $pdo->exec("CREATE TABLE statuses_pre309 (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name VARCHAR(40) NOT NULL UNIQUE,
            sort_order INTEGER NOT NULL DEFAULT 0,
            is_done INTEGER NOT NULL DEFAULT 0,
            color TEXT NULL DEFAULT NULL,
            instructions TEXT NULL DEFAULT NULL
        )");
        $pdo->exec('INSERT INTO statuses_pre309(id,name,sort_order,is_done,color,instructions) SELECT id,name,sort_order,is_done,color,instructions FROM statuses');
        $pdo->exec('DROP TABLE statuses');
        $pdo->exec('ALTER TABLE statuses_pre309 RENAME TO statuses');
        $pdo->exec('PRAGMA foreign_keys=ON');
    }

    public function test_the_status_start_default_column_is_self_healed_with_its_one_time_backfill(): void
    {
        $this->dropDefaultStartColumn();
        $admin = $this->adminSession();   // the first request runs the self-heal

        $pdo = TestServer::pdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $names = array_column($pdo->query('SHOW COLUMNS FROM statuses')->fetchAll(PDO::FETCH_ASSOC), 'Field');
        } else {
            $names = array_column($pdo->query('PRAGMA table_info(statuses)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        }
        $this->assertContains('is_default_start', $names, 'The #309 Start default column must be back after the self-heal.');
        $this->assertSame('3', (string)$pdo->query('SELECT COUNT(*) FROM statuses')->fetchColumn(), 'The heal keeps the seed rows.');

        // The ONE-TIME backfill flags the same status the pre-flag create form
        // resolved - the named TODO - so an upgraded board changes nothing
        // visible; from this request on the default is a stored, editable fact.
        $flaggedId = (int)$pdo->query('SELECT id FROM statuses WHERE is_default_start=1 LIMIT 1')->fetchColumn();
        $this->assertSame((int)$pdo->query("SELECT id FROM statuses WHERE name='TODO'")->fetchColumn(), $flaggedId, 'The backfill flags the named TODO row.');
        $this->assertSame('1', (string)$pdo->query('SELECT COUNT(*) FROM statuses WHERE is_default_start=1')->fetchColumn(), 'Exactly one row carries the flag.');

        // The healed board's create form starts new work in TODO right away -
        // the explicit selection renders on the backfilled default's option.
        $page = $admin->get('/?page=new');
        $this->assertSame(200, $page->status);
        $this->assertMatchesRegularExpression('/<option[^>]*value="' . $flaggedId . '"[^>]*selected/s', $page->body, 'The create form renders the backfilled default as the explicit selection.');

        // The backfill is one-time by construction (it runs only when the
        // column itself is added): unflag everything, another request must
        // never re-flag behind the administrator's back.
        $pdo->exec('UPDATE statuses SET is_default_start=0');
        $admin->get('/?page=statuses');
        $this->assertSame('0', (string)$pdo->query('SELECT COUNT(*) FROM statuses WHERE is_default_start=1')->fetchColumn(), 'A configured no-default state survives later requests.');
    }

    public function test_first_request_after_a_partial_deployment_recreates_the_know_hows_schema(): void
    {
        // #53 v2: the know-hows pages read the three knowledge-base tables
        // unconditionally and the v1 delivery shipped without the self-heal
        // section, so every board installed before #53 fataled with
        // "table documents doesn't exist" (42S02) on ?page=documents - the
        // exact PDOException admin reported from the deployed board.
        $this->dropDocumentsSchema();
        $pdo = TestServer::pdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $this->assertFalse((bool)$pdo->query("SHOW TABLES LIKE 'documents'")->fetchColumn());
        } else {
            $this->assertFalse((bool)$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='documents'")->fetchColumn());
        }

        // The very next request (the installer page here) must self-heal the
        // schema instead of fataling, and the knowledge base must work.
        $admin = $this->adminSession();
        $list = $admin->get('/?page=documents');
        $this->assertSame(200, $list->status);
        $this->assertTrue($list->contains('No know-hows yet. Write the first one.'));

        $response = $admin->post('/?page=document_new', [
            'action' => 'doc_save',
            'id' => '0',
            'title' => 'Self healed know-how',
            'content' => 'Written right after the schema self-heal.',
        ]);
        $this->assertSame(302, $response->status, 'Know-how creation must work on the recreated tables.');
        $this->assertTrue($admin->get('/?page=documents')->contains('Self healed know-how'));

        // The child tables are back too and their cascades are live: deleting
        // the document removes its rows (the task delete flow relies on this).
        $docId = (int)TestServer::pdo()->query("SELECT id FROM documents WHERE title='Self healed know-how'")->fetchColumn();
        $admin->post('/?page=document&id=' . $docId, ['action' => 'doc_delete', 'id' => (string)$docId]);
        $this->assertSame('0', (string)$pdo->query('SELECT COUNT(*) FROM document_comments')->fetchColumn());
    }

    public function test_first_request_after_a_partial_deployment_recreates_the_messages_schema(): void
    {
        // #56: the messages table follows the same self-heal discipline as
        // projects, saved_searches and documents - the navbar badge queries it
        // on every page, so a missing table would take the whole board down.
        $pdo = TestServer::pdo();
        // #172 fix (MySQL): message_attachments references messages(id), so
        // dropping only the parent dies with FK error 1451 before the fixture
        // ever gets to the heal. Drop the child first - the self-heal
        // recreates both tables, which is exactly what this test then pins.
        $pdo->exec('DROP TABLE IF EXISTS message_attachments');
        $pdo->exec('DROP TABLE IF EXISTS messages');
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $this->assertFalse((bool)$pdo->query("SHOW TABLES LIKE 'messages'")->fetchColumn());
        } else {
            $this->assertFalse((bool)$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='messages'")->fetchColumn());
        }

        // The very next request (the installer page here) must self-heal the
        // schema instead of fataling, and the message board must work.
        $admin = $this->adminSession();
        $this->assertSame(200, $admin->get('/?page=messages')->status);

        $admin->post('/?page=users', ['action' => 'add_user', 'username' => 'healed', 'display_name' => 'Healed', 'password' => 'HealedPass12345', 'role' => 'user']);
        $recipientId = (int)$pdo->query("SELECT id FROM users WHERE username='healed'")->fetchColumn();
        // The composer way (#87): render the thread form first, then post with
        // its one-time send token.
        $composer = $admin->get('/?page=messages&u=' . $recipientId);
        $this->assertSame(1, preg_match('/name="send_token" value="([^"]+)"/', $composer->body, $m), 'The composer renders the one-time send token on the self-healed schema.');
        $this->assertSame(302, $admin->post('/?page=messages&u=' . $recipientId, ['action' => 'send_message', 'recipient_id' => (string)$recipientId, 'body' => 'Sent right after the schema self-heal.', 'send_token' => $m[1]])->status, 'Message sending must work on the recreated table.');
        $this->assertSame('1', (string)$pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn());
    }

    /** Rebuilds the documents table without its project_id column to simulate
     * a pre-#184 database (the know-how → project link). */
    private function dropDocumentProjectColumn(): void
    {
        $pdo = TestServer::pdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            // MySQL refuses to drop a column its own FK references; the
            // constraint goes first, exactly like the tasks fixture above.
            $pdo->exec('ALTER TABLE documents DROP FOREIGN KEY fk_document_project');
            $pdo->exec('ALTER TABLE documents DROP COLUMN project_id');
            return;
        }
        // SQLite cannot drop a column at all: rebuild the table in its
        // pre-#184 shape. Legacy rename semantics keep the child tables'
        // REFERENCES clauses pointing at "documents", the dropProjectsSchema()
        // trick - document_comments/document_attachments are untouched. The
        // trick only holds with foreign_keys OFF during the rename (see
        // dropColorColumn): with FK enforcement on, SQLite rewrites every
        // REFERENCES clause to the new name even in legacy mode.
        $pdo->exec('PRAGMA foreign_keys=OFF');
        $pdo->exec('PRAGMA legacy_alter_table=ON');
        $pdo->exec('ALTER TABLE documents RENAME TO documents_pre184');
        $pdo->exec('PRAGMA legacy_alter_table=OFF');
        $pdo->exec("CREATE TABLE documents (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title VARCHAR(200) NOT NULL,
            content TEXT NULL,
            created_by INTEGER NULL,
            created_at BIGINT NOT NULL DEFAULT 0,
            updated_at BIGINT NOT NULL DEFAULT 0,
            CONSTRAINT fk_document_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        )");
        $pdo->exec('INSERT INTO documents(id,title,content,created_by,created_at,updated_at)
            SELECT id,title,content,created_by,created_at,updated_at FROM documents_pre184');
        $pdo->exec('DROP TABLE documents_pre184');
        $pdo->exec('PRAGMA foreign_keys=ON');
    }

    public function test_the_know_how_project_link_column_is_self_healed(): void
    {
        $this->dropDocumentProjectColumn();
        $admin = $this->adminSession();   // the first request runs the self-heal

        $pdo = TestServer::pdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $names = array_column($pdo->query('SHOW COLUMNS FROM documents')->fetchAll(PDO::FETCH_ASSOC), 'Field');
        } else {
            $names = array_column($pdo->query('PRAGMA table_info(documents)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        }
        $this->assertContains('project_id', $names, 'The #184 project link column must be back after the self-heal.');
        // The heal keeps the rows: no seed know-hows existed and none are lost.
        $this->assertSame('0', (string)$pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn());

        // The healed column is immediately usable through the real form.
        $response = $admin->post('/?page=project_new', [
            'action' => 'save_project',
            'id' => '0',
            'name' => 'Post heal project',
            'description' => 'Created right after the self-heal',
            'status_id' => '1',
            'assignees' => [],
        ]);
        $this->assertSame(302, $response->status);
        $projectId = (int)$pdo->query("SELECT id FROM projects WHERE name='Post heal project'")->fetchColumn();
        // A know-how created on the healed column, assigned right after.
        $response = $admin->post('/?page=document_new', [
            'action' => 'doc_save',
            'id' => '0',
            'title' => 'Post heal know-how',
            'content' => 'Written on the healed column.',
        ]);
        $this->assertSame(302, $response->status);
        $docId = (int)$pdo->query("SELECT id FROM documents WHERE title='Post heal know-how'")->fetchColumn();
        $response = $admin->post('/?page=document_edit&id=' . $docId, [
            'action' => 'doc_save',
            'id' => (string)$docId,
            'title' => 'Post heal know-how',
            'content' => 'Assigned right after the self-heal.',
            'project_id' => (string)$projectId,
        ]);
        $this->assertSame(302, $response->status, 'Storing a project assignment must work right after the self-heal.');
        $this->assertSame((string)$projectId, (string)$pdo->query('SELECT project_id FROM documents WHERE id=' . $docId)->fetchColumn());
        $this->assertTrue($admin->get('/?page=project&id=' . $projectId)->contains('Post heal know-how'), 'The project page must list the know-how assigned on the healed column.');
    }
}
