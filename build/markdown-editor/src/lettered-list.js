// Lists numbered with letters or roman numerals in a Markdown note: "a."
// "b." or "a)" "b)", "A." "B.", "i." "ii.", "I." "II." (the syntax of
// Pandoc). The preview, the share and the exports draw them through the
// Markdown parsers (_mdListMarkerType() of js/markdown-parser.js,
// markdownListMarkerType() of markdown_parser.php); this module teaches the
// same rules to the editor:
// - a "LetteredList" block for the grammar, holding ordinary ListItem and
//   ListMark nodes, so the views decorate it as they do a numbered list;
// - Enter continues it with the next letter or numeral, and leaves it on an
//   empty item;
// - Tab and Shift+Tab nest an item and change its marker, since "b."
//   indented under "a." cannot start a list of its own.
// It reads the dotted numbers Tab writes in a numbered list ("1.1." under
// "1.") as such a list too, which the parsers always did (discussion #1903).
//
// Rules shared with the parsers: a list starts at a, A, i or I only (a line
// starting "M. Dupont" or "c. 1900" stays a paragraph), the first item
// decides the style ("i." starts a roman list but is the letter after "h."
// in a lettered one), and "a." with nothing after it, not even a space, starts
// none.

import { syntaxTree } from '@codemirror/language'
import { EditorSelection } from '@codemirror/state'

const MARKER_RE = /^([a-zA-Z]|[ivxlcdm]{2,8}|[IVXLCDM]{2,8})([.)])(?=[ \t]|$)/
const ROMAN_RE = /^(?=[ivxlcdm]+$)m{0,3}(?:cm|cd|d?c{0,3})(?:xc|xl|l?x{0,3})(?:ix|iv|v?i{0,3})$/i

// Any list marker at the start of a line, for the regular expressions of
// live-preview.js and list-move.js, beyond bullets and plain numbers
export const LETTERED_MARKER_SOURCE = '\\d{1,9}(?:\\.\\d{1,9})+\\.|[a-zA-Z][.)]|[ivxlcdm]{2,8}[.)]|[IVXLCDM]{2,8}[.)]'

const DOTTED_RE = /^(\d{1,9}(?:\.\d{1,9})+)(\.)(?=[ \t]|$)/

function markerAt(text, pos) {
  const m = MARKER_RE.exec(text.slice(pos)) || DOTTED_RE.exec(text.slice(pos))
  return m ? { letters: m[1], delim: m[2], size: m[0].length } : null
}

const isDotted = letters => /^\d/.test(letters)
const isStart = letters => /^[aAiI]$/.test(letters) || isDotted(letters)

// The value a LetteredList block carries: its style and its delimiter, which
// the next items must share
const STYLES = ['lower-alpha', 'upper-alpha', 'lower-roman', 'upper-roman']
const styleOfStart = letters => ({ a: 0, A: 1, i: 2, I: 3 })[letters]
const DOTTED_LIST = STYLES.length * 2
const encodeList = (style, delim) => style * 2 + (delim === ')' ? 1 : 0)

// The end of the last blank line each parse went through, for the rule that
// "i." after a blank line starts a roman list rather than continuing a
// lettered one (the parsers' rule too: the 9th item of a lettered list is
// rarely the first one after a gap, and "Roman numeral list" of the menu
// must not turn into "j." under a lettered list)
const lastBlankLineEnd = new WeakMap()

function continuesList(marker, value) {
  if (value === DOTTED_LIST || isDotted(marker.letters)) return value === DOTTED_LIST && isDotted(marker.letters)
  if ((marker.delim === ')' ? 1 : 0) !== value % 2) return false
  const style = STYLES[value >> 1]
  const upper = marker.letters === marker.letters.toUpperCase()
  if (upper !== style.startsWith('upper')) return false
  return style.endsWith('alpha') ? marker.letters.length === 1 : ROMAN_RE.test(marker.letters)
}

