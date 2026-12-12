<?php
require_once dirname(__DIR__) . '/src/markdown_parser.php';

// A line indented by 4 spaces or a tab is preformatted text (#1110), as in
// CommonMark, but only where a block can start: right under a line of a
// paragraph it is more text of the paragraph (#1876). Public shares and
// exports draw it the way the app does; js/markdown-parser.js has the same
// rules.

test('an indented line after a blank line is preformatted text', function () {
    assertSame(
        "<p data-line=\"0\">para</p>\n<pre class=\"indented-pre\" data-line=\"2\">code line</pre>",
        parseMarkdown("para\n\n    code line")
    );
});

test('an indented line right under a paragraph line continues the paragraph', function () {
    assertSame('<p data-line="0">text<br>    more text<br>end</p>', parseMarkdown("text\n    more text\nend"));
    assertSame("<p data-line=\"0\">para<br>\tindented by tab</p>", parseMarkdown("para\n\tindented by tab"));
});

test('an indented list item right under a paragraph line is still a list', function () {
    assertSame("<p data-line=\"0\">Steps:</p>\n<ul><li data-line=\"1\">one</li><li data-line=\"2\">two</li></ul>", parseMarkdown("Steps:\n      - one\n      - two"));
});

test('an image indented under another one stays an image (#1876)', function () {
    $html = parseMarkdown("![a](/x.png)\n    ![b](/y.png){.img-with-border-no-padding}");
    assertContains('<br>    <img src="/y.png" alt="b" class="img-with-border-no-padding"', $html);
    assertTrue(strpos($html, 'indented-pre') === false, 'no preformatted block');
});

test('a tab indents too, and blank lines inside the block are kept', function () {
    assertSame(
        "<pre class=\"indented-pre\" data-line=\"0\">a\n\n\nb</pre>\n<p data-line=\"6\">c</p>",
        parseMarkdown("    a\n\n\n    b\n\n\nc")
    );
});

test('the block shows its Markdown as typed, escaped', function () {
    assertSame(
        '<pre class="indented-pre" data-line="0">`inline` and $x^2$ and **bold** [l](https://a.b) a &lt; b &amp;&amp; c</pre>',
        parseMarkdown("    `inline` and \$x^2\$ and **bold** [l](https://a.b) a < b && c")
    );
});

test('backslash escapes keep their backslash in the block', function () {
    assertSame('<pre class="indented-pre" data-line="0">\\*escaped\\* [a \\[b\\]](https://x.y/c\\(d\\))</pre>', parseMarkdown("    \\*escaped\\* [a \\[b\\]](https://x.y/c\\(d\\))"));
});

test('a coloured span keeps its tags in the block', function () {
    assertSame(
        '<pre class="indented-pre" data-line="0">&lt;span style=&quot;color:red&quot;&gt;red&lt;/span&gt;</pre>',
        parseMarkdown('    <span style="color:red">red</span>')
    );
});

test('no NUL byte reaches the markup', function () {
    $html = parseMarkdown("    <u>u</u> <details><summary>x</summary>y</details> ![i](/a.png) [[Note]]");
    assertTrue(strpos($html, "\x00") === false, 'no NUL byte');
});

test('a coloured task keeps its tags in the text a public share edits', function () {
    assertContains('data-text="&lt;span style=&quot;color:red&quot;&gt;red task&lt;/span&gt;"', parseMarkdown('- [ ] <span style="color:red">red task</span>'));
});
