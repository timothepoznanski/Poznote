// Unified shared page - handles both shared notes and shared folders
// with type filtering (all / notes / folders)

(function() {
    'use strict';

    // ========== Configuration ==========

    function getConfig() {
        var body = document.body;
        return {
            workspace: body.getAttribute('data-workspace') || '',
            txtError: body.getAttribute('data-txt-error') || 'Error',
            txtUntitled: body.getAttribute('data-txt-untitled') || 'Untitled',
            txtEditToken: body.getAttribute('data-txt-edit-token') || 'Click to edit token',
            txtPasswordLabel: body.getAttribute('data-txt-password-label') || 'Password',
            txtOpen: body.getAttribute('data-txt-open') || 'Open public view',
            txtCopyUrl: body.getAttribute('data-txt-copy-url') || 'Copy URL',
            txtUrlCopied: body.getAttribute('data-txt-url-copied') || 'URL copied!',
            txtRevoke: body.getAttribute('data-txt-revoke') || 'Revoke',
            txtRevokeModalTextViaFolder: body.getAttribute('data-txt-revoke-modal-text-via-folder') || 'This note is shared through a folder. You can make just this note inaccessible; the folder share and its other notes are not affected.',
            txtRevokeModalTextViaFolderDisabled: body.getAttribute('data-txt-revoke-modal-text-via-folder-disabled') || 'This note is currently inaccessible. You can make it accessible again through its folder share.',
            txtRevokeModalTextViaFolderParentDisabled: body.getAttribute('data-txt-revoke-modal-text-via-folder-parent-disabled') || 'This note is inaccessible because its folder share has been made inaccessible. Make the folder share accessible again to restore access.',
            txtRevokeModalTextSubfolder: body.getAttribute('data-txt-revoke-modal-text-subfolder') || 'This folder is shared through a parent folder. You can make just this folder inaccessible, with everything it contains; the parent folder\'s share and the rest of its content are not affected.',
            txtRevokeModalTextSubfolderDisabled: body.getAttribute('data-txt-revoke-modal-text-subfolder-disabled') || 'This folder is currently inaccessible, with everything it contains. You can make it accessible again through the parent folder\'s share.',
            txtRevokeModalTextSubfolderParentDisabled: body.getAttribute('data-txt-revoke-modal-text-subfolder-parent-disabled') || 'This folder is inaccessible because the share of a parent folder has been made inaccessible. Make that share accessible again to restore access.',
            txtPasswordModalTitle: body.getAttribute('data-txt-password-modal-title') || 'Password',
            txtPasswordModalText: body.getAttribute('data-txt-password-modal-text') || 'This note is protected by the password of the shared folder it is in. You can make it open without a password: only this note is affected, the folder share and its other notes stay protected.',
            txtPasswordModalTextExempt: body.getAttribute('data-txt-password-modal-text-exempt') || 'This note opens without a password, although the shared folder it is in is protected by one. You can protect it again with that password.',
            txtPasswordRemove: body.getAttribute('data-txt-password-remove') || 'Remove the password for this note',
            txtPasswordRestore: body.getAttribute('data-txt-password-restore') || 'Ask for the password again',
            txtPasswordRestoreFolder: body.getAttribute('data-txt-password-restore-folder') || 'Ask for the folder’s password again',
            txtPasswordInheritedHelp: body.getAttribute('data-txt-password-inherited-help') || 'The shared folder has a password. Click to make this note open without a password.',
            txtPasswordExemptHelp: body.getAttribute('data-txt-password-exempt-help') || 'This note opens without a password, although its shared folder is protected by one. Click to protect it again.',
            txtPasswordOwnHelp: body.getAttribute('data-txt-password-own-help') || 'This share has a password. Click to remove it.',
            txtPasswordParentFolderHelp: body.getAttribute('data-txt-password-parent-folder-help') || 'The parent folder’s share has a password.',
            txtPasswordRemoveOwn: body.getAttribute('data-txt-password-remove-own') || 'Remove the password',
            txtPasswordOwnAndParentHelp: body.getAttribute('data-txt-password-own-and-parent-help') || 'Two passwords: this share link’s own, and a parent folder share’s. Click to remove either, or both.',
            txtPasswordOwnFolderWaivedHelp: body.getAttribute('data-txt-password-own-folder-waived-help') || 'This share has a password. The shared folder’s password is waived for this note.',
            txtPasswordModalTextOwnNoteWaived: body.getAttribute('data-txt-password-modal-text-own-note-waived') || 'The share link of this note is protected by a password of its own. The shared folder it is in has a password too, which this note is exempted from.',
            txtPasswordRemoveOwnLink: body.getAttribute('data-txt-password-remove-own-link') || 'Remove this link’s password',
            txtPasswordRemoveBoth: body.getAttribute('data-txt-password-remove-both') || 'Remove both passwords',
            txtPasswordRemoveFolderForNote: body.getAttribute('data-txt-password-remove-folder-for-note') || 'Remove the folder’s password for this note',
            txtPasswordModalTextOwnNote: body.getAttribute('data-txt-password-modal-text-own-note') || 'The share link of this note is protected by a password of its own. You can remove it: the link then opens without asking for anything.',
            txtPasswordModalTextOwnNoteFolder: body.getAttribute('data-txt-password-modal-text-own-note-folder') || 'This note asks for two passwords: the one of its own share link, and the one of the shared folder it is in. You can remove either one, or both; the folder’s password stays in place for its other notes.',
            txtPasswordModalTextOwnFolder: body.getAttribute('data-txt-password-modal-text-own-folder') || 'This folder share is protected by a password. You can remove it: the link, and the notes it holds, then open without asking for anything.',
            txtShareDisabledHelp: body.getAttribute('data-txt-share-disabled-help') || 'This share is inaccessible: the link no longer works. Click to make it accessible again.',

            txtNoteSharedThroughFolder: body.getAttribute('data-txt-note-shared-through-folder') || 'Note shared through a parent folder',
            txtFolderSharedThroughParent: body.getAttribute('data-txt-folder-shared-through-parent') || 'Folder shared through parent folder',
            txtNoFilterResults: body.getAttribute('data-txt-no-filter-results') || 'No items match your search.',
            txtTableName: body.getAttribute('data-txt-table-name') || 'Name',
            txtTableAccess: body.getAttribute('data-txt-table-access') || 'Access',
            txtAccessReadOnly: body.getAttribute('data-txt-access-read-only') || 'Read only',
            txtAccessCheckOnly: body.getAttribute('data-txt-access-check-only') || 'Check or uncheck only',
            txtAccessEdit: body.getAttribute('data-txt-access-edit') || 'Can edit',
            txtAccessSwitchHelp: body.getAttribute('data-txt-access-switch-help') || '{{access}}. Click to switch to “{{next}}”.',
            txtAccessSwitchFolderHelp: body.getAttribute('data-txt-access-switch-folder-help') || '{{access}}. Click to switch to “{{next}}”. This also changes all the notes and subfolders inside that have no share of their own.',
            txtAccessParentFolderHelp: body.getAttribute('data-txt-access-parent-folder-help') || '{{access}}. Set by the share of the parent folder.',
            txtTableToken: body.getAttribute('data-txt-table-token') || 'Token',

            txtTokenHelp: body.getAttribute('data-txt-token-help') || 'The custom link is the unique part you choose in the public URL. With project-2026, for example:\nNote:\nhttps://your-domain.example/project-2026\nFolder:\nhttps://your-domain.example/folder/project-2026',
            txtTableActions: body.getAttribute('data-txt-table-actions') || 'Actions',

            txtCancel: body.getAttribute('data-txt-cancel') || 'Cancel',
            txtViaFolder: body.getAttribute('data-txt-via-folder') || 'Shared via folder',

            txtRestrictedBadge: body.getAttribute('data-txt-restricted-badge') || 'Restricted',
            txtRestrictedHelp: body.getAttribute('data-txt-restricted-help') || 'When restricted, only the listed users can access this share after logging in.',

            txtSharedBy: body.getAttribute('data-txt-shared-by') || 'Shared by',
            txtExpandFolder: body.getAttribute('data-txt-expand-folder') || 'Expand folder',
            txtCollapseFolder: body.getAttribute('data-txt-collapse-folder') || 'Collapse folder',
            txtExpandAll: body.getAttribute('data-txt-expand-all') || 'Expand all',
            txtCollapseAll: body.getAttribute('data-txt-collapse-all') || 'Collapse all'
        };
    }

    var config = getConfig();

    // The share settings dialog and the helpers it shares with this page
    var shareSettings = window.PoznoteShareSettings;
    var showShareToast = shareSettings.showErrorToast;
    var showRevokeShareModal = shareSettings.showRevokeModal;
    var showShareChoiceModal = shareSettings.showChoiceModal;
    var showCopyToast = shareSettings.showCopyToast;
    var copyTextToClipboard = shareSettings.copyTextToClipboard;
    var normalizePublicUrl = shareSettings.normalizePublicUrl;
    var buildNotePublicUrl = shareSettings.buildNotePublicUrl;
    var buildFolderPublicUrl = shareSettings.buildFolderPublicUrl;

    function blurAfterPointerActivation(element, event) {
        if (!element || typeof element.blur !== 'function') return;
        if (event && event.detail === 0) return;

        element.blur();
        window.setTimeout(function() {
            if (document.activeElement === element) {
                element.blur();
            }
        }, 0);
    }

    // ========== State ==========

    var sharedNotes = [];
    var sharedFolders = [];
    var sharedWithMe = [];
    var allItems = [];
    var filteredItems = [];
    var filterText = '';
    var sharedFolderLookup = {};
    var COLLAPSED_FOLDERS_STORAGE_KEY = 'poznote.shared.collapsedFolders';
    var currentHierarchyBranchMeta = {};
    var currentCollapsibleFolderIds = [];
    var collapsedFolderIds = loadCollapsedFolderIds();

    function loadCollapsedFolderIds() {
        try {
            var stored = window.localStorage ? window.localStorage.getItem(COLLAPSED_FOLDERS_STORAGE_KEY) : null;
            var parsed = stored ? JSON.parse(stored) : [];
            if (!Array.isArray(parsed)) {
                return {};
            }

            return parsed.reduce(function(accumulator, folderId) {
                accumulator[String(folderId)] = true;
                return accumulator;
            }, {});
        } catch (error) {
            return {};
        }
    }

    function saveCollapsedFolderIds() {
        try {
            if (!window.localStorage) {
                return;
            }

            window.localStorage.setItem(COLLAPSED_FOLDERS_STORAGE_KEY, JSON.stringify(Object.keys(collapsedFolderIds)));
        } catch (error) {
            // Ignore storage failures and keep the UI functional.
            console.debug('shared-page: saveCollapsedFolderIds() failed:', error);
        }
    }

    function isFolderCollapsed(folderId) {
        return !!collapsedFolderIds[String(folderId)];
    }

    function setFolderCollapsed(folderId, collapsed) {
        var folderKey = String(folderId);

        if (collapsed) {
            collapsedFolderIds[folderKey] = true;
        } else {
            delete collapsedFolderIds[folderKey];
        }

        saveCollapsedFolderIds();
    }

    function toggleFolderCollapsed(folderId) {
        setFolderCollapsed(folderId, !isFolderCollapsed(folderId));
        renderItems();
    }

    function pruneCollapsedFolderIds() {
        var validFolderIds = {};
        var changed = false;

        sharedFolders.forEach(function(folder) {
            validFolderIds[String(folder.folder_id)] = true;
        });

        Object.keys(collapsedFolderIds).forEach(function(folderId) {
            if (!validFolderIds[folderId]) {
                delete collapsedFolderIds[folderId];
                changed = true;
            }
        });

        if (changed) {
            saveCollapsedFolderIds();
        }
    }

    function buildEditModalOptions(item) {
        if (!item) return null;

        if (item._type === 'note') {
            var noteHasPassword = !!Number(item.hasPassword);

            return {
                itemId: item.note_id,
                itemName: item.heading || '',
                token: item.token,
                itemType: 'note',
                noteType: item.type,
                protocol: getPreferredPublicUrlProtocol(),
                accessMode: item.access_mode || 'full',
                indexable: !!Number(item.indexable),
                hasPassword: noteHasPassword,
                passwordValue: item.passwordValue || '',
                allowedUsers: item.allowed_users || null,
                revoke: {
                    isDisabled: !!item.disabled,
                    onDeleted: loadSharedNotes,
                    onToggled: loadSharedNotes
                },
                onSave: function(updates) {
                    return updateNoteShareSettings(item.note_id, updates);
                }
            };
        }

        if (item._type === 'folder') {
            var folderHasPassword = !!Number(item.password);

            return {
                itemId: item.folder_id,
                itemName: item.folder_name || '',
                token: item.token,
                itemType: 'folder',
                protocol: getPreferredPublicUrlProtocol(),
                accessMode: item.access_mode || 'read_only',
                indexable: !!Number(item.indexable),
                hasPassword: folderHasPassword,
                passwordValue: item.passwordValue || '',
                allowedUsers: item.allowed_users || null,
                // A folder shared through its parent has no share of its own
                revoke: item.is_direct ? {
                    isDisabled: !!item.disabled,
                    onDeleted: loadSharedNotes,
                    onToggled: loadSharedNotes
                } : null,
                onSave: function(updates) {
                    return updateFolderShareSettings(item.folder_id, updates);
                }
            };
        }

        return null;
    }

    function openEditModalForItem(item) {
        var modalOptions = buildEditModalOptions(item);
        if (modalOptions) {
            modalOptions.onTokenChanged = function(oldToken, newToken) {
                if (syncFilterWithUpdatedToken(oldToken, newToken)) {
                    applyFilter();
                }
            };
            shareSettings.show(modalOptions);
        }
    }

    // ========== Navigation ==========

    function goBackToNotes() {
        var params = new URLSearchParams();
        if (config.workspace) params.append('workspace', config.workspace);
        window.location.href = 'index.php' + (params.toString() ? '?' + params.toString() : '');
    }

    // ========== Filter ==========

    function updateClearButton() {
        var clearBtn = document.getElementById('clearFilterBtn');
        if (clearBtn) {
            clearBtn.style.display = filterText ? 'flex' : 'none';
        }
    }

    function syncFilterWithUpdatedToken(oldToken, newToken) {
        if (!oldToken || !newToken) return false;

        var currentFilter = (filterText || '').trim().toLowerCase();
        if (currentFilter !== String(oldToken).trim().toLowerCase()) return false;

        filterText = newToken.trim().toLowerCase();

        var filterInput = document.getElementById('filterInput');
        if (filterInput) {
            filterInput.value = newToken;
        }

        updateClearButton();
        return true;
    }

    function applyFilter() {
        filteredItems = allItems.filter(function(item) {
            if (!filterText) return true;
            if (item._type === 'shared_with_me_note') {
                return (item.heading || '').toLowerCase().includes(filterText) || (item.owner_name || '').toLowerCase().includes(filterText) || (item.token || '').toLowerCase().includes(filterText);
            }
            if (item._type === 'shared_with_me_folder') {
                return (item.folder_name || '').toLowerCase().includes(filterText) || (item.owner_name || '').toLowerCase().includes(filterText) || (item.token || '').toLowerCase().includes(filterText);
            }
            if (item._type === 'note') {
                var heading = (item.heading || '').toLowerCase();
                var token = (item.token || '').toLowerCase();
                var folderName = (item.shared_folder_name || '').toLowerCase();
                var folderPath = (item.folder_path || '').toLowerCase();
                return heading.includes(filterText) || token.includes(filterText) || folderName.includes(filterText) || folderPath.includes(filterText);
            } else {
                var name = (item.folder_name || '').toLowerCase();
                var path = (item.folder_path || '').toLowerCase();
                var tok = (item.token || '').toLowerCase();
                return name.includes(filterText) || path.includes(filterText) || tok.includes(filterText);
            }
        });
        renderItems();
    }

    function syncUrl() {
        var params = new URLSearchParams(window.location.search);
        if (filterText) {
            params.set('filter', filterText);
        } else {
            params.delete('filter');
        }
        // Left over from the type buttons (All / Notes / Folders / Shared with me), now gone
        params.delete('type');
        // Keep non-filter params (workspace, etc.) intact
        var newSearch = params.toString();
        var newUrl = window.location.pathname + (newSearch ? '?' + newSearch : '');
        window.history.replaceState(null, '', newUrl);
    }

    // ========== Data loading ==========

    function mergeItems() {
        allItems = [];
        sharedFolderLookup = {};
        sharedFolders.forEach(function(folder) {
            folder.public_url = normalizePublicUrl(folder.public_url || buildFolderPublicUrl(folder.token || ''));
            sharedFolderLookup[String(folder.folder_id)] = folder;
        });
        sharedNotes.forEach(function(note) {
            note.url = normalizePublicUrl(note.url);
            note._type = 'note';
            allItems.push(note);
        });
        sharedFolders.forEach(function(folder) { folder._type = 'folder'; allItems.push(folder); });
        sharedWithMe.forEach(function(item) {
            item.url = normalizePublicUrl(item.url);
            allItems.push(item);
        });
        pruneCollapsedFolderIds();
    }

    function propagateInheritedFolderAllowedUsers(folderId, allowedUsers) {
        var childrenByParentId = {};
        var normalizedAllowedUsers = Array.isArray(allowedUsers) && allowedUsers.length > 0
            ? allowedUsers.slice()
            : null;

        sharedFolders.forEach(function(folder) {
            var parentKey = folder.parent_id != null ? String(folder.parent_id) : '';
            if (!childrenByParentId[parentKey]) {
                childrenByParentId[parentKey] = [];
            }
            childrenByParentId[parentKey].push(folder);
        });

        function updateDescendants(parentKey) {
            (childrenByParentId[parentKey] || []).forEach(function(childFolder) {
                if (childFolder.is_direct) {
                    return;
                }

                childFolder.allowed_users = normalizedAllowedUsers ? normalizedAllowedUsers.slice() : null;
                updateDescendants(String(childFolder.folder_id));
            });
        }

        updateDescendants(String(folderId));
    }

    // Subfolders without a share of their own have the rights of this one
    function propagateInheritedFolderAccessMode(folderId, accessMode) {
        sharedFolders.forEach(function(folder) {
            if (!folder.is_direct && String(folder.parent_id) === String(folderId)) {
                folder.access_mode = accessMode;
                propagateInheritedFolderAccessMode(folder.folder_id, accessMode);
            }
        });
    }

    function propagateInheritedFolderPasswordState(folderId, hasPassword, passwordValue) {
        var childrenByParentId = {};
        var normalizedHasPassword = !!Number(hasPassword);
        var normalizedPasswordValue = normalizedHasPassword ? (passwordValue || '') : '';
        var effectiveFolderPasswordById = {};

        sharedFolders.forEach(function(folder) {
            var parentKey = folder.parent_id != null ? String(folder.parent_id) : '';
            if (!childrenByParentId[parentKey]) {
                childrenByParentId[parentKey] = [];
            }
            childrenByParentId[parentKey].push(folder);
        });

        function updateDescendants(parentKey) {
            (childrenByParentId[parentKey] || []).forEach(function(childFolder) {
                if (childFolder.is_direct) {
                    return;
                }

                childFolder.password = normalizedHasPassword ? 1 : 0;
                childFolder.passwordValue = normalizedPasswordValue;
                updateDescendants(String(childFolder.folder_id));
            });
        }

        updateDescendants(String(folderId));

        sharedFolders.forEach(function(folder) {
            effectiveFolderPasswordById[String(folder.folder_id)] = !!Number(folder.password);
        });

        sharedNotes.forEach(function(note) {
            var noteFolderId = note && note.folder_id != null ? String(note.folder_id) : '';
            if (!note.shared_via_folder || !noteFolderId || !Object.prototype.hasOwnProperty.call(effectiveFolderPasswordById, noteFolderId)) {
                return;
            }

            note.shared_folder_has_password = effectiveFolderPasswordById[noteFolderId];
        });
    }

    // Order of the sidebar's tree: the server gives each folder and note its
    // place in it (tree_position). Shares received from other users are not in
    // that tree, they come by name.
    function compareTreePosition(a, b) {
        return a.tree_position - b.tree_position;
    }

    function compareNames(a, b) {
        var nameA = (a.heading || a.folder_name || config.txtUntitled).toLowerCase();
        var nameB = (b.heading || b.folder_name || config.txtUntitled).toLowerCase();
        return nameA.localeCompare(nameB);
    }

    // Shares received from other users first, then the tree: an item goes under
    // its folder when that folder is listed too, at the root otherwise.
    function buildAllViewSequence(items) {
        var received = [];
        var treeItems = [];
        var listedFolders = {};
        var itemsByParent = {};
        var roots = [];

        items.forEach(function(item) {
            if (item._type !== 'note' && item._type !== 'folder') {
                received.push(item);
                return;
            }
            delete item._renderAsChildOfFolderId;
            delete item._hierarchyDepth;
            treeItems.push(item);
            if (item._type === 'folder') {
                listedFolders[String(item.folder_id)] = true;
            }
        });

        received.sort(compareNames);
        treeItems.sort(compareTreePosition);

        treeItems.forEach(function(item) {
            var parentId = item._type === 'folder' ? item.parent_id : item.folder_id;
            if (parentId == null || !listedFolders[String(parentId)]) {
                roots.push(item);
                return;
            }
            (itemsByParent[String(parentId)] = itemsByParent[String(parentId)] || []).push(item);
        });

        var orderedItems = received;

        function appendBranch(item, depth) {
            orderedItems.push(item);
            if (item._type === 'note') {
                if (depth > 0) {
                    item._renderAsChildOfFolderId = item.folder_id;
                    item._hierarchyDepth = depth;
                }
                return;
            }
            item._hierarchyDepth = depth;
            (itemsByParent[String(item.folder_id)] || []).forEach(function(child) {
                appendBranch(child, depth + 1);
            });
        }

        roots.forEach(function(item) {
            appendBranch(item, 0);
        });

        return orderedItems;
    }

    function getHierarchyDepth(item) {
        var depth = parseInt(item && item._hierarchyDepth, 10);
        return Number.isFinite(depth) && depth > 0 ? depth : 0;
    }

    function buildHierarchyPresentation(items) {
        var branchMeta = {};
        var ancestorStack = [];
        var collapseEnabled = !filterText;
        var visibleItems = [];
        var collapsedStack = [];

        items.forEach(function(item) {
            var depth = getHierarchyDepth(item);

            while (ancestorStack.length > depth) {
                ancestorStack.pop();
            }

            ancestorStack.forEach(function(folderId) {
                if (branchMeta[folderId]) {
                    branchMeta[folderId].descendantCount += 1;
                }
            });

            if (item && item._type === 'folder') {
                var folderKey = String(item.folder_id);
                branchMeta[folderKey] = {
                    descendantCount: 0,
                    depth: depth
                };
                ancestorStack[depth] = folderKey;
                ancestorStack.length = depth + 1;
            }
        });

        items.forEach(function(item) {
            var depth = getHierarchyDepth(item);

            while (collapsedStack.length > 0 && depth <= collapsedStack[collapsedStack.length - 1].depth) {
                collapsedStack.pop();
            }

            if (!collapseEnabled || collapsedStack.length === 0) {
                visibleItems.push(item);
            }

            if (collapseEnabled && item && item._type === 'folder') {
                var folderKey = String(item.folder_id);
                var branchInfo = branchMeta[folderKey];
                if (branchInfo && branchInfo.descendantCount > 0 && isFolderCollapsed(folderKey)) {
                    collapsedStack.push({
                        folderId: folderKey,
                        depth: depth
                    });
                }
            }
        });

        return {
            branchMeta: branchMeta,
            collapsibleFolderIds: Object.keys(branchMeta).filter(function(folderKey) {
                return branchMeta[folderKey].descendantCount > 0;
            }),
            visibleItems: collapseEnabled ? visibleItems : items.slice(),
            searchExpanded: !collapseEnabled && !!filterText
        };
    }

    function applyHierarchyDepth(element, depth, isChildNote) {
        var normalizedDepth = Number.isFinite(depth) && depth > 0 ? depth : 0;
        element.style.setProperty('--shared-indent-level', String(normalizedDepth));
        if (normalizedDepth > 0) {
            element.classList.add('shared-hierarchy-item');
        } else {
            element.classList.remove('shared-hierarchy-item');
        }

        if (isChildNote) {
            element.classList.add('shared-note-child');
        }
    }

    function loadSharedNotes() {
        var spinner = document.getElementById('loadingSpinner');
        var container = document.getElementById('sharedItemsContainer');
        var emptyMessage = document.getElementById('emptyMessage');
        var filterBar = document.getElementById('sharedFilterBar');

        if (spinner) spinner.style.display = 'block';
        if (container) container.innerHTML = '';
        if (emptyMessage) emptyMessage.style.display = 'none';

        sharedFolders = window.__sharedFoldersData || [];

        var params = new URLSearchParams();
        if (config.workspace) params.append('workspace', config.workspace);

        return fetch('api/v1/shared?' + params.toString())
            .then(function(response) {
                if (!response.ok) {
                    // Prefer the message the server sent over a bare status code.
                    return response.json()
                        .catch(function () { return {}; })
                        .then(function (data) {
                            throw new Error(data.error || data.message || 'HTTP error! status: ' + response.status);
                        });
                }
                return response.json();
            })
            .then(function(data) {
                if (data.error) throw new Error(data.error);
                sharedFolders = data.shared_folders || [];
                sharedNotes = data.shared_notes || [];
                return fetch('api/v1/shared/with-me');
            })
            .then(function(response) {
                if (!response.ok) {
                    // Prefer the message the server sent over a bare status code.
                    return response.json()
                        .catch(function () { return {}; })
                        .then(function (data) {
                            throw new Error(data.error || data.message || 'HTTP error! status: ' + response.status);
                        });
                }
                return response.json();
            })
            .then(function(data) {
                sharedWithMe = data.items || [];
                if (spinner) spinner.style.display = 'none';
                mergeItems();
                if (filterBar) filterBar.classList.toggle('initially-hidden', allItems.length === 0);
                if (allItems.length === 0) {
                    if (emptyMessage) emptyMessage.style.display = 'block';
                    return;
                }
                applyFilter();
            })
            .catch(function(error) {
                if (spinner) spinner.style.display = 'none';
                if (container) {
                    var errDiv = document.createElement('div');
                    errDiv.className = 'error-message';
                    errDiv.textContent = config.txtError + ': ' + error.message;
                    container.innerHTML = '';
                    container.appendChild(errDiv);
                }
            });
    }

    // ========== Note API actions ==========

    // The folder whose share a subfolder without one of its own is under
    function getShareAboveFolder(folder) {
        var current = folder;
        for (var depth = 0; current && !current.is_direct && depth < 64; depth++) {
            current = getSharedFolderShareById(current.parent_id);
        }
        return current && current.is_direct ? current : null;
    }

    // For a note or a subfolder shared through a folder above it
    function showViaFolderModalForItem(item) {
        var isFolder = item._type === 'folder';
        var sharedFolder = isFolder ? getShareAboveFolder(item) : getSharedFolderShareById(item.shared_folder_id);
        shareSettings.showViaFolderModal({
            itemType: item._type,
            folderName: sharedFolder ? sharedFolder.folder_name : (item.shared_folder_name || ''),
            url: normalizePublicUrl(isFolder ? getFolderUrl(item) : item.url),
            onEditFolderShare: sharedFolder ? function() { openEditModalForItem(sharedFolder); } : null,
            onCreate: function() { createOwnShare(item._type, isFolder ? item.folder_id : item.note_id); }
        });
    }

    // Then its settings, as when the link is created from the note
    function createOwnShare(itemType, itemId) {
        shareSettings.createShare(itemType, itemId)
            .then(function() { return loadSharedNotes(); })
            .then(function() {
                openEditModalForItem(allItems.find(function(item) {
                    return item._type === itemType && (itemType === 'folder'
                        ? item.is_direct && String(item.folder_id) === String(itemId)
                        : item.share_id && String(item.note_id) === String(itemId));
                }));
            })
            .catch(function(error) { showShareToast(config.txtError + ': ' + error.message); });
    }

    // A subfolder has no page of its own under the share of a folder above
    // it: that share's page opens on it (js/public_folder.js)
    function getFolderUrl(folder) {
        return folder.public_url + (folder.is_direct ? '' : '#folder-' + folder.folder_id);
    }

    function revokeNoteShare(noteId) {
        shareSettings.deleteShare('note', noteId)
            .then(function() { loadSharedNotes(); })
            .catch(function(error) { showShareToast(config.txtError + ': ' + error.message); });
    }

    function setNoteShareDisabled(noteId, disabled) {
        shareSettings.setShareDisabled('note', noteId, disabled)
            .then(function() { loadSharedNotes(); })
            .catch(function(error) { showShareToast(config.txtError + ': ' + error.message); });
    }

    function setNoteFolderPasswordExempt(noteId, exempt) {
        shareSettings.setNoteFolderPasswordExempt(noteId, exempt)
            .then(function() { loadSharedNotes(); })
            .catch(function(error) { showShareToast(config.txtError + ': ' + error.message); });
    }

    function removeNoteOwnPassword(noteId) {
        updateNoteShareSettings(noteId, { password: '' })
            .catch(function(error) { showShareToast(config.txtError + ': ' + error.message); });
    }

    // Both passwords in front of a note: its own, then the folder share's,
    // waived for this note alone. One reload once both have landed.
    function removeNoteBothPasswords(noteId) {
        updateNoteShareSettings(noteId, { password: '' })
            .then(function() { return shareSettings.setNoteFolderPasswordExempt(noteId, true); })
            .then(function() { loadSharedNotes(); })
            .catch(function(error) { showShareToast(config.txtError + ': ' + error.message); });
    }

    function updateNoteShareSettings(noteId, updates) {
        return shareSettings.patchNoteShare(noteId, updates)
        .then(function(data) {
            var idx = sharedNotes.findIndex(function(n) { return n.note_id == noteId; });
            if (idx !== -1) {
                if (Object.prototype.hasOwnProperty.call(updates, 'custom_token') && updates.custom_token) {
                    sharedNotes[idx].token = updates.custom_token;
                    sharedNotes[idx].url = buildNotePublicUrl(updates.custom_token);
                }
                if (Object.prototype.hasOwnProperty.call(updates, 'indexable')) {
                    sharedNotes[idx].indexable = updates.indexable ? 1 : 0;
                }
                if (Object.prototype.hasOwnProperty.call(updates, 'access_mode')) {
                    sharedNotes[idx].access_mode = updates.access_mode;
                }
                if (Object.prototype.hasOwnProperty.call(updates, 'password') && updates.password !== undefined) {
                    sharedNotes[idx].hasPassword = data.hasPassword ? 1 : 0;
                    sharedNotes[idx].passwordValue = data.passwordValue || '';
                }
                if (Object.prototype.hasOwnProperty.call(updates, 'allowed_users') && updates.allowed_users !== undefined) {
                    sharedNotes[idx].allowed_users = updates.allowed_users;
                }
            }
            mergeItems();
            applyFilter();
            return data;
        });
    }

    // ========== Folder API actions ==========

    function revokeFolderShare(folderId) {
        shareSettings.deleteShare('folder', folderId)
            .then(function() { loadSharedNotes(); })
            .catch(function(error) { showShareToast(config.txtError + ': ' + error.message); });
    }

    function setFolderShareDisabled(folderId, disabled) {
        shareSettings.setShareDisabled('folder', folderId, disabled)
            .then(function() { loadSharedNotes(); })
            .catch(function(error) { showShareToast(config.txtError + ': ' + error.message); });
    }

    function removeFolderOwnPassword(folderId) {
        updateFolderShareSettings(folderId, { password: '' })
            .catch(function(error) { showShareToast(config.txtError + ': ' + error.message); });
    }

    function updateFolderShareSettings(folderId, updates) {
        return shareSettings.patchFolderShare(folderId, updates)
        .then(function(data) {
            var folder = sharedFolders.find(function(f) { return f.folder_id == folderId; });
            if (folder) {
                if (Object.prototype.hasOwnProperty.call(updates, 'custom_token') && updates.custom_token) {
                    folder.token = updates.custom_token;
                    folder.public_url = buildFolderPublicUrl(updates.custom_token);
                }
                if (Object.prototype.hasOwnProperty.call(updates, 'indexable')) {
                    folder.indexable = updates.indexable ? 1 : 0;
                }
                if (Object.prototype.hasOwnProperty.call(updates, 'access_mode') && updates.access_mode !== undefined) {
                    folder.access_mode = data.accessMode || updates.access_mode;
                    propagateInheritedFolderAccessMode(folderId, folder.access_mode);
                }
                if (Object.prototype.hasOwnProperty.call(updates, 'password') && updates.password !== undefined) {
                    folder.password = data.hasPassword ? 1 : 0;
                    folder.passwordValue = data.passwordValue || '';
                    propagateInheritedFolderPasswordState(folderId, folder.password, folder.passwordValue);
                }
                if (Object.prototype.hasOwnProperty.call(updates, 'allowed_users') && updates.allowed_users !== undefined) {
                    folder.allowed_users = Array.isArray(data.allowed_users) ? data.allowed_users.slice() : null;
                    propagateInheritedFolderAllowedUsers(folderId, folder.allowed_users);
                }
            }
            mergeItems();
            applyFilter();
            return data;
        });
    }

    // ========== UI Helpers ==========

    function shouldExpandAllFolders() {
        return currentCollapsibleFolderIds.some(function(folderId) {
            return isFolderCollapsed(folderId);
        });
    }

    // The button is only shown when the tree has folders to fold
    function updateTreeToolbar(presentation) {
        var toolbar = document.getElementById('sharedTreeToolbar');
        var toggleBtn = document.getElementById('toggleAllFoldersBtn');
        var showToolbar = !!(presentation && presentation.collapsibleFolderIds.length > 0);

        currentHierarchyBranchMeta = presentation ? presentation.branchMeta : {};
        currentCollapsibleFolderIds = presentation ? presentation.collapsibleFolderIds.slice() : [];

        if (!toolbar) {
            return;
        }

        if (!showToolbar) {
            toolbar.classList.add('initially-hidden');
            if (toggleBtn) toggleBtn.disabled = true;
            return;
        }

        toolbar.classList.remove('initially-hidden');

        if (toggleBtn) {
            var shouldExpand = shouldExpandAllFolders();
            var label = shouldExpand ? config.txtExpandAll : config.txtCollapseAll;
            var icon = toggleBtn.querySelector('.lucide');

            toggleBtn.disabled = presentation.searchExpanded;
            toggleBtn.setAttribute('aria-expanded', shouldExpand ? 'false' : 'true');
            // The button shows its chevron alone: the label goes to its tooltip
            toggleBtn.title = label;
            toggleBtn.setAttribute('aria-label', label);
            if (icon) {
                icon.classList.toggle('lucide-chevron-down', shouldExpand);
                icon.classList.toggle('lucide-chevron-up', !shouldExpand);
            }
        }
    }

    function expandAllFolders() {
        var changed = false;

        if (filterText) {
            return;
        }

        currentCollapsibleFolderIds.forEach(function(folderId) {
            if (isFolderCollapsed(folderId)) {
                delete collapsedFolderIds[String(folderId)];
                changed = true;
            }
        });

        if (changed) {
            saveCollapsedFolderIds();
            renderItems();
        }
    }

    function collapseAllFolders() {
        var changed = false;

        if (filterText) {
            return;
        }

        currentCollapsibleFolderIds.forEach(function(folderId) {
            if (!isFolderCollapsed(folderId)) {
                collapsedFolderIds[String(folderId)] = true;
                changed = true;
            }
        });

        if (changed) {
            saveCollapsedFolderIds();
            renderItems();
        }
    }

    function copyItemUrl(url) {
        return copyTextToClipboard(url).then(function() {
            showCopyToast(getConfig().txtUrlCopied);
        }).catch(function() {
            window.prompt('Copy this URL', url);
        });
    }

    function renderTokenCell(token, fallbackText) {
        var wrapper = document.createElement('div');
        wrapper.className = 'note-token-wrap read-only';

        if (token) {
            var content = document.createElement('span');
            content.className = 'note-token';
            content.textContent = token;
            content.title = token;
            wrapper.appendChild(content);
            return wrapper;
        }

        // No link of its own: the cell says where the share comes from, in the
        // look the folder rows already use for "shared through parent folder".
        var placeholder = document.createElement('span');
        placeholder.className = 'note-token-placeholder note-actions-placeholder';
        placeholder.textContent = fallbackText || '';
        placeholder.title = fallbackText || '';
        wrapper.appendChild(placeholder);
        return wrapper;
    }

    // ========== Rendering ==========

    function renderItems() {
        var container = document.getElementById('sharedItemsContainer');
        var emptyMessage = document.getElementById('emptyMessage');
        if (!container) return;
        container.innerHTML = '';

        if (filteredItems.length === 0) {
            if (emptyMessage) emptyMessage.style.display = 'none';
            if (filterText) {
                var noResultsDiv = document.createElement('div');
                noResultsDiv.className = 'empty-message';
                noResultsDiv.innerHTML = '<p>' + config.txtNoFilterResults + '</p>';
                container.appendChild(noResultsDiv);
            } else if (emptyMessage) {
                emptyMessage.style.display = 'block';
            }
            return;
        }

        if (emptyMessage) emptyMessage.style.display = 'none';

        var list = document.createElement('div');
        list.className = 'shared-notes-list';

        var header = document.createElement('div');
        header.className = 'shared-notes-header';

        var headerName = document.createElement('div');
        headerName.className = 'shared-notes-header-cell shared-notes-header-note';
        headerName.textContent = config.txtTableName;
        header.appendChild(headerName);

        var headerAccess = document.createElement('div');
        headerAccess.className = 'shared-notes-header-cell shared-access-cell';
        headerAccess.textContent = config.txtTableAccess;
        header.appendChild(headerAccess);

        var headerUrl = document.createElement('div');
        headerUrl.className = 'shared-notes-header-cell shared-notes-header-token';

        var headerTokenLabel = document.createElement('span');
        headerTokenLabel.textContent = config.txtTableToken;
        headerUrl.appendChild(headerTokenLabel);

        var tokenHelp = document.createElement('span');
        tokenHelp.className = 'shared-header-help';
        tokenHelp.tabIndex = 0;
        tokenHelp.setAttribute('role', 'button');
        tokenHelp.setAttribute('aria-label', config.txtTokenHelp);
        tokenHelp.innerHTML = '<i class="lucide lucide-help-circle"></i>';

        var tokenHelpTooltip = document.createElement('span');
        tokenHelpTooltip.className = 'shared-header-help-tooltip';
        shareSettings.fillTokenHelp(tokenHelpTooltip, config.txtTokenHelp);
        tokenHelp.appendChild(tokenHelpTooltip);

        headerUrl.appendChild(tokenHelp);
        header.appendChild(headerUrl);

        var headerActions = document.createElement('div');
        headerActions.className = 'shared-notes-header-cell shared-notes-header-actions';
        headerActions.textContent = config.txtTableActions;
        header.appendChild(headerActions);

        list.appendChild(header);

        var hierarchyPresentation = buildHierarchyPresentation(buildAllViewSequence(filteredItems));
        updateTreeToolbar(hierarchyPresentation);

        hierarchyPresentation.visibleItems.forEach(function(item) {
            var row;
            if (item._type === 'note') {
                row = renderNoteItem(item);
            } else if (item._type === 'shared_with_me_note' || item._type === 'shared_with_me_folder') {
                row = renderSharedWithMeItem(item);
            } else {
                row = renderFolderItem(item);
            }
            appendMobileActionsMenu(row);
            list.appendChild(row);
        });

        container.appendChild(list);
        adjustSharedColumnWidths();
    }

    // On a phone (css/shared/responsive.css, .shares-list-page) the row's
    // action buttons give way to a single "..." button whose menu lists them:
    // four buttons beside a name left it a few letters. Each entry clicks the
    // real button, so the actions themselves exist once. Built for every row
    // and hidden by CSS above 800px, so a rotation or a resize needs no
    // re-render. A row with a single button (a share received from another
    // user) keeps it, a menu of one entry would only add a tap.
    function appendMobileActionsMenu(row) {
        var actionsDiv = row.querySelector('.note-actions');
        if (!actionsDiv || !window.poznoteRowActionsMenu) return;
        var buttons = Array.prototype.slice.call(actionsDiv.querySelectorAll('.btn'));
        if (buttons.length < 2) return;

        var toggle = window.poznoteRowActionsMenu.createToggle(config.txtTableActions, function() {
            return buttons.map(function(btn) {
                var iconEl = btn.querySelector('i.lucide');
                var iconClass = '';
                if (iconEl) {
                    iconEl.classList.forEach(function(cls) {
                        if (cls.indexOf('lucide-') === 0) iconClass = cls;
                    });
                }
                return {
                    icon: iconClass,
                    label: btn.dataset.menuLabel || btn.title,
                    danger: btn.classList.contains('btn-danger'),
                    disabled: btn.disabled,
                    // A greyed entry says why, as the button's tooltip does
                    title: btn.disabled ? btn.title : '',
                    onSelect: function() { btn.click(); }
                };
            });
        }, { className: 'shared-mobile-actions-toggle' });
        actionsDiv.appendChild(toggle);
    }

    // Content-adaptive columns: after each render, the NAME, PATH/FOLDER and
    // LINK columns are sized to their longest rendered content (the actions
    // column stays fixed). When the three of them cannot fit the list width,
    // they are scaled back proportionally; long paths then wrap and long
    // names/links fall back to their ellipsis.
    function adjustSharedColumnWidths() {
        var list = document.querySelector('#sharedItemsContainer .shared-notes-list');
        if (!list) return;

        // No padlock anywhere: its place would only push the rights aside
        list.classList.toggle('has-no-password', !list.querySelector('.shared-password-icon'));

        if (window.innerWidth <= 800) {
            list.style.removeProperty('--shared-name-width');
            list.style.removeProperty('--shared-token-width');
            list.style.removeProperty('--shared-access-width');
            list.style.removeProperty('--shared-actions-width');
            list.style.removeProperty('width');
            return;
        }

        // The list is later shrunk to the columns' total width; the budget
        // must come from its natural width, so drop the inline one first.
        list.style.removeProperty('width');

        function maxCellWidth(selector) {
            var max = 0;
            list.querySelectorAll(selector).forEach(function(cell) {
                var w = cell.getBoundingClientRect().width;
                if (w > max) max = w;
            });
            return Math.ceil(max);
        }

        list.classList.add('shared-measure');
        var nameW = maxCellWidth('.shared-notes-header-note, .note-name-container');
        var tokenW = maxCellWidth('.shared-notes-header-token, .note-token-wrap');
        var accessColW = maxCellWidth('.shared-access-cell');
        var actionsW = maxCellWidth('.shared-notes-header-actions, .note-actions');
        list.classList.remove('shared-measure');

        var styles = getComputedStyle(list);
        var gap = parseFloat(styles.getPropertyValue('--shared-column-gap')) || 16;

        // The actions column hugs its content and never shrinks below it:
        // buttons cannot wrap or ellipsize. Name and link absorb the squeeze.
        var actionsColW = Math.max(actionsW + 2, 120);
        var mins = window.innerWidth <= 1100 ? [150, 80, actionsColW] : [180, 160, actionsColW];
        var widths = [
            Math.max(nameW + 2, mins[0]),
            Math.max(tokenW + 2, mins[1]),
            actionsColW
        ];

        // Row padding (5px each side) plus a small buffer keeps the widest row
        // from overflowing the list once the gaps are added. clientWidth
        // includes the card's own padding: subtract it, the columns live in
        // the content box.
        var padX = (parseFloat(styles.paddingLeft) || 0) + (parseFloat(styles.paddingRight) || 0);
        // The Access column never shrinks.
        var fixed = accessColW + gap * 3 + 12;
        var available = list.clientWidth - padX - fixed;

        // When the content widths do not fit, each column gives up part of its
        // slack above its minimum, proportionally to that slack. A few passes
        // converge; below the minimums the row overflows like it always did.
        for (var pass = 0; pass < 3; pass++) {
            var total = widths[0] + widths[1] + widths[2];
            if (available <= 0 || total <= available) break;
            var over = total - available;
            var slack = 0;
            for (var i = 0; i < widths.length; i++) slack += Math.max(0, widths[i] - mins[i]);
            if (slack <= 0) break;
            for (var j = 0; j < widths.length; j++) {
                var colSlack = Math.max(0, widths[j] - mins[j]);
                widths[j] -= Math.min(colSlack, Math.ceil(over * colSlack / slack));
            }
        }

        list.style.setProperty('--shared-name-width', widths[0] + 'px');
        list.style.setProperty('--shared-token-width', widths[1] + 'px');
        list.style.setProperty('--shared-access-width', accessColW + 'px');
        list.style.setProperty('--shared-actions-width', widths[2] + 'px');

        // Shrink the list to the columns' total width so every column hugs
        // its content and the table stays centered (margin: 0 auto).
        list.style.width = (widths[0] + widths[1] + widths[2] + fixed) + 'px';
    }

    // The Access cell, between the name and the link: a place for the padlock
    // then one for the right, both always there so each lines up down the list
    function createAccessSlot(kind) {
        var slot = document.createElement('span');
        slot.className = 'shared-access-slot is-' + kind;
        return slot;
    }

    function renderAccessCell(item, appendPadlock) {
        var padlockSlot = createAccessSlot('password');
        if (appendPadlock) appendPadlock(padlockSlot, item);

        var cell = document.createElement('div');
        cell.className = 'shared-access-cell';
        cell.appendChild(padlockSlot);
        cell.appendChild(renderAccessRight(item));
        return cell;
    }

    // What the visitor of this row's link can do with it. A note without a
    // link of its own has the rights of the folder share it is reached
    // through, a task list taking 'full' where a note takes 'edit'
    // (PublicController::folderAccessModeForNoteType()).
    function getItemAccessMode(item) {
        if (item._type === 'note' && !item.share_id && item.shared_via_folder) {
            var sharedFolder = getSharedFolderShareById(item.shared_folder_id);
            return sharedFolder && sharedFolder.access_mode === 'edit' ? 'edit' : 'read_only';
        }
        // Old rows may hold 'full' on a note, which the public page reads as
        // read-only: only a task list has it
        var isNote = item._type === 'note' || item._type === 'shared_with_me_note';
        if (isNote && (item.type || item.note_type) !== 'tasklist') {
            return item.access_mode === 'edit' ? 'edit' : 'read_only';
        }
        return item.access_mode || 'read_only';
    }

    var ACCESS_LOOKS = {
        read_only: { icon: 'lucide-eye', label: config.txtAccessReadOnly },
        check_only: { icon: 'lucide-list-checks', label: config.txtAccessCheckOnly },
        edit: { icon: 'lucide-pencil', label: config.txtAccessEdit },
        full: { icon: 'lucide-pencil', label: config.txtAccessEdit }
    };

    // The right a click on this row's icon gives, null when it cannot be
    // changed from here: a share received from someone else, a row that
    // follows its parent folder's share, a note type that is always read-only.
    // "Check only", set in the share dialog, goes to read-only first, so a
    // click never gives more than it says.
    function getNextAccessMode(item, mode) {
        var writable = null;
        if (item._type === 'folder') {
            writable = item.is_direct ? 'edit' : null;
        } else if (item._type === 'note' && item.share_id) {
            writable = { markdown: 'edit', tasklist: 'full' }[item.type] || null;
        }
        if (!writable) return null;
        return mode === 'read_only' ? writable : 'read_only';
    }

    // Whether this row's link is closed to everyone for now. A note: its own
    // share, or its own block when it is reached through a folder, is disabled,
    // or that folder's share is. A folder: its share, or the one above it that
    // it follows, is disabled, or the subfolder was left out of that one.
    function isShareInaccessible(item) {
        if (item._type === 'folder') {
            return !!(item.disabled || item.share_blocked || item.share_blocked_above);
        }
        return !!item.disabled
            || (!item.share_id && !!item.shared_via_folder && !!(item.shared_folder_disabled || item.shared_folder_blocked));
    }

    function followsParentFolderAccess(item) {
        return (item._type === 'folder' && !item.is_direct)
            || (item._type === 'note' && !item.share_id && !!item.shared_via_folder);
    }

    function switchItemAccess(item, nextMode, button) {
        var isFolder = item._type === 'folder';
        var id = isFolder ? item.folder_id : item.note_id;
        button.disabled = true;
        (isFolder ? updateFolderShareSettings : updateNoteShareSettings)(id, { access_mode: nextMode })
            .then(function() {
                // The list was drawn again: the keyboard stays on this row
                var row = document.querySelector('.shared-item[data-' + (isFolder ? 'folder' : 'note') + '-id="' + id + '"]');
                var redrawn = row && row.querySelector('.shared-access-toggle');
                if (redrawn) redrawn.focus({ preventScroll: true });
            })
            .catch(function(error) {
                button.disabled = false;
                showShareToast(config.txtError + ': ' + error.message);
            });
    }

    function createAccessToggle(icon, help, onClick) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'shared-access-toggle';
        button.title = help;
        button.setAttribute('aria-label', help);
        button.appendChild(icon);
        button.addEventListener('click', function(event) {
            event.preventDefault();
            event.stopPropagation();
            onClick(button);
        });
        return button;
    }

    function renderAccessRight(item) {
        var slot = createAccessSlot('right');
        var mode = getItemAccessMode(item);
        if (!ACCESS_LOOKS[mode]) mode = 'read_only';
        var look = ACCESS_LOOKS[mode];

        var icon = document.createElement('i');
        icon.className = 'lucide ' + look.icon + ' shared-access-icon';

        // Nobody can open it, so what a visitor could do says nothing. A click
        // opens the window of the Revoke button, which makes it accessible
        // again or says which share above it has to be.
        if (isShareInaccessible(item)) {
            icon.className = 'lucide lucide-eye-off shared-access-icon';
            slot.appendChild(createAccessToggle(icon, config.txtShareDisabledHelp, function(button) {
                var revokeBtn = button.closest('.shared-note-item').querySelector('.btn-revoke');
                if (revokeBtn) revokeBtn.click();
            }));
            return slot;
        }

        var nextMode = getNextAccessMode(item, mode);
        if (!nextMode) {
            var label = followsParentFolderAccess(item)
                ? config.txtAccessParentFolderHelp.replace('{{access}}', look.label)
                : look.label;
            icon.title = label;
            icon.setAttribute('role', 'img');
            icon.setAttribute('aria-label', label);
            slot.appendChild(icon);
            return slot;
        }

        var help = (item._type === 'folder' ? config.txtAccessSwitchFolderHelp : config.txtAccessSwitchHelp)
            .replace('{{access}}', look.label)
            .replace('{{next}}', ACCESS_LOOKS[nextMode].label);
        slot.appendChild(createAccessToggle(icon, help, function(button) {
            switchItemAccess(item, nextMode, button);
        }));
        return slot;
    }

    // The password in front of this note comes from the share of a folder it
    // sits in, and from nothing else: that password, and only that one, can
    // be waived for this note alone. A note that also has a share link of its
    // own counts, since the folder password guards that link too; a note with
    // a password of its own does not, that one is its share's business.
    function noteInheritsOnlyFolderPassword(note) {
        return !!note
            && !!note.shared_via_folder
            && !!note.shared_folder_has_password
            && !Number(note.hasPassword);
    }

    // The folder share's password covers this note right now: it exists and
    // the note is not exempted from it. Read on its own, so it also answers
    // for a note that carries a password of its own.
    function folderPasswordAppliesToNote(note) {
        return !!note && !!note.shared_folder_has_password && !Number(note.password_exempt);
    }

    // The padlock itself: a plain icon when there is nothing to act on, a
    // button when clicking it opens the password dialog.
    //   spec: { open: bool, label: string, onClick: function|null }
    function createPasswordIndicator(spec) {
        var icon = document.createElement('i');
        icon.className = 'lucide shared-password-icon '
            + (spec.open ? 'lucide-lock-open is-password-exempt' : 'lucide-lock is-password-protected');

        if (!spec.onClick) {
            icon.title = spec.label;
            icon.setAttribute('aria-label', spec.label);
            return icon;
        }

        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'shared-password-toggle';
        button.title = spec.label;
        button.setAttribute('aria-label', spec.label);
        button.appendChild(icon);
        button.addEventListener('click', function(event) {
            event.preventDefault();
            event.stopPropagation();
            spec.onClick();
        });
        return button;
    }

    // The padlock of a note: closed while a password is asked for, open when
    // the note is exempted from its folder share's password. It is a button
    // in both of the cases the owner can act on from here, its own password
    // and the one inherited from a folder share.
    function appendNotePasswordIndicator(container, note) {
        var inheritsFolderPassword = noteInheritsOnlyFolderPassword(note);
        var isExempt = inheritsFolderPassword && !!Number(note.password_exempt);
        var hasOwnPassword = !!Number(note.hasPassword);

        if (!hasOwnPassword && !inheritsFolderPassword) {
            return;
        }

        if (hasOwnPassword) {
            // Two passwords stand in front of the note when a folder share
            // covers it as well; when that one is waived for this note, only
            // its own is left, and the padlock says which case it is.
            var label = config.txtPasswordOwnHelp;
            if (folderPasswordAppliesToNote(note)) {
                label = config.txtPasswordOwnAndParentHelp;
            } else if (note.shared_folder_has_password) {
                label = config.txtPasswordOwnFolderWaivedHelp;
            }
            container.appendChild(createPasswordIndicator({
                open: false,
                label: label,
                onClick: function() { showNoteOwnPasswordModal(note); }
            }));
            return;
        }

        container.appendChild(createPasswordIndicator({
            open: isExempt,
            label: isExempt ? config.txtPasswordExemptHelp : config.txtPasswordInheritedHelp,
            onClick: function() { showNoteFolderPasswordModal(note, isExempt); }
        }));
    }

    // The padlock of a folder row: the password of this share, which the
    // dialog can remove, or the one of the parent share this folder hangs
    // from, which is that folder's business, not this row's.
    function appendFolderPasswordIndicator(container, folder) {
        if (!folder.password) {
            return;
        }

        if (!folder.is_direct) {
            container.appendChild(createPasswordIndicator({
                open: false,
                label: config.txtPasswordParentFolderHelp,
                onClick: null
            }));
            return;
        }

        container.appendChild(createPasswordIndicator({
            open: false,
            label: config.txtPasswordOwnHelp,
            onClick: function() { showFolderOwnPasswordModal(folder); }
        }));
    }

    // Clicking the padlock of a note that inherits its folder share's
    // password: the password can be waived for this note alone, or asked for
    // again. The folder share and its other notes are never touched.
    function showNoteFolderPasswordModal(note, isExempt) {
        showShareChoiceModal({
            title: config.txtPasswordModalTitle,
            text: isExempt ? config.txtPasswordModalTextExempt : config.txtPasswordModalText,
            actions: [{
                label: isExempt ? config.txtPasswordRestore : config.txtPasswordRemove,
                icon: isExempt ? 'lucide-lock' : 'lucide-lock-open',
                className: 'btn-primary',
                onClick: function() { setNoteFolderPasswordExempt(note.note_id, !isExempt); }
            }],
            closeLabel: config.txtCancel
        });
    }

    // Clicking the padlock of a note that carries a password of its own: it
    // is removed outright, as the share settings dialog would. When a folder
    // share's password covers the note as well, the dialog offers the three
    // ways out: both passwords, the link's one, or the folder's one for this
    // note (which leaves the folder share and its other notes untouched).
    function showNoteOwnPasswordModal(note) {
        if (!note.shared_folder_has_password) {
            showShareChoiceModal({
                title: config.txtPasswordModalTitle,
                text: config.txtPasswordModalTextOwnNote,
                actions: [{
                    label: config.txtPasswordRemoveOwn,
                    icon: 'lucide-lock-open',
                    className: 'btn-primary',
                    onClick: function() { removeNoteOwnPassword(note.note_id); }
                }],
                closeLabel: config.txtCancel
            });
            return;
        }

        // The folder's password exists but is waived for this note: only the
        // note's own password is left, and the waiver can be lifted here too,
        // since this padlock is the only one the row shows.
        if (!folderPasswordAppliesToNote(note)) {
            showShareChoiceModal({
                title: config.txtPasswordModalTitle,
                text: config.txtPasswordModalTextOwnNoteWaived,
                wide: true,
                actions: [
                    {
                        label: config.txtPasswordRemoveOwn,
                        icon: 'lucide-lock-open',
                        className: 'btn-primary',
                        onClick: function() { removeNoteOwnPassword(note.note_id); }
                    },
                    {
                        label: config.txtPasswordRestoreFolder,
                        icon: 'lucide-folder',
                        className: 'btn-primary',
                        onClick: function() { setNoteFolderPasswordExempt(note.note_id, false); }
                    }
                ],
                closeLabel: config.txtCancel
            });
            return;
        }

        showShareChoiceModal({
            title: config.txtPasswordModalTitle,
            text: config.txtPasswordModalTextOwnNoteFolder,
            wide: true,
            actions: [
                {
                    label: config.txtPasswordRemoveBoth,
                    icon: 'lucide-lock-open',
                    className: 'btn-primary',
                    onClick: function() { removeNoteBothPasswords(note.note_id); }
                },
                {
                    label: config.txtPasswordRemoveOwnLink,
                    icon: 'lucide-link',
                    className: 'btn-primary',
                    onClick: function() { removeNoteOwnPassword(note.note_id); }
                },
                {
                    label: config.txtPasswordRemoveFolderForNote,
                    icon: 'lucide-folder',
                    className: 'btn-primary',
                    onClick: function() { setNoteFolderPasswordExempt(note.note_id, true); }
                }
            ],
            closeLabel: config.txtCancel
        });
    }

    function showFolderOwnPasswordModal(folder) {
        showShareChoiceModal({
            title: config.txtPasswordModalTitle,
            text: config.txtPasswordModalTextOwnFolder,
            actions: [{
                label: config.txtPasswordRemoveOwn,
                icon: 'lucide-lock-open',
                className: 'btn-primary',
                onClick: function() { removeFolderOwnPassword(folder.folder_id); }
            }],
            closeLabel: config.txtCancel
        });
    }

    function hasRestrictedAllowedUsers(allowedUsers) {
        return Array.isArray(allowedUsers) && allowedUsers.length > 0;
    }

    function getSharedFolderShareById(folderId) {
        if (folderId === null || folderId === undefined) {
            return null;
        }

        return sharedFolderLookup[String(folderId)] || null;
    }

    function noteHasVisibleRestriction(note) {
        if (!note) {
            return false;
        }

        if (hasRestrictedAllowedUsers(note.allowed_users)) {
            return true;
        }

        if (!note.share_id && note.shared_via_folder) {
            var sharedFolder = getSharedFolderShareById(note.folder_id);
            return !!(sharedFolder && hasRestrictedAllowedUsers(sharedFolder.allowed_users));
        }

        return false;
    }

    function folderHasVisibleRestriction(folder) {
        return hasRestrictedAllowedUsers(folder && folder.allowed_users);
    }

    function sharedItemHasVisibleRestriction(sharedItem) {
        return !!sharedItem && (sharedItem._type === 'shared_with_me_note' || sharedItem._type === 'shared_with_me_folder');
    }

    function appendRestrictedIndicator(container) {
        var restrictedIcon = document.createElement('i');
        restrictedIcon.className = 'lucide lucide-shield shared-restricted-icon';
        restrictedIcon.classList.add('is-restricted');
        restrictedIcon.style.marginLeft = '6px';
        restrictedIcon.style.fontSize = '14px';
        restrictedIcon.style.opacity = '1';
        restrictedIcon.title = config.txtRestrictedHelp || config.txtRestrictedBadge;
        restrictedIcon.setAttribute('aria-label', config.txtRestrictedHelp || config.txtRestrictedBadge);
        container.appendChild(restrictedIcon);
    }

    function renderNoteItem(note) {
        var item = document.createElement('div');
        item.className = 'shared-item shared-note-item';
        item.dataset.noteId = note.note_id;
        item.dataset.itemType = 'note';
        if (note._renderAsChildOfFolderId) {
            item.dataset.parentFolderId = String(note._renderAsChildOfFolderId);
        }
        applyHierarchyDepth(item, note._hierarchyDepth || 0, Boolean(note._renderAsChildOfFolderId));

        var nameContainer = document.createElement('div');
        nameContainer.className = 'note-name-container';

        var typeIcon = document.createElement('i');
        var noteIconClass = (note.icon && note.icon !== 'lucide-sticky-note') ? note.icon : 'lucide-sticky-note';
        typeIcon.className = 'lucide ' + noteIconClass + ' note-icon shared-type-icon';
        if (note.icon_color) {
            typeIcon.style.setProperty('color', window.poznoteIconColorCss ? window.poznoteIconColorCss(note.icon_color) : note.icon_color, 'important');
            typeIcon.setAttribute('data-icon-color', note.icon_color);
        }
        nameContainer.appendChild(typeIcon);

        var noteLink = document.createElement('a');
        noteLink.href = 'index.php?note=' + note.note_id + (config.workspace ? '&workspace=' + encodeURIComponent(config.workspace) : '');
        noteLink.textContent = note.heading || config.txtUntitled;
        noteLink.className = 'note-name';
        // The PATH/FOLDER column is gone: keep the path reachable on hover.
        if (note.folder_path && note.folder_path !== 'Default') {
            noteLink.title = note.shared_via_folder
                ? (config.txtViaFolder + ': ' + note.folder_path)
                : note.folder_path;
        }
        nameContainer.appendChild(noteLink);

        if (noteHasVisibleRestriction(note)) {
            appendRestrictedIndicator(nameContainer);
        }

        var noteShareDisabled = isShareInaccessible(note);
        if (noteShareDisabled) {
            item.classList.add('is-share-disabled');
        }

        item.appendChild(nameContainer);

        item.appendChild(renderAccessCell(note, appendNotePasswordIndicator));

        // A note reached through a folder share has no link of its own: the
        // link column names where it comes from instead of staying empty.
        item.appendChild(renderTokenCell(note.token, note.shared_via_folder ? config.txtNoteSharedThroughFolder : ''));

        var actionsDiv = document.createElement('div');
        actionsDiv.className = 'note-actions';

        // A note shared only through a folder gets the same open / copy /
        // revoke actions as a direct share (its URL goes through the folder
        // token, and revoke targets that folder share). Only the token edit
        // button stays reserved for direct shares.
        if (note.share_id || note.shared_via_folder) {
            var openBtn = document.createElement('button');
            openBtn.className = 'btn btn-sm btn-success';
            openBtn.innerHTML = '<i class="lucide lucide-external-link"></i>';
            openBtn.title = config.txtOpen;
            (function(noteUrl) {
                openBtn.addEventListener('click', function(e) {
                    e.stopPropagation();
                    var normalizedUrl = applyProtocolToPublicUrl(normalizePublicUrl(noteUrl), getPreferredPublicUrlProtocol());
                    window.open(normalizedUrl, '_blank', 'noopener');
                });
            })(note.url);
            actionsDiv.appendChild(openBtn);

            if (note.share_id) {
                var editTokenBtn = document.createElement('button');
                editTokenBtn.className = 'btn btn-sm btn-primary';
                editTokenBtn.innerHTML = '<i class="lucide lucide-pencil"></i>';
                editTokenBtn.title = config.txtEditToken;
                (function(noteRef) {
                    editTokenBtn.addEventListener('click', function() {
                        openEditModalForItem(noteRef);
                    });
                })(note);
                actionsDiv.appendChild(editTokenBtn);
            } else {
                // A note shared through a folder has no link of its own to
                // edit: without a ground, the button opens the dialog the
                // note itself opens (its folder's share, or a link of its own).
                var editInheritedBtn = document.createElement('button');
                editInheritedBtn.className = 'btn btn-sm btn-primary is-inherited';
                editInheritedBtn.innerHTML = '<i class="lucide lucide-pencil"></i>';
                editInheritedBtn.title = config.txtNoteSharedThroughFolder;
                editInheritedBtn.dataset.menuLabel = config.txtEditToken;
                editInheritedBtn.addEventListener('click', function() { showViaFolderModalForItem(note); });
                actionsDiv.appendChild(editInheritedBtn);
            }

            var copyBtn = document.createElement('button');
            copyBtn.className = 'btn btn-sm btn-primary';
            copyBtn.innerHTML = '<i class="lucide lucide-copy"></i>';
            copyBtn.title = config.txtCopyUrl;
            (function(noteUrl) {
                copyBtn.addEventListener('click', function() {
                    var normalizedUrl = applyProtocolToPublicUrl(normalizePublicUrl(noteUrl), getPreferredPublicUrlProtocol());
                    copyItemUrl(normalizedUrl);
                });
            })(note.url);
            actionsDiv.appendChild(copyBtn);
        }

        if (note.share_id || note.shared_via_folder) {
            // The revoke action only ever targets THIS note: its own share,
            // or, for a note reached through a folder share, a per-note block
            // that leaves the folder share and its other notes untouched.
            // The modal and its toggle act on the note's own state only.
            var revokeBtn = document.createElement('button');
            revokeBtn.className = 'btn btn-sm btn-danger btn-revoke';
            revokeBtn.innerHTML = '<i class="lucide lucide-ban"></i>';
            revokeBtn.title = config.txtRevoke;
            (function(noteRef, isDisabled) {
                revokeBtn.addEventListener('click', function() {
                    // Already inaccessible through its disabled folder share,
                    // with no block of its own: nothing at note level can
                    // change its accessibility, so the modal only explains.
                    if (!noteRef.share_id && !isDisabled && (noteRef.shared_folder_disabled || noteRef.shared_folder_blocked)) {
                        showRevokeShareModal({
                            isDisabled: true,
                            text: config.txtRevokeModalTextViaFolderParentDisabled,
                            onDelete: null,
                            onToggle: null
                        });
                        return;
                    }
                    showRevokeShareModal({
                        isDisabled: isDisabled,
                        // Deleting only applies to a note's own share; a note
                        // shared through a folder is toggled, never deleted.
                        onDelete: noteRef.share_id
                            ? function() { revokeNoteShare(noteRef.note_id); }
                            : null,
                        text: noteRef.share_id
                            ? null
                            : (isDisabled ? config.txtRevokeModalTextViaFolderDisabled : config.txtRevokeModalTextViaFolder),
                        onToggle: function(nextDisabled) { setNoteShareDisabled(noteRef.note_id, nextDisabled); }
                    });
                });
            })(note, !!note.disabled);
            actionsDiv.appendChild(revokeBtn);
        }

        item.appendChild(actionsDiv);
        return item;
    }

    function renderFolderItem(folder) {
        var item = document.createElement('div');
        var folderKey = String(folder.folder_id);
        var branchInfo = currentHierarchyBranchMeta[folderKey] || { descendantCount: 0 };
        var isCollapsible = branchInfo.descendantCount > 0;
        var isCollapsed = isCollapsible && !filterText && isFolderCollapsed(folderKey);

        item.className = 'shared-item shared-note-item shared-folder-row';
        item.dataset.folderId = folder.folder_id;
        item.dataset.folderName = folder.folder_name;
        item.dataset.itemType = 'folder';
        item.dataset.hasPassword = folder.password ? '1' : '0';
        item.dataset.collapsible = isCollapsible ? '1' : '0';
        item.dataset.collapsed = isCollapsed ? '1' : '0';
        if (!folder.is_direct) item.classList.add('shared-via-parent');
        if (isCollapsible) item.classList.add('is-collapsible');
        if (isCollapsed) item.classList.add('is-collapsed');
        applyHierarchyDepth(item, folder._hierarchyDepth || 0, false);

        var nameContainer = document.createElement('div');
        nameContainer.className = 'note-name-container';

        var toggleButton = document.createElement('button');
        toggleButton.type = 'button';
        toggleButton.className = 'shared-folder-toggle' + (isCollapsible ? '' : ' is-placeholder');

        if (isCollapsible) {
            toggleButton.title = isCollapsed ? config.txtExpandFolder : config.txtCollapseFolder;
            toggleButton.setAttribute('aria-label', isCollapsed ? config.txtExpandFolder : config.txtCollapseFolder);
            toggleButton.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
            toggleButton.innerHTML = isCollapsed
                ? '<i class="lucide lucide-chevron-right"></i>'
                : '<i class="lucide lucide-chevron-down"></i>';
            (function(folderId) {
                toggleButton.addEventListener('click', function(event) {
                    event.preventDefault();
                    event.stopPropagation();
                    toggleFolderCollapsed(folderId);
                });
            })(folder.folder_id);
        } else {
            toggleButton.setAttribute('aria-hidden', 'true');
            toggleButton.tabIndex = -1;
            toggleButton.innerHTML = '<span class="shared-folder-toggle-placeholder"></span>';
        }

        nameContainer.appendChild(toggleButton);

        var typeIcon = document.createElement('i');
        var folderIconClass = (folder.icon && folder.icon !== 'lucide-folder') ? folder.icon : 'lucide-folder';
        typeIcon.className = 'lucide ' + folderIconClass + ' folder-icon shared-type-icon';
        if (folder.icon_color) {
            typeIcon.style.setProperty('color', window.poznoteIconColorCss ? window.poznoteIconColorCss(folder.icon_color) : folder.icon_color, 'important');
            typeIcon.setAttribute('data-icon-color', folder.icon_color);
        }
        nameContainer.appendChild(typeIcon);

        var folderLink = document.createElement('a');
        folderLink.href = 'index.php?kanban=' + folder.folder_id + (config.workspace ? '&workspace=' + encodeURIComponent(config.workspace) : '');
        folderLink.className = 'folder-name-path note-name';
        folderLink.title = folder.folder_path;
        folderLink.textContent = folder.folder_name;
        nameContainer.appendChild(folderLink);

        var folderCount = document.createElement('span');
        folderCount.className = 'shared-folder-count';
        folderCount.textContent = String(folder.note_count);
        nameContainer.appendChild(folderCount);

        if (folderHasVisibleRestriction(folder)) {
            appendRestrictedIndicator(nameContainer);
        }

        var folderShareDisabled = isShareInaccessible(folder);
        if (folderShareDisabled) {
            item.classList.add('is-share-disabled');
        }

        item.appendChild(nameContainer);

        item.appendChild(renderAccessCell(folder, appendFolderPasswordIndicator));

        // Like a note reached through a folder, a subfolder names where its
        // link comes from
        item.appendChild(renderTokenCell(folder.is_direct ? folder.token : '', folder.is_direct ? '' : config.txtFolderSharedThroughParent));

        var actionsDiv = document.createElement('div');
        actionsDiv.className = 'note-actions';

        var openBtn = document.createElement('button');
        openBtn.className = 'btn btn-sm btn-success';
        openBtn.innerHTML = '<i class="lucide lucide-external-link"></i>';
        openBtn.title = config.txtOpen;
        (function(folderUrl) {
            openBtn.addEventListener('click', function(e) {
                e.stopPropagation();
                var normalizedUrl = applyProtocolToPublicUrl(normalizePublicUrl(folderUrl), getPreferredPublicUrlProtocol());
                window.open(normalizedUrl, '_blank', 'noopener');
            });
        })(getFolderUrl(folder));
        actionsDiv.appendChild(openBtn);

        var editTokenBtn = document.createElement('button');
        editTokenBtn.className = 'btn btn-sm btn-primary' + (folder.is_direct ? '' : ' is-inherited');
        editTokenBtn.innerHTML = '<i class="lucide lucide-pencil"></i>';
        editTokenBtn.title = folder.is_direct ? config.txtEditToken : config.txtFolderSharedThroughParent;
        editTokenBtn.dataset.menuLabel = config.txtEditToken;
        (function(folderRef) {
            editTokenBtn.addEventListener('click', function(e) {
                e.stopPropagation();
                if (folderRef.is_direct) openEditModalForItem(folderRef);
                else showViaFolderModalForItem(folderRef);
            });
        })(folder);
        actionsDiv.appendChild(editTokenBtn);

        var copyBtn = document.createElement('button');
        copyBtn.className = 'btn btn-sm btn-primary';
        copyBtn.innerHTML = '<i class="lucide lucide-copy"></i>';
        copyBtn.title = config.txtCopyUrl;
        (function(folderUrl) {
            copyBtn.addEventListener('click', function(e) {
                e.stopPropagation();
                var normalizedUrl = applyProtocolToPublicUrl(normalizePublicUrl(folderUrl), getPreferredPublicUrlProtocol());
                copyItemUrl(normalizedUrl);
            });
        })(getFolderUrl(folder));
        actionsDiv.appendChild(copyBtn);

        // On a subfolder that follows the share above it, only ever about
        // this subfolder, as on a note reached through a folder
        var revokeBtn = document.createElement('button');
        revokeBtn.className = 'btn btn-sm btn-danger btn-revoke';
        revokeBtn.innerHTML = '<i class="lucide lucide-ban"></i>';
        revokeBtn.title = config.txtRevoke;
        (function(fId, isDisabled) {
            revokeBtn.addEventListener('click', function(e) {
                e.stopPropagation();
                if (!folder.is_direct) {
                    var closedAbove = !folder.share_blocked && folderShareDisabled;
                    showRevokeShareModal({
                        isDisabled: folderShareDisabled,
                        text: closedAbove
                            ? config.txtRevokeModalTextSubfolderParentDisabled
                            : (folder.share_blocked ? config.txtRevokeModalTextSubfolderDisabled : config.txtRevokeModalTextSubfolder),
                        onDelete: null,
                        onToggle: closedAbove ? null : function(nextDisabled) { setFolderShareDisabled(fId, nextDisabled); }
                    });
                    return;
                }
                showRevokeShareModal({
                    isDisabled: isDisabled,
                    onDelete: function() { revokeFolderShare(fId); },
                    onToggle: function(nextDisabled) { setFolderShareDisabled(fId, nextDisabled); }
                });
            });
        })(folder.folder_id, !!folder.disabled);
        actionsDiv.appendChild(revokeBtn);

        item.appendChild(actionsDiv);
        return item;
    }

    function renderSharedWithMeItem(sharedItem) {
        var item = document.createElement('div');
        item.className = 'shared-item shared-note-item shared-with-me-row';
        item.dataset.itemType = sharedItem._type;

        var isFolder = sharedItem._type === 'shared_with_me_folder';

        var nameContainer = document.createElement('div');
        nameContainer.className = 'note-name-container';

        var typeIcon = document.createElement('i');
        var defaultIconClass = isFolder ? 'lucide-folder' : 'lucide-sticky-note';
        var customIconClass = sharedItem.icon || defaultIconClass;
        typeIcon.className = 'lucide ' + customIconClass + ' ' + (isFolder ? 'folder-icon' : 'note-icon') + ' shared-type-icon';
        if (sharedItem.icon_color) {
            typeIcon.style.setProperty('color', window.poznoteIconColorCss ? window.poznoteIconColorCss(sharedItem.icon_color) : sharedItem.icon_color, 'important');
            typeIcon.setAttribute('data-icon-color', sharedItem.icon_color);
        }
        nameContainer.appendChild(typeIcon);

        var nameEl = document.createElement('a');
        nameEl.href = sharedItem.url || '#';
        nameEl.className = 'note-name';
        nameEl.textContent = isFolder ? (sharedItem.folder_name || config.txtUntitled) : (sharedItem.heading || config.txtUntitled);
        bindPwaAwareLink(nameEl, sharedItem.url || '');
        nameContainer.appendChild(nameEl);

        if (sharedItemHasVisibleRestriction(sharedItem)) {
            appendRestrictedIndicator(nameContainer);
        }

        // The PATH/FOLDER column is gone: the owner is shown next to the name.
        var ownerBadge = document.createElement('span');
        ownerBadge.className = 'folder-badge';
        ownerBadge.style.marginLeft = '8px';
        var ownerLabel = config.txtSharedBy + ' ' + (sharedItem.owner_name || '');
        ownerBadge.title = ownerLabel;
        ownerBadge.textContent = ownerLabel;
        nameContainer.appendChild(ownerBadge);

        item.appendChild(nameContainer);

        item.appendChild(renderAccessCell(sharedItem));

        // Token cell — show the actual token (read-only)
        item.appendChild(renderTokenCell(sharedItem.token || '', ''));

        var actionsDiv = document.createElement('div');
        actionsDiv.className = 'note-actions';

        var openBtn = document.createElement('button');
        openBtn.className = 'btn btn-sm btn-primary';
        openBtn.innerHTML = '<i class="lucide lucide-external-link"></i>';
        openBtn.title = config.txtOpen;
        (function(url) {
            openBtn.addEventListener('click', function(e) {
                e.stopPropagation();
                window.open(url, '_blank', 'noopener');
            });
        })(sharedItem.url);
        actionsDiv.appendChild(openBtn);

        item.appendChild(actionsDiv);
        return item;
    }

    // ========== Initialization ==========

    document.addEventListener('DOMContentLoaded', function() {
        var toggleAllFoldersBtn = document.getElementById('toggleAllFoldersBtn');
        if (toggleAllFoldersBtn) {
            toggleAllFoldersBtn.addEventListener('click', function(event) {
                if (shouldExpandAllFolders()) {
                    expandAllFolders();
                } else {
                    collapseAllFolders();
                }
                blurAfterPointerActivation(toggleAllFoldersBtn, event);
            });
        }

        // Text filter
        var filterInput = document.getElementById('filterInput');
        var clearFilterBtn = document.getElementById('clearFilterBtn');

        var urlParams = new URLSearchParams(window.location.search);
        var initialFilter = urlParams.get('filter');
        if (initialFilter && filterInput) {
            filterInput.value = initialFilter;
            filterText = initialFilter.trim().toLowerCase();
            updateClearButton();
        }

        if (filterInput) {
            filterInput.addEventListener('input', function() {
                filterText = this.value.trim().toLowerCase();
                applyFilter();
                updateClearButton();
                syncUrl();
            });
            filterInput.addEventListener('keydown', function(e) {
                if (e.key === 'Escape') {
                    filterInput.value = '';
                    filterText = '';
                    applyFilter();
                    updateClearButton();
                    syncUrl();
                }
            });
        }

        if (clearFilterBtn) {
            clearFilterBtn.addEventListener('click', function() {
                if (filterInput) {
                    filterInput.value = '';
                    filterText = '';
                    applyFilter();
                    updateClearButton();
                    syncUrl();
                    filterInput.focus();
                }
            });
        }

        loadSharedNotes();
    });

    var resizeAdjustTimer = null;
    window.addEventListener('resize', function() {
        clearTimeout(resizeAdjustTimer);
        resizeAdjustTimer = setTimeout(adjustSharedColumnWidths, 150);
    });

    window.loadSharedNotes = loadSharedNotes;
    window.goBackToNotes = goBackToNotes;

})();
