// ===========================
// Share / Export menu functionality
// ===========================



// ===========================
// Helper Functions
// ===========================

/**
 * Rewire what lives in #left_col after its innerHTML was swapped for a fresh
 * server render: after a folder action here, and after a workspace switch
 * (refreshLeftColumnForWorkspace() of js/workspaces-create.js). The server
 * renders folders in their default open/closed state, so restoreFolderStates()
 * must run on every swap or the user's choices are lost.
 * @param {{skipKanbanViewRefresh?: boolean}} [options]
 */
function reinitializeLeftColumn(options) {
    options = options || {};
    try {
        if (typeof initializeWorkspaceMenu === 'function') {
            initializeWorkspaceMenu();
        }

        if (window.searchManager) {
            window.searchManager.initializeSearch();
            window.searchManager.ensureAtLeastOneButtonActive();
        }

        if (typeof reinitializeClickableTagsAfterAjax === 'function') {
            reinitializeClickableTagsAfterAjax();
        }

        if (typeof window.initializeNoteClickHandlers === 'function') {
            window.initializeNoteClickHandlers();
        }

        if (typeof setupNoteDragDropEvents === 'function') {
            setupNoteDragDropEvents();
        }

        if (typeof restoreFolderStates === 'function') {
            restoreFolderStates();
        }

        // The drag & drop import overlay lives inside #left_col and
        // was destroyed by the innerHTML swap.
        if (typeof window.reinitializeSidebarFileImportOverlay === 'function') {
            window.reinitializeSidebarFileImportOverlay();
        }

        if (typeof window.reinitializeFavoritesToggle === 'function') {
            window.reinitializeFavoritesToggle();
        }

        // Account rows (js/other-accounts.js): listeners and
        // unfolded states of the rebuilt markup.
        if (typeof window.reinitializeAccountRows === 'function') {
            window.reinitializeAccountRows();
        }

        if (!options.skipKanbanViewRefresh && typeof window.refreshKanbanView === 'function') {
            window.refreshKanbanView();
        }

        // The mini calendar lives inside #left_col: replacing the
        // innerHTML destroyed its DOM and listeners, so rebuild it.
        if (window.MiniCalendar && document.getElementById('mini-calendar')) {
            window.miniCalendar = new window.MiniCalendar();
        }
    } catch (error) {
        console.error('Error reinitializing the notes column:', error);
    }
}
window.reinitializeLeftColumn = reinitializeLeftColumn;

/**
 * Refresh notes list after folder action (share/revoke)
 */
let notesListRefreshCount = 0;
let notesListRefreshShown = 0;

