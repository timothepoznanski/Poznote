<?php
/**
 * Workspace resolution, filtering, tags, colours and the page title chip.
 *
 * Extracted from functions.php. Loaded through it, so no caller changed.
 */

/**
 * ORDER BY clause listing workspaces the way the user arranged them with the
 * arrows on workspaces.php: the placed ones first (display_order 1..n), then
 * whatever is still at 0, alphabetically. Same convention as folders and
 * notes, so an account that never touched the arrows keeps the plain
 * alphabetical list it has always had.
 *
 * workspaces.display_order arrives with a migration, so a database that has
 * not run it yet falls back to the alphabetical order instead of breaking
 * every workspace list.
 *
 * @param PDO|null $pdo   Connection to inspect; defaults to the global one.
 * @param string   $alias Table alias to prefix the columns with, when the
 *                        query joins (workspaces.php: 'w').
 * @return string The clause, without the ORDER BY keyword.
 */
function poznoteWorkspaceOrderBy($pdo = null, string $alias = ''): string {
    static $hasColumn = [];

    if ($pdo === null) {
        global $con;
        $pdo = $con;
    }

    $key = $pdo instanceof PDO ? spl_object_id($pdo) : 0;
    if (!isset($hasColumn[$key])) {
        $hasColumn[$key] = false;
        if ($pdo instanceof PDO) {
            try {
                $cols = $pdo->query('PRAGMA table_info(workspaces)')->fetchAll(PDO::FETCH_ASSOC);
                $hasColumn[$key] = in_array('display_order', array_column($cols, 'name'), true);
            } catch (Exception $e) {
                error_log('functions: poznoteWorkspaceOrderBy() failed: ' . $e->getMessage());
            }
        }
    }

    $prefix = $alias !== '' ? $alias . '.' : '';
    if (!$hasColumn[$key]) {
        return $prefix . 'name COLLATE NOCASE';
    }

    return 'CASE WHEN ' . $prefix . 'display_order > 0 THEN 0 ELSE 1 END, '
        . $prefix . 'display_order, ' . $prefix . 'name COLLATE NOCASE';
}

/**
 * Get the first available workspace name from the database
 * Used as fallback when no specific workspace is selected
 * 
 * @return string The first workspace name, or empty string if none exists
 */
function getFirstWorkspaceName() {
    // A session confined to a shared workspace (auth.php) has only that one.
    if (function_exists('getSharedWorkspaceScopeName') && getSharedWorkspaceScopeName() !== null) {
        return getSharedWorkspaceScopeName();
    }

    global $con;
    if (isset($con)) {
        try {
            $stmt = $con->query('SELECT name FROM workspaces ORDER BY ' . poznoteWorkspaceOrderBy($con) . ' LIMIT 1');
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && !empty($row['name'])) {
                return $row['name'];
            }
        } catch (Exception $e) {
            // Continue to default
            error_log('functions: getFirstWorkspaceName() failed: ' . $e->getMessage());
        }
    }
    return '';
}

/**
 * Get the current workspace filter from GET/POST parameters
 * Priority order:
 * 1. GET/POST parameter (highest priority)
 * 2. Database setting 'default_workspace' (if set to a specific workspace name)
 *    Special value '__last_opened__' means use last_opened_workspace from database
 *    Special value '__last_opened_device__', and no value at all (the
 *    default, issue #1825), means use the workspace this browser last opened
 *    (poznoteDeviceWorkspaceCookieName()), then fall through to
 *    last_opened_workspace on a device that has none yet
 * 3. Database setting 'last_opened_workspace' (the last workspace the user opened)
 * 4. Fallback to first available workspace
 * 
 * @return string The workspace name
 */
