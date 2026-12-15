<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use PDO;
use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\Schema;
use TaskBoard\Tests\Support\TestServer;

/**
 * Task #175 - a fresh install seeds NOTHING: zero departments, zero
 * workflows, zero statuses, zero workflow_statuses, zero projects; only the
 * first administrator account exists. The pinned behavior:
 *
 *  - schema.sql itself carries no INSERT statements (the SQLite-mode import
 *    of the file on a throwaway database answers zero rows in all five
 *    workspace tables - the same import the installer runs);
 *  - the board and the create composer render their create-first empty
 *    states on the empty shape (the composer names exactly what is missing,
 *    each with its own Administration link, and never renders the form);
 *  - the first task is born end to end after the admin manually creates
 *    department -> workflow (+ its statuses through the workflow edit form)
 *    -> project through the real admin forms: the composer opens, the save
 *    lands, the task page renders the created row.
 *
 * The harness workspace fixture (Schema::seedClassicWorkspace, wired in
 * TestServer::resetDatabase) provides the classic set for every OTHER test;
 * this class wipes it to reproduce the pristine empty shape the installer
 * now leaves behind.
 */
final class FreshInstallEmptyTest extends E2eTestCase
{
    /** Drops the harness workspace: the pristine empty-install shape. */
    private function wipeWorkspace(): void
    {
        $pdo = TestServer::pdo();
        foreach ([
            // the pre-#179 boards carry fk_project_status (no cascade): the
            // project rows must leave before the statuses they reference
            'DELETE FROM workflow_statuses',
            'DELETE FROM workflows',
            'DELETE FROM projects',
            'DELETE FROM statuses',
            'DELETE FROM departments',
        ] as $sql) {
            $pdo->exec($sql);
        }
    }

