// Toolbar: font size and code blocks.

// options.anchorPoint ({x, y}): the menu opens there instead of under a
// button, for a right-click on a heading (openHeadingMenuFromContextMenu)
function changeFontSize(triggerButton, options) {
  const anchorPoint = options && options.anchorPoint ? options.anchorPoint : null;
  // Close any existing font size popup (a right-click reopens it where it is)
  const existingPopup = document.querySelector('.font-size-popup');
  if (existingPopup) {
    existingPopup.remove();
    if (!anchorPoint) return;
  }

  // Save the current selection before opening popup - declare in function scope
  const selection = window.getSelection();
  const savedRange = selection.rangeCount > 0 ? selection.getRangeAt(0).cloneRange() : null;

  // Selected text, or a bare caret in a note: a heading is a whole line, so
  // the caret's line is enough to say which one. (The button of the bar above
  // a phone's keyboard is pressed with nothing selected, and did nothing.)
  const hasSelection = savedRange && !savedRange.collapsed;
  if (!savedRange || (!hasSelection && !getEditorFromRange(savedRange))) {
    return;
  }

  // Detect if we're in markdown BEFORE opening the popup
  const savedIsMarkdown = typeof isInMarkdownEditor === 'function' && isInMarkdownEditor();

  // Find the font size button to position the popup: the one clicked (note
  // toolbar, floating toolbar or mobile editor bar), else the toolbar's
  const fontSizeButton = (triggerButton && triggerButton.closest && triggerButton.closest('.btn-text-height, .mobile-editor-bar-btn'))
    || document.querySelector('.btn-text-height');
  if (!fontSizeButton && !anchorPoint) return;

  // The level the selection is already at: that choice is marked in the menu
  const currentLevel = typeof getSelectionHeadingLevel === 'function' ? getSelectionHeadingLevel() : null;
  const currentStyle = currentLevel === null ? null : (currentLevel ? String(currentLevel) : 'normal');

  // Create the popup
  const popup = document.createElement('div');
  popup.className = 'font-size-popup';
  popup.setAttribute('role', 'menu');

  // Block style options aligned with the slash menu title commands
  const textStyles = [
    { value: 'normal', key: 'slash_menu.normal_text', fallback: 'Normal text', preview: 'Text', previewClass: 'style-normal' },
    { value: '1', key: 'slash_menu.heading_1', fallback: 'Heading 1', preview: 'H1', previewClass: 'style-h1' },
    { value: '2', key: 'slash_menu.heading_2', fallback: 'Heading 2', preview: 'H2', previewClass: 'style-h2' },
    { value: '3', key: 'slash_menu.heading_3', fallback: 'Heading 3', preview: 'H3', previewClass: 'style-h3' },
    { value: '4', key: 'slash_menu.heading_4', fallback: 'Heading 4', preview: 'H4', previewClass: 'style-h4' },
    { value: '5', key: 'slash_menu.heading_5', fallback: 'Heading 5', preview: 'H5', previewClass: 'style-h5' },
    { value: '6', key: 'slash_menu.heading_6', fallback: 'Heading 6', preview: 'H6', previewClass: 'style-h6' }
  ];

  // Build popup content
  let popupHTML = '';
  textStyles.forEach(style => {
    popupHTML += `
      <div class="font-size-item${style.value === currentStyle ? ' is-current' : ''}" data-style="${style.value}" role="menuitemradio" aria-checked="${style.value === currentStyle ? 'true' : 'false'}">
        <span class="size-label">${tr(style.key, null, style.fallback)}</span>
        <span class="size-preview ${style.previewClass}">${style.preview}</span>
      </div>
    `;
  });

  popup.innerHTML = popupHTML;

  // Append popup to body and compute coordinates so it doesn't get clipped.
  // position: fixed, not absolute: on mobile <body> is itself the horizontal
  // scroller (css/index-mobile.css), so while a note is open body.scrollLeft is
  // one viewport wide and an absolutely-positioned popup lands off-screen.
  document.body.appendChild(popup);
  popup.style.position = 'fixed';
  popup.style.minWidth = '180px';

  // Position near the button, clamp to viewport. Right-align the popup on the
  // button, but never past the left edge: a fixed -220px offset put it fully
  // off-screen on narrow (mobile) viewports, where the button sits near x=220.
  if (anchorPoint) {
    // (the stylesheet's right: 0 would stretch it from the pointer to the edge)
    popup.style.right = 'auto';
    popup.style.left = (anchorPoint.x + 2) + 'px';
    popup.style.top = (anchorPoint.y + 2) + 'px';
    clampToViewport(popup, 8);
  } else {
    const btnRect = typeof window.getToolbarButtonRect === 'function' ? window.getToolbarButtonRect(fontSizeButton) : fontSizeButton.getBoundingClientRect();
    const popupWidth = popup.offsetWidth || 220;
    popup.style.left = Math.max(8, btnRect.right - popupWidth) + 'px';
    popup.style.top = (btnRect.bottom + 8) + 'px';
    clampToViewport(popup, 8);
    if (typeof window.placePopupAboveMobileEditorBar === 'function') {
      window.placePopupAboveMobileEditorBar(popup, fontSizeButton);
    }
  }

  // Show popup with animation
  setTimeout(() => {
    popup.classList.add('show');
  }, 10);

  // Add click handlers for text style items
  popup.querySelectorAll('.font-size-item').forEach(item => {
    item.addEventListener('click', (e) => {
      e.stopPropagation();
      const style = item.getAttribute('data-style');

      // Restore selection on the same editor without changing the current scroll position.
      const editor = getEditorFromRange(savedRange) || document.querySelector('.markdown-editor, [contenteditable="true"]');
      if (editor && savedRange) {
        const scrollState = captureScrollState(editor);
        focusEditorWithoutScroll(editor, scrollState);

        // Restore the saved selection
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(savedRange);
        restoreScrollState(scrollState);

        if (savedIsMarkdown) {
          // Use the markdown-specific heading function
          if (typeof applyMarkdownHeadingLevel === 'function') {
            applyMarkdownHeadingLevel(style);
          }
          // Force refresh outline panel for markdown notes after preview update
          // Wait 350ms for markdown preview debounce (300ms) + rendering time
          if (window.outlinePanel && window.outlinePanel.refresh) {
            setTimeout(() => {
              window.outlinePanel.refresh();
            }, 350);
          }
        }

        const noteentry = editor.closest('.noteentry') || document.querySelector('.noteentry');
        if (noteentry) {
          noteentry.dispatchEvent(new Event('input', { bubbles: true }));
        }

        requestAnimationFrame(() => restoreScrollState(scrollState));
      }

      // Close popup
      popup.classList.remove('show');
      setTimeout(() => {
        popup.remove();
      }, 200);
    });
  });

  setupPopupDismiss(popup, '.btn-text-height');
}

