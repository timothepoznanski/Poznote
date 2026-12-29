<?php
lib('note-sort');

/** Sorts rows with one mode and returns the headings, as the sidebar would. */
function sortedHeadings(string $mode, array $rows): array
{
    usort($rows, function ($a, $b) use ($mode) {
        return poznoteCompareNotes($mode, $a, $b);
    });
    return array_column($rows, 'heading');
}

/** Same for folders. */
function sortedFolderNames(string $mode, array $rows): array
{
    usort($rows, function ($a, $b) use ($mode) {
        return poznoteCompareFolders($mode, $a, $b);
    });
    return array_column($rows, 'name');
}

test('the button walks every mode and comes back to the first', function () {
    $modes = poznoteNoteSortModes();
    assertSame(['heading_asc', 'updated_desc', 'updated_folders_desc', 'created_desc', 'manual'], $modes);

    $seen = [];
    $mode = $modes[0];
    for ($i = 0; $i < count($modes); $i++) {
        $seen[] = $mode;
        $mode = poznoteNextNoteSort($mode);
    }
    assertSame($modes, $seen);
    assertSame('heading_asc', $mode, 'the cycle closes');
});

test('an unknown, empty or non-string value reads as the default mode', function () {
    assertSame('updated_desc', POZNOTE_NOTE_SORT_DEFAULT);
    assertSame('updated_desc', poznoteNormalizeNoteSort('alphabet'));
    assertSame('updated_desc', poznoteNormalizeNoteSort(''));
    assertSame('updated_desc', poznoteNormalizeNoteSort(null));
    assertSame('updated_desc', poznoteNormalizeNoteSort(false));
    assertSame('manual', poznoteNormalizeNoteSort('  manual  '));
    // An unknown mode still walks to the mode after the default
    assertSame('updated_folders_desc', poznoteNextNoteSort('alphabet'));
});

test('every mode has an icon and a label', function () {
    foreach (poznoteNoteSortModes() as $mode) {
        assertTrue(strpos(poznoteNoteSortIcon($mode), 'lucide-') === 0, $mode . ' icon');
        [$key, $fallback] = poznoteNoteSortLabel($mode);
        assertTrue(strpos($key, 'sort.modes.') === 0, $mode . ' label key');
        assertTrue($fallback !== '', $mode . ' label fallback');
    }
});

test('the icon of every mode is defined and keeps the shared arrow', function () {
    // One control, not five: the button changes the mark on the right of the
    // glyph and never the down arrow on its left (#1442). A class that no
    // longer exists in lucide.css would leave an empty square in the sidebar.
    $lucide = (string)file_get_contents(__DIR__ . '/../src/public/css/lucide.css');
    foreach (poznoteNoteSortModes() as $mode) {
        $icon = poznoteNoteSortIcon($mode);
        $pattern = '/\\.' . preg_quote($icon, '/') . ' \\{\\s*-webkit-mask-image: url\\("data:image\\/svg\\+xml,([^"]*)"\\)/';
        $matches = [];
        assertTrue(preg_match($pattern, $lucide, $matches) === 1, $icon . ' is defined in lucide.css');
        $svg = rawurldecode($matches[1] ?? '');
        assertContains('m3 16 4 4 4-4', $svg, $mode . ' keeps the shared arrow head');
        assertContains('M7 20V4', $svg, $mode . ' keeps the shared arrow stem');
    }
});

test('notes: name is natural and case-insensitive, dates are newest first', function () {
    $rows = [
        ['id' => 1, 'heading' => 'Note 10', 'created' => '2026-01-03', 'updated' => '2026-02-01'],
        ['id' => 2, 'heading' => 'note 9', 'created' => '2026-01-02', 'updated' => '2026-02-03'],
        ['id' => 3, 'heading' => 'Alpha', 'created' => '2026-01-01', 'updated' => '2026-02-02'],
    ];

    assertSame(['Alpha', 'note 9', 'Note 10'], sortedHeadings('heading_asc', $rows));
    assertSame(['note 9', 'Alpha', 'Note 10'], sortedHeadings('updated_desc', $rows));
    assertSame(['Note 10', 'note 9', 'Alpha'], sortedHeadings('created_desc', $rows));
});

test('notes: Custom shows what was never placed first, newest change first', function () {
    $rows = [
        ['id' => 1, 'heading' => 'placed second', 'updated' => '2026-01-01', 'display_order' => 2],
        ['id' => 2, 'heading' => 'fresh', 'updated' => '2026-03-01', 'display_order' => 0],
        ['id' => 3, 'heading' => 'placed first', 'updated' => '2026-01-02', 'display_order' => 1],
        ['id' => 4, 'heading' => 'older, unplaced', 'updated' => '2026-02-01', 'display_order' => 0],
    ];

    assertSame(
        ['fresh', 'older, unplaced', 'placed first', 'placed second'],
        sortedHeadings('manual', $rows)
    );
});

