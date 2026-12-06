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

$folder_id = $_GET['folder_id'] ?? null;

if ($folder_id === null || !is_numeric($folder_id)) {
    ob_end_clean();
    die('Invalid folder ID');
}

$stmt = $con->prepare('SELECT name, workspace FROM folders WHERE id = ?');
$stmt->execute([$folder_id]);
$folder = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$folder) {
    ob_end_clean();
    die('Folder not found');
}

$folder_name = $folder['name'];
$workspace = $folder['workspace'];

$rootPath = getEntriesPath();

if (!$rootPath) {
    ob_end_clean();
    die('Entries directory not found in any expected location');
}

$zip = new ZipArchive();
$tempDir = sys_get_temp_dir();
$zipFileName = $tempDir . '/poznote_folder_' . uniqid() . '.zip';

$result = $zip->open($zipFileName, ZipArchive::CREATE | ZipArchive::OVERWRITE);
if ($result !== TRUE) {
    ob_end_clean();
    die('Cannot create ZIP file. Error code: ' . $result);
}

// Note bodies are rewritten before archiving (front matter, attachment paths,
// copy buttons) and used to be handed to ZipArchive::addFromString(), which
// keeps every one of them in memory until close(). They are staged on disk
// instead, so the peak is one note rather than the whole export.
$stagingDir = poznoteExportOpenStagingDir('poznote_export_folder');

$readmeContent = "# Poznote Folder Export: " . $folder_name . "\n\n";
$readmeContent .= "This archive contains the folder '" . $folder_name . "' and all its contents from Poznote.\n\n";
$readmeContent .= "Export date: " . date('Y-m-d H:i:s') . "\n\n";
$readmeContent .= "## Structure\n\n";
$readmeContent .= "- The folder and its subfolders are directories in this archive\n";
$readmeContent .= "- Notes and task lists are saved as .md files, drawings as .html\n";
$readmeContent .= "- Markdown files include YAML front matter with metadata (title, tags, dates, attachments)\n";
$readmeContent .= "- Links between notes and to attachments are relative paths inside this archive\n";
$readmeContent .= "- Attachments are in the attachments/ directory\n\n";
$readmeContent .= "Importing this archive in Poznote (Settings > Import) recreates the folder, its notes, their attachments and the links between them.\n";

$result = poznoteWriteStructuredExport($con, $zip, $stagingDir, $workspace, (int)$folder_id, false, $readmeContent);

if ($result['s3_failed']) {
    $zip->close();
    @unlink($zipFileName);
    ob_end_clean();
    http_response_code(502);
    die(t('backup_export.errors.s3_unreachable', [],
        'The S3 bucket could not be read while building the archive, so some attachments would be missing from it. Nothing was saved. Check the bucket and try again.'));
}

$zip->close();

ob_end_clean();

if (!file_exists($zipFileName)) {
    die('Export file could not be created - ZIP file not found');
}

if (filesize($zipFileName) == 0) {
    unlink($zipFileName);
    die('Export file could not be created - ZIP file is empty');
}

$safeFilename = sanitizeFilename($folder_name);

header('Content-Type: application/zip');
header('Content-Disposition: ' . poznoteContentDisposition('attachment', $safeFilename . '_export.zip', 'folder'));
header('Content-Length: ' . filesize($zipFileName));
header('Cache-Control: no-cache, must-revalidate');
header('Expires: 0');

poznoteSendFile($zipFileName);
unlink($zipFileName);
?>
