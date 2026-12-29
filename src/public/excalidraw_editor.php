<?php
require_once __DIR__ . '/../auth.php';
requireAuth();

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../page_init.php';
require_once __DIR__ . '/../version_helper.php';

// Get parameters
$note_id = isset($_GET['note_id']) ? intval($_GET['note_id']) : 0;
$diagram_id = isset($_GET['diagram_id']) ? $_GET['diagram_id'] : null;
$workspace = isset($_GET['workspace']) ? $_GET['workspace'] : getFirstWorkspaceName();

// The editor opens one diagram of an existing note
if ($note_id <= 0 || !is_string($diagram_id) || $diagram_id === '') {
    header('Location: index.php?workspace=' . rawurlencode((string)$workspace));
    exit;
}

// Enable debug logging only when explicitly requested
$excalidraw_debug = !empty($_GET['debug']) || (defined('EXCALIDRAW_DEBUG') && EXCALIDRAW_DEBUG);
$themeAssetVersion = rawurlencode(poznoteGetThemeAssetVersion());

// Load the diagram
$existing_data = null;
$note_title = t('excalidraw.editor.titles.embedded_diagram', [], 'Embedded Diagram');

$stmt = $con->prepare('SELECT heading, type FROM entries WHERE id = ?');
$stmt->execute([$note_id]);
$note = $stmt->fetch(PDO::FETCH_ASSOC);

if ($note) {
    $note_title = $note['heading'];

    // The diagram's data is in the note's own file
    $content_file = getEntryFilename($note_id, $note['type'] ?? 'markdown');
    $read_file = $content_file;
    if (file_exists($read_file)) {
        $html_content = file_get_contents($read_file);
        // Look for the specific diagram container
        // Use 's' modifier (DOTALL) to match newlines, and be flexible with attribute order
        // First find the div with the matching id, then extract data-excalidraw from it
        $container_pattern = '/<div[^>]*class="excalidraw-container"[^>]*id="' . preg_quote($diagram_id, '/') . '"[^>]*>/s';
        // Also try with id before class (attributes can be in any order)
        $container_pattern_alt = '/<div[^>]*id="' . preg_quote($diagram_id, '/') . '"[^>]*class="excalidraw-container"[^>]*>/s';
        
        $found = false;
        if (preg_match($container_pattern, $html_content, $container_match) || 
            preg_match($container_pattern_alt, $html_content, $container_match)) {
            // Now extract data-excalidraw from the matched div tag
            // The sanitizer may convert double quotes to single quotes around attribute values
            // If single quotes wrap the value, the JSON inside uses double quotes (safe to match)
            // If double quotes wrap the value, the JSON inside uses HTML entities
            $div_tag = $container_match[0];
            
            // Try single-quoted attribute first (more common after sanitization)
            if (preg_match("/data-excalidraw='([^']*)'/", $div_tag, $data_match)) {
                $existing_data = html_entity_decode($data_match[1], ENT_QUOTES | ENT_HTML5);
                if ($excalidraw_debug) error_log("Found embedded diagram data (single-quoted) for $diagram_id in note $note_id");
                $found = true;
            }
            // Then try double-quoted attribute
            elseif (preg_match('/data-excalidraw="([^"]*)"/', $div_tag, $data_match)) {
                $existing_data = html_entity_decode($data_match[1], ENT_QUOTES | ENT_HTML5);
                if ($excalidraw_debug) error_log("Found embedded diagram data (double-quoted) for $diagram_id in note $note_id");
                $found = true;
            }
        }
        
        if (!$found) {
            if ($excalidraw_debug) error_log("No existing data found for diagram $diagram_id in note $note_id");
            $existing_data = null;
        }
    }

    if ($excalidraw_debug) error_log("Loading note $note_id: " . substr((string)$existing_data, 0, 100) . "...");
} else {
    if ($excalidraw_debug) error_log("Note $note_id not found");
}
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(getUserLanguage(), ENT_QUOTES); ?>">
<head>
    <meta charset="utf-8"/>
    <meta name="viewport" content="width=device-width, initial-scale=1.0, user-scalable=yes, maximum-scale=5.0"/>
    <title><?php echo htmlspecialchars($note_title, ENT_QUOTES); ?> - Excalidraw</title>
    
    <!-- Theme initialization - CSP compliant -->
    <script src="js/theme-init.js?v=<?php echo $themeAssetVersion; ?>"></script>
    <script src="js/excalidraw-theme-init.js?v=<?php echo $themeAssetVersion; ?>"></script>
    <script src="js/session-guard.js?v=<?php echo $themeAssetVersion; ?>"></script>
    
    <?php poznoteRenderStylesheets('excalidraw_editor'); ?>
    
    <!-- Modal alerts system -->
    <script src="<?php echo poznoteAsset('js/modal-alerts.js'); ?>"></script>
    <script<?php echo poznoteScriptNonceAttribute(); ?>>
        window.EXCALIDRAW_ASSET_PATH = window.EXCALIDRAW_ASSET_PATH || 'js/excalidraw-dist/';
    </script>
    <!-- Excalidraw Bundle (compiled with Vite) -->
    <script src="js/excalidraw-dist/excalidraw-bundle.iife.js?v=<?php echo $themeAssetVersion; ?>"></script>
