<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Support;

use PDO;
use RuntimeException;

/**
 * Builds test databases from the project's schema.sql.
 *
 * SQLite is used as the default zero-setup mode for local development and
 * the fast CI job. The schema is translated with the following strictly
 * mechanical MySQL -> SQLite keyword conversions:
 *   - "ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"  -> removed
 *   - ENUM('a','b')                            -> TEXT
 *   - TINYINT(1)                               -> INTEGER
 *   - INT UNSIGNED                             -> INTEGER
 *   - INT UNSIGNED AUTO_INCREMENT PRIMARY KEY  -> INTEGER PRIMARY KEY AUTOINCREMENT
 *
 * MySQL mode imports schema.sql verbatim, statement by statement.
 */
final class Schema
{
    public static function toSqlite(string $schemaSql): string
    {
        $sql = $schemaSql;
        $sql = preg_replace('/\s*ENGINE=InnoDB\s+DEFAULT\s+CHARSET=utf8mb4\s*;/i', ';', $sql);
        $sql = preg_replace('/ENUM\s*\([^)]*\)/i', 'TEXT', $sql);
        $sql = str_ireplace('TINYINT(1)', 'INTEGER', $sql);
        $sql = str_ireplace(' ON UPDATE CURRENT_TIMESTAMP', '', $sql);
        $sql = str_ireplace('INT UNSIGNED AUTO_INCREMENT PRIMARY KEY', 'INTEGER PRIMARY KEY AUTOINCREMENT', $sql);
        $sql = str_ireplace('INT UNSIGNED', 'INTEGER', $sql);
        if (str_contains($sql, 'ENGINE=') || str_contains($sql, 'ENUM(') || str_contains($sql, 'AUTO_INCREMENT')) {
            throw new RuntimeException('schema.sql could not be fully translated to SQLite.');
        }
        return $sql;
    }

    public static function createSqlite(string $dbFile): void
    {
        if (is_file($dbFile)) {
            unlink($dbFile);
        }
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys=ON');
        $translated = self::toSqlite((string)file_get_contents(self::schemaPath()));
        $pdo->exec($translated);
        // #175: schema.sql seeds nothing, so every test database this Support
        // class builds carries the classic workspace fixture instead - the
        // rows the tests assume (one department, its Delivery workflow with
        // TODO/IN PROGRESS/DONE, one General project) are the HARNESS's own
        // data now, never the install's. Idempotent, so callers that seed
        // again answer no-ops.
        self::seedClassicWorkspace($pdo);
    }

    /**
     * #175: the classic workspace fixture - the one usable set the schema.sql
     * seed used to provide on every fresh install (#52). Fresh installs now
     * seed NOTHING, so the HARNESS owns the rows its tests assume: one
     * department (Software Development), its Delivery workflow, the
     * workflow's own TODO / IN PROGRESS / DONE statuses (TODO the start
     * default) and one General project. Idempotent: every INSERT runs only
     * when its table holds no rows, so a partially seeded fixture database
     * never doubles up. Tests that need the PRISTINE empty shape (the
     * installer flow, the self-heal fixtures) drop or rebuild the rows they
     * care about on top of this - the schema.sql structure itself stays
     * seed-free for production and for the installer's own import.
     */
    public static function seedClassicWorkspace(PDO $pdo): void
    {
        if (!$pdo->query('SELECT 1 FROM departments LIMIT 1')->fetchColumn()) {
            $pdo->exec("INSERT INTO departments (name, description) VALUES ('Software Development', 'Bootstrap department created by the installer (#52).')");
        }
        if (!$pdo->query('SELECT 1 FROM workflows LIMIT 1')->fetchColumn()) {
            $pdo->exec("INSERT INTO workflows (name, dept_scope, description, department_id, sort_order) VALUES ('Delivery', (SELECT id FROM departments WHERE name = 'Software Development'), 'Bootstrap workflow created by the installer (#52).', (SELECT id FROM departments WHERE name = 'Software Development'), 1)");
        }
        if (!$pdo->query('SELECT 1 FROM statuses LIMIT 1')->fetchColumn()) {
            $pdo->exec("INSERT INTO statuses (name, sort_order, is_done, is_default_start) VALUES ('TODO', 1, 0, 1), ('IN PROGRESS', 2, 0, 0), ('DONE', 3, 1, 0)");
        }
        if (!$pdo->query('SELECT 1 FROM workflow_statuses LIMIT 1')->fetchColumn()) {
            $pdo->exec("INSERT INTO workflow_statuses (workflow_id, status_id, sort_order) SELECT (SELECT id FROM workflows WHERE name = 'Delivery'), id, sort_order FROM statuses");
        }
        if (!$pdo->query('SELECT 1 FROM projects LIMIT 1')->fetchColumn()) {
            // #175: the fixture project rides the board's own shape - a board
            // still carrying the pre-#179 projects.status_id (NOT NULL) gets
            // the TODO status reference, a post-#179 board inserts the two
            // columns plain. The statuses are seeded above, so the subselect
            // always resolves.
            try {
                $pdo->exec("INSERT INTO projects (name, description) VALUES ('General', 'Bootstrap project created by the installer (#52).')");
            } catch (\PDOException $e) {
                $pdo->exec("INSERT INTO projects (name, description, status_id) VALUES ('General', 'Bootstrap project created by the installer (#52).', (SELECT id FROM statuses WHERE name = 'TODO' AND is_default_start = 1))");
            }
        }
    }

    public static function importMysql(string $host, string $name, string $user, string $pass): void
    {
        $server = new PDO("mysql:host={$host};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $server->exec("DROP DATABASE IF EXISTS `{$name}`");
        $server->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo = new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach (self::mysqlStatements() as $statement) {
            if ($statement !== '') {
                $pdo->exec($statement);
            }
        }
    }

    /** @return string[] */
    public static function mysqlStatements(): array
    {
        $sql = (string)file_get_contents(self::schemaPath());
        $parts = preg_split('/;\s*(?:\r?\n|$)/', $sql) ?: [];
        return array_map('trim', $parts);
    }

    public static function schemaPath(): string
    {
        $path = dirname(__DIR__, 2) . '/schema.sql';
        if (!is_file($path)) {
            throw new RuntimeException('schema.sql not found at ' . $path);
        }
        return $path;
    }
}
