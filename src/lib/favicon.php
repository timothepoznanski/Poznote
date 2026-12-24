<?php
/**
 * Icons of the links of the speed dial (discussion #1881).
 *
 * Guessing "<site>/favicon.ico" misses every site that declares its icon in
 * its page (<link rel="icon" href="/static/icon-32.png">), and gives one icon
 * for a whole host when a page has its own (google.com/maps). So the server
 * reads the page of the link once, keeps the icons it declares, best first,
 * then the site's /favicon.ico, and the browser tries them in that order
 * (js/speed-dial.js). Only the page goes through the server: the icons are
 * loaded by the browser, as before.
 *
 * The page is fetched under the outbound rules of lib/outbound-url.php (an
 * account other than an administrator's reaches public hosts only), and the
 * answer is cached on disk, one small JSON file per address, apart for a
 * restricted and an unrestricted request so that an icon read on the LAN for
 * an administrator is never given to anyone else.
 *
 * The parsing and the address arithmetic are pure (tests/favicon.test.php).
 */

require_once __DIR__ . '/outbound-url.php';

/** A cached answer is used as is for this long, then fetched again. */
const POZNOTE_FAVICON_TTL = 7 * 86400;
/** A page that could not be read is tried again after this. */
const POZNOTE_FAVICON_FAILED_TTL = 86400;
/** What is read of a page: the icons are in its head. */
const POZNOTE_FAVICON_MAX_HTML = 524288;
/** Most candidates kept for one link. */
const POZNOTE_FAVICON_MAX_CANDIDATES = 6;
/** Most links one request may resolve. */
const POZNOTE_FAVICON_MAX_BATCH = 8;

/** The address a link is looked up by: http(s), no fragment. Null for anything else. */
function poznoteFaviconPageUrl(string $url): ?string
{
    $url = trim($url);
    if (!preg_match('#^https?://[^\s/?\#]+#i', $url)) return null;
    $url = preg_replace('/#.*$/s', '', $url) ?? $url;
    return strlen($url) <= 2048 ? $url : null;
}

/** scheme://host[:port] of an address, in lower case. */
function poznoteFaviconOrigin(string $url): ?string
{
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])) return null;
    $scheme = strtolower($parts['scheme']);
    if ($scheme !== 'http' && $scheme !== 'https') return null;
    return $scheme . '://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . (int)$parts['port'] : '');
}

/**
 * $ref read against $base, as a browser does for an href: absolute, scheme
 * relative (//host/x), root relative (/x), relative (x, ../x). Null when the
 * result is not http(s), or $ref is a data: image too big to keep.
 */
function poznoteFaviconResolveUrl(string $base, string $ref): ?string
{
    $ref = trim(html_entity_decode($ref, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($ref === '') return null;
    if (stripos($ref, 'data:image/') === 0) {
        return strlen($ref) <= 16384 ? $ref : null;
    }
    if (preg_match('/[\x00-\x20\x7F]/', $ref)) {
        $ref = str_replace(' ', '%20', $ref);
        if (preg_match('/[\x00-\x1F\x7F]/', $ref)) return null;
    }
    if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $ref)) {
        return poznoteFaviconOrigin($ref) !== null ? $ref : null;
    }
    $origin = poznoteFaviconOrigin($base);
    if ($origin === null) return null;
    if (strpos($ref, '//') === 0) {
        $url = strtolower((string)parse_url($base, PHP_URL_SCHEME)) . ':' . $ref;
        return poznoteFaviconOrigin($url) !== null ? $url : null;
    }

    $query = '';
    if (($q = strcspn($ref, '?#')) < strlen($ref)) {
        $query = preg_replace('/#.*$/s', '', substr($ref, $q)) ?? '';
        $ref = substr($ref, 0, $q);
    }
    if ($ref === '') {
        $path = (string)parse_url($base, PHP_URL_PATH);
        return $origin . ($path !== '' ? $path : '/') . $query;
    }
    if ($ref[0] !== '/') {
        $basePath = (string)parse_url($base, PHP_URL_PATH);
        $dir = $basePath === '' ? '/' : substr($basePath, 0, strrpos($basePath, '/') + 1);
        $ref = ($dir === '' ? '/' : $dir) . $ref;
    }
    // Dot segments
    $out = [];
    foreach (explode('/', $ref) as $i => $segment) {
        if ($segment === '..') {
            if (count($out) > 1) array_pop($out);
        } elseif ($segment !== '.') {
            $out[] = $segment;
        }
    }
    $path = implode('/', $out);
    if ($path === '' || $path[0] !== '/') $path = '/' . $path;
    if (substr($ref, -3) === '/..' || substr($ref, -2) === '/.') $path = rtrim($path, '/') . '/';
    return $origin . $path . $query;
}