// Right-click on a heading of a note: the heading menu above, at the pointer,
// to change its level or turn it back into normal text: in the three editor
// views of a Markdown note, a "#" line or a sized toggle title. The caret goes to the click unless a
// selection inside the heading is already there; a selection reaching past
// the heading keeps the selection menu. Returns true when the menu opened.
function openHeadingMenuFromContextMenu(event) {
  const target = event && event.target;
  if (!target || !target.closest) return false;
  const point = { x: event.clientX, y: event.clientY };

  const cmApi = window.PoznoteMarkdownCodeMirror;
  const markdownEditor = target.closest('.markdown-editor');
  if (markdownEditor) {
    if (!cmApi || typeof cmApi.isCodeMirrorEditor !== 'function' || !cmApi.isCodeMirrorEditor(markdownEditor)) return false;
    if (typeof cmApi.getPosAtCoords !== 'function' || typeof cmApi.getValue !== 'function' ||
        typeof cmApi.getSelectionOffsets !== 'function' || typeof cmApi.setSelection !== 'function') return false;
    if (markdownEditor.classList.contains('markdown-editor-readonly')) return false;
    const notecard = markdownEditor.closest('.notecard');
    if (notecard && notecard.getAttribute('data-note-locked') === '1') return false;
    // The text of a line only: a widget drawn in place of a line has its own
    // menu or none (the nearest editing host decides, as for links)
    const line = target.closest('.cm-line');
    const host = target.closest('[contenteditable]');
    if (!line || !host || host.getAttribute('contenteditable') !== 'true') return false;

    const pos = cmApi.getPosAtCoords(markdownEditor, point.x, point.y);
    if (typeof pos !== 'number') return false;
    const source = cmApi.getValue(markdownEditor) || '';
    if (!markdownHeadingLevelAt(source, pos)) return false;
    const lineStart = source.lastIndexOf('\n', pos - 1) + 1;
    const isToggleTitle = /^\s*<summary\b/i.test(source.slice(lineStart, lineStart + 40));
    // A "# comment" in a code block is no heading: the editor says which
    // lines are (heading line in Live preview / Rich text, heading token in
    // the source view)
    if (!isToggleTitle && !line.classList.contains('cm-live-heading') && !line.querySelector('.poznote-cm-heading')) return false;

    let lineEnd = source.indexOf('\n', lineStart);
    if (lineEnd === -1) lineEnd = source.length;
    const offsets = cmApi.getSelectionOffsets(markdownEditor);
    const from = offsets ? Math.min(offsets.start, offsets.end) : -1;
    const to = offsets ? Math.max(offsets.start, offsets.end) : -1;
    if (offsets && from !== to && (from < lineStart || to > lineEnd)) {
      // A selection over the heading and more: the selection menu's
      if (pos >= from && pos <= to) return false;
    }
    if (!offsets || from < lineStart || to > lineEnd) cmApi.setSelection(markdownEditor, pos, pos);
    if (typeof cmApi.focus === 'function') cmApi.focus(markdownEditor);
    changeFontSize(null, { anchorPoint: point });
    return true;
  }

  return false;
}
window.openHeadingMenuFromContextMenu = openHeadingMenuFromContextMenu;

