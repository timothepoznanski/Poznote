<?php
lib('html-sanitize');
require_once dirname(__DIR__) . '/src/public_helpers.php';

// Poznote has shipped three stored-XSS advisories (GHSA-m44h-mv9f-38x3 and the
// two fixed in 6.68.7). These assertions are the regression net for that class.

test('sanitizeHtml drops script tags', function () {
    assertSame('<p>ok</p>', sanitizeHtml('<p>ok</p><script>alert(1)</script>'));
});

test('sanitizeHtml drops inline event handlers', function () {
    assertNotContains('onerror', sanitizeHtml('<img src=x onerror=alert(1)>'));
    assertNotContains('onload', sanitizeHtml('<svg onload=alert(1)></svg>'));
});

test('sanitizeHtml drops javascript: URLs', function () {
    assertNotContains('javascript:', sanitizeHtml('<a href="javascript:alert(1)">x</a>'));
});

test('a control byte does not hide a javascript: URL from the sanitizers', function () {
    // libxml kept the byte during the checks and dropped it on output
    foreach (['sanitizeHtml', 'sanitizePublicNoteHtml'] as $sanitize) {
        for ($i = 0; $i <= 0x7F; $i++) {
            $byte = chr($i);
            if (in_array($byte, ['"', '&', ' '], true) || ctype_alnum($byte)) {
                continue;
            }
            foreach (['java' . $byte . 'script:alert(1)', $byte . 'javascript:alert(1)', 'vb' . $byte . 'script:x'] as $url) {
                $out = $sanitize('<a href="' . $url . '"><b>x</b></a>');
                assertSame(0, preg_match('/href="\s*(?:java|vb)script:/i', $out), $sanitize . ' 0x' . dechex($i) . ' ' . $out);
            }
            assertNotContains('onerror', $sanitize('<img src="x" on' . $byte . 'error="alert(1)">'), $sanitize . ' 0x' . dechex($i));
        }
    }
});

test('dropping control bytes leaves the text of a note alone', function () {
    $html = "<p>caf\u{e9}\tun\ndeux \u{1F600}</p>";
    assertSame($html, poznoteStripControlBytes($html));
    assertSame('a b', poznoteStripControlBytes("a\x0Cb"));
});

test('an embed address a browser reads as another site is refused', function () {
    foreach (['/\\evil.test/x', "/\t/evil.test/x", "/\n/evil.test", "/\x01/evil.test", '\\\\evil.test',
        'https://evil.test\\.youtube.com/x', 'https://evil.test\\@www.youtube.com/x'] as $src) {
        assertFalse(poznoteIframeSrcIsTrusted($src), json_encode($src));
    }
    assertTrue(poznoteIframeSrcIsTrusted('/audio_player.php?src=a%5Cb'));
    assertTrue(poznoteIframeSrcIsTrusted('/audio_player.php?title=a\\b'), 'a backslash in the query is data');
});

test('sanitizeHtml keeps an embed from a trusted domain', function () {
    assertContains('youtube.com/embed/a', sanitizeHtml('<iframe src="https://www.youtube.com/embed/a"></iframe>'));
});

test('sanitizeHtml removes an embed from any other domain', function () {
    assertNotContains('evil.com', sanitizeHtml('<iframe src="https://evil.com/x"></iframe>'));
});

test('a trusted domain is matched on the host, not as a substring', function () {
    assertFalse(poznoteIframeSrcIsTrusted('https://youtube.com.evil.test/x'));
    assertTrue(poznoteIframeSrcIsTrusted('https://www.youtube.com/embed/a'));
});

test('code segments survive a mask and restore round trip', function () {
    $source = "before\n\n```php\n<script>alert(1)</script>\n```\n\nafter `inline <b>` end";
    $segments = [];
    $masked = maskMarkdownCodeSegments($source, $segments);
    assertNotContains('alert(1)', $masked, 'the fence body must be masked out');
    assertSame($source, restoreMarkdownCodeSegments($masked, $segments));
});

test('sanitizeMarkdownContent leaves quoted markup alone', function () {
    $out = sanitizeMarkdownContent("Voici du code :\n\n```html\n<script>alert(1)</script>\n```\n");
    assertContains('<script>alert(1)</script>', $out, 'a code sample is not an XSS payload');
});

// A rich-text note that talked about HTML is converted with its tags escaped
// ("\<form>"), which both parsers show as text: the words must survive
test('sanitizeMarkdownContent keeps backslash-escaped tags as text', function () {
    assertSame('\\<script>alert(1)\\</script> text', sanitizeMarkdownContent('\\<script>alert(1)\\</script> text'));
    assertSame('Use the \\<form> tag then \\</form> closes it', sanitizeMarkdownContent('Use the \\<form> tag then \\</form> closes it'));
    assertSame('\\<img src=x onerror=alert(1)> and <img src=x>', sanitizeMarkdownContent('\\<img src=x onerror=alert(1)> and <img src=x onerror=alert(2)>'));
});

test('sanitizeMarkdownContent still drops a tag after an escaped backslash', function () {
    // "\\" is a backslash, so the < that follows opens a real tag
    assertSame('\\\\after', sanitizeMarkdownContent('\\\\<script>alert(1)</script>after'));
    assertSame('ok', sanitizeMarkdownContent('<script>alert(1)</script>ok'));
});

// A page copied from the web is wrapped in semantic containers. Taking their
// subtree along with them emptied the whole note, which is how content pasted
// from a modern site disappeared on the next save.

test('sanitizeHtml keeps the content of a disallowed container', function () {
    assertSame('<div><p>hello</p></div>', sanitizeHtml('<section><p>hello</p></section>'));
    assertSame('<div><h2>T</h2><p>body</p></div>', sanitizeHtml('<article><h2>T</h2><p>body</p></article>'));
    assertSame('<b>bold</b>', sanitizeHtml('<font color="red"><b>bold</b></font>'));
});

