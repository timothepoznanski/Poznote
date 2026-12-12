// Block references in the Live preview and Rich text views (discussion 1853).
//
// " ^id" at the end of a paragraph or list item line, or "^id" alone on a
// line under a table, a code block, a quote or a list, names that block, so
// another note can embed it (![[Title#^id]], js/note-embed.js). The preview,
// a share and an export do not show the marker (js/markdown-parser.js). Here
// it stays in sight, in grey: it is text of the note, and hiding it
// would let it be deleted, or typed after, without anyone knowing that other
// notes show this passage.
//
// Same reading as _MD_BLOCK_ID_LINE and _MD_BLOCK_ID_END of the parser: an id
// has letters, digits and dashes, at least one letter, not on a heading nor a
// table row, never in code.

import { ViewPlugin, Decoration } from '@codemirror/view'
import { syntaxTree } from '@codemirror/language'
import { RangeSetBuilder } from '@codemirror/state'

const BLOCK_ID_LINE = /^[ \t]{0,3}(\^[A-Za-z0-9-]{1,64})[ \t]*$/
const BLOCK_ID_END = /\S[ \t]+(\^[A-Za-z0-9-]{1,64})[ \t]*$/
const HEADING_LINE = /^ {0,3}#{1,6}(?:[ \t]|$)/
const TABLE_LINE = /^[ \t]*\|/
const CODE_NODES = new Set(['FencedCode', 'CodeBlock', 'InlineCode', 'CodeText', 'CodeMark', 'HTMLBlock'])

function label() {
  const translate = typeof window !== 'undefined' && typeof window.t === 'function' ? window.t : null
  return translate
    ? translate('note_embed.block_reference_hint', null, 'Block reference: other notes can embed this passage')
    : 'Block reference: other notes can embed this passage'
}

function inCode(tree, pos) {
  for (let node = tree.resolveInner(pos, 1); node; node = node.parent) {
    if (CODE_NODES.has(node.name)) return true
  }
  return false
}

// Where the "^id" of a line is, or null
export function blockIdRangeOfLine(text) {
  let match = BLOCK_ID_LINE.exec(text)
  if (!match) {
    if (HEADING_LINE.test(text) || TABLE_LINE.test(text)) return null
    match = BLOCK_ID_END.exec(text)
  }
  if (!match || !/[A-Za-z]/.test(match[1])) return null
  const from = match.index + match[0].lastIndexOf(match[1])
  return { from, to: from + match[1].length }
}

function build(view) {
  const builder = new RangeSetBuilder()
  const tree = syntaxTree(view.state)
  const mark = Decoration.mark({ class: 'cm-live-block-id', attributes: { title: label() } })
  for (const { from, to } of view.visibleRanges) {
    let pos = from
    while (pos <= to) {
      const line = view.state.doc.lineAt(pos)
      if (line.text.indexOf('^') !== -1) {
        const range = blockIdRangeOfLine(line.text)
        if (range && !inCode(tree, line.from + range.from)) {
          builder.add(line.from + range.from, line.from + range.to, mark)
        }
      }
      pos = line.to + 1
    }
  }
  return builder.finish()
}

export const blockReferenceMarks = ViewPlugin.fromClass(class {
  constructor(view) {
    this.decorations = build(view)
  }

  update(update) {
    if (update.docChanged || update.viewportChanged
      || syntaxTree(update.startState) !== syntaxTree(update.state)) {
      this.decorations = build(update.view)
    }
  }
}, {
  decorations: (plugin) => plugin.decorations
})
