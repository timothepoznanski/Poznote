// Embedded notes (discussion 1853): another note, or one section of it,
// shown inside this one, read only, always as it is now.
//
// The source of the note holds a line that both Markdown parsers rebuild
// into an empty block (js/markdown-parser.js, markdown_parser.php):
//   <div class="note-embed" data-note-embed="12" data-section="setup">
//     <a class="note-embed-link" href="index.php?note=12#section-setup">Title</a>
//   </div>
// written by the "Embed note" entry of the slash menu (by id, so it survives
// a rename or a move), or the Obsidian form typed by hand, ![[Title]] or
// ![[Folder/Title#Section]], which carries data-note-embed-path instead and
// is resolved here by GET /api/v1/notes/resolve, the rules of the path
// argument of the MCP tools (#1738).
//
// This file fills every such block it finds in the page, in the preview, the
// Live preview and Rich text views (the editor draws the line as a widget,
// build/markdown-editor/src/live-preview.js) and the hover preview window:
// - the note is read through the API, so what the reader may not open is not
//   shown (the API answers 403/404 and the block says so);
// - a section is the heading of that name (its slug, as #1758 links name it)
//   and what follows it up to the next heading of the same level or above;
// - an embed inside an embed is filled too, three levels deep at most, and a
//   note never shows itself again further down (circular embed);
// - nothing in the block belongs to the note it sits in: the markup that
//   would let the note's own scripts write into it (data-line, ids, editable
//   checkboxes) is dropped, and presses inside it are stopped before the
//   note's handlers see them, links excepted.
(function () {
    'use strict';

    var MAX_DEPTH = 3;
    var CACHE_TTL = 10000;
    var SECTION_PREFIX = 'section-';
    var DEFAULT_HEADING_SELECTOR = 'h1, h2, h3, h4, h5, h6';

    var noteCache = new Map();
    var pathCache = new Map();
    var scanScheduled = false;

    function tr(key, vars, fallback) {
        return typeof window.t === 'function' ? window.t(key, vars || null, fallback) : fallback;
    }

    function currentWorkspace() {
        if (typeof window.getSelectedWorkspace === 'function') return window.getSelectedWorkspace() || '';
        if (typeof window.selectedWorkspace === 'string') return window.selectedWorkspace;
        return '';
    }

    function cached(map, key, load) {
        var entry = map.get(key);
        if (entry && Date.now() - entry.at < CACHE_TTL) return entry.promise;
        var promise = load();
        map.set(key, { at: Date.now(), promise: promise });
        promise.then(function (result) {
            // A failure is not kept: the next draw asks again
            if (!result || result.error) map.delete(key);
        });
        return promise;
    }

    function getJson(url) {
        return fetch(url, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (data) {
                return { status: response.status, ok: response.ok, data: data || {} };
            });
        }).catch(function () {
            return { status: 0, ok: false, data: {} };
        });
    }

    function errorOf(status) {
        if (status === 404) return 'not_found';
        if (status === 401 || status === 403) return 'forbidden';
        if (status === 409) return 'ambiguous';
        return 'error';
    }

    // ========================================================================
    // FETCHING
    // ========================================================================

    function fetchNote(noteId) {
        return cached(noteCache, String(noteId), function () {
            return getJson('/api/v1/notes/' + encodeURIComponent(noteId)).then(function (answer) {
                if (answer.ok && answer.data.success && answer.data.note) return { note: answer.data.note };
                return { error: errorOf(answer.status) };
            });
        });
    }

    // A path is looked up in the workspace being read first, then in all of
    // them (a path is an address, as #1738 decided)
    function resolvePath(path) {
        var workspace = currentWorkspace();
        return cached(pathCache, workspace + '\u0000' + path, function () {
            var base = '/api/v1/notes/resolve?path=' + encodeURIComponent(path);
            var first = workspace ? getJson(base + '&workspace=' + encodeURIComponent(workspace)) : getJson(base);
            return first.then(function (answer) {
                if (answer.ok && answer.data.success) return answer;
                if (workspace && answer.status === 404) return getJson(base);
                return answer;
            }).then(function (answer) {
                var note = answer.data && (answer.data.note || answer.data);
                if (answer.ok && answer.data.success && note && note.id) return { id: String(note.id) };
                return { error: errorOf(answer.status) };
            });
        });
    }

    // ========================================================================
    // SECTIONS
    // ========================================================================

    function slugOf(text) {
        var panel = window.outlinePanel;
        if (panel && typeof panel.sectionSlug === 'function') return panel.sectionSlug(text);
        var plain = String(text || '');
        try { plain = plain.normalize('NFD').replace(/[̀-ͯ]/g, ''); } catch (e) { /* as typed */ }
        return plain.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 80).replace(/-+$/, '');
    }

    function headingSelector() {
        var panel = window.outlinePanel;
        return (panel && panel.headingSelector) || DEFAULT_HEADING_SELECTOR;
    }

    function headingLevel(element) {
        var panel = window.outlinePanel;
        if (panel && typeof panel.headingLevel === 'function') return panel.headingLevel(element) || 0;
        var match = /^H([1-6])$/.exec(element.tagName);
        return match ? parseInt(match[1], 10) : 0;
    }

    // Two headings of the same name are told apart by their rank, -2, -3
    function assignSlugs(headings) {
        var seen = new Map();
        headings.forEach(function (heading) {
            var base = slugOf(heading.text);
            if (!base) {
                heading.slug = '';
                return;
            }
            var count = (seen.get(base) || 0) + 1;
            seen.set(base, count);
            heading.slug = count === 1 ? base : base + '-' + count;
        });
        return headings;
    }

    /**
     * The heading the section names, and everything after it up to the next
     * heading of its level or above, taken out of `container`. The section is
     * the slug a #1758 link carries, or the heading's text as typed in
     * ![[Title#Heading]]. Null when the note has no such heading.
     */
    function takeSection(container, key) {
        var wanted = String(key || '').trim();
        if (!wanted) return null;
        var wantedSlug = slugOf(wanted);
        if (wanted.indexOf(SECTION_PREFIX) === 0) wanted = wanted.slice(SECTION_PREFIX.length);

        var headings = assignSlugs(Array.prototype.filter.call(container.querySelectorAll(headingSelector()), function (element) {
            return !(element.parentElement && element.parentElement.closest('.note-embed'));
        }).map(function (element) {
            return { element: element, text: (element.textContent || '').trim() };
        }));

        var target = headings.find(function (h) { return h.slug && (h.slug === wanted || h.slug === wantedSlug); })
            || headings.find(function (h) { return h.slug && h.slug === wanted.replace(/-\d+$/, ''); });
        if (!target) return null;

        // A heading inside a toggle or a callout: its section is that block
        var top = target.element;
        while (top.parentElement && top.parentElement !== container) top = top.parentElement;
        if (top.parentElement !== container) return null;

        var level = headingLevel(target.element) || 6;
        var fragment = document.createDocumentFragment();
        var node = top;
        var first = true;
        while (node) {
            var next = node.nextSibling;
            if (!first && node.nodeType === 1 && /^H[1-6]$/.test(node.tagName) && headingLevel(node) <= level) break;
            fragment.appendChild(node);
            first = false;
            node = next;
        }
        return fragment;
    }

    // ========================================================================
    // RENDERING
    // ========================================================================

    function message(text, kind) {
        var p = document.createElement('p');
        p.className = 'note-embed-message' + (kind ? ' is-' + kind : '');
        p.textContent = text;
        return p;
    }

    function errorText(error) {
        if (error === 'not_found') return tr('note_embed.not_found', null, 'This note does not exist, or it was deleted');
        if (error === 'forbidden') return tr('note_embed.forbidden', null, 'You do not have access to this note');
        if (error === 'ambiguous') return tr('note_embed.ambiguous', null, 'Several notes have this name. Embed it from the slash menu, which names the note by its id');
        return tr('note_embed.error', null, 'This note could not be loaded');
    }

    function noteHref(noteId, sectionSlug) {
        return 'index.php?note=' + encodeURIComponent(noteId) + (sectionSlug ? '#' + SECTION_PREFIX + sectionSlug : '');
    }

    function buildHeader(embed, title, noteId, sectionText, sectionSlug) {
        var header = document.createElement('div');
        header.className = 'note-embed-header';

        var link = document.createElement(noteId ? 'a' : 'span');
        link.className = 'note-embed-title';
        link.textContent = title;
        if (noteId) {
            link.href = noteHref(noteId, sectionSlug);
            link.setAttribute('data-note-id', String(noteId));
            link.title = tr('note_embed.open', null, 'Open the note');
        }
        header.appendChild(link);

        if (sectionText) {
            var section = document.createElement('span');
            section.className = 'note-embed-section';
            section.textContent = '› ' + sectionText;
            header.appendChild(section);
        }

        // Right of the title: delete the block, open Element visibility on
        // the embeds' section, open the note
        var actions = document.createElement('span');
        actions.className = 'note-embed-actions';

        if (canDeleteEmbed(embed)) {
            actions.appendChild(actionButton('note-embed-delete', 'lucide-trash-2',
                tr('note_embed.delete', null, 'Remove this embed from the note')));
        }
        if (visibilitySectionAvailable(embed)) {
            actions.appendChild(actionButton('note-embed-visibility', 'lucide-eye-off',
                tr('note_embed.visibility', null, 'Element visibility')));
        }
        if (noteId) {
            var open = document.createElement('a');
            open.className = 'note-embed-open';
            open.href = noteHref(noteId, sectionSlug);
            open.setAttribute('data-note-id', String(noteId));
            var label = tr('note_embed.open', null, 'Open the note');
            open.title = label;
            open.setAttribute('aria-label', label);
            actions.appendChild(open);
        }
        if (actions.childNodes.length) header.appendChild(actions);

        embed.replaceChildren(header);
        return header;
    }

    function actionButton(className, icon, label) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'note-embed-action ' + className;
        button.title = label;
        button.setAttribute('aria-label', label);
        var glyph = document.createElement('span');
        glyph.className = 'lucide ' + icon;
        glyph.setAttribute('aria-hidden', 'true');
        button.appendChild(glyph);
        return button;
    }

    // ========================================================================
    // HEADER ACTIONS
    // ========================================================================

    // An embed written in the note itself, not one shown inside another
    // embed (it belongs to the embedded note), nor in the hover preview or
    // on a page that only reads the note
    function ownNoteOf(embed) {
        var parent = embed.parentElement;
        if (parent && parent.closest('.note-embed')) return null;
        var note = embed.closest('.noteentry');
        if (!note || note.getAttribute('data-note-type') !== 'markdown') return null;
        return note;
    }

    function markdownEditorOf(note) {
        var api = window.PoznoteMarkdownCodeMirror;
        if (!api || typeof api.getValue !== 'function' || typeof api.replaceRangeKeepSelection !== 'function') return null;
        var editor = note.querySelector('.markdown-editor');
        if (!editor || (typeof api.isCodeMirrorEditor === 'function' && !api.isCodeMirrorEditor(editor))) return null;
        return { api: api, editor: editor };
    }

    function noteIsReadOnly(note) {
        if (note.closest('.notecard[data-note-locked="1"]')) return true;
        var content = note.querySelector('.cm-content');
        // The preview's hidden editor is read only too, the note is not:
        // only an editor on screen tells
        return !!(content && content.offsetParent !== null && content.getAttribute('contenteditable') === 'false');
    }

    function canDeleteEmbed(embed) {
        var note = ownNoteOf(embed);
        return !!(note && markdownEditorOf(note));
    }

    function visibilitySectionAvailable(embed) {
        if (!ownNoteOf(embed)) return false;
        var panel = window.PoznoteUiCustomizationPanel;
        return !!(panel && typeof panel.hasSection === 'function' && panel.hasSection('note-embeds'));
    }

    var EMBED_LINE = /^[ \t]*<div\s+class="note-embed"[^>\n]*>[^\n]*<\/div>[ \t]*$/;
    var EMBED_WIKI_LINE = /^[ \t]{0,3}!\[\[[^\]\n]+\]\][ \t]*$/;

    // Does this source line write that embed?
    function lineWritesEmbed(line, embed) {
        if (typeof line !== 'string') return false;
        var id = embed.getAttribute('data-note-embed');
        var path = embed.getAttribute('data-note-embed-path');
        if (id && EMBED_LINE.test(line)) return line.indexOf('data-note-embed="' + id + '"') !== -1;
        if (path && EMBED_WIKI_LINE.test(line)) return line.indexOf('[[' + path) !== -1;
        return false;
    }

    // The source line of the embed: where the editor drew it, the line the
    // preview gives it, or the only line that writes it
    function embedLineIndex(embed, cm, lines) {
        var index = -1;
        var row = embed.closest('.cm-line');
        if (row && typeof cm.api.getPosAtCoords === 'function') {
            var rect = row.getBoundingClientRect();
            var pos = cm.api.getPosAtCoords(cm.editor, rect.left + 2, rect.top + 2);
            if (typeof pos === 'number') {
                index = lines.join('\n').slice(0, pos).split('\n').length - 1;
            }
        } else if (embed.hasAttribute('data-line')) {
            index = parseInt(embed.getAttribute('data-line'), 10);
        }
        if (index >= 0 && lineWritesEmbed(lines[index], embed)) return index;

        var found = -1;
        for (var i = 0; i < lines.length; i++) {
            if (!lineWritesEmbed(lines[i], embed)) continue;
            if (found !== -1) return -1;
            found = i;
        }
        return found;
    }

    // Take the embed's line out of the source, with one of the blank lines
    // around it so the note does not keep a double gap. The embedded note is
    // not touched. Ctrl+Z gives the line back in the editor views.
    function deleteEmbed(embed) {
        var note = ownNoteOf(embed);
        if (!note || noteIsReadOnly(note)) return;
        var cm = markdownEditorOf(note);
        if (!cm) return;

        var text = cm.api.getValue(cm.editor);
        var lines = text.split('\n');
        var index = embedLineIndex(embed, cm, lines);
        if (index < 0) return;

        var starts = [];
        var offset = 0;
        for (var i = 0; i < lines.length; i++) {
            starts.push(offset);
            offset += lines[i].length + 1;
        }
        var isBlank = function (n) { return n >= 0 && n < lines.length && lines[n].trim() === ''; };
        var from;
        var to;
        if (index === lines.length - 1) {
            // The last line: take the line break before it, and the blank
            // line above it
            from = index > 0 ? starts[index] - 1 : 0;
            if (index > 1 && isBlank(index - 1)) from = starts[index - 1] - 1;
            to = text.length;
        } else {
            from = starts[index];
            to = starts[index + 1];
            if (isBlank(index - 1) && isBlank(index + 1)) {
                to = index + 2 < lines.length ? starts[index + 2] : text.length;
            }
        }

        cm.api.replaceRangeKeepSelection(cm.editor, from, to, '');
        // Shown in the editor: give it the keyboard back, so Ctrl+Z reaches
        // its history and brings the line back
        var content = note.querySelector('.cm-content');
        if (content && content.offsetParent !== null && typeof cm.api.focus === 'function') {
            cm.api.focus(cm.editor);
        }

        var noteId = note.getAttribute('data-note-id') || String(note.id || '').replace('entry', '');
        var preview = note.querySelector('.markdown-preview');
        if (preview && preview.offsetParent !== null && typeof window.renderMarkdownPreview === 'function') {
            window.renderMarkdownPreview(preview, cm.api.getValue(cm.editor), noteId, { delay: 50 });
        }
        // -1 until the note takes the focus: the save would go nowhere
        if (noteId) window.noteid = noteId;
        if (typeof window.markNoteAsModified === 'function') window.markNoteAsModified();
        if (typeof window.saveNoteImmediately === 'function') window.saveNoteImmediately();
    }

    function openVisibility() {
        var panel = window.PoznoteUiCustomizationPanel;
        if (panel && typeof panel.openSection === 'function' && panel.openSection('note-embeds')) return;
        if (typeof window.poznoteRevealVisibilityKey === 'function') {
            window.poznoteRevealVisibilityKey('panel:note-embed-title');
        }
    }

    function runAction(button) {
        var embed = button.closest('.note-embed');
        if (!embed) return;
        if (button.classList.contains('note-embed-delete')) {
            deleteEmbed(embed);
        } else if (button.classList.contains('note-embed-visibility')) {
            openVisibility();
        }
    }

    function buildBody(embed) {
        var body = document.createElement('div');
        body.className = 'note-embed-body';
        embed.appendChild(body);
        return body;
    }

    // What lets the note's own scripts take the embedded content for theirs
    function isolate(content) {
        content.querySelectorAll('[data-line], [data-start-line], [data-end-line]').forEach(function (element) {
            element.removeAttribute('data-line');
            element.removeAttribute('data-start-line');
            element.removeAttribute('data-end-line');
        });
        content.querySelectorAll('[id]').forEach(function (element) { element.removeAttribute('id'); });
        content.querySelectorAll('[contenteditable="true"]').forEach(function (element) {
            element.setAttribute('contenteditable', 'false');
        });
        content.querySelectorAll('input, textarea, select, button').forEach(function (control) {
            control.disabled = true;
            control.tabIndex = -1;
        });
    }

    function finishMarkdown(content, workspace) {
        if (typeof window.renderMathInElement === 'function') {
            try { window.renderMathInElement(content); } catch (e) { /* the formula stays as text */ }
        }
        if (typeof window.applySyntaxHighlighting === 'function') {
            try { window.applySyntaxHighlighting(content); } catch (e) { /* plain code */ }
        }
        if (typeof window.initMermaid === 'function' && content.querySelector('.mermaid')) {
            try { window.initMermaid(); } catch (e) { /* the diagram stays as source */ }
        }
        // [[Title]] links, as in the note; one that names no note stays text
        // (the "create it" flow writes into the note the link sits in)
        if (typeof window.processNoteReferences === 'function') {
            Promise.resolve(window.processNoteReferences(content, workspace)).catch(function () {}).then(function () {
                content.querySelectorAll('.note-link-broken').forEach(function (broken) {
                    var span = document.createElement('span');
                    span.textContent = broken.textContent;
                    broken.replaceWith(span);
                });
            });
        }
    }

    function renderTasks(source) {
        var tasks = [];
        try {
            var parsed = JSON.parse(source || '[]');
            tasks = Array.isArray(parsed) ? parsed : (parsed && Array.isArray(parsed.tasks) ? parsed.tasks : []);
        } catch (e) {
            tasks = [];
        }
        tasks = tasks.filter(function (task) { return task && typeof task === 'object'; });
        if (!tasks.length) return null;

        var list = document.createElement('ul');
        list.className = 'note-embed-tasks';
        function row(item, isSubtask) {
            var li = document.createElement('li');
            li.className = 'note-embed-task' + (item.completed ? ' is-done' : '') + (isSubtask ? ' is-subtask' : '');
            var box = document.createElement('input');
            box.type = 'checkbox';
            box.checked = !!item.completed;
            box.disabled = true;
            box.tabIndex = -1;
            var text = document.createElement('span');
            text.className = 'note-embed-task-text';
            text.textContent = String(item.text || '');
            li.appendChild(box);
            li.appendChild(text);
            list.appendChild(li);
        }
        tasks.forEach(function (task) {
            row(task, false);
            (Array.isArray(task.subtasks) ? task.subtasks : []).forEach(function (subtask) {
                if (subtask && typeof subtask === 'object') row(subtask, true);
            });
        });
        return list;
    }

    function fail(embed, error, title, noteId) {
        buildHeader(embed, title, error === 'not_found' || error === 'forbidden' ? null : noteId, '', '');
        buildBody(embed).appendChild(message(errorText(error), 'error'));
        embed.setAttribute('data-embed-state', 'error');
    }

    function render(embed, note, noteId, sectionKey, chain) {
        var title = note.heading || tr('index.note.new_note', null, 'New note');
        var type = note.type || 'markdown';
        var source = String(note.content || '');
        var body;

        if (type === 'tasklist') {
            buildHeader(embed, title, noteId, '', '');
            body = buildBody(embed);
            body.appendChild(renderTasks(source) || message(tr('note_embed.empty', null, 'This note is empty')));
            embed.setAttribute('data-embed-state', 'done');
            return;
        }

        if (type !== 'markdown') {
            buildHeader(embed, title, noteId, '', '');
            buildBody(embed).appendChild(message(tr('note_embed.unsupported', null, 'This kind of note cannot be embedded. Open it to see it')));
            embed.setAttribute('data-embed-state', 'done');
            return;
        }

        var content = document.createElement('div');
        content.innerHTML = typeof window.parseMarkdown === 'function' ? window.parseMarkdown(source) : '';
        if (typeof window.parseMarkdown !== 'function') content.textContent = source;

        var sectionText = '';
        var sectionSlug = '';
        if (sectionKey) {
            var section = takeSection(content, sectionKey);
            if (!section) {
                buildHeader(embed, title, noteId, String(sectionKey).replace(/^section-/, ''), '');
                buildBody(embed).appendChild(message(tr('note_embed.section_not_found', null, 'This section is no longer in the note. Its heading was renamed or removed'), 'error'));
                embed.setAttribute('data-embed-state', 'error');
                return;
            }
            var heading = section.firstChild && section.firstChild.nodeType === 1
                ? (section.firstChild.matches(headingSelector()) ? section.firstChild : section.firstChild.querySelector(headingSelector()))
                : null;
            sectionText = heading ? (heading.textContent || '').trim() : String(sectionKey);
            sectionSlug = slugOf(sectionText);
            content.replaceChildren(section);
        }

        isolate(content);
        buildHeader(embed, title, noteId, sectionText, sectionSlug);
        body = buildBody(embed);
        if (!content.textContent.trim() && !content.querySelector('img, iframe, video, audio, .note-embed, .tasklist-embed, .excalidraw-container')) {
            body.appendChild(message(tr('note_embed.empty', null, 'This note is empty')));
        } else {
            while (content.firstChild) body.appendChild(content.firstChild);
        }
        embed.setAttribute('data-embed-resolved-id', String(noteId));
        embed.setAttribute('data-embed-state', 'done');

        finishMarkdown(body, note.workspace || currentWorkspace());
        if (window.PoznoteToggleBlock && typeof window.PoznoteToggleBlock.refresh === 'function') {
            try { window.PoznoteToggleBlock.refresh(body); } catch (e) { /* plain details */ }
        }
        // Embeds inside this one, one level further down
        hydrateIn(body, chain.concat([String(noteId)]));
    }

    // ========================================================================
    // HYDRATION
    // ========================================================================

    // The note the block is written in: the editor or preview it sits in, or
    // the hover preview window's note
    function hostNoteId(embed) {
        var entry = embed.closest('.noteentry');
        if (entry) {
            var id = entry.getAttribute('data-note-id') || String(entry.id || '').replace(/^entry/, '');
            if (/^\d+$/.test(id)) return id;
        }
        var preview = embed.closest('[data-note-embed-host]');
        return preview ? preview.getAttribute('data-note-embed-host') : '';
    }

    function chainOf(embed) {
        var chain = [];
        var host = hostNoteId(embed);
        if (host) chain.push(host);
        var parent = embed.parentElement ? embed.parentElement.closest('.note-embed[data-embed-resolved-id]') : null;
        var ancestors = [];
        while (parent) {
            ancestors.unshift(parent.getAttribute('data-embed-resolved-id'));
            parent = parent.parentElement ? parent.parentElement.closest('.note-embed[data-embed-resolved-id]') : null;
        }
        return chain.concat(ancestors);
    }

    function depthOf(embed) {
        var depth = 1;
        var parent = embed.parentElement ? embed.parentElement.closest('.note-embed') : null;
        while (parent) {
            depth++;
            parent = parent.parentElement ? parent.parentElement.closest('.note-embed') : null;
        }
        return depth;
    }

    function hydrate(embed, chainOverride) {
        if (!embed || embed.hasAttribute('data-embed-state')) return;
        // Not in the page yet (the editor builds its widget before putting
        // it in): the note it sits in is not known, the scan that follows
        // the insertion fills it
        if (!chainOverride && !embed.isConnected) {
            scheduleScan();
            return;
        }
        embed.setAttribute('data-embed-state', 'loading');

        var fallback = embed.querySelector('.note-embed-link');
        var fallbackTitle = fallback ? (fallback.textContent || '').trim() : '';
        var sectionKey = embed.getAttribute('data-section') || '';
        var path = embed.getAttribute('data-note-embed-path') || '';
        var givenId = embed.getAttribute('data-note-embed') || '';

        // Too deep: the block keeps its link, and the reader opens the note
        if (depthOf(embed) > MAX_DEPTH) {
            embed.setAttribute('data-embed-state', 'too-deep');
            return;
        }

        var chain = chainOverride || chainOf(embed);
        var idPromise = /^\d+$/.test(givenId)
            ? Promise.resolve({ id: givenId })
            : (path ? resolvePath(path) : Promise.resolve({ error: 'not_found' }));

        idPromise.then(function (resolved) {
            if (resolved.error) {
                fail(embed, resolved.error, fallbackTitle || path, null);
                return;
            }
            var noteId = resolved.id;
            if (chain.indexOf(String(noteId)) !== -1) {
                buildHeader(embed, fallbackTitle || path, noteId, '', '');
                buildBody(embed).appendChild(message(tr('note_embed.circular', null, 'This note is already shown above, so it is not embedded again'), 'error'));
                embed.setAttribute('data-embed-state', 'circular');
                return;
            }
            return fetchNote(noteId).then(function (result) {
                if (result.error) {
                    fail(embed, result.error, fallbackTitle || path, noteId);
                    return;
                }
                var note = result.note;
                // A shortcut shows the note it points at
                if (note.type === 'linked' && note.linked_note_id) {
                    var targetId = String(note.linked_note_id);
                    if (chain.indexOf(targetId) !== -1) {
                        buildHeader(embed, note.heading || fallbackTitle, noteId, '', '');
                        buildBody(embed).appendChild(message(tr('note_embed.circular', null, 'This note is already shown above, so it is not embedded again'), 'error'));
                        embed.setAttribute('data-embed-state', 'circular');
                        return;
                    }
                    return fetchNote(targetId).then(function (target) {
                        if (target.error) {
                            fail(embed, target.error, note.heading || fallbackTitle, noteId);
                            return;
                        }
                        render(embed, target.note, targetId, sectionKey, chain);
                    });
                }
                render(embed, note, noteId, sectionKey, chain);
            });
        }).catch(function () {
            fail(embed, 'error', fallbackTitle || path, givenId || null);
        }).then(function () {
            // The editor measures its widget again once it has its content
            embed.dispatchEvent(new CustomEvent('poznote:note-embed-rendered', { bubbles: true }));
        });
    }

    function hydrateIn(root, chain) {
        if (!root || !root.querySelectorAll) return;
        var embeds = root.matches && root.matches('.note-embed') ? [root] : [];
        Array.prototype.push.apply(embeds, root.querySelectorAll('.note-embed:not([data-embed-state])'));
        embeds.forEach(function (embed) { hydrate(embed, chain); });
    }

    function scan() {
        scanScheduled = false;
        document.querySelectorAll('.note-embed:not([data-embed-state])').forEach(function (embed) { hydrate(embed); });
    }

    function scheduleScan() {
        if (scanScheduled) return;
        scanScheduled = true;
        (window.requestAnimationFrame || window.setTimeout)(scan);
    }

    // ========================================================================
    // ISOLATION: presses inside an embed are not the note's
    // ========================================================================

    function stopInsideEmbed(event) {
        var target = event.target;
        if (!target || !target.closest) return;
        var embed = target.closest('.note-embed');
        if (!embed || !embed.hasAttribute('data-embed-state')) return;
        // The header's buttons: run here, nothing below this listener sees
        // the press (the editor would move its caret onto the block)
        var action = target.closest('.note-embed-action');
        if (action && action.closest('.note-embed') === embed) {
            event.stopPropagation();
            if (event.type === 'mousedown' || event.type === 'pointerdown') {
                event.preventDefault();
            } else if (event.type === 'click' && event.button === 0) {
                event.preventDefault();
                runAction(action);
            }
            return;
        }
        // A link keeps its handlers: an internal one opens the note in the app
        if (target.closest('a[href]')) return;
        // A task list embedded in the embedded note edits its own note
        if (target.closest('.tasklist-embed')) return;
        event.stopPropagation();
    }

    ['mousedown', 'pointerdown', 'click', 'dblclick', 'contextmenu', 'auxclick'].forEach(function (type) {
        window.addEventListener(type, stopInsideEmbed, true);
    });

    function start() {
        scan();
        if (typeof MutationObserver === 'function' && document.body) {
            new MutationObserver(scheduleScan).observe(document.body, { childList: true, subtree: true });
        }
    }

    window.poznoteHydrateNoteEmbeds = function (root) {
        hydrateIn(root || document);
    };
    // Exposed for the tests of the section rules
    window.poznoteNoteEmbedTakeSection = takeSection;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
