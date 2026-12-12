<?php
require_once dirname(__DIR__) . '/src/markdown_parser.php';

// A line with no marker, set in under a list item, is more text of that item
// on a line of its own (#1877): the editor shows it under the item's text, so
// the preview, a public share and the exports draw it there too, instead of
// joining it to the item with a space (#1312). js/markdown-parser.js follows
// the same rule (_mdAppendListContinuation()).

test('a continuation line goes on a line of its own in the item', function () {
    assertSame('<ul><li data-line="0">one<br>more</li><li data-line="2">two</li></ul>', parseMarkdown("- one\n  more\n- two"));
});

test('a lettered list keeps its items after a continuation line', function () {
    $html = parseMarkdown("a) Alpha\nf) Container needs to be installed\n   tttt\ng) Install minikube");
    assertContains('<li data-line="1">Container needs to be installed<br>tttt</li><li data-line="3">Install minikube</li></ol>', $html);
});

test('a line at the margin under an item still ends the list', function () {
    $html = parseMarkdown("- one\ntext");
    assertContains('<ul><li data-line="0">one</li></ul>', $html);
    assertContains('<p data-line="1">text</p>', $html);
});

test('after a nested list, the text follows the list with no break', function () {
    assertContains('<li data-line="0">one<ul><li data-line="1">sub</li></ul>after sub</li>', parseMarkdown("1. one\n   - sub\n   after sub\n2. two"));
});

test('a continuation line of a nested item stays in it', function () {
    assertContains('<ul><li data-line="1">sub<br>deeper</li></ul>', parseMarkdown("1. one\n   - sub\n     deeper\n"));
});

test('a continuation line of a task goes in the task text', function () {
    assertContains('>task<br>more</span></li></ul>', parseMarkdown("- [ ] task\n      more"));
});

test('the helper', function () {
    assertSame('<li>a<br>b</li>', markdownAppendListContinuation('<li>a</li>', 'b'));
    assertSame('<li>a<ul><li>x</li></ul>b</li>', markdownAppendListContinuation('<li>a<ul><li>x</li></ul></li>', 'b'));
    assertSame('<li class="task-list-item"><span>a<br>$1 b</span></li>', markdownAppendListContinuation('<li class="task-list-item"><span>a</span></li>', '$1 b'));
});
