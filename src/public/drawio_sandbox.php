<?php
/**
 * The frame that draws draw.io diagrams (discussion #1849).
 *
 * js/drawio-preview.js loads it as <iframe sandbox="allow-scripts">: an opaque
 * origin, cut off from Poznote's cookies, storage and DOM. The policy below
 * refuses every request but the files of js/drawio/ (the viewer, its shape
 * libraries and images), which nginx serves readable cross-origin for this
 * reason: a file from 'self' is a cross-origin load for an opaque origin.
 * The diagram comes in by postMessage, see js/drawio/sandbox.js.
 *
 * A page and not a static .html only so that its script URLs carry a
 * version: scripts are cached for a year (immutable).
 *
 * Reads no database and opens no session: nothing here is private.
 */

require_once __DIR__ . '/../version_helper.php';

function poznoteDrawioSandboxAsset(string $path): string
{
    $mtime = @filemtime(__DIR__ . '/' . $path);
    $version = getAppVersion() . ($mtime ? '-' . $mtime : '');
    return htmlspecialchars($path . '?v=' . rawurlencode($version), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

header('Content-Type: text/html; charset=UTF-8');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'unsafe-inline'; img-src 'self' data: blob:; connect-src 'self'; font-src data:; base-uri 'none'; form-action 'none'");
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');
?>
<!DOCTYPE html>
<html lang="en" data-stencils="<?php echo poznoteDrawioSandboxAsset('js/drawio/stencils.min.js'); ?>">
<head>
<meta charset="utf-8">
<title>draw.io</title>
<style>
html, body { margin: 0; height: 100%; overflow: hidden; background: #ffffff; color-scheme: light; }
#drawio-view { position: absolute; inset: 0; }
</style>
</head>
<body>
<div id="drawio-view"></div>
<script src="<?php echo poznoteDrawioSandboxAsset('js/drawio/sandbox.js'); ?>"></script>
<script src="<?php echo poznoteDrawioSandboxAsset('js/drawio/viewer-static.min.js'); ?>"></script>
</body>
</html>
