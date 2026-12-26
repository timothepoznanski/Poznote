<?php
/**
 * Simple markdown to HTML parser for Poznote
 * Extracted from public_note.php for reusability
 */

/**
 * Helper function: Sanitize HTML tag attributes
 * Only keeps safe attributes and escapes their values
 * 
 * @param string $attrs Raw attributes string
 * @param array $allowedAttrs List of allowed attribute names
 * @param array $booleanAttrs List of boolean attribute names (e.g., 'controls', 'muted')
 * @return string Safe attributes string ready for HTML
 */
function sanitizeAttributes($attrs, $allowedAttrs, $booleanAttrs = []) {
    $safeAttrs = [];
    
    // Extract and sanitize individual attributes
    preg_match_all('/([\w-]+)\s*=\s*["\']([^"\']*)["\']/', $attrs, $attrMatches, PREG_SET_ORDER);
    foreach ($attrMatches as $attr) {
        $attrName = strtolower($attr[1]);
        $attrValue = $attr[2];
        
        // Only allow safe attributes
        if (in_array($attrName, $allowedAttrs)) {
            $safeAttrs[] = $attrName . '="' . htmlspecialchars($attrValue, ENT_QUOTES, 'UTF-8') . '"';
        }
    }
    
    // Handle boolean attributes (e.g., controls, muted, allowfullscreen)
    foreach ($booleanAttrs as $boolAttr) {
        if (stripos($attrs, $boolAttr) !== false && !in_array($boolAttr, array_map(function($a) { return explode('=', $a)[0]; }, $safeAttrs))) {
            $safeAttrs[] = $boolAttr;
        }
    }
    
    return implode(' ', $safeAttrs);
}

/**
 * A <video> or <audio> tag written in Markdown is kept only when its source is
 * an http(s) address or a path (/, ./, ../), the rule of js/markdown-parser.js:
 * the preview and a public share must agree on what a note shows.
 */
function markdownMediaSourceAllowed($attrs) {
    if (preg_match('/\bsrc\s*=\s*["\']([^"\']+)["\']/i', $attrs, $m) !== 1) {
        return false;
    }
    $src = $m[1];
    return preg_match('#^https?://#i', $src) === 1
        || strpos($src, '/') === 0
        || strpos($src, './') === 0
        || strpos($src, '../') === 0;
}

/**
 * Attributes kept on raw <details>/<summary>/<u> tags written in Markdown.
 * Only `class` (safe token characters) and, for <details>, the boolean `open`
 * survive: everything else (inline event handlers, style, id, ...) is dropped
 * before the tag is re-emitted into the rendered HTML.
 */
function sanitizeMarkdownPassthroughTagAttrs($tag, $attrs) {
    $safe = '';
    if (preg_match('/(?:^|\s)class\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))/i', $attrs, $m)) {
        $class = trim(preg_replace('/[^\w\s-]/', '', ($m[1] ?? '') !== '' ? $m[1] : ((($m[2] ?? '') !== '') ? $m[2] : ($m[3] ?? ''))));
        if ($class !== '') {
            $safe .= ' class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '"';
        }
    }
    if ($tag === 'details' && preg_match('/(?:^|\s)open(?=\s|=|\/|$)/i', $attrs)) {
        $safe .= ' open';
    }
    return $safe;
}

/**
 * A <details> written by hand (pasted from GitHub, Obsidian...) is drawn as
 * the toggle the slash menu writes (#1894): it takes the classes that
 * css/components/toggle-block.css and js/toggle-block.js read, and one with no
 * <summary> gets the title a browser would show, "Details". Only the rendered
 * HTML changes, never the note. Same rules as _mdToggleClassed() in
 * js/markdown-parser.js.
 */
function markdownToggleClassed($tagHtml, $wanted, $skip) {
    if (!preg_match('/^<(\w+)(?: class="([^"]*)")?/', $tagHtml, $m)) {
        return $tagHtml;
    }
    $classes = isset($m[2]) && $m[2] !== '' ? preg_split('/\s+/', $m[2]) : [];
    if (in_array($wanted, $classes, true) || in_array($skip, $classes, true)) {
        return $tagHtml;
    }
    $classes[] = $wanted;
    return '<' . $m[1] . ' class="' . trim(implode(' ', $classes)) . '"' . substr($tagHtml, strlen($m[0]));
}

function markdownToggleDefaultSummary() {
    $label = function_exists('t') ? t('editor.toggle_details', [], 'Details') : 'Details';
    return '<summary class="toggle-header">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</summary>';
}

/**
 * Parse markdown content and convert it to HTML
 * 
 * @param string $text Markdown content
 * @return string HTML content
 */
function markdownUsesPlainCodeBlockLanguage($language) {
    $normalizedLanguage = is_string($language) ? strtolower(trim($language)) : '';
    return $normalizedLanguage === 'normal' || $normalizedLanguage === 'code';
}

function markdownUsesSyntaxHighlightLanguage($language) {
    $normalizedLanguage = is_string($language) ? strtolower(trim($language)) : '';
    if ($normalizedLanguage === '') {
        return false;
    }

    $highlightLanguages = [
        'bash' => true, 'sh' => true, 'c' => true, 'cpp' => true, 'c++' => true, 'csharp' => true, 'cs' => true, 'c#' => true,
        'css' => true, 'diff' => true, 'patch' => true, 'go' => true, 'graphql' => true, 'gql' => true, 'ini' => true,
        'java' => true, 'javascript' => true, 'js' => true, 'jsx' => true, 'mjs' => true, 'cjs' => true, 'json' => true,
        'kotlin' => true, 'less' => true, 'lua' => true, 'makefile' => true, 'markdown' => true, 'md' => true,
        'objectivec' => true, 'objc' => true, 'perl' => true, 'php' => true, 'php-template' => true,
        'plaintext' => true, 'text' => true, 'txt' => true, 'python' => true, 'py' => true, 'gyp' => true, 'ipython' => true,
        'python-repl' => true, 'pycon' => true, 'r' => true, 'ruby' => true, 'rb' => true, 'rust' => true, 'rs' => true,
        'scss' => true, 'shell' => true, 'console' => true, 'shellsession' => true, 'sql' => true, 'swift' => true,
        'typescript' => true, 'ts' => true, 'tsx' => true, 'mts' => true, 'cts' => true, 'vbnet' => true, 'wasm' => true,
        'xml' => true, 'html' => true, 'xhtml' => true, 'svg' => true, 'yaml' => true, 'yml' => true,
        'toml' => true, 'terraform' => true, 'hcl' => true, 'tf' => true, 'tfvars' => true, 'hcl2' => true,
    ];

    return isset($highlightLanguages[$normalizedLanguage]);
}

function markdownUsesPlainFormattingCodeBlockLanguage($language) {
    $normalizedLanguage = is_string($language) ? strtolower(trim($language)) : '';
    return markdownUsesPlainCodeBlockLanguage($normalizedLanguage) || !markdownUsesSyntaxHighlightLanguage($normalizedLanguage);
}

function markdownGetPlainCodeBlockDisplayLanguage($language) {
    if (markdownUsesPlainCodeBlockLanguage($language)) {
        return 'CODE';
    }

    return trim((string)$language) ?: 'CODE';
}

function applyMarkdownPlainCodeInlineStyles($html) {
    $html = preg_replace('/\*\*\*(?=\S)(.*?\S)\*\*\*/s', '<strong><em>$1</em></strong>', $html);
    $html = preg_replace('/\*\*(?=\S)(.*?\S)\*\*/s', '<strong>$1</strong>', $html);
    $html = preg_replace('/(?<!\*)\*(?!\*)(?=\S)(.*?\S)(?<!\*)\*(?!\*)/s', '<em>$1</em>', $html);
    $html = preg_replace('/~~(?=\S)(.*?\S)~~/s', '<del>$1</del>', $html);
    $html = preg_replace('/==(?=\S)(.*?\S)==/s', '<mark>$1</mark>', $html);
    $html = preg_replace('/&lt;u&gt;(?=\S)(.*?\S)&lt;\/u&gt;/si', '<u>$1</u>', $html);

    return $html;
}

function renderMarkdownPlainCodeBlockContent($code) {
    $protectedSpans = [];
    $spanIndex = 0;

    $text = preg_replace_callback('/<span\s+style=(["\'])(.*?)\1>([^<]*)<\/span>/i', function($matches) use (&$protectedSpans, &$spanIndex) {
        $placeholder = "\x00MDCODESPAN" . $spanIndex . "\x00";
        $styleAttr = htmlspecialchars($matches[2], ENT_QUOTES, 'UTF-8');
        $content = applyMarkdownPlainCodeInlineStyles(htmlspecialchars($matches[3], ENT_QUOTES, 'UTF-8'));
        $protectedSpans[$spanIndex] = '<span style="' . $styleAttr . '">' . $content . '</span>';
        $spanIndex++;
        return $placeholder;
    }, (string)$code);

    $html = applyMarkdownPlainCodeInlineStyles(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));

    return preg_replace_callback('/\x00MDCODESPAN(\d+)\x00/', function($matches) use ($protectedSpans) {
        $index = (int)$matches[1];
        return isset($protectedSpans[$index]) ? $protectedSpans[$index] : $matches[0];
    }, $html);
}

/**
 * The parser sets images, links and HTML tags aside as placeholders
 * ("\x00PIMG0\x00"...) and puts the HTML back at the end, several passes deep
 * so that an image inside a link's text comes back too. A placeholder that
 * ended up inside an attribute value of another protected element (a link
 * title "![x](y)", a <video class="..."> holding an image) would come back
 * as a tag whose quotes close that attribute: the image address then becomes
 * attributes of the outer tag, event handlers included (GHSA-x48q-93v5-66f2).
 *
 * Inside every tag of $html, each placeholder in a quoted value becomes the
 * escaped text $resolve returns for it (the Markdown it stood for, which holds
 * no quote once escaped), and one outside a quoted value is dropped.
 * Placeholders in the content between tags are left for the restore step.
 * Same rules as _mdNeutralizeTagPlaceholders() in js/markdown-parser.js.
 */
function markdownNeutralizeTagPlaceholders(string $html, callable $resolve): string {
    if (strpos($html, "\x00") === false) {
        return $html;
    }
    $resolveValue = function (string $value) use ($resolve): string {
        for ($pass = 0; $pass < 8 && strpos($value, "\x00") !== false; $pass++) {
            $value = (string)preg_replace_callback('/\x00[A-Z]+\d+\x00/', function ($match) use ($resolve) {
                return (string)$resolve($match[0]);
            }, $value);
        }
        return str_replace("\x00", '', $value);
    };
    $out = '';
    $inTag = false;
    $quote = '';
    $length = strlen($html);
    $i = 0;
    while ($i < $length) {
        $ch = $html[$i];
        if ($ch === "\x00") {
            if (preg_match('/\G\x00[A-Z]+\d+\x00/', $html, $match, 0, $i)) {
                if (!$inTag) {
                    $out .= $match[0];
                } elseif ($quote !== '') {
                    $out .= $resolveValue($match[0]);
                }
                $i += strlen($match[0]);
                continue;
            }
            if ($inTag) {
                $i++;
                continue;
            }
        }
        if (!$inTag) {
            if ($ch === '<' && $i + 1 < $length && preg_match('/[A-Za-z\/!?]/', $html[$i + 1])) {
                $inTag = true;
            }
        } elseif ($quote !== '') {
            if ($ch === $quote) {
                $quote = '';
            }
        } elseif ($ch === '"' || $ch === "'") {
            $quote = $ch;
        } elseif ($ch === '>') {
            $inTag = false;
        }
        $out .= $ch;
        $i++;
    }
    return $out;
}

function protectMarkdownBackslashEscapes($text, &$protectedEscapes, &$escapeIndex) {
    $escapableChars = "!\"#\$%&'()*+,-./:;<=>?@[\\]^_`{|}~";
    $charClass = '[' . preg_quote($escapableChars, '/') . ']';

    return preg_replace_callback('/\\\\(' . $charClass . ')(\1*)/', function($matches) use (&$protectedEscapes, &$escapeIndex) {
        $repeated = isset($matches[2]) ? $matches[2] : '';
        // A backslash escapes a whole run of a delimiter ("\**"), but a
        // bracket or a parenthesis on its own: in "[x](https://a.b/c\(d\))"
        // the last ")" closes the link. Same in js/markdown-parser.js.
        $rest = '';
        if (strpos('()[]', $matches[1]) !== false) {
            $rest = $repeated;
            $repeated = '';
        }
        $literal = $matches[1] . $repeated;
        $placeholder = "\x00MDESC" . $escapeIndex . "\x00";
        $protectedEscapes[$escapeIndex] = htmlspecialchars($literal, ENT_QUOTES, 'UTF-8');
        $escapeIndex++;
        return $placeholder . $rest;
    }, $text);
}

function restoreMarkdownBackslashEscapes($html, $protectedEscapes) {
    return preg_replace_callback('/\x00MDESC(\d+)\x00/', function($matches) use ($protectedEscapes) {
        $index = (int)$matches[1];
        return isset($protectedEscapes[$index]) ? $protectedEscapes[$index] : $matches[0];
    }, $html);
}

/**
 * First number of an ordered list, read on its first marker ("12." -> 12, a
 * dotted "2.3." -> 3): like CommonMark and GitHub, only the first item's
 * number counts, the next ones follow it (#1831). Same rule as
 * _mdOrderedListStart() in js/markdown-parser.js.
 *
 * @return int|null Null when it is 1, or out of the range the sanitizers
 *                  accept for the start attribute
 */
/**
 * The code of a fence indented under a list item is indented with it: as in
 * CommonMark, each line loses the indentation of the opening fence, or what it
 * has of it, and keeps the rest. Same as _mdStripFenceIndent() in
 * js/markdown-parser.js.
 */
function markdownStripFenceIndent(string $code, string $fenceIndent): string {
    $width = strlen(str_replace("\t", '    ', $fenceIndent));
    if ($width === 0) {
        return $code;
    }
    return implode("\n", array_map(function ($line) use ($width) {
        $column = 0;
        $length = 0;
        while ($column < $width && in_array($line[$length] ?? '', [' ', "\t"], true)) {
            $column += $line[$length] === "\t" ? 4 - $column % 4 : 1;
            $length++;
        }
        // A tab that ends past the fence leaves its last columns to the code
        return str_repeat(' ', max(0, $column - $width)) . substr($line, $length);
    }, explode("\n", $code)));
}

/**
 * A continuation line of a list item (indented under it, no marker of its
 * own) is more text of the item on a line of its own, as a line break inside
 * a paragraph is: the editor shows it there, under the item's text (#1877; it
 * was joined with a space before). After a nested list it simply follows the
 * list; in a task it goes in the task's text. Same as
 * _mdAppendListContinuation() in js/markdown-parser.js.
 */
function markdownAppendListContinuation(string $itemHtml, string $inlineHtml): string {
    $open = preg_replace('/<\/li>$/', '', $itemHtml);
    if (preg_match('/<\/(?:ul|ol)>$/', $open)) {
        return $open . $inlineHtml . '</li>';
    }
    if (strpos($open, '<li class="task-list-item"') === 0 && preg_match('/<\/span>$/', $open)) {
        return substr($open, 0, -strlen('</span>')) . '<br>' . $inlineHtml . '</span></li>';
    }
    return $open . '<br>' . $inlineHtml . '</li>';
}

function markdownOrderedListStart($marker) {
    $parts = explode('.', rtrim((string)$marker, '.'));
    $last = end($parts);
    if (!is_string($last) || !preg_match('/^\d{1,6}$/', $last)) {
        return null;
    }
    $start = (int)$last;
    return $start === 1 ? null : $start;
}

/*
 * Lists numbered with letters or roman numerals, the syntax of Pandoc:
 * "a." "b." or "a)" "b)", "A." "B.", "i." "ii.", "I." "II.". Same rules as
 * _mdListMarkerType() in js/markdown-parser.js and the LetteredList block of
 * build/markdown-editor/src/lettered-list.js:
 * - a list starts at a, A, i or I only, so a line starting "M. Dupont" or
 *   "c. 1900" stays a paragraph;
 * - the first item decides the style: "i." starts a roman list, but in a
 *   lettered list it is the letter after "h.";
 * - like numbers, only the first marker counts, the next ones follow it.
 */
const MARKDOWN_LIST_ITEM_PATTERN = '/^(\s*)([\*\-\+]|\d+(?:\.\d+)*\.|[a-zA-Z][.)]|[ivxlcdm]{2,8}[.)]|[IVXLCDM]{2,8}[.)])\s+(.+)$/';
// The same with nothing after the marker: an item still empty (#1903). It is
// text right under a line of text ("-" ends no paragraph, as in CommonMark),
// an item anywhere else.
const MARKDOWN_EMPTY_LIST_ITEM_PATTERN = '/^(\s*)([\*\-\+]|\d+(?:\.\d+)*\.|[a-zA-Z][.)]|[ivxlcdm]{2,8}[.)]|[IVXLCDM]{2,8}[.)])\s*$/';
// Stands for the text of an empty item, one line high (css/markdown.css)
const MARKDOWN_EMPTY_LIST_ITEM_HTML = '<span class="md-empty-item"></span>';
const MARKDOWN_LETTERED_LIST_START_PATTERN = '/^\s*[aAiI][.)]\s+\S/';
// A line of ordinary text, as opposed to a table, a quote, code, a tag or what
// an earlier step already took out (\x00...)
const MARKDOWN_LIST_PARAGRAPH_PATTERN = '/^ *(?!(?:[*_-] *){3,}$)(?:[^\s|>&<#`~$\x00]|\x00(?:CODE\d|PLNK|PSPAN|PTAG|PIMG|MATHINLINE|MDESC|MDCODESPAN|URL))/';
const MARKDOWN_EMPTY_LETTERED_LIST_START_PATTERN = '/^\s*[aAiI][.)][ \t]+$/';
const MARKDOWN_LIST_TYPE_ATTR = ['lower-alpha' => 'a', 'upper-alpha' => 'A', 'lower-roman' => 'i', 'upper-roman' => 'I'];

