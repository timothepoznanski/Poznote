/**
 * Ctrl+Z / Ctrl+Y in a task list note (issue #1844)
 *
 * A task list note keeps its tasks as JSON in data-tasklist-json on the
 * note entry, written by a dozen paths (add, tick, edit, delete, priority,
 * due date, subtasks, drag, clear completed, uncheck all...). Rather than
 * wiring each of them, one MutationObserver watches that attribute: every
 * change is a step, its old value is what Ctrl+Z writes back, through the
 * same render and save as any task action.
 *
 * js/tasklist-core.js forgets a list's history when it builds the list (the
 * normalisation of a freshly loaded note is not a step), and so does moving
 * a task to another list (js/tasklist-move.js): the task is in the other
 * note by then, taking the move back here would make a copy of it.
 *
 * Not taken back: a reminder that ticking or deleting a task cleared on the
 * server. Text fields keep their own Ctrl+Z (the "Add a task" row while it
 * holds text, the task editor, a subtask field).
 */
(function () {
    'use strict';

    var LIMIT = 50;
    var ATTR = 'data-tasklist-json';
    var histories = new WeakMap();
    var observer = null;

    function isTasklistEntry(element) {
        return !!(element && element.classList && element.classList.contains('noteentry')
            && element.getAttribute('data-note-type') === 'tasklist');
    }

    function historyOf(entry) {
        var history = histories.get(entry);
        if (!history) {
            history = { undo: [], redo: [] };
            histories.set(entry, history);
        }
        return history;
    }

    /**
     * Turn attribute records into steps. The value a record left is the old
     * value of the next record on the same element, or the current one.
     */
    function handle(records, skip) {
        var byEntry = new Map();
        records.forEach(function (record) {
            var entry = record.target;
            if (!isTasklistEntry(entry)) return;
            if (!byEntry.has(entry)) byEntry.set(entry, []);
            byEntry.get(entry).push(record.oldValue);
        });
        byEntry.forEach(function (olds, entry) {
            if (entry === skip) return;
            var history = null;
            for (var i = 0; i < olds.length; i++) {
                var before = olds[i];
                var after = i + 1 < olds.length ? olds[i + 1] : entry.getAttribute(ATTR);
                if (before === null || after === null || before === after) continue;
                history = history || historyOf(entry);
                history.undo.push({ before: before, after: after });
                if (history.undo.length > LIMIT) history.undo.shift();
                history.redo = [];
            }
        });
    }

    function flush(skip) {
        if (observer) handle(observer.takeRecords(), skip);
    }

    function forget(entry) {
        flush(entry);
        if (entry) histories.delete(entry);
    }

    function noteIdOf(entry) {
        var raw = entry.getAttribute('data-note-id') || String(entry.id || '').replace(/^entry/, '');
        var id = parseInt(raw, 10);
        return isNaN(id) ? raw : id;
    }

    function restore(entry, value) {
        var tasks;
        try {
            tasks = JSON.parse(value);
        } catch (e) {
            return false;
        }
        if (!Array.isArray(tasks) || typeof saveAndRenderTasks !== 'function') return false;
        var noteId = noteIdOf(entry);
        saveAndRenderTasks(noteId, tasks);
        // Our own write is not a step
        flush(entry);
        if (typeof markTaskListAsModified === 'function') markTaskListAsModified(noteId);
        return true;
    }

    /**
     * The task list note on screen
     */
    function activeEntry() {
        var entries = document.querySelectorAll('.noteentry[data-note-type="tasklist"]');
        for (var i = 0; i < entries.length; i++) {
            if (entries[i].isConnected && entries[i].getClientRects().length) return entries[i];
        }
        return null;
    }

    function isReadOnly(entry) {
        if (document.body && document.body.classList.contains('shared-workspace-readonly')) return true;
        if (entry.classList.contains('note-lock-readonly')) return true;
        var card = entry.closest('.notecard');
        return !!(card && card.getAttribute('data-note-locked') === '1');
    }

    /**
     * A field with its own undo. The "Add a task" row once emptied has none:
     * its text was just turned into a task, which is what Ctrl+Z takes back.
     */
    function isTextField(target) {
        if (!target || !target.closest) return false;
        if (target.matches && target.matches('textarea.task-input') && target.value === '') return false;
        if (target.closest('textarea, select, [contenteditable]:not([contenteditable="false"]), .cm-editor')) return true;
        var input = target.closest('input');
        return !!(input && !/^(checkbox|radio|button|submit|reset)$/i.test(input.type || ''));
    }

    function isModalOpen() {
        var modals = document.querySelectorAll('.modal, .modal-overlay');
        for (var i = 0; i < modals.length; i++) {
            if (window.getComputedStyle(modals[i]).display !== 'none') return true;
        }
        return false;
    }

    function handleKeydown(e) {
        if (e.defaultPrevented || !(e.ctrlKey || e.metaKey) || e.altKey) return;
        var key = typeof window.poznoteShortcutKey === 'function' ? window.poznoteShortcutKey(e) : String(e.key || '').toLowerCase();
        var isUndo = key === 'z' && !e.shiftKey;
        var isRedo = (key === 'y' && !e.shiftKey) || (key === 'z' && e.shiftKey);
        if (!isUndo && !isRedo) return;
        if (isTextField(e.target) || isModalOpen()) return;
        // The tree has its own Ctrl+Z (js/tree-undo-clipboard.js)
        if (window.PoznotePaneFocus && window.PoznotePaneFocus.isTree()) return;

        var entry = activeEntry();
        if (!entry || isReadOnly(entry)) return;
        flush(null);
        var history = histories.get(entry);
        if (!history) return;
        var from = isUndo ? history.undo : history.redo;
        var step = from[from.length - 1];
        if (!step) return;
        e.preventDefault();
        e.stopPropagation();

        // Every write is seen, so this only fails when something wrote
        // behind the observer's back: the history no longer applies
        if (entry.getAttribute(ATTR) !== (isUndo ? step.after : step.before)) {
            histories.delete(entry);
            return;
        }
        if (!restore(entry, isUndo ? step.before : step.after)) return;
        from.pop();
        (isUndo ? history.redo : history.undo).push(step);
    }

    function init() {
        if (typeof MutationObserver === 'undefined' || observer) return;
        observer = new MutationObserver(function (records) { handle(records, null); });
        observer.observe(document.documentElement, {
            subtree: true,
            attributes: true,
            attributeFilter: [ATTR],
            attributeOldValue: true
        });
        document.addEventListener('keydown', handleKeydown);
    }

    init();

    window.poznoteTasklistUndo = { forget: forget };
})();
