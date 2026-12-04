// Toolbar: link insertion.

// The Markdown link the caret or the selection of a CodeMirror editor lies
// in: { start, end, text, url } over the source, or null. `offsets` defaults
// to the editor's current selection.
function findMarkdownLinkAround(markdownEditor, offsets) {
  const cmApi = window.PoznoteMarkdownCodeMirror;
  if (!markdownEditor || !cmApi || typeof cmApi.isCodeMirrorEditor !== 'function' || !cmApi.isCodeMirrorEditor(markdownEditor)) return null;
  const cmOffsets = offsets || cmApi.getSelectionOffsets(markdownEditor);
  if (!cmOffsets) return null;
  const source = String(cmApi.getValue(markdownEditor) || '');
  const from = Math.min(cmOffsets.start, cmOffsets.end);
  const to = Math.max(cmOffsets.start, cmOffsets.end);
  const lineStart = source.lastIndexOf('\n', from - 1) + 1;
  let lineEnd = source.indexOf('\n', to);
  if (lineEnd === -1) lineEnd = source.length;
  const line = source.slice(lineStart, lineEnd);
  // (not an image, not an escaped bracket; the text may hold balanced brackets,
  // "[[v2] notes](url)", the address balanced parentheses,
  // "https://en.wikipedia.org/wiki/Foo_(bar)", or be <url>)
  const linkInLine = /(^|[^!\\])\[((?:[^\[\]\\\n]|\\.|\[(?:[^\[\]\\\n]|\\.)*\](?!\())*)\]\((?:<([^<>\n]*)>|((?:[^\s()]|\([^\s()]*\))+))(?:\s+"[^"]*")?\)/g;
  let found;
  while ((found = linkInLine.exec(line))) {
    const linkStart = lineStart + found.index + found[1].length;
    const linkEnd = lineStart + found.index + found[0].length;
    if (from >= linkStart && to <= linkEnd) {
      // (the text as the note shows it: without the backslashes in front
      // of its brackets and of what rich text typed as plain characters)
      return { start: linkStart, end: linkEnd, text: found[2].replace(/\\([!-\/:-@\[-`{-~])/g, '$1'), url: found[3] !== undefined ? found[3] : found[4] };
    }
  }
  return null;
}
window.findMarkdownLinkAround = findMarkdownLinkAround;

// Link insertion functionality
function addLinkToNote() {
  try {
    if (typeof isInMarkdownEditor !== 'function' || !isInMarkdownEditor()) return;

    const sel = window.getSelection();
    const activeRange = sel && sel.rangeCount > 0 ? sel.getRangeAt(0).cloneRange() : null;
    const hasSelection = activeRange && !activeRange.collapsed;
    let selectedText = hasSelection ? getNormalizedRangeText(activeRange) : '';

    const markdownEditor = getMarkdownEditorFromRange(activeRange);
    let markdownOffsets = markdownEditor && activeRange
      ? getRangeOffsetsWithinEditor(markdownEditor, activeRange)
      : null;

    // Check if selection looks like a markdown link
    const linkPattern = /\[((?!\])[^\[\]]*(?:\[[^\[\]]*\](?!\()[^\[\]]*)*)\]\(<?((?:[^\s()]|\([^\s()]*\))+)>?\)/;
    const match = selectedText.match(linkPattern);
    
    let existingUrl = 'https://';
    let existingText = selectedText;
    
    if (match) {
      existingText = match[1];
      existingUrl = match[2];
    }

    // The caret or the selection inside a link: that link is the one to
    // edit or remove. Where its syntax is not shown (the live views) the
    // selection is never "[text](url)" itself, only some of its text, and
    // a link written there would have ended up inside the first one.
    const linkAround = match ? null : findMarkdownLinkAround(markdownEditor);
    if (linkAround) {
      existingText = linkAround.text;
      existingUrl = linkAround.url;
      markdownOffsets = { start: linkAround.start, end: linkAround.end };
    }

    // Save range for markdown mode too
    window.savedRanges.link = activeRange ? activeRange.cloneRange() : null;

    showLinkModal(existingUrl, existingText, function (url, text) {
      if (url === null) {
        // Remove link - replace with just text
        if (markdownEditor && markdownOffsets) {
          replaceMarkdownRangeByOffsets(markdownEditor, markdownOffsets.start, markdownOffsets.end, existingText);
        } else if (window.savedRanges.link) {
          const sel = window.getSelection();
          sel.removeAllRanges();
          sel.addRange(window.savedRanges.link);
          document.execCommand('insertText', false, existingText);
        }
        window.savedRanges.link = null;
        return;
      }

      if (!url) {
        window.savedRanges.link = null;
        return;
      }

      if (markdownEditor) {
        try { markdownEditor.focus({ preventScroll: true }); } catch (e) { markdownEditor.focus(); }
      }

      const linkMarkdown = buildSafeMarkdownLink(text || existingText || url || 'link', url);
      if (!linkMarkdown) {
        if (typeof showNotificationPopup === 'function') {
          showNotificationPopup((window.t || function (key, params, fallback) { return fallback; })('slash_menu.invalid_url', null, 'Invalid URL'), 'error');
        }
        window.savedRanges.link = null;
        return;
      }

      // Apply markdown link syntax
      if (markdownEditor && markdownOffsets) {
        replaceMarkdownRangeByOffsets(markdownEditor, markdownOffsets.start, markdownOffsets.end, linkMarkdown);
      } else if (typeof applyMarkdownLink === 'function') {
        applyMarkdownLink(url, text);
      }

      window.savedRanges.link = null;
    });
  } catch (err) {
    console.error('Error in addLinkToNote:', err);
  }
}

// Right-click on a link in a note: the "Manage link" dialog for that link,
// in place of the insert menu (js/slash-command.js calls this before opening
// its menu). Returns true when the dialog opened, false to leave the event to
// the menu that would have had it.
//
// Not for: a link that is not the note's editable text (attachment card,
// widget, locked or read-only note, task list, Markdown preview), and a
// selection that reaches beyond the link (the selection's formatting menu).
function openLinkModalFromContextMenu(event) {
  const target = event && event.target;
  if (!target || !target.closest) return false;

  const cmApi = window.PoznoteMarkdownCodeMirror;
  const markdownEditor = target.closest('.markdown-editor');
  if (markdownEditor && cmApi && typeof cmApi.isCodeMirrorEditor === 'function' && cmApi.isCodeMirrorEditor(markdownEditor)) {
    return openMarkdownLinkModalAtPoint(markdownEditor, target, event.clientX, event.clientY);
  }

  return false;
}
window.openLinkModalFromContextMenu = openLinkModalFromContextMenu;

function openMarkdownLinkModalAtPoint(markdownEditor, target, x, y) {
  const cmApi = window.PoznoteMarkdownCodeMirror;
  if (typeof cmApi.getPosAtCoords !== 'function') return false;
  if (markdownEditor.classList.contains('markdown-editor-readonly')) return false;
  const notecard = markdownEditor.closest('.notecard');
  if (notecard && notecard.getAttribute('data-note-locked') === '1') return false;
  // The text of a line only: a widget drawn in place of a line (media,
  // attachment card, table, diagram) has its own menu or none. The nearest
  // editing host decides: the editor's content, or a widget's
  // contenteditable="false" (the host around the editor is "false" too)
  const host = target.closest('[contenteditable]');
  if (!target.closest('.cm-line') || !host || host.getAttribute('contenteditable') !== 'true') return false;

  const pos = cmApi.getPosAtCoords(markdownEditor, x, y);
  if (typeof pos !== 'number') return false;
  const link = findMarkdownLinkAround(markdownEditor, { start: pos, end: pos });
  if (!link) return false;

  const selection = cmApi.getSelectionOffsets(markdownEditor);
  if (selection && selection.start !== selection.end) {
    const from = Math.min(selection.start, selection.end);
    const to = Math.max(selection.start, selection.end);
    if (from < link.start || to > link.end) return false;
  }

  const tr = window.t || function (key, params, fallback) { return fallback; };
  showLinkModal(link.url, link.text, function (url, text) {
    if (url === null) {
      replaceMarkdownRangeByOffsets(markdownEditor, link.start, link.end, link.text);
      return;
    }
    if (!url) return;
    const linkMarkdown = buildSafeMarkdownLink(text || link.text || url, url);
    if (!linkMarkdown) {
      if (typeof showNotificationPopup === 'function') showNotificationPopup(tr('slash_menu.invalid_url', null, 'Invalid URL'), 'error');
      return;
    }
    // (the source as it was when the dialog opened: nothing changed it since,
    // or the offsets no longer hold the link and nothing is written)
    const current = findMarkdownLinkAround(markdownEditor, { start: link.start, end: link.start });
    if (!current || current.start !== link.start || current.end !== link.end) return;
    replaceMarkdownRangeByOffsets(markdownEditor, link.start, link.end, linkMarkdown);
  });
  return true;
}
