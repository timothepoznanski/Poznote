// Main initialization script
// This file coordinates initialization of all modules

document.addEventListener('DOMContentLoaded', function () {

    // Initialize page configuration first (sets window.isAdmin, etc.)
    if (typeof window.initializePageConfig === 'function') {
        window.initializePageConfig();
    }

    // Initialize global variables and workspaces
    initializeWorkspaces();

    // Initialize the user interface
    initializeWorkspaceMenu();
    initializeBrowserHistory();

    // Initialize all event systems
    // Note editing (title and tags, links, focus)
    if (typeof setupNoteEditingEvents === 'function') setupNoteEditingEvents();
    if (typeof setupLinkEvents === 'function') setupLinkEvents();
    if (typeof setupFocusEvents === 'function') setupFocusEvents();

    // Drag & drop system (files, notes, folders)
    if (typeof setupDragDropEvents === 'function') setupDragDropEvents();
    if (typeof setupNoteDragDropEvents === 'function') setupNoteDragDropEvents();
    if (typeof setupFolderDragDropEvents === 'function') setupFolderDragDropEvents();

    // Navigation system (note-to-note navigation, history)
    if (typeof initializeAutoSaveSystem === 'function') initializeAutoSaveSystem();
    if (typeof setupPageUnloadWarning === 'function') setupPageUnloadWarning();

    // Text selection and formatting toolbar
    if (typeof initTextSelectionHandlers === 'function') initTextSelectionHandlers();

    // Chrome fix: Convert <audio> elements to iframes inside the editor's contenteditable
    if (typeof window.convertNoteAudioToIframes === 'function') {
        window.convertNoteAudioToIframes();
    }

    // Fix existing audio iframes to use audio_player.php
    if (typeof window.fixAudioIframes === 'function') {
        window.fixAudioIframes();
    }

    // Initialize automatic update checking (once per day, for admin users only)
    checkForUpdatesAutomatic();

    // Folder states the server cannot know yet, or kept by this browser
    restoreFolderStates();

    // Restore open folders after returning from create.php
    // toggleCreateMenu saves open folder IDs to sessionStorage before navigating away.
    try {
        var _createFlowFolders = sessionStorage.getItem('poznote_create_open_folders');
        if (_createFlowFolders) {
            sessionStorage.removeItem('poznote_create_open_folders');
            var _openIds = JSON.parse(_createFlowFolders);
            if (Array.isArray(_openIds)) {
                _openIds.forEach(function (folderId) {
                    var fc = document.getElementById(folderId);
                    if (!fc) return;
                    fc.style.display = 'block';
                    if (typeof rememberFolderOpenState === 'function') {
                        rememberFolderOpenState(folderId, true);
                    } else {
                        localStorage.setItem('folder_' + folderId, 'open');
                    }
                    var nameEl = document.querySelector('.folder-name[data-folder-dom-id="' + folderId + '"]');
                    var toggleEl = nameEl ? nameEl.closest('.folder-toggle') : null;
                    var icon = toggleEl ? toggleEl.querySelector('.folder-icon') : null;
                    if (icon && icon.getAttribute('data-custom-icon') !== 'true') {
                        var header = nameEl ? nameEl.closest('.folder-header') : null;
                        if (!header || header.getAttribute('data-folder') !== 'Favorites') {
                            icon.classList.remove('lucide-folder');
                            icon.classList.add('lucide-folder-open');
                        }
                    }
                });
            }
        }
    } catch (e) {
        console.debug('main: failed:', e);
    }

    if (typeof window.updateToggleAllFoldersButton === 'function') {
        window.updateToggleAllFoldersButton();
    }

    // Initialize Excalidraw border preferences
    if (typeof applyExcalidrawBorderPreferences === 'function') {
        applyExcalidrawBorderPreferences();

        // Re-apply border preferences when window gets focus (after returning from settings)
        window.addEventListener('focus', function () {
            applyExcalidrawBorderPreferences();
        });
    }

    // Initialize regular image border preferences
    if (typeof applyRegularImageBorderPreferences === 'function') {
        applyRegularImageBorderPreferences();

        // Re-apply border preferences when window gets focus (after returning from settings)
        window.addEventListener('focus', function () {
            applyRegularImageBorderPreferences();
        });
    }

});

