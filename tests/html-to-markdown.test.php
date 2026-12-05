<?php
require_once dirname(__DIR__) . '/src/html_to_markdown.php';
require_once dirname(__DIR__) . '/src/lib/html-sanitize.php';
require_once dirname(__DIR__) . '/src/markdown_parser.php';

// The HTML to Markdown converter of Poznote 7.0 (src/html_to_markdown.php),
// which turns every rich-text note into Markdown at the upgrade, at the
// import of an .html note or a v6 backup, and when an API client still
// sends HTML. These cases were checked by hand against the parser's
// rendering; a change in the output is a change in what every upgraded
// note looks like, so it has to be deliberate.

test('html to markdown: div lines and blank divs', function () {
    $r = poznoteHtmlToMarkdownWithReport('<div>a</div><div>b</div><div><br></div><div>c</div><div><br></div><div><br></div><div>d</div>');
    assertSame('a
b

c


d', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: line breaks at the root', function () {
    $r = poznoteHtmlToMarkdownWithReport('a<br>b<br><br>c');
    assertSame('a
b

c', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: nested bullet lists written by Chrome', function () {
    $r = poznoteHtmlToMarkdownWithReport('<ul><li>a</li><ul><li>b</li><ul><li>c</li></ul></ul><li>d</li></ul>');
    assertSame('- a
  - b
    - c
- d', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: a numbered sublist inside an item', function () {
    $r = poznoteHtmlToMarkdownWithReport('<ol><li>one<ol><li>sub</li></ol></li><li>two</li></ol>');
    assertSame('1. one
   1. sub
2. two', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: nested checklists, ticked and not', function () {
    $r = poznoteHtmlToMarkdownWithReport('<ul class="checklist"><li class="checklist-item"><input type="checkbox" class="checklist-checkbox"><span class="checklist-text">parent</span><ul class="checklist"><li class="checklist-item checklist-item-checked"><input type="checkbox" checked class="checklist-checkbox"><span class="checklist-text">child</span></li></ul></li></ul>');
    assertSame('- [ ] parent
  - [x] child', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: line breaks inside a list item', function () {
    $r = poznoteHtmlToMarkdownWithReport('<ul><li>a<br>b</li><li><div>x</div><div>y</div></li></ul>');
    assertSame('- a<br>b
- x<br>y', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: a lettered list keeps its start number', function () {
    $r = poznoteHtmlToMarkdownWithReport('<ol start="3" type="a"><li>x</li><li>y</li></ol>');
    assertSame('3. x
4. y', $r['markdown']);
    assertSame(['list_style'], $r['losses']);
});

test('html to markdown: inline formats, colour and code with a backtick', function () {
    $r = poznoteHtmlToMarkdownWithReport('<p><b>gras <i>it</i></b> <s>barré</s> <u>sous</u> <mark>hl</mark> <code>a`b</code> <span style="color: rgb(220, 38, 38);">rouge</span> <b> x </b>y</p>');
    assertSame('**gras _it_** ~~barré~~ <u>sous</u> ==hl== `` a`b `` <span style="color: rgb(220, 38, 38);">rouge</span> **x** y', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: text that would read as Markdown is escaped', function () {
    $r = poznoteHtmlToMarkdownWithReport('<p>* not list</p><p># no</p><p>1. no</p><p>- no</p><p>&gt; no</p><p>a*b_c snake_case _x_ [x](y) &lt;tag&gt; $HOME 5$ ~~ == \\back `t`</p><p>---</p><p>[ ] box</p>');
    assertSame('\\* not list
\\# no
1\\. no
\\- no
\\> no
a\\*b_c snake_case \\_x\\_ \\[x\\](y) \\<tag> \\$HOME 5\\$ \\~\\~ \\=\\= \\\\back \\`t\\`
\\---
\\[ \\] box', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: links, images, sizes and attachment cards', function () {
    $r = poznoteHtmlToMarkdownWithReport('<p><a href="index.php?note=12" class="note-internal-link" data-note-id="12">Note</a> <a href="https://e.com/a b">sp</a> <a href="https://e.com/x_(y)">par</a> <a href="javascript:alert(1)">js</a> <a href="https://e.com"><img src="/i.png" alt="logo"></a></p><p><a class="attachment-card attachment-card-pdf" href="/api/v1/notes/3/attachments/abc" contenteditable="false">doc.pdf</a></p><p><img src="/api/v1/notes/3/attachments/x" alt="p" width="200" class="img-with-border"> <img src="/y.png" style="width: 50%"></p>');
    assertSame('[Note](index.php?note=12) [sp](<https://e.com/a b>) [par](https://e.com/x_(y)) js [![logo](/i.png)](https://e.com)
[doc.pdf](/api/v1/notes/3/attachments/abc)
![p](/api/v1/notes/3/attachments/x){width=200 .img-with-border} ![](/y.png)', $r['markdown']);
    assertSame(['image_size'], $r['losses']);
});

test('html to markdown: code blocks, language and a fence inside the code', function () {
    $r = poznoteHtmlToMarkdownWithReport('<pre data-language="javascript"><code class="language-javascript">if (a &lt; b) {<br>  x();<br>}</code></pre><pre><code>```inner```</code></pre>');
    assertSame('```javascript
if (a < b) {
  x();
}
```

```
​```inner```
```', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: a code block made of div lines', function () {
    $r = poznoteHtmlToMarkdownWithReport('<pre class="code-block"><code><div>line1</div><div>line2</div></code></pre>');
    assertSame('```
line1
line2
```', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: tables: alignment, pipes, breaks, formulas, merged cells', function () {
    $r = poznoteHtmlToMarkdownWithReport('<table><thead><tr><th>A</th><th style="text-align:center">B</th><th>C</th></tr></thead><tbody><tr><td>1 | 2</td><td style="text-align:center">x<br>y</td><td data-formula="sum-col">6</td></tr><tr><td colspan="2"><b>merged</b></td><td>z</td></tr></tbody></table>');
    assertSame('| A | B | C |
| --- | :---: | --- |
| 1 \\| 2 | x<br>y | =SUM(col) |
| **merged** |  | z |', $r['markdown']);
    assertSame(['table_merged_cells'], $r['losses']);
});

test('html to markdown: a callout becomes a GitHub alert', function () {
    $r = poznoteHtmlToMarkdownWithReport('<aside class="callout callout-warning"><div class="callout-title"><svg class="callout-icon-svg"></svg><span class="callout-title-text">Attention</span></div><div class="callout-body"><p>ligne 1</p><p>ligne 2</p></div></aside>');
    assertSame('> [!WARNING] Attention
> ligne 1
> ligne 2', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: a quote', function () {
    $r = poznoteHtmlToMarkdownWithReport('<blockquote><p>q1</p><p>q2</p></blockquote>');
    assertSame('> q1
> q2', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: a toggle block keeps its heading size', function () {
    $r = poznoteHtmlToMarkdownWithReport('<details class="toggle-block" open><summary class="toggle-header toggle-h2">Titre &amp; <b>x</b></summary><div class="toggle-content"><ul><li>i1</li></ul><p>p</p></div></details>');
    assertSame('<details class="toggle-block">
<summary class="toggle-header toggle-h2">Titre & x</summary>

- i1

p

</details>', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: aligned paragraphs', function () {
    $r = poznoteHtmlToMarkdownWithReport('<p style="text-align: center;">centré <b>gras</b></p><div style="text-align:right">a<br>b</div>');
    assertSame('<p align="center">centré **gras**</p>
<p align="right">a</p>
<p align="right">b</p>', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: a separator', function () {
    $r = poznoteHtmlToMarkdownWithReport('<p>a</p><hr><p>b</p>');
    assertSame('a

---

b', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: embeds keep their tag, handlers dropped', function () {
    $r = poznoteHtmlToMarkdownWithReport('<iframe src="https://www.youtube.com/embed/abc" width="560" height="315" frameborder="0" allowfullscreen></iframe><iframe class="note-audio-embed" data-is-audio="true" src="/audio_player.php?src=x" onload="evil()"></iframe>');
    assertSame('<iframe src="https://www.youtube.com/embed/abc" width="560" height="315" frameborder="0" allowfullscreen></iframe>

<iframe src="/audio_player.php?src=x" class="note-audio-embed" data-is-audio="true"></iframe>', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: an embedded task list', function () {
    $r = poznoteHtmlToMarkdownWithReport('<div class="tasklist-embed" data-task-embed="12" contenteditable="false"><a class="tasklist-embed-link" href="index.php?note=12">Courses</a></div>');
    assertSame('<div class="tasklist-embed" data-task-embed="12"><a class="tasklist-embed-link" href="index.php?note=12">Courses</a></div>', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: Google Docs style spans', function () {
    $r = poznoteHtmlToMarkdownWithReport('<p><span style="font-weight:700">bold</span> <span style="font-style:italic;color:#ff0000">red it</span></p>');
    assertSame('**bold** *<span style="color: #ff0000;">red it</span>*', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: superscript and subscript become Unicode characters when they can', function () {
    $r = poznoteHtmlToMarkdownWithReport('<p>x<sup>2</sup> + 10<sup>-3</sup>, H<sub>2</sub>O and a<sub>n</sub></p>');
    assertSame('x² + 10⁻³, H₂O and aₙ', $r['markdown']);
    assertSame([], $r['losses']);
    // A word or a footnote link has no such characters: plain text, reported
    $r = poznoteHtmlToMarkdownWithReport('<p>1<sup>st</sup> ref<sup><a href="https://e.com">1</a></sup></p>');
    assertSame('1st ref[1](https://e.com)', $r['markdown']);
    assertSame(['superscript'], $r['losses']);
});

test('html to markdown: an empty note', function () {
    $r = poznoteHtmlToMarkdownWithReport('<p><br></p>');
    assertSame('', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: headings, an empty one dropped', function () {
    $r = poznoteHtmlToMarkdownWithReport('<h2 id="heading-1-x">Titre <code>c</code></h2><h3></h3>');
    assertSame('## Titre `c`', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: text after a list starts its own paragraph', function () {
    $r = poznoteHtmlToMarkdownWithReport('<ul><li>a</li></ul>text after');
    assertSame('- a

text after', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: dollar signs are escaped so they never open a formula', function () {
    $r = poznoteHtmlToMarkdownWithReport('<p>Le prix $5 et $x$ ici</p>');
    assertSame('Le prix \\$5 et \\$x\\$ ici', $r['markdown']);
    assertSame([], $r['losses']);
});

// Found converting a real 6.x account (2026-12-04)

test('html to markdown: a dollar alone in a coloured span is escaped too', function () {
    // "$</span>" opened a formula up to the next dollar of the line, also
    // when the space after the dollar moves out of the span
    $r = poznoteHtmlToMarkdownWithReport('<p><span style="color: red;">$</span> ls <span style="color: red;">$</span> pwd</p>');
    assertSame('<span style="color: red;">\\$</span> ls <span style="color: red;">\\$</span> pwd', $r['markdown']);
    $md = poznoteHtmlToMarkdown('<blockquote><span style="color: grey;">~ ]$ </span><span style="color: blue;">sudo su</span><br><span style="color: grey;">~ ]$ </span>ls</blockquote>');
    assertNotContains('math-inline', parseMarkdown($md));
    assertContains('sudo su', parseMarkdown($md));
});

test('html to markdown: blocks wrapped in an inline span keep their lines', function () {
    // Teams and some web pages wrap whole paragraphs and lists in a <span>
    $r = poznoteHtmlToMarkdownWithReport('<span class="ui-provider"><p>one</p><ul><li>a</li><li>b</li></ul><p>two</p></span>');
    assertSame("one\n\n- a\n- b\n\ntwo", $r['markdown']);
});

test('html to markdown: a link that showed nothing writes nothing', function () {
    // The anchor icon of a heading copied from the web, its picture long gone
    assertSame('## Title', poznoteHtmlToMarkdown('<h2><a class="anchor" href="https://x.y/#t"></a>Title<a class="headerlink" href="https://x.y/#t"></a></h2>'));
    assertSame('a b', poznoteHtmlToMarkdown('<p>a<a href="https://x.y"> </a>b</p>'));
    assertSame('[![](/i.png)](https://x.y)', poznoteHtmlToMarkdown('<p><a href="https://x.y"><img src="/i.png"></a></p>'));
});

test('html to markdown: links and images the parsers cannot draw stay text', function () {
    // The parsers draw no vscode-webview: or file: link, and showed the
    // whole Markdown as text; a file:/// picture never showed in a browser
    assertSame('server.py and [m](mailto:a@b.c)', poznoteHtmlToMarkdown('<p><a href="vscode-webview://x/server.py">server.py</a> and <a href="mailto:a@b.c">m</a></p>'));
    assertSame('![](/api/v1/notes/1/attachments/a)text', poznoteHtmlToMarkdown('<p><img src="file:///C:/Users/a/Image(1).png"><img src="/api/v1/notes/1/attachments/a">text</p>'));
});

test('html to markdown: text typed into a blank line is kept', function () {
    assertSame("## T\n\n/med\n\nx", str_replace('\\/', '/', poznoteHtmlToMarkdown('<h2>T</h2><p class="blank-line"><br></p><p class="blank-line">/med </p><p class="blank-line"><br></p><p>x</p>')));
});

test('html to markdown: a list straight inside a list keeps its lines in a cell', function () {
    // Wikipedia and Chrome's indent put a <ul> in a <ul> with no <li> around it
    assertSame("| h |\n| --- |\n| A<br>• x<br>• y<br>• z |", poznoteHtmlToMarkdown('<table><tr><td>h</td></tr><tr><td><div>A</div><ul><li>x</li><ul><li>y</li></ul><li>z</li></ul></td></tr></table>'));
});

// Word and Outlook write a list as paragraphs styled "mso-list", the bullet
// or number typed in a span styled "mso-list:Ignore" ("Insert rich text").
test('html to markdown: Word list paragraphs become a nested list', function () {
    $item = static fn($level, $marker, $text) => "<p class=MsoListParagraph style='margin-left:" . (36 * $level) . "pt;text-indent:-18.0pt;mso-list:l0 level$level lfo1'><![if !supportLists]><span style='font-family:Symbol'><span style='mso-list:Ignore'>$marker<span style='font:7.0pt \"Times New Roman\"'>&nbsp;&nbsp; </span></span></span><![endif]>$text<o:p></o:p></p>";
    $r = poznoteHtmlToMarkdownWithReport('<p class=MsoNormal>Intro<o:p></o:p></p>'
        . $item(1, '·', 'First <b>bold</b>') . $item(2, 'o', 'Nested') . $item(1, '·', 'Second')
        . '<p class=MsoNormal>Outro<o:p></o:p></p>');
    assertSame('Intro

- First **bold**
  - Nested
- Second

Outro', $r['markdown']);

    $r = poznoteHtmlToMarkdownWithReport($item(1, '3.', 'Three') . $item(1, '4.', 'Four'));
    assertSame('3. Three
4. Four', $r['markdown']);
});

test('html to markdown: a Word list item without its marker span', function () {
    $r = poznoteHtmlToMarkdownWithReport("<p style='mso-list:l1 level1 lfo2'>·&nbsp;&nbsp; Plain marker</p><p style='mso-list:l1 level1 lfo2'>·&nbsp;Second</p><p style='mso-list:none'>· not a list</p>");
    assertSame('- Plain marker
- Second

· not a list', $r['markdown']);
});

// Lettered and roman lists: "a." / "i." in Markdown, read by both parsers
test('html to markdown: lettered and roman lists keep their markers', function () {
    $r = poznoteHtmlToMarkdownWithReport('<ol type="a"><li>x</li><li>y<ol type="i"><li>one</li><li>two</li></ol></li></ol><ol style="list-style-type: upper-roman"><li>I</li><li>II</li></ol>');
    assertSame('a. x
b. y
   i. one
   ii. two

I. I
II. II', $r['markdown']);
    assertSame([], $r['losses']);
});

test('html to markdown: a Word list numbered with letters', function () {
    $item = static fn($level, $marker, $text) => "<p class=MsoListParagraph style='mso-list:l0 level$level lfo1'><span style='mso-list:Ignore'>$marker<span>&nbsp;</span></span>$text</p>";
    $r = poznoteHtmlToMarkdownWithReport($item(1, 'a)', 'First') . $item(1, 'b)', 'Second') . $item(2, 'i.', 'Roman'));
    assertSame('a) First
b) Second
   i. Roman', $r['markdown']);
});

test('markdown parser: lettered and roman lists', function () {
    assertSame('<ol type="a" class="md-ol md-ol-lower-alpha"><li data-line="0">x</li><li data-line="1">y<ol type="i" class="md-ol md-ol-lower-roman"><li data-line="2">one</li></ol></li></ol>', parseMarkdown("a. x\nb. y\n   i. one"));
    assertSame('<ol type="A" class="md-ol md-ol-upper-alpha md-ol-paren"><li data-line="0">A</li><li data-line="1">I</li></ol>', parseMarkdown("A) A\nI) I"));
    // A list starts at a, A, i or I: initials and abbreviations stay text
    assertSame('<p data-line="0">M. Dupont<br>c. 1900</p>', parseMarkdown("M. Dupont\nc. 1900"));
});