function markdownIsRoman(string $letters): bool {
    return preg_match('/^(?=[ivxlcdm]+$)m{0,3}(?:cm|cd|d?c{0,3})(?:xc|xl|l?x{0,3})(?:ix|iv|v?i{0,3})$/i', $letters) === 1;
}

/**
 * @return string|null 'bullet', 'number', 'lower-alpha', 'upper-alpha',
 *                     'lower-roman', 'upper-roman', or null for a lettered
 *                     marker that cannot start a list
 */
function markdownListMarkerType(string $marker, ?string $baseType): ?string {
    if (preg_match('/^[\*\-\+]$/', $marker)) {
        return 'bullet';
    }
    if (preg_match('/^\d/', $marker)) {
        return 'number';
    }
    $letters = substr($marker, 0, -1);
    $upper = $letters === strtoupper($letters);
    $alpha = $upper ? 'upper-alpha' : 'lower-alpha';
    $roman = $upper ? 'upper-roman' : 'lower-roman';
    if ($baseType === $alpha && strlen($letters) === 1) {
        return $alpha;
    }
    if ($baseType === $roman && markdownIsRoman($letters)) {
        return $roman;
    }
    if ($letters === 'a' || $letters === 'A') {
        return $alpha;
    }
    if ($letters === 'i' || $letters === 'I') {
        return $roman;
    }
    return null;
}

/**
 * A list item line: the matches of MARKDOWN_LIST_ITEM_PATTERN plus 'type'
 * (the text is '' for an empty item), or null. $baseType is the type of the list the line would continue (null:
 * the line would start a list).
 *
 * @return array<int|string, string>|null
 */
function markdownMatchListItem(string $line, ?string $baseType): ?array {
    $empty = preg_match(MARKDOWN_EMPTY_LIST_ITEM_PATTERN, $line, $m) === 1;
    if ($empty) {
        $m[3] = '';
    } elseif (!preg_match(MARKDOWN_LIST_ITEM_PATTERN, $line, $m)) {
        return null;
    }
    $type = markdownListMarkerType($m[2], $baseType);
    if ($type === null) {
        return null;
    }
    // A letter with nothing after it, not even a space, only continues a list
    if ($empty && $type !== $baseType && $type !== 'bullet' && $type !== 'number'
        && !preg_match(MARKDOWN_EMPTY_LETTERED_LIST_START_PATTERN, $line)) {
        return null;
    }
    $m['type'] = $type;
    return $m;
}

function markdownListDelim(?string $marker): string {
    return substr((string)$marker, -1) === ')' ? ')' : '.';
}

/**
 * Opening tag of an ordered list. The note draws the numbers with the CSS
 * counter "item", which cannot read the start attribute, so a list that does
 * not start at 1 also carries the matching counter-reset (#1534, #1831,
 * poznoteListStartStyle() of lib/html-sanitize.php). Same as
 * _mdOrderedListOpenTag() in js/markdown-parser.js.
 */
function markdownOrderedListOpenTag($start, $type = null, $delim = '.') {
    // A list numbered with letters or roman numerals: the HTML type, read by
    // exports and other apps, and a class per style for the CSS counter of
    // the note (css/markdown.css), the delimiter ")" with one more
    $attr = MARKDOWN_LIST_TYPE_ATTR[$type] ?? null;
    if ($attr !== null) {
        return '<ol type="' . $attr . '" class="md-ol md-ol-' . $type . ($delim === ')' ? ' md-ol-paren' : '') . '">';
    }
    if ($start === null) {
        return '<ol>';
    }
    return '<ol start="' . (int)$start . '" style="counter-reset: item ' . ((int)$start - 1) . ';">';
}

function trimMarkdownTableWhitespace($text) {
    return trim((string)$text, " \t\n\r\v");
}

function getMarkdownTableCells($line) {
    $trimmed = trimMarkdownTableWhitespace($line);
    if ($trimmed === '' || strpos($trimmed, '|') === false) {
        return [];
    }

    if (substr($trimmed, 0, 1) === '|') {
        $trimmed = substr($trimmed, 1);
    }
    if (substr($trimmed, -1) === '|') {
        $trimmed = substr($trimmed, 0, -1);
    }

    return array_map('trimMarkdownTableWhitespace', explode('|', $trimmed));
}

function isMarkdownTableRowLine($line) {
    return count(getMarkdownTableCells($line)) > 0;
}

function isMarkdownTableSeparatorLine($line) {
    $trimmed = trimMarkdownTableWhitespace($line);
    if ($trimmed === '' || strpos($trimmed, '|') === false) {
        return false;
    }

    $cells = getMarkdownTableCells($trimmed);
    if (count($cells) === 0) {
        return false;
    }

    foreach ($cells as $cell) {
        if (!preg_match('/^:?-+:?$/', trimMarkdownTableWhitespace($cell))) {
            return false;
        }
    }

    return true;
}

function isMarkdownTableStart($line, $nextLine) {
    if (!isMarkdownTableRowLine($line) || isMarkdownTableSeparatorLine($line) || !isMarkdownTableSeparatorLine($nextLine)) {
        return false;
    }

    return count(getMarkdownTableCells($line)) === count(getMarkdownTableCells($nextLine));
}

// Column widths of a table: a comment on the line right above it,
// <!-- col-widths: 120,240,auto -->, one value per column, in px ("auto": no
// width of its own). Same rules as js/markdown-source.js.
const MARKDOWN_COLUMN_WIDTH_MIN = 40;
const MARKDOWN_COLUMN_WIDTH_MAX = 2000;

/**
 * The widths a col-widths line gives (null for "auto"), or null when the line
 * is not one. Read on the raw source and on the parser's escaped lines alike.
 *
 * @return array<int, int|null>|null
 */
function parseMarkdownColumnWidthsLine($line): ?array {
    if (!preg_match('/^ {0,3}(?:<|&lt;)!--[ \t]*col-widths:[ \t]*([0-9a-zA-Z, \t]*?)[ \t]*--(?:>|&gt;)[ \t]*$/i', (string) $line, $match)) {
        return null;
    }
    if (trim($match[1]) === '') {
        return [];
    }
    return array_map(function ($value) {
        $value = trim($value);
        if (!preg_match('/^\d+$/', $value) || (int) $value <= 0) {
            return null;
        }
        return min(MARKDOWN_COLUMN_WIDTH_MAX, max(MARKDOWN_COLUMN_WIDTH_MIN, (int) $value));
    }, explode(',', $match[1]));
}

/**
 * A column given a width has exactly that width, its text wrapping inside
 * (_mdTableColumnWidthStyle() in js/markdown-parser.js).
 */
function markdownTableColumnWidthStyle(int $width): string {
    return 'width: ' . $width . 'px; min-width: ' . $width . 'px; overflow-wrap: anywhere;';
}

/**
 * A table whose every column has a width takes their sum, not the note's
 * width (_mdTableWidthAttr() in js/markdown-parser.js).
 */
function markdownTableWidthAttr(array $widths, int $columnCount): string {
    if ($columnCount === 0) {
        return '';
    }
    for ($c = 0; $c < $columnCount; $c++) {
        if (empty($widths[$c])) {
            return '';
        }
    }
    return ' style="width: auto;"';
}

function getMarkdownTableAlignments($line) {
    return array_map(function($cell) {
        $marker = trimMarkdownTableWhitespace($cell);
        $alignLeft = strpos($marker, ':') === 0;
        $alignRight = substr($marker, -1) === ':';

        if ($alignLeft && $alignRight) return 'center';
        if ($alignRight) return 'right';
        if ($alignLeft) return 'left';
        return '';
    }, getMarkdownTableCells($line));
}

/*
 * Table formulas (discussion #1586): a cell holding =SUM(col), =AVG(row),
 * =MIN(col), =MAX(row), =COUNT(col) or =PRODUCT(row) shows the sum, average,
 * minimum, maximum, count or product of its column or row.
 * Same rules as js/table-formulas.js, which renders the preview: keep the
 * two in step.
 */

/**
 * Reads a source cell such as "=SUM(col)" or "**=avg(row)**".
 * @return array{formula:string,open:string,close:string}|null
 */
function parseMarkdownTableFormulaToken($text) {
    if (!preg_match('/^([*_~]*)=\s*(sum|avg|average|min|max|count|prod|product)\s*\(\s*(col|column|row)\s*\)([*_~]*)$/i', trim((string)$text), $m)) {
        return null;
    }
    $name = strtolower($m[2]);
    $kind = $name === 'average' ? 'avg' : ($name === 'product' ? 'prod' : $name);
    return [
        'formula' => $kind . '-' . (strtolower($m[3]) === 'row' ? 'row' : 'col'),
        'open' => $m[1],
        'close' => $m[4],
    ];
}

/**
 * Reads a cell as a number: "1 234,56 €", "$1,234.56", "-12", "45%".
 * Anything else around the digits ("Phase 2", "3 kg", a date) is text.
 * @return array{value:float,decimals:int,comma:bool,prefix:string,suffix:string}|null
 */
function parseTableFormulaNumber($text) {
    $s = trim((string)preg_replace('/[\s\x{00a0}\x{202f}\x{2009}]+/u', ' ', (string)$text));
    $s = trim((string)preg_replace('/^[*_~`]+|[*_~`]+$/', '', $s));
    if (!preg_match('/^([-+\x{2212}]?)\s*(\p{Sc}|[A-Z]{3})?(\s*)([-+\x{2212}]?)\s*(\d(?:[\d.,\' ]*\d)?|[.,]\d+)(\s*)(%|\p{Sc}|[A-Z]{3})?$/u', $s, $m)) {
        return null;
    }
    $m += array_fill(0, 8, '');
    if ($m[1] !== '' && $m[4] !== '') {
        return null;
    }

    $body = $m[5];
    $dots = substr_count($body, '.');
    $commas = substr_count($body, ',');
    $decimalSep = '';
    if ($dots && $commas) {
        $decimalSep = strrpos($body, '.') > strrpos($body, ',') ? '.' : ',';
    } elseif ($commas === 1 && !preg_match('/^\d{1,3},\d{3}$/', $body)) {
        $decimalSep = ',';
    } elseif ($dots === 1) {
        $decimalSep = '.';
    }

    $cut = $decimalSep !== '' ? strrpos($body, $decimalSep) : strlen($body);
    $whole = substr($body, 0, $cut);
    $fraction = (string)substr($body, $cut + 1);
    // Separators left in the whole part must group thousands, which keeps
    // dates and phone numbers out
    if (!preg_match('/^\d*$/', $whole) && !preg_match('/^\d{1,3}(?:[.,\' ]\d{3})+$/', $whole)) {
        return null;
    }
    if (!preg_match('/^\d*$/', $fraction)) {
        return null;
    }

    $digits = (string)preg_replace('/\D/', '', $whole);
    $value = (float)(($digits !== '' ? $digits : '0') . '.' . ($fraction !== '' ? $fraction : '0'));
    $sign = $m[1] !== '' ? $m[1] : $m[4];
    if ($sign === '-' || $sign === "\u{2212}") {
        $value = -$value;
    }

    return [
        'value' => $value,
        'decimals' => strlen($fraction),
        'comma' => $decimalSep === ',',
        'prefix' => $m[2] !== '' ? $m[2] . $m[3] : '',
        'suffix' => $m[7] !== '' ? $m[6] . $m[7] : '',
    ];
}

/**
 * Whether the numbers carry different currencies or units ("2 €" and "$3",
 * or euros and a percentage): no total of those means anything
 */
function hasTableFormulaMixedUnits(array $numbers) {
    $unit = null;
    foreach ($numbers as $n) {
        $own = trim($n['prefix']) !== '' ? trim($n['prefix']) : trim($n['suffix']);
        if ($own === '') {
            continue;
        }
        if ($unit === null) {
            $unit = $own;
        } elseif ($own !== $unit) {
            return true;
        }
    }
    return false;
}

/**
 * What a formula cell shows when its cells cannot be computed together
 */
function getTableFormulaIncompatibleText() {
    $fallback = 'Incompatible formula';
    return function_exists('t') ? t('table.context_menu.formula_incompatible', [], $fallback) : $fallback;
}

/**
 * The one currency (or unit sign) found among the numbers, '' when they
 * disagree. A product reads "2" x "2,50 €" as euros.
 */
function getTableFormulaCommonAffix(array $numbers, $key, $ignoreEmpty) {
    $found = null;
    foreach ($numbers as $n) {
        if ($ignoreEmpty && $n[$key] === '') {
            continue;
        }
        if ($found === null) {
            $found = $n[$key];
        } elseif (trim($found) !== trim($n[$key])) {
            return '';
        }
    }
    return $found ?? '';
}

/**
 * The text a formula cell shows for the given cells of its line. The result
 * takes the decimals, decimal separator and currency of the cells.
 */
function computeTableFormula($formula, array $texts) {
    $kind = explode('-', $formula)[0];
    $numbers = [];
    foreach ($texts as $text) {
        $parsed = parseTableFormulaNumber($text);
        if ($parsed === null) {
            continue;
        }
        // In a product a percentage is a rate: 200 x 20% is 40
        if ($kind === 'prod' && trim($parsed['suffix']) === '%') {
            $parsed['value'] /= 100;
            $parsed['rate_decimals'] = 2;
            $parsed['suffix'] = '';
        }
        $numbers[] = $parsed;
    }
    if ($kind === 'count') {
        return (string)count($numbers);
    }
    if (!$numbers) {
        return '0';
    }
    if (hasTableFormulaMixedUnits($numbers)) {
        return getTableFormulaIncompatibleText();
    }

    $value = $kind === 'prod' ? 1.0 : (($kind === 'min' || $kind === 'max') ? $numbers[0]['value'] : 0.0);
    $inputDecimals = 0;
    $decimalsTotal = 0;
    $comma = null;
    foreach ($numbers as $n) {
        if ($kind === 'prod') {
            $value *= $n['value'];
        } elseif ($kind === 'min') {
            $value = min($value, $n['value']);
        } elseif ($kind === 'max') {
            $value = max($value, $n['value']);
        } else {
            $value += $n['value'];
        }
        $inputDecimals = max($inputDecimals, $n['decimals']);
        $decimalsTotal += $n['decimals'] + ($n['rate_decimals'] ?? 0);
        if ($comma === null && $n['decimals']) {
            $comma = $n['comma'];
        }
    }
    if ($kind === 'avg') {
        $value /= count($numbers);
    }
    $inputDecimals = min($inputDecimals, 10);

    $decimals = $inputDecimals;
    if ($kind === 'avg') {
        $decimals = max($inputDecimals, 2);
    } elseif ($kind === 'prod') {
        $decimals = min($decimalsTotal, 10);
    }
    $out = number_format(abs($value), $decimals, '.', '');
    // An average or a product only keeps the extra decimals it needs
    while ($decimals > $inputDecimals && substr($out, -1) === '0') {
        $out = substr($out, 0, -1);
        $decimals--;
    }
    if (substr($out, -1) === '.') {
        $out = substr($out, 0, -1);
    }

    $negative = $value < 0 && (float)$out != 0.0;
    if ($comma) {
        $out = str_replace('.', ',', $out);
    }

    return ($negative ? '-' : '')
        . getTableFormulaCommonAffix($numbers, 'prefix', $kind === 'prod')
        . $out
        . getTableFormulaCommonAffix($numbers, 'suffix', $kind === 'prod');
}

/**
 * Replaces the formula cells of a parsed table (rows of cells + is_header)
 * with their value and records them under 'formulas'. A formula skips the
 * header row and the other formulas of its own direction, so a total never
 * counts the average next to it, while a column total does add up the row
 * totals above it; hence the few passes.
 */
function resolveMarkdownTableFormulas(array $tableRows) {
    $entries = [];
    $text = [];
    $formula = [];
    foreach ($tableRows as $r => $row) {
        $isHeader = ($r === 0 && !empty($row['is_header']));
        foreach ($row['cells'] as $c => $cell) {
            $token = $isHeader ? null : parseMarkdownTableFormulaToken($cell);
            $text[$r][$c] = $token ? '' : $cell;
            $formula[$r][$c] = $token ? $token['formula'] : null;
            if ($token) {
                $entries[] = [$r, $c, $token];
            }
        }
    }
    if (!$entries) {
        return $tableRows;
    }

    for ($pass = 0; $pass < 4; $pass++) {
        $changed = false;
        foreach ($entries as [$r, $c, $token]) {
            $byRow = substr($token['formula'], -3) === 'row';
            $texts = [];
            if ($byRow) {
                foreach ($text[$r] as $oc => $otherText) {
                    $other = $formula[$r][$oc];
                    if ($oc === $c || ($other !== null && substr($other, -3) === 'row')) {
                        continue;
                    }
                    $texts[] = $otherText;
                }
            } else {
                foreach ($text as $or => $rowTexts) {
                    $isHeader = ($or === 0 && !empty($tableRows[0]['is_header']));
                    if ($or === $r || $isHeader || !array_key_exists($c, $rowTexts)) {
                        continue;
                    }
                    $other = $formula[$or][$c];
                    if ($other !== null && substr($other, -3) !== 'row') {
                        continue;
                    }
                    $texts[] = $rowTexts[$c];
                }
            }
            $value = computeTableFormula($token['formula'], $texts);
            if ($value !== $text[$r][$c]) {
                $text[$r][$c] = $value;
                $changed = true;
            }
        }
        if (!$changed) {
            break;
        }
    }

    foreach ($entries as [$r, $c, $token]) {
        $tableRows[$r]['cells'][$c] = $token['open'] . $text[$r][$c] . $token['close'];
        $tableRows[$r]['formulas'][$c] = $token['formula'];
    }
    return $tableRows;
}

function renderMarkdownMermaidBlock($source) {
    $mermaidSource = trim(html_entity_decode((string)$source, ENT_QUOTES, 'UTF-8'));
    $escapedSource = htmlspecialchars($mermaidSource, ENT_QUOTES, 'UTF-8');
    $escapedAttribute = str_replace(["\r\n", "\r", "\n"], '&#10;', $escapedSource);
    return '<div class="mermaid" data-mermaid-source="' . $escapedAttribute . '">' . $escapedSource . '</div>';
}

