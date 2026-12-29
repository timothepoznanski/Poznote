<?php
/**
 * Everything reachable says who may reach it, and what says nothing is closed
 * (lib/api-routes.php, lib/shared-workspace-pages.php, lib/no-account-database.php).
 *
 * These tests read the source, so they fail on the push that forgets a line,
 * without a running instance. tests/integration checks the answers for real.
 */

require_once __DIR__ . '/../src/lib/api-routes.php';
require_once __DIR__ . '/../src/lib/shared-workspace-pages.php';
require_once __DIR__ . '/../src/lib/share-token-routing.php';
require_once __DIR__ . '/../src/lib/workspace-scope.php';
require_once __DIR__ . '/../src/lib/no-account-database.php';

/** @return string[] "METHOD /path" of every handler the router registers */
function apiRoutesWithHandler(): array
{
    $source = (string)file_get_contents(__DIR__ . '/../src/public/api/v1/index.php');
    preg_match_all('/\$router->(get|post|put|patch|delete)\(\s*[\'"]([^\'"]+)[\'"]/', $source, $m, PREG_SET_ORDER);
    // A registration written another way would escape the list above
    assertSame(substr_count($source, '$router->') - 1, count($m), 'handlers registered with a literal path ($router->run() aside)');
    return array_map(static fn($r) => strtoupper($r[1]) . ' ' . $r[2], $m);
}

/** A request path for a declared route, its parameters filled in. */
function apiRouteSample(string $key): string
{
    return '/api/v1' . preg_replace('/\{(?:id|noteId|ownerId)\}/', '12', preg_replace('/\{(?!id\}|noteId\}|ownerId\})\w+\}/', 'some.Value-1', explode(' ', $key, 2)[1]));
}

test('api routes: the table and the router list the same routes', function () {
    $declared = array_keys(poznoteApiRoutes());
    $handled = apiRoutesWithHandler();
    assertSame([], array_values(array_diff($handled, $declared)), 'handlers with no line in lib/api-routes.php (they answer 404)');
    assertSame([], array_values(array_diff($declared, $handled)), 'lines in lib/api-routes.php with no handler');
    assertSame(count($handled), count(array_unique($handled)), 'no route registered twice');
});

test('api routes: every line says who, and what a workspace member may do', function () {
    foreach (poznoteApiRoutes() as $key => $access) {
        assertTrue(in_array($access[0] ?? null, [API_ACCOUNT, API_CALLER, API_ADMIN, API_SHARE_LINK, API_SHARE_LINK_OR_ACCOUNT], true), "$key: who");
        assertTrue(in_array($access[1] ?? null, [MEMBER_NO, MEMBER_READS, MEMBER_EDITS], true), "$key: member");
        assertTrue(count($access) === 2 || (count($access) === 3 && $access[2] === API_SETTINGS_UNLOCK), "$key: extra condition");
    }
});

test('api routes: each route is reached by its own path, not hidden by an earlier one', function () {
    foreach (array_keys(poznoteApiRoutes()) as $key) {
        $method = explode(' ', $key, 2)[0];
        foreach (['', '/'] as $slash) {
            assertSame($key, poznoteMatchApiRoute($method, apiRouteSample($key) . $slash)['key'] ?? null, "$key$slash");
        }
    }
});

test('api routes: the parameters reach the handler as they were sent', function () {
    assertSame(['id' => '12', 'taskId' => '1.5'], poznoteMatchApiRoute('PATCH', '/api/v1/notes/12/tasks/1.5')['params'], 'two parameters');
    assertSame(['name' => 'Ankh%20Labs'], poznoteMatchApiRoute('DELETE', '/api/v1/workspaces/Ankh%20Labs')['params'], 'still encoded');
    assertSame([], poznoteMatchApiRoute('GET', '/api/v1/notes')['params'], 'none');
});

test('api routes: another spelling of a path is no route', function () {
    foreach (['/api/v1notes/12', '/api/v1', '/api/v1/', '/x/api/v1/notes', '//api/v1/notes', '/api/v1//notes', '/API/v1/notes',
              '/api/v1/notes/12/nope', "/api/v1/notes\n", '/api/v1/notes/3%2f..%2f..', '/notes', ''] as $path) {
        $route = poznoteMatchApiRoute('GET', $path);
        // An encoded slash stays inside one parameter; it never names another route
        assertTrue($route === null || $route['key'] === 'GET /notes/{id}', json_encode($path));
    }
    assertSame(null, poznoteMatchApiRoute('HEAD', '/api/v1/notes'), 'another method');
    assertSame(null, poznoteMatchApiRoute('get', '/api/v1/notes'), 'the method as PHP gives it');
});