function getListIndent(line, pos) {
  const indentAfter = line.countIndent(pos, line.pos, line.indent)
  const indented = line.countIndent(line.skipSpace(pos), pos, indentAfter)
  return indented >= indentAfter + 5 ? indentAfter + 1 : indented
}

export const letteredListSyntax = {
  defineNodes: [{
    name: 'LetteredList',
    block: true,
    // Whether the list goes on at this line: a blank line (the item decides),
    // a line set in as far as what its current item holds (the rule of the
    // grammar's own lists: a list of another kind next to a nested "1.1."
    // ends it), or the next item, in the same style with the same delimiter
    composite(cx, line, value) {
      if (line.pos === line.text.length) {
        lastBlankLineEnd.set(cx, cx.lineStart + line.text.length)
        return true
      }
      if (line.depth + 1 < cx.stack.length && line.indent >= cx.stack[line.depth + 1].value + line.baseIndent) return true
      if (line.indent >= line.baseIndent + 4) return false
      const marker = markerAt(line.text, line.pos)
      if (!marker || !continuesList(marker, value)) return false
      const afterBlank = lastBlankLineEnd.get(cx) === cx.lineStart - 1
      return !(afterBlank && value !== DOTTED_LIST && STYLES[value >> 1].endsWith('alpha') && /^[iI]$/.test(marker.letters))
    }
  }],
  parseBlock: [{
    name: 'LetteredList',
    before: 'OrderedList',
    parse(cx, line) {
      if (line.indent >= line.baseIndent + 4) return false
      const marker = markerAt(line.text, line.pos)
      if (!marker) return false
      const continuing = cx.parentType().name === 'LetteredList'
      const dotted = isDotted(marker.letters)
      if (!continuing) {
        if (!isStart(marker.letters)) return false
        if (!dotted && line.pos + marker.size === line.text.length) return false
        cx.startComposite('LetteredList', line.basePos, dotted ? DOTTED_LIST : encodeList(styleOfStart(marker.letters), marker.delim))
      }
      const newBase = getListIndent(line, line.pos + marker.size)
      // ("1.1." and "viii." are wider than the four spaces a level is set in
      // by: what is nested under them starts left of their text)
      const nestedFrom = Math.min(newBase, line.countIndent(line.pos) + (dotted ? 2 : 3))
      cx.startComposite('ListItem', line.basePos, nestedFrom - line.baseIndent)
      cx.addElement(cx.elt('ListMark', cx.lineStart + line.pos, cx.lineStart + line.pos + marker.size))
      line.moveBaseColumn(newBase)
      return null
    },
    // "a. text" under a paragraph starts the list, as in the preview, and
    // the next marker of a lettered list ends the paragraph of the item
    // above instead of being read as more of its text
    endLeaf(cx, line) {
      if (line.indent >= line.baseIndent + 4) return false
      const marker = markerAt(line.text, line.pos)
      if (!marker) return false
      if (isStart(marker.letters) && line.skipSpace(line.pos + marker.size) < line.text.length) return true
      for (let depth = cx.depth - 1; depth >= 0; depth--) {
        const name = cx.parentType(depth).name
        if (name === 'LetteredList') return true
        // (an empty item right under the text of an item is one, as "-" is)
        if ((name === 'OrderedList' || name === 'BulletList') && (isDotted(marker.letters) ||
          (isStart(marker.letters) && line.pos + marker.size < line.text.length))) return true
      }
      return false
    }
  }]
}

// --- Markers -----------------------------------------------------------

function romanValue(letters) {
  const values = { i: 1, v: 5, x: 10, l: 50, c: 100, d: 500, m: 1000 }
  const chars = letters.toLowerCase()
  let total = 0
  for (let i = 0; i < chars.length; i++) {
    const value = values[chars[i]]
    const next = values[chars[i + 1]] || 0
    total += value < next ? -value : value
  }
  return total
}

