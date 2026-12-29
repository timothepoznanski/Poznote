<?php
/**
 * The single sort order of the notes tree.
 *
 * One setting, `note_list_sort`, decides how every folder and every note is
 * ordered in the sidebar. It used to be a global default that each folder
 * could override through its own `folders.sort_setting`; issue #1442 made it
 * global only, driven by the button at the top of the notes list which steps
 * through the modes the same way the theme button steps through themes.
 *
 * Modes, in the order the button walks them:
 *
 *   heading_asc   Name           notes by title, folders by name
 *   updated_desc  Date modified  notes by last change, newest first
 *   updated_folders_desc         the same for the notes, and each folder at
 *                 Date modified  the date of the note last changed in it or
 *                 (+ folders)    in its subfolders (discussion #1899)
 *   created_desc  Date created   notes by creation, newest first
 *   manual        Custom         the order the user arranged by dragging
 *
 * Folders carry no `updated` column, so updated_desc and created_desc order
 * them on `created`. updated_folders_desc reads a 'latest_updated' key the
 * caller sets on the folder rows (poznoteFoldersWithLatestUpdate()).
 *
 * "Custom" is not a mode the user has to pick: dragging an item to a new
 * position switches to it (see enableManualNoteSort() in FoldersController),
 * which is what makes the drop stick. Moving an item into or out of a folder
 * is not a reorder and leaves the mode alone. Nothing erases the saved
 * positions, so leaving Custom and coming back restores the arrangement.
 *
 * Pure functions only: no database, no session, no config, so
 * tests/note-sort.test.php can cover them directly.
 */

/** Value used when the setting is unset or unreadable. */
const POZNOTE_NOTE_SORT_DEFAULT = 'updated_desc';

/**
 * Every accepted value, in the order the sidebar button cycles them.
 *
 * @return string[]
 */
function poznoteNoteSortModes(): array
{
    return ['heading_asc', 'updated_desc', 'updated_folders_desc', 'created_desc', 'manual'];
}

/**
 * Coerce a stored or submitted value to a known mode. 'type_asc' is a mode
 * removed in December 2026: an account still on it goes to Name, which keeps
 * its folders where they were.
 *
 * @param mixed $value
 */
function poznoteNormalizeNoteSort($value): string
{
    $value = is_string($value) ? trim($value) : '';
    if ($value === 'type_asc') {
        return 'heading_asc';
    }
    return in_array($value, poznoteNoteSortModes(), true) ? $value : POZNOTE_NOTE_SORT_DEFAULT;
}

/** Order of the Favorites section when its own setting is unset. */
const POZNOTE_FAVORITES_SORT_DEFAULT = 'heading_asc';

/**
 * Orders the Favorites section offers (its right-click menu), kept apart from
 * the tree's mode: the tree's sort button does not reorder Favorites. No
 * Custom: notes are not dragged within Favorites.
 *
 * @return string[]
 */
function poznoteFavoritesSortModes(): array
{
    return ['heading_asc', 'updated_desc', 'created_desc'];
}

/**
 * Coerce the stored `favorites_sort` setting to one of those orders.
 *
 * @param mixed $value
 */
function poznoteNormalizeFavoritesSort($value): string
{
    $value = is_string($value) ? trim($value) : '';
    return in_array($value, poznoteFavoritesSortModes(), true) ? $value : POZNOTE_FAVORITES_SORT_DEFAULT;
}

/**
 * The mode one click on the sidebar button leads to.
 *
 * @param mixed $value
 */
function poznoteNextNoteSort($value): string
{
    $modes = poznoteNoteSortModes();
    $index = array_search(poznoteNormalizeNoteSort($value), $modes, true);
    return $modes[((int)$index + 1) % count($modes)];
}

/**
 * Icon class of the button for a mode. The icon names the mode in use, not the
 * one the next click brings, like the theme button.
 *
 * They keep the same left half, the down arrow of lucide-arrow-down-a-z,
 * and differ only in the mark on its right. Five unrelated glyphs made the
 * button a different control on every click, and the mode is named anyway by
 * the title and the label that follows a click. The composed classes sit
 * at the end of src/public/css/lucide.css; Name wears the Lucide icon whole.
 */
