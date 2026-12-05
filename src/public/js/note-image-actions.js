/**
 * Image actions inside a note.
 * 
 * What the image menu does to the note: deleting (including the underlying attachment),
 * toggling borders and resizing by drag. The images are written in the note's Markdown
 * source, so these defer to the js/markdown-*.js modules that edit it.
 */

/**
 * Delete an image (works for both Excalidraw and regular images)
 */
function deleteImage(img) {
    if (!img) return;

    // Show confirmation modal
    if (typeof window.modalAlert !== 'undefined' && typeof window.modalAlert.confirm === 'function') {
        window.modalAlert.confirm(
            (window.t ? window.t('editor.images.delete_confirm.message', {}, 'Are you sure you want to delete this image? This action cannot be undone.') : 'Are you sure you want to delete this image? This action cannot be undone.'),
            (window.t ? window.t('editor.images.delete_confirm.title', {}, 'Delete Image') : 'Delete Image')
        ).then(function (confirmed) {
            if (confirmed) {
                performImageDeletion(img);
            }
        });
    } else {
        // Fallback to native confirm if modal not available
        if (confirm(window.t ? window.t('editor.images.delete_confirm.message', {}, 'Are you sure you want to delete this image? This action cannot be undone.') : 'Are you sure you want to delete this image? This action cannot be undone.')) {
            performImageDeletion(img);
        }
    }
}

/**
 * Perform the actual image deletion
 */
function performImageDeletion(img) {
    if (!img) return;

    try {
        // Only an image written in a Markdown source can be deleted: the
        // source is the note
        if (!isSourceBackedMarkdownImage(img)) return;

        const markdownNoteEntry = img.closest('.noteentry');
        const markdownNoteIdMatch = markdownNoteEntry?.id.match(/entry(\d+)/);
        const markdownNoteId = markdownNoteIdMatch ? markdownNoteIdMatch[1] : null;

        if (deleteSourceBackedMarkdownImage(img)) {
            deleteImageAttachmentIfOwnedByNote(img, markdownNoteId);
        }
    } catch (error) {
        console.warn('Error deleting image:', error);
    }
}

function deleteImageAttachmentIfOwnedByNote(img, expectedNoteId) {
    const src = img ? img.getAttribute('src') : '';
    if (!src) return;

    const attachmentMatch = src.match(/\/api\/v1\/notes\/(\d+)\/attachments\/([a-fA-F0-9_-]+)/);
    if (!attachmentMatch) return;

    const noteId = attachmentMatch[1];
    const attachmentId = attachmentMatch[2];
    const noteEntry = img.closest('.noteentry');
    const noteIdMatch = noteEntry?.id.match(/entry(\d+)/);
    const activeNoteId = expectedNoteId || (noteIdMatch ? noteIdMatch[1] : null);

    if (!activeNoteId || noteId !== activeNoteId) return;

    if (typeof window.deleteAttachment === 'function') {
        const oldNoteId = window.currentNoteIdForAttachments;
        window.currentNoteIdForAttachments = noteId;
        window.deleteAttachment(attachmentId);
        window.currentNoteIdForAttachments = oldNoteId;
        return;
    }

    const formData = new FormData();
    formData.append('action', 'delete');
    formData.append('note_id', noteId);
    formData.append('attachment_id', attachmentId);
    if (typeof window.selectedWorkspace !== 'undefined' && window.selectedWorkspace) {
        formData.append('workspace', window.selectedWorkspace);
    }
    fetch('/api/v1/notes/' + noteId + '/attachments', { method: 'POST', body: formData });
}

// In the preview, or in the Markdown editor's live rendering, which shows a
// diagram through the same markup and a picture with the same index
// (build/markdown-editor/src/main.js and live-preview.js)
function isSourceBackedMarkdownImage(img) {
    return !!(img && (img.closest('.markdown-preview') || img.closest('.markdown-excalidraw-render') || img.classList.contains('cm-live-image')) && (
        img.hasAttribute('data-markdown-image-index') ||
        !!img.closest('.excalidraw-container[data-markdown-excalidraw-index]')
    ));
}

function toggleSourceBackedMarkdownImageBorder(img, borderClass) {
    if (!isSourceBackedMarkdownImage(img)) {
        return false;
    }

    if (img.closest('.excalidraw-container[data-markdown-excalidraw-index]')) {
        if (typeof window.toggleMarkdownExcalidrawImageBorder === 'function') {
            return window.toggleMarkdownExcalidrawImageBorder(img, borderClass);
        }

        console.warn('Markdown Excalidraw image border toggle is not available.');
        return false;
    }

    if (typeof window.toggleMarkdownImageBorder === 'function') {
        return window.toggleMarkdownImageBorder(img, borderClass);
    }

    console.warn('Markdown image border toggle is not available.');
    return false;
}

