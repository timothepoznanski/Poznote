<?php
/**
 * Speed dial (issue #1714, public/speed_dial.php): the tag that puts a note on
 * it, shared by the page and by the reorder route of the API.
 */

const POZNOTE_SPEED_DIAL_TAG = 'speed-dial';
const POZNOTE_SPEED_DIAL_TILE_MIN = 60;
const POZNOTE_SPEED_DIAL_TILE_MAX = 260;
const POZNOTE_SPEED_DIAL_TILE_DEFAULT = 140;
/** The icons of the list view (discussion #1881), a choice kept in the browser (js/speed-dial.js). */
const POZNOTE_SPEED_DIAL_LIST_ICON_MIN = 16;
const POZNOTE_SPEED_DIAL_LIST_ICON_MAX = 48;
const POZNOTE_SPEED_DIAL_LIST_ICON_DEFAULT = 20;
/** Most columns the list view can be arranged in (entries.speed_dial_column). */
const POZNOTE_SPEED_DIAL_MAX_COLUMNS = 12;

/**
 * @param string $tags entries.tags, comma separated
 * @param string $board The tag of a speed dial: the default one, or speed-dial-<name>
 */
function poznoteHasSpeedDialTag(string $tags, string $board = POZNOTE_SPEED_DIAL_TAG): bool {
    $board = mb_strtolower($board, 'UTF-8');
    foreach (explode(',', $tags) as $tag) {
        if (mb_strtolower(trim($tag), 'UTF-8') === $board) return true;
    }
    return false;
}

/** The tag of a speed dial, default or named. */
function poznoteSpeedDialIsBoardTag(string $tag): bool {
    $tag = mb_strtolower($tag, 'UTF-8');
    return $tag === POZNOTE_SPEED_DIAL_TAG
        || (strncmp($tag, POZNOTE_SPEED_DIAL_TAG . '-', strlen(POZNOTE_SPEED_DIAL_TAG) + 1) === 0
            && strlen($tag) > strlen(POZNOTE_SPEED_DIAL_TAG) + 1);
}

/**
 * The tags of speed dials among the tags of a note, in lower case.
 *
 * @return string[]
 */
function poznoteSpeedDialTagsOf(string $tags): array {
    $found = [];
    foreach (explode(',', $tags) as $tag) {
        $tag = mb_strtolower(trim($tag), 'UTF-8');
        if (poznoteSpeedDialIsBoardTag($tag)) $found[$tag] = true;
    }
    return array_keys($found);
}

/**
 * The tag of a new speed dial named $name, as the tags of notes are written:
 * spaces become underscores. Null when the name cannot make one.
 */
function poznoteSpeedDialTagFromName(string $name): ?string {
    $slug = preg_replace('/[\s,]+/u', '_', trim($name)) ?? '';
    if ($slug === '' || mb_strlen($slug, 'UTF-8') > 50 || preg_match('/[\/\\\\:*?"<>|&\'#%]/', $slug)) {
        return null;
    }
    return POZNOTE_SPEED_DIAL_TAG . '-' . $slug;
}

/** The name of a speed dial, from its tag. The default one has none: it goes by the view's title. */
function poznoteSpeedDialBoardName(string $tag): ?string {
    if (mb_strtolower($tag, 'UTF-8') === POZNOTE_SPEED_DIAL_TAG) return null;
    return str_replace('_', ' ', substr($tag, strlen(POZNOTE_SPEED_DIAL_TAG) + 1));
}

/**
 * The speed dials of a workspace: the default one, those created in the view
 * (an empty one has no note to be found through) and the tags in use.
 *
 * @param string[] $registered What the setting speed_dial_boards_<workspace> lists
 * @param string[] $noteTags entries.tags of the notes
 * @return string[]
 */
function poznoteSpeedDialMergeBoards(array $registered, array $noteTags): array {
    $boards = [POZNOTE_SPEED_DIAL_TAG => POZNOTE_SPEED_DIAL_TAG];
    foreach ($registered as $tag) {
        if (is_string($tag) && poznoteSpeedDialIsBoardTag($tag)) {
            $boards += [mb_strtolower($tag, 'UTF-8') => $tag];
        }
    }
    foreach ($noteTags as $tags) {
        foreach (explode(',', (string)$tags) as $tag) {
            $tag = trim($tag);
            if (poznoteSpeedDialIsBoardTag($tag)) {
                $boards += [mb_strtolower($tag, 'UTF-8') => $tag];
            }
        }
    }
    return array_values($boards);
}

