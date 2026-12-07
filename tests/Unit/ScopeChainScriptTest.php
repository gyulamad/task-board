<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #295 (round 2): the scope-chain pair's fixed semantics, pinned at the
 * source because no JS runner exists in the suite (the #248-class precedent:
 * the pins read the shipped script text; the RUNTIME behavior was verified
 * live with real gestures in a real browser on the UAT repro, and the
 * round-2 report records that walk). The UAT on the shipped v1 found two
 * defects: (1) SEVERE - the department scope pick (a viewing aid, not even
 * named on the task form) ran the single-select fallback and silently reset
 * the task's real Workflow+Status, which a bare save then persisted; the fix
 * gates every value-mutating fallback on the WORKFLOW select being the
 * change's trigger, and a department-driven (or initial) pass only narrows
 * visibility while keeping the picked options enabled and selected - the
 * protectPicked semantics the multi-select filters already have. (2) HIGH -
 * the #270 rebuild re-rendered the filter card's workflow options without
 * their data-dept scope, so the chain disabled every option including the
 * picked department's own workflow; the extracted tb_workflow_rebuild_script()
 * re-attaches data-dept (department-less = '0', the tb_workflow_dept_attr
 * shape) and renders the full tagged list so the picked value survives and
 * the chain narrows instead.
 */
final class ScopeChainScriptTest extends TestCase
{
    private function chain(): string
    {
        return tb_scope_chain_script();
    }

    private function rebuild(): string
    {
        return tb_workflow_rebuild_script();
    }

    // --- Defect 1: the department pick must never mutate the real fields ---

    public function test_the_chain_passes_the_triggered_select_into_its_scans(): void
    {
        self::assertMatchesRegularExpression('/scan\(false, sel\)/', $this->chain(), 'the change listener names the select that fired');
        self::assertMatchesRegularExpression('/applyForm\(form, initial, trigger \|\| null\)/', $this->chain(), 'the scan forwards the trigger to the per-form pass');
    }

    public function test_the_workflow_fallback_fires_only_on_a_workflow_triggered_rescope(): void
    {
        self::assertMatchesRegularExpression('/var rescoping = !!\(wf && trigger === wf\);/', $this->chain(), 'the rescope gate is the workflow select itself');
        self::assertMatchesRegularExpression('/if \(!multiWf && rescoping\) \{\s*var wpicked[\s\S]*?wf\.value = \x27\x27;/s', $this->chain(), 'the falls-back-to-none reset lives inside the rescope gate');
        self::assertMatchesRegularExpression('/if \(!st\.multiple && rescoping\) \{[\s\S]*?st\.value = firstVisible;/s', $this->chain(), 'the jump-to-first-visible lives inside the rescope gate');
    }

    public function test_a_department_driven_pass_keeps_the_picked_options_enabled_and_selected(): void
    {
        self::assertMatchesRegularExpression('/\}, multiWf \|\| !rescoping\);/', $this->chain(), 'the workflow narrow protects the picked option unless the user re-scoped it');
        self::assertMatchesRegularExpression('/st\.multiple \|\| initial \|\| !rescoping\)/', $this->chain(), 'the status narrow protects the picked option unless the user re-scoped it');
    }

    // --- Defect 2: the rebuild keeps the scope attribute and the pick -------

    public function test_the_rebuild_attaches_the_scope_attribute_to_every_option(): void
    {
        self::assertStringContainsString("setAttribute('data-dept'", $this->rebuild(), 'each rebuilt workflow option carries data-dept again');
        self::assertMatchesRegularExpression("/\(all\[i\]\.department_id===null\|\|all\[i\]\.department_id===undefined\)\?'0':String\(all\[i\]\.department_id\)/", $this->rebuild(), 'department-less workflows carry data-dept="0" - the tb_workflow_dept_attr shape the chain narrows by');
    }

    public function test_the_rebuild_renders_the_full_list_so_the_picked_workflow_survives(): void
    {
        self::assertStringNotContainsString('allowed(', $this->rebuild(), 'no client-side exclusion drops options before the chain can protect a picked one');
        // #50 re-cut: the rebuild is shape-aware - it collects the picked
        // values first and re-marks every surviving option (a multi select
        // keeps EVERY pick, a single select its one pick or falls back to
        // the empty value). The placeholder option stays single-select only.
        self::assertMatchesRegularExpression('/var prev=\[\];[\s\S]*?if\(prev\.indexOf\(wf\.options\[j\]\.value\)>=0\)wf\.options\[j\]\.selected=true;/', $this->rebuild(), 'the picked values are collected before the rebuild and re-marked after');
        self::assertStringContainsString("if(!prev.length&&!wf.multiple)wf.value='';", $this->rebuild(), 'a single select falls back to the empty value when the pick did not survive');
        self::assertMatchesRegularExpression('/if\(!wf\.multiple\)\{[\s\S]*All workflows[\s\S]*\}/', $this->rebuild(), 'the placeholder option is kept for the single select only (a multi has no All workflows pick)');
    }
}
