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
// are left alone. Only the selection background is touched, never the cursor.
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

RectangleMarker.forRange = function (view, className, range) {
  if (range.empty || className !== SELECTION_CLASS) return originalForRange.call(this, view, className, range)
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

  return markers.map((marker, index) => {
    if (marker.width == null) return marker
    const fromEdge = Math.abs(marker.left - openLeft) <= 0.5 ||
      (index === 0 && openFirstLine && marker.left > textLeft)
    if (!fromEdge || Math.abs(marker.left - textLeft) < 0.5) return marker
    const width = Math.max(0, marker.left + marker.width - textLeft)
    return new RectangleMarker(marker.className, textLeft, marker.top, width, marker.height)
  })
}
