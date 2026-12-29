<?php
/**
 * Shared note-import helpers.
 *
 * These functions are used by restore_import.php (the Settings > Import page)
 * and by api_import_dropped_notes.php (drag-and-drop import from the sidebar).
 * They expect config.php, functions.php and db_connect.php to be loaded already.
 */

if (!defined('POZNOTE_IMPORT_HELPERS_LOADED')) {
    define('POZNOTE_IMPORT_HELPERS_LOADED', true);
    require_once __DIR__ . '/lib/html-note-migration.php';
    require_once __DIR__ . '/lib/structured-export.php';

function extractTaskListFromHTML($htmlContent) {
    $tasks = [];
    
    // Use DOMDocument to parse HTML
    $dom = new DOMDocument();
    @$dom->loadHTML($htmlContent, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    
    $xpath = new DOMXPath($dom);
    $taskItems = $xpath->query('//div[contains(@class, "task-item")]');
    
    foreach ($taskItems as $taskItem) {
        $taskId = $taskItem->getAttribute('data-task-id');
        if (!$taskId) continue;
        
        $classes = $taskItem->getAttribute('class');
        $completed = strpos($classes, 'completed') !== false;
        // Priority (#1730): data-priority, or the older important class
        $priority = normalizeTasklistPriority($taskItem->getAttribute('data-priority'));
        if (!is_string($priority)) {
            $priority = preg_match('/\bimportant\b/', $classes) ? 'high' : null;
        }
        
        // Find task text
        $textSpan = $xpath->query('.//span[contains(@class, "task-text")]', $taskItem)->item(0);
        $text = $textSpan ? trim($textSpan->textContent) : '';
        
        $task = setTasklistTaskPriority([
            'id' => floatval($taskId),
            'text' => $text,
            'completed' => $completed,
            'important' => false
        ], $priority);

        // Subtask rows sit inside their task (renderTasks in js/tasklist-render.js)
        $subtasks = [];
        foreach ($xpath->query('.//div[contains(@class, "task-subitem")]', $taskItem) as $subItem) {
            $subTextSpan = $xpath->query('.//span[contains(@class, "task-subitem-text")]', $subItem)->item(0);
            $subText = $subTextSpan ? trim($subTextSpan->textContent) : '';
            if ($subText === '') continue;

            $subId = $subItem->getAttribute('data-subtask-id');
            $subtasks[] = [
                'id' => $subId !== '' ? floatval($subId) : generateImportedTaskId(),
                'text' => $subText,
                'completed' => strpos($subItem->getAttribute('class'), 'completed') !== false
            ];
        }
        if (!empty($subtasks)) {
            $task['subtasks'] = $subtasks;
        }

        $tasks[] = $task;
    }
    
    return json_encode($tasks);
}

/**
 * Remove all <style> tags from HTML content
 * @param string $htmlContent The HTML content to clean
 * @return string The HTML content without <style> tags
 */
function removeStyleTags($htmlContent) {
    // Remove all <style>...</style> tags and their content
    // Using case-insensitive pattern to match <style>, <STYLE>, etc.
    $cleaned = preg_replace('/<style[^>]*>.*?<\/style>/is', '', $htmlContent);
    return $cleaned !== null ? $cleaned : $htmlContent;
}

/**
 * Parse YAML front matter from Markdown content
 * Returns array with 'metadata' and 'content' keys
 */
function parseFrontMatter($content) {
    $metadata = [];
    $bodyContent = $content;
    
    // Normalize line endings to \n (handle CRLF, CR, and LF)
    $content = str_replace(["\r\n", "\r"], "\n", $content);
    
    // Check if content starts with YAML front matter (---)
    if (preg_match('/^---\s*\n(.*?)\n---\s*\n(.*)$/s', $content, $matches)) {
        $yamlContent = $matches[1];
        $bodyContent = $matches[2];
        
        // Parse YAML manually (improved parser)
        $lines = explode("\n", $yamlContent);
        $currentArray = null;
        $lineCount = count($lines);
        
        for ($i = 0; $i < $lineCount; $i++) {
            $line = $lines[$i];
            $trimmedLine = trim($line);
            
            // Skip empty lines
            if (empty($trimmedLine)) continue;
            
            // Check for array item (starts with - after optional spaces)
            if (preg_match('/^\s*-\s+(.+)$/', $line, $arrayMatch)) {
                if ($currentArray !== null) {
                    $metadata[$currentArray][] = poznoteFrontMatterScalar($arrayMatch[1]);
                }
                continue;
            }
            
            // Check for key-value pair
            if (preg_match('/^([a-zA-Z_][a-zA-Z0-9_]*)\s*:\s*(.*)$/', $trimmedLine, $kvMatch)) {
                $key = $kvMatch[1];
                $value = trim($kvMatch[2]);
                
                // Check if value is empty or if next line is an array item
                $nextLineIsArray = false;
                if ($i + 1 < $lineCount) {
                    $nextLine = trim($lines[$i + 1]);
                    if (preg_match('/^-\s+/', $nextLine)) {
                        $nextLineIsArray = true;
                    }
                }
                
                if (empty($value) || $nextLineIsArray) {
                    // This key will have array values
                    $currentArray = $key;
                    $metadata[$key] = [];
                    
                    // If value is not empty but next line is array, treat value as scalar
                    if (!empty($value) && !$nextLineIsArray) {
                        $value = poznoteFrontMatterScalar($value);
                        if ($value === 'true') {
                            $value = true;
                        } elseif ($value === 'false') {
                            $value = false;
                        }
                        $metadata[$key] = $value;
                        $currentArray = null;
                    }
                } else {
                    // Scalar value
                    $currentArray = null;
                    
                    // Check if value is an inline array: [item1, item2, item3]
                    if (preg_match('/^\[(.*)\]$/', $value, $arrayMatch)) {
                        $items = explode(',', $arrayMatch[1]);
                        $metadata[$key] = array_map(function($item) {
                            return trim(trim($item), '"\'');
                        }, $items);
                    } else {
                        $isQuoted = $value !== '' && ($value[0] === '"' || $value[0] === "'");
                        $value = poznoteFrontMatterScalar($value);

                        // Convert boolean strings to actual booleans (a quoted
                        // "true" is a string, a title can be that word)
                        if (!$isQuoted && $value === 'true') {
                            $value = true;
                        } elseif (!$isQuoted && $value === 'false') {
                            $value = false;
                        }

                        $metadata[$key] = $value;
                    }
                }
            }
        }
    }
    
    return [
        'metadata' => $metadata,
        'content' => $bodyContent
    ];
}

/**
 * Convert Markdown checkbox list content to Poznote tasklist JSON.
 * Returns JSON string, or null when the content does not look like a tasklist.
 */
function convertMarkdownCheckboxListToTasklistJson($markdownContent) {
    $markdownContent = str_replace(["\r\n", "\r"], "\n", $markdownContent);
    $trimmedContent = trim($markdownContent);

    if ($trimmedContent === '') {
        return json_encode([], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // First pass: the checkbox items with their raw text. A line indented
    // under an item that is not a checkbox continues its text (a task written
    // on several lines, as convertTasklistToMarkdown() exports it); empty
    // lines in between are kept, a line back at the margin ends the item.
    $items = [];
    // Indentation of the task the next indented lines belong to
    $parentIndent = null;
    // The item the next continuation line belongs to: [task index, subtask index or null, indent]
    $current = null;
    $pendingBlankLines = 0;

    foreach (explode("\n", $markdownContent) as $line) {
        if (!preg_match('/^(\s*)[-*+]\s+\[([ xX])\]\s+(.*)$/u', $line, $matches)) {
            if ($current === null) {
                continue;
            }
            if (trim($line) === '') {
                $pendingBlankLines++;
                continue;
            }
            preg_match('/^\s*/', $line, $lead);
            if (strlen(str_replace("\t", '    ', $lead[0])) > $current[2]) {
                $continuation = str_repeat("\n", $pendingBlankLines + 1) . trim($line);
                if ($current[1] === null) {
                    $items[$current[0]]['text'] .= $continuation;
                } else {
                    $items[$current[0]]['subtasks'][$current[1]]['text'] .= $continuation;
                }
            } else {
                $current = null;
            }
            $pendingBlankLines = 0;
            continue;
        }
        $pendingBlankLines = 0;

        $indent = strlen(str_replace("\t", '    ', $matches[1]));
        $text = trim($matches[3]);
        $completed = strtolower($matches[2]) === 'x';

        // A checkbox indented under a task is one of its subtasks (one level:
        // deeper lines join the same task)
        if ($parentIndent !== null && $indent > $parentIndent && !empty($items)) {
            $taskIndex = count($items) - 1;
            $items[$taskIndex]['subtasks'][] = [
                'id' => generateImportedTaskId(),
                'text' => $text,
                'completed' => $completed,
            ];
            $current = [$taskIndex, count($items[$taskIndex]['subtasks']) - 1, $indent];
            continue;
        }

        $parentIndent = $indent;
        $items[] = ['text' => $text, 'completed' => $completed, 'subtasks' => []];
        $current = [count($items) - 1, null, $indent];
    }

    // Second pass: the markers at the end of a task, then its text
    $tasks = [];
    foreach ($items as $item) {
        $text = trim($item['text']);

        // Due date (Obsidian Tasks): " 📅 2026-11-25", " 14:30" after it
        // when the task has a time, as convertTasklistToMarkdown() writes it
        $dueAt = null;
        if (preg_match('/\s*📅\s*(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}:\d{2}))?\s*$/u', $text, $dueMatch)
            && checkdate((int) substr($dueMatch[1], 5, 2), (int) substr($dueMatch[1], 8, 2), (int) substr($dueMatch[1], 0, 4))) {
            $dueAt = $dueMatch[1] . (!empty($dueMatch[2]) ? 'T' . $dueMatch[2] : '');
            $text = substr($text, 0, -strlen($dueMatch[0]));
        }

        // Priority (#1730): a trailing ⭐ is high, as Poznote exports it
        // (bold text, each line on its own); the Obsidian Tasks markers are
        // read too: ⏫ or 🔺 high, 🔼 medium, 🔽 or ⏬ low
        $priority = null;
        if (preg_match('/\s+(⭐|⏫|🔺|🔼|🔽|⏬)\s*$/u', $text, $priorityMatch)) {
            $priority = ['⭐' => 'high', '⏫' => 'high', '🔺' => 'high', '🔼' => 'medium', '🔽' => 'low', '⏬' => 'low'][$priorityMatch[1]];
            $text = preg_replace('/\s+(⭐|⏫|🔺|🔼|🔽|⏬)\s*$/u', '', $text);
            if ($priorityMatch[1] === '⭐') {
                $text = implode("\n", array_map(function ($line) {
                    return preg_replace('/^\*\*(.*)\*\*$/u', '$1', trim($line));
                }, explode("\n", trim($text))));
            }
        }

        $text = trim($text);
        if ($text === '') {
            continue;
        }

        $task = [
            'id' => generateImportedTaskId(),
            'text' => $text,
            'completed' => $item['completed'],
            'noteId' => '',
            'important' => false,
        ];
        $subtasks = array_values(array_filter($item['subtasks'], function ($subtask) {
            return trim($subtask['text']) !== '';
        }));
        if ($subtasks !== []) {
            $task['subtasks'] = array_map(function ($subtask) {
                $subtask['text'] = trim($subtask['text']);
                return $subtask;
            }, $subtasks);
        }
        if ($dueAt !== null) {
            $task['dueAt'] = $dueAt;
        }
        $tasks[] = setTasklistTaskPriority($task, $priority);
    }

    if (empty($tasks)) {
        return null;
    }

    return json_encode($tasks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * Extract Obsidian-style inline tags from markdown content
 * Obsidian tags are formatted as #tag (no space after #)
 * This function looks for tags on the first line(s) of the content
 * Returns array with 'tags' (array of tag strings) and 'content' (content with tag line removed)
 */
function extractObsidianTags($content) {
    $tags = [];
    $lines = explode("\n", $content);
    $linesToRemove = 0;
    
    // Check each line from the beginning
    foreach ($lines as $index => $line) {
        $trimmedLine = trim($line);
        
        // Skip empty lines at the beginning
        if (empty($trimmedLine)) {
            $linesToRemove = $index + 1;
            continue;
        }
        
        // Check if this line contains only hashtags (Obsidian tags)
        // Pattern: line starts with #word and contains only #word separated by spaces
        // Make sure it's not a markdown heading (# followed by space then text)
        if (preg_match('/^#[^\s#]/', $trimmedLine)) {
            // This line starts with a hashtag (not a heading)
            // Extract all hashtags from this line
            if (preg_match_all('/#([^\s#]+)/', $trimmedLine, $matches)) {
                $tags = array_merge($tags, $matches[1]);
            }
            $linesToRemove = $index + 1;
            
            // Continue to check next line for more tags
            continue;
        }
        
        // If we reach here, this line is not a tag line, stop looking
        break;
    }
    
    // Remove the tag lines from content
    if ($linesToRemove > 0 && !empty($tags)) {
        $lines = array_slice($lines, $linesToRemove);
        $content = implode("\n", $lines);
        // Trim leading whitespace/newlines
        $content = ltrim($content, "\n\r");
    }
    
    return [
        'tags' => $tags,
        'content' => $content
    ];
}

/**
 * Sanitize tags string: replace spaces with underscores, remove empties, deduplicate
 */
function sanitizeTagsString($tags) {
    if (empty($tags)) return '';
    $tagsArray = array_map('trim', explode(',', str_replace(' ', ',', $tags)));
    $validTags = [];
    foreach ($tagsArray as $tag) {
        if (!empty($tag)) {
            $tag = str_replace(' ', '_', $tag);
            $validTags[] = $tag;
        }
    }
    return implode(', ', $validTags);
}

/**
 * Extract metadata (title, tags, favorite, dates) from front matter and Obsidian tags.
 * Returns array with keys: title, tags, favorite, created, updated, content
 */
function extractNoteMetadata($content, $noteType, $fileName, $frontMatterData = null, $obsidianTags = null) {
    $tags = '';
    $favorite = 0;
    $created = null;
    $updated = null;
    $obsidianTags = $obsidianTags === null ? [] : $obsidianTags;

    if ($noteType === 'markdown' && $frontMatterData === null) {
        $parsed = parseFrontMatter($content);
        $frontMatterData = $parsed['metadata'];
        $content = $parsed['content'];

        $obsidianTagsResult = extractObsidianTags($content);
        $obsidianTags = $obsidianTagsResult['tags'];
        $content = $obsidianTagsResult['content'];
    }

    // Extract title
    if ($frontMatterData && isset($frontMatterData['title'])) {
        $title = is_array($frontMatterData['title'])
            ? implode(' ', $frontMatterData['title'])
            : $frontMatterData['title'];
    } else {
        $title = pathinfo($fileName, PATHINFO_FILENAME);
    }

    // Extract tags
    $allTags = [];
    if ($frontMatterData && isset($frontMatterData['tags'])) {
        if (is_array($frontMatterData['tags'])) {
            $allTags = array_merge($allTags, $frontMatterData['tags']);
        } elseif (is_string($frontMatterData['tags'])) {
            $allTags[] = $frontMatterData['tags'];
        }
    }
    if (!empty($obsidianTags)) {
        $allTags = array_merge($allTags, $obsidianTags);
    }
    if (!empty($allTags)) {
        $allTags = array_unique($allTags);
        $tags = implode(', ', $allTags);
    }
    $tags = sanitizeTagsString($tags);

    // Extract favorite
    if ($frontMatterData && isset($frontMatterData['favorite'])) {
        $favorite = ($frontMatterData['favorite'] === true || $frontMatterData['favorite'] === 1) ? 1 : 0;
    }

    // Extract dates: stored in UTC, read with their offset or, without one,
    // as the user's local time (poznoteImportDateToUtc())
    $timezone = function_exists('getUserTimezone') ? (string)getUserTimezone() : 'UTC';
    if ($frontMatterData && isset($frontMatterData['created'])) {
        $created = poznoteImportDateToUtc($frontMatterData['created'], $timezone);
    }
    if ($frontMatterData && isset($frontMatterData['updated'])) {
        $updated = poznoteImportDateToUtc($frontMatterData['updated'], $timezone);
    }

    // Validate title
    if (empty($title)) {
        $title = t('restore_import.individual_notes.default_title_with_date', ['date' => date('Y-m-d H:i:s')]);
    }

    return [
        'title' => $title,
        'tags' => $tags,
        'favorite' => $favorite,
        'created' => $created,
        'updated' => $updated,
        'content' => $content,
        'frontMatterData' => $frontMatterData,
        'obsidianTags' => $obsidianTags,
    ];
}

/**
 * Insert a note into the database with optional created/updated timestamps.
 * Uses COALESCE to default to datetime('now') when dates are null.
 */
function insertNoteIntoDb($con, $title, $content, $folderName, $folderId, $workspace, $noteType, $tags, $favorite, $created, $updated) {
    $stmt = $con->prepare("INSERT INTO entries (heading, entry, folder, folder_id, workspace, type, tags, favorite, created, updated, trash) VALUES (?, ?, ?, ?, ?, ?, ?, ?, COALESCE(?, datetime('now')), COALESCE(?, datetime('now')), 0)");
    $stmt->execute([$title, $content, $folderName, $folderId, $workspace, $noteType, $tags, $favorite, $created, $updated]);
    return $con->lastInsertId();
}

/**
 * Id of an imported task or subtask: a timestamp, never handed out twice in
 * one request. Reading the clock alone gave two tasks imported in the same
 * 100 microseconds the same id, and the interface then acted on the first.
 */
function generateImportedTaskId() {
    static $last = 0;
    $id = (int) (microtime(true) * 10000);
    if ($id <= $last) {
        $id = $last + 1;
    }
    $last = $id;
    return $id;
}

/**
 * Regenerate tasklist IDs and noteId for imported JSON tasklist data.
 * Updates the database entry with the regenerated data.
 */
function regenerateTasklistIds($con, $noteId, $originalJsonData, &$content) {
    if ($originalJsonData === null) return;
    foreach ($originalJsonData as &$task) {
        $task['id'] = generateImportedTaskId();
        $task['noteId'] = (int)$noteId;

        if (isset($task['subtasks']) && is_array($task['subtasks'])) {
            foreach ($task['subtasks'] as &$subtask) {
                if (is_array($subtask)) {
                    $subtask['id'] = generateImportedTaskId();
                }
            }
            unset($subtask);
        }
    }
    unset($task);
    $content = json_encode($originalJsonData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $updateStmt = $con->prepare("UPDATE entries SET entry = ? WHERE id = ?");
    $updateStmt->execute([$content, $noteId]);
}

function isSequentialArray($value) {
    if (!is_array($value)) {
        return false;
    }

    if ($value === []) {
        return true;
    }

    return array_keys($value) === range(0, count($value) - 1);
}

/**
 * Normalize imported tasklist payloads stored as raw JSON.
 * Accepts the native Poznote array format and {"tasks": [...]} wrappers.
 * Returns a normalized JSON string or null when the content is not a tasklist.
 */
function normalizeImportedTasklistJson($content) {
    if (!is_string($content)) {
        return null;
    }

    $normalized = normalizeTasklistJsonContent($content);
    if ($normalized === '') {
        return null;
    }

    $decoded = json_decode($normalized, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        return null;
    }

    if (!isSequentialArray($decoded)) {
        return null;
    }

    if ($decoded === []) {
        return $normalized;
    }

    $hasTaskMetadata = false;

    foreach ($decoded as $task) {
        if (!is_array($task) || !array_key_exists('text', $task)) {
            return null;
        }

        if (array_key_exists('completed', $task) || array_key_exists('important', $task) || array_key_exists('priority', $task) || array_key_exists('noteId', $task) || array_key_exists('id', $task)) {
            $hasTaskMetadata = true;
        }
    }

    return $hasTaskMetadata ? $normalized : null;
}

/**
 * Detect tasklist imports from raw JSON files or exported HTML tasklist markup.
 * Returns normalized content and the detected note type.
 */
function detectImportedTasklistContent($content, $fileExtension, $noteType) {
    if ($noteType !== 'note') {
        return ['content' => $content, 'noteType' => $noteType, 'originalJsonData' => null];
    }

    // A note holding an Excalidraw diagram is never a tasklist. Its scene
    // JSON reads like one to the check below ("elements":[] isolates to a
    // valid empty list), which imported the note as an empty tasklist and
    // threw the diagram away.
    if (is_string($content) && strpos($content, 'excalidraw-container') !== false) {
        return ['content' => $content, 'noteType' => $noteType, 'originalJsonData' => null];
    }

    $normalizedTasklistJson = normalizeImportedTasklistJson($content);
    if ($normalizedTasklistJson !== null) {
        return [
            'content' => $normalizedTasklistJson,
            'noteType' => 'tasklist',
            'originalJsonData' => json_decode($normalizedTasklistJson, true)
        ];
    }

    if ($fileExtension === 'html' && stripos($content, 'task-item') !== false && preg_match('/<div[^>]*class="[^"]*task-item[^"]*"/', $content)) {
        $tasklistJson = extractTaskListFromHTML($content);
        $decodedTasklist = json_decode($tasklistJson, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decodedTasklist)) {
            return [
                'content' => $tasklistJson,
                'noteType' => 'tasklist',
                'originalJsonData' => $decodedTasklist
            ];
        }
    }

    return ['content' => $content, 'noteType' => $noteType, 'originalJsonData' => null];
}

/**
 * Write note content to its file (a Markdown note's .md, a task list's
 * .html). Returns true on success, false on failure.
 */
function writeNoteToFile($entriesPath, $noteId, $noteType, $title, $content) {
    $fileExt = ($noteType === 'markdown') ? '.md' : '.html';
    $noteFile = $entriesPath . '/' . $noteId . $fileExt;

    if (file_put_contents($noteFile, $content) !== false) {
        chmod($noteFile, 0644);
        return true;
    }
    return false;
}

/**
 * Create folder hierarchy from a path string, from the workspace root or,
 * with $baseParentId, inside that folder (the folder chosen for an import).
 * Returns the leaf folder ID, or $baseParentId if path is empty.
 * $folderMap keys are paths relative to the base: keep one map per base.
 */
function createFolderHierarchyFromPath($con, $workspace, $folderPath, &$folderMap, &$createdFolders, $baseParentId = null) {
    $folderPath = trim((string)$folderPath, '/');
    $baseParentId = $baseParentId !== null ? (int)$baseParentId : null;

    if ($folderPath === '') {
        return $baseParentId;
    }

    if (isset($folderMap[$folderPath])) {
        return $folderMap[$folderPath];
    }

    $segments = array_values(array_filter(explode('/', $folderPath), fn($segment) => $segment !== '' && $segment !== '.' && $segment !== '..'));
    if ($segments === []) {
        return $baseParentId;
    }
    $parentId = $baseParentId;
    $currentPath = '';

    foreach ($segments as $segment) {
        $currentPath = ($currentPath === '') ? $segment : $currentPath . '/' . $segment;

        if (isset($folderMap[$currentPath])) {
            $parentId = $folderMap[$currentPath];
            continue;
        }

        if ($parentId === null) {
            $checkStmt = $con->prepare("SELECT id FROM folders WHERE name = ? AND workspace = ? AND parent_id IS NULL");
            $checkStmt->execute([$segment, $workspace]);
        } else {
            $checkStmt = $con->prepare("SELECT id FROM folders WHERE name = ? AND workspace = ? AND parent_id = ?");
            $checkStmt->execute([$segment, $workspace, $parentId]);
        }

        $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            $folderId = (int)$existing['id'];
            $folderMap[$currentPath] = $folderId;
            $parentId = $folderId;
        } else {
            try {
                $insertStmt = $con->prepare("INSERT INTO folders (name, workspace, parent_id) VALUES (?, ?, ?)");
                $insertStmt->execute([$segment, $workspace, $parentId]);
                $folderId = (int)$con->lastInsertId();
                $folderMap[$currentPath] = $folderId;
                $parentId = $folderId;
                $createdFolders++;
            } catch (PDOException $e) {
                error_log("Error creating folder '$segment': " . $e->getMessage());
                return null;
            }
        }
    }

    return $parentId;
}

/**
 * Process note file content based on extension.
 * Handles JSON tasklist detection, HTML style tag removal, and TXT to HTML conversion.
 * @return array Keys: content, noteType, originalJsonData
 */
function processNoteFileContent($content, $fileExtension, $noteType) {
    $detectedTasklist = detectImportedTasklistContent($content, $fileExtension, $noteType);
    $content = $detectedTasklist['content'];
    $noteType = $detectedTasklist['noteType'];
    $originalJsonData = $detectedTasklist['originalJsonData'];

    if ($noteType === 'note' && $fileExtension === 'json') {
        $content = '<pre>' . htmlspecialchars($content, ENT_QUOTES, 'UTF-8') . '</pre>';
    }

    // Remove <style> tags from HTML files
    if ($noteType === 'note' && $fileExtension === 'html') {
        $content = removeStyleTags($content);
    }

    // Convert plain text to HTML with preserved line breaks
    if ($noteType === 'note' && $fileExtension === 'txt') {
        $content = htmlspecialchars($content, ENT_QUOTES, 'UTF-8');
        $content = nl2br($content, true);
    }

    return ['content' => $content, 'noteType' => $noteType, 'originalJsonData' => $originalJsonData];
}

/**
 * Import a single note file: process content, extract metadata, insert into DB, and optionally write to file.
 * @param bool $writeFile If false, skips file writing (caller handles it, e.g. for post-insert image processing)
 * @return array Keys: success, error, noteId, noteType, content, title
 */
function importSingleNoteFile($con, $content, $fileName, $fileExtension, $workspace, $folderName, $folderId, $entriesPath, $writeFile = true, array $options = []) {
    // 'front_matter_folder' => false: the caller placed the note from where
    // the file sits in an archive, and that wins over the folder written in
    // its front matter. 'base_folder_id': the folder a front matter path is
    // read from (the folder chosen for the import), the workspace root by default.
    $useFrontMatterFolder = $options['front_matter_folder'] ?? true;
    $baseFolderId = isset($options['base_folder_id']) ? (int)$options['base_folder_id'] : null;
    // A file written on Windows (or an old Mac) is stored with \n line ends,
    // the ones the editor writes and everything reading the note looks for
    $content = str_replace(["\r\n", "\r"], "\n", (string)$content);
    $quotaError = poznoteCheckNoteQuota($con)
        ?? poznoteCheckStorageQuota(strlen((string)$content));
    if ($quotaError !== null) {
        return ['success' => false, 'error' => $quotaError];
    }
    // Keep the per-request usage cache accurate while a multi-file import loops
    // over this function, so later files see the space consumed by earlier ones.
    $quotaLimits = poznoteGetUserQuotaLimits();
    if ($quotaLimits['max_storage_bytes'] > 0 && poznoteUserQuotasApply()) {
        poznoteGetActiveUserStorageUsageBytes(strlen((string)$content));
    }

    $noteType = ($fileExtension === 'md' || $fileExtension === 'markdown') ? 'markdown' : 'note';

    $processed = processNoteFileContent($content, $fileExtension, $noteType);
    $content = $processed['content'];
    $noteType = $processed['noteType'];
    $originalJsonData = $processed['originalJsonData'];

    // Every text note is Markdown since 7.0: an HTML, text or JSON file
    // (processNoteFileContent() made HTML of it) is converted. Its title
    // comes from the file name, as it always did, and its text is not read
    // for front matter or #tags, which only a Markdown file carries.
    $htmlSource = null;
    if ($noteType === 'note') {
        $htmlSource = (string)$content;
        $noteType = 'markdown';
        $content = poznoteConvertHtmlNoteToMarkdown(sanitizeHtml($htmlSource));
    }

    // Parse front matter and Obsidian tags for markdown
    $frontMatterData = null;
    $obsidianTags = [];
    if ($noteType === 'markdown' && $htmlSource === null) {
        $parsed = parseFrontMatter($content);
        $frontMatterData = $parsed['metadata'];
        $content = $parsed['content'];

        $frontMatterType = $frontMatterData['type'] ?? null;
        if ($frontMatterType === 'tasklist') {
            $tasklistJson = convertMarkdownCheckboxListToTasklistJson($content);
            if ($tasklistJson !== null) {
                $noteType = 'tasklist';
                $content = $tasklistJson;
                $originalJsonData = json_decode($tasklistJson, true);
            }
        }

        if ($noteType === 'markdown') {
            $obsidianTagsResult = extractObsidianTags($content);
            $obsidianTags = $obsidianTagsResult['tags'];
            $content = $obsidianTagsResult['content'];
        }
    }

    // Extract metadata (title, tags, favorite, dates)
    $meta = extractNoteMetadata($content, $htmlSource === null ? $noteType : 'html', $fileName, $frontMatterData, $obsidianTags);
    $title = $meta['title'];
    $tags = $meta['tags'];
    $favorite = $meta['favorite'];
    $created = $meta['created'];
    $updated = $meta['updated'];
    $content = $meta['content'];
    $frontMatterData = $meta['frontMatterData'];

    // An imported file is attacker-controlled content that the owner's own
    // session renders as markup, so it gets the same treatment as anything
    // saved through the editor (GHSA-xjh4-q36h-mcvv). Done after the metadata
    // pass, which reads the title out of the front matter, and before both the
    // insert and the file write so neither copy keeps the raw payload.
    $content = poznoteSanitizeImportedNoteContent($content, $noteType);

    // Override folder from front matter if present
    $frontMatterFolder = $frontMatterData['folder'] ?? null;
    if ($useFrontMatterFolder && is_string($frontMatterFolder) && trim($frontMatterFolder, " /") !== '' && $frontMatterFolder !== 'Default') {
        $frontMatterFolder = trim($frontMatterFolder, " /");
        $resolvedFolderId = null;

        if (strpos($frontMatterFolder, '/') === false && $baseFolderId === null) {
            // Simple folder name: an existing folder of that name, wherever it is
            $fStmt = $con->prepare("SELECT id FROM folders WHERE name = ? AND workspace = ? ORDER BY parent_id IS NOT NULL, id LIMIT 1");
            $fStmt->execute([$frontMatterFolder, $workspace]);
            $found = $fStmt->fetchColumn();
            $resolvedFolderId = $found !== false ? (int)$found : null;
        }
        if ($resolvedFolderId === null) {
            // A path ("1 personal/etsy shop"), or a name no folder has yet:
            // created, so the note never points at a folder that does not exist
            $tempFolderMap = [];
            $tempCreated = 0;
            $resolvedFolderId = createFolderHierarchyFromPath($con, $workspace, $frontMatterFolder, $tempFolderMap, $tempCreated, $baseFolderId);
        }
        if ($resolvedFolderId !== null) {
            $folderId = $resolvedFolderId;
            $segments = explode('/', $frontMatterFolder);
            $folderName = end($segments);
        }
    }

    // Insert into database
    $noteId = insertNoteIntoDb($con, $title, $content, $folderName, $folderId, $workspace, $noteType, $tags, $favorite, $created, $updated);

    // Regenerate tasklist IDs if needed
    if ($noteType === 'tasklist') {
        regenerateTasklistIds($con, $noteId, $originalJsonData, $content);
    }

    // Pictures an HTML file kept inline become attachments of the note,
    // which only exists now
    if ($htmlSource !== null && stripos($htmlSource, 'data:image/') !== false) {
        $content = poznoteIncomingHtmlToMarkdown($con, (int)$noteId, $htmlSource);
        $con->prepare('UPDATE entries SET entry = ? WHERE id = ?')->execute([$content, $noteId]);
    }

    // Write note to file (unless caller handles it)
    if ($writeFile) {
        if (!writeNoteToFile($entriesPath, $noteId, $noteType, $title, $content)) {
            $deleteStmt = $con->prepare("DELETE FROM entries WHERE id = ?");
            $deleteStmt->execute([$noteId]);
            return ['success' => false, 'error' => 'Cannot write file'];
        }
    }

    return ['success' => true, 'noteId' => (int)$noteId, 'noteType' => $noteType, 'content' => $content, 'title' => $title, 'frontMatter' => is_array($frontMatterData) ? $frontMatterData : []];
}

/**
 * The folder an import goes to: "id:12", what the Import page and the
 * sidebar drop send, or a folder name, the older form, which takes the
 * first folder of that name (two folders can share it at different places).
 *
 * @return array{0:?int, 1:?string} [folder id, folder name], [null, null] for the workspace root.
 */
function poznoteImportTargetFolder($con, $workspace, $folder): array {
    $folder = trim((string)$folder);
    if ($folder === '') {
        return [null, null];
    }
    if (preg_match('/^id:(\d+)$/', $folder, $m)) {
        $stmt = $con->prepare('SELECT id, name FROM folders WHERE id = ? AND workspace = ?');
        $stmt->execute([(int)$m[1], $workspace]);
    } else {
        $stmt = $con->prepare('SELECT id, name FROM folders WHERE name = ? AND workspace = ? ORDER BY parent_id IS NOT NULL, id LIMIT 1');
        $stmt->execute([$folder, $workspace]);
    }
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? [(int)$row['id'], (string)$row['name']] : [null, null];
}

/**
 * Sanitize a display filename coming from an imported note's markup.
 * Returns null when the value is unusable, so callers fall back to a generic name.
 */
function poznoteSanitizeImportedAttachmentName($filename) {
    if (!is_string($filename)) {
        return null;
    }

    $filename = html_entity_decode($filename, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    // Never let a path traversal or control character through: this string is
    // stored and later echoed in a Content-Disposition header
    $filename = basename(str_replace('\\', '/', $filename));
    $filename = preg_replace('/[\x00-\x1F\x7F"]/u', '', trim($filename));

    if ($filename === '' || $filename === '.' || $filename === '..' || $filename[0] === '.') {
        return null;
    }
    if (strlen($filename) > 255) {
        return null;
    }

    $validation = poznoteValidateAttachmentFilename($filename);
    return $validation['success'] ? $filename : null;
}

function addImportedPoznoteAttachmentToNote(&$noteAttachments, $imageInfo, $originalFilename = null) {
    if (empty($imageInfo['unique_filename'])) {
        return null;
    }

    foreach ($noteAttachments as $attachment) {
        if (($attachment['filename'] ?? null) === $imageInfo['unique_filename']) {
            return $attachment['id'] ?? null;
        }
    }

    $extension = pathinfo($imageInfo['unique_filename'], PATHINFO_EXTENSION);
    // Poznote exports carry the real name in the link's download attribute;
    // without it the file can only be labelled generically
    $displayName = poznoteSanitizeImportedAttachmentName($originalFilename)
        ?? 'attachment' . ($extension ? '.' . $extension : '');
    $attachmentId = uniqid();
    $noteAttachments[] = [
        'id' => $attachmentId,
        'filename' => $imageInfo['unique_filename'],
        'original_filename' => $displayName,
        'file_size' => $imageInfo['file_size'] ?? 0,
        'file_type' => $imageInfo['file_type'] ?? 'application/octet-stream',
        'uploaded_at' => date('Y-m-d H:i:s')
    ];

    return $attachmentId;
}

function resolveImportedPoznoteAttachmentId($attachmentReference, array $attachmentIdMap) {
    $reference = html_entity_decode(trim((string)$attachmentReference), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $reference = strtok($reference, '?#');
    $reference = basename(str_replace('\\', '/', $reference));
    $reference = rawurldecode($reference);

    if (isset($attachmentIdMap[$reference])) {
        return $reference;
    }

    $withoutExtension = preg_replace('/\.(?:png|jpe?g|gif|webp|svg|bmp|ico|pdf|mp4|mov|webm|mp3|wav|ogg|m4a|txt|md|markdown|json|csv|xml|zip|tar|gz|7z|rar)$/i', '', $reference);
    if ($withoutExtension !== $reference && isset($attachmentIdMap[$withoutExtension])) {
        return $withoutExtension;
    }

    return $reference;
}

/**
 * Path of the working copy of an imported archive, removed at the end of the
 * request whatever happens to the import.
 */
function poznoteImportTempFile(string $kind): string {
    require_once __DIR__ . '/lib/zip-limits.php';
    $path = '/tmp/poznote_' . $kind . '_import_' . uniqid() . '.zip';
    register_shutdown_function(static function () use ($path): void {
        if (is_file($path)) {
            @unlink($path);
        }
    });
    return $path;
}

/**
 * Quota check of an archive of notes named after their id, before anything
 * is written: a note already there only counts for what it grows by.
 */
function poznoteNotesZipQuotaError(PDO $con, ZipArchive $zip, string $entriesPath): ?string {
    $bytes = 0;
    $newNotes = 0;
    $exists = $con->prepare('SELECT 1 FROM entries WHERE id = ?');
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        if ($stat === false || !preg_match('/^(\d+)\.(html|md)$/i', basename($stat['name']), $match)) {
            continue;
        }
        $bytes += max(0, (int)$stat['size']);
        $exists->execute([(int)$match[1]]);
        if ($exists->fetchColumn() === false) {
            $newNotes++;
        }
        foreach (['.md', '.html'] as $extension) {
            $current = $entriesPath . '/' . (int)$match[1] . $extension;
            $bytes -= is_file($current) ? (int)filesize($current) : 0;
        }
    }
    return ($newNotes > 0 ? poznoteCheckNoteQuota($con, $newNotes) : null) ?? poznoteCheckStorageQuota($bytes);
}

function importNotesZip($uploadedFile) {
    global $con;
    
    // Check file type
    if (!preg_match('/\.zip$/i', $uploadedFile['name'])) {
        return ['success' => false, 'error' => t('restore_import.errors.file_type_zip_only')];
    }
    
    $tempFile = poznoteImportTempFile('notes');
    
    // Move uploaded file
    if (!move_uploaded_file($uploadedFile['tmp_name'], $tempFile)) {
        return ['success' => false, 'error' => t('restore_import.errors.error_uploading_file')];
    }
    
    // Get entries directory using the proper function
    $entriesPath = getEntriesPath();
    
    if (!$entriesPath || !is_dir($entriesPath)) {
        unlink($tempFile);
        return ['success' => false, 'error' => t('restore_import.errors.cannot_find_entries_directory')];
    }
    
    // Extract ZIP
    $zip = new ZipArchive;
    $res = $zip->open($tempFile);
    
    if ($res !== TRUE) {
        unlink($tempFile);
        return ['success' => false, 'error' => t('restore_import.errors.cannot_open_zip')];
    }
    
    $maxFiles = (int)(poznoteResolveGlobalSetting('import_max_zip_files', 'POZNOTE_IMPORT_MAX_ZIP_FILES', '300'));
    
    // First pass: count valid files in the ZIP to enforce limit BEFORE importing anything
    $validFileCount = poznoteCountImportableZipEntries($zip);
    
    // Check if the number of valid files exceeds the limit
    if ($validFileCount > $maxFiles) {
        $zip->close();
        unlink($tempFile);
        return [
            'success' => false,
            'error' => t('restore_import.individual_notes.errors.too_many_files', ['max' => $maxFiles, 'count' => $validFileCount])
        ];
    }
    
    $quotaError = poznoteNotesZipQuotaError($con, $zip, $entriesPath);
    if ($quotaError !== null) {
        $zip->close();
        unlink($tempFile);
        return ['success' => false, 'error' => $quotaError];
    }

    $importedCount = 0;
    $updatedCount = 0;
    $errors = [];
    
    // Second pass: extract each file and create/update database entries
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $filename = $stat['name'];
        
        // Skip directories and non-note files
        if (substr($filename, -1) === '/' || !preg_match('/\.(html|md)$/i', $filename)) {
            continue;
        }
        
        // Get the base filename without path
        $baseFilename = basename($filename);
        
        // Extract note ID from filename (e.g., "123.html" -> 123)
        $noteId = null;
        if (preg_match('/^(\d+)\.(html|md)$/i', $baseFilename, $matches)) {
            $noteId = intval($matches[1]);
            $fileExtension = strtolower($matches[2]);
        } else {
            // Skip files that don't follow the ID.extension pattern
            continue;
        }
        
        // Extract file content
        $content = poznoteZipReadEntry($zip, $i, 5);
        if ($content === false) {
            $errors[] = t('restore_import.errors.failed_extract_content', ['file' => $baseFilename]);
            continue;
        }
        
        // Determine note type based on file extension and content
        $noteType = ($fileExtension === 'md') ? 'markdown' : 'note';
        $detectedTasklist = detectImportedTasklistContent($content, $fileExtension, $noteType);
        $content = $detectedTasklist['content'];
        $noteType = $detectedTasklist['noteType'];
        
        // Extract title from content
        $title = t('restore_import.import_notes.default_title');
        if ($noteType === 'markdown') {
            // For markdown files, try to extract title from first line if it's a heading
            $lines = explode("\n", $content);
            foreach ($lines as $line) {
                $line = trim($line);
                if (preg_match('/^#\s+(.+)$/', $line, $matches)) {
                    $title = trim($matches[1]);
                    break;
                }
            }
        } elseif ($noteType === 'tasklist') {
            // For tasklist files, use the filename without extension as title
            $title = pathinfo($baseFilename, PATHINFO_FILENAME);
        } else {
            // For HTML files, try to extract title from <title> or <h1> tags
            if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $content, $matches)) {
                $extractedTitle = trim(strip_tags($matches[1]));
                if (!empty($extractedTitle)) {
                    $title = $extractedTitle;
                }
            } elseif (preg_match('/<h1[^>]*>(.*?)<\/h1>/is', $content, $matches)) {
                $extractedTitle = trim(strip_tags($matches[1]));
                if (!empty($extractedTitle)) {
                    $title = $extractedTitle;
                }
            }
        }
        
        // Sanitize after the title extraction above, which reads the <title>
        // tag the sanitizer strips, and before both the file write and the
        // database row: an archive from an untrusted source must not be able
        // to plant markup that the owner's session executes
        // (GHSA-xjh4-q36h-mcvv).
        $content = poznoteSanitizeImportedNoteContent($content, $noteType);

        // A rich-text note of an older version becomes Markdown (7.0), its
        // inline pictures attachments of the note.
        $convertedAttachments = [];
        if ($noteType === 'note') {
            $noteType = 'markdown';
            $content = poznoteConvertHtmlNoteToMarkdown($content, $noteId, $convertedAttachments);
            $baseFilename = $noteId . '.md';
        }

        // Write file to entries directory
        $targetFile = $entriesPath . '/' . $baseFilename;
        if (file_put_contents($targetFile, $content) === false) {
            $errors[] = t('restore_import.errors.failed_write_file', ['file' => $baseFilename]);
            continue;
        }
        chmod($targetFile, 0644);
        
        // Clean content for search (remove base64 images, excalidraw data, etc.)
        $cleanedContent = cleanContentForSearch($content);
        
        try {
            // Check if entry exists in database and get current type
            $checkStmt = $con->prepare("SELECT id, type FROM entries WHERE id = ?");
            $checkStmt->execute([$noteId]);
            $existingEntry = $checkStmt->fetch(PDO::FETCH_ASSOC);
            
            if ($existingEntry) {
                $oldType = $existingEntry['type'] ?? 'note';
                
                // If type is changing, remove old file with old extension
                if ($oldType !== $noteType) {
                    $oldExtension = ($oldType === 'markdown') ? '.md' : '.html';
                    $oldFile = $entriesPath . '/' . $noteId . $oldExtension;
                    if (file_exists($oldFile)) {
                        @unlink($oldFile);
                    }
                }
                
                // Update existing entry
                $updateStmt = $con->prepare("UPDATE entries SET heading = ?, entry = ?, type = ?, updated = datetime('now') WHERE id = ?");
                $updateStmt->execute([$title, $cleanedContent, $noteType, $noteId]);
                $updatedCount++;
            } else {
                // Insert new entry with specific ID
                // No folder (uncategorized) - use the first available workspace
                $wsStmt = $con->query("SELECT name FROM workspaces ORDER BY name LIMIT 1");
                $defaultWs = $wsStmt->fetchColumn() ?: 'Default';
                $insertStmt = $con->prepare("INSERT INTO entries (id, heading, entry, folder, folder_id, workspace, type, created, updated, trash, favorite) VALUES (?, ?, ?, NULL, NULL, ?, ?, datetime('now'), datetime('now'), 0, 0)");
                $insertStmt->execute([$noteId, $title, $cleanedContent, $defaultWs, $noteType]);
                $importedCount++;
            }
        } catch (Exception $e) {
            $errors[] = t('restore_import.errors.database_error_for_file', ['file' => $baseFilename, 'message' => $e->getMessage()]);
            continue;
        }

        if ($convertedAttachments) {
            try {
                $attStmt = $con->prepare('SELECT attachments FROM entries WHERE id = ?');
                $attStmt->execute([$noteId]);
                $existingAttachments = json_decode((string)$attStmt->fetchColumn(), true);
                $existingAttachments = is_array($existingAttachments) ? $existingAttachments : [];
                $con->prepare('UPDATE entries SET attachments = ? WHERE id = ?')->execute([
                    json_encode(array_merge($existingAttachments, $convertedAttachments), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    $noteId,
                ]);
            } catch (Exception $e) {
                $errors[] = t('restore_import.errors.database_error_for_file', ['file' => $baseFilename, 'message' => $e->getMessage()]);
            }
        }
    }
    
    $zip->close();
    
    // If the ZIP contained an index.html that was restored into the entries folder,
    // remove it to avoid showing a generic index page among notes.
    $indexFile = rtrim($entriesPath, '/') . '/index.html';
    if (file_exists($indexFile)) {
        @unlink($indexFile);
    }

    unlink($tempFile);
    
    $message = t('restore_import.import_notes.summary', ['imported' => $importedCount, 'updated' => $updatedCount]);
    if (!empty($errors)) {
        $message .= ' ' . t('restore_import.errors.errors_prefix') . ' ' . implode('; ', $errors);
    }
    
    return ['success' => true, 'message' => $message];
}

/**
 * True for the bookkeeping entries at the root of an attachments export
 * (the metadata manifest and the index page), which must never be stored
 * as attachments when that archive is imported back.
 */
function poznoteIsAttachmentsArchiveManifest(string $zipEntryName): bool {
    $path = str_replace('\\', '/', $zipEntryName);
    return in_array($path, ['poznote_attachments_metadata.json', 'index.html'], true);
}

function importAttachmentsZip($uploadedFile) {
    // Check file type
    if (!preg_match('/\.zip$/i', $uploadedFile['name'])) {
        return ['success' => false, 'error' => t('restore_import.errors.file_type_zip_only')];
    }
    
    $tempFile = poznoteImportTempFile('attachments');
    
    // Move uploaded file
    if (!move_uploaded_file($uploadedFile['tmp_name'], $tempFile)) {
        return ['success' => false, 'error' => t('restore_import.errors.error_uploading_file')];
    }
    
    // Get attachments directory using the proper function
    $attachmentsPath = getAttachmentsPath();
    
    if (!$attachmentsPath || !is_dir($attachmentsPath)) {
        unlink($tempFile);
        return ['success' => false, 'error' => t('restore_import.errors.cannot_find_attachments_directory')];
    }
    
    // Extract ZIP
    $zip = new ZipArchive;
    $res = $zip->open($tempFile);
    
    if ($res !== TRUE) {
        unlink($tempFile);
        return ['success' => false, 'error' => t('restore_import.errors.cannot_open_zip')];
    }
    
    // Enforce the storage quota over the whole archive BEFORE storing
    // anything, so a refusal never leaves a partial import behind. Zip entry
    // sizes are the uncompressed sizes; blocked file types the validation
    // skips only make the estimate conservative.
    $attachmentsBytesEstimate = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        if (substr($stat['name'], -1) === '/' || poznoteIsAttachmentsArchiveManifest($stat['name'])) {
            continue;
        }
        $attachmentsBytesEstimate += max(0, (int)($stat['size'] ?? 0));
    }
    if ($attachmentsBytesEstimate > 0) {
        $quotaError = poznoteCheckAttachmentStorageQuota($attachmentsBytesEstimate);
        if ($quotaError !== null) {
            $zip->close();
            unlink($tempFile);
            return ['success' => false, 'error' => $quotaError];
        }
    }

    $importedCount = 0;
    $skippedCount = 0;
    $errors = [];
    $skippedFiles = [];

    // Extract each file
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $filename = $stat['name'];

        // Skip directories
        if (substr($filename, -1) === '/') {
            continue;
        }

        // The archive our own export produces carries a manifest and a
        // browsable index beside the files. They describe the archive, they
        // are not attachments, and importing them dropped two stray files
        // into the attachments directory and counted them as imported.
        if (poznoteIsAttachmentsArchiveManifest($filename)) {
            continue;
        }

        // Extract file content
        $content = poznoteZipReadEntry($zip, $i);
        if ($content === false) {
            $skippedCount++;
            $reason = t('restore_import.individual_notes.errors.cannot_read_file');
            $skippedFiles[] = ['source_path' => $filename, 'target_filename' => basename($filename), 'reason' => $reason];
            $errors[] = $filename . ': ' . $reason;
            continue;
        }

        $validation = poznoteValidateAttachmentFile($filename, null, $content);
        if (!$validation['success']) {
            $skippedCount++;
            $sourcePath = str_replace('\\', '/', $filename);
            $targetFilename = poznoteNormalizeAttachmentFilename($filename);
            $skippedFiles[] = [
                'source_path' => $sourcePath,
                'target_filename' => $targetFilename,
                'reason' => $validation['error']
            ];
            $errors[] = $sourcePath . ': ' . $validation['error'];
            continue;
        }

        // Store on local disk or in the S3 bucket
        if (poznoteStoreAttachmentContent($content, $validation['filename'], $validation['mime_type'] ?? 'application/octet-stream')) {
            $importedCount++;
        }
    }

    $zip->close();
    unlink($tempFile);

    if ($importedCount === 0 && $skippedCount > 0) {
        $skippedDetailsMessage = poznoteFormatSkippedAttachmentDetails($skippedFiles);
        return [
            'success' => false,
            'error' => t(
                'restore_import.import_attachments.errors.no_allowed_files',
                ['details' => $skippedDetailsMessage !== '' ? $skippedDetailsMessage : implode('; ', array_slice($errors, 0, 5))],
                'No attachments were imported because the ZIP only contained blocked file types. {{details}}'
            ),
            'skipped_attachments' => $skippedFiles
        ];
    }

    $message = t('restore_import.import_attachments.summary', ['count' => $importedCount]);
    if ($skippedCount > 0) {
        $message .= ' ' . t(
            'restore_import.import_attachments.skipped_blocked',
            ['count' => $skippedCount],
            '{{count}} file(s) skipped because their type is not allowed.'
        );
        $skippedDetailsMessage = poznoteFormatSkippedAttachmentDetails($skippedFiles);
        if ($skippedDetailsMessage !== '') {
            $message .= "\n" . $skippedDetailsMessage;
        }
    }

    return ['success' => true, 'message' => $message, 'skipped_attachments' => $skippedFiles];
}

/**
 * Works out whether an archive carries a folder structure, and its common root.
 *
 * Extracted from importIndividualNotesZip(). The dead $filesAnalyzed list it
 * used to build was dropped, nothing ever read it.
 *
 * @return array{has_subfolders: bool, root_folder: ?string}
 */
function poznoteAnalyzeImportZipStructure(ZipArchive $zip): array
{
    // Detect if ZIP contains folder structure and find common root
    $hasSubfolders = false;
    $hasFilesAtRoot = false;
    $rootFolderName = null;
    $allFilesShareSameRoot = true;

    // Analyze ZIP structure - collect all file paths
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $fileName = $stat['name'];
    
        // Skip directories themselves and hidden files
        if (substr($fileName, -1) === '/' || basename($fileName)[0] === '.') {
            continue;
        }
    
        // Get file extension
        $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    
        // Only consider valid note files
        if (!in_array($fileExtension, ['html', 'md', 'markdown', 'txt']) || poznoteIsExportedAttachmentPath($fileName)) {
            continue;
        }
    
    
        // Check if file is in a subdirectory
        $dirPath = dirname($fileName);
        if ($dirPath !== '.' && $dirPath !== '') {
            $hasSubfolders = true;
        
            // Extract root folder name
            $parts = explode('/', $fileName);
            if (count($parts) > 1) {
                $firstSegment = $parts[0];
            
                if ($rootFolderName === null) {
                    $rootFolderName = $firstSegment;
                } else if ($rootFolderName !== $firstSegment) {
                    // Found a file with a different root folder
                    $allFilesShareSameRoot = false;
                }
            }
        } else {
            // File is at root level - mark that we have files at root
            $hasFilesAtRoot = true;
        }
    }

    // If we have files at both root level and in subfolders, they don't share the same root
    if ($hasFilesAtRoot && $hasSubfolders) {
        $allFilesShareSameRoot = false;
    }

    // Only use rootFolderName if ALL files share the same root
    if (!$allFilesShareSameRoot || $rootFolderName === null) {
        $rootFolderName = null;
    }

    return ['has_subfolders' => $hasSubfolders, 'root_folder' => $rootFolderName];
}

/**
 * Counts the note files an archive holds, before importing anything.
 *
 * Extracted from importIndividualNotesZip() so the file-count limit can be
 * checked without reading the import loop.
 */
function poznoteCountImportableZipEntries(ZipArchive $zip): int
{
    $validFileCount = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $filename = $stat['name'];
    
        // Skip directories and non-note files
        if (substr($filename, -1) === '/' || !preg_match('/\.(html|md)$/i', $filename)) {
            continue;
        }
    
        // Get the base filename without path
        $baseFilename = basename($filename);
    
        // Only count files that follow the ID.extension pattern
        if (preg_match('/^(\d+)\.(html|md)$/i', $baseFilename)) {
            $validFileCount++;
        }
    }

    return $validFileCount;
}

