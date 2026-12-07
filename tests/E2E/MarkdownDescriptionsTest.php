<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\AppSession;
use TaskBoard\Tests\Support\TestServer;

/** Task #291: markdown descriptions.
 *
 * Every entity that carries a description field (tasks, projects, workflows,
 * departments, templates and the know-how documents) renders that field as
 * formatted markdown on its view pages, and every create/edit form upgrades
 * the description textarea with ONE shared markdown toolbar/preview editor.
 * The renderer is deliberately conservative - the raw text is h()-escaped
 * BEFORE Parsedown sees it, Parsedown's safe mode stays on, and every
 * rendered href/src passes a scheme whitelist - because descriptions render
 * on pages shared by every viewer. The editor keeps the #237 contract: the
 * page neither opens a native popup nor moves the focus anywhere, and the
 * form always posts the raw markdown (the plain textarea is the fallback).
 */
final class MarkdownDescriptionsTest extends E2eTestCase
{
    /** Creates the fixture department once and returns its id (#51: every workflow needs one). */
    private function fixtureDepartment(AppSession $session): int
    {
        $existing = TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'")->fetchColumn();
        if ($existing !== false) return (int)$existing;
        $session->get('/?page=department_new');
        $session->post('/?page=department_new', [
            'action' => 'save_department', 'id' => '0', 'name' => 'Fixture dept', 'description' => 'Fixture department.',
        ]);
        $row = TestServer::pdo()->query("SELECT id FROM departments WHERE name='Fixture dept'");
        $id = $row->fetchColumn();
        $this->assertNotFalse($id, 'The fixture department should have been stored.');
        return (int)$id;
    }

    private const MARKED = 'https://cdn.jsdelivr.net/npm/marked@12.0.2/lib/marked.umd.min.js';