function poznoteNoteSortIcon(string $mode): string
{
    $icons = [
        'heading_asc' => 'lucide-arrow-down-a-z',
        'updated_desc' => 'lucide-sort-date-modified',
        'updated_folders_desc' => 'lucide-sort-date-folders',
        'created_desc' => 'lucide-sort-date-created',
        'manual' => 'lucide-sort-custom',
    ];
    return $icons[poznoteNormalizeNoteSort($mode)];
}

/**
 * i18n key and English fallback of a mode's name, for the button title and
 * the toast shown on each click.
 *
 * @return array{0:string,1:string}
 */
function poznoteNoteSortLabel(string $mode): array
{
    $labels = [
        'heading_asc' => ['sort.modes.name', 'Name'],
        'updated_desc' => ['sort.modes.date_modified', 'Date modified'],
        'updated_folders_desc' => ['sort.modes.date_modified_folders', 'Date modified (notes and folders)'],
        'created_desc' => ['sort.modes.date_created', 'Date created'],
        'manual' => ['sort.modes.custom', 'Custom'],
    ];
    return $labels[poznoteNormalizeNoteSort($mode)];
}

/**
 * i18n key and English fallback of a mode's item in the tree's view options
 * menu, worded as an action like the items of the note and folder menus. With
 * the folders on screen, two items sort by date modified and say what they
 * sort; without them (lib/tree-view.php) there is one.
 *
 * @return array{0:string,1:string}
 */
function poznoteNoteSortMenuLabel(string $mode, bool $withFolders = true): array
{
    if ($withFolders && poznoteNormalizeNoteSort($mode) === 'updated_desc') {
        return ['sort.menu_items.date_modified_notes', 'Sort by date modified (notes)'];
    }
    $labels = [
        'heading_asc' => ['sort.menu_items.name', 'Sort by name'],
        'updated_desc' => ['sort.menu_items.date_modified', 'Sort by date modified'],
        'updated_folders_desc' => ['sort.menu_items.date_modified_folders', 'Sort by date modified (notes and folders)'],
        'created_desc' => ['sort.menu_items.date_created', 'Sort by date created'],
        'manual' => ['sort.menu_items.custom', 'Custom order'],
    ];
    return $labels[poznoteNormalizeNoteSort($mode)];
}

/**
 * i18n key and English fallback of the line that explains a mode, shown by
 * the tooltip of its item in the tree's view options menu. $withFolders:
 * the folders are on screen, so the line says what happens to them.
 *
 * @return array{0:string,1:string}
 */
function poznoteNoteSortHint(string $mode, bool $withFolders = true): array
{
    if ($withFolders && poznoteNormalizeNoteSort($mode) === 'updated_desc') {
        return ['sort.hints.date_modified_notes', 'Most recently modified notes first in each folder. Folders do not move: the most recently created come first.'];
    }
    $hints = [
        'heading_asc' => ['sort.hints.name', 'Notes by title and folders by name, from A to Z'],
        'updated_desc' => ['sort.hints.date_modified', 'Most recently modified notes first'],
        'updated_folders_desc' => ['sort.hints.date_modified_folders', 'Most recently modified notes first, and the folder you last worked in moves to the top, subfolders included'],
        'created_desc' => ['sort.hints.date_created', 'Most recently created notes and folders first'],
        'manual' => ['sort.hints.custom', 'The order you set by dragging notes and folders'],
    ];
    return $hints[poznoteNormalizeNoteSort($mode)];
}

/**
 * Compare two notes under one mode.
 *
 * Rows are `entries` rows: 'heading', 'created', 'updated',
 * 'display_order' and 'id'. Ties break on the id so the order is total and a
 * list does not shuffle between two page loads.
 *
 * @param array<string,mixed> $a
 * @param array<string,mixed> $b
 */
