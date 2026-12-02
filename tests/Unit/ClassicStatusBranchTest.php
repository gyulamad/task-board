<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #305: the scope-chain script's classic state is surface-split. The
 * #295 classic back-compat branch (nothing picked = parentless statuses
 * only) applied to EVERY surface, so the moment a workflow/department pick
 * re-ran the chain the task create/edit form hid parented statuses - and on
 * a board whose TODO is parented to a workflow (the live data shape) a
 * classic ticket in TODO became uncreatable, while the classic kanban still
 * rendered the TODO column. The branch now splits on the surface: the task
 * form's single-select status offers EVERY status when nothing is picked
 * (the classic board's own grammar; the #187 server guard accepts a classic
 * task holding any status), while the multi-select filters keep the
 * delivered #295 narrowing. No JS runner exists in the suite, so the pins
 * read the shipped script text (the #248/#295 precedent); the runtime
 * behavior was verified live with real gestures (the #305 report).
 */
final class ClassicStatusBranchTest extends TestCase
{
    private function chain(): string
    {
        return tb_scope_chain_script();
    }

    public function test_the_classic_state_offers_every_status_on_the_task_form(): void
    {
        self::assertStringContainsString(
            'return st.multiple ? !members.length : true;',
            $this->chain(),
            'the classic branch splits on the surface: the task form offers every status when nothing is picked'
        );
    }

    public function test_the_unsplit_classic_branch_is_gone(): void
    {
        // The bare branch also matched the DEPARTMENT branch's line
        // ('return !members.length || ...'), so the needle carries the
        // terminating semicolon: exactly the old final branch had it.
        self::assertStringNotContainsString(
            'return !members.length;',
            $this->chain(),
            'the unsplit classic branch hid parented statuses on the task form (the #305 defect)'
        );
    }
}
