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
//
// Rules shared with the parsers: a list starts at a, A, i or I only (a line
// starting "M. Dupont" or "c. 1900" stays a paragraph), the first item
// decides the style ("i." starts a roman list but is the letter after "h."
// in a lettered one), and an item that starts a list has text after its
// marker.

import { syntaxTree } from '@codemirror/language'
import { EditorSelection } from '@codemirror/state'

const MARKER_RE = /^([a-zA-Z]|[ivxlcdm]{2,8}|[IVXLCDM]{2,8})([.)])(?=[ \t]|$)/
const ROMAN_RE = /^(?=[ivxlcdm]+$)m{0,3}(?:cm|cd|d?c{0,3})(?:xc|xl|l?x{0,3})(?:ix|iv|v?i{0,3})$/i

// Any list marker at the start of a line, for the regular expressions of
// live-preview.js and list-move.js
export const LETTERED_MARKER_SOURCE = '[a-zA-Z][.)]|[ivxlcdm]{2,8}[.)]|[IVXLCDM]{2,8}[.)]'

function markerAt(text, pos) {
  const m = MARKER_RE.exec(text.slice(pos))
  return m ? { letters: m[1], delim: m[2], size: m[0].length } : null
}

const isStart = letters => /^[aAiI]$/.test(letters)

// The value a LetteredList block carries: its style and its delimiter, which
// the next items must share
const STYLES = ['lower-alpha', 'upper-alpha', 'lower-roman', 'upper-roman']
const styleOfStart = letters => ({ a: 0, A: 1, i: 2, I: 3 })[letters]
const encodeList = (style, delim) => style * 2 + (delim === ')' ? 1 : 0)

// The end of the last blank line each parse went through, for the rule that
// "i." after a blank line starts a roman list rather than continuing a
// lettered one (the parsers' rule too: the 9th item of a lettered list is
// rarely the first one after a gap, and "Roman numeral list" of the menu
// must not turn into "j." under a lettered list)
const lastBlankLineEnd = new WeakMap()

function continuesList(marker, value) {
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
    // a line set in deeper than the list (its items' content or a nested
    // list), or the next item, in the same style with the same delimiter
    composite(cx, line, value) {
      if (line.pos === line.text.length) {
        lastBlankLineEnd.set(cx, cx.lineStart + line.text.length)
        return true
      }
      if (line.indent > line.baseIndent) return true
      if (line.indent >= line.baseIndent + 4) return false
      const marker = markerAt(line.text, line.pos)
      if (!marker || !continuesList(marker, value)) return false
      const afterBlank = lastBlankLineEnd.get(cx) === cx.lineStart - 1
      return !(afterBlank && STYLES[value >> 1].endsWith('alpha') && /^[iI]$/.test(marker.letters))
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
      if (!continuing) {
        if (!isStart(marker.letters)) return false
        if (line.skipSpace(line.pos + marker.size) === line.text.length) return false
        cx.startComposite('LetteredList', line.basePos, encodeList(styleOfStart(marker.letters), marker.delim))
      }
      const newBase = getListIndent(line, line.pos + marker.size)
      cx.startComposite('ListItem', line.basePos, newBase - line.baseIndent)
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
        if (cx.parentType(depth).name === 'LetteredList') return true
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
export function formatListMarker(type, value, delim) {
  if (type === 'number') return value + '.'
  if (type === 'bullet') return '-'
  const upper = type.startsWith('upper')
  let letters = type.endsWith('alpha')
    ? String.fromCharCode(97 + Math.min(Math.max(value, 1), 26) - 1)
    : toRoman(Math.max(value, 1))
  if (upper) letters = letters.toUpperCase()
  return letters + (delim || '.')
}

// The list item a line opens, read from the syntax tree (so a line of a code
// block, or "M. Dupont" in a paragraph, is never one): its type, its value,
// its marker and where its text starts. Null when the line opens none.
export function listItemOfLine(state, line) {
  const indent = /^[ \t]*/.exec(line.text)[0]
  const mark = syntaxTree(state).resolveInner(line.from + indent.length, 1)
  if (mark.name !== 'ListMark' || mark.from !== line.from + indent.length) return null
  const list = mark.parent && mark.parent.parent
  if (!list) return null
  const markerText = state.doc.sliceString(mark.from, mark.to)
  const textFrom = line.from + indent.length + (/^\S+[ \t]*/.exec(line.text.slice(indent.length)) || [''])[0].length
  const base = { indent, markerText, markFrom: mark.from, markTo: mark.to, textFrom, list, node: mark.parent }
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
  const value = type === 'alpha'
    ? letters.toLowerCase().charCodeAt(0) - 96
    : (ROMAN_RE.test(letters) ? romanValue(letters) : 1)
  return { ...base, type: (upper ? 'upper-' : 'lower-') + type, value, delim: markerText.slice(-1) }
}

const isLettered = item => !!item && /alpha|roman/.test(item.type)

// --- Enter ---------------------------------------------------------------

// The items after this one in its list (same level, nested lists untouched)
// take the values from `value` on, as CodeMirror renumbers a numbered list on
// Enter: only while they follow on from it (e. f. g. after d.), so a list
// someone numbered on purpose ("a. b. e.") keeps its gap. An alpha list stops
// at z, where formatListMarker() has no next letter. (#1875)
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
      changes.push({ from: mark.from, to: mark.to, insert: formatListMarker(next.type, value, next.delim) })
    }
    prev = next.value
    value++
  }
}