function toRoman(value) {
  const table = [[1000, 'm'], [900, 'cm'], [500, 'd'], [400, 'cd'], [100, 'c'], [90, 'xc'],
    [50, 'l'], [40, 'xl'], [10, 'x'], [9, 'ix'], [5, 'v'], [4, 'iv'], [1, 'i']]
  let out = ''
  for (const [amount, letters] of table) {
    while (value >= amount) { out += letters; value -= amount }
  }
  return out
}

// The marker of item number `value` (1-based) of a list of this type
// (`prefix`: what comes before the last number of a dotted one, "2.1.")
export function formatListMarker(type, value, delim, prefix = '') {
  if (type === 'number') return value + (delim || '.')
  if (type === 'dotted') return prefix + value + '.'
  if (type === 'bullet') return '-'
  const upper = type.startsWith('upper')
  let letters = type.endsWith('alpha')
    ? String.fromCharCode(97 + Math.min(Math.max(value, 1), 26) - 1)
    : toRoman(Math.max(value, 1))
  if (upper) letters = letters.toUpperCase()
  return letters + (delim || '.')
}

const QUOTE_PREFIX_RE = /^(?: {0,3}>[ \t]?)+/

// The "> " a line of a quote starts with, '' elsewhere
export function quotePrefix(text) {
  const m = QUOTE_PREFIX_RE.exec(text)
  return m ? m[0] : ''
}

// The list item of a ListItem node: its type, its value, its marker, where
// its text starts, and what its line starts with (`quote`, then `indent`). Null for a marker that says nothing (none).
export function listItemOfNode(state, node) {
  const mark = node.getChild('ListMark')
  const list = node.parent
  if (!mark || !list) return null
  const line = state.doc.lineAt(mark.from)
  const markerText = state.doc.sliceString(mark.from, mark.to)
  const textFrom = mark.to + /^[ \t]*/.exec(line.text.slice(mark.to - line.from))[0].length
  const lead = line.text.slice(0, mark.from - line.from)
  const quote = quotePrefix(lead)
  const indent = /[ \t]*$/.exec(lead.slice(quote.length))[0]
  const base = { quote, indent, markerText, markFrom: mark.from, markTo: mark.to, textFrom, list, node }
  if (list.name === 'BulletList') return { ...base, type: 'bullet', value: 1, delim: '' }
  if (list.name === 'OrderedList') {
    const m = /^(\d+)([.)])/.exec(markerText)
    return m ? { ...base, type: 'number', value: parseInt(m[1], 10), delim: m[2] } : null
  }
  if (list.name !== 'LetteredList') return null
  const first = list.firstChild && list.firstChild.getChild('ListMark')
  const firstLetters = first ? state.doc.sliceString(first.from, first.to).slice(0, -1) : 'a'
  const upper = firstLetters === firstLetters.toUpperCase()
  const type = (/^[aA]$/.test(firstLetters) ? 'alpha' : 'roman')
  const letters = markerText.slice(0, -1)
  if (isDotted(letters)) {
    const last = letters.lastIndexOf('.') + 1
    return { ...base, type: 'dotted', value: parseInt(letters.slice(last), 10), delim: '.', prefix: letters.slice(0, last) }
  }
  const value = type === 'alpha'
    ? letters.toLowerCase().charCodeAt(0) - 96
    : (ROMAN_RE.test(letters) ? romanValue(letters) : 1)
  return { ...base, type: (upper ? 'upper-' : 'lower-') + type, value, delim: markerText.slice(-1) }
}

// The list item a line opens, read from the syntax tree (so a line of a code
// block, or "M. Dupont" in a paragraph, is never one). Null when the line
// opens none.
export function listItemOfLine(state, line) {
  const quote = quotePrefix(line.text)
  const from = line.from + quote.length + /^[ \t]*/.exec(line.text.slice(quote.length))[0].length
  const mark = syntaxTree(state).resolveInner(from, 1)
  if (mark.name !== 'ListMark' || mark.from !== from || !mark.parent) return null
  return listItemOfNode(state, mark.parent)
}

const isLettered = item => !!item && /alpha|roman|dotted/.test(item.type)

// --- Enter ---------------------------------------------------------------

