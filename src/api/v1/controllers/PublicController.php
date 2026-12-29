<?php
/**
 * Public Controller for Poznote REST API v1
 *
 * Handles public interactions with shared notes (like checking tasks).
 */

require_once __DIR__ . '/../../../users/db_master.php';
require_once __DIR__ . '/../../../share_passwords.php';
require_once __DIR__ . '/../../../markdown_parser.php';
require_once __DIR__ . '/../../../lib/note-embed.php';

class PublicController {
    private PDO $con;
    
    public function __construct(PDO $con) {
        $this->con = $con;
    }
    
    /**
     * PATCH /api/v1/public/tasks/{id_or_index}
     * Query Params:
     *   - token: The shared note token
     * Body (JSON):
     *   - completed: Optional boolean status
     *   - text: Optional string for task text
     *   - subtask: Optional position of a subtask of that task (tasklist
     *     notes only); `completed` then applies to it and is required
     */
    public function updateTask(string $id_or_index): void {
        $sharedNote = $this->resolveSharedNoteFromRequest();
        if (!$sharedNote) return;

        if (!$this->canToggleTasks($sharedNote['access_mode'] ?? 'full')) {
            $this->sendError(403, 'This shared task list is read-only');
            return;
        }
        
        $noteId = $sharedNote['note_id'];
        $input = json_decode(file_get_contents('php://input'), true);
        if ($input === null) {
            $this->sendError(400, 'Invalid JSON body');
            return;
        }

        $note = $this->getNote($noteId);
        if (!$note) return;
        
        $type = $note['type'] ?? 'markdown';
        $content = $this->getNoteContent($noteId, $type, $note['entry'] ?? '');
        $updatedContent = $content;

        if (!$this->canEditTaskText($sharedNote['access_mode'] ?? 'full') && array_key_exists('text', $input)) {
            $this->sendError(403, 'This shared task list only allows checking tasks');
            return;
        }
        
        if ($type === 'tasklist') {
            $index = (int)$id_or_index;
            $tasks = json_decode($content, true);
            if (!is_array($tasks) || !isset($tasks[$index])) {
                $this->sendError(400, 'Invalid task index');
                return;
            }
            if (array_key_exists('subtask', $input)) {
                // One subtask of that task, designated by its position in the
                // rendered list: only its completion changes, and nothing moves
                $subtaskKey = is_numeric($input['subtask'])
                    ? resolveTasklistSubtaskKey($tasks[$index], (int)$input['subtask'])
                    : null;
                if ($subtaskKey === null || !isset($input['completed']) || array_key_exists('text', $input)) {
                    $this->sendError(400, 'Invalid subtask update');
                    return;
                }
                $tasks[$index]['subtasks'][$subtaskKey]['completed'] = (bool)$input['completed'];
            } else {
                if (isset($input['completed'])) $tasks[$index]['completed'] = (bool)$input['completed'];
                if (isset($input['text'])) $tasks[$index]['text'] = $this->normalizePublicTaskText((string)$input['text'], $type);

                // Re-sort: uncompleted first, then completed
                usort($tasks, function($a, $b) {
                    $aComp = !empty($a['completed']) ? 1 : 0;
                    $bComp = !empty($b['completed']) ? 1 : 0;
                    return $aComp <=> $bComp;
                });
            }
            
            $updatedContent = json_encode($tasks, JSON_UNESCAPED_UNICODE);
        } elseif ($type === 'markdown') {
            $lineIndex = (int)$id_or_index;
            $lines = explode("\n", $content);
            if (!isset($lines[$lineIndex])) {
                $this->sendError(400, 'Invalid line index');
                return;
            }
            $line = $lines[$lineIndex];
            if (isset($input['completed'])) {
                if ($input['completed']) {
                    $lines[$lineIndex] = preg_replace('/^(\s*[\*\-\+]\s+\[)[ xX](\])/', '$1x$2', $line);
                } else {
                    $lines[$lineIndex] = preg_replace('/^(\s*[\*\-\+]\s+\[)[ xX](\])/', '$1 $2', $line);
                }
            }
            // Editing text in markdown is trickier because we need to preserve the leading checkbox structure
            if (isset($input['text'])) {
                $newText = $this->normalizePublicTaskText((string)$input['text'], $type);
                // Match the prefix (indent + marker + checkbox)
                // The text is optional (an empty "- [ ]" renders as a checkbox too),
                // so the separating space is added back when the line had none.
                if (preg_match('/^(\s*[\*\-\+]\s+\[[ xX]\])(?:(\s+)(.*))?$/', $line, $matches)) {
                    $lines[$lineIndex] = $matches[1] . ($matches[2] ?? ' ') . $newText;
                } else {
                    // Fallback: if it's not a standard checkbox line, we might not want to edit it this way
                    $this->sendError(400, 'Target line is not a valid markdown checkbox');
                    return;
                }
            }
            $updatedContent = implode("\n", $lines);
        } else {
            $this->sendError(400, 'Note type does not support task updates');
            return;
        }

        if (!$this->currentRequestMayWriteNote($noteId, $this->getEditorSessionId(is_array($input) ? $input : null), $type)) {
            return;
        }

        // Ticking a box is never refused for a byte over the quota
        if (!$this->saveNote($sharedNote, $type, $updatedContent, isset($input['text']))) return;
        $this->sendSuccess(['success' => true]);
    }

