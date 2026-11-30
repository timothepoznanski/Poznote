<?php
lib('account-transfer');

// Transfer to another account (2026-11-30): links between notes moved
// together follow the copies, links to what stays behind become text, and
// attachment addresses follow the note they belong to.

const AT_NOTES = [12 => 501, 13 => 502];
const AT_FOLDERS = [7 => 90];
const AT_TITLES = [44 => 'Stays home'];

test('internal link addresses are recognised', function () {
    assertSame(12, poznoteTransferLinkNoteId('index.php?note=12'));
    assertSame(12, poznoteTransferLinkNoteId('index.php?workspace=Work&note=12'));
    assertSame(12, poznoteTransferLinkNoteId('index.php?note=12&workspace=Work'));
    assertSame(12, poznoteTransferLinkNoteId('?note=12'));
    assertSame(12, poznoteTransferLinkNoteId('https://notes.example/index.php?note=12#section-intro'));
    assertSame(12, poznoteTransferLinkNoteId('index.php?workspace=W&amp;note=12'));
    assertSame(null, poznoteTransferLinkNoteId('https://example.com/?keynote=12'));
    assertSame(null, poznoteTransferLinkNoteId('index.php?note=12x'));
    assertSame(7, poznoteTransferLinkFolderId('index.php?kanban=7'));
    assertSame(null, poznoteTransferLinkFolderId('index.php?note=7'));
});

test('HTML: a link to a moved note follows its copy', function () {
    $in = '<p>See <a href="index.php?workspace=Work&amp;note=12" class="note-internal-link" data-note-id="12">Plan</a>.</p>';
    $out = poznoteTransferRewriteContent($in, 'note', AT_NOTES, AT_FOLDERS, AT_TITLES);
    assertSame('<p>See <a href="index.php?note=501" class="note-internal-link" data-note-id="501">Plan</a>.</p>', $out);
});

test('HTML: a link to a note left behind becomes its label', function () {
    $in = '<p>See <a href="index.php?note=44" class="note-internal-link"><b>Old</b> plan</a> now.</p>';
    assertSame('<p>See <b>Old</b> plan now.</p>', poznoteTransferRewriteContent($in, 'note', AT_NOTES, AT_FOLDERS, AT_TITLES));
});

test('HTML: external links and [[titles]] are untouched', function () {
    $in = '<p><a href="https://example.com/?a=1">x</a> [[Plan]] <a href="diary.php?date=2026-11-30">d</a></p>';
    assertSame($in, poznoteTransferRewriteContent($in, 'note', AT_NOTES, AT_FOLDERS, AT_TITLES));
});

test('HTML: folder links follow a moved folder, else become text', function () {
    $in = '<a href="index.php?kanban=7" class="folder-internal-link">Projects</a> <a href="index.php?kanban=8">Other</a>';
    assertSame('<a href="index.php?kanban=90" class="folder-internal-link">Projects</a> Other',
        poznoteTransferRewriteContent($in, 'note', AT_NOTES, AT_FOLDERS, AT_TITLES));
});

test('Markdown links are rewritten, images are not links', function () {
    $in = "[Plan](index.php?note=12) and [Old](index.php?note=44 \"t\") ![pic](/api/v1/notes/12/attachments/abc)";
    $out = poznoteTransferRewriteContent($in, 'markdown', AT_NOTES, AT_FOLDERS, AT_TITLES);
    assertSame("[Plan](index.php?note=501) and Old ![pic](/api/v1/notes/501/attachments/abc)", $out);
});

test('a bare address to a note left behind becomes the sender\'s title', function () {
    $out = poznoteTransferRewriteContent('Read index.php?note=44 then index.php?note=13.', 'markdown', AT_NOTES, AT_FOLDERS, AT_TITLES);
    assertSame('Read Stays home then index.php?note=502.', $out);
    $html = poznoteTransferRewriteContent('<p>https://h.example/index.php?note=99</p>', 'note', AT_NOTES, AT_FOLDERS, [99 => 'A & B']);
    assertSame('<p>A &amp; B</p>', $html);
});

test('an id rewritten once is never rewritten again', function () {
    // 12 -> 13 and 13 -> 12: a second pass would swap them back
    $out = poznoteTransferRewriteContent('[a](index.php?note=12) [b](index.php?note=13)', 'markdown', [12 => 13, 13 => 12], [], []);
    assertSame('[a](index.php?note=13) [b](index.php?note=12)', $out);
});

test('attachment addresses follow their note only when it moves', function () {
    $in = '<img src="/api/v1/notes/12/attachments/a1"><img src="/api/v1/notes/44/attachments/b2">';
    assertSame('<img src="/api/v1/notes/501/attachments/a1"><img src="/api/v1/notes/44/attachments/b2">',
        poznoteTransferRewriteContent($in, 'note', AT_NOTES, AT_FOLDERS, AT_TITLES));
});

test('task lists: links inside task texts, JSON kept valid', function () {
    $in = json_encode([['id' => 't1', 'text' => 'Do [x](index.php?note=12) see index.php?note=44', 'completed' => false]]);
    $out = json_decode(poznoteTransferRewriteContent($in, 'tasklist', AT_NOTES, AT_FOLDERS, AT_TITLES), true);
    assertSame('Do [x](index.php?note=501) see Stays home', $out[0]['text']);
    assertSame(false, $out[0]['completed']);
});

test('linked note ids are collected from every form', function () {
    $ids = poznoteTransferLinkedNoteIds('<a href="index.php?note=3" data-note-id="4">x</a> [y](?note=5)');
    sort($ids);
    assertSame([3, 4, 5], $ids);
});

test('unique names count up from (1)', function () {
    $taken = ['Inbox' => true, 'Inbox (1)' => true];
    assertSame('Inbox (2)', poznoteTransferUniqueName('Inbox', static function ($n) use ($taken) { return isset($taken[$n]); }));
    assertSame('Other', poznoteTransferUniqueName('Other', static function ($n) use ($taken) { return isset($taken[$n]); }));
});
