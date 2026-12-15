<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Unit tests for the #203 Cron token card's storage and resolution: the
 * app_settings override (a UI save wins over config.php), the config.php
 * fallback when no stored row governs (never saved, explicitly cleared by
 * saving an empty value, or the settings table not being there yet), the
 * endpoint-off state when both are empty, and the masked-state source read
 * the card's state line renders. They run against a throwaway SQLite
 * database built from schema.sql - no web server is booted; the config.php
 * value rides the TB_CONFIG global, saved and restored per test.
 */
final class CronTokenSettingsTest extends TestCase
{
    private PDO $pdo;
    private string $dbFile;
    private $originalConfig;

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $this->dbFile = sys_get_temp_dir() . '/task-board-cron-token-' . getmypid() . '-' . uniqid() . '.sqlite';
        Schema::createSqlite($this->dbFile);
        $this->pdo = new PDO('sqlite:' . $this->dbFile);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA foreign_keys=ON');
        $this->originalConfig = $GLOBALS['TB_CONFIG']['cron_token'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->originalConfig === null) {
            unset($GLOBALS['TB_CONFIG']['cron_token']);
        } else {
            $GLOBALS['TB_CONFIG']['cron_token'] = $this->originalConfig;
        }
        unset($this->pdo);
        if (is_file($this->dbFile)) {
            @unlink($this->dbFile);
        }
        parent::tearDown();
    }

    private function setConfigToken(string $token): void
    {
        $GLOBALS['TB_CONFIG']['cron_token'] = $token;
    }

    public function test_a_saved_ui_token_overrides_the_config_value(): void
    {
        $this->setConfigToken('tb-config-level-secret-0123456789');
        tb_save_cron_token($this->pdo, str_repeat('a', 64));
        $this->assertSame(str_repeat('a', 64), tb_cron_token_effective($this->pdo), 'the UI save wins over config.php');
        $this->assertSame('ui', tb_cron_token_source($this->pdo), 'the state line names the UI source');
        $row = $this->pdo->query("SELECT value FROM app_settings WHERE name='cron_token'")->fetchColumn();
        $this->assertSame(str_repeat('a', 64), (string)$row, 'the override is stored in app_settings');
    }

    public function test_without_a_saved_row_the_config_value_governs(): void
    {
        $this->setConfigToken('tb-config-level-secret-0123456789');
        $this->assertSame('tb-config-level-secret-0123456789', tb_cron_token_effective($this->pdo), 'never saved: config.php governs');
        $this->assertSame('config', tb_cron_token_source($this->pdo), 'the state line names the config.php source');
    }

    public function test_clearing_the_card_removes_the_override_and_config_governs_again(): void
    {
        $this->setConfigToken('tb-config-level-secret-0123456789');
        tb_save_cron_token($this->pdo, str_repeat('b', 64));
        $this->assertSame('ui', tb_cron_token_source($this->pdo));
        tb_save_cron_token($this->pdo, '');
        $exists = $this->pdo->query("SELECT COUNT(*) FROM app_settings WHERE name='cron_token'")->fetchColumn();
        $this->assertSame(0, (int)$exists, 'the empty save removes the stored row, it does not store an empty marker');
        $this->assertSame('tb-config-level-secret-0123456789', tb_cron_token_effective($this->pdo), 'config.php governs again after the clear');
        $this->assertSame('config', tb_cron_token_source($this->pdo));
    }

    public function test_empty_config_and_no_row_keep_the_endpoint_off(): void
    {
        $this->setConfigToken('');
        $this->assertSame('', tb_cron_token_effective($this->pdo), 'the endpoint-off state answers an empty token');
        $this->assertSame('none', tb_cron_token_source($this->pdo), 'the state line names the off state');
    }

    public function test_a_missing_settings_table_falls_back_to_config_and_never_throws(): void
    {
        $this->setConfigToken('tb-config-level-secret-0123456789');
        $this->pdo->exec('DROP TABLE app_settings');
        $this->assertSame('tb-config-level-secret-0123456789', tb_cron_token_effective($this->pdo), 'the missing table answers the config fallback, never an error');
        $this->assertSame('config', tb_cron_token_source($this->pdo));
    }

    public function test_a_saved_ui_token_survives_a_trim_and_a_second_save_replaces_it(): void
    {
        $this->setConfigToken('');
        tb_save_cron_token($this->pdo, '  ' . str_repeat('c', 64) . '  ');
        $this->assertSame(str_repeat('c', 64), tb_cron_token_effective($this->pdo), 'the stored value is trimmed whitespace-free');
        tb_save_cron_token($this->pdo, str_repeat('d', 64));
        $this->assertSame(str_repeat('d', 64), tb_cron_token_effective($this->pdo), 'a second save replaces the first override');
    }
}