    /**
     * POST /api/v1/public/tasks
     * Query Params:
     *   - token: The shared note token
     * Body (JSON):
     *   - text: Task text
     */
    public function addTask(): void {
        $sharedNote = $this->resolveSharedNoteFromRequest();
        if (!$sharedNote) return;

        if (!$this->canFullyEditTasks($sharedNote['access_mode'] ?? 'full')) {
            $this->sendError(403, 'This shared task list does not allow adding tasks');
            return;
        }
        
        $noteId = $sharedNote['note_id'];
        $input = json_decode(file_get_contents('php://input'), true);
        if (empty($input['text'])) {
            $this->sendError(400, 'Task text is required');
            return;
        }

        $note = $this->getNote($noteId);
        if (!$note) return;
        
        $type = $note['type'] ?? 'markdown';
        if ($type !== 'tasklist' && $type !== 'markdown') {
            $this->sendError(400, 'Note type does not support adding tasks publicly');
            return;
        }

        $content = $this->getNoteContent($noteId, $type);
        $updatedContent = $content;
        
        if ($type === 'tasklist') {
            $tasks = json_decode($content, true) ?: [];
            $tasks[] = [
                'text' => $this->normalizePublicTaskText((string)$input['text'], $type),
                'completed' => false,
                'important' => false
            ];
            $updatedContent = json_encode($tasks, JSON_UNESCAPED_UNICODE);
        } else {
            // Markdown: append a new checkbox at the end
            $prefix = "- [ ] ";
            $updatedContent = rtrim($content) . "\n" . $prefix . $this->normalizePublicTaskText((string)$input['text'], $type);
        }

        if (!$this->currentRequestMayWriteNote($noteId, $this->getEditorSessionId(is_array($input) ? $input : null), $type)) {
            return;
        }

        if (!$this->saveNote($sharedNote, $type, $updatedContent)) return;
        $this->sendSuccess(['success' => true]);
    }

    /**
     * DELETE /api/v1/public/tasks/{id_or_index}
     * Query Params:
     *   - token: The shared note token
     */
    public function deleteTask(string $id_or_index): void {
        $sharedNote = $this->resolveSharedNoteFromRequest();
        if (!$sharedNote) return;

        if (!$this->canFullyEditTasks($sharedNote['access_mode'] ?? 'full')) {
            $this->sendError(403, 'This shared task list does not allow deleting tasks');
            return;
        }
        
        $noteId = $sharedNote['note_id'];
        $note = $this->getNote($noteId);
        if (!$note || ($note['type'] ?? 'markdown') !== 'tasklist') {
            $this->sendError(400, 'Only tasklist notes support public deletion of items');
            return;
        }

        $content = $this->getNoteContent($noteId, 'tasklist');
        $tasks = json_decode($content, true);
        $index = (int)$id_or_index;
        
        if (is_array($tasks) && isset($tasks[$index])) {
            array_splice($tasks, $index, 1);
            $updatedContent = json_encode($tasks, JSON_UNESCAPED_UNICODE);
            if (!$this->currentRequestMayWriteNote($noteId, $this->getEditorSessionId(null), 'tasklist')) {
                return;
            }
            if (!$this->saveNote($sharedNote, 'tasklist', $updatedContent)) return;
            $this->sendSuccess(['success' => true]);
        } else {
            $this->sendError(400, 'Invalid task index');
        }
    }