/** The attributes of one tag, names in lower case, values unescaped later. */
function poznoteFaviconTagAttributes(string $tag): array
{
    $attributes = [];
    if (preg_match_all('/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/', $tag, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $name = strtolower($m[1]);
            if (!isset($attributes[$name])) {
                $attributes[$name] = $m[2] !== '' ? $m[2] : (($m[3] ?? '') !== '' ? $m[3] : ($m[4] ?? ''));
            }
        }
    }
    return $attributes;
}

/**
 * The icons a page declares, best first, then /favicon.ico of its site.
 * An SVG or "any" size scales to every size; otherwise the largest wins, up to
 * 256px: past it, a bigger file for the same small picture. An icon of no said
 * size counts as just under 48px. An apple-touch-icon is another drawing, a filled square
 * for a phone's home screen, so it only comes before the icons too small for a
 * tile (discussion #1881). A mask-icon is a one-colour shape to be tinted, not
 * an icon to show.
 *
 * The icons a page declares for a dark theme go to $dark, apart: those with
 * media="(prefers-color-scheme: dark)", and GitHub's, which its script puts in
 * place of the dark grey one from the address in data-base-href.
 *
 * @param string $pageUrl The address the page was read at, after redirects
 * @param string[]|null $dark Filled with the icons for a dark theme, best first
 * @return string[]
 */
function poznoteFaviconCandidatesFromHtml(string $html, string $pageUrl, ?array &$dark = null): array
{
    $head = $html;
    if (($end = stripos($head, '</head>')) !== false) $head = substr($head, 0, $end);
    $head = preg_replace('/<!--.*?-->/s', '', $head) ?? $head;
    $head = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $head) ?? $head;

    $base = $pageUrl;
    if (preg_match('/<base\b[^>]*>/i', $head, $baseTag)) {
        $href = poznoteFaviconTagAttributes($baseTag[0])['href'] ?? '';
        $resolved = $href !== '' ? poznoteFaviconResolveUrl($pageUrl, $href) : null;
        if ($resolved !== null && stripos($resolved, 'data:') !== 0) $base = $resolved;
    }

    $found = [];
    $foundDark = [];
    if (preg_match_all('/<link\b[^>]*>/i', $head, $tags)) {
        foreach ($tags[0] as $order => $tag) {
            $attributes = poznoteFaviconTagAttributes($tag);
            $rels = preg_split('/\s+/', strtolower(trim($attributes['rel'] ?? ''))) ?: [];
            $isIcon = in_array('icon', $rels, true);
            $isApple = in_array('apple-touch-icon', $rels, true) || in_array('apple-touch-icon-precomposed', $rels, true);
            if ((!$isIcon && !$isApple) || in_array('mask-icon', $rels, true)) continue;
            $url = poznoteFaviconResolveUrl($base, $attributes['href'] ?? '');
            if ($url === null) continue;

            $type = strtolower(trim($attributes['type'] ?? ''));
            $path = strtolower((string)parse_url($url, PHP_URL_PATH));
            $isSvg = $type === 'image/svg+xml' || substr($path, -4) === '.svg' || stripos($url, 'data:image/svg') === 0;
            $sizes = strtolower(trim($attributes['sizes'] ?? ''));
            $size = 0;
            if (preg_match_all('/(\d+)x(\d+)/', $sizes, $dims)) {
                $size = max(array_map('intval', $dims[1]));
            }
            if ($isSvg || $sizes === 'any') {
                $score = 300;
            } elseif ($size > 0) {
                $score = $size <= 256 ? $size : max(64, 256 - ($size - 256) / 10);
            } else {
                $score = $isApple ? 180 : 47;
            }
            // Between 40 and 46, the largest still first
            if ($isApple && !$isIcon) $score = 40 + min($score, 300) / 50;
            // Ties keep the order of the page
            $icon = ['url' => $url, 'score' => $score, 'order' => $order];
            if (preg_match('/prefers-color-scheme\s*:\s*dark/i', $attributes['media'] ?? '')) {
                $foundDark[] = $icon;
                continue;
            }
            $found[] = $icon;
            if ($isSvg && ($attributes['data-base-href'] ?? '') !== '') {
                $darkUrl = poznoteFaviconResolveUrl($base, $attributes['data-base-href'] . '-dark.svg');
                if ($darkUrl !== null) $foundDark[] = ['url' => $darkUrl] + $icon;
            }
        }
    }
    $bestFirst = static fn($a, $b) => [$b['score'], $a['order']] <=> [$a['score'], $b['order']];
    usort($found, $bestFirst);
    usort($foundDark, $bestFirst);
    $dark = array_slice(array_values(array_unique(array_column($foundDark, 'url'))), 0, 2);

    $candidates = array_column($found, 'url');
    $origin = poznoteFaviconOrigin($pageUrl);
    if ($origin !== null) $candidates[] = $origin . '/favicon.ico';
    return array_slice(array_values(array_unique($candidates)), 0, POZNOTE_FAVICON_MAX_CANDIDATES);
}

