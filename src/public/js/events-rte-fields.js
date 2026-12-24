/**
 * Note editing: title, tags, attachments and links.
 * 
 * Handlers for the fields around the note body, and for clicks on links inside it
 * (internal note references stay in-app, external ones open in a new tab).
 */

// ============================================================================
// TITLE AND TAGS HANDLERS
// ============================================================================

/**
 * Handle input events in note content
 * Updates note ID and marks note as modified
 * @param {Event} e - The input event
 */
function handleNoteEditEvent(e) {
    var target = e.target;

    if (target.classList.contains('css-title')) {
        if (window.updateidhead) {
            window.updateidhead(target);
        }
        triggerNoteSave();
        return;
    }

    // Skip non-note fields
    if (target.classList.contains('searchbar') ||
        target.id === 'search' ||
        target.classList.contains('searchtrash') ||
        target.classList.contains('one_note_title') ||
        target.classList.contains('tags')) {
        return;
    }

    // An edit typed in an editable note entry itself (the entry of a
    // drawing): update the note ID and mark the note as modified
    if (target.classList.contains('noteentry')) {
        var noteIdFromEntry = window.extractNoteIdFromEntry
            ? window.extractNoteIdFromEntry(target)
            : null;

        if (noteIdFromEntry) {
            window.noteid = noteIdFromEntry;
        }

        triggerNoteSave();
    }
}

/**
 * Handle tags input - convert spaces to comma separators
 * @param {Event} e - The keyboard event
 */
function handleTagsKeydown(e) {
    if (e.key === ' ') {
        e.preventDefault();
        e.target.value += ', ';
        triggerNoteSave();
    }
}

/**
 * Save note when title field loses focus
 * @param {Event} e - The blur event
 */
function handleTitleBlur(e) {
    // Update noteid from title input ID before saving
    if (window.updateidhead) {
        window.updateidhead(e.target);
    }
    // Immediate save for title changes (no debounce)
    if (typeof window.saveNoteToServer === 'function') {
        window.saveNoteToServer();
    }
}

/**
 * Save note when tags field loses focus
 * @param {Event} e - The blur event
 */
function handleTagsBlur(e) {
    if (e.target.id && e.target.id.startsWith('tags')) {
        var id = e.target.id.substring(4); // Remove 'tags' prefix
        if (id) {
            window.noteid = id;
        }
    }
    triggerNoteSave();
}

/**
 * Move the caret from a note title down into the body of that same note.
 *
 * Where that is depends on the note: a markdown note writes in the editor
 * inside its .noteentry rather than the element itself, and out of reach while
 * the note shows its preview, and a task list writes in its new-task field.
 * Any other note (a drawing, a shortcut) takes no caret.
 * @param {HTMLElement} titleInput - The .css-title input of the note
 * @returns {boolean} true when the caret left the title
 */
function focusNoteBodyFromTitle(titleInput) {
    var noteId = titleInput && titleInput.id ? titleInput.id.replace(/^inp/, '') : '';
    var noteEntry = noteId ? document.getElementById('entry' + noteId) : null;
    if (!noteEntry) {
        noteEntry = document.querySelector('.noteentry');
    }
    if (!noteEntry) return false;

    var noteType = noteEntry.getAttribute('data-note-type');

    if (noteType === 'markdown') {
        var editorDiv = noteEntry.querySelector('.markdown-editor');
        if (!editorDiv || !editorDiv.getClientRects().length) return false;

        var codeMirror = window.PoznoteMarkdownCodeMirror;
        if (codeMirror && typeof codeMirror.isCodeMirrorEditor === 'function'
            && codeMirror.isCodeMirrorEditor(editorDiv) && typeof codeMirror.focus === 'function') {
            codeMirror.focus(editorDiv);
            return true;
        }

        editorDiv.focus();
        return true;
    }

    if (noteType === 'tasklist') {
        var taskInput = noteEntry.querySelector('.task-input');
        if (!taskInput || taskInput.disabled || !taskInput.getClientRects().length) return false;

        taskInput.focus();
        return true;
    }

    return false;
}

/**
 * Handle title field keyboard shortcuts
 * Enter or Tab: Move to note content, Escape: Blur field
 * @param {Event} e - The keyboard event
 */