// Paragraph alignment picker, same look as the text style popup above; the
// pick goes through applyMarkdownAlignment()
function changeAlignment(triggerButton) {
  const existingPopup = document.querySelector('.align-popup');
  if (existingPopup) {
    if (existingPopup._close) existingPopup._close();
    else existingPopup.remove();
    return;
  }

  const selection = window.getSelection();
  const savedRange = selection.rangeCount > 0 ? selection.getRangeAt(0).cloneRange() : null;
  const editor = savedRange ? getEditorFromRange(savedRange) : null;
  const button = (triggerButton && triggerButton.closest ? triggerButton.closest('.btn-align, .mobile-editor-bar-btn') : null)
    || document.querySelector('.btn-align');
  if (!editor || !button) return;
  if (typeof isInMarkdownEditor !== 'function' || !isInMarkdownEditor()) return;

  const t = window.t || ((key, params, fallback) => fallback);
  const options = [
    { value: 'left', icon: 'lucide-align-left', key: 'slash_menu.align_left', fallback: 'Left' },
    { value: 'center', icon: 'lucide-align-center', key: 'slash_menu.align_center', fallback: 'Center' },
    { value: 'right', icon: 'lucide-align-right', key: 'slash_menu.align_right', fallback: 'Right' },
    { value: 'justify', icon: 'lucide-align-justify', key: 'slash_menu.align_justify', fallback: 'Justify' }
  ];

  const popup = document.createElement('div');
  popup.className = 'font-size-popup align-popup';
  options.forEach(option => {
    const item = document.createElement('div');
    item.className = 'font-size-item';
    item.dataset.align = option.value;
    const label = document.createElement('span');
    label.className = 'size-label';
    label.textContent = t(option.key, null, option.fallback);
    const icon = document.createElement('i');
    icon.className = 'lucide ' + option.icon;
    item.appendChild(icon);
    item.appendChild(label);
    popup.appendChild(item);
  });

  // Fixed, under the button (or the menu listing it): the toolbar clips
  document.body.appendChild(popup);
  popup.style.position = 'fixed';
  const btnRect = typeof window.getToolbarButtonRect === 'function' ? window.getToolbarButtonRect(button) : button.getBoundingClientRect();
  popup.style.left = Math.max(8, btnRect.right - (popup.offsetWidth || 180)) + 'px';
  popup.style.top = (btnRect.bottom + 8) + 'px';
  clampToViewport(popup, 8);
  if (typeof window.placePopupAboveMobileEditorBar === 'function') {
    window.placePopupAboveMobileEditorBar(popup, button);
  }
  setTimeout(() => popup.classList.add('show'), 10);

  const close = setupPopupDismiss(popup, '.btn-align');
  popup._close = close;
  popup.addEventListener('click', (e) => {
    const item = e.target.closest('.font-size-item');
    if (!item) return;
    e.stopPropagation();
    const scrollState = captureScrollState(editor);
    focusEditorWithoutScroll(editor, scrollState);
    const sel = window.getSelection();
    sel.removeAllRanges();
    sel.addRange(savedRange);
    if (typeof applyMarkdownAlignment === 'function') applyMarkdownAlignment(item.dataset.align);
    requestAnimationFrame(() => restoreScrollState(scrollState));
    close();
  });
}

