<?php
/**
 * HTML to Markdown converter.
 *
 * Poznote stores every text note as Markdown since 7.0. Whatever arrives as
 * HTML goes through here: the 7.0 migration of the old rich-text notes (and
 * of the rich-text notes of an old backup being restored), an imported .html
 * file, a note created through the API or the MCP server with HTML content,
 * the "Paste as Markdown" modal and the Chrome extension's clips.
 *
 * The markup is read with a real HTML parser (DOMDocument) and walked node by
 * node, so nested lists, nested formatting, line breaks inside code blocks
 * and every character that means something in Markdown come out right. What
 * is written is the Markdown that Poznote's own parsers (markdown_parser.php
 * and js/markdown-parser.js) read back: a single newline is a line break, a
 * blank line separates paragraphs, a second blank line in a row is an empty
 * line; tables are GFM pipe tables; images take {width=N .img-with-border};
 * colours stay <span style>, underline <u>, alignment <p align>, toggles
 * <details class="toggle-block">, embeds and task list embeds their raw tag.
 *
 * What Markdown cannot say is reported, not invented: poznoteHtmlToMarkdownWithReport()
 * returns the list of what was simplified (lettered list numbering, table
 * column widths, merged cells…), for the migration log.
 */

/**
 * Markdown source cell for a rich-text formula cell (data-formula value),
 * the form markdown_parser.php reads back
 */
function poznoteHtmlToMarkdownFormulaToken($formula) {
    $names = ['sum' => 'SUM', 'avg' => 'AVG', 'min' => 'MIN', 'max' => 'MAX', 'count' => 'COUNT', 'prod' => 'PRODUCT'];
    $parts = explode('-', (string)$formula);
    if (count($parts) !== 2 || !isset($names[$parts[0]]) || !in_array($parts[1], ['col', 'row'], true)) {
        return '';
    }
    return '=' . $names[$parts[0]] . '(' . $parts[1] . ')';
}

function poznoteHtmlToMarkdown(string $html): string {
    return (new PoznoteHtmlToMarkdown())->convert($html);
}

/**
 * @return array{markdown: string, losses: list<string>} losses: stable codes
 *         (see PoznoteHtmlToMarkdown::LOSS_*), each listed once
 */
function poznoteHtmlToMarkdownWithReport(string $html): array {
    $converter = new PoznoteHtmlToMarkdown();
    $markdown = $converter->convert($html);
    return ['markdown' => $markdown, 'losses' => $converter->losses()];
}

final class PoznoteHtmlToMarkdown
{
    public const LOSS_LIST_STYLE = 'list_style';           // a, b, c / i, ii, iii / dashes became plain lists
    public const LOSS_TABLE_WIDTHS = 'table_widths';       // column widths, fit / full-width table
    public const LOSS_TABLE_ALIGN = 'table_alignment';     // row or cell alignment (columns are kept)
    public const LOSS_TABLE_MERGED = 'table_merged_cells'; // colspan / rowspan split into cells
    public const LOSS_TABLE_HEADER = 'table_header_row';   // the first row became the header row
    public const LOSS_NESTED_BLOCK = 'nested_block';       // a table, code block… inside a list item or a cell
    public const LOSS_IMAGE_SIZE = 'image_size';           // an image size that was not in pixels
    public const LOSS_SUPSCRIPT = 'superscript';           // <sup> / <sub> Unicode cannot write, kept as plain text

    private const SKIPPED_TAGS = [
        'script', 'style', 'noscript', 'template', 'head', 'meta', 'link', 'title', 'button',
        'select', 'textarea', 'option', 'object', 'embed', 'svg', 'canvas', 'map', 'colgroup', 'col',
    ];

    // Controls the editors put around content, never part of it
    private const SKIPPED_CLASSES = [
        'code-block-copy-btn', 'code-block-collapse-btn', 'code-block-collapsed-summary',
        'code-block-wrap-btn', 'code-block-line-numbers-btn', 'code-block-delete-btn',
        'code-block-more-btn', 'code-block-label-btn',
        'image-resize-handle', 'image-resize-grip', 'embed-resize-grip', 'embed-blocked',
        'attachment-card-preview', 'callout-icon', 'callout-fold-icon', 'att-cut-mark',
    ];

    private const CONTAINER_TAGS = [
        'div', 'p', 'section', 'article', 'header', 'footer', 'main', 'nav', 'aside', 'figure',
        'figcaption', 'center', 'form', 'fieldset', 'address', 'body', 'html', 'dl', 'dd', 'dt', 'legend',
    ];

    private const BLOCK_TAGS = [
        'div', 'p', 'section', 'article', 'header', 'footer', 'main', 'nav', 'aside', 'figure',
        'figcaption', 'center', 'form', 'fieldset', 'address', 'body', 'html', 'dl', 'dd', 'dt', 'legend',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'menu', 'li', 'pre', 'blockquote', 'details',
        'summary', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'caption', 'hr', 'iframe',
        'video', 'audio',
    ];

    private const BR = "\x02";

    /** @var array<string, true> */
    private array $losses = [];

    /** @return list<string> */
    public function losses(): array {
        return array_keys($this->losses);
    }