/** What the browser tries when nothing could be read: the site's /favicon.ico. */
function poznoteFaviconFallback(string $url): array
{
    $origin = poznoteFaviconOrigin($url);
    return $origin !== null ? [$origin . '/favicon.ico'] : [];
}

/** data/cache/favicons, or the folder a test puts in $GLOBALS['poznoteFaviconCacheDir']. */
function poznoteFaviconCacheFile(string $url, bool $restricted): string
{
    $dir = $GLOBALS['poznoteFaviconCacheDir'] ?? __DIR__ . '/../data/cache/favicons';
    // Raised when the answers already cached are no longer right. v3: the
    // site's own icon before its apple-touch-icon (discussion #1881). v4:
    // redirects whose page has a </head> are followed
    return $dir . '/' . sha1('v4|' . ($restricted ? 'r|' : 'a|') . $url) . '.json';
}

/**
 * Whether a WWW-Authenticate value asks for a scheme the browser answers with
 * its own sign-in prompt. A Bearer challenge opens nothing.
 */
function poznoteFaviconAuthPrompts(string $challenge): bool
{
    return preg_match('/^\s*(basic|digest|ntlm|negotiate)\b/i', $challenge) === 1;
}

/**
 * Whether a page refused over its certificate may be read anyway: only when
 * every address of its host is a local one, where a self-signed certificate is
 * the usual one. Nothing but the addresses of its icons is taken from it.
 * Behind a proxy, where the request ends up is the proxy's affair: no.
 *
 * @param string[] $ips The addresses of the host
 */
function poznoteFaviconAcceptsCertificate(int $curlError, array $ips, bool $proxied): bool
{
    if ($curlError !== CURLE_SSL_CACERT || $proxied || $ips === []) return false;
    foreach ($ips as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false || poznoteOutboundIpIsPublic($ip)) return false;
    }
    return true;
}

/**
 * The addresses of a link's host. For a restricted request, the ones the
 * outbound rules have checked.
 *
 * @return string[]
 */
function poznoteFaviconHostAddresses(string $url, bool $restricted): array
{
    $host = trim((string)parse_url($url, PHP_URL_HOST), '[]');
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) return [$host];
    if (!$restricted) return $host !== '' ? poznoteOutboundResolve($host) : [];
    $check = poznoteOutboundCheckUrl($url, true);
    $pin = explode(':', $check['resolve'][0] ?? '', 3)[2] ?? '';
    return $pin === '' ? [] : array_map(static fn($ip) => trim($ip, '[]'), explode(',', $pin));
}

/** Whether curl goes through a proxy set in the environment. */
function poznoteFaviconUsesProxy(): bool
{
    foreach (['https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY'] as $name) {
        if ((string)getenv($name) !== '') return true;
    }
    return false;
}

/**
 * The cached answer for a link: its icons, and whether it is due to be read
 * again. Null when it was never read.
 *
 * @return array{icons: string[], dark: string[], stale: bool}|null
 */
function poznoteFaviconCached(string $url, bool $restricted): ?array
{
    static $memo = [];
    $key = ($restricted ? 'r|' : 'a|') . $url;
    if (array_key_exists($key, $memo)) return $memo[$key];
    $file = poznoteFaviconCacheFile($url, $restricted);
    $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    if (!is_array($data) || !isset($data['icons'], $data['checked']) || !is_array($data['icons'])) {
        return $memo[$key] = null;
    }
    $icons = array_values(array_filter($data['icons'], 'is_string'));
    $ttl = !empty($data['failed']) ? POZNOTE_FAVICON_FAILED_TTL : POZNOTE_FAVICON_TTL;
    $dark = array_values(array_filter((array)($data['dark'] ?? []), 'is_string'));
    return $memo[$key] = ['icons' => $icons, 'dark' => $dark, 'stale' => (int)$data['checked'] + $ttl < time()];
}

