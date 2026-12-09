<?php
/**
 * A page of another origin cannot act through the browser's session
 * (GHSA-62qj-5jvq-4xfv).
 */

require_once __DIR__ . '/../src/lib/cross-site-guard.php';

function crossSiteTestRequest(array $headers, string $method = 'POST'): array
{
    return array_merge(['REQUEST_METHOD' => $method, 'HTTP_HOST' => 'notes.example.com'], $headers);
}

test('cross-site guard: reads never refused', function () {
    foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
        assertSame(false, poznoteIsCrossSiteWriteRefused(crossSiteTestRequest(['HTTP_SEC_FETCH_SITE' => 'cross-site'], $method), false), $method);
    }
    assertSame(false, poznoteIsCrossSiteWriteRefused([], false), 'no method (CLI, worker)');
});

test('cross-site guard: Fetch Metadata decides for a browser', function () {
    assertSame(false, poznoteIsCrossSiteWriteRefused(crossSiteTestRequest(['HTTP_SEC_FETCH_SITE' => 'same-origin']), false), 'the app itself');
    assertSame(false, poznoteIsCrossSiteWriteRefused(crossSiteTestRequest(['HTTP_SEC_FETCH_SITE' => 'none']), false), 'address bar, OS share menu');
    assertSame(true, poznoteIsCrossSiteWriteRefused(crossSiteTestRequest(['HTTP_SEC_FETCH_SITE' => 'same-site']), false), 'a sibling subdomain');
    assertSame(true, poznoteIsCrossSiteWriteRefused(crossSiteTestRequest(['HTTP_SEC_FETCH_SITE' => 'cross-site']), false), 'another site');
    foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
        assertSame(true, poznoteIsCrossSiteWriteRefused(crossSiteTestRequest(['HTTP_SEC_FETCH_SITE' => 'same-site'], $method), false), $method);
    }
    // Fetch Metadata wins over an Origin that would match
    assertSame(true, poznoteIsCrossSiteWriteRefused(crossSiteTestRequest([
        'HTTP_SEC_FETCH_SITE' => 'same-site',
        'HTTP_ORIGIN' => 'https://notes.example.com',
    ]), false), 'Sec-Fetch-Site first');
});

test('cross-site guard: a request with its own credentials is not concerned', function () {
    assertSame(false, poznoteIsCrossSiteWriteRefused(crossSiteTestRequest(['HTTP_SEC_FETCH_SITE' => 'cross-site']), true), 'web client with an app password');
});

test('cross-site guard: Origin decides for a browser without Fetch Metadata', function () {
    assertSame(false, poznoteIsCrossSiteWriteRefused(crossSiteTestRequest(['HTTP_ORIGIN' => 'https://notes.example.com']), false), 'same host');
    assertSame(false, poznoteIsCrossSiteWriteRefused(crossSiteTestRequest(['HTTP_ORIGIN' => 'https://Notes.Example.com:443']), false), 'case and default port');
    assertSame(false, poznoteIsCrossSiteWriteRefused(['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'notes.example.com:443', 'HTTP_ORIGIN' => 'https://notes.example.com'], false), 'default port in Host');
    assertSame(false, poznoteIsCrossSiteWriteRefused(['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => '192.168.1.5:8040', 'HTTP_ORIGIN' => 'http://192.168.1.5:8040'], false), 'port kept');
    assertSame(false, poznoteIsCrossSiteWriteRefused([
        'REQUEST_METHOD' => 'POST',
        'HTTP_HOST' => 'poznote:80',
        'HTTP_X_FORWARDED_HOST' => 'notes.example.com, proxy.local',
        'HTTP_ORIGIN' => 'https://notes.example.com',
    ], false), 'behind a proxy that rewrites Host');
    assertSame(true, poznoteIsCrossSiteWriteRefused(crossSiteTestRequest(['HTTP_ORIGIN' => 'https://blog.example.com']), false), 'sibling subdomain');
    assertSame(true, poznoteIsCrossSiteWriteRefused(crossSiteTestRequest(['HTTP_ORIGIN' => 'https://notes.example.com:8443']), false), 'other port');
    assertSame(true, poznoteIsCrossSiteWriteRefused(crossSiteTestRequest(['HTTP_ORIGIN' => 'null']), false), 'sandboxed frame');
    assertSame(true, poznoteIsCrossSiteWriteRefused(crossSiteTestRequest(['HTTP_ORIGIN' => 'chrome-extension://abc']), false), 'not http(s)');
});

test('cross-site guard: no browser signal is not a browser', function () {
    assertSame(false, poznoteIsCrossSiteWriteRefused(crossSiteTestRequest([]), false), 'curl, a script');
});
