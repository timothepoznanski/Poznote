<?php
/**
 * Embedded notes on a public page (discussion 1853).
 *
 * A Markdown note can show another note, or one section of it, inside itself
 * (markdown_parser.php writes an empty <div class="note-embed"> for the marker
 * line or the Obsidian form ![[Title#Section]]; js/note-embed.js fills it in
 * the app). A public page fills it here, on the server, and only when the
 * visitor could open that note through a share anyway:
 * - the page was reached through a folder share and the note is in that
 *   folder or below it (not blocked on its own, not older than the share's
 *   age filter), the rules public_note.php applies to the note itself; or
 * - the note has its own public share, with no password and no restriction
 *   to named users, since the visitor proved nothing for that one.
 * Either way the note must not sit in a folder that asks this visitor for a
 * password or a name they have not given (lib/share-access.php).
 * A visitor who may edit a shared note cannot embed other notes in it, or the
 * page would read them out one id after the other
 * (poznoteVisitorEmbedsRefused(), applied when the edit is saved).
 * Anything else becomes a neutral notice that names nothing: the title of a
 * note that is not shared is not shown either.
 *
 * Three levels deep at most, and a note never shows itself again further
 * down. What would let the page's scripts take the embedded content for the
 * note's own (data-line, ids, editable checkboxes) is dropped.
 */

require_once __DIR__ . '/../share_passwords.php';

if (!defined('POZNOTE_NOTE_EMBED_MAX_DEPTH')) {
    define('POZNOTE_NOTE_EMBED_MAX_DEPTH', 3);
}

/** Every embed block markdown_parser.php writes, as it writes it. */
const POZNOTE_NOTE_EMBED_BLOCK = '#<div\b(?=[^>]*\bclass="note-embed")[^>]*>(?:(?!</div>).)*</div>#s';

/**
 * The attributes of an embed block: ['id' => int|null, 'path' => string,
 * 'section' => string, 'label' => string].
 */
function poznoteNoteEmbedTarget(string $block): array {
    $attr = static function (string $name) use ($block): string {
        if (preg_match('/\b' . preg_quote($name, '/') . '="([^"]*)"/', $block, $match)) {
            return html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
        }
        return '';
    };
    $id = $attr('data-note-embed');
    $label = '';
    if (preg_match('/<(?:a|span)\b[^>]*class="note-embed-link"[^>]*>(.*?)<\/(?:a|span)>/s', $block, $match)) {
        $label = trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES, 'UTF-8'));
    }
    return [
        'id' => ctype_digit($id) ? (int)$id : null,
        'path' => $attr('data-note-embed-path'),
        'section' => $attr('data-section'),
        'label' => $label,
    ];
}

/**
 * How the visitor of this public page may read note $noteId, or null when
 * they may not: ['folder_token' => ...] or ['token' => ...].
 *
 * $context: 'folder_token', 'folder_password' (its stored hash),
 * 'root_folder_id' and 'restriction_passed' when the page was reached through
 * a folder share; 'owner_id' and 'viewer_id', the account of the notes and
 * the person signed in; 'only_workspace', the workspace the page may not
 * show a note from outside of, if any.
 */
function poznotePublicNoteEmbedAccess(PDO $con, int $noteId, array $context): ?array {
    $stmt = $con->prepare('SELECT id, folder_id, workspace, updated FROM entries WHERE id = ? AND trash = 0');
    $stmt->execute([$noteId]);
    $entry = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$entry) {
        return null;
    }

    $protected = poznoteProtectedFolderAbove($con, (int)$entry['folder_id']);
    $visitor = array_intersect_key($context, ['owner_id' => 1, 'viewer_id' => 1])
        + ['password_waived' => $protected !== null && poznoteNoteIsFolderPasswordExempt($con, $noteId)];

    $folderToken = (string)($context['folder_token'] ?? '');
    $rootFolderId = (int)($context['root_folder_id'] ?? 0);
    if ($folderToken !== '' && $rootFolderId > 0 && $entry['folder_id'] !== null
        && poznoteFolderIsWithin($con, (int)$entry['folder_id'], $rootFolderId)) {
        $blocked = poznoteNoteBlockedFromFolderShare($con, $noteId, $rootFolderId);
        $cutoff = $context['age_cutoff'] ?? null;
        $tooOld = $cutoff !== null && (string)$entry['updated'] < (string)$cutoff;
        $gate = poznoteShareFolderGate($protected, $visitor + [
            'restriction_passed' => !empty($context['restriction_passed']),
            'folder_token' => $folderToken,
            'folder_password' => (string)($context['folder_password'] ?? ''),
        ]);
        if (!$blocked && !$tooOld && $gate === 'ok') {
            return ['folder_token' => $folderToken];
        }
    }

    $onlyWorkspace = (string)($context['only_workspace'] ?? '');
    if ($onlyWorkspace !== '' && (string)$entry['workspace'] !== $onlyWorkspace) {
        return null;
    }
    if (poznoteShareFolderGate($protected, $visitor) !== 'ok') {
        return null;
    }

    $shares = $con->prepare('SELECT token, password, allowed_users FROM shared_notes WHERE note_id = ? AND access_mode IS NOT NULL AND COALESCE(disabled, 0) = 0');
    $shares->execute([$noteId]);
    while ($share = $shares->fetch(PDO::FETCH_ASSOC)) {
        if ((string)($share['token'] ?? '') === '' || !empty($share['password'])) {
            continue;
        }
        if (poznoteShareAllowedUserIds($share['allowed_users'] ?? null) !== []) {
            continue;
        }
        return ['token' => (string)$share['token']];
    }

    return null;
}

