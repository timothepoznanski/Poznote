<?php
/**
 * Poznote 7.0: every rich-text (HTML) note becomes a Markdown note.
 *
 * One conversion, used everywhere HTML can still turn up:
 *   - poznoteConvertHtmlNoteToMarkdown(): the content of one note. Pictures
 *     kept inline as data: URIs become attachments of the note, embedded
 *     Excalidraw diagrams cross the conversion untouched (scene included),
 *     the rest goes through the DOM converter of html_to_markdown.php and the
 *     result through the Markdown sanitizer.
 *   - poznoteMigrateHtmlNotes(): a whole account. Run by the database
 *     bootstrap when the schema is older than 57 (db_connect.php), which
 *     covers the update itself, an old backup being restored and a data
 *     folder copied from an older instance; called again explicitly at the
 *     end of every restore, and once per account at container start
 *     (maintenance/migrate-html-notes.php, docker/init.sh).
 *
 * Per note: the .md file is written, the row becomes type 'markdown' with the
 * Markdown in its entry column, the .html file is removed. The `updated` date
 * does not move (this is not an edit, and lists sorted by date must not be
 * reshuffled), and a locked note is converted like any other: the lock keeps
 * the author from rewriting the text, the format change is not theirs.
 *
 * Before that, an account moving from 6.x (or older) to 7.0 in place is
 * backed up whole, rich-text notes or not (poznoteBackUpAccountMovingTo7(),
 * called by the bootstrap): data/users/{id}/pre-7.0-html/
 * poznote_backup_before_7.0.zip, rewritten at each such update.
 *
 * Nothing is thrown away: the original HTML of every converted note is kept
 * in data/users/{id}/pre-7.0-html/{note id}.html, with a report.json saying
 * what Markdown could not keep for each note (lettered list numbering, table
 * column widths…). The note's snapshots are converted as well, otherwise the
 * Revisions page would no longer list them (it looks for the note's own
 * extension).
 *
 * A note that cannot be converted at all is kept in full: its HTML becomes an
 * ```html code block of the Markdown note, so its text is still there.
 */

require_once dirname(__DIR__) . '/html_to_markdown.php';
require_once __DIR__ . '/ai-note-diagrams.php';
require_once __DIR__ . '/html-sanitize.php';
require_once __DIR__ . '/excalidraw-note-html.php';

/** The rows that are rich-text notes: an empty or missing type always meant one */
const POZNOTE_LEGACY_HTML_NOTE_SQL = "(type IS NULL OR type = '' OR type = 'note' OR type = 'html')";

const POZNOTE_PRE_7_HTML_DIR = 'pre-7.0-html';

/**
 * The complete backup of the account taken just before its conversion, in
 * the pre-7.0-html folder: outside the storage quotas and the backups
 * (UserDataManager only counts its own folders), and deletable like the rest
 * of that folder. Restored into a 6.x instance, it gives the account back as
 * it was, rich-text notes included.
 */
const POZNOTE_PRE_7_BACKUP_NAME = 'poznote_backup_before_7.0.zip';

/** Account setting: the 7.0 notice (modals/conversion_notice_modal.php) is still to show */
const POZNOTE_CONVERSION_NOTICE_SETTING = 'html_conversion_notice';

/** The schema version that brought the conversion: a database below it is moving to 7.0 */
const POZNOTE_HTML_MIGRATION_SCHEMA = 57;

/**
 * Account setting: the bootstrap under way needs no backup of its own. Written
 * once the backup is taken, so a second request of the same update does not
 * take another one (which would hold notes already converted), and by a
 * restore, which brings an archive the user already has. The bootstrap drops
 * it when it stamps the schema version, so the next update from a 6.x
 * database backs up again.
 */
const POZNOTE_PRE_7_BACKUP_DONE_SETTING = 'pre7_backup_done';

