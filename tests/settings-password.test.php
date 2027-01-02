<?php
/**
 * The settings password typed in a page (GHSA-xcxx-fff2-47r7): asked before
 * "Full access" is granted to an MCP app, and counted per person.
 */

require_once __DIR__ . '/../src/lib/oauth-server.php';
require_once __DIR__ . '/../src/lib/settings-password.php';

test('settings password: only full access asks for it, and only while settings are locked', function () {
    assertSame(true, oauthLevelNeedsSettingsPassword('admin', true), 'full access, locked');
    assertSame(false, oauthLevelNeedsSettingsPassword('admin', false), 'full access, unlocked or no password set');
    assertSame(false, oauthLevelNeedsSettingsPassword('write', true), 'read and edit');
    assertSame(false, oauthLevelNeedsSettingsPassword('read', true), 'read only');
});

test('settings password: what the form sends cannot name full access another way', function () {
    foreach (['Admin', ' admin', ['admin'], null, 'root'] as $sent) {
        $level = oauthNormalizeAccessLevel($sent);
        assertSame(false, $level === 'admin', 'not read as full access: ' . json_encode($sent));
    }
});

test('settings password: wrong answers are counted per signed-in person, apart from logins', function () {
    assertSame(['settings:7'], poznoteSettingsPasswordRateLimitKeys(7), 'one key, no source address');
    assertSame([], array_intersect(poznoteSettingsPasswordRateLimitKeys(7), getLoginRateLimitKeys('7')), 'not the login counter');
});
