// Excalidraw integration for Poznote
// Handles creation and opening of Excalidraw diagram notes

function excaTr(key, vars, fallback) {
    try {
        if (typeof window !== 'undefined' && typeof window.t === 'function') {
            return window.t(key, vars || {}, fallback);
        }
    } catch (e) {
        // ignore
        console.debug('excalidraw: excaTr() failed:', e);
    }
    let text = (fallback !== undefined && fallback !== null) ? String(fallback) : String(key);
    if (vars && typeof vars === 'object') {
        Object.keys(vars).forEach((k) => {
            text = text.replaceAll('{{' + k + '}}', String(vars[k]));
        });
    }
    return text;
}

// Open existing Excalidraw note for editing
function openExcalidrawNote(noteId) {
    var params = new URLSearchParams({
        note_id: noteId
    });
    if (typeof selectedWorkspace !== 'undefined' && selectedWorkspace) {
        params.append('workspace', selectedWorkspace);
    }

    // Redirect to Excalidraw editor
    window.location.href = 'excalidraw_editor.php?' + params.toString();
}

/**
 * Check if cursor is in an editable note area
 */
function isCursorInEditableNote() {
    const selection = window.getSelection();

    // Check if there's a selection/cursor
    if (!selection.rangeCount) {
        return false;
    }

    // Get the current element
    const range = selection.getRangeAt(0);
    let container = range.commonAncestorContainer;
    if (container.nodeType === 3) { // Text node
        container = container.parentNode;
    }

    // The Markdown editor is the only text editor a note has (its
    // CodeMirror surface sits inside .markdown-editor)
    return !!(container.closest && container.closest('.markdown-editor'));
}

function getTextCursorPosition(rootEl, range) {
    if (!rootEl || !range) return null;

    const preCaretRange = range.cloneRange();
    preCaretRange.selectNodeContents(rootEl);
    preCaretRange.setEnd(range.endContainer, range.endOffset);

    return preCaretRange.toString().length;
}

function getCodeMirrorMarkdownEditorForNote(noteEntry) {
    const api = window.PoznoteMarkdownCodeMirror;
    if (!noteEntry || !api || typeof api.isCodeMirrorEditor !== 'function') {
        return null;
    }

    const savedEditor = window._slashCommandSavedEditableElement;
    if (savedEditor && noteEntry.contains(savedEditor) && api.isCodeMirrorEditor(savedEditor)) {
        return savedEditor;
    }

    const activeEditor = document.activeElement && document.activeElement.closest
        ? document.activeElement.closest('.markdown-editor')
        : null;
    if (activeEditor && noteEntry.contains(activeEditor) && api.isCodeMirrorEditor(activeEditor)) {
        return activeEditor;
    }

    const lastActiveEditor = typeof api.getLastActiveEditor === 'function'
        ? api.getLastActiveEditor()
        : null;
    if (lastActiveEditor && noteEntry.contains(lastActiveEditor) && api.isCodeMirrorEditor(lastActiveEditor)) {
        return lastActiveEditor;
    }

    return null;
}

function getCodeMirrorMarkdownCursorPosition(noteEntry) {
    const api = window.PoznoteMarkdownCodeMirror;
    const editor = getCodeMirrorMarkdownEditorForNote(noteEntry);
    if (!api || !editor || typeof api.getSelectionOffsets !== 'function') {
        return null;
    }

    const offsets = api.getSelectionOffsets(editor);
    if (!offsets) return null;

    return Math.max(offsets.start, offsets.end);
}

function getMarkdownCursorPosition(noteEntry, markdownEditor, range) {
    const codeMirrorPosition = getCodeMirrorMarkdownCursorPosition(noteEntry);
    if (codeMirrorPosition !== null) {
        return codeMirrorPosition;
    }

    if (markdownEditor && range && markdownEditor.contains(range.commonAncestorContainer)) {
        return getTextCursorPosition(markdownEditor, range);
    }

    return null;
}


