<?php
declare(strict_types=1);

namespace TaskBoard\Tests\E2E;

use TaskBoard\Tests\Support\TestServer;

/**
 * Task #309: the task create form (?page=new) defaults the Status select to
 * the board's TODO. Before the fix the template carried status_id=0, so NO
 * option rendered the selected attribute and the browser silently fell back
 * to the first option - BACKLOG on the live board, where the process document
 * starts every piece of new work at TODO instead. The pins assert the
 * EXPLICIT selection (the selected attribute), not the effective first
 * option: the suite seed happens to sort TODO first, so an effective-default
 * pin would stay green on the unfixed tree. The end-to-end test rebuilds the
 * live shape (a BACKLOG status sorting before TODO) and creates a task with
 * the rendered default exactly as the browser would post it.
 */
final class CreateStatusDefaultTest extends \TaskBoard\Tests\E2E\E2eTestCase
{
    /** Adds a parentless BACKLOG status sorting before every seeded status: the live board's shape. */
    private function addBacklog(): int
    {
        $pdo = TestServer::pdo();
        $pdo->exec("INSERT INTO statuses (name, sort_order, is_done) VALUES ('BACKLOG', 0, 0)");
        return (int)$pdo->query("SELECT id FROM statuses WHERE name='BACKLOG'")->fetchColumn();
    }

    /** @return array<string, array{value: string, selected: bool}> the status select options in document order */
    private function statusOptions(string $body): array
    {
        $this->assertMatchesRegularExpression('/<select[^>]*name="status_id"[^>]*>/s', $body, 'The create form renders the status select.');
        preg_match('/<select[^>]*name="status_id"[^>]*>(.*?)<\/select>/s', $body, $m);
        $options = [];
        if (preg_match_all('/<option\b([^>]*?value="([^"]*)"[^>]*)>([^<]*)<\/option>/i', (string)($m[1] ?? ''), $os, PREG_SET_ORDER)) {
            foreach ($os as $o) {
                $options[trim((string)$o[3])] = [
                    'value' => (string)$o[2],
                    'selected' => preg_match('/\bselected\b/', (string)$o[1]) === 1,
                ];
            }
        }
        return $options;
    }

    /** The rendered default: TODO carries the selected attribute, BACKLOG stays selectable. */
    public function test_the_create_form_marks_todo_as_the_explicit_default(): void
    {
        $admin = $this->adminSession();
        $backlogId = $this->addBacklog();

        $page = $admin->get('/?page=new');
        $this->assertSame(200, $page->status);
        $options = $this->statusOptions($page->body);

        $this->assertArrayHasKey('TODO', $options, 'The form offers TODO.');
        $this->assertTrue($options['TODO']['selected'], 'TODO is the EXPLICIT default (the selected attribute renders on the option).');
        $this->assertArrayHasKey('BACKLOG', $options, 'BACKLOG stays selectable (scope: only the default moves, not the option list).');
        $this->assertSame((string)$backlogId, $options['BACKLOG']['value'], 'BACKLOG keeps its own option value.');
        $selected = array_filter($options, static fn(array $o): bool => $o['selected']);
        $this->assertCount(1, $selected, 'Exactly one option renders as the default.');
    }

    /** Creating a task with the rendered default lands it in TODO - the live shape, posted like the browser posts it. */
    public function test_creating_with_the_rendered_default_lands_the_task_in_todo(): void
    {
        $admin = $this->adminSession();
        $this->addBacklog();

        $page = $admin->get('/?page=new');
        $options = $this->statusOptions($page->body);
        $default = null;
        foreach ($options as $name => $info) {
            if ($info['selected']) {
                $default = $name;
                break;
            }
        }
        if ($default === null && $options !== []) {
            $first = array_key_first($options); // no selected attribute: the browser takes the first option
            $default = (string)$first;
        }
        $this->assertNotNull($default, 'The form has an effective default.');
        $this->assertSame('TODO', $default, 'The effective default the browser would post is TODO.');

        $admin->post('/?page=new', [
            'action' => 'save_task', 'id' => '0', 'title' => 'Default-status probe',
            'description' => 'Created with the form defaults (#309)', 'status_id' => $options[$default]['value'],
            'parent_id' => '', 'assignees' => [],
        ]);
        $row = TestServer::pdo()->query(
            "SELECT s.name FROM tasks t JOIN statuses s ON s.id=t.status_id WHERE t.title='Default-status probe'"
        )->fetchColumn();
        $this->assertNotFalse($row, 'The task was created.');
        $this->assertSame('TODO', (string)$row, 'A task created with the form defaults starts in TODO - the process document grammar.');
    }
}
