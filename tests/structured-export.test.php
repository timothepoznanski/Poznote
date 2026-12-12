<?php
lib('structured-export');

// The structured export names files after titles: two notes asking for the
// same path used to overwrite each other in the archive without a word, and
// links between notes and to attachments kept pointing at ids of the
// exporting account. These pin the naming, the rewriting both ways and the
// dates, which came back shifted by the user's offset on every round trip.

test('two notes whose file names collide are both kept', function () {
    $taken = [];
    $a = poznoteExportClaimPath($taken, 'Projects/', poznoteExportFileName('Spec: v1/v2'), '.md');
    $b = poznoteExportClaimPath($taken, 'Projects/', poznoteExportFileName('Spec_ v1_v2'), '.md');
    $c = poznoteExportClaimPath($taken, 'Projects/', poznoteExportFileName('spec_ V1_V2'), '.md');
    assertSame('Projects/Spec_ v1_v2.md', $a);
    assertSame('Projects/Spec_ v1_v2 (1).md', $b);
    assertSame('Projects/spec_ V1_V2 (2).md', $c, 'compared without case');
});

test('file names: refused characters, reserved device names, empty titles', function () {
    assertSame('a_b_c', poznoteExportFileName('a/b:c'));
    assertSame('CON_', poznoteExportFileName('CON'));
    assertSame('Untitled', poznoteExportFileName(' .. '));
    assertSame(120, mb_strlen(poznoteExportFileName(str_repeat('é', 300)), 'UTF-8'));
});

test('folder directories: sibling collisions, folder export rooted at its folder', function () {
    $folders = [
        ['id' => 1, 'name' => 'Projects', 'parent_id' => null],
        ['id' => 2, 'name' => 'Alpha', 'parent_id' => 1],
        ['id' => 3, 'name' => 'alpha', 'parent_id' => 1],
        ['id' => 4, 'name' => 'Archive', 'parent_id' => null],
    ];
    $taken = [];
    $dirs = poznoteExportFolderDirs($folders, 'Work/', null, $taken);
    assertSame('Work/Projects/', $dirs[1]);
    assertSame('Work/Projects/Alpha/', $dirs[2]);
    assertSame('Work/Projects/alpha (1)/', $dirs[3]);
    assertSame('Work/Archive/', $dirs[4]);

    $taken = [];
    $only = poznoteExportFolderDirs($folders, '', 1, $taken);
    assertSame([1 => 'Projects/', 2 => 'Projects/Alpha/', 3 => 'Projects/alpha (1)/'], $only);
});

test('relative paths between files of the archive', function () {
    assertSame('../C/x.md', poznoteExportRelativePath('A/B/', 'A/C/x.md'));
    assertSame('x.md', poznoteExportRelativePath('A/', 'A/x.md'));
    assertSame('../../attachments/a.png', poznoteExportRelativePath('A/B/', 'attachments/a.png'));
    assertSame('Root.md', poznoteExportRelativePath('', 'Root.md'));
    assertSame('../', poznoteExportRelativePath('A/B/', 'A/'));
});

test('export rewrites attachments, note and folder links, embeds; leaves the rest', function () {
    $map = [
        'notes' => [3 => 'Projects/Alpha/Plan.md', 7 => 'Root note.md'],
        'folders' => [2 => 'Projects/'],
        'attachments' => ['6b15a' => 'attachments/6b15a.png', '6b15b' => 'attachments/6b15b.pdf'],
    ];
    $content = "![red](/api/v1/notes/9/attachments/6b15a)\n"
        . "See [the pdf](/api/v1/notes/9/attachments/6b15b?download=1) here.\n"
        . "<a class=\"attachment-card\" href=\"/api/v1/notes/9/attachments/6b15b\">doc.pdf</a>\n"
        . "[Plan](index.php?note=3#section-steps) and [Root](index.php?workspace=Poznote&note=7)\n"
        . "[Folder](index.php?kanban=2) [Gone](index.php?note=99) [Web](https://example.com/?note=3)\n"
        . "<div class=\"note-embed\" data-note-embed=\"3\" data-section=\"steps\"><a class=\"note-embed-link\" href=\"index.php?note=3#section-steps\">Plan › Steps</a></div>\n"
        . "Unknown /api/v1/notes/9/attachments/zzz stays.";
    $out = poznoteExportRewriteContent($content, 'Projects/Alpha/Docs/', $map);
    assertContains('![red](../../../attachments/6b15a.png)', $out);
    assertContains('[the pdf](../../../attachments/6b15b.pdf) here', $out);
    assertContains('href="../../../attachments/6b15b.pdf"', $out);
    assertContains('[Plan](../Plan.md#section-steps)', $out);
    assertContains('[Root](../../../Root%20note.md)', $out);
    assertContains('[Folder](../../)', $out);
    assertContains('[Gone](index.php?note=99)', $out, 'a note outside the export');
    assertContains('[Web](https://example.com/?note=3)', $out, 'another site');
    assertContains("\n![[Projects/Alpha/Plan#steps]]\n", $out);
    assertContains('/api/v1/notes/9/attachments/zzz stays', $out);
});

