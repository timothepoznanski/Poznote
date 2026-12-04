/**
 * Note editing: setup.
 *
 * Shared helpers and the per-note wiring entry point: the title and tags
 * fields, and the keys of the plain contenteditable Markdown editor used
 * when CodeMirror cannot start.
 */

// ============================================================================
// HELPER FUNCTIONS
// ============================================================================

/**
 * Set cursor position in a content editable element
 * @param {HTMLElement} element - The element to set cursor in
 * @param {number} offset - The character offset for cursor position
 * @param {boolean} atEnd - If true, place cursor at end; offset is ignored
 */
function setCursorPosition(element, offset, atEnd) {
    if (!element) return;

    var range = document.createRange();
    var selection = window.getSelection();

    if (atEnd) {
        range.selectNodeContents(element);
        range.collapse(false);
    } else {
        var textNode = element.firstChild || element;
        var finalOffset = Math.min(offset, textNode.textContent ? textNode.textContent.length : 0);
        range.setStart(textNode, finalOffset);
        range.collapse(true);
    }

    selection.removeAllRanges();
    selection.addRange(range);
}

/**
 * Mark the current note as modified and trigger save
 */
function triggerNoteSave() {
    if (typeof window.markNoteAsModified === 'function') {
        window.markNoteAsModified();
    }
}

// ============================================================================
// MAIN SETUP FUNCTIONS
// ============================================================================

/**
 * Setup all note editing event listeners
 * Uses event delegation to handle dynamically loaded notes
 */
function setupNoteEditingEvents() {
    // Input events (typing, paste, etc.)
    document.body.addEventListener('keyup', handleNoteEditEvent);
    document.body.addEventListener('input', handleNoteEditEvent);
    document.body.addEventListener('paste', handleNoteEditEvent);
    document.body.addEventListener('change', handleNoteEditEvent);

    // Keyboard shortcuts
    document.body.addEventListener('keydown', handleNoteEntryKeydown);

    // Title and Tags fields handlers - use delegation to handle all title/tags fields
    document.body.addEventListener('blur', function (e) {
        if (e.target.classList && e.target.classList.contains('css-title')) {
            handleTitleBlur(e);
        } else if (e.target.classList && e.target.classList.contains('tags')) {
            handleTagsBlur(e);
        }
    }, true); // Use capture phase

    document.body.addEventListener('keydown', function (e) {
        if (e.target.classList && e.target.classList.contains('css-title')) {
            handleTitleKeydown(e);
        }
    });

    // Tags field handlers - use delegation
    document.body.addEventListener('keydown', function (e) {
        if (e.target.classList && e.target.classList.contains('tags')) {
            handleTagsKeydown(e);
        }
    });
}
