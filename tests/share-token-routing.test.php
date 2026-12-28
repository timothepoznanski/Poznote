<?php
lib('share-token-routing');

// On the routes accepted here a share token opens its owner's database,
// whoever is signed in. Only the routes that validate the token may be
// accepted: on any other, one shared note would open the whole account.

test('the public API and an attachment download follow the share token', function () {
    foreach ([
        ['PATCH', '/api/v1/public/notes/content?token=abc'],
        ['POST', '/api/v1/public/tasks?token=abc'],
        ['DELETE', '/api/v1/public/tasks/3?folder_token=abc&note_id=2'],
        ['GET', '/api/v1/notes/12/attachments/65f0c1?token=abc'],
        ['GET', '/api/v1/notes/12/attachments/65f0c1/?folder_token=abc'],
    ] as [$method, $uri]) {
        assertTrue(poznoteIsShareTokenApiRoute($method, $uri), "$method $uri");
    }
});

test('a public path in the query string changes nothing', function () {
    foreach ([
        '/api/v1/notes?token=abc&x=/api/v1/public/',
        '/api/v1/notes/12?token=abc&x=/api/v1/public/',
        '/api/v1/notes/12?token=abc&x=/api/v1/notes/12/attachments/65f0c1',
        '/index.php?token=abc&x=/api/v1/public/',
    ] as $uri) {
        assertFalse(poznoteIsShareTokenApiRoute('GET', $uri), $uri);
    }
});

test('a public path further down the path changes nothing', function () {
    assertFalse(poznoteIsShareTokenApiRoute('GET', '/index.php/api/v1/public/x?token=abc'));
    assertFalse(poznoteIsShareTokenApiRoute('GET', '/index.php/api/v1/notes/12/attachments/65f0c1?token=abc'));
});

test('the other attachment routes stay on the caller\'s account', function () {
    foreach ([
        ['GET', '/api/v1/notes/12/attachments?token=abc'],
        ['GET', '/api/v1/notes/12/attachments/?token=abc'],
        ['GET', '/api/v1/notes/12/attachments//?token=abc'],
        ['POST', '/api/v1/notes/12/attachments/?token=abc'],
        ['DELETE', '/api/v1/notes/12/attachments/65f0c1?token=abc'],
        ['POST', '/api/v1/notes/12/attachments/65f0c1/move?token=abc'],
    ] as [$method, $uri]) {
        assertFalse(poznoteIsShareTokenApiRoute($method, $uri), "$method $uri");
    }
});
