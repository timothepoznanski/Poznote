// Live preview and Rich text: the numbers (and letters) of a list follow one
// another after every change of its items (discussion #1903). The editor shows
// the number written in the source, where the preview only reads the first
// one of a list: an item taken out, moved or pasted left "1. 3. 4." or a list
// starting at 2, and nothing ever put it right again.
//
// Done in the change itself (one Ctrl+Z), and only for the lists it touches,
// when it adds, removes or moves lines or items; typing in an item changes
// nothing. The source view, where the numbers are typed by hand, keeps them,
// except for Tab and Shift+Tab (dispatchWithListNumbers()).
//
// What a list starts at:
// - the number of its first item, so that a list started at 12 stays there
//   (#1831), also when that first item is deleted;
// - 1 when it is the second half of a list just cut in two, by a paragraph
//   typed or moved between two items as well, or when Alt+Arrow moved an item
//   away from its list, one empty line being enough;
// - the next number when only bullets lie in between ("1. 2. - 3."): the
//   preview draws them as a list inside item 2 and goes on counting.

import { ensureSyntaxTree, syntaxTree } from '@codemirror/language'
import { Annotation, EditorState } from '@codemirror/state'
import { formatListMarker, listItemOfNode, quotePrefix } from './lettered-list.js'

const LIST_NAMES = ['BulletList', 'OrderedList', 'LetteredList']
const ITEM_LINE_RE = /^[ \t>]*(?:[-*+]|\d{1,9}[.)]|\d{1,9}(?:\.\d{1,9})+\.|[a-zA-Z][.)]|[ivxlcdm]{2,8}[.)]|[IVXLCDM]{2,8}[.)])(?:[ \t]+|$)/
// Lists below the change are read this far (the grammar parses the rest later)
const PARSE_AHEAD = 20000

// Set by Alt+ArrowUp / Alt+ArrowDown (list-move.js), which only change the
// order of the lines: `rowOf` gives the new number of a line, `emptied` the
// new numbers of the empty lines the moved ones passed, `tops` the first line
// of each block that passed one.
export const lineMove = Annotation.define()

const isBlank = text => /^[\s>]*$/.test(text)
const markerOf = (type, value, delim, prefix) => type === 'number' ? value + delim : formatListMarker(type, value, delim, prefix)

function treeOf(state, upTo) {
  return ensureSyntaxTree(state, Math.min(state.doc.length, upTo + PARSE_AHEAD), 100) || syntaxTree(state)
}

function changedRanges(changes) {
  const ranges = []
  changes.iterChangedRanges((fromA, toA, fromB, toB) => ranges.push({ fromA, toA, fromB, toB }))
  return ranges
}

// Whether a change adds, removes or moves lines, touches a list marker, or
// writes on an empty line (text there may cut a list in two) or empties one
function changesListItems(transaction, ranges) {
  const before = transaction.startState.doc
  const after = transaction.newDoc
  if (before.lines !== after.lines || transaction.isUserEvent('move')) return true
  const touchesMarker = (doc, from, to) => {
    for (let line = doc.lineAt(from); ; line = doc.line(line.number + 1)) {
      const marker = ITEM_LINE_RE.exec(line.text)
      if (marker && from < line.from + marker[0].length && to >= line.from) return true
      if (line.to >= to || line.number === doc.lines) return false
    }
  }
  const blankAt = (doc, pos) => isBlank(doc.lineAt(pos).text)
  return ranges.some(range => blankAt(before, range.fromA) !== blankAt(after, range.fromB) ||
    touchesMarker(before, range.fromA, range.toA) || touchesMarker(after, range.fromB, range.toB))
}

// The lists holding the lines of a range, and the lists they are in
function collectLists(state, tree, from, to, lists) {
  const first = state.doc.lineAt(from)
  const last = state.doc.lineAt(to)
  tree.iterate({
    from: first.from,
    to: last.to,
    enter(node) {
      if (LIST_NAMES.includes(node.name)) lists.set(node.from + ':' + node.name, node.node)
    }
  })
}

