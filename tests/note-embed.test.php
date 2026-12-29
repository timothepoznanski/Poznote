<?php
require_once dirname(__DIR__) . '/src/markdown_parser.php';
lib('i18n', 'note-embed', 'note-paths', 'search-text');

// Embedded notes (discussion 1853): a marker line written by the slash menu
// (the note by its id) or the Obsidian form ![[Title#Section]] becomes the
// same block in both parsers (js/markdown-parser.js does the same). A public
// page fills the block only for a note the visitor could open through a
// share anyway (lib/note-embed.php).

test('the marker is rebuilt from its id, section and label alone', function () {
    $html = parseMarkdown('<div class="note-embed" data-note-embed="12" data-section="setup" onclick="x"><a class="note-embed-link" href="javascript:alert(1)">My <b>note</b></a></div>');
    assertSame('<div class="note-embed" data-note-embed="12" data-section="setup" contenteditable="false"><a class="note-embed-link" href="index.php?note=12#section-setup">My note</a></div>', trim($html));
});

test('a marker without a numeric id stays text', function () {
    $html = parseMarkdown('<div class="note-embed" data-note-embed="x"><a class="note-embed-link" href="#">A</a></div>');
    assertNotContains('<div class="note-embed"', $html);
    assertContains('&lt;div', $html);
});

test('the Obsidian form names the note by its path', function () {
    $html = parseMarkdown("![[Projects/Alpha#Set up]]");
    assertContains('<div class="note-embed" data-note-embed-path="Projects/Alpha" data-section="Set up" contenteditable="false"><span class="note-embed-link">Alpha › Set up</span></div>', $html);
    $alias = parseMarkdown("![[Alpha|the alpha note]]");
    assertContains('data-note-embed-path="Alpha"', $alias);
});

test('a file of an Obsidian vault and a line in a code block are not embeds', function () {
    assertNotContains('note-embed', parseMarkdown("![[photo.png]]"));
    assertNotContains('note-embed', parseMarkdown("```\n![[Inside code]]\n```"));
    assertNotContains('note-embed', parseMarkdown("Text ![[Alpha]] in a sentence"));
});

test('an embed is a block of its own between paragraphs', function () {
    $html = parseMarkdown("Before\n\n![[Alpha]]\n\nAfter");
    assertSame(false, str_contains($html, 'blank-line'), 'no extra blank line around the block');
    assertContains('<p data-line="0">Before</p>', $html);
    assertContains('>After</p>', $html);
});

test('the section slug follows the outline', function () {
    assertSame('etape-2-mise-en-place', poznoteSectionSlug('Étape 2 : Mise en place'));
    assertSame('setup', poznoteSectionSlug('  Setup!  '));
    assertSame('', poznoteSectionSlug('!!!'));
});

test('a section runs to the next heading of its level or above', function () {
    $html = parseMarkdown("# Top\nintro\n## Setup\nstep one\n### Detail\nmore\n## Next\nother");
    $section = poznoteNoteEmbedSection($html, 'setup');
    assertTrue($section !== null, 'section found');
    assertSame('Setup', $section['heading']);
    assertContains('step one', $section['html']);
    assertContains('Detail', $section['html']);
    assertNotContains('Next', $section['html']);
    assertNotContains('intro', $section['html']);
    // the heading's text as typed in ![[Title#Heading]]
    assertTrue(poznoteNoteEmbedSection($html, 'Set up') === null, 'a different heading');
    assertTrue(poznoteNoteEmbedSection($html, 'Setup') !== null, 'by text');
    assertTrue(poznoteNoteEmbedSection($html, 'section-setup') !== null, 'with the hash prefix');
    assertTrue(poznoteNoteEmbedSection($html, 'missing') === null, 'no such heading');
});

test('two headings of the same name are told apart by their rank', function () {
    $html = parseMarkdown("## Notes\nfirst\n## Notes\nsecond");
    $section = poznoteNoteEmbedSection($html, 'notes-2');
    assertContains('second', $section['html']);
    assertNotContains('first', $section['html']);
});

test('what lets the page take the content for its own is dropped', function () {
    $html = poznoteNoteEmbedIsolate('<p data-line="3" id="x">a</p><input type="checkbox" class="markdown-task-checkbox" data-line="4" checked>');
    assertNotContains('data-line', $html);
    assertNotContains('id="x"', $html);
    assertContains(' disabled>', $html);
});

