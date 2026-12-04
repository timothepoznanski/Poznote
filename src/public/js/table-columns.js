/**
 * Reads the alignment of a drawn table's column, row or cell, for the
 * Markdown table menu (js/table-context-menu.js): the alignment button of
 * the current column is highlighted when the whole column shares it.
 */
(function () {
    'use strict';

    // ─── Table grid ──────────────────────────────────────────────────────────

    /**
     * Maps the table to a grid of cells indexed by visual column, so that
     * colspan/rowspan cells occupy every slot they cover.
     */
    function buildGrid(table) {
        var grid = [];
        for (var r = 0; r < table.rows.length; r++) {
            grid[r] = grid[r] || [];
            var c = 0;
            var cells = table.rows[r].cells;
            for (var i = 0; i < cells.length; i++) {
                var cell = cells[i];
                while (grid[r][c]) c++;
                var colSpan = Math.max(1, cell.colSpan || 1);
                var rowSpan = Math.max(1, cell.rowSpan || 1);
                for (var dr = 0; dr < rowSpan && r + dr < table.rows.length; dr++) {
                    grid[r + dr] = grid[r + dr] || [];
                    for (var dc = 0; dc < colSpan; dc++) {
                        grid[r + dr][c + dc] = cell;
                    }
                }
                c += colSpan;
            }
        }
        return grid;
    }

    /** First and last visual columns covered by the cell. */
    function cellColumns(cell, grid) {
        var row = grid[cell.parentElement.rowIndex] || [];
        var first = row.indexOf(cell);
        if (first === -1) return null;
        return { first: first, last: first + Math.max(1, cell.colSpan || 1) - 1 };
    }

    /** Cells of a visual column, each listed once. */
    function columnCells(grid, col) {
        var result = [];
        grid.forEach(function (row) {
            var cell = row[col];
            if (!cell || result.indexOf(cell) !== -1) return;
            result.push(cell);
        });
        return result;
    }

    // ─── Alignment ───────────────────────────────────────────────────────────

    function readAlignment(cell) {
        var value = window.getComputedStyle(cell).textAlign || '';
        if (value.indexOf('center') !== -1) return 'center';
        if (value === 'right' || value === 'end') return 'right';
        return 'left';
    }

    /** The cell itself, or the cells of its column / row. */
    function lineCells(table, cell, scope) {
        if (scope === 'cell') return [cell];
        var grid = buildGrid(table);
        if (scope === 'row') {
            var result = [];
            (grid[cell.parentElement.rowIndex] || []).forEach(function (target) {
                if (target && result.indexOf(target) === -1) result.push(target);
            });
            return result;
        }
        var cols = cellColumns(cell, grid);
        return cols ? columnCells(grid, cols.first) : [];
    }

    /** Alignment shared by the whole column / row, or null when mixed. */
    function readLineAlignment(table, cell, scope) {
        var cells = lineCells(table, cell, scope);
        if (!cells.length) return null;
        var first = readAlignment(cells[0]);
        return cells.every(function (target) { return readAlignment(target) === first; }) ? first : null;
    }

    window.pzTableColumns = {
        readLineAlignment: readLineAlignment
    };
})();