/** The note an embed block names, by its id or by its path; null when none. */
function poznoteNoteEmbedTargetId(PDO $con, array $target, string $workspace): ?int {
    if ($target['id'] !== null || $target['path'] === '' || !function_exists('poznoteResolveNotePath')) {
        return $target['id'];
    }
    $outcome = poznoteResolveNotePath($con, $target['path'], $workspace !== '' ? $workspace : null);
    if (($outcome['status'] ?? '') !== 'ok' && $workspace !== '') {
        $outcome = poznoteResolveNotePath($con, $target['path'], null);
    }
    return ($outcome['status'] ?? '') === 'ok' ? (int)$outcome['note']['id'] : null;
}

/** Every embed a Markdown text shows: "what it names#section" => target. */
function poznoteNoteEmbedTargetsIn(string $markdown): array {
    if (stripos($markdown, 'note-embed') === false && strpos($markdown, '![[') === false) {
        return [];
    }
    $targets = [];
    if (preg_match_all(POZNOTE_NOTE_EMBED_BLOCK, parseMarkdown($markdown), $blocks)) {
        foreach ($blocks[0] as $block) {
            $target = poznoteNoteEmbedTarget($block);
            $targets[($target['id'] ?? $target['path']) . '#' . $target['section']] = $target;
        }
    }
    return $targets;
}

/**
 * Whether the text a visitor of a public share saves embeds a note they may
 * not. What the note already embedded stays allowed, section for section.
 * Something new is allowed only when the folder share they came through shows
 * that note to them anyway: a note's own public link stays a secret between
 * its owner and the people it was sent to.
 */
function poznoteVisitorEmbedsRefused(PDO $con, string $before, string $after, array $context): bool {
    $added = poznoteNoteEmbedTargetsIn($after);
    if ($added !== []) {
        $added = array_diff_key($added, poznoteNoteEmbedTargetsIn($before));
    }
    foreach ($added as $target) {
        $noteId = poznoteNoteEmbedTargetId($con, $target, (string)($context['workspace'] ?? ''));
        $access = $noteId !== null ? poznotePublicNoteEmbedAccess($con, $noteId, $context) : null;
        if (!isset($access['folder_token'])) {
            return true;
        }
    }
    return false;
}

/** Whether folder $folderId is $rootId or one of its descendants. */
function poznoteFolderIsWithin(PDO $con, int $folderId, int $rootId): bool {
    $stmt = $con->prepare('SELECT parent_id FROM folders WHERE id = ?');
    $current = $folderId;
    for ($guard = 0; $guard < 64; $guard++) {
        if ($current === $rootId) {
            return true;
        }
        $stmt->execute([$current]);
        $parent = $stmt->fetchColumn();
        if ($parent === false || $parent === null || $parent === '') {
            return false;
        }
        $current = (int)$parent;
    }
    return false;
}

/**
 * The heading $key names in $html (its slug, as a #1758 link carries it, or
 * its text as typed in ![[Title#Heading]]), and what follows it up to the
 * next heading of its level or above. Returns ['html' => ..., 'heading' =>
 * the heading's text], or null when the note has no such heading.
 */