// The items of a list, in runs: a list the grammar reads as one is two for
// the preview when an empty line and "1." (or "a.", "i.") stand in between
// (_mdParseNestedList() of js/markdown-parser.js has the rule)
// Two lists that were apart before the change (`kept`) and still have empty
// lines in between stay two, also when the "1." the second one started with was
// taken away: read by its next item, "2.", it carried on the first (#1903).
// A line of text at the margin ends a list for the preview, where the grammar
// reads it as more text of the item above: what follows is a list of its own
// (`cut`). `move`: the lineMove of the change, if it is one.
function listRuns(state, list, kept, move) {
  const runs = []
  let previous = null
  for (let node = list.firstChild; node; node = node.nextSibling) {
    if (node.name !== 'ListItem') continue
    const item = listItemOfNode(state, node)
    if (!item) continue
    item.line = state.doc.lineAt(item.markFrom)
    let blanks = 0
    while (item.line.number - blanks > 1 && isBlank(state.doc.line(item.line.number - blanks - 1).text)) blanks++
    const run = runs[runs.length - 1]
    const before = kept && kept.get(item.markFrom)
    const beforeAbove = kept && previous && kept.get(previous.markFrom)
    item.apart = (!!before && !!beforeAbove && before.run !== beforeAbove.run) ||
      (!!move && blanks > 0 && (move.tops.includes(item.line.number) ||
        move.emptied.some(row => row < item.line.number && row >= item.line.number - blanks)))
    item.cut = !!previous && textAtMargin(state.doc, previous.line.number + 1, item.line.number - blanks, previous)
    const restarts = previous && item.type !== 'bullet' && item.type !== 'dotted' && (item.value === 1 || item.apart) && blanks > 0 &&
      item.markFrom === item.line.from &&
      (blanks > 1 || (item.type === 'number' ? previous.value > 1 : run.length > 1))
    // (one empty line only: the preview needs a number past 1 above it)
    item.close = !item.cut && blanks === 1 && item.type === 'number'
    if (!run || item.cut || restarts) runs.push([item])
    else run.push(item)
    previous = item
  }
  return runs
}

// Whether one of these lines is text no more set in than the marker of `item`
function textAtMargin(doc, from, before, item) {
  const width = text => /^[ \t]*/.exec(text.slice(quotePrefix(text).length))[0].length
  const margin = width(item.line.text)
  for (let number = from; number < before; number++) {
    const text = doc.line(number).text
    if (!isBlank(text) && !ITEM_LINE_RE.test(text) && width(text) <= margin) return true
  }
  return false
}

// The number the preview counts on from when only bullets, with no empty
// line, lie between a numbered list and this one: null otherwise
function countsOnFrom(state, list, written) {
  const doc = state.doc
  if (list.name !== 'OrderedList' || doc.lineAt(list.from).from !== list.from) return null
  for (let node = list, above = list.prevSibling; above; node = above, above = above.prevSibling) {
    if (!LIST_NAMES.includes(above.name) || doc.lineAt(above.from).from !== above.from) return null
    if (doc.lineAt(above.to).number !== doc.lineAt(node.from).number - 1) return null
    const item = above.lastChild
    if (above.name === 'OrderedList') {
      const last = item && listItemOfNode(state, item)
      return last ? (written.has(last.markFrom) ? written.get(last.markFrom) : last.value) : null
    }
    // (a list of tasks is a list of its own there)
    if (above.getChildren('ListItem').some(child => child.getChild('Task'))) return null
  }
  return null
}

// A wider marker ("9." to "10.") moves the text of its item to the right: the
// lines under it that belong to it (its sub-lists, its own text) follow, or
// Markdown would read them outside the item. The item is read before the
// change (the editor's own Enter may have renumbered it already), its marker
// after it.
function widenItems(startState, state, changes, kept, written) {
  const before = startState.doc
  const doc = state.doc
  const added = []
  for (const [at, { run, index }] of kept) {
    const item = run[index]
    if (item.type !== 'number') continue
    const now = /^\d+/.exec(doc.sliceString(at, at + 10))
    if (!now) continue
    const digits = written.has(at) ? String(written.get(at)).length : now[0].length
    const grown = digits + item.delim.length - item.markerText.length
    if (grown <= 0) continue
    const column = item.textFrom - item.line.from
    const last = before.lineAt(item.node.to).number
    const lines = []
    let least = Infinity
    for (let number = item.line.number + 1; number <= last; number++) {
      const old = before.line(number)
      if (!old.text.trim()) continue
      const line = doc.lineAt(changes.mapPos(old.to, -1))
      const indent = /^ */.exec(line.text)[0].length
      if (line.text !== old.text || indent < column) continue
      least = Math.min(least, indent)
      lines.push(line.from)
    }
    const missing = column + grown - least
    if (missing > 0) for (const from of lines) added.push({ from, insert: ' '.repeat(missing) })
  }
  return added
}