/**
 * Rewrites the image references of a freshly imported Markdown note and records
 * the attachments it ends up pointing at.
 *
 * Handles Obsidian wikilinks (![[image.png]]) and plain relative Markdown links,
 * mapping both onto the attachments pre-extracted from the archive. Extracted
 * from importIndividualNotesZip(), where it was 200 lines nested three levels
 * deep inside the import loop.
 *
 * $importedDocuments maps the lowercase basename of every PDF of the archive
 * to its stored file. $usedAttachmentFiles, when given, collects the stored
 * filename of every attachment this note ended up with, so the caller knows
 * which PDFs no note pointed at.
 *
 * @return string The content with every reference rewritten.
 */
function poznoteResolveImportedImageReferences($con, string $content, $noteId, string $noteType, array $importedImages, array $attachmentIdMap, array $importedDocuments = [], ?array &$usedAttachmentFiles = null, array $declaredAttachments = []): string
{
        $noteAttachments = [];

        // Every file of the note, as its front matter lists them in a Poznote
        // structured export ("[real name.pdf](../attachments/<id>.pdf)"):
        // attached first and under their real names, including the ones the
        // text does not show. The passes below find them already attached.
        foreach ($declaredAttachments as $declared) {
            if (!is_string($declared) || !preg_match('/^\[(.*)\]\((.+)\)$/s', trim($declared), $declaredMatch)) {
                continue;
            }
            $declaredId = resolveImportedPoznoteAttachmentId($declaredMatch[2], $attachmentIdMap);
            if (isset($attachmentIdMap[$declaredId])) {
                addImportedPoznoteAttachmentToNote($noteAttachments, $attachmentIdMap[$declaredId], $declaredMatch[1]);
            }
        }

        if ($noteType === 'markdown' && (!empty($importedImages) || !empty($attachmentIdMap) || !empty($importedDocuments))) {
            // PDFs of an Obsidian vault: ![[doc.pdf]], [[doc.pdf]] and
            // [label](doc.pdf) all become a link to the attached file. Runs
            // before the image pass, which would turn an unknown ![[...]]
            // embed into a Markdown image.
            if (!empty($importedDocuments)) {
                $linkDocument = function ($reference, $label) use ($noteId, $importedDocuments, &$noteAttachments) {
                    $reference = rawurldecode(str_replace('\\', '/', trim((string)$reference)));
                    $documentKey = strtolower(basename($reference));
                    if (!isset($importedDocuments[$documentKey])) {
                        return null;
                    }

                    $documentInfo = $importedDocuments[$documentKey];
                    $attachmentId = addImportedPoznoteAttachmentToNote($noteAttachments, $documentInfo, $documentInfo['original_filename'] ?? null);
                    if ($attachmentId === null) {
                        return null;
                    }

                    $label = trim((string)$label);
                    if ($label === '') {
                        $label = $documentInfo['original_filename'] ?? basename($reference);
                    }

                    return '[' . $label . '](/api/v1/notes/' . $noteId . '/attachments/' . $attachmentId . ')';
                };

                // Wikilinks, embedded or not, with an optional #page=3 anchor and |alias
                $content = preg_replace_callback('/!?\[\[([^\]|#]+\.pdf)(?:#[^\]|]*)?(?:\|([^\]]*))?\]\]/i', function($matches) use ($linkDocument) {
                    return $linkDocument($matches[1], $matches[2] ?? '') ?? $matches[0];
                }, $content);

                // Relative Markdown links. A Poznote export names its files after
                // the attachment id (attachments/<uniqid>.pdf) and carries the real
                // filename in the label: those belong to the export pass below.
                $content = preg_replace_callback('/!?\[([^\]]*)\]\(<?([^()<>]+?\.pdf)(?:#[^()<>\s]*)?>?\)/i', function($matches) use ($linkDocument) {
                    $target = trim($matches[2]);
                    if (preg_match('#^(?:[a-z][a-z0-9+.-]*:|//)#i', $target)) {
                        return $matches[0];
                    }
                    if (preg_match('#(?:^|/)attachments/[0-9a-f]{13}\.pdf$#i', $target)) {
                        return $matches[0];
                    }
                    return $linkDocument($target, $matches[1]) ?? $matches[0];
                }, $content);
            }

            if (!empty($importedImages)) {
            // Match Obsidian wikilink image syntax: ![[filename.ext]] or ![[filename.ext|alt text]]
            $content = preg_replace_callback('/!\[\[([^\]|]+)(?:\|([^\]]*))?\]\]/', function($matches) use ($noteId, $importedImages, &$noteAttachments) {
                $imageName = trim($matches[1]);
                $altText = isset($matches[2]) ? trim($matches[2]) : $imageName;
            
                // Look up the image in our imported images (case-insensitive)
                $imageKey = strtolower(basename($imageName));
            
                if (isset($importedImages[$imageKey])) {
                    $imageInfo = $importedImages[$imageKey];
                
                    // Add to note's attachments if not already added
                    $alreadyAdded = false;
                    foreach ($noteAttachments as $att) {
                        if ($att['filename'] === $imageInfo['unique_filename']) {
                            $alreadyAdded = true;
                            break;
                        }
                    }
                
                    if (!$alreadyAdded) {
                        $attachmentId = uniqid();
                        $noteAttachments[] = [
                            'id' => $attachmentId,
                            'filename' => $imageInfo['unique_filename'],
                            'original_filename' => $imageInfo['original_filename'],
                            'file_size' => $imageInfo['file_size'],
                            'file_type' => $imageInfo['file_type'],
                            'uploaded_at' => date('Y-m-d H:i:s')
                        ];
                    } else {
                        // Find the existing attachment ID
                        foreach ($noteAttachments as $att) {
                            if ($att['filename'] === $imageInfo['unique_filename']) {
                                $attachmentId = $att['id'];
                                break;
                            }
                        }
                    }
                
                    // Convert to standard markdown with API path
                    return '![' . $altText . '](/api/v1/notes/' . $noteId . '/attachments/' . $attachmentId . ')';
                }
            
                // Image not found in imported images, keep original syntax but convert to standard markdown
                return '![' . $altText . '](' . $imageName . ')';
            }, $content);
        
            // Also handle standard markdown images that reference local files
            // ![alt](image.png) or ![alt](./image.png)
            // (<...> around an address with spaces, the way a converted HTML
            // file writes it)
            $content = preg_replace_callback('/!\[([^\]]*)\]\(<?(?:\.\/)?([^)<>\/][^)<>]*\.(?:png|jpg|jpeg|gif|webp|svg|bmp|ico))>?\)/i', function($matches) use ($noteId, $importedImages, &$noteAttachments) {
                $altText = $matches[1];
                $imageName = $matches[2];
            
                // Look up the image in our imported images (case-insensitive)
                $imageKey = strtolower(basename($imageName));
            
                if (isset($importedImages[$imageKey])) {
                    $imageInfo = $importedImages[$imageKey];
                
                    // Add to note's attachments if not already added
                    $alreadyAdded = false;
                    $attachmentId = null;
                    foreach ($noteAttachments as $att) {
                        if ($att['filename'] === $imageInfo['unique_filename']) {
                            $alreadyAdded = true;
                            $attachmentId = $att['id'];
                            break;
                        }
                    }
                
                    if (!$alreadyAdded) {
                        $attachmentId = uniqid();
                        $noteAttachments[] = [
                            'id' => $attachmentId,
                            'filename' => $imageInfo['unique_filename'],
                            'original_filename' => $imageInfo['original_filename'],
                            'file_size' => $imageInfo['file_size'],
                            'file_type' => $imageInfo['file_type'],
                            'uploaded_at' => date('Y-m-d H:i:s')
                        ];
                    }
                
                    // Convert to API path
                    return '![' . $altText . '](/api/v1/notes/' . $noteId . '/attachments/' . $attachmentId . ')';
                }
            
                // Image not found, keep original
                return $matches[0];
            }, $content);
            }
        
            // Handle Poznote-exported markdown images: (../)attachments/{attachmentId}.ext
            if (!empty($attachmentIdMap)) {
                $content = preg_replace_callback('/!\[([^\]]*)\]\((?:\.\.\/|\.\/|\/)*attachments\/([^\)]+)\)/i', function($matches) use ($noteId, $attachmentIdMap, &$noteAttachments) {
                    $altText = $matches[1];
                    $oldAttachmentId = resolveImportedPoznoteAttachmentId($matches[2], $attachmentIdMap);
                
                    if (isset($attachmentIdMap[$oldAttachmentId])) {
                        $imageInfo = $attachmentIdMap[$oldAttachmentId];
                        $newAttachmentId = addImportedPoznoteAttachmentToNote($noteAttachments, $imageInfo);
                        if ($newAttachmentId === null) {
                            return $matches[0];
                        }
                    
                        // Convert to API path
                        return '![' . $altText . '](/api/v1/notes/' . $noteId . '/attachments/' . $newAttachmentId . ')';
                    }
                
                    // Attachment not found, keep original
                    return $matches[0];
                }, $content);

                // Plain links, notably the "## Attachments" list appended to
                // exported markdown notes: [real name.pdf](attachments/id.pdf)
                $content = preg_replace_callback('/(?<!\!)\[([^\]]*)\]\((?:\.\.\/|\.\/|\/)*attachments\/([^\)\s]+)\)/i', function($matches) use ($noteId, $attachmentIdMap, &$noteAttachments) {
                    $label = $matches[1];
                    $oldAttachmentId = resolveImportedPoznoteAttachmentId($matches[2], $attachmentIdMap);

                    if (isset($attachmentIdMap[$oldAttachmentId])) {
                        $imageInfo = $attachmentIdMap[$oldAttachmentId];
                        // The link label is the original filename
                        $newAttachmentId = addImportedPoznoteAttachmentToNote($noteAttachments, $imageInfo, $label);
                        if ($newAttachmentId === null) {
                            return $matches[0];
                        }

                        return '[' . $label . '](/api/v1/notes/' . $noteId . '/attachments/' . $newAttachmentId . ')';
                    }

                    return $matches[0];
                }, $content);

                // Markdown notes can contain raw HTML blocks (notably Excalidraw containers).
                $content = preg_replace_callback('#(src|href)=(["\']?)(?:\.\.\/|\.\/|\/)*attachments/([^"\'>\s]+)\2#i', function($matches) use ($noteId, $attachmentIdMap, &$noteAttachments) {
                    $attr = $matches[1];
                    $quote = $matches[2];
                    $oldAttachmentId = resolveImportedPoznoteAttachmentId($matches[3], $attachmentIdMap);

                    if (isset($attachmentIdMap[$oldAttachmentId])) {
                        $imageInfo = $attachmentIdMap[$oldAttachmentId];
                        $newAttachmentId = addImportedPoznoteAttachmentToNote($noteAttachments, $imageInfo);
                        if ($newAttachmentId === null) {
                            return $matches[0];
                        }

                        return $attr . '=' . $quote . '/api/v1/notes/' . $noteId . '/attachments/' . $newAttachmentId . $quote;
                    }

                    return $matches[0];
                }, $content);
            }
        
        }

        // Update the note's attachments in the database if any were added
        // (after the pictures an HTML file kept inline, already stored). Any
        // note type: a task list carries its files in its front matter.
        if (!empty($noteAttachments)) {
            $existingStmt = $con->prepare("SELECT attachments FROM entries WHERE id = ?");
            $existingStmt->execute([$noteId]);
            $existingAttachments = json_decode((string)$existingStmt->fetchColumn(), true);
            $existingAttachments = is_array($existingAttachments) ? $existingAttachments : [];
            $attachmentsJson = json_encode(array_merge($existingAttachments, $noteAttachments));
            $updateStmt = $con->prepare("UPDATE entries SET attachments = ? WHERE id = ?");
            $updateStmt->execute([$attachmentsJson, $noteId]);
        }

        if ($usedAttachmentFiles !== null) {
            foreach ($noteAttachments as $noteAttachment) {
                $usedAttachmentFiles[$noteAttachment['filename']] = true;
            }
        }

    return $content;
}


