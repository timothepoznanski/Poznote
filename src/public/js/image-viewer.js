/* image-viewer.js
   Opens an image over the page instead of in a new tab (issue #1916). In an
   installed app a new tab is not one: iOS shows the bare image in the app's
   own window, with no tab to close and no Back button, and the app is stuck on
   it. On a phone the pages also forbid the pinch, so an image could not be
   looked at closely from a note.

   Used on touch screens and in the installed app; a desktop browser keeps its
   tab, so every function here answers false there and the caller goes on as
   before. Zoom, pan and closing are js/zoom-viewer.js.
*/
(function () {
    'use strict';

    // The media of an image's preview tile (lib/attachments.php,
    // js/attachments.js): a PDF and a draw.io tile are pictures of a file that
    // opens some other way
    var IMAGE_TILE = 'a.note-attachment-preview-media[href]' +
        ':not(.note-attachment-preview-pdf-page):not(.note-attachment-preview-drawio-page)';
    var IMAGE_NAME = /\.(?:avif|bmp|gif|heic|heif|ico|jpe?g|png|svg|webp)$/i;
    var MAX_SCALE = 4;

    function isTouchScreen() {
        return !!(window.matchMedia && window.matchMedia('(hover: none) and (pointer: coarse)').matches);
    }

    function isWanted() {
        return isTouchScreen() ||
            (typeof window.isStandalonePwaMode === 'function' && window.isStandalonePwaMode());
    }

    function isImageName(name) {
        return IMAGE_NAME.test(String(name || '').trim());
    }

    /** Show the image at `src`. False when it is not for this viewer to open. */
    function open(src, name) {
        var zoom = window.poznoteZoomViewer;
        if (!src || !zoom || !isWanted()) return false;
        if (zoom.isOpen()) return true;

        var img = document.createElement('img');
        img.alt = name || '';
        img.draggable = false;
        var shown = zoom.open({
            element: img,
            label: name || zoom.text('slash_menu.image', 'Image'),
            maxFit: 1,
            maxScale: MAX_SCALE,
            tapZoom: true,
            // Back in the editor, the focus would bring the keyboard up
            returnFocus: !isTouchScreen()
        });
        if (!shown) return false;

        img.addEventListener('load', function () {
            // An SVG may name no size of its own
            shown.setSize({ width: img.naturalWidth || 800, height: img.naturalHeight || 600 });
        });
        img.addEventListener('error', function () {
            shown.fail(zoom.text('note_link_preview.error', 'The preview could not be loaded'));
        });
        img.src = src;
        return true;
    }

    window.poznoteOpenImageViewer = open;

    /**
     * Same for an attachment known by its ids and file name: the names row
     * above the note, the Open entry of the attachment menu, a link to an
     * attachment written in a note.
     */
    window.poznoteOpenAttachmentInImageViewer = function (noteId, attachmentId, filename) {
        if (!noteId || !attachmentId || !isImageName(filename)) return false;
        var src = typeof window.buildAttachmentPreviewUrl === 'function'
            ? window.buildAttachmentPreviewUrl(noteId, attachmentId, false)
            : '/api/v1/notes/' + encodeURIComponent(noteId) + '/attachments/' + encodeURIComponent(attachmentId);
        return open(src, String(filename).trim());
    };

    // A tap on an image's preview tile. In capture, ahead of the link handling
    // of a note, which would open the file in a new tab.
    document.addEventListener('click', function (event) {
        if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        var tile = event.target && event.target.closest ? event.target.closest(IMAGE_TILE) : null;
        var picture = tile && tile.querySelector('img');
        if (!picture || !open(tile.href, picture.alt)) return;
        event.preventDefault();
        event.stopImmediatePropagation();
    }, true);
})();