// Insert Excalidraw diagram at cursor position in a note
function insertExcalidrawDiagram() {
    // Capture cursor position IMMEDIATELY before anything else
    // This is crucial for slash commands because the selection might be lost during async save
    let capturedCursorPosition = null;
    const currentNoteIdForPosition = getCurrentNoteId();
    if (currentNoteIdForPosition) {
        const noteEntryForPosition = document.getElementById('entry' + currentNoteIdForPosition);
        // A diagram is embedded in a Markdown note only
        if (noteEntryForPosition && noteEntryForPosition.getAttribute('data-note-type') === 'markdown') {
            let range = null;
            const selection = window.getSelection();
            const markdownEditorForPosition = noteEntryForPosition.querySelector('.markdown-editor');

            capturedCursorPosition = getMarkdownCursorPosition(noteEntryForPosition, markdownEditorForPosition, null);

            // Try to get from slash command saved range first (most reliable for slash menu)
            if (window._slashCommandSavedRange && noteEntryForPosition.contains(window._slashCommandSavedRange.commonAncestorContainer)) {
                range = window._slashCommandSavedRange;
            } else if (selection.rangeCount > 0) {
                range = selection.getRangeAt(0);
            }

            if (capturedCursorPosition === null && range && markdownEditorForPosition && markdownEditorForPosition.contains(range.commonAncestorContainer)) {
                capturedCursorPosition = getMarkdownCursorPosition(noteEntryForPosition, markdownEditorForPosition, range);
            }
        }
    }

    // Check if cursor is in editable note first
    if (!isCursorInEditableNote()) {
        if (typeof window.showCursorWarning === 'function') {
            window.showCursorWarning();
        } else {
            window.showError(
                excaTr('modal_alerts.cursor_warning.message', {}, 'Please click inside the editor before continuing.'),
                excaTr('modal_alerts.cursor_warning.title', {}, 'Cursor Position Required')
            );
        }
        return;
    }

    // Check if the current note has content
    const currentNoteId = getCurrentNoteId();
    if (!currentNoteId) {
        window.showError(
            excaTr('excalidraw.errors.save_before_adding', {}, 'Please save the note before adding diagrams'),
            excaTr('excalidraw.titles.unsaved_note', {}, 'Unsaved note')
        );
        return;
    }

    // Get the current note content
    const noteEntry = document.getElementById('entry' + currentNoteId);
    if (!noteEntry) {
        window.showError(
            excaTr('excalidraw.errors.note_editor_not_found', {}, 'Note editor not found'),
            excaTr('common.error', {}, 'Error')
        );
        return;
    }

    // Show loading spinner
    const spinner = window.showLoadingSpinner(
        excaTr('excalidraw.spinner.saving_note', {}, 'Saving note...'),
        excaTr('excalidraw.spinner.saving_title', {}, 'Saving')
    );

    // Create a unique ID for this diagram
    const diagramId = 'excalidraw-' + Date.now();

    // Save the note and wait for completion
    saveNoteAndWaitForCompletion()
        .then(function (success) {
            if (success) {
                // Note saved successfully
                // Wait a bit more to ensure all handlers complete
                setTimeout(function () {
                    openExcalidrawEditor(diagramId, capturedCursorPosition);
                    // Note: spinner will be closed when page navigates to editor
                }, 300);
            } else {
                // Save failed, close spinner and show error
                if (spinner && spinner.close) {
                    spinner.close();
                }
                if (typeof window.showError === 'function') {
                    window.showError(
                        excaTr('excalidraw.errors.failed_to_save_try_again', {}, 'Failed to save note. Please try again.'),
                        excaTr('ui.alerts.save_error', {}, 'Save Error')
                    );
                }
            }
        })
        .catch(function (error) {
            // Error occurred, close spinner
            if (spinner && spinner.close) {
                spinner.close();
            }
            console.error('Error saving note:', error);
            if (typeof window.showError === 'function') {
                window.showError(
                    excaTr(
                        'excalidraw.errors.error_saving_note_prefix',
                        { error: (error && error.message) ? error.message : excaTr('common.unknown_error', {}, 'Unknown error') },
                        'Error saving note: {{error}}'
                    ),
                    excaTr('ui.alerts.save_error', {}, 'Save Error')
                );
            }
        });
}