    public function test_schema_sql_imports_zero_workspace_rows(): void
    {
        // The importer's own view of the file: a throwaway SQLite database
        // built from the RAW translated schema.sql answers empty workspace
        // tables (the MySQL CI job imports the same file verbatim, statement
        // by statement). The import bypasses Schema::createSqlite on purpose:
        // since #175 that Support wrapper seeds the classic workspace fixture,
        // while the schema.sql file itself - what the installer imports - must
        // stay seed-free.
        $dbFile = sys_get_temp_dir() . '/task-board-175-schema-' . getmypid() . '.sqlite';
        if (is_file($dbFile)) {
            unlink($dbFile);
        }
        try {
            $pdo = new PDO('sqlite:' . $dbFile);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->exec('PRAGMA foreign_keys=ON');
            $pdo->exec(Schema::toSqlite((string)file_get_contents(dirname(__DIR__, 2) . '/schema.sql')));
            foreach (['departments', 'workflows', 'statuses', 'workflow_statuses', 'projects'] as $table) {
                $this->assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn(), "schema.sql seeds no rows into $table");
            }
        } finally {
            @unlink($dbFile);
        }
    }

    public function test_empty_board_and_composer_render_the_create_first_states(): void
    {
        $s = $this->adminSession();
        $this->wipeWorkspace();

        // the board says so instead of rendering a fallback
        $board = $s->get('/?page=kanban')->body;
        $this->assertStringContainsString('No workflows exist yet', $board, 'the kanban board speaks the empty state');
        $this->assertStringNotContainsString('data-tb-kanban-column>', $board, 'no rendered column bodies on the empty shape (the JS selector strings stay)');

        // the composer names what to create first, with the links, and the
        // form itself never renders
        $composer = $s->get('/?page=new')->body;
        $this->assertStringContainsString('Fresh boards start empty', $composer, 'the composer greets with the create-first checklist');
        foreach (['?page=department_new', '?page=workflow_new', '?page=workflows', '?page=project_new'] as $link) {
            $this->assertStringContainsString(htmlspecialchars($link), $composer, "the checklist links $link");
        }
        $this->assertStringContainsString('create the first department', $composer);
        $this->assertStringContainsString('create the first workflow', $composer);
        $this->assertStringContainsString('add statuses to the workflow', $composer);
        $this->assertStringContainsString('create the first project', $composer);
        $this->assertStringNotContainsString('Department scope', $composer, 'the form never renders on the empty shape');
    }

    public function test_first_task_is_born_after_the_manual_workspace(): void
    {
        $s = $this->adminSession();
        $this->wipeWorkspace();
        $this->assertEmptyInstallShape();

        // department -> workflow -> statuses (the workflow edit form's own
        // create action binds each status to the workflow) -> project
        $s->get('/?page=department_new');
        $s->post('/?page=department_new', ['action' => 'save_department', 'id' => '0', 'name' => 'Manual dept', 'description' => 'Workspace built by hand.']);
        $dept = (int)TestServer::pdo()->query("SELECT id FROM departments WHERE name='Manual dept'")->fetchColumn();
        $this->assertNotSame(0, $dept, 'the department row exists');

        $s->get('/?page=workflow_new');
        $s->post('/?page=workflow_new', ['action' => 'save_workflow', 'id' => '0', 'name' => 'Manual flow', 'description' => 'Workspace built by hand.', 'department_id' => (string)$dept]);
        $wf = (int)TestServer::pdo()->query("SELECT id FROM workflows WHERE name='Manual flow'")->fetchColumn();
        $this->assertNotSame(0, $wf, 'the workflow row exists');

        foreach (['MANUAL TODO' => '1', 'MANUAL WIP' => '2', 'MANUAL DONE' => '3'] as $name => $sort) {
            $s->post('/?page=workflow_edit&id=' . $wf, ['action' => 'create_workflow_status', 'id' => (string)$wf, 'name' => $name]);
        }
        $bound = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM workflow_statuses ws JOIN workflows w ON w.id=ws.workflow_id WHERE w.id=$wf")->fetchColumn();
        $this->assertSame(3, $bound, 'the three statuses are bound to the workflow');
        TestServer::pdo()->exec("UPDATE statuses SET is_done=1 WHERE name='MANUAL DONE'");
        TestServer::pdo()->exec("UPDATE statuses SET is_default_start=1 WHERE name='MANUAL TODO'");

        $s->get('/?page=project_new');
        // status_id rides the pre-#179 shape (a valid pick from the statuses
        // the manual workspace just created; post-#179 boards ignore the
        // field - SQLite AUTOINCREMENT never reuses the wiped rows' ids, so
        // the id is read, never guessed).
        $tbFirstStatus = (string)(int)TestServer::pdo()->query('SELECT id FROM statuses ORDER BY id LIMIT 1')->fetchColumn();
        $s->post('/?page=project_new', ['action' => 'save_project', 'id' => '0', 'name' => 'Manual project', 'description' => 'Workspace built by hand.', 'status_id' => $tbFirstStatus, 'assignees' => []]);
        $project = (int)TestServer::pdo()->query("SELECT id FROM projects WHERE name='Manual project'")->fetchColumn();
        $this->assertNotSame(0, $project, 'the project row exists');

        // the composer opens as the full form and the first task saves
        $composer = $s->get('/?page=new')->body;
        $this->assertStringContainsString('Department scope', $composer, 'the full form renders once the workspace exists');
        $this->assertStringNotContainsString('Fresh boards start empty', $composer, 'the checklist is gone');
        $tid = $s->createTask('First task on the hand-built board');
        $this->assertNotSame(0, $tid, 'the first task saves end to end');
        $row = TestServer::pdo()->query("SELECT workflow_id, status_id, project_id, title FROM tasks WHERE id=$tid")->fetch();
        $this->assertNotFalse($row, 'the task row exists');
        $this->assertSame($wf, (int)$row['workflow_id'], 'the task carries the manual workflow');
        $this->assertSame($project, (int)$row['project_id'], 'the task carries the manual project');
        $this->assertStringContainsString('First task on the hand-built board', $s->get('/?page=task&id=' . $tid)->body, 'the task page renders the created task');
    }

    private function assertEmptyInstallShape(): void
    {
        $pdo = TestServer::pdo();
        foreach (['departments', 'workflows', 'statuses', 'workflow_statuses', 'projects'] as $table) {
            $this->assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn(), "the wiped board holds zero rows in $table");
        }
    }
}