    public function convert(string $html): string {
        $this->losses = [];
        $html = str_replace("\x00", '', $html);
        // Word's downlevel conditional comments (<![if !supportLists]>…
        // <![endif]>): some libxml versions drop them, others keep them as text
        $html = (string) preg_replace('/<!\[(?:if\s[^\]>]*|endif)\]>/i', '', $html);
        if (trim($html) === '') {
            return '';
        }

        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML(
            '<?xml encoding="UTF-8"?><html><body><div id="pz-h2m-root">' . $html . '</div></body></html>',
            LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE | LIBXML_NOERROR | LIBXML_NOWARNING
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $doc->getElementById('pz-h2m-root');
        if (!$root) {
            $body = $doc->getElementsByTagName('body')->item(0);
            if (!$body) {
                return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
            $root = $body;
        }

        $this->rebuildWordLists($doc);
        $this->markInlineWrappersOfBlocks($doc);
        $markdown = $this->joinItems($this->flatten($root));
        // Lines are trimmed as they are built; a code block keeps its text as it is
        return trim(str_replace(self::BR, '', $markdown), "\n");
    }

    private function loss(string $code): void {
        $this->losses[$code] = true;
    }

    // ------------------------------------------------------------------
    // Block level: a node becomes a sequence of items, joined at the end.
    //   ['line', md]   one line of text
    //   ['empty']      an empty line typed by the author
    //   ['block', md]  a Markdown block (heading, list, table, code…)
    // ------------------------------------------------------------------

    /** @return list<array> */
    private function flatten(DOMNode $parent): array {
        $items = [];
        $run = [];
        foreach ($parent->childNodes as $child) {
            if ($this->isBlockNode($child)) {
                array_push($items, ...$this->runToItems($run));
                $run = [];
                array_push($items, ...$this->blockItems($child));
            } elseif (!$this->isSkipped($child)) {
                $run[] = $child;
            }
        }
        array_push($items, ...$this->runToItems($run));
        return $items;
    }

    // Inline elements a page pasted from the web or from Teams wraps around
    // whole paragraphs, headings and lists (<span class="ui-provider">…<h1>,
    // <ul>…</span>). A browser draws the blocks inside as blocks, so the
    // conversion reads such an element as a container: read as inline, its
    // headings became bold text and its lists and rules ran into one line.
    // A link keeps its inline reading, which keeps its address.
    private const INLINE_WRAPPER_TAGS = [
        'span', 'font', 'b', 'strong', 'i', 'em', 'u', 's', 'strike', 'del', 'ins', 'mark',
        'small', 'big', 'label', 'cite', 'q', 'abbr', 'time', 'sup', 'sub',
    ];
    private const BLOCK_WRAPPER_MARK = 'data-pz-h2m-block';
    // The delimiter of a Word list's letters, "a)" rather than "a."
    private const LIST_DELIM_MARK = 'data-pz-h2m-delim';

    private function markInlineWrappersOfBlocks(DOMDocument $doc): void {
        $blockTest = implode(' or ', array_map(
            static fn($tag) => './/' . $tag,
            ['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'table', 'pre', 'blockquote', 'hr', 'details', 'aside', 'section', 'article', 'figure']
        ));
        $wrapperTest = implode(' or ', array_map(static fn($tag) => 'self::' . $tag, self::INLINE_WRAPPER_TAGS));
        $nodes = (new DOMXPath($doc))->query('//*[(' . $wrapperTest . ') and (' . $blockTest . ')]');
        if ($nodes === false) {
            return;
        }
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement) {
                $node->setAttribute(self::BLOCK_WRAPPER_MARK, '1');
            }
        }
    }

    // Word (and Outlook) do not write a list as <ul>/<ol>: each item is a
    // paragraph whose style carries "mso-list:l0 level2 lfo1", its bullet or
    // number typed as text in a span styled "mso-list:Ignore". Read as they
    // are, they became lines starting with "·" or "o". Consecutive such
    // paragraphs become a real list again, nested by their level, before the
    // conversion runs.
    private const WORD_LIST_MARKER = '/^[\s\x{00A0}]*(\(?(?:[0-9]{1,6}|[a-zA-Z]|[ivxlcdmIVXLCDM]{1,8})[.)]|[·•▪■□◦○o§\x{F0A7}\x{F0B7}\x{F0D8}\x{F0FC}\-–])[\s\x{00A0}]+/u';

    private function rebuildWordLists(DOMDocument $doc): void {
        $nodes = (new DOMXPath($doc))->query(
            "//p[contains(translate(@style, 'MSOLIT ', 'msolit'), 'mso-list:l')]"
        );
        if ($nodes === false || $nodes->length === 0) {
            return;
        }
        // Group consecutive list paragraphs that share a parent
        $groups = [];
        $current = [];
        $last = null;
        foreach ($nodes as $p) {
            if (!$p instanceof DOMElement) {
                continue;
            }
            if ($last !== null && $this->nextElementSibling($last) !== $p) {
                $groups[] = $current;
                $current = [];
            }
            $current[] = $p;
            $last = $p;
        }
        if ($current) {
            $groups[] = $current;
        }
        foreach ($groups as $group) {
            $this->rebuildWordList($doc, $group);
        }
    }

    private function nextElementSibling(DOMNode $node): ?DOMNode {
        for ($next = $node->nextSibling; $next !== null; $next = $next->nextSibling) {
            if ($next instanceof DOMElement) {
                return $next;
            }
            if ($next instanceof DOMText && trim($next->textContent, " \t\n\r\x0B\xC2\xA0") !== '') {
                return $next;
            }
        }
        return null;
    }

    /** @param list<DOMElement> $paragraphs */
    private function rebuildWordList(DOMDocument $doc, array $paragraphs): void {
        $parent = $paragraphs[0]->parentNode;
        if (!$parent) {
            return;
        }
        /** @var list<array{int, DOMElement}> $stack level => list element */
        $stack = [];
        $rootList = null;
        foreach ($paragraphs as $p) {
            $level = preg_match('/level\s*([0-9]+)/i', $p->getAttribute('style'), $m) ? max(1, (int) $m[1]) : 1;
            $marker = $this->takeWordListMarker($p);
            $ordered = $marker !== '' && preg_match('/[.)]$/', $marker) === 1;

            while ($stack && $stack[count($stack) - 1][0] > $level) {
                array_pop($stack);
            }
            if (!$stack || $stack[count($stack) - 1][0] < $level) {
                $list = $doc->createElement($ordered ? 'ol' : 'ul');
                if ($ordered && preg_match('/^\(?([0-9]+)/', $marker, $n) && (int) $n[1] > 1) {
                    $list->setAttribute('start', (string) (int) $n[1]);
                }
                if ($ordered && preg_match('/^\(?([a-zA-Z]+)([.)])$/', $marker, $l)) {
                    // "a." "B)" "iv.": a single letter other than i is a letter, the rest roman
                    $isRoman = strlen($l[1]) > 1 || in_array($l[1], ['i', 'I'], true);
                    $list->setAttribute('type', $isRoman ? (ctype_upper($l[1]) ? 'I' : 'i') : (ctype_upper($l[1]) ? 'A' : 'a'));
                    if ($l[2] === ')') {
                        $list->setAttribute(self::LIST_DELIM_MARK, ')');
                    }
                }
                if (!$stack) {
                    if ($rootList === null) {
                        $rootList = $list;
                        $parent->insertBefore($list, $p);
                    } else {
                        // A level below the first item's: it joins the root list
                        $list = $rootList;
                    }
                } else {
                    $host = $stack[count($stack) - 1][1]->lastChild;
                    if (!$host instanceof DOMElement) {
                        $host = $doc->createElement('li');
                        $stack[count($stack) - 1][1]->appendChild($host);
                    }
                    $host->appendChild($list);
                }
                $stack[] = [$level, $list];
            }
            $li = $doc->createElement('li');
            while ($p->firstChild) {
                $li->appendChild($p->firstChild);
            }
            $stack[count($stack) - 1][1]->appendChild($li);
            $parent->removeChild($p);
        }
    }

    // Removes the bullet or number Word typed before the item's text and
    // returns it ("1.", "a)", "·"), or "" when there was none.
    private function takeWordListMarker(DOMElement $p): string {
        $xpath = new DOMXPath($p->ownerDocument);
        $ignored = $xpath->query(".//*[contains(translate(@style, 'MSOLITGNRE ', 'msolitgnre'), 'mso-list:ig')]", $p);
        if ($ignored !== false && $ignored->length > 0) {
            $span = $ignored->item(0);
            $marker = trim((string) $span->textContent, " \t\n\r\x0B\xC2\xA0");
            $span->parentNode->removeChild($span);
            return $marker;
        }
        // No marker span (some exports): strip a bullet or number the text starts with
        foreach ($xpath->query('.//text()', $p) ?: [] as $text) {
            if (trim($text->textContent, " \t\n\r\x0B\xC2\xA0") === '') {
                continue;
            }
            if (preg_match(self::WORD_LIST_MARKER, $text->textContent, $m)) {
                $text->textContent = substr($text->textContent, strlen($m[0]));
                return $m[1];
            }
            break;
        }
        return '';
    }

    private function isBlockNode(DOMNode $node): bool {
        if (!$node instanceof DOMElement) {
            return false;
        }
        $tag = strtolower($node->tagName);
        if (in_array($tag, self::BLOCK_TAGS, true)) {
            return true;
        }
        if ($node->hasAttribute(self::BLOCK_WRAPPER_MARK)) {
            return true;
        }
        return $this->hasClass($node, 'tasklist-embed') || $this->hasClass($node, 'excalidraw-container');
    }

    private function isSkipped(DOMNode $node): bool {
        if ($node instanceof DOMComment || $node instanceof DOMProcessingInstruction) {
            return true;
        }
        if (!$node instanceof DOMElement) {
            return false;
        }
        $tag = strtolower($node->tagName);
        if (in_array($tag, self::SKIPPED_TAGS, true)) {
            return true;
        }
        if ($tag === 'input' && strtolower($node->getAttribute('type')) !== 'checkbox') {
            return true;
        }
        if ($node->hasAttribute('data-embed-resize-grip')) {
            return true;
        }
        foreach (self::SKIPPED_CLASSES as $class) {
            if ($this->hasClass($node, $class)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Consecutive inline nodes become lines, cut at each <br>. A trailing
     * <br> only holds a line open in an editor: it does not add one.
     *
     * @param list<DOMNode> $run
     * @return list<array>
     */
    private function runToItems(array $run, ?string $align = null): array {
        if (!$run) {
            return [];
        }
        $text = '';
        foreach ($run as $node) {
            $text .= $this->inline($node, []);
        }
        if (trim(str_replace(self::BR, '', $text)) === '' && strpos($text, self::BR) === false) {
            return [];
        }
        $lines = explode(self::BR, $text);
        if (count($lines) > 1 && trim(end($lines)) === '') {
            array_pop($lines);
        }
        $items = [];
        foreach ($lines as $line) {
            $line = $this->tidyLine($line);
            if ($line === '') {
                $items[] = ['empty'];
                continue;
            }
            $line = $this->escapeLineStart($line);
            if ($align !== null) {
                $line = '<p align="' . $align . '">' . $line . '</p>';
            }
            $items[] = ['line', $line];
        }
        return $items;
    }

    /** @return list<array> */
    private function blockItems(DOMElement $el): array {
        if ($this->isSkipped($el)) {
            return [];
        }
        $tag = strtolower($el->tagName);

        if ($this->hasClass($el, 'tasklist-embed')) {
            $block = $this->taskListEmbed($el);
            return $block === null ? [] : [['block', $block]];
        }
        if ($this->hasClass($el, 'excalidraw-container')) {
            // Only reached outside the migration, which keeps diagrams aside:
            // the preview image is what can still be shown
            $img = $el->getElementsByTagName('img')->item(0);
            return $img ? [['line', $this->image($img)]] : [];
        }

        switch ($tag) {
            case 'h1': case 'h2': case 'h3': case 'h4': case 'h5': case 'h6':
                $text = $this->singleLine($this->inlineChildren($el, []));
                return $text === '' ? [] : [['block', str_repeat('#', (int)$tag[1]) . ' ' . $text]];
            case 'ul': case 'ol': case 'menu':
                $list = $this->renderList($el);
                return $list === '' ? [] : [['block', $list]];
            case 'li':
                // An item without a list around it
                $list = $this->renderListItems([$el], $el->parentNode instanceof DOMElement && strtolower($el->parentNode->tagName) === 'ol', 1);
                return $list === '' ? [] : [['block', $list]];
            case 'pre':
                return [['block', $this->codeBlock($el)]];
            case 'blockquote':
                return $this->quote($el);
            case 'details':
                return [['block', $this->details($el)]];
            case 'summary':
                $text = $this->singleLine($this->inlineChildren($el, []));
                return $text === '' ? [] : [['line', $this->escapeLineStart($text)]];
            case 'table':
                $table = $this->table($el);
                return $table === '' ? [] : [['block', $table]];
            case 'thead': case 'tbody': case 'tfoot': case 'tr': case 'td': case 'th': case 'caption':
                // Table parts out of a table: their text, line by line
                return $this->flatten($el);
            case 'hr':
                return [['block', '---']];
            case 'iframe':
                $iframe = $this->rawMediaTag($el);
                return $iframe === null ? [] : [['block', $iframe]];
            case 'video': case 'audio':
                $media = $this->rawMediaTag($el);
                return $media === null ? [] : [['block', $media]];
        }

        if ($tag === 'aside' && $this->calloutType($el) !== null) {
            return [['block', $this->callout($el)]];
        }

        // div, p and the other containers
        // (a blank line someone typed into keeps its text: the editor drew it)
        if ($tag === 'p' && $this->hasClass($el, 'blank-line')
            && trim(str_replace(["\xC2\xA0", "\xE2\x80\x8B"], '', $el->textContent)) === ''
            && $el->getElementsByTagName('img')->length === 0) {
            return [['empty']];
        }
        $align = $this->alignment($el);
        if ($align !== null && !$this->containsBlock($el)) {
            $run = [];
            foreach ($el->childNodes as $child) {
                if (!$this->isSkipped($child)) {
                    $run[] = $child;
                }
            }
            $items = $this->runToItems($run, $align);
            return $items ?: [['empty']];
        }
        $items = $this->flatten($el);
        if (!$items && in_array($tag, ['div', 'p'], true)) {
            // <p></p>, <div> </div>: the empty line an editor leaves behind
            return [['empty']];
        }
        return $items;
    }

    private function containsBlock(DOMElement $el): bool {
        foreach ($el->childNodes as $child) {
            if ($this->isBlockNode($child)) {
                return true;
            }
        }
        return false;
    }

    /**
     * One line between two lines of text, a blank line between paragraphs;
     * a block always has a blank line around it, and an empty line typed
     * next to a block is the margin the block already has.
     *
     * @param list<array> $items
     */
    private function joinItems(array $items): string {
        $out = '';
        $previous = null;
        $empties = 0;
        foreach ($items as $item) {
            if ($item[0] === 'empty') {
                if ($previous !== null) {
                    $empties++;
                }
                continue;
            }
            if ($previous !== null) {
                $bothLines = $previous === 'line' && $item[0] === 'line';
                $out .= str_repeat("\n", $bothLines ? $empties + 1 : 1 + max(1, $empties));
            }
            $out .= $item[1];
            $previous = $item[0];
            $empties = 0;
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Lists
    // ------------------------------------------------------------------

    private function renderList(DOMElement $list, int $depthWidth = 0): string {
        $ordered = strtolower($list->tagName) === 'ol';
        // Letters and roman numerals have a Markdown syntax of their own
        // ("a." "i.", read by the parsers and the editor); dashes do not
        $letters = $ordered ? $this->listLetterStyle($list) : null;
        $style = strtolower($this->styleValue($list, 'list-style-type') . ' ' . $list->getAttribute('class'));
        if (preg_match('/\bdash\b/', $style)) {
            $this->loss(self::LOSS_LIST_STYLE);
        }
        $start = 1;
        if ($ordered && preg_match('/^\s*(\d{1,6})\s*$/', $list->getAttribute('start'), $m)) {
            $start = (int)$m[1];
        }
        if ($letters !== null && $start !== 1) {
            // A lettered list starts at a or i in Markdown ("c." would be
            // text): numbers keep the place of its items, the letters go
            $this->loss(self::LOSS_LIST_STYLE);
            $letters = null;
        }

        // A list nested straight in a list (the way a browser indents)
        // belongs to the item before it
        $entries = [];
        foreach ($list->childNodes as $child) {
            if ($this->isSkipped($child)) {
                continue;
            }
            if ($child instanceof DOMElement && in_array(strtolower($child->tagName), ['ul', 'ol', 'menu'], true)) {
                if ($entries) {
                    $entries[count($entries) - 1]['nested'][] = $child;
                } else {
                    $entries[] = ['li' => null, 'nested' => [$child]];
                }
                continue;
            }
            if ($child instanceof DOMElement && strtolower($child->tagName) === 'li') {
                $entries[] = ['li' => $child, 'nested' => []];
                continue;
            }
            if ($child instanceof DOMText && trim($child->data) === '') {
                continue;
            }
            // Stray content in a list: an item of its own
            $entries[] = ['li' => $child, 'nested' => []];
        }
        return $this->renderEntries($entries, $ordered, $start, $letters, $list->getAttribute(self::LIST_DELIM_MARK) === ')' ? ')' : '.');
    }

    // 'lower-alpha', 'upper-alpha', 'lower-roman', 'upper-roman' or null
    private function listLetterStyle(DOMElement $list): ?string {
        $type = trim($list->getAttribute('type'));
        $byType = ['a' => 'lower-alpha', 'A' => 'upper-alpha', 'i' => 'lower-roman', 'I' => 'upper-roman'];
        if (isset($byType[$type])) {
            return $byType[$type];
        }
        $css = strtolower($this->styleValue($list, 'list-style-type'));
        $byCss = [
            'lower-alpha' => 'lower-alpha', 'lower-latin' => 'lower-alpha',
            'upper-alpha' => 'upper-alpha', 'upper-latin' => 'upper-alpha',
            'lower-roman' => 'lower-roman', 'upper-roman' => 'upper-roman',
        ];
        return $byCss[$css] ?? null;
    }

    // The marker of item number $n of a list in this style: "c." or "iv)"
    private function letterMarker(string $style, int $n, string $delim): string {
        if (str_ends_with($style, 'alpha')) {
            $letters = chr(96 + max(1, min(26, $n)));
        } else {
            $letters = '';
            foreach ([1000 => 'm', 900 => 'cm', 500 => 'd', 400 => 'cd', 100 => 'c', 90 => 'xc', 50 => 'l', 40 => 'xl', 10 => 'x', 9 => 'ix', 5 => 'v', 4 => 'iv', 1 => 'i'] as $value => $roman) {
                while ($n >= $value) {
                    $letters .= $roman;
                    $n -= $value;
                }
            }
        }
        return (str_starts_with($style, 'upper') ? strtoupper($letters) : $letters) . $delim;
    }

    /** @param list<DOMNode> $lis */
    private function renderListItems(array $lis, bool $ordered, int $start): string {
        $entries = [];
        foreach ($lis as $li) {
            $entries[] = ['li' => $li, 'nested' => []];
        }
        return $this->renderEntries($entries, $ordered, $start);
    }

    private function renderEntries(array $entries, bool $ordered, int $start, ?string $letters = null, string $delim = '.'): string {
        $lines = [];
        $number = $start;
        foreach ($entries as $entry) {
            $li = $entry['li'];
            $nested = $entry['nested'];
            $checkbox = null;
            $content = '';
            if ($li instanceof DOMElement && strtolower($li->tagName) === 'li') {
                foreach ($li->childNodes as $child) {
                    if ($child instanceof DOMElement && in_array(strtolower($child->tagName), ['ul', 'ol', 'menu'], true)) {
                        $nested[] = $child;
                    }
                }
                $checkbox = $this->itemCheckbox($li);
                $content = $this->listItemContent($li);
            } elseif ($li !== null) {
                $content = $this->singleLine($this->inline($li, []));
            }

            if ($checkbox !== null) {
                $marker = $checkbox ? '- [x] ' : '- [ ] ';
            } elseif ($ordered && $letters !== null) {
                $marker = $this->letterMarker($letters, $number, $delim) . ' ';
            } elseif ($ordered) {
                $marker = $number . '. ';
            } else {
                $marker = '- ';
            }
            $number++;

            if ($content === '' && $checkbox === null && !$nested) {
                continue;
            }
            if ($checkbox === null && preg_match('/^\[[ xX]?\]/', $content)) {
                $content = '\\' . $content;
            }
            $lines[] = rtrim($marker . $content);

            $indent = str_repeat(' ', $checkbox !== null ? 2 : strlen($marker));
            foreach ($nested as $sub) {
                $subMd = $this->renderList($sub);
                if ($subMd === '') {
                    continue;
                }
                foreach (explode("\n", $subMd) as $subLine) {
                    $lines[] = $indent . $subLine;
                }
            }
        }
        return implode("\n", $lines);
    }

    /** true / false for a checklist item, null for a plain one */
    private function itemCheckbox(DOMElement $li): ?bool {
        $input = null;
        foreach ($this->descendants($li, 'input') as $candidate) {
            if (strtolower($candidate->getAttribute('type')) !== 'checkbox') {
                continue;
            }
            // Not one in a nested list
            if ($this->closestTag($candidate, ['li']) !== $li) {
                continue;
            }
            $input = $candidate;
            break;
        }
        if ($input === null) {
            if ($this->hasClass($li, 'checklist-item') || $this->hasClass($li, 'task-list-item')) {
                return $this->hasClass($li, 'checklist-item-checked');
            }
            return null;
        }
        if (preg_match('/^[01]$/', $input->getAttribute('data-checked'))) {
            return $input->getAttribute('data-checked') === '1';
        }
        return $input->hasAttribute('checked') || $this->hasClass($li, 'checklist-item-checked');
    }

    /**
     * The text of an item on one line. Its lines are joined with <br>, the
     * only way to break a line inside a list item; blocks inside an item
     * (a table, a code block) have no Markdown form there and are reduced
     * to their text.
     */
    private function listItemContent(DOMElement $li): string {
        $parts = [];
        $run = [];
        $flush = function () use (&$run, &$parts) {
            if (!$run) {
                return;
            }
            $text = '';
            foreach ($run as $node) {
                $text .= $this->inline($node, []);
            }
            $run = [];
            $parts[] = $text;
        };
        foreach ($li->childNodes as $child) {
            if ($this->isSkipped($child)) {
                continue;
            }
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if (in_array($tag, ['ul', 'ol', 'menu'], true)) {
                    continue;
                }
                if ($tag === 'input') {
                    continue;
                }
                if ($this->isBlockNode($child)) {
                    $flush();
                    if (!in_array($tag, ['div', 'p', 'span'], true) && !$this->hasClass($child, 'checklist-text')) {
                        $this->loss(self::LOSS_NESTED_BLOCK);
                    }
                    $parts[] = $this->blockAsInline($child);
                    continue;
                }
            }
            $run[] = $child;
        }
        $flush();
        $text = implode(self::BR, $parts);
        return $this->joinInlineLines($text, '<br>');
    }

    // ------------------------------------------------------------------
    // Code, quotes, callouts, toggles
    // ------------------------------------------------------------------

    private function codeBlock(DOMElement $pre): string {
        $code = null;
        foreach ($pre->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->tagName) === 'code') {
                $code = $child;
                break;
            }
        }
        $lang = '';
        foreach ([$code, $pre] as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            if (preg_match('/\b(?:language|lang)-([A-Za-z0-9_+#.-]+)/', $node->getAttribute('class'), $m)) {
                $lang = $m[1];
                break;
            }
            if (preg_match('/^[A-Za-z0-9_+#.-]+$/', $node->getAttribute('data-language'))) {
                $lang = $node->getAttribute('data-language');
                break;
            }
        }
        $lang = strtolower($lang);
        if (in_array($lang, ['code', 'plain', 'none', 'nohighlight'], true)) {
            $lang = '';
        }

        $text = $this->codeText($pre);
        $text = str_replace(["\r\n", "\r", "\xC2\xA0", "\xE2\x80\x8B"], ["\n", "\n", ' ', ''], $text);
        $text = preg_replace('/^\n+|\n+$/', '', $text) ?? $text;

        // Both parsers only know ``` fences, and a line of the code starting
        // with ``` would close the block (js/markdown-parser.js) or, alone on
        // its line, end it (markdown_parser.php). Such a line starts with an
        // invisible zero-width space instead.
        $text = preg_replace('/^(\s*```)/m', "\u{200B}$1", $text) ?? $text;
        return '```' . $lang . "\n" . $text . "\n```";
    }

    /** The text of a code block, its <br> and line elements turned into newlines */
    private function codeText(DOMNode $node): string {
        $text = '';
        foreach ($node->childNodes as $child) {
            if ($this->isSkipped($child)) {
                continue;
            }
            if ($child instanceof DOMText) {
                $text .= $child->data;
            } elseif ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if ($tag === 'br') {
                    $text .= "\n";
                    continue;
                }
                $inner = $this->codeText($child);
                if (in_array($tag, ['div', 'p', 'li', 'tr'], true)) {
                    if ($text !== '' && substr($text, -1) !== "\n") {
                        $text .= "\n";
                    }
                    $text .= $inner;
                    if ($inner !== '' && substr($inner, -1) !== "\n") {
                        $text .= "\n";
                    }
                } else {
                    $text .= $inner;
                }
            }
        }
        return $text;
    }

    /** @return list<array> */
    private function quote(DOMElement $el): array {
        $inner = $this->joinItems($this->flatten($el));
        if (trim($inner) === '') {
            return [];
        }
        return [['block', $this->prefixLines($inner, '>')]];
    }

    private function prefixLines(string $text, string $prefix): string {
        $out = [];
        foreach (explode("\n", $text) as $line) {
            $out[] = $line === '' ? $prefix : $prefix . ' ' . $line;
        }
        return implode("\n", $out);
    }

    private function calloutType(DOMElement $el): ?string {
        if (preg_match('/\bcallout-(note|tip|important|warning|caution)\b/', $el->getAttribute('class'), $m)) {
            return strtoupper($m[1]);
        }
        return null;
    }

    private function callout(DOMElement $el): string {
        $type = $this->calloutType($el) ?? 'NOTE';
        $title = '';
        $body = null;
        foreach ($this->descendants($el, '*') as $node) {
            if ($title === '' && $this->hasClass($node, 'callout-title-text')) {
                $title = $this->singleLine($this->inlineChildren($node, []));
            }
            if ($body === null && $this->hasClass($node, 'callout-body')) {
                $body = $node;
            }
        }
        $head = '> [!' . $type . ']' . ($title !== '' ? ' ' . $title : '');
        if ($body === null) {
            return $head;
        }
        $inner = $this->joinItems($this->flatten($body));
        return trim($inner) === '' ? $head : $head . "\n" . $this->prefixLines($inner, '>');
    }

    private function details(DOMElement $el): string {
        $summary = null;
        $bodyNodes = [];
        foreach ($el->childNodes as $child) {
            if ($summary === null && $child instanceof DOMElement && strtolower($child->tagName) === 'summary') {
                $summary = $child;
                continue;
            }
            if ($child instanceof DOMElement && $this->hasClass($child, 'toggle-content')) {
                foreach ($child->childNodes as $grandChild) {
                    $bodyNodes[] = $grandChild;
                }
                continue;
            }
            $bodyNodes[] = $child;
        }

        $isToggle = $this->hasClass($el, 'toggle-block');
        $title = $summary ? trim(preg_replace('/\s+/u', ' ', $summary->textContent) ?? '') : '';
        // The parsers escape what a summary holds: its text goes as it is,
        // only a closing tag in it is defused
        $title = str_ireplace('</summary', '&lt;/summary', str_replace("\xE2\x80\x8B", '', $title));
        $level = null;
        if ($summary) {
            if (preg_match('/\btoggle-h([1-6])\b/', $summary->getAttribute('class'), $m)) {
                $level = $m[1];
            } else {
                foreach ($summary->childNodes as $child) {
                    if ($child instanceof DOMElement && preg_match('/^h([1-6])$/i', $child->tagName, $m)) {
                        $level = $m[1];
                        break;
                    }
                }
            }
        }

        // The body on its own: a fragment is easier to walk as a new root
        $doc = $el->ownerDocument;
        $wrapper = $doc->createElement('div');
        foreach ($bodyNodes as $node) {
            $wrapper->appendChild($node->cloneNode(true));
        }
        $body = $this->joinItems($this->flatten($wrapper));

        $open = $isToggle ? '<details class="toggle-block">' : '<details>';
        $summaryTag = $isToggle
            ? '<summary class="toggle-header' . ($level !== null ? ' toggle-h' . $level : '') . '">'
            : '<summary>';
        $out = $open . "\n" . $summaryTag . $title . '</summary>';
        if (trim($body) !== '') {
            $out .= "\n\n" . $body;
        }
        return $out . "\n\n</details>";
    }

    private function taskListEmbed(DOMElement $el): ?string {
        $id = $el->getAttribute('data-task-embed');
        if (!preg_match('/^\d+$/', $id)) {
            return null;
        }
        $label = trim($el->textContent);
        return '<div class="tasklist-embed" data-task-embed="' . $id . '"><a class="tasklist-embed-link" href="index.php?note='
            . $id . '">' . htmlspecialchars($label, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</a></div>';
    }

    private function rawMediaTag(DOMElement $el): ?string {
        $tag = strtolower($el->tagName);
        $src = trim($el->getAttribute('src'));
        if ($src === '' && $tag !== 'iframe') {
            foreach ($el->getElementsByTagName('source') as $source) {
                $src = trim($source->getAttribute('src'));
                if ($src !== '') {
                    break;
                }
            }
        }
        if ($src === '' || preg_match('/^\s*(?:javascript|vbscript|data):/i', $src)) {
            return null;
        }
        $allowed = $tag === 'iframe'
            ? ['width', 'height', 'frameborder', 'allow', 'allowfullscreen', 'title', 'loading', 'referrerpolicy', 'style', 'class', 'scrolling', 'data-is-audio', 'data-audio-src', 'data-converted-from-audio']
            : ['width', 'height', 'controls', 'preload', 'poster', 'class', 'style', 'loop', 'muted', 'playsinline'];
        $attrs = ' src="' . htmlspecialchars($src, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '"';
        foreach ($allowed as $name) {
            if (!$el->hasAttribute($name)) {
                continue;
            }
            $value = $el->getAttribute($name);
            if ($name === 'style') {
                $value = preg_replace('/[^a-zA-Z0-9:;%.#,()\s-]/', '', $value) ?? '';
            }
            $attrs .= $value === '' && in_array($name, ['allowfullscreen', 'controls', 'loop', 'muted', 'playsinline'], true)
                ? ' ' . $name
                : ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '"';
        }
        return '<' . $tag . $attrs . '></' . $tag . '>';
    }

    // ------------------------------------------------------------------
    // Tables
    // ------------------------------------------------------------------

    private function table(DOMElement $table): string {
        $rows = [];
        foreach ($this->tableRows($table) as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $cell) {
                if ($cell instanceof DOMElement && in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                    $cells[] = $cell;
                }
            }
            if ($cells) {
                $rows[] = $cells;
            }
        }
        if (!$rows) {
            return '';
        }

        // Grid with merged cells spread out: the text in the first cell, the
        // others empty, so every column stays a column
        $grid = [];
        $aligns = [];
        $pending = []; // column => rows still covered by a rowspan
        $firstRowIsHeader = true;
        foreach ($rows as $r => $cells) {
            $line = [];
            $col = 0;
            foreach ($cells as $cell) {
                while (!empty($pending[$col])) {
                    $line[$col] = ['text' => '', 'align' => null];
                    $pending[$col]--;
                    $col++;
                }
                $colspan = max(1, min(50, (int)$cell->getAttribute('colspan')));
                $rowspan = max(1, min(500, (int)$cell->getAttribute('rowspan')));
                if ($colspan > 1 || $rowspan > 1) {
                    $this->loss(self::LOSS_TABLE_MERGED);
                }
                if ($r === 0 && strtolower($cell->tagName) !== 'th' && strtolower($cell->parentNode->parentNode->nodeName ?? '') !== 'thead') {
                    $firstRowIsHeader = false;
                }
                if ($this->styleValue($cell, 'width') !== '' || $cell->hasAttribute('width')) {
                    $this->loss(self::LOSS_TABLE_WIDTHS);
                }
                $line[$col] = ['text' => $this->tableCell($cell), 'align' => $this->alignment($cell, true)];
                for ($i = 1; $i < $colspan; $i++) {
                    $line[$col + $i] = ['text' => '', 'align' => null];
                }
                for ($i = 0; $i < $colspan; $i++) {
                    if ($rowspan > 1) {
                        $pending[$col + $i] = $rowspan - 1;
                    }
                }
                $col += $colspan;
            }
            while (!empty($pending[$col])) {
                $line[$col] = ['text' => '', 'align' => null];
                $pending[$col]--;
                $col++;
            }
            ksort($line);
            $grid[] = $line;
        }
        if (!$firstRowIsHeader && count($grid) > 1) {
            $this->loss(self::LOSS_TABLE_HEADER);
        }
        $tableWidth = $this->styleValue($table, 'width');
        if ($table->hasAttribute('data-table-width') || ($tableWidth !== '' && $tableWidth !== '100%')) {
            $this->loss(self::LOSS_TABLE_WIDTHS);
        }

        $columns = 0;
        foreach ($grid as $line) {
            $columns = max($columns, $line ? max(array_keys($line)) + 1 : 0);
        }
        if ($columns === 0) {
            return '';
        }

        // A column keeps an alignment every cell of it shares
        for ($c = 0; $c < $columns; $c++) {
            $seen = [];
            foreach ($grid as $line) {
                if (!isset($line[$c]) || $line[$c]['text'] === '') {
                    continue;
                }
                $seen[$line[$c]['align'] ?? 'left'] = true;
            }
            if (count($seen) > 1) {
                $this->loss(self::LOSS_TABLE_ALIGN);
            }
            $aligns[$c] = count($seen) === 1 ? array_key_first($seen) : 'left';
        }

        $out = [];
        foreach ($grid as $r => $line) {
            $cells = [];
            for ($c = 0; $c < $columns; $c++) {
                $cells[] = $line[$c]['text'] ?? '';
            }
            $out[] = '| ' . implode(' | ', $cells) . ' |';
            if ($r === 0) {
                $sep = [];
                for ($c = 0; $c < $columns; $c++) {
                    $sep[] = ['center' => ':---:', 'right' => '---:'][$aligns[$c]] ?? '---';
                }
                $out[] = '| ' . implode(' | ', $sep) . ' |';
            }
        }
        return implode("\n", $out);
    }

    /** @return list<DOMElement> the rows of this table, not of a table inside it */
    private function tableRows(DOMElement $table): array {
        $rows = [];
        foreach ($table->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if ($tag === 'tr') {
                $rows[] = $child;
            } elseif (in_array($tag, ['thead', 'tbody', 'tfoot'], true)) {
                foreach ($child->childNodes as $tr) {
                    if ($tr instanceof DOMElement && strtolower($tr->tagName) === 'tr') {
                        $rows[] = $tr;
                    }
                }
            }
        }
        return $rows;
    }

    private function tableCell(DOMElement $cell): string {
        $formula = strtolower($cell->getAttribute('data-formula'));
        if ($formula !== '') {
            $token = poznoteHtmlToMarkdownFormulaToken($formula);
            if ($token !== '') {
                return $token;
            }
        }
        $parts = [];
        $run = [];
        $flush = function () use (&$run, &$parts) {
            if (!$run) {
                return;
            }
            $text = '';
            foreach ($run as $node) {
                $text .= $this->inline($node, [], true);
            }
            $run = [];
            $parts[] = $text;
        };
        foreach ($cell->childNodes as $child) {
            if ($this->isSkipped($child)) {
                continue;
            }
            if ($this->isBlockNode($child)) {
                $flush();
                $tag = strtolower($child->tagName);
                if (!in_array($tag, ['div', 'p'], true)) {
                    $this->loss(self::LOSS_NESTED_BLOCK);
                }
                $parts[] = $this->blockAsInline($child, true);
                continue;
            }
            $run[] = $child;
        }
        $flush();
        return $this->joinInlineLines(implode(self::BR, $parts), '<br>');
    }

    // ------------------------------------------------------------------
    // Inline level
    // ------------------------------------------------------------------

    /**
     * A block met where only inline content fits (in a list item, a table
     * cell): its text, lines separated by BR markers.
     */
    private function blockAsInline(DOMElement $el, bool $inCell = false): string {
        $tag = strtolower($el->tagName);
        if ($tag === 'pre') {
            $lines = [];
            foreach (explode("\n", trim($this->codeText($el), "\n")) as $line) {
                $lines[] = $line === '' ? '' : $this->codeSpan($line);
            }
            return implode(self::BR, $lines);
        }
        if ($tag === 'table') {
            $lines = [];
            foreach ($this->tableRows($el) as $tr) {
                $cells = [];
                foreach ($tr->childNodes as $cell) {
                    if ($cell instanceof DOMElement && in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                        $cells[] = $this->singleLine($this->inlineChildren($cell, [], $inCell));
                    }
                }
                $lines[] = implode($inCell ? ' / ' : ' | ', $cells);
            }
            return implode(self::BR, $lines);
        }
        if (in_array($tag, ['ul', 'ol', 'menu'], true)) {
            $lines = [];
            $n = 1;
            foreach ($el->childNodes as $li) {
                if ($li instanceof DOMElement && strtolower($li->tagName) === 'li') {
                    $check = $this->itemCheckbox($li);
                    $prefix = $check !== null ? ($check ? '☑ ' : '☐ ') : ($tag === 'ol' ? ($n++) . '. ' : '• ');
                    $lines[] = $prefix . $this->singleLine($this->inlineChildren($li, [], $inCell));
                } elseif ($li instanceof DOMElement && in_array(strtolower($li->tagName), ['ul', 'ol', 'menu'], true) && !$this->isSkipped($li)) {
                    // A list straight inside a list, with no <li> around it
                    // (Wikipedia, Chrome's indent): its lines were dropped
                    $nested = $this->blockAsInline($li, $inCell);
                    if ($nested !== '') {
                        $lines[] = $nested;
                    }
                }
            }
            return implode(self::BR, $lines);
        }
        if (in_array($tag, ['iframe', 'video', 'audio'], true)) {
            $src = $el->getAttribute('src');
            return $src !== '' ? '[' . $this->escapeText($src, false) . '](' . $this->linkUrl($src) . ')' : '';
        }
        if ($tag === 'hr') {
            return '';
        }
        $text = $this->inlineChildren($el, [], $inCell);
        if (preg_match('/^h[1-6]$/', $tag) && trim($text) !== '') {
            return '**' . trim($text) . '**';
        }
        return $text;
    }

    private function inlineChildren(DOMNode $node, array $formats, bool $inCell = false): string {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= $this->inline($child, $formats, $inCell);
        }
        return $out;
    }

    /** @param array<string, true> $formats formats already open around this node */
    private function inline(DOMNode $node, array $formats, bool $inCell = false): string {
        if ($node instanceof DOMText) {
            if ($node instanceof DOMCdataSection) {
                return $this->escapeText($node->data, $inCell);
            }
            $text = preg_replace('/[ \t\r\n\f]+/', ' ', $node->data) ?? $node->data;
            return $this->escapeText($text, $inCell);
        }
        if (!$node instanceof DOMElement || $this->isSkipped($node)) {
            return '';
        }
        $tag = strtolower($node->tagName);

        switch ($tag) {
            case 'br':
                return self::BR;
            case 'img':
                return $this->image($node);
            case 'input':
                return '';
            case 'code': case 'kbd': case 'samp': case 'tt':
                if (isset($formats['code'])) {
                    return $this->escapeText($node->textContent, $inCell);
                }
                return $this->codeSpan(preg_replace('/\s+/', ' ', $node->textContent) ?? '', $inCell);
            case 'a':
                return $this->link($node, $formats, $inCell);
            case 'sup': case 'sub':
                // m², H₂O: the Unicode character says what the markup said.
                // Anything it cannot write (a word, a footnote link) stays
                // as plain text.
                $script = $node->getElementsByTagName('*')->length === 0
                    ? self::unicodeScript(trim($node->textContent), $tag === 'sup')
                    : null;
                if ($script !== null) {
                    return $script;
                }
                $this->loss(self::LOSS_SUPSCRIPT);
                return $this->inlineChildren($node, $formats, $inCell);
        }

        if ($this->isBlockNode($node)) {
            return self::BR . $this->blockAsInline($node, $inCell) . self::BR;
        }

        // i.lucide and the other icon fonts are decoration
        if ($tag === 'i' && preg_match('/\b(?:lucide|fa|icon)(?:-|\b)/', $node->getAttribute('class'))) {
            return '';
        }

        $wrappers = [];
        if (in_array($tag, ['strong', 'b'], true)) {
            $wrappers[] = 'b';
        } elseif (in_array($tag, ['em', 'i', 'cite', 'dfn', 'var'], true)) {
            $wrappers[] = 'i';
        } elseif (in_array($tag, ['del', 's', 'strike'], true)) {
            $wrappers[] = 's';
        } elseif (in_array($tag, ['u', 'ins'], true)) {
            $wrappers[] = 'u';
        } elseif ($tag === 'mark') {
            $wrappers[] = 'm';
        }

        // Pasted documents format through style (Google Docs, Word)
        $style = strtolower($node->getAttribute('style'));
        if ($style !== '') {
            $weight = $this->styleValue($node, 'font-weight');
            if ($weight === 'bold' || $weight === 'bolder' || (ctype_digit($weight) && (int)$weight >= 600)) {
                $wrappers[] = 'b';
            }
            if ($this->styleValue($node, 'font-style') === 'italic') {
                $wrappers[] = 'i';
            }
            $decoration = $this->styleValue($node, 'text-decoration') . ' ' . $this->styleValue($node, 'text-decoration-line');
            if (strpos($decoration, 'line-through') !== false) {
                $wrappers[] = 's';
            }
            if (strpos($decoration, 'underline') !== false && $tag !== 'a') {
                $wrappers[] = 'u';
            }
        }

        $colorStyle = $this->colorStyle($node);

        $inner = '';
        $innerFormats = $formats;
        foreach ($wrappers as $w) {
            $innerFormats[$w] = true;
        }
        if ($colorStyle !== '') {
            $innerFormats['span'] = true;
        }
        $inner = $this->inlineChildren($node, $innerFormats, $inCell);

        if ($colorStyle !== '') {
            $inner = $this->wrap($inner, '<span style="' . $colorStyle . '">', '</span>');
        }
        foreach (array_reverse(array_unique($wrappers)) as $w) {
            if (isset($formats[$w])) {
                continue;
            }
            switch ($w) {
                case 'b': $inner = $this->wrap($inner, '**', '**'); break;
                // * works inside a word; inside bold, _ keeps **gras *it*** from
                // being read as bold closing first
                case 'i':
                    $mark = isset($formats['b']) ? '_' : '*';
                    $inner = $this->wrap($inner, $mark, $mark);
                    break;
                case 's': $inner = $this->wrap($inner, '~~', '~~'); break;
                case 'u': $inner = $this->wrap($inner, '<u>', '</u>'); break;
                case 'm': $inner = $this->wrap($inner, '==', '=='); break;
            }
        }
        return $inner;
    }

    /**
     * Markers around the text, whitespace and line breaks at either end
     * moved outside them; nothing at all around an empty text
     */
    private function wrap(string $inner, string $open, string $close): string {
        if (!preg_match('/^([\s' . self::BR . ']*)(.*?)([\s' . self::BR . ']*)$/su', $inner, $m) || $m[2] === '') {
            return $inner;
        }
        // A line break inside: each line gets its own markers, a marker never
        // spans two lines
        $lines = explode(self::BR, $m[2]);
        foreach ($lines as $i => $line) {
            if (preg_match('/^(\s*)(.*?)(\s*)$/su', $line, $l) && $l[2] !== '') {
                $lines[$i] = $l[1] . $open . $l[2] . $close . $l[3];
            }
        }
        return $m[1] . implode(self::BR, $lines) . $m[3];
    }

    /**
     * Text written with Unicode superscript or subscript characters, or null
     * when one of its characters has none (most letters).
     */
    private static function unicodeScript(string $text, bool $superscript): ?string {
        static $sup = ['0' => '⁰', '1' => '¹', '2' => '²', '3' => '³', '4' => '⁴', '5' => '⁵', '6' => '⁶', '7' => '⁷', '8' => '⁸', '9' => '⁹',
            '+' => '⁺', '-' => '⁻', '−' => '⁻', '=' => '⁼', '(' => '⁽', ')' => '⁾', 'n' => 'ⁿ', 'i' => 'ⁱ'];
        static $sub = ['0' => '₀', '1' => '₁', '2' => '₂', '3' => '₃', '4' => '₄', '5' => '₅', '6' => '₆', '7' => '₇', '8' => '₈', '9' => '₉',
            '+' => '₊', '-' => '₋', '−' => '₋', '=' => '₌', '(' => '₍', ')' => '₎',
            'a' => 'ₐ', 'e' => 'ₑ', 'o' => 'ₒ', 'x' => 'ₓ', 'h' => 'ₕ', 'k' => 'ₖ', 'l' => 'ₗ', 'm' => 'ₘ', 'n' => 'ₙ', 'p' => 'ₚ', 's' => 'ₛ', 't' => 'ₜ'];
        if ($text === '') {
            return null;
        }
        $map = $superscript ? $sup : $sub;
        $out = '';
        foreach (mb_str_split($text) as $char) {
            if (!isset($map[$char])) {
                return null;
            }
            $out .= $map[$char];
        }
        return $out;
    }

    private function colorStyle(DOMElement $node): string {
        $declarations = [];
        $color = $this->styleValue($node, 'color');
        if ($color === '' && strtolower($node->tagName) === 'font') {
            $color = strtolower(trim($node->getAttribute('color')));
        }
        $background = $this->styleValue($node, 'background-color');
        if ($background === '') {
            $background = $this->styleValue($node, 'background');
        }
        foreach (['color' => $color, 'background-color' => $background] as $property => $value) {
            if ($value === '' || in_array($value, ['inherit', 'initial', 'unset', 'transparent', 'currentcolor', 'none'], true)) {
                continue;
            }
            if (!preg_match('/^(?:#[0-9a-f]{3,8}|[a-z]+|rgba?\([0-9.,\s%]+\)|hsla?\([0-9.,\s%deg]+\)|var\(--[a-z0-9-]+\))$/i', $value)) {
                continue;
            }
            $declarations[] = $property . ': ' . $value;
        }
        return $declarations ? implode('; ', $declarations) . ';' : '';
    }

    private function link(DOMElement $a, array $formats, bool $inCell): string {
        $href = trim($a->getAttribute('href'));
        if ($href === '' && preg_match('/^\d+$/', $a->getAttribute('data-note-id'))) {
            $href = 'index.php?note=' . $a->getAttribute('data-note-id');
        }
        $text = $this->inlineChildren($a, $formats + ['link' => true], $inCell);
        if (isset($formats['link']) || $href === '' || $href[0] === '#' || !self::isRenderableUrl($href, ['http', 'https', 'mailto', 'tel'])) {
            // (the parsers draw no link to another scheme, "vscode-webview:"
            // or "file:", and would show the whole Markdown as text)
            return $text;
        }
        $label = trim(str_replace(self::BR, ' ', $text));
        if ($label === '') {
            // Nothing showed: the anchor icon of a heading copied from the
            // web, its picture dropped long ago. Writing the address as the
            // label would put text in the note that was never on screen; a
            // link made of spaces stays the space it showed.
            return $text === '' ? '' : ' ';
        }
        return '[' . $label . '](' . $this->linkUrl($href) . ')';
    }

    /** A relative address, or one whose scheme is in $schemes */
    private static function isRenderableUrl(string $url, array $schemes): bool {
        if (!preg_match('#^\s*([a-z][a-z0-9+.-]*):#i', $url, $m)) {
            return true;
        }
        return in_array(strtolower($m[1]), $schemes, true);
    }

    private function linkUrl(string $url): string {
        $url = str_replace(["\n", "\r", "\t"], '', trim($url));
        $balanced = substr_count($url, '(') === substr_count($url, ')');
        if (preg_match('/[\s<>]/', $url) || !$balanced) {
            return '<' . str_replace(['<', '>'], ['%3C', '%3E'], $url) . '>';
        }
        return $url;
    }

    private function image(DOMElement $img): string {
        $src = trim($img->getAttribute('src'));
        if ($src === '' && $img->getAttribute('data-src') !== '') {
            $src = trim($img->getAttribute('data-src'));
        }
        if ($src === '' || !self::isRenderableUrl($src, ['http', 'https', 'data'])) {
            // A "file:///C:/…" picture pasted from Word never showed in the
            // browser; the parsers would show its Markdown as text
            return '';
        }
        $alt = preg_replace('/\s+/', ' ', $img->getAttribute('alt')) ?? '';
        $alt = str_replace(['\\', '[', ']'], ['\\\\', '\\[', '\\]'], trim($alt));

        $attrs = [];
        $width = trim($img->getAttribute('width'));
        $styleWidth = $this->styleValue($img, 'width');
        if ($styleWidth !== '') {
            $width = $styleWidth;
        }
        if ($width !== '') {
            if (preg_match('/^(\d{1,5})(?:\.\d+)?(?:px)?$/', $width, $m) && (int)$m[1] > 0) {
                $attrs[] = 'width=' . (int)$m[1];
            } elseif ($width !== 'auto' && $width !== '100%') {
                $this->loss(self::LOSS_IMAGE_SIZE);
            }
        }
        if ($this->hasClass($img, 'img-with-border-no-padding')) {
            $attrs[] = '.img-with-border-no-padding';
        } elseif ($this->hasClass($img, 'img-with-border')) {
            $attrs[] = '.img-with-border';
        }
        $url = preg_match('/\s/', $src) ? '<' . $src . '>' : $src;
        if (!preg_match('/^<|^[^()]*(?:\([^()]*\)[^()]*)*$/', $url)) {
            $url = '<' . $url . '>';
        }
        return '![' . $alt . '](' . $url . ')' . ($attrs ? '{' . implode(' ', $attrs) . '}' : '');
    }

    private function codeSpan(string $code, bool $inCell = false): string {
        $code = str_replace(["\xC2\xA0", "\xE2\x80\x8B"], [' ', ''], $code);
        if (trim($code) === '') {
            return $code === '' ? '' : ' ';
        }
        if ($inCell) {
            $code = str_replace('|', '\\|', $code);
        }
        if (strpos($code, '`') === false) {
            return '`' . $code . '`';
        }
        preg_match_all('/`+/', $code, $runs);
        $ticks = str_repeat('`', max(array_map('strlen', $runs[0])) + 1);
        return $ticks . ' ' . $code . ' ' . $ticks;
    }

    // ------------------------------------------------------------------
    // Text
    // ------------------------------------------------------------------

    /**
     * Characters that would start Markdown syntax are escaped, and only
     * those: the source stays readable in the editor.
     */
    private function escapeText(string $text, bool $inCell): string {
        $text = str_replace(["\xC2\xA0", "\xE2\x80\x8B", "\xEF\xBB\xBF"], [' ', '', ''], $text);
        if ($text === '') {
            return '';
        }
        $text = str_replace(['\\', '`', '*'], ['\\\\', '\\`', '\\*'], $text);
        // An underscore inside a word is plain text; at the edge of one it
        // can open emphasis
        $text = preg_replace('/(?<![\p{L}\p{N}])_|_(?![\p{L}\p{N}])/u', '\\_', $text) ?? $text;
        $text = str_replace(['~~', '=='], ['\\~\\~', '\\=\\='], $text);
        // Brackets are text: "[1]" or "[label]" read as a reference link
        // (drawn as a link by the editor), "[[x]]" as a link to a note and
        // "[ ] x" as a checkbox. The Rich text view escapes a typed "[" too
        $text = str_replace(['[', ']'], ['\\[', '\\]'], $text);
        $text = preg_replace('/<(?=[A-Za-z\/!?])/', '\\<', $text) ?? $text;
        // $x$ is a formula: every dollar is escaped, as the editor's Rich text
        // view does for a typed one (needsEscape() of live-preview.js). A
        // dollar before a space is not safe either: the space can move out of
        // a span ("]$ </span>" is written "]$</span> "), and "$</span>"
        // opened a formula up to the next dollar of the line
        $text = str_replace('$', '\\$', $text);
        if ($inCell) {
            $text = str_replace('|', '\\|', $text);
        }
        return $text;
    }

    /** What would make a line a heading, a list item, a quote, a rule or a table */
    private function escapeLineStart(string $line): string {
        if (preg_match('/^(#{1,6})(\s|$)/', $line)
            || preg_match('/^[>+|]/', $line)
            || preg_match('/^-(\s|$|-)/', $line)
            || preg_match('/^~~~/', $line)
            || preg_match('/^\[[^\]]+\]:/', $line)) {
            return '\\' . $line;
        }
        if (preg_match('/^(\d{1,9})([.)])(\s|$)/', $line, $m)) {
            return $m[1] . '\\' . substr($line, strlen($m[1]));
        }
        return $line;
    }

    /** One line: whitespace collapsed, ends trimmed */
    private function tidyLine(string $line): string {
        $line = preg_replace('/[ \t]+/', ' ', $line) ?? $line;
        return trim($line);
    }

    private function singleLine(string $text): string {
        return $this->tidyLine(str_replace(self::BR, ' ', $text));
    }

    /** Lines of a list item or a cell joined by $glue, empty ones dropped at both ends */
    private function joinInlineLines(string $text, string $glue): string {
        $lines = array_map(fn ($l) => $this->tidyLine($l), explode(self::BR, $text));
        while ($lines && $lines[0] === '') {
            array_shift($lines);
        }
        while ($lines && end($lines) === '') {
            array_pop($lines);
        }
        return implode($glue, $lines);
    }

    // ------------------------------------------------------------------
    // DOM helpers
    // ------------------------------------------------------------------

    private function hasClass(DOMNode $node, string $class): bool {
        return $node instanceof DOMElement
            && preg_match('/(?:^|\s)' . preg_quote($class, '/') . '(?:\s|$)/', $node->getAttribute('class')) === 1;
    }

    private function styleValue(DOMElement $node, string $property): string {
        $style = $node->getAttribute('style');
        if ($style === '' || !preg_match('/(?:^|;)\s*' . preg_quote($property, '/') . '\s*:\s*([^;]+)/i', $style, $m)) {
            return '';
        }
        return strtolower(trim(preg_replace('/\s*!important\s*$/i', '', $m[1]) ?? ''));
    }

    /** center / right / justify / left from text-align or align, null when none is set */
    private function alignment(DOMElement $el, bool $cell = false): ?string {
        $value = $this->styleValue($el, 'text-align');
        if ($value === '') {
            $value = strtolower(trim($el->getAttribute('align')));
        }
        if (in_array($value, ['center', 'right', 'justify'], true)) {
            if ($cell && $value === 'justify') {
                return 'left';
            }
            return $value;
        }
        if ($cell && $value !== '') {
            return 'left';
        }
        return null;
    }

    /** @return iterable<DOMElement> */
    private function descendants(DOMElement $el, string $tag): iterable {
        return $el->getElementsByTagName($tag);
    }

    private function closestTag(DOMNode $node, array $tags): ?DOMElement {
        for ($n = $node->parentNode; $n !== null; $n = $n->parentNode) {
            if ($n instanceof DOMElement && in_array(strtolower($n->tagName), $tags, true)) {
                return $n;
            }
        }
        return null;
    }
}
