<?php
/**
 * Structured export (one file per note, folders as directories, attachments
 * in attachments/) and its re-import: the parts that need no database.
 *
 * The export names files after titles, so two notes can ask for the same
 * path (two workspaces, or two titles that are equal once the characters a
 * file system refuses are replaced): every path is claimed once, the later
 * one gets " (1)". Links between notes, links to attachments and embedded
 * notes are rewritten to relative paths inside the archive, and the import
 * turns those paths back into the ids of the notes it creates.
 */

/** The README every Poznote export writes at the root of its archive. */
const POZNOTE_STRUCTURED_EXPORT_README = 'README.md';

/** First lines of the READMEs Poznote writes, so the import can leave them out. */
const POZNOTE_STRUCTURED_EXPORT_README_HEADINGS = ['# Poznote Structured Export', '# Poznote Folder Export'];

/**
 * Whether a file of an archive is an attachment of a Poznote export
 * (attachments/<attachment id>.<ext>, at the root or under the folder that
 * wraps the archive): a .txt or .md attachment is not a note to import.
 */
function poznoteIsExportedAttachmentPath(string $path): bool
{
    return (bool)preg_match('#^(?:[^/]+/)?attachments/[0-9a-f]{13}(?:\.[A-Za-z0-9]+)?$#i', $path);
}

/**
 * A title or folder name as a file name: the characters Windows, macOS and
 * Linux refuse become "_", leading and trailing dots and spaces go, the
 * device names Windows reserves get a "_", and the name is capped so a deep
 * tree stays under the path limits of common unzip tools.
 */
function poznoteExportFileName(string $name): string
{
    $name = preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]/u', '_', $name) ?? '';
    $name = trim($name, '. ');
    if (mb_strlen($name, 'UTF-8') > 120) {
        $name = rtrim(mb_substr($name, 0, 120, 'UTF-8'), '. ');
    }
    if ($name === '') {
        return 'Untitled';
    }
    if (preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\..*)?$/i', $name)) {
        $name .= '_';
    }
    return $name;
}

/**
 * Claims "$dir$base$ext" in the archive and returns it, or "$base (1)$ext",
 * "$base (2)$ext"... when it is taken. Compared without case, since the
 * archive is often unpacked on a file system that ignores it.
 *
 * @param array<string, true> $taken Paths claimed so far, lowercased.
 */
function poznoteExportClaimPath(array &$taken, string $dir, string $base, string $ext): string
{
    $n = 0;
    do {
        $path = $dir . $base . ($n === 0 ? '' : ' (' . $n . ')') . $ext;
        $key = mb_strtolower($path, 'UTF-8');
        $n++;
    } while (isset($taken[$key]));
    $taken[$key] = true;
    return $path;
}

/**
 * The directory of each folder in the archive ("Projects/Alpha/"), each
 * sibling claimed once. With $rootFolderId, only that folder and what it
 * contains, the folder itself becoming a directory at $prefix.
 *
 * @param list<array{id:int|string, name:string, parent_id:int|string|null}> $folders In display order.
 * @param array<string, true> $taken
 * @return array<int, string> Folder id => directory, ending with "/".
 */
function poznoteExportFolderDirs(array $folders, string $prefix, ?int $rootFolderId, array &$taken): array
{
    $byId = [];
    $children = [];
    foreach ($folders as $folder) {
        $byId[(int)$folder['id']] = $folder;
    }
    $roots = [];
    foreach ($folders as $folder) {
        $id = (int)$folder['id'];
        $parent = $folder['parent_id'] !== null ? (int)$folder['parent_id'] : null;
        if ($parent === null || !isset($byId[$parent]) || $parent === $id) {
            $roots[] = $id;
        } else {
            $children[$parent][] = $id;
        }
    }
    if ($rootFolderId !== null) {
        $roots = isset($byId[$rootFolderId]) ? [$rootFolderId] : [];
    }

    $dirs = [];
    $walk = function (int $id, string $parentDir, int $depth) use (&$walk, &$dirs, &$taken, $byId, $children): void {
        if ($depth > 50 || isset($dirs[$id])) {
            return;
        }
        $dirs[$id] = poznoteExportClaimPath($taken, $parentDir, poznoteExportFileName((string)$byId[$id]['name']), '/');
        foreach ($children[$id] ?? [] as $child) {
            $walk($child, $dirs[$id], $depth + 1);
        }
    };
    foreach ($roots as $root) {
        $walk($root, $prefix, 0);
    }
    return $dirs;
}

