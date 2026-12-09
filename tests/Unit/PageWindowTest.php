<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #142: the shared pagination window math (tb_paged_window) behind the
 * task page's comment pager and the per-ticket history list. The rule both
 * consumers share: a fixed page size, a request without ?p lands on the
 * NEWEST entries (the last page for the oldest-first comments, page 1 for
 * the newest-first history), and every junk request clamps into [1, pages]
 * instead of erroring - the same clamping the other lists answer with.
 */
final class PageWindowTest extends TestCase
{
    public function test_a_request_without_a_page_lands_on_the_latest_comments_page(): void
    {
        // 25 comments at 20 per page: the default is page 2 - the newest 5.
        $w = tb_paged_window(25, 20, null);
        $this->assertSame(['page' => 2, 'pages' => 2, 'offset' => 20, 'limit' => 20], $w);
    }

    public function test_an_exact_multiple_ends_on_the_last_page_without_an_empty_tail(): void
    {
        $w = tb_paged_window(40, 20, null);
        $this->assertSame(2, $w['page']);
        $this->assertSame(2, $w['pages']);
        $this->assertSame(20, $w['offset']);
    }

    public function test_a_page_beyond_the_end_clamps_to_the_last_page(): void
    {
        $w = tb_paged_window(25, 20, 99);
        $this->assertSame(2, $w['page']);
        $this->assertSame(20, $w['offset']);
    }

    public function test_zero_and_negative_pages_clamp_to_the_first_page(): void
    {
        $this->assertSame(1, tb_paged_window(25, 20, 0)['page']);
        $this->assertSame(1, tb_paged_window(25, 20, -3)['page']);
        $this->assertSame(0, tb_paged_window(25, 20, 1)['offset']);
    }

    public function test_an_empty_list_is_one_empty_page(): void
    {
        $w = tb_paged_window(0, 20, null);
        $this->assertSame(['page' => 1, 'pages' => 1, 'offset' => 0, 'limit' => 20], $w);
    }

    public function test_a_newest_first_list_defaults_to_page_one(): void
    {
        // The history list leads with its newest entry, so the default
        // landing page is the first one (the latestDefault=false mode).
        $w = tb_paged_window(25, 20, null, false);
        $this->assertSame(['page' => 1, 'pages' => 2, 'offset' => 0, 'limit' => 20], $w);
        // An explicit ?p still works the same way there.
        $this->assertSame(2, tb_paged_window(25, 20, 2, false)['page']);
    }

    public function test_a_non_positive_page_size_is_corrected_to_one(): void
    {
        $w = tb_paged_window(5, 0, 2);
        $this->assertSame(['page' => 2, 'pages' => 5, 'offset' => 1, 'limit' => 1], $w);
    }
}
