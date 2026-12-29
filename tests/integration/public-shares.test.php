<?php
/**
 * What the visitor of a public link can do, against a running instance: a
 * browser nobody is signed in to, with a cookie jar of its own, that was given
 * one link and tries to get further with it. Every case is one that worked
 * once (audit of December 2026).
 */

final class PublicShareContext
{
    public readonly string $workspace;
    public readonly ApiClient $admin;

    public function __construct(
        public readonly string $baseUrl,
        ApiClient $admin,
        public readonly TestAccount $owner,
    ) {
        // Settings are read through an account, the administrator's own here
        $this->admin = $admin->withUserId((int)$this->ok($admin->get('/users/me'), 'who is the administrator')->json['id']);
        $this->workspace = 'shares-' . bin2hex(random_bytes(3));
        $this->ok($owner->api->post('/workspaces', ['json' => ['name' => $this->workspace]]), 'create workspace');
    }

    public function visitor(): BrowserSession
    {
        return new BrowserSession($this->baseUrl);
    }

    public function ok(Response $response, string $what): Response
    {
        if ($response->status < 200 || $response->status > 299) {
            throw new RuntimeException("$what: " . $response->summary());
        }
        return $response;
    }

    public function folder(string $name, ?int $parent = null): int
    {
        return (int)$this->ok($this->owner->api->post('/folders', ['json' => [
            'folder_name' => $name . ' ' . bin2hex(random_bytes(3)), 'workspace' => $this->workspace, 'parent_id' => $parent]]), 'create folder')->json['folder']['id'];
    }

    public function note(string $title, string $content, ?int $folder = null, string $type = 'markdown'): int
    {
        return (int)$this->ok($this->owner->api->post('/notes', ['json' => [
            'heading' => $title, 'content' => $content, 'type' => $type, 'folder_id' => $folder, 'workspace' => $this->workspace]]), 'create note')->json['note']['id'];
    }

    /** @param 'notes'|'folders' $kind */
    public function share(string $kind, int $id, array $settings = []): string
    {
        $url = $this->ok($this->owner->api->post("/$kind/$id/share", ['json' => $settings]), 'share')->json['url'];
        return basename($url);
    }

    public function content(int $noteId): string
    {
        return (string)$this->ok($this->owner->api->get("/notes/$noteId"), 'read note')->json['note']['content'];
    }

    public function write(BrowserSession $visitor, array $link, string $content): Response
    {
        return $visitor->request('PATCH', '/api/v1/public/notes/content', [
            'query' => $link, 'json' => ['content' => $content, 'content_format' => 'markdown']]);
    }
}

function runPublicShareTests(PublicShareContext $ctx): void
{
    checkFolderProtection($ctx);
    checkVisitorEmbeds($ctx);
    checkSharePages($ctx);
    checkSubfolderLeftOut($ctx);
    checkShareSettings($ctx);
    checkVisitorQuota($ctx);
    checkRestoredBackups($ctx);
}

