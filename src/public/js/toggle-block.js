/**
 * Toggle blocks (<details class="toggle-block">) of a Markdown note, as its
 * preview draws them, and the toggle titles its live rendering draws.
 *
 * The shape the preview holds once refresh() has been through it:
 *
 *     <details class="toggle-block">
 *       <summary class="toggle-header">Title</summary>
 *       <div class="toggle-content">…</div>
 *     </details>
 *
 * An empty title or body shows a placeholder: `data-ph` attributes drawn by
 * css/components/toggle-block.css, written again by refresh() every time a
 * note or a redrawn preview lands in the DOM, in the language of the page.
 * The open or closed state is kept per note in the browser, and the triangle
 * lights up under the pointer.
 */
(function () {
    'use strict';

    var BLOCK = 'details.toggle-block';

    function t(key, fallback) {
        return typeof window.t === 'function' ? window.t(key, null, fallback) : fallback;
    }

    function headerPlaceholder() {
        return t('slash_menu.toggle_placeholder', 'Toggle');
    }

    function contentPlaceholder() {
        return t('slash_menu.toggle_content_placeholder', 'Write inside the toggle here…');
    }

    /**
     * Give every toggle of `root` its placeholders back. Also drops the
     * contenteditable="true" that older blocks carry on their content, which
     * would let the reader type in a preview.
     */
    function refresh(root) {
        var scope = root && root.querySelectorAll ? root : document;
        var blocks;
        try {
            blocks = scope.querySelectorAll(BLOCK);
        } catch (e) {
            return;
        }
        var header = headerPlaceholder();
        var content = contentPlaceholder();
        Array.prototype.forEach.call(blocks, function (block) {
            var summary = block.querySelector(':scope > summary');
            if (summary) {
                summary.setAttribute('data-ph', header);
                adoptHeadingWrittenInHeader(summary);
            }
            wrapLooseBody(block, summary);
            Array.prototype.forEach.call(block.querySelectorAll(':scope > .toggle-content'), function (body) {
                body.setAttribute('data-ph', content);
                body.removeAttribute('contenteditable');
            });
        });
    }

    /**
     * The body of a toggle, in the one box the stylesheet draws the guide
     * line along. A toggle written in Markdown has none: its blocks are
     * rendered as the direct children of the <details>, which left the body
     * without its line and without its indent. Wrapping them here gives it
     * the one body the stylesheet expects.
     */
    function wrapLooseBody(block, summary) {
        if (block.querySelector(':scope > .toggle-content')) return;

        var loose = Array.prototype.filter.call(block.childNodes, function (node) {
            return node !== summary && (node.nodeType !== 3 || node.textContent.trim() !== '');
        });
        if (!loose.length) return;

        var body = document.createElement('div');
        body.className = 'toggle-content';
        block.insertBefore(body, loose[0]);
        loose.forEach(function (node) { body.appendChild(node); });
    }

    /**
     * A title whose whole text sits in a heading element, which is what an
     * API client or an older note may hold, is read as that heading's level:
     * the size is a class here (see HEADING_CLASS), and a heading left in the
     * title would bring its own margins into the line.
     */
    function adoptHeadingWrittenInHeader(header) {
        var heading = header.children.length === 1 ? header.firstElementChild : null;
        if (!heading || !/^H[1-6]$/.test(heading.tagName)) return;
        while (heading.firstChild) header.insertBefore(heading.firstChild, heading);
        heading.remove();
        setHeaderHeadingLevel(header, parseInt(heading.tagName.slice(1), 10));
    }

    // ------------------------------------------------- open or closed, kept
    //
    // A toggle opens again the way it was left. The choice is kept in the
    // browser, per note, a toggle being known by its rank among the note's
    // toggles, the way the folded state of a Markdown preview's code blocks
    // is (js/copy-code-on-focus.js). Not in the note: opening a toggle is
    // reading, not writing, and it would move the note's modified date and
    // rewrite the note for everyone who shares it. The cost is that it is
    // this browser's choice, which is what it is.
    var OPEN_STATE_KEY = 'toggle_open';
    var MAX_STORED_NOTES = 300;

    /** Every toggle of a note, in the order they are written in it. */
    function noteToggles(noteEntry) {
        // Not the toggles of an embedded note (js/note-embed.js): they are
        // not the note's, and they would shift every rank after them
        return Array.prototype.filter.call(noteEntry.querySelectorAll(BLOCK), function (block) {
            return !block.closest('.note-embed');
        });
    }

    function noteIdOf(noteEntry) {
        var id = noteEntry.getAttribute('data-note-id') || String(noteEntry.id || '').replace(/^entry/, '');
        return /^\d+$/.test(id) ? id : '';
    }

    function readStoredState() {
        try {
            var storage = window.__poznoteUserStorage || window.localStorage;
            var parsed = JSON.parse(storage.getItem(OPEN_STATE_KEY) || '{}');
            return parsed && typeof parsed === 'object' ? parsed : {};
        } catch (e) {
            return {};
        }
    }

    function storeState(block, isOpen) {
        var noteEntry = block.closest ? block.closest('.noteentry') : null;
        if (!noteEntry) return;
        var noteId = noteIdOf(noteEntry);
        var rank = noteToggles(noteEntry).indexOf(block);
        if (!noteId || rank === -1) return;
        try {
            var all = readStoredState();
            var note = all[noteId] && typeof all[noteId] === 'object' ? all[noteId] : {};
            note[rank] = isOpen ? 1 : 0;
            // Rewritten last, so the oldest notes are the ones dropped below
            delete all[noteId];
            all[noteId] = note;
            var ids = Object.keys(all);
            ids.slice(0, Math.max(0, ids.length - MAX_STORED_NOTES)).forEach(function (id) { delete all[id]; });
            (window.__poznoteUserStorage || window.localStorage).setItem(OPEN_STATE_KEY, JSON.stringify(all));
        } catch (e) {
            // (private mode, full storage: the choice lasts until the next redraw)
        }
    }

    /**
     * Put the toggles of `root` back the way they were left. Called when a
     * note lands in the DOM and again whenever a Markdown preview is redrawn
     * from its source, which says nothing about what the reader opened.
     */
    function restoreState(root) {
        var scope = root && root.querySelectorAll ? root : document;
        var entries = Array.prototype.slice.call(scope.querySelectorAll('.noteentry'));
        var own = scope.closest ? scope.closest('.noteentry') : null;
        if (scope.classList && scope.classList.contains('noteentry')) entries.push(scope);
        else if (own) entries.push(own);
        if (!entries.length) return;

        var all = readStoredState();
        entries.forEach(function (noteEntry) {
            var note = all[noteIdOf(noteEntry)];
            if (!note || typeof note !== 'object') return;
            noteToggles(noteEntry).forEach(function (block, rank) {
                if (note[rank] === undefined || block.open === !!note[rank]) return;
                // Putting a block back where it was is not an opening: a
                // redrawn Markdown preview is wired up a moment after it is
                // painted, and the slide would read as the page moving by
                // itself.
                block.classList.add('pz-no-anim');
                if (note[rank]) block.setAttribute('open', '');
                else block.removeAttribute('open');
                requestAnimationFrame(function () { block.classList.remove('pz-no-anim'); });
            });
        });
    }

    /**
     * A toggle was opened or closed. The event does not bubble, hence the
     * capture phase. A toggle outside a note (a public share) is not ours to
     * remember.
     */
    function onToggle(e) {
        var block = e.target;
        if (block.matches && block.matches(BLOCK)) storeState(block, block.open);
    }

    // A title can be shown at a heading's size. It is a class on the
    // <summary> and not an <hN> written inside it: a Markdown note keeps its
    // toggles as raw HTML, and its parser renders <details>, <summary>, <br>
    // and <u> and escapes everything else, so a heading written there would
    // show as the text "<h2>". A class survives the sanitizers and the
    // Markdown parser, and the triangle's offsets, written in em, follow the
    // title's size on their own.
    var HEADING_CLASS = /^toggle-h[1-6]$/;

    function setHeaderHeadingLevel(header, level) {
        Array.prototype.slice.call(header.classList).forEach(function (name) {
            if (HEADING_CLASS.test(name)) header.classList.remove(name);
        });
        if (level) header.classList.add('toggle-h' + level);
    }

    /**
     * Any title of a toggle under the pointer: the <summary> of a note or of
     * a page that only reads one, and the line a Markdown note's live
     * rendering draws in its place.
     */
    function hoveredHeader(e) {
        return e.target.closest
            ? e.target.closest('.toggle-block > .toggle-header, .cm-live-toggle-header')
            : null;
    }

    /**
     * How far from the left of a title its triangle reaches. A title in a
     * preview is the control as a whole, so the triangle lights up wherever
     * the pointer is on it. The live rendering's title is text: only the
     * triangle's own strip, which it draws in the line after whatever indent
     * the line carries (build/markdown-editor/src/live-preview.js uses the
     * same 22px).
     */
    function markerStripWidth(header) {
        if (header.classList.contains('cm-live-toggle-header')) {
            return 22 + (parseFloat(getComputedStyle(header).paddingLeft) || 0);
        }
        return Number.POSITIVE_INFINITY;
    }

    // Lighting the triangle is a class on <body>, not on the header: the
    // header is note content, and a runtime class put there is saved with
    // the note. The stylesheet pairs this class with :hover, and only one
    // header can be hovered at a time, so the pair names exactly one.
    var MARKER_HOVER_CLASS = 'pz-toggle-marker-hover';
    var markerLit = false;

    function litMarker(on) {
        on = !!on;
        if (markerLit === on || !document.body) return;
        markerLit = on;
        document.body.classList.toggle(MARKER_HOVER_CLASS, on);
    }

    /**
     * The triangle lights up under the pointer and takes the hand cursor:
     * the strip that toggles the block, so what is shown is what will happen.
     */
    function onPointerMove(e) {
        var header = hoveredHeader(e);
        litMarker(!!header
            && (e.clientX - header.getBoundingClientRect().left) <= markerStripWidth(header));
    }

    function init() {
        refresh(document);
        restoreState(document);
    }

    document.addEventListener('mousemove', onPointerMove);
    // Without capture, so this is the pointer leaving the page, not every
    // element it leaves on the way
    document.addEventListener('mouseleave', function () { litMarker(false); });
    document.addEventListener('toggle', onToggle, true);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    window.PoznoteToggleBlock = {
        refresh: refresh,
        restoreState: restoreState
    };
}());
