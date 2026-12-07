<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Support;

use RuntimeException;
use TaskBoard\Tests\Support\TestServer;

/**
 * A logged-in (or anonymous) user session against the running test server.
 * Handles CSRF tokens automatically for form posts.
 */
final class AppSession
{
    public HttpClient $http;
    private ?string $csrf = null;

    public function __construct(?string $username = null, ?string $password = null)
    {
        $this->http = new HttpClient(TestServer::url());
        if ($username !== null) {
            $this->login($username, $password ?? '');
        }
    }

    public function login(string $username, string $password): HttpResponse
    {
        $this->http->get('/?page=login'); // establishes the session and CSRF token
        return $this->post('/?page=login&i=1', ['username' => $username, 'password' => $password]);
    }

    /** Creates the first administrator through the real install flow on an empty database. */
    public function installAdmin(string $username, string $password, string $display = 'Administrator'): HttpResponse
    {
        $this->http->get('/?page=install');
        return $this->post('/?page=install', ['username' => $username, 'display_name' => $display, 'password' => $password]);
    }

    public function get(string $path): HttpResponse
    {
        return $this->http->get($path);
    }

    /** POSTs a form with the session CSRF token injected. */
    public function post(string $path, array $fields): HttpResponse
    {
        return $this->http->postForm($path, ['csrf' => $this->csrf()] + $this->completeTaskFormParents($fields, $path));
    }

    /** #52: the task create/edit form always renders the workflow, status and
     * project selects - a real browser therefore posts all three keys on
     * every save_task, even when the fixture does not name them. The harness
     * plays the same form: a key the caller left out is filled with the task's
     * stored composite (an edit) or the installer's bootstrap set (a create).
     * A key the caller PASSED stays exactly as passed - an explicit '' is the
     * deliberate empty pick the #52 save guard must refuse, so the refusal
     * pins keep working unchanged. The CSRF/forge paths (postWithoutCsrf /
     * postWithCsrf) never go through here - they pin the raw request shape. */
    private function completeTaskFormParents(array $fields, string $path): array
    {
        if (($fields['action'] ?? '') !== 'save_task') {
            return $fields;
        }
        $missing = array_diff(['workflow_id', 'status_id', 'project_id'], array_keys($fields));
        if (!$missing) {
            return $fields;
        }
        $taskId = (int)($fields['id'] ?? 0);
        if ($taskId <= 0 && preg_match('/[?&]id=(\d+)/', $path, $m)) {
            $taskId = (int)$m[1];
        }
        $pdo = TestServer::pdo();
        if ($taskId > 0) {
            $row = $pdo->query('SELECT workflow_id, status_id, project_id FROM tasks WHERE id=' . $taskId)->fetch();
        } else {
            $row = false;
        }
        if ($row === false) {
            // create: the installer's bootstrap set (one department, its
            // workflow, the workflow's start-default status, one project)
            $row = $pdo->query(
                'SELECT (SELECT id FROM workflows ORDER BY id LIMIT 1) AS workflow_id,'
                . ' (SELECT ws.status_id FROM workflow_statuses ws JOIN statuses s ON s.id = ws.status_id'
                . '   JOIN workflows w ON w.id = ws.workflow_id ORDER BY s.is_default_start DESC, w.id, ws.sort_order, ws.status_id LIMIT 1) AS status_id,'
                . ' (SELECT id FROM projects ORDER BY id LIMIT 1) AS project_id'
            )->fetch();
        }
        foreach ($missing as $k) {
            $fields[$k] = (string)($row[$k] ?? '');
        }
        return $fields;
    }

    /** POSTs a multipart form (file upload) with the session CSRF token injected. */
    public function upload(string $path, array $fields, string $fileField, string $filePath, string $filename, string $mime): HttpResponse
    {
        return $this->http->postMultipart($path, ['csrf' => $this->csrf()] + $fields, $fileField, $filePath, $filename, $mime);
    }

    public function postWithoutCsrf(string $path, array $fields): HttpResponse
    {
        return $this->http->postForm($path, $fields);
    }

    public function postWithCsrf(string $path, array $fields, string $csrf): HttpResponse
    {
        return $this->http->postForm($path, ['csrf' => $csrf] + $fields);
    }

    public function csrf(): string
    {
        if ($this->csrf !== null) {
            return $this->csrf;
        }
        $page = $this->http->get('/?page=login');
        if (!preg_match('/name="csrf" value="([0-9a-f]{64})"/', $page->body, $m)) {
            throw new RuntimeException('Could not extract a CSRF token from the response.');
        }
        return $this->csrf = $m[1];
    }

    public function logout(): HttpResponse
    {
        // Sign-out is CSRF-protected and POST-only since task #6. The #208
        // sign-out checklist holds a leaving user with unfinished business:
        // the first POST then answers 200 with the checklist page and only
        // the explicit confirm completes the sign-out (a browser user clicks
        // "Sign out anyway"). The helper walks that same two-step flow so the
        // end-state contract - after logout() the session is gone - keeps
        // holding for every caller; the checklist itself is pinned step by
        // step in SignOutChecklistTest.
        $response = $this->post('/?page=logout', []);
        if ($response->status === 200 && $response->contains('tb-signout-checklist')) {
            $response = $this->post('/?page=logout', ['confirm' => '1']);
        }
        $this->csrf = null;
        return $response;
    }

    /** Creates a task through the real form and returns its id. */
    public function createTask(string $title, array $overrides = []): int
    {
        $this->http->get('/?page=new');
        // #52: a task always has a workflow, a status of it and a project -
        // the helper defaults to the installer's bootstrap set (one
        // department, its workflow, its statuses, one project) unless the
        // caller overrides. The lookups run against the same SQLite file the
        // server boots from, so the values are the form's own options.
        $defaults = TestServer::pdo()->query(
            "SELECT (SELECT id FROM workflows ORDER BY id LIMIT 1) AS wf,"
            . " (SELECT ws.status_id FROM workflow_statuses ws JOIN workflows w ON w.id = ws.workflow_id ORDER BY w.id, ws.sort_order, ws.status_id LIMIT 1) AS st,"
            . " (SELECT id FROM projects ORDER BY id LIMIT 1) AS pr"
        )->fetch();
        $workflowId = (string)($overrides['workflow_id'] ?? (string)$defaults['wf']);
        $statusId = (string)($overrides['status_id'] ?? (string)$defaults['st']);
        $projectId = (string)($overrides['project_id'] ?? (string)$defaults['pr']);
        $response = $this->post('/?page=new', [
            'action' => 'save_task',
            'id' => '0',
            'title' => $title,
            'description' => $overrides['description'] ?? 'Created by the test suite',
            'workflow_id' => $workflowId,
            'status_id' => $statusId,
            'project_id' => $projectId,
            'parent_id' => $overrides['parent_id'] ?? '',
            'assignees' => (array)($overrides['assignees'] ?? []),
        ]);
        if (!preg_match('/page=task&id=(\d+)/', (string)$response->header('location'), $m)) {
            throw new RuntimeException('Task creation did not redirect to the task page. Status: ' . $response->status . ' Body: ' . substr($response->body, 0, 600));
        }
        return (int)$m[1];
    }

    public function taskPage(int $id): HttpResponse
    {
        return $this->http->get('/?page=task&id=' . $id);
    }
}