/** The password of a folder holds for the write API as it does for the page. */
function checkFolderProtection(PublicShareContext $ctx): void
{
    $password = 'folder-password';

    test('folder password: a note with a link of its own cannot be written without it', function () use ($ctx, $password) {
        $folder = $ctx->folder('Locked');
        $note = $ctx->note('In a locked folder', 'original', $folder);
        $token = $ctx->share('notes', $note, ['access_mode' => 'edit']);
        $folderToken = $ctx->share('folders', $folder, ['password' => $password]);
        $visitor = $ctx->visitor();

        assertContains('note_password', $visitor->request('GET', "/$token")->body, 'the page asks for it');
        assertSame(401, $ctx->write($visitor, ['token' => $token], 'stolen')->status);
        assertSame(401, $visitor->request('POST', '/api/v1/public/notes/lock', ['query' => ['token' => $token], 'json' => ['editor_session_id' => 'v']])->status, 'the edit lock too');
        assertSame('original', $ctx->content($note));

        $visitor->request('POST', '/public_folder.php?token=' . $folderToken, ['form' => ['folder_password' => $password]]);
        assertSame(200, $ctx->write($visitor, ['token' => $token], 'allowed')->status, 'once typed');
        assertSame('allowed', $ctx->content($note));
    });

    test('folder password: a locked subfolder stays locked through the folder above it', function () use ($ctx, $password) {
        $outer = $ctx->folder('Outer');
        $inner = $ctx->folder('Inner', $outer);
        $note = $ctx->note('Inner note title', 'original', $inner);
        $outerToken = $ctx->share('folders', $outer, ['access_mode' => 'edit']);
        $innerToken = $ctx->share('folders', $inner, ['password' => $password]);
        $visitor = $ctx->visitor();
        $link = ['folder_token' => $outerToken, 'note_id' => $note];

        assertSame(401, $ctx->write($visitor, $link, 'stolen')->status);
        assertSame('original', $ctx->content($note));

        $page = $visitor->request('GET', "/folder/$outerToken")->body;
        assertNotContains('Inner note title', $page, 'its titles are not listed');
        assertContains('/public_folder.php?token=' . $innerToken, $page, 'its own share is');

        $visitor->request('POST', '/public_folder.php?token=' . $innerToken, ['form' => ['folder_password' => $password]]);
        assertContains('Inner note title', $visitor->request('GET', "/folder/$outerToken")->body, 'once typed');
        assertSame(200, $ctx->write($visitor, $link, 'allowed')->status);
    });

    test('folder for named users: a note with a link of its own cannot be written by a stranger', function () use ($ctx) {
        $folder = $ctx->folder('Named');
        $note = $ctx->note('In a folder for named users', 'original', $folder);
        $token = $ctx->share('notes', $note, ['access_mode' => 'edit']);
        $ctx->share('folders', $folder, ['allowed_users' => [$ctx->owner->id]]);
        assertSame(401, $ctx->write($ctx->visitor(), ['token' => $token], 'stolen')->status);
        assertSame('original', $ctx->content($note));
    });
}

/** The Revoke button of a subfolder shared through the folder above it. */
function checkSubfolderLeftOut(PublicShareContext $ctx): void
{
    test('subfolder left out of a share: every way in is closed, and opens again', function () use ($ctx) {
        $outer = $ctx->folder('Outer');
        $inner = $ctx->folder('Inner', $outer);
        $deep = $ctx->folder('Deep', $inner);
        $beside = $ctx->note('Note beside', 'beside', $outer);
        $note = $ctx->note('Note left out', 'original', $deep);
        $token = $ctx->share('folders', $outer, ['access_mode' => 'edit']);
        $attachment = $ctx->ok($ctx->owner->api->post("/notes/$note/attachments", ['upload' => ['name' => 'a.txt', 'type' => 'text/plain', 'content' => 'attached']]), 'attach')->json;
        $attachmentId = $attachment['attachment_id'] ?? $attachment['attachment']['id'] ?? $attachment['id'];
        $visitor = $ctx->visitor();
        $link = ['folder_token' => $token, 'note_id' => $note];
        $file = fn (): int => $visitor->request('GET', "/api/v1/notes/$note/attachments/$attachmentId", ['query' => ['folder_token' => $token]])->status;
        $page = fn (): Response => $visitor->request('GET', '/public_note.php', ['query' => ['id' => $note, 'folder_token' => $token]]);
        $leaveOut = fn (int $folder, bool $out) => $ctx->ok($ctx->owner->api->request('PATCH', "/folders/$folder/share", ['json' => ['disabled' => $out]]), 'leave out');

        assertSame(200, $file(), 'before');
        assertContains('original', $page()->body);

        $leaveOut($inner, true);
        $list = $visitor->request('GET', "/folder/$token")->body;
        assertContains('Note beside', $list);
        assertNotContains('Note left out', $list);
        assertNotContains('data-folder-id="' . $inner . '"', $list, 'nor its name');
        assertNotContains('data-folder-id="' . $deep . '"', $list, 'nor those below');
        assertNotContains('original', $page()->body);
        assertSame(403, $ctx->write($visitor, $link, 'stolen')->status);
        assertTrue($file() >= 400, 'its files');
        assertSame('original', $ctx->content($note));
        assertSame(200, $ctx->write($visitor, ['folder_token' => $token, 'note_id' => $beside], 'edited')->status, 'the rest of the share works');

        $listed = array_column($ctx->ok($ctx->owner->api->get('/shared', ['query' => ['workspace' => $ctx->workspace]]), 'shares')->json['shared_folders'], null, 'folder_id');
        assertSame([true, false], [$listed[$inner]['share_blocked'], $listed[$inner]['share_blocked_above']]);
        assertSame([false, true], [$listed[$deep]['share_blocked'], $listed[$deep]['share_blocked_above']]);

        $above = fn (int $folder): ?array => $ctx->ok($ctx->owner->api->get("/folders/$folder/share"), 'share status')->json['sharedViaFolder'];
        assertSame($outer, $above($deep)['folderId'], 'which share it is under');
        assertContains("/folder/$token#folder-$deep", $above($deep)['url']);

        $innerToken = $ctx->share('folders', $inner);
        assertContains('Note left out', $visitor->request('GET', "/folder/$innerToken")->body, 'a share of its own is not concerned');
        $ctx->ok($ctx->owner->api->request('DELETE', "/folders/$inner/share"), 'unshare');

        $leaveOut($inner, false);
        assertContains('original', $page()->body, 'opened again');
        assertSame(200, $ctx->write($visitor, $link, 'allowed')->status);
    });

    test('subfolder left out of a share: moving it elsewhere forgets it', function () use ($ctx) {
        $outer = $ctx->folder('Outer');
        $other = $ctx->folder('Other');
        $inner = $ctx->folder('Inner', $outer);
        $ctx->note('Moved along', 'x', $inner);
        $token = $ctx->share('folders', $other);
        $ctx->ok($ctx->owner->api->request('PATCH', "/folders/$inner/share", ['json' => ['disabled' => true]]), 'leave out');
        $ctx->ok($ctx->owner->api->post("/folders/$inner/move", ['json' => ['new_parent_folder_id' => $other, 'parent_id' => $other, 'target_workspace' => $ctx->workspace, 'workspace' => $ctx->workspace]]), 'move');
        assertContains('Moved along', $ctx->visitor()->request('GET', "/folder/$token")->body);
    });
}