// Global functions available for HTML (compatibility)
window.saveNoteImmediately = saveNoteToServer;
window.deleteNote = deleteNote;
window.toggleFavorite = toggleFavorite;
window.toggleFolderFavorite = toggleFolderFavorite;
window.toggleNoteOffline = toggleNoteOffline;
window.toggleFolderOffline = toggleFolderOffline;
window.duplicateNote = duplicateNote;
window.toggleNoteMenu = toggleNoteMenu;
window.toggleWorkspaceMenu = toggleWorkspaceMenu;
window.switchToWorkspace = switchToWorkspace;
window.showAttachmentDialog = showAttachmentDialog;
window.uploadAttachment = uploadAttachment;
window.downloadAttachment = downloadAttachment;
window.deleteAttachment = deleteAttachment;
window.closeModal = closeModal;
window.showNotificationPopup = showNotificationPopup;
window.showContactPopup = showContactPopup;
window.closeContactModal = closeContactModal;
window.newFolder = newFolder;
window.deleteFolder = deleteFolder;
window.duplicateFolder = duplicateFolder;
window.archiveFolder = archiveFolder;
window.downloadFolder = downloadFolder;
window.executeDeleteFolder = executeDeleteFolder;
window.showDeleteFolderModal = showDeleteFolderModal;
window.selectFolder = selectFolder;
window.toggleFolder = toggleFolder;
window.toggleAllFolders = toggleAllFolders;
window.updateToggleAllFoldersButton = updateToggleAllFoldersButton;
window.revealFolderInTree = revealFolderInTree;
window.restoreFolderStates = restoreFolderStates;
window.persistFolderStatesFromDOM = persistFolderStatesFromDOM;
window.showNewWorkspacePrompt = showNewWorkspacePrompt;
window.deleteCurrentWorkspace = deleteCurrentWorkspace;
window.startDownload = startDownload;
window.toggleSettingsMenu = toggleSettingsMenu;
window.checkForUpdates = checkForUpdates;
window.highlightSearchTerms = highlightSearchTerms;
window.clearSearchHighlights = clearSearchHighlights;
window.highlightSearchTermsIn = highlightSearchTermsIn;
window.showMoveFolderFilesDialog = showMoveFolderFilesDialog;
window.executeMoveAllFiles = executeMoveAllFiles;
window.populateTargetFolderDropdown = populateTargetFolderDropdown;
window.showMoveEntireFolderDialog = showMoveEntireFolderDialog;
window.executeMoveFolderToSubfolder = executeMoveFolderToSubfolder;
window.editFolderName = editFolderName;
window.saveFolderName = saveFolderName;
window.emptyFolder = emptyFolder;
window.showConfirmModal = showConfirmModal;
window.closeConfirmModal = closeConfirmModal;
window.executeConfirmedAction = executeConfirmedAction;
window.showInputModal = showInputModal;
window.closeInputModal = closeInputModal;
window.executeInputModalAction = executeInputModalAction;
window.showLinkModal = showLinkModal;
window.closeLinkModal = closeLinkModal;
window.executeLinkModalAction = executeLinkModalAction;
window.executeLinkModalRemove = executeLinkModalRemove;
window.showMoveFolderDialog = showMoveFolderDialog;
window.moveNoteToFolder = moveNoteToFolder;
window.showUpdateInstructions = showUpdateInstructions;
window.closeUpdateModal = closeUpdateModal;
window.showCreateNoteInFolderModal = showCreateNoteInFolderModal;
window.showCreateModal = showCreateModal;
window.selectNoteType = selectNoteType;
window.selectCreateType = selectCreateType;
window.createNoteInFolder = createNoteInFolder;
window.executeCreateAction = executeCreateAction;
window.closeUpdateCheckModal = closeUpdateCheckModal;
