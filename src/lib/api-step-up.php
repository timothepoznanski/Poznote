<?php
/**
 * What a request authenticated by the session cookie alone must also show
 * (GHSA-wgwc-mvq9-rmfh).
 *
 * The REST API takes the web app's session cookie, which is how the app's own
 * pages call it. Two checks the pages had and the API did not:
 *
 * - Same origin. A browser attaches the cookie to a form a sibling subdomain
 *   submits (SameSite=Lax only stops other sites), and nothing in the API
 *   asked who sent it. A state-changing call carried by the cookie alone is
 *   refused when the browser says it comes from another origin.
 * - The settings password. POZNOTE_SETTINGS_PASSWORD guards the Settings
 *   pages and the operations behind them (backups and restores, the admin
 *   tools, deleting or sharing a workspace, Git Sync credentials, instance
 *   settings, minting an app password). Those same operations through the
 *   API asked only for the session. They now ask for the settings unlock
 *   too, the one the pages ask for.
 *
 * Neither applies to a request that brings its own credential (Basic, app
 * password, OIDC bearer, the MCP service token): a script or an app is not a
 * browser riding a cookie, and has no Settings page to unlock.
 */

/**
 * True when the request is authenticated by the session cookie and carries
 * no credential of its own.
 */
function poznoteApiRequestIsSessionOnly(): bool
{
    if (function_exists('hasApiAuthCredentials') && hasApiAuthCredentials()) {
        return false;
    }
    return function_exists('isAuthenticated') && isAuthenticated();
}

/**
 * Whether the browser says a request comes from another origin.
 *
 * Fetch Metadata decides when the browser sends it: only "same-origin" (and
 * "none", a navigation the user started) pass. A browser too old for it is
 * judged on its Origin header against the host it reached. A request with
 * neither header is not from a browser page and passes: a client sending a
 * stolen cookie by hand is not something an origin check can stop.
 *
 * @param array $server Typically $_SERVER.
 */
function poznoteIsCrossSiteRequest(array $server): bool
{
    $site = strtolower(trim((string)($server['HTTP_SEC_FETCH_SITE'] ?? '')));
    if ($site !== '') {
        return !in_array($site, ['same-origin', 'none'], true);
    }

    $origin = trim((string)($server['HTTP_ORIGIN'] ?? ''));
    if ($origin === '') {
        return false;
    }
    if (strtolower($origin) === 'null') {
        return true;
    }
    $parts = parse_url($origin);
    if (!is_array($parts) || empty($parts['host'])) {
        return true;
    }
    $originHost = strtolower((string)$parts['host']) . (isset($parts['port']) ? ':' . (int)$parts['port'] : '');

    $hosts = [];
    foreach (['HTTP_HOST', 'HTTP_X_FORWARDED_HOST'] as $header) {
        $value = trim((string)($server[$header] ?? ''));
        if ($value === '') {
            continue;
        }
        // A proxy chain lists several hosts; the first is the one the browser asked for.
        $hosts[] = strtolower(trim(explode(',', $value)[0]));
    }
    return !in_array($originHost, $hosts, true);
}

/**
 * Whether the settings password still has to be shown for this request.
 */
function poznoteSettingsUnlockMissing(string $settingsPassword, bool $sessionOnly, bool $unlocked): bool
{
    return $settingsPassword !== '' && $sessionOnly && !$unlocked;
}

/**
 * The API routes behind a page that asks for the settings password.
 *
 * @param string $method HTTP method.
 * @param string $path   Request path, with or without its /api/v1 prefix.
 */
function poznoteApiRouteNeedsSettingsUnlock(string $method, string $path): bool
{
    $method = strtoupper($method);
    $path = rtrim((string)preg_replace('#^.*?/api/v1(?=/|$)#', '', $path), '/');

    // Backups: list, create, download, delete, upload, restore
    // (Backup / Export and Restore / Import pages).
    if ($path === '/backups' || strncmp($path, '/backups/', 9) === 0) {
        return true;
    }
    // Admin tools (Settings > Admin Tools and the admin/ pages).
    if ($path === '/admin' || strncmp($path, '/admin/', 7) === 0) {
        return true;
    }
    // Who a workspace is shared with, and deleting a workspace for good
    // (Settings > Workspaces).
    if (preg_match('#^/workspaces/[^/]+/shares$#', $path)) {
        return true;
    }
    if ($method === 'DELETE' && preg_match('#^/workspaces/[^/]+$#', $path)) {
        return true;
    }
    // Git Sync credentials (the Git Sync page).
    if ($method === 'PUT' && $path === '/git-sync/config') {
        return true;
    }
    // A new app password is a credential of its own that outlives the
    // session (Settings > My Account).
    if ($method === 'POST' && $path === '/users/me/app-passwords') {
        return true;
    }
    return false;
}

/** True when this request is carried by the session and settings are still locked. */
function poznoteSessionSettingsLocked(): bool
{
    $password = defined('SETTINGS_PASSWORD') ? (string)SETTINGS_PASSWORD : '';
    if ($password === '') {
        return false;
    }
    return poznoteSettingsUnlockMissing(
        $password,
        poznoteApiRequestIsSessionOnly(),
        !empty($_SESSION['settings_password_authenticated'])
    );
}

/** Answers 403 and stops when settings are locked for this session request. */
function poznoteRequireSettingsUnlockForSession(): void
{
    if (!poznoteSessionSettingsLocked()) {
        return;
    }
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode([
        'success' => false,
        'error' => 'Settings authentication required',
        'code' => 'settings_locked',
    ]);
    exit;
}

/**
 * Answers 403 and stops when a state-changing request carried by the session
 * cookie comes from another origin.
 */
function poznoteRejectCrossSiteSessionWrite(): void
{
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }
    if (!poznoteIsCrossSiteRequest($_SERVER) || !poznoteApiRequestIsSessionOnly()) {
        return;
    }
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode([
        'success' => false,
        'error' => 'Cross-site request refused',
        'code' => 'cross_site_request',
    ]);
    exit;
}
