<?php
/**
 * The member of a shared workspace, against everything else of its owner.
 *
 * isolation.test.php replays the API as a stranger, whose requests run on
 * another database. A member is the harder case: once inside the workspace
 * shared with them, their requests run on the OWNER's database, and only the
 * checks in auth.php (enforceSharedWorkspaceScopeAccess) and the handlers'
 * own filters keep them out of the owner's other workspaces.
 *
 * The owner is seeded twice: one set of fixtures in the shared workspace, one
 * in a private workspace. The member then sends every route and opens every
 * page with the private identifiers. Nothing private may come back, and the
 * owner's private data must be the same at the end as at the start.
 *
 * Routes come from routeTable(), so a new route is covered here as soon as it
 * is classified there.
 */

/** One owner, one member, and the two ways the member can knock. */
final class SharedWorkspaceContext
{
    public readonly TestAccount $owner;
    public readonly TestAccount $member;
    /** Fixtures of the workspace the member may open, and of one they may not. */
    public readonly array $shared;
    public readonly array $private;
    /** @var array<string,Closure(string,string,array):Response> */
    public readonly array $doors;
    public readonly BrowserSession $browser;
    /** The owner with an app password: the account password costs a slow hash per request. */
    public readonly ApiClient $ownerApi;

    public function __construct(public readonly string $baseUrl, Fixtures $factory, bool $readOnly)
    {
        $this->owner = $factory->createAccount('ws-owner');
        $this->member = $factory->createAccount('ws-member');
        $this->shared = $factory->seed($this->owner);
        $this->private = $factory->seed($this->owner);

        $body = ['allowed_users' => [$this->member->id]];
        if ($readOnly) {
            $body['read_only_users'] = [$this->member->id];
        }
        $share = $this->owner->api->request('PUT', '/workspaces/' . $this->shared['workspace'] . '/shares', ['json' => $body]);
        assertStatusIn([200], $share, 'share the workspace');

        foreach ([$this->owner, $this->member] as $account) {
            // Past the startup guide, which every page redirects to
            $account->api->request('PUT', '/settings/welcome_setup', ['json' => ['value' => 'done']]);
        }

        $this->ownerApi = $this->withAppPassword($this->owner)->withUserId($this->owner->id);

        // The web app: a session cookie, the workspace opened from the menu
        $this->browser = new BrowserSession($this->baseUrl);
        $this->browser->signIn($this->member->username, $this->member->password);
        $this->browser->openSharedWorkspace($this->owner->id, $this->shared['workspace']);

        // An API client: its own credentials and the shared workspace header
        $client = $this->withAppPassword($this->member)->withUserId($this->owner->id);
        $headers = ['X-Poznote-Shared-Workspace: ' . rawurlencode($this->shared['workspace'])];

        $this->doors = [
            'session' => fn(string $method, string $path, array $options): Response
                => $this->browser->request($method, '/api/v1' . $path, $options),
            'api' => fn(string $method, string $path, array $options): Response
                => $client->request($method, $path, $options + ['headers' => $headers]),
        ];
    }

    private function withAppPassword(TestAccount $account): ApiClient
    {
        $created = $account->api->post('/users/me/app-passwords', ['json' => ['label' => 'suite client']]);
        assertStatusIn([201], $created, 'create an app password');
        return new ApiClient($this->baseUrl, $account->username, (string)$created->json['secret'], null);
    }

    /** Everything of one workspace the owner can see, to compare before and after. */
    public function stateOf(array $fixtures): array
    {
        $workspace = ['query' => ['workspace' => $fixtures['workspace']]];
        $read = fn(string $path, array $options = []) => $this->ownerApi->get($path, $options)->json;

        $state = [];
        foreach (['/notes', '/folders', '/trash', '/tags', '/shared'] as $path) {
            $state[$path] = $read($path, $workspace);
        }
        $state['/reminders'] = $read('/reminders', ['query' => ['scope' => 'all', 'workspace' => $fixtures['workspace']]]);
        foreach (['note', 'other_note', 'tasklist_note'] as $key) {
            $state[$key] = $read('/notes/' . $fixtures[$key]);
        }
        $state['attachments'] = $read("/notes/{$fixtures['note']}/attachments");
        $state['snapshots'] = $read("/notes/{$fixtures['note']}/snapshots");
        return $state;
    }
}

