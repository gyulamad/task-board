<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Support;

use PDO;
use RuntimeException;

/**
 * Boots the task board application in a PHP built-in web server for tests.
 *
 * TEST_DB_MODE=sqlite (default):
 *   Copies index.php / updater.php / src/ / uploads/.htaccess into a temp
 *   directory, applies two strictly documented SQLite compatibility edits to
 *   the copies (the PDO DSN and INSERT IGNORE -> INSERT OR IGNORE; SQLite has
 *   no INSERT IGNORE), writes a temp config.php and creates the database from
 *   schema.sql via Schema::toSqlite(). Production files are never modified.
 *
 * TEST_DB_MODE=mysql:
 *   Runs the verbatim project files from the project root against a real
 *   MySQL/MariaDB server. tests/bin/prepare-mysql.php must have written
 *   config.php from the TEST_DB_* environment variables first.
 *
 * TEST_BASE_URL (optional): connect to an already running server instead of
 * booting one (used by CI so coverage maps to the checked out files).
 */
final class TestServer
{
    private static ?string $url = null;
    private static ?string $docRoot = null;
    private static ?string $dbFile = null;
    private static $process = null;
    private static ?string $logFile = null;
    private static ?PDO $pdo = null;

    public static function dbMode(): string
    {
        $mode = getenv('TEST_DB_MODE') ?: 'sqlite';
        if (!in_array($mode, ['sqlite', 'mysql'], true)) {
            throw new RuntimeException('TEST_DB_MODE must be sqlite or mysql.');
        }
        return $mode;
    }

    public static function projectRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    public static function url(): string
    {
        self::ensureRunning();
        return self::$url;
    }

    /** The document root the application server is serving (temp copy for SQLite mode). */
    public static function docRoot(): string
    {
        self::ensureRunning();
        if (self::$docRoot === null) {
            throw new RuntimeException('The test server document root is not known yet.');
        }
        return self::$docRoot;
    }

    public static function ensureRunning(): void
    {
        if (self::$url !== null) {
            return;
        }
        $external = getenv('TEST_BASE_URL');
        if ($external) {
            self::$url = rtrim($external, '/');
            self::$docRoot = self::projectRoot();
            return;
        }
        if (self::dbMode() !== 'sqlite') {
            throw new RuntimeException('TEST_DB_MODE=mysql requires TEST_BASE_URL; boot the server via tests/bin/prepare-mysql.php + php -S.');
        }
        self::bootSqlite();
    }

