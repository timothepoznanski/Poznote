/**
 * Columns of a drawn Markdown table:
 * - reads the alignment of a column, row or cell, for the table menu
 *   (js/table-context-menu.js): the alignment button of the current column
 *   is highlighted when the whole column shares it;
 * - resizes a column: hovering the right border of a column shows a guide,
 *   dragging it gives the column a width in px, double-clicking it fits the
 *   column to its text (its longest line, unwrapped); the table menu does it
 *   for every column at once ("Fit table to content"). The width is written in the note, on a comment above the
 *   table (<!-- col-widths: 120,auto -->, js/markdown-source.js), through
 *   the table menu's own path (action 'columnWidth'). Mouse only, in the
 *   preview and in the tables the editor draws (rich text, live preview).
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

    // ─── Column resize ───────────────────────────────────────────────────────

    var EDGE_TOLERANCE = 5;   // px each side of a border the pointer grabs it
    var MIN_COLUMN_WIDTH = 40; // px, MD_COLUMN_WIDTH_MIN of js/markdown-source.js
    var guide = null;
    var hover = null;         // { table, column }
    var drag = null;
    var lastTouch = 0;
    var swallowClick = false;  // the click of a press on a border
    var finePointer = window.matchMedia ? window.matchMedia('(hover: hover) and (pointer: fine)') : null;

    function fromTouch() {
        return Date.now() - lastTouch < 1000 || (finePointer && !finePointer.matches);
    }
    ['touchstart', 'touchend'].forEach(function (type) {
        document.addEventListener(type, function () {
            lastTouch = Date.now();
        }, { capture: true, passive: true });
    });

    /** The table of the note a cell belongs to, when its columns can be resized. */
    function resizableTable(el) {
        var cell = el && el.closest ? el.closest('td, th') : null;
        var table = cell ? cell.closest('table') : null;
        if (!table || table.closest('.note-embed, .pz-table-sticky-head')) return null;
        if (!table.matches('.markdown-preview table[data-start-line], .cm-live-block-table table')) return null;
        var noteEntry = table.closest('.noteentry');
        if (!noteEntry || (typeof isMarkdownEntryReadOnly === 'function' && isMarkdownEntryReadOnly(noteEntry))) return null;
        if (window.getComputedStyle(table).direction === 'rtl') return null;
        // A cell being typed in is written back by the click, not resized
        if (table.querySelector('.cm-live-cell-editing')) return null;
        return { table: table, cell: cell };
    }

    /** The column whose right border the pointer is on, or -1. */
    function findBorder(info, clientX) {
        var cell = info.cell;
        var row = cell.parentElement;
        var index = Array.prototype.indexOf.call(row.children, cell);
        var rect = cell.getBoundingClientRect();
        if (Math.abs(clientX - rect.right) <= EDGE_TOLERANCE) return index;
        if (Math.abs(clientX - rect.left) <= EDGE_TOLERANCE && index > 0) return index - 1;
        return -1;
    }

    function columnCellsOf(table, column) {
        var cells = [];
        Array.prototype.forEach.call(table.rows, function (row) {
            if (row.cells[column]) cells.push(row.cells[column]);
        });
        return cells;
    }

    function getGuide() {
        if (!guide) {
            guide = document.createElement('div');
            guide.className = 'pz-col-resize-guide';
            document.body.appendChild(guide);
        }
        return guide;
    }

    function showGuide(table, column) {
        var cell = table.rows[0] && table.rows[0].cells[column];
        if (!cell) return;
        var tableRect = table.getBoundingClientRect();
        var g = getGuide();
        g.style.left = Math.round(cell.getBoundingClientRect().right - 1) + 'px';
        g.style.top = tableRect.top + 'px';
        g.style.height = tableRect.height + 'px';
        g.style.display = 'block';
    }

    function setHover(next) {
        if (hover && (!next || hover.table !== next.table)) hover.table.classList.remove('pz-col-resize-hover');
        hover = next;
        if (hover) {
            hover.table.classList.add('pz-col-resize-hover');
            showGuide(hover.table, hover.column);
        } else if (guide) {
            guide.style.display = 'none';
        }
    }

    /** Content width (px) of a column, the value a width in the note stands for. */
    function contentWidth(cell) {
        var style = window.getComputedStyle(cell);
        return cell.clientWidth - (parseFloat(style.paddingLeft) || 0) - (parseFloat(style.paddingRight) || 0);
    }

    /**
     * Draws a column at a width, as the parser writes it
     * (_mdTableColumnWidthStyle); a table whose every column has a width
     * takes their sum (_mdTableWidthAttr)
     */
    function applyColumnWidth(table, column, width) {
        columnCellsOf(table, column).forEach(function (cell) {
            cell.style.removeProperty('--markdown-table-cell-min');
            cell.style.width = width + 'px';
            cell.style.minWidth = width + 'px';
            cell.style.overflowWrap = 'anywhere';
        });
        var header = table.rows[0];
        var allSized = header && Array.prototype.every.call(header.cells, function (cell) {
            return !!cell.style.minWidth;
        });
        if (allSized) table.style.width = 'auto';
    }

    var MAX_COLUMN_WIDTH = 2000; // px, MD_COLUMN_WIDTH_MAX of js/markdown-source.js

    /**
     * Width (px) the text of a column asks for: its longest line, without
     * wrapping. Each cell's content is copied into a probe laid out at
     * max-content inside the cell itself, so that the page's rules for what
     * a cell holds (bold header, code, links, images) still apply.
     */
    function naturalColumnWidth(table, column) {
        var widest = 0;
        columnCellsOf(table, column).forEach(function (cell) {
            var probe = document.createElement('div');
            probe.style.cssText = 'position:absolute;left:0;top:0;visibility:hidden;pointer-events:none;'
                + 'width:max-content;max-width:none;min-width:0;margin:0;padding:0;border:0;';
            Array.prototype.forEach.call(cell.childNodes, function (node) {
                probe.appendChild(node.cloneNode(true));
            });
            cell.appendChild(probe);
            widest = Math.max(widest, probe.getBoundingClientRect().width);
            probe.remove();
        });
        return Math.min(MAX_COLUMN_WIDTH, Math.max(MIN_COLUMN_WIDTH, Math.ceil(widest)));
    }

    /** Writes a column's width (null: none) in the note. */
    function writeColumnWidth(table, column, width) {
        var cell = table.rows[0] && table.rows[0].cells[column];
        var api = window.pzMdTable;
        if (!cell || !api) return;
        var target = api.getTarget(cell);
        if (!target) return;
        api.run(target, 'columnWidth', { index: column, width: width });
    }

    document.addEventListener('mousemove', function (e) {
        if (drag) {
            var width = Math.max(MIN_COLUMN_WIDTH, Math.round(drag.startWidth + e.clientX - drag.startX));
            if (width !== drag.width) {
                drag.width = width;
                drag.changed = true;
                applyColumnWidth(drag.table, drag.column, width);
            }
            showGuide(drag.table, drag.column);
            e.preventDefault();
            return;
        }
        // Plain hover only: a button held down belongs to a selection
        if (e.buttons || fromTouch()) {
            if (hover) setHover(null);
            return;
        }
        var info = resizableTable(e.target);
        var column = info ? findBorder(info, e.clientX) : -1;
        if (column === -1) {
            if (hover) setHover(null);
            return;
        }
        if (!hover || hover.table !== info.table || hover.column !== column) {
            setHover({ table: info.table, column: column });
        }
    });

    // Capture phase: runs before the editor places the caret, a cell opens
    // for typing or a selection of cells starts
    document.addEventListener('mousedown', function (e) {
        swallowClick = false;
        if (e.button !== 0 || fromTouch()) return;
        // (worked out again: the second press of a double-click comes with no hover)
        var info = resizableTable(e.target);
        var column = info ? findBorder(info, e.clientX) : -1;
        if (column === -1) return;
        e.preventDefault();
        e.stopPropagation();
        swallowClick = true;
        var cell = info.table.rows[0] && info.table.rows[0].cells[column];
        if (!cell) return;
        setHover({ table: info.table, column: column });
        drag = {
            table: info.table,
            column: column,
            startX: e.clientX,
            startWidth: contentWidth(cell),
            width: null,
            changed: false
        };
        document.documentElement.classList.add('pz-col-resizing');
    }, true);

    document.addEventListener('mouseup', function () {
        if (!drag) return;
        var finished = drag;
        drag = null;
        document.documentElement.classList.remove('pz-col-resizing');
        setHover(null);
        if (finished.changed) writeColumnWidth(finished.table, finished.column, finished.width);
    });

    // The click that ends a press on a border would open the cell for typing
    // (rich text), which turns the resizing off until it is left
    document.addEventListener('click', function (e) {
        if (!swallowClick) return;
        swallowClick = false;
        e.preventDefault();
        e.stopPropagation();
    }, true);

    // Double-click on a border: the column takes the width of its text
    document.addEventListener('dblclick', function (e) {
        if (fromTouch()) return;
        var info = resizableTable(e.target);
        var column = info ? findBorder(info, e.clientX) : -1;
        if (column === -1) return;
        e.preventDefault();
        e.stopPropagation();
        setHover(null);
        writeColumnWidth(info.table, column, naturalColumnWidth(info.table, column));
    }, true);

    // The guide is placed in the viewport: dropped when the note moves
    document.addEventListener('scroll', function () {
        if (hover && !drag) setHover(null);
    }, true);

    /** The width of the text of every column (the table menu's "Fit table to content"). */
    function naturalWidths(table) {
        var header = table && table.rows[0];
        if (!header) return [];
        return Array.prototype.map.call(header.cells, function (cell, column) {
            return naturalColumnWidth(table, column);
        });
    }

    window.pzTableColumns = {
        readLineAlignment: readLineAlignment,
        naturalWidths: naturalWidths
    };
})();
