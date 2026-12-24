// Drawn selection: full lines start where the text starts.
//
// CodeMirror draws a selected line that is covered from its start (the lines
// after the first one of a selection, and the continuation rows of a wrapped
// line) from a left edge it computes as the border edge of .cm-content plus the
// padding of the first .cm-line it finds. Poznote gives the text its inset as
// padding on .cm-content (css/markdown.css) and none to the lines, so those
// rows began a few pixels left of the text while the first line, drawn from its
// first character, began at the text: a notch at the start of every multi-line
// selection. And when the first line in view is a list item, its own padding
// became the edge of every other line.
//
// The edge is not configurable, so the rectangles it produces are moved: one
// that starts at the edge CodeMirror computed starts at the text instead, the
// left edge of .cm-content's content box. Rectangles that start at a character
// are left alone. The cursor is only touched where it had no height (drawnCaret).
//
// A selection that starts or ends inside syntax the view hides (the "> " of a
// quote, the "# " of a heading, the "**" of bold at the start of a line, all
// display: none in rich text) drew nothing over its full lines: CodeMirror
// measures the first line from the position where the selection starts, and a
// position inside display: none has no coordinates, so that line kept its
// starting top of 1e9 and bottom of -1e9 and the block between the first and
// last line was drawn from -1e9, too tall to be painted. Ctrl+A in a note that
// begins with a quote or a heading highlighted only its last line. The ends of
// the range are moved to the nearest position the view draws, in the same line,
// which changes nothing on screen since the hidden characters have no width.
import { EditorSelection } from '@codemirror/state'
import { Direction, RectangleMarker } from '@codemirror/view'

const SELECTION_CLASS = 'cm-selectionBackground'
const originalForRange = RectangleMarker.forRange

// Positions examined when looking for a drawn one: a hidden tag (a coloured
// <span style=...>) can be long; a line hidden end to end is left as it is.
const MAX_HIDDEN_STEP = 400

function drawnPos (view, pos, limit, dir) {
  // The sides CodeMirror's drawing passes (rectanglesForRange), 2 at a start
  if (view.coordsAtPos(pos, dir > 0 ? 2 : -2)) return pos
  const line = view.state.doc.lineAt(pos)
  const end = dir > 0 ? Math.min(line.to, limit) : Math.max(line.from, limit)
  for (let p = pos + dir, n = 0; dir > 0 ? p <= end : p >= end; p += dir, n++) {
    if (n > MAX_HIDDEN_STEP) break
    if (view.coordsAtPos(p, dir > 0 ? 2 : -2)) return p
  }
  return pos
}

function drawnRange (view, range) {
  const { viewport } = view
  if (range.to <= viewport.from || range.from >= viewport.to) return range
  // Outside the viewport nothing has coordinates: CodeMirror draws from its
  // edge, which can fall on a hidden marker too (a heading at the top of it).
  const start = Math.max(range.from, viewport.from)
  const stop = Math.min(range.to, viewport.to)
  const from = drawnPos(view, start, stop, 1)
  const to = drawnPos(view, stop, from, -1)
  if (from === range.from && to === range.to) return range
  if (to <= from) return range
  return EditorSelection.range(from, to)
}

// The line element a position is drawn in, when it is a line of a code block
// of the live views (.cm-live-code, padded inside the block's frame)
function codeLineElementAt (view, pos) {
  let node
  try {
    node = view.domAtPos(pos).node
  } catch (error) {
    return null
  }
  const element = node && (node.nodeType === 1 ? node : node.parentElement)
  const line = element && element.closest ? element.closest('.cm-line') : null
  return line && line.classList.contains('cm-live-code') && view.contentDOM.contains(line) ? line : null
}

