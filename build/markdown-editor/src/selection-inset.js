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
import { Direction, RectangleMarker } from '@codemirror/view'

const SELECTION_CLASS = 'cm-selectionBackground'
const originalForRange = RectangleMarker.forRange

RectangleMarker.forRange = function (view, className, range) {
  const markers = originalForRange.call(this, view, className, range)
  if (range.empty || !markers.length || className !== SELECTION_CLASS) return markers
  if (view.textDirection !== Direction.LTR) return markers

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

  const shift = openLeft - textLeft
  if (!Number.isFinite(shift) || Math.abs(shift) < 0.5) return markers

  return markers.map(marker => {
    if (marker.width == null || Math.abs(marker.left - openLeft) > 0.5) return marker
    const width = Math.max(0, marker.width + shift)
    return new RectangleMarker(marker.className, textLeft, marker.top, width, marker.height)
  })
}
