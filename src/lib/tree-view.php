<?php
/**
 * How the sidebar lays the notes out (discussion #1899).
 *
 *   folders  the tree, folders and subfolders (default)
 *   notes    every note of the workspace in one list, in the sort order in
 *            use
 *   dates    the same list, newest first, under date headings
 *
 * A choice of the browser, not of the account: a phone can show one list and
 * a computer the folders. The server draws the tree, so the choice travels in
 * a cookie, one per login. js/tree-view.js writes it when an entry of the View
 * options menu is picked, and index.php sends it back on every page
 * (poznoteRememberTreeView()): Safari drops within a week a cookie only
 * JavaScript ever wrote. Favorites and Recent notes stay above the list.
 *
 * Nothing is stored with the notes: they stay in their folders.
 */

require_once __DIR__ . '/note-sort.php';

const POZNOTE_TREE_VIEW_DEFAULT = 'folders';

/** @return string[] in the order of the menu */
function poznoteTreeViews(): array
{
    return ['folders', 'notes', 'dates'];
}

/** @param mixed $value */
function poznoteNormalizeTreeView($value): string
{
    return is_string($value) && in_array($value, poznoteTreeViews(), true) ? $value : POZNOTE_TREE_VIEW_DEFAULT;
}

function poznoteTreeViewCookieName(int $loginUserId): string
{
    return 'poznote_tree_view_u' . $loginUserId;
}

/** The view this browser chose; renews the cookie when there is one. */
function poznoteRememberTreeView(int $loginUserId): string
{
    $name = poznoteTreeViewCookieName($loginUserId);
    if (!isset($_COOKIE[$name])) {
        return POZNOTE_TREE_VIEW_DEFAULT;
    }
    $view = poznoteNormalizeTreeView($_COOKIE[$name]);
    if (!headers_sent()) {
        setcookie($name, $view, [
            'expires'  => time() + 400 * 86400,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $GLOBALS['isSecure'] ?? false,
            // Written by js/tree-view.js too
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }
    return $view;
}

/**
 * Sort modes that mean something in a view. Without folders, the hand-set
 * order is gone (each folder has its own positions) and so is the order of the
 * folders; date headings only suit a date.
 *
 * @return string[]
 */
function poznoteTreeViewSortModes(string $view): array
{
    switch ($view) {
        case 'notes':
            return ['heading_asc', 'updated_desc', 'created_desc'];
        case 'dates':
            return ['updated_desc', 'created_desc'];
        default:
            return poznoteNoteSortModes();
    }
}

/** The order a view shows under the account's sort mode, left as stored. */
function poznoteTreeViewSortMode(string $view, string $sortMode): string
{
    $sortMode = poznoteNormalizeNoteSort($sortMode);
    return in_array($sortMode, poznoteTreeViewSortModes($view), true) ? $sortMode : 'updated_desc';
}

/**
 * Icon, label and explanation of a view's menu entry.
 *
 * @return array{icon:string,label:array{0:string,1:string},hint:array{0:string,1:string}}
 */
function poznoteTreeViewMenuEntry(string $view): array
{
    $entries = [
        'folders' => [
            'icon' => 'lucide-folder-tree',
            'label' => ['sidebar.tree_view.folders', 'Show folders'],
            'hint' => ['sidebar.tree_view.folders_hint', 'Notes are listed in their folders and subfolders.'],
        ],
        'notes' => [
            'icon' => 'lucide-list',
            'label' => ['sidebar.tree_view.notes', 'Show all notes without folders'],
            'hint' => ['sidebar.tree_view.notes_hint', 'All notes of the workspace in one list. Notes stay in their folders. This choice is kept in this browser only.'],
        ],
        'dates' => [
            'icon' => 'lucide-calendar',
            'label' => ['sidebar.tree_view.dates', 'Show all notes without folders, by date'],
            'hint' => ['sidebar.tree_view.dates_hint', 'All notes in one list without folders, grouped by date: today, yesterday, last 7 days, then month by month. This choice is kept in this browser only.'],
        ],
    ];
    return $entries[poznoteNormalizeTreeView($view)];
}

/**
 * Date heading a note goes under: 'today', 'yesterday', 'week' (the last 7
 * days) or a month, 'YYYY-MM'. Days are those of the reader's time zone.
 *
 * @param string $utc stored date, UTC
 */
function poznoteTreeDateGroup(string $utc, string $timezone, ?DateTimeImmutable $now = null): string
{
    try {
        $zone = new DateTimeZone($timezone);
        $date = (new DateTimeImmutable($utc !== '' ? $utc : '1970-01-01', new DateTimeZone('UTC')))->setTimezone($zone);
    } catch (Exception $e) {
        return '1970-01';
    }
    $today = ($now ?? new DateTimeImmutable('now'))->setTimezone($zone)->setTime(0, 0);
    // Compared as day strings: a day is not always 24 hours long
    $day = $date->format('Y-m-d');
    if ($day >= $today->format('Y-m-d')) return 'today';
    if ($day === $today->modify('-1 day')->format('Y-m-d')) return 'yesterday';
    if ($day > $today->modify('-7 days')->format('Y-m-d')) return 'week';
    return $date->format('Y-m');
}

/** Text of a date heading. */
function poznoteTreeDateGroupLabel(string $group): string
{
    switch ($group) {
        case 'today':
            return t('sidebar.tree_view.today', [], 'Today');
        case 'yesterday':
            return t('sidebar.tree_view.yesterday', [], 'Yesterday');
        case 'week':
            return t('sidebar.tree_view.last_7_days', [], 'Last 7 days');
    }
    $names = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];
    $name = $names[(int)substr($group, 5, 2) - 1] ?? 'january';
    return t('sidebar.tree_view.month', [
        'month' => t('calendar.months.' . $name, [], ucfirst($name)),
        'year' => substr($group, 0, 4),
    ], '{{month}} {{year}}');
}

/**
 * Every note of a folder hierarchy as one list, with its folder.
 *
 * @param array<int|string,array<string,mixed>> $folders buildFolderHierarchy()
 * @return array<int,array{note:array<string,mixed>,folder_id:int|string,folder_name:string}>
 */
function poznoteFlattenTreeNotes(array $folders): array
{
    $list = [];
    foreach ($folders as $folderId => $folder) {
        $name = (string)($folder['name'] ?? '');
        foreach ($folder['notes'] ?? [] as $note) {
            $list[] = ['note' => $note, 'folder_id' => $folderId, 'folder_name' => $name];
        }
        if (!empty($folder['children'])) {
            $list = array_merge($list, poznoteFlattenTreeNotes($folder['children']));
        }
    }
    return $list;
}