/** The paths at which two states differ, for a failure someone can act on. */
function stateDifferences(array $before, array $after, string $path = ''): array
{
    $changes = [];
    foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
        $old = $before[$key] ?? null;
        $new = $after[$key] ?? null;
        if ($old === $new) {
            continue;
        }
        if (is_array($old) && is_array($new)) {
            $changes = array_merge($changes, stateDifferences($old, $new, "$path/$key"));
        } else {
            $changes[] = "$path/$key: " . substr((string)json_encode($old), 0, 60) . ' => ' . substr((string)json_encode($new), 0, 60);
        }
    }
    return $changes;
}

function assertUnchanged(array $before, array $after, string $what): void
{
    $changes = stateDifferences($before, $after);
    if ($changes !== []) {
        fail("$what was modified:\n        " . implode("\n        ", array_slice($changes, 0, 12)));
    }
}

/** Nothing of the private workspace. The owner's name is no secret to a member. */
function assertNothingPrivate(Response $response, SharedWorkspaceContext $ctx, string $what, array $sent): void
{
    assertNoLeak($response, $ctx->private, $what, $sent, [$ctx->private['username']]);
}

/** The doors open where they should: without this every refusal below is worthless. */
function checkMemberIsInside(SharedWorkspaceContext $ctx): void
{
    foreach ($ctx->doors as $door => $send) {
        test("member ($door): opens the shared workspace", function () use ($ctx, $send) {
            $response = $send('GET', '/notes/' . $ctx->shared['note'], []);
            assertStatusIn([200], $response, 'GET a shared note');
            if (!$response->mentions($ctx->shared['marker'])) {
                fail('the shared note came back without its content: ' . $response->summary());
            }
            assertStatusIn([403], $send('GET', '/notes/' . $ctx->private['note'], []), 'GET a private note');
        });
    }
    test('member: the leak check recognises the private workspace when it is shown', function () use ($ctx) {
        $owner = $ctx->ownerApi->get('/notes');
        try {
            assertNothingPrivate($owner, $ctx, 'the owner\'s own list', []);
        } catch (RuntimeException $e) {
            return;
        }
        fail('the owner\'s full note list raised nothing, so the checks below would not either');
    });
}

/** Every route of the API, with the private identifiers. */
function checkMemberRoutes(SharedWorkspaceContext $ctx): void
{
    // Ways to ask a list for more than one workspace
    $wider = [
        ['workspace' => $ctx->private['workspace']],
        ['scope' => 'all'],
        ['scope' => 'list', 'ws' => [$ctx->private['workspace'], $ctx->shared['workspace']]],
        ['workspace' => [$ctx->private['workspace']]],
    ];
    // A shared note or folder in the path, what hangs under it from the private one
    $mixed = ['note' => $ctx->shared['note'], 'tasklist_note' => $ctx->shared['note'], 'folder' => $ctx->shared['folder']] + $ctx->private;

    foreach (routeTable() as $route => $entry) {
        if (in_array($entry[0], [EXCLUDED, PUBLIC_TOKEN], true)) {
            continue;
        }
        [$method, $path, $options] = buildRequest($route, $entry, $ctx->private);

        foreach ($ctx->doors as $door => $send) {
            test("member ($door) $route", function () use ($ctx, $send, $route, $entry, $method, $path, $options, $wider, $mixed) {
                $response = $send($method, $path, $options);
                assertNothingPrivate($response, $ctx, $route, $options + ['path' => $path]);
                match ($entry[0]) {
                    ADMIN => assertStatusIn([401, 403], $response, $route),
                    OWNED => assertStatusIn([403, 404], $response, $route),
                    default => $response->status < 500 ?: fail("$route: server error -> " . $response->summary()),
                };

                if ($method === 'GET') {
                    foreach ($wider as $query) {
                        $asked = ['query' => $query + ($options['query'] ?? [])] + $options;
                        assertNothingPrivate($send($method, $path, $asked), $ctx, "$route " . json_encode($query), $asked + ['path' => $path]);
                    }
                }
                if (preg_match('#^\w+ /(notes|folders)/\{\w+\}/.+#', $route)) {
                    [, $mixedPath, $mixedOptions] = buildRequest($route, $entry, $mixed);
                    assertNothingPrivate($send($method, $mixedPath, $mixedOptions), $ctx, "$route under a shared parent",
                        $mixedOptions + ['path' => $mixedPath]);
                }
            });
        }
    }
}

