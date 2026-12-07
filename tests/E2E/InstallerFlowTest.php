<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use RuntimeException;
use TaskBoard\Tests\Support\Schema;
use TaskBoard\Tests\Support\TestServer;
use ZipArchive;

/**
 * Task #245 - the first-run installer end to end, over HTTP against the real
 * script.
 *
 * Two flows are pinned:
 *
 *  - The full first run on a web root that holds no config.php (the shared
 *    test deployment's config.php is moved away for the test and restored in
 *    a finally block): the source step renders, an uploaded ZIP is validated
 *    and installed through the updater's engine (the application files land
 *    in the document root), the setup step imports schema.sql, writes
 *    config.php and creates the administrator, and the next request is 404.
 *  - The resume flow the manual route leaves behind: config.php exists but
 *    the database holds no account - the installer offers the setup step
 *    directly, rejects a short password without touching config.php, and the
 *    finished installation boots the real board on the written config.
 *
 * The ZIP carries the real application files (byte-identical copies from the
 * project root) plus a schema.sql in the dialect the deployed install.php
 * speaks: the SQLite translation for the DSN-patched SQLite deployment, the
 * original schema for a real MySQL deployment (#248). In both cases the
 * install only rewrites files with their own content, so the web root -
 * disposable deployment in SQLite mode, the real checkout on the MySQL job -
 * is never left holding a schema in the wrong dialect.
 */
final class InstallerFlowTest extends E2eTestCase
{
    /** True when the suite runs against MySQL/MariaDB (the deployed install.php keeps its real DSN). */
    private function isMysql(): bool
    {
        return TestServer::dbMode() === 'mysql';
    }

