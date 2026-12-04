<?php
/**
 * Transfer a note, or a folder with everything in it, to another account of
 * the same instance (asked by the dev, 2026-11-30).
 *
 * Every account has its own SQLite database, its own note files and its own
 * attachment storage, so a transfer is a copy into the recipient's account
 * followed, for a move, by the original going to the sender's trash (where it
 * can still be restored). What arrives lands in a "Received from <sender>"
 * folder at the root of the recipient's default workspace, and one line in
 * the recipient's bell says so.
 *
 * What travels: title, content, type, tags, icon and colours, width, title
 * size and colour, the lock, the creation and modification dates, the
 * attachments (files copied into the recipient's storage, same attachment
 * ids), and for a folder its subfolders with their icon, colours and Kanban
 * settings. What does not: public share links (the tokens are the sender's),
 * reminders, snapshots and revisions, favorite, pinned, speed dial and
 * offline marks, the diary flag of a folder and a Kanban background image.
 *
 * Links: a link between two notes (or to a folder) moved together is pointed
 * at the new copy. A link to a note or folder that stays behind would open,
 * in the recipient's account, whatever happens to carry that id there, so it
 * becomes plain text (its label, or for a bare address the sender's title).
 * [[Title]] references are left alone: they resolve by title.
 *
 * The pure part (link and attachment-address rewriting) is at the top and
 * covered by tests/account-transfer.test.php; the database part follows.
 */

if (!defined('POZNOTE_TRANSFER_MAX_NOTES')) {
    // One request copies everything: a folder bigger than this is refused
    // rather than left half-copied by a proxy timeout.
    define('POZNOTE_TRANSFER_MAX_NOTES', 2000);
}

// ---------------------------------------------------------------------------
// Pure helpers
// ---------------------------------------------------------------------------

/** Placeholder wrapping a rewritten id so later passes leave it alone. */
const POZNOTE_TRANSFER_MARK = "\x01";

/**
 * The note id an internal link address points at, or null. Accepts the forms
 * Poznote writes (index.php?note=12, with or without workspace, ?note=12) and
 * an absolute address ending in /index.php?...note=12, whatever the host.
 */
function poznoteTransferLinkNoteId(string $url): ?int
{
    $value = html_entity_decode($url, ENT_QUOTES, 'UTF-8');
    if (preg_match('#(?:^|/)index\.php\?(?:[^\s\#]*&)?note=(\d+)(?:[&\#]|$)#', $value, $m)
        || preg_match('#^\?(?:[^\s\#]*&)?note=(\d+)(?:[&\#]|$)#', $value, $m)) {
        return (int)$m[1];
    }
    return null;
}

/** The folder id of an index.php?kanban=<id> link address, or null. */
function poznoteTransferLinkFolderId(string $url): ?int
{
    $value = html_entity_decode($url, ENT_QUOTES, 'UTF-8');
    if (preg_match('#(?:^|/)index\.php\?(?:[^\s\#]*&)?kanban=(\d+)(?:[&\#]|$)#', $value, $m)) {
        return (int)$m[1];
    }
    return null;
}

/**
 * Rewrite one piece of text (a note's Markdown, a drawing's HTML or a task's
 * text).
 *
 * @param string $text
 * @param bool   $html          true when $text is HTML (escape what is inserted)
 * @param array<int,int>    $noteMap   old note id => new note id
 * @param array<int,int>    $folderMap old folder id => new folder id
 * @param array<int,string> $noteTitles sender's titles of linked notes, used
 *                          for a bare address to a note that stays behind
 */