function resizeSourceBackedMarkdownImage(img, width) {
    if (!isSourceBackedMarkdownImage(img)) {
        return false;
    }

    if (img.closest('.excalidraw-container[data-markdown-excalidraw-index]')) {
        if (typeof window.resizeMarkdownExcalidrawImage === 'function') {
            return window.resizeMarkdownExcalidrawImage(img, width);
        }

        console.warn('Markdown Excalidraw image resize is not available.');
        return false;
    }

    if (typeof window.resizeMarkdownImage === 'function') {
        return window.resizeMarkdownImage(img, width);
    }

    console.warn('Markdown image resize is not available.');
    return false;
}

function deleteSourceBackedMarkdownImage(img) {
    if (!isSourceBackedMarkdownImage(img)) {
        return false;
    }

    if (img.closest('.excalidraw-container[data-markdown-excalidraw-index]')) {
        if (typeof window.deleteMarkdownExcalidrawImage === 'function') {
            return window.deleteMarkdownExcalidrawImage(img);
        }

        console.warn('Markdown Excalidraw image delete is not available.');
        return false;
    }

    if (typeof window.deleteMarkdownImage === 'function') {
        return window.deleteMarkdownImage(img);
    }

    console.warn('Markdown image delete is not available.');
    return false;
}

/**
 * The link the image menu can edit on an image: { url } (url null when the
 * image has none), or null when it cannot edit one there
 */
function getEditableImageLink(img) {
    if (!isSourceBackedMarkdownImage(img) || img.closest('.excalidraw-container')) return null;
    // A note the viewer may edit: not locked, not held by someone else, not
    // in a workspace shared read-only (the rule of js/attachments.js)
    if (img.closest('.notecard[data-note-locked="1"]')) return null;
    if (document.body && document.body.classList.contains('shared-workspace-readonly')) return null;
    const entry = img.closest('.noteentry');
    const noteId = entry && entry.id ? entry.id.replace('entry', '') : '';
    if (noteId && typeof window.isNoteEditingLocked === 'function' && window.isNoteEditingLocked(noteId)) return null;
    return typeof window.getMarkdownImageLink === 'function' ? window.getMarkdownImageLink(img) : null;
}

/**
 * The dialog that asks for the address of an image's link, built once
 */
function getImageLinkModal() {
    let modal = document.getElementById('imageLinkModal');
    if (modal) return modal;

    const t = window.t || ((key, params, fallback) => fallback);
    modal = document.createElement('div');
    modal.id = 'imageLinkModal';
    modal.className = 'modal';
    modal.style.display = 'none';
    modal.innerHTML = `
        <div class="modal-content">
            <div class="modal-header">
                <h3 id="imageLinkModalTitle"></h3>
            </div>
            <div class="modal-body">
                <label for="imageLinkModalInput" class="image-link-modal-label"></label>
                <input type="url" id="imageLinkModalInput" autocomplete="off" spellcheck="false">
                <p class="image-link-modal-help"></p>
            </div>
            <div class="modal-buttons">
                <button type="button" class="btn btn-cancel" data-image-link-action="cancel"></button>
                <button type="button" class="btn btn-primary" data-image-link-action="save"></button>
            </div>
        </div>
    `;
    modal.querySelector('.image-link-modal-label').textContent = t('image_menu.link_modal.url_label', null, 'Enter URL:');
    modal.querySelector('#imageLinkModalInput').placeholder = t('image_menu.link_modal.url_placeholder', null, 'https://www.example.com');
    modal.querySelector('.image-link-modal-help').textContent = t('image_menu.link_modal.description', null, 'A click on the image opens this link in a new tab.');
    modal.querySelector('[data-image-link-action="cancel"]').textContent = t('common.cancel', null, 'Cancel');
    modal.querySelector('[data-image-link-action="save"]').textContent = t('common.save', null, 'Save');
    document.body.appendChild(modal);

    const input = modal.querySelector('#imageLinkModalInput');
    modal.addEventListener('click', function (e) {
        const button = e.target.closest('[data-image-link-action]');
        if (button) {
            closeImageLinkModal(button.getAttribute('data-image-link-action') === 'save');
        } else if (e.target === modal) {
            closeImageLinkModal(false);
        }
    });
    input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.isComposing) {
            e.preventDefault();
            closeImageLinkModal(true);
        }
    });
    modal.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            e.preventDefault();
            e.stopPropagation();
            closeImageLinkModal(false);
        }
    });

    return modal;
}

