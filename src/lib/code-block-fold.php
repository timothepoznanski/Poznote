<?php
/**
 * Folding a code block: how much of its listing stays on screen.
 *
 * A folded code block keeps its first lines and clips the rest
 * (css/components/code-block-fold.css). The account picks how many on the
 * Settings page (Display > Code), and the pages that show code blocks pass
 * the number on: index.php on <body>, api_export_note.php on an exported
 * page. 0 means a folded block shows none of its code, which is what folding
 * did before the first lines were kept.
 */

/**
 * The controls of a code block's "..." menu that the account shows outside
 * it too, next to the menu button (the pin of each entry,
 * js/copy-code-on-focus.js). None by default: everything is in the menu.
 */
const POZNOTE_CODE_BLOCK_PINNABLE_ACTIONS = ['label', 'collapse', 'wrap', 'line-numbers', 'copy', 'delete'];

/** What an account that never touched a pin sees next to the "..." button. */
const POZNOTE_CODE_BLOCK_PINNED_DEFAULT = ['copy'];

/**
 * Read a code_block_pinned_actions value, a JSON list of the ids above. Never
 * set (no row, empty value) is the default, copy pinned; unpinning everything
 * stores "[]", which stays empty. An unknown id is dropped, anything else that
 * is not a list reads as none; the result is in the order of the menu.
 *
 * @return list<string>
 */
function poznoteCodeBlockPinnedActions($value): array
{
    if ($value === null || $value === false || $value === '') {
        return POZNOTE_CODE_BLOCK_PINNED_DEFAULT;
    }
    $decoded = is_string($value) ? json_decode($value, true) : null;
    if (!is_array($decoded)) {
        return [];
    }
    $picked = array_filter($decoded, 'is_string');
    return array_values(array_filter(POZNOTE_CODE_BLOCK_PINNABLE_ACTIONS, function ($id) use ($picked) {
        return in_array($id, $picked, true);
    }));
}

/** The number the Settings card accepts, and what it starts from. */
const POZNOTE_CODE_COLLAPSED_LINES_MIN = 0;
const POZNOTE_CODE_COLLAPSED_LINES_MAX = 100;
const POZNOTE_CODE_COLLAPSED_LINES_DEFAULT = 5;

/**
 * Read a code_block_collapsed_lines value. A number out of range is brought
 * back inside it, which is what the field would have done; anything that is
 * not a number at all (never set, hand-edited) falls back to the default
 * rather than to "hide everything".
 */
function poznoteCodeBlockCollapsedLines($value): int
{
    if ($value === null || $value === false || $value === '' || !is_numeric($value)) {
        return POZNOTE_CODE_COLLAPSED_LINES_DEFAULT;
    }
    return max(
        POZNOTE_CODE_COLLAPSED_LINES_MIN,
        min(POZNOTE_CODE_COLLAPSED_LINES_MAX, (int)$value)
    );
}