// The items a change left where they were, by their place after it: the list
// (its run) each was in, and its rank there
// (a line move takes lines out and writes them back: they are followed too)
function survivors(startState, newDoc, changes, ranges, lists, move) {
  const kept = new Map()
  for (const list of lists.values()) {
    for (const run of listRuns(startState, list)) {
      run.forEach((item, index) => {
        if (!move && ranges.some(range => range.fromA <= item.markFrom && range.toA > item.markTo)) return
        const at = move
          ? newDoc.line(move.rowOf(item.line.number)).from + item.markFrom - item.line.from
          : changes.mapPos(item.markFrom, 1)
        item.keptAt = at
        kept.set(at, { run, index })
      })
    }
  }
  return kept
}

function inCode(tree, pos) {
  for (let node = tree.resolveInner(pos, 1); node; node = node.parent) {
    if (['FencedCode', 'CodeBlock', 'HTMLBlock', 'CommentBlock'].includes(node.name)) return true
  }
  return false
}

// The letters of a list whose first item went ("a." deleted from a. b. c.):
// no list starts at "b.", so the grammar reads what is left as text. The
// first of them becomes the "a." of the list again.
function restartLetters(state, tree, kept) {
  const doc = state.doc
  const changes = []
  let previousLine = -1
  for (const at of [...kept.keys()].sort((a, b) => a - b)) {
    const { run, index } = kept.get(at)
    const item = run[index]
    if (!index || !/alpha|roman/.test(item.type) || at >= doc.length) continue
    const line = doc.lineAt(at)
    const orphan = doc.sliceString(at, at + item.markerText.length) === item.markerText &&
      /^(?:[ \t]|$)/.test(doc.sliceString(at + item.markerText.length, line.to)) &&
      /^[ \t]*$/.test(doc.sliceString(line.from, at)) && tree.resolveInner(at, 1).name !== 'ListMark' && !inCode(tree, at)
    if (!orphan) continue
    // (the ones right under it, sub-lines included, follow once it is a list)
    let follows = previousLine > 0
    for (let number = previousLine + 1; follows && number < line.number; number++) {
      const text = doc.line(number).text
      if (text.trim() && !/^[ \t]/.test(text)) follows = false
    }
    previousLine = line.number
    if (!follows) changes.push({ from: at, to: at + item.markerText.length, insert: markerOf(item.type, 1, item.delim) })
  }
  return changes
}

// What the dotted numbers of a list start with: "2." under item 2. The ones
// of a list that is not in a numbered item keep theirs.
function prefixOf(state, list, head, labels) {
  const parent = list.parent && list.parent.name === 'ListItem' ? listItemOfNode(state, list.parent) : null
  if (!parent || (parent.type !== 'number' && parent.type !== 'dotted')) return head.prefix
  return (labels.get(parent.markFrom) || (parent.prefix || '') + parent.value) + '.'
}