    /** The TEST_DB_* credentials the harness (and the MySQL CI job) runs on. */
    private function testDb(): array
    {
        return [
            'host' => getenv('TEST_DB_HOST') ?: '127.0.0.1',
            'name' => getenv('TEST_DB_NAME') ?: 'task_board_test',
            'user' => getenv('TEST_DB_USER') ?: 'root',
            'pass' => getenv('TEST_DB_PASS') ?: '',
        ];
    }
    /** Builds the installation ZIP the source step consumes: every file the archive's own updater allowlist names, so the fail-fast check passes. $withVersionJson=false produces a repository-shaped tree (#11): no version.json, exactly what a git branch/tag/commit archive, a release zip or a plain source zip carries. */
    private function buildSourceZip(string $path, bool $withVersionJson = true): string {
        $root = TestServer::projectRoot();
        $docRoot = TestServer::docRoot();
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not build the installation ZIP.');
        }
        $top = 'task-board-develop/';
        // The boot files come from the DEPLOYED tree, not from the project
        // root: the test deployment's index.php carries the SQLite
        // compatibility patch, and the install must rewrite it byte-identical
        // (a plain project-root copy would de-patch the running deployment).
        // install.php is deliberately NOT in the ZIP: the allowlist permits
        // an entry that only exists on the instance, and the deployed
        // install.php is the DSN-patched copy that must survive the install.
        // version.json is instance-local state that the repository does not
        // track; the ZIP carries a fresh one for the same fail-fast rule.
        $files = [
            'index.php', 'updater.php', 'README.md',
            'config.example.php', '.gitignore', 'uploads/.htaccess', 'migrations/README.md',
        ];
        foreach ($files as $file) {
            $source = is_file($docRoot . '/' . $file) ? $docRoot . '/' . $file : $root . '/' . $file;
            if (!is_file($source)) {
                throw new RuntimeException('Neither the deployment nor the repository has the allowlisted file: ' . $file);
            }
            $zip->addFile($source, $top . $file);
        }
        if (is_file($root . '/favicon.ico')) $zip->addFile($root . '/favicon.ico', $top . 'favicon.ico');
        if (is_file($root . '/favicon.svg')) $zip->addFile($root . '/favicon.svg', $top . 'favicon.svg');
        $zip->addFromString($top . 'src/helpers.php', (string)file_get_contents($root . '/src/helpers.php'));
        $zip->addFromString($top . 'src/crud.php', (string)file_get_contents($root . '/src/crud.php'));
        // The vendored markdown pair (#291) is allowlisted since the
        // 2026-12-02 outage fix, so the fail-fast rule demands it in every
        // installation ZIP - a real repository archive always carries it.
        $zip->addFromString($top . 'src/Parsedown.php', (string)file_get_contents($root . '/src/Parsedown.php'));
        $zip->addFromString($top . 'src/Parsedown-LICENSE.md', (string)file_get_contents($root . '/src/Parsedown-LICENSE.md'));
        // Schema dialect (#248): the SQLite-patched deployment imports the
        // translated schema; a real MySQL install.php imports the original.
        // The ZIP must never carry the wrong dialect - a translated schema
        // extracted over the MySQL checkout's real schema.sql corrupts the
        // web root and cascades 1064s through every later per-test import.
        $schema = (string)file_get_contents($root . '/schema.sql');
        $zip->addFromString($top . 'schema.sql', $this->isMysql() ? $schema : Schema::toSqlite($schema));
        if ($withVersionJson) $zip->addFromString($top . 'version.json', (string)json_encode(['source' => 'test', 'ref' => 'zip-upload', 'installed_at' => '2026-01-01T00:00:00Z']));
        $zip->close();
        return $path;
    }

    /** Fetches the installer page and returns [response, csrf token]. */
    private function installerPage(): array {
        $response = $this->session->http->get('/install.php');
        if (!preg_match('/name="csrf" value="([0-9a-f]{64})"/', $response->body, $m)) {
            throw new RuntimeException('The installer page carried no CSRF token. Status: ' . $response->status . ' Body: ' . substr($response->body, 0, 400));
        }
        return [$response, $m[1]];
    }

    public function test_full_first_run_from_a_zip_upload_installs_and_disables(): void
    {
        $docRoot = TestServer::docRoot();
        $configBackup = (string)file_get_contents($docRoot . '/config.php');
        $mysql = $this->isMysql();
        try {
            unlink($docRoot . '/config.php'); // a web root before the setup step: only install.php (+ updater.php) is there
            if (!$mysql) @unlink($docRoot . '/board.sqlite'); // an empty database: the setup step imports schema.sql for real

            [$page, $csrf] = $this->installerPage();
            $this->assertSame(200, $page->status);
            $this->assertTrue($page->contains('Step 1 of 2 - install the application files'));
            $this->assertTrue($page->contains('name="source_ref"'));

            $zipPath = sys_get_temp_dir() . '/tb-install-source-' . getmypid() . '.zip';
            $this->uploadSourceZip($csrf, $zipPath);

            // Post/redirect/get: the redirect lands on the setup step with the flash.
            $page = $this->session->http->get('/install.php');
            $this->assertSame(200, $page->status);
            $this->assertTrue($page->contains('Step 2 of 2 - database and administrator'));
            $this->assertTrue($page->contains('Installed Uploaded ZIP'));
            // The application files are really in the web root now.
            $this->assertFileExists($docRoot . '/schema.sql');
            $this->assertStringContainsString('CREATE TABLE', (string)file_get_contents($docRoot . '/schema.sql'));

            // #248 (MySQL mode): the setup step must import the ZIP's schema
            // for real, so the test database is dropped and recreated EMPTY
            // here - the setUp import left the schema in place, and an
            // existing users table would skip the import. The drop/recreate
            // mirrors Schema::importMysql's own preamble.
            if ($mysql) {
                $db = $this->testDb();
                $server = new \PDO("mysql:host={$db['host']};charset=utf8mb4", $db['user'], $db['pass'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
                $server->exec("DROP DATABASE IF EXISTS `{$db['name']}`");
                $server->exec("CREATE DATABASE `{$db['name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            }

            [$page, $csrf] = $this->installerPage();
            $this->assertTrue($page->contains('name="db_host"'));
            // MySQL mode installs onto the REAL test database with the
            // TEST_DB_* credentials (the web-root rewrite stays byte-identical:
            // the written config.php carries the very values prepare-mysql.php
            // wrote); SQLite mode keeps the DSN-patched board.sqlite flow.
            $db = $this->testDb();
            $done = $this->session->postWithCsrf('/install.php', [
                'action' => 'install_finish',
                'db_host' => $mysql ? $db['host'] : 'sqlhost',
                'db_name' => $mysql ? $db['name'] : 'board',
                'db_user' => $mysql ? $db['user'] : 'boarduser',
                'db_pass' => $mysql ? $db['pass'] : 'secret',
                'admin_username' => 'admin',
                'admin_display_name' => 'Administrator',
                'admin_password' => 'AdminPass1234',
            ], $csrf);
            $this->assertSame(200, $done->status);
            $this->assertTrue($done->contains('Installation complete'));
            $this->assertTrue($done->contains('This installer is now disabled'));

            // config.php written from the submitted credentials; the schema is
            // imported on the empty database (verified on a fresh handle - the
            // board.sqlite file was deleted before the setup step ran).
            $written = require $docRoot . '/config.php';
            $this->assertSame($mysql ? $db['host'] : 'sqlhost', $written['db_host']);
            $this->assertSame('Task Board', $written['app_name']);
            if ($mysql) {
                $freshPdo = new \PDO("mysql:host={$db['host']};dbname={$db['name']}", $db['user'], $db['pass'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
                $this->assertSame(1, (int)$freshPdo->query("SELECT COUNT(*) FROM users WHERE username='admin' AND role='admin'")->fetchColumn());
                $this->assertGreaterThan(5, (int)$freshPdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='{$db['name']}'")->fetchColumn());
            } else {
                $freshPdo = new \PDO('sqlite:' . $docRoot . '/board.sqlite');
                $freshPdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
                $this->assertSame(1, (int)$freshPdo->query("SELECT COUNT(*) FROM users WHERE username='admin' AND role='admin'")->fetchColumn());
                $this->assertGreaterThan(5, (int)$freshPdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table'")->fetchColumn());
            }

            // The installer disables itself from here on - GET and POST alike.
            $gone = $this->session->http->get('/install.php');
            $this->assertSame(404, $gone->status);
            $this->assertTrue($gone->contains('Not found.'));
        } finally {
            file_put_contents($docRoot . '/config.php', $configBackup);
            if ($mysql) @unlink($docRoot . '/version.json'); // instance-local state the repository does not track
        }
    }

    public function test_fresh_install_from_a_repository_tree_zip_completes_and_records_version(): void
    {
        // Task #11 - the fresh-install smoke test. The ZIP is repository-
        // shaped (no version.json inside), exactly what the git step, the
        // release zip and a plain source zip export. Before the version.json
        // injection this install refused with "The update does not contain
        // version.json and this installation does not have it either. Refusing
        // to install: the result could not boot (nothing was written)."; now
        // the full first run completes over HTTP and the installation records
        // what it installed.
        $docRoot = TestServer::docRoot();
        $configBackup = (string)file_get_contents($docRoot . '/config.php');
        $mysql = $this->isMysql();
        try {
            unlink($docRoot . '/config.php');
            if (!$mysql) @unlink($docRoot . '/board.sqlite');
            @unlink($docRoot . '/version.json'); // the fresh install must produce its own

            [$page, $csrf] = $this->installerPage();
            $this->assertSame(200, $page->status);

            $zipPath = sys_get_temp_dir() . '/tb-install-repo-' . getmypid() . '.zip';
            $this->uploadSourceZip($csrf, $zipPath, false); // no version.json in the archive

            // The source step succeeded: the setup step renders with the flash.
            $page = $this->session->http->get('/install.php');
            $this->assertSame(200, $page->status);
            $this->assertTrue($page->contains('Step 2 of 2 - database and administrator'));
            $this->assertTrue($page->contains('Installed Uploaded ZIP'));

            // The installation recorded what it installed (#11).
            $this->assertFileExists($docRoot . '/version.json');
            $record = json_decode((string)file_get_contents($docRoot . '/version.json'), true);
            $this->assertSame('zip', $record['source']);
            $this->assertSame('', $record['ref']);
            $this->assertSame('', $record['sha']);
            $this->assertNotSame('', $record['installed_at']);

            // #248 (MySQL mode): the setup step imports the ZIP's schema for real.
            if ($mysql) {
                $db = $this->testDb();
                $server = new \PDO("mysql:host={$db['host']};charset=utf8mb4", $db['user'], $db['pass'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
                $server->exec("DROP DATABASE IF EXISTS `{$db['name']}`");
                $server->exec("CREATE DATABASE `{$db['name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            }

            [$page, $csrf] = $this->installerPage();
            $db = $this->testDb();
            $done = $this->session->postWithCsrf('/install.php', [
                'action' => 'install_finish',
                'db_host' => $mysql ? $db['host'] : 'sqlhost',
                'db_name' => $mysql ? $db['name'] : 'board',
                'db_user' => $mysql ? $db['user'] : 'boarduser',
                'db_pass' => $mysql ? $db['pass'] : 'secret',
                'admin_username' => 'admin',
                'admin_display_name' => 'Administrator',
                'admin_password' => 'AdminPass1234',
            ], $csrf);
            $this->assertSame(200, $done->status);
            $this->assertTrue($done->contains('Installation complete'));
            $this->assertTrue($done->contains('This installer is now disabled'));

            // The written config boots the board and the record survives the setup step.
            $this->assertFileExists($docRoot . '/version.json');
            $login = $this->session->post('/?page=login&i=1', ['username' => 'admin', 'password' => 'AdminPass1234']);
            $this->assertSame(302, $login->status);
            $board = $this->session->get('/?');
            $this->assertSame(200, $board->status);
            $this->assertTrue($board->contains('Administrator'));

            // The installer disables itself from here on - GET and POST alike.
            $gone = $this->session->http->get('/install.php');
            $this->assertSame(404, $gone->status);
        } finally {
            file_put_contents($docRoot . '/config.php', $configBackup);
            if ($mysql) @unlink($docRoot . '/version.json');
        }
    }

    public function test_setup_step_rejects_a_short_password_and_writes_nothing(): void
    {
        $docRoot = TestServer::docRoot();
        $configBefore = md5_file($docRoot . '/config.php');

        [$page, $csrf] = $this->installerPage();
        $this->assertSame(200, $page->status);
        // config.php exists and the database holds no account: the setup step comes first.
        $this->assertTrue($page->contains('Step 2 of 2 - database and administrator'));

        $response = $this->session->postWithCsrf('/install.php', [
            'action' => 'install_finish',
            'db_host' => 'localhost',
            'db_name' => 'board',
            'db_user' => 'boarduser',
            'db_pass' => '',
            'admin_username' => 'admin',
            'admin_display_name' => 'Administrator',
            'admin_password' => 'short',
        ], $csrf);
        $this->assertSame(200, $response->status);
        $this->assertTrue($response->contains('Use a password with at least 10 characters.'));
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM users')->fetchColumn());
        $this->assertSame($configBefore, md5_file($docRoot . '/config.php'), 'A failed setup step must not touch config.php.');
    }

    public function test_finished_installation_boots_the_board_and_installer_returns_404(): void
    {
        // #79: this test drives the setup step to completion, and the setup
        // step REWRITES config.php from the submitted credentials - a fresh
        // installer config that does not carry the harness keys the shared
        // test deployment runs on (schema_check_every_request among them).
        // Without the backup/restore discipline the zip-install tests already
        // follow, the installer config outlives the test and every later
        // request runs with the self-heal stamp gate switched on: the first
        // request of each following test stores the stamp and every later one
        // skips the heal, so the self-heal family 500s in full-suite order
        // (green isolated). The deployment config is therefore restored here
        // and the restoration itself is pinned.
        $docRoot = TestServer::docRoot();
        $configBackup = (string)file_get_contents($docRoot . '/config.php');
        try {
            $this->runSetupStepToAFinishedInstallation();
        } finally {
            file_put_contents($docRoot . '/config.php', $configBackup);
        }
        $this->assertSame($configBackup, (string)file_get_contents($docRoot . '/config.php'),
            'The deployment config must survive the setup-step rewrite: a leaked installer config disables schema_check_every_request, the heal stamp gate skips every post-first-request heal and the self-heal family fails in full-suite order (#79).');
    }

    /** Drives the installer's setup step to a finished installation and pins the boot + disable behavior (the #79 test body, moved verbatim). */
    private function runSetupStepToAFinishedInstallation(): void
    {
        [$page, $csrf] = $this->installerPage();
        // #248 (MySQL mode): the installer really connects with the submitted
        // credentials, so they must be the TEST_DB_* ones - on the SQLite
        // deployment the DSN-patched install.php ignores them and installs
        // onto board.sqlite, exactly as before.
        $db = $this->testDb();
        $mysql = $this->isMysql();
        $done = $this->session->postWithCsrf('/install.php', [
            'action' => 'install_finish',
            'db_host' => $mysql ? $db['host'] : 'localhost',
            'db_name' => $mysql ? $db['name'] : 'board',
            'db_user' => $mysql ? $db['user'] : 'boarduser',
            'db_pass' => $mysql ? $db['pass'] : '',
            'admin_username' => 'rootadmin',
            'admin_display_name' => 'Root Admin',
            'admin_password' => 'RootAdminPass1',
        ], $csrf);
        $this->assertSame(200, $done->status);
        $this->assertTrue($done->contains('Installation complete'));

        // The written config boots the real board and the account signs in.
        $login = $this->session->post('/?page=login&i=1', ['username' => 'rootadmin', 'password' => 'RootAdminPass1']);
        $this->assertSame(302, $login->status);
        $board = $this->session->get('/?');
        $this->assertSame(200, $board->status);
        $this->assertTrue($board->contains('Root Admin'));

        // GET and POST are both gone after the first account exists.
        $get = $this->session->http->get('/install.php');
        $this->assertSame(404, $get->status);
        $post = $this->session->postWithCsrf('/install.php', ['action' => 'install_finish'], 'x');
        $this->assertSame(404, $post->status);
    }

    public function test_installer_rejects_a_post_without_its_csrf_token(): void
    {
        [$page, $csrf] = $this->installerPage();
        $response = $this->session->postWithoutCsrf('/install.php', [
            'action' => 'install_finish',
            'db_host' => 'localhost',
            'db_name' => 'board',
            'db_user' => 'boarduser',
            'admin_username' => 'admin',
            'admin_display_name' => 'Administrator',
            'admin_password' => 'AdminPass1234',
        ]);
        $this->assertSame(403, $response->status);
        $this->assertTrue($response->contains('Invalid CSRF token.'));
        $this->assertSame(0, (int)TestServer::pdo()->query('SELECT COUNT(*) FROM users')->fetchColumn());
    }

    /** Runs the source step POST with the built ZIP and asserts the redirect. */
    private function uploadSourceZip(string $csrf, string $zipPath, bool $withVersionJson = true): void {
        $this->buildSourceZip($zipPath, $withVersionJson);
        // The raw HTTP client, not AppSession::upload(): the installer session
        // carries its own CSRF token (config.php is unlinked here, so the app's
        // login page - AppSession's token source - is a 500 right now).
        $response = $this->session->http->postMultipart('/install.php', [
            'csrf' => $csrf,
            'action' => 'install_source',
            'source_type' => 'zip',
            'source_ref' => '',
        ], 'source_zip', $zipPath, 'task-board.zip', 'application/zip');
        $this->assertSame(302, $response->status, 'The source step must redirect after the install. Body: ' . substr($response->body, 0, 400));
        $this->assertSame('install.php', (string)$response->header('location'));
    }
}
