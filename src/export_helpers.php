<?php
/**
 * Shared export helper functions
 * Used by api_export_folder.php, api_export_structured.php, api_export_entries.php, api_export_note.php
 */

require_once __DIR__ . '/lib/structured-export.php';

/**
 * Build folder hierarchy to understand the structure
 */
function buildFolderTree($con, $workspace = null) {
    $query = 'SELECT id, name, parent_id FROM folders';
    $params = [];
    if ($workspace !== null) {
        $query .= ' WHERE workspace = ?';
        $params[] = $workspace;
    }
    $query .= ' ORDER BY CASE WHEN display_order > 0 THEN 0 ELSE 1 END, display_order, name COLLATE NOCASE ASC';
    
    $stmt = $con->prepare($query);
    $stmt->execute($params);
    $folders = [];
    $folderMap = [];
    
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $folders[] = $row;
        $folderMap[$row['id']] = $row;
    }
    
    return ['folders' => $folders, 'folderMap' => $folderMap];
}

/**
 * Sanitize folder/file name for filesystem
 */
function sanitizeFilename($name) {
    return poznoteExportFileName((string)$name);
}

/**
 * Get the folder path in the ZIP archive for a given folder_id (relative to the export root)
 * @param int|null $folder_id
 * @param array $folderMap
 * @param int|null $rootFolderId If set, stop traversal at this folder (used for single-folder exports)
 */
function getFolderZipPath($folder_id, $folderMap, $rootFolderId = null) {
    if ($folder_id === null || $folder_id === 0) {
        return '';
    }
    if ($rootFolderId !== null && $folder_id == $rootFolderId) {
        return '';
    }
    
    $path = [];
    $currentId = $folder_id;
    $maxDepth = 50;
    $depth = 0;
    
    while ($currentId !== null && $depth < $maxDepth) {
        if (!isset($folderMap[$currentId])) {
            break;
        }
        if ($rootFolderId !== null && $currentId == $rootFolderId) {
            break;
        }
        
        $folder = $folderMap[$currentId];
        array_unshift($path, sanitizeFilename($folder['name']));
        $currentId = $folder['parent_id'];
        $depth++;
    }
    
    return !empty($path) ? implode('/', $path) . '/' : '';
}

/**
 * Get all folder IDs that are children of a given folder (recursive)
 */
function getChildFolderIds($folder_id, $folders) {
    $childIds = [];
    foreach ($folders as $folder) {
        if ($folder['parent_id'] == $folder_id) {
            $childIds[] = $folder['id'];
            $childIds = array_merge($childIds, getChildFolderIds($folder['id'], $folders));
        }
    }
    return $childIds;
}

/**
 * Add YAML front matter to Markdown content.
 *
 * Dates are ISO 8601 in the user's time zone with their offset, so the
 * import gets back the same instant wherever it runs. $extra may give
 * 'workspace' (written when the archive holds several) and 'attachments'
 * (lines "[original name](relative path)", every file of the note, so the
 * import attaches them all under their real names, including those the
 * text does not show).
 */
