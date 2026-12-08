<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Task #99 T12: the README documents the workflow automation - the finish
 * options + worker pools setup, the Finish card, the auto-assign/queue
 * behavior, the upgrade note (schema self-heal, no manual SQL) and the cron
 * note (the same ?page=cronjob call serves the queue and reports the
 * counters). The pins keep the docs honest: when the behavior moves, the
 * README section has to move with it.
 */
final class WorkflowAutomationReadmeTest extends TestCase
{
    private function readme(): string
    {
        $path = dirname(__DIR__, 2) . '/README.md';
        $this->assertFileExists($path, 'The project README exists.');
        return (string)file_get_contents($path);
    }

    public function test_the_readme_documents_the_workflow_automation(): void
    {
        $readme = $this->readme();
        $this->assertStringContainsString('## Workflow automation: finish options, auto-assign and the assign queue (#99)', $readme, 'The dedicated section exists.');
        // The admin setup surface (T3).
        $this->assertStringContainsString('Finish options', $readme, 'The finish options are documented.');
        $this->assertStringContainsString('Worker pool', $readme, 'The worker pool is documented.');
        // The finish card + backend (T7/T8).
        $this->assertStringContainsString('Finish card', $readme, 'The finish card flow is documented.');
        $this->assertStringContainsString('`Finished: <label>`', $readme, 'The history entry shape matches the backend.');
        $this->assertStringContainsString('`keep` / `unassign` / `creator` / `superior`', $readme, 'The assign modes match the engine\'s contract.');
        // The engine (T5) and the queue.
        $this->assertStringContainsString('least-loaded free worker', $readme, 'The pick rule matches the engine.');
        $this->assertStringContainsString('max active tasks', $readme, 'The per-user cap is documented.');
        $this->assertStringContainsString('assign queue', $readme, 'The queue is documented.');
        $this->assertStringContainsString('Queued for assignment', $readme, 'The queue announcement matches the engine\'s history row.');
        // The surfaces (T4/T10).
        $this->assertStringContainsString('My tasks', $readme, 'The My tasks link is documented.');
    }

    public function test_the_readme_documents_the_upgrade_and_cron_notes(): void
    {
        $readme = $this->readme();
        // The upgrade note: schema.sql + the first-request self-heal, no manual SQL.
        $this->assertStringContainsString('idempotent self-heal', $readme, 'The upgrade note documents the first-request migration.');
        $this->assertStringContainsString('`status_outcomes`', $readme, 'The new tables are named.');
        $this->assertStringContainsString('`users.max_active_tasks`', $readme, 'The new column is named.');
        $this->assertStringContainsString('no manual SQL', $readme, 'The upgrade needs no manual SQL.');
        // The cron note: the same ?page=cronjob call serves the queue.
        $this->assertStringContainsString('Assign queue: 1 assigned, 0 dropped, 2 waiting.', $readme, 'The cron output line matches T9\'s format.');
        $this->assertStringContainsString('serves the **assign queue** right after the reopen step', $readme, 'The cron note names the order: after the reopen step.');
    }
}