/** "../C/x.md": the way from the directory $fromDir ("A/B/") to $target ("A/C/x.md"). */
function poznoteExportRelativePath(string $fromDir, string $target): string
{
    $from = array_values(array_filter(explode('/', $fromDir), 'strlen'));
    $to = explode('/', $target);
    $common = 0;
    while ($common < count($from) && $common < count($to) - 1 && $from[$common] === $to[$common]) {
        $common++;
    }
    $relative = str_repeat('../', count($from) - $common) . implode('/', array_slice($to, $common));
    return $relative === '' ? './' : $relative;
}

/**
 * A path as a Markdown link destination: only what would end or change the
 * destination is escaped, so accents and most punctuation stay readable.
 */
function poznoteExportLinkTarget(string $path): string
{
    return strtr($path, ['%' => '%25', ' ' => '%20', '(' => '%28', ')' => '%29', '<' => '%3C', '>' => '%3E', '#' => '%23', '?' => '%3F', '"' => '%22', "'" => '%27']);
}

/** The id an attachment reference names in $files, or null ("abc", "abc.png"). */
function poznoteExportFindAttachment(string $reference, array $files): ?string
{
    if (isset($files[$reference])) {
        return $reference;
    }
    $dot = strpos($reference, '.');
    if ($dot !== false && isset($files[substr($reference, 0, $dot)])) {
        return substr($reference, 0, $dot);
    }
    return null;
}

/**
 * Rewrites what in a note points into Poznote so that it points into the
 * archive: attachments ("/api/v1/notes/12/attachments/abc" anywhere in the
 * text), links to notes and folders ("index.php?note=12", "?kanban=4") in
 * Markdown destinations and href attributes, and embedded notes (the
 * marker line becomes ![[Path/Title#section]], the form Obsidian reads).
 * What points outside the export stays as it was.
 *
 * @param array{notes?: array<int,string>, folders?: array<int,string>, attachments?: array<string,string>} $map
 *        Note id => file path, folder id => directory, attachment id => file path, all from the archive root.
 */
