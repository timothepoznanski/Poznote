/**
 * Note editing: keys of the plain contenteditable Markdown editor.
 *
 * A Markdown note is edited in CodeMirror, which handles its own keys. When
 * CodeMirror cannot start, the editor falls back to a contenteditable
 * .markdown-editor (js/markdown-editor.js): these handlers give it list
 * continuation, Tab and the formatting shortcuts.
 */

// ============================================================================
// NOTE ENTRY HANDLERS
// ============================================================================

/**
 * Handle Enter key in markdown editor for list/task continuation.
 * When pressing Enter on a line starting with "- ", "- [ ] ", or a numbered list item (e.g., "1. "), auto-continues the list.
 * Pressing Enter on an empty list item (just the prefix) exits the list.
 * @param {Event} e - The keyboard event
 * @param {Selection} selection - The current selection
 * @returns {boolean} True if the event was handled
 */
function handleMarkdownListEnter(e, selection) {
    if (!selection.rangeCount) return false;

    var range = selection.getRangeAt(0);
    if (!range.collapsed) return false;

    var startContainer = range.startContainer;
    if (startContainer.nodeType !== Node.TEXT_NODE) return false;

    var parent = startContainer.parentElement;
    if (!parent) return false;

    // Determine if we're inside a .markdown-editor
    var markdownEditor = null;
    if (parent.classList && parent.classList.contains('markdown-editor')) {
        markdownEditor = parent;
    } else if (parent.tagName === 'DIV' && parent.parentElement &&
        parent.parentElement.classList && parent.parentElement.classList.contains('markdown-editor')) {
        markdownEditor = parent.parentElement;
    }
    if (!markdownEditor) return false;

    // Get the current line element and its full text
    var lineElement = null;
    var lineText = '';
    var cursorOffset = range.startOffset;
    var fullText = '';
    var lineStart = 0;
    var lineEnd = 0;

    if (parent === markdownEditor) {
        // Text node directly in the editor (single text node containing all lines)
        fullText = startContainer.textContent || '';
        lineStart = fullText.lastIndexOf('\n', Math.max(0, cursorOffset - 1)) + 1;
        lineEnd = fullText.indexOf('\n', cursorOffset);
        if (lineEnd === -1) {
            lineEnd = fullText.length;
        }
        lineText = fullText.slice(lineStart, lineEnd);
        lineElement = null;
    } else {
        // Text node inside a line <div>
        lineElement = parent;
        lineText = parent.textContent;
        // Cursor offset may need adjusting if there are sibling text nodes before this one
        var offsetAdjust = 0;
        for (var i = 0; i < parent.childNodes.length; i++) {
            if (parent.childNodes[i] === startContainer) break;
            offsetAdjust += (parent.childNodes[i].textContent || '').length;
        }
        cursorOffset = offsetAdjust + range.startOffset;
    }

    // Match task item prefix first, then plain bullet, then numbered list
    // Capture optional leading spaces (indentation)
    var taskMatch = lineText.match(/^(\s*)(- \[[ xX]\] )/);
    var bulletMatch = !taskMatch && lineText.match(/^(\s*)(- )/);
    var numberedMatch = !taskMatch && !bulletMatch && lineText.match(/^(\s*)(\d+\. )/);

    if (!taskMatch && !bulletMatch && !numberedMatch) return false;

    var indent = '';
    var marker = '';
    var prefix = '';
    var newPrefix = '';

    if (taskMatch) {
        indent = taskMatch[1];
        marker = taskMatch[2];
        prefix = indent + marker;
        newPrefix = indent + '- [ ] ';
    } else if (bulletMatch) {
        indent = bulletMatch[1];
        marker = bulletMatch[2];
        prefix = indent + marker;
        newPrefix = indent + '- ';
    } else if (numberedMatch) {
        indent = numberedMatch[1];
        marker = numberedMatch[2];
        prefix = indent + marker;
        var currentNumber = parseInt(marker);
        newPrefix = indent + (currentNumber + 1) + '. ';
    }

    e.preventDefault();

    // Empty list item: just the prefix with nothing after — exit the list
    if (lineText === prefix) {
        if (lineElement) {
            lineElement.innerHTML = '<br>';
            setCursorPosition(lineElement, 0, false);
        } else {
            var newTextAfterExit = fullText.slice(0, lineStart) + fullText.slice(lineEnd);
            startContainer.textContent = newTextAfterExit;
            try {
                var exitRange = document.createRange();
                exitRange.setStart(startContainer, lineStart);
                exitRange.collapse(true);
                var exitSel = window.getSelection();
                exitSel.removeAllRanges();
                exitSel.addRange(exitRange);
            } catch (e) {
                // Fall back to default cursor placement if the range fails
                console.debug('events-rte-notes: handleMarkdownListEnter() failed:', e);
            }
        }
        triggerNoteSave();
        return true;
    }

    // Split line at cursor: keep text before cursor on current line, move rest to new line
    var textBeforeCursor = lineText.slice(0, cursorOffset - (parent === markdownEditor ? lineStart : 0));
    var textAfterCursor = lineText.slice(cursorOffset - (parent === markdownEditor ? lineStart : 0));
    var newLineContent = newPrefix + textAfterCursor;

    if (lineElement) {
        var newDiv = document.createElement('div');
        if (newLineContent === '') {
            newDiv.innerHTML = '<br>';
        } else {
            newDiv.textContent = newLineContent;
        }

        lineElement.textContent = textBeforeCursor || '';
        if (!textBeforeCursor) lineElement.innerHTML = '<br>';
        markdownEditor.insertBefore(newDiv, lineElement.nextSibling);

        // Place cursor right after the new prefix
        if (newDiv.firstChild && newDiv.firstChild.nodeType === Node.TEXT_NODE) {
            var newRange = document.createRange();
            newRange.setStart(newDiv.firstChild, newPrefix.length);
            newRange.collapse(true);
            var newSel = window.getSelection();
            newSel.removeAllRanges();
            newSel.addRange(newRange);
        } else {
            setCursorPosition(newDiv, 0, false);
        }
    } else {
        var insertText = '\n' + newPrefix;
        var newFullText = fullText.slice(0, cursorOffset) + insertText + fullText.slice(cursorOffset);
        startContainer.textContent = newFullText;

        // Place cursor right after the new prefix
        try {
            var caretOffset = cursorOffset + insertText.length;
            var textRange = document.createRange();
            textRange.setStart(startContainer, caretOffset);
            textRange.collapse(true);
            var textSel = window.getSelection();
            textSel.removeAllRanges();
            textSel.addRange(textRange);
        } catch (e) {
            // Fall back to default cursor placement if the range fails
            console.debug('events-rte-notes: handleMarkdownListEnter() failed:', e);
        }
    }

    triggerNoteSave();
    return true;
}

