<?php

// Show PHP errors in the browser only when POZNOTE_DEBUG is enabled;
// production instances log them instead of exposing paths and internals.
$poznoteDebug = filter_var($_ENV['POZNOTE_DEBUG'] ?? (getenv('POZNOTE_DEBUG') ?: '0'), FILTER_VALIDATE_BOOL);
ini_set('display_errors', $poznoteDebug ? '1' : '0');
ini_set('display_startup_errors', $poznoteDebug ? '1' : '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// Load functions to get the allowed embed hosts (lib/embed-providers.php).
// config.php comes with them, although auth.php below pulls it in anyway: the
// embed providers an administrator switched off are stored in master.db, which
// cannot be opened before config has run, and the frame-src built below would
// then always be the full shipped list.
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../config.php';

// Build CSP frame-src directive from the embed providers enabled on this
// instance: a provider an administrator switched off is refused by the browser
// here, as well as by the sanitiser that renders the note.
$frameSrcDomains = "'self'";
foreach (poznoteAllowedIframeDomains() as $domain) {
    $frameSrcDomains .= " https://{$domain}";
}

// Set security headers to mitigate XSS attacks
// Content-Security-Policy: Restrict where scripts can be loaded from
// (lib/script-policy.php). 'unsafe-inline' is for styles only.
// img-src blob: shows a pasted image from the file while it uploads
// (js/attachments.js); only this page's own scripts can mint a blob: URL.
header("Content-Security-Policy: default-src 'self'; " . poznoteScriptSrc() . "; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; font-src 'self' data:; connect-src 'self'; frame-src {$frameSrcDomains}; frame-ancestors 'self'; form-action 'self';");

// X-XSS-Protection: explicitly disabled — the legacy browser filter is deprecated
// and could itself introduce vulnerabilities; the CSP above handles XSS mitigation
header("X-XSS-Protection: 0");

// X-Content-Type-Options: Prevent MIME type sniffing
header("X-Content-Type-Options: nosniff");

// X-Frame-Options: Prevent clickjacking
header("X-Frame-Options: SAMEORIGIN");

// Referrer-Policy: Control referrer information
header("Referrer-Policy: strict-origin-when-cross-origin");

// Authentication check
require_once __DIR__ . '/../auth.php';
requireAuth();

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../version_helper.php';

// A sidebar click needs the note pane only. js/note-loader.js asks for it
// with this header; the page is then built as usual, but everything outside
// #right_col goes into a buffer that is dropped, and the two heaviest parts
// of the rest (the notes tree, the modals) are not rendered at all. Without
// the header the full page is served, unchanged.
$isRightColFragment = (($_SERVER['HTTP_X_POZNOTE_FRAGMENT'] ?? '') === 'right_col');
$rightColFragmentBufferLevel = 0;
if ($isRightColFragment) {
    ob_start('poznoteDiscardOutput');
    $rightColFragmentBufferLevel = ob_get_level();
}

require_once __DIR__ . '/../db_connect.php';

// First run of an account: hand the visitor over to the startup guide before
// building anything. The key is seeded 'pending' when the account database is
// created and welcome.php flips it to 'done', so this fires exactly once.
// Only a plain page load is diverted: a note-pane fragment or a POST would
// lose its payload to the redirect, and someone opening an account that is
// not theirs (a shared workspace, a granted account) owns no settings to
// walk through.
if (!$isRightColFragment
    && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && getSetting('welcome_setup', '') === 'pending'
    && !(function_exists('isActiveAccountOwnedByAuthenticatedUser')
        && !isActiveAccountOwnedByAuthenticatedUser())) {
    header('Location: welcome.php');
    exit;
}

// No scheduler: old snapshots (and the attachments only they keep) are
// expired for this user once a day, from here.
poznoteExpireAllSnapshotsOccasionally($con);

// Include new modular files
require_once __DIR__ . '/../page_init.php';
require_once __DIR__ . '/../search_handler.php';
require_once __DIR__ . '/../note_loader.php';
require_once __DIR__ . '/../favorites_handler.php';
require_once __DIR__ . '/../folders_display.php';

// GitHub Sync Logic
require_once __DIR__ . '/../GitSync.php';
$gitSync = new GitSync($con, $_SESSION['user_id'] ?? null);
$gitEnabled = GitSync::isEnabled() && $gitSync->isConfigured();
$isAdmin = function_exists('isCurrentUserAdmin') && isCurrentUserAdmin();
// All users with configured git can sync, except while looking at an account
// that is not their own (a workspace shared with them, an account granted to
// them): the repository, its settings and the sync itself belong to the
// account's owner, and GitSyncController refuses everyone else.
$showGitSync = $gitEnabled && (!function_exists('isActiveAccountOwnedByAuthenticatedUser') || isActiveAccountOwnedByAuthenticatedUser());
$gitProvider = function_exists('getGitProviderName') ? getGitProviderName($gitSync->getProvider()) : 'Git';

// Resolve the workspace when no parameter is present, without redirecting
// (a redirect costs a full extra round trip: auth + db_connect run twice).
// A replaceState snippet in <head> reflects the resolved workspace in the
// URL so client scripts that read it from location.search keep working.
$workspaceResolvedInternally = null;

// A ?note=<id> link may target a note of another workspace (links between
// workspaces, a link pasted without its workspace). Open the note in its own
// workspace instead of falling back to the latest note of the current one.
// Plain page loads only: a note-pane fragment is swapped into a page whose
// workspace cannot change, and a session confined to a shared workspace
// (auth.php) stays in it.
if (!$isRightColFragment
    && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && isset($_GET['note']) && is_string($_GET['note']) && ctype_digit($_GET['note'])
    && !(function_exists('isSharedWorkspaceScopeActive') && isSharedWorkspaceScopeActive())) {
    $noteWorkspaceStmt = $con->prepare('SELECT workspace FROM entries WHERE id = ? AND trash = 0');
    $noteWorkspaceStmt->execute([(int) $_GET['note']]);
    $noteWorkspace = $noteWorkspaceStmt->fetchColumn();
    if (is_string($noteWorkspace) && $noteWorkspace !== '') {
        $requestedWorkspace = isset($_GET['workspace']) && is_string($_GET['workspace']) ? $_GET['workspace'] : null;
        if ($requestedWorkspace === null) {
            $_GET['workspace'] = $noteWorkspace;
            $workspaceResolvedInternally = $noteWorkspace;
        } elseif ($requestedWorkspace !== $noteWorkspace) {
            $redirectQuery = $_GET;
            $redirectQuery['workspace'] = $noteWorkspace;
            header('Location: index.php?' . http_build_query($redirectQuery));
            exit;
        }
    }
}

// Same for a folder's board, ?kanban=<id> without a note (a link made by
// "Link to folder" carries no workspace, and the folder may have moved to
// another one): the board opens in its folder's workspace, so the tree next
// to it is that folder's tree.
if (!$isRightColFragment
    && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && !isset($_GET['note'])
    && isset($_GET['kanban']) && is_string($_GET['kanban']) && ctype_digit($_GET['kanban'])
    && !(function_exists('isSharedWorkspaceScopeActive') && isSharedWorkspaceScopeActive())) {
    $folderWorkspaceStmt = $con->prepare('SELECT workspace FROM folders WHERE id = ?');
    $folderWorkspaceStmt->execute([(int) $_GET['kanban']]);
    $folderWorkspace = $folderWorkspaceStmt->fetchColumn();
    if (is_string($folderWorkspace) && $folderWorkspace !== '') {
        $requestedWorkspace = isset($_GET['workspace']) && is_string($_GET['workspace']) ? $_GET['workspace'] : null;
        if ($requestedWorkspace === null) {
            $_GET['workspace'] = $folderWorkspace;
            $workspaceResolvedInternally = $folderWorkspace;
        } elseif ($requestedWorkspace !== $folderWorkspace) {
            $redirectQuery = $_GET;
            $redirectQuery['workspace'] = $folderWorkspace;
            header('Location: index.php?' . http_build_query($redirectQuery));
            exit;
        }
    }
}

// A workspace named in the URL that this account does not have (a stale
// link, a workspace since renamed or deleted, or one that was shared with
// this login and then unshared: login.php brings the person back to the same
// URL, in their own account) opens the account's usual workspace instead of
// an empty tree under a name that does not exist.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && isset($_GET['workspace']) && is_string($_GET['workspace'])
    && $_GET['workspace'] !== '' && $_GET['workspace'] !== '__last_opened__') {
    $requestedWorkspaceStmt = $con->prepare('SELECT COUNT(*) FROM workspaces WHERE name = ?');
    $requestedWorkspaceStmt->execute([$_GET['workspace']]);
    if ((int)$requestedWorkspaceStmt->fetchColumn() === 0) {
        unset($_GET['workspace']);
    }
}

if (!isset($_GET['workspace']) && !isset($_POST['workspace'])) {
    // Use getWorkspaceFilter() which handles the full priority logic:
    // 1. default_workspace if set to a specific workspace
    // 2. last_opened_workspace from database
    // 3. First available workspace as fallback
    $resolvedWorkspace = getWorkspaceFilter();

    if ($resolvedWorkspace && $resolvedWorkspace !== '') {
        $_GET['workspace'] = $resolvedWorkspace;
        $workspaceResolvedInternally = $resolvedWorkspace;
    }
}

// Save the currently opened workspace to database for "last opened" feature.
// Not for the partial refresh of a workspace switch (js/workspaces-create.js):
// the switch saved it already, and a refresh the browser abandoned still runs
// here, after the next switch maybe, and would put its workspace back
// (issue #1825).
if (isset($_GET['workspace']) && $_GET['workspace'] !== ''
    && ($_SERVER['HTTP_X_POZNOTE_WORKSPACE_REFRESH'] ?? '') !== '1') {
    saveLastOpenedWorkspace($_GET['workspace']);
}

// Initialization of workspaces and labels
initializeWorkspacesAndLabels($con);

// Initialize search parameters (explicit assignments; these variables are
// also used by the included templates such as notes_list.php)
$search_request = initializeSearchParams();
$search = $search_request['search'];
$tags_search = $search_request['tags_search'];
$created_from = $search_request['created_from'];
$created_to = $search_request['created_to'];
$note = $search_request['note'];
$folder_filter = $search_request['folder_filter'];
$workspace_filter = $search_request['workspace_filter'];
$preserve_notes = $search_request['preserve_notes'];
$preserve_tags = $search_request['preserve_tags'];
$search_combined = $search_request['search_combined'];

// Display workspace name (simplified logic)
$displayWorkspace = htmlspecialchars($workspace_filter, ENT_QUOTES);

// Git actions (rail Push/Pull buttons, auto-pull prompt) stay hidden in
// workspaces excluded from the Git sync scope. The buttons are still rendered
// (with the hidden attribute) because workspace switching happens client-side
// without a reload: js/icon-sidebar-toggle.js toggles them using the
// gitSyncedWorkspaces list from #poznote-config. '__last_opened__' is a
// transient value replaced by a client-side redirect, so it keeps the default
// visibility.
$currentWorkspaceSynced = ($workspace_filter === '' || $workspace_filter === '__last_opened__')
    || !$showGitSync
    || $gitSync->isWorkspaceSynced($workspace_filter);

