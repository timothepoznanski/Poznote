<?php
// API to save an Excalidraw diagram embedded in a note
require_once __DIR__ . '/../auth.php';
requireApiAuth();

header('Content-Type: application/json');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../lib/excalidraw-preview.php';
require_once __DIR__ . '/../lib/note-lock.php';

// Everything below only reads the session. A save carries megabytes when
// the diagram holds a photo and may wait on attachment storage (S3), and
// PHP's session lock would make every other request of this browser wait
// for it (issue #1567).
session_write_close();

// Check that the request is POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

$actor_user_id = (int)(getAuthenticatedUserId() ?? getCurrentUserId() ?? ($_SESSION['user_id'] ?? 0));

/**
 * 423 when another editor holds this note's edit lock, the same rule the
 * REST PATCH endpoint applies; returns only when the write may proceed.
 */
function excalidrawAssertNoteNotLockedByOther(int $note_id): void {
    $blockingLock = getBlockingNoteEditLock(
        (int)(getCurrentUserId() ?? ($_SESSION['user_id'] ?? 0)),
        $note_id,
        getNoteEditLockActorUserId()
    );
    if ($blockingLock !== null) {
        http_response_code(423);
        echo json_encode(['success' => false, 'message' => 'This note is currently being edited by ' . describeNoteEditLockHolder($blockingLock)]);
        exit;
    }
}

/**
 * The preview the note displays through <img>: the SVG Excalidraw exported,
 * crisp at any pixel density (issue #1434), with the theme it was exported
 * under taken back out of it (issue #1445) and its photos kept upright in a
 * dark theme (issue #1578). Returns null when the request
 * carries none, and answers 400 when it carries something that is not an
 * Excalidraw SVG. Both rules live in lib/excalidraw-preview.php.
 */
function excalidrawReadPreviewSvg(): ?string {
    $svg = $_POST['preview_svg'] ?? '';
    if (!is_string($svg) || trim($svg) === '') {
        return null;
    }
    $svg = poznoteStripExcalidrawPreviewTheme($svg);
    if (!poznoteIsAcceptableExcalidrawPreviewSvg($svg)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid image type']);
        exit;
    }
    return poznoteProtectExcalidrawPreviewPhotos($svg);
}

/**
 * The attachment list without the previews a save replaces. A preview that a
 * revision of the note still shows stays on disk, hidden from the note
 * (snapshot_only), so that restoring the revision brings its image back
 * instead of a broken one; poznotePruneSnapshotOnlyAttachments() deletes it
 * once no revision references it any more.
 */
function excalidrawRetirePreviews(int $note_id, array $attachments, array $oldIds): array {
    $snapshotContents = null;
    $kept = [];
    foreach ($attachments as $attachment) {
        if (!is_array($attachment) || !isset($attachment['id']) || !in_array($attachment['id'], $oldIds, true)) {
            $kept[] = $attachment;
            continue;
        }
        $snapshotContents = $snapshotContents ?? poznoteReadNoteSnapshotContents($note_id);
        if (poznoteAttachmentIsReferencedInSnapshots($note_id, $attachment, $snapshotContents)) {
            $attachment['snapshot_only'] = true;
            $kept[] = $attachment;
        } else {
            // Delete the old file (local disk or S3 bucket)
            poznoteDeleteAttachmentFile($attachment['filename'] ?? '');
        }
    }
    return $kept;
}

saveEmbeddedDiagram();

