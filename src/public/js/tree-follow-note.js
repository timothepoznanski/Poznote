// ============================================================================
// The notes tree follows the open note (discussion #1865)
// ============================================================================
// "Follow the open note" of the tree's view options menu (index.php, the
// account's sidebar_follow_note setting, off by default). While it is on,
// every note shown, whatever showed it (a tab, Alt+Up/Down, a link, Back, the
// quick switcher), gets its folders opened in the tree and the tree scrolled
// to its row, as a followed link does.
//
// The reveal is the quiet one of js/utils-folder-tree.js: the folders are only
// painted open, not saved in folders.tree_open, so following the notes around
// never reopens on every device the folders closed on purpose, and a link
// followed just before (a non-quiet request in flight) keeps the lead. A row
// already on screen is not scrolled to.
//
// js/note-loader.js calls window.poznoteFollowNoteInTree() once a note is on
// screen; a note rendered with the page is followed here on load. On a phone
// the list already shows the landing note (js/index-events.js).

(function () {
    'use strict';

    var enabled = !!(window.POZNOTE_CONFIG && window.POZNOTE_CONFIG.treeFollowsNote);

    function follow(noteId) {
        if (!enabled || !/^\d+$/.test(String(noteId))) return;
        if (typeof window.poznoteRequestTreeReveal !== 'function') return;
        window.poznoteRequestTreeReveal('note', String(noteId), { quiet: true });
    }

    window.poznoteFollowNoteInTree = follow;
    window.poznoteTreeFollowsNote = function () { return enabled; };

    function paintItem(item, on) {
        item.classList.toggle('active-state', on);
        item.setAttribute('aria-checked', on ? 'true' : 'false');
        var label = item.querySelector('[data-label-on]');
        if (label) label.textContent = label.getAttribute(on ? 'data-label-on' : 'data-label-off') || '';
    }

    function setEnabled(on) {
        enabled = on;
        if (window.POZNOTE_CONFIG) window.POZNOTE_CONFIG.treeFollowsNote = on;
        document.querySelectorAll('[data-action="toggle-tree-follow-note"]').forEach(function (item) {
            paintItem(item, on);
        });
    }

    function displayedNoteId() {
        return typeof window.getDisplayedNoteId === 'function' ? window.getDisplayedNoteId() : null;
    }

    var saving = false;
    document.addEventListener('click', function (event) {
        var item = event.target && typeof event.target.closest === 'function'
            ? event.target.closest('[data-action="toggle-tree-follow-note"]')
            : null;
        if (!item || saving) return;
        event.preventDefault();
        var previous = enabled;
        saving = true;
        setEnabled(!previous);
        // Turned on: the note on screen is the first one followed
        if (!previous) follow(displayedNoteId());
        fetch('/api/v1/settings/sidebar_follow_note', {
            method: 'PUT',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({ value: previous ? '0' : '1' })
        })
            .then(function (response) { return response.json(); })
            .then(function (result) {
                if (!result || !result.success) throw new Error('save rejected');
            })
            .catch(function (e) {
                console.error('tree-follow-note: the setting could not be saved', e);
                setEnabled(previous);
            })
            .then(function () {
                saving = false;
            });
    });

    function start() {
        if (!enabled || window.innerWidth <= 800) return;
        follow(displayedNoteId());
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