/** Private objects named in a body, by a key or by a title rather than by the path. */
function checkMemberReferences(SharedWorkspaceContext $ctx): void
{
    $note = (int)$ctx->private['note'];
    $folder = (int)$ctx->private['folder'];
    $title = $ctx->private['note_title'];
    $folderName = 'folder-' . $ctx->private['marker'];
    $mine = (int)$ctx->shared['note'];
    $myFolder = (int)$ctx->shared['folder'];

    $requests = [
        ['POST', '/notes', ['heading' => 'shortcut', 'type' => 'linked', 'linked_note_id' => $note]],
        ['POST', '/notes', ['heading' => 'shortcut 2', 'type' => 'linked', 'linked_note_id' => "$note "]],
        ['POST', '/notes', ['heading' => 'embed', 'content' => "![[$title]]\n\n[x](index.php?note=$note)"]],
        ['PATCH', "/notes/$mine", ['linked_note_id' => $note]],
        ['PATCH', "/notes/$mine", ['folder_id' => $folder]],
        ['PATCH', "/notes/$mine", ['folder' => $folderName]],
        ['PATCH', "/notes/$mine", ['workspace' => $ctx->private['workspace']]],
        ['PATCH', "/notes/$mine", ['attachments' => json_encode([['id' => $ctx->private['attachment']]])]],
        ['POST', "/notes/$mine/folder", ['folder_id' => $folder]],
        ['POST', "/notes/$mine/folder", ['folder' => $folderName]],
        ['POST', '/notes/reorder', ['note_id' => $mine, 'target_note_id' => $note, 'position' => 'before']],
        ['POST', '/notes/reorder', ['note_id' => $mine, 'target_note_id' => $mine, 'scope' => 'kanban', 'visible_order' => [$note]]],
        ['POST', '/notes/reorder', ['note_id' => $mine, 'scope' => 'speed_dial', 'columns' => [(string)$note => 3], 'visible_order' => [$note]]],
        ['PUT', '/folders/tree-state', ['states' => [(string)$folder => true]]],
        ['POST', '/folders/restore', ['workspace' => $ctx->shared['workspace'], 'folders' => [['id' => $folder, 'name' => 'x']], 'notes' => [$note]]],
        ['POST', '/folders', ['folder_name' => 'child', 'parent_id' => $folder]],
        ['POST', '/folders', ['folder_name' => 'child', 'parent_folder_key' => "folder_$folder"]],
        ['POST', "/folders/$myFolder/move", ['new_parent_folder_id' => $folder]],
        ['POST', "/folders/$myFolder/move", ['target_workspace' => $ctx->private['workspace']]],
        ['GET', '/notes/resolve', ['reference' => $title]],
        ['GET', '/notes/resolve', ['path' => "$folderName/$title"]],
        ['GET', '/notes/search', ['q' => 'secret body']],
        ['GET', '/notes', ['folder' => $folderName]],
    ];

    foreach ($ctx->doors as $door => $send) {
        foreach ($requests as [$method, $path, $payload]) {
            $what = "$method $path " . substr((string)json_encode($payload), 0, 90);
            test("member ($door) reference: $what", function () use ($ctx, $send, $method, $path, $payload, $what) {
                $options = [$method === 'GET' ? 'query' : 'json' => $payload];
                assertNothingPrivate($send($method, $path, $options), $ctx, $what, $options);
            });
        }
    }
}

/**
 * In the workspace they may edit, a member deletes but never erases: what is
 * gone must still be somewhere the owner can take it back from.
 */