// Quote picker: the selected lines or blocks go back to normal text, or
// become a blockquote or one of the callouts (Note, Tip, Important, Warning,
// Caution), the choices of the selection menu's Quote submenu (QUOTE_CHOICES
// in js/slash-command.js), with the same look as the alignment picker above
// options.anchorPoint ({x, y}): the menu opens there instead of under the
// button, for a right-click on a quote (openQuoteMenuFromContextMenu)
function changeQuote(triggerButton, options) {
  const anchorPoint = options && options.anchorPoint ? options.anchorPoint : null;
  // Close an open one (a right-click reopens it where it is)
  const existingPopup = document.querySelector('.quote-popup');
  if (existingPopup) {
    if (existingPopup._close) existingPopup._close();
    else existingPopup.remove();
    if (!anchorPoint) return;
  }

  const types = window.POZNOTE_QUOTE_CHOICES;
  if (!Array.isArray(types) || typeof window.applyQuoteToSelection !== 'function') return;

  const selection = window.getSelection();
  const savedRange = selection.rangeCount > 0 ? selection.getRangeAt(0).cloneRange() : null;
  const editor = savedRange ? getEditorFromRange(savedRange) : null;
  const button = (triggerButton && triggerButton.closest ? triggerButton.closest('.btn-quote') : null)
    || document.querySelector('.btn-quote');
  if (!editor || (!button && !anchorPoint)) return;
  if (typeof isInMarkdownEditor !== 'function' || !isInMarkdownEditor()) return;

  const t = window.t || ((key, params, fallback) => fallback);
  // What the selection already is: that choice is marked in the menu
  const currentType = typeof window.getSelectionQuoteType === 'function' ? window.getSelectionQuoteType() : null;
  const popup = document.createElement('div');
  popup.className = 'font-size-popup quote-popup';
  popup.setAttribute('role', 'menu');
  types.forEach(type => {
    const item = document.createElement('div');
    item.className = 'font-size-item';
    item.dataset.quote = type.id;
    item.setAttribute('role', 'menuitemradio');
    const isCurrent = type.id === currentType;
    item.setAttribute('aria-checked', isCurrent ? 'true' : 'false');
    if (isCurrent) item.classList.add('is-current');
    const icon = document.createElement('i');
    icon.className = 'lucide ' + type.icon;
    // The colour the callout itself is painted with, as in the slash menu
    if (type.iconColor) icon.style.color = type.iconColor;
    const label = document.createElement('span');
    label.className = 'size-label';
    label.textContent = t(type.labelKey, null, type.fallback);
    item.appendChild(icon);
    item.appendChild(label);
    popup.appendChild(item);
  });

  // Fixed, under the button (or the menu listing it): the toolbar clips
  document.body.appendChild(popup);
  popup.style.position = 'fixed';
  if (anchorPoint) {
    // (the stylesheet's right: 0 would stretch it from the pointer to the edge)
    popup.style.right = 'auto';
    popup.style.left = (anchorPoint.x + 2) + 'px';
    popup.style.top = (anchorPoint.y + 2) + 'px';
    clampToViewport(popup, 8);
  } else {
    const btnRect = typeof window.getToolbarButtonRect === 'function' ? window.getToolbarButtonRect(button) : button.getBoundingClientRect();
    popup.style.left = Math.max(8, btnRect.right - (popup.offsetWidth || 180)) + 'px';
    popup.style.top = (btnRect.bottom + 8) + 'px';
    clampToViewport(popup, 8);
    if (typeof window.placePopupAboveMobileEditorBar === 'function') {
      window.placePopupAboveMobileEditorBar(popup, button);
    }
  }
  setTimeout(() => popup.classList.add('show'), 10);

  const close = setupPopupDismiss(popup, '.btn-quote');
  popup._close = close;
  popup.addEventListener('click', (e) => {
    const item = e.target.closest('.font-size-item');
    if (!item) return;
    e.stopPropagation();
    const scrollState = captureScrollState(editor);
    focusEditorWithoutScroll(editor, scrollState);
    const sel = window.getSelection();
    sel.removeAllRanges();
    sel.addRange(savedRange);
    window.applyQuoteToSelection(item.dataset.quote);
    requestAnimationFrame(() => restoreScrollState(scrollState));
    close();
  });
}

