<?php
/**
 * Public Note Display
 * Displays a shared note with optional password protection and theme support
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db_connect.php';
// db_connect.php opened the share owner's data from the link (this page starts
// the session only later, to check a password or a user restriction). Files
// must come from that same owner afterwards: without this, getDataPath()
// switched to the signed-in visitor's folder once the session was open, and a
// visitor with a note of the same id saw their own text under the shared title.
$forcePublicTokenRouting = true;
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../note_loader.php';
require_once __DIR__ . '/../markdown_parser.php';
require_once __DIR__ . '/../public_helpers.php';
require_once __DIR__ . '/../lib/audio-player.php';
require_once __DIR__ . '/../lib/note-embed.php';
require_once __DIR__ . '/../share_passwords.php';
require_once __DIR__ . '/../lib/login-throttle.php';
require_once __DIR__ . '/../version_helper.php';

$currentLang = getUserLanguage();

// Build CSP frame-src directive from the embed providers enabled on this
// instance (lib/embed-providers.php)
$frameSrcDomains = "'self'";
foreach (poznoteAllowedIframeDomains() as $domain) {
    $frameSrcDomains .= " https://{$domain}";
}

// Per-request nonce so the page's own inline <script> blocks can run while
// 'unsafe-inline' stays out of script-src (prevents injected inline scripts).
// Issued through config.php so the snippets the output handler writes into the
// head (theme list, custom fonts, extra stylesheet) carry the same nonce.
$cspNonce = poznoteCspScriptNonce(true);

// Set security headers for public notes
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-{$cspNonce}' 'unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; font-src 'self' data:; connect-src 'self'; frame-src {$frameSrcDomains}; frame-ancestors 'self'; form-action 'self';");
header("X-Content-Type-Options: nosniff");
header("X-Frame-Options: SAMEORIGIN");

// ============================================================================
// TOKEN EXTRACTION
// ============================================================================
// Support token via query param (?token=xxx) or pretty URL (/token or /workspace/token)

function extractTokenFromPath($path) {
    if (empty($path)) {
        return '';
    }
    
    $path = trim($path, '/');
    if ($path === '' || $path === 'index.php') {
        return '';
    }
    
    // Check for workspace/token pattern
    if (preg_match('#^workspace/([^/]+)$#', $path, $matches)) {
        return $matches[1];
    }
    
    // Get last segment if it's not a file (no dot)
    $parts = explode('/', $path);
    $last = end($parts);
    if ($last && strpos($last, '.') === false) {
        return $last;
    }
    
    return '';
}

function publicNoteAttachmentIsImage(array $attachment) {
    $mimeType = $attachment['file_type'] ?? $attachment['mime_type'] ?? '';
    if (is_string($mimeType) && strpos($mimeType, 'image/') === 0) {
        return true;
    }

    $filename = $attachment['original_filename'] ?? $attachment['filename'] ?? '';
    $extension = strtolower(pathinfo((string)$filename, PATHINFO_EXTENSION));
    return in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'svg', 'webp'], true);
}

function publicNoteAttachmentIsInline(array $attachment, string $content) {
    if (empty($attachment['id']) || !publicNoteAttachmentIsImage($attachment)) {
        return false;
    }

    $pattern = 'attachments/' . (string)$attachment['id'];
    return strpos($content, $pattern) !== false
        || strpos($content, rawurlencode($pattern)) !== false
        || strpos($content, urlencode($pattern)) !== false;
}

function publicNoteBuildAttachmentUrl($noteId, $attachmentId, $scriptDir, $token, $folderToken, $isFolderShared) {
    $pathPrefix = ($scriptDir && $scriptDir !== '/') ? $scriptDir : '';
    $url = $pathPrefix . '/api/v1/notes/' . rawurlencode((string)$noteId) . '/attachments/' . rawurlencode((string)$attachmentId);
    $query = [];

    if (!$isFolderShared && !empty($token)) {
        $query['token'] = $token;
    }
    if (!empty($folderToken)) {
        $query['folder_token'] = $folderToken;
    }

    if (!empty($query)) {
        $url .= '?' . http_build_query($query);
    }

    return $url;
}

$token = $_GET['token'] ?? '';
$folderToken = $_GET['folder_token'] ?? '';
$noteIdParam = $_GET['id'] ?? '';

if (empty($token) && (empty($folderToken) || empty($noteIdParam))) {
    // Try PATH_INFO first
    if (!empty($_SERVER['PATH_INFO'])) {
        $token = extractTokenFromPath($_SERVER['PATH_INFO']);
    }
    
    // Fallback to REQUEST_URI
    if (empty($token) && !empty($_SERVER['REQUEST_URI'])) {
        $uri = preg_replace('/\?.*$/', '', $_SERVER['REQUEST_URI']);
        $scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
        
        if ($scriptDir && strpos($uri, $scriptDir) === 0) {
            $uri = substr($uri, strlen($scriptDir));
        }
        
        $token = extractTokenFromPath($uri);
    }
    
    if (empty($token) && (empty($folderToken) || empty($noteIdParam))) {
        renderPublicStatusPage($currentLang, [
            'status' => 400,
            'icon' => '⚠️',
            'badge' => '400',
            'title' => t_h('public.errors.token_or_folder_auth_missing', [], 'Token or folder authorization missing', $currentLang),
            'message' => t_h('public.errors.link_incomplete_message', [], 'This link is incomplete, so the shared content cannot be identified. Check the link you received, or ask the person who shared it for a new one.', $currentLang),
            'hint' => t_h('public.token_help', [], 'The token is the unique part you choose in the public link. For example, using project-2026 gives https://your-domain.example/project-2026 for a note, or https://your-domain.example/folder/project-2026 for a folder.', $currentLang),
            'actions' => [
                [
                    'href' => '/index.php',
                    'label' => t_h('public.back_to_notes', [], 'Back to notes', $currentLang),
                ],
            ],
        ]);
    }
}

// ============================================================================
// DATABASE: FETCH SHARED NOTE DATA
// ============================================================================

try {
    $sharedNote = null;
    $isFolderShared = false;

    if (!empty($token)) {
        $stmt = $con->prepare('SELECT note_id, created, theme, indexable, password, access_mode, allowed_users, COALESCE(disabled, 0) AS disabled FROM shared_notes WHERE token = ? AND access_mode IS NOT NULL');
        $stmt->execute([$token]);
        $sharedNote = $stmt->fetch(PDO::FETCH_ASSOC);

        // A share the owner made inaccessible gets its own page instead of
        // the generic "not found" one.
        if ($sharedNote && !empty($sharedNote['disabled'])) {
            renderPublicShareDisabledPage($currentLang);
        }
    }

    // Fallback: Check if authorized via shared folder
    if (!$sharedNote && !empty($folderToken) && !empty($noteIdParam)) {
        $stmt = $con->prepare('SELECT folder_id, theme, indexable, password, allowed_users, access_mode, COALESCE(disabled, 0) AS disabled FROM shared_folders WHERE token = ?');
        $stmt->execute([$folderToken]);
        $sharedFolder = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($sharedFolder && !empty($sharedFolder['disabled'])) {
            renderPublicShareDisabledPage($currentLang);
        }

        if ($sharedFolder) {
            $rootFolderId = $sharedFolder['folder_id'];
            
            // Verify note exists and belongs to this folder or its descendants
            // We need to fetch the workspace to be safe or just trust the folder tree
            $noteEntryWhereClause = 'id = ? AND trash = 0';
            $noteEntryParams = [$noteIdParam];
            $noteAgeCutoff = getNoteAgeFilterCutoff(getNoteAgeFilterDays($con));
            if ($noteAgeCutoff !== null) {
                $noteEntryWhereClause .= ' AND updated >= ?';
                $noteEntryParams[] = $noteAgeCutoff;
            }

            $stmt = $con->prepare("SELECT id, folder_id, type, linked_note_id FROM entries WHERE $noteEntryWhereClause");
            $stmt->execute($noteEntryParams);
            $noteEntry = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($noteEntry) {
                // A per-note block (revoked from the shares page) makes just
                // this note inaccessible through the folder share.
                $stmtBlock = $con->prepare('SELECT 1 FROM shared_notes WHERE note_id = ? AND access_mode IS NULL AND COALESCE(disabled, 0) = 1');
                $stmtBlock->execute([$noteEntry['id']]);
                if ($stmtBlock->fetchColumn()) {
                    renderPublicShareDisabledPage($currentLang);
                }

                $noteFolderId = (int)$noteEntry['folder_id'];
                
                // Check if it's the root or a descendant
                if ($noteFolderId === (int)$rootFolderId) {
                    $isFolderShared = true;
                } else {
                    // Fetch all folders in the workspace of the root folder
                    $stmt = $con->prepare('SELECT workspace FROM folders WHERE id = ?');
                    $stmt->execute([$rootFolderId]);
                    $workspaceResult = $stmt->fetch(PDO::FETCH_ASSOC);
                    
                    if ($workspaceResult) {
                        $ws = $workspaceResult['workspace'];
                        $stmt = $con->prepare('SELECT id, parent_id FROM folders WHERE workspace = ?');
                        $stmt->execute([$ws]);
                        $allFoldersPool = [];
                        while ($f = $stmt->fetch(PDO::FETCH_ASSOC)) {
                            $allFoldersPool[$f['id']] = $f;
                        }
                        
                        // Recursive check
                        function isDescendantOf($targetId, $folderToSearch, $pool) {
                            $current = $pool[$folderToSearch] ?? null;
                            while ($current && $current['parent_id'] !== null) {
                                if ((int)$current['parent_id'] === (int)$targetId) return true;
                                $current = $pool[$current['parent_id']] ?? null;
                            }
                            return false;
                        }
                        
                        if (isDescendantOf($rootFolderId, $noteFolderId, $allFoldersPool)) {
                            $isFolderShared = true;
                        }
                    }
                }

                if ($isFolderShared) {
                    // An 'edit' folder share grants the per-type editable mode
                    // to every note it contains (same modes a single-note edit
                    // share would use); any other folder mode stays read-only.
                    $folderAccessMode = ($sharedFolder['access_mode'] ?? 'read_only') === 'edit' ? 'edit' : 'read_only';
                    $folderNoteType = $noteEntry['type'] ?? 'markdown';
                    // A shortcut renders (and the public API edits) the
                    // original note's content, so the access mode must be
                    // derived from the original note's type.
                    if ($folderNoteType === 'linked' && !empty($noteEntry['linked_note_id'])) {
                        $stmtLinkedType = $con->prepare('SELECT type FROM entries WHERE id = ? AND trash = 0');
                        $stmtLinkedType->execute([(int)$noteEntry['linked_note_id']]);
                        $linkedType = $stmtLinkedType->fetchColumn();
                        if ($linkedType !== false) {
                            $folderNoteType = $linkedType ?: 'markdown';
                        }
                    }
                    if ($folderAccessMode === 'edit') {
                        if ($folderNoteType === 'tasklist') {
                            $inheritedAccessMode = 'full';
                        } elseif ($folderNoteType === 'markdown') {
                            $inheritedAccessMode = 'edit';
                        } else {
                            $inheritedAccessMode = 'read_only';
                        }
                    } else {
                        $inheritedAccessMode = 'read_only';
                    }

                    $sharedNote = [
                        'note_id' => $noteEntry['id'],
                        'created' => date('Y-m-d H:i:s'), // Mock
                        'theme' => $sharedFolder['theme'], // Inherit folder theme
                        'indexable' => $sharedFolder['indexable'],
                        'password' => null, // Folder password is enforced via $protectedFolderContext, not as a note-level password
                        'access_mode' => $inheritedAccessMode,
                        'allowed_users' => $sharedFolder['allowed_users'] ?? null
                    ];
                    // Override token for session consistency if needed
                    $token = $folderToken . '_note_' . $noteIdParam;
                }
            }
        }
    }


    if (!$sharedNote) {
        // No share carries this token: the owner removed it, the link is
        // wrong, or (user folders copied by hand) the registry never heard of
        // it. The visitor cannot tell these apart, so the message names the
        // people who can; a signed-in administrator also gets the Rebuild hint.
        renderPublicStatusPage($currentLang, [
            'status' => 404,
            'icon' => '🧭',
            'badge' => '404',
            'title' => t_h('public.errors.shared_note_not_found', [], 'Shared note not found', $currentLang),
            'message' => t_h('public.errors.shared_note_not_found_message', [], 'No shared note matches this link. The share may have been removed by its owner, or the link may be wrong. If you think you should have access, contact the owner or the administrator.', $currentLang),
            'hint' => getPublicShareNotFoundAdminHint($currentLang),
            'actions' => [
                [
                    'href' => '/index.php',
                    'label' => t_h('public.back_to_notes', [], 'Back to notes', $currentLang),
                ],
            ],
        ]);
    }

    $note_id = $sharedNote['note_id'];
    $indexable = isset($sharedNote['indexable']) ? (int)$sharedNote['indexable'] : 0;
    $storedPassword = $sharedNote['password'];
    $sharedTheme = $sharedNote['theme'] ?? '';
    $taskAccessMode = $sharedNote['access_mode'] ?? 'full';
    if (!in_array($taskAccessMode, ['read_only', 'check_only', 'full', 'edit'], true)) {
        $taskAccessMode = 'full';
    }

    // ============================================================================
    // USER RESTRICTION CHECK
    // ============================================================================
    $passedUserRestriction = false; // True when user authenticated via allowed_users
    $allowedUsersRaw = $sharedNote['allowed_users'] ?? null;
    if (!empty($allowedUsersRaw)) {
        $allowedUserIds = is_array($allowedUsersRaw) ? $allowedUsersRaw : json_decode($allowedUsersRaw, true);
        if (is_array($allowedUserIds) && !empty($allowedUserIds)) {
            poznoteStartSession();
            $currentUserId = poznoteShareViewerUserId();
            // The share owner always has access
            $isOwner = $currentUserId !== null && (int)$currentUserId === (int)$activeUserId;
            if (!$isOwner) {
                if ($currentUserId === null) {
                    renderLoginRequiredPage($currentLang);
                }
                if (!in_array((int)$currentUserId, array_map('intval', $allowedUserIds), true)) {
                    renderAccessDeniedPage($currentLang);
                }
            }
            // User is authorized (owner or in allowed_users list) — remember this
            $passedUserRestriction = true;
        }
    }

    $stmt = $con->prepare('SELECT folder_id FROM entries WHERE id = ? AND trash = 0');
    $stmt->execute([$note_id]);
    $noteFolderData = $stmt->fetch(PDO::FETCH_ASSOC);
    $noteFolderId = $noteFolderData ? (int)$noteFolderData['folder_id'] : null;

    $protectedFolderContext = null;
    if ($noteFolderId !== null) {
        $stmt = $con->prepare(
            'WITH RECURSIVE folder_path(id, parent_id, depth) AS (
                SELECT f.id, f.parent_id, 0
                FROM folders f
                WHERE f.id = ?
                UNION ALL
                SELECT parent.id, parent.parent_id, folder_path.depth + 1
                FROM folders parent
                INNER JOIN folder_path ON folder_path.parent_id = parent.id
            )
            SELECT sf.token, sf.password, sf.allowed_users, folder_path.depth
            FROM folder_path
            INNER JOIN shared_folders sf ON sf.folder_id = folder_path.id
            WHERE (sf.password IS NOT NULL AND sf.password != "")
               OR (sf.allowed_users IS NOT NULL AND sf.allowed_users != "")
            ORDER BY folder_path.depth ASC
            LIMIT 1'
        );
        $stmt->execute([$noteFolderId]);
        $protectedFolderContext = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    $folderAllowedUsersRaw = $protectedFolderContext['allowed_users'] ?? null;
    if (!$passedUserRestriction && !empty($folderAllowedUsersRaw)) {
        $folderAllowedUserIds = is_array($folderAllowedUsersRaw) ? $folderAllowedUsersRaw : json_decode($folderAllowedUsersRaw, true);
        if (is_array($folderAllowedUserIds) && !empty($folderAllowedUserIds)) {
            poznoteStartSession();
            $currentUserId = poznoteShareViewerUserId();
            $isOwner = $currentUserId !== null && (int)$currentUserId === (int)$activeUserId;
            if (!$isOwner) {
                if ($currentUserId === null) {
                    renderLoginRequiredPage($currentLang);
                }
                if (!in_array((int)$currentUserId, array_map('intval', $folderAllowedUserIds), true)) {
                    renderAccessDeniedPage($currentLang);
                }
            }
            $passedUserRestriction = true;
        }
    }

    // ============================================================================
    // PASSWORD PROTECTION
    // ============================================================================
    
    $requiredAuths = [];

    if (!empty($storedPassword)) {
        $requiredAuths[] = [
            'hash' => $storedPassword,
            'sessionKey' => 'public_note_auth_' . $token
        ];
    }

    // The owner can waive the inherited folder password for this one note
    // (the padlock on the Shares page). Only the password is waived: a folder
    // share restricted to specific users still asks the visitor to log in.
    $folderPasswordExempt = poznoteNoteIsFolderPasswordExempt($con, (int)$note_id);

    // Only enforce folder password when user has NOT been authenticated via allowed_users.
    // When allowed_users passes (user is owner or explicitly authorized), the folder's
    // password should not create an additional barrier on a directly-shared note.
    if (!$passedUserRestriction && !$folderPasswordExempt && !empty($protectedFolderContext['password']) && !empty($protectedFolderContext['token'])) {
        $folderAuth = [
            'hash' => $protectedFolderContext['password'],
            'sessionKey' => 'public_folder_auth_' . $protectedFolderContext['token']
        ];
        // Reached through a folder share that contains the note: unlocking
        // that folder's page also unlocks the note. This only widens the keys
        // that satisfy the requirement; the password typed here is still
        // checked against the protected folder's hash.
        if ($isFolderShared && !empty($folderToken)) {
            $folderAuth['acceptedKeys'] = ['public_folder_auth_' . $folderToken];
        }
        $requiredAuths[] = $folderAuth;
    }

    if (!empty($requiredAuths)) {
        poznoteStartSession();

        $isAuthSatisfied = function (array $authDef): bool {
            $keys = array_merge([$authDef['sessionKey']], $authDef['acceptedKeys'] ?? []);
            foreach ($keys as $key) {
                if (!empty($_SESSION[$key])) {
                    return true;
                }
            }
            return false;
        };

        $passwordError = false;
        
        // Handle password submission
        if (isset($_POST['note_password'])) {
            $submittedPassword = (string)$_POST['note_password'];
            $matchedAny = false;

            // Only the passwords still missing are guessed against: an
            // unlocked one is not checked again, so it is not counted either.
            $pendingHashes = [];
            foreach ($requiredAuths as $authDef) {
                if (!empty($authDef['hash']) && !$isAuthSatisfied($authDef)) {
                    $pendingHashes[] = $authDef['hash'];
                }
            }
            $unlockKeys = poznoteShareUnlockRateLimitKeys($pendingHashes);
            if (poznoteThrottleAttempt($unlockKeys, 'Share unlock')) {
                renderPublicShareUnlockBlockedPage($currentLang);
            }

            foreach ($requiredAuths as $authDef) {
                if (empty($authDef['hash'])) {
                    continue;
                }
                if (password_verify($submittedPassword, $authDef['hash'])) {
                    $_SESSION[$authDef['sessionKey']] = true;
                    $matchedAny = true;
                    poznoteClearAttempts(poznoteShareUnlockRateLimitKeys([$authDef['hash']]));
                }
            }

            if (!$matchedAny) {
                poznoteRecordFailedAttempt($unlockKeys);
                $passwordError = true;
            } else {
                redirectPublicPostToGet('public_note.php?token=' . rawurlencode($token));
            }
        }
        
        // Display password form if at least one required auth is missing.
        $allAuthenticated = true;
        $hasAnyAuthenticated = false;
        foreach ($requiredAuths as $authDef) {
            if ($isAuthSatisfied($authDef)) {
                $hasAnyAuthenticated = true;
            } else {
                $allAuthenticated = false;
            }
        }

        $additionalPasswordRequired = false;
        if (!$allAuthenticated && $hasAnyAuthenticated) {
            $additionalPasswordRequired = true;
        }

        if (!$allAuthenticated) {
            $passwordStylesheetHref = getVersionedPublicAppAssetHref('css/public_folder.css');
            $passwordVariablesStylesheetHref = getVersionedPublicAppAssetHref('css/tokens.css');
            $passwordThemeInitHref = getVersionedPublicAppAssetHref('js/theme-init.js');
            ?>
            <!doctype html>
            <html lang="<?php echo htmlspecialchars($currentLang, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
            <head>
                <meta charset="utf-8">
                <meta name="viewport" content="width=device-width, initial-scale=1">
                <meta name="robots" content="noindex, nofollow">
                <title><?php echo t_h('public.protection.title', [], 'Password Protected', $currentLang); ?></title>
                <script nonce="<?php echo htmlspecialchars($cspNonce, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" src="<?php echo htmlspecialchars($passwordThemeInitHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"></script>
                <link rel="stylesheet" href="<?php echo htmlspecialchars($passwordVariablesStylesheetHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
                <link rel="stylesheet" href="<?php echo htmlspecialchars($passwordStylesheetHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
            </head>
            <body class="password-page-body">
                <div class="password-container">
                    <h2><?php echo t_h('public.protection.note_heading', [], 'Password Protected', $currentLang); ?></h2>
                    <?php if ($passwordError): ?>
                        <div class="error"><?php echo t_h('public.protection.error_incorrect', [], 'Incorrect password. Please try again.', $currentLang); ?></div>
                    <?php endif; ?>
                    <?php if ($additionalPasswordRequired): ?>
                        <div class="info"><?php echo t_h('public.protection.additional_password_required', [], 'This note requires an additional password. Please enter the next password to continue.', $currentLang); ?></div>
                    <?php endif; ?>
                    <form method="POST" class="password-form">
                        <input type="password" name="note_password" placeholder="<?php echo t_h('public.protection.placeholder', [], 'Enter password', $currentLang); ?>" required autofocus autocomplete="current-password">
                        <button type="submit"><?php echo t_h('public.protection.unlock', [], 'Unlock', $currentLang); ?></button>
                    </form>
                </div>
            </body>
            </html>
            <?php
            exit;
        }
    }

    // ============================================================================
    // DATABASE: FETCH NOTE CONTENT
    // ============================================================================
    
    // A trashed note must not be served publicly: the share goes dormant and
    // comes back if the note is restored from the trash.
    $stmt = $con->prepare('SELECT heading, entry, created, updated, type, attachments, icon, icon_color, title_color, title_size, linked_note_id FROM entries WHERE id = ? AND trash = 0');
    $stmt->execute([$note_id]);
    $note = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$note) {
        // The share exists but its note is gone (deleted, or in the trash)
        renderPublicStatusPage($currentLang, [
            'status' => 404,
            'icon' => '🗒️',
            'badge' => '404',
            'title' => t_h('public.errors.note_not_found', [], 'Note not found', $currentLang),
            'message' => t_h('public.errors.note_unavailable_message', [], 'This note is no longer available. Its owner may have deleted it. Contact the owner or the administrator if you think this is a mistake.', $currentLang),
            'actions' => [
                [
                    'href' => '/index.php',
                    'label' => t_h('public.back_to_notes', [], 'Back to notes', $currentLang),
                ],
            ],
        ]);
    }
} catch (Exception $e) {
    renderPublicStatusPage($currentLang, [
        'status' => 500,
        'icon' => '🛠️',
        'badge' => '500',
        'title' => t_h('public.errors.server_error', [], 'Server error', $currentLang),
        'message' => t_h('common.please_wait', [], 'Please wait...', $currentLang),
        'hint' => t_h('restore_import.errors.internal_server_error', [], 'Internal server error', $currentLang),
        'actions' => [
            [
                'href' => '/index.php',
                'label' => t_h('public.back_to_notes', [], 'Back to notes', $currentLang),
            ],
        ],
    ]);
}

// ============================================================================
// CONTENT LOADING
// ============================================================================
// Load content from file if available, otherwise from database
// For shortcuts (linked_note_id set), load content from the original note.

$contentSourceId = $note_id;
if (!empty($note['linked_note_id'])) {
    $stmtOrig = $con->prepare('SELECT entry, type, attachments, icon, icon_color FROM entries WHERE id = ? AND trash = 0');
    $stmtOrig->execute([$note['linked_note_id']]);
    $originalNote = $stmtOrig->fetch(PDO::FETCH_ASSOC);
    if ($originalNote) {
        $contentSourceId = (int)$note['linked_note_id'];
        $note['entry'] = $originalNote['entry'];
        $note['attachments'] = $originalNote['attachments'];
        // type must match original so rendering logic is consistent
        $note['type'] = $originalNote['type'];
        // A shortcut without its own icon inherits the original note's icon
        if (empty($note['icon'])) {
            $note['icon'] = $originalNote['icon'];
            $note['icon_color'] = $originalNote['icon_color'];
        }
    }
}

$htmlFile = getEntryFilename($contentSourceId, $note['type'] ?? 'markdown');
$content = '';

if (is_readable($htmlFile)) {
    $content = file_get_contents($htmlFile);
} else {
    $content = $note['entry'] ?? '';
}

if (($note['type'] ?? 'markdown') === 'tasklist') {
    $content = resolveTasklistStoredContent($content, $note['entry'] ?? '');
}

// Raw stored content, captured before any display transformation. Used as the
// editable source when the share allows public editing of markdown notes.
$rawStoredContent = $content;

// Public pages do not need the editor-only iframe workaround for audio embeds:
// the frame becomes the player itself (lib/audio-player.php), carrying what
// the file's tags say about it. Those are looked up in this note's own
// attachment records and nowhere else, so a frame left behind by a move, or
// the original note of a shortcut, finds nothing rather than reading a file
// the share does not expose.
$publicAudioAttachments = isset($note) && is_array($note) ? poznoteDecodeAttachments($note['attachments'] ?? '') : [];
$publicAudioTagsResolver = function (int $audioNoteId, string $audioAttachmentId) use ($publicAudioAttachments): array {
    foreach ($publicAudioAttachments as $attachment) {
        if (!is_array($attachment) || (string)($attachment['id'] ?? '') !== $audioAttachmentId) {
            continue;
        }
        return array_merge(poznoteAudioAttachmentTags($attachment), ['size' => (int)($attachment['file_size'] ?? 0)]);
    }
    return ['title' => '', 'artist' => '', 'has_cover' => false, 'size' => 0];
};
$content = replacePublicAudioEmbedIframes($content, $publicAudioTagsResolver);

$contentForAttachmentDetection = $content;

// ============================================================================
// CONTENT RENDERING BY TYPE
// ============================================================================

$noteType = $note['type'] ?? 'markdown';

// Public text editing is only offered on Markdown notes whose share
// allows it: either a direct share with access_mode 'edit', or a note reached
// through a shared folder whose own access_mode is 'edit' (the folder mode is
// mapped to the per-note synthesized access_mode above).
$noteBodyEditable = $taskAccessMode === 'edit' && $noteType === 'markdown';

// Tasklist: parse JSON and render tasks
if ($noteType === 'tasklist') {
    $decoded = json_decode($content, true);
    if (is_array($decoded)) {
        // Sort tasks: uncompleted first, then completed
        usort($decoded, function($a, $b) {
            $aComp = !empty($a['completed']) ? 1 : 0;
            $bComp = !empty($b['completed']) ? 1 : 0;
            return $aComp <=> $bComp;
        });

        $tasksHtml = '<div class="task-list-container">';
        if ($taskAccessMode === 'full') {
            // Anchor only: the add-task form itself is injected after
            // sanitization below (sanitizePublicNoteHtml drops <form> tags).
            $tasksHtml .= '<div class="task-input-container"></div>';
        }

        $tasksHtml .= '<div class="tasks-list">';
        foreach ($decoded as $i => $task) {
            $text = isset($task['text']) ? htmlspecialchars($task['text'], ENT_QUOTES) : '';
            $completed = !empty($task['completed']) ? ' completed' : '';
            $checked = !empty($task['completed']) ? ' checked' : '';
            $disabled = $taskAccessMode === 'read_only' ? ' disabled' : '';
            $important = tasklistPriorityClasses($task);
            // Subtasks can be ticked wherever tasks can (js/public-note.js)
            $subtasksHtml = renderTasklistSubtasksHtml($task, null, static function ($subtaskIndex) use ($disabled) {
                return ' data-subtask-index="' . (int) $subtaskIndex . '"' . $disabled;
            });
            $hasSubtasks = $subtasksHtml !== '' ? ' has-subtasks' : '';
            $tasksHtml .= '<div class="task-item'.$completed.$important.$hasSubtasks.'" data-index="'.$i.'">';
            $tasksHtml .= '<input type="checkbox" class="task-checkbox" data-index="'.$i.'"'.$checked.$disabled.' /> ';
            $tasksHtml .= '<span class="task-text" data-text="'.$text.'">'.$text.'</span>';
            if ($taskAccessMode === 'full') {
                $tasksHtml .= '<div class="task-actions">';
                $tasksHtml .= '<button class="task-action-btn public-task-delete-btn" title="Delete"><i class="lucide lucide-trash-2"></i></button>';
                $tasksHtml .= '</div>';
            }
            $tasksHtml .= $subtasksHtml;
            $tasksHtml .= '</div>';
        }
        $tasksHtml .= '</div></div>';
        $content = $tasksHtml;
    } else {
        $content = '<pre>' . htmlspecialchars($content, ENT_QUOTES) . '</pre>';
    }
}

// The owner's "Attachment links as cards" setting, so that the share shows
// links and cards as the app does (index.php, js/attachments.js)
$publicAttachmentCards = in_array((string)getSetting('attachment_links_as_cards', '0'), ['1', 'true'], true);

// Markdown: convert to HTML
if ($noteType === 'markdown') {
    $content = parseMarkdown($content, ['attachment_cards' => $publicAttachmentCards]);
}

// ============================================================================
// URL REWRITING FOR ATTACHMENTS
// ============================================================================

// Root-relative: the browser keeps the visitor's host and port, which HTTP_HOST
// loses behind a proxy that strips the port from the Host header (#1628).
$baseUrl = '';
$scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');

if ($scriptDir && $scriptDir !== '/') {
    $baseUrl .= $scriptDir;
}

// Convert relative attachment paths to absolute URLs
// Handles: data/attachments/ and data/users/ID/attachments/
$content = preg_replace_callback('#(src|href)=(["\']?)(/?data/(?:users/\d+/)?attachments/)([^"\'\s>]+)(["\']?)#i', function($m) use ($baseUrl) {
    $attr = $m[1];
    $quote = $m[2] ?: '';
    $relPath = $m[3];
    $fileName = $m[4];
    
    // Ensure no duplicate slashes
    $url = rtrim($baseUrl, '/') . '/' . ltrim($relPath, '/');
    $url = rtrim($url, '/') . '/' . ltrim($fileName, '/');
    return $attr . '=' . $quote . $url . $quote;
}, $content);

// Convert API attachment URLs to absolute URLs
$content = preg_replace_callback('#(src|href)=(["\']?)(/?api/v1/notes/\d+/attachments/[^"\'\s>]+)(["\']?)#i', function($m) use ($baseUrl, $isFolderShared, $folderToken, $token, $note_id, $contentSourceId) {
    $attr = $m[1];
    $quote = $m[2] ?: '';
    $apiPath = $m[3];

    // For a shortcut, the content comes from the original note and its inline
    // attachment URLs carry the original note's id, which the share token does
    // not authorize. Readdress them through the shared (shortcut) note id; the
    // API resolves the shortcut back to the original's attachments.
    if ((int)$contentSourceId !== (int)$note_id) {
        $apiPath = str_replace('/notes/' . (int)$contentSourceId . '/attachments/', '/notes/' . (int)$note_id . '/attachments/', $apiPath);
    }

    // Ensure no duplicate slashes
    $url = rtrim($baseUrl, '/') . '/' . ltrim($apiPath, '/');
    
    $query = [];
    if (!$isFolderShared && !empty($token)) {
        $query['token'] = $token;
    }
    if (!empty($folderToken)) {
        $query['folder_token'] = $folderToken;
    }
    if (!empty($query)) {
        $separator = (strpos($url, '?') !== false) ? '&' : '?';
        $url .= $separator . http_build_query($query);
    }
    
    return $attr . '=' . $quote . $url . $quote;
}, $content);

// Embedded notes (discussion 1853, lib/note-embed.php): filled with the
// note only when the visitor could open it through a share anyway, after the
// note's own addresses are rewritten (an embedded note's files are addressed
// through the share that lets the visitor read it)
if ($noteType === 'markdown' && strpos($content, 'note-embed') !== false) {
    $embedWorkspaceStmt = $con->prepare('SELECT workspace FROM entries WHERE id = ?');
    $embedWorkspaceStmt->execute([$note_id]);
    $content = poznotePublicRenderNoteEmbeds($con, $content, [
        'lang' => $currentLang,
        'host_note_id' => (int)$note_id,
        'workspace' => (string)($embedWorkspaceStmt->fetchColumn() ?: ''),
        'folder_token' => $isFolderShared ? (string)$folderToken : '',
        'root_folder_id' => $isFolderShared && isset($rootFolderId) ? (int)$rootFolderId : 0,
        'age_cutoff' => getNoteAgeFilterCutoff(getNoteAgeFilterDays($con)),
        'base_url' => $baseUrl,
        'attachment_cards' => $publicAttachmentCards,
    ]);
}

$publicAttachments = [];
$attachmentsData = !empty($note['attachments']) ? json_decode($note['attachments'], true) : [];

if (is_array($attachmentsData)) {
    foreach ($attachmentsData as $attachment) {
        if (!is_array($attachment) || empty($attachment['id']) || poznoteAttachmentIsSnapshotOnly($attachment)) {
            continue;
        }
        if (publicNoteAttachmentIsInline($attachment, $contentForAttachmentDetection)) {
            continue;
        }

        $filename = $attachment['original_filename'] ?? $attachment['filename'] ?? '';
        if ($filename === '') {
            continue;
        }

        $publicAttachments[] = [
            'id' => (string)$attachment['id'],
            'filename' => (string)$filename,
            'url' => publicNoteBuildAttachmentUrl($note_id, $attachment['id'], $scriptDir, $token, $folderToken, $isFolderShared),
        ];
    }
}

// ============================================================================
// XSS SANITIZATION
// ============================================================================
// Defense-in-depth: strip scripts/handlers, drop untrusted iframes (and any
// srcdoc), and clean media tags before the content is echoed. Centralized in
// public_helpers.php so it can be unit tested.

$content = sanitizePublicNoteHtml($content, $currentLang);

// The sanitizer drops <form>/<input> together with their content, so the
// public add-task UI cannot be part of the note body it processes. Inject it
// here instead: this markup is fully static, built by this page and never
// derived from user content.
$publicTaskAddFormHtml = '<form class="task-input-form" action="javascript:void(0);">'
    . '<input type="text" class="task-input %INPUT_CLASS%" placeholder="' . t_h('tasklist.input_placeholder', [], 'Add a task...') . '" autocomplete="off" enterkeyhint="go" />'
    . '</form>';

if ($noteType === 'tasklist' && $taskAccessMode === 'full') {
    $content = str_replace(
        '<div class="task-input-container"></div>',
        '<div class="task-input-container">' . str_replace('%INPUT_CLASS%', 'public-task-add-input', $publicTaskAddFormHtml) . '</div>',
        $content
    );
}

// Markdown with tasklist: add-task input, on shares that let visitors manage
// tasks only. An edit share has no use for it: the whole note is editable.
if ($noteType === 'markdown' && $taskAccessMode === 'full' && strpos($content, 'class="task-list"') !== false) {
    $content .= '<div class="public-markdown-task-add-container" style="margin-top: 20px; padding: 10px; border-top: 1px solid #eee;">'
        . str_replace('%INPUT_CLASS%', 'public-markdown-task-add-input', $publicTaskAddFormHtml)
        . '</div>';
}

// Editable source handed to the public editor (edit shares only).
// - markdown: the raw stored source (edited as plain text in a textarea).
// - note (HTML): the sanitized display HTML; it is re-sanitized server-side on
//   save, and the API strips the share-token query params the URL rewriting
//   above added to attachment URLs.
$publicEditableContent = null;
if ($noteBodyEditable) {
    $publicEditableContent = $noteType === 'markdown' ? $rawStoredContent : $content;
}

// ============================================================================
// THEME DETERMINATION
// ============================================================================
// Priority: 1) Stored theme 2) URL parameter 3) Default (light)

$theme = 'light';
$allowedPublicThemes = ['dark', 'light', 'black'];

if (!empty($sharedTheme) && in_array($sharedTheme, $allowedPublicThemes, true)) {
    $theme = $sharedTheme;
} elseif (isset($_GET['theme']) && in_array($_GET['theme'], $allowedPublicThemes, true)) {
    $theme = $_GET['theme'];
}
$effectiveTheme = $theme === 'black' ? 'dark' : $theme;
$themeClass = $theme === 'black' ? ' class="theme-black"' : '';

// The owner's display settings for markdown, as in the app (index.php): the
// colours of the "Colored markdown" setting come from lib/markdown-colored.php.
$publicBodyClasses = 'public-note-page';
if (in_array(getSetting('markdown_heading_underline', '1'), ['0', 'false'], true)) {
    $publicBodyClasses .= ' markdown-no-heading-underline';
}
// Line numbers and word wrap of the code blocks: the owner's global settings
// (code_block_line_numbers, code_block_word_wrap) are the default, and the
// visitor can switch them with the buttons of a block, a choice kept in the
// visitor's browser like the theme (js/copy-code-on-focus.js, applied before
// the first paint by the script right after <body>).
if (in_array((string)getSetting('code_block_line_numbers', '0'), ['1', 'true'], true)) {
    $publicBodyClasses .= ' code-block-line-numbers';
}
if (in_array((string)getSetting('code_block_word_wrap', '1'), ['0', 'false'], true)) {
    $publicBodyClasses .= ' code-block-no-wrap';
}
$publicBodyStyle = '';
$markdownColoredTheme = getSetting('markdown_colored', '0');
if (poznoteMarkdownColoredEnabled($markdownColoredTheme)) {
    $publicBodyClasses .= ' markdown-colored';
    $publicBodyStyle = poznoteMarkdownColoredStyle($markdownColoredTheme, getSetting('markdown_colored_custom', ''));
}

// ============================================================================
// HTML OUTPUT
// ============================================================================
?>
<!doctype html>
<html data-theme="<?php echo htmlspecialchars($effectiveTheme); ?>"<?php echo $themeClass; ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php if ($indexable == 0): ?>
    <meta name="robots" content="noindex, nofollow">
    <?php endif; ?>
    <title><?php echo htmlspecialchars($note['heading'] ?: t('untitled', [], 'Untitled', $currentLang)); ?></title>
    <script nonce="<?php echo htmlspecialchars($cspNonce, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">window.ALLOWED_IFRAME_DOMAINS = <?php echo json_encode(poznoteAllowedIframeDomains()); ?>;</script>
    <?php // A visitor cannot change the setting, so they are told what happened without the administrator's half of it (js/embeds.js). ?>
    <script nonce="<?php echo htmlspecialchars($cspNonce, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">window.POZNOTE_EMBED_BLOCKED = <?php echo json_encode([
        'title' => t('embeds.blocked.title', [], 'Embedded content blocked', $currentLang),
        'detail' => t('embeds.blocked.detail_public', [], 'This site does not allow embedded content from {{host}}.', $currentLang),
        'open' => t('attachments.page.open_in_new_tab', [], 'Open in new tab', $currentLang),
    ]); ?>;</script>
    <!-- CSP-compliant theme initialization -->
    <script type="application/json" id="public-note-config"><?php
        $apiBaseUrl = $scriptDir . '/api/v1';
        // Auth query string for the public write API. Notes reached through a
        // shared folder have no note token of their own: the API authorizes
        // them with the folder token plus the note id instead.
        $publicApiAuthQuery = $isFolderShared
            ? 'folder_token=' . rawurlencode($folderToken) . '&note_id=' . rawurlencode((string)$note_id)
            : 'token=' . rawurlencode($token);
        // JSON_HEX_TAG is required: the config may embed note content, and an
        // unescaped "</script>" inside it would break out of this script tag.
        echo json_encode([
            'serverTheme' => $theme,
            'token' => $token,
            'apiAuthQuery' => $publicApiAuthQuery,
            'noteType' => $noteType,
            'taskAccessMode' => $taskAccessMode,
            'noteEditable' => $noteBodyEditable,
            'editableContent' => $publicEditableContent,
            'apiBaseUrl' => $apiBaseUrl,
            'i18n' => [
                'addTask' => t('tasklist.input_placeholder', [], 'Add a task...'),
                'editTask' => t('tasklist.edit_task', [], 'Edit task'),
                'taskTextLabel' => t('tasklist.edit_text_label', [], 'Task text'),
                'taskEditHint' => t('tasklist.edit_hint', [], 'Enter adds a new line. Ctrl+Enter saves.'),
                'taskEditEmptyError' => t('tasklist.edit_empty_error', [], 'Task text cannot be empty.'),
                'deleteTask' => t('common.delete', [], 'Delete') . ' ?',
                'confirm' => t('common.confirm', [], 'Confirm'),
                'cancel' => t('common.cancel', [], 'Cancel'),
                'save' => t('common.save', [], 'Save'),
                'ok' => t('common.ok', [], 'OK'),
                'editNote' => t('public.edit.button', [], 'Edit'),
                'saveFailed' => t('public.edit.save_failed', [], 'Failed to save changes'),
                'discardConfirm' => t('public.edit.discard_confirm', [], 'Discard your changes?'),
                'editLocked' => t('public.edit.locked', [], 'Someone else is currently editing this note. Please try again later.'),
                'lockLost' => t('public.edit.lock_lost', [], 'Someone else is now editing this note. Your latest changes cannot be saved.'),
                // Looked up by key through the window.t shim below.
                'strings' => [
                    'common.close' => t('common.close', [], 'Close'),
                    'common.outline.toggle_panel' => t('common.outline.toggle_panel', [], 'Toggle outline panel'),
                    'common.outline.copy_section_link' => t('common.outline.copy_section_link', [], 'Copy section link'),
                    'common.outline.unavailable_tasklist' => t('common.outline.unavailable_tasklist', [], 'Outline is not available for task lists'),
                    'common.outline.no_headings' => t('common.outline.no_headings', [], 'No headings in this note'),
                    'common.link_copied' => t('common.link_copied', [], 'Link copied'),
                    'editor.code_block_line_numbers.show' => t('editor.code_block_line_numbers.show', [], 'Show line numbers'),
                    'editor.code_block_line_numbers.hide' => t('editor.code_block_line_numbers.hide', [], 'Hide line numbers'),
                    'editor.code_block_wrap.enable' => t('editor.code_block_wrap.enable', [], 'Wrap long lines'),
                    'editor.code_block_wrap.disable' => t('editor.code_block_wrap.disable', [], 'Do not wrap long lines'),
                    'mermaid_zoom.open' => t('mermaid_zoom.open', [], 'Enlarge diagram'),
                    'mermaid_zoom.dialog' => t('mermaid_zoom.dialog', [], 'Diagram'),
                    'mermaid_zoom.zoom_in' => t('mermaid_zoom.zoom_in', [], 'Zoom in'),
                    'mermaid_zoom.zoom_out' => t('mermaid_zoom.zoom_out', [], 'Zoom out'),
                    'mermaid_zoom.fit' => t('mermaid_zoom.fit', [], 'Fit to screen'),
                    'mermaid_zoom.actual_size' => t('mermaid_zoom.actual_size', [], 'Actual size')
                ]
            ]
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    ?></script>
    <script nonce="<?php echo htmlspecialchars($cspNonce, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
        // Simple window.t for modal-alerts.js compatibility (used by window.confirm)
        (function() {
            try {
                const configElement = document.getElementById('public-note-config');
                if (configElement) {
                    const config = JSON.parse(configElement.textContent);
                    window.t = function(key, vars, fallback) {
                        if (key === 'common.confirm') return config.i18n.confirm;
                        if (key === 'common.cancel') return config.i18n.cancel;
                        if (config.i18n.strings && Object.prototype.hasOwnProperty.call(config.i18n.strings, key)) return config.i18n.strings[key];
                        return fallback || key;
                    };
                }
            } catch (e) {
                console.error('Error initializing i18n for public note', e);
            }
        })();
    </script>
    <script src="<?php echo poznoteAsset('js/public-note-theme-init.js'); ?>"></script>
    <script nonce="<?php echo htmlspecialchars($cspNonce, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
        (function () {
            try {
                var isDesktop = window.innerWidth > 800;
                var storedCollapsed = localStorage.getItem('outlineCollapsed');
                var shouldCollapseOutline = isDesktop && (storedCollapsed === null || storedCollapsed === 'true');

                if (shouldCollapseOutline) {
                    document.documentElement.classList.add('outline-collapsed');
                }
            } catch (_error) {
                // Ignore localStorage access errors during early paint.
                console.debug('public_note: isDescendantOf() failed:', _error);
            }
        })();
    </script>
    <?php poznoteRenderStylesheets('public_note', ['asset' => 'public']); ?>
    <script src="<?php echo poznoteAsset('js/mermaid/mermaid.min.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/katex/katex.min.js'); ?>"></script>
    <!-- No KaTeX auto-render: renderMathInElement comes from js/math-renderer.js, which renders the .math-block/.math-inline spans the parser emits -->
    <script src="<?php echo poznoteAsset('js/highlight/highlight.min.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/highlight/powershell.min.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/hljs-config-languages.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/syntax-highlight.js'); ?>"></script>
</head>
<body class="<?php echo htmlspecialchars($publicBodyClasses, ENT_QUOTES); ?>"<?php echo $publicBodyStyle !== '' ? ' style="' . htmlspecialchars($publicBodyStyle, ENT_QUOTES) . '"' : ''; ?> data-task-access-mode="<?php echo htmlspecialchars($taskAccessMode, ENT_QUOTES); ?>">
    <script nonce="<?php echo htmlspecialchars($cspNonce, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
        // The visitor's own choice for the code blocks wins over the owner's
        // default, like the theme (js/copy-code-on-focus.js writes it)
        (function () {
            try {
                var lines = localStorage.getItem('poznote-public-code-line-numbers');
                if (lines === '1' || lines === '0') document.body.classList.toggle('code-block-line-numbers', lines === '1');
                var wrap = localStorage.getItem('poznote-public-code-wrap');
                if (wrap === '1' || wrap === '0') document.body.classList.toggle('code-block-no-wrap', wrap === '0');
            } catch (e) {
                // (storage refused: the owner's default stays)
            }
        })();
    </script>
    <div class="public-note-layout">
        <div class="public-note-main" id="publicNoteMain">
            <div class="public-note">
                <?php // Attachments row, title and action buttons in one block: the
                      // buttons keep the top right corner of the card even when an
                      // attachment chip takes the first line. ?>
                <div class="public-note-top">
                  <div class="public-note-top-main">
                  <?php if (!empty($publicAttachments)): ?>
                      <div class="note-attachments-row public-note-attachments-row">
                          <span class="lucide lucide-paperclip icon_attachment" aria-hidden="true"></span>
                          <span class="note-attachments-list">
                              <?php foreach ($publicAttachments as $attachment): ?>
                                  <a
                                      class="attachment-link"
                                      href="<?php echo htmlspecialchars($attachment['url'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"
                                      target="_blank"
                                      rel="noopener"
                                      title="<?php echo t_h('attachments.actions.download', ['filename' => $attachment['filename']], 'Download {{filename}}', $currentLang); ?>"
                                  ><?php echo htmlspecialchars($attachment['filename'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></a>
                              <?php endforeach; ?>
                          </span>
                      </div>
                  <?php endif; ?>
                  <div class="public-note-header">
                      <?php
                      // The title as the editor shows it (note_display.php): the
                      // note's icon, or the icon of its type when it has none,
                      // and the size and colour set from the title's menu
                      $pnShowIcons = getSetting('show_note_icons', '1') === '1';
                      $pnIconRaw = ($pnShowIcons && !empty($note['icon'])) ? convertFontAwesomeToLucide($note['icon']) : null;
                      $pnIconColor = ($pnShowIcons && !empty($note['icon_color'])) ? $note['icon_color'] : null;
                      $pnIsEmoji = $pnIconRaw && !str_contains($pnIconRaw, 'lucide');
                      $pnIconClasses = null;
                      $pnIconStyle = '';
                      $pnIconColorAttr = '';
                      if ($pnShowIcons && !$pnIsEmoji) {
                          $pnDefaultIcon = defaultNoteIconForType($note['type'] ?? 'markdown');
                          $pnIconClasses = buildNoteIconClass($pnIconRaw ?: $pnDefaultIcon, $pnDefaultIcon) . ' public-note-title-lucide';
                          $pnIconColorCss = poznoteIconColorCss($pnIconColor);
                          $pnIconStyle = $pnIconColorCss !== '' ? ' style="color: ' . htmlspecialchars($pnIconColorCss, ENT_QUOTES) . ' !important;"' : '';
                          $pnIconColorAttr = $pnIconColor ? ' data-icon-color="' . htmlspecialchars($pnIconColor, ENT_QUOTES) . '"' : '';
                      }
                      $pnTitleStyle = [];
                      $pnTitleColorCss = poznoteIconColorCss($note['title_color'] ?? '');
                      if ($pnTitleColorCss !== '') {
                          $pnTitleStyle[] = 'color: ' . $pnTitleColorCss . ' !important';
                      }
                      if (isset($note['title_size']) && $note['title_size'] !== null && $note['title_size'] !== '') {
                          $pnTitleStyle[] = '--note-title-size: ' . min(64, max(12, (int)$note['title_size'])) . 'px';
                      }
                      $pnTitleStyleAttr = $pnTitleStyle ? ' style="' . htmlspecialchars(implode('; ', $pnTitleStyle) . ';', ENT_QUOTES) . '"' : '';
                      ?>
                      <?php $pnTitleText = $note['heading'] ?: 'Untitled'; ?>
                      <h1<?php echo $pnTitleStyleAttr; ?> title="<?php echo htmlspecialchars($pnTitleText, ENT_QUOTES); ?>">
                          <?php if ($pnIsEmoji): ?>
                              <span class="public-note-title-icon"><?php echo htmlspecialchars($pnIconRaw); ?></span>
                          <?php elseif ($pnIconClasses): ?>
                              <i class="<?php echo htmlspecialchars($pnIconClasses); ?>"<?php echo $pnIconStyle . $pnIconColorAttr; ?>></i>
                          <?php endif; ?>
                          <span class="public-title-text"><?php echo htmlspecialchars($pnTitleText); ?></span>
                      </h1>
                  </div>
                  </div>
                  <div class="public-note-header-actions">
                      <?php if ($noteBodyEditable): ?>
                      <button id="publicEditCancel" class="theme-toggle-btn public-edit-cancel-btn" title="<?php echo t_h('common.cancel', [], 'Cancel', $currentLang); ?>" hidden>
                          <i class="lucide lucide-x"></i>
                      </button>
                      <button id="publicEditSave" class="theme-toggle-btn public-edit-save-btn" title="<?php echo t_h('common.save', [], 'Save', $currentLang); ?>" hidden>
                          <i class="lucide lucide-check"></i>
                      </button>
                      <button id="publicEditToggle" class="theme-toggle-btn public-edit-btn" title="<?php echo t_h('public.edit.button', [], 'Edit', $currentLang); ?>">
                          <i class="lucide lucide-pencil"></i>
                      </button>
                      <?php endif; ?>
                      <button id="themeToggle" class="theme-toggle-btn" title="Toggle theme">
                          <i class="lucide lucide-moon"></i>
                      </button>
                  </div>
                </div>
                <div class="content<?php echo $noteType === 'markdown' ? ' public-note-markdown markdown-preview' : ''; ?>"><?php echo $content; ?></div>
            </div>
        </div>

        <div class="outline-mobile-backdrop" id="outlineMobileBackdrop"></div>

        <div class="outline-resize-handle" id="outlineResizeHandle">
            <button
                id="toggleOutlineBtn"
                class="toggle-outline-btn"
                aria-label="<?php echo t_h('common.outline.toggle_panel', [], 'Toggle outline panel'); ?>"
                title="<?php echo t_h('common.outline.toggle_panel', [], 'Toggle outline panel'); ?>">
                <i class="lucide lucide-chevron-right"></i>
            </button>
        </div>

        <div id="outline-panel">
            <div class="outline-header">
                <h2 class="outline-title">Outline</h2>
                <button type="button" class="outline-close-btn" aria-label="<?php echo t_h('common.close'); ?>" title="<?php echo t_h('common.close'); ?>">
                    <i class="lucide lucide-x"></i>
                </button>
            </div>
            <ul class="outline-nav" id="outline-nav">
                <div class="outline-empty">
                    <div class="outline-empty-icon">📄</div>
                    <p class="outline-empty-text">No headings in this note</p>
                </div>
            </ul>
        </div>
    </div>
</body>
<script src="<?php echo poznoteAsset('js/copy-code-on-focus.js'); ?>"></script>
<script src="<?php echo poznoteAsset('js/modal-alerts.js'); ?>"></script>
<script src="<?php echo poznoteAsset('js/math-renderer.js'); ?>"></script>
<script src="<?php echo poznoteAsset('js/outline-panel.js'); ?>"></script>
<script src="<?php echo poznoteAsset('js/mermaid-theme.js'); ?>"></script>
<script src="<?php echo poznoteAsset('js/mermaid-zoom.js'); ?>"></script>
<script src="<?php echo poznoteAsset('js/table-sticky-header.js'); ?>"></script>
<script src="<?php echo poznoteAsset('js/excalidraw-theme-colors.js'); ?>"></script>
<script src="<?php echo poznoteAsset('js/embeds.js'); ?>"></script>
<script src="<?php echo poznoteAsset('js/audio-player.js'); ?>"></script>
<script src="<?php echo poznoteAsset('js/public-note.js'); ?>"></script>
<script src="<?php echo poznoteAsset('js/public-title-scroll.js'); ?>"></script>
<script src="<?php echo poznoteAsset('js/attachment-card-download.js'); ?>"></script>
<?php if ($noteBodyEditable): ?>
<script src="<?php echo poznoteAsset('js/shortcut-key.js'); ?>"></script>
<script src="<?php echo poznoteAsset('js/public-note-edit.js'); ?>"></script>
<?php endif; ?>
</html>
