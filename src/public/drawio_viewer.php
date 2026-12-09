<?php
/**
 * The draw.io viewer, in a tab of its own (discussion #1849).
 *
 * Every place that shows a .drawio / .dio attachment (tiles, the names row,
 * the Open entry of the attachment menu, a link in a note, the attachments
 * page) opens this page in a new tab. It only names the diagram: the file is
 * read by js/drawio-preview.js through the attachments API, with the same
 * checks as a download, and drawn in the sandboxed frame of
 * drawio_sandbox.php.
 */
require_once __DIR__ . '/../auth.php';
requireAuth();

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../version_helper.php';
require_once __DIR__ . '/../db_connect.php';

$noteId = isset($_GET['note']) ? (int)$_GET['note'] : 0;
$attachmentId = isset($_GET['attachment']) ? (string)$_GET['attachment'] : '';
$workspace = isset($_GET['workspace']) ? trim((string)$_GET['workspace']) : '';

// A session confined to a shared workspace reads only that workspace
$scopeWorkspace = getSharedWorkspaceScopeName();
if ($scopeWorkspace !== null) {
    $workspace = $scopeWorkspace;
}

$filename = '';
if ($noteId > 0 && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $attachmentId)) {
    $sql = 'SELECT attachments FROM entries WHERE id = ?';
    $params = [$noteId];
    if ($workspace !== '') {
        $sql .= ' AND workspace = ?';
        $params[] = $workspace;
    }
    $stmt = $con->prepare($sql);
    $stmt->execute($params);
    $attachments = json_decode((string)($stmt->fetchColumn() ?: ''), true);
    foreach (is_array($attachments) ? $attachments : [] as $attachment) {
        if (is_array($attachment) && (string)($attachment['id'] ?? '') === $attachmentId) {
            $filename = (string)($attachment['original_filename'] ?? $attachment['filename'] ?? '');
            break;
        }
    }
}

$isDiagram = $filename !== '' && preg_match('/\.(?:drawio|dio)$/i', $filename);
if (!$isDiagram) {
    http_response_code(404);
}

$fileUrl = '/api/v1/notes/' . $noteId . '/attachments/' . rawurlencode($attachmentId);
$query = $workspace !== '' ? '?workspace=' . rawurlencode($workspace) : '';
$downloadUrl = $fileUrl . ($query !== '' ? $query . '&download=1' : '?download=1');
$fileUrl .= $query;

$viewerStrings = [];
foreach ([
    'drawio.viewer.previous_page' => 'Previous page',
    'drawio.viewer.next_page' => 'Next page',
    'drawio.viewer.failed' => 'This diagram could not be read.',
    'mermaid_zoom.dialog' => 'Diagram',
    'mermaid_zoom.zoom_in' => 'Zoom in',
    'mermaid_zoom.zoom_out' => 'Zoom out',
    'mermaid_zoom.fit' => 'Fit to screen',
    'common.download' => 'Download',
] as $key => $fallback) {
    $viewerStrings[$key] = t($key, [], $fallback);
}

$v = urlencode(poznoteBuildAssetCacheVersion(getAppVersion()));
$title = $isDiagram ? $filename : t('drawio.viewer.not_found', [], 'Diagram not found');
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(getUserLanguage(), ENT_QUOTES); ?>">
<head>
    <meta charset="UTF-8">
    <title><?php echo htmlspecialchars($title, ENT_QUOTES); ?> - Poznote</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="dark light">
    <script src="js/theme-init.js?v=<?php echo $v; ?>"></script>
    <script src="js/session-guard.js?v=<?php echo $v; ?>"></script>
    <?php poznoteRenderStylesheets('drawio_viewer'); ?>
    <script src="js/theme-manager.js?v=<?php echo rawurlencode(poznoteGetThemeAssetVersion()); ?>"></script>
    <?php echo poznoteBrandIconTags(); ?>
</head>
<?php if ($isDiagram): ?>
<body class="drawio-viewer-page"
      data-drawio-viewer-src="<?php echo htmlspecialchars($fileUrl, ENT_QUOTES); ?>"
      data-drawio-viewer-name="<?php echo htmlspecialchars($filename, ENT_QUOTES); ?>"
      data-drawio-viewer-download="<?php echo htmlspecialchars($downloadUrl, ENT_QUOTES); ?>">
    <script type="application/json" id="drawio-viewer-strings"><?php
        echo json_encode($viewerStrings, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    ?></script>
    <script src="<?php echo poznoteAsset('js/drawio-preview.js'); ?>"></script>
</body>
<?php else: ?>
<body class="drawio-viewer-page">
    <p class="drawio-viewer-page-missing"><?php echo htmlspecialchars($title, ENT_QUOTES); ?></p>
</body>
<?php endif; ?>
</html>