// An item whose parent was deleted or moved away, left set in too far for the
// item now above it: Markdown reads it as code, or as text of that item. It
// comes back under it, with what is nested in it. Only what was an item before
// the change, in the list around it.
function pullBackItems(startState, oldTree, transaction, state, ranges) {
  const doc = state.doc
  const back = transaction.changes.invertedDesc
  const tree = syntaxTree(state)
  const wasItem = pos => {
    // (a moved line is written anew: nothing says where it came from)
    if (transaction.isUserEvent('move')) {
      for (let node = tree.resolveInner(pos, 1); node; node = node.parent) {
        if (['FencedCode', 'HTMLBlock', 'CommentBlock'].includes(node.name)) return false
      }
      return true
    }
    const old = back.mapPos(pos, 1)
    return old < startState.doc.length && oldTree.resolveInner(old, 1).name === 'ListMark'
  }
  const wasItemText = pos => {
    const old = back.mapPos(pos, 1)
    let inItem = false
    for (let node = old < startState.doc.length ? oldTree.resolveInner(old, 1) : null; node; node = node.parent) {
      if (['FencedCode', 'CodeBlock', 'HTMLBlock', 'CommentBlock', 'Table'].includes(node.name)) return false
      if (node.name === 'ListItem') inItem = true
    }
    return inItem
  }
  const changes = []
  let done = 0
  for (const range of ranges) {
    let first = doc.lineAt(range.fromB).number
    if (first <= done) continue
    // (from the start of the list: a line at the margin with an empty one above)
    for (; first > 1; first--) {
      if (/^\S/.test(doc.line(first).text) && isBlank(doc.line(first - 1).text)) break
    }
    const lastChanged = doc.lineAt(range.toB).number
    // The items the current line may be nested in: { mark, text, child }
    let holders = []
    // Lines set in further than `from` move by `by`
    let shifts = []
    for (let number = first; number <= doc.lines; number++) {
      const line = doc.line(number)
      done = number
      if (isBlank(line.text)) continue
      if (number > lastChanged && /^\S/.test(line.text) && isBlank(doc.line(number - 1).text)) break
      if (quotePrefix(line.text) || /^\s*(?:`{3}|~{3})/.test(line.text)) break
      const indent = /^ */.exec(line.text)[0].length
      const marker = ITEM_LINE_RE.exec(line.text)
      shifts = shifts.filter(shift => indent > shift.from)
      let column = shifts.reduce((sum, shift) => sum + shift.by, indent)
      if (marker) {
        while (holders.length && holders[holders.length - 1].mark >= column) holders.pop()
        const holder = holders[holders.length - 1]
        const limit = holder ? holder.text + 4 : 4
        if (column >= limit && wasItem(line.from + indent)) {
          const to = holder ? (holder.child === undefined ? holder.mark + holder.step : holder.child) : 0
          shifts.push({ from: indent, by: to - column })
          column = to
        }
        const written = marker[0].trim()
        const dotted = /\d\.\d/.test(written)
        const text = column + (dotted ? 2 : Math.max(written.length + 1, marker[0].length - indent))
        if (holder && holder.child === undefined) holder.child = column
        holders.push({ mark: column, text, step: /^[-*+]/.test(written) ? 2 : dotted ? 4 : Math.max(4, text - column) })
      }
      if (!marker && !indent) holders = []
      if (!marker && holders.length) {
        // (more text of an item, the same)
        const holder = holders[holders.length - 1]
        if (column >= holder.text + 4 && wasItemText(line.from + indent)) column = holder.text
      }
      if (column !== indent) changes.push({ from: line.from, to: line.from + indent, insert: ' '.repeat(Math.max(0, column)) })
      // ("2.1." on its own at the margin is an item like the others)
      if (marker && !column && indent && /\d\.\d/.test(marker[0])) {
        changes.push({ from: line.from + indent, to: line.from + marker[0].trimEnd().length, insert: '1.' })
      }
    }
  }
  return changes
}

function renumber(state, tree, places, kept, written, move) {
  const lists = new Map()
  for (const { from, to } of places) collectLists(state, tree, from, to, lists)
  const changes = []
  const labels = new Map()
  const done = new Set()

  const numberList = list => {
    if (list.name === 'BulletList' || done.has(list.from)) return
    done.add(list.from)
    let last = 0
    listRuns(state, list, kept, move).forEach((run, runIndex) => {
      const head = run[0]
      const before = kept.get(head.markFrom)
      let value = head.value
      // (the preview goes on counting past bullets: so does the editor)
      const above = runIndex ? null : countsOnFrom(state, list, written)
      if (above !== null) {
        value = above + 1
      } else if (runIndex && head.close && last === 1) {
        value = 2
      } else if (runIndex && !head.cut && head.apart) {
        value = 1
      } else if ((!runIndex || head.cut) && before && before.index > 0) {
        // (the first item may only have changed places with this one)
        const oldHead = before.run[0]
        const oldHeadStands = oldHead.keptAt !== undefined && tree.resolveInner(oldHead.keptAt, 1).name === 'ListMark' &&
          !run.some(item => item.markFrom === oldHead.keptAt)
        value = oldHeadStands ? 1 : oldHead.value
      } else if (move && (!runIndex || head.cut) && before) {
        // (it may have the marker of the row it landed on)
        value = before.run[0].value
      }
      const prefix = head.type === 'dotted' ? prefixOf(state, list, head, labels) : ''
      for (const item of run) {
        // (there is no letter after z)
        if (item.type.endsWith('alpha') && value > 26) return
        written.set(item.markFrom, value)
        labels.set(item.markFrom, prefix + value)
        const marker = markerOf(item.type, value, item.delim, prefix)
        if (item.value !== value || (item.type === 'dotted' && item.markerText !== marker)) {
          changes.push({ from: item.markFrom, to: item.markTo, insert: marker })
        }
        // ("2.1." under an item that was number 2, or another's)
        item.node.getChildren('LetteredList').forEach(numberList)
        last = value++
      }
    })
    // The list that goes on after this one, past the bullets in between
    let next = list.nextSibling
    while (next && next.name === 'BulletList') next = next.nextSibling
    if (next && next.name === 'OrderedList' && countsOnFrom(state, next, written) !== null) numberList(next)
  }
  for (const list of [...lists.values()].sort((a, b) => a.from - b.from)) numberList(list)
  return changes
}

function followListNumbers(transaction) {
  if (!transaction.docChanged) return transaction
  if (!['input', 'delete', 'move'].some(event => transaction.isUserEvent(event))) return transaction
  const ranges = changedRanges(transaction.changes)
  if (!changesListItems(transaction, ranges)) return transaction

  const startState = transaction.startState
  const oldLists = new Map()
  const oldTree = treeOf(startState, ranges[ranges.length - 1].toA)
  for (const range of ranges) collectLists(startState, oldTree, range.fromA, range.toA, oldLists)
  const move = transaction.annotation(lineMove)
  let kept = survivors(startState, transaction.newDoc, transaction.changes, ranges, oldLists, move)

  let state = transaction.state
  const lastPlace = ranges[ranges.length - 1].toB
  let tree = treeOf(state, lastPlace)
  let places = ranges.map(range => ({ from: range.fromB, to: range.toB }))
  for (const at of kept.keys()) places.push({ from: at, to: at })

  const specs = [transaction]
  // One more step of the change: what was found so far moves with it
  const add = changes => {
    const update = state.update({ changes, filter: false })
    specs.push({ changes, sequential: true })
    state = update.state
    tree = treeOf(state, lastPlace)
    places = places.map(place => ({ from: update.changes.mapPos(place.from, 1), to: update.changes.mapPos(place.to, 1) }))
    const moved = new Map()
    for (const [at, entry] of kept) {
      // (the marker itself may be what is rewritten; what precedes it is not it)
      const place = changes.some(change => change.from === at) ? update.changes.mapPos(at, -1) : update.changes.mapPos(at, 1)
      entry.run[entry.index].keptAt = place
      moved.set(place, entry)
    }
    kept = moved
  }
  const pulled = pullBackItems(startState, oldTree, transaction, state, ranges)
  if (pulled.length) {
    for (const change of pulled) places.push({ from: change.to, to: change.to })
    add(pulled)
  }
  const letters = restartLetters(state, tree, kept)
  if (letters.length) add(letters)

  const written = new Map()
  const numbers = renumber(state, tree, places, kept, written, move)
  // (a list has one kind of marker: no letters were touched when numbers grow)
  if (!letters.length && !pulled.length) numbers.push(...widenItems(startState, state, transaction.changes, kept, written))
  if (numbers.length) specs.push({ changes: numbers, sequential: true })
  return specs.length > 1 ? specs : transaction
}

export const listNumbersFilter = EditorState.transactionFilter.of(followListNumbers)

// One change of the source view, where the filter is not, with the lists it
// touches renumbered (Tab on an item)
export function dispatchWithListNumbers(view, spec) {
  view.dispatch(view.state.update(...[followListNumbers(view.state.update(spec))].flat()))
}
