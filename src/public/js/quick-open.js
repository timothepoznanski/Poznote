// ============================================================================
// Quick switcher: open a note or a folder by its name (discussion #1865)
// ============================================================================
// Ctrl+O (Cmd+O on a Mac, js/keyboard-shortcuts.js) opens a small window over
// the page. The search bar of the sidebar filters the tree and opens the
// first result; this one only finds titles, as they are typed, and leaves the
// tree and the note on screen alone until a result is picked:
//
//   typing          titles of the notes and names of the folders of the
//                   workspace, every word anywhere in the title or the folder
//                   path, accents and case ignored
//   Up / Down       move through the results
//   Enter / click   open the note in the current tab, a folder's Kanban board
//   Ctrl+Enter      the same in a new tab (Cmd+Enter; a middle click too)
//   Esc             close, the focus goes back where it was
//
// With nothing typed, the notes opened last (the Recent notes section of the
// tree), or the notes modified last when the section is not there.
//
// The titles come from GET /api/v1/notes and the folders from
// GET /api/v1/notes?get_folders=1, the workspace's whole list without the
// note contents, fetched when the window opens; the matching is done here, so
// every key press answers at once. A shortcut note (type "linked") is left
// out: its target is listed under its own title.

(function () {
    'use strict';

    var MAX_RESULTS = 60;
    var MAX_RECENT = 15;
    var CACHE_MS = 30000;

    var overlay = null;
    var dialog = null;
    var input = null;
    var list = null;
    var hint = null;

    var items = [];        // every note and folder of the workspace
    var results = [];      // what the list shows
    var activeIndex = -1;
    var loadedFor = null;  // { workspace, at }
    var loading = false;
    var loadError = false;
    var loadToken = 0;
    var returnFocus = null;

    function tr(key, vars, fallback) {
        return typeof window.t === 'function' ? window.t(key, vars || null, fallback) : fallback;
    }

    function isMac() {
        return /Mac|iPhone|iPad|iPod/.test(navigator.platform || '');
    }

    function currentWorkspace() {
        return typeof getSelectedWorkspace === 'function' ? (getSelectedWorkspace() || '') : '';
    }

    function displayedNoteId() {
        return typeof window.getDisplayedNoteId === 'function' ? window.getDisplayedNoteId() : null;
    }

    // Lower case, accents removed: "Élève" matches "eleve"
    function fold(text) {
        return String(text || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    }

    function noteIconClass(note) {
        var icon = typeof note.icon === 'string' ? note.icon.trim() : '';
        if (icon === '' || icon === 'lucide-file-text') {
            if (note.type === 'tasklist') return 'lucide-list-todo';
            return 'lucide-file-text';
        }
        return /^lucide-[a-z0-9-]+$/.test(icon) ? icon : 'lucide-file-text';
    }

    // ── Data ───────────────────────────────────────────────────────────────

    function fetchJson(url) {
        return fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (response) {
                if (!response.ok) throw new Error('HTTP ' + response.status);
                return response.json();
            });
    }

    function buildItems(notesData, foldersData) {
        var folders = (foldersData && foldersData.folders) || {};
        var built = [];
        Object.keys(folders).forEach(function (key) {
            var folder = folders[key];
            if (!folder || !folder.id) return;
            var path = String(folder.path || folder.name || '');
            var slash = path.lastIndexOf('/');
            built.push({
                kind: 'folder',
                id: String(folder.id),
                title: String(folder.name || ''),
                path: slash > 0 ? path.slice(0, slash) : '',
                icon: 'lucide-folder',
                updated: '',
                haystack: fold(path),
                folded: fold(folder.name)
            });
        });
        var notes = (notesData && notesData.notes) || [];
        notes.forEach(function (note) {
            if (!note || note.type === 'linked') return;
            var folder = note.folder_id != null ? folders[String(note.folder_id)] : null;
            var path = folder ? String(folder.path || folder.name || '') : '';
            var title = String(note.heading || '');
            built.push({
                kind: 'note',
                id: String(note.id),
                title: title,
                path: path,
                icon: noteIconClass(note),
                iconColor: note.icon_color || '',
                updated: String(note.updated || ''),
                haystack: fold(path ? path + '/' + title : title),
                folded: fold(title)
            });
        });
        return built;
    }

    function load() {
        var workspace = currentWorkspace();
        if (loadedFor && loadedFor.workspace === workspace && Date.now() - loadedFor.at < CACHE_MS) {
            return;
        }
        var token = ++loadToken;
        loading = true;
        loadError = false;
        if (!loadedFor || loadedFor.workspace !== workspace) items = [];
        render();
        var query = workspace ? 'workspace=' + encodeURIComponent(workspace) : '';
        Promise.all([
            fetchJson('/api/v1/notes' + (query ? '?' + query : '')),
            fetchJson('/api/v1/notes?get_folders=1' + (query ? '&' + query : ''))
        ]).then(function (responses) {
            if (token !== loadToken) return;
            items = buildItems(responses[0], responses[1]);
            loadedFor = { workspace: workspace, at: Date.now() };
            loading = false;
            update();
        }).catch(function (e) {
            if (token !== loadToken) return;
            console.error('quick-open: the notes could not be loaded', e);
            loading = false;
            loadError = items.length === 0;
            update();
        });
    }

    // ── Matching ───────────────────────────────────────────────────────────

    function scoreOf(item, phrase, words) {
        for (var i = 0; i < words.length; i++) {
            if (item.haystack.indexOf(words[i]) === -1) return -1;
        }
        var title = item.folded;
        if (title === phrase) return 0;
        if (title.indexOf(phrase) === 0) return 1;
        var at = title.indexOf(phrase);
        if (at > 0 && /[\s\-_./([]/.test(title.charAt(at - 1))) return 2;
        if (at > 0) return 3;
        for (var j = 0; j < words.length; j++) {
            if (title.indexOf(words[j]) === -1) return 5;
        }
        return 4;
    }

    function recentResults() {
        var shown = displayedNoteId();
        var byId = {};
        items.forEach(function (item) {
            if (item.kind === 'note') byId[item.id] = item;
        });
        var picked = [];
        var seen = {};
        document.querySelectorAll('#folder-recent a[data-note-db-id]').forEach(function (link) {
            var id = link.getAttribute('data-note-db-id');
            if (!id || seen[id] || id === String(shown) || !byId[id]) return;
            seen[id] = true;
            picked.push(byId[id]);
        });
        if (picked.length === 0) {
            picked = items.filter(function (item) {
                return item.kind === 'note' && item.id !== String(shown);
            }).sort(function (a, b) {
                return a.updated < b.updated ? 1 : (a.updated > b.updated ? -1 : 0);
            });
        }
        return picked.slice(0, MAX_RECENT);
    }

    function search(text) {
        var phrase = fold(text).trim().replace(/\s+/g, ' ');
        if (phrase === '') return recentResults();
        var words = phrase.split(' ');
        var scored = [];
        items.forEach(function (item) {
            var score = scoreOf(item, phrase, words);
            if (score >= 0) scored.push({ item: item, score: score });
        });
        scored.sort(function (a, b) {
            if (a.score !== b.score) return a.score - b.score;
            // Notes first, the one modified last first
            if (a.item.kind !== b.item.kind) return a.item.kind === 'note' ? -1 : 1;
            if (a.item.updated !== b.item.updated) return a.item.updated < b.item.updated ? 1 : -1;
            return a.item.title.length - b.item.title.length;
        });
        return scored.slice(0, MAX_RESULTS).map(function (entry) { return entry.item; });
    }

    // The ranges of the title that match one of the words, in the title's
    // own characters (an accented letter folds to its letter and a mark)
    function matchRanges(title, words) {
        var folded = '';
        var origin = [];
        for (var i = 0; i < title.length; i++) {
            var part = fold(title.charAt(i));
            for (var k = 0; k < part.length; k++) {
                folded += part.charAt(k);
                origin.push(i);
            }
        }
        var marked = [];
        words.forEach(function (word) {
            if (!word) return;
            var from = 0;
            var at;
            while ((at = folded.indexOf(word, from)) !== -1) {
                for (var j = at; j < at + word.length; j++) marked[origin[j]] = true;
                from = at + word.length;
            }
        });
        return marked;
    }

    function appendTitle(container, title, words) {
        var marked = matchRanges(title, words);
        var run = '';
        var runMarked = false;
        function flush() {
            if (run === '') return;
            if (runMarked) {
                var mark = document.createElement('mark');
                mark.className = 'quick-open-match';
                mark.textContent = run;
                container.appendChild(mark);
            } else {
                container.appendChild(document.createTextNode(run));
            }
            run = '';
        }
        for (var i = 0; i < title.length; i++) {
            var isMarked = !!marked[i];
            if (isMarked !== runMarked) {
                flush();
                runMarked = isMarked;
            }
            run += title.charAt(i);
        }
        flush();
    }

    // ── Rendering ──────────────────────────────────────────────────────────

    function setMessage(text) {
        var row = document.createElement('div');
        row.className = 'quick-open-message';
        row.textContent = text;
        list.appendChild(row);
    }

    function render() {
        if (!list) return;
        list.textContent = '';
        var text = input.value;
        var words = fold(text).trim().split(/\s+/).filter(Boolean);

        if (results.length === 0) {
            if (loading && items.length === 0) {
                setMessage(tr('quick_open.loading', null, 'Loading…'));
            } else if (loadError) {
                setMessage(tr('quick_open.error', null, 'The notes could not be loaded.'));
            } else if (text.trim() !== '') {
                setMessage(tr('quick_open.no_results', null, 'No note or folder matches.'));
            }
            input.removeAttribute('aria-activedescendant');
            return;
        }

        if (text.trim() === '') {
            var head = document.createElement('div');
            head.className = 'quick-open-group';
            head.textContent = tr('quick_open.recent', null, 'Recently opened');
            list.appendChild(head);
        }

        results.forEach(function (item, index) {
            var row = document.createElement('div');
            row.className = 'quick-open-item' + (item.kind === 'folder' ? ' is-folder' : '');
            row.id = 'quickOpenOption' + index;
            row.setAttribute('role', 'option');
            row.setAttribute('data-index', String(index));
            row.setAttribute('aria-selected', index === activeIndex ? 'true' : 'false');
            if (index === activeIndex) row.classList.add('is-active');

            var icon = document.createElement('i');
            icon.className = 'lucide ' + item.icon + ' quick-open-icon';
            icon.setAttribute('aria-hidden', 'true');
            // The colour the tree gives the icon, a hex value
            if (item.iconColor && /^#[0-9a-f]{3,8}$/i.test(item.iconColor)) {
                icon.style.color = item.iconColor;
            }
            row.appendChild(icon);

            var label = document.createElement('span');
            label.className = 'quick-open-title';
            appendTitle(label, item.title || tr('quick_open.untitled', null, 'Untitled'), words);
            row.appendChild(label);

            var path = item.path;
            if (path) {
                var where = document.createElement('span');
                where.className = 'quick-open-path';
                where.textContent = path;
                row.appendChild(where);
            }
            if (item.kind === 'folder') {
                var badge = document.createElement('span');
                badge.className = 'quick-open-kind';
                badge.textContent = tr('quick_open.folder', null, 'Folder');
                row.appendChild(badge);
            }
            list.appendChild(row);
        });

        if (activeIndex >= 0) {
            input.setAttribute('aria-activedescendant', 'quickOpenOption' + activeIndex);
        } else {
            input.removeAttribute('aria-activedescendant');
        }
    }

    function update() {
        results = search(input.value);
        activeIndex = results.length ? 0 : -1;
        render();
        list.scrollTop = 0;
    }

    function moveActive(step) {
        if (!results.length) return;
        activeIndex = (activeIndex + step + results.length) % results.length;
        var previous = list.querySelector('.quick-open-item.is-active');
        if (previous) {
            previous.classList.remove('is-active');
            previous.setAttribute('aria-selected', 'false');
        }
        var row = document.getElementById('quickOpenOption' + activeIndex);
        if (row) {
            row.classList.add('is-active');
            row.setAttribute('aria-selected', 'true');
            row.scrollIntoView({ block: 'nearest' });
            input.setAttribute('aria-activedescendant', row.id);
        }
    }

    // ── Opening ────────────────────────────────────────────────────────────

    function openItem(item, newTab) {
        if (!item) return;
        close(false);
        var desktop = window.innerWidth > 800;
        var tabs = window.tabManager;

        if (item.kind === 'folder') {
            if (newTab && desktop && tabs && typeof tabs.openKanbanTab === 'function') {
                if (typeof window.poznoteRequestTreeReveal === 'function') window.poznoteRequestTreeReveal('folder', item.id);
                tabs.openKanbanTab(item.id, item.title);
            } else if (typeof window.navigateToFolder === 'function') {
                window.navigateToFolder(item.id);
            }
            return;
        }

        // Opened and selected in the tree once the note is on screen, as a
        // followed link is
        if (typeof window.poznoteRequestTreeReveal === 'function') window.poznoteRequestTreeReveal('note', item.id);

        if (newTab && desktop && tabs && typeof tabs.openInNewTab === 'function') {
            tabs.openInNewTab(item.id, item.title);
            return;
        }
        var workspace = currentWorkspace();
        var url = 'index.php?note=' + encodeURIComponent(item.id)
            + (workspace ? '&workspace=' + encodeURIComponent(workspace) : '');
        if (typeof window.loadNoteDirectly === 'function') {
            window.loadNoteDirectly(url, item.id, null);
        } else {
            window.location.href = url;
        }
    }

    // ── Window ─────────────────────────────────────────────────────────────

    function build() {
        overlay = document.createElement('div');
        overlay.className = 'quick-open-overlay';
        overlay.id = 'quickOpenOverlay';
        overlay.hidden = true;

        dialog = document.createElement('div');
        dialog.className = 'quick-open';
        dialog.setAttribute('role', 'dialog');
        dialog.setAttribute('aria-modal', 'true');
        dialog.setAttribute('aria-label', tr('quick_open.title', null, 'Open a note or folder'));

        var field = document.createElement('div');
        field.className = 'quick-open-field';
        var searchIcon = document.createElement('i');
        searchIcon.className = 'lucide lucide-search';
        searchIcon.setAttribute('aria-hidden', 'true');
        field.appendChild(searchIcon);

        input = document.createElement('input');
        input.type = 'text';
        input.className = 'quick-open-input';
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-expanded', 'true');
        input.setAttribute('aria-controls', 'quickOpenList');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('autocomplete', 'off');
        input.setAttribute('autocapitalize', 'off');
        input.setAttribute('spellcheck', 'false');
        input.placeholder = tr('quick_open.placeholder', null, 'Note or folder name…');
        field.appendChild(input);
        dialog.appendChild(field);

        list = document.createElement('div');
        list.className = 'quick-open-list';
        list.id = 'quickOpenList';
        list.setAttribute('role', 'listbox');
        dialog.appendChild(list);

        hint = document.createElement('div');
        hint.className = 'quick-open-hint';
        hint.textContent = tr('quick_open.hint', { mod: isMac() ? '⌘' : 'Ctrl' },
            '↑ ↓ to move · Enter to open · ' + (isMac() ? '⌘' : 'Ctrl') + '+Enter in a new tab · Esc to close');
        dialog.appendChild(hint);

        overlay.appendChild(dialog);
        document.body.appendChild(overlay);

        input.addEventListener('input', update);
        input.addEventListener('keydown', onKeydown);
        overlay.addEventListener('mousedown', function (e) {
            if (!dialog.contains(e.target)) {
                e.preventDefault();
                close(true);
            }
        });
        // The input keeps the focus: a click on a row must not take it
        list.addEventListener('mousedown', function (e) {
            e.preventDefault();
        });
        list.addEventListener('mousemove', function (e) {
            var row = e.target.closest('.quick-open-item');
            if (!row) return;
            var index = parseInt(row.getAttribute('data-index'), 10);
            if (index !== activeIndex) moveActive(index - activeIndex);
        });
        list.addEventListener('click', function (e) {
            var row = e.target.closest('.quick-open-item');
            if (!row) return;
            openItem(results[parseInt(row.getAttribute('data-index'), 10)], e.ctrlKey || e.metaKey);
        });
        list.addEventListener('auxclick', function (e) {
            if (e.button !== 1) return;
            var row = e.target.closest('.quick-open-item');
            if (!row) return;
            e.preventDefault();
            openItem(results[parseInt(row.getAttribute('data-index'), 10)], true);
        });
    }

    function onKeydown(e) {
        if (e.isComposing) return;
        var key = e.key;
        if (key === 'Escape') {
            e.preventDefault();
            e.stopPropagation();
            close(true);
        } else if (key === 'ArrowDown' || key === 'ArrowUp') {
            e.preventDefault();
            moveActive(key === 'ArrowDown' ? 1 : -1);
        } else if (key === 'Enter') {
            e.preventDefault();
            e.stopPropagation();
            if (activeIndex >= 0) openItem(results[activeIndex], e.ctrlKey || e.metaKey);
        } else if (key === 'Tab') {
            // Nothing else in the window takes the focus
            e.preventDefault();
            moveActive(e.shiftKey ? -1 : 1);
        }
    }

    function isOpen() {
        return !!(overlay && !overlay.hidden);
    }

    function open() {
        if (!document.body) return;
        if (!overlay) build();
        if (isOpen()) {
            input.select();
            return;
        }
        returnFocus = document.activeElement;
        overlay.hidden = false;
        document.body.classList.add('quick-open-shown');
        input.value = '';
        results = [];
        activeIndex = -1;
        input.focus();
        load();
        // The list of the last opening while it is fetched again
        update();
    }

    function close(restoreFocus) {
        if (!isOpen()) return;
        overlay.hidden = true;
        document.body.classList.remove('quick-open-shown');
        if (restoreFocus && returnFocus && typeof returnFocus.focus === 'function' && returnFocus.isConnected) {
            try { returnFocus.focus({ preventScroll: true }); } catch (e) { /* ignore */ }
        }
        returnFocus = null;
    }

    window.poznoteOpenQuickSwitcher = open;
    window.poznoteCloseQuickSwitcher = function () { close(true); };
})();
