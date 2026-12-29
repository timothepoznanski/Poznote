// draw.io diagrams attached to a note (discussion #1849), read-only.
//
// A .drawio attachment shows its first page in its preview (the tiles above a
// note and the preview of an attachment card, js/attachments.js and
// lib/attachments.php; the thumbnail of the attachments page,
// js/attachments-page.js); a click opens the whole diagram, every page, with
// zoom and pan, in a full-screen viewer (css/components/drawio-viewer.css).
//
// The draw.io viewer (js/drawio/, ~5 MB, plus ~4 MB of shape libraries loaded
// only when a diagram needs them) never runs in this page: it lives in
// drawio_sandbox.php, an <iframe sandbox="allow-scripts"> with an opaque
// origin and no network access. This page reads the file with the session,
// hands the XML to the frame, and gets back an SVG, shown as an <img>, where
// nothing can run. One hidden frame draws every tile; the viewer gets a frame
// of its own each time it opens.
(function () {
    'use strict';

    // A preview: the tile of a note (lib/attachments.php, js/attachments.js)
    // or the thumbnail of the attachments page (js/attachments-page.js)
    var PREVIEW = '[data-drawio-src]';
    var SELECTOR = PREVIEW + ':not([data-drawio-state])';
    var MAX_BYTES = 20 * 1024 * 1024;
    var SANDBOX_URL = 'drawio_sandbox.php';

    // Pages without window.t (the attachments page) hand the labels over in
    // <script type="application/json" id="drawio-viewer-strings">
    var pageStrings = null;
    function tl(key, fallback, vars) {
        if (typeof window.t === 'function') return window.t(key, vars || null, fallback);
        if (pageStrings === null) {
            pageStrings = {};
            var node = document.getElementById('drawio-viewer-strings');
            if (node) {
                try { pageStrings = JSON.parse(node.textContent || '{}') || {}; } catch (e) { pageStrings = {}; }
            }
        }
        return typeof pageStrings[key] === 'string' ? pageStrings[key] : fallback;
    }

    // --- Reading a file ---------------------------------------------------

    var xmlCache = new Map(); // src -> Promise<string>

    function readXml(src) {
        if (!xmlCache.has(src)) {
            var promise = fetch(src, { credentials: 'same-origin' }).then(function (response) {
                if (!response.ok) throw new Error('HTTP ' + response.status);
                var length = parseInt(response.headers.get('Content-Length') || '0', 10);
                if (length > MAX_BYTES) throw new Error('too large');
                return response.text();
            }).then(function (text) {
                if (text.length > MAX_BYTES) throw new Error('too large');
                return text;
            });
            promise.catch(function () { xmlCache.delete(src); });
            xmlCache.set(src, promise);
        }
        return xmlCache.get(src);
    }

    function createSandboxFrame(className) {
        var frame = document.createElement('iframe');
        // allow-scripts without allow-same-origin: an opaque origin
        frame.setAttribute('sandbox', 'allow-scripts');
        frame.setAttribute('referrerpolicy', 'no-referrer');
        frame.setAttribute('tabindex', '-1');
        frame.className = className;
        frame.src = SANDBOX_URL;
        return frame;
    }

    // Messages from a frame are told apart by the window that sent them:
    // an opaque origin is "null" for every sandboxed frame
    function onFrameMessage(frame, handler) {
        function listener(event) {
            if (!frame.contentWindow || event.source !== frame.contentWindow) return;
            if (!event.data || typeof event.data !== 'object') return;
            handler(event.data);
        }
        window.addEventListener('message', listener);
        return function () { window.removeEventListener('message', listener); };
    }

    // --- The hidden frame that draws the tiles ----------------------------

    var renderer = null; // { frame, ready: Promise, pending: Map }
    var nextId = 1;

    function getRenderer() {
        if (renderer) return renderer;
        var frame = createSandboxFrame('drawio-render-frame');
        frame.setAttribute('aria-hidden', 'true');
        var pending = new Map();
        var markReady;
        var ready = new Promise(function (resolve) { markReady = resolve; });
        onFrameMessage(frame, function (data) {
            if (data.type === 'drawio-ready') {
                markReady();
            } else if ((data.type === 'rendered' || data.type === 'failed') && pending.has(data.id)) {
                var job = pending.get(data.id);
                pending.delete(data.id);
                if (data.type === 'rendered' && typeof data.svg === 'string' && data.svg !== '') job.resolve(data);
                else job.reject(new Error('failed'));
            }
        });
        document.body.appendChild(frame);
        renderer = { frame: frame, ready: ready, pending: pending };
        return renderer;
    }

    function renderSvg(xml) {
        var r = getRenderer();
        return r.ready.then(function () {
            return new Promise(function (resolve, reject) {
                var id = nextId++;
                r.pending.set(id, { resolve: resolve, reject: reject });
                // '*': the frame's origin is opaque, it has no name to target.
                // The frame is ours, found by its window, not by an origin.
                r.frame.contentWindow.postMessage({ type: 'render', id: id, xml: xml }, '*');
                window.setTimeout(function () {
                    if (r.pending.has(id)) {
                        r.pending.delete(id);
                        reject(new Error('timeout'));
                    }
                }, 30000);
            });
        });
    }

    var images = new Map(); // src -> Promise<blob URL>

    function imageFor(src) {
        if (!images.has(src)) {
            var promise = readXml(src).then(renderSvg).then(function (result) {
                var blob = new Blob([result.svg], { type: 'image/svg+xml' });
                return URL.createObjectURL(blob);
            });
            promise.catch(function () { images.delete(src); });
            images.set(src, promise);
        }
        return images.get(src);
    }

    function show(tile) {
        var src = tile.getAttribute('data-drawio-src');
        tile.setAttribute('data-drawio-state', 'loading');
        imageFor(src).then(function (url) {
            var img = document.createElement('img');
            img.className = 'note-attachment-preview-drawio-image';
            img.alt = '';
            img.decoding = 'async';
            img.draggable = false;
            img.src = url;
            tile.textContent = '';
            tile.appendChild(img);
            tile.setAttribute('data-drawio-state', 'ready');
        }, function () {
            tile.setAttribute('data-drawio-state', 'error');
        });
    }

    var visibility = typeof IntersectionObserver === 'function'
        ? new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (!entry.isIntersecting) return;
                visibility.unobserve(entry.target);
                show(entry.target);
            });
        }, { rootMargin: '300px' })
        : null;

    function scan(root) {
        var tiles = (root || document).querySelectorAll(SELECTOR);
        Array.prototype.forEach.call(tiles, function (tile) {
            tile.setAttribute('data-drawio-state', 'waiting');
            if (visibility) visibility.observe(tile);
            else show(tile);
        });
    }

    // --- The full-screen viewer -------------------------------------------
    //
    // It is a page of its own (drawio_viewer.php), opened in a new tab from
    // every place that shows a diagram; this file draws it there.

    var viewer = null;

    function makeButton(className, icon, label) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'drawio-viewer-btn ' + className;
        btn.setAttribute('aria-label', label);
        btn.title = label;
        if (icon) btn.innerHTML = '<i class="lucide ' + icon + '" aria-hidden="true"></i>';
        return btn;
    }

    function send(name, value) {
        if (!viewer || !viewer.ready) return;
        viewer.frame.contentWindow.postMessage({ type: 'command', name: name, value: value }, '*');
    }

    function paintPages(page, pages) {
        if (!viewer) return;
        viewer.page = page;
        var several = pages > 1;
        viewer.prev.hidden = !several;
        viewer.next.hidden = !several;
        viewer.pages.hidden = !several;
        viewer.pages.textContent = (page + 1) + ' / ' + pages;
        viewer.prev.disabled = page <= 0;
        viewer.next.disabled = page >= pages - 1;
    }

    function showError() {
        if (!viewer) return;
        viewer.frame.hidden = true;
        viewer.message.hidden = false;
        viewer.message.textContent = tl('drawio.viewer.failed', 'This diagram could not be read.');
    }


    var VIEWER_PAGE = 'drawio_viewer.php';

    /**
     * Opens the viewer page of an attachment in a new tab. src: the file's
     * address (/api/v1/notes/N/attachments/ID, its workspace kept). False
     * when src is not an attachment of this site.
     */
    function openInTab(src) {
        var ref = parseAttachmentHref(src);
        if (!ref) return false;
        var url = VIEWER_PAGE + '?note=' + encodeURIComponent(ref.noteId) +
            '&attachment=' + encodeURIComponent(ref.attachmentId);
        if (ref.workspace) url += '&workspace=' + encodeURIComponent(ref.workspace);
        window.open(url, '_blank', 'noopener');
        return true;
    }

    function openFromPreview(preview) {
        openInTab(preview.getAttribute('data-drawio-src'));
    }

    /** src: the file, read with the session; downloadUrl: the Download button. */
    function showViewer(src, name, downloadUrl) {
        if (viewer || !src) return;
        name = name || '';
        downloadUrl = downloadUrl || src;

        var root = document.createElement('div');
        root.className = 'drawio-viewer';
        root.setAttribute('role', 'dialog');
        root.setAttribute('aria-modal', 'true');
        root.setAttribute('aria-label', name || tl('mermaid_zoom.dialog', 'Diagram'));

        var frame = createSandboxFrame('drawio-viewer-frame');
        frame.setAttribute('tabindex', '0');
        frame.title = name || tl('mermaid_zoom.dialog', 'Diagram');

        var message = document.createElement('div');
        message.className = 'drawio-viewer-message';
        message.hidden = true;

        var toolbar = document.createElement('div');
        toolbar.className = 'drawio-viewer-toolbar';
        var title = document.createElement('span');
        title.className = 'drawio-viewer-title';
        title.textContent = name;
        title.title = name;
        var prev = makeButton('drawio-viewer-prev', 'lucide-chevron-left', tl('drawio.viewer.previous_page', 'Previous page'));
        var pages = document.createElement('span');
        pages.className = 'drawio-viewer-pages';
        var next = makeButton('drawio-viewer-next', 'lucide-chevron-right', tl('drawio.viewer.next_page', 'Next page'));
        var zoomOut = makeButton('drawio-viewer-zoom-out', 'lucide-minus', tl('mermaid_zoom.zoom_out', 'Zoom out'));
        var zoomIn = makeButton('drawio-viewer-zoom-in', 'lucide-plus', tl('mermaid_zoom.zoom_in', 'Zoom in'));
        var fitBtn = makeButton('drawio-viewer-fit', 'lucide-maximize', tl('mermaid_zoom.fit', 'Fit to screen'));
        var download = document.createElement('a');
        download.className = 'drawio-viewer-btn drawio-viewer-download';
        download.href = downloadUrl;
        download.setAttribute('download', '');
        download.setAttribute('aria-label', tl('common.download', 'Download'));
        download.title = tl('common.download', 'Download');
        download.innerHTML = '<i class="lucide lucide-download" aria-hidden="true"></i>';
        [title, prev, pages, next, zoomOut, zoomIn, fitBtn, download].forEach(function (el) {
            toolbar.appendChild(el);
        });

        root.appendChild(frame);
        root.appendChild(message);
        root.appendChild(toolbar);

        viewer = {
            root: root,
            frame: frame,
            message: message,
            prev: prev,
            next: next,
            pages: pages,
            page: 0,
            ready: false
        };
        paintPages(0, 1);

        var current = viewer;
        onFrameMessage(frame, function (data) {
            if (viewer !== current) return;
            if (data.type === 'drawio-ready') {
                current.ready = true;
                readXml(src).then(function (xml) {
                    if (viewer !== current) return;
                    frame.contentWindow.postMessage({ type: 'view', xml: xml }, '*');
                }, showError);
            } else if (data.type === 'state') {
                paintPages(Math.max(0, data.page | 0), Math.max(1, data.pages | 0));
            } else if (data.type === 'failed') {
                showError();
            }
        });

        prev.addEventListener('click', function () { send('page', viewer.page - 1); });
        next.addEventListener('click', function () { send('page', viewer.page + 1); });
        zoomOut.addEventListener('click', function () { send('zoomOut'); });
        zoomIn.addEventListener('click', function () { send('zoomIn'); });
        fitBtn.addEventListener('click', function () { send('fit'); });

        document.body.appendChild(root);
        document.documentElement.classList.add('drawio-viewer-open');
        frame.focus();
    }

    // A click on a preview opens the viewer in a new tab. In capture, ahead of
    // the link handling of a note, which would follow the tile's download link.
    document.addEventListener('click', function (event) {
        if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        var preview = event.target && event.target.closest ? event.target.closest(PREVIEW) : null;
        if (!preview) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        openFromPreview(preview);
    }, true);

    // A preview that is not a link (the thumbnail of the attachments page)
    // opens from the keyboard too
    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' && event.key !== ' ') return;
        var preview = event.target && event.target.matches && event.target.matches(PREVIEW + '[role="button"]') ? event.target : null;
        if (!preview) return;
        event.preventDefault();
        openFromPreview(preview);
    });

    // For a page that opens a diagram from a button of its own (the eye of
    // the attachments page)
    window.poznoteOpenDrawioViewer = function (src) {
        return openInTab(src);
    };

    // A .drawio / .dio attachment opens in the viewer instead of being
    // downloaded: the names row above the note and the Open entry of the
    // attachment menu ask here first. A .drawio.svg / .drawio.png is an image.
    function isDrawioFilename(name) {
        return /\.(?:drawio|dio)$/i.test(String(name || '').trim());
    }

    // --- Links to an attachment written in a note --------------------------
    //
    // A link (or attachment card) to /api/v1/notes/N/attachments/ID whose file
    // is a draw.io diagram opens the viewer too. The click must be decided
    // there and then (a window opened after an await is a blocked popup), so
    // the file name comes from what is already known: the attachments row or
    // the tiles of the note on screen, the list fetched when the pointer went
    // over the link, or the link's own text (an attachment card shows the
    // name). A file still unknown is opened as before.
    var ATTACHMENT_PATH = /^\/api\/v1\/notes\/(\d+)\/attachments\/([A-Za-z0-9_-]+)\/?$/;
    var LINK = 'a[href], [data-live-href]';
    var knownNames = {};
    var fetchedNotes = {};

    function parseAttachmentHref(href) {
        if (!href) return null;
        try {
            var url = new URL(href, window.location.origin);
            if (url.origin !== window.location.origin) return null;
            var match = url.pathname.match(ATTACHMENT_PATH);
            if (!match) return null;
            return {
                noteId: match[1],
                attachmentId: match[2],
                workspace: url.searchParams.get('workspace') || '',
                download: url.searchParams.get('download') === '1'
            };
        } catch (e) {
            return null;
        }
    }

    function nameOnPage(ref) {
        var id = String(ref.attachmentId).replace(/["\\]/g, '');
        var rowLink = document.querySelector('.note-attachments-row a.attachment-link[data-attachment-id="' + id + '"][data-note-id="' + ref.noteId + '"]');
        if (rowLink) return rowLink.textContent.trim();
        var cards = document.querySelector('.note-attachment-previews[data-note-id="' + ref.noteId + '"]');
        var card = cards && cards.querySelector('.note-attachment-preview[data-attachment-id="' + id + '"]');
        var nameEl = card && card.querySelector('.note-attachment-preview-file-name, .note-attachment-preview-caption a');
        return nameEl ? nameEl.textContent.trim() : '';
    }

    function rememberNoteAttachments(noteId) {
        if (fetchedNotes[noteId]) return;
        fetchedNotes[noteId] = true;
        fetch('/api/v1/notes/' + encodeURIComponent(noteId) + '/attachments', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        }).then(function (response) {
            return response.ok ? response.json() : null;
        }).then(function (data) {
            (data && Array.isArray(data.attachments) ? data.attachments : []).forEach(function (att) {
                if (att && att.id && att.original_filename) knownNames[noteId + ':' + att.id] = String(att.original_filename);
            });
        }).catch(function () {
            fetchedNotes[noteId] = false;
        });
    }

    function noteLinkAt(target) {
        var el = target && target.nodeType === 1 ? target : (target && target.parentElement);
        var link = el && el.closest ? el.closest(LINK) : null;
        return link && link.closest('.noteentry') ? link : null;
    }

    function linkHref(link) {
        return link.tagName === 'A' ? link.getAttribute('href') : link.getAttribute('data-live-href');
    }

    // The pointer going over a link to another note's attachment: learn the
    // names of that note's files before the click
    document.addEventListener('mouseover', function (event) {
        var link = noteLinkAt(event.target);
        var ref = link ? parseAttachmentHref(linkHref(link)) : null;
        if (ref && !ref.download && !nameOnPage(ref)) rememberNoteAttachments(ref.noteId);
    }, true);

    /**
     * True when the link was an attachment a viewer took: a draw.io diagram,
     * or an image where images open over the page (js/image-viewer.js).
     */
    window.poznoteFollowAttachmentLink = function (href, label) {
        var ref = parseAttachmentHref(href);
        if (!ref || ref.download) return false;
        var name = knownNames[ref.noteId + ':' + ref.attachmentId] || nameOnPage(ref) || String(label || '');
        if (window.poznoteOpenAttachmentInDrawioViewer(ref.noteId, ref.attachmentId, name)) return true;
        return typeof window.poznoteOpenAttachmentInImageViewer === 'function' &&
            window.poznoteOpenAttachmentInImageViewer(ref.noteId, ref.attachmentId, name);
    };

    window.poznoteOpenAttachmentInDrawioViewer = function (noteId, attachmentId, filename) {
        if (!noteId || !attachmentId || !isDrawioFilename(filename)) return false;
        var src = typeof window.buildAttachmentPreviewUrl === 'function'
            ? window.buildAttachmentPreviewUrl(noteId, attachmentId, false)
            : '/api/v1/notes/' + encodeURIComponent(noteId) + '/attachments/' + encodeURIComponent(attachmentId);
        return openInTab(src);
    };

    // --- Finding tiles ----------------------------------------------------

    // Tiles arrive with a note, a redrawn Markdown preview, a CodeMirror
    // widget or a rebuilt attachment row: one observer catches them all
    var scheduled = false;
    function schedule() {
        if (scheduled) return;
        scheduled = true;
        requestAnimationFrame(function () {
            scheduled = false;
            scan(document);
        });
    }

    function start() {
        // The viewer page (drawio_viewer.php) names its diagram on <body>
        var page = document.body.getAttribute('data-drawio-viewer-src');
        if (page) {
            showViewer(page, document.body.getAttribute('data-drawio-viewer-name') || '',
                document.body.getAttribute('data-drawio-viewer-download') || page);
            return;
        }
        scan(document);
        new MutationObserver(function (mutations) {
            // Typing adds nodes too: only look again when a draw.io tile came in
            for (var i = 0; i < mutations.length; i++) {
                var added = mutations[i].addedNodes;
                for (var j = 0; j < added.length; j++) {
                    var node = added[j];
                    if (node.nodeType === 1 && (node.matches(PREVIEW) || node.querySelector(PREVIEW))) {
                        schedule();
                        return;
                    }
                }
            }
        }).observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