// Each of these lists is short on purpose. A route that joins one is a
// decision: it opens something, so it is written down twice.

test('api routes: open without signing in', function () {
    $open = array_keys(array_filter(poznoteApiRoutes(), static fn($a) => in_array($a[0], [API_SHARE_LINK, API_SHARE_LINK_OR_ACCOUNT], true)));
    assertSame([
        'GET /notes/{noteId}/attachments/{attachmentId}',
        'PATCH /public/tasks/{id}', 'POST /public/tasks', 'DELETE /public/tasks/{id}', 'PATCH /public/notes/content',
        'POST /public/notes/lock', 'POST /public/notes/lock/heartbeat', 'POST /public/notes/lock/release',
    ], $open);

    // The same routes, and no other, open the database a share token names
    foreach (array_keys(poznoteApiRoutes()) as $key) {
        assertSame(in_array($key, $open, true), poznoteIsShareTokenApiRoute(explode(' ', $key, 2)[0], apiRouteSample($key)), "$key: share token chooses the account");
    }
});

test('api routes: /admin is for administrators and closed to workspace members', function () {
    foreach (poznoteApiRoutes() as $key => $access) {
        if (strpos($key, ' /admin') !== false) {
            assertSame([API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK], $access, $key);
        }
    }
});

test('api routes: writes a read-only workspace member may send', function () {
    $writes = array_keys(array_filter(poznoteApiRoutes(), static fn($a, $key) => $a[1] === MEMBER_READS && strpos($key, 'GET ') !== 0, ARRAY_FILTER_USE_BOTH));
    // Their own account, or nothing at all in a borrowed one
    assertSame([
        'POST /notes/{id}/opened',
        'POST /mentions/{ownerId}/{noteId}/handled', 'DELETE /mentions/{ownerId}/{noteId}/handled',
        'POST /users/me/activity', 'POST /users/me/push/subscriptions', 'DELETE /users/me/push/subscriptions',
        'POST /system/whats-new/seen',
    ], $writes);
});

test('api routes: ids a workspace member sends are checked, or checked by the handler', function () {
    // poznoteScopeRequestIds() knows the id of /notes, /folders and /trash.
    // Elsewhere the handler filters on the workspace, or acts on the member.
    $handlerChecks = [
        'POST /reminders/{id}/read', 'POST /reminders/{id}/dismiss',   // RemindersController::requireNotification()
        'POST /mentions/{ownerId}/{noteId}/handled', 'DELETE /mentions/{ownerId}/{noteId}/handled',   // the member's own mentions
        'PATCH /tags/{tag}', 'DELETE /tags/{tag}',                     // TagsController, workspace of the scope
        'GET /settings/{key}',                                         // SettingsController::isHiddenFromSharedWorkspace()
        'DELETE /users/me/app-passwords/{id}', 'DELETE /users/me/sessions/{id}', 'DELETE /users/me/connected-apps/{id}',   // refused by requireActiveAccountOwner()
    ];
    $found = [];
    foreach (poznoteApiRoutes() as $key => $access) {
        if ($access[1] === MEMBER_NO || strpos($key, '{') === false) {
            continue;
        }
        $ids = poznoteScopeRequestIds(apiRouteSample($key), [], [], [], 'index.php');
        if (($ids['notes'] ?? []) === [] && ($ids['folders'] ?? []) === []) {
            $found[] = $key;
        }
    }
    sort($handlerChecks);
    sort($found);
    assertSame($handlerChecks, $found);
});

