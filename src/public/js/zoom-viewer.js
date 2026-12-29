/* zoom-viewer.js
   The full-screen viewer behind an enlarged Mermaid diagram (issue #1551,
   js/mermaid-zoom.js) and an opened image (issue #1916, js/image-viewer.js):
   one element over the page with its own zoom and pan, since the browser zoom
   scales the whole app and the pages forbid the pinch. Wheel or pinch to zoom
   around the pointer, drag to pan, +/-/0/1 and the arrow keys from the
   keyboard. Escape, the close button and the browser's Back button close it
   and return to the note.

   window.poznoteZoomViewer.open({ element, size, label, ... }) shows it.
   Loaded ahead of the scripts that use it and of every popstate listener.
*/
(function () {
    'use strict';

    var MIN_SCALE = 0.05;
    var MAX_SCALE = 10;
    var STEP = 1.25;
    var DOUBLE_CLICK_STEP = 1.5; // #1830: x2 jumped past the detail people aimed at
    var DOUBLE_TAP_STEP = 2.5;
    var FIT_PADDING = 24;
    var KEY_PAN = 60;

    // A tap is a short press that stays in place; two of them, close in time
    // and place, are a double tap
    var TAP_MAX_MS = 250;
    var TAP_MAX_MOVE = 10;
    var DOUBLE_TAP_MS = 350;
    var DOUBLE_TAP_MOVE = 40;

    var viewer = null;
    var historyPushed = false; // a history entry of ours sits on top
    var poppingSelf = false;   // we asked for the history.back() in close()

    // Pages without window.t (the attachments pages) hand the labels over in
    // <script type="application/json" id="zoom-viewer-strings">
    // (lib/zoom-viewer.php)
    var pageStrings = null;
    function tl(key, fallback) {
        if (typeof window.t === 'function') return window.t(key, {}, fallback);
        if (pageStrings === null) {
            pageStrings = {};
            var node = document.getElementById('zoom-viewer-strings');
            if (node) {
                try { pageStrings = JSON.parse(node.textContent || '{}') || {}; } catch (e) { pageStrings = {}; }
            }
        }
        return typeof pageStrings[key] === 'string' ? pageStrings[key] : fallback;
    }

    function clamp(value, min, max) {
        return Math.min(max, Math.max(min, value));
    }

    function makeButton(className, icon, label) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'zoom-viewer-btn ' + className;
        btn.setAttribute('aria-label', label);
        btn.setAttribute('title', label);
        if (icon) btn.innerHTML = '<i class="lucide ' + icon + '" aria-hidden="true"></i>';
        return btn;
    }

    function applyTransform() {
        var v = viewer;
        v.element.style.width = (v.size.width * v.scale) + 'px';
        v.element.style.height = (v.size.height * v.scale) + 'px';
        v.canvas.style.transform = 'translate(' + v.x + 'px, ' + v.y + 'px)';
        v.level.textContent = Math.round(v.scale * 100) + '%';
        v.zoomOut.disabled = v.scale <= v.minScale;
        v.zoomIn.disabled = v.scale >= v.maxScale;
    }

    /** Zoom to `scale`, keeping the stage point (px, py) under the pointer. */
    function zoomTo(scale, px, py) {
        var v = viewer;
        var next = clamp(scale, v.minScale, v.maxScale);
        if (px === undefined) {
            var rect = v.stage.getBoundingClientRect();
            px = rect.width / 2;
            py = rect.height / 2;
        }
        v.x = px - (px - v.x) * next / v.scale;
        v.y = py - (py - v.y) * next / v.scale;
        v.scale = next;
        applyTransform();
    }

    /** Scale and centre the content so all of it shows. */
    function fit() {
        var v = viewer;
        var rect = v.stage.getBoundingClientRect();
        var toolbar = v.toolbar.getBoundingClientRect();
        var top = toolbar.bottom - rect.top;
        var availW = Math.max(1, rect.width - FIT_PADDING * 2);
        var availH = Math.max(1, rect.height - top - FIT_PADDING * 2);
        var scale = Math.min(availW / v.size.width, availH / v.size.height, v.maxFit);
        // Content too large for the usual smallest scale still fits
        v.minScale = Math.min(MIN_SCALE, scale);
        v.scale = v.fitScale = clamp(scale, v.minScale, v.maxScale);
        v.x = (rect.width - v.size.width * v.scale) / 2;
        v.y = top + FIT_PADDING + (availH - v.size.height * v.scale) / 2;
        applyTransform();
    }

    function actualSize() {
        zoomTo(1);
    }

    function stagePoint(event) {
        var rect = viewer.stage.getBoundingClientRect();
        return { x: event.clientX - rect.left, y: event.clientY - rect.top };
    }

    function onWheel(event) {
        event.preventDefault();
        var delta = event.deltaY;
        if (event.deltaMode === 1) delta *= 16;
        else if (event.deltaMode === 2) delta *= 400;
        // A trackpad pinch arrives as a wheel event with ctrlKey and small deltas.
        var factor = Math.exp(-delta * (event.ctrlKey ? 0.01 : 0.0015));
        var point = stagePoint(event);
        zoomTo(viewer.scale * factor, point.x, point.y);
    }

    function pointerPair() {
        var ids = Object.keys(viewer.pointers);
        var a = viewer.pointers[ids[0]];
        var b = viewer.pointers[ids[1]];
        return {
            distance: Math.max(1, Math.hypot(a.x - b.x, a.y - b.y)),
            x: (a.x + b.x) / 2,
            y: (a.y + b.y) / 2
        };
    }

    function startGesture() {
        var v = viewer;
        var count = Object.keys(v.pointers).length;
        v.gesture = null;
        if (count === 1) {
            var p = v.pointers[Object.keys(v.pointers)[0]];
            v.gesture = { type: 'pan', startX: p.x, startY: p.y, x: v.x, y: v.y };
        } else if (count === 2) {
            var pair = pointerPair();
            v.gesture = { type: 'pinch', distance: pair.distance, cx: pair.x, cy: pair.y, scale: v.scale, x: v.x, y: v.y };
        }
        v.stage.classList.toggle('is-panning', !!v.gesture);
    }

    function onPointerDown(event) {
        if (event.pointerType === 'mouse' && event.button !== 0) return;
        if (event.target.closest('.zoom-viewer-toolbar')) return;
        event.preventDefault();
        noteTapStart(event);
        try { viewer.stage.setPointerCapture(event.pointerId); } catch (e) { /* pointer already gone */ }
        viewer.pointers[event.pointerId] = stagePoint(event);
        startGesture();
    }

    function onPointerMove(event) {
        var v = viewer;
        if (!v.pointers[event.pointerId] || !v.gesture) return;
        v.pointers[event.pointerId] = stagePoint(event);
        var g = v.gesture;
        if (g.type === 'pan') {
            var p = v.pointers[event.pointerId];
            // A finger that only taps shakes a little
            if (Math.hypot(p.x - g.startX, p.y - g.startY) > TAP_MAX_MOVE) v.moved = true;
            v.x = g.x + p.x - g.startX;
            v.y = g.y + p.y - g.startY;
            applyTransform();
        } else if (g.type === 'pinch' && Object.keys(v.pointers).length >= 2) {
            var pair = pointerPair();
            var next = clamp(g.scale * pair.distance / g.distance, v.minScale, v.maxScale);
            // The point under the fingers' midpoint at the start follows the midpoint.
            v.x = pair.x - (g.cx - g.x) * next / g.scale;
            v.y = pair.y - (g.cy - g.y) * next / g.scale;
            v.scale = next;
            v.moved = true;
            applyTransform();
        }
    }

    function onPointerUp(event) {
        if (!viewer.pointers[event.pointerId]) return;
        delete viewer.pointers[event.pointerId];
        startGesture();
        if (event.type === 'pointerup') noteTapEnd(event);
    }

    // --- Double tap ---------------------------------------------------------
    // Read from the pointer events: iOS does not reliably send a dblclick for
    // one, and a browser that does must not zoom a second time on it.

    function noteTapStart(event) {
        var v = viewer;
        v.tap = null;
        if (!v.tapZoom || event.pointerType !== 'touch' || Object.keys(v.pointers).length) {
            v.lastTap = null;
            return;
        }
        var point = stagePoint(event);
        v.tap = { x: point.x, y: point.y, time: event.timeStamp };
    }

    function noteTapEnd(event) {
        var v = viewer;
        var tap = v.tap;
        v.tap = null;
        if (!tap) return;
        var point = stagePoint(event);
        if (event.timeStamp - tap.time > TAP_MAX_MS || Math.hypot(point.x - tap.x, point.y - tap.y) > TAP_MAX_MOVE) {
            v.lastTap = null;
            return;
        }
        var last = v.lastTap;
        if (!last || tap.time - last.time > DOUBLE_TAP_MS || Math.hypot(tap.x - last.x, tap.y - last.y) > DOUBLE_TAP_MOVE) {
            v.lastTap = tap;
            return;
        }
        v.lastTap = null;
        v.ignoreDoubleClickUntil = event.timeStamp + 500;
        if (v.scale > v.fitScale * 1.05) {
            v.moved = false;
            fit();
        } else {
            v.moved = true;
            zoomTo(v.fitScale * DOUBLE_TAP_STEP, point.x, point.y);
        }
    }

    function onDoubleClick(event) {
        if (event.target.closest('.zoom-viewer-toolbar')) return;
        if (event.timeStamp < viewer.ignoreDoubleClickUntil) return;
        viewer.moved = true;
        var point = stagePoint(event);
        zoomTo(viewer.scale * (event.shiftKey ? 1 / DOUBLE_CLICK_STEP : DOUBLE_CLICK_STEP), point.x, point.y);
    }

    function onKeyDown(event) {
        if (!viewer) return;
        var handled = true;
        switch (event.key) {
            case 'Escape': close(); break;
            case '+': case '=': zoomTo(viewer.scale * STEP); break;
            case '-': case '_': zoomTo(viewer.scale / STEP); break;
            case '0': fit(); break;
            case '1': actualSize(); break;
            case 'ArrowLeft': viewer.x += KEY_PAN; applyTransform(); break;
            case 'ArrowRight': viewer.x -= KEY_PAN; applyTransform(); break;
            case 'ArrowUp': viewer.y += KEY_PAN; applyTransform(); break;
            case 'ArrowDown': viewer.y -= KEY_PAN; applyTransform(); break;
            case 'Tab': keepFocusInside(event); handled = false; break;
            default: handled = false;
        }
        if (handled) {
            event.preventDefault();
        }
        // The app's own shortcuts must not act on the note behind the viewer.
        event.stopPropagation();
    }

    function keepFocusInside(event) {
        var buttons = Array.prototype.slice.call(viewer.root.querySelectorAll('button:not(:disabled):not([hidden])'));
        if (!buttons.length) return;
        var first = buttons[0];
        var last = buttons[buttons.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        } else if (!viewer.root.contains(document.activeElement)) {
            event.preventDefault();
            first.focus();
        }
    }

    function onResize() {
        if (viewer && !viewer.moved) fit();
    }

    /**
     * Show `options.element` over the page, fitted to the screen.
     *   element      the element to zoom, sized by its style (an svg, an img)
     *   size         its natural { width, height }; omitted while it is still
     *                loading, setSize() on the returned handle then shows it
     *   label        accessible name of the dialog
     *   maxFit       largest scale the fit may use (a picture is not blown up
     *                past its own size); none by default
     *   maxScale     largest zoom
     *   tapZoom      a double tap goes from the fit to a closer view and back,
     *                as photo apps do
     *   returnFocus  false: the focus is not given back when it closes
     * Returns null when a viewer is already open.
     */
    function open(options) {
        if (viewer || !options || !options.element) return null;

        var root = document.createElement('div');
        root.className = 'zoom-viewer';
        root.setAttribute('role', 'dialog');
        root.setAttribute('aria-modal', 'true');
        root.setAttribute('aria-label', options.label || '');

        var stage = document.createElement('div');
        stage.className = 'zoom-viewer-stage';
        var canvas = document.createElement('div');
        canvas.className = 'zoom-viewer-canvas';
        canvas.appendChild(options.element);
        stage.appendChild(canvas);

        var toolbar = document.createElement('div');
        toolbar.className = 'zoom-viewer-toolbar';
        var zoomOut = makeButton('zoom-viewer-zoom-out', 'lucide-minus', tl('mermaid_zoom.zoom_out', 'Zoom out'));
        var level = makeButton('zoom-viewer-level', '', tl('mermaid_zoom.actual_size', 'Actual size'));
        var zoomIn = makeButton('zoom-viewer-zoom-in', 'lucide-plus', tl('mermaid_zoom.zoom_in', 'Zoom in'));
        var fitBtn = makeButton('zoom-viewer-fit', 'lucide-maximize', tl('mermaid_zoom.fit', 'Fit to screen'));
        var closeBtn = makeButton('zoom-viewer-close', 'lucide-x', tl('common.close', 'Close'));
        [zoomOut, level, zoomIn, fitBtn, closeBtn].forEach(function (btn) { toolbar.appendChild(btn); });

        root.appendChild(stage);
        root.appendChild(toolbar);
        document.body.appendChild(root);

        var active = document.activeElement;
        var v = viewer = {
            root: root,
            stage: stage,
            canvas: canvas,
            element: options.element,
            toolbar: toolbar,
            level: level,
            zoomIn: zoomIn,
            zoomOut: zoomOut,
            size: options.size || { width: 1, height: 1 },
            maxFit: options.maxFit || Infinity,
            maxScale: options.maxScale || MAX_SCALE,
            minScale: MIN_SCALE,
            fitScale: 1,
            tapZoom: options.tapZoom === true,
            tap: null,
            lastTap: null,
            ignoreDoubleClickUntil: 0,
            scale: 1,
            x: 0,
            y: 0,
            pointers: {},
            gesture: null,
            moved: false,
            returnFocus: options.returnFocus === false ? null : active
        };

        zoomOut.addEventListener('click', function () { viewer.moved = true; zoomTo(viewer.scale / STEP); });
        zoomIn.addEventListener('click', function () { viewer.moved = true; zoomTo(viewer.scale * STEP); });
        level.addEventListener('click', function () { viewer.moved = true; actualSize(); });
        fitBtn.addEventListener('click', function () { viewer.moved = false; fit(); });
        closeBtn.addEventListener('click', function () { close(); });

        stage.addEventListener('wheel', function (e) { viewer.moved = true; onWheel(e); }, { passive: false });
        stage.addEventListener('pointerdown', onPointerDown);
        stage.addEventListener('pointermove', onPointerMove);
        stage.addEventListener('pointerup', onPointerUp);
        stage.addEventListener('pointercancel', onPointerUp);
        stage.addEventListener('dblclick', onDoubleClick);
        document.addEventListener('keydown', onKeyDown, true);
        window.addEventListener('resize', onResize);
        // A phone being turned: iOS may send resize before the new layout
        if (typeof ResizeObserver === 'function') {
            v.sizeObserver = new ResizeObserver(onResize);
            v.sizeObserver.observe(stage);
        }
        document.documentElement.classList.add('zoom-viewer-open');

        // An entry of our own on the same URL, so Back closes the viewer
        // instead of leaving the note.
        try {
            history.pushState({ poznoteZoomViewer: true }, '', window.location.href);
            historyPushed = true;
        } catch (e) { /* no history entry: Back keeps its usual meaning */ }

        root.classList.toggle('is-loading', !options.size);
        fit();
        closeBtn.focus();

        return {
            /** The content has loaded: show it at this natural size. */
            setSize: function (size) {
                if (viewer !== v) return;
                v.size = size;
                v.moved = false;
                root.classList.remove('is-loading');
                fit();
            },
            /** The content cannot be shown: say so in its place. */
            fail: function (text) {
                if (viewer !== v) return;
                root.classList.remove('is-loading');
                root.classList.add('is-failed');
                [zoomOut, level, zoomIn, fitBtn].forEach(function (btn) { btn.hidden = true; });
                var message = document.createElement('div');
                message.className = 'zoom-viewer-message';
                message.setAttribute('role', 'alert');
                message.textContent = text;
                root.insertBefore(message, toolbar);
            }
        };
    }

    /** fromBack: the Back button already dropped our history entry. */
    function close(fromBack) {
        if (!viewer) return;
        var v = viewer;
        viewer = null;
        document.removeEventListener('keydown', onKeyDown, true);
        window.removeEventListener('resize', onResize);
        if (v.sizeObserver) v.sizeObserver.disconnect();
        document.documentElement.classList.remove('zoom-viewer-open');
        if (v.root.parentNode) v.root.parentNode.removeChild(v.root);
        if (v.returnFocus && document.contains(v.returnFocus) && typeof v.returnFocus.focus === 'function') {
            v.returnFocus.focus();
        }
        if (fromBack !== true && historyPushed) {
            // Closed from the viewer itself: drop the entry pushed in open().
            poppingSelf = true;
            try {
                history.back();
            } catch (e) {
                poppingSelf = false;
                historyPushed = false;
            }
        }
    }

    // Registered while this file is parsed, ahead of the app's own popstate
    // listeners, so the entry we own never reaches them (they would reload
    // the note).
    window.addEventListener('popstate', function (event) {
        if (poppingSelf) {
            poppingSelf = false;
            historyPushed = false;
            event.stopImmediatePropagation();
            return;
        }
        if (!historyPushed) return;
        historyPushed = false;
        close(true);
        event.stopImmediatePropagation();
    });

    window.poznoteZoomViewer = {
        open: open,
        close: function () { close(); },
        isOpen: function () { return viewer !== null; },
        text: tl
    };
})();
