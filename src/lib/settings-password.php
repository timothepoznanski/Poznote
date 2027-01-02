<?php
/**
 * The settings password (POZNOTE_SETTINGS_PASSWORD) typed in a page: on
 * settings.php, and on the OAuth consent page before "Full access" is
 * granted (GHSA-xcxx-fff2-47r7).
 *
 * Both unlock the same thing, Settings for this browser session, and both
 * count wrong answers together, so one page is not a way to keep guessing
 * once the other slows down.
 */

require_once __DIR__ . '/login-throttle.php';

const POZNOTE_SETTINGS_PASSWORD_OK = 'ok';
const POZNOTE_SETTINGS_PASSWORD_WRONG = 'wrong';
const POZNOTE_SETTINGS_PASSWORD_BLOCKED = 'blocked';

/**
 * Whether a settings password is configured and this browser session has not
 * given it yet.
 *
 * For pages that only know the session. poznoteSessionSettingsLocked()
 * (lib/api-step-up.php) also lets through a request bringing its own
 * credential, which is right only where that credential is then checked: on a
 * page, any made-up Authorization header would skip the password.
 */
function poznoteSettingsPasswordMissing(): bool {
    return defined('SETTINGS_PASSWORD') && (string)SETTINGS_PASSWORD !== ''
        && empty($_SESSION['settings_password_authenticated']);
}

/**
 * Rate limit key of the settings password: the signed-in person, whatever
 * account they have open. Not the source address, which behind a reverse
 * proxy is the same for everyone: one person guessing would lock the others
 * out of Settings.
 */
function poznoteSettingsPasswordRateLimitKeys(int $loginUserId): array {
    return ['settings:' . $loginUserId];
}

/**
 * Checks a submitted settings password and unlocks Settings for this session
 * when it is right. Slowed down after a few wrong answers, like a login, and
 * refused without being checked (POZNOTE_SETTINGS_PASSWORD_BLOCKED) after many.
 *
 * @param mixed $submitted What the form sent
 */
function poznoteTrySettingsPassword($submitted, int $loginUserId): string {
    $keys = poznoteSettingsPasswordRateLimitKeys($loginUserId);
    if (poznoteThrottleAttempt($keys, 'Settings password')) {
        return POZNOTE_SETTINGS_PASSWORD_BLOCKED;
    }

    $expected = defined('SETTINGS_PASSWORD') ? (string)SETTINGS_PASSWORD : '';
    if ($expected === '' || !is_string($submitted) || !hash_equals($expected, $submitted)) {
        poznoteRecordFailedAttempt($keys);
        return POZNOTE_SETTINGS_PASSWORD_WRONG;
    }

    poznoteClearAttempts($keys);
    $_SESSION['settings_password_authenticated'] = true;
    return POZNOTE_SETTINGS_PASSWORD_OK;
}