/** A visitor who may edit a note cannot read the others by embedding them. */
function checkVisitorEmbeds(PublicShareContext $ctx): void
{
    $marker = fn (int $id): string => '<div class="note-embed" data-note-embed="' . $id . '"><a class="note-embed-link" href="index.php?note=' . $id . '">x</a></div>';

    test('embeds: a visitor cannot read a note by its id', function () use ($ctx, $marker) {
        $secret = $ctx->note('Unlisted note', 'UNLISTED-CONTENT');
        $secretToken = $ctx->share('notes', $secret, ['access_mode' => 'edit']);
        $note = $ctx->note('Editable note', 'hello');
        $token = $ctx->share('notes', $note, ['access_mode' => 'edit']);
        $visitor = $ctx->visitor();

        foreach ([$marker($secret), '![[Unlisted note]]', "- [ ] task\n\n" . $marker($secret)] as $attempt) {
            assertSame(403, $ctx->write($visitor, ['token' => $token], $attempt)->status, $attempt);
        }
        assertSame('hello', $ctx->content($note));
        assertSame(200, $ctx->write($visitor, ['token' => $token], 'hello world')->status, 'ordinary text');
        $page = $visitor->request('GET', "/$token")->body;
        assertNotContains('UNLISTED-CONTENT', $page);
        assertNotContains($secretToken, $page);
    });

    test('embeds: what the owner embedded still shows, and survives a visitor\'s edit', function () use ($ctx, $marker) {
        $shown = $ctx->note('Shown on purpose', 'SHOWN-CONTENT');
        $ctx->share('notes', $shown);
        $note = $ctx->note('Editable host', "before\n\n" . $marker($shown) . "\n\nafter");
        $token = $ctx->share('notes', $note, ['access_mode' => 'edit']);
        $visitor = $ctx->visitor();
        assertContains('SHOWN-CONTENT', $visitor->request('GET', "/$token")->body);
        assertSame(200, $ctx->write($visitor, ['token' => $token], "changed\n\n" . $marker($shown) . "\n\nafter")->status);
        assertContains('SHOWN-CONTENT', $visitor->request('GET', "/$token")->body);
    });

    test('embeds: a note in a locked folder is not shown on another page', function () use ($ctx, $marker) {
        $folder = $ctx->folder('Locked with an open note');
        $note = $ctx->note('Open link, locked folder', 'LOCKED-CONTENT', $folder);
        $ctx->share('notes', $note);
        $ctx->share('folders', $folder, ['password' => 'folder-password']);
        $token = $ctx->share('notes', $ctx->note('Host', $marker($note)));
        assertNotContains('LOCKED-CONTENT', $ctx->visitor()->request('GET', "/$token")->body);
    });
}

