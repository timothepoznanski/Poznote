<?php
/**
 * What the visitor of a public share may open.
 *
 * A note is reached three ways (its page, its files, the public write API)
 * and shown a fourth (embedded in another note). They all ask the same
 * question about the folders around the note, here, so a door cannot forget
 * a password another one asks for.
 *
 * The session is only read: a caller that may need it starts it first.
 */

/** Deeper than any real tree; stops the climb in a tree that loops. */
const POZNOTE_FOLDER_CLIMB_MAX_DEPTH = 64;

/**
 * What the session keeps once a visitor typed a share's password: a
 * fingerprint of the stored hash, not a plain "yes", so changing the password
 * (or giving the link to another share) closes the door again.
 */
function poznoteShareUnlockMark(string $passwordHash): string {
    return hash('sha256', $passwordHash);
}

function poznoteRememberShareUnlock(string $sessionKey, string $passwordHash): void {
    $_SESSION[$sessionKey] = poznoteShareUnlockMark($passwordHash);
}

/** Whether this visitor already typed the password $passwordHash stands for. */
function poznoteShareIsUnlocked(string $sessionKey, ?string $passwordHash): bool {
    if ((string)$passwordHash === '') {
        return false;
    }
    $mark = $_SESSION[$sessionKey] ?? null;
    return is_string($mark) && hash_equals(poznoteShareUnlockMark((string)$passwordHash), $mark);
}

/**
 * The hash to store for a share password. The share dialog sends the current
 * password back on every save: the stored hash is then kept, or saving
 * anything else would lock out the visitors who already typed it.
 *
 * @param array<int,string|null> $existingHashes
 */
function poznoteSharePasswordHash(string $password, array $existingHashes = []): ?string {
    if ($password === '') {
        return null;
    }
    foreach ($existingHashes as $hash) {
        if (is_string($hash) && $hash !== '' && password_verify($password, $hash)) {
            return $hash;
        }
    }
    return password_hash($password, PASSWORD_DEFAULT);
}

/**
 * The accounts a share is restricted to, [] when it is open to anyone.
 *
 * @param mixed $stored the allowed_users column (JSON), or an array
 * @return int[]
 */
function poznoteShareAllowedUserIds($stored): array {
    $ids = is_array($stored) ? $stored : json_decode((string)$stored, true);
    return is_array($ids) ? array_values(array_unique(array_map('intval', $ids))) : [];
}

/**
 * Read `allowed_users` from the body of a share request (creation and
 * update). A value that is not a list of user ids is an error: read as "no
 * restriction", it would open to anyone a share meant for a few.
 *
 * @param mixed $value
 * @return array{ids: int[]}|array{status: int, error: string} no ids = open to anyone
 */
function poznoteShareAllowedUsersInput($value): array {
    if ($value === null || $value === [] || $value === '') {
        return ['ids' => []];
    }
    $ids = [];
    foreach (is_array($value) ? $value : [null] as $id) {
        if (!(is_int($id) || (is_string($id) && ctype_digit($id))) || (int)$id <= 0) {
            return ['status' => 400, 'error' => 'allowed_users must be a list of user ids'];
        }
        $ids[] = (int)$id;
    }
    if (function_exists('poznoteCanTargetOtherUsers') && !poznoteCanTargetOtherUsers()) {
        return ['status' => 403, 'error' => 'Sharing with specific users is disabled on this instance'];
    }
    return ['ids' => array_values(array_unique($ids))];
}

/**
 * The nearest folder, from $folderId up, whose share asks for a password or
 * for named users: ['folder_id', 'token', 'password', 'allowed_users'], or
 * null when nothing protects this place.
 */