function poznoteNoteEmbedSection(string $html, string $key): ?array {
    $wanted = trim($key);
    if ($wanted === '') {
        return null;
    }
    if (strpos($wanted, 'section-') === 0) {
        $wanted = substr($wanted, strlen('section-'));
    }
    $wantedSlug = poznoteSectionSlug($wanted);

    $doc = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div id="pz-embed-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $root = $doc->getElementById('pz-embed-root');
    if (!$root) {
        return null;
    }

    $xpath = new DOMXPath($doc);
    $nodes = $xpath->query('.//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6'
        . ' or (self::summary and contains(concat(" ", normalize-space(@class), " "), " toggle-h"))]', $root);
    $seen = [];
    $target = null;
    $fallback = null;
    foreach ($nodes as $node) {
        if ($xpath->query('ancestor::*[contains(concat(" ", normalize-space(@class), " "), " note-embed ")]', $node)->length > 0) {
            continue;
        }
        $base = poznoteSectionSlug(trim($node->textContent));
        if ($base === '') {
            continue;
        }
        $seen[$base] = ($seen[$base] ?? 0) + 1;
        $slug = $seen[$base] === 1 ? $base : $base . '-' . $seen[$base];
        if ($slug === $wanted || $slug === $wantedSlug) {
            $target = $node;
            break;
        }
        if ($fallback === null && $slug === preg_replace('/-\d+$/', '', $wanted)) {
            $fallback = $node;
        }
    }
    $target = $target ?? $fallback;
    if ($target === null) {
        return null;
    }

    // A heading inside a toggle or a callout: its section is that block
    $top = $target;
    while ($top->parentNode !== null && $top->parentNode !== $root) {
        $top = $top->parentNode;
    }
    if ($top->parentNode !== $root) {
        return null;
    }

    $level = poznoteNoteEmbedHeadingLevel($target);
    $out = '';
    for ($node = $top; $node !== null; $node = $node->nextSibling) {
        if ($node !== $top && $node instanceof DOMElement && preg_match('/^h([1-6])$/i', $node->nodeName, $match)
            && (int)$match[1] <= $level) {
            break;
        }
        $out .= $doc->saveHTML($node);
    }

    return ['html' => $out, 'heading' => trim($target->textContent)];
}

/**
 * The block a reference names (discussion 1853, "^id"): the paragraph or list
 * item a " ^id" ends (markdown_parser.php leaves an empty anchor there), or
 * the block just above a "^id" line of its own. A list item comes in a list
 * of its kind, numbered as it was. Same rules as takeBlock() of
 * js/note-embed.js. Returns the block's HTML, or null when the note has no
 * such block, or two of them (nothing is picked for the visitor).
 */
function poznoteNoteEmbedBlock(string $html, string $id): ?string {
    if (!preg_match('/^[A-Za-z0-9-]{1,64}$/', $id)) {
        return null;
    }
    $doc = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div id="pz-embed-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $root = $doc->getElementById('pz-embed-root');
    if (!$root) {
        return null;
    }

    $xpath = new DOMXPath($doc);
    $anchors = [];
    foreach ($xpath->query('.//*[@data-block-id]', $root) as $node) {
        if ($node instanceof DOMElement && $node->getAttribute('data-block-id') === $id
            && $xpath->query('ancestor::*[contains(concat(" ", normalize-space(@class), " "), " note-embed ")]', $node)->length === 0) {
            $anchors[] = $node;
        }
    }
    if (count($anchors) !== 1) {
        return null;
    }
    $anchor = $anchors[0];
    $hasClass = static function (DOMNode $node, string $class): bool {
        return $node instanceof DOMElement && in_array($class, preg_split('/\s+/', $node->getAttribute('class')) ?: [], true);
    };

    $block = null;
    if ($hasClass($anchor, 'md-block-id-line')) {
        $block = $anchor->previousSibling;
        while ($block !== null && (!$block instanceof DOMElement || $hasClass($block, 'blank-line') || $hasClass($block, 'md-block-id-line'))) {
            $block = $block->previousSibling;
        }
    } else {
        $textBlocks = ['p', 'li', 'dd', 'dt', 'td', 'th', 'blockquote', 'aside'];
        for ($node = $anchor->parentNode; $node !== null && $node !== $root; $node = $node->parentNode) {
            if (in_array(strtolower($node->nodeName), $textBlocks, true)) {
                $block = $node;
                break;
            }
        }
        // A paragraph of a loose list item: the item
        if ($block !== null && strtolower($block->nodeName) === 'p' && $block->parentNode !== null
            && strtolower($block->parentNode->nodeName) === 'li') {
            $block = $block->parentNode;
        }
        if ($block === null && $anchor->parentNode !== $root) {
            $block = $anchor->parentNode;
        }
    }
    if (!$block instanceof DOMElement) {
        return null;
    }

    $list = $block->parentNode;
    if (strtolower($block->nodeName) === 'li' && $list instanceof DOMElement && in_array(strtolower($list->nodeName), ['ul', 'ol'], true)) {
        $wrapper = $list->cloneNode(false);
        if ($wrapper instanceof DOMElement && strtolower($list->nodeName) === 'ol') {
            $start = (int)($list->getAttribute('start') ?: 1) ?: 1;
            $position = $start;
            foreach ($list->childNodes as $child) {
                if ($child === $block) {
                    break;
                }
                if ($child instanceof DOMElement && strtolower($child->nodeName) === 'li') {
                    $position++;
                }
            }
            $wrapper->setAttribute('start', (string)$position);
            $wrapper->setAttribute('style', 'counter-reset: item ' . ($position - 1) . ';');
        }
        $wrapper->appendChild($block);
        return $doc->saveHTML($wrapper);
    }
    return $doc->saveHTML($block);
}

