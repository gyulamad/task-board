<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use TaskBoard\Tests\Support\Schema;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #90: the same-name DENIAL message (the #83 outcome-stating builder
 * re-cut to the denial contract). One builder answers the task and the
 * project upload paths, so the two surfaces cannot drift: the sentence names
 * the colliding file, the surface noun, states the denial itself (no silent
 * replace, no in-place supersede - the previous file stays exactly as it
 * is), proposes the next free -vN name per the -vN convention and closes
 * with the outcome - the upload was refused and no file was stored.
 */
final class AttachmentRefusalMessageTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $dbFile = sys_get_temp_dir() . '/refusal-message-' . getmypid() . '.sqlite';
        Schema::createSqlite($dbFile);
        $this->pdo = new PDO('sqlite:' . $dbFile);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA foreign_keys=ON');
    }

    private function seedUser(int $id, string $display): void
    {
        $this->pdo->prepare('INSERT INTO users(id, username, password_hash, display_name, role) VALUES(?,?,?,?,?)')
            ->execute([$id, 'u' . $id, 'not-a-real-hash', $display, 'user']);
    }

    public function test_the_denial_names_the_file_the_rule_the_suffix_and_the_outcome(): void
    {
        $message = tb_attachment_same_name_refusal('task', 'evidence.txt', ['evidence.txt']);
        $this->assertSame(
            'An attachment named "evidence.txt" already exists on this task. '
            . 'Same-name uploads are denied - the previous file stays exactly as it is. '
            . 'Upload a new version under a fresh name: "evidence-v1.txt" (then -v2, -v3, ...). '
            . 'The upload was refused and no file was stored.',
            $message
        );
    }

    public function test_the_suggestion_walks_to_the_next_free_suffix(): void
    {
        $taken = ['report.zip', 'report-v1.zip'];
        $message = tb_attachment_same_name_refusal('task', 'report.zip', $taken);
        $this->assertStringContainsString('Upload a new version under a fresh name: "report-v2.zip" (then -v2, -v3, ...)', $message, 'The suggestion skips the taken -vN names.');
        $this->assertSame('report-v2.zip', tb_attachment_versioned_name('report.zip', $taken), 'The helper answers the next free suffix directly.');
        $this->assertSame('report-v1.zip', tb_attachment_versioned_name('report.zip', ['report.zip']), 'The first free suffix is -v1.');
        $this->assertSame('notes-v1', tb_attachment_versioned_name('notes', ['notes', 'notes-v1.txt']), 'A name without an extension still gets a suffix.');
        $this->assertSame('.gitignore-v1', tb_attachment_versioned_name('.gitignore', ['.gitignore']), 'A leading dot is a stem, not an extension.');
    }

    public function test_the_project_surface_swaps_only_the_noun(): void
    {
        $message = tb_attachment_same_name_refusal('project', 'spec.txt', ['spec.txt']);
        $this->assertStringContainsString('already exists on this project', $message, 'The surface noun rides the message.');
        $this->assertStringContainsString('Same-name uploads are denied - the previous file stays exactly as it is.', $message, 'The denial itself rides the message.');
        $this->assertStringContainsString('Upload a new version under a fresh name: "spec-v1.txt"', $message, 'The -vN suggestion rides the message.');
        $this->assertStringContainsString('The upload was refused and no file was stored.', $message, 'The outcome rides the message.');
    }
}