test('notes: equal keys break on the id, so a list never shuffles', function () {
    $rows = [
        ['id' => 7, 'heading' => 'same', 'created' => '2026-01-01', 'updated' => '2026-01-01', 'type' => 'markdown'],
        ['id' => 3, 'heading' => 'same', 'created' => '2026-01-01', 'updated' => '2026-01-01', 'type' => 'markdown'],
    ];

    foreach (poznoteNoteSortModes() as $mode) {
        $first = sortedHeadings($mode, $rows);
        assertSame($first, sortedHeadings($mode, array_reverse($rows)), $mode . ' is total');
    }
});

test('folders: only Custom reads the hand-set positions', function () {
    $rows = [
        ['id' => 1, 'name' => 'zeta', 'created' => '2026-01-03', 'display_order' => 0],
        ['id' => 2, 'name' => 'Alpha', 'created' => '2026-01-01', 'display_order' => 0],
        ['id' => 3, 'name' => 'Pinned', 'created' => '2026-01-02', 'display_order' => 2],
        ['id' => 4, 'name' => 'First', 'created' => '2026-01-04', 'display_order' => 1],
    ];

    assertSame(['Alpha', 'First', 'Pinned', 'zeta'], sortedFolderNames('heading_asc', $rows));
    // No 'updated' column on a folder: both date modes fall back on 'created'
    assertSame(['First', 'zeta', 'Pinned', 'Alpha'], sortedFolderNames('created_desc', $rows));
    assertSame(['First', 'zeta', 'Pinned', 'Alpha'], sortedFolderNames('updated_desc', $rows));
    assertSame(['First', 'Pinned', 'Alpha', 'zeta'], sortedFolderNames('manual', $rows));
});

test('folders: Date modified (notes and folders) puts the last worked-in folder first', function () {
    $latest = poznoteFolderLatestUpdates(
        [1 => null, 2 => 1, 3 => null, 4 => null, 5 => 6, 6 => 5],
        [2 => '2026-05-01', 1 => '2026-01-01', 3 => '2026-04-01', 5 => '2026-01-01', 99 => '2026-09-01']
    );
    assertSame('2026-05-01', $latest[1], 'a subfolder brings its parent up');
    assertSame('2026-01-01', $latest[6], 'a parent loop ends');
    assertSame(false, isset($latest[4]) || isset($latest[99]));

    $rows = [
        ['id' => 3, 'name' => 'c', 'created' => '2026-04-20', 'latest_updated' => $latest[3]],
        ['id' => 1, 'name' => 'a', 'created' => '2026-01-01', 'latest_updated' => $latest[1]],
        ['id' => 4, 'name' => 'new and empty', 'created' => '2026-06-01', 'latest_updated' => ''],
    ];
    assertSame(['new and empty', 'a', 'c'], sortedFolderNames('updated_folders_desc', $rows));
});

test('a mode change never touches the saved positions', function () {
    $rows = [
        ['id' => 1, 'heading' => 'b', 'updated' => '2026-01-01', 'display_order' => 2],
        ['id' => 2, 'heading' => 'a', 'updated' => '2026-01-02', 'display_order' => 1],
    ];
    $arranged = sortedHeadings('manual', $rows);

    // Leaving Custom for any other mode and coming back gives the same list:
    // the comparators are pure, the display_order values are untouched.
    foreach (poznoteNoteSortModes() as $mode) {
        sortedHeadings($mode, $rows);
    }
    assertSame($arranged, sortedHeadings('manual', $rows));
    assertSame(['a', 'b'], $arranged, 'display_order 1 then 2, not the newest change');
});

test('the dashboard shares the placed-order rule on its own column', function () {
    $rows = [
        ['id' => 1, 'heading' => 'second', 'updated' => '2026-01-01', 'dashboard_order' => 2],
        ['id' => 2, 'heading' => 'first', 'updated' => '2026-01-02', 'dashboard_order' => 1],
        ['id' => 3, 'heading' => 'unplaced', 'updated' => '2026-03-01', 'dashboard_order' => 0],
    ];
    usort($rows, function ($a, $b) {
        return poznoteComparePlacedOrder($a, $b, 'dashboard_order');
    });

    assertSame(['unplaced', 'first', 'second'], array_column($rows, 'heading'));
});

