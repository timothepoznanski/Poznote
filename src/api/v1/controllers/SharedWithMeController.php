<?php
/**
 * SharedWithMeController - content of the notes and folders other accounts
 * share with the caller (discussion #1854)
 *
 * Endpoints:
 *   GET /api/v1/shared/with-me/notes/{token}                 - A note shared with the caller
 *   GET /api/v1/shared/with-me/folders/{token}               - A folder shared with the caller: its subfolders and notes
 *   GET /api/v1/shared/with-me/folders/{token}/notes/{id}    - One note of that folder, with its content
 *
 * The items are the ones GET /shared/with-me lists: public links restricted
 * to named accounts (allowed_users) that include the caller. A link is named
 * by its token, as the web page does, and the checks are the ones the shared
 * page applies (public_note.php, public_folder.php): the share exists and is
 * not made inaccessible, the caller is one of its accounts, the note is not
 * in the trash, not blocked from its folder share and not older than the
 * owner's age filter. A folder share's password does not apply to the
 * accounts it is restricted to (as on the web page); a note share's own
 * password does, and since an API client has no page to type it in, such a
 * note answers 403 share_password_required.
 *
 * Anything that does not match (unknown token, a share that is not
 * restricted, or restricted to other accounts) answers the same 404, so a
 * token cannot be probed. Nothing here writes: the owner's database is opened
 * read-only.
 */

require_once dirname(__DIR__, 3) . '/lib/share-access.php';

class SharedWithMeController {

    /** The owner's database, opened read-only for the request */
    private ?PDO $ownerCon = null;
    private int $ownerId = 0;

