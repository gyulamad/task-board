<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;

/**
 * Task #275: the preloader.
 *
 * The pages and their form posts are slow enough that a click can feel like nothing
 * happened, so every page the board renders carries one wait overlay (#tb-preloader)
 * that answers the wait: it shows when a form is submitted (every form, the ones the
 * page scripts render later included - submit bubbles), when a same-origin link is
 * clicked (after a grace period, so a fast page never flashes it) and stays up across
 * the navigation until the next page replaces the document - which is what covers a
 * slow page load too. While it is up a second submit is refused (the double-clicked
 * button must not create a second comment or task), a cancelled submit (validation, a
 * declined confirm()) never lights it, a navigation that never arrives re-arms the
 * board through a watchdog, and a back/forward restore hides it again (pageshow).
 *
 * The tests pin the contract on the rendered pages, the way the suite pins every
 * front-end feature (there is no JS runner here): the overlay markup on GUEST pages
 * (the login form is the slowest form a visitor meets) and on signed-in pages, the
 * wiring's behavioural lines (the guard, the grace, the watchdog, the pageshow hide,
 * the download/same-origin skip rules), the requestSubmit-with-fallback idiom on the
 * three select toggles that used to bypass the submit event with form.submit(), and
 * the download attribute on the attachment links that must never light the overlay
 * (a download keeps the page where it is - an overlay there would sit until the
 * watchdog). Without JS nothing shows: the overlay markup is hidden by default.
 */
final class PreloaderTest extends E2eTestCase
{
    /** Asserts the overlay markup and the whole wiring contract on one rendered page. */
    private function assertOverlayContract(AppSession $session, string $path, string $what): void
    {
        $page = $session->get($path);
        $this->assertSame(200, $page->status, $what . ' must answer 200.');

        // The overlay itself: present, hidden until something starts loading, and a
        // polite live region (a screen reader announces "Loading...", not the layout).
        $this->assertTrue($page->contains('<div id="tb-preloader" hidden role="status" aria-live="polite">'), $what . ' must render the preloader overlay, hidden by default.');
        $this->assertSame(1, substr_count($page->body, 'id="tb-preloader"'), 'Exactly one preloader overlay per page.');
        $this->assertTrue($page->contains('tb-preloader-spin'), $what . ' must carry the overlay\'s page-scoped style.');

        // The wiring: the submit listener (bubble phase, so a cancelled submit is seen),
        // the instant double-submit guard, the link-click listener with the grace period,
        // the download/same-origin skip rules, the watchdog and the pageshow hide.
        $this->assertTrue($page->contains("document.addEventListener('submit'"), $what . ' must listen for form submits on the document.');
        $this->assertTrue($page->contains('if (shown) { e.preventDefault(); return; }'), $what . ' must refuse a second submit while the overlay is up.');
        $this->assertTrue($page->contains('if (e.defaultPrevented) return;'), $what . ' must stay hidden when a handler cancels the submit.');
        $this->assertTrue($page->contains("document.addEventListener('click'"), $what . ' must listen for link clicks on the document.');
        $this->assertTrue($page->contains('GRACE_MS = 150'), $what . ' must grace a fast page so it never flashes the overlay.');
        $this->assertTrue($page->contains('WATCHDOG_MS = 8000'), $what . ' must re-arm the board when a navigation never arrives.');
        $this->assertTrue($page->contains("a.hasAttribute('download')"), $what . ' must leave download links alone.');
        $this->assertTrue($page->contains('u.origin !== window.location.origin'), $what . ' must leave other origins alone.');
        $this->assertTrue($page->contains("window.addEventListener('pageshow', hide)"), $what . ' must hide again when the browser restores the document.');
    }

    public function test_the_login_page_renders_the_preloader_for_guests(): void
    {
        // The login form is a guest's slowest form submit: the overlay must be there
        // before any account exists, not only for signed-in users. The badge poller and
        // the replay script are signed-in-only machinery; the preloader is the one
        // script that must be there for guests too.
        $this->assertOverlayContract($this->session, '/?page=login', 'The login page');
    }

