<?php
/**
 * Who may call each route of the REST API.
 *
 * Every route has a line here. The router (public/api/v1/index.php) matches
 * the request against this table before anything else, and what the line says
 * decides how the caller is authenticated, whether a member of a shared
 * workspace gets through, and which handler runs. A request that matches no
 * line is answered 404 with no account opened, and a handler registered
 * without a line here is never reached: forgetting one closes the route, it
 * does not open it.
 *
 * The path is read once, here. The checks used to look for pieces of the URL
 * on their own ("/api/v1/admin", "/api/v1/notes/12"...), so a spelling that
 * the router accepted and a check did not recognise went through unchecked
 * (GHSA-gx5w-978j-c462). Do not add a check that reads the URL again: add
 * what it needs to the line.
 *
 * Adding a route: a line here, its handler in the router, and its entry in
 * tests/integration/isolation.test.php. tests/api-routes.test.php fails when
 * the table and the router disagree.
 */

// --- Who the caller has to be ------------------------------------------------

/** An account whose notes are read or written: X-User-ID says which one. */
const API_ACCOUNT = 'account';
/** The person signed in, for their own account or the instance: no X-User-ID needed. */
const API_CALLER = 'caller';
/** An administrator. */
const API_ADMIN = 'admin';
/** Anyone: the controller checks the share token (and its password) itself. */
const API_SHARE_LINK = 'share link';
/** A share link, or else a signed-in account: the controller tells them apart. */
const API_SHARE_LINK_OR_ACCOUNT = 'share link or account';

// --- What a member of a shared workspace may do with it ----------------------
// Their request runs on the owner's database, see enforceSharedWorkspaceScopeAccess().

/** Refused: it belongs to the owner. */
const MEMBER_NO = 'no';
/** Open to every member, those who may only read included. */
const MEMBER_READS = 'reads';
/** Open to the members who may edit. */
const MEMBER_EDITS = 'edits';

// --- Extra condition ---------------------------------------------------------

/** A browser session must have unlocked Settings (POZNOTE_SETTINGS_PASSWORD), see lib/api-step-up.php. */
const API_SETTINGS_UNLOCK = 'settings unlock';

/**
 * "METHOD /path" => [who, member, extra condition?]. The first line that
 * matches wins, so a fixed path comes before the one with a {parameter} that
 * would also match it.
 *
 * @return array<string,string[]>
 */