function poznoteExportRewriteContent(string $content, string $fromDir, array $map): string
{
    $notes = $map['notes'] ?? [];
    $folders = $map['folders'] ?? [];
    $files = $map['attachments'] ?? [];

    // Embedded notes first: their marker carries an index.php?note= link too
    $content = preg_replace_callback('/^([ \t]*)<div\s+class="note-embed"[^>\n]*>[^\n]*<\/div>[ \t]*$/m', function ($m) use ($notes) {
        if (!preg_match('/\bdata-note-embed\s*=\s*"(\d+)"/', $m[0], $idMatch) || !isset($notes[(int)$idMatch[1]])) {
            return $m[0];
        }
        $target = preg_replace('/\.md$/', '', $notes[(int)$idMatch[1]]) ?? '';
        $section = preg_match('/\bdata-section\s*=\s*"([^"]*)"/', $m[0], $sectionMatch)
            ? html_entity_decode($sectionMatch[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
        if (preg_match('/[\[\]|#\n]/', $target . $section)) {
            return $m[0];
        }
        return $m[1] . '![[' . $target . ($section !== '' ? '#' . $section : '') . ']]';
    }, $content) ?? $content;

    if ($files !== []) {
        $content = preg_replace_callback('#(?<=[\s(<"\'=])/api/v1/notes/\d+/attachments/([A-Za-z0-9._-]+)(?:\?[^\s)"\'<>]*)?#', function ($m) use ($files, $fromDir) {
            $id = poznoteExportFindAttachment($m[1], $files);
            return $id === null ? $m[0] : poznoteExportRelativePath($fromDir, $files[$id]);
        }, $content) ?? $content;
    }

    if ($notes !== [] || $folders !== []) {
        $content = preg_replace_callback(
            '#(\]\(\s*<?|\bhref\s*=\s*["\'])((?:/?index\.php)?\?([^\s)"\'<>\#]*))(\#[^\s)"\'<>]*)?#i',
            function ($m) use ($notes, $folders, $fromDir) {
                parse_str(html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $query);
                $fragment = $m[4] ?? '';
                if (isset($query['note']) && is_string($query['note']) && ctype_digit($query['note']) && isset($notes[(int)$query['note']])) {
                    return $m[1] . poznoteExportLinkTarget(poznoteExportRelativePath($fromDir, $notes[(int)$query['note']])) . $fragment;
                }
                if (!isset($query['note']) && isset($query['kanban']) && is_string($query['kanban']) && ctype_digit($query['kanban']) && isset($folders[(int)$query['kanban']])) {
                    return $m[1] . poznoteExportLinkTarget(poznoteExportRelativePath($fromDir, $folders[(int)$query['kanban']])) . $fragment;
                }
                return $m[0];
            },
            $content
        ) ?? $content;
    }

    return $content;
}

/** A stored UTC date as ISO 8601 in $timezone, with its offset ("2026-12-06T20:02:44+01:00"). */
function poznoteExportDateWithOffset(string $utc, string $timezone): string
{
    if (trim($utc) === '') {
        return '';
    }
    try {
        $date = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
        return $date->setTimezone(new DateTimeZone($timezone !== '' ? $timezone : 'UTC'))->format('Y-m-d\TH:i:sP');
    } catch (Exception $e) {
        return $utc;
    }
}

/**
 * A front matter date as stored (UTC, "Y-m-d H:i:s"). A date that says its
 * offset ("…+01:00", "…Z") is converted from it; one that does not is the
 * user's local time, which is what Obsidian writes and what Poznote exports
 * before this one wrote. Null when it is not a date, the note then gets the
 * time of the import.
 */
function poznoteImportDateToUtc($value, string $timezone): ?string
{
    if (!is_string($value) && !is_int($value)) {
        return null;
    }
    $value = trim((string)$value);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?)?\s*(Z|[+-]\d{2}:?\d{2})?$/i', $value, $m)) {
        return null;
    }
    try {
        $zone = isset($m[1]) && $m[1] !== '' ? null : new DateTimeZone($timezone !== '' ? $timezone : 'UTC');
        $date = $zone === null ? new DateTimeImmutable($value) : new DateTimeImmutable($value, $zone);
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    } catch (Exception $e) {
        return null;
    }
}

/**
 * One scalar of the front matter: a double-quoted value is read as a JSON
 * string (the export writes them with json_encode, so a title holding a
 * quote or a backslash comes back whole), a single-quoted one per YAML.
 */
function poznoteFrontMatterScalar(string $value): string
{
    $value = trim($value);
    $length = strlen($value);
    if ($length >= 2 && $value[0] === '"' && $value[$length - 1] === '"') {
        $decoded = json_decode($value);
        if (is_string($decoded)) {
            return $decoded;
        }
        return substr($value, 1, -1);
    }
    if ($length >= 2 && $value[0] === "'" && $value[$length - 1] === "'") {
        return str_replace("''", "'", substr($value, 1, -1));
    }
    return trim($value, '"\'');
}

/**
 * A relative path of the archive resolved from the directory $fromDir, or
 * null when it leaves the archive or is not relative.
 */
function poznoteImportResolvePath(string $fromDir, string $target): ?string
{
    if ($target === '' || preg_match('#^(?:[a-z][a-z0-9+.-]*:|/|\#)#i', $target)) {
        return null;
    }
    $parts = [];
    foreach (explode('/', $fromDir . $target) as $segment) {
        if ($segment === '' || $segment === '.') {
            continue;
        }
        if ($segment === '..') {
            if ($parts === []) {
                return null;
            }
            array_pop($parts);
            continue;
        }
        $parts[] = $segment;
    }
    return implode('/', $parts) . (substr($target, -1) === '/' ? '/' : '');
}

