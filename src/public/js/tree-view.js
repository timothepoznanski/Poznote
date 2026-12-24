// ============================================================================
// Folders, all notes or notes by date (discussion #1899)
// ============================================================================
// The first entries of the tree's View options menu (#sidebarTreeViewBtn,
// rendered by index.php) choose how the list is laid out, see
// src/lib/tree-view.php. The server draws the list, so the choice is a cookie
// of this browser (its name is on the group) and the list is rebuilt like
// after a change of sort. The list says which view it was drawn in
// (data-tree-view), which is what the scripts of the tree ask.

(function () {
    'use strict';

    var MAX_AGE = 400 * 24 * 60 * 60;

    function currentView() {
        var list = document.querySelector('#left_col .notes-list-scrollable-content[data-tree-view]');
        return list ? list.getAttribute('data-tree-view') : 'folders';
    }

    // True in the views without folders: no note is dragged there
    // (js/events-drag-drop.js)
    function isFlat() {
        return currentView() !== 'folders';
    }

    function refresh() {
        var done = typeof window.refreshNotesListAfterFolderAction === 'function'
            ? window.refreshNotesListAfterFolderAction()
            : null;
        if (!done || typeof done.then !== 'function') {
            window.location.reload();
            return;
        }
        done.then(function () {
            // Another list: the old scroll position points at nothing in it
            var list = document.querySelector('#left_col .notes-list-scrollable-content');
            if (list) list.scrollTop = 0;
        });
    }

    document.addEventListener('click', function (event) {
        var target = event.target;
        if (!target || typeof target.closest !== 'function') return;
        var item = target.closest('[data-action="set-tree-view"]');
        if (!item) return;

        event.preventDefault();
        var group = item.closest('[data-cookie]');
        var view = item.getAttribute('data-tree-view');
        if (!group || item.getAttribute('aria-checked') === 'true') return;

        document.cookie = group.getAttribute('data-cookie') + '=' + view
            + '; path=/; max-age=' + MAX_AGE + '; samesite=lax'
            + (window.location.protocol === 'https:' ? '; secure' : '');
        // The menu stays open: checked before the list comes back
        group.querySelectorAll('[data-action="set-tree-view"]').forEach(function (entry) {
            var active = entry === item;
            entry.classList.toggle('active-state', active);
            entry.setAttribute('aria-checked', active ? 'true' : 'false');
        });
        refresh();
    });

    window.poznoteTreeView = currentView;
    window.poznoteTreeIsFlat = isFlat;
})();