function importIndividualNotesZip($uploadedFile, $workspace = null, $folder = null, $isLocalFile = false) {
    global $con;

    // If no workspace provided, get the first available workspace
    if (empty($workspace)) {
        $wsStmt = $con->query("SELECT name FROM workspaces ORDER BY name LIMIT 1");
        $workspace = $wsStmt->fetchColumn();
        if (!$workspace) {
            return ['success' => false, 'error' => t('restore_import.individual_notes.errors.no_workspace_available', [], 'No workspace available')];
        }
    }

    // Check file type
    if (!preg_match('/\.zip$/i', $uploadedFile['name'])) {
        return ['success' => false, 'error' => t('restore_import.errors.file_type_zip_only')];
    }

    $tempFile = poznoteImportTempFile('individual_notes');

    if ($isLocalFile) {
        // Archive already on the server (assembled by the background import
        // job): move_uploaded_file() refuses anything that was not an HTTP
        // upload of this very request.
        if (!copy($uploadedFile['tmp_name'], $tempFile)) {
            return ['success' => false, 'error' => t('restore_import.errors.error_uploading_file')];
        }
    } elseif (!move_uploaded_file($uploadedFile['tmp_name'], $tempFile)) {
        return ['success' => false, 'error' => t('restore_import.errors.error_uploading_file')];
    }
    
    // Validate workspace exists
    $stmt = $con->prepare("SELECT name FROM workspaces WHERE name = ?");
    $stmt->execute([$workspace]);
    if (!$stmt->fetch()) {
        unlink($tempFile);
        return ['success' => false, 'error' => t('restore_import.individual_notes.errors.workspace_not_found')];
    }
    
    // The folder chosen for the import: the archive's folders are created
    // inside it, and its notes without a folder land in it
    [$baseFolderId, $baseFolderName] = poznoteImportTargetFolder($con, $workspace, $folder);

    $entriesPath = getEntriesPath();
    if (!$entriesPath || !is_dir($entriesPath)) {
        unlink($tempFile);
        return ['success' => false, 'error' => t('restore_import.individual_notes.errors.entries_dir_not_found')];
    }
    
    // Open ZIP file
    $zip = new ZipArchive;
    $res = $zip->open($tempFile);
    
    if ($res !== TRUE) {
        unlink($tempFile);
        return ['success' => false, 'error' => t('restore_import.errors.cannot_open_zip')];
    }
    
    $maxFiles = (int)(poznoteResolveGlobalSetting('import_max_zip_files', 'POZNOTE_IMPORT_MAX_ZIP_FILES', '300'));
    
    // Track if we started a transaction for cleanup purposes
    $transactionStarted = false;
    
    $zipStructure = poznoteAnalyzeImportZipStructure($zip);
    $hasSubfolders = $zipStructure['has_subfolders'];
    $rootFolderName = $zipStructure['root_folder'];
    
    // Map to store folder paths to folder IDs
    $folderMap = [];
    $createdFolders = 0;
    
    // First pass: count valid files in the ZIP to enforce limit BEFORE importing anything
    $validFileCount = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $fileName = $stat['name'];
        
        // Skip directories and hidden files
        if (substr($fileName, -1) === '/' || basename($fileName)[0] === '.') {
            continue;
        }
        
        // Get file extension
        $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        
        // Only count HTML, MD, Markdown and TXT files
        if (in_array($fileExtension, ['html', 'md', 'markdown', 'txt']) && !poznoteIsExportedAttachmentPath($fileName)) {
            $validFileCount++;
        }
    }
    
    // Check if the number of valid files exceeds the limit
    if ($validFileCount > $maxFiles) {
        $zip->close();
        unlink($tempFile);
        return [
            'success' => false,
            'error' => t('restore_import.individual_notes.errors.too_many_files', ['max' => $maxFiles, 'count' => $validFileCount])
        ];
    }
    
    // Get attachments directory for importing images
    $attachmentsPath = getAttachmentsPath();
    if (!$attachmentsPath || !is_dir($attachmentsPath)) {
        // Try to create the attachments directory
        if (!createDirectoryWithPermissions($attachmentsPath)) {
            $zip->close();
            unlink($tempFile);
            return ['success' => false, 'error' => 'Cannot create attachments directory'];
        }
    }
    
    // Pre-extract all images from the ZIP and build a mapping of original filename to stored filename
    // This handles Obsidian-style image references like ![[image.png]]
    $imageExtensions = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'bmp', 'ico'];
    $importedImages = []; // Maps original filename (lowercase) to stored attachment info
    $attachmentIdMap = []; // Maps attachment IDs from exported notes to stored attachment info
    // PDFs are picked up wherever they sit in the archive: an Obsidian vault
    // keeps them next to the notes or in its attachments folder
    $importedPdfs = []; // Every stored PDF, in archive order
    $importedDocuments = []; // Maps original filename (lowercase) to stored PDF info
    $usedAttachmentFiles = []; // Stored filenames that ended up attached to a note
    $unreadFiles = []; // Files of the archive that could not be read, reported at the end
    $storedAttachmentFiles = []; // Every file this pass stored; those no note took are removed at the end

    // Enforce the storage quota over the whole attachments pass BEFORE storing
    // anything: the per-note check in importSingleNoteFile() never sees these
    // files, and refusing mid-pass would leave orphaned attachment files
    // behind. Zip entry sizes are the uncompressed sizes, so the estimate
    // matches what would actually be stored; files the validation later skips
    // only make it conservative.
    $attachmentsBytesEstimate = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $fileName = $stat['name'];
        if (substr($fileName, -1) === '/' || basename($fileName)[0] === '.') {
            continue;
        }
        $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if (preg_match('#(?:^|/)attachments/[^/]+$#', $fileName) || $fileExtension === 'pdf' || in_array($fileExtension, $imageExtensions, true)) {
            $attachmentsBytesEstimate += max(0, (int)($stat['size'] ?? 0));
        }
    }
    if ($attachmentsBytesEstimate > 0) {
        $quotaError = poznoteCheckAttachmentStorageQuota($attachmentsBytesEstimate);
        if ($quotaError !== null) {
            $zip->close();
            unlink($tempFile);
            return ['success' => false, 'error' => $quotaError];
        }
    }

    // Keep the per-request usage cache accurate while this pass stores files,
    // so the per-note quota checks that follow see the space consumed here
    // (same pattern as importSingleNoteFile for note content).
    $attachmentsAreRemote = poznoteAttachmentsAreRemote();
    $attachmentQuotaLimits = poznoteGetUserQuotaLimits();
    $attachmentQuotaTracked = poznoteUserQuotasApply() && ($attachmentsAreRemote
        ? $attachmentQuotaLimits['max_storage_s3_bytes'] > 0
        : $attachmentQuotaLimits['max_storage_bytes'] > 0);
    $bumpAttachmentUsage = function ($bytes) use ($attachmentsAreRemote, $attachmentQuotaTracked) {
        if (!$attachmentQuotaTracked || $bytes <= 0) {
            return;
        }
        if ($attachmentsAreRemote) {
            poznoteGetActiveUserS3UsageBytes((int)$bytes);
        } else {
            poznoteGetActiveUserStorageUsageBytes((int)$bytes);
        }
    };

    for ($i = 0; $i < $zip->numFiles; $i++) {
        // Milestone for the background import job (no-op in the synchronous
        // flow): this pass stores every image/attachment in the archive, the
        // slow part of a media-heavy import.
        poznoteRestoreReportProgress('attachments', $i + 1, $zip->numFiles);

        $stat = $zip->statIndex($i);
        $fileName = $stat['name'];

        // Skip directories and hidden files/folders
        if (substr($fileName, -1) === '/' || basename($fileName)[0] === '.') {
            continue;
        }
        
        // Skip files in hidden folders (like .obsidian)
        if (preg_match('/\/\./', $fileName) || strpos($fileName, '.') === 0) {
            $parts = explode('/', $fileName);
            $skipFile = false;
            foreach ($parts as $part) {
                if (!empty($part) && $part[0] === '.') {
                    $skipFile = true;
                    break;
                }
            }
            if ($skipFile) continue;
        }
        
        // Get file extension
        $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        // A Poznote export ships every attachment in attachments/, not just
        // images: PDFs and other documents must be restored too. Outside that
        // folder only images are relevant (Obsidian-style ![[image.png]] refs).
        $isPoznoteAttachment = (bool)preg_match('#(?:^|/)attachments/([^/]+)$#', $fileName, $matches);
        $isPdf = ($fileExtension === 'pdf');
        if (!$isPoznoteAttachment && !$isPdf && !in_array($fileExtension, $imageExtensions)) {
            continue;
        }

        // Extract image content
        $imageContent = poznoteZipReadEntry($zip, $i);
        if ($imageContent === false) {
            $unreadFiles[] = basename($fileName) . ': ' . t('restore_import.individual_notes.errors.cannot_read_file');
            continue;
        }

        // Check if this is from an attachments/ folder (Poznote export)
        if ($isPoznoteAttachment) {
            // Keep the same blocked-type rules as the dedicated attachments import
            $validation = poznoteValidateAttachmentFile(basename($fileName), null, $imageContent);
            if (!$validation['success']) {
                continue;
            }

            $attachmentId = $fileExtension !== ''
                ? preg_replace('/\.' . preg_quote($fileExtension, '/') . '$/i', '', basename($matches[1]))
                : basename($matches[1]);

            // Generate unique filename for storage
            $uniqueFilename = uniqid() . '_' . time() . ($fileExtension !== '' ? '.' . $fileExtension : '');

            $mimeType = $validation['mime_type'] ?? null;
            if ($mimeType === null || $mimeType === '') {
                $mimeType = in_array($fileExtension, $imageExtensions, true)
                    ? 'image/' . ($fileExtension === 'jpg' ? 'jpeg' : $fileExtension)
                    : 'application/octet-stream';
            }

            // Save the attachment (local disk or S3 bucket)
            if (poznoteStoreAttachmentContent($imageContent, $uniqueFilename, $mimeType)) {
                $storedAttachmentFiles[$uniqueFilename] = true;
                // Store mapping by attachment ID for Poznote exports
                $attachmentIdMap[$attachmentId] = [
                    'unique_filename' => $uniqueFilename,
                    'file_size' => strlen($imageContent),
                    'file_type' => $mimeType
                ];
                $bumpAttachmentUsage(strlen($imageContent));

                // A Poznote export names its files after the attachment id
                // (uniqid) and is fully served by $attachmentIdMap. Anything
                // else is a vault whose attachment folder happens to be named
                // "attachments": its files are referred to by name
                // (![[photo.png]]), and its PDFs get the same treatment as the
                // ones lying next to the notes.
                $isExportedAttachmentId = (bool)preg_match('/^[0-9a-f]{13}$/i', $attachmentId);
                if (!$isExportedAttachmentId && ($isPdf || in_array($fileExtension, $imageExtensions, true))) {
                    $namedInfo = $attachmentIdMap[$attachmentId] + [
                        'original_filename' => basename($fileName),
                        'zip_path' => $fileName
                    ];
                    if ($isPdf) {
                        $importedPdfs[] = $namedInfo;
                        $importedDocuments[strtolower(basename($fileName))] = $namedInfo;
                    } else {
                        $importedImages[strtolower(basename($fileName))] = $namedInfo;
                    }
                }
            }
        } elseif ($isPdf) {
            // Loose PDF, next to the notes. Same blocked-type rules as above:
            // the extension alone does not make the content a PDF.
            $validation = poznoteValidateAttachmentFile(basename($fileName), null, $imageContent);
            if (!$validation['success']) {
                continue;
            }

            $uniqueFilename = uniqid() . '_' . time() . '.pdf';
            $mimeType = $validation['mime_type'] ?? null;
            if ($mimeType === null || $mimeType === '') {
                $mimeType = 'application/pdf';
            }

            if (poznoteStoreAttachmentContent($imageContent, $uniqueFilename, $mimeType)) {
                $storedAttachmentFiles[$uniqueFilename] = true;
                $pdfInfo = [
                    'unique_filename' => $uniqueFilename,
                    'original_filename' => basename($fileName),
                    'file_size' => strlen($imageContent),
                    'file_type' => $mimeType,
                    'zip_path' => $fileName
                ];
                $importedPdfs[] = $pdfInfo;
                $importedDocuments[strtolower(basename($fileName))] = $pdfInfo;
                $bumpAttachmentUsage(strlen($imageContent));
            }
        } else {
            // Regular image (Obsidian-style or loose images)
            // Get the original filename (basename only, for matching with ![[filename]])
            $originalFilename = basename($fileName);

            // Same rules as the attachments/ and PDF branches above: the
            // extension does not make the content an image. The type stored
            // is the one read in the bytes, so an HTML page named evil.png is
            // a text/html attachment, served as a download, never an inline
            // image/png (GHSA-h4wr-xhhh-h432).
            $validation = poznoteValidateAttachmentFile($originalFilename, null, $imageContent);
            if (!$validation['success']) {
                continue;
            }
            $mimeType = (string)($validation['mime_type'] ?? '');
            if ($mimeType === '') {
                $mimeType = 'application/octet-stream';
            }

            // Generate unique filename for storage
            $uniqueFilename = uniqid() . '_' . time() . '.' . $fileExtension;

            // Save the image (local disk or S3 bucket)
            if (poznoteStoreAttachmentContent($imageContent, $uniqueFilename, $mimeType)) {
                $storedAttachmentFiles[$uniqueFilename] = true;
                // Store mapping using lowercase key for case-insensitive matching
                $importedImages[strtolower($originalFilename)] = [
                    'unique_filename' => $uniqueFilename,
                    'original_filename' => $originalFilename,
                    'file_size' => strlen($imageContent),
                    'file_type' => $mimeType
                ];
                $bumpAttachmentUsage(strlen($imageContent));
            }
        }
    }
    
    $importedCount = 0;
    $errorCount = count($unreadFiles);
    $errors = $unreadFiles;
    
    // Use shared helper wrapped in closure for local use. Paths of the
    // archive are created inside the folder chosen for the import.
    $createFolderHierarchy = function($folderPath) use ($con, $workspace, &$folderMap, &$createdFolders, $baseFolderId) {
        return createFolderHierarchyFromPath($con, $workspace, $folderPath, $folderMap, $createdFolders, $baseFolderId);
    };
    
    // Configure SQLite for better performance and reduce locking
    try {
        $con->exec("PRAGMA journal_mode=WAL");
        $con->exec("PRAGMA synchronous=NORMAL");
        $con->exec("PRAGMA busy_timeout=10000"); // 10 seconds timeout
    } catch (PDOException $e) {
        error_log("Warning: Could not set SQLite pragmas: " . $e->getMessage());
    }
    
    // Start a transaction for all imports to improve performance
    try {
        $con->beginTransaction();
        $transactionStarted = true;
    } catch (PDOException $e) {
        $zip->close();
        unlink($tempFile);
        return ['success' => false, 'error' => 'Cannot start database transaction: ' . $e->getMessage()];
    }
    
    // A directory of the archive as a folder path: without the folder that
    // wraps the whole archive, and without the "Uncategorized" directory
    // older structured exports put the notes without a folder in.
    $stripZipDir = function (string $dirPath) use ($rootFolderName): string {
        $dirPath = trim($dirPath === '.' ? '' : $dirPath, '/');
        if ($rootFolderName && ($dirPath === $rootFolderName || strpos($dirPath, $rootFolderName . '/') === 0)) {
            $dirPath = trim(substr($dirPath, strlen($rootFolderName)), '/');
        }
        return $dirPath === 'Uncategorized' ? '' : $dirPath;
    };

    // Folder a file of the archive lands in: [folder id, legacy folder name,
    // whether the file sits at the root of the archive]. Only a file at the
    // root takes the folder its front matter names: elsewhere, where the file
    // sits is the folder. $ownSubfolder keeps the file's own directory even
    // when no note sits in a subfolder (a PDF in attachments/ next to
    // root-level notes).
    $resolveTargetFolder = function ($fileName, $ownSubfolder = false) use ($hasSubfolders, $baseFolderId, $baseFolderName, $createFolderHierarchy, $stripZipDir) {
        $dirPath = dirname($fileName);
        $inSubfolder = ($dirPath !== '.' && $dirPath !== '');

        if ($hasSubfolders || ($ownSubfolder && $inSubfolder)) {
            $relative = $stripZipDir($dirPath);
            if ($relative !== '') {
                $targetFolderId = $createFolderHierarchy($relative);
                if ($targetFolderId !== null) {
                    $segments = explode('/', $relative);
                    return [$targetFolderId, end($segments), false];
                }
            }
        }

        return [$baseFolderId, $baseFolderName, true];
    };

    // Empty folders: a Poznote export keeps them as a .gitkeep file
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $keepName = (string)$zip->getNameIndex($i);
        if (basename($keepName) !== '.gitkeep') {
            continue;
        }
        $keepDir = dirname($keepName);
        if ($keepDir === '.' || $keepDir === '' || preg_match('#(?:^|/)\.#', $keepDir)) {
            continue;
        }
        $relative = $stripZipDir($keepDir);
        if ($relative !== '') {
            $createFolderHierarchy($relative);
        }
    }

    $notesByPath = [];      // lowercased archive path => [id, title], for the links between notes
    $importedNoteFiles = []; // [id, path, type] of every note created

    // Second pass: actually import the files
    $processedNotes = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $fileName = $stat['name'];

        // Skip directories and hidden files
        if (substr($fileName, -1) === '/' || basename($fileName)[0] === '.') {
            continue;
        }

        // Get file extension
        $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        // Only process HTML, MD, Markdown and TXT files
        if (!in_array($fileExtension, ['html', 'md', 'markdown', 'txt']) || poznoteIsExportedAttachmentPath($fileName)) {
            continue;
        }

        // Milestone for the background import job (no-op otherwise)
        $processedNotes++;
        poznoteRestoreReportProgress('notes', $processedNotes, $validFileCount);

        // Extract file content
        $content = poznoteZipReadEntry($zip, $i, 5);
        if ($content === false) {
            $errorCount++;
            $errors[] = basename($fileName) . ': ' . t('restore_import.individual_notes.errors.cannot_read_file');
            continue;
        }
        
        // The README a Poznote export writes is no note of the user's
        if ($fileName === POZNOTE_STRUCTURED_EXPORT_README) {
            $readmeStart = ltrim(preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? '');
            foreach (POZNOTE_STRUCTURED_EXPORT_README_HEADINGS as $readmeHeading) {
                if (strpos($readmeStart, $readmeHeading) === 0) {
                    continue 2;
                }
            }
        }

        // Determine folder from ZIP structure (if hasSubfolders is true)
        [$targetFolderId, $targetFolderName, $atArchiveRoot] = $resolveTargetFolder($fileName);

        try {
            // Import note using shared helper (skip file write - image processing may modify content)
            $result = importSingleNoteFile($con, $content, $fileName, $fileExtension, $workspace, $targetFolderName, $targetFolderId, $entriesPath, false, [
                'front_matter_folder' => $atArchiveRoot,
                'base_folder_id' => $baseFolderId,
            ]);
            if (!$result['success']) {
                $errorCount++;
                $errors[] = basename($fileName) . ': ' . $result['error'];
                continue;
            }
            $noteId = $result['noteId'];
            $noteType = $result['noteType'];
            $content = $result['content'];
            $title = $result['title'];
            
            // Process Obsidian-style image references ![[image.png]] and convert to standard markdown
            // Also build the attachments array for this note
            $declaredAttachments = $result['frontMatter']['attachments'] ?? [];
            $resolvedContent = poznoteResolveImportedImageReferences($con, $content, $noteId, $noteType, $importedImages, $attachmentIdMap, $importedDocuments, $usedAttachmentFiles, is_array($declaredAttachments) ? $declaredAttachments : []);

            // The entries.entry column was filled before the rewrite: keep it
            // in step with the file, or the attachments row (which reads the
            // column to leave out the images embedded in the note) lists the
            // embedded images until the note is first saved.
            if ($resolvedContent !== $content) {
                $entryStmt = $con->prepare("UPDATE entries SET entry = ? WHERE id = ?");
                $entryStmt->execute([$resolvedContent, $noteId]);
            }
            $content = $resolvedContent;

            // Save content to file
            if (writeNoteToFile($entriesPath, $noteId, $noteType, $title, $content)) {
                $importedCount++;
                $notesByPath[mb_strtolower($fileName, 'UTF-8')] = ['id' => (int)$noteId, 'title' => (string)$title];
                $importedNoteFiles[] = ['id' => (int)$noteId, 'path' => $fileName, 'type' => $noteType];
            } else {
                $errorCount++;
                $errors[] = basename($fileName) . ': Cannot write file';
                $stmt = $con->prepare("DELETE FROM entries WHERE id = ?");
                $stmt->execute([$noteId]);
            }
            
        } catch (Exception $e) {
            $errorCount++;
            $errors[] = basename($fileName) . ': ' . $e->getMessage();
        }
    }
    
    // Third pass: a PDF no note pointed at becomes a note of its own, titled
    // after the file, with the PDF as its attachment
    $pdfNotesCount = 0;
    foreach ($importedPdfs as $pdfInfo) {
        if (isset($usedAttachmentFiles[$pdfInfo['unique_filename']])) {
            continue;
        }

        $pdfName = $pdfInfo['original_filename'];

        try {
            $quotaError = poznoteCheckNoteQuota($con);
            if ($quotaError !== null) {
                throw new Exception($quotaError);
            }

            [$targetFolderId, $targetFolderName] = $resolveTargetFolder($pdfInfo['zip_path'], true);

            $title = pathinfo($pdfName, PATHINFO_FILENAME);
            if ($title === '') {
                $title = $pdfName;
            }
            // A vault often holds "report.md" next to "report.pdf"
            $title = generateUniqueTitle($title, null, $workspace, $targetFolderId);

            $noteId = insertNoteIntoDb($con, $title, '', $targetFolderName, $targetFolderId, $workspace, 'markdown', '', 0, null, null);

            $noteAttachments = [];
            addImportedPoznoteAttachmentToNote($noteAttachments, $pdfInfo, $pdfName);
            $updateStmt = $con->prepare("UPDATE entries SET attachments = ? WHERE id = ?");
            $updateStmt->execute([json_encode($noteAttachments), $noteId]);

            if (!writeNoteToFile($entriesPath, $noteId, 'markdown', $title, '')) {
                $stmt = $con->prepare("DELETE FROM entries WHERE id = ?");
                $stmt->execute([$noteId]);
                throw new Exception('Cannot write file');
            }

            $usedAttachmentFiles[$pdfInfo['unique_filename']] = true;
            $pdfNotesCount++;
        } catch (Exception $e) {
            // Nothing references the stored file any more
            poznoteDeleteAttachmentFile($pdfInfo['unique_filename']);
            $errorCount++;
            $errors[] = $pdfName . ': ' . $e->getMessage();
        }
    }

    // Links between the notes of the archive ([text](../Plan.md), ![[Plan]],
    // [text](../Folder/)) now point at the notes and folders just created
    if ($importedNoteFiles !== []) {
        $foldersByDir = [];
        $rootPrefix = $rootFolderName ? $rootFolderName . '/' : '';
        foreach ($folderMap as $relativePath => $mappedFolderId) {
            if ($mappedFolderId !== null) {
                $foldersByDir[mb_strtolower($rootPrefix . $relativePath . '/', 'UTF-8')] = (int)$mappedFolderId;
            }
        }
        $sectionSlug = function_exists('poznoteSectionSlug') ? 'poznoteSectionSlug' : null;
        $readStmt = $con->prepare('SELECT heading, entry FROM entries WHERE id = ?');
        $writeStmt = $con->prepare('UPDATE entries SET entry = ? WHERE id = ?');
        foreach ($importedNoteFiles as $importedNote) {
            if ($importedNote['type'] !== 'markdown' && $importedNote['type'] !== 'tasklist') {
                continue;
            }
            $readStmt->execute([$importedNote['id']]);
            $stored = $readStmt->fetch(PDO::FETCH_ASSOC);
            if (!$stored) {
                continue;
            }
            $noteDir = dirname($importedNote['path']);
            $noteDir = ($noteDir === '.' || $noteDir === '') ? '' : $noteDir . '/';
            $before = (string)$stored['entry'];
            if ($importedNote['type'] === 'tasklist') {
                $tasks = json_decode($before, true);
                if (!is_array($tasks)) {
                    continue;
                }
                foreach ($tasks as &$task) {
                    if (isset($task['text']) && is_string($task['text'])) {
                        $task['text'] = poznoteImportRewriteLinks($task['text'], $noteDir, $notesByPath, $foldersByDir, $sectionSlug);
                    }
                    if (isset($task['subtasks']) && is_array($task['subtasks'])) {
                        foreach ($task['subtasks'] as &$subtask) {
                            if (isset($subtask['text']) && is_string($subtask['text'])) {
                                $subtask['text'] = poznoteImportRewriteLinks($subtask['text'], $noteDir, $notesByPath, $foldersByDir, $sectionSlug);
                            }
                        }
                        unset($subtask);
                    }
                }
                unset($task);
                $after = json_encode($tasks, JSON_UNESCAPED_UNICODE);
                if ($after === false || json_decode($after, true) == json_decode($before, true)) {
                    continue;
                }
            } else {
                $after = poznoteImportRewriteLinks($before, $noteDir, $notesByPath, $foldersByDir, $sectionSlug);
            }
            if ($after !== $before) {
                $writeStmt->execute([$after, $importedNote['id']]);
                writeNoteToFile($entriesPath, $importedNote['id'], $importedNote['type'], (string)$stored['heading'], $after);
            }
        }
    }

    // Commit the transaction
    try {
        if ($transactionStarted) {
            $con->commit();
        }
    } catch (PDOException $e) {
        if ($transactionStarted) {
            $con->rollBack();
        }
        $zip->close();
        unlink($tempFile);
        return ['success' => false, 'error' => 'Database transaction failed: ' . $e->getMessage()];
    }
    
    $zip->close();
    unlink($tempFile);

    // Files of the archive no note took (an attachment of a note the import
    // skipped, an image nothing shows) would only take up space
    foreach ($storedAttachmentFiles as $storedFile => $_stored) {
        if (!isset($usedAttachmentFiles[$storedFile])) {
            poznoteDeleteAttachmentFile($storedFile);
        }
    }
    $attachedCount = count(array_intersect_key($usedAttachmentFiles, $storedAttachmentFiles));

    // Build result message
    $messageParts = [];
    
    if ($hasSubfolders && $createdFolders > 0) {
        $messageParts[] = t('restore_import.messages.notes_imported_with_folders', ['count' => $importedCount, 'folders' => $createdFolders, 'workspace' => $workspace], 'Imported {{count}} note(s) and created {{folders}} folder(s) in workspace "{{workspace}}".');
    } else {
        $folderDisplay = $baseFolderName === null ? t('restore_import.sections.individual_notes.no_folder', [], 'No folder (root level)') : $baseFolderName;
        $messageParts[] = t('restore_import.messages.notes_imported_zip', ['count' => $importedCount, 'workspace' => $workspace, 'folder' => $folderDisplay], 'Imported {{count}} note(s) from ZIP into workspace "{{workspace}}", folder "{{folder}}".');
    }
    
    // Add info about imported attachments (the PDFs that became notes of
    // their own are said below)
    $attachedCount -= $pdfNotesCount;
    if ($attachedCount > 0) {
        $messageParts[] = t('restore_import.messages.zip_attachments_imported', ['count' => $attachedCount], '{{count}} attachment(s) imported.');
    }

    if ($pdfNotesCount > 0) {
        $messageParts[] = t('restore_import.messages.pdf_notes_created', ['count' => $pdfNotesCount], '{{count}} PDF file(s) imported as notes, each one attached to a note named after the file.');
    }
    
    if ($errorCount > 0) {
        $messageParts[] = "{$errorCount} error(s): " . implode('; ', array_slice($errors, 0, 5));
    }
    
    $message = implode("\n", $messageParts);
    
    return ['success' => true, 'message' => $message];
}

