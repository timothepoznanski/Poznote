// ============================================================================
// View options menu of the notes tree
// ============================================================================
// The three-dot toggle at the right end of the rule after Favorites
// (#sidebarTreeOptionsBtn, notes_list.php) opens #tree-options-menu, rendered
// by index.php: the sort mode, the tree indentation, the offline dots and the
// lock of every note.
//
// This file only opens, places and closes the menu. Each item keeps the
// data-action its former button had, handled where it was:
//   set-tree-view       js/tree-view.js
//   set-note-sort       js/note-sort-cycle.js
//   toggle-offline-dots js/offline-marks.js
//   toggle-lock-all-notes js/lock-all-notes.js
//   open-tree-follow-settings js/tree-follow-note.js
// The cross (close-tree-options-menu) only closes, like any item does here.
// The indentation and row spacing sliders have no data-action, so using them
// keeps the menu open; js/tree-indent-slider.js handles them.
//
// Both the toggle and the menu are rendered inside #left_col, so a sidebar
// refresh replaces them: they are looked up on every use.

(function () {
    'use strict';

    function getMenu() {
        return document.getElementById('tree-options-menu');
    }

    function getToggle() {
        return document.querySelector('[data-action="toggle-tree-options-menu"]');
    }

    function closeOtherMenus() {
        if (typeof closeFolderActionsMenu === 'function') closeFolderActionsMenu();
        if (typeof closeNoteActionsMenu === 'function') closeNoteActionsMenu();
        if (typeof window.closeCreateMenu === 'function') window.closeCreateMenu();
        if (typeof window.closeFavoritesMenu === 'function') window.closeFavoritesMenu();
    }

    function isOpen() {
        var menu = getMenu();
        return !!(menu && menu.classList.contains('show'));
    }

    function markToggle(open) {
        var toggle = getToggle();
        if (!toggle) return;
        toggle.classList.toggle('open', open);
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    function close() {
        var menu = getMenu();
        if (menu) menu.classList.remove('show');
        markToggle(false);
    }

    function open(toggle) {
        var menu = getMenu();
        if (!menu || typeof adjustMenuPosition !== 'function') return;
        closeOtherMenus();
        if (typeof syncActionsMenuSeparators === 'function') syncActionsMenuSeparators(menu);
        menu.classList.add('show');
        markToggle(true);
        // To the right of the toggle, over the note: the toggle is at the
        // column's right end, aligned inside it the menu covered the tree
        adjustMenuPosition(menu, toggle, { escapeColumn: true });
    }

    document.addEventListener('click', function (event) {
        var target = event.target;
        if (!target || typeof target.closest !== 'function') return;

        var toggle = target.closest('[data-action="toggle-tree-options-menu"]');
        if (toggle) {
            event.preventDefault();
            event.stopPropagation();
            if (isOpen()) {
                close();
            } else {
                open(toggle);
            }
            return;
        }

        // An item closes the menu, then its click carries on to the listener
        // of its data-action. A view or an order leaves it open, to try
        // several while watching the tree: the refresh that follows rebuilds
        // the menu and keepSidebarMenuOpen() (js/utils-menus.js) reopens it.
        var item = target.closest('#tree-options-menu [data-action]');
        if (item) {
            if (!/^set-(tree-view|note-sort)$/.test(item.getAttribute('data-action'))) close();
            return;
        }

        // Outside click, including on the toggle of another menu
        if (isOpen() && !target.closest('#tree-options-menu')) close();
    }, true);

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && isOpen()) close();
    });

    // A greyed order does nothing and leaves the menu open. On window, ahead of
    // every listener of the document.
    window.addEventListener('click', function (event) {
        var target = event.target;
        if (!target || typeof target.closest !== 'function') return;
        if (!target.closest('#tree-options-menu .folder-actions-menu-item[aria-disabled="true"]')) return;
        event.preventDefault();
        event.stopPropagation();
    }, true);

    window.closeTreeOptionsMenu = close;
})();