// The items after this one in its list (same level, nested lists untouched)
// take the values from `value` on, as CodeMirror renumbers a numbered list on
// Enter: only while they follow on from it (e. f. g. after d.), so a list
// someone numbered on purpose ("a. b. e.") keeps its gap. An alpha list stops
// at z, where formatListMarker() has no next letter. (#1875) The "2.1." nested
// in an item that was number 2 follow it.
function renumberFollowing(state, item, value, changes) {
  let prev = item.value
  for (let node = item.node && item.node.nextSibling; node; node = node.nextSibling) {
    if (node.name !== 'ListItem') continue
    const mark = node.getChild('ListMark')
    if (!mark) return
    const next = listItemOfLine(state, state.doc.lineAt(mark.from))
    if (!next || next.markFrom !== mark.from || next.type !== item.type || next.value !== prev + 1) return
    if (value < 1 || (next.type.endsWith('alpha') && value > 26)) return
    if (value !== next.value) {
      changes.push({ from: mark.from, to: mark.to, insert: formatListMarker(next.type, value, next.delim, next.prefix) })
      if (next.type === 'number' || next.type === 'dotted') {
        relabelNested(state, next.node, (next.prefix || '') + next.value + '.', (next.prefix || '') + value + '.', changes)
      }
    }
    prev = next.value
    value++
  }
}

// The dotted numbers nested in an item, at any depth, that start with its
// number (`from`, "2.") start with its new one (`to`, "3.")
function relabelNested(state, itemNode, from, to, changes) {
  for (const list of itemNode.getChildren('LetteredList')) {
    for (const node of list.getChildren('ListItem')) {
      const nested = listItemOfNode(state, node)
      if (!nested || nested.type !== 'dotted' || !nested.markerText.startsWith(from)) continue
      changes.push({ from: nested.markFrom, to: nested.markFrom + from.length, insert: to })
      relabelNested(state, node, from, to, changes)
    }
  }
}

// Enter in a lettered or roman item: the next line starts with the next
// letter or numeral; an item with no text goes one level up, or, when it is
// not nested, loses its marker and the list ends. The items below follow: one letter on when an item is added, one
// letter back when an empty one goes. Numbered and bulleted lists keep the
// editor's own Enter.
export function continueLetteredList(view) {
  const { state } = view
  if (state.readOnly) return false
  const main = state.selection.main
  const line = state.doc.lineAt(main.head)
  if (state.doc.lineAt(main.anchor).number !== line.number) return false
  const item = listItemOfLine(state, line)
  if (!isLettered(item) || main.from < item.textFrom) return false

  const text = state.doc.sliceString(item.textFrom, line.to)
  const box = /^\[[ xX]\](?:[ \t]+|$)/.exec(text)
  if (text.slice(box ? box[0].length : 0).trim() === '') {
    if (liftEmptyItem(view, line)) return true
    const changes = [{ from: line.from + item.quote.length, to: line.to, insert: '' }]
    renumberFollowing(state, item, item.value, changes)
    view.dispatch({
      changes,
      selection: { anchor: line.from + item.quote.length },
      userEvent: 'delete',
      scrollIntoView: true
    })
    return true
  }

  const spacing = /[ \t]*$/.exec(state.doc.sliceString(item.markTo, item.textFrom))[0] || ' '
  const insert = state.lineBreak + item.quote + item.indent + formatListMarker(item.type, item.value + 1, item.delim, item.prefix) + spacing +
    (box && main.from >= item.textFrom + box[0].length ? '[ ] ' : '')
  const changes = [{ from: main.from, to: main.to, insert }]
  renumberFollowing(state, item, item.value + 2, changes)
  view.dispatch(state.update({
    changes,
    selection: EditorSelection.cursor(main.from + insert.length),
    userEvent: 'input',
    scrollIntoView: true
  }))
  return true
}

// --- Tab / Shift+Tab -------------------------------------------------------

