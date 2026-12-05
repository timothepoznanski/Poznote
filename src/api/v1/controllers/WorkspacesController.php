<?php
/**
 * WorkspacesController - RESTful API controller for workspaces
 * 
 * Endpoints:
 *   GET    /api/v1/workspaces          - List all workspaces (with their tags and color)
 *   POST   /api/v1/workspaces          - Create a new workspace (optional tags and color)
 *   PATCH  /api/v1/workspaces/{name}   - Rename a workspace and/or set its tags or color
 *   DELETE /api/v1/workspaces/{name}   - Delete a workspace
 *   GET    /api/v1/workspaces/{name}/shares - Accounts the workspace is shared with
 *   PUT    /api/v1/workspaces/{name}/shares - Replace them (allowed_users, read_only_users)
 *   DELETE /api/v1/workspaces/{name}/shares - Stop sharing the workspace
 */

class WorkspacesController {
    private $con;
    
    public function __construct($con) {
        $this->con = $con;
    }

    private function requireActiveAccountOwner(): bool {
        if (function_exists('isActiveAccountOwnedForApiRequest') && !isActiveAccountOwnedForApiRequest()) {
            http_response_code(403);
            $message = function_exists('getActiveAccountOwnerRequiredMessage')
                ? getActiveAccountOwnerRequiredMessage()
                : 'This account\'s settings are not accessible because you are not the owner of this account.';
            echo json_encode(['success' => false, 'message' => $message]);
            return false;
        }

        return true;
    }
    
