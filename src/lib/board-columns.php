<?php
/**
 * The columns the cards of a board stand in: what a drop sends to
 * POST /api/v1/notes/reorder, for the speed dial's list view
 * (entries.speed_dial_column, discussion #1881) and for the dashboard
 * (entries.dashboard_column).
 */

/**
 * Most columns the dashboard can be arranged in: the small cards (150px) of a
 * 5120px wide window still fit.
 */
const POZNOTE_DASHBOARD_MAX_COLUMNS = 40;

/**
 * Note id => column (from 1 to $max), or null when it is anything else.
 *
 * @param mixed $value
 * @return array<int, int>|null
 */
function poznoteNormalizeBoardColumns($value, int $max): ?array {
    if (!is_array($value) || count($value) > 2000) return null;
    $columns = [];
    foreach ($value as $noteId => $column) {
        if (!ctype_digit((string)$noteId) || (int)$noteId <= 0) return null;
        if (!is_int($column) && !(is_string($column) && ctype_digit($column))) return null;
        $column = (int)$column;
        if ($column < 1 || $column > $max) return null;
        $columns[(int)$noteId] = $column;
    }
    return $columns;
}

/**
 * The note ids of a "visible_order", each once, or null when it is not a list
 * of ids.
 *
 * @param mixed $value
 * @return int[]|null
 */
function poznoteNormalizeVisibleOrder($value): ?array {
    if (!is_array($value) || count($value) > 2000) return null;
    foreach ($value as $id) {
        if (!is_int($id) && !(is_string($id) && ctype_digit($id))) return null;
    }
    return array_values(array_unique(array_map('intval', $value)));
}