function addFrontMatterToMarkdown($content, $metadata, $con, array $extra = []) {
    $title = $metadata['heading'] ?? 'New note';
    $tags = $metadata['tags'] ?? '';
    $favorite = !empty($metadata['favorite']) ? 'true' : 'false';
    $timezone = function_exists('getUserTimezone') ? (string)getUserTimezone() : 'UTC';
    $created = poznoteExportDateWithOffset((string)($metadata['created'] ?? ''), $timezone);
    $updated = poznoteExportDateWithOffset((string)($metadata['updated'] ?? ''), $timezone);
    $folder_id = $metadata['folder_id'] ?? null;
    $noteType = $metadata['type'] ?? 'markdown';
    $json = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    $tagsList = [];
    if (!empty($tags)) {
        $tagsList = array_filter(array_map('trim', explode(',', $tags)));
    }

    $folderPath = '';
    if ($folder_id) {
        $folderPath = getFolderPath($folder_id, $con);
    }

    $frontMatter = "---\n";
    $frontMatter .= "title: " . json_encode($title, $json) . "\n";

    if (!empty($tagsList)) {
        $frontMatter .= "tags:\n";
        foreach ($tagsList as $tag) {
            $frontMatter .= "  - " . json_encode($tag, $json) . "\n";
        }
    }

    if (!empty($extra['workspace'])) {
        $frontMatter .= "workspace: " . json_encode((string)$extra['workspace'], $json) . "\n";
    }

    if (!empty($folderPath)) {
        $frontMatter .= "folder: " . json_encode($folderPath, $json) . "\n";
    }

    if ($noteType === 'tasklist') {
        $frontMatter .= "type: tasklist\n";
    }

    $frontMatter .= "favorite: " . $favorite . "\n";

    if (!empty($created)) {
        $frontMatter .= "created: " . json_encode($created, $json) . "\n";
    }

    if (!empty($updated)) {
        $frontMatter .= "updated: " . json_encode($updated, $json) . "\n";
    }

    if (!empty($extra['attachments'])) {
        $frontMatter .= "attachments:\n";
        foreach ($extra['attachments'] as $line) {
            $frontMatter .= "  - " . json_encode((string)$line, $json) . "\n";
        }
    }

    $frontMatter .= "---\n\n";

    return $frontMatter . $content;
}

/**
 * Remove code block copy buttons from HTML export
 */
function removeCopyButtonsFromHtml($html) {
    if ($html === '' || $html === null) {
        return $html;
    }

    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();

    $xpath = new DOMXPath($dom);
    // Code block UI affordances (copy / delete / language badge / line numbers
    // / word wrap / fold chevron and its line count)
    $actionButtons = $xpath->query("//*[contains(@class, 'code-block-copy-btn') or contains(@class, 'code-block-delete-btn') or contains(@class, 'code-block-lang-btn') or contains(@class, 'code-block-line-numbers-btn') or contains(@class, 'code-block-wrap-btn') or contains(@class, 'code-block-collapse-btn') or contains(@class, 'code-block-collapsed-summary') or contains(@class, 'code-block-more-btn') or contains(@class, 'code-block-label-btn')]");
    foreach ($actionButtons as $button) {
        $button->parentNode->removeChild($button);
    }

    // Strip the xml processing instruction added above for UTF-8 handling
    return preg_replace('/^<\?xml[^>]*\?>\s*/', '', $dom->saveHTML());
}

/**
 * Add a download attribute to <a> tags pointing at exported attachment files so
 * browsers save the file instead of navigating to it when the export is opened locally.
 * $downloadNames maps the exported basename (attachment id + extension) to the
 * original filename used as the suggested download name.
 *
 * backup_zip.php carries its own copy (it stays standalone to be usable from the
 * S3 backup worker); keep both in sync.
 */
function addDownloadAttributesToAttachmentLinks($html, $downloadNames) {
    if ($html === '' || $html === null) {
        return $html;
    }

    return preg_replace_callback(
        '#<a\b[^>]*href=("|\')(?:\.\./)*attachments/([^"\'?\#]+)(?:[?\#][^"\']*)?\1[^>]*>#i',
        function ($matches) use ($downloadNames) {
            $tag = $matches[0];

            // Keep the click-to-view behavior of image preview wrappers; their
            // caption link is the download entry point
            if (stripos($tag, 'note-attachment-preview-media') !== false) {
                return $tag;
            }

            // Skip tags that already carry a download attribute (compare with
            // quoted values blanked out so title="Download ..." does not match)
            $tagWithoutValues = preg_replace('/"[^"]*"|\'[^\']*\'/', '""', $tag);
            if (preg_match('/\sdownload\b/i', $tagWithoutValues)) {
                return $tag;
            }

            $basename = $matches[2];
            $downloadAttr = ' download';
            if (isset($downloadNames[$basename]) && $downloadNames[$basename] !== '') {
                $downloadAttr = ' download="' . htmlspecialchars($downloadNames[$basename], ENT_QUOTES, 'UTF-8') . '"';
            }

            return '<a' . $downloadAttr . substr($tag, 2);
        },
        $html
    );
}