    /**
     * GET /api/v1/workspaces
     * List all workspaces
     */
    public function index() {
        try {
            $scopedWorkspaceName = function_exists('getSharedWorkspaceScopeName') ? getSharedWorkspaceScopeName() : null;
            if ($scopedWorkspaceName !== null) {
                // A session confined to a workspace shared with it (auth.php)
                // sees that workspace alone, not the owner's other ones.
                $stmt = $this->con->prepare('SELECT name, created, tags, color FROM workspaces WHERE name = ?');
                $stmt->execute([$scopedWorkspaceName]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } else {
                // The order the user arranged on workspaces.php: the sidebar
                // workspace menu and every other consumer of this endpoint
                // shows the list as it comes back.
                $stmt = $this->con->query('SELECT name, created, tags, color FROM workspaces ORDER BY ' . poznoteWorkspaceOrderBy($this->con));
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }

            // Tags are stored comma-separated; expose them as a list. The
            // color is the stored value (palette id or '#rrggbb') plus the hex
            // it resolves to, null when the workspace has none.
            $rows = array_map(function ($row) {
                $row['tags'] = poznoteParseWorkspaceTags($row['tags'] ?? '');
                $row['color'] = ($row['color'] ?? '') !== '' ? (string)$row['color'] : null;
                $row['color_hex'] = $row['color'] !== null ? (resolveNoteColorHex($row['color']) ?: null) : null;
                return $row;
            }, $rows);
            
            // Get current user
            $currentUser = getCurrentUser();
            $username = $currentUser['username'] ?? null;
            
            // Acting as
            $actingAs = null;
            if (function_exists('isActiveAccountOwnedByAuthenticatedUser') && !isActiveAccountOwnedByAuthenticatedUser()) {
                 $authUser = getAuthenticatedUser();
                 if ($authUser) {
                     $actingAs = ($authUser['display_name'] ?? '') ?: $authUser['username'];
                 }
            }
            
            echo json_encode([
                'success' => true,
                'workspaces' => $rows,
                'username' => $username,
                'acting_as' => $actingAs
            ]);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'message' => 'Error fetching workspaces: ' . $e->getMessage()
            ]);
        }
    }
    
    /**
     * POST /api/v1/workspaces
     * Create a new workspace
     * Body: { "name": "workspace_name", "tags": ["school", "psycho"], "color": "blue" }
     * (tags optional: an array or a comma-separated string; color optional: a
     * palette id or '#rrggbb')
     */
    public function store() {
        if (!$this->requireActiveAccountOwner()) {
            return;
        }

        $input = json_decode(file_get_contents('php://input'), true);
        
        if (!$input) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid JSON request body']);
            return;
        }
        
        $name = trim($input['name'] ?? '');
        
        if ($name === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'name is required']);
            return;
        }
        
        if (!preg_match('/^[\p{L}0-9 _-]+$/u', $name)) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => 'Invalid name: use letters (including accented), numbers, spaces, dash or underscore only'
            ]);
            return;
        }
        
        $hasColor = false;
        $color = self::parseColorInput($input, $hasColor);
        if ($color === false) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid color: use a palette id or #rrggbb']);
            return;
        }

        try {
            // Check if workspace already exists
            $check = $this->con->prepare("SELECT COUNT(*) FROM workspaces WHERE name = ?");
            $check->execute([$name]);
            if ((int)$check->fetchColumn() > 0) {
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'Workspace already exists']);
                return;
            }
            
            $tags = poznoteParseWorkspaceTags($input['tags'] ?? []);

            $stmt = $this->con->prepare("INSERT INTO workspaces (name, tags, color) VALUES (?, ?, ?)");
            if ($stmt->execute([$name, poznoteSerializeWorkspaceTags($tags), $color])) {
                // A new workspace starts unshared (users/db_master.php)
                require_once dirname(__DIR__, 3) . '/users/db_master.php';
                forgetStaleWorkspaceShares((int)(getCurrentUserId() ?? 0), $name);

                require_once dirname(__DIR__, 3) . '/ActivityLog.php';
                logActivity(ACTIVITY_WORKSPACE_CREATED, ['workspace' => $name], 'api');

                http_response_code(201);
                echo json_encode(['success' => true, 'name' => $name, 'tags' => $tags, 'color' => $color]);
            } else {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Error creating workspace']);
            }
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Error creating workspace: ' . $e->getMessage()]);
        }
    }
    
    /**
     * PATCH /api/v1/workspaces/{name}
     * Rename a workspace and/or replace its tags and/or set its color
     * Body: { "new_name": "new_workspace_name", "tags": ["school"], "color": "#3b82f6" }
     * (all optional, at least one required; tags replace the whole list, an
     * empty color clears it)
     */
    public function update($name) {
        if (!$this->requireActiveAccountOwner()) {
            return;
        }

        $name = urldecode($name);
        $input = json_decode(file_get_contents('php://input'), true);
        
        if (!$input) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid JSON request body']);
            return;
        }
        
        $newName = trim($input['new_name'] ?? '');
        $hasTags = array_key_exists('tags', $input);
        $tags = $hasTags ? poznoteParseWorkspaceTags($input['tags']) : null;
        $hasColor = false;
        $color = self::parseColorInput($input, $hasColor);
        if ($color === false) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid color: use a palette id or #rrggbb']);
            return;
        }

        if ($name === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Workspace name is required']);
            return;
        }

        if ($newName === '' && !$hasTags && !$hasColor) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'new_name, tags or color is required']);
            return;
        }

        if ($newName !== '' && !preg_match('/^[\p{L}0-9 _-]+$/u', $newName)) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => 'Invalid new name: use letters (including accented), numbers, spaces, dash or underscore only'
            ]);
            return;
        }
        
        try {
            // Ensure the source workspace exists
            $checkOld = $this->con->prepare("SELECT COUNT(*) FROM workspaces WHERE name = ?");
            $checkOld->execute([$name]);
            if ((int)$checkOld->fetchColumn() === 0) {
                http_response_code(404);
                echo json_encode([
                    'success' => false,
                    'message' => function_exists('t') ? t('api.errors.workspace_not_found', [], 'Workspace not found') : 'Workspace not found'
                ]);
                return;
            }
            
            // Tags and/or color only: no rename involved
            if ($newName === '' || $newName === $name) {
                if ($hasTags) {
                    $stmt = $this->con->prepare("UPDATE workspaces SET tags = ? WHERE name = ?");
                    $stmt->execute([poznoteSerializeWorkspaceTags($tags ?? []), $name]);
                }
                if ($hasColor) {
                    $stmt = $this->con->prepare("UPDATE workspaces SET color = ? WHERE name = ?");
                    $stmt->execute([$color, $name]);
                }
                echo json_encode([
                    'success' => true,
                    'old_name' => $name,
                    'new_name' => $name,
                    'tags' => $hasTags ? $tags : null,
                    'color' => $hasColor ? $color : null
                ]);
                return;
            }

            // Ensure the target name does not already exist
            $checkNew = $this->con->prepare("SELECT COUNT(*) FROM workspaces WHERE name = ?");
            $checkNew->execute([$newName]);
            if ((int)$checkNew->fetchColumn() > 0) {
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'Target workspace name already exists']);
                return;
            }
            
            // Update entries, folders and workspaces table
            $stmt = $this->con->prepare("UPDATE entries SET workspace = ? WHERE workspace = ?");
            $stmt->execute([$newName, $name]);
            
            $stmt = $this->con->prepare("UPDATE folders SET workspace = ? WHERE workspace = ?");
            $stmt->execute([$newName, $name]);

            // The AI assistant's conversations of the workspace follow it
            require_once dirname(__DIR__, 3) . '/lib/ai-conversations.php';
            aiConversationsRenameWorkspace($this->con, $name, $newName);
            
            // Update default_workspace setting if it references the old name
            try {
                $stmt = $this->con->prepare('SELECT value FROM settings WHERE key = ?');
                $stmt->execute(['default_workspace']);
                $currentDefault = $stmt->fetchColumn();
                if ($currentDefault === $name) {
                    $stmt = $this->con->prepare('UPDATE settings SET value = ? WHERE key = ?');
                    $stmt->execute([$newName, 'default_workspace']);
                }
            } catch (Exception $e) {
                // Non-fatal
                error_log('WorkspacesController: update() failed: ' . $e->getMessage());
            }
            
            $stmt = $this->con->prepare("UPDATE workspaces SET name = ? WHERE name = ?");
            if ($stmt->execute([$newName, $name])) {
                // The accounts it is shared with follow the new name, as on
                // workspaces.php (master.db workspace_shares)
                require_once dirname(__DIR__, 3) . '/users/db_master.php';
                renameWorkspaceShares((int)(getCurrentUserId() ?? 0), $name, $newName);

                if ($hasTags) {
                    $stmt = $this->con->prepare("UPDATE workspaces SET tags = ? WHERE name = ?");
                    $stmt->execute([poznoteSerializeWorkspaceTags($tags), $newName]);
                }
                if ($hasColor) {
                    $stmt = $this->con->prepare("UPDATE workspaces SET color = ? WHERE name = ?");
                    $stmt->execute([$color, $newName]);
                }
                echo json_encode([
                    'success' => true,
                    'old_name' => $name,
                    'new_name' => $newName,
                    'tags' => $hasTags ? $tags : null,
                    'color' => $hasColor ? $color : null
                ]);
            } else {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Error renaming workspace']);
            }
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Error renaming workspace: ' . $e->getMessage()]);
        }
    }
    
    /**
     * Color field of a request body. Sets $present to whether the field was
     * sent at all. Returns null when absent or empty (clears the color), the
     * value to store (palette id or normalized '#rrggbb') otherwise, or false
     * when the value is not a color.
     */
    private static function parseColorInput(array $input, bool &$present) {
        $present = array_key_exists('color', $input);
        if (!$present) {
            return null;
        }
        $raw = trim((string)($input['color'] ?? ''));
        if ($raw === '') {
            return null;
        }
        $normalized = normalizeStoredNoteColor($raw);
        return $normalized === null ? false : $normalized;
    }

    /**
     * DELETE /api/v1/workspaces/{name}
     * Delete a workspace
     */
    public function destroy($name) {
        if (!$this->requireActiveAccountOwner()) {
            return;
        }

        $name = urldecode($name);
        
        if ($name === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid workspace']);
            return;
        }
        
        try {
            // Ensure workspace exists before trying to delete
            $check = $this->con->prepare("SELECT COUNT(*) FROM workspaces WHERE name = ?");
            $check->execute([$name]);
            if ((int)$check->fetchColumn() === 0) {
                http_response_code(404);
                echo json_encode([
                    'success' => false,
                    'message' => function_exists('t') ? t('api.errors.workspace_not_found', [], 'Workspace not found') : 'Workspace not found'
                ]);
                return;
            }
            
            // Cannot delete the last workspace
            $countAll = $this->con->query("SELECT COUNT(*) FROM workspaces")->fetchColumn();
            if ((int)$countAll <= 1) {
                http_response_code(400);
                echo json_encode([
                    'success' => false,
                    'message' => function_exists('t') ? t('api.errors.cannot_delete_last_workspace', [], 'Cannot delete the last workspace') : 'Cannot delete the last workspace'
                ]);
                return;
            }
            
            // Check if this workspace is set as the default workspace
            $currentDefaultWorkspace = null;
            try {
                $stmt = $this->con->prepare('SELECT value FROM settings WHERE key = ?');
                $stmt->execute(['default_workspace']);
                $currentDefaultWorkspace = $stmt->fetchColumn();
            } catch (Exception $e) {
                // Settings table may not exist - ignore
                error_log('WorkspacesController: destroy() failed: ' . $e->getMessage());
            }
            
            // Check if this workspace is set as the last opened workspace
            $currentLastOpened = null;
            try {
                $stmt = $this->con->prepare('SELECT value FROM settings WHERE key = ?');
                $stmt->execute(['last_opened_workspace']);
                $currentLastOpened = $stmt->fetchColumn();
            } catch (Exception $e) {
                // Settings table may not exist - ignore
                error_log('WorkspacesController: destroy() failed: ' . $e->getMessage());
            }
            
            // Find another workspace to move notes to
            $otherWs = $this->con->prepare("SELECT name FROM workspaces WHERE name != ? ORDER BY name LIMIT 1");
            $otherWs->execute([$name]);
            $targetWorkspace = $otherWs->fetchColumn();
            
            // Move notes from this workspace to another before deleting
            $stmt = $this->con->prepare("UPDATE entries SET workspace = ? WHERE workspace = ?");
            $stmt->execute([$targetWorkspace, $name]);
            $movedNotes = $stmt->rowCount();
            
            // If the deleted workspace was the default workspace, go back to
            // "never chose", which opens each browser's own last workspace
            // (issue #1825)
            if ($currentDefaultWorkspace === $name) {
                try {
                    $resetStmt = $this->con->prepare('DELETE FROM settings WHERE key = ?');
                    $resetStmt->execute(['default_workspace']);
                } catch (Exception $e) {
                    // If settings update fails, continue - it's not critical for workspace deletion
                    error_log('WorkspacesController: destroy() failed: ' . $e->getMessage());
                }
            }
            
            // If the deleted workspace was the last opened workspace, update to target workspace
            if ($currentLastOpened === $name) {
                try {
                    $resetStmt = $this->con->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)');
                    $resetStmt->execute(['last_opened_workspace', $targetWorkspace]);
                } catch (Exception $e) {
                    // If settings update fails, continue - it's not critical for workspace deletion
                    error_log('WorkspacesController: destroy() failed: ' . $e->getMessage());
                }
            }
            
            $stmt = $this->con->prepare("DELETE FROM workspaces WHERE name = ?");
            if ($stmt->execute([$name])) {
                // The accounts it was shared with lose it, as on
                // workspaces.php (master.db workspace_shares)
                require_once dirname(__DIR__, 3) . '/users/db_master.php';
                deleteWorkspaceShares((int)(getCurrentUserId() ?? 0), $name);

                // notes_moved, not notes_deleted: this endpoint reassigns the
                // notes to $targetWorkspace instead of destroying them.
                require_once dirname(__DIR__, 3) . '/ActivityLog.php';
                logActivity(ACTIVITY_WORKSPACE_DELETED, [
                    'workspace' => $name,
                    'notes_moved' => $movedNotes,
                    'moved_to' => $targetWorkspace,
                ], 'api');

                echo json_encode(['success' => true]);
            } else {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Error deleting workspace']);
            }
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Error deleting workspace: ' . $e->getMessage()]);
        }
    }

    // --- Workspace shares (discussion #1854) -------------------------------
    //
    // The API side of workspaces.php > Share (actions share_workspace and
    // unshare_workspace): same storage (master.db workspace_shares), same
    // rules, same activity log entries. Only the owner of the account manages
    // its shares; a session confined to a shared workspace, or an account
    // opened through Note access, is refused even for reading, since the list
    // names who else the workspace is shared with.

    /**
     * The workspace a shares request is about, or null after answering 404.
     */
    private function sharedWorkspaceNameOr404($name): ?string {
        $name = trim(urldecode((string)$name));
        $stmt = $this->con->prepare('SELECT name FROM workspaces WHERE name = ? LIMIT 1');
        $stmt->execute([$name]);
        if ($name === '' || $stmt->fetchColumn() === false) {
            http_response_code(404);
            echo json_encode([
                'success' => false,
                'message' => function_exists('t') ? t('api.errors.workspace_not_found', [], 'Workspace not found') : 'Workspace not found'
            ]);
            return null;
        }
        return $name;
    }

    /**
     * The share state of one workspace of the active account, in the shape
     * every shares endpoint answers with.
     */
    private function workspaceSharePayload(string $name): array {
        require_once dirname(__DIR__, 3) . '/users/db_master.php';
        $ownerId = (int)(getCurrentUserId() ?? 0);
        $userIds = getWorkspaceShareGranteesByWorkspace($ownerId)[$name] ?? [];
        $readOnlyIds = array_values(array_intersect(
            $userIds,
            getWorkspaceShareReadOnlyGranteesByWorkspace($ownerId)[$name] ?? []
        ));
        sort($userIds);
        sort($readOnlyIds);

        $users = [];
        foreach ($userIds as $userId) {
            $profile = getUserProfileById((int)$userId);
            $users[] = [
                'id' => (int)$userId,
                'username' => (string)($profile['username'] ?? ''),
                'display_name' => (($profile['display_name'] ?? '') !== '') ? (string)$profile['display_name'] : null,
                'read_only' => in_array($userId, $readOnlyIds, true),
            ];
        }

        return [
            'success' => true,
            'workspace' => $name,
            'shared' => !empty($userIds),
            'allowed_users' => array_values($userIds),
            'read_only_users' => $readOnlyIds,
            'users' => $users,
        ];
    }

    /**
     * Ids from a JSON value: a list of numbers or numeric strings. Anything
     * else in the list makes the whole value invalid (null), so a typo is a
     * 400 instead of a share quietly missing someone.
     */
    private static function parseUserIdList($value): ?array {
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }
        $ids = [];
        foreach ($value as $item) {
            if (is_int($item) && $item > 0) {
                $ids[] = $item;
            } elseif (is_string($item) && ctype_digit($item) && (int)$item > 0) {
                $ids[] = (int)$item;
            } else {
                return null;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * GET /api/v1/workspaces/{name}/shares
     */
    public function shares($name) {
        if (!$this->requireActiveAccountOwner()) {
            return;
        }
        $name = $this->sharedWorkspaceNameOr404($name);
        if ($name === null) {
            return;
        }
        echo json_encode($this->workspaceSharePayload($name));
    }

    /**
     * PUT /api/v1/workspaces/{name}/shares
     * Body: { "allowed_users": [12, 15], "read_only_users": [15] }
     * Replaces the list. Those also in read_only_users can read the workspace
     * but not change it; without read_only_users, everyone already shared
     * with keeps their current permission (as workspaces.php does for a page
     * that does not post the list) and newcomers can edit. An empty
     * allowed_users stops sharing. Unknown or disabled accounts, and the
     * owner, are left out of what is recorded: the answer is the stored state.
     */
    public function setShares($name) {
        if (!$this->requireActiveAccountOwner()) {
            return;
        }
        $name = $this->sharedWorkspaceNameOr404($name);
        if ($name === null) {
            return;
        }

        $input = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($input) || !array_key_exists('allowed_users', $input)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Body must be JSON with an "allowed_users" list of user ids']);
            return;
        }
        $wantedIds = self::parseUserIdList($input['allowed_users']);
        $readOnlyIds = array_key_exists('read_only_users', $input) ? self::parseUserIdList($input['read_only_users']) : [];
        if ($wantedIds === null || $readOnlyIds === null) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => '"allowed_users" and "read_only_users" must be lists of user ids']);
            return;
        }

        // Under tenant isolation a non-admin must not name another account
        // (same rule as workspaces.php). Stopping a share names nobody.
        if (!empty($wantedIds) && function_exists('poznoteCanTargetOtherUsers') && !poznoteCanTargetOtherUsers()) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => function_exists('t') ? t('workspaces.share.errors.not_allowed', [], 'Sharing with other users is not available on this instance') : 'Sharing with other users is not available on this instance'
            ]);
            return;
        }

        require_once dirname(__DIR__, 3) . '/users/db_master.php';
        $ownerId = (int)(getCurrentUserId() ?? 0);
        $previousIds = getWorkspaceShareGranteesByWorkspace($ownerId)[$name] ?? [];
        if (!array_key_exists('read_only_users', $input)) {
            $readOnlyIds = getWorkspaceShareReadOnlyGranteesByWorkspace($ownerId)[$name] ?? [];
        }
        $sharedIds = setWorkspaceShareGrantees($ownerId, $name, $wantedIds, $readOnlyIds);

        require_once dirname(__DIR__, 3) . '/ActivityLog.php';
        if (!empty($sharedIds)) {
            $usernames = [];
            foreach ($sharedIds as $userId) {
                $profile = getUserProfileById((int)$userId);
                $usernames[] = (string)($profile['username'] ?? ('User #' . $userId));
            }
            logActivity(ACTIVITY_WORKSPACE_SHARED, [
                'workspace' => $name,
                'updated' => !empty($previousIds),
                'users' => $usernames,
            ], 'api');
        } elseif (!empty($previousIds)) {
            logActivity(ACTIVITY_WORKSPACE_UNSHARED, ['workspace' => $name], 'api');
        }

        echo json_encode($this->workspaceSharePayload($name));
    }

    /**
     * DELETE /api/v1/workspaces/{name}/shares
     */
    public function deleteShares($name) {
        if (!$this->requireActiveAccountOwner()) {
            return;
        }
        $name = $this->sharedWorkspaceNameOr404($name);
        if ($name === null) {
            return;
        }

        require_once dirname(__DIR__, 3) . '/users/db_master.php';
        $removed = deleteWorkspaceShares((int)(getCurrentUserId() ?? 0), $name);
        if ($removed > 0) {
            require_once dirname(__DIR__, 3) . '/ActivityLog.php';
            logActivity(ACTIVITY_WORKSPACE_UNSHARED, ['workspace' => $name], 'api');
        }

        echo json_encode($this->workspaceSharePayload($name));
    }
}
