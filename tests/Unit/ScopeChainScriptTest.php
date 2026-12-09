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

    // --- #143: the chain reads back from the picks ---------------------------
    // The reverse derivation runs on the pick that carries it AND on the
    // load pass (clone/URL prefill shows the synced scope without user
    // input, AC5); the STATUS scope select is a wired trigger (AC2) - the
    // shipped-text pin style is the #295 round-2 precedent (no JS runner;
    // the runtime walk rides the UAT).

    public function test_a_workflow_pick_moves_the_unnamed_department_viewing_aid(): void
    {
        self::assertMatchesRegularExpression('/if \(wf && !wf\.multiple && dept && !dept\.name && \(initial \|\| trigger === wf\)\) \{[\s\S]*?if \(wdept && dept\.querySelector\(\'option\[value="\' \+ wdept \+ \'"\]\'\) && dept\.value !== wdept\) dept\.value = wdept;/s', $this->chain(), 'a workflow pick (or the load pass) moves the department viewing aid to the workflow\'s own department - guarded on the value existing among the aid\'s options');
        self::assertMatchesRegularExpression("/var wdept = \(wopt && wopt\.value\) \? \(wopt\.getAttribute\('data-dept'\) \|\| ''\) : '';/", $this->chain(), 'the department rides the option\'s data-dept, empty for the parentless bucket and the cleared pick');
    }

    public function test_a_named_department_select_is_never_overridden(): void
    {
        self::assertMatchesRegularExpression('/dept && !dept\.name/', $this->chain(), 'the derivation guard is the unnamed attribute - the messenger account\'s named department pick never moves');
    }

    public function test_a_status_pick_with_no_workflow_derives_the_single_owner_and_the_department_follows(): void
    {
        self::assertMatchesRegularExpression('/if \(st && !st\.multiple && wf && !wf\.multiple && !wf\.value && \(initial \|\| trigger === st\)\) \{[\s\S]*?if \(marked && owners\.length === 1\) \{\s*wf\.value = owners\[0\];/s', $this->chain(), 'a status pick (or the load pass) with no workflow chosen derives the workflow from the status\'s single owner');
        self::assertMatchesRegularExpression("/var owners = \(\(sopt && sopt\.value\) \? \(sopt\.getAttribute\('data-wf'\) \|\| ''\) : ''\)\.split\(' '\)\.filter\(Boolean\);/", $this->chain(), 'the owners come from the status option\'s data-wf membership');
        self::assertMatchesRegularExpression('/var dopt = wf\.querySelector\(\'option\[value="\' \+ owners\[0\] \+ \'"\]\'\);[\s\S]*?if \(ddept && dept\.querySelector\(\'option\[value="\' \+ ddept \+ \'"\]\'\) && dept\.value !== ddept\) dept\.value = ddept;/s', $this->chain(), 'the derived workflow drives the department on the SAME pass (the Department follows) - guarded on the value existing among the aid\'s options');
    }

    public function test_an_explicit_workflow_pick_is_never_replaced_by_the_status_derivation(): void
    {
        self::assertMatchesRegularExpression('/&& !wf\.value && \(initial \|\| trigger === st\)/', $this->chain(), 'the status derivation fires only on an EMPTY workflow pick');
    }

    public function test_the_status_scope_select_is_a_wired_change_trigger(): void
    {
        self::assertMatchesRegularExpression('/querySelectorAll\(\'\[data-tb-scope="department"\],\[data-tb-scope="workflow"\],\[data-tb-scope="status"\]\'\)/', $this->chain(), 'bind() wires the status scope select too - a status pick fires the scan pass (AC2, the v1 left it unwired and the derivation dead)');
    }

    public function test_the_load_pass_applies_the_reverse_derivation(): void
    {
        self::assertMatchesRegularExpression('/function bind\(\)\s*\{\s*scan\(true, null\);/', $this->chain(), 'the load pass runs the per-form passes with initial=true before any change event');
        self::assertMatchesRegularExpression('/var marked = initial \? !!\(sopt && sopt\.hasAttribute\(\'selected\'\)\) : !!\(sopt && sopt\.value\);/', $this->chain(), 'a load pass derives from the explicitly marked (server-rendered selected) status only - never the browser\'s silent first-option default on a fresh form');
        self::assertMatchesRegularExpression('/&& \(initial \|\| trigger === wf\)/', $this->chain(), 'the workflow->department sync composes with the load pass (clone/URL prefill shows the synced department, AC5)');
    }

    public function test_the_department_write_fires_only_for_a_value_the_aid_carries(): void
    {
        // Mad's #143 review finding (16:13): the reverse sync could assign
        // the aid a value it does not carry and the select rendered BLANK
        // (selectedIndex -1) - demonstrated with a workflow option carrying
        // data-dept="0" (the tb_workflow_dept_attr fallback shape for a
        // department-less workflow), and the same unguarded write sits in
        // the status-derivation branch. The write is now guarded on BOTH
        // branches: the value must be non-empty (an absent data-dept yields
        // '' and leaves the pick untouched) and must EXIST among the aid's
        // options (a data-dept="0" with no matching option stays untouched).
        self::assertMatchesRegularExpression('/if \(wdept && dept\.querySelector\(\'option\[value="\' \+ wdept \+ \'"\]\'\) && dept\.value !== wdept\) dept\.value = wdept;/', $this->chain(), 'the workflow branch writes only a non-empty value the aid carries - data-dept="0" with no matching option and an absent data-dept both stay untouched (AC1 clause 2)');
        self::assertMatchesRegularExpression('/if \(ddept && dept\.querySelector\(\'option\[value="\' \+ ddept \+ \'"\]\'\) && dept\.value !== ddept\) dept\.value = ddept;/', $this->chain(), 'the status-derivation branch carries the same option-exists guard - the two shapes stay untouched there too');
        self::assertStringNotContainsString('if (dept.value !== wdept) dept.value = wdept;', $this->chain(), 'the unguarded blind write is gone from the workflow branch');
        self::assertStringNotContainsString('if (dept.value !== ddept) dept.value = ddept;', $this->chain(), 'the unguarded blind write is gone from the status-derivation branch');
    }
}