function poznoteTransferRewriteText(string $text, bool $html, array $noteMap, array $folderMap, array $noteTitles): string
{
    if ($text === '' || (strpos($text, 'note=') === false && strpos($text, 'kanban=') === false
        && strpos($text, 'data-note-id') === false)) {
        return $text;
    }
    $mark = POZNOTE_TRANSFER_MARK;

    // Where a link points, after the transfer: [kind, new id] or null when it
    // points at something left behind, false when it is not internal.
    $resolve = static function (string $url) use ($noteMap, $folderMap) {
        $noteId = poznoteTransferLinkNoteId($url);
        if ($noteId !== null) {
            return isset($noteMap[$noteId]) ? ['note', $noteMap[$noteId]] : null;
        }
        $folderId = poznoteTransferLinkFolderId($url);
        if ($folderId !== null) {
            return isset($folderMap[$folderId]) ? ['kanban', $folderMap[$folderId]] : null;
        }
        return false;
    };
    $newAddress = static function (array $target) use ($mark): string {
        return 'index.php?' . $target[0] . '=' . $mark . $target[1] . $mark;
    };

    // 1. HTML anchors, as raw HTML inside Markdown or in a drawing's HTML
    $text = (string)preg_replace_callback('#<a\b([^>]*)>(.*?)</a\s*>#is', static function (array $m) use ($resolve, $newAddress, $noteMap, $mark) {
        $attrs = $m[1];
        $href = null;
        if (preg_match('#\bhref\s*=\s*(["\'])(.*?)\1#is', $attrs, $hm)) {
            $href = $hm[2];
        }
        $target = $href !== null ? $resolve($href) : false;
        if ($target === false && preg_match('#\bdata-note-id\s*=\s*(["\'])(\d+)\1#i', $attrs, $dm)) {
            $old = (int)$dm[2];
            $target = isset($noteMap[$old]) ? ['note', $noteMap[$old]] : null;
        }
        if ($target === false) {
            return $m[0];
        }
        if ($target === null) {
            return $m[2];
        }
        if ($href !== null) {
            $attrs = (string)preg_replace('#\bhref\s*=\s*(["\']).*?\1#is', 'href="' . $newAddress($target) . '"', $attrs, 1);
        }
        if ($target[0] === 'note') {
            $attrs = (string)preg_replace('#\bdata-note-id\s*=\s*(["\'])\d+\1#i', 'data-note-id="' . $mark . $target[1] . $mark . '"', $attrs);
        }
        return '<a' . $attrs . '>' . $m[2] . '</a>';
    }, $text);

    // 2. Markdown links (not images)
    $text = (string)preg_replace_callback('#(?<!!)\[((?:[^\[\]\\\\]|\\\\.)*)\]\(\s*<?([^()\s<>]+)>?((?:\s+"[^"]*")?)\s*\)#', static function (array $m) use ($resolve, $newAddress) {
        $target = $resolve($m[2]);
        if ($target === false) {
            return $m[0];
        }
        if ($target === null) {
            return $m[1];
        }
        return '[' . $m[1] . '](' . $newAddress($target) . $m[3] . ')';
    }, $text);

    // 3. Bare addresses left: in text, or in attributes other than an anchor's
    $text = (string)preg_replace_callback('#(?:https?://[^\s"\'<>()]*?/)?index\.php\?[^\s"\'<>()]*?\b(note|kanban)=(\d+)(?:[&\#][^\s"\'<>()]*[^\s"\'<>().,;:!?])?#i', static function (array $m) use ($noteMap, $folderMap, $noteTitles, $html, $newAddress) {
        $old = (int)$m[2];
        if (strtolower($m[1]) === 'note') {
            if (isset($noteMap[$old])) {
                return $newAddress(['note', $noteMap[$old]]);
            }
            $title = (string)($noteTitles[$old] ?? '');
        } else {
            if (isset($folderMap[$old])) {
                return $newAddress(['kanban', $folderMap[$old]]);
            }
            $title = '';
        }
        return $html ? htmlspecialchars($title, ENT_QUOTES, 'UTF-8') : $title;
    }, $text);

    return str_replace($mark, '', $text);
}

/**
 * Rewrite a whole note for its new home: attachment addresses and links.
 *
 * Attachment addresses /api/v1/notes/<old>/attachments/<id> follow the note
 * they belong to when it moves too (attachment ids are kept), and stay as
 * they are otherwise (the address then simply finds nothing).
 *
 * @param array<int,int>    $noteMap
 * @param array<int,int>    $folderMap
 * @param array<int,string> $noteTitles
 */