// Enter in a lettered or roman item: the next line starts with the next
// letter or numeral; on an item with no text the marker goes and the list
// ends. The items below follow: one letter on when an item is added, one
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

  if (state.doc.sliceString(item.textFrom, line.to).trim() === '') {
    const changes = [{ from: line.from, to: line.to, insert: '' }]
    renumberFollowing(state, item, item.value, changes)
    view.dispatch({
      changes,
      selection: { anchor: line.from },
      userEvent: 'delete',
      scrollIntoView: true
    })
    return true
  }

  const spacing = /[ \t]*$/.exec(state.doc.sliceString(item.markTo, item.textFrom))[0] || ' '
  const insert = state.lineBreak + item.indent + formatListMarker(item.type, item.value + 1, item.delim) + spacing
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

// The item a line at this indent would follow: the nearest item above set in
// exactly as far, unless something less indented comes first
function previousSibling(state, lineNumber, columns) {
  for (let n = lineNumber - 1; n >= 1; n--) {
    const line = state.doc.line(n)
    if (!line.text.trim()) continue
    const lineColumns = indentColumns(/^[ \t]*/.exec(line.text)[0])
    if (lineColumns < columns) return null
    if (lineColumns === columns) return listItemOfLine(state, line)
  }
  return null
}

// What a nested list starts with, one level down: a. then i. then 1., as Word
function nestedStart(item) {
  const upper = item.type.startsWith('upper')
  if (item.type.endsWith('alpha')) return (upper ? 'I' : 'i') + item.delim
  return '1.'
}

// Tab nests a lettered or roman item one level down, Shift+Tab brings it one
// level up, each with the marker that fits its new place: the one after the
// item it joins, or the first of a new list. Returns false when no line of
// the selection is such an item, for the numbered lists' own Tab.
export function indentLetteredItems(view, outdent) {
  const { state } = view
  if (state.readOnly) return false
  const changes = []
  const fromLine = state.doc.lineAt(state.selection.main.from).number
  const toLine = state.doc.lineAt(state.selection.main.to).number
  for (let n = fromLine; n <= toLine; n++) {
    const line = state.doc.line(n)
    const item = listItemOfLine(state, line)
    if (!isLettered(item)) continue
    let newIndent
    if (outdent) {
      if (!item.indent) continue
      newIndent = item.indent.replace(/^(?: {1,4}|\t)/, '')
    } else {
      newIndent = '    ' + item.indent
    }
    const sibling = previousSibling(state, n, indentColumns(newIndent))
    let marker
    if (sibling && sibling.markFrom < line.from) {
      marker = formatListMarker(sibling.type, sibling.value + 1, sibling.delim)
    } else if (outdent) {
      marker = isStartMarker(item.markerText) ? item.markerText
        : formatListMarker(item.type, 1, item.delim)
    } else {
      marker = nestedStart(item)
    }
    changes.push({ from: line.from, to: item.markTo, insert: newIndent + marker })
  }
  if (!changes.length) return false
  view.dispatch(state.update({ changes, userEvent: outdent ? 'delete.dedent' : 'input.indent', scrollIntoView: true }))
  return true
}

const isStartMarker = text => isStart(text.slice(0, -1))