function poznotePre7BackupPath(string $userDir): string
{
    return rtrim($userDir, '/') . '/' . POZNOTE_PRE_7_HTML_DIR . '/' . POZNOTE_PRE_7_BACKUP_NAME;
}

/** Bytes of the files under $dir, symbolic links not followed */
function poznoteDirectoryBytes(string $dir): int
{
    if (!is_dir($dir)) {
        return 0;
    }
    $total = 0;
    try {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->isFile() && !$file->isLink()) {
                $total += (int)$file->getSize();
            }
        }
    } catch (Throwable $e) {
        // unreadable folder: counted as what was read
    }
    return $total;
}

/**
 * Whether a backup of $estimate bytes fits: twice that free where it is kept,
 * so the update never fills the disk, and the archive itself free where it
 * is built when that is another filesystem. Pure, for the tests.
 */
function poznotePre7BackupFits(int $estimate, $freeHere, $freeTemp, bool $sameFilesystem): bool
{
    if ($freeHere === false || $freeHere < 2 * $estimate + 64 * 1024 * 1024) {
        return false;
    }
    if (!$sameFilesystem && ($freeTemp === false || $freeTemp < $estimate + 64 * 1024 * 1024)) {
        return false;
    }
    return true;
}

/**
 * The backup of the account before 7.0 converts it. Rewritten at each update
 * from 6.x (an account taken back to 6.x and updated again gets the state it
 * had in 6.x this time, not the one of its first update). Skipped when the
 * disk has no room for it: the conversion goes on anyway, a 7.0 instance
 * cannot show a rich-text note, and the original of every note stays in
 * pre-7.0-html. An archive from an earlier update is then left as it was.
 * Attachments kept in an S3 bucket are not copied: the conversion does not
 * touch them.
 *
 * @return string|null the archive, or null when none was written
 */
function poznoteMakePre7Backup(int $userId, string $userDir, ?callable $log = null): ?string
{
    $log = $log ?? static function (string $message): void {
        error_log('[poznote] ' . $message);
    };
    $target = poznotePre7BackupPath($userDir);
    $userDir = rtrim($userDir, '/');
    $keepDir = dirname($target);
    if (!is_dir($keepDir) && !@mkdir($keepDir, 0755, true) && !is_dir($keepDir)) {
        $log('pre-7.0 backup of account ' . $userId . ' skipped: cannot create ' . $keepDir);
        return null;
    }

    $estimate = poznoteDirectoryBytes($userDir . '/database')
        + poznoteDirectoryBytes($userDir . '/entries')
        + poznoteDirectoryBytes($userDir . '/attachments');
    $tempDir = sys_get_temp_dir();
    $sameFilesystem = @stat($keepDir)['dev'] === @stat($tempDir)['dev'];
    if (!poznotePre7BackupFits($estimate, @disk_free_space($keepDir), @disk_free_space($tempDir), $sameFilesystem)) {
        $log('pre-7.0 backup of account ' . $userId . ' skipped: not enough free disk space for about ' . $estimate . ' bytes');
        return null;
    }

    try {
        require_once dirname(__DIR__) . '/backup_zip.php';
        $built = buildUserBackupZip($userId, true);
    } catch (Throwable $e) {
        $built = ['success' => false, 'error' => $e->getMessage()];
    }
    if (empty($built['success']) || empty($built['zip_path'])) {
        $log('pre-7.0 backup of account ' . $userId . ' failed: ' . ($built['error'] ?? 'unknown error'));
        return null;
    }

    $tmp = $target . '.tmp-' . getmypid();
    $moved = @rename($built['zip_path'], $tmp) || (@copy($built['zip_path'], $tmp) && @unlink($built['zip_path']));
    if (!$moved || !@rename($tmp, $target)) {
        @unlink($tmp);
        @unlink($built['zip_path']);
        $log('pre-7.0 backup of account ' . $userId . ' failed: cannot write ' . $target);
        return null;
    }
    @chmod($target, 0640);
    $log('pre-7.0 backup of account ' . $userId . ' written to ' . $target);
    return $target;
}

