<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #12 - user hierarchy, the helper core: the descendant walk that keeps
 * the ORG pickers honest, the superior save guard (no self-parenting, no
 * missing account, no pick inside the user's own subtree) and the candidate
 * list the pickers render (never the user themself, never their subtree,
 * never a blocked account). The HTTP surface (forms, list column, delete and
 * block cleanup) is pinned by the E2E suite; here the tree logic answers
 * directly, including on a corrupted board whose stored rows already hold a
 * loop - the walk must terminate and answer, not hang.
 */
final class UserHierarchyTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $dbFile = '';

    protected function setUp(): void
    {
        $this->dbFile = sys_get_temp_dir() . '/tb-hierarchy-' . getmypid() . '-' . random_int(1000, 9999) . '.sqlite';
        $this->pdo = new PDO('sqlite:' . $this->dbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT, display_name TEXT, blocked INTEGER DEFAULT 0, superior_id INTEGER)');
        $this->insertUser('admin', 'Administrator');
        $this->insertUser('boss', 'Boss User');
        $this->insertUser('mid', 'Mid User');
        $this->insertUser('worker', 'Worker User');
        $this->insertUser('gone', 'Blocked User', blocked: 1);
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
        @unlink($this->dbFile);
    }

    /** Inserts a user row and returns the id (display name drives the order). */
    private function insertUser(string $username, string $displayName, int $superiorId = null, int $blocked = 0): int
    {
        $s = $this->pdo->prepare('INSERT INTO users(username, display_name, blocked, superior_id) VALUES(?,?,?,?)');
        $s->execute([$username, $displayName, $blocked, $superiorId]);
        return (int)$this->pdo->lastInsertId();
    }

    public function test_the_walk_collects_direct_and_indirect_reports(): void
    {
        $boss = (int)$this->idOf('boss');
        $mid = (int)$this->idOf('mid');
        $worker = (int)$this->idOf('worker');
        $this->pdo->prepare('UPDATE users SET superior_id=? WHERE id=?')->execute([$boss, $mid]);
        $this->pdo->prepare('UPDATE users SET superior_id=? WHERE id=?')->execute([$mid, $worker]);
        $this->assertSame([$mid, $worker], tb_user_descendant_ids($this->pdo, $boss), 'The subtree answers breadth-first: the direct report and the report below them.');
        $this->assertSame([], tb_user_descendant_ids($this->pdo, $worker), 'A leaf holds no subtree.');
    }

    public function test_the_walk_terminates_on_an_already_looping_board(): void
    {
        $boss = (int)$this->idOf('boss');
        $mid = (int)$this->idOf('mid');
        // Corrupted storage: the rows already form a loop. The walk must not
        // hang - the seen set cuts it - and must still answer something.
        $this->pdo->prepare('UPDATE users SET superior_id=? WHERE id=?')->execute([$mid, $boss]);
        $this->pdo->prepare('UPDATE users SET superior_id=? WHERE id=?')->execute([$boss, $mid]);
        $descendants = tb_user_descendant_ids($this->pdo, $boss);
        $this->assertSame([$mid, $boss], $descendants, 'The loop rows walk without hanging: both members answer exactly once, the seen set stops the re-entry.');
    }

    public function test_the_guard_rejects_self_missing_and_subtree_picks(): void
    {
        $boss = (int)$this->idOf('boss');
        $mid = (int)$this->idOf('mid');
        $worker = (int)$this->idOf('worker');
        $this->pdo->prepare('UPDATE users SET superior_id=? WHERE id=?')->execute([$boss, $mid]);
        $this->pdo->prepare('UPDATE users SET superior_id=? WHERE id=?')->execute([$mid, $worker]);

        try {
            tb_user_superior_validate($this->pdo, $boss, (string)$boss);
            $this->fail('The self pick must refuse.');
        } catch (RuntimeException $e) {
            $this->assertSame('A user cannot be their own superior.', $e->getMessage());
        }
        try {
            tb_user_superior_validate($this->pdo, $boss, '4242');
            $this->fail('The missing account must refuse.');
        } catch (RuntimeException $e) {
            $this->assertSame('The picked superior does not exist.', $e->getMessage());
        }
        // The subtree pick: worker sits below boss (through mid) - the pick
        // would close boss -> worker -> mid -> boss the moment it lands.
        try {
            tb_user_superior_validate($this->pdo, $boss, (string)$worker);
            $this->fail('The subtree pick must refuse.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('loop the hierarchy', $e->getMessage());
        }
    }

    public function test_the_guard_normalizes_empty_picks_and_answers_valid_ones(): void
    {
        $boss = (int)$this->idOf('boss');
        $mid = (int)$this->idOf('mid');
        $this->assertNull(tb_user_superior_validate($this->pdo, $boss, null), 'No pick - no superior.');
        $this->assertNull(tb_user_superior_validate($this->pdo, $boss, ''), 'An empty pick normalizes to no superior.');
        $this->assertNull(tb_user_superior_validate($this->pdo, $boss, '0'), 'A 0 pick normalizes to no superior.');
        $this->assertSame($mid, tb_user_superior_validate($this->pdo, $boss, (string)$mid), 'A valid pick answers the id.');
        $this->assertSame($mid, tb_user_superior_validate($this->pdo, 0, (string)$mid), 'A create (no row yet) answers the existence of the pick.');
    }

    public function test_the_options_list_excludes_self_subtree_and_blocked_accounts(): void
    {
        $boss = (int)$this->idOf('boss');
        $mid = (int)$this->idOf('mid');
        $worker = (int)$this->idOf('worker');
        $this->pdo->prepare('UPDATE users SET superior_id=? WHERE id=?')->execute([$boss, $mid]);
        $this->pdo->prepare('UPDATE users SET superior_id=? WHERE id=?')->execute([$mid, $worker]);

        $options = tb_user_superior_options($this->pdo, $boss);
        $ids = array_map(fn(array $o): int => (int)$o['id'], $options);
        $this->assertNotContains($boss, $ids, 'The user themself never offers.');
        $this->assertNotContains($mid, $ids, 'The direct report never offers.');
        $this->assertNotContains($worker, $ids, 'The indirect report never offers.');
        $this->assertNotContains((int)$this->idOf('gone'), $ids, 'A blocked account never offers.');
        $this->assertContains((int)$this->idOf('admin'), $ids, 'The untouched account offers.');

        $createOptions = tb_user_superior_options($this->pdo, null);
        $createIds = array_map(fn(array $o): int => (int)$o['id'], $createOptions);
        $this->assertNotContains((int)$this->idOf('gone'), $createIds, 'The create list still hides the blocked account.');
        $this->assertContains($boss, $createIds, 'The create list offers the unblocked accounts.');
    }

    private function idOf(string $username): string|int|false
    {
        $s = $this->pdo->prepare('SELECT id FROM users WHERE username=?');
        $s->execute([$username]);
        return $s->fetchColumn();
    }
}
