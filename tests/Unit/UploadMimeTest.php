<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use finfo;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #82: the upload MIME rule - the sniff-vs-extension tie-break. The
 * report: a UTF-8 plain-text evidence file whose body names HTML tokens (a
 * UAT note asserting the <title> element) is refused with "This file type
 * is not allowed." on every upload path, because finfo probes the CONTENT
 * and answers text/html for tag-dense prose (or text/csv for the denser
 * shape) - types the allowlist does not carry - so the text/plain entry
 * stayed unreachable for exactly the files the board's evidence workflow
 * produces. Same class as #32 (there the sniffed subtypes were added to the
 * list; here the sniffed type is not allowlisted at all, so the extension
 * gets the last word under a text/* sniff only).
 *
 * Pinned here, pure (tmp files + finfo, no server): the sniff decides first
 * and an allowlisted answer returns unchanged, a text/* sniff falls back to
 * the file's own extension when it re-declares an allowlisted type, a real
 * .html/.htm stays refused (the map carries no markup entry), a binary
 * mislabeled .txt never falls back (the fallback is text/*-sniff-gated),
 * and the #32 behavior rides unchanged (a bare .patch/.diff still answers
 * an allowlisted type; the map carries its extension too).
 */
final class UploadMimeTest extends TestCase
{
    /** Writes $content to a tmp file, runs the rule, cleans up. */
    private function mimeFor(string $content, string $originalName): string
    {
        $tmp = sys_get_temp_dir() . '/task-board-82-' . getmypid() . '-' . uniqid() . '.bin';
        file_put_contents($tmp, $content);
        try {
            return tb_upload_mime($tmp, $originalName);
        } finally {
            @unlink($tmp);
        }
    }

