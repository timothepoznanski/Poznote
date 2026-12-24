<?php
require_once dirname(__DIR__) . '/src/markdown_parser.php';

// Discussion #1903: a list marker with nothing after it is an empty item, as
// the editor shows it, instead of a line of text ("-") that cut the list in
// two. js/markdown-parser.js follows the same rules.

const EMPTY_LI = '<span class="md-empty-item"></span>';

test('an empty item in a list', function () {
    assertSame('<ul><li data-line="0">a</li><li data-line="1">' . EMPTY_LI . '</li><li data-line="2">b</li></ul>', parseMarkdown("- a\n-\n- b"));
    assertSame('<ol><li data-line="0">a</li><li data-line="1">' . EMPTY_LI . '</li><li data-line="2">b</li></ol>', parseMarkdown("1. a\n2. \n3. b"));
    assertContains('<li data-line="1">' . EMPTY_LI . '</li><li data-line="2">c</li></ol>', parseMarkdown("a. a\nb.\nc. c"));
});

test('an empty item starts a list, except right under text', function () {
    assertSame('<ul><li data-line="0">' . EMPTY_LI . '</li><li data-line="1">a</li></ul>', parseMarkdown("-\n- a"));
    assertContains('<ol><li data-line="2">' . EMPTY_LI . '</li></ol>', parseMarkdown("text\n\n1."));
    assertNotContains('md-empty-item', parseMarkdown("text\n-"));
    // A letter alone starts none
    assertNotContains('<ol', parseMarkdown("a."));
});

test('an empty item keeps what is under it', function () {
    assertSame('<ul><li data-line="0">' . EMPTY_LI . '<ul><li data-line="1">x</li></ul></li></ul>', parseMarkdown("- \n  - x"));
    assertSame('<ol><li data-line="0">' . EMPTY_LI . '<br>a</li><li data-line="2">b</li></ol>', parseMarkdown("1. \n   a\n2. b"));
});

test('an empty bullet under a numbered item stays in the list', function () {
    assertSame('<ol><li data-line="0">a</li><li data-line="1">b<ul><li>' . EMPTY_LI . '</li><li>x</li></ul></li></ol>', parseMarkdown("1. a\n2. b\n-\n- x"));
});

test('empty items in a quote', function () {
    assertContains('<ul><li>a</li><li>' . EMPTY_LI . '</li><li>b</li></ul>', parseMarkdown("> - a\n> -\n> - b"));
    assertNotContains('md-empty-item', parseMarkdown("> text\n> -"));
});

test('rules and tasks are not empty items', function () {
    assertContains('<hr', parseMarkdown("a\n\n---"));
    assertNotContains('md-empty-item', parseMarkdown("- [ ]\n- [ ] a"));
});

test('two blank lines then 1. start a second list', function () {
    assertSame(2, substr_count(parseMarkdown("1. a\n\n\n1. b"), '<ol'));
    assertSame(2, substr_count(parseMarkdown("a. a\n\n\na. b"), '<ol'));
    // One blank line under a first item stays the lazy numbering of Markdown
    assertSame(1, substr_count(parseMarkdown("1. a\n\n1. b"), '<ol'));
    assertSame(1, substr_count(parseMarkdown("1. a\n\n\n2. b"), '<ol'));
});

// Without what does not matter here: classes and line numbers
function listShape(string $markdown): string
{
    return preg_replace(['/ (?:data-line|class|data-text|style)="[^"]*"/', '/\n/', '/<span><\/span>/'], '', parseMarkdown($markdown));
}

test('a list nested after a blank line stays a list', function () {
    assertSame('<ul><li>a<ul><li>c</li></ul></li></ul>', listShape("- a\n\n    - c"));
    assertSame('<ol><li>a<ol><li>c</li></ol></li><li>d</li></ol>', listShape("1. a\n\n    1.1. c\n2. d"));
    // Set in less than the text of the item, it is not in it
    assertSame('<ol><li>a</li></ol><ul><li>c</li></ul>', listShape("1. a\n\n  - c"));
});

test('a paragraph of an item after a blank line stays in the item', function () {
    assertSame('<ol><li>a<br><br>b</li><li>c</li></ol>', listShape("1. a\n   \n   b\n2. c"));
    assertSame('<ul><li>a<br><br><strong>b</strong> x</li><li>c</li></ul>', listShape("- a\n\n  **b** x\n- c"));
    // At the margin it ends the list, further in it is code
    assertSame('<ol><li>a</li></ol><p>b</p>', listShape("1. a\n\nb"));
    assertContains('<pre>', listShape("- a\n\n      code"));
});

test('bullets and numbers under a task are a list', function () {
    assertContains('<ul><li>c</li></ul></li></ul>', listShape("- [ ] a\n  - c"));
    assertContains('<ol><li>c</li><li>d</li></ol></li></ul>', listShape("- [ ] a\n    1. c\n    2. d"));
});

test('a lettered list whose first item is still empty', function () {
    assertSame('<ol type="a"><li></li><li>x</li></ol>', listShape("a. \nb. x"));
    assertSame('<p>a.</p>', listShape("a."));
    assertNotContains('<ol', listShape("text\na. "));
});

test('an empty item after text at the margin under a list', function () {
    assertSame('<ol><li>a</li></ol><p>text</p><ol start="2"><li></li></ol>', listShape("1. a\ntext\n2. "));
    assertNotContains('<ol', listShape("text\n2. "));
});

test('dotted numbers in a quote', function () {
    assertSame('<blockquote><ol><li>a<ol><li>b</li><li>c</li></ol></li><li>d</li></ol></blockquote>', listShape("> 1. a\n>     1.1. b\n>     1.2. c\n> 2. d"));
});

test('a line further in goes on with its item in a quoted list too', function () {
    assertSame('<blockquote><ol><li>a<br>b</li><li>c</li></ol></blockquote>', listShape("> 1. a\n>    b\n> 2. c"));
    assertSame('<blockquote><ul><li>a</li></ul>text</blockquote>', listShape("> - a\n> text"));
});