function checkMemberCannotErase(SharedWorkspaceContext $ctx): void
{
    $permanent = ['query' => ['permanent' => 'true']];

    foreach ($ctx->doors as $door => $send) {
        test("member ($door): a permanent delete leaves the note in the owner's trash", function () use ($ctx, $send, $permanent) {
            $id = (string)$ctx->shared['note'];
            $revisions = $ctx->ownerApi->get("/notes/$id/snapshots")->json['snapshots'] ?? [];
            $files = $ctx->ownerApi->get("/notes/$id/attachments")->json;
            if ($revisions === []) {
                fail('the shared note has no revision to lose');
            }

            $response = $send('DELETE', "/notes/$id", $permanent);
            assertStatusIn([200], $response, 'permanent delete');
            if (($response->json['note']['action'] ?? '') !== 'moved_to_trash') {
                fail('the answer does not say the note went to the trash: ' . $response->summary());
            }
            // Once in the trash it is the owner's
            assertStatusIn([403], $send('DELETE', "/notes/$id", $permanent), 'permanent delete of a trashed note');
            assertStatusIn([403], $send('DELETE', '/notes/' . $ctx->shared['trashed_note'], $permanent), 'permanent delete of the owner\'s trashed note');

            assertStatusIn([200], $ctx->ownerApi->request('POST', "/notes/$id/restore"), 'the owner restores it');
            if (($ctx->ownerApi->get("/notes/$id/snapshots")->json['snapshots'] ?? []) != $revisions
                || $ctx->ownerApi->get("/notes/$id/attachments")->json != $files) {
                fail('the note came back without its revisions or its attachments');
            }
        });

        test("member ($door): cannot delete a revision", function () use ($ctx, $send) {
            $id = (string)$ctx->shared['note'];
            $key = ['query' => ['snapshot_key' => $ctx->shared['snapshot']]];
            assertStatusIn([403], $send('DELETE', "/notes/$id/snapshot", $key), 'DELETE a revision');
            assertStatusIn([200], $ctx->ownerApi->get("/notes/$id/snapshot", $key), 'the revision is still there');
        });
    }

    test('owner: still erases for good', function () use ($ctx, $permanent) {
        $id = (string)$ctx->shared['trashed_note'];
        assertStatusIn([200], $ctx->ownerApi->request('DELETE', "/notes/$id", $permanent), 'permanent delete');
        assertStatusIn([404], $ctx->ownerApi->request('POST', "/notes/$id/restore"), 'restore');
        $key = ['query' => ['snapshot_key' => $ctx->shared['snapshot']]];
        assertStatusIn([200], $ctx->ownerApi->request('DELETE', '/notes/' . $ctx->shared['note'] . '/snapshot', $key), 'DELETE a revision');
    });
}

/** Every page and script outside the API, opened from the session. */
function checkMemberPages(SharedWorkspaceContext $ctx): void
{
    $note = $ctx->private['note'];
    $folder = $ctx->private['folder'];
    $attachment = $ctx->private['attachment'];
    $workspace = $ctx->private['workspace'];
    $probes = [
        [], ['note' => $note], ['note' => "+$note"], ['id' => $note], ['id' => $note, 'type' => 'note'], ['note_id' => $note], ['ids' => $note],
        ['note_id' => $note, 'attachment_id' => $attachment], ['note' => $note, 'attachment' => $attachment],
        ['folder_id' => $folder], ['folder_id' => [$folder]], ['folder' => $folder], ['kanban' => $folder], ['diary' => $folder],
        ['workspace' => $workspace], ['ws' => [$workspace]], ['scope' => 'all'],
        ['scope' => 'list', 'ws' => [$workspace, $ctx->shared['workspace']]],
        ['search' => 'secret'], ['unified_search' => 'secret', 'search_in_notes' => '1'],
        ['token' => $ctx->private['note_share_token']],
    ];

    // Sign-in, sign-out and account switching would end the session under
    // test; a public share page shows a shared note to anyone, on purpose.
    $skipped = '#^/(api/v1/index|login|logout|oidc\w*|switch_account|open_shared|public_\w+|oauth/\w+|index_css|index_js|dark_mode_css|i18n_js)\.php$#';

    $root = dirname(__DIR__, 2) . '/src/public';
    $pages = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $page = substr($file->getPathname(), strlen($root));
        if (str_ends_with($page, '.php') && !preg_match($skipped, $page)) {
            $pages[] = $page;
        }
    }
    sort($pages);

    test('member pages: there are pages to open', function () use ($pages) {
        if (count($pages) < 40) {
            fail('only ' . count($pages) . ' pages found');
        }
    });
    test('member pages: the session is in the shared workspace', function () use ($ctx) {
        $page = $ctx->browser->get('/index.php', ['query' => ['workspace' => $ctx->shared['workspace']]]);
        if (!$page->mentions('folder-' . $ctx->shared['marker'])) {
            fail('index.php does not show the shared folder: ' . $page->summary());
        }
    });
    // The same requests from the owner do show the private note
    test('member pages: the owner sees what the member must not', function () use ($ctx, $note, $folder) {
        $owner = new BrowserSession($ctx->baseUrl);
        $owner->signIn($ctx->owner->username, $ctx->owner->password);
        foreach (['/index.php' => ['note' => $note], '/kanban_content.php' => ['folder_id' => $folder], '/attachments.php' => ['note_id' => $note]] as $page => $query) {
            if (!$owner->get($page, ['query' => $query])->mentions($ctx->private['marker'])) {
                fail("$page shows the owner nothing private, so the member seeing nothing proves nothing");
            }
        }
    });

    foreach ($pages as $page) {
        test("member page $page", function () use ($ctx, $page, $probes) {
            foreach ($probes as $probe) {
                $what = "$page?" . http_build_query($probe);
                assertNothingPrivate($ctx->browser->get($page, ['query' => $probe]), $ctx, "GET $what", $probe);
                if (strpos($page, '/api_') === 0 && $probe !== []) {
                    assertNothingPrivate($ctx->browser->request('POST', $page, ['form' => $probe]), $ctx, "POST $what", $probe);
                }
            }
        });
    }

    test('member pages: the session was still in the shared workspace at the end', function () use ($ctx) {
        assertStatusIn([200], $ctx->browser->get('/api/v1/notes/' . $ctx->shared['note']), 'GET a shared note');
        assertStatusIn([403], $ctx->browser->get('/api/v1/notes/' . $ctx->private['note']), 'GET a private note');
    });
}

