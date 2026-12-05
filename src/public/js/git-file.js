/**
 * "File from a Git repository" (discussion #1852).
 *
 * The slash menu entry opens a small dialog where the address of a file is
 * pasted (GitHub, GitLab, Forgejo / Gitea, line range in the anchor). The
 * server reads the file (POST /api/v1/git-sync/file, lib/git-file.php) and the
 * note receives an ordinary code block followed by a source line:
 *
 *     ```yaml
 *     services: ...
 *     ```
 *     *Git: [owner/repo › docker-compose.yml](https://github.com/...) · main @ 1a2b3c4 · 2026-12-05 10:12*
 *
 * The text lives in the note, so search, offline, export, sharing and the
 * assistant see it like any other block; nothing is fetched when the note is
 * displayed. The source line is plain Markdown (an italic line with a link),
 * readable anywhere the note goes. The "Refresh" button drawn at its end, in
 * the preview (here) and in the Live preview and Rich text views
 * (GitRefreshWidget of build/markdown-editor/src/live-preview.js), fetches the
 * file again from the address of the link and rewrites the block, keeping the
 * fence language the person may have changed. Editing the address (another
 * branch, a commit, other lines) and refreshing is how a block is repointed.
 */
(function () {
    'use strict';

    // The source line: "*Git: [label](address) ...*", alone on its line.
    // Same shape as the paragraph the two parsers mark as .git-file-source.
    var SOURCE_LINE = /^\*Git: \[(?:\\.|[^\]\\])*\]\(([^)\s]+)\)[^\n]*\*\s*$/;
    var OPENING_FENCE = /^\s*```/;
    var CLOSING_FENCE = /^\s*```\s*$/;

    function t(key, params, fallback) {
        return typeof window.t === 'function' ? window.t(key, params || null, fallback) : fallback;
    }

    function toast(text, warning) {
        if (typeof window.poznoteShowToast === 'function') {
            window.poznoteShowToast(text, warning ? { variant: 'warning' } : undefined);
        }
    }

    function escapeMarkdown(text) {
        return String(text).replace(/([\\`*_[\]<>$~=|])/g, '\\$1');
    }

    function pad(n) {
        return n < 10 ? '0' + n : String(n);
    }

    function now() {
        var d = new Date();
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes());
    }

    /**
     * The source line for a fetched file. A pinned commit is shown once,
     * a branch or a tag with the commit it pointed at.
     */
    function sourceLine(file) {
        var label = file.repo + ' › ' + file.path;
        if (file.lines) {
            label += ' (L' + file.lines[0] + (file.lines[1] !== file.lines[0] ? '-L' + file.lines[1] : '') + ')';
        }
        var sha = String(file.commit || '').slice(0, 7);
        var pinned = /^[0-9a-f]{7,64}$/i.test(file.ref) && String(file.commit).indexOf(file.ref.toLowerCase()) === 0;
        var version = pinned ? sha : escapeMarkdown(file.ref) + ' @ ' + sha;
        var address = String(file.url).replace(/\(/g, '%28').replace(/\)/g, '%29');
        return '*Git: [' + escapeMarkdown(label) + '](' + address + ') · ' + version + ' · ' + now() + '*';
    }

    /**
     * A line of the file that would close the fence ("```") gets a zero-width
     * space in front of it, the convention of the 7.0 conversion that the copy
     * buttons undo (js/copy-code-on-focus.js).
     */
    function fencedBody(content) {
        return String(content).replace(/^(\s*)(```)/gm, '$1​$2');
    }

    function blockMarkdown(info, file) {
        return '```' + info + '\n' + fencedBody(file.content) + '\n```\n' + sourceLine(file);
    }

    function errorMessage(code, usedToken) {
        switch (code) {
            case 'unsupported_url':
                return t('git_file.errors.unsupported_url', null, 'This address is not a file of a GitHub, GitLab, Forgejo or Gitea repository.');
            case 'not_found':
                return usedToken
                    ? t('git_file.errors.not_found_token', null, 'File or branch not found, or your Git Sync token cannot read this repository.')
                    : t('git_file.errors.not_found', null, 'File or branch not found. A private repository can only be read with the Git Sync token of your account, on the same host.');
            case 'no_access':
                return t('git_file.errors.no_access', null, 'The repository host refused access to this file.');
            case 'too_large':
                return t('git_file.errors.too_large', null, 'This file is larger than 1 MB.');
            case 'not_text':
                return t('git_file.errors.not_text', null, 'This file is not a text file.');
            case 'lines_out_of_range':
                return t('git_file.errors.lines_out_of_range', null, 'The file has fewer lines than the range asks for.');
            case 'blocked':
                return t('git_file.errors.blocked', null, 'The server is not allowed to reach this host. An administrator can allow it in Settings > Local network access.');
            default:
                return t('git_file.errors.unreachable', null, 'The repository host did not answer. Try again later.');
        }
    }

    /** POST the address; resolves with the file, rejects with a message. */
    function fetchFile(address) {
        return fetch('api/v1/git-sync/file', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ url: address })
        }).then(function (response) {
            return response.json().catch(function () { return {}; });
        }, function () {
            return { success: false, error: 'unreachable' };
        }).then(function (data) {
            if (data && data.success && typeof data.content === 'string') return data;
            throw new Error(errorMessage(data && data.error, !!(data && data.used_token)));
        });
    }

    // ------------------------------------------------------------------
    // The dialog
    // ------------------------------------------------------------------

    var modal = null;
    var onInsert = null;

    function buildModal() {
        modal = document.createElement('div');
        modal.id = 'gitFileModal';
        modal.className = 'modal';
        modal.style.display = 'none';
        modal.innerHTML =
            '<div class="modal-content git-file-modal-content" role="dialog" aria-modal="true" aria-labelledby="gitFileModalTitle">' +
                '<div class="modal-header"><h3 id="gitFileModalTitle"></h3></div>' +
                '<div class="modal-body">' +
                    '<label class="git-file-modal-label" for="gitFileModalUrl"></label>' +
                    '<input type="url" id="gitFileModalUrl" class="git-file-modal-input" autocomplete="off" autocapitalize="off" spellcheck="false">' +
                    '<p class="git-file-modal-help"></p>' +
                    '<p class="git-file-modal-error" role="alert" hidden></p>' +
                '</div>' +
                '<div class="modal-buttons">' +
                    '<button type="button" class="git-file-modal-settings" data-git-file="settings"></button>' +
                    '<button type="button" class="btn-cancel" data-git-file="cancel"></button>' +
                    '<button type="button" class="btn-primary" data-git-file="insert"></button>' +
                '</div>' +
            '</div>';
        document.body.appendChild(modal);

        modal.querySelector('#gitFileModalTitle').textContent = t('git_file.modal.title', null, 'File from a Git repository');
        modal.querySelector('.git-file-modal-label').textContent = t('git_file.modal.label', null, 'Address of the file');
        modal.querySelector('#gitFileModalUrl').placeholder = 'https://github.com/owner/repo/blob/main/path/to/file';
        modal.querySelector('.git-file-modal-help').textContent = t('git_file.modal.help', null,
            'Paste the address of the file as your browser shows it on GitHub, GitLab, Forgejo or Gitea. To keep only some lines, click the number of the first line on the site, then Shift-click the number of the last one, and the address ends with #L10-L40. A public repository needs nothing more. A private one is read with the Git Sync token of your account, on the same host.');
        // The page that sets the Git Sync token, for a private repository. In a
        // new tab: the note and the place the block goes stay where they are,
        // and Insert works once the token is saved.
        modal.querySelector('[data-git-file="settings"]').textContent = t('git_file.modal.token_settings', null, 'Set up the Git Sync token');
        modal.querySelector('[data-git-file="cancel"]').textContent = t('common.cancel', null, 'Cancel');
        modal.querySelector('[data-git-file="insert"]').textContent = t('git_file.modal.insert', null, 'Insert');

        modal.addEventListener('click', function (event) {
            if (event.target.closest('[data-git-file="settings"]')) {
                window.open('git_sync.php', '_blank', 'noopener');
            } else if (event.target === modal || event.target.closest('[data-git-file="cancel"]')) {
                closeModal();
            } else if (event.target.closest('[data-git-file="insert"]')) {
                submit();
            }
        });
        modal.querySelector('#gitFileModalUrl').addEventListener('keydown', function (event) {
            if (event.key === 'Enter' && !event.isComposing) {
                event.preventDefault();
                submit();
            } else if (event.key === 'Escape') {
                event.preventDefault();
                closeModal();
            }
        });
    }

    function setBusy(busy) {
        var button = modal.querySelector('[data-git-file="insert"]');
        button.disabled = busy;
        button.textContent = busy ? t('git_file.loading', null, 'Fetching…') : t('git_file.modal.insert', null, 'Insert');
        modal.querySelector('#gitFileModalUrl').readOnly = busy;
    }

    function showError(message) {
        var error = modal.querySelector('.git-file-modal-error');
        error.textContent = message || '';
        error.hidden = !message;
    }

    function closeModal() {
        if (modal) modal.style.display = 'none';
        onInsert = null;
    }

    function submit() {
        var input = modal.querySelector('#gitFileModalUrl');
        var address = input.value.trim();
        if (!address || input.readOnly) return;
        showError('');
        setBusy(true);
        fetchFile(address).then(function (file) {
            var insert = onInsert;
            setBusy(false);
            closeModal();
            if (insert) insert(blockMarkdown(file.language || 'text', file));
        }, function (error) {
            setBusy(false);
            showError(error.message);
        });
    }

    /**
     * Open the dialog. insert(markdown) puts the block where the slash menu
     * was opened (js/slash-command.js keeps that place for it, and adds the
     * blank line that keeps the source line a paragraph of its own).
     */
    window.openGitFileModal = function (insert) {
        if (!modal) buildModal();
        onInsert = insert;
        var input = modal.querySelector('#gitFileModalUrl');
        input.value = '';
        showError('');
        setBusy(false);
        modal.style.display = 'flex';
        input.focus();
        setTimeout(function () { input.focus(); }, 50);
    };

    // ------------------------------------------------------------------
    // Refresh
    // ------------------------------------------------------------------

    function noteParts(element) {
        var note = element.closest('.noteentry');
        if (!note) return null;
        var api = window.PoznoteMarkdownCodeMirror;
        var editor = note.querySelector('.markdown-editor');
        if (!api || !editor || typeof api.getValue !== 'function' || typeof api.replaceRange !== 'function'
            || (typeof api.isCodeMirrorEditor === 'function' && !api.isCodeMirrorEditor(editor))) {
            return null;
        }
        return { note: note, noteId: note.id.replace('entry', ''), api: api, editor: editor };
    }

    /** The source lines that are source lines of a block, outside code. */
    function sourceLineIndexes(lines) {
        var found = [];
        var inFence = false;
        for (var i = 0; i < lines.length; i++) {
            if (OPENING_FENCE.test(lines[i])) {
                inFence = !inFence;
                continue;
            }
            if (!inFence && SOURCE_LINE.test(lines[i])) found.push(i);
        }
        return found;
    }

    /** Which line of the source a button stands on. */
    function lineOfButton(button, parts, lines) {
        if (button.classList.contains('cm-live-git-refresh')) {
            if (typeof parts.api.getPosAtCoords !== 'function' || typeof parts.api.getLineAt !== 'function') return -1;
            var rect = button.getBoundingClientRect();
            var pos = parts.api.getPosAtCoords(parts.editor, rect.left - 4, rect.top + rect.height / 2);
            if (pos === null) return -1;
            var line = parts.api.getLineAt(parts.editor, pos);
            return line ? parts.api.getValue(parts.editor).slice(0, line.from).split('\n').length - 1 : -1;
        }
        var paragraph = button.closest('.git-file-source');
        var index = paragraph ? parseInt(paragraph.getAttribute('data-line'), 10) : NaN;
        if (!isNaN(index) && lines[index] !== undefined && SOURCE_LINE.test(lines[index])) return index;
        // The preview's line numbers can drift: the nth source line drawn is
        // the nth one of the source
        var preview = button.closest('.markdown-preview');
        if (!preview || !paragraph) return -1;
        var drawn = Array.prototype.indexOf.call(preview.querySelectorAll('.git-file-source'), paragraph);
        var sources = sourceLineIndexes(lines);
        return drawn >= 0 && drawn < sources.length ? sources[drawn] : -1;
    }

    function refresh(button) {
        var parts = noteParts(button);
        if (!parts || button.classList.contains('is-busy')) return;
        var card = parts.note.closest('.notecard');
        if (card && card.getAttribute('data-note-locked') === '1') return;

        var lines = parts.api.getValue(parts.editor).split('\n');
        var sourceIndex = lineOfButton(button, parts, lines);
        var match = sourceIndex >= 0 ? SOURCE_LINE.exec(lines[sourceIndex] || '') : null;
        // The block is right above its source line
        var closing = sourceIndex - 1;
        var opening = -1;
        if (match && closing > 0 && CLOSING_FENCE.test(lines[closing])) {
            for (var i = closing - 1; i >= 0; i--) {
                if (OPENING_FENCE.test(lines[i])) { opening = i; break; }
            }
        }
        if (opening < 0) {
            toast(t('git_file.errors.source_missing', null, 'No code block was found right above this source line.'), true);
            return;
        }

        var address = match[1].replace(/%28/gi, '(').replace(/%29/gi, ')');
        var info = lines[opening].replace(/^\s*```/, '').trim();
        var previousBody = lines.slice(opening + 1, closing).join('\n');
        var previousLine = lines[sourceIndex];

        confirmRefresh().then(function (confirmed) {
            if (!confirmed) return;
            run();
        });

        function run() {
            button.classList.add('is-busy');
            fetchFile(address).then(function (file) {
                button.classList.remove('is-busy');
                // The note may have changed while the provider answered
                var current = parts.api.getValue(parts.editor).split('\n');
                if (current[sourceIndex] !== previousLine || current[opening] !== lines[opening] || current[closing] !== lines[closing]
                    || current.slice(opening + 1, closing).join('\n') !== previousBody) {
                    toast(t('git_file.errors.changed', null, 'The note changed meanwhile. Refresh again.'), true);
                    return;
                }
                var unchanged = fencedBody(file.content) === previousBody;
                var replacement = blockMarkdown(info, file);
                var from = 0;
                for (var j = 0; j < opening; j++) from += current[j].length + 1;
                var to = from;
                for (var k = opening; k <= sourceIndex; k++) to += current[k].length + (k < sourceIndex ? 1 : 0);

                // The caret stays where it was, moved with the text after the block
                var selection = typeof parts.api.getSelectionOffsets === 'function' ? parts.api.getSelectionOffsets(parts.editor) : null;
                var anchor = null;
                if (selection) {
                    var caret = Math.min(selection.start, selection.end);
                    anchor = caret < from ? caret : (caret > to ? caret + replacement.length - (to - from) : from);
                }

                window.noteid = parts.noteId;
                if (!(anchor !== null && typeof parts.api.replaceRangeKeepSelection === 'function'
                    && parts.api.replaceRangeKeepSelection(parts.editor, from, to, replacement, anchor))) {
                    parts.api.replaceRange(parts.editor, from, to, replacement);
                }

                var preview = parts.note.querySelector('.markdown-preview');
                if (preview && preview.offsetParent !== null && typeof window.renderMarkdownPreview === 'function') {
                    window.renderMarkdownPreview(preview, parts.api.getValue(parts.editor), parts.noteId);
                }
                toast(unchanged
                    ? t('git_file.up_to_date', null, 'Already up to date')
                    : t('git_file.refreshed', null, 'Code block updated'));
            }, function (error) {
                button.classList.remove('is-busy');
                toast(error.message, true);
            });
        }
    }

    /**
     * The limits of a refresh, said before each one: GitHub's request limit
     * (GitHub's, not Poznote's), the token rule for a private repository and
     * the size cap. Resolves with true when the person goes on.
     * The note is checked again once the file is back (refresh()), so an edit
     * made while this dialog is open is never overwritten.
     */
    function confirmRefresh() {
        var title = t('git_file.refresh', null, 'Refresh from the repository');
        var message = t('git_file.refresh_confirm.message', null,
            'Without a token, GitHub accepts 60 requests an hour for the whole Poznote server, shared by all its users, and a refresh uses two. This limit is set by GitHub, not by Poznote. When the Git Sync token of your account is used, GitHub raises it to 5,000 requests an hour.\n\n'
            + 'A private repository can only be read with the Git Sync token of your account, on the same host as your Git Sync configuration. Files are limited to 1 MB of text.');
        if (window.modalAlert && typeof window.modalAlert.confirm === 'function') {
            return window.modalAlert.confirm(message, title, {
                alertType: 'info',
                confirmText: t('git_file.refresh_confirm.button', null, 'Refresh')
            });
        }
        return Promise.resolve(window.confirm(message));
    }

    function refreshButton() {
        var button = document.createElement('button');
        var label = t('git_file.refresh', null, 'Refresh from the repository');
        button.type = 'button';
        button.className = 'git-file-refresh';
        button.title = label;
        button.setAttribute('aria-label', label);
        button.innerHTML = '<i class="lucide lucide-refresh-cw" aria-hidden="true"></i>';
        return button;
    }

    /**
     * Give each source line of a freshly drawn preview its Refresh button.
     * Called by setupPreviewInteractivity() (js/markdown-actions.js).
     */
    window.poznoteDecorateGitFileSources = function (noteId, root) {
        if (!root || !root.querySelectorAll) return;
        var list = root.matches && root.matches('.git-file-source') ? [root] : root.querySelectorAll('.git-file-source');
        Array.prototype.forEach.call(list, function (paragraph) {
            if (!paragraph.querySelector('.git-file-refresh')) paragraph.appendChild(refreshButton());
        });
    };

    var BUTTONS = '.git-file-refresh, .cm-live-git-refresh';

    // Pressing the button must neither move the caret nor flip the preview
    // into the editor, which the plain click on a preview does
    document.addEventListener('mousedown', function (event) {
        if (event.target.closest && event.target.closest(BUTTONS)) {
            event.preventDefault();
            event.stopPropagation();
        }
    }, true);

    document.addEventListener('click', function (event) {
        var button = event.target.closest && event.target.closest(BUTTONS);
        if (!button) return;
        event.preventDefault();
        event.stopPropagation();
        refresh(button);
    }, true);
})();