function poznoteApiRoutes(): array
{
    return [
        // notes
        'GET /notes/tab-check' => [API_ACCOUNT, MEMBER_READS],
        'GET /notes/resolve' => [API_ACCOUNT, MEMBER_READS],
        'POST /notes/reorder' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /notes/favorites/clear' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /notes/favorites/tags' => [API_ACCOUNT, MEMBER_EDITS],
        'DELETE /notes/favorites/tags' => [API_ACCOUNT, MEMBER_EDITS],
        'GET /notes/search' => [API_ACCOUNT, MEMBER_READS],
        'GET /notes/search/ids' => [API_ACCOUNT, MEMBER_READS],
        'GET /notes/{id}/backlinks' => [API_ACCOUNT, MEMBER_READS],
        'GET /notes/{id}/tasks' => [API_ACCOUNT, MEMBER_READS],
        'POST /notes/{id}/tasks' => [API_ACCOUNT, MEMBER_EDITS],
        'PATCH /notes/{id}/tasks/{taskId}' => [API_ACCOUNT, MEMBER_EDITS],
        'DELETE /notes/{id}/tasks/{taskId}' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /notes/{id}/tasks/{taskId}/subtasks' => [API_ACCOUNT, MEMBER_EDITS],
        'PATCH /notes/{id}/tasks/{taskId}/subtasks/{subtaskId}' => [API_ACCOUNT, MEMBER_EDITS],
        'DELETE /notes/{id}/tasks/{taskId}/subtasks/{subtaskId}' => [API_ACCOUNT, MEMBER_EDITS],
        'GET /notes/with-attachments' => [API_ACCOUNT, MEMBER_READS],
        'GET /notes/templates' => [API_ACCOUNT, MEMBER_READS],
        'GET /notes' => [API_ACCOUNT, MEMBER_READS],
        'GET /notes/{id}' => [API_ACCOUNT, MEMBER_READS],
        'POST /notes/{id}/lock' => [API_ACCOUNT, MEMBER_EDITS],
        'GET /notes/{id}/lock' => [API_ACCOUNT, MEMBER_READS],
        'POST /notes/{id}/lock/heartbeat' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /notes/{id}/lock/release' => [API_ACCOUNT, MEMBER_EDITS],
        'PUT /notes/{id}/locked' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /notes' => [API_ACCOUNT, MEMBER_EDITS],
        'PATCH /notes/{id}' => [API_ACCOUNT, MEMBER_EDITS],
        'DELETE /notes/{id}' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /notes/{id}/restore' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /notes/{id}/beacon' => [API_ACCOUNT, MEMBER_EDITS],
        'PUT /notes/{id}/tags' => [API_ACCOUNT, MEMBER_EDITS],
        'PUT /notes/{id}/icon' => [API_ACCOUNT, MEMBER_EDITS],
        'PUT /notes/{id}/color' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /notes/{id}/favorite' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /notes/{id}/opened' => [API_ACCOUNT, MEMBER_READS],
        'PUT /notes/{id}/offline' => [API_ACCOUNT, MEMBER_EDITS],
        'PUT /notes/{id}/pinned' => [API_ACCOUNT, MEMBER_EDITS],
        'PUT /notes/{id}/content-width' => [API_ACCOUNT, MEMBER_EDITS],
        'PUT /notes/{id}/title-style' => [API_ACCOUNT, MEMBER_EDITS],
        'PUT /notes/title-style' => [API_ACCOUNT, MEMBER_EDITS],
        'PUT /notes/locked' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /notes/{id}/duplicate' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /notes/{id}/transfer' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /notes/{id}/snapshot' => [API_ACCOUNT, MEMBER_EDITS],
        'GET /notes/{id}/snapshots' => [API_ACCOUNT, MEMBER_READS],
        'GET /notes/{id}/snapshot' => [API_ACCOUNT, MEMBER_READS],
        // The history is what the owner gets a note back from
        'DELETE /notes/{id}/snapshot' => [API_ACCOUNT, MEMBER_NO],
        'POST /notes/{id}/snapshot/restore' => [API_ACCOUNT, MEMBER_EDITS],
        'GET /notes/{id}/reminder' => [API_ACCOUNT, MEMBER_READS],
        'POST /notes/{id}/reminder' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /notes/{id}/task-reminder' => [API_ACCOUNT, MEMBER_EDITS],
        'DELETE /notes/{id}/task-reminder' => [API_ACCOUNT, MEMBER_EDITS],
        'DELETE /notes/{id}/reminder' => [API_ACCOUNT, MEMBER_EDITS],
        'GET /notes/{id}/share' => [API_ACCOUNT, MEMBER_NO],
        'POST /notes/{id}/share' => [API_ACCOUNT, MEMBER_NO],
        'PATCH /notes/{id}/share' => [API_ACCOUNT, MEMBER_NO],
        'DELETE /notes/{id}/share' => [API_ACCOUNT, MEMBER_NO],
        'POST /notes/{id}/folder' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /notes/{id}/remove-folder' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /notes/{id}/archive' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /notes/{id}/kanban-completed' => [API_ACCOUNT, MEMBER_EDITS],
        'GET /notes/{noteId}/attachments' => [API_ACCOUNT, MEMBER_READS],
        'POST /notes/{noteId}/attachments' => [API_ACCOUNT, MEMBER_EDITS],
        'GET /notes/{noteId}/attachments/{attachmentId}' => [API_SHARE_LINK_OR_ACCOUNT, MEMBER_READS],
        'DELETE /notes/{noteId}/attachments/{attachmentId}' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /notes/{noteId}/attachments/{attachmentId}/move' => [API_ACCOUNT, MEMBER_EDITS],

        // folders
        'GET /folders/counts' => [API_ACCOUNT, MEMBER_READS],
        'GET /folders/suggested' => [API_ACCOUNT, MEMBER_READS],
        'POST /folders/move-files' => [API_ACCOUNT, MEMBER_EDITS],
        'PUT /folders/tree-state' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /folders/reorder' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /folders/restore' => [API_ACCOUNT, MEMBER_EDITS],
        'GET /folders' => [API_ACCOUNT, MEMBER_READS],
        'GET /folders/{id}' => [API_ACCOUNT, MEMBER_READS],
        'POST /folders' => [API_ACCOUNT, MEMBER_EDITS],
        'PATCH /folders/{id}' => [API_ACCOUNT, MEMBER_EDITS],
        'DELETE /folders/{id}' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /folders/{id}/move' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /folders/{id}/transfer' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /folders/{id}/duplicate' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /folders/{id}/archive' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /folders/{id}/empty' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /folders/{id}/tags' => [API_ACCOUNT, MEMBER_EDITS],
        'DELETE /folders/{id}/tags' => [API_ACCOUNT, MEMBER_EDITS],
        'PUT /folders/{id}/icon' => [API_ACCOUNT, MEMBER_EDITS],
        'PUT /folders/{id}/color' => [API_ACCOUNT, MEMBER_EDITS],
        'PUT /folders/{id}/pinned' => [API_ACCOUNT, MEMBER_EDITS],
        'PUT /folders/{id}/offline' => [API_ACCOUNT, MEMBER_EDITS],
        'PUT /folders/{id}/favorite' => [API_ACCOUNT, MEMBER_EDITS],
        'GET /folders/{id}/notes' => [API_ACCOUNT, MEMBER_READS],
        'GET /folders/{id}/path' => [API_ACCOUNT, MEMBER_READS],
        'GET /folders/{id}/share' => [API_ACCOUNT, MEMBER_NO],
        'POST /folders/{id}/share' => [API_ACCOUNT, MEMBER_NO],
        'PATCH /folders/{id}/share' => [API_ACCOUNT, MEMBER_NO],
        'DELETE /folders/{id}/share' => [API_ACCOUNT, MEMBER_NO],

        // trash
        'GET /trash' => [API_ACCOUNT, MEMBER_NO],
        'DELETE /trash' => [API_ACCOUNT, MEMBER_NO],
        'DELETE /trash/{id}' => [API_ACCOUNT, MEMBER_NO],

        // tasks
        'GET /tasks' => [API_ACCOUNT, MEMBER_READS],

        // reminders
        'GET /reminders' => [API_ACCOUNT, MEMBER_READS],
        'GET /reminders/count' => [API_ACCOUNT, MEMBER_READS],
        'POST /reminders/dismiss-all' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /reminders/{id}/read' => [API_ACCOUNT, MEMBER_EDITS],
        'POST /reminders/{id}/dismiss' => [API_ACCOUNT, MEMBER_EDITS],

        // mentions
        'GET /mentions' => [API_ACCOUNT, MEMBER_READS],
        'GET /mentions/members' => [API_ACCOUNT, MEMBER_READS],
        'POST /mentions/{ownerId}/{noteId}/handled' => [API_ACCOUNT, MEMBER_READS],
        'DELETE /mentions/{ownerId}/{noteId}/handled' => [API_ACCOUNT, MEMBER_READS],

        // graph
        'GET /graph' => [API_ACCOUNT, MEMBER_READS],

        // changes
        'GET /changes' => [API_ACCOUNT, MEMBER_READS],

        // offline
        'GET /offline/manifest' => [API_ACCOUNT, MEMBER_READS],
        'GET /offline/list' => [API_ACCOUNT, MEMBER_READS],
        'GET /offline/notes' => [API_ACCOUNT, MEMBER_READS],

        // tags
        'GET /tags' => [API_ACCOUNT, MEMBER_READS],
        'PATCH /tags/{tag}' => [API_ACCOUNT, MEMBER_EDITS],
        'DELETE /tags/{tag}' => [API_ACCOUNT, MEMBER_EDITS],

        // convert-html
        'POST /convert-html' => [API_ACCOUNT, MEMBER_EDITS],

        // workspaces
        'GET /workspaces' => [API_ACCOUNT, MEMBER_READS],
        'POST /workspaces' => [API_ACCOUNT, MEMBER_NO],
        'PATCH /workspaces/{name}' => [API_ACCOUNT, MEMBER_NO],
        'DELETE /workspaces/{name}' => [API_ACCOUNT, MEMBER_NO, API_SETTINGS_UNLOCK],
        'GET /workspaces/{name}/shares' => [API_ACCOUNT, MEMBER_NO, API_SETTINGS_UNLOCK],
        'PUT /workspaces/{name}/shares' => [API_ACCOUNT, MEMBER_NO, API_SETTINGS_UNLOCK],
        'DELETE /workspaces/{name}/shares' => [API_ACCOUNT, MEMBER_NO, API_SETTINGS_UNLOCK],

        // settings
        'GET /settings' => [API_ACCOUNT, MEMBER_READS],
        'GET /settings/{key}' => [API_ACCOUNT, MEMBER_READS],
        'PUT /settings/{key}' => [API_ACCOUNT, MEMBER_NO],

        // backups
        'GET /backups' => [API_ACCOUNT, MEMBER_NO, API_SETTINGS_UNLOCK],
        'POST /backups' => [API_ACCOUNT, MEMBER_NO, API_SETTINGS_UNLOCK],
        'POST /backups/upload' => [API_ACCOUNT, MEMBER_NO, API_SETTINGS_UNLOCK],
        'GET /backups/{filename}' => [API_ACCOUNT, MEMBER_NO, API_SETTINGS_UNLOCK],
        'DELETE /backups/{filename}' => [API_ACCOUNT, MEMBER_NO, API_SETTINGS_UNLOCK],
        'POST /backups/{filename}/restore' => [API_ACCOUNT, MEMBER_NO, API_SETTINGS_UNLOCK],

        // git-sync
        'GET /git-sync/status' => [API_ACCOUNT, MEMBER_NO],
        'POST /git-sync/test' => [API_ACCOUNT, MEMBER_NO],
        'POST /git-sync/push' => [API_ACCOUNT, MEMBER_NO],
        'POST /git-sync/pull' => [API_ACCOUNT, MEMBER_NO],
        'GET /git-sync/progress' => [API_ACCOUNT, MEMBER_NO],
        'PUT /git-sync/config' => [API_ACCOUNT, MEMBER_NO, API_SETTINGS_UNLOCK],
        'POST /git-sync/file' => [API_ACCOUNT, MEMBER_NO],

        // github-sync: the old name of git-sync
        'GET /github-sync/status' => [API_ACCOUNT, MEMBER_NO],
        'POST /github-sync/test' => [API_ACCOUNT, MEMBER_NO],
        'POST /github-sync/push' => [API_ACCOUNT, MEMBER_NO],
        'POST /github-sync/pull' => [API_ACCOUNT, MEMBER_NO],

        // users
        'GET /users/profiles' => [API_CALLER, MEMBER_READS],
        'GET /users/me' => [API_CALLER, MEMBER_READS],
        'PATCH /users/me' => [API_CALLER, MEMBER_EDITS],
        'POST /users/me/password' => [API_CALLER, MEMBER_EDITS],
        'GET /users/me/password-status' => [API_CALLER, MEMBER_READS],
        'DELETE /users/me' => [API_CALLER, MEMBER_EDITS],
        'GET /users/me/app-passwords' => [API_CALLER, MEMBER_READS],
        'POST /users/me/app-passwords' => [API_CALLER, MEMBER_EDITS, API_SETTINGS_UNLOCK],
        'DELETE /users/me/app-passwords/{id}' => [API_CALLER, MEMBER_EDITS],
        'GET /users/me/sessions' => [API_CALLER, MEMBER_READS],
        'DELETE /users/me/sessions' => [API_CALLER, MEMBER_EDITS],
        'DELETE /users/me/sessions/{id}' => [API_CALLER, MEMBER_EDITS],
        'POST /users/me/activity' => [API_CALLER, MEMBER_READS],
        'GET /users/me/connected-apps' => [API_CALLER, MEMBER_READS],
        'DELETE /users/me/connected-apps/{id}' => [API_CALLER, MEMBER_EDITS],
        'GET /users/me/push' => [API_CALLER, MEMBER_READS],
        'POST /users/me/push/subscriptions' => [API_CALLER, MEMBER_READS],
        'DELETE /users/me/push/subscriptions' => [API_CALLER, MEMBER_READS],
        'GET /users/me/two-factor' => [API_CALLER, MEMBER_READS],
        'POST /users/me/two-factor/setup' => [API_CALLER, MEMBER_EDITS],
        'POST /users/me/two-factor/enable' => [API_CALLER, MEMBER_EDITS],
        'POST /users/me/two-factor/disable' => [API_CALLER, MEMBER_EDITS],
        'POST /users/me/two-factor/recovery-codes' => [API_CALLER, MEMBER_EDITS],
        'GET /users/lookup/{username}' => [API_ADMIN, MEMBER_NO],

        // shared
        'GET /shared/with-me' => [API_CALLER, MEMBER_NO],
        'GET /shared/with-me/notes/{token}' => [API_CALLER, MEMBER_NO],
        'GET /shared/with-me/folders/{token}' => [API_CALLER, MEMBER_NO],
        'GET /shared/with-me/folders/{token}/notes/{noteId}' => [API_CALLER, MEMBER_NO],
        'GET /shared' => [API_CALLER, MEMBER_NO],

        // system
        'GET /system/version' => [API_CALLER, MEMBER_READS],
        'GET /system/updates' => [API_CALLER, MEMBER_READS],
        'GET /system/whats-new' => [API_CALLER, MEMBER_READS],
        'POST /system/whats-new/seen' => [API_CALLER, MEMBER_READS],
        'POST /system/conversion-notice/seen' => [API_CALLER, MEMBER_EDITS],
        'GET /system/pre-7-backup' => [API_CALLER, MEMBER_READS],
        'GET /system/i18n' => [API_CALLER, MEMBER_READS],

        // admin
        'GET /admin/stats' => [API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK],
        'GET /admin/statistics/token' => [API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK],
        'POST /admin/statistics/token' => [API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK],
        'DELETE /admin/statistics/token' => [API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK],
        'PUT /admin/statistics/public' => [API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK],
        'GET /admin/statistics' => [API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK],
        'GET /admin/users' => [API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK],
        'GET /admin/users/{id}' => [API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK],
        'POST /admin/users' => [API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK],
        'PATCH /admin/users/{id}' => [API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK],
        'POST /admin/repair' => [API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK],
        'GET /admin/orphan-attachments' => [API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK],
        'DELETE /admin/orphan-attachments' => [API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK],
        'GET /admin/pre7-conversion' => [API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK],
        'DELETE /admin/pre7-conversion' => [API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK],
        'DELETE /admin/users/{id}' => [API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK],
        'POST /admin/users/{id}/reset-password' => [API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK],
        'POST /admin/users/{id}/two-factor/reset' => [API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK],
        'GET /admin/users/{id}/password-status' => [API_ADMIN, MEMBER_NO, API_SETTINGS_UNLOCK],

        // public: the controller checks the share link itself
        'PATCH /public/tasks/{id}' => [API_SHARE_LINK, MEMBER_NO],
        'POST /public/tasks' => [API_SHARE_LINK, MEMBER_NO],
        'DELETE /public/tasks/{id}' => [API_SHARE_LINK, MEMBER_NO],
        'PATCH /public/notes/content' => [API_SHARE_LINK, MEMBER_NO],
        'POST /public/notes/lock' => [API_SHARE_LINK, MEMBER_NO],
        'POST /public/notes/lock/heartbeat' => [API_SHARE_LINK, MEMBER_NO],
        'POST /public/notes/lock/release' => [API_SHARE_LINK, MEMBER_NO],
    ];
}