test('import turns relative links and embeds back into ids', function () {
    $notes = [
        'projects/alpha/plan.md' => ['id' => 30, 'title' => 'Plan'],
        'root note.md' => ['id' => 31, 'title' => 'Root note'],
    ];
    $folders = ['projects/' => 12];
    $content = "[Plan](../Plan.md#section-steps) [Root](../../../Root%20note.md) [Folder](../../)\n"
        . "[Other](<../Plan.md>) [Missing](../Nope.md) [Web](https://x.test/a.md) ![img](../x.png)\n"
        . "![[Projects/Alpha/Plan#steps]]";
    $out = poznoteImportRewriteLinks($content, 'Projects/Alpha/Docs/', $notes, $folders, fn($s) => 'slug-' . $s);
    assertContains('[Plan](index.php?note=30#section-steps)', $out);
    assertContains('[Root](index.php?note=31)', $out);
    assertContains('[Folder](index.php?kanban=12)', $out);
    assertContains('[Other](index.php?note=30)', $out);
    assertContains('[Missing](../Nope.md)', $out);
    assertContains('[Web](https://x.test/a.md)', $out);
    assertContains('![img](../x.png)', $out);
    assertContains('<div class="note-embed" data-note-embed="30" data-section="steps"><a class="note-embed-link" href="index.php?note=30#section-slug-steps">Plan › steps</a></div>', $out);
});

test('a path leaving the archive is not resolved', function () {
    assertSame(null, poznoteImportResolvePath('A/', '../../x.md'));
    assertSame(null, poznoteImportResolvePath('A/', '/etc/passwd'));
    assertSame('A/x.md', poznoteImportResolvePath('A/B/', '../x.md'));
});

test('dates: exported with their offset, read back to the same instant', function () {
    $exported = poznoteExportDateWithOffset('2026-12-06 19:02:44', 'Europe/Paris');
    assertSame('2026-12-06T20:02:44+01:00', $exported);
    assertSame('2026-12-06 19:02:44', poznoteImportDateToUtc($exported, 'America/New_York'));
    assertSame('2026-12-06 19:02:44', poznoteImportDateToUtc('2026-12-06T19:02:44Z', 'Europe/Paris'));
    // No offset: the user's local time (older exports, Obsidian)
    assertSame('2026-12-06 19:02:44', poznoteImportDateToUtc('2026-12-06 20:02:44', 'Europe/Paris'));
    assertSame('2026-07-01 22:00:00', poznoteImportDateToUtc('2026-07-02', 'Europe/Paris'));
    assertSame(null, poznoteImportDateToUtc('tomorrow', 'UTC'));
    assertSame(null, poznoteImportDateToUtc('', 'UTC'));
});

test('front matter scalars written with json_encode come back whole', function () {
    $title = 'Say "hi" \\ back';
    assertSame($title, poznoteFrontMatterScalar(json_encode($title, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
    assertSame("It's", poznoteFrontMatterScalar("'It''s'"));
    assertSame('plain', poznoteFrontMatterScalar('plain'));
    assertSame('[doc.pdf](../attachments/a.pdf)', poznoteFrontMatterScalar('"[doc.pdf](../attachments/a.pdf)"'));
});

test('an attachment of an export is not a note to import', function () {
    assertTrue(poznoteIsExportedAttachmentPath('attachments/6b15b5e427677.txt'));
    assertTrue(poznoteIsExportedAttachmentPath('export/attachments/6b15b5e427677.md'));
    assertFalse(poznoteIsExportedAttachmentPath('attachments/Meeting notes.md'));
});

test('an embedded block keeps its reference through an export and an import', function () {
    $exported = poznoteExportRewriteContent('<div class="note-embed" data-note-embed="7" data-section="^decision-1"><a class="note-embed-link" href="index.php?note=7">Plan › ^decision-1</a></div>', '', ['notes' => [7 => 'Projects/Plan.md']]);
    assertSame('![[Projects/Plan#^decision-1]]', $exported);
    $imported = poznoteImportRewriteLinks('![[Projects/Plan#^decision-1]]', '', ['projects/plan.md' => ['id' => 9, 'title' => 'Plan']], []);
    assertContains('data-section="^decision-1"', $imported);
    assertContains('href="index.php?note=9"', $imported);
});