test('workspace members: note and folder parameters are known to the scope check', function () {
    // Read by a handler, and not checked before it: why that is safe
    $handled = [
        'columns' => 'speed dial only: reorderSpeedDial() refuses an id that is not on the board of the workspace',
        'visible_order' => 'only ranks ids already found in the workspace',
        'states' => 'updateTreeState() answers the owner only',
        'notes' => 'checkTabs() filters on the workspace; restoreDeleted() refuses a shared workspace',
        'folders' => 'as notes',
        'ids' => 'offline/notes refuses a shared workspace; diary/entries filters on it',
        'folder' => 'a name or path, looked up in the workspace', 'folder_name' => 'a name', 'folderName' => 'a name',
        'folder_path' => 'a path, looked up in the workspace', 'parent_folder' => 'a name, looked up in the workspace',
        'new_parent_folder' => 'a name, looked up in the workspace', 'target_folder' => 'a name, looked up in the workspace',
        'parent_folder_key' => 'looked up in the workspace', 'open_folder' => 'opens a folder of the tree already filtered',
        'folder_token' => 'a share token', 'folder_password' => 'a share password', 'note_password' => 'a share password',
        'base_folder_id' => 'an option passed between functions', 'front_matter_folder' => 'an option passed between functions',
        'create_parents' => 'a flag', 'get_folders' => 'a flag', 'include_subfolders' => 'a flag', 'is_diary' => 'a flag',
        'keep_order' => 'a flag', 'preserve_notes' => 'a flag', 'search_in_notes' => 'a flag',
        'display_order' => 'workspaces.php, closed to members',
    ];
    $known = array_merge(POZNOTE_SCOPE_NOTE_KEYS, POZNOTE_SCOPE_FOLDER_KEYS);

    $unknown = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../src', FilesystemIterator::SKIP_DOTS)) as $file) {
        if (substr($file->getFilename(), -4) !== '.php' || strpos($file->getPathname(), '/src/data/') !== false) {
            continue;
        }
        preg_match_all('/\$(?:_GET|_POST|_REQUEST|data|input|inputData|requestData|body|payload|json|options|params)\s*\[\s*[\'"](\w+)[\'"]\s*\]/', (string)file_get_contents($file->getPathname()), $m);
        foreach (array_unique($m[1]) as $name) {
            if (preg_match('/note|folder|parent|kanban|diary|linked|^ids$|_order$|^columns$|^states$/i', $name)
                && !in_array($name, $known, true) && !isset($handled[$name])) {
                $unknown[$name] = $file->getFilename();
            }
        }
    }
    assertSame([], $unknown, 'add it to lib/workspace-scope.php if it names a note or a folder, or say here why not');
});

test('workspace members: every page and script says whether they may open it', function () {
    $root = (string)realpath(__DIR__ . '/../src/public');
    $served = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (substr($file->getFilename(), -4) === '.php') {
            $served[] = substr($file->getPathname(), strlen($root));
        }
    }
    $listed = array_keys(poznoteSharedWorkspacePages());
    assertSame([], array_values(array_diff($served, $listed, ['/api/v1/index.php'])), 'pages missing from lib/shared-workspace-pages.php (closed to members)');
    assertSame([], array_values(array_diff($listed, $served)), 'listed pages that no longer exist');
});

test('workspace members: a page nobody decided about is closed', function () {
    assertSame(PAGE_CLOSED, poznoteSharedWorkspacePageAccess('/brand_new_page.php'), 'unlisted');
    assertSame(PAGE_CLOSED, poznoteSharedWorkspacePageAccess(''), 'no script name');
    assertSame(PAGE_CLOSED, poznoteSharedWorkspacePageAccess('/x/index.php'), 'the full name counts, not the last part');
    assertSame(PAGE_OPEN_FORMS, poznoteSharedWorkspacePageAccess('/index.php'), 'listed');
    foreach (poznoteSharedWorkspacePages() as $page => $access) {
        if (strpos($page, '/admin/') === 0) {
            assertSame(PAGE_CLOSED, $access, $page);
        }
    }
});

test('no account: the database is empty and cannot be written to', function () {
    $con = poznoteOpenNoAccountDatabase('fr');
    assertSame('fr', $con->query("SELECT value FROM settings WHERE key = 'language'")->fetchColumn(), 'the language of the message');
    foreach (['shared_notes', 'shared_folders'] as $table) {
        assertSame(0, (int)$con->query("SELECT COUNT(*) FROM $table")->fetchColumn(), $table);
    }
    foreach (["INSERT INTO shared_notes (note_id, token) VALUES (1, 'x')", 'SELECT * FROM entries'] as $sql) {
        try {
            $con->query($sql);
        } catch (PDOException $e) {
            continue;
        }
        fail("$sql should have failed");
    }
});

test('no account: db_connect.php names no default account', function () {
    $source = (string)file_get_contents(__DIR__ . '/../src/db_connect.php');
    assertNotContains('users/1/', $source, 'the first account');
    assertNotContains('$dbPath = SQLITE_DATABASE', $source, 'the database of before the accounts');
});
