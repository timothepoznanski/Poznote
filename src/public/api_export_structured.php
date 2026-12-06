<?php
require_once __DIR__ . '/../auth.php';
requireApiAuth();

require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../export_helpers.php';
require_once __DIR__ . '/../lib/export-staging.php';

// Start output buffering to prevent any unwanted output
ob_start();

// Get the correct entries path using our centralized function
$rootPath = getEntriesPath();

// Debug: Check if entries directory exists
if (!$rootPath) {
    ob_end_clean();
    die('Entries directory not found in any expected location');
}

$fileCount = 0;
$workspace = $_GET['workspace'] ?? null;
$skipS3Attachments = !empty($_GET['skip_s3_attachments']);

// Get workspace name if workspace is specified
$workspaceName = 'all';
if ($workspace !== null) {
    $stmt_ws = $con->prepare('SELECT name FROM workspaces WHERE name = ?');
    $stmt_ws->execute([$workspace]);
    $ws_row = $stmt_ws->fetch(PDO::FETCH_ASSOC);
    if ($ws_row) {
        $workspaceName = $ws_row['name'];
    }
}

// Generate filename with workspace name and date
$tempDir = sys_get_temp_dir();
$dateStr = date('Y-m-d_His');
// Sanitize workspace name: replace spaces and special characters with underscores
$safeWorkspaceName = preg_replace('/\s+/', '_', $workspaceName); // Replace spaces with underscores
$safeWorkspaceName = preg_replace('/[^a-zA-Z0-9_-]/', '_', $safeWorkspaceName); // Replace other special chars
$safeWorkspaceName = preg_replace('/_+/', '_', $safeWorkspaceName); // Replace multiple underscores with single
$safeWorkspaceName = trim($safeWorkspaceName, '_'); // Remove leading/trailing underscores
$zipFileName = $tempDir . '/poznote_structured_' . $safeWorkspaceName . '_' . $dateStr . '.zip';

$zip = new ZipArchive();
$result = $zip->open($zipFileName, ZipArchive::CREATE | ZipArchive::OVERWRITE);
if ($result !== TRUE) {
    ob_end_clean();
    die('Cannot create ZIP file. Error code: ' . $result);
}

// Note bodies are rewritten before archiving (front matter, attachment paths,
// copy buttons) and used to be handed to ZipArchive::addFromString(), which
// keeps every one of them in memory until close(). They are staged on disk
// instead, so the peak is one note rather than the whole export.
$stagingDir = poznoteExportOpenStagingDir('poznote_export_structured');

$readmeContent = "# Poznote Structured Export\n\n";
$readmeContent .= "This archive contains your Poznote notes organized in folders matching your Poznote folder structure.\n\n";
$readmeContent .= "**Workspace:** " . $workspaceName . "\n\n";
$readmeContent .= "**Export date:** " . date('Y-m-d H:i:s') . "\n\n";
$readmeContent .= "## Structure\n\n";
if ($workspace === null) {
    $readmeContent .= "- Each workspace is a directory at the root of this archive\n";
}
$readmeContent .= "- Each folder from Poznote is represented as a directory in this archive\n";
$readmeContent .= "- Notes and task lists are saved as .md files, drawings as .html\n";
$readmeContent .= "- Markdown files include YAML front matter with metadata (title, tags, dates, attachments)\n";
$readmeContent .= "- Links between notes and to attachments are relative paths inside this archive\n";
$readmeContent .= "- Two notes whose file names would be the same are both kept, the second one as \"Title (1)\"\n";
$readmeContent .= "- Attachments are in the attachments/ directory\n\n";
$readmeContent .= "Importing this archive in Poznote (Settings > Import) recreates the folders, the notes, their attachments and the links between them.\n";

$result = poznoteWriteStructuredExport($con, $zip, $stagingDir, $workspace, null, $skipS3Attachments, $readmeContent);
$fileCount = $result['notes'];

// A bucket error means the fetches after it were skipped, so the archive
// may silently miss attachments. Refuse rather than ship it (same rule
// as the complete backup in backup_zip.php).
if ($result['s3_failed']) {
    $zip->close();
    @unlink($zipFileName);
    ob_end_clean();
    http_response_code(502);
    die(t('backup_export.errors.s3_unreachable', [],
        'The S3 bucket could not be read while building the archive, so some attachments would be missing from it. Nothing was saved. Check the bucket and try again.'));
}

$zip->close();

// Clear any output buffer
ob_end_clean();

// Check if ZIP file was created successfully
if (!file_exists($zipFileName)) {
    die('Export file could not be created - ZIP file not found');
}

if (filesize($zipFileName) == 0) {
    unlink($zipFileName);
    die('Export file could not be created - ZIP file is empty');
}

// Send file to browser
$downloadFileName = 'poznote_structured_' . $safeWorkspaceName . '_' . $dateStr . '.zip';
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . $downloadFileName . '"');
header('Content-Length: ' . filesize($zipFileName));
header('Cache-Control: no-cache, must-revalidate');
header('Expires: 0');

poznoteSendFile($zipFileName);
unlink($zipFileName);
?>