function refreshNotesListAfterFolderAction(folderIdToOpen, options) {
    options = options || {};
    const refreshNumber = ++notesListRefreshCount;

    if (typeof persistFolderStatesFromDOM === 'function') {
        persistFolderStatesFromDOM();
    }

    // After persistFolderStatesFromDOM(), which would write the closed state
    // of the destination back over this
    if (typeof markFolderPathOpen === 'function') {
        markFolderPathOpen(folderIdToOpen);
    }

    const url = new URL(window.location.href);

    return fetch(url.toString(), { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(response => response.text())
        .then(html => {
            // An answer overtaken by the one of a later refresh is older than
            // what is on screen
            if (refreshNumber < notesListRefreshShown) return;

            const parser = new DOMParser();
            const doc = parser.parseFromString(html, 'text/html');
            const newLeftCol = doc.getElementById('left_col');
            const currentLeftCol = document.getElementById('left_col');

            if (newLeftCol && currentLeftCol) {
                notesListRefreshShown = refreshNumber;
                const reopenMenu = typeof window.keepSidebarMenuOpen === 'function'
                    ? window.keepSidebarMenuOpen()
                    : null;

                // The list is what scrolls and it goes with the swap: without
                // this the tree came back at its top (issue #1536)
                const list = currentLeftCol.querySelector('.notes-list-scrollable-content');
                const listScrollTop = list ? list.scrollTop : 0;

                currentLeftCol.innerHTML = newLeftCol.innerHTML;

                reinitializeLeftColumn(options);

                if (typeof window.poznoteMarkDisplayedNoteInTree === 'function') {
                    window.poznoteMarkDisplayedNoteInTree();
                }

                // Once the folders are open again, or there is nothing to scroll back to
                const newList = currentLeftCol.querySelector('.notes-list-scrollable-content');
                if (newList) {
                    newList.scrollTop = listScrollTop;
                }

                if (reopenMenu) reopenMenu();
            }
        })
        .catch(err => {
            console.error('Error during refresh:', err);
        });
}

// ===========================
// Share Menu Functions
// ===========================

/**
 * Create a public share link for a note
 * @param {string} noteId - The note ID
 */
async function createPublicShare(noteId) {
    if (!noteId) return;

    try {
        const theme = (window.__poznoteUserStorage || localStorage).getItem('poznote-theme') || 'light';
        const requestBody = { theme: theme, indexable: 0, access_mode: 'full' };

        // Make API request
        const response = await fetch('/api/v1/notes/' + noteId + '/share', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify(requestBody)
        });

        if (!response.ok) {
            const contentType = response.headers.get('content-type') || '';
            if (contentType.indexOf('application/json') !== -1) {
                const errorData = await response.json();
                throw new Error(errorData.error || ('HTTP ' + response.status));
            }
            throw new Error('HTTP ' + response.status);
        }

        // Parse response
        const contentType = response.headers.get('content-type') || '';
        let data = null;
        if (contentType.indexOf('application/json') !== -1) {
            data = await response.json();
        } else {
            // Not the API's answer (a proxy or login page): its HTML is of
            // no use in a dialog, the status is.
            throw new Error('HTTP ' + response.status);
        }

        // Handle successful response
        if (data && data.url) {
            markShareIconShared(noteId, true);

            closeModal('shareModal');
            openPublicShareModal(noteId);
        } else if (data && data.error) {
            const errorMsg = (window.t ? window.t('index.share_modal.error_prefix', null, 'Error: ') : 'Error: ') + data.error;
            if (typeof showNotificationPopup === 'function') {
                showNotificationPopup(errorMsg, 'error');
            }
        } else {
            const errorMsg = window.t ? window.t('index.share_modal.unknown_error', null, 'Unknown error creating public share') : 'Unknown error creating public share';
            if (typeof showNotificationPopup === 'function') {
                showNotificationPopup(errorMsg, 'error');
            }
        }
    } catch (error) {
        console.error('Error creating public share:', error);
        const errorMsg = (window.t ? window.t('index.share_modal.error_creating', null, 'Error creating public share: ') : 'Error creating public share: ') + error.message;
        if (typeof showNotificationPopup === 'function') {
            showNotificationPopup(errorMsg, 'error');
        }
    }
}

function extractShareTokenFromUrl(url) {
    if (!url) return '';

    try {
        const normalizedUrl = String(url).split('?')[0].replace(/\/+$/, '');
        return decodeURIComponent(normalizedUrl.substring(normalizedUrl.lastIndexOf('/') + 1));
    } catch (error) {
        console.error('Error extracting share token from URL:', error);
        return '';
    }
}

function buildSharedManagementUrl(options) {
    const sharedUrl = new URL('shared.php', window.location.href);
    const workspace = options && options.workspace ? options.workspace : '';

    if (workspace) {
        sharedUrl.searchParams.set('workspace', workspace);
    }

    return sharedUrl.toString();
}

function openSharedManagementPage(options) {
    const targetUrl = buildSharedManagementUrl(options);
    window.location.href = targetUrl;
}

// ===========================
// Share Modal Display
// ===========================

/**
 * Show the modal offering to create a public URL for a note.
 * Notes that are already shared open their settings dialog instead (see
 * openPublicShareModal), so this modal only covers the not-yet-shared case.
 * @param {Object} options - Modal options
 * @param {string} options.noteId - The note ID
 */
function showShareModal(options) {
    // Remove existing if any
    const existing = document.getElementById('shareModal');
    if (existing) existing.parentNode.removeChild(existing);

    // Build modal using same structure and classes as other modals (modal -> modal-content -> modal-buttons)
    const modal = document.createElement('div');
    modal.id = 'shareModal';
    modal.className = 'modal share-modal';
    modal.style.display = 'flex';

    const content = document.createElement('div');
    content.className = 'modal-content share-modal-content';

    // No close (×) icon for the share modal per UX request

    const noteId = options && options.noteId ? options.noteId : null;

    const h3 = document.createElement('h3');
    h3.textContent = window.t ? window.t('index.public_modal.title', null, 'Shared URL') : 'Shared URL';
    content.appendChild(h3);

    const p = document.createElement('p');
    p.textContent = window.t
        ? window.t('index.share_modal.description', null, 'A shared URL creates a public link to this note. Anyone with this link can access the shared version of the note.')
        : 'A shared URL creates a public link to this note. Anyone with this link can access the shared version of the note.';
    content.appendChild(p);

    const buttonsDiv = document.createElement('div');
    buttonsDiv.className = 'modal-buttons share-modal-buttons';

    const createBtn = document.createElement('button');
    createBtn.type = 'button';
    createBtn.className = 'btn-create-share';
    createBtn.textContent = window.t ? window.t('index.share_modal.create_url', null, 'Create url') : 'Create url';
    // create button styled via CSS class
    createBtn.onclick = function () { createPublicShare(noteId); };

    const cancelBtn = document.createElement('button');
    cancelBtn.type = 'button';
    cancelBtn.className = 'btn-cancel';
    cancelBtn.textContent = window.t ? window.t('common.cancel', null, 'Cancel') : 'Cancel';
    cancelBtn.onclick = function () { closeModal('shareModal'); };
    buttonsDiv.appendChild(cancelBtn);
    buttonsDiv.appendChild(createBtn);

    content.appendChild(buttonsDiv);
    modal.appendChild(content);
    document.body.appendChild(modal);
}

// ===========================
// Public Share Management
// ===========================

/**
 * Get existing public share info for a note
 * @param {string} noteId - The note ID
 * @returns {Promise<Object>} Object with { shared: boolean, url?: string, workspace?: string }
 */
async function getPublicShare(noteId) {
    if (!noteId) return { shared: false };
    
    try {
        const response = await fetch('/api/v1/notes/' + noteId + '/share', {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        
        if (!response.ok) return { shared: false };
        
        const contentType = response.headers.get('content-type') || '';
        if (contentType.indexOf('application/json') === -1) return { shared: false };
        
        const data = await response.json();
        if (data && data.url) {
            return { 
                shared: true, 
                url: data.url, 
                workspace: data.workspace || '',
                noteType: data.noteType || 'markdown',
                accessMode: data.accessMode || 'full',
                indexable: !!Number(data.indexable),
                hasPassword: !!data.hasPassword,
                passwordValue: data.passwordValue || '',
                allowedUsers: data.allowed_users || null,
                disabled: !!Number(data.disabled)
            };
        }
        return {
            shared: false,
            noteType: data.noteType || 'markdown',
            accessMode: data.accessMode || 'full',
            workspace: data.workspace || '',
            // { folderId, folderName } of the nearest shared folder holding the note
            sharedViaFolder: data.sharedViaFolder || null
        };
    } catch (error) {
        console.error('Error getting public share:', error);
        return { shared: false };
    }
}

/**
 * Open the share modal for a note (checks existing share first)
 * @param {string} noteId - The note ID
 * @param {Element} [sourceEl] - The clicked element; the toolbar button and the
 *                              tree menu's "Is shared" item carry
 *                              data-shared-via-folder when the note is only
 *                              shared through a shared folder
 */
async function openPublicShareModal(noteId, sourceEl) {
    if (!noteId) return;

    const shareInfo = await getPublicShare(noteId);

    // Already shared: its settings open over the note (#1721)
    if (shareInfo.shared && shareInfo.url) {
        markShareIconShared(noteId, true);
        window.PoznoteShareSettings.show({
            itemType: 'note',
            itemId: noteId,
            itemName: noteTitleForShare(noteId),
            token: extractShareTokenFromUrl(shareInfo.url),
            noteType: shareInfo.noteType,
            protocol: getPreferredPublicUrlProtocol(),
            accessMode: shareInfo.accessMode,
            indexable: shareInfo.indexable,
            hasPassword: shareInfo.hasPassword,
            passwordValue: shareInfo.passwordValue,
            allowedUsers: shareInfo.allowedUsers,
            revoke: {
                isDisabled: shareInfo.disabled,
                onDeleted: function () {
                    // A shared folder holding the note can still expose it
                    getPublicShare(noteId).then(function (info) {
                        markShareIconShared(noteId, !!info.sharedViaFolder);
                    });
                },
                onToggled: function () {}
            },
            onSave: function (updates) {
                return window.PoznoteShareSettings.patchNoteShare(noteId, updates);
            }
        });
        return;
    }

    // No direct share, but an ancestor folder is shared: explain that instead
    // of offering to create another share URL. The server's answer wins over
    // the clicked element's attributes, which can be missing (drop on the
    // Public folder) or stale (folder shared after the page was rendered).
    if (shareInfo.sharedViaFolder) {
        showSharedViaFolderModal(noteId, shareInfo.sharedViaFolder.folderName || '', {
            folderId: shareInfo.sharedViaFolder.folderId,
            workspace: shareInfo.workspace,
            url: shareInfo.sharedViaFolder.url || ''
        });
        return;
    }
    if (sourceEl && sourceEl.getAttribute && sourceEl.getAttribute('data-shared-via-folder') === '1') {
        showSharedViaFolderModal(noteId, sourceEl.getAttribute('data-shared-folder-name') || '');
        return;
    }

    showShareModal({ noteId: noteId });
}

/**
 * Info popup for a note that is shared only because it sits inside a shared folder.
 * Also offers to create a note-specific share link on top of the folder share.
 * @param {string} noteId - The note ID
 * @param {string} folderName - Name of the shared (ancestor) folder
 * @param {Object} [folderShare] - { folderId, workspace, url } of that folder share,
 *                                 enables the "Edit folder share" button; url is
 *                                 the note's public page through the folder token,
 *                                 enables the "Open URL" button
 */
function showSharedViaFolderModal(noteId, folderName, folderShare) {
    window.PoznoteShareSettings.showViaFolderModal({
        folderName: folderName,
        url: (folderShare && folderShare.url) || '',
        onEditFolderShare: folderShare && folderShare.folderId
            ? function () { openPublicFolderShareModal(folderShare.folderId); }
            : null,
        onViewShares: function () {
            openSharedManagementPage({
                workspace: (typeof getSelectedWorkspace === 'function' ? getSelectedWorkspace() : '') || ''
            });
        },
        onCreate: function () { createPublicShare(noteId); }
    });
}

/**
 * Update the visual state of share icon in toolbar
 * @param {string} noteId - The note ID
 * @param {boolean} shared - Whether the note is shared
 */
function markShareIconShared(noteId, shared) {
    try {
        const shareButtons = document.querySelectorAll('.btn-publish');
        shareButtons.forEach(button => {
            // Check if this button's data-note-id matches
            const buttonNoteId = button.getAttribute('data-note-id');
            // Also check onclick for backward compatibility
            const onclick = button.getAttribute('onclick') || '';
            
            if (buttonNoteId === noteId || onclick.includes("openPublicShareModal('" + noteId + "')")) {
                if (shared) {
                    button.classList.add('is-shared');
                } else {
                    button.classList.remove('is-shared');
                }
            }
        });
        // Tree rows: the note actions menu picks its share variant from
        // data-shared on the row's toggle (js/utils-menus.js)
        document.querySelectorAll('.note-actions-toggle[data-note-id="' + noteId + '"]').forEach(toggle => {
            toggle.setAttribute('data-shared', shared ? '1' : '0');
        });
    } catch (error) {
        console.error('Error marking share icon:', error);
    }
}

// ===========================
// Actions Menu Functions
// ===========================


// ===========================
// Folder Sharing Functions
// ===========================

/**
 * Create a public share link for a folder
 * @param {string} folderId - The folder ID
 */
async function createPublicFolderShare(folderId) {
    if (!folderId) return;

    try {
        const theme = (window.__poznoteUserStorage || localStorage).getItem('poznote-theme') || 'light';
        const requestBody = { theme: theme, indexable: 0 };

        // Make API request
        const response = await fetch('/api/v1/folders/' + folderId + '/share', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify(requestBody)
        });

        if (!response.ok) {
            const contentType = response.headers.get('content-type') || '';
            if (contentType.indexOf('application/json') !== -1) {
                const errorData = await response.json();
                throw new Error(errorData.error || ('HTTP ' + response.status));
            }
            throw new Error('HTTP ' + response.status);
        }

        const contentType = response.headers.get('content-type') || '';
        let data = null;
        if (contentType.indexOf('application/json') !== -1) {
            data = await response.json();
        } else {
            // Not the API's answer (a proxy or login page): its HTML is of
            // no use in a dialog, the status is.
            throw new Error('HTTP ' + response.status);
        }

        if (data && data.url) {
            if (typeof closeFolderActionsMenu === 'function') {
                closeFolderActionsMenu(folderId);
            }

            refreshNotesListAfterFolderAction(folderId);
            closeModal('folderShareModal');
            openPublicFolderShareModal(folderId);
        }

    } catch (error) {
        console.error('Failed to create folder share:', error);
        alert(typeof window.t === 'function'
            ? window.t('share_errors.public_folder_create_error', { error: error.message }, 'Failed to create public folder link: ' + error.message)
            : 'Failed to create public folder link: ' + error.message);
    }
}

/**
 * Get existing public share info for a folder
 * @param {string} folderId - The folder ID
 * @returns {Promise<Object>} Object with { shared: boolean, url?: string, workspace?: string }
 */
async function getPublicFolderShare(folderId) {
    try {
        const response = await fetch('/api/v1/folders/' + folderId + '/share', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });

        if (!response.ok) return { shared: false };

        const data = await response.json();
        if (data.success && data.public) {
            const preferredProtocol = getPreferredPublicUrlProtocol();
            return {
                shared: true,
                url: applyProtocolToPublicUrl(data.url, preferredProtocol),
                workspace: data.workspace,
                accessMode: data.accessMode || 'read_only',
                indexable: !!Number(data.indexable),
                hasPassword: !!data.hasPassword,
                passwordValue: data.passwordValue || '',
                allowedUsers: data.allowed_users || null,
                disabled: !!Number(data.disabled)
            };
        }
        return { shared: false, sharedViaFolder: data.sharedViaFolder || null };
    } catch (error) {
        console.error('Failed to get folder share status:', error);
        return { shared: false };
    }
}

/**
 * The name of what is being shared, for the share settings dialog: it shows
 * what the public link leads to, and offers to build the token from it.
 * Empty when the page does not hold the name, and the dialog then shows the
 * address alone, as it always did.
 */
function noteTitleForShare(noteId) {
    var input = document.getElementById('inp' + noteId);
    if (input && typeof input.value === 'string' && input.value.trim() !== '') {
        return input.value.trim();
    }
    var link = document.querySelector('.links_arbo_left[data-note-id="' + noteId + '"]');
    return link ? (link.textContent || '').trim() : '';
}

function folderNameForShare(folderId) {
    var el = document.querySelector('[data-folder-id="' + folderId + '"][data-folder-name]');
    return el ? (el.getAttribute('data-folder-name') || '').trim() : '';
}

/**
 * Open the share modal for a folder (checks existing share first)
 * @param {string} folderId - The folder ID
 */
async function openPublicFolderShareModal(folderId) {
    if (!folderId) return;

    const info = await getPublicFolderShare(folderId);

    // Already shared: its settings open over the page (#1721)
    if (info.shared && info.url) {
        window.PoznoteShareSettings.show({
            itemType: 'folder',
            itemId: folderId,
            itemName: folderNameForShare(folderId),
            token: extractShareTokenFromUrl(info.url),
            protocol: getPreferredPublicUrlProtocol(),
            accessMode: info.accessMode,
            indexable: info.indexable,
            hasPassword: info.hasPassword,
            passwordValue: info.passwordValue,
            allowedUsers: info.allowedUsers,
            revoke: {
                isDisabled: info.disabled,
                onDeleted: function () {
                    refreshNotesListAfterFolderAction(folderId);
                },
                onToggled: function () {}
            },
            onSave: function (updates) {
                return window.PoznoteShareSettings.patchFolderShare(folderId, updates);
            }
        });
        return;
    }

    // Shared through a folder above it: said first, as for a note
    if (info.sharedViaFolder) {
        window.PoznoteShareSettings.showViaFolderModal({
            itemType: 'folder',
            folderName: info.sharedViaFolder.folderName || '',
            url: info.sharedViaFolder.url || '',
            onEditFolderShare: function () { openPublicFolderShareModal(info.sharedViaFolder.folderId); },
            onCreate: function () { createPublicFolderShare(folderId); }
        });
        return;
    }

    showFolderShareModal({ folderId: folderId });
}

// Show the modal offering to create a public URL for a folder.
// Folders that are already shared open their settings dialog instead (see
// openPublicFolderShareModal), so this modal only covers the not-yet-shared case.
function showFolderShareModal(options) {
    const existing = document.getElementById('folderShareModal');
    if (existing) existing.parentNode.removeChild(existing);

    const modal = document.createElement('div');
    modal.id = 'folderShareModal';
    modal.className = 'modal share-modal';
    modal.style.display = 'flex';

    const content = document.createElement('div');
    content.className = 'modal-content share-modal-content';

    const h3 = document.createElement('h3');
    h3.textContent = window.t ? window.t('index.folder_share_modal.title', null, 'Public Folder URL') : 'Public Folder URL';
    content.appendChild(h3);

    const folderId = options && options.folderId ? options.folderId : null;

    const p = document.createElement('p');
    p.textContent = window.t
        ? window.t('index.folder_share_modal.create_description', null, 'A shared URL creates a public link to this folder. Once the URL is created, you will be able to add more options, such as protecting the folder with a password or customizing the share URL.')
        : 'A shared URL creates a public link to this folder. Once the URL is created, you will be able to add more options, such as protecting the folder with a password or customizing the share URL.';
    content.appendChild(p);

    const buttonsDiv = document.createElement('div');
    buttonsDiv.className = 'modal-buttons share-modal-buttons';

    const createBtn = document.createElement('button');
    createBtn.type = 'button';
    createBtn.className = 'btn-primary';
    createBtn.textContent = window.t ? window.t('index.share_modal.create_url', null, 'Create url') : 'Create url';
    createBtn.onclick = function () { createPublicFolderShare(folderId); };

    const cancelBtn = document.createElement('button');
    cancelBtn.type = 'button';
    cancelBtn.className = 'btn-cancel';
    cancelBtn.textContent = window.t ? window.t('common.cancel', null, 'Cancel') : 'Cancel';
    cancelBtn.onclick = function () { closeModal('folderShareModal'); };
    buttonsDiv.appendChild(cancelBtn);
    buttonsDiv.appendChild(createBtn);

    content.appendChild(buttonsDiv);

    modal.appendChild(content);
    document.body.appendChild(modal);
}

// ===========================
// Global API Exports
// ===========================

window.createPublicShare = createPublicShare;
window.getPublicShare = getPublicShare;
window.openPublicShareModal = openPublicShareModal;
window.markShareIconShared = markShareIconShared;

// Folder sharing functions
window.createPublicFolderShare = createPublicFolderShare;
window.getPublicFolderShare = getPublicFolderShare;
window.openPublicFolderShareModal = openPublicFolderShareModal;
window.showFolderShareModal = showFolderShareModal;