    public function test_signed_in_pages_render_the_preloader(): void
    {
        $admin = $this->adminSession();
        $this->assertOverlayContract($admin, '/?page=tasks', 'The task list');
        $this->assertOverlayContract($admin, '/?page=kanban', 'The kanban board');
    }

    public function test_the_three_select_toggles_submit_through_the_submit_event(): void
    {
        $admin = $this->adminSession();

        // The theme switcher is on every signed-in page; the notification flag toggle
        // lives on the notifications page and the view-as select on the messages page.
        // All three used to call form.submit() - which bypasses the submit event and so
        // bypassed the preloader - and now use requestSubmit() with the same fallback the
        // board's other scripts use (#275).
        $tasks = $admin->get('/?page=tasks');
        $this->assertSame(200, $tasks->status);
        $this->assertSame(1, substr_count($tasks->body, 'this.form.requestSubmit?this.form.requestSubmit():this.form.submit()'), 'The theme switcher must submit through the submit event.');

        $notifications = $admin->get('/?page=notifications');
        $this->assertSame(200, $notifications->status);
        $this->assertSame(2, substr_count($notifications->body, 'this.form.requestSubmit?this.form.requestSubmit():this.form.submit()'), 'The theme switcher and the notification flag toggle must submit through the submit event.');

        $messages = $admin->get('/?page=messages');
        $this->assertSame(200, $messages->status);
        $this->assertSame(2, substr_count($messages->body, 'this.form.requestSubmit?this.form.requestSubmit():this.form.submit()'), 'The theme switcher and the view-as select must submit through the submit event.');
    }

    public function test_task_and_knowhow_attachment_links_are_download_links(): void
    {
        $admin = $this->adminSession();
        $file = tempnam(sys_get_temp_dir(), 'preloader-');
        file_put_contents($file, 'the preloader must not light for downloads');

        // A task attachment: uploaded through the real task flow, then the anchor on the
        // task page must carry the download attribute - the browser keeps the page where
        // it is, so there is no navigation and the preloader must never light for it.
        $taskId = $admin->createTask('Attachment preloader pin');
        $upload = $admin->upload('/?page=task&id=' . $taskId, [
            'action' => 'upload',
            'task_id' => (string)$taskId,
        ], 'file', $file, 'preloader-pin.txt', 'text/plain');
        $this->assertSame(302, $upload->status, 'The attachment must upload for the pin.');

        $taskPage = $admin->taskPage($taskId);
        $this->assertSame(1, preg_match('/<a href="\?page=download&id=(\d+)" download>/', $taskPage->body, $dl), 'The task attachment link must carry the download attribute.');
        $this->assertNotEmpty($dl, 'The task attachment link must carry the download attribute.');
        $this->assertSame(200, $admin->get('/?page=download&id=' . $dl[1])->status, 'The pinned download route still answers.');

        // A know-how attachment: the same contract on the second download surface.
        // (The message bubbles' attachment links already carried the attribute, so the
        // third download surface needed no change - see src/helpers.php.)
        $docSave = $admin->post('/?page=document_new', [
            'action' => 'doc_save',
            'title' => 'Preloader know-how pin',
            'content' => 'the know-how download link must not light the preloader',
        ]);
        $this->assertSame(302, $docSave->status);
        $docs = $admin->get('/?page=documents');
        $this->assertSame(1, preg_match('/page=document&id=(\d+)/', $docs->body, $dm), 'The know-how must be created for the pin.');
        $docId = (int)$dm[1];

        $docUpload = $admin->upload('/?page=document&id=' . $docId, [
            'action' => 'doc_upload',
            'document_id' => (string)$docId,
        ], 'file', $file, 'preloader-doc-pin.txt', 'text/plain');
        $this->assertSame(302, $docUpload->status, 'The know-how attachment must upload for the pin.');

        $docPage = $admin->get('/?page=document&id=' . $docId);
        $this->assertSame(1, preg_match('/<a href="\?page=doc_download&id=(\d+)" download>/', $docPage->body), 'The know-how attachment link must carry the download attribute.');

        unlink($file);
    }
}