test('the removed type mode reads as Name', function () {
    assertSame('heading_asc', poznoteNormalizeNoteSort('type_asc'));
    assertSame('heading_asc', poznoteNormalizeFavoritesSort('type_asc'));
});

test('Favorites has its own order, by name unless set, and no Custom', function () {
    assertSame('heading_asc', POZNOTE_FAVORITES_SORT_DEFAULT);
    assertSame(['heading_asc', 'updated_desc', 'created_desc'], poznoteFavoritesSortModes());
    assertSame('created_desc', poznoteNormalizeFavoritesSort(' created_desc '));
    assertSame('heading_asc', poznoteNormalizeFavoritesSort('manual'));
    assertSame('heading_asc', poznoteNormalizeFavoritesSort(''));
    assertSame('heading_asc', poznoteNormalizeFavoritesSort(null));
});

/** The tree the two tests below read: A holds a subfolder and notes, B is empty of folders. */
function treePositionNames(string $mode, bool $notesBeforeFolders): array
{
    $folders = [
        ['id' => 1, 'parent_id' => null, 'name' => 'A', 'created' => '2026-01-01', 'display_order' => 2],
        ['id' => 2, 'parent_id' => null, 'name' => 'B', 'created' => '2026-01-03', 'display_order' => 1],
        ['id' => 3, 'parent_id' => 1, 'name' => 'A/sub', 'created' => '2026-01-02', 'display_order' => 1],
    ];
    $notes = [
        ['id' => 10, 'folder_id' => 1, 'heading' => 'Note 10', 'created' => '2026-02-01', 'updated' => '2026-03-01', 'display_order' => 2],
        ['id' => 11, 'folder_id' => 1, 'heading' => 'Note 9', 'created' => '2026-02-02', 'updated' => '2026-02-20', 'display_order' => 1],
        ['id' => 12, 'folder_id' => 3, 'heading' => 'In sub', 'created' => '2026-02-01', 'updated' => '2026-02-01', 'display_order' => 0],
        ['id' => 13, 'folder_id' => null, 'heading' => 'Root', 'created' => '2026-02-01', 'updated' => '2026-02-01', 'display_order' => 0],
        // Its folder is not among the rows: at the root
        ['id' => 14, 'folder_id' => 99, 'heading' => 'Stray', 'created' => '2026-01-01', 'updated' => '2026-01-01', 'display_order' => 0],
    ];
    $positions = poznoteTreePositions($folders, $notes, $mode, $notesBeforeFolders);
    $names = [];
    foreach ($folders as $folder) {
        $names[$positions['folders'][$folder['id']]] = $folder['name'];
    }
    foreach ($notes as $note) {
        $names[$positions['notes'][$note['id']]] = $note['heading'];
    }
    ksort($names);
    return array_values($names);
}

test('tree positions read the tree from top to bottom', function () {
    assertSame(['A', 'A/sub', 'In sub', 'Note 9', 'Note 10', 'B', 'Root', 'Stray'], treePositionNames('heading_asc', false));
    assertSame(['B', 'A', 'A/sub', 'In sub', 'Note 10', 'Note 9', 'Root', 'Stray'], treePositionNames('updated_desc', false));
    assertSame(['Root', 'Stray', 'B', 'A', 'Note 10', 'Note 9', 'A/sub', 'In sub'], treePositionNames('updated_desc', true));
    assertSame(['Root', 'Stray', 'B', 'A', 'Note 9', 'Note 10', 'A/sub', 'In sub'], treePositionNames('manual', true));
});

test('folders whose parents loop still get a position', function () {
    $positions = poznoteTreePositions([
        ['id' => 1, 'parent_id' => 2, 'name' => 'A'],
        ['id' => 2, 'parent_id' => 1, 'name' => 'B'],
        ['id' => 3, 'parent_id' => null, 'name' => 'C'],
    ], [['id' => 10, 'folder_id' => 2, 'heading' => 'N']], 'heading_asc', false);
    assertSame([3 => 0, 1 => 1, 2 => 2], $positions['folders']);
    assertSame([10 => 3], $positions['notes']);
});

test('notes come before the subfolders only when set so, and never by name', function () {
    assertSame(false, poznoteTreeNotesBeforeFolders('updated_desc', '1'));
    assertSame(false, poznoteTreeNotesBeforeFolders('updated_desc', null));
    assertSame(true, poznoteTreeNotesBeforeFolders('updated_desc', '0'));
    assertSame(true, poznoteTreeNotesBeforeFolders('manual', 'false'));
    assertSame(false, poznoteTreeNotesBeforeFolders('heading_asc', '0'));
});