function getWorkspaceFilter() {
    static $cached = null;

    if (function_exists('getSharedWorkspaceScopeName') && getSharedWorkspaceScopeName() !== null) {
        return getSharedWorkspaceScopeName();
    }
    
    // First check URL parameters - but ignore if empty
    // These are dynamic, so don't cache if found
    if (isset($_GET['workspace']) && $_GET['workspace'] !== '') {
        return $_GET['workspace'];
    }
    if (isset($_POST['workspace']) && $_POST['workspace'] !== '') {
        return $_POST['workspace'];
    }
    
    // Return cached value if we already computed it
    if ($cached !== null) {
        return $cached;
    }
    
    // If no parameter or empty parameter, check for default workspace setting in database
    global $con;
    if (isset($con)) {
        try {
            $stmt = $con->prepare('SELECT value FROM settings WHERE key = ?');
            $stmt->execute(['default_workspace']);
            $defaultWorkspace = $stmt->fetchColumn();
            if (poznoteDefaultWorkspaceFollowsDevice($defaultWorkspace)) {
                $cookieName = poznoteDeviceWorkspaceCookieName();
                $deviceWorkspace = $cookieName !== null ? (string)($_COOKIE[$cookieName] ?? '') : '';
                if ($deviceWorkspace !== '') {
                    $checkStmt = $con->prepare('SELECT COUNT(*) FROM workspaces WHERE name = ?');
                    $checkStmt->execute([$deviceWorkspace]);
                    if ((int)$checkStmt->fetchColumn() > 0) {
                        $cached = $deviceWorkspace;
                        return $cached;
                    }
                }
            }

            // Only use defaultWorkspace if it's a real workspace name (not a
            // "last opened" choice or empty)
            if ($defaultWorkspace !== false && $defaultWorkspace !== '' && $defaultWorkspace !== '__last_opened__'
                && $defaultWorkspace !== POZNOTE_DEFAULT_WORKSPACE_LAST_OPENED_DEVICE) {
                // Verify workspace exists
                $checkStmt = $con->prepare('SELECT COUNT(*) FROM workspaces WHERE name = ?');
                $checkStmt->execute([$defaultWorkspace]);
                if ((int)$checkStmt->fetchColumn() > 0) {
                    $cached = $defaultWorkspace;
                    return $cached;
                }
            }
            
            // Check for last_opened_workspace setting (used when default_workspace is '__last_opened__' or empty)
            $stmt = $con->prepare('SELECT value FROM settings WHERE key = ?');
            $stmt->execute(['last_opened_workspace']);
            $lastOpened = $stmt->fetchColumn();
            if ($lastOpened !== false && $lastOpened !== '') {
                // Verify the workspace still exists
                $checkStmt = $con->prepare('SELECT COUNT(*) FROM workspaces WHERE name = ?');
                $checkStmt->execute([$lastOpened]);
                if ((int)$checkStmt->fetchColumn() > 0) {
                    $cached = $lastOpened;
                    return $cached;
                }
            }
        } catch (Exception $e) {
            // If settings table doesn't exist or query fails, continue to default
            error_log('functions: getWorkspaceFilter() failed: ' . $e->getMessage());
        }
    }
    
    // Final fallback: get first available workspace
    $cached = getFirstWorkspaceName();
    return $cached;
}

/**
 * Render the current workspace as a small chip after a page title.
 *
 * The workspace-scoped pages (Notes, Folders, Tags, Tasks, ...) all show the
 * same heading whatever workspace is open, so the name is the only thing that
 * tells two visits apart. The chip carries the workspace colour (a layers
 * glyph when it has none), the name and a chevron: a button whose chevron opens a menu
 * listing every workspace as a link to this same page (page.php?workspace=X),
 * plus a shortcut to Settings > Workspaces, so the page can be re-scoped in place.
 * js/page-title-workspace-menu.js (loaded by icon_sidebar.php) opens and
 * positions the menu; it is rendered here rather than fetched so it needs no
 * i18n runtime, which half of these pages never load.
 *
 * Returns an empty string when there is no workspace to name, which leaves
 * pages reached without one untouched. A public (password-protected) workspace
 * visitor gets the plain name: there is no other workspace to switch to.
 *
 * @param string|null $workspace Workspace name; defaults to getWorkspaceFilter().
 *                               A page whose scope is wider than one workspace
 *                               (dashboard.php) passes its scope label instead:
 *                               it is shown as is and, matching no workspace,
 *                               ticks no entry.
 * @param array $options 'query' extra query parameters carried by every
 *                               workspace link (dashboard.php: scope=single, so
 *                               the choice overrides a remembered multi-scope);
 *                       'items' action entries appended after the workspaces,
 *                               each ['icon', 'label', 'action'], rendered as a
 *                               button carrying data-action for the page's own
 *                               handler (dashboard.php: its scope modal).
 * @return string HTML fragment, or '' when there is nothing to show.
 */
