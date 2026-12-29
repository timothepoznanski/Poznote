<?php
lib('share-access');

// What the visitor of a public share may open (src/lib/share-access.php), one
// rule for the note's page, its files, the public write API and the notes
// embedded in another one.

function shareAccessTestDb(): PDO
{
    $con = new PDO('sqlite::memory:');
    $con->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $con->exec('CREATE TABLE folders (id INTEGER PRIMARY KEY, parent_id INTEGER)');
    $con->exec('CREATE TABLE entries (id INTEGER PRIMARY KEY, folder_id INTEGER, trash INTEGER DEFAULT 0)');
    $con->exec('CREATE TABLE shared_folders (id INTEGER PRIMARY KEY, folder_id INTEGER, token TEXT, password TEXT, allowed_users TEXT)');
    // 1 > 2 (password) > 3, 4 (named users), 5 and 6 inside each other
    $con->exec('INSERT INTO folders VALUES (1, NULL), (2, 1), (3, 2), (4, NULL), (5, 6), (6, 5)');
    $con->exec('INSERT INTO entries (id, folder_id) VALUES (10, 1), (30, 3), (40, 4), (50, 5), (60, NULL)');
    $con->exec("INSERT INTO shared_folders (folder_id, token, password, allowed_users) VALUES (1, 'open', NULL, NULL), (2, 'locked', 'hash-2', NULL), (4, 'named', NULL, '[7]')");
    return $con;
}

test('a note asks for the protection of the nearest shared folder above it', function () {
    $con = shareAccessTestDb();
    assertSame(null, poznoteProtectedFolderOfNote($con, 10), 'an open folder share protects nothing');
    assertSame('locked', poznoteProtectedFolderOfNote($con, 30)['token'], 'two levels up');
    assertSame('named', poznoteProtectedFolderOfNote($con, 40)['token']);
    assertSame(null, poznoteProtectedFolderOfNote($con, 60), 'no folder');
});

test('folders inside each other do not make the climb endless', function () {
    assertSame(null, poznoteProtectedFolderOfNote(shareAccessTestDb(), 50));
});

test('a folder password is asked until this very password was typed', function () {
    $_SESSION = [];
    $protected = poznoteProtectedFolderOfNote(shareAccessTestDb(), 30);
    assertSame('password', poznoteShareFolderGate($protected, []));
    assertSame('ok', poznoteShareFolderGate($protected, ['password_waived' => true]), 'waived for this note');
    poznoteRememberShareUnlock('public_folder_auth_locked', 'another hash');
    assertSame('password', poznoteShareFolderGate($protected, []), 'a password typed before it changed');
    poznoteRememberShareUnlock('public_folder_auth_locked', 'hash-2');
    assertSame('ok', poznoteShareFolderGate($protected, []));
    $_SESSION = [];
});

test('the password of the folder share the visitor came through opens the folders below', function () {
    $_SESSION = [];
    $protected = poznoteProtectedFolderOfNote(shareAccessTestDb(), 30);
    $visitor = ['folder_token' => 'outer', 'folder_password' => 'outer-hash'];
    assertSame('password', poznoteShareFolderGate($protected, $visitor), 'not typed');
    poznoteRememberShareUnlock('public_folder_auth_outer', 'outer-hash');
    assertSame('ok', poznoteShareFolderGate($protected, $visitor));
    assertSame('password', poznoteShareFolderGate($protected, ['folder_token' => 'outer', 'folder_password' => '']), 'an outer share without a password proves nothing');
    $_SESSION = [];
});

test('a folder for named users opens to them and to the owner', function () {
    $protected = poznoteProtectedFolderOfNote(shareAccessTestDb(), 40);
    assertSame('login', poznoteShareFolderGate($protected, ['owner_id' => 1]));
    assertSame('denied', poznoteShareFolderGate($protected, ['owner_id' => 1, 'viewer_id' => 8]));
    assertSame('ok', poznoteShareFolderGate($protected, ['owner_id' => 1, 'viewer_id' => 7]));
    assertSame('ok', poznoteShareFolderGate($protected, ['owner_id' => 1, 'viewer_id' => 1]));
    assertSame('login', poznoteShareFolderGate($protected, ['owner_id' => 1, 'password_waived' => true]), 'only a password can be waived');
});

test('an unlock is tied to the password, not a plain yes', function () {
    $_SESSION = ['old' => true];
    assertSame(false, poznoteShareIsUnlocked('old', 'hash'), 'a session from before this rule types it again');
    poznoteRememberShareUnlock('k', 'hash');
    assertSame(true, poznoteShareIsUnlocked('k', 'hash'));
    assertSame(false, poznoteShareIsUnlocked('k', 'new hash'));
    assertSame(false, poznoteShareIsUnlocked('k', ''));
    $_SESSION = [];
});

test('saving a share without changing its password keeps the visitors in', function () {
    $hash = password_hash('a-long-password', PASSWORD_DEFAULT);
    assertSame($hash, poznoteSharePasswordHash('a-long-password', [null, $hash]));
    assertSame(null, poznoteSharePasswordHash('', [$hash]), 'removed');
    $new = poznoteSharePasswordHash('another-password', [$hash]);
    assertTrue($new !== $hash && password_verify('another-password', $new), 'changed');
});

