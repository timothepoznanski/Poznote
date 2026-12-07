(function() {
    'use strict';

    // Use global translation function from globals.js
    const tr = window.t || function(key, vars, fallback) {
        return fallback || key;
    };

    /**
     * Asks the user to confirm deleting a whole table, through the app's styled
     * modal (falls back to the native dialog if modal-alerts.js is missing)
     * @returns {Promise<boolean>}
     */
    function confirmDeleteTable() {
        const message = tr('table.context_menu.confirm.delete_table', 'Do you really want to delete this table?');

        if (window.modalAlert && typeof window.modalAlert.confirm === 'function') {
            return window.modalAlert.confirm(
                message,
                tr('table.context_menu.delete_table', 'Delete table'),
                {
                    alertType: 'warning',
                    confirmText: tr('common.delete', {}, 'Delete'),
                    confirmButtonClass: 'danger'
                }
            );
        }

        return Promise.resolve(confirm(message));
    }

    /**
     * Builds the "Align column" / "Align row" / "Align cell" line: one button per alignment,
     * each click handed to onPick(scope, align)
     */
    function createAlignRow(scope, onPick) {
        const row = document.createElement('div');
        row.className = 'table-context-menu-align-row';
        row.dataset.scope = scope;

        const label = document.createElement('span');
        label.className = 'table-context-menu-align-label';
        label.textContent = {
            column: tr('table.context_menu.align_column', 'Align column'),
            row: tr('table.context_menu.align_row', 'Align row'),
            cell: tr('table.context_menu.align_cell', 'Align cell')
        }[scope];
        row.appendChild(label);

        const buttons = document.createElement('div');
        buttons.className = 'table-context-menu-align-buttons';
        [
            { align: 'left', icon: 'lucide-align-left', title: tr('table.context_menu.align_left', 'Left') },
            { align: 'center', icon: 'lucide-align-center', title: tr('table.context_menu.align_center', 'Center') },
            { align: 'right', icon: 'lucide-align-right', title: tr('table.context_menu.align_right', 'Right') }
        ].forEach(option => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'table-context-menu-align-btn';
            button.dataset.align = option.align;
            button.title = option.title;
            button.setAttribute('aria-label', option.title);
            button.innerHTML = `<i class="lucide ${option.icon}"></i>`;
            button.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                onPick(scope, option.align);
            });
            buttons.appendChild(button);
        });
        row.appendChild(buttons);
        return row;
    }

    /**
     * A menu entry that opens a submenu beside it, on hover and on click
     * (touch screens). Returns the entry and the submenu to fill.
     */
    function createSubmenuItem(icon, label) {
        const item = document.createElement('div');
        item.className = 'table-context-menu-item table-context-menu-parent';
        item.innerHTML = `<span style="width:20px;text-align:center">${icon}</span><span>${label}</span><span class="table-context-menu-chevron">›</span>`;

        const submenu = document.createElement('div');
        submenu.className = 'table-context-menu-submenu';
        item.appendChild(submenu);

        const open = () => {
            // A submenu of a submenu keeps going the way its parent went, so
            // it does not come back over the menu
            const parentFlipped = !!item.parentElement.closest('.table-context-menu-parent.flip');
            item.classList.toggle('flip', parentFlipped);
            submenu.style.top = '';
            item.classList.add('open');
            let rect = submenu.getBoundingClientRect();
            if (parentFlipped ? rect.left < 0 : rect.right > window.innerWidth) {
                item.classList.toggle('flip', !parentFlipped);
                rect = submenu.getBoundingClientRect();
            }
            if (rect.bottom > window.innerHeight) {
                submenu.style.top = (submenu.offsetTop - (rect.bottom - window.innerHeight) - 10) + 'px';
            }
        };
        item.addEventListener('mouseenter', open);
        item.addEventListener('mouseleave', () => item.classList.remove('open'));
        item.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            open();
        });
        return { item, submenu };
    }

    /**
     * Builds the "Formulas" entry: a Column and a Row submenu holding the
     * same formulas, computed over the column or the row of the cell that
     * was right-clicked and written in that cell (js/table-formulas.js).
     * Each entry shows the mark its cell gets in the note (css/table-picker.css).
     * onPick receives the formula, null to remove it.
     */
    function createFormulaItem(onPick) {
        const formulas = createSubmenuItem('Σ', tr('table.context_menu.formulas', 'Formulas'));
        formulas.item.dataset.item = 'formulas';

        const addEntry = (parent, formula, icon, label) => {
            const el = document.createElement('div');
            el.className = 'table-context-menu-item';
            if (formula) {
                el.dataset.formula = formula;
                el.innerHTML = `<span class="table-context-menu-formula-mark">${icon}</span><span>${label}</span>`;
            } else {
                el.dataset.item = 'removeFormula';
                el.textContent = label;
            }
            el.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                formulas.item.querySelectorAll('.open').forEach(opened => opened.classList.remove('open'));
                formulas.item.classList.remove('open');
                onPick(formula);
            });
            parent.appendChild(el);
        };

        const kinds = [
            { kind: 'sum', icon: 'Σ', label: tr('table.context_menu.formula_sum', 'Sum') },
            { kind: 'avg', icon: 'x̄', label: tr('table.context_menu.formula_avg', 'Average') },
            { kind: 'min', icon: 'min', label: tr('table.context_menu.formula_min', 'Minimum') },
            { kind: 'max', icon: 'max', label: tr('table.context_menu.formula_max', 'Maximum') },
            { kind: 'count', icon: '#', label: tr('table.context_menu.formula_count', 'Count') },
            { kind: 'prod', icon: '×', label: tr('table.context_menu.formula_product', 'Product') }
        ];
        [
            { axis: 'col', icon: '↕', label: tr('table.context_menu.formula_column', 'Column') },
            { axis: 'row', icon: '↔', label: tr('table.context_menu.formula_row', 'Row') }
        ].forEach(axis => {
            const group = createSubmenuItem(axis.icon, axis.label);
            kinds.forEach(entry => addEntry(group.submenu, entry.kind + '-' + axis.axis, entry.icon, entry.label));
            formulas.submenu.appendChild(group.item);
        });

        const separator = document.createElement('div');
        separator.className = 'table-context-menu-separator';
        separator.dataset.item = 'removeFormula';
        formulas.submenu.appendChild(separator);
        addEntry(formulas.submenu, null, '', tr('table.context_menu.formula_remove', 'Remove the formula'));

        return formulas.item;
    }

    /**
     * Shows the Formulas entry on body cells only, with the cell's current
     * formula highlighted and "Remove the formula" when it has one
     */
    function refreshFormulaItem(menu, formula, available) {
        const item = menu.querySelector('[data-item="formulas"]');
        if (!item) return;
        item.classList.remove('open');
        item.querySelectorAll('.open').forEach(opened => opened.classList.remove('open'));
        item.style.display = available && window.pzTableFormulas ? '' : 'none';
        item.querySelectorAll('[data-formula]').forEach(el => {
            el.classList.toggle('active', el.dataset.formula === formula);
        });
        item.querySelectorAll('[data-item="removeFormula"]').forEach(el => {
            el.style.display = formula ? '' : 'none';
        });
    }

    // ─── Several rows or columns selected ────────────────────────────────────

    /**
     * The rows and columns that several selected cells cover, when the menu
     * is opened on one of them: the highlighted cells (a drag from one cell
     * to another in the rich text view), or the cells a text selection runs
     * across.
     * Indexes as drawn (row 0: the first row, a header included).
     * Null when the menu is about the clicked cell's row and column only.
     */
    function getCellSpan(table, cell) {
        if (!table || !cell) return null;
        const rows = getTableRows(table);
        const ownCells = Array.from(table.querySelectorAll('td, th')).filter(c => c.closest('table') === table);
        const place = c => {
            const row = c.parentElement;
            return [rows.indexOf(row), Array.from(row.children).indexOf(c)];
        };
        let cells = ownCells.filter(c => c.classList.contains('pz-cell-selected'));
        if (!cells.length) {
            const sel = window.getSelection();
            if (sel && !sel.isCollapsed && sel.rangeCount) {
                const range = sel.getRangeAt(0);
                const cellOf = node => {
                    const el = node && (node.nodeType === 1 ? node : node.parentElement);
                    const found = el && el.closest ? el.closest('td, th') : null;
                    return found && ownCells.indexOf(found) >= 0 ? found : null;
                };
                const first = cellOf(range.startContainer);
                let last = cellOf(range.endContainer);
                // A selection that ends at the very start of a cell (a triple
                // click) does not take that cell in
                if (first && last && last !== first) {
                    const lead = document.createRange();
                    lead.setStart(last, 0);
                    lead.setEnd(range.endContainer, range.endOffset);
                    if (lead.toString() === '') last = ownCells[ownCells.indexOf(last) - 1] || first;
                }
                if (first && last) cells = [first, last];
            }
        }
        if (cells.length < 2) return null;
        const points = cells.map(place).filter(p => p[0] >= 0 && p[1] >= 0);
        if (points.length < 2) return null;
        const span = {
            rowStart: Math.min(...points.map(p => p[0])),
            rowEnd: Math.max(...points.map(p => p[0])),
            colStart: Math.min(...points.map(p => p[1])),
            colEnd: Math.max(...points.map(p => p[1]))
        };
        const [rowIndex, cellIndex] = place(cell);
        if (rowIndex < span.rowStart || rowIndex > span.rowEnd || cellIndex < span.colStart || cellIndex > span.colEnd) return null;
        if (span.rowStart === span.rowEnd && span.colStart === span.colEnd) return null;
        return span;
    }

    // "Delete row" / "Delete rows", "Delete column" / "Delete columns"
    function setDeleteLabels(menu, rowCount, columnCount) {
        const label = (action, text) => {
            const el = menu.querySelector(`[data-action="${action}"] .table-context-menu-label`);
            if (el) el.textContent = text;
        };
        label('deleteRow', rowCount > 1
            ? tr('table.context_menu.delete_rows', 'Delete rows')
            : tr('table.context_menu.delete_row', 'Delete row'));
        label('deleteCol', columnCount > 1
            ? tr('table.context_menu.delete_columns', 'Delete columns')
            : tr('table.context_menu.delete_column', 'Delete column'));
    }

    // The rows of a table, header (thead) included, not those of a table
    // nested in one of its cells
    function getTableRows(table) {
        return Array.from(table.querySelectorAll('tr')).filter(row => row.closest('table') === table);
    }

    /**
     * Initializes event listeners for the Markdown table menus
     */
    function initTableContextMenu() {
        // Close the context menu by clicking elsewhere
        document.addEventListener('click', (e) => {
            if ((mdContextMenu && mdContextMenu.style.display !== 'none' && !mdContextMenu.contains(e.target)) ||
                (mdFormulaMenu && mdFormulaMenu.style.display !== 'none' && !mdFormulaMenu.contains(e.target))) {
                hideMdTableContextMenu();
            }
        });

        // Close the context menu with Escape
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                if ((mdContextMenu && mdContextMenu.style.display !== 'none') ||
                    (mdFormulaMenu && mdFormulaMenu.style.display !== 'none')) {
                    hideMdTableContextMenu();
                }
            }
        });
    }

    // ─── Markdown table context menu ─────────────────────────────────────────
    // A Markdown table is changed through its source, by line. The menu, the
    // table bar and the row/column buttons (js/table-toolbar.js) all
    // hand over a target:
    //   noteEntry
    //   startLine    first line of the table in the note, counted from 0
    //   exact        startLine is the editor's own count; the preview's
    //                data-start-line may come before the real line (below)
    //   rowIndex, cellIndex, rowCount, columnCount
    //                as the table is drawn: row 0 is the header
    //   align        the column's current alignment
    //   formula, cellText
    //                the cell's formula and the value it shows (cellText is
    //                undefined when unknown: the source of a table)
    //   editor       the CodeMirror host when the table lives in the editor
    //                (drawn in rich text or the live preview, or shown as
    //                source), null for the preview's tables

    let mdContextMenu = null;
    let mdActiveTarget = null;
    let mdCopyText = '';
    let mdContextMenuIsHeader = null; // track whether the cached menu was built for a header row

    function getMdCodeMirrorApi() {
        return window.PoznoteMarkdownCodeMirror || null;
    }

    function isMdNoteReadOnly(noteEntry) {
        return typeof isMarkdownEntryReadOnly === 'function' && isMarkdownEntryReadOnly(noteEntry);
    }

    /**
     * The target for a cell of a drawn Markdown table: the preview's (classic
     * and split views) or the editor's (rich text, live preview). Null when
     * the table cannot be changed from here (read-only note, not a table of
     * the note).
     */
    function getMdTableTarget(cell) {
        const table = cell && cell.closest ? cell.closest('table') : null;
        const noteEntry = table ? table.closest('.noteentry') : null;
        if (!noteEntry || isMdNoteReadOnly(noteEntry)) return null;
        // A table of an embedded note (js/note-embed.js) is not the note's
        if (table.closest('.note-embed')) return null;

        const row = cell.parentElement;
        const rows = Array.from(table.querySelectorAll('tr'));
        const target = {
            noteEntry: noteEntry,
            rowIndex: rows.indexOf(row),
            cellIndex: Array.from(row.children).indexOf(cell),
            rowCount: rows.length,
            columnCount: rows[0] ? rows[0].children.length : 0,
            align: window.pzTableColumns ? window.pzTableColumns.readLineAlignment(table, cell, 'column') : null,
            formula: cell.getAttribute('data-md-formula'),
            cellText: cell.textContent.trim(),
            // Column widths set on the table (<!-- col-widths -->), offered to reset
            hasColumnWidths: table.hasAttribute('data-col-widths'),
            // The drawn table, measured by "Fit table to content"
            table: table,
            editor: null
        };

        const editor = table.closest('.markdown-editor');
        if (editor) {
            const api = getMdCodeMirrorApi();
            const located = api && typeof api.getTableCellTarget === 'function' ? api.getTableCellTarget(editor, cell) : null;
            return located ? Object.assign(target, getMdLocatedFields(located), { editor: editor }) : null;
        }

        if (!table.matches('.markdown-preview table[data-start-line]')) return null;
        const startLine = parseInt(table.getAttribute('data-start-line'), 10);
        if (isNaN(startLine)) return null;
        target.startLine = startLine;
        target.exact = false;
        return target;
    }

    /**
     * The target for a table shown as source in the editor, located there
     * (PoznoteMarkdownCodeMirror.getTableAtSelection / getTableAtPoint)
     */
    function getMdSourceTableTarget(editor, located) {
        const noteEntry = editor && editor.closest ? editor.closest('.noteentry') : null;
        if (!located || !noteEntry || isMdNoteReadOnly(noteEntry)) return null;
        return Object.assign({
            noteEntry: noteEntry,
            formula: null,
            cellText: undefined,
            editor: editor
        }, getMdLocatedFields(located));
    }

    function getMdLocatedFields(located) {
        return {
            startLine: located.startLine,
            exact: true,
            rowIndex: located.rowIndex,
            cellIndex: located.cellIndex,
            rowCount: located.rowCount,
            columnCount: located.columnCount,
            align: located.align
        };
    }

    // What is selected in the table, offered as Copy at the top of the menu
    // (the browser's own menu, which had it, is now Shift + right click)
    function getMdSelectedText(table) {
        const sel = window.getSelection();
        if (!sel || sel.isCollapsed || !sel.rangeCount || !table || !sel.getRangeAt(0).intersectsNode(table)) return '';
        return sel.toString();
    }

    function copyMdText(text) {
        const fallback = () => {
            const area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            try {
                document.execCommand('copy');
            } catch (e) {
                // Nothing more to try
            }
            area.remove();
        };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).catch(fallback);
        } else {
            fallback();
        }
    }

    function createMdTableContextMenu(isHeader) {
        // Rebuild if the header status changed (menu items differ)
        if (mdContextMenu && mdContextMenuIsHeader !== isHeader) {
            if (mdContextMenu.parentNode) mdContextMenu.parentNode.removeChild(mdContextMenu);
            mdContextMenu = null;
        }
        if (mdContextMenu) return mdContextMenu;

        mdContextMenuIsHeader = isHeader;
        mdContextMenu = document.createElement('div');
        mdContextMenu.className = 'table-context-menu md-table-context-menu';
        // (a click in the menu must not take away the selection Copy is for)
        mdContextMenu.addEventListener('mousedown', (e) => e.preventDefault());

        var menuItems = [];
        menuItems.push({ label: tr('table.context_menu.copy', 'Copy'), action: 'copy', icon: '<i class="lucide lucide-copy"></i>', item: 'copy' });
        menuItems.push({ separator: true, item: 'copy' });
        if (!isHeader) {
            menuItems.push({ label: tr('table.context_menu.insert_row_above', 'Insert row above'), action: 'insertRowAbove', icon: '↑' });
        }
        menuItems.push({ label: tr('table.context_menu.insert_row_below', 'Insert row below'), action: 'insertRowBelow', icon: '↓' });
        menuItems.push({ separator: true });
        menuItems.push({ label: tr('table.context_menu.insert_column_left', 'Insert column left'), action: 'insertColLeft', icon: '←' });
        menuItems.push({ label: tr('table.context_menu.insert_column_right', 'Insert column right'), action: 'insertColRight', icon: '→' });
        menuItems.push({ label: tr('table.context_menu.fit_to_content', 'Fit table to content'), action: 'fitTable', icon: '<i class="lucide lucide-chevrons-right-left"></i>', item: 'fitTable' });
        menuItems.push({ label: tr('table.context_menu.reset_column_widths', 'Reset column widths'), action: 'resetColumnWidths', icon: '↔', item: 'resetColumnWidths' });
        menuItems.push({ separator: true });
        // Markdown only knows column alignment (the separator row), not rows
        menuItems.push({ align: true });
        if (!isHeader) {
            menuItems.push({ formulas: true });
        }
        menuItems.push({ separator: true });
        if (!isHeader) {
            menuItems.push({ label: tr('table.context_menu.delete_row', 'Delete row'), action: 'deleteRow', icon: '🗑️', danger: true });
        }
        menuItems.push({ label: tr('table.context_menu.delete_column', 'Delete column'), action: 'deleteCol', icon: '🗑️', danger: true });
        menuItems.push({ separator: true });
        menuItems.push({ label: tr('table.context_menu.delete_table', 'Delete table'), action: 'deleteTable', icon: '🗑️', danger: true });

        menuItems.forEach(item => {
            if (item.align) {
                mdContextMenu.appendChild(createAlignRow('column', (scope, align) => runMdTableAction('align', align)));
            } else if (item.formulas) {
                mdContextMenu.appendChild(createFormulaItem(formula => runMdTableAction('formula', formula)));
            } else if (item.separator) {
                const sep = document.createElement('div');
                sep.className = 'table-context-menu-separator';
                if (item.item) sep.dataset.item = item.item;
                mdContextMenu.appendChild(sep);
            } else {
                const el = document.createElement('div');
                el.className = 'table-context-menu-item' + (item.danger ? ' danger' : '');
                if (item.item) el.dataset.item = item.item;
                el.dataset.action = item.action;
                el.innerHTML = `<span style="width:20px;text-align:center">${item.icon}</span><span class="table-context-menu-label">${item.label}</span>`;
                el.addEventListener('click', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    runMdTableAction(item.action);
                });
                mdContextMenu.appendChild(el);
            }
        });

        document.body.appendChild(mdContextMenu);
        return mdContextMenu;
    }

    /**
     * Opens the menu for a target (see above) at x, y; copyText, when given,
     * is offered as Copy
     */
    function showMdTableContextMenu(x, y, target, copyText) {
        mdActiveTarget = target;
        mdCopyText = copyText || '';

        const isHeader = target.rowIndex === 0;
        const menu = createMdTableContextMenu(isHeader);
        const span = target.span;
        // (the header row is never deleted with the others)
        setDeleteLabels(menu, span ? span.rowEnd - Math.max(1, span.rowStart) + 1 : 1,
            span ? span.colEnd - span.colStart + 1 : 1);
        menu.querySelectorAll('.table-context-menu-align-btn').forEach(button => {
            button.classList.toggle('active', button.dataset.align === target.align);
        });
        refreshFormulaItem(menu, target.formula || null, !isHeader && target.cellText !== undefined);
        menu.querySelectorAll('[data-item="copy"]').forEach(el => {
            el.style.display = mdCopyText ? '' : 'none';
        });
        // (measured on the drawn table: not for a table shown as source)
        menu.querySelectorAll('[data-item="fitTable"]').forEach(el => {
            el.style.display = target.table && window.pzTableColumns && window.pzTableColumns.naturalWidths ? '' : 'none';
        });
        menu.querySelectorAll('[data-item="resetColumnWidths"]').forEach(el => {
            el.style.display = target.hasColumnWidths ? '' : 'none';
        });
        menu.style.display = 'block';

        let left = x, top = y;
        const rect = menu.getBoundingClientRect();
        if (left + rect.width > window.innerWidth) left = window.innerWidth - rect.width - 10;
        if (top + rect.height > window.innerHeight) top = window.innerHeight - rect.height - 10;
        menu.style.left = Math.max(10, left) + 'px';
        menu.style.top = Math.max(10, top) + 'px';
    }

    /**
     * Right click on a cell of a drawn Markdown table (preview, rich text,
     * live preview): opens the menu, true when it did
     */
    function showMdTableContextMenuForCell(x, y, cell) {
        const target = getMdTableTarget(cell);
        if (!target) return false;
        const copyText = getMdSelectedText(cell.closest('table'));
        target.span = getCellSpan(cell.closest('table'), cell);

        if (target.editor) {
            // The cell being typed in is written back first; it then shows
            // its value again, or is drawn anew if its text changed
            const api = getMdCodeMirrorApi();
            if (api && typeof api.finishTableEdit === 'function') api.finishTableEdit(target.editor);
            if (cell.isConnected) {
                target.cellText = cell.textContent.trim();
                target.formula = cell.getAttribute('data-md-formula');
            } else {
                target.cellText = undefined;
                target.formula = null;
            }
            // (the editor keeps the focus, so that Ctrl+Z takes back what the menu does)
            if (api && typeof api.focus === 'function') api.focus(target.editor);
        }

        showMdTableContextMenu(x, y, target, copyText);
        return true;
    }

    function hideMdTableContextMenu() {
        if (mdContextMenu) mdContextMenu.style.display = 'none';
        if (mdFormulaMenu) mdFormulaMenu.style.display = 'none';
        mdActiveTarget = null;
        mdCopyText = '';
    }

    // The formulas alone (Column, Row, Remove), for the Σ button of the table
    // bar: the rest of the menu is on the bar already
    let mdFormulaMenu = null;

    function showMdFormulaMenu(x, y, target) {
        if (!mdFormulaMenu) {
            mdFormulaMenu = document.createElement('div');
            mdFormulaMenu.className = 'table-context-menu md-table-context-menu md-table-formula-menu';
            mdFormulaMenu.addEventListener('mousedown', (e) => e.preventDefault());
            const item = createFormulaItem(formula => runMdTableAction('formula', formula));
            Array.from(item.querySelector('.table-context-menu-submenu').children).forEach(child => mdFormulaMenu.appendChild(child));
            document.body.appendChild(mdFormulaMenu);
        }
        mdActiveTarget = target;
        mdCopyText = '';
        if (mdContextMenu) mdContextMenu.style.display = 'none';
        mdFormulaMenu.querySelectorAll('.open').forEach(opened => opened.classList.remove('open'));
        mdFormulaMenu.querySelectorAll('[data-formula]').forEach(el => {
            el.classList.toggle('active', el.dataset.formula === target.formula);
        });
        mdFormulaMenu.querySelectorAll('[data-item="removeFormula"]').forEach(el => {
            el.style.display = target.formula ? '' : 'none';
        });
        mdFormulaMenu.style.display = 'block';
        const rect = mdFormulaMenu.getBoundingClientRect();
        mdFormulaMenu.style.left = Math.max(10, Math.min(x, window.innerWidth - rect.width - 10)) + 'px';
        mdFormulaMenu.style.top = Math.max(10, Math.min(y, window.innerHeight - rect.height - 10)) + 'px';
    }

    function addMdScrollSnapshot(snapshots, target) {
        if (!target || snapshots.some(snapshot => snapshot.target === target)) {
            return;
        }

        snapshots.push({
            target: target,
            top: target.scrollTop || 0,
            left: target.scrollLeft || 0,
            overflowAnchor: target.style ? target.style.overflowAnchor : null
        });
    }

    function isMdScrollableElement(element) {
        return !!(element &&
            (element.scrollHeight > element.clientHeight || element.scrollWidth > element.clientWidth));
    }

    function captureMdTableScrollState(previewDiv, editorScrollTarget) {
        const snapshots = [];
        const rightCol = document.getElementById('right_col');
        const scrollingElement = document.scrollingElement || document.documentElement;

        addMdScrollSnapshot(snapshots, previewDiv);
        addMdScrollSnapshot(snapshots, editorScrollTarget);
        addMdScrollSnapshot(snapshots, rightCol);

        let parent = previewDiv ? previewDiv.parentElement : null;
        while (parent && parent !== document.body && parent !== document.documentElement) {
            if (isMdScrollableElement(parent)) {
                addMdScrollSnapshot(snapshots, parent);
            }
            parent = parent.parentElement;
        }

        addMdScrollSnapshot(snapshots, scrollingElement);

        return {
            snapshots: snapshots,
            windowX: window.pageXOffset || scrollingElement.scrollLeft || 0,
            windowY: window.pageYOffset || scrollingElement.scrollTop || 0
        };
    }

    function setMdTableScrollAnchoring(scrollState, disabled) {
        scrollState.snapshots.forEach(snapshot => {
            if (!snapshot.target.style) return;
            snapshot.target.style.overflowAnchor = disabled ? 'none' : (snapshot.overflowAnchor || '');
        });
    }

    function restoreMdTableScrollState(scrollState) {
        scrollState.snapshots.forEach(snapshot => {
            snapshot.target.scrollTop = snapshot.top;
            snapshot.target.scrollLeft = snapshot.left;
        });

        if (typeof window.scrollTo === 'function') {
            window.scrollTo(scrollState.windowX, scrollState.windowY);
        }
    }

    function restoreMdTableScrollStateAfterLayout(scrollState) {
        restoreMdTableScrollState(scrollState);

        requestAnimationFrame(() => {
            restoreMdTableScrollState(scrollState);
            requestAnimationFrame(() => {
                restoreMdTableScrollState(scrollState);
                setTimeout(() => {
                    restoreMdTableScrollState(scrollState);
                    setMdTableScrollAnchoring(scrollState, false);
                }, 100);
            });
        });
    }

    function markMdTableActionAsModified(noteId) {
        if (typeof noteid !== 'undefined') {
            noteid = noteId;
        }
        window.noteid = noteId;

        if (typeof window.markNoteAsModified === 'function') {
            window.markNoteAsModified();
        }
    }

    /**
     * Runs a menu action, asking for confirmation first when the whole table goes
     */
    // ─── Ctrl+Z / Ctrl+Y after a change made from the preview ───────────────
    // A table of the preview (classic or split view) is changed through the
    // note's editor, hidden or not, whose history keeps the change; but the
    // focus is nowhere in the editor, so the keys never reached it. They are
    // handed to it while the editor still reads as the last such change left
    // it (anything typed in the editor since owns the keys again).
    let previewTableHistory = null; // { noteEntry, editor, noteId, undo, redo, expected }

    function rememberPreviewTableChange(noteEntry, editor, noteId) {
        const api = getMdCodeMirrorApi();
        if (!editor || !api || typeof api.undo !== 'function' || typeof api.getValue !== 'function') return;
        const history = previewTableHistory && previewTableHistory.editor === editor
            ? previewTableHistory
            : { noteEntry: noteEntry, editor: editor, noteId: noteId, undo: 0, redo: 0, expected: '' };
        history.undo++;
        history.redo = 0;
        history.expected = api.getValue(editor);
        previewTableHistory = history;
    }

    function handlePreviewTableUndoKeydown(e) {
        const history = previewTableHistory;
        if (!history || e.defaultPrevented || !(e.ctrlKey || e.metaKey) || e.altKey) return;
        const key = typeof window.poznoteShortcutKey === 'function' ? window.poznoteShortcutKey(e) : String(e.key || '').toLowerCase();
        if (key !== 'z' && key !== 'y') return;
        const isRedo = key === 'y' || e.shiftKey;
        // A field or an editor that has the focus keeps its own keys
        const t = e.target;
        if (t && t.closest && t.closest('input, textarea, select, [contenteditable="true"], .cm-editor')) return;
        const api = getMdCodeMirrorApi();
        if (!history.noteEntry.isConnected || !history.editor.isConnected || !api) {
            previewTableHistory = null;
            return;
        }
        if ((isRedo ? history.redo : history.undo) < 1) return;
        if (api.getValue(history.editor) !== history.expected) {
            previewTableHistory = null;
            return;
        }
        if (isMdNoteReadOnly(history.noteEntry)) return;
        // The editor of the classic preview is set read-only, which the
        // history commands refuse: it is opened the time of the step
        const wasReadOnly = history.editor.classList.contains('markdown-editor-readonly') && typeof api.setReadOnly === 'function';
        if (wasReadOnly) api.setReadOnly(history.editor, false);
        let done = false;
        try {
            done = isRedo ? api.redo(history.editor) : api.undo(history.editor);
        } finally {
            if (wasReadOnly) api.setReadOnly(history.editor, true);
        }
        if (!done) return;
        e.preventDefault();
        e.stopPropagation();
        if (isRedo) {
            history.redo--;
            history.undo++;
        } else {
            history.undo--;
            history.redo++;
        }
        const content = api.getValue(history.editor);
        history.expected = content;
        history.noteEntry.setAttribute('data-markdown-content', content);
        const previewDiv = history.noteEntry.querySelector('.markdown-preview');
        if (previewDiv && typeof window.renderMarkdownPreview === 'function') {
            window.renderMarkdownPreview(previewDiv, content, history.noteId, { postProcess: false });
            if (typeof window.setupPreviewInteractivity === 'function') window.setupPreviewInteractivity(history.noteId);
        }
        markMdTableActionAsModified(history.noteId);
    }

    document.addEventListener('keydown', handlePreviewTableUndoKeydown);

    function runMdTableAction(action, value) {
        const target = mdActiveTarget;
        const copyText = mdCopyText;
        hideMdTableContextMenu();
        if (!target) return;
        if (action === 'copy') {
            if (copyText) copyMdText(copyText);
            return;
        }
        // Every column takes the width of its text, measured on the drawn table
        if (action === 'fitTable') {
            if (!target.table || !window.pzTableColumns || !window.pzTableColumns.naturalWidths) return;
            runMdTableActionOn(target, 'columnWidths', window.pzTableColumns.naturalWidths(target.table));
            return;
        }
        runMdTableActionOn(target, action, value);
    }

    /**
     * Runs an action on a target (menu, table bar, row/column buttons).
     * Returns a promise of what executeMdTableAction returned, null when
     * nothing changed.
     */
    function runMdTableActionOn(target, action, value) {
        if (action !== 'deleteTable') {
            return Promise.resolve(executeMdTableAction(target, action, value));
        }
        return confirmDeleteTable().then((confirmed) => confirmed ? executeMdTableAction(target, 'deleteTable') : null);
    }

    /**
     * Changes the table of a target in the note's source, draws the note
     * again and goes back to the cell the action leaves the user in.
     * Returns { startLine, focus: { rowIndex, cellIndex } | null }, or null
     * when nothing changed.
     */
    function executeMdTableAction(target, action, value) {
        if (!target || !target.noteEntry) return null;
        const noteEntry = target.noteEntry;

        const startLine = target.startLine;
        if (typeof startLine !== 'number' || isNaN(startLine)) return null;

        const api = getMdCodeMirrorApi();
        const noteId = noteEntry.getAttribute('data-note-id') ||
            (noteEntry.id || '').replace('entry', '');
        // A table of the editor: its text as it is now, a cell just typed in included
        if (target.editor && api && typeof api.getValue === 'function') {
            noteEntry.setAttribute('data-markdown-content', api.getValue(target.editor));
        }
        const rawContent = noteEntry.getAttribute('data-markdown-content') || '';
        const lines = rawContent.split('\n');

        // data-start-line is computed from the pre-processed text (where Excalidraw blocks
        // are collapsed to a single placeholder line), so it may be smaller than the real
        // line index in rawContent when Excalidraw blocks appear before the table.
        // Find the actual table start by searching forward from startLine for the first
        // line that belongs to a markdown table with the same column count as the rendered table.
        const expectedCols = target.exact ? 0 : (target.columnCount || 0);

        let tableStart = -1;
        for (let li = startLine; li < lines.length; li++) {
            if (isMarkdownTableLine(lines[li])) {
                const cols = expectedCols > 0 ? getMarkdownTableCells(lines[li]).length : 0;
                if (expectedCols === 0 || cols === expectedCols) {
                    // Walk back to the actual start of this table block
                    let blockStart = li;
                    while (blockStart > 0 && isMarkdownTableLine(lines[blockStart - 1])) {
                        blockStart--;
                    }
                    tableStart = blockStart;
                    break;
                }
            }
            if (target.exact) break;
        }
        if (tableStart < 0) return null;

        let tableEnd = tableStart;
        while (tableEnd + 1 < lines.length && isMarkdownTableLine(lines[tableEnd + 1])) {
            tableEnd++;
        }

        const tableLines = lines.slice(tableStart, tableEnd + 1);

        // The column widths, a comment on the line above the table
        // (<!-- col-widths: 120,auto -->, js/markdown-source.js): they follow
        // the columns inserted and deleted
        const widthsIndex = tableStart - 1;
        const hadWidthsLine = widthsIndex >= 0 && typeof window.parseMarkdownColumnWidthsLine === 'function' &&
            window.parseMarkdownColumnWidthsLine(lines[widthsIndex]) !== null;
        let widths = hadWidthsLine ? window.parseMarkdownColumnWidthsLine(lines[widthsIndex]) : [];
        const widthsBefore = widths.join(',');

        // Separate header, separator, and data rows (by line index within tableLines)
        const separatorIdx = tableLines.findIndex(l => isMarkdownTableSeparatorLine(l));
        if (separatorIdx < 0) return null;

        const rowIndex = target.rowIndex;
        const cellIndex = target.cellIndex;
        const numCols = getMarkdownTableCells(tableLines[0]).length;
        const allDataRows = tableLines.length - separatorIdx - 1;
        // The cell the user is left in, as drawn after the change
        let focus = { rowIndex: rowIndex, cellIndex: cellIndex };

        function makeEmptyRow(cols) {
            return '| ' + Array(cols).fill('   ').join(' | ') + ' |';
        }

        function makeEmptySeparatorCell(colIndex) {
            // Preserve alignment from separator
            const sep = tableLines[separatorIdx];
            const cells = getMarkdownTableCells(sep);
            if (colIndex < cells.length) {
                const c = cells[colIndex].trim();
                const left = c.startsWith(':');
                const right = c.endsWith(':');
                if (left && right) return ':---:';
                if (right) return '---:';
                if (left) return ':---';
            }
            return '---';
        }

        // rowIndex in the <table> counts all tr including header; map to tableLines index
        // header row → tableLines[0], body rows start after separator
        // In the rendered table: row 0 = header, row 1+ = body rows
        // In tableLines: index 0 = header, index separatorIdx = separator, index separatorIdx+1.. = body rows
        const tableLineIndex = rowIndex === 0
            ? 0
            : separatorIdx + rowIndex; // body row: rowIndex 1 → tableLines[separatorIdx+1]

        switch (action) {
            case 'insertRowAbove': {
                if (rowIndex === 0) return null; // can't insert above the header row
                const newRow = makeEmptyRow(numCols);
                lines.splice(tableStart + tableLineIndex, 0, newRow);
                break;
            }
            case 'insertRowBelow': {
                const newRow = makeEmptyRow(numCols);
                // Clicking header → insert first data row after separator
                const insertAt = rowIndex === 0 ? tableStart + separatorIdx + 1 : tableStart + tableLineIndex + 1;
                lines.splice(insertAt, 0, newRow);
                focus.rowIndex = rowIndex + 1;
                break;
            }
            case 'insertColLeft':
            case 'insertColRight': {
                const after = action === 'insertColRight';
                const insertColIdx = after ? cellIndex + 1 : cellIndex;
                for (let li = tableStart; li <= tableEnd; li++) {
                    const isSep = isMarkdownTableSeparatorLine(lines[li]);
                    const cells = getMarkdownTableCells(lines[li]);
                    const newCell = isSep ? makeEmptySeparatorCell(cellIndex) : '   ';
                    cells.splice(insertColIdx, 0, newCell);
                    lines[li] = '| ' + cells.join(' | ') + ' |';
                }
                if (insertColIdx < widths.length) widths.splice(insertColIdx, 0, null);
                focus.cellIndex = insertColIdx;
                break;
            }
            case 'deleteRow': {
                if (rowIndex === 0) return null; // don't delete header
                // The rows of a selection (getCellSpan), the header left out
                const span = target.span;
                const first = span ? Math.max(1, span.rowStart) : rowIndex;
                const count = span ? Math.max(1, span.rowEnd - first + 1) : 1;
                if (count >= allDataRows) {
                    alert(tr('table.context_menu.errors.cannot_delete_last_row', 'Cannot delete the last row of the table.'));
                    return null;
                }
                lines.splice(tableStart + separatorIdx + first, count);
                focus.rowIndex = Math.min(first, allDataRows - count);
                break;
            }
            case 'deleteCol': {
                const span = target.span;
                const first = span ? span.colStart : cellIndex;
                const count = span ? span.colEnd - span.colStart + 1 : 1;
                if (count >= numCols) {
                    alert(tr('table.context_menu.errors.cannot_delete_last_column', 'Cannot delete the last column of the table.'));
                    return null;
                }
                for (let li = tableStart; li <= tableEnd; li++) {
                    const cells = getMarkdownTableCells(lines[li]);
                    cells.splice(first, count);
                    lines[li] = '| ' + cells.join(' | ') + ' |';
                }
                widths.splice(first, count);
                focus.cellIndex = Math.min(first, numCols - count - 1);
                break;
            }
            case 'align': {
                // The separator row carries the alignment: :--- / :---: / ---:
                const sepLine = tableStart + separatorIdx;
                const cells = getMarkdownTableCells(lines[sepLine]);
                if (cellIndex >= cells.length) return null;
                cells[cellIndex] = value === 'center' ? ':---:' : (value === 'right' ? '---:' : ':---');
                lines[sepLine] = '| ' + cells.join(' | ') + ' |';
                break;
            }
            case 'formula': {
                // The source cell holds the formula (=SUM(col)); removing it
                // leaves the value that was displayed
                if (rowIndex === 0 || !window.pzTableFormulas) return null;
                if (!value && target.cellText === undefined) return null;
                const line = tableStart + tableLineIndex;
                const cells = getMarkdownTableCells(lines[line]);
                if (cellIndex >= cells.length) return null;
                cells[cellIndex] = value
                    ? window.pzTableFormulas.markdownToken(value)
                    : target.cellText;
                lines[line] = '| ' + cells.join(' | ') + ' |';
                break;
            }
            case 'columnWidth': {
                // value: { index, width }, a width in px, or null for none
                if (!value || typeof value.index !== 'number' || value.index < 0 || value.index >= numCols) return null;
                while (widths.length <= value.index) widths.push(null);
                widths[value.index] = value.width && typeof window.normalizeMarkdownColumnWidth === 'function'
                    ? window.normalizeMarkdownColumnWidth(value.width)
                    : null;
                focus = null;
                break;
            }
            case 'columnWidths': {
                // value: a width in px per column
                if (!Array.isArray(value)) return null;
                widths = value.slice(0, numCols).map(width => width && typeof window.normalizeMarkdownColumnWidth === 'function'
                    ? window.normalizeMarkdownColumnWidth(width)
                    : null);
                focus = null;
                break;
            }
            case 'resetColumnWidths': {
                widths = [];
                focus = null;
                break;
            }
            case 'deleteTable': {
                // Confirmation already handled by runMdTableActionOn()
                // (its column widths go with it)
                if (hadWidthsLine) {
                    lines.splice(widthsIndex, 1);
                    tableStart--;
                    tableEnd--;
                }
                lines.splice(tableStart, tableEnd - tableStart + 1);
                // Removing the block would otherwise leave the blank line before
                // and the blank line after stacked into an empty paragraph
                const isBlank = l => String(l || '').trim() === '';
                if (tableStart > 0 && tableStart < lines.length &&
                    isBlank(lines[tableStart - 1]) && isBlank(lines[tableStart])) {
                    lines.splice(tableStart, 1);
                }
                focus = null;
                break;
            }
            default:
                return null;
        }

        // The widths line written, changed or taken out
        if (action !== 'deleteTable' && widths.join(',') !== widthsBefore &&
            typeof window.formatMarkdownColumnWidthsLine === 'function') {
            const widthsLine = window.formatMarkdownColumnWidthsLine(widths);
            if (hadWidthsLine && widthsLine) {
                lines[widthsIndex] = widthsLine;
            } else if (hadWidthsLine) {
                lines.splice(widthsIndex, 1);
                tableStart--;
                tableEnd--;
            } else if (widthsLine) {
                lines.splice(tableStart, 0, widthsLine);
                tableStart++;
                tableEnd++;
            }
        } else if (action === 'columnWidth' || action === 'columnWidths' || action === 'resetColumnWidths') {
            return null;
        }

        // Re-align every column of the (possibly resized) table so pipes line up in the source
        if (action !== 'deleteTable' && typeof window.formatMarkdownTableAtLine === 'function') {
            window.formatMarkdownTableAtLine(lines, tableStart);
        }

        const newContent = lines.join('\n');
        noteEntry.setAttribute('data-markdown-content', newContent);

        const previewDiv = noteEntry.querySelector('.markdown-preview');
        const editorDiv = noteEntry.querySelector('.markdown-editor');
        const cmScroller = editorDiv && editorDiv.querySelector('.cm-scroller');
        const editorScrollTarget = cmScroller || editorDiv;

        const scrollState = captureMdTableScrollState(previewDiv, editorScrollTarget);
        setMdTableScrollAnchoring(scrollState, true);

        // Re-render preview (postProcess:false skips the 100ms setTimeout)
        if (previewDiv && typeof window.renderMarkdownPreview === 'function') {
            window.renderMarkdownPreview(previewDiv, newContent, noteId, { postProcess: false });
            if (typeof window.setupPreviewInteractivity === 'function') {
                window.setupPreviewInteractivity(noteId);
            }
        }

        // Update editor source
        if (editorDiv && typeof renderMarkdownEditorContent === 'function') {
            const previousSuppressInput = editorDiv._suppressMarkdownTableContextInput;
            editorDiv._suppressMarkdownTableContextInput = true;
            try {
                renderMarkdownEditorContent(editorDiv, newContent);
            } finally {
                editorDiv._suppressMarkdownTableContextInput = previousSuppressInput;
            }
        }

        // A table of the editor: the editor takes the focus back, so that
        // Ctrl+Z undoes the change just made, in the cell the action leaves
        // the user in (rich text opens it for typing)
        if (target.editor && target.editor.offsetParent !== null && api) {
            // (a formula: the cell is not opened, it would show the formula's
            // source instead of its value)
            if (focus && action !== 'formula' && typeof api.focusTableCell === 'function') {
                api.focusTableCell(target.editor, tableStart, focus.rowIndex, focus.cellIndex);
            } else if (typeof api.focus === 'function') {
                api.focus(target.editor);
            }
        }

        markMdTableActionAsModified(noteId);
        restoreMdTableScrollStateAfterLayout(scrollState);
        // A table of the preview: Ctrl+Z / Ctrl+Y can take the change back
        if (!target.editor) rememberPreviewTableChange(noteEntry, editorDiv, noteId);
        return { startLine: tableStart, focus: focus };
    }

    function isMarkdownTableLine(line) {
        return typeof isMarkdownTableRowLine === 'function'
            ? isMarkdownTableRowLine(line)
            : /\|/.test(line);
    }

    function isMarkdownTableSeparatorLine(line) {
        var trimmed = String(line || '').trim();
        if (!trimmed || trimmed.indexOf('|') === -1) return false;
        var cells = getMarkdownTableCells(trimmed);
        return cells.length > 0 && cells.every(c => /^:?-+:?$/.test(c.trim()));
    }

    function getMarkdownTableCells(line) {
        var trimmed = String(line || '').trim();
        if (!trimmed || trimmed.indexOf('|') === -1) return [];
        if (trimmed.charAt(0) === '|') trimmed = trimmed.slice(1);
        if (trimmed.charAt(trimmed.length - 1) === '|') trimmed = trimmed.slice(0, -1);
        return trimmed.split('|').map(c => c.trim());
    }

    // Exposed for the preview (markdown-actions.js), the editor's drawn
    // tables (CodeMirror live-preview.js) and the table bar
    // (table-toolbar.js)
    window.showMdTableContextMenu = showMdTableContextMenu;
    window.showMdTableContextMenuForCell = showMdTableContextMenuForCell;
    window.hideMdTableContextMenu = hideMdTableContextMenu;
    window.pzMdTable = {
        getTarget: getMdTableTarget,
        getSourceTarget: getMdSourceTableTarget,
        run: runMdTableActionOn,
        showMenu: showMdTableContextMenu,
        showFormulaMenu: showMdFormulaMenu,
        hideMenu: hideMdTableContextMenu,
        isMenuOpen: () => !!((mdContextMenu && mdContextMenu.style.display !== 'none') ||
            (mdFormulaMenu && mdFormulaMenu.style.display !== 'none')),
        getMenuElement: () => mdContextMenu
    };

    // Initialize on page load
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initTableContextMenu);
    } else {
        initTableContextMenu();
    }

})();