// Load note-related data (res_right, default/current note folders)
// Ensure these variables exist for included templates
// When the URL targets a Kanban board (?kanban=<id>) without an explicit
// note, skip the latest-note fallback: the board is fetched client-side and
// the note would otherwise stay visible in the right column after a reload.
// blank=1 says the note pane is empty on purpose: every tab was closed, so
// the pane must stay empty instead of bringing the last opened note back
// with no tab to close it (issue #1462). js/tabs.js puts the flag in the URL
// when it empties the pane, and on the rail's Home link while nothing is open
// (js/icon-sidebar-toggle.js does it on the other pages, issue #1488).
$kanban_restore_id = intval($_GET['kanban'] ?? 0);
$blank_note_pane = ($_GET['blank'] ?? '') === '1';
if (($kanban_restore_id > 0 || $blank_note_pane) && empty($note)) {
    $note_load_result = [];
} else {
    $note_load_result = loadNoteData($con, $note, $workspace_filter);
    // A note the request named and found is an opened note, for page loads
    // and note-pane fragments alike: the next load that names none lands on
    // it (issue #1630). Notes restored from the DOM cache report themselves
    // through POST /notes/{id}/opened (js/note-loader.js).
    // Opened from the Recent notes section of the tree (js/note-loader.js
    // sends the header): the note keeps its place in the list.
    if ($note !== '' && !empty($note_load_result['res_right'])) {
        poznoteRememberOpenedNote($con, $note, $workspace_filter, ($_SERVER['HTTP_X_POZNOTE_KEEP_RECENT_ORDER'] ?? '') === '1');
    }
}
$default_note_folder = $note_load_result['default_note_folder'] ?? null;
$current_note_folder = $note_load_result['current_note_folder'] ?? null;
$res_right = $note_load_result['res_right'] ?? null;
// A ?note=<id> nobody can open: the page falls back to the last opened note,
// which alone looks like a plain reload, so it says so instead (js/ui.js
// toast, fired by js/note-loader.js).
$missing_note = $note_load_result['missing_note'] ?? null;
// The note the page lands on by itself: notes_list.php marks its row
$landing_note_id = $note_load_result['landing_note_id'] ?? null;

// Two counts over the same rows the notifications modal lists (everything
// triggered and not dismissed, see RemindersController::index): the total says
// whether the bell is shown at all, the unread one whether it is amber.
// js/notifications-modal.js keeps both in step from its polling afterwards.
$notifications_count = 0;
$notifications_total = 0;
try {
    if (isset($con)) {
        if (!empty($workspace_filter)) {
            $stmtNotif = $con->prepare("
                SELECT COUNT(*) AS total,
                       COALESCE(SUM(CASE WHEN n.is_read = 0 THEN 1 ELSE 0 END), 0) AS unread
                FROM notifications n
                LEFT JOIN entries e ON e.id = n.note_id AND e.trash = 0
                WHERE n.dismissed = 0 AND n.trigger_at <= datetime('now')
                  AND e.workspace = ?
            ");
            $stmtNotif->execute([$workspace_filter]);
        } else {
            $stmtNotif = $con->prepare("
                SELECT COUNT(*) AS total,
                       COALESCE(SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END), 0) AS unread
                FROM notifications
                WHERE dismissed = 0 AND trigger_at <= datetime('now')
            ");
            $stmtNotif->execute();
        }
        $notifRow = $stmtNotif->fetch(PDO::FETCH_ASSOC) ?: [];
        $notifications_total = (int)($notifRow['total'] ?? 0);
        $notifications_count = (int)($notifRow['unread'] ?? 0);
    }
} catch (Exception $e) {
    error_log('index: notifications count query failed: ' . $e->getMessage());
    $notifications_count = 0;
    $notifications_total = 0;
}

// Handle unified search
$using_unified_search = handleUnifiedSearch();

// Load all required settings in a single query for better performance
$settings = [
    'note_font_size' => '15',
    'sidebar_font_size' => '13',
    'sidebar_tree_indent' => '',
    'sidebar_tree_row_spacing' => '',
    'attachment_preview_size' => '',
    'center_note_content' => '0',
    'show_note_created' => false,
    'show_note_icons' => '1',
    'hide_folder_actions' => null,
    'note_list_sort' => 'updated_desc',
    'notes_without_folders_after_folders' => '1',
    'folder_icon_opens_kanban' => '0',
    'folder_count_parentheses' => '0',
    'code_block_word_wrap' => '1',
    'code_block_line_numbers' => '0',
    'code_block_collapsed_lines' => '5',
    'code_block_pinned_actions' => '',
    'markdown_split_card_view' => '1',
    'markdown_split_preview_left' => '0',
    'markdown_heading_underline' => '1',
    'markdown_editor_word_wrap' => '1',
    // Rich text (live rendering, syntax hidden) is where a Markdown note
    // opens when nothing was chosen, since 7.0 made every text note Markdown
    'markdown_live_editing' => '1',
    'markdown_colored' => '0',
    'markdown_colored_custom' => '',
    'attachment_previews_in_note' => '0',
    'attachments_show_inserted_images' => '0',
    'attachments_at_bottom' => '0',
    'attachments_single_line' => '0',
    'attachment_links_as_cards' => '0',
    'backlinks_at_bottom' => '0',
    'note_virtual_space' => '1',
    'note_link_preview' => '1',
    'default_image_border_no_padding' => '0',
    'spellcheck_html_notes' => '0',
    'note_autocapitalize' => '1',
    'highlight_current_folder_tree' => '0',
    'folder_tree_dim_level' => '',
    'markdown_default_view_mode' => 'rich',
    'markdown_new_note_view_mode' => 'rich',
    'markdown_live_show_syntax' => '0',
    'markdown_view_cycle' => 'live,rich,split',
    'sidebar_offline_marks' => '1',
    'favorites_sort' => POZNOTE_FAVORITES_SORT_DEFAULT,
    'favorites_icon_color' => '',
    'tab_follows_note' => '0',
    'sidebar_follow_note' => null,
    'sidebar_follow_note_cases' => null
];

try {
    $stmt = $con->query("SELECT key, value FROM settings WHERE key IN ('note_font_size', 'sidebar_font_size', 'sidebar_tree_indent', 'sidebar_tree_row_spacing', 'attachment_preview_size', 'center_note_content', 'show_note_created', 'show_note_icons', 'hide_folder_actions', 'note_list_sort', 'notes_without_folders_after_folders', 'folder_icon_opens_kanban', 'folder_count_parentheses', 'code_block_word_wrap', 'code_block_line_numbers', 'code_block_collapsed_lines', 'code_block_pinned_actions', 'markdown_split_card_view', 'markdown_split_preview_left', 'markdown_heading_underline', 'markdown_editor_word_wrap', 'markdown_live_editing', 'markdown_colored', 'markdown_colored_custom', 'attachment_previews_in_note', 'attachments_show_inserted_images', 'attachments_at_bottom', 'attachments_single_line', 'attachment_links_as_cards', 'backlinks_at_bottom', 'note_virtual_space', 'note_link_preview', 'default_image_border_no_padding', 'spellcheck_html_notes', 'note_autocapitalize', 'highlight_current_folder_tree', 'folder_tree_dim_level', 'markdown_default_view_mode', 'markdown_new_note_view_mode', 'markdown_live_show_syntax', 'markdown_view_cycle', 'sidebar_offline_marks', 'favorites_sort', 'favorites_icon_color', 'tab_follows_note', 'sidebar_follow_note', 'sidebar_follow_note_cases')");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $settings[$row['key']] = $row['value'];
    }
} catch (Exception $e) {
    // Use defaults if error
    error_log('index: settings query failed, using defaults: ' . $e->getMessage());
}

// Extract settings with proper defaults
$note_font_size = $settings['note_font_size'];
$sidebar_font_size = ($settings['sidebar_font_size'] !== '' && $settings['sidebar_font_size'] !== null) ? $settings['sidebar_font_size'] : '13';
// Step of one level of the notes tree, in px (lib/tree-indent.php,
// css/folders/content.css)
$sidebar_tree_indent = poznoteTreeIndent($settings['sidebar_tree_indent']);
// Space between the rows of the notes tree, in px (lib/tree-row-spacing.php,
// css/sidebar.css and css/drag-drop.css)
$sidebar_tree_row_spacing = poznoteTreeRowSpacing($settings['sidebar_tree_row_spacing']);
// Width of an attachment preview tile, in px (lib/attachment-preview-size.php),
// set from the attachment right-click menu (js/note-attachment-menu.js)
$attachment_preview_size = poznoteAttachmentPreviewSize($settings['attachment_preview_size']);

// Note max width as a CSS length. center_note_content stores a percentage of
// the note column ('60%'), '0' for full width, or legacy values: '1'/'true'
// (the old 800px default) and a bare number of pixels. 100% is full width too.
$width_value = trim((string)$settings['center_note_content']);
$center_note_content_enabled = poznoteSettingEnabled($width_value, false) && $width_value !== '100%';
$note_max_width = '800px';
if ($center_note_content_enabled && $width_value !== '1' && $width_value !== 'true') {
    if (preg_match('/^(\d{1,3})%$/', $width_value, $width_match)) {
        $note_max_width = (int)$width_match[1] . '%';
    } elseif (ctype_digit($width_value)) {
        $note_max_width = (int)$width_value . 'px';
    }
}

?>

<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(getUserLanguage(), ENT_QUOTES); ?>">

