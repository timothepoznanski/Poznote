// Markdown parser for Poznote.
//
// parseMarkdown() turns markdown source into preview HTML. It runs in three
// stages:
//   1. protect  raw elements that must survive HTML escaping (fenced code,
//               math, images, links, spans, media, Excalidraw, task embeds)
//               are swapped for \x00PLACEHOLDER\x00 markers;
//   2. escape   everything left is HTML-escaped, so nothing user-authored can
//               inject markup;
//   3. render   the text is walked line by line for block elements, and the
//               placeholders are restored inside applyInlineStyles().
//
// Elements carry data-line / data-start-line attributes pointing back at the
// source line, which is what the split-view scroll sync and the interactive
// checkboxes rely on.
//
// The _md-prefixed helpers below are the stateless parts, kept at module scope
// so the parser body reads as the block grammar. The prefix matters: index_js.php
// concatenates every js/*.js into one scope.

// Enlarge button on each rendered diagram (js/mermaid-zoom.js, issue #1551).
function _mdDecorateMermaidForZoom(nodes) {
    if (window.poznoteMermaidZoom) {
        window.poznoteMermaidZoom.decorate(nodes);
    }
}

function initMermaid(retryCount) {
    retryCount = retryCount || 0;
    if (typeof mermaid === 'undefined') {
        // Nothing to render on this page: skip entirely, so the 2.7 MB Mermaid
        // library is never fetched for notes without diagrams.
        if (!document.querySelector('.mermaid, code.language-mermaid, code.lang-mermaid, code.mermaid')) {
            return;
        }

        // Load the library on demand (deduped by lazy-libs.js), then render.
        if (typeof window.poznoteEnsureMermaid === 'function') {
            if (!initMermaid._loading) {
                initMermaid._loading = true;
                window.poznoteEnsureMermaid().then(function () {
                    initMermaid._loading = false;
                    initMermaid();
                }, function (error) {
                    initMermaid._loading = false;
                    console.error('Could not load Mermaid:', error);
                });
            }
            return;
        }

        // Fallback for pages that include Mermaid statically (async/defer tag).
        if (retryCount < 10) {
            setTimeout(function () {
                initMermaid(retryCount + 1);
            }, 200);
        }
        return;
    }

    function renderMermaidError(node, err, source) {
        var msg = 'Mermaid: syntax error.';
        try {
            if (err) {
                if (typeof err === 'string') msg = err;
                else if (err.str) msg = err.str;
                else if (err.message) msg = err.message;
            }
        } catch (e) {
            console.debug('markdown-parser: renderMermaidError() failed:', e);
        }

        // Replace with readable error output using existing code block styling
        node.classList.remove('mermaid');
        node.innerHTML =
            '<pre><code class="language-text">' +
            _mdEscapeHtml(msg) +
            (source ? ('\n\n' + _mdEscapeHtml(source)) : '') +
            '</code></pre>';
    }

    // Also support Mermaid blocks rendered as regular code blocks
    // e.g. <pre><code class="language-mermaid">...</code></pre>
    try {
        var codeNodes = document.querySelectorAll('pre > code, code');
        for (var i = 0; i < codeNodes.length; i++) {
            var codeNode = codeNodes[i];
            if (!codeNode || !codeNode.classList) continue;

            var isMermaidCode = codeNode.classList.contains('language-mermaid') ||
                codeNode.classList.contains('lang-mermaid') ||
                codeNode.classList.contains('mermaid');

            if (!isMermaidCode) continue;

            // If it's already inside a .mermaid container, leave it alone
            if (codeNode.closest && codeNode.closest('.mermaid')) continue;

            var pre = codeNode.parentElement && codeNode.parentElement.tagName === 'PRE'
                ? codeNode.parentElement
                : (codeNode.closest ? codeNode.closest('pre') : null);

            var diagramText = codeNode.textContent || '';
            if (!diagramText.trim()) continue;

            var mermaidDiv = document.createElement('div');
            mermaidDiv.className = 'mermaid';
            mermaidDiv.textContent = diagramText;
            // Persist the original diagram source so re-renders don't try to parse the rendered SVG.
            mermaidDiv.setAttribute('data-mermaid-source', diagramText.trim());

            if (pre && pre.parentNode) {
                pre.parentNode.replaceChild(mermaidDiv, pre);
            } else if (codeNode.parentNode) {
                codeNode.parentNode.replaceChild(mermaidDiv, codeNode);
            }
        }
    } catch (e0) {
        // Non-fatal: continue with normal Mermaid initialization
        console.debug('markdown-parser: renderMermaidError() failed:', e0);
    }

    // Colours come from the active theme's tokens (js/mermaid-theme.js). `theme`
    // is the key of those resolved colours, so a theme switch redraws.
    var mermaidTheme = typeof window.poznoteMermaidTheme === 'function' ? window.poznoteMermaidTheme() : null;
    var isDarkTheme = document.documentElement.getAttribute('data-theme') === 'dark';
    var mermaidConfig = mermaidTheme ? mermaidTheme.config : {
        startOnLoad: false,
        theme: isDarkTheme ? 'dark' : 'default',
        flowchart: {
            htmlLabels: false
        }
    };
    var theme = mermaidTheme ? mermaidTheme.key : mermaidConfig.theme;

    // Initialize Mermaid only once per theme to prevent issues with re-initialization
    if (!window.mermaidInitialized || window.mermaidTheme !== theme) {
        mermaid.initialize(mermaidConfig);
        window.mermaidInitialized = true;
        window.mermaidTheme = theme;
    }

    // Validate diagrams first (gives a clearer error than Mermaid's default icon)
    var mermaidNodes = Array.prototype.slice.call(document.querySelectorAll('.mermaid'));
    if (mermaidNodes.length === 0) return;

    // Build a list of nodes that actually need rendering.
    // Important: if a node is already rendered (SVG / data-processed) but the source is missing,
    // do NOT try to re-parse its textContent (it will be SVG/CSS text and will error).
    var nodesToRender = [];
    for (var j = 0; j < mermaidNodes.length; j++) {
        var n = mermaidNodes[j];
        var existingSource = (n.getAttribute('data-mermaid-source') || '').trim();
        var alreadyRendered = false;
        try {
            alreadyRendered = !!(n.getAttribute && n.getAttribute('data-processed')) ||
                (n.querySelector && n.querySelector('svg')) ||
                (typeof n.innerHTML === 'string' && n.innerHTML.indexOf('<svg') !== -1);
        } catch (eRenderCheck) {
            alreadyRendered = false;
        }

        var renderedTheme = '';
        try {
            renderedTheme = (n.getAttribute('data-mermaid-render-theme') || '').trim();
        } catch (eThemeRead) {
            renderedTheme = '';
        }

        // If already rendered and theme hasn't changed, leave it alone.
        // This prevents re-parsing SVG textContent and avoids flicker.
        if (alreadyRendered && renderedTheme === theme) {
            continue;
        }

        // If we don't have a saved source, only try fallback for NOT-rendered nodes.
        // Rendered nodes without a source must stay as-is.
        if (!existingSource) {
            if (alreadyRendered) {
                continue;
            }
            var fallbackSource = (n.textContent || '').trim();
            if (!fallbackSource) continue;
            n.setAttribute('data-mermaid-source', fallbackSource);
            existingSource = fallbackSource;
        }

        // At this point, we have a source and we want to (re)render.
        // Mermaid will skip nodes marked as processed, so clear it when re-rendering.
        try {
            n.removeAttribute('data-processed');
        } catch (eProcessed) {
            console.debug('markdown-parser: fallbackSource() failed:', eProcessed);
        }

        n.textContent = _mdNormalizeMermaidSourceForRendering(existingSource);
        nodesToRender.push(n);
    }

    if (nodesToRender.length === 0) return;

    try {
        // If mermaid.parse is available, validate each diagram and render only valid ones
        if (typeof mermaid.parse === 'function' && typeof Promise !== 'undefined') {
            var validNodes = [];
            var checks = nodesToRender.map(function (node) {
                var src = node.getAttribute('data-mermaid-source') || '';
                var renderSrc = _mdNormalizeMermaidSourceForRendering(src);
                if (!src.trim()) return Promise.resolve();
                return Promise.resolve(mermaid.parse(renderSrc))
                    .then(function () {
                        // Ensure the node contains only the source text when (re)rendering
                        // and that it won't be skipped due to a stale processed flag.
                        try { node.removeAttribute('data-processed'); } catch (eDp1) {
                            console.debug('markdown-parser: fallbackSource() failed:', eDp1);
                        }
                        node.textContent = renderSrc;
                        validNodes.push(node);
                    })
                    .catch(function (err) {
                        renderMermaidError(node, err, src);
                    });
            });

            Promise.all(checks).then(function () {
                if (!validNodes.length) return;
                return mermaid.run({
                    nodes: validNodes,
                    suppressErrors: true
                }).then(function () {
                    for (var k = 0; k < validNodes.length; k++) {
                        try {
                            validNodes[k].setAttribute('data-mermaid-render-theme', theme);
                        } catch (eSetTheme1) {
                            console.debug('markdown-parser: fallbackSource() failed:', eSetTheme1);
                        }
                    }
                    _mdDecorateMermaidForZoom(validNodes);
                });
            }).catch(function (e1) {
                console.error('Mermaid rendering failed', e1);
            });
        } else {
            mermaid.run({
                nodes: nodesToRender,
                suppressErrors: true
            }).then(function () {
                for (var k2 = 0; k2 < nodesToRender.length; k2++) {
                    try {
                        nodesToRender[k2].setAttribute('data-mermaid-render-theme', theme);
                    } catch (eSetTheme2) {
                        console.debug('markdown-parser: fallbackSource() failed:', eSetTheme2);
                    }
                }
                _mdDecorateMermaidForZoom(nodesToRender);
            });
        }
    } catch (e) {
        // Fallback for older versions
        try {
            if (!window.mermaidInitialized || window.mermaidTheme !== theme) {
                mermaid.initialize(mermaidConfig);
                window.mermaidInitialized = true;
                window.mermaidTheme = theme;
            }
            mermaid.init(undefined, nodesToRender);
            for (var k3 = 0; k3 < nodesToRender.length; k3++) {
                try {
                    nodesToRender[k3].setAttribute('data-mermaid-render-theme', theme);
                } catch (eSetTheme3) {
                    console.debug('markdown-parser: fallbackSource() failed:', eSetTheme3);
                }
            }
            _mdDecorateMermaidForZoom(nodesToRender);
        } catch (e2) {
            console.error('Mermaid initialization failed', e2);
        }
    }

    // Render math equations with KaTeX
    if (typeof renderMathInElement === 'function') {
        try {
            renderMathInElement(document.body);
        } catch (mathError) {
            console.error('Math rendering failed', mathError);
        }
    }
}

/*
 * Pure helpers used by parseMarkdown(). They hold no parser state, so they live
 * at module scope: defining them once (instead of on every parseMarkdown call)
 * keeps the parser body about the block grammar itself. The _md prefix is
 * required, not cosmetic: index_js.php concatenates every js/*.js file into a
 * single scope, where plain names like _mdDecodeHtmlEntities would collide with
 * another module (js/excalidraw.js defines its own).
 */