/** A read-only member changes nothing, not even in the workspace they may read. */
function checkReadOnlyMember(SharedWorkspaceContext $ctx): void
{
    // Writes to the member's own account, or no-ops in a borrowed one
    // (enforceSharedWorkspaceReadOnly lists them)
    $allowed = '#^\w+ /(users|system|shared)/|^POST /notes/\{id\}/opened$#';

    foreach (routeTable() as $route => $entry) {
        if (in_array($entry[0], [EXCLUDED, PUBLIC_TOKEN], true) || str_starts_with($route, 'GET ') || preg_match($allowed, $route)) {
            continue;
        }
        [$method, $path, $options] = buildRequest($route, $entry, $ctx->shared);
        foreach ($ctx->doors as $door => $send) {
            test("read-only member ($door) $route", function () use ($send, $route, $method, $path, $options) {
                assertStatusIn([401, 403], $send($method, $path, $options), $route);
            });
        }
    }
}

/** The member of a workspace shared for editing: API, then pages. */
function runMemberTests(string $baseUrl, Fixtures $factory, bool $pages): void
{
    $ctx = new SharedWorkspaceContext($baseUrl, $factory, false);
    $before = $ctx->stateOf($ctx->private);

    checkMemberIsInside($ctx);
    if ($pages) {
        checkMemberPages($ctx);
    } else {
        checkMemberRoutes($ctx);
        checkMemberReferences($ctx);
        checkMemberCannotErase($ctx);
    }

    test('member: the private workspace is untouched', function () use ($ctx, $before) {
        assertUnchanged($before, $ctx->stateOf($ctx->private), 'the private workspace');
    });
    test('member: a change would have been noticed', function () use ($ctx, $before) {
        $ctx->ownerApi->request('PATCH', '/notes/' . $ctx->private['other_note'], ['json' => ['heading' => 'renamed by the owner']]);
        if (stateDifferences($before, $ctx->stateOf($ctx->private)) === []) {
            fail('the owner renamed a private note and the comparison saw nothing');
        }
    });
}

/** The member of a workspace shared for reading only. */
function runReadOnlyMemberTests(string $baseUrl, Fixtures $factory): void
{
    $ctx = new SharedWorkspaceContext($baseUrl, $factory, true);
    $shared = $ctx->stateOf($ctx->shared);
    $private = $ctx->stateOf($ctx->private);

    checkMemberIsInside($ctx);
    checkReadOnlyMember($ctx);

    test('read-only member: neither workspace was modified', function () use ($ctx, $shared, $private) {
        assertUnchanged($shared, $ctx->stateOf($ctx->shared), 'the shared workspace');
        assertUnchanged($private, $ctx->stateOf($ctx->private), 'the private workspace');
    });
}
