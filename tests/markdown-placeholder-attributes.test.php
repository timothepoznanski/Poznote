<?php
require_once dirname(__DIR__) . '/src/markdown_parser.php';

// GHSA-x48q-93v5-66f2: the parser sets images, links and HTML tags aside as
// placeholders and puts them back at the end. One left inside an attribute
// value of another element came back as a tag whose quotes closed that
// attribute, and the image address became attributes of the outer tag.
// js/markdown-parser.js follows the same rules.

/** The names of every attribute in $html, as a browser reads them. */
function markdownPlaceholderTestAttributeNames(string $html): array {
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>');
    libxml_clear_errors();
    $names = [];
    foreach ((new DOMXPath($doc))->query('//@*') as $attribute) {
        $names[] = strtolower($attribute->nodeName);
    }
    return $names;
}

function assertNoInjectedAttribute(string $html, string $what): void {
    foreach (markdownPlaceholderTestAttributeNames($html) as $name) {
        if (str_starts_with($name, 'on') || $name === 'x' || $name === 'autofocus' || str_contains($name, '/')) {
            fail("$what: attribute \"$name\" injected in $html");
        }
    }
}

$image = '![x](x/onloadstart=alert(1)/autofocus/onfocus=alert(2)//)';

test('an image in an attribute of a <video> stays text', function () use ($image) {
    $html = parseMarkdown('<video src="/x.mp4" class="<' . $image . '" poster="' . $image . '"></video>');
    assertNoInjectedAttribute($html, 'video');
    assertContains('class="&lt;![x](x/onloadstart=alert(1)/autofocus/onfocus=alert(2)//)"', $html);
});

test('an image in an attribute of an <audio> stays text', function () use ($image) {
    assertNoInjectedAttribute(parseMarkdown('<audio src="/x.mp3" class="' . $image . '" controls></audio>'), 'audio');
});

test('an image in a link title stays text', function () use ($image) {
    foreach (['https://example.com', 'index.php?note=3', 'index.php?kanban=3'] as $url) {
        $html = parseMarkdown('[a](' . $url . ' "' . $image . '")');
        assertNoInjectedAttribute($html, $url);
        assertContains('title="![x](x/onloadstart=alert(1)/autofocus/onfocus=alert(2)//)"', $html);
    }
});

test('an image in a link title stays text in a table, a callout, a heading and a task', function () use ($image) {
    $link = '[a](https://e.x "' . $image . '")';
    foreach (["| a |\n|---|\n| $link |", "> [!NOTE]\n> $link", "## $link", "- [ ] $link"] as $source) {
        assertNoInjectedAttribute(parseMarkdown($source), $source);
    }
});

test('an image in the style of a span stays text', function () use ($image) {
    assertNoInjectedAttribute(parseMarkdown('<span style="color: red; ' . $image . '">t</span>'), 'span');
});

test('an image in an attribute of details, summary or u stays text', function () use ($image) {
    assertNoInjectedAttribute(parseMarkdown('<details class="' . $image . '"><summary class="' . $image . '">s</summary>b</details>'), 'details');
    assertNoInjectedAttribute(parseMarkdown('<u class="' . $image . '">t</u>'), 'u');
});

test('a placeholder typed in the note stands for nothing', function () use ($image) {
    assertNoInjectedAttribute(parseMarkdown("<video src=\"/x.mp4\" class=\"\x00PIMG0\x00\"></video> " . $image), 'typed placeholder');
    assertFalse(strpos(parseMarkdown("a \x00PIMG0\x00 b"), "\x00") !== false, 'no NUL left in the output');
});

test('an image inside a link still renders', function () {
    assertContains('<a href="https://x.y" target="_blank" rel="noopener"><img src="/i.png" alt="alt"', parseMarkdown('[![alt](/i.png)](https://x.y)'));
});

test('an image alt keeps its backslash escapes', function () {
    assertContains('alt="a *b*"', parseMarkdown('![a \\*b\\*](/i.png)'));
});
