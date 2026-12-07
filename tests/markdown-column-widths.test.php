<?php
require_once dirname(__DIR__) . '/src/markdown_parser.php';

// Column widths of a Markdown table: a comment on the line right above it,
// <!-- col-widths: 120,240,auto -->, one value per column, in px. The comment
// is not shown, the columns take the widths. js/markdown-parser.js and
// js/markdown-source.js follow the same rules.

test('the widths line is read, auto and junk give no width', function () {
    assertSame([120, null, 300], parseMarkdownColumnWidthsLine('<!-- col-widths: 120,auto,300 -->'));
    assertSame([120, null], parseMarkdownColumnWidthsLine('&lt;!-- col-widths: 120, wide --&gt;'));
    assertSame([], parseMarkdownColumnWidthsLine('<!--col-widths:-->'));
    assertSame(null, parseMarkdownColumnWidthsLine('<!-- a comment -->'));
    assertSame(null, parseMarkdownColumnWidthsLine('text <!-- col-widths: 120 -->'));
});

test('a width is kept between 40 and 2000 px', function () {
    assertSame([40, 2000, null], parseMarkdownColumnWidthsLine('<!-- col-widths: 5,99999,0 -->'));
});

test('the comment is not shown and the columns take their widths', function () {
    $html = parseMarkdown("<!-- col-widths: 120,auto -->\n| a | b |\n|---|:-:|\n| 1 | 2 |");
    assertSame(false, str_contains($html, 'col-widths'), 'comment hidden');
    assertContains('<th style="width: 120px; min-width: 120px; overflow-wrap: anywhere;">a</th><th style="text-align: center;">b</th>', $html);
    assertContains('<td style="width: 120px; min-width: 120px; overflow-wrap: anywhere;">1</td>', $html);
    assertContains('<table>', $html);
});

test('a table whose every column has a width takes their sum', function () {
    $html = parseMarkdown("<!-- col-widths: 100,200 -->\n| a | b |\n|---|---|\n| 1 | 2 |");
    assertContains('<table style="width: auto;">', $html);
});

test('alignment and width share the style attribute', function () {
    $html = parseMarkdown("<!-- col-widths: 80 -->\n| a |\n|--:|\n| 1 |");
    assertContains('<th style="text-align: right; width: 80px; min-width: 80px; overflow-wrap: anywhere;">a</th>', $html);
});

test('a widths line with no table right under it stays text', function () {
    $html = parseMarkdown("<!-- col-widths: 100 -->\n\n| a |\n|---|\n| 1 |");
    assertContains('&lt;!-- col-widths: 100 --&gt;', $html);
    assertSame(false, str_contains($html, 'width: 100px'), 'the table below a blank line has no width');
});

test('the widths line ends the paragraph above it', function () {
    $html = parseMarkdown("Text\n<!-- col-widths: 90 -->\n| a |\n|---|\n| 1 |");
    assertContains('<p data-line="0">Text</p>', $html);
    assertContains('width: 90px', $html);
});