// Whether `pos` is inside a fenced code block of `source` (a "> line" there is
// code, not a quote)
function isInsideMarkdownFence(source, pos) {
  const lines = source.slice(0, source.lastIndexOf('\n', pos - 1) + 1).split('\n');
  let fence = null;
  for (const line of lines) {
    const match = /^[ \t]{0,3}(`{3,}|~{3,})/.exec(line);
    if (!match) continue;
    if (!fence) fence = match[1];
    else if (match[1].charAt(0) === fence.charAt(0) && match[1].length >= fence.length) fence = null;
  }
  return !!fence;
}

// Right-click on a quote or a callout of a note: the Quote button's menu, at
// the pointer, to change its type or take it back to normal text, in the
// three editor views of a Markdown note. The caret goes to the click unless a
// selection inside the quote is already there; a selection reaching past the
// quote keeps the selection menu. Returns true when the menu opened.
function openQuoteMenuFromContextMenu(event) {
  const target = event && event.target;
  if (!target || !target.closest) return false;
  if (!Array.isArray(window.POZNOTE_QUOTE_CHOICES) || typeof window.applyQuoteToSelection !== 'function') return false;
  const point = { x: event.clientX, y: event.clientY };

  const cmApi = window.PoznoteMarkdownCodeMirror;
  const markdownEditor = target.closest('.markdown-editor');
  if (!markdownEditor) return false;
  if (!cmApi || typeof cmApi.isCodeMirrorEditor !== 'function' || !cmApi.isCodeMirrorEditor(markdownEditor)) return false;
  if (typeof cmApi.getPosAtCoords !== 'function' || typeof cmApi.getValue !== 'function' ||
      typeof cmApi.getSelectionOffsets !== 'function' || typeof cmApi.setSelection !== 'function') return false;
  if (markdownEditor.classList.contains('markdown-editor-readonly')) return false;
  const notecard = markdownEditor.closest('.notecard');
  if (notecard && notecard.getAttribute('data-note-locked') === '1') return false;
  // The text of a line only: a widget drawn in place of a line has its own
  // menu or none (the nearest editing host decides, as for links)
  const line = target.closest('.cm-line');
  const host = target.closest('[contenteditable]');
  if (!line || !host || host.getAttribute('contenteditable') !== 'true') return false;

  const pos = cmApi.getPosAtCoords(markdownEditor, point.x, point.y);
  if (typeof pos !== 'number') return false;
  const source = cmApi.getValue(markdownEditor) || '';
  const QUOTE_LINE = /^[ \t]{0,3}>/;
  const lineStart = source.lastIndexOf('\n', pos - 1) + 1;
  let lineEnd = source.indexOf('\n', lineStart);
  if (lineEnd === -1) lineEnd = source.length;
  if (!QUOTE_LINE.test(source.slice(lineStart, lineEnd))) return false;
  if (isInsideMarkdownFence(source, pos)) return false;

  // The whole quote: the "> lines" that follow one another around the click
  let quoteStart = lineStart;
  while (quoteStart > 0) {
    const previousStart = source.lastIndexOf('\n', quoteStart - 2) + 1;
    if (!QUOTE_LINE.test(source.slice(previousStart, quoteStart - 1))) break;
    quoteStart = previousStart;
  }
  let quoteEnd = lineEnd;
  while (quoteEnd < source.length) {
    let nextEnd = source.indexOf('\n', quoteEnd + 1);
    if (nextEnd === -1) nextEnd = source.length;
    if (!QUOTE_LINE.test(source.slice(quoteEnd + 1, nextEnd))) break;
    quoteEnd = nextEnd;
  }

  const offsets = cmApi.getSelectionOffsets(markdownEditor);
  const from = offsets ? Math.min(offsets.start, offsets.end) : -1;
  const to = offsets ? Math.max(offsets.start, offsets.end) : -1;
  if (offsets && from !== to && (from < quoteStart || to > quoteEnd)) {
    // A selection over the quote and more: the selection menu's
    if (pos >= from && pos <= to) return false;
  }
  if (!offsets || from < quoteStart || to > quoteEnd) cmApi.setSelection(markdownEditor, pos, pos);
  if (typeof cmApi.focus === 'function') cmApi.focus(markdownEditor);
  changeQuote(null, { anchorPoint: point });
  return !!document.querySelector('.quote-popup');
}
window.openQuoteMenuFromContextMenu = openQuoteMenuFromContextMenu;

function toggleCodeBlock() {
  if (typeof isInMarkdownEditor === 'function' && isInMarkdownEditor()) {
    if (typeof applyMarkdownCodeBlock === 'function') {
      applyMarkdownCodeBlock();
    }
  }
}