function poznoteRenderPageTitleWorkspace($workspace = null, array $options = []) {
    if ($workspace === null) {
        $workspace = getWorkspaceFilter();
    }
    $workspace = trim((string)$workspace);
    if ($workspace === '' || $workspace === '__last_opened__') {
        return '';
    }

    $esc = static function ($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };
    $escaped = $esc($workspace);

    global $con;
    $colors = isset($con) ? poznoteGetWorkspaceColorsMap($con) : [];
    $colorOf = static function ($name) use ($colors): string {
        $hex = isset($colors[$name]) ? (string)$colors[$name]['hex'] : '';
        return preg_match('/^#[0-9a-f]{3,8}$/i', $hex) ? $hex : '';
    };

    // The chip leads with the workspace colour (workspaces.php) when it has
    // one, else with a layers glyph; the dashboard's multi-workspace labels
    // ("All workspaces") match no workspace and get the glyph too.
    $chipHex = $colorOf($workspace);
    $chipLead = $chipHex !== ''
        ? '<span class="poznote-page-title-workspace-dot" style="background-color: ' . $esc($chipHex) . '"></span>'
        : '<i class="lucide lucide-layers poznote-page-title-workspace-icon" aria-hidden="true"></i>';
    $chipName = '<span class="poznote-page-title-workspace-name">' . $escaped . '</span>';

    // A session confined to a shared workspace (auth.php) has no other
    // workspace to switch to from here: a plain chip.
    if (function_exists('isSharedWorkspaceScopeActive') && isSharedWorkspaceScopeActive()) {
        return '<span class="poznote-page-title-workspace poznote-page-title-workspace-static" title="' . $escaped . '">' . $chipLead . $chipName . '</span>';
    }

    // A page can take the whole switch over ('button_action'): the chip then
    // fires that action straight away instead of opening the menu below. The
    // dashboard uses it so one click lands on its scope modal, which already
    // offers a single workspace, several, all of them, or a tag.
    if (!empty($options['button_action'])) {
        return '<button type="button" class="poznote-page-title-workspace" id="poznotePageTitleWorkspaceBtn"'
            . ' data-action="' . $esc($options['button_action']) . '"'
            . ' title="' . $esc($options['button_title'] ?? t('page_title.switch_workspace', [], 'Switch workspace')) . '"'
            . ' aria-haspopup="dialog">'
            . $chipLead . $chipName
            . '<i class="lucide lucide-chevron-down poznote-page-title-workspace-chevron" aria-hidden="true"></i>'
            . '</button>';
    }

    $names = [];
    if (isset($con)) {
        try {
            $stmt = $con->query('SELECT name FROM workspaces ORDER BY ' . poznoteWorkspaceOrderBy($con));
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $name = (string)$row['name'];
                if ($name !== '') {
                    $names[] = $name;
                }
            }
        } catch (Exception $e) {
            $names = [];
        }
    }
    // Dots only when there is a colour to show: an empty slot on every row
    // would just indent the names.
    $showDots = !empty($colors);

    // Same page, only the workspace changes. The other parameters (a search, a
    // folder, a date) belong to the workspace being left; the rail's links drop
    // them the same way.
    $page = basename((string)parse_url($_SERVER['SCRIPT_NAME'] ?? '', PHP_URL_PATH));
    if ($page === '') {
        $page = 'index.php';
    }

    $html = '<button type="button" class="poznote-page-title-workspace" id="poznotePageTitleWorkspaceBtn"'
        . ' title="' . $esc(t('page_title.switch_workspace', [], 'Switch workspace')) . '"'
        . ' aria-haspopup="menu" aria-expanded="false" aria-controls="poznotePageTitleWorkspaceMenu">'
        . $chipLead . $chipName
        . '<i class="lucide lucide-chevron-down poznote-page-title-workspace-chevron" aria-hidden="true"></i>'
        . '</button>';

    // <span>s throughout: the fragment sits inside an <h1>, which only takes
    // phrasing content. The script moves the menu under <body> anyway.
    $html .= '<span class="poznote-page-title-workspace-menu" id="poznotePageTitleWorkspaceMenu" role="menu"'
        . ' aria-label="' . $esc(t('page_title.workspaces', [], 'Workspaces')) . '">';
    foreach ($names as $name) {
        $isCurrent = $name === $workspace;
        $hex = $colorOf($name);
        $html .= '<a class="poznote-page-title-workspace-item' . ($isCurrent ? ' poznote-page-title-workspace-item-current' : '') . '"'
            . ' role="menuitemradio" aria-checked="' . ($isCurrent ? 'true' : 'false') . '"'
            . ' href="' . $esc($page . '?' . http_build_query(array_merge($options['query'] ?? [], ['workspace' => $name]))) . '"'
            . ' data-workspace="' . $esc($name) . '">';
        if ($showDots) {
            $html .= $hex !== ''
                ? '<span class="poznote-page-title-workspace-dot" style="background-color: ' . $esc($hex) . '"></span>'
                : '<span class="poznote-page-title-workspace-dot poznote-page-title-workspace-dot-none"></span>';
        }
        $html .= '<span class="poznote-page-title-workspace-item-name">' . $esc($name) . '</span>'
            . ($isCurrent ? '<i class="lucide lucide-check" aria-hidden="true"></i>' : '')
            . '</a>';
    }
    $html .= '<span class="poznote-page-title-workspace-menu-sep" role="separator"></span>';
    foreach (($options['items'] ?? []) as $item) {
        $html .= '<button type="button" class="poznote-page-title-workspace-item poznote-page-title-workspace-item-action" role="menuitem"'
            . (!empty($item['action']) ? ' data-action="' . $esc($item['action']) . '"' : '') . '>'
            . (!empty($item['icon']) ? '<i class="lucide ' . $esc($item['icon']) . '" aria-hidden="true"></i>' : '')
            . '<span class="poznote-page-title-workspace-item-name">' . $esc($item['label'] ?? '') . '</span>'
            . '</button>';
    }
    $html .= '<a class="poznote-page-title-workspace-item poznote-page-title-workspace-item-manage" role="menuitem" href="settings.php#section=settings-workspaces-section-grid">'
        . '<i class="lucide lucide-layers" aria-hidden="true"></i>'
        . '<span class="poznote-page-title-workspace-item-name">' . $esc(t('page_title.manage_workspaces', [], 'Manage workspaces')) . '</span>'
        . '</a>'
        . '</span>';

    return $html;
}

