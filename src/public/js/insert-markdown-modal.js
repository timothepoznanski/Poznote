/**
 * "Insert Markdown" modal of the Rich text view.
 *
 * In that view the syntax is hidden and typed Markdown is taken literally,
 * so a snippet of Markdown (copied from a chat, a README…) goes through this
 * box: the preview shows what it will look like, rendered by the same parser
 * as the note (window.parseMarkdown), and the source itself goes in at the
 * caret, unconverted.
 */

(function () {
    'use strict';

    var MODAL_ID = 'insertMarkdownModal';
    // Typing re-renders on the fly; the delay keeps one render per pause.
    var PREVIEW_DEBOUNCE_MS = 150;

    var noteIdForInsert = null;
    var previewTimer = null;

    function el(id) { return document.getElementById(id); }

    function translate(key, fallback) {
        return (typeof window.t === 'function') ? window.t(key, null, fallback) : fallback;
    }

    function setError(message) {
        var errorEl = el('insertMarkdownError');
        if (!errorEl) return;
        errorEl.textContent = message || '';
        errorEl.style.display = message ? 'block' : '';
    }

    function setInsertEnabled(enabled) {
        var btn = el('insertMarkdownInsertBtn');
        if (btn) btn.disabled = !enabled;
    }

    function sourceText() {
        var source = el('insertMarkdownSource');
        return source ? source.value : '';
    }

    function showPreview(markdown) {
        var wrapper = el('insertMarkdownPreviewWrapper');
        var preview = el('insertMarkdownPreview');
        var html = '';
        if (markdown.trim() !== '' && typeof window.parseMarkdown === 'function') {
            try {
                html = window.parseMarkdown(markdown);
            } catch (e) {
                html = '';
            }
        }
        if (preview) {
            preview.innerHTML = html;
            if (html && typeof window.renderMathInElement === 'function') {
                try { window.renderMathInElement(preview); } catch (e) { /* preview only */ }
            }
        }
        if (wrapper) wrapper.classList.toggle('is-hidden', !html);
        setInsertEnabled(markdown.trim() !== '');
    }

    function resetModal() {
        var source = el('insertMarkdownSource');
        if (source) source.value = '';
        if (previewTimer) {
            clearTimeout(previewTimer);
            previewTimer = null;
        }
        showPreview('');
        setError('');
    }

    function schedulePreview() {
        if (previewTimer) clearTimeout(previewTimer);
        previewTimer = setTimeout(function () {
            previewTimer = null;
            showPreview(sourceText());
        }, PREVIEW_DEBOUNCE_MS);
        setInsertEnabled(sourceText().trim() !== '');
    }

    function findTargetNote() {
        var note = noteIdForInsert
            ? document.querySelector('.noteentry[data-note-id="' + noteIdForInsert + '"]')
            : null;
        if (!note) note = document.querySelector('.noteentry[data-note-type="markdown"]');
        return note;
    }

    /**
     * Insert the Markdown source at the caret of the note's editor.
     */
    function insertMarkdown() {
        var markdown = sourceText();
        if (markdown.trim() === '') return;

        var note = findTargetNote();
        if (!note) {
            setError(translate('modals.insert_markdown.no_note', 'No note is open.'));
            return;
        }
        if (typeof window.insertMarkdownSourceIntoNote === 'function' &&
            window.insertMarkdownSourceIntoNote(note, markdown)) {
            closeModal();
        } else {
            setError(translate('modals.insert_markdown.error', 'Insertion failed. Please try again.'));
        }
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
     * Open the modal for a note and focus the Markdown box.
     */
    function showInsertMarkdownModal(noteId) {
        var modal = el(MODAL_ID);
        if (!modal) return;

        noteIdForInsert = noteId || null;
        resetModal();
        modal.style.display = 'block';

        var source = el('insertMarkdownSource');
        if (source) {
            // Focused so Ctrl+V lands in the box without an extra click.
            setTimeout(function () { source.focus(); }, 50);
        }
    }

    function setupModal() {
        var source = el('insertMarkdownSource');
        if (!source || source.dataset.initialized === 'true') return;
        source.dataset.initialized = 'true';

        source.addEventListener('input', schedulePreview);

        // Ctrl+Enter inserts.
        source.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter' || !(e.ctrlKey || e.metaKey)) return;
            e.preventDefault();
            var btn = el('insertMarkdownInsertBtn');
            if (btn && !btn.disabled) insertMarkdown();
        });

        var insertBtn = el('insertMarkdownInsertBtn');
        if (insertBtn) insertBtn.addEventListener('click', insertMarkdown);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', setupModal);
    } else {
        setupModal();
    }

    window.showInsertMarkdownModal = showInsertMarkdownModal;
})();
