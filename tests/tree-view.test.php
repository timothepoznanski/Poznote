<?php
lib('tree-view');

test('tree view: folders unless a known view is stored', function () {
    assertSame(['folders', 'notes', 'dates'], poznoteTreeViews());
    assertSame('folders', poznoteNormalizeTreeView(null));
    assertSame('folders', poznoteNormalizeTreeView("notes'><script>"));
    assertSame('dates', poznoteNormalizeTreeView('dates'));
});

test('tree view: an order the view cannot show falls back on the date', function () {
    assertSame('manual', poznoteTreeViewSortMode('folders', 'manual'));
    assertSame('updated_desc', poznoteTreeViewSortMode('notes', 'manual'));
    assertSame('updated_desc', poznoteTreeViewSortMode('notes', 'updated_folders_desc'));
    assertSame('heading_asc', poznoteTreeViewSortMode('notes', 'heading_asc'));
    assertSame('updated_desc', poznoteTreeViewSortMode('dates', 'heading_asc'));
    assertSame('created_desc', poznoteTreeViewSortMode('dates', 'created_desc'));
});

test('tree view: date headings follow the days of the reader', function () {
    $now = new DateTimeImmutable('2026-12-23 23:30:00', new DateTimeZone('UTC'));
    $group = fn(string $utc, string $zone = 'UTC') => poznoteTreeDateGroup($utc, $zone, $now);

    assertSame('today', $group('2026-12-23 00:00:00'));
    assertSame('today', $group('2026-12-24 08:00:00'), 'a clock ahead');
    assertSame('yesterday', $group('2026-12-22 23:59:59'));
    assertSame('week', $group('2026-12-17 00:00:00'));
    assertSame('2026-12', $group('2026-12-16 23:59:59'));
    assertSame('2025-12', $group('2025-12-23 12:00:00'));
    // Already the 24th in Paris
    assertSame('yesterday', $group('2026-12-23 12:00:00', 'Europe/Paris'));
    assertSame('today', $group('2026-12-23 23:10:00', 'Europe/Paris'));
    assertSame('1970-01', $group('not a date'));
});

test('tree view: the list holds every note once, with its folder path', function () {
    $flat = poznoteFlattenTreeNotes([
        1 => ['name' => 'Work', 'notes' => [['id' => 10]], 'children' => [
            2 => ['name' => 'Alpha', 'notes' => [['id' => 11]], 'children' => []],
        ]],
        3 => ['name' => 'Empty', 'notes' => [], 'children' => []],
    ]);
    assertSame([10, 11], array_map(fn($row) => $row['note']['id'], $flat));
    assertSame(['Work', 'Alpha'], array_column($flat, 'folder_name'));
    assertSame([1, 2], array_column($flat, 'folder_id'));
});