function indentColumns(text) {
  let columns = 0
  for (const ch of text) columns += ch === '\t' ? 4 - (columns % 4) : 1
  return columns
}

const quoteDepth = quote => quote.split('>').length - 1

// The lines of an item after its first one (its nested lists, more text of
// it) set in by `columns` more, or less
export function shiftNestedLines(state, item, columns) {
  const changes = []
  const first = state.doc.lineAt(item.markFrom).number
  const last = state.doc.lineAt(item.node.to).number
  for (let n = first + 1; n <= last; n++) {
    const line = state.doc.line(n)
    const quote = quotePrefix(line.text)
    const text = line.text.slice(quote.length)
    const indent = /^[ \t]*/.exec(text)[0]
    if (!text.trim() || indentColumns(indent) <= indentColumns(item.indent)) continue
    const from = line.from + quote.length
    changes.push({ from, to: from + indent.length, insert: ' '.repeat(Math.max(0, indentColumns(indent) + columns)) })
  }
  return changes
}

// What was nested in an item whose marker goes: set out to the item's own
// place, or it would be left hanging under nothing, which Markdown reads as
// code. "2.1." is then "1." of a list of its own (`renamed`).
export function liftNestedLines(state, item, renamed = true) {
  let least = Infinity
  const first = state.doc.lineAt(item.markFrom).number
  const last = state.doc.lineAt(item.node.to).number
  for (let n = first + 1; n <= last; n++) {
    const text = state.doc.line(n).text.slice(quotePrefix(state.doc.line(n).text).length)
    if (text.trim()) least = Math.min(least, indentColumns(/^[ \t]*/.exec(text)[0]))
  }
  const out = least - indentColumns(item.indent)
  if (!Number.isFinite(least) || out <= 0) return []
  const changes = shiftNestedLines(state, item, -out)
  if (!renamed) return changes
  let number = 1
  for (const list of item.node.getChildren('LetteredList')) {
    for (const node of list.getChildren('ListItem')) {
      const nested = listItemOfNode(state, node)
      if (nested && nested.type === 'dotted') changes.push({ from: nested.markFrom, to: nested.markTo, insert: number++ + '.' })
    }
  }
  return changes
}

// The item a line at this indent would follow: the nearest item above set in
// exactly as far, unless something less indented comes first
function previousSibling(state, lineNumber, columns) {
  const depth = quoteDepth(quotePrefix(state.doc.line(lineNumber).text))
  for (let n = lineNumber - 1; n >= 1; n--) {
    const line = state.doc.line(n)
    const quote = quotePrefix(line.text)
    if (!line.text.trim()) {
      if (depth) return null
      continue
    }
    if (quoteDepth(quote) !== depth) return null
    const text = line.text.slice(quote.length)
    if (!text.trim()) continue
    const lineColumns = indentColumns(/^[ \t]*/.exec(text)[0])
    if (lineColumns < columns) return null
    if (lineColumns === columns) return listItemOfLine(state, line)
  }
  return null
}

// The columns between an item's marker and what is nested in it: a level is
// set in by four spaces, or by more under a marker wider than that
const nestingWidth = item => item.type === 'dotted' ? 4 : Math.max(4, item.textFrom - item.markFrom)

// What a list nested in `parent` starts with: "1.1." under "1.", as the
// preview numbers it, and a. then i. then 1., as Word, for letters
function nestedStart(item, parent) {
  if (/alpha|roman/.test(item.type)) {
    const upper = item.type.startsWith('upper')
    if (item.type.endsWith('alpha')) return (upper ? 'I' : 'i') + item.delim
    return '1.'
  }
  return parent.type === 'number' || parent.type === 'dotted' ? (parent.prefix || '') + parent.value + '.1.' : '1.'
}