// Where the text of a code block starts and ends, when both ends of the
// selection are in the same block: the block's lines have 30px of padding
// inside its frame (css/markdown.css), and a selection drawn from the edge of
// the note spilt over it, on the left and the right. null otherwise.
function codeTextEdges (view, range, baseLeft) {
  const first = codeLineElementAt(view, range.from)
  if (!first) return null
  const last = codeLineElementAt(view, range.to)
  if (!last || last.parentElement !== first.parentElement) return null
  let left = -Infinity
  let right = Infinity
  for (const line of first === last ? [first] : [first, last]) {
    const rect = line.getBoundingClientRect()
    const style = window.getComputedStyle(line)
    // (a numbered line starts further in than a fence line: the larger inset)
    left = Math.max(left, rect.left - baseLeft + (parseFloat(style.borderLeftWidth) || 0) + (parseFloat(style.paddingLeft) || 0))
    right = Math.min(right, rect.right - baseLeft - (parseFloat(style.borderRightWidth) || 0) - (parseFloat(style.paddingRight) || 0))
  }
  return Number.isFinite(left) && Number.isFinite(right) && right > left ? { left, right } : null
}

// A caret after syntax that ends its line out of sight (the "**" of bold, the
// "](address)" of a link) is measured against text of no size, and was drawn
// with no height: it takes the height of the last character drawn before it.
function drawnCaret (view, range, markers) {
  const caret = markers[0]
  if (!caret || caret.height == null || caret.height > 1) return markers
  const rect = view.coordsAtPos(range.head, range.assoc || 1)
  if (!rect) return markers
  const line = view.state.doc.lineAt(range.head)
  for (let pos = range.head - 1, n = 0; pos > line.from && n < MAX_HIDDEN_STEP; pos--, n++) {
    const drawn = view.coordsAtPos(pos, -1)
    if (!drawn || drawn.bottom - drawn.top < 2) continue
    return [new RectangleMarker(caret.className, caret.left, caret.top + (drawn.top - rect.top) / view.scaleY, caret.width, (drawn.bottom - drawn.top) / view.scaleY)]
  }
  return markers
}

RectangleMarker.forRange = function (view, className, range) {
  if (range.empty) return drawnCaret(view, range, originalForRange.call(this, view, className, range))
  if (className !== SELECTION_CLASS) return originalForRange.call(this, view, className, range)
  // A selection that starts at the start of a line (moved past its hidden
  // "> " or "# " or not): that line is drawn from the edge like the full lines
  // under it, the bar of a quote and the bullet of a list included, instead of
  // from its first character.
  const drawn = drawnRange(view, range)
  const openFirstLine = view.state.doc.lineAt(range.from).from === range.from
  const markers = originalForRange.call(this, view, className, drawn)
  if (!markers.length || view.textDirection !== Direction.LTR) return markers

  const content = view.contentDOM
  const contentRect = content.getBoundingClientRect()
  const contentStyle = window.getComputedStyle(content)
  const scrollRect = view.scrollDOM.getBoundingClientRect()
  const baseLeft = scrollRect.left - view.scrollDOM.scrollLeft * view.scaleX

  // The edge CodeMirror used, computed as it does (rectanglesForRange).
  const lineElt = content.querySelector('.cm-line')
  const lineStyle = lineElt && window.getComputedStyle(lineElt)
  const openLeft = contentRect.left - baseLeft +
    (lineStyle ? parseInt(lineStyle.paddingLeft, 10) + Math.min(0, parseInt(lineStyle.textIndent, 10)) : 0)
  const textLeft = contentRect.left - baseLeft +
    (parseFloat(contentStyle.borderLeftWidth) || 0) + (parseFloat(contentStyle.paddingLeft) || 0)
  if (!Number.isFinite(openLeft) || !Number.isFinite(textLeft)) return markers

  // Inside one code block: every rectangle within the block's text
  const code = codeTextEdges(view, drawn, baseLeft)
  if (code) {
    return markers.map(marker => {
      if (marker.width == null) return marker
      const left = Math.max(marker.left, code.left)
      const right = Math.min(marker.left + marker.width, code.right)
      if (Math.abs(left - marker.left) < 0.5 && Math.abs(right - marker.left - marker.width) < 0.5) return marker
      return new RectangleMarker(marker.className, left, marker.top, Math.max(0, right - left), marker.height)
    })
  }

  return markers.map((marker, index) => {
    if (marker.width == null) return marker
    const fromEdge = Math.abs(marker.left - openLeft) <= 0.5 ||
      (index === 0 && openFirstLine && marker.left > textLeft)
    if (!fromEdge || Math.abs(marker.left - textLeft) < 0.5) return marker
    const width = Math.max(0, marker.left + marker.width - textLeft)
    return new RectangleMarker(marker.className, textLeft, marker.top, width, marker.height)
  })
}
