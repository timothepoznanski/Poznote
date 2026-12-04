<?php
require_once dirname(__DIR__) . '/src/lib/html-note-migration.php';

// The Poznote 7.0 upgrade (src/lib/html-note-migration.php): every rich-text
// note of an account becomes a Markdown note, its original HTML kept aside,
// its snapshots converted with it, and nothing else touched.

function htmlMigrationTestAccount(): array
{
    $dir = sys_get_temp_dir() . '/poznote-html-migration-' . bin2hex(random_bytes(4));
    mkdir($dir . '/entries', 0755, true);
    mkdir($dir . '/snapshots/1', 0755, true);
    $con = new PDO('sqlite::memory:');
    $con->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $con->exec('CREATE TABLE entries (id INTEGER PRIMARY KEY, heading TEXT, entry TEXT, attachments TEXT, type TEXT, updated TEXT)');
    return [$con, $dir];
}

function htmlMigrationTestCleanup(string $dir): void
{
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}

test('html migration: rich-text notes become Markdown, the rest is left alone', function () {
    [$con, $dir] = htmlMigrationTestAccount();
    try {
        $html = '<h2>Plan</h2><ul class="checklist"><li class="checklist-item"><input type="checkbox" class="checklist-checkbox"><span class="checklist-text">buy</span></li></ul>';
        file_put_contents($dir . '/entries/1.html', $html);
        file_put_contents($dir . '/entries/4.md', "# kept\n");
        file_put_contents($dir . '/snapshots/1/2026-11-01.html', '<p>old <b>draft</b></p>');
        file_put_contents($dir . '/snapshots/1/2026-11-01.meta.json', '{"type":"note","origin":"manual"}');
        $insert = $con->prepare('INSERT INTO entries (id, heading, entry, attachments, type, updated) VALUES (?, ?, ?, ?, ?, ?)');
        $insert->execute([1, 'Plan', $html, null, 'note', '2026-01-02 03:04:05']);
        // No file, an empty type: the content column is the note
        $insert->execute([2, 'Old', '<p>only <i>in</i> the column</p>', null, '', '2025-05-05 05:05:05']);
        $insert->execute([3, 'List', '[]', null, 'tasklist', '2026-01-01 00:00:00']);
        $insert->execute([4, 'Doc', "# kept\n", null, 'markdown', '2026-01-01 00:00:00']);

        $stats = poznoteMigrateHtmlNotes($con, $dir, static function (): void {});
        assertSame(2, $stats['converted'], 'converted');
        assertSame(0, $stats['failed'], 'failed');
        assertSame(1, $stats['snapshots'], 'snapshots');

        $rows = $con->query('SELECT id, type, entry, updated FROM entries ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        assertSame('markdown', $rows[0]['type']);
        assertSame("## Plan\n\n- [ ] buy", $rows[0]['entry']);
        assertSame('2026-01-02 03:04:05', $rows[0]['updated'], 'the date does not move');
        assertSame("## Plan\n\n- [ ] buy", file_get_contents($dir . '/entries/1.md'));
        assertFalse(is_file($dir . '/entries/1.html'), 'the .html file is removed');
        assertSame($html, file_get_contents($dir . '/pre-7.0-html/1.html'), 'the original is kept');

        assertSame('markdown', $rows[1]['type']);
        assertSame('only *in* the column', $rows[1]['entry']);
        assertSame('tasklist', $rows[2]['type']);
        assertSame('[]', $rows[2]['entry']);
        assertSame("# kept\n", $rows[3]['entry']);

        assertSame('old **draft**', file_get_contents($dir . '/snapshots/1/2026-11-01.md'));
        assertFalse(is_file($dir . '/snapshots/1/2026-11-01.html'));
        $meta = json_decode(file_get_contents($dir . '/snapshots/1/2026-11-01.meta.json'), true);
        assertSame('markdown', $meta['type']);

        $report = json_decode(file_get_contents($dir . '/pre-7.0-html/report.json'), true);
        assertSame('Plan', $report['notes']['1']['title']);

        // A second run finds nothing to do
        $again = poznoteMigrateHtmlNotes($con, $dir, static function (): void {});
        assertSame(0, $again['converted']);
    } finally {
        htmlMigrationTestCleanup($dir);
    }
});

test('html migration: a drawing saved as a rich-text note becomes an Excalidraw note', function () {
    [$con, $dir] = htmlMigrationTestAccount();
    try {
        $drawing = '<div class="excalidraw-note"><img src="/api/v1/notes/7/attachments/p" alt="drawing"><div class="excalidraw-data" style="display:none">{&quot;type&quot;:&quot;excalidraw&quot;,&quot;elements&quot;:[]}</div></div>';
        file_put_contents($dir . '/entries/7.html', $drawing);
        $con->prepare('INSERT INTO entries (id, heading, entry, type) VALUES (7, ?, ?, ?)')->execute(['Sketch', $drawing, 'note']);
        $stats = poznoteMigrateHtmlNotes($con, $dir, static function (): void {});
        assertSame(1, $stats['retyped']);
        assertSame(0, $stats['converted']);
        assertSame('excalidraw', $con->query('SELECT type FROM entries WHERE id = 7')->fetchColumn());
        assertTrue(is_file($dir . '/entries/7.html'), 'the drawing keeps its file');
    } finally {
        htmlMigrationTestCleanup($dir);
    }
});

test('html migration: old .html snapshots of a note already in Markdown are converted too', function () {
    [$con, $dir] = htmlMigrationTestAccount();
    try {
        mkdir($dir . '/snapshots/5', 0755, true);
        file_put_contents($dir . '/snapshots/5/2026-10-01.html', '<p>before <i>convert</i></p>');
        file_put_contents($dir . '/snapshots/1/2026-10-01.html', '<p>a task list keeps its file</p>');
        $insert = $con->prepare('INSERT INTO entries (id, heading, entry, type) VALUES (?, ?, ?, ?)');
        $insert->execute([5, 'Converted in 6.x', "now *Markdown*", 'markdown']);
        $insert->execute([1, 'List', '[]', 'tasklist']);
        $stats = poznoteMigrateHtmlNotes($con, $dir, static function (): void {});
        assertSame(1, $stats['snapshots']);
        assertSame('before *convert*', file_get_contents($dir . '/snapshots/5/2026-10-01.md'));
        assertFalse(is_file($dir . '/snapshots/5/2026-10-01.html'));
        assertTrue(is_file($dir . '/snapshots/1/2026-10-01.html'), 'another note type keeps its snapshot');
    } finally {
        htmlMigrationTestCleanup($dir);
    }
});

test('html content detection: HTML is told from Markdown that contains tags', function () {
    assertTrue(poznoteContentLooksLikeHtml('<p>Hello <b>you</b></p>'));
    assertTrue(poznoteContentLooksLikeHtml('<!DOCTYPE html><html><body>x</body></html>'));
    assertTrue(poznoteContentLooksLikeHtml("<div>a</div>\n<div>b</div>"));
    assertFalse(poznoteContentLooksLikeHtml('# Title'));
    assertFalse(poznoteContentLooksLikeHtml('Plain text'));
    assertFalse(poznoteContentLooksLikeHtml("<p align=\"center\">x</p>\n\n- item"));
    assertFalse(poznoteContentLooksLikeHtml("<details>\n<summary>t</summary>\n\nbody\n</details>\n\n## Next"));
    assertFalse(poznoteContentLooksLikeHtml('<span style="color: red">red</span>'));
});

test('html content detection: what a Markdown note writes as HTML is never taken for HTML', function () {
    // An aligned line is Markdown (js/markdown-parser.js). Taken for HTML,
    // the note went through the converter at every save: paragraphs merged,
    // syntax escaped.
    assertFalse(poznoteContentLooksLikeHtml("<p align=\"center\">Title</p>\n\nPara one\nline two\n\nPara **two** and [link](x)"));
    assertFalse(poznoteContentLooksLikeHtml("<p align=\"center\">First</p>\n\n<p align=\"right\">Second</p>\n\nThird"));
    assertFalse(poznoteContentLooksLikeHtml("<span style=\"color: red\">Hi</span> there\n\n   <p align='right'>x</p>  \n\nend"));
    assertFalse(poznoteContentLooksLikeHtml('<div class="tasklist-embed" data-task-embed="12"><a class="tasklist-embed-link" href="index.php?note=12">List</a></div>' . "\n\nSome text"));
    assertFalse(poznoteContentLooksLikeHtml('<div class="excalidraw-container" id="d1" data-excalidraw="{&quot;a&quot;:1}"><img src="x.png"></div>' . "\n\nSome text"));
    // The same tags in real HTML still count
    assertTrue(poznoteContentLooksLikeHtml('<p align="center">Title</p><div>Body</div>'));
    assertTrue(poznoteContentLooksLikeHtml("<p align=\"center\">Title</p>\n<p>Body</p>"));
    assertTrue(poznoteContentLooksLikeHtml('<div class="tasklist-embed" data-task-embed="12"></div><p>Body</p>'));
});

test('html content detection: the editor of a page loaded before 7.0 is read more widely', function () {
    // Chrome leaves the first typed line bare
    assertFalse(poznoteContentLooksLikeHtml('Hello<div><br></div><div>X</div>'));
    assertTrue(poznoteContentLooksLikeHtml('Hello<div><br></div><div>X</div>', true));
    assertTrue(poznoteContentLooksLikeHtml('Intro <br><br> see <b>this</b>', true));
    // That page may also have reloaded the note as Markdown since
    assertFalse(poznoteContentLooksLikeHtml("Hello\n\n<p align=\"center\">x</p>\n\n<span style=\"color: red\">red</span> and <u>u</u><br>end", true));
    assertFalse(poznoteContentLooksLikeHtml("Hello<div>x</div>\n\n- item", true));
    assertFalse(poznoteContentLooksLikeHtml('Plain text', true));
});

test('html content detection: a declared format is read from the request', function () {
    assertTrue(poznoteContentIsDeclaredMarkdown(['content_format' => 'markdown']));
    assertTrue(poznoteContentIsDeclaredMarkdown(['content_format' => ' Markdown ']));
    assertFalse(poznoteContentIsDeclaredMarkdown(['content_format' => 'html']));
    assertFalse(poznoteContentIsDeclaredMarkdown(['content_format' => ['markdown']]));
    assertFalse(poznoteContentIsDeclaredMarkdown([]));
    assertFalse(poznoteContentIsDeclaredMarkdown(null));
    assertFalse(poznoteContentIsDeclaredMarkdown('markdown'));
    // No editor session, or a declared format: not the old editor
    assertFalse(poznoteSaveComesFromPre7Editor([], '', 5));
    assertFalse(poznoteSaveComesFromPre7Editor(['content_format' => 'markdown'], 'session', 5));
});

test('note types: a former rich-text type becomes markdown, an unknown one is refused', function () {
    assertSame('markdown', poznoteNormalizeNoteType(null));
    assertSame('markdown', poznoteNormalizeNoteType(''));
    assertSame('markdown', poznoteNormalizeNoteType('note'));
    assertSame('markdown', poznoteNormalizeNoteType('HTML'));
    assertSame('tasklist', poznoteNormalizeNoteType('tasklist'));
    assertSame('excalidraw', poznoteNormalizeNoteType(' Excalidraw '));
    assertSame('linked', poznoteNormalizeNoteType('linked'));
    assertSame(null, poznoteNormalizeNoteType('rich'));
});

test('excalidraw detection: a drawing note, not a note with an embedded diagram', function () {
    $drawing = '<div class="excalidraw-container" contenteditable="false"><img src="/api/v1/notes/5/attachments/a1" alt="Excalidraw diagram" data-is-excalidraw="true"><div class="excalidraw-data" style="display: none;">{&quot;elements&quot;:[]}</div></div>';
    assertTrue(poznoteHtmlIsExcalidrawNote($drawing), 'container + data div (7.0 drawing file)');
    assertTrue(poznoteHtmlIsExcalidrawNote('<div class="excalidraw-data">{"elements":[]}</div>'), 'data div alone (old editor)');
    $embedded = '<p>Intro</p><div class="excalidraw-container" id="d1" data-diagram-id="d1" data-excalidraw="{&quot;elements&quot;:[]}"><img src="/api/v1/notes/5/attachments/a2"></div>';
    assertFalse(poznoteHtmlIsExcalidrawNote($embedded), 'a diagram embedded in a text note');
    assertFalse(poznoteHtmlIsExcalidrawNote('<p>text about excalidraw-data</p>'));
});

test('html migration: a note that cannot be written stays as it was and is converted on the next run', function () {
    [$con, $dir] = htmlMigrationTestAccount();
    try {
        file_put_contents($dir . '/entries/1.html', '<p>first</p>');
        file_put_contents($dir . '/entries/2.html', '<p>second</p>');
        $insert = $con->prepare('INSERT INTO entries (id, heading, entry, attachments, type, updated) VALUES (?, ?, ?, ?, ?, ?)');
        $insert->execute([1, 'One', '<p>first</p>', null, 'note', '2026-01-01 00:00:00']);
        $insert->execute([2, 'Two', '<p>second</p>', null, 'note', '2026-01-01 00:00:00']);
        // Something in the way of note 1's Markdown file
        mkdir($dir . '/entries/1.md');

        $stats = poznoteMigrateHtmlNotes($con, $dir, static function (string $message): void {});
        assertSame(1, $stats['failed'], 'failed');
        assertSame(1, $stats['converted'], 'the other note is converted all the same');
        assertSame('note', $con->query('SELECT type FROM entries WHERE id = 1')->fetchColumn(), 'the row is untouched');
        assertSame('<p>first</p>', file_get_contents($dir . '/entries/1.html'), 'so is its file');
        assertSame('markdown', $con->query('SELECT type FROM entries WHERE id = 2')->fetchColumn());

        rmdir($dir . '/entries/1.md');
        $stats = poznoteMigrateHtmlNotes($con, $dir, static function (string $message): void {});
        assertSame(0, $stats['failed']);
        assertSame(1, $stats['converted']);
        assertSame('first', file_get_contents($dir . '/entries/1.md'));
        assertFalse(is_file($dir . '/entries/1.html'));
    } finally {
        htmlMigrationTestCleanup($dir);
    }
});