/** @return string[] The speed dials of a workspace, the default one first */
function poznoteSpeedDialBoards(PDO $con, string $workspace): array {
    $stmt = $con->prepare("SELECT tags FROM entries WHERE trash = 0 AND workspace = ? AND tags LIKE ?");
    $stmt->execute([$workspace, '%' . POZNOTE_SPEED_DIAL_TAG . '-%']);
    $settingStmt = $con->prepare("SELECT value FROM settings WHERE key = ?");
    $settingStmt->execute(['speed_dial_boards_' . $workspace]);
    $registered = json_decode((string)$settingStmt->fetchColumn(), true);
    return poznoteSpeedDialMergeBoards(is_array($registered) ? $registered : [], $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** What tells the image and the opacity of a speed dial from the others': empty for the default one. */
function poznoteSpeedDialBackgroundKey(string $tag): string {
    $tag = mb_strtolower($tag, 'UTF-8');
    return $tag === POZNOTE_SPEED_DIAL_TAG ? '' : substr(md5($tag), 0, 10);
}

/** Only http(s), the address ends up in an href. */
function poznoteSpeedDialIsWebUrl(string $url): bool {
    return preg_match('#^https?://[^\s]+$#i', $url) === 1;
}

/**
 * An image a tile may show. Same rule as the cards (buildNoteCardPreview): the
 * note's attachments, http(s) sources and small data URIs.
 */
function poznoteSpeedDialImage(string $src): ?string {
    if (stripos($src, 'data:image/') === 0 && strlen($src) < 65536) return $src;
    return preg_match('#^(/?api/v1/notes/\d+/attachments/|https?://|attachments/)#i', $src) ? $src : null;
}

/** @return array{url: string, label: string, image: ?string} */
function poznoteSpeedDialLink(string $url, string $label, ?string $image = null): array {
    // Blanked HTML or code inside a label leaves runs of spaces
    $label = trim(preg_replace('/\s{2,}/u', ' ', $label) ?? $label);
    $label = preg_replace('/\\\\([\\\\\[\]])/', '$1', $label) ?? $label;
    return ['url' => $url, 'label' => $label, 'image' => $image !== null ? poznoteSpeedDialImage($image) : null];
}

/**
 * The links and the rules of a markdown note, in order, each with the line it
 * is on (from 0, counted after "\r\n" became "\n"). What the view must not
 * read (front matter, code, HTML) is blanked rather than removed, so that the
 * lines stay those of the note.
 *
 * @return array<int, array{link: ?array{url: string, label: string, image: ?string}, line: int}>
 */
function poznoteSpeedDialScan(string $raw): array {
    // Neither front matter (its rule is no separator), nor code, nor the HTML a
    // markdown note can hold: a diagram carries addresses in its attributes.
    $blank = static fn(array $m): string => preg_replace('/[^\n]/', ' ', $m[0]) ?? '';
    $text = str_replace("\r\n", "\n", $raw);
    $text = preg_replace_callback('/\A---\R.*?\R---\R/s', $blank, $text) ?? $text;
    $text = preg_replace_callback('/^ {0,3}(```|~~~).*?^ {0,3}\1[^\n]*$/ms', $blank, $text) ?? $text;
    $text = preg_replace_callback('/`[^`\n]*`/', $blank, $text) ?? $text;
    $text = preg_replace_callback('/<(?!https?:\/\/)[a-z\/!][^>]*>/i', $blank, $text) ?? $text;

    // Mirrored by js/speed-dial-icon.js, which rewrites the link of a line
    $target = '\(\s*<?((?:[^()\s<>]|\([^()\s]*\))+)>?(?:\s+"([^"]*)")?\s*\)';
    // Brackets of a label in balanced pairs only, as the parsers read them
    $label = '([^\[\]]*+(?:\[[^\[\]]*+\](?!\()[^\[\]]*+)*+)';
    $pattern = '/\[\s*!\[' . $label . '\]' . $target . '(?:\{[^{}\n]*\})?' // 1-3 image
        . $label . '\]' . $target                                    // 4-6 of a link, its text after it
        . '|!\[[^\]]*\]\((?:[^()]|\([^()]*\))*\)'                   // image alone
        . '|\[' . $label . '\]' . $target                            // 7-9 text link
        . '|^(?: {0,3})(?:-{3,}|\*{3,}|_{3,})[ \t]*$'               // rule
        . '|https?:\/\/[^\s<>"\'\]]+/mi';                           // bare address
    if (!preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL)) return [];

    $found = [];
    foreach ($matches as $set) {
        $m = array_map(static fn($group) => $group[0], $set);
        $line = substr_count($text, "\n", 0, $set[0][1]);
        if (($m[5] ?? null) !== null) {
            if (!poznoteSpeedDialIsWebUrl($m[5])) continue;
            $name = trim((string)$m[4]);
            $label = $m[6] ?? ($name !== '' ? $name : ($m[3] ?? ''));
            $found[] = ['link' => poznoteSpeedDialLink($m[5], $label !== '' ? $label : (string)$m[1], $m[2]), 'line' => $line];
        } elseif (($m[8] ?? null) !== null) {
            if (!poznoteSpeedDialIsWebUrl($m[8])) continue;
            $found[] = ['link' => poznoteSpeedDialLink($m[8], $m[9] ?? (string)$m[7]), 'line' => $line];
        } elseif (stripos($m[0], 'http') === 0) {
            $found[] = ['link' => poznoteSpeedDialLink(rtrim($m[0], '.,;:!?)…'), ''), 'line' => $line];
        } elseif ($m[0][0] !== '!') {
            $found[] = ['link' => null, 'line' => $line];
        }
    }
    return $found;
}

/**
 * The web links of a markdown note, rows split by its horizontal rules. A link
 * may hold an image, its icon: [![alt](icon "title")](url "title"), or before its
 * text, [![](icon){width=20} Name](url), as "Change icon" writes it. Every rule counts: one
 * with nothing after it, or next to another, leaves an empty row, so the view can
 * draw it. No link at all gives no rows.
 *
 * @return array<int, array<int, array{url: string, label: string, image: ?string}>>
 */
function poznoteSpeedDialParseMarkdown(string $raw): array {
    $rows = [[]];
    foreach (poznoteSpeedDialScan($raw) as $entry) {
        if ($entry['link'] !== null) {
            $rows[count($rows) - 1][] = $entry['link'];
        } else {
            $rows[] = [];
        }
    }
    return array_filter($rows) ? $rows : [];
}

/**
 * Where each link of a markdown note stands, in the order of
 * poznoteSpeedDialParseMarkdown()'s links (discussion #1881): its line, and
 * whether the view may move it, which is when that line holds it alone. A
 * link moved by the view takes its whole line along.
 *
 * @return array<int, array{line: int, movable: bool}>
 */
function poznoteSpeedDialLinkLines(string $raw): array {
    $entries = poznoteSpeedDialScan($raw);
    $perLine = [];
    foreach ($entries as $entry) {
        $perLine[$entry['line']] = ($perLine[$entry['line']] ?? 0) + 1;
    }
    $lines = [];
    foreach ($entries as $entry) {
        if ($entry['link'] === null) continue;
        $lines[] = ['line' => $entry['line'], 'movable' => $perLine[$entry['line']] === 1];
    }
    return $lines;
}

/**
 * The colours given to the labels of the groups, setting speed_dial_label_colors:
 * note id => #rrggbb. Anything else is dropped.
 *
 * @return array<int|string, string>
 */
function poznoteSpeedDialNormalizeLabelColors(array $value): array {
    $colors = [];
    foreach ($value as $noteId => $color) {
        if (ctype_digit((string)$noteId) && is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            $colors[$noteId] = strtolower($color);
        }
    }
    return $colors;
}

/**
 * The columns the list view sends after a drop (discussion #1881): note id =>
 * column, from 1 to POZNOTE_SPEED_DIAL_MAX_COLUMNS. Null when anything in it
 * is not that, so that a bad request changes nothing.
 *
 * @return array<int, int>|null
 */
function poznoteSpeedDialNormalizeColumns($value): ?array {
    if (!is_array($value) || count($value) > 2000) return null;
    $columns = [];
    foreach ($value as $noteId => $column) {
        if (!ctype_digit((string)$noteId) || (int)$noteId <= 0) return null;
        if (!is_int($column) && !(is_string($column) && ctype_digit($column))) return null;
        $column = (int)$column;
        if ($column < 1 || $column > POZNOTE_SPEED_DIAL_MAX_COLUMNS) return null;
        $columns[(int)$noteId] = $column;
    }
    return $columns;
}

/**
 * The name of a link written without one: its site, "www." left out, as the
 * browsers' bookmarks show it.
 */
function poznoteSpeedDialHostLabel(string $url): string {
    $host = (string)parse_url($url, PHP_URL_HOST);
    return preg_replace('/^www\./i', '', $host) ?? $host;
}

/**
 * The width of the tiles in px, what the slider of the view offers. Kept in the
 * browser since discussion #1881: the account setting speed_dial_tile_size is
 * only where a browser that has stored nothing yet starts from.
 */
function poznoteSpeedDialTileSize($size): int {
    if (!is_numeric($size)) return POZNOTE_SPEED_DIAL_TILE_DEFAULT;
    return (int)(round(max(POZNOTE_SPEED_DIAL_TILE_MIN, min(POZNOTE_SPEED_DIAL_TILE_MAX, (float)$size)) / 10) * 10);
}