function isSafeMarkdownExcalidrawUrl($src) {
    $value = trim((string)$src);
    return preg_match('#^(https?://|/|\./|\.\./)#i', $value) === 1
        || preg_match('#^data:image/(png|jpeg|jpg|gif|webp);base64,#i', $value) === 1;
}

function isDangerousMarkdownExcalidrawAttributeValue($value) {
    return preg_match('#javascript:|vbscript:|data:(?!image/)#i', (string)$value) === 1;
}

// The address of a link or an image: no spaces, and parentheses only in
// balanced pairs, so that "https://en.wikipedia.org/wiki/Foo_(bar)" keeps its
// ")" and the one closing the link is still found (issue #1700). Same pattern
// in js/markdown-source.js.
const MARKDOWN_LINK_URL_PATTERN = '(?:[^\\s()]|\\([^\\s()]*\\))+';

// The text of a link or an image: square brackets only in balanced pairs, so
// that "[[v2] notes](url)" is one link (issue #1713), and a pair followed by
// "(" is a link of its own, which is the one that counts. Written so that the
// text between two pairs is one step: repeating a group for each character
// exhausts PCRE's stack on a long text with no closing bracket, and the whole
// note is lost. Same pattern in js/markdown-source.js.
const MARKDOWN_LINK_TEXT_PATTERN = '[^\\[\\]]*+(?:\\[[^\\[\\]]*+\\](?!\\()[^\\[\\]]*+)*+';

/**
 * Bold, italic, strikethrough and highlight, on text already escaped.
 */
function applyMarkdownInlineEmphasis($text) {
    // Bold and italic (handling nesting better by avoiding [^*] which stops at the first asterisk)
    // Triple formatting (Bold + Italic)
    $text = preg_replace('/\*\*\*(.*?)\*\*\*/s', '<strong><em>$1</em></strong>', $text);
    $text = preg_replace('/(^|[^A-Za-z0-9_])___(?=\S)(.*?\S)___(?![A-Za-z0-9_])/s', '$1<strong><em>$2</em></strong>', $text);

    // Bold
    $text = preg_replace('/\*\*(.*?)\*\*/s', '<strong>$1</strong>', $text);
    $text = preg_replace('/(^|[^A-Za-z0-9_])__(?=\S)(.*?\S)__(?![A-Za-z0-9_])/s', '$1<strong>$2</strong>', $text);

    // Italic (use lookahead/lookbehind to ensure we don't match double asterisks)
    $text = preg_replace('/(?<!\*)\*(?!\*)(.*?)(?<!\*)\*(?!\*)/s', '<em>$1</em>', $text);
    $text = preg_replace('/(^|[^A-Za-z0-9_])_(?=\S)(.*?\S)_(?![A-Za-z0-9_])/s', '$1<em>$2</em>', $text);

    // Strikethrough: ~~text~~
    $text = preg_replace('/~~(.*?)~~/s', '<del>$1</del>', $text);

    // Highlights: ==text==
    $text = preg_replace('/==(.*?)==/s', '<mark>$1</mark>', $text);

    return $text;
}

/**
 * The text of a [text](url) link as HTML: escaped, with its emphasis
 * (**bold**, ...). An address in it is set aside during the emphasis passes:
 * its "*" and "_" are not emphasis.
 */
function renderMarkdownLinkText($linkText) {
    // A coloured span, a <br> and an <u> in the label are drawn, as in
    // _mdRenderLinkText() (js/markdown-parser.js): a coloured link converted
    // from a 6.x rich-text note writes "[<span style=…>label</span>](url)".
    // Tags and addresses are set aside during the emphasis passes: a "*" or
    // a "_" in a style or an address is not emphasis.
    $setAside = [];
    $protect = function($piece) use (&$setAside) {
        $setAside[] = $piece;
        return "\x00LNKTXT" . (count($setAside) - 1) . "\x00";
    };

    $linkText = (string)$linkText;
    $html = '';
    $open = [];
    $last = 0;
    if (preg_match_all('/<span\s+style="([^"]+)">|<\/span>|<br\s*\/?>|<u(?=[\s\/>])([^>]*)>|<\/u>/i', $linkText, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($tags as $match) {
            $html .= htmlspecialchars(substr($linkText, $last, $match[0][1] - $last), ENT_QUOTES, 'UTF-8');
            $last = $match[0][1] + strlen($match[0][0]);
            $tag = strtolower($match[0][0]);
            if (strpos($tag, '<span') === 0) {
                $html .= $protect('<span style="' . htmlspecialchars($match[1][0], ENT_QUOTES, 'UTF-8') . '">');
                $open[] = 'span';
            } elseif (strpos($tag, '<br') === 0) {
                $html .= $protect('<br>');
            } elseif (strpos($tag, '<u') === 0) {
                $html .= $protect('<u' . sanitizeMarkdownPassthroughTagAttrs('u', isset($match[2]) ? $match[2][0] : '') . '>');
                $open[] = 'u';
            } else {
                // A closing tag only closes what this text opened
                $name = $tag === '</span>' ? 'span' : 'u';
                if ($open && end($open) === $name) {
                    array_pop($open);
                    $html .= $protect('</' . $name . '>');
                } else {
                    $html .= htmlspecialchars($match[0][0], ENT_QUOTES, 'UTF-8');
                }
            }
        }
    }
    $html .= htmlspecialchars(substr($linkText, $last), ENT_QUOTES, 'UTF-8');

    $html = preg_replace_callback('/((?:^|[\s(])[*_~]*)(https?:\/\/(?:(?!&lt;|&gt;)[^\s<\x00])+)/m', function($matches) use ($protect) {
        [$url, $trailing] = splitMarkdownAutolinkTrailing($matches[2]);
        if ($url === '') {
            return $matches[0];
        }
        return $matches[1] . $protect($url) . $trailing;
    }, $html);

    $html = applyMarkdownInlineEmphasis($html);

    $html = preg_replace_callback('/\x00LNKTXT(\d+)\x00/', function($matches) use ($setAside) {
        return $setAside[(int)$matches[1]];
    }, $html);

    while ($open) {
        $html .= '</' . array_pop($open) . '>';
    }
    return $html;
}

/**
 * A bare address ends before the punctuation that follows it, but a ")"
 * stays when it closes a "(" of the address itself, as on GitHub:
 * "https://en.wikipedia.org/wiki/Foo_(bar)" keeps it, "(see https://x.y)"
 * does not. Returns [address, trailing punctuation].
 */
function splitMarkdownAutolinkTrailing($url) {
    $trailing = '';
    while ($url !== '' && preg_match('/[),.;!?*_~]$/', $url)) {
        if (substr($url, -1) === ')' && substr_count($url, ')') <= substr_count($url, '(')) {
            break;
        }
        $trailing = substr($url, -1) . $trailing;
        $url = substr($url, 0, -1);
    }
    return [$url, $trailing];
}

function normalizeMarkdownUrlForAttribute($url, $context = 'link') {
    $value = trim((string)$url);
    if ($value === '') {
        return '';
    }

    $decodedValue = html_entity_decode($value, ENT_QUOTES, 'UTF-8');
    if (preg_match('/[\x00-\x1F\x7F]/', $decodedValue)) {
        return '';
    }

    if (preg_match('#^([a-z][a-z0-9+.-]*):#i', $decodedValue, $matches)) {
        $scheme = strtolower($matches[1]);
        if ($context === 'image' && $scheme === 'data') {
            return preg_match('#^data:image/(png|jpeg|jpg|gif|webp);base64,#i', $decodedValue) === 1 ? $value : '';
        }

        $allowedSchemes = ($context === 'image') ? ['http', 'https'] : ['http', 'https', 'mailto', 'tel'];
        return in_array($scheme, $allowedSchemes, true) ? $value : '';
    }

    return $value;
}

/**
 * The note id a link address points at, null when it points elsewhere.
 *
 * An internal link ("index.php?note=123", with or without a workspace, and
 * the bare "?note=123") carries the class note-internal-link paints and the
 * attributes note-reference.js listens on, as the editor's own preview has
 * always done (_mdTryParseInternalNoteId() of js/markdown-parser.js). The
 * server-side renderer (public shares, exports, the AI assistant's writes)
 * made an ordinary outside link of it: the note the assistant rewrote kept
 * its links working, since a click inside a note is handled from the href,
 * but they lost their look and the in-app handling of every other page.
 */
function markdownInternalNoteId($url): ?int
{
    $value = html_entity_decode((string)$url, ENT_QUOTES, 'UTF-8');
    if (!preg_match('#(?:^|/)?index\.php\?[^\s\#]*\bnote=(\d+)\b|^\?[^\s\#]*\bnote=(\d+)\b#', $value, $m)) {
        return null;
    }
    $id = ($m[1] !== '' ? $m[1] : ($m[2] ?? ''));
    return $id === '' ? null : (int)$id;
}

/**
 * The folder id a link address points at ("Link to folder":
 * index.php?kanban=<id>, with or without a workspace), null otherwise. Same
 * rule as _mdTryParseInternalFolderId() of js/markdown-parser.js.
 */
function markdownInternalFolderId($url): ?int
{
    $value = html_entity_decode((string)$url, ENT_QUOTES, 'UTF-8');
    if (!preg_match('#(?:^|/)index\.php\?(?:[^\s\#]*&)?kanban=(\d+)(?:[&\#]|$)#', $value, $m)) {
        return null;
    }
    return (int)$m[1];
}

function buildMarkdownExcalidrawAttributes(DOMElement $element, array $allowedAttrs) {
    $attrs = [];

    foreach ($allowedAttrs as $attrName) {
        if (!$element->hasAttribute($attrName)) {
            continue;
        }

        $attrValue = $element->getAttribute($attrName);
        if ($attrName === 'src' && !isSafeMarkdownExcalidrawUrl($attrValue)) {
            continue;
        }
        if ($attrName !== 'data-excalidraw' && isDangerousMarkdownExcalidrawAttributeValue($attrValue)) {
            continue;
        }

        $attrs[] = $attrName . '="' . htmlspecialchars($attrValue, ENT_QUOTES, 'UTF-8') . '"';
    }

    return empty($attrs) ? '' : ' ' . implode(' ', $attrs);
}

function sanitizeMarkdownExcalidrawContainer($html) {
    if (trim((string)$html) === '') {
        return '';
    }

    $previous = libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $dom->encoding = 'UTF-8';
    @$dom->loadHTML('<html><body>' . $html . '</body></html>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $xpath = new DOMXPath($dom);
    $container = $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " excalidraw-container ")]')->item(0);
    if (!$container instanceof DOMElement) {
        return htmlspecialchars($html, ENT_QUOTES, 'UTF-8');
    }

    $divAttrs = buildMarkdownExcalidrawAttributes($container, ['id', 'class', 'style', 'data-diagram-id', 'data-excalidraw', 'contenteditable']);
    $childHtml = '';

    foreach ($container->childNodes as $child) {
        if ($child->nodeType === XML_TEXT_NODE) {
            $childHtml .= htmlspecialchars($child->textContent, ENT_QUOTES, 'UTF-8');
            continue;
        }
        if ($child->nodeType !== XML_ELEMENT_NODE) {
            continue;
        }

        $tagName = strtolower($child->nodeName);
        if ($tagName === 'img' && $child instanceof DOMElement) {
            $childHtml .= '<img' . buildMarkdownExcalidrawAttributes($child, ['src', 'alt', 'title', 'class', 'style', 'width', 'height', 'data-is-excalidraw', 'data-excalidraw-note-id', 'loading', 'decoding']) . '>';
        } elseif ($tagName === 'i' && $child instanceof DOMElement) {
            $childHtml .= '<i' . buildMarkdownExcalidrawAttributes($child, ['class', 'style']) . '></i>';
        } elseif ($tagName === 'p' && $child instanceof DOMElement) {
            $childHtml .= '<p' . buildMarkdownExcalidrawAttributes($child, ['class', 'style']) . '>' . htmlspecialchars($child->textContent, ENT_QUOTES, 'UTF-8') . '</p>';
        } elseif ($tagName === 'div' && $child instanceof DOMElement) {
            $class = $child->getAttribute('class');
            if (preg_match('/(^|\s)excalidraw-data(\s|$)/', $class)) {
                $childHtml .= '<div' . buildMarkdownExcalidrawAttributes($child, ['class', 'style']) . '>' . htmlspecialchars($child->textContent, ENT_QUOTES, 'UTF-8') . '</div>';
            }
        }
    }

    return '<div' . $divAttrs . '>' . $childHtml . '</div>';
}

/**
 * Rebuild an embedded task-list marker from scratch (only the numeric id and
 * the fallback label are kept), so no attacker-controlled markup from the
 * markdown source survives.
 */
function sanitizeMarkdownTaskListEmbed($html) {
    if (!preg_match('/\bdata-task-embed\s*=\s*(["\'])(\d+)\1/i', $html, $idMatch)) {
        return htmlspecialchars($html, ENT_QUOTES, 'UTF-8');
    }
    $noteId = $idMatch[2];

    $label = '';
    if (preg_match('/<a\b[^>]*>(.*?)<\/a>/is', $html, $linkMatch)) {
        $label = trim(html_entity_decode(strip_tags($linkMatch[1]), ENT_QUOTES, 'UTF-8'));
    }

    return '<div class="tasklist-embed" data-task-embed="' . $noteId . '" contenteditable="false">'
        . '<a class="tasklist-embed-link" href="index.php?note=' . $noteId . '">'
        . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a></div>';
}

// A note embedded in this one (discussion 1853), on a line of its own: the
// marker the "Embed note" entry of the slash menu writes (by note id), or the
// Obsidian form typed by hand, ![[Title]], ![[Folder/Title#Section]]. Same
// rules and same output as js/markdown-parser.js (_mdNoteEmbedHtml()).
const POZNOTE_MARKDOWN_NOTE_EMBED_LINE = '/^[ \t]*<div\s+class="note-embed"[^>\n]*>[^\n]*<\/div>[ \t]*$/m';
const POZNOTE_MARKDOWN_NOTE_EMBED_WIKI_LINE = '/^[ \t]{0,3}!\[\[([^\]\n|#]+)(?:#([^\]\n|]*))?(?:\|[^\]\n]*)?\]\][ \t]*$/m';
const POZNOTE_MARKDOWN_NOTE_EMBED_FILE_TARGET = '/\.(?:png|jpe?g|gif|webp|svg|bmp|avif|ico|pdf|mp3|wav|m4a|ogg|oga|flac|aac|mp4|webm|mov|m4v|zip|excalidraw|canvas)$/i';

/**
 * The slug a heading's text gives, as poznoteSectionSlug() of
 * js/outline-panel.js does it. PHP has no Normalizer in the image, so the
 * accents of the Latin letters are folded by hand: a letter outside the
 * table is dropped, where the browser would keep its base letter.
 */
function poznoteSectionSlug(string $text): string {
    static $fold = null;
    if ($fold === null) {
        $fold = [];
        $groups = [
            'a' => 'àáâãäåāăą', 'c' => 'çćĉċč', 'd' => 'ď', 'e' => 'èéêëēĕėęě',
            'g' => 'ĝğġģ', 'h' => 'ĥ', 'i' => 'ìíîïĩīĭįı', 'j' => 'ĵ', 'k' => 'ķ',
            'l' => 'ĺļľ', 'n' => 'ñńņňǹ', 'o' => 'òóôõöōŏő', 'r' => 'ŕŗř',
            's' => 'śŝşšș', 't' => 'ţťț', 'u' => 'ùúûüũūŭůűų', 'w' => 'ŵẁẃẅ',
            'y' => 'ýÿŷỳ', 'z' => 'źżž',
        ];
        foreach ($groups as $base => $letters) {
            foreach (preg_split('//u', $letters, -1, PREG_SPLIT_NO_EMPTY) as $letter) {
                $fold[$letter] = $base;
                $fold[mb_strtoupper($letter, 'UTF-8')] = $base;
            }
        }
    }
    $plain = mb_strtolower(strtr($text, $fold), 'UTF-8');
    $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', $plain), '-');
    return rtrim(substr($slug, 0, 80), '-');
}

// Block references (discussion 1853, the Obsidian syntax): " ^id" at the end
// of a paragraph or list item line names that block, "^id" alone on a line
// names the block just above it. The marker is not shown, it becomes an
// empty anchor carrying the id (lib/note-embed.php takes the block it marks).
// Same rules as js/markdown-parser.js (_MD_BLOCK_ID_LINE, _MD_BLOCK_ID_END).
const POZNOTE_MARKDOWN_BLOCK_ID_LINE = '/^[ \t]{0,3}\^([A-Za-z0-9-]{1,64})[ \t]*$/m';
const POZNOTE_MARKDOWN_BLOCK_ID_END = '/^((?! {0,3}#{1,6}(?:[ \t]|$))(?![ \t]*\|).*?\S)[ \t]+\^([A-Za-z0-9-]{1,64})[ \t]*$/m';

/** An id has at least one letter, so "2 ^10" stays text. */
function markdownIsBlockId(string $id): bool {
    return preg_match('/[A-Za-z]/', $id) === 1;
}

function markdownBlockAnchorHtml(string $id): string {
    return '<span class="md-block-id" data-block-id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '"></span>';
}

/**
 * The block an embedded note becomes: from its id (the marker) or its path
 * (the Obsidian form), its section and its label, nothing else.
 */
function markdownNoteEmbedHtml(array $target): string {
    $section = trim((string)($target['section'] ?? ''));
    $sectionAttr = $section !== '' ? ' data-section="' . htmlspecialchars($section, ENT_QUOTES, 'UTF-8') . '"' : '';
    $label = trim((string)($target['label'] ?? ''));
    if (!empty($target['id'])) {
        $noteId = (int)$target['id'];
        // A block (^id) is not a heading the note can scroll to
        $slug = str_starts_with($section, '^') ? '' : poznoteSectionSlug($section);
        $hash = $slug !== '' ? '#section-' . $slug : '';
        return '<div class="note-embed" data-note-embed="' . $noteId . '"' . $sectionAttr . ' contenteditable="false">'
            . '<a class="note-embed-link" href="index.php?note=' . $noteId . $hash . '">'
            . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a></div>';
    }
    $path = (string)($target['path'] ?? '');
    return '<div class="note-embed" data-note-embed-path="' . htmlspecialchars($path, ENT_QUOTES, 'UTF-8') . '"' . $sectionAttr . ' contenteditable="false">'
        . '<span class="note-embed-link">' . htmlspecialchars($label !== '' ? $label : $path, ENT_QUOTES, 'UTF-8') . '</span></div>';
}