function handleTitleKeydown(e) {
    // Tab goes straight to the content, like Enter (discussion #1843): the
    // line under the title is made of buttons (id, dates, counts, info), and
    // Tab would otherwise walk through each of them first. Shift+Tab keeps its
    // usual meaning. When the content takes no caret (a markdown note showing
    // its preview, a drawing), Tab is left to the browser; leaving the field
    // saves it (handleTitleBlur).
    if (e.key === 'Tab' && !e.shiftKey && !e.ctrlKey && !e.altKey && !e.metaKey && !e.isComposing) {
        if (window.updateidhead) {
            window.updateidhead(e.target);
        }
        if (focusNoteBodyFromTitle(e.target)) {
            e.preventDefault();
        }
        return;
    }
    if (e.key === 'Enter') {
        e.preventDefault();
        // Update noteid before saving and moving to content
        if (window.updateidhead) {
            window.updateidhead(e.target);
        }
        // Leaving the field saves it immediately (handleTitleBlur), so only a
        // caret that stays put still needs a save here: sending both made the
        // same note two PATCH calls, the second one on a version the first had
        // just replaced (409).
        if (!focusNoteBodyFromTitle(e.target) && typeof window.saveNoteToServer === 'function') {
            window.saveNoteToServer();
        }
    } else if (e.key === 'Escape') {
        // Update noteid before blur triggers save
        if (window.updateidhead) {
            window.updateidhead(e.target);
        }
        e.target.blur();
    }
}

// ============================================================================
// LINK HANDLERS
// ============================================================================

/**
 * Handle internal note-to-note link navigation
 * @param {string} href - The link URL
 */
