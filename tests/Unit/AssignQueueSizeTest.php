<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #99 T10: tb_assign_queue_size - the Administration page's queue
 * counter. The guard matters as much as the count: an install that has not
 * absorbed the T1 migration yet has no assign_queue table, and the admin hub
 * must render a 0 instead of erroring.
 */
final class AssignQueueSizeTest extends TestCase
{
    public function test_counts_the_queued_rows(): void
    {
        $dbFile = sys_get_temp_dir() . '/task-board-queue-size-' . getmypid() . '-' . uniqid() . '.sqlite';
        Schema::createSqlite($dbFile);
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        try {
            $this->assertSame(0, tb_assign_queue_size($pdo), 'An empty queue counts 0.');
            $pdo->exec('INSERT INTO tasks(id,title,description,status_id,created_by) VALUES(10,\'Queued probe\',\'x\',1,1)');
            $pdo->exec('INSERT INTO assign_queue(task_id) VALUES(10)');
            $this->assertSame(1, tb_assign_queue_size($pdo), 'One queued row counts 1.');
            $pdo->exec('INSERT INTO tasks(id,title,description,status_id,created_by) VALUES(11,\'Second probe\',\'x\',1,1)');
            $pdo->exec('INSERT INTO assign_queue(task_id) VALUES(11)');
            $this->assertSame(2, tb_assign_queue_size($pdo), 'Two queued rows count 2.');
        } finally {
            unset($pdo);
            if (is_file($dbFile)) {
                @unlink($dbFile);
            }
        }
    }

    public function test_a_database_without_the_table_counts_zero(): void
    {
        $dbFile = sys_get_temp_dir() . '/task-board-queue-size-bare-' . getmypid() . '-' . uniqid() . '.sqlite';
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        try {
            // No schema at all: the T1 migration has not run on this database.
            $this->assertSame(0, tb_assign_queue_size($pdo), 'The guarded read degrades to 0, never an error.');
        } finally {
            unset($pdo);
            if (is_file($dbFile)) {
                @unlink($dbFile);
            }
        }
    }
}