    public function test_the_task_description_renders_markdown_and_stays_escaped(): void
    {
        $admin = $this->adminSession();
        $id = $admin->createTask('Markdown task', [
            'description' => "Plain **bold** and *italic* with <b>raw</b> markup.\n\n## A heading\n\n- one\n- two",
        ]);

        $page = $admin->taskPage($id);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('<strong>bold</strong>'), 'emphasis renders as markdown');
        $this->assertTrue($page->contains('<em>italic</em>'), 'italics render as markdown');
        $this->assertTrue($page->contains('<h2>A heading</h2>'), 'block markdown renders');
        $this->assertTrue($page->contains('<li>one</li>'), 'lists render as markdown');
        $this->assertTrue($page->contains('&lt;b&gt;raw&lt;/b&gt;'), 'raw HTML in the description stays escaped text');
        $this->assertFalse(str_contains($page->body, '<b>raw'), 'no raw HTML from a description ever reaches the page');
    }

    public function test_the_task_description_reference_links_compose_with_markdown(): void
    {
        $admin = $this->adminSession();
        $other = $admin->createTask('Rich text target');
        $id = $admin->createTask('Rich text task', [
            'description' => 'Follows #' . $other . ' with **emphasis** and [anchor](#' . $other . ')',
        ]);

        $page = $admin->taskPage($id);
        // The #280 mention link markup is unchanged - the same anchor the
        // plain comment renderer emits - now inside the markdown paragraph.
        $this->assertTrue(
            $page->contains('<a class="fw-semibold text-decoration-none" href="?page=task&id=' . $other . '" title="Rich text target">#' . $other . '</a>'),
            'the description reference still renders as its mention link under markdown'
        );
        $this->assertTrue($page->contains('<strong>emphasis</strong>'), 'markdown emphasis composes around the mention link');
        // A markdown link whose URL happens to look like a reference stays a
        // markdown link - the mention rewrite never touches a tag attribute.
        $this->assertTrue($page->contains('href="#' . $other . '"'), 'the markdown anchor link keeps its URL');
        $this->assertTrue(
            $page->contains('<a href="#' . $other . '">anchor</a>'),
            'the anchor label renders as the link text, not as a mention'
        );
    }

    public function test_script_urls_are_neutralized_on_every_description_surface(): void
    {
        $admin = $this->adminSession();
        $taskId = $admin->createTask('Scheme task', [
            'description' => '[x](javascript:alert(1)) [y](https://safe.example) ![i](data:image/svg+xml,evil)',
        ]);
        $task = $admin->taskPage($taskId);
        $this->assertTrue($task->contains('href="#"'), 'the javascript: link collapses to a plain anchor');
        $this->assertTrue($task->contains('src="#"'), 'the data: image collapses too');
        $this->assertTrue($task->contains('href="https://safe.example"'), 'safe schemes pass untouched');
        $this->assertFalse(str_contains($task->body, 'javascript:'), 'no script scheme survives anywhere in the task page');
        $this->assertFalse(str_contains($task->body, 'data:image'), 'no data scheme survives either');

        $project = $admin->post('/?page=project_new', [
            'action' => 'save_project', 'id' => '0', 'name' => 'Scheme project',
            'description' => '[x](javascript:alert(1))', 'status_id' => '1', 'assignees' => [],
        ]);
        $this->assertSame(302, $project->status);
        $projectId = (int)TestServer::pdo()->query("SELECT id FROM projects WHERE name='Scheme project'")->fetchColumn();
        $projectPage = $admin->get('/?page=project&id=' . $projectId);
        $this->assertTrue($projectPage->contains('href="#"'), 'the project description renders through the same scheme whitelist');

        $doc = $admin->post('/?page=document_new', [
            'action' => 'doc_save', 'title' => 'Scheme know-how', 'content' => '[x](javascript:alert(1))',
        ]);
        $this->assertSame(302, $doc->status);
        $docId = (int)TestServer::pdo()->query("SELECT id FROM documents WHERE title='Scheme know-how'")->fetchColumn();
        $docPage = $admin->get('/?page=document&id=' . $docId);
        $this->assertTrue($docPage->contains('href="#"'), 'the know-how content renders through the same scheme whitelist');
    }

    public function test_the_project_description_renders_markdown(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=project_new', [
            'action' => 'save_project', 'id' => '0', 'name' => 'Markdown project',
            'description' => "## About\n\nA **shiny** new project", 'status_id' => '1', 'assignees' => [],
        ]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM projects WHERE name='Markdown project'")->fetchColumn();

        $page = $admin->get('/?page=project&id=' . $id);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->contains('<h2>About</h2>'), 'the project description renders block markdown');
        $this->assertTrue($page->contains('<strong>shiny</strong>'), 'the project description renders inline markdown');
    }

    public function test_the_knowhow_content_renders_markdown_and_keeps_line_breaks(): void
    {
        $admin = $this->adminSession();
        $admin->post('/?page=document_new', [
            'action' => 'doc_save', 'title' => 'Markdown know-how',
            'content' => "Step 1: announce.\nStep 2: reboot.\n\n**Bold intro** and <img src=x onerror=alert(1)>",
        ]);
        $id = (int)TestServer::pdo()->query("SELECT id FROM documents WHERE title='Markdown know-how'")->fetchColumn();

        $page = $admin->get('/?page=document&id=' . $id);
        $this->assertSame(200, $page->status);
        // The soft line break stays in the source (Parsedown keeps it) and
        // the prewrap wrapper keeps it visible - the "line breaks are kept"
        // contract the know-hows shipped under stays true.
        $this->assertTrue($page->contains("Step 1: announce.\nStep 2: reboot."), 'line breaks in the know-how content survive the markdown render');
        $this->assertTrue($page->contains('<strong>Bold intro</strong>'), 'the know-how content renders markdown');
        $this->assertFalse(str_contains($page->body, '<img src=x'), 'raw HTML in the know-how content stays escaped');
    }

    public function test_the_editor_is_wired_on_every_description_textarea(): void
    {
        $admin = $this->adminSession();

        // The task create form carries the marker on the SAME textarea that
        // carries the mention marker (one engine does not replace the other).
        $form = $admin->get('/?page=new')->body;
        $this->assertTrue(str_contains($form, 'name="description" rows="5" data-tb-mention data-tb-markdown'), 'the task description textarea carries both markers');
        $this->assertTrue(str_contains($form, 'tb-md-toolbar'), 'the shared toolbar rides the task form');
        $this->assertTrue(str_contains($form, self::MARKED), 'the preview renderer is the pinned marked CDN build');

        foreach ([
            'project_new' => 'name="description" rows="5" data-tb-markdown',
            'template_new' => 'name="description" rows="6" data-tb-markdown',
            'workflow_new' => 'name="description" id="workflow-desc" rows="3" data-tb-markdown',
            'department_new' => 'name="description" id="department-desc" rows="3" data-tb-markdown',
            'document_new' => 'name="content" id="document-content" rows="14" placeholder="The process, rule or know-how..." data-tb-markdown',
        ] as $route => $needle) {
            $body = $admin->get('/?page=' . $route)->body;
            $this->assertTrue(str_contains($body, $needle), 'the ' . $route . ' description textarea carries the markdown marker');
            $this->assertTrue(str_contains($body, 'tb-md-toolbar'), 'the ' . $route . ' form carries the shared toolbar');
        }

        // The #237 contract extends to the new editor: the page never moves
        // the focus anywhere and never opens a native popup.
        $this->assertFalse(str_contains($form, '.focus('), 'the editor script never moves the focus (the #237 contract)');
        $this->assertFalse(str_contains($form, 'showPicker'), 'the editor opens no native popup either');
        $this->assertTrue(str_contains($form, "e.preventDefault(); }"), 'the toolbar buttons take the press on mousedown with the default prevented - the caret stays in the textarea');
        $this->assertTrue(str_contains($form, 'data-tb-md-ready'), 'the builder is idempotent against double wiring');
        $this->assertTrue(str_contains($form, 'out.textContent=ta.value'), 'without the CDN the preview falls back to the raw markdown as plain text');
        $this->assertTrue(str_contains($form, 'window.marked.parse(ta.value)'), 'the preview renders the CURRENT textarea value');
    }

    public function test_the_editor_assets_ride_no_page_without_a_markdown_textarea(): void
    {
        $admin = $this->adminSession();
        $admin->createTask('Asset scope task');

        $list = $admin->get('/?page=tasks')->body;
        $this->assertTrue(str_contains($list, 'bootstrap.bundle.min.js'), 'the list page still ships its normal scripts');
        $this->assertFalse(str_contains($list, 'tb-md-toolbar'), 'no toolbar on a page without a markdown textarea');
        $this->assertFalse(str_contains($list, 'marked@12.0.2'), 'the preview CDN loads only where an editor exists');

        $view = $admin->taskPage((int)TestServer::pdo()->query("SELECT id FROM tasks WHERE title='Asset scope task'")->fetchColumn())->body;
        $this->assertFalse(str_contains($view, 'tb-md-toolbar'), 'the task VIEW page carries no editor either - the view is the sanitized server render');
    }

    public function test_the_list_previews_render_inline_markdown_without_block_markup(): void
    {
        $admin = $this->adminSession();
        $desc = '**Bold start** of a note, then # Block heading';
        $admin->post('/?page=template_new', ['action' => 'save_template', 'id' => '0', 'type' => 'task', 'name' => 'Markdown template', 'description' => $desc]);
        $admin->post('/?page=workflow_new', ['action' => 'save_workflow', 'id' => '0', 'name' => 'Markdown workflow', 'description' => $desc, 'department_id' => (string)$this->fixtureDepartment($admin)]);
        $admin->post('/?page=department_new', ['action' => 'save_department', 'id' => '0', 'name' => 'Markdown department', 'description' => $desc]);

        foreach (['templates' => 'Markdown template', 'workflows' => 'Markdown workflow', 'departments' => 'Markdown department'] as $route => $needle) {
            $list = $admin->get('/?page=' . $route)->body;
            $this->assertTrue(str_contains($list, $needle), 'the ' . $route . ' row is on the list');
            $this->assertTrue(str_contains($list, '<strong>Bold start</strong>'), 'the ' . $route . ' preview renders inline markdown');
            $this->assertTrue(str_contains($list, '# Block heading'), 'the ' . $route . ' preview keeps block syntax as literal text - no block element breaks the row');
            $this->assertFalse(str_contains($list, '<h1>Block heading'), 'the ' . $route . ' preview never renders a block heading');
        }
    }

    public function test_the_stored_description_stays_raw_markdown_and_references_still_apply(): void
    {
        $admin = $this->adminSession();
        $other = $admin->createTask('Raw markdown target');
        $admin->get('/?page=new');
        $response = $admin->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => 'Raw markdown task',
            'description' => "**Follows** #" . $other . " - raw markdown", 'status_id' => '1',
            'parent_id' => '', 'assignees' => [],
        ]);
        $this->assertSame(302, $response->status);
        $id = (int)TestServer::pdo()->query("SELECT id FROM tasks WHERE title='Raw markdown task'")->fetchColumn();

        // The save path stores the RAW markdown - the render happens at view
        // time, and the #280 save-side grammar still parses the raw text.
        $stored = (string)TestServer::pdo()->query('SELECT description FROM tasks WHERE id=' . $id)->fetchColumn();
        $this->assertSame('**Follows** #' . $other . ' - raw markdown', $stored, 'the raw markdown is stored verbatim');
        $link = TestServer::pdo()->query("SELECT link_type FROM task_links WHERE task_id=$id AND related_task_id=$other")->fetchColumn();
        $this->assertSame('relates_to', $link, 'the reference inside a markdown description still became a relates_to link');

        $page = $admin->taskPage($id);
        $this->assertTrue($page->contains('<strong>Follows</strong>'), 'the stored markdown renders on the view');
    }
}
