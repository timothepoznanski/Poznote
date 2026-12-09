// Copying a link in the "Rich text" view keeps the link.
//
// That view hides the syntax of a link, "[" and "](address)", and shows only
// its text, so a selection of the text of a link covered the text alone:
// copied, it was pasted as plain words and the link was gone. Cut was worse,
// it left "[](address)" behind, an empty link the view draws as its source.
//
// The text of a link that the selection covers, whole or in part, is copied
// with its syntax around it ("[part](address)"); a [[Title]] whose whole title
// is selected keeps its brackets (part of a title would name another note).
// The clipboard also gets an HTML version where the links are real links, so
// pasting into a mail or a document gives the link and not its Markdown.
// Cutting the whole text of a link takes the link away with it.
//
// Only while the syntax is hidden (<body data-markdown-live-syntax="0">): in
// Live preview and in the source view the brackets are in sight, and what is
// selected is what is copied, as anywhere else. Nothing else changes: a
// selection that touches no link is left to the editor's own copy.

import { EditorView } from '@codemirror/view'
import { syntaxTree, ensureSyntaxTree } from '@codemirror/language'

// The same reading as NOTE_REFERENCE_REGEX of live-preview.js
const NOTE_REFERENCE_REGEX = /\[\[([^\]]+)\]\]/g
const CODE_NODES = ['FencedCode', 'CodeBlock', 'InlineCode', 'CodeText']

function syntaxHidden() {
  return !(document.body && document.body.getAttribute('data-markdown-live-syntax') === '1')
}

// The links of [from, to]: their whole span, the span of their text, and
// what goes around the text
function linkPiecesIn(state, from, to) {
  const tree = ensureSyntaxTree(state, to, 200) || syntaxTree(state)
  const doc = state.doc
  const pieces = []

  tree.iterate({
    from,
    to,
    enter(node) {
      if (node.name !== 'Link') return
      // The shape decorateLink() of live-preview.js hides: four marks, an
      // address and some text. A link it leaves alone shows its syntax.
      const marks = node.node.getChildren('LinkMark')
      const url = node.node.getChild('URL')
      if (marks.length >= 4 && url) {
        const labelFrom = marks[0].to
        const labelTo = marks[1].from
        if (labelTo > labelFrom && doc.sliceString(labelFrom, labelTo).trim()) {
          pieces.push({
            from: node.from,
            to: node.to,
            labelFrom,
            labelTo,
            open: doc.sliceString(node.from, labelFrom),
            close: doc.sliceString(labelTo, node.to),
            href: doc.sliceString(url.from, url.to),
            whole: false
          })
        }
      }
      return false
    }
  })

  for (let pos = from; pos <= to;) {
    const line = doc.lineAt(pos)
    if (line.text.indexOf('[[') !== -1) {
      NOTE_REFERENCE_REGEX.lastIndex = 0
      let match
      while ((match = NOTE_REFERENCE_REGEX.exec(line.text))) {
        const refFrom = line.from + match.index
        const refTo = refFrom + match[0].length
        if (refTo <= from || refFrom >= to || !match[1].trim()) continue
        if (line.text.charAt(match.index - 1) === '\\' || !isNoteReference(tree, refFrom)) continue
        pieces.push({ from: refFrom, to: refTo, labelFrom: refFrom + 2, labelTo: refTo - 2, open: '[[', close: ']]', href: '', whole: true })
      }
    }
    if (line.to >= to) break
    pos = line.to + 1
  }

  return pieces.sort((a, b) => a.from - b.from)
}

// As decorateNoteReferences() of live-preview.js: not in code, a link, an
// address or an image, which draw their brackets as text
function isNoteReference(tree, from) {
  for (let node = tree.resolveInner(from + 2, 1); node; node = node.parent) {
    if (CODE_NODES.includes(node.name)) return false
    if (node.name === 'Image' || node.name === 'Autolink' || node.name === 'HTMLTag' || node.name === 'URL') return false
    if (node.name === 'Link' && node.getChild('URL')) return false
  }
  return true
}

function escapeHtml(text) {
  return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')
}

function textToHtml(text) {
  return escapeHtml(text).replace(/\n/g, '<br>')
}

// index.php?note=12 is no address outside Poznote: the HTML gets the full one
function absoluteHref(href) {
  const value = href.trim().replace(/^<|>$/g, '')
  if (!value || /^(javascript|vbscript|data):/i.test(value)) return ''
  try {
    return new URL(value, window.location.href).href
  } catch (error) {
    return ''
  }
}

// What one selected range copies, and what cutting it deletes
function copyRange(state, from, to) {
  const doc = state.doc
  let text = ''
  let html = ''
  let pos = from
  let changed = false
  let deleteFrom = from
  let deleteTo = to

  for (const piece of linkPiecesIn(state, from, to)) {
    const textFrom = Math.max(from, piece.labelFrom)
    const textTo = Math.min(to, piece.labelTo)
    if (textFrom >= textTo) continue
    const coversText = textFrom === piece.labelFrom && textTo === piece.labelTo
    if (piece.whole && !coversText) continue
    const spanFrom = Math.max(from, piece.from)
    const spanTo = Math.min(to, piece.to)
    if (spanFrom < pos) continue

    const before = doc.sliceString(pos, spanFrom)
    const label = doc.sliceString(textFrom, textTo)
    text += before + piece.open + label + piece.close
    const href = piece.href ? absoluteHref(piece.href) : ''
    html += textToHtml(before) + (href ? '<a href="' + escapeHtml(href) + '">' + textToHtml(label) + '</a>' : textToHtml(label))
    pos = spanTo
    changed = true

    if (coversText) {
      deleteFrom = Math.min(deleteFrom, piece.from)
      deleteTo = Math.max(deleteTo, piece.to)
    }
  }

  const rest = doc.sliceString(pos, to)
  return { text: text + rest, html: html + textToHtml(rest), changed, deleteFrom, deleteTo }
}

function copyWithLinks(event, view) {
  if (!syntaxHidden() || !event.clipboardData) return false
  const { state } = view
  const ranges = state.selection.ranges.filter(range => !range.empty)
  if (!ranges.length) return false

  // The browser's selection must be ours, as the editor's own copy asks
  const domSelection = view.root.getSelection ? view.root.getSelection() : document.getSelection()
  if (!domSelection || !domSelection.anchorNode || !view.contentDOM.contains(domSelection.anchorNode)) return false

  const copies = ranges.map(range => copyRange(state, range.from, range.to))
  if (!copies.some(copy => copy.changed)) return false

  const separator = state.lineBreak
  event.clipboardData.clearData()
  event.clipboardData.setData('text/plain', copies.map(copy => copy.text).join(separator))
  event.clipboardData.setData('text/html', copies.map(copy => copy.html).join('<br>'))

  if (event.type === 'cut' && !state.readOnly) {
    // Two ranges widened to the same link delete it once
    const changes = []
    copies.map(copy => ({ from: copy.deleteFrom, to: copy.deleteTo }))
      .sort((a, b) => a.from - b.from)
      .forEach(change => {
        const last = changes[changes.length - 1]
        if (last && change.from <= last.to) last.to = Math.max(last.to, change.to)
        else changes.push(change)
      })
    view.dispatch({
      changes,
      scrollIntoView: true,
      userEvent: 'delete.cut'
    })
  }
  event.preventDefault()
  return true
}

export const copyKeepsLinks = EditorView.domEventHandlers({
  copy: copyWithLinks,
  cut: copyWithLinks
})