function poznoteNoteEmbedHeadingLevel(DOMNode $node): int {
    if (preg_match('/^h([1-6])$/i', $node->nodeName, $match)) {
        return (int)$match[1];
    }
    if ($node instanceof DOMElement && preg_match('/\btoggle-h([1-6])\b/', $node->getAttribute('class'), $match)) {
        return (int)$match[1];
    }
    return 6;
}

/**
 * Drop what would let the page's scripts take the embedded content for the
 * note's own: source line numbers, ids, editable boxes.
 */
function poznoteNoteEmbedIsolate(string $html): string {
    $html = preg_replace('/\s(?:data-line|data-start-line|data-end-line|id)="[^"]*"/i', '', $html) ?? $html;
    $html = preg_replace('/\scontenteditable="true"/i', ' contenteditable="false"', $html) ?? $html;
    // Every checkbox read only, whether it was ticked or not
    $html = preg_replace_callback('/<input\b[^>]*>/i', static function (array $match): string {
        $tag = $match[0];
        if (stripos($tag, ' disabled') !== false) {
            return $tag;
        }
        return preg_replace('/\s*\/?>$/', ' disabled>', $tag) ?? $tag;
    }, $html) ?? $html;
    return $html;
}

/** A notice in place of the embedded note, naming nothing. */
function poznoteNoteEmbedNotice(string $text): string {
    return '<div class="note-embed" data-embed-state="unavailable"><div class="note-embed-body">'
        . '<p class="note-embed-message">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</p></div></div>';
}

/**
 * Fill every embed block of a public page's rendered note.
 *
 * $context:
 * - 'lang': the page's language
 * - 'host_note_id': the note the page shows
 * - 'workspace': its workspace (a path is looked up there first)
 * - 'folder_token', 'root_folder_id', 'age_cutoff'... : the folder share the
 *   page was reached through, if any (poznotePublicNoteEmbedAccess())
 * - 'base_url': the root the page's addresses start from
 * - 'attachment_cards': the owner's "Attachment links as cards" setting
 */