</head>
<body class="excalidraw-editor-page">
    <div class="excalidraw-page-wrapper">
        <!-- Clean toolbar -->
        <div class="poznote-toolbar">
            <div class="poznote-toolbar-buttons">
                <button id="saveBtn" class="excalidraw-btn excalidraw-save-btn" disabled>
                    <?php echo t_h('common.save', [], 'Save'); ?>
                </button>
                <button id="saveAndExitBtn" class="excalidraw-btn excalidraw-btn-blue">
                    <?php echo t_h('excalidraw.editor.toolbar.save_and_exit', [], 'Save and exit'); ?>
                </button>
                <button id="cancelBtn" class="excalidraw-btn excalidraw-btn-neutral">
                    <?php echo t_h('excalidraw.editor.toolbar.exit_without_saving', [], 'Exit without saving'); ?>
                </button>
            </div>
            <h3 class="poznote-toolbar-title">Poznote - <?php echo htmlspecialchars($note_title, ENT_QUOTES); ?></h3>
            <div class="poznote-toolbar-spacer"></div> <!-- Spacer pour équilibrer le layout -->
        </div>
        
        <!-- Excalidraw container -->
        <div id="app" class="excalidraw-app-container">
            <div id="loading" class="excalidraw-loading">
                <?php echo t_h('excalidraw.editor.loading', [], 'Loading Excalidraw Poznote...'); ?>
            </div>
        </div>
    </div>

    <!-- CSP-compliant configuration via JSON -->
    <script type="application/json" id="excalidraw-config"><?php
        $excalidrawConfig = [
            'language' => getUserLanguage(),
            'noteId' => $note_id,
            'noteTitle' => $note_title,
            'workspace' => $workspace,
            'diagramId' => $diagram_id,
            'existingData' => $existing_data,
            'txt' => [
                'editorNotReady' => t('excalidraw.editor.alerts.editor_not_ready', [], 'Editor not ready'),
                'saving' => t('excalidraw.editor.toolbar.saving', [], 'Saving...'),
                'saved' => t('excalidraw.editor.toolbar.saved', [], 'Saved!'),
                'save' => t('common.save', [], 'Save'),
                'saveAndExit' => t('excalidraw.editor.toolbar.save_and_exit', [], 'Save and exit'),
                'failedToLoad' => t('excalidraw.editor.errors.failed_to_load', [], 'Error: Failed to load Excalidraw. Please refresh the page.'),
                'initErrorTemplate' => t('excalidraw.editor.errors.initializing_prefix', ['error' => '{{error}}'], 'Error initializing Excalidraw: {{error}}'),
                'errorTemplate' => t('excalidraw.editor.alerts.error_prefix', ['error' => '{{error}}'], 'Error: {{error}}'),
                'saveFailed' => t('excalidraw.editor.errors.save_failed', [], 'Save failed'),
                'saveTimeout' => t('excalidraw.editor.errors.save_timeout', [], 'The server did not answer in time. Your diagram is still open here, try saving again.')
            ]
        ];
        echo json_encode($excalidrawConfig);
    ?></script>
    <script src="js/excalidraw-editor.js?v=<?php echo $themeAssetVersion; ?>"></script>
</body>
</html>
