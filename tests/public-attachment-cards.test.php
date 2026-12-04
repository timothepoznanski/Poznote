<?php
require_once dirname(__DIR__) . '/src/markdown_parser.php';

// A public share follows the owner's "Attachment links as cards" setting, as
// the app does in the browser (js/markdown-parser.js): on,
// a link to an attachment alone on its line is drawn as a card; off, a written
// card is drawn as a plain link. Without the option nothing changes.

$md = "[Rapport \\[v2\\].pptx](/api/v1/notes/5/attachments/abc123)\n\n"
    . "Une phrase [x.pdf](/api/v1/notes/5/attachments/def) au milieu.\n\n"
    . "<a class=\"attachment-card attachment-card-pdf\" href=\"/api/v1/notes/5/attachments/ghi\">écrit.pdf</a>\n\n"
    . "```\n[c.pdf](/api/v1/notes/5/attachments/zzz)\n```\n";

test('markdown: no option leaves links and cards as written', function () use ($md) {
    $html = parseMarkdown($md);
    assertContains('<a href="/api/v1/notes/5/attachments/abc123" target="_blank" rel="noopener">Rapport [v2].pptx</a>', $html);
    assertContains('<a class="attachment-card attachment-card-pdf" href="/api/v1/notes/5/attachments/ghi">écrit.pdf</a>', $html);
});

test('markdown: setting on draws a lone attachment link as a card', function () use ($md) {
    $html = parseMarkdown($md, ['attachment_cards' => true]);
    assertContains('<div class="attachment-card-line"><a class="attachment-card attachment-card-slides" href="/api/v1/notes/5/attachments/abc123">Rapport [v2].pptx</a></div>', $html);
    assertContains('Une phrase <a href="/api/v1/notes/5/attachments/def" target="_blank" rel="noopener">x.pdf</a> au milieu.', $html);
    assertContains('[c.pdf](/api/v1/notes/5/attachments/zzz)</code>', $html);
});

test('markdown: setting off draws a written card as a link', function () use ($md) {
    $html = parseMarkdown($md, ['attachment_cards' => false]);
    assertContains('<p class="attachment-card-line-off"><a href="/api/v1/notes/5/attachments/ghi" target="_blank" rel="noopener">écrit.pdf</a></p>', $html);
    assertSame(false, str_contains($html, 'class="attachment-card '), 'no card left');
});