<head>
    <meta charset="utf-8"/>
    <meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1"/>
    <meta name="viewport" content="width=device-width, initial-scale=1, minimum-scale=1, maximum-scale=1, interactive-widget=resizes-content"/>
    <title><?php echo getPageTitle(); ?></title>
    <?php 
    // Cache version based on app version plus theme assets to force reload on theme changes.
    // The bundled js/*.js mtimes are folded in too: the index_js.php bundles are served
    // `immutable`, so a change to any bundled file must change this URL to be picked up.
    // Same for the css/*.css mtimes of the index_css.php bundles.
    require_once 'index_js.php';
    require_once 'index_css.php';
    $v = poznoteBuildAssetCacheVersion(getAppVersion());
    $indexJsVersion = poznoteGetIndexJsAssetVersion();
    if ($indexJsVersion !== '') {
        $v .= '-' . $indexJsVersion;
    }
    $indexCssVersion = poznoteGetIndexCssAssetVersion();
    if ($indexCssVersion !== '') {
        $v .= '-' . $indexCssVersion;
    }
    $v = rawurlencode($v);
    ?>
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="Poznote">
    <link rel="manifest" href="<?php echo htmlspecialchars(poznoteManifestHref('pwa/manifest.webmanifest?v=' . $v), ENT_QUOTES); ?>" crossorigin="use-credentials">
    <?php poznoteRenderBrandIcons('', $v); ?>
    <script src="js/theme-init.js?v=<?php echo $v; ?>"></script>
    <script<?php echo poznoteScriptNonceAttribute(); ?>>
    // Text sizes this browser keeps (note, tree, code blocks; the Font size
    // card of Settings, js/font-size-settings.js), set before the first
    // paint: applied by that script once the bundles ran, the note and the
    // tree came up at the default size and then grew or shrank under the eye.
    // Same values and defaults as its applyFontSizeToNotes(), which still
    // runs and finds nothing to change.
    (function () {
        try {
            var store = window.__poznoteUserStorage || window.localStorage;
            var root = document.documentElement.style;
            root.setProperty('--note-font-size', (store.getItem('note_font_size') || '15') + 'px');
            root.setProperty('--sidebar-font-size', (store.getItem('sidebar_font_size') || '13') + 'px');
            root.setProperty('--menus-font-size', (store.getItem('menus_font_size') || '14') + 'px');
            root.setProperty('--code-block-font-size', (store.getItem('code_block_font_size') || '15') + 'px');
            root.setProperty('--folder-path-font-size', (store.getItem('folder_path_font_size') || '13') + 'px');
            root.setProperty('--tags-font-size', (store.getItem('tags_font_size') || '13') + 'px');
            root.setProperty('--attachments-font-size', (store.getItem('attachments_font_size') || '13') + 'px');
            root.setProperty('--backlinks-font-size', (store.getItem('backlinks_font_size') || '14') + 'px');
            root.setProperty('--outline-font-size', (store.getItem('outline_font_size') || '14') + 'px');
        } catch (e) {
            // js/font-size-settings.js applies them once loaded
        }
    })();
    </script>
    <script src="js/session-guard.js?v=<?php echo $v; ?>"></script>
    <?php if ($workspaceResolvedInternally !== null): ?>
    <script<?php echo poznoteScriptNonceAttribute(); ?>>
        // The workspace was resolved server-side without a redirect; reflect
        // it in the URL for scripts that read it from location.search.
        (function () {
            try {
                // A missing parameter, or one naming a workspace the account
                // does not have, is replaced by the one actually open.
                var url = new URL(window.location.href);
                var resolved = <?php echo json_encode($workspaceResolvedInternally, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP); ?>;
                if (url.searchParams.get('workspace') !== resolved) {
                    url.searchParams.set('workspace', resolved);
                    history.replaceState(history.state, '', url);
                }
            } catch (_error) {
                console.debug('index: failed:', _error);
            }
        })();
    </script>
    <?php endif; ?>
    <script<?php echo poznoteScriptNonceAttribute(); ?>>
        (function () {
            try {
                var isDesktop = window.innerWidth > 800;
                var storedCollapsed = localStorage.getItem('outlineCollapsed');
                var shouldCollapseOutline = isDesktop && (storedCollapsed === null || storedCollapsed === 'true');

                if (shouldCollapseOutline) {
                    document.documentElement.classList.add('outline-collapsed');
                }
<?php if (!$res_right): ?>
                // No note in the pane: no outline either (issue #1494),
                // js/outline-panel.js keeps the class in step afterwards
                document.documentElement.classList.add('outline-no-note');
<?php endif; ?>

                // Docked AI chat panel, same idea: restore its open state and
                // width before the first paint so the note does not render
                // full width and then jump. js/ai-chat.js takes the state
                // over on DOMContentLoaded. Never restored on phones, where
                // the panel overlays the note.
                if (isDesktop && localStorage.getItem('aiChatOpen') === 'true') {
                    document.documentElement.classList.add('ai-chat-open');
                }
                var aiChatWidth = parseInt(localStorage.getItem('aiChatWidth'), 10);
                if (aiChatWidth >= 300 && aiChatWidth <= 700) {
                    document.documentElement.style.setProperty('--ai-chat-width', aiChatWidth + 'px');
                }

                // Widths the notes column and the outline were dragged to:
                // set before the first paint, so a page opened with non
                // default widths does not paint at the default ones and then
                // jump. Same keys and bounds as js/resize-column.js and
                // js/outline-panel.js, which take them over afterwards.
                var leftColWidth = parseInt(localStorage.getItem('leftColWidth'), 10);
                if (leftColWidth >= 200 && leftColWidth <= 800) {
                    document.documentElement.style.setProperty('--left-col-width', leftColWidth + 'px');
                }
                var outlineWidth = parseInt(localStorage.getItem('outlineWidth'), 10);
                if (outlineWidth >= 200 && outlineWidth <= 500) {
                    document.documentElement.style.setProperty('--outline-width', outlineWidth + 'px');
                }
            } catch (_error) {
                // Ignore localStorage access errors during early paint.
                console.debug('index: failed:', _error);
            }
        })();
    </script>
    <?php if ($res_right && $note === ''): ?>
    <style>html.landing-note-pending #right_col > * { visibility: hidden; }</style>
    <script<?php echo poznoteScriptNonceAttribute(); ?>>
        // The URL named no note, so the pane holds the last opened one (issue
        // #1630). A stored tab state with no tab means every tab was closed:
        // js/tabs.js empties the pane again once the deferred bundle runs, and
        // the note would flash until then (issue #1644). Hide it before the
        // first paint; tabs.js lifts the class, the load handler is a fallback.
        (function () {
            // No tabs at 800px and below (js/tabs.js): the stored state is
            // frozen there and never empties the pane.
            if (window.innerWidth <= 800) return;
            try {
                var key = window.__poznoteTabsStorageKey(<?php echo json_encode($workspace_filter, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP); ?>);
                var stored = JSON.parse(localStorage.getItem(key) || 'null');
                if (!stored || !Array.isArray(stored.tabs) || stored.tabs.length !== 0) return;
                var root = document.documentElement;
                root.classList.add('landing-note-pending', 'outline-no-note');
                window.addEventListener('load', function () {
                    root.classList.remove('landing-note-pending');
                });
            } catch (_error) {
                console.debug('index: landing note check failed:', _error);
            }
        })();
    </script>
    <?php endif; ?>
    <script src="pwa/pwa.js?v=<?php echo $v; ?>" defer></script>
    <script<?php echo poznoteScriptNonceAttribute(); ?>>window.ALLOWED_IFRAME_DOMAINS = <?php echo json_encode(poznoteAllowedIframeDomains()); ?>;</script>
    <?php // What a reader sees in place of an embed this instance refuses (js/embeds.js). ?>
    <script<?php echo poznoteScriptNonceAttribute(); ?>>window.POZNOTE_EMBED_BLOCKED = <?php echo json_encode([
        'title' => t('embeds.blocked.title', [], 'Embedded content blocked'),
        'detail' => t('embeds.blocked.detail_admin', [], 'This instance does not allow embedded content from {{host}}. An administrator can allow it again in Settings, Admin Tools, Embeds.'),
        'open' => t('attachments.page.open_in_new_tab', [], 'Open in new tab'),
    ]); ?>;</script>
    <meta name="color-scheme" content="dark light">
    <!-- Modular CSS served as two concatenated bundles (see index_css.php).
         css/index-mobile.css stays a separate media-scoped link between the two
         groups to preserve the cascade order of the original stylesheets. -->
    <link type="text/css" rel="stylesheet" href="index_css.php?group=core&v=<?php echo $v; ?>"/>
    <link rel="stylesheet" href="css/index-mobile.css?v=<?php echo $v; ?>" media="(max-width: 800px)">
    <link type="text/css" rel="stylesheet" href="index_css.php?group=modals&v=<?php echo $v; ?>"/>
    <!-- Dark-mode stylesheets are served concatenated (same order as the css/dark-mode/ sources) -->
    <link type="text/css" rel="stylesheet" href="dark_mode_css.php?v=<?php echo $v; ?>"/>
    <link type="text/css" rel="stylesheet" href="js/katex/katex.min.css?v=<?php echo $v; ?>"/>
    <style>:root { --note-font-size: <?php echo htmlspecialchars($note_font_size, ENT_QUOTES); ?>px; --sidebar-font-size: <?php echo htmlspecialchars($sidebar_font_size, ENT_QUOTES); ?>px; --pz-tree-indent: <?php echo (int)$sidebar_tree_indent; ?>px; --pz-tree-row-spacing: <?php echo (int)$sidebar_tree_row_spacing; ?>px; --pz-attachment-preview-size: <?php echo (int)$attachment_preview_size; ?>px; --note-max-width: <?php echo htmlspecialchars($note_max_width, ENT_QUOTES); ?>; }</style>
    <?php poznoteRenderUiCustomizationBootstrap(); ?>
    <?php poznoteRenderToolbarIconColorsBootstrap(); ?>
    <!-- Editor/toolbar modules served as one concatenated deferred bundle
         (see index_js.php). The js/*.js files stay the source of truth. -->
    <!-- The translation dictionary, ahead of every deferred bundle so that
         window.t() answers in the account's language from their first line
         (public/i18n_js.php) -->
    <script defer src="<?php echo htmlspecialchars(poznoteI18nScriptUrl(getUserLanguage()), ENT_QUOTES); ?>"></script>
    <script defer src="index_js.php?group=head&v=<?php echo $v; ?>"></script>
    <script defer src="js/codemirror-dist/markdown-codemirror.iife.js?v=<?php echo $v; ?>"></script>
    <!-- Mermaid (2.7 MB) and KaTeX are loaded on demand by js/lazy-libs.js, only
         when a note actually contains a diagram or a math element -->
    <script defer src="js/lazy-libs.js?v=<?php echo $v; ?>"></script>
    <link type="text/css" rel="stylesheet" href="css/syntax-highlight.css?v=<?php echo $v; ?>"/>
    <script defer src="js/highlight/highlight.min.js?v=<?php echo $v; ?>"></script>
    <script defer src="js/highlight/powershell.min.js?v=<?php echo $v; ?>"></script>
    <script defer src="js/hljs-config-languages.js?v=<?php echo $v; ?>"></script>
    <script defer src="js/syntax-highlight.js?v=<?php echo $v; ?>"></script>

</head>

<?php
// Build body classes from previously loaded settings
$extra_body_classes = '';
$show_note_created_setting = poznoteSettingEnabled($settings['show_note_created'], false);
$show_note_icons_setting = poznoteSettingEnabled($settings['show_note_icons'], true);
if ($show_note_created_setting) {
    $extra_body_classes .= ' show-note-created';
}
if (poznoteSettingEnabled($settings['hide_folder_actions'], true)) {
    $extra_body_classes .= ' folder-actions-always-visible';
}
// A click on a folder icon in the tree opens its Kanban view instead of the
// icon picker (issue 1566, js/notes-list-events.js)
$folder_icon_opens_kanban = poznoteSettingEnabled($settings['folder_icon_opens_kanban'], false);
if ($folder_icon_opens_kanban) {
    $extra_body_classes .= ' folder-icon-opens-kanban';
}
// Folder counts of the tree as "(12)" instead of a pill
// (css/folders/headers-toggles.css)
if (poznoteSettingEnabled($settings['folder_count_parentheses'], false)) {
    $extra_body_classes .= ' folder-count-parentheses';
}
if ($center_note_content_enabled) {
    $extra_body_classes .= ' center-note-content';
}
if (!poznoteSettingEnabled($settings['code_block_word_wrap'], true)) {
    $extra_body_classes .= ' code-block-no-wrap';
}
if (poznoteSettingEnabled($settings['code_block_line_numbers'], false)) {
    $extra_body_classes .= ' code-block-line-numbers';
}
// How much of its listing a folded code block keeps on screen
// (css/components/code-block-fold.css reads the custom property, and
// js/copy-code-on-focus.js the data attribute to know which blocks are worth
// a chevron). 0 means a folded block shows none of its code.
$code_block_collapsed_lines = poznoteCodeBlockCollapsedLines($settings['code_block_collapsed_lines']);
$code_block_collapsed_style = '--pz-code-collapsed-lines: ' . $code_block_collapsed_lines . '; ';
// The controls of a code block's "..." menu shown outside it too
// (css/code-blocks.css, css/markdown.css read <body data-code-block-pins>),
// and whether this session may change that (the pin of each entry writes an
// account setting, which someone looking at another account cannot)
$code_block_pins = implode(' ', poznoteCodeBlockPinnedActions($settings['code_block_pinned_actions']));
$code_block_pins_editable = !function_exists('isActiveAccountOwnedByAuthenticatedUser') || isActiveAccountOwnedByAuthenticatedUser();
// Dims the notes list outside the folder hierarchy being worked in
// (css/folders/tree-highlight.css)
$folder_tree_dim_style = '';
if (poznoteSettingEnabled($settings['highlight_current_folder_tree'], false)) {
    $extra_body_classes .= ' highlight-folder-tree';
    // How much the rest of the list fades, as a percentage picked on the
    // slider in the settings modal. Out of range or never set falls back to
    // the stylesheet default.
    $folder_tree_dim_level = (int)$settings['folder_tree_dim_level'];
    if ($folder_tree_dim_level >= POZNOTE_FOLDER_TREE_DIM_MIN && $folder_tree_dim_level <= POZNOTE_FOLDER_TREE_DIM_MAX) {
        $folder_tree_dim_style = '--folder-tree-dim-opacity: ' . number_format((100 - $folder_tree_dim_level) / 100, 2, '.', '') . '; ';
    }
}
if (poznoteSettingEnabled($settings['markdown_split_card_view'], true)) {
    $extra_body_classes .= ' markdown-split-card-view';
}
if (poznoteSettingEnabled($settings['markdown_split_preview_left'], false)) {
    $extra_body_classes .= ' markdown-split-preview-left';
}
// Line under the H1 and H2 of a markdown note (discussion 1589), css/markdown.css
if (!poznoteSettingEnabled($settings['markdown_heading_underline'], true)) {
    $extra_body_classes .= ' markdown-no-heading-underline';
}
// Long lines of the Markdown editor stay on one line and scroll sideways
// (discussion 1623), read by js/markdown-editor.js
if (!poznoteSettingEnabled($settings['markdown_editor_word_wrap'], true)) {
    $extra_body_classes .= ' markdown-editor-no-wrap';
}
// The note's attachments on one line that slides sideways (css/notes/attachments-row.css,
// js/attachments-row-scroll.js)
if (poznoteSettingEnabled($settings['attachments_single_line'], false)) {
    $extra_body_classes .= ' attachments-single-line';
}
// Preview of a linked note on hover, on unless switched off (js/note-link-preview.js)
if (!poznoteSettingEnabled($settings['note_link_preview'], true)) {
    $extra_body_classes .= ' note-link-preview-off';
}
// Empty room under the last line of a note (discussion 1564), css/notes/noteentry.css
if (poznoteSettingEnabled($settings['note_virtual_space'], true)) {
    $extra_body_classes .= ' note-virtual-space';
}
// Mode markdown notes with content open in (js/markdown-view-modes.js reads
// it from <body data-markdown-default-mode>). 'last' follows the mode last
// used on any note, which is how every note opened before this setting.
$markdown_default_view_mode = trim((string)$settings['markdown_default_view_mode']);
// Never chosen in Settings: the Rich text view (7.0).
if (!in_array($markdown_default_view_mode, ['preview', 'edit', 'live', 'rich', 'split', 'last'], true)) {
    $markdown_default_view_mode = 'rich';
}
// Mode a new, empty markdown note opens in: split view, the editor, or one
// of the two live views, which is then turned on (a phone has no split view
// and gets the editor instead): <body data-markdown-new-note-mode>
$markdown_new_note_view_mode = trim((string)$settings['markdown_new_note_view_mode']);
// Never chosen in Settings: the Rich text view (7.0).
if (!in_array($markdown_new_note_view_mode, ['split', 'edit', 'live', 'rich'], true)) {
    $markdown_new_note_view_mode = 'rich';
}
// Live rendering in the Markdown editor (discussion 1582): read from <body
// data-markdown-live-editing> by js/markdown-editor.js
$markdown_live_editing = poznoteSettingEnabled($settings['markdown_live_editing'], true);
// Browser spell checker in the notes: the Markdown editor reads <body
// data-spellcheck> (js/markdown-editor.js)
$spellcheck_notes = poznoteSettingEnabled($settings['spellcheck_html_notes'], false);
// Auto-capitalisation (discussion 1793): asks a phone keyboard for a capital
// after ". " and at a new line, in the note body and the task fields. On by
// default, only a stored "0" turns it off. The Markdown editor and the task
// fields read <body data-autocapitalize>
$note_autocapitalize = poznoteSettingEnabled($settings['note_autocapitalize'], true);
// Which of the two live views the account is in: "Live preview" (the syntax
// comes back under the caret) or "Rich text" (it never does, and typed text
// is never read as Markdown). Chosen from the note's view button, kept here:
// <body data-markdown-live-syntax>, read by the editor bundle
$markdown_live_show_syntax = poznoteSettingEnabled($settings['markdown_live_show_syntax'], false);
// Views the view button of a Markdown note goes through after the classic
// one (discussion 1677), "live,rich,split" or a part of it, "none" for none:
// <body data-markdown-view-cycle>, read by js/markdown-view-modes.js
$markdown_view_cycle = trim((string)$settings['markdown_view_cycle']);
if ($markdown_view_cycle !== 'none' && !preg_match('/^(live|rich|split)(,(live|rich|split))*$/', $markdown_view_cycle)) {
    $markdown_view_cycle = 'live,rich,split';
}
// Colored markdown ('0' = off, 'custom' = per-element colors chosen by the
// user): body class + --mdc-* colours, lib/markdown-colored.php (diary.php
// builds its <body> the same way for the journal view)
$markdown_colored_style = '';
if (poznoteMarkdownColoredEnabled($settings['markdown_colored'])) {
    $extra_body_classes .= ' markdown-colored';
    $markdown_colored_style = poznoteMarkdownColoredStyle($settings['markdown_colored'], $settings['markdown_colored_custom']);
}
$attachment_previews_in_note_setting = poznoteSettingEnabled($settings['attachment_previews_in_note'], false);
$attachments_at_bottom_setting = poznoteSettingEnabled($settings['attachments_at_bottom'], false);
// Images inserted in the note are attachments too, hidden by default from the
// attachment lists so that they do not bury the other files
$attachments_show_inserted_images_setting = poznoteSettingEnabled($settings['attachments_show_inserted_images'], false);
// "Link to attachment" inserts a card instead of a plain link (js/attachments.js)
$attachment_links_as_cards_setting = poznoteSettingEnabled($settings['attachment_links_as_cards'], false);
$backlinks_at_bottom_setting = poznoteSettingEnabled($settings['backlinks_at_bottom'], false);
// The one sort order of the tree (#1442), stepped through by the button at the
// top of the notes list. src/lib/note-sort.php holds the modes and the
// comparators; the SQL below only pre-orders the rows, organizeNotesByFolder()
// and sortFolders() decide what the sidebar shows.
$note_list_sort_type = poznoteNormalizeNoteSort($settings['note_list_sort']);
// Folders, all notes or notes by date: this browser's choice, which narrows
// the orders on offer (lib/tree-view.php). The account's setting is not touched.
$tree_view = poznoteRememberTreeView((int)(getAuthenticatedUserId() ?? 0));
$note_list_sort_type = poznoteTreeViewSortMode($tree_view, $note_list_sort_type);
// Favorites keeps an order and a star colour of its own, set from its
// right-click menu (notes_list.php, js/favorites-menu.js)
$favorites_sort_type = poznoteNormalizeFavoritesSort($settings['favorites_sort']);
$favorites_icon_color = preg_match('/^#[0-9a-f]{6}$/i', (string)$settings['favorites_icon_color']) ? (string)$settings['favorites_icon_color'] : '';
$notes_without_folders_after = poznoteSettingEnabled($settings['notes_without_folders_after_folders'], true);

$folder_null_case = $notes_without_folders_after ? '1' : '0';
$folder_case = $notes_without_folders_after ? '0' : '1';

$allowed_sorts = [
    'updated_desc' => "CASE WHEN folder_id IS NULL THEN $folder_null_case ELSE $folder_case END, folder, updated DESC",
    'updated_folders_desc' => "CASE WHEN folder_id IS NULL THEN $folder_null_case ELSE $folder_case END, folder, updated DESC",
    'created_desc' => "CASE WHEN folder_id IS NULL THEN $folder_null_case ELSE $folder_case END, folder, created DESC",
    'heading_asc'  => "folder, heading COLLATE NOCASE ASC",
    // Drag-and-drop order: unplaced notes (display_order 0) first, newest
    // update first, then the saved positions (see poznoteComparePlacedOrder)
    'manual'       => "CASE WHEN folder_id IS NULL THEN $folder_null_case ELSE $folder_case END, folder, CASE WHEN display_order > 0 THEN 1 ELSE 0 END, display_order, updated DESC"
];

$note_list_order_by = $allowed_sorts[$note_list_sort_type];

// Set body classes
$body_classes = trim($extra_body_classes);
// Per-user CSS variables that cannot live in a stylesheet
$body_inline_style = trim($folder_tree_dim_style . $code_block_collapsed_style . $markdown_colored_style);
// "What's new" popup (js/whats-new.js): asked for only when this user's last
// seen version is not the installed one, the API then decides what to show
$whats_new_pending = getSetting('whats_new_seen_version', '') !== getAppVersion();
// Preview for whoever works on the popup: with an empty file named
// whats_new_preview in the data directory, it opens at every load with the
// notes of the latest versions, and nothing is recorded as seen. A version
// number written in the file shows everything released after that version.
$whats_new_preview_file = __DIR__ . '/../data/whats_new_preview';
$whats_new_preview = is_file($whats_new_preview_file);
$whats_new_preview_since = $whats_new_preview ? trim((string)@file_get_contents($whats_new_preview_file)) : '';
?>

<body<?php echo $body_classes ? ' class="' . htmlspecialchars($body_classes, ENT_QUOTES) . '"' : ''; ?><?php echo $body_inline_style ? ' style="' . htmlspecialchars($body_inline_style, ENT_QUOTES) . '"' : ''; ?> data-workspace="<?php echo htmlspecialchars($workspace_filter, ENT_QUOTES); ?>" data-code-collapsed-lines="<?php echo (int)$code_block_collapsed_lines; ?>" data-code-block-pins="<?php echo htmlspecialchars($code_block_pins, ENT_QUOTES); ?>" data-code-block-pins-editable="<?php echo $code_block_pins_editable ? '1' : '0'; ?>" data-markdown-default-mode="<?php echo htmlspecialchars($markdown_default_view_mode, ENT_QUOTES); ?>" data-markdown-new-note-mode="<?php echo htmlspecialchars($markdown_new_note_view_mode, ENT_QUOTES); ?>" data-markdown-live-editing="<?php echo $markdown_live_editing ? '1' : '0'; ?>" data-markdown-live-syntax="<?php echo $markdown_live_show_syntax ? '1' : '0'; ?>" data-markdown-view-cycle="<?php echo htmlspecialchars($markdown_view_cycle, ENT_QUOTES); ?>" data-spellcheck="<?php echo $spellcheck_notes ? '1' : '0'; ?>" data-spellcheck-lang="<?php echo htmlspecialchars(getUserLanguage(), ENT_QUOTES); ?>" data-autocapitalize="<?php echo $note_autocapitalize ? 'sentences' : 'off'; ?>"<?php echo $whats_new_preview ? ' data-whats-new="preview" data-whats-new-since="' . htmlspecialchars($whats_new_preview_since, ENT_QUOTES) . '"' : ($whats_new_pending ? ' data-whats-new="1"' : ''); ?>>
    <script<?php echo poznoteScriptNonceAttribute(); ?>>
    // Notes column hidden by its chevron: the class goes on <body> before the
    // column paints, otherwise it paints open and then slides shut (its width
    // has a transition). js/resize-column.js owns the state afterwards.
    try {
        if (localStorage.getItem('sidebarCollapsed') === 'true') {
            document.body.classList.add('sidebar-collapsed');
        }
    } catch (_error) {
        console.debug('index: sidebar collapsed state failed:', _error);
    }
    </script>
    <?php // Icon scale, kept by this browser: loaded here, not in the deferred
          // bundle, so its style is in place before the first paint. Not in
          // <head>: the style it appends there must come after every
          // stylesheet of <head>, whose !important sizes it overrides. ?>
    <script src="<?php echo htmlspecialchars(poznoteAsset('js/index-icon-scale-settings.js'), ENT_QUOTES); ?>"></script>
    <script<?php echo poznoteScriptNonceAttribute(); ?>>
    (function () {
        try {
            if (!window.sessionStorage || sessionStorage.getItem('poznote_create_page_loading') !== '1') {
                return;
            }

            document.body.classList.add('note-creation-is-loading');

            if (document.getElementById('note-creation-loading-modal')) {
                return;
            }

            var modal = document.createElement('div');
            modal.id = 'note-creation-loading-modal';
            modal.className = 'note-creation-loading-modal';
            modal.setAttribute('role', 'dialog');
            modal.setAttribute('aria-modal', 'true');
            modal.setAttribute('aria-label', <?php echo json_encode(t('common.loading', [], 'Loading...'), JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP); ?>);

            var dialog = document.createElement('div');
            dialog.className = 'note-creation-loading-dialog';

            var content = document.createElement('div');
            content.className = 'note-creation-loading-content';
            content.setAttribute('role', 'status');
            content.setAttribute('aria-live', 'polite');

            var icon = document.createElement('i');
            icon.className = 'lucide lucide-loader-2 lucide-spin';
            icon.setAttribute('aria-hidden', 'true');

            var label = document.createElement('span');
            label.textContent = <?php echo json_encode(t('common.loading', [], 'Loading...'), JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP); ?>;

            content.appendChild(icon);
            content.appendChild(label);
            dialog.appendChild(content);
            modal.appendChild(dialog);
            document.body.appendChild(modal);
        } catch (error) {
            console.debug('index: failed:', error);
        }
    })();
    </script>
    <div id="save-indicator" class="save-indicator" style="display: none;"></div>
    
    <!-- Global configuration (CSP compliant) -->
    <?php
    // Speech to text, resolved the way the AI assistant is further down: a
    // personal server when the administrator allows one, otherwise the
    // instance one this profile was granted access to.
    require_once __DIR__ . '/../stt_config.php';
    $sttConfig = poznoteResolveSttConfig($con, (int)(getAuthenticatedUserId() ?? 0));
    $sttEnabled = $sttConfig['available'];
    ?>
    <script type="application/json" id="poznote-config"><?php
        echo json_encode([
            'gitSyncAutoPush' => ($showGitSync && $gitSync->isAutoPushEnabled()),
            'gitSyncedWorkspaces' => ($showGitSync ? $gitSync->getSyncedWorkspaces() : null),
            'gitProvider' => $gitProvider,
            'dateTimeFormat' => getUserDateTimeFormat(),
            'inlineAttachmentPreviews' => $attachment_previews_in_note_setting,
            'attachmentsAtBottom' => $attachments_at_bottom_setting,
            'showInsertedImageAttachments' => $attachments_show_inserted_images_setting,
            'attachmentLinksAsCards' => $attachment_links_as_cards_setting,
            'attachmentPreviewSize' => [
                'value' => (int)$attachment_preview_size,
                'min' => POZNOTE_ATTACHMENT_PREVIEW_SIZE_MIN,
                'max' => POZNOTE_ATTACHMENT_PREVIEW_SIZE_MAX,
                'default' => POZNOTE_ATTACHMENT_PREVIEW_SIZE_DEFAULT,
            ],
            'backlinksAtBottom' => $backlinks_at_bottom_setting,
            'defaultImageBorderNoPadding' => poznoteSettingEnabled($settings['default_image_border_no_padding'], false),
            'archiveWorkspace' => POZNOTE_ARCHIVE_WORKSPACE,
            // Gates the Transcribe button of Record audio and the Transcribe action on
            // audio attachments (js/speech-to-text.js). The endpoint checks the
            // same thing again: this only decides what is offered.
            'speechToText' => $sttEnabled,
            // Preselected in the dialog's language menu, which can override it
            // for one recording; empty means the server detects the language
            'speechToTextLanguage' => $sttEnabled ? (string)$sttConfig['language'] : '',
            'speechToTextMaxSeconds' => poznoteSttMaxRecordingSeconds(),
            // The tab takes the title and the icon of the open note
            // (js/tab-follows-note.js), off by default
            'tabFollowsNote' => poznoteSettingEnabled($settings['tab_follows_note'] ?? '0', false),
            // When the tree opens the folders of the note shown and scrolls
            // to its row (lib/tree-follow.php, js/tree-follow-note.js and
            // requestTreeRevealFor() of js/utils-folder-tree.js)
            'treeFollowCases' => poznoteTreeFollowCases($settings['sidebar_follow_note_cases'] ?? null, $settings['sidebar_follow_note'] ?? null),
            // The note the address named and that could not be opened
            'missingNote' => $missing_note === null ? null : [
                'id' => $missing_note['id'],
                'message' => $missing_note['trashed']
                    ? t('index.note.missing_trashed', ['id' => $missing_note['id']], 'The address you opened points to note #{{id}}, which is in the trash. Restore it to open it again.')
                    : t('index.note.missing', ['id' => $missing_note['id']], 'The address you opened points to note #{{id}}, which does not exist or was deleted.'),
            ]
        ], JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?: '{}';
    ?></script>
    <!-- js/error-handler.js is bundled as the first file of index_js.php?group=app -->

    <!-- Workspace data for JavaScript (CSP compliant) -->
    <script type="application/json" id="workspace-display-map-data"><?php
        $display_map = generateWorkspaceDisplayMap($workspaces, $labels);
        echo json_encode($display_map, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?: '{}';
    ?></script>
    <?php if ($workspace_filter === '__last_opened__'): ?>
    <script type="application/json" id="workspace-last-opened-flag">true</script>
    <?php endif; ?>

    <?php
    if (!$isRightColFragment) {
        include __DIR__ . '/../modals.php';
        // 7.0: once, after the update converted this account's notes
        include __DIR__ . '/../modals/conversion_notice_modal.php';
    }
    ?>

    <?php
    // AI assistant availability (used for the icon sidebar button and the
    // chat panel below)
    require_once __DIR__ . '/../users/db_master.php';
    require_once __DIR__ . '/../ai_config.php';
    // Either the user's own configuration (ai_settings_user.php) or the
    // instance one, which is opt-in per user (see the allowed-users list in
    // ai_settings.php).
    $aiChatConfig = poznoteResolveAiChatConfig($con, (int)(getAuthenticatedUserId() ?? 0));
    // Its tools write to the workspace, which a read-only share refuses
    $aiChatEnabled = $aiChatConfig['available'] && !(function_exists('isSharedWorkspaceReadOnly') && isSharedWorkspaceReadOnly());

    // Icon-only left rail. The navigation entries
    // live in icon_sidebar.php so every page shows the same list; the buttons
    // below are appended here because their handlers only exist on this page.
    $iconSidebarWorkspace = ($workspace_filter !== '' && $workspace_filter !== '__last_opened__') ? $workspace_filter : '';
    // Notifications live in the sidebar header instead (next to the create
    // button), and the AI assistant toggle in the floating stack at the
    // bottom-right of the page (ui_customization_panel.php).
    $iconSidebarExtraItems = [];
    if ($showGitSync) {
        $iconSidebarExtraItems[] = ['id' => 'iconSidebarGitPushBtn', 'gitAction' => 'push', 'icon' => 'lucide-upload', 'label' => 'Push', 'hidden' => !$currentWorkspaceSynced];
        $iconSidebarExtraItems[] = ['id' => 'iconSidebarGitPullBtn', 'gitAction' => 'pull', 'icon' => 'lucide-download', 'label' => 'Pull', 'hidden' => !$currentWorkspaceSynced];
    }
    ?>
    <!-- ICON SIDEBAR (dashboard topbar actions, icons only) -->
    <?php include __DIR__ . '/../icon_sidebar.php'; ?>

    <!-- LEFT COLUMN -->
    <div id="left_col">
        
    <?php
    // Construction des conditions de recherche sécurisées
    $search_conditions = buildSearchConditions($search, $tags_search, $folder_filter, $workspace_filter, $search_combined, $created_from, $created_to, $con);
    $where_clause = $search_conditions['where_clause'];
    $sql_params = $search_conditions['search_params'];
    appendNoteAgeFilter($where_clause, $sql_params, getNoteAgeFilterDays($con));
    
    // Secure prepared queries
    // A shortcut without its own icon inherits the icon of the note it links to,
    // and the title colour too: opening it opens that note, whose title menu
    // set the colour.
    $query_left_secure = "SELECT id, heading, folder, folder_id, favorite, offline, created, updated, type, linked_note_id, reminder_at, display_order, tags, "
        . "COALESCE(NULLIF(icon, ''), (SELECT o.icon FROM entries o WHERE o.id = entries.linked_note_id)) AS icon, "
        . "CASE WHEN NULLIF(icon, '') IS NULL AND linked_note_id IS NOT NULL THEN (SELECT o.icon_color FROM entries o WHERE o.id = entries.linked_note_id) ELSE icon_color END AS icon_color, "
        . "COALESCE(NULLIF(title_color, ''), (SELECT o.title_color FROM entries o WHERE o.id = entries.linked_note_id)) AS title_color "
        . "FROM entries WHERE $where_clause ORDER BY " . $note_list_order_by;
    $query_right_secure = "SELECT * FROM entries WHERE $where_clause ORDER BY updated DESC LIMIT 1";
    ?>

        
    <?php
    // Account rows only exist where there is a choice of account: the signed-in
    // person can open several of them (their own plus grants from Admin >
    // User Management). The active one then heads the notes list as a
    // collapsible row with its name (notes_list.php), carrying the
    // "Expand all folders" button at its end, and the others are listed in a
    // block under its tree, on the plain tree only: a search or a folder view
    // scopes the list to the active account. With a single account the tree is
    // not named at all (issue #1436). A workspace shared with the signed-in
    // person (auth.php, shared workspace scope) is headed by its owner's name
    // the same way, since the tree shown is that account's.
    $otherAccountProfiles = [];
    $activeAccountProfile = null;
    $showAccountRows = false;
    $isSharedWorkspaceScope = function_exists('isSharedWorkspaceScopeActive') && isSharedWorkspaceScopeActive();
    // Display preferences belong to the account they are stored in: someone
    // looking at another account (a shared workspace, a granted account)
    // cannot change them, so the controls that write them are not shown.
    $canWriteAccountSettings = !function_exists('isActiveAccountOwnedByAuthenticatedUser') || isActiveAccountOwnedByAuthenticatedUser();
    // Empty unless several accounts are reachable, see
    // getSwitchableAccountProfiles().
    $switchableProfiles = function_exists('getSwitchableAccountProfiles') ? getSwitchableAccountProfiles() : [];
    $activeAccountProfile = function_exists('getCurrentUser') ? getCurrentUser() : null;
    if ((!empty($switchableProfiles) || $isSharedWorkspaceScope) && is_array($activeAccountProfile) && (string)($activeAccountProfile['username'] ?? '') !== '') {
        $showAccountRows = true;
    } else {
        $activeAccountProfile = null;
    }
    $isPlainTree = empty($search) && empty($tags_search) && empty($created_from) && empty($created_to) && empty($folder_filter);
    if ($isPlainTree && !empty($switchableProfiles)) {
        // The active account heads the list, the others follow in one
        // order (the login's own first, then by name, see
        // getUserAccessibleProfiles()).
        $activeAccountId = (int)(getCurrentUserId() ?? 0);
        foreach ($switchableProfiles as $accountProfile) {
            if ((int)$accountProfile['id'] !== $activeAccountId) {
                $otherAccountProfiles[] = $accountProfile;
            }
        }
    }
    $expandFoldersButton = '<button type="button" class="sidebar-folder-toggle" id="sidebarExpandFoldersBtn" data-action="toggle-all-folders" title="' . t_h('sidebar.expand_all_folders', [], 'Expand all folders') . '" aria-label="' . t_h('sidebar.expand_all_folders', [], 'Expand all folders') . '">'
        . '<i class="lucide lucide-chevron-down"></i>'
        . '</button>';

    // View options menu of the tree: one vertical three-dot toggle at the right end of
    // the rule after Favorites (notes_list.php) opens #tree-options-menu, which
    // gathers the sort mode, the tree indentation, the offline dots and the
    // lock of every note
    // (js/tree-options-menu.js).
    // "Expand all folders" is a button of its own, left of the toggle
    // ($expandFoldersButton above). The menu is rendered with the state of the
    // page, and re-rendered on every sidebar refresh.
    $treeOptionsGroups = [];

    // The items look like those of the note and folder menus: an action per
    // row, the state the tree is in shown by the accent colour (active-state).
    //
    // What the list shows (lib/tree-view.php): folders, all notes, notes by
    // date. A choice of the browser, offered to everyone. js/tree-view.js
    // writes the cookie and rebuilds the list. The group carries the
    // card:sidebarTreeViewBtn id of Element visibility.
    $treeViewItems = '';
    foreach (poznoteTreeViews() as $treeViewOption) {
        $treeViewEntry = poznoteTreeViewMenuEntry($treeViewOption);
        $treeViewActive = $treeViewOption === $tree_view;
        $treeViewItems .= '<div class="folder-actions-menu-item' . ($treeViewActive ? ' active-state' : '') . '" role="menuitemradio" aria-checked="' . ($treeViewActive ? 'true' : 'false') . '" data-action="set-tree-view" data-tree-view="' . $treeViewOption . '" title="' . t_h($treeViewEntry['hint'][0], [], $treeViewEntry['hint'][1]) . '">'
            . '<i class="lucide ' . $treeViewEntry['icon'] . '"></i>'
            . '<span>' . t_h($treeViewEntry['label'][0], [], $treeViewEntry['label'][1]) . '</span>'
            . '</div>';
    }
    $treeOptionsGroups[] = '<div id="sidebarTreeViewBtn" role="group" data-cookie="' . htmlspecialchars(poznoteTreeViewCookieName((int)(getAuthenticatedUserId() ?? 0)), ENT_QUOTES) . '">' . $treeViewItems . '</div>';

    // Sort mode (#1442): the modes, the one in use in the accent colour, each
    // with a tooltip saying what it does. js/note-sort-cycle.js saves the
    // setting and rebuilds the list. A mode the view cannot show is greyed
    // (no data-action, so a click on it does nothing), except the order of
    // the folders, which has nothing to say without them.
    // The sort mode is a setting of the account being looked at. The group
    // carries the card:sidebarSortBtn id of UI Customization.
    if ($canWriteAccountSettings) {
        $noteSortItems = '';
        $noteSortWithFolders = $tree_view === 'folders';
        foreach (poznoteNoteSortModes() as $noteSortMode) {
            if (!$noteSortWithFolders && $noteSortMode === 'updated_folders_desc') continue;
            [$noteSortLabelKey, $noteSortLabelFallback] = poznoteNoteSortMenuLabel($noteSortMode, $noteSortWithFolders);
            [$noteSortHintKey, $noteSortHintFallback] = poznoteNoteSortHint($noteSortMode, $noteSortWithFolders);
            $noteSortAvailable = in_array($noteSortMode, poznoteTreeViewSortModes($tree_view), true);
            $noteSortHint = t($noteSortHintKey, [], $noteSortHintFallback);
            if (!$noteSortAvailable) {
                $noteSortHint = t('sort.hints.unavailable', [], 'Not available in this view');
            }
            $noteSortActive = $noteSortMode === $note_list_sort_type;
            $noteSortItems .= '<div class="folder-actions-menu-item' . ($noteSortActive ? ' active-state' : '') . '" role="menuitemradio" aria-checked="' . ($noteSortActive ? 'true' : 'false') . '"' . ($noteSortAvailable ? ' data-action="set-note-sort"' : ' aria-disabled="true"') . ' data-sort-mode="' . htmlspecialchars($noteSortMode, ENT_QUOTES) . '" title="' . htmlspecialchars($noteSortHint, ENT_QUOTES) . '">'
                . '<i class="lucide ' . htmlspecialchars(poznoteNoteSortIcon($noteSortMode), ENT_QUOTES) . '"></i>'
                . '<span>' . t_h($noteSortLabelKey, [], $noteSortLabelFallback) . '</span>'
                . '</div>';
        }
        $treeOptionsGroups[] = '<div id="sidebarSortBtn" role="group" data-note-sort-mode="' . htmlspecialchars($note_list_sort_type, ENT_QUOTES) . '">' . $noteSortItems . '</div>';
    }

    // Tree indentation (sidebar_tree_indent, lib/tree-indent.php): a slider
    // row, not an entry, so a click on it keeps the menu open (no
    // data-action). js/tree-indent-slider.js moves the tree as it is dragged
    // and saves on release; the reset button shows away from the default.
    // The row carries the card:sidebarTreeIndentSlider id of Element visibility.
    // Not without the folders: there is no level to indent.
    if ($canWriteAccountSettings && $tree_view === 'folders') {
        $treeIndentLabel = t_h('sidebar.tree_indent', [], 'Tree indentation');
        $treeIndentReset = t_h('page_menu.width_reset', [], 'Reset to default');
        $treeOptionsGroups[] = '<div id="sidebarTreeIndentSlider" class="folder-actions-menu-slider" role="group" aria-labelledby="sidebarTreeIndentLabel"'
            . ' data-setting="sidebar_tree_indent" data-css-var="--pz-tree-indent" data-default="' . POZNOTE_TREE_INDENT_DEFAULT . '" data-min="' . POZNOTE_TREE_INDENT_MIN . '" data-max="' . POZNOTE_TREE_INDENT_MAX . '">'
            . '<div class="folder-actions-menu-slider-head">'
            . '<i class="lucide lucide-indent-increase"></i>'
            . '<span id="sidebarTreeIndentLabel" title="' . t_h('sidebar.tree_indent_hint', [], 'How far each level of folders and notes is indented in the notes list.') . '">' . $treeIndentLabel . '</span>'
            . '<output class="folder-actions-menu-slider-value" for="sidebarTreeIndentInput">' . (int)$sidebar_tree_indent . ' px</output>'
            . '<button type="button" class="folder-actions-menu-slider-reset"' . ((int)$sidebar_tree_indent === POZNOTE_TREE_INDENT_DEFAULT ? ' hidden' : '') . ' title="' . $treeIndentReset . '" aria-label="' . $treeIndentReset . '">'
            . '<i class="lucide lucide-rotate-ccw"></i>'
            . '</button>'
            . '</div>'
            . '<input type="range" id="sidebarTreeIndentInput" class="folder-actions-menu-slider-input" min="' . POZNOTE_TREE_INDENT_MIN . '" max="' . POZNOTE_TREE_INDENT_MAX . '" step="1" value="' . (int)$sidebar_tree_indent . '" aria-labelledby="sidebarTreeIndentLabel">'
            . '</div>';
    }

    // Space between the tree's rows (sidebar_tree_row_spacing,
    // lib/tree-row-spacing.php): the same slider row, right under the
    // indentation, handled by the same js/tree-indent-slider.js. The row
    // carries the card:sidebarTreeRowSpacingSlider id of Element visibility.
    if ($canWriteAccountSettings) {
        $treeRowSpacingLabel = t_h('sidebar.tree_row_spacing', [], 'Row spacing');
        $treeRowSpacingReset = t_h('page_menu.width_reset', [], 'Reset to default');
        $treeOptionsGroups[] = '<div id="sidebarTreeRowSpacingSlider" class="folder-actions-menu-slider" role="group" aria-labelledby="sidebarTreeRowSpacingLabel"'
            . ' data-setting="sidebar_tree_row_spacing" data-css-var="--pz-tree-row-spacing" data-default="' . POZNOTE_TREE_ROW_SPACING_DEFAULT . '" data-min="' . POZNOTE_TREE_ROW_SPACING_MIN . '" data-max="' . POZNOTE_TREE_ROW_SPACING_MAX . '">'
            . '<div class="folder-actions-menu-slider-head">'
            . '<i class="lucide lucide-move-vertical"></i>'
            . '<span id="sidebarTreeRowSpacingLabel" title="' . t_h('sidebar.tree_row_spacing_hint', [], 'How much space separates the rows of folders and notes in the notes list.') . '">' . $treeRowSpacingLabel . '</span>'
            . '<output class="folder-actions-menu-slider-value" for="sidebarTreeRowSpacingInput">' . (int)$sidebar_tree_row_spacing . ' px</output>'
            . '<button type="button" class="folder-actions-menu-slider-reset"' . ((int)$sidebar_tree_row_spacing === POZNOTE_TREE_ROW_SPACING_DEFAULT ? ' hidden' : '') . ' title="' . $treeRowSpacingReset . '" aria-label="' . $treeRowSpacingReset . '">'
            . '<i class="lucide lucide-rotate-ccw"></i>'
            . '</button>'
            . '</div>'
            . '<input type="range" id="sidebarTreeRowSpacingInput" class="folder-actions-menu-slider-input" min="' . POZNOTE_TREE_ROW_SPACING_MIN . '" max="' . POZNOTE_TREE_ROW_SPACING_MAX . '" step="1" value="' . (int)$sidebar_tree_row_spacing . '" aria-labelledby="sidebarTreeRowSpacingLabel">'
            . '</div>';
    }

    // When the tree follows the open note (sidebar_follow_note_cases,
    // lib/tree-follow.php): the entry opens the Settings window where the
    // cases are chosen (js/tree-follow-note.js). The item carries the
    // card:sidebarFollowNoteBtn id of Element visibility.
    if ($canWriteAccountSettings) {
        $treeOptionsGroups[] = '<div id="sidebarFollowNoteBtn" class="folder-actions-menu-item" role="menuitem" data-action="open-tree-follow-settings" title="' . t_h('sidebar.follow_note_hint', [], 'Choose when the list opens the folders of the note shown and scrolls to it.') . '">'
            . '<i class="lucide lucide-crosshair"></i>'
            . '<span>' . t_h('sidebar.follow_note', [], 'Follow the open note') . '</span>'
            . '</div>';
    }

    // Offline dots of the tree (sidebar_offline_marks, the "Show offline dot"
    // card of Settings): "Hide offline dots" in the accent colour while they
    // show, as "Stop keeping offline" in the note menu. js/offline-marks.js
    // saves the setting, redraws the dots and swaps the label. Offline copies are kept for the login's
    // own account only. The item carries the card:sidebarOfflineDotsBtn id of
    // Element visibility (the dots themselves follow the setting, not the key).
    if ($canWriteAccountSettings && poznoteOfflineModeEnabled()) {
        $offlineDotsShown = poznoteSettingEnabled($settings['sidebar_offline_marks'], true);
        $treeOptionsGroups[] = '<div id="sidebarOfflineDotsBtn" class="folder-actions-menu-item' . ($offlineDotsShown ? ' active-state' : '') . '" role="menuitemcheckbox" aria-checked="' . ($offlineDotsShown ? 'true' : 'false') . '" data-action="toggle-offline-dots" title="' . t_h('settings.card_help.sidebar_offline_marks', [], 'Show a small dot next to the notes available offline in this browser.') . '">'
            . '<i class="lucide lucide-circle-dot"></i>'
            . '<span data-label-show="' . t_h('sidebar.show_offline_dots', [], 'Show offline dots') . '" data-label-hide="' . t_h('sidebar.hide_offline_dots', [], 'Hide offline dots') . '">'
            . ($offlineDotsShown ? t_h('sidebar.hide_offline_dots', [], 'Hide offline dots') : t_h('sidebar.show_offline_dots', [], 'Show offline dots'))
            . '</span>'
            . '</div>';
    }

    // The lock of the whole account: it locks or unlocks every note at once
    // (PUT /api/v1/notes/locked, js/lock-all-notes.js), the per-note lock
    // living in the ⋮ menu of the note itself. Closed and in the accent colour
    // while every note is locked. A guest of a read-only workspace is not
    // offered it, and neither is someone looking at another account. The item
    // carries the card:sidebarLockAllBtn id of Element visibility.
    if ($canWriteAccountSettings && (!function_exists('isSharedWorkspaceReadOnly') || !isSharedWorkspaceReadOnly())) {
        require_once __DIR__ . '/../lib/note-lock.php';
        $lockAllCounts = poznoteNoteLockCounts($con);
        $lockAllOn = $lockAllCounts['total'] > 0 && $lockAllCounts['locked'] === $lockAllCounts['total'];
        $treeOptionsGroups[] = '<div id="sidebarLockAllBtn" class="folder-actions-menu-item' . ($lockAllOn ? ' active-state' : '') . '" role="menuitem" data-action="toggle-lock-all-notes" data-locked="' . ($lockAllOn ? '1' : '0') . '">'
            . '<i class="lucide ' . ($lockAllOn ? 'lucide-lock' : 'lucide-lock-open') . '"></i>'
            . '<span>' . ($lockAllOn
                ? t_h('note_lock.unlock_all', [], 'Unlock all notes')
                : t_h('note_lock.lock_all', [], 'Lock all notes against editing')) . '</span>'
            . '</div>';
    }

    // Opens the Element visibility panel (ui_customization_panel.php) on its
    // Sidebar section (data-ui-section, js/ui-customization-panel.js). Not
    // hideable itself: it is the way back to what was hidden.
    $treeOptionsGroups[] = '<div class="folder-actions-menu-item" role="menuitem" data-action="toggle-ui-customization-panel" data-ui-section="sidebar" aria-controls="uiCustomizationPanel" title="' . t_h('sidebar.customize_hint', [], 'Choose which elements of the sidebar are shown') . '">'
        . '<i class="lucide lucide-eye-off"></i>'
        . '<span>' . t_h('sidebar.customize', [], 'Customize sidebar') . '</span>'
        . '</div>';

    // Never empty: the Customize sidebar item is always there.
    $treeOptionsTitle = t_h('sidebar.view_options', [], 'View options');
    // The three-dot toggle of the folder rows (.folder-actions-toggle)
    $treeOptionsButton = '<button type="button" class="folder-actions-toggle" id="sidebarTreeOptionsBtn" data-action="toggle-tree-options-menu" aria-haspopup="menu" aria-expanded="false" title="' . $treeOptionsTitle . '" aria-label="' . $treeOptionsTitle . '">'
        . '<i class="lucide lucide-more-vertical"></i>'
        . '</button>';
    // A cross at the top right: an order or a view leaves the menu open.
    // js/tree-options-menu.js closes it, as on any other data-action.
    $treeOptionsClose = t_h('common.close', [], 'Close');
    $treeOptionsMenu = '<div class="folder-actions-menu" id="tree-options-menu" role="menu" aria-label="' . $treeOptionsTitle . '">'
        . '<button type="button" class="folder-actions-menu-close" data-action="close-tree-options-menu" title="' . $treeOptionsClose . '" aria-label="' . $treeOptionsClose . '">'
        . '<i class="lucide lucide-x"></i>'
        . '</button>'
        . implode('<div class="folder-actions-menu-separator"></div>', $treeOptionsGroups)
        . '</div>';
    ?>

    <!-- MENU RIGHT COLUMN -->	 
    <div class="sidebar-header">
        <div class="sidebar-title-row">
            <?php
            // The title opens the workspace dropdown even when a single
            // workspace exists: the menu also carries the "Edit workspaces" /
            // "New workspace" entries (js/workspaces-core.js), and in a shared
            // workspace the way back to the person's own account.
            ?>
            <?php
            // A colored workspace (workspaces.php > Color) leads its title with
            // its dot, as in the workspace menu and on the secondary pages
            $titleWorkspaceColors = poznoteGetWorkspaceColorsMap($con);
            $titleWorkspaceHex = (string)($titleWorkspaceColors[(string)$workspace_filter]['hex'] ?? '');
            if (!preg_match('/^#[0-9a-f]{3,8}$/i', $titleWorkspaceHex)) {
                $titleWorkspaceHex = '';
            }
            ?>
            <div class="sidebar-title" role="button" tabindex="0" data-action="toggle-workspace-menu">
                <?php if ($titleWorkspaceHex !== ''): ?>
                <span class="workspace-title-dot" style="background-color: <?php echo htmlspecialchars($titleWorkspaceHex, ENT_QUOTES); ?>" aria-hidden="true"></span>
                <?php endif; ?>
                <span class="workspace-title-text" title="<?php echo $displayWorkspace; ?>"><?php echo $displayWorkspace; ?></span>
                <i class="lucide lucide-caret-down workspace-dropdown-icon"></i>
            </div>
            <div class="sidebar-title-actions">
                    <button class="sidebar-folder-toggle<?php echo $notifications_count > 0 ? ' has-notifications' : ''; ?>" id="sidebarNotificationsBtn" data-action="open-notifications-modal" title="<?php echo t_h('reminder.notifications', [], 'Notifications'); ?>" aria-label="<?php echo t_h('reminder.notifications', [], 'Notifications'); ?>"<?php echo $notifications_total > 0 ? '' : ' hidden'; ?>>
                        <i class="lucide lucide-bell"></i>
                    </button>
                    <button class="sidebar-plus" id="sidebarCreateBtn" data-action="toggle-create-menu" title="<?php echo t_h('sidebar.create'); ?>">
                        <i class="lucide lucide-plus-circle"></i>
                    </button>
            </div>

            <div class="workspace-menu" id="workspaceMenu"></div>
        </div>
    </div>
        
    <?php
        // Determine which folders should be open
        $has_created_date_filter = !empty($created_from) || !empty($created_to);
        $is_search_mode = !empty($search) || !empty($tags_search) || $has_created_date_filter;
        
        // Execute query for right column - only override if in search mode
        if ($is_search_mode) {
            $res_right = prepareSearchResults($con, $is_search_mode, $note, $where_clause, $sql_params, $workspace_filter);
        }
    ?>

    <!-- Page configuration data (CSP compliant) -->
    <script type="application/json" id="page-config-data"><?php 
        $currentWorkspaceOpacityKey = 'background_opacity_' . (string)($workspace_filter ?? '');
        $config_data = [
            'isSearchMode' => $is_search_mode,
            'currentNoteFolder' => null, // Will be set below
            'selectedWorkspace' => $workspace_filter ?? '',
            'userId' => $_SESSION['user_id'] ?? null,
            'defaultNoteSortType' => $note_list_sort_type,
            'isAdmin' => function_exists('isCurrentUserAdmin') && isCurrentUserAdmin(),
            'canUseSettingsApi' => !function_exists('isActiveAccountOwnedByAuthenticatedUser') || isActiveAccountOwnedByAuthenticatedUser(),
            // Settings > Offline notes: off, js/offline-sync.js only empties this browser's copies
            'offlineMode' => poznoteOfflineModeEnabled(),
            'settings' => [
                'emoji_icons_enabled' => getSetting('emoji_icons_enabled', '1'),
                'slash_menu_trigger' => getSetting('slash_menu_trigger', 'slash'),
                'slash_menu_trigger_mobile' => getSetting('slash_menu_trigger_mobile', 'slash'),
                'format_toolbar_mode' => getSetting('format_toolbar_mode', 'floating'),
                $currentWorkspaceOpacityKey => getSetting($currentWorkspaceOpacityKey, '25')
            ]
        ];
        if ($note != '') {
            $config_data['currentNoteFolder'] = $current_note_folder ?? '';
        } else if (isset($default_note_folder) && $default_note_folder) {
            $config_data['currentNoteFolder'] = $default_note_folder;
        }
        echo json_encode($config_data, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP);
    ?></script>
                    
    <?php
        // The notes tree (left column). A fragment request skips it: the rows,
        // their grouping and the markup are the bulk of the page.
        if (!$isRightColFragment) {
            // Execute query for left column
            $stmt_left = $con->prepare($query_left_secure);
            $stmt_left->execute($sql_params);

            // Group notes by folder for hierarchical display (now uses folder_id)
            $organized = organizeNotesByFolder($stmt_left, $con, $workspace_filter, $note_list_sort_type);
            $folders = $organized['folders'];
            $uncategorized_notes = $organized['uncategorized_notes'];

            // Handle favorites (including uncategorized notes)
            $folders = handleFavorites($folders, $uncategorized_notes, $favorites_sort_type);

            // Track folders with search results for favorites
            $folders_with_results = [];
            if($is_search_mode) {
                foreach($folders as $folderId => $folderData) {
                    if (!empty($folderData['notes'])) {
                        $folders_with_results[$folderData['name']] = true;
                    }
                }
                $folders_with_results = updateFavoritesSearchResults($folders_with_results, $folders);
            }

            // Add empty folders from folders table
            $folders = addEmptyFolders($con, $folders, $workspace_filter);

            // Ensure Favorites folder always exists (even if empty)
            $folders = ensureFavoritesFolder($folders);

            // Sort folders
            $folders = sortFolders(poznoteFoldersWithLatestUpdate($con, $folders, $note_list_sort_type), $note_list_sort_type);

            // Get total notes count for folder opening logic
            $total_notes = getTotalNotesCount($con, $workspace_filter);

            // Notes list left column
            include __DIR__ . '/../notes_list.php';
        }
    ?>

    </div>

    <div class="resize-handle" id="resizeHandle">
        <button class="toggle-sidebar-btn" id="toggleSidebarBtn" title="<?php echo t_h('sidebar.toggle'); ?>" aria-label="<?php echo t_h('sidebar.toggle'); ?>">
            <i class="lucide lucide-chevron-left"></i>
        </button>
    </div>



    <!-- RIGHT COLUMN -->
    <div id="right_pane">
    <?php
        // The tab bar as js/tabs.js will draw it, drawn here from the stored
        // tabs so it is on screen at the first paint instead of appearing (and
        // pushing the note down) once the deferred bundle runs. tabs.js replaces
        // it with its own bar, same markup, at its first render
        // (data-prerendered). The note named in the URL is resolved as
        // _restoreTabs() does: its tab becomes the active one, or it takes over
        // the active tab, so the server gives its title. Left to tabs.js
        // whenever it would decide otherwise than plain stored state: a Kanban
        // in the URL, a running search (tabs filtered by the sidebar), a note
        // nobody can open, and a browser with nothing stored.
        $tabsPrerenderNoteId = '';
        $tabsPrerenderNoteTitle = '';
        if ($note !== '' && $res_right && $missing_note === null) {
            try {
                $tabsTitleStmt = $con->prepare('SELECT heading FROM entries WHERE id = ?');
                $tabsTitleStmt->execute([(int)$note]);
                $tabsHeading = $tabsTitleStmt->fetchColumn();
                if ($tabsHeading !== false) {
                    $tabsPrerenderNoteId = (string)(int)$note;
                    $tabsPrerenderNoteTitle = trim((string)$tabsHeading);
                }
            } catch (Throwable $e) {
                $tabsPrerenderNoteId = '';
            }
        }
        $tabsPrerenderConfig = [
            'workspace' => $workspace_filter,
            'noteId' => $tabsPrerenderNoteId,
            'noteTitle' => $tabsPrerenderNoteTitle,
            'skip' => !empty($is_search_mode) || !empty($_GET['kanban']) || ($note !== '' && $tabsPrerenderNoteId === ''),
            'newNote' => t('index.note.new_note', [], 'New note'),
            'kanban' => t('notes_list.folder_actions.kanban_view', [], 'Kanban view'),
            'closeAllTabs' => t('tabs.close_all_tabs', [], 'Close all tabs'),
            'closeAll' => t('tabs.context_menu.close_all', [], 'Close all'),
        ];
    ?>
    <?php if (!$isRightColFragment): ?>
    <script<?php echo poznoteScriptNonceAttribute(); ?>>
    (function () {
        try {
            var cfg = <?php echo json_encode($tabsPrerenderConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
            if (cfg.skip || window.innerWidth <= 800) return;
            var stored = JSON.parse(localStorage.getItem(window.__poznoteTabsStorageKey(cfg.workspace)) || 'null');
            if (!stored || !Array.isArray(stored.tabs)) return;
            var tabs = stored.tabs.filter(function (tab) {
                if (!tab || !tab.id) return false;
                return tab.type === 'kanban' ? !!tab.folderId : !!tab.noteId;
            });
            if (!tabs.length) return;
            tabs = tabs.filter(function (t) { return t.pinned === true; })
                .concat(tabs.filter(function (t) { return t.pinned !== true; }));
            var activeId = stored.activeTabId;
            if (!tabs.some(function (t) { return t.id === activeId; })) activeId = tabs[0].id;
            var titleOf = function (tab) {
                return tab.title || (tab.type === 'kanban' ? cfg.kanban : cfg.newNote);
            };
            if (cfg.noteId) {
                var noteTitle = cfg.noteTitle || cfg.newNote;
                var match = tabs.filter(function (t) { return t.type !== 'kanban' && String(t.noteId) === cfg.noteId; })[0];
                if (match) {
                    activeId = match.id;
                } else if (new URLSearchParams(window.location.search).get('newtab') === '1') {
                    tabs.push({ id: '__pending', noteId: cfg.noteId, title: noteTitle });
                    activeId = '__pending';
                } else {
                    tabs = tabs.map(function (t) {
                        return t.id === activeId ? { id: t.id, noteId: cfg.noteId, title: noteTitle, pinned: t.pinned } : t;
                    });
                }
            }

            var bar = document.createElement('div');
            bar.id = 'app-tab-bar';
            bar.setAttribute('data-prerendered', '1');
            var scrollBtn = function (dir) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'app-tab-scroll-btn app-tab-scroll-' + dir;
                btn.innerHTML = '<i class="lucide lucide-chevron-' + (dir === 'next' ? 'right' : 'left') + '"></i>';
                return btn;
            };
            var strip = document.createElement('div');
            strip.className = 'app-tab-strip';
            bar.appendChild(scrollBtn('prev'));
            bar.appendChild(strip);
            bar.appendChild(scrollBtn('next'));
            tabs.forEach(function (tab) {
                var type = tab.type === 'kanban' ? 'kanban' : 'note';
                var pinned = tab.pinned === true;
                var el = document.createElement('div');
                el.className = 'app-tab app-tab-' + type + (tab.id === activeId ? ' active' : '') + (pinned ? ' pinned' : '');
                el.setAttribute('data-tab-id', tab.id);
                el.setAttribute('data-tab-type', type);
                if (pinned) {
                    var pin = document.createElement('span');
                    pin.className = 'app-tab-pin-icon';
                    pin.setAttribute('aria-hidden', 'true');
                    pin.innerHTML = '<i class="lucide lucide-pin"></i>';
                    el.appendChild(pin);
                }
                var title = document.createElement('span');
                title.className = 'app-tab-title';
                title.textContent = titleOf(tab);
                el.appendChild(title);
                if (!pinned) {
                    var close = document.createElement('button');
                    close.className = 'app-tab-close';
                    close.textContent = '×';
                    el.appendChild(close);
                }
                strip.appendChild(el);
            });
            if (tabs.length > 1) {
                var closeAllBtn = document.createElement('button');
                closeAllBtn.type = 'button';
                closeAllBtn.className = 'app-tab-close-all';
                closeAllBtn.setAttribute('aria-label', cfg.closeAllTabs);
                closeAllBtn.innerHTML = '<i class="lucide lucide-x"></i>';
                var closeAllText = document.createElement('span');
                closeAllText.className = 'app-tab-close-all-label';
                closeAllText.textContent = cfg.closeAll;
                closeAllBtn.appendChild(closeAllText);
                bar.appendChild(closeAllBtn);
            }
            document.body.classList.add('has-internal-tabs');
            var pane = document.getElementById('right_pane');
            pane.insertBefore(bar, pane.firstChild);
        } catch (_error) {
            console.debug('index: tab bar prerender failed:', _error);
        }
    })();
    </script>
    <?php endif; ?>
    <?php if ($isRightColFragment): ?>
    <?php
        // From here to the end of #right_col the output is the fragment itself:
        // drop what the page rendered so far and let the pane through.
        while (ob_get_level() >= $rightColFragmentBufferLevel && @ob_end_clean()) {
        }
    ?>
    <?php endif; ?>
    <div id="right_col">
            
        <?php
            // Render the opened note (toolbar, tags row, content, attachments).
            // Sets $tasklist_ids / $markdown_ids used by the init scripts below.
            include __DIR__ . '/../note_display.php';
        ?>
    </div>
    <?php if ($isRightColFragment): ?>
    <?php
        // The rest of the page goes back into the discard handler, which
        // returns nothing when PHP flushes it at the end of the request.
        ob_start('poznoteDiscardOutput');
    ?>
    <?php endif; ?>
    </div><!-- #right_pane -->

    <!-- OUTLINE MOBILE BACKDROP -->
    <div class="outline-mobile-backdrop" id="outlineMobileBackdrop"></div>

    <!-- OUTLINE RESIZE HANDLE -->
    <div class="outline-resize-handle" id="outlineResizeHandle">
        <button
            id="toggleOutlineBtn"
            class="toggle-outline-btn"
            aria-label="<?php echo t_h('common.outline.toggle_panel', [], 'Toggle outline panel'); ?>"
            title="<?php echo t_h('common.outline.toggle_panel', [], 'Toggle outline panel'); ?>">
            <i class="lucide lucide-chevron-right"></i>
        </button>
    </div>

    <!-- OUTLINE PANEL -->
    <div id="outline-panel">
        <div class="outline-header">
            <h2 class="outline-title" data-i18n="common.outline.title"><?php echo t_h('common.outline.title', [], 'Outline'); ?></h2>
            <button type="button" class="outline-close-btn" aria-label="<?php echo t_h('common.close'); ?>" title="<?php echo t_h('common.close'); ?>">
                <i class="lucide lucide-x"></i>
            </button>
        </div>
        <ul class="outline-nav" id="outline-nav">
            <div class="outline-empty">
                <div class="outline-empty-icon">📄</div>
                <p class="outline-empty-text" data-i18n="common.outline.no_headings"><?php echo t_h('common.outline.no_headings', [], 'No headings in this note'); ?></p>
            </div>
        </ul>
    </div>

    <?php if ($aiChatEnabled): ?>
    <?php include __DIR__ . '/../ai_chat_panel.php'; ?>
    <?php endif; ?>

    <?php
    // Contextual UI Customization: floating button + docked column listing
    // the hideable elements of this page (see ui_customization_panel.php,
    // which shows nothing on an account that is not the person's own)
    $uiCustomizationPanelPage = 'notes';
    include __DIR__ . '/../ui_customization_panel.php';

    // Editing buttons pinned above the on-screen keyboard (mobile only)
    include __DIR__ . '/../mobile_editor_bar.php';
    ?>

    <!-- Data for initialization (used by index-events.js) -->
    <?php if (!empty($tasklist_ids)): ?>
    <script type="application/json" id="tasklist-init-data"><?php echo json_encode($tasklist_ids); ?></script>
    <?php endif; ?>
    
    <?php if (!empty($markdown_ids)): ?>
    <script type="application/json" id="markdown-init-data"><?php echo json_encode($markdown_ids); ?></script>
    <?php endif; ?>
        
    </div>  <!-- Close main-container -->

<!-- Application modules served as one concatenated deferred bundle (see
     index_js.php). Inline scripts below (DEFAULT_NOTE_TITLES, calendar
     translations) execute during parsing, i.e. before the deferred bundle. -->
<script<?php echo poznoteScriptNonceAttribute(); ?>>window.DEFAULT_NOTE_TITLES = <?php echo getDefaultNoteTitlesJson(); ?>;</script>
<?php
// Who can be mentioned with "@" in this workspace (js/mention-autocomplete.js,
// discussion #1621): its other members, none when it is shared with nobody.
require_once __DIR__ . '/../lib/mentions.php';
$mention_members = [];
if (!empty($workspace_filter)) {
    $mention_self = getAuthenticatedUser();
    $mention_self_name = is_array($mention_self) ? strtolower((string)($mention_self['username'] ?? '')) : '';
    foreach (poznoteMentionMembers((int)(getCurrentUserId() ?? 0), (string)$workspace_filter) as $mention_member) {
        if (strtolower($mention_member) !== $mention_self_name) {
            $mention_members[] = $mention_member;
        }
    }
}
?>
<script<?php echo poznoteScriptNonceAttribute(); ?>>window.PoznoteMentionMembers = <?php echo json_encode($mention_members, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP); ?>;</script>
<!-- Tag colors, so note tags can show the same dot as the tags list -->
<script<?php echo poznoteScriptNonceAttribute(); ?>>
window.TAG_COLORS = <?php echo json_encode(getTagColorsMap(), JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT); ?>;
window.NOTE_COLOR_PALETTE = <?php echo json_encode(getNoteColorPalette(), JSON_UNESCAPED_UNICODE); ?>;
</script>
<!-- Calendar translations -->
<script<?php echo poznoteScriptNonceAttribute(); ?>>
window.calendarTranslations = {
    months: [
        <?php echo json_encode(t('calendar.months.january')); ?>,
        <?php echo json_encode(t('calendar.months.february')); ?>,
        <?php echo json_encode(t('calendar.months.march')); ?>,
        <?php echo json_encode(t('calendar.months.april')); ?>,
        <?php echo json_encode(t('calendar.months.may')); ?>,
        <?php echo json_encode(t('calendar.months.june')); ?>,
        <?php echo json_encode(t('calendar.months.july')); ?>,
        <?php echo json_encode(t('calendar.months.august')); ?>,
        <?php echo json_encode(t('calendar.months.september')); ?>,
        <?php echo json_encode(t('calendar.months.october')); ?>,
        <?php echo json_encode(t('calendar.months.november')); ?>,
        <?php echo json_encode(t('calendar.months.december')); ?>
    ],
    weekdays: [
        <?php echo json_encode(t('calendar.weekdays.monday')); ?>,
        <?php echo json_encode(t('calendar.weekdays.tuesday')); ?>,
        <?php echo json_encode(t('calendar.weekdays.wednesday')); ?>,
        <?php echo json_encode(t('calendar.weekdays.thursday')); ?>,
        <?php echo json_encode(t('calendar.weekdays.friday')); ?>,
        <?php echo json_encode(t('calendar.weekdays.saturday')); ?>,
        <?php echo json_encode(t('calendar.weekdays.sunday')); ?>
    ],
    previousMonth: <?php echo json_encode(t('calendar.buttons.previous_month')); ?>,
    nextMonth: <?php echo json_encode(t('calendar.buttons.next_month')); ?>,
    today: <?php echo json_encode(t('calendar.buttons.today')); ?>,
    apply: <?php echo json_encode(t('common.apply', [], 'Apply')); ?>,
    showCalendar: <?php echo json_encode(t('calendar.buttons.show_calendar')); ?>,
    hideCalendar: <?php echo json_encode(t('calendar.buttons.hide_calendar')); ?>,
    modes: {
        created: <?php echo json_encode(t('calendar.modes.created', [], 'Created')); ?>,
        modified: <?php echo json_encode(t('calendar.modes.modified', [], 'Modified')); ?>
    },
    dayCounts: <?php echo json_encode(t('calendar.day_counts', [], 'Created: {{created}} / Modified: {{modified}}')); ?>,
    modal: {
        title: <?php echo json_encode(t('calendar.modal.title')); ?>,
        open_all: <?php echo json_encode(t('calendar.modal.open_all')); ?>,
        close: <?php echo json_encode(t('calendar.modal.close')); ?>,
        no_notes: <?php echo json_encode(t('calendar.modal.no_notes', [], 'No notes on this day.')); ?>,
        diary_open: <?php echo json_encode(t('calendar.modal.diary_open', [], 'Open diary entry')); ?>,
        diary_create: <?php echo json_encode(t('calendar.modal.diary_create', [], 'Create diary entry')); ?>,
        diary_error: <?php echo json_encode(t('diary.create_error', [], 'Could not create the diary entry.')); ?>
    }
};
window.NOTIFICATIONS_TXT = {
    dismiss: <?php echo json_encode(t('reminder.dismiss', [], 'Dismiss')); ?>,
    justNow: <?php echo json_encode(t('reminder.just_now', [], 'Just now')); ?>,
    repeats: <?php echo json_encode(t('reminder.repeats', [], 'Repeats')); ?>
};
</script>
<script defer src="index_js.php?group=app&v=<?php echo $v; ?>"></script>
<?php if (poznoteOfflineModeEnabled()): ?>
<?php // Marks the notes of the tree this browser holds offline (after the app bundle, which loads offline-store.js);
      // loaded while the dots are hidden too, so the sidebar button shows them at once ?>
<script src="<?php echo poznoteAsset('js/offline-marks.js'); ?>" defer
    data-sidebar="<?php echo poznoteSettingEnabled($settings['sidebar_offline_marks'], true) ? 'on' : 'off'; ?>"
    data-note-title="<?php echo t_h('notes_list.note_actions.available_offline', [], 'Available offline in this browser'); ?>"
    data-folder-title="<?php echo t_h('notes_list.folder_actions.kept_offline', [], 'Kept offline in this browser'); ?>"></script>
<?php endif; ?>

<?php if ($note && is_numeric($note)): ?>
<!-- Data for draft check (used by index-events.js) -->
<script type="application/json" id="current-note-data"><?php echo json_encode(['noteId' => (string)$note]); ?></script>
<?php endif; ?>


<?php if ($showGitSync && $currentWorkspaceSynced && $gitSync->isAutoPullEnabled()): ?>
<script<?php echo poznoteScriptNonceAttribute(); ?>>
document.addEventListener('DOMContentLoaded', function() {
    const runAutoPull = function() {
        // Prevent double execution if fallback fires
        if (window.hasRunAutoPull) return;
        window.hasRunAutoPull = true;

        const gitProvider = '<?php echo htmlspecialchars($gitProvider, ENT_QUOTES); ?>';
        const ws = <?php echo json_encode($workspace_filter ?: 'Poznote'); ?>;
        const lastPull = sessionStorage.getItem('last_git_pull_' + ws);
        const now = Date.now();

        // Trigger only once per session (when opening Poznote)
        if (!lastPull) {
            const confirmMsg = window.t ? 
                window.t('git_sync.confirm_auto_pull_warning', { provider: gitProvider }, `A new session started. Do you want to pull changes from ${gitProvider}?\n\nLocal notes not found on ${gitProvider} will be moved to trash.`) : 
                `A new session started. Do you want to pull changes from ${gitProvider}?\n\nLocal notes not found on ${gitProvider} will be moved to trash.`;
            
            if (typeof window.modalAlert !== 'undefined') {
                window.modalAlert.confirm(confirmMsg).then(function(confirmed) {
                    if (confirmed) {
                        // Mark as handled for this session
                        sessionStorage.setItem('last_git_pull_' + ws, now);
                        // Redirect to dashboard.php with auto_pull parameter
                        const homeUrl = new URL('dashboard.php', window.location.href);
                        homeUrl.searchParams.set('auto_pull', '1');
                        window.location.href = homeUrl.toString();
                    } else {
                        // User declined, mark as handled for this session so we don't ask again
                        sessionStorage.setItem('last_git_pull_' + ws, now);
                    }
                });
            }
        }
    };

    // Attempt to wait for translations
    if (window.POZNOTE_I18N && window.POZNOTE_I18N.strings && Object.keys(window.POZNOTE_I18N.strings).length > 0) {
        runAutoPull();
    } else {
        document.addEventListener('poznote:i18n:loaded', runAutoPull, { once: true });
        // Fallback to avoid waiting forever (1s)
        setTimeout(runAutoPull, 1000);
    }
});
</script>
<?php endif; ?>
</body>
</html>