let imageLinkModalCallback = null;

function closeImageLinkModal(save) {
    const modal = document.getElementById('imageLinkModal');
    if (!modal) return;
    const callback = imageLinkModalCallback;
    const value = modal.querySelector('#imageLinkModalInput').value.trim();
    imageLinkModalCallback = null;
    modal.style.display = 'none';
    if (save && callback) callback(value);
}

/**
 * Ask for an address and put the image in a link to it, or change the address
 * of the link it has. The link is written in the note's Markdown source.
 */
function addOrEditImageLink(img) {
    const link = getEditableImageLink(img);
    if (!link) return;

    const t = window.t || ((key, params, fallback) => fallback);
    const modal = getImageLinkModal();
    modal.querySelector('#imageLinkModalTitle').textContent = link.url
        ? t('image_menu.link_modal.title_edit', null, 'Edit image link')
        : t('image_menu.link_modal.title_add', null, 'Add link to image');
    const input = modal.querySelector('#imageLinkModalInput');
    input.value = link.url ? decodeImageLinkForDisplay(link.url) : '';

    imageLinkModalCallback = function (value) {
        if (!value) {
            // An emptied address takes the link away
            if (link.url) removeImageLink(img);
            return;
        }
        const url = typeof window.withDefaultLinkScheme === 'function' ? window.withDefaultLinkScheme(value) : value;
        const destination = typeof window.normalizeMarkdownLinkDestination === 'function'
            ? window.normalizeMarkdownLinkDestination(url)
            : '';
        if (!destination) {
            if (typeof window.showNotificationPopup === 'function') {
                window.showNotificationPopup(t('slash_menu.invalid_url', null, 'Invalid URL'), 'error');
            }
            return;
        }
        window.setMarkdownImageLink(img, destination);
    };

    modal.style.display = 'flex';
    try { input.focus({ preventScroll: true }); } catch (e) { input.focus(); }
    input.select();
}

/**
 * The address shown in the dialog: the spaces and parentheses that were
 * encoded to be written in Markdown are shown as typed
 */
function decodeImageLinkForDisplay(url) {
    return String(url).replace(/%(20|28|29|3C|3E)/gi, function (match) {
        try { return decodeURIComponent(match); } catch (e) { return match; }
    });
}

/**
 * Take an image out of its link, the image itself staying as it is
 */
function removeImageLink(img) {
    const link = getEditableImageLink(img);
    if (!link || !link.url) return;
    window.setMarkdownImageLink(img, '');
}

/**
 * Toggle a 1px gray border around an image
 */
function toggleImageBorder(img) {
    if (!img) return;

    try {
        toggleSourceBackedMarkdownImageBorder(img, 'img-with-border');
    } catch (error) {
        console.warn('Error toggling image border:', error);
    }
}

/**
 * Toggle a 1px gray border around an image without padding
 */
function toggleImageBorderNoPadding(img) {
    if (!img) return;

    try {
        toggleSourceBackedMarkdownImageBorder(img, 'img-with-border-no-padding');
    } catch (error) {
        console.warn('Error toggling image border without padding:', error);
    }
}

/**
 * Enable resize mode for an image with a handle in the bottom-right corner
 */