// Helper function to save note and wait for completion
function saveNoteAndWaitForCompletion() {
    return new Promise(function (resolve, reject) {
        // Check that noteid is valid
        if (typeof noteid === 'undefined' || noteid === -1 || noteid === '' || noteid === null) {
            reject(new Error('Invalid note ID'));
            return;
        }

        // Check if saveNoteToServer function exists
        if (typeof saveNoteToServer !== 'function') {
            reject(new Error('saveNoteToServer function not available'));
            return;
        }

        // Clear any pending save timeout to avoid conflicts
        if (typeof saveTimeout !== 'undefined' && saveTimeout !== null) {
            clearTimeout(saveTimeout);
            saveTimeout = null;
        }

        // Call the existing save function
        try {
            saveNoteToServer();

            // Wait a bit for the save to complete
            // The save is asynchronous but we can check for indicators
            var checkCount = 0;
            var maxChecks = 20; // 2 seconds max (20 x 100ms)

            var checkInterval = setInterval(function () {
                checkCount++;

                // Check if save completed by looking at indicators
                var saveCompleted = true;

                // Check if there's still a pending save timeout
                if (typeof saveTimeout !== 'undefined' && saveTimeout !== null) {
                    saveCompleted = false;
                }

                // Check if note still needs refresh
                if (typeof notesNeedingRefresh !== 'undefined' &&
                    notesNeedingRefresh.has &&
                    notesNeedingRefresh.has(String(noteid))) {
                    saveCompleted = false;
                }

                // Check if page title still has unsaved indicator
                if (document.title.startsWith('🔴')) {
                    saveCompleted = false;
                }

                if (saveCompleted || checkCount >= maxChecks) {
                    clearInterval(checkInterval);

                    // Clean up indicators to be sure
                    if (typeof saveTimeout !== 'undefined') {
                        clearTimeout(saveTimeout);
                        saveTimeout = null;
                    }

                    if (typeof notesNeedingRefresh !== 'undefined' && notesNeedingRefresh.delete) {
                        notesNeedingRefresh.delete(String(noteid));
                    }

                    if (document.title.startsWith('🔴')) {
                        document.title = document.title.substring(2);
                    }

                    // Clear draft from localStorage
                    try {
                        localStorage.removeItem('poznote_draft_' + noteStorageId(noteid));
                        localStorage.removeItem('poznote_title_' + noteStorageId(noteid));
                        localStorage.removeItem('poznote_tags_' + noteStorageId(noteid));
                    } catch (err) {
                        // Ignore errors
                        console.debug('excalidraw: saveNoteAndWaitForCompletion() failed:', err);
                    }

                    if (checkCount >= maxChecks) {
                        console.warn('Save timeout reached, proceeding anyway');
                    }

                    resolve(true);
                }
            }, 100); // Check every 100ms

        } catch (error) {
            reject(error);
        }
    });
}

// Open Excalidraw editor for a specific diagram
function openExcalidrawEditor(diagramId, cursorPosition = null) {
    // Store the current note context
    const currentNoteId = getCurrentNoteId();
    if (!currentNoteId) {
        window.showError(
            excaTr('excalidraw.errors.save_before_editing', {}, 'Please save the note before editing diagrams'),
            excaTr('excalidraw.titles.unsaved_note', {}, 'Unsaved note')
        );
        return;
    }

    // Get the note entry element to extract cursor position
    const noteEntry = document.getElementById('entry' + currentNoteId);

    // If cursorPosition wasn't passed, try to get it from current selection
    // (a diagram is embedded in a Markdown note only)
    if (cursorPosition === null && noteEntry && noteEntry.getAttribute('data-note-type') === 'markdown') {
        const markdownEditor = noteEntry.querySelector('.markdown-editor');
        cursorPosition = getMarkdownCursorPosition(noteEntry, markdownEditor, null);

        const selection = window.getSelection();
        if (cursorPosition === null && selection.rangeCount > 0) {
            const range = selection.getRangeAt(0);
            if (markdownEditor && markdownEditor.contains(range.commonAncestorContainer)) {
                cursorPosition = getMarkdownCursorPosition(noteEntry, markdownEditor, range);
            }
        }
    }

    // Store diagram context in sessionStorage
    sessionStorage.setItem('excalidraw_context', JSON.stringify({
        noteId: currentNoteId,
        diagramId: diagramId,
        returnUrl: window.location.href,
        cursorPosition: cursorPosition
    }));

    // Redirect to Excalidraw editor with diagram context
    const params = new URLSearchParams({
        diagram_id: diagramId,
        note_id: currentNoteId
    });
    if (selectedWorkspace) {
        params.append('workspace', selectedWorkspace);
    }

    window.location.href = 'excalidraw_editor.php?' + params.toString();
}

// Helper function to get current note ID
function getCurrentNoteId() {
    // Try to get from global noteid variable first (most reliable)
    if (typeof noteid !== 'undefined' && noteid !== -1 && noteid !== null && noteid !== 'search') {
        return noteid;
    }

    // Try to get note ID from URL parameter
    const urlParams = new URLSearchParams(window.location.search);
    const noteId = urlParams.get('note');
    if (noteId) {
        return noteId;
    }

    // Try to get from focused note element
    const focusedNote = document.querySelector('.note-item.focused');
    if (focusedNote) {
        const noteElement = focusedNote.closest('[id^="note"]');
        if (noteElement) {
            return noteElement.id.replace('note', '');
        }
    }

    return null;
}

// Download Excalidraw diagram as PNG image
function downloadExcalidrawImage(noteId) {
    // Get the PNG file path for this note
    let entriesPath = window.userEntriesPath;
    if (!entriesPath) {
        console.error('userEntriesPath is not defined, cannot download Excalidraw image.');
        return;
    }
    const pngPath = `${entriesPath}${noteId}.png`;

    // Check if PNG exists by trying to load it
    const img = new Image();
    img.onload = function () {
        // PNG exists, download it
        downloadImageFromUrl(pngPath, `excalidraw-diagram-${noteId}.png`);
    };
    img.onerror = function () {
        // PNG doesn't exist, show error message
        console.error('Excalidraw PNG not found for note ' + noteId);
        window.showError(
            excaTr('excalidraw.errors.image_not_found', {}, 'Excalidraw image not found. Please open the diagram in the editor and save it first.'),
            excaTr('excalidraw.titles.image_not_found', {}, 'Image not found')
        );
    };
    img.src = pngPath;
}

