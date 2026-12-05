/**
 * "Paste as Markdown" modal for Markdown notes.
 *
 * Pasting a snippet copied from a website straight into a Markdown note drops
 * every bit of formatting: the editor is plain text, so headings, links, lists
 * and tables arrive flattened. This modal gives that content somewhere to land
 * with its markup intact.
 *
 * The clipboard's text/html flavour is only readable during a real paste event
 * (navigator.clipboard.read() prompts for permission and Firefox does not
 * support it), which is why the user pastes into the modal rather than the app
 * reading the clipboard itself. The captured HTML goes to /api/v1/convert-html,
 * which runs the same PHP converter used for whole-note conversion, so there is
 * only one conversion implementation to maintain.
 */

(function () {
    'use strict';

    var MODAL_ID = 'pasteMarkdownModal';
    var noteIdForPaste = null;
    var convertedMarkdown = '';
    var conversionToken = 0;

    function el(id) { return document.getElementById(id); }

    function translate(key, fallback) {
        return (typeof window.t === 'function') ? window.t(key, null, fallback) : fallback;
    }

    function setError(message) {
        var errorEl = el('pasteMarkdownError');
        if (!errorEl) return;
        errorEl.textContent = message || '';
        errorEl.style.display = message ? 'block' : '';
    }

    function setInsertEnabled(enabled) {
        var btn = el('pasteMarkdownInsertBtn');
        if (btn) btn.disabled = !enabled;
    }

    function showPreview(markdown) {
        var wrapper = el('pasteMarkdownPreviewWrapper');
        var preview = el('pasteMarkdownPreview');
        if (preview) preview.value = markdown;
        if (wrapper) wrapper.classList.toggle('is-hidden', !markdown);
    }

    function resetModal() {
        var dropzone = el('pasteMarkdownDropzone');
        if (dropzone) dropzone.innerHTML = '';
        convertedMarkdown = '';
        // Invalidate any conversion still in flight from a previous paste.
        conversionToken++;
        showPreview('');
        setError('');
        setInsertEnabled(false);
    }

    // What the paste area shows of the captured markup. It comes from another
    // site's page: written as it is with innerHTML, an onerror or an SVG
    // animation in it ran script in Poznote, and its <style> sheets restyled
    // the whole app (a Word paste carries several). The markup is read in an
    // inert document (nothing loads or runs there) and only text, formatting
    // tags and harmless attributes are copied over.
    var SHOWN_TAGS = {
        P: 1, DIV: 1, SPAN: 1, BR: 1, HR: 1, H1: 1, H2: 1, H3: 1, H4: 1, H5: 1, H6: 1,
        B: 1, STRONG: 1, I: 1, EM: 1, U: 1, S: 1, STRIKE: 1, DEL: 1, INS: 1, MARK: 1,
        SMALL: 1, SUB: 1, SUP: 1, CODE: 1, KBD: 1, PRE: 1, BLOCKQUOTE: 1, Q: 1, CITE: 1,
        UL: 1, OL: 1, LI: 1, DL: 1, DT: 1, DD: 1, TABLE: 1, THEAD: 1, TBODY: 1, TFOOT: 1,
        TR: 1, TD: 1, TH: 1, CAPTION: 1, A: 1, IMG: 1, FIGURE: 1, FIGCAPTION: 1,
        DETAILS: 1, SUMMARY: 1, SECTION: 1, ARTICLE: 1, HEADER: 1, FOOTER: 1, MAIN: 1,
        ASIDE: 1, CENTER: 1, FONT: 1, ABBR: 1, TIME: 1, ADDRESS: 1
    };
    // Dropped with everything inside them, text included
    var DROPPED_TAGS = {
        SCRIPT: 1, STYLE: 1, NOSCRIPT: 1, TEMPLATE: 1, HEAD: 1, TITLE: 1, META: 1, LINK: 1,
        BASE: 1, IFRAME: 1, FRAME: 1, FRAMESET: 1, OBJECT: 1, EMBED: 1, APPLET: 1, SVG: 1,
        MATH: 1, CANVAS: 1, VIDEO: 1, AUDIO: 1, SOURCE: 1, TRACK: 1, FORM: 1, BUTTON: 1,
        INPUT: 1, SELECT: 1, TEXTAREA: 1, OPTION: 1, DIALOG: 1, PORTAL: 1
    };
    var SHOWN_STYLES = ['color', 'background-color', 'font-weight', 'font-style', 'text-decoration', 'text-align'];

    function safeUrl(url, forImage) {
        var value = String(url || '').trim();
        if (/^https?:\/\//i.test(value)) return value;
        if (forImage) return /^data:image\/(png|jpe?g|gif|webp);/i.test(value) ? value : '';
        return /^mailto:/i.test(value) ? value : '';
    }

    function copyShownNodes(source, target) {
        Array.prototype.forEach.call(source.childNodes, function (node) {
            if (node.nodeType === 3) {
                target.appendChild(document.createTextNode(node.nodeValue));
                return;
            }
            if (node.nodeType !== 1) return;
            var tag = node.tagName.toUpperCase();
            if (DROPPED_TAGS[tag]) return;
            if (!SHOWN_TAGS[tag]) {
                // Unknown wrappers (o:p, custom elements): keep their content
                copyShownNodes(node, target);
                return;
            }
            var copy = document.createElement(tag === 'FONT' ? 'span' : tag.toLowerCase());
            ['colspan', 'rowspan', 'start', 'alt', 'title', 'align'].forEach(function (name) {
                if (node.hasAttribute(name)) copy.setAttribute(name, node.getAttribute(name));
            });
            if (tag === 'A') {
                var href = safeUrl(node.getAttribute('href'), false);
                if (href) copy.setAttribute('href', href);
                copy.setAttribute('rel', 'noopener noreferrer');
                copy.setAttribute('target', '_blank');
            }
            if (tag === 'IMG') {
                var src = safeUrl(node.getAttribute('src'), true);
                if (!src) return;
                copy.setAttribute('src', src);
                copy.setAttribute('referrerpolicy', 'no-referrer');
            }
            var style = node.style;
            if (style) {
                SHOWN_STYLES.forEach(function (name) {
                    var value = style.getPropertyValue(name);
                    if (value && !/url\(|expression/i.test(value)) copy.style.setProperty(name, value);
                });
            }
            if (tag === 'FONT' && node.getAttribute('color')) copy.style.color = node.getAttribute('color');
            copyShownNodes(node, copy);
            target.appendChild(copy);
        });
    }

    function showCapturedHtml(dropzone, html) {
        dropzone.textContent = '';
        var parsed;
        try {
            parsed = new DOMParser().parseFromString(html, 'text/html');
        } catch (e) {
            parsed = null;
        }
        if (!parsed || !parsed.body) return;
        var fragment = document.createDocumentFragment();
        copyShownNodes(parsed.body, fragment);
        dropzone.appendChild(fragment);
    }

    /**
     * Send the pasted markup to the server and show the Markdown it returns.
     */
    function convertHtml(html, plain) {
        var token = ++conversionToken;
        setError(translate('modals.paste_markdown.converting', 'Converting...'));
        setInsertEnabled(false);

        fetch('/api/v1/convert-html', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ html: html })
        })
            .then(function (response) {
                return response.json().then(function (data) {
                    return { ok: response.ok, data: data };
                });
            })
            .then(function (result) {
                // A newer paste replaced this one while the request was open.
                if (token !== conversionToken) return;

                if (!result.ok || !result.data || result.data.success === false) {
                    var message = (result.data && result.data.error)
                        ? result.data.error
                        : translate('modals.paste_markdown.error', 'Conversion failed. Please try again.');
                    setError(message);
                    return;
                }

                convertedMarkdown = String(result.data.markdown || '');
                // Markup with no text in it (a lone drawing, an empty table):
                // the plain-text flavour, when there is one, is still worth it
                if (convertedMarkdown.trim() === '' && plain && plain.trim() !== '') {
                    convertedMarkdown = plain;
                }
                if (convertedMarkdown.trim() === '') {
                    showPreview('');
                    setError(translate('modals.paste_markdown.nothing', 'The pasted content has no text to insert.'));
                    return;
                }
                setError('');
                showPreview(convertedMarkdown);
                setInsertEnabled(convertedMarkdown !== '');
            })
            .catch(function (err) {
                if (token !== conversionToken) return;
                console.error('Paste as Markdown conversion error:', err);
                setError(translate('modals.paste_markdown.error', 'Conversion failed. Please try again.'));
            });
    }

    /**
     * Insert the converted Markdown at the cursor in the note's editor.
     */
    function insertMarkdown() {
        // The preview is editable, so take what the user actually sees.
        var preview = el('pasteMarkdownPreview');
        var markdown = preview ? preview.value : convertedMarkdown;
        if (!markdown) return;

        var note = noteIdForPaste
            ? document.querySelector('.noteentry[data-note-id="' + noteIdForPaste + '"]')
            : null;
        if (!note) note = document.querySelector('.noteentry[data-note-type="markdown"]');
        if (!note) {
            setError(translate('modals.paste_markdown.no_note', 'No note is open.'));
            return;
        }

        if (insertMarkdownSource(note, markdown)) {
            closeModal();
            return;
        }

        setError(translate('modals.paste_markdown.error', 'Conversion failed. Please try again.'));
    }

    /**
     * Insert Markdown source at the cursor of a Markdown note's editor.
     * Also used by the "Insert Markdown" modal in the live rendering view
     * (js/insert-markdown-modal.js).
     */
    function insertMarkdownSource(note, markdown) {
        var editorDiv = note.querySelector('.markdown-editor') || note;
        var api = (typeof window.PoznoteMarkdownCodeMirror !== 'undefined')
            ? window.PoznoteMarkdownCodeMirror
            : null;

        if (api && typeof api.getSelectionOffsets === 'function' && typeof api.replaceRange === 'function') {
            var offsets = api.getSelectionOffsets(editorDiv);
            // With no live cursor (the modal took focus) fall back to the end
            // of the document rather than silently dropping the paste.
            if (!offsets) {
                var length = (typeof api.getValue === 'function')
                    ? String(api.getValue(editorDiv) || '').length : 0;
                offsets = { start: length, end: length };
            }
            var from = Math.min(offsets.start, offsets.end);
            var to = Math.max(offsets.start, offsets.end);
            // Blocks (a heading, a list, a table, several lines) pasted
            // behind the text of a line would stay there as plain "## text":
            // they start on a line of their own.
            if (typeof api.getValue === 'function' &&
                (/\n/.test(markdown.trim()) || /^(?:#{1,6} |[-*+] |\d+[.)] |> ?|\||```)/.test(markdown))) {
                var current = String(api.getValue(editorDiv) || '');
                var lineStart = current.lastIndexOf('\n', from - 1) + 1;
                if (current.slice(lineStart, from).trim() !== '') markdown = '\n\n' + markdown;
            }
            // replaceRange dispatches with userEvent 'input', so autosave fires.
            api.replaceRange(editorDiv, from, to, markdown);
            return true;
        }

        // Legacy contenteditable editor: insert as text so the Markdown source
        // stays literal instead of being parsed as HTML.
        editorDiv.focus();
        if (document.execCommand('insertText', false, markdown)) {
            if (typeof window.markNoteAsModified === 'function') window.markNoteAsModified();
            return true;
        }
        return false;
    }

    function closeModal() {
        if (typeof window.closeModal === 'function') {
            window.closeModal(MODAL_ID);
        } else {
            var modal = el(MODAL_ID);
            if (modal) modal.style.display = 'none';
        }
        resetModal();
    }

    /**
     * Open the modal for a note and focus the paste area.
     */
    function showPasteMarkdownModal(noteId) {
        var modal = el(MODAL_ID);
        if (!modal) return;

        noteIdForPaste = noteId || null;
        resetModal();
        modal.style.display = 'block';

        var dropzone = el('pasteMarkdownDropzone');
        if (dropzone) {
            // Focused so Ctrl+V lands in the paste area without an extra click.
            setTimeout(function () { dropzone.focus(); }, 50);
        }
    }

    function setupModal() {
        var dropzone = el('pasteMarkdownDropzone');
        if (!dropzone || dropzone.dataset.initialized === 'true') return;
        dropzone.dataset.initialized = 'true';

        dropzone.addEventListener('paste', function (e) {
            if (!e.clipboardData) return;

            var html = e.clipboardData.getData('text/html');
            var plain = e.clipboardData.getData('text/plain');

            // Always take over: letting the browser drop rich markup into the
            // dropzone would leave styling that the converter never sees.
            e.preventDefault();

            if (html && html.trim() !== '') {
                // Show the pasted content so the user sees what was captured.
                showCapturedHtml(dropzone, html);
                convertHtml(html, plain);
                return;
            }

            if (plain && plain.trim() !== '') {
                // No markup to convert: plain text is already valid Markdown.
                dropzone.textContent = plain;
                convertedMarkdown = plain;
                showPreview(plain);
                setError('');
                setInsertEnabled(true);
                return;
            }

            setError(translate('modals.paste_markdown.empty', 'The clipboard is empty.'));
        });

        var insertBtn = el('pasteMarkdownInsertBtn');
        if (insertBtn) insertBtn.addEventListener('click', insertMarkdown);

        var preview = el('pasteMarkdownPreview');
        if (preview) {
            // Editing the preview to nothing must not leave Insert clickable.
            preview.addEventListener('input', function () {
                setInsertEnabled(preview.value.trim() !== '');
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', setupModal);
    } else {
        setupModal();
    }

    window.showPasteMarkdownModal = showPasteMarkdownModal;
    window.insertMarkdownSourceIntoNote = insertMarkdownSource;
})();