/** The marker line, or null when it is not one (it then stays as text). */
function sanitizeMarkdownNoteEmbed(string $html): ?string {
    if (!preg_match('/^\s*<div\b[^>]*\bdata-note-embed\s*=\s*(["\'])(\d+)\1/i', $html, $idMatch)) {
        return null;
    }
    $section = '';
    if (preg_match('/\bdata-section\s*=\s*"([^"]*)"/i', $html, $sectionMatch)) {
        $section = html_entity_decode($sectionMatch[1], ENT_QUOTES, 'UTF-8');
    }
    $label = '';
    if (preg_match('/<a\b[^>]*>(.*?)<\/a>/is', $html, $linkMatch)) {
        $label = html_entity_decode(strip_tags($linkMatch[1]), ENT_QUOTES, 'UTF-8');
    }
    return markdownNoteEmbedHtml(['id' => (int)$idMatch[2], 'section' => $section, 'label' => $label]);
}

/** The Obsidian form, or null for a file of the vault. */
function markdownNoteEmbedFromWikiLine(string $path, string $section): ?string {
    $target = trim($path);
    if ($target === '' || preg_match(POZNOTE_MARKDOWN_NOTE_EMBED_FILE_TARGET, $target)) {
        return null;
    }
    $parts = explode('/', $target);
    $name = (string)end($parts);
    $heading = trim($section);
    return markdownNoteEmbedHtml([
        'path' => $target,
        'section' => $heading,
        'label' => $heading !== '' ? $name . ' › ' . $heading : $name,
    ]);
}

// An attachment card ("Attachment links as cards", js/attachments.js): a line
// that is only <a class="attachment-card attachment-card-KIND"
// href="/api/v1/notes/N/attachments/ID">name</a>. Rebuilt from the address,
// the kind and the name alone, so nothing else written in the source
// survives; an address that is not an attachment leaves the line as text.
const POZNOTE_MARKDOWN_ATTACHMENT_CARD_LINE = '/^[ \t]*<a\s+class="attachment-card(?:\s+attachment-card-([a-z]+))?"\s+href="([^"\n]*)"\s*>([^<\n]*)<\/a>[ \t]*$/m';
const POZNOTE_ATTACHMENT_CARD_KINDS = ['pdf', 'doc', 'sheet', 'slides', 'archive', 'image', 'audio', 'video', 'code', 'text', 'file'];

// A plain link to an attachment alone on its line, drawn as a card while
// "Attachment links as cards" is on, the rule of js/markdown-parser.js
// (_MD_ATTACHMENT_LINK_LINE). Only where the caller says so (the
// attachment_cards option of parseMarkdown(), set by public_note.php).
const POZNOTE_MARKDOWN_ATTACHMENT_LINK_LINE = '/^ {0,3}\[((?:[^\]\n\\\\]|\\\\.)+)\]\((\/api\/v1\/notes\/\d+\/attachments\/[A-Za-z0-9_-]+)\)[ \t]*$/m';

// The kind of a card from the file name, the table of attachmentCardKind()
// in js/attachments.js
function poznoteAttachmentCardKind(string $filename): string {
    static $kinds = [
        'pdf' => ['pdf'],
        'doc' => ['doc', 'docx', 'odt', 'rtf', 'pages'],
        'sheet' => ['xls', 'xlsx', 'xlsm', 'ods', 'csv', 'tsv', 'numbers'],
        'slides' => ['ppt', 'pptx', 'odp', 'key'],
        'archive' => ['zip', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2', 'xz', 'zst'],
        'image' => ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'bmp', 'heic', 'heif', 'avif', 'tif', 'tiff', 'ico'],
        'audio' => ['mp3', 'wav', 'm4a', 'ogg', 'oga', 'flac', 'aac', 'opus', 'wma'],
        'video' => ['mp4', 'webm', 'mov', 'mkv', 'avi', 'm4v', 'ogv'],
        'code' => ['js', 'ts', 'py', 'php', 'html', 'htm', 'css', 'json', 'xml', 'yml', 'yaml', 'toml', 'sh', 'sql', 'java', 'c', 'h', 'cpp', 'go', 'rs', 'rb', 'swift', 'kt'],
        'text' => ['txt', 'md', 'log', 'ini', 'cfg', 'conf'],
    ];
    $ext = preg_match('/\.([A-Za-z0-9]+)$/', $filename, $m) ? strtolower($m[1]) : '';
    foreach ($kinds as $kind => $extensions) {
        if (in_array($ext, $extensions, true)) {
            return $kind;
        }
    }
    return 'file';
}

// $asCards false (the setting off, said by the caller): the card is drawn as
// the plain link it stands for, as js/markdown-parser.js does in the app.
function sanitizeMarkdownAttachmentCard(array $matches, ?bool $asCards = null) {
    $href = html_entity_decode($matches[2], ENT_QUOTES, 'UTF-8');
    if (!preg_match('#^/api/v1/notes/\d+/attachments/[A-Za-z0-9_-]+$#', $href)) {
        return null;
    }
    $kind = in_array($matches[1], POZNOTE_ATTACHMENT_CARD_KINDS, true) ? $matches[1] : 'file';
    $name = html_entity_decode($matches[3], ENT_QUOTES, 'UTF-8');
    if ($asCards === false) {
        return '<p class="attachment-card-line-off"><a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8')
            . '" target="_blank" rel="noopener">' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</a></p>';
    }
    return '<div class="attachment-card-line"><a class="attachment-card attachment-card-' . $kind . '" href="'
        . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</a></div>';
}

function normalizeMarkdownImageBorderClass($borderClass) {
    return in_array($borderClass, ['img-with-border', 'img-with-border-no-padding'], true) ? $borderClass : '';
}

function getMarkdownImageBorderClassFromAttrBlock($attrs) {
    $attrText = is_string($attrs) ? $attrs : '';
    if (preg_match('/(^|\s)\.img-with-border-no-padding(?=\s|$)/', $attrText)) {
        return 'img-with-border-no-padding';
    }
    if (preg_match('/(^|\s)\.img-with-border(?=\s|$)/', $attrText)) {
        return 'img-with-border';
    }
    return '';
}

function getMarkdownImageWidthFromAttrBlock($attrs) {
    $attrText = is_string($attrs) ? $attrs : '';
    if (preg_match('/(?:^|\s)width\s*=\s*(\d+)(?=\s|$)/i', $attrText, $matches)) {
        return max(1, (int)$matches[1]);
    }
    return null;
}

function buildMarkdownImageTag($alt, $url, $title = '', $attrBlock = '') {
    $safeUrl = normalizeMarkdownUrlForAttribute($url, 'image');
    if ($safeUrl === '') {
        return '';
    }

    $attributes = [
        'src="' . htmlspecialchars($safeUrl, ENT_QUOTES, 'UTF-8') . '"',
        'alt="' . htmlspecialchars($alt, ENT_QUOTES, 'UTF-8') . '"'
    ];

    if ($title !== '') {
        $attributes[] = 'title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '"';
    }

    $borderClass = normalizeMarkdownImageBorderClass(getMarkdownImageBorderClassFromAttrBlock($attrBlock));
    if ($borderClass !== '') {
        $attributes[] = 'class="' . $borderClass . '"';
    }

    $imageWidth = getMarkdownImageWidthFromAttrBlock($attrBlock);
    if (!empty($imageWidth)) {
        $attributes[] = 'width="' . $imageWidth . '"';
        $attributes[] = 'style="width: ' . $imageWidth . 'px;"';
    }

    $attributes[] = 'loading="lazy"';
    $attributes[] = 'decoding="async"';

    return '<img ' . implode(' ', $attributes) . '>';
}

/**
 * $options['attachment_cards']: the "Attachment links as cards" setting of the
 * note's owner, for a page that shows the note as the app does (a public
 * share). true draws a link to an attachment alone on its line as a card,
 * false draws a written card as a plain link, absent leaves both as written.
 */
