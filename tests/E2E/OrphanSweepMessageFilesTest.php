<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\TestServer;

/** The orphan sweep must keep every file an attachment row references, message attachments included. */
final class OrphanSweepMessageFilesTest extends E2eTestCase
{
    public function test_the_sweep_keeps_message_attachments(): void
    {
        $admin = $this->adminSession();
        $pdo = TestServer::pdo();
        $adminId = (int)$pdo->query('SELECT id FROM users')->fetchColumn();
        $pdo->prepare('INSERT INTO messages(sender_id,recipient_id,body,created_at) VALUES(?,?,?,?)')->execute([$adminId, $adminId, 'file', time()]);
        $pdo->prepare('INSERT INTO message_attachments(message_id,user_id,stored_name,original_name,mime_type,file_size,created_at) VALUES(?,?,?,?,?,?,?)')
            ->execute([(int)$pdo->lastInsertId(), $adminId, 'kept-message-file', 'a.txt', 'text/plain', 1, time()]);
        $kept = TestServer::docRoot() . '/uploads/kept-message-file';
        $orphan = TestServer::docRoot() . '/uploads/orphan-file';
        file_put_contents($kept, 'x');
        file_put_contents($orphan, 'x');

        $this->assertSame(302, $admin->post('/?page=admin', ['action' => 'cleanup_uploads'])->status);

        clearstatcache();
        $this->assertFileExists($kept);
        $this->assertFileDoesNotExist($orphan);
        unlink($kept);
    }
}