    /**
     * PATCH /api/v1/public/notes/content
     * Replaces the text content of a publicly shared note (Markdown).
     * Only allowed when the share's access_mode is 'edit'.
     * Query Params:
     *   - token: The shared note token
     * Body (JSON):
     *   - content: The new note content (the Markdown source)
     */
    public function updateNoteContent(): void {
        $sharedNote = $this->resolveSharedNoteFromRequest();
        if (!$sharedNote) return;

        if (($sharedNote['access_mode'] ?? '') !== 'edit') {
            $this->sendError(403, 'This shared note is read-only');
            return;
        }

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input) || !array_key_exists('content', $input) || !is_string($input['content'])) {
            $this->sendError(400, 'Content is required');
            return;
        }
        $content = $input['content'];

        $noteId = (int)$sharedNote['note_id'];
        $note = $this->getNote($noteId);
        if (!$note) return;

        $type = $note['type'] ?? '';
        if ($type !== 'markdown') {
            $this->sendError(400, 'This note type does not support public text editing');
            return;
        }

        // Concurrent-edit guard: refuse the save while someone else (another
        // public visitor, or an account user inside the app) holds the note's
        // edit lock. Requests without an editor_session_id (one-shot API
        // clients) are still allowed when nobody is editing.
        if (!$this->currentRequestMayWriteNote($noteId, $this->getEditorSessionId($input))) {
            return;
        }

        // Never trust the submitted text, whoever holds the link: the
        // sanitizer itself runs in saveNote() so no public write path can
        // skip it.

        // A share page opened before 7.0 and left open edits the note as
        // HTML: what it sends becomes Markdown, as on the app's own save.
        require_once __DIR__ . '/../../../lib/html-note-migration.php';
        if (!poznoteContentIsDeclaredMarkdown($input) && poznoteContentLooksLikeHtml($content)) {
            $content = poznoteIncomingHtmlToMarkdown($this->con, $noteId, $content);
        }

        if (!$this->saveNote($sharedNote, $type, $content)) return;
        $this->sendSuccess(['success' => true]);
    }

    /**
     * POST /api/v1/public/notes/lock
     * Acquires (or refreshes) the exclusive edit lock for a publicly shared
     * note on behalf of an anonymous visitor. Only allowed on 'edit' shares.
     * Query Params:
     *   - token: The shared note token
     * Body (JSON):
     *   - editor_session_id: Opaque per-tab editor session identifier
     */
    public function acquireEditLock(): void {
        $context = $this->resolveEditLockContext();
        if ($context === null) return;

        $result = acquireNoteEditLock(
            $context['owner_id'],
            $context['note_id'],
            $context['owner_id'],
            $context['editor_session_id'],
            90,
            'public'
        );

        if (!empty($result['success'])) {
            $this->sendSuccess(['success' => true]);
            return;
        }

        $this->sendError(423, 'This note is currently being edited by someone else');
    }

    /**
     * POST /api/v1/public/notes/lock/heartbeat
     * Keeps an acquired public edit lock alive (same semantics as acquire).
     */
    public function heartbeatEditLock(): void {
        $this->acquireEditLock();
    }

    /**
     * POST /api/v1/public/notes/lock/release
     * Releases the public edit lock held by this editor session.
     */
    public function releaseEditLock(): void {
        $context = $this->resolveEditLockContext();
        if ($context === null) return;

        releaseNoteEditLock(
            $context['owner_id'],
            $context['note_id'],
            $context['owner_id'],
            $context['editor_session_id'],
            'public'
        );

        $this->sendSuccess(['success' => true]);
    }

    /**
     * Shared validation for the public edit lock endpoints: the token must
     * resolve to an 'edit' share (password and allowed_users checks included)
     * and the request must carry an editor session id. Sends the error
     * response and returns null when any check fails.
     */
    private function resolveEditLockContext(): ?array {
        $sharedNote = $this->resolveSharedNoteFromRequest();
        if (!$sharedNote) return null;

        if (($sharedNote['access_mode'] ?? '') !== 'edit') {
            $this->sendError(403, 'This shared note is read-only');
            return null;
        }

        $ownerId = $this->getShareOwnerUserId();
        if ($ownerId <= 0) {
            $this->sendError(500, 'Unable to resolve the share owner');
            return null;
        }

        $input = json_decode(file_get_contents('php://input'), true);
        $editorSessionId = $this->getEditorSessionId(is_array($input) ? $input : null);
        if ($editorSessionId === '') {
            $this->sendError(400, 'editor_session_id is required');
            return null;
        }

        return [
            'note_id' => (int)$sharedNote['note_id'],
            'owner_id' => $ownerId,
            'editor_session_id' => $editorSessionId,
        ];
    }

    /**
     * The account whose note space the share token routed us to; edit locks
     * live in the master database keyed by this owner id, which makes them
     * shared with the in-app editor of the same note.
     */
    private function getShareOwnerUserId(): int {
        return (int)($GLOBALS['activeUserId'] ?? 0);
    }

    private function getEditorSessionId(?array $input): string {
        if (is_array($input) && isset($input['editor_session_id'])) {
            return trim((string)$input['editor_session_id']);
        }

        if (isset($_SERVER['HTTP_X_EDITOR_SESSION_ID'])) {
            return trim((string)$_SERVER['HTTP_X_EDITOR_SESSION_ID']);
        }

        return '';
    }

    /**
     * True when no other editor holds the note's edit lock. On conflict the
     * 423 error response is sent here.
     *
     * A task list is not blocked by an app tab: the app keeps the lock for 15
     * seconds after each change, and ticking a task there would make every
     * public tick fail meanwhile. That tab is not typing over the tasks: its
     * own saves carry the content version (409 on a stale copy) and the live
     * refresh brings the public change in.
     */
    private function currentRequestMayWriteNote(int $noteId, string $editorSessionId, string $type = ''): bool {
        // A note its owner locked (lib/note-lock.php) is read-only for a
        // visitor too, however editable the share itself is. Checked before
        // the edit lock: this one is a decision, not a passing conflict.
        require_once dirname(__DIR__, 3) . '/lib/note-lock.php';
        if (poznoteNoteIsLocked($this->con, $noteId)) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'error' => poznoteNoteLockedMessage(),
                'code' => POZNOTE_NOTE_LOCKED_CODE,
                'locked' => true,
            ], JSON_UNESCAPED_UNICODE);
            return false;
        }

        $ownerId = $this->getShareOwnerUserId();
        if ($ownerId <= 0) {
            return true;
        }

        $lock = getNoteEditLock($ownerId, $noteId);
        if (!$lock) {
            return true;
        }

        if ($type === 'tasklist' && ($lock['holder_kind'] ?? 'user') !== 'public') {
            return true;
        }

        $holdsLock = ($lock['holder_kind'] ?? 'user') === 'public'
            && $editorSessionId !== ''
            && (string)$lock['holder_session_id'] === $editorSessionId;
        if ($holdsLock) {
            return true;
        }

        $this->sendError(423, 'This note is currently being edited by someone else');
        return false;
    }

    /**
     * Resolve the shared note targeted by the current request. Two ways in:
     *   - ?token=X            : a direct note share (shared_notes row)
     *   - ?folder_token=X&note_id=Y : a note reached through a shared folder;
     *     its effective access_mode is derived from the folder share's own
     *     access_mode ('edit' grants the per-type editable mode, anything
     *     else is read-only).
     * Sends the error response and returns null when any check fails.
     */
    private function resolveSharedNoteFromRequest(): ?array {
        // The quotas that count are those of the account the note belongs to,
        // whoever the visitor is
        poznoteUseQuotasOfUser((int)($GLOBALS['activeUserId'] ?? 0));

        // Text only: "?token[]=x" arrives as an array
        $token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
        if ($token !== '') {
            return $this->validateTokenAndGetNote($token);
        }

        $folderToken = is_string($_GET['folder_token'] ?? null) ? $_GET['folder_token'] : '';
        $noteId = isset($_GET['note_id']) ? (int)$_GET['note_id'] : 0;
        if ($folderToken && $noteId > 0) {
            return $this->validateFolderTokenAndGetNote($folderToken, $noteId);
        }

        $this->sendError(400, 'Token missing');
        return null;
    }

    private function validateFolderTokenAndGetNote(string $folderToken, int $noteId): ?array {
        $stmt = $this->con->prepare('SELECT folder_id, password, access_mode, allowed_users FROM shared_folders WHERE token = ? AND COALESCE(disabled, 0) = 0');
        $stmt->execute([$folderToken]);
        $sharedFolder = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$sharedFolder) {
            $this->sendError(404, 'Shared folder not found');
            return null;
        }

        // Mirror public_note.php: when the share is restricted to specific
        // users, that authentication replaces the folder password barrier.
        $allowedUsersRaw = $sharedFolder['allowed_users'] ?? null;
        $restricted = poznoteShareAllowedUserIds($allowedUsersRaw) !== [];
        if ($restricted) {
            if (!$this->passesUserRestriction($allowedUsersRaw)) {
                return null;
            }
        } elseif (!empty($sharedFolder['password']) && !poznoteNoteIsFolderPasswordExempt($this->con, $noteId)) {
            // The owner can waive the folder share's password for this one
            // note (the padlock on the Shares page); the note still has to
            // live in the shared folder, which the check below enforces.
            $sessionKey = 'public_folder_auth_' . $folderToken;
            if (!poznoteShareIsUnlocked($sessionKey, $sharedFolder['password'])) {
                $this->sendError(401, 'Authentication required');
                return null;
            }
        }

        // The note must live in the shared folder or one of its descendants.
        $stmt = $this->con->prepare(
            'WITH RECURSIVE folder_tree(id) AS (
                SELECT id FROM folders WHERE id = ?
                UNION
                SELECT child.id FROM folders child
                INNER JOIN folder_tree parent_tree ON child.parent_id = parent_tree.id
            )
            SELECT e.id, e.type, e.linked_note_id, e.updated FROM entries e
            WHERE e.id = ? AND e.trash = 0 AND e.folder_id IN (SELECT id FROM folder_tree)'
        );
        $stmt->execute([(int)$sharedFolder['folder_id'], $noteId]);
        $noteEntry = $stmt->fetch(PDO::FETCH_ASSOC);
        // Notes older than the owner's age filter are not on the folder's page
        require_once dirname(__DIR__, 3) . '/note_loader.php';
        $ageCutoff = getNoteAgeFilterCutoff(getNoteAgeFilterDays($this->con));
        if (!$noteEntry || ($ageCutoff !== null && (string)$noteEntry['updated'] < $ageCutoff)) {
            $this->sendError(404, 'Shared note not found');
            return null;
        }

        // A subfolder shared with a password or for named users keeps asking
        // for it when it is reached through the folder above it
        if (!$this->passesProtectedFolder((int)$noteEntry['id'], $restricted, $folderToken, (string)($sharedFolder['password'] ?? ''))) {
            return null;
        }

        // The owner left this note, or a subfolder around it, out of the
        // folder share.
        if (poznoteNoteBlockedFromFolderShare($this->con, (int)$noteEntry['id'], (int)$sharedFolder['folder_id'])) {
            $this->sendError(403, 'Share disabled');
            return null;
        }

        // A shortcut in the shared folder edits the original note it points
        // to (the public page renders the original's content), so writes and
        // the access-mode mapping both target the original note. Placing the
        // shortcut in an edit-shared folder is the owner's decision to expose
        // that note, exactly like the read path already does.
        $resolvedNoteId = (int)$noteEntry['id'];
        $resolvedType = $noteEntry['type'] ?? 'markdown';
        if ($resolvedType === 'linked' && !empty($noteEntry['linked_note_id'])) {
            $stmt = $this->con->prepare('SELECT id, type FROM entries WHERE id = ? AND trash = 0');
            $stmt->execute([(int)$noteEntry['linked_note_id']]);
            $originalNote = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($originalNote) {
                $resolvedNoteId = (int)$originalNote['id'];
                $resolvedType = $originalNote['type'] ?? 'markdown';
            }
        }

        return [
            'note_id' => $resolvedNoteId,
            'password' => null,
            'access_mode' => $this->folderAccessModeForNoteType($sharedFolder['access_mode'] ?? 'read_only', $resolvedType),
            'allowed_users' => $allowedUsersRaw,
            'folder_token' => $folderToken,
            'folder_password' => (string)($sharedFolder['password'] ?? ''),
            'root_folder_id' => (int)$sharedFolder['folder_id'],
            'restriction_passed' => $restricted,
        ];
    }

    /**
     * The rule of the note's page (public_note.php): a note in a folder
     * shared with a password, or for named users, asks for it whatever link
     * leads to the note.
     */
    private function passesProtectedFolder(int $noteId, bool $restrictionPassed, string $folderToken = '', string $folderPassword = ''): bool {
        $gate = poznoteShareFolderGate(poznoteProtectedFolderOfNote($this->con, $noteId), [
            'owner_id' => $GLOBALS['activeUserId'] ?? null,
            'viewer_id' => poznoteShareViewerUserId(),
            'restriction_passed' => $restrictionPassed,
            'password_waived' => poznoteNoteIsFolderPasswordExempt($this->con, $noteId),
            'folder_token' => $folderToken,
            'folder_password' => $folderPassword,
        ]);
        if ($gate === 'ok') {
            return true;
        }
        if ($gate === 'denied') {
            $this->sendError(403, 'You do not have permission to access this shared note');
        } else {
            $this->sendError(401, $gate === 'login' ? 'Login required to access this shared note' : 'Authentication required');
        }
        return false;
    }

    private function folderAccessModeForNoteType($folderAccessMode, string $noteType): string {
        if ($folderAccessMode !== 'edit') {
            return 'read_only';
        }
        if ($noteType === 'tasklist') {
            return 'full';
        }
        return $noteType === 'markdown' ? 'edit' : 'read_only';
    }

    private function validateTokenAndGetNote(string $token): ?array {
        $stmt = $this->con->prepare('SELECT note_id, password, access_mode, allowed_users FROM shared_notes WHERE token = ? AND access_mode IS NOT NULL AND COALESCE(disabled, 0) = 0');
        $stmt->execute([$token]);
        $sharedNote = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$sharedNote) {
            $this->sendError(404, 'Shared note not found');
            return null;
        }
        if (!$this->passesUserRestriction($sharedNote['allowed_users'] ?? null)) {
            return null;
        }
        if (!empty($sharedNote['password'])) {
            $sessionKey = 'public_note_auth_' . $token;
            if (!poznoteShareIsUnlocked($sessionKey, $sharedNote['password'])) {
                $this->sendError(401, 'Authentication required');
                return null;
            }
        }
        $restricted = poznoteShareAllowedUserIds($sharedNote['allowed_users'] ?? null) !== [];
        if (!$this->passesProtectedFolder((int)$sharedNote['note_id'], $restricted)) {
            return null;
        }
        $sharedNote['access_mode'] = $this->normalizeAccessMode($sharedNote['access_mode'] ?? 'full');
        return $sharedNote;
    }

    /**
     * Mirror public_note.php's allowed_users gate for the write API: when the
     * share is restricted to specific users, the requester must be logged in
     * as the share owner or one of the listed users. The owner is the account
     * the token routed us to ($activeUserId in db_connect.php), never the
     * session user, because public token routing overrides the session. The
     * requester is the person signed in, never the account whose notes the
     * session has open (poznoteShareViewerUserId()).
     */
    private function passesUserRestriction($allowedUsersRaw): bool {
        if (empty($allowedUsersRaw)) {
            return true;
        }
        $allowedUserIds = poznoteShareAllowedUserIds($allowedUsersRaw);
        if ($allowedUserIds === []) {
            return true;
        }

        $currentUserId = poznoteShareViewerUserId();
        if ($currentUserId === null) {
            $this->sendError(401, 'Login required to access this shared note');
            return false;
        }

        $ownerId = $GLOBALS['activeUserId'] ?? null;
        if ($ownerId !== null && (int)$currentUserId === (int)$ownerId) {
            return true;
        }

        if (!in_array((int)$currentUserId, $allowedUserIds, true)) {
            $this->sendError(403, 'You do not have permission to access this shared note');
            return false;
        }

        return true;
    }

    private function normalizeAccessMode(string $accessMode): string {
        return in_array($accessMode, ['read_only', 'check_only', 'full', 'edit'], true) ? $accessMode : 'full';
    }

    private function canToggleTasks(string $accessMode): bool {
        return in_array($this->normalizeAccessMode($accessMode), ['check_only', 'full', 'edit'], true);
    }

    private function canEditTaskText(string $accessMode): bool {
        return in_array($this->normalizeAccessMode($accessMode), ['full', 'edit'], true);
    }

    private function canFullyEditTasks(string $accessMode): bool {
        return in_array($this->normalizeAccessMode($accessMode), ['full', 'edit'], true);
    }

    private function getNote(int $noteId): ?array {
        $stmt = $this->con->prepare('SELECT type, entry FROM entries WHERE id = ? AND trash = 0');
        $stmt->execute([$noteId]);
        $note = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$note) {
            $this->sendError(404, 'Note not found');
            return null;
        }
        return $note;
    }

    private function getNoteContent(int $noteId, string $type, string $databaseContent = ''): string {
        $filename = getEntryFilename($noteId, $type);
        $fileContent = '';
        if (file_exists($filename) && is_readable($filename)) {
            $fileContent = file_get_contents($filename);
            if ($fileContent === false) {
                $fileContent = '';
            }
        }

        if ($type === 'tasklist') {
            if ($databaseContent === '') {
                $stmt = $this->con->prepare('SELECT entry FROM entries WHERE id = ?');
                $stmt->execute([$noteId]);
                $databaseContent = (string) ($stmt->fetchColumn() ?: '');
            }

            return resolveTasklistStoredContent($fileContent, $databaseContent);
        }

        if ($fileContent !== '') {
            return $fileContent;
        }

        if ($databaseContent !== '') {
            return $databaseContent;
        }

        $stmt = $this->con->prepare('SELECT entry FROM entries WHERE id = ?');
        $stmt->execute([$noteId]);
        return $stmt->fetchColumn() ?: '';
    }

    /**
     * Normalize a task text submitted by a public (token) visitor.
     * A task is a single line: newlines would let a task-only share write
     * arbitrary extra Markdown lines. Markdown task text is also run through
     * the Markdown sanitizer since it is re-rendered as raw HTML by the
     * preview; tasklist JSON text is always escaped at render time.
     */
    private function normalizePublicTaskText(string $text, string $type): string {
        $text = preg_replace('/[\r\n]+/', ' ', $text);
        if ($type === 'markdown') {
            $text = (string)sanitizeMarkdownContent($text);
        }
        return $text;
    }

    /**
     * Single write path for every public (token) edit. The server-side
     * sanitization, the storage quota and the rule on embedded notes are
     * applied HERE, not in the callers, so that a new public endpoint cannot
     * forget them (GHSA-vv49-2463-g2gj).
     *
     * @return bool false once the error response is sent, nothing written
     */
    private function saveNote(array $sharedNote, string $type, string $content, bool $checkQuota = true): bool {
        $noteId = (int)$sharedNote['note_id'];
        if ($type === 'markdown') {
            $content = (string)sanitizeMarkdownContent($content);
        } elseif ($type !== 'tasklist') {
            $content = (string)sanitizeHtml($content);
        }

        $filename = getEntryFilename($noteId, $type);
        if ($checkQuota) {
            // Only the growth of the note file counts against the storage
            // quota, matching NotesController::update()
            $existingBytes = is_file($filename) ? (int)filesize($filename) : 0;
            $quotaError = poznoteCheckStorageQuota(strlen($content) - $existingBytes);
            if ($quotaError !== null) {
                $this->sendError(403, $quotaError);
                return false;
            }
        }

        // The page shows an embedded note to anyone who opens it: a visitor
        // who writes one in would read notes nobody gave them the link of
        if ($type === 'markdown'
            && poznoteVisitorEmbedsRefused($this->con, $this->getNoteContent($noteId, $type), $content, $this->embedContext($sharedNote))) {
            $this->sendError(403, t('public.errors.embed_not_allowed', [], 'A visitor cannot embed another note in this one. Remove the embedded note, then save again.'));
            return false;
        }

        // Automatic snapshot of the content this write replaces, at most one
        // every ten minutes (same protection the app applies on authenticated
        // edits), so a public editor cannot silently destroy the owner's text.
        poznoteCreateAutomaticSnapshot($this->con, $noteId);

        // The row is written before the file, inside a transaction that only
        // commits once the file is written too: a database that refuses the
        // write (a read-only workspace share opens it with query_only) then
        // leaves the file untouched, instead of a new file behind an error.
        // A visitor of the share wrote this, which the Information dialog of
        // the note reports (lib/write-source.php)
        require_once dirname(__DIR__, 3) . '/lib/write-source.php';
        $this->con->beginTransaction();
        try {
            $stmt = $this->con->prepare('UPDATE entries SET entry = ?, updated = datetime("now"), updated_source = ? WHERE id = ?');
            $stmt->execute([$content, POZNOTE_SOURCE_PUBLIC, $noteId]);

            createDirectoryWithPermissions(dirname($filename));
            if (file_put_contents($filename, $content) === false) {
                throw new RuntimeException('Could not write the note file');
            }
            $this->con->commit();
        } catch (Throwable $e) {
            if ($this->con->inTransaction()) {
                $this->con->rollBack();
            }
            throw $e;
        }
        return true;
    }

    /** How the visitor reached the note, as lib/note-embed.php reads it. */
    private function embedContext(array $sharedNote): array {
        $stmt = $this->con->prepare('SELECT workspace FROM entries WHERE id = ?');
        $stmt->execute([(int)$sharedNote['note_id']]);
        require_once dirname(__DIR__, 3) . '/note_loader.php';
        return [
            'workspace' => (string)($stmt->fetchColumn() ?: ''),
            'folder_token' => (string)($sharedNote['folder_token'] ?? ''),
            'folder_password' => (string)($sharedNote['folder_password'] ?? ''),
            'root_folder_id' => (int)($sharedNote['root_folder_id'] ?? 0),
            'restriction_passed' => !empty($sharedNote['restriction_passed']),
            'owner_id' => $GLOBALS['activeUserId'] ?? null,
            'viewer_id' => poznoteShareViewerUserId(),
            'age_cutoff' => getNoteAgeFilterCutoff(getNoteAgeFilterDays($this->con)),
        ];
    }
    
    private function sendSuccess(array $data): void {
        apiSuccess($data);
    }
    
    private function sendError(int $code, string $message): void {
        // Delegates to lib/api-response.php. Note that FoldersController and
        // TrashController declare the arguments the other way round; the
        // signatures are typed, so a call in the wrong order fails loudly.
        apiFail($message, $code);
    }
}
