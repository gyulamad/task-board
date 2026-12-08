<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\TestServer;

/**
 * Task #47: the save forms are plain full-reload POST round-trips, and a
 * request that never answers (the report's transient hosting stalls) left the
 * tab hung with no error surface - and a manual reload silently discarded
 * everything the user typed. The fix has two halves pinned here:
 *
 * - the client-side watchdog (tb_save_guard_assets(), the #2 asset pattern):
 *   the guarded forms carry the marker, the failure box and the shared engine
 *   that arms on submit, cancels on pagehide, drops the drag-reload curtain
 *   and reveals the failure naming what happened while the input stays in the
 *   form. A PHP E2E harness cannot fire a real browser timer, so the engine's
 *   behaviour is pinned at the source level (the same discipline the
 *   DragReloadContinuity pins use) - no dependence on the live transient.
 * - the no-brick retry contract: the CSRF token is session-scoped (not
 *   one-shot), so the immediate second submit - the report's third attempt -
 *   lands normally. Pinned here with real repeated POSTs on both surfaces.
 */
final class SaveGuardTest extends E2eTestCase
{
    public function test_both_save_surfaces_carry_the_guard_and_the_failure_box(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Guarded surfaces');

        $taskPage = $admin->taskPage($taskId)->body;
        // The Quick changes card: the reduced comment-only save is armed.
        $cardStart = (int)strpos($taskPage, 'id="quick-changes"');
        $cardEnd = (int)strpos($taskPage, '<h2 class="h5">Attachments</h2>');
        $card = substr($taskPage, $cardStart, $cardEnd - $cardStart);
        $this->assertTrue(str_contains($card, 'data-tb-save-guard'), 'The quick-changes form carries the save-guard marker.');
        $this->assertTrue(str_contains($card, 'data-tb-save-error'), 'The quick-changes form carries the hidden failure box.');
        $this->assertTrue(str_contains($card, 'data-tb-save-error hidden'), 'The failure box ships hidden - it appears only when a save fails.');

        // The New task form (the shared task form, create mode): same arming.
        $newPage = $admin->get('/?page=new')->body;
        $this->assertTrue(str_contains($newPage, 'id="task-form" data-tb-save-guard'), 'The task create form carries the save-guard marker.');
        $this->assertTrue(str_contains($newPage, 'data-tb-save-error'), 'The task create form carries the hidden failure box.');
    }

    public function test_the_shared_watchdog_engine_ships_once_per_page(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Watchdog engine');
        $taskPage = $admin->taskPage($taskId)->body;

        $this->assertSame(1, substr_count($taskPage, 'window.TBSaveGuard={'), 'The engine is defined exactly once on the page.');
        $this->assertTrue(str_contains($taskPage, 'arm:function(form)'), 'The engine exposes the arm API the drag-reload engine calls.');
        $this->assertTrue(str_contains($taskPage, "addEventListener('submit'"), 'The engine arms guarded forms on their submit.');
        $this->assertTrue(str_contains($taskPage, "addEventListener('pagehide'"), 'A save that lands cancels its watchdog on pagehide - no stale failure.');
        $this->assertTrue(str_contains($taskPage, "getElementById('tb-drag-reloader')"), 'A fired watchdog drops the drag-reload curtain - the hang never sticks.');
        $this->assertTrue(str_contains($taskPage, 'The save did not go through'), 'The failure message names what happened.');
        $this->assertTrue(str_contains($taskPage, 'Nothing was saved'), 'The failure message states the save did not land.');
        $this->assertTrue(str_contains($taskPage, 'your input is kept'), 'The failure message states the input stays in the form.');
        $this->assertTrue(str_contains($taskPage, 'Press the save button to retry'), 'The failure message names the retry.');
        $this->assertTrue(str_contains($taskPage, 'data-tb-save-timeout'), 'The timeout is per form configurable.');
        $this->assertTrue(str_contains($taskPage, 'defaultPrevented'), 'A canceled submit (a confirm() decline) never starts a watchdog.');

        // The drag-reload engine arms the guarded forms it submits itself:
        // the reduced quick-changes save performs a programmatic submit that
        // fires no submit event, so without this arm the watchdog could not
        // cover the exact form the report lost work on.
        $this->assertTrue(str_contains($taskPage, "window.TBSaveGuard&&form&&form.getAttribute&&form.getAttribute('data-tb-save-guard')!==null"), 'The drag-reload submit arms guarded forms before its programmatic submit.');
    }

