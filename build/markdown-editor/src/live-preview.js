// Live rendering for the Markdown editor (discussion 1582).
//
// The document stays plain Markdown and nothing is converted: this only
// decorates the source. Syntax markers are hidden while the caret is away from
// them and come back as soon as it reaches the element (inline marks) or the
// line (headings, quotes, rules), so the source can always be edited as text.
//
// Scope is inline formatting plus line-level blocks: headings, emphasis,
// strikethrough, inline code, links, images, quotes, bullets, task boxes,
// rules, backslash escapes, ==highlight== and the two HTML tags the preview
// renders inline (<u>, <span style>). A code block keeps its source and takes
// the frame of the preview's (badge, copy button), a <details> toggle folds on
// a click on its triangle, an aligned paragraph takes its alignment. Tables and
// Mermaid diagrams are whole blocks: the preview's own parser renders them
// (renderedBlocksField below), nothing of js/markdown-parser.js is redone here.
import { isolateHistory, redo, undo } from '@codemirror/commands'
import { syntaxTree, forceParsing, syntaxTreeAvailable } from '@codemirror/language'
import { LETTERED_MARKER_SOURCE, formatListMarker, liftEmptyItem, liftNestedLines, listItemOfLine, listItemOfNode, quotePrefix } from './lettered-list.js'
import { listNumbersFilter } from './list-numbers.js'
import { pasteListOverItem } from './list-selection.js'
import { EditorSelection, EditorState, Prec, countColumn, findClusterBreak, findColumn, RangeSet, RangeValue, StateEffect, StateField } from '@codemirror/state'
import { BlockType, BlockWrapper, Decoration, EditorView, ViewPlugin, WidgetType, keymap } from '@codemirror/view'

export const refreshLivePreviewEffect = StateEffect.define()

// Line numbers of a code block: shown by the code_block_line_numbers setting
// (body.code-block-line-numbers) on blocks that name a language, and switched
// block by block from the button in the block's corner, as in the preview. The
// choice is kept at the block's first character and moves with the text; like
// the preview's it lasts as long as the note stays open.
const setCodeLineNumbersEffect = StateEffect.define()

class CodeLineNumbersChoice extends RangeValue {
  constructor(on) {
    super()
    this.on = on
  }

  eq(other) {
    return other.on === this.on
  }
}

const codeLineNumbersField = StateField.define({
  create() {
    return RangeSet.empty
  },
  update(value, transaction) {
    value = value.map(transaction.changes)
    for (const effect of transaction.effects) {
      if (effect.is(setCodeLineNumbersEffect)) {
        const { pos, on } = effect.value
        value = value.update({
          filter: from => from !== pos,
          add: [new CodeLineNumbersChoice(on).range(pos)]
        })
      }
    }
    return value
  }
})

// Folding a code block: a folded block keeps its first lines and the rest of
// them are flattened, the way a folded toggle's body is. How many stay on
// screen is the account's setting (code_block_collapsed_lines), which
// index.php writes on <body> for the preview's chevron as well
// (js/copy-code-on-focus.js); 0 means a folded block shows none of its code.
// Like the line numbers above, the choice is kept at the block's first
// character and in the browser per note, in the store the preview reads too,
// so the views of a note agree on which blocks are folded.
const setCodeCollapsedEffect = StateEffect.define()

class CodeCollapsedChoice extends RangeValue {
  constructor(on) {
    super()
    this.on = on
  }

  eq(other) {
    return other.on === this.on
  }
}

const codeCollapsedField = StateField.define({
  create() {
    return RangeSet.empty
  },
  update(value, transaction) {
    value = value.map(transaction.changes)
    for (const effect of transaction.effects) {
      if (effect.is(setCodeCollapsedEffect)) {
        const { pos, on } = effect.value
        value = value.update({
          filter: from => from !== pos,
          add: [new CodeCollapsedChoice(on).range(pos)]
        })
      }
    }
    return value
  }
})

// Word wrap of one code block (discussion 1764): the account's "Code block
// word wrap" setting (<body class="code-block-no-wrap"> when off) is the
// default of every block, and the button in a block's corner switches that
// one block. No choice means the block follows the setting. Kept like the two
// above, at the block's first character and in the browser per note, in the
// store the preview reads too (js/copy-code-on-focus.js).
const setCodeWrapEffect = StateEffect.define()

const codeWrapField = StateField.define({
  create() {
    return RangeSet.empty
  },
  update(value, transaction) {
    value = value.map(transaction.changes)
    for (const effect of transaction.effects) {
      if (effect.is(setCodeWrapEffect)) {
        const { pos, on } = effect.value
        value = value.update({
          filter: from => from !== pos,
          add: [new CodeCollapsedChoice(on).range(pos)]
        })
      }
    }
    return value
  }
})

// Toggles (<details> blocks, as the slash menu writes them): open or closed
// is read from the tag's "open" attribute, and a click on the title folds or
// unfolds the block for as long as the note stays open, without touching the
// source. Same bookkeeping as the line numbers above, at the start of the
// <details> line.
const setToggleOpenEffect = StateEffect.define()

const toggleOpenField = StateField.define({
  create() {
    return RangeSet.empty
  },
  update(value, transaction) {
    value = value.map(transaction.changes)
    for (const effect of transaction.effects) {
      if (effect.is(setToggleOpenEffect)) {
        const { pos, on } = effect.value
        value = value.update({
          filter: from => from !== pos,
          add: [new CodeLineNumbersChoice(on).range(pos)]
        })
      }
    }
    return value
  }
})

function isToggleOpen(state, toggle) {
  let choice = null
  state.field(toggleOpenField).between(toggle.from, toggle.from, (from, to, value) => {
    if (from === toggle.from) choice = value.on
  })
  return choice !== null ? choice : toggle.openByDefault
}

// The body of each folded toggle the caret is not bringing back as text
// (the rule of decorateToggles), from the line under its title to the end of
// its closing line
function foldedToggleBodies(state, touches) {
  const doc = state.doc
  const bodies = []
  getToggles(doc).forEach(toggle => {
    if (toggle.summaryLine >= toggle.lastLine) return
    const first = doc.line(toggle.firstLine)
    const last = doc.line(toggle.lastLine)
    if (touches(first.from, last.to) || isToggleOpen(state, toggle)) return
    bodies.push({ from: doc.line(toggle.summaryLine + 1).from, to: last.to })
  })
  return bodies
}

// The <details> blocks of a document: where each starts, where its title
// line is, where it ends. Kept per document, like the pictures further down.
const togglesCache = new WeakMap()

function getToggles(doc) {
  let toggles = togglesCache.get(doc)
  if (toggles) return toggles

  toggles = []
  const open = []
  let inFence = false
  for (let number = 1; number <= doc.lines; number++) {
    const line = doc.line(number)
    const text = line.text
    // A <summary> is the title only when it comes first in the block, on
    // the <details> line or as the next line that is not blank, the rule of
    // the parsers (js/markdown-parser.js); anything else first and the block
    // has no title of its own (#1894)
    const waiting = open.length && open[open.length - 1].awaitingSummary ? open[open.length - 1] : null
    if (waiting && !inFence && text.trim()) {
      waiting.awaitingSummary = false
      if (/^\s*<summary(?=[\s/>])/i.test(text)) waiting.summaryLine = number
    }
    if (/^\s*(```|~~~)/.test(text)) {
      inFence = !inFence
      continue
    }
    if (inFence || text.indexOf('<') === -1) continue

    const opening = /<details\b([^>]*)>/i.exec(text)
    if (opening) {
      const after = text.slice(opening.index + opening[0].length)
      const summaryHere = /^\s*<summary(?=[\s/>])/i.test(after)
      open.push({
        from: line.from,
        firstLine: number,
        summaryLine: summaryHere ? number : 0,
        lastLine: 0,
        implicitTitle: false,
        awaitingSummary: !summaryHere && !after.trim(),
        openByDefault: /(^|\s)open(\s|=|$)/i.test(opening[1])
      })
    }
    if (/<\/details\s*>/i.test(text) && open.length) {
      const toggle = open.pop()
      toggle.lastLine = number
      // A <details> written by hand with no <summary> (pasted from GitHub,
      // Obsidian...): its own line is the title line, showing the title a
      // browser gives it, "Details", as the preview does (#1894)
      if (!toggle.summaryLine) {
        toggle.summaryLine = toggle.firstLine
        toggle.implicitTitle = true
      }
      delete toggle.awaitingSummary
      toggles.push(toggle)
    }
  }

  togglesCache.set(doc, toggles)
  return toggles
}

// A line that holds one media tag (the audio player and the video the slash
// menu insert, an embedded video): the preview's parser turns it into the
// element it shows, sanitised, and that element is what the editor shows in
// place of the tag. An embed from a host this instance refuses comes back as
// the "embedded content blocked" notice (lib/embed-providers.php), which is
// taken here too, so the three views of a Markdown note say the same thing;
// anything else the parser refuses stays as text.
const MEDIA_LINE_REGEX = /^\s*<(iframe|audio|video)\b[^>]*>\s*<\/\1>\s*$/i
// A task list embedded from the List menu (js/tasklist-embed.js writes the
// line, and fills the block the preview's parser makes of it)
const TASKLIST_EMBED_LINE_REGEX = /^\s*<div\s+class="tasklist-embed"[^>]*>.*<\/div>\s*$/i
// A note embedded in this one (discussion 1853): the marker the slash menu
// writes, or the Obsidian form ![[Title#Section]] (js/note-embed.js fills
// the block the preview's parser makes of either)
const NOTE_EMBED_LINE_REGEX = /^\s*<div\s+class="note-embed"[^>]*>.*<\/div>\s*$/i
const NOTE_EMBED_WIKI_LINE_REGEX = /^ {0,3}!\[\[[^\]\n|#]+(?:#[^\]\n|]*)?(?:\|[^\]\n]*)?\]\][ \t]*$/
const isNoteEmbedLine = text => NOTE_EMBED_LINE_REGEX.test(text) || NOTE_EMBED_WIKI_LINE_REGEX.test(text)
// An attachment card ("Attachment links as cards", js/attachments.js): the
// parser rebuilds it, or leaves the line as text when it is not one
const ATTACHMENT_CARD_LINE_REGEX = /^\s*<a\s+class="attachment-card[^"]*"\s+href="[^"]*"\s*>[^<]*<\/a>\s*$/i
// A plain link to an attachment alone on its line, drawn as a card too while
// "Attachment links as cards" is on (the rule of _MD_ATTACHMENT_LINK_LINE in
// js/markdown-parser.js, which builds the card); the source keeps its link
const ATTACHMENT_LINK_LINE_REGEX = /^ {0,3}\[(?:[^\]\n\\]|\\.)+\]\(\/api\/v1\/notes\/\d+\/attachments\/[A-Za-z0-9_-]+\)[ \t]*$/
const attachmentLinksAsCards = () => !!(window.POZNOTE_CONFIG && window.POZNOTE_CONFIG.attachmentLinksAsCards === true)

function renderMediaLine(text) {
  if (typeof window.parseMarkdown !== 'function') return null
  try {
    const template = document.createElement('template')
    template.innerHTML = window.parseMarkdown(text)
    // A card drawn as a plain link, "Attachment links as cards" off: the link
    // alone, the paragraph around it is the preview's
    return template.content.querySelector('iframe, audio, video, .tasklist-embed, .note-embed, .embed-blocked, .attachment-card-line, .attachment-card-line-off > a')
  } catch (error) {
    return null
  }
}

class MediaWidget extends WidgetType {
  constructor(text) {
    super()
    this.text = text
  }

  eq(other) {
    return other.text === this.text
  }

  toDOM(view) {
    const wrapper = document.createElement('span')
    wrapper.className = 'cm-live-media'
    wrapper.setAttribute('contenteditable', 'false')
    const media = renderMediaLine(this.text)
    if (media && media.classList.contains('tasklist-embed')) {
      wrapper.classList.add('cm-live-tasklist-embed')
      wrapper.appendChild(media)
      // Its tasks arrive later, and change its height each time one is edited
      if (typeof ResizeObserver === 'function') {
        this.resizeObserver = new ResizeObserver(() => view.requestMeasure())
        this.resizeObserver.observe(wrapper)
      }
      if (typeof window.initializeTaskListEmbeds === 'function') window.initializeTaskListEmbeds(wrapper)
    } else if (media && media.classList.contains('note-embed')) {
      // The embedded note arrives later (js/note-embed.js), and its height
      // with it
      wrapper.classList.add('cm-live-note-embed')
      wrapper.appendChild(media)
      if (typeof ResizeObserver === 'function') {
        this.resizeObserver = new ResizeObserver(() => view.requestMeasure())
        this.resizeObserver.observe(wrapper)
      }
      if (typeof window.poznoteHydrateNoteEmbeds === 'function') window.poznoteHydrateNoteEmbeds(wrapper)
    } else if (media && media.matches('.attachment-card-line, a')) {
      // An attachment card, or the link it becomes with the setting off: a
      // line of text for the editor (ignoreEvent), so a click places the caret
      // on it and Live preview brings its source back. The card still opens
      // with Ctrl/Cmd + click, and on any click in Rich text, where the source
      // never comes back; a plain click in Live preview never follows it.
      wrapper.classList.add('cm-live-attachment-card')
      wrapper.addEventListener('click', event => {
        if (event.button === 0 && !event.ctrlKey && !event.metaKey && isSyntaxRevealed() &&
          event.target.closest && event.target.closest('a[href]')) {
          // (the note's link handling on <body> would open it otherwise)
          event.preventDefault()
          event.stopPropagation()
        }
      })
      wrapper.appendChild(media)
    } else if (media) {
      media.addEventListener('load', () => view.requestMeasure())
      media.addEventListener('loadedmetadata', () => view.requestMeasure())
      wrapper.appendChild(media)
    } else {
      wrapper.textContent = this.text
    }
    return wrapper
  }

  // The same media, resized: a drag on its handle writes the new size into the
  // line (js/embed-resize.js), so the widget is rebuilt for what is only an
  // attribute change. Without this the frame is thrown away and put back, and
  // the embed reloads from scratch in front of the reader, which reads as the
  // page jumping. Only the attributes are carried over, never the src: a
  // different address is a different embed and goes through toDOM().
  updateDOM(dom) {
    const current = dom.querySelector('iframe')
    if (!current) return false

    const next = renderMediaLine(this.text)
    if (!next || next.tagName !== 'IFRAME') return false
    if (next.getAttribute('src') !== current.getAttribute('src')) return false

    const kept = new Set()
    for (const attribute of Array.from(next.attributes)) {
      kept.add(attribute.name)
      if (attribute.name === 'src') continue
      if (current.getAttribute(attribute.name) !== attribute.value) {
        current.setAttribute(attribute.name, attribute.value)
      }
    }
    for (const attribute of Array.from(current.attributes)) {
      if (!kept.has(attribute.name)) current.removeAttribute(attribute.name)
    }
    return true
  }

  destroy() {
    if (this.resizeObserver) this.resizeObserver.disconnect()
  }

  // Clicks go to the player, not to the editor. An attachment card is a line
  // of text instead: a press beside it, or on it in Live preview without
  // Ctrl/Cmd, goes to the editor, which puts the caret on its line (before,
  // the press was dropped and the caret landed at the top of the note).
  ignoreEvent(event) {
    const target = event.target
    if (!target || !target.closest || !target.closest('.cm-live-attachment-card')) return true
    if (event.type !== 'mousedown' || event.button !== 0) return true
    if (!target.closest('a[href]')) return false
    return !isSyntaxRevealed() || event.ctrlKey || event.metaKey
  }
}

// Math, $inline$ and $$display$$: the same spans the preview's parser writes
// (.math-inline / .math-block with data-math), drawn by the same function
// (window.renderMathInElement, js/math-renderer.js, which loads KaTeX on
// demand). That function only re-runs for the first element that asked while
// KaTeX was loading, so the load is awaited here for each formula.
function renderMath(element, done) {
  if (typeof window.renderMathInElement !== 'function') return
  const render = () => {
    window.renderMathInElement(element)
    if (done) done()
  }
  if (typeof window.katex === 'undefined' && typeof window.poznoteEnsureKatex === 'function') {
    window.poznoteEnsureKatex().then(render, () => {})
  } else {
    render()
  }
}

class MathWidget extends WidgetType {
  constructor(display, source) {
    super()
    this.display = display
    this.source = source
  }

  eq(other) {
    return other.display === this.display && other.source === this.source
  }

  toDOM(view) {
    const wrapper = document.createElement('span')
    wrapper.className = 'cm-live-math' + (this.display ? ' cm-live-math-display' : '')
    wrapper.setAttribute('contenteditable', 'false')
    const math = document.createElement('span')
    math.className = this.display ? 'math-block' : 'math-inline'
    math.setAttribute('data-math', this.source)
    wrapper.appendChild(math)
    renderMath(math, () => view.requestMeasure())
    return wrapper
  }

  ignoreEvent() {
    return false
  }
}

// The parser's own two patterns (js/markdown-parser.js)
const DISPLAY_MATH_REGEX = /(?<!\\)\$\$(.+?)(?<!\\)\$\$/g
const INLINE_MATH_REGEX = /(?<![\\$])\$(?!\$)([^\s$](?:[^$]*?[^\s$])?)\$(?!\d)/g

// A paragraph aligned from the toolbar is a line of its own,
// <p align="center">text</p> (js/markdown-parser.js reads the same shape)
const ALIGNED_LINE_REGEX = /^( {0,3}<p\s+align\s*=\s*["']?(left|center|right|justify)["']?\s*>)(.*?)(<\/p>\s*)$/i
const ALIGN_LINE_DECORATIONS = {
  left: Decoration.line({ class: 'cm-live-align-left' }),
  center: Decoration.line({ class: 'cm-live-align-center' }),
  right: Decoration.line({ class: 'cm-live-align-right' }),
  justify: Decoration.line({ class: 'cm-live-align-justify' })
}

const toggleEdgeLineDecoration = Decoration.line({ class: 'cm-live-toggle-edge' })
const toggleFoldedLineDecoration = Decoration.line({ class: 'cm-live-toggle-folded' })
const toggleHeaderOpenDecoration = Decoration.line({ class: 'cm-live-toggle-header cm-live-toggle-open' })
const toggleHeaderClosedDecoration = Decoration.line({ class: 'cm-live-toggle-header' })
// The body of an open toggle: the lines carry the guide line the preview
// draws along the body of a toggle (css/markdown.css)
const toggleBodyLineDecoration = Decoration.line({ class: 'cm-live-toggle-body' })
// The body of an open toggle sits in one element, set in under the title
// with the guide line on its left edge (css/markdown.css), as the preview's
// <details> body is. A border on each line drew that line until a block drew
// its own frame or bar on the same edge: a code block covered the guide and
// stood out of the indent, a quote or a callout lost its bar, a table and a
// nested toggle stayed at the margin (#1893). Ranked above the wrappers of a
// code block and of a block's top margin, so that it goes around them; two
// toggles at the same rank nest by their length.
const toggleBodyWrapper = BlockWrapper.create({ tagName: 'div', rank: 80, attributes: { class: 'cm-live-toggle-body-block' } })

// The size a toggle's title is shown at, from the class the <summary> carries
// (css/components/toggle-block.css). 0 when it has none.
function toggleHeadingLevel(doc, toggle) {
  const match = /<summary\b[^>]*\bclass\s*=\s*"[^"]*\btoggle-h([1-6])\b/i.exec(doc.line(toggle.summaryLine).text)
  return match ? Number(match[1]) : 0
}

// The choices made on a block are also kept in the browser, per note: closing
// the note's tab, or reloading, no longer loses them. A block is known by its
// rank among the note's code blocks (nothing is written in the source). Both
// stores are the ones the rendered preview reads and writes
// (js/copy-code-on-focus.js), so the views of a note agree.
const CODE_LINE_NUMBERS_KEY = 'markdown_code_line_numbers'
const CODE_COLLAPSED_KEY = 'markdown_code_collapsed'
const CODE_WRAP_KEY = 'markdown_code_wrap'

function codeFenceStarts(doc) {
  const starts = []
  let open = null
  for (let number = 1; number <= doc.lines; number++) {
    const line = doc.line(number)
    const fence = /^( {0,3})(`{3,}|~{3,})/.exec(line.text)
    if (!fence) continue
    if (!open) {
      open = fence[2]
      // (a Mermaid fence is a diagram, not a code block: the preview does
      // not count it either)
      if (!/^mermaid\b/i.test(line.text.slice(fence[0].length).trim())) starts.push(line.from + fence[1].length)
    } else if (fence[2].charAt(0) === open.charAt(0) && fence[2].length >= open.length && line.text.slice(fence[0].length).trim() === '') {
      open = null
    }
  }
  return starts
}

function readStoredCodeChoices(key) {
  try {
    const storage = window.__poznoteUserStorage || window.localStorage
    const parsed = JSON.parse(storage.getItem(key) || '{}')
    return parsed && typeof parsed === 'object' ? parsed : {}
  } catch (error) {
    return {}
  }
}

function noteIdOfView(view) {
  const entry = view.dom.closest ? view.dom.closest('.noteentry') : null
  const id = entry ? (entry.getAttribute('data-note-id') || String(entry.id || '').replace(/^entry/, '')) : ''
  return /^\d+$/.test(id) ? id : ''
}

// A toggle opened or closed is kept the same way, in the store the
// rendered preview keeps it in (js/toggle-block.js): reloading the page, or
// going from one view to the other, opens it again the way it was left. It is
// known by its rank among the note's <details> blocks, which is the preview's
// rank too: the preview draws every <details> as a toggle but a callout's.
const TOGGLE_OPEN_KEY = 'toggle_open'

function toggleStarts(doc) {
  return getToggles(doc)
    .filter(toggle => !/<details\b[^>]*\bclass\s*=\s*"[^"]*\bcallout\b/i.test(doc.lineAt(toggle.from).text))
    .map(toggle => toggle.from)
    .sort((a, b) => a - b)
}

function storeCodeChoice(key, view, blockFrom, on, starts) {
  const noteId = noteIdOfView(view)
  const rank = (starts || codeFenceStarts(view.state.doc)).indexOf(blockFrom)
  if (!noteId || rank === -1) return
  try {
    const all = readStoredCodeChoices(key)
    const note = all[noteId] && typeof all[noteId] === 'object' ? all[noteId] : {}
    note[rank] = on ? 1 : 0
    // (most recently touched note last; the oldest go past 300 notes)
    delete all[noteId]
    all[noteId] = note
    const ids = Object.keys(all)
    ids.slice(0, Math.max(0, ids.length - 300)).forEach(id => { delete all[id] })
    const storage = window.__poznoteUserStorage || window.localStorage
    storage.setItem(key, JSON.stringify(all))
  } catch (error) {
    // (private mode, full storage: the choice then lasts as long as the note is open)
  }
}

function restoreCodeChoices(view) {
  const noteId = noteIdOfView(view)
  if (!noteId) return
  const starts = codeFenceStarts(view.state.doc)
  const effects = []
  const collect = (key, effect) => {
    const note = readStoredCodeChoices(key)[noteId]
    if (!note || typeof note !== 'object') return
    Object.keys(note).forEach(rank => {
      const pos = starts[Number(rank)]
      if (pos !== undefined) effects.push(effect.of({ pos, on: !!note[rank] }))
    })
  }
  collect(CODE_LINE_NUMBERS_KEY, setCodeLineNumbersEffect)
  collect(CODE_COLLAPSED_KEY, setCodeCollapsedEffect)
  collect(CODE_WRAP_KEY, setCodeWrapEffect)
  const toggles = toggleStarts(view.state.doc)
  const openNote = readStoredCodeChoices(TOGGLE_OPEN_KEY)[noteId]
  if (openNote && typeof openNote === 'object') {
    Object.keys(openNote).forEach(rank => {
      const pos = toggles[Number(rank)]
      if (pos !== undefined) effects.push(setToggleOpenEffect.of({ pos, on: !!openNote[rank] }))
    })
  }
  if (effects.length) view.dispatch({ effects })
}

function areCodeLineNumbersOn(state, blockFrom, language) {
  let choice = null
  state.field(codeLineNumbersField).between(blockFrom, blockFrom, (from, to, value) => {
    if (from === blockFrom) choice = value.on
  })
  if (choice !== null) return choice
  return !!language && !!document.body && document.body.classList.contains('code-block-line-numbers')
}

// What was chosen for this block with its wrap button: true, false, or null
// when the block follows the account's setting
function codeWrapChoice(state, blockFrom) {
  let choice = null
  state.field(codeWrapField).between(blockFrom, blockFrom, (from, to, value) => {
    if (from === blockFrom) choice = value.on
  })
  return choice
}

function isCodeWrapOn(state, blockFrom) {
  const choice = codeWrapChoice(state, blockFrom)
  if (choice !== null) return choice
  return !(document.body && document.body.classList.contains('code-block-no-wrap'))
}

// How many lines a folded code block keeps on screen: the account's choice,
// written on <body> by index.php (the fallback is the 5 of the stylesheet,
// css/components/code-block-fold.css). 0 means a folded block shows none of
// its code.
function collapsedCodeLines() {
  const raw = document.body ? document.body.getAttribute('data-code-collapsed-lines') : null
  const lines = parseInt(raw, 10)
  return Number.isFinite(lines) && lines >= 0 ? lines : 5
}

function isCodeCollapsed(state, blockFrom) {
  let choice = false
  state.field(codeCollapsedField).between(blockFrom, blockFrom, (from, to, value) => {
    if (from === blockFrom) choice = value.on
  })
  return choice
}

// Folding a block with no more lines than that would hide nothing, so no
// chevron is drawn on it, as in the preview. With the setting at 0 every
// block that holds a line can be folded.
function canCollapseCodeBlock(codeLines) {
  const shown = collapsedCodeLines()
  return shown === 0 ? codeLines > 0 : codeLines > shown
}

// Time left for a second click before the markers under the caret are revealed
const POINTER_SETTLE_DELAY = 300

const hiddenMarker = Decoration.replace({})
const squeezedMarker = Decoration.mark({ class: 'cm-live-squeezed' })
const emptyPairMarker = Decoration.mark({ class: 'cm-live-empty-pair' })
const squeezedTailMarker = Decoration.mark({ class: 'cm-live-squeezed-tail' })
const CODE_CONTEXT_NODES = ['FencedCode', 'CodeBlock', 'InlineCode', 'CodeText', 'HTMLBlock', 'CommentBlock', 'Comment']

const HEADING_LINE_DECORATIONS = [1, 2, 3, 4, 5, 6].map(level =>
  Decoration.line({ class: 'cm-live-heading cm-live-h' + level })
)
const quoteLineDecoration = Decoration.line({ class: 'cm-live-quote' })
const ruleLineDecoration = Decoration.line({ class: 'cm-live-hr' })
const ruleTextDecoration = Decoration.mark({ class: 'cm-live-hr-text' })
const inlineCodeDecoration = Decoration.mark({ class: 'cm-live-inline-code' })
const bulletDecoration = Decoration.mark({ class: 'cm-live-bullet' })
const listNumberDecoration = Decoration.mark({ class: 'cm-live-list-number' })
// A list item's marker and the spaces after it, in the margin of the line,
// and the source spaces in front of it, which take no room (see
// ListMark in buildLivePreviewDecorations()). The marker is a box (prefix)
// hung by its right edge on an anchor of no width at the start of the text,
// so a marker too wide for the margin grows to the left. Both cover the same
// text; the anchor opens first (inclusiveStart sorts it first), so it is the
// outer one.
const listAnchorDecoration = Decoration.mark({ class: 'cm-live-list-anchor', inclusiveStart: true })
const listPrefixDecoration = Decoration.mark({ class: 'cm-live-list-prefix' })
const listGapDecoration = Decoration.mark({ class: 'cm-live-list-gap' })
const listIndentDecoration = Decoration.mark({ class: 'cm-live-list-indent' })
const taskBulletDecoration = Decoration.mark({ class: 'cm-live-task-bullet' })
const taskDecoration = Decoration.mark({ class: 'cm-live-task' })
const taskCheckedDecoration = Decoration.mark({ class: 'cm-live-task cm-live-task-checked' })
const taskDoneTextDecoration = Decoration.mark({ class: 'cm-live-task-done' })
const highlightDecoration = Decoration.mark({ class: 'cm-live-mark' })
const codeLineDecoration = Decoration.line({ class: 'cm-live-code' })
// A line of a folded code block: flattened to nothing, as a folded toggle's
// body is (css/markdown.css)
const codeFoldedLineDecoration = Decoration.line({ class: 'cm-live-code-folded' })
const codeOpenLineDecoration = Decoration.line({ class: 'cm-live-code-open' })
const codeOpenBareLineDecoration = Decoration.line({ class: 'cm-live-code-open-bare' })
const codeCloseLineDecoration = Decoration.line({ class: 'cm-live-code-close' })

// The source line under a block copied from a Git repository (discussion
// #1852): "*Git: [label](address) ...*" alone on its line, right under the
// closing fence. It ends with the Refresh button the preview gives it too;
// js/git-file.js does the work on a click and finds the line from where the
// button stands. The bin of the block takes it away with the block
// (gitSourceLineBelow()).
const GIT_SOURCE_LINE = /^\*Git: \[(?:\\.|[^\]\\])*\]\([^)\s]+\)[^\n]*\*\s*$/
const gitSourceLineDecoration = Decoration.line({ class: 'cm-live-git-source' })

// The source line of the block whose closing fence is on closeLine, if any
function gitSourceLineBelow(doc, closeLine) {
  if (closeLine.number >= doc.lines) return null
  const below = doc.line(closeLine.number + 1)
  return GIT_SOURCE_LINE.test(below.text) ? below : null
}

class GitRefreshWidget extends WidgetType {
  eq() {
    return true
  }

  toDOM() {
    const button = document.createElement('button')
    const label = typeof window.t === 'function'
      ? window.t('git_file.refresh', null, 'Refresh from the repository')
      : 'Refresh from the repository'
    button.type = 'button'
    button.className = 'cm-live-git-refresh'
    button.tabIndex = -1
    button.title = label
    button.setAttribute('aria-label', label)
    button.setAttribute('contenteditable', 'false')
    const icon = document.createElement('i')
    icon.className = 'lucide lucide-refresh-cw'
    icon.setAttribute('aria-hidden', 'true')
    button.appendChild(icon)
    return button
  }

  // The click is js/git-file.js's, not a caret placement
  ignoreEvent() {
    return true
  }
}

const underlineDecoration = Decoration.mark({ class: 'cm-live-underline' })
// The formats of a plain code block line, with the classes the grammar's
// emphasis gets everywhere else
const PLAIN_CODE_DECORATIONS = {
  strong: Decoration.mark({ class: 'poznote-cm-strong' }),
  em: Decoration.mark({ class: 'poznote-cm-emphasis' }),
  del: Decoration.mark({ class: 'poznote-cm-strikethrough' }),
  mark: highlightDecoration
}

// A <br> written in a line (a line break inside a list item, as the 7.0
// conversion writes Shift+Enter of a rich-text list): its tag is squeezed
// like the other hidden syntax and this draws the break the preview shows
class LineBreakWidget extends WidgetType {
  eq() { return true }
  toDOM() {
    const span = document.createElement('span')
    span.className = 'cm-live-br'
    span.appendChild(document.createElement('br'))
    return span
  }
  ignoreEvent() { return false }
}
const lineBreakDecoration = Decoration.widget({ widget: new LineBreakWidget(), side: 1 })

// The title of a toggle written with no <summary> (#1894): not in the source,
// so it is drawn, and a click on it puts the caret on the line, which brings
// the source back to be edited
class ToggleDefaultTitleWidget extends WidgetType {
  eq() { return true }
  toDOM() {
    const span = document.createElement('span')
    span.className = 'cm-live-toggle-default-title'
    span.textContent = window.t ? window.t('editor.toggle_details', null, 'Details') : 'Details'
    return span
  }
  ignoreEvent() { return false }
}
const toggleDefaultTitleDecoration = Decoration.widget({ widget: new ToggleDefaultTitleWidget(), side: 1 })

// The spacing of the preview, which a public share renders too: what each
// line is part of, so that css/markdown.css can give the space between two
// blocks the margin the preview puts there (spacingKindOf() below)
const SPACING_NODE_KINDS = {
  Paragraph: 'p',
  Blockquote: 'quote',
  BulletList: 'list',
  OrderedList: 'list',
  LetteredList: 'list',
  FencedCode: 'code',
  CodeBlock: 'code',
  HorizontalRule: 'hr',
  Table: 'table'
}
const TASK_ITEM_LINE_REGEX = /^\s*(?:[-*+]|\d+(?:\.\d+)*[.)])\s+\[[ xX]\]/
const spacingLineDecorations = new Map()
function spacingLineDecoration(classes) {
  let decoration = spacingLineDecorations.get(classes)
  if (!decoration) {
    decoration = Decoration.line({ class: classes })
    spacingLineDecorations.set(classes, decoration)
  }
  return decoration
}

// Same schemes as the preview's links, plus anything relative to the app.
function isSafeUrl(url) {
  const compact = String(url || '').replace(/[\u0000- \u007f]+/g, '').toLowerCase()
  if (!compact) return false
  const scheme = /^([a-z][a-z0-9+.-]*):/.exec(compact)
  return !scheme || ['http', 'https', 'mailto', 'tel'].includes(scheme[1])
}

// What GFM makes a link of without a scheme: www.example.com, an email address
function autolinkHref(address) {
  if (/^www\./i.test(address)) return 'https://' + address
  if (/^[^\s@/:]+@[^\s@/]+\.[^\s@/]+$/.test(address)) return 'mailto:' + address
  return address
}

function isSafeImageUrl(url) {
  const compact = String(url || '').replace(/[\u0000- \u007f]+/g, '').toLowerCase()
  return isSafeUrl(url) || compact.startsWith('data:image/') || compact.startsWith('blob:')
}

// Only the declarations the toolbar writes are replayed, so a pasted span
// cannot restyle the editor (position, url(), ...).
const SPAN_STYLE_PROPERTIES = ['color', 'background-color', 'background', 'font-size', 'font-weight', 'font-style', 'text-decoration']

function sanitizeSpanStyle(style) {
  return String(style || '').split(';').map(declaration => {
    const separator = declaration.indexOf(':')
    if (separator === -1) return ''
    const property = declaration.slice(0, separator).trim().toLowerCase()
    const value = declaration.slice(separator + 1).trim()
    if (!SPAN_STYLE_PROPERTIES.includes(property)) return ''
    if (!/^[#\w\s(),.%-]+$/.test(value) || /url|expression/i.test(value)) return ''
    return property + ':' + value
  }).filter(Boolean).join(';')
}

// A quote that opens on a callout header ("[!TIP]", or a bare "Tip", as
// js/markdown-parser.js reads them) takes the callout's colour, icon and
// title instead of the grey of a plain quote. The header is parsed by the
// preview's own function, so both always agree on what a callout is.
const KNOWN_CALLOUT_TYPES = ['note', 'tip', 'important', 'warning', 'caution']

function parseCalloutHeader(text) {
  if (typeof window._mdParseCalloutHeader !== 'function') return null
  try {
    return window._mdParseCalloutHeader(text)
  } catch (error) {
    return null
  }
}

function getCalloutTitle(type) {
  const fallback = type.charAt(0).toUpperCase() + type.slice(1)
  return typeof window.t === 'function' ? window.t('slash_menu.callout_' + type, null, fallback) : fallback
}

// The icon, and the title too when the source only names the type
class CalloutTitleWidget extends WidgetType {
  constructor(type, title) {
    super()
    this.type = type
    this.title = title
  }

  eq(other) {
    return other.type === this.type && other.title === this.title
  }

  toDOM() {
    const wrapper = document.createElement('span')
    wrapper.className = 'cm-live-callout-title'
    if (typeof window._mdGetCalloutIconSvg === 'function') {
      const icon = document.createElement('span')
      icon.className = 'cm-live-callout-icon'
      // One of the parser's own constant SVG strings
      icon.innerHTML = window._mdGetCalloutIconSvg(this.type)
      wrapper.appendChild(icon)
    }
    if (this.title) wrapper.appendChild(document.createTextNode(this.title))
    return wrapper
  }

  ignoreEvent() {
    return false
  }
}

const calloutTitleDecoration = Decoration.mark({ class: 'cm-live-callout-title' })

// The lines of a fenced code block sit in one element, so that with the
// account's "Code block word wrap" off (<body class="code-block-no-wrap">)
// the block scrolls sideways on its own, as the preview's <pre> does
// (css/markdown.css), instead of its lines wrapping.
const codeBlockWrapper = BlockWrapper.create({ tagName: 'div', attributes: { class: 'cm-live-code-block' } })
// A block switched with its own wrap button says so on its element, and the
// stylesheet lets that win over the setting, in either direction
const codeBlockWrapperWrap = BlockWrapper.create({ tagName: 'div', attributes: { class: 'cm-live-code-block cm-live-code-block-wrap' } })
const codeBlockWrapperNoWrap = BlockWrapper.create({ tagName: 'div', attributes: { class: 'cm-live-code-block cm-live-code-block-nowrap' } })

// The margin above a block that starts right under another one, with no
// blank line between them, is padding on the block's first line
// (cm-live-gap-top). A block whose first line draws something (the frame and
// ground of a code block, the bar of a quote or a callout, the rule of an hr)
// takes it on an element of its own around its lines instead, outside what
// it draws: as padding of that first line it showed inside the frame of a
// code block, under its badge (discussion #1873), ran a quote's bar up into
// it, put a rule off the middle of its line, and lost to the own padding of
// a bare code block or a callout, which then touched the text above. A block
// wrapper, not a margin: CodeMirror measures a wrapper's padding into the
// height of its first line, it does not measure margins. Ranked above the
// code block's wrapper, which with "Code block word wrap" off draws the
// frame itself, so that this one goes around it.
const blockGapWrappers = new Map()
function blockGapWrapper(kindAbove, kind) {
  const key = kindAbove + ' ' + kind
  let wrapper = blockGapWrappers.get(key)
  if (!wrapper) {
    wrapper = BlockWrapper.create({
      tagName: 'div',
      rank: 60,
      attributes: { class: 'cm-live-block-gap cm-live-gap-a-' + kindAbove + ' cm-live-gap-b-' + kind }
    })
    blockGapWrappers.set(key, wrapper)
  }
  return wrapper
}

// Bringing the caret into view in the block and redrawing the selection when
// it scrolls are in sideways-scroll.js, shared with the rows of a table.

// The line element at pos, or null
function codeLineElementAt(view, pos) {
  let at
  try {
    at = view.domAtPos(pos)
  } catch (_error) {
    return null
  }
  const element = at.node.nodeType === 1 ? at.node : at.node.parentElement
  return element && element.closest ? element.closest('.cm-line') : null
}

// The block that scrolls sideways (lines not wrapped) the caret is in, or null
function scrollingCodeBlockAt(view, pos) {
  const line = codeLineElementAt(view, pos)
  const block = line ? line.closest('.cm-live-code-block') : null
  if (!block) return null
  if (block.classList.contains('cm-live-code-block-nowrap')) return block
  if (block.classList.contains('cm-live-code-block-wrap')) return null
  return document.body && document.body.classList.contains('code-block-no-wrap') ? block : null
}

function isInScrollingCodeBlock(view, pos) {
  return !!scrollingCodeBlockAt(view, pos)
}

// The arrow keys up and down. CodeMirror aims at the same distance from the
// left of the editor, which the block's own sideways scroll throws off: going
// through a short line scrolls the block back, and the caret came back on the
// long line far from where it had left it. Between two lines of code of the
// same block, the caret keeps its column in characters instead, as code
// editors do. Anything else (a fence, the line out of the block) is left to
// the editor.
const codeBlockGoalColumns = new WeakMap()

function moveCodeLineVertically(forward, extend) {
  return view => {
    const { state } = view
    const selection = state.selection
    const main = selection.main
    const block = scrollingCodeBlockAt(view, main.head)
    if (!block) return false

    const line = state.doc.lineAt(main.head)
    const number = line.number + (forward ? 1 : -1)
    if (number < 1 || number > state.doc.lines) return false
    const target = state.doc.line(number)
    const targetElement = codeLineElementAt(view, target.from)
    if (!targetElement || targetElement.closest('.cm-live-code-block') !== block) return false
    if (targetElement.classList.contains('cm-live-code-open') || targetElement.classList.contains('cm-live-code-close')) return false
    if (!extend && !main.empty) return false
    if (selection.ranges.length > 1) return false

    const remembered = codeBlockGoalColumns.get(view)
    const goal = remembered && remembered.pos === main.head
      ? remembered.column
      : countColumn(line.text.slice(0, main.head - line.from), state.tabSize)
    const pos = target.from + findColumn(target.text, goal, state.tabSize)
    codeBlockGoalColumns.set(view, { pos, column: goal })

    view.dispatch({
      selection: extend ? EditorSelection.range(main.anchor, pos) : EditorSelection.cursor(pos),
      scrollIntoView: true,
      userEvent: 'select'
    })
    return true
  }
}

// Home and End. CodeMirror's own, in an editor that wraps its lines, go to the
// edge of the "visual line", found at the left or right edge of the editor:
// on a line of code that does not wrap, that is wherever the visible part
// ends, not the line's start or end. Here they go to the line's end, and to
// the end of its indentation, then its start (CodeMirror's smart Home).
function moveToCodeLineBoundary(forward, extend) {
  return view => {
    const { state } = view
    if (!isInScrollingCodeBlock(view, state.selection.main.head)) return false
    const selection = state.selection
    const ranges = selection.ranges.map(range => {
      const line = state.doc.lineAt(range.head)
      let pos = line.to
      if (!forward) {
        const indent = /^\s*/.exec(line.text)[0].length
        pos = indent > 0 && indent < line.length && range.head - line.from !== indent ? line.from + indent : line.from
      }
      return extend ? EditorSelection.range(range.anchor, pos) : EditorSelection.cursor(pos)
    })
    view.dispatch({
      selection: EditorSelection.create(ranges, selection.mainIndex),
      scrollIntoView: true,
      userEvent: 'select'
    })
    return true
  }
}

const codeBlockScroll = [
  Prec.high(keymap.of([
    { key: 'Home', mac: 'Cmd-ArrowLeft', run: moveToCodeLineBoundary(false, false), shift: moveToCodeLineBoundary(false, true) },
    { key: 'End', mac: 'Cmd-ArrowRight', run: moveToCodeLineBoundary(true, false), shift: moveToCodeLineBoundary(true, true) },
    { key: 'ArrowUp', run: moveCodeLineVertically(false, false), shift: moveCodeLineVertically(false, true) },
    { key: 'ArrowDown', run: moveCodeLineVertically(true, false), shift: moveCodeLineVertically(true, true) }
  ]))
]

// A fenced code block keeps its source and takes the frame of the preview's:
// the opening fence gives way to the language badge, the closing one to an
// empty line, both back as text once the caret is in the block.
class CodeLanguageWidget extends WidgetType {
  constructor(language) {
    super()
    this.language = language
  }

  eq(other) {
    return other.language === this.language
  }

  // A bare ``` fence is a plain block: no badge, as in the preview, where
  // the untagged <pre> has none either (js/markdown-parser.js). The fence
  // still gives way to the widget, which then draws nothing.
  toDOM() {
    const badge = document.createElement('span')
    badge.className = this.language ? 'cm-live-code-lang' : 'cm-live-code-lang cm-live-code-lang-none'
    badge.textContent = this.language
    return badge
  }

  ignoreEvent() {
    return false
  }
}

// The buttons in the corner of a block: fold, word wrap, line numbers, copy, delete,
// in the order the rendered preview puts them in, with the number of lines of
// a folded block ahead of them all
// The first line of code of a bare block runs along the buttons of the
// corner: an empty float at its start keeps that row (and only that row) off
// them, the rows under the buttons keep the whole width (css/markdown.css,
// .cm-live-code-corner-gap)
class CodeCornerGapWidget extends WidgetType {
  eq() {
    return true
  }

  toDOM() {
    const span = document.createElement('span')
    span.className = 'cm-live-code-corner-gap'
    span.setAttribute('aria-hidden', 'true')
    return span
  }
}

const codeCornerGapDecoration = Decoration.widget({ widget: new CodeCornerGapWidget(), side: -1 })

class CodeActionsWidget extends WidgetType {
  constructor(numbered, collapsible, collapsed, codeLines, wrapped, labelled) {
    super()
    this.labelled = labelled
    this.wrapped = wrapped
    this.numbered = numbered
    this.collapsible = collapsible
    this.collapsed = collapsed
    this.codeLines = codeLines
  }

  eq(other) {
    return other.numbered === this.numbered
      && other.labelled === this.labelled
      && other.wrapped === this.wrapped
      && other.collapsible === this.collapsible
      && other.collapsed === this.collapsed
      && other.codeLines === this.codeLines
  }

  toDOM() {
    const actions = document.createElement('span')
    actions.className = 'cm-live-code-actions'

    const translate = (key, fallback) => typeof window.t === 'function' ? window.t(key, null, fallback) : fallback

    // The label: the language picker (js/code-block-language.js), which the
    // badge opens too, but a bare block has no badge. An entry of the "..."
    // menu only: drawn out of sight like the buttons below, by css/markdown.css
    const label = document.createElement('button')
    const labelText = this.labelled
      ? translate('editor.code_block_language.change', 'Change the label')
      : translate('editor.code_block_language.add', 'Add a label')
    label.type = 'button'
    label.className = 'cm-live-code-label'
    label.tabIndex = -1
    label.title = labelText
    label.setAttribute('aria-label', labelText)
    // (seen once pinned outside the menu)
    const labelIcon = document.createElement('i')
    labelIcon.className = 'lucide lucide-tag'
    labelIcon.setAttribute('aria-hidden', 'true')
    label.appendChild(labelIcon)
    actions.appendChild(label)

    if (this.collapsible && this.collapsed) {
      const summary = document.createElement('span')
      summary.className = 'cm-live-code-lines-count'
      summary.textContent = this.codeLines === 1
        ? translate('editor.code_block_collapse.one_line', '1 line')
        : translate('editor.code_block_collapse.lines', '{{count}} lines').split('{{count}}').join(String(this.codeLines))
      actions.appendChild(summary)
    }

    if (this.collapsible) {
      const collapse = document.createElement('button')
      const collapseLabel = this.collapsed
        ? translate('editor.code_block_collapse.expand', 'Expand the code block')
        : translate('editor.code_block_collapse.collapse', 'Collapse the code block')
      collapse.type = 'button'
      collapse.className = 'cm-live-code-collapse'
      collapse.tabIndex = -1
      collapse.title = collapseLabel
      collapse.setAttribute('aria-label', collapseLabel)
      collapse.setAttribute('aria-expanded', this.collapsed ? 'false' : 'true')
      const collapseIcons = window.poznoteCodeBlockCollapseIcons
      if (collapseIcons) {
        collapse.innerHTML = this.collapsed ? collapseIcons.closed : collapseIcons.open
      } else {
        const fallbackIcon = document.createElement('i')
        fallbackIcon.className = this.collapsed ? 'lucide lucide-chevron-down' : 'lucide lucide-chevron-up'
        collapse.appendChild(fallbackIcon)
      }
      actions.appendChild(collapse)
    }

    // (hidden by the stylesheet in an editor that does not wrap its own
    // lines, where there is nothing for it to switch: css/markdown.css)
    const wrapIcons = window.poznoteCodeBlockWrapIcons
    const wrap = document.createElement('button')
    const wrapLabel = this.wrapped
      ? translate('editor.code_block_wrap.disable', 'Do not wrap long lines')
      : translate('editor.code_block_wrap.enable', 'Wrap long lines')
    wrap.type = 'button'
    wrap.className = 'cm-live-code-wrap'
    wrap.tabIndex = -1
    wrap.title = wrapLabel
    wrap.setAttribute('aria-label', wrapLabel)
    wrap.setAttribute('aria-pressed', this.wrapped ? 'true' : 'false')
    if (wrapIcons) {
      wrap.innerHTML = this.wrapped ? wrapIcons.on : wrapIcons.off
    } else {
      const fallbackIcon = document.createElement('i')
      fallbackIcon.className = 'lucide lucide-wrap-text'
      wrap.appendChild(fallbackIcon)
    }
    actions.appendChild(wrap)

    const icons = window.poznoteCodeBlockLineNumberIcons
    const lines = document.createElement('button')
    const linesLabel = this.numbered
      ? translate('editor.code_block_line_numbers.hide', 'Hide line numbers')
      : translate('editor.code_block_line_numbers.show', 'Show line numbers')
    lines.type = 'button'
    lines.className = 'cm-live-code-lines'
    lines.tabIndex = -1
    lines.title = linesLabel
    lines.setAttribute('aria-label', linesLabel)
    lines.setAttribute('aria-pressed', this.numbered ? 'true' : 'false')
    if (icons) {
      lines.innerHTML = this.numbered ? icons.on : icons.off
    } else {
      const fallbackIcon = document.createElement('i')
      fallbackIcon.className = 'lucide lucide-list-ordered'
      lines.appendChild(fallbackIcon)
    }
    actions.appendChild(lines)

    const button = document.createElement('button')
    button.type = 'button'
    button.className = 'cm-live-code-copy'
    button.setAttribute('aria-label', 'Copy code to clipboard')
    button.title = 'Copy code'
    button.tabIndex = -1
    // The SVG the preview's copy button draws (js/copy-code-on-focus.js), 14px
    // like its neighbours: the Lucide font icon came out a pixel larger
    const copyIcons = window.poznoteCodeBlockCopyIcons
    if (copyIcons) {
      button.innerHTML = copyIcons.copy
    } else {
      const icon = document.createElement('i')
      icon.className = 'lucide lucide-copy'
      button.appendChild(icon)
    }
    actions.appendChild(button)

    // Then the bin, as on the code blocks of the preview (Ctrl+Z brings the
    // block back)
    const remove = document.createElement('button')
    const removeLabel = translate('editor.code_block_delete.title', 'Delete code block')
    remove.type = 'button'
    remove.className = 'cm-live-code-delete'
    remove.tabIndex = -1
    remove.title = removeLabel
    remove.setAttribute('aria-label', removeLabel)
    if (window.poznoteCodeBlockDeleteIcon) {
      remove.innerHTML = window.poznoteCodeBlockDeleteIcon
    } else {
      const removeIcon = document.createElement('i')
      removeIcon.className = 'lucide lucide-trash-2'
      remove.appendChild(removeIcon)
    }
    actions.appendChild(remove)

    // Every control above is an entry of one "..." menu
    // (js/copy-code-on-focus.js, which presses the button an entry stands
    // for): the buttons stay out of sight and only the menu button and the
    // number of lines of a folded block are on show. Without the menu
    // component on the page, the row of buttons stays as it was.
    const more = typeof window.poznoteCreateCodeBlockMenuToggle === 'function'
      ? window.poznoteCreateCodeBlockMenuToggle('cm-live-code-more')
      : null
    if (more) {
      actions.classList.add('cm-live-code-actions-menu')
      actions.appendChild(more)
    } else {
      label.hidden = true
    }

    return actions
  }

  // The plugin's own mousedown handler does the copying
  ignoreEvent() {
    return false
  }
}

function findFencedCodeAt(state, pos) {
  for (let node = syntaxTree(state).resolveInner(pos, -1); node; node = node.parent) {
    if (node.name === 'FencedCode') return node
  }
  return null
}

// The code of a fenced block as it was meant, for the copy button: in a list
// item or a quote the grammar cuts it into one CodeText per line, so it is
// read line by line, without the quote marks and without the indentation of
// the opening fence (or what the line has of it), as in CommonMark
function fencedCodeText(state, block) {
  const doc = state.doc
  const opening = doc.lineAt(block.from)
  const closed = block.getChildren('CodeMark').length > 1
  const last = doc.lineAt(block.to).number - (closed ? 1 : 0)
  let quotes = 0
  for (let node = block.parent; node; node = node.parent) {
    if (node.name === 'Blockquote') quotes++
  }
  const columnAfter = (text, column) => {
    for (const char of text) column += char === '\t' ? 4 - column % 4 : 1
    return column
  }
  const pastQuotes = (text, mark) => {
    let at = 0
    for (let depth = 0; depth < quotes; depth++) {
      const match = mark.exec(text.slice(at))
      if (!match) break
      at += match[0].length
    }
    return at
  }

  const before = opening.text.slice(0, block.from - opening.from)
  const quoted = pastQuotes(before, /^[^>]*> ?/)
  const start = columnAfter(before.slice(0, quoted), 0)
  const width = columnAfter(before.slice(quoted), start) - start

  const lines = []
  for (let number = opening.number + 1; number <= last; number++) {
    const text = doc.line(number).text
    let at = pastQuotes(text, /^[ \t]*> ?/)
    let column = columnAfter(text.slice(0, at), 0)
    const target = column + width
    while (column < target && (text[at] === ' ' || text[at] === '\t')) {
      column = columnAfter(text[at], column)
      at++
    }
    // A tab that ends past the fence leaves its last columns to the code
    lines.push(' '.repeat(Math.max(0, column - target)) + text.slice(at))
  }
  return lines.join('\n')
}

// The language picker the preview uses (js/code-block-language.js), for the
// fence of a block: from its badge, or from the label entry of its "..." menu
function openCodeLanguagePicker(view, block) {
  if (typeof window.openCodeBlockLanguageModal !== 'function') return
  const info = block.getChild('CodeInfo')
  const blockFrom = block.from
  window.openCodeBlockLanguageModal({
    language: info ? view.state.doc.sliceString(info.from, info.to).trim() : '',
    // The block is looked up again: the modal stayed open for a while
    apply(language) {
      const current = findFencedCodeAt(view.state, Math.min(blockFrom + 1, view.state.doc.length))
      if (!current) return
      const currentInfo = current.getChild('CodeInfo')
      const opening = current.getChild('CodeMark')
      const from = currentInfo ? currentInfo.from : (opening ? opening.to : current.from)
      const to = currentInfo ? currentInfo.to : from
      view.dispatch({ changes: { from, to, insert: language }, userEvent: 'input' })
      // Back from the modal, so that Ctrl+Z reaches the change
      view.focus()
    }
  })
}

// The pictures of the note as the preview lists them (js/markdown-source.js):
// index, place in the source, border and width. Kept per document, which the
// editor replaces on every change.
const renderedImagesCache = new WeakMap()

function getRenderedImages(doc) {
  if (typeof window._mdListRenderedMarkdownImages !== 'function') return null
  let images = renderedImagesCache.get(doc)
  if (!images) {
    images = new Map()
    try {
      window._mdListRenderedMarkdownImages(doc.toString()).forEach(image => images.set(image.from, image))
    } catch (error) {
      images = new Map()
    }
    renderedImagesCache.set(doc, images)
  }
  return images
}

// `source` is the picture as the preview knows it, when it does: the widget
// then carries the same data-markdown-image-index, border class and width, and
// the image menu (js/note-image-menu.js) resizes, borders and deletes it
// through the source as it does in the preview.
class ImageWidget extends WidgetType {
  constructor(src, alt, source) {
    super()
    this.src = src
    this.alt = alt
    this.source = source || null
  }

  eq(other) {
    const a = this.source
    const b = other.source
    return other.src === this.src && other.alt === this.alt && !!a === !!b &&
      (!a || (a.index === b.index && a.borderClass === b.borderClass && a.width === b.width && a.title === b.title))
  }

  toDOM(view) {
    // A wrapper of its own: the resize handle is added next to the picture,
    // which must not happen among the children of an editor line
    const wrapper = document.createElement('span')
    wrapper.className = 'cm-live-image-wrap'
    wrapper.setAttribute('contenteditable', 'false')

    const image = document.createElement('img')
    image.className = 'cm-live-image'
    image.alt = this.alt
    image.title = (this.source && this.source.title) || this.alt
    image.draggable = false
    if (this.source) {
      image.setAttribute('data-markdown-image-index', String(this.source.index))
      if (this.source.borderClass) image.classList.add(this.source.borderClass)
      if (this.source.width) {
        image.setAttribute('width', String(this.source.width))
        image.style.width = this.source.width + 'px'
      }
    }
    // The line grows once the picture is in: let the editor measure it again.
    image.addEventListener('load', () => view.requestMeasure())
    image.addEventListener('error', () => view.requestMeasure())
    image.src = this.src
    wrapper.appendChild(image)
    return wrapper
  }

  // A new border or width keeps the picture already loaded: a fresh <img>
  // has no height until it loads, the lines below jumped meanwhile
  updateDOM(dom) {
    const image = dom.querySelector('img.cm-live-image')
    if (!image || image.getAttribute('src') !== this.src) return false

    image.alt = this.alt
    image.title = (this.source && this.source.title) || this.alt
    image.classList.remove('img-with-border', 'img-with-border-no-padding')
    image.removeAttribute('data-markdown-image-index')
    image.removeAttribute('width')
    image.style.width = ''
    if (this.source) {
      image.setAttribute('data-markdown-image-index', String(this.source.index))
      if (this.source.borderClass) image.classList.add(this.source.borderClass)
      if (this.source.width) {
        image.setAttribute('width', String(this.source.width))
        image.style.width = this.source.width + 'px'
      }
    }
    return true
  }

  ignoreEvent() {
    return false
  }
}

function buildLivePreviewDecorations(view, armedPair, pendingFormat) {
  const { state } = view
  const doc = state.doc
  const selection = state.selection.ranges
  const tree = syntaxTree(state)
  const decorations = []
  // The lines of each fenced code block, wrapped in one element
  // (codeBlockWrapper), and the block wrappers that hold the margin above a
  // block drawing on its first line (blockGapWrapper)
  const codeBlocks = []
  // The first line of each fenced code block drawn in a frame
  const framedCodeLines = new Set()
  const indentedListLines = new Set()

  // Nothing is revealed while the editor is not the one being typed in
  const focused = view.hasFocus
  // The two live views of the note's view button (js/markdown-view-modes.js),
  // told apart by <body data-markdown-live-syntax>, the account's
  // markdown_live_show_syntax setting. "Live preview" ('1'): the syntax comes
  // back under the caret. "Rich text" ('0'): it never does, and what is
  // written is formatted from the toolbar, the shortcuts and the menus. A formula has no other way of being edited
  // than its source, so it keeps coming back either way (touchesContent).
  const revealSyntax = !!document.body && document.body.getAttribute('data-markdown-live-syntax') === '1'
  const touchesContent = (from, to) => focused && selection.some(range => range.from <= to && range.to >= from)
  const touches = (from, to) => revealSyntax && touchesContent(from, to)
  const touchesLines = (from, to) => touches(doc.lineAt(from).from, doc.lineAt(to).to)
  // Rich text: the empty pair of markers a formatting command just wrote
  // around the caret, see findEmptyMarkerPair()
  const emptyPair = revealSyntax ? null : (armedPair || null)
  const holdsEmptyPair = node => !!emptyPair && doc.lineAt(node.from).number <= emptyPair.line && doc.lineAt(node.to).number >= emptyPair.line
  // Syntax that comes back under the caret is taken out of the line (a
  // replace decoration). Syntax that never comes back stays in the line,
  // squeezed to nothing by CSS: Firefox cannot hold a caret next to an
  // uneditable inline element, and the arrow keys stuck in front of a bold
  // word when the markers were replaced.
  // atomicTo widens what the caret steps over as one piece beyond what is
  // hidden: an escaped character goes with its backslash, or the caret could
  // stop between the two and typing there would split the pair.
  const neverShown = []
  const hide = (from, to, atomicTo) => {
    if (to <= from) return
    if (revealSyntax) {
      decorations.push(hiddenMarker.range(from, to))
    } else {
      // A marker that ends its line (the closing ` of inline code, ** of bold
      // typed last) keeps a place in the layout, at a size of nothing: taken
      // out of it, the browser had no "after the marker" left to put the
      // caret in, and there was no way to type past the end of the code
      const marker = to === doc.lineAt(to).to ? squeezedTailMarker : squeezedMarker
      decorations.push(marker.range(from, to))
      neverShown.push(squeezedMarker.range(from, Math.max(to, atomicTo || 0)))
    }
  }
  const skipSpaces = pos => {
    while (pos < doc.length && /[ \t]/.test(doc.sliceString(pos, pos + 1))) pos++
    return pos
  }
  const isInsideCode = pos => {
    for (let node = tree.resolveInner(pos, 1); node; node = node.parent) {
      if (CODE_CONTEXT_NODES.includes(node.name)) return true
    }
    return false
  }

  // Narrower than isInsideCode(): the grammar reads a line of HTML as an HTML
  // block, which is exactly what an aligned paragraph is
  const isInsideCodeBlock = pos => {
    for (let node = tree.resolveInner(pos, 1); node; node = node.parent) {
      if (node.name === 'FencedCode' || node.name === 'CodeBlock') return true
    }
    return false
  }

  function decorateHeading(node, level) {
    const lastLine = doc.lineAt(node.to)
    for (let line = doc.lineAt(node.from); ; line = doc.line(line.number + 1)) {
      decorations.push(HEADING_LINE_DECORATIONS[level - 1].range(line.from))
      if (line.number >= lastLine.number) break
    }

    // Rich text: a heading just inserted from a menu is a line with nothing
    // to see on it, its "## " being hidden. A placeholder at the heading's
    // size says where the title goes, until the first character is typed.
    if (!revealSyntax && !/[^#\s]/.test(doc.sliceString(node.from, node.to))) {
      const fallback = 'Heading ' + level
      const label = typeof window.t === 'function' ? window.t('slash_menu.heading_' + level, null, fallback) : fallback
      decorations.push(Decoration.line({
        class: 'cm-live-heading-empty',
        attributes: { 'data-placeholder': label }
      }).range(doc.lineAt(node.from).from))
    }
  }

  function decorateLink(node) {
    // A link drawn as an attachment card: the whole line is the card's widget
    // (decorateMedia), nothing to decorate inside it
    if (attachmentLinksAsCards()) {
      const line = doc.lineAt(node.from)
      if (ATTACHMENT_LINK_LINE_REGEX.test(line.text) && !touchesLines(line.from, line.to)) return
    }
    const marks = node.node.getChildren('LinkMark')
    const url = node.node.getChild('URL')
    if (marks.length < 4 || !url) return
    const textFrom = marks[0].to
    const textTo = marks[1].from
    if (textTo <= textFrom || !doc.sliceString(textFrom, textTo).trim()) return

    const href = doc.sliceString(url.from, url.to)
    decorations.push(Decoration.mark({
      class: 'cm-live-link',
      attributes: isSafeUrl(href) ? { 'data-live-href': href } : {}
    }).range(textFrom, textTo))

    if (!touches(node.from, node.to)) {
      hide(marks[0].from, marks[0].to)
      hide(marks[1].from, node.to)
    }
  }

  // Returns true when the image was swapped for the picture.
  function decorateImage(node) {
    const url = node.node.getChild('URL')
    if (!url) return false
    const src = doc.sliceString(url.from, url.to)
    if (!isSafeImageUrl(src)) return false

    // As the preview lists it: with its {width=... .img-with-border} block,
    // which is part of the picture and goes with it
    const images = getRenderedImages(doc)
    const source = images ? images.get(node.from) : null
    const to = source ? Math.max(source.to, node.to) : node.to
    if (touches(node.from, to)) return false

    const marks = node.node.getChildren('LinkMark')
    const alt = marks.length >= 2 ? doc.sliceString(marks[0].to, marks[1].from) : ''
    decorations.push(Decoration.replace({ widget: new ImageWidget(src, alt, source) }).range(node.from, to))
    return true
  }

  // <u>, <span style> and ==highlight== are not part of the Markdown grammar:
  // they are paired here, one line at a time. Other tags stay as text, which
  // is also how the preview shows them.
  // keepSource: a row of a table shown as its source. The text keeps its
  // colour, but the tags stay in sight: the row is monospace text whose pipes
  // line up, and hiding 50 characters of tag pulled the rest of the row out
  // of its column (#1781).
  function decorateInlineHtml(line, keepSource) {
    const text = line.text
    if (text.indexOf('<') === -1 && text.indexOf('==') === -1) return
    // A line of a plain code block: its <u> and <span style> are formatting,
    // its highlights are drawn with its other markers (decoratePlainCode)
    const plainCode = !keepSource && !!plainCodeBlockOfLine(state, line)

    if (!keepSource && text.indexOf('<') !== -1) {
      const breakRegex = /<br\s*\/?>/gi
      let match
      while ((match = breakRegex.exec(text))) {
        const from = line.from + match.index
        const to = from + match[0].length
        if (isInsideCode(from) || touches(from, to)) continue
        hide(from, to)
        decorations.push(lineBreakDecoration.range(to))
      }
    }

    if (text.indexOf('<') !== -1) {
      const tagRegex = /<(\/?)(u|span)\b([^<>]*)>/gi
      const open = []
      let match
      while ((match = tagRegex.exec(text))) {
        const from = line.from + match.index
        const to = from + match[0].length
        const name = match[2].toLowerCase()
        if (!plainCode && isInsideCode(from)) continue

        if (!match[1]) {
          open.push({ name, from, to, attrs: match[3] })
          continue
        }

        let index = open.length - 1
        while (index >= 0 && open[index].name !== name) index--
        if (index < 0) continue
        const opening = open[index]
        open.length = index

        let decoration = null
        if (name === 'span') {
          const styleMatch = /\bstyle\s*=\s*(["'])(.*?)\1/i.exec(opening.attrs)
          const style = styleMatch ? sanitizeSpanStyle(styleMatch[2]) : ''
          if (!style) continue
          decoration = Decoration.mark({ attributes: { style } })
        } else {
          decoration = underlineDecoration
        }

        if (from > opening.to) decorations.push(decoration.range(opening.to, from))
        // An empty pair just written around the caret is handled as one, below
        if (emptyPair && opening.from === emptyPair.from) continue
        if (!keepSource && !touches(opening.from, to)) {
          hide(opening.from, opening.to)
          hide(from, to)
        }
      }
    }

    if (!plainCode && text.indexOf('==') !== -1) {
      const highlightRegex = /==(?=\S)([^\n]*?\S)==/g
      let match
      while ((match = highlightRegex.exec(text))) {
        const from = line.from + match.index
        const to = from + match[0].length
        if (isInsideCode(from)) continue
        decorations.push(highlightDecoration.range(from + 2, to - 2))
        if (!keepSource && !touches(from, to)) {
          hide(from, from + 2)
          hide(to - 2, to)
        }
      }
    }
  }

  // Bold, italic, strikethrough and highlight in a line of a plain code
  // block (plainCodeMarkerPieces), drawn as in a paragraph: the markers go
  // out of sight, and in Live preview come back under the caret
  function decoratePlainCode(line) {
    if (!/[*~=]/.test(line.text) || !plainCodeBlockOfLine(state, line)) return
    for (const piece of plainCodeMarkerPieces(line.text)) {
      const from = line.from + piece.from
      const to = line.from + piece.to
      const openTo = line.from + piece.openTo
      const closeFrom = line.from + piece.closeFrom
      if (closeFrom > openTo) decorations.push(PLAIN_CODE_DECORATIONS[piece.kind].range(openTo, closeFrom))
      if (emptyPair && from === emptyPair.from) continue
      if (!touches(from, to)) {
        hide(from, openTo)
        hide(closeFrom, to)
      }
    }
  }

  function decorateFencedCode(node) {
    const firstLine = doc.lineAt(node.from)
    const lastLine = doc.lineAt(node.to)
    if (lastLine.number === firstLine.number) return

    const marks = node.node.getChildren('CodeMark')
    const closing = marks.length > 1 ? marks[marks.length - 1] : null
    const closed = !!closing && closing.from >= lastLine.from
    const info = node.node.getChild('CodeInfo')
    const language = info ? doc.sliceString(info.from, info.to).trim().split(/\s+/)[0] : ''

    const numbered = areCodeLineNumbersOn(state, node.from, language)
    const lastCodeLine = closed ? lastLine.number - 1 : lastLine.number
    const codeLines = Math.max(0, lastCodeLine - firstLine.number)
    const digits = String(Math.max(1, codeLines)).length

    // Folded: the lines past the first few are flattened. A selection inside
    // the block brings them back, as a folded toggle gives its body back,
    // which is also how a folded block is edited. touchesContent, not
    // touchesLines: in rich text no syntax ever comes back under the caret,
    // and the caret must never land on a line of no height.
    const shownLines = collapsedCodeLines()
    const collapsible = canCollapseCodeBlock(codeLines)
    const collapsed = collapsible && isCodeCollapsed(state, node.from)
    // The chevron keeps saying "folded" while a selection reveals the block,
    // as a folded toggle keeps its closed triangle: that is the state the
    // block goes back to, and the one the chevron would undo.
    const revealed = collapsed && touchesContent(firstLine.from, lastLine.to)

    for (let line = firstLine; ; line = doc.line(line.number + 1)) {
      decorations.push(codeLineDecoration.range(line.from))
      if (collapsed && !revealed && line.number > firstLine.number + shownLines && line.number <= lastCodeLine) {
        decorations.push(codeFoldedLineDecoration.range(line.from))
      }
      if (numbered && line.number > firstLine.number && line.number <= lastCodeLine) {
        decorations.push(Decoration.line({
          class: 'cm-live-code-numbered',
          attributes: {
            'data-code-line': String(line.number - firstLine.number),
            style: '--cm-live-code-digits:' + digits + 'ch'
          }
        }).range(line.from))
      }
      if (line.number >= lastLine.number) break
    }
    decorations.push(codeOpenLineDecoration.range(firstLine.from))
    decorations.push(codeCloseLineDecoration.range(lastLine.from))
    // (a wrapper takes the lines that start in its range, both ends included:
    // up to the end of the last line, or the line after it is taken too)
    const wrapChoice = codeWrapChoice(state, node.from)
    const blockWrapper = wrapChoice === null ? codeBlockWrapper : (wrapChoice ? codeBlockWrapperWrap : codeBlockWrapperNoWrap)
    codeBlocks.push(blockWrapper.range(firstLine.from, lastLine.to))
    framedCodeLines.add(firstLine.number)
    decorations.push(Decoration.widget({
      widget: new CodeActionsWidget(numbered, collapsible, collapsed, codeLines, isCodeWrapOn(state, node.from), !!language),
      side: 1
    }).range(firstLine.to))

    if (touchesLines(node.from, node.to)) return
    // A bare block has no badge on its opening line: the line is lower, the
    // code nearer the top of the frame, as in the preview (css/code-blocks.css).
    // Not in a block that scrolls sideways: its first line would run under the
    // buttons of the corner, so the code starts under them, as in a labelled
    // block, and needs no float beside them.
    const bareAndWrapped = !language && isCodeWrapOn(state, node.from)
    if (bareAndWrapped) decorations.push(codeOpenBareLineDecoration.range(firstLine.from))
    if (bareAndWrapped && firstLine.number < lastCodeLine && !(collapsed && !revealed && shownLines < 1)) {
      decorations.push(codeCornerGapDecoration.range(doc.line(firstLine.number + 1).from))
    }
    if (firstLine.to > node.from) {
      decorations.push(Decoration.replace({ widget: new CodeLanguageWidget(language) }).range(node.from, firstLine.to))
    }
    if (closed) hide(closing.from, lastLine.to)
  }

  // Returns true when the quote is a callout, which then gets its own look
  function decorateCallout(node) {
    const parent = node.node.parent
    if (parent && parent.name === 'Blockquote') return false

    const firstLine = doc.lineAt(node.from)
    const prefix = /^\s*>\s?/.exec(firstLine.text)
    if (!prefix) return false
    const content = firstLine.text.slice(prefix[0].length)
    const callout = parseCalloutHeader(content)
    if (!callout) return false

    const typeClass = KNOWN_CALLOUT_TYPES.includes(callout.type) ? ' cm-live-callout-' + callout.type : ''
    const lineDecoration = Decoration.line({ class: 'cm-live-callout' + typeClass })
    const lastLine = doc.lineAt(node.to)
    for (let line = firstLine; ; line = doc.line(line.number + 1)) {
      decorations.push(lineDecoration.range(line.from))
      if (line.number >= lastLine.number) break
    }

    const contentFrom = firstLine.from + prefix[0].length
    const bracket = /^\s*\[![A-Za-z][A-Za-z0-9_-]*\][+-]?[ \t]*/.exec(content)
    if (bracket) {
      const bracketTo = contentFrom + bracket[0].length
      // A title of its own follows the marker: it stays as text, in the colour
      if (callout.customTitle && firstLine.to > bracketTo) {
        decorations.push(calloutTitleDecoration.range(bracketTo, firstLine.to))
      }
      if (!touchesLines(firstLine.from, firstLine.to)) {
        decorations.push(Decoration.replace({
          widget: new CalloutTitleWidget(callout.type, callout.customTitle ? '' : getCalloutTitle(callout.type))
        }).range(contentFrom, bracketTo))
      }
      return true
    }

    // "Tip", "**Tip**", "Tip: text": the word is the title, the icon goes ahead
    const word = /^(\s*)((?:\*\*|__)?(?:Note|Tip|Important|Warning|Caution)(?:\*\*|__)?)/i.exec(content)
    if (word) {
      const wordFrom = contentFrom + word[1].length
      decorations.push(Decoration.widget({ widget: new CalloutTitleWidget(callout.type, ''), side: -1 }).range(wordFrom))
      decorations.push(calloutTitleDecoration.range(wordFrom, wordFrom + word[2].length))
    }
    return true
  }

  // <details> blocks: the tags give way to a title with its triangle, and a
  // folded block hides its body. Everything comes back as text while the
  // caret is in the block, which is also how a folded one is edited.
  function decorateToggles(visibleFrom, visibleTo) {
    getToggles(doc).forEach(toggle => {
      const first = doc.line(toggle.firstLine)
      const last = doc.line(toggle.lastLine)
      if (last.to < visibleFrom || first.from > visibleTo) return
      if (touches(first.from, last.to)) return

      const isOpen = isToggleOpen(state, toggle)
      if (isOpen && toggle.lastLine > toggle.summaryLine && !wrappedToggles.has(toggle.from)) {
        wrappedToggles.add(toggle.from)
        codeBlocks.push(toggleBodyWrapper.range(doc.line(toggle.summaryLine + 1).from, last.to))
      }
      for (let number = toggle.firstLine; number <= toggle.lastLine; number++) {
        const line = doc.line(number)
        if (line.to < visibleFrom || line.from > visibleTo) continue
        if (decoratedToggleLines.has(number)) continue
        decoratedToggleLines.add(number)

        const text = line.text
        const tagRegex = /<\/?(?:details|summary)\b[^>]*>/gi
        let rest = text
        let match
        const tags = []
        while ((match = tagRegex.exec(text))) {
          tags.push([line.from + match.index, line.from + match.index + match[0].length])
          rest = rest.replace(match[0], '')
        }
        // Rich text, a title with no text yet: its tags are all the line
        // holds, so the caret had nowhere to be drawn and was lost when it
        // reached the title. Like an empty aligned line, the tags keep a
        // place in the layout, with a strut before </summary> for the caret.
        const closeTag = number === toggle.summaryLine && !toggle.implicitTitle && !revealSyntax && !rest.trim()
          ? /<\/summary\s*>/i.exec(text) : null
        if (closeTag) {
          const strutAt = line.from + closeTag.index
          tags.forEach(([from, to]) => {
            decorations.push(emptyPairMarker.range(from, to))
            neverShown.push(squeezedMarker.range(from, to))
          })
          decorations.push(Decoration.widget({ widget: new EmptyPairWidget('toggle', ''), side: 1 }).range(strutAt))
        } else {
          tags.forEach(([from, to]) => hide(from, to))
        }

        if (number === toggle.summaryLine) {
          if (toggle.implicitTitle && !rest.trim()) decorations.push(toggleDefaultTitleDecoration.range(line.to))
          const level = toggle.implicitTitle ? 0 : toggleHeadingLevel(doc, toggle)
          const header = level
            ? Decoration.line({ class: 'cm-live-toggle-header cm-live-toggle-h' + level + (isOpen ? ' cm-live-toggle-open' : '') })
            : (isOpen ? toggleHeaderOpenDecoration : toggleHeaderClosedDecoration)
          decorations.push(header.range(line.from))
        } else if (!rest.trim() && (number === toggle.firstLine || number === toggle.lastLine)) {
          // Nothing left on the line of <details> or </details>
          decorations.push(toggleEdgeLineDecoration.range(line.from))
        } else if (!rest.trim() && (number === toggle.summaryLine + 1 || number === toggle.lastLine - 1)) {
          // The blank line a Markdown parser wants between the title and the
          // body, and the one before the closing tag: they separate nothing
          // on the page, and the rendered preview leaves no gap for them
          decorations.push(toggleEdgeLineDecoration.range(line.from))
        } else if (!isOpen && number > toggle.summaryLine) {
          decorations.push(toggleFoldedLineDecoration.range(line.from))
        } else if (number > toggle.summaryLine) {
          decorations.push(toggleBodyLineDecoration.range(line.from))
        }
      }
    })
  }

  // <p align="...">text</p>: the line takes the alignment, and the tags
  // step aside until the caret comes to the line
  function decorateAlignment(line) {
    if (line.text.indexOf('align') === -1) return
    const match = ALIGNED_LINE_REGEX.exec(line.text)
    if (!match || isInsideCodeBlock(line.from)) return

    decorations.push(ALIGN_LINE_DECORATIONS[match[2].toLowerCase()].range(line.from))
    if (touchesLines(line.from, line.to)) return
    // Rich text, a line just aligned with nothing on it yet: its two tags are
    // all it holds. Like an empty pair of markers they keep a place in the
    // layout, with a strut between them for the caret to be drawn against.
    if (!revealSyntax && !match[3]) {
      const middle = line.from + match[1].length
      decorations.push(emptyPairMarker.range(line.from, middle))
      decorations.push(Decoration.widget({ widget: new EmptyPairWidget('align', ''), side: 1 }).range(middle))
      if (line.to > middle) decorations.push(emptyPairMarker.range(middle, line.to))
      neverShown.push(squeezedMarker.range(line.from, middle))
      if (line.to > middle) neverShown.push(squeezedMarker.range(middle, line.to))
      return
    }
    hide(line.from, line.from + match[1].length)
    hide(line.to - match[4].length, line.to)
  }

  function decorateMedia(line) {
    const attachmentLink = attachmentLinksAsCards() && ATTACHMENT_LINK_LINE_REGEX.test(line.text)
    const noteEmbed = isNoteEmbedLine(line.text)
    if (!attachmentLink && !noteEmbed && line.text.indexOf('<') === -1) return
    if (!attachmentLink && !noteEmbed && !MEDIA_LINE_REGEX.test(line.text) && !TASKLIST_EMBED_LINE_REGEX.test(line.text) &&
      !ATTACHMENT_CARD_LINE_REGEX.test(line.text)) return
    if (isInsideCodeBlock(line.from) || touchesLines(line.from, line.to)) return
    if (!renderMediaLine(line.text)) return
    decorations.push(Decoration.replace({ widget: new MediaWidget(line.text) }).range(line.from, line.to))
  }

  // $...$ and a $$...$$ that fits on one line; a display formula spread over
  // several lines is a block (renderedBlocksField)
  function decorateMath(line) {
    const text = line.text
    if (text.indexOf('$') === -1) return
    const taken = []

    const collect = (regex, display) => {
      regex.lastIndex = 0
      let match
      while ((match = regex.exec(text))) {
        const from = line.from + match.index
        const to = from + match[0].length
        if (taken.some(range => from < range.to && to > range.from)) continue
        if (isInsideCode(from)) continue
        taken.push({ from, to })
        if (touchesContent(from, to)) continue
        decorations.push(Decoration.replace({ widget: new MathWidget(display, match[1].trim()) }).range(from, to))
      }
    }

    collect(DISPLAY_MATH_REGEX, true)
    collect(INLINE_MATH_REGEX, false)
  }

  // A bare address in the text, and one between angle brackets: links, as
  // the preview makes of them (linkifyPlainUrls in js/markdown-parser.js, the
  // same rule: after a space or a bracket, or the emphasis markers that open
  // a word there (~~https://x.y~~, **https://x.y**), without the punctuation
  // or the markers that end it). The address stays as it is written; it is followed on a
  // click like any other link.
  function decorateBareUrls(line) {
    const text = line.text
    if (text.indexOf('http') === -1) return
    const urlRegex = /((?:^|[\s(])[*_~]*)((?:https?:\/\/)[^\s<]+)/g
    let match
    while ((match = urlRegex.exec(text))) {
      let url = match[2]
      // (a ")" that closes a "(" of the address is part of it:
      // https://en.wikipedia.org/wiki/Foo_(bar), #1700)
      while (/[),.;!?*_~]$/.test(url)) {
        if (url.endsWith(')') && (url.match(/\)/g) || []).length <= (url.match(/\(/g) || []).length) break
        url = url.slice(0, -1)
      }
      if (!url) continue
      const from = line.from + match.index + match[1].length
      const to = from + url.length
      if (isInsideCode(from)) continue
      let inLink = false
      for (let node = tree.resolveInner(from, 1); node; node = node.parent) {
        if (node.name === 'Link' || node.name === 'Image' || node.name === 'Autolink' || node.name === 'HTMLTag') inLink = true
      }
      if (inLink || !isSafeUrl(url)) continue
      decorations.push(Decoration.mark({ class: 'cm-live-link', attributes: { 'data-live-href': url } }).range(from, to))
    }
  }

  // [[Title]]: the title reads as a link to the note of that name, struck
  // through when there is none (a click then offers to create it). In a
  // table shown as its source, the brackets stay (keepSource, see above).
  function decorateNoteReferences(line, keepSource) {
    const text = line.text
    if (text.indexOf('[[') === -1) return
    NOTE_REFERENCE_REGEX.lastIndex = 0
    let match
    while ((match = NOTE_REFERENCE_REGEX.exec(text))) {
      const title = match[1].trim()
      const from = line.from + match.index
      const to = from + match[0].length
      if (!title || text.charAt(match.index - 1) === '\\' || isInsideCode(from)) continue
      let skipped = false
      for (let node = tree.resolveInner(from + 2, 1); node; node = node.parent) {
        if (node.name === 'Image' || node.name === 'Autolink' || node.name === 'HTMLTag' || node.name === 'URL') skipped = true
        // "[[text]](url)" is a link whose text is "[text]"
        if (node.name === 'Link' && node.getChild('URL')) skipped = true
      }
      if (skipped) continue

      // Not asked while the caret is in it: every letter typed would be a
      // request of its own
      const reference = lookupNoteReference(view, title, !touchesContent(from, to))
      let mark
      if (reference && reference.status === 'missing') {
        mark = Decoration.mark({ class: 'cm-live-note-missing', attributes: { 'data-live-missing-note': title } })
      } else if (reference && reference.status === 'found') {
        mark = Decoration.mark({ class: 'cm-live-link', attributes: { 'data-live-href': 'index.php?note=' + reference.id } })
      } else {
        mark = Decoration.mark({ class: 'cm-live-link' })
      }
      decorations.push(mark.range(from + 2, to - 2))
      if (!keepSource && !touches(from, to)) {
        hide(from, from + 2)
        hide(to - 2, to)
      }
    }
  }

  const decoratedToggleLines = new Set()
  // (a toggle seen from two visible ranges gets one body wrapper)
  const wrappedToggles = new Set()
  let lastHtmlLine = -1
  // The lines that are drawn as a table (renderedBlocksField) while the caret
  // is away, and are its source while it is in it. As source, nothing in
  // them may change width: the Markdown inside a cell is left raw already
  // (the Table node is not entered below), the per-line pieces follow.
  const tableBlocks = getRenderedBlocks(doc).filter(block => block.kind === 'table')
  const tableFrom = block => block.widthsFrom === undefined ? block.from : block.widthsFrom
  const isTableLine = line => tableBlocks.some(block => line.from >= tableFrom(block) && line.from <= block.to)

  // The space between blocks, as the preview lays it out (the preview's
  // parser, js/markdown-parser.js, and css/markdown.css): a blank line is no
  // line there but the margin between the two blocks it separates, the larger
  // of the two since vertical margins collapse, and two blocks with no blank
  // line between them get the same margin. Each line is told what it is part
  // of; css/markdown.css turns that into heights. A line keeps its kind
  // wherever the caret is, so nothing moves when the syntax comes back.
  const toggleList = getToggles(doc)
  const spacingCache = new Map()
  // The empty line the caret is on is laid out as the line of text it
  // becomes at the first letter (#1869). As a blank line it was only the
  // margin between its two blocks, the caret drew at the top of that margin,
  // right under a heading, and the first letter jumped a line lower. The
  // typing filters decide what the letter becomes: next to a table or a
  // quote it goes behind an empty line of its own (separated, the space of
  // that empty line is the same margin); elsewhere it continues a paragraph
  // or a list item right above it, and the paragraph right below joins it.
  // Only once the person has placed the caret, and for one plain caret.
  const typingLine = (() => {
    const ranges = placedSelectionRanges(state)
    if (ranges.length !== 1 || !ranges[0].empty) return null
    const line = doc.lineAt(ranges[0].head)
    if (line.text.trim()) return null
    const separated = !!(tableNeighbourInsert(state, line.from, 'x') || quoteNeighbourInsert(state, line.from, 'x') || listNeighbourInsert(state, line.from, 'x'))
    // Of the empty lines that open the note, each is a line of its own and
    // the block under them keeps no space: the same with the caret on one of
    // them until a letter is typed, or a click there moved the whole note
    let opens = line.number < doc.lines
    for (let number = line.number; opens && number >= 1; number--) opens = !doc.line(number).text.trim()
    return { number: line.number, separated, opens, tight: opens || caretOnSecondEmptyLine(state, line.number) }
  })()
  function typedLineKind(line) {
    if (!typingLine.separated && line.number > 1) {
      const above = spacingKindOf(line.number - 1)
      if (above.kind === 'p' || above.kind === 'list') {
        return { kind: above.kind, from: above.from, to: above.to }
      }
    }
    return { kind: 'p', from: line.from, to: line.to, separated: typingLine.separated }
  }
  // A paragraph starting right under the typed line becomes part of what
  // the typed line is part of (its paragraph, or the list item it continues)
  function joinedBelowKind(number, info) {
    if (!typingLine || typingLine.separated || info.kind !== 'p' || typingLine.number >= doc.lines) return info
    if (info.from !== doc.line(typingLine.number + 1).from || number <= typingLine.number) return info
    const typed = spacingKindOf(typingLine.number)
    return { kind: typed.kind, from: typed.from, to: typed.to }
  }
  function spacingKindOf(number) {
    let info = spacingCache.get(number)
    if (info) return info
    const line = doc.line(number)
    info = { kind: 'p', from: line.from, to: line.to }
    const toggle = toggleList.find(candidate => number >= candidate.firstLine && number <= candidate.lastLine)
    if (toggle) {
      info = { kind: 'toggle', from: doc.line(toggle.firstLine).from, to: doc.line(toggle.lastLine).to }
    } else if (isTableLine(line)) {
      const block = tableBlocks.find(candidate => line.from >= tableFrom(candidate) && line.from <= candidate.to)
      info = { kind: 'table', from: tableFrom(block), to: block.to }
    } else {
      const indent = /^\s*/.exec(line.text)[0].length
      let node = tree.resolveInner(Math.min(line.from + indent, line.to), 1)
      while (node.parent && node.parent.parent) node = node.parent
      const top = node.parent ? node : null
      const blank = !line.text.trim()
      if (top && (top.name === 'FencedCode' || top.name === 'CodeBlock') && (!blank || (line.from > top.from && line.to < top.to))) {
        info = { kind: 'code', from: top.from, to: top.to }
      } else if (blank) {
        info = typingLine && typingLine.number === number
          ? typedLineKind(line)
          : { kind: 'blank', from: line.from, to: line.to }
      } else if (top) {
        const heading = /^ATXHeading([1-6])$/.exec(top.name)
        let kind = heading ? 'h' + heading[1] : (SPACING_NODE_KINDS[top.name] || 'p')
        if (kind === 'quote') {
          const firstText = doc.lineAt(top.from).text.replace(/^\s*>\s?/, '')
          if (parseCalloutHeader(firstText)) kind = 'callout'
        }
        info = { kind, from: top.from, to: top.to }
        // A card, a player, an embed: a block of its own in the preview, even
        // with text on the next line (each card of a run is one)
        if (kind === 'p' && isBlockOfItsOwnLine(line.text)) {
          info = { kind: 'card', from: line.from, to: line.to }
        }
        if (kind === 'list') info.task = TASK_ITEM_LINE_REGEX.test(line.text)
      }
    }
    info = joinedBelowKind(number, info)
    spacingCache.set(number, info)
    return info
  }
  // The nearest line above or below that is not blank (a few hundred lines
  // at most: past that the margin is a guess nobody will see)
  function spacingNeighbour(number, step) {
    for (let n = number + step, seen = 0; n >= 1 && n <= doc.lines && seen < 400; n += step, seen++) {
      const info = spacingKindOf(n)
      if (info.kind !== 'blank') return info
    }
    return null
  }
  const sameBlock = (a, b) => a.from === b.from && a.to === b.to
  // A block whose first line draws something: its margin goes on a wrapper
  // around it (blockGapWrapper). An indented code block, or a fence not
  // drawn as a frame, draws nothing and keeps the padding.
  function drawsOnFirstLine(info, number) {
    if (info.kind === 'code') return framedCodeLines.has(number)
    return info.kind === 'quote' || info.kind === 'callout' || info.kind === 'hr'
  }
  function decorateSpacing(from, to) {
    const last = doc.lineAt(to).number
    for (let number = doc.lineAt(from).number; number <= last; number++) {
      const info = spacingKindOf(number)
      if (info.kind === 'toggle' || info.kind === 'table') continue
      const previous = number > 1 ? spacingKindOf(number - 1) : null
      const classes = []
      if (info.kind === 'blank') {
        const above = spacingNeighbour(number, -1)
        const below = spacingNeighbour(typingLine && typingLine.tight && !typingLine.opens && number === typingLine.number - 1 ? number + 1 : number, 1)
        // A second blank line in a row is an empty paragraph of the
        // preview (p.blank-line), and so is one before the first block
        // or after the last
        if (!above || !below || (previous && previous.kind === 'blank') || (typingLine && typingLine.opens && number === typingLine.number + 1)) {
          classes.push('cm-live-gap-extra')
        } else {
          classes.push('cm-live-gap', 'cm-live-gap-a-' + above.kind, 'cm-live-gap-b-' + below.kind)
        }
      } else {
        const tight = typingLine && typingLine.tight && number === typingLine.number + 1
        if (previous && previous.kind !== 'blank' && !sameBlock(previous, info) && !tight) {
          if (drawsOnFirstLine(info, number)) {
            const line = doc.line(number)
            const lastLine = doc.lineAt(Math.max(line.from, info.to))
            codeBlocks.push(blockGapWrapper(previous.kind, info.kind).range(line.from, lastLine.to))
          } else {
            classes.push('cm-live-gap-top', 'cm-live-gap-a-' + previous.kind, 'cm-live-gap-b-' + info.kind)
          }
        }
        // Typed right above a table, the text goes behind an empty line that
        // keeps it apart from the table (tableNeighbourInsert), and the
        // table, with no class of its own, takes no margin
        if (info.separated && !typingLine.tight && number < doc.lines && spacingKindOf(number + 1).kind === 'table') {
          classes.push('cm-live-gap-below-table')
        }
        if (info.kind === 'list') {
          classes.push('cm-live-list')
          // A line with a continuation line under it: the two are one item
          // of the preview, a line break apart, with no space between them;
          // a continuation of a task has the task's line height (#1877)
          const continuation = /^[ \t]/.test(doc.line(number).text) ? listContinuation(state, doc.line(number)) : null
          if (info.task || (continuation && continuation.task)) classes.push('cm-live-list-task')
          if (number < doc.lines && /^[ \t]/.test(doc.line(number + 1).text) && listContinuation(state, doc.line(number + 1))) {
            classes.push('cm-live-list-joined')
          }
          const next = number < doc.lines ? spacingKindOf(number + 1) : null
          if (!next || !sameBlock(next, info)) classes.push('cm-live-list-last')
        } else if (info.kind === 'callout') {
          if (doc.lineAt(info.from).number === number) classes.push('cm-live-callout-first')
          if (doc.lineAt(info.to).number === number) classes.push('cm-live-callout-last')
        }
      }
      if (classes.length) decorations.push(spacingLineDecoration(classes.join(' ')).range(doc.line(number).from))
    }
  }

  // A continuation line of a list item (#1877) stands on the item's text
  // column, set in as the item's first line is (.cm-live-li), its source
  // spaces taking no room; in Rich text the caret crosses them in one step
  function decorateListContinuation(line) {
    if (!/^[ \t]/.test(line.text)) return
    const continuation = listContinuation(state, line)
    if (!continuation) return
    decorations.push(Decoration.line({
      attributes: continuation.depth
        ? { class: 'cm-live-li cm-live-li-cont', style: '--cm-live-list-depth:' + continuation.depth }
        : { class: 'cm-live-li cm-live-li-cont' }
    }).range(line.from))
    decorations.push(listIndentDecoration.range(line.from, continuation.textFrom))
    // Nothing typed on it yet: the caret, measured against those spaces, stood
    // their width past the text column until the first letter (#1903)
    if (continuation.blank) {
      decorations.push(Decoration.widget({ widget: new EmptyPairWidget('list', ''), side: 1 }).range(continuation.textFrom))
    }
    if (!revealSyntax) neverShown.push(squeezedMarker.range(line.from, continuation.textFrom))
  }

  for (const visible of view.visibleRanges) {
    tree.iterate({
      from: visible.from,
      to: visible.to,
      enter(node) {
        const name = node.name

        const heading = /^ATXHeading([1-6])$/.exec(name)
        if (heading) {
          // "====" being typed under a paragraph is not its underline yet
          decorateHeading(node, Number(heading[1]))
          return
        }

        switch (name) {
          case 'HeaderMark': {
            const parent = node.node.parent
            if (!parent || !parent.name.startsWith('ATXHeading') || touchesLines(parent.from, parent.to)) return
            if (node.from === parent.from) {
              hide(node.from, Math.min(skipSpaces(node.to), parent.to))
            } else {
              hide(node.from, node.to)
            }
            return
          }

          case 'EmphasisMark':
          case 'StrikethroughMark': {
            const parent = node.node.parent
            if (parent && !touches(parent.from, parent.to)) hide(node.from, node.to)
            return
          }

          case 'InlineCode': {
            const marks = node.node.getChildren('CodeMark')
            if (marks.length < 2) return
            const from = marks[0].to
            const to = marks[marks.length - 1].from
            if (to <= from) return
            decorations.push(inlineCodeDecoration.range(from, to))
            if (!touches(node.from, node.to)) {
              hide(marks[0].from, marks[0].to)
              hide(marks[marks.length - 1].from, marks[marks.length - 1].to)
            }
            return false
          }

          case 'Link':
            decorateLink(node)
            return

          case 'Paragraph': {
            const line = doc.lineAt(node.from)
            if (node.to <= line.to && GIT_SOURCE_LINE.test(line.text)) {
              decorations.push(gitSourceLineDecoration.range(line.from))
              decorations.push(Decoration.widget({ widget: new GitRefreshWidget(), side: 1 }).range(line.to))
            }
            return
          }

          // <https://example.com>
          case 'Autolink': {
            const address = node.node.getChild('URL')
            if (!address) return
            const href = autolinkHref(doc.sliceString(address.from, address.to))
            if (!isSafeUrl(href)) return
            decorations.push(Decoration.mark({ class: 'cm-live-link', attributes: { 'data-live-href': href } }).range(address.from, address.to))
            if (!touches(node.from, node.to)) {
              hide(node.from, address.from)
              hide(address.to, node.to)
            }
            return false
          }

          case 'Image':
            if (decorateImage(node)) return false
            return

          case 'Blockquote': {
            if (decorateCallout(node)) return
            const lastLine = doc.lineAt(node.to)
            for (let line = doc.lineAt(node.from); ; line = doc.line(line.number + 1)) {
              decorations.push(quoteLineDecoration.range(line.from))
              if (line.number >= lastLine.number) break
            }
            return
          }

          case 'QuoteMark': {
            if (touchesLines(node.from, node.to)) return
            const next = doc.sliceString(node.to, node.to + 1)
            const markEnd = next === ' ' ? node.to + 1 : node.to
            hide(node.from, markEnd)
            // Rich text, a quote line with nothing on it yet (the body of a
            // quote or of a callout just inserted): its hidden "> " is text
            // of no size, and the caret drawn against it had no height, so
            // the quote looked as if the caret was not in it. A strut of the
            // line's height gives it one.
            if (!revealSyntax && markEnd === doc.lineAt(node.from).to) {
              decorations.push(Decoration.widget({ widget: new EmptyPairWidget('quote', ''), side: 1 }).range(markEnd))
            }
            return
          }

          case 'ListMark': {
            const item = node.node.parent
            const list = item && item.parent
            // Rich text: a bullet or a number is one piece with the space
            // after it. The caret does not stop inside it, and Backspace at
            // the start of the item's text takes the whole marker away
            // instead of the space alone (which left "-text").
            if (!revealSyntax && list && doc.lineAt(node.from).to > node.to) {
              neverShown.push(squeezedMarker.range(node.from, skipSpaces(node.to)))
            }
            const task = item && item.getChild('Task')
            const taskMarker = task && task.getChild('TaskMarker')
            // The text of every item starts on one column and every marker
            // (bullet, number, letter, task box) on another, whatever its
            // width, as the lists of the preview do (#1870): the line is set
            // in by the list's depth (.cm-live-li in css/markdown.css) and
            // the marker is a box as wide as the rest of that margin, its
            // text on the left (.cm-live-list-prefix). Nothing is measured,
            // so no font or marker width can move the text.
            if (list) {
              let depth = 0
              for (let parent = list.parent; parent; parent = parent.parent) {
                if (parent.name === 'BulletList' || parent.name === 'OrderedList' || parent.name === 'LetteredList') depth++
              }
              const line = doc.lineAt(node.from)
              if (!indentedListLines.has(line.from)) {
                indentedListLines.add(line.from)
                decorations.push(Decoration.line({
                  attributes: depth ? { class: 'cm-live-li', style: '--cm-live-list-depth:' + depth } : { class: 'cm-live-li' }
                }).range(line.from))
                // (the spaces right before the marker: a quote's "> " stays)
                let indentFrom = node.from
                while (indentFrom > line.from && /[ \t]/.test(doc.sliceString(indentFrom - 1, indentFrom))) indentFrom--
                if (indentFrom < node.from) decorations.push(listIndentDecoration.range(indentFrom, node.from))
                // The box holds the marker and the spaces after it, those
                // pushed against its right edge (.cm-live-list-gap): the caret
                // after them, on an item still empty, stands on the text
                // column and not against the marker
                const markerTo = taskMarker ? taskMarker.to : node.to
                const prefixTo = skipSpaces(markerTo)
                decorations.push(listAnchorDecoration.range(node.from, prefixTo))
                decorations.push(listPrefixDecoration.range(node.from, prefixTo))
                if (prefixTo > markerTo) decorations.push(listGapDecoration.range(markerTo, prefixTo))
              }
              if (list.name === 'OrderedList' || list.name === 'LetteredList') decorations.push(listNumberDecoration.range(node.from, node.to))
            }
            if (!list || list.name !== 'BulletList') return
            // The bullet of a task takes no room, with the space after it:
            // the box stands where a bullet would
            if (taskMarker) decorations.push(taskBulletDecoration.range(node.from, Math.min(skipSpaces(node.to), taskMarker.from)))
            else decorations.push(bulletDecoration.range(node.from, node.to))
            return
          }

          case 'TaskMarker': {
            const checked = /x/i.test(doc.sliceString(node.from, node.to))
            decorations.push((checked ? taskCheckedDecoration : taskDecoration).range(node.from, node.to))
            if (!revealSyntax && doc.lineAt(node.from).to > node.to) {
              neverShown.push(squeezedMarker.range(node.from, skipSpaces(node.to)))
            }
            // A ticked task reads struck through, as in the preview
            const lineEnd = doc.lineAt(node.to).to
            const textFrom = skipSpaces(node.to)
            if (checked && lineEnd > textFrom) {
              decorations.push(taskDoneTextDecoration.range(textFrom, lineEnd))
            }
            return
          }

          case 'HorizontalRule': {
            if (touchesLines(node.from, node.to) || holdsEmptyPair(node)) return
            decorations.push(ruleLineDecoration.range(doc.lineAt(node.from).from))
            decorations.push(ruleTextDecoration.range(node.from, node.to))
            return
          }

          case 'Escape':
            if (!touches(node.from, node.to)) hide(node.from, node.from + 1, node.to)
            return

          case 'FencedCode':
            // "~~~~" being typed is not a code block yet
            if (emptyPair && doc.lineAt(node.from).number === emptyPair.line) return false
            // A Mermaid block is drawn as its diagram while the caret is away
            // (renderedBlocksField); its source needs no frame of its own then.
            // Framed, the diagram sat in the block's wrapper, which with "Code
            // block word wrap" off is a max-content grid: a diagram as wide
            // as its column left that column 2px wide, and drew nothing (#1799)
            if (isMermaidBlockDrawn(state, node.from)) return false
            decorateFencedCode(node)
            return false

          case 'CodeBlock':
          case 'HTMLBlock':
          case 'Table':
            return false
        }
      }
    })

    decorateToggles(visible.from, visible.to)
    decorateSpacing(visible.from, visible.to)

    for (let pos = visible.from; pos <= visible.to;) {
      const line = doc.lineAt(pos)
      if (line.number > lastHtmlLine) {
        if (isTableLine(line)) {
          decorateInlineHtml(line, true)
          decorateBareUrls(line)
          decorateNoteReferences(line, true)
        } else {
          decorateListContinuation(line)
          decorateAlignment(line)
          decorateMedia(line)
          decorateMath(line)
          decorateInlineHtml(line, false)
          decoratePlainCode(line)
          decorateBareUrls(line)
          decorateNoteReferences(line, false)
        }
        lastHtmlLine = line.number
      }
      pos = line.to + 1
    }
  }

  // The empty pair itself: out of sight, the caret staying in its middle.
  // Not taken out of the layout like the rest of the hidden syntax: a line
  // holding nothing else would then have no place for a caret at all, and the
  // browser sent what was typed to the line above. Text of no size keeps one.
  if (emptyPair) {
    decorations.push(emptyPairMarker.range(emptyPair.from, emptyPair.pos))
    decorations.push(Decoration.widget({ widget: new EmptyPairWidget(emptyPair.marker, emptyPair.style), side: 1 }).range(emptyPair.pos))
    decorations.push(emptyPairMarker.range(emptyPair.pos, emptyPair.hideTo || emptyPair.to))
    // Standing against the closing markers of a bold word, the empty pair
    // keeps Markdown from reading the word as bold at all: its opening
    // markers are hidden here and the word drawn as it will be again once a
    // character is typed
    if (emptyPair.nested && !isPairMark(tree.resolveInner(emptyPair.outerFrom, 1))) {
      hide(emptyPair.outerFrom, emptyPair.outerTo)
      const width = emptyPair.outerTo - emptyPair.outerFrom
      const classes = '*_'.indexOf(emptyPair.marker) === -1 ? ''
        : (width >= 2 ? 'poznote-cm-strong' : '') + (width !== 2 ? ' poznote-cm-emphasis' : '')
      if (classes.trim() && emptyPair.from > emptyPair.outerTo) {
        decorations.push(Decoration.mark({ class: classes.trim() }).range(emptyPair.outerTo, emptyPair.from))
      }
    }
  }

  // A format waiting for its first character: the same strut, nothing hidden
  if (pendingFormat && !revealSyntax && pendingFormat.pos <= doc.length) {
    decorations.push(Decoration.widget({ widget: new EmptyPairWidget(pendingFormat.prefix.charAt(0), ''), side: 1 }).range(pendingFormat.pos))
  }

  // With the syntax never shown, the hidden text must not be a place the
  // caret can stop in or a character Backspace can take alone: each hidden
  // stretch is crossed, and deleted, as one piece.
  // (not a formula: its source is edited in place, the caret has to get in)
  const hidden = revealSyntax ? [] : neverShown.concat(decorations.filter(range =>
    range.to > range.from && range.value.point && !(range.value.widget instanceof MathWidget)
  ))

  // The body of a folded toggle is lines of no height (cm-live-toggle-folded),
  // and nothing else is drawn on them: the frame, the corner buttons and the
  // wrapper of a code block, a heading's size, the spacing classes and the
  // widgets all won over that height or stood out of it, so a folded toggle
  // showed the empty frames of the code blocks it holds (#1893). The
  // decorations of a toggle nested in it go too, its lines folded with the
  // rest. The caret keeps the atomic ranges above.
  const folded = foldedToggleBodies(state, touches)
  if (folded.length) {
    const inFolded = pos => folded.some(range => pos >= range.from && pos <= range.to)
    const foldedLineStarts = new Set()
    const kept = decorations.filter(range => {
      if (!inFolded(range.from)) return true
      if (range.value === toggleFoldedLineDecoration || range.value === toggleEdgeLineDecoration) {
        foldedLineStarts.add(range.from)
        return true
      }
      return false
    })
    folded.forEach(range => {
      for (let line = doc.lineAt(range.from); ; line = doc.line(line.number + 1)) {
        if (!foldedLineStarts.has(line.from)) kept.push(toggleFoldedLineDecoration.range(line.from))
        if (line.to >= range.to) break
      }
    })
    decorations.length = 0
    decorations.push(...kept)
    const keptBlocks = codeBlocks.filter(range => !inFolded(range.from))
    codeBlocks.length = 0
    codeBlocks.push(...keptBlocks)
  }

  return {
    decorations: Decoration.set(decorations, true),
    atomic: Decoration.set(hidden, true),
    codeBlocks: BlockWrapper.set(codeBlocks, true)
  }
}

// Tables, Mermaid diagrams and display formulas over several lines: whole
// blocks, shown as the preview shows them.
// The block's own source goes through the preview's parser
// (window.parseMarkdown, js/markdown-parser.js) and the result stands in for
// its lines until the caret enters the block, which brings the source back to
// edit. Nothing of the rendering is redone here.
//
// A widget over several lines has to come from a state field, not from the
// view plugin above, hence this second source of decorations. It knows the
// selection but not whether the editor has the focus.
const renderedBlocksCache = new WeakMap()

function getRenderedBlocks(doc) {
  let blocks = renderedBlocksCache.get(doc)
  if (blocks) return blocks

  blocks = []
  const isTableStart = typeof window.isMarkdownTableStart === 'function' ? window.isMarkdownTableStart : null
  const isTableRow = typeof window.isMarkdownTableRowLine === 'function' ? window.isMarkdownTableRowLine : null
  let fence = null

  for (let number = 1; number <= doc.lines; number++) {
    const line = doc.line(number)
    const text = line.text
    const fenceMatch = /^\s*(```+|~~~+)\s*([^\s`]*)/.exec(text)

    if (fence) {
      if (fenceMatch && fenceMatch[1].charAt(0) === fence.marker && !fenceMatch[2]) {
        if (fence.mermaid) blocks.push({ kind: 'mermaid', from: fence.from, to: line.to })
        fence = null
      }
      continue
    }
    if (fenceMatch) {
      fence = { marker: fenceMatch[1].charAt(0), from: line.from, mermaid: fenceMatch[2].toLowerCase() === 'mermaid' }
      continue
    }

    // A display formula over several lines: $$ alone, the formula, $$ alone
    if (text.trim() === '$$') {
      let closing = number + 1
      while (closing <= doc.lines && doc.line(closing).text.trim() !== '$$') closing++
      if (closing <= doc.lines) {
        blocks.push({ kind: 'math', from: line.from, to: doc.line(closing).to })
        number = closing
        continue
      }
    }

    if (isTableStart && isTableRow && text.indexOf('|') !== -1 && number < doc.lines &&
        isTableStart(text, doc.line(number + 1).text)) {
      let last = number + 1
      while (last < doc.lines && isTableRow(doc.line(last + 1).text)) last++
      const block = { kind: 'table', from: line.from, to: doc.line(last).to }
      // Its column widths, a comment on the line right above
      // (<!-- col-widths: 120,auto -->, js/markdown-source.js): hidden while
      // the table is drawn, which they are part of
      const above = number > 1 ? doc.line(number - 1) : null
      if (above && typeof window.parseMarkdownColumnWidthsLine === 'function' &&
          window.parseMarkdownColumnWidthsLine(above.text)) {
        block.widthsFrom = above.from
        block.widthsTo = above.to
      }
      blocks.push(block)
      number = last
    }
  }

  renderedBlocksCache.set(doc, blocks)
  return blocks
}

class RenderedBlockWidget extends WidgetType {
  constructor(kind, source, folded) {
    super()
    this.kind = kind
    this.source = source
    this.folded = folded
  }

  eq(other) {
    return other.kind === this.kind && other.source === this.source && other.folded === this.folded
  }

  toDOM(view) {
    const block = document.createElement('div')
    block.className = 'cm-live-block cm-live-block-' + this.kind + (this.folded ? ' cm-live-block-folded' : '')
    block.setAttribute('contenteditable', 'false')
    try {
      block.innerHTML = window.parseMarkdown(this.source)
    } catch (error) {
      block.textContent = this.source
    }

    // A diagram is drawn after the fact, and takes its height then
    if (this.kind === 'mermaid' && typeof window.initMermaid === 'function') {
      setTimeout(() => window.initMermaid(), 0)
    }
    // Formulas: a display block, or the cells of a table
    if (block.querySelector('.math-block, .math-inline')) renderMath(block)
    if (typeof ResizeObserver === 'function') {
      const observer = new ResizeObserver(() => view.requestMeasure())
      observer.observe(block)
      block._livePreviewResizeObserver = observer
    }
    if (this.kind === 'table') setupTableEditing(view, block)
    return block
  }

  // A table drawn again after an edit stays scrolled where it was: a wide table
  // would otherwise jump back to its first column at each cell written (#1701)
  updateDOM(dom) {
    if (this.kind !== 'table' || !dom.classList.contains('cm-live-block-table')) return false
    const scroller = dom.querySelector('.markdown-table-scroll')
    const scrollLeft = scroller ? scroller.scrollLeft : 0
    dom.classList.toggle('cm-live-block-folded', this.folded)
    try {
      dom.innerHTML = window.parseMarkdown(this.source)
    } catch (error) {
      dom.textContent = this.source
    }
    if (dom.querySelector('.math-block, .math-inline')) renderMath(dom)
    const redrawn = dom.querySelector('.markdown-table-scroll')
    if (redrawn) redrawn.scrollLeft = scrollLeft
    // (selected cells stay selected: a format, an undo, the columns lined up
    // again when the note is saved)
    if (cellRange && cellRange.block === dom) paintCellRange()
    return true
  }

  destroy(dom) {
    if (dom && dom._livePreviewResizeObserver) dom._livePreviewResizeObserver.disconnect()
  }

  // Rich text: a table is edited in its drawn form (setupTableEditing), the
  // editor leaves what happens inside it alone
  // A diagram is selected by a click, in Live preview as in rich text
  // (js/mermaid-zoom.js): the editor must not put the caret there, which
  // would show the source. Its Edit button is the editor's (see the
  // mousedown handler).
  ignoreEvent(event) {
    if (this.kind === 'mermaid') {
      const target = event && event.target && event.target.nodeType === 1 ? event.target : null
      return !(target && target.closest('.mermaid-edit-btn'))
    }
    return this.kind === 'table' && !isSyntaxRevealed()
  }
}

// --- Tables edited where they are drawn (rich text) --------------------------
// The source of a table never comes back in the rich text view. A click in a
// cell turns that cell into a text field holding the cell's own Markdown;
// Enter, Tab, or a click elsewhere writes it back into the note and the table
// is drawn again. A table row is one line of source: a line break in a cell
// (Shift+Enter) is written as <br>, and shown as a line break while typing. A right click opens the menu the preview has for
// its tables (js/table-context-menu.js: rows, columns, alignment, delete).

// The line and the stretch of it (between two pipes) a drawn cell stands for
function locateTableCell(view, block, cell) {
  const row = cell.closest('tr')
  const table = cell.closest('table')
  if (!row || !table) return null
  const rowIndex = Array.from(table.querySelectorAll('tr')).indexOf(row)
  const cellIndex = Array.from(row.children).indexOf(cell)
  const doc = view.state.doc
  let blockPos
  try {
    blockPos = view.posAtDOM(block)
  } catch (error) {
    return null
  }
  const tableBlock = getRenderedBlocks(doc).find(candidate => candidate.kind === 'table' && blockPos >= candidate.from && blockPos <= candidate.to)
  if (!tableBlock || rowIndex < 0 || cellIndex < 0) return null
  // (the line under the header is the |---|---| one)
  const lineNumber = doc.lineAt(tableBlock.from).number + (rowIndex === 0 ? 0 : rowIndex + 1)
  if (lineNumber > doc.lineAt(tableBlock.to).number) return null
  const line = doc.line(lineNumber)
  const pipes = []
  for (let index = 0; index < line.text.length; index++) {
    if (line.text.charAt(index) === '|' && line.text.charAt(index - 1) !== '\\') pipes.push(index)
  }
  const leading = /^\s*\|/.test(line.text)
  const start = leading ? pipes[cellIndex] + 1 : (cellIndex === 0 ? 0 : pipes[cellIndex - 1] + 1)
  const end = leading ? pipes[cellIndex + 1] : pipes[cellIndex]
  if (start === undefined || Number.isNaN(start)) return null
  return {
    tableBlock,
    line,
    rowIndex,
    cellIndex,
    rowCount: table.querySelectorAll('tr').length,
    columnCount: row.children.length,
    start,
    stop: end === undefined ? line.text.length : end
  }
}

// The table a cell is being typed in, { from, to } in the note, or null. What
// is typed is only written back when the cell is left: until then the table
// must not be drawn again, which a rewrite of its source would do (the
// alignment of the pipes at save time, js/markdown-lists-tables.js)
export function getEditingTableRange(view) {
  const cell = view.dom.querySelector('.cm-live-cell-editing')
  const block = cell ? cell.closest('.cm-live-block-table') : null
  if (!block) return null
  let blockPos
  try {
    blockPos = view.posAtDOM(block)
  } catch (error) {
    return null
  }
  const tableBlock = getRenderedBlocks(view.state.doc).find(candidate => candidate.kind === 'table' && blockPos >= candidate.from && blockPos <= candidate.to)
  return tableBlock ? { from: tableBlock.from, to: tableBlock.to } : null
}

function findTableBlockElement(view, blockFrom) {
  return Array.from(view.dom.querySelectorAll('.cm-live-block-table')).find(element => {
    try {
      return view.posAtDOM(element) === blockFrom
    } catch (error) {
      return false
    }
  }) || null
}

function editTableCellAt(view, blockFrom, rowIndex, cellIndex, select) {
  const block = findTableBlockElement(view, blockFrom)
  const rows = block ? block.querySelectorAll('tr') : []
  const cell = rows[rowIndex] ? rows[rowIndex].children[cellIndex] : null
  if (cell) startTableCellEdit(view, block, cell, select)
}

// What a cell being typed in holds, as the source of a cell: its line breaks
// as <br> (innerText: a break the browser made a <br> or a <div> counts too),
// its pipes escaped
function readTableCellText(cell) {
  return (cell.innerText || cell.textContent || '')
    .replace(/\r\n?/g, '\n')
    .trim()
    .replace(/[ \t]*\n[ \t]*/g, '<br>')
    .replace(/\\?\|/g, '\\|')
}

// The caret under a click in a cell, or null when the click is not on its text
function caretRangeAtPoint(cell, point) {
  let range = null
  if (document.caretPositionFromPoint) {
    const position = document.caretPositionFromPoint(point.x, point.y)
    if (position) {
      range = document.createRange()
      range.setStart(position.offsetNode, position.offset)
    }
  } else if (document.caretRangeFromPoint) {
    range = document.caretRangeFromPoint(point.x, point.y)
  }
  if (!range || !cell.contains(range.startContainer)) return null
  // (not inside a formula, which is typed in as one piece)
  const at = range.startContainer.nodeType === Node.TEXT_NODE ? range.startContainer.parentElement : range.startContainer
  if (at && at.closest && at.closest('.math-inline') && at.closest('.math-inline') !== cell) return null
  range.collapse(true)
  return range
}

// --- A cell typed in as it is drawn --------------------------------------
// A cell opens in its drawn form, its bold bold and its colours coloured, when
// what it shows can be written back as exactly the Markdown it came from: the
// HTML of the cell is turned back into Markdown on opening, and only if that
// gives its source again is the drawn form kept. Anything else (an escaped
// star, __bold__ rather than **bold**, a piece of HTML the parser leaves as
// text) opens as the plain field holding the source, so that nothing in the
// cell can be lost on the way back.

const CELL_SPAN_STYLE_REGEX = /^\s*(?:background-color|color)\s*:[^;"<>]*;?\s*$/i
const CELL_MARKER_TAGS = { strong: '**', em: '*', del: '~~', mark: '==', code: '`' }

function richCellTextSource(text) {
  return text
    .replace(/ /g, ' ')
    .replace(/\r\n?/g, '\n')
    .replace(/[ \t]*\n[ \t]*/g, '<br>')
    .replace(/\\?\|/g, '\\|')
}

// What a drawn element of a cell is in the source: { open, close }, or
// { atom } for what has no inside to type in. null for anything that cannot
// be written back.
function richCellPiece(node) {
  const tag = node.nodeName.toLowerCase()
  if (tag === 'br') return { atom: '<br>' }
  if (tag === 'img') {
    const src = node.getAttribute('src')
    return src ? { atom: '![' + (node.getAttribute('alt') || '') + '](' + src + ')' } : null
  }
  if (node.classList && node.classList.contains('math-inline')) {
    const math = node.getAttribute('data-math')
    return math ? { atom: '$' + math + '$' } : null
  }
  if (CELL_MARKER_TAGS[tag]) return { open: CELL_MARKER_TAGS[tag], close: CELL_MARKER_TAGS[tag] }
  if (tag === 'u') return { open: '<u>', close: '</u>' }
  if (tag === 'span') {
    const style = node.getAttribute('style') || ''
    if (node.attributes.length !== 1 || !CELL_SPAN_STYLE_REGEX.test(style)) return null
    return { open: '<span style="' + style + '">', close: '</span>' }
  }
  if (tag === 'a') {
    const href = node.getAttribute('href')
    if (!href) return null
    // (a bare address is drawn as a link to itself)
    if (/^https?:\/\//i.test(href) && node.textContent === href && node.children.length === 0) return { atom: href }
    return { open: '[', close: '](' + href + ')' }
  }
  return null
}

// The Markdown of a drawn cell, null when something in it has no Markdown.
// With stop ({ container, offset }), only what comes before that point:
// the formats open there are not closed, which gives the place of the point
// in the source.
function richCellSource(root, stop) {
  let out = ''
  let done = false
  let ok = true
  const contains = node => !!stop && (node === stop.container || node.contains(stop.container))
  const walk = node => {
    const children = node.childNodes
    for (let index = 0; index < children.length && !done; index++) {
      if (stop && stop.container === node && stop.offset === index) {
        done = true
        return
      }
      emit(children[index])
    }
    if (!done && stop && stop.container === node && stop.offset >= children.length) done = true
  }
  const emit = node => {
    if (!ok) return
    if (node.nodeType === Node.TEXT_NODE) {
      let data = node.data
      if (stop && stop.container === node) {
        data = data.slice(0, stop.offset)
        done = true
      }
      out += richCellTextSource(data)
      return
    }
    if (node.nodeType !== Node.ELEMENT_NODE) return
    const piece = richCellPiece(node)
    if (!piece) {
      ok = false
      return
    }
    if (piece.atom !== undefined) {
      out += piece.atom
      if (contains(node)) done = true
      return
    }
    if (contains(node)) {
      out += piece.open
      walk(node)
      return
    }
    const inner = richCellSource(node)
    if (inner === null) {
      ok = false
      return
    }
    // (an emptied format leaves nothing; its markers never against a space
    // on their inner side, which Markdown would not read as a format)
    if (!inner.trim()) {
      out += inner
      return
    }
    const lead = inner.match(/^\s*/)[0]
    const trail = inner.match(/\s*$/)[0]
    out += lead + piece.open + inner.trim() + piece.close + trail
  }
  walk(root)
  return ok ? out : null
}

// The text of a cell being typed in, from its start to a point in it, its
// line breaks (<br>, or a <div> the browser made) as \n, the way innerText
// reads the whole cell for readTableCellText()
function cellTextBefore(cell, container, offset) {
  const range = document.createRange()
  range.selectNodeContents(cell)
  range.setEnd(container, offset)
  let text = ''
  const walk = node => {
    for (const child of node.childNodes) {
      if (child.nodeType === Node.TEXT_NODE) {
        text += child.data
      } else if (child.nodeName === 'BR') {
        text += '\n'
      } else {
        if (/^(?:DIV|P)$/.test(child.nodeName) && text) text += '\n'
        walk(child)
      }
    }
  }
  walk(range.cloneContents())
  return text
}

// readTableCellText() for the start of a cell's text: how long that start is
// once written into the source
function cellSourceLength(text) {
  return text
    .replace(/\r\n?/g, '\n')
    .replace(/^\s+/, '')
    .replace(/[ \t]*\n[ \t]*/g, '<br>')
    .replace(/\\?\|/g, '\\|')
    .length
}

// A format asked for on text selected in a cell being typed in (rich text):
// the cell is written back, and the format goes around that text in the
// source, through the same rules as anywhere else in the note (a colour
// replaces a colour, the same format again takes it off). The cell stays
// closed, drawn with its format: open, it would show the format's markers.
// format(state, from, to) returns { changes } or null. False when no cell
// is being typed in, or when the selection is not in it.
export function formatEditingTableCell(view, format) {
  const cell = view.dom.querySelector('.cm-live-cell-editing')
  const block = cell ? cell.closest('.cm-live-block-table') : null
  return !!(block && block._liveFormatCell && block._liveFormatCell(format))
}

function isPlainArrow(event) {
  return /^Arrow(Up|Down|Left|Right)$/.test(event.key) &&
    !event.shiftKey && !event.ctrlKey && !event.metaKey && !event.altKey && !event.isComposing
}

// Whether the arrow key would take the caret out of the cell being typed in:
// left at its very start, right at its very end, up (down) on its first
// (last) line. Lines are measured, not probed with Selection.modify: a probe
// out of the cell moves the focus with it, and the cell is written back on blur
function caretLeavesCell(cell, key) {
  const sel = window.getSelection()
  if (!sel || sel.rangeCount === 0 || !sel.isCollapsed) return false
  const caret = sel.getRangeAt(0)
  if (!cell.contains(caret.startContainer)) return false
  const side = document.createRange()
  side.selectNodeContents(cell)
  if (key === 'ArrowLeft' || key === 'ArrowRight') {
    if (key === 'ArrowLeft') side.setEnd(caret.startContainer, caret.startOffset)
    else side.setStart(caret.startContainer, caret.startOffset)
    return side.toString() === ''
  }
  const lines = Array.from(side.getClientRects()).filter(rect => rect.height > 0)
  const at = caret.getBoundingClientRect()
  if (!lines.length || !at.height) return true
  const half = at.height / 2
  if (key === 'ArrowUp') return at.top - Math.min(...lines.map(rect => rect.top)) < half
  return Math.max(...lines.map(rect => rect.bottom)) - at.bottom < half
}

// The caret on the line after (before) a table, left with an arrow key past
// its last (first) row. A table that ends the note gets a line after it, as a
// code block does (leaveCodeBlockOnArrowDown); with nothing before it, false
function leaveTable(view, blockFrom, after) {
  const tableBlock = getRenderedBlocks(view.state.doc).find(candidate => candidate.kind === 'table' && candidate.from === blockFrom)
  if (!tableBlock) return false
  const doc = view.state.doc
  if (!after && tableBlock.from === 0) return false
  view.focus()
  if (after && tableBlock.to >= doc.length) {
    view.dispatch({
      changes: { from: doc.length, insert: '\n\n' },
      selection: { anchor: doc.length + 2 },
      userEvent: 'input',
      scrollIntoView: true
    })
  } else {
    const above = after ? null : textLineAboveTableGap(doc, tableBlock)
    view.dispatch({
      selection: { anchor: after ? tableBlock.to + 1 : (above ? above.to : doc.lineAt(tableBlock.from - 1).from) },
      scrollIntoView: true
    })
  }
  return true
}

// A table keeps one empty line between itself and the text above it (typed
// text goes behind one, tableNeighbourInsert), and an arrow that stopped on
// that line made it look like a new line each time (#1893). The text line
// above that single empty line, or null
function textLineAboveTableGap(doc, tableBlock) {
  const first = doc.lineAt(tableBlock.widthsFrom === undefined ? tableBlock.from : tableBlock.widthsFrom)
  if (first.number < 3) return null
  const gap = doc.line(first.number - 1)
  const above = doc.line(first.number - 2)
  return /^\s*$/.test(gap.text) && !/^\s*$/.test(above.text) ? above : null
}

// Arrow down from the last row of that text line goes into the table (its
// first row, the cell under the caret), arrow up from the table's first row
// back to the end of that text line: the empty line between them is stepped
// over. Arrow up from the line under a table goes into its last row, where
// it went past the whole table to that empty line. Rich text leaves a drawn
// table through leaveTable
function stepOverTableGap(forward) {
  return view => {
    const range = view.state.selection.main
    if (!range.empty || view.state.selection.ranges.length > 1) return false
    const doc = view.state.doc
    const line = doc.lineAt(range.head)
    const moved = view.moveVertically(range, forward)
    if (forward ? moved.head <= line.to : moved.head >= line.from) return false
    const tables = getRenderedBlocks(doc).filter(candidate => candidate.kind === 'table')
    const firstLine = tableBlock => doc.lineAt(tableBlock.widthsFrom === undefined ? tableBlock.from : tableBlock.widthsFrom).number
    // The cell of a drawn table's row under the caret's column
    const cellUnder = (tableBlock, last) => {
      const element = findTableBlockElement(view, tableBlock.from)
      const rows = element ? element.querySelectorAll('tr') : []
      const row = rows.length ? rows[last ? rows.length - 1 : 0] : null
      const caret = view.coordsAtPos(range.head)
      if (!row || !caret) return 0
      const cells = Array.from(row.children)
      const under = cells.findIndex(cell => caret.left < cell.getBoundingClientRect().right)
      return under < 0 ? cells.length - 1 : under
    }
    if (forward) {
      const tableBlock = tables.find(candidate => {
        const first = firstLine(candidate)
        if (first === line.number + 1) return true
        const above = first === line.number + 2 ? textLineAboveTableGap(doc, candidate) : null
        return !!above && above.number === line.number
      })
      if (!tableBlock) return false
      return focusTableCell(view, doc.lineAt(tableBlock.from).number - 1, 0, cellUnder(tableBlock, false), false)
    }
    const below = tables.find(candidate => doc.lineAt(candidate.to).number + 1 === line.number)
    if (below) {
      const header = doc.lineAt(below.from).number
      const rowCount = doc.lineAt(below.to).number - header
      return focusTableCell(view, header - 1, Math.max(0, rowCount - 1), cellUnder(below, true), false)
    }
    const tableBlock = tables.find(candidate => firstLine(candidate) === line.number)
    const above = tableBlock ? textLineAboveTableGap(doc, tableBlock) : null
    if (!above) return false
    view.dispatch({ selection: { anchor: above.to }, scrollIntoView: true })
    return true
  }
}

// select: the cell's text selected, 'start': the caret at its start, at its
// end otherwise; point ({ x, y }, a click): the caret there when the cell
// opens in its drawn form
function startTableCellEdit(view, block, cell, select, point) {
  if (block._liveEditingCell === cell || view.state.readOnly) return
  const editing = view.dom.querySelector('.cm-live-cell-editing')
  const editingBlock = editing ? editing.closest('.cm-live-block-table') : null
  if (editingBlock && editingBlock._liveFinishEdit) {
    // Writing the open cell back draws its table again, and the cell clicked
    // goes with it if it is in that table: its place is kept to open the new one
    const target = locateTableCell(view, block, cell)
    const tableIndex = target ? getRenderedBlocks(view.state.doc).filter(candidate => candidate.kind === 'table').indexOf(target.tableBlock) : -1
    editingBlock._liveFinishEdit(true)
    if (!cell.isConnected) {
      if (tableIndex < 0) return
      const tableBlock = getRenderedBlocks(view.state.doc).filter(candidate => candidate.kind === 'table')[tableIndex]
      if (tableBlock) requestAnimationFrame(() => editTableCellAt(view, tableBlock.from, target.rowIndex, target.cellIndex))
      return
    }
  }
  const located = locateTableCell(view, block, cell)
  if (!located) return

  const raw = located.line.text.slice(located.start, located.stop).trim()
  const originalHtml = cell.innerHTML
  // The cell is an editing host of its own, so it does not inherit the
  // editor's autocapitalize: a phone keyboard reads the focused host only
  cell.setAttribute('autocapitalize', view.contentDOM.getAttribute('autocapitalize') || 'off')
  // Drawn, when what it shows gives its source back; the source otherwise
  const drawnSource = richCellSource(cell)
  const rich = drawnSource !== null && drawnSource.trim() === raw
  if (rich) {
    cell.setAttribute('contenteditable', 'true')
    // (a formula is typed in as one piece: its drawing is KaTeX's)
    cell.querySelectorAll('.math-inline').forEach(math => math.setAttribute('contenteditable', 'false'))
    cell.classList.add('cm-live-cell-rich')
  } else {
    cell.textContent = raw.replace(/\\\|/g, '|').replace(/<br\s*\/?>/gi, '\n')
    cell.setAttribute('contenteditable', 'plaintext-only')
    if (cell.contentEditable !== 'plaintext-only') cell.setAttribute('contenteditable', 'true')
  }
  // What the cell holds, as the source of a cell (pipes escaped, line breaks
  // as <br>); typed in its drawn form, a piece the browser made that has no
  // Markdown leaves the text alone
  const readCell = () => {
    if (rich) {
      const source = richCellSource(cell)
      if (source !== null) return source.trim()
    }
    return readTableCellText(cell)
  }
  cell.classList.add('cm-live-cell-editing')
  block._liveEditingCell = cell

  let finished = false
  const finish = (commit, move) => {
    if (finished) return
    finished = true
    cell.removeEventListener('keydown', onKeyDown)
    cell.removeEventListener('blur', onBlur)
    block._liveEditingCell = null
    block._liveFinishEdit = null
    block._liveFormatCell = null
    // (the cell's place is looked up again: the note may have moved on, a
    // table above it aligned at save time for one)
    const now = locateTableCell(view, block, cell)
    const blockFrom = now ? now.tableBlock.from : located.tableBlock.from
    const text = readCell()
    cell.removeAttribute('contenteditable')
    cell.classList.remove('cm-live-cell-editing', 'cm-live-cell-rich')

    let changed = false
    if (commit && text !== raw) {
      if (now) {
        changed = true
        view.dispatch({
          changes: { from: now.line.from + now.start, to: now.line.from + now.stop, insert: ' ' + text + ' ' },
          userEvent: 'input'
        })
      }
    }
    if (!changed) cell.innerHTML = originalHtml

    if (!move) return
    let rowIndex = located.rowIndex
    let cellIndex = located.cellIndex
    if (move === 'down' || move === 'arrow-down') {
      rowIndex++
    } else if (move === 'arrow-up') {
      rowIndex--
    } else {
      cellIndex += move === 'next' || move === 'arrow-right' ? 1 : -1
      if (cellIndex >= located.columnCount) {
        cellIndex = 0
        rowIndex++
      } else if (cellIndex < 0) {
        cellIndex = located.columnCount - 1
        rowIndex--
      }
    }
    if (rowIndex < 0) {
      // (nothing above a table that starts the note: the caret stays in its cell)
      if ((move === 'arrow-up' || move === 'arrow-left') && !leaveTable(view, blockFrom, false)) {
        requestAnimationFrame(() => editTableCellAt(view, blockFrom, located.rowIndex, located.cellIndex, move === 'arrow-left' ? 'start' : false))
      }
      return
    }
    if (rowIndex >= located.rowCount) {
      if (move === 'arrow-down' || move === 'arrow-right') {
        leaveTable(view, blockFrom, true)
        return
      }
      if (move !== 'next') return
      // Tab out of the last cell: one more row
      const tableBlock = getRenderedBlocks(view.state.doc).find(candidate => candidate.kind === 'table' && candidate.from === blockFrom)
      if (!tableBlock) return
      view.dispatch({
        changes: { from: tableBlock.to, insert: '\n|' + '  |'.repeat(located.columnCount) },
        userEvent: 'input'
      })
    }
    // (the table was drawn again if anything changed: its cells are new ones;
    // an arrow to the right lands at the start of the next cell)
    requestAnimationFrame(() => editTableCellAt(view, blockFrom, rowIndex, cellIndex, move === 'arrow-right' ? 'start' : false))
  }
  const formatCell = format => {
    const selection = window.getSelection()
    if (!selection || selection.rangeCount === 0) return false
    const range = selection.getRangeAt(0)
    if (!cell.contains(range.startContainer) || !cell.contains(range.endContainer)) return false
    // (a bare caret: nothing to format, and nothing written at the caret of
    // the editor, which is out of the table)
    if (range.collapsed) return true
    const now = locateTableCell(view, block, cell)
    if (!now) return true
    const text = readCell()
    // Where the two ends of the selection fall in that text
    const inText = (container, offset) => {
      if (rich) {
        const whole = richCellSource(cell)
        const before = richCellSource(cell, { container, offset })
        if (whole !== null && before !== null) {
          const lead = whole.length - whole.trimStart().length
          return Math.max(0, Math.min(before.length - lead, text.length))
        }
      }
      return Math.min(cellSourceLength(cellTextBefore(cell, container, offset)), text.length)
    }
    const fromInText = inText(range.startContainer, range.startOffset)
    const toInText = inText(range.endContainer, range.endOffset)
    // Where the cell's text starts in the source once written back: finish()
    // writes " text " between the pipes, or leaves them as they were
    const stretch = now.line.text.slice(now.start, now.stop)
    const textFrom = now.line.from + now.start + (text !== raw ? 1 : stretch.length - stretch.trimStart().length)
    finish(true)
    // (the selected text left with the cell: nothing is selected now, which
    // hides the floating format bar)
    selection.removeAllRanges()
    if (toInText <= fromInText) return true
    const result = format(view.state, textFrom + fromInText, textFrom + toInText)
    if (result && result.changes.length) view.dispatch({ changes: result.changes, userEvent: 'input' })
    return true
  }
  const cellFormatShortcut = event => {
    const format = formatShortcutOf(event)
    if (!format) return null
    return format.clear
      ? (state, from, to) => clearSpanChanges(state, from, to, '')
      : (state, from, to) => wrapSelectionChanges(state, from, to, format.pair[0], format.pair[1])
  }
  const onKeyDown = event => {
    // Nothing typed in a cell is for the editor or for the page's shortcuts
    event.stopPropagation()
    const shortcutFormat = cellFormatShortcut(event)
    if (shortcutFormat) {
      event.preventDefault()
      formatCell(shortcutFormat)
      return
    }
    if (event.key === 'Enter' && event.shiftKey && !event.ctrlKey && !event.metaKey && !event.altKey) {
      // A line break in the cell (<br> in the source)
      event.preventDefault()
      if (!document.execCommand('insertLineBreak')) document.execCommand('insertText', false, '\n')
    } else if (event.key === 'Enter') {
      event.preventDefault()
      finish(true, 'down')
    } else if (event.key === 'Tab') {
      event.preventDefault()
      finish(true, event.shiftKey ? 'previous' : 'next')
    } else if (event.key === 'Escape') {
      event.preventDefault()
      finish(false)
      view.focus()
    } else if (isPlainArrow(event) && caretLeavesCell(cell, event.key)) {
      // The arrows go from cell to cell, and out of the table only past its
      // edge: the browser took the caret out of the cell to the top of the note
      event.preventDefault()
      finish(true, 'arrow-' + event.key.slice(5).toLowerCase())
    } else if ((event.ctrlKey || event.metaKey) && !event.altKey &&
      (event.key.toLowerCase() === 'z' || event.key.toLowerCase() === 'y') && readCell() === raw) {
      // Ctrl+Z / Ctrl+Y in a cell nothing was typed in yet (the cell a row
      // or column deletion opens, a cell just clicked): the editor's history,
      // the cell having nothing of its own to take back. Typed text is first
      // undone by the cell itself, until it reads as it did when opened.
      event.preventDefault()
      const isRedo = event.key.toLowerCase() === 'y' || event.shiftKey
      finish(false)
      view.focus()
      if (isRedo) redo(view)
      else undo(view)
    } else if ((event.ctrlKey || event.metaKey) && !event.altKey && event.key.toLowerCase() === 'a') {
      // Select all: all of the cell (the browser would take the whole note,
      // and the next key would replace it)
      event.preventDefault()
      const all = document.createRange()
      all.selectNodeContents(cell)
      const current = window.getSelection()
      current.removeAllRanges()
      current.addRange(all)
    }
  }
  const onBlur = () => finish(true)
  block._liveFinishEdit = finish
  block._liveFormatCell = formatCell
  cell.addEventListener('keydown', onKeyDown)
  cell.addEventListener('blur', onBlur)

  cell.focus()
  // A wide table scrolls in its box (#1701), and focus() leaves a cell half
  // out of it as it is: Tab to the next column would type out of sight
  cell.scrollIntoView({ block: 'nearest', inline: 'nearest' })
  let range = rich && point && !select ? caretRangeAtPoint(cell, point) : null
  if (!range) {
    range = document.createRange()
    range.selectNodeContents(cell)
    if (select === 'start') range.collapse(true)
    else if (!select) range.collapse(false)
  }
  const selection = window.getSelection()
  selection.removeAllRanges()
  selection.addRange(range)
}

// The format shortcuts of the editor (main.js), and Ctrl + Space (#1753), for
// the cells, which the editor's own keys do not reach: { pair } or { clear }
function formatShortcutOf(event) {
  if (!(event.ctrlKey || event.metaKey) || event.altKey) return null
  if (event.ctrlKey && !event.metaKey && !event.shiftKey && (event.key === ' ' || event.code === 'Space')) return { clear: true }
  const key = (event.key || '').toLowerCase()
  const pair = event.shiftKey
    ? (key === 's' ? ['~~', '~~'] : null)
    : ({ b: ['**', '**'], i: ['*', '*'], u: ['<u>', '</u>'] })[key]
  return pair ? { pair } : null
}

function setupTableEditing(view, block) {
  // What is typed in a cell stays in the cell: the page listens for "/" and
  // for its shortcuts on everything editable inside a note
  ;['keypress', 'keyup', 'beforeinput', 'input', 'paste', 'cut', 'copy'].forEach(type => {
    block.addEventListener(type, event => {
      if (block._liveEditingCell) event.stopPropagation()
    })
  })
  block.addEventListener('paste', event => {
    if (!block._liveEditingCell || !event.clipboardData) return
    event.preventDefault()
    // Cells copied (here, from a web page table, a spreadsheet): one per cell
    const grid = parseClipboardCells(event.clipboardData)
    if (grid && pasteCellGrid(view, block, block._liveEditingCell, grid)) return
    // Plain text, whatever was copied, its lines kept as line breaks
    const text = event.clipboardData.getData('text/plain').replace(/\r\n?/g, '\n').replace(/^\n+|\n+$/g, '')
    document.execCommand('insertText', false, text)
  })

  // A link in a cell opens as it does elsewhere in the note: on a plain click
  // in rich text, on Ctrl/Cmd + click in the live preview. The editor must not
  // see that press: it would put a caret in the table (Ctrl + click adds one),
  // whose source then replaces the link before the click lands (#1700).
  const cellLinkAt = event => {
    if (event.button !== 0 || !event.target.closest) return null
    const anchor = event.target.closest('a[href]')
    // (not in the cell being typed in: a click there places the caret)
    if (!anchor || !block.contains(anchor) || anchor.closest('td, th') === block._liveEditingCell) return null
    if (!(event.ctrlKey || event.metaKey || !isSyntaxRevealed())) return null
    const href = anchor.getAttribute('href')
    return isSafeUrl(href) ? href : null
  }
  block.addEventListener('mousedown', event => {
    if (!cellLinkAt(event)) return
    event.preventDefault()
    event.stopPropagation()
  })
  block.addEventListener('click', event => {
    const href = cellLinkAt(event)
    if (!href) return
    event.preventDefault()
    event.stopPropagation()
    followLink(href)
  })

  block.addEventListener('mousedown', event => {
    if (isSyntaxRevealed() || event.button !== 0) return
    const cell = event.target.closest ? event.target.closest('td, th') : null
    if (!cell) return
    // A link or a checkbox in the cell keeps its own click
    if (event.target.closest('a, input, button')) return
    // (a drag from here to another cell selects the cells between)
    startCellRangeDrag(view, block, cell)
    if (cell === block._liveEditingCell) return
    event.preventDefault()
    startTableCellEdit(view, block, cell, false, { x: event.clientX, y: event.clientY })
  })

  // The menu opens on the cell being typed in too; Shift + right click leaves
  // the browser's own menu (paste, spelling)
  block.addEventListener('contextmenu', event => {
    if (view.state.readOnly || event.shiftKey) return
    const cell = event.target.closest ? event.target.closest('td, th') : null
    if (!cell || typeof window.showMdTableContextMenuForCell !== 'function') return
    if (window.showMdTableContextMenuForCell(event.clientX, event.clientY, cell)) {
      event.preventDefault()
      event.stopPropagation()
    }
  })
}

// --- Several cells selected (rich text) -------------------------------------
// A drag from one cell to another selects the rectangle of cells between
// them. Ctrl/Cmd+C copies them (an HTML table, each cell carrying its
// Markdown in data-md, plus tab-separated text, so a spreadsheet takes them), Ctrl/Cmd+X cuts them,
// Delete/Backspace empties them, Ctrl/Cmd+Z and Y undo and redo, the format
// buttons and shortcuts format the text of each (formatSelectedCells), Escape
// or a click drops the selection. Cells
// copied this way, from a web page table or from a spreadsheet, pasted in a cell
// being typed in fill the cells from there, rows and columns added as needed.
// The selection is kept as row and column indexes: the cells themselves are
// replaced each time the table is drawn again.

const CELL_RANGE_CLASS = 'pz-cell-selected'
const CELLS_CLIPBOARD_MARKER = '<!-- poznote-table-cells -->'
const INTERNAL_CLIPBOARD_MARKER = '<!-- poznote-internal -->'
let cellRangeDrag = null // { view, block, row, col } while the button is down
let cellRange = null // { view, block, anchor: [row, col], focus: [row, col] }
let cellRangeClipboard = null // { html, text } for the next copy event
let cellRangeListening = false

function cellIndexes(block, cell) {
  const row = cell.closest('tr')
  const table = cell.closest('table')
  if (!row || !table || !block.contains(table)) return null
  return [Array.from(table.querySelectorAll('tr')).indexOf(row), Array.from(row.children).indexOf(cell)]
}

function cellRangeRect(range) {
  return {
    r1: Math.min(range.anchor[0], range.focus[0]),
    r2: Math.max(range.anchor[0], range.focus[0]),
    c1: Math.min(range.anchor[1], range.focus[1]),
    c2: Math.max(range.anchor[1], range.focus[1])
  }
}

function cellRangeCells(range) {
  const rect = cellRangeRect(range)
  const rows = range.block.querySelectorAll('tr')
  const cells = []
  for (let r = rect.r1; r <= rect.r2; r++) {
    for (let c = rect.c1; c <= rect.c2; c++) {
      const cell = rows[r] ? rows[r].children[c] : null
      if (cell) cells.push(cell)
    }
  }
  return cells
}

function paintCellRange() {
  document.querySelectorAll('.cm-live-block-table .' + CELL_RANGE_CLASS).forEach(cell => cell.classList.remove(CELL_RANGE_CLASS))
  if (cellRange && cellRange.block.isConnected) cellRangeCells(cellRange).forEach(cell => cell.classList.add(CELL_RANGE_CLASS))
}

function clearCellRange() {
  cellRange = null
  paintCellRange()
  announceCellRange()
}

// The page shows its format buttons for a selection
// (js/events-text-selection.js): the browser has none for these cells
function announceCellRange() {
  document.dispatchEvent(new Event('selectionchange'))
}

// The selection still stands for what is drawn: the table may have been drawn
// again since (an edit elsewhere in it, undo), its cells then lost the class
function cellRangeIsLive() {
  if (!cellRange || !cellRange.block.isConnected) return false
  const cells = cellRangeCells(cellRange)
  return cells.length > 0 && cells.every(cell => cell.classList.contains(CELL_RANGE_CLASS))
}

function startCellRangeDrag(view, block, cell) {
  const at = cellIndexes(block, cell)
  if (!at || view.state.readOnly) return
  ensureCellRangeListeners()
  cellRangeDrag = { view, block, row: at[0], col: at[1] }
}

function tableBlockOfElement(view, block) {
  let blockPos
  try {
    blockPos = view.posAtDOM(block)
  } catch (error) {
    return null
  }
  return getRenderedBlocks(view.state.doc).find(candidate => candidate.kind === 'table' && blockPos >= candidate.from && blockPos <= candidate.to) || null
}

// The table's source as cells: rows[r][c] the Markdown of each drawn cell
// (row 0 the header), separator the cells of the |---|---| line
function readTableSource(doc, tableBlock) {
  const first = doc.lineAt(tableBlock.from).number
  const last = doc.lineAt(tableBlock.to).number
  const cellsOf = text => getTableLineCells(text).map(cell => text.slice(cell.from, cell.to))
  const rows = []
  let separator = []
  for (let number = first; number <= last; number++) {
    const cells = cellsOf(doc.line(number).text)
    if (number === first + 1) separator = cells
    else rows.push(cells)
  }
  return { rows, separator }
}

function writeTableSource(view, tableBlock, source) {
  const columns = Math.max(source.separator.length, ...source.rows.map(row => row.length))
  const pad = (cells, filler) => cells.concat(Array(Math.max(0, columns - cells.length)).fill(filler))
  const line = cells => '| ' + cells.map(cell => cell || ' ').join(' | ') + ' |'
  const lines = source.rows.map(row => line(pad(row, '')))
  lines.splice(1, 0, line(pad(source.separator, '---')))
  view.dispatch({
    changes: { from: tableBlock.from, to: tableBlock.to, insert: lines.join('\n') },
    userEvent: 'input'
  })
}

// Where the text of the selected cells is in the source, empty cells left out
function cellRangeTextRanges() {
  const tableBlock = cellRange ? tableBlockOfElement(cellRange.view, cellRange.block) : null
  if (!tableBlock) return []
  const doc = cellRange.view.state.doc
  const first = doc.lineAt(tableBlock.from).number
  const last = doc.lineAt(tableBlock.to).number
  const rect = cellRangeRect(cellRange)
  const ranges = []
  for (let r = rect.r1; r <= rect.r2; r++) {
    // (row 0 is the header, the |---| line comes after it)
    const number = first + (r === 0 ? 0 : r + 1)
    if (number > last) break
    const line = doc.line(number)
    getTableLineCells(line.text).slice(rect.c1, rect.c2 + 1).forEach(cell => {
      if (cell.to > cell.from) ranges.push({ from: line.from + cell.from, to: line.from + cell.to })
    })
  }
  return ranges
}

// The cells selected in that editor, for the page: where they are on screen.
// null when there are none, or when some text is selected instead.
export function getSelectedCells(view) {
  if (!cellRangeIsLive() || cellRange.view !== view || view.state.readOnly) return null
  const selection = window.getSelection()
  if (selection && !selection.isCollapsed) return null
  const boxes = cellRangeCells(cellRange).map(cell => cell.getBoundingClientRect())
  const left = Math.min(...boxes.map(box => box.left))
  const top = Math.min(...boxes.map(box => box.top))
  const right = Math.max(...boxes.map(box => box.right))
  const bottom = Math.max(...boxes.map(box => box.bottom))
  return { left, top, right, bottom, width: right - left, height: bottom - top }
}

// A format over the selected cells, around the text of each. As over several
// lines, it goes off when every cell has it and on otherwise. One change, so
// one undo; the cells stay selected. `format`: { pair: [prefix, suffix] }, or
// { clear: property } (see clearSpanChanges). False when no cell is selected.
export function formatSelectedCells(view, format) {
  if (!getSelectedCells(view)) return false
  const { state } = view
  const ranges = cellRangeTextRanges()
  let results
  if (format.pair) {
    const wrapCells = onOnly => ranges
      .map(range => wrapSelectionLines(state, range.from, range.to, format.pair[0], format.pair[1], onOnly))
      .filter(Boolean)
    results = wrapCells(false)
    if (results.some(result => result.off) && results.some(result => result.on)) results = wrapCells(true)
  } else {
    results = ranges.map(range => clearSpanChanges(state, range.from, range.to, format.clear)).filter(Boolean)
  }
  const changes = results.flatMap(result => result.changes)
  if (changes.length) view.dispatch({ changes, userEvent: 'input' })
  announceCellRange()
  return true
}

// Whether every selected cell is in that format; null when no cell is selected
export function areSelectedCellsFormatted(view, prefix) {
  if (!getSelectedCells(view)) return null
  const ranges = cellRangeTextRanges()
  return ranges.length > 0 && ranges.every(range => isRangeInFormat(view.state, range, prefix))
}

// Empties the selected cells (Delete, Backspace, Cut)
function clearCellRangeContents() {
  const range = cellRange
  const tableBlock = range ? tableBlockOfElement(range.view, range.block) : null
  if (!tableBlock) return
  const source = readTableSource(range.view.state.doc, tableBlock)
  const rect = cellRangeRect(range)
  for (let r = rect.r1; r <= rect.r2; r++) {
    for (let c = rect.c1; c <= rect.c2; c++) {
      if (source.rows[r] && c < source.rows[r].length) source.rows[r][c] = ''
    }
  }
  writeTableSource(range.view, tableBlock, source)
  // (drawn again: the same cells take the highlight back)
  requestAnimationFrame(paintCellRange)
}

function escapeHtmlAttribute(text) {
  return String(text).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
}

function cellRangeClipboardPayload() {
  const range = cellRange
  const tableBlock = tableBlockOfElement(range.view, range.block)
  const source = tableBlock ? readTableSource(range.view.state.doc, tableBlock) : { rows: [] }
  const rect = cellRangeRect(range)
  const rows = range.block.querySelectorAll('tr')
  const htmlRows = []
  const textRows = []
  for (let r = rect.r1; r <= rect.r2; r++) {
    const htmlCells = []
    const textCells = []
    for (let c = rect.c1; c <= rect.c2; c++) {
      const cell = rows[r] ? rows[r].children[c] : null
      const markdown = source.rows[r] && source.rows[r][c] !== undefined ? source.rows[r][c] : ''
      htmlCells.push('<td data-md="' + escapeHtmlAttribute(markdown) + '">' + (cell ? cell.innerHTML : '') + '</td>')
      textCells.push(cell ? cell.textContent.replace(/ /g, ' ').replace(/\s+/g, ' ').trim() : '')
    }
    htmlRows.push('<tr>' + htmlCells.join('') + '</tr>')
    textRows.push(textCells.join('\t'))
  }
  return {
    html: CELLS_CLIPBOARD_MARKER + INTERNAL_CLIPBOARD_MARKER + '<table><tbody>' + htmlRows.join('') + '</tbody></table>',
    text: textRows.join('\n')
  }
}

// execCommand('copy') needs a selection: an offscreen one, the copy event
// below writes the cells
function copyCellRange(cut) {
  cellRangeClipboard = cellRangeClipboardPayload()
  const temp = document.createElement('span')
  temp.textContent = '​'
  temp.style.cssText = 'position:fixed;left:-9999px;top:0;'
  document.body.appendChild(temp)
  const selection = window.getSelection()
  const range = document.createRange()
  range.selectNodeContents(temp)
  selection.removeAllRanges()
  selection.addRange(range)
  try {
    document.execCommand('copy')
  } catch (error) {
    console.error('Cell copy error:', error)
  }
  selection.removeAllRanges()
  temp.remove()
  cellRangeClipboard = null
  if (cut) clearCellRangeContents()
}

// The inline Markdown of a cell copied from an HTML table (a cell holds
// nothing else): bold, italics, strikethrough, highlight, code, links, images
function cellHtmlToMarkdown(node) {
  if (node.nodeType === 3) return node.data.replace(/\s+/g, ' ')
  if (node.nodeType !== 1) return ''
  const tag = node.nodeName.toLowerCase()
  if (tag === 'br') return '\n'
  if (tag === 'img') return node.getAttribute('src') ? '![' + (node.getAttribute('alt') || '') + '](' + node.getAttribute('src') + ')' : ''
  const inner = Array.from(node.childNodes).map(cellHtmlToMarkdown).join('')
  if (!inner.trim()) return inner
  const wrap = mark => mark + inner.trim() + mark
  if (tag === 'strong' || tag === 'b') return wrap('**')
  if (tag === 'em' || tag === 'i') return wrap('*')
  if (tag === 's' || tag === 'del' || tag === 'strike') return wrap('~~')
  if (tag === 'mark') return wrap('==')
  if (tag === 'code') return wrap('`')
  if (tag === 'a' && node.getAttribute('href')) return '[' + inner.trim() + '](' + node.getAttribute('href') + ')'
  if (/^(p|div|li|h[1-6])$/.test(tag)) return '\n' + inner + '\n'
  return inner
}

// Cells on the clipboard as a grid of Markdown, or null for anything else
// (one value, or text that is not tab-separated: typed into the cell as it is)
function parseClipboardCells(clipboardData) {
  const html = clipboardData.getData('text/html')
  const plain = clipboardData.getData('text/plain')
  const toCell = text => String(text || '').replace(/\r\n?/g, '\n').trim()
    .replace(/[ \t]*\n[ \t]*/g, '<br>').replace(/\\?\|/g, '\\|')
  let grid = null
  if (html && /<t[rdh]\b/i.test(html)) {
    const doc = new DOMParser().parseFromString(/<table\b/i.test(html) ? html : '<table>' + html + '</table>', 'text/html')
    const table = doc.querySelector('table')
    if (table && table.rows.length) {
      grid = Array.from(table.rows).map(row => Array.from(row.cells).map(cell =>
        cell.hasAttribute('data-md') ? cell.getAttribute('data-md') : toCell(cellHtmlToMarkdown(cell))))
    }
  }
  if (!grid && plain && plain.indexOf('\t') !== -1) {
    grid = plain.replace(/\r\n?/g, '\n').replace(/\n+$/, '').split('\n').map(line => line.split('\t').map(toCell))
  }
  if (!grid || !grid.length) return null
  return grid.length > 1 || grid[0].length > 1 ? grid : null
}

function pasteCellGrid(view, block, cell, grid) {
  const at = cellIndexes(block, cell)
  if (!at || !block._liveFinishEdit) return false
  // What was typed in the cell first, then the cells written over
  block._liveFinishEdit(true)
  const tableBlock = tableBlockOfElement(view, block)
  if (!tableBlock) return false
  const source = readTableSource(view.state.doc, tableBlock)
  const columns = Math.max(source.separator.length, ...source.rows.map(row => row.length))
  grid.forEach((values, r) => {
    const rowIndex = at[0] + r
    while (source.rows.length <= rowIndex) source.rows.push(Array(columns).fill(''))
    values.forEach((value, c) => {
      const row = source.rows[rowIndex]
      while (row.length <= at[1] + c) row.push('')
      row[at[1] + c] = value
    })
  })
  writeTableSource(view, tableBlock, source)
  // The cells pasted stay selected
  cellRange = {
    view,
    block,
    anchor: at,
    focus: [at[0] + grid.length - 1, at[1] + Math.max(...grid.map(values => values.length)) - 1]
  }
  requestAnimationFrame(() => {
    paintCellRange()
    announceCellRange()
  })
  return true
}

function ensureCellRangeListeners() {
  if (cellRangeListening) return
  cellRangeListening = true

  // A left click anywhere drops the selection (a drag may start a new one),
  // but on the format buttons and their palettes, which are for these cells
  window.addEventListener('mousedown', event => {
    if (event.button !== 0 || !cellRange) return
    if (event.target.closest && event.target.closest('.text-format-btn, .floating-format-toolbar, .color-palette-popup')) return
    clearCellRange()
  }, true)

  document.addEventListener('mouseover', event => {
    const drag = cellRangeDrag
    if (!drag || !event.target.closest) return
    const cell = event.target.closest('td, th')
    const at = cell && drag.block.contains(cell) ? cellIndexes(drag.block, cell) : null
    if (!at) return
    // While in the cell it started from, the drag selects its text
    if (!cellRange && at[0] === drag.row && at[1] === drag.col) return
    if (!cellRange) {
      // The cell being typed in is written back first (drawn again if it changed)
      if (drag.block._liveFinishEdit) drag.block._liveFinishEdit(true)
      cellRange = { view: drag.view, block: drag.block, anchor: [drag.row, drag.col], focus: at }
    } else {
      cellRange.focus = at
    }
    paintCellRange()
    const selection = window.getSelection()
    if (selection && selection.rangeCount) selection.removeAllRanges()
  })

  document.addEventListener('mousemove', () => {
    if (!cellRangeDrag || !cellRange) return
    const selection = window.getSelection()
    if (selection && !selection.isCollapsed) selection.removeAllRanges()
  })

  document.addEventListener('mouseup', () => {
    cellRangeDrag = null
  })

  window.addEventListener('keydown', event => {
    if (!cellRange) return
    if (!cellRangeIsLive()) {
      clearCellRange()
      return
    }
    const key = window.poznoteShortcutKey ? window.poznoteShortcutKey(event) : (event.key || '').toLowerCase()
    const mod = event.ctrlKey || event.metaKey
    if (mod && (key === 'c' || key === 'x')) {
      event.preventDefault()
      event.stopPropagation()
      copyCellRange(key === 'x')
    } else if (!mod && (key === 'delete' || key === 'backspace')) {
      event.preventDefault()
      event.stopPropagation()
      clearCellRangeContents()
    } else if (mod && !event.altKey && (key === 'z' || key === 'y')) {
      // Undo and redo, the focus being nowhere once the cells are selected;
      // the cells stay selected
      event.preventDefault()
      event.stopPropagation()
      if (key === 'y' || event.shiftKey) redo(cellRange.view)
      else undo(cellRange.view)
      requestAnimationFrame(() => {
        paintCellRange()
        announceCellRange()
      })
    } else if (formatShortcutOf(event)) {
      event.preventDefault()
      event.stopPropagation()
      const format = formatShortcutOf(event)
      formatSelectedCells(cellRange.view, format.pair ? format : { clear: '' })
    } else if (key === 'escape') {
      event.preventDefault()
      event.stopPropagation()
      clearCellRange()
    }
  }, true)

  // The browser's own Copy (Edit menu) copies the cells too
  document.addEventListener('copy', event => {
    if (!event.clipboardData) return
    const payload = cellRangeClipboard || (cellRangeIsLive() && window.getSelection().isCollapsed ? cellRangeClipboardPayload() : null)
    if (!payload) return
    event.clipboardData.setData('text/html', payload.html)
    event.clipboardData.setData('text/plain', payload.text)
    event.preventDefault()
    event.stopPropagation()
    cellRangeClipboard = null
  }, true)
}

// --- Tables reached from the page (js/table-toolbar.js) ------------
// The table bar and the row/column buttons change a table through its source,
// by line (js/table-context-menu.js). They ask here where a table and a cell
// are, and where to put the caret once the table changed. A table is named by
// its first line (counted from 0), rows as they are drawn: 0 is the header.

// The cells of a table line: start/stop between two pipes, from/to around the
// text (the spaces taken off)
function getTableLineCells(text) {
  const pipes = []
  for (let index = 0; index < text.length; index++) {
    if (text.charAt(index) === '|' && text.charAt(index - 1) !== '\\') pipes.push(index)
  }
  const edges = /^\s*\|/.test(text) ? pipes.slice() : [-1].concat(pipes)
  if (!/\|\s*$/.test(text)) edges.push(text.length)
  const cells = []
  for (let index = 0; index + 1 < edges.length; index++) {
    const start = edges[index] + 1
    const stop = edges[index + 1]
    const raw = text.slice(start, stop)
    const from = start + raw.length - raw.trimStart().length
    cells.push({ start, stop, from, to: from + raw.trim().length })
  }
  return cells
}

function describeTable(doc, tableBlock, rowIndex, cellIndex) {
  const first = doc.lineAt(tableBlock.from).number
  const columns = getTableLineCells(doc.line(first).text).length
  const column = Math.max(0, Math.min(cellIndex, columns - 1))
  const separatorText = doc.line(first + 1).text
  const separator = getTableLineCells(separatorText)[column]
  const mark = separator ? separatorText.slice(separator.from, separator.to) : ''
  return {
    startLine: first - 1,
    rowIndex,
    cellIndex: column,
    rowCount: doc.lineAt(tableBlock.to).number - first,
    columnCount: columns,
    align: /^:-+:$/.test(mark) ? 'center' : (mark.endsWith('-:') ? 'right' : (mark.startsWith(':-') ? 'left' : null)),
    from: tableBlock.from,
    to: tableBlock.to
  }
}

function findTableBlockAtLine(doc, startLine) {
  if (startLine < 0 || startLine + 1 > doc.lines) return null
  const from = doc.line(startLine + 1).from
  return getRenderedBlocks(doc).find(candidate => candidate.kind === 'table' && candidate.from === from) || null
}

// The table and the cell the caret is in, while the table shows as source
// (the live preview, the editor of the classic and split views), or null
export function getTableCellAtSelection(view) {
  return getTableCellAt(view, view.state.selection.main)
}

// range: { from, to, head }, a position in the note for all three
export function getTableCellAt(view, range) {
  const doc = view.state.doc
  const tableBlock = getRenderedBlocks(doc).find(candidate => candidate.kind === 'table' && range.head >= candidate.from && range.head <= candidate.to)
  if (!tableBlock || range.from < tableBlock.from || range.to > tableBlock.to) return null
  // (a drawn table: the caret can only be at its edge)
  if (findTableBlockElement(view, tableBlock.from)) return null
  const line = doc.lineAt(range.head)
  const offset = line.number - doc.lineAt(tableBlock.from).number
  const cells = getTableLineCells(line.text)
  const column = range.head - line.from
  const cellIndex = cells.findIndex(cell => column <= cell.stop)
  // (the |---|---| line stands for the header: what it holds is the columns)
  return describeTable(doc, tableBlock, offset <= 1 ? 0 : offset - 1, cellIndex < 0 ? cells.length - 1 : cellIndex)
}

// The same for a cell of a drawn table
export function getTableCellTarget(view, cell) {
  const block = cell && cell.closest ? cell.closest('.cm-live-block-table') : null
  if (!block) return null
  const located = locateTableCell(view, block, cell)
  return located ? describeTable(view.state.doc, located.tableBlock, located.rowIndex, located.cellIndex) : null
}

// The drawn table that stands for the table starting on that line, or null
// (shown as source)
export function getTableBlockElement(view, startLine) {
  const tableBlock = findTableBlockAtLine(view.state.doc, startLine)
  return tableBlock ? findTableBlockElement(view, tableBlock.from) : null
}

// Writes back the cell being typed in, if any
export function finishTableCellEdit(view) {
  const cell = view.dom.querySelector('.cm-live-cell-editing')
  const block = cell ? cell.closest('.cm-live-block-table') : null
  if (block && block._liveFinishEdit) block._liveFinishEdit(true)
}

// Goes to a cell: rich text opens it for typing, the source puts the caret at
// the end of its text (select: the whole text, what Tab does)
export function focusTableCell(view, startLine, rowIndex, cellIndex, select) {
  const doc = view.state.doc
  const tableBlock = findTableBlockAtLine(doc, startLine)
  if (!tableBlock) return false
  if (!isSyntaxRevealed() && findTableBlockElement(view, tableBlock.from)) {
    requestAnimationFrame(() => editTableCellAt(view, tableBlock.from, rowIndex, cellIndex, select))
    return true
  }
  const first = doc.lineAt(tableBlock.from).number
  const line = doc.line(Math.min(doc.lineAt(tableBlock.to).number, first + (rowIndex === 0 ? 0 : rowIndex + 1)))
  const cells = getTableLineCells(line.text)
  const cell = cells[Math.max(0, Math.min(cellIndex, cells.length - 1))]
  if (!cell) return false
  // (an empty cell: past the space that follows the pipe)
  const head = line.from + (cell.from === cell.to ? Math.min(cell.start + 1, cell.stop) : cell.to)
  const anchor = select && cell.from !== cell.to ? line.from + cell.from : head
  view.dispatch({ selection: { anchor, head }, scrollIntoView: true })
  view.focus()
  return true
}

// Shift+Enter in the source of a table: a line break in the cell, <br>, the
// row staying on its line (a newline would cut the table in two)
export function insertTableLineBreak(view) {
  if (view.state.readOnly) return false
  const range = view.state.selection.main
  const at = getTableCellAt(view, range)
  if (!at || view.state.doc.lineAt(range.from).number !== view.state.doc.lineAt(range.to).number) return false
  // (the |---|---| line has no text to break)
  if (view.state.doc.lineAt(range.head).number === view.state.doc.lineAt(at.from).number + 1) return true
  view.dispatch({
    changes: { from: range.from, to: range.to, insert: '<br>' },
    selection: { anchor: range.from + 4 },
    scrollIntoView: true,
    userEvent: 'input'
  })
  return true
}

// Tab / Shift+Tab in the source of a table: the next or previous cell, and
// out of the last cell a new row (rich text does the same in its drawn cells)
export function moveTableCell(view, backward) {
  if (view.state.readOnly) return false
  const { doc } = view.state
  const range = view.state.selection.main
  if (doc.lineAt(range.from).number !== doc.lineAt(range.to).number) return false
  const at = getTableCellAtSelection(view)
  if (!at) return false
  let rowIndex = at.rowIndex
  let cellIndex = at.cellIndex + (backward ? -1 : 1)
  if (cellIndex >= at.columnCount) {
    cellIndex = 0
    rowIndex++
  } else if (cellIndex < 0) {
    cellIndex = at.columnCount - 1
    rowIndex--
  }
  if (rowIndex < 0) return true
  if (rowIndex >= at.rowCount) {
    const lines = doc.sliceString(at.from, at.to).split('\n')
    lines.push('|' + '   |'.repeat(at.columnCount))
    const formatted = typeof window.formatMarkdownTableBlockLines === 'function' ? window.formatMarkdownTableBlockLines(lines) : null
    view.dispatch({ changes: { from: at.from, to: at.to, insert: (formatted || lines).join('\n') }, userEvent: 'input' })
  }
  return focusTableCell(view, at.startLine, rowIndex, cellIndex, true)
}

// Whether the person has placed the caret in this editor yet. A note opens
// with the caret at its very start, put there by no one: a table or diagram
// opening the note would show its source as if the caret had been taken into
// it. Until a selection, a key or an edit comes from the person, the rendered
// blocks ignore the caret (discussion #1830). A caret restored by the app
// (tab return, reload) is not the person's either.
const caretPlacedField = StateField.define({
  create() {
    return false
  },
  update(placed, transaction) {
    if (placed) return true
    return transaction.docChanged || ['select', 'input', 'delete', 'move', 'undo', 'redo']
      .some(event => transaction.isUserEvent(event))
  }
})

// The selection ranges the rendered blocks answer to: none until the person
// has placed the caret (caretPlacedField)
function placedSelectionRanges(state) {
  return state.field(caretPlacedField, false) === false ? [] : state.selection.ranges
}

// Whether the fenced block starting at pos is a Mermaid block shown as its
// diagram right now: the rule of buildRenderedBlockDecorations() below, which
// draws a block while no selection range touches it
function isMermaidBlockDrawn(state, pos) {
  if (typeof window.parseMarkdown !== 'function') return false
  const doc = state.doc
  const lineFrom = doc.lineAt(pos).from
  const block = getRenderedBlocks(doc).find(candidate => candidate.from === lineFrom)
  if (!block || block.kind !== 'mermaid') return false
  return !placedSelectionRanges(state).some(range => range.from <= block.to && range.to >= block.from)
}

// A press on a drawn diagram, or beside it, is left to js/mermaid-zoom.js
// (it selects the diagram), but the caret leaves wherever it was: a block
// whose source it was showing, after Edit diagram, is drawn again. It goes on
// the line after the diagram, or the end of the line before it, never on the
// edge of a block (which would show that block's source). The editor keeps
// or does not get the focus, as it was (discussion #1830).
window.poznoteMoveCaretPastDiagram = function (blockElement) {
  const editorDom = blockElement && blockElement.closest ? blockElement.closest('.cm-editor') : null
  const view = editorDom ? EditorView.findFromDOM(editorDom) : null
  if (!view) return false
  const doc = view.state.doc
  let at
  try {
    at = view.posAtDOM(blockElement)
  } catch (error) {
    return false
  }
  const blocks = getRenderedBlocks(doc)
  const block = blocks.find(candidate => candidate.kind === 'mermaid' && at >= candidate.from && at <= candidate.to)
  if (!block) return false
  const onABlock = pos => blocks.some(candidate => pos >= candidate.from && pos <= candidate.to)
  const first = doc.lineAt(block.from)
  const last = doc.lineAt(block.to)
  let anchor = null
  if (last.number < doc.lines && !onABlock(doc.line(last.number + 1).from)) anchor = doc.line(last.number + 1).from
  else if (first.number > 1 && !onABlock(doc.line(first.number - 1).to)) anchor = doc.line(first.number - 1).to
  if (anchor === null) return false
  const main = view.state.selection.main
  if (view.state.selection.ranges.length === 1 && main.empty && main.head === anchor) return true
  view.dispatch({ selection: { anchor }, userEvent: 'select' })
  return true
}

function buildRenderedBlockDecorations(state) {
  if (typeof window.parseMarkdown !== 'function') return Decoration.none

  const doc = state.doc
  const selection = placedSelectionRanges(state)
  const toggles = getToggles(doc)
  const decorations = []

  // Rich text: a table stays drawn whatever the caret does, it is edited in
  // its drawn form (setupTableEditing)
  const keepTables = !isSyntaxRevealed()
  getRenderedBlocks(doc).forEach(block => {
    const hasWidths = block.widthsFrom !== undefined
    const from = hasWidths ? block.widthsFrom : block.from
    if (!(keepTables && block.kind === 'table') &&
        selection.some(range => range.from <= block.to && range.to >= from)) return

    // Inside a folded toggle the block goes with the rest of its body
    const number = doc.lineAt(block.from).number
    const toggle = toggles.find(candidate => number > candidate.summaryLine && number < candidate.lastLine)
    const toggleFrom = toggle ? doc.line(toggle.firstLine).from : 0
    const toggleTo = toggle ? doc.line(toggle.lastLine).to : 0
    const folded = !!toggle && !isToggleOpen(state, toggle) &&
      !selection.some(range => range.from <= toggleTo && range.to >= toggleFrom)

    // The line of the column widths goes with the table: out of sight, and
    // drawn into it by the parser
    if (hasWidths) decorations.push(Decoration.replace({ block: true }).range(block.widthsFrom, block.widthsTo))
    decorations.push(Decoration.replace({
      widget: new RenderedBlockWidget(block.kind, doc.sliceString(from, block.to), folded),
      block: true
    }).range(block.from, block.to))
  })

  return Decoration.set(decorations, true)
}

const renderedBlocksField = StateField.define({
  create(state) {
    return buildRenderedBlockDecorations(state)
  },
  update(value, transaction) {
    if (transaction.docChanged || transaction.selection ||
        transaction.startState.field(caretPlacedField, false) !== transaction.state.field(caretPlacedField, false) ||
        transaction.effects.some(effect => effect.is(setToggleOpenEffect) || effect.is(refreshLivePreviewEffect))) {
      return buildRenderedBlockDecorations(transaction.state)
    }
    return value
  },
  provide: field => EditorView.decorations.from(field)
})

// Rich text: Bold, Italic, Strikethrough... with nothing selected write an
// empty pair of markers and leave the caret in the middle ("**|**"), for the
// text to come. Until that text is typed the pair is not what it will be:
// "****" alone on a line is a horizontal rule to Markdown, "~~~~" opens a code
// block, "====" under a paragraph turns it into a heading, and "**" is two
// stars. The pair around the caret is found here, so that it can be kept out
// of sight and out of the block rules while it is empty, and taken back out
// of the note if the caret leaves without anything having been typed.
export function findEmptyMarkerPair(state) {
  const selection = state.selection
  if (selection.ranges.length !== 1 || !selection.main.empty) return null
  const pos = selection.main.head
  const line = state.doc.lineAt(pos)
  const offset = pos - line.from

  // The pair of tags Color, Highlight and Underline write when nothing is
  // selected: <span style="color: ...">|</span>, <u>|</u>
  const opening = /<(u|span)\b([^<>]*)>$/i.exec(line.text.slice(0, offset))
  if (opening) {
    const closing = new RegExp('^</' + opening[1] + '\\s*>', 'i').exec(line.text.slice(offset))
    if (closing) {
      const styleMatch = /\bstyle\s*=\s*(["'])(.*?)\1/i.exec(opening[2])
      return {
        from: pos - opening[0].length,
        to: pos + closing[0].length,
        pos,
        line: line.number,
        marker: 'tag',
        style: styleMatch ? sanitizeSpanStyle(styleMatch[2]) : '',
        text: opening[0] + closing[0]
      }
    }
  }

  const marker = line.text.charAt(offset - 1)
  if (!marker || '*_~=`'.indexOf(marker) === -1 || line.text.charAt(offset) !== marker) return null

  let before = 0
  while (offset - 1 - before >= 0 && line.text.charAt(offset - 1 - before) === marker) before++
  let after = 0
  while (offset + after < line.text.length && line.text.charAt(offset + after) === marker) after++
  if ((marker === '~' || marker === '=') ? before !== 2 : before > 3) return null
  if (before === after) {
    return { from: pos - before, to: pos + after, pos, line: line.number, marker, text: marker.repeat(before * 2) }
  }

  // Italic asked for at the end of a bold word: "**word*|***", the pair
  // standing against the stars that close the bold. The extra markers behind
  // it must be the closing ones of a format opened earlier on the line; they
  // are hidden with the pair (hideTo), which Markdown cannot tell them from
  // while it is empty.
  const extra = after - before
  if (extra < 1 || extra > 3 || marker === '`') return null
  const head = line.text.slice(0, offset - before)
  const outer = head.lastIndexOf(marker.repeat(extra))
  if (outer === -1 || !/\S/.test(head.charAt(outer + extra)) || head.charAt(outer + extra) === marker) return null
  // (exactly that many: "***word*|**" is a caret inside the three stars that
  // close "***word", not a pair)
  if (outer > 0 && head.charAt(outer - 1) === marker) return null
  return {
    from: pos - before,
    to: pos + before,
    hideTo: pos + after,
    nested: true,
    outerFrom: line.from + outer,
    outerTo: line.from + outer + extra,
    pos,
    line: line.number,
    marker,
    text: marker.repeat(before * 2)
  }
}

// [[Title of a note]]: a link to that note, as in the preview
// (processNoteReferences in js/note-reference.js). Whether a note answers to
// the title is asked of the same route the preview asks, and remembered for a
// while: the decorations are rebuilt on every keystroke.
const NOTE_REFERENCE_REGEX = /\[\[([^\]]+)\]\]/g
const NOTE_REFERENCE_FOUND_TTL = 60000
const NOTE_REFERENCE_MISSING_TTL = 15000
const noteReferences = new Map()
const noteReferenceViews = new Set()

function refreshNoteReferenceViews(views) {
  views.forEach(view => {
    try {
      if (view.dom.isConnected) view.dispatch({ effects: refreshLivePreviewEffect.of(null) })
    } catch (error) {
      // (the editor was closed in the meantime)
    }
  })
}

// Returns { status: 'found', id }, { status: 'missing' } or null while the
// answer is not known. mayAsk is false while the title is still being typed.
function lookupNoteReference(view, title, mayAsk) {
  const workspace = typeof window.getSelectedWorkspace === 'function' ? (window.getSelectedWorkspace() || '') : ''
  const key = workspace + '\n' + title
  let entry = noteReferences.get(key)
  const age = entry && entry.at ? Date.now() - entry.at : 0
  const expired = !!entry && !!entry.status && age > (entry.status === 'found' ? NOTE_REFERENCE_FOUND_TTL : NOTE_REFERENCE_MISSING_TTL)

  if ((!entry || expired) && !mayAsk) return entry && entry.status ? entry : null
  if (!entry) {
    entry = { status: null, id: null, at: 0, asking: false, views: new Set() }
    noteReferences.set(key, entry)
  }
  if ((!entry.status || expired) && !entry.asking) {
    entry.asking = true
    entry.views.add(view)
    fetch('/api/v1/notes/resolve?reference=' + encodeURIComponent(title) + '&workspace=' + encodeURIComponent(workspace))
      .then(response => response.json().catch(() => null).then(data => {
        const before = entry.status + ':' + entry.id
        if (data && data.success && data.id) {
          entry.status = 'found'
          entry.id = String(data.id)
        } else if (response.status === 404) {
          entry.status = 'missing'
          entry.id = null
        } else if (!entry.status) {
          // A server error says nothing about the note: asked again later
          noteReferences.delete(key)
        }
        entry.at = Date.now()
        return before !== entry.status + ':' + entry.id
      }))
      .catch(() => {
        if (!entry.status) noteReferences.delete(key)
        return false
      })
      .then(changed => {
        entry.asking = false
        const views = entry.views
        entry.views = new Set()
        if (changed) refreshNoteReferenceViews(views)
      })
  } else if (entry.asking) {
    entry.views.add(view)
  }
  return entry.status ? entry : null
}

// A note was created from a missing reference, or found again on a click
// (js/note-reference.js): what was remembered no longer holds
document.addEventListener('poznote:note-references-changed', () => {
  noteReferences.clear()
  refreshNoteReferenceViews(noteReferenceViews)
})

// A link to another note opens in the app, like the same link in the preview
// (js/note-reference.js); any other opens in a new tab.
function followLink(href) {
  const internal = /(?:^|\/)index\.php\?[^#\s]*\bnote=(\d+)\b|^\?[^#\s]*\bnote=(\d+)\b/.exec(href)
  if (internal && typeof window.navigateToNote === 'function') {
    window.navigateToNote(internal[1] || internal[2])
    return
  }
  // A link to a folder ("Link to folder"): its Kanban board, in the app
  const folder = /(?:^|\/)index\.php\?(?:[^#\s]*&)?kanban=(\d+)(?:[&#]|$)/.exec(href)
  if (folder && typeof window.navigateToFolder === 'function') {
    window.navigateToFolder(folder[1])
    return
  }
  // A draw.io attachment: the diagram viewer (js/drawio-preview.js)
  if (typeof window.poznoteFollowAttachmentLink === 'function' && window.poznoteFollowAttachmentLink(href)) return
  window.open(href, '_blank', 'noopener')
}

// The link a character of the source belongs to, for a Ctrl/Cmd + click
// where nothing is drawn: the classic editor, and the address of a link the
// live preview shows as written. An address to follow, or the title of a
// [[note]]. Nothing in code.
function findSourceLinkAt(state, at) {
  const doc = state.doc
  for (let node = syntaxTree(state).resolveInner(at, 1); node; node = node.parent) {
    const name = node.name
    if (name === 'InlineCode' || name === 'FencedCode' || name === 'CodeBlock' || name === 'HTMLTag' || name === 'HTMLBlock' || name === 'Comment' || name === 'CommentBlock') return null
    let url = null
    if (name === 'URL') url = node
    else if (name === 'Link' || name === 'Image') url = node.getChild('URL')
    if (!url) continue
    const href = autolinkHref(doc.sliceString(url.from, url.to))
    return isSafeUrl(href) ? { href } : null
  }

  const line = doc.lineAt(at)
  if (line.text.indexOf('[[') === -1) return null
  NOTE_REFERENCE_REGEX.lastIndex = 0
  let match
  while ((match = NOTE_REFERENCE_REGEX.exec(line.text))) {
    const from = line.from + match.index
    const to = from + match[0].length
    const title = match[1].trim()
    if (at < from || at >= to) continue
    // (an embed of a file imported from Obsidian is no link to a note)
    const before = line.text.charAt(match.index - 1)
    if (!title || before === '\\' || before === '!') return null
    return { title }
  }
  return null
}

// Ctrl/Cmd + Enter with the caret in a [[note]], or right behind it: what
// Ctrl/Cmd + click does, without the mouse (#1711). Anywhere else the key does
// what it does in any CodeMirror editor, it opens the next line.
export function openNoteReferenceAtCaret(view) {
  const { state } = view
  const { main, ranges } = state.selection
  if (ranges.length !== 1 || !main.empty || typeof window.openBrokenNoteReference !== 'function') return false
  const link = findSourceLinkAt(state, main.head) || (main.head > 0 ? findSourceLinkAt(state, main.head - 1) : null)
  if (!link || !link.title) return false
  // finds the note of that title, or offers to create it (js/note-reference.js)
  window.openBrokenNoteReference(link.title, view.dom.closest('.noteentry[data-note-id]'))
  return true
}

function sourceLinkAtEvent(view, event) {
  if (!(event.ctrlKey || event.metaKey) || event.altKey) return null
  const target = event.target && event.target.nodeType === 1 ? event.target : event.target && event.target.parentElement
  if (!target || !view.contentDOM.contains(target)) return null
  // a drawn link has its own handler (livePreviewPlugin), a widget its own text
  if (target.closest('[data-live-href], [data-live-missing-note]')) return null
  const widget = target.closest('[contenteditable="false"]')
  if (widget && view.contentDOM.contains(widget)) return null
  const hit = view.posAndSideAtCoords({ x: event.clientX, y: event.clientY })
  if (!hit) return null
  const at = hit.assoc > 0 ? hit.pos : hit.pos - 1
  if (at < 0 || at >= view.state.doc.length) return null
  return findSourceLinkAt(view.state, at)
}

// With Ctrl/Cmd held, the pointer says which text is a link
const MOD_LINK_HOVER_CLASS = 'cm-mod-link-hover'

const sourceLinkHover = ViewPlugin.fromClass(class {
  constructor(view) {
    this.view = view
    this.pointer = null
    this.onKey = event => {
      if (event.key !== 'Control' && event.key !== 'Meta') return
      this.refresh(this.pointer && Object.assign({}, this.pointer, { ctrlKey: event.ctrlKey, metaKey: event.metaKey, altKey: event.altKey }))
    }
    this.onBlur = () => this.refresh(null)
    document.addEventListener('keydown', this.onKey)
    document.addEventListener('keyup', this.onKey)
    window.addEventListener('blur', this.onBlur)
  }

  refresh(event) {
    let over = false
    if (event && (event.ctrlKey || event.metaKey) && !event.altKey) {
      const target = event.target && event.target.nodeType === 1 ? event.target : event.target && event.target.parentElement
      const drawn = target && this.view.contentDOM.contains(target) && target.closest('[data-live-href], [data-live-missing-note]')
      over = !!drawn || !!sourceLinkAtEvent(this.view, event)
    }
    this.view.contentDOM.classList.toggle(MOD_LINK_HOVER_CLASS, over)
  }

  destroy() {
    document.removeEventListener('keydown', this.onKey)
    document.removeEventListener('keyup', this.onKey)
    window.removeEventListener('blur', this.onBlur)
  }
}, {
  eventHandlers: {
    mousemove(event) {
      this.pointer = { target: event.target, clientX: event.clientX, clientY: event.clientY }
      this.refresh(event)
    },
    mouseleave() {
      this.pointer = null
      this.refresh(null)
    }
  }
})

export const sourceLinkClicks = [
  sourceLinkHover,
  EditorView.domEventHandlers({
    // the caret stays where it is, the click below opens the link
    mousedown(event, view) {
      if (event.button !== 0 || !sourceLinkAtEvent(view, event)) return false
      event.preventDefault()
      return true
    },

    click(event, view) {
      const link = event.button === 0 ? sourceLinkAtEvent(view, event) : null
      if (!link) return false
      if (link.href) {
        followLink(link.href)
      } else if (typeof window.openBrokenNoteReference === 'function') {
        // finds the note of that title, or offers to create it (js/note-reference.js)
        window.openBrokenNoteReference(link.title, view.dom.closest('.noteentry[data-note-id]'))
      }
      event.preventDefault()
      return true
    }
  })
]

// What stands in the middle of an empty pair until its text is typed. The
// two halves of the pair are text of no size, and a caret drawn between them
// had no height: this gives it one. For inline code it is also the start of
// the code's grey ground, so that one sees where the code will go.
class EmptyPairWidget extends WidgetType {
  constructor(marker, style) {
    super()
    this.marker = marker
    this.style = style || ''
  }

  eq(other) {
    return other.marker === this.marker && other.style === this.style
  }

  toDOM() {
    const strut = document.createElement('span')
    strut.className = 'cm-live-pair-strut' + (this.marker === '`' ? ' cm-live-pair-code' : '')
    strut.setAttribute('aria-hidden', 'true')
    // A colour or a highlight about to be typed in: a mark in that colour
    if (this.style) {
      strut.classList.add('cm-live-pair-color')
      strut.setAttribute('style', this.style)
    }
    return strut
  }

  ignoreEvent() {
    return false
  }
}

// Literal typing, the other half of the "Rich text" view (the syntax is never
// shown, markdown_live_show_syntax off): what is typed is text, never formatting.
// A character Markdown would read as syntax where it is typed goes into the
// source behind a backslash, which the note then shows as the plain character
// (the backslash itself is hidden with the rest of the syntax). Formatting
// comes from the toolbar, the shortcuts, the slash menu and the right-click
// menu, which write their Markdown themselves and do not come through here;
// nor does pasted text, which keeps its Markdown.
function isSyntaxRevealed() {
  return !!document.body && document.body.getAttribute('data-markdown-live-syntax') === '1'
}

// Places where what is typed is the source itself: code, the source of a
// table or of a formula while it is open for editing
function isRawTypingContext(state, pos) {
  for (let node = syntaxTree(state).resolveInner(pos, -1); node; node = node.parent) {
    if (['FencedCode', 'CodeBlock', 'InlineCode', 'CodeText'].includes(node.name)) return true
  }
  if (getRenderedBlocks(state.doc).some(block => pos >= block.from && pos <= block.to)) return true

  const line = state.doc.lineAt(pos)
  const offset = pos - line.from
  for (const regex of [DISPLAY_MATH_REGEX, INLINE_MATH_REGEX]) {
    regex.lastIndex = 0
    let match
    while ((match = regex.exec(line.text))) {
      if (offset > match.index && offset < match.index + match[0].length) return true
    }
  }
  return false
}

const LINE_PREFIX_REGEX = new RegExp('^\\s*(?:(?:[-*+]|\\d+[.)]|' + LETTERED_MARKER_SOURCE + ')\\s+|>\\s?)*\\s*$')

// `before` is the text of the line up to the character being typed
function needsEscape(character, before) {
  const previous = before.slice(-1)
  const lineStart = LINE_PREFIX_REGEX.test(before)

  switch (character) {
    case '*':
    case '`':
    case '[':
    case '<':
    case '$':
    case '\\':
      return true
    case '_':
      // snake_case is not emphasis: only an underscore that could open one
      return !/[A-Za-z0-9]/.test(previous)
    case '~':
      return previous === '~'
    case '=':
      return previous === '=' || lineStart
    case '#':
    case '>':
    case '-':
    case '+':
    case '|':
      return lineStart
    case '.':
    case ')':
      // "1." and "1)" open a numbered list
      return /^\s*\d{1,9}$/.test(before)
    default:
      return false
  }
}

// Rich text, in a code block whose fences are not shown.
function findClosedFence(state, pos) {
  for (const side of [-1, 1]) {
    for (let node = syntaxTree(state).resolveInner(pos, side); node; node = node.parent) {
      if (node.name !== 'FencedCode') continue
      const marks = node.getChildren('CodeMark')
      const first = state.doc.lineAt(node.from)
      const last = state.doc.lineAt(node.to)
      if (marks.length > 1 && last.number > first.number && marks[marks.length - 1].from >= last.from) {
        return { first, last }
      }
      return null
    }
  }
  return null
}

// Out of the block, onto the line under it, made if there is none (or if the
// one there has text on it)
function leaveFenceChanges(state, fence) {
  const doc = state.doc
  const next = fence.last.number < doc.lines ? doc.line(fence.last.number + 1) : null
  if (next && !next.text.trim()) return { changes: [], target: next.from }
  return { changes: [{ from: fence.last.to, insert: '\n' }], target: fence.last.to + 1 }
}

// Enter on an empty last line of the block, or on the (invisible) line of its
// closing fence, leaves the block: without it Enter only ever adds lines of
// code, and a block ending the note could not be left at all.
function leaveCodeBlockOnEnter(view) {
  if (isSyntaxRevealed() || view.state.readOnly) return false
  const { state } = view
  const main = state.selection.main
  if (!main.empty) return false
  const fence = findClosedFence(state, main.head)
  if (!fence) return false

  const line = state.doc.lineAt(main.head)
  const onClosingFence = line.number === fence.last.number
  const onEmptyLastLine = line.number === fence.last.number - 1 && line.number > fence.first.number && !line.text.trim()
  if (!onClosingFence && !onEmptyLastLine) return false

  const leave = leaveFenceChanges(state, fence)
  const changes = leave.changes.slice()
  // The empty line that asked to leave goes, unless it is all the block holds
  if (onEmptyLastLine && line.number - 1 > fence.first.number) {
    changes.push({ from: line.from - 1, to: line.to })
  }
  const transaction = state.update({ changes })
  view.dispatch({
    changes,
    selection: { anchor: transaction.changes.mapPos(leave.target, 1) },
    userEvent: 'input',
    scrollIntoView: true
  })
  return true
}

// Arrow down from the last line of a block that ends the note
function leaveCodeBlockOnArrowDown(view) {
  if (isSyntaxRevealed() || view.state.readOnly) return false
  const { state } = view
  const main = state.selection.main
  if (!main.empty) return false
  const fence = findClosedFence(state, main.head)
  if (!fence || fence.last.number < state.doc.lines) return false
  if (state.doc.lineAt(main.head).number < fence.last.number - 1) return false

  view.dispatch({
    changes: { from: fence.last.to, insert: '\n' },
    selection: { anchor: fence.last.to + 1 },
    userEvent: 'input',
    scrollIntoView: true
  })
  return true
}

// The outermost quote (or callout) whose last line is `line`, else null. A
// lazy continuation line (text glued under a "> line") belongs to the quote
// for Markdown, so the syntax tree says where the quote ends, not the ">".
function quoteEndingAt(state, line) {
  if (!line.length) return null
  const indent = /^\s*/.exec(line.text)[0].length
  let quote = null
  for (let node = syntaxTree(state).resolveInner(line.from + indent, 1); node; node = node.parent) {
    if (node.name === 'Blockquote') quote = node
  }
  if (!quote || state.doc.lineAt(quote.to).number !== line.number) return null
  return quote
}

// Live preview and Rich text: arrow down on the last line of a quote that
// ends the note leaves the quote, on a new line under it, as a code block or
// a table does. Two line breaks: a line of text glued under a quote is one
// more line of it for Markdown (lazy continuation). Elsewhere the line under
// the quote is already there and the arrow goes to it as usual
// (quoteNeighbourInsert keeps what is typed there out of the quote).
function leaveQuoteOnArrowDown(view) {
  if (view.state.readOnly) return false
  const { state } = view
  const main = state.selection.main
  if (!main.empty) return false
  const line = state.doc.lineAt(main.head)
  if (line.number !== state.doc.lines || !quoteEndingAt(state, line)) return false
  // On the last row of a wrapped line only: above it the arrow goes down a row
  if (view.moveToLineBoundary(main, true, true).head < line.to) return false

  view.dispatch({
    changes: { from: line.to, insert: '\n\n' },
    selection: { anchor: line.to + 2 },
    userEvent: 'input',
    scrollIntoView: true
  })
  return true
}

// Rich text: the markers of bold, italic, strikethrough and highlight only
// count when they touch their text. A space typed at the very end of a bold
// word would give "**word **", which Markdown reads as plain text between
// stray stars, and the same goes for a space typed at its very start or for a
// line broken there. The two functions below find the hidden markers the caret
// is standing against, on the inside: the closing ones in front of it
// (returns where they end) and the opening ones behind it (where they start).
const HIGHLIGHT_REGEX = /==(?=\S)([\s\S]*?\S)==/g

function isPairMark(node) {
  return node.name === 'EmphasisMark' || node.name === 'StrikethroughMark'
}

function findHighlightEdges(state, pos) {
  return highlightEdgesIn(state.doc.lineAt(pos))
}

function highlightEdgesIn(line) {
  const edges = []
  if (line.text.indexOf('==') === -1) return edges
  HIGHLIGHT_REGEX.lastIndex = 0
  let match
  while ((match = HIGHLIGHT_REGEX.exec(line.text))) {
    const from = line.from + match.index
    edges.push({ from, to: from + match[0].length })
  }
  return edges
}

function findClosingMarksEnd(state, pos) {
  const tree = syntaxTree(state)
  const highlights = findHighlightEdges(state, pos)
  let end = pos
  for (;;) {
    const node = tree.resolveInner(end, 1)
    if (isPairMark(node) && node.from === end && node.parent && node.to === node.parent.to) {
      end = node.to
      continue
    }
    const at = end
    if (highlights.some(highlight => highlight.to - 2 === at)) {
      end += 2
      continue
    }
    return end
  }
}

function findOpeningMarksStart(state, pos) {
  const tree = syntaxTree(state)
  const highlights = findHighlightEdges(state, pos)
  let start = pos
  for (;;) {
    const node = tree.resolveInner(start, -1)
    if (isPairMark(node) && node.to === start && node.parent && node.from === node.parent.from) {
      start = node.from
      continue
    }
    const at = start
    if (highlights.some(highlight => highlight.from + 2 === at)) {
      start -= 2
      continue
    }
    return start
  }
}

// "Back to normal text" of the command menus (js/slash-command.js): is the
// caret inside bold, italic, strikethrough, inline code, a highlight, an
// underline or a colour, and where does the outermost of them end. Read from
// the source, so it answers the same in every view of the editor.
function spanStyleProperty(tag) {
  const match = /^<span\s+style\s*=\s*["']\s*(background-color|color)\s*:/i.exec(tag)
  return match ? match[1].toLowerCase() : ''
}

const INLINE_FORMAT_NODES = ['Emphasis', 'StrongEmphasis', 'Strikethrough', 'InlineCode']
const INLINE_FORMAT_MARKERS = { '**': 'StrongEmphasis', '__': 'StrongEmphasis', '*': 'Emphasis', '_': 'Emphasis', '~~': 'Strikethrough', '`': 'InlineCode' }

// The stars that close bold and italic together ("***word***"), around the
// caret: { from, to } of that run, or null. A caret inside the run is where
// one of the two was left and the other goes on: what is typed there takes
// the format of the stars still to its right.
function closingEmphasisRun(state, pos) {
  const line = state.doc.lineAt(pos)
  const text = line.text
  const at = pos - line.from
  const star = text.charAt(at) || text.charAt(at - 1)
  if (star !== '*' && star !== '_') return null
  let from = at
  let to = at
  while (from > 0 && text.charAt(from - 1) === star) from--
  while (to < text.length && text.charAt(to) === star) to++
  if (to - from !== 3 || from === 0 || /\s/.test(text.charAt(from - 1))) return null
  if (syntaxTree(state).resolveInner(line.from + from, 1).name !== 'EmphasisMark') return null
  return { from: line.from + from, to: line.from + to }
}

// Where the caret goes to leave `marker` (bold, italic...) and nothing else:
// past the end of that format, or, at the end of text both bold and italic,
// past the stars of the one that is left only
export function findInlineFormatExit(state, marker) {
  const main = state.selection.main
  if (main.empty && /^[*_]{1,2}$/.test(marker || '')) {
    const run = closingEmphasisRun(state, main.head)
    if (run && main.head === run.from) return main.head + marker.length
  }
  return findInlineFormatEnd(state, marker)
}

// With `marker`, only that format counts (is the caret in bold?)
export function findInlineFormatEnd(state, marker) {
  const main = state.selection.main
  if (!main.empty) return null
  const pos = main.head
  if (/^[*_]{1,2}$/.test(marker || '')) {
    const run = closingEmphasisRun(state, pos)
    if (run && pos > run.from && pos < run.to) {
      const left = run.to - pos
      return (marker.length === 2 ? left >= 2 : left % 2 === 1) ? run.to : null
    }
  }
  let end = -1
  const take = (from, to) => {
    if (from < pos && pos < to && to > end) end = to
  }
  const wanted = marker ? [INLINE_FORMAT_MARKERS[marker] || ''] : INLINE_FORMAT_NODES

  for (const side of [-1, 1]) {
    for (let node = syntaxTree(state).resolveInner(pos, side); node; node = node.parent) {
      if (node.name === 'FencedCode' || node.name === 'CodeBlock') return null
      if (wanted.includes(node.name)) take(node.from, node.to)
    }
  }
  if (!marker || marker === '==') {
    findHighlightEdges(state, pos).forEach(highlight => take(highlight.from, highlight.to))
  }

  const line = state.doc.lineAt(pos)
  // "color" and "background-color" ask for a <span style> of that kind
  const spanKind = marker === 'color' || marker === 'background-color' ? marker : ''
  if ((!marker || marker === '<u>' || spanKind) && line.text.indexOf('<') !== -1) {
    const tagRegex = /<(\/?)(u|span)\b[^<>]*>/gi
    const open = []
    let match
    while ((match = tagRegex.exec(line.text))) {
      const name = match[2].toLowerCase()
      if (marker === '<u>' && name !== 'u') continue
      if (spanKind && name !== 'span') continue
      if (spanKind && !match[1] && spanStyleProperty(match[0]) !== spanKind) continue
      if (!match[1]) {
        open.push({ name, from: line.from + match.index })
        continue
      }
      let index = open.length - 1
      while (index >= 0 && open[index].name !== name) index--
      if (index < 0) continue
      take(open[index].from, line.from + match.index + match[0].length)
      open.length = index
    }
  }
  return end === -1 ? null : end
}

// The empty pair of markers a formatting command wrote around the caret, as
// opposed to a caret reported between the two stars that close a bold word
export function findUntypedPair(state) {
  const pair = findEmptyMarkerPair(state)
  if (!pair || pair.marker === 'tag' || pair.nested) return pair
  const node = syntaxTree(state).resolveInner(pair.from, 1)
  return isPairMark(node) ? null : pair
}

// "**word |**": a space left against the inside of closing markers, by a
// deletion (the "/" that opened the command menu after "word ", Backspace on
// the last letter of "word b"). Markdown no longer reads that as bold and the
// stars show. Returns what it takes to put the space after the markers.
function findStrandedSpace(state) {
  const main = state.selection.main
  if (!main.empty) return null
  const line = state.doc.lineAt(main.head)
  const before = line.text.slice(0, main.head - line.from)
  const after = line.text.slice(main.head - line.from)
  if (isRawTypingContext(state, main.head)) return null

  const closing = /^(?:\*{1,3}|_{1,3}|~~|==)/.exec(after)
  const spaces = /[ \t ]+$/.exec(before)
  if (closing && spaces) {
    const marks = closing[0]
    const text = before.slice(0, spaces.index)
    const opening = text.lastIndexOf(marks)
    if (opening !== -1 && opening + marks.length < text.length && !/\s/.test(text.charAt(opening + marks.length)) &&
        !isPairMark(syntaxTree(state).resolveInner(main.head, 1))) {
      return { from: line.from + spaces.index, to: main.head + marks.length, marks, spaces: spaces[0] }
    }
  }

  // The same at the other end, "**| word**": the first word of a bold
  // stretch was deleted and its space is now against the opening markers
  const opened = /(?:\*{1,3}|_{1,3}|~~|==)$/.exec(before)
  const lead = /^[ \t ]+(?=\S)/.exec(after)
  if (opened && lead) {
    const marks = opened[0]
    const rest = after.slice(lead[0].length)
    const close = rest.indexOf(marks)
    const start = line.from + opened.index
    if (close > 0 && !/\s/.test(rest.charAt(close - 1)) && before.charAt(opened.index - 1) !== marks.charAt(0) &&
        !isPairMark(syntaxTree(state).resolveInner(start, 1))) {
      return { from: start, to: main.head + lead[0].length, marks, spaces: lead[0], leading: true }
    }
  }
  return null
}

function moveStrandedSpaceOut(view, stranded) {
  view.dispatch({
    changes: { from: stranded.from, to: stranded.to, insert: stranded.leading ? stranded.spaces + stranded.marks : stranded.marks + stranded.spaces },
    selection: { anchor: stranded.to },
    userEvent: 'input'
  })
}

// Out of the formatting the caret is in: an empty pair of markers nothing was
// typed in goes, and the caret moves past the closing marker of what is left
// With `marker`, only out of that format (out of the code, still in the bold)
export function leaveInlineFormat(view, marker) {
  let done = false
  if (marker) {
    const markerEnd = findInlineFormatExit(view.state, marker)
    if (markerEnd === null) return false
    view.dispatch({ selection: { anchor: markerEnd }, scrollIntoView: true })
    return true
  }
  // What is typed next is normal text: the space that waited behind a bold
  // word for the next bold word (literalTypingInput) no longer does
  const livePlugin = view.plugin(livePreviewPlugin)
  if (livePlugin && livePlugin.pendingSpace) {
    livePlugin.pendingSpace = null
    done = true
  }
  const stranded = findStrandedSpace(view.state)
  if (stranded) {
    moveStrandedSpaceOut(view, stranded)
    return true
  }
  const pair = findUntypedPair(view.state)
  if (pair) {
    view.dispatch({ changes: { from: pair.from, to: pair.to }, selection: { anchor: pair.from }, userEvent: 'delete' })
    done = true
  }
  const end = findInlineFormatEnd(view.state)
  if (end !== null) {
    view.dispatch({ selection: { anchor: end }, scrollIntoView: true })
    done = true
  }
  return done
}

// Enter at the very end (or the very start) of a bold word breaks the line
// outside its markers, and an empty pair nothing was typed in goes first
function leaveMarksOnEnter(view) {
  if (isSyntaxRevealed() || view.state.readOnly) return false
  const { state } = view
  const main = state.selection.main
  if (!main.empty) return false

  const livePlugin = view.plugin(livePreviewPlugin)
  const pair = livePlugin ? livePlugin.emptyPair : null
  if (pair && pair.marker !== 'tag' && main.head >= pair.from && main.head <= (pair.hideTo || pair.to) &&
      state.sliceDoc(pair.from, pair.to) === pair.text) {
    view.dispatch({ changes: { from: pair.from, to: pair.to }, selection: { anchor: pair.from }, userEvent: 'delete' })
    return false
  }
  if (isRawTypingContext(state, main.head)) return false

  const end = findClosingMarksEnd(state, main.head)
  const start = end > main.head ? main.head : findOpeningMarksStart(state, main.head)
  if (end > main.head) view.dispatch({ selection: { anchor: end } })
  else if (start < main.head) view.dispatch({ selection: { anchor: start } })
  // The line itself is broken by the editor's own Enter
  return false
}

// Rich text, a line aligned from the menus: <p align="center">text</p>, the
// two tags never shown. The text between them is all there is to the line as
// far as the person typing can tell, so the caret is kept between the tags
// and Enter, Backspace and Delete are made to act on the line as a whole:
// left to the editor they would cut the line in two between its tags, or
// delete one tag and leave the other in the note as text.
function findAlignedLine(state, pos) {
  const line = state.doc.lineAt(pos)
  if (line.text.indexOf('align') === -1) return null
  const match = ALIGNED_LINE_REGEX.exec(line.text)
  if (!match) return null
  for (let node = syntaxTree(state).resolveInner(line.from, 1); node; node = node.parent) {
    if (node.name === 'FencedCode' || node.name === 'CodeBlock') return null
  }
  const innerFrom = line.from + match[1].length
  return {
    line,
    align: match[2].toLowerCase(),
    opening: match[1],
    innerFrom,
    innerTo: innerFrom + match[3].length
  }
}

// Where a caret reported in front of the opening tag, or behind the closing
// one, belongs: inside the line it was put on, or on the neighbouring line
// when it was walking out of this one with an arrow key
function alignedCaretTarget(state, head, previousHead) {
  const aligned = findAlignedLine(state, head)
  if (!aligned || (head >= aligned.innerFrom && head <= aligned.innerTo)) return head
  const leaving = previousHead !== null && previousHead >= aligned.innerFrom && previousHead <= aligned.innerTo
  if (head < aligned.innerFrom) {
    if (!leaving || aligned.line.number === 1) return aligned.innerFrom
    return alignedCaretTarget(state, aligned.line.from - 1, null)
  }
  if (!leaving || aligned.line.number === state.doc.lines) return aligned.innerTo
  return alignedCaretTarget(state, aligned.line.to + 1, null)
}

const alignedCaretFilter = EditorState.transactionFilter.of(transaction => {
  if (!transaction.selection && !transaction.docChanged) return transaction
  if (isSyntaxRevealed()) return transaction
  const selection = transaction.newSelection
  if (selection.ranges.length !== 1 || !selection.main.empty) return transaction
  const head = selection.main.head
  const before = transaction.startState.selection.main
  const previousHead = !transaction.docChanged && before.empty ? before.head : null
  const target = alignedCaretTarget(transaction.state, head, previousHead)
  if (target === head) return transaction
  return [transaction, { selection: { anchor: target }, sequential: true }]
})

function alignedLineAtCaret(view) {
  if (isSyntaxRevealed() || view.state.readOnly) return null
  const main = view.state.selection.main
  if (!main.empty) return null
  const aligned = findAlignedLine(view.state, main.head)
  if (!aligned || main.head < aligned.innerFrom || main.head > aligned.innerTo) return null
  return aligned
}

// Enter: the text behind the caret goes to a new line, aligned the same way
function splitAlignedLineOnEnter(view) {
  // (in live preview too, where the tags are in sight: a line broken between
  // them is no longer an aligned line, and the note shows the tags as text)
  const main = view.state.selection.main
  if (view.state.readOnly || !main.empty) return false
  const aligned = findAlignedLine(view.state, main.head)
  if (!aligned || main.head < aligned.innerFrom || main.head > aligned.innerTo) return false
  const head = main.head
  const insert = '</p>\n' + aligned.opening
  view.dispatch({
    changes: { from: head, insert },
    selection: { anchor: head + insert.length },
    userEvent: 'input',
    scrollIntoView: true
  })
  return true
}

// Backspace at the start of the line takes its alignment away, as it takes a
// bullet away at the start of a list item
function unalignLineOnBackspace(view) {
  const aligned = alignedLineAtCaret(view)
  if (!aligned || view.state.selection.main.head !== aligned.innerFrom) return false
  view.dispatch({
    changes: [
      { from: aligned.line.from, to: aligned.innerFrom },
      { from: aligned.innerTo, to: aligned.line.to }
    ],
    selection: { anchor: aligned.line.from },
    userEvent: 'delete.backward',
    scrollIntoView: true
  })
  return true
}

// Delete at the end of the line brings the text of the next line up into it
function joinAlignedLineOnDelete(view) {
  const aligned = alignedLineAtCaret(view)
  if (!aligned || view.state.selection.main.head !== aligned.innerTo) return false
  const { state } = view
  if (aligned.line.number < state.doc.lines) {
    const next = state.doc.line(aligned.line.number + 1)
    const nextAligned = findAlignedLine(state, next.from)
    const text = nextAligned ? state.sliceDoc(nextAligned.innerFrom, nextAligned.innerTo) : next.text
    view.dispatch({
      changes: [
        { from: aligned.innerTo, insert: text },
        { from: aligned.line.to, to: next.to }
      ],
      selection: { anchor: aligned.innerTo },
      userEvent: 'delete.forward'
    })
  }
  return true
}

// A list item line: a bullet or a number, or a letter or a roman numeral the
// syntax tree reads as a list marker ("M. Dupont" is a paragraph), in a quote
// too, with or without text after the marker
function opensListItem(state, line) {
  if (listItemOfLine(state, line)) return true
  const prefix = LIST_ITEM_PREFIX_REGEX.exec(line.text)
  if (!prefix) return false
  if (/^\s*(?:[-*+]|\d)/.test(line.text)) return true
  return syntaxTree(state).resolveInner(line.from + prefix[1].length, 1).name === 'ListMark'
}

const EMPTY_ITEM_LINE_REGEX = new RegExp('^\\s*(?:(?:[-*+]|\\d{1,9}[.)]|' + LETTERED_MARKER_SOURCE + ')(?:[ \\t]+\\[[ xX]\\])?|>)[ \\t]*$')
const LIST_ITEM_PREFIX_REGEX = new RegExp('^(\\s*)(?:[-*+]|\\d{1,9}[.)]|' + LETTERED_MARKER_SOURCE + ')[ \\t]+(?:\\[[ xX]\\][ \\t]+)?')

// Enter on a list item, or a quote line, with nothing on it leaves the list
// (the quote): the marker goes and the line is an ordinary empty one. The
// editor's own Enter first spaces the list out and keeps the marker, which
// reads as "the list will not let go" when the markers are bullets.
function leaveEmptyItemOnEnter(view) {
  if (view.state.readOnly) return false
  const { state } = view
  const main = state.selection.main
  if (!main.empty) return false
  const line = state.doc.lineAt(main.head)
  const quoted = quotePrefix(line.text)
  if (!line.text || !EMPTY_ITEM_LINE_REGEX.test(quoted.length < line.text.length ? line.text.slice(quoted.length) : line.text)) return false
  if (liftEmptyItem(view, line)) return true
  // (Live preview: a list is cut in two as in Rich text, a quote is left to
  // the editor's own Enter, its ">" being there to delete)
  if (isSyntaxRevealed() && (quoted || !listItemOfLine(state, line))) return false
  // The last item of a list in a quote: out of the list, still in the quote
  const inQuote = quoted ? listItemOfLine(state, line) : null
  if (inQuote) {
    const above = line.number > 1 && listItemOfLine(state, state.doc.line(line.number - 1))
    const insert = above ? state.lineBreak + quoted : ''
    view.dispatch({
      changes: [{ from: line.from + quoted.length, to: line.to, insert }, ...liftNestedLines(state, inQuote)],
      selection: { anchor: line.from + quoted.length + insert.length },
      userEvent: 'delete',
      scrollIntoView: true
    })
    return true
  }
  const name = syntaxTree(state).resolveInner(line.from + /^\s*/.exec(line.text)[0].length, 1).name
  if (name !== 'ListMark' && name !== 'QuoteMark') return false
  // Out of a quote, an empty line stays between it and what is typed next:
  // a line of text right under a quote is read as one more line of the quote
  const quote = name === 'QuoteMark'
  let insert = quote ? '\n' : ''
  let caret = insert.length
  const changes = []
  const info = quote ? null : listItemOfLine(state, line)
  if (info && !listItemDepth(info.node)) {
    // The same around the line that takes the item's place, or what is typed
    // there would be more text of the item above, glued to the list. The
    // items under it are a list of their own from then on, from 1 (#1903);
    // the numbers after the first follow (./list-numbers.js).
    const doc = state.doc
    const next = nextListItem(info.node)
    if (line.number > 1 && doc.line(line.number - 1).text.trim()) insert += '\n'
    caret = insert.length
    if (line.number < doc.lines && doc.line(line.number + 1).text.trim()) insert += '\n'
    const above = previousListItem(info.node)
    const below = next && above ? listItemOfLine(state, doc.lineAt(next.from)) : null
    changes.push(...liftNestedLines(state, info))
    if (below && below.type !== 'bullet') {
      const first = below.type === 'number' ? '1' + below.delim : formatListMarker(below.type, 1, below.delim)
      changes.push({ from: below.markFrom, to: below.markTo, insert: first })
    }
  }
  changes.unshift({ from: line.from, to: line.to, insert })
  view.dispatch({
    changes,
    selection: { anchor: line.from + caret },
    userEvent: 'delete',
    scrollIntoView: true
  })
  return true
}

function nextListItem(item) {
  let next = item.nextSibling
  while (next && next.name !== 'ListItem') next = next.nextSibling
  return next
}

function previousListItem(item) {
  let previous = item.prevSibling
  while (previous && previous.name !== 'ListItem') previous = previous.prevSibling
  return previous
}

// The inline pieces of a line that hide their syntax: bold, italic,
// strikethrough, inline code, links, highlights, <u> and <span style>. Each
// with where it starts and ends and where its text does (openTo..closeFrom).
// --- Formatting in plain code blocks (start) ---
// A fenced block with no language, or "code" / "normal" (the toolbar's Code
// block button writes ```code), holds text that can be formatted: bold,
// italic, strikethrough, highlight, underline and colour, as the preview
// draws them (_mdApplyPlainCodeInlineStyles of js/markdown-parser.js). The
// grammar sees no emphasis in a code block, so the pieces are found here, one
// line at a time. A block with a language is code: its stars are code.
export function isPlainCodeLanguage(language) {
  const normalized = String(language || '').trim().toLowerCase()
  return normalized === '' || normalized === 'code' || normalized === 'normal'
}

// The fenced block a line belongs to when the block is a plain one and the
// line one of its code lines (not a fence line), null otherwise
export function plainCodeBlockOfLine(state, line) {
  let block = null
  for (let node = syntaxTree(state).resolveInner(line.from, 1); node; node = node.parent) {
    if (node.name === 'FencedCode') {
      block = node
      break
    }
  }
  if (!block) return null
  const doc = state.doc
  if (line.number <= doc.lineAt(block.from).number) return null
  const marks = block.getChildren('CodeMark')
  const closing = marks.length > 1 ? marks[marks.length - 1] : null
  const lastLine = doc.lineAt(block.to)
  if (closing && closing.from >= lastLine.from && line.number >= lastLine.number) return null
  const info = block.getChild('CodeInfo')
  const language = info ? doc.sliceString(info.from, info.to).trim().split(/\s+/)[0] : ''
  return isPlainCodeLanguage(language) ? block : null
}

// The marker pieces of one line of a plain code block, offsets in its text,
// with the preview's rules and in its order: ***both***, **bold**, *italic*,
// ~~strikethrough~~, ==highlight==. A piece's markers are taken out of the
// running before the next rule looks, as the preview's replacements do, so
// "**a *b* c**" is bold with an italic word. ***both*** is two pieces, bold
// around italic, so that either format can be taken off it.
// (<u> and <span style> are paired with the tags of any other line.)
const PLAIN_CODE_MARKER_RULES = [
  { regex: /\*\*\*(?=\S)(.*?\S)\*\*\*/g, width: 3 },
  { regex: /\*\*(?=\S)(.*?\S)\*\*/g, width: 2, kind: 'strong' },
  { regex: /(?<!\*)\*(?!\*)(?=\S)(.*?\S)(?<!\*)\*(?!\*)/g, width: 1, kind: 'em' },
  { regex: /~~(?=\S)(.*?\S)~~/g, width: 2, kind: 'del' },
  { regex: /==(?=\S)(.*?\S)==/g, width: 2, kind: 'mark' }
]

export function plainCodeMarkerPieces(text) {
  const pieces = []
  let work = String(text || '')
  if (!/[*~=]/.test(work)) return pieces
  const mask = (from, width) => {
    work = work.slice(0, from) + '\u0001'.repeat(width) + work.slice(from + width)
  }
  for (const rule of PLAIN_CODE_MARKER_RULES) {
    rule.regex.lastIndex = 0
    const found = []
    let match
    while ((match = rule.regex.exec(work))) found.push({ from: match.index, to: match.index + match[0].length })
    for (const { from, to } of found) {
      mask(from, rule.width)
      mask(to - rule.width, rule.width)
      if (rule.width === 3) {
        pieces.push({ from, to, openTo: from + 2, closeFrom: to - 2, kind: 'strong' })
        pieces.push({ from: from + 2, to: to - 2, openTo: from + 3, closeFrom: to - 3, kind: 'em' })
      } else {
        pieces.push({ from, to, openTo: from + rule.width, closeFrom: to - rule.width, kind: rule.kind })
      }
    }
  }
  return pieces
}

// The code of a plain block as it reads, its formatting markers out
// (the copy button: the preview's copies the text it draws)
export function stripPlainCodeFormatting(code) {
  return String(code || '').split('\n').map(line => {
    const cut = []
    plainCodeMarkerPieces(line).forEach(piece => {
      cut.push([piece.from, piece.openTo], [piece.closeFrom, piece.to])
    })
    const tagRegex = /<(\/?)(u|span)\b[^<>]*>/gi
    let match
    while ((match = tagRegex.exec(line))) cut.push([match.index, match.index + match[0].length])
    if (!cut.length) return line
    cut.sort((a, b) => b[0] - a[0])
    let out = line
    for (const [from, to] of cut) out = out.slice(0, from) + out.slice(to)
    return out
  }).join('\n')
}

// <u> and <span style> pairs of a line, as format pieces (those written in
// inline code are text)
function pushInlineTagConstructs(line, constructs) {
  if (line.text.indexOf('<') === -1) return
  const tagRegex = /<(\/?)(u|span)\b[^<>]*>/gi
  const open = []
  const codes = constructs.filter(construct => construct.kind === 'code')
  let match
  while ((match = tagRegex.exec(line.text))) {
    const name = match[2].toLowerCase()
    const from = line.from + match.index
    if (codes.some(code => from >= code.from && from < code.to)) continue
    if (!match[1]) {
      open.push({ name, from, to: from + match[0].length })
      continue
    }
    let index = open.length - 1
    while (index >= 0 && open[index].name !== name) index--
    if (index < 0) continue
    constructs.push({ from: open[index].from, to: from + match[0].length, openTo: open[index].to, closeFrom: from, kind: 'mark' })
    open.length = index
  }
}
// --- Formatting in plain code blocks (end) ---

// `line` may also be a whole paragraph ({ from, to, text }): bold and the
// others go on over a line break inside it
function findInlineConstructs(state, line) {
  const constructs = []
  if (plainCodeBlockOfLine(state, line)) {
    plainCodeMarkerPieces(line.text).forEach(piece => {
      constructs.push({
        from: line.from + piece.from,
        to: line.from + piece.to,
        openTo: line.from + piece.openTo,
        closeFrom: line.from + piece.closeFrom,
        kind: 'mark'
      })
    })
    pushInlineTagConstructs(line, constructs)
    return constructs
  }
  syntaxTree(state).iterate({
    from: line.from,
    to: line.to,
    enter(node) {
      const name = node.name
      if (name === 'FencedCode' || name === 'CodeBlock' || name === 'Image') return false
      if (node.from < line.from || node.to > line.to) return
      const first = node.node.firstChild
      const last = node.node.lastChild
      if (name === 'Emphasis' || name === 'StrongEmphasis' || name === 'Strikethrough') {
        if (first && last && first !== last && isPairMark(first) && isPairMark(last)) {
          constructs.push({ from: node.from, to: node.to, openTo: first.to, closeFrom: last.from, kind: 'mark' })
        }
      } else if (name === 'InlineCode') {
        if (first && last && first.from !== last.from && first.name === 'CodeMark' && last.name === 'CodeMark') {
          constructs.push({ from: node.from, to: node.to, openTo: first.to, closeFrom: last.from, kind: 'code' })
        }
        return false
      } else if (name === 'Link') {
        const marks = node.node.getChildren('LinkMark')
        if (marks.length >= 4 && node.node.getChild('URL')) {
          constructs.push({ from: node.from, to: node.to, openTo: marks[0].to, closeFrom: marks[1].from, kind: 'link' })
        }
      }
    }
  })
  const codes = constructs.filter(construct => construct.kind === 'code')
  highlightEdgesIn(line).forEach(highlight => {
    if (codes.some(code => highlight.from >= code.from && highlight.from < code.to)) return
    constructs.push({ from: highlight.from, to: highlight.to, openTo: highlight.from + 2, closeFrom: highlight.to - 2, kind: 'mark' })
  })
  pushInlineTagConstructs(line, constructs)
  return constructs
}

// One character back from `pos`, a backslash escape counting as one
function characterStartBefore(state, pos, lineFrom) {
  if (pos <= lineFrom) return pos
  const escape = syntaxTree(state).resolveInner(pos, -1)
  if (escape.name === 'Escape' && escape.to === pos) return escape.from
  const text = state.sliceDoc(Math.max(lineFrom, pos - 2), pos)
  return pos - (text.length === 2 && /[\uD800-\uDBFF][\uDC00-\uDFFF]/.test(text) ? 2 : 1)
}

function characterEndAfter(state, pos, lineTo) {
  if (pos >= lineTo) return pos
  const escape = syntaxTree(state).resolveInner(pos, 1)
  if (escape.name === 'Escape' && escape.from === pos) return escape.to
  const text = state.sliceDoc(pos, Math.min(lineTo, pos + 2))
  return pos + (text.length === 2 && /[\uD800-\uDBFF][\uDC00-\uDFFF]/.test(text) ? 2 : 1)
}

// A piece left with no text goes whole, markers included
function widenOverEmptyConstructs(constructs, range) {
  for (let widened = true; widened;) {
    widened = false
    for (const construct of constructs) {
      if (construct.openTo === range.from && construct.closeFrom === range.to) {
        range = { from: construct.from, to: construct.to }
        widened = true
      }
    }
  }
  return range
}

// Backspace right behind a bold word, Delete right in front of one: the key
// is on the hidden markers, and deleting those alone would leave their twins
// in the note as stars. It takes the letter on the other side of them
// instead, which is what the eye expects. Same for a link, a highlight, a
// colour.
function deleteAcrossHiddenMarkers(view, forward) {
  if (isSyntaxRevealed() || view.state.readOnly) return false
  const { state } = view
  const main = state.selection.main
  if (!main.empty) return false
  const line = state.doc.lineAt(main.head)
  const constructs = findInlineConstructs(state, line)
  if (!constructs.length) return false

  let pos = main.head
  let crossed = false
  for (let moved = true; moved;) {
    moved = false
    for (const construct of constructs) {
      if (!forward && construct.to === pos && construct.closeFrom < pos) {
        pos = construct.closeFrom
        moved = crossed = true
      } else if (forward && construct.from === pos && construct.openTo > pos) {
        pos = construct.openTo
        moved = crossed = true
      }
    }
  }

  // Inside a link, on the last letter of its text: the link goes with it
  // (an empty [](address) cannot be seen, clicked or deleted afterwards)
  const inLink = constructs.find(construct => construct.kind === 'link' &&
    (forward ? pos === construct.openTo : pos === construct.closeFrom))
  let range = forward
    ? { from: pos, to: characterEndAfter(state, pos, line.to) }
    : { from: characterStartBefore(state, pos, line.from), to: pos }
  if (!crossed && !(inLink && range.from === inLink.openTo && range.to === inLink.closeFrom)) return false
  if (range.from === range.to) {
    // Nothing on that side of the markers but more markers: an empty piece
    const empty = constructs.find(construct => construct.openTo === pos && construct.closeFrom === pos)
    if (!empty) return false
    range = { from: empty.from, to: empty.to }
  }
  range = widenOverEmptyConstructs(constructs, range)
  view.dispatch({
    changes: range,
    selection: { anchor: range.from },
    userEvent: forward ? 'delete.forward' : 'delete.backward',
    scrollIntoView: true
  })
  return true
}

// What deleting the selection may take: everything in it, except the hidden
// markers of a piece the selection only covers in part. "bold wo[rd** and]"
// keeps the two stars, or the first half of the bold word would lose its
// closing markers. `dropEmptied`: a piece whose text is selected whole goes
// with its markers (Backspace); typing over it keeps them (the new text takes
// the format).
function safeDeletionRanges(state, from, to, dropEmptied) {
  const first = state.doc.lineAt(from)
  const last = state.doc.lineAt(to)
  if (last.number - first.number > 400) return null
  let keep = []
  const drop = []
  // Markers kept inside the selection: the closing ones of a piece that
  // starts before it, the opening ones of a piece that ends after it
  const closings = []
  const openings = []
  for (let number = first.number; number <= last.number; number++) {
    for (const construct of findInlineConstructs(state, state.doc.line(number))) {
      if (construct.to <= from || construct.from >= to) continue
      if (construct.from >= from && construct.to <= to) continue
      const emptied = from <= construct.openTo && to >= construct.closeFrom
      if (emptied && dropEmptied) {
        drop.push({ from: construct.from, to: construct.to })
      } else {
        const opening = { from: construct.from, to: construct.openTo }
        const closing = { from: construct.closeFrom, to: construct.to }
        keep.push(opening, closing)
        if (construct.from < from && closing.from >= from && closing.to <= to) closings.push(closing)
        if (construct.to > to && opening.from >= from && opening.to <= to) openings.push(opening)
      }
    }
  }
  if (!keep.length && !drop.length) return null
  // "**bold wo[rd** and **an]other**": what is left of the two bold words
  // comes together, and the markers that would meet in the middle ("****")
  // go, leaving one bold stretch
  for (const closing of closings) {
    const opening = openings.find(candidate => !candidate.merged && candidate.from >= closing.to &&
      state.sliceDoc(candidate.from, candidate.to) === state.sliceDoc(closing.from, closing.to))
    if (!opening) continue
    opening.merged = closing.merged = true
  }
  keep = keep.filter(kept => !kept.merged)

  let ranges = [{ from, to }].concat(drop)
  for (const kept of keep) {
    if (drop.some(dropped => dropped.from <= kept.from && dropped.to >= kept.to)) continue
    const next = []
    for (const range of ranges) {
      if (kept.to <= range.from || kept.from >= range.to) {
        next.push(range)
        continue
      }
      if (kept.from > range.from) next.push({ from: range.from, to: kept.from })
      if (kept.to < range.to) next.push({ from: kept.to, to: range.to })
    }
    ranges = next
  }
  ranges.sort((a, b) => a.from - b.from)
  const merged = []
  for (const range of ranges) {
    const previous = merged[merged.length - 1]
    if (previous && range.from <= previous.to) previous.to = Math.max(previous.to, range.to)
    else if (range.to > range.from) merged.push({ from: range.from, to: range.to })
  }
  return merged
}

// Bold (or italic, a colour...) over a selection. The markers are written
// one line at a time, around the text of each line: never around a bullet, the
// "##" of a heading, the tags of an aligned line or an empty line, and never
// from one paragraph into the next, all of which Markdown reads as stars
// rather than as bold. A selection inside a word that is already bold takes
// the bold off that part; one that overlaps a bold word makes one bold
// stretch of the two. Returns the changes and the stretches that were
// formatted, or null when there is nothing to format.
const LINE_BLOCK_PREFIX_REGEX = /^\s*(?:(?:[-*+]|\d{1,9}[.)])[ \t]+(?:\[[ xX]\][ \t]+)?|#{1,6}[ \t]+|(?:>[ \t]?)+(?:\[![^\]\n]*\][ \t]*)?)?/
// With the markers of lettered and roman lists (lettered-list.js): only where
// the syntax tree confirms the line opens a list, "M. Dupont" being text
const LINE_BLOCK_PREFIX_WITH_LETTERS_REGEX = new RegExp('^\\s*(?:(?:[-*+]|\\d{1,9}[.)]|' + LETTERED_MARKER_SOURCE + ')[ \\t]+(?:\\[[ xX]\\][ \\t]+)?|#{1,6}[ \\t]+|(?:>[ \\t]?)+(?:\\[![^\\]\\n]*\\][ \\t]*)?)?')
const UNWRAPPABLE_LINE_REGEX = /^\s*(?:\||<\/?(?:details|summary|iframe|audio|video|div)\b|(?:\*{3,}|-{3,}|_{3,})\s*$|\$\$)/

// Italic asked for in the middle of a bold word (or bold in an italic one),
// rich text: an empty "**" or "*" pair written there would sit against the
// word's own stars, and Markdown could no longer tell which are which until a
// letter is typed. Nothing is written yet: the format is remembered at the
// caret, and goes into the note around the first character typed.
// Returns false when the caret is not in such a place.
export function armPendingFormat(view, prefix, suffix) {
  if (isSyntaxRevealed() || prefix !== suffix || !/^[*_]{1,3}$/.test(prefix)) return false
  const livePlugin = view.plugin(livePreviewPlugin)
  const main = view.state.selection.main
  if (!livePlugin || !main.empty) return false
  const line = view.state.doc.lineAt(main.head)
  const around = findInlineConstructs(view.state, line).find(construct =>
    construct.kind === 'mark' && construct.openTo < main.head && main.head < construct.closeFrom &&
    view.state.sliceDoc(construct.from, construct.from + 1) === prefix.charAt(0))
  if (!around) return false
  livePlugin.pendingFormat = { pos: main.head, prefix, suffix }
  view.dispatch({ effects: refreshLivePreviewEffect.of(null) })
  return true
}

// Is the caret writing in that format (its button is then shown lit, and
// pressing it again leaves the format), or does the selection lie in it.
// Counts the pair a command just wrote and the format waiting for its first
// character, both of which are "on" as far as the person typing can tell.
// The space typed at the end of a bold word waits outside the markers for the
// next word (literalTypingInput), which takes it back in: until then the
// format is still the one being written, for the buttons and the shortcuts
function heldPendingSpace(view) {
  const livePlugin = view.plugin(livePreviewPlugin)
  const pending = livePlugin ? livePlugin.pendingSpace : null
  const main = view.state.selection.main
  if (!pending || !main.empty || main.head !== pending.to) return null
  return view.state.sliceDoc(pending.from, pending.to) === pending.marks + pending.spaces ? pending : null
}

function closingMarksHold(marks, prefix) {
  if (/^[*_]{1,3}$/.test(prefix)) {
    const width = (marks.match(/[*_]/g) || []).length
    return prefix.length === 3 ? width === 3 : (prefix.length === 2 ? width >= 2 : width % 2 === 1)
  }
  if (prefix === '<u>') return marks.toLowerCase().indexOf('</u>') !== -1
  return /^(?:~~|==|`)$/.test(prefix) && marks.indexOf(prefix) !== -1
}

// The shortcut or button of a format whose word ends with such a waiting
// space: out of the format, the space stays where it is
export function leavePendingSpace(view, prefix) {
  const pending = heldPendingSpace(view)
  if (!pending || !closingMarksHold(pending.marks, prefix)) return false
  view.plugin(livePreviewPlugin).pendingSpace = null
  return true
}

export function isFormatActiveAt(view, prefix, suffix) {
  const { state } = view
  const main = state.selection.main
  const livePlugin = view.plugin(livePreviewPlugin)
  if (!main.empty) return isRangeInFormat(state, main, prefix)
  const spanKind = prefix === 'color' || prefix === 'background-color' ? prefix : ''
  const held = heldPendingSpace(view)
  if (held && closingMarksHold(held.marks, prefix)) return true
  const waiting = livePlugin ? livePlugin.pendingFormat : null
  if (waiting && waiting.pos === main.head) {
    // "*" italic, "**" bold, "***" both; several formats carried over a
    // line break wait together ("**<u>")
    if (waiting.prefix === prefix || pendingFormatHolds(waiting, prefix)) return true
  }
  const pair = findUntypedPair(state)
  if (pair && pair.marker === 'tag') {
    const opening = pair.text.slice(0, pair.pos - pair.from)
    if (spanKind ? spanStyleProperty(opening) === spanKind : opening.toLowerCase() === prefix) return true
  } else if (pair && /^[*_]{1,2}$/.test(prefix) && '*_'.indexOf(pair.marker) !== -1) {
    const width = pair.text.length / 2
    if (prefix.length === 2 ? width >= 2 : width % 2 === 1) return true
    // (italic at the end of a bold word: the bold is still on)
    if (pair.nested && prefix.length === 2 && pair.outerTo - pair.outerFrom >= 2) return true
    if (pair.nested && prefix.length === 1 && (pair.outerTo - pair.outerFrom) % 2 === 1) return true
  } else if (pair && pair.text === prefix + suffix) {
    return true
  }
  return findInlineFormatEnd(state, prefix) !== null
}

// Whether all the text of a selection is in a format: its opening marker, or
// 'color' / 'background-color' for a span of that kind
function isRangeInFormat(state, range, prefix) {
  const spanKind = prefix === 'color' || prefix === 'background-color' ? prefix : ''
  const line = state.doc.lineAt(range.from)
  const unit = inlineUnitOf(state, line)
  if (range.to > unit.to) return false
  // (what the buttons format: neither the bullet or the "##" of the line, nor
  // the space a double-click takes with the word)
  let from = plainCodeBlockOfLine(state, line) ? range.from : Math.max(range.from, line.from + LINE_BLOCK_PREFIX_REGEX.exec(line.text)[0].length)
  let to = range.to
  while (from < to && /\s/.test(state.sliceDoc(from, from + 1))) from++
  while (to > from && /\s/.test(state.sliceDoc(to - 1, to))) to--
  const constructs = findInlineConstructs(state, unit)
  if (!spanKind) return !!pieceAround(state, constructs, prefix, from, to)
  const text = selectedTextBounds(constructs, from, to)
  return text.from < text.to && constructs.some(construct => construct.openTo <= text.from && text.to <= construct.closeFrom &&
    spanStyleProperty(state.sliceDoc(construct.from, construct.openTo)) === spanKind)
}

const SPAN_PROPERTY_REGEX = /^<span\s+style\s*=\s*["']\s*(background-color|color)\s*:/i

// What a piece colours: 'color' for a colour span, 'background-color' for a
// highlight, which is written either as a span or as ==text==
function spanFamilyOf(state, construct) {
  const opening = state.sliceDoc(construct.from, construct.openTo)
  if (opening === '==') return 'background-color'
  const match = SPAN_PROPERTY_REGEX.exec(opening)
  return match ? match[1].toLowerCase() : ''
}

// What the inline formats of a line are read in: the line, or the whole
// paragraph when it has several lines, bold going on from one to the next
function inlineUnitOf(state, line) {
  for (let node = syntaxTree(state).resolveInner(line.from + /^\s*/.exec(line.text)[0].length, 1); node; node = node.parent) {
    if (node.name !== 'Paragraph') continue
    const start = state.doc.lineAt(node.from)
    const end = state.doc.lineAt(node.to)
    if (end.number > start.number) return { from: start.from, to: end.to, text: state.sliceDoc(start.from, end.to) }
    break
  }
  return line
}

// "__" and "_" are bold and italic as much as "**" and "*"
function sameFormatMarker(marker) {
  return marker.toLowerCase().replace(/_/g, '*')
}

// The text a selection covers, off the markers at its two ends: in rich text
// they are not shown, and it may start or end on either side of any of them
function selectedTextBounds(constructs, from, to) {
  for (let moved = true; moved && from < to;) {
    moved = false
    for (const { from: start, openTo, closeFrom, to: end } of constructs) {
      const nextFrom = from >= start && from < openTo ? openTo : (from >= closeFrom && from < end ? end : from)
      const nextTo = to > closeFrom && to <= end ? closeFrom : (to > start && to <= openTo ? start : to)
      if (nextFrom === from && nextTo === to) continue
      from = nextFrom
      to = nextTo
      moved = true
    }
  }
  return { from, to }
}

// The piece of a format all the selected text lies in, nested in others or not
function pieceAround(state, constructs, prefix, from, to) {
  const text = selectedTextBounds(constructs, from, to)
  if (text.from >= text.to) return null
  return constructs.find(construct => sameFormatMarker(state.sliceDoc(construct.from, construct.openTo)) === sameFormatMarker(prefix) &&
    construct.openTo <= text.from && text.to <= construct.closeFrom) || null
}

// The selection is the whole piece: its markers are not shown, so it may
// start and end on either side of them
function selectsWholeConstruct(construct, start, end) {
  return start >= construct.from && start <= construct.openTo && end >= construct.closeFrom && end <= construct.to
}

// --- Clear formatting (start) ---
// What cannot be cut in two: part of it selected is all of it selected
const UNCUTTABLE_NODES = ['Image', 'Escape', 'Autolink', 'HTMLTag', 'Entity']

// Bold, italic and strikethrough are only read as such by Markdown when their
// markers stand against text in the right way; the others work anywhere
function isFlankingFormat(construct) {
  return /^[*_~]/.test(construct.opening)
}

function isStarFormat(construct) {
  return /^[*_]/.test(construct.opening)
}

function isPunctuation(character) {
  return /[\p{P}\p{S}]/u.test(character)
}

function commonStart(one, other) {
  let length = 0
  while (length < one.length && length < other.length && one[length] === other[length]) length++
  return one.slice(0, length)
}

// Formatted text that ends, or starts, right against the letter of `plain`:
// the format whose markers Markdown would not read there, if any. "**(a)**b"
// is not bold, its closing stars have a bracket on one side and a letter on
// the other; nor is "**<u>a</u>**b", for the tag. `inner`: the format in the
// way, inside it (none when it is the text itself).
function findUnreadFormat(char, plain) {
  if (plain.blank || isPunctuation(plain.character)) return null
  const formats = char.after
  const kept = commonStart(formats, plain.after).length
  // (the marker of another format comes first on that side)
  if (plain.after.length > kept && !isFlankingFormat(plain.after[kept])) return null
  for (let index = kept; index < formats.length; index++) {
    const format = formats[index]
    if (!isFlankingFormat(format)) return null
    let next = index + 1
    while (next < formats.length && isStarFormat(format) && isStarFormat(formats[next])) next++
    if (next < formats.length) return { format, inner: formats[next] }
    if (isPunctuation(char.character)) return { format, inner: null }
  }
  return null
}

// The changes that take the formats `isTarget` accepts off the selected text
// of one line (or paragraph). Every character is given the list of the formats
// it is in, outermost first; the selected ones lose theirs, and the markers are
// written again wherever two neighbours no longer agree. So nested formats
// close and open in order around the selection, and text selected between
// hidden markers clears the same on whichever side of them it was selected.
// `ranges`: the selected text, as [{ from, to }]. `escapeCode`: inline code that
// goes keeps showing the text it showed, its stars and dollars escaped.
function clearUnitChanges(state, unit, ranges, isTarget, escapeCode) {
  const constructs = findInlineConstructs(state, unit)
    .map(construct => ({
      ...construct,
      opening: state.sliceDoc(construct.from, construct.openTo),
      closing: state.sliceDoc(construct.closeFrom, construct.to)
    }))
    .sort((a, b) => a.from - b.from || b.to - a.to)
  const targets = new Set(constructs.filter(isTarget))
  if (!Array.from(targets).some(construct => ranges.some(range => construct.from < range.to && construct.to > range.from))) return null
  ranges = ranges.map(range => ({ from: range.from, to: range.to }))

  const isMarker = new Uint8Array(unit.text.length)
  for (const construct of constructs) {
    if (construct.openTo === construct.closeFrom && !targets.has(construct)) continue
    isMarker.fill(1, construct.from - unit.from, construct.openTo - unit.from)
    isMarker.fill(1, construct.closeFrom - unit.from, construct.to - unit.from)
  }
  syntaxTree(state).iterate({
    from: unit.from,
    to: unit.to,
    enter(node) {
      if (!UNCUTTABLE_NODES.includes(node.name) || node.from < unit.from || node.to > unit.to || isMarker[node.from - unit.from]) return
      for (const range of ranges) {
        if (node.from < range.from && node.to > range.from) range.from = node.from
        if (node.from < range.to && node.to > range.to) range.to = node.to
      }
    }
  })

  // The text, one entry per character
  const chars = []
  let atLineStart = false // (in the "> " or the spaces a following line starts with)
  for (let index = 0; index < unit.text.length;) {
    const character = String.fromCodePoint(unit.text.codePointAt(index))
    if (!isMarker[index]) {
      const pos = unit.from + index
      if (character === '\n') atLineStart = true
      else if (atLineStart && !/[ \t>]/.test(character)) atLineStart = false
      const before = constructs.filter(construct => construct.openTo <= pos && pos < construct.closeFrom)
      chars.push({
        pos,
        end: pos + character.length,
        character,
        blank: atLineStart || /\s/.test(character),
        selected: ranges.some(range => pos >= range.from && pos < range.to),
        before,
        after: before
      })
    } else {
      atLineStart = false
    }
    index += character.length
  }

  const selected = chars.filter(char => char.selected)
  if (!selected.length) return null
  selected.forEach(char => { char.after = char.after.filter(construct => !targets.has(construct)) })

  // A link cut by the selection stays one link: what is left of the formats
  // around it goes inside
  for (const link of constructs.filter(construct => construct.kind === 'link' && !targets.has(construct))) {
    const inside = chars.filter(char => char.before.includes(link))
    const formats = inside.map(char => char.after.filter(construct => construct.from < link.from && construct.to > link.to))
    if (formats.every(list => list.length === formats[0].length)) continue
    inside.forEach(char => { char.after = [link].concat(char.after.filter(construct => construct !== link)) })
  }

  // Where the formatted text left is glued to the cleared text, its markers
  // must still be read there. A tag in the way goes around the format instead
  // of inside it; failing that, the format gives up the punctuation it ends
  // (or starts) with, or the word.
  const settleEdge = (index, step) => {
    for (let guard = 0; guard < 2000; guard++) {
      const plain = chars[index]
      const edge = chars[index + step]
      if (!edge || edge.blank) return
      const unread = findUnreadFormat(edge, plain)
      if (!unread) {
        if (!unreadBefore) return
        unreadBefore = false
        index += step
        continue
      }
      const { format, inner } = unread
      if (inner && inner.kind !== 'code' && !isFlankingFormat(inner)) {
        for (const char of chars) {
          if (!char.after.includes(format) || !char.after.includes(inner)) continue
          char.after = char.after.filter(construct => construct !== format)
          char.after.splice(char.after.indexOf(inner) + 1, 0, format)
        }
        continue
      }
      unreadBefore = true
      const strip = char => { char.after = char.after.filter(construct => construct !== format) }
      if (inner) {
        for (let at = index + step; chars[at] && !chars[at].blank && chars[at].after.includes(format); at += step) strip(chars[at])
      } else {
        strip(edge)
      }
    }
  }
  let unreadBefore = false
  chars.forEach((char, index) => {
    if (!char.selected) return
    for (const step of [-1, 1]) {
      if (!chars[index + step] || chars[index + step].selected) continue
      unreadBefore = false
      settleEdge(index, step)
    }
  })

  // Markers never stand against a space on their inner side ("**one **" is
  // not bold): the spaces between two characters only keep what both have
  const changed = char => !!char && (char.after.length !== char.before.length || char.after.some((construct, index) => construct !== char.before[index]))
  for (let index = 0; index < chars.length; index++) {
    if (!chars[index].blank) continue
    let end = index
    while (end < chars.length && chars[end].blank) end++
    const previous = chars[index - 1]
    const next = chars[end]
    if (changed(previous) || changed(next)) {
      const kept = previous && next ? commonStart(previous.after, next.after) : []
      for (let blank = index; blank < end; blank++) chars[blank].after = kept
    }
    index = end
  }

  // Against a letter, "_" is text and "*" is not: what is left of an italic
  // word cut in its middle is written with stars
  const isWord = char => !!char && /[\p{L}\p{N}_]/u.test(char.character)
  const usesStars = new Set()
  const markerOf = (construct, marker) => usesStars.has(construct) ? marker.replace(/_/g, '*') : marker
  const chooseMarkers = (index, depth) => {
    const formats = chars[index].after
    for (let level = depth; level < formats.length; level++) {
      const construct = formats[level]
      usesStars.delete(construct)
      if (construct.opening.charAt(0) !== '_') continue
      let end = index + 1
      while (end < chars.length && commonStart(chars[end].after, formats).length > level) end++
      if (isWord(chars[index - 1]) || isWord(chars[end])) usesStars.add(construct)
    }
  }

  const changes = []
  const inTable = !!tableCellRanges(state, state.doc.lineAt(unit.from))
  let open = []
  let gapFrom = unit.from
  let line = ''
  const writeGap = (gapTo, index) => {
    const formats = index < chars.length ? chars[index].after : []
    const kept = commonStart(open, formats).length
    let written = open.slice(kept).reverse().map(construct => markerOf(construct, construct.closing)).join('')
    if (index < chars.length) chooseMarkers(index, kept)
    written += formats.slice(kept).map(construct => markerOf(construct, construct.opening)).join('')
    if (written !== state.sliceDoc(gapFrom, gapTo)) changes.push({ from: gapFrom, to: gapTo, insert: written })
    line += written
    open = formats
  }
  chars.forEach((char, index) => {
    writeGap(char.pos, index)
    // What was inline code is read as Markdown from here on: its stars, its
    // dollars... are escaped, as when they are typed
    const wasCode = char.before.some(construct => construct.kind === 'code' && !char.after.includes(construct))
    const pipeEscape = inTable && char.character === '\\' && chars[index + 1] && chars[index + 1].character === '|'
    if (escapeCode && wasCode && !pipeEscape && needsEscape(char.character, line)) {
      changes.push({ from: char.pos, to: char.end, insert: '\\' + char.character })
      line += '\\'
    }
    line = char.character === '\n' ? '' : line + char.character
    gapFrom = char.end
  })
  writeGap(unit.to, chars.length)
  if (!changes.length) return null
  return { changes, from: selected[0].pos, to: selected[selected.length - 1].end }
}

// "None" in the colour palettes (`property`: 'color' or 'background-color'):
// the colour, or the highlight, leaves the selected text, and only it. No
// property: every inline format goes, "Clear formatting"; a link is not a
// format.
export function clearSpanChanges(state, from, to, property) {
  const lastLine = state.doc.lineAt(to).number
  let number = state.doc.lineAt(from).number
  const changes = []
  let clearedFrom = from
  let clearedTo = to
  while (number <= lastLine) {
    const line = state.doc.line(number)
    const unit = inlineUnitOf(state, line)
    const cleared = clearUnitChanges(state, unit, [{ from, to }], construct =>
      property ? spanFamilyOf(state, construct) === property : construct.kind !== 'link', true)
    if (cleared) {
      changes.push(...cleared.changes)
      // (the selection is put back on the text, off the markers around it)
      if (unit.from <= from) clearedFrom = cleared.from
      if (unit.to >= to) clearedTo = cleared.to
    }
    number = state.doc.lineAt(unit.to).number + 1
  }
  if (!changes.length) return null
  return { changes, from: clearedFrom, to: clearedTo }
}
// --- Clear formatting (end) ---

// Over several lines the format goes on or off for all of them: off when
// every line already has it, on otherwise (the lines that have it are left
// as they are), instead of each line toggling on its own
export function wrapSelectionChanges(state, from, to, prefix, suffix) {
  const wrapped = wrapSelectionLines(state, from, to, prefix, suffix, false)
  if (wrapped && wrapped.off && wrapped.on) return wrapSelectionLines(state, from, to, prefix, suffix, true)
  return wrapped
}

// A row of a table: the text of each of its cells, as the Markdown parser
// reads them (an escaped pipe stays in its cell). The separator row has none.
// null when the line is not part of a table.
function tableCellRanges(state, line) {
  const tree = syntaxTree(state)
  let inTable = false
  for (let node = tree.resolveInner(line.from, 1); node; node = node.parent) {
    if (node.name === 'Table') {
      inTable = true
      break
    }
  }
  if (!inTable) return null
  const cells = []
  tree.iterate({
    from: line.from,
    to: line.to,
    enter(node) {
      if (node.name === 'TableCell' && node.from >= line.from && node.to <= line.to) cells.push({ from: node.from, to: node.to })
    }
  })
  return cells
}

function wrapSelectionLines(state, from, to, prefix, suffix, onOnly) {
  let off = 0
  let on = 0
  // (underline toggles like the markers do)
  const isMarker = (prefix === suffix && /^(?:\*{1,3}|_{1,3}|~~|==|`)$/.test(prefix)) || (prefix === '<u>' && suffix === '</u>')
  const spanMatch = SPAN_PROPERTY_REGEX.exec(prefix)
  const spanProperty = spanMatch ? spanMatch[1].toLowerCase() : ''
  const changes = []
  const stretches = []
  const firstLine = state.doc.lineAt(from).number
  const lastLine = state.doc.lineAt(to).number
  if (lastLine - firstLine > 2000) return null
  let unit = null
  let lineConstructs = []
  // (where the format was last written up to: bold taken whole may end on a
  // following line)
  let coveredTo = 0
  const removals = new Map()

  for (let number = firstLine; number <= lastLine; number++) {
    const line = state.doc.line(number)
    if (!line.text.trim()) continue
    // A table row is formatted cell by cell, around the text of each cell the
    // selection covers: wrapped whole, the row would lose its pipes (#1781)
    const cells = tableCellRanges(state, line)
    // A line of a plain code block takes formatting around its text, whatever
    // it looks like ("- item" or "| a |" there are code, not syntax)
    const plainCode = !cells && !!plainCodeBlockOfLine(state, line)
    if (!cells && !plainCode && UNWRAPPABLE_LINE_REGEX.test(line.text)) continue
    if (!plainCode) {
      let inCode = false
      for (let node = syntaxTree(state).resolveInner(line.from, 1); node; node = node.parent) {
        if (node.name === 'FencedCode' || node.name === 'CodeBlock') inCode = true
      }
      if (inCode) continue
    }

    let segments = cells || (plainCode ? [{ from: line.from, to: line.to }] : null)
    if (!segments) {
      let contentFrom = line.from + LINE_BLOCK_PREFIX_REGEX.exec(line.text)[0].length
      const lettered = listItemOfLine(state, line)
      if (lettered && /alpha|roman|dotted/.test(lettered.type)) contentFrom = lettered.textFrom
      let contentTo = line.to
      const aligned = ALIGNED_LINE_REGEX.exec(line.text)
      if (aligned) {
        contentFrom = line.from + aligned[1].length
        contentTo = line.to - aligned[4].length
      }
      segments = [{ from: contentFrom, to: contentTo }]
    }
    if (!unit || line.from > unit.to) {
      unit = inlineUnitOf(state, line)
      lineConstructs = findInlineConstructs(state, unit)
    }

    for (const segment of segments) {
      let start = Math.max(from, segment.from, coveredTo)
      let end = Math.min(to, segment.to)
      while (start < end && /\s/.test(state.sliceDoc(start, start + 1))) start++
      while (end > start && /\s/.test(state.sliceDoc(end - 1, end))) end--
      if (start >= end) continue

      // (in a table, what lies in another cell is no business of this one)
      const constructs = cells
        ? lineConstructs.filter(construct => construct.from >= segment.from && construct.to <= segment.to)
        : lineConstructs
      // (nothing but syntax selected, the address of a link or a marker: no
      // text to format)
      const text = selectedTextBounds(constructs, start, end)
      if (text.from >= text.to) continue
      // Inline code holds no format, markers written in it are shown as typed:
      // the format goes around the whole of it
      const code = prefix === '`' ? null : constructs.find(construct => construct.kind === 'code' &&
        construct.openTo <= text.from && text.to <= construct.closeFrom)
      if (code) {
        start = code.from
        end = code.to
      }
      let handled = false
      // A colour over text that already has one replaces it: the spans of the
      // same kind that lie inside the selection go
      // (a highlight is one thing, whether ==yellow== or a span of another
      // colour: either replaces the other. And the piece goes too when the
      // selection is its text, between markers that are not shown.)
      const family = spanProperty || (prefix === '==' ? 'background-color' : '')
      if (family) {
        for (const construct of constructs) {
          if (spanFamilyOf(state, construct) !== family) continue
          if (prefix === '==' && state.sliceDoc(construct.from, construct.openTo) === '==') continue
          const whole = selectsWholeConstruct(construct, start, end)
          if (!whole && (construct.from < start || construct.to > end)) continue
          if (whole) {
            start = construct.from
            end = construct.to
          }
          changes.push({ from: construct.from, to: construct.openTo }, { from: construct.closeFrom, to: construct.to })
          construct.melted = true
        }
      }
      // Overlapping pieces of the same format melt into the new one
      let meltSame = () => false
      if (isMarker) {
        const same = constructs.filter(construct => !construct.melted &&
          sameFormatMarker(state.sliceDoc(construct.from, construct.openTo)) === sameFormatMarker(prefix))
        // Text inside the format: off, whatever other formats are around it
        const inside = pieceAround(state, constructs.filter(construct => !construct.melted), prefix, start, end)
        if (inside && onOnly) {
          stretches.push({ from: start, to: end })
          handled = true
        } else if (inside) {
          off++
          if (!removals.has(unit)) removals.set(unit, { ranges: [], pieces: new Set() })
          removals.get(unit).ranges.push({ from: start, to: end })
          removals.get(unit).pieces.add(inside.from)
          handled = true
        } else {
          meltSame = () => {
            let melted = false
            for (const construct of same) {
              if (construct.melted || construct.from >= end || construct.to <= start) continue
              start = Math.min(start, construct.from)
              end = Math.max(end, construct.to)
              changes.push({ from: construct.from, to: construct.openTo }, { from: construct.closeFrom, to: construct.to })
              construct.melted = true
              melted = true
            }
            return melted
          }
          meltSame()
        }
      }
      if (handled) continue

      // A piece of another format the selection only cuts into is taken whole,
      // or the two formats would cross instead of nesting
      for (let widened = true; widened;) {
        widened = false
        for (const construct of constructs) {
          if (construct.melted) continue
          const startsInside = start > construct.from && start < construct.to
          const endsInside = end > construct.from && end < construct.to
          if (startsInside && endsInside) {
            // Inside the piece: kept between its markers
            if (start < construct.openTo) {
              start = construct.openTo
              widened = true
            }
            if (end > construct.closeFrom) {
              end = construct.closeFrom
              widened = true
            }
          } else if (startsInside) {
            // (from its text to past its end, "**[word**]": the whole piece)
            start = construct.from
            widened = true
          } else if (endsInside) {
            end = construct.to
            widened = true
          }
        }
        if (meltSame()) widened = true
      }
      changes.push({ from: start, insert: prefix }, { from: end, insert: suffix })
      stretches.push({ from: start, to: end })
      coveredTo = end
      on++
    }
  }
  removals.forEach(({ ranges, pieces }, inUnit) => {
    const cleared = clearUnitChanges(state, inUnit, ranges, construct => pieces.has(construct.from) &&
      sameFormatMarker(state.sliceDoc(construct.from, construct.openTo)) === sameFormatMarker(prefix), false)
    if (!cleared) return
    changes.push(...cleared.changes)
    stretches.push({ from: cleared.from, to: cleared.to })
  })
  if (!stretches.length) return null
  stretches.sort((a, b) => a.from - b.from)
  changes.sort((a, b) => a.from - b.from || (a.to || a.from) - (b.to || b.from))
  return { changes, from: stretches[0].from, to: stretches[stretches.length - 1].to, off, on }
}

// Cut, and a paste or a drop over a selection, delete without going through
// the keys above: the same care is taken of half-covered markers here. A
// paste of several lines into an aligned line also gives each line its own
// pair of tags, instead of spreading one pair over all of them.
const protectMarkersFilter = EditorState.transactionFilter.of(transaction => {
  if (!transaction.docChanged || isSyntaxRevealed()) return transaction
  const cut = transaction.isUserEvent('delete.cut')
  const paste = transaction.isUserEvent('input.paste') || transaction.isUserEvent('input.drop')
  if (!cut && !paste) return transaction
  const changes = []
  transaction.changes.iterChanges((fromA, toA, fromB, toB, inserted) => {
    changes.push({ from: fromA, to: toA, text: inserted.toString() })
  })
  if (changes.length !== 1) return transaction
  const change = changes[0]
  const state = transaction.startState

  let text = change.text
  if (paste && text.indexOf('\n') !== -1) {
    const aligned = findAlignedLine(state, change.from)
    if (aligned && change.from >= aligned.innerFrom && change.to <= aligned.innerTo) {
      text = text.split('\n').join('</p>\n' + aligned.opening)
    }
  }
  const safe = change.to > change.from ? safeDeletionRanges(state, change.from, change.to, cut) : null
  if (!safe && text === change.text) return transaction

  const ranges = safe && safe.length ? safe : (change.to > change.from ? [{ from: change.from, to: change.to }] : [])
  const at = ranges.length ? ranges[0].from : change.from
  const specs = ranges.map((range, index) => (index === 0 ? { from: range.from, to: range.to, insert: text } : { from: range.from, to: range.to }))
  if (!specs.length) specs.push({ from: at, insert: text })
  return {
    changes: specs,
    selection: { anchor: at + text.length },
    userEvent: cut ? 'delete.cut' : 'input.paste',
    scrollIntoView: true
  }
})

// Typing at either edge of a link's text, where its syntax is squeezed out of
// sight: the caret is drawn outside the link, so what is typed has to land
// outside it too. Without this, a word written after a link joined its label
// and became part of the link (reported 2026-11-11: a note ended up holding
// "[Code examples Here is a simple inline equation.](index.php?note=20)").
// Only while the syntax is hidden: with it revealed the writer sees the
// brackets and the caret inside them, and extending the label is the point.
function linkEdgeInsertPos(state, pos) {
  for (const side of [-1, 1]) {
    for (let node = syntaxTree(state).resolveInner(pos, side); node; node = node.parent) {
      if (node.name !== 'Link') continue
      const marks = node.getChildren('LinkMark')
      // The same shape decorateLink() asks for before hiding anything: a
      // link it leaves alone is one the caret sits in plainly.
      if (marks.length < 4 || !node.getChild('URL')) return null
      const textFrom = marks[0].to
      const textTo = marks[1].from
      if (textTo <= textFrom || !state.doc.sliceString(textFrom, textTo).trim()) return null
      if (pos === textTo) return node.to
      if (pos === textFrom) return node.from
      return null
    }
  }
  return null
}

const typeOutsideLinkFilter = EditorState.transactionFilter.of(transaction => {
  if (!transaction.docChanged || isSyntaxRevealed()) return transaction
  if (!transaction.isUserEvent('input.type')) return transaction

  let change = null
  let count = 0
  transaction.changes.iterChanges((fromA, toA, fromB, toB, inserted) => {
    count++
    change = { from: fromA, to: toA, text: inserted.toString() }
  })
  if (count !== 1 || !change || change.from !== change.to || !change.text) return transaction

  const moved = linkEdgeInsertPos(transaction.startState, change.from)
  if (moved === null) return transaction

  return {
    changes: { from: moved, insert: change.text },
    selection: { anchor: moved + change.text.length },
    userEvent: 'input.type',
    scrollIntoView: true
  }
})

// Live preview and Rich text: text typed on an empty line right under a
// drawn table, or right above it, starts behind an empty line instead. Glued
// to the table, a line of text is one more row of it for Markdown (GFM), or
// the paragraph its header row would end: the table drew it as a stray grey
// line under its last row, under the row button. The line the caret was on
// becomes the separator and the text goes on its own line, with an empty
// line on its other side too when text is there (the empty line kept a
// paragraph apart from the table, the typed text must not join it). A row
// typed by hand ("|…") stays where it is typed.
function tableNeighbourInsert(state, pos, text) {
  if (!text || /^[\s|]/.test(text) || text.indexOf('\n') !== -1) return null
  const doc = state.doc
  const line = doc.lineAt(pos)
  if (line.length) return null
  const blocks = getRenderedBlocks(doc)
  const above = line.number > 1 ? doc.line(line.number - 1) : null
  const below = line.number < doc.lines ? doc.line(line.number + 1) : null
  if (above && blocks.some(block => block.kind === 'table' && block.to === above.to)) {
    const after = below && below.text.trim() ? '\n' : ''
    return { insert: '\n' + text + after, caret: pos + 1 + text.length }
  }
  if (below && blocks.some(block => block.kind === 'table' && block.from === below.from)) {
    const before = above && above.text.trim() ? '\n' : ''
    return { insert: before + text + '\n', caret: pos + before.length + text.length }
  }
  return null
}

// The same for the empty line under a quote or a callout: text typed there
// is one more line of the quote for Markdown (lazy continuation), though the
// caret was put under it (arrow down, a click). It goes behind an empty line,
// with one on its other side too when text follows. A ">" typed there is
// meant for the quote and stays.
function quoteNeighbourInsert(state, pos, text) {
  if (!text || /^[\s>]/.test(text) || text.indexOf('\n') !== -1) return null
  const doc = state.doc
  const line = doc.lineAt(pos)
  if (line.length || line.number === 1) return null
  if (!quoteEndingAt(state, doc.line(line.number - 1))) return null
  const below = line.number < doc.lines ? doc.line(line.number + 1) : null
  const after = below && below.text.trim() ? '\n' : ''
  return { insert: '\n' + text + after, caret: pos + 1 + text.length }
}

// Rich text, the same on the empty line right under a list (the last line of
// the note, mostly): text typed there was more text of the last item for
// Markdown, at the margin and glued to the list
function listNeighbourInsert(state, pos, text) {
  if (isSyntaxRevealed() || !text || /^\s/.test(text) || text.indexOf('\n') !== -1) return null
  const doc = state.doc
  const line = doc.lineAt(pos)
  if (line.length || line.number === 1) return null
  if (!listItemAtLine(state, doc.line(line.number - 1))) return null
  const below = line.number < doc.lines ? doc.line(line.number + 1) : null
  const after = below && below.text.trim() ? '\n' : ''
  return { insert: '\n' + text + after, caret: pos + 1 + text.length }
}

const tableNeighbourTypingFilter = EditorState.transactionFilter.of(transaction => {
  if (!transaction.docChanged || !transaction.isUserEvent('input.type')) return transaction
  let change = null
  let count = 0
  transaction.changes.iterChanges((fromA, toA, fromB, toB, inserted) => {
    count++
    change = { from: fromA, to: toA, text: inserted.toString() }
  })
  if (count !== 1 || !change || change.from !== change.to) return transaction
  const placed = tableNeighbourInsert(transaction.startState, change.from, change.text) ||
    quoteNeighbourInsert(transaction.startState, change.from, change.text) ||
    listNeighbourInsert(transaction.startState, change.from, change.text)
  if (!placed) return transaction
  return {
    changes: { from: change.from, insert: placed.insert },
    selection: { anchor: placed.caret },
    userEvent: 'input.type',
    scrollIntoView: true
  }
})

// Rich text: the line of a table's column widths is out of sight
// (buildRenderedBlockDecorations), so the caret never stops on it, where what
// is typed would break the comment and show it as text. Coming from above it
// goes on to the table, from below to the end of the line over the comment.
const columnWidthsCaretFilter = EditorState.transactionFilter.of(transaction => {
  if (!transaction.selection || isSyntaxRevealed()) return transaction
  const selection = transaction.newSelection
  if (selection.ranges.length !== 1 || !selection.main.empty) return transaction
  const head = selection.main.head
  const doc = transaction.state.doc
  const block = getRenderedBlocks(doc).find(candidate => candidate.kind === 'table' &&
    candidate.widthsFrom !== undefined && head >= candidate.widthsFrom && head <= candidate.widthsTo)
  if (!block) return transaction
  const previous = transaction.startState.selection.main.head
  const upward = previous > block.widthsTo && block.widthsFrom > 0
  const target = upward ? block.widthsFrom - 1 : block.from
  return [transaction, { selection: { anchor: target }, sequential: true }]
})

// Rich text: a selection that starts in the text of a line and ends in front
// of a list item, whose marker is out of reach, takes the marker with it when
// it is deleted or replaced. It stayed behind in the middle of the joined
// line, as text ("one 4. four") or as a list inside the item (#1903).
const deletedMarkerFilter = EditorState.transactionFilter.of(transaction => {
  if (!transaction.docChanged || isSyntaxRevealed()) return transaction
  if (!['delete.selection', 'delete.cut', 'input.type', 'input.paste'].some(event => transaction.isUserEvent(event))) return transaction
  const state = transaction.startState
  const extra = []
  transaction.changes.iterChangedRanges((fromA, toA, fromB, toB) => {
    const first = state.doc.lineAt(fromA)
    const last = state.doc.lineAt(toA)
    if (first.number === last.number || fromA === first.from || fromA < lineTextStart(state, first)) return
    if (!isListMarkerLine(state, last)) return
    const textStart = lineTextStart(state, last)
    if (toA < textStart) extra.push({ from: toB, to: toB + textStart - toA })
  })
  if (extra.length !== 1) return transaction
  return [transaction, { changes: extra, sequential: true }]
})

// Rich text: the one empty line between two blocks is how Markdown keeps them
// apart, not a line of the note: it is drawn as the space between them, and
// the caret does not stop on it (#1903). It used to, and as the line of text
// it would become there (#1869) it pushed the rest of the note down on a
// click and pulled it back on the next. A click goes to the nearer of the two
// lines around it, an arrow to the line beyond. Several empty lines in a row
// are the same around the ones somebody added: Enter twice in the middle of a
// list leaves three, and only the one in the middle takes the caret. An empty
// line next to a block whose edge the caret cannot stand on (a table, a
// picture card, a rule, a toggle) takes it when it is alone, being the only way
// in between, and so does one at the end of the note.
const CARET_BLOCKS = ['Paragraph', 'BulletList', 'OrderedList', 'LetteredList', 'Blockquote', 'FencedCode']

function topBlock(state, line) {
  let node = syntaxTree(state).resolveInner(line.from + /^\s*/.exec(line.text)[0].length, 1)
  while (node.parent && node.parent.parent) node = node.parent
  return node.parent ? node : null
}

function topBlockName(state, line) {
  const block = topBlock(state, line)
  return block ? block.name : ''
}

function isBlockOfItsOwnLine(text) {
  return (attachmentLinksAsCards() && ATTACHMENT_LINK_LINE_REGEX.test(text)) || MEDIA_LINE_REGEX.test(text) ||
    TASKLIST_EMBED_LINE_REGEX.test(text) || ATTACHMENT_CARD_LINE_REGEX.test(text) || isNoteEmbedLine(text)
}

// Whether the caret can stand on the edge of the block this line is in
function isCaretBlockLine(state, line) {
  const block = topBlock(state, line)
  if (!block || (!CARET_BLOCKS.includes(block.name) && !block.name.startsWith('ATXHeading'))) return false
  if (isBlockOfItsOwnLine(line.text)) return false
  return !getRenderedBlocks(state.doc).some(rendered => line.from <= rendered.to && line.to >= rendered.from)
}

// The empty lines in a row around this one: the first, the last and the lines
// of text on both sides, null when they start or end the note or are a block's
// own (an empty line of a code block is a line of code)
function emptyLinesAround(state, number) {
  const doc = state.doc
  if (number < 2 || number >= doc.lines || doc.line(number).text.trim()) return null
  let first = number
  let last = number
  while (first > 1 && !doc.line(first - 1).text.trim()) first--
  while (last < doc.lines && !doc.line(last + 1).text.trim()) last++
  if (first === 1 || last === doc.lines) return null
  const above = doc.line(first - 1)
  const below = doc.line(last + 1)
  const inside = topBlock(state, above)
  if (inside && inside.name === 'FencedCode' && inside.to >= below.from) return null
  if (getToggles(doc).some(toggle => number > toggle.firstLine && number < toggle.lastLine &&
    (first - 1 <= toggle.firstLine || last + 1 >= toggle.lastLine))) return null
  return { first, last, above, below }
}

// Whether the only empty line between two blocks keeps them apart
function isSeparatorLine(state, number) {
  const run = emptyLinesAround(state, number)
  return !!run && run.first === run.last && isCaretBlockLine(state, run.above) && isCaretBlockLine(state, run.below)
}

// Rich text: which of several empty lines in a row take the caret. Of two, the
// one that goes on with the paragraph above, or else the second; the first and
// the last of three or more only keep the blocks apart.
function caretEmptyLines(state, run) {
  if (run.last - run.first >= 2) return { from: run.first + 1, to: run.last - 1 }
  const number = topBlockName(state, run.above) === 'Paragraph' && isCaretBlockLine(state, run.above) ? run.first : run.last
  return { from: number, to: number }
}

// The two lines the caret goes to from an empty line that only keeps blocks
// apart, null for a line that takes the caret. A line the caret cannot stand
// on (a table) is left out.
function linesBesideSeparator(state, number) {
  const run = emptyLinesAround(state, number)
  if (!run) return null
  if (run.first === run.last) return isSeparatorLine(state, number) ? { above: run.above, below: run.below } : null
  const caret = caretEmptyLines(state, run)
  if (number >= caret.from && number <= caret.to) return null
  const above = number === run.first ? run.above : state.doc.line(number - 1)
  const below = number === run.last ? run.below : state.doc.line(number + 1)
  return {
    above: above !== run.above || isCaretBlockLine(state, above) ? above : null,
    below: below !== run.below || isCaretBlockLine(state, below) ? below : null
  }
}

// The caret on the second of two empty lines under a block that is no
// paragraph: the line below keeps no space of its own until a letter is typed,
// or the click alone moved the rest of the note down
function caretOnSecondEmptyLine(state, number) {
  if (isSyntaxRevealed()) return false
  const run = emptyLinesAround(state, number)
  return !!run && run.last === run.first + 1 && number === run.last && caretEmptyLines(state, run).from === number
}

// Whether the lines on both sides of a run of empty lines are items of the
// same kind of list, at the margin
function listsJoin(state, run) {
  const below = listItemOfLine(state, run.below)
  if (!below || below.quote || below.indent) return false
  let above = listItemAtLine(state, run.above)
  above = above && above.item
  while (above && listItemDepth(above)) above = above.parent.parent
  const top = above && listItemOfNode(state, above)
  return !!top && top.type === below.type && !top.node.getChild('Task') === !below.node.getChild('Task')
}

// Backspace on the line under a list, or a quote, that ends the note: Enter
// left the list with two line breaks, one of them only the space under it, and
// the first press took that one away with nothing to see.
function leaveLinesUnderBlock(view, line) {
  const { state } = view
  const doc = state.doc
  if (line.length || line.number < 3 || doc.line(line.number - 1).text.trim()) return false
  const above = doc.line(line.number - 2)
  if (!above.text.trim() || !/List$|^Blockquote$/.test(topBlockName(state, above)) || !isCaretBlockLine(state, above)) return false
  for (let number = line.number + 1; number <= doc.lines; number++) {
    if (doc.line(number).text.trim()) return false
  }
  // (with more empty lines under it, one of them becomes that space)
  const to = line.number === doc.lines ? line.to : doc.line(line.number - 1).to
  view.dispatch({
    changes: { from: above.to, to },
    selection: { anchor: drawnTextEdges(state, above).end },
    userEvent: 'delete.backward',
    scrollIntoView: true
  })
  return true
}

// Backspace or Delete on an empty line somebody added takes it away with the
// empty line that kept it apart, and the caret goes to the text beside it. One
// of the two stayed behind, with the caret on a line that is only a space.
function deleteEmptyLine(forward) {
  return view => {
    const { state } = view
    if (state.readOnly || isSyntaxRevealed() || !state.selection.main.empty || state.selection.ranges.length > 1) return false
    const line = state.doc.lineAt(state.selection.main.head)
    if (!forward && leaveLinesUnderBlock(view, line)) return true
    const run = line.text.trim() ? null : emptyLinesAround(state, line.number)
    if (!run || run.first === run.last) return false
    const caret = caretEmptyLines(state, run)
    if (line.number !== (forward ? caret.to : caret.from)) return false
    const target = forward ? run.below : run.above
    if (!isCaretBlockLine(state, target)) return false
    const from = run.above.to
    // (nothing keeps apart the two halves of a list cut in two: it is one list
    // again, its numbers following on)
    const to = state.doc.line(listsJoin(state, run) ? run.last : run.last - run.first === 2 ? run.first + 1 : run.first).to
    const edges = drawnTextEdges(state, target)
    view.dispatch({
      changes: { from, to },
      selection: { anchor: forward ? edges.start - (to - from) : edges.end },
      userEvent: forward ? 'delete.forward' : 'delete.backward',
      scrollIntoView: true
    })
    return true
  }
}

let lastPointer = null
if (typeof window !== 'undefined') {
  window.addEventListener('pointerdown', event => { lastPointer = { x: event.clientX, y: event.clientY } }, true)
}

// The start and the end of the text drawn on a line, between the tags of an
// aligned one
function drawnTextEdges(state, line) {
  const aligned = ALIGNED_LINE_REGEX.exec(line.text)
  if (aligned) return { start: line.from + aligned[1].length, end: line.to - aligned[4].length }
  return { start: lineTextStart(state, line), end: line.to }
}

// Where a click on the space between two blocks puts the caret
function caretBesideSeparator(state, above, below) {
  if (!above) return drawnTextEdges(state, below).start
  if (!below) return drawnTextEdges(state, above).end
  const view = [...noteReferenceViews].find(candidate => candidate.state === state)
  const aboveEnd = drawnTextEdges(state, above).end
  if (!view || !lastPointer) return aboveEnd
  const belowText = drawnTextEdges(state, below)
  const top = view.coordsAtPos(aboveEnd, -1)
  const bottom = view.coordsAtPos(belowText.start, 1)
  if (!top || !bottom) return aboveEnd
  const under = lastPointer.y - top.bottom > bottom.top - lastPointer.y
  const pos = view.posAtCoords({ x: lastPointer.x, y: under ? bottom.top + 2 : top.bottom - 2 }, false)
  if (under) return pos >= belowText.start && pos <= belowText.end ? pos : belowText.start
  return pos >= above.from && pos <= aboveEnd ? pos : aboveEnd
}

const separatorCaretFilter = EditorState.transactionFilter.of(transaction => {
  if (transaction.docChanged || !transaction.selection || isSyntaxRevealed() || !transaction.isUserEvent('select')) return transaction
  const selection = transaction.newSelection
  if (selection.ranges.length !== 1 || !selection.main.empty) return transaction
  const state = transaction.startState
  const line = state.doc.lineAt(selection.main.head)
  const beside = linesBesideSeparator(state, line.number)
  if (!beside) return transaction
  const { above, below } = beside
  let target
  if (!lastInputWasKey) target = caretBesideSeparator(state, above, below)
  else {
    const down = state.selection.main.head < line.from
    // (next to a table, the only way in for the keys)
    if (!(down ? below : above)) return transaction
    target = down ? drawnTextEdges(state, below).start : drawnTextEdges(state, above).end
  }
  return [transaction, { selection: { anchor: target }, sequential: true }]
})

// Rich text: typing over a selection that starts at the start of an item (Home
// then Shift+End, Shift+Down...) replaces the text of the item, not its marker,
// which is not seen as selected: the line stayed at the margin, and the items
// under it were cut from their list.
const typeOverItemFilter = EditorState.transactionFilter.of(transaction => {
  if (!transaction.docChanged || isSyntaxRevealed() || !transaction.isUserEvent('input.type')) return transaction
  let only = null
  let count = 0
  transaction.changes.iterChanges((from, to, fromB, toB, insert) => { only = { from, to, insert }; count++ })
  if (count !== 1 || only.from === only.to || !only.insert.length || only.insert.lines > 1) return transaction
  const state = transaction.startState
  const line = state.doc.lineAt(only.from)
  if (!listItemOfLine(state, line)) return transaction
  const start = lineTextStart(state, line)
  // (nor does the marker of the last item stay in the text)
  const endLine = state.doc.lineAt(only.to)
  const to = endLine.number > line.number && listItemOfLine(state, endLine) ? Math.max(only.to, lineTextStart(state, endLine)) : only.to
  if (only.from > start || to < start || (only.from === start && to === only.to)) return transaction
  return {
    changes: { from: start, to, insert: only.insert },
    selection: { anchor: start + only.insert.length },
    userEvent: 'input.type',
    scrollIntoView: true
  }
})

// Rich text: a character typed over a selection of several lines with list
// items in it. Left to the browser, Chrome kept the line break, and what was
// left of the last item stood under the first one with no marker.
const typeOverItems = EditorView.domEventHandlers({
  beforeinput(event, view) {
    if (event.inputType !== 'insertText' || !event.data || event.isComposing || view.composing) return false
    if (isSyntaxRevealed() || view.state.readOnly || /^[([{'"`*_~]$/.test(event.data)) return false
    const { state } = view
    const { from, to } = state.selection.main
    const first = state.doc.lineAt(from)
    const last = state.doc.lineAt(to)
    if (state.selection.ranges.length > 1 || first.number === last.number) return false
    if (!listItemOfLine(state, first) && !listItemOfLine(state, last)) return false
    event.preventDefault()
    view.dispatch({
      changes: { from, to, insert: event.data },
      selection: { anchor: from + event.data.length },
      userEvent: 'input.type',
      scrollIntoView: true
    })
    return true
  }
})

// Rich text: what a line starts with is out of sight ("## ", "> ", a marker,
// the spaces of more text of an item), or several of them in a row. The caret
// could stop before or between them, where it is not drawn and what is typed
// breaks the quote or the item. A click there goes to the start of the text, Left from the text to
// the line above.
const hiddenStartCaretFilter = EditorState.transactionFilter.of(transaction => {
  if (transaction.docChanged || !transaction.selection || isSyntaxRevealed() || !transaction.isUserEvent('select')) return transaction
  const selection = transaction.newSelection
  if (selection.ranges.length !== 1 || !selection.main.empty) return transaction
  const state = transaction.startState
  const head = selection.main.head
  const line = state.doc.lineAt(head)
  const start = lineTextStart(state, line)
  if (head >= start) return transaction
  const before = state.selection.main.head
  const back = lastInputWasKey && before >= start && before <= line.to && line.number > 1
  return [transaction, { selection: { anchor: back ? line.from - 1 : start }, sequential: true }]
})

// After a change the grammar is read again for 20ms, then whenever the page is
// idle: on a slow machine the lines below lost their list look for as long. The
// part in view is read to its end before it is painted.
const syntaxInView = ViewPlugin.fromClass(class {
  update(update) {
    if (!update.docChanged) return
    const { view } = update
    const behind = () => !syntaxTreeAvailable(view.state, view.viewport.to)
    if (!behind()) return
    queueMicrotask(() => {
      if (view.dom.isConnected && behind()) forceParsing(view, view.viewport.to, 100)
    })
  }
})

// Rich text: a caret left by a change against syntax out of sight (the "[" of
// a link after the space before it was deleted, its "](" after the line moved)
// has no place on that side and was not drawn. It leans on the other side.
const hiddenEdgeCaret = ViewPlugin.fromClass(class {
  update(update) {
    if ((!update.docChanged && !update.selectionSet) || isSyntaxRevealed()) return
    update.view.requestMeasure({
      key: 'poznote-hidden-edge-caret',
      read: view => {
        const range = view.state.selection.main
        if (!range.empty || !view.hasFocus || view.composing) return null
        const side = range.assoc || 1
        const drawn = rect => !!rect && rect.bottom - rect.top > 1
        if (drawn(view.coordsAtPos(range.head, side)) || !drawn(view.coordsAtPos(range.head, -side))) return null
        return { head: range.head, side: -side, goal: range.goalColumn }
      },
      write: (found, view) => {
        if (!found) return
        setTimeout(() => {
          const range = view.state.selection.main
          if (!view.dom.isConnected || !range.empty || range.head !== found.head) return
          view.dispatch({ selection: EditorSelection.create([EditorSelection.cursor(found.head, found.side, undefined, found.goal)]) })
        }, 0)
      }
    })
  }
})

// Where the text of a list item starts, past every marker its line holds
// ("- ", "> 1. ", "  - [ ] ", "- - "), null for a line that is no item
function itemTextStart(state, line) {
  if (!listItemOfLine(state, line)) return null
  let start = line.from + quotePrefix(line.text).length
  for (let item; (item = LIST_ITEM_PREFIX_REGEX.exec(line.text.slice(start - line.from))); start += item[0].length) {
    const mark = start + item[1].length
    if (syntaxTree(state).resolveInner(mark, 1).name !== 'ListMark') break
  }
  // (a marker with nothing after it, not even a space, is an empty item too)
  return EMPTY_ITEM_LINE_REGEX.test(state.sliceDoc(start, line.to)) ? line.to : start
}

// Both views: the caret that comes to a list item from another line, by Arrow
// up or down, or by a click on an item with no text yet, goes where its text
// is. The place is worked out while the line's syntax is out of sight, and in
// a quote or a nested list more than one position is drawn there: the caret
// could stop in front of the marker, and the text typed ("> new- ") was no
// item any more (issue #1902). In Live preview the syntax then comes back
// under the pointer, which was read as a drag over it: the click selected the
// marker, and typing replaced it. Until the next click or key, a selection
// that stays in that empty item is still that click.
// Once on the item the caret goes where it is put: its syntax can be edited.
let clickedEmptyItem = null
if (typeof window !== 'undefined') {
  for (const type of ['pointerdown', 'keydown']) {
    window.addEventListener(type, () => { clickedEmptyItem = null }, true)
  }
}

const itemCaretFilter = EditorState.transactionFilter.of(transaction => {
  if (transaction.docChanged || !transaction.selection || !transaction.isUserEvent('select')) return transaction
  const selection = transaction.newSelection
  if (selection.ranges.length !== 1) return transaction
  const { anchor, head, empty } = selection.main
  const state = transaction.startState
  const line = state.doc.lineAt(head)
  const before = state.selection.main.head
  if (anchor < line.from || anchor > line.to || (lastInputWasKey && !empty)) return transaction
  if (lastInputWasKey || clickedEmptyItem !== line.from) {
    if (before >= line.from && before <= line.to) return transaction
    // (Right at the end of the line above walks through what the view shows)
    if (lastInputWasKey && before === line.from - 1 && head === line.from) return transaction
  }
  const start = itemTextStart(state, line)
  if (start === null) return transaction
  if (!lastInputWasKey) {
    if (start !== line.to) return transaction
    clickedEmptyItem = line.from
  }
  if (empty && head >= start) return transaction
  return [transaction, { selection: { anchor: start }, sequential: true }]
})

// Arrow up or down that lands on such a line goes on to the next one, in the
// same column
function stepOverSeparator(forward) {
  return view => {
    if (isSyntaxRevealed()) return false
    const { state } = view
    const range = state.selection.main
    if (!range.empty || state.selection.ranges.length > 1) return false
    const move = from => verticalTargetOverHiddenStart(view, from, forward) || view.moveVertically(from, forward)
    const gap = move(range)
    const line = state.doc.lineAt(gap.head)
    const beside = linesBesideSeparator(state, line.number)
    if (!beside) return false
    const target = forward ? beside.below : beside.above
    if (!target) return false
    const { start, end } = drawnTextEdges(state, target)
    // (a code block's fence is not drawn: codeFenceCaretFilter goes on to
    // the code from there)
    let head = forward ? start : end
    const edge = view.coordsAtPos(head, forward ? 1 : -1)
    if (edge && !CODE_FENCE_LINE.test(target.text)) {
      const pos = view.posAtCoords({
        x: view.contentDOM.getBoundingClientRect().left + (gap.goalColumn || 0),
        y: forward ? edge.top + 2 : edge.bottom - 2
      }, false)
      if (pos <= target.to) head = Math.min(Math.max(pos, start), end)
    }
    view.dispatch({
      selection: EditorSelection.create([EditorSelection.cursor(head, forward ? 1 : -1, undefined, gap.goalColumn)]),
      scrollIntoView: true,
      userEvent: 'select'
    })
    return true
  }
}

// Rich text: a caret on a fence line of a code block, whose "```" is out of
// sight, had nowhere to be drawn (the opening fence of a bare block is
// replaced by an empty label, the closing one squeezed to a height of
// nothing), and what was typed went into the fence. A click on the frame
// above the first line of code or below the last one landed there, and in a
// block of one empty line those two lines are most of the frame, so a click
// in it seemed to do nothing. The caret goes to the start of the first line
// of code or the end of the last one instead; one leaving that line for its
// fence (Left at the start of the block, Right at its end) goes on out of the
// block, to the line above or below it. A browser-made click (the first one,
// left to the browser for the spell checker) and the keys both come as
// "select". A block with no line between its fences is left as it is.
const CODE_FENCE_LINE = /^\s*(?:`{3,}|~{3,})/

// Whether the last thing the person did was a key or a click: the user event
// does not tell (a key read back from the page within 50ms of a click comes
// as "select.pointer", a click left to the browser as "select")
let lastInputWasKey = false
if (typeof window !== 'undefined') {
  window.addEventListener('keydown', () => { lastInputWasKey = true }, true)
  window.addEventListener('pointerdown', () => { lastInputWasKey = false }, true)
}

const codeFenceCaretFilter = EditorState.transactionFilter.of(transaction => {
  if (!transaction.selection || isSyntaxRevealed() || !transaction.isUserEvent('select')) return transaction
  const selection = transaction.newSelection
  if (selection.ranges.length !== 1 || !selection.main.empty) return transaction
  const state = transaction.state
  const doc = state.doc
  const head = selection.main.head
  const line = doc.lineAt(head)
  if (!CODE_FENCE_LINE.test(line.text)) return transaction
  let node = syntaxTree(state).resolveInner(line.from + /^\s*/.exec(line.text)[0].length, 1)
  while (node && node.name !== 'FencedCode') node = node.parent
  if (!node) return transaction
  const first = doc.lineAt(node.from)
  const last = doc.lineAt(node.to)
  const closed = last.number > first.number && CODE_FENCE_LINE.test(last.text)
  const lastCode = closed ? last.number - 1 : last.number
  if (lastCode <= first.number) return transaction
  const byKey = lastInputWasKey
  const previous = transaction.startState.selection.main
  const previousLine = previous.empty && previous.head <= doc.length ? doc.lineAt(previous.head).number : 0
  let target = null
  if (line.number === first.number) {
    target = byKey && previousLine === first.number + 1 && first.number > 1
      ? doc.line(first.number - 1).to
      : doc.line(first.number + 1).from
  } else if (closed && line.number === last.number) {
    target = byKey && previousLine === lastCode && last.number < doc.lines
      ? doc.line(last.number + 1).from
      : doc.line(lastCode).to
  }
  if (target === null || target === head) return transaction
  // (out of the block, past the empty line that keeps it from the next one)
  const out = doc.lineAt(target)
  if (linesBesideSeparator(state, out.number)) {
    const down = out.number > last.number
    const beyond = doc.line(out.number + (down ? 1 : -1))
    target = down ? lineTextStart(state, beyond) : beyond.to
  }
  return [transaction, { selection: { anchor: target }, sequential: true }]
})

// Rich text, a caret in what a toggle hides: the body of a folded one, the
// closing lines of an open one (its blank line before </details> and that
// line itself), or the <details> line above a title of its own. Those lines
// have no height, so a caret there was drawn on top of what follows, or not
// at all, and what was typed went into the tags: pasting a toggle at the end
// of a note left the caret after </details>, and the next word became
// "</details>word", breaking the toggle. A caret below the title goes past
// the toggle, to the start of the line after it, or one opened after a
// toggle that ends the note (as Arrow down out of a code block does), or
// back to the end of what shows above (the title of a folded toggle, the
// last line of an open one's body) when it came from below. One on the
// <details> line goes to the title, or out above the toggle when it came
// from the title. With the syntax revealed (Live preview) the caret brings
// the toggle back as text, nothing to do.
function toggleTitleCaret(doc, toggle) {
  const title = doc.line(toggle.summaryLine)
  const close = /<\/summary\s*>/i.exec(title.text)
  return close ? title.from + close.index : title.to
}

function toggleHiddenSpans(doc, toggle, open) {
  const spans = []
  if (toggle.firstLine < toggle.summaryLine) {
    const above = toggle.firstLine > 1 ? doc.line(toggle.firstLine - 1).to : null
    spans.push({ from: doc.line(toggle.firstLine).from, to: doc.line(toggle.summaryLine).from - 1, down: toggleTitleCaret(doc, toggle), up: above, before: true })
  }
  if (toggle.summaryLine >= toggle.lastLine) return spans
  const last = doc.line(toggle.lastLine)
  if (!open) {
    spans.push({ from: doc.line(toggle.summaryLine + 1).from, to: last.to, up: toggleTitleCaret(doc, toggle), outer: true })
    return spans
  }
  if (/\S/.test(last.text.replace(/<\/details\s*>/gi, ''))) return spans
  let first = toggle.lastLine
  if (first - 1 > toggle.summaryLine && !doc.line(first - 1).text.trim()) first--
  if (first - 1 > toggle.summaryLine) spans.push({ from: doc.line(first).from, to: last.to, up: doc.line(first - 1).to })
  return spans
}

// A caret just after text leans back on it: leaning forward on a hidden tag
// (the </summary> of a title), it was drawn against text of no size and had
// no height
function caretLeaningOnText(doc, pos) {
  const before = pos > 0 ? doc.sliceString(pos - 1, pos) : ''
  return EditorSelection.create([EditorSelection.cursor(pos, before && before !== '\n' && before !== '>' ? -1 : 1)])
}

const toggleHiddenCaretFilter = EditorState.transactionFilter.of(transaction => {
  if (isSyntaxRevealed()) return transaction
  // Typing in a title leaves the caret just before its squeezed </summary>,
  // leaning forward on it: drawn against text of no size, it had no height
  // until End. Leaning back on the typed text, it shows.
  if (transaction.docChanged && transaction.isUserEvent('input.type')) {
    const cursor = transaction.newSelection.main
    if (transaction.newSelection.ranges.length === 1 && cursor.empty && cursor.assoc >= 0) {
      const line = transaction.newDoc.lineAt(cursor.head)
      const close = /<\/summary\s*>/i.exec(line.text)
      if (close && line.from + close.index === cursor.head && cursor.head > line.from &&
          !/>$/.test(line.text.slice(0, close.index))) {
        return [transaction, { selection: EditorSelection.create([EditorSelection.cursor(cursor.head, -1)]), sequential: true }]
      }
    }
  }
  if (!transaction.selection) return transaction
  if (!transaction.isUserEvent('select') && !transaction.isUserEvent('input.paste') && !transaction.isUserEvent('input.drop')) return transaction
  const selection = transaction.newSelection
  if (selection.ranges.length !== 1 || !selection.main.empty) return transaction
  const state = transaction.state
  const doc = state.doc
  const head = selection.main.head
  const previous = transaction.changes.mapPos(transaction.startState.selection.main.head, -1)
  const headLine = doc.lineAt(head)
  // A key that stepped over a whole toggle, from the line under it to the
  // one above or back: the editor finds no line of text in between when the
  // title is all it shows. The caret stops on the title, or coming up into
  // an open toggle, on the last line of its body.
  if (lastInputWasKey && !transaction.docChanged) {
    const previousLine = doc.lineAt(previous).number
    for (const toggle of getToggles(doc)) {
      const up = previousLine === toggle.lastLine + 1 && headLine.number === toggle.firstLine - 1
      const down = previousLine === toggle.firstLine - 1 && headLine.number === toggle.lastLine + 1
      if (!up && !down) continue
      let target = toggleTitleCaret(doc, toggle)
      if (up && isToggleOpen(state, toggle)) {
        const closing = toggleHiddenSpans(doc, toggle, true).find(candidate => !candidate.before)
        if (closing) target = closing.up
      }
      return [transaction, { selection: caretLeaningOnText(doc, target), sequential: true }]
    }
  }
  for (const toggle of getToggles(doc)) {
    // A title with no text: the one place for the caret is the strut before
    // </summary> (decorateToggles); the rest of the line is its hidden tags.
    // Leaving that place by a key goes on out of the title, above the
    // toggle or into what follows it.
    if (toggle.implicitTitle || headLine.number !== toggle.summaryLine) continue
    if (headLine.text.replace(/<\/?(?:details|summary)\b[^>]*>/gi, '').trim()) break
    const strut = toggleTitleCaret(doc, toggle)
    if (head === strut) break
    let target = strut
    if (previous === strut && head < strut && toggle.firstLine > 1) {
      target = doc.line(toggle.firstLine - 1).to
    } else if (previous === strut && head > strut && toggle.lastLine > toggle.summaryLine) {
      const open = isToggleOpen(state, toggle)
      let line = toggle.summaryLine + 1
      if (open) { while (line < toggle.lastLine && !doc.line(line).text.trim()) line++ }
      if (!open || line >= toggle.lastLine) {
        if (toggle.lastLine === doc.lines) {
          return [transaction, { changes: { from: doc.length, insert: '\n' }, selection: { anchor: doc.length + 1 }, sequential: true }]
        }
        line = toggle.lastLine + 1
      }
      target = doc.line(line).from
    }
    return [transaction, { selection: caretLeaningOnText(doc, target), sequential: true }]
  }
  let span = null
  for (const toggle of getToggles(doc)) {
    for (const candidate of toggleHiddenSpans(doc, toggle, isToggleOpen(state, toggle))) {
      if (head < candidate.from || head > candidate.to) continue
      // The outermost folded toggle hides everything inside it
      if (!span || (candidate.outer && (!span.outer || candidate.from < span.from))) span = candidate
    }
  }
  if (!span) return transaction
  let target
  if (span.before) {
    target = previous > span.to && span.up !== null ? span.up : span.down
  } else if (previous > span.to) {
    target = span.up
  } else {
    const lastLine = doc.lineAt(span.to)
    if (lastLine.number === doc.lines) {
      return [transaction, { changes: { from: doc.length, insert: '\n' }, selection: { anchor: doc.length + 1 }, sequential: true }]
    }
    target = doc.line(lastLine.number + 1).from
  }
  if (target === head) return transaction
  return [transaction, { selection: caretLeaningOnText(doc, target), sequential: true }]
})

// Rich text: a heading whose whole text has just been deleted goes back to a
// plain line, as a word processor does (#1785). Its "## " is out of sight, so the
// line looked empty and still drew the "Heading N" placeholder, and what was
// typed next became a heading again. Only after a deletion that leaves the
// line with markers alone: a heading inserted empty from a menu keeps its
// level and its placeholder, waiting for its text. One transaction, so a
// single Ctrl+Z gives back the heading with its text. With the syntax
// revealed (Live preview) the writer sees the "## " and removes it if they
// want to.
const EMPTY_ATX_LINE = /^ {0,3}#{1,6}(?:[ \t]+#*)?[ \t]*$/

function isAtxHeadingLine(state, line) {
  const indent = /^ {0,3}/.exec(line.text)[0].length
  for (let node = syntaxTree(state).resolveInner(line.from + indent, 1); node; node = node.parent) {
    if (node.name.startsWith('ATXHeading')) return node.from >= line.from
  }
  return false
}

const emptiedHeadingFilter = EditorState.transactionFilter.of(transaction => {
  if (!transaction.docChanged || isSyntaxRevealed() || !transaction.isUserEvent('delete')) return transaction
  const start = transaction.startState
  const cleared = []
  const seen = new Set()
  transaction.changes.iterChangedRanges((fromA, toA, fromB) => {
    const line = transaction.newDoc.lineAt(fromB)
    if (seen.has(line.number) || !EMPTY_ATX_LINE.test(line.text)) return
    seen.add(line.number)
    const before = start.doc.lineAt(fromA)
    if (EMPTY_ATX_LINE.test(before.text) || !isAtxHeadingLine(start, before)) return
    cleared.push({ from: line.from, to: line.to })
  })
  if (!cleared.length) return transaction
  return [transaction, { changes: cleared, sequential: true }]
})

// A triple click selects a whole line, and CodeMirror takes its line break
// along (a code editor's habit: cutting the selection removes the line). In
// the live views that drew the highlight across the editor and the caret at
// the start of the next line, and typing over the selection joined the next
// line to what was typed. Here the selection stops at the end of the line.
// Both ways a triple click arrives are covered: CodeMirror's own, and the
// browser's, which handles the first clicks in an editor in Chrome
// (leaveFirstClickToBrowser() in main.js) and which CodeMirror reads back
// from the DOM; hence a window listener in the capture phase, ahead of both.
let lineClickDown = false
let lineClickUntil = 0
if (typeof window !== 'undefined') {
  window.addEventListener('mousedown', event => {
    lineClickDown = event.button === 0 && event.detail >= 3
    lineClickUntil = 0
  }, true)
  window.addEventListener('mouseup', () => {
    // the selection the browser settles on can be read a moment later
    if (lineClickDown) lineClickUntil = Date.now() + 300
    lineClickDown = false
  }, true)
}

const lineClickFilter = EditorState.transactionFilter.of(transaction => {
  if (transaction.docChanged || !transaction.selection) return transaction
  if (!lineClickDown && Date.now() >= lineClickUntil) return transaction
  const selection = transaction.selection
  if (selection.ranges.length !== 1) return transaction
  const range = selection.main
  const doc = transaction.newDoc
  // a drag that goes on after the third click extends line by line, and
  // ends on a line start just the same
  if (range.empty || doc.lineAt(range.to).from !== range.to) return transaction
  const end = range.to - 1
  const anchor = range.anchor === range.to ? end : range.anchor
  const head = range.head === range.to ? end : range.head
  return [transaction, { selection: EditorSelection.single(anchor, head) }]
})

function deleteSelectionSafely(view) {
  if (isSyntaxRevealed() || view.state.readOnly) return false
  const selection = view.state.selection
  if (selection.ranges.length !== 1 || selection.main.empty) return false
  const ranges = safeDeletionRanges(view.state, selection.main.from, selection.main.to, true)
  if (!ranges || !ranges.length) return false
  view.dispatch({
    changes: ranges,
    selection: { anchor: ranges[0].from },
    userEvent: 'delete.selection',
    scrollIntoView: true
  })
  return true
}

// Enter in a list item, in front of a space: the space would open the new
// item ("-  rest"), where the marker and its spaces are one piece and what is
// typed lands behind them, stuck to the next word. It goes, as the editor's
// own Enter does on a plain line.
function dropSpacesAfterCaretOnEnter(view) {
  const { state } = view
  const main = state.selection.main
  if (state.readOnly || !main.empty) return false
  const line = state.doc.lineAt(main.head)
  const prefix = LIST_ITEM_PREFIX_REGEX.exec(line.text)
  if (!prefix || main.head < line.from + prefix[0].length) return false
  if (syntaxTree(state).resolveInner(line.from + prefix[1].length, 1).name !== 'ListMark') return false
  let end = main.head
  while (end < line.to && /[ \t]/.test(state.sliceDoc(end, end + 1))) end++
  if (end > main.head && end < line.to) view.dispatch({ changes: { from: main.head, to: end }, userEvent: 'delete' })
  return false
}

// Enter inside a bold word (or a link, a colour, some inline code): the line
// is about to be cut there, by the editor or by one of the handlers above,
// and each half needs its own markers: "- **bo|ld**" would otherwise become
// "- **bo" and "- ld**", two lines of stars. At the edge of a word the caret
// simply steps outside it first.
function carryFormatsOverEnter(view, format) {
  setTimeout(() => {
    const livePlugin = view.plugin(livePreviewPlugin)
    const main = view.state.selection.main
    if (!livePlugin || !main.empty || view.state.readOnly) return
    livePlugin.pendingFormat = { pos: main.head, prefix: format.prefix, suffix: format.suffix }
    view.dispatch({ effects: refreshLivePreviewEffect.of(null) })
  }, 0)
}

// The format waiting at the caret for its first character is asked for
// again: it is turned off
export function dropPendingFormat(view, prefix) {
  const livePlugin = view.plugin(livePreviewPlugin)
  const waiting = livePlugin ? livePlugin.pendingFormat : null
  const main = view.state.selection.main
  if (!waiting || !main.empty || waiting.pos !== main.head || !pendingFormatHolds(waiting, prefix)) return false
  // (the other formats waiting with it stay)
  const kept = []
  for (const piece of splitPendingFormat(waiting)) {
    if (/^[*_]{1,3}$/.test(piece.prefix) && /^[*_]{1,2}$/.test(prefix)) {
      const left = piece.prefix.length - prefix.length
      if (left > 0) kept.push({ prefix: piece.prefix.slice(0, left), suffix: piece.suffix.slice(0, left) })
    } else if (!pendingFormatHolds({ prefix: piece.prefix }, prefix)) {
      kept.push(piece)
    }
  }
  livePlugin.pendingFormat = kept.length
    ? { pos: waiting.pos, prefix: kept.map(piece => piece.prefix).join(''), suffix: kept.slice().reverse().map(piece => piece.suffix).join('') }
    : null
  view.dispatch({ effects: refreshLivePreviewEffect.of(null) })
  return true
}

// "**<u>" + "</u>**" as its formats, outermost first
function splitPendingFormat(waiting) {
  const pieces = []
  const openings = waiting.prefix.match(/<[^<>]+>|\*{1,3}|_{1,3}|~~|==|`/g) || []
  const closings = (waiting.suffix.match(/<\/[^<>]+>|\*{1,3}|_{1,3}|~~|==|`/g) || []).reverse()
  openings.forEach((prefix, index) => pieces.push({ prefix, suffix: closings[index] || '' }))
  return pieces
}

function pendingFormatHolds(waiting, prefix) {
  if (prefix === 'color' || prefix === 'background-color') {
    return (waiting.prefix.match(/<span\b[^<>]*>/gi) || []).some(tag => spanStyleProperty(tag) === prefix)
  }
  if (/^[*_]{1,3}$/.test(prefix)) {
    const stars = (waiting.prefix.match(/[*_]/g) || []).length
    return prefix.length === 3 ? stars === 3 : (prefix.length === 2 ? stars >= 2 : stars % 2 === 1)
  }
  return waiting.prefix.toLowerCase().indexOf(prefix.toLowerCase()) !== -1
}

// The commands below read the grammar to know what an item is. On a slow
// machine it can still be behind the last change when the next key comes: Enter
// then broke the line and left the item without its marker (#1903). It is
// brought up to date first, as far as the caret; nothing to do most of the time.
function readSyntaxFirst(view) {
  const { state } = view
  const upto = Math.min(state.doc.length, state.doc.lineAt(state.selection.main.to).to + 200)
  if (!syntaxTreeAvailable(state, upto)) forceParsing(view, upto, 200)
  return false
}

function splitInlineFormatsOnEnter(view) {
  // (in live preview too: the stars are in sight there, but a bold word cut
  // over two list items is no more wanted)
  if (view.state.readOnly) return false
  const { state } = view
  const main = state.selection.main
  if (!main.empty) return false
  const waitingPlugin = view.plugin(livePreviewPlugin)
  const waitingFormat = waitingPlugin ? waitingPlugin.pendingFormat : null
  if (waitingFormat && waitingFormat.pos === main.head && !isSyntaxRevealed() &&
      state.doc.lineAt(main.head).text.replace(LIST_ITEM_PREFIX_REGEX, '').trim() === '' && !LIST_ITEM_PREFIX_REGEX.test(state.doc.lineAt(main.head).text)) {
    carryFormatsOverEnter(view, waitingFormat)
    return false
  }
  // Raw places are left alone, inline code excepted: it is one of the
  // formats found below, and cannot run over two lines either
  let inInlineCode = false
  for (let node = syntaxTree(state).resolveInner(main.head, -1); node; node = node.parent) {
    if (node.name === 'FencedCode' || node.name === 'CodeBlock') return false
    if (node.name === 'InlineCode') inInlineCode = true
  }
  if (!inInlineCode && isRawTypingContext(state, main.head)) return false
  const line = state.doc.lineAt(main.head)
  const constructs = findInlineConstructs(state, line)
  if (!constructs.length) return false

  let pos = main.head
  // (the formats whose text ends at the caret, innermost first)
  const ended = []
  for (let moved = true; moved;) {
    moved = false
    for (const construct of constructs) {
      if (construct.openTo === pos && construct.closeFrom > pos) {
        pos = construct.from
        moved = true
      } else if (construct.closeFrom === pos && construct.openTo < pos) {
        pos = construct.to
        ended.push(construct)
        moved = true
      }
    }
  }
  const around = constructs
    .filter(construct => construct.openTo < pos && pos < construct.closeFrom)
    .sort((a, b) => a.from - b.from)
  if (!around.length) {
    if (pos !== main.head) view.dispatch({ selection: { anchor: pos } })
    // Rich text: bold typed up to the end of the line goes on on the next
    // one, as it does in a word processor. Nothing is written until a character
    // is typed (armPendingFormat), so a line left empty stays empty.
    const carried = ended.filter(construct => construct.kind === 'mark')
    if (carried.length && !isSyntaxRevealed()) {
      carryFormatsOverEnter(view, {
        prefix: carried.slice().reverse().map(construct => state.sliceDoc(construct.from, construct.openTo)).join(''),
        suffix: carried.map(construct => state.sliceDoc(construct.closeFrom, construct.to)).join('')
      })
    }
    return false
  }
  const closing = around.slice().reverse().map(construct => state.sliceDoc(construct.closeFrom, construct.to)).join('')
  const opening = around.map(construct => state.sliceDoc(construct.from, construct.openTo)).join('')
  view.dispatch({
    changes: { from: pos, insert: closing + opening },
    selection: { anchor: pos + closing.length },
    userEvent: 'input'
  })
  // (the markers just written around the caret are not an empty pair waiting
  // for its text, which the next handler would take back)
  readSyntaxFirst(view)
  const livePlugin = view.plugin(livePreviewPlugin)
  if (livePlugin) livePlugin.emptyPair = null
  // Once the line is broken, the caret goes inside the markers reopened on
  // the new line: what is typed next carries the format on
  setTimeout(() => {
    const head = view.state.selection.main.head
    if (view.state.selection.main.empty && view.state.sliceDoc(head, head + opening.length) === opening) {
      view.dispatch({ selection: { anchor: head + opening.length } })
    }
  }, 0)
  // The line itself is broken by whoever comes next
  return false
}

// Ctrl+Backspace and Ctrl+Delete take a word, and would take the hidden
// markers standing next to it with it. The word is found past those markers,
// and what is deleted keeps the markers of any format it only covers in part.
function deleteWordSafely(view, forward) {
  if (isSyntaxRevealed() || view.state.readOnly) return false
  const { state } = view
  const main = state.selection.main
  if (!main.empty) return false
  const line = state.doc.lineAt(main.head)
  const constructs = findInlineConstructs(state, line)
  if (!constructs.length) return false

  let pos = main.head
  for (let moved = true; moved;) {
    moved = false
    for (const construct of constructs) {
      if (!forward && construct.to === pos && construct.closeFrom < pos) {
        pos = construct.closeFrom
        moved = true
      } else if (forward && construct.from === pos && construct.openTo > pos) {
        pos = construct.openTo
        moved = true
      }
    }
  }
  const target = view.moveByGroup(EditorSelection.cursor(pos), forward).head
  let from = Math.min(pos, target)
  let to = Math.max(pos, target)
  // (a word, not the line break and what follows)
  from = Math.max(from, line.from)
  to = Math.min(to, line.to)
  if (from === to) return false
  let ranges = safeDeletionRanges(state, from, to, true)
  if (!ranges) {
    if (pos === main.head) return false
    ranges = [{ from, to }]
  }
  if (!ranges.length) return true
  const widened = ranges.map(range => widenOverEmptyConstructs(constructs, range))
  view.dispatch({
    changes: widened,
    selection: { anchor: widened[0].from },
    userEvent: forward ? 'delete.forward' : 'delete.backward',
    scrollIntoView: true
  })
  return true
}

// Delete at the end of a line brings the next line up: its text, not the
// bullet, the "##" or the ">" it starts with, which would otherwise show up
// as characters in the middle of the joined line
function joinNextLineOnDelete(view) {
  if (isSyntaxRevealed() || view.state.readOnly) return false
  const { state } = view
  const main = state.selection.main
  if (!main.empty) return false
  const line = state.doc.lineAt(main.head)
  if (main.head !== line.to || line.number === state.doc.lines || !line.text.trim()) return false
  if (isRawTypingContext(state, main.head)) return false
  const next = state.doc.line(line.number + 1)
  const prefix = LINE_BLOCK_PREFIX_WITH_LETTERS_REGEX.exec(next.text)[0]
  if (!prefix.trim()) return false
  const name = syntaxTree(state).resolveInner(next.from + /^\s*/.exec(next.text)[0].length, 1).name
  if (name !== 'ListMark' && name !== 'HeaderMark' && name !== 'QuoteMark') return false
  view.dispatch({ changes: { from: line.to, to: next.from + prefix.length }, userEvent: 'delete.forward' })
  return true
}

// Enter at the very start of a heading's text makes room above it; the
// heading stays the heading (the editor would leave an empty "##" line there
// and turn the title under it into ordinary text)
function openLineAboveHeadingOnEnter(view) {
  if (isSyntaxRevealed() || view.state.readOnly) return false
  const { state } = view
  const main = state.selection.main
  if (!main.empty) return false
  const line = state.doc.lineAt(main.head)
  const mark = /^ {0,3}#{1,6}[ \t]+/.exec(line.text)
  if (!mark || main.head > line.from + mark[0].length || line.length === mark[0].length) return false
  if (syntaxTree(state).resolveInner(line.from + /^ */.exec(line.text)[0].length, 1).name !== 'HeaderMark') return false
  view.dispatch({
    changes: { from: line.from, insert: '\n' },
    selection: { anchor: line.from + 1 + mark[0].length },
    userEvent: 'input',
    scrollIntoView: true
  })
  return true
}

// Rich text, next to a table (which is never shown as source): Backspace
// and Delete must not pull a line of text into the table's last or first row,
// and Enter at its end starts a line under it instead of a table row.
function findTableEdge(state, pos) {
  return getRenderedBlocks(state.doc).find(block => block.kind === 'table' && (block.to === pos || block.from === pos)) || null
}

function guardTableOnBackspace(view) {
  if (isSyntaxRevealed() || view.state.readOnly) return false
  const { state } = view
  const main = state.selection.main
  if (!main.empty) return false
  const line = state.doc.lineAt(main.head)
  if (findTableEdge(state, main.head)) return true
  if (main.head !== line.from || line.number === 1) return false
  const table = findTableEdge(state, line.from - 1)
  if (!table || table.to !== line.from - 1) return false
  // An empty line under the table goes; a line of text stays where it is
  if (!line.length) view.dispatch({ changes: { from: line.from - 1, to: line.from }, userEvent: 'delete.backward' })
  return true
}

function guardTableOnDelete(view) {
  if (isSyntaxRevealed() || view.state.readOnly) return false
  const { state } = view
  const main = state.selection.main
  if (!main.empty) return false
  const line = state.doc.lineAt(main.head)
  const atTable = findTableEdge(state, main.head)
  if (atTable && atTable.from === main.head) return true
  if (main.head !== line.to || line.number === state.doc.lines) return false
  const next = state.doc.line(line.number + 1)
  const table = findTableEdge(state, next.from)
  if (atTable) {
    // At the end of the table: an empty line under it goes
    if (!next.length) view.dispatch({ changes: { from: line.to, to: next.to }, userEvent: 'delete.forward' })
    return true
  }
  if (!table || table.from !== next.from) return false
  if (!line.length) view.dispatch({ changes: { from: line.from, to: next.from }, userEvent: 'delete.forward' })
  return true
}

function leaveTableOnEnter(view) {
  if (isSyntaxRevealed() || view.state.readOnly) return false
  const main = view.state.selection.main
  const table = main.empty ? findTableEdge(view.state, main.head) : null
  if (!table) return false
  const at = table.to === main.head ? table.to : table.from
  // After the table: a line under it. In front of it: a line above it. An
  // empty line keeps it apart from the table (see tableNeighbourTypingFilter).
  view.dispatch(table.to === main.head
    ? { changes: { from: at, insert: '\n\n' }, selection: { anchor: at + 2 }, userEvent: 'input', scrollIntoView: true }
    : { changes: { from: at, insert: '\n\n' }, selection: { anchor: at }, userEvent: 'input', scrollIntoView: true })
  return true
}

// An arrow key in the empty pair a formatting command just wrote: the pair
// is given up. (Its two halves are not drawn, so the arrow would otherwise
// only step from the middle of the pair to its edge, with nothing to see.)
function dropArmedPairOnArrow(view) {
  if (isSyntaxRevealed() || view.state.readOnly) return false
  const livePlugin = view.plugin(livePreviewPlugin)
  const pair = livePlugin ? livePlugin.emptyPair : null
  const main = view.state.selection.main
  if (!pair || !main.empty || main.head < pair.from || main.head > (pair.hideTo || pair.to)) return false
  if (view.state.sliceDoc(pair.from, pair.to) !== pair.text) return false
  view.dispatch({ changes: { from: pair.from, to: pair.to }, selection: { anchor: pair.from }, userEvent: 'delete' })
  return true
}

// Rich text, the arrow keys along a line: the two sides of markers that are
// not drawn are one place on the screen, and an arrow pressed there moved
// nothing. In the middle of a line they are now one stop, as in any rich
// text editor: at the end of a bold word the caret is in the bold (what is
// typed there is bold), in front of it the caret is outside. At the very end
// of a line the stop outside is kept: Arrow right there is the way out of the
// format when nothing follows it.
function hiddenMarkerStops(state, line) {
  const constructs = findInlineConstructs(state, line)
  const walk = (pos, from, to) => {
    for (let moved = true; moved;) {
      moved = false
      for (const construct of constructs) {
        if (construct[from] === pos && construct[to] !== pos) {
          pos = construct[to]
          moved = true
        }
      }
    }
    return pos
  }
  return {
    pastClosing: pos => walk(pos, 'closeFrom', 'to'),
    pastOpening: pos => walk(pos, 'from', 'openTo'),
    beforeClosing: pos => walk(pos, 'to', 'closeFrom'),
    beforeOpening: pos => walk(pos, 'openTo', 'from')
  }
}

// (raw places keep the editor's own arrows; inline code is not one of them
// here, its backticks are hidden like any other marker)
function arrowsLeftAlone(state, pos) {
  if (!isRawTypingContext(state, pos)) return false
  for (const side of [-1, 1]) {
    for (let node = syntaxTree(state).resolveInner(pos, side); node; node = node.parent) {
      if (node.name === 'FencedCode' || node.name === 'CodeBlock') return true
      if (node.name === 'InlineCode') return false
    }
  }
  return true
}

function arrowRightOverHiddenMarkers(view) {
  if (isSyntaxRevealed()) return false
  const { state } = view
  const main = state.selection.main
  if (!main.empty) return false
  const line = state.doc.lineAt(main.head)
  if (main.head === line.to || arrowsLeftAlone(state, main.head)) return false
  const stops = hiddenMarkerStops(state, line)
  let pos = stops.pastClosing(main.head)
  // (end of the line: the stop outside the format stays)
  if (pos > main.head && pos === line.to) return false
  pos = stops.pastOpening(pos)
  if (pos === main.head || pos === line.to) return false
  // The editor's own arrow then moves one character from there
  view.dispatch({ selection: { anchor: pos } })
  return false
}

function arrowLeftOverHiddenMarkers(view) {
  if (isSyntaxRevealed()) return false
  const { state } = view
  const main = state.selection.main
  if (!main.empty) return false
  const line = state.doc.lineAt(main.head)
  if (main.head === line.from || arrowsLeftAlone(state, main.head)) return false
  const stops = hiddenMarkerStops(state, line)
  // On the far side of markers already: same place as their near side
  const here = stops.beforeOpening(stops.beforeClosing(main.head))
  if (here < main.head) {
    if (here === line.from) {
      view.dispatch({ selection: { anchor: here }, scrollIntoView: true, userEvent: 'select' })
      return true
    }
    view.dispatch({ selection: { anchor: here } })
    return false
  }
  // One character to the left, then through the markers found there
  const before = line.from + findClusterBreak(line.text, main.head - line.from, false)
  const target = stops.beforeOpening(stops.beforeClosing(before))
  if (target === before) return false
  view.dispatch({ selection: { anchor: target }, scrollIntoView: true, userEvent: 'select' })
  return true
}

// Rich text, the arrow keys up and down: a line that begins with hidden
// syntax ("## ", "**", "> ", "[") has nothing to measure at its start, the
// markers being display: none. CodeMirror's vertical motion measures the
// start of the line it lands in (to step over a line's top padding), took
// the missing measure for padding and went on to the line beyond: Arrow up
// from an empty line under a heading jumped over the heading. The line under
// the caret is looked up here and, when the editor went past it, the caret
// is put in it at the same x.
// (the caret's own row is measured on a character that is drawn: hidden
// syntax at a line's end is text at a size of nothing, its rectangle sits on
// the baseline and the row above looked like the caret's own; a line with
// nothing drawn, a closing fence, is left to the editor)
function caretRowRect(view, pos, side) {
  const line = view.state.doc.lineAt(pos)
  const tall = rect => rect && rect.bottom - rect.top >= view.defaultLineHeight / 2
  const rect = view.coordsAtPos(pos, side)
  if (tall(rect)) return rect
  for (let near = pos - 1; near >= line.from; near--) {
    const before = view.coordsAtPos(near, 1)
    if (tall(before)) return { left: rect ? rect.left : before.left, top: before.top, bottom: before.bottom }
  }
  return null
}

// The line of text at a probe's height (y, on the screen), and the height to
// probe it at, or null. The margin above a block right under another
// (blockGapWrapper) is padding of an element around it, which the editor
// keeps as a space of its own at the top of the block's first line, making
// that line a composite block: a probe in that space is over no text and
// steps past it the way the caret goes. A line holding a block widget is
// left to the editor, as before.
function textLineAtProbe(view, y, forward, depth = 0) {
  const line = view.lineBlockAtHeight(y - view.documentTop)
  if (!Array.isArray(line.type)) return line.type === BlockType.Text ? { y, block: line } : null
  if (line.type.some(part => part.type !== BlockType.Text && part.widget)) return null
  const text = line.type.find(part => part.type === BlockType.Text)
  if (!text) return null
  if (y - view.documentTop >= text.top) return { y, block: text }
  const half = view.defaultLineHeight / 2
  if (forward) return { y: view.documentTop + text.top + Math.min(half, text.height / 2), block: text }
  return depth < 2 ? textLineAtProbe(view, view.documentTop + line.top - half, forward, depth + 1) : null
}

// The row of a line with nothing drawn (a bare block's opening fence) that
// opens a block under a margin of its own (blockGapWrapper): the editor's
// motion steps from the top of that margin and goes past the line above, so
// the line's text part stands for the row. Any other line with nothing drawn
// is left to the editor, as before.
function spacedLineRowRect(view, pos) {
  const line = view.lineBlockAt(pos)
  if (!Array.isArray(line.type) || line.type.some(part => part.type !== BlockType.Text && part.widget)) return null
  const text = line.type.find(part => part.type === BlockType.Text)
  if (!text) return null
  const caret = view.coordsAtPos(pos)
  const left = caret ? caret.left : view.contentDOM.getBoundingClientRect().left
  return { left, top: view.documentTop + text.top, bottom: view.documentTop + text.bottom }
}

function verticalTargetOverHiddenStart(view, range, forward) {
  const moved = view.moveVertically(range, forward)
  const start = caretRowRect(view, range.head, range.assoc || (forward ? 1 : -1)) || spacedLineRowRect(view, range.head)
  if (!start) return null
  const contentRect = view.contentDOM.getBoundingClientRect()
  const goal = moved.goalColumn != null ? moved.goalColumn : start.left - contentRect.left
  const half = view.defaultLineHeight / 2
  let probe = textLineAtProbe(view, forward ? start.bottom + half : start.top - half, forward)
  // (a line that follows a block with no empty line between them carries
  // the gap as its own top padding, cm-live-gap-top: going up, a probe that
  // lands there is still on the line it starts from, and the caret stayed
  // put; the probe goes on above that line)
  if (probe && !forward && probe.block.from <= range.head && range.head <= probe.block.to &&
      !(moved.head >= probe.block.from && moved.head <= probe.block.to)) {
    probe = textLineAtProbe(view, view.documentTop + probe.block.top - half, forward)
  }
  if (!probe) return null
  const { y, block } = probe
  if (y < contentRect.top || y > contentRect.bottom) return null
  if (moved.head >= block.from && moved.head <= block.to) return null
  // Only the case the editor gets wrong: an edge it could not measure, or
  // measured as a flat line on the baseline (a closing fence, hidden at a
  // size of nothing, is all its line holds: Firefox stepped over it)
  const edge = view.coordsAtPos(forward ? block.to : block.from, forward ? -1 : 1)
  if (edge && edge.bottom - edge.top >= view.defaultLineHeight / 2) return null
  const pos = view.posAtCoords({ x: contentRect.left + goal, y }, false)
  if (pos == null || pos < block.from || pos > block.to) return null
  return EditorSelection.cursor(pos, forward ? -1 : 1, undefined, goal)
}

function arrowVerticallyOverHiddenStarts(forward, extend) {
  return view => {
    if (isSyntaxRevealed()) return false
    const { selection } = view.state
    let fixed = false
    const ranges = selection.ranges.map(range => {
      if (!extend && !range.empty) return EditorSelection.cursor(forward ? range.to : range.from)
      const corrected = verticalTargetOverHiddenStart(view, range, forward)
      if (corrected) fixed = true
      const target = corrected || view.moveVertically(range, forward)
      return extend ? EditorSelection.range(range.anchor, target.head, target.goalColumn) : target
    })
    // The editor's own motion was right: its command runs
    if (!fixed) return false
    view.dispatch({ selection: EditorSelection.create(ranges, selection.mainIndex), scrollIntoView: true, userEvent: 'select' })
    return true
  }
}

// Backspace in the empty pair a formatting command just wrote takes the
// pair back
function deleteArmedPairOnBackspace(view) {
  if (isSyntaxRevealed() || view.state.readOnly) return false
  const livePlugin = view.plugin(livePreviewPlugin)
  const pair = livePlugin ? livePlugin.emptyPair : null
  const main = view.state.selection.main
  if (!pair || !main.empty || main.head < pair.from || main.head > (pair.hideTo || pair.to)) return false
  if (view.state.sliceDoc(pair.from, pair.to) !== pair.text) return false
  view.dispatch({ changes: { from: pair.from, to: pair.to }, selection: { anchor: pair.from }, userEvent: 'delete.backward' })
  return true
}

// The same two keys from the other side: Backspace at the start of the line
// under an aligned one, Delete at the end of the line above one. The line
// break they delete has a tag on its other side.
function joinIntoAlignedLineOnBackspace(view) {
  if (isSyntaxRevealed() || view.state.readOnly) return false
  const { state } = view
  const main = state.selection.main
  const line = state.doc.lineAt(main.head)
  if (!main.empty || main.head !== line.from || line.number === 1 || findAlignedLine(state, line.from)) return false
  const previous = findAlignedLine(state, line.from - 1)
  if (!previous) return false
  view.dispatch({
    changes: [
      { from: previous.innerTo, insert: line.text },
      { from: previous.line.to, to: line.to }
    ],
    selection: { anchor: previous.innerTo },
    userEvent: 'delete.backward',
    scrollIntoView: true
  })
  return true
}

function joinAlignedLineBelowOnDelete(view) {
  if (isSyntaxRevealed() || view.state.readOnly) return false
  const { state } = view
  const main = state.selection.main
  const line = state.doc.lineAt(main.head)
  if (!main.empty || main.head !== line.to || line.number === state.doc.lines || findAlignedLine(state, line.from)) return false
  const next = findAlignedLine(state, line.to + 1)
  if (!next) return false
  // An empty line simply goes; text takes the next line's text, unaligned
  const changes = line.length === 0
    ? { from: line.from, to: next.line.from }
    : { from: line.to, to: next.line.to, insert: state.sliceDoc(next.innerFrom, next.innerTo) }
  view.dispatch({ changes, selection: { anchor: line.to }, userEvent: 'delete.forward' })
  return true
}

// Backspace on the space that waits behind a bold word: once the last one is
// gone the caret is back inside the markers, where the word ends
function deletePendingSpaceOnBackspace(view) {
  if (isSyntaxRevealed() || view.state.readOnly) return false
  const livePlugin = view.plugin(livePreviewPlugin)
  const pending = livePlugin ? livePlugin.pendingSpace : null
  const main = view.state.selection.main
  if (!pending || !main.empty || main.head !== pending.to) return false
  if (view.state.sliceDoc(pending.from, pending.to) !== pending.marks + pending.spaces) return false
  const spaces = pending.spaces.slice(0, -1)
  view.dispatch({
    changes: { from: pending.to - 1, to: pending.to },
    selection: { anchor: spaces ? pending.to - 1 : pending.from },
    userEvent: 'delete.backward'
  })
  livePlugin.pendingSpace = spaces ? { from: pending.from, to: pending.to - 1, marks: pending.marks, spaces } : null
  return true
}

const SPACES_REGEX = /^[ \t\u00a0]+$/

// Rich text, Tab on a line of text: four spaces at the caret, as in a word
// processor (non-breaking ones in turn, or Markdown shows a single space). The
// editor's own Tab indents the line, and a line indented twice is read as a
// code block. In a list, in code and in a table Tab keeps its own meaning.
export function insertTabSpacesInText(view) {
  if (isSyntaxRevealed() || view.state.readOnly || !view.plugin(livePreviewPlugin)) return false
  const { state } = view
  const main = state.selection.main
  if (!main.empty) return false
  const line = state.doc.lineAt(main.head)
  if (opensListItem(state, line) || /^\s*\|/.test(line.text)) return false
  if (isRawTypingContext(state, main.head)) return false
  const insert = '\u00a0 \u00a0 '
  view.dispatch({ changes: { from: main.head, insert }, selection: { anchor: main.head + insert.length }, userEvent: 'input.type', scrollIntoView: true })
  return true
}

// Whether this editor shows the note drawn (Rich text or Live preview)
export function drawsLive(view) {
  return !!view.plugin(livePreviewPlugin)
}

export function swallowShiftTabInText(view) {
  if (isSyntaxRevealed() || view.state.readOnly || !view.plugin(livePreviewPlugin)) return false
  const line = view.state.doc.lineAt(view.state.selection.main.head)
  if (opensListItem(view.state, line) || /^\s*\|/.test(line.text) || isRawTypingContext(view.state, view.state.selection.main.head)) return false
  return true
}

// Where the text of a line starts, past the bullet, number, task box, "#" or
// ">" that rich text never shows
// --- #1877 Continuation lines of a list item (start) ---
// A line with no marker, right under a list item (no blank line between) and
// set in further than the item's marker, is more text of that item on a line
// of its own: the preview's parsers draw it there (_mdAppendListContinuation()
// of js/markdown-parser.js, markdownAppendListContinuation() of
// markdown_parser.php), and the editor lays it out on the item's text column.
// A line typed at the margin under an item ends the list for the preview, and
// with a lettered list the items after it were read as text (#1877): Backspace
// on an empty item now makes its line such a continuation, Shift+Enter opens
// one, Enter on one starts the next item.
const LIST_NODE_NAMES = ['BulletList', 'OrderedList', 'LetteredList']
const LIST_MARKER_START_REGEX = new RegExp('^([ \\t]*)(?:[-*+]|\\d{1,9}[.)]|' + LETTERED_MARKER_SOURCE + ')(?=[ \\t]|$)')
const EMPTY_LIST_ITEM_REGEX = new RegExp('^([ \\t]*)(?:[-*+]|\\d{1,9}[.)]|' + LETTERED_MARKER_SOURCE + ')[ \\t]*$')
const NOT_LIST_TEXT_NODES = ['FencedCode', 'CodeBlock', 'HTMLBlock', 'Table', 'CommentBlock']

function isListMarkerLine(state, line) {
  const marker = LIST_MARKER_START_REGEX.exec(line.text)
  return !!marker && syntaxTree(state).resolveInner(line.from + marker[1].length, 1).name === 'ListMark'
}

// How many lists hold the item's own list (0 for an item of a top-level list)
function listItemDepth(item) {
  let depth = 0
  for (let parent = item.parent && item.parent.parent; parent; parent = parent.parent) {
    if (LIST_NODE_NAMES.includes(parent.name)) depth++
  }
  return depth
}

// The whitespace a continuation line of the item starts with: up to the
// column of the item's text (after a task's box too). Null for an item the
// editor cannot continue that way (in a quote: its lines start with ">").
function listItemContinuationIndent(state, item) {
  const mark = item.getChild('ListMark')
  if (!mark) return null
  const markerLine = state.doc.lineAt(mark.from)
  const lead = markerLine.text.slice(0, mark.from - markerLine.from)
  if (/[^ \t]/.test(lead)) return null
  const prefix = LIST_ITEM_PREFIX_REGEX.exec(markerLine.text)
  // (past the marker, not past the box of a task: that far in, a line after an
  // empty one is code)
  const box = prefix ? /\[[ xX]\][ \t]+$/.exec(prefix[0]) : null
  const column = prefix ? prefix[0].length - (box ? box[0].length : 0) : mark.to - markerLine.from + 1
  return lead + ' '.repeat(Math.max(1, column - lead.length))
}

// The list item a line continues, or null: { item, depth, textFrom, blank,
// task }. A line of nothing but spaces right under an item (what Backspace on
// an empty item leaves) counts, so the caret on it already stands on the
// item's text column.
function listContinuation(state, line) {
  const indent = /^[ \t]*/.exec(line.text)[0].length
  if (!indent || line.number === 1 || isListMarkerLine(state, line)) return null
  const doc = state.doc
  // Every line up to the item's first line is set in: a line at the margin
  // ends the list for the preview. After a blank line the text is one more
  // paragraph of the item, when it starts on the item's text column.
  let found = false
  let textLine = null
  for (let n = line.number - 1, seen = 0; n >= 1 && seen < 200; n--, seen++) {
    const above = doc.line(n)
    if (!above.text.trim()) continue
    if (!textLine) textLine = above
    if (isListMarkerLine(state, above)) { found = true; break }
    if (!/^[ \t]/.test(above.text)) return null
  }
  if (!found) return null
  const tree = syntaxTree(state)
  for (let node = tree.resolveInner(line.from + indent, 1); node; node = node.parent) {
    if (NOT_LIST_TEXT_NODES.includes(node.name)) return null
  }
  const afterBlank = textLine.number < line.number - 1
  let item = null
  for (let node = tree.resolveInner(textLine.to, -1); node; node = node.parent) {
    if (NOT_LIST_TEXT_NODES.includes(node.name)) return null
    if (node.name === 'ListItem') { item = node; break }
  }
  // The innermost item set in less than the line: a line under a nested
  // item, set in no further than its marker, continues the item holding it
  while (item) {
    const mark = item.getChild('ListMark')
    if (mark && mark.from - doc.lineAt(mark.from).from < indent) break
    const parent = item.parent && item.parent.parent
    item = parent && parent.name === 'ListItem' ? parent : null
  }
  const column = item && listItemContinuationIndent(state, item)
  if (!item || column === null) return null
  if (afterBlank && (indent < column.length || indent >= column.length + 4)) return null
  return {
    item,
    depth: listItemDepth(item),
    textFrom: line.from + indent,
    blank: indent === line.text.length,
    task: !!item.getChild('Task')
  }
}

// The list item a line opens or continues, with where its text starts
function listItemAtLine(state, line) {
  const continuation = listContinuation(state, line)
  if (continuation) return { item: continuation.item, textFrom: continuation.textFrom, continuation }
  const marker = LIST_MARKER_START_REGEX.exec(line.text)
  if (!marker) return null
  const mark = syntaxTree(state).resolveInner(line.from + marker[1].length, 1)
  if (mark.name !== 'ListMark' || !mark.parent || mark.parent.name !== 'ListItem') return null
  const prefix = LIST_ITEM_PREFIX_REGEX.exec(line.text)
  return { item: mark.parent, textFrom: prefix ? line.from + prefix[0].length : line.to, continuation: null }
}

// Backspace at the start of a list item, as Trilium and other rich text
// editors do: the item becomes a line of more text of the item above it, on
// its text column, and the next press joins it to the line above. The list
// stays whole, where the text used to land at the margin, glued under the
// list, which cut it in two (#1877 for an empty item, #1903 for the others).
// With nothing above to continue (the first item of a list, an empty line
// above), the marker goes and the text is a paragraph. A paragraph an empty
// line under a list joins its last item the same way. In Live preview the
// marker is text under the caret, erased one character at a time: only an
// empty item answers.
function itemStartingAt(state, line, pos) {
  const prefix = LIST_ITEM_PREFIX_REGEX.exec(line.text)
  if (!prefix || pos !== line.from + prefix[0].length) return null
  const mark = syntaxTree(state).resolveInner(line.from + prefix[1].length, 1)
  if (mark.name !== 'ListMark' || mark.from !== line.from + prefix[1].length || !mark.parent || mark.parent.name !== 'ListItem') return null
  // ("- [ ]" with nothing after the box is no task, its "[ ]" is text)
  if (/\[[ xX]\][ \t]*$/.test(prefix[0]) && !mark.parent.getChild('Task')) return null
  return { item: mark.parent, markFrom: mark.from }
}

// The item the line above is in, that a line under it can continue: the
// innermost one set in no further than `column`
function itemToContinue(state, lineNumber, column) {
  if (lineNumber < 2) return null
  const above = state.doc.line(lineNumber - 1)
  if (!above.text.trim()) return null
  const at = listItemAtLine(state, above)
  let item = at ? at.item : null
  while (item) {
    const mark = item.getChild('ListMark')
    if (mark && mark.from - state.doc.lineAt(mark.from).from <= column) return item
    const parent = item.parent && item.parent.parent
    item = parent && parent.name === 'ListItem' ? parent : null
  }
  return null
}

function backspaceInListItem(view) {
  const { state } = view
  if (state.readOnly) return false
  const main = state.selection.main
  if (!main.empty) return false
  const line = state.doc.lineAt(main.head)
  const dispatch = (changes, anchor) => {
    view.dispatch({ changes, selection: { anchor }, userEvent: 'delete.backward', scrollIntoView: true })
    return true
  }
  const continuation = listContinuation(state, line)
  if (continuation) {
    if (main.head > continuation.textFrom) return false
    const above = state.doc.line(line.number - 1)
    // (joined to an item with nothing after its marker, "-text" is no item)
    const space = EMPTY_LIST_ITEM_REGEX.test(above.text) && !/[ \t]$/.test(above.text) ? ' ' : ''
    return dispatch({ from: above.to, to: continuation.textFrom, insert: space }, above.to + space.length)
  }

  const empty = EMPTY_LIST_ITEM_REGEX.exec(line.text)
  let start = null
  if (empty && main.head === line.to) {
    const mark = syntaxTree(state).resolveInner(line.from + empty[1].length, 1)
    if (mark.name === 'ListMark' && mark.parent && mark.parent.name === 'ListItem') start = { item: mark.parent, markFrom: mark.from }
  } else if (!isSyntaxRevealed()) {
    start = itemStartingAt(state, line, main.head)
  }
  if (start) {
    if (/[^ \t]/.test(line.text.slice(0, start.markFrom - line.from))) return false
    const target = itemToContinue(state, line.number, start.markFrom - line.from)
    const indent = target ? listItemContinuationIndent(state, target) : null
    if (indent === null && isSyntaxRevealed()) return false
    const insert = indent === null ? '' : indent
    const changes = [{ from: line.from, to: main.head, insert }]
    // (no item above to hold what was nested in this one, or one holding this
    // one itself: what was nested a level further takes its place)
    const info = listItemOfNode(state, start.item)
    if (info && (indent === null || target.getChild('ListMark').from - state.doc.lineAt(target.from).from < start.markFrom - line.from)) {
      changes.push(...liftNestedLines(state, info, indent === null))
    }
    return dispatch(changes, line.from + insert.length)
  }

  // A paragraph under a list, one empty line in between
  if (isSyntaxRevealed() || main.head !== line.from || line.number < 3 || !isSeparatorLine(state, line.number - 1)) return false
  if (topBlockName(state, line) !== 'Paragraph' || !/^\S/.test(line.text)) return false
  const blank = state.doc.line(line.number - 1)
  const target = itemToContinue(state, line.number - 1, 0)
  const indent = target ? listItemContinuationIndent(state, target) : null
  if (indent === null) return false
  return dispatch({ from: blank.from, to: line.from, insert: indent }, blank.from + indent.length)
}

// Enter on a continuation line starts the next item, as Enter at the end of
// the item's first line does; on a continuation line still empty, the line
// itself becomes that item
function newItemFromContinuationOnEnter(view) {
  const { state } = view
  if (state.readOnly) return false
  const main = state.selection.main
  if (!main.empty) return false
  const line = state.doc.lineAt(main.head)
  const continuation = listContinuation(state, line)
  if (!continuation || main.head < continuation.textFrom) return false
  const mark = continuation.item.getChild('ListMark')
  const info = mark && listItemOfLine(state, state.doc.lineAt(mark.from))
  if (!info) return false
  const value = info.value + 1
  const marker = info.type === 'bullet' ? info.markerText
    : info.type === 'number' ? String(value) + info.delim
      : formatListMarker(info.type, value, info.delim, info.prefix)
  const spacing = /[ \t]*$/.exec(state.doc.sliceString(info.markTo, info.textFrom))[0] || ' '
  const prefix = info.indent + marker + spacing + (continuation.task ? '[ ] ' : '')
  const changes = []
  let caret
  if (continuation.blank) {
    changes.push({ from: line.from, to: line.to, insert: prefix })
    caret = line.from + prefix.length
  } else {
    let from = main.head
    while (from > continuation.textFrom && /[ \t]/.test(state.sliceDoc(from - 1, from))) from--
    let to = main.head
    while (to < line.to && /[ \t]/.test(state.sliceDoc(to, to + 1))) to++
    changes.push({ from, to, insert: state.lineBreak + prefix })
    caret = from + 1 + prefix.length
  }
  // (the numbers of the items below follow, ./list-numbers.js)
  view.dispatch({ changes, selection: { anchor: caret }, userEvent: 'input', scrollIntoView: true })
  return true
}

// Shift+Enter in a list item: a new line of the same item, on its text
// column, as Shift+Enter in a bulleted paragraph of a word processor
// Enter with text of one or several items selected: it goes, and what follows
// starts the next item. The editor's own Enter only broke the line there,
// leaving a line with no marker in the list.
function splitItemOverSelection(view) {
  const { state } = view
  if (isSyntaxRevealed() || state.readOnly || state.selection.ranges.length > 1) return false
  const main = state.selection.main
  if (main.empty) return false
  const line = state.doc.lineAt(main.from)
  const item = listItemOfLine(state, line)
  const start = item ? lineTextStart(state, line) : 0
  if (!item || main.to <= start) return false
  const spacing = /[ \t]*$/.exec(state.doc.sliceString(item.markTo, item.textFrom))[0] || ' '
  const marker = item.type === 'bullet' ? item.markerText
    : item.type === 'number' ? item.value + 1 + item.delim
      : formatListMarker(item.type, item.value + 1, item.delim, item.prefix)
  const insert = state.lineBreak + item.quote + item.indent + marker + spacing + (item.node.getChild('Task') ? '[ ] ' : '')
  const from = Math.max(main.from, start)
  view.dispatch({
    changes: { from, to: main.to, insert },
    selection: { anchor: from + insert.length },
    userEvent: 'input.type',
    scrollIntoView: true
  })
  return true
}

function lineBreakInListItem(view) {
  const { state } = view
  if (state.readOnly) return false
  const main = state.selection.main
  const line = state.doc.lineAt(main.from)
  // In a quote: the next line stays in it, on the text column of the item
  const quoted = quotePrefix(line.text)
  const quotedItem = quoted ? listItemOfLine(state, line) : null
  if (quotedItem && main.from >= quotedItem.textFrom) {
    const insert = state.lineBreak + quoted + ' '.repeat(quotedItem.textFrom - line.from - quoted.length)
    view.dispatch({
      changes: { from: main.from, to: main.to, insert },
      selection: { anchor: main.from + insert.length },
      userEvent: 'input',
      scrollIntoView: true
    })
    return true
  }
  const at = listItemAtLine(state, line)
  if (!at || (main.from < at.textFrom && isSyntaxRevealed())) return false
  // (between the marker and the text, one space too many)
  const from = Math.max(main.from, at.textFrom)
  const indent = listItemContinuationIndent(state, at.item)
  if (indent === null) return false
  let to = Math.max(main.to, from)
  const lineEnd = state.doc.lineAt(to).to
  while (to < lineEnd && /[ \t]/.test(state.sliceDoc(to, to + 1))) to++
  const insert = state.lineBreak + indent
  view.dispatch({
    changes: { from, to, insert },
    selection: { anchor: from + insert.length },
    userEvent: 'input',
    scrollIntoView: true
  })
  return true
}
// --- #1877 Continuation lines of a list item (end) ---

function lineTextStart(state, line) {
  const item = LIST_ITEM_PREFIX_REGEX.exec(line.text)
  if (item && syntaxTree(state).resolveInner(line.from + item[1].length, 1).name === 'ListMark') return line.from + item[0].length
  const block = /^ {0,3}(?:#{1,6}[ \t]+|(?:>[ \t]?)+)/.exec(line.text)
  if (block) {
    const name = syntaxTree(state).resolveInner(line.from + /^ */.exec(line.text)[0].length, 1).name
    if (name === 'QuoteMark') {
      const item = listItemOfLine(state, line)
      if (item) {
        const quoted = quotePrefix(line.text)
        const prefix = LIST_ITEM_PREFIX_REGEX.exec(line.text.slice(quoted.length))
        return prefix ? line.from + quoted.length + prefix[0].length : line.to
      }
    }
    if (name === 'HeaderMark' || name === 'QuoteMark') return line.from + block[0].length
  }
  // (the spaces a continuation line of a list item starts with, #1877)
  if (/^[ \t]/.test(line.text)) {
    const continuation = listContinuation(state, line)
    if (continuation) return continuation.textFrom
  }
  return line.from
}

// Home goes to the start of the text, not in front of a marker that is not
// drawn (where Backspace would glue the line to the one above, marker and all)
function homeToTextStart(view, extend) {
  if (isSyntaxRevealed()) return false
  const { state } = view
  const main = state.selection.main
  const line = state.doc.lineAt(main.head)
  const start = lineTextStart(state, line)
  // (only where the editor's own Home would end up in front of the marker:
  // on a wrapped line it goes to the start of the row the caret is on)
  if (start === line.from || main.head <= start || view.moveToLineBoundary(main, false).head >= start) return false
  view.dispatch({ selection: extend ? EditorSelection.range(main.anchor, start) : EditorSelection.cursor(start), scrollIntoView: true, userEvent: 'select' })
  return true
}

// Backspace with the caret in front of such a marker acts on the item, as if
// the caret stood at the start of its text
function backspaceBeforeHiddenMarker(view) {
  if (isSyntaxRevealed() || view.state.readOnly) return false
  const { state } = view
  const main = state.selection.main
  if (!main.empty) return false
  const line = state.doc.lineAt(main.head)
  const start = lineTextStart(state, line)
  if (start === line.from || main.head >= start) return false
  view.dispatch({ selection: { anchor: start } })
  return false
}

const richTextKeymap = Prec.highest(keymap.of([
  { key: 'Enter', run: readSyntaxFirst },
  { key: 'Shift-Enter', run: readSyntaxFirst },
  { key: 'Backspace', run: readSyntaxFirst },
  { key: 'Delete', run: readSyntaxFirst },
  { key: 'Tab', run: readSyntaxFirst, shift: readSyntaxFirst },
  { key: 'Tab', run: insertTabSpacesInText, shift: swallowShiftTabInText },
  { key: 'Home', run: view => homeToTextStart(view, false), shift: view => homeToTextStart(view, true) },
  { key: 'Backspace', run: deleteEmptyLine(false) },
  { key: 'Delete', run: deleteEmptyLine(true) },
  { key: 'Backspace', run: backspaceBeforeHiddenMarker },
  { key: 'Backspace', run: backspaceInListItem },
  { key: 'Enter', run: splitItemOverSelection },
  { key: 'Shift-Enter', run: lineBreakInListItem },
  { key: 'Backspace', run: guardTableOnBackspace },
  { key: 'Delete', run: guardTableOnDelete },
  { key: 'Enter', run: leaveTableOnEnter },
  { key: 'Backspace', run: deleteSelectionSafely },
  { key: 'Delete', run: deleteSelectionSafely },
  { key: 'Backspace', run: deleteArmedPairOnBackspace },
  { key: 'ArrowLeft', run: dropArmedPairOnArrow },
  { key: 'ArrowRight', run: dropArmedPairOnArrow },
  { key: 'ArrowLeft', run: arrowLeftOverHiddenMarkers },
  { key: 'ArrowRight', run: arrowRightOverHiddenMarkers },
  { key: 'ArrowUp', run: stepOverTableGap(false) },
  { key: 'ArrowDown', run: stepOverTableGap(true) },
  { key: 'ArrowUp', run: stepOverSeparator(false) },
  { key: 'ArrowDown', run: stepOverSeparator(true) },
  { key: 'ArrowUp', run: arrowVerticallyOverHiddenStarts(false, false), shift: arrowVerticallyOverHiddenStarts(false, true) },
  { key: 'ArrowDown', run: arrowVerticallyOverHiddenStarts(true, false), shift: arrowVerticallyOverHiddenStarts(true, true) },
  { key: 'Backspace', run: deletePendingSpaceOnBackspace },
  { key: 'Mod-Backspace', run: view => deleteWordSafely(view, false) },
  { key: 'Mod-Delete', run: view => deleteWordSafely(view, true) },
  { key: 'Enter', run: dropSpacesAfterCaretOnEnter },
  { key: 'Enter', run: openLineAboveHeadingOnEnter },
  { key: 'Enter', run: splitInlineFormatsOnEnter },
  { key: 'Enter', run: splitAlignedLineOnEnter },
  { key: 'Backspace', run: unalignLineOnBackspace },
  { key: 'Delete', run: joinAlignedLineOnDelete },
  { key: 'Backspace', run: joinIntoAlignedLineOnBackspace },
  { key: 'Delete', run: joinAlignedLineBelowOnDelete },
  { key: 'Backspace', run: view => deleteAcrossHiddenMarkers(view, false) },
  { key: 'Delete', run: view => deleteAcrossHiddenMarkers(view, true) },
  { key: 'Delete', run: joinNextLineOnDelete },
  { key: 'Enter', run: leaveEmptyItemOnEnter },
  { key: 'Enter', run: leaveMarksOnEnter },
  { key: 'Enter', run: leaveCodeBlockOnEnter },
  { key: 'Enter', run: newItemFromContinuationOnEnter },
  { key: 'ArrowDown', run: leaveCodeBlockOnArrowDown },
  { key: 'ArrowDown', run: leaveQuoteOnArrowDown }
]))

// The caret can sit in front of a line's hidden marker ("## " of a heading
// just inserted on an empty line, "> " of a quote): the browser cannot tell
// the two sides of text that is not drawn apart. Nobody means to type in
// front of a marker they cannot see: the text goes after it.
function pastHiddenLineMarker(state, pos) {
  const marker = syntaxTree(state).resolveInner(pos, 1)
  if ((marker.name === 'HeaderMark' || marker.name === 'QuoteMark') && marker.from === pos) {
    const lineEnd = state.doc.lineAt(pos).to
    pos = marker.to
    while (pos < lineEnd && state.doc.sliceString(pos, pos + 1) === ' ') pos++
  }
  // Same in front of, or inside, the marker of a list item (bullet, number,
  // task box): the text belongs to the item
  const itemLine = state.doc.lineAt(pos)
  const itemMarker = LIST_ITEM_PREFIX_REGEX.exec(itemLine.text)
  if (itemMarker && pos < itemLine.from + itemMarker[0].length &&
      syntaxTree(state).resolveInner(itemLine.from + itemMarker[1].length, 1).name === 'ListMark') {
    pos = itemLine.from + itemMarker[0].length
  }
  // In front of the spaces of a continuation line of a list item: the text
  // would leave the item for the margin (#1877)
  if (/^[ \t]/.test(itemLine.text)) {
    const continuation = listContinuation(state, itemLine)
    if (continuation && pos < continuation.textFrom) pos = continuation.textFrom
  }
  return pos
}

// Rich text, "- ", "* ", "+ " or "1. " typed at the start of a line starts a
// list, as in other rich text editors (#1903). It is the one exception to
// literal typing: the marker went in as text ("\\-"), and the space typed after
// it makes it one. Two steps for the history, so that Ctrl+Z right after gives
// back what was typed. "1." only: "2026. " or "12. " is how a sentence starts.
const TYPED_LIST_MARKER_REGEX = /^[ \t]{0,3}(?:\\[-*+]|1\\\.)$/

function startListAsTyped(view, pos) {
  const { state } = view
  const line = state.doc.lineAt(pos)
  const typed = line.text.slice(0, pos - line.from)
  if (!TYPED_LIST_MARKER_REGEX.test(typed) || topBlockName(state, line) !== 'Paragraph') return false
  view.dispatch({ changes: { from: pos, insert: ' ' }, selection: { anchor: pos + 1 }, userEvent: 'input.type', scrollIntoView: true })

  // The new item is a block of its own: an empty line keeps it from the text
  // above and below, except from a list it carries on
  const doc = view.state.doc
  const now = doc.lineAt(pos)
  const above = now.number > 1 ? doc.line(now.number - 1) : null
  const below = now.number < doc.lines ? doc.line(now.number + 1) : null
  const marker = (above && above.text.trim() && !listItemAtLine(state, above) ? '\n' : '') + (/1/.test(typed) ? '1. ' : '- ')
  const changes = [{ from: now.from, to: pos + 1, insert: marker }]
  if (below && below.text.trim() && !LIST_MARKER_START_REGEX.test(below.text)) changes.push({ from: now.to, insert: '\n' })
  view.dispatch({
    changes,
    selection: { anchor: now.from + marker.length },
    annotations: isolateHistory.of('full'),
    userEvent: 'input',
    scrollIntoView: true
  })
  return true
}

const literalTypingInput = Prec.highest(EditorView.inputHandler.of((view, from, to, text) => {
  if (isSyntaxRevealed() || view.state.readOnly || !text) return false
  // Once the place or the document has been changed here, the insertion is
  // made here too
  let redirected = false

  // Typed with the caret against a drawn table: the text is not a cell of
  // its last row, it goes on a line of its own
  if (from === to) {
    const table = findTableEdge(view.state, from)
    if (table) {
      const after = table.to === from
      const insert = after ? '\n' + text : text + '\n'
      view.dispatch({
        changes: { from, insert },
        selection: { anchor: after ? from + insert.length : from + text.length },
        userEvent: 'input.type',
        scrollIntoView: true
      })
      return true
    }
  }

  // Typed over a selection that covers only part of a bold word (or a link, a
  // colour...): its hidden markers stay, see safeDeletionRanges()
  if (from < to && text.length <= 2) {
    const ranges = safeDeletionRanges(view.state, from, to, false)
    if (ranges && ranges.length && !(ranges.length === 1 && ranges[0].from === from && ranges[0].to === to)) {
      view.dispatch({ changes: ranges, selection: { anchor: ranges[0].from }, userEvent: 'delete.selection' })
      from = to = ranges[0].from
      redirected = true
    }
  }

  // Typed over a selection that starts on hidden syntax (a whole quote line,
  // "> " included): the browser replaces what it draws and leaves the hidden
  // marker in the line, so the marker comes back here in front of the typed
  // character. It is not typed text, and must not be escaped as if it were.
  if (from < to && text.length > 1) {
    const replaced = view.state.sliceDoc(from, to)
    let kept = 0
    while (kept < text.length - 1 && kept < replaced.length && text.charAt(kept) === replaced.charAt(kept)) kept++
    from += kept
    text = text.slice(kept)
  }

  // On a fence line of a code block (the badge's line, or the empty line that
  // closes the block) nothing typed may land in the fence itself: it goes to
  // the code, as a first or as a new last line
  if (from === to) {
    const fence = findClosedFence(view.state, from)
    const fenceLine = fence ? view.state.doc.lineAt(from).number : 0
    if (fence && (fenceLine === fence.first.number || fenceLine === fence.last.number)) {
      const at = fenceLine === fence.first.number ? fence.first.to + 1 : fence.last.from
      const empty = fence.last.number === fence.first.number + 1
      const insert = fenceLine === fence.first.number && !empty ? text : text + '\n'
      view.dispatch({
        changes: { from: at, insert },
        selection: { anchor: at + text.length },
        userEvent: 'input.type',
        scrollIntoView: true
      })
      return true
    }
  }

  if (from === to) {
    const past = pastHiddenLineMarker(view.state, from)
    if (past !== from) {
      from = to = past
      redirected = true
    }
  }

  const livePlugin = view.plugin(livePreviewPlugin)
  const pair = livePlugin ? livePlugin.emptyPair : null

  // The first character typed into a format that was waiting for it
  // (armPendingFormat): the two go into the note together
  const waiting = livePlugin ? livePlugin.pendingFormat : null
  if (waiting && from === to && view.state.selection.main.empty && view.state.selection.main.head === waiting.pos &&
      Array.from(text).length === 1 && !/\s/.test(text)) {
    const typedText = (needsEscape(text, view.state.doc.lineAt(waiting.pos).text.slice(0, waiting.pos - view.state.doc.lineAt(waiting.pos).from)) ? '\\' : '') + text
    const insert = waiting.prefix + typedText + waiting.suffix
    livePlugin.pendingFormat = null
    view.dispatch({
      changes: { from: waiting.pos, insert },
      selection: { anchor: waiting.pos + waiting.prefix.length + typedText.length },
      userEvent: 'input.type',
      scrollIntoView: true
    })
    return true
  }

  // The caret was put on the far side of hidden markers ("Back to normal
  // text" moves it past the closing ** of a bold word) and the browser, which
  // cannot tell the two sides of text it does not draw apart, typed on the
  // near side. The editor's own caret is the one that counts.
  const caret = view.state.selection.main
  if (!redirected && from === to && caret.empty && caret.head !== from && !(pair && from >= pair.from && from <= (pair.hideTo || pair.to))) {
    // (only syntax that is never shown lies between the two)
    const low = Math.min(from, caret.head)
    const high = Math.max(from, caret.head)
    let covered = low
    if (livePlugin && view.state.doc.lineAt(low).number === view.state.doc.lineAt(high).number) {
      livePlugin.atomic.between(low, high, (hiddenFrom, hiddenTo) => {
        if (hiddenFrom <= covered && hiddenTo > covered) covered = hiddenTo
      })
    }
    if (covered >= high) {
      // (a caret put at the start of a heading or quote line from outside,
      // a restored place: Chromium reports the text past the hidden marker,
      // where it belongs, and the caret is in front of it)
      from = to = pastHiddenLineMarker(view.state, caret.head)
      redirected = true
    }
  }

  // A space at the edge of a bold word (see findClosingMarksEnd) is written
  // outside the markers, where the note shows it just the same. Typed at the
  // end, it is remembered: the word typed next takes the space back in with
  // it, so that a sentence typed in bold stays one stretch of bold.
  if (from === to && livePlugin) {
    const { state } = view
    const pending = livePlugin.pendingSpace
    const held = pending && from === pending.to &&
      state.sliceDoc(pending.from, pending.to) === pending.marks + pending.spaces ? pending : null

    if (SPACES_REGEX.test(text)) {
      let at = -1
      let anchor = -1
      let next = null
      if (held) {
        at = from
        anchor = from + text.length
        next = { from: held.from, to: anchor, marks: held.marks, spaces: held.spaces + text }
      } else if (pair && pair.nested && from >= pair.from && from <= pair.hideTo) {
        // An italic asked for at the end of a bold word, then a space: the
        // pair has no room in front of it, it goes, and the space is written
        // after the bold
        view.dispatch({
          changes: [{ from: pair.from, to: pair.to }, { from: pair.hideTo, insert: text }],
          selection: { anchor: pair.hideTo - (pair.to - pair.from) + text.length },
          userEvent: 'input.type',
          scrollIntoView: true
        })
        return true
      } else if (pair && '*_~='.indexOf(pair.marker) !== -1 && from >= pair.from && from <= pair.to) {
        // Nothing typed in the pair yet: the space goes in front of it
        at = pair.from
        anchor = pair.pos + text.length
      } else if (!isRawTypingContext(state, from)) {
        const end = findClosingMarksEnd(state, from)
        const start = end > from ? from : findOpeningMarksStart(state, from)
        if (end > from && /\S/.test(state.sliceDoc(from - 1, from))) {
          at = end
          anchor = end + text.length
          next = { from, to: anchor, marks: state.sliceDoc(from, end), spaces: text }
        } else if (start < from && /\S/.test(state.sliceDoc(from, from + 1))) {
          at = start
          anchor = from + text.length
        }
      }
      if (at !== -1) {
        view.dispatch({
          changes: { from: at, insert: text },
          selection: { anchor },
          userEvent: 'input.type',
          scrollIntoView: true
        })
        livePlugin.pendingSpace = next
        return true
      }
    } else if (held && !/^\s/.test(text)) {
      const inside = held.from + held.spaces.length
      view.dispatch({
        changes: { from: held.from, to: held.to, insert: held.spaces + held.marks },
        selection: { anchor: inside },
        userEvent: 'input.type'
      })
      from = to = inside
      redirected = true
    }
  }

  // Same for the empty pair of markers a formatting command just wrote: the
  // text goes in its middle, wherever in the pair the caret was reported
  if (pair && from === to && from >= pair.from && from <= (pair.hideTo || pair.to) && from !== pair.pos) {
    from = to = pair.pos
    redirected = true
  }

  if (isRawTypingContext(view.state, from)) return false

  if (text === ' ' && from === to && startListAsTyped(view, from)) return true

  const line = view.state.doc.lineAt(from)
  let before = line.text.slice(0, from - line.from)
  let insert = ''
  let escaped = false
  // An item with nothing after its marker ("-", from a file or another
  // editor): the space goes with the text, "-text" is no item
  if (from === to && from === line.to && !/^\s/.test(text) && !/\s$/.test(line.text) &&
      EMPTY_LIST_ITEM_REGEX.test(line.text) && isListMarkerLine(view.state, line)) {
    insert = ' '
    before += ' '
    redirected = true
  }
  // One character at a time is typing. A longer text comes from the page
  // (a menu writing a link through the DOM), from a paste or from dictation:
  // like pasted text it keeps its Markdown.
  const typed = Array.from(text).length === 1
  for (const character of text) {
    if (character === '\n') {
      before = ''
    } else if (typed && needsEscape(character, before)) {
      insert += '\\'
      escaped = true
    }
    insert += character
    if (character !== '\n') before += character
  }

  // The editor's own pairing of * _ ~ ` would turn one typed marker into an
  // empty pair of them, and its HTML support closes a tag on ">": these go
  // in as typed, past the other input handlers
  if (!escaped && !redirected && !/[*_~`>]/.test(text)) return false

  view.dispatch({
    changes: { from, to, insert },
    selection: { anchor: from + insert.length },
    userEvent: 'input.type',
    scrollIntoView: true
  })
  return true
}))

function findTaskMarkerAt(state, pos) {
  for (let node = syntaxTree(state).resolveInner(pos, 1); node; node = node.parent) {
    if (node.name === 'TaskMarker') return node
    if (node.name === 'Task') return node.getChild('TaskMarker')
  }
  return null
}

const livePreviewPlugin = ViewPlugin.fromClass(class {
  constructor(view) {
    this.view = view
    this.pointerDown = false
    this.stale = false
    this.emptyPair = null
    this.pendingSpace = null
    this.pendingFormat = null
    noteReferenceViews.add(view)
    this.rebuild(view)
    // (once the editor sits in its note: the choices are kept per note)
    setTimeout(() => {
      try {
        restoreCodeChoices(this.view)
      } catch (error) {
        // (the editor was closed in the meantime)
      }
    }, 0)

    // Markers stay as they are while a pointer selection is being dragged:
    // revealing them mid-drag would move the text under the pointer. They
    // also wait a moment after the button is released, or the second click of
    // a double-click would land on text the first one had just pushed aside.
    this.refreshTimer = null
    this.onPointerUp = () => {
      if (!this.pointerDown) return
      clearTimeout(this.refreshTimer)
      this.refreshTimer = setTimeout(() => {
        this.pointerDown = false
        if (this.stale) {
          this.stale = false
          this.view.dispatch({ effects: refreshLivePreviewEffect.of(null) })
        }
      }, POINTER_SETTLE_DELAY)
    }
    document.addEventListener('mouseup', this.onPointerUp, true)
    document.addEventListener('dragend', this.onPointerUp, true)
  }

  update(update) {
    // A format waiting for its first character (armPendingFormat) is given
    // up as soon as the caret moves or the note changes
    if (this.pendingFormat && (update.docChanged || (update.selectionSet && update.state.selection.main.head !== this.pendingFormat.pos))) {
      this.pendingFormat = null
    }

    // The space typed after a bold word only waits for the word that follows
    // it while the caret stays behind it (literalTypingInput)
    if (this.pendingSpace && (update.docChanged || update.selectionSet) &&
        update.state.selection.main.head !== this.pendingSpace.to) {
      this.pendingSpace = null
    }

    // A deletion left a space against the inside of closing markers: it goes
    // after them, and waits there for the next word like a space just typed
    if (update.docChanged && !isSyntaxRevealed() && !update.state.readOnly && findStrandedSpace(update.state)) {
      setTimeout(() => {
        const stranded = findStrandedSpace(this.view.state)
        if (!stranded || isSyntaxRevealed()) return
        moveStrandedSpaceOut(this.view, stranded)
        if (!stranded.leading) {
          this.pendingSpace = { from: stranded.from, to: stranded.to, marks: stranded.marks, spaces: stranded.spaces }
        }
      }, 0)
    }

    // An empty pair counts from the change that wrote it, not when the caret
    // merely walks into four stars that were already in the note (a rule)
    if (update.docChanged) {
      this.emptyPair = isSyntaxRevealed() ? null : findUntypedPair(update.state)
      this.changedAt = Date.now()
    } else if (!this.emptyPair && update.selectionSet && Date.now() - (this.changedAt || 0) < 400 && !isSyntaxRevealed()) {
      // The toolbar and the menus write the pair, then place the caret in it
      // in a second step
      this.emptyPair = findUntypedPair(update.state)
    }

    // The caret left an empty pair of markers without typing in it: the pair
    // goes, or it would stay in the note as a rule, a fence or stray stars
    if (this.emptyPair && update.selectionSet && !update.docChanged) {
      const pair = this.emptyPair
      const main = update.state.selection.main
      // (anywhere in the pair: the browser cannot hold a caret between two
      // stretches of text that are not drawn, and reports its start instead)
      if (!(main.empty && main.head >= pair.from && main.head <= (pair.hideTo || pair.to))) {
        this.emptyPair = null
        setTimeout(() => {
          const state = this.view.state
          if (pair.to > state.doc.length || state.sliceDoc(pair.from, pair.to) !== pair.text) return
          this.view.dispatch({ changes: { from: pair.from, to: pair.to }, userEvent: 'delete' })
        }, 0)
      }
    }

    // Same when the editor itself is left (the title, another note): the
    // caret never moves then. A menu that takes the focus for a moment and
    // gives it back keeps its pair.
    if (this.emptyPair && update.focusChanged && !update.view.hasFocus) {
      const pair = this.emptyPair
      setTimeout(() => {
        const state = this.view.state
        if (this.view.hasFocus || this.emptyPair !== pair || state.readOnly) return
        if (pair.to > state.doc.length || state.sliceDoc(pair.from, pair.to) !== pair.text) return
        this.emptyPair = null
        this.view.dispatch({ changes: { from: pair.from, to: pair.to }, userEvent: 'delete' })
      }, 300)
    }

    const treeChanged = syntaxTree(update.startState) !== syntaxTree(update.state)
    const refreshed = update.transactions.some(transaction =>
      transaction.effects.some(effect => effect.is(refreshLivePreviewEffect) || effect.is(setCodeLineNumbersEffect)
        || effect.is(setCodeCollapsedEffect) || effect.is(setCodeWrapEffect) || effect.is(setToggleOpenEffect))
    )

    if (update.docChanged || update.viewportChanged || treeChanged || refreshed) {
      this.rebuild(update.view)
      this.stale = false
      return
    }

    if (update.selectionSet || update.focusChanged) {
      if (this.pointerDown) {
        this.stale = true
        return
      }
      this.rebuild(update.view)
    }
  }

  rebuild(view) {
    const built = buildLivePreviewDecorations(view, this.emptyPair, this.pendingFormat)
    this.decorations = built.decorations
    this.atomic = built.atomic
    this.codeBlocks = built.codeBlocks
  }

  destroy() {
    noteReferenceViews.delete(this.view)
    clearTimeout(this.refreshTimer)
    document.removeEventListener('mouseup', this.onPointerUp, true)
    document.removeEventListener('dragend', this.onPointerUp, true)
  }
}, {
  decorations: plugin => plugin.decorations,
  eventHandlers: {
    mousedown(event, view) {
      const target = event.target && event.target.nodeType === 1 ? event.target : event.target && event.target.parentElement
      if (!target) return false

      // A right click on a picture or a diagram opens its menu
      // (js/note-image-menu.js). Left to itself the browser would also put the
      // caret there, the source would come back in place of the picture, and
      // the menu would be acting on an element that is gone.
      if (event.button === 2 && target.closest('.cm-live-image-wrap, .markdown-excalidraw-render')) {
        event.preventDefault()
        return true
      }
      if (event.button !== 0) return false

      // The Enlarge button of a diagram opens the viewer on click
      // (js/mermaid-zoom.js); a caret placed here would bring the source back
      // and take the button away before the click arrives
      if (target.closest('.mermaid-zoom-btn')) {
        event.preventDefault()
        return true
      }

      // The Edit button of a diagram (discussion #1830) puts the caret on the
      // first line of its source, which brings the source back in place of
      // the drawing; a click on the diagram selects it
      const editDiagram = target.closest('.mermaid-edit-btn')
      if (editDiagram) {
        event.preventDefault()
        if (view.state.readOnly) return true
        const doc = view.state.doc
        const at = view.posAtDOM(editDiagram)
        const block = getRenderedBlocks(doc).find(candidate => candidate.kind === 'mermaid' && at >= candidate.from && at <= candidate.to)
        if (block) {
          const fence = doc.lineAt(block.from)
          const anchor = fence.number < doc.lines ? doc.line(fence.number + 1).from : fence.to
          view.dispatch({ selection: { anchor }, scrollIntoView: true, userEvent: 'select' })
          view.focus()
        }
        return true
      }

      // A click on a task box ticks it, like in the preview
      const task = target.closest('.cm-live-task')
      if (task && !view.state.readOnly) {
        const marker = findTaskMarkerAt(view.state, view.posAtDOM(task))
        if (marker) {
          const checked = /x/i.test(view.state.doc.sliceString(marker.from, marker.to))
          view.dispatch({
            changes: { from: marker.from, to: marker.to, insert: checked ? '[ ]' : '[x]' },
            userEvent: 'input'
          })
          event.preventDefault()
          return true
        }
      }

      // The triangle of a toggle folds and unfolds it; a click on the title
      // itself puts the caret there, which is how the title is edited
      const toggleHeader = target.closest('.cm-live-toggle-header')
      const toggleHeaderLeft = toggleHeader
        ? toggleHeader.getBoundingClientRect().left + (parseFloat(window.getComputedStyle(toggleHeader).paddingLeft) || 0)
        : 0
      if (toggleHeader && event.clientX <= toggleHeaderLeft + 22) {
        const line = view.state.doc.lineAt(view.posAtDOM(toggleHeader))
        const toggle = getToggles(view.state.doc).find(candidate => candidate.summaryLine === line.number)
        if (toggle) {
          const open = !isToggleOpen(view.state, toggle)
          view.dispatch({ effects: setToggleOpenEffect.of({ pos: toggle.from, on: open }) })
          storeCodeChoice(TOGGLE_OPEN_KEY, view, toggle.from, open, toggleStarts(view.state.doc))
          event.preventDefault()
          return true
        }
      }

      // The language badge opens the picker the preview uses
      // (js/code-block-language.js); the click handler below does it, this
      // only keeps the caret out of the block
      if (target.closest('.cm-live-code-lang')) {
        event.preventDefault()
        return true
      }

      // The "..." menu of a code block opens on the click
      // (js/row-actions-menu.js): the press only keeps the caret out of the
      // block, which in Live preview would bring its source back and take
      // the menu button away with the badge
      if (target.closest('.cm-live-code-more')) {
        event.preventDefault()
        return true
      }

      // Its label entry: the language picker, as the badge opens it
      const label = target.closest('.cm-live-code-label')
      if (label) {
        const block = view.state.readOnly ? null : findFencedCodeAt(view.state, view.posAtDOM(label))
        if (block) openCodeLanguagePicker(view, block)
        event.preventDefault()
        return true
      }

      // The chevron of a code block: folded or whole
      const collapse = target.closest('.cm-live-code-collapse')
      if (collapse) {
        const block = findFencedCodeAt(view.state, view.posAtDOM(collapse))
        if (block) {
          const folded = !isCodeCollapsed(view.state, block.from)
          const spec = { effects: setCodeCollapsedEffect.of({ pos: block.from, on: folded }) }
          // A caret inside the block keeps it whole, which is how a folded
          // block is edited: folding it from there changed nothing on screen
          // until the note was opened again. The caret goes to the line
          // under the block (above it when the block ends the note, a new
          // line when it is the whole note), so the fold shows at once.
          const blockStart = view.state.doc.lineAt(block.from)
          const blockEnd = view.state.doc.lineAt(block.to)
          if (folded && view.state.selection.ranges.some(range => range.from <= blockEnd.to && range.to >= blockStart.from)) {
            if (blockEnd.number < view.state.doc.lines) {
              spec.selection = { anchor: view.state.doc.line(blockEnd.number + 1).from }
            } else if (blockStart.number > 1) {
              spec.selection = { anchor: view.state.doc.line(blockStart.number - 1).to }
            } else {
              spec.changes = { from: blockEnd.to, insert: '\n' }
              spec.selection = { anchor: blockEnd.to + 1 }
            }
          }
          view.dispatch(spec)
          storeCodeChoice(CODE_COLLAPSED_KEY, view, block.from, folded)
        }
        event.preventDefault()
        return true
      }

      // Word wrap of a code block, on or off
      const wrap = target.closest('.cm-live-code-wrap')
      if (wrap) {
        const block = findFencedCodeAt(view.state, view.posAtDOM(wrap))
        if (block) {
          const wrapped = !isCodeWrapOn(view.state, block.from)
          view.dispatch({ effects: setCodeWrapEffect.of({ pos: block.from, on: wrapped }) })
          storeCodeChoice(CODE_WRAP_KEY, view, block.from, wrapped)
        }
        event.preventDefault()
        return true
      }

      // Line numbers of a code block, on or off
      const lines = target.closest('.cm-live-code-lines')
      if (lines) {
        const block = findFencedCodeAt(view.state, view.posAtDOM(lines))
        if (block) {
          const info = block.getChild('CodeInfo')
          const language = info ? view.state.doc.sliceString(info.from, info.to).trim().split(/\s+/)[0] : ''
          const numbered = !areCodeLineNumbersOn(view.state, block.from, language)
          view.dispatch({ effects: setCodeLineNumbersEffect.of({ pos: block.from, on: numbered }) })
          storeCodeChoice(CODE_LINE_NUMBERS_KEY, view, block.from, numbered)
        }
        event.preventDefault()
        return true
      }

      // The bin of a code block: the block goes, with the line it stood on,
      // and the source line under a block copied from a Git repository
      const remove = target.closest('.cm-live-code-delete')
      if (remove) {
        const block = view.state.readOnly ? null : findFencedCodeAt(view.state, view.posAtDOM(remove))
        if (block) {
          const doc = view.state.doc
          const from = doc.lineAt(block.from).from
          const closeLine = doc.lineAt(block.to)
          const source = gitSourceLineBelow(doc, closeLine)
          let to = source ? source.to : closeLine.to
          if (to < doc.length) to++
          else if (from > 0) {
            view.dispatch({ changes: { from: from - 1, to }, selection: { anchor: from - 1 }, userEvent: 'delete', scrollIntoView: true })
            view.focus()
            event.preventDefault()
            return true
          }
          view.dispatch({ changes: { from, to }, selection: { anchor: from }, userEvent: 'delete', scrollIntoView: true })
          view.focus()
        }
        event.preventDefault()
        return true
      }

      // The copy button of a code block, as in the preview
      const copy = target.closest('.cm-live-code-copy')
      if (copy) {
        const block = findFencedCodeAt(view.state, view.posAtDOM(copy))
        // A line of code starting with ``` carries a zero-width space that
        // keeps it from closing the block (html_to_markdown.php): the copy
        // gets the code as it was written
        let code = block ? fencedCodeText(view.state, block).replace(/^(\s*)​(?=```)/gm, '$1') : ''
        // A plain block copies its text, not its formatting markers
        const info = block ? block.getChild('CodeInfo') : null
        if (block && isPlainCodeLanguage(info ? view.state.doc.sliceString(info.from, info.to).trim().split(/\s+/)[0] : '')) {
          code = stripPlainCodeFormatting(code)
        }
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
          navigator.clipboard.writeText(code).then(() => {
            // From the "..." menu the button is out of sight (unless pinned
            // outside it): a toast says it
            if (copy.closest('.cm-live-code-actions-menu') && window.getComputedStyle(copy).opacity === '0' && typeof window.poznoteShowToast === 'function') {
              window.poznoteShowToast(typeof window.t === 'function' ? window.t('editor.code_block_copied', null, 'Code copied') : 'Code copied')
            }
            const copyIcons = window.poznoteCodeBlockCopyIcons
            if (copyIcons) {
              copy.innerHTML = copyIcons.check
              setTimeout(() => { copy.innerHTML = copyIcons.copy }, 1200)
              return
            }
            const icon = copy.querySelector('i')
            if (!icon) return
            icon.className = 'lucide lucide-check'
            setTimeout(() => { icon.className = 'lucide lucide-copy' }, 1200)
          }).catch(() => {})
        }
        event.preventDefault()
        return true
      }

      // Live preview: Ctrl/Cmd + click follows a link, a plain click edits it.
      // Rich text: there is no address to edit under the caret, a plain click
      // follows the link as it does in the preview. Either way the click
      // handler below does the opening; this keeps the caret where it is.
      const link = target.closest('[data-live-href]')
      if (link && (event.ctrlKey || event.metaKey || !isSyntaxRevealed()) && isSafeUrl(link.getAttribute('data-live-href'))) {
        event.preventDefault()
        return true
      }

      // A reference to a note that does not exist, under the same rule
      if (target.closest('[data-live-missing-note]') && (event.ctrlKey || event.metaKey || !isSyntaxRevealed())) {
        event.preventDefault()
        return true
      }

      clearTimeout(this.refreshTimer)
      this.pointerDown = true
      return false
    },

    click(event, view) {
      const target = event.target && event.target.nodeType === 1 ? event.target : event.target && event.target.parentElement

      const link = target && event.button === 0 ? target.closest('[data-live-href]') : null
      if (link && (event.ctrlKey || event.metaKey || !isSyntaxRevealed())) {
        const href = link.getAttribute('data-live-href')
        if (isSafeUrl(href)) {
          followLink(href)
          event.preventDefault()
          return true
        }
      }
      // [[A note that does not exist]]: the preview's own dialog offers to
      // create it (js/note-reference.js)
      const missing = target && event.button === 0 ? target.closest('[data-live-missing-note]') : null
      if (missing && (event.ctrlKey || event.metaKey || !isSyntaxRevealed()) && typeof window.openBrokenNoteReference === 'function') {
        window.openBrokenNoteReference(missing.getAttribute('data-live-missing-note'), view.dom.closest('.noteentry[data-note-id]'))
        event.preventDefault()
        return true
      }
      const badge = target && event.button === 0 ? target.closest('.cm-live-code-lang') : null
      if (!badge || view.state.readOnly || typeof window.openCodeBlockLanguageModal !== 'function') return false

      const block = findFencedCodeAt(view.state, view.posAtDOM(badge) + 1)
      if (!block) return false
      openCodeLanguagePicker(view, block)
      event.preventDefault()
      return true
    }
  }
})

// A caret nobody placed (a note just opened, focused from its title) sits at
// the very start of the document. In the rich text view, a line that starts
// with hidden syntax (# , **, > ) has that syntax squeezed to nothing and
// crossed as one piece, and a caret at its start is drawn nowhere: the editor
// has the focus and shows no caret. Step it past the hidden start, onto the
// first character that shows. Not a user event: nothing was chosen.
export function stepCaretPastHiddenStart(view) {
  if (isSyntaxRevealed()) return false
  const range = view.state.selection.main
  if (!range.empty || view.state.selection.ranges.length !== 1) return false
  const plugin = view.plugin(livePreviewPlugin)
  if (!plugin || !plugin.atomic) return false
  const line = view.state.doc.lineAt(range.head)
  let pos = range.head
  for (let guard = 0; guard < 8; guard++) {
    let next = -1
    plugin.atomic.between(line.from, line.to, (from, to) => {
      if (from <= pos && pos < to && to > next) next = to
    })
    if (next <= pos) break
    pos = next
  }
  if (pos === range.head || pos > line.to) return false
  // (the hidden stretch must open the line: in the middle of a line the
  // caret before it is drawn after the visible text)
  let opensLine = false
  plugin.atomic.between(line.from, line.from, (from) => {
    if (from === line.from) opensLine = true
  })
  if (!opensLine) return false
  view.dispatch({ selection: { anchor: pos } })
  return true
}

export const livePreview = [
  codeLineNumbersField,
  codeCollapsedField,
  codeWrapField,
  toggleOpenField,
  caretPlacedField,
  renderedBlocksField,
  // (filters run from the last to the first: the numbers of a list are put
  // right once the other filters have had their say)
  listNumbersFilter,
  pasteListOverItem,
  literalTypingInput,
  richTextKeymap,
  alignedCaretFilter,
  protectMarkersFilter,
  typeOutsideLinkFilter,
  tableNeighbourTypingFilter,
  columnWidthsCaretFilter,
  codeFenceCaretFilter,
  toggleHiddenCaretFilter,
  separatorCaretFilter,
  hiddenStartCaretFilter,
  typeOverItemFilter,
  typeOverItems,
  itemCaretFilter,
  deletedMarkerFilter,
  emptiedHeadingFilter,
  lineClickFilter,
  livePreviewPlugin,
  syntaxInView,
  hiddenEdgeCaret,
  EditorView.atomicRanges.of(view => {
    const plugin = view.plugin(livePreviewPlugin)
    return plugin ? plugin.atomic : Decoration.none
  }),
  EditorView.blockWrappers.of(view => {
    const plugin = view.plugin(livePreviewPlugin)
    return plugin && plugin.codeBlocks ? plugin.codeBlocks : RangeSet.empty
  }),
  codeBlockScroll,
  EditorView.editorAttributes.of({ class: 'cm-live-preview' })
]
