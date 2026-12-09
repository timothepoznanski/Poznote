<?php
lib('session');

// GHSA-j8jx-xf8m-hw29: a share restricted to specific users is opened by its
// owner and the listed users, judged on the person signed in. user_id is the
// account whose notes the session has open, which opening a shared workspace
// (or Account access) points at somebody else's account.

test('a shared-workspace member is still themselves, never the owner', function () {
    $session = [
        'authenticated' => true,
        'user_id' => 1,            // owner whose workspace is open
        'login_user_id' => 7,      // the member signed in
        'shared_workspace_scope' => ['owner_user_id' => 1, 'workspace' => 'Team'],
    ];
    assertSame(7, poznoteSignedInUserIdFromSession($session));
});

test('an administrator in another account through Account access is the administrator', function () {
    assertSame(2, poznoteSignedInUserIdFromSession(['authenticated' => true, 'user_id' => 9, 'login_user_id' => 2]));
});

test('the owner in their own account is the owner', function () {
    assertSame(1, poznoteSignedInUserIdFromSession(['authenticated' => true, 'user_id' => 1, 'login_user_id' => 1]));
});

test('nobody is signed in without an authenticated session', function () {
    assertSame(null, poznoteSignedInUserIdFromSession([]));
    assertSame(null, poznoteSignedInUserIdFromSession(['user_id' => 1, 'login_user_id' => 1]), 'leftover ids without the flag');
    assertSame(null, poznoteSignedInUserIdFromSession(['authenticated' => 'yes', 'login_user_id' => 1]), 'only a real true counts');
    assertSame(null, poznoteSignedInUserIdFromSession(['authenticated' => true, 'login_user_id' => 0]));
});

test('a session from before login_user_id falls back on user_id only when no other account can be open', function () {
    assertSame(4, poznoteSignedInUserIdFromSession(['authenticated' => true, 'user_id' => 4]));
    assertSame(null, poznoteSignedInUserIdFromSession([
        'authenticated' => true, 'user_id' => 1, 'shared_workspace_scope' => ['owner_user_id' => 1],
    ]));
});

test('a legacy public-workspace session is nobody', function () {
    assertSame(null, poznoteSignedInUserIdFromSession([
        'authenticated' => true, 'user_id' => 1, 'login_user_id' => 1, 'auth_method' => 'public_workspace',
    ]));
    assertSame(null, poznoteSignedInUserIdFromSession([
        'authenticated' => true, 'user_id' => 1, 'login_user_id' => 1, 'user' => ['id' => 1, '_public_workspace' => true],
    ]));
});