function parseMarkdown($text, array $options = []) {
    if (!$text) return '';
    // The parser's placeholders are made of NUL bytes ("\x00PIMG0\x00"): one
    // typed in the note itself must not stand for a protected element.
    $text = str_replace("\x00", '', (string)$text);
    $attachmentCards = array_key_exists('attachment_cards', $options) ? (bool)$options['attachment_cards'] : null;
    
    // STEP 1: Extract and protect code blocks from HTML escaping
    $protectedCodeBlocks = [];
    $codeBlockIndents = [];
    $codeBlockIndex = 0;
    
    $text = preg_replace_callback('/(^|\n)([ \t]*```([^\n]*)\n(?:(.*?)\n)?[ \t]*```)(?=\n|$)/s', function($matches) use (&$protectedCodeBlocks, &$codeBlockIndents, &$codeBlockIndex) {
        $lang = trim($matches[3]);
        $fenceIndent = substr($matches[2], 0, strspn($matches[2], " \t"));
        $code = markdownStripFenceIndent($matches[4] ?? '', $fenceIndent);
        $codeBlockIndents[$codeBlockIndex] = $fenceIndent;
        $placeholder = "\x00CODEBLOCK" . $codeBlockIndex . "\x00";
        
        if (strtolower($lang) === 'mermaid') {
            $protectedCodeBlocks[$codeBlockIndex] = renderMarkdownMermaidBlock($code);
        } else {
            if (markdownUsesPlainFormattingCodeBlockLanguage($lang)) {
                $escapedCode = renderMarkdownPlainCodeBlockContent($code);
                if ($lang === '') {
                    // A bare ``` has no badge and no line numbers, as in the app
                    $protectedCodeBlocks[$codeBlockIndex] = '<pre><code>' . $escapedCode . '</code></pre>';
                } else {
                    $escapedPlainLang = htmlspecialchars(markdownGetPlainCodeBlockDisplayLanguage($lang), ENT_QUOTES, 'UTF-8');
                    $protectedCodeBlocks[$codeBlockIndex] = '<pre data-language="' . $escapedPlainLang . '"><code data-language="' . $escapedPlainLang . '">' . $escapedCode . '</code></pre>';
                }
            } elseif ($lang !== '' && markdownUsesSyntaxHighlightLanguage($lang)) {
                // Escape HTML in code blocks so it displays as text
                $escapedCode = htmlspecialchars($code, ENT_QUOTES, 'UTF-8');
                $escapedLang = htmlspecialchars($lang, ENT_QUOTES, 'UTF-8');
                $protectedCodeBlocks[$codeBlockIndex] = '<pre data-language="' . $escapedLang . '"><code class="language-' . $escapedLang . '">' . $escapedCode . '</code></pre>';
            } else {
                // Escape HTML in code blocks so it displays as text
                $escapedCode = htmlspecialchars($code, ENT_QUOTES, 'UTF-8');
                $protectedCodeBlocks[$codeBlockIndex] = '<pre><code>' . $escapedCode . '</code></pre>';
            }
        }
        $codeBlockIndex++;
        return $matches[1] . $placeholder;
    }, $text);

    // Markdown source of each inline placeholder, so a task line can be handed
    // back as editable text (data-text) instead of leaking the NUL markers.
    $placeholderSources = [];

    $protectedInlineCode = [];
    $inlineCodeIndex = 0;
    // A span opens on a run of backticks and closes on the next run of the same
    // length, so a longer run can hold backticks: `` `code` ``. One space on each
    // side is dropped, which is what lets the content start or end with a backtick.
    $text = preg_replace_callback('/(?<![\\\\`])(`+)(?!`)([^\n]*?[^`\n])\1(?!`)/', function($matches) use (&$protectedInlineCode, &$inlineCodeIndex, &$placeholderSources) {
        $placeholder = "\x00RAWCODE" . $inlineCodeIndex . "\x00";
        $placeholderSources[$placeholder] = $matches[0];
        $code = $matches[2];
        if (strlen($code) > 2 && $code[0] === ' ' && substr($code, -1) === ' ' && trim($code) !== '') {
            $code = substr($code, 1, -1);
        }
        $protectedInlineCode[$inlineCodeIndex] = $code;
        $inlineCodeIndex++;
        return $placeholder;
    }, $text);
    
    // STEP 2: Extract and protect math equations (display mode: $$...$$)
    $protectedMathBlocks = [];
    $mathBlockIndex = 0;
    
    $text = preg_replace_callback('/(?<!\\\\)\$\$(.+?)(?<!\\\\)\$\$/s', function($matches) use (&$protectedMathBlocks, &$mathBlockIndex) {
        $math = trim($matches[1]);
        $placeholder = "\x00MATHBLOCK" . $mathBlockIndex . "\x00";
        $protectedMathBlocks[$mathBlockIndex] = $math;
        $mathBlockIndex++;
        return "\n" . $placeholder . "\n";
    }, $text);
    
    // STEP 3: Extract and protect inline math equations ($...$)
    $protectedMathInline = [];
    $mathInlineIndex = 0;
    
    // Only match $ if not preceded by \ or $ (to allow escaping and avoid matching $$)
    // and if not followed by a space (opening) and content doesn't end with a space (closing)
    // also ensures it's not followed by a digit to avoid matching currency like $10 and $20.
    // An escaped \$ never closes a formula (it cannot open one either, see the lookbehind).
    $text = preg_replace_callback('/(?<![\\\\$])\$(?!\\$)([^\s$](?:[^$]*?[^\s$\\\\])?)\$(?!\\d)/', function($matches) use (&$protectedMathInline, &$mathInlineIndex, &$placeholderSources) {
        $math = trim($matches[1]);
        $placeholder = "\x00MATHINLINE" . $mathInlineIndex . "\x00";
        $placeholderSources[$placeholder] = $matches[0];
        $protectedMathInline[$mathInlineIndex] = $math;
        $mathInlineIndex++;
        return $placeholder;
    }, $text);

    $protectedEscapes = [];
    $escapeIndex = 0;
    $text = protectMarkdownBackslashEscapes($text, $protectedEscapes, $escapeIndex);
    
    // STEP 4: Extract and protect images, links, and HTML elements from escaping
    $protectedElements = [];
    $protectedIndex = 0;

    // Block references: the marker becomes an anchor. Fenced and inline code
    // are placeholders by now, and an escaped \^ is text.
    $protectBlockId = function (string $id, string $source) use (&$protectedElements, &$protectedIndex, &$placeholderSources): string {
        $placeholder = "\x00PBLOCKID" . $protectedIndex . "\x00";
        $protectedElements[$protectedIndex] = markdownBlockAnchorHtml($id);
        $placeholderSources[$placeholder] = $source;
        $protectedIndex++;
        return $placeholder;
    };
    $text = preg_replace_callback(POZNOTE_MARKDOWN_BLOCK_ID_LINE, function ($matches) use ($protectBlockId) {
        return markdownIsBlockId($matches[1]) ? $protectBlockId($matches[1], $matches[0]) : $matches[0];
    }, $text) ?? $text;
    $text = preg_replace_callback(POZNOTE_MARKDOWN_BLOCK_ID_END, function ($matches) use ($protectBlockId) {
        if (!markdownIsBlockId($matches[2])) {
            return $matches[0];
        }
        return $matches[1] . $protectBlockId($matches[2], substr($matches[0], strlen($matches[1])));
    }, $text) ?? $text;

    // "Attachment links as cards" on: a plain link to an attachment alone on
    // its line is drawn as a card too, the source keeping its link. One in a
    // sentence stays a link.
    if ($attachmentCards === true) {
        $text = preg_replace_callback(POZNOTE_MARKDOWN_ATTACHMENT_LINK_LINE, function($matches) use (&$protectedElements, &$protectedIndex, $protectedEscapes) {
            // Its backslash escapes are placeholders by now, HTML once restored
            $label = html_entity_decode(restoreMarkdownBackslashEscapes($matches[1], $protectedEscapes), ENT_QUOTES, 'UTF-8');
            $card = sanitizeMarkdownAttachmentCard(['', poznoteAttachmentCardKind($label), $matches[2], htmlspecialchars($label, ENT_QUOTES, 'UTF-8')]);
            if ($card === null) {
                return $matches[0];
            }
            $placeholder = "\x00PATTCARD" . $protectedIndex . "\x00";
            $protectedElements[$protectedIndex] = $card;
            $protectedIndex++;
            return "\n" . $placeholder . "\n";
        }, $text);
    }
    
    // Protect images first: ![alt](url "title") with optional {.img-with-border width=320} attributes
    $text = preg_replace_callback('/!\[(' . MARKDOWN_LINK_TEXT_PATTERN . ')\]\((' . MARKDOWN_LINK_URL_PATTERN . ')(?:\s+"([^"]+)")?\)(?:\{((?=[^}]*(?:\.img-with-border(?:-no-padding)?(?=\s|})|\bwidth\s*=))[^}]*)\})?/', function($matches) use (&$protectedElements, &$protectedIndex, &$placeholderSources) {
        $alt = $matches[1];
        $url = $matches[2];
        $title = isset($matches[3]) ? $matches[3] : '';
        $attrBlock = isset($matches[4]) ? $matches[4] : '';
        $placeholder = "\x00PIMG" . $protectedIndex . "\x00";
        $imgTag = buildMarkdownImageTag($alt, $url, $title, $attrBlock);
        if ($imgTag === '') {
            return $matches[0];
        }
        $protectedElements[$protectedIndex] = $imgTag;
        $placeholderSources[$placeholder] = $matches[0];
        $protectedIndex++;
        return $placeholder;
    }, $text);
    
    // Protect links [text](url "title"), the address also written <url>
    $text = preg_replace_callback('/\[((?!\])' . MARKDOWN_LINK_TEXT_PATTERN . ')\]\((?:<([^<>\n]*)>|(' . MARKDOWN_LINK_URL_PATTERN . '))(?:\s+"([^"]+)")?\)/', function($matches) use (&$protectedElements, &$protectedIndex, &$placeholderSources, $protectedEscapes) {
        $linkText = $matches[1];
        $url = (isset($matches[3]) && $matches[3] !== '') ? $matches[3] : $matches[2];
        $title = isset($matches[4]) ? $matches[4] : '';

        // "\(" and "\)" were set aside above; in an address they stand for
        // the character itself.
        $url = preg_replace_callback('/\x00MDESC(\d+)\x00/', function($escape) use ($protectedEscapes) {
            $index = (int)$escape[1];
            return isset($protectedEscapes[$index])
                ? html_entity_decode($protectedEscapes[$index], ENT_QUOTES, 'UTF-8')
                : $escape[0];
        }, $url);
        $safeUrl = normalizeMarkdownUrlForAttribute($url, 'link');
        if ($safeUrl === '') {
            return $matches[0];
        }
        $placeholder = "\x00PLNK" . $protectedIndex . "\x00";
        $href = htmlspecialchars($safeUrl, ENT_QUOTES, 'UTF-8');
        $titleAttr = $title ? ' title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '"' : '';
        $internalNoteId = markdownInternalNoteId($safeUrl);
        if ($internalNoteId !== null) {
            // An internal link keeps target="_blank", unlike the editor's own
            // preview: inside a note every anchor click is taken over by
            // setupLinkClickHandling() (js/events-rte-fields.js), which opens
            // the note in the app whatever the target says, while on a public
            // share nothing takes the click over and a visitor sent to
            // index.php in the same tab would lose the page they were reading.
            $linkTag = '<a href="' . $href . '" class="note-internal-link" data-note-id="' . $internalNoteId . '" data-note-reference="true"' . $titleAttr . ' target="_blank" rel="noopener">' . renderMarkdownLinkText($linkText) . '</a>';
        } elseif (markdownInternalFolderId($safeUrl) !== null) {
            // A folder link, same target rule as a note link above
            $linkTag = '<a href="' . $href . '" class="folder-internal-link"' . $titleAttr . ' target="_blank" rel="noopener">' . renderMarkdownLinkText($linkText) . '</a>';
        } else {
            $linkTag = '<a href="' . $href . '"' . $titleAttr . ' target="_blank" rel="noopener">' . renderMarkdownLinkText($linkText) . '</a>';
        }
        $protectedElements[$protectedIndex] = $linkTag;
        $placeholderSources[$placeholder] = $matches[0];
        $protectedIndex++;
        return $placeholder;
    }, $text);

    // Protect Poznote-generated Excalidraw containers as safe block HTML.
    $text = preg_replace_callback('#<div\b(?=[^>]*\bclass\s*=\s*(["\'])[^"\']*\bexcalidraw-container\b[^"\']*\1)[^>]*>[\s\S]*?</div>#i', function($matches) use (&$protectedElements, &$protectedIndex) {
        $placeholder = "\x00PEXCALIDRAW" . $protectedIndex . "\x00";
        $protectedElements[$protectedIndex] = sanitizeMarkdownExcalidrawContainer($matches[0]);
        $protectedIndex++;
        return "\n" . $placeholder . "\n";
    }, $text);

    // Protect embedded task-list markers as safe block HTML (rendered as the
    // fallback link server-side; the app hydrates them into widgets)
    $text = preg_replace_callback('#<div\b(?=[^>]*\bdata-task-embed\s*=\s*(["\'])\d+\1)[^>]*>[\s\S]*?</div>#i', function($matches) use (&$protectedElements, &$protectedIndex) {
        $placeholder = "\x00PTASKEMBED" . $protectedIndex . "\x00";
        $protectedElements[$protectedIndex] = sanitizeMarkdownTaskListEmbed($matches[0]);
        $protectedIndex++;
        return "\n" . $placeholder . "\n";
    }, $text);

    // Embedded notes (discussion 1853), a block of their own like a card; a
    // line that is not one stays where it is, and is escaped as text
    $protectNoteEmbed = function (string $match, ?string $html) use (&$protectedElements, &$protectedIndex): string {
        if ($html === null) {
            return $match;
        }
        $placeholder = "\x00PNOTEEMBED" . $protectedIndex . "\x00";
        $protectedElements[$protectedIndex] = $html;
        $protectedIndex++;
        return "\n" . $placeholder . "\n";
    };
    $text = preg_replace_callback(POZNOTE_MARKDOWN_NOTE_EMBED_LINE, function ($matches) use ($protectNoteEmbed) {
        return $protectNoteEmbed($matches[0], sanitizeMarkdownNoteEmbed($matches[0]));
    }, $text);
    $text = preg_replace_callback(POZNOTE_MARKDOWN_NOTE_EMBED_WIKI_LINE, function ($matches) use ($protectNoteEmbed) {
        return $protectNoteEmbed($matches[0], markdownNoteEmbedFromWikiLine($matches[1], $matches[2] ?? ''));
    }, $text);

    // Attachment cards, block HTML of their own (sanitizeMarkdownAttachmentCard())
    $text = preg_replace_callback(POZNOTE_MARKDOWN_ATTACHMENT_CARD_LINE, function($matches) use (&$protectedElements, &$protectedIndex, $attachmentCards) {
        $card = sanitizeMarkdownAttachmentCard($matches, $attachmentCards);
        // Not an attachment: the line stays, and is escaped as text
        if ($card === null) {
            return $matches[0];
        }
        $placeholder = "\x00PATTCARD" . $protectedIndex . "\x00";
        $protectedElements[$protectedIndex] = $card;
        $protectedIndex++;
        return "\n" . $placeholder . "\n";
    }, $text);
    
    // Protect inline span tags with style attributes (for colors, backgrounds, etc.)
    // Match: <span style="...">content</span>
    // Only the opening/closing tags are protected: the inner content is left in the
    // stream so nested markdown (links, bold, ...) still gets parsed. Escaping the
    // content here would emit already-protected placeholders (PLNK0) as literal text.
    // Innermost first, and again until none is left: a span holding another
    // span (a colour around a coloured word) only matches once the inner one
    // is placeholders, and a single pass left the outer one as escaped text.
    $spanTagPattern = '/<span\s+style="([^"]+)">((?:(?!<\/?span\b).)*)<\/span>/is';
    for ($spanPass = 0; $spanPass < 16 && preg_match($spanTagPattern, $text); $spanPass++) {
        $text = preg_replace_callback($spanTagPattern, function($matches) use (&$protectedElements, &$protectedIndex, &$placeholderSources) {
            $openTag = '<span style="' . htmlspecialchars($matches[1], ENT_QUOTES, 'UTF-8') . '">';
            $openTagSource = substr($matches[0], 0, strpos($matches[0], '>') + 1);
            $content = $matches[2];

            // The tag's source is kept, for an indented code block or a task
            // text that shows it as typed (as in js/markdown-parser.js)
            $protect = function($html, $source) use (&$protectedElements, &$protectedIndex, &$placeholderSources) {
                $placeholder = "\x00PSPAN" . $protectedIndex . "\x00";
                $protectedElements[$protectedIndex] = $html;
                $protectedIndex++;
                $placeholderSources[$placeholder] = $source;
                return $placeholder;
            };

            // A span whose content spans several markdown blocks must be closed and
            // reopened around each blank line, otherwise the paragraph builder emits
            // the opening and closing tags in different <p> elements and the browser
            // auto-closes the span at the first block boundary.
            $blocks = preg_split('/(\R[ \t]*\R)/', $content, -1, PREG_SPLIT_DELIM_CAPTURE);
            $result = '';
            foreach ($blocks as $i => $block) {
                if ($i % 2 === 1) {
                    $result .= $block; // the blank-line separator itself
                    continue;
                }
                if ($block === '') {
                    continue;
                }
                $result .= $protect($openTag, $openTagSource) . $block . $protect('</span>', '</span>');
            }

            return $result;
        }, $text);
    }

    // Protect details, summary, br, and underline tags
    $passthroughSource = $text;
    $text = preg_replace_callback('/<(details|summary|br|u)(?=[\s\/>])([^>]*)>/i', function($matches) use (&$protectedElements, &$protectedIndex, &$placeholderSources, $passthroughSource) {
        $tag = strtolower($matches[1][0]);
        $attrs = $matches[2][0];
        $placeholder = "\x00PTAG" . $protectedIndex . "\x00";
        $placeholderSources[$placeholder] = $matches[0][0];
        if ($tag === 'br') {
            $protectedElements[$protectedIndex] = '<br>';
        } else {
            // Attribute allow-list: raw HTML in Markdown must never carry
            // inline event handlers into the rendered preview.
            $tagHtml = '<' . $tag . sanitizeMarkdownPassthroughTagAttrs($tag, $attrs) . '>';
            if ($tag === 'details') {
                $tagHtml = markdownToggleClassed($tagHtml, 'toggle-block', 'callout');
                $after = substr($passthroughSource, $matches[0][1] + strlen($matches[0][0]));
                if (!preg_match('/^\s*<summary(?=[\s\/>])/i', $after)) {
                    $tagHtml .= markdownToggleDefaultSummary();
                }
            } elseif ($tag === 'summary') {
                $tagHtml = markdownToggleClassed($tagHtml, 'toggle-header', 'callout-title');
            }
            $protectedElements[$protectedIndex] = $tagHtml;
        }
        $protectedIndex++;
        return $placeholder;
    }, $text, -1, $passthroughCount, PREG_OFFSET_CAPTURE);

    $text = preg_replace_callback('/<\/(details|summary|u)>/i', function($matches) use (&$protectedElements, &$protectedIndex, &$placeholderSources) {
        $tag = $matches[1];
        $placeholder = "\x00PTAG" . $protectedIndex . "\x00";
        $placeholderSources[$placeholder] = $matches[0];
        $protectedElements[$protectedIndex] = '</' . $tag . '>';
        $protectedIndex++;
        return $placeholder;
    }, $text);

    $protectIframeTag = function($attrs, $original) use (&$protectedElements, &$protectedIndex) {
        $attrs = html_entity_decode($attrs, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Shared allow-list rebuild (functions.php): strict host match on src
        // against the enabled embed providers (lib/embed-providers.php) or
        // Poznote's local audio player, and only safe attributes re-emitted
        // with re-encoded values.
        $iframeTag = poznoteRebuildMediaTag('iframe', $attrs);
        if ($iframeTag === null) {
            // Not an allowed host: the notice goes where the frame would have
            // been (lib/embed-providers.php). Without it the reader is left
            // with the escaped source of the tag, which explains nothing.
            $blockedSrc = '';
            if (preg_match('/\\bsrc\\s*=\\s*["\']([^"\']*)["\']/i', $attrs, $srcMatch) === 1) {
                $blockedSrc = $srcMatch[1];
            }
            if ($blockedSrc === '' || !function_exists('poznoteBlockedEmbedNoticeHtml')) {
                return $original;
            }

            $placeholder = "\x00PIFRAME" . $protectedIndex . "\x00";
            $protectedElements[$protectedIndex] = poznoteBlockedEmbedNoticeHtml(
                $blockedSrc,
                null,
                html_entity_decode($original, ENT_QUOTES | ENT_HTML5, 'UTF-8')
            );
            $protectedIndex++;
            return $placeholder;
        }

        $placeholder = "\x00PIFRAME" . $protectedIndex . "\x00";
        $protectedElements[$protectedIndex] = $iframeTag;
        $protectedIndex++;
        return $placeholder;
    };

    // Protect iframe tags (the enabled embed providers, and Poznote's own
    // audio player).
    $text = preg_replace_callback('/<iframe\s+([^>]+)>\s*<\/iframe>/is', function($matches) use ($protectIframeTag) {
        return $protectIframeTag($matches[1], $matches[0]);
    }, $text);

    // Some saved/draft Markdown content can contain escaped media HTML.
    // Decode only validated iframe tags; everything else remains escaped below.
    $text = preg_replace_callback('/&lt;iframe\s+([\s\S]*?)&gt;\s*&lt;\/iframe&gt;/i', function($matches) use ($protectIframeTag) {
        return $protectIframeTag($matches[1], $matches[0]);
    }, $text);

    // Protect video tags (for MP4 embeds and other video formats)
    $text = preg_replace_callback('/<video\s+([^>]*)>\s*<\/video>/is', function($matches) use (&$protectedElements, &$protectedIndex) {
        $attrs = $matches[1];
        if (!markdownMediaSourceAllowed($attrs)) {
            return $matches[0];
        }
        $placeholder = "\x00PVIDEO" . $protectedIndex . "\x00";
        
        $allowedAttrs = ['src', 'width', 'height', 'preload', 'poster', 'class', 'style', 'controls', 'muted', 'playsinline', 'loop', 'autoplay'];
        $booleanAttrs = ['controls', 'muted', 'playsinline', 'loop', 'autoplay'];
        $safeAttrsString = sanitizeAttributes($attrs, $allowedAttrs, $booleanAttrs);
        
        $videoTag = '<video ' . $safeAttrsString . '></video>';
        $protectedElements[$protectedIndex] = $videoTag;
        $protectedIndex++;
        return $placeholder;
    }, $text);

    // Protect audio tags (for MP3, WAV, and other audio formats)
    $text = preg_replace_callback('/<audio\s+([^>]*)>\s*<\/audio>/is', function($matches) use (&$protectedElements, &$protectedIndex) {
        $attrs = $matches[1];
        if (!markdownMediaSourceAllowed($attrs)) {
            return $matches[0];
        }
        $placeholder = "\x00PAUDIO" . $protectedIndex . "\x00";

        $allowedAttrs = ['src', 'preload', 'class', 'style', 'controls', 'muted', 'loop', 'autoplay'];
        $booleanAttrs = ['controls', 'muted', 'loop', 'autoplay'];
        $safeAttrsString = sanitizeAttributes($attrs, $allowedAttrs, $booleanAttrs);

        $audioTag = '<audio ' . $safeAttrsString . '></audio>';
        $protectedElements[$protectedIndex] = $audioTag;
        $protectedIndex++;
        return $placeholder;
    }, $text);
    
    // No placeholder may come back inside an attribute of a protected
    // element: it stands for its escaped Markdown there instead
    // (markdownNeutralizeTagPlaceholders(), GHSA-x48q-93v5-66f2).
    $resolveAttributePlaceholder = function (string $placeholder) use (&$placeholderSources, &$protectedEscapes): string {
        if (preg_match('/^\x00MDESC(\d+)\x00$/', $placeholder, $escapeMatch)) {
            return $protectedEscapes[(int)$escapeMatch[1]] ?? '';
        }
        if (array_key_exists($placeholder, $placeholderSources)) {
            return htmlspecialchars((string)$placeholderSources[$placeholder], ENT_QUOTES, 'UTF-8');
        }
        return '';
    };
    foreach ($protectedElements as $elementIndex => $elementHtml) {
        if (is_string($elementHtml)) {
            $protectedElements[$elementIndex] = markdownNeutralizeTagPlaceholders($elementHtml, $resolveAttributePlaceholder);
        }
    }

    // STEP 5: Escape HTML to prevent XSS attacks
    $html = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    
    // Unescape escaped dollar signs after HTML escaping
    $html = str_replace('\\$', '$', $html);
    
    // STEP 6: Process inline markdown styles (bold, italic, code, etc.)
    // This helper applies inline formatting after HTML escaping
    $applyInlineStyles = function($text) use (&$protectedElements, &$protectedMathInline, &$protectedInlineCode) {
        // Protect inline code from other formatting
        $protectedCode = [];
        $codeIndex = 0;
        $text = preg_replace_callback('/`([^`]+)`/', function($matches) use (&$protectedCode, &$codeIndex) {
            $placeholder = "\x00CODE" . $codeIndex . "\x00";
            $protectedCode[$codeIndex] = '<code>' . $matches[1] . '</code>';
            $codeIndex++;
            return $placeholder;
        }, $text);
        
        // A bare address becomes a link, and is set aside until the end: the
        // "*" and "_" an address can hold (a Teams or SharePoint link) are
        // part of it, not emphasis, and the passes below would otherwise cut
        // the link in two with an <em>. Same in js/markdown-parser.js.
        $protectedUrls = [];

        // Auto-link URLs in angle brackets: <https://example.com>
        $text = preg_replace_callback('/&lt;(https?:\/\/(?:(?!&lt;|&gt;)[^\s\x00])+)&gt;/', function($matches) use (&$protectedUrls) {
            $protectedUrls[] = '<a href="' . $matches[1] . '" target="_blank" rel="noopener">' . $matches[1] . '</a>';
            return "\x00URL" . (count($protectedUrls) - 1) . "\x00";
        }, $text);

        // Auto-link plain URLs like GitHub-style markdown behavior
        // (an address stops at a placeholder and at an escaped < or >:
        // swallowing a protected span put its tag inside href="…", whose
        // quote then let the span's style write attributes of the link)
        // A paragraph's lines are joined with <br> before this runs, so an
        // address that opens a line follows a <br>, not a space or ^
        $text = preg_replace_callback('/((?:^|[\s(]|<br>)[*_~]*)((?:https?:\/\/)(?:(?!&lt;|&gt;)[^\s<\x00])+)/m', function($matches) use (&$protectedUrls) {
            $prefix = $matches[1];
            $url = $matches[2];
            // (the emphasis markers closing a format right behind the address
            // are not part of it: "**see https://x.y**")
            [$url, $trailing] = splitMarkdownAutolinkTrailing($url);

            if ($url === '') {
                return $matches[0];
            }

            // (the text is already escaped here: "&" is "&amp;", which a
            // second escape showed as "&amp;" in the page)
            $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8', false);
            $protectedUrls[] = '<a href="' . $safeUrl . '" target="_blank" rel="noopener">' . $safeUrl . '</a>';
            return $prefix . "\x00URL" . (count($protectedUrls) - 1) . "\x00" . $trailing;
        }, $text);
        
        $text = applyMarkdownInlineEmphasis($text);

        // The addresses set aside above, as links
        $text = preg_replace_callback('/\x00URL(\d+)\x00/', function($matches) use ($protectedUrls) {
            $index = (int)$matches[1];
            return isset($protectedUrls[$index]) ? $protectedUrls[$index] : $matches[0];
        }, $text);

        // Support for <br> (already protected in STEP 4, this ensures literal <br> or <br/> works)
        $text = str_replace(['&lt;br&gt;', '&lt;br/&gt;', '&lt;br /&gt;'], '<br>', $text);
        
        // Restore protected code elements
        $text = preg_replace_callback('/\x00CODE(\d+)\x00/', function($matches) use ($protectedCode) {
            $index = (int)$matches[1];
            return isset($protectedCode[$index]) ? $protectedCode[$index] : $matches[0];
        }, $text);

        $text = preg_replace_callback('/\x00RAWCODE(\d+)\x00/', function($matches) use ($protectedInlineCode) {
            $index = (int)$matches[1];
            return isset($protectedInlineCode[$index]) ? '<code>' . htmlspecialchars($protectedInlineCode[$index], ENT_QUOTES, 'UTF-8') . '</code>' : $matches[0];
        }, $text);
        
        // Restore protected inline math elements
        $text = preg_replace_callback('/\x00MATHINLINE(\d+)\x00/', function($matches) use ($protectedMathInline) {
            $index = (int)$matches[1];
            if (isset($protectedMathInline[$index])) {
                $mathContent = $protectedMathInline[$index];
                return '<span class="math-inline" data-math="' . htmlspecialchars($mathContent, ENT_QUOTES, 'UTF-8') . '"></span>';
            }
            return $matches[0];
        }, $text);
        
        // Restore protected elements (images, links, spans, tags, iframes, videos, audio, and Excalidraw).
        // A link around an image ([![alt](src)](url)) holds the image's placeholder
        // in its text, so the restore runs again until nothing nested is left
        // (as js/markdown-parser.js has always done: the single pass here left
        // the raw placeholder in the link, and the image was lost).
        for ($pass = 0; $pass < 3; $pass++) {
            $restored = preg_replace_callback('/\x00P(IMG|LNK|SPAN|TAG|IFRAME|VIDEO|AUDIO|EXCALIDRAW|BLOCKID)(\d+)\x00/', function($matches) use ($protectedElements) {
                $index = (int)$matches[2];
                return isset($protectedElements[$index]) ? $protectedElements[$index] : $matches[0];
            }, $text);
            if ($restored === null || $restored === $text) {
                break;
            }
            $text = $restored;
        }

        $text = preg_replace_callback('/\x00RAWCODE(\d+)\x00/', function($matches) use ($protectedInlineCode) {
            $index = (int)$matches[1];
            return isset($protectedInlineCode[$index]) ? '<code>' . htmlspecialchars($protectedInlineCode[$index], ENT_QUOTES, 'UTF-8') . '</code>' : $matches[0];
        }, $text);
        
        return $text;
    };

    // Render the collected lines of a blockquote/callout body: heading and
    // horizontal-rule lines become real <h1>-<h6>/<hr> elements, everything
    // else keeps the historical inline-styles-joined-by-<br> behavior. Blank
    // lines adjacent to those blocks are dropped since the block provides its
    // own spacing.
    // A run of list lines inside a quote or a callout body (js/markdown-parser.js
    // has the same): nested by indentation, with the start number of an
    // ordered list and the box of a task. The boxes are disabled, having no
    // data-line to write back to. Before 7.0 a rich-text callout could hold a
    // list, and the conversion writes it as "> - item".
    $renderQuoteList = function(array $listLines) use ($applyInlineStyles) {
        $html = '';
        $stack = [];
        foreach ($listLines as $line) {
            if (!preg_match('/^(\s*)([-*+]|(\d{1,9}(?:\.\d{1,9})*)[.)]|[a-zA-Z][.)]|[ivxlcdm]{2,8}[.)]|[IVXLCDM]{2,8}[.)])(?:\s+(?:\[([ xX])\]\s+)?(.*))?$/', $line, $m)) {
                // Text further in than an item goes on with it, on a new line
                $textIndent = strlen(str_replace("\t", '    ', substr($line, 0, strspn($line, " \t"))));
                while (count($stack) > 1 && $textIndent <= $stack[count($stack) - 1]['indent']) {
                    $html .= '</li></' . array_pop($stack)['tag'] . '>';
                }
                if ($stack) {
                    $html .= '<br>' . $applyInlineStyles(trim($line));
                }
                continue;
            }
            $indent = strlen(str_replace("\t", '    ', $m[1]));
            while ($stack && $indent < $stack[count($stack) - 1]['indent']) {
                $html .= '</li></' . array_pop($stack)['tag'] . '>';
            }
            $top = $stack ? $stack[count($stack) - 1] : null;
            $type = ($m[3] ?? '') !== '' ? 'number'
                : markdownListMarkerType($m[2], ($top && $indent === $top['indent']) ? $top['type'] : null);
            if ($type === null) {
                // "c." that cannot start a list: text of the item above
                if ($top) {
                    $html .= ' ' . $applyInlineStyles(trim($line));
                }
                continue;
            }
            $tag = $type === 'bullet' ? 'ul' : 'ol';
            $task = isset($m[4]) && $m[4] !== '';
            $content = $m[5] ?? '';
            if ($top && $indent === $top['indent'] && $type !== $top['type']) {
                $html .= '</li></' . array_pop($stack)['tag'] . '>';
                $top = $stack ? $stack[count($stack) - 1] : null;
            }
            if ($top && $indent === $top['indent']) {
                $html .= '</li>';
            } else {
                if ($tag === 'ol') {
                    $html .= markdownOrderedListOpenTag($type === 'number' ? markdownOrderedListStart($m[3]) : null, $type, markdownListDelim($m[2]));
                } else {
                    $html .= $task ? '<ul class="task-list">' : '<ul>';
                }
                $stack[] = ['indent' => $indent, 'tag' => $tag, 'type' => $type];
            }
            if ($task) {
                $html .= '<li class="task-list-item"><input type="checkbox" class="markdown-task-checkbox" disabled' . (strtolower($m[4]) === 'x' ? ' checked' : '') . '> <span class="task-text">' . $applyInlineStyles($content) . '</span>';
            } else {
                $html .= '<li>' . (trim($content) === '' ? MARKDOWN_EMPTY_LIST_ITEM_HTML : $applyInlineStyles($content));
            }
        }
        while ($stack) {
            $html .= '</li></' . array_pop($stack)['tag'] . '>';
        }
        return $html;
    };

    $renderQuoteLines = function($quoteLines) use ($applyInlineStyles, $renderQuoteList, &$renderQuoteLines) {
        $quoteLines = array_values($quoteLines);
        $htmlParts = [];
        $textRun = [];
        $skipBlankAfterBlock = false;
        $flushRun = function() use (&$textRun, &$htmlParts, $applyInlineStyles) {
            if (count($textRun) > 0) {
                $htmlParts[] = implode('<br>', array_map($applyInlineStyles, $textRun));
                $textRun = [];
            }
        };
        $trimTrailingBlanks = function() use (&$textRun) {
            while (count($textRun) > 0 && trim($textRun[count($textRun) - 1]) === '') {
                array_pop($textRun);
            }
        };
        $count = count($quoteLines);
        for ($qi = 0; $qi < $count; $qi++) {
            $ql = $quoteLines[$qi];
            if (preg_match('/^\s*(?:&gt;|>)/', $ql)) {
                // A quote inside the quote ("> > text")
                $nested = [];
                while ($qi < $count && preg_match('/^\s*(?:&gt;|>)[ \t]?(.*)$/', $quoteLines[$qi], $nm)) {
                    $nested[] = $nm[1];
                    $qi++;
                }
                $qi--;
                $trimTrailingBlanks();
                $flushRun();
                $htmlParts[] = '<blockquote>' . $renderQuoteLines($nested) . '</blockquote>';
                $skipBlankAfterBlock = true;
            } elseif (preg_match('/^\s*(?:[-*+]|\d{1,9}(?:\.\d{1,9})*[.)])\s+\S/', $ql) || preg_match(MARKDOWN_LETTERED_LIST_START_PATTERN, $ql)
                || ((preg_match('/^\s*(?:[-*+]|\d{1,9}(?:\.\d{1,9})*[.)])\s*$/', $ql) || preg_match(MARKDOWN_EMPTY_LETTERED_LIST_START_PATTERN, $ql)) && (count($textRun) === 0 || trim($textRun[count($textRun) - 1]) === ''))) {
                // (an empty item starts one too, but not right under text.)
                // A lettered or roman item starts a run at a, A, i or I only,
                // and continues one at any letter
                $items = [];
                $listIndent = strlen(str_replace("\t", '    ', substr($ql, 0, strspn($ql, " \t"))));
                $continuesItem = fn(string $l): bool => preg_match('/^\s+(?!&gt;|>)\S/', $l) === 1
                    && strlen(str_replace("\t", '    ', substr($l, 0, strspn($l, " \t")))) > $listIndent;
                while ($qi < $count && ($continuesItem($quoteLines[$qi]) || preg_match('/^\s*(?:[-*+]|\d{1,9}(?:\.\d{1,9})*[.)]|[a-zA-Z][.)]|[ivxlcdm]{2,8}[.)]|[IVXLCDM]{2,8}[.)])(?:\s+\S|\s*$)/', $quoteLines[$qi]))) {
                    $items[] = $quoteLines[$qi];
                    $qi++;
                }
                $qi--;
                $trimTrailingBlanks();
                $flushRun();
                $htmlParts[] = $renderQuoteList($items);
                $skipBlankAfterBlock = true;
            } elseif (preg_match('/^(#{1,6})\s+(.+)$/', $ql, $hm)) {
                $trimTrailingBlanks();
                $flushRun();
                $level = strlen($hm[1]);
                $htmlParts[] = '<h' . $level . '>' . $applyInlineStyles($hm[2]) . '</h' . $level . '>';
                $skipBlankAfterBlock = true;
            } elseif (preg_match('/^\s*(\*{3,}|-{3,}|_{3,})\s*$/', $ql)) {
                $trimTrailingBlanks();
                $flushRun();
                $htmlParts[] = '<hr>';
                $skipBlankAfterBlock = true;
            } elseif ($skipBlankAfterBlock && trim($ql) === '') {
                continue;
            } else {
                $skipBlankAfterBlock = false;
                $textRun[] = $ql;
            }
        }
        $flushRun();
        return implode('', $htmlParts);
    };

    // An indented code block shows its source as typed: the placeholders of
    // links, images, inline code... go back to their (escaped) Markdown, as
    // restorePlaceholderSources() does in js/markdown-parser.js, and a "\*"
    // keeps its backslash. A NUL byte left in the markup would truncate the
    // page in DOMDocument, so whatever has no source is dropped.
    $restorePlaceholderSources = function (string $escapedText) use (&$placeholderSources, &$protectedEscapes): string {
        $output = $escapedText;
        for ($pass = 0; $pass < 5; $pass++) {
            $changed = false;
            $output = preg_replace_callback('/\x00[A-Z]+\d+\x00/', function ($match) use (&$placeholderSources, &$changed) {
                if (!array_key_exists($match[0], $placeholderSources)) {
                    return $match[0];
                }
                $changed = true;
                return htmlspecialchars($placeholderSources[$match[0]], ENT_QUOTES, 'UTF-8');
            }, $output);
            if (!$changed) {
                break;
            }
        }
        $output = preg_replace_callback('/\x00MDESC(\d+)\x00/', function ($match) use (&$protectedEscapes) {
            $index = (int)$match[1];
            return isset($protectedEscapes[$index]) ? '\\' . $protectedEscapes[$index] : '';
        }, $output);
        return preg_replace('/\x00[A-Z]+\d+\x00/', '', $output);
    };

    // STEP 7: Process block-level elements (headers, lists, tables, etc.)
    $lines = explode("\n", $html);
    $result = [];
    // Widths read on the line above the table being rendered
    $pendingColumnWidths = null;
    $currentParagraph = [];
    $textUnderList = false; // no empty line since the last list ended
    $paragraphStartLine = -1;
    
    // Helper: Flush accumulated paragraph lines into a <p> tag
    $flushParagraph = function() use (&$currentParagraph, &$result, &$paragraphStartLine, $applyInlineStyles) {
        if (count($currentParagraph) > 0) {
            // GitHub Flavored Markdown: single line breaks become <br>
            $processedLines = [];
            for ($i = 0; $i < count($currentParagraph); $i++) {
                $line = $currentParagraph[$i];
                if ($i < count($currentParagraph) - 1) {
                    // Check if line ends with 2+ spaces (manual line break)
                    if (preg_match('/\s{2,}$/', $line)) {
                        $processedLines[] = preg_replace('/\s{2,}$/', '', $line) . '<br>';
                    } else {
                        // Normal line: add <br> for GFM compatibility
                        $processedLines[] = $line . '<br>';
                    }
                } else {
                    // Last line in paragraph: no <br> needed
                    $processedLines[] = $line;
                }
            }
            // The source line under a block copied from a Git repository
            // (js/git-file.js), alone in its paragraph
            $gitSource = count($currentParagraph) === 1 && preg_match('/^\*Git: \S.*\*\s*$/', trim($currentParagraph[0])) === 1;
            $para = implode('', $processedLines);
            $para = $applyInlineStyles($para);
            $result[] = '<p data-line="' . $paragraphStartLine . '"' . ($gitSource ? ' class="git-file-source"' : '') . '>' . $para . '</p>';
            $currentParagraph = [];
            $paragraphStartLine = -1;
        }
    };
    
    for ($i = 0; $i < count($lines); $i++) {
        $line = $lines[$i];

        // Indented code blocks: lines starting with 4 spaces or a tab (#1110).
        // As in CommonMark and the editor, such a line right under a line of
        // a paragraph cannot start one (#1876): it goes through the rules
        // below like any other line, so it is a list item or more text of the
        // paragraph. Right under the code block of a list item the indentation
        // is counted from the fence. Same in js/markdown-parser.js.
        $ownIndent = $i > 0 && preg_match('/^\x00CODEBLOCK(\d+)\x00$/', $lines[$i - 1], $matches)
            ? markdownStripFenceIndent($line, $codeBlockIndents[(int)$matches[1]] ?? '') : $line;
        if (count($currentParagraph) === 0 && preg_match('/^(    |\t)/', $line) && preg_match('/^(    |\t)/', $ownIndent)) {
            $flushParagraph();
            $indentedStartLine = $i;
            $indentedLines = [];
            while ($i < count($lines) && (preg_match('/^(    |\t)/', $lines[$i]) || trim($lines[$i]) === '')) {
                $indentedLines[] = preg_replace('/^(    |\t)/', '', $lines[$i]);
                $i++;
            }
            while (count($indentedLines) > 0 && trim(end($indentedLines)) === '') {
                array_pop($indentedLines);
            }
            $i--; // The for loop will increment
            $result[] = '<pre class="indented-pre" data-line="' . $indentedStartLine . '">'
                . $restorePlaceholderSources(implode("\n", $indentedLines)) . '</pre>';
            continue;
        }

        // "^id" alone on its line: it names the block above, and takes no
        // room of its own (lib/note-embed.php reads it)
        if (preg_match('/^\s*\x00PBLOCKID(\d+)\x00\s*$/', $line, $matches)
            && preg_match('/data-block-id="([^"]*)"/', $protectedElements[(int)$matches[1]] ?? '', $idMatch)) {
            $flushParagraph();
            $result[] = '<div class="md-block-id-line" data-block-id="' . $idMatch[1] . '" data-line="' . $i . '" hidden></div>';
            continue;
        }

        if (preg_match('/^\s*\x00PEXCALIDRAW(\d+)\x00\s*$/', $line, $matches)) {
            $flushParagraph();
            $index = (int)$matches[1];
            $result[] = isset($protectedElements[$index]) ? $protectedElements[$index] : $line;
            continue;
        }

        if (preg_match('/^\s*\x00P(?:TASKEMBED|ATTCARD|NOTEEMBED)(\d+)\x00\s*$/', $line, $matches)) {
            $flushParagraph();
            $index = (int)$matches[1];
            $result[] = isset($protectedElements[$index]) ? $protectedElements[$index] : $line;
            continue;
        }

        // A line that is only an embedded player (iframe, video, audio) is a
        // block of its own, even right under or over a line of text (a dropped
        // audio file is written with no blank line around it): inside a
        // paragraph, the <br> after a block element draws an empty line.
        // Same markup as the player between two blank lines.
        if (preg_match('/^\s*\x00P(?:IFRAME|VIDEO|AUDIO)\d+\x00\s*$/', $line)) {
            $flushParagraph();
            $result[] = '<p data-line="' . $i . '">' . $applyInlineStyles(trim($line, " \t\r")) . '</p>';
            continue;
        }

        // Check for protected HTML block tags (details, summary)
        // This ensures they are treated as block-level elements
        if (preg_match('/^\x00PTAG\d+\x00/', $line)) {
            $flushParagraph();
            $result[] = $applyInlineStyles($line);
            continue;
        }
        
        // Check if this line contains a protected math block placeholder
        if (preg_match('/\x00MATHBLOCK\d+\x00/', $line)) {
            $flushParagraph();
            // Restore the math block directly as HTML element
            $line = preg_replace_callback('/\x00MATHBLOCK(\d+)\x00/', function($matches) use ($protectedMathBlocks) {
                $index = (int)$matches[1];
                if (isset($protectedMathBlocks[$index])) {
                    $mathContent = $protectedMathBlocks[$index];
                    return '<span class="math-block" data-math="' . htmlspecialchars($mathContent, ENT_QUOTES, 'UTF-8') . '"></span>';
                }
                return $matches[0];
            }, $line);
            $result[] = $line;
            continue;
        }
        
        // Check if this line contains a protected code block placeholder
        if (preg_match('/\x00CODEBLOCK\d+\x00/', $line)) {
            $flushParagraph();
            // Restore the code block directly
            $line = preg_replace_callback('/\x00CODEBLOCK(\d+)\x00/', function($matches) use ($protectedCodeBlocks) {
                $index = (int)$matches[1];
                return isset($protectedCodeBlocks[$index]) ? $protectedCodeBlocks[$index] : $matches[0];
            }, $line);
            $result[] = $line;
            continue;
        }
        
        // Empty line - paragraph separator
        if (trim($line) === '') {
            $textUnderList = false;
            $flushParagraph();
            // Preserve blank lines by adding a non-breaking space paragraph
            // Count consecutive blank lines to preserve multiple blank lines
            $blankLineCount = 1;
            while ($i + 1 < count($lines) && trim($lines[$i + 1]) === '') {
                $blankLineCount++;
                $i++;
            }

            $previousResult = count($result) > 0 ? $result[count($result) - 1] : '';
            $isPreviousTaskEmbed = preg_match('/^<div class="tasklist-embed"/', $previousResult) === 1;
            $isNextTaskEmbed = ($i + 1 < count($lines)) && preg_match('/^\s*\x00PTASKEMBED\d+\x00\s*$/', $lines[$i + 1]) === 1;
            // An attachment card line is protected the same way, a synthetic
            // newline on each side, but it keeps the authored blank line: the
            // card is spaced like a paragraph (its line carries the margin),
            // so only the synthetic newline is swallowed.
            $isPreviousAttachmentCard = preg_match('/^<(?:div|p)\b[^>]*\bclass="attachment-card-line(?:-off)?"/', $previousResult) === 1
                || preg_match('/^<div\b[^>]*\bclass="note-embed"/', $previousResult) === 1;
            $isNextAttachmentCard = ($i + 1 < count($lines)) && preg_match('/^\s*\x00P(?:ATTCARD|NOTEEMBED)\d+\x00\s*$/', $lines[$i + 1]) === 1;

            // The first blank line is the block separator itself: the paragraph,
            // heading, list, ... on either side already carries the margin that
            // renders it, so emitting a placeholder for it would double the gap.
            // Only the extra blank lines an author typed on purpose become
            // placeholders.
            $placeholdersToAdd = max($blankLineCount - 1, 0);
            // The task-embed protection adds a synthetic newline on each side
            // of the marker; swallow it plus the single authored blank line so
            // the widget sits flush against the surrounding text (no spacer
            // above or below the widget)
            if ($isNextTaskEmbed) {
                $placeholdersToAdd = max($blankLineCount - 2, 0);
            }
            if ($isPreviousTaskEmbed) {
                $placeholdersToAdd = max($placeholdersToAdd - 2, 0);
            }
            if ($isNextAttachmentCard) {
                $placeholdersToAdd = max($placeholdersToAdd - 1, 0);
            }
            if ($isPreviousAttachmentCard) {
                $placeholdersToAdd = max($placeholdersToAdd - 1, 0);
            }
            for ($bl = 0; $bl < $placeholdersToAdd; $bl++) {
                $result[] = '<p class="blank-line">&nbsp;</p>';
            }
            continue;
        }
        
        // The column widths of the table right below: not shown, they go to
        // the table. Above anything else, it is text.
        $columnWidthsMatch = parseMarkdownColumnWidthsLine($line);
        if ($columnWidthsMatch !== null && isMarkdownTableStart($lines[$i + 1] ?? '', $lines[$i + 2] ?? '')) {
            $flushParagraph();
            $pendingColumnWidths = $columnWidthsMatch;
            continue;
        }

        // A line aligned the GitHub README way, <p align="center">text</p>
        // (js/markdown-formatting.js applyMarkdownAlignment), the text inside
        // still Markdown. The tag is escaped here. Consecutive lines with the
        // same alignment are one paragraph, like consecutive plain lines.
        $alignedLineRegex = '/^ {0,3}&lt;p\s+align\s*=\s*(?:&quot;|&#0?39;|"|\')?(left|center|right|justify)(?:&quot;|&#0?39;|"|\')?\s*&gt;(.*?)&lt;\/p&gt;\s*$/i';
        if (preg_match($alignedLineRegex, $line, $matches)) {
            $flushParagraph();
            $alignValue = strtolower($matches[1]);
            $alignedStartLine = $i;
            $alignedLines = [$applyInlineStyles($matches[2])];
            while ($i + 1 < count($lines) && preg_match($alignedLineRegex, $lines[$i + 1], $next) && strtolower($next[1]) === $alignValue) {
                $alignedLines[] = $applyInlineStyles($next[2]);
                $i++;
            }
            $result[] = '<p data-line="' . $alignedStartLine . '" style="text-align: ' . $alignValue . ';">' . implode('<br>', $alignedLines) . '</p>';
            continue;
        }

        // Headers. CommonMark, GitHub and Obsidian all allow up to three
        // spaces of indentation before the hashes (four spaces makes the line
        // an indented code block instead), and notes written elsewhere do
        // arrive that way.
        if (preg_match('/^ {0,3}(#{1,6})\s+(.+)$/', $line, $matches)) {
            $flushParagraph();
            $level = strlen($matches[1]);
            $content = $applyInlineStyles($matches[2]);
            $result[] = '<h' . $level . ' data-line="' . $i . '">' . $content . '</h' . $level . '>';
            continue;
        }
        
        // Horizontal rules
        if (preg_match('/^(\*{3,}|-{3,}|_{3,})$/', $line)) {
            $flushParagraph();
            $result[] = '<hr>';
            continue;
        }
        
        // Blockquotes - collect multi-line blockquotes
        if (preg_match('/^&gt;[ \t]?(.*)$/', $line, $matches)) {
            $flushParagraph();
            $blockquoteLines = [];
            $blockquoteLines[] = $matches[1];

            // Continue collecting consecutive blockquote lines
            while ($i + 1 < count($lines) && preg_match('/^&gt;[ \t]?(.*)$/', $lines[$i + 1], $nextMatch)) {
                $i++;
                $blockquoteLines[] = $nextMatch[1];
            }

            // Detect GitHub-style callouts (e.g. Note, Tip, Important, Warning, Caution)
            $firstLine = isset($blockquoteLines[0]) ? trimMarkdownTableWhitespace($blockquoteLines[0]) : '';
            $calloutType = null;
            $calloutRemainder = '';
            $calloutCustomTitle = null;
            $calloutFold = null;

            // [!TYPE] syntax: any type name is accepted (unknown ones fall back to
            // the note look). An Obsidian fold marker may follow the bracket:
            // "+" = collapsible & open, "-" = collapsible & collapsed.
            // The text after that is the title (not the body), e.g. "> [!WARNING] Custom title".
            if (preg_match('/^\s*\[!([A-Za-z][A-Za-z0-9_-]*)\]([+-])?\s*(.*)$/', $firstLine, $lm)) {
                $calloutType = strtolower($lm[1]);
                $calloutFold = (isset($lm[2]) && $lm[2] !== '') ? $lm[2] : null;
                $customTitle = isset($lm[3]) ? trimMarkdownTableWhitespace($lm[3]) : '';
                if ($customTitle !== '') {
                    $calloutCustomTitle = $customTitle;
                }
            }
            // Fall back to the bare keyword syntax (optionally bolded, with optional body after).
            // Here any trailing text is the body, matching the previous behaviour.
            elseif (preg_match('/^\s*(?:\*\*|__)?(Note|Tip|Important|Warning|Caution)(?:\*\*|__)?(?:[:\s\-]+(.*))?$/i', $firstLine, $lm)) {
                $calloutType = strtolower($lm[1]);
                $calloutRemainder = isset($lm[2]) ? trimMarkdownTableWhitespace($lm[2]) : '';
            }

            if ($calloutType) {
                // Build callout aside element
                $bodyLines = [];
                if ($calloutRemainder !== '') {
                    $bodyLines[] = $calloutRemainder;
                }
                // append remaining blockquote lines (after the title line)
                for ($bi = 1; $bi < count($blockquoteLines); $bi++) {
                    $bodyLines[] = $blockquoteLines[$bi];
                }

                // Use the custom title if provided, otherwise the translated default.
                if ($calloutCustomTitle !== null) {
                    $titleHtml = $calloutCustomTitle;
                } else {
                    $defaultTitle = ucfirst($calloutType);
                    if (function_exists('t')) {
                        $titleHtml = t('slash_menu.callout_' . $calloutType, [], $defaultTitle);
                    } else {
                        $titleHtml = $defaultTitle;
                    }
                }
                $bodyHtml = $renderQuoteLines($bodyLines);

                // GitHub-style callout icons (matching the screenshot)
                switch ($calloutType) {
                    case 'note':
                        // Info icon (circle with i)
                        $iconSvg = '<svg class="callout-icon-svg" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="M0 8a8 8 0 1 1 16 0A8 8 0 0 1 0 8Zm8-6.5a6.5 6.5 0 1 0 0 13 6.5 6.5 0 0 0 0-13ZM6.5 7.75A.75.75 0 0 1 7.25 7h1a.75.75 0 0 1 .75.75v2.75h.25a.75.75 0 0 1 0 1.5h-2a.75.75 0 0 1 0-1.5h.25v-2h-.25a.75.75 0 0 1-.75-.75ZM8 6a1 1 0 1 1 0-2 1 1 0 0 1 0 2Z"></path></svg>';
                        break;
                    case 'tip':
                        // Light bulb icon
                        $iconSvg = '<svg class="callout-icon-svg" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="M8 1.5c-2.363 0-4 1.69-4 3.75 0 .984.424 1.625.984 2.304l.214.253c.223.264.47.556.673.848.284.411.537.896.621 1.49a.75.75 0 0 1-1.484.211c-.04-.282-.163-.547-.37-.847a8.456 8.456 0 0 0-.542-.68c-.084-.1-.173-.205-.268-.32C3.201 7.75 2.5 6.766 2.5 5.25 2.5 2.31 4.863 0 8 0s5.5 2.31 5.5 5.25c0 1.516-.701 2.5-1.328 3.259-.095.115-.184.22-.268.319-.207.245-.383.453-.541.681-.208.3-.33.565-.37.847a.751.751 0 0 1-1.485-.212c.084-.593.337-1.078.621-1.489.203-.292.45-.584.673-.848.075-.088.147-.173.213-.253.561-.679.985-1.32.985-2.304 0-2.06-1.637-3.75-4-3.75ZM5.75 12h4.5a.75.75 0 0 1 0 1.5h-4.5a.75.75 0 0 1 0-1.5ZM6 15.25a.75.75 0 0 1 .75-.75h2.5a.75.75 0 0 1 0 1.5h-2.5a.75.75 0 0 1-.75-.75Z"></path></svg>';
                        break;
                    case 'important':
                        // Exclamation in circle icon
                        $iconSvg = '<svg class="callout-icon-svg" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="M0 8a8 8 0 1 1 16 0A8 8 0 0 1 0 8Zm8-6.5a6.5 6.5 0 1 0 0 13 6.5 6.5 0 0 0 0-13ZM7.25 4.75v4.5a.75.75 0 0 0 1.5 0v-4.5a.75.75 0 0 0-1.5 0ZM8 12a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z"></path></svg>';
                        break;
                    case 'warning':
                        // Triangle with exclamation
                        $iconSvg = '<svg class="callout-icon-svg" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="M6.457 1.047c.659-1.234 2.427-1.234 3.086 0l6.082 11.378A1.75 1.75 0 0 1 14.082 15H1.918a1.75 1.75 0 0 1-1.543-2.575Zm1.763.707a.25.25 0 0 0-.44 0L1.698 13.132a.25.25 0 0 0 .22.368h12.164a.25.25 0 0 0 .22-.368Zm.53 3.996v2.5a.75.75 0 0 1-1.5 0v-2.5a.75.75 0 0 1 1.5 0ZM9 11a1 1 0 1 1-2 0 1 1 0 0 1 2 0Z"></path></svg>';
                        break;
                    case 'caution':
                        // Octagon with exclamation
                        $iconSvg = '<svg class="callout-icon-svg" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="M4.47.22A.75.75 0 0 1 5 0h6c.199 0 .389.079.53.22l4.25 4.25c.141.14.22.331.22.53v6a.75.75 0 0 1-.22.53l-4.25 4.25A.75.75 0 0 1 11 16H5a.75.75 0 0 1-.53-.22L.22 11.53A.75.75 0 0 1 0 11V5a.75.75 0 0 1 .22-.53Zm.84 1.28L1.5 5.31v5.38l3.81 3.81h5.38l3.81-3.81V5.31L10.69 1.5ZM8 4a.75.75 0 0 1 .75.75v3.5a.75.75 0 0 1-1.5 0v-3.5A.75.75 0 0 1 8 4Zm0 8a1 1 0 1 1 0-2 1 1 0 0 1 0 2Z"></path></svg>';
                        break;
                    default:
                        $iconSvg = '<svg class="callout-icon-svg" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="M0 8a8 8 0 1 1 16 0A8 8 0 0 1 0 8Zm8-6.5a6.5 6.5 0 1 0 0 13 6.5 6.5 0 0 0 0-13ZM6.5 7.75A.75.75 0 0 1 7.25 7h1a.75.75 0 0 1 .75.75v2.75h.25a.75.75 0 0 1 0 1.5h-2a.75.75 0 0 1 0-1.5h.25v-2h-.25a.75.75 0 0 1-.75-.75ZM8 6a1 1 0 1 1 0-2 1 1 0 0 1 0 2Z"></path></svg>';
                        break;
                }

                $titleInner = $iconSvg . '<span class="callout-title-text">' . $applyInlineStyles($titleHtml) . '</span>';
                if ($calloutFold !== null) {
                    $foldChevron = '<svg class="callout-fold-icon" viewBox="0 0 16 16" width="12" height="12" aria-hidden="true"><path d="M12.78 5.22a.749.749 0 0 1 0 1.06l-4.25 4.25a.749.749 0 0 1-1.06 0L3.22 6.28a.749.749 0 1 1 1.06-1.06L8 8.939l3.72-3.72a.749.749 0 0 1 1.06 0Z"></path></svg>';
                    $result[] = '<details class="callout callout-' . $calloutType . '"' . ($calloutFold === '+' ? ' open' : '') . '>'
                             . '<summary class="callout-title">' . $titleInner . $foldChevron . '</summary>'
                             . '<div class="callout-body">' . $bodyHtml . '</div>'
                             . '</details>';
                } else {
                    $result[] = '<aside class="callout callout-' . $calloutType . '">'
                             . '<div class="callout-title">' . $titleInner . '</div>'
                             . '<div class="callout-body">' . $bodyHtml . '</div>'
                             . '</aside>';
                }
            } else {
                // Regular blockquote
                $result[] = '<blockquote>' . $renderQuoteLines($blockquoteLines) . '</blockquote>';
            }
            continue;
        }
        
        // The text after the checkbox is optional: "- [ ]" on its own is an empty
        // checkbox, not a bullet whose text is "[ ]" (issue #1386).
        $taskListLinePattern = '/^(\s*)[\*\-\+]\s+\[([ xX])\](?:\s+(.*))?$/';

        // Helper: the Markdown a task line was written with, for its data-text.
        // Placeholders go back to their source (a link source may itself hold a
        // code placeholder, hence the loop); whatever is left is dropped, since
        // a NUL byte in the markup truncates the page in DOMDocument.
        $taskSourceText = function($content) use (&$placeholderSources) {
            $source = htmlspecialchars_decode($content, ENT_QUOTES);
            for ($pass = 0; $pass < 5 && strpos($source, "\x00") !== false; $pass++) {
                $restored = strtr($source, $placeholderSources);
                if ($restored === $source) break;
                $source = $restored;
            }
            return preg_replace('/\x00(?!MDESC\d+\x00)[A-Z]+\d+\x00/', '', $source);
        };

        // Helper: Parse nested lists (supports task lists, ordered, and unordered)
        $parseNestedList = function($startIndex, $isTaskList = false) use (&$lines, $applyInlineStyles, &$parseNestedList, $taskListLinePattern, $taskSourceText) {
            $listItems = [];
            $currentIndex = $startIndex;
            $baseIndent = null;
            $baseMarkerType = null; // 'bullet' (-, *, +) or 'number' (1.)
            $startNumber = null; // first number of an ordered list (#1831)
            $lastBaseNumber = null; // number of the last top-level item of an ordered list
            $baseDelim = '.'; // "." or ")" after a letter or a roman numeral
            $nestedFrom = 0; // column from which an item after a blank line is nested in the last one
            $afterBlank = false; // the text that comes next is a paragraph of the last item

            // A list set in deeper than this one, on lines the item's own lookahead
            // did not see: it goes in the last item. False when there is none there.
            $attachNestedList = function (bool $asTasks) use (&$listItems, &$currentIndex, &$parseNestedList): bool {
                $nested = $parseNestedList($currentIndex, $asTasks);
                if (count($nested['items']) === 0) {
                    return false;
                }
                $ordered = !$asTasks && $nested['type'] !== 'bullet';
                $tag = $ordered ? 'ol' : 'ul';
                $openTag = $ordered ? markdownOrderedListOpenTag($nested['start'], $nested['type'], $nested['delim'])
                    : ($asTasks ? '<ul class="task-list">' : '<ul>');
                $last = count($listItems) - 1;
                $listItems[$last] = preg_replace('/<\/li>$/', '', $listItems[$last])
                    . $openTag . implode('', $nested['items']) . '</' . $tag . '></li>';
                $currentIndex = $nested['endIndex'] + 1;
                return true;
            };

            while ($currentIndex < count($lines)) {
                $currentLine = $lines[$currentIndex];
                
                // Handle blank lines within lists (don't break the list if continuation follows)
                if (trim($currentLine) === '' && $baseIndent !== null) {
                    // Look ahead to see if list continues after blank line(s)
                    $lookAheadIndex = $currentIndex + 1;
                    $foundContinuation = false;
                    $blankLines = 1;
                    
                    while ($lookAheadIndex < count($lines)) {
                        $lookAheadLine = $lines[$lookAheadIndex];
                        
                        // If we hit another blank line, keep looking
                        if (trim($lookAheadLine) === '') {
                            $lookAheadIndex++;
                            $blankLines++;
                            continue;
                        }
                        
                        // Check if this is a list item that continues our list
                        if ($isTaskList) {
                            $lookMatch = preg_match($taskListLinePattern, $lookAheadLine, $lookMatches);
                            $lookMarkerType = null;
                        } else {
                            $lookTaskMatch = preg_match($taskListLinePattern, $lookAheadLine, $lookTaskMatches);
                            if ($lookTaskMatch && $baseIndent !== null && strlen($lookTaskMatches[1]) === $baseIndent) {
                                break;
                            }

                            $lookMatches = markdownMatchListItem($lookAheadLine, $baseMarkerType) ?? [];
                            $lookMatch = $lookMatches ? 1 : 0;
                            $lookMarkerType = $lookMatches['type'] ?? null;
                        }
                        
                        // Check if it's a list item with same type and indentation
                        if ($lookMatch && $baseIndent !== null && strlen($lookMatches[1]) === $baseIndent && 
                            ($isTaskList || $lookMarkerType === $baseMarkerType)) {
                            $foundContinuation = true;
                        }

                        // "1." after a blank line, following an item numbered 2 or
                        // more, is a list that starts again: two numbered lists a
                        // rich-text note kept apart by an empty line (7.0
                        // conversion). "1." everywhere stays one list, the lazy
                        // numbering of Markdown. js/markdown-parser.js does the same.
                        if ($foundContinuation && !$isTaskList && $baseMarkerType === 'number' && $baseIndent === 0
                            && $lookMatches[2] === '1.' && $lastBaseNumber !== null && $lastBaseNumber >= 2) {
                            $foundContinuation = false;
                        }
                        // Two blank lines or more, then "1.", "a." or "i.": a list
                        // that starts again whatever comes before, how the editor
                        // writes a list cut in two after its first item (#1903)
                        if ($foundContinuation && !$isTaskList && $baseMarkerType !== 'bullet' && $baseIndent === 0
                            && $blankLines >= 2 && preg_match('/^(?:1\.|[aAiI][.)])$/', $lookMatches[2])
                            && markdownListMarkerType($lookMatches[2], null) === $baseMarkerType) {
                            $foundContinuation = false;
                        }
                        // Same for "a." or "i." after a blank line, below two items or more
                        if ($foundContinuation && !$isTaskList && isset(MARKDOWN_LIST_TYPE_ATTR[$baseMarkerType]) && $baseIndent === 0
                            && preg_match('/^[aAiI][.)]$/', $lookMatches[2]) && markdownListMarkerType($lookMatches[2], null) === $baseMarkerType
                            && count($listItems) >= 2) {
                            $foundContinuation = false;
                        }
                        // "i." after a blank line starts a roman list, it does not
                        // continue a lettered one (lettered-list.js of the editor)
                        if ($foundContinuation && str_ends_with((string)$baseMarkerType, 'alpha') && preg_match('/^[iI][.)]$/', $lookMatches[2])) {
                            $foundContinuation = false;
                        }
                        
                        // An item set in under the text of the last one is nested in it,
                        // blank line or not (it was read as code, #1903)
                        if (!$foundContinuation && count($listItems) > 0) {
                            $nestedMatches = markdownMatchListItem($lookAheadLine, null);
                            $foundContinuation = $nestedMatches !== null && strlen($nestedMatches[1]) >= $nestedFrom;
                            // Plain text there is one more paragraph of the item
                            $lookIndent = strspn($lookAheadLine, ' ');
                            if (!$foundContinuation && $nestedMatches === null && $lookIndent >= $nestedFrom && $lookIndent < $nestedFrom + 4
                                && preg_match(MARKDOWN_LIST_PARAGRAPH_PATTERN, $lookAheadLine)) {
                                $foundContinuation = $afterBlank = true;
                            }
                        }

                        break; // Stop after finding non-blank content
                    }
                    
                    if ($foundContinuation) {
                        $currentIndex++; // Skip blank line and continue
                        continue;
                    } else {
                        break; // End of list
                    }
                }
                
                // Parse list item (task list or regular list)
                if ($isTaskList) {
                    $listMatch = preg_match($taskListLinePattern, $currentLine, $matches);
                    $marker = null;
                    $markerType = null;
                } else {
                    $taskLineMatch = preg_match($taskListLinePattern, $currentLine, $taskMatches);
                    if ($taskLineMatch && $baseIndent !== null && strlen($taskMatches[1]) <= $baseIndent) {
                        break;
                    }

                    $matches = markdownMatchListItem($currentLine, $baseMarkerType) ?? [];
                    $listMatch = $matches ? 1 : 0;
                    $marker = isset($matches[2]) ? $matches[2] : null;
                    $markerType = $matches['type'] ?? 'bullet';
                }
                
                // Bullets or numbers nested under a task are a list, not more of its text
                if (!$listMatch && $isTaskList && count($listItems) > 0) {
                    $plainMatches = markdownMatchListItem($currentLine, null);
                    if ($plainMatches !== null && strlen($plainMatches[1]) > $baseIndent && $attachNestedList(false)) {
                        continue;
                    }
                }

                if (!$listMatch) {
                    // Continuation line (issues #1312, #1877): a non-blank line with no
                    // list marker, indented deeper than the list's base indent, is more
                    // text of the previous item instead of ending the list
                    if ($baseIndent !== null && count($listItems) > 0 && trim($currentLine) !== '') {
                        $contIndent = strlen($currentLine) - strlen(ltrim($currentLine, " \t"));
                        if ($contIndent > $baseIndent) {
                            $lastIdx = count($listItems) - 1;
                            $listItems[$lastIdx] = markdownAppendListContinuation($listItems[$lastIdx], ($afterBlank ? '<br>' : '') . $applyInlineStyles(trimMarkdownTableWhitespace($currentLine)));
                            $afterBlank = false;
                            $currentIndex++;
                            continue;
                        }
                    }
                    break; // Not a list item
                }
                
                $indent = strlen($matches[1]);
                $content = $matches[3] ?? '';
                
                // First item: establish base indentation and marker type
                if ($baseIndent === null) {
                    $baseIndent = $indent;
                    $baseMarkerType = $markerType;
                    $baseDelim = markdownListDelim($marker);
                    if (!$isTaskList && $markerType === 'number') {
                        $startNumber = markdownOrderedListStart($marker);
                    }
                }
                if (!$isTaskList && $markerType === 'number' && $indent === $baseIndent) {
                    $markerParts = explode('.', rtrim((string)$marker, '.'));
                    $lastBaseNumber = (int)end($markerParts);
                }
                
                // Special behavior: Marker type change at root level (indent=0) creates nested list
                // Example: * item1 \n 1. nested1 \n 2. nested2 \n * item2
                if (!$isTaskList && $indent === 0 && $baseIndent === 0 && 
                    $markerType !== $baseMarkerType && count($listItems) > 0) {
                    $nestedItems = [];
                    $nestedListTag = ($markerType === 'bullet') ? 'ul' : 'ol';
                    $nestedOpenTag = ($markerType === 'bullet') ? '<ul>'
                        : markdownOrderedListOpenTag($markerType === 'number' ? markdownOrderedListStart($marker) : null, $markerType, markdownListDelim($marker));
                    $tempIndex = $currentIndex;
                    
                    while ($tempIndex < count($lines)) {
                        $tempLine = $lines[$tempIndex];
                        $tempMatches = markdownMatchListItem($tempLine, $markerType);
                        if ($tempMatches === null) {
                            break;
                        }
                        $tempIndent = strlen($tempMatches[1]);
                        $tempMarkerType = $tempMatches['type'];
                        
                        // Stop if we're back to the base marker type or different indentation
                        if ($tempIndent !== 0 || $tempMarkerType !== $markerType) {
                            break;
                        }
                        
                        $nestedItems[] = '<li>' . ($tempMatches[3] === '' ? MARKDOWN_EMPTY_LIST_ITEM_HTML : $applyInlineStyles($tempMatches[3])) . '</li>';
                        $tempIndex++;
                    }
                    
                    // Add nested list to last item
                    if (count($nestedItems) > 0) {
                        $lastIdx = count($listItems) - 1;
                        $listItems[$lastIdx] = preg_replace('/<\/li>$/', '', $listItems[$lastIdx]);
                        $listItems[$lastIdx] .= $nestedOpenTag . implode('', $nestedItems) . '</' . $nestedListTag . '></li>';
                        $currentIndex = $tempIndex;
                        continue;
                    }
                }
                
                // If marker type changed at SAME indentation level (non-root), this is a different list
                if (!$isTaskList && $indent === $baseIndent && $markerType !== $baseMarkerType) {
                    break; // Different list type at same level
                }
                
                if ($indent === $baseIndent) {
                    $nestedFrom = $baseIndent + ($isTaskList || preg_match('/\d\.\d/', $marker) ? 2 : (preg_match('/^[a-z]/i', $marker) ? 3 : strlen($marker) + 1));
                    // Same level item
                    if ($isTaskList) {
                        $isChecked = strtolower($matches[2]) === 'x';
                        $checkbox = '<input type="checkbox" class="markdown-task-checkbox" data-line="' . $currentIndex . '" ' . ($isChecked ? 'checked ' : '') . '>';
                        $itemHtml = '<li class="task-list-item" data-line="' . $currentIndex . '">' . $checkbox . ' <span class="task-text" data-text="' . htmlspecialchars($taskSourceText($content), ENT_QUOTES, 'UTF-8') . '">' . $applyInlineStyles($content) . '</span>';
                    } else {
                        $itemHtml = '<li data-line="' . $currentIndex . '">' . ($content === '' ? MARKDOWN_EMPTY_LIST_ITEM_HTML : $applyInlineStyles($content));
                    }
                    
                    // Check if next items are more indented (nested)
                    $nextIndex = $currentIndex + 1;
                    if ($nextIndex < count($lines)) {
                        $nextLine = $lines[$nextIndex];
                        $nextIsTaskList = false;
                        if ($isTaskList) {
                            $nextMatch = preg_match($taskListLinePattern, $nextLine, $nextMatches);
                        } else {
                            $nextIsTaskList = preg_match($taskListLinePattern, $nextLine, $nextMatches) === 1;
                            if ($nextIsTaskList) {
                                $nextMatch = 1;
                            } else {
                                $nextMatches = markdownMatchListItem($nextLine, null) ?? [];
                                $nextMatch = $nextMatches ? 1 : 0;
                            }
                        }
                        
                        if ($nextMatch && strlen($nextMatches[1]) > $indent) {
                            // Parse nested list recursively
                            $nestedResult = $parseNestedList($nextIndex, $isTaskList || $nextIsTaskList);
                            $isOrderedNested = !$isTaskList && !$nextIsTaskList && $nestedResult['type'] !== 'bullet';
                            $listTag = $isOrderedNested ? 'ol' : 'ul';
                            $listClass = ($isTaskList || $nextIsTaskList) ? ' class="task-list"' : '';
                            $openTag = $isOrderedNested ? markdownOrderedListOpenTag($nestedResult['start'], $nestedResult['type'], $nestedResult['delim']) : '<' . $listTag . $listClass . '>';
                            $itemHtml .= $openTag . implode('', $nestedResult['items']) . '</' . $listTag . '>';
                            $currentIndex = $nestedResult['endIndex'];
                        }
                    }
                    
                    $itemHtml .= '</li>';
                    $listItems[] = $itemHtml;
                } else if ($indent < $baseIndent) {
                    // Less indented, end of current list
                    break;
                } else {
                    // Deeper-indented item reached at loop top: continuation lines
                    // separated it from its parent, so the parent's nested-list
                    // lookahead never saw it. Attach it to the last item.
                    if (count($listItems) === 0) {
                        break;
                    }
                    $nestedIsTask = !$isTaskList && preg_match($taskListLinePattern, $currentLine) === 1;
                    if (!$attachNestedList($isTaskList || $nestedIsTask)) {
                        // "c." deeper in a lettered list cannot start a list of
                        // its own: it is text of the item above
                        $lastIdx = count($listItems) - 1;
                        $listItems[$lastIdx] = markdownAppendListContinuation($listItems[$lastIdx], $applyInlineStyles(trimMarkdownTableWhitespace($currentLine)));
                        $currentIndex++;
                    }
                    continue;
                }
                
                $currentIndex++;
            }
            
            return [
                'items' => $listItems,
                'endIndex' => $currentIndex - 1,
                'start' => $startNumber,
                'type' => $baseMarkerType,
                'delim' => $baseDelim
            ];
        };
        
        // Task lists (checkboxes) - must be checked before unordered lists
        if (preg_match($taskListLinePattern, $line)) {
            $flushParagraph();
            $listResult = $parseNestedList($i, true);
            $result[] = '<ul class="task-list">' . implode('', $listResult['items']) . '</ul>';
            $i = $listResult['endIndex'];
            $textUnderList = true;
            continue;
        }
        
        // An empty item opens a list, but not right under a line of text
        // (right under a list, the text is what its last item left there)
        $emptyItemStart = (empty($currentParagraph) || $textUnderList) && preg_match(MARKDOWN_EMPTY_LIST_ITEM_PATTERN, $line, $emptyItemMatches)
            ? markdownListMarkerType($emptyItemMatches[2], null) : null;

        // Unordered lists
        if (preg_match('/^\s*[\*\-\+]\s+(.+)$/', $line) || $emptyItemStart === 'bullet') {
            $flushParagraph();
            $listResult = $parseNestedList($i, false);
            $result[] = '<ul>' . implode('', $listResult['items']) . '</ul>';
            $i = $listResult['endIndex'];
            $textUnderList = true;
            continue;
        }
        
        // Ordered lists
        if (preg_match('/^\s*\d+(?:\.\d+)*\.\s+(.+)$/', $line) || preg_match(MARKDOWN_LETTERED_LIST_START_PATTERN, $line) || $emptyItemStart === 'number'
            || ($emptyItemStart !== null && preg_match(MARKDOWN_EMPTY_LETTERED_LIST_START_PATTERN, $line))) {
            $flushParagraph();
            $listResult = $parseNestedList($i, false);
            $result[] = markdownOrderedListOpenTag($listResult['start'], $listResult['type'], $listResult['delim']) . implode('', $listResult['items']) . '</ol>';
            $i = $listResult['endIndex'];
            $textUnderList = true;
            continue;
        }
        
        // Tables - require a header separator row so plain pipe-delimited text stays editable as text.
        if (isMarkdownTableStart($line, isset($lines[$i + 1]) ? $lines[$i + 1] : '')) {
            $flushParagraph();
            
            $tableRows = [];
            $tableAlignments = [];
            $isFirstRow = true;
            
            // Collect all consecutive table rows
            while ($i < count($lines) && isMarkdownTableRowLine($lines[$i])) {
                $currentLine = trimMarkdownTableWhitespace($lines[$i]);
                
                // Check if this is a header separator line (|---|---|)
                if (isMarkdownTableSeparatorLine($currentLine)) {
                    $tableAlignments = getMarkdownTableAlignments($currentLine);
                    $i++;
                    continue;
                }

                $logicalRow = $currentLine;
                while (!preg_match('/\|\s*$/', $logicalRow) && $i + 1 < count($lines)) {
                    $nextLine = trimMarkdownTableWhitespace($lines[$i + 1]);

                    if ($nextLine === '' || isMarkdownTableRowLine($nextLine)) {
                        break;
                    }

                    $i++;
                    $logicalRow .= "\n" . $nextLine;
                }
                
                // Parse table cells
                $tableRows[] = [
                    'cells' => getMarkdownTableCells($logicalRow),
                    'is_header' => $isFirstRow
                ];
                $isFirstRow = false;
                $i++;
            }
            $i--; // Adjust because the for loop will increment
            
            // Generate HTML table
            if (count($tableRows) > 0) {
                // =SUM(col), =AVG(row)... cells show their value
                $tableRows = resolveMarkdownTableFormulas($tableRows);
                $columnWidths = $pendingColumnWidths ?? [];
                $columnCount = 0;
                foreach ($tableRows as $tableRow) {
                    $columnCount = max($columnCount, count($tableRow['cells']));
                }
                $tableHTML = '<table' . markdownTableWidthAttr($columnWidths, $columnCount) . '>';
                
                // Process rows
                for ($r = 0; $r < count($tableRows); $r++) {
                    $row = $tableRows[$r]['cells'];
                    $isHeaderRow = ($r === 0 && $tableRows[$r]['is_header']);
                    $cellTag = $isHeaderRow ? 'th' : 'td';
                    
                    $tableHTML .= '<tr>';
                    for ($c = 0; $c < count($row); $c++) {
                        $cellContent = $applyInlineStyles($row[$c]);
                        $alignment = isset($tableAlignments[$c]) ? $tableAlignments[$c] : '';
                        $cellStyle = ($alignment !== '' ? 'text-align: ' . $alignment . ';' : '') .
                            (!empty($columnWidths[$c]) ? ($alignment !== '' ? ' ' : '') . markdownTableColumnWidthStyle($columnWidths[$c]) : '');
                        $alignAttr = $cellStyle !== '' ? ' style="' . $cellStyle . '"' : '';
                        // The computed cell: css/table-picker.css marks it on
                        // the trash page, which shows this output
                        $formulaAttr = isset($tableRows[$r]['formulas'][$c]) ? ' data-formula="' . $tableRows[$r]['formulas'][$c] . '"' : '';
                        $tableHTML .= '<' . $cellTag . $alignAttr . $formulaAttr . '>' . $cellContent . '</' . $cellTag . '>';
                    }
                    $tableHTML .= '</tr>';
                }
                
                $tableHTML .= '</table>';
                $result[] = $tableHTML;
            }
            $pendingColumnWidths = null;
            continue;
        }
        
        // Regular text - add to current paragraph
        if ($paragraphStartLine === -1) {
            $paragraphStartLine = $i;
        }
        $currentParagraph[] = $line;
    }
    
    // Flush any remaining paragraph
    $flushParagraph();
    
    return restoreMarkdownBackslashEscapes(implode("\n", $result), $protectedEscapes);
}