function checkSharePages(PublicShareContext $ctx): void
{
    test('folder page: a read-only folder does not give the edit link of its notes', function () use ($ctx) {
        $folder = $ctx->folder('Read only');
        $note = $ctx->note('Editable on its own', 'text', $folder);
        $noteToken = $ctx->share('notes', $note, ['access_mode' => 'edit']);
        $folderToken = $ctx->share('folders', $folder);
        $visitor = $ctx->visitor();
        $page = $visitor->request('GET', "/folder/$folderToken")->body;
        assertNotContains($noteToken, $page);
        assertContains("/public_note.php?id=$note&amp;folder_token=$folderToken", $page, 'the note is still listed');
        assertContains('text', $visitor->request('GET', "/public_note.php?id=$note&folder_token=$folderToken")->body, 'and still opens');
    });

    test('share password: changing it asks everybody again', function () use ($ctx) {
        $note = $ctx->note('With a password', 'BEHIND-PASSWORD');
        $token = $ctx->share('notes', $note, ['password' => 'first-password']);
        $visitor = $ctx->visitor();
        $visitor->request('POST', '/public_note.php?token=' . $token, ['form' => ['note_password' => 'first-password']]);
        assertContains('BEHIND-PASSWORD', $visitor->request('GET', "/$token")->body, 'typed once');

        $change = fn (array $settings) => $ctx->ok($ctx->owner->api->request('PATCH', "/notes/$note/share", ['json' => $settings]), 'change share');
        $change(['password' => 'first-password', 'indexable' => 0]);
        assertContains('BEHIND-PASSWORD', $visitor->request('GET', "/$token")->body, 'saved again unchanged');
        $change(['password' => 'second-password']);
        assertNotContains('BEHIND-PASSWORD', $visitor->request('GET', "/$token")->body, 'changed');
    });
}

function checkShareSettings(PublicShareContext $ctx): void
{
    test('share settings: named users given at creation are applied', function () use ($ctx) {
        $note = $ctx->note('For named users', 'NAMED-CONTENT');
        $token = $ctx->share('notes', $note, ['allowed_users' => [$ctx->owner->id]]);
        assertNotContains('NAMED-CONTENT', $ctx->visitor()->request('GET', "/$token")->body);
        $token = $ctx->share('notes', $note, []);
        assertNotContains('NAMED-CONTENT', $ctx->visitor()->request('GET', "/$token")->body, 'kept when the link is renewed');

        $folder = $ctx->folder('For named users');
        $inFolder = $ctx->note('Title for named users', 'text', $folder);
        $token = $ctx->share('folders', $folder, ['allowed_users' => [$ctx->owner->id]]);
        assertNotContains('Title for named users', $ctx->visitor()->request('GET', "/folder/$token")->body);

        foreach (['POST', 'PATCH'] as $method) {
            $answer = $ctx->owner->api->request($method, "/notes/$note/share", ['json' => ['allowed_users' => 'everybody']]);
            assertSame(400, $answer->status, "$method with something that is no list of ids");
        }
        assertNotContains('NAMED-CONTENT', $ctx->visitor()->request('GET', '/' . basename((string)$ctx->owner->api->get("/notes/$note/share")->json['url']))->body);
    });

    test('share token: an array in the address is refused, not an error', function () use ($ctx) {
        foreach (['token', 'folder_token'] as $name) {
            $answer = $ctx->visitor()->request('PATCH', "/api/v1/public/tasks/0?{$name}[]=x&note_id=1", ['json' => ['completed' => true]]);
            assertSame(true, $answer->status >= 400 && $answer->status < 500, "$name: " . $answer->summary());
        }
    });
}

/** Runs $body while accounts may store $megabytes, then puts the limit back. */
function withStorageLimit(PublicShareContext $ctx, int $megabytes, callable $body): void
{
    $setting = '/settings/user_max_storage_mb';
    $before = (string)($ctx->admin->get($setting)->json['value'] ?? '');
    $ctx->ok($ctx->admin->request('PUT', $setting, ['json' => ['value' => (string)$megabytes]]), 'set the storage limit');
    try {
        $body();
    } finally {
        $ctx->admin->request('PUT', $setting, ['json' => ['value' => $before !== '' ? $before : '0']]);
    }
}

