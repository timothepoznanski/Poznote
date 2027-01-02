<?php
// The columns of a board, as a drop sends them (src/lib/board-columns.php)

lib('board-columns');

test('board columns: up to the limit of the board asked about', function () {
    assertSame([7 => 40, 8 => 1], poznoteNormalizeBoardColumns(['7' => 40, '8' => '1'], POZNOTE_DASHBOARD_MAX_COLUMNS));
    assertSame(null, poznoteNormalizeBoardColumns([7 => 41], POZNOTE_DASHBOARD_MAX_COLUMNS));
    assertSame(null, poznoteNormalizeBoardColumns([7 => 0], POZNOTE_DASHBOARD_MAX_COLUMNS));
    assertSame(null, poznoteNormalizeBoardColumns('7', POZNOTE_DASHBOARD_MAX_COLUMNS));
});

test('visible order: note ids, each once, anything else refused', function () {
    assertSame([3, 1, 2], poznoteNormalizeVisibleOrder([3, '1', 3, 2]));
    assertSame([], poznoteNormalizeVisibleOrder([]));
    assertSame(null, poznoteNormalizeVisibleOrder([3, 'x']));
    assertSame(null, poznoteNormalizeVisibleOrder([[3]]));
    assertSame(null, poznoteNormalizeVisibleOrder(null));
});