/**
 * The due date of a task in Markdown: " 📅 2026-11-25", the Obsidian Tasks
 * marker, with " 14:30" after it when the task has a time. '' without a
 * valid date. Read back by convertMarkdownCheckboxListToTasklistJson().
 *
 * @param mixed $dueAt Stored dueAt ('Y-m-d' or 'Y-m-d\TH:i').
 */
function tasklistDueMarkdownMarker($dueAt): string {
    if (!is_string($dueAt) || !preg_match('/^(\d{4}-\d{2}-\d{2})(?:[T ](\d{2}:\d{2}))?/', trim($dueAt), $parts)) {
        return '';
    }
    return ' 📅 ' . $parts[1] . (isset($parts[2]) ? ' ' . $parts[2] : '');
}

/**
 * One checkbox item of a task list in Markdown. A text written on several
 * lines (Shift+Enter) keeps its line breaks: each following line is indented
 * under the checkbox, so it stays in the item instead of ending the list, and
 * the import joins it back. Empty lines stay empty.
 */
function tasklistMarkdownItem(string $indent, string $checkbox, string $text): string {
    $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
    $out = $indent . '- ' . $checkbox . ' ' . array_shift($lines) . "\n";
    foreach ($lines as $line) {
        $out .= (trim($line) === '' ? '' : $indent . '  ' . $line) . "\n";
    }
    return $out;
}

/**
 * Convert tasklist JSON to Markdown checkbox format
 */
function convertTasklistToMarkdown($jsonContent) {
    $jsonContent = preg_replace('/^\xEF\xBB\xBF/', '', $jsonContent);

    $tasks = json_decode($jsonContent, true);

    if (!is_array($tasks) || empty($tasks)) {
        return '';
    }

    $markdown = '';

    foreach ($tasks as $task) {
        $text = isset($task['text']) && is_scalar($task['text']) ? trim((string) $task['text']) : '';
        $completed = !empty($task['completed']);
        $priority = getTasklistTaskPriority($task);

        if ($text === '') {
            continue;
        }

        $checkbox = $completed ? '[x]' : '[ ]';

        // Priority (#1730): high keeps the bold text and ⭐ of the important
        // star, medium and low take the Obsidian Tasks markers; the import
        // (convertMarkdownCheckboxListToTasklistJson) reads all three back.
        // Bold goes round each line: ** does not span a line break.
        if ($priority === 'high') {
            $text = implode("\n", array_map(function ($line) {
                return trim($line) === '' ? $line : '**' . trim($line) . '**';
            }, explode("\n", $text)));
        }
        $suffix = $priority === null ? '' : (['high' => ' ⭐', 'medium' => ' 🔼', 'low' => ' 🔽'][$priority] ?? '');

        // Due date, after the priority as Obsidian Tasks writes them
        $suffix .= tasklistDueMarkdownMarker($task['dueAt'] ?? null);

        $markdown .= tasklistMarkdownItem('', $checkbox, $text . $suffix);

        // Subtasks: checkbox lines indented under their task, which is what
        // convertMarkdownCheckboxListToTasklistJson() reads back on import
        foreach (getTasklistSubtasks($task) as $subtask) {
            $markdown .= tasklistMarkdownItem('    ', $subtask['completed'] ? '[x]' : '[ ]', $subtask['text']);
        }
    }

    return $markdown;
}

/**
 * Writes a structured export into $zip: one file per note named after its
 * title, a directory per folder, the attachments in attachments/, and the
 * README given. Shared by the export of a workspace (or of all of them) and
 * the export of a folder.
 *
 * - $workspace null and $rootFolderId null: every workspace, each in a
 *   directory of its own, so notes of two workspaces never share a path.
 * - $rootFolderId: that folder (a directory at the root) and what it holds.
 *
 * Two notes that would get the same path (same title once the characters
 * file systems refuse are replaced, or differing only in case) are both
 * kept, the later one as "Title (1)". Links to notes, folders and
 * attachments of the archive become relative paths, which the import turns
 * back into links (poznoteImportRewriteLinks()).
 *
 * @return array{notes:int, s3_failed:bool}
 */
