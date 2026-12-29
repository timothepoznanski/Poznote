<?php
/**
 * ShareController - RESTful API controller for note sharing
 * 
 * Endpoints:
 *   GET    /api/v1/notes/{noteId}/share          - Get share status
 *   POST   /api/v1/notes/{noteId}/share          - Create/update share link
 *   DELETE /api/v1/notes/{noteId}/share          - Revoke share link
 *   PATCH  /api/v1/notes/{noteId}/share          - Update share settings (indexable, password)
 */

require_once dirname(__DIR__, 3) . '/share_passwords.php';

class ShareController {
    private $con;
    
    public function __construct($con) {
        $this->con = $con;
    }
    
    /**
     * GET /api/v1/notes/{noteId}/share
     * Get share status for a note
     */
    public function show($noteId) {
        try {
            // Verify note exists
            $stmt = $this->con->prepare('SELECT id, workspace, type, folder_id FROM entries WHERE id = ?');
            $stmt->execute([$noteId]);
            $noteRow = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$noteRow) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Note not found']);
                return;
            }
            
            $noteWorkspace = $noteRow['workspace'] ?? '';
            $noteType = $noteRow['type'] ?? 'markdown';
            
            // Get share info
            $stmt = $this->con->prepare('SELECT token, indexable, password, password_encrypted, access_mode, allowed_users, disabled FROM shared_notes WHERE note_id = ? AND access_mode IS NOT NULL LIMIT 1');
            $stmt->execute([$noteId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$row) {
                echo json_encode([
                    'success' => true,
                    'public' => false,
                    'noteType' => $noteType,
                    'accessMode' => $this->sanitizeAccessMode('full', $noteType),
                    'workspace' => $noteWorkspace,
                    'sharedViaFolder' => $this->findSharingFolder($noteRow['folder_id'] ?? null, (int)$noteId),
                    'folderPasswordExempt' => poznoteNoteIsFolderPasswordExempt($this->con, (int)$noteId)
                ]);
                return;
            }
            
            $token = $row['token'];
            $indexable = isset($row['indexable']) ? (int)$row['indexable'] : 0;
            $hasPassword = !empty($row['password']);
            $accessMode = $this->sanitizeAccessMode($row['access_mode'] ?? 'full', $noteType);
            
            $allowedUsers = !empty($row['allowed_users']) ? json_decode($row['allowed_users'], true) : null;

            $urls = $this->buildUrls($token);
            
            echo json_encode([
                'success' => true,
                'public' => true,
                'url' => $urls['path'],
                'url_query' => $urls['query'],
                'url_workspace' => $urls['workspace'],
                'indexable' => $indexable,
                'hasPassword' => $hasPassword,
                'passwordValue' => poznoteDecryptSharePassword($row['password_encrypted'] ?? ''),
                'noteType' => $noteType,
                'accessMode' => $accessMode,
                'workspace' => $noteWorkspace,
                'allowed_users' => $allowedUsers,
                'disabled' => (int)($row['disabled'] ?? 0),
                'folderPasswordExempt' => poznoteNoteIsFolderPasswordExempt($this->con, (int)$noteId)
            ]);
            
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Server error: ' . $e->getMessage()]);
        }
    }
    
    /**
     * POST /api/v1/notes/{noteId}/share
     * Create or renew share link
     * Body: { custom_token?, theme?, indexable?, password? }
     */
    public function store($noteId) {
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        
        try {
            // Verify note exists
            $stmt = $this->con->prepare('SELECT id, heading, workspace, type FROM entries WHERE id = ?');
            $stmt->execute([$noteId]);
            $noteRow = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$noteRow) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Note not found']);
                return;
            }

            $noteWorkspace = $noteRow['workspace'] ?? '';
            $noteType = $noteRow['type'] ?? 'markdown';

            // Handle custom token
            $custom = isset($input['custom_token']) ? trim($input['custom_token']) : '';
            if ($custom !== '') {
                if (!preg_match('/^[A-Za-z0-9\-_.]{4,128}$/', $custom)) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => t('public.errors.link_invalid', [], 'Invalid custom link. Allowed characters: letters, numbers, -, _, . (4 to 128 characters)'), 'error_code' => 'invalid_custom_link']);
                    return;
                }
                
                $token = $custom;
            } else {
                $token = bin2hex(random_bytes(16));
            }

            // Register in global registry (master.db)
            require_once dirname(__DIR__, 3) . '/users/db_master.php';
            
            // Check global uniqueness (across all users)
            if (!isTokenAvailable($token, $_SESSION['user_id'], 'note', (int)$noteId)) {
                http_response_code(409);
                echo json_encode(['success' => false, 'error' => t('public.errors.link_in_use', [], 'This custom link is already in use'), 'error_code' => 'link_already_in_use']);
                return;
            }
            
            $theme = isset($input['theme']) ? trim($input['theme']) : null;
            $indexable = isset($input['indexable']) ? (int)$input['indexable'] : 0;
            // Like the password: kept as it is when the request does not name it
            $allowedUsersProvided = array_key_exists('allowed_users', $input);
            $allowedUsers = poznoteShareAllowedUsersInput($input['allowed_users'] ?? null);
            if (isset($allowedUsers['error'])) {
                http_response_code($allowedUsers['status']);
                echo json_encode(['success' => false, 'error' => $allowedUsers['error']]);
                return;
            }
            $passwordProvided = array_key_exists('password', $input);
            $password = $passwordProvided ? trim($input['password'] ?? '') : '';
            $accessMode = $this->sanitizeAccessMode($input['access_mode'] ?? 'full', $noteType);
            
            // Check if share already exists
            $stmt = $this->con->prepare('SELECT id, token, password, password_encrypted, allowed_users FROM shared_notes WHERE note_id = ? LIMIT 1');
            $stmt->execute([$noteId]);
            $existingShare = $stmt->fetch(PDO::FETCH_ASSOC);
            $existsRow = $existingShare['id'] ?? null;
            if ($passwordProvided && !poznoteSharePasswordAccepted($password, [$existingShare['password'] ?? null])) {
                http_response_code(400);
                echo json_encode(poznoteSharePasswordTooShortResponse());
                return;
            }
            $hashedPassword = $passwordProvided
                ? poznoteSharePasswordHash($password, [$existingShare['password'] ?? null])
                : ($existingShare['password'] ?? null);
            $encryptedPassword = $passwordProvided
                ? poznoteEncryptSharePassword($password)
                : ($existingShare['password_encrypted'] ?? null);
            $allowedUsersStored = $allowedUsersProvided
                ? ($allowedUsers['ids'] !== [] ? json_encode($allowedUsers['ids']) : null)
                : ($existingShare['allowed_users'] ?? null);
            
            $oldToken = null;
            if ($existsRow) {
                $oldToken = $existingShare['token'] ?? null;
            }

            if ($existsRow) {
                $stmt = $this->con->prepare('UPDATE shared_notes SET token = ?, theme = ?, indexable = ?, password = ?, password_encrypted = ?, access_mode = ?, allowed_users = ?, created = CURRENT_TIMESTAMP WHERE note_id = ?');
                $stmt->execute([$token, $theme, $indexable, $hashedPassword, $encryptedPassword, $accessMode, $allowedUsersStored, $noteId]);
                
                if ($oldToken && $oldToken !== $token) {
                    unregisterSharedLink($oldToken);
                }
            } else {
                $stmt = $this->con->prepare('INSERT INTO shared_notes (note_id, token, theme, indexable, password, password_encrypted, access_mode, allowed_users) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                $stmt->execute([$noteId, $token, $theme, $indexable, $hashedPassword, $encryptedPassword, $accessMode, $allowedUsersStored]);
            }
            
            registerSharedLink($token, $_SESSION['user_id'], 'note', (int)$noteId);

            $urls = $this->buildUrls($token);

            // note.shared webhook, best-effort: a failing endpoint must not
            // break a share that already succeeded. Delivery is scoped to the
            // webhooks of the account owning the note.
            try {
                require_once dirname(__DIR__, 3) . '/WebhookDispatcher.php';
                (new WebhookDispatcher())->dispatchNoteShared(
                    (int)(getCurrentUserId() ?? 0),
                    [
                        'id' => (int)$noteId,
                        'heading' => (string)($noteRow['heading'] ?? ''),
                        'workspace' => (string)$noteWorkspace,
                    ],
                    [
                        'token' => $token,
                        // buildUrls returns protocol-relative URLs (//host/…);
                        // receivers need an absolute one they can open.
                        'url' => (function_exists('getProtocol') ? getProtocol() . ':' : 'https:') . $urls['path'],
                        'has_password' => !empty($hashedPassword),
                    ],
                    (bool)$existsRow
                );
            } catch (Throwable $e) {
                error_log('note.shared webhook failed: ' . $e->getMessage());
            }
            
            http_response_code($existsRow ? 200 : 201);
            echo json_encode([
                'success' => true,
                'public' => true,
                'url' => $urls['path'],
                'url_query' => $urls['query'],
                'url_workspace' => $urls['workspace'],
                'hasPassword' => !empty($hashedPassword),
                'passwordValue' => poznoteDecryptSharePassword($encryptedPassword),
                'allowed_users' => poznoteShareAllowedUserIds($allowedUsersStored) ?: null,
                'noteType' => $noteType,
                'accessMode' => $accessMode,
                'workspace' => $noteWorkspace
            ]);
            
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Server error: ' . $e->getMessage()]);
        }
    }
    
    /**
     * DELETE /api/v1/notes/{noteId}/share
     * Revoke share link
     */
    public function destroy($noteId) {
        try {
            // Verify note exists
            $stmt = $this->con->prepare('SELECT id FROM entries WHERE id = ?');
            $stmt->execute([$noteId]);
            if (!$stmt->fetch()) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Note not found']);
                return;
            }
            
            // Remove from global registry first
            $stmtToken = $this->con->prepare('SELECT token FROM shared_notes WHERE note_id = ? AND access_mode IS NOT NULL');
            $stmtToken->execute([$noteId]);
            $token = $stmtToken->fetchColumn();
            if ($token) {
                require_once dirname(__DIR__, 3) . '/users/db_master.php';
                unregisterSharedLink($token);
            }

            $stmt = $this->con->prepare('DELETE FROM shared_notes WHERE note_id = ? AND access_mode IS NOT NULL');
            $stmt->execute([$noteId]);
            
            echo json_encode(['success' => true, 'revoked' => true]);
            
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Server error: ' . $e->getMessage()]);
        }
    }
    
    /**
     * PATCH /api/v1/notes/{noteId}/share
     * Update share settings (indexable, password, token, access mode)
     * Body: { indexable?, password?, custom_token?, access_mode? }
     */
    public function update($noteId) {
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        
        try {
            // Verify note exists
            $stmt = $this->con->prepare('SELECT id, type FROM entries WHERE id = ?');
            $stmt->execute([$noteId]);
            $noteRow = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$noteRow) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Note not found']);
                return;
            }

            $noteType = $noteRow['type'] ?? 'markdown';

            // `password_exempt` (this note reachable without the password of
            // the folder share it sits in) belongs to the NOTE, not to one
            // share row: a note can carry both its own share row and the
            // marker row that holds a per-note block, and the public pages
            // treat it as exempt as soon as one row says so. So the flag is
            // written to every row of the note, whichever way it is shared.
            $exemptRequested = array_key_exists('password_exempt', $input);
            $nextExempt = $exemptRequested ? (!empty($input['password_exempt']) ? 1 : 0) : null;
            if ($exemptRequested) {
                $stmtExempt = $this->con->prepare('UPDATE shared_notes SET password_exempt = ? WHERE note_id = ?');
                $stmtExempt->execute([$nextExempt, $noteId]);
            }

            // A note without its own share can still be reached through a
            // shared folder. `disabled` (a per-note block) and the exemption
            // are then kept on a per-note marker row (access_mode NULL), so
            // the action only affects this note, never the folder share.
            if (array_key_exists('disabled', $input) || $exemptRequested) {
                $stmtDirect = $this->con->prepare('SELECT id FROM shared_notes WHERE note_id = ? AND access_mode IS NOT NULL LIMIT 1');
                $stmtDirect->execute([$noteId]);
                if (!$stmtDirect->fetch()) {
                    $stmtMarker = $this->con->prepare('SELECT id, COALESCE(disabled, 0) AS disabled, COALESCE(password_exempt, 0) AS password_exempt FROM shared_notes WHERE note_id = ? AND access_mode IS NULL LIMIT 1');
                    $stmtMarker->execute([$noteId]);
                    $marker = $stmtMarker->fetch(PDO::FETCH_ASSOC) ?: null;

                    // Each flag keeps its stored value unless this request
                    // names it: removing a block must not lift a password
                    // exemption, and the other way round.
                    $markerDisabled = array_key_exists('disabled', $input)
                        ? (!empty($input['disabled']) ? 1 : 0)
                        : (int)($marker['disabled'] ?? 0);
                    $markerExempt = (int)($marker['password_exempt'] ?? ($nextExempt ?? 0));

                    if ($marker) {
                        if ($markerDisabled === 0 && $markerExempt === 0) {
                            $delStmt = $this->con->prepare('DELETE FROM shared_notes WHERE id = ?');
                            $delStmt->execute([(int)$marker['id']]);
                        } else {
                            $updStmt = $this->con->prepare('UPDATE shared_notes SET disabled = ? WHERE id = ?');
                            $updStmt->execute([$markerDisabled, (int)$marker['id']]);
                        }
                    } elseif ($markerDisabled === 1 || $markerExempt === 1) {
                        // The token is never published nor registered; it only
                        // satisfies the UNIQUE NOT NULL constraint.
                        $insStmt = $this->con->prepare('INSERT INTO shared_notes (note_id, token, access_mode, disabled, password_exempt) VALUES (?, ?, NULL, ?, ?)');
                        $insStmt->execute([$noteId, 'blocked_' . bin2hex(random_bytes(16)), $markerDisabled, $markerExempt]);
                    }

                    echo json_encode(['success' => true, 'disabled' => $markerDisabled, 'password_exempt' => $markerExempt]);
                    return;
                }
            }

            $updates = [];
            $params = [];

            if (isset($input['custom_token'])) {
                $custom = trim($input['custom_token']);
                if ($custom !== '') {
                    if (!preg_match('/^[A-Za-z0-9\-_.]{4,128}$/', $custom)) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error' => t('public.errors.link_invalid', [], 'Invalid custom link. Allowed characters: letters, numbers, -, _, . (4 to 128 characters)'), 'error_code' => 'invalid_custom_link']);
                        return;
                    }

                    require_once dirname(__DIR__, 3) . '/users/db_master.php';

                    if (!isTokenAvailable($custom, $_SESSION['user_id'], 'note', (int)$noteId)) {
                        http_response_code(409);
                        echo json_encode(['success' => false, 'error' => t('public.errors.link_in_use', [], 'This custom link is already in use'), 'error_code' => 'link_already_in_use']);
                        return;
                    }

                    $updates[] = 'token = ?';
                    $params[] = $custom;
                }
            }
            
            if (isset($input['indexable'])) {
                $updates[] = 'indexable = ?';
                $params[] = (int)$input['indexable'];
            }
            
            if (array_key_exists('password', $input)) {
                $password = trim($input['password'] ?? '');
                $stmtHashes = $this->con->prepare('SELECT password FROM shared_notes WHERE note_id = ? AND password IS NOT NULL');
                $stmtHashes->execute([$noteId]);
                $storedHashes = $stmtHashes->fetchAll(PDO::FETCH_COLUMN);
                if (!poznoteSharePasswordAccepted($password, $storedHashes)) {
                    http_response_code(400);
                    echo json_encode(poznoteSharePasswordTooShortResponse());
                    return;
                }
                $hashedPassword = poznoteSharePasswordHash($password, $storedHashes);
                $encryptedPassword = poznoteEncryptSharePassword($password);
                $updates[] = 'password = ?';
                $params[] = $hashedPassword;
                $updates[] = 'password_encrypted = ?';
                $params[] = $encryptedPassword;
            }

            if (array_key_exists('access_mode', $input)) {
                $updates[] = 'access_mode = ?';
                $params[] = $this->sanitizeAccessMode($input['access_mode'], $noteType);
            }

            if (array_key_exists('allowed_users', $input)) {
                $allowedUsers = poznoteShareAllowedUsersInput($input['allowed_users']);
                if (isset($allowedUsers['error'])) {
                    http_response_code($allowedUsers['status']);
                    echo json_encode(['success' => false, 'error' => $allowedUsers['error']]);
                    return;
                }
                $updates[] = 'allowed_users = ?';
                $params[] = $allowedUsers['ids'] !== [] ? json_encode($allowedUsers['ids']) : null;
            }

            // Revoke-as-disable: the share row (token, settings) is kept but the
            // public link stops resolving until the share is re-enabled.
            if (array_key_exists('disabled', $input)) {
                $updates[] = 'disabled = ?';
                $params[] = !empty($input['disabled']) ? 1 : 0;
            }

            if (empty($updates)) {
                $response = ['success' => true, 'message' => 'No changes'];
                if ($exemptRequested) {
                    $response = ['success' => true, 'password_exempt' => $nextExempt];
                }
                echo json_encode($response);
                return;
            }

            $oldToken = null;
            if (isset($input['custom_token'])) {
                $stmtToken = $this->con->prepare('SELECT token FROM shared_notes WHERE note_id = ? AND access_mode IS NOT NULL');
                $stmtToken->execute([$noteId]);
                $oldToken = $stmtToken->fetchColumn();
            }
            
            $params[] = $noteId;
            $sql = 'UPDATE shared_notes SET ' . implode(', ', $updates) . ' WHERE note_id = ? AND access_mode IS NOT NULL';
            $stmt = $this->con->prepare($sql);
            $stmt->execute($params);

            if (isset($input['custom_token'])) {
                $newToken = trim($input['custom_token']);
                require_once dirname(__DIR__, 3) . '/users/db_master.php';

                if ($oldToken && $oldToken !== $newToken) {
                    unregisterSharedLink($oldToken);
                }

                registerSharedLink($newToken, $_SESSION['user_id'], 'note', (int)$noteId);
            }
            
            $response = ['success' => true];
            if (isset($input['custom_token'])) {
                $response['token'] = trim($input['custom_token']);
            }
            if (isset($input['indexable'])) {
                $response['indexable'] = (int)$input['indexable'];
            }
            if (array_key_exists('password', $input)) {
                $response['hasPassword'] = trim($input['password'] ?? '') !== '';
                $response['passwordValue'] = trim($input['password'] ?? '');
            }
            if (array_key_exists('access_mode', $input)) {
                $response['accessMode'] = $this->sanitizeAccessMode($input['access_mode'], $noteType);
            }
            if (array_key_exists('allowed_users', $input)) {
                $response['allowed_users'] = ($allowedUsers['ids'] ?? []) ?: null;
            }
            if (array_key_exists('disabled', $input)) {
                $response['disabled'] = !empty($input['disabled']) ? 1 : 0;
            }
            if ($exemptRequested) {
                $response['password_exempt'] = $nextExempt;
            }

            echo json_encode($response);
            
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Server error: ' . $e->getMessage()]);
        }
    }
    
    /**
     * Build public URLs from token
     */
    /**
     * The nearest shared folder among the note's folder and its ancestors,
     * or null when no folder share covers the note.
     */
    private function findSharingFolder($folderId, int $noteId = 0): ?array {
        if (empty($folderId)) {
            return null;
        }
        $stmt = $this->con->prepare(
            'WITH RECURSIVE folder_path(id, parent_id, depth) AS (
                SELECT f.id, f.parent_id, 0
                FROM folders f
                WHERE f.id = ?
                UNION ALL
                SELECT parent.id, parent.parent_id, folder_path.depth + 1
                FROM folders parent
                INNER JOIN folder_path ON folder_path.parent_id = parent.id
                WHERE folder_path.depth < 64
            )
            SELECT fo.id, fo.name, sf.token
            FROM folder_path
            INNER JOIN shared_folders sf ON sf.folder_id = folder_path.id
            INNER JOIN folders fo ON fo.id = folder_path.id
            ORDER BY folder_path.depth ASC
            LIMIT 1'
        );
        $stmt->execute([(int)$folderId]);
        $folder = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$folder) {
            return null;
        }
        $result = ['folderId' => (int)$folder['id'], 'folderName' => (string)$folder['name']];
        // The note has no token of its own: its public page goes through the
        // folder token, the URL the Shares page opens for it
        if ($noteId > 0 && !empty($folder['token'])) {
            $result['url'] = $this->publicBaseUrl()
                . '/public_note.php?id=' . $noteId . '&folder_token=' . rawurlencode((string)$folder['token']);
        }
        return $result;
    }

    private function buildUrls($token) {
        $base = $this->publicBaseUrl();
        return [
            'query' => $base . '/public_note.php?token=' . rawurlencode($token),
            'path' => $base . '/' . rawurlencode($token),
            'workspace' => $base . '/workspace/' . rawurlencode($token)
        ];
    }

    private function publicBaseUrl(): string {
        $host = getExternalHostWithPort();
        $scriptDir = dirname($_SERVER['SCRIPT_NAME']);
        if ($scriptDir === '/' || $scriptDir === '\\' || $scriptDir === '.') {
            $scriptDir = '';
        }
        // Go up from /api/v1 to root
        $scriptDir = dirname(dirname($scriptDir));
        if ($scriptDir === '/' || $scriptDir === '\\' || $scriptDir === '.') {
            $scriptDir = '';
        }
        $scriptDir = rtrim($scriptDir, '/\\');
        $base = '//' . $host . ($scriptDir ? '/' . ltrim($scriptDir, '/\\') : '');
        // Through the MCP server the request host is its internal address
        return poznoteServiceTokenInstanceBaseUrl() ?? $base;
    }

    private function sanitizeAccessMode($accessMode, string $noteType): string {
        $normalizedMode = is_string($accessMode) ? trim($accessMode) : '';

        if ($noteType === 'tasklist') {
            $allowedModes = ['read_only', 'check_only', 'full'];
            return in_array($normalizedMode, $allowedModes, true) ? $normalizedMode : 'full';
        }

        // Notes (Markdown): read-only by default, 'edit' lets public
        // visitors change the note text. Other types (linked, ...) never
        // accept 'edit' and always fall back to read-only.
        if ($noteType === 'markdown') {
            return $normalizedMode === 'edit' ? 'edit' : 'read_only';
        }

        return 'read_only';
    }
}