/**
 * Return a filesystem-safe, deterministic segment for workspace background files.
 */
function getWorkspaceBackgroundSegment($workspace) {
    $workspace = trim((string)$workspace);
    if ($workspace === '') {
        return 'default';
    }

    $segment = preg_replace('/[^A-Za-z0-9_-]/', '_', $workspace);
    $segment = trim((string)$segment, '_');

    if ($segment === '') {
        $segment = 'workspace';
    }

    if ($segment !== $workspace) {
        $segment .= '_' . substr(hash('sha256', $workspace), 0, 8);
    }

    return $segment;
}

/**
 * default_workspace value opening the workspace this browser opened last,
 * instead of the last one opened on any device (discussion #1526). The
 * server needs the answer before it renders index.php, so the browser keeps
 * it in a cookie rather than in localStorage.
 */
const POZNOTE_DEFAULT_WORKSPACE_LAST_OPENED_DEVICE = '__last_opened_device__';

/**
 * Whether a stored default_workspace value opens the workspace this browser
 * opened last. An account that never chose (no row, or an empty value) gets
 * the per-device behaviour since issue #1825: two browsers, or a browser and
 * an installed app, no longer reopen on each other's last workspace. Only an
 * explicit '__last_opened__' keeps the value shared by every device.
 *
 * @param mixed $value The stored value, false when there is no row.
 */
function poznoteDefaultWorkspaceFollowsDevice($value): bool {
    return $value === false || $value === null || $value === ''
        || $value === POZNOTE_DEFAULT_WORKSPACE_LAST_OPENED_DEVICE;
}

/**
 * Cookie holding the workspace this browser opened last, named after the
 * active account: workspace names repeat from one account to the next, and
 * two accounts used in the same browser each keep their own.
 *
 * @return string|null Null when no account is signed in.
 */
function poznoteDeviceWorkspaceCookieName(): ?string {
    $userId = function_exists('getCurrentUserId') ? (int)(getCurrentUserId() ?? 0) : 0;
    return $userId > 0 ? 'poznote_last_ws_u' . $userId : null;
}

/**
 * Remember $workspace as the one this browser opened last. Always written,
 * whatever default_workspace says, so switching to the per-device choice
 * starts from where each device already is.
 */
