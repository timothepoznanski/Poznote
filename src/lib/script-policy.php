<?php
/**
 * Which scripts the pages let run: the files of the app, and the inline
 * scripts the app printed itself.
 *
 * A note is text its author wrote, sometimes pasted from anywhere, sometimes
 * written by someone else (a shared workspace, a restored backup, an import).
 * The sanitiser and the Markdown parsers keep scripts out of it; this is what
 * holds when one of them lets something through. The browser then refuses:
 *
 *  - an inline <script> without the nonce of this very response,
 *  - an inline handler (onclick="...", onerror="..."),
 *  - a javascript: link,
 *  - text turned into code (eval, new Function).
 *
 * So the app writes none of the last three (tests/script-policy.test.php), and
 * prints poznoteScriptNonceAttribute() on each of its own inline scripts, by
 * hand. Never add it to a finished page: that would sign the injected ones.
 */

/** The nonce of this response, the same wherever it is asked for. */
function poznoteScriptNonce(): string {
    static $nonce = '';

    if ($nonce === '') {
        $nonce = base64_encode(random_bytes(16));
    }

    return $nonce;
}

/** The nonce as a ready-to-print attribute, leading space included. */
function poznoteScriptNonceAttribute(): string {
    return ' nonce="' . htmlspecialchars(poznoteScriptNonce(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
}

/**
 * The script-src directive, for the pages that send a policy of their own.
 *
 * 'wasm-unsafe-eval' lets Excalidraw compile the WebAssembly module it embeds
 * fonts with. It does not allow eval().
 */
function poznoteScriptSrc(): string {
    return "script-src 'self' 'nonce-" . poznoteScriptNonce() . "' 'wasm-unsafe-eval'";
}

/**
 * The policy of a page that sends none itself. Scripts only: such a page keeps
 * loading its images, frames and styles from where it always did. The PDF
 * previews of the attachments page are <embed> elements, hence object-src.
 */
function poznoteDefaultContentPolicy(): string {
    return poznoteScriptSrc() . "; object-src 'self' data: blob:; base-uri 'self'; worker-src 'self' blob:";
}

/**
 * @param string[] $headers What headers_list() returns
 */
function poznoteResponseNeedsScriptPolicy(array $headers): bool {
    foreach ($headers as $header) {
        [$name, $value] = array_pad(explode(':', $header, 2), 2, '');
        $name = strtolower(trim($name));
        if ($name === 'content-security-policy') {
            return false;
        }
        // No Content-Type at all is PHP's default, text/html
        if ($name === 'content-type' && !preg_match('~^\s*(text/html|application/xhtml\+xml)\b~i', $value)) {
            return false;
        }
    }

    return true;
}

/**
 * Called by PHP as the headers leave, whatever page is running: a new page is
 * covered without having to ask for it.
 */
function poznoteSendDefaultScriptPolicy(): void {
    // A 304 has no page: its headers would be added to the copy the browser keeps
    if (http_response_code() !== 304 && poznoteResponseNeedsScriptPolicy(headers_list())) {
        header('Content-Security-Policy: ' . poznoteDefaultContentPolicy());
    }
}