function handleInternalNoteLink(href) {
    // Diary links (slash menu "Link to diary entry"): open that day's entry,
    // creating it on first click. diary.php?date= does the same server side
    // for links opened outside the editor (new browser tab, public pages).
    var diaryMatch = /(?:^|\/)diary\.php\?(?:[^#]*&)?date=(\d{4}-\d{2}-\d{2})/.exec(href);
    if (diaryMatch && typeof window.openDiaryEntryForDate === 'function') {
        var diaryWorkspaceMatch = href.match(/[?&]workspace=([^&#]+)/);
        var diaryWorkspace = diaryWorkspaceMatch
            ? decodeURIComponent(diaryWorkspaceMatch[1])
            : (window.selectedWorkspace || '');
        window.openDiaryEntryForDate(diaryMatch[1], diaryWorkspace, function (noteId, workspace, created) {
            if (created && typeof window.refreshNotesListAfterFolderAction === 'function') {
                try { window.refreshNotesListAfterFolderAction(); } catch (e) { /* list refresh is cosmetic */ }
            }
            handleInternalNoteLink('index.php?note=' + noteId + '&workspace=' + encodeURIComponent(workspace || diaryWorkspace));
        });
        return true;
    }

    var noteMatch = href.match(/[?&]note=(\d+)/);
    var workspaceMatch = href.match(/[?&]workspace=([^&#]+)/);

    // A link to a folder ("Link to folder"): index.php?kanban=<id> opens the
    // folder's Kanban board (js/note-reference.js finds its workspace)
    if (!noteMatch) {
        var folderMatch = /(?:^|\/)index\.php\?(?:[^#]*&)?kanban=(\d+)(?:[&#]|$)/.exec(href);
        if (folderMatch && typeof window.navigateToFolder === 'function') {
            window.navigateToFolder(folderMatch[1]);
            return true;
        }
    }

    if (!noteMatch || !noteMatch[1]) return false;

    var targetNoteId = noteMatch[1];

    // The note is shown in the tree once it is on screen, its folders
    // opened and its row selected, when the account follows links
    // (js/utils-folder-tree.js)
    if (typeof window.poznoteRequestTreeRevealFor === 'function') {
        window.poznoteRequestTreeRevealFor('links', 'note', targetNoteId);
    }

    // A link to one section of the note (discussion 1758). The request waits
    // for the note to be on screen, whichever of the loaders below opens it,
    // and travels in the address when the page is reloaded.
    var hashIndex = String(href).indexOf('#');
    var sectionHash = hashIndex >= 0 ? String(href).slice(hashIndex) : '';
    if (sectionHash && typeof window.poznoteRequestSectionFromHref === 'function') {
        window.poznoteRequestSectionFromHref(href, targetNoteId);
    }

    // A link without a workspace may target a note of another workspace:
    // navigateToNote (note-reference.js) looks the workspace up before
    // opening. Its own click handler fires for the same link right after
    // this one and is dropped as a duplicate.
    if (!workspaceMatch && typeof window.navigateToNote === 'function') {
        window.navigateToNote(targetNoteId);
        return true;
    }

    var targetWorkspace = workspaceMatch
        ? decodeURIComponent(workspaceMatch[1])
        : (window.selectedWorkspace || window.getSelectedWorkspace());

    // Navigate to different workspace if needed
    if (targetWorkspace !== window.selectedWorkspace) {
        if (typeof window.saveLastOpenedWorkspace === 'function') {
            window.saveLastOpenedWorkspace(targetWorkspace);
        }
        var url = 'index.php?workspace=' + encodeURIComponent(targetWorkspace) + '&note=' + targetNoteId + sectionHash;
        window.location.href = url;
    } else {
        // Same workspace - open in new tab on desktop, load directly on mobile
        const isMobile = window.innerWidth <= 800;
        if (!isMobile && window.tabManager && typeof window.tabManager.openInNewTab === 'function') {
            window.tabManager.openInNewTab(targetNoteId, null, { insertAfterActive: true });
        } else if (typeof window.loadNoteById === 'function') {
            window.loadNoteById(targetNoteId);
        }
    }

    return true;
}

/**
 * Check if user has selected text within a link
 * @param {HTMLElement} linkElement - The link element
 * @returns {boolean} True if text is selected within the link
 */
function hasTextSelection(linkElement) {
    var selection = window.getSelection();
    if (!selection || selection.isCollapsed) return false;

    var range = selection.getRangeAt(0);
    var selectedText = range.toString();

    return selectedText.length > 0 && range.intersectsNode(linkElement);
}

/**
 * Handle clicks on links in notes
 * Allows editing link text when selected, otherwise follows the link
 */
function setupLinkClickHandling() {
    // A link that would run in this page instead of going somewhere is not
    // followed (the sanitizers do not let one through; this is the last place
    // it could be acted on). Looked for around the target and not on it alone:
    // a click on the bold text of a link lands on the <b>, which the handler
    // below leaves to the browser.
    document.addEventListener('click', function (e) {
        var link = e.target.closest && e.target.closest('.noteentry a[href]');
        if (link && /^\s*(?:javascript|vbscript|data):/i.test(String(link.href))) {
            e.preventDefault();
            e.stopPropagation();
        }
    }, true);

    document.body.addEventListener('click', function (e) {
        if (e.target.tagName !== 'A' || !e.target.closest('.noteentry')) return;

        e.preventDefault();

        // User has selected text in the link: keep the selection instead of
        // following the link
        if (hasTextSelection(e.target)) return;

        // Try to handle as internal note link
        var href = e.target.href;
        if (handleInternalNoteLink(href)) return;

        // A draw.io attachment opens in the diagram viewer (js/drawio-preview.js)
        if (typeof window.poznoteFollowAttachmentLink === 'function' &&
            window.poznoteFollowAttachmentLink(href, e.target.textContent)) return;

        // External link - open in new tab
        window.open(href, '_blank');
    });

    setupLinkMiddleClickHandling();
}

/**
 * Middle click on a link of a note opens it in a new tab (#1784)
 *
 * A note is editable, and a browser does not follow a link inside an editing
 * host: Chrome did nothing, and on Linux Firefox (and Chrome) pasted the
 * primary selection where the link was. Covers the preview of a Markdown
 * note, its Live preview / Rich text views (a drawn link carries
 * data-live-href there, it is not an <a>) and the tasks of a task list, all
 * of which live in .noteentry.
 */
function setupLinkMiddleClickHandling() {
    // When the last middle press on a link happened, for the paste guard
    var lastMiddlePressOnLink = 0;

    function linkUnderMiddleButton(e) {
        if (e.button !== 1) return null;
        var target = e.target && e.target.nodeType === 1 ? e.target : (e.target && e.target.parentElement);
        if (!target || !target.closest('.noteentry')) return null;
        return target.closest('a[href], [data-live-href]');
    }

    // Pressing: no caret move, no autoscroll (Windows), no paste set up
    document.addEventListener('mousedown', function (e) {
        if (!linkUnderMiddleButton(e)) return;
        lastMiddlePressOnLink = Date.now();
        e.preventDefault();
    }, true);

    // Releasing: this is where Chrome on Linux pastes the primary selection
    document.addEventListener('mouseup', function (e) {
        if (linkUnderMiddleButton(e)) e.preventDefault();
    }, true);

    document.addEventListener('auxclick', function (e) {
        var link = linkUnderMiddleButton(e);
        if (!link) return;
        e.preventDefault();
        e.stopPropagation();

        var href = link.tagName === 'A' ? link.href : link.getAttribute('data-live-href');
        if (!href || /^\s*(?:javascript|vbscript|data):/i.test(String(href))) return;
        // An internal note link opens the note in the new tab too, as the
        // browser would do with a link outside the editor
        window.open(href, '_blank', 'noopener');
    }, true);

    // Belt and braces: a browser that pastes anyway still fires a paste
    // event, which must not reach the note's paste handlers
    document.addEventListener('paste', function (e) {
        if (!lastMiddlePressOnLink || Date.now() - lastMiddlePressOnLink > 1000) return;
        lastMiddlePressOnLink = 0;
        if (!e.target || !e.target.closest || !e.target.closest('.noteentry')) return;
        e.preventDefault();
        e.stopImmediatePropagation();
    }, true);
}
