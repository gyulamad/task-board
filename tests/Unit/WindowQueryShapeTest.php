<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Regression pin (staging incident 2026-12-09): the #142 task-page windows
 * (comment list at ?page=task&id=N, history list at ?page=task_history&task=N)
 * shipped their LIMIT/OFFSET as prepared-statement placeholders
 * ("LIMIT ? OFFSET ?" with the values bound through execute()). SQLite - the
 * rig every gate runs on - coerces the bound strings and answers fine, but
 * MySQL refuses a bound LIMIT/OFFSET, so on the deployed MySQL instance every
 * task page and the per-ticket history page died with a blank HTTP 500 while
 * every other page kept working.
 *
 * The house rule the rest of the codebase already follows (the #57 CRUD list
 * engine, src/crud.php) is: window numbers are clamped PHP integers and ride
 * INSIDE the SQL text as (int)-cast concatenation; only the real row filters
 * stay placeholders. This pin forbids the placeholder-bound window shape in
 * every query-bearing source file, and pins the exact healed shape of the two
 * #142 window queries so a refactor cannot quietly reintroduce the poison.
 */
final class WindowQueryShapeTest extends TestCase
{
    /** @return array<string,string> relative path => source */
    private function sources(): array
    {
        $files = ['index.php', 'src/helpers.php', 'src/crud.php'];
        $out = [];
        foreach ($files as $f) {
            $path = dirname(__DIR__, 2) . '/' . $f;
            $this->assertFileExists($path, 'query-bearing source missing: ' . $f);
            $out[$f] = (string)file_get_contents($path);
        }
        return $out;
    }

    public function test_no_window_number_ever_rides_a_placeholder(): void
    {
        foreach ($this->sources() as $file => $src) {
            $this->assertSame(
                [],
                $this->limitOffsetPlaceholders($src),
                "$file binds a LIMIT/OFFSET through a placeholder - that shape fatals on MySQL "
                . '(the 2026-12-09 staging 500). Inline the clamped int like src/crud.php does.'
            );
        }
    }

    public function test_the_task_page_comment_window_queries_the_healed_shape(): void
    {
        $src = $this->sources()['index.php'];
        // the comment window: ints inline, only the task filter stays a placeholder
        $this->assertStringContainsString(
            "FROM comments c LEFT JOIN users u ON u.id=c.user_id WHERE c.task_id=? "
            . "ORDER BY c.created_at, c.id LIMIT ' . (int)\$tbCommentsWin['limit'] . ' OFFSET ' . (int)\$tbCommentsWin['offset']",
            $src,
            'the task page comment window must inline its clamped window ints (MySQL-safe shape)'
        );
    }

    public function test_the_history_window_queries_the_healed_shape(): void
    {
        $src = $this->sources()['index.php'];
        $this->assertStringContainsString(
            "FROM task_history h LEFT JOIN users u ON u.id=h.user_id WHERE h.task_id=? "
            . "ORDER BY h.created_at DESC, h.id DESC LIMIT ' . (int)\$tbHistWin['limit'] . ' OFFSET ' . (int)\$tbHistWin['offset']",
            $src,
            'the per-ticket history window must inline its clamped window ints (MySQL-safe shape)'
        );
    }

    public function test_both_window_consumers_bind_only_their_row_filter(): void
    {
        $src = $this->sources()['index.php'];
        // execute() argument lists of the two healed queries carry exactly the row filter
        $this->assertStringContainsString(
            ". (int)\$tbHistWin['offset']); \$s->execute([\$tbHistTask]);",
            $src,
            'the history window query binds only its task filter'
        );
        $this->assertStringContainsString(
            ". (int)\$tbCommentsWin['offset']);\$s->execute([\$id]);",
            $src,
            'the comment window query binds only its task filter'
        );
    }

    /** Every LIMIT/OFFSET that carries a prepared-statement placeholder. */
    private function limitOffsetPlaceholders(string $src): array
    {
        preg_match_all("/LIMIT\s+[?:[a-z_]+]|OFFSET\s+[?:[a-z_]+]/i", $src, $m);
        return $m[0] ?? [];
    }
}
