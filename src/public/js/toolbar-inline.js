// Toolbar: inline code, and the test for a caret in a note's editable text.

function toggleInlineCode() {
  if (typeof isInMarkdownEditor === 'function' && isInMarkdownEditor()) {
    if (typeof applyMarkdownInlineCode === 'function') {
      applyMarkdownInlineCode();
    }
  }
}

/**
 * Check if cursor is in an editable note area
 */
function isCursorInEditableNote() {
  const selection = window.getSelection();

  // Check if there's a selection/cursor
  if (!selection.rangeCount) {
    return false;
  }

  // Get the current element
  const range = selection.getRangeAt(0);
  let container = range.commonAncestorContainer;
  if (container.nodeType === 3) { // Text node
    container = container.parentNode;
  }

  // Check if we're inside a contenteditable note area
  const editableElement = container.closest && container.closest('[contenteditable="true"]');
  const noteEntry = container.closest && container.closest('.noteentry');
  const markdownEditor = container.closest && container.closest('.markdown-editor');

  // Check for title input
  if (document.activeElement && document.activeElement.classList.contains('css-title')) {
    return true;
  }

  // Return true if we're in any editable note context
  return (editableElement && noteEntry) || markdownEditor;
}