function poznoteFaviconStore(string $url, bool $restricted, array $icons, bool $failed, array $dark = []): void
{
    $file = poznoteFaviconCacheFile($url, $restricted);
    $dir = dirname($file);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return;
    $json = json_encode(['url' => $url, 'icons' => array_values($icons), 'dark' => array_values($dark), 'checked' => time(), 'failed' => $failed], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, (string)$json) !== false) {
        @rename($tmp, $file);
    } else {
        @unlink($tmp);
    }
}

/**
 * The head of the page at $url, following up to four redirects, each one
 * checked against the outbound rules. Reading stops at </head>.
 *
 * @return array{url: string, html: string, auth?: bool}|null
 */
function poznoteFaviconFetchPage(string $url, bool $restricted): ?array
{
    for ($hop = 0; $hop <= 4; $hop++) {
        $ch = curl_init();
        $body = '';
        $challenge = '';
        curl_setopt_array($ch, [
            CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$challenge) {
                if (stripos($line, 'www-authenticate:') === 0) {
                    $challenge = trim(substr($line, 17));
                }
                return strlen($line);
            },
            CURLOPT_URL => $url,
            CURLOPT_HTTPHEADER => [
                'Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.5',
                'Accept-Language: en;q=0.8, *;q=0.5',
            ],
            // Some sites answer an unknown client with an error page
            CURLOPT_USERAGENT => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36 Poznote',
            CURLOPT_ENCODING => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use (&$body) {
                // A redirect's own page is skipped, not cut short: stopped at
                // its </head>, curl no longer tells where it leads
                $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                if ($status >= 300 && $status < 400) return strlen($chunk);
                $body .= $chunk;
                if (strlen($body) >= POZNOTE_FAVICON_MAX_HTML || stripos($body, '</head>') !== false) {
                    return 0;
                }
                return strlen($chunk);
            },
        ]);
        if (poznoteOutboundPrepareCurl($ch, $url, $restricted) !== '') {
            return null;
        }
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_exec($ch);
        if (curl_errno($ch) === CURLE_SSL_CACERT) {
            $ips = poznoteFaviconHostAddresses($url, $restricted);
            if (poznoteFaviconAcceptsCertificate(curl_errno($ch), $ips, poznoteFaviconUsesProxy())) {
                // Again, pinned to the addresses just seen to be local ones
                $host = trim((string)parse_url($url, PHP_URL_HOST), '[]');
                if (filter_var($host, FILTER_VALIDATE_IP) === false) {
                    $pins = array_map(static fn($ip) => strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip, $ips);
                    curl_setopt($ch, CURLOPT_RESOLVE, [$host . ':' . (int)(parse_url($url, PHP_URL_PORT) ?: 443) . ':' . implode(',', $pins)]);
                }
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
                $body = '';
                $challenge = '';
                curl_exec($ch);
            }
        }
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $redirect = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        if ($status === 0) {
            return null;
        }
        if ($redirect !== '' && in_array($status, [301, 302, 303, 307, 308], true)) {
            $url = $redirect;
            continue;
        }
        // Behind a sign-in prompt: any icon of the site would make the
        // browser open that prompt over the speed dial
        if ($status === 401 && poznoteFaviconAuthPrompts($challenge)) {
            return ['url' => $url, 'html' => '', 'auth' => true];
        }
        // An error page still tells the site's icon, most often
        return ['url' => $url, 'html' => $body];
    }
    return null;
}

/**
 * The icons of a link, read now and cached.
 *
 * @param string[]|null $dark Filled with its icons for a dark theme
 * @return string[]
 */
function poznoteFaviconResolve(string $url, bool $restricted, ?callable $fetch = null, ?array &$dark = null): array
{
    $dark = [];
    $page = $fetch ? $fetch($url, $restricted) : poznoteFaviconFetchPage($url, $restricted);
    if ($page === null) {
        $icons = poznoteFaviconFallback($url);
        poznoteFaviconStore($url, $restricted, $icons, true);
        return $icons;
    }
    if (!empty($page['auth'])) {
        // The letter, and nothing asked of the site
        poznoteFaviconStore($url, $restricted, [], false);
        return [];
    }
    $icons = poznoteFaviconCandidatesFromHtml($page['html'], $page['url'], $dark);
    // Redirected to another site (a short link): its own /favicon.ico is
    // a candidate too
    foreach (poznoteFaviconFallback($url) as $fallback) {
        if (!in_array($fallback, $icons, true)) $icons[] = $fallback;
    }
    $icons = array_slice($icons, 0, POZNOTE_FAVICON_MAX_CANDIDATES + 1);
    poznoteFaviconStore($url, $restricted, $icons, false, $dark);
    return $icons;
}
