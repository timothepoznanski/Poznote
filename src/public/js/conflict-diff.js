// ============================================================================
// Differences behind a conflict banner (discussion #1865)
// ============================================================================
// The banners above a note that ask which version to keep (js/live-refresh.js:
// a draft from the last visit that the note outgrew, or changes made here
// while the note changed elsewhere) say there are two versions but not what
// differs. Their "Show differences" button opens this window: the saved
// version against the one on this screen, line by line, with the words that
// changed inside a changed line, the unchanged stretches folded.
//
// Red lines exist only in the saved version and green ones only here, so the
// choice reads at once: keeping this version drops the red lines, keeping the
// saved one drops the green ones. The window repeats the banner's choices
// next to Close; picking one closes the window and does exactly what the
// banner's button does (the banner passes them in).
//
// The diff itself is js/revisions-diff.js (window.PoznoteDiff), the one of the
// Revisions page. A task list is compared as one line per task, not as its
// JSON.

(function () {
    'use strict';

    var CONTEXT_LINES = 3;

    var overlay = null;
    var returnFocus = null;

    function tr(key, vars, fallback) {
        return typeof window.t === 'function' ? window.t(key, vars || null, fallback) : fallback;
    }

    // One line per task ("[x] text"), subtasks indented: what a reader
    // compares, where the stored JSON would differ on ids and key order
    function tasklistLines(json) {
        var tasks;
        try {
            tasks = JSON.parse(json);
        } catch (e) {
            return null;
        }
        if (!Array.isArray(tasks)) return null;
        var lines = [];
        tasks.forEach(function (task) {
            if (!task || typeof task !== 'object') return;
            var text = String(task.text || '').replace(/\r\n?/g, '\n').split('\n').join(' / ');
            lines.push((task.completed ? '[x] ' : '[ ] ') + text);
            (Array.isArray(task.subtasks) ? task.subtasks : []).forEach(function (sub) {
                if (!sub || typeof sub !== 'object') return;
                lines.push('    ' + (sub.completed ? '[x] ' : '[ ] ') + String(sub.text || '').replace(/\s*\n\s*/g, ' / '));
            });
        });
        return lines;
    }

    function toLines(text, noteType) {
        if (noteType === 'tasklist') {
            var tasks = tasklistLines(text);
            if (tasks) return tasks;
        }
        var lines = String(text || '').replace(/\r\n?/g, '\n').split('\n');
        if (lines.length && lines[lines.length - 1] === '') lines.pop();
        return lines;
    }

    function cell(className, text) {
        var td = document.createElement('td');
        td.className = className;
        if (text !== undefined) td.textContent = text;
        return td;
    }

    function textCell(parts, fallback) {
        var td = cell('conflict-diff-text');
        if (!parts) {
            td.textContent = fallback;
        } else {
            parts.forEach(function (part) {
                if (part.changed) {
                    var mark = document.createElement('span');
                    mark.className = 'conflict-diff-word';
                    mark.textContent = part.text;
                    td.appendChild(mark);
                } else {
                    td.appendChild(document.createTextNode(part.text));
                }
            });
        }
        if (td.textContent === '') td.classList.add('is-blank');
        return td;
    }

    function row(kind, aLine, bLine, parts, text) {
        var tr_ = document.createElement('tr');
        tr_.className = 'conflict-diff-row' + (kind ? ' is-' + kind : '');
        tr_.appendChild(cell('conflict-diff-ln', aLine === null ? '' : String(aLine + 1)));
        tr_.appendChild(cell('conflict-diff-ln', bLine === null ? '' : String(bLine + 1)));
        tr_.appendChild(cell('conflict-diff-sign', kind === 'del' ? '−' : (kind === 'ins' ? '+' : '')));
        tr_.appendChild(textCell(parts, text));
        return tr_;
    }

    function gapRow(tbody, ops, a, b) {
        var tr_ = document.createElement('tr');
        tr_.className = 'conflict-diff-gap';
        var td = document.createElement('td');
        td.colSpan = 4;
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'conflict-diff-unfold';
        button.textContent = ops.length === 1
            ? tr('conflict_diff.unchanged_line', null, '1 unchanged line')
            : tr('conflict_diff.unchanged_lines', { count: ops.length }, ops.length + ' unchanged lines');
        button.addEventListener('click', function () {
            var fragment = document.createDocumentFragment();
            ops.forEach(function (op) {
                fragment.appendChild(row('', op.aIndex, op.bIndex, null, a[op.aIndex]));
            });
            tr_.parentNode.replaceChild(fragment, tr_);
        });
        td.appendChild(button);
        tr_.appendChild(td);
        tbody.appendChild(tr_);
    }

    // Rows of one hunk: a run of removed lines followed by as many added ones
    // is read as lines that changed, with their words compared
    function hunkRows(tbody, ops, a, b) {
        var i = 0;
        while (i < ops.length) {
            var op = ops[i];
            if (op.type === 'equal') {
                tbody.appendChild(row('', op.aIndex, op.bIndex, null, a[op.aIndex]));
                i++;
                continue;
            }
            var dels = [];
            var ins = [];
            while (i < ops.length && ops[i].type === 'delete') dels.push(ops[i++]);
            while (i < ops.length && ops[i].type === 'insert') ins.push(ops[i++]);
            var paired = dels.length === ins.length;
            var words = [];
            for (var k = 0; paired && k < dels.length; k++) {
                words[k] = window.PoznoteDiff.diffWords(a[dels[k].aIndex], b[ins[k].bIndex]);
                // Mostly rewritten: shown whole rather than speckled
                if (words[k] && words[k].ratio < 0.4) words[k] = null;
            }
            dels.forEach(function (d, index) {
                tbody.appendChild(row('del', d.aIndex, null, words[index] ? words[index].a : null, a[d.aIndex]));
            });
            ins.forEach(function (n, index) {
                tbody.appendChild(row('ins', null, n.bIndex, words[index] ? words[index].b : null, b[n.bIndex]));
            });
        }
    }

    function buildDiff(saved, mine, noteType) {
        var a = toLines(saved, noteType);
        var b = toLines(mine, noteType);
        var ops = window.PoznoteDiff.diffLines(a, b);
        var counts = window.PoznoteDiff.countChanges(ops);
        var wrap = document.createElement('div');
        wrap.className = 'conflict-diff-body';
        if (counts.added === 0 && counts.removed === 0) {
            var same = document.createElement('p');
            same.className = 'conflict-diff-same';
            same.textContent = tr('conflict_diff.identical', null,
                'The text is the same in both versions. Only the title or the tags may differ.');
            wrap.appendChild(same);
            return wrap;
        }
        var table = document.createElement('table');
        table.className = 'conflict-diff-table';
        var tbody = document.createElement('tbody');
        window.PoznoteDiff.groupHunks(ops, CONTEXT_LINES).forEach(function (group) {
            if (group.type === 'gap') {
                gapRow(tbody, group.ops, a, b);
            } else {
                hunkRows(tbody, group.ops, a, b);
            }
        });
        table.appendChild(tbody);
        wrap.appendChild(table);
        return wrap;
    }

    function close() {
        if (!overlay) return;
        if (overlay.parentNode) overlay.parentNode.removeChild(overlay);
        overlay = null;
        document.removeEventListener('keydown', onKeydown, true);
        if (returnFocus && returnFocus.isConnected && typeof returnFocus.focus === 'function') {
            try { returnFocus.focus({ preventScroll: true }); } catch (e) { /* ignore */ }
        }
        returnFocus = null;
    }

    function onKeydown(e) {
        if (e.key === 'Escape' && overlay) {
            e.preventDefault();
            e.stopPropagation();
            close();
        }
    }

    function legend(kind, text) {
        var item = document.createElement('span');
        item.className = 'conflict-diff-legend-item is-' + kind;
        var swatch = document.createElement('span');
        swatch.className = 'conflict-diff-swatch';
        swatch.setAttribute('aria-hidden', 'true');
        item.appendChild(swatch);
        item.appendChild(document.createTextNode(text));
        return item;
    }

    function openShell(actions) {
        close();
        returnFocus = document.activeElement;
        overlay = document.createElement('div');
        overlay.className = 'conflict-diff-overlay';
        var dialog = document.createElement('div');
        dialog.className = 'conflict-diff';
        dialog.setAttribute('role', 'dialog');
        dialog.setAttribute('aria-modal', 'true');
        var titleId = 'conflictDiffTitle';
        dialog.setAttribute('aria-labelledby', titleId);

        var head = document.createElement('div');
        head.className = 'conflict-diff-head';
        var title = document.createElement('h3');
        title.id = titleId;
        title.className = 'conflict-diff-title';
        title.textContent = tr('conflict_diff.title', null, 'Differences between the two versions');
        head.appendChild(title);
        var closeX = document.createElement('button');
        closeX.type = 'button';
        closeX.className = 'conflict-diff-close';
        closeX.setAttribute('aria-label', tr('common.close', null, 'Close'));
        closeX.innerHTML = '<i class="lucide lucide-x" aria-hidden="true"></i>';
        closeX.addEventListener('click', close);
        head.appendChild(closeX);
        dialog.appendChild(head);

        var legendRow = document.createElement('div');
        legendRow.className = 'conflict-diff-legend';
        legendRow.appendChild(legend('del', tr('conflict_diff.only_saved', null, 'Only in the saved version')));
        legendRow.appendChild(legend('ins', tr('conflict_diff.only_mine', null, 'Only in your version')));
        dialog.appendChild(legendRow);

        var content = document.createElement('div');
        content.className = 'conflict-diff-content';
        var loading = document.createElement('p');
        loading.className = 'conflict-diff-same';
        loading.textContent = tr('quick_open.loading', null, 'Loading…');
        content.appendChild(loading);
        dialog.appendChild(content);

        var buttons = document.createElement('div');
        buttons.className = 'conflict-diff-buttons';
        var closeButton = document.createElement('button');
        closeButton.type = 'button';
        closeButton.className = 'btn btn-secondary';
        closeButton.textContent = tr('common.close', null, 'Close');
        closeButton.addEventListener('click', close);
        buttons.appendChild(closeButton);
        // The banner's choices: red for the one that drops the changes made
        // here (Reload, Keep the current version), blue for keeping them
        (actions || []).forEach(function (action) {
            if (!action || typeof action.run !== 'function') return;
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn ' + (action.role === 'discard' ? 'btn-danger' : 'btn-primary');
            button.textContent = action.label;
            button.addEventListener('click', function () {
                close();
                action.run();
            });
            buttons.appendChild(button);
        });
        dialog.appendChild(buttons);

        overlay.appendChild(dialog);
        overlay.addEventListener('mousedown', function (e) {
            if (e.target === overlay) close();
        });
        document.body.appendChild(overlay);
        document.addEventListener('keydown', onKeydown, true);
        closeButton.focus({ preventScroll: true });
        return content;
    }

    /**
     * Open the window. getVersions returns (or resolves to)
     * {saved, mine, type}: the version stored on the server, the one on this
     * screen or in the draft, and the note type. options.actions lists the
     * choices shown next to Close: {label, role: 'keep'|'discard', run}.
     */
    function show(getVersions, options) {
        if (!window.PoznoteDiff) return;
        var content = openShell(options && options.actions);
        Promise.resolve().then(getVersions).then(function (versions) {
            if (!overlay || !content.isConnected) return;
            content.textContent = '';
            content.appendChild(buildDiff(versions.saved, versions.mine, versions.type || 'markdown'));
        }).catch(function (e) {
            console.error('conflict-diff: the versions could not be compared', e);
            if (!overlay || !content.isConnected) return;
            content.textContent = '';
            var failed = document.createElement('p');
            failed.className = 'conflict-diff-same';
            failed.textContent = tr('conflict_diff.error', null, 'The saved version could not be loaded.');
            content.appendChild(failed);
        });
    }

    /** The note as the server stores it now: {content, type} */
    function fetchSavedNote(noteId) {
        return fetch('/api/v1/notes/' + encodeURIComponent(noteId), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' },
            cache: 'no-store'
        }).then(function (response) {
            if (!response.ok) throw new Error('HTTP ' + response.status);
            return response.json();
        }).then(function (data) {
            if (!data || !data.note) throw new Error('no note');
            return { content: String(data.note.content || ''), type: data.note.type || 'markdown' };
        });
    }

    window.poznoteShowConflictDiff = show;
    window.poznoteFetchSavedNote = fetchSavedNote;
})();
