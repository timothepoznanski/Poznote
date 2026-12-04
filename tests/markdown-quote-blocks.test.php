<?php
require_once dirname(__DIR__) . '/src/markdown_parser.php';

// A list or a quote inside a quote or a callout body is drawn as one. Before
// 7.0 a rich-text callout could hold a list, and the conversion writes it as
// "> - item": the preview, a public share and the exports showed "- item" as
// text. js/markdown-parser.js has the same rules.

test('a list in a callout is a list', function () {
    $html = parseMarkdown("> [!TIP] Tip\n> - one\n> - two");
    assertContains('<div class="callout-body"><ul><li>one</li><li>two</li></ul></div>', $html);
});

test('an ordered list in a quote keeps its first number', function () {
    assertContains('<blockquote><ol><li>first</li><li>second</li></ol></blockquote>', parseMarkdown("> 1. first\n> 2. second"));
    assertContains('<ol start="5" style="counter-reset: item 4;"><li>five</li>', parseMarkdown("> 5. five\n> 6. six"));
});

test('a nested list in a quote nests', function () {
    assertContains('<blockquote><ul><li>a<ul><li>nested<ol><li>deep</li></ol></li></ul></li><li>b</li></ul></blockquote>', parseMarkdown("> - a\n>   - nested\n>     1. deep\n> - b"));
});

test('tasks in a callout are disabled boxes', function () {
    $html = parseMarkdown("> [!NOTE] Note\n> Before\n> - [ ] task\n> - [x] done\n> After");
    assertContains('Before<ul class="task-list">', $html);
    assertContains('<input type="checkbox" class="markdown-task-checkbox" disabled> <span class="task-text">task</span>', $html);
    assertContains('disabled checked> <span class="task-text">done</span></li></ul>After', $html);
});

test('a quote in a quote nests', function () {
    assertContains('<blockquote>outer<blockquote>nested quote</blockquote>back</blockquote>', parseMarkdown("> outer\n>\n> > nested quote\n> back"));
});

test('escaped markers and plain lines stay text', function () {
    assertContains('<blockquote>- not a list<br>2) neither</blockquote>', parseMarkdown("> \\- not a list\n> 2\\) neither"));
    assertContains('<blockquote>plain quote<br>on two lines</blockquote>', parseMarkdown("> plain quote\n> on two lines"));
});

test('inline syntax in a quoted list item is rendered', function () {
    $html = parseMarkdown("> - item with [link](https://example.com) and `code`");
    assertContains('<li>item with <a href="https://example.com"', $html);
    assertContains('and <code>code</code></li>', $html);
});