function importIndividualNotes($uploadedFiles, $workspace = null, $folder = null) {
    global $con;
    
    // If no workspace provided, get the first available workspace
    if (empty($workspace)) {
        $wsStmt = $con->query("SELECT name FROM workspaces ORDER BY name LIMIT 1");
        $workspace = $wsStmt->fetchColumn();
        if (!$workspace) {
            return ['success' => false, 'error' => t('restore_import.individual_notes.errors.no_workspace_available', [], 'No workspace available')];
        }
    }
    
    // Check file count limit
    $maxFiles = (int)(poznoteResolveGlobalSetting('import_max_individual_files', 'POZNOTE_IMPORT_MAX_INDIVIDUAL_FILES', '50'));
    $fileCount = count($uploadedFiles['name']);
    
    if ($fileCount > $maxFiles) {
        return [
            'success' => false,
            'error' => t('restore_import.individual_notes.errors.too_many_files', ['max' => $maxFiles, 'count' => $fileCount])
        ];
    }
    
    // Validate workspace exists
    $stmt = $con->prepare("SELECT name FROM workspaces WHERE name = ?");
    $stmt->execute([$workspace]);
    if (!$stmt->fetch()) {
        return ['success' => false, 'error' => t('restore_import.individual_notes.errors.workspace_not_found')];
    }
    
    $entriesPath = getEntriesPath();
    if (!$entriesPath || !is_dir($entriesPath)) {
        return ['success' => false, 'error' => t('restore_import.individual_notes.errors.entries_dir_not_found')];
    }
    
    [$targetFolderId, $targetFolderName] = poznoteImportTargetFolder($con, $workspace, $folder);

    $importedCount = 0;
    $errorCount = 0;
    $errors = [];
    
    // Handle multiple file uploads
    $fileCount = count($uploadedFiles['name']);
    
    for ($i = 0; $i < $fileCount; $i++) {
        // Skip if there was an upload error
        if ($uploadedFiles['error'][$i] !== UPLOAD_ERR_OK) {
            $errorCount++;
            $errors[] = $uploadedFiles['name'][$i] . ': ' . t('restore_import.individual_notes.errors.upload_error');
            continue;
        }
        
        $fileName = $uploadedFiles['name'][$i];
        $tmpName = $uploadedFiles['tmp_name'][$i];
        $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        
        // Validate file type
        if (!in_array($fileExtension, ['html', 'md', 'markdown', 'txt', 'json'])) {
            $errorCount++;
            $errors[] = $fileName . ': ' . t('restore_import.individual_notes.errors.invalid_file_type', ['allowed' => '.html, .md, .markdown, .txt, .json']);
            continue;
        }
        
        // Read file content
        $content = file_get_contents($tmpName);
        if ($content === false) {
            $errorCount++;
            $errors[] = $fileName . ': ' . t('restore_import.individual_notes.errors.cannot_read_file');
            continue;
        }
        
        try {
            $result = importSingleNoteFile($con, $content, $fileName, $fileExtension, $workspace, $targetFolderName, $targetFolderId, $entriesPath, true, [
                'base_folder_id' => $targetFolderId,
            ]);
            if ($result['success']) {
                $importedCount++;
            } else {
                $errorCount++;
                $errors[] = $fileName . ': ' . $result['error'];
            }
        } catch (Exception $e) {
            $errorCount++;
            $errors[] = $fileName . ': ' . $e->getMessage();
        }
    }
    
    $folderDisplay = $targetFolderName === null ? t('restore_import.sections.individual_notes.no_folder', [], 'No folder (root level)') : $targetFolderName;
    $message = t('restore_import.messages.notes_imported', ['count' => $importedCount, 'workspace' => $workspace, 'folder' => $folderDisplay], 'Imported {{count}} note(s) into workspace "{{workspace}}", folder "{{folder}}".');
    if ($errorCount > 0) {
        $message .= " {$errorCount} error(s): " . implode('; ', $errors);
    }
    
    return [
        'success' => $importedCount > 0,
        'message' => $message,
        'error' => $errorCount > 0 ? implode('; ', $errors) : ''
    ];
}

}