/**
 * Handle Tab key in markdown lists (bullet, numbered, task lists)
 * Indent with Tab, outdent with Shift+Tab
 * @param {Event} e - The keyboard event
 * @param {Selection} selection - The current selection
 * @returns {boolean} True if handled, false otherwise
 */
function handleMarkdownListTab(e, selection) {
    if (!selection.rangeCount) return false;

    var range = selection.getRangeAt(0);
    if (!range.collapsed) return false;

    var startContainer = range.startContainer;
    if (startContainer.nodeType !== Node.TEXT_NODE) return false;

    var parent = startContainer.parentElement;
    if (!parent) return false;

    // Determine if we're inside a .markdown-editor
    var markdownEditor = null;
    if (parent.classList && parent.classList.contains('markdown-editor')) {
        markdownEditor = parent;
    } else if (parent.tagName === 'DIV' && parent.parentElement &&
        parent.parentElement.classList && parent.parentElement.classList.contains('markdown-editor')) {
        markdownEditor = parent.parentElement;
    }
    if (!markdownEditor) return false;

    // Get the current line element and its full text
    var lineElement = null;
    var lineText = '';
    var cursorOffset = range.startOffset;
    var fullText = '';
    var lineStart = 0;
    var lineEnd = 0;

    if (parent === markdownEditor) {
        // Text node directly in the editor (single text node containing all lines)
        fullText = startContainer.textContent || '';
        lineStart = fullText.lastIndexOf('\n', Math.max(0, cursorOffset - 1)) + 1;
        lineEnd = fullText.indexOf('\n', cursorOffset);
        if (lineEnd === -1) {
            lineEnd = fullText.length;
        }
        lineText = fullText.slice(lineStart, lineEnd);
        lineElement = null;
    } else {
        // Text node inside a line <div>
        lineElement = parent;
        lineText = parent.textContent;
        // Cursor offset may need adjusting if there are sibling text nodes before this one
        var offsetAdjust = 0;
        for (var i = 0; i < parent.childNodes.length; i++) {
            if (parent.childNodes[i] === startContainer) break;
            offsetAdjust += (parent.childNodes[i].textContent || '').length;
        }
        cursorOffset = offsetAdjust + range.startOffset;
    }

    // Match indented task items, plain task items, bullets, or numbered lists
    var indentMatch = lineText.match(/^(\s*)(- \[[ xX]\] |- |\d+\. )/);

    if (!indentMatch) return false;

    var currentIndent = indentMatch[1];
    var listMarker = indentMatch[2];
    var restOfLine = lineText.slice(currentIndent.length + listMarker.length);

    e.preventDefault();

    var newIndent;
    if (e.shiftKey) {
        // Shift+Tab: outdent (remove up to 4 spaces)
        if (currentIndent.length >= 4) {
            newIndent = currentIndent.slice(4);
        } else if (currentIndent.length > 0) {
            newIndent = '';
        } else {
            // Already at leftmost position
            return true;
        }
    } else {
        // Tab: indent (add 4 spaces)
        newIndent = '    ' + currentIndent;
    }

    var newLineText = newIndent + listMarker + restOfLine;

    if (lineElement) {
        // Update the line element
        lineElement.textContent = newLineText;

        // Restore cursor position (adjust for indent change)
        var indentDiff = newIndent.length - currentIndent.length;
        var newCursorPos = cursorOffset + indentDiff;

        if (lineElement.firstChild && lineElement.firstChild.nodeType === Node.TEXT_NODE) {
            var newRange = document.createRange();
            newRange.setStart(lineElement.firstChild, newCursorPos);
            newRange.collapse(true);
            var newSel = window.getSelection();
            newSel.removeAllRanges();
            newSel.addRange(newRange);
        }
    } else {
        // Update the full text node
        var newFullText = fullText.slice(0, lineStart) + newLineText + fullText.slice(lineEnd);
        startContainer.textContent = newFullText;

        // Restore cursor position
        var indentDiff = newIndent.length - currentIndent.length;
        var newCursorPos = cursorOffset + indentDiff;

        try {
            var textRange = document.createRange();
            textRange.setStart(startContainer, newCursorPos);
            textRange.collapse(true);
            var textSel = window.getSelection();
            textSel.removeAllRanges();
            textSel.addRange(textRange);
        } catch (err) {
            // Fall back to default cursor placement if the range fails
            console.debug('events-rte-notes: handleMarkdownListTab() failed:', err);
        }
    }

    triggerNoteSave();
    return true;
}