/**
 * Whether a bootstrap moves this database from an older Poznote to 7.0. A
 * database created right now has nothing to back up, and one at 57 or above
 * was updated already. A database without a version (a very old one, or a
 * restored one, which carries the backup marker) counts as moving. Pure.
 */
function poznoteBootstrapMovesTo7(bool $isFreshDatabase, int $storedVersion): bool
{
    return !$isFreshDatabase && $storedVersion < POZNOTE_HTML_MIGRATION_SCHEMA;
}

/**
 * The backup of an account the bootstrap is moving to 7.0, whatever its notes
 * (an account without a single rich-text note is backed up too). Runs under
 * the lock of the conversion, and looks again once it holds it: another
 * request may have finished the update meanwhile, or taken the backup and
 * started converting, in which case a second archive would hold converted
 * notes and replace the good one.
 *
 * @return string|null the archive, or null when none was written
 */
function poznoteBackUpAccountMovingTo7(PDO $con, string $userDir, int $userId, ?callable $log = null): ?string
{
    $userDir = rtrim($userDir, '/');
    if (!is_dir($userDir)) {
        @mkdir($userDir, 0755, true);
    }
    $lock = @fopen($userDir . '/.html-migration.lock', 'c');
    if ($lock) {
        flock($lock, LOCK_EX);
    }
    try {
        $setting = $con->prepare('SELECT value FROM settings WHERE key = ?');
        $setting->execute(['schema_version']);
        $stored = $setting->fetchColumn();
        if ($stored !== false && (int)$stored >= POZNOTE_HTML_MIGRATION_SCHEMA) {
            return null;
        }
        $setting->execute([POZNOTE_PRE_7_BACKUP_DONE_SETTING]);
        if ($setting->fetchColumn() !== false) {
            return null;
        }
        $setting->closeCursor();

        $path = poznoteMakePre7Backup($userId, $userDir, $log);
        // Recorded even when the backup could not be made: every request of a
        // conversion left unfinished would otherwise build it again
        $con->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)')
            ->execute([POZNOTE_PRE_7_BACKUP_DONE_SETTING, '1']);
        return $path;
    } finally {
        if ($lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

/** The note types since 7.0: every text note is Markdown */
const POZNOTE_NOTE_TYPES = ['markdown', 'tasklist', 'excalidraw', 'linked'];

/**
 * The type a note written by something outside this version (a Git
 * repository, an archive, another account) gets: a former rich-text type
 * becomes markdown, a type this version knows stays, anything else is null.
 */
function poznoteNormalizeNoteType($type): ?string
{
    if (poznoteIsLegacyHtmlNoteType($type)) {
        return 'markdown';
    }
    $type = strtolower(trim((string)$type));
    return in_array($type, POZNOTE_NOTE_TYPES, true) ? $type : null;
}

/** Whether a note type is one of the old rich-text spellings */
function poznoteIsLegacyHtmlNoteType($type): bool
{
    return $type === null || in_array(strtolower(trim((string)$type)), ['', 'note', 'html'], true);
}

/**
 * Whether markup written as HTML is a whole Excalidraw note rather than a
 * text note: a drawing note keeps its scene in an excalidraw-data div
 * (api_save_excalidraw.php), whereas a diagram embedded in a text note keeps
 * it in the data-excalidraw attribute of its container. The old editor saved
 * some drawings as rich-text notes, and a notes archive names every drawing
 * {id}.html, so both arrive looking like rich-text notes.
 */
function poznoteHtmlIsExcalidrawNote(string $html): bool
{
    return strpos($html, 'excalidraw-data') !== false && poznoteReadExcalidrawNoteData($html) !== null;
}

/**
 * The Markdown of a rich-text note.
 *
 * @param int $noteId when > 0, data: pictures become attachments of this note
 *        (appended to $attachments); 0 keeps them inline
 * @param list<string>|null $losses what Markdown could not keep (codes of
 *        PoznoteHtmlToMarkdown::LOSS_*)
 */
function poznoteConvertHtmlNoteToMarkdown(string $html, int $noteId = 0, ?array &$attachments = null, ?array &$losses = null): string
{
    $attachments = is_array($attachments) ? $attachments : [];
    $losses = [];
    if (trim($html) === '') {
        return '';
    }

    if ($noteId > 0 && stripos($html, 'data:image/') !== false) {
        $extracted = poznoteExtractDataImagesFromHtml($html, $noteId, $attachments);
        $html = $extracted['content'];
        foreach ($extracted['new_attachments'] as $attachment) {
            $attachments[] = $attachment;
        }
    }

    try {
        $report = poznoteHtmlToMarkdownWithReport(aiHideEmbeddedDiagrams($html, false));
        $markdown = $report['markdown'];
        $losses = $report['losses'];
        if (strpos($markdown, AI_DIAGRAM_PREFIX) !== false) {
            // A diagram is a block of its own in a Markdown note
            $markdown = preg_replace(
                '~[ \t]*(!\[[^\]\n]*\]\(' . preg_quote(AI_DIAGRAM_PREFIX, '~') . '[^)\n]*\))[ \t]*~',
                "\n\n$1\n\n",
                $markdown
            ) ?? $markdown;
            $markdown = aiRestoreEmbeddedDiagrams($markdown, $html, true);
            $markdown = trim(preg_replace("/\n{3,}(?=<div)|(?<=<\/div>)\n{3,}/", "\n\n", $markdown) ?? $markdown, "\n");
        }
    } catch (Throwable $e) {
        error_log('[poznote] HTML to Markdown conversion failed: ' . $e->getMessage());
        $losses = ['conversion_failed'];
        $fence = str_repeat('`', 3);
        $markdown = $fence . "html\n" . preg_replace('/^(\s*```)/m', "\u{200B}$1", $html) . "\n" . $fence;
    }

    return sanitizeMarkdownContent($markdown);
}

/**
 * Whether content that came with no word about its format is HTML rather
 * than Markdown: a client written for Poznote 6 sends the HTML of a
 * rich-text note with no type at all.
 *
 * A wrong "yes" is the costly answer: Markdown run through the HTML
 * converter loses its line breaks and has its syntax escaped. So the
 * content must open with a tag, have no line written in Markdown block
 * syntax, and close a block element once what a Markdown note itself writes
 * as HTML is set aside: an aligned line (<p align="center">…</p>), a task
 * list embed, an embedded diagram. A client that knows what it sends says
 * so instead (poznoteContentIsDeclaredMarkdown()).
 *
 * $fromOldEditor: the save comes from the editor of a page loaded before
 * the 7.0 update, for a note that was a rich-text note (see
 * poznoteSaveComesFromPre7Editor()). What it holds is very likely HTML, so
 * the opening tag is not asked for (Chrome leaves the first typed line
 * bare: "Hello<div>second line</div>") and inline formatting the Markdown
 * editor never writes counts too.
 */
function poznoteContentLooksLikeHtml($content, bool $fromOldEditor = false): bool
{
    $content = ltrim((string)$content);
    if ($content === '') {
        return false;
    }
    if (preg_match('/^<(!doctype|html)\b/i', $content)) {
        return true;
    }
    if (!$fromOldEditor && $content[0] !== '<') {
        return false;
    }
    if (preg_match('/^(?: {0,3})(#{1,6}\s|[-*+]\s|\d+\.\s|>|```|\|)/m', $content)) {
        return false;
    }
    $rest = preg_replace([
        '/^ {0,3}<p\s+align\s*=\s*["\']?(?:left|center|right|justify)["\']?\s*>.*?<\/p>[ \t]*$/mi',
        '/<div\b(?=[^>]*\bclass\s*=\s*(["\'])[^"\']*\b(?:excalidraw-container|tasklist-embed)\b[^"\']*\1)[^>]*>[\s\S]*?<\/div>/i',
    ], '', $content);
    if (!is_string($rest)) {
        return false;
    }
    $closing = $fromOldEditor
        ? 'p|div|h[1-6]|ul|ol|li|table|blockquote|pre|b|i|strong|em|font'
        : 'p|div|h[1-6]|ul|ol|li|table|blockquote|pre';
    return preg_match('/<\/(?:' . $closing . ')>/i', $rest) === 1;
}

/**
 * A request that says its content is Markdown ("content_format":
 * "markdown"): the editor of this version does, so what it saves is never
 * looked at as possible HTML.
 *
 * @param mixed $input the decoded request body
 */
function poznoteContentIsDeclaredMarkdown($input): bool
{
    $format = is_array($input) ? ($input['content_format'] ?? null) : null;
    return is_string($format) && strtolower(trim($format)) === 'markdown';
}

/**
 * A save sent by the editor of a page loaded before the 7.0 update (a tab
 * left open across it, a draft it left in the browser), for a note the
 * update converted: an editor session, no declared format, and the note's
 * original HTML kept beside its Markdown.
 *
 * @param mixed $input the decoded request body
 */
function poznoteSaveComesFromPre7Editor($input, string $editorSessionId, int $noteId): bool
{
    if ($editorSessionId === '' || $noteId <= 0 || poznoteContentIsDeclaredMarkdown($input)) {
        return false;
    }
    if (!function_exists('getEntriesPath')) {
        return false;
    }
    return is_file(dirname((string)getEntriesPath()) . '/' . POZNOTE_PRE_7_HTML_DIR . '/' . $noteId . '.html');
}

/**
 * HTML arriving for a note (an old client, an import, a Git pull): its
 * Markdown, the pictures it kept inline stored as attachments of the note
 * and recorded on its row.
 */
function poznoteIncomingHtmlToMarkdown(PDO $con, int $noteId, string $html): string
{
    $attachments = [];
    if ($noteId > 0) {
        try {
            $stmt = $con->prepare('SELECT attachments FROM entries WHERE id = ?');
            $stmt->execute([$noteId]);
            $decoded = json_decode((string)$stmt->fetchColumn(), true);
            $attachments = is_array($decoded) ? $decoded : [];
        } catch (Throwable $e) {
            $attachments = [];
        }
    }
    $before = count($attachments);
    $markdown = poznoteConvertHtmlNoteToMarkdown(sanitizeHtml($html), $noteId, $attachments);
    if ($noteId > 0 && count($attachments) > $before) {
        try {
            $con->prepare('UPDATE entries SET attachments = ? WHERE id = ?')
                ->execute([json_encode($attachments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $noteId]);
        } catch (Throwable $e) {
            error_log('[poznote] could not record the pictures of note ' . $noteId . ': ' . $e->getMessage());
        }
    }
    return $markdown;
}

/**
 * <img src="data:image/…;base64,…"> pictures stored as attachments of the
 * note, the tag pointing at the attachment instead. A picture the note
 * already holds (same bytes) is reused.
 *
 * @return array{content: string, new_attachments: list<array>}
 */
function poznoteExtractDataImagesFromHtml(string $html, int $noteId, array $existingAttachments): array
{
    $newAttachments = [];
    if ($noteId <= 0 || stripos($html, 'data:image/') === false || !function_exists('poznoteStoreAttachmentContent')) {
        return ['content' => $html, 'new_attachments' => []];
    }

    $knownHashes = [];
    foreach ($existingAttachments as $attachment) {
        if (is_array($attachment) && !empty($attachment['content_sha1']) && !empty($attachment['id'])) {
            $knownHashes[$attachment['content_sha1']] = (string)$attachment['id'];
        }
    }

    $extensions = ['jpeg' => 'jpg', 'jpg' => 'jpg', 'png' => 'png', 'gif' => 'gif', 'webp' => 'webp', 'svg+xml' => 'svg', 'bmp' => 'bmp', 'vnd.microsoft.icon' => 'ico', 'x-icon' => 'ico'];
    $content = preg_replace_callback('/<img\b[^>]*>/i', function ($tagMatch) use ($noteId, $extensions, &$newAttachments, &$knownHashes) {
        $tag = $tagMatch[0];
        if (!preg_match('/\ssrc\s*=\s*(["\'])data:image\/([a-zA-Z0-9+.-]+);base64,([^"\']+)\1/i', $tag, $src, PREG_OFFSET_CAPTURE)) {
            return $tag;
        }
        $data = base64_decode(preg_replace('/\s+/', '', $src[3][0]) ?? '', true);
        if ($data === false || $data === '') {
            return $tag;
        }
        // The "data:image/png" of the tag is only a claim: the type stored
        // is the one read in the bytes, and bytes that are not an image are
        // never stored as one (GHSA-h4wr-xhhh-h432). The tag is then left
        // as it is, a picture the browser cannot draw.
        $mimeType = poznoteDetectedImageMimeType($data);
        if ($mimeType === null) {
            return $tag;
        }
        $hash = sha1($data);
        if (isset($knownHashes[$hash])) {
            $attachmentId = $knownHashes[$hash];
        } else {
            $subtype = substr($mimeType, strlen('image/'));
            $extension = $extensions[$subtype] ?? (preg_match('/\A[a-z0-9]{1,8}\z/', $subtype) ? $subtype : 'img');
            $attachmentId = uniqid();
            $filename = $attachmentId . '_' . time() . '.' . $extension;
            if (!poznoteStoreAttachmentContent($data, $filename, $mimeType)) {
                return $tag;
            }
            $alt = preg_match('/\salt\s*=\s*(["\'])(.*?)\1/is', $tag, $altMatch)
                ? trim(html_entity_decode($altMatch[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                : '';
            $newAttachments[] = [
                'id' => $attachmentId,
                'filename' => $filename,
                'original_filename' => $alt !== '' ? $alt . '.' . $extension : $filename,
                'file_size' => strlen($data),
                'file_type' => $mimeType,
                'uploaded_at' => date('Y-m-d H:i:s'),
                'content_sha1' => $hash,
            ];
            $knownHashes[$hash] = $attachmentId;
        }
        $newSrc = ' src="/api/v1/notes/' . $noteId . '/attachments/' . $attachmentId . '"';
        return substr_replace($tag, $newSrc, $src[0][1], strlen($src[0][0]));
    }, $html);

    return ['content' => $content ?? $html, 'new_attachments' => $newAttachments];
}

/**
 * Convert every rich-text note of the account behind $con.
 *
 * @param string $userDir data/users/{id} of that account
 * @return array{converted: int, retyped: int, failed: int, snapshots: int, losses: array<string, int>}
 */
/**
 * $noticeUserId: the update itself (the database bootstrap, or the startup
 * script). The 7.0 notice is left for the account's next visit. A restore or
 * a Git pull passes nothing: what they convert came from an archive or a
 * repository that is still there. The backup of the account is taken before,
 * by poznoteBackUpAccountMovingTo7().
 */
function poznoteMigrateHtmlNotes(PDO $con, string $userDir, ?callable $log = null, ?int $noticeUserId = null): array
{
    $stats = ['converted' => 0, 'retyped' => 0, 'failed' => 0, 'snapshots' => 0, 'losses' => []];
    $userDir = rtrim($userDir, '/');
    $log = $log ?? static function (string $message): void {
        error_log('[poznote] ' . $message);
    };

    try {
        $count = (int)$con->query('SELECT COUNT(*) FROM entries WHERE ' . POZNOTE_LEGACY_HTML_NOTE_SQL)->fetchColumn();
    } catch (Throwable $e) {
        return $stats; // no entries table yet
    }
    if ($count === 0) {
        $stats['snapshots'] += poznoteMigrateStrandedHtmlSnapshots($con, $userDir);
        return $stats;
    }

    // Two requests may open the account at the same moment: one converts,
    // the other waits and then finds nothing left to do
    if (!is_dir($userDir)) {
        @mkdir($userDir, 0755, true);
    }
    $lock = @fopen($userDir . '/.html-migration.lock', 'c');
    if ($lock) {
        flock($lock, LOCK_EX);
    }
    if (function_exists('set_time_limit')) {
        @set_time_limit(0);
    }

    try {
        $entriesDir = $userDir . '/entries';
        $keepDir = $userDir . '/' . POZNOTE_PRE_7_HTML_DIR;
        if (!is_dir($entriesDir)) {
            @mkdir($entriesDir, 0755, true);
        }
        $reportPath = $keepDir . '/report.json';
        $report = is_file($reportPath) ? (json_decode((string)file_get_contents($reportPath), true) ?: []) : [];
        $report += ['about' => 'Poznote 7.0 converted these rich-text notes to Markdown. The original HTML of each note is kept here as {id}.html; "losses" lists what Markdown could not keep.', 'notes' => []];

        $rows = $con->query('SELECT id, heading, entry, attachments FROM entries WHERE ' . POZNOTE_LEGACY_HTML_NOTE_SQL)->fetchAll(PDO::FETCH_ASSOC);
        $toExcalidraw = $con->prepare('UPDATE entries SET type = ? WHERE id = ? AND ' . POZNOTE_LEGACY_HTML_NOTE_SQL);
        $toMarkdown = $con->prepare("UPDATE entries SET type = 'markdown', entry = ?, attachments = ? WHERE id = ? AND " . POZNOTE_LEGACY_HTML_NOTE_SQL);

        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $htmlFile = $entriesDir . '/' . $id . '.html';
            $mdFile = $entriesDir . '/' . $id . '.md';
            try {
                $html = is_file($htmlFile) ? (string)file_get_contents($htmlFile) : (string)($row['entry'] ?? '');

                // A full Excalidraw note the old editor saved as type 'note'
                if (poznoteHtmlIsExcalidrawNote($html)) {
                    $toExcalidraw->execute(['excalidraw', $id]);
                    $stats['retyped']++;
                    continue;
                }

                $attachments = json_decode((string)($row['attachments'] ?? ''), true);
                $attachments = is_array($attachments) ? $attachments : [];
                $before = count($attachments);
                $losses = [];
                $markdown = poznoteConvertHtmlNoteToMarkdown($html, $id, $attachments, $losses);

                if ($html !== '') {
                    if (!is_dir($keepDir)) {
                        @mkdir($keepDir, 0755, true);
                    }
                    // Rewritten like the backup: a note converted again (an
                    // account taken back to 6.x) keeps its latest original
                    @file_put_contents($keepDir . '/' . $id . '.html', $html);
                }

                $tmp = $mdFile . '.tmp-' . getmypid();
                if (file_put_contents($tmp, $markdown) === false || !@rename($tmp, $mdFile)) {
                    @unlink($tmp);
                    throw new RuntimeException('cannot write ' . $mdFile);
                }
                @chmod($mdFile, 0644);

                $attachmentsJson = $attachments ? json_encode($attachments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : ($row['attachments'] ?? null);
                if (count($attachments) === $before && $before === 0) {
                    $attachmentsJson = $row['attachments'] ?? null;
                }
                $toMarkdown->execute([$markdown, $attachmentsJson, $id]);
                if (is_file($htmlFile)) {
                    @unlink($htmlFile);
                }

                $stats['snapshots'] += poznoteMigrateHtmlNoteSnapshots($userDir . '/snapshots/' . $id);
                $stats['converted']++;
                foreach ($losses as $loss) {
                    $stats['losses'][$loss] = ($stats['losses'][$loss] ?? 0) + 1;
                }
                $report['notes'][(string)$id] = [
                    'title' => (string)($row['heading'] ?? ''),
                    'losses' => $losses,
                    'converted_at' => date('c'),
                ];
            } catch (Throwable $e) {
                $stats['failed']++;
                $log('HTML note ' . $id . ' could not be converted to Markdown: ' . $e->getMessage());
            }
        }

        $stats['snapshots'] += poznoteMigrateStrandedHtmlSnapshots($con, $userDir);

        if ($report['notes'] && is_dir($keepDir)) {
            @file_put_contents($reportPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        if ($stats['converted'] > 0 && $noticeUserId !== null) {
            try {
                $con->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)')
                    ->execute([POZNOTE_CONVERSION_NOTICE_SETTING, '1']);
            } catch (Throwable $e) {
                $log('the 7.0 notice could not be recorded: ' . $e->getMessage());
            }
        }
        if ($stats['converted'] || $stats['retyped'] || $stats['failed']) {
            $log(sprintf(
                'Converted %d rich-text note(s) to Markdown in %s (%d snapshot file(s), %d Excalidraw note(s) retyped, %d failed)',
                $stats['converted'], $userDir, $stats['snapshots'], $stats['retyped'], $stats['failed']
            ));
        }
    } finally {
        if ($lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    return $stats;
}

/**
 * The .html snapshots of a converted note, in Markdown. Their pictures stay
 * as they were (an attachment address, or inline): a snapshot is a copy to
 * look at and restore, not a note of its own.
 */
function poznoteMigrateHtmlNoteSnapshots(string $snapshotDir): int
{
    if (!is_dir($snapshotDir)) {
        return 0;
    }
    $converted = 0;
    foreach (scandir($snapshotDir) ?: [] as $file) {
        if (!preg_match('/^(.+)\.html$/', $file, $m)) {
            continue;
        }
        $source = $snapshotDir . '/' . $file;
        $target = $snapshotDir . '/' . $m[1] . '.md';
        $html = @file_get_contents($source);
        if (!is_string($html)) {
            continue;
        }
        if (!is_file($target) && @file_put_contents($target, poznoteConvertHtmlNoteToMarkdown($html)) === false) {
            continue;
        }
        @unlink($source);
        $meta = $snapshotDir . '/' . $m[1] . '.meta.json';
        if (is_file($meta)) {
            $data = json_decode((string)file_get_contents($meta), true);
            if (is_array($data)) {
                $data['type'] = 'markdown';
                @file_put_contents($meta, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        }
        $converted++;
    }
    return $converted;
}

/**
 * The .html snapshots left behind by a note converted to Markdown before 7.0
 * (the Convert button kept the old snapshots in their old format, so the
 * Revisions page, which only lists the note's own extension, no longer showed
 * them). Converted here once, they come back in the note's history.
 */
function poznoteMigrateStrandedHtmlSnapshots(PDO $con, string $userDir): int
{
    $snapshotsDir = rtrim($userDir, '/') . '/snapshots';
    if (!is_dir($snapshotsDir)) {
        return 0;
    }
    $converted = 0;
    $isMarkdown = $con->prepare("SELECT 1 FROM entries WHERE id = ? AND type = 'markdown'");
    foreach (scandir($snapshotsDir) ?: [] as $noteDir) {
        if (!ctype_digit($noteDir) || !glob($snapshotsDir . '/' . $noteDir . '/*.html')) {
            continue;
        }
        try {
            $isMarkdown->execute([(int)$noteDir]);
            $markdown = $isMarkdown->fetchColumn() !== false;
            $isMarkdown->closeCursor();
        } catch (Throwable $e) {
            continue;
        }
        if ($markdown) {
            $converted += poznoteMigrateHtmlNoteSnapshots($snapshotsDir . '/' . $noteDir);
        }
    }
    return $converted;
}