function poznoteRememberDeviceWorkspace($workspace): void {
    $workspace = (string)$workspace;
    $cookieName = poznoteDeviceWorkspaceCookieName();
    if ($cookieName === null || $workspace === '' || headers_sent()) {
        return;
    }
    if (($_COOKIE[$cookieName] ?? null) === $workspace) {
        return;
    }
    $_COOKIE[$cookieName] = $workspace;
    setcookie($cookieName, $workspace, [
        'expires'  => time() + 400 * 86400,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $GLOBALS['isSecure'] ?? false,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/**
 * Save the last opened workspace to the database
 * This is called when a workspace is opened/selected
 * 
 * @param string $workspace The workspace name to save
 * @return bool Whether the save was successful
 */
function saveLastOpenedWorkspace($workspace) {
    global $con;
    // The owner's "last opened" setting is theirs: a session confined to a
    // workspace they share (auth.php) leaves it alone.
    if (function_exists('isSharedWorkspaceScopeActive') && isSharedWorkspaceScopeActive()) {
        return false;
    }

    if (!isset($con) || empty($workspace)) {
        return false;
    }

    poznoteRememberDeviceWorkspace($workspace);
    
    try {
        $stmt = $con->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)');
        return $stmt->execute(['last_opened_workspace', $workspace]);
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Normalize a raw tags value (array or comma-separated string) into a clean
 * list: trimmed, non-empty, deduplicated case-insensitively, capped in size.
 */
function poznoteParseWorkspaceTags($raw): array {
    $parts = is_array($raw) ? $raw : explode(',', (string)$raw);
    $tags = [];
    $seen = [];
    foreach ($parts as $part) {
        $tag = trim((string)preg_replace('/\s+/u', ' ', (string)$part));
        if ($tag === '') continue;
        $tag = mb_substr($tag, 0, 50);
        $key = mb_strtolower($tag);
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $tags[] = $tag;
        if (count($tags) >= 20) break;
    }
    return $tags;
}

function poznoteSerializeWorkspaceTags(array $tags): string {
    return implode(',', poznoteParseWorkspaceTags($tags));
}

/**
 * Tags of every workspace, keyed by workspace name (workspace list order).
 */
function poznoteGetWorkspaceTagsMap(PDO $con): array {
    $map = [];
    try {
        $stmt = $con->query('SELECT name, tags FROM workspaces ORDER BY ' . poznoteWorkspaceOrderBy($con));
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $map[(string)$row['name']] = poznoteParseWorkspaceTags($row['tags'] ?? '');
        }
    } catch (Exception $e) {
        // Column missing on a not-yet-migrated database: no tags
        try {
            $stmt = $con->query('SELECT name FROM workspaces ORDER BY ' . poznoteWorkspaceOrderBy($con));
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $map[(string)$row['name']] = [];
            }
        } catch (Exception $e2) {
            error_log('functions: poznoteGetWorkspaceTagsMap() failed: ' . $e2->getMessage());
        }
    }
    return poznoteKeepSharedWorkspaceOnly($map);
}

/**
 * A session confined to a workspace shared with it (auth.php) knows that
 * workspace only: maps keyed by workspace name are cut down to it.
 */
function poznoteKeepSharedWorkspaceOnly(array $map): array {
    $scopeName = function_exists('getSharedWorkspaceScopeName') ? getSharedWorkspaceScopeName() : null;
    if ($scopeName === null) {
        return $map;
    }
    return array_key_exists($scopeName, $map) ? [$scopeName => $map[$scopeName]] : [];
}

/**
 * Color of every colored workspace, keyed by name: the stored value (palette
 * id or '#rrggbb', same semantics as entries.color) and the hex it resolves
 * to. Workspaces without a color, or whose palette entry was deleted, are
 * absent. $con is the active account's database unless $ofActiveAccount is
 * false (account_tree.php reads another account's), which skips the cut to
 * a shared workspace.
 */
function poznoteGetWorkspaceColorsMap(PDO $con, bool $ofActiveAccount = true): array {
    $map = [];
    try {
        $stmt = $con->query("SELECT name, color FROM workspaces WHERE color IS NOT NULL AND color != ''");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $hex = resolveNoteColorHex((string)$row['color']);
            if ($hex !== '') {
                $map[(string)$row['name']] = ['color' => (string)$row['color'], 'hex' => $hex];
            }
        }
    } catch (Exception $e) {
        // Column missing on a not-yet-migrated database: no colors
        error_log('functions: poznoteGetWorkspaceColorsMap() failed: ' . $e->getMessage());
    }
    return $ofActiveAccount ? poznoteKeepSharedWorkspaceOnly($map) : $map;
}

/**
 * Resolve which workspaces a multi-workspace page shows, from its request
 * parameters:
 *   workspace=X                 one workspace (the default)
 *   scope=all                   every workspace
 *   scope=tag&tag=T             every workspace carrying tag T
 *   scope=list&ws[]=A&ws[]=B    an explicit list (one name falls back to single)
 *
 * Returns:
 *   mode        'single' | 'all' | 'tag' | 'list'
 *   workspaces  matching workspace names, in workspace list order
 *   tag         the requested tag (tag mode)
 *   query       the URL parameters reproducing this scope
 *   key         a short stable identifier for per-scope client preferences
 *   tags_map    name => tags for every workspace (for selectors)
 *   colors_map  name => ['color' => stored value, 'hex' => resolved] for colored workspaces
 */
function poznoteResolveWorkspaceScope(PDO $con, array $params, string $fallbackWorkspace): array {
    $mode = isset($params['scope']) ? strtolower(trim((string)$params['scope'])) : '';
    $tagsMap = poznoteGetWorkspaceTagsMap($con);
    $allNames = array_keys($tagsMap);

    $scope = ['mode' => 'single', 'workspaces' => [], 'tag' => '', 'query' => [], 'key' => '', 'tags_map' => $tagsMap, 'colors_map' => poznoteGetWorkspaceColorsMap($con)];

    if ($mode === 'all' && !empty($allNames)) {
        $scope['mode'] = 'all';
        $scope['workspaces'] = $allNames;
        $scope['query'] = ['scope' => 'all'];
        $scope['key'] = 'all';
    } elseif ($mode === 'tag') {
        $tag = trim((string)($params['tag'] ?? ''));
        if ($tag !== '') {
            $needle = mb_strtolower($tag);
            $matches = [];
            foreach ($tagsMap as $name => $tags) {
                foreach ($tags as $candidate) {
                    if (mb_strtolower($candidate) === $needle) {
                        $matches[] = $name;
                        break;
                    }
                }
            }
            // Kept even without a match so the page can say so
            $scope['mode'] = 'tag';
            $scope['tag'] = $tag;
            $scope['workspaces'] = $matches;
            $scope['query'] = ['scope' => 'tag', 'tag' => $tag];
            $scope['key'] = 'tag:' . $needle;
        }
    } elseif ($mode === 'list') {
        $wanted = $params['ws'] ?? [];
        if (!is_array($wanted)) $wanted = [$wanted];
        $wanted = array_map('strval', $wanted);
        $matches = array_values(array_filter($allNames, fn($n) => in_array($n, $wanted, true)));
        if (count($matches) === 1) {
            $scope['workspaces'] = $matches;
        } elseif (count($matches) > 1) {
            $scope['mode'] = 'list';
            $scope['workspaces'] = $matches;
            $scope['query'] = ['scope' => 'list', 'ws' => $matches];
            $scope['key'] = 'list:' . implode('|', $matches);
        }
    }

    if ($scope['mode'] === 'single') {
        if (empty($scope['workspaces']) && $fallbackWorkspace !== '') {
            $scope['workspaces'] = [$fallbackWorkspace];
        }
        $scope['query'] = !empty($scope['workspaces']) ? ['workspace' => $scope['workspaces'][0]] : [];
    }

    return $scope;
}

/**
 * The settings named after a workspace, among $keys: background_opacity_<name>,
 * speed_dial_boards_<name> and speed_dial_background_opacity_<name>, the last
 * one also followed by "_" and a speed dial board. The name sits in the key
 * with no separator of its own, so "Team" must not take the keys of a
 * remaining "Team_B": a key goes to the longest workspace name it fits.
 *
 * @param string[] $keys
 * @param string[] $otherWorkspaces The workspaces that remain.
 * @return string[]
 */
function poznoteWorkspaceSettingKeys(array $keys, string $name, array $otherWorkspaces): array {
    $exact = ['background_opacity_', 'speed_dial_boards_'];
    $boards = 'speed_dial_background_opacity_';
    $owned = [];
    foreach ($keys as $key) {
        foreach ($exact as $prefix) {
            if ($key === $prefix . $name) {
                $owned[] = $key;
                continue 2;
            }
        }
        if (strncmp($key, $boards, strlen($boards)) !== 0) {
            continue;
        }
        $rest = substr($key, strlen($boards));
        $fits = function (string $workspace) use ($rest): bool {
            return $rest === $workspace || strncmp($rest, $workspace . '_', strlen($workspace) + 1) === 0;
        };
        if (!$fits($name)) {
            continue;
        }
        foreach ($otherWorkspaces as $other) {
            if (strlen($other) > strlen($name) && $fits($other)) {
                continue 2;
            }
        }
        $owned[] = $key;
    }
    return $owned;
}

/**
 * What a deleted workspace leaves behind in the account, removed by both
 * ways of deleting one (Settings > Workspaces, DELETE /api/v1/workspaces):
 * the settings named after it (poznoteWorkspaceSettingKeys()), its entry in diary_templates
 * and its background pictures. Call it once the workspaces row is gone.
 *
 * The background folder name is derived from the workspace name and two
 * names can give the same folder ("a b" and "a_b"): it is kept while a
 * remaining workspace still uses it.
 */
function poznoteForgetDeletedWorkspace(PDO $con, int $userId, string $name, ?int $workspaceId): void {
    try {
        $keys = $con->query("SELECT key FROM settings WHERE key LIKE 'background\\_opacity\\_%' ESCAPE '\\'
                             OR key LIKE 'speed\\_dial\\_%' ESCAPE '\\'")->fetchAll(PDO::FETCH_COLUMN);
        $remaining = $con->query('SELECT name FROM workspaces')->fetchAll(PDO::FETCH_COLUMN);
        $owned = poznoteWorkspaceSettingKeys(array_map('strval', $keys), $name, array_map('strval', $remaining));
        if ($owned !== []) {
            $delete = $con->prepare('DELETE FROM settings WHERE key = ?');
            foreach ($owned as $key) {
                $delete->execute([$key]);
            }
        }
    } catch (Exception $e) {
        error_log('poznoteForgetDeletedWorkspace: settings: ' . $e->getMessage());
    }

    if ($workspaceId !== null && function_exists('parseDiaryTemplates')) {
        try {
            $stmt = $con->prepare('SELECT value FROM settings WHERE key = ?');
            $stmt->execute(['diary_templates']);
            $templates = parseDiaryTemplates((string)$stmt->fetchColumn());
            if (isset($templates[$workspaceId])) {
                unset($templates[$workspaceId]);
                $con->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)')
                    ->execute(['diary_templates', $templates ? json_encode((object)$templates) : '']);
            }
        } catch (Exception $e) {
            error_log('poznoteForgetDeletedWorkspace: diary template: ' . $e->getMessage());
        }
    }

    if ($userId <= 0) {
        return;
    }
    $segment = getWorkspaceBackgroundSegment($name);
    try {
        foreach ($con->query('SELECT name FROM workspaces')->fetchAll(PDO::FETCH_COLUMN) as $remaining) {
            if (getWorkspaceBackgroundSegment((string)$remaining) === $segment) {
                return;
            }
        }
    } catch (Exception $e) {
        return;
    }
    $dir = dirname(__DIR__) . '/data/users/' . $userId . '/backgrounds/' . $segment;
    if (is_dir($dir)) {
        foreach (glob($dir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($dir);
    }
}

/**
 * Deletes a workspace for good, with everything it holds: its notes (trashed
 * ones included) with their files, attachments and snapshots, its folders
 * and the pictures of their Kanban boards, the public links of both, the
 * shares of the workspace with other accounts, the settings named after it,
 * its diary template and its background. The one way of deleting a
 * workspace, used by Settings > Workspaces and DELETE /api/v1/workspaces.
 * The caller checks that the workspace exists and is not the last one.
 *
 * @param int $dataUserId Account whose data folder holds the pictures.
 * @param int $ownerUserId Account the workspace shares are recorded under.
 * @return array{notes_deleted:int, next_workspace:string}
 */
function poznoteDeleteWorkspaceForGood(PDO $con, string $name, int $dataUserId, int $ownerUserId): array {
    require_once __DIR__ . '/../users/db_master.php';
    require_once __DIR__ . '/kanban-background.php';

    $settings = ['default_workspace' => null, 'last_opened_workspace' => null];
    try {
        $settingsStmt = $con->prepare('SELECT key, value FROM settings WHERE key IN (?, ?)');
        $settingsStmt->execute(['default_workspace', 'last_opened_workspace']);
        while ($row = $settingsStmt->fetch(PDO::FETCH_ASSOC)) {
            $settings[$row['key']] = $row['value'];
        }
    } catch (Exception $e) {
        error_log('poznoteDeleteWorkspaceForGood: settings: ' . $e->getMessage());
    }

    $otherWs = $con->prepare('SELECT name FROM workspaces WHERE name != ? ORDER BY name LIMIT 1');
    $otherWs->execute([$name]);
    $nextWorkspace = (string)$otherWs->fetchColumn();

    // Files, attachments and snapshots of every note, trashed ones included
    $selectEntries = $con->prepare('SELECT id, attachments, type FROM entries WHERE workspace = ?');
    $selectEntries->execute([$name]);
    $entries = $selectEntries->fetchAll(PDO::FETCH_ASSOC);
    $entriesPath = rtrim((string)getEntriesPath(), DIRECTORY_SEPARATOR);
    foreach ($entries as $entry) {
        $id = (int)($entry['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        deleteNoteFilesForGood($id, $entry['attachments'] ?? '');
        // Both extensions, in case the type changed
        foreach (['.md', '.html'] as $extension) {
            $file = $entriesPath . DIRECTORY_SEPARATOR . $id . $extension;
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    // Free the note and folder share tokens in the master registry before the
    // rows go (ON DELETE CASCADE only removes the shared_notes / shared_folders rows)
    try {
        $tokStmt = $con->prepare('SELECT sn.note_id FROM shared_notes sn JOIN entries e ON e.id = sn.note_id WHERE e.workspace = ?');
        $tokStmt->execute([$name]);
        unregisterSharedLinksForNotes($con, $tokStmt->fetchAll(PDO::FETCH_COLUMN));
        $tokStmt = $con->prepare('SELECT sf.folder_id FROM shared_folders sf JOIN folders f ON f.id = sf.folder_id WHERE f.workspace = ?');
        $tokStmt->execute([$name]);
        unregisterSharedLinksForFolders($con, $tokStmt->fetchAll(PDO::FETCH_COLUMN));
    } catch (Exception $e) {
        error_log('poznoteDeleteWorkspaceForGood: share links: ' . $e->getMessage());
    }

    $con->prepare('DELETE FROM entries WHERE workspace = ?')->execute([$name]);

    // Files left in the entries folder by a missing or inconsistent row:
    // <id>.md / <id>.html with no note of that id any more
    try {
        if ($entriesPath !== '' && is_dir($entriesPath)) {
            $checkStmt = $con->prepare('SELECT COUNT(*) FROM entries WHERE id = ?');
            foreach (scandir($entriesPath) ?: [] as $file) {
                if (!is_string($file) || !preg_match('/^(\d+)\.(?:md|html)$/', $file, $m)) {
                    continue;
                }
                $checkStmt->execute([$m[1]]);
                if ((int)$checkStmt->fetchColumn() === 0) {
                    @unlink($entriesPath . DIRECTORY_SEPARATOR . $file);
                }
            }
        }
    } catch (Exception $e) {
        error_log('poznoteDeleteWorkspaceForGood: orphan files: ' . $e->getMessage());
    }

    // Folders, and the pictures of their Kanban boards
    try {
        $folderIdsStmt = $con->prepare('SELECT id FROM folders WHERE workspace = ?');
        $folderIdsStmt->execute([$name]);
        $folderIds = $folderIdsStmt->fetchAll(PDO::FETCH_COLUMN);
        $con->prepare('DELETE FROM folders WHERE workspace = ?')->execute([$name]);
        poznoteForgetKanbanBackgrounds($con, $dataUserId, $folderIds);
    } catch (Exception $e) {
        error_log('poznoteDeleteWorkspaceForGood: folders: ' . $e->getMessage());
    }

    // The accounts it was shared with lose it (master.db workspace_shares)
    deleteWorkspaceShares($ownerUserId, $name);

    try {
        if ($settings['default_workspace'] === $name) {
            // Back to "never chose", which opens each browser's own last
            // workspace (issue #1825)
            $con->prepare('DELETE FROM settings WHERE key = ?')->execute(['default_workspace']);
        }
        if ($settings['last_opened_workspace'] === $name && $nextWorkspace !== '') {
            $con->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)')->execute(['last_opened_workspace', $nextWorkspace]);
        }
    } catch (Exception $e) {
        error_log('poznoteDeleteWorkspaceForGood: workspace settings: ' . $e->getMessage());
    }

    $idStmt = $con->prepare('SELECT id FROM workspaces WHERE name = ?');
    $idStmt->execute([$name]);
    $workspaceId = $idStmt->fetchColumn();
    $con->prepare('DELETE FROM workspaces WHERE name = ?')->execute([$name]);

    poznoteForgetDeletedWorkspace($con, $dataUserId, $name, $workspaceId !== false ? (int)$workspaceId : null);

    return ['notes_deleted' => count($entries), 'next_workspace' => $nextWorkspace];
}