function _mdTryParseInternalNoteId(url) {
    if (!url) return null;

    // Accept common internal patterns like:
    // - index.php?note=123
    // - /index.php?note=123
    // - index.php?workspace=Foo&note=123
    // - ?note=123
    const match = String(url).match(/(?:^|\/)?index\.php\?[^\s#]*\bnote=(\d+)\b|^\?[^\s#]*\bnote=(\d+)\b/);
    const id = match ? (match[1] || match[2]) : null;
    return id ? parseInt(id, 10) : null;
}

// A link to a folder ("Link to folder", js/note-reference.js):
// index.php?kanban=<id>, with or without a workspace
function _mdTryParseInternalFolderId(url) {
    if (!url) return null;
    const match = String(url).match(/(?:^|\/)index\.php\?(?:[^\s#]*&)?kanban=(\d+)(?:[&#]|$)/);
    return match ? parseInt(match[1], 10) : null;
}

/**
 * A link target the preview may turn into a real link.
 *
 * Everything is allowed (relative links, mailto:, obsidian://, ...) except the
 * schemes that run in this page instead of going somewhere. The browser
 * ignores control characters and spaces before a URL, and a tab or a line
 * break inside the scheme, so they are removed before looking at it.
 */
function _mdIsSafeLinkUrl(url) {
    var compact = String(url).replace(/[\u0000-\u0020\u007f]+/g, '').toLowerCase();
    return !/^(?:javascript|vbscript|data):/.test(compact);
}

/**
 * Escape text for an element or a quoted attribute, leaving the character
 * references the author wrote (&amp;, &nbsp;, &#169;) as they are: they stand
 * for a character, never for markup.
 */
function _mdEscapeInlineText(text) {
    return String(text)
        .replace(/&(?!(?:#x[0-9a-f]+|#\d+|[a-z][a-z0-9]*);)/gi, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

/**
 * The parser sets images, links and HTML tags aside as placeholders
 * (\x00PIMG0\x00...) and puts the HTML back at the end, several passes deep
 * so that an image inside a link's text comes back too. A placeholder that
 * ended up inside an attribute value of another protected element (a link
 * title "![x](y)", a <video class="..."> holding an image) would come back
 * as a tag whose quotes close that attribute: the image address then becomes
 * attributes of the outer tag, event handlers included (GHSA-x48q-93v5-66f2).
 *
 * Inside every tag of the given HTML, each placeholder in a quoted value
 * becomes the escaped text resolve() returns for it (the Markdown it stood
 * for, which holds no quote once escaped), and one outside a quoted value is
 * dropped. Placeholders in the content between tags are left for the restore
 * step. Same rules as markdownNeutralizeTagPlaceholders() in
 * markdown_parser.php.
 */
var _MD_PLACEHOLDER_AT = /\x00[A-Z]+\d+\x00/y;

function _mdResolveAttributePlaceholders(value, resolve) {
    for (var pass = 0; pass < 8 && value.indexOf('\x00') !== -1; pass++) {
        value = value.replace(/\x00[A-Z]+\d+\x00/g, function (placeholder) {
            return String(resolve(placeholder) || '');
        });
    }
    return value.replace(/\x00/g, '');
}

function _mdNeutralizeTagPlaceholders(html, resolve) {
    html = String(html);
    if (html.indexOf('\x00') === -1) return html;
    var out = '';
    var inTag = false;
    var quote = '';
    var i = 0;
    while (i < html.length) {
        var ch = html.charAt(i);
        if (ch === '\x00') {
            _MD_PLACEHOLDER_AT.lastIndex = i;
            var match = _MD_PLACEHOLDER_AT.exec(html);
            if (match) {
                if (!inTag) {
                    out += match[0];
                } else if (quote) {
                    out += _mdResolveAttributePlaceholders(match[0], resolve);
                }
                i += match[0].length;
                continue;
            }
            if (inTag) {
                i++;
                continue;
            }
        }
        if (!inTag) {
            if (ch === '<' && /[A-Za-z/!?]/.test(html.charAt(i + 1))) inTag = true;
        } else if (quote) {
            if (ch === quote) quote = '';
        } else if (ch === '"' || ch === "'") {
            quote = ch;
        } else if (ch === '>') {
            inTag = false;
        }
        out += ch;
        i++;
    }
    return out;
}

/**
 * Bold, italic, strikethrough and highlight, on text already escaped.
 */
function _mdApplyInlineEmphasis(text) {
    // Bold and italic
    text = text.replace(/\*\*\*([^\*]+)\*\*\*/g, '<strong><em>$1</em></strong>');
    text = text.replace(/(^|[^A-Za-z0-9_])___(?=\S)([\s\S]*?\S)___(?![A-Za-z0-9_])/g, '$1<strong><em>$2</em></strong>');
    text = text.replace(/\*\*([^\*]+)\*\*/g, '<strong>$1</strong>');
    text = text.replace(/(^|[^A-Za-z0-9_])__(?=\S)([\s\S]*?\S)__(?![A-Za-z0-9_])/g, '$1<strong>$2</strong>');
    text = text.replace(/\*([^\*]+)\*/g, '<em>$1</em>');
    text = text.replace(/(^|[^A-Za-z0-9_])_(?=\S)([\s\S]*?\S)_(?![A-Za-z0-9_])/g, '$1<em>$2</em>');

    // Strikethrough
    text = text.replace(/~~([^~]+)~~/g, '<del>$1</del>');

    // Highlight
    text = text.replace(/==([^=]+)==/g, '<mark>$1</mark>');

    return text;
}

/**
 * The text of a [text](url) link as HTML.
 *
 * A link is taken out of the stream before anything is escaped, so its text
 * is escaped here. The inline tags the rest of a note may use (a coloured
 * <span style="...">, <u>, <br>) and its emphasis (**bold**, ...) keep working
 * inside it; any other markup is shown as the text it is.
 */
function _mdRenderLinkText(linkText) {
    var tagRegex = /<span\s+style="([^"]+)">|<\/span>|<br\s*\/?>|<u(?=[\s/>])([^>]*)>|<\/u>/gi;
    var html = '';
    var open = [];
    var last = 0;
    var match;

    // Tags and addresses are set aside during the emphasis passes: a "*" or a
    // "_" in a style or an address is not emphasis.
    var setAside = [];
    function protect(piece) {
        setAside.push(piece);
        return '\x00LNKTXT' + (setAside.length - 1) + '\x00';
    }

    linkText = String(linkText);
    while ((match = tagRegex.exec(linkText)) !== null) {
        html += _mdEscapeInlineText(linkText.slice(last, match.index));
        last = tagRegex.lastIndex;

        var tag = match[0].toLowerCase();
        if (tag.indexOf('<span') === 0) {
            html += protect('<span style="' + _mdEscapeHtml(match[1]) + '">');
            open.push('span');
        } else if (tag.indexOf('<br') === 0) {
            html += protect('<br>');
        } else if (tag.indexOf('<u') === 0) {
            html += protect('<u' + _mdSanitizePassthroughTagAttrs('u', match[2] || '') + '>');
            open.push('u');
        } else {
            // A closing tag only closes what this text opened
            var name = tag === '</span>' ? 'span' : 'u';
            if (open.length && open[open.length - 1] === name) {
                open.pop();
                html += protect('</' + name + '>');
            } else {
                html += _mdEscapeInlineText(match[0]);
            }
        }
    }
    html += _mdEscapeInlineText(linkText.slice(last));

    html = html.replace(/((?:^|[\s(])[*_~]*)(https?:\/\/(?:(?!&lt;|&gt;)[^\s<\x00])+)/g, function (whole, prefix, url) {
        var parts = _mdSplitAutolinkTrailing(url);
        return parts[0] ? prefix + protect(parts[0]) + parts[1] : whole;
    });
    html = _mdApplyInlineEmphasis(html);
    html = html.replace(/\x00LNKTXT(\d+)\x00/g, function (whole, index) {
        return setAside[parseInt(index, 10)];
    });

    while (open.length) {
        html += '</' + open.pop() + '>';
    }

    return html;
}

/**
 * For a URL taken from text that is already HTML-escaped (& < >) and about to
 * be written inside a quoted attribute: the quotes are what is left to escape.
 */
function _mdEscapeAttributeQuotes(value) {
    return String(value).replace(/"/g, '&quot;').replace(/'/g, '&#039;');
}

function _mdIsPlainCodeBlockLanguage(language) {
    const normalizedLanguage = language ? language.trim().toLowerCase() : '';
    return normalizedLanguage === 'normal' || normalizedLanguage === 'code';
}

function _mdIsSyntaxHighlightLanguage(language) {
    const normalizedLanguage = language ? language.trim().toLowerCase() : '';
    if (!normalizedLanguage) return false;

    if (typeof hljs !== 'undefined' && hljs && typeof hljs.getLanguage === 'function') {
        return !!hljs.getLanguage(normalizedLanguage);
    }

    const fallbackLanguages = {
        bash: true, sh: true, c: true, cpp: true, 'c++': true, csharp: true, cs: true, 'c#': true,
        css: true, diff: true, patch: true, go: true, graphql: true, gql: true, ini: true,
        java: true, javascript: true, js: true, jsx: true, mjs: true, cjs: true, json: true,
        kotlin: true, less: true, lua: true, makefile: true, markdown: true, md: true,
        objectivec: true, objc: true, perl: true, php: true, 'php-template': true,
        plaintext: true, text: true, txt: true, python: true, py: true, gyp: true, ipython: true,
        'python-repl': true, pycon: true, r: true, ruby: true, rb: true, rust: true, rs: true,
        scss: true, shell: true, console: true, shellsession: true, sql: true, swift: true,
        typescript: true, ts: true, tsx: true, mts: true, cts: true, vbnet: true, wasm: true,
        xml: true, html: true, xhtml: true, svg: true, yaml: true, yml: true,
        toml: true, terraform: true, hcl: true, tf: true, tfvars: true, hcl2: true
    };

    return !!fallbackLanguages[normalizedLanguage];
}

// A block whose text takes formatting (bold, italic, highlight, colour...):
// no language, "code" / "normal", or a language nothing colours. A bare ```
// counts, as in markdown_parser.php and in the editor's views.
function _mdIsPlainFormattingCodeBlockLanguage(language) {
    const normalizedLanguage = language ? language.trim().toLowerCase() : '';
    return normalizedLanguage === '' || _mdIsPlainCodeBlockLanguage(normalizedLanguage) || !_mdIsSyntaxHighlightLanguage(normalizedLanguage);
}

function _mdGetPlainCodeBlockDisplayLanguage(language) {
    if (_mdIsPlainCodeBlockLanguage(language)) {
        return 'CODE';
    }

    return language ? language.trim() : 'CODE';
}

function _mdApplyPlainCodeInlineStyles(html) {
    return String(html || '')
        .replace(/\*\*\*(?=\S)([\s\S]*?\S)\*\*\*/g, '<strong><em>$1</em></strong>')
        .replace(/\*\*(?=\S)([\s\S]*?\S)\*\*/g, '<strong>$1</strong>')
        .replace(/(?<!\*)\*(?!\*)(?=\S)([\s\S]*?\S)(?<!\*)\*(?!\*)/g, '<em>$1</em>')
        .replace(/~~(?=\S)([\s\S]*?\S)~~/g, '<del>$1</del>')
        .replace(/==(?=\S)([\s\S]*?\S)==/g, '<mark>$1</mark>')
        .replace(/&lt;u&gt;(?=\S)([\s\S]*?\S)&lt;\/u&gt;/gi, '<u>$1</u>');
}

function _mdRenderPlainCodeBlockContent(code) {
    var protectedSpans = [];
    var spanIndex = 0;
    var text = String(code || '').replace(/<span\s+style=(["'])(.*?)\1>([^<]*)<\/span>/gi, function (match, quote, styleAttr, content) {
        var placeholder = '\x00MDCODESPAN' + spanIndex + '\x00';
        var spanContent = _mdApplyPlainCodeInlineStyles(_mdEscapeHtml(content));
        protectedSpans[spanIndex] = '<span style="' + _mdEscapeHtml(styleAttr) + '">' + spanContent + '</span>';
        spanIndex++;
        return placeholder;
    });

    var html = _mdApplyPlainCodeInlineStyles(_mdEscapeHtml(text));
    return html.replace(/\x00MDCODESPAN(\d+)\x00/g, function (match, index) {
        return protectedSpans[parseInt(index, 10)] || match;
    });
}

function _mdIsSafeExcalidrawUrl(src) {
    var value = String(src || '').trim();
    return /^(https?:\/\/|\/|\.\/|\.\.\/)/i.test(value) || /^data:image\/(png|jpeg|jpg|gif|webp);base64,/i.test(value);
}

function _mdIsDangerousExcalidrawAttributeValue(value) {
    return /javascript:|vbscript:|data:(?!image\/)/i.test(String(value || ''));
}

function _mdGetSafeExcalidrawAttrs(element, allowedAttrs) {
    var attrs = [];
    for (var i = 0; i < allowedAttrs.length; i++) {
        var attrName = allowedAttrs[i];
        if (!element.hasAttribute(attrName)) {
            continue;
        }

        var attrValue = element.getAttribute(attrName) || '';
        if (attrName === 'src' && !_mdIsSafeExcalidrawUrl(attrValue)) {
            continue;
        }
        if (attrName !== 'data-excalidraw' && _mdIsDangerousExcalidrawAttributeValue(attrValue)) {
            continue;
        }

        attrs.push(attrName + '="' + _mdEscapeHtml(attrValue) + '"');
    }
    return attrs.length ? ' ' + attrs.join(' ') : '';
}

function _mdSanitizeExcalidrawContainerHtml(html, markdownExcalidrawIndex) {
    var template = document.createElement('template');
    template.innerHTML = String(html || '').trim();
    var container = template.content.firstElementChild;
    if (!container || container.tagName !== 'DIV' || !container.classList.contains('excalidraw-container')) {
        return _mdEscapeHtml(html);
    }

    var divAttrs = _mdGetSafeExcalidrawAttrs(container, ['id', 'class', 'style', 'data-diagram-id', 'data-excalidraw', 'contenteditable']);
        if (typeof markdownExcalidrawIndex === 'number' && !isNaN(markdownExcalidrawIndex)) {
            divAttrs += ' data-markdown-excalidraw-index="' + markdownExcalidrawIndex + '"';
        }
    var childHtml = '';

    Array.prototype.forEach.call(container.childNodes, function (child) {
        if (child.nodeType === Node.TEXT_NODE) {
            childHtml += _mdEscapeHtml(child.textContent || '');
            return;
        }
        if (child.nodeType !== Node.ELEMENT_NODE) {
            return;
        }

        var tagName = child.tagName.toLowerCase();
        if (tagName === 'img') {
            childHtml += '<img' + _mdGetSafeExcalidrawAttrs(child, ['src', 'alt', 'title', 'class', 'style', 'width', 'height', 'data-is-excalidraw', 'data-excalidraw-note-id', 'loading', 'decoding']) + '>';
        } else if (tagName === 'i') {
            childHtml += '<i' + _mdGetSafeExcalidrawAttrs(child, ['class', 'style']) + '></i>';
        } else if (tagName === 'p') {
            childHtml += '<p' + _mdGetSafeExcalidrawAttrs(child, ['class', 'style']) + '>' + _mdEscapeHtml(child.textContent || '') + '</p>';
        } else if (tagName === 'div' && child.classList.contains('excalidraw-data')) {
            childHtml += '<div' + _mdGetSafeExcalidrawAttrs(child, ['class', 'style']) + '>' + _mdEscapeHtml(child.textContent || '') + '</div>';
        }
    });

    return '<div' + divAttrs + '>' + childHtml + '</div>';
}

// An attachment card ("Attachment links as cards", js/attachments.js), the
// same rules as sanitizeMarkdownAttachmentCard() of markdown_parser.php
var _MD_ATTACHMENT_CARD_LINE = /^[ \t]*<a\s+class="attachment-card(?:\s+attachment-card-([a-z]+))?"\s+href="([^"\n]*)"\s*>([^<\n]*)<\/a>[ \t]*$/gm;
var _MD_ATTACHMENT_CARD_KINDS = ['pdf', 'doc', 'sheet', 'slides', 'archive', 'image', 'audio', 'video', 'code', 'text', 'file'];
// A plain link to an attachment alone on its line, drawn as a card while
// "Attachment links as cards" is on (build/markdown-editor/src/live-preview.js
// has the same rule for the Live preview and Rich text views)
var _MD_ATTACHMENT_LINK_LINE = /^ {0,3}\[((?:[^\]\n\\]|\\.)+)\]\((\/api\/v1\/notes\/\d+\/attachments\/[A-Za-z0-9_-]+)\)[ \t]*$/gm;

function _mdAttachmentLinksAsCards() {
    return !!(window.POZNOTE_CONFIG && window.POZNOTE_CONFIG.attachmentLinksAsCards === true);
}

function _mdDecodeEntities(text) {
    var template = document.createElement('textarea');
    template.innerHTML = String(text || '');
    return template.value;
}

function _mdSanitizeAttachmentCard(match, kind, href, label) {
    var url = _mdDecodeEntities(href);
    if (!/^\/api\/v1\/notes\/\d+\/attachments\/[A-Za-z0-9_-]+$/.test(url)) return null;
    var safeKind = _MD_ATTACHMENT_CARD_KINDS.indexOf(kind) !== -1 ? kind : 'file';
    // The setting off (and only where the page says so: elsewhere the flag is
    // absent): the card is drawn as the plain link it stands for, the source
    // keeping its card. The Live preview and Rich text views show the link
    // alone (renderMediaLine() of build/markdown-editor/src/live-preview.js).
    if (window.POZNOTE_CONFIG && window.POZNOTE_CONFIG.attachmentLinksAsCards === false) {
        return '<p class="attachment-card-line-off"><a href="' + _mdEscapeHtml(url) + '" target="_blank" rel="noopener">' +
            _mdEscapeHtml(_mdDecodeEntities(label)) + '</a></p>';
    }
    // "Attachment previews" on: the preview of the file in place of the card
    // (window.poznoteAttachmentCardPreviewHtml(), js/attachments.js), when it
    // has one; the source keeps the card
    var preview = typeof window.poznoteAttachmentCardPreviewHtml === 'function'
        ? window.poznoteAttachmentCardPreviewHtml(url, _mdDecodeEntities(label))
        : null;
    if (preview) return '<div class="attachment-card-line">' + preview + '</div>';
    return '<div class="attachment-card-line"><a class="attachment-card attachment-card-' + safeKind + '" href="' +
        _mdEscapeHtml(url) + '">' + _mdEscapeHtml(_mdDecodeEntities(label)) + '</a></div>';
}

// Rebuild an embedded task-list marker from scratch (only the numeric id
// and the fallback label are kept), so no attacker-controlled markup from
// the markdown source survives.
function _mdSanitizeTaskListEmbedHtml(html) {
    var template = document.createElement('template');
    template.innerHTML = String(html || '').trim();
    var container = template.content.firstElementChild;
    var embedNoteId = container ? (container.getAttribute('data-task-embed') || '') : '';
    if (!container || container.tagName !== 'DIV' || !/^\d+$/.test(embedNoteId)) {
        return _mdEscapeHtml(html);
    }
    var link = container.querySelector('a');
    var label = link ? (link.textContent || '') : '';
    return '<div class="tasklist-embed" data-task-embed="' + embedNoteId + '" contenteditable="false">'
        + '<a class="tasklist-embed-link" href="index.php?note=' + embedNoteId + '">' + _mdEscapeHtml(label) + '</a></div>';
}

// A note embedded in this one (discussion 1853), on a line of its own, in
// one of two forms:
// - the marker the "Embed note" entry of the slash menu writes, which names
//   the note by its id, so it survives a rename or a move:
//   <div class="note-embed" data-note-embed="12" data-section="setup"><a class="note-embed-link" href="index.php?note=12#section-setup">Title</a></div>
// - the Obsidian form typed by hand, ![[Title]], ![[Folder/Title#Section]]
//   (an alias after | is ignored), resolved by its path when it is drawn.
// Both are rebuilt here into the same block, from the id, the path, the
// section and the label alone. js/note-embed.js fills it with the note;
// public pages (lib/note-embed.php) and exports keep the fallback link.
var _MD_NOTE_EMBED_LINE = /^[ \t]*<div\s+class="note-embed"[^>\n]*>[^\n]*<\/div>[ \t]*$/gm;
var _MD_NOTE_EMBED_WIKI_LINE = /^[ \t]{0,3}!\[\[([^\]\n|#]+)(?:#([^\]\n|]*))?(?:\|[^\]\n]*)?\]\][ \t]*$/gm;
// ![[photo.png]] is a file of an Obsidian vault, not a note
var _MD_NOTE_EMBED_FILE_TARGET = /\.(?:png|jpe?g|gif|webp|svg|bmp|avif|ico|pdf|mp3|wav|m4a|ogg|oga|flac|aac|mp4|webm|mov|m4v|zip|excalidraw|canvas)$/i;
var _MD_SECTION_SLUG_MAX_LENGTH = 80;

// Block references (discussion 1853, the Obsidian syntax): " ^id" at the end
// of a paragraph or list item line names that block, and "^id" alone on a
// line names the block just above it (a table, a code block, a quote, a
// list). The marker is not shown: it becomes an empty anchor carrying the id,
// and js/note-embed.js (lib/note-embed.php on a public page) takes the block
// it marks when an embed names "^id" as its section. An id has letters,
// digits and dashes, at least one letter ("2 ^10" stays text), 64 at most.
// Not on a heading (embedded by its section) nor a table row, as in Obsidian.
var _MD_BLOCK_ID_LINE = /^[ \t]{0,3}\^([A-Za-z0-9-]{1,64})[ \t]*$/gm;
var _MD_BLOCK_ID_END = /^((?! {0,3}#{1,6}(?:[ \t]|$))(?![ \t]*\|).*?\S)[ \t]+\^([A-Za-z0-9-]{1,64})[ \t]*$/gm;

function _mdIsBlockId(id) {
    return /[A-Za-z]/.test(String(id || ''));
}

function _mdBlockAnchorHtml(id) {
    return '<span class="md-block-id" data-block-id="' + _mdEscapeHtml(id) + '"></span>';
}

// The slug a heading's text gives (poznoteSectionSlug() of js/outline-panel.js,
// which is not on every page that parses Markdown)
function _mdSectionSlug(text) {
    var plain = String(text || '');
    try {
        plain = plain.normalize('NFD').replace(/[̀-ͯ]/g, '');
    } catch (e) {
        // no NFD: the pass below still gives a usable slug
    }
    return plain.toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, _MD_SECTION_SLUG_MAX_LENGTH)
        .replace(/-+$/, '');
}

function _mdNoteEmbedHtml(target) {
    var section = String(target.section || '').trim();
    var sectionAttr = section ? ' data-section="' + _mdEscapeHtml(section) + '"' : '';
    var label = String(target.label || '').trim();
    if (target.id) {
        // A block (^id) is not a heading the note can scroll to
        var slug = section.charAt(0) === '^' ? '' : _mdSectionSlug(section);
        var hash = slug ? '#section-' + slug : '';
        return '<div class="note-embed" data-note-embed="' + target.id + '"' + sectionAttr + ' contenteditable="false">'
            + '<a class="note-embed-link" href="index.php?note=' + target.id + hash + '">' + _mdEscapeHtml(label) + '</a></div>';
    }
    return '<div class="note-embed" data-note-embed-path="' + _mdEscapeHtml(target.path) + '"' + sectionAttr + ' contenteditable="false">'
        + '<span class="note-embed-link">' + _mdEscapeHtml(label || target.path) + '</span></div>';
}

// The marker line, or null when it is not one (it then stays as text)
function _mdSanitizeNoteEmbedHtml(html) {
    var template = document.createElement('template');
    template.innerHTML = String(html || '').trim();
    var container = template.content.firstElementChild;
    var noteId = container ? (container.getAttribute('data-note-embed') || '') : '';
    if (!container || container.tagName !== 'DIV' || !/^\d+$/.test(noteId)) return null;
    var link = container.querySelector('a');
    return _mdNoteEmbedHtml({
        id: noteId,
        section: container.getAttribute('data-section') || '',
        label: link ? (link.textContent || '') : ''
    });
}

// The Obsidian form, or null for a file of the vault
function _mdNoteEmbedFromWikiLine(path, section) {
    var target = String(path || '').trim();
    if (!target || _MD_NOTE_EMBED_FILE_TARGET.test(target)) return null;
    var name = target.split('/').pop();
    var heading = String(section || '').trim();
    return _mdNoteEmbedHtml({
        path: target,
        section: heading,
        label: heading ? name + ' › ' + heading : name
    });
}

// <p align="…">text</p> on a line of its own, once HTML-escaped
var _MD_ALIGNED_LINE_REGEX = /^ {0,3}&lt;p\s+align\s*=\s*(?:"|'|&quot;|&#0?39;)?(left|center|right|justify)(?:"|'|&quot;|&#0?39;)?\s*&gt;(.*?)&lt;\/p&gt;\s*$/i;

// Attributes kept on raw <details>/<summary>/<u> tags: only `class`
// (safe token characters) and, for <details>, the boolean `open`. Inline
// event handlers, style, id, ... are dropped before the tag is re-emitted
// into innerHTML.
function _mdSanitizePassthroughTagAttrs(tag, attrs) {
    var safe = '';
    var classMatch = attrs.match(/(?:^|\s)class\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'=<>`]+))/i);
    if (classMatch) {
        var cls = (classMatch[1] || classMatch[2] || classMatch[3] || '').replace(/[^\w\s-]/g, '').trim();
        if (cls) safe += ' class="' + _mdEscapeHtml(cls) + '"';
    }
    if (tag === 'details' && /(?:^|\s)open(?=\s|=|\/|$)/i.test(attrs)) {
        safe += ' open';
    }
    return safe;
}

// A <details> written by hand (pasted from GitHub, Obsidian...) is drawn as
// the toggle the slash menu writes (#1894): it takes the classes that
// css/components/toggle-block.css and js/toggle-block.js read, and one with
// no <summary> gets the title a browser would show, "Details". Only the
// rendered HTML changes, never the note.
function _mdToggleClassed(tagHtml, wanted, skip) {
    var match = /^<(\w+)(?: class="([^"]*)")?/.exec(tagHtml);
    var classes = match && match[2] ? match[2].split(/\s+/) : [];
    if (classes.indexOf(wanted) !== -1 || classes.indexOf(skip) !== -1) return tagHtml;
    classes.push(wanted);
    var rest = tagHtml.slice(match[0].length);
    return '<' + match[1] + ' class="' + classes.join(' ').trim() + '"' + rest;
}

function _mdToggleDefaultSummary() {
    var label = window.t ? window.t('editor.toggle_details', null, 'Details') : 'Details';
    return '<summary class="toggle-header">' + _mdEscapeHtml(label) + '</summary>';
}

function _mdDecodeHtmlEntities(value) {
    if (!value || value.indexOf('&') === -1) return value || '';
    var namedEntities = {
        amp: '&',
        lt: '<',
        gt: '>',
        quot: '"',
        apos: "'",
        nbsp: ' '
    };

    return String(value).replace(/&(#x[0-9a-f]+|#\d+|[a-z][a-z0-9]+);/gi, function (match, entity) {
        var normalized = entity.toLowerCase();
        if (normalized.charAt(0) === '#') {
            var codePoint = normalized.charAt(1) === 'x'
                ? parseInt(normalized.slice(2), 16)
                : parseInt(normalized.slice(1), 10);

            if (Number.isFinite(codePoint) && codePoint >= 0 && codePoint <= 0x10ffff) {
                return String.fromCodePoint(codePoint);
            }

            return match;
        }

        return Object.prototype.hasOwnProperty.call(namedEntities, normalized) ? namedEntities[normalized] : match;
    });
}

function _mdGetTagAttribute(attrs, name) {
    var escapedName = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    var re = new RegExp("(?:^|\\s)" + escapedName + "\\s*=\\s*([\"'])(.*?)\\1", 'i');
    var match = attrs.match(re);
    return match ? match[2] : '';
}

function _mdIsAllowedIframeSrc(src) {
    src = (src || '').trim();
    if (!src) return false;

    var lowerSrc = src.toLowerCase();
    var isLocalAudioPlayer = /^(?:\/|\.\/|\.\.\/)?audio_player\.php(?:[?#]|$)/.test(lowerSrc);
    if (isLocalAudioPlayer) return true;

    var allowedDomains = window.ALLOWED_IFRAME_DOMAINS || [];
    try {
        var parsed = new URL(src, window.location.origin);
        var host = parsed.hostname.toLowerCase();
        return allowedDomains.some(function (domain) {
            domain = String(domain).toLowerCase();
            return host === domain || host.endsWith('.' + domain);
        });
    } catch (e) {
        // Unparsable URL: never fall back to a substring match
        return false;
    }
}

/*
 * GitHub-style callout icons, keyed by callout type. Unknown/custom types fall
 * back to the note (info) icon.
 */
var _MD_CALLOUT_ICONS = {
    note: '<svg class="callout-icon-svg" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="M0 8a8 8 0 1 1 16 0A8 8 0 0 1 0 8Zm8-6.5a6.5 6.5 0 1 0 0 13 6.5 6.5 0 0 0 0-13ZM6.5 7.75A.75.75 0 0 1 7.25 7h1a.75.75 0 0 1 .75.75v2.75h.25a.75.75 0 0 1 0 1.5h-2a.75.75 0 0 1 0-1.5h.25v-2h-.25a.75.75 0 0 1-.75-.75ZM8 6a1 1 0 1 1 0-2 1 1 0 0 1 0 2Z"></path></svg>',
    tip: '<svg class="callout-icon-svg" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="M8 1.5c-2.363 0-4 1.69-4 3.75 0 .984.424 1.625.984 2.304l.214.253c.223.264.47.556.673.848.284.411.537.896.621 1.49a.75.75 0 0 1-1.484.211c-.04-.282-.163-.547-.37-.847a8.456 8.456 0 0 0-.542-.68c-.084-.1-.173-.205-.268-.32C3.201 7.75 2.5 6.766 2.5 5.25 2.5 2.31 4.863 0 8 0s5.5 2.31 5.5 5.25c0 1.516-.701 2.5-1.328 3.259-.095.115-.184.22-.268.319-.207.245-.383.453-.541.681-.208.3-.33.565-.37.847a.751.751 0 0 1-1.485-.212c.084-.593.337-1.078.621-1.489.203-.292.45-.584.673-.848.075-.088.147-.173.213-.253.561-.679.985-1.32.985-2.304 0-2.06-1.637-3.75-4-3.75ZM5.75 12h4.5a.75.75 0 0 1 0 1.5h-4.5a.75.75 0 0 1 0-1.5ZM6 15.25a.75.75 0 0 1 .75-.75h2.5a.75.75 0 0 1 0 1.5h-2.5a.75.75 0 0 1-.75-.75Z"></path></svg>',
    important: '<svg class="callout-icon-svg" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="M0 8a8 8 0 1 1 16 0A8 8 0 0 1 0 8Zm8-6.5a6.5 6.5 0 1 0 0 13 6.5 6.5 0 0 0 0-13ZM7.25 4.75v4.5a.75.75 0 0 0 1.5 0v-4.5a.75.75 0 0 0-1.5 0ZM8 12a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z"></path></svg>',
    warning: '<svg class="callout-icon-svg" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="M6.457 1.047c.659-1.234 2.427-1.234 3.086 0l6.082 11.378A1.75 1.75 0 0 1 14.082 15H1.918a1.75 1.75 0 0 1-1.543-2.575Zm1.763.707a.25.25 0 0 0-.44 0L1.698 13.132a.25.25 0 0 0 .22.368h12.164a.25.25 0 0 0 .22-.368Zm.53 3.996v2.5a.75.75 0 0 1-1.5 0v-2.5a.75.75 0 0 1 1.5 0ZM9 11a1 1 0 1 1-2 0 1 1 0 0 1 2 0Z"></path></svg>',
    caution: '<svg class="callout-icon-svg" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="M4.47.22A.75.75 0 0 1 5 0h6c.199 0 .389.079.53.22l4.25 4.25c.141.14.22.331.22.53v6a.75.75 0 0 1-.22.53l-4.25 4.25A.75.75 0 0 1 11 16H5a.75.75 0 0 1-.53-.22L.22 11.53A.75.75 0 0 1 0 11V5a.75.75 0 0 1 .22-.53Zm.84 1.28L1.5 5.31v5.38l3.81 3.81h5.38l3.81-3.81V5.31L10.69 1.5ZM8 4a.75.75 0 0 1 .75.75v3.5a.75.75 0 0 1-1.5 0v-3.5A.75.75 0 0 1 8 4Zm0 8a1 1 0 1 1 0-2 1 1 0 0 1 0 2Z"></path></svg>',
};

var _MD_CALLOUT_FOLD_ICON = '<svg class="callout-fold-icon" viewBox="0 0 16 16" width="12" height="12" aria-hidden="true"><path d="M12.78 5.22a.749.749 0 0 1 0 1.06l-4.25 4.25a.749.749 0 0 1-1.06 0L3.22 6.28a.749.749 0 1 1 1.06-1.06L8 8.939l3.72-3.72a.749.749 0 0 1 1.06 0Z"></path></svg>';

function _mdGetCalloutIconSvg(calloutType) {
    return _MD_CALLOUT_ICONS[calloutType] || _MD_CALLOUT_ICONS.note;
}
function _mdIsMermaidCodeBlockLanguage(language) {
    return !!language && language.trim().toLowerCase() === 'mermaid';
}

// Mermaid needs the raw arrows and quotes back: the source reaches this point
// already HTML-escaped, and mermaid parses the text itself.
function _mdUnescapeMermaidSource(codeContent) {
    return String(codeContent)
        .replace(/&lt;/g, '<')
        .replace(/&gt;/g, '>')
        .replace(/&amp;/g, '&')
        .replace(/&quot;/g, '"')
        .replace(/&#039;/g, "'");
}

/*
 * The code of a fence indented under a list item is indented with it: as in
 * CommonMark, each line loses the indentation of the opening fence, or what it
 * has of it, and keeps the rest. Same as markdownStripFenceIndent() in
 * markdown_parser.php.
 */
function _mdStripFenceIndent(line, fenceIndent) {
    var width = fenceIndent.replace(/\t/g, '    ').length;
    var column = 0;
    var length = 0;
    while (column < width && (line[length] === ' ' || line[length] === '\t')) {
        column += line[length] === '\t' ? 4 - column % 4 : 1;
        length++;
    }
    // A tab that ends past the fence leaves its last columns to the code
    return ' '.repeat(Math.max(0, column - width)) + line.slice(length);
}

/*
 * Renders one fenced code block (mermaid excluded, the caller handles that).
 * `withLanguageAttr` says whether a syntax-highlighted <pre> also carries
 * data-language: the closed-fence path emits it, the unclosed-fence fallback
 * historically does not. That difference is preserved here on purpose.
 */
function _mdRenderFencedCodeBlockHtml(codeContent, codeBlockLang, codeBlockStartLine, withLanguageAttr) {
    var codeLineAttr = ' data-line="' + codeBlockStartLine + '"';

    if (_mdIsPlainFormattingCodeBlockLanguage(codeBlockLang)) {
        // (a bare ``` has no badge and no line numbers: no data-language)
        if (!codeBlockLang || !codeBlockLang.trim()) {
            return '<pre' + codeLineAttr + '><code>' + _mdRenderPlainCodeBlockContent(codeContent) + '</code></pre>';
        }
        var plainCodeBlockLang = _mdEscapeHtml(_mdGetPlainCodeBlockDisplayLanguage(codeBlockLang));
        return '<pre' + codeLineAttr + ' data-language="' + plainCodeBlockLang + '"><code data-language="' + plainCodeBlockLang + '">' + _mdRenderPlainCodeBlockContent(codeContent) + '</code></pre>';
    }

    if (codeBlockLang && _mdIsSyntaxHighlightLanguage(codeBlockLang)) {
        var escapedCodeBlockLang = _mdEscapeHtml(codeBlockLang || '');
        var languageAttr = withLanguageAttr ? ' data-language="' + escapedCodeBlockLang + '"' : '';
        return '<pre' + codeLineAttr + languageAttr + '><code class="language-' + escapedCodeBlockLang + '">' + _mdEscapeHtml(codeContent) + '</code></pre>';
    }

    return '<pre' + codeLineAttr + '><code>' + _mdEscapeHtml(codeContent) + '</code></pre>';
}

/*
 * Builds the <table> markup from the collected rows. `renderCell` renders a
 * cell's inline markdown (parseMarkdown passes its applyInlineStyles closure).
 */
function _mdRenderTableHtml(tableRows, tableAlignments, tableStartLine, renderCell, columnWidths) {
    var widths = columnWidths || [];
    var columnCount = tableRows.reduce(function (count, row) { return Math.max(count, row.cells.length); }, 0);
    // In a box of its own, which scrolls sideways when the table does not fit
    // the note (css/markdown.css, #1701)
    var tableHtml = '<div class="markdown-table-scroll"><table data-start-line="' + tableStartLine + '"' +
        _mdTableWidthAttr(widths, columnCount) + '>';

    for (var r = 0; r < tableRows.length; r++) {
        var row = tableRows[r];
        var cellTag = (r === 0 && row.isHeader) ? 'th' : 'td';

        tableHtml += '<tr>';
        for (var c = 0; c < row.cells.length; c++) {
            var alignment = tableAlignments[c];
            var cellHtml = renderCell(row.cells[c]);
            var cellStyle = (alignment ? 'text-align: ' + alignment + ';' : '') +
                (widths[c] ? _mdTableColumnWidthStyle(widths[c]) : _mdTableCellMinWidth(cellHtml));
            var styleAttr = cellStyle ? ' style="' + cellStyle + '"' : '';
            // Formula cells (js/table-formulas.js) are marked for the table menu
            var formulaAttr = row.formulas && row.formulas[c] ? ' data-md-formula="' + row.formulas[c] + '"' : '';
            tableHtml += '<' + cellTag + styleAttr + formulaAttr + '>' + cellHtml + '</' + cellTag + '>';
        }
        tableHtml += '</tr>';
    }

    return tableHtml + '</table></div>';
}

/*
 * A column given a width (<!-- col-widths: ... --> above the table,
 * js/markdown-source.js) has exactly that width: its text wraps inside, long
 * words included. Same style in markdown_parser.php and js/table-columns.js.
 */
function _mdTableColumnWidthStyle(width) {
    return 'width: ' + width + 'px; min-width: ' + width + 'px; overflow-wrap: anywhere;';
}

/*
 * A table takes the note's width; one whose every column has a width takes
 * their sum instead, which the browser would otherwise stretch to the note.
 * data-col-widths tells the table menu there are widths to reset.
 */
function _mdTableWidthAttr(widths, columnCount) {
    var sized = 0;
    for (var c = 0; c < columnCount; c++) {
        if (widths[c]) sized++;
    }
    if (!sized) return '';
    return ' data-col-widths="1"' + (sized === columnCount ? ' style="width: auto;"' : '');
}

/*
 * The width a long cell asks for before the table scrolls instead of squeezing
 * it: its text on about two lines, 18em at most. Short cells ask for nothing,
 * so a table that fits the note keeps the columns the browser gives it.
 */
function _mdTableCellMinWidth(cellHtml) {
    var length = cellHtml.replace(/<[^>]*>/g, '').length;
    if (length < 24) return '';
    return '--markdown-table-cell-min: ' + Math.min(18, Math.ceil(length / 4)) + 'em;';
}

/*
 * Reads a blockquote's first line as a GitHub/Obsidian callout header. Returns
 * null when it is not one, otherwise { type, remainder, customTitle, fold }:
 *   [!TYPE]         any type is accepted; unknown ones fall back to the note look
 *   [!TYPE]+ / -    fold marker ("+" collapsible & open, "-" collapsible &
 *                   collapsed); text after it is the custom title, not the body
 *   Note: ...       bare keyword syntax; trailing text is the body
 */
function _mdParseCalloutHeader(firstLine) {
    var bracketMatch = firstLine.match(/^\s*\[!([A-Za-z][A-Za-z0-9_-]*)\]([+-])?\s*(.*)$/);
    if (bracketMatch) {
        var customTitle = bracketMatch[3] ? bracketMatch[3].trim() : '';
        return {
            type: bracketMatch[1].toLowerCase(),
            remainder: '',
            customTitle: customTitle ? customTitle : null,
            fold: bracketMatch[2] || null
        };
    }

    var calloutMatch = firstLine.match(/^\s*(?:\*\*|__)?(Note|Tip|Important|Warning|Caution)(?:\*\*|__)?(?:[:\s\-]+(.*))?$/i);
    if (calloutMatch) {
        return {
            type: calloutMatch[1].toLowerCase(),
            remainder: calloutMatch[2] ? calloutMatch[2].trim() : '',
            customTitle: null,
            fold: null
        };
    }

    return null;
}

// The text after the checkbox is optional: "- [ ]" on its own is an empty
// checkbox, not a bullet whose text is "[ ]" (issue #1386).
var _MD_TASK_LIST_LINE_REGEX = /^(\s*)[\*\-\+]\s+\[([ xX])\](?:\s+(.*))?$/;

/*
 * First number of an ordered list, read on its first marker ("12." -> 12, a
 * dotted "2.3." -> 3): like CommonMark and GitHub, only the first item's number
 * counts, the next ones follow it (#1831). Null when it is 1, or out of the
 * range the sanitizers accept for the start attribute.
 */
function _mdOrderedListStart(marker) {
    var parts = String(marker || '').replace(/\.$/, '').split('.');
    var last = parts[parts.length - 1];
    if (!/^\d{1,6}$/.test(last)) return null;
    var start = parseInt(last, 10);
    return start === 1 ? null : start;
}

/*
 * Opening tag of an ordered list. The note draws the numbers with the CSS
 * counter "item" (css/checklists.css, css/markdown.css), which cannot read the
 * start attribute, so a list that does not start at 1 also carries the
 * matching counter-reset (#1534, #1831, poznoteListStartStyle() of
 * lib/html-sanitize.php). Same as markdownOrderedListOpenTag() in
 * markdown_parser.php.
 */
function _mdOrderedListOpenTag(start, type, delim) {
    // A list numbered with letters or roman numerals: the HTML type, read by
    // exports and other apps, and a class per style for the CSS counter of
    // the note (css/markdown.css), the delimiter ")" with one more
    var lettered = _MD_LIST_TYPE_ATTR[type];
    if (lettered) {
        return '<ol type="' + lettered + '" class="md-ol md-ol-' + type + (delim === ')' ? ' md-ol-paren' : '') + '">';
    }
    if (start === null || start === undefined) return '<ol>';
    return '<ol start="' + start + '" style="counter-reset: item ' + (start - 1) + ';">';
}

/*
 * Whether a code block of a list item starts on this line: a ``` whose closing
 * one is set in under the list too. It is no text of the item, with or without
 * a blank line above it.
 */
function _mdIsListFencedCode(lines, index, baseIndent) {
    if (!/^\s*```/.test(lines[index])) return false;
    var closing = lines.slice(index + 1).find(function (line) { return /^\s*```/.test(line); });
    return closing !== undefined && /^\s*```$/.test(closing) && closing.match(/^\s*/)[0].length > baseIndent;
}

/*
 * Lists numbered with letters or roman numerals, the syntax of Pandoc:
 * "a." "b." or "a)" "b)", "A." "B.", "i." "ii.", "I." "II.". Same rules as
 * markdownListMarkerType() in markdown_parser.php and the LetteredList block
 * of build/markdown-editor/src/lettered-list.js:
 * - a list starts at a, A, i or I only, so a line starting "M. Dupont" or
 *   "c. 1900" stays a paragraph;
 * - the first item decides the style: "i." starts a roman list, but in a
 *   lettered list it is the letter after "h.";
 * - like numbers, only the first marker counts, the next ones follow it.
 */
var _MD_LIST_ITEM_REGEX = /^(\s*)([\*\-\+]|\d+(?:\.\d+)*\.|[a-zA-Z][.)]|[ivxlcdm]{2,8}[.)]|[IVXLCDM]{2,8}[.)])\s+(.+)$/;
// The same with nothing after the marker: an item still empty (#1903). It is
// text right under a line of text ("-" ends no paragraph, as in CommonMark),
// an item anywhere else.
var _MD_EMPTY_LIST_ITEM_REGEX = /^(\s*)([\*\-\+]|\d+(?:\.\d+)*\.|[a-zA-Z][.)]|[ivxlcdm]{2,8}[.)]|[IVXLCDM]{2,8}[.)])\s*$/;
// Stands for the text of an empty item, one line high (css/markdown.css)
var _MD_EMPTY_LIST_ITEM_HTML = '<span class="md-empty-item"></span>';
var _MD_LETTERED_LIST_START_REGEX = /^\s*[aAiI][.)]\s+\S/;
// A line of ordinary text, as opposed to a table, a quote, code, a tag or what
// an earlier step already took out (\x00...)
var _MD_LIST_PARAGRAPH_REGEX = /^ *(?!(?:[*_-] *){3,}$)(?:[^\s|>&<#`~$\x00]|\x00(?:CODE\d|PLNK|PSPAN|PTAG|PIMG|MATHINLINE|MDESC|MDCODESPAN|URL))/;
var _MD_EMPTY_LETTERED_LIST_START_REGEX = /^\s*[aAiI][.)][ \t]+$/;
var _MD_LIST_TYPE_ATTR = { 'lower-alpha': 'a', 'upper-alpha': 'A', 'lower-roman': 'i', 'upper-roman': 'I' };

function _mdIsRoman(letters) {
    return /^(?=[ivxlcdm]+$)m{0,3}(?:cm|cd|d?c{0,3})(?:xc|xl|l?x{0,3})(?:ix|iv|v?i{0,3})$/i.test(letters);
}

// 'bullet', 'number', 'lower-alpha', 'upper-alpha', 'lower-roman',
// 'upper-roman', or null for a lettered marker that cannot start a list
function _mdListMarkerType(marker, baseType) {
    if (/^[\*\-\+]$/.test(marker)) return 'bullet';
    if (/^\d/.test(marker)) return 'number';
    var letters = marker.slice(0, -1);
    var upper = letters === letters.toUpperCase();
    var alpha = upper ? 'upper-alpha' : 'lower-alpha';
    var roman = upper ? 'upper-roman' : 'lower-roman';
    if (baseType === alpha && letters.length === 1) return alpha;
    if (baseType === roman && _mdIsRoman(letters)) return roman;
    if (letters === 'a' || letters === 'A') return alpha;
    if (letters === 'i' || letters === 'I') return roman;
    return null;
}

// A list item line, as the match array of _MD_LIST_ITEM_REGEX with its type,
// or null (the text is '' for an empty item). baseType is the type of the
// list the line would continue (null: the line would start a list)
function _mdMatchListItem(line, baseType) {
    var m = String(line).match(_MD_EMPTY_LIST_ITEM_REGEX);
    var empty = !!m;
    if (empty) m[3] = '';
    else m = String(line).match(_MD_LIST_ITEM_REGEX);
    if (!m) return null;
    var type = _mdListMarkerType(m[2], baseType || null);
    if (!type) return null;
    // A letter with nothing after it, not even a space, only continues a list
    if (empty && type !== baseType && type !== 'bullet' && type !== 'number' && !_MD_EMPTY_LETTERED_LIST_START_REGEX.test(line)) return null;
    m.type = type;
    return m;
}

function _mdListDelim(marker) {
    return /\)$/.test(String(marker || '')) ? ')' : '.';
}

// A continuation line of a list item (indented under it, no marker of its
// own) is more text of the item on a line of its own, as a line break inside
// a paragraph is: the editor shows it there, under the item's text (#1877;
// it was joined with a space before). After a nested list it simply follows
// the list; in a task it goes in the task's text. Same in markdown_parser.php.
function _mdAppendListContinuation(itemHtml, inlineHtml) {
    var open = String(itemHtml).replace(/<\/li>$/, '');
    if (/<\/(?:ul|ol)>$/.test(open)) return open + inlineHtml + '</li>';
    if (/^<li class="task-list-item"/.test(open) && /<\/span>$/.test(open)) {
        return open.slice(0, -'</span>'.length) + '<br>' + inlineHtml + '</span></li>';
    }
    return open + '<br>' + inlineHtml + '</li>';
}

/*
 * Renders one (possibly nested) markdown list starting at `startIndex`, and
 * returns { items, endIndex, start }: the <li> markup and the index of the last source
 * line it consumed (start: the first number of an ordered list, see
 * _mdOrderedListStart()). It recurses for nested levels.
 *
 * `ctx` is what the list needs from parseMarkdown:
 *   lines                the HTML-escaped source lines being walked
 *   renderInline         renders an item's inline markdown (applyInlineStyles)
 *   getSourceLine        maps an index in `lines` to the line of the original
 *                        markdown source it comes from (block placeholders move
 *                        lines), for the data-line values.
 */
function _mdParseNestedList(startIndex, isTaskList, ctx) {
    let listItems = [];
    let currentIndex = startIndex;
    let baseIndent = null;
    let baseMarkerType = null; // 'bullet' or 'number'
    let startNumber = null;
    let lastBaseNumber = null; // number of the last top-level item of an ordered list
    let baseDelim = '.'; // "." or ")" after a letter or a roman numeral
    let nestedFrom = 0; // column from which an item after a blank line is nested in the last one
    let afterBlank = false; // the text that comes next is a paragraph of the last item

    // A list set in deeper than this one, on lines the item's own lookahead
    // did not see: it goes in the last item. False when there is none there.
    const attachNestedList = function (asTasks) {
        const nested = _mdParseNestedList(currentIndex, asTasks, ctx);
        if (nested.items.length === 0) return false;
        const ordered = !asTasks && nested.type !== 'bullet';
        const tag = ordered ? 'ol' : 'ul';
        const openTag = ordered ? _mdOrderedListOpenTag(nested.start, nested.type, nested.delim)
            : (asTasks ? '<ul class="task-list">' : '<ul>');
        const last = listItems.length - 1;
        listItems[last] = listItems[last].replace(/<\/li>$/, '') + openTag + nested.items.join('') + '</' + tag + '></li>';
        currentIndex = nested.endIndex + 1;
        return true;
    };

    while (currentIndex < ctx.lines.length) {
        let currentLine = ctx.lines[currentIndex];

        // Skip blank lines within lists - they should not break the list
        if (currentLine.trim() === '' && baseIndent !== null) {
            // Only skip blank lines if we've already started a list
            // Look ahead to see if there's another list item of the same type
            let lookAheadIndex = currentIndex + 1;
            let foundContinuation = false;
            let blankLines = 1;

            while (lookAheadIndex < ctx.lines.length) {
                let lookAheadLine = ctx.lines[lookAheadIndex];

                // If we hit another blank line, keep looking
                if (lookAheadLine.trim() === '') {
                    lookAheadIndex++;
                    blankLines++;
                    continue;
                }

                // Check if this is a list item that continues our list
                let lookMatch;
                let lookMarkerType = null;

                if (isTaskList) {
                    lookMatch = lookAheadLine.match(_MD_TASK_LIST_LINE_REGEX);
                } else {
                    let lookTaskMatch = lookAheadLine.match(_MD_TASK_LIST_LINE_REGEX);
                    if (lookTaskMatch && baseIndent !== null && lookTaskMatch[1].length === baseIndent) {
                        break;
                    }

                    lookMatch = _mdMatchListItem(lookAheadLine, baseMarkerType);
                    if (lookMatch) {
                        lookMarkerType = lookMatch.type;
                    }
                }

                // If we found a list item of the same type and indentation (baseIndent)
                if (lookMatch && baseIndent !== null && lookMatch[1].length === baseIndent &&
                    (isTaskList || lookMarkerType === baseMarkerType)) {
                    foundContinuation = true;
                }

                // "1." after a blank line, following an item numbered 2 or more, is
                // a list that starts again (same rule as markdown_parser.php)
                if (foundContinuation && !isTaskList && baseMarkerType === 'number' && baseIndent === 0 &&
                    lookMatch[2] === '1.' && lastBaseNumber !== null && lastBaseNumber >= 2) {
                    foundContinuation = false;
                }
                // Two blank lines or more, then "1.", "a." or "i.": a list that
                // starts again whatever comes before, how the editor writes a
                // list cut in two after its first item (#1903)
                if (foundContinuation && !isTaskList && baseMarkerType !== 'bullet' && baseIndent === 0 &&
                    blankLines >= 2 && /^(?:1\.|[aAiI][.)])$/.test(lookMatch[2]) &&
                    _mdListMarkerType(lookMatch[2], null) === baseMarkerType) {
                    foundContinuation = false;
                }
                // Same for "a." or "i." after a blank line, below two items or more
                if (foundContinuation && !isTaskList && _MD_LIST_TYPE_ATTR[baseMarkerType] && baseIndent === 0 &&
                    /^[aAiI][.)]$/.test(lookMatch[2]) && _mdListMarkerType(lookMatch[2], null) === baseMarkerType &&
                    listItems.length >= 2) {
                    foundContinuation = false;
                }
                // "i." after a blank line starts a roman list, it does not
                // continue a lettered one (lettered-list.js of the editor)
                if (foundContinuation && /alpha$/.test(baseMarkerType || '') && /^[iI][.)]$/.test(lookMatch[2])) {
                    foundContinuation = false;
                }

                // An item set in under the text of the last one is nested in it,
                // blank line or not (it was read as code, #1903)
                if (!foundContinuation && listItems.length > 0) {
                    const nestedMatch = _mdMatchListItem(lookAheadLine, null);
                    const lookIndent = lookAheadLine.match(/^ */)[0].length;
                    foundContinuation = !!nestedMatch && nestedMatch[1].length >= nestedFrom;
                    // Plain text there is one more paragraph of the item
                    if (!foundContinuation && !nestedMatch && lookIndent >= nestedFrom && lookIndent < nestedFrom + 4 &&
                        _MD_LIST_PARAGRAPH_REGEX.test(lookAheadLine)) {
                        foundContinuation = afterBlank = true;
                    }
                }

                // Stop looking after we find non-blank content
                break;
            }

            if (foundContinuation) {
                // Skip this blank line and continue parsing
                currentIndex++;
                continue;
            } else {
                // No continuation found, end the list
                break;
            }
        }

        // Check if this is a list item
        let listMatch;
        let marker = null;
        let markerType = null;

        if (isTaskList) {
            listMatch = currentLine.match(_MD_TASK_LIST_LINE_REGEX);
        } else {
            let taskLineMatch = currentLine.match(_MD_TASK_LIST_LINE_REGEX);
            if (taskLineMatch && baseIndent !== null && taskLineMatch[1].length <= baseIndent) {
                break;
            }

            listMatch = _mdMatchListItem(currentLine, baseMarkerType);
            if (listMatch) {
                marker = listMatch[2];
                markerType = listMatch.type;
            }
        }

        // Bullets or numbers nested under a task are a list, not more of its text
        if (!listMatch && isTaskList && listItems.length > 0) {
            const plainMatch = _mdMatchListItem(currentLine, null);
            if (plainMatch && plainMatch[1].length > baseIndent && attachNestedList(false)) continue;
        }

        if (!listMatch) {
            // Continuation line (issues #1312, #1877): a non-blank line with no
            // list marker, indented deeper than the list's base indent, is more
            // text of the previous item instead of ending the list
            if (baseIndent !== null && listItems.length > 0 && currentLine.trim() !== '') {
                let contIndent = currentLine.match(/^\s*/)[0].length;
                if (contIndent > baseIndent && !_mdIsListFencedCode(ctx.lines, currentIndex, baseIndent)) {
                    let lastIdx = listItems.length - 1;
                    listItems[lastIdx] = _mdAppendListContinuation(listItems[lastIdx], (afterBlank ? '<br>' : '') + ctx.renderInline(currentLine.trim()));
                    afterBlank = false;
                    currentIndex++;
                    continue;
                }
            }
            break; // Not a list item, end of list
        }

        let indent = listMatch[1].length;
        let content = listMatch[3] || '';

        // If this is the first item, set the base indentation and marker type
        if (baseIndent === null) {
            baseIndent = indent;
            baseMarkerType = markerType;
            baseDelim = _mdListDelim(marker);
            if (!isTaskList && markerType === 'number') {
                startNumber = _mdOrderedListStart(marker);
            }
        }
        if (!isTaskList && markerType === 'number' && indent === baseIndent) {
            const markerParts = String(marker).replace(/\.$/, '').split('.');
            lastBaseNumber = parseInt(markerParts[markerParts.length - 1], 10);
        }

        // If marker type changed at SAME indentation level at root (indent=0),
        // treat it as nested under the last item (Poznote-specific behavior)
        if (!isTaskList && indent === 0 && baseIndent === 0 &&
            markerType !== baseMarkerType && listItems.length > 0) {
            // Collect all consecutive items with this different marker type
            let nestedItems = [];
            let nestedListTag = (markerType === 'bullet') ? 'ul' : 'ol';
            let nestedOpenTag = (markerType === 'bullet') ? '<ul>'
                : _mdOrderedListOpenTag(markerType === 'number' ? _mdOrderedListStart(marker) : null, markerType, _mdListDelim(marker));
            let tempIndex = currentIndex;

            while (tempIndex < ctx.lines.length) {
                let tempLine = ctx.lines[tempIndex];
                let tempMatch = _mdMatchListItem(tempLine, markerType);
                if (!tempMatch) break;

                let tempIndent = tempMatch[1].length;
                let tempMarkerType = tempMatch.type;

                // Stop if we're back to the base marker type or different indentation
                if (tempIndent !== 0 || tempMarkerType !== markerType) {
                    break;
                }

                nestedItems.push('<li>' + (tempMatch[3] === '' ? _MD_EMPTY_LIST_ITEM_HTML : ctx.renderInline(tempMatch[3])) + '</li>');
                tempIndex++;
            }

            // Add nested list to last item
            if (nestedItems.length > 0) {
                let lastIdx = listItems.length - 1;
                listItems[lastIdx] = listItems[lastIdx].replace(/<\/li>$/, '');
                listItems[lastIdx] += nestedOpenTag + nestedItems.join('') + '</' + nestedListTag + '></li>';
                currentIndex = tempIndex;
                continue;
            }
        }

        // If marker type changed at SAME indentation level (non-root), this is a different list
        if (!isTaskList && indent === baseIndent && markerType !== baseMarkerType) {
            break; // Different list type at same level
        }

        if (indent === baseIndent) {
            // Same level item
            nestedFrom = baseIndent + (isTaskList || /\d\.\d/.test(marker) ? 2 : /^[a-z]/i.test(marker) ? 3 : marker.length + 1);
            let itemHtml;
            if (isTaskList) {
                let isChecked = listMatch[2].toLowerCase() === 'x';
                // Add data-line attribute for interactive checkbox toggling
                let checkbox = '<input type="checkbox" class="markdown-task-checkbox" data-line="' + ctx.getSourceLine(currentIndex) + '" ' + (isChecked ? 'checked ' : '') + '>';
                itemHtml = '<li class="task-list-item" data-line="' + ctx.getSourceLine(currentIndex) + '">' + checkbox + ' <span>' + ctx.renderInline(content) + '</span>';
            } else {
                itemHtml = '<li data-line="' + ctx.getSourceLine(currentIndex) + '">' + (content === '' ? _MD_EMPTY_LIST_ITEM_HTML : ctx.renderInline(content));
            }

            // Check if next items are more indented (nested)
            let nextIndex = currentIndex + 1;
            if (nextIndex < ctx.lines.length) {
                let nextLine = ctx.lines[nextIndex];
                let nextMatch;
                let nextIsTaskList = false;
                if (isTaskList) {
                    nextMatch = nextLine.match(_MD_TASK_LIST_LINE_REGEX);
                } else {
                    nextMatch = nextLine.match(_MD_TASK_LIST_LINE_REGEX);
                    nextIsTaskList = !!nextMatch;
                    if (!nextMatch) {
                        nextMatch = _mdMatchListItem(nextLine, null);
                    }
                }

                if (nextMatch && nextMatch[1].length > indent) {
                    // Parse nested list
                    let nestedResult = _mdParseNestedList(nextIndex, isTaskList || nextIsTaskList, ctx);
                    let isOrderedNested = !isTaskList && !nextIsTaskList && nestedResult.type !== 'bullet';
                    let listTag = isOrderedNested ? 'ol' : 'ul';
                    let listClass = (isTaskList || nextIsTaskList) ? ' class="task-list"' : '';
                    let openTag = isOrderedNested ? _mdOrderedListOpenTag(nestedResult.start, nestedResult.type, nestedResult.delim) : '<' + listTag + listClass + '>';
                    itemHtml += openTag + nestedResult.items.join('') + '</' + listTag + '>';
                    currentIndex = nestedResult.endIndex;
                }
            }

            itemHtml += '</li>';
            listItems.push(itemHtml);
        } else if (indent < baseIndent) {
            // Less indented, end of current list
            break;
        } else {
            // Deeper-indented item reached at loop top: continuation lines
            // separated it from its parent, so the parent's nested-list
            // lookahead never saw it. Attach it to the last item.
            if (listItems.length === 0) {
                break;
            }
            let nestedIsTask = !isTaskList && !!currentLine.match(_MD_TASK_LIST_LINE_REGEX);
            if (!attachNestedList(isTaskList || nestedIsTask)) {
                // "c." deeper in a lettered list cannot start a list of its
                // own: it is text of the item above
                let lastIdx = listItems.length - 1;
                listItems[lastIdx] = _mdAppendListContinuation(listItems[lastIdx], ctx.renderInline(currentLine.trim()));
                currentIndex++;
            }
            continue;
        }

        currentIndex++;
    }

    return {
        items: listItems,
        endIndex: currentIndex - 1,
        start: startNumber,
        type: baseMarkerType,
        delim: baseDelim
    };
}

function parseMarkdown(text) {
    if (!text) return '';
    // The parser's placeholders are made of NUL characters (\x00PIMG0\x00):
    // one typed in the note itself must not stand for a protected element.
    text = String(text).replace(/\x00/g, '');

    var escapeHtml = _mdEscapeHtml;













    // Raw markdown source of every inline placeholder, so contexts that must print
    // the source verbatim (indented code blocks) can restore it instead of leaking
    // the placeholder (PLNK0) or the rendered element.
    let placeholderSources = {};

    function rememberPlaceholderSource(placeholder, source) {
        placeholderSources[placeholder] = source;
        return placeholder;
    }

    // Replaces placeholders in already HTML-escaped text with their escaped source.
    // Sources can themselves contain placeholders (a link whose text has a backslash
    // escape), hence the bounded passes.
    function restorePlaceholderSources(escapedText) {
        var output = String(escapedText || '');
        for (var pass = 0; pass < 5; pass++) {
            var changed = false;
            output = output.replace(/\x00[A-Z]+\d+\x00/g, function (match) {
                if (!Object.prototype.hasOwnProperty.call(placeholderSources, match)) return match;
                changed = true;
                return escapeHtml(placeholderSources[match]);
            });
            if (!changed) break;
        }
        return output;
    }

    // Extract and protect fenced code blocks first so they are not processed by other rules
    let protectedFencedCode = [];
    let fencedCodeIndex = 0;
    // Match: ```lang [newline] content [newline] ```
    // Also match code blocks that are at the very start of the text
    text = text.replace(/(^|\n)([ \t]*```[^\n]*\n[\s\S]*?\n[ \t]*```)(?=\n|$)/g, function (match, prefix, block) {
        let placeholder = '\x00FENCEDCODE' + fencedCodeIndex + '\x00';
        protectedFencedCode[fencedCodeIndex] = block;
        fencedCodeIndex++;
        return prefix + placeholder;
    });

    // Protect inline code spans so their content is not consumed by math regexes
    let protectedRawCode = [];
    let rawCodeIndex = 0;
    // A span opens on a run of backticks and closes on the next run of the same
    // length, so a longer run can hold backticks: `` `code` ``. One space on each
    // side is dropped, which is what lets the content start or end with a backtick.
    text = text.replace(/(?<![\\`])(`+)(?!`)([^\n]*?[^`\n])\1(?!`)/g, function (match, ticks, code) {
        let placeholder = '\x00RAWCODE' + rawCodeIndex + '\x00';
        if (code.length > 2 && code.charAt(0) === ' ' && code.charAt(code.length - 1) === ' ' && code.trim() !== '') {
            code = code.slice(1, -1);
        }
        protectedRawCode[rawCodeIndex] = code;
        rawCodeIndex++;
        return rememberPlaceholderSource(placeholder, match);
    });

    // Block placeholders go on a line of their own ('\n' + placeholder + '\n'),
    // which moves the lines after them: the line breaks of the source text each
    // one replaced are kept here to map lines back to the source (data-line)
    let blockPlaceholderNewlines = {};

    function blockPlaceholder(placeholder, source) {
        blockPlaceholderNewlines[placeholder] = (source.match(/\n/g) || []).length;
        return '\n' + placeholder + '\n';
    }

    // Extract and protect math equations first (before HTML escaping)
    let protectedMathBlocks = [];
    let mathBlockIndex = 0;

    // Protect display math $$...$$
    text = text.replace(/(?<!\\)\$\$(.+?)(?<!\\)\$\$/gs, function (match, math) {
        let placeholder = '\x00MATHBLOCK' + mathBlockIndex + '\x00';
        protectedMathBlocks[mathBlockIndex] = math.trim();
        mathBlockIndex++;
        return blockPlaceholder(placeholder, match);
    });

    // Protect inline math $...$
    let protectedMathInline = [];
    let mathInlineIndex = 0;

    // Only match $ if not preceded by \ or $ (to allow escaping and avoid matching $$)
    // and if not followed by a space (opening) and content doesn't end with a space (closing)
    // also ensures it's not followed by a digit to avoid matching currency like $10 and $20.
    // An escaped \$ never closes a formula (it cannot open one either, see the lookbehind).
    text = text.replace(/(?<![\\$])\$(?!\$)([^\s$](?:[^\$]*?[^\s$\\])?)\$(?!\d)/g, function (match, math) {
        let placeholder = '\x00MATHINLINE' + mathInlineIndex + '\x00';
        protectedMathInline[mathInlineIndex] = math.trim();
        mathInlineIndex++;
        return rememberPlaceholderSource(placeholder, match);
    });

    let protectedMarkdownEscapes = [];
    let markdownEscapeIndex = 0;

    function protectMarkdownBackslashEscapes(input) {
        return input.replace(/\\([!"#$%&'()*+,\-.\/:;<=>?@\[\\\]\\^_`{|}~])(\1*)/g, function (match, escapedChar, repeatedChars) {
            // A backslash escapes a whole run of a delimiter ("\**"), but a
            // bracket or a parenthesis on its own: in "[x](https://a.b/c\(d\))"
            // the last ")" closes the link.
            let rest = '';
            if ('()[]'.indexOf(escapedChar) !== -1) {
                rest = repeatedChars || '';
                repeatedChars = '';
                match = match.slice(0, 2);
            }
            let placeholder = '\x00MDESC' + markdownEscapeIndex + '\x00';
            protectedMarkdownEscapes[markdownEscapeIndex] = escapeHtml(escapedChar + (repeatedChars || ''));
            markdownEscapeIndex++;
            return rememberPlaceholderSource(placeholder, match) + rest;
        });
    }

    function restoreMarkdownBackslashEscapes(input) {
        return input.replace(/\x00MDESC(\d+)\x00/g, function (match, index) {
            return protectedMarkdownEscapes[parseInt(index, 10)] || match;
        });
    }

    text = protectMarkdownBackslashEscapes(text);

    // Extract and protect images and links from HTML escaping
    // We'll use placeholders and restore them later
    let protectedElements = [];
    let protectedIndex = 0;

    // Block references: the marker becomes an anchor (_MD_BLOCK_ID_LINE).
    // Fenced and inline code are placeholders by now, and an escaped \^ is
    // text, so neither is read as one.
    function protectBlockId(id, source) {
        let placeholder = '\x00PBLOCKID' + protectedIndex + '\x00';
        protectedElements[protectedIndex] = _mdBlockAnchorHtml(id);
        protectedIndex++;
        return rememberPlaceholderSource(placeholder, source);
    }
    text = text.replace(_MD_BLOCK_ID_LINE, function (match, id) {
        return _mdIsBlockId(id) ? protectBlockId(id, match) : match;
    });
    text = text.replace(_MD_BLOCK_ID_END, function (match, before, id) {
        return _mdIsBlockId(id) ? before + protectBlockId(id, match.slice(before.length)) : match;
    });

    // "Attachment links as cards" on: a plain link to an attachment alone on
    // its line ([name](/api/v1/notes/N/attachments/ID)) is drawn as a card
    // too, the source keeping its link. One in a sentence stays a link.
    if (_mdAttachmentLinksAsCards()) {
        text = text.replace(_MD_ATTACHMENT_LINK_LINE, function (match, rawLabel, href) {
            // Its backslash escapes are placeholders by now, HTML once restored
            let label = restoreMarkdownBackslashEscapes(rawLabel);
            let kind = typeof window.poznoteAttachmentCardKind === 'function' ? window.poznoteAttachmentCardKind(_mdDecodeEntities(label)) : 'file';
            let card = _mdSanitizeAttachmentCard(match, kind, href, label);
            if (!card) return match;
            let placeholder = '\x00PATTCARD' + protectedIndex + '\x00';
            protectedElements[protectedIndex] = card;
            protectedIndex++;
            return blockPlaceholder(placeholder, match);
        });
    }

    let markdownImageIndex = 0;

    // Protect images first ![alt](url "title") with optional {.img-with-border} attributes
    text = text.replace(_mdGetMarkdownImageRegex(), function (match, alt, url, title, attrBlock) {
        let placeholder = '\x00PIMG' + protectedIndex + '\x00';
        let imageAttrs = ' src="' + escapeHtml(url) + '" alt="' + escapeHtml(alt) + '"';
        const borderClass = _mdGetMarkdownImageBorderClass(attrBlock);
        const imageWidth = _mdGetMarkdownImageWidth(attrBlock);

        if (title) {
            imageAttrs += ' title="' + escapeHtml(title) + '"';
        }
        if (borderClass) {
            imageAttrs += ' class="' + borderClass + '"';
        }
        if (imageWidth) {
            imageAttrs += ' width="' + imageWidth + '" style="width: ' + imageWidth + 'px;"';
        }
        imageAttrs += ' loading="lazy" decoding="async" data-markdown-image-index="' + markdownImageIndex + '"';

        let imgTag = '<img' + imageAttrs + '>';
        protectedElements[protectedIndex] = imgTag;
        markdownImageIndex++;
        protectedIndex++;
        return rememberPlaceholderSource(placeholder, match);
    });

    // Protect links [text](url "title")
    text = text.replace(_mdGetMarkdownLinkRegex(), function (match, linkText, angleUrl, plainUrl, title) {
        let url = angleUrl !== undefined ? angleUrl : plainUrl;

        // "\(" and "\)" were set aside above; in an address they stand for
        // the character itself.
        url = url.replace(/\x00MDESC(\d+)\x00/g, function (escape, index) {
            const escaped = protectedMarkdownEscapes[parseInt(index, 10)];
            return escaped !== undefined ? _mdDecodeHtmlEntities(escaped) : escape;
        });

        // The browser decodes character references in an attribute: decode
        // them first, so that the URL checked here is the one it would follow,
        // then write it fully escaped so that nothing is left to decode.
        url = _mdDecodeHtmlEntities(url);

        // A link the preview must not follow stays what the author typed:
        // text, escaped with the rest below.
        if (!_mdIsSafeLinkUrl(url)) {
            return match;
        }

        let placeholder = '\x00PLNK' + protectedIndex + '\x00';
        let linkTag;

        // The link is protected from the escaping below, so its three parts
        // are made safe here.
        const safeUrl = escapeHtml(url);
        const safeText = _mdRenderLinkText(linkText);
        const titleAttr = title ? ' title="' + _mdEscapeInlineText(title) + '"' : '';

        const internalNoteId = _mdTryParseInternalNoteId(url);
        if (internalNoteId) {
            // Internal note link: keep navigation in-app (handled by note-reference.js)
            // Do not force target=_blank.
            linkTag = '<a href="' + safeUrl + '" class="note-internal-link" data-note-id="' + internalNoteId + '" data-note-reference="true"' + titleAttr + '>' + safeText + '</a>';
        } else if (_mdTryParseInternalFolderId(url)) {
            // Folder link: opened in the app too (js/events-rte-fields.js)
            linkTag = '<a href="' + safeUrl + '" class="folder-internal-link"' + titleAttr + '>' + safeText + '</a>';
        } else {
            linkTag = '<a href="' + safeUrl + '"' + titleAttr + ' target="_blank" rel="noopener">' + safeText + '</a>';
        }
        protectedElements[protectedIndex] = linkTag;
        protectedIndex++;
        return rememberPlaceholderSource(placeholder, match);
    });

    // Protect Poznote-generated Excalidraw containers as safe block HTML.
    var markdownExcalidrawIndex = 0;
    text = text.replace(/<div\b(?=[^>]*\bclass\s*=\s*(["'])[^"']*\bexcalidraw-container\b[^"']*\1)[^>]*>[\s\S]*?<\/div>/gi, function (match) {
        let placeholder = '\x00PEXCALIDRAW' + protectedIndex + '\x00';
        protectedElements[protectedIndex] = _mdSanitizeExcalidrawContainerHtml(match, markdownExcalidrawIndex);
        protectedIndex++;
        markdownExcalidrawIndex++;
        return blockPlaceholder(placeholder, match);
    });

    // Protect embedded task-list markers as safe block HTML; tasklist-embed.js
    // hydrates them into interactive widgets in the preview
    text = text.replace(/<div\b(?=[^>]*\bdata-task-embed\s*=\s*(["'])\d+\1)[^>]*>[\s\S]*?<\/div>/gi, function (match) {
        let placeholder = '\x00PTASKEMBED' + protectedIndex + '\x00';
        protectedElements[protectedIndex] = _mdSanitizeTaskListEmbedHtml(match);
        protectedIndex++;
        return blockPlaceholder(placeholder, match);
    });

    // Embedded notes (discussion 1853), a block of their own like a card;
    // a line that is not one stays where it is, and is escaped as text
    function protectNoteEmbed(match, html) {
        if (!html) return match;
        let placeholder = '\x00PNOTEEMBED' + protectedIndex + '\x00';
        protectedElements[protectedIndex] = html;
        protectedIndex++;
        return blockPlaceholder(placeholder, match);
    }
    text = text.replace(_MD_NOTE_EMBED_LINE, function (match) {
        return protectNoteEmbed(match, _mdSanitizeNoteEmbedHtml(match));
    });
    text = text.replace(_MD_NOTE_EMBED_WIKI_LINE, function (match, path, section) {
        return protectNoteEmbed(match, _mdNoteEmbedFromWikiLine(path, section));
    });

    // Attachment cards, block HTML of their own (_mdSanitizeAttachmentCard());
    // a line that is not one stays where it is, and is escaped as text
    text = text.replace(_MD_ATTACHMENT_CARD_LINE, function (match, kind, href, label) {
        let card = _mdSanitizeAttachmentCard(match, kind, href, label);
        if (!card) return match;
        let placeholder = '\x00PATTCARD' + protectedIndex + '\x00';
        protectedElements[protectedIndex] = card;
        protectedIndex++;
        return blockPlaceholder(placeholder, match);
    });


    // Protect inline span tags with style attributes (for colors, backgrounds, etc.)
    // Match: <span style="...">content</span>
    // Only the opening/closing tags are protected: the inner content is left in the
    // stream so nested markdown (links, bold, ...) still gets parsed. Protecting the
    // whole span would emit already-protected placeholders (PLNK0) as literal text.
    // Innermost first, and again until none is left: a span holding another
    // span (a colour around a coloured word) only matches once the inner one
    // is placeholders, and a single pass left the outer one as escaped text.
    const spanTagRegex = /<span\s+style="([^"]+)">((?:(?!<\/?span\b)[\s\S])*)<\/span>/gi;
    for (let spanPass = 0; spanPass < 16 && spanTagRegex.test(text); spanPass++) {
        spanTagRegex.lastIndex = 0;
        text = text.replace(spanTagRegex, function (match, styleAttr, content) {
            let openTag = '<span style="' + styleAttr + '">';
            let openTagSource = match.slice(0, match.indexOf('>') + 1);

            function protect(html, source) {
                let placeholder = '\x00PSPAN' + protectedIndex + '\x00';
                protectedElements[protectedIndex] = html;
                protectedIndex++;
                return rememberPlaceholderSource(placeholder, source);
            }

            // A span whose content spans several markdown blocks must be closed and
            // reopened around each blank line, otherwise the paragraph builder emits
            // the opening and closing tags in different <p> elements and the browser
            // auto-closes the span at the first block boundary.
            let blocks = content.split(/(\r?\n[ \t]*\r?\n)/);
            let result = '';
            blocks.forEach(function (block, i) {
                if (i % 2 === 1) {
                    result += block; // the blank-line separator itself
                    return;
                }
                if (block === '') {
                    return;
                }
                result += protect(openTag, openTagSource) + block + protect('</span>', '</span>');
            });

            return result;
        });
    }


    // Protect details, summary, br, and underline tags
    text = text.replace(/<(details|summary|br|u)(?=[\s\/>])([^>]*)>/gi, function (match, tag, attrs, offset, whole) {
        tag = tag.toLowerCase();
        let placeholder = '\x00PTAG' + protectedIndex + '\x00';
        if (tag === 'br') {
            protectedElements[protectedIndex] = '<br>';
        } else {
            let tagHtml = '<' + tag + _mdSanitizePassthroughTagAttrs(tag, attrs) + '>';
            if (tag === 'details') {
                tagHtml = _mdToggleClassed(tagHtml, 'toggle-block', 'callout');
                if (!/^\s*<summary(?=[\s\/>])/i.test(whole.slice(offset + match.length))) {
                    tagHtml += _mdToggleDefaultSummary();
                }
            } else if (tag === 'summary') {
                tagHtml = _mdToggleClassed(tagHtml, 'toggle-header', 'callout-title');
            }
            protectedElements[protectedIndex] = tagHtml;
        }
        protectedIndex++;
        return rememberPlaceholderSource(placeholder, match);
    });
    text = text.replace(/<\/(details|summary|u)>/gi, function (match, tag) {
        let placeholder = '\x00PTAG' + protectedIndex + '\x00';
        protectedElements[protectedIndex] = '</' + tag + '>';
        protectedIndex++;
        return rememberPlaceholderSource(placeholder, match);
    });

    // Protect video tags for local or http(s) sources
    text = text.replace(/<video\s+([^>]+)>\s*<\/video>/gis, function (match, attrs) {
        const srcMatch = attrs.match(/src\s*=\s*["']([^"']+)["']/i);
        if (!srcMatch) return match;

        const src = srcMatch[1];
        const isAllowed = /^https?:\/\//i.test(src) || src.startsWith('/') || src.startsWith('./') || src.startsWith('../');
        if (!isAllowed) return match;

        const placeholder = '\x00PVIDEO' + protectedIndex + '\x00';

        const safeAttrs = [];
        const attrRegex = /(\w+)\s*=\s*["']([^"']*)["']/g;
        let attrMatch;

        while ((attrMatch = attrRegex.exec(attrs)) !== null) {
            const attrName = attrMatch[1].toLowerCase();
            const attrValue = attrMatch[2];
            if (['src', 'width', 'height', 'preload', 'poster', 'class', 'style'].includes(attrName)) {
                safeAttrs.push(attrName + '="' + escapeHtml(_mdDecodeHtmlEntities(attrValue)) + '"');
            }
        }

        if (/\bcontrols\b/i.test(attrs) && !safeAttrs.some(attr => attr.startsWith('controls'))) {
            safeAttrs.push('controls');
        }
        if (/\bmuted\b/i.test(attrs) && !safeAttrs.some(attr => attr.startsWith('muted'))) {
            safeAttrs.push('muted');
        }
        if (/\bplaysinline\b/i.test(attrs) && !safeAttrs.some(attr => attr.startsWith('playsinline'))) {
            safeAttrs.push('playsinline');
        }
        if (/\bloop\b/i.test(attrs) && !safeAttrs.some(attr => attr.startsWith('loop'))) {
            safeAttrs.push('loop');
        }

        const videoTag = '<video ' + safeAttrs.join(' ') + '></video>';
        protectedElements[protectedIndex] = videoTag;
        protectedIndex++;
        return rememberPlaceholderSource(placeholder, match);
    });

    // Protect audio tags for local or http(s) sources
    text = text.replace(/<audio\s+([^>]+)>\s*<\/audio>/gis, function (match, attrs) {
        const srcMatch = attrs.match(/src\s*=\s*["']([^"']+)["']/i);
        if (!srcMatch) return match;

        const src = srcMatch[1];
        const isAllowed = /^https?:\/\//i.test(src) || src.startsWith('/') || src.startsWith('./') || src.startsWith('../');
        if (!isAllowed) return match;

        const placeholder = '\x00PAUDIO' + protectedIndex + '\x00';

        const safeAttrs = [];
        const attrRegex = /(\w+)\s*=\s*["']([^"']*)["']/g;
        let attrMatch;

        while ((attrMatch = attrRegex.exec(attrs)) !== null) {
            const attrName = attrMatch[1].toLowerCase();
            const attrValue = attrMatch[2];
            if (['src', 'preload', 'class', 'style'].includes(attrName)) {
                safeAttrs.push(attrName + '="' + escapeHtml(_mdDecodeHtmlEntities(attrValue)) + '"');
            }
        }

        if (/\bcontrols\b/i.test(attrs) && !safeAttrs.some(attr => attr.startsWith('controls'))) {
            safeAttrs.push('controls');
        }
        if (/\bmuted\b/i.test(attrs) && !safeAttrs.some(attr => attr.startsWith('muted'))) {
            safeAttrs.push('muted');
        }
        if (/\bloop\b/i.test(attrs) && !safeAttrs.some(attr => attr.startsWith('loop'))) {
            safeAttrs.push('loop');
        }
        if (/\bautoplay\b/i.test(attrs) && !safeAttrs.some(attr => attr.startsWith('autoplay'))) {
            safeAttrs.push('autoplay');
        }

        const audioTag = '<audio ' + safeAttrs.join(' ') + '></audio>';
        protectedElements[protectedIndex] = audioTag;
        protectedIndex++;
        return rememberPlaceholderSource(placeholder, match);
    });




    function protectIframeTag(attrs, original) {
        attrs = _mdDecodeHtmlEntities(attrs);
        var src = _mdGetTagAttribute(attrs, 'src');
        if (!_mdIsAllowedIframeSrc(src)) {
            // Not an allowed host: say so where the frame would have been
            // (js/embeds.js), instead of leaving the reader the escaped tag.
            if (!src || typeof window.poznoteBlockedEmbedNoticeHtml !== 'function') return original;
            var blockedPlaceholder = '\x00PIFRAME' + protectedIndex + '\x00';
            protectedElements[protectedIndex] = window.poznoteBlockedEmbedNoticeHtml(src, _mdDecodeHtmlEntities(original));
            protectedIndex++;
            return rememberPlaceholderSource(blockedPlaceholder, original);
        }

        var placeholder = '\x00PIFRAME' + protectedIndex + '\x00';
        var safeAttrs = [];
        var allowedAttrs = [
            'src', 'width', 'height', 'frameborder', 'allow', 'allowfullscreen',
            'title', 'loading', 'referrerpolicy', 'sandbox', 'style', 'class',
            'scrolling', 'contenteditable', 'data-is-audio', 'data-audio-src',
            'data-converted-from-audio'
        ];
        var attrRegex = /([\w-]+)\s*=\s*["']([^"']*)["']/g;
        var attrMatch;

        while ((attrMatch = attrRegex.exec(attrs)) !== null) {
            var attrName = attrMatch[1].toLowerCase();
            var attrValue = attrMatch[2];
            if (allowedAttrs.includes(attrName)) {
                safeAttrs.push(attrName + '="' + escapeHtml(attrValue) + '"');
            }
        }

        if (/allowfullscreen/i.test(attrs) && !safeAttrs.some(function (attr) { return attr.startsWith('allowfullscreen'); })) {
            safeAttrs.push('allowfullscreen');
        }

        protectedElements[protectedIndex] = '<iframe ' + safeAttrs.join(' ') + '></iframe>';
        protectedIndex++;
        return rememberPlaceholderSource(placeholder, original);
    }

    // Protect iframe tags (YouTube, Bilibili, and Poznote audio player embeds).
    text = text.replace(/<iframe\s+([^>]+)>\s*<\/iframe>/gis, function (match, attrs) {
        return protectIframeTag(attrs, match);
    });

    // Some saved/draft Markdown content can contain escaped media HTML.
    // Decode only validated iframe tags; everything else remains escaped below.
    text = text.replace(/&lt;iframe\s+([\s\S]*?)&gt;\s*&lt;\/iframe&gt;/gi, function (match, attrs) {
        return protectIframeTag(attrs, match);
    });

    // No placeholder may come back inside an attribute of a protected
    // element: it stands for its escaped Markdown there instead
    // (_mdNeutralizeTagPlaceholders(), GHSA-x48q-93v5-66f2).
    function resolveAttributePlaceholder(placeholder) {
        var escapeMatch = /^\x00MDESC(\d+)\x00$/.exec(placeholder);
        if (escapeMatch) return protectedMarkdownEscapes[parseInt(escapeMatch[1], 10)] || '';
        if (Object.prototype.hasOwnProperty.call(placeholderSources, placeholder)) {
            return escapeHtml(placeholderSources[placeholder]);
        }
        return '';
    }
    for (let elementIndex = 0; elementIndex < protectedElements.length; elementIndex++) {
        if (typeof protectedElements[elementIndex] === 'string') {
            protectedElements[elementIndex] = _mdNeutralizeTagPlaceholders(protectedElements[elementIndex], resolveAttributePlaceholder);
        }
    }

    // Now escape HTML to prevent XSS
    let html = text
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/\\(\$)/g, '$1');

    // Restore protected fenced code blocks BEFORE line-by-line processing
    html = html.replace(/\x00FENCEDCODE(\d+)\x00/g, function (match, index) {
        return protectedFencedCode[parseInt(index)] || match;
    });

    // Helper function to apply inline styles (bold, italic, code, etc.)
    function applyInlineStyles(text) {
        // A bare address becomes a link, and is set aside until the end: the
        // "*" and "_" an address can hold (a Teams or SharePoint link) are
        // part of it, not emphasis, and the passes below would otherwise cut
        // the link in two with an <em>. The emphasis markers that close a
        // format right behind the address ("**see https://x.y**") are not
        // part of it.
        var protectedUrls = [];
        function linkifyPlainUrls(input) {
            // An address stops at a placeholder (\x00…) and at an escaped < or >:
            // swallowing a protected span put its tag inside href="…", whose
            // quote then let the span's style write attributes of the link
            // A paragraph's lines are joined with <br> before this runs, so an
            // address that opens a line follows a <br>, not a space or ^
            var urlRegex = /((?:^|[\s(]|<br>)[*_~]*)((?:https?:\/\/)(?:(?!&lt;|&gt;)[^\s<\x00])+)/g;
            return input.replace(urlRegex, function (match, prefix, url) {
                var parts = _mdSplitAutolinkTrailing(url);
                url = parts[0];
                var trailing = parts[1];
                if (!url) return match;
                protectedUrls.push('<a href="' + _mdEscapeAttributeQuotes(url) + '" target="_blank" rel="noopener">' + url + '</a>');
                return prefix + '\x00URL' + (protectedUrls.length - 1) + '\x00' + trailing;
            });
        }

        // First, protect inline code content from other replacements
        let protectedCode = [];
        let codeIndex = 0;
        text = text.replace(/`([^`]+)`/g, function (match, code) {
            let placeholder = '\x00CODE' + codeIndex + '\x00';
            protectedCode[codeIndex] = '<code>' + code + '</code>';
            codeIndex++;
            return placeholder;
        });

        // Handle angle bracket URLs <https://example.com>
        text = text.replace(/&lt;(https?:\/\/(?:(?!&lt;|&gt;)[^\s\x00])+)&gt;/g, function (match, url) {
            protectedUrls.push('<a href="' + _mdEscapeAttributeQuotes(url) + '" target="_blank" rel="noopener">' + url + '</a>');
            return '\x00URL' + (protectedUrls.length - 1) + '\x00';
        });

        // Auto-link plain URLs like GitHub-style markdown behavior
        text = linkifyPlainUrls(text);

        text = _mdApplyInlineEmphasis(text);

        // The addresses set aside above, as links
        text = text.replace(/\x00URL(\d+)\x00/g, function (match, index) {
            return protectedUrls[parseInt(index, 10)] || match;
        });

        // Support for <br> in markdown preview while keeping the source text clean
        text = text.replace(/&lt;br\s*\/??&gt;/gi, '<br>');

        // Restore protected code elements
        text = text.replace(/\x00CODE(\d+)\x00/g, function (match, index) {
            return protectedCode[parseInt(index)] || match;
        });

        text = text.replace(/\x00RAWCODE(\d+)\x00/g, function (match, index) {
            var code = protectedRawCode[parseInt(index, 10)];
            return (typeof code !== 'undefined') ? '<code>' + escapeHtml(code) + '</code>' : match;
        });

        // Restore protected elements (images, links, spans, tags, iframes, videos, audio, and Excalidraw).
        // A link around an image ([![alt](src)](url)) holds the image's placeholder
        // in its text, so the restore runs again until nothing nested is left.
        const protectedElementPattern = /\x00P(IMG|LNK|SPAN|TAG|IFRAME|VIDEO|AUDIO|EXCALIDRAW|BLOCKID)(\d+)\x00/g;
        for (let pass = 0; pass < 3; pass++) {
            const restored = text.replace(protectedElementPattern, function (match, type, index) {
                return protectedElements[parseInt(index)] || match;
            });
            if (restored === text) break;
            text = restored;
        }

        text = text.replace(/\x00RAWCODE(\d+)\x00/g, function (match, index) {
            var code = protectedRawCode[parseInt(index, 10)];
            return (typeof code !== 'undefined') ? '<code>' + escapeHtml(code) + '</code>' : match;
        });

        // Restore protected inline math
        text = text.replace(/\x00MATHINLINE(\d+)\x00/g, function (match, index) {
            var mathContent = protectedMathInline[parseInt(index)];
            if (mathContent) {
                return '<span class="math-inline" data-math="' + escapeHtml(mathContent) + '"></span>';
            }
            return match;
        });

        return text;
    }

    // Render the collected lines of a blockquote/callout body: heading and
    // horizontal-rule lines become real <h1>-<h6>/<hr> elements, everything
    // else keeps the historical inline-styles-joined-by-<br> behavior. Blank
    // lines adjacent to those blocks are dropped since the block provides its
    // own spacing.
    // A run of list lines inside a quote or a callout body (same as
    // $renderQuoteList in markdown_parser.php): nested by indentation, with the
    // start number of an ordered list and the box of a task. The boxes are
    // disabled, having no data-line to write back to. Before 7.0 a rich-text
    // callout could hold a list, and the conversion writes it as "> - item".
    function renderQuoteList(listLines) {
        let html = '';
        const stack = [];
        for (const line of listLines) {
            const m = line.match(/^(\s*)([-*+]|(\d{1,9}(?:\.\d{1,9})*)[.)]|[a-zA-Z][.)]|[ivxlcdm]{2,8}[.)]|[IVXLCDM]{2,8}[.)])(?:\s+(?:\[([ xX])\]\s+)?(.*))?$/);
            if (!m) {
                // Text further in than an item goes on with it, on a new line
                const textIndent = line.match(/^\s*/)[0].replace(/\t/g, '    ').length;
                while (stack.length > 1 && textIndent <= stack[stack.length - 1].indent) {
                    html += '</li></' + stack.pop().tag + '>';
                }
                if (stack.length) html += '<br>' + applyInlineStyles(line.trim());
                continue;
            }
            const indent = m[1].replace(/\t/g, '    ').length;
            while (stack.length && indent < stack[stack.length - 1].indent) {
                html += '</li></' + stack.pop().tag + '>';
            }
            let top = stack.length ? stack[stack.length - 1] : null;
            const type = m[3] !== undefined ? 'number'
                : _mdListMarkerType(m[2], top && indent === top.indent ? top.type : null);
            if (!type) {
                // "c." that cannot start a list: text of the item above
                if (top) html += ' ' + applyInlineStyles(line.trim());
                continue;
            }
            const tag = type === 'bullet' ? 'ul' : 'ol';
            const task = m[4] !== undefined;
            const content = m[5] || '';
            if (top && indent === top.indent && type !== top.type) {
                html += '</li></' + stack.pop().tag + '>';
                top = stack.length ? stack[stack.length - 1] : null;
            }
            if (top && indent === top.indent) {
                html += '</li>';
            } else {
                if (tag === 'ol') {
                    html += _mdOrderedListOpenTag(type === 'number' ? _mdOrderedListStart(m[3]) : null, type, _mdListDelim(m[2]));
                } else {
                    html += task ? '<ul class="task-list">' : '<ul>';
                }
                stack.push({ indent: indent, tag: tag, type: type });
            }
            if (task) {
                html += '<li class="task-list-item"><input type="checkbox" class="markdown-task-checkbox" disabled' + (m[4].toLowerCase() === 'x' ? ' checked' : '') + '> <span class="task-text">' + applyInlineStyles(content) + '</span>';
            } else {
                html += '<li>' + (content.trim() === '' ? _MD_EMPTY_LIST_ITEM_HTML : applyInlineStyles(content));
            }
        }
        while (stack.length) {
            html += '</li></' + stack.pop().tag + '>';
        }
        return html;
    }

    function renderQuoteLines(quoteLines) {
        let htmlParts = [];
        let textRun = [];
        let skipBlankAfterBlock = false;
        function flushRun() {
            if (textRun.length) {
                htmlParts.push(textRun.map(l => applyInlineStyles(l)).join('<br>'));
                textRun = [];
            }
        }
        function trimTrailingBlanks() {
            while (textRun.length && textRun[textRun.length - 1].trim() === '') textRun.pop();
        }
        const LIST_LINE = /^\s*(?:[-*+]|\d{1,9}(?:\.\d{1,9})*[.)])\s+\S/;
        // A lettered or roman item starts a run at a, A, i or I only, and
        // continues one at any letter
        const LETTERED_LINE = /^\s*(?:[a-zA-Z]|[ivxlcdm]{2,8}|[IVXLCDM]{2,8})[.)](?:\s+\S|\s*$)/;
        // (an empty item starts a run too, but not right under text)
        const EMPTY_LINE = /^\s*(?:[-*+]|\d{1,9}(?:\.\d{1,9})*[.)])\s*$/;
        const underText = () => textRun.length > 0 && textRun[textRun.length - 1].trim() !== '';
        for (let qi = 0; qi < quoteLines.length; qi++) {
            const ql = quoteLines[qi];
            if (/^\s*(?:&gt;|>)/.test(ql)) {
                // A quote inside the quote ("> > text")
                const nested = [];
                let nm;
                while (qi < quoteLines.length && (nm = quoteLines[qi].match(/^\s*(?:&gt;|>)[ \t]?(.*)$/))) {
                    nested.push(nm[1]);
                    qi++;
                }
                qi--;
                trimTrailingBlanks();
                flushRun();
                htmlParts.push('<blockquote>' + renderQuoteLines(nested) + '</blockquote>');
                skipBlankAfterBlock = true;
                continue;
            }
            if (LIST_LINE.test(ql) || _MD_LETTERED_LIST_START_REGEX.test(ql) || ((EMPTY_LINE.test(ql) || _MD_EMPTY_LETTERED_LIST_START_REGEX.test(ql)) && !underText())) {
                const items = [];
                const listIndent = ql.match(/^\s*/)[0].replace(/\t/g, '    ').length;
                const continuesItem = (l) => /^\s+(?!&gt;|>)\S/.test(l) && l.match(/^\s*/)[0].replace(/\t/g, '    ').length > listIndent;
                while (qi < quoteLines.length && (continuesItem(quoteLines[qi]) || LIST_LINE.test(quoteLines[qi]) || EMPTY_LINE.test(quoteLines[qi]) || LETTERED_LINE.test(quoteLines[qi]))) {
                    items.push(quoteLines[qi]);
                    qi++;
                }
                qi--;
                trimTrailingBlanks();
                flushRun();
                htmlParts.push(renderQuoteList(items));
                skipBlankAfterBlock = true;
                continue;
            }
            let hm = ql.match(/^(#{1,6})\s+(.+)$/);
            if (hm) {
                trimTrailingBlanks();
                flushRun();
                let level = hm[1].length;
                htmlParts.push('<h' + level + '>' + applyInlineStyles(hm[2]) + '</h' + level + '>');
                skipBlankAfterBlock = true;
            } else if (ql.match(/^\s*(\*{3,}|-{3,}|_{3,})\s*$/)) {
                trimTrailingBlanks();
                flushRun();
                htmlParts.push('<hr>');
                skipBlankAfterBlock = true;
            } else if (skipBlankAfterBlock && ql.trim() === '') {
                continue;
            } else {
                skipBlankAfterBlock = false;
                textRun.push(ql);
            }
        }
        flushRun();
        return htmlParts.join('');
    }

    // Renders a collected blockquote body: a callout when its first line declares
    // one, a plain <blockquote> otherwise.
    function renderBlockquoteHtml(blockquoteLines) {
        let firstLine = blockquoteLines.length > 0 ? blockquoteLines[0].trim() : '';
        let callout = _mdParseCalloutHeader(firstLine);
        if (!callout) {
            return '<blockquote>' + renderQuoteLines(blockquoteLines) + '</blockquote>';
        }

        let bodyLines = callout.remainder ? [callout.remainder] : [];
        for (let bi = 1; bi < blockquoteLines.length; bi++) {
            bodyLines.push(blockquoteLines[bi]);
        }

        let titleHtml = callout.customTitle;
        if (titleHtml === null) {
            let defaultTitle = callout.type.charAt(0).toUpperCase() + callout.type.slice(1);
            titleHtml = (window.t ? window.t('slash_menu.callout_' + callout.type, null, defaultTitle) : defaultTitle);
        }
        let bodyHtml = renderQuoteLines(bodyLines);
        let titleInner = _mdGetCalloutIconSvg(callout.type) +
            '<span class="callout-title-text">' + applyInlineStyles(titleHtml) + '</span>';

        if (callout.fold) {
            return '<details class="callout callout-' + callout.type + '"' + (callout.fold === '+' ? ' open' : '') + '>' +
                '<summary class="callout-title">' + titleInner + _MD_CALLOUT_FOLD_ICON + '</summary>' +
                '<div class="callout-body">' + bodyHtml + '</div>' +
                '</details>';
        }

        return '<aside class="callout callout-' + callout.type + '">' +
            '<div class="callout-title">' + titleInner + '</div>' +
            '<div class="callout-body">' + bodyHtml + '</div>' +
            '</aside>';
    }

    // Process line by line for block-level elements
    let lines = html.split('\n');
    let result = [];
    let currentParagraph = [];
    let textUnderList = false; // no empty line since the last list ended
    let paragraphStartLine = -1;
    let inCodeBlock = false;
    let codeBlockLang = '';
    let codeBlockContent = [];
    let codeBlockIndent = '';
    let codeBlockEnd = -1;
    let codeBlockStartLine = -1;

    // Line of the markdown source each of `lines` comes from, for data-line.
    // A block placeholder's line sits one below the source line it starts on
    // (the '\n' put before it), and every line after it moves by the 2 line
    // breaks added minus those of the source text it replaced.
    let sourceLineNumbers = [];
    let placeholderShift = 0;
    for (let li = 0; li < lines.length; li++) {
        let placeholders = lines[li].match(/\x00(?:MATHBLOCK|PEXCALIDRAW|PTASKEMBED|PATTCARD|PNOTEEMBED)\d+\x00/g);
        if (!placeholders) {
            sourceLineNumbers.push(li - placeholderShift);
            continue;
        }
        sourceLineNumbers.push(li - placeholderShift - 1);
        placeholders.forEach(function (placeholder) {
            placeholderShift += 2 - (blockPlaceholderNewlines[placeholder] || 0);
        });
    }

    function sourceLineOf(index) {
        return sourceLineNumbers[index];
    }

    // Handed to _mdParseNestedList so list rendering does not need the parser's
    // whole closure
    let listContext = {
        lines: lines,
        renderInline: applyInlineStyles,
        getSourceLine: sourceLineOf
    };

    function flushParagraph() {
        if (currentParagraph.length > 0) {
            // Process line breaks according to GitHub Flavored Markdown rules:
            // - Single line breaks become <br> (visible line breaks)
            // - Lines ending with 2+ spaces also become <br> (redundant but consistent)
            let processedLines = [];
            for (let i = 0; i < currentParagraph.length; i++) {
                let line = currentParagraph[i];
                if (i < currentParagraph.length - 1) {
                    // Check if line ends with 2+ spaces (remove trailing spaces, add <br>)
                    if (line.match(/\s{2,}$/)) {
                        processedLines.push(line.replace(/\s{2,}$/, '') + '<br>');
                    } else {
                        // GitHub style: single line breaks become <br>
                        processedLines.push(line + '<br>');
                    }
                } else {
                    // Last line - no <br> needed
                    processedLines.push(line);
                }
            }
            // The source line under a block copied from a Git repository
            // (js/git-file.js), alone in its paragraph
            const gitSource = currentParagraph.length === 1 && /^\*Git: \S.*\*\s*$/.test(currentParagraph[0].trim());
            let para = processedLines.join('');
            para = applyInlineStyles(para);
            result.push('<p data-line="' + paragraphStartLine + '"' + (gitSource ? ' class="git-file-source"' : '') + '>' + para + '</p>');
            currentParagraph = [];
            paragraphStartLine = -1;
        }
    }

    // Widths read on the line above the table being rendered
    let pendingColumnWidths = null;

    for (let i = 0; i < lines.length; i++) {
        let line = lines[i];

        // Handle code blocks
        if (line.match(/^\s*```/)) {
            flushParagraph();
            if (!inCodeBlock) {
                inCodeBlock = true;
                codeBlockLang = line.replace(/^\s*```/, '').trim();
                codeBlockIndent = line.match(/^\s*/)[0];
                codeBlockContent = [];
                codeBlockStartLine = sourceLineOf(i);
            } else {
                inCodeBlock = false;
                codeBlockEnd = i;
                let codeContent = codeBlockContent.join('\n');
                if (_mdIsMermaidCodeBlockLanguage(codeBlockLang)) {
                    result.push(_mdRenderMermaidBlock(_mdUnescapeMermaidSource(codeContent), codeBlockStartLine));
                } else {
                    result.push(_mdRenderFencedCodeBlockHtml(codeContent, codeBlockLang, codeBlockStartLine, true));
                }
                codeBlockContent = [];
                codeBlockLang = '';
                codeBlockStartLine = -1;
            }
            continue;
        }

        if (inCodeBlock) {
            codeBlockContent.push(_mdStripFenceIndent(line, codeBlockIndent));
            continue;
        }

        // Indented code blocks: lines starting with 4 spaces or a tab (#1110).
        // As in CommonMark and the editor, such a line right under a line of
        // a paragraph cannot start one (#1876): it goes through the rules
        // below like any other line, so it is a list item or more text of the
        // paragraph. Right under the code block of a list item the indentation
        // is counted from the fence. Same in markdown_parser.php.
        let ownIndent = i === codeBlockEnd + 1 ? _mdStripFenceIndent(line, codeBlockIndent) : line;
        if (currentParagraph.length === 0 && line.match(/^(    |\t)/) && ownIndent.match(/^(    |\t)/)) {
            flushParagraph();
            let indentedBlockStartLine = sourceLineOf(i);
            let indentedLines = [];
            while (i < lines.length && (lines[i].match(/^(    |\t)/) || lines[i].trim() === '')) {
                indentedLines.push(lines[i].replace(/^(    |\t)/, ''));
                i++;
            }
            // Remove trailing blank lines
            while (indentedLines.length > 0 && indentedLines[indentedLines.length - 1].trim() === '') {
                indentedLines.pop();
            }
            i--; // The for loop will increment
            // Lines are already HTML-escaped at this point; only the placeholders
            // still need to be swapped back for their (escaped) markdown source.
            result.push('<pre class="indented-pre" data-line="' + indentedBlockStartLine + '">' + restorePlaceholderSources(indentedLines.join('\n')) + '</pre>');
            continue;
        }

        // "^id" alone on its line: it names the block above, and takes no
        // room of its own (js/note-embed.js reads it)
        let blockIdLineMatch = line.match(/^\s*\x00PBLOCKID(\d+)\x00\s*$/);
        if (blockIdLineMatch) {
            flushParagraph();
            let anchor = protectedElements[parseInt(blockIdLineMatch[1], 10)] || '';
            let idMatch = anchor.match(/data-block-id="([^"]*)"/);
            if (idMatch) {
                result.push('<div class="md-block-id-line" data-block-id="' + idMatch[1] + '" data-line="' + sourceLineOf(i) + '" hidden></div>');
                continue;
            }
        }

        let excalidrawMatch = line.match(/^\s*\x00PEXCALIDRAW(\d+)\x00\s*$/);
        if (excalidrawMatch) {
            flushParagraph();
            let index = parseInt(excalidrawMatch[1], 10);
            let excalidrawHtml = protectedElements[index] || line;
            excalidrawHtml = excalidrawHtml.replace(/^(<div\b)/, '$1 data-line="' + sourceLineOf(i) + '"');
            result.push(excalidrawHtml);
            continue;
        }

        let taskEmbedMatch = line.match(/^\s*\x00PTASKEMBED(\d+)\x00\s*$/);
        if (taskEmbedMatch) {
            flushParagraph();
            result.push(protectedElements[parseInt(taskEmbedMatch[1], 10)] || line);
            continue;
        }

        let noteEmbedMatch = line.match(/^\s*\x00PNOTEEMBED(\d+)\x00\s*$/);
        if (noteEmbedMatch) {
            flushParagraph();
            let embedHtml = protectedElements[parseInt(noteEmbedMatch[1], 10)] || line;
            result.push(embedHtml.replace(/^<div\b/, '<div data-line="' + sourceLineOf(i) + '"'));
            continue;
        }

        let attachmentCardMatch = line.match(/^\s*\x00PATTCARD(\d+)\x00\s*$/);
        if (attachmentCardMatch) {
            flushParagraph();
            let cardHtml = protectedElements[parseInt(attachmentCardMatch[1], 10)] || line;
            result.push(cardHtml.replace(/^(<(?:div|p)\b)/, '$1 data-line="' + sourceLineOf(i) + '"'));
            continue;
        }

        // A line that is only an embedded player (iframe, video, audio) is a
        // block of its own, even right under or over a line of text (a dropped
        // audio file is written with no blank line around it): inside a
        // paragraph, the <br> after a block element draws an empty line.
        // Same markup as the player between two blank lines.
        if (/^\s*\x00P(?:IFRAME|VIDEO|AUDIO)\d+\x00\s*$/.test(line)) {
            flushParagraph();
            result.push('<p data-line="' + sourceLineOf(i) + '">' + applyInlineStyles(line.trim()) + '</p>');
            continue;
        }

        // Check for math block placeholders
        if (line.match(/\x00MATHBLOCK\d+\x00/)) {
            flushParagraph();
            line = line.replace(/\x00MATHBLOCK(\d+)\x00/g, function (match, index) {
                var mathContent = protectedMathBlocks[parseInt(index)];
                if (mathContent) {
                    return '<span class="math-block" data-math="' + escapeHtml(mathContent) + '"></span>';
                }
                return match;
            });
            result.push(line);
            continue;
        }

        // Check for protected HTML block tags (details, summary) to prevent wrapping in <p>
        // This ensures they are treated as block-level elements
        let ptagMatch = line.match(/^\x00PTAG(\d+)\x00/);
        if (ptagMatch) {
            let index = parseInt(ptagMatch[1]);
            let tagContent = protectedElements[index];
            if (tagContent && (
                tagContent.toLowerCase().startsWith('<details') ||
                tagContent.toLowerCase().startsWith('</details') ||
                tagContent.toLowerCase().startsWith('<summary') ||
                tagContent.toLowerCase().startsWith('</summary')
            )) {
                flushParagraph();
                result.push(applyInlineStyles(line));
                continue;
            }
        }

        // Empty line - paragraph separator
        if (line.trim() === '') {
            textUnderList = false;
            flushParagraph();

            // Preserve consecutive blank lines in preview so intentional spacing stays visible.
            let blankLineCount = 1;
            while (i + 1 < lines.length && lines[i + 1].trim() === '') {
                blankLineCount++;
                i++;
            }

            let previousResult = result.length > 0 ? result[result.length - 1] : '';
            let isPreviousTaskEmbed = /^<div class="tasklist-embed"/.test(previousResult);
            let isNextTaskEmbed = (i + 1 < lines.length) && /^\s*\x00PTASKEMBED\d+\x00\s*$/.test(lines[i + 1]);
            // An attachment card line is protected the same way, a synthetic
            // newline on each side, but it keeps the authored blank line: the
            // card is spaced like a paragraph (its line carries the margin),
            // so only the synthetic newline is swallowed.
            let isPreviousAttachmentCard = /^<(?:div|p)\b[^>]*\bclass="attachment-card-line(?:-off)?"/.test(previousResult)
                || /^<div\b[^>]*\bclass="note-embed"/.test(previousResult);
            let isNextAttachmentCard = (i + 1 < lines.length) && /^\s*\x00P(?:ATTCARD|NOTEEMBED)\d+\x00\s*$/.test(lines[i + 1]);

            // The first blank line is the block separator itself: the paragraph,
            // heading, list, ... on either side already carries the margin that
            // renders it, so emitting a placeholder for it would double the gap.
            // Only the extra blank lines an author typed on purpose become
            // placeholders.
            let placeholdersToAdd = Math.max(blankLineCount - 1, 0);
            // The task-embed protection adds a synthetic newline on each side
            // of the marker; swallow it plus the single authored blank line so
            // the widget sits flush against the surrounding text (no spacer
            // above or below the widget)
            if (isNextTaskEmbed) {
                placeholdersToAdd = Math.max(blankLineCount - 2, 0);
            }
            if (isPreviousTaskEmbed) {
                placeholdersToAdd = Math.max(placeholdersToAdd - 2, 0);
            }
            if (isNextAttachmentCard) {
                placeholdersToAdd = Math.max(placeholdersToAdd - 1, 0);
            }
            if (isPreviousAttachmentCard) {
                placeholdersToAdd = Math.max(placeholdersToAdd - 1, 0);
            }
            for (let bl = 0; bl < placeholdersToAdd; bl++) {
                result.push('<p class="blank-line">&nbsp;</p>');
            }
            continue;
        }

        // The column widths of the table right below (js/markdown-source.js):
        // not shown, they go to the table. Above anything else, it is text.
        var columnWidthsMatch = parseMarkdownColumnWidthsLine(line);
        if (columnWidthsMatch && isMarkdownTableStart(lines[i + 1] || '', lines[i + 2] || '')) {
            flushParagraph();
            pendingColumnWidths = columnWidthsMatch;
            continue;
        }

        // A line aligned the GitHub README way, <p align="center">text</p>
        // (js/markdown-formatting.js applyMarkdownAlignment), the text inside
        // still Markdown. The tag is escaped here. Consecutive lines with the
        // same alignment are one paragraph, like consecutive plain lines.
        var alignedMatch = line.match(_MD_ALIGNED_LINE_REGEX);
        if (alignedMatch) {
            flushParagraph();
            var alignValue = alignedMatch[1].toLowerCase();
            var alignedStartLine = sourceLineOf(i);
            var alignedLines = [applyInlineStyles(alignedMatch[2])];
            var nextAligned;
            while (i + 1 < lines.length && (nextAligned = lines[i + 1].match(_MD_ALIGNED_LINE_REGEX)) && nextAligned[1].toLowerCase() === alignValue) {
                alignedLines.push(applyInlineStyles(nextAligned[2]));
                i++;
            }
            result.push('<p data-line="' + alignedStartLine + '" style="text-align: ' + alignValue + ';">' + alignedLines.join('<br>') + '</p>');
            continue;
        }

        // Headers (h1-h6). Up to three spaces of indentation are allowed
        // before the hashes, as in CommonMark; four spaces were already taken
        // by the indented code block rule above.
        var headingMatch = line.match(/^ {0,3}(#{1,6})\s+(.+)$/);
        if (headingMatch) {
            flushParagraph();
            var level = headingMatch[1].length;
            var content = headingMatch[2];
            result.push('<h' + level + ' data-line="' + sourceLineOf(i) + '">' + applyInlineStyles(content) + '</h' + level + '>');
            continue;
        }

        // Horizontal rules - allow spaces and require at least 3 characters
        if (line.trim().match(/^(\*{3,}|-{3,}|_{3,})$/)) {
            flushParagraph();
            result.push('<hr>');
            continue;
        }

        // Blockquotes - collect multi-line blockquotes
        if (line.match(/^(&gt;|>)[ \t]?(.*)$/)) {
            flushParagraph();
            let blockquoteLines = [];
            let quoteContent = line.replace(/^(&gt;|>)[ \t]?(.*)$/, '$2');
            blockquoteLines.push(quoteContent);

            // Continue collecting consecutive blockquote lines
            while (i + 1 < lines.length && lines[i + 1].match(/^(&gt;|>)[ \t]?(.*)$/)) {
                i++;
                let nextContent = lines[i].replace(/^(&gt;|>)[ \t]?(.*)$/, '$2');
                blockquoteLines.push(nextContent);
            }

            result.push(renderBlockquoteHtml(blockquoteLines));
            continue;
        }

        // Task lists (checkboxes) - must be checked before unordered lists
        if (line.match(_MD_TASK_LIST_LINE_REGEX)) {
            flushParagraph();
            let listResult = _mdParseNestedList(i, true, listContext);
            result.push('<ul class="task-list">' + listResult.items.join('') + '</ul>');
            i = listResult.endIndex;
            textUnderList = true;
            continue;
        }

        // An empty item opens a list, but not right under a line of text
        // (right under a list, the text is what its last item left there)
        let emptyItem = currentParagraph.length === 0 || textUnderList ? line.match(_MD_EMPTY_LIST_ITEM_REGEX) : null;
        let emptyItemStart = emptyItem ? _mdListMarkerType(emptyItem[2], null) : null;

        // Unordered lists
        if (line.match(/^\s*[\*\-\+]\s+(.+)$/) || emptyItemStart === 'bullet') {
            flushParagraph();
            let listResult = _mdParseNestedList(i, false, listContext);
            result.push('<ul>' + listResult.items.join('') + '</ul>');
            i = listResult.endIndex;
            textUnderList = true;
            continue;
        }

        // Ordered lists
        if (line.match(/^\s*\d+(?:\.\d+)*\.\s+(.+)$/) || _MD_LETTERED_LIST_START_REGEX.test(line) || emptyItemStart === 'number' ||
            (emptyItem && _MD_EMPTY_LETTERED_LIST_START_REGEX.test(line))) {
            flushParagraph();
            let listResult = _mdParseNestedList(i, false, listContext);
            result.push(_mdOrderedListOpenTag(listResult.start, listResult.type, listResult.delim) + listResult.items.join('') + '</ol>');
            i = listResult.endIndex;
            textUnderList = true;
            continue;
        }

        // Tables - require a header separator row so plain pipe-delimited text stays editable as text.
        if (isMarkdownTableStart(line, lines[i + 1] || '')) {
            flushParagraph();

            let tableStartLine = sourceLineOf(i);
            let tableRows = [];
            let tableAlignments = [];
            let isFirstRow = true;

            // Collect all consecutive table rows
            while (i < lines.length && isMarkdownTableRowLine(lines[i])) {
                let currentLine = lines[i].trim();

                // Check if this is a header separator line (|---|---|)
                if (isMarkdownTableSeparatorLine(currentLine)) {
                    tableAlignments = getMarkdownTableCells(currentLine)
                        .map(function (cell) {
                            let marker = cell.trim();
                            let alignLeft = marker.startsWith(':');
                            let alignRight = marker.endsWith(':');
                            if (alignLeft && alignRight) return 'center';
                            if (alignRight) return 'right';
                            if (alignLeft) return 'left';
                            return '';
                        });
                    i++;
                    continue;
                }

                let logicalRow = currentLine;
                while (!/\|\s*$/.test(logicalRow) && i + 1 < lines.length) {
                    let nextLine = lines[i + 1].trim();
                    if (nextLine === '' || isMarkdownTableRowLine(nextLine)) {
                        break;
                    }

                    i++;
                    logicalRow += '\n' + nextLine;
                }

                // Parse table cells
                let cells = getMarkdownTableCells(logicalRow);

                tableRows.push({
                    cells: cells,
                    isHeader: isFirstRow
                });

                if (isFirstRow) {
                    isFirstRow = false;
                }

                i++;
            }
            i--; // Adjust because the for loop will increment

            if (tableRows.length > 0) {
                // =SUM(col), =AVG(row)... cells show their value
                if (typeof window !== 'undefined' && window.pzTableFormulas) {
                    window.pzTableFormulas.resolveMarkdownRows(tableRows);
                }
                result.push(_mdRenderTableHtml(tableRows, tableAlignments, tableStartLine, applyInlineStyles, pendingColumnWidths));
            }
            pendingColumnWidths = null;
            continue;
        }

        // Regular text - add to current paragraph
        if (paragraphStartLine === -1) {
            paragraphStartLine = sourceLineOf(i);
        }
        currentParagraph.push(line);
    }

    // Flush any remaining paragraph
    flushParagraph();

    // Handle unclosed code block. Note it passes withLanguageAttr=false: an
    // unclosed highlighted fence has never carried data-language on its <pre>,
    // unlike the closed-fence path above.
    if (inCodeBlock && codeBlockContent.length > 0) {
        result.push(_mdRenderFencedCodeBlockHtml(codeBlockContent.join('\n'), codeBlockLang, codeBlockStartLine, false));
    }

    return restoreMarkdownBackslashEscapes(result.join('\n'));
}

/**
 * Render markdown content into a preview div, with optional post-processing
 * (Mermaid, math, syntax highlighting, interactivity).
 */

// Public API of this file.
window.parseMarkdown = parseMarkdown;

// Shared with markdown-view-modes.js. Listed explicitly so the cross-file
// surface of this module is visible here, and so renaming one of them fails
// the lint rather than silently breaking a caller in another file.
window.initMermaid = initMermaid;