test('allowed_users: a value that is not a list of ids is refused, never read as "anyone"', function () {
    assertSame(['ids' => [2, 5]], poznoteShareAllowedUsersInput([2, '5', 2]));
    assertSame(['ids' => []], poznoteShareAllowedUsersInput([]));
    assertSame(['ids' => []], poznoteShareAllowedUsersInput(null));
    foreach (['2', 2, ['bob'], [0], [2, null], ['x' => ['y']]] as $bad) {
        assertSame(400, poznoteShareAllowedUsersInput($bad)['status'] ?? null, json_encode($bad));
    }
});

test('a folder page does not hand out a link that gives more than the folder', function () {
    $throughFolder = '/public_note.php?id=9&folder_token=F';
    $note = ['id' => 9, 'token' => 'T', 'password' => null, 'allowed_users' => null];
    assertSame($throughFolder, poznotePublicFolderNoteUrl(['access_mode' => 'edit'] + $note, 'F', 'read_only'));
    assertSame($throughFolder, poznotePublicFolderNoteUrl(['access_mode' => 'full'] + $note, 'F', 'read_only'));
    assertSame('/T?folder_token=F', poznotePublicFolderNoteUrl(['access_mode' => 'read_only'] + $note, 'F', 'read_only'));
    assertSame('/T?folder_token=F', poznotePublicFolderNoteUrl(['access_mode' => 'edit'] + $note, 'F', 'edit'));
    assertSame('/T?folder_token=F', poznotePublicFolderNoteUrl(['access_mode' => 'edit', 'password' => 'h'] + $note, 'F', 'read_only'), 'it asks for its own password');
    assertSame($throughFolder, poznotePublicFolderNoteUrl(['token' => null] + $note, 'F', 'edit'), 'no link of its own');
});

test('the titles of a closed subfolder are not listed, one line leads to its share', function () {
    $notes = [
        ['id' => 1, 'heading' => 'Public', 'folder_id' => 1, 'icon' => 'x'],
        ['id' => 2, 'heading' => 'Secret A', 'folder_id' => 2, 'icon' => 'x'],
        ['id' => 3, 'heading' => 'Secret B', 'folder_id' => 3, 'icon' => 'x'],
        ['id' => 4, 'heading' => 'Waived', 'folder_id' => 2, 'icon' => 'x'],
    ];
    $closed = ['folder_id' => 2, 'token' => 'locked', 'gate' => 'password'];
    $shown = poznotePublicFolderHideClosedNotes($notes, [2 => $closed, 3 => $closed], fn (int $id): bool => $id === 4, ['password' => 'Locked', 'login' => 'Login']);
    assertSame(['Public', 'Locked', 'Waived'], array_column($shown, 'heading'));
    assertSame(['/public_folder.php?token=locked'], array_column($shown, 'closed_url'));
    assertSame(null, $shown[1]['icon'], 'nothing of the note it stands for');

    $named = ['gate' => 'login'] + $closed;
    $shown = poznotePublicFolderHideClosedNotes($notes, [2 => $named, 3 => $named], fn (int $id): bool => $id === 4, ['password' => 'Locked', 'login' => 'Login']);
    assertSame(['Public', 'Login'], array_column($shown, 'heading'), 'a waived password does not open a folder for named users');
});

test('a subfolder left out of a share takes all it holds with it, and only through that share', function () {
    $con = new PDO('sqlite::memory:');
    $con->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $con->exec('CREATE TABLE folders (id INTEGER PRIMARY KEY, parent_id INTEGER)');
    $con->exec('CREATE TABLE entries (id INTEGER PRIMARY KEY, folder_id INTEGER)');
    $con->exec('CREATE TABLE shared_notes (note_id INTEGER, access_mode TEXT, disabled INTEGER)');
    // 1 > 2 (left out) > 3, 1 > 4, and 5 and 6 inside each other
    $con->exec('INSERT INTO folders VALUES (1, NULL), (2, 1), (3, 2), (4, 1), (5, 6), (6, 5)');
    $con->exec('INSERT INTO entries VALUES (10, 1), (20, 2), (30, 3), (40, 4), (41, 4)');
    assertSame([], poznoteFoldersBlockedFromShare($con, 1), 'a database without the column');

    $con->exec('ALTER TABLE folders ADD COLUMN share_blocked INTEGER DEFAULT 0');
    $con->exec('UPDATE folders SET share_blocked = 1 WHERE id IN (2, 5)');
    $con->exec('INSERT INTO shared_notes VALUES (41, NULL, 1)');
    $blocked = poznoteFoldersBlockedFromShare($con, 1);
    sort($blocked);
    assertSame([2, 3], $blocked);
    assertSame([], poznoteFoldersBlockedFromShare($con, 2), 'its own share is not concerned');
    assertSame([5, 6], array_values(array_unique(poznoteFoldersBlockedFromShare($con, 6))), 'a loop ends');

    $outcome = [];
    foreach ([10, 20, 30, 40, 41] as $noteId) {
        $outcome[$noteId] = poznoteNoteBlockedFromFolderShare($con, $noteId, 1);
    }
    assertSame([10 => false, 20 => true, 30 => true, 40 => false, 41 => true], $outcome, 'the last one was left out by itself');
    assertSame(false, poznoteNoteBlockedFromFolderShare($con, 30, 2));
});
