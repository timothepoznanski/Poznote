// Toolbar editor helpers.
// 
// Finding the editor a range belongs to, preserving scroll position across a focus
// change, and building safe markdown links.

// The heading level of the Markdown line holding `offset`: 1 to 6 for a line
// of "#" markers or a sized toggle title (<summary class="toggle-hN">), 0
// for any other line
function markdownHeadingLevelAt(source, offset) {
  source = source || '';
  var lineStart = source.lastIndexOf('\n', Math.max(0, offset) - 1) + 1;
  var lineEnd = source.indexOf('\n', lineStart);
  var line = source.slice(lineStart, lineEnd === -1 ? source.length : lineEnd);
  var hashes = /^ {0,3}(#{1,6})(?:[ \t]|$)/.exec(line);
  if (hashes) return hashes[1].length;
  var summary = /^\s*<summary\b[^>]*\bclass\s*=\s*["'][^"']*\btoggle-h([1-6])\b/i.exec(line);
  return summary ? parseInt(summary[1], 10) : 0;
}

// The heading level where the selection starts: 1 to 6 in a heading (a "#"
// line or a sized toggle title of a Markdown note), 0 in normal text, null
// outside a note's text. The Title button shows it, and its menu marks it.
function getSelectionHeadingLevel() {
  var sel = window.getSelection();
  if (!sel || sel.rangeCount === 0) return null;
  var node = sel.getRangeAt(0).startContainer;
  if (node && node.nodeType === 3) node = node.parentNode;
  if (!node || !node.closest) return null;

  var markdownHost = node.closest('.markdown-editor');
  if (markdownHost) {
    var api = window.PoznoteMarkdownCodeMirror;
    if (!api || typeof api.getSelectionOffsets !== 'function' || typeof api.getValue !== 'function') return null;
    if (typeof api.isCodeMirrorEditor === 'function' && !api.isCodeMirrorEditor(markdownHost)) return null;
    var offsets = api.getSelectionOffsets(markdownHost);
    if (!offsets) return null;
    return markdownHeadingLevelAt(api.getValue(markdownHost), Math.min(offsets.start, offsets.end));
  }

  return null;
}

// The Title button's icon says the level of the heading the selection is in
// (H1 to H6), and the plain Title icon in normal text
function paintTitleButtonIcon(button, level) {
  var icon = button && button.querySelector ? button.querySelector('i.lucide') : null;
  if (!icon) return;
  var wanted = level >= 1 && level <= 6 ? 'lucide-heading-' + level : 'lucide-type-height';
  if (icon.classList.contains(wanted)) return;
  icon.classList.remove('lucide-type-height', 'lucide-heading-1', 'lucide-heading-2', 'lucide-heading-3',
    'lucide-heading-4', 'lucide-heading-5', 'lucide-heading-6');
  icon.classList.add(wanted);
}

function getEditorFromRange(range) {
  if (!range) return null;

  var node = range.commonAncestorContainer;
  if (node && node.nodeType === 3) {
    node = node.parentNode;
  }

  if (!node || !node.closest) return null;

  var markdownEditor = node.closest('.markdown-editor');
  if (markdownEditor) return markdownEditor;

  var editable = node.closest('[contenteditable="true"]');
  if (editable) return editable;

  return node.closest('.noteentry');
}

function captureScrollState(editor) {
  var rightCol = document.getElementById('right_col');
  var noteCard = editor && editor.closest ? editor.closest('.notecard') : null;

  return {
    rightCol: rightCol,
    rightColTop: rightCol ? rightCol.scrollTop : null,
    rightColLeft: rightCol ? rightCol.scrollLeft : null,
    noteCard: noteCard,
    noteCardTop: noteCard ? noteCard.scrollTop : null,
    noteCardLeft: noteCard ? noteCard.scrollLeft : null,
    windowX: window.scrollX || window.pageXOffset || 0,
    windowY: window.scrollY || window.pageYOffset || 0
  };
}

function restoreScrollState(scrollState) {
  if (!scrollState) return;

  if (scrollState.rightCol) {
    scrollState.rightCol.scrollTop = scrollState.rightColTop;
    scrollState.rightCol.scrollLeft = scrollState.rightColLeft;
  }

  if (scrollState.noteCard) {
    scrollState.noteCard.scrollTop = scrollState.noteCardTop;
    scrollState.noteCard.scrollLeft = scrollState.noteCardLeft;
  }

  window.scrollTo(scrollState.windowX, scrollState.windowY);
}

function focusEditorWithoutScroll(editor, scrollState) {
  if (!editor) return;

  if (window.PoznoteMarkdownCodeMirror &&
    typeof window.PoznoteMarkdownCodeMirror.isCodeMirrorEditor === 'function' &&
    window.PoznoteMarkdownCodeMirror.isCodeMirrorEditor(editor) &&
    typeof window.PoznoteMarkdownCodeMirror.focus === 'function') {
    window.PoznoteMarkdownCodeMirror.focus(editor);
    restoreScrollState(scrollState);
    return;
  }

  try {
    editor.focus({ preventScroll: true });
  } catch (e) {
    editor.focus();
    restoreScrollState(scrollState);
  }
}

function escapeMarkdownLinkLabel(text, fallback) {
  const normalized = String(text || '')
    .replace(/[\r\n\t]+/g, ' ')
    .trim();
  const value = normalized || fallback || '';
  return value
    .replace(/\\/g, '\\\\')
    .replace(/\[/g, '\\[')
    .replace(/\]/g, '\\]');
}

function normalizeMarkdownLinkDestination(url) {
  const value = String(url || '').trim();
  if (!value) return '';
  if (/[\u0000-\u001F\u007F]/.test(value)) return '';
  const schemeMatch = value.match(/^([a-z][a-z0-9+.-]*):/i);
  if (schemeMatch) {
    const scheme = schemeMatch[1].toLowerCase();
    if (scheme !== 'http' && scheme !== 'https' && scheme !== 'mailto' && scheme !== 'tel') {
      return '';
    }
  }
  return value.replace(/[()\s<>]/g, function (match) {
    return encodeURIComponent(match);
  });
}

function buildSafeMarkdownLink(label, url) {
  const destination = normalizeMarkdownLinkDestination(url);
  if (!destination) return '';
  return '[' + escapeMarkdownLinkLabel(label || url || 'link', 'link') + '](' + destination + ')';
}