/**
 * The reverse of poznoteExportRewriteContent() for links between notes: a
 * relative link to a note file of the archive becomes index.php?note=<new
 * id>, one to a directory index.php?kanban=<new id>, and a line ![[path]]
 * naming a note of the archive becomes the embed marker of the new note.
 * Also what an Obsidian vault writes ([text](Other%20note.md)). Paths are
 * compared without case, as the archive may have been unpacked and zipped
 * again on a file system that ignores it.
 *
 * @param array<string, array{id:int, title:string}> $notes Lowercased archive path => note.
 * @param array<string, int> $folders Lowercased archive directory (ending with "/") => folder id.
 * @param callable(string):string|null $slug Section slug, for the embed's fallback link.
 */
function poznoteImportRewriteLinks(string $content, string $fromDir, array $notes, array $folders, ?callable $slug = null): string
{
    $find = function (string $target) use ($fromDir, $notes, $folders): ?array {
        $path = poznoteImportResolvePath($fromDir, rawurldecode($target));
        if ($path === null) {
            return null;
        }
        $key = mb_strtolower($path, 'UTF-8');
        if (isset($notes[$key])) {
            return ['note', $notes[$key]['id']];
        }
        $dirKey = rtrim($key, '/') . '/';
        if (isset($folders[$dirKey])) {
            return ['folder', $folders[$dirKey]];
        }
        return null;
    };

    // ![[path#section]] on its own line, written from the archive root
    $content = preg_replace_callback('/^([ \t]{0,3})!\[\[([^\]\n|#]+)(?:#([^\]\n|]*))?(?:\|[^\]\n]*)?\]\][ \t]*$/m', function ($m) use ($notes, $slug) {
        $key = mb_strtolower(trim($m[2]), 'UTF-8');
        $note = $notes[$key . '.md'] ?? $notes[$key . '.markdown'] ?? $notes[$key] ?? null;
        if ($note === null) {
            return $m[0];
        }
        $section = trim($m[3] ?? '');
        // A block reference (^id) is not a heading the note can scroll to
        $sectionSlug = $section !== '' && $section[0] !== '^' ? ($slug !== null ? $slug($section) : $section) : '';
        $label = $note['title'] . ($section !== '' ? ' › ' . $section : '');
        return $m[1] . '<div class="note-embed" data-note-embed="' . $note['id'] . '"'
            . ($section !== '' ? ' data-section="' . htmlspecialchars($section, ENT_QUOTES, 'UTF-8') . '"' : '') . '>'
            . '<a class="note-embed-link" href="index.php?note=' . $note['id'] . ($sectionSlug !== '' ? '#section-' . $sectionSlug : '') . '">'
            . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a></div>';
    }, $content) ?? $content;

    // [text](relative/path.md#fragment), [text](<path with spaces.md>), [text](../Folder/)
    $content = preg_replace_callback('/(?<!!)(\[[^\]\n]*\]\()(?:<([^<>\n]+)>|([^\s()<>]+))(\s+"[^"\n]*")?\)/', function ($m) use ($find) {
        $raw = $m[2] !== '' ? $m[2] : $m[3];
        $hash = strpos($raw, '#');
        $target = $hash === false ? $raw : substr($raw, 0, $hash);
        $fragment = $hash === false ? '' : substr($raw, $hash);
        if ($target === '' || !preg_match('#(?:\.(?:md|markdown)|/)$#i', $target)) {
            return $m[0];
        }
        $found = $find($target);
        if ($found === null) {
            return $m[0];
        }
        $destination = $found[0] === 'note' ? 'index.php?note=' . $found[1] . $fragment : 'index.php?kanban=' . $found[1];
        return $m[1] . $destination . ($m[4] ?? '') . ')';
    }, $content) ?? $content;

    return $content;
}