test('sanitizeHtml still drops what a container hides', function () {
    assertSame('<div><p>text</p></div>', sanitizeHtml('<section><script>alert(1)</script><p>text</p></section>'));
    assertSame('<div>visible</div>', sanitizeHtml('<div><style>.a{color:red}</style>visible</div>'));
    assertSame('<div><p>keep</p></div>', sanitizeHtml('<section><iframe src="https://evil.test/x"></iframe><p>keep</p></section>'));
    assertNotContains('onclick', sanitizeHtml('<section onclick="alert(1)"><p>t</p></section>'));
});

test('sanitizeHtml drops the labels inside an svg', function () {
    $out = sanitizeHtml('<p>a</p><svg><title>Icon name</title><path d="M0 0"/></svg>');
    assertNotContains('Icon name', $out, 'an svg label is not note text');
    assertContains('<path d="M0 0">', $out);
});

// #1534: a numbered list pasted from OneNote went back to 1 after each
// picture. The start number was dropped on save, and the editor's CSS counter
// could not have read it anyway, hence the counter-reset kept in step with it.

test('a numbered list keeps its start number', function () {
    $html = sanitizeHtml('<ol start="3"><li>three</li></ol>');
    assertContains('start="3"', $html);
    assertContains('counter-reset: item 2', $html);
});

test('the counter of a list follows its start number, not the other way round', function () {
    assertContains('counter-reset: item 6;', sanitizeHtml('<ol start="7" style="counter-reset: item 41"><li>x</li></ol>'), 'stale counter');
    assertNotContains('counter-reset', sanitizeHtml('<ol style="counter-reset: item 41"><li>x</li></ol>'), 'no start number');
    assertSame('<ol><li>x</li></ol>', sanitizeHtml('<ol start="1"><li>x</li></ol>'), 'a list starting at 1 needs nothing');
});

test('the rest of the style of a list is left as written', function () {
    $html = sanitizeHtml('<ol start="3" style="margin-left: 0.375in; font-weight: bold;"><li>x</li></ol>');
    assertContains('margin-left: 0.375in; font-weight: bold; counter-reset: item 2;', $html);
});

test('a start number that is not an integer is dropped', function () {
    foreach (['abc', '3;color:red', '1e3', '12345678', ''] as $start) {
        $html = sanitizeHtml('<ol start="' . $start . '"><li>x</li></ol>');
        assertNotContains('start=', $html, "start={$start}");
        assertNotContains('counter-reset', $html, "start={$start}");
    }
    assertContains('counter-reset: item -1', sanitizeHtml('<ol start="0"><li>x</li></ol>'), 'zero is a number');
});

test('a toggle stores neither whether it is open nor an editing host of its own', function () {
    $html = sanitizeHtml('<details class="toggle-block" open onclick="x()"><summary class="toggle-header">T</summary><div class="toggle-content" contenteditable="true">x</div></details>');
    // Open or closed is what the reader is doing right now, kept in the
    // browser (js/toggle-block.js): in the note it would move the modified
    // date and reach everyone the note is shared with.
    assertNotContains('open', $html, 'open is runtime state');
    assertNotContains('onclick', $html);
    assertContains('<div class="toggle-content">x</div>', $html, 'the note is the only editing host');
    assertNotContains('contenteditable', $html);
});

// Version 6.146.0 saved the fold chevron of a code block, and the line count
// next to it, into the note at every save. They are the app's controls.
test('sanitizeHtml drops the controls drawn around a code block', function () {
    $html = '<p>before</p>'
        . '<span class="code-block-collapsed-summary">30 lines</span>'
        . '<pre class="code-block" data-language="python"><code>line 1</code></pre>'
        . '<button class="code-block-collapse-btn" style=""><svg width="14" height="14"><path d="m18 15-6-6-6 6"></path></svg></button>'
        . '<button class="code-block-wrap-btn" type="button"></button>'
        . '<p>after</p>';
    $clean = sanitizeHtml($html);
    assertNotContains('code-block-collapse-btn', $clean);
    assertNotContains('code-block-collapsed-summary', $clean);
    assertNotContains('code-block-wrap-btn', $clean);
    assertNotContains('30 lines', $clean);
    assertContains('<p>before</p>', $clean);
    assertContains('line 1', $clean);
    assertContains('<p>after</p>', $clean);
});

test('sanitizeHtml keeps a class that only looks like a code block control', function () {
    assertContains('my-code-block-copy-btn-notes', sanitizeHtml('<span class="my-code-block-copy-btn-notes">kept</span>'));
});

test('sanitizeHtml keeps an attachment card inserted as a card', function () {
    $clean = sanitizeHtml('<p><a class="attachment-card attachment-card-pdf" contenteditable="false" href="/api/v1/notes/4/attachments/abc">r.pdf</a></p>');
    assertContains('class="attachment-card attachment-card-pdf"', $clean);
    assertContains('contenteditable="false"', $clean);
});

test('sanitizeHtml keeps a script tag written as text', function () {
    // A note about HTML: the words are text, the DOM pass already made sure
    // nothing in them is a tag. They were removed, and lost at the 7.0
    // conversion of a restored 6.x backup.
    $out = sanitizeHtml('<p>Copier : &lt;script src="https://cdn.x/chart.js"&gt;&lt;/script&gt; dans le head</p>');
    assertSame('<p>Copier : &lt;script src="https://cdn.x/chart.js"&gt;&lt;/script&gt; dans le head</p>', $out);
    assertNotContains('<script', sanitizeHtml('<p>a</p><script>alert(1)</script><p title="<script>x">b</p>'));
});
