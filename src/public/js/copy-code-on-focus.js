/* copy-code-on-focus.js
   Adds copy buttons to code blocks and provides clipboard functionality.
*/
(function () {
    'use strict';

    var COPY_ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>';
    var CHECK_ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>';
    var DELETE_ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path><line x1="10" y1="11" x2="10" y2="17"></line><line x1="14" y1="11" x2="14" y2="17"></line></svg>';

    // Gutter toggle: a "list with numbers" glyph, shown struck through when the
    // block currently hides its line numbers. The glyphs of the buttons in a
    // block's corner are all drawn across the same 18 to 20 units of their
    // 24-unit box as the copy and bin icons, so the row reads as one size
    // (Lucide's list-ordered and chevrons only fill 12 to 17 of them).
    var LINE_NUMBERS_ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="10" y1="4" x2="21" y2="4"></line><line x1="10" y1="12" x2="21" y2="12"></line><line x1="10" y1="20" x2="21" y2="20"></line><path d="M4 4h1v6"></path><path d="M4 10h2"></path><path d="M6.5 20H3.5c0-1.4 3-2.4 3-4s-1.6-2-3-1.2"></path></svg>';
    var LINE_NUMBERS_OFF_ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="10" y1="4" x2="21" y2="4"></line><line x1="10" y1="12" x2="21" y2="12"></line><line x1="10" y1="20" x2="21" y2="20"></line><path d="M4 4h1v6"></path><path d="M4 10h2"></path><path d="M6.5 20H3.5c0-1.4 3-2.4 3-4s-1.6-2-3-1.2"></path><line x1="2" y1="22" x2="22" y2="2"></line></svg>';

    // Wrap toggle: lines of text with a return arrow, struck through when the
    // block currently lets its long lines run off to the side.
    var WRAP_ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="3" y1="4" x2="21" y2="4"></line><path d="M3 11.5h14.5a4.25 4.25 0 0 1 0 8.5H13"></path><polyline points="15.5 17.5 13 20 15.5 22.5"></polyline><line x1="3" y1="20" x2="9" y2="20"></line></svg>';
    var WRAP_OFF_ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="3" y1="4" x2="21" y2="4"></line><path d="M3 11.5h14.5a4.25 4.25 0 0 1 0 8.5H13"></path><polyline points="15.5 17.5 13 20 15.5 22.5"></polyline><line x1="3" y1="20" x2="9" y2="20"></line><line x1="2" y1="22" x2="22" y2="2"></line></svg>';

    function tl(key, fallback) {
        return window.t ? window.t(key, {}, fallback) : fallback;
    }

    function getPreForBlock(block) {
        if (!block) return null;
        if (block.tagName === 'PRE') return block;
        return block.closest ? block.closest('pre') : null;
    }

    /**
     * Current gutter state for a block: the per-block data-line-numbers
     * override when present, otherwise the global code_block_line_numbers
     * setting carried by the body class.
     */
    // ---- Folding a code block ------------------------------------------
    //
    // A long listing makes a note long for no reason, so each block can be
    // folded to its first lines. data-collapsed lives on the PRE of the
    // preview, which is redrawn from the Markdown source and has nowhere to
    // carry it, so the choice goes to the same per-note store as the line
    // numbers below.
    var COLLAPSE_ICON_OPEN = '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m4 16 8-8 8 8"/></svg>';
    var COLLAPSE_ICON_CLOSED = '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m4 8 8 8 8-8"/></svg>';
    var MARKDOWN_COLLAPSED_KEY = 'markdown_code_collapsed';

    // How many lines a folded block keeps on screen: the account's choice
    // (code_block_collapsed_lines), written on <body> by index.php together
    // with the --pz-code-collapsed-lines the stylesheet reads. A page that
    // carries nothing, such as a public share, keeps the same 5 as the token
    // (css/tokens.css). 0 means a folded block shows none of its code.
    function collapsedPreviewLines() {
        var raw = document.body ? document.body.getAttribute('data-code-collapsed-lines') : null;
        var lines = parseInt(raw, 10);
        return (isFinite(lines) && lines >= 0) ? lines : 5;
    }

    // Folding a block no longer than that would hide nothing, so the chevron
    // is not offered. With the setting at 0 (a folded block shows none of its
    // code) every block can be folded, however short.
    function canCollapseCodeBlock(block) {
        var lines = collapsedPreviewLines();
        return lines === 0 || codeBlockLineCount(block) > lines;
    }

    function isCodeBlockCollapsed(block) {
        var pre = getPreForBlock(block);
        return !!(pre && pre.getAttribute('data-collapsed') === '1');
    }

    function codeBlockLineCount(block) {
        var pre = getPreForBlock(block);
        if (!pre) return 0;
        var code = pre.querySelector('code') || pre;
        var text = (code.textContent || '').replace(/\n+$/, '');
        return text === '' ? 0 : text.split('\n').length;
    }

    // The number of folded lines, shown next to the chevron. Decoration like
    // the buttons around it: it lives in the action host of the rendered
    // preview, never in the Markdown source.
    function paintCollapsedSummary(host, block, collapsed) {
        if (!host) return;
        var summary = host.querySelector('.code-block-collapsed-summary');
        if (!collapsed) {
            if (summary) summary.remove();
            layoutCodeBlockActions(host);
            return;
        }
        if (!summary) {
            summary = document.createElement('span');
            summary.className = 'code-block-collapsed-summary';
            summary.setAttribute('contenteditable', 'false');
            host.insertBefore(summary, host.firstChild);
        }
        var lines = codeBlockLineCount(block);
        layoutCodeBlockActions(host);
        summary.textContent = lines === 1
            ? tl('editor.code_block_collapse.one_line', '1 line')
            : tl('editor.code_block_collapse.lines', '{{count}} lines', { count: lines })
                .replace('{{count}}', String(lines));
    }

    function setCollapseButtonState(btn, collapsed) {
        var label = collapsed
            ? tl('editor.code_block_collapse.expand', 'Expand the code block')
            : tl('editor.code_block_collapse.collapse', 'Collapse the code block');
        btn.innerHTML = collapsed ? COLLAPSE_ICON_CLOSED : COLLAPSE_ICON_OPEN;
        btn.setAttribute('aria-label', label);
        btn.setAttribute('title', label);
        btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
    }

    function toggleCodeBlockCollapsed(block) {
        var pre = getPreForBlock(block);
        if (!pre) return false;

        var next = !isCodeBlockCollapsed(pre);
        pre.setAttribute('data-collapsed', next ? '1' : '0');
        storeCollapsedChoice(pre, next);
        return next;
    }

    function areLineNumbersVisible(block) {
        var pre = getPreForBlock(block);
        if (pre && pre.hasAttribute('data-line-numbers')) {
            return pre.getAttribute('data-line-numbers') === '1';
        }
        return !!(document.body && document.body.classList.contains('code-block-line-numbers'));
    }

    function setLineNumbersButtonState(btn, visible) {
        var label = visible
            ? tl('editor.code_block_line_numbers.hide', 'Hide line numbers')
            : tl('editor.code_block_line_numbers.show', 'Show line numbers');
        btn.innerHTML = visible ? LINE_NUMBERS_ICON_SVG : LINE_NUMBERS_OFF_ICON_SVG;
        btn.setAttribute('aria-label', label);
        btn.setAttribute('title', label);
        btn.setAttribute('aria-pressed', visible ? 'true' : 'false');
    }

    // The preview of a Markdown note is redrawn from the source, which holds
    // no such choice: it is kept in the browser instead, per note, a block
    // being known by its rank among the note's code blocks. Same store as the
    // live editor's (build/markdown-editor/src/live-preview.js), so the two
    // views of a note agree.
    var MARKDOWN_LINE_NUMBERS_KEY = 'markdown_code_line_numbers';

    function readStoredMarkdownLineNumbers() {
        try {
            var storage = window.__poznoteUserStorage || window.localStorage;
            var parsed = JSON.parse(storage.getItem(MARKDOWN_LINE_NUMBERS_KEY) || '{}');
            return parsed && typeof parsed === 'object' ? parsed : {};
        } catch (e) {
            return {};
        }
    }

    // A block of another note shown in this one (discussion 1853,
    // js/note-embed.js): read only, and not counted with the note's blocks
    function isInNoteEmbed(element) {
        return !!(element && element.closest && element.closest('.note-embed'));
    }

    // The code blocks of a store root, in the order their rank counts them
    function codeBlockStoreBlocks(root) {
        return Array.prototype.filter.call(root.querySelectorAll('pre'), function (pre) {
            return !!pre.querySelector('code') && !isInNoteEmbed(pre);
        });
    }

    // The note a store root belongs to, which both stores are keyed by
    function codeBlockStoreNoteId(root) {
        var entry = root.closest ? root.closest('.noteentry') : null;
        var id = entry ? (entry.getAttribute('data-note-id') || String(entry.id || '').replace(/^entry/, '')) : '';
        return /^\d+$/.test(id) ? id : '';
    }

    /**
     * Where a block's rank is counted from: the preview of a Markdown note,
     * so that the rank is the one the editor's own views store for the same
     * block (build/markdown-editor/src/live-preview.js). A page with no
     * note of ours (a public share) has no root, so nothing is kept there and
     * a fold lasts the visit.
     */
    function codeBlockStoreRoot(pre) {
        if (!pre || !pre.closest) return null;
        return pre.closest('.markdown-preview');
    }

    function storeMarkdownPreviewLineNumbers(pre, visible) {
        var preview = pre.closest ? pre.closest('.markdown-preview') : null;
        if (!preview) return;
        var noteId = codeBlockStoreNoteId(preview);
        var rank = codeBlockStoreBlocks(preview).indexOf(pre);
        if (!noteId || rank === -1) return;
        try {
            var all = readStoredMarkdownLineNumbers();
            var note = all[noteId] && typeof all[noteId] === 'object' ? all[noteId] : {};
            note[rank] = visible ? 1 : 0;
            delete all[noteId];
            all[noteId] = note;
            var ids = Object.keys(all);
            ids.slice(0, Math.max(0, ids.length - 300)).forEach(function (id) { delete all[id]; });
            (window.__poznoteUserStorage || window.localStorage).setItem(MARKDOWN_LINE_NUMBERS_KEY, JSON.stringify(all));
        } catch (e) {
            // (private mode, full storage: the choice lasts until the next redraw)
        }
    }

    // Which blocks of a note are folded, kept in the browser like the line
    // numbers right above. Folding is a reading gesture: it must survive a
    // refresh without touching the note, so it changes neither its
    // modification date nor what the next save stores (the same reason the
    // toggles of a note keep their state here, js/toggle-block.js).
    function readStoredBlockChoices(key) {
        try {
            var storage = window.__poznoteUserStorage || window.localStorage;
            var parsed = JSON.parse(storage.getItem(key) || '{}');
            return parsed && typeof parsed === 'object' ? parsed : {};
        } catch (e) {
            return {};
        }
    }

    function storeBlockChoice(key, pre, on) {
        var root = codeBlockStoreRoot(pre);
        if (!root) return;
        var noteId = codeBlockStoreNoteId(root);
        var rank = codeBlockStoreBlocks(root).indexOf(pre);
        if (!noteId || rank === -1) return;
        try {
            var all = readStoredBlockChoices(key);
            var note = all[noteId] && typeof all[noteId] === 'object' ? all[noteId] : {};
            note[rank] = on ? 1 : 0;
            delete all[noteId];
            all[noteId] = note;
            var ids = Object.keys(all);
            ids.slice(0, Math.max(0, ids.length - 300)).forEach(function (id) { delete all[id]; });
            (window.__poznoteUserStorage || window.localStorage).setItem(key, JSON.stringify(all));
        } catch (e) {
            // (private mode, full storage: the choice lasts until the next redraw)
        }
    }

    // What this browser last chose for a block: true, false, or null when
    // nothing was ever chosen for it
    function storedBlockChoice(key, pre) {
        var root = codeBlockStoreRoot(pre);
        if (!root) return null;
        var noteId = codeBlockStoreNoteId(root);
        if (!noteId) return null;
        var note = readStoredBlockChoices(key)[noteId];
        if (!note || typeof note !== 'object') return null;
        var rank = codeBlockStoreBlocks(root).indexOf(pre);
        if (rank === -1 || note[rank] === undefined) return null;
        return !!note[rank];
    }

    function storeCollapsedChoice(pre, collapsed) {
        storeBlockChoice(MARKDOWN_COLLAPSED_KEY, pre, collapsed);
    }

    /**
     * Put a block back the way this browser last left it. A block nothing
     * was ever chosen for keeps what it was rendered with.
     */
    function applyStoredCollapsed(pre) {
        var stored = storedBlockChoice(MARKDOWN_COLLAPSED_KEY, pre);
        if (stored === null) return;
        pre.setAttribute('data-collapsed', stored ? '1' : '0');
    }

    // ---- Public share: the visitor's own choice -------------------------
    //
    // On a public share (public_note.php) the two buttons work like the theme
    // button of that page: the owner's settings give the default (body classes
    // code-block-line-numbers / code-block-no-wrap set by the server), the
    // visitor's click switches every block of the page and is kept in the
    // visitor's browser for every public note (localStorage, read again
    // before the first paint by the inline script after <body>). Nothing is
    // written to the note or to the owner's settings.
    var PUBLIC_CODE_PREFS = {
        lineNumbers: { key: 'poznote-public-code-line-numbers', bodyClass: 'code-block-line-numbers', onMeansClass: true },
        wrap: { key: 'poznote-public-code-wrap', bodyClass: 'code-block-no-wrap', onMeansClass: false }
    };

    function isPublicNoteCodeBlock(element) {
        return !!(element && element.closest && !element.closest('.noteentry') &&
            element.closest('.public-note .content'));
    }

    function isPublicCodePreferenceOn(name) {
        var pref = PUBLIC_CODE_PREFS[name];
        var hasClass = !!(document.body && document.body.classList.contains(pref.bodyClass));
        return pref.onMeansClass ? hasClass : !hasClass;
    }

    function togglePublicCodePreference(name) {
        var pref = PUBLIC_CODE_PREFS[name];
        var next = !isPublicCodePreferenceOn(name);
        document.body.classList.toggle(pref.bodyClass, pref.onMeansClass ? next : !next);
        try {
            localStorage.setItem(pref.key, next ? '1' : '0');
        } catch (e) {
            // (private mode, full storage: the choice lasts the visit)
        }

        var root = document.querySelector('.public-note .content') || document;
        if (name === 'lineNumbers') {
            if (typeof window.applyCodeLineNumbers === 'function') {
                window.applyCodeLineNumbers(root);
            }
            root.querySelectorAll('.code-block-line-numbers-btn').forEach(function (btn) {
                setLineNumbersButtonState(btn, next);
            });
        } else {
            // (the blocks gain or lose their sideways scroll)
            updateCodeBlockOverflow(getCodeBlockElements(root));
            root.querySelectorAll('.code-block-wrap-btn').forEach(function (btn) {
                setWrapButtonState(btn, next);
            });
        }
        return next;
    }

    // ---- Wrapping the long lines of one block ---------------------------
    //
    // The account's "Code block word wrap" setting (<body
    // class="code-block-no-wrap"> when off) is the default of every block,
    // and the button in a block's corner switches that one block (discussion
    // 1764). Like folding, it is a reading gesture: the choice is kept in
    // this browser, per note and per rank of the block, and never in the
    // note. The mark sits on the action host, which belongs to the rendered
    // preview and never to the Markdown source. Same store as the editor's
    // own views of a Markdown note (build/markdown-editor/src/live-preview.js).
    var CODE_WRAP_KEY = 'markdown_code_wrap';

    function codeWrapHost(block) {
        var pre = getCodeBlockElement(block);
        var host = pre ? pre.parentElement : null;
        return host && host.classList && host.classList.contains('code-block-actions-host') ? host : null;
    }

    function isCodeBlockWrapped(block) {
        var host = codeWrapHost(block);
        var choice = host ? host.getAttribute('data-code-wrap') : null;
        if (choice === '1') return true;
        if (choice === '0') return false;
        return !(document.body && document.body.classList.contains('code-block-no-wrap'));
    }

    function setWrapButtonState(btn, wrapped) {
        var label = wrapped
            ? tl('editor.code_block_wrap.disable', 'Do not wrap long lines')
            : tl('editor.code_block_wrap.enable', 'Wrap long lines');
        btn.innerHTML = wrapped ? WRAP_ICON_SVG : WRAP_OFF_ICON_SVG;
        btn.setAttribute('aria-label', label);
        btn.setAttribute('title', label);
        btn.setAttribute('aria-pressed', wrapped ? 'true' : 'false');
    }

    function applyStoredWrap(block) {
        var host = codeWrapHost(block);
        if (!host) return;
        var stored = storedBlockChoice(CODE_WRAP_KEY, getCodeBlockElement(block));
        if (stored === null) return;
        host.setAttribute('data-code-wrap', stored ? '1' : '0');
    }

    /**
     * Always written explicitly, never removed: a block the reader switched
     * keeps what they chose when the account's setting changes under it.
     */
    function toggleCodeBlockWrap(block) {
        if (isPublicNoteCodeBlock(getCodeBlockElement(block))) {
            return togglePublicCodePreference('wrap');
        }

        var host = codeWrapHost(block);
        if (!host) return isCodeBlockWrapped(block);

        var next = !isCodeBlockWrapped(block);
        host.setAttribute('data-code-wrap', next ? '1' : '0');
        storeBlockChoice(CODE_WRAP_KEY, getCodeBlockElement(block), next);
        // (the block gains or loses its sideways scroll)
        updateCodeBlockOverflow([getCodeBlockElement(block)]);
        return next;
    }

    // Called before the gutters are drawn (js/syntax-highlight.js), and for
    // every block that is set up (addCopyButtonToCodeBlocks)
    window.restoreCodeBlockCollapsed = function (container) {
        var root = (container && container.querySelectorAll) ? container : document;
        if (root.tagName === 'PRE') {
            applyStoredCollapsed(root);
            return;
        }
        Array.prototype.forEach.call(root.querySelectorAll('pre'), function (pre) {
            if (!isInNoteEmbed(pre)) applyStoredCollapsed(pre);
        });
    };

    // Called before the gutters are drawn (js/syntax-highlight.js)
    window.restoreMarkdownPreviewLineNumbers = function (container) {
        var root = (container && container.querySelectorAll) ? container : document;
        var previews = Array.prototype.slice.call(root.querySelectorAll('.markdown-preview'));
        if (root.classList && root.classList.contains('markdown-preview')) previews.push(root);
        if (!previews.length && root.closest && root.closest('.markdown-preview')) previews.push(root.closest('.markdown-preview'));
        if (!previews.length) return;
        var all = readStoredMarkdownLineNumbers();
        previews.forEach(function (preview) {
            var note = all[codeBlockStoreNoteId(preview)];
            if (!note || typeof note !== 'object') return;
            codeBlockStoreBlocks(preview).forEach(function (pre, rank) {
                if (note[rank] === undefined || pre.hasAttribute('data-line-numbers')) return;
                pre.setAttribute('data-line-numbers', note[rank] ? '1' : '0');
            });
        });
    };

    /**
     * Write the per-block override and redraw the gutter. The attribute is
     * always written explicitly (never removed) so the choice survives a
     * change to the global setting.
     */
    function toggleLineNumbers(block) {
        var pre = getPreForBlock(block);
        if (!pre) return;

        if (isPublicNoteCodeBlock(pre)) {
            togglePublicCodePreference('lineNumbers');
            return;
        }

        var next = !areLineNumbersVisible(pre);
        pre.setAttribute('data-line-numbers', next ? '1' : '0');
        storeMarkdownPreviewLineNumbers(pre, next);

        // A reading gesture kept in the browser (right above): the note
        // itself does not change, so nothing is marked modified or saved.
        var noteentry = pre.closest ? pre.closest('.noteentry') : null;

        if (typeof window.applyCodeLineNumbers === 'function') {
            window.applyCodeLineNumbers(noteentry || pre.parentElement || pre);
        }
    }

    // The Markdown editor's live rendering draws the same toggle on its code
    // blocks (build/markdown-editor/src/live-preview.js)
    window.poznoteCodeBlockDeleteIcon = DELETE_ICON_SVG;
    window.poznoteCodeBlockLineNumberIcons = {
        on: LINE_NUMBERS_ICON_SVG,
        off: LINE_NUMBERS_OFF_ICON_SVG
    };
    window.poznoteCodeBlockCollapseIcons = {
        open: COLLAPSE_ICON_OPEN,
        closed: COLLAPSE_ICON_CLOSED
    };
    window.poznoteCodeBlockWrapIcons = {
        on: WRAP_ICON_SVG,
        off: WRAP_OFF_ICON_SVG
    };
    window.poznoteCodeBlockCopyIcons = {
        copy: COPY_ICON_SVG,
        check: CHECK_ICON_SVG
    };

    function setCopyIcon(btn) {
        btn.innerHTML = COPY_ICON_SVG;
    }

    function setCheckIcon(btn) {
        btn.innerHTML = CHECK_ICON_SVG;
    }

    async function copyText(text) {
        // Prefer navigator.clipboard when available
        if (navigator.clipboard && navigator.clipboard.writeText) {
            try {
                await navigator.clipboard.writeText(text);
                return true;
            } catch (e) {
                // fallthrough to execCommand fallback
                console.debug('copy-code-on-focus: copyText() failed:', e);
            }
        }
        // Fallback copy using a temporary textarea + execCommand('copy')
        return copyViaTextarea(text);
    }

    function copyViaTextarea(text) {
        try {
            var ta = document.createElement('textarea');
            // Place off-screen
            ta.style.position = 'fixed';
            ta.style.left = '-9999px';
            ta.style.top = '0';
            ta.setAttribute('readonly', '');
            ta.value = text;
            document.body.appendChild(ta);
            ta.select();
            ta.setSelectionRange(0, ta.value.length);
            var ok = false;
            try {
                ok = document.execCommand('copy');
            } catch (e) {
                ok = false;
            }
            try { document.body.removeChild(ta); } catch (e) {
                console.debug('copy-code-on-focus: copyViaTextarea() failed:', e);
            }
            return !!ok;
        } catch (e) {
            return false;
        }
    }

    // Lightweight accessible toast helper
    function ensureToastContainer() {
        // Shared with the other top-right toasts so they stack (issue 1508);
        // public notes do not load js/ui.js and keep their own column.
        if (typeof window.poznoteToastStack === 'function') return window.poznoteToastStack();
        var id = 'copy-toast-container';
        var container = document.getElementById(id);
        if (container) return container;
        container = document.createElement('div');
        container.id = id;
        container.setAttribute('aria-live', 'polite');
        container.setAttribute('aria-atomic', 'true');
        container.style.position = 'fixed';
        container.style.top = '16px';
        container.style.right = '16px';
        container.style.zIndex = 2147483647; // very high
        container.style.pointerEvents = 'none';
        document.body.appendChild(container);
        return container;
    }

    function showToast(message, duration) {
        try {
            duration = duration || 1800;
            var container = ensureToastContainer();
            var toast = document.createElement('div');
            toast.className = 'copy-toast-message';
            toast.style.pointerEvents = 'auto';
            toast.style.background = '#2d3748';
            toast.style.color = '#e2e8f0';
            toast.style.padding = '10px 16px';
            toast.style.marginTop = '8px';
            toast.style.borderRadius = '8px';
            toast.style.boxShadow = '0 4px 12px rgba(0,0,0,0.1)';
            toast.style.fontSize = '14px';
            toast.style.fontWeight = '500';
            toast.style.maxWidth = '280px';
            toast.style.wordBreak = 'break-word';
            toast.style.border = '1px solid rgba(255,255,255,0.1)';
            toast.style.userSelect = 'none';
            toast.style.webkitUserSelect = 'none';
            toast.style.mozUserSelect = 'none';
            toast.style.msUserSelect = 'none';
            toast.style.opacity = '0';
            toast.style.transition = 'opacity 160ms ease-in-out, transform 160ms ease-in-out';
            toast.style.transform = 'translateY(-6px)';
            toast.textContent = message;
            container.appendChild(toast);
            // Force reflow to enable transition
            // eslint-disable-next-line no-unused-expressions
            toast.offsetHeight;
            toast.style.opacity = '1';
            toast.style.transform = 'translateY(0)';

            // Each toast has its own timer so multiple toasts can appear independently
            setTimeout(function () {
                toast.style.opacity = '0';
                toast.style.transform = 'translateY(-6px)';
                setTimeout(function () { try { container.removeChild(toast); } catch (e) {
                    console.debug('copy-code-on-focus: showToast() failed:', e);
                } }, 220);
            }, duration);

            // toast shown (silent)
        } catch (e) { /* ignore */ }
    }

    function normalizeCodeText(el) {
        if (!el) return '';
        // Clone the element to avoid modifying the original
        var clone = el.cloneNode(true);
        
        // Remove the copy button from the clone if present
        var btn = clone.querySelector('.code-block-copy-btn');
        if (btn) {
            btn.remove();
        }
        
        // Remove the delete button from the clone if present
        var delBtn = clone.querySelector('.code-block-delete-btn');
        if (delBtn) {
            delBtn.remove();
        }
        
        // Get text content and preserve visual line breaks from editable code blocks.
        var codeElement = clone.tagName && clone.tagName.toLowerCase() === 'code'
            ? clone
            : clone.querySelector('code');
        var text = (typeof window.getCodeBlockSourceText === 'function' && codeElement)
            ? window.getCodeBlockSourceText(codeElement)
            : (clone.textContent || clone.innerText || '');
        
        // Replace non-breaking spaces with regular spaces
        text = text.replace(/\u00A0/g, ' ');

        // A line of code starting with ``` carries a zero-width space that
        // keeps it from closing the block (html_to_markdown.php)
        text = text.replace(/^(\s*)\u200B(?=```)/gm, '$1');

        // Remove trailing whitespace from each line but keep line breaks
        text = text.split('\n').map(function(line) {
            return line.trimEnd();
        }).join('\n');
        
        // Remove leading/trailing empty lines
        text = text.trim();
        
        return text;
    }

    function getCodeBlockElement(candidate) {
        if (!candidate || !candidate.tagName) return null;

        var tagName = candidate.tagName.toLowerCase();
        if (tagName === 'pre') {
            return candidate;
        }

        if (tagName === 'code' && candidate.parentElement && candidate.parentElement.tagName.toLowerCase() === 'pre') {
            return candidate.parentElement;
        }

        return candidate;
    }

    function getCodeBlockElements(container) {
        var blocks = [];
        var root = container || document;

        root.querySelectorAll('pre:not(.indented-pre)').forEach(function(candidate) {
            // An embedded note's code is read only, and not the note's
            if (isInNoteEmbed(candidate)) return;
            var block = getCodeBlockElement(candidate);
            if (block && blocks.indexOf(block) === -1) {
                blocks.push(block);
            }
        });

        return blocks;
    }

    function isDedicatedActionHost(host, block) {
        if (!host || !host.classList || !host.classList.contains('code-block-actions-host')) {
            return false;
        }

        var hostedBlocks = getCodeBlockElements(host);
        return hostedBlocks.length === 1 && hostedBlocks[0] === block;
    }

    function styleActionHost(host) {
        host.style.position = 'relative';
        host.style.maxWidth = '100%';
        host.style.boxSizing = 'border-box';
    }

    function findActionButton(block, actionHost, className) {
        var selector = '.' + className;
        var button = block.querySelector ? block.querySelector(selector) : null;
        if (button) return button;

        if (!actionHost || !actionHost.children) return null;

        for (var i = 0; i < actionHost.children.length; i++) {
            var child = actionHost.children[i];
            if (child.classList && child.classList.contains(className)) {
                return child;
            }
        }

        return null;
    }

    function isActionButtonNode(node) {
        return !!(node && node.nodeType === 1 && node.classList &&
            (node.classList.contains('code-block-copy-btn') ||
             node.classList.contains('code-block-delete-btn') ||
             node.classList.contains('code-block-lang-btn') ||
             node.classList.contains('code-block-line-numbers-btn') ||
             node.classList.contains('code-block-wrap-btn') ||
             node.classList.contains('code-block-collapse-btn') ||
             node.classList.contains('code-block-collapsed-summary') ||
             node.classList.contains('code-block-more-btn') ||
             node.classList.contains('code-block-label-btn')));
    }

    function removeNode(node) {
        if (node && node.parentNode) {
            node.parentNode.removeChild(node);
        }
    }

    function removeDirectActionButtons(host) {
        if (!host || !host.children) return;

        Array.from(host.children).forEach(function(child) {
            if (isActionButtonNode(child)) {
                removeNode(child);
            }
        });
    }

    function findMarkdownFenceRange(lines, targetIndex) {
        var currentIndex = -1;
        var inBlock = false;
        var startLine = -1;

        for (var i = 0; i < lines.length; i++) {
            if (!/^\s*```/.test(lines[i])) {
                continue;
            }

            if (!inBlock) {
                currentIndex++;
                startLine = i;
                inBlock = true;
            } else {
                if (currentIndex === targetIndex) {
                    return { start: startLine, end: i };
                }
                inBlock = false;
                startLine = -1;
            }
        }

        if (inBlock && currentIndex === targetIndex) {
            return { start: startLine, end: lines.length - 1 };
        }

        return null;
    }

    function deleteMarkdownCodeBlock(markdownPreview, block) {
        var targetPre = getCodeBlockElement(block);
        if (!markdownPreview || !targetPre || targetPre.tagName.toLowerCase() !== 'pre') {
            return false;
        }

        var noteEntry = markdownPreview.closest('.noteentry');
        if (!noteEntry) return false;

        var noteId = noteEntry.id.replace('entry', '');
        var editorDiv = noteEntry.querySelector('.markdown-editor');
        if (!editorDiv) return false;

        var allPres = Array.from(markdownPreview.querySelectorAll('pre:not(.indented-pre)')).filter(function (pre) {
            return !isInNoteEmbed(pre);
        });
        var preIndex = allPres.indexOf(targetPre);
        if (preIndex === -1) return false;

        var content = typeof window.getMarkdownContent === 'function'
            ? window.getMarkdownContent(noteId)
            : editorDiv.textContent;
        var lines = content.split('\n');
        var range = findMarkdownFenceRange(lines, preIndex);

        if (!range) {
            showToast('Could not find the source code block to delete');
            return true;
        }

        // A block copied from a Git repository goes with its source line,
        // the line right under it (js/git-file.js, discussion #1852)
        var end = range.end;
        if (end + 1 < lines.length && /^\*Git: \[(?:\\.|[^\]\\])*\]\([^)\s]+\)[^\n]*\*\s*$/.test(lines[end + 1])) {
            end++;
        }
        lines.splice(range.start, end - range.start + 1);
        var newContent = lines.join('\n');
        applyMarkdownSource(noteEntry, editorDiv, noteId, newContent);

        lastDeletion = {
            noteEntry: noteEntry,
            isStillCurrent: function() {
                return currentMarkdownSource(noteId, editorDiv) === newContent;
            },
            restore: function() {
                applyMarkdownSource(noteEntry, editorDiv, noteId, content);
            }
        };

        return true;
    }

    function currentMarkdownSource(noteId, editorDiv) {
        return typeof window.getMarkdownContent === 'function'
            ? window.getMarkdownContent(noteId)
            : editorDiv.textContent;
    }

    // Write a new Markdown source into the note and redraw what is on screen
    function applyMarkdownSource(noteEntry, editorDiv, noteId, newContent) {
        if (typeof window.renderMarkdownEditorContent === 'function') {
            window.renderMarkdownEditorContent(editorDiv, newContent);
        } else {
            editorDiv.textContent = newContent;
        }
        noteEntry.setAttribute('data-markdown-content', newContent);

        if (typeof window.markNoteAsModified === 'function') {
            window.markNoteAsModified();
        }

        if (noteEntry.classList.contains('markdown-split-mode')) {
            editorDiv.dispatchEvent(new Event('input', { bubbles: true }));
        } else if (typeof window.switchToPreviewMode === 'function') {
            window.switchToPreviewMode(noteId);
        }
    }

    // ------------------------------------------------------------------
    // Undo of a deletion (Ctrl+Z)
    // ------------------------------------------------------------------
    // The delete button rewrites the Markdown source from the preview, behind
    // the browser's undo stack, and the confirm dialog leaves the focus on
    // <body>, so there is no editor to take the Ctrl+Z either. The last deletion is
    // therefore kept here and put back on Ctrl+Z, as long as the note still
    // reads exactly as the deletion left it: anything typed since has to be
    // undone first, which keeps the steps in order.
    var lastDeletion = null;

    function handleUndoShortcut(e) {
        if (!lastDeletion || e.defaultPrevented) return;
        if (!(e.ctrlKey || e.metaKey) || e.shiftKey || e.altKey) return;
        if ((e.key || '').toLowerCase() !== 'z') return;

        var target = e.target && e.target.closest ? e.target : null;
        // A field or the Markdown source editor undoes its own text (the
        // editor's history holds the rewrite, so it brings the block back)
        if (target && target.closest('input, textarea, select, .markdown-editor')) return;
        // Another note: leave its undo alone
        var targetNote = target ? target.closest('.noteentry') : null;
        if (targetNote && targetNote !== lastDeletion.noteEntry) return;

        if (!lastDeletion.noteEntry.isConnected || !lastDeletion.isStillCurrent()) {
            if (!lastDeletion.noteEntry.isConnected) lastDeletion = null;
            return;
        }

        e.preventDefault();
        e.stopPropagation();

        var deletion = lastDeletion;
        lastDeletion = null;
        deletion.restore();
    }

    // Capture phase: ahead of the browser's own undo and of the tree history
    document.addEventListener('keydown', handleUndoShortcut, true);

    // A click in the tree hands Ctrl+Z back to it (js/pane-focus.js)
    document.addEventListener('mousedown', function(e) {
        if (lastDeletion && e.target && e.target.closest && e.target.closest('#left_col')) {
            lastDeletion = null;
        }
    }, true);

    function ensureCodeBlockActionHost(block) {
        block = getCodeBlockElement(block);
        if (!block || !block.parentNode) return block;

        var host = block.parentElement;
        if (isDedicatedActionHost(host, block)) {
            styleActionHost(host);
            return host;
        }

        if (host && host.classList && host.classList.contains('code-block-actions-host')) {
            removeDirectActionButtons(host);
        }

        host = document.createElement('div');
        host.className = 'code-block-actions-host';
        styleActionHost(host);

        block.parentNode.insertBefore(host, block);
        host.appendChild(block);

        return host;
    }

    // The block is deleted from the Markdown source, which only the preview
    // can point into (deleteMarkdownCodeBlock)
    function canDeleteCodeBlock(block) {
        return !!(block && block.closest('.noteentry') && block.closest('.markdown-preview'));
    }

    // The gutter itself is drawn by applyCodeLineNumbers() in
    // js/syntax-highlight.js, inside a note and on a public share. Another
    // page that loads this script would get a toggle that changes nothing on
    // screen, so it is not offered there.
    function canToggleLineNumbers(block) {
        return !!(block && (block.closest('.noteentry') || isPublicNoteCodeBlock(block)));
    }

    // Same reach as the gutter toggle (css/code-blocks.css inside a note,
    // css/public_note.css on a public share)
    function canToggleWrap(block) {
        return !!(block && (block.closest('.noteentry') || isPublicNoteCodeBlock(block)));
    }

    /**
     * The chevron of a block and the number of lines next to it. Separate from
     * the buttons around it because it comes and goes with what the block
     * holds: a block no longer than the setting is not offered it, so it is
     * refreshed while the block is being written too (observeCodeBlocks).
     *
     * rebuildListeners: addCopyButtonToCodeBlocks() replaces the buttons of a
     * block it is given again, dropping their listeners with them; the
     * typing path keeps the button it finds and only repaints it.
     */
    function syncCollapseButton(block, actionHost, rebuildListeners) {
        var existing = findActionButton(block, actionHost, 'code-block-collapse-btn');

        if (!canCollapseCodeBlock(block)) {
            // A block that lost lines while folded, or one folded before the
            // setting was raised: nothing could unfold it again once the
            // chevron goes, so it is unfolded here. The note is not marked as
            // modified for it, the attribute leaving the stored content at
            // the next save of its own.
            var shortPre = getPreForBlock(block);
            if (shortPre && shortPre.getAttribute('data-collapsed') === '1') {
                shortPre.setAttribute('data-collapsed', '0');
                storeCollapsedChoice(shortPre, false);
            }
            if (existing && existing.parentNode) existing.parentNode.removeChild(existing);
            paintCollapsedSummary(actionHost, block, false);
            return;
        }

        var collapsed = isCodeBlockCollapsed(block);
        if (existing && !rebuildListeners) {
            setCollapseButtonState(existing, collapsed);
            paintCollapsedSummary(actionHost, block, collapsed);
            return;
        }

        var collapseBtn;
        if (existing) {
            collapseBtn = existing.cloneNode(false);
            existing.parentNode.replaceChild(collapseBtn, existing);
        } else {
            collapseBtn = document.createElement('button');
            collapseBtn.className = 'code-block-collapse-btn';
            collapseBtn.setAttribute('type', 'button');
            collapseBtn.setAttribute('contenteditable', 'false');
        }
        setCollapseButtonState(collapseBtn, collapsed);
        if (collapseBtn.parentNode !== actionHost) {
            if (collapseBtn.parentNode) collapseBtn.parentNode.removeChild(collapseBtn);
            actionHost.appendChild(collapseBtn);
        }
        paintCollapsedSummary(actionHost, block, collapsed);
        collapseBtn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            var next = toggleCodeBlockCollapsed(block);
            setCollapseButtonState(collapseBtn, next);
            paintCollapsedSummary(actionHost, block, next);
        });
    }

    // The controls of a block, from the corner inwards. Each one can be hidden
    // from Element visibility (and its right-click menu), so they are not left
    // at fixed offsets, which would leave a hole where a hidden one was: the
    // visible ones are stacked from the right, 32px apart (a 28px button and
    // 4px of air). Only inside a note: a public share places its own copy
    // button and chevron (css/public_note.css, css/components/code-block-fold.css).
    var ACTION_ORDER = [
        'code-block-delete-btn',
        'code-block-copy-btn',
        'code-block-line-numbers-btn',
        'code-block-wrap-btn',
        'code-block-collapse-btn',
        'code-block-collapsed-summary'
    ];
    var ACTION_EDGE = 8;
    var ACTION_STEP = 32;

    // With the "..." menu, only the menu button and the number of lines of a
    // folded block are on show (the others are in the menu)
    var MENU_ACTION_ORDER = [
        'code-block-more-btn',
        'code-block-collapsed-summary'
    ];

    // The menu button, then the pinned controls from the corner inwards (the
    // reverse of the menu's order), then the number of lines of a folded block
    function menuActionOrder() {
        var pins = readCodeBlockPins();
        var pinned = MENU_ENTRIES.slice().reverse().filter(function (entry) {
            return pins.indexOf(entry.pin) !== -1;
        }).map(function (entry) { return entry.preview; });
        return [MENU_ACTION_ORDER[0]].concat(pinned, MENU_ACTION_ORDER.slice(1));
    }

    function layoutCodeBlockActions(host) {
        if (!host || !host.children || !host.closest || !host.closest('.noteentry')) return;
        var right = ACTION_EDGE;
        // How far the controls reach in from the block's right edge: a block
        // without a label keeps its first line of code off them
        // (css/code-blocks.css, --code-actions-zone). Buttons are 28px wide;
        // the line count is measured, 0 while the preview is hidden.
        var zone = 0;
        var order = host.classList.contains('code-block-actions-menu') ? menuActionOrder() : ACTION_ORDER;
        order.forEach(function (className) {
            for (var i = 0; i < host.children.length; i++) {
                var child = host.children[i];
                if (!child.classList.contains(className)) continue;
                if (getComputedStyle(child).display === 'none') continue;
                child.style.right = right + 'px';
                var width = className === 'code-block-collapsed-summary' ? child.offsetWidth : ACTION_STEP - 4;
                zone = Math.max(zone, right + width);
                right += ACTION_STEP;
                return;
            }
        });
        host.style.setProperty('--code-actions-zone', zone + 'px');
    }

    function layoutAllCodeBlockActions() {
        Array.prototype.forEach.call(document.querySelectorAll('.noteentry .code-block-actions-host'), layoutCodeBlockActions);
    }

    // A control hidden or shown again from Element visibility. The event is
    // sent before the new rules are written (applyHiddenKeys in
    // js/ui-customization.js), so the stack is measured a frame later.
    document.addEventListener('poznote-ui-customization-updated', function () {
        requestAnimationFrame(layoutAllCodeBlockActions);
    });

    /* ---------------------------------------------------------------- *
     * The "..." menu of a code block
     *
     * Every control of a block (label, fold, word wrap, line numbers, copy,
     * delete) is an entry of one menu hung on a "..." button in the block's
     * corner, in a note's preview here and in the editor's views
     * (build/markdown-editor/src/live-preview.js, CodeActionsWidget). The
     * buttons themselves stay in the page, out of sight
     * (css/code-blocks.css, css/markdown.css), and an entry presses its
     * button: each one keeps its own work, and an Element visibility key that
     * hides a button (display: none) takes its entry out of the menu.
     * A public share keeps its row of buttons.
     * ---------------------------------------------------------------- */
    // pin: the id an entry has in the account's code_block_pinned_actions,
    // the controls shown outside the menu too (lib/code-block-fold.php)
    var MENU_ENTRIES = [
        { pin: 'label', preview: 'code-block-label-btn', live: 'cm-live-code-label', icon: 'lucide-tag', edits: true },
        { pin: 'collapse', preview: 'code-block-collapse-btn', live: 'cm-live-code-collapse', icon: 'lucide-chevrons-down-up', iconFolded: 'lucide-chevrons-up-down' },
        { pin: 'wrap', preview: 'code-block-wrap-btn', live: 'cm-live-code-wrap', icon: 'lucide-text-wrap' },
        { pin: 'line-numbers', preview: 'code-block-line-numbers-btn', live: 'cm-live-code-lines', icon: 'lucide-list-ordered' },
        // (the copy buttons carry an English label of their own)
        { pin: 'copy', preview: 'code-block-copy-btn', live: 'cm-live-code-copy', icon: 'lucide-copy', labelKey: 'editor.code_block_copy', labelFallback: 'Copy the code' },
        { pin: 'delete', preview: 'code-block-delete-btn', live: 'cm-live-code-delete', icon: 'lucide-trash-2', danger: true, edits: true }
    ];

    /* Pinned controls: shown next to the "..." button, in every block, and
     * still in the menu. The list is an account setting that index.php puts
     * on <body data-code-block-pins> (space separated), which the stylesheets
     * read (css/code-blocks.css, css/markdown.css): pinning changes the
     * attribute, nothing is drawn again. */
    function readCodeBlockPins() {
        var value = document.body ? (document.body.getAttribute('data-code-block-pins') || '') : '';
        return value.split(/\s+/).filter(Boolean);
    }

    function canPinCodeBlockControls() {
        return !!(document.body && document.body.getAttribute('data-code-block-pins-editable') === '1');
    }

    function writeCodeBlockPins(pins) {
        // (in the menu's order, as the server writes it back)
        var ordered = MENU_ENTRIES.map(function (entry) { return entry.pin; }).filter(function (id) {
            return pins.indexOf(id) !== -1;
        });
        document.body.setAttribute('data-code-block-pins', ordered.join(' '));
        layoutAllCodeBlockActions();
        return ordered;
    }

    function setCodeBlockPinned(id, pinned) {
        var before = readCodeBlockPins();
        var pins = before.filter(function (pin) { return pin !== id; });
        if (pinned) pins.push(id);
        var ordered = writeCodeBlockPins(pins);
        fetch('/api/v1/settings/code_block_pinned_actions', {
            method: 'PUT',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ value: JSON.stringify(ordered) })
        }).then(function (response) {
            if (!response.ok) throw new Error('HTTP ' + response.status);
        }).catch(function () {
            // Not kept: the blocks go back to what the account has
            writeCodeBlockPins(before);
            if (typeof window.poznoteShowToast === 'function') {
                window.poznoteShowToast(tl('editor.code_block_pin.failed', 'The change could not be saved'), { variant: 'warning' });
            }
        });
    }

    function directChildWithClass(container, className) {
        if (!container || !container.children) return null;
        for (var i = 0; i < container.children.length; i++) {
            if (container.children[i].classList.contains(className)) return container.children[i];
        }
        return null;
    }

    // An editor view showing a note it cannot change (a locked note, a
    // read-only shared workspace): no relabelling, no deleting
    function isLiveEditorReadOnly(container) {
        var editor = container && container.closest ? container.closest('.cm-editor') : null;
        var content = editor ? editor.querySelector('.cm-content') : null;
        return !!(content && content.getAttribute('contenteditable') === 'false');
    }

    function pressCodeBlockButton(toggle, className, live) {
        // Looked up when the entry is chosen: the editor may have drawn the
        // block again since the menu opened
        var button = directChildWithClass(toggle.parentNode, className);
        if (!button || !toggle.isConnected) return;
        if (live) {
            // The editor's views act on the press (live-preview.js)
            button.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true, button: 0, view: window }));
        } else {
            button.click();
        }
    }

    function codeBlockMenuItems(toggle, live) {
        var container = toggle.parentNode;
        var readOnly = live && isLiveEditorReadOnly(container);
        var items = [];
        MENU_ENTRIES.forEach(function (entry) {
            var className = live ? entry.live : entry.preview;
            var button = directChildWithClass(container, className);
            if (!button || getComputedStyle(button).display === 'none') return;
            if (readOnly && entry.edits) return;
            // A preview block takes a label only while its note can change,
            // which is only known once the note's editor exists: asked now
            if (!live && className === 'code-block-label-btn' && !refreshPreviewLabelButton(button)) return;
            var folded = button.getAttribute('aria-expanded') === 'false';
            var pinSpec = canPinCodeBlockControls() ? {
                pinned: readCodeBlockPins().indexOf(entry.pin) !== -1,
                label: tl('editor.code_block_pin.pin', 'Also show outside the menu'),
                unpinLabel: tl('editor.code_block_pin.unpin', 'Show in the menu only'),
                onToggle: function (next) { setCodeBlockPinned(entry.pin, next); }
            } : null;
            items.push({
                pin: pinSpec,
                icon: folded && entry.iconFolded ? entry.iconFolded : entry.icon,
                label: entry.labelKey
                    ? tl(entry.labelKey, entry.labelFallback)
                    : (button.getAttribute('aria-label') || button.getAttribute('title') || ''),
                danger: !!entry.danger,
                onSelect: function () { pressCodeBlockButton(toggle, className, live); }
            });
        });
        return items;
    }

    // The label entry of a preview block: false when the block cannot take a
    // label (a note that cannot change, a Mermaid or indented block), its
    // wording set otherwise ("Add a label" for a bare block)
    function refreshPreviewLabelButton(button) {
        var pre = button.parentNode ? button.parentNode.querySelector('pre') : null;
        if (!pre || typeof window.canChangeCodeBlockLanguage !== 'function' || !window.canChangeCodeBlockLanguage(pre)) return false;
        var labelText = (pre.getAttribute('data-language') || '').trim()
            ? tl('editor.code_block_language.change', 'Change the label')
            : tl('editor.code_block_language.add', 'Add a label');
        button.setAttribute('aria-label', labelText);
        button.setAttribute('title', labelText);
        return true;
    }

    function createCodeBlockMenuToggle(className, live) {
        if (!window.poznoteRowActionsMenu || typeof window.poznoteRowActionsMenu.createToggle !== 'function') return null;
        var label = tl('editor.code_block_menu', 'Code block actions');
        var toggle = window.poznoteRowActionsMenu.createToggle(label, function () {
            return codeBlockMenuItems(toggle, live);
        }, { buttonClass: className });
        // (not part of the text: the right-click menus take editable ground
        // for words)
        toggle.setAttribute('contenteditable', 'false');
        if (live) toggle.tabIndex = -1;
        return toggle;
    }

    // For the editor's views (live-preview.js), null where the menu
    // component is not loaded: the block then keeps its row of buttons
    window.poznoteCreateCodeBlockMenuToggle = function (className) {
        return createCodeBlockMenuToggle(className, true);
    };

    // Inside a note only: a public share keeps its row of buttons, and an
    // embedded note's code is read only
    function usesCodeBlockMenu(block) {
        return !!(block && block.closest('.noteentry') && !isPublicNoteCodeBlock(block) && !isInNoteEmbed(block)
            && window.poznoteRowActionsMenu);
    }

    // The menu button and the label entry of a block
    function syncCodeBlockMenu(block, actionHost) {
        var existingToggle = directChildWithClass(actionHost, 'code-block-more-btn');
        var existingLabel = directChildWithClass(actionHost, 'code-block-label-btn');
        if (!usesCodeBlockMenu(block)) {
            removeNode(existingToggle);
            removeNode(existingLabel);
            actionHost.classList.remove('code-block-actions-menu');
            return;
        }

        // The label: the language picker of js/code-block-language.js, also
        // for a bare block, which has no badge to click. Whether the block
        // can take one is asked when the menu opens (refreshPreviewLabelButton)
        if (!existingLabel) {
            var labelBtn = document.createElement('button');
            labelBtn.className = 'code-block-label-btn';
            labelBtn.setAttribute('type', 'button');
            labelBtn.setAttribute('contenteditable', 'false');
            labelBtn.tabIndex = -1;
            // (seen once pinned)
            labelBtn.innerHTML = '<i class="lucide lucide-tag" aria-hidden="true"></i>';
            actionHost.appendChild(labelBtn);
        }

        if (!existingToggle) {
            existingToggle = createCodeBlockMenuToggle('code-block-more-btn', false);
            if (existingToggle) actionHost.appendChild(existingToggle);
        }
        actionHost.classList.toggle('code-block-actions-menu', !!existingToggle);
    }

    // Add copy button to code blocks: the given ones, or every block of the page
    function addCopyButtonToCodeBlocks(blocks) {
        var codeBlocks = Array.isArray(blocks) ? blocks : getCodeBlockElements(document);
        
        codeBlocks.forEach(function(block) {
            // Skip inline code elements
            if (block.tagName.toLowerCase() === 'code' && block.parentElement.tagName.toLowerCase() !== 'pre') {
                return;
            }
            // An embedded note's code is read only (js/note-embed.js)
            if (isInNoteEmbed(block)) return;

            applyStoredCollapsed(block);

            var actionHost = ensureCodeBlockActionHost(block);
            var allowDelete = canDeleteCodeBlock(block);
            var allowLineNumbers = canToggleLineNumbers(block);
            var allowWrap = canToggleWrap(block);
            if (allowWrap && !isPublicNoteCodeBlock(block)) applyStoredWrap(block);
            syncCollapseButton(block, actionHost, true);

            var existingBtn = findActionButton(block, actionHost, 'code-block-copy-btn');
            var existingDelBtn = findActionButton(block, actionHost, 'code-block-delete-btn');
            var existingLineBtn = findActionButton(block, actionHost, 'code-block-line-numbers-btn');
            var existingWrapBtn = findActionButton(block, actionHost, 'code-block-wrap-btn');
            var btn;
            var delBtn;
            var lineBtn;
            var wrapBtn;
            
            if (existingBtn) {
                btn = existingBtn;
                // Remove old event listeners by cloning the button
                var newBtn = btn.cloneNode(true);
                btn.parentNode.replaceChild(newBtn, btn);
                btn = newBtn;
                btn.setAttribute('aria-label', 'Copy code to clipboard');
                btn.setAttribute('title', 'Copy code');
                setCopyIcon(btn);
            } else {
                // Create copy button
                btn = document.createElement('button');
                btn.className = 'code-block-copy-btn';
                btn.setAttribute('type', 'button');
                // (not part of the text: the right-click Hide menu,
                // js/hide-element-menu.js, takes editable ground for words)
                btn.setAttribute('contenteditable', 'false');
                btn.setAttribute('aria-label', 'Copy code to clipboard');
                btn.setAttribute('title', 'Copy code');
                
                // SVG icon for copy
                setCopyIcon(btn);
            }

            if (btn.parentNode !== actionHost) {
                if (btn.parentNode) {
                    btn.parentNode.removeChild(btn);
                }
                actionHost.appendChild(btn);
            }

            // Line-numbers toggle, sitting left of the copy button
            if (!allowLineNumbers) {
                if (existingLineBtn && existingLineBtn.parentNode) {
                    existingLineBtn.parentNode.removeChild(existingLineBtn);
                }
            } else {
                if (existingLineBtn) {
                    lineBtn = existingLineBtn;
                    var newLineBtn = lineBtn.cloneNode(false);
                    lineBtn.parentNode.replaceChild(newLineBtn, lineBtn);
                    lineBtn = newLineBtn;
                } else {
                    lineBtn = document.createElement('button');
                    lineBtn.className = 'code-block-line-numbers-btn';
                    lineBtn.setAttribute('type', 'button');
                    lineBtn.setAttribute('contenteditable', 'false');
                }
                setLineNumbersButtonState(lineBtn, areLineNumbersVisible(block));

                if (lineBtn.parentNode !== actionHost) {
                    if (lineBtn.parentNode) {
                        lineBtn.parentNode.removeChild(lineBtn);
                    }
                    actionHost.appendChild(lineBtn);
                }

                lineBtn.addEventListener('click', function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    toggleLineNumbers(block);
                    setLineNumbersButtonState(lineBtn, areLineNumbersVisible(block));
                });
            }

            // Word-wrap toggle, sitting left of the line numbers
            if (!allowWrap) {
                if (existingWrapBtn && existingWrapBtn.parentNode) {
                    existingWrapBtn.parentNode.removeChild(existingWrapBtn);
                }
            } else {
                if (existingWrapBtn) {
                    wrapBtn = existingWrapBtn.cloneNode(false);
                    existingWrapBtn.parentNode.replaceChild(wrapBtn, existingWrapBtn);
                } else {
                    wrapBtn = document.createElement('button');
                    wrapBtn.className = 'code-block-wrap-btn';
                    wrapBtn.setAttribute('type', 'button');
                    wrapBtn.setAttribute('contenteditable', 'false');
                }
                setWrapButtonState(wrapBtn, isCodeBlockWrapped(block));

                if (wrapBtn.parentNode !== actionHost) {
                    if (wrapBtn.parentNode) {
                        wrapBtn.parentNode.removeChild(wrapBtn);
                    }
                    actionHost.appendChild(wrapBtn);
                }

                wrapBtn.addEventListener('click', function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    setWrapButtonState(wrapBtn, toggleCodeBlockWrap(block));
                });
            }

            if (!allowDelete) {
                if (existingDelBtn && existingDelBtn.parentNode) {
                    existingDelBtn.parentNode.removeChild(existingDelBtn);
                }
            } else {
                var deleteBtnLabel = tl('editor.code_block_delete.title', 'Delete code block');

                if (existingDelBtn) {
                    delBtn = existingDelBtn;
                    var newDelBtn = delBtn.cloneNode(true);
                    delBtn.parentNode.replaceChild(newDelBtn, delBtn);
                    delBtn = newDelBtn;
                    delBtn.setAttribute('aria-label', deleteBtnLabel);
                    delBtn.setAttribute('title', deleteBtnLabel);
                    delBtn.innerHTML = DELETE_ICON_SVG;
                } else {
                    delBtn = document.createElement('button');
                    delBtn.className = 'code-block-delete-btn';
                    delBtn.setAttribute('type', 'button');
                    delBtn.setAttribute('contenteditable', 'false');
                    delBtn.setAttribute('aria-label', deleteBtnLabel);
                    delBtn.setAttribute('title', deleteBtnLabel);
                    delBtn.innerHTML = DELETE_ICON_SVG;
                }

                if (delBtn.parentNode !== actionHost) {
                    if (delBtn.parentNode) {
                        delBtn.parentNode.removeChild(delBtn);
                    }
                    actionHost.appendChild(delBtn);
                }
            }
            
            syncCodeBlockMenu(block, actionHost);
            layoutCodeBlockActions(actionHost);

            // Add/re-attach click handler for copy
            btn.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                
                var text = normalizeCodeText(block);
                
                if (!text) {
                    showToast('No text found to copy');
                    return;
                }
                
                copyText(text).then(function (ok) {
                    if (ok) {
                        // Visual feedback on button
                        btn.classList.add('copied');
                        setCheckIcon(btn);
                        
                        showToast('Copied to clipboard!');
                        
                        // Reset button after 2 seconds
                        setTimeout(function() {
                            btn.classList.remove('copied');
                            setCopyIcon(btn);
                        }, 2000);
                    } else {
                        showToast('Copy failed — select the code and press Ctrl+C');
                    }
                }).catch(function () {
                    showToast('Copy failed — select the code and press Ctrl+C');
                });
            });

            // Add delete click handler
            if (!allowDelete || !delBtn) {
                return;
            }

            delBtn.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();

                var confirmTitle = tl('editor.code_block_delete.confirm_title', 'Delete code block');
                var confirmMsg   = tl('editor.code_block_delete.confirm_message', 'Do you want to delete this code block?');

                // Update the Markdown source and re-render
                var doDelete = function() {
                    deleteMarkdownCodeBlock(block.closest('.markdown-preview'), block);
                };

                if (window.modalAlert && typeof window.modalAlert.confirm === 'function') {
                    window.modalAlert.confirm(confirmMsg, confirmTitle).then(function(confirmed) {
                        if (confirmed) doDelete();
                    });
                } else if (confirm(confirmMsg)) {
                    doDelete();
                }
            });
        });

        refreshLanguageButtons();
    }

    // Detect horizontal overflow on code blocks and toggle 'has-x-overflow' class
    // to avoid reserving scrollbar space when no horizontal scroll is needed.
    // blocks: the ones to check, every block of the page otherwise (the
    // resize listener passes an event).
    function updateCodeBlockOverflow(blocks) {
        var scoped = Array.isArray(blocks);
        if (!scoped) {
            blocks = getCodeBlockElements(document);
        }

        var highlightedCodeBlocks = [];
        if (scoped) {
            blocks.forEach(function(block) {
                block.querySelectorAll('code.hljs.has-x-overflow').forEach(function(codeBlock) {
                    highlightedCodeBlocks.push(codeBlock);
                });
            });
        } else {
            highlightedCodeBlocks = document.querySelectorAll('pre code.hljs.has-x-overflow');
        }

        highlightedCodeBlocks.forEach(function(codeBlock) {
            codeBlock.classList.remove('has-x-overflow');
        });

        // Every measure first, then every class: toggling a class between two
        // measures forced the browser to lay the page out again for each block
        var overflowing = blocks.map(function(block) {
            return block.scrollWidth > block.clientWidth;
        });
        blocks.forEach(function(block, index) {
            block.classList.toggle('has-x-overflow', overflowing[index]);
        });
    }

    // Expose the function globally so it can be called after AJAX note loads
    window.reinitializeCodeCopyButtons = function() {
        addCopyButtonToCodeBlocks();
        updateCodeBlockOverflow();
    };

    // The clickable language badge lives in the same action host, so it is
    // (re)built whenever the copy/delete buttons are (js/code-block-language.js)
    function refreshLanguageButtons() {
        if (typeof window.refreshCodeBlockLanguageButtons === 'function') {
            window.refreshCodeBlockLanguageButtons(document);
        }
    }

    // Watch for dynamically added code blocks. Only the added blocks are set
    // up: going over every block of the page each time cost hundreds of ms per
    // markdown preview update on a note with many code blocks.
    function observeCodeBlocks() {
        var observer = new MutationObserver(function(mutations) {
            var addedBlocks = [];

            function addBlock(candidate) {
                var block = getCodeBlockElement(candidate);
                if (block && block.isConnected && !isInNoteEmbed(block) && addedBlocks.indexOf(block) === -1) {
                    addedBlocks.push(block);
                }
            }

            mutations.forEach(function(mutation) {
                // A block taken out of its host by Ctrl+Z (the browser undoes
                // the insertion of the <pre>, it knows nothing of the host put
                // around it afterwards): the empty host and its buttons go too
                var host = mutation.target;
                if (mutation.removedNodes.length && host.nodeType === 1 && host.isConnected &&
                    host.classList.contains('code-block-actions-host') && host.closest('.noteentry') &&
                    !getCodeBlockElements(host).length &&
                    Array.prototype.some.call(mutation.removedNodes, function (node) { return node.nodeName === 'PRE'; })) {
                    host.remove();
                }

                mutation.addedNodes.forEach(function(node) {
                    if (node.nodeType !== 1) return; // Element nodes only
                    if (node.matches && node.matches('pre:not(.indented-pre)')) {
                        addBlock(node);
                    }
                    if (node.querySelectorAll) {
                        getCodeBlockElements(node).forEach(addBlock);
                    }
                });
            });

            if (addedBlocks.length > 0) {
                addCopyButtonToCodeBlocks(addedBlocks);
                updateCodeBlockOverflow(addedBlocks);
            }

            // A block being written crosses the length that deserves a
            // chevron, in either direction: the chevron follows as it is
            // typed instead of waiting for the note to be opened again. Only
            // it is refreshed, the buttons around it do not depend on what
            // the block holds.
            var touched = [];
            mutations.forEach(function (mutation) {
                var node = mutation.target;
                var element = node && node.nodeType === 1 ? node : (node ? node.parentElement : null);
                var block = element && element.closest ? element.closest('pre') : null;
                if (!block || !block.isConnected) return;
                if (addedBlocks.indexOf(block) !== -1 || touched.indexOf(block) !== -1) return;
                touched.push(block);
                var host = block.parentElement;
                if (isDedicatedActionHost(host, block)) syncCollapseButton(block, host, false);
            });
        });

        observer.observe(document.body, {
            childList: true,
            characterData: true,
            subtree: true
        });
    }

    // Initialize when DOM is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { 
            try { ensureToastContainer(); } catch (e) {
                console.debug('copy-code-on-focus: observeCodeBlocks() failed:', e);
            } 
            addCopyButtonToCodeBlocks();
            updateCodeBlockOverflow();
            observeCodeBlocks();
            window.addEventListener('resize', updateCodeBlockOverflow);
        });
    } else {
        try { ensureToastContainer(); } catch (e) {
            console.debug('copy-code-on-focus: observeCodeBlocks() failed:', e);
        }
        addCopyButtonToCodeBlocks();
        updateCodeBlockOverflow();
        observeCodeBlocks();
        window.addEventListener('resize', updateCodeBlockOverflow);
    }

})();