    private function sendJson(array $payload, int $status = 200): void {
        http_response_code($status);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function notFound(): void {
        $this->sendJson(['success' => false, 'error' => 'Shared item not found'], 404);
    }

    private function callerId(): int {
        return (int)(getCurrentUserId() ?? 0);
    }

    /**
     * Who owns a share token, from the master registry, or null.
     */
    private function registryRow(string $token, string $targetType): ?array {
        try {
            require_once dirname(__DIR__, 3) . '/users/db_master.php';
            $stmt = getMasterConnection()->prepare('SELECT user_id, target_id FROM shared_links WHERE token = ? AND target_type = ? LIMIT 1');
            $stmt->execute([$token, $targetType]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (Exception $e) {
            error_log('SharedWithMeController: registry unreadable: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Open the owner's database read-only. False when the owner is gone,
     * disabled, the caller themselves, or the database cannot be opened.
     */
    private function openOwner(int $ownerId): bool {
        if ($ownerId <= 0) {
            return false;
        }
        require_once dirname(__DIR__, 3) . '/users/db_master.php';
        require_once dirname(__DIR__, 3) . '/users/UserDataManager.php';
        $owner = getUserProfileById($ownerId);
        if (!$owner || empty($owner['active'])) {
            return false;
        }
        try {
            $dbPath = (new UserDataManager($ownerId))->getUserDatabasePath();
            if (!is_file($dbPath)) {
                return false;
            }
            $con = new PDO('sqlite:' . $dbPath);
            $con->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $con->exec('PRAGMA busy_timeout = 5000');
            $con->exec('PRAGMA query_only = ON');
            $this->ownerCon = $con;
            $this->ownerId = $ownerId;
            return true;
        } catch (Exception $e) {
            error_log('SharedWithMeController: cannot open owner database: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * True when allowed_users (stored JSON) names the caller.
     */
    private function callerIsAllowed($allowedUsersRaw): bool {
        $ids = is_string($allowedUsersRaw) ? json_decode($allowedUsersRaw, true) : null;
        if (!is_array($ids) || empty($ids)) {
            return false;
        }
        return in_array($this->callerId(), array_map('intval', $ids), true);
    }

    private function ownerName(): string {
        $profile = getUserProfileById($this->ownerId);
        return (string)($profile['username'] ?? '');
    }

    /**
     * Base URL of the instance, as GET /shared/with-me builds it.
     */
    private function instanceBaseUrl(): string {
        $scriptDir = dirname($_SERVER['SCRIPT_NAME'] ?? '');
        if ($scriptDir === '/' || $scriptDir === '\\' || $scriptDir === '.') {
            $scriptDir = '';
        }
        $scriptDir = preg_replace('#/api/v1$#', '', rtrim($scriptDir, '/\\'));
        $base = getProtocol() . '://' . getExternalHostWithPort() . ($scriptDir ? '/' . ltrim($scriptDir, '/\\') : '');
        return poznoteServiceTokenInstanceBaseUrl() ?? $base;
    }

    /**
     * The owner's age filter as an SQL condition on $column, appended to the
     * query and its parameters (same filter as the shared pages).
     */
    private function appendAgeFilter(string &$sql, array &$params, string $column): void {
        require_once dirname(__DIR__, 3) . '/note_loader.php';
        $cutoff = getNoteAgeFilterCutoff(getNoteAgeFilterDays($this->ownerCon));
        if ($cutoff !== null) {
            $sql .= " AND $column >= ?";
            $params[] = $cutoff;
        }
    }

    /**
     * Ids of a folder and all its descendants in the owner's database.
     */
    /** The shared folder and those below it, without the ones its owner left out of the share. */
    private function folderTreeIds(int $rootFolderId): array {
        $stmt = $this->ownerCon->prepare(
            'WITH RECURSIVE tree(id) AS (
                SELECT id FROM folders WHERE id = ?
                UNION
                SELECT f.id FROM folders f INNER JOIN tree ON f.parent_id = tree.id
            ) SELECT id FROM tree'
        );
        $stmt->execute([$rootFolderId]);
        return array_values(array_diff(
            array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)),
            poznoteFoldersBlockedFromShare($this->ownerCon, $rootFolderId)
        ));
    }

    /**
     * A note of the owner's database in the shape of GET /notes/{id},
     * without what belongs to the owner's own organisation (tags, favorite,
     * order, lock). A shortcut shows the note it points to, as the shared
     * page does. $tokenParam is the query string that makes the attachment
     * URLs work for the caller ("token=..." or "folder_token=...").
     */
    private function notePayload(array $row, string $tokenParam): array {
        $noteId = (int)$row['id'];
        $type = (string)($row['type'] ?? 'markdown');
        $sourceId = $noteId;
        $sourceRow = $row;

        if ($type === 'linked' && !empty($row['linked_note_id'])) {
            $stmt = $this->ownerCon->prepare('SELECT id, type, entry, attachments FROM entries WHERE id = ? AND trash = 0');
            $stmt->execute([(int)$row['linked_note_id']]);
            $original = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($original) {
                $sourceId = (int)$original['id'];
                $sourceRow = $original;
                $type = (string)($original['type'] ?: 'markdown');
            }
        }

        require_once dirname(__DIR__, 3) . '/users/UserDataManager.php';
        $file = (new UserDataManager($this->ownerId))->getUserEntriesPath() . '/' . $sourceId . getFileExtensionForType($type);
        $content = is_readable($file) ? (string)file_get_contents($file) : '';
        if ($type === 'tasklist') {
            $content = resolveTasklistStoredContent($content, $sourceRow['entry'] ?? '');
        } elseif ($content === '') {
            $content = (string)($sourceRow['entry'] ?? '');
        }

        // Attachments are served by GET /notes/{id}/attachments/{id} with the
        // share's token; a shortcut's are its original's, which the share does
        // not reach, so none are listed for it.
        $attachments = [];
        if ($sourceId === $noteId) {
            $base = $this->instanceBaseUrl();
            foreach (poznoteFilterVisibleAttachments($row['attachments'] ?? '') as $attachment) {
                $attachmentId = (string)($attachment['id'] ?? '');
                if ($attachmentId === '') {
                    continue;
                }
                $attachments[] = [
                    'id' => $attachmentId,
                    'original_filename' => $attachment['original_filename'] ?? ($attachment['filename'] ?? null),
                    'file_size' => isset($attachment['file_size']) ? (int)$attachment['file_size'] : null,
                    'file_type' => $attachment['file_type'] ?? null,
                    'uploaded_at' => $attachment['uploaded_at'] ?? null,
                    'url' => $base . '/api/v1/notes/' . $noteId . '/attachments/' . rawurlencode($attachmentId) . '?' . $tokenParam,
                ];
            }
        }

        return [
            'id' => $noteId,
            'heading' => (string)($row['heading'] ?? ''),
            'type' => $type,
            'workspace' => $row['workspace'] ?? null,
            'folder_id' => !empty($row['folder_id']) ? (int)$row['folder_id'] : null,
            'linked_note_id' => !empty($row['linked_note_id']) ? (int)$row['linked_note_id'] : null,
            'icon' => $row['icon'] ?? null,
            'icon_color' => $row['icon_color'] ?? null,
            'title_color' => $row['title_color'] ?? null,
            'title_size' => isset($row['title_size']) ? (int)$row['title_size'] : null,
            'created' => $row['created'] ?? null,
            'updated' => $row['updated'] ?? null,
            'content' => $content,
            'attachments' => $attachments,
        ];
    }

    private const NOTE_COLUMNS = 'id, heading, type, workspace, folder_id, linked_note_id, icon, icon_color, title_color, title_size, created, updated, entry, attachments';

    /**
     * GET /api/v1/shared/with-me/notes/{token}
     */
    public function note(string $token): void {
        $token = trim(rawurldecode($token));
        $registry = $token !== '' ? $this->registryRow($token, 'note') : null;
        if (!$registry || !$this->openOwner((int)$registry['user_id'])) {
            $this->notFound();
            return;
        }

        $stmt = $this->ownerCon->prepare('SELECT note_id, password, access_mode, allowed_users FROM shared_notes WHERE token = ? AND access_mode IS NOT NULL AND COALESCE(disabled, 0) = 0 LIMIT 1');
        $stmt->execute([$token]);
        $share = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$share || (int)$share['note_id'] !== (int)$registry['target_id'] || !$this->callerIsAllowed($share['allowed_users'] ?? null)) {
            $this->notFound();
            return;
        }

        $sql = 'SELECT ' . self::NOTE_COLUMNS . ' FROM entries WHERE id = ? AND trash = 0';
        $params = [(int)$share['note_id']];
        $stmt = $this->ownerCon->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $this->notFound();
            return;
        }

        if (!empty($share['password'])) {
            $this->sendJson([
                'success' => false,
                'error' => 'share_password_required',
                'message' => 'This share is also protected by a password: open it in a browser',
                'url' => $this->instanceBaseUrl() . '/' . rawurlencode($token),
            ], 403);
            return;
        }

        $this->sendJson([
            'success' => true,
            'owner_id' => $this->ownerId,
            'owner_name' => $this->ownerName(),
            'token' => $token,
            'access_mode' => (string)$share['access_mode'],
            'note' => $this->notePayload($row, 'token=' . rawurlencode($token)),
        ]);
    }

    /**
     * The folder share a token names, checked for the caller, or null after
     * answering 404.
     */
    private function folderShareOr404(string $token): ?array {
        $token = trim(rawurldecode($token));
        $registry = $token !== '' ? $this->registryRow($token, 'folder') : null;
        if (!$registry || !$this->openOwner((int)$registry['user_id'])) {
            $this->notFound();
            return null;
        }

        $stmt = $this->ownerCon->prepare('SELECT folder_id, access_mode, allowed_users FROM shared_folders WHERE token = ? AND COALESCE(disabled, 0) = 0 LIMIT 1');
        $stmt->execute([$token]);
        $share = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$share || (int)$share['folder_id'] !== (int)$registry['target_id'] || !$this->callerIsAllowed($share['allowed_users'] ?? null)) {
            $this->notFound();
            return null;
        }

        $stmt = $this->ownerCon->prepare('SELECT id, name, workspace, icon, icon_color, color FROM folders WHERE id = ?');
        $stmt->execute([(int)$share['folder_id']]);
        $folder = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$folder) {
            $this->notFound();
            return null;
        }

        $share['token'] = $token;
        $share['folder'] = $folder;
        return $share;
    }

    /**
     * Notes of a folder share visible to the caller: in the folder or below,
     * not trashed, not blocked from the share, not older than the age filter.
     */
    private function folderNotesWhere(array $folderIds, array &$params): string {
        $placeholders = implode(',', array_fill(0, count($folderIds), '?'));
        $params = $folderIds;
        $sql = "e.folder_id IN ($placeholders) AND e.trash = 0"
            . ' AND NOT EXISTS (SELECT 1 FROM shared_notes blk WHERE blk.note_id = e.id AND blk.access_mode IS NULL AND COALESCE(blk.disabled, 0) = 1)';
        $this->appendAgeFilter($sql, $params, 'e.updated');
        return $sql;
    }

    /**
     * GET /api/v1/shared/with-me/folders/{token}
     */
    public function folder(string $token): void {
        $share = $this->folderShareOr404($token);
        if ($share === null) {
            return;
        }
        $rootId = (int)$share['folder_id'];
        $folderIds = $this->folderTreeIds($rootId);

        $placeholders = implode(',', array_fill(0, count($folderIds), '?'));
        $stmt = $this->ownerCon->prepare("SELECT id, name, parent_id, icon, icon_color, color, display_order FROM folders WHERE id IN ($placeholders) ORDER BY name COLLATE NOCASE");
        $stmt->execute($folderIds);
        $folders = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((int)$row['id'] === $rootId) {
                continue;
            }
            $folders[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'parent_id' => $row['parent_id'] !== null ? (int)$row['parent_id'] : null,
                'icon' => $row['icon'] ?? null,
                'icon_color' => $row['icon_color'] ?? null,
                'color' => $row['color'] ?? null,
                'display_order' => (int)($row['display_order'] ?? 0),
            ];
        }

        $params = [];
        $where = $this->folderNotesWhere($folderIds, $params);
        // A shortcut without its own icon shows the icon of its note, as on the page
        $stmt = $this->ownerCon->prepare(
            "SELECT e.id, e.heading, e.type, e.folder_id, e.linked_note_id, e.created, e.updated, e.display_order,
                    COALESCE(NULLIF(e.icon, ''), lo.icon) AS icon,
                    CASE WHEN NULLIF(e.icon, '') IS NULL THEN lo.icon_color ELSE e.icon_color END AS icon_color
             FROM entries e
             LEFT JOIN entries lo ON lo.id = e.linked_note_id
             WHERE $where
             ORDER BY e.created DESC"
        );
        $stmt->execute($params);
        $notes = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $notes[] = [
                'id' => (int)$row['id'],
                'heading' => (string)($row['heading'] ?? ''),
                'type' => (string)($row['type'] ?? 'markdown'),
                'folder_id' => (int)$row['folder_id'],
                'linked_note_id' => !empty($row['linked_note_id']) ? (int)$row['linked_note_id'] : null,
                'icon' => $row['icon'] ?? null,
                'icon_color' => $row['icon_color'] ?? null,
                'created' => $row['created'] ?? null,
                'updated' => $row['updated'] ?? null,
                'display_order' => (int)($row['display_order'] ?? 0),
            ];
        }

        $folder = $share['folder'];
        $this->sendJson([
            'success' => true,
            'owner_id' => $this->ownerId,
            'owner_name' => $this->ownerName(),
            'token' => $share['token'],
            'access_mode' => (string)($share['access_mode'] ?? 'read_only'),
            'folder' => [
                'id' => $rootId,
                'name' => (string)$folder['name'],
                'workspace' => $folder['workspace'] ?? null,
                'icon' => $folder['icon'] ?? null,
                'icon_color' => $folder['icon_color'] ?? null,
                'color' => $folder['color'] ?? null,
            ],
            'folders' => $folders,
            'notes' => $notes,
        ]);
    }

    /**
     * GET /api/v1/shared/with-me/folders/{token}/notes/{noteId}
     */
    public function folderNote(string $token, string $noteId): void {
        if (!ctype_digit($noteId) || (int)$noteId <= 0) {
            $this->notFound();
            return;
        }
        $share = $this->folderShareOr404($token);
        if ($share === null) {
            return;
        }

        $folderIds = $this->folderTreeIds((int)$share['folder_id']);
        $params = [];
        $where = $this->folderNotesWhere($folderIds, $params);
        $columns = implode(', ', array_map(static fn($c) => 'e.' . trim($c), explode(',', self::NOTE_COLUMNS)));
        $stmt = $this->ownerCon->prepare("SELECT $columns FROM entries e WHERE e.id = ? AND $where");
        $stmt->execute(array_merge([(int)$noteId], $params));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $this->notFound();
            return;
        }

        $this->sendJson([
            'success' => true,
            'owner_id' => $this->ownerId,
            'owner_name' => $this->ownerName(),
            'token' => $share['token'],
            'access_mode' => (string)($share['access_mode'] ?? 'read_only'),
            'note' => $this->notePayload($row, 'folder_token=' . rawurlencode($share['token'])),
        ]);
    }
}