function checkVisitorQuota(PublicShareContext $ctx): void
{
    test('quota: a visitor cannot fill the owner\'s storage with tasks', function () use ($ctx) {
        $note = $ctx->note('Shared tasks', '[]', null, 'tasklist');
        $token = $ctx->share('notes', $note, ['access_mode' => 'full']);
        $visitor = $ctx->visitor();
        $tasks = fn (string $method, string $task, array $body) => $visitor->request($method, '/api/v1/public/tasks' . $task, ['query' => ['token' => $token], 'json' => $body]);
        withStorageLimit($ctx, 8, function () use ($tasks) {
            $big = str_repeat('y', 9 * 1024 * 1024);
            assertSame(200, $tasks('POST', '', ['text' => 'small'])->status, 'an ordinary task');
            assertSame(403, $tasks('POST', '', ['text' => $big])->status, 'added');
            assertSame(403, $tasks('PATCH', '/0', ['text' => $big])->status, 'rewritten');
            assertSame(200, $tasks('PATCH', '/0', ['completed' => true])->status, 'ticking is not refused');
        });
    });
}

/** A backup is an archive its author wrote: too big, or with folders in a loop. */
function checkRestoredBackups(PublicShareContext $ctx): void
{
    $api = $ctx->owner->api;
    $note = $ctx->note('Kept in the backup', 'KEPT');
    $file = (string)$ctx->ok($api->post('/backups'), 'create backup')->json['backup_file'];
    $archive = $ctx->ok($api->get("/backups/$file"), 'download backup')->body;

    $restore = function (callable $change) use ($api, $archive, $ctx): Response {
        $path = tempnam(sys_get_temp_dir(), 'poznote-backup-');
        file_put_contents($path, $archive);
        $zip = new ZipArchive();
        $zip->open($path);
        $change($zip);
        $zip->close();
        $upload = $ctx->ok($api->request('POST', '/backups/upload', ['upload' => [
            'name' => 'backup.zip', 'type' => 'application/zip', 'content' => file_get_contents($path)]]), 'upload backup');
        @unlink($path);
        $answer = $api->post('/backups/' . $upload->json['filename'] . '/restore');
        $api->request('DELETE', '/backups/' . $upload->json['filename']);
        return $answer;
    };

    test('restore: a small archive that unpacks over the quota changes nothing', function () use ($ctx, $restore, $note) {
        withStorageLimit($ctx, 8, function () use ($ctx, $restore, $note) {
            $answer = $restore(fn (ZipArchive $zip) => $zip->addFromString('attachments/big.txt', str_repeat('0', 40 * 1024 * 1024)));
            assertSame(true, $answer->status >= 400, $answer->summary());
            assertSame('KEPT', $ctx->content($note), 'the account is as it was');
            assertSame(200, $restore(fn (ZipArchive $zip) => null)->status, 'its own backup is still restored');
            assertSame('KEPT', $ctx->content($note));
        });
    });

    test('restore: folders inside each other cannot keep a public page running', function () use ($ctx, $restore) {
        $answer = $restore(function (ZipArchive $zip) use ($ctx) {
            $ws = $ctx->workspace;
            $zip->addFromString('database/poznote_backup.sql', $zip->getFromName('database/poznote_backup.sql') . "\n"
                . "INSERT INTO folders (id, name, workspace, parent_id) VALUES (90001, 'Loop A', '$ws', 90002);\n"
                . "INSERT INTO folders (id, name, workspace, parent_id) VALUES (90002, 'Loop B', '$ws', 90001);\n"
                . "INSERT INTO folders (id, name, workspace, parent_id) VALUES (90003, 'Apart', '$ws', NULL);\n"
                . "INSERT INTO entries (id, heading, entry, folder_id, workspace, type, trash) VALUES (90001, 'In the loop', 'x', 90001, '$ws', 'markdown', 0);\n"
                . "INSERT INTO shared_folders (folder_id, token) VALUES (90003, 'loop-folder-token-{$ctx->owner->id}');\n"
                . "INSERT INTO shared_notes (note_id, token, access_mode) VALUES (90001, 'loop-note-token-{$ctx->owner->id}', 'read_only');\n");
        });
        assertSame(200, $answer->status, $answer->summary());
        $started = microtime(true);
        $visitor = $ctx->visitor();
        $visitor->request('GET', "/public_note.php?id=90001&folder_token=loop-folder-token-{$ctx->owner->id}");
        assertSame(200, $visitor->request('GET', "/loop-note-token-{$ctx->owner->id}")->status);
        assertSame(true, microtime(true) - $started < 10, 'both pages answer at once');
    });
}