function enableImageResize(img) {
    if (!img) return;

    // Called again for an image that already wears one (after a drag, or when
    // a redraw puts the handles back): an image that already has its own is
    // left alone.
    const wrapperAlready = img.parentElement;
    if (wrapperAlready
        && wrapperAlready.classList.contains('image-resize-wrapper')
        && wrapperAlready.querySelector('.image-resize-handle')) {
        return;
    }

    // Create resize handle
    const resizeHandle = document.createElement('div');
    resizeHandle.className = 'image-resize-handle';
    // The arrow is drawn by the stylesheet (--pz-icon-resize-diagonal), the
    // same one the pointer shows and an embed handle wears: a text glyph came
    // out differently in every font.
    resizeHandle.setAttribute('aria-hidden', 'true');

    // Nothing is written on the picture itself: the handle is laid out by the
    // line under it, not positioned against it. The width the drag ends on is
    // what goes into the Markdown source.

    // Create a wrapper if the image doesn't have one OR if parent doesn't have the resize wrapper class
    let wrapper = img.parentElement;
    if (!wrapper || !wrapper.classList.contains('image-resize-wrapper')) {
        wrapper = document.createElement('div');
        wrapper.className = 'image-resize-wrapper';
        wrapper.style.position = 'relative';
        wrapper.style.display = 'inline-block';
        wrapper.style.maxWidth = '100%';
        img.parentNode.insertBefore(wrapper, img);
        wrapper.appendChild(img);
    } else {
        // Ensure wrapper has proper positioning even if it already exists
        wrapper.style.position = 'relative';
        wrapper.style.display = 'inline-block';
    }

    // On its own line under the picture, where an embed carries it too: a
    // badge over the bottom right corner hides a piece of what it is resizing.
    let grip = wrapper.querySelector(':scope > .image-resize-grip');
    if (!grip) {
        grip = document.createElement('div');
        grip.className = 'image-resize-grip';
        grip.setAttribute('data-embed-resize-grip', '1');
        grip.setAttribute('contenteditable', 'false');
        wrapper.appendChild(grip);
    }
    grip.appendChild(resizeHandle);

    let isResizing = false;
    let startX = 0;
    let startWidth = 0;
    let activeTouchId = null;
    const minResizeWidth = 50;

    function setImageResizeInProgress(isActive) {
        window.isImageResizeInProgress = isActive;
    }

    function cleanupImageResizeListeners() {
        document.removeEventListener('mousemove', handleImageResizeMove);
        document.removeEventListener('touchmove', handleImageResizeMove);
        document.removeEventListener('mouseup', finishImageResize);
        document.removeEventListener('touchend', finishImageResize);
        document.removeEventListener('touchcancel', finishImageResize);
    }

    resizeHandle._cleanupImageResize = function () {
        setImageResizeInProgress(false);
        cleanupImageResizeListeners();
    };

    function findActiveTouch(touchList) {
        if (!touchList || touchList.length === 0) {
            return null;
        }

        if (activeTouchId === null) {
            return touchList[0];
        }

        for (let i = 0; i < touchList.length; i++) {
            if (touchList[i].identifier === activeTouchId) {
                return touchList[i];
            }
        }

        return null;
    }

    function getResizeClientX(e) {
        const activeTouch = findActiveTouch(e.touches) || findActiveTouch(e.changedTouches);
        if (activeTouch) {
            return activeTouch.clientX;
        }

        return typeof e.clientX === 'number' ? e.clientX : null;
    }

    function eventIncludesActiveTouch(e) {
        if (activeTouchId === null || !e.changedTouches || e.changedTouches.length === 0) {
            return true;
        }

        return !!findActiveTouch(e.changedTouches);
    }

    function applyResizeWidth(clientX) {
        const deltaX = clientX - startX;
        const newWidth = Math.max(minResizeWidth, startWidth + deltaX);

        img.style.width = newWidth + 'px';
        img.style.height = 'auto';
        img.setAttribute('width', Math.round(newWidth));

        // Update wrapper size
        wrapper.style.width = newWidth + 'px';
    }

    let resizeOverlay = null;

    function startImageResize(e) {
        if (e.type === 'mousedown' && e.button !== 0) {
            return;
        }

        e.preventDefault();
        e.stopPropagation();

        const clientX = getResizeClientX(e);
        if (clientX === null) {
            return;
        }

        isResizing = true;
        activeTouchId = e.touches && e.touches.length ? e.touches[0].identifier : null;
        startX = clientX;
        startWidth = img.offsetWidth;
        setImageResizeInProgress(true);

        // The cursor comes from --pz-cursor-resize-diagonal, the one an embed
        // grip uses too (css/misc.css): a class, because it has to beat the
        // cursor every element under the pointer carries of its own.
        // A picture is draggable: without something over it, the browser starts
        // its own drag on the first move and the gesture never ends, leaving
        // the image stuck at whatever width it had reached.
        if (!resizeOverlay) {
            resizeOverlay = document.createElement('div');
            resizeOverlay.className = 'pz-resize-overlay';
            document.body.appendChild(resizeOverlay);
        }

        document.body.classList.add('pz-resizing');
        document.body.style.userSelect = 'none';

        // Mark as modified on actual resize start too
        if (typeof window.markNoteAsModified === 'function') {
            window.markNoteAsModified();
        }
    }

    function handleImageResizeMove(e) {
        if (!isResizing) return;

        e.preventDefault();
        e.stopPropagation();

        const clientX = getResizeClientX(e);
        if (clientX === null) {
            return;
        }

        applyResizeWidth(clientX);
    }

    function finishImageResize(e) {
        if (!isResizing) return;
        if (e && !eventIncludesActiveTouch(e)) return;

        if (e) {
            e.preventDefault();
            e.stopPropagation();
        }

        isResizing = false;
        activeTouchId = null;
        resizeHandle._cleanupImageResize();
        if (resizeOverlay) {
            resizeOverlay.remove();
            resizeOverlay = null;
        }
        document.body.classList.remove('pz-resizing');
        document.body.style.userSelect = '';

        // Save the final width
        const finalWidth = Math.round(img.offsetWidth);
        img.setAttribute('width', finalWidth);
        img.style.width = finalWidth + 'px';
        img.removeAttribute('height'); // Let browser calculate height from aspect ratio

        // Clean up: remove the handle and the line it rides on
        if (resizeHandle && resizeHandle.parentNode) {
            resizeHandle.remove();
        }
        const gripLine = img.parentElement
            ? img.parentElement.querySelector(':scope > .image-resize-grip')
            : null;
        if (gripLine) {
            gripLine.remove();
        }

        // Clean up: remove the wrapper but preserve the image with its new size
        const currentWrapper = img.parentElement;
        if (currentWrapper && currentWrapper.classList.contains('image-resize-wrapper')) {
            const parent = currentWrapper.parentNode;
            if (parent) {
                parent.insertBefore(img, currentWrapper);
                parent.removeChild(currentWrapper);
            }
        }

        // The drag took the handle and its wrapper away; the picture is still
        // the one being resized, so it gets them straight back. A click
        // somewhere else is what puts them away.
        setTimeout(function () {
            enableImageResize(img);
        }, 0);

        // The width is written into the Markdown source, which is the note
        resizeSourceBackedMarkdownImage(img, finalWidth);
    }

    resizeHandle.addEventListener('mousedown', startImageResize);
    resizeHandle.addEventListener('touchstart', startImageResize, { passive: false });
    document.addEventListener('mousemove', handleImageResizeMove);
    document.addEventListener('touchmove', handleImageResizeMove, { passive: false });
    document.addEventListener('mouseup', finishImageResize);
    document.addEventListener('touchend', finishImageResize, { passive: false });
    document.addEventListener('touchcancel', finishImageResize, { passive: false });

    // It came from the menu, it goes when the reader looks elsewhere.
    setTimeout(() => {
        document.addEventListener('click', function closeResize(e) {
            if (wrapper.contains(e.target) || e.target === resizeHandle) return;
            if (isResizing) return;

            const line = wrapper.querySelector(':scope > .image-resize-grip');
            if (line) line.remove();
            resizeHandle.remove();
            resizeHandle._cleanupImageResize();

            // The wrapper only held the handle up.
            const holder = wrapper.parentNode;
            if (holder && wrapper.classList.contains('image-resize-wrapper')) {
                while (wrapper.firstChild) {
                    holder.insertBefore(wrapper.firstChild, wrapper);
                }
                holder.removeChild(wrapper);
            }
            document.removeEventListener('click', closeResize);
        });
    }, 10);
}