    private static function bootSqlite(): void
    {
        $root = self::projectRoot();
        $dir = sys_get_temp_dir() . '/task-board-test-' . getmypid();
        if (is_dir($dir)) {
            self::rrmdir($dir);
        }
        mkdir($dir . '/src', 0777, true);
        mkdir($dir . '/uploads', 0777, true);
        foreach (['index.php', 'updater.php', 'install.php'] as $file) {
            copy($root . '/' . $file, $dir . '/' . $file);
        }
        // The first-run installer (#245) connects with the same MySQL DSN
        // literal the app boots with, so the SQLite compatibility patch is
        // applied to its copy with the same mechanical replacement.
        $installer = (string)file_get_contents($dir . '/install.php');
        $installerDsn = '"mysql:host={$host};dbname={$name};charset=utf8mb4"';
        if (!str_contains($installer, $installerDsn)) {
            throw new RuntimeException('Could not find the MySQL DSN in the copied install.php; the SQLite compatibility patch failed.');
        }
        $installer = str_replace($installerDsn, '"sqlite:" . __DIR__ . \'/board.sqlite\'', $installer);
        file_put_contents($dir . '/install.php', $installer);
        // The favicons (#60) live at the document root, next to index.php.
        foreach (['favicon.ico', 'favicon.svg'] as $file) {
            if (is_file($root . '/' . $file)) copy($root . '/' . $file, $dir . '/' . $file);
        }
        copy($root . '/src/helpers.php', $dir . '/src/helpers.php');
        // The CRUD list engine (#57) ships next to the helpers and index.php
        // requires both, so the temp deployment must carry it too.
        copy($root . '/src/crud.php', $dir . '/src/crud.php');
        // The messenger abstraction (task #20, connector epic #18): index.php
        // requires src/messenger.php at boot (and messenger.php requires the
        // interface and the message value object), so the temp deployment
        // must carry all three or the deployment guard refuses to start.
        copy($root . '/src/messenger.php', $dir . '/src/messenger.php');
        copy($root . '/src/MessengerInterface.php', $dir . '/src/MessengerInterface.php');
        copy($root . '/src/MessengerMessage.php', $dir . '/src/MessengerMessage.php');
        // The telegram adapter (task #23, connector epic #18): the pipelines
        // (#24 inbound, #25 outbound) will wire it into the app; the E2E
        // suite exercises it from the deployed tree, so the temp deployment
        // carries it next to the abstraction it implements.
        copy($root . '/src/TelegramAdapter.php', $dir . '/src/TelegramAdapter.php');
        // The #291 markdown engine is vendored next to the helpers and
        // helpers.php requires it, so the temp deployment must carry it too.
        // The #62 email client ships like the adapter will: the E2E suite
        // exercises it from the deployed tree, so the temp deployment must
        // carry the vendored PHPMailer files and the IMAP transport too.
        copy($root . '/src/EmailImapClient.php', $dir . '/src/EmailImapClient.php');
        copy($root . '/src/EmailAdapter.php', $dir . '/src/EmailAdapter.php');
        copy($root . '/src/connector_guards.php', $dir . '/src/connector_guards.php');
        // The inbound intake pipeline (task #24): the E2E suite walks it from
        // the deployed tree, so the temp deployment carries it next to the
        // guards and the abstraction it requires at its own boot.
        copy($root . '/src/connector_pipeline.php', $dir . '/src/connector_pipeline.php');
        // The admin command handler (task #67): the deployed pipeline
        // requires it at boot, so the temp deployment carries it too.
        copy($root . '/src/connector_commands.php', $dir . '/src/connector_commands.php');
        // The outbound reply pipeline (task #25): the E2E suite flushes it
        // from the deployed tree, so the temp deployment carries it next to
        // the inbound walk it sits behind.
        copy($root . '/src/connector_outbound.php', $dir . '/src/connector_outbound.php');
        // The poll controller (task #69): the E2E suite drives the deployed
        // cron route, so the temp deployment carries the module the route
        // loads on the first authorized call.
        copy($root . '/src/connector_poll.php', $dir . '/src/connector_poll.php');
        mkdir($dir . '/src/PHPMailer', 0777, true);
        copy($root . '/src/PHPMailer/PHPMailer.php', $dir . '/src/PHPMailer/PHPMailer.php');
        copy($root . '/src/PHPMailer/SMTP.php', $dir . '/src/PHPMailer/SMTP.php');
        copy($root . '/src/PHPMailer/Exception.php', $dir . '/src/PHPMailer/Exception.php');
        copy($root . '/src/PHPMailer/LICENSE', $dir . '/src/PHPMailer/LICENSE');
        copy($root . '/src/Parsedown.php', $dir . '/src/Parsedown.php');
        if (is_file($root . '/uploads/.htaccess')) {
            copy($root . '/uploads/.htaccess', $dir . '/uploads/.htaccess');
        }

        $index = (string)file_get_contents($dir . '/index.php');
        $dsn = '"mysql:host={$config[\'db_host\']};dbname={$config[\'db_name\']};charset=utf8mb4"';
        if (!str_contains($index, $dsn)) {
            throw new RuntimeException('Could not find the MySQL DSN in the copied index.php; the SQLite compatibility patch failed.');
        }
        $index = str_replace($dsn, '"sqlite:" . __DIR__ . \'/board.sqlite\'', $index);
        $index = str_replace('INSERT IGNORE INTO', 'INSERT OR IGNORE INTO', $index);
        // SQLite does not enforce foreign keys unless the connection opts in;
        // production MySQL (InnoDB) enforces them by default, so enable the
        // pragma to keep the same CASCADE / SET NULL semantics in tests.
        $options = "[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]\n    );";
        if (!str_contains($index, $options)) {
            throw new RuntimeException('Could not find the PDO options in the copied index.php; the SQLite compatibility patch failed.');
        }
        $index = str_replace($options, $options . "\n    \$pdo->exec('PRAGMA foreign_keys=ON');", $index);
        file_put_contents($dir . '/index.php', $index);

        self::$dbFile = $dir . '/board.sqlite';
        // (#69) The connector config keys ride the test config: the poll
        // token makes the deployed ?page=messenger_poll route drivable (a
        // wrong/missing token still refuses 403), connector_user_id stays 0
        // unless a test sets it - the config.php comment's own defaults.
        // (#188) cron_token does the same for ?page=cronjob: the state-
        // changing route is token-protected, the tests drive it with the
        // secret and pin the 403 on a wrong/missing one.
        file_put_contents($dir . '/config.php', "<?php return ['db_host'=>'', 'db_name'=>'', 'db_user'=>'', 'db_pass'=>'', 'app_name'=>'Task Board Test', 'max_upload_bytes'=>5*1024*1024, 'schema_check_every_request'=>true, 'poll_seconds'=>10, 'log_poll_requests'=>true, 'connector_user_id'=>0, 'connector_poll_token'=>'tb-e2e-poll-token', 'cron_token'=>'tb-e2e-cron-token'];\n");

        self::resetDatabase();
        self::startServer($dir);
    }

