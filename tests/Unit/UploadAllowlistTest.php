<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #32 - the upload allowlist carries the diff subtypes: a bare
 * .patch/.diff file detects (finfo) as text/x-diff or text/x-patch
 * depending on the libmagic database - the subtypes must be allowlisted so
 * the board's core merge artifact attaches without being zipped first,
 * while the executable content stays refused by detection.
 */
final class UploadAllowlistTest extends TestCase
{
    public function test_the_diff_subtypes_are_allowlisted(): void
    {
        $this->assertContains('text/x-diff', TASK_BOARD_UPLOAD_MIMES, 'The .patch/.diff detection subtype is allowed.');
        $this->assertContains('text/x-patch', TASK_BOARD_UPLOAD_MIMES, 'The alternate diff detection subtype is allowed.');
        $this->assertContains('text/plain', TASK_BOARD_UPLOAD_MIMES, 'Plain patch text still rides the list (some libmagic databases detect it as text/plain).');
    }

    public function test_non_allowlisted_content_stays_out(): void
    {
        $this->assertNotContains('application/x-executable', TASK_BOARD_UPLOAD_MIMES, 'Executable content stays refused.');
        $this->assertNotContains('application/octet-stream', TASK_BOARD_UPLOAD_MIMES, 'The generic binary stream stays refused.');
    }
}
