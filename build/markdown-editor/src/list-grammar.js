// The list rules of the preview's parsers (js/markdown-parser.js,
// markdown_parser.php) that CommonMark, the editor's grammar, reads
// otherwise, so that the editor and the preview agree on what a list is
// (discussion #1903):
// - "3. text" right under a line of text starts a list, whatever its number.
//   CommonMark only lets "1." do it: a numbered item left under a bullet, or
//   under the text of an item just taken out of its list, was read as more
//   text of the line above and lost its number;
// - an empty item ("-", "2.") right under a list item is an item too. Under
//   an ordinary line of text it stays text, in the parsers as well;
// - there is no underlined heading: "text" over "---" or "-" was a heading in
//   the editor alone, so an empty bullet turned the lines above it into one.

const ITEM_MARKER_RE = /^(?:([-*+])|\d{1,9}([.)]))(?=[ \t]|$)/
const LIST_NAMES = ['BulletList', 'OrderedList', 'LetteredList']

export const previewListSyntax = {
  remove: ['SetextHeading'],
  parseBlock: [{
    name: 'PreviewListInterrupt',
    endLeaf(cx, line) {
      if (line.indent >= line.baseIndent + 4) return false
      const marker = ITEM_MARKER_RE.exec(line.text.slice(line.pos))
      if (!marker) return false
      if (line.skipSpace(line.pos + marker[0].length) < line.text.length) {
        // ("1)" is no list marker for the parsers: CommonMark's rule stays)
        return !!marker[1] || marker[2] === '.'
      }
      for (let depth = cx.depth - 1; depth >= 0; depth--) {
        if (LIST_NAMES.includes(cx.parentType(depth).name)) return true
      }
      return false
    }
  }]
}