function noteEmbedTestDb(): PDO {
    $con = new Pdo\Sqlite('sqlite::memory:');
    $con->createFunction('remove_accents', fn($text) => poznoteFoldAccents((string)$text), 1);
    $con->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $con->exec('CREATE TABLE folders (id INTEGER PRIMARY KEY, name TEXT, workspace TEXT, parent_id INTEGER)');
    $con->exec('CREATE TABLE entries (id INTEGER PRIMARY KEY, heading TEXT, entry TEXT, type TEXT, folder_id INTEGER, workspace TEXT, linked_note_id INTEGER, trash INTEGER DEFAULT 0, updated TEXT)');
    $con->exec('CREATE TABLE shared_notes (id INTEGER PRIMARY KEY, note_id INTEGER, token TEXT, password TEXT, allowed_users TEXT, access_mode TEXT, disabled INTEGER DEFAULT 0, password_exempt INTEGER DEFAULT 0)');
    $con->exec('CREATE TABLE shared_folders (id INTEGER PRIMARY KEY, folder_id INTEGER, token TEXT, password TEXT, allowed_users TEXT)');
    $con->exec("INSERT INTO folders VALUES (1, 'Shared', 'Poznote', NULL), (2, 'Sub', 'Poznote', 1), (3, 'Private', 'Poznote', NULL)");
    $con->exec("INSERT INTO entries (id, heading, entry, type, folder_id, workspace, updated) VALUES
        (10, 'Host', 'host', 'markdown', 1, 'Poznote', '2026-12-01'),
        (11, 'In sub folder', '## Steps\nDo it\n## Other\nNo', 'markdown', 2, 'Poznote', '2026-12-01'),
        (12, 'Private note', 'secret text', 'markdown', 3, 'Poznote', '2026-12-01'),
        (13, 'Own open share', 'open text', 'markdown', 3, 'Poznote', '2026-12-01'),
        (14, 'Own share with password', 'pw text', 'markdown', 3, 'Poznote', '2026-12-01'),
        (15, 'Blocked in folder', 'blocked', 'markdown', 1, 'Poznote', '2026-12-01')");
    $con->exec("INSERT INTO shared_notes (note_id, token, password, allowed_users, access_mode, disabled) VALUES
        (13, 'open-token', NULL, NULL, 'read_only', 0),
        (14, 'pw-token', 'hash', NULL, 'read_only', 0),
        (15, NULL, NULL, NULL, NULL, 1)");
    return $con;
}

test('a note is shown only when the visitor could open it through a share', function () {
    $con = noteEmbedTestDb();
    $folder = ['folder_token' => 'f-token', 'root_folder_id' => 1];
    assertSame(['folder_token' => 'f-token'], poznotePublicNoteEmbedAccess($con, 11, $folder), 'below the shared folder');
    assertSame(null, poznotePublicNoteEmbedAccess($con, 12, $folder), 'outside the shared folder');
    assertSame(null, poznotePublicNoteEmbedAccess($con, 15, $folder), 'blocked on its own');
    assertSame(['token' => 'open-token'], poznotePublicNoteEmbedAccess($con, 13, []), 'its own open share');
    assertSame(null, poznotePublicNoteEmbedAccess($con, 14, []), 'its own share asks for a password');
    assertSame(null, poznotePublicNoteEmbedAccess($con, 11, []), 'no folder share on this page');
    assertSame(null, poznotePublicNoteEmbedAccess($con, 11, $folder + ['age_cutoff' => '2026-12-02']), 'older than the folder share shows');
});

test('an embedded note keeps the protection of the folder it sits in', function () {
    $_SESSION = [];
    $con = noteEmbedTestDb();
    $folder = ['folder_token' => 'f-token', 'root_folder_id' => 1];
    $con->exec("INSERT INTO shared_folders (folder_id, token, password) VALUES (2, 'sub-token', 'sub-hash'), (3, 'private-token', 'private-hash')");
    assertSame(null, poznotePublicNoteEmbedAccess($con, 11, $folder), 'a subfolder with a password, through the folder above');
    assertSame(null, poznotePublicNoteEmbedAccess($con, 13, []), 'an open link of its own, in a folder with a password');
    poznoteRememberShareUnlock('public_folder_auth_sub-token', 'sub-hash');
    assertSame(['folder_token' => 'f-token'], poznotePublicNoteEmbedAccess($con, 11, $folder), 'once the visitor typed it');
    $_SESSION = [];
});

test('a page kept to its workspace shows no note of another one', function () {
    $con = noteEmbedTestDb();
    $con->exec("UPDATE entries SET workspace = 'Other' WHERE id = 13");
    assertSame(null, poznotePublicNoteEmbedAccess($con, 13, ['only_workspace' => 'Poznote']));
    assertSame(['token' => 'open-token'], poznotePublicNoteEmbedAccess($con, 13, ['only_workspace' => 'Other']));
});

test('a visitor who may edit a note cannot read others by embedding them', function () {
    $con = noteEmbedTestDb();
    $marker = fn (int $id, string $section = ''): string => '<div class="note-embed" data-note-embed="' . $id . '"' . ($section !== '' ? ' data-section="' . $section . '"' : '') . '><a class="note-embed-link" href="index.php?note=' . $id . '">x</a></div>';
    $refused = fn (string $before, string $after, array $context = []): bool => poznoteVisitorEmbedsRefused($con, $before, $after, $context + ['workspace' => 'Poznote']);

    assertSame(true, $refused('hello', "hello\n\n" . $marker(13)), 'a note with an open link the visitor was not given');
    assertSame(true, $refused('hello', "hello\n\n" . $marker(12)), 'a private note');
    assertSame(true, $refused('hello', "hello\n\n![[Own open share]]"), 'the Obsidian form');
    assertSame(false, $refused('hello', 'hello world'), 'ordinary text');
    assertSame(false, $refused('hello', "```\n" . $marker(13) . "\n```"), 'shown as code, it embeds nothing');

    $owners = "intro\n\n" . $marker(13, 'part');
    assertSame(false, $refused($owners, "new intro\n\n" . $marker(13, 'part') . "\n\nend"), 'what the owner embedded stays');
    assertSame(true, $refused($owners, "intro\n\n" . $marker(13)), 'one section does not open the whole note');
    assertSame(true, $refused("```\n" . $marker(13) . "\n```", $marker(13)), 'taken out of a code block');

    $folder = ['folder_token' => 'f-token', 'root_folder_id' => 1];
    assertSame(false, $refused('hello', $marker(11), $folder), 'a note of the folder the visitor came through');
    assertSame(true, $refused('hello', $marker(13), $folder), 'a note outside of it');
});

test('the public page fills what it may show and names nothing else', function () {
    $con = noteEmbedTestDb();
    $context = ['lang' => 'en', 'host_note_id' => 10, 'workspace' => 'Poznote', 'folder_token' => 'f-token', 'root_folder_id' => 1, 'base_url' => ''];
    $html = poznotePublicRenderNoteEmbeds($con, parseMarkdown('<div class="note-embed" data-note-embed="11" data-section="steps"><a class="note-embed-link" href="index.php?note=11">x</a></div>'), $context);
    assertContains('class="note-embed-title" href="/public_note.php?id=11&amp;folder_token=f-token">In sub folder</a>', $html);
    assertContains('Do it', $html);
    assertNotContains('Other', $html);

    $private = poznotePublicRenderNoteEmbeds($con, parseMarkdown('<div class="note-embed" data-note-embed="12"><a class="note-embed-link" href="index.php?note=12">Private note</a></div>'), $context);
    assertNotContains('secret', $private);
    assertNotContains('Private note', $private);
    assertContains('note-embed-message', $private);

    $self = poznotePublicRenderNoteEmbeds($con, parseMarkdown('<div class="note-embed" data-note-embed="10"><a class="note-embed-link" href="index.php?note=10">Host</a></div>'), $context);
    assertNotContains('note-embed-title', $self, 'a note never shows itself');
});

test('an embedded note addresses its files through the share that shows it', function () {
    $html = poznoteNoteEmbedRewriteAttachments('<img src="/api/v1/notes/13/attachments/abc"><a href="/api/v1/notes/99/attachments/zz">x</a>', 13, 13, ['token' => 'open-token'], '');
    assertContains('src="/api/v1/notes/13/attachments/abc?token=open-token"', $html);
    assertContains('href="/api/v1/notes/99/attachments/zz"', $html, 'another note\'s file is left alone');
});

// Block references (" ^id" at the end of a block, "^id" on a line of its
// own after a table, a code block, a quote or a list), the Obsidian syntax

test('a block reference becomes an empty anchor, its marker is not shown', function () {
    $html = parseMarkdown("The decision we took. ^decision-1\n\n- first ^item-a\n- second");
    assertContains('<p data-line="0">The decision we took.<span class="md-block-id" data-block-id="decision-1"></span></p>', $html);
    assertContains('<li data-line="2">first<span class="md-block-id" data-block-id="item-a"></span></li>', $html);
    assertNotContains('^', $html);
});

test('a reference on a line of its own takes no room', function () {
    $html = parseMarkdown("| a | b |\n|---|---|\n| 1 | 2 |\n\n^table-1\n\nAfter");
    assertContains('<div class="md-block-id-line" data-block-id="table-1" data-line="4" hidden></div>', $html);
    assertNotContains('blank-line', $html);
});

test('what is not a block reference stays text', function () {
    assertContains('Head ^h1</h1>', parseMarkdown('# Head ^h1'));
    assertContains('2 ^10', parseMarkdown('Value 2 ^10'));
    assertContains('code ^c1', parseMarkdown("```\ncode ^c1\n```"));
    assertContains('^esc', parseMarkdown('\\^esc'));
    assertContains('a ^b in the middle', parseMarkdown('a ^b in the middle'));
    assertNotContains('md-block-id', parseMarkdown('| a | b | ^row'));
});

test('a block reference is kept in a task line\'s editable text', function () {
    $html = parseMarkdown("- [ ] call the vendor ^task-1");
    assertContains('data-block-id="task-1"', $html);
});

test('an embed of a block has no section hash in its fallback link', function () {
    $html = parseMarkdown('<div class="note-embed" data-note-embed="12" data-section="^decision-1"><a class="note-embed-link" href="#">A</a></div>');
    assertContains('data-section="^decision-1"', $html);
    assertContains('href="index.php?note=12"', $html);
});

test('the block a reference names is taken out of the note', function () {
    $html = parseMarkdown("Intro paragraph.\n\nThe decision we took,\nand why. ^decision-1\n\nLater text.");
    $block = poznoteNoteEmbedBlock($html, 'decision-1');
    assertTrue($block !== null, 'block found');
    assertContains('The decision we took,', $block);
    assertContains('and why.', $block);
    assertNotContains('Intro', $block);
    assertNotContains('Later', $block);
    assertTrue(poznoteNoteEmbedBlock($html, 'missing') === null, 'unknown id');
});

test('a list item comes in its list, numbered as it was', function () {
    $html = parseMarkdown("1. one\n2. two\n3. three ^step-3\n4. four");
    $block = poznoteNoteEmbedBlock($html, 'step-3');
    assertTrue($block !== null, 'item found');
    assertContains('<ol', $block);
    assertContains('start="3"', $block);
    assertContains('counter-reset: item 2;', $block);
    assertContains('three', $block);
    assertNotContains('two', $block);
    assertNotContains('four', $block);
});

test('a reference on its own line names the block above it', function () {
    $html = parseMarkdown("Before.\n\n| a | b |\n|---|---|\n| 1 | 2 |\n\n^table-1\n\nAfter.");
    $block = poznoteNoteEmbedBlock($html, 'table-1');
    assertTrue($block !== null, 'table found');
    assertContains('<table', $block);
    assertNotContains('Before', $block);
    $code = parseMarkdown("Text.\n\n```bash\nmake deploy\n```\n\n^deploy-cmd");
    $codeBlock = poznoteNoteEmbedBlock($code, 'deploy-cmd');
    assertTrue($codeBlock !== null, 'code block found');
    assertContains('make deploy', $codeBlock);
    assertNotContains('Text.', $codeBlock);
});

test('two blocks with one reference name nothing', function () {
    $html = parseMarkdown("First. ^dup-1\n\nSecond. ^dup-1");
    assertTrue(poznoteNoteEmbedBlock($html, 'dup-1') === null, 'duplicate refused');
});
