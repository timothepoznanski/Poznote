<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/lib/script-policy.php';

/**
 * The files the app wrote: what is vendored is not ours to change, and
 * src/data is the account data of a development instance.
 *
 * @return array<string, string> path under src => content
 */
function scriptPolicySources(string $extension): array
{
    $root = dirname(__DIR__) . '/src';
    $skip = '~^(data|vendor)/|/swagger-ui/|/drawio/|/pdfjs/|/katex/|/mermaid/|/highlight/|-dist/|/qrcode-generator/|\.min\.js$~';
    $filter = new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        static fn(SplFileInfo $file): bool => $file->getPathname() !== $root . '/data'
    );

    $files = [];
    foreach (new RecursiveIteratorIterator($filter) as $file) {
        $path = substr($file->getPathname(), strlen($root) + 1);
        if ($file->getExtension() === $extension && !preg_match($skip, $path)) {
            $files[$path] = (string)file_get_contents($file->getPathname());
        }
    }
    return $files;
}

/**
 * Lines matching a pattern, comments left out.
 *
 * @return string[] "path:line: text"
 */
function scriptPolicyMatches(string $extension, string $pattern): array
{
    $found = [];
    foreach (scriptPolicySources($extension) as $path => $content) {
        foreach (explode("\n", $content) as $index => $line) {
            if (preg_match('~^\s*(//|\*|/\*|#)~', $line) || !preg_match($pattern, $line)) {
                continue;
            }
            $found[] = $path . ':' . ($index + 1) . ': ' . substr(trim($line), 0, 120);
        }
    }
    return $found;
}

test('no page writes an inline handler, the browser would refuse it', function (): void {
    // Bind it from a script instead: addEventListener, or poznoteHandle()
    // (js/element-handlers.js) for markup built as text
    $handler = '~[\s"\'](on(?:click|dblclick|change|input|submit|load|error|key\w+|mouse\w+|pointer\w+|touch\w+|focus|blur|drag\w*|drop|paste|contextmenu|toggle|scroll|wheel))\s*=\s*\\\\?["\'`]~';
    assertSame([], scriptPolicyMatches('php', $handler));
    assertSame([], scriptPolicyMatches('js', $handler));
    assertSame([], scriptPolicyMatches('js', '~setAttribute\(\s*["\']on~'));
});

test('no page links to a javascript: address', function (): void {
    $address = '~(?:href|action|src|formaction)\s*=\s*\\\\?["\']\s*javascript:|location(?:\.href)?\s*=\s*["\']javascript:~i';
    assertSame([], scriptPolicyMatches('php', $address));
    assertSame([], scriptPolicyMatches('js', $address));
});

test('no script turns text into code', function (): void {
    assertSame([], scriptPolicyMatches('js', '~\bnew Function\(|(?<![\w.])eval\(|\bset(?:Timeout|Interval)\(\s*["\'`]~'));
});

test('every inline script carries the nonce', function (): void {
    $missing = [];
    foreach (scriptPolicySources('php') as $path => $content) {
        // Comments may name the tag
        $code = preg_replace('~^\s*(?://|\*|/\*|#).*$~m', '', $content);
        // A PHP block inside the tag may contain a ">"
        preg_match_all('~<script\b((?:<\?php.*?\?>|[^<>])*)>~is', (string)$code, $tags);
        foreach ($tags[1] as $attributes) {
            if (!preg_match('~\bsrc\s*=|type="application/(?:ld\+)?json"|poznoteScriptNonceAttribute\(\)~', $attributes)) {
                $missing[] = $path . ': <script' . $attributes . '>';
            }
        }
    }
    // The sanitiser names the tag to remove it
    assertSame([], array_values(array_filter($missing, static fn(string $line): bool => !str_starts_with($line, 'lib/html-sanitize.php'))));
});

test('no policy lets inline or evaluated scripts run', function (): void {
    foreach (scriptPolicySources('php') as $path => $content) {
        preg_match_all('~script-src([^;"]*)~', $content, $directives);
        foreach ($directives[1] as $sources) {
            assertSame(false, str_contains($sources, "'unsafe-inline'"), $path);
            assertSame(false, str_contains($sources, "'unsafe-eval'"), $path);
        }
    }
});

test('the policy names the nonce the scripts carry', function (): void {
    assertSame(true, strlen(base64_decode(poznoteScriptNonce())) === 16);
    assertSame(' nonce="' . poznoteScriptNonce() . '"', poznoteScriptNonceAttribute());
    assertSame(true, str_contains(poznoteScriptSrc(), "'nonce-" . poznoteScriptNonce() . "'"));
    assertSame(true, str_starts_with(poznoteDefaultContentPolicy(), poznoteScriptSrc() . ';'));
});

test('a page that sends no policy gets the default one', function (): void {
    assertSame(true, poznoteResponseNeedsScriptPolicy([]));
    assertSame(true, poznoteResponseNeedsScriptPolicy(['X-Powered-By: PHP', 'Content-type: text/html; charset=UTF-8']));
    assertSame(true, poznoteResponseNeedsScriptPolicy(['Content-Type: application/xhtml+xml']));
});

test('a file, an API answer or a page with its own policy is left alone', function (): void {
    assertSame(false, poznoteResponseNeedsScriptPolicy(['Content-Type: application/json']));
    assertSame(false, poznoteResponseNeedsScriptPolicy(['Content-Type: application/pdf']));
    assertSame(false, poznoteResponseNeedsScriptPolicy(['Content-Type: text/html', "content-security-policy: default-src 'none'"]));
});

test('the default policy is registered where every page passes', function (): void {
    assertSame(true, str_contains(
        (string)file_get_contents(__DIR__ . '/../src/config.php'),
        "header_register_callback('poznoteSendDefaultScriptPolicy')"
    ));
});