function poznoteCompareNotes(string $mode, array $a, array $b): int
{
    switch (poznoteNormalizeNoteSort($mode)) {
        case 'heading_asc':
            return poznoteCompareNoteHeadings($a, $b);

        case 'created_desc':
            return strcmp((string)($b['created'] ?? ''), (string)($a['created'] ?? ''))
                ?: ((int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0));

        case 'manual':
            return poznoteComparePlacedOrder($a, $b, 'display_order');

        case 'updated_desc':
        case 'updated_folders_desc':
        default:
            return strcmp((string)($b['updated'] ?? ''), (string)($a['updated'] ?? ''))
                ?: ((int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0));
    }
}

/**
 * Titles, case-insensitive and natural ("Note 9" before "Note 10").
 *
 * @param array<string,mixed> $a
 * @param array<string,mixed> $b
 */
function poznoteCompareNoteHeadings(array $a, array $b): int
{
    $headingA = mb_strtolower((string)($a['heading'] ?? ''), 'UTF-8');
    $headingB = mb_strtolower((string)($b['heading'] ?? ''), 'UTF-8');
    return strnatcasecmp($headingA, $headingB) ?: ((int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0));
}

/**
 * Hand-set order: placed rows ($column > 0) in the saved order, rows never
 * placed before them, newest change first.
 *
 * A note created or moved in after the last drop has no position yet; showing
 * it first keeps it visible until the user drops it somewhere. The reorder
 * endpoint renumbers every sibling on each drop, so a mixed list only exists
 * between one drop and the next. Shared by the sidebar (display_order) and the
 * dashboard (dashboard_order).
 *
 * @param array<string,mixed> $a
 * @param array<string,mixed> $b
 */
function poznoteComparePlacedOrder(array $a, array $b, string $column): int
{
    $orderA = (int)($a[$column] ?? 0);
    $orderB = (int)($b[$column] ?? 0);
    if ($orderA > 0 && $orderB > 0) {
        return ($orderA <=> $orderB) ?: ((int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0));
    }
    if ($orderA > 0) return 1;
    if ($orderB > 0) return -1;
    return strcmp((string)($b['updated'] ?? ''), (string)($a['updated'] ?? ''))
        ?: ((int)($b['id'] ?? 0) <=> (int)($a['id'] ?? 0));
}

/**
 * Compare two sibling folders under one mode.
 *
 * Rows are `folders` rows: 'name', 'created', 'display_order' and 'id', plus
 * 'latest_updated' for updated_folders_desc. There is no `updated` column on a
 * folder, so Date modified falls back on the creation date.
 *
 * @param array<string,mixed> $a
 * @param array<string,mixed> $b
 */
function poznoteCompareFolders(string $mode, array $a, array $b): int
{
    $mode = poznoteNormalizeNoteSort($mode);

    if ($mode === 'manual') {
        $orderA = (int)($a['display_order'] ?? 0);
        $orderB = (int)($b['display_order'] ?? 0);
        if ($orderA > 0 || $orderB > 0) {
            if ($orderA <= 0) return 1;
            if ($orderB <= 0) return -1;
            if ($orderA !== $orderB) return $orderA <=> $orderB;
        }
        return poznoteCompareFolderNames($a, $b);
    }

    if ($mode === 'updated_folders_desc') {
        // A folder without any note stands at the day it was created, so a new
        // one starts at the top
        $latestA = (string)($a['latest_updated'] ?? '') ?: (string)($a['created'] ?? '');
        $latestB = (string)($b['latest_updated'] ?? '') ?: (string)($b['created'] ?? '');
        return strcmp($latestB, $latestA) ?: poznoteCompareFolderNames($a, $b);
    }

    if ($mode === 'updated_desc' || $mode === 'created_desc') {
        return strcmp((string)($b['created'] ?? ''), (string)($a['created'] ?? ''))
            ?: poznoteCompareFolderNames($a, $b);
    }

    return poznoteCompareFolderNames($a, $b);
}

/**
 * @param array<string,mixed> $a
 * @param array<string,mixed> $b
 */
function poznoteCompareFolderNames(array $a, array $b): int
{
    return strnatcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? ''))
        ?: ((int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0));
}