/**
 * Put the handle back on the images that are wearing one.
 *
 * A picture only has one while its owner asked for it, through Resize in the
 * image menu, and until they click somewhere else: a badge under every image
 * of every note was more furniture than help. This is only for the redraws
 * that would otherwise drop a handle in use (a Markdown preview is thrown
 * away and drawn again).
 *
 * The handle and the wrapper it needs are editor furniture, never part of the
 * note: they live in what the page renders from the note's Markdown source,
 * which is what gets saved.
 *
 * @param {Document|HTMLElement} [root]
 */
function refreshImageResizeHandles(root) {
    const scope = (root && typeof root.querySelectorAll === 'function') ? root : document;
    const images = scope.querySelectorAll('.noteentry .image-resize-wrapper > img');

    for (let i = 0; i < images.length; i++) {
        const img = images[i];
        const note = img.closest('.noteentry');
        if (!note) continue;
        // Whether the note takes an edit is left to the stylesheet, which hides
        // the handle otherwise: the editable flag is set after the note is in
        // the page, so asking for it here would be asking too early, and the
        // handle would be missing exactly on the first paint.
        // Not the pictures the editor draws for itself.
        if (img.closest('.excalidraw-container, .tasklist-embed, .note-embed, .image-uploading-placeholder')) continue;
        if (img.classList.contains('image-uploading-placeholder')) continue;

        enableImageResize(img);
    }
}

window.poznoteRefreshImageResizeHandles = refreshImageResizeHandles;

// Initialize image click handlers when this script loads
(function initImageHandlers() {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', reinitializeImageClickHandlers);
    } else {
        reinitializeImageClickHandlers();
    }
})();

window.invalidateNoteDomCache = invalidateNoteDomCache;
