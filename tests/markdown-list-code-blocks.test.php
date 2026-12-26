<?php
require_once dirname(__DIR__) . '/src/markdown_parser.php';

// A fenced code block under a list item is written with the indentation of the
// item. As in CommonMark, the code loses the indentation of its opening fence
// and keeps the rest; js/markdown-parser.js has the same rules.

test('the code of a numbered step loses the indentation of the step', function () {
    assertSame(
        "<ol><li data-line=\"0\">Install</li></ol>\n"
        . "<pre data-language=\"bash\"><code class=\"language-bash\">npm ci\nnpm start</code></pre>",
        parseMarkdown("1. Install\n   ```bash\n   npm ci\n   npm start\n   ```")
    );
    assertContains('<pre><code>npm ci</code></pre>', parseMarkdown("1. Install\n\n   ```\n   npm ci\n   ```"));
});

test('the indentation of the code itself and its blank lines are kept', function () {
    assertContains(
        "<code class=\"language-python\">def f():\n    return 1\n\nf()</code>",
        parseMarkdown("- item\n  ```python\n  def f():\n      return 1\n\n  f()\n  ```")
    );
    // At the margin nothing is taken off
    assertContains("<code class=\"language-python\">    return 1</code>", parseMarkdown("```python\n    return 1\n```"));
});

test('a line set in less than the fence only loses what it has', function () {
    assertContains("<pre><code>a\nb\n c</code></pre>", parseMarkdown("  ```\n a\nb\n   c\n  ```"));
});

test('tabs count up to the next multiple of four columns', function () {
    assertContains("<pre><code>a\n\tb</code></pre>", parseMarkdown("- item\n\t```\n\ta\n\t\tb\n\t```"));
    assertContains("<pre><code>a\n\tb</code></pre>", parseMarkdown("- item\n    ```\n\ta\n\t\tb\n    ```"));
    assertContains("<pre><code>  a</code></pre>", parseMarkdown("- item\n  ```\n\ta\n  ```"));
});

test('text right under the code of a nested item is text, not more code', function () {
    $html = parseMarkdown("- a\n  - b\n    ```\n    x\n    ```\n    after\n- c");
    assertContains('<pre><code>x</code></pre>', $html);
    assertContains('after</p>', $html);
    assertTrue(strpos($html, 'indented-pre') === false, 'no preformatted block');
    // A tab after the indentation of the fence
    assertContains('after</p>', parseMarkdown("- a\n  ```\n  x\n  ```\n  \tafter"));
    // Four columns more than the fence is preformatted text, as everywhere
    assertContains('<pre class="indented-pre" data-line="1">x</pre>', parseMarkdown("```\ncode\n```\n    x"));
});