    public function test_an_immediate_retry_of_the_quick_save_lands(): void
    {
        // The retry contract on the reduced card (#47): the same session, the
        // same token semantics, a retry lands - no brick, no CSRF
        // regeneration, zero silent losses. #96 RE-CUTS ONE LEG of this pin,
        // with the review leg's eyes on it: when the first submit ALREADY
        // LANDED, the identical second submit is not a retry any more - it is
        // byte for byte the serving-layer duplicate the #96 evidence caught
        // on #93 (one submit, two identical rows 23 s apart), and the #96
        // replay guard refuses it VISIBLY instead of writing the second row.
        // The contract's living leg is unchanged and pinned in the same test:
        // a retry after a save that never landed (a hung round-trip, a
        // validation refusal - the shape the report's "third attempt worked"
        // describes) lands and writes its row like any save.
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Quick retry');

        $first = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => 'First submit of the identical payload.',
        ]);
        $this->assertSame(302, $first->status, 'The first submit lands.');
        $this->adminSession()->get('/?page=task&id=' . $taskId); // the redirect's landing GET consumes the success flash

        $replay = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => 'First submit of the identical payload.',
        ]);
        $this->assertSame(200, $replay->status, 'The identical payload of a LANDED save is a replay (#96) - refused visibly, never a brick, never a silent loss.');
        $this->assertStringContainsString('refused as an idempotent replay', $replay->body, 'The refusal explains itself on the card.');
        $this->assertSame('1', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM comments WHERE task_id=$taskId")->fetchColumn(), 'One submit, one row (#96 AC1): the landed save is not written twice.');

        // The #47 leg that stays exactly as pinned: after a save that never
        // landed (the validation refusal below writes nothing at all), the
        // immediate identical retry lands and writes its comment.
        $failed = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => 'The retry after the never-landed attempt.',
            'status_id' => '999',
        ]);
        $this->assertSame(200, $failed->status, 'The invalid save is refused whole.');
        $this->assertSame('1', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM comments WHERE task_id=$taskId")->fetchColumn(), 'The refused attempt left no row behind.');

        $retry = $admin->post('/?page=task&id=' . $taskId, [
            'action' => 'quick_task_changes', 'id' => (string)$taskId,
            'body' => 'The retry after the never-landed attempt.',
        ]);
        $this->assertSame(302, $retry->status, 'The immediate retry after a never-landed attempt lands (#47) - no brick, no CSRF regeneration needed.');
        $this->assertSame('2', (string)TestServer::pdo()->query("SELECT COUNT(*) FROM comments WHERE task_id=$taskId")->fetchColumn(), 'The retry wrote its comment - nothing was silently dropped.');
    }

    public function test_an_immediate_retry_of_the_new_task_form_lands(): void
    {
        // The retry contract on the New task form: a second identical submit
        // (what the user does when the first seemed to hang) creates the task
        // normally instead of bricking on fresh state.
        $admin = $this->adminSession();
        $admin->get('/?page=new');
        $payload = [
            'action' => 'save_task', 'id' => '0',
            'title' => 'New task retry probe',
            'description' => 'The identical submit after a hung first attempt.',
            'status_id' => '1', 'parent_id' => '', 'assignees' => [],
        ];
        $first = $admin->post('/?page=new', $payload);
        $this->assertSame(302, $first->status, 'The first create lands.');
        $second = $admin->post('/?page=new', $payload);
        $this->assertSame(302, $second->status, 'The immediate retry lands - no brick.');
        $count = (int)TestServer::pdo()->query("SELECT COUNT(*) FROM tasks WHERE title='New task retry probe'")->fetchColumn();
        $this->assertSame(2, $count, 'Both submits created their task - the retry is a real, working save.');
    }
}
