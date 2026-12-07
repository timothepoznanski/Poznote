<?php
lib('code-block-fold');

// The controls of a code block's "..." menu the account shows outside it
// (js/copy-code-on-focus.js). index.php writes the result straight into an
// attribute the stylesheets match on, so only known ids may come out.

test('pinned code block controls keep the known ids, in the menu order', function () {
    assertSame(['wrap', 'copy'], poznoteCodeBlockPinnedActions('["copy","wrap"]'));
    assertSame(['copy'], poznoteCodeBlockPinnedActions('["copy","evil\" onclick","copy"]'));
});

test('a value never set pins copy, an emptied list stays empty', function () {
    assertSame(['copy'], poznoteCodeBlockPinnedActions(null));
    assertSame(['copy'], poznoteCodeBlockPinnedActions(''));
    assertSame([], poznoteCodeBlockPinnedActions('[]'));
});

test('anything that is not a list of ids reads as nothing pinned', function () {
    foreach (['copy', '{"a":"copy"}x', '42', '[1,2]'] as $value) {
        assertSame([], poznoteCodeBlockPinnedActions($value));
    }
});