// Helper function to download image from URL
function downloadImageFromUrl(imageSrc, filename) {
    // Use the same logic as the existing downloadImage function
    const link = document.createElement('a');
    link.href = imageSrc;
    link.download = filename || 'excalidraw-diagram.png';
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}

/**
 * Back from the Excalidraw editor (js/excalidraw-editor.js leaves the note
 * and diagram ids in sessionStorage): scroll the note to the diagram that was
 * being edited, instead of leaving the reader at the top of a long note.
 *
 * The note is still settling when the page loads (Markdown rendering, the
 * tab's own scroll restore, pictures taking their height), so the diagram is
 * looked for and brought into view a few times over the first seconds. The
 * Markdown editor only draws the lines near its viewport: there the block is
 * found in the source and the editor scrolls to it first.
 */
function showReturnedExcalidrawDiagram() {
    var context = null;
    try {
        context = JSON.parse(sessionStorage.getItem('excalidraw_return') || 'null');
        sessionStorage.removeItem('excalidraw_return');
    } catch (e) {
        context = null;
    }
    if (!context || !context.noteId || !context.diagramId) return;
    // A stale entry (the editor tab was closed, the note opened later) is ignored
    if (!context.at || Date.now() - context.at > 60000) return;

    function findDiagram(noteEntry) {
        var found = null;
        Array.prototype.forEach.call(noteEntry.querySelectorAll('.excalidraw-container'), function (container) {
            if (!found && container.id === context.diagramId && container.offsetParent !== null) {
                found = container;
            }
        });
        return found;
    }

    function revealInMarkdownEditor(noteEntry) {
        var api = window.PoznoteMarkdownCodeMirror;
        var editorDiv = noteEntry.querySelector('.markdown-editor');
        if (!api || !editorDiv || editorDiv.offsetParent === null) return;
        if (typeof api.isCodeMirrorEditor !== 'function' || !api.isCodeMirrorEditor(editorDiv)) return;

        var marker = String(api.getValue(editorDiv) || '').indexOf('id="' + context.diagramId + '"');
        if (marker !== -1 && typeof api.revealPos === 'function') {
            api.revealPos(editorDiv, marker, 'center');
        }
    }

    // Vertical only: scrollIntoView() also scrolls every ancestor sideways,
    // and on a phone the <body> scrolls sideways between the list and the
    // note, so it left the screen half on each (inline: 'nearest' only brings
    // the diagram's edge in).
    function scrollIntoViewVertically(el) {
        var scroller = el.parentElement;
        while (scroller && scroller !== document.body && scroller !== document.documentElement) {
            var overflowY = getComputedStyle(scroller).overflowY;
            if ((overflowY === 'auto' || overflowY === 'scroll') && scroller.scrollHeight > scroller.clientHeight) break;
            scroller = scroller.parentElement;
        }
        var rect = el.getBoundingClientRect();
        if (!scroller || scroller === document.body || scroller === document.documentElement) {
            window.scrollBy(0, rect.top + rect.height / 2 - window.innerHeight / 2);
            return;
        }
        var box = scroller.getBoundingClientRect();
        scroller.scrollTop += rect.top + rect.height / 2 - (box.top + scroller.clientHeight / 2);
    }

    function show() {
        var noteEntry = document.getElementById('entry' + context.noteId);
        if (!noteEntry) return;
        // Phone: the note is not on screen until the slide to it is over
        // (scroll=1 from the editor), scrolling inside it now would drag the
        // page sideways with it. A later attempt does it.
        if (window.innerWidth <= 800 && !document.body.classList.contains('note-open')) return;

        var diagram = findDiagram(noteEntry);
        if (!diagram) {
            revealInMarkdownEditor(noteEntry);
            diagram = findDiagram(noteEntry);
        }
        if (diagram) {
            scrollIntoViewVertically(diagram);
        }
    }

    [150, 500, 1000, 1800].forEach(function (delay) {
        setTimeout(show, delay);
    });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', showReturnedExcalidrawDiagram);
} else {
    showReturnedExcalidrawDiagram();
}

// Make functions globally available
window.openExcalidrawNote = openExcalidrawNote;
window.downloadExcalidrawImage = downloadExcalidrawImage;
window.insertExcalidrawDiagram = insertExcalidrawDiagram;
window.openExcalidrawEditor = openExcalidrawEditor;
