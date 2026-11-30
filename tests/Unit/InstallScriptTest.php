<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use RuntimeException;
use TaskBoard\Tests\Support\Schema;

// The installer refuses to run outside its standalone boot (the state machine
// exits after rendering), so the unit test declares the boot and test flags
// before loading the script and calls its functions directly.
if (!defined('TASK_BOARD_BOOTSTRAPPED')) define('TASK_BOARD_BOOTSTRAPPED', true);
if (!defined('TASK_BOARD_INSTALL_TEST')) define('TASK_BOARD_INSTALL_TEST', true);
require_once dirname(__DIR__, 2) . '/src/helpers.php';
require_once dirname(__DIR__, 2) . '/updater.php';
require_once dirname(__DIR__, 2) . '/install.php';

/**
 * Task #245 - the standalone first-run installer's building blocks: the state
 * detection (fresh / setup / disabled), the atomic config.php writer, the
 * schema.sql statement splitter and import, the administrator creation with
 * the app's own rules, and the source resolver's local validation. The
 * network paths of the source resolver (GitHub branch/release) are thin
 * wrappers around the updater's own tb_update_source / tb_update_http_get and
 * are exercised by the existing update tests; the full first-run flow is
 * pinned end to end by the E2E InstallerFlowTest.
 */
final class InstallScriptTest extends \PHPUnit\Framework\TestCase
{
    private string $dir;
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tb-install-test-' . getmypid() . '-' . random_int(1000, 9999);
        if (!is_dir($this->dir) && !mkdir($this->dir, 0775, true)) {
            throw new RuntimeException('Could not create the installer test directory.');
        }
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /** Imports the schema into the in-memory database (translated, the tests' own conversion). */
    private function importSchema(): void {
        $this->pdo->exec(Schema::toSqlite((string)file_get_contents(Schema::schemaPath())));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir)) {
            foreach (glob($this->dir . '/*') ?: [] as $file) @unlink($file);
            @rmdir($this->dir);
        }
    }

    /** A minimal config.php written through the installer's own writer. */
    private function writeConfig(array $overrides = []): array {
        $config = array_merge(['db_host' => 'localhost', 'db_name' => 'board', 'db_user' => 'boarduser', 'db_pass' => 'secret', 'app_name' => 'Task Board', 'max_upload_bytes' => 5 * 1024 * 1024], $overrides);
        tb_install_write_config($this->dir, $config);
        return $config;
    }

    public function test_state_without_config_is_the_source_step(): void
    {
        $state = tb_install_detect_state($this->dir, null);
        $this->assertSame('source', $state['step']);
        $this->assertNull($state['config']);
    }

    public function test_state_with_config_and_no_connection_asks_for_credentials(): void
    {
        $this->writeConfig();
        $state = tb_install_detect_state($this->dir, null);
        $this->assertSame('config', $state['step']);
        $this->assertSame('localhost', $state['config']['db_host']);
    }

    public function test_state_with_empty_database_is_the_setup_step(): void
    {
        $this->writeConfig();
        $state = tb_install_detect_state($this->dir, $this->pdo);
        $this->assertSame('config', $state['step']);
        $this->assertSame('board', $state['config']['db_name']);
    }

    public function test_state_with_an_existing_account_disables_the_installer(): void
    {
        $this->writeConfig();
        $this->importSchema();
        tb_install_create_admin($this->pdo, 'admin', 'Administrator', 'AdminPass1234');
        $state = tb_install_detect_state($this->dir, $this->pdo);
        $this->assertSame('disabled', $state['step']);
    }

    public function test_written_config_is_valid_php_with_the_example_keys(): void
    {
        $this->writeConfig(['db_pass' => 'p@ss "quoted" \\ backslash']);
        $file = $this->dir . '/config.php';
        $this->assertFileExists($file);
        $loaded = require $file;
        $this->assertSame('p@ss "quoted" \\ backslash', $loaded['db_pass']);
        $this->assertSame('Task Board', $loaded['app_name']);
        $this->assertSame(5 * 1024 * 1024, $loaded['max_upload_bytes']);
        // The writer must not leak a second config when it is re-run in place.
        tb_install_write_config($this->dir, $loaded);
        $this->assertSame($loaded, require $file);
    }

    public function test_schema_statements_split_on_line_closing_semicolons(): void
    {
        $statements = tb_install_schema_statements("-- a comment\nCREATE TABLE users (\n  id INTEGER PRIMARY KEY,\n  name TEXT\n);\n\nCREATE TABLE statuses (\n  id INTEGER PRIMARY KEY\n);\n");
        $this->assertCount(2, $statements);
        $this->assertStringContainsString('CREATE TABLE users', $statements[0]);
        $this->assertStringEndsWith(')', $statements[0]);
        $this->assertStringContainsString('CREATE TABLE statuses', $statements[1]);
        $this->assertSame(['-- only a comment'], tb_install_schema_statements("-- only a comment;\n   \n"));
    }

    public function test_schema_import_and_admin_creation_work_on_an_empty_database(): void
    {
        $this->assertTrue(tb_install_users_table_missing($this->pdo));
        $schemaSql = (string)file_get_contents(Schema::schemaPath());
        $count = tb_install_import_schema($this->pdo, Schema::toSqlite($schemaSql));
        $this->assertGreaterThan(5, $count);
        $this->assertFalse(tb_install_users_table_missing($this->pdo));

        tb_install_create_admin($this->pdo, 'admin', 'Administrator', 'AdminPass1234');
        $row = $this->pdo->query("SELECT username, display_name, role, theme, password_hash, logged_out FROM users WHERE username='admin'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('Administrator', $row['display_name']);
        $this->assertSame('admin', $row['role']);
        $this->assertSame('light', $row['theme']);
        $this->assertSame(0, (int)$row['logged_out']);
        $this->assertTrue(password_verify('AdminPass1234', $row['password_hash']));
    }

    public function test_resolve_source_rejects_an_unknown_type_and_an_empty_zip(): void
    {
        $this->expectException(RuntimeException::class);
        tb_install_resolve_source('ftp', '', '');
    }

    public function test_resolve_source_rejects_an_empty_github_ref(): void
    {
        $this->expectException(RuntimeException::class);
        tb_install_resolve_source('github', '   ', '');
    }

    public function test_resolve_source_rejects_an_empty_zip_upload(): void
    {
        $this->expectException(RuntimeException::class);
        tb_install_resolve_source('zip', '', '');
    }

    public function test_resolve_source_passes_an_uploaded_zip_through_with_its_label(): void
    {
        $resolved = tb_install_resolve_source('zip', '', 'PK-zip-bytes');
        $this->assertSame('PK-zip-bytes', $resolved['data']);
        $this->assertSame('Uploaded ZIP (12 bytes)', $resolved['label']);
    }

    public function test_char_length_counts_characters_not_bytes(): void
    {
        $this->assertSame(5, tb_install_char_length('admin'));
        $this->assertSame(7, tb_install_char_length('jules-ž')); // 8 bytes, 7 characters
        $this->assertSame(3, tb_install_char_length('公司板'));
    }
}