function poznoteTransferRewriteContent(string $content, string $type, array $noteMap, array $folderMap, array $noteTitles): string
{
    if ($content === '') {
        return $content;
    }

    $content = (string)preg_replace_callback('#(/api/v1/notes/)(\d+)(/attachments/)#', static function (array $m) use ($noteMap) {
        $old = (int)$m[2];
        return isset($noteMap[$old]) ? $m[1] . $noteMap[$old] . $m[3] : $m[0];
    }, $content);

    if ($type === 'excalidraw') {
        return $content;
    }

    if ($type === 'tasklist') {
        $data = json_decode($content, true);
        if (!is_array($data)) {
            return $content;
        }
        $walk = static function ($value) use (&$walk, $noteMap, $folderMap, $noteTitles) {
            if (is_string($value)) {
                return poznoteTransferRewriteText($value, false, $noteMap, $folderMap, $noteTitles);
            }
            if (is_array($value)) {
                foreach ($value as $k => $v) {
                    $value[$k] = $walk($v);
                }
            }
            return $value;
        };
        $encoded = json_encode($walk($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $encoded === false ? $content : $encoded;
    }

    return poznoteTransferRewriteText($content, $type !== 'markdown', $noteMap, $folderMap, $noteTitles);
}

/**
 * The note ids a note's content links to (to fetch the sender's titles of
 * the ones that stay behind).
 *
 * @return int[]
 */
function poznoteTransferLinkedNoteIds(string $content): array
{
    $ids = [];
    if (preg_match_all('#\bnote=(\d+)#', $content, $m)) {
        foreach ($m[1] as $id) {
            $ids[(int)$id] = true;
        }
    }
    if (preg_match_all('#data-note-id\s*=\s*["\'](\d+)#', $content, $m)) {
        foreach ($m[1] as $id) {
            $ids[(int)$id] = true;
        }
    }
    return array_keys($ids);
}

/** $base, or "$base (1)", "$base (2)"... whichever $taken does not hold. */
function poznoteTransferUniqueName(string $base, callable $taken, string $pattern = '%s (%d)'): string
{
    if (!$taken($base)) {
        return $base;
    }
    for ($i = 1; $i < 10000; $i++) {
        $candidate = sprintf($pattern, $base, $i);
        if (!$taken($candidate)) {
            return $candidate;
        }
    }
    return $base . ' (' . uniqid() . ')';
}

/**
 * Why this request may not transfer anything, or null when it may. Shared by
 * the controller and the move dialogs that decide whether to offer the
 * "To another account" choice. Every account owner may transfer; what an
 * administrator gets on top is the list of accounts, a delivery report and
 * the choice to move rather than copy (poznoteTransferRevealsRecipients()).
 *
 * @return array{status:int,error:string,code:string}|null
 */
function poznoteTransferRefusal(): ?array
{
    if (function_exists('isSharedWorkspaceScopeActive') && isSharedWorkspaceScopeActive()) {
        return ['status' => 403, 'error' => 'Notes of a shared workspace cannot be transferred.', 'code' => 'shared_workspace'];
    }
    $owned = function_exists('isActiveAccountOwnedForApiRequest')
        ? isActiveAccountOwnedForApiRequest()
        : (function_exists('isActiveAccountOwnedByAuthenticatedUser') && isActiveAccountOwnedByAuthenticatedUser());
    if (!$owned) {
        return ['status' => 403, 'error' => 'Only the owner of this account can transfer its notes.', 'code' => 'not_account_owner'];
    }
    return null;
}

/**
 * Whether the person sending may learn about other accounts: administrators
 * pick the recipient in a list and are told whether the transfer arrived.
 * Anyone else types a name and gets the same answer whether an account goes
 * by it or not, so the transfer cannot be used to find out who has an
 * account; for the same reason they can only send a copy (a move would show
 * the answer by the original leaving or staying).
 */
function poznoteTransferRevealsRecipients(): bool
{
    if (function_exists('isRequestActorAdmin')) {
        return isRequestActorAdmin();
    }
    return function_exists('isCurrentUserAdmin') && isCurrentUserAdmin();
}

/**
 * Whether the move dialogs should offer "To another account": the request
 * may transfer, and the instance has another active account to send to.
 */
function poznoteTransferAvailable(): bool
{
    static $available = null;
    if ($available !== null) {
        return $available;
    }
    $available = false;
    require_once __DIR__ . '/../users/db_master.php';
    if (poznoteTransferRefusal() !== null || !function_exists('getAllUserProfiles')) {
        return $available;
    }
    $available = count(getAllUserProfiles()) > 1;
    return $available;
}

/**
 * The account a typed name designates: the exact username, else the one
 * username that matches it whatever the case. Null when none (or several)
 * do. Inactive accounts are returned too; the caller decides.
 */
function poznoteTransferFindAccountByName(string $name): ?array
{
    $name = trim($name);
    if ($name === '') {
        return null;
    }
    $exact = getUserProfileByUsername($name);
    if ($exact !== null) {
        return $exact;
    }
    try {
        $stmt = getMasterConnection()->prepare('SELECT id FROM users WHERE username = ? COLLATE NOCASE LIMIT 2');
        $stmt->execute([$name]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {
        return null;
    }
    return count($ids) === 1 ? getUserProfileById((int)$ids[0]) : null;
}

// ---------------------------------------------------------------------------
// Database side
// ---------------------------------------------------------------------------

/**
 * Open another account's database exactly as a request of that account would:
 * db_connect.php creates it if it has never been opened and brings its schema
 * up to date, which a transfer needs since the recipient may not have signed
 * in since the last update.
 *
 * db_connect.php works on globals (the connection, the active user id) and
 * the helpers it calls read them, so they are pointed at the recipient for
 * the duration of the include and put back afterwards, along with the
 * settings cache. The session is closed first: db_connect.php syncs the
 * signed-in person's language and sign-out delay into an active session,
 * and those must stay the sender's.
 */
function poznoteOpenAccountDatabase(int $userId): PDO
{
    global $con, $activeUserId, $forcePublicTokenRouting, $dbPath, $userDataManager;

    // Cache the sender's language before the swap, so the rest of this
    // request (error messages) keeps answering in it.
    if (function_exists('getUserLanguage')) {
        getUserLanguage();
    }

    $saved = [
        'con' => $con ?? null,
        'activeUserId' => $activeUserId ?? null,
        'force' => $forcePublicTokenRouting ?? null,
        'dbPath' => $dbPath ?? null,
        'udm' => $userDataManager ?? null,
        'session_user' => $_SESSION['user_id'] ?? null,
    ];
    $settingsCache = function_exists('poznoteSettingsCacheRef') ? poznoteSettingsCacheRef() : null;

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    $target = null;
    try {
        $_SESSION['user_id'] = $userId;
        if (function_exists('poznoteResetSettingsCache')) {
            poznoteResetSettingsCache();
        }
        require dirname(__DIR__) . '/db_connect.php';
        $target = $con;
    } finally {
        $con = $saved['con'];
        $activeUserId = $saved['activeUserId'];
        $forcePublicTokenRouting = $saved['force'];
        $dbPath = $saved['dbPath'];
        $userDataManager = $saved['udm'];
        if ($saved['session_user'] === null) {
            unset($_SESSION['user_id']);
        } else {
            $_SESSION['user_id'] = $saved['session_user'];
        }
        if (function_exists('poznoteSettingsCacheRef')) {
            $ref = &poznoteSettingsCacheRef();
            $ref = $settingsCache;
        }
    }

    if (!$target instanceof PDO) {
        throw new RuntimeException('Cannot open the recipient\'s database');
    }
    return $target;
}

/** A setting of the account behind $pdo, or $default. */
function poznoteTransferSetting(PDO $pdo, string $key, ?string $default = null): ?string
{
    try {
        $stmt = $pdo->prepare('SELECT value FROM settings WHERE key = ?');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        return $value === false ? $default : (string)$value;
    } catch (Exception $e) {
        return $default;
    }
}

/**
 * The workspace a transfer lands in: the recipient's default workspace when
 * it names one, else the last one they opened, else their first workspace.
 */
function poznoteTransferTargetWorkspace(PDO $dst): string
{
    $exists = static function (string $name) use ($dst): bool {
        if ($name === '') {
            return false;
        }
        $stmt = $dst->prepare('SELECT COUNT(*) FROM workspaces WHERE name = ?');
        $stmt->execute([$name]);
        return (int)$stmt->fetchColumn() > 0;
    };

    $default = (string)poznoteTransferSetting($dst, 'default_workspace', '');
    if ($default !== '' && $default !== '__last_opened__'
        && (!defined('POZNOTE_DEFAULT_WORKSPACE_LAST_OPENED_DEVICE') || $default !== POZNOTE_DEFAULT_WORKSPACE_LAST_OPENED_DEVICE)
        && $exists($default)) {
        return $default;
    }
    $last = (string)poznoteTransferSetting($dst, 'last_opened_workspace', '');
    if ($exists($last)) {
        return $last;
    }
    $order = function_exists('poznoteWorkspaceOrderBy') ? poznoteWorkspaceOrderBy($dst) : 'name';
    $first = $dst->query('SELECT name FROM workspaces ORDER BY ' . $order . ' LIMIT 1')->fetchColumn();
    if ($first !== false && (string)$first !== '') {
        return (string)$first;
    }
    $dst->exec("INSERT OR IGNORE INTO workspaces (name) VALUES ('Poznote')");
    return 'Poznote';
}

/** Id of the folder $name under $parentId (null = root) of $workspace, or null. */
function poznoteTransferFindFolder(PDO $pdo, string $name, string $workspace, ?int $parentId): ?int
{
    if ($parentId === null) {
        $stmt = $pdo->prepare('SELECT id FROM folders WHERE name = ? AND workspace = ? AND parent_id IS NULL LIMIT 1');
        $stmt->execute([$name, $workspace]);
    } else {
        $stmt = $pdo->prepare('SELECT id FROM folders WHERE name = ? AND workspace = ? AND parent_id = ? LIMIT 1');
        $stmt->execute([$name, $workspace, $parentId]);
    }
    $id = $stmt->fetchColumn();
    return $id === false ? null : (int)$id;
}

/**
 * Quota check for the recipient, the rules of lib/quotas.php applied to that
 * account instead of the active one: administrators are exempt, the limits
 * are the global ones unless the account has its own.
 *
 * @return string|null an error message, or null when the transfer fits
 */
function poznoteTransferCheckRecipientQuota(PDO $dst, int $dstUserId, array $dstProfile, int $newNotes, int $bytes, int $attachmentBytes): ?string
{
    if (!empty($dstProfile['is_admin'])) {
        return null;
    }
    $maxNotes = max(0, (int)getGlobalSetting('user_max_notes', '0'));
    $maxStorageMb = max(0, (int)getGlobalSetting('user_max_storage_mb', '0'));
    $maxS3Mb = max(0, (int)getGlobalSetting('user_max_storage_s3_mb', '0'));
    if (function_exists('getUserQuotaOverrides')) {
        $overrides = getUserQuotaOverrides($dstUserId);
        if (($overrides['max_notes'] ?? null) !== null) {
            $maxNotes = max(0, (int)$overrides['max_notes']);
        }
        if (($overrides['max_storage_mb'] ?? null) !== null) {
            $maxStorageMb = max(0, (int)$overrides['max_storage_mb']);
        }
        if (($overrides['max_storage_s3_mb'] ?? null) !== null) {
            $maxS3Mb = max(0, (int)$overrides['max_storage_s3_mb']);
        }
    }

    if ($maxNotes > 0) {
        $count = (int)$dst->query('SELECT COUNT(*) FROM entries')->fetchColumn();
        if ($count + $newNotes > $maxNotes) {
            return t('transfer.errors.recipient_note_quota', ['max' => $maxNotes],
                'The recipient has reached their note limit ({{max}} notes).');
        }
    }

    $remote = AttachmentStorage::forUser($dstUserId)->isRemote();
    $localBytes = $remote ? $bytes - $attachmentBytes : $bytes;
    if ($maxStorageMb > 0 && $localBytes > 0) {
        $used = 0;
        $dataManager = new UserDataManager($dstUserId);
        foreach ([dirname($dataManager->getUserDatabasePath()), $dataManager->getUserEntriesPath(), $dataManager->getUserAttachmentsPath()] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            try {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
                foreach ($it as $file) {
                    if ($file->isFile()) {
                        $used += $file->getSize();
                    }
                }
            } catch (Exception $e) {
                // Unreadable directory: counted as empty, like lib/quotas.php
            }
        }
        if ($used + $localBytes > $maxStorageMb * 1024 * 1024) {
            return t('transfer.errors.recipient_storage_quota', ['max' => $maxStorageMb],
                'The recipient does not have enough storage left ({{max}} MB allowed).');
        }
    }
    if ($remote && $maxS3Mb > 0 && $attachmentBytes > 0) {
        $used = 0;
        foreach ($dst->query("SELECT attachments FROM entries WHERE attachments IS NOT NULL AND attachments != '' AND attachments != '[]'") as $row) {
            foreach ((json_decode((string)$row['attachments'], true) ?: []) as $attachment) {
                $used += (int)($attachment['file_size'] ?? 0);
            }
        }
        if ($used + $attachmentBytes > $maxS3Mb * 1024 * 1024) {
            return t('transfer.errors.recipient_storage_quota', ['max' => $maxS3Mb],
                'The recipient does not have enough storage left ({{max}} MB allowed).');
        }
    }
    return null;
}

/**
 * The whole transfer.
 *
 * @param PDO    $src         the sender's database (the active account)
 * @param int    $srcUserId   the sender's account id
 * @param array  $recipient   ['id' => int] or ['username' => string]
 * @param string $kind        'note' or 'folder'
 * @param int    $id          the note or folder id in the sender's account
 * @param string $mode        'move' or 'copy'
 * @param int    $lockHolderUserId the signed-in person, for edit locks
 * @param bool   $reveal      whether the sender may learn if the recipient
 *                            exists and got it (poznoteTransferRevealsRecipients());
 *                            otherwise every outcome that depends on the
 *                            recipient answers the same "sent" body
 * @return array ['status' => HTTP status, 'body' => response payload]
 */
function poznoteTransferToAccount(PDO $src, int $srcUserId, array $recipient, string $kind, int $id, string $mode, int $lockHolderUserId, bool $reveal = true): array
{
    $fail = static function (int $status, string $error, string $code) {
        return ['status' => $status, 'body' => ['success' => false, 'error' => $error, 'code' => $code]];
    };

    if (!in_array($mode, ['move', 'copy'], true)) {
        return $fail(400, "mode must be 'move' or 'copy'", 'invalid_mode');
    }
    if (!$reveal && $mode === 'move') {
        return $fail(403, t('transfer.errors.copy_only', [], 'Only an administrator can move a note to another account: send a copy instead.'), 'move_requires_admin');
    }

    // The recipient is looked up now but only reported on below, after
    // everything that depends on the sender alone: until then nothing in the
    // answer may tell whether the account exists.
    $typedName = isset($recipient['username']) ? trim((string)$recipient['username']) : '';
    if (isset($recipient['id']) && (int)$recipient['id'] > 0) {
        $dstProfile = getUserProfileById((int)$recipient['id']);
    } elseif ($typedName !== '') {
        $dstProfile = poznoteTransferFindAccountByName($typedName);
    } else {
        return $fail(400, t('transfer.errors.no_recipient', [], 'Name the account to send it to.'), 'invalid_recipient');
    }
    if ($dstProfile !== null && (int)$dstProfile['id'] === $srcUserId) {
        return $fail(400, t('transfer.errors.same_account', [], 'Choose another account than your own.'), 'invalid_recipient');
    }
    $dstUserId = $dstProfile !== null ? (int)$dstProfile['id'] : 0;
    $srcProfile = getUserProfileById($srcUserId);
    $senderName = (string)($srcProfile['username'] ?? ('#' . $srcUserId));

    // --- What leaves ---
    $noteColumns = 'id, heading, entry, tags, folder_id, workspace, type, attachments, icon, icon_color, color, content_width, '
        . 'title_color, title_size, display_order, kanban_order, kanban_completed, locked, created, updated, '
        . 'created_by_user_id, updated_by_user_id, updated_source, linked_note_id';
    $folders = [];       // old id => row, parents before children
    $notes = [];         // old id => row
    $rootTitle = '';
    $workspace = '';

    if ($kind === 'note') {
        $stmt = $src->prepare("SELECT $noteColumns FROM entries WHERE id = ? AND trash = 0");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return $fail(404, 'Note not found', 'not_found');
        }
        if ((string)$row['type'] === 'linked') {
            return $fail(400, t('transfer.errors.shortcut', [], 'A shortcut cannot be transferred: transfer the note it points to.'), 'shortcut');
        }
        $notes[(int)$row['id']] = $row;
        $rootTitle = (string)$row['heading'];
        $workspace = (string)$row['workspace'];
    } elseif ($kind === 'folder') {
        $stmt = $src->prepare('SELECT * FROM folders WHERE id = ?');
        $stmt->execute([$id]);
        $root = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$root) {
            return $fail(404, 'Folder not found', 'not_found');
        }
        $workspace = (string)$root['workspace'];
        $rootTitle = (string)$root['name'];
        $folders[(int)$root['id']] = $root;
        $queue = [(int)$root['id']];
        $childStmt = $src->prepare('SELECT * FROM folders WHERE parent_id = ? AND workspace = ? ORDER BY display_order, id');
        while ($queue) {
            $parent = array_shift($queue);
            $childStmt->execute([$parent, $workspace]);
            foreach ($childStmt->fetchAll(PDO::FETCH_ASSOC) as $child) {
                $cid = (int)$child['id'];
                if (!isset($folders[$cid])) {
                    $folders[$cid] = $child;
                    $queue[] = $cid;
                }
            }
        }
        $placeholders = implode(',', array_fill(0, count($folders), '?'));
        $stmt = $src->prepare("SELECT $noteColumns FROM entries WHERE trash = 0 AND workspace = ? AND folder_id IN ($placeholders) ORDER BY display_order, id");
        $stmt->execute(array_merge([$workspace], array_keys($folders)));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $notes[(int)$row['id']] = $row;
        }
    } else {
        return $fail(400, 'Unknown kind', 'invalid_kind');
    }

    // Everything a move puts in the trash, shortcuts left behind included
    $trashedIds = array_keys($notes);

    // A shortcut travels only with the note it points to
    $skippedShortcuts = 0;
    foreach ($notes as $nid => $row) {
        if ((string)$row['type'] === 'linked' && !isset($notes[(int)$row['linked_note_id']])) {
            unset($notes[$nid]);
            $skippedShortcuts++;
        }
    }

    if (count($notes) > POZNOTE_TRANSFER_MAX_NOTES) {
        return $fail(413, t('transfer.errors.too_many', ['max' => POZNOTE_TRANSFER_MAX_NOTES],
            'This folder holds more than {{max}} notes: transfer its subfolders one by one.'), 'too_many_notes');
    }

    // A move takes the notes away from whoever is editing them
    if ($mode === 'move') {
        foreach ($notes as $nid => $row) {
            $lock = getBlockingNoteEditLock($srcUserId, $nid, $lockHolderUserId);
            if ($lock !== null) {
                return $fail(423, t('transfer.errors.locked', ['title' => (string)$row['heading'], 'user' => describeNoteEditLockHolder($lock)],
                    '"{{title}}" is being edited by {{user}}: try again later, or send a copy.'), 'note_locked');
            }
        }
    }

    // Content (from the note files) and sizes
    $contents = [];
    $bytes = 0;
    $attachmentBytes = 0;
    foreach ($notes as $nid => $row) {
        $content = (string)($row['entry'] ?? '');
        $file = getEntryFilename($nid, (string)$row['type']);
        if (is_readable($file)) {
            $fileContent = file_get_contents($file);
            if ($fileContent !== false) {
                $content = $fileContent;
            }
        }
        $contents[$nid] = $content;
        $bytes += strlen($content);
        foreach ((json_decode((string)($row['attachments'] ?? ''), true) ?: []) as $attachment) {
            if (!poznoteAttachmentIsSnapshotOnly($attachment)) {
                $attachmentBytes += (int)($attachment['file_size'] ?? 0);
            }
        }
    }
    $bytes += $attachmentBytes;

    // Titles of the notes the content links to, for links that stay behind
    $linkedIds = [];
    foreach ($contents as $content) {
        foreach (poznoteTransferLinkedNoteIds($content) as $lid) {
            if (!isset($notes[$lid])) {
                $linkedIds[$lid] = true;
            }
        }
    }
    $noteTitles = [];
    if ($linkedIds) {
        $ids = array_keys($linkedIds);
        foreach (array_chunk($ids, 500) as $chunk) {
            $stmt = $src->prepare('SELECT id, heading FROM entries WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $noteTitles[(int)$r['id']] = (string)$r['heading'];
            }
        }
    }

    // What a sender who may not learn about other accounts is told, whatever
    // happened to the recipient: same keys, same values, delivered or not.
    $sent = static function () use ($mode, $kind, $typedName, $notes, $folders, $skippedShortcuts): array {
        return ['status' => 200, 'body' => [
            'success' => true,
            'mode' => $mode,
            'kind' => $kind,
            'delivery' => 'unconfirmed',
            'recipient' => ['username' => $typedName !== '' ? $typedName : null],
            'notes' => count($notes),
            'folders' => count($folders),
            'skipped_shortcuts' => $skippedShortcuts,
            'original_trashed' => false,
            'trashed_note_ids' => [],
            'warning' => null,
        ]];
    };

    if ($dstProfile === null || empty($dstProfile['active'])) {
        return $reveal
            ? $fail(404, t('transfer.errors.recipient_not_found', [], 'This account does not exist or is disabled.'), 'recipient_not_found')
            : $sent();
    }

    // --- Where it lands ---
    try {
        $dst = poznoteOpenAccountDatabase($dstUserId);
    } catch (Throwable $e) {
        error_log('transfer: cannot open account ' . $dstUserId . ': ' . $e->getMessage());
        if (!$reveal) {
            return $sent();
        }
        return $fail(500, t('transfer.errors.failed', [], 'The transfer failed. Nothing was changed.'), 'transfer_failed');
    }

    $quotaError = poznoteTransferCheckRecipientQuota($dst, $dstUserId, $dstProfile, count($notes), $bytes, $attachmentBytes);
    if ($quotaError !== null) {
        return $reveal ? $fail(403, $quotaError, 'recipient_quota') : $sent();
    }

    $dstLang = (string)poznoteTransferSetting($dst, 'language', 'en');
    $dstWorkspace = poznoteTransferTargetWorkspace($dst);
    $receivedName = t('transfer.received_folder', ['user' => $senderName], 'Received from {{user}}', $dstLang);
    $dstStorage = AttachmentStorage::forUser($dstUserId);
    $dstEntriesPath = (new UserDataManager($dstUserId))->getUserEntriesPath();

    $writtenFiles = [];
    $storedAttachments = [];
    $noteMap = [];
    $folderMap = [];
    $newFolderNames = [];

    try {
        $dst->beginTransaction();

        $receivedId = poznoteTransferFindFolder($dst, $receivedName, $dstWorkspace, null);
        if ($receivedId === null) {
            $dst->prepare('INSERT INTO folders (name, workspace, parent_id, icon) VALUES (?, ?, NULL, ?)')
                ->execute([$receivedName, $dstWorkspace, 'lucide-inbox']);
            $receivedId = (int)$dst->lastInsertId();
        }

        // Folders, parents first
        $folderInsert = $dst->prepare('INSERT INTO folders (name, workspace, parent_id, icon, icon_color, color, title_color, kanban_enabled, sort_setting, display_order) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($folders as $fid => $folder) {
            $isRoot = ($fid === $id);
            $parentNew = $isRoot ? $receivedId : ($folderMap[(int)$folder['parent_id']] ?? $receivedId);
            $name = (string)$folder['name'];
            if ($isRoot) {
                $name = poznoteTransferUniqueName($name, static function (string $candidate) use ($dst, $dstWorkspace, $parentNew) {
                    return poznoteTransferFindFolder($dst, $candidate, $dstWorkspace, $parentNew) !== null;
                });
            }
            $folderInsert->execute([
                $name, $dstWorkspace, $parentNew,
                $folder['icon'] ?? null, $folder['icon_color'] ?? null, $folder['color'] ?? null, $folder['title_color'] ?? null,
                (int)($folder['kanban_enabled'] ?? 0), $folder['sort_setting'] ?? null, (int)($folder['display_order'] ?? 0),
            ]);
            $folderMap[$fid] = (int)$dst->lastInsertId();
            $newFolderNames[$fid] = $name;
        }

        // Notes: rows first (their new ids are needed to rewrite links)
        $noteInsert = $dst->prepare('INSERT INTO entries (heading, entry, tags, folder, folder_id, workspace, type, attachments, icon, icon_color, color, '
            . 'content_width, title_color, title_size, display_order, kanban_order, kanban_completed, locked, created, updated, '
            . 'created_by_user_id, updated_by_user_id, updated_source, trash, favorite) '
            . "VALUES (?, '', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0)");
        $titleTaken = $dst->prepare('SELECT COUNT(*) FROM entries WHERE heading = ? AND trash = 0 AND folder_id = ? AND workspace = ?');

        foreach ($notes as $nid => $row) {
            $targetFolderId = $kind === 'note' ? $receivedId : ($folderMap[(int)$row['folder_id']] ?? $receivedId);
            $targetFolderName = $kind === 'note' ? $receivedName : ($newFolderNames[(int)$row['folder_id']] ?? $receivedName);
            $heading = (string)$row['heading'];
            if ($kind === 'note') {
                $heading = poznoteTransferUniqueName($heading !== '' ? $heading : t('index.note.new_note', [], 'New note', $dstLang),
                    static function (string $candidate) use ($titleTaken, $targetFolderId, $dstWorkspace) {
                        $titleTaken->execute([$candidate, $targetFolderId, $dstWorkspace]);
                        return (int)$titleTaken->fetchColumn() > 0;
                    });
            }

            // Attachment files into the recipient's storage, same ids
            $newAttachments = [];
            foreach ((json_decode((string)($row['attachments'] ?? ''), true) ?: []) as $attachment) {
                if (!is_array($attachment) || poznoteAttachmentIsSnapshotOnly($attachment)) {
                    continue;
                }
                $local = poznoteAttachmentLocalFile($attachment['filename'] ?? '');
                if ($local === null) {
                    continue;
                }
                $extension = pathinfo((string)$attachment['filename'], PATHINFO_EXTENSION);
                $storedName = uniqid() . '_' . time() . ($extension !== '' ? '.' . $extension : '');
                if (!$dstStorage->storeFile($local, $storedName, (string)($attachment['file_type'] ?? 'application/octet-stream'))) {
                    throw new RuntimeException('Cannot copy attachment ' . ($attachment['original_filename'] ?? ''));
                }
                $storedAttachments[] = $storedName;
                $attachment['filename'] = $storedName;
                unset($attachment['snapshot_only']);
                $newAttachments[] = $attachment;
            }

            $noteInsert->execute([
                $heading, $row['tags'], $targetFolderName, $targetFolderId, $dstWorkspace, $row['type'],
                $newAttachments ? json_encode($newAttachments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                $row['icon'], $row['icon_color'], $row['color'], $row['content_width'], $row['title_color'], $row['title_size'],
                (int)($row['display_order'] ?? 0), (int)($row['kanban_order'] ?? 0), $row['kanban_completed'], (int)($row['locked'] ?? 0),
                $row['created'] ?: gmdate('Y-m-d H:i:s'), $row['updated'] ?: gmdate('Y-m-d H:i:s'),
                $row['created_by_user_id'] ?: $srcUserId, $row['updated_by_user_id'] ?: $srcUserId, $row['updated_source'],
            ]);
            $noteMap[$nid] = (int)$dst->lastInsertId();
        }

        // Shortcuts point at the copy of their note
        $linkStmt = $dst->prepare('UPDATE entries SET linked_note_id = ? WHERE id = ?');
        foreach ($notes as $nid => $row) {
            if ((string)$row['type'] === 'linked') {
                $linkStmt->execute([$noteMap[(int)$row['linked_note_id']], $noteMap[$nid]]);
            }
        }

        // Content, rewritten for its new ids
        $entryStmt = $dst->prepare('UPDATE entries SET entry = ? WHERE id = ?');
        foreach ($notes as $nid => $row) {
            $content = poznoteTransferRewriteContent($contents[$nid], (string)$row['type'], $noteMap, $folderMap, $noteTitles);
            if ($content !== '') {
                $path = $dstEntriesPath . '/' . $noteMap[$nid] . getFileExtensionForType((string)$row['type']);
                if (file_put_contents($path, $content) === false) {
                    throw new RuntimeException('Cannot write note file');
                }
                @chmod($path, 0644);
                $writtenFiles[] = $path;
            }
            $entryStmt->execute([$content, $noteMap[$nid]]);
        }

        // One line in the recipient's bell. Every delivery channel is marked
        // as done so it never goes out as a reminder email, push or webhook.
        $firstNew = $kind === 'note' ? $noteMap[$id] : ($noteMap ? reset($noteMap) : null);
        $message = $kind === 'note'
            ? t('transfer.notification_note', ['user' => $senderName, 'title' => $rootTitle], '{{user}} sent you "{{title}}"', $dstLang)
            : t('transfer.notification_folder', ['user' => $senderName, 'title' => $newFolderNames[$id] ?? $rootTitle], '{{user}} sent you the folder "{{title}}"', $dstLang);
        // The delivery columns are added by the reminder worker on its first
        // pass over an account: a fresh one does not have them yet.
        require_once dirname(__DIR__) . '/ReminderEmailService.php';
        ReminderEmailService::ensureUserReminderEmailSchema($dst);
        $now = gmdate('Y-m-d H:i:s');
        $dst->prepare('INSERT INTO notifications (note_id, type, message, trigger_at, created, email_enabled, email_sent_at, push_sent_at, webhook_sent_at) '
            . "VALUES (?, 'transfer', ?, ?, ?, 0, ?, ?, ?)")
            ->execute([$firstNew, $message, $now, $now, $now, $now, $now]);

        $dst->commit();
    } catch (Throwable $e) {
        if ($dst->inTransaction()) {
            $dst->rollBack();
        }
        foreach ($writtenFiles as $path) {
            @unlink($path);
        }
        foreach ($storedAttachments as $storedName) {
            try {
                $dstStorage->delete($storedName);
            } catch (Throwable $ignored) {
            }
        }
        error_log('transfer: ' . $kind . ' ' . $id . ' to account ' . $dstUserId . ' failed: ' . $e->getMessage());
        if (!$reveal) {
            return $sent();
        }
        return $fail(500, t('transfer.errors.failed', [], 'The transfer failed. Nothing was changed.'), 'transfer_failed');
    }

    // --- The original, for a move: to the sender's trash ---
    $sourceError = null;
    if ($mode === 'move') {
        try {
            $src->beginTransaction();
            $trash = $src->prepare("UPDATE entries SET trash = 1, trashed_at = datetime('now'), updated = datetime('now'), updated_by_user_id = ? WHERE id = ?");
            if ($kind === 'note') {
                // Its shortcuts would point at nothing, as when it is deleted
                $linked = $src->prepare('SELECT id FROM entries WHERE linked_note_id = ? AND trash = 0');
                $linked->execute([$id]);
                foreach ($linked->fetchAll(PDO::FETCH_COLUMN) as $lid) {
                    $trash->execute([$lockHolderUserId, (int)$lid]);
                    $trashedIds[] = (int)$lid;
                }
                $trash->execute([$lockHolderUserId, $id]);
            } else {
                // Exactly what deleting the folder does (FoldersController::delete)
                $placeholders = implode(',', array_fill(0, count($folders), '?'));
                $src->prepare("UPDATE entries SET trash = 1, trashed_at = datetime('now') WHERE folder_id IN ($placeholders) AND workspace = ?")
                    ->execute(array_merge(array_keys($folders), [$workspace]));
                unregisterSharedLinksForFolders($src, array_keys($folders));
                $src->prepare("DELETE FROM folders WHERE id IN ($placeholders) AND workspace = ?")
                    ->execute(array_merge(array_keys($folders), [$workspace]));
            }
            $src->commit();
        } catch (Throwable $e) {
            if ($src->inTransaction()) {
                $src->rollBack();
            }
            error_log('transfer: original ' . $kind . ' ' . $id . ' could not be trashed: ' . $e->getMessage());
            // The recipient has the copy; say the original stayed rather
            // than pretend it moved.
            $sourceError = t('transfer.errors.original_kept', [], 'The copy was delivered, but the original could not be moved to the trash.');
        }
    }

    if (function_exists('logActivity') && defined('ACTIVITY_NOTE_TRANSFERRED')) {
        logActivity(ACTIVITY_NOTE_TRANSFERRED, [
            'kind' => $kind,
            'title' => $rootTitle,
            'workspace' => $workspace,
            'recipient' => (string)($dstProfile['username'] ?? ''),
            'mode' => $mode,
            'notes' => count($notes),
        ], 'api');
    }

    if (!$reveal) {
        return $sent();
    }

    return ['status' => 200, 'body' => [
        'success' => true,
        'mode' => $mode,
        'kind' => $kind,
        'delivery' => 'delivered',
        'recipient' => ['id' => $dstUserId, 'username' => (string)($dstProfile['username'] ?? '')],
        'workspace' => $dstWorkspace,
        'folder' => $receivedName,
        'notes' => count($notes),
        'folders' => count($folders),
        'skipped_shortcuts' => $skippedShortcuts,
        'original_trashed' => $mode === 'move' && $sourceError === null,
        'trashed_note_ids' => $mode === 'move' && $sourceError === null ? array_values(array_unique($trashedIds)) : [],
        'warning' => $sourceError,
    ]];
}
