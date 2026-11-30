/**
 * Index Page Event Delegation
 * 
 * This module handles all event listeners for the main index.php page.
 * It uses event delegation for better performance and CSP compliance.
 * 
 * Key features:
 * - Event delegation pattern for all click and focus events
 * - Initialization of tasklists, markdown notes, and page config
 * - Mobile navigation helpers
 * - Note creation functions (tasklist and markdown)
 * 
 * @module index-events
 */

(function () {
    'use strict';

    function isSharedWorkspaceReadOnly() {
        return !!(document.body && document.body.classList.contains('shared-workspace-readonly'));
    }

    function blurAfterPointerActivation(element, event) {
        if (!element || typeof element.blur !== 'function') return;
        if (event && event.detail === 0) return;

        element.blur();
        window.setTimeout(function () {
            if (document.activeElement === element) {
                element.blur();
            }
        }, 0);
    }

    function getStoredActiveTabForCurrentWorkspace() {
        try {
            var params = new URLSearchParams(window.location.search || '');
            var workspace = window.selectedWorkspace || params.get('workspace') || 'default';
            var raw = localStorage.getItem(window.__poznoteTabsStorageKey(workspace));
            if (!raw) return null;

            var data = JSON.parse(raw);
            if (!data || !Array.isArray(data.tabs) || data.tabs.length === 0) return null;

            var activeTab = null;
            for (var i = 0; i < data.tabs.length; i++) {
                if (data.tabs[i] && data.tabs[i].id === data.activeTabId) {
                    activeTab = data.tabs[i];
                    break;
                }
            }

            return activeTab || data.tabs[0] || null;
        } catch (e) {
            return null;
        }
    }

    function shouldSkipInitialDefaultNoteTracking(noteId) {
        if (window.innerWidth <= 800) return false;

        try {
            var params = new URLSearchParams(window.location.search || '');
            if (params.get('note') || params.get('kanban')) return false;
            if (params.get('search') || params.get('tags_search') || params.get('created_from') || params.get('created_to')) return false;
        } catch (e) {
            return false;
        }

        var activeTab = getStoredActiveTabForCurrentWorkspace();
        if (!activeTab) return false;
        if (activeTab.type === 'kanban') return true;

        return !!activeTab.noteId && String(activeTab.noteId) !== String(noteId);
    }

    /**
     * Handle focus events using event delegation for note editing tracking
     * @param {Event} e - Focus event
     */
    function handleIndexFocus(e) {
        var target = e.target;

        // Handle note title input focus (starts with 'inp')
        if (target.id && target.id.startsWith('inp') && target.classList.contains('css-title')) {
            if (typeof updateidhead === 'function') {
                updateidhead(target);
            }
            return;
        }

        // Handle note entry focus (starts with 'entry')
        if (target.id && target.id.startsWith('entry') && target.classList.contains('noteentry')) {
            if (typeof updateident === 'function') {
                updateident(target);
            }
            return;
        }
    }

    // ============================================================
    // Tasklist Actions Menu Handlers
    // ============================================================

    /**
     * Close all open tasklist action menus
     */
    function closeTasklistActionsMenus() {
        const openMenus = document.querySelectorAll('.tasklist-actions-menu:not([hidden])');
        openMenus.forEach(menu => {
            menu.hidden = true;
            const btn = menu.parentElement?.querySelector('[data-action="toggle-tasklist-actions"]');
            if (btn) btn.setAttribute('aria-expanded', 'false');
        });
    }

    /**
     * Toggle a tasklist actions menu and attach outside click listener
     * @param {string} noteId - The note ID
     * @param {HTMLElement} triggerEl - The button element that triggered the toggle
     */
    function toggleTasklistActionsMenu(noteId, triggerEl) {
        if (!noteId) return;

        const menu = document.getElementById(`tasklist-actions-menu-${noteId}`);
        if (!menu) return;

        const isHidden = menu.hasAttribute('hidden');
        closeTasklistActionsMenus();

        if (isHidden) {
            // The toolbar scrolls sideways and would clip the menu
            if (typeof window.positionToolbarDropdown === 'function') window.positionToolbarDropdown(menu, triggerEl);
            menu.hidden = false;
            if (triggerEl) triggerEl.setAttribute('aria-expanded', 'true');

            setTimeout(() => {
                document.addEventListener('click', function closeMenu(e) {
                    if (!menu.contains(e.target) && !(triggerEl && triggerEl.contains(e.target))) {
                        menu.hidden = true;
                        if (triggerEl) triggerEl.setAttribute('aria-expanded', 'false');
                        document.removeEventListener('click', closeMenu);
                    }
                });
            }, 0);
        }
    }

    var noteScrollButtonsUpdateQueued = false;
    var noteScrollLockEdge = null;
    var noteScrollLockId = 0;
    var NOTE_SCROLL_SETTLE_MS = 400;

    function getNoteScrollTargets(triggerEl) {
        var noteCard = triggerEl && triggerEl.closest ? triggerEl.closest('.notecard') : null;
        var noteEntry = noteCard ? noteCard.querySelector('.noteentry') : document.querySelector('#right_col .noteentry');

        if (noteEntry && noteEntry.classList.contains('markdown-split-mode')) {
            var editorEl = noteEntry.querySelector('.markdown-editor');
            var cmScroller = editorEl && editorEl.querySelector('.cm-scroller');
            return [
                cmScroller || editorEl,
                noteEntry.querySelector('.markdown-preview')
            ].filter(Boolean);
        }

        return [document.getElementById('right_col')].filter(Boolean);
    }

    /**
     * Height of the empty room the "Space below the note" setting adds under
     * the last line of a scroll target (discussion 1564): the bottom of the
     * note is above it, so the arrow to the bottom stops there and hides
     * from there on. #right_col gets it from .note-bottom-space, a split pane
     * from its bottom padding (css/notes/noteentry.css, css/markdown.css).
     * On a phone that div is at least as tall as the clearance the mobile
     * layout keeps under every note for the floating buttons and the keyboard
     * (its min-height, --pz-note-bottom-space-min): that part is real room,
     * scrolled through as it was before the setting reached mobile, so the
     * end of the note lands above the buttons and above the browser's own bar
     * instead of flush with the bottom of a column that is 100vh tall.
     */
    function getNoteVirtualSpace(element) {
        if (!element || !document.body.classList.contains('note-virtual-space')) return 0;

        if (element.id === 'right_col') {
            var space = element.querySelector('.note-bottom-space');
            if (!space) return 0;
            var floor = parseFloat(getComputedStyle(space).minHeight) || 0;
            return Math.max(0, space.offsetHeight - floor);
        }

        var padded = element.classList.contains('cm-scroller') ? element.querySelector('.cm-content') : element;
        return padded ? (parseFloat(getComputedStyle(padded).paddingBottom) || 0) : 0;
    }

    // How far down a target scrolls before only the room above is left
    function getNoteScrollMaxTop(element) {
        return Math.max(0, element.scrollHeight - element.clientHeight - getNoteVirtualSpace(element));
    }

    function scrollElementToEdge(element, edge) {
        if (!element) return;

        element.scrollTop = edge === 'top' ? 0 : getNoteScrollMaxTop(element);
    }

    function scrollNoteToEdge(triggerEl, edge) {
        var targets = getNoteScrollTargets(triggerEl);
        var lockId = ++noteScrollLockId;

        noteScrollLockEdge = edge;
        scheduleUpdateNoteScrollButtons();

        targets.forEach(function (target) {
            scrollElementToEdge(target, edge);
        });
        holdNoteScrollEdge(targets, edge, lockId, performance.now());
    }

    function areNoteScrollTargetsAtEdge(targets, edge) {
        var threshold = 2;

        return targets.every(function (target) {
            if (!target) return true;

            var maxTop = getNoteScrollMaxTop(target);
            if (maxTop <= threshold) return true;

            if (edge === 'top') {
                return target.scrollTop <= threshold;
            }

            return target.scrollTop >= maxTop - threshold;
        });
    }

    // CodeMirror only estimates the lines off screen and corrects its height
    // once it has measured those the jump landed on: stay on the edge meanwhile.
    function holdNoteScrollEdge(targets, edge, lockId, startedAt) {
        if (lockId !== noteScrollLockId) return;

        if (performance.now() - startedAt > NOTE_SCROLL_SETTLE_MS) {
            noteScrollLockEdge = null;
            scheduleUpdateNoteScrollButtons();
            return;
        }

        if (!areNoteScrollTargetsAtEdge(targets, edge)) {
            targets.forEach(function (target) { scrollElementToEdge(target, edge); });
        }

        requestAnimationFrame(function () {
            holdNoteScrollEdge(targets, edge, lockId, startedAt);
        });
    }

    // What counts as content when deciding whether a note fits on screen. The
    // CodeMirror editor counts as one block: it renders the lines off screen
    // as empty gaps.
    var NOTE_CONTENT_TAGS = /^(IMG|SVG|CANVAS|IFRAME|VIDEO|AUDIO|HR|INPUT|BUTTON|TEXTAREA|SELECT|TABLE|OBJECT|EMBED)$/;
    var NOTE_CONTENT_SCAN_LIMIT = 3000;

    // Out of the flow (the copy / line-number / delete buttons a code block
    // carries at its top right, but appended after it): where it is drawn
    // says nothing about how far down the note goes.
    function isOutOfNoteFlow(element, inner) {
        for (var el = element; el && el !== inner; el = el.parentElement) {
            var position = getComputedStyle(el).position;
            if (position === 'absolute' || position === 'fixed') return true;
        }
        return false;
    }

    // A note that scrolls by no more than this many of its lines shows no
    // scrollbar either; the wheel still reaches the rest.
    var NOTE_SLIGHT_OVERFLOW_LINES = 5;

    function getNoteLineHeight(rightCol) {
        var entry = rightCol.querySelector('.noteentry') || rightCol;
        var style = getComputedStyle(entry);
        // 'normal' is about 1.3 times the font size with Inter (19px at 15px)
        return parseFloat(style.lineHeight) || (parseFloat(style.fontSize) || 15) * 1.3;
    }

    /**
     * Viewport y of the bottom of the last thing there is to see in a note
     * (text, an image, a diagram, the editor...), walking back from its end:
     * null when there is nothing, undefined when the note is too big to scan.
     * The CodeMirror editor counts as one block, it renders the lines off
     * screen as empty gaps: its box, or with `lastLine` the bottom of its last
     * line (or of the gap standing for the lines after the screen), so that
     * its minimum height and bottom padding do not count as text.
     */
    function findNoteContentBottom(inner, lastLine) {
        if (!inner || !inner.lastChild) return undefined;

        var last = inner;
        while (last.lastChild) last = last.lastChild;
        var walker = document.createTreeWalker(inner, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT);
        walker.currentNode = last;

        var bottom = null;
        for (var node = last, seen = 0; node && node !== inner; node = walker.previousNode()) {
            if (++seen > NOTE_CONTENT_SCAN_LIMIT) return undefined;
            var element = node.nodeType === Node.TEXT_NODE ? node.parentElement : node;
            if (!element || element.closest('.note-scroll-edge-controls')) continue;

            var editor = element.closest('.cm-editor');
            if (editor) {
                var lastRow = lastLine ? editor.querySelector('.cm-content > :last-child') : null;
                return (lastRow || editor).getBoundingClientRect().bottom;
            }

            var rects = null;
            if (node.nodeType === Node.TEXT_NODE) {
                if (!/[^\s\u200B\uFEFF]/.test(node.data) || isOutOfNoteFlow(element, inner)) continue;
                var range = document.createRange();
                range.selectNodeContents(node);
                rects = range.getClientRects();
            } else if (NOTE_CONTENT_TAGS.test(node.tagName.toUpperCase())) {
                if (isOutOfNoteFlow(node, inner)) continue;
                rects = node.getClientRects();
            } else {
                continue;
            }

            for (var i = 0; i < rects.length; i++) {
                if (rects[i].height > 0) bottom = Math.max(bottom === null ? -Infinity : bottom, rects[i].bottom);
            }
            if (bottom !== null) return bottom;
        }
        return null;
    }

    /**
     * Whether #right_col needs no scrollbar although it overflows: it scrolls
     * by a few lines at most (NOTE_SLIGHT_OVERFLOW_LINES), or by empty room
     * only, the last thing there is to see (text, an image, a diagram, the
     * editor...) being inside the column and what scrolls blank lines and
     * bottom margins, like the empty line under an Excalidraw diagram
     * (#1544). The note then shows no scrollbar (body.note-col-fits,
     * css/layout.css) and no arrows; the wheel still scrolls those pixels.
     */
    function noteColumnContentFits(rightCol) {
        if (!rightCol) return false;
        var overflow = rightCol.scrollHeight - rightCol.clientHeight;
        if (overflow <= 2 || !/^(auto|scroll)$/.test(getComputedStyle(rightCol).overflowY)) return false;
        if (overflow <= NOTE_SLIGHT_OVERFLOW_LINES * getNoteLineHeight(rightCol)) return true;

        var inner = rightCol.querySelector('.innernote');
        var bottom = findNoteContentBottom(inner, false);
        if (bottom === null || bottom === undefined) return false;
        // Measured from the top of the note, not from where it is scrolled to:
        // at the bottom of a long note the last line is on screen too.
        var contentBottom = bottom - rightCol.getBoundingClientRect().top + rightCol.scrollTop;
        return contentBottom <= rightCol.clientHeight + 1;
    }

    function getNoteScrollState(targets, skip) {
        var threshold = 2;
        var canScrollUp = false;
        var canScrollDown = false;

        targets.forEach(function (target) {
            if (!target || target === skip) return;

            var maxTop = getNoteScrollMaxTop(target);
            if (maxTop <= threshold) return;

            canScrollUp = canScrollUp || target.scrollTop > threshold;
            canScrollDown = canScrollDown || target.scrollTop < maxTop - threshold;
        });

        return {
            canScrollUp: canScrollUp,
            canScrollDown: canScrollDown
        };
    }

    /**
     * The "Space below the note" room only once the text has gone down the
     * screen (discussion 1564, css/notes/noteentry.css). It is there to bring
     * the end of a long note up from the bottom edge; under an empty or short
     * note, whose text is high on the screen anyway, it only made the note
     * scroll (on a short window the header, the editor's minimum height and
     * 50vh are taller than the column). So it is given in full once the last
     * line reaches the bottom quarter of what scrolls (NOTE_ROOM_FROM). Above
     * that, the div below the note only fills what is left of the column, so
     * nothing scrolls and a click or a drag down there still lands on it, and
     * a split pane keeps its own bottom padding (pz-room-idle-editor and
     * pz-room-idle-preview on the entry, css/markdown.css). The last line is
     * measured, not the editor's box, whose minimum height is empty.
     */
    var NOTE_ROOM_FROM = 0.75;

    function isTextHighInScroller(scroller, viewportBottom) {
        var top = viewportBottom - scroller.getBoundingClientRect().top - scroller.clientTop + scroller.scrollTop;
        return top <= scroller.clientHeight * NOTE_ROOM_FROM;
    }

    function updateColumnRoom(rightCol, enabled) {
        var space = rightCol ? rightCol.querySelector('.note-bottom-space') : null;
        if (!space) return;
        var inner = space.parentElement;
        var entry = inner.querySelector('.noteentry');
        var idle = false;
        if (enabled && entry && !entry.classList.contains('markdown-split-mode')) {
            var bottom = findNoteContentBottom(inner, true);
            if (bottom === null) bottom = entry.getBoundingClientRect().top;
            idle = bottom !== undefined && isTextHighInScroller(rightCol, bottom);
        }
        if (!idle) {
            if (space.style.height) space.style.height = '';
            return;
        }

        var spaceTop = space.getBoundingClientRect().top - rightCol.getBoundingClientRect().top - rightCol.clientTop + rightCol.scrollTop;
        var fill = Math.max(0, Math.floor(rightCol.clientHeight - spaceTop));
        // What closes the column under the div (the note's bottom padding and
        // margin), measured once per note: what overflows when it fills
        if (typeof space._pzRoomTrail !== 'number') {
            space.style.height = fill + 'px';
            space._pzRoomTrail = Math.max(0, rightCol.scrollHeight - rightCol.clientHeight);
        }
        var height = Math.max(0, fill - space._pzRoomTrail) + 'px';
        if (space.style.height !== height) space.style.height = height;
    }

    function updatePaneRoom(entry, enabled) {
        var split = enabled && entry.classList.contains('markdown-split-mode');

        var scroller = split ? entry.querySelector('.markdown-codemirror-host .cm-scroller') : null;
        var lastLine = scroller ? scroller.querySelector('.cm-content > :last-child') : null;
        entry.classList.toggle('pz-room-idle-editor', !!lastLine && isTextHighInScroller(scroller, lastLine.getBoundingClientRect().bottom));

        var preview = split ? entry.querySelector('.markdown-preview') : null;
        var previewIdle = false;
        if (preview && preview.offsetParent !== null) {
            var bottom = null;
            for (var child = preview.lastElementChild; child && bottom === null; child = child.previousElementSibling) {
                var rect = child.getBoundingClientRect();
                if (rect.height > 0) bottom = rect.bottom;
            }
            if (bottom === null) bottom = preview.getBoundingClientRect().top;
            previewIdle = isTextHighInScroller(preview, bottom);
        }
        entry.classList.toggle('pz-room-idle-preview', previewIdle);
    }

    function updateNoteScrollButtons() {
        var rightCol = document.getElementById('right_col');
        var roomEnabled = document.body.classList.contains('note-virtual-space');
        updateColumnRoom(rightCol, roomEnabled);
        if (rightCol) {
            rightCol.querySelectorAll('.noteentry').forEach(function (entry) {
                updatePaneRoom(entry, roomEnabled);
            });
        }
        var colFits = noteColumnContentFits(rightCol);
        document.body.classList.toggle('note-col-fits', colFits);

        var anyArrowShown = false;
        var bothArrowsShown = false;
        document.querySelectorAll('#right_col .note-scroll-edge-controls').forEach(function (controls) {
            var topButton = controls.querySelector('.note-scroll-top-btn');
            var bottomButton = controls.querySelector('.note-scroll-bottom-btn');
            var state = getNoteScrollState(getNoteScrollTargets(controls), colFits ? rightCol : null);
            // Nothing to scroll at all (the note fits): no arrows
            var scrollable = state.canScrollUp || state.canScrollDown;

            if (noteScrollLockEdge === 'bottom') {
                state.canScrollUp = false;
            } else if (noteScrollLockEdge === 'top') {
                state.canScrollDown = false;
            }

            // At the top or the bottom of a long note, disabled rather than
            // hidden: the arrows keep their place, and the floating stack
            // above them does not move as the note scrolls. A note that fits
            // hides both, the stack then comes down to their place.
            [[topButton, state.canScrollUp], [bottomButton, state.canScrollDown]].forEach(function (pair) {
                if (!pair[0]) return;
                pair[0].hidden = !scrollable;
                pair[0].disabled = !pair[1];
            });
            var topShown = !!topButton && !topButton.hidden;
            var bottomShown = !!bottomButton && !bottomButton.hidden;
            if (topShown || bottomShown) anyArrowShown = true;
            if (topShown && bottomShown) bothArrowsShown = true;
        });
        // The floating stack lifts over the arrows from these
        // (css/ui-customization-panel.css). Recomputed whenever #right_col
        // changes (the MutationObserver below), so a note swapped for the
        // kanban drops them.
        document.body.classList.toggle('note-scroll-arrow-shown', anyArrowShown);
        document.body.classList.toggle('note-scroll-arrows-both-shown', bothArrowsShown);

        updateNoteScrollbarClearance(colFits);
    }

    // Room left between the controls and the bar's box; its 10px gutter
    // already paints the thumb 2px in from each edge (css/layout.css).
    var NOTE_SCROLLBAR_GAP = 4;
    var NOTE_SCROLLBAR_BESIDE_MIN_GAP = 6;

    /**
     * The fixed controls on the right (the arrows above, and .pz-edge-stack
     * over them) step aside for the scrollbar nearest the right edge (#1544):
     * the note's own, or in the split view the right pane's, whose place
     * depends on the window and the pane ratio. They stay beside it when
     * there is room, else move to its left; a short note, a hidden bar
     * (panel:note-scrollbar unticked) or the kanban leave them where they are.
     * Written to --pz-docked-note-scrollbar, which css/notes/noteentry.css
     * and css/ui-customization-panel.css add to their right offset.
     */
    function updateNoteScrollbarClearance(colFits) {
        var rightCol = document.getElementById('right_col');
        var controls = rightCol ? rightCol.querySelector('.note-scroll-edge-controls') : null;
        var offset = 0;

        if (controls && window.matchMedia('(min-width: 801px)').matches) {
            var bar = null;

            [rightCol].concat(getNoteScrollTargets(controls)).forEach(function (el) {
                if (!el || el.scrollHeight - el.clientHeight <= 2) return;
                if (el === rightCol && colFits) return; // its bar is not shown
                var style = getComputedStyle(el);
                if (!/^(auto|scroll)$/.test(style.overflowY)) return;
                var borderLeft = parseFloat(style.borderLeftWidth) || 0;
                var borderRight = parseFloat(style.borderRightWidth) || 0;
                var width = el.offsetWidth - el.clientWidth - borderLeft - borderRight;
                if (width <= 0) return; // hidden, or drawn over the content
                var right = el.getBoundingClientRect().right - borderRight;
                if (!bar || right > bar.right) bar = { left: right - width, right: right };
            });

            if (bar) {
                // Where the controls' right edge sits with no clearance (the
                // controls of a note just swapped in carry none yet)
                var applied = parseFloat(controls.style.getPropertyValue('--pz-docked-note-scrollbar')) || 0;
                var home = window.innerWidth - (parseFloat(getComputedStyle(controls).right) - applied);
                var size = parseFloat(getComputedStyle(controls).width) || 32;
                if (home - size < bar.right + NOTE_SCROLLBAR_BESIDE_MIN_GAP) {
                    offset = Math.max(0, Math.ceil(home - (bar.left - NOTE_SCROLLBAR_GAP)));
                }
            }
        }

        // Written on the two fixed controls that read it, not on <body>: a
        // custom property changed on <body> is inherited by the whole page,
        // which then restyles in full (a third of a second on a long note).
        // Checked on every pass, the arrows being new with every note.
        var value = offset + 'px';
        document.querySelectorAll('.pz-edge-stack, #right_col .note-scroll-edge-controls').forEach(function (el) {
            if (el.style.getPropertyValue('--pz-docked-note-scrollbar') !== value) {
                el.style.setProperty('--pz-docked-note-scrollbar', value);
            }
        });
    }

    function scheduleUpdateNoteScrollButtons() {
        if (noteScrollButtonsUpdateQueued) return;

        noteScrollButtonsUpdateQueued = true;
        requestAnimationFrame(function () {
            noteScrollButtonsUpdateQueued = false;
            updateNoteScrollButtons();
        });
    }

    function initNoteScrollButtons() {
        var rightCol = document.getElementById('right_col');

        scheduleUpdateNoteScrollButtons();

        document.addEventListener('scroll', function (event) {
            var target = event.target;
            if (
                target === rightCol ||
                (target && target.id === 'right_col') ||
                (target && target.classList && (
                    target.classList.contains('markdown-editor') ||
                    target.classList.contains('markdown-preview')
                ))
            ) {
                scheduleUpdateNoteScrollButtons();
            }
        }, true);

        document.addEventListener('input', function (event) {
            var target = event.target;
            if (target && target.closest && target.closest('#right_col .noteentry, #right_col .markdown-editor')) {
                scheduleUpdateNoteScrollButtons();
            }
        });

        document.addEventListener('load', function (event) {
            var target = event.target;
            if (target && target.closest && target.closest('#right_col')) {
                scheduleUpdateNoteScrollButtons();
            }
        }, true);

        window.addEventListener('resize', scheduleUpdateNoteScrollButtons);
        // The bar ticked on or off in Element visibility (panel:note-scrollbar)
        document.addEventListener('poznote-ui-customization-updated', scheduleUpdateNoteScrollButtons);

        // Size changes that fire no scroll: the split view opening, images and
        // diagrams rendering, the outline docking (updateNoteScrollbarClearance).
        // Run at once, before the frame is painted, not on the next one: a note
        // just swapped in would show a frame with the full room below it, and
        // its scrollbar. The room changes no size observed here.
        var resizeObserver = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(function () { updateNoteScrollButtons(); }) : null;
        function observeNoteBoxes() {
            if (!resizeObserver || !rightCol) return;
            resizeObserver.disconnect();
            resizeObserver.observe(rightCol);
            rightCol.querySelectorAll('.noteentry').forEach(function (entry) {
                resizeObserver.observe(entry);
            });
        }
        observeNoteBoxes();

        if (rightCol && typeof MutationObserver !== 'undefined') {
            new MutationObserver(function () {
                observeNoteBoxes();
                scheduleUpdateNoteScrollButtons();
            }).observe(rightCol, {
                childList: true
            });
        }
    }

    /**
     * Copy a value of the line under the note title, then say so. Without the
     * Clipboard API (plain HTTP), through a temporary textarea.
     */
    function copySublineValue(value, toastText) {
        const told = function () {
            if (typeof window.poznoteShowToast === 'function') {
                window.poznoteShowToast(toastText);
            }
        };
        const fallback = function () {
            const area = document.createElement('textarea');
            area.value = value;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.top = '-1000px';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            let ok = false;
            try { ok = document.execCommand('copy'); } catch (err) { ok = false; }
            area.remove();
            if (ok) told();
        };
        if (navigator.clipboard && navigator.clipboard.writeText && window.isSecureContext) {
            navigator.clipboard.writeText(value).then(told, fallback);
        } else {
            fallback();
        }
    }

    /**
     * Handle click events using event delegation
     * @param {Event} e - Click event
     */
    function handleIndexClick(e) {
        const target = e.target.closest('[data-action]');
        if (!target) return;

        const action = target.dataset.action;
        const noteId = target.dataset.noteId;
        const selector = target.dataset.selector;

        switch (action) {
            // Sidebar actions
            case 'toggle-workspace-menu':
                if (typeof toggleWorkspaceMenu === 'function') {
                    toggleWorkspaceMenu(e);
                }
                break;
            case 'toggle-all-folders':
                e.preventDefault();
                e.stopImmediatePropagation();
                if (typeof window.toggleAllFolders === 'function') {
                    window.toggleAllFolders();
                }
                blurAfterPointerActivation(target, e);
                break;
            case 'open-password-settings':
                if (typeof navigateToDisplayOrSettings === 'function') {
                    navigateToDisplayOrSettings('settings.php', {
                        extraParams: { open: 'change-password' },
                        hash: 'change-password-card'
                    });
                }
                break;
            case 'navigate-to-profile':
                if (typeof navigateToDisplayOrSettings === 'function') {
                    navigateToDisplayOrSettings('profile.php');
                }
                break;
            case 'toggle-create-menu':
                if (typeof toggleCreateMenu === 'function') {
                    toggleCreateMenu();
                }
                break;
            case 'toggle-sidebar-menu':
                if (typeof toggleSidebarMenu === 'function') {
                    toggleSidebarMenu(e);
                }
                break;

            // Mobile navigation
            case 'scroll-to-left-column':
                if (typeof scrollToLeftColumn === 'function') {
                    scrollToLeftColumn();
                }
                break;
            case 'scroll-note-bottom':
                e.preventDefault();
                e.stopPropagation();
                scrollNoteToEdge(target, 'bottom');
                break;
            case 'scroll-note-top':
                e.preventDefault();
                e.stopPropagation();
                scrollNoteToEdge(target, 'top');
                break;

            // Text formatting commands
            case 'exec-bold':
                if (typeof isInMarkdownEditor === 'function' && isInMarkdownEditor()) {
                    if (typeof applyMarkdownBold === 'function') {
                        applyMarkdownBold();
                    }
                } else {
                    document.execCommand('bold');
                }
                break;
            case 'exec-italic':
                if (typeof isInMarkdownEditor === 'function' && isInMarkdownEditor()) {
                    if (typeof applyMarkdownItalic === 'function') {
                        applyMarkdownItalic();
                    }
                } else {
                    document.execCommand('italic');
                }
                break;
            case 'exec-underline':
                if (typeof isInMarkdownEditor === 'function' && isInMarkdownEditor()) {
                    if (typeof applyMarkdownUnderline === 'function') {
                        applyMarkdownUnderline();
                    }
                } else {
                    document.execCommand('underline');
                }
                break;
            case 'exec-strikethrough':
                if (typeof isInMarkdownEditor === 'function' && isInMarkdownEditor()) {
                    if (typeof applyMarkdownStrikethrough === 'function') {
                        applyMarkdownStrikethrough();
                    }
                } else {
                    document.execCommand('strikeThrough');
                }
                break;
            case 'exec-unordered-list':
                if (typeof isInMarkdownEditor === 'function' && isInMarkdownEditor()) {
                    if (typeof toggleMarkdownList === 'function') {
                        toggleMarkdownList('ul');
                    }
                } else {
                    execHtmlListCommand(false);
                }
                break;
            case 'exec-ordered-list':
                if (typeof isInMarkdownEditor === 'function' && isInMarkdownEditor()) {
                    if (typeof toggleMarkdownList === 'function') {
                        toggleMarkdownList('ol');
                    }
                } else {
                    execHtmlListCommand(true);
                }
                break;
            case 'exec-task-list':
                if (typeof isInMarkdownEditor === 'function' && isInMarkdownEditor()) {
                    if (typeof toggleMarkdownList === 'function') {
                        toggleMarkdownList('task');
                    }
                } else if (typeof window.toggleChecklistSelection === 'function') {
                    window.toggleChecklistSelection();
                }
                break;
            case 'exec-task-remove':
                if (typeof isInMarkdownEditor === 'function' && isInMarkdownEditor()) {
                    if (typeof toggleMarkdownList === 'function') {
                        toggleMarkdownList('task-remove');
                    }
                }
                break;
            case 'exec-remove-format': {
                // Markdown, a bare caret in some formatting (the bar above a
                // phone's keyboard): out of it, what is typed next is plain.
                // Same as "Clear formatting at cursor" in the command menu.
                var clearApi = window.PoznoteMarkdownCodeMirror;
                var clearSelection = window.getSelection();
                var clearNode = clearSelection && clearSelection.rangeCount ? clearSelection.getRangeAt(0).startContainer : null;
                if (clearNode && clearNode.nodeType === 3) clearNode = clearNode.parentElement;
                var clearHost = clearNode && clearNode.closest ? clearNode.closest('.markdown-editor') : null;
                if (clearHost && clearSelection.isCollapsed && clearApi && typeof clearApi.leaveInlineFormat === 'function' &&
                    clearApi.isCodeMirrorEditor(clearHost)) {
                    clearApi.leaveInlineFormat(clearHost);
                    break;
                }
                // Markdown, a selection: its inline formats go (bold, italic,
                // colours, code...), the text and its links stay
                if (clearHost && clearApi && typeof clearApi.clearSpanFormat === 'function' && clearApi.isCodeMirrorEditor(clearHost)) {
                    clearApi.clearSpanFormat(clearHost, '');
                    break;
                }
                clearHtmlFormatting();
                break;
            }

            // Toolbar functions
            case 'add-link':
                if (typeof addLinkToNote === 'function') {
                    addLinkToNote();
                }
                break;
            case 'toggle-red-color':
                if (typeof toggleRedColor === 'function') {
                    toggleRedColor(target);
                }
                break;
            case 'toggle-yellow-highlight':
                if (typeof toggleYellowHighlight === 'function') {
                    toggleYellowHighlight(target);
                }
                break;
            case 'change-font-size':
                if (typeof changeFontSize === 'function') {
                    changeFontSize(target);
                }
                break;
            case 'change-alignment':
                if (typeof changeAlignment === 'function') {
                    changeAlignment(target);
                }
                break;
            case 'change-quote':
                if (typeof changeQuote === 'function') {
                    changeQuote(target);
                }
                break;
            case 'toggle-code-block':
                if (typeof toggleCodeBlock === 'function') {
                    toggleCodeBlock();
                }
                break;
            case 'toggle-inline-code':
                if (typeof toggleInlineCode === 'function') {
                    toggleInlineCode();
                }
                break;
            case 'insert-excalidraw':
                if (typeof insertExcalidrawDiagram === 'function') {
                    insertExcalidrawDiagram();
                }
                break;
            case 'toggle-emoji-picker':
                if (typeof toggleEmojiPicker === 'function') {
                    toggleEmojiPicker();
                }
                break;
            case 'toggle-table-picker':
                if (typeof toggleTablePicker === 'function') {
                    toggleTablePicker(target);
                }
                break;
            case 'insert-checklist':
                if (typeof insertChecklist === 'function') {
                    insertChecklist();
                }
                break;
            case 'insert-separator':
                if (typeof insertSeparator === 'function') {
                    insertSeparator();
                }
                break;
            case 'open-note-reference-modal':
                if (typeof openNoteReferenceModal === 'function') {
                    openNoteReferenceModal();
                }
                break;
            case 'create-linked-note':
                if (typeof createLinkedNoteFromCurrent === 'function') {
                    createLinkedNoteFromCurrent();
                }
                break;
            case 'open-search-replace-modal':
                if (noteId && typeof openSearchReplaceModal === 'function') {
                    if (document.getElementById('searchReplaceBar' + noteId)) {
                        openSearchReplaceModal(noteId);
                    } else {
                        // Sidebar menu of a note that is not the loaded one:
                        // open it with the search bar armed via open_search=1
                        // (handled in search-replace.js on DOMContentLoaded)
                        var wsForSearch = (typeof selectedWorkspace !== 'undefined' && selectedWorkspace) ||
                            (typeof getSelectedWorkspace === 'function' ? getSelectedWorkspace() : '') || '';
                        var searchUrl = 'index.php?note=' + encodeURIComponent(noteId) + '&open_search=1';
                        if (wsForSearch) searchUrl += '&workspace=' + encodeURIComponent(wsForSearch);
                        window.location.href = searchUrl;
                    }
                }
                break;
            case 'clear-completed-tasks':
                if (noteId && typeof clearCompletedTasks === 'function') {
                    clearCompletedTasks(noteId);
                }
                closeTasklistActionsMenus();
                break;
            case 'uncheck-all-tasks':
                if (noteId && typeof uncheckAllTasks === 'function') {
                    uncheckAllTasks(noteId);
                }
                closeTasklistActionsMenus();
                break;
            case 'open-tasks-page': {
                const workspace = (typeof getSelectedWorkspace === 'function' ? getSelectedWorkspace() : '') || '';
                window.location.href = 'tasks.php' + (workspace ? '?workspace=' + encodeURIComponent(workspace) : '');
                break;
            }
            case 'toggle-tasklist-actions':
                toggleTasklistActionsMenu(noteId, target);
                break;
            case 'show-tag-edit-modal':
                if (noteId && typeof showNoteTagsModal === 'function') {
                    closeTasklistActionsMenus();
                    showNoteTagsModal(noteId);
                }
                break;
            case 'close-tags-modal':
                const tagsModal = document.getElementById('tagsModal');
                if (tagsModal) {
                    tagsModal.style.display = 'none';
                    // Clean up modal content
                    const container = document.getElementById('tagsModalTagsList');
                    if (container) container.innerHTML = '';
                    const tagInput = document.getElementById('tagsModalInput');
                    if (tagInput) tagInput.value = '';
                }
                break;
            case 'close-user-settings-info-modal':
                const userSettingsModal = document.getElementById('userSettingsInfoModal');
                if (userSettingsModal) {
                    userSettingsModal.style.display = 'none';
                }
                break;

            // Note actions with noteId
            // (toggle-ai-chat / ai-chat-clear are handled in ai-chat.js so the
            // panel also works on pages without index-events.js)
            case 'save-note':
                // Same as Ctrl+S: save now, the toast once the server confirmed.
                // After a full page load the current note id is only set when
                // the note gets focused: the button names it itself.
                if (typeof window.saveNoteImmediately === 'function') {
                    if (noteId) {
                        window.noteid = noteId;
                    }
                    window.saveNoteImmediately({ onSaved: window.showSavedToast });
                }
                break;
            case 'toggle-favorite':
                if (noteId && typeof toggleFavorite === 'function') {
                    toggleFavorite(noteId);
                }
                break;
            case 'toggle-speed-dial':
                // The variant clicked says what to do
                if (noteId && typeof window.setNoteSpeedDial === 'function') {
                    var toolbarElForSpeedDial = target.closest('.note-edit-toolbar');
                    var menuElForSpeedDial = toolbarElForSpeedDial && toolbarElForSpeedDial.querySelector('.mobile-toolbar-menu');
                    if (menuElForSpeedDial) menuElForSpeedDial.hidden = true;
                    window.setNoteSpeedDial(noteId, target.classList.contains('speed-dial-state-off'));
                }
                break;
            case 'toggle-offline':
                // The variant clicked says what to do: "Stop" also shows for
                // a note this browser keeps on its own (recent, favorite...)
                if (noteId && typeof toggleNoteOffline === 'function') {
                    toggleNoteOffline(noteId, !target.classList.contains('offline-state-kept'));
                }
                break;
            case 'open-share-modal':
                if (noteId && typeof openPublicShareModal === 'function') {
                    openPublicShareModal(noteId, target);
                }
                break;
            case 'show-attachment-dialog':
                if (noteId && typeof showAttachmentDialog === 'function') {
                    showAttachmentDialog(noteId);
                }
                break;
            case 'open-note-new-tab':
                if (noteId && typeof openNoteInNewTab === 'function') {
                    openNoteInNewTab(noteId);
                }
                break;
            case 'close-note-tab':
                if (noteId && window.tabManager && typeof window.tabManager.closeTabByNoteId === 'function') {
                    window.tabManager.closeTabByNoteId(noteId, true);
                }
                break;
            case 'toggle-mobile-toolbar-menu':
                if (typeof toggleMobileToolbarMenu === 'function') {
                    toggleMobileToolbarMenu(target);
                }
                break;
            case 'trigger-mobile-action':
                if (selector && typeof triggerMobileToolbarAction === 'function') {
                    triggerMobileToolbarAction(target, selector);
                }
                break;
            case 'insert-audio-file':
                if (typeof triggerMobileToolbarAudioInsert === 'function') {
                    triggerMobileToolbarAudioInsert(target);
                }
                break;
            case 'duplicate-note':
                if (noteId && typeof duplicateNote === 'function') {
                    duplicateNote(noteId);
                }
                break;
            case 'show-snapshot':
                if (noteId && typeof window.openNoteRevisions === 'function') {
                    // Close the toolbar menu
                    var toolbarEl = target.closest('.note-edit-toolbar');
                    if (toolbarEl) {
                        var menuEl = toolbarEl.querySelector('.mobile-toolbar-menu');
                        if (menuEl) menuEl.hidden = true;
                    }
                    window.openNoteRevisions(noteId);
                }
                break;
            case 'reveal-folder-in-tree':
                // Keep the click inside the breadcrumb: on mobile anything that
                // reacts to a tap on the note pane would scroll straight back to
                // the note we are navigating away from.
                e.preventDefault();
                e.stopPropagation();
                if (typeof revealFolderInTree === 'function') {
                    revealFolderInTree(target.dataset.folderId);
                }
                break;
            case 'show-move-folder-dialog':
                if (isSharedWorkspaceReadOnly()) {
                    break;
                }
                if (noteId && typeof showMoveFolderDialog === 'function') {
                    const fId = target.dataset.folderId;
                    const fName = target.dataset.folder;
                    showMoveFolderDialog(noteId, fId, fName);
                }
                break;
            case 'create-note-shortcut':
                if (isSharedWorkspaceReadOnly()) {
                    break;
                }
                if (noteId && typeof window.openLinkedNoteFolderSelectorModal === 'function') {
                    window.openLinkedNoteFolderSelectorModal(noteId, target.dataset.noteTitle || '');
                }
                break;
            case 'delete-note-shortcuts':
                if (isSharedWorkspaceReadOnly()) {
                    break;
                }
                if (noteId && typeof window.deleteNoteShortcuts === 'function') {
                    // The toolbar button also carries the ids the server found,
                    // which reach a shortcut left in another workspace
                    window.deleteNoteShortcuts(noteId, (target.dataset.shortcutIds || '').split(',').filter(Boolean));
                }
                break;
            case 'archive-note':
                if (isSharedWorkspaceReadOnly()) {
                    break;
                }
                if (noteId && typeof archiveNote === 'function') {
                    // The toolbar menu stays open on its own item clicks, and
                    // would sit on top of the confirmation.
                    var toolbarElForArchive = target.closest('.note-edit-toolbar');
                    if (toolbarElForArchive) {
                        var menuElForArchive = toolbarElForArchive.querySelector('.mobile-toolbar-menu');
                        if (menuElForArchive) menuElForArchive.hidden = true;
                    }
                    archiveNote(noteId, target.dataset.noteTitle);
                }
                break;
            case 'show-export-modal':
                if (typeof showExportModal === 'function') {
                    const filename = target.dataset.filename;
                    const title = target.dataset.title;
                    const noteType = target.dataset.noteType;
                    showExportModal(noteId, filename, title, noteType);
                }
                break;
            case 'print-note':
                if (noteId && typeof exportNoteToPrint === 'function') {
                    // Close the toolbar menu
                    var toolbarElForPrint = target.closest('.note-edit-toolbar');
                    if (toolbarElForPrint) {
                        var menuElForPrint = toolbarElForPrint.querySelector('.mobile-toolbar-menu');
                        if (menuElForPrint) menuElForPrint.hidden = true;
                    }
                    exportNoteToPrint(noteId, target.dataset.noteType);
                }
                break;
            case 'copy-note-markdown':
                if (noteId && typeof copyNoteAsMarkdown === 'function') {
                    var toolbarElForCopy = target.closest('.note-edit-toolbar');
                    var menuElForCopy = toolbarElForCopy ? toolbarElForCopy.querySelector('.mobile-toolbar-menu') : null;
                    if (menuElForCopy) menuElForCopy.hidden = true;
                    copyNoteAsMarkdown(noteId);
                }
                break;
            case 'show-convert-modal':
                if (noteId && typeof showConvertNoteModal === 'function') {
                    const convertTo = target.dataset.convertTo;
                    showConvertNoteModal(noteId, convertTo);
                }
                break;
            case 'rename-note':
                if (isSharedWorkspaceReadOnly()) {
                    break;
                }
                if (noteId && typeof window.renameNote === 'function') {
                    window.renameNote(noteId, target.dataset.noteTitle || '');
                }
                break;
            case 'delete-note':
                if (noteId && typeof deleteNote === 'function') {
                    deleteNote(noteId);
                }
                break;
            case 'cycle-markdown-view':
                if (noteId && typeof window.cycleMarkdownView === 'function') {
                    window.cycleMarkdownView(noteId);
                }
                blurAfterPointerActivation(target, e);
                break;
            case 'show-note-info':
                if (noteId && typeof window.showNoteInfoModal === 'function') {
                    // From the toolbar's "..." menu: close it first
                    var toolbarElForInfo = target.closest('.note-edit-toolbar');
                    var menuElForInfo = toolbarElForInfo && toolbarElForInfo.querySelector('.mobile-toolbar-menu');
                    if (menuElForInfo) menuElForInfo.hidden = true;
                    window.showNoteInfoModal(noteId);
                }
                break;
            case 'toggle-note-lock':
                // Lock the note against editing, or unlock it
                // (js/note-edit-lock.js, lib/note-lock.php)
                if (noteId && typeof window.toggleNoteManualLock === 'function') {
                    window.toggleNoteManualLock(noteId);
                }
                break;
            case 'copy-note-id':
                // The id under the note title (css/notes/subline.css): the
                // number an API call, an MCP call or a ?note= link needs
                if (noteId) {
                    const copiedId = String(noteId);
                    copySublineValue(copiedId, window.t
                        ? window.t('index.note.id_copied', { id: copiedId }, 'Note id {{id}} copied')
                        : 'Note id ' + copiedId + ' copied');
                }
                break;
            case 'copy-note-meta': {
                // The other entries of that line: the creation and
                // modification dates (the date alone) and the characters,
                // words and lines (the bare number)
                const copiedValue = target.getAttribute('data-copy-value') || '';
                if (copiedValue !== '') {
                    copySublineValue(copiedValue, window.t
                        ? window.t('index.note.value_copied', { value: copiedValue }, '{{value}} copied')
                        : copiedValue + ' copied');
                }
                break;
            }
            case 'navigate-tags':
                window.location = 'list_tags.php?workspace=' + encodeURIComponent(window.selectedWorkspace || '');
                break;
            case 'download-attachment':
                if (typeof downloadAttachment === 'function') {
                    const attachmentId = target.dataset.attachmentId;
                    downloadAttachment(attachmentId, noteId);
                }
                break;
            case 'open-kanban-view': {
                e.preventDefault();
                e.stopImmediatePropagation();

                const kanbanFolderId = target.dataset.folderId;
                const kanbanFolderName = target.dataset.folderName || '';

                if (kanbanFolderId && typeof window.openKanbanView === 'function') {
                    // Close folder actions menu if opened from there
                    if (typeof window.closeFolderActionsMenu === 'function') {
                        window.closeFolderActionsMenu(kanbanFolderId);
                    }

                    window.openKanbanView(parseInt(kanbanFolderId, 10), kanbanFolderName);

                    // On mobile, scroll to the right column to show the Kanban board
                    if (window.innerWidth <= 800 && typeof window.scrollToRightColumn === 'function') {
                        window.scrollToRightColumn();
                    }
                }
                break;
            }
        }
    }

    /**
     * Initialize tasklists from JSON data element
     */
    function initializeTasklists() {
        var dataElement = document.getElementById('tasklist-init-data');
        if (dataElement && typeof initializeTaskList === 'function') {
            try {
                var tasklistIds = JSON.parse(dataElement.textContent);
                if (Array.isArray(tasklistIds)) {
                    tasklistIds.forEach(function (id) {
                        initializeTaskList(id, 'tasklist');
                    });
                }
            } catch (e) {
                console.error('Error parsing tasklist init data:', e);
            }
        }
    }

    /**
     * Initialize markdown notes from JSON data element
     */
    function initializeMarkdownNotes() {
        var dataElement = document.getElementById('markdown-init-data');
        if (dataElement && typeof initializeMarkdownNote === 'function') {
            try {
                var markdownIds = JSON.parse(dataElement.textContent);
                if (Array.isArray(markdownIds)) {
                    markdownIds.forEach(function (id) {
                        initializeMarkdownNote(id);
                    });
                }
            } catch (e) {
                console.error('Error parsing markdown init data:', e);
            }
        }
    }

    /**
     * Track opened note and process note references
     */
    window.trackAndProcessNotes = function () {
        // Track the currently opened note for recent notes list
        var noteEntry = document.querySelector('.noteentry[data-note-id]');
        if (noteEntry && typeof window.trackNoteOpened === 'function') {
            var noteId = noteEntry.getAttribute('data-note-id');
            var heading = noteEntry.getAttribute('data-note-heading');
            if (noteId && heading && !shouldSkipInitialDefaultNoteTracking(noteId)) {
                window.trackNoteOpened(noteId, heading);
            }
        }

        // Process note references [[Note Title]] in rendered content
        if (typeof window.processNoteReferences === 'function') {
            var noteEntries = document.querySelectorAll('.noteentry');
            noteEntries.forEach(function (entry) {
                // Only process for view mode or after markdown rendering
                window.processNoteReferences(entry);
            });
        }
    }

    /**
     * Check for unsaved drafts after note loads
     */
    function checkForDrafts() {
        var dataElement = document.getElementById('current-note-data');
        if (dataElement && typeof checkForUnsavedDraft === 'function') {
            try {
                var data = JSON.parse(dataElement.textContent);
                if (data && data.noteId) {
                    setTimeout(function () {
                        // Check if this was a forced refresh (skip auto-restore in that case)
                        var isRefresh = window.location.search.includes('_refresh=');
                        checkForUnsavedDraft(data.noteId, isRefresh);
                    }, 500); // Small delay to ensure content is fully loaded
                }
            } catch (e) {
                console.error('Error parsing current note data:', e);
            }
        }
    }

    /**
     * Initialize page configuration from JSON data element
     */
    function initializePageConfig() {
        // Load page config (isSearchMode, currentNoteFolder, selectedWorkspace)
        var configElement = document.getElementById('page-config-data');
        if (configElement) {
            try {
                var config = JSON.parse(configElement.textContent);
                window.isSearchMode = config.isSearchMode || false;
                window.currentNoteFolder = config.currentNoteFolder;
                window.selectedWorkspace = config.selectedWorkspace || '';
                window.userId = config.userId;
                window.userEntriesPath = config.userEntriesPath;
                window.defaultNoteSortType = config.defaultNoteSortType || 'updated_desc';
                window.isAdmin = config.isAdmin || false;
            } catch (e) {
                console.error('Error parsing page config data:', e);
            }
        }

        // Load workspace display map
        var mapElement = document.getElementById('workspace-display-map-data');
        if (mapElement) {
            try {
                window.workspaceDisplayMap = JSON.parse(mapElement.textContent);
            } catch (e) {
                window.workspaceDisplayMap = {};
                console.error('Error parsing workspace display map:', e);
            }
        }

        // Update workspace title - use selectedWorkspace from PHP (no more localStorage dependency)
        var lastOpenedFlag = document.getElementById('workspace-last-opened-flag');
        if (lastOpenedFlag) {
            try {
                var currentWs = (typeof selectedWorkspace !== 'undefined') ? selectedWorkspace :
                    (typeof window.selectedWorkspace !== 'undefined') ? window.selectedWorkspace : null;
                if (currentWs && currentWs !== '__last_opened__') {
                    var titleElement = document.querySelector('.workspace-title-text');
                    if (titleElement && window.workspaceDisplayMap) {
                        // Use the display map to get the proper label
                        var displayName = window.workspaceDisplayMap[currentWs] || currentWs;
                        titleElement.textContent = displayName;
                        titleElement.title = displayName;
                    }
                }
            } catch (e) {
                console.error('Error updating workspace title:', e);
            }
        }
    }

    // Expose initializePageConfig globally so it can be called from main.js
    window.initializePageConfig = initializePageConfig;

    /**
     * Restore folder states from localStorage
     */
    function restoreFolderStates() {
        try {
            var folderContents = document.querySelectorAll('.folder-content');
            for (var i = 0; i < folderContents.length; i++) {
                var content = folderContents[i];
                var folderId = content.id;
                var savedState = localStorage.getItem('folder_' + folderId);

                if (savedState === 'closed') {
                    // add a closed class so CSS can hide it; existing code expects this state
                    content.classList.add('closed');
                }
            }
        } catch (e) {
            // ignore errors during initial folder state restoration
            console.debug('index-events: restoreFolderStates() failed:', e);
        }
    }

    /**
     * The last line of a rich-text note when it is a plain block (paragraph,
     * div, heading), null otherwise. The caret goes inside it: left on the
     * note itself, after its last block, Firefox types loose text under that
     * block (issue #1580).
     * @param {HTMLElement} el
     */
    function getLastTextLine(el) {
        if (!el.classList.contains('noteentry')) return null;
        var last = el.lastChild;
        while (last && last.nodeType === Node.TEXT_NODE && last.textContent.trim() === '') {
            last = last.previousSibling;
        }
        if (!last || last.nodeType !== Node.ELEMENT_NODE || !/^(P|DIV|H[1-6])$/.test(last.tagName)) return null;
        if (!last.isContentEditable || (last.className && !last.classList.contains('excalidraw-placeholder'))) return null;
        // A div wrapping a list, a table... is not a line
        if (last.querySelector('p, div, ul, ol, table, pre, blockquote, details, aside')) return null;
        return last;
    }

    /**
     * Helper to place cursor at the end of contentEditable
     *
     * The focus must not scroll (issue #1752): the caret lands at the end of
     * the note, right above the click, but Chromium's own focus() brings the
     * top of the element into view instead, which threw the reader back to
     * the first line whenever the room the "Space below the note" setting
     * leaves under a long note was clicked.
     * @param {HTMLElement} el
     */
    function focusAtEnd(el) {
        if (!el) return;

        // A Markdown editor is CodeMirror: it owns its selection, and focusing
        // its host div would place no caret at all (issue #1752)
        var codeMirror = noteCodeMirrorApi(el);
        if (codeMirror) {
            var end = typeof codeMirror.getLength === 'function' ? codeMirror.getLength(el) : 0;
            // Rich text, a note that ends with a table: the end of the note is
            // inside the drawn table, where no caret can stand, and CodeMirror
            // put it back above the table. A line is opened after the table,
            // as Arrow down from its last row does, behind an empty line (glued
            // to the table, the text would be one more row of it).
            if (endsWithRichTextTable(el, codeMirror) && typeof codeMirror.replaceRange === 'function') {
                codeMirror.replaceRange(el, end, end, '\n\n');
                return;
            }
            if (typeof codeMirror.setSelection === 'function') {
                codeMirror.setSelection(el, end, end);
            } else if (typeof codeMirror.focus === 'function') {
                codeMirror.focus(el);
            }
            return;
        }

        // Nothing to focus in a note that takes no caret: a task list, a
        // Markdown note showing its preview, a note held read-only
        if (!el.isContentEditable) return;

        try {
            el.focus({ preventScroll: true });
        } catch (e) {
            el.focus();
        }
        if (typeof window.getSelection != "undefined" && typeof document.createRange != "undefined") {
            var sel = window.getSelection();
            sel.removeAllRanges();
            sel.addRange(noteEndRange(el));
        }
    }

    /**
     * Collapsed range at the end of a rich-text note: inside its last line
     * when that line is a plain block, at the end of the note otherwise.
     * @param {HTMLElement} el
     */
    function noteEndRange(el) {
        var range = document.createRange();
        var lastLine = getLastTextLine(el);
        if (lastLine && lastLine.lastChild && lastLine.lastChild.nodeName === 'BR') {
            range.setStartBefore(lastLine.lastChild);
        } else {
            range.selectNodeContents(lastLine || el);
        }
        range.collapse(false);
        return range;
    }

    /**
     * Is el a Markdown editor in the rich text view whose last line is a row
     * of a table (drawn there whatever the caret does)?
     * @param {HTMLElement} el
     * @param {Object} codeMirror
     */
    function endsWithRichTextTable(el, codeMirror) {
        var body = document.body;
        if (!body || body.getAttribute('data-markdown-live-editing') !== '1' ||
            body.getAttribute('data-markdown-live-syntax') !== '0') return false;
        if (typeof codeMirror.isLivePreview !== 'function' || !codeMirror.isLivePreview(el)) return false;
        if (typeof codeMirror.getValue !== 'function') return false;
        var lines = String(codeMirror.getValue(el) || '').split('\n');
        if (!/^ {0,3}\|/.test(lines[lines.length - 1])) return false;
        // (a line of a code block left open is not a table)
        var fences = lines.filter(function (line) { return /^ {0,3}(```|~~~)/.test(line); }).length;
        return fences % 2 === 0;
    }

    /**
     * The CodeMirror API when el hosts a Markdown editor, null otherwise.
     * @param {HTMLElement} el
     */
    function noteCodeMirrorApi(el) {
        var codeMirror = window.PoznoteMarkdownCodeMirror;
        if (!codeMirror || typeof codeMirror.isCodeMirrorEditor !== 'function') return null;
        return codeMirror.isCodeMirrorEditor(el) ? codeMirror : null;
    }

    // Parts of the note column that belong to a control rather than to the
    // background around the text
    var NOTE_BACKGROUND_SKIP = 'button, a, input, textarea, select, [contenteditable="true"], .search-replace-bar, .mobile-toolbar-menu, .note-edit-toolbar, .note-tags-row, .note-subline, summary, details';

    /**
     * Is this mouse event on the background around the note's text, rather
     * than on something that handles it itself?
     * @param {MouseEvent} e
     */
    function isNoteBackgroundEvent(e) {
        // Keep out of the sidebar and the notes list
        if (!e.target.closest('#right_col')) return false;
        if (e.target.closest(NOTE_BACKGROUND_SKIP)) return false;
        // A toggle block opens and closes on its own header
        if (e.target.tagName === 'SUMMARY' || e.target.tagName === 'DETAILS' || e.target.closest('.toggle-block')) return false;
        if (e.target.tagName === 'I' || e.target.tagName === 'SVG' || e.target.tagName === 'PATH') {
            if (e.target.closest('button, a, .cursor-pointer, .note-tags-row')) return false;
        }
        return true;
    }

    /**
     * The note on screen and what takes the caret inside it: the entry itself
     * for a rich-text note, the Markdown editor host for a Markdown one.
     */
    function visibleNoteCaretTarget() {
        var noteEntry = document.querySelector('#right_col .noteentry');
        if (!noteEntry || noteEntry.offsetParent === null) return null;

        var target = noteEntry;
        var markdownEditor = noteEntry.querySelector('.markdown-editor');
        if (markdownEditor && markdownEditor.offsetParent !== null) {
            target = markdownEditor;
        }
        return { entry: noteEntry, target: target };
    }

    /**
     * Is the pointer in the empty room under the note, rather than beside it?
     * Only the room below stands in for the end of the text. The side gutters
     * a narrowed note leaves (the "Note width" setting, or "center note
     * content") are background next to a line, and a click there used to send
     * the caret to the end of the note (issue #1752).
     * @param {MouseEvent} e
     * @param {HTMLElement} noteEntry
     */
    function isBelowNote(e, noteEntry) {
        if (e.target.classList && e.target.classList.contains('note-bottom-space')) return true;
        return e.clientY > noteEntry.getBoundingClientRect().bottom;
    }

    /* Selecting with the mouse from the room below the note (issue #1752).
       That room is a div of its own next to the editor, not part of it, so the
       browser has no text there to anchor a selection in and a drag starting
       below the note selected nothing at all, while a text editor selects the
       end of the text. The selection is therefore extended by hand, from the
       end of the note to the line under the pointer.
       Nothing is cancelled on the way: the browser's own drag out of an empty
       div produces no selection to compete with this one (measured), and its
       mousedown still collapses a selection left over from before. */
    var noteSpaceDrag = null;
    var noteSpaceDragDidSelect = false;
    // Below this, the pointer was held still and it is a plain click
    var NOTE_SPACE_DRAG_SLOP = 4;
    // Pixels per frame once the pointer is dragged out of the column
    var NOTE_SPACE_DRAG_STEP = 14;

    /**
     * Collapsed range at viewport coordinates, when it lands inside el.
     * @param {HTMLElement} el
     */
    function caretRangeInside(el, x, y) {
        var range = null;
        try {
            if (document.caretRangeFromPoint) {
                range = document.caretRangeFromPoint(x, y);
            } else if (document.caretPositionFromPoint) {
                var position = document.caretPositionFromPoint(x, y);
                if (position && position.offsetNode) {
                    range = document.createRange();
                    range.setStart(position.offsetNode, position.offset);
                }
            }
        } catch (e) {
            console.debug('index-events: caretRangeInside() failed:', e);
            return null;
        }
        if (!range || !el.contains(range.startContainer)) return null;
        return range;
    }

    /**
     * The pointer brought inside the part of the note that is on screen: it
     * is under the text, and in a narrowed note often beside it as well.
     * @param {HTMLElement} el
     */
    function noteSpacePoint(el, x, y) {
        var rect = el.getBoundingClientRect();
        var column = document.getElementById('right_col');
        var view = column ? column.getBoundingClientRect() : { top: 0, bottom: window.innerHeight };
        var top = Math.max(rect.top, view.top) + 1;
        var bottom = Math.min(rect.bottom, view.bottom) - 1;
        if (bottom < top) return null;

        return {
            x: Math.min(Math.max(x, rect.left + 1), rect.right - 1),
            y: Math.min(Math.max(y, top), bottom)
        };
    }

    function extendNoteSpaceSelection(state, x, y) {
        var point = noteSpacePoint(state.target, x, y);
        if (!point) return;

        if (state.codeMirror) {
            var position = state.codeMirror.getPosAtCoords(state.target, point.x, point.y);
            if (typeof position !== 'number') return;
            state.codeMirror.setSelection(state.target, state.anchorPosition, position);
            return;
        }

        var range = caretRangeInside(state.target, point.x, point.y);
        var selection = window.getSelection();
        if (!range || !selection || !state.anchorNode) return;
        selection.setBaseAndExtent(state.anchorNode, state.anchorOffset, range.startContainer, range.startOffset);
    }

    function beginNoteSpaceSelection(state) {
        state.selecting = true;

        if (state.codeMirror) {
            state.anchorPosition = state.codeMirror.getLength(state.target);
            return;
        }

        var end = noteEndRange(state.target);
        try {
            state.target.focus({ preventScroll: true });
        } catch (e) {
            state.target.focus();
        }
        state.anchorNode = end.startContainer;
        state.anchorOffset = end.startOffset;
    }

    /* Dragged out of the column, the selection keeps growing the way a native
       one does: the pointer has stopped moving, so the scrolling is driven by
       frames and the selection extended again from where the pointer was left.
       Only beyond the edge, never inside: the drag starts in the room below
       the note, often near the bottom of the column, and a margin there would
       scroll the note away under the pointer. */
    function scheduleNoteSpaceAutoScroll(state) {
        if (state.frame) return;

        var column = document.getElementById('right_col');
        if (!column) return;

        state.frame = window.requestAnimationFrame(function () {
            state.frame = 0;
            if (noteSpaceDrag !== state || !state.selecting) return;

            var view = column.getBoundingClientRect();
            var step = 0;
            if (state.pointerY < view.top) step = -NOTE_SPACE_DRAG_STEP;
            else if (state.pointerY > view.bottom) step = NOTE_SPACE_DRAG_STEP;
            if (!step) return;

            var before = column.scrollTop;
            column.scrollTop = before + step;
            if (column.scrollTop === before) return;

            extendNoteSpaceSelection(state, state.pointerX, state.pointerY);
            scheduleNoteSpaceAutoScroll(state);
        });
    }

    function handleNoteSpaceMouseDown(e) {
        if (e.button !== 0 || e.detail > 1) return;
        if (!isNoteBackgroundEvent(e)) return;

        var caret = visibleNoteCaretTarget();
        if (!caret || !isBelowNote(e, caret.entry)) return;

        // A note that takes no caret takes no selection either
        var codeMirror = noteCodeMirrorApi(caret.target);
        if (!codeMirror && !caret.target.isContentEditable) return;

        noteSpaceDrag = {
            target: caret.target,
            codeMirror: codeMirror,
            startX: e.clientX,
            startY: e.clientY,
            pointerX: e.clientX,
            pointerY: e.clientY,
            selecting: false,
            frame: 0
        };
        document.addEventListener('mousemove', handleNoteSpaceMouseMove, true);
        document.addEventListener('mouseup', endNoteSpaceDrag, true);
    }

    function handleNoteSpaceMouseMove(e) {
        var state = noteSpaceDrag;
        if (!state) return;

        // The button was released where no mouseup could be heard (another
        // window, a drag out of the browser): nothing is being dragged
        if (e.buttons === 0) {
            endNoteSpaceDrag();
            return;
        }

        state.pointerX = e.clientX;
        state.pointerY = e.clientY;

        if (!state.selecting) {
            if (Math.abs(e.clientX - state.startX) < NOTE_SPACE_DRAG_SLOP
                && Math.abs(e.clientY - state.startY) < NOTE_SPACE_DRAG_SLOP) return;
            beginNoteSpaceSelection(state);
        }

        extendNoteSpaceSelection(state, e.clientX, e.clientY);
        scheduleNoteSpaceAutoScroll(state);
    }

    function endNoteSpaceDrag() {
        var state = noteSpaceDrag;
        noteSpaceDrag = null;
        document.removeEventListener('mousemove', handleNoteSpaceMouseMove, true);
        document.removeEventListener('mouseup', endNoteSpaceDrag, true);
        if (!state) return;

        if (state.frame) window.cancelAnimationFrame(state.frame);
        // The click that closes the drag must leave the selection alone
        noteSpaceDragDidSelect = state.selecting;
    }

    /**
     * Handle clicks on note background to focus the editor at the end
     */
    function handleNoteBackgroundClick(e) {
        // The click that ends a drag through the room below the note: the
        // selection it just made is the point, do not collapse it
        var afterDrag = noteSpaceDragDidSelect;
        noteSpaceDragDidSelect = false;
        if (afterDrag) return;

        if (!isNoteBackgroundEvent(e)) return;

        // Check if text is being selected - don't focus if user is selecting text
        const selection = window.getSelection();
        if (selection && selection.toString().length > 0) {
            return;
        }

        const caret = visibleNoteCaretTarget();
        if (!caret) return;

        if (isBelowNote(e, caret.entry)) {
            focusAtEnd(caret.target);
            e.preventDefault();
        }
    }

    // ============================================================
    // Main Event Initialization
    // ============================================================
    document.addEventListener('DOMContentLoaded', function () {
        // Attach global event listeners
        document.addEventListener('click', handleIndexClick);
        // Save now must not take the focus away from the note: on a phone the
        // keyboard would close
        document.addEventListener('mousedown', function (e) {
            if (e.target.closest && e.target.closest('.note-edit-toolbar .btn-save')) {
                e.preventDefault();
            }
        });
        document.addEventListener('click', handleNoteBackgroundClick);
        document.addEventListener('mousedown', handleNoteSpaceMouseDown, true);
        document.addEventListener('focusin', handleIndexFocus);

        // Initialize page configuration first
        initializePageConfig();
        restoreFolderStates();
        initNoteScrollButtons();

        // Check for kanban parameter in URL to restore Kanban view
        const urlParams = new URLSearchParams(window.location.search);
        const kanbanFolderId = urlParams.get('kanban');
        if (kanbanFolderId && typeof window.openKanbanView === 'function') {
            window.openKanbanView(parseInt(kanbanFolderId, 10), undefined, { noMobileSlide: true });
        }

        // Initialize tasklists and markdown notes
        initializeTasklists();
        initializeMarkdownNotes();
        if (typeof window.trackAndProcessNotes === 'function') {
            window.trackAndProcessNotes();
        }
        checkForDrafts();

        // Initialize mobile note click handlers
        initializeNoteClickHandlers();
        checkAndScrollToNote();

        // Initialize image click handlers for images in notes
        if (typeof reinitializeImageClickHandlers === 'function') {
            reinitializeImageClickHandlers();
        }

        // Check if we need to expand a specific folder (e.g., after creating a template)
        const expandFolderId = urlParams.get('expand_folder');
        if (expandFolderId && typeof window.toggleFolder === 'function') {
            // Wait for the DOM to be fully loaded including folder structure
            setTimeout(function () {
                const folderDomId = 'folder-' + expandFolderId;
                const folderContent = document.getElementById(folderDomId);
                // Expand folder if it exists and is currently closed
                if (folderContent) {
                    if (folderContent.style.display === 'none' || folderContent.style.display === '') {
                        window.toggleFolder(folderDomId);
                    }
                }
                // Clean up URL parameter
                urlParams.delete('expand_folder');
                const newUrl = window.location.pathname + '?' + urlParams.toString();
                window.history.replaceState({}, '', newUrl);
            }, 300);
        }
    });

    // ============================================================
    // Global Functions (exposed via window object)
    // These functions are called from other modules or inline event handlers
    // ============================================================

    /**
     * Open the create dropdown under the sidebar + button.
     * The menu itself lives in modals.php and is driven by js/utils-export-create.js.
     */
    window.toggleCreateMenu = function () {
        closeSidebarMenu();

        var menu = document.getElementById('create-menu');
        var button = document.getElementById('sidebarCreateBtn');
        if (!menu || typeof window.openCreateMenu !== 'function') return;

        // A second click on the button closes the menu again.
        if (menu.classList.contains('show')) {
            window.closeCreateMenu();
            return;
        }

        window.openCreateMenu({ anchor: button });
    };

    /**
     * Close the sidebar menu dropdown
     */
    function closeSidebarMenu() {
        var menu = document.getElementById('sidebarMenu');
        if (menu) {
            menu.style.display = 'none';
        }
    }

    /**
     * Toggle the sidebar menu dropdown
     */
    window.toggleSidebarMenu = function (event) {
        if (event) event.stopPropagation();

        var menu = document.getElementById('sidebarMenu');
        if (!menu) return;

        var isVisible = menu.style.display !== 'none';

        if (isVisible) {
            menu.style.display = 'none';
        } else {
            // Close create menu if open
            var createMenu = document.querySelector('.create-menu');
            if (createMenu) {
                createMenu.style.display = 'none';
            }

            menu.style.display = 'block';

            // Close menu when clicking elsewhere
            setTimeout(function () {
                document.addEventListener('click', function closeSidebarMenuHandler(e) {
                    if (!menu.contains(e.target) && !e.target.closest('.sidebar-menu-btn')) {
                        menu.style.display = 'none';
                        document.removeEventListener('click', closeSidebarMenuHandler);
                    }
                });
            }, 10);
        }
    };

    /**
     * Create a new task list note via API
     * Redirects to the new note after successful creation
     */
    window.createTaskListNote = function () {
        var noteData = {
            folder_id: window.selectedFolderId || null,
            workspace: window.selectedWorkspace || (typeof getSelectedWorkspace === 'function' ? getSelectedWorkspace() : ''),
            type: 'tasklist'
        };

        if (typeof window.showNoteCreationLoading === 'function') {
            window.showNoteCreationLoading();
        }

        // Use RESTful API: POST /api/v1/notes
        fetch("/api/v1/notes", {
            method: "POST",
            headers: { "Content-Type": "application/json", 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(noteData)
        })
            .then(window.readApiJson)
            .then(function (data) {
                if (data.success && data.note) {
                    window.scrollTo(0, 0);
                    if (typeof window.navigateToCreatedNoteInInternalTab === 'function') {
                        window.navigateToCreatedNoteInInternalTab(
                            data.note.id,
                            data.note.heading,
                            data.note.workspace || window.selectedWorkspace || (typeof getSelectedWorkspace === 'function' ? getSelectedWorkspace() : ''),
                            data.note.folder_id || noteData.folder_id
                        );
                    } else {
                        var ws = encodeURIComponent(window.selectedWorkspace || (typeof getSelectedWorkspace === 'function' ? getSelectedWorkspace() : ''));
                        window.location.href = "index.php?workspace=" + ws + "&note=" + data.note.id + "&scroll=1";
                    }
                } else {
                    if (typeof window.hideNoteCreationLoading === 'function') {
                        window.hideNoteCreationLoading();
                    }
                    showNotificationPopup(window.apiErrorMessage(data, (window.t ? window.t('index.errors.create_task_list', null, 'Error creating task list') : 'Error creating task list')), 'error');
                }
            })
            .catch(function (error) {
                if (typeof window.hideNoteCreationLoading === 'function') {
                    window.hideNoteCreationLoading();
                }
                showNotificationPopup(window.apiErrorMessage(error, (window.t ? window.t('index.errors.create_task_list', null, 'Error creating task list') : 'Error creating task list')), 'error');
            });
    };

    /**
     * Create a new markdown note via API
     * Redirects to the new note after successful creation
     */
    window.createMarkdownNote = function () {
        var noteData = {
            folder_id: window.selectedFolderId || null,
            workspace: window.selectedWorkspace || (typeof getSelectedWorkspace === 'function' ? getSelectedWorkspace() : ''),
            type: 'markdown'
        };

        if (typeof window.showNoteCreationLoading === 'function') {
            window.showNoteCreationLoading();
        }

        // Use RESTful API: POST /api/v1/notes
        fetch("/api/v1/notes", {
            method: "POST",
            headers: { "Content-Type": "application/json", 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(noteData)
        })
            .then(window.readApiJson)
            .then(function (data) {
                if (data.success && data.note) {
                    window.scrollTo(0, 0);
                    if (typeof window.navigateToCreatedNoteInInternalTab === 'function') {
                        window.navigateToCreatedNoteInInternalTab(
                            data.note.id,
                            data.note.heading,
                            data.note.workspace || window.selectedWorkspace || (typeof getSelectedWorkspace === 'function' ? getSelectedWorkspace() : ''),
                            data.note.folder_id || noteData.folder_id
                        );
                    } else {
                        var ws = encodeURIComponent(window.selectedWorkspace || (typeof getSelectedWorkspace === 'function' ? getSelectedWorkspace() : ''));
                        window.location.href = "index.php?workspace=" + ws + "&note=" + data.note.id + "&scroll=1";
                    }
                } else {
                    if (typeof window.hideNoteCreationLoading === 'function') {
                        window.hideNoteCreationLoading();
                    }
                    showNotificationPopup(window.apiErrorMessage(data, (window.t ? window.t('index.errors.create_markdown_note', null, 'Error creating markdown note') : 'Error creating markdown note')), 'error');
                }
            })
            .catch(function (error) {
                if (typeof window.hideNoteCreationLoading === 'function') {
                    window.hideNoteCreationLoading();
                }
                showNotificationPopup(window.apiErrorMessage(error, (window.t ? window.t('index.errors.create_markdown_note', null, 'Error creating markdown note') : 'Error creating markdown note')), 'error');
            });
    };

    /**
     * Navigate to a different page while preserving workspace and note context
     * @param {string} page - The target page (e.g., 'settings.php', 'dashboard.php')
     */
    window.navigateToDisplayOrSettings = function (page, options) {
        var url = page;
        var params = [];
        var extraParams = options && options.extraParams ? options.extraParams : null;
        var hash = options && options.hash ? options.hash : '';

        if (window.selectedWorkspace) {
            params.push('workspace=' + encodeURIComponent(window.selectedWorkspace));
        }

        // Don't pass note parameter to profile.php
        if (page !== 'profile.php') {
            var activeContextAdded = false;
            if (window.tabManager && typeof window.tabManager.getActiveTabType === 'function') {
                var activeTabType = window.tabManager.getActiveTabType();
                if (activeTabType === 'note' && typeof window.tabManager.getActiveNoteId === 'function') {
                    var activeNoteId = window.tabManager.getActiveNoteId();
                    if (activeNoteId) {
                        params.push('note=' + encodeURIComponent(activeNoteId));
                        activeContextAdded = true;
                    }
                } else if (activeTabType === 'kanban' && typeof window.tabManager.getActiveKanbanFolderId === 'function') {
                    var activeFolderId = window.tabManager.getActiveKanbanFolderId();
                    if (activeFolderId) {
                        params.push('kanban=' + encodeURIComponent(activeFolderId));
                        activeContextAdded = true;
                    }
                }
            }

            if (!activeContextAdded) {
                var urlParams = new URLSearchParams(window.location.search);
                var noteId = urlParams.get('note');
                var kanbanFolderId = urlParams.get('kanban');
                if (noteId) {
                    params.push('note=' + encodeURIComponent(noteId));
                } else if (kanbanFolderId) {
                    params.push('kanban=' + encodeURIComponent(kanbanFolderId));
                }
            }
        }

        if (extraParams) {
            Object.keys(extraParams).forEach(function (key) {
                var value = extraParams[key];
                if (value !== undefined && value !== null && value !== '') {
                    params.push(encodeURIComponent(key) + '=' + encodeURIComponent(value));
                }
            });
        }

        if (params.length > 0) {
            url += '?' + params.join('&');
        }

        if (hash) {
            url += '#' + encodeURIComponent(hash);
        }

        window.location.href = url;
    };

    // ============================================================
    // Mobile Navigation Helpers
    // ============================================================

    function isReducedMotionPreferred() {
        return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    }

    /**
     * Keep .note-open in step with the column actually on screen.
     *
     * The class is otherwise only set/cleared programmatically, so swiping
     * between the list and the note by hand left it stale, and the icon rail
     * (hidden under .note-open by css/icon-sidebar-mobile.css) stayed hidden
     * after swiping back to the list.
     */
    function syncNoteOpenToScroll() {
        if (window.innerWidth > 800) return;
        // Hands off during a programmatic column change: flipping .note-open
        // mid-slide resizes the columns (icon rail) and makes the animation
        // stutter. The programmatic flows set the class themselves, at the
        // point of the transition where the resize is invisible.
        if (horizontalScrollPinTarget !== null) return;
        // On mobile css/index-mobile.css makes <body> itself the horizontal
        // scroller (position: fixed + overflow-x: auto), so the offset lives on
        // body.scrollLeft, not on document.scrollingElement.
        const left = getHorizontalScroll();
        // Past the halfway point the note pane is the one being read.
        document.body.classList.toggle('note-open', left > window.innerWidth / 2);
    }

    var noteOpenSyncFrame = null;
    function scheduleNoteOpenSync() {
        if (noteOpenSyncFrame) return;
        noteOpenSyncFrame = requestAnimationFrame(function () {
            noteOpenSyncFrame = null;
            syncNoteOpenToScroll();
        });
    }
    document.body.addEventListener('scroll', scheduleNoteOpenSync, { passive: true });
    window.addEventListener('scroll', scheduleNoteOpenSync, { passive: true });

    // On mobile <body> is the only horizontal scroller (css/index-mobile.css):
    // the document itself never scrolls, so it is neither read nor written.
    function getHorizontalScroll() {
        return document.body.scrollLeft;
    }

    function setHorizontalScroll(left) {
        document.body.scrollLeft = left;
    }

    // iOS and iPadOS WebKit, the only engine that knows -webkit-touch-callout
    var isIOSWebKit = !!(window.CSS && typeof CSS.supports === 'function'
        && CSS.supports('-webkit-touch-callout', 'none'));

    /**
     * Re-assert the final horizontal position for a while after an animation
     * ends. Toggling .note-open resizes the columns (the icon rail
     * appears/disappears, #left_col gains/loses its margin), and the browser
     * reacts to that layout change with its own scroll adjustment on <body>
     * that lands the view partway back on the note pane — sometimes well
     * after the animation is over. The pin is dropped as soon as the user
     * touches the screen so it never fights a real swipe.
     */
    var horizontalScrollPinTarget = null;
    var horizontalScrollPinCancel = null;

    /**
     * Pin the horizontal scroll to targetLeft. The pin target takes effect for
     * syncNoteOpenToScroll immediately; the corrective re-asserts only run once
     * startCorrecting() is called (right away for instant moves, at the end of
     * the animation otherwise), so they never fight the animation frames.
     */
    function pinHorizontalScroll(targetLeft, correctImmediately) {
        if (horizontalScrollPinCancel) horizontalScrollPinCancel();

        let active = true;
        let correcting = !!correctImmediately;
        let deadline = performance.now() + 700;

        function stop() {
            if (!active) return;
            active = false;
            horizontalScrollPinTarget = null;
            horizontalScrollPinCancel = null;
            window.removeEventListener('touchstart', stop);
            window.removeEventListener('wheel', stop);
        }

        horizontalScrollPinTarget = targetLeft;
        horizontalScrollPinCancel = stop;
        window.addEventListener('touchstart', stop, { passive: true });
        window.addEventListener('wheel', stop, { passive: true });

        function tick(now) {
            if (!active) return;
            if (now >= deadline) { stop(); return; }
            if (correcting) {
                const current = getHorizontalScroll();
                const max = Math.max(0, document.body.scrollWidth - window.innerWidth);
                const target = Math.max(0, Math.min(targetLeft, max));
                if (Math.abs(current - target) > 1) {
                    setHorizontalScroll(target);
                }
            }
            requestAnimationFrame(tick);
        }

        requestAnimationFrame(tick);

        return {
            stop: stop,
            startCorrecting: function () {
                if (!active) return;
                correcting = true;
                deadline = performance.now() + 700;
            }
        };
    }

    /**
     * iOS and iPadOS (issue #1692): the column change is one request to
     * WebKit's own scroll, smooth or instant, with no frame-by-frame writes
     * and no pin afterwards. There <body> is backed by a native scroll view in
     * another process, and after the animated slide to a note every tap was
     * lost until a rotation rebuilt the page's layers: the dozens of
     * programmatic scrolls in a row are the suspect. .note-open still waits
     * for the end of the slide, on scrollend or a timer where it is missing.
     */
    function scrollHorizontallyNatively(targetLeft, smooth, onDone) {
        if (horizontalScrollPinCancel) horizontalScrollPinCancel();

        let active = true;
        let timer = null;

        function stop() {
            if (!active) return false;
            active = false;
            clearTimeout(timer);
            document.body.removeEventListener('scrollend', finish);
            window.removeEventListener('touchstart', release);
            horizontalScrollPinTarget = null;
            horizontalScrollPinCancel = null;
            return true;
        }

        function finish() {
            if (stop() && onDone) onDone();
        }

        // A finger on the screen takes over: .note-open then follows the
        // column the swipe ends on.
        function release() {
            if (stop()) scheduleNoteOpenSync();
        }

        // Keeps syncNoteOpenToScroll hands off until the slide is over
        horizontalScrollPinTarget = targetLeft;
        horizontalScrollPinCancel = stop;
        document.body.addEventListener('scrollend', finish);
        window.addEventListener('touchstart', release, { passive: true });
        // scrollend never comes when there is nothing to scroll
        timer = setTimeout(finish, smooth && Math.abs(getHorizontalScroll() - targetLeft) > 1 ? 700 : 0);

        document.body.scrollTo({ left: targetLeft, behavior: smooth ? 'smooth' : 'auto' });
    }

    function animateHorizontalScroll(targetLeft, durationMs, onDone) {
        // The requested target may exceed the real range (e.g. one full
        // viewport width while the icon rail layout leaves less to scroll).
        function clampedTarget() {
            const max = Math.max(0, document.body.scrollWidth - window.innerWidth);
            return Math.max(0, Math.min(targetLeft, max));
        }

        if (isIOSWebKit) {
            scrollHorizontallyNatively(clampedTarget(), durationMs > 0, onDone);
            return;
        }

        const startLeft = getHorizontalScroll();

        if (durationMs <= 0 || clampedTarget() === startLeft) {
            setHorizontalScroll(clampedTarget());
            pinHorizontalScroll(targetLeft, true);
            if (onDone) onDone();
            return;
        }

        // Pin the target right away so syncNoteOpenToScroll judges by where we
        // are going, not by the browser's mid-transition adjustments.
        const pin = pinHorizontalScroll(targetLeft, false);
        const startTime = performance.now();
        let lastEased = 0;

        function step(now) {
            const progress = Math.min(1, (now - startTime) / durationMs);
            const eased = 1 - Math.pow(1 - progress, 3);

            // Re-anchor on the live position each frame instead of easing from
            // a fixed start: toggling .note-open mid-scroll resizes the columns
            // (icon rail) and triggers the browser's own scroll adjustment, and
            // absolute values would visibly stall and restart fighting it.
            const current = getHorizontalScroll();
            const remaining = 1 - lastEased;
            const share = remaining > 0 ? (eased - lastEased) / remaining : 1;
            lastEased = eased;
            const next = progress >= 1
                ? clampedTarget()
                : current + (clampedTarget() - current) * share;
            setHorizontalScroll(next);

            if (progress < 1) {
                requestAnimationFrame(step);
            } else {
                pin.startCorrecting();
                if (onDone) onDone();
            }
        }

        requestAnimationFrame(step);
    }

    /**
     * Scroll to the right column (note editor area)
     * On mobile: uses horizontal scroll
     * On desktop: uses scrollIntoView
     */
    // Mobile slide to the note in progress, and what waits for its end. A
    // note tapped in the list slides at once while it loads
    // (js/note-loader.js); one arriving mid-slide is swapped in after the
    // last frame, since laying it out during the slide made it jerk.
    let mobileNoteSlideRunning = false;
    let mobileNoteSlideWaiters = [];

    function flushMobileNoteSlideWaiters() {
        mobileNoteSlideRunning = false;
        const waiters = mobileNoteSlideWaiters;
        mobileNoteSlideWaiters = [];
        waiters.forEach(function (fn) {
            try { fn(); } catch (e) { console.error('[Poznote] After note slide:', e); }
        });
    }

    window.poznoteIsMobileNoteSlideRunning = function () {
        return mobileNoteSlideRunning;
    };

    window.poznoteWhenMobileNoteSlideDone = function (fn) {
        if (!mobileNoteSlideRunning) {
            fn();
            return;
        }
        mobileNoteSlideWaiters.push(fn);
    };

    window.scrollToRightColumn = function () {
        if (window.innerWidth <= 800) {
            const scrollAmount = window.innerWidth;
            const duration = isReducedMotionPreferred() ? 0 : 260;
            mobileNoteSlideRunning = true;
            // .note-open is applied only once the slide is over: it hides the
            // icon rail and resizes the columns, which is invisible while the
            // note fills the viewport but reads as a jerky extra animation if
            // it happens at tap time or mid-slide.
            animateHorizontalScroll(scrollAmount, duration, function () {
                document.body.classList.add('note-open');
                flushMobileNoteSlideWaiters();
            });
        } else {
            const rightCol = document.getElementById('right_col');
            if (rightCol) {
                rightCol.scrollIntoView({
                    behavior: 'smooth',
                    block: 'start',
                    inline: 'start'
                });
            }
        }
    };

    /**
     * Scroll to the left column (note list / sidebar)
     * On mobile: uses horizontal scroll
     * On desktop: uses scrollIntoView
     */
    window.scrollToLeftColumn = function () {
        // Check for unsaved changes before navigating away
        if (typeof hasUnsavedChanges === 'function' && typeof window.noteid !== 'undefined') {
            if (hasUnsavedChanges(window.noteid)) {
                // Get translation function or use default message
                const message = typeof tr === 'function'
                    ? tr('autosave.unsaved_changes_warning', {}, '⚠️ You have unsaved changes. Are you sure you want to leave?')
                    : '⚠️ You have unsaved changes. Are you sure you want to leave?';

                const title = typeof tr === 'function'
                    ? tr('autosave.unsaved_changes_title', {}, 'Unsaved Changes')
                    : 'Unsaved Changes';

                // Use styled modal instead of native confirm
                if (window.modalAlert && typeof window.modalAlert.confirm === 'function') {
                    window.modalAlert.confirm(message, title).then(function (isConfirmed) {
                        if (!isConfirmed) {
                            // User cancelled, don't navigate. Back may have
                            // already used the note's history entry: put it
                            // back for the next press (js/note-back.js).
                            if (window.PoznoteNoteBack) window.PoznoteNoteBack.ensure();
                            return;
                        }

                        // User confirmed, try to save before leaving
                        if (typeof emergencySave === 'function') {
                            try {
                                emergencySave(window.noteid);
                            } catch (err) {
                                console.error('[Poznote] Emergency save failed:', err);
                            }
                        }

                        // Now perform the navigation
                        performScroll();
                    });
                } else {
                    // Fallback to native confirm if modal system not available
                    if (!confirm(message)) {
                        if (window.PoznoteNoteBack) window.PoznoteNoteBack.ensure();
                        return; // User cancelled, don't navigate
                    }

                    // User confirmed, try to save before leaving
                    if (typeof emergencySave === 'function') {
                        try {
                            emergencySave(window.noteid);
                        } catch (err) {
                            console.error('[Poznote] Emergency save failed:', err);
                        }
                    }

                    performScroll();
                }
                return; // Exit early since we'll call performScroll() in callback
            }
        }

        // No unsaved changes, perform scroll immediately
        performScroll();
    };

    /**
     * Helper function to perform the actual scroll action
     */
    function performScroll() {
        if (window.innerWidth <= 800) {
            // Back to the list: drop .note-open so the icon rail comes back
            // (css/icon-sidebar-mobile.css hides it while a note is showing).
            document.body.classList.remove('note-open');
            const duration = isReducedMotionPreferred() ? 0 : 260;
            animateHorizontalScroll(0, duration);
        } else {
            const leftCol = document.getElementById('left_col');
            if (leftCol) {
                leftCol.scrollIntoView({
                    behavior: 'smooth',
                    block: 'start',
                    inline: 'start'
                });
            }
        }
    }

    /**
     * Mobile, page load: the list shows first, the note behind it. Nothing
     * slides to the note on its own, a note named in the URL included (it
     * stayed in the URL after going back to the list, so a reload or a tab
     * Chrome restored after Android killed it slid to the note). Only
     * scroll=1 slides: a link from one note to another that reloads the
     * page (js/note-reference.js), and the paths that open a note just
     * created (note creation fallback, share target).
     */
    function checkAndScrollToNote() {
        const isMobile = window.innerWidth <= 800;
        if (isMobile) {
            const urlParams = new URLSearchParams(window.location.search);
            const hasScrollFlag = urlParams.has('scroll') && urlParams.get('scroll') === '1';

            const renderedCard = document.querySelector('#right_col .notecard');
            const hasRenderedNote = !!renderedCard;

            // The list is what a phone shows first: the note behind it must
            // be found there, marked as the open one, its folders opened and
            // its row scrolled into the tree's view (a note deep in a folder,
            // or below the fold, was invisible). Also when scroll=1 slides to
            // the note, so going back to the list finds it. Quiet: the
            // folders are only shown open, not saved as open (the user did
            // not ask), and the tree jumps rather than glides on load.
            const renderedNoteId = renderedCard ? String(renderedCard.id || '').replace(/^note/, '') : '';
            if (/^\d+$/.test(renderedNoteId) && typeof window.poznoteRequestTreeReveal === 'function') {
                window.poznoteRequestTreeReveal('note', renderedNoteId, { quiet: true });
            }

            if (hasScrollFlag) {
                requestAnimationFrame(function () {
                    if (!hasRenderedNote) {
                        // nothing to show: stay on the list
                    } else if (typeof window.scrollToRightColumn === 'function') {
                        window.scrollToRightColumn();
                    } else if (typeof scrollToRightColumn === 'function') {
                        scrollToRightColumn();
                    }
                    if (hasScrollFlag) {
                        urlParams.delete('scroll');
                        const newUrl = window.location.pathname + '?' + urlParams.toString();
                        window.history.replaceState({}, '', newUrl);
                    }
                });
            }
        }
    }

    /**
     * Mark that we should scroll to note on next page load (mobile only)
     * @param {Event} event - Click event
     */
    function handleNoteClick(event) {
        const isMobile = window.innerWidth <= 800;
        if (isMobile) {
            sessionStorage.setItem('shouldScrollToNote', 'true');
        }
    }

    /**
     * Initialize click handlers for note-related elements
     * Attaches handleNoteClick to all elements that load a note
     */
    window.initializeNoteClickHandlers = function () {
        const noteElements = document.querySelectorAll('a[href*="note="], .links_arbo_left, .note-title, .note-link');
        noteElements.forEach(function (element) {
            element.addEventListener('click', handleNoteClick);
        });
    };

})();