/**
 * The plain Markdown editor holding the selection, or null
 * @param {Selection} selection - The current selection
 * @returns {HTMLElement|null}
 */
function getSelectionMarkdownEditor(selection) {
    var container = selection.rangeCount > 0
        ? selection.getRangeAt(0).commonAncestorContainer
        : null;
    var checkNode = container ? (container.nodeType === 3 ? container.parentElement : container) : null;
    return checkNode && checkNode.closest ? checkNode.closest('.markdown-editor') : null;
}

/**
 * Handle keyboard events in the note entry area
 * @param {Event} e - The keyboard event
 */
function handleNoteEntryKeydown(e) {
    var target = e.target;

    if (!target.closest || !target.closest('.noteentry')) return;
    if (target.closest('.markdown-codemirror-host')) return;

    var selection = window.getSelection();

    // Handle Enter key in markdown list (bullet or task continuation)
    if (e.key === 'Enter' && !e.shiftKey) {
        if (handleMarkdownListEnter(e, selection)) {
            return;
        }
    }

    // Handle Tab key in markdown list (indent/outdent) or insert a tab in the editor
    if (e.key === 'Tab') {
        const isInList = handleMarkdownListTab(e, selection);
        if (isInList) {
            return;
        }

        var markdownEditor = getSelectionMarkdownEditor(selection);
        if (markdownEditor) {
            e.preventDefault();

            // The markdown editor uses pre white-space, so plain spaces stay
            if (selection.rangeCount) {
                var range = selection.getRangeAt(0);
                range.deleteContents();

                var tabNode = document.createTextNode('    ');
                range.insertNode(tabNode);

                // Move cursor after the inserted spaces
                range.setStartAfter(tabNode);
                range.setEndAfter(tabNode);
                selection.removeAllRanges();
                selection.addRange(range);

                // Explicitly trigger input event for the editor
                markdownEditor.dispatchEvent(new Event('input', { bubbles: true }));

                triggerNoteSave();
            }
            return;
        }
    }

    // Handle note keyboard shortcuts (Ctrl+B, Ctrl+I, Ctrl+K, Ctrl+Shift+S, Ctrl+Shift+B, etc.)
    if (e.ctrlKey || e.metaKey) {
        var inMarkdownEditor = getSelectionMarkdownEditor(selection);
        if (!inMarkdownEditor) return;
        // The Latin letter even on a Cyrillic or Greek layout (js/shortcut-key.js)
        var shortcutKey = window.poznoteShortcutKey ? window.poznoteShortcutKey(e) : (e.key || '').toLowerCase();

        if (shortcutKey === 'k') {
            e.preventDefault();
            if (typeof window.addLinkToNote === 'function') {
                window.addLinkToNote();
            } else if (typeof addLinkToNote === 'function') {
                addLinkToNote();
            }
            return;
        }

        if (e.shiftKey && shortcutKey === 's') {
            e.preventDefault();
            if (typeof window.applyMarkdownStrikethrough === 'function') {
                window.applyMarkdownStrikethrough();
            } else if (typeof applyMarkdownStrikethrough === 'function') {
                applyMarkdownStrikethrough();
            }
            return;
        }


        if (shortcutKey === 'u') {
            e.preventDefault();
            if (typeof window.applyMarkdownUnderline === 'function') {
                window.applyMarkdownUnderline();
            } else if (typeof applyMarkdownUnderline === 'function') {
                applyMarkdownUnderline();
            }
            return;
        }

        // Ctrl+Shift+B toggles a code block (overrides Chrome's bookmarks bar
        // shortcut while the caret is in a note)
        if (e.shiftKey && shortcutKey === 'b') {
            e.preventDefault();
            if (typeof window.toggleCodeBlock === 'function') {
                window.toggleCodeBlock();
            } else if (typeof toggleCodeBlock === 'function') {
                toggleCodeBlock();
            }
            triggerNoteSave();
            return;
        }

        if (shortcutKey === 'b' && !e.shiftKey) {
            e.preventDefault();
            if (typeof window.applyMarkdownBold === 'function') {
                window.applyMarkdownBold();
            } else if (typeof applyMarkdownBold === 'function') {
                applyMarkdownBold();
            }
            return;
        }

        if (shortcutKey === 'i') {
            e.preventDefault();
            if (typeof window.applyMarkdownItalic === 'function') {
                window.applyMarkdownItalic();
            } else if (typeof applyMarkdownItalic === 'function') {
                applyMarkdownItalic();
            }
            return;
        }
    }
}