function poznotePublicRenderNoteEmbeds(PDO $con, string $html, array $context, int $depth = 1, ?array $chain = null): string {
    if (strpos($html, 'note-embed') === false) {
        return $html;
    }
    $chain = $chain ?? [(int)($context['host_note_id'] ?? 0)];
    $lang = (string)($context['lang'] ?? 'en');

    return preg_replace_callback(POZNOTE_NOTE_EMBED_BLOCK, static function (array $match) use ($con, $context, $depth, $chain, $lang): string {
        $unavailable = t('note_embed.public_unavailable', [], 'Embedded content that is not available on this page', $lang);
        $target = poznoteNoteEmbedTarget($match[0]);

        $noteId = poznoteNoteEmbedTargetId($con, $target, (string)($context['workspace'] ?? ''));
        if ($noteId === null || $depth > POZNOTE_NOTE_EMBED_MAX_DEPTH || in_array($noteId, $chain, true)) {
            return poznoteNoteEmbedNotice($unavailable);
        }

        $access = poznotePublicNoteEmbedAccess($con, $noteId, $context);
        if ($access === null) {
            return poznoteNoteEmbedNotice($unavailable);
        }

        $stmt = $con->prepare('SELECT heading, entry, type, linked_note_id FROM entries WHERE id = ? AND trash = 0');
        $stmt->execute([$noteId]);
        $note = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$note) {
            return poznoteNoteEmbedNotice($unavailable);
        }

        // A shortcut shows the note it points at, through the shortcut's share
        $sourceId = $noteId;
        if (($note['type'] ?? '') === 'linked' && !empty($note['linked_note_id'])) {
            $original = $con->prepare('SELECT entry, type FROM entries WHERE id = ? AND trash = 0');
            $original->execute([(int)$note['linked_note_id']]);
            $originalNote = $original->fetch(PDO::FETCH_ASSOC);
            if (!$originalNote || in_array((int)$note['linked_note_id'], $chain, true)) {
                return poznoteNoteEmbedNotice($unavailable);
            }
            $sourceId = (int)$note['linked_note_id'];
            $note['entry'] = $originalNote['entry'];
            $note['type'] = $originalNote['type'];
        }
        if (($note['type'] ?? 'markdown') !== 'markdown') {
            return poznoteNoteEmbedNotice($unavailable);
        }

        $source = '';
        $file = function_exists('getEntryFilename') ? getEntryFilename($sourceId, 'markdown') : '';
        if ($file !== '' && is_readable($file)) {
            $source = (string)file_get_contents($file);
        } else {
            $source = (string)($note['entry'] ?? '');
        }
        if (function_exists('replacePublicAudioEmbedIframes')) {
            $source = replacePublicAudioEmbedIframes($source);
        }
        $body = parseMarkdown($source, ['attachment_cards' => !empty($context['attachment_cards'])]);

        $sectionHtml = '';
        if (str_starts_with($target['section'], '^')) {
            $blockId = substr($target['section'], 1);
            $block = poznoteNoteEmbedBlock($body, $blockId);
            if ($block === null) {
                return poznoteNoteEmbedNotice($unavailable);
            }
            $body = $block;
            $sectionHtml = '<span class="note-embed-section">› ^' . htmlspecialchars($blockId, ENT_QUOTES, 'UTF-8') . '</span>';
        } elseif ($target['section'] !== '') {
            $section = poznoteNoteEmbedSection($body, $target['section']);
            if ($section === null) {
                return poznoteNoteEmbedNotice($unavailable);
            }
            $body = $section['html'];
            $sectionHtml = '<span class="note-embed-section">› ' . htmlspecialchars($section['heading'], ENT_QUOTES, 'UTF-8') . '</span>';
        }

        $body = poznoteNoteEmbedIsolate($body);
        $body = poznoteNoteEmbedRewriteAttachments($body, $sourceId, $noteId, $access, (string)($context['base_url'] ?? ''));
        // Embeds inside this one, one level further down
        $body = poznotePublicRenderNoteEmbeds($con, $body, $context, $depth + 1, array_merge($chain, [$noteId, $sourceId]));

        $baseUrl = rtrim((string)($context['base_url'] ?? ''), '/');
        $href = isset($access['token'])
            ? $baseUrl . '/public_note.php?token=' . rawurlencode($access['token'])
            : $baseUrl . '/public_note.php?id=' . $noteId . '&folder_token=' . rawurlencode($access['folder_token']);
        $title = (string)($note['heading'] ?? '');
        if ($title === '') {
            $title = t('index.note.new_note', [], 'New note', $lang);
        }

        return '<div class="note-embed" data-embed-state="done">'
            . '<div class="note-embed-header">'
            . '<a class="note-embed-title" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</a>'
            . $sectionHtml
            . '</div>'
            . '<div class="note-embed-body">' . $body . '</div>'
            . '</div>';
    }, $html) ?? $html;
}

/**
 * Address the embedded note's attachments through the share that lets the
 * visitor read it ($access), as public_note.php does for the note itself. A
 * shortcut's content carries its original note's id, which that share does
 * not name: it is readdressed through the shortcut.
 */
function poznoteNoteEmbedRewriteAttachments(string $html, int $sourceId, int $noteId, array $access, string $baseUrl): string {
    return preg_replace_callback('#(src|href)=(["\']?)(/?api/v1/notes/(\d+)/attachments/[^"\'\s>?]+)(?:\?[^"\'\s>]*)?(["\']?)#i', static function (array $m) use ($sourceId, $noteId, $access, $baseUrl): string {
        $path = $m[3];
        if ((int)$m[4] === $sourceId && $sourceId !== $noteId) {
            $path = str_replace('/notes/' . $sourceId . '/attachments/', '/notes/' . $noteId . '/attachments/', $path);
        } elseif ((int)$m[4] !== $noteId) {
            // Another note's file: the share does not name it
            return $m[0];
        }
        $url = rtrim($baseUrl, '/') . '/' . ltrim($path, '/');
        $url .= '?' . http_build_query($access);
        return $m[1] . '=' . $m[2] . $url . $m[5];
    }, $html) ?? $html;
}