function poznoteWriteStructuredExport(PDO $con, ZipArchive $zip, ?string $stagingDir, ?string $workspace, ?int $rootFolderId, bool $skipS3Attachments, string $readme): array {
    $taken = [];
    $zip->addFromString(POZNOTE_STRUCTURED_EXPORT_README, $readme);
    $taken[mb_strtolower(POZNOTE_STRUCTURED_EXPORT_README, 'UTF-8')] = true;
    $taken['attachments/'] = true;

    // Directory of each workspace when the archive holds all of them
    $allWorkspaces = ($workspace === null && $rootFolderId === null);
    $workspaceDirs = [];
    if ($allWorkspaces) {
        $names = $con->query('SELECT name FROM workspaces ORDER BY name COLLATE NOCASE')->fetchAll(PDO::FETCH_COLUMN);
        $used = $con->query("SELECT DISTINCT workspace FROM entries WHERE trash = 0 UNION SELECT DISTINCT workspace FROM folders")->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_unique(array_merge($names, $used)) as $name) {
            if (is_string($name) && $name !== '') {
                $workspaceDirs[$name] = poznoteExportClaimPath($taken, '', poznoteExportFileName($name), '/');
            }
        }
    }

    // Directory of each folder
    $folderDirs = [];
    if ($allWorkspaces) {
        foreach ($workspaceDirs as $name => $prefix) {
            $tree = buildFolderTree($con, $name);
            $folderDirs += poznoteExportFolderDirs($tree['folders'], $prefix, null, $taken);
        }
    } else {
        $tree = buildFolderTree($con, $workspace);
        $folderDirs = poznoteExportFolderDirs($tree['folders'], '', $rootFolderId, $taken);
    }

    // Notes (shortcuts point at a note that is exported in its own right)
    $query = "SELECT id, heading, type, folder_id, workspace, tags, favorite, created, updated, attachments
              FROM entries WHERE trash = 0 AND (type IS NULL OR type != 'linked')";
    $params = [];
    if ($rootFolderId !== null) {
        $ids = array_keys($folderDirs);
        if ($ids === []) {
            $ids = [0];
        }
        $query .= ' AND folder_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        $params = $ids;
    } elseif ($workspace !== null) {
        $query .= ' AND workspace = ?';
        $params[] = $workspace;
    }
    $query .= ' ORDER BY workspace, folder_id, heading COLLATE NOCASE, id';
    $stmt = $con->prepare($query);
    $stmt->execute($params);
    $notes = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // First pass: every path, so that a link can point at a note written later
    $notePaths = [];
    $attachmentPaths = [];   // attachment id => path in the archive
    $attachmentFiles = [];   // attachment id => stored filename
    $attachmentNames = [];   // basename in the archive => original filename
    $dirsWithNotes = [];
    foreach ($notes as $i => $row) {
        $type = $row['type'] ?: 'markdown';
        $folderId = $row['folder_id'] !== null ? (int)$row['folder_id'] : null;
        if ($folderId !== null && isset($folderDirs[$folderId])) {
            $dir = $folderDirs[$folderId];
        } elseif ($allWorkspaces) {
            $name = (string)$row['workspace'];
            if (!isset($workspaceDirs[$name])) {
                $workspaceDirs[$name] = poznoteExportClaimPath($taken, '', poznoteExportFileName($name), '/');
            }
            $dir = $workspaceDirs[$name];
        } else {
            $dir = '';
        }
        $extension = ($type === 'markdown' || $type === 'tasklist') ? '.md' : '.html';
        $notePaths[(int)$row['id']] = poznoteExportClaimPath($taken, $dir, poznoteExportFileName((string)($row['heading'] ?: 'New note')), $extension);
        $notes[$i]['_dir'] = $dir;
        $dirsWithNotes[$dir] = true;

        $attachments = json_decode((string)($row['attachments'] ?? ''), true);
        $notes[$i]['_attachments'] = [];
        if (is_array($attachments)) {
            foreach ($attachments as $attachment) {
                if (!isset($attachment['id'], $attachment['filename']) || !is_string($attachment['filename'])) {
                    continue;
                }
                $id = (string)$attachment['id'];
                $ext = pathinfo($attachment['filename'], PATHINFO_EXTENSION);
                $base = $id . ($ext !== '' ? '.' . $ext : '');
                $attachmentPaths[$id] = 'attachments/' . $base;
                $attachmentFiles[$id] = $attachment['filename'];
                $attachmentNames[$base] = (string)($attachment['original_filename'] ?? $attachment['filename']);
                $notes[$i]['_attachments'][] = $id;
            }
        }
    }

    $map = ['notes' => $notePaths, 'folders' => $folderDirs, 'attachments' => $attachmentPaths];

    // Second pass: the files
    $written = 0;
    $entryStmt = $con->prepare('SELECT entry FROM entries WHERE id = ?');
    foreach ($notes as $row) {
        $noteId = (int)$row['id'];
        $type = $row['type'] ?: 'markdown';
        $path = $notePaths[$noteId];
        $fromDir = $row['_dir'];

        $file = getEntryFilename($noteId, $type);
        $content = (is_file($file) && is_readable($file)) ? file_get_contents($file) : false;
        if ($content === false) {
            // A note created by the API without content has no file yet
            $entryStmt->execute([$noteId]);
            $content = (string)($entryStmt->fetchColumn() ?: '');
        }

        if (substr($path, -3) === '.md') {
            if ($type === 'tasklist') {
                $content = convertTasklistToMarkdown($content);
            }
            $content = poznoteExportRewriteContent($content, $fromDir, $map);
            $listed = [];
            foreach ($row['_attachments'] as $attachmentId) {
                $base = basename($attachmentPaths[$attachmentId]);
                $listed[] = '[' . $attachmentNames[$base] . '](' . poznoteExportRelativePath($fromDir, $attachmentPaths[$attachmentId]) . ')';
            }
            $content = addFrontMatterToMarkdown($content, $row, $con, [
                'workspace' => $allWorkspaces ? (string)$row['workspace'] : '',
                'attachments' => $listed,
            ]);
        } else {
            $content = removeCopyButtonsFromHtml($content);
            $content = poznoteExportRewriteContent($content, $fromDir, $map);
            $content = addDownloadAttributesToAttachmentLinks($content, $attachmentNames);
        }

        poznoteExportAddRewrittenFile($zip, $stagingDir, $path, $content);
        $written++;
    }

    // Attachments, read from the disk or fetched from the bucket (unless the
    // lighter-zip option was checked)
    foreach ($attachmentFiles as $attachmentId => $filename) {
        $local = $skipS3Attachments
            ? poznoteAttachmentLocalOnlyFile($filename)
            : poznoteAttachmentLocalFile($filename);
        if ($local !== null) {
            $zip->addFile($local, $attachmentPaths[$attachmentId]);
        }
    }
    // A bucket error means the fetches after it were skipped, so the archive
    // may silently miss attachments: the caller refuses to ship it.
    $s3Failed = $attachmentFiles !== [] && !$skipS3Attachments
        && class_exists('AttachmentStorage') && AttachmentStorage::remoteFailedThisRequest();

    // Empty folders (and empty workspaces) survive as a .gitkeep, which the
    // import reads back as a folder
    $dirs = array_merge(array_values($folderDirs), array_values($workspaceDirs));
    foreach ($dirs as $dir) {
        if (isset($dirsWithNotes[$dir])) {
            continue;
        }
        $hasChild = false;
        foreach ($dirs as $other) {
            if ($other !== $dir && strpos($other, $dir) === 0) {
                $hasChild = true;
                break;
            }
        }
        if (!$hasChild) {
            $zip->addFromString($dir . '.gitkeep', '');
        }
    }

    return ['notes' => $written, 's3_failed' => $s3Failed];
}
