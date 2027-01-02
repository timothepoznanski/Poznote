<?php
/**
 * A call carried by the session cookie alone (GHSA-wgwc-mvq9-rmfh): refused
 * from another origin when it changes something, and behind the settings
 * password where the matching page is.
 */

require_once __DIR__ . '/../src/lib/api-step-up.php';
require_once __DIR__ . '/../src/lib/api-routes.php';

test('api step-up: Fetch Metadata decides the origin when the browser sends it', function () {
    assertSame(false, poznoteIsCrossSiteRequest(['HTTP_SEC_FETCH_SITE' => 'same-origin']), 'the app itself');
    assertSame(false, poznoteIsCrossSiteRequest(['HTTP_SEC_FETCH_SITE' => 'none']), 'a navigation the user started');
    assertSame(true, poznoteIsCrossSiteRequest(['HTTP_SEC_FETCH_SITE' => 'same-site']), 'a sibling subdomain');
    assertSame(true, poznoteIsCrossSiteRequest(['HTTP_SEC_FETCH_SITE' => 'cross-site']), 'another site');
    assertSame(true, poznoteIsCrossSiteRequest([
        'HTTP_SEC_FETCH_SITE' => 'same-site',
        'HTTP_ORIGIN' => 'https://notes.example.com',
        'HTTP_HOST' => 'notes.example.com',
    ]), 'Fetch Metadata wins over a matching Origin');
});

test('api step-up: without Fetch Metadata the Origin is compared to the host', function () {
    assertSame(false, poznoteIsCrossSiteRequest([]), 'no browser header at all: a script');
    assertSame(false, poznoteIsCrossSiteRequest(['HTTP_ORIGIN' => 'https://notes.example.com', 'HTTP_HOST' => 'notes.example.com']), 'same host');
    assertSame(false, poznoteIsCrossSiteRequest(['HTTP_ORIGIN' => 'http://localhost:8042', 'HTTP_HOST' => 'localhost:8042']), 'same host and port');
    assertSame(false, poznoteIsCrossSiteRequest(['HTTP_ORIGIN' => 'https://Notes.Example.com', 'HTTP_HOST' => 'notes.example.com']), 'case ignored');
    assertSame(false, poznoteIsCrossSiteRequest([
        'HTTP_ORIGIN' => 'https://notes.example.com',
        'HTTP_HOST' => 'poznote:80',
        'HTTP_X_FORWARDED_HOST' => 'notes.example.com, proxy.internal',
    ]), 'the host a proxy forwarded');
    assertSame(true, poznoteIsCrossSiteRequest(['HTTP_ORIGIN' => 'https://evil.example.com', 'HTTP_HOST' => 'notes.example.com']), 'a sibling subdomain');
    assertSame(true, poznoteIsCrossSiteRequest(['HTTP_ORIGIN' => 'http://localhost:9999', 'HTTP_HOST' => 'localhost:8042']), 'another port');
    assertSame(true, poznoteIsCrossSiteRequest(['HTTP_ORIGIN' => 'null', 'HTTP_HOST' => 'notes.example.com']), 'an opaque origin');
});

test('api step-up: the settings password is asked only of a locked session', function () {
    assertSame(true, poznoteSettingsUnlockMissing('secret', true, false), 'session, locked');
    assertSame(false, poznoteSettingsUnlockMissing('secret', true, true), 'session, unlocked');
    assertSame(false, poznoteSettingsUnlockMissing('secret', false, false), 'own credential (script, app, MCP)');
    assertSame(false, poznoteSettingsUnlockMissing('', true, false), 'no settings password configured');
});

test('api step-up: the routes behind a settings page', function () {
    foreach ([
        ['GET', '/api/v1/backups'],
        ['POST', '/api/v1/backups'],
        ['POST', '/api/v1/backups/upload'],
        ['GET', '/api/v1/backups/poznote_backup_x.zip'],
        ['DELETE', '/api/v1/backups/poznote_backup_x.zip'],
        ['POST', '/api/v1/backups/poznote_backup_x.zip/restore'],
        ['GET', '/api/v1/admin/users'],
        ['POST', '/api/v1/admin/users/3/reset-password'],
        ['DELETE', '/api/v1/workspaces/Team/shares'],
        ['GET', '/api/v1/workspaces/Team/shares'],
        ['PUT', '/api/v1/workspaces/Team/shares'],
        ['DELETE', '/api/v1/workspaces/Team'],
        ['PUT', '/api/v1/git-sync/config'],
        ['POST', '/api/v1/users/me/app-passwords'],
        ['GET', '/api/v1/backups/'],
    ] as [$method, $path]) {
        assertSame(true, (poznoteMatchApiRoute($method, $path)['settings_unlock'] ?? false), "$method $path");
    }
    foreach ([
        ['GET', '/api/v1/workspaces'],
        ['POST', '/api/v1/workspaces'],
        ['PATCH', '/api/v1/workspaces/Team'],
        ['GET', '/api/v1/notes'],
        ['DELETE', '/api/v1/notes/12'],
        ['GET', '/api/v1/git-sync/status'],
        ['POST', '/api/v1/git-sync/file'],
        ['GET', '/api/v1/users/me/app-passwords'],
        ['DELETE', '/api/v1/users/me/app-passwords/4'],
        ['PUT', '/api/v1/settings/note_list_sort'],
        ['GET', '/api/v1/administrators'],
        ['GET', '/api/v1/backupsx'],
    ] as [$method, $path]) {
        assertSame(false, (poznoteMatchApiRoute($method, $path)['settings_unlock'] ?? false), "$method $path");
    }
});

test('api step-up: the checks that trust a credential stay in the router that verifies it', function () {
    // Outside it, a made-up Authorization header would skip them
    $guarded = [];
    foreach (glob(__DIR__ . '/../src/public/{,*/}*.php', GLOB_BRACE) ?: [] as $file) {
        $code = (string)file_get_contents($file);
        foreach (['poznoteRequireSettingsUnlockForSession', 'poznoteSessionSettingsLocked', 'poznoteRejectCrossSiteSessionWrite'] as $check) {
            assertSame(false, strpos($code, $check . '(') !== false, basename($file) . ' calls ' . $check . '()');
        }
        if (strpos($code, 'poznoteGuardSessionEndpoint(') !== false) {
            $guarded[] = basename($file);
        }
    }
    sort($guarded);
    assertSame(['api_local_backup.php', 'api_s3_backup.php', 'api_s3_storage.php'], $guarded, 'the session endpoints behind a settings page');
});
