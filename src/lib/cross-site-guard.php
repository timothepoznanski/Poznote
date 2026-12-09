<?php
/**
 * Cross-site request forgery guard (GHSA-62qj-5jvq-4xfv).
 *
 * A browser attaches the session cookie to any request sent to Poznote by a
 * page of the same site (a sibling subdomain on the same registrable domain),
 * SameSite=Lax only keeps it off requests from other sites. "Open without
 * login" needs no cookie at all, so there even another site's page reaches
 * the account. Without a check, such a page could post a JSON body as
 * text/plain (no preflight) and act as the signed-in person: publish a note
 * at a link it chose, remove a share password, transfer notes, change
 * settings.
 *
 * The rule, applied wherever a browser session authenticates a request
 * (isAuthenticated()):
 * - GET, HEAD and OPTIONS are never refused: they must not change anything.
 * - A request that carries its own credentials (Authorization header: app
 *   password, account password, OIDC or service token) is not concerned.
 *   A browser cannot send one cross-origin together with the cookie, the API
 *   never answers a preflight with Access-Control-Allow-Credentials.
 * - Otherwise the browser says where the request comes from, in
 *   Sec-Fetch-Site (computed by the browser, so a reverse proxy that rewrites
 *   the Host header changes nothing): same-origin and none (address bar,
 *   bookmark, the OS share menu) pass, same-site and cross-site are refused.
 * - A browser too old for Fetch Metadata sends Origin on a POST: it must name
 *   the host the request was sent to (Host, or X-Forwarded-Host behind a
 *   proxy). "null" (a sandboxed frame) is refused.
 * - No signal at all is not a browser (curl, a script): it passes.
 */

/**
 * @param array $server Typically $_SERVER.
 * @param bool $hasHeaderCredentials Whether the request carries its own
 *        credentials in an Authorization header.
 * @return bool True when the request must be refused.
 */
function poznoteIsCrossSiteWriteRefused(array $server, bool $hasHeaderCredentials): bool
{
    $method = strtoupper(trim((string)($server['REQUEST_METHOD'] ?? '')));
    if ($method === '' || in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return false;
    }
    if ($hasHeaderCredentials) {
        return false;
    }

    $site = strtolower(trim((string)($server['HTTP_SEC_FETCH_SITE'] ?? '')));
    if ($site !== '') {
        return !in_array($site, ['same-origin', 'none'], true);
    }

    $origin = trim((string)($server['HTTP_ORIGIN'] ?? ''));
    if ($origin === '') {
        return false;
    }

    $originHost = poznoteNormalizeOriginHost($origin);
    if ($originHost === null) {
        return true;
    }

    $scheme = strtolower((string)parse_url($origin, PHP_URL_SCHEME));
    foreach (['HTTP_HOST', 'HTTP_X_FORWARDED_HOST'] as $header) {
        $value = trim(explode(',', (string)($server[$header] ?? ''))[0]);
        if ($value !== '' && poznoteNormalizeHostHeader($value, $scheme) === $originHost) {
            return false;
        }
    }
    return true;
}

/**
 * "https://Notes.Example.com:443" -> "notes.example.com", the default port of
 * the scheme dropped. Null for "null" or anything that is not http(s).
 */
function poznoteNormalizeOriginHost(string $origin): ?string
{
    $parts = parse_url($origin);
    if (!is_array($parts) || empty($parts['host'])) {
        return null;
    }
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    if ($scheme !== 'http' && $scheme !== 'https') {
        return null;
    }
    $host = strtolower((string)$parts['host']);
    $port = isset($parts['port']) ? (int)$parts['port'] : null;
    if ($port !== null && $port !== ($scheme === 'https' ? 443 : 80)) {
        $host .= ':' . $port;
    }
    return $host;
}

/**
 * A Host header compared the same way: lower case, the default port of the
 * Origin's scheme dropped.
 */
function poznoteNormalizeHostHeader(string $host, string $scheme): string
{
    $host = strtolower($host);
    $default = $scheme === 'https' ? ':443' : ':80';
    if (substr($host, -strlen($default)) === $default) {
        $host = substr($host, 0, -strlen($default));
    }
    return $host;
}

/**
 * Ends a refused request with 403. Logged without the body or any cookie, so
 * an administrator can tell why a call was turned away.
 */
function poznoteRefuseCrossSiteWrite(array $server): void
{
    error_log(sprintf(
        'Poznote: cross-site %s refused on %s (Sec-Fetch-Site: %s, Origin: %s)',
        (string)($server['REQUEST_METHOD'] ?? ''),
        (string)parse_url((string)($server['REQUEST_URI'] ?? ''), PHP_URL_PATH),
        (string)($server['HTTP_SEC_FETCH_SITE'] ?? '-'),
        (string)($server['HTTP_ORIGIN'] ?? '-')
    ));
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo json_encode([
        'success' => false,
        'error' => 'Request refused: it was sent by a page of another site',
        'code' => 'cross_site_request',
    ]);
    exit;
}
