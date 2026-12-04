/**
 * Note editing: paste and focus.
 *
 * An image pasted into a Markdown note, and the focus bookkeeping of the
 * search fields.
 */

// ============================================================================
// PASTE HANDLERS
// ============================================================================

/**
 * Find the first image file sitting on the clipboard
 * @param {DataTransferItemList} items - Clipboard items
 * @returns {File|null} The image file, or null when the clipboard has none
 */
function getClipboardImageFile(items) {
    if (!items) return null;

    for (var i = 0; i < items.length; i++) {
        var item = items[i];
        if (item && item.kind === 'file' && item.type && item.type.startsWith('image/')) {
            var file = item.getAsFile();
            if (file) return file;
        }
    }

    return null;
}

/**
 * Handle image paste from clipboard
 * @param {File} file - The image file found on the clipboard
 * @param {HTMLElement} note - The note entry element
 * @returns {boolean} True if the image was handled
 */
function handleImagePaste(file, note) {
    if (!file || typeof handleImageFilesAndInsert !== 'function') return false;

    handleImageFilesAndInsert([file], note);
    return true;
}

/**
 * Setup paste event handling for images
 */
function setupPasteHandling() {
    document.body.addEventListener('paste', function (e) {
        try {
            // Skip paste handling for input fields
            if (e.target && (
                e.target.classList.contains('task-input') ||
                e.target.classList.contains('task-edit-input') ||
                e.target.tagName === 'INPUT'
            )) {
                return;
            }

            var note = (e.target && e.target.closest) ? e.target.closest('.noteentry') : null;
            // Only a Markdown note takes an image in its content
            if (!note || note.getAttribute('data-note-type') !== 'markdown') return;

            // Firefox gives the paste event of the right-click menu an empty
            // clipboardData; the menu leaves what it read here for that
            // (pasteFromClipboard() in js/slash-command.js)
            var clipboardData = (!e.isTrusted && window._poznoteMenuPasteData) || e.clipboardData;
            var items = (clipboardData && clipboardData.items) ? clipboardData.items : null;

            if (handleImagePaste(getClipboardImageFile(items), note)) {
                e.preventDefault();
            }
        } catch (err) {
            console.error('Paste handling error:', err);
        }
    });
}

/**
 * Setup all link-related events
 */
function setupLinkEvents() {
    setupLinkClickHandling();
    setupPasteHandling();
}

// ============================================================================
// FOCUS MANAGEMENT
// ============================================================================

/**
 * Setup focus management: the search fields leave no note selected
 */
function setupFocusEvents() {
    document.body.addEventListener('focusin', function (e) {
        if (e.target.classList.contains('searchbar') ||
            e.target.id === 'search' ||
            e.target.classList.contains('searchtrash')) {
            window.noteid = -1;
        }
    });
}
