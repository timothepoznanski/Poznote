/**
 * Outline Panel
 *
 * Extracts headings from Markdown notes (their source, or the rendered
 * headings of a page that only shows a note, such as a public share) and
 * displays them in a navigable table of contents sidebar on the right.
 */

let isResizingOutline = false;
let currentNoteId = null;
let currentOutlineSignature = null;
let currentOutlineHeadings = null;
// Last extraction from a markdown note, see extractHeadings()
let markdownOutlineCache = null;
let hasInitializedOutlinePanel = false;
// A toggle whose title was given a heading's size counts as a heading here:
// it is shown as one and it is what a reader of the note looks for. Its level
// is a class, not a tag name (css/components/toggle-block.css), so it is read
// with outlineHeadingLevel() rather than from the tag.
const TOGGLE_HEADING_SELECTOR = [1, 2, 3, 4, 5, 6]
    .map(function (level) { return '.toggle-block > summary.toggle-h' + level; })
    .join(', ');
const HEADING_SELECTOR = 'h1, h2, h3, h4, h5, h6, ' + TOGGLE_HEADING_SELECTOR;
// What a toggle title looks like in the source of a Markdown note
const TOGGLE_HEADING_LINE = /^\s*<summary\b[^>]*\bclass\s*=\s*"[^"]*\btoggle-h([1-6])\b[^"]*"[^>]*>([\s\S]*?)<\/summary>\s*$/i;

// A heading of another note shown in this one (discussion 1853,
// js/note-embed.js) is not one of this note's sections
function isNoteOwnHeading(element) {
    return !(element && element.closest && element.closest('.note-embed'));
}

function outlineHeadingLevel(element) {
    if (/^H[1-6]$/.test(element.tagName)) return parseInt(element.tagName.substring(1), 10);
    var match = /\btoggle-h([1-6])\b/.exec(element.className || '');
    return match ? Number(match[1]) : 0;
}
const OUTLINE_PAGE_SCROLL_TOP_OFFSET = 100;
const OUTLINE_SPLIT_PANE_SCROLL_TOP_OFFSET = 20;

function isPublicOutlinePage() {
    return !!(window.isPublicNotePage || document.querySelector('.public-note-page .public-note .content'));
}

function getCurrentOutlineNoteElement() {
    if (isPublicOutlinePage()) {
        return document.querySelector('.public-note .content');
    }

    return document.querySelector('.notecard:not([style*="display: none"]) .noteentry');
}

function getPublicOutlineNoteType() {
    const configElement = document.getElementById('public-note-config');
    if (!configElement) return '';

    try {
        const config = JSON.parse(configElement.textContent || '{}');
        return String(config.noteType || '').toLowerCase();
    } catch (_error) {
        return '';
    }
}

function getOutlineNoteType(noteElement) {
    if (noteElement && noteElement.getAttribute) {
        const noteType = noteElement.getAttribute('data-note-type');
        if (noteType) return String(noteType).toLowerCase();
    }

    return isPublicOutlinePage() ? getPublicOutlineNoteType() : '';
}

function isOutlineDisabledForNote(noteElement) {
    return getOutlineNoteType(noteElement) === 'tasklist';
}

function closeOutlineForDisabledNote() {
    document.body.classList.remove('outline-mobile-open');
    setDesktopOutlineCollapsedState(true);
}

function updateOutlineToggleAvailability(noteElement) {
    const isDisabled = isOutlineDisabledForNote(noteElement);
    const toggleBtn = document.getElementById('toggleOutlineBtn');

    document.body.classList.toggle('outline-disabled', isDisabled);

    if (toggleBtn) {
        const enabledTitle = typeof window.t === 'function'
            ? window.t('common.outline.toggle_panel', null, 'Toggle outline panel')
            : 'Toggle outline panel';
        const disabledTitle = typeof window.t === 'function'
            ? window.t('common.outline.unavailable_tasklist', null, 'Outline is not available for task lists')
            : 'Outline is not available for task lists';

        toggleBtn.disabled = isDisabled;
        toggleBtn.setAttribute('aria-disabled', isDisabled ? 'true' : 'false');
        toggleBtn.title = isDisabled ? disabledTitle : enabledTitle;
        toggleBtn.setAttribute('aria-label', isDisabled ? disabledTitle : enabledTitle);
    }

    if (isDisabled) {
        closeOutlineForDisabledNote();
    }

    return isDisabled;
}

function getOutlineScrollContainer() {
    if (isPublicOutlinePage()) {
        const publicMain = document.getElementById('publicNoteMain');

        if (isScrollableOutlineContainer(publicMain)) {
            return publicMain;
        }

        return getDocumentScrollContainer();
    }

    return document.getElementById('right_col');
}

function getDocumentScrollContainer() {
    return document.scrollingElement || document.documentElement || document.body;
}

function isDocumentScrollContainer(scrollContainer) {
    const documentScrollContainer = getDocumentScrollContainer();
    return scrollContainer === documentScrollContainer ||
        scrollContainer === document.documentElement ||
        scrollContainer === document.body;
}

function isScrollableOutlineContainer(element) {
    if (!element) return false;

    const style = window.getComputedStyle(element);
    const overflowY = style.overflowY;
    const allowsVerticalScroll = overflowY === 'auto' || overflowY === 'scroll' || overflowY === 'overlay';

    return allowsVerticalScroll && element.scrollHeight > element.clientHeight + 1;
}

function getOutlineObservationRoot() {
    if (isPublicOutlinePage()) {
        return document.querySelector('.public-note .content');
    }

    return document.getElementById('right_col');
}

function getOutlineInteractionRoot(target) {
    if (isPublicOutlinePage()) {
        return !!target.closest('#publicNoteMain, .public-note');
    }

    return !!target.closest('#right_col');
}

function getMarkdownEditorContent(markdownEditor) {
    if (!markdownEditor) return '';

    const cmApi = window.PoznoteMarkdownCodeMirror;
    if (cmApi && typeof cmApi.isCodeMirrorEditor === 'function' && cmApi.isCodeMirrorEditor(markdownEditor)) {
        return typeof cmApi.getValue === 'function' ? cmApi.getValue(markdownEditor) : '';
    }

    return markdownEditor.getAttribute('data-codemirror-value') || markdownEditor.textContent || '';
}

// A heading written in the source of a Markdown note: a # line, with the
// up-to-three-spaces indentation CommonMark allows, or a toggle title written
// as raw HTML with the class that shows it at a heading's size. Returns its
// level and the text the outline shows, with the inline formatting taken off.
function markdownHeadingFromLine(line) {
    const source = (line === undefined || line === null) ? '' : String(line);
    const toggleMatch = source.match(TOGGLE_HEADING_LINE);
    const match = toggleMatch || source.match(/^ {0,3}(#{1,6})\s+(.+)$/);
    if (!match) return null;

    const level = toggleMatch ? Number(match[1]) : match[1].length;
    const text = plainMarkdownHeadingText(match[2]);

    return text ? { level: level, text: text } : null;
}

// The text a heading's source shows once rendered, the textContent of the
// heading in the preview: the outline matches preview headings by it, the
// section links (#1758) slug it, and the public page slugs the rendered text.
// Underline, colours and highlights are inline HTML in a Markdown note (the
// 7.0 conversion writes <u> and <span style>), and the converter escapes the
// punctuation Markdown would read (\[, \*, \$), so all of it comes off here.
const MD_ESCAPE_PLACEHOLDER_BASE = 0xE000;
const MD_CODE_PLACEHOLDER_BASE = 0xE100;

function plainMarkdownHeadingText(source) {
    // A code span is literal (`<u>` shows its tag, `\*` its backslash), so its
    // content is set aside first and put back at the end.
    const codeSpans = [];
    const withoutCode = String(source || '').replace(/`([^`]+)`/g, (_m, code) => {
        codeSpans.push(code);
        return String.fromCharCode(MD_CODE_PLACEHOLDER_BASE + codeSpans.length - 1);
    });

    // An escaped character is text: hidden from the formatting passes below,
    // so \*not italic\* keeps its asterisks, then given back without its \.
    const protectedText = withoutCode
        .replace(/\\([!-\/:-@\[-`{-~])/g, (_m, ch) => String.fromCharCode(MD_ESCAPE_PLACEHOLDER_BASE + ch.charCodeAt(0)));

    const text = protectedText
        .replace(/<[^>]*>/g, '')                   // inline HTML: <u>, <span style>, <mark>…
        .replace(/==(.+?)==/g, '$1')               // highlight ==text==
        .replace(/\*\*(.+?)\*\*/g, '$1')          // bold **text**
        .replace(/__(.+?)__/g, '$1')               // bold __text__
        .replace(/\*(.+?)\*/g, '$1')               // italic *text*
        .replace(/_(.+?)_/g, '$1')                 // italic _text_
        .replace(/~~(.+?)~~/g, '$1')               // strikethrough ~~text~~
        .replace(/\[((?!\])[^\[\]]*(?:\[[^\[\]]*\](?!\()[^\[\]]*)*)\]\((?:[^\s()]|\([^\s()]*\)|\s+"[^"]*")*\)/g, '$1') // links [text](url), brackets in text and parentheses in url balanced
        .replace(/[\uE021-\uE07E]/g, (ch) => String.fromCharCode(ch.charCodeAt(0) - MD_ESCAPE_PLACEHOLDER_BASE));

    return text
        .replace(/[\uE100-\uEFFF]/g, (ch) => codeSpans[ch.charCodeAt(0) - MD_CODE_PLACEHOLDER_BASE] || '')
        .trim();
}

function isMarkdownFence(line) {
    return /^\s*```/.test(line);
}

function getMarkdownSourceOffsetForLine(markdownContent, lineNumber) {
    const lines = String(markdownContent || '').split('\n');
    const targetLine = Math.max(0, Math.min(lineNumber, Math.max(lines.length - 1, 0)));
    let sourceOffset = 0;

    for (let i = 0; i < targetLine; i++) {
        sourceOffset += lines[i].length + 1;
    }

    return sourceOffset;
}

function getMarkdownEditorPlaceholderSource(node) {
    if (!node || node.nodeType !== Node.ELEMENT_NODE || !node.classList || !node.classList.contains('markdown-excalidraw-placeholder')) {
        return null;
    }

    return node.getAttribute('data-markdown-source') || node.textContent || '';
}

function findMarkdownEditorDomPositionForSourceOffset(editor, sourceOffset) {
    if (!editor) return null;

    const targetOffset = Math.max(0, sourceOffset || 0);
    let traversed = 0;

    function walk(node) {
        if (!node) return null;

        if (node.nodeType === Node.TEXT_NODE) {
            const text = node.textContent || '';
            const nextTraversed = traversed + text.length;
            if (targetOffset <= nextTraversed) {
                return {
                    node: node,
                    offset: Math.max(0, Math.min(targetOffset - traversed, text.length))
                };
            }
            traversed = nextTraversed;
            return null;
        }

        if (node.nodeType !== Node.ELEMENT_NODE) {
            return null;
        }

        const placeholderSource = getMarkdownEditorPlaceholderSource(node);
        if (placeholderSource !== null) {
            const nextTraversed = traversed + placeholderSource.length;
            if (targetOffset <= nextTraversed) {
                const parent = node.parentNode || editor;
                const childIndex = Array.prototype.indexOf.call(parent.childNodes, node);
                return {
                    node: parent,
                    offset: targetOffset <= traversed ? childIndex : childIndex + 1
                };
            }
            traversed = nextTraversed;
            return null;
        }

        if (node.tagName === 'BR') {
            const nextTraversed = traversed + 1;
            if (targetOffset <= nextTraversed) {
                const parent = node.parentNode || editor;
                const childIndex = Array.prototype.indexOf.call(parent.childNodes, node);
                return {
                    node: parent,
                    offset: targetOffset <= traversed ? childIndex : childIndex + 1
                };
            }
            traversed = nextTraversed;
            return null;
        }

        for (let child = node.firstChild; child; child = child.nextSibling) {
            const match = walk(child);
            if (match) return match;
        }

        return null;
    }

    return walk(editor) || {
        node: editor,
        offset: editor.childNodes.length
    };
}

function getMarkdownEditorSourceOffsetRect(editor, sourceOffset) {
    if (window.PoznoteMarkdownCodeMirror &&
        typeof window.PoznoteMarkdownCodeMirror.isCodeMirrorEditor === 'function' &&
        window.PoznoteMarkdownCodeMirror.isCodeMirrorEditor(editor) &&
        typeof window.PoznoteMarkdownCodeMirror.getCoordsAtPos === 'function') {
        return window.PoznoteMarkdownCodeMirror.getCoordsAtPos(editor, sourceOffset);
    }

    const startPosition = findMarkdownEditorDomPositionForSourceOffset(editor, sourceOffset);
    if (!startPosition) return null;

    const range = document.createRange();
    range.setStart(startPosition.node, startPosition.offset);

    const endPosition = findMarkdownEditorDomPositionForSourceOffset(editor, sourceOffset + 1);
    if (endPosition) {
        try {
            range.setEnd(endPosition.node, endPosition.offset);
        } catch (_error) {
            range.collapse(true);
        }
    } else {
        range.collapse(true);
    }

    const rects = range.getClientRects();
    for (let i = 0; i < rects.length; i++) {
        if (rects[i].width > 0 || rects[i].height > 0) {
            const rect = rects[i];
            if (range.detach) range.detach();
            return rect;
        }
    }

    const rect = range.getBoundingClientRect();
    if (range.detach) range.detach();

    return (rect && (rect.top || rect.bottom || rect.height)) ? rect : null;
}

function scrollMarkdownEditorLineToTop(markdownEditor, lineNumber, scrollContainer, topOffset) {
    if (!markdownEditor || !scrollContainer) return false;

    const safeTopOffset = typeof topOffset === 'number' ? topOffset : OUTLINE_PAGE_SCROLL_TOP_OFFSET;

    const markdownContent = getMarkdownEditorContent(markdownEditor);
    const sourceOffset = getMarkdownSourceOffsetForLine(markdownContent, lineNumber);

    // For CodeMirror editors: revealPos works even when the line is off-screen
    // (not drawn yet), and keeps the line in place while images and diagrams
    // above it finish drawing. The offset keeps it clear of the sticky toolbar.
    const cmApi = window.PoznoteMarkdownCodeMirror;
    if (cmApi && typeof cmApi.isCodeMirrorEditor === 'function' && cmApi.isCodeMirrorEditor(markdownEditor)
        && typeof cmApi.revealPos === 'function') {
        cmApi.revealPos(markdownEditor, sourceOffset, 'start', { yMargin: safeTopOffset });
        return true;
    }

    const targetRect = getMarkdownEditorSourceOffsetRect(markdownEditor, sourceOffset);
    const containerRect = scrollContainer.getBoundingClientRect();

    if (targetRect && containerRect) {
        const targetScrollTop = scrollContainer.scrollTop + targetRect.top - containerRect.top - safeTopOffset;
        scrollContainer.scrollTo({
            top: Math.max(0, targetScrollTop),
            behavior: 'instant'
        });
        return true;
    }

    const lineHeight = parseFloat(getComputedStyle(markdownEditor).lineHeight) || 20;
    const targetLinePosition = lineNumber * lineHeight;
    let fallbackScrollTop = targetLinePosition - safeTopOffset;

    if (scrollContainer !== markdownEditor) {
        const editorRect = markdownEditor.getBoundingClientRect();
        const editorOffsetInContainer = editorRect.top - containerRect.top + scrollContainer.scrollTop;
        fallbackScrollTop = editorOffsetInContainer + targetLinePosition - safeTopOffset;
    }

    scrollContainer.scrollTo({
        top: Math.max(0, fallbackScrollTop),
        behavior: 'instant'
    });
    return true;
}

function setDesktopOutlineCollapsedState(isCollapsed) {
    document.documentElement.classList.toggle('outline-collapsed', isCollapsed);
    document.body.classList.toggle('outline-collapsed', isCollapsed);
}

function setOutlineNoNoteState(hasNoNote) {
    document.documentElement.classList.toggle('outline-no-note', hasNoNote);
}

/**
 * Initialize the outline panel
 */
function initOutlinePanel() {
    if (hasInitializedOutlinePanel) {
        return;
    }

    const outlineResizeHandle = document.getElementById('outlineResizeHandle');
    const outlinePanel = document.getElementById('outline-panel');

    if (!outlineResizeHandle || !outlinePanel) {
        return; // Elements not found
    }

    hasInitializedOutlinePanel = true;

    // Load saved width from localStorage
    const savedWidth = localStorage.getItem('outlineWidth');
    if (savedWidth && parseInt(savedWidth) >= 200 && parseInt(savedWidth) <= 500) {
        document.documentElement.style.setProperty('--outline-width', savedWidth + 'px');
        outlinePanel.style.width = savedWidth + 'px';
    }

    // Load saved collapsed state from localStorage
    const isMobile = window.innerWidth <= 800;

    if (isMobile) {
        // On mobile, collapsed by default, can be opened with swipe
        const isOpen = localStorage.getItem('outlineMobileOpen') === 'true';
        if (isOpen) {
            document.body.classList.add('outline-mobile-open');
        }
    } else {
        // On desktop, keep the outline hidden until the user explicitly opens it.
        const storedCollapsed = localStorage.getItem('outlineCollapsed');
        const isCollapsed = storedCollapsed === null ? true : storedCollapsed === 'true';
        setDesktopOutlineCollapsedState(isCollapsed);
    }

    // Initialize toggle button
    initToggleOutline();

    // Initialize resize functionality
    outlineResizeHandle.addEventListener('mousedown', startResizingOutline);
    document.addEventListener('mousemove', handleResizeOutline);
    document.addEventListener('mouseup', stopResizingOutline);

    // Prevent text selection during resize
    outlineResizeHandle.addEventListener('selectstart', function(e) {
        e.preventDefault();
    });

    // Listen for note changes to update outline
    observeNoteChanges();

    // Re-apply translations once loaded
    document.addEventListener('poznote:i18n:loaded', function() {
        if (typeof window.applyI18nToDom === 'function') {
            window.applyI18nToDom(outlinePanel);
        }
        // Force a re-render to ensure the empty state matches the current language
        refreshOutline();
    });
}

/**
 * Start resizing outline panel
 */
function startResizingOutline(e) {
    // Don't start resizing if clicking on the toggle button
    if (e.target.closest('.toggle-outline-btn')) {
        return;
    }

    e.preventDefault();
    isResizingOutline = true;
    document.body.style.cursor = 'col-resize';
    document.body.style.userSelect = 'none';
}

/**
 * Handle outline panel resize
 */
function handleResizeOutline(e) {
    if (!isResizingOutline) return;

    e.preventDefault();
    const outlinePanel = document.getElementById('outline-panel');
    const minWidth = 200;
    const maxWidth = 500;

    // Calculate from the outline's own right edge so a docked AI panel to
    // its right does not get included in the width.
    const rightEdge = outlinePanel ? outlinePanel.getBoundingClientRect().right : window.innerWidth;
    const newWidth = Math.min(Math.max(rightEdge - e.clientX, minWidth), maxWidth);

    // Update CSS variable and element width
    document.documentElement.style.setProperty('--outline-width', newWidth + 'px');
    if (outlinePanel) {
        outlinePanel.style.width = newWidth + 'px';
    }
}

/**
 * Stop resizing outline panel
 */
function stopResizingOutline() {
    if (!isResizingOutline) return;

    isResizingOutline = false;
    document.body.style.cursor = '';
    document.body.style.userSelect = '';

    // Save the new width to localStorage
    const outlinePanel = document.getElementById('outline-panel');
    if (outlinePanel) {
        const currentWidth = outlinePanel.offsetWidth;
        localStorage.setItem('outlineWidth', currentWidth);
    }
}

/**
 * Initialize toggle outline button
 */
function initToggleOutline() {
    const toggleBtn = document.getElementById('toggleOutlineBtn');
    const closeButtons = document.querySelectorAll('.outline-close-btn');

    function bindOutlineToggleButton(button) {
        if (!button) return;

        button.addEventListener('click', function(e) {
            e.stopPropagation();
            toggleOutline();
        });

        button.addEventListener('keydown', function(e) {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                toggleOutline();
            }
        });
    }

    bindOutlineToggleButton(toggleBtn);
    closeButtons.forEach(bindOutlineToggleButton);
}

/**
 * Toggle outline panel visibility
 */
function toggleOutline() {
    // Prevent opening outline in Kanban view
    if (window._isKanbanViewActive) {
        return;
    }

    // Nothing to outline: the panel is hidden, do not flip the stored choice
    if (!getCurrentOutlineNoteElement()) {
        return;
    }

    if (isOutlineDisabledForNote(getCurrentOutlineNoteElement())) {
        closeOutlineForDisabledNote();
        updateOutlineToggleAvailability(getCurrentOutlineNoteElement());
        return;
    }

    const isMobile = window.innerWidth <= 800;

    if (isMobile) {
        // On mobile, use overlay mode
        const isOpen = document.body.classList.toggle('outline-mobile-open');
        localStorage.setItem('outlineMobileOpen', isOpen);
    } else {
        // On desktop, use collapse mode
        const isCollapsed = !document.body.classList.contains('outline-collapsed');
        setDesktopOutlineCollapsedState(isCollapsed);
        localStorage.setItem('outlineCollapsed', isCollapsed);
    }

    // Remove focus from the toggle button after click
    const toggleBtn = document.getElementById('toggleOutlineBtn');
    if (toggleBtn) {
        toggleBtn.blur();
    }
}

function slugifyHeadingText(text) {
    return (text || '').toLowerCase().replace(/[^a-z0-9]+/g, '-');
}

// Section links (discussion 1758): what goes in the hash of a link to one
// section of a note. A heading is addressed by its text, never by the id its
// element happens to carry: a rendered heading's id holds its position in the
// note (heading-3-setup), so inserting a heading above renames the ones below
// it, and the Markdown source has no ids at all, being text.
// Accents are folded, so the hash reads as the heading does. The prefix the
// hash carries belongs to js/note-section-link.js, which builds the address.
const SECTION_SLUG_MAX_LENGTH = 80;

function poznoteSectionSlug(text) {
    let plain = String(text || '');
    try {
        plain = plain.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    } catch (_error) {
        // An engine without NFD: the non-alphanumeric pass below still gives
        // a usable slug, just without the accented letters.
    }
    return plain
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, SECTION_SLUG_MAX_LENGTH)
        .replace(/-+$/, '');
}

// Two headings of the same name are told apart by their rank, as the second
// one onwards carries -2, -3 (the shape GitHub gives repeated headings).
function assignSectionSlugs(headings) {
    const seen = new Map();

    (headings || []).forEach(function (heading) {
        const base = poznoteSectionSlug(heading.text);
        if (!base) {
            heading.sectionSlug = '';
            return;
        }
        const count = (seen.get(base) || 0) + 1;
        seen.set(base, count);
        heading.sectionSlug = count === 1 ? base : base + '-' + count;
    });

    return headings;
}

// The headings of the note on screen, each with the slug a link to it uses.
function poznoteNoteSections(noteElement) {
    return assignSectionSlugs(extractHeadings(noteElement || getCurrentOutlineNoteElement()));
}

function getHeadingTextContent(heading) {
    if (!heading) return '';
    return (heading.textContent || '').trim();
}

function ensureHeadingId(heading, prefix) {
    if (!heading) return '';

    if (!heading.id) {
        var headingText = getHeadingTextContent(heading);
        if (!headingText) return '';
        heading.id = (prefix || 'heading') + '-' + slugifyHeadingText(headingText);
    }

    return heading.id;
}

/**
 * Extract headings from a note element
 */
function sameElementList(a, b) {
    if (a.length !== b.length) return false;
    for (let i = 0; i < a.length; i++) {
        if (a[i] !== b[i]) return false;
    }
    return true;
}

function extractHeadings(noteElement) {
    if (!noteElement) return [];

    // Check if this is a markdown note
    const markdownEditor = noteElement.querySelector('.markdown-editor');
    const markdownPreview = noteElement.querySelector('.markdown-preview');
    const isSplitMode = noteElement.classList.contains('markdown-split-mode');
    const markdownContent = markdownEditor ? getMarkdownEditorContent(markdownEditor) : '';

    let previewHeadingElements = [];
    let hasVisiblePreview = false;
    if (markdownContent && markdownPreview) {
        hasVisiblePreview = markdownPreview.offsetParent !== null;
        previewHeadingElements = Array.from(markdownPreview.querySelectorAll(HEADING_SELECTOR)).filter(isNoteOwnHeading);
    }

    // One edit refreshes the outline several times (typing, then the preview
    // update and the DOM change it causes). While the markdown source, its
    // preview headings and the mode are the same, the previous extraction
    // still holds, and on a long note it costs tens of ms.
    const cache = markdownOutlineCache;
    if (markdownContent && cache && cache.noteElement === noteElement && cache.source === markdownContent &&
        cache.isSplitMode === isSplitMode && cache.hasVisiblePreview === hasVisiblePreview &&
        sameElementList(cache.previewHeadingElements, previewHeadingElements)) {
        return cache.headings;
    }
    markdownOutlineCache = null;

    const headings = [];

    // For markdown notes, always extract from source (works for all modes)
    if (markdownEditor) {
        if (markdownContent) {
            const lines = markdownContent.split('\n');
            let inCodeBlock = false;

            // Index preview headings once up front. Scanning every preview
            // heading (and reading layout via offsetParent) for each source
            // heading is quadratic on heading-rich notes.
            const previewHeadingsByText = new Map();
            if (markdownPreview) {
                previewHeadingElements.forEach(h => {
                    const headingText = getHeadingTextContent(h);
                    let sameTextHeadings = previewHeadingsByText.get(headingText);
                    if (!sameTextHeadings) {
                        sameTextHeadings = [];
                        previewHeadingsByText.set(headingText, sameTextHeadings);
                    }
                    sameTextHeadings.push(h);
                });
            }

            lines.forEach((line, lineIndex) => {
                if (isMarkdownFence(line)) {
                    inCodeBlock = !inCodeBlock;
                    return;
                }

                if (inCodeBlock) {
                    return;
                }

                const parsed = markdownHeadingFromLine(line);
                if (parsed) {
                    const level = parsed.level;
                    const text = parsed.text;
                    const id = `md-heading-${lineIndex}-${text.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`;

                    // Find corresponding element in preview if available.
                    // Consuming from the queue maps repeated heading texts to
                    // their occurrences in document order.
                    let previewElement = null;
                    const sameTextHeadings = previewHeadingsByText.get(text);
                    if (sameTextHeadings && sameTextHeadings.length > 0) {
                        previewElement = sameTextHeadings.shift();
                        if (!previewElement.id) previewElement.id = id;
                    }

                    headings.push({
                        id: id,
                        level: level,
                        text: text,
                        element: previewElement,
                        lineNumber: lineIndex,
                        isMarkdownSource: true,
                        isSplitMode: isSplitMode,
                        hasPreview: hasVisiblePreview
                    });
                }
            });

            markdownOutlineCache = {
                noteElement: noteElement,
                source: markdownContent,
                isSplitMode: isSplitMode,
                hasVisiblePreview: hasVisiblePreview,
                previewHeadingElements: previewHeadingElements,
                headings: headings
            };
            return headings;
        }
    }

    // Default: extract from the rendered heading elements (a page that only
    // shows a note, such as a public share, has no Markdown source to read)
    const headingElements = Array.from(noteElement.querySelectorAll(HEADING_SELECTOR)).filter(isNoteOwnHeading);
    headingElements.forEach((heading, index) => {
        const level = outlineHeadingLevel(heading);
        const text = getHeadingTextContent(heading);

        if (text && level) {
            // Add an ID to the heading if it doesn't have one (for navigation)
            ensureHeadingId(heading, `heading-${index}`);

            headings.push({
                id: heading.id,
                level: level,
                text: text,
                element: heading
            });
        }
    });

    return headings;
}

/**
 * Render the outline navigation
 */
function renderOutline(headings) {
    const outlineNav = document.getElementById('outline-nav');
    if (!outlineNav) return;

    // Clear existing outline
    outlineNav.innerHTML = '';

    // Nothing to open: css/outline.css hides the toggle while the panel is closed
    const isEmpty = !headings || headings.length === 0;
    document.documentElement.classList.toggle('outline-no-headings', isEmpty);

    if (isEmpty) {
        // Show empty state
        const noHeadingsText = typeof window.t === 'function' ? window.t('common.outline.no_headings', null, 'No headings in this note') : 'No headings in this note';
        outlineNav.innerHTML = `
            <div class="outline-empty">
                <div class="outline-empty-icon">📄</div>
                <p class="outline-empty-text">${noHeadingsText}</p>
            </div>
        `;
        return;
    }

    // Create navigation items
    headings.forEach(heading => {
        const li = document.createElement('li');
        li.className = 'outline-nav-item';

        const link = document.createElement('a');
        link.className = 'outline-nav-link';
        link.setAttribute('data-level', heading.level);
        link.setAttribute('data-heading-id', heading.id);
        link.textContent = heading.text;
        link.href = '#' + heading.id;
        link.title = heading.text;

        // Handle click to scroll to heading
        link.addEventListener('click', function(e) {
            e.preventDefault();
            scrollToHeading(heading);

            // Update active state
            document.querySelectorAll('.outline-nav-link').forEach(l => l.classList.remove('active'));
            link.classList.add('active');

            // On mobile, close the outline panel after selection
            const isMobile = window.innerWidth <= 800;
            if (isMobile && document.body.classList.contains('outline-mobile-open')) {
                // Delay closing slightly to allow scroll animation to start
                setTimeout(function() {
                    toggleOutline();
                }, 200);
            }
        });

        li.appendChild(link);
        appendOutlineSectionLinkButton(li, heading);
        outlineNav.appendChild(li);
    });
}

// Copy button on an outline row (discussion 1758). The row is the only place
// a touch screen can reach a section link from, the icon on the heading
// itself being a hover control. Not on a public page: there, every heading
// carries its own icon (js/public-note.js).
function appendOutlineSectionLinkButton(li, heading) {
    if (isPublicOutlinePage()) return;
    if (typeof window.poznoteCopySectionLink !== 'function') return;

    const label = typeof window.t === 'function'
        ? window.t('common.outline.copy_section_link', null, 'Copy section link')
        : 'Copy section link';
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'outline-section-link-btn';
    button.title = label;
    button.setAttribute('aria-label', label);
    const icon = document.createElement('i');
    icon.className = 'lucide lucide-link';
    icon.setAttribute('aria-hidden', 'true');
    button.appendChild(icon);
    button.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        window.poznoteCopySectionLink(heading.element || null, heading.text);
    });

    li.appendChild(button);
}

/**
 * Keep every scrollable ancestor of an element where it is for a moment.
 * CodeMirror scrolls the ancestors of the editor along with its own scroller,
 * and keeps scrolling to its target again while images above it draw
 * (SCROLL_SETTLE_MS in the editor bundle), so the positions are restored on
 * each scroll for that long, until the reader takes over.
 */
const OUTLINE_ANCESTOR_PIN_MS = 1800;
let releaseOutlineAncestorPin = null;

function pinOutlineAncestorScroll(element) {
    if (releaseOutlineAncestorPin) releaseOutlineAncestorPin();
    if (!element) return;

    const pinned = [];
    for (let node = element.parentElement; node; node = node.parentElement) {
        pinned.push({ node, top: node.scrollTop, left: node.scrollLeft });
    }
    const docEl = getDocumentScrollContainer();
    if (docEl && !pinned.some(entry => entry.node === docEl)) {
        pinned.push({ node: docEl, top: docEl.scrollTop, left: docEl.scrollLeft });
    }

    const restore = () => {
        pinned.forEach(entry => {
            if (entry.node.scrollTop !== entry.top) entry.node.scrollTop = entry.top;
            if (entry.node.scrollLeft !== entry.left) entry.node.scrollLeft = entry.left;
        });
    };
    const onScroll = (event) => {
        const target = event.target === document ? docEl : event.target;
        if (pinned.some(entry => entry.node === target)) restore();
    };
    const stopEvents = ['wheel', 'touchmove', 'pointerdown', 'keydown'];
    let timer = 0;
    const release = () => {
        clearTimeout(timer);
        document.removeEventListener('scroll', onScroll, true);
        stopEvents.forEach(type => window.removeEventListener(type, release, true));
        if (releaseOutlineAncestorPin === release) releaseOutlineAncestorPin = null;
    };

    document.addEventListener('scroll', onScroll, true);
    stopEvents.forEach(type => window.addEventListener(type, release, { capture: true, passive: true }));
    timer = setTimeout(release, OUTLINE_ANCESTOR_PIN_MS);
    releaseOutlineAncestorPin = release;
    // (the reveal is measured on the next frame: restore once more after it)
    requestAnimationFrame(() => requestAnimationFrame(restore));
}

/**
 * Scroll to a heading in the note
 */
function scrollToHeading(heading) {
    const visibleNote = getCurrentOutlineNoteElement();
    if (!visibleNote) return;

    if (isPublicOutlinePage()) {
        const headingElement = heading.element || document.getElementById(heading.id);
        if (headingElement) {
            scrollToElement(headingElement);
        }
        return;
    }

    // Handle markdown notes
    if (heading.isMarkdownSource && heading.lineNumber !== undefined) {
        const markdownEditor = visibleNote.querySelector('.markdown-editor');
        const markdownPreview = visibleNote.querySelector('.markdown-preview');

        // Split mode: scroll both editor and preview
        if (heading.isSplitMode) {
            // Scroll editor to line
            if (markdownEditor && markdownEditor.offsetParent !== null) {
                const cmApi = window.PoznoteMarkdownCodeMirror;
                const editorScrollContainer = (cmApi && typeof cmApi.isCodeMirrorEditor === 'function' && cmApi.isCodeMirrorEditor(markdownEditor))
                    ? (markdownEditor.querySelector('.cm-scroller') || markdownEditor)
                    : markdownEditor;

                // In split mode the two panes scroll internally, and nothing
                // around them may move. Revealing a position in CodeMirror uses
                // scrollIntoView, which also scrolls the ancestors: #right_col
                // is clipped there (not scrollable), so the browser scrolled
                // #right_pane instead, overflow: hidden but still scrollable by
                // script, and the tab bar slid up out of view. Every ancestor
                // keeps its position, including through the follow-up scrolls
                // CodeMirror makes while late content draws.
                pinOutlineAncestorScroll(markdownEditor);

                scrollMarkdownEditorLineToTop(markdownEditor, heading.lineNumber, editorScrollContainer, OUTLINE_SPLIT_PANE_SCROLL_TOP_OFFSET);
            }

            // Scroll preview to heading element
            if (heading.element && markdownPreview && markdownPreview.offsetParent !== null) {
                const previewRect = markdownPreview.getBoundingClientRect();
                const headingRect = heading.element.getBoundingClientRect();
                const scrollTop = markdownPreview.scrollTop;
                const offset = headingRect.top - previewRect.top + scrollTop - OUTLINE_SPLIT_PANE_SCROLL_TOP_OFFSET;

                markdownPreview.scrollTop = Math.max(0, offset);

                // Highlight the heading in preview
                highlightOutlineTarget(heading.element);
            }
            return;
        }

        // Edit mode only (no preview visible)
        if (markdownEditor && (!markdownPreview || markdownPreview.offsetParent === null)) {
            // In edit mode, the main container (right_col) scrolls, not the editor itself
            const scrollContainer = getOutlineScrollContainer();
            scrollMarkdownEditorLineToTop(markdownEditor, heading.lineNumber, scrollContainer);
            return;
        }

        // Preview mode only
        if (markdownPreview && markdownPreview.offsetParent !== null) {
            // Try to find the heading element in preview if not already set
            if (!heading.element) {
                const previewHeadings = Array.from(markdownPreview.querySelectorAll(HEADING_SELECTOR)).filter(isNoteOwnHeading);
                for (const h of previewHeadings) {
                    if (h.textContent.trim() === heading.text) {
                        heading.element = h;
                        if (!h.id) h.id = heading.id;
                        break;
                    }
                }
            }

            if (heading.element) {
                scrollToElement(heading.element);
                return;
            }
        }
    }

    // Rendered headings only (scroll to element)
    const headingElement = heading.element || document.getElementById(heading.id);
    if (headingElement) {
        scrollToElement(headingElement);
    }
}

/**
 * Scroll to a specific element with highlighting
 */
function scrollToElement(element) {
    if (!element) return;

    // Find the scroll container (right_col, public note panel, or document on public mobile)
    const scrollContainer = getOutlineScrollContainer();
    if (!scrollContainer) {
        // Fallback to element scroll
        element.scrollIntoView({ behavior: 'instant', block: 'start' });
        return;
    }

    scrollOutlineContainerToElement(scrollContainer, element);
    highlightOutlineTarget(element);
}

let outlineScrollSequence = 0;

function computeOutlineTargetScrollTop(scrollContainer, element) {
    const elementTop = element.getBoundingClientRect().top;

    if (isDocumentScrollContainer(scrollContainer)) {
        return Math.max(0, window.scrollY + elementTop - OUTLINE_PAGE_SCROLL_TOP_OFFSET);
    }

    const containerRect = scrollContainer.getBoundingClientRect();
    return Math.max(0, scrollContainer.scrollTop + elementTop - containerRect.top - OUTLINE_PAGE_SCROLL_TOP_OFFSET);
}

// Jump straight to the heading, like the scroll-to-bottom button (no smooth
// scroll). Lazy-loaded images around the target can still load after the jump
// and push the content down, so a target offset computed once lands short on
// long notes: re-measure once things settle and jump again until the heading
// is actually in place (unless the user takes over).
function scrollOutlineContainerToElement(scrollContainer, element) {
    const sequence = ++outlineScrollSequence;
    const isDoc = isDocumentScrollContainer(scrollContainer);
    const scrollTarget = isDoc ? window : scrollContainer;
    const readScrollTop = () => (isDoc ? window.scrollY : scrollContainer.scrollTop);

    let cancelled = false;
    const cancelEvents = ['wheel', 'touchstart', 'keydown'];
    const cancel = () => {
        cancelled = true;
        cancelEvents.forEach(evt => scrollTarget.removeEventListener(evt, cancel));
    };
    cancelEvents.forEach(evt => scrollTarget.addEventListener(evt, cancel, { passive: true }));

    const isActive = () => !cancelled && sequence === outlineScrollSequence && element.isConnected;

    let attempts = 0;
    const step = () => {
        if (!isActive()) {
            cancel();
            return;
        }

        scrollTarget.scrollTo({
            top: computeOutlineTargetScrollTop(scrollContainer, element),
            behavior: 'instant'
        });

        waitForOutlineScrollToSettle(readScrollTop, () => {
            if (!isActive()) {
                cancel();
                return;
            }

            const residual = computeOutlineTargetScrollTop(scrollContainer, element) - readScrollTop();
            if (Math.abs(residual) > 2 && attempts < 10) {
                attempts++;
                step();
            } else {
                cancel();
            }
        });
    };

    step();
}

function waitForOutlineScrollToSettle(readScrollTop, callback) {
    let lastTop = readScrollTop();
    let stableFrames = 0;
    let totalFrames = 0;

    const tick = () => {
        totalFrames++;
        const top = readScrollTop();

        if (Math.abs(top - lastTop) < 1) {
            stableFrames++;
        } else {
            stableFrames = 0;
            lastTop = top;
        }

        // ~100ms without movement means the layout has settled; the frame
        // cap keeps the loop from running forever if scrolling never settles.
        if (stableFrames >= 6 || totalFrames > 300) {
            callback();
            return;
        }

        requestAnimationFrame(tick);
    };

    requestAnimationFrame(tick);
}

// How long the flash behind the heading an outline link scrolled to stays,
// in step with the animation in css/outline.css.
const OUTLINE_TARGET_FLASH_MS = 1300;

function highlightOutlineTarget(element) {
    if (!element || typeof element.getBoundingClientRect !== 'function') return;

    // An overlay above the page, never a background written on the heading:
    // a heading of the preview or a line of the editor is redrawn from the
    // source at any time and would drop it, and the overlay works the same
    // over both.
    const flash = document.createElement('div');
    flash.className = 'outline-target-flash';
    flash.setAttribute('aria-hidden', 'true');
    document.body.appendChild(flash);

    const deadline = Date.now() + OUTLINE_TARGET_FLASH_MS;
    const follow = () => {
        if (Date.now() > deadline || !element.isConnected) {
            flash.remove();
            return;
        }
        // Re-read every frame: images loading around the heading can still
        // move it after the jump.
        const rect = element.getBoundingClientRect();
        flash.style.top = rect.top + 'px';
        flash.style.left = rect.left + 'px';
        flash.style.width = rect.width + 'px';
        flash.style.height = rect.height + 'px';
        requestAnimationFrame(follow);
    };
    follow();
}

// The outline links scroll to these: a preview heading replaced by a new
// element, or a mode change, needs new links even when the text is the same
function sameOutlineTargets(headings, previous) {
    if (!previous || headings.length !== previous.length) return false;
    for (let i = 0; i < headings.length; i++) {
        if (headings[i].element !== previous[i].element ||
            headings[i].isSplitMode !== previous[i].isSplitMode ||
            headings[i].hasPreview !== previous[i].hasPreview) {
            return false;
        }
    }
    return true;
}

/**
 * Update outline for currently active note
 */
function headingsSignature(headings) {
    if (!headings || headings.length === 0) return '';
    return headings.map(h => h.level + ':' + h.text + (h.lineNumber !== undefined ? ':' + h.lineNumber : '')).join('|');
}

function updateOutlineForCurrentNote(forceUpdate = false) {
    // Find the currently visible note
    const visibleNote = getCurrentOutlineNoteElement();

    // No note on screen (every tab closed, only a folder opened in the
    // tree): the outline goes away with the note and comes back with the
    // next one, the reader's open/closed choice untouched (issue #1494)
    setOutlineNoNoteState(!visibleNote);

    if (!visibleNote) {
        updateOutlineToggleAvailability(null);
        currentNoteId = null;
        markdownOutlineCache = null;
        currentOutlineHeadings = null;
        // '' is what an empty outline signs, see headingsSignature().
        // refreshOutline() resets the signature to null, so testing null here
        // kept the closed note's headings on screen
        if (currentOutlineSignature !== '') {
            currentOutlineSignature = '';
            renderOutline([]);
        }
        return;
    }

    // The cache holds the previous note's source and preview headings: not
    // worth keeping once another note is on screen
    if (markdownOutlineCache && markdownOutlineCache.noteElement !== visibleNote) {
        markdownOutlineCache = null;
    }

    // Extract note ID from the element
    const noteId = isPublicOutlinePage() ? 'public-note' : visibleNote.id.replace('entry', '');

    // Only update if note has changed, unless forced
    if (!forceUpdate && currentNoteId === noteId) {
        return;
    }

    currentNoteId = noteId;
    const isDisabled = updateOutlineToggleAvailability(visibleNote);

    if (isDisabled) {
        currentOutlineHeadings = null;
        if (currentOutlineSignature !== null) {
            currentOutlineSignature = null;
            renderOutline([]);
        }
        return;
    }

    // Extract headings
    const headings = extractHeadings(visibleNote);

    // Skip re-render if headings haven't changed
    const sig = headingsSignature(headings);
    if (sig === currentOutlineSignature && sameOutlineTargets(headings, currentOutlineHeadings)) return;
    currentOutlineSignature = sig;
    currentOutlineHeadings = headings;

    renderOutline(headings);
}

/**
 * Observe note changes in the DOM
 */
function observeNoteChanges() {
    const observationRoot = getOutlineObservationRoot();
    if (!observationRoot) return;

    // Initial update
    updateOutlineForCurrentNote();

    // Watch for changes to note content
    const observer = new MutationObserver(function(mutations) {
        // Skip outline update when all mutations come from search highlighting.
        // Search adds/removes <span class="search-highlight"> wrappers and text
        // nodes around them.  Re-rendering the outline during this window can
        // interfere with the smooth-scroll animation that positions the active
        // search result in the viewport.
        var onlyNoise = mutations.every(function (m) {
            var t = m.target;
            // Ignore all mutations from the outline panel itself
            if (t && t.closest && t.closest('#outline-panel')) return true;
            // Ignore all mutations from inside the CM editor (content, cursor, layers, etc.)
            if (t && t.closest && t.closest('.cm-editor')) return true;
            if (m.type === 'characterData') return true; // text-node splits
            // Ignore attribute mutations — class/data-note-type changes on toolbar,
            // syntax highlights, copy-code buttons etc. don't change heading content.
            if (m.type === 'attributes') return true;
            if (m.type !== 'childList') return false;
            var nodes = [];
            for (var i = 0; i < m.addedNodes.length; i++) nodes.push(m.addedNodes[i]);
            for (var i = 0; i < m.removedNodes.length; i++) nodes.push(m.removedNodes[i]);
            return nodes.every(function (n) {
                if (n.nodeType === 3) return true; // text node
                if (n.nodeType === 1) {
                    var cl = n.classList;
                    return cl && (cl.contains('search-highlight') ||
                                  cl.contains('tag-highlight') ||
                                  cl.contains('input-highlight-overlay'));
                }
                return false;
            });
        });
        if (onlyNoise) return;

        // Debounce the update
        clearTimeout(window.outlineUpdateTimeout);
        window.outlineUpdateTimeout = setTimeout(() => {
            updateOutlineForCurrentNote(true); // Force update if DOM changes
        }, 300);
    });

    // Observe changes to the right column
    observer.observe(observationRoot, {
        childList: true,
        subtree: true,
        characterData: true
    });

    // Handle input events for real-time updates while typing
    const handleOutlineInput = function(e) {
        // Only trigger if typing in a note entry or markdown editor
        if (e.target.closest('.noteentry') || e.target.closest('.markdown-editor')) {
            clearTimeout(window.outlineUpdateTimeout);
            window.outlineUpdateTimeout = setTimeout(() => {
                updateOutlineForCurrentNote(true); // Force update while typing
            }, 600); // Slightly longer debounce for typing to be less intrusive
        }
    };

    document.addEventListener('input', handleOutlineInput);

    // Also listen for custom events if notes are loaded dynamically
    if (!isPublicOutlinePage()) {
        document.addEventListener('noteLoaded', function() {
            updateOutlineForCurrentNote();
        });

    }

    // Add touch/swipe support for mobile
    initTouchSupport();

    // Add backdrop click handler for mobile
    const backdrop = document.getElementById('outlineMobileBackdrop');
    if (backdrop) {
        backdrop.addEventListener('click', function() {
            if (document.body.classList.contains('outline-mobile-open')) {
                toggleOutline();
            }
        });
    }
}

/**
 * Manually trigger outline update (can be called from other scripts)
 */
function refreshOutline() {
    currentNoteId = null;
    currentOutlineSignature = null;
    updateOutlineForCurrentNote();
}

/**
 * Initialize touch/swipe support for mobile
 */
function initTouchSupport() {
    // Disable touch/swipe for outline in Kanban view
    if (window._isKanbanViewActive) {
        return;
    }

    let touchStartX = 0;
    let touchStartY = 0;
    let touchEndX = 0;
    let touchEndY = 0;
    let isSwiping = false;

    const minSwipeDistance = 80; // Minimum distance for a swipe (increased to avoid accidental triggers)
    const maxVerticalDistance = 100; // Max vertical movement allowed for horizontal swipe

    function getHorizontalGestureExclusionAncestor(target) {
        if (!(target instanceof Element)) {
            return null;
        }

        const imageResizeSurface = target.closest('.image-resize-wrapper, .image-resize-handle');
        if (imageResizeSurface || window.isImageResizeInProgress) {
            return imageResizeSurface || target;
        }

        // The note's title (and a shared note's title, which scrolls sideways
        // under the finger): a swipe on it is never meant for the outline
        const titleScroller = target.closest('.css-title, .public-note-header h1');
        if (titleScroller) {
            return titleScroller;
        }

        // Only block the swipe gesture on code blocks whose lines do not wrap,
        // because that's when a block can scroll horizontally and the swipe
        // should be reserved for native scroll: the account's setting (body
        // has .code-block-no-wrap), unless the block's own wrap button said
        // otherwise (data-code-wrap on its action host,
        // js/copy-code-on-focus.js).
        const codeBlock = target.closest('pre, .code-block');
        if (codeBlock) {
            const wrapHost = codeBlock.closest('.code-block-actions-host');
            const wrapChoice = wrapHost ? wrapHost.getAttribute('data-code-wrap') : null;
            const unwrapped = wrapChoice === '0' ||
                (wrapChoice !== '1' && document.body.classList.contains('code-block-no-wrap'));
            if (unwrapped) {
                return codeBlock;
            }
        }

        // A swipe across a table is meant for the table (reading along a row,
        // selecting cells), never for the outline
        const table = target.closest('table');
        if (table) {
            return table;
        }

        const interactionRoot = isPublicOutlinePage()
            ? target.closest('#publicNoteMain, .public-note')
            : target.closest('#right_col');

        let current = target;
        while (current && current !== interactionRoot) {
            if (current instanceof HTMLElement) {
                const computedStyle = window.getComputedStyle(current);
                const overflowX = computedStyle.overflowX;
                const canScrollHorizontally =
                    current.scrollWidth > current.clientWidth + 1 &&
                    (overflowX === 'auto' || overflowX === 'scroll' || overflowX === 'overlay');

                if (canScrollHorizontally) {
                    return current;
                }
            }

            current = current.parentElement;
        }

        return null;
    }

    // Swipe from anywhere on the note content area to open outline
    document.addEventListener('touchstart', function(e) {
        if (window.isImageResizeInProgress) {
            return;
        }

        // Don't track swipes that start on the outline panel itself
        if (e.target.closest('#outline-panel')) {
            return;
        }

        // Only enable swipe on the note content area.
        if (!getOutlineInteractionRoot(e.target)) {
            return;
        }

        // Let nested horizontal scrollers handle their own touch gestures.
        if (getHorizontalGestureExclusionAncestor(e.target)) {
            return;
        }

        touchStartX = e.touches[0].clientX;
        touchStartY = e.touches[0].clientY;
        isSwiping = true;
    }, { passive: true });

    document.addEventListener('touchmove', function(_e) {
        if (!isSwiping) return;
        // Track movement but don't prevent default to keep scroll working
    }, { passive: true });

    document.addEventListener('touchend', function(e) {
        if (!isSwiping) {
            return;
        }

        touchEndX = e.changedTouches[0].clientX;
        touchEndY = e.changedTouches[0].clientY;

        const horizontalDistance = touchStartX - touchEndX;
        const verticalDistance = Math.abs(touchStartY - touchEndY);

        // Swipe left from right edge (open outline)
        if (horizontalDistance > minSwipeDistance &&
            verticalDistance < maxVerticalDistance &&
            !document.body.classList.contains('outline-mobile-open')) {
            toggleOutline();
        }

        isSwiping = false;
    }, { passive: true });

    // Swipe right on outline panel to close it
    const outlinePanel = document.getElementById('outline-panel');
    if (outlinePanel) {
        let panelTouchStartX = 0;
        let panelTouchStartY = 0;

        outlinePanel.addEventListener('touchstart', function(e) {
            panelTouchStartX = e.touches[0].clientX;
            panelTouchStartY = e.touches[0].clientY;
        }, { passive: true });

        outlinePanel.addEventListener('touchend', function(e) {
            const panelTouchEndX = e.changedTouches[0].clientX;
            const panelTouchEndY = e.changedTouches[0].clientY;

            const horizontalDistance = panelTouchEndX - panelTouchStartX;
            const verticalDistance = Math.abs(panelTouchEndY - panelTouchStartY);

            // Swipe right to close
            if (horizontalDistance > minSwipeDistance &&
                verticalDistance < maxVerticalDistance &&
                document.body.classList.contains('outline-mobile-open')) {
                toggleOutline();
            }
        }, { passive: true });
    }
}

// Initialize when DOM is ready
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initOutlinePanel, { once: true });
} else {
    initOutlinePanel();
}

// Expose functions globally for external access
window.outlinePanel = {
    init: initOutlinePanel,
    refresh: refreshOutline,
    toggle: toggleOutline,
    isCollapsed: function() {
        const isMobile = window.innerWidth <= 800;
        if (isMobile) {
            return !document.body.classList.contains('outline-mobile-open');
        } else {
            return document.body.classList.contains('outline-collapsed');
        }
    },
    extractHeadings: extractHeadings,
    renderOutline: renderOutline,
    scrollToElement: scrollToElement,
    // Section links (js/note-section-link.js) walk the same headings the
    // panel lists and scroll with the same function its rows use, so a link
    // lands where an outline click lands in every view of every note type.
    scrollToHeading: scrollToHeading,
    sections: poznoteNoteSections,
    sectionSlug: poznoteSectionSlug,
    assignSectionSlugs: assignSectionSlugs,
    markdownHeadingFromLine: markdownHeadingFromLine,
    isMarkdownFence: isMarkdownFence,
    headingSelector: HEADING_SELECTOR,
    headingLevel: outlineHeadingLevel
};

// Refresh the outline toggle after the asynchronous dictionary has loaded.
document.addEventListener('poznote:i18n:loaded', function () {
    updateOutlineToggleAvailability(getCurrentOutlineNoteElement());
});