/**
 * The declared route a request is for, or null when there is none.
 *
 * @param string $method HTTP method
 * @param string $path Path of the request URI, without the query string
 * @return array{key:string,params:array<string,string>,who:string,member:string,settings_unlock:bool}|null
 */
function poznoteMatchApiRoute(string $method, string $path): ?array
{
    // From its first character: "/api/v1notes/12" is not one of ours
    if (strpos($path, '/api/v1/') !== 0) {
        return null;
    }
    $path = rtrim(substr($path, strlen('/api/v1')), '/');

    foreach (poznoteApiRoutes() as $key => $access) {
        [$routeMethod, $pattern] = explode(' ', $key, 2);
        if ($routeMethod !== $method) {
            continue;
        }
        // {param} becomes a named group; D: "$" must not accept a final newline
        $regex = '#^' . preg_replace('/\{([a-zA-Z_]+)\}/', '(?P<$1>[^/]+)', $pattern) . '$#D';
        if (preg_match($regex, $path, $matches)) {
            return [
                'key' => $key,
                'params' => array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY),
                'who' => $access[0],
                'member' => $access[1],
                'settings_unlock' => in_array(API_SETTINGS_UNLOCK, $access, true),
            ];
        }
    }
    return null;
}

/**
 * The route the current request was matched to. The router sets it; the
 * checks in auth.php read it, and refuse when nothing was set.
 */
function poznoteCurrentApiRoute(?array $route = null): ?array
{
    static $current = null;
    if ($route !== null) {
        $current = $route;
    }
    return $current;
}