    /** Writes $content to a tmp file and answers the RAW finfo sniff. */
    private function rawSniff(string $content): string
    {
        $tmp = sys_get_temp_dir() . '/task-board-82-sniff-' . getmypid() . '-' . uniqid() . '.bin';
        file_put_contents($tmp, $content);
        try {
            return (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    /** The ticket's repro shape: evidence prose naming the <title> assertion. */
    private function tagDenseProse(): string
    {
        return "UAT evidence for task #24.\n"
            . "The test asserted the <title> element renders the task name.\n"
            . "The <meta charset> tag was also checked, then <div class=\"card\"> and </div>.\n"
            . "All assertions passed.\n";
    }

    private function assertAllowlisted(string $mime, string $message): void
    {
        $this->assertTrue(in_array($mime, TASK_BOARD_UPLOAD_MIMES, true), $message . ' (mime: ' . $mime . ')');
    }

    private function assertRefused(string $mime, string $message): void
    {
        $this->assertFalse(in_array($mime, TASK_BOARD_UPLOAD_MIMES, true), $message . ' (mime: ' . $mime . ')');
    }

    public function test_a_tag_dense_txt_evidence_uploads_as_text_plain(): void
    {
        // The premise on this libmagic: the prose alone sniffs text/html -
        // the exact refusal shape the report describes.
        $this->assertSame('text/html', $this->rawSniff($this->tagDenseProse()), 'The repro premise holds: the prose sniffs text/html.');
        $this->assertSame('text/plain', $this->mimeFor($this->tagDenseProse(), 'uat-evidence.txt'), 'A .txt naming HTML tokens uploads as text/plain (#82 AC1).');
        $this->assertSame('text/plain', $this->mimeFor($this->tagDenseProse(), 'uat-evidence.TXT'), 'The tie-break is case-insensitive on the extension.');
        $this->assertSame('text/plain', $this->mimeFor($this->tagDenseProse(), 'uat-evidence.md'), 'The .md evidence shape rides the same map entry.');
    }

    public function test_tag_dense_prose_that_sniffs_text_csv_falls_back_too(): void
    {
        // The denser shape sniffs text/csv - the fallback is scoped to the
        // whole text/* family, not to the text/html answer of the report.
        $content = str_repeat("The assertion names the <title> and </title> tokens, then <div> and <script> for coverage.\n", 12);
        $this->assertSame('text/csv', $this->rawSniff($content), 'The denser prose sniffs text/csv on this libmagic.');
        $this->assertSame('text/plain', $this->mimeFor($content, 'dense-evidence.txt'), 'The text/csv sniff falls back through the .txt extension too.');
        $this->assertSame('text/plain', $this->mimeFor("name,value\nalpha,1\nbeta,2\n", 'results.csv'), 'A genuine .csv evidence file uploads as text/plain (the same refusal class).');
    }

    public function test_a_real_html_file_stays_refused(): void
    {
        $html = "<!DOCTYPE html>\n<html><head><title>Evidence</title></head><body><p>x</p></body></html>\n";
        $mime = $this->mimeFor($html, 'page.html');
        $this->assertSame('text/html', $mime, 'The .html extension has no map entry - the sniffed type survives.');
        $this->assertRefused($mime, 'The caller\'s allowlist check refuses it (AC2).');
        $this->assertRefused($this->mimeFor($html, 'page.htm'), 'The .htm shape refuses identically.');
    }

    public function test_a_mislabeled_binary_never_falls_back(): void
    {
        // The fallback is gated on a text/* sniff: binary content renamed
        // .txt keeps its sniffed type and the allowlist refuses it.
        $binary = "\x7f\x45\x4c\x46\x02\x01\x01\x00" . str_repeat("\x00\x01\x02\x03", 64);
        $mime = $this->mimeFor($binary, 'payload.txt');
        $this->assertStringStartsWith('application/', $mime, 'A binary sniff is not a text/* answer.');
        $this->assertRefused($mime, 'The mislabeled binary is refused.');
    }

    public function test_an_unknown_extension_never_falls_back(): void
    {
        // The tie-break needs a KNOWN text extension: a tag-dense file with
        // an unmapped extension keeps the honest sniffed type.
        $mime = $this->mimeFor($this->tagDenseProse(), 'notes.foo');
        $this->assertSame('text/html', $mime);
        $this->assertRefused($mime, 'An unknown extension cannot smuggle the fallback.');
    }

    public function test_allowlisted_sniffs_pass_through_untouched(): void
    {
        $this->assertSame('text/plain', $this->mimeFor("The quick brown fox.\nSecond line of plain prose.\n", 'plain.txt'), 'A clean text/plain sniff returns unchanged.');
        // A real 1x1 PNG (the smallest valid image): the sniff is allowlisted,
        // the file rides exactly as before #82.
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
        $this->assertSame('image/png', $this->mimeFor((string)$png, 'pixel.png'), 'An allowlisted image sniff returns unchanged (AC3).');
    }

    public function test_the_patch_and_diff_behavior_survives_from_32(): void
    {
        $patch = "--- a/src/index.php\n+++ b/src/index.php\n@@ -1,3 +1,4 @@\n+line\n";
        $this->assertAllowlisted($this->mimeFor($patch, 'fix.patch'), 'A bare .patch still answers an allowlisted type (#32, AC3).');
        $this->assertAllowlisted($this->mimeFor($patch, 'fix.diff'), 'A bare .diff still answers an allowlisted type (#32, AC3).');
        // The map entry is the safety net for the libmagic databases that
        // sniff tag-dense patch prose as text/html: the extension re-declares
        // the subtype the #32 round allowlisted.
        $this->assertSame('text/x-patch', TASK_BOARD_UPLOAD_TEXT_EXTENSION_MIMES['patch'], 'The .patch extension re-declares the allowlisted subtype.');
        $this->assertSame('text/x-diff', TASK_BOARD_UPLOAD_TEXT_EXTENSION_MIMES['diff'], 'The .diff extension re-declares the allowlisted subtype.');
    }

    public function test_the_rule_is_stated_on_the_upload_form_hints(): void
    {
        // AC4: the sniff-vs-extension rule is stated on the upload form
        // hint(s) - pinned at source level (the #60-class precedent): the
        // tie-break sentence rides all three attachment hints and the chat
        // composer line, and every upload path calls the one helper.
        $index = (string)file_get_contents(dirname(__DIR__, 2) . '/index.php');
        $this->assertSame(3, substr_count($index, "the one tie-break: content that sniffs as a non-allowlisted text type"), 'All three attachment hints state the tie-break rule (AC4).');
        $this->assertStringContainsString('Plain text by sniffed content with the extension as tie-break (#82)', $index, 'The chat composer states the rule (AC4).');
        $this->assertSame(4, substr_count($index, 'tb_upload_mime($file['), 'All four upload paths resolve the MIME through the one helper.');
        $helpers = (string)file_get_contents(dirname(__DIR__, 2) . '/src/helpers.php');
        $this->assertStringContainsString('function tb_upload_mime(string $tmpName, string $originalName): string', $helpers, 'The rule lives in one source.');
    }
}
