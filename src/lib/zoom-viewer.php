<?php
/**
 * Scripts of the full-screen image viewer (js/zoom-viewer.js,
 * js/image-viewer.js) for a page that has neither index.php's bundles nor
 * window.t: the attachments pages. The labels travel with them.
 *
 * @return string The <script> tags, to print before the page's own script.
 */
function poznoteRenderImageViewerScripts(): string {
    $strings = [];
    foreach ([
        'slash_menu.image' => 'Image',
        'note_link_preview.error' => 'The preview could not be loaded',
        'mermaid_zoom.zoom_in' => 'Zoom in',
        'mermaid_zoom.zoom_out' => 'Zoom out',
        'mermaid_zoom.fit' => 'Fit to screen',
        'mermaid_zoom.actual_size' => 'Actual size',
        'common.close' => 'Close',
    ] as $key => $fallback) {
        $strings[$key] = t($key, [], $fallback);
    }
    $html = '<script type="application/json" id="zoom-viewer-strings">'
        . json_encode($strings, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
        . '</script>';
    foreach (['js/pwa-helpers.js', 'js/zoom-viewer.js', 'js/image-viewer.js'] as $file) {
        $html .= "\n\t" . '<script src="' . poznoteAsset($file) . '"></script>';
    }
    return $html . "\n";
}