function saveEmbeddedDiagram() {
    global $con, $actor_user_id;
    
    $note_id = isset($_POST['note_id']) ? intval($_POST['note_id']) : 0;
    $diagram_id = isset($_POST['diagram_id']) ? trim($_POST['diagram_id']) : '';
    $workspace = trim($_POST['workspace'] ?? '') ?: getWorkspaceFilter();
    $diagram_data = isset($_POST['diagram_data']) ? $_POST['diagram_data'] : '';
    $cursor_position = isset($_POST['cursor_position']) ? intval($_POST['cursor_position']) : null;
    
    if ($note_id <= 0 || empty($diagram_id)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid note ID or diagram ID']);
        return;
    }
    
    try {
        // Load the existing note content using the note's native storage file.
        require_once __DIR__ . '/../functions.php';
        $stmt = $con->prepare("SELECT entry, type, attachments FROM entries WHERE id = ? AND workspace = ? AND trash = 0");
        $stmt->execute([$note_id, $workspace]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Note not found']);
            return;
        }

        excalidrawAssertNoteNotLockedByOther($note_id);

        // A note its owner locked keeps its diagrams, like it keeps its text
        // (lib/note-lock.php)
        if (poznoteNoteIsLocked($con, $note_id)) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => poznoteNoteLockedMessage(),
                'error' => poznoteNoteLockedMessage(),
                'code' => POZNOTE_NOTE_LOCKED_CODE,
                'locked' => true,
            ], JSON_UNESCAPED_UNICODE);
            return;
        }

        // A diagram lives in a Markdown note, the only text note there is
        $note_type = (string)($row['type'] ?? '');
        if ($note_type !== 'markdown') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Diagrams can only be embedded in a note']);
            return;
        }
        $content_file = getEntryFilename($note_id, $note_type);
        $read_file = $content_file;
        
        if (!file_exists($read_file)) {
            // Content file doesn't exist, try to get content from database.
            $html_content = $row['entry'] ?? '';
            
            // Create the native note file with the database content.
            $entriesDir = dirname($content_file);
            if (!is_dir($entriesDir)) {
                mkdir($entriesDir, 0755, true);
            }
            
            if (!empty($html_content)) {
                file_put_contents($content_file, $html_content);
            }
        } else {
            $html_content = file_get_contents($read_file);
            if ($html_content === false) {
                $html_content = $row['entry'] ?? '';
            }
        }
        
        // Save the preview as an attachment if provided
        $attachmentId = null;
        $image_data = excalidrawReadPreviewSvg();
        if ($image_data !== null) {
            // Get existing attachments from the already validated note row.
            $existingAttachments = !empty($row['attachments']) ? json_decode($row['attachments'], true) : [];
            if (!is_array($existingAttachments)) $existingAttachments = [];

            // Find and remove old Excalidraw image for this diagram
            $oldAttachmentId = null;

            // Extract old attachment ID from existing HTML for this specific diagram
            $diagram_pattern = '/<div[^>]*id="' . preg_quote($diagram_id, '/') . '"[^>]*>.*?<img[^>]+src="\/api\/v1\/notes\/' . preg_quote($note_id, '/') . '\/attachments\/([a-zA-Z0-9._-]+)"[^>]*>.*?<\/div>/s';
            $diagram_pattern_alt = '/<div[^>]*class="excalidraw-container"[^>]*id="' . preg_quote($diagram_id, '/') . '"[^>]*>.*?<img[^>]+src="\/api\/v1\/notes\/' . preg_quote($note_id, '/') . '\/attachments\/([a-zA-Z0-9._-]+)"[^>]*>.*?<\/div>/s';

            if (preg_match($diagram_pattern, $html_content, $matches) || preg_match($diagram_pattern_alt, $html_content, $matches)) {
                $oldAttachmentId = $matches[1];
            }

            // Remove old attachment if found. The note before this save
            // gets its automatic revision first, so that the preview it
            // shows is known to be still needed.
            // A copy of the diagram pasted into the same note shows the same
            // preview until it is edited in turn: the file stays while the
            // note still points to it elsewhere (issue #1576).
            if ($oldAttachmentId && substr_count($html_content, '/attachments/' . $oldAttachmentId . '"') > 1) {
                $oldAttachmentId = null;
            }
            if ($oldAttachmentId) {
                poznoteCreateAutomaticSnapshot($con, $note_id);
                $existingAttachments = excalidrawRetirePreviews((int)$note_id, $existingAttachments, [$oldAttachmentId]);
            }

            // Save the new preview as attachment
            $attachmentId = uniqid();
            $filename = $attachmentId . '_' . time() . '.svg';

            if (poznoteStoreAttachmentContent($image_data, $filename, 'image/svg+xml')) {
                // Add to attachments list
                $existingAttachments[] = [
                    'id' => $attachmentId,
                    'filename' => $filename,
                    'original_filename' => 'excalidraw_' . $diagram_id . '.svg',
                    'file_size' => strlen($image_data),
                    'file_type' => 'image/svg+xml',
                    'uploaded_at' => date('Y-m-d H:i:s')
                ];

                // Update attachments in database
                $updateStmt = $con->prepare("UPDATE entries SET attachments = ? WHERE id = ? AND workspace = ? AND trash = 0");
                $updateStmt->execute([json_encode($existingAttachments), $note_id, $workspace]);
            }
        }

        // Extract existing image classes and style to preserve border settings
        $existing_img_classes = '';
        $existing_img_style = '';
        // Pattern flexible: class before id, or id before class
        $pattern_for_extraction = '/<div[^>]*class="excalidraw-container"[^>]*id="' . preg_quote($diagram_id, '/') . '"[^>]*>.*?<img[^>]+class="([^"]*)"[^>]*style="([^"]*)".*?<\/div>/s';
        $pattern_for_extraction_alt = '/<div[^>]*id="' . preg_quote($diagram_id, '/') . '"[^>]*class="excalidraw-container"[^>]*>.*?<img[^>]+class="([^"]*)"[^>]*style="([^"]*)".*?<\/div>/s';
        if (preg_match($pattern_for_extraction, $html_content, $extraction_matches) || 
            preg_match($pattern_for_extraction_alt, $html_content, $extraction_matches)) {
            if (isset($extraction_matches[1])) {
                $existing_img_classes = $extraction_matches[1];
            }
            if (isset($extraction_matches[2])) {
                $existing_img_style = $extraction_matches[2];
            }
        } else {
            // Try extracting just class or just style separately (flexible order)
            $class_pattern = '/<div[^>]*class="excalidraw-container"[^>]*id="' . preg_quote($diagram_id, '/') . '"[^>]*>.*?<img[^>]+class="([^"]*)".*?<\/div>/s';
            $class_pattern_alt = '/<div[^>]*id="' . preg_quote($diagram_id, '/') . '"[^>]*class="excalidraw-container"[^>]*>.*?<img[^>]+class="([^"]*)".*?<\/div>/s';
            $style_pattern = '/<div[^>]*class="excalidraw-container"[^>]*id="' . preg_quote($diagram_id, '/') . '"[^>]*>.*?<img[^>]+style="([^"]*)".*?<\/div>/s';
            $style_pattern_alt = '/<div[^>]*id="' . preg_quote($diagram_id, '/') . '"[^>]*class="excalidraw-container"[^>]*>.*?<img[^>]+style="([^"]*)".*?<\/div>/s';
            
            if (preg_match($class_pattern, $html_content, $class_matches) || 
                preg_match($class_pattern_alt, $html_content, $class_matches)) {
                $existing_img_classes = $class_matches[1];
            }
            if (preg_match($style_pattern, $html_content, $style_matches) || 
                preg_match($style_pattern_alt, $html_content, $style_matches)) {
                $existing_img_style = $style_matches[1];
            }
        }
        
        // Build class attribute preserving border classes.
        // excalidraw-image-neutral says the file carries no theme, so the page
        // may paint the ground behind it and invert it in a dark theme
        // (issue #1445). A preview saved before that has the theme baked in
        // and keeps the class off, which leaves it rendered untouched.
        $img_classes = 'excalidraw-image excalidraw-image-neutral';
        if (!empty($existing_img_classes)) {
            // Preserve img-with-border and img-with-border-no-padding classes
            if (strpos($existing_img_classes, 'img-with-border-no-padding') !== false) {
                $img_classes .= ' img-with-border-no-padding';
            } elseif (strpos($existing_img_classes, 'img-with-border') !== false) {
                $img_classes .= ' img-with-border';
            }
        }
        
        // Build style attribute
        $base_style = 'max-width: 100%; height: auto;';
        if (!empty($existing_img_style)) {
            // Merge existing style with base style
            $img_style_attr = ' style="' . htmlspecialchars($base_style . ' ' . $existing_img_style) . '"';
        } else {
            $img_style_attr = ' style="' . $base_style . '"';
        }
        
        // A container that carries side margins (written by the Align command
        // of the rich-text editor before 7.0) keeps them: the container is
        // rebuilt from scratch below
        $container_align_style = '';
        $container_tag_pattern = '/<div\b(?=[^>]*class="excalidraw-container")(?=[^>]*id="' . preg_quote($diagram_id, '/') . '")[^>]*>/s';
        if (preg_match($container_tag_pattern, $html_content, $container_tag_match) &&
            preg_match('/\bstyle="([^"]*)"/', $container_tag_match[0], $container_style_match)) {
            foreach (['margin-left', 'margin-right'] as $margin_property) {
                if (preg_match('/(?:^|;)\s*' . $margin_property . '\s*:\s*(auto|0(?:px)?)\s*(?:;|$)/i', $container_style_match[1], $margin_match)) {
                    $container_align_style .= ' ' . $margin_property . ': ' . strtolower($margin_match[1]) . ';';
                }
            }
        }

        // Create the core diagram HTML without placeholders initially
        // Keep all attributes on a single line for consistent regex matching
        $diagram_html_core = '<div class="excalidraw-container" id="' . htmlspecialchars($diagram_id) . '" style="cursor: pointer; text-align: center;' . $container_align_style . '" data-diagram-id="' . htmlspecialchars($diagram_id) . '" data-excalidraw="' . htmlspecialchars($diagram_data) . '">';
        
        if ($attachmentId) {
            // Use attachment URL instead of base64
            $diagram_html_core .= '<img src="/api/v1/notes/' . $note_id . '/attachments/' . $attachmentId . '" class="' . $img_classes . '" data-is-excalidraw="true"' . $img_style_attr . ' alt="Excalidraw diagram" />';
        } else {
            $diagram_html_core .= '<i class="lucide lucide-draw-polygon" style="font-size: 48px; color: #666; margin-bottom: 10px;"></i>
                              <p style="color: #666; font-size: 16px; margin: 0;">Excalidraw diagram</p>';
        }
        
        $diagram_html_core .= '</div>';
        
        $diagram_html_replacement = "\n\n" . $diagram_html_core . "\n\n";

        // Find and replace the existing diagram container or button placeholder
        // Flexible patterns to match both attribute orders (class before id, or id before class)
        $pattern_with_placeholders = '/(<p class="excalidraw-placeholder"[^>]*><\/p>)?\s*<div[^>]*class="excalidraw-container"[^>]*id="' . preg_quote($diagram_id, '/') . '"[^>]*>.*?<\/div>\s*(<p class="excalidraw-placeholder"[^>]*><\/p>)?/s';
        $pattern_with_placeholders_alt = '/(<p class="excalidraw-placeholder"[^>]*><\/p>)?\s*<div[^>]*id="' . preg_quote($diagram_id, '/') . '"[^>]*class="excalidraw-container"[^>]*>.*?<\/div>\s*(<p class="excalidraw-placeholder"[^>]*><\/p>)?/s';
        $button_pattern = '/<button[^>]*id="' . preg_quote($diagram_id, '/') . '"[^>]*>.*?<\/button>/s';
        
        if (preg_match($pattern_with_placeholders, $html_content, $matches, PREG_OFFSET_CAPTURE)) {
            // Replace existing diagram container, keeping surrounding empty placeholders
            $match_start = $matches[0][1];
            $match_end = $match_start + strlen($matches[0][0]);
            $ph_before = (isset($matches[1]) && $matches[1][1] !== -1) ? $matches[1][0] : '';
            $ph_after = (isset($matches[2]) && $matches[2][1] !== -1) ? $matches[2][0] : '';

            $html_content = substr($html_content, 0, $match_start) . $ph_before . $diagram_html_replacement . $ph_after . substr($html_content, $match_end);
        } else if (preg_match($pattern_with_placeholders_alt, $html_content, $matches, PREG_OFFSET_CAPTURE)) {
            // Replace existing diagram container (alternate attribute order), keeping surrounding empty placeholders
            $match_start = $matches[0][1];
            $match_end = $match_start + strlen($matches[0][0]);
            $ph_before = (isset($matches[1]) && $matches[1][1] !== -1) ? $matches[1][0] : '';
            $ph_after = (isset($matches[2]) && $matches[2][1] !== -1) ? $matches[2][0] : '';

            $html_content = substr($html_content, 0, $match_start) . $ph_before . $diagram_html_replacement . $ph_after . substr($html_content, $match_end);
        } else if (preg_match($button_pattern, $html_content, $matches, PREG_OFFSET_CAPTURE)) {
            // Replace existing button placeholder without placeholders
            $html_content = preg_replace($button_pattern, $diagram_html_replacement, $html_content);
        } else {
            // Markdown stores the editable source directly, so the diagram is
            // a raw HTML block inserted at the caret.
            $diagram_html_new = $diagram_html_replacement;

            if ($cursor_position !== null && $html_content !== '') {
                $content_length = mb_strlen($html_content, 'UTF-8');
                if ($cursor_position >= 0 && $cursor_position <= $content_length) {
                    $html_content = mb_substr($html_content, 0, $cursor_position, 'UTF-8') .
                                   $diagram_html_new .
                                   mb_substr($html_content, $cursor_position, $content_length - $cursor_position, 'UTF-8');
                } else {
                    $html_content .= $diagram_html_new;
                }
            } else if ($html_content === '') {
                $html_content = trim($diagram_html_new) . "\n";
            } else {
                $html_content .= $diagram_html_new;
            }
        }
        
        $content_to_save = sanitizeMarkdownContent($html_content);

        // The note before this save: its automatic revision, at most one
        // every ten minutes
        poznoteCreateAutomaticSnapshot($con, $note_id);

        // Save the updated note content
        if (file_put_contents($content_file, $content_to_save) === false) {
            throw new Exception('Failed to write note file');
        }
        
        // Update the database with the new content and last modified time
        $stmt = $con->prepare("UPDATE entries SET entry = ?, updated = datetime('now'), updated_by_user_id = ? WHERE id = ? AND workspace = ? AND trash = 0");
        $stmt->execute([$content_to_save, $actor_user_id, $note_id, $workspace]);
        
        echo json_encode([
            'success' => true,
            'note_id' => $note_id,
            'diagram_id' => $diagram_id,
            'message' => 'Embedded diagram saved successfully'
        ]);
        
    } catch (Exception $e) {
        error_log("Error saving embedded diagram: " . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Server error']);
    }
}