function poznoteProtectedFolderAbove(PDO $con, int $folderId): ?array {
    if ($folderId <= 0) {
        return null;
    }
    $stmt = $con->prepare(
        'WITH RECURSIVE folder_path(id, parent_id, depth) AS (
            SELECT f.id, f.parent_id, 0
            FROM folders f
            WHERE f.id = ?
            UNION ALL
            SELECT parent.id, parent.parent_id, folder_path.depth + 1
            FROM folders parent
            INNER JOIN folder_path ON folder_path.parent_id = parent.id
            WHERE folder_path.depth < ' . POZNOTE_FOLDER_CLIMB_MAX_DEPTH . '
        )
        SELECT sf.folder_id, sf.token, sf.password, sf.allowed_users
        FROM folder_path
        INNER JOIN shared_folders sf ON sf.folder_id = folder_path.id
        WHERE (sf.password IS NOT NULL AND sf.password != "")
           OR (sf.allowed_users IS NOT NULL AND sf.allowed_users != "")
        ORDER BY folder_path.depth ASC
        LIMIT 1'
    );
    $stmt->execute([$folderId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** The same for the folder a note sits in. */
function poznoteProtectedFolderOfNote(PDO $con, int $noteId): ?array {
    $stmt = $con->prepare('SELECT folder_id FROM entries WHERE id = ? AND trash = 0');
    $stmt->execute([$noteId]);
    return poznoteProtectedFolderAbove($con, (int)$stmt->fetchColumn());
}

/**
 * Whether the visitor passes the protection of a folder
 * (poznoteProtectedFolderAbove()): 'ok', or what is missing, 'login',
 * 'denied' (signed in as somebody else) or 'password'.
 *
 * $visitor, all optional:
 * - 'owner_id': the account the notes belong to, always let in
 * - 'viewer_id': the person signed in, null for nobody
 * - 'restriction_passed': they were already let in by name on the share they
 *   came through, which stands for the folder's name list and password
 * - 'password_waived': the owner opened this one note without the folder's
 *   password (never waives the name list)
 * - 'folder_token', 'folder_password': the folder share they came through,
 *   whose own password opens the folders below it too
 */
function poznoteShareFolderGate(?array $protected, array $visitor): string {
    if ($protected === null || !empty($visitor['restriction_passed'])) {
        return 'ok';
    }

    $allowedIds = poznoteShareAllowedUserIds($protected['allowed_users'] ?? null);
    if ($allowedIds !== []) {
        $viewerId = $visitor['viewer_id'] ?? null;
        if ($viewerId === null) {
            return 'login';
        }
        $isOwner = isset($visitor['owner_id']) && (int)$viewerId === (int)$visitor['owner_id'];
        return $isOwner || in_array((int)$viewerId, $allowedIds, true) ? 'ok' : 'denied';
    }

    $hash = (string)($protected['password'] ?? '');
    if ($hash === '' || (string)($protected['token'] ?? '') === '' || !empty($visitor['password_waived'])) {
        return 'ok';
    }
    if (poznoteShareIsUnlocked('public_folder_auth_' . $protected['token'], $hash)) {
        return 'ok';
    }
    $folderToken = (string)($visitor['folder_token'] ?? '');
    if ($folderToken !== '' && poznoteShareIsUnlocked('public_folder_auth_' . $folderToken, (string)($visitor['folder_password'] ?? ''))) {
        return 'ok';
    }
    return 'password';
}

/**
 * The folders below a shared folder that its owner left out of the share (the
 * Revoke button of a subfolder on the Shares page, folders.share_blocked),
 * with everything they hold. A share of their own is not concerned: only the
 * way in through $sharedFolderId is closed.
 *
 * @return int[]
 */
function poznoteFoldersBlockedFromShare(PDO $con, int $sharedFolderId): array {
    // Another account's database may not have the column yet: nobody can have
    // blocked anything there
    $columns = array_column($con->query('PRAGMA table_info(folders)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('share_blocked', $columns, true)) {
        return [];
    }
    // UNION, not UNION ALL: a tree that loops ends too
    $stmt = $con->prepare(
        'WITH RECURSIVE tree(id, blocked) AS (
            SELECT id, 0 FROM folders WHERE id = ?
            UNION
            SELECT f.id, MAX(tree.blocked, COALESCE(f.share_blocked, 0))
            FROM folders f INNER JOIN tree ON f.parent_id = tree.id
        ) SELECT DISTINCT id FROM tree WHERE blocked = 1'
    );
    $stmt->execute([$sharedFolderId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Whether the owner closed the way to this note through the share of
 * $sharedFolderId: the note itself was left out of it, or a subfolder
 * around it.
 */
function poznoteNoteBlockedFromFolderShare(PDO $con, int $noteId, int $sharedFolderId): bool {
    $stmt = $con->prepare('SELECT 1 FROM shared_notes WHERE note_id = ? AND access_mode IS NULL AND COALESCE(disabled, 0) = 1');
    $stmt->execute([$noteId]);
    if ($stmt->fetchColumn()) {
        return true;
    }
    $stmt = $con->prepare('SELECT folder_id FROM entries WHERE id = ?');
    $stmt->execute([$noteId]);
    return in_array((int)$stmt->fetchColumn(), poznoteFoldersBlockedFromShare($con, $sharedFolderId), true);
}

/**
 * Address of a note listed on the page of a shared folder.
 *
 * A note with a public link of its own used to be listed under that link,
 * which handed it to every visitor of the folder, even when it lets people
 * edit the note and the folder does not. It is now listed under that link
 * only when it gives nothing more than the folder: it asks for a password or
 * a name, or its rights do not go further.
 *
 * @param array<string,mixed> $note id, token, password, allowed_users, access_mode of its own share
 */
function poznotePublicFolderNoteUrl(array $note, string $folderToken, string $folderAccessMode, string $baseUrl = ''): string {
    $ownToken = (string)($note['token'] ?? '');
    $protected = !empty($note['password']) || poznoteShareAllowedUserIds($note['allowed_users'] ?? null) !== [];
    $givesNoMore = $folderAccessMode === 'edit' || ($note['access_mode'] ?? '') === 'read_only';
    if ($ownToken !== '' && ($protected || $givesNoMore)) {
        return $baseUrl . '/' . $ownToken . '?folder_token=' . $folderToken;
    }
    return $baseUrl . '/public_note.php?id=' . (int)$note['id'] . '&folder_token=' . $folderToken;
}

/**
 * The notes to list on the page of a shared folder, without those of the
 * subfolders this visitor has not passed: one entry per closed subfolder
 * takes their place, leading to its own share ('closed_url').
 *
 * @param array<int,array<string,mixed>> $notes
 * @param array<int,array<string,mixed>> $closedFolders folder id => the
 *        protected folder above it (poznoteProtectedFolderAbove()) and 'gate'
 * @param callable(int):bool $passwordWaived whether a note opens without it
 * @param array{password:string, login:string} $labels
 */
function poznotePublicFolderHideClosedNotes(array $notes, array $closedFolders, callable $passwordWaived, array $labels): array {
    $shown = [];
    foreach ($notes as $note) {
        $closed = $closedFolders[(int)$note['folder_id']] ?? null;
        if ($closed === null || ($closed['gate'] === 'password' && $passwordWaived((int)$note['id']))) {
            $shown[] = $note;
            continue;
        }
        $key = 'closed-' . (int)$closed['folder_id'];
        $shown[$key] = [
            'id' => 0,
            'heading' => $labels[$closed['gate'] === 'password' ? 'password' : 'login'],
            'folder_id' => (int)$closed['folder_id'],
            'closed_url' => '/public_folder.php?token=' . rawurlencode((string)$closed['token']),
        ] + array_fill_keys(array_keys($note), null);
    }
    return array_values($shown);
}