/**
 * Date of the note last changed in each folder, subfolders included.
 *
 * @param array<int,int|null>  $parentOf  parent id of every folder, by id
 * @param array<int,string>    $ownLatest latest 'updated' of the notes directly in a folder, by id
 * @return array<int,string> only the folders holding a note somewhere
 */
function poznoteFolderLatestUpdates(array $parentOf, array $ownLatest): array
{
    $latest = [];
    foreach ($ownLatest as $folderId => $updated) {
        $updated = (string)$updated;
        $seen = [];
        $current = (int)$folderId;
        // $seen: a parent loop in the table must not hang the page
        while ($current > 0 && array_key_exists($current, $parentOf) && !isset($seen[$current])) {
            $seen[$current] = true;
            if (strcmp($updated, $latest[$current] ?? '') > 0) {
                $latest[$current] = $updated;
            }
            $current = (int)($parentOf[$current] ?? 0);
        }
    }
    return $latest;
}

/**
 * Whether the tree shows the notes of a folder (and those in no folder) before
 * its subfolders. $setting is the stored `notes_without_folders_after_folders`,
 * on when unset. Ordering by name always puts them after (notes_list.php).
 *
 * @param mixed $setting
 */
function poznoteTreeNotesBeforeFolders(string $mode, $setting): bool
{
    return poznoteNormalizeNoteSort($mode) !== 'heading_asc'
        && in_array((string)($setting ?? ''), ['0', 'false'], true);
}

/**
 * Position of every folder and note in the tree, read from top to bottom with
 * every folder open. A page listing only some of them (the Shares page) sorts
 * on it and shows them in the order of the sidebar.
 *
 * Folder rows are those poznoteCompareFolders() reads plus 'parent_id', note
 * rows those poznoteCompareNotes() reads plus 'folder_id'. A folder whose
 * parent is not among the rows stands at the root, and so does a note.
 *
 * @param array<int|string,array<string,mixed>> $folders
 * @param array<int|string,array<string,mixed>> $notes
 * @return array{folders:array<int,int>,notes:array<int,int>} position by id
 */
function poznoteTreePositions(array $folders, array $notes, string $mode, bool $notesBeforeFolders): array
{
    usort($folders, static fn(array $a, array $b): int => poznoteCompareFolders($mode, $a, $b));
    usort($notes, static fn(array $a, array $b): int => poznoteCompareNotes($mode, $a, $b));

    $known = [];
    foreach ($folders as $folder) {
        $known[(int)$folder['id']] = true;
    }
    // Key 0: the root of the tree
    $foldersIn = [];
    foreach ($folders as $folder) {
        $parentId = (int)($folder['parent_id'] ?? 0);
        $foldersIn[isset($known[$parentId]) ? $parentId : 0][] = (int)$folder['id'];
    }
    $notesIn = [];
    foreach ($notes as $note) {
        $folderId = (int)($note['folder_id'] ?? 0);
        $notesIn[isset($known[$folderId]) ? $folderId : 0][] = (int)$note['id'];
    }

    $positions = ['folders' => [], 'notes' => []];
    $next = 0;
    $placeNotes = static function (int $folderId) use (&$positions, &$next, $notesIn): void {
        foreach ($notesIn[$folderId] ?? [] as $noteId) {
            $positions['notes'][$noteId] = $next++;
        }
    };
    $placeInside = static function (int $folderId) use (&$placeInside, &$positions, &$next, $placeNotes, $foldersIn, $notesBeforeFolders): void {
        if ($notesBeforeFolders) {
            $placeNotes($folderId);
        }
        foreach ($foldersIn[$folderId] ?? [] as $childId) {
            $positions['folders'][$childId] = $next++;
            $placeInside($childId);
        }
        if (!$notesBeforeFolders) {
            $placeNotes($folderId);
        }
    };
    $placeInside(0);

    // Folders whose parents loop (a hand-made backup) hang from no root: last
    foreach ($folders as $folder) {
        $folderId = (int)$folder['id'];
        if (!isset($positions['folders'][$folderId])) {
            $positions['folders'][$folderId] = $next++;
            $placeNotes($folderId);
        }
    }
    return $positions;
}
