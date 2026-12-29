<?php
/**
 * Which pages and scripts may a member of a shared workspace open?
 *
 * The member's requests run on the owner's account, confined to one workspace
 * (enforceSharedWorkspaceScopeAccess in auth.php). Every script nginx can
 * serve is listed, and one that is not listed is refused, so a new page stays
 * closed to members until someone decides otherwise.
 * tests/api-routes.test.php fails while a page is missing here. The routes of
 * the REST API are in lib/api-routes.php.
 */

/** Refused. */
const PAGE_CLOSED = 'closed';
/** Open to the members who may edit; a read-only member is refused. */
const PAGE_EDITORS = 'editors';
/** Open to every member; a read-only member may not post to it. */
const PAGE_OPEN = 'open';
/** Open to every member, forms included: posting to it changes nothing. */
const PAGE_OPEN_FORMS = 'open forms';
/** Not held to the shared workspace. */
const PAGE_OUTSIDE = 'outside';

/** @return array<string,string> script name, as in SCRIPT_NAME => access */
function poznoteSharedWorkspacePages(): array
{
    return [
        // The owner's: settings, backups, shares, trash, administration
        '/admin/activity-log.php' => PAGE_CLOSED,
        '/admin/disaster-recovery.php' => PAGE_CLOSED,
        '/admin/oidc.php' => PAGE_CLOSED,
        '/admin/orphan-scanner.php' => PAGE_CLOSED,
        '/admin/smtp.php' => PAGE_CLOSED,
        '/admin/storage-stats.php' => PAGE_CLOSED,
        '/admin/users.php' => PAGE_CLOSED,
        '/admin/webhooks.php' => PAGE_CLOSED,
        '/ai_settings.php' => PAGE_CLOSED,
        '/ai_settings_user.php' => PAGE_CLOSED,
        '/api_backup_job.php' => PAGE_CLOSED,
        '/api_export_attachments.php' => PAGE_CLOSED,
        '/api_local_backup.php' => PAGE_CLOSED,
        '/api_restore_upload.php' => PAGE_CLOSED,
        '/api_s3_backup.php' => PAGE_CLOSED,
        '/api_s3_storage.php' => PAGE_CLOSED,
        '/api_upload_css.php' => PAGE_CLOSED,
        '/backup_export.php' => PAGE_CLOSED,
        '/git_sync.php' => PAGE_CLOSED,
        '/local_backup_settings.php' => PAGE_CLOSED,
        '/notes_manager.php' => PAGE_CLOSED,
        '/offline_notes.php' => PAGE_CLOSED,
        '/restore_import.php' => PAGE_CLOSED,
        '/s3_backup_settings.php' => PAGE_CLOSED,
        '/s3_settings.php' => PAGE_CLOSED,
        '/settings.php' => PAGE_CLOSED,
        '/shared.php' => PAGE_CLOSED,
        '/storage-stats-user.php' => PAGE_CLOSED,
        '/stt_settings.php' => PAGE_CLOSED,
        '/stt_settings_user.php' => PAGE_CLOSED,
        '/trash.php' => PAGE_CLOSED,
        '/user-webhooks.php' => PAGE_CLOSED,
        '/workspaces.php' => PAGE_CLOSED,

        // Pages that edit as they go, with no way of showing what they hold
        // without it: a read-only member opens the notes from the notes list
        '/create.php' => PAGE_EDITORS,
        '/dashboard.php' => PAGE_EDITORS,
        '/diary.php' => PAGE_EDITORS,
        '/excalidraw_editor.php' => PAGE_EDITORS,
        '/list_folders.php' => PAGE_EDITORS,
        '/revisions.php' => PAGE_EDITORS,
        '/share-target.php' => PAGE_EDITORS,
        '/speed_dial.php' => PAGE_EDITORS,
        '/tasks.php' => PAGE_EDITORS,

        // Read by posting a form: the search, and the exports
        '/api_download_note.php' => PAGE_OPEN_FORMS,
        '/api_export_note.php' => PAGE_OPEN_FORMS,
        '/index.php' => PAGE_OPEN_FORMS,

        // What a member works with
        '/api-docs/index.php' => PAGE_OPEN,
        '/api/v1/calendar/diary-entry.php' => PAGE_OPEN,
        '/api/v1/calendar/notes-by-date.php' => PAGE_OPEN,
        '/api/v1/calendar/notes-on-date.php' => PAGE_OPEN,
        '/api/v1/diary/diaries.php' => PAGE_OPEN,
        '/api/v1/diary/entries.php' => PAGE_OPEN,
        '/api/v1/speed-dial/boards.php' => PAGE_OPEN,
        '/api/v1/speed-dial/favicons.php' => PAGE_OPEN,
        '/api_ai_chat.php' => PAGE_OPEN,
        '/api_attachments.php' => PAGE_OPEN,
        '/api_branding.php' => PAGE_OPEN,
        '/api_export_entries.php' => PAGE_OPEN,
        '/api_export_folder.php' => PAGE_OPEN,
        '/api_export_structured.php' => PAGE_OPEN,
        '/api_import_dropped_notes.php' => PAGE_OPEN,
        '/api_note_info.php' => PAGE_OPEN,
        '/api_save_excalidraw.php' => PAGE_OPEN,
        '/api_transcribe.php' => PAGE_OPEN,
        '/api_upload_background.php' => PAGE_OPEN,
        '/api_upload_font.php' => PAGE_OPEN,
        '/attachments.php' => PAGE_OPEN,
        '/attachments_list.php' => PAGE_OPEN,
        '/drawio_viewer.php' => PAGE_OPEN,
        '/graph.php' => PAGE_OPEN,
        '/kanban_content.php' => PAGE_OPEN,
        '/list_tags.php' => PAGE_OPEN,
        '/mentions.php' => PAGE_OPEN,
        '/welcome.php' => PAGE_OPEN,

        // Not an action on the owner's workspace: signing in and out, changing
        // account, public shares, static files. audio_player.php never reaches the
        // check and filters on the shared workspace itself
        '/account_tree.php' => PAGE_OUTSIDE,
        '/api_health.php' => PAGE_OUTSIDE,
        '/audio_player.php' => PAGE_OUTSIDE,
        '/dark_mode_css.php' => PAGE_OUTSIDE,
        '/drawio_sandbox.php' => PAGE_OUTSIDE,
        '/i18n_js.php' => PAGE_OUTSIDE,
        '/index_css.php' => PAGE_OUTSIDE,
        '/index_js.php' => PAGE_OUTSIDE,
        '/login.php' => PAGE_OUTSIDE,
        '/logout.php' => PAGE_OUTSIDE,
        '/oauth/authorize.php' => PAGE_OUTSIDE,
        '/oauth/introspect.php' => PAGE_OUTSIDE,
        '/oauth/register.php' => PAGE_OUTSIDE,
        '/oauth/revoke.php' => PAGE_OUTSIDE,
        '/oauth/token.php' => PAGE_OUTSIDE,
        '/offline.php' => PAGE_OUTSIDE,
        '/oidc.php' => PAGE_OUTSIDE,
        '/oidc_callback.php' => PAGE_OUTSIDE,
        '/oidc_login.php' => PAGE_OUTSIDE,
        '/open_shared.php' => PAGE_OUTSIDE,
        '/public_folder.php' => PAGE_OUTSIDE,
        '/public_note.php' => PAGE_OUTSIDE,
        '/public_slug.php' => PAGE_OUTSIDE,
        '/pwa/manifest.php' => PAGE_OUTSIDE,
        '/switch_account.php' => PAGE_OUTSIDE,
    ];
}

/** What a member may do with a script; closed when nobody said. */
function poznoteSharedWorkspacePageAccess(string $scriptName): string
{
    return poznoteSharedWorkspacePages()['/' . ltrim($scriptName, '/')] ?? PAGE_CLOSED;
}