    /** Drops and recreates the application database with an empty schema.sql structure. */
    public static function resetDatabase(): void
    {
        self::$pdo = null;
        if (self::dbMode() === 'sqlite') {
            if (self::$dbFile === null) {
                // Called from the CLI prepare script before boot: resolve the temp dir path.
                self::$dbFile = sys_get_temp_dir() . '/task-board-test-' . getmypid() . '/board.sqlite';
                if (!is_dir(dirname(self::$dbFile))) {
                    mkdir(dirname(self::$dbFile), 0777, true);
                }
            }
            Schema::createSqlite(self::$dbFile);
            // #175: the harness owns the workspace rows its tests assume -
            // schema.sql seeds nothing anymore, so the classic set (one
            // department, its Delivery workflow with TODO/IN PROGRESS/DONE,
            // one General project) is seeded HERE, for every mode alike.
            Schema::seedClassicWorkspace(self::pdo());
            return;
        }
        $name = getenv('TEST_DB_NAME') ?: 'task_board_test';
        Schema::importMysql(
            getenv('TEST_DB_HOST') ?: '127.0.0.1',
            $name,
            getenv('TEST_DB_USER') ?: 'root',
            getenv('TEST_DB_PASS') ?: ''
        );
        Schema::seedClassicWorkspace(self::pdo());
    }

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            if (self::dbMode() === 'sqlite') {
                if (self::$dbFile === null) {
                    self::$dbFile = sys_get_temp_dir() . '/task-board-test-' . getmypid() . '/board.sqlite';
                }
                self::$pdo = new PDO('sqlite:' . self::$dbFile);
                self::$pdo->exec('PRAGMA foreign_keys=ON');
                // #174: the harness-side connection carries the same 3s busy
                // bound the served app copy sets (index.php applies the pragma
                // to SQLite by driver check) - a fixture stuck inside a write
                // transaction fails fast instead of parking a render on the
                // 60s driver default while the walk's GETs hang past timeout.
                self::$pdo->exec('PRAGMA busy_timeout=3000');
            } else {
                $name = getenv('TEST_DB_NAME') ?: 'task_board_test';
                self::$pdo = new PDO(
                    "mysql:host=" . (getenv('TEST_DB_HOST') ?: '127.0.0.1') . ";dbname={$name};charset=utf8mb4",
                    getenv('TEST_DB_USER') ?: 'root',
                    getenv('TEST_DB_PASS') ?: '',
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
                );
            }
            self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        }
        return self::$pdo;
    }

    public static function log(): string
    {
        // Self-booted (SQLite) mode: the built-in server writes our log file.
        if (self::$logFile !== null) {
            return self::$logFile;
        }
        // External mode (TEST_BASE_URL, the #248 CI shape): the server is
        // booted by the caller, so the log path is negotiated - the explicit
        // TEST_SERVER_LOG env wins, the CI workflow's documented redirect
        // (> server.log in the project root) is the default. Before this,
        // the harness answered '(server not started)' for the whole external
        // run and ReorderArrowsTest's warning pin could never see the log.
        if (getenv('TEST_BASE_URL') !== false) {
            $named = getenv('TEST_SERVER_LOG');
            if ($named !== false && $named !== '') {
                return $named;
            }
            return self::projectRoot() . '/server.log';
        }
        return '(server not started)';
    }

    /** The -d ini pairs every spawned harness server carries (#98). The
     * built-in server must read config.php fresh on EVERY request: the opcode
     * cache a CI image enables (setup-php ships opcache on by default) serves
     * the config compiled at suite boot, so a test that rewrites config.php
     * between requests (UsageReductionTest) reads the boot values back and
     * fails exactly there and nowhere else. Booting the harness server with
     * opcache off makes the harness deterministic under any CI image; the
     * public static shape keeps the contract pinnable (see
     * TestServerHarnessArgsTest). */
    public static function serverIniArgs(): array
    {
        return ['-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0'];
    }

    private static function startServer(string $docRoot): void
    {
        self::$logFile = sys_get_temp_dir() . '/task-board-test-server-' . getmypid() . '.log';
        $basePort = 20000 + (int)(getmypid() % 5000) * 8;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $port = $basePort + $attempt;
            $descriptors = [1 => ['file', self::$logFile, 'a'], 2 => ['file', self::$logFile, 'a']];
            self::$process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $docRoot, ...self::serverIniArgs()], $descriptors, $pipes);
            if (!is_resource(self::$process)) {
                continue;
            }
            self::$docRoot = $docRoot;
            $candidate = 'http://127.0.0.1:' . $port;
            for ($i = 0; $i < 40; $i++) {
                $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 2]]);
                $body = @file_get_contents($candidate . '/?page=login', false, $ctx);
                if ($body !== false) {
                    self::$url = $candidate;
                    return;
                }
                usleep(250000);
            }
            proc_terminate(self::$process);
            proc_close(self::$process);
            self::$process = null;
        }
        throw new RuntimeException('Could not start the PHP built-in web server. Log: ' . (self::$logFile ?? ''));
    }

    public static function shutdown(): void
    {
        if (self::$process !== null && is_resource(self::$process)) {
            proc_terminate(self::$process);
            proc_close(self::$process);
            self::$process = null;
        }
        if (self::$docRoot !== null && str_starts_with(self::$docRoot, sys_get_temp_dir())) {
            self::rrmdir(self::$docRoot);
        }
    }

    private static function rrmdir(string $dir): void
    {
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $item) {
            $path = $dir . '/' . $item;
            is_dir($path) ? self::rrmdir($path) : unlink($path);
        }
        if (is_dir($dir)) {
            rmdir($dir);
        }
    }
}
