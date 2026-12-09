<?php
/**
 * Share passwords (GHSA-xjrf-pv7g-w46j): a new or changed password has a
 * minimum length, an unchanged one is kept whatever its length, and unlock
 * attempts are counted per password being guessed, not per address.
 */

require_once __DIR__ . '/../src/share_passwords.php';
require_once __DIR__ . '/../src/lib/login-throttle.php';

test('share password: an empty password (no protection) is accepted', function () {
    assertSame(true, poznoteSharePasswordAccepted(''), 'removing the password');
});

test('share password: a new password needs the minimum length', function () {
    assertSame(false, poznoteSharePasswordAccepted('1234'), 'a 4-digit PIN');
    assertSame(false, poznoteSharePasswordAccepted('1234567'), 'one character short');
    assertSame(true, poznoteSharePasswordAccepted('12345678'), 'exactly the minimum');
    assertSame(false, poznoteSharePasswordAccepted('éàüöçñ€'), 'seven characters, more bytes');
    assertSame(true, poznoteSharePasswordAccepted('éàüöçñ€ß'), 'eight characters counted as characters');
});

test('share password: a short password already stored for the share is kept', function () {
    $stored = password_hash('1234', PASSWORD_DEFAULT);
    assertSame(true, poznoteSharePasswordAccepted('1234', [$stored]), 'sent back unchanged by the dialog');
    assertSame(false, poznoteSharePasswordAccepted('4321', [$stored]), 'another short password');
    assertSame(false, poznoteSharePasswordAccepted('1234', [null, '']), 'no stored hash');
});

test('share unlock: one counter per guessed password, plus the source address', function () {
    $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
    $hash = password_hash('a-long-password', PASSWORD_DEFAULT);
    $keys = poznoteShareUnlockRateLimitKeys([$hash, $hash, '']);
    assertSame(['share:' . hash('sha256', $hash), 'share-ip:203.0.113.7'], $keys, 'deduplicated, empty hash skipped');
    assertSame(false, in_array('ip:203.0.113.7', $keys, true), 'login and share counters stay apart');
    unset($_SERVER['REMOTE_ADDR']);
    assertSame(['share:' . hash('sha256', $hash)], poznoteShareUnlockRateLimitKeys([$hash]), 'no address, no address key');
});

test('login throttle: delay grows after the free attempts and is capped', function () {
    assertSame(0, computeLoginDelaySeconds(2));
    assertSame(1, computeLoginDelaySeconds(3));
    assertSame(8, computeLoginDelaySeconds(6));
    assertSame(10, computeLoginDelaySeconds(40));
});