// Enter on an empty nested item: it goes one level up, as the next item of
// the list it was nested in (as Trilium, Word...), the items under it staying
// where they are, nested in it from then on. False when it is not nested.
export function liftEmptyItem(view, line) {
  const { state } = view
  const item = listItemOfLine(state, line)
  const holder = item && item.list.parent
  const parent = holder && holder.name === 'ListItem' ? listItemOfNode(state, holder) : null
  if (!parent || indentColumns(parent.indent) >= indentColumns(item.indent)) return false
  const marker = parent.type === 'bullet' ? parent.markerText
    : parent.type === 'number' ? parent.value + 1 + parent.delim
      : formatListMarker(parent.type, parent.value + 1, parent.delim, parent.prefix)
  const spacing = /[ \t]*$/.exec(state.doc.sliceString(parent.markTo, parent.textFrom))[0] || ' '
  const insert = parent.indent + marker + spacing + (holder.getChild('Task') ? '[ ] ' : '')
  const from = line.from + item.quote.length
  const changes = [
    { from, to: line.to, insert },
    ...shiftNestedLines(state, item, indentColumns(parent.indent) - indentColumns(item.indent))
  ]
  if (parent.type !== 'bullet') renumberFollowing(state, parent, parent.value + 2, changes)
  view.dispatch({
    changes,
    selection: { anchor: from + insert.length },
    userEvent: 'delete.dedent',
    scrollIntoView: true
  })
  return true
}

// Tab nests a numbered, lettered or roman item one level down, Shift+Tab brings
// it one level up, what is nested in it going along, each with the marker
// that fits its new place: the one after the item it joins, or the first of a
// new list. An item with none above it at its level stays where it is: set in
// further, Markdown would read it as code. list-numbers.js then renumbers the
// lists touched. With `live` (the live views), any item, bullets included.
// Returns false when no line of the selection is such an item, for the
// editor's own Tab.
export function indentLetteredItems(view, outdent, live = false) {
  const { state } = view
  if (state.readOnly) return false
  const changes = []
  let handled = false
  const fromLine = state.doc.lineAt(state.selection.main.from).number
  const toLine = state.doc.lineAt(state.selection.main.to).number
  for (let n = fromLine; n <= toLine; n++) {
    const line = state.doc.line(n)
    const item = listItemOfLine(state, line)
    if (!item || (item.type === 'bullet' && !live)) continue
    const above = previousSibling(state, n, indentColumns(item.indent))
    let newIndent
    if (outdent) {
      handled = true
      if (!item.indent) continue
      const parent = item.list.parent && item.list.parent.name === 'ListItem' ? listItemOfNode(state, item.list.parent) : null
      newIndent = parent && indentColumns(parent.indent) < indentColumns(item.indent)
        ? parent.indent
        : item.indent.replace(/^(?: {1,4}|\t)/, '')
    } else {
      if (!above) {
        if (!handled) return true
        continue
      }
      handled = true
      newIndent = item.indent + ' '.repeat(nestingWidth(above))
    }
    const sibling = previousSibling(state, n, indentColumns(newIndent))
    let marker
    if (item.type === 'bullet') {
      marker = item.markerText
    } else if (sibling && sibling.markFrom < line.from && (sibling.type !== 'bullet' || /alpha|roman/.test(item.type))) {
      marker = formatListMarker(sibling.type, sibling.value + 1, sibling.delim, sibling.prefix)
    } else if (outdent) {
      marker = item.type === 'number' || item.type === 'dotted' ? '1.'
        : isStartMarker(item.markerText) ? item.markerText
          : formatListMarker(item.type, 1, item.delim)
    } else {
      marker = nestedStart(item, above)
    }
    changes.push({ from: line.from + item.quote.length, to: item.markTo, insert: newIndent + marker })
    // What is nested in the item, or more text of it, moves as far
    changes.push(...shiftNestedLines(state, item, indentColumns(newIndent) - indentColumns(item.indent)))
    const last = state.doc.lineAt(item.node.to).number
    n = Math.max(n, last)
  }
  if (!changes.length) return handled
  view.dispatch(state.update({ changes, userEvent: outdent ? 'delete.dedent' : 'input.indent', scrollIntoView: true }))
  return true
}

const isStartMarker = text => isStart(text.slice(0, -1))
