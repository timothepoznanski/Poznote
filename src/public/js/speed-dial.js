/**
 * Speed dial (public/speed_dial.php): a favicon can take seconds to fail on a
 * site that does not answer, and an image in the page holds its load event for
 * that long. So the icons are only asked for once the page has loaded, and an
 * icon only covers the letter under it once it is there. Listening in the
 * capture phase: load and error do not bubble.
 * The icon of a link's site is not guessed (discussion #1881): the server reads
 * the page once and lists the icons it declares (lib/favicon.php), tried here
 * one after the other. A link the server has no answer for yet is asked for in
 * small batches, api/v1/speed-dial/favicons.php.
 * The filter bar narrows the tiles down by title or link; Settings can hide it
 * (card:speedDialFilter).
 *
 * Tiles and groups are dragged the way the dashboard's cards are (js/dashboard-page.js):
 * the HTML5 drag for a mouse, a long press then a move on touch, the position
 * saved through POST /api/v1/notes/reorder. Not while the filter is on: a rank
 * among the tiles it leaves has no meaning.
 */

// Tiles or list, the tile size and the list's icon size: choices of this
// browser (discussion #1881), kept per account through __poznoteUserStorage
// (js/theme-init.js), never in the account. speed_dial.php calls
// speedDialApplyStoredDisplay() in the head, so the sizes are on <html> before
// the first paint, and speedDialSyncDisplay() right after the grid, so the
// grid and the buttons show the view kept before they are drawn.
(function () {
    var KEY_VIEW = 'speed_dial_view';
    var KEY_TILE = 'speed_dial_tile_size';
    var KEY_ICON = 'speed_dial_list_icon_size';
    // The ids of the collapsed groups, and of the groups spread over the free
    // columns of the list (JSON lists)
    var KEY_COLLAPSED = 'speed_dial_collapsed';
    var KEY_SPLIT = 'speed_dial_split_groups';
    // '1': a link opens in this tab, the speed dial being the browser's new
    // tab page (discussion #1881); new tab otherwise
    var KEY_SAME_TAB = 'speed_dial_same_tab';
    var bounds = { tile: [60, 260, 140, 10], icon: [16, 48, 20, 2] };

    function storage() {
        return window.__poznoteUserStorage || null;
    }

    function read(key) {
        var store = storage();
        try { return store ? store.getItem(key) : null; } catch (e) { return null; }
    }

    function write(key, value) {
        var store = storage();
        try { if (store) store.setItem(key, String(value)); } catch (e) { /* storage full or refused */ }
    }

    // A size within its bounds, on its step; the default when unreadable
    function clampSize(raw, b) {
        var number = parseFloat(raw);
        if (raw === null || raw === '' || !isFinite(number)) return b[2];
        return Math.round(Math.max(b[0], Math.min(b[1], number)) / b[3]) * b[3];
    }

    window.speedDialStoredView = function () {
        return read(KEY_VIEW) === 'list' ? 'list' : 'tiles';
    };

    window.speedDialStoredSize = function (kind) {
        return clampSize(read(kind === 'icon' ? KEY_ICON : KEY_TILE), bounds[kind]);
    };

    window.speedDialStoreView = function (view) {
        write(KEY_VIEW, view === 'list' ? 'list' : 'tiles');
    };

    window.speedDialStoreSize = function (key, size) {
        write(key, size);
    };

    function readIds(key) {
        try {
            var ids = JSON.parse(read(key) || '[]');
            return Array.isArray(ids) ? ids.map(String) : [];
        } catch (e) {
            return [];
        }
    }

    // Adds or removes note ids, keeping the others
    function storeIds(key, ids, on) {
        var kept = readIds(key).filter(function (id) { return ids.indexOf(id) === -1; });
        write(key, JSON.stringify(on ? kept.concat(ids) : kept));
    }

    window.speedDialCollapsedIds = function () {
        return readIds(KEY_COLLAPSED);
    };

    window.speedDialStoreCollapsed = function (ids, collapsed) {
        storeIds(KEY_COLLAPSED, ids, collapsed);
    };

    window.speedDialSameTab = function () {
        return read(KEY_SAME_TAB) === '1';
    };

    window.speedDialStoreSameTab = function (on) {
        write(KEY_SAME_TAB, on ? '1' : '0');
    };

    window.speedDialSplitIds = function () {
        return readIds(KEY_SPLIT);
    };

    window.speedDialStoreSplit = function (id, on) {
        storeIds(KEY_SPLIT, [id], on);
    };

    window.speedDialApplyStoredDisplay = function (options) {
        options = options || {};
        if (options.tile) bounds.tile = options.tile;
        if (options.icon) bounds.icon = options.icon;
        // A browser that has stored nothing yet starts from the account's
        // tile size of before, and keeps it from then on
        if (read(KEY_TILE) === null && options.legacyTileSize !== null && options.legacyTileSize !== undefined) {
            write(KEY_TILE, clampSize(String(options.legacyTileSize), bounds.tile));
        }
        var root = document.documentElement;
        root.style.setProperty('--speed-dial-tile-width', window.speedDialStoredSize('tile') + 'px');
        root.style.setProperty('--speed-dial-list-icon', window.speedDialStoredSize('icon') + 'px');
    };

    // The grid, the view button, the size button and its sliders, as kept
    window.speedDialSyncDisplay = function () {
        var view = window.speedDialStoredView();
        var list = view === 'list';
        var grid = document.getElementById('speedDialGrid');
        if (grid) grid.classList.toggle('is-list', list);

        var button = document.getElementById('speedDialViewBtn');
        if (button) {
            button.setAttribute('data-view', view);
            var label = button.getAttribute(list ? 'data-label-tiles' : 'data-label-list');
            button.title = label;
            button.setAttribute('aria-label', label);
            var icon = button.querySelector('.lucide');
            if (icon) icon.className = 'lucide ' + (list ? 'lucide-grid' : 'lucide-layout-list');
        }

        // Links in this tab or in a new one: only the target changes, so
        // Ctrl+click and the middle click still open a new tab
        var sameTab = window.speedDialSameTab();
        Array.prototype.forEach.call(document.querySelectorAll('.speed-dial-link[data-url]'), function (link) {
            if (sameTab) link.removeAttribute('target');
            else link.setAttribute('target', '_blank');
        });
        var sameTabEntry = document.getElementById('edgeSpeedDialSameTabBtn');
        if (sameTabEntry) sameTabEntry.setAttribute('aria-checked', sameTab ? 'true' : 'false');

        // Groups spread over the free columns of the list (each its own
        // button, shown in the list only): data-split, read by the layout
        var splitIds = window.speedDialSplitIds();
        Array.prototype.forEach.call(grid ? grid.querySelectorAll('.speed-dial-group') : [], function (group) {
            var on = splitIds.indexOf(group.getAttribute('data-note-id')) !== -1;
            group.toggleAttribute('data-split', on);
            var button = group.querySelector('.speed-dial-split');
            if (!button) return;
            var splitLabel = button.getAttribute(on ? 'data-label-off' : 'data-label-on');
            button.setAttribute('aria-pressed', on ? 'true' : 'false');
            button.title = splitLabel;
            button.setAttribute('aria-label', splitLabel);
        });

        // Collapsed groups: their links are hidden, the title stays. With the
        // chevrons hidden in Element visibility (panel:speed-dial-collapse)
        // every group shows, or a collapsed one could only be opened by the
        // toolbar's button; the choice kept comes back with the chevrons.
        var firstChevron = grid ? grid.querySelector('.speed-dial-collapse') : null;
        var chevronsShown = !firstChevron || window.getComputedStyle(firstChevron).display !== 'none';
        var collapsed = chevronsShown ? window.speedDialCollapsedIds() : [];
        var anyOpen = false;
        var groups = grid ? grid.querySelectorAll('.speed-dial-group') : [];
        Array.prototype.forEach.call(groups, function (group) {
            var shut = collapsed.indexOf(group.getAttribute('data-note-id')) !== -1;
            group.classList.toggle('is-collapsed', shut);
            if (!shut) anyOpen = true;
            var toggle = group.querySelector('.speed-dial-collapse');
            if (toggle) {
                var toggleLabel = toggle.getAttribute(shut ? 'data-label-expand' : 'data-label-collapse');
                toggle.setAttribute('aria-expanded', shut ? 'false' : 'true');
                toggle.title = toggleLabel;
                toggle.setAttribute('aria-label', toggleLabel);
            }
        });
        var allButton = document.getElementById('speedDialCollapseAllBtn');
        if (allButton) {
            var allLabel = allButton.getAttribute(anyOpen ? 'data-label-collapse' : 'data-label-expand');
            allButton.title = allLabel;
            allButton.setAttribute('aria-label', allLabel);
            allButton.setAttribute('aria-expanded', anyOpen ? 'true' : 'false');
            var allIcon = allButton.querySelector('.lucide');
            if (allIcon) allIcon.className = 'lucide ' + (anyOpen ? 'lucide-chevron-up' : 'lucide-chevron-down');
        }

        var sizeButton = document.getElementById('speedDialSizeBtn');
        if (sizeButton) {
            // In the list, the slider sizes the icons
            var sizeLabel = sizeButton.getAttribute(list ? 'data-label-list' : 'data-label-tiles');
            sizeButton.title = sizeLabel;
            sizeButton.setAttribute('aria-label', sizeLabel);
        }
        document.querySelectorAll('#speedDialSizePopover .speed-dial-size-field').forEach(function (field) {
            field.hidden = field.getAttribute('data-view') !== view;
            var slider = field.querySelector('input[type="range"]');
            var value = field.querySelector('.speed-dial-size-value');
            if (!slider) return;
            var size = window.speedDialStoredSize(slider.getAttribute('data-store') === KEY_ICON ? 'icon' : 'tile');
            slider.value = size;
            if (value) value.textContent = size;
        });
    };
})();

(function () {
    var FAVICON_BATCH = 6;
    var FAVICON_PARALLEL = 2;

    function readList(img, attribute) {
        try {
            var list = JSON.parse(img.getAttribute(attribute) || '[]');
            return Array.isArray(list) ? list : [];
        } catch (e) {
            return [];
        }
    }

    // A site's icons for a dark theme come first on one, unless the light
    // square behind the icons is shown (Element visibility, "Icon background")
    function onDarkGround() {
        var custom = window.PoznoteUiCustomization;
        return document.documentElement.getAttribute('data-theme') === 'dark'
            && !!custom && custom.isHidden('panel:speed-dial-icon-ground');
    }

    function iconsOf(img) {
        var dark = img.hasAttribute('data-icons-dark') && onDarkGround() ? readList(img, 'data-icons-dark') : [];
        return dark.concat(readList(img, 'data-icons'));
    }

    // The next icon of the list, or the letter once none is left
    function tryNextIcon(img) {
        var list = iconsOf(img);
        var index = parseInt(img.getAttribute('data-icon-index') || '-1', 10) + 1;
        if (index >= list.length) {
            img.remove();
            return;
        }
        img.setAttribute('data-icon-index', String(index));
        img.src = list[index];
    }

    function startIcons(img, list, dark) {
        if (list) img.setAttribute('data-icons', JSON.stringify(list));
        if (dark) img.setAttribute('data-icons-dark', JSON.stringify(dark));
        img.removeAttribute('data-icon-index');
        img.setAttribute('data-icons-ground', onDarkGround() ? '1' : '0');
        img.classList.remove('is-loaded');
        tryNextIcon(img);
    }

    function fallbackIcons(url) {
        try {
            return [new URL(url).origin + '/favicon.ico'];
        } catch (e) {
            return [];
        }
    }

    function resolveFavicons(pending) {
        var urls = Object.keys(pending);
        var batches = [];
        for (var i = 0; i < urls.length; i += FAVICON_BATCH) batches.push(urls.slice(i, i + FAVICON_BATCH));

        function settle(batch, icons, dark) {
            batch.forEach(function (url) {
                var list = icons && Array.isArray(icons[url]) ? icons[url] : null;
                pending[url].forEach(function (entry) {
                    // A stale answer already shows: a new one is for the next visit
                    if (entry.stale) return;
                    startIcons(entry.img, list || fallbackIcons(url), dark && dark[url]);
                });
            });
        }

        function next() {
            var batch = batches.shift();
            if (!batch) return;
            fetch('api/v1/speed-dial/favicons.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({ urls: batch })
            }).then(function (response) {
                return response.ok ? response.json() : null;
            }).catch(function () {
                return null;
            }).then(function (result) {
                settle(batch, result && result.icons, result && result.dark);
                next();
            });
        }

        for (var k = 0; k < FAVICON_PARALLEL; k++) next();
    }

    window.addEventListener('load', function () {
        document.querySelectorAll('.speed-dial-icon img[data-src]').forEach(function (img) {
            img.src = img.getAttribute('data-src');
        });

        var pending = {};
        document.querySelectorAll('.speed-dial-icon img[data-favicon]').forEach(function (img) {
            var url = img.getAttribute('data-favicon');
            var known = img.hasAttribute('data-icons');
            if (known) startIcons(img, null);
            if (!known || img.hasAttribute('data-favicon-stale')) {
                (pending[url] = pending[url] || []).push({ img: img, stale: known });
            }
        });
        resolveFavicons(pending);

        // Another theme, or the square shown or hidden: the other icon
        function followGround() {
            document.querySelectorAll('.speed-dial-icon img[data-icons-dark]').forEach(function (img) {
                var now = onDarkGround() ? '1' : '0';
                if (img.getAttribute('data-icons-ground') === now) return;
                startIcons(img, null);
            });
        }
        new MutationObserver(followGround).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
        document.addEventListener('poznote-ui-customization-updated', followGround);
    });

    document.addEventListener('load', function (event) {
        var target = event.target;
        if (!target || target.tagName !== 'IMG' || !target.closest('.speed-dial-icon')) return;
        // A blank pixel some sites answer instead of an error
        if (target.hasAttribute('data-favicon') && target.naturalWidth > 0 && target.naturalWidth < 8) {
            tryNextIcon(target);
            return;
        }
        target.classList.add('is-loaded');
    }, true);

    document.addEventListener('error', function (event) {
        var target = event.target;
        if (!target || target.tagName !== 'IMG' || !target.closest('.speed-dial-icon')) return;
        if (target.hasAttribute('data-favicon')) {
            tryNextIcon(target);
        } else {
            target.remove();
        }
    }, true);
})();

// List view (discussion #1881): the cards stand in columns read from top to
// bottom. Each card keeps the column it was put in (data-column, saved in
// entries.speed_dial_column by a drop) and, in it, the order of the notes:
// nothing rebalances behind the user's back. Before any card was placed, the
// order is cut into as many runs as there are columns, of balanced heights,
// each run in its own column; the first drop saves that layout. A card never
// placed (a note tagged since) joins the shortest column. The list uses the
// width of the page (the toolbar's slider). When there are more columns than
// fit, the rest go under the shortest ones, in order (one column on a phone).
// The columns are centred, each card placed on 1px rows; laid out again when a
// card or the page changes size (filter, fonts, window). Each card's column
// is kept in data-layout-column, what a drop starts from.
(function () {
    var COLUMN_MIN = 240;
    var observer = null;
    var frame = 0;
    var lastWidth = -1;
    var resizeBound = false;

    function allCards(grid) {
        return Array.prototype.filter.call(grid.children, function (child) {
            return child.classList.contains('speed-dial-item') && !child.classList.contains('speed-dial-ghost');
        });
    }

    function cards(grid) {
        return allCards(grid).filter(function (item) { return !item.hidden; });
    }

    function storedColumn(item) {
        return parseInt(item.getAttribute('data-column'), 10) || 0;
    }

    // Contiguous runs, as few as they can be under the smallest height that
    // fits them in `columns` runs
    function partition(heights, columns) {
        function runsUnder(limit) {
            var runs = [[]];
            var sum = 0;
            heights.forEach(function (h, i) {
                if (runs[runs.length - 1].length && sum + h > limit) {
                    runs.push([]);
                    sum = 0;
                }
                runs[runs.length - 1].push(i);
                sum += h;
            });
            return runs;
        }
        var low = Math.max.apply(null, heights);
        var high = heights.reduce(function (a, b) { return a + b; }, 0);
        while (low < high) {
            var mid = Math.floor((low + high) / 2);
            if (runsUnder(mid).length <= columns) high = mid; else low = mid + 1;
        }
        return runsUnder(low);
    }

    // How many columns fit in a width
    function fitIn(width, gap) {
        return Math.max(1, Math.floor((width + gap) / (COLUMN_MIN + gap)));
    }

    // The column (from 1) of every card, hidden ones included
    function logicalColumns(all, visible, heights, fit) {
        var columns = new Map();
        var placed = all.some(function (item) { return storedColumn(item) > 0; });
        if (!placed) {
            if (visible.length) {
                partition(visible.map(function (item) { return heights.get(item); }), Math.min(fit, visible.length))
                    .forEach(function (run, index) {
                        run.forEach(function (i) { columns.set(visible[i], index + 1); });
                    });
            }
            var current = 1;
            all.forEach(function (item) {
                if (columns.has(item)) current = columns.get(item);
                else columns.set(item, current);
            });
            return columns;
        }
        var values = [];
        all.forEach(function (item) {
            var value = storedColumn(item);
            if (value > 0 && values.indexOf(value) === -1) values.push(value);
        });
        values.sort(function (a, b) { return a - b; });
        var totals = values.map(function () { return 0; });
        all.forEach(function (item) {
            var value = storedColumn(item);
            if (!value) return;
            var column = values.indexOf(value) + 1;
            columns.set(item, column);
            totals[column - 1] += heights.get(item) || 0;
        });
        all.forEach(function (item) {
            if (columns.has(item)) return;
            var shortest = 0;
            totals.forEach(function (total, i) { if (total < totals[shortest]) shortest = i; });
            columns.set(item, shortest + 1);
            totals[shortest] += heights.get(item) || 0;
        });
        return columns;
    }

    // Back to one column each, measured from there
    function resetSplit(items) {
        items.forEach(function (item) {
            item.classList.remove('is-split');
            item.style.removeProperty('--speed-dial-split');
            item.style.gridColumn = 'span 1';
            item.querySelectorAll('.speed-dial-group-row').forEach(function (row) {
                row.style.removeProperty('--speed-dial-split-rows');
            });
        });
    }

    // The groups to spread: spread by their button (data-split) and taller
    // than the window below the grid's top. The button is shown on a group
    // taller than the window only, its split on or not.
    function spreadCandidates(grid, items, fit) {
        var top = grid.getBoundingClientRect().top + window.scrollY;
        var limit = Math.max(200, window.innerHeight - top - 20);
        var filtered = grid.classList.contains('is-filtered');
        var tall = [];
        items.forEach(function (item) {
            if (!item.classList.contains('speed-dial-group')) return;
            var button = item.querySelector('.speed-dial-split');
            if (button) button.hidden = true;
            if (fit < 2) return;
            if (item.classList.contains('is-collapsed') && !filtered) return;
            var height = item.getBoundingClientRect().height;
            if (height <= limit) return;
            if (button) button.hidden = false;
            if (!item.hasAttribute('data-split')) return;
            var title = item.querySelector('.speed-dial-group-title');
            var head = title ? title.getBoundingClientRect().height + 14 : 0;
            tall.push({ item: item, byHeight: Math.ceil((height - head) / Math.max(40, limit - head)) });
        });
        return tall;
    }

    // Each row of links filled column by column, as many lines as its links
    // over the columns ask for
    function cutIn(item, count) {
        item.querySelectorAll('.speed-dial-group-row').forEach(function (row) {
            var shown = row.querySelectorAll('.speed-dial-tile:not([hidden])').length;
            row.style.setProperty('--speed-dial-split-rows', String(Math.max(1, Math.ceil(shown / count))));
        });
    }

    // The card's own width, its link columns as wide as their text
    function naturalWidth(item) {
        item.style.width = 'max-content';
        var width = item.getBoundingClientRect().width;
        item.style.removeProperty('width');
        return width;
    }

    // Spreads a group over `share` columns of the list: as many link
    // columns as fit in that room (at least two), the card then filling the
    // room exactly, the link columns sharing what is left. With a single
    // column of room, as many link columns as the window's height asks for,
    // over as many columns of the list as they need (the others then go
    // under). Returns the columns of the list it covers.
    function spreadInto(item, share, byHeight, track, gap, fit) {
        var links = item.querySelectorAll('.speed-dial-tile:not([hidden])').length;
        item.classList.add('is-split');
        var count = 0;
        if (share > 1) {
            var room = share * track + (share - 1) * gap;
            for (var c = Math.min(links, share * 3 + 2); c >= 2; c--) {
                cutIn(item, c);
                if (naturalWidth(item) <= room + 0.5) {
                    count = c;
                    break;
                }
            }
        }
        if (count >= 2) {
            cutIn(item, count);
            item.style.setProperty('--speed-dial-split', String(count));
            return share;
        }
        count = Math.min(links, byHeight);
        if (count < 2) {
            item.classList.remove('is-split');
            cutIn(item, 1);
            return 1;
        }
        cutIn(item, count);
        item.style.setProperty('--speed-dial-split', String(count));
        return Math.min(fit, Math.max(1, Math.ceil((naturalWidth(item) + gap) / (track + gap) - 0.01)));
    }

    function layout(grid) {
        var all = allCards(grid);
        var items = cards(grid);
        var gap = parseFloat(getComputedStyle(grid).getPropertyValue('--speed-dial-list-gap')) || 16;
        var fit = fitIn(grid.clientWidth, gap);
        function measure() {
            var map = new Map();
            items.forEach(function (item) {
                map.set(item, Math.max(1, Math.ceil(item.getBoundingClientRect().height + gap)));
            });
            return map;
        }
        resetSplit(items);
        var heights = measure();
        var columns = logicalColumns(all, items, heights, fit);
        var spans = new Map();
        items.forEach(function (item) { spans.set(item, 1); });

        // The groups spread by their button take the columns of the list the
        // others leave, each on a column of its own, which fills exactly the
        // room it gets. The other cards keep the columns they were put in;
        // before any was placed, they are cut, in order, into as many
        // balanced columns as gives the lowest list, every count being tried.
        var spread = spreadCandidates(grid, items, fit);
        var spreadItems = spread.map(function (entry) { return entry.item; });
        // The order the cards are stacked in, each column top to bottom
        var stackOrder = items;
        if (spread.length) {
            var order = items.slice();
            var plainItems = items.filter(function (item) { return spreadItems.indexOf(item) === -1; });
            plainItems.sort(function (a, b) {
                return columns.get(a) - columns.get(b) || order.indexOf(a) - order.indexOf(b);
            });
            var plainHeights = plainItems.map(function (item) { return heights.get(item); });
            var track = Math.min(280, (grid.clientWidth - (fit - 1) * gap) / fit);

            var spreadAll = function (runCount) {
                var free = Math.max(spread.length, fit - runCount);
                var tallest = 0;
                spread.forEach(function (entry, index) {
                    var share = Math.floor(free / spread.length) + (index < free % spread.length ? 1 : 0);
                    spans.set(entry.item, spreadInto(entry.item, share, entry.byHeight, track, gap, fit));
                    tallest = Math.max(tallest, entry.item.getBoundingClientRect().height + gap);
                });
                return tallest;
            };

            var best = null;
            if (all.some(function (item) { return storedColumn(item) > 0; })) {
                // Once a card was placed, every card stays in the column it
                // was put in: only the spread groups adapt, sharing the
                // columns the others leave (dev, 2026-12-19: a card dropped
                // under another went to the next column)
                // A card put in a spread group's column stays in it, above
                // or below the group
                var spreadKeys = spread.map(function (entry) { return columns.get(entry.item); });
                var keys = [];
                plainItems.forEach(function (item) {
                    var key = columns.get(item);
                    if (spreadKeys.indexOf(key) === -1 && keys.indexOf(key) === -1) keys.push(key);
                });
                best = { runs: keys.map(function (key) {
                    var run = [];
                    plainItems.forEach(function (item, i) { if (columns.get(item) === key) run.push(i); });
                    return run;
                }), attached: plainItems.filter(function (item) { return spreadKeys.indexOf(columns.get(item)) !== -1; }) };
            } else {
                // Nothing placed yet: the cards, in order, are cut into as
                // many balanced columns as gives the lowest list
                var most = Math.max(Math.min(plainItems.length, fit - spread.length), plainItems.length ? 1 : 0);
                for (var k = plainItems.length ? 1 : 0; k <= most; k++) {
                    var runs = k ? partition(plainHeights, k) : [];
                    var plainTallest = 0;
                    runs.forEach(function (run) {
                        plainTallest = Math.max(plainTallest, run.reduce(function (sum, i) { return sum + plainHeights[i]; }, 0));
                    });
                    var score = Math.max(plainTallest, spreadAll(runs.length));
                    if (!best || score < best.score - 1) best = { score: score, runs: runs };
                }
            }
            spreadAll(best.runs.length);

            // The columns in the order of the cards they start with, a spread
            // group before the cards of its own column
            var blocks = best.runs.map(function (run) {
                return { key: columns.get(plainItems[run[0]]), spread: false, items: run.map(function (i) { return plainItems[i]; }) };
            });
            spread.forEach(function (entry) {
                var key = columns.get(entry.item);
                var stacked = [entry.item].concat((best.attached || []).filter(function (item) {
                    return columns.get(item) === key;
                }));
                stacked.sort(function (a, b) { return order.indexOf(a) - order.indexOf(b); });
                blocks.push({ key: key, spread: true, items: stacked });
            });
            blocks.sort(function (a, b) { return a.key - b.key || (b.spread ? 1 : 0) - (a.spread ? 1 : 0); });
            stackOrder = [];
            blocks.forEach(function (block, index) {
                block.items.forEach(function (item) {
                    columns.set(item, index + 1);
                    stackOrder.push(item);
                });
            });
            // A hidden card (filter) follows the card before it
            var current = 1;
            all.forEach(function (item) {
                if (items.indexOf(item) !== -1) current = columns.get(item);
                else columns.set(item, current);
            });
            heights = measure();
        }

        var count = 0;
        all.forEach(function (item) {
            var column = columns.get(item);
            item.setAttribute('data-layout-column', String(column));
            count = Math.max(count, column);
        });
        grid.setAttribute('data-layout-columns', String(count));
        // A group spread over the free columns gives them back to a new
        // column dropped beside it, so they still count as room for one
        grid.setAttribute('data-layout-fit', String(fit));

        // The columns that have a card to show, in order; a spread group's
        // column holds the cards put above or below it
        var stacks = [];
        stackOrder.forEach(function (item) {
            var own = spreadItems.indexOf(item) !== -1;
            var column = columns.get(item);
            var stack = stacks.filter(function (entry) { return entry.column === column; })[0];
            if (!stack) {
                stack = { column: column, items: [], height: 0, span: 1, spread: own };
                stacks.push(stack);
            }
            if (own) stack.spread = true;
            stack.items.push(item);
            stack.height += heights.get(item);
            stack.span = Math.max(stack.span, spans.get(item));
        });
        stacks.sort(function (a, b) { return a.column - b.column || (b.spread ? 1 : 0) - (a.spread ? 1 : 0); });
        // Each column of cards as wide as its widest card (a split group). The
        // columns that fit side by side come first, in order; the ones that do
        // not go under the shortest of them (leftmost on a tie), right below
        // its last card, so no hole is left under a short column.
        var bottoms = [];
        var track = 0;
        var tracks = 1;
        var firstRow = true;
        stacks.forEach(function (stack) {
            var start;
            var top;
            if (firstRow && track + stack.span <= fit) {
                start = track;
                top = 1;
                track += stack.span;
            } else {
                firstRow = false;
                var width = Math.min(fit, Math.max(track, stack.span));
                start = 0;
                top = Infinity;
                for (var t = 0; t + stack.span <= width; t++) {
                    var lowest = 1;
                    for (var k = t; k < t + stack.span; k++) lowest = Math.max(lowest, bottoms[k] || 1);
                    if (lowest < top) {
                        top = lowest;
                        start = t;
                    }
                }
            }
            var row = top;
            stack.items.forEach(function (item) {
                item.style.gridColumn = (start + 1) + ' / span ' + spans.get(item);
                item.style.gridRow = row + ' / span ' + heights.get(item);
                row += heights.get(item);
            });
            for (var c = start; c < start + stack.span; c++) bottoms[c] = row;
            tracks = Math.max(tracks, start + stack.span);
        });
        grid.style.setProperty('--speed-dial-list-columns', String(tracks));
        lastWidth = grid.clientWidth;
    }

    window.speedDialLayoutList = function () {
        var grid = document.getElementById('speedDialGrid');
        if (!grid) return;
        cancelAnimationFrame(frame);
        if (!grid.classList.contains('is-list') || !window.ResizeObserver) {
            grid.classList.remove('is-masonry');
            grid.style.removeProperty('--speed-dial-list-columns');
            Array.prototype.forEach.call(grid.children, function (item) {
                item.style.removeProperty('grid-column');
                item.style.removeProperty('grid-row');
                item.classList.remove('is-split');
                item.style.removeProperty('--speed-dial-split');
            });
            if (observer) observer.disconnect();
            observer = null;
            return;
        }
        grid.classList.add('is-masonry');
        layout(grid);
        if (!observer) {
            observer = new ResizeObserver(function (entries) {
                // The grid only counts when its width changed: its height is ours
                var due = entries.some(function (entry) {
                    return entry.target !== grid || grid.clientWidth !== lastWidth;
                });
                if (!due) return;
                cancelAnimationFrame(frame);
                frame = requestAnimationFrame(function () { layout(grid); });
            });
            observer.observe(grid);
            // The split also follows the window's height
            if (!resizeBound) window.addEventListener('resize', function () {
                if (!observer) return;
                cancelAnimationFrame(frame);
                frame = requestAnimationFrame(function () { layout(grid); });
            });
            resizeBound = true;
        }
        cards(grid).forEach(function (item) { observer.observe(item); });
    };
})();

// Tiles or list: one button showing the other view, kept in this browser
// (speedDialStoreView above). The size button stays: in the list it sizes the icons.
document.addEventListener('DOMContentLoaded', function () {
    window.speedDialSyncDisplay();
    window.speedDialLayoutList();
    var button = document.getElementById('speedDialViewBtn');
    if (!button) return;

    button.addEventListener('click', function () {
        window.speedDialStoreView(window.speedDialStoredView() === 'list' ? 'tiles' : 'list');
        window.speedDialSyncDisplay();
        window.speedDialLayoutList();
    });
});

// Collapse a group from the chevron of its title, or all of them from the
// toolbar (discussion #1881), and spread a group taller than the window over
// several columns of the list from the button right of its +: choices of this
// browser, kept like the view.
// While the filter is on, a collapsed group still shows what it finds.
document.addEventListener('DOMContentLoaded', function () {
    var grid = document.getElementById('speedDialGrid');
    if (!grid) return;

    function refresh() {
        window.speedDialSyncDisplay();
        window.speedDialLayoutList();
    }

    grid.addEventListener('click', function (event) {
        var toggle = event.target.closest ? event.target.closest('.speed-dial-collapse, .speed-dial-split') : null;
        if (!toggle) return;
        event.preventDefault();
        var group = toggle.closest('.speed-dial-group');
        var id = group.getAttribute('data-note-id');
        if (toggle.classList.contains('speed-dial-split')) {
            window.speedDialStoreSplit(id, !group.hasAttribute('data-split'));
        } else {
            window.speedDialStoreCollapsed([id], !group.classList.contains('is-collapsed'));
        }
        refresh();
    });


    var allButton = document.getElementById('speedDialCollapseAllBtn');
    if (allButton) {
        allButton.addEventListener('click', function () {
            var ids = Array.prototype.map.call(grid.querySelectorAll('.speed-dial-group'), function (group) {
                return group.getAttribute('data-note-id');
            });
            window.speedDialStoreCollapsed(ids, allButton.getAttribute('aria-expanded') === 'true');
            refresh();
        });
    }

    // The chevrons hidden or shown again: sent before the new rules are
    // written (js/ui-customization.js), so read a frame later
    document.addEventListener('poznote-ui-customization-updated', function () {
        requestAnimationFrame(refresh);
    });
});

// Add a link to a group from its + button: the link is written at the end of
// the note, as the note writes the others (a list item when it ends with a
// list), through PATCH api/v1/notes/{id} with the version just read, so the
// note's locks and a change made meanwhile are respected. The page is then
// reloaded: the server draws the new tile, its icon included.
document.addEventListener('DOMContentLoaded', function () {
    var grid = document.getElementById('speedDialGrid');
    if (!grid || !grid.hasAttribute('data-can-add')) return;
    var workspace = document.body.getAttribute('data-workspace') || '';

    function txt(name) {
        return grid.getAttribute('data-txt-add-' + name) || '';
    }

    // "example.com" is a web address, as the link dialog of the notes reads it
    function normalizeUrl(value) {
        value = value.trim();
        if (!value) return null;
        if (!/^[a-z][a-z0-9+.-]*:/i.test(value) && /^(www\.)?[^\s/:]+\.[a-z]{2,}([/:?#]|$)/i.test(value)) {
            value = 'https://' + value;
        }
        try {
            var url = new URL(value);
            if (url.protocol !== 'http:' && url.protocol !== 'https:') return null;
            return url.href;
        } catch (e) {
            return null;
        }
    }

    function linkMarkdown(url, name) {
        var target = url.replace(/ /g, '%20').replace(/\(/g, '%28').replace(/\)/g, '%29');
        if (!name) return target;
        return '[' + name.replace(/[\\[\]]/g, '\\$&') + '](' + target + ')';
    }

    // After the last line, in the shape of that line
    function appendLink(content, link) {
        var text = content.replace(/\s+$/, '');
        if (!text) return link + '\n';
        var last = text.slice(text.lastIndexOf('\n') + 1);
        var bullet = last.match(/^(\s*)([-*+])\s+(?!\[[ xX]\])/);
        if (bullet) return text + '\n' + bullet[1] + bullet[2] + ' ' + link + '\n';
        var ordered = last.match(/^(\s*)(\d+)([.)])\s+/);
        if (ordered) return text + '\n' + ordered[1] + (parseInt(ordered[2], 10) + 1) + ordered[3] + ' ' + link + '\n';
        return text + '\n\n' + link + '\n';
    }

    function requestJson(url, options) {
        return fetch(url, options).then(function (response) {
            return window.readApiJson(response).then(function (data) {
                if (!response.ok || !data || data.success === false) {
                    var error = new Error((data && (data.error || data.message)) || ('HTTP ' + response.status));
                    error.httpStatus = response.status;
                    throw error;
                }
                return data;
            });
        });
    }

    function save(noteId, link, attempt) {
        var url = 'api/v1/notes/' + encodeURIComponent(noteId) + (workspace ? '?workspace=' + encodeURIComponent(workspace) : '');
        return requestJson(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } }).then(function (data) {
            var note = data.note || {};
            return requestJson(url, {
                method: 'PATCH',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({ content: appendLink(String(note.content || ''), link), if_version: note.version, content_format: 'markdown' })
            });
        }).catch(function (error) {
            // Changed between the read and the write: read it again, once
            if (error.httpStatus === 409 && attempt < 1) return save(noteId, link, attempt + 1);
            throw error;
        });
    }

    // Same markup as js/modal-alerts.js, so it matches the app's other dialogs
    function openAddModal(group) {
        var overlay = document.createElement('div');
        overlay.className = 'alert-modal-overlay show';
        overlay.innerHTML =
            '<div class="alert-modal speed-dial-name-modal speed-dial-add-modal">' +
                '<div class="alert-modal-header"><h3 class="alert-modal-title"></h3></div>' +
                '<div class="alert-modal-body">' +
                    '<label class="speed-dial-add-field"><span class="speed-dial-add-label" data-for="url"></span>' +
                    '<input type="url" class="speed-dial-name-input" data-field="url" placeholder="https://" autocomplete="off" spellcheck="false"></label>' +
                    '<label class="speed-dial-add-field"><span class="speed-dial-add-label" data-for="name"></span>' +
                    '<input type="text" class="speed-dial-name-input" data-field="name" maxlength="200" autocomplete="off"></label>' +
                    '<p class="speed-dial-name-error" hidden></p>' +
                '</div>' +
                '<div class="alert-modal-footer">' +
                    '<button type="button" class="alert-modal-button secondary"></button>' +
                    '<button type="button" class="alert-modal-button primary"></button>' +
                '</div>' +
            '</div>';
        var name = group.querySelector('.speed-dial-group-name');
        overlay.querySelector('.alert-modal-title').textContent = txt('title') + (name ? ' · ' + name.textContent : '');
        overlay.querySelector('[data-for="url"]').textContent = txt('url');
        overlay.querySelector('[data-for="name"]').textContent = txt('name');
        var urlInput = overlay.querySelector('[data-field="url"]');
        var nameInput = overlay.querySelector('[data-field="name"]');
        var error = overlay.querySelector('.speed-dial-name-error');
        var cancel = overlay.querySelector('.secondary');
        var confirm = overlay.querySelector('.primary');
        cancel.textContent = txt('cancel');
        confirm.textContent = txt('confirm');
        document.body.appendChild(overlay);

        function close() {
            overlay.remove();
        }

        function fail(message) {
            confirm.disabled = false;
            error.textContent = message;
            error.hidden = false;
        }

        function go() {
            var url = normalizeUrl(urlInput.value);
            if (!url) {
                fail(txt('invalid'));
                urlInput.focus();
                return;
            }
            confirm.disabled = true;
            error.hidden = true;
            save(group.getAttribute('data-note-id'), linkMarkdown(url, nameInput.value.trim().replace(/\s+/g, ' ')), 0).then(function () {
                window.location.reload();
            }).catch(function (err) {
                fail(window.apiErrorMessage(err, txt('error')));
            });
        }

        cancel.addEventListener('click', close);
        confirm.addEventListener('click', go);
        overlay.addEventListener('mousedown', function (event) {
            if (event.target === overlay) close();
        });
        overlay.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                go();
            } else if (event.key === 'Escape') {
                event.stopPropagation();
                close();
            }
        });
        urlInput.focus();
    }

    grid.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('.speed-dial-add') : null;
        if (!button) return;
        event.preventDefault();
        openAddModal(button.closest('.speed-dial-group'));
    });
});

// On a phone, a link to a note (name of a group, pencil, tile without a link)
// slides to the note: a page load stays on the list unless scroll=1 asks for it
// (checkAndScrollToNote() of js/index-events.js). Set at the click, the width
// may have changed since the page was loaded.
document.addEventListener('click', function (event) {
    var link = event.target.closest ? event.target.closest('.speed-dial-group-name, .speed-dial-edit, .speed-dial-link:not([data-url])') : null;
    if (!link) return;
    var href = link.getAttribute('href').replace('&scroll=1', '');
    link.setAttribute('href', window.innerWidth <= 800 ? href + '&scroll=1' : href);
});

// The address shown over a tile opens upwards at the bottom of the window
document.addEventListener('mouseover', function (event) {
    var tile = event.target && event.target.closest ? event.target.closest('.speed-dial-tile') : null;
    if (tile) tile.classList.toggle('is-url-above', tile.getBoundingClientRect().bottom + 100 > window.innerHeight);
});

// Background image, from its entry of the "..." menu at the bottom-right
// (ui_customization_panel.php): the modal of the workspaces' background
// (js/workspace-background.js), for the view's own image.
document.addEventListener('DOMContentLoaded', function () {
    var button = document.getElementById('edgeSpeedDialBackgroundBtn');
    if (!button) return;

    button.addEventListener('click', function () {
        window.openSpeedDialBackgroundModal(document.body.getAttribute('data-workspace') || '');
    });
});

// "Open links in this tab", from the same menu: a choice of this browser, as
// the speed dial is the new tab page of one browser and not of another
document.addEventListener('DOMContentLoaded', function () {
    var entry = document.getElementById('edgeSpeedDialSameTabBtn');
    if (!entry) return;

    entry.setAttribute('aria-checked', window.speedDialSameTab() ? 'true' : 'false');
    entry.addEventListener('click', function () {
        window.speedDialStoreSameTab(!window.speedDialSameTab());
        window.speedDialSyncDisplay();
    });
});

// Several speed dials, as the diary has several journals: "New speed dial" asks
// for a name, and a right-click or a long press on a pill renames or deletes it
// (api/v1/speed-dial/boards.php). The default one has no menu: it cannot change.
document.addEventListener('DOMContentLoaded', function () {
    var bar = document.getElementById('speedDialBoards');
    if (!bar) return;

    var workspace = document.body.getAttribute('data-workspace') || '';
    var menu = null;

    function txt(name) {
        return bar.getAttribute('data-txt-' + name) || '';
    }

    function boardUrl(tag) {
        return 'speed_dial.php?workspace=' + encodeURIComponent(workspace) + (tag ? '&board=' + encodeURIComponent(tag) : '');
    }

    function send(method, fields) {
        fields.workspace = workspace;
        var options = {
            method: method,
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(fields)
        };
        return fetch('api/v1/speed-dial/boards.php', options).then(function (response) {
            return response.json().catch(function () { return {}; });
        }).then(function (result) {
            if (result.success) return result;
            throw new Error(result.code === 'exists' ? txt('exists') : (result.code === 'invalid_name' ? txt('invalid') : txt('error')));
        });
    }

    // Same markup as js/modal-alerts.js, so it matches the app's other dialogs
    function openNameModal(title, value, confirmText, submit) {
        var overlay = document.createElement('div');
        overlay.className = 'alert-modal-overlay show';
        overlay.innerHTML =
            '<div class="alert-modal speed-dial-name-modal">' +
                '<div class="alert-modal-header"><h3 class="alert-modal-title"></h3></div>' +
                '<div class="alert-modal-body">' +
                    '<input type="text" class="speed-dial-name-input" maxlength="50">' +
                    '<p class="speed-dial-name-error" hidden></p>' +
                '</div>' +
                '<div class="alert-modal-footer">' +
                    '<button type="button" class="alert-modal-button secondary"></button>' +
                    '<button type="button" class="alert-modal-button primary"></button>' +
                '</div>' +
            '</div>';
        overlay.querySelector('.alert-modal-title').textContent = title;
        var input = overlay.querySelector('input');
        var error = overlay.querySelector('.speed-dial-name-error');
        var cancel = overlay.querySelector('.secondary');
        var confirm = overlay.querySelector('.primary');
        input.placeholder = txt('placeholder');
        input.value = value;
        cancel.textContent = txt('cancel');
        confirm.textContent = confirmText;
        document.body.appendChild(overlay);

        function close() {
            overlay.remove();
        }

        function go() {
            var name = input.value.trim();
            if (!name) {
                input.focus();
                return;
            }
            if (name === value) {
                close();
                return;
            }
            confirm.disabled = true;
            submit(name).catch(function (err) {
                confirm.disabled = false;
                error.textContent = err.message;
                error.hidden = false;
                input.focus();
            });
        }

        cancel.addEventListener('click', close);
        confirm.addEventListener('click', go);
        overlay.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                go();
            } else if (event.key === 'Escape') {
                event.stopPropagation();
                close();
            }
        });
        input.focus();
        input.select();
    }

    function closeMenu() {
        if (menu) menu.remove();
        menu = null;
    }

    function openMenu(event, pill) {
        closeMenu();
        menu = document.createElement('div');
        menu.className = 'speed-dial-board-menu';
        menu.setAttribute('role', 'menu');
        [
            { label: txt('rename'), icon: 'lucide-pencil', run: function () {
                openNameModal(txt('rename-title'), pill.getAttribute('data-name'), txt('rename'), function (name) {
                    return send('PATCH', { tag: pill.getAttribute('data-tag'), name: name }).then(function (result) {
                        window.location.href = boardUrl(result.tag);
                    });
                });
            } },
            { label: txt('delete'), icon: 'lucide-trash-2', danger: true, run: function () {
                window.modalAlert.confirm(txt('delete-confirm'), pill.getAttribute('data-name'), { danger: true, confirmText: txt('delete') }).then(function (confirmed) {
                    if (!confirmed) return;
                    send('DELETE', { tag: pill.getAttribute('data-tag') }).then(function () {
                        window.location.href = boardUrl('');
                    }).catch(function (err) {
                        window.modalAlert.alert(err.message, 'error');
                    });
                });
            } }
        ].forEach(function (entry) {
            var item = document.createElement('button');
            item.type = 'button';
            item.setAttribute('role', 'menuitem');
            item.className = 'speed-dial-board-menu-item' + (entry.danger ? ' danger' : '');
            item.innerHTML = '<i class="lucide ' + entry.icon + '"></i><span></span>';
            item.querySelector('span').textContent = entry.label;
            item.addEventListener('click', function () {
                closeMenu();
                entry.run();
            });
            menu.appendChild(item);
        });
        document.body.appendChild(menu);
        var rect = menu.getBoundingClientRect();
        menu.style.left = Math.max(8, Math.min(event.clientX, window.innerWidth - rect.width - 8)) + 'px';
        menu.style.top = Math.max(8, Math.min(event.clientY, window.innerHeight - rect.height - 8)) + 'px';
    }

    var newButton = document.getElementById('speedDialNewBtn');
    if (newButton) {
        newButton.addEventListener('click', function () {
            openNameModal(txt('new-title'), '', txt('create'), function (name) {
                return send('POST', { name: name }).then(function (result) {
                    window.location.href = boardUrl(result.tag);
                });
            });
        });
    }

    // Only for the owner of the account
    if (bar.hasAttribute('data-can-edit')) {
        bar.addEventListener('contextmenu', function (event) {
            var pill = event.target.closest ? event.target.closest('.speed-dial-board[data-tag]') : null;
            if (!pill || event.shiftKey) return;
            event.preventDefault();
            openMenu(event, pill);
        });
    }

    document.addEventListener('mousedown', function (event) {
        if (menu && !menu.contains(event.target)) closeMenu();
    }, true);
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') closeMenu();
    }, true);
    window.addEventListener('blur', closeMenu);
    window.addEventListener('resize', closeMenu);
});

// Size of the tiles, or in the list of its icons: the button opens the slider
// of the view shown, which resizes them as it moves and keeps the size in this
// browser, under the key the slider names (speed_dial_tile_size,
// speed_dial_list_icon_size). Both sizes are variables on <html>,
// css/speed-dial.css derives the rest from them.
document.addEventListener('DOMContentLoaded', function () {
    var wrapper = document.getElementById('speedDialSize');
    if (!wrapper) return;

    var button = document.getElementById('speedDialSizeBtn');
    var popover = document.getElementById('speedDialSizePopover');

    function setOpen(open) {
        popover.hidden = !open;
        button.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    button.addEventListener('click', function () {
        setOpen(popover.hidden);
        var shown = popover.querySelector('.speed-dial-size-field:not([hidden]) input');
        if (!popover.hidden && shown) shown.focus();
    });

    popover.querySelectorAll('input[type="range"][data-store]').forEach(function (slider) {
        var value = slider.parentNode.querySelector('.speed-dial-size-value');

        slider.addEventListener('input', function () {
            value.textContent = slider.value;
            document.documentElement.style.setProperty(slider.getAttribute('data-var'), slider.value + 'px');
            if (slider.getAttribute('data-var') === '--speed-dial-list-icon' && window.speedDialLayoutList) window.speedDialLayoutList();
        });

        slider.addEventListener('change', function () {
            window.speedDialStoreSize(slider.getAttribute('data-store'), slider.value);
        });
    });

    document.addEventListener('mousedown', function (event) {
        if (!wrapper.contains(event.target)) setOpen(false);
    }, true);
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !popover.hidden) {
            setOpen(false);
            button.focus();
        }
    }, true);
});

// Colour of a group's label, from its right-click menu, saved straight away in
// the setting speed_dial_label_colors: note id => #rrggbb. Touch
// screens keep their own menu: a long press moves the group. The menu ends
// with "Element visibility", opened on the rows of the labels.
document.addEventListener('DOMContentLoaded', function () {
    var grid = document.getElementById('speedDialGrid');
    var menu = document.getElementById('noteTitleMenu');
    if (!grid || !menu) return;

    var colors = JSON.parse(grid.getAttribute('data-label-colors'));
    var swatches = menu.querySelectorAll('.note-title-menu-swatch');
    var current = null; // the label the menu is open on

    function noteIdOf(label) {
        return label.closest('.speed-dial-group').getAttribute('data-note-id');
    }

    function colorOf(label) {
        return colors[noteIdOf(label)] || '';
    }

    function setColor(label, color) {
        if (color) {
            colors[noteIdOf(label)] = color;
            label.style.setProperty('--speed-dial-label-color', window.poznoteIconColorCss(color));
        } else {
            delete colors[noteIdOf(label)];
            label.style.removeProperty('--speed-dial-label-color');
            if (!label.getAttribute('style')) label.removeAttribute('style');
        }
    }

    function refreshSwatches() {
        var color = current ? colorOf(current) : '';
        swatches.forEach(function (swatch) {
            var on = swatch.getAttribute('data-color') === color;
            swatch.classList.toggle('is-selected', on);
            swatch.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    }

    function closeMenu(restoreFocus) {
        if (menu.hidden) return;
        menu.hidden = true;
        if (restoreFocus && current) current.focus();
        current = null;
    }

    function openMenu(event, label) {
        current = label;
        menu.hidden = false;
        refreshSwatches();

        // A keyboard context menu (Shift+F10, menu key) reports no pointer
        // position: open under the label instead.
        var fromKeyboard = event.clientX === 0 && event.clientY === 0;
        var labelRect = label.getBoundingClientRect();
        var x = fromKeyboard ? labelRect.left : event.clientX;
        var y = fromKeyboard ? labelRect.bottom : event.clientY;
        var padding = 8;
        var rect = menu.getBoundingClientRect();
        var left = x + rect.width > window.innerWidth - padding ? x - rect.width : x;
        var top = y + rect.height > window.innerHeight - padding ? y - rect.height : y;
        menu.style.left = Math.max(padding, Math.min(left, window.innerWidth - rect.width - padding)) + 'px';
        menu.style.top = Math.max(padding, Math.min(top, window.innerHeight - rect.height - padding)) + 'px';

        if (fromKeyboard) (menu.querySelector('.is-selected') || swatches[0]).focus();
    }

    grid.addEventListener('contextmenu', function (event) {
        if (event.shiftKey) return;
        if (window.matchMedia && window.matchMedia('(hover: none)').matches) return;
        var label = event.target.closest && event.target.closest('.speed-dial-group-name');
        if (!label) return;
        event.preventDefault();
        openMenu(event, label);
    });

    // Shown at once, put back when the server refuses it
    swatches.forEach(function (swatch) {
        swatch.addEventListener('click', function () {
            if (!current) return;
            var label = current;
            var before = colorOf(label);
            setColor(label, swatch.getAttribute('data-color'));
            refreshSwatches();

            fetch('api/v1/settings/speed_dial_label_colors', {
                method: 'PUT',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({ value: JSON.stringify(colors) })
            }).then(function (response) {
                return window.readApiJson(response).then(function (data) {
                    if (!response.ok || !data || !data.success) {
                        throw new Error((data && (data.error || data.message)) || ('HTTP ' + response.status));
                    }
                });
            }).catch(function (error) {
                setColor(label, before);
                refreshSwatches();
                window.modalAlert.alert(window.apiErrorMessage(error), 'error');
            });
        });
    });

    // The panel on the "Group titles" row, the label's frame and background
    // just under it (js/icon-sidebar-colors.js)
    var visibilityItem = menu.querySelector('[data-speed-dial-visibility]');
    if (visibilityItem) {
        visibilityItem.addEventListener('click', function () {
            closeMenu(false);
            var contextMenu = window.PoznoteIconContextMenu;
            if (contextMenu && typeof contextMenu.revealKey === 'function') {
                contextMenu.revealKey('panel:speed-dial-group-titles');
            } else {
                window.location.href = 'settings.php?open=ui-customization';
            }
        });
    }

    menu.addEventListener('contextmenu', function (event) { event.preventDefault(); });
    menu.addEventListener('keydown', function (event) {
        if (event.key === 'Tab') {
            // Tabbing cycles inside the menu rather than leaving it open behind the focus
            var items = Array.prototype.slice.call(menu.querySelectorAll('.note-title-menu-swatch, .note-title-menu-item'));
            var next = items.indexOf(document.activeElement) + (event.shiftKey ? -1 : 1);
            event.preventDefault();
            items[(next + items.length) % items.length].focus();
        }
    });

    document.addEventListener('mousedown', function (event) {
        if (!menu.contains(event.target)) closeMenu(false);
    }, true);
    document.addEventListener('scroll', function () { closeMenu(false); }, true);
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') closeMenu(true);
    }, true);
    window.addEventListener('resize', function () { closeMenu(false); });
    window.addEventListener('blur', function () { closeMenu(false); });
});

document.addEventListener('DOMContentLoaded', function () {
    var grid = document.getElementById('speedDialGrid');
    var input = document.getElementById('speedDialFilterInput');
    if (!grid || !input) return;

    var clear = document.getElementById('speedDialFilterClear');
    var noResults = document.getElementById('speedDialNoResults');
    var tiles = grid.querySelectorAll('.speed-dial-tile');
    // What moves: a note, as a tile or as the group of its links
    var items = grid.querySelectorAll('.speed-dial-item');
    var groups = grid.querySelectorAll('.speed-dial-group');
    var workspace = document.body.getAttribute('data-workspace') || '';

    function isFiltered() {
        return input.value.trim() !== '';
    }

    // The list of a page spanning every workspace mixes notes no rank can join
    function tilesReorderable() {
        return workspace !== '' && !isFiltered();
    }

    function applyFilter() {
        var query = input.value.trim().toLowerCase();
        var shown = 0;

        function matches(element) {
            return element.getAttribute('data-filter').toLowerCase().indexOf(query) !== -1;
        }

        tiles.forEach(function (tile) {
            // The name of a group shows all its tiles
            var group = tile.closest('.speed-dial-group');
            var match = matches(tile) || (!!group && matches(group));
            tile.hidden = !match;
            if (match) shown++;
        });
        groups.forEach(function (group) {
            group.querySelectorAll('.speed-dial-group-row').forEach(function (row) {
                row.hidden = !row.querySelector('.speed-dial-tile:not([hidden])');
            });
            group.hidden = !group.querySelector('.speed-dial-tile:not([hidden])');
        });
        grid.classList.toggle('is-filtered', query !== '');
        noResults.hidden = shown > 0;
        window.speedDialLayoutList();
        input.parentNode.classList.toggle('has-value', input.value !== '');
    }

    input.addEventListener('input', applyFilter);
    clear.addEventListener('click', function () {
        input.value = '';
        applyFilter();
        input.focus();
    });

    // --- Moving a tile ------------------------------------------------------
    // Nothing moves while a card is dragged but the copy that follows the
    // pointer (moving the cards live moved far too much, dev 2026-12-15): a
    // bar shows where it will land, above or below a card of the list or a
    // group, left or right of a tile, and the cards slide once when it is let
    // go. In the list, the card takes the column it is dropped in and the
    // other columns do not move. Every empty spot of the list takes a drop:
    // while there is room, an empty column on each side starts a new one,
    // and anywhere else the card goes into the nearest column, under its
    // card just above the pointer. The columns of every card are saved with
    // the order (speed_dial_column).

    var dragged = null;     // the item being moved, by mouse or finger
    var dropTarget = null;  // { item, after } where it lands
    var reducedMotion = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);

    function itemAt(element) {
        var item = element && element.closest ? element.closest('.speed-dial-item') : null;
        return item && item.parentNode === grid ? item : null;
    }

    // Moves done in the DOM, then each card slides from where it was
    function withSlide(change) {
        var before = new Map();
        if (!reducedMotion) {
            items.forEach(function (item) {
                if (!item.hidden) before.set(item, item.getBoundingClientRect());
            });
        }
        change();
        window.speedDialLayoutList();
        before.forEach(function (rect, item) {
            var now = item.getBoundingClientRect();
            var dx = rect.left - now.left;
            var dy = rect.top - now.top;
            if (!dx && !dy) return;
            item.style.transition = 'none';
            item.style.transform = 'translate(' + dx + 'px, ' + dy + 'px)';
            item.getBoundingClientRect();
            item.style.transition = 'transform 160ms ease';
            item.style.transform = '';
        });
    }

    grid.addEventListener('transitionend', function (event) {
        var item = event.target;
        if (event.propertyName === 'transform' && item.classList && item.classList.contains('speed-dial-item')) {
            item.style.removeProperty('transition');
        }
    });

    function isList() {
        return grid.classList.contains('is-list');
    }

    // Above or below a card of the list or a group, left or right of a tile
    function sideOf(item, x, y) {
        var rect = item.getBoundingClientRect();
        if (isList() || item.classList.contains('speed-dial-group')) {
            return y > rect.top + rect.height / 2;
        }
        return x > rect.left + rect.width / 2;
    }

    // In the list's empty space: left or right of the columns, a new column
    // (when its zone is there); elsewhere the nearest column sideways, after
    // its card just above the pointer, or before its first card
    function emptySpotAt(x, y) {
        if (!isList()) return null;
        var shown = Array.prototype.filter.call(items, function (item) { return !item.hidden; });
        if (!shown.length || y < grid.getBoundingClientRect().top - 8) return null;
        var rects = new Map();
        var left = Infinity;
        var right = -Infinity;
        shown.forEach(function (item) {
            var rect = item.getBoundingClientRect();
            rects.set(item, rect);
            left = Math.min(left, rect.left);
            right = Math.max(right, rect.right);
        });
        if (x < left && newColumns.start) return { zone: newColumns.start };
        if (x > right && newColumns.end) return { zone: newColumns.end };
        var slotLeft = null;
        var nearest = Infinity;
        shown.forEach(function (item) {
            var rect = rects.get(item);
            var distance = x < rect.left ? rect.left - x : (x > rect.right ? x - rect.right : 0);
            if (distance < nearest) {
                nearest = distance;
                slotLeft = rect.left;
            }
        });
        var above = null;
        var first = null;
        shown.forEach(function (item) {
            var rect = rects.get(item);
            if (item === dragged || Math.abs(rect.left - slotLeft) > 2) return;
            if (rect.top <= y && (!above || rect.top > rects.get(above).top)) above = item;
            if (!first || rect.top < rects.get(first).top) first = item;
        });
        if (above) return { item: above, after: true };
        return first ? { item: first, after: false } : null;
    }

    function columnOf(item) {
        return parseInt(item.getAttribute('data-layout-column'), 10) || 1;
    }

    // The card next to this one: in the list, the next one of its column
    function neighbourOf(item, after) {
        var node = after ? nextItem(item) : previousItem(item);
        if (isList()) {
            while (node && columnOf(node) !== columnOf(item)) node = after ? nextItem(node) : previousItem(node);
        }
        return node;
    }

    // Where a drop at this point would land, or null when it would change nothing
    function landingAt(element, x, y) {
        if (isLinkDrag()) return linkLandingAt(element, x, y);
        var zone = element && element.closest ? element.closest('.speed-dial-new-column') : null;
        var target = zone && (zone === newColumns.start || zone === newColumns.end) ? { zone: zone } : null;
        var item = target ? null : itemAt(element);
        if (item && item !== dragged) target = { item: item, after: sideOf(item, x, y) };
        if (!target && !item) target = emptySpotAt(x, y);
        if (!target) return null;
        if (target.zone) {
            // Alone in the first or the last column: it is there already
            var alone = !Array.prototype.some.call(items, function (card) {
                return card !== dragged && !card.hidden && columnOf(card) === columnOf(dragged);
            });
            var count = parseInt(grid.getAttribute('data-layout-columns'), 10) || 1;
            var edge = target.zone === newColumns.start ? 1 : count;
            return alone && columnOf(dragged) === edge ? null : target;
        }
        // Right before or right after itself: no move
        return neighbourOf(target.item, target.after) === dragged ? null : target;
    }

    // --- Moving a link of a group -------------------------------------------
    // A link of a group moves on its own, in both views, within its group or
    // into another one (let go out of the groups, it becomes a note): its whole line of the note goes along (the server marks
    // data-movable only on a link alone on its line, data-line being that
    // line). The line takes the shape of the line it lands next to (list item
    // or paragraph), and both notes are written through the API with the
    // version just read, as the + button does.

    function isLinkDrag() {
        return !!dragged && dragged.parentNode !== grid;
    }

    function linkTileAt(element) {
        var tile = element && element.closest ? element.closest('.speed-dial-group .speed-dial-tile[data-line]') : null;
        return tile && grid.contains(tile) ? tile : null;
    }

    function linkLandingAt(element, x, y) {
        var zone = element && element.closest ? element.closest('.speed-dial-new-column') : null;
        if (zone && (zone === newColumns.start || zone === newColumns.end)) return { zone: zone, newNote: true };
        var tile = linkTileAt(element);
        if (tile === dragged) return null;
        var target = null;
        if (tile) {
            var rect = tile.getBoundingClientRect();
            var after = isList() ? y > rect.top + rect.height / 2 : x > rect.left + rect.width / 2;
            target = { item: tile, after: after, link: true };
        } else if (element && element.closest) {
            // The empty end of a row: after its last link; the title: before
            // the group's first link
            var row = element.closest('.speed-dial-group-row');
            var group = element.closest('.speed-dial-group');
            var links = (row || group) ? (row || group).querySelectorAll('.speed-dial-tile[data-line]') : [];
            var candidates = Array.prototype.filter.call(links, function (link) { return link !== dragged; });
            if (row && candidates.length) target = { item: candidates[candidates.length - 1], after: true, link: true };
            else if (group && candidates.length) target = { item: candidates[0], after: false, link: true };
        }
        if (target) {
            var neighbour = target.after ? target.item.nextElementSibling : target.item.previousElementSibling;
            return neighbour === dragged ? null : target;
        }
        // Out of the groups: a note of its own, where a card would land
        var card = itemAt(element);
        if (card) return card.classList.contains('speed-dial-group') ? null : { item: card, after: sideOf(card, x, y), newNote: true };
        var spot = emptySpotAt(x, y);
        if (spot) {
            spot.newNote = true;
            return spot;
        }
        // The tile view's empty space: at the end
        if (isList() || y < grid.getBoundingClientRect().top - 8) return null;
        var last = null;
        Array.prototype.forEach.call(grid.children, function (child) {
            if (child.classList.contains('speed-dial-item') && !child.classList.contains('speed-dial-ghost') && !child.hidden) last = child;
        });
        return last ? { item: last, after: true, newNote: true } : null;
    }

    function linkUrlOf(tile) {
        var link = tile.querySelector('.speed-dial-link[data-url]');
        return link ? link.getAttribute('data-url') : '';
    }

    function noteUrl(noteId) {
        return 'api/v1/notes/' + encodeURIComponent(noteId) + (workspace ? '?workspace=' + encodeURIComponent(workspace) : '');
    }

    function requestNote(noteId, options) {
        return fetch(noteUrl(noteId), Object.assign({ credentials: 'same-origin', headers: { 'Accept': 'application/json' } }, options || {})).then(function (response) {
            return window.readApiJson(response).then(function (data) {
                if (!response.ok || !data || data.success === false) {
                    var error = new Error((data && (data.error || data.message)) || ('HTTP ' + response.status));
                    error.httpStatus = response.status;
                    throw error;
                }
                return data.note || {};
            });
        });
    }

    function writeNote(noteId, lines, version) {
        return requestNote(noteId, {
            method: 'PATCH',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({
                content: lines.map(function (line) { return line.text; }).join('\n'),
                if_version: version,
                content_format: 'markdown'
            })
        });
    }

    var LIST_MARKER = /^(\s*)([-*+]|\d+[.)])\s+/;

    function isBlank(line) {
        return !line || !line.text.trim();
    }

    function linesOf(content) {
        return String(content || '').replace(/\r\n/g, '\n').split('\n').map(function (text, index) {
            return { text: text, orig: index };
        });
    }

    function lineIndex(lines, orig) {
        for (var i = 0; i < lines.length; i++) {
            if (lines[i].orig === orig) return i;
        }
        return -1;
    }

    // Takes the moved line out; a paragraph also gives back one of the blank
    // lines around it
    function takeLine(lines, orig, url) {
        var index = lineIndex(lines, orig);
        if (index < 0 || lines[index].text.indexOf(url) === -1) throw new Error('changed');
        var line = lines[index];
        var count = 1;
        if (!LIST_MARKER.test(line.text) && (index === 0 || isBlank(lines[index - 1])) && isBlank(lines[index + 1])) {
            count = lines[index + 1] ? 2 : 1;
            if (count === 1 && index > 0) index--, count = 2;
        }
        lines.splice(index, count);
        return line;
    }

    // Puts it back next to the target line, in that line's shape
    function putLine(lines, line, orig, url, after) {
        var index = lineIndex(lines, orig);
        if (index < 0 || lines[index].text.indexOf(url) === -1) throw new Error('changed');
        var target = lines[index].text;
        var marker = target.match(LIST_MARKER);
        var own = line.text.match(LIST_MARKER);
        var body = own ? line.text.slice(own[0].length) : line.text.replace(/^\s+/, '');
        var moved = { text: marker ? marker[1] + marker[2] + ' ' + body : body, orig: -1, moved: true };
        var added = [moved];
        if (!marker) {
            // A paragraph of its own, as the links around it
            if (after) {
                added.unshift({ text: '', orig: -1 });
                if (lines[index + 1] && !isBlank(lines[index + 1])) added.push({ text: '', orig: -1 });
            } else {
                added.push({ text: '', orig: -1 });
                if (index > 0 && !isBlank(lines[index - 1])) added.unshift({ text: '', orig: -1 });
            }
        }
        Array.prototype.splice.apply(lines, [after ? index + 1 : index, 0].concat(added));
    }

    // Where each line of the note went: old line -> new line, and the moved one
    function lineMap(lines) {
        var map = {};
        var moved = -1;
        lines.forEach(function (line, index) {
            if (line.moved) moved = index;
            else if (line.orig >= 0) map[line.orig] = index;
        });
        return { map: map, moved: moved };
    }

    function moveLinkLines(fromId, toId, fromLine, toLine, fromUrl, toUrl, after, attempt) {
        var same = fromId === toId;
        return Promise.all([requestNote(fromId), same ? null : requestNote(toId)]).then(function (notes) {
            var source = linesOf(notes[0].content);
            var target = same ? source : linesOf(notes[1].content);
            var line = takeLine(source, fromLine, fromUrl);
            putLine(target, line, toLine, toUrl, after);
            var result = {};
            result[fromId] = lineMap(source);
            result[toId] = lineMap(target);
            if (same) return writeNote(fromId, source, notes[0].version).then(function () { return result; });
            // The link added before it is taken away: a failure in between
            // leaves it twice, never nowhere
            return writeNote(toId, target, notes[1].version).then(function () {
                return writeNote(fromId, source, notes[0].version).catch(function (error) {
                    error.halfDone = true;
                    throw error;
                });
            }).then(function () { return result; });
        }).catch(function (error) {
            // Changed between the read and the write: read again, once
            if (error.httpStatus === 409 && !error.halfDone && attempt < 1) {
                return moveLinkLines(fromId, toId, fromLine, toLine, fromUrl, toUrl, after, attempt + 1);
            }
            throw error;
        });
    }

    function moveLink(tile, target) {
        var fromGroup = tile.closest('.speed-dial-group');
        var toGroup = target.item.closest('.speed-dial-group');
        var fromId = fromGroup.getAttribute('data-note-id');
        var toId = toGroup.getAttribute('data-note-id');
        var fromRow = tile.parentNode;
        var next = tile.nextSibling;
        var fromLine = parseInt(tile.getAttribute('data-line'), 10);
        var toLine = parseInt(target.item.getAttribute('data-line'), 10);
        target.item.parentNode.insertBefore(tile, target.after ? target.item.nextSibling : target.item);

        moveLinkLines(fromId, toId, fromLine, toLine, linkUrlOf(tile), linkUrlOf(target.item), target.after, 0).then(function (result) {
            // The notes written count as changed: their place is kept
            return postOrder({ note_id: parseInt(fromId, 10) }).catch(function () { /* the links moved all the same */ }).then(function () {
                return result;
            });
        }).then(function (result) {
            (fromId === toId ? [fromId] : [fromId, toId]).forEach(function (noteId) {
                grid.querySelectorAll('.speed-dial-group[data-note-id="' + noteId + '"] .speed-dial-tile[data-line]').forEach(function (link) {
                    if (link === tile) return;
                    var line = result[noteId].map[link.getAttribute('data-line')];
                    if (line !== undefined) link.setAttribute('data-line', String(line));
                });
            });
            tile.setAttribute('data-line', String(result[toId].moved));
            // A group left with one link, or an empty row, is drawn otherwise
            if (!fromRow.querySelector('.speed-dial-tile') || fromGroup.querySelectorAll('.speed-dial-tile').length < 2) {
                window.location.reload();
            }
        }).catch(function (error) {
            if (error.halfDone) {
                window.location.reload();
                return;
            }
            fromRow.insertBefore(tile, next && next.parentNode === fromRow ? next : null);
            var message = grid.getAttribute('data-txt-reorder-error');
            var detail = error.message === 'changed' ? grid.getAttribute('data-txt-link-changed') : (error && window.apiErrorMessage(error));
            window.modalAlert.alert(detail ? message + ' ' + detail : message, 'error');
        });
    }

    // A link let go out of the groups becomes a note of its own, named after
    // it, in the folder of the note it leaves, placed where it was dropped:
    // the new note is written first, then the link taken out of its note,
    // then the new note put in its place (and its column in the list). The
    // page is then drawn again, the new tile with its icon.
    // The notes in the order the page shows them, which a rank is taken from:
    // the cards never placed follow their last change, which writing a link
    // into a note would otherwise turn into a new place
    function visibleOrder() {
        return Array.prototype.filter.call(grid.children, function (child) {
            return child.classList.contains('speed-dial-item') && !child.classList.contains('speed-dial-ghost');
        }).map(function (card) { return parseInt(card.getAttribute('data-note-id'), 10); });
    }

    function postOrder(body) {
        body.scope = 'speed_dial';
        body.workspace = workspace;
        body.board = document.body.getAttribute('data-board') || '';
        body.visible_order = visibleOrder();
        return fetch('api/v1/notes/reorder', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(body)
        }).then(function (response) {
            return window.readApiJson(response).then(function (data) {
                if (!response.ok || !data || !data.success) {
                    throw new Error((data && (data.error || data.message)) || ('HTTP ' + response.status));
                }
            });
        });
    }

    // For js/speed-dial-icon.js, which rewrites the line of a link too
    window.PoznoteSpeedDialNotes = {
        read: requestNote,
        write: writeNote,
        linesOf: linesOf,
        // The note written counts as changed: its place is kept
        keepPlace: function (noteId) {
            return workspace ? postOrder({ note_id: parseInt(noteId, 10) }) : Promise.resolve();
        }
    };

    function newNotePlacement(target) {
        var cards = Array.prototype.filter.call(grid.children, function (child) {
            return child.classList.contains('speed-dial-item') && !child.classList.contains('speed-dial-ghost');
        });
        var count = parseInt(grid.getAttribute('data-layout-columns'), 10) || 1;
        if (target.zone) {
            var start = target.zone.getAttribute('data-side') === 'start';
            var edge = start ? cards[0] : cards[cards.length - 1];
            return { targetId: edge ? edge.getAttribute('data-note-id') : null, position: start ? 'before' : 'after', column: start ? 0 : count + 1 };
        }
        return { targetId: target.item.getAttribute('data-note-id'), position: target.after ? 'after' : 'before', column: columnOf(target.item) };
    }

    // Every card's column with the new note's, numbered from 1 without gaps
    function columnsWith(noteId, column) {
        var columns = {};
        var values = [];
        items.forEach(function (card) {
            columns[card.getAttribute('data-note-id')] = columnOf(card);
        });
        columns[noteId] = column;
        Object.keys(columns).forEach(function (id) {
            if (values.indexOf(columns[id]) === -1) values.push(columns[id]);
        });
        values.sort(function (a, b) { return a - b; });
        Object.keys(columns).forEach(function (id) {
            columns[id] = values.indexOf(columns[id]) + 1;
        });
        return columns;
    }

    function linkToNewNote(tile, target) {
        var fromId = tile.closest('.speed-dial-group').getAttribute('data-note-id');
        var fromLine = parseInt(tile.getAttribute('data-line'), 10);
        var label = (tile.querySelector('.speed-dial-label') || {}).textContent || '';
        var place = newNotePlacement(target);
        var list = isList();
        var created = null;
        tile.classList.add('is-dragging');

        requestNote(fromId).then(function (note) {
            var lines = linesOf(note.content);
            var line = takeLine(lines, fromLine, linkUrlOf(tile));
            var own = line.text.match(LIST_MARKER);
            var body = own ? line.text.slice(own[0].length) : line.text.trim();
            return fetch('api/v1/notes', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({
                    heading: label.trim(),
                    content: body + '\n',
                    type: 'markdown',
                    tags: document.body.getAttribute('data-board') || 'speed-dial',
                    workspace: workspace,
                    folder_id: note.folder_id || undefined
                })
            }).then(function (response) {
                return window.readApiJson(response).then(function (data) {
                    if (!response.ok || !data || !data.note) throw new Error((data && (data.error || data.message)) || ('HTTP ' + response.status));
                    created = data.note.id;
                    return writeNote(fromId, lines, note.version);
                });
            });
        }).then(function () {
            var body = { note_id: created };
            if (place.targetId) {
                body.target_note_id = parseInt(place.targetId, 10);
                body.position = place.position;
            }
            if (list) body.columns = columnsWith(created, place.column);
            return postOrder(body);
        }).then(function () {
            window.location.reload();
        }).catch(function (error) {
            // The new note is there: what the server holds is drawn again
            if (created) {
                window.location.reload();
                return;
            }
            tile.classList.remove('is-dragging');
            var message = grid.getAttribute('data-txt-reorder-error');
            var detail = error.message === 'changed' ? grid.getAttribute('data-txt-link-changed') : (error && window.apiErrorMessage(error));
            window.modalAlert.alert(detail ? message + ' ' + detail : message, 'error');
        });
    }

    function markOf(target, on) {
        if (!target) return;
        if (target.zone) target.zone.classList.toggle('is-target', on);
        else if (on) target.item.classList.add(target.after ? 'drop-after' : 'drop-before');
        else target.item.classList.remove('drop-before', 'drop-after');
    }

    function aimAt(target) {
        if (!dragged) return;
        if (dropTarget && target && dropTarget.item === target.item && dropTarget.zone === target.zone && dropTarget.after === target.after) return;
        markOf(dropTarget, false);
        dropTarget = target;
        markOf(dropTarget, true);
    }

    // Empty columns left of the list's first one and right of its last one,
    // while one more fits: a card dropped on either starts a new column
    var newColumns = { start: null, end: null };

    function showNewColumns() {
        var count = parseInt(grid.getAttribute('data-layout-columns'), 10) || 0;
        var fit = parseInt(grid.getAttribute('data-layout-fit'), 10) || 1;
        var max = parseInt(grid.getAttribute('data-max-columns'), 10) || 12;
        if (!isList() || !count || count >= fit || count >= max) return;
        var gridRect = grid.getBoundingClientRect();
        var first = Infinity;
        var last = -Infinity;
        var width = 0;
        items.forEach(function (item) {
            if (item.hidden) return;
            var rect = item.getBoundingClientRect();
            first = Math.min(first, rect.left);
            last = Math.max(last, rect.right);
            // A column's width: a spread group covers several
            if (!item.classList.contains('is-split')) width = Math.max(width, rect.width);
        });
        if (!width) width = 280;
        var gap = parseFloat(getComputedStyle(grid).getPropertyValue('--speed-dial-list-gap')) || 16;
        function zone(side, left, zoneWidth) {
            if (zoneWidth < 100) return null;
            var element = document.createElement('div');
            element.className = 'speed-dial-new-column';
            element.setAttribute('data-side', side);
            element.textContent = grid.getAttribute('data-txt-new-column') || 'New column';
            element.style.left = (left - gridRect.left) + 'px';
            element.style.width = zoneWidth + 'px';
            element.style.height = Math.max(120, gridRect.height) + 'px';
            grid.appendChild(element);
            return element;
        }
        var startWidth = Math.min(width, first - gap - gridRect.left);
        newColumns.start = zone('start', first - gap - startWidth, startWidth);
        newColumns.end = zone('end', last + gap, Math.min(width, gridRect.right - last - gap));
        // A spread group filling the room up to the edge: the zone covers its
        // right end, the group then narrowing to make the column room
        if (!newColumns.end && grid.querySelector('.speed-dial-group.is-split:not([hidden])')) {
            newColumns.end = zone('end', last - width, width);
            if (newColumns.end) newColumns.end.classList.add('is-over');
        }
    }

    function beginDrag(item) {
        dragged = item;
        dropTarget = null;
        grid.classList.add('is-reordering');
        document.documentElement.classList.add('speed-dial-dragging');
        showNewColumns();
    }

    // A link of a group alone on its line moves on its own
    function movableLinkAt(element) {
        var tile = element.closest ? element.closest('.speed-dial-group .speed-dial-tile[data-movable]') : null;
        return tile && grid.contains(tile) ? tile : null;
    }

    function previousItem(item) {
        var node = item.previousElementSibling;
        while (node && !node.classList.contains('speed-dial-item')) node = node.previousElementSibling;
        return node;
    }

    function nextItem(item) {
        var node = item.nextElementSibling;
        while (node && !node.classList.contains('speed-dial-item')) node = node.nextElementSibling;
        return node;
    }

    function putBack(item, next, columns) {
        withSlide(function () {
            grid.insertBefore(item, next && next.parentNode === grid ? next : null);
            if (columns) {
                columns.forEach(function (value, card) {
                    card.setAttribute('data-column', value);
                });
            }
        });
    }

    // The columns of the list after a drop: each card keeps the one it was
    // shown in, the dropped card takes its own, numbered from 1 without gaps
    function placeColumns(item, column) {
        var columns = {};
        var values = [];
        items.forEach(function (card) {
            var value = card === item ? column : columnOf(card);
            columns[card.getAttribute('data-note-id')] = value;
            if (values.indexOf(value) === -1) values.push(value);
        });
        values.sort(function (a, b) { return a - b; });
        items.forEach(function (card) {
            var id = card.getAttribute('data-note-id');
            columns[id] = values.indexOf(columns[id]) + 1;
            card.setAttribute('data-column', String(columns[id]));
        });
        return columns;
    }

    // Saves the place the card was let go at, next to the card before it or,
    // first in the grid, the one after it, and in the list the columns. On
    // failure it goes back.
    function save(item, backTo, columns, oldColumns) {
        var previous = previousItem(item);
        var target = previous || nextItem(item);
        if (!target) return;

        fetch('api/v1/notes/reorder', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({
                scope: 'speed_dial',
                note_id: parseInt(item.getAttribute('data-note-id'), 10),
                target_note_id: parseInt(target.getAttribute('data-note-id'), 10),
                position: previous ? 'after' : 'before',
                columns: columns || undefined,
                visible_order: visibleOrder(),
                workspace: workspace,
                board: document.body.getAttribute('data-board') || ''
            })
        }).then(function (response) {
            return window.readApiJson(response).then(function (data) {
                if (!response.ok || !data || !data.success) {
                    throw new Error((data && (data.error || data.message)) || ('HTTP ' + response.status));
                }
            });
        }).catch(function (error) {
            putBack(item, backTo, oldColumns);
            var detail = error && window.apiErrorMessage(error);
            var message = grid.getAttribute('data-txt-reorder-error');
            window.modalAlert.alert(detail ? message + ' ' + detail : message, 'error');
        });
    }

    // Let go where the bar shows: moved there, then saved. Elsewhere, or
    // Escape: nothing changes.
    function endDrag(keep) {
        var item = dragged;
        var target = dropTarget;
        dragged = null;
        dropTarget = null;
        grid.classList.remove('is-reordering');
        document.documentElement.classList.remove('speed-dial-dragging');
        markOf(target, false);
        [newColumns.start, newColumns.end].forEach(function (zone) { if (zone) zone.remove(); });
        newColumns = { start: null, end: null };
        if (!item) return;
        item.classList.remove('is-dragging');
        if (!keep || !target) return;
        if (target.link) {
            moveLink(item, target);
            return;
        }
        if (target.newNote) {
            linkToNewNote(item, target);
            return;
        }
        var next = item.nextSibling;
        var list = isList();
        var oldColumns = new Map();
        items.forEach(function (card) { oldColumns.set(card, card.getAttribute('data-column') || '0'); });
        var columns = null;
        var startZone = !!target.zone && target.zone.getAttribute('data-side') === 'start';
        withSlide(function () {
            if (target.zone) {
                // First or last in the order, next to the card now first or
                // last in the grid
                var cards = Array.prototype.filter.call(grid.children, function (card) {
                    return card !== item && card.classList.contains('speed-dial-item');
                });
                if (startZone) grid.insertBefore(item, cards[0] || null);
                else grid.insertBefore(item, cards.length ? cards[cards.length - 1].nextSibling : null);
            } else {
                grid.insertBefore(item, target.after ? target.item.nextSibling : target.item);
            }
            if (list) {
                var count = parseInt(grid.getAttribute('data-layout-columns'), 10) || 1;
                columns = placeColumns(item, target.zone ? (startZone ? 0 : count + 1) : columnOf(target.item));
            }
        });
        save(item, next, columns, oldColumns);
    }

    // A copy of the card follows the pointer or the finger. Not the browser's
    // own drag and drop for the mouse: Chromium lost its drop now and then,
    // and the same code then serves the mouse and the finger.

    var LONG_PRESS_MS = 450;
    // How far the finger may wander before a press counts as a scroll, and
    // how far a held tile must move before it is dragged
    var TOUCH_SLOP = 8;
    // How far the mouse moves before a press picks the card up
    var MOUSE_SLOP = 5;
    var press = null; // the mouse button or the finger down on a card
    var swallowClick = false;

    function activatePress() {
        if (!press || press.active) return;
        clearTimeout(press.timer);
        press.active = true;
        if (navigator.vibrate) {
            try { navigator.vibrate(10); } catch (error) { /* not allowed */ }
        }
    }

    function startGhostDrag() {
        var rect = press.tile.getBoundingClientRect();
        var ghost = press.tile.cloneNode(true);
        ghost.classList.add('speed-dial-ghost');
        ghost.style.left = rect.left + 'px';
        ghost.style.top = rect.top + 'px';
        ghost.style.width = rect.width + 'px';
        ghost.style.height = rect.height + 'px';
        ghost.style.removeProperty('grid-row-end');
        // In the grid, which the look of a list card depends on; fixed, so
        // out of its layout
        grid.appendChild(ghost);
        beginDrag(press.tile);
        press.tile.classList.add('is-dragging');
        press.ghost = ghost;
        press.frame = requestAnimationFrame(autoScroll);
    }

    function updateTarget() {
        aimAt(landingAt(document.elementFromPoint(press.x, press.y), press.x, press.y));
    }

    // Scrolls the page while the finger holds a tile near the top or the
    // bottom of the screen, faster closer to the edge
    function autoScroll() {
        if (!press || !press.ghost) return;
        var edge = 64;
        var speed = 0;
        if (press.y < edge) {
            speed = -Math.ceil((edge - press.y) / 5);
        } else if (press.y > window.innerHeight - edge) {
            speed = Math.ceil((press.y - (window.innerHeight - edge)) / 5);
        }
        if (speed) {
            var scroller = document.scrollingElement || document.documentElement;
            var before = scroller.scrollTop;
            scroller.scrollTop = before + speed;
            if (scroller.scrollTop !== before) updateTarget();
        }
        press.frame = requestAnimationFrame(autoScroll);
    }

    function finishPress(drop) {
        var ended = press;
        press = null;
        if (!ended) return null;
        clearTimeout(ended.timer);
        if (ended.mouse) {
            document.removeEventListener('mousemove', onMouseMove, true);
            document.removeEventListener('mouseup', onMouseUp, true);
            document.removeEventListener('keydown', onDragKey, true);
        }
        if (ended.ghost) {
            cancelAnimationFrame(ended.frame);
            ended.ghost.remove();
            endDrag(drop);
        }
        return ended;
    }

    // Mouse

    function moveGhost(event) {
        press.x = event.clientX;
        press.y = event.clientY;
        press.ghost.style.transform = 'translate(' + (press.x - press.startX) + 'px, ' + (press.y - press.startY) + 'px)';
        updateTarget();
    }

    function onMouseMove(event) {
        if (!press || !press.mouse) return;
        if (!press.ghost) {
            if (Math.abs(event.clientX - press.startX) <= MOUSE_SLOP && Math.abs(event.clientY - press.startY) <= MOUSE_SLOP) return;
            startGhostDrag();
        }
        event.preventDefault();
        moveGhost(event);
    }

    function onMouseUp() {
        if (!press || !press.mouse) return;
        // A card was carried: the click that follows the release is not a click on it
        if (press.ghost) {
            swallowClick = true;
            setTimeout(function () { swallowClick = false; }, 0);
        }
        finishPress(true);
    }

    function onDragKey(event) {
        if (event.key !== 'Escape' || !press || !press.ghost) return;
        event.preventDefault();
        event.stopPropagation();
        finishPress(false);
    }

    grid.addEventListener('mousedown', function (event) {
        if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        // A finger has its long press; its emulated mouse events are not a drag
        if (event.sourceCapabilities && event.sourceCapabilities.firesTouchEvents) return;
        var tile = movableLinkAt(event.target) || itemAt(event.target);
        if (!tile || event.target.closest('.speed-dial-edit, .speed-dial-add, .speed-dial-collapse, .speed-dial-split') || !tilesReorderable()) return;
        finishPress(false);
        // No text selection, which the move would otherwise extend; the
        // click that follows a press without a move still opens the link
        event.preventDefault();
        press = {
            tile: tile,
            mouse: true,
            startX: event.clientX,
            startY: event.clientY,
            x: event.clientX,
            y: event.clientY,
            active: true,
            ghost: null,
            frame: 0,
            timer: 0
        };
        document.addEventListener('mousemove', onMouseMove, true);
        document.addEventListener('mouseup', onMouseUp, true);
        document.addEventListener('keydown', onDragKey, true);
    });

    grid.addEventListener('click', function (event) {
        if (!swallowClick) return;
        swallowClick = false;
        event.preventDefault();
        event.stopPropagation();
    }, true);

    window.addEventListener('blur', function () {
        if (press && press.mouse) finishPress(false);
    });

    // Touch

    grid.addEventListener('touchstart', function (event) {
        finishPress(false);
        if (event.touches.length !== 1 || !event.target.closest) return;
        var tile = movableLinkAt(event.target) || itemAt(event.target);
        if (!tile || event.target.closest('.speed-dial-edit, .speed-dial-add, .speed-dial-collapse, .speed-dial-split') || !tilesReorderable()) return;
        var touch = event.touches[0];
        press = {
            tile: tile,
            startX: touch.clientX,
            startY: touch.clientY,
            x: touch.clientX,
            y: touch.clientY,
            active: false,
            ghost: null,
            frame: 0,
            timer: setTimeout(activatePress, LONG_PRESS_MS)
        };
    }, { passive: true });

    grid.addEventListener('touchmove', function (event) {
        if (!press || !event.touches.length) return;
        press.x = event.touches[0].clientX;
        press.y = event.touches[0].clientY;
        var moved = Math.abs(press.x - press.startX) > TOUCH_SLOP || Math.abs(press.y - press.startY) > TOUCH_SLOP;

        if (!press.active) {
            // Moving before the long press is a scroll, and so is any move
            // the browser no longer lets us cancel
            if (moved || !event.cancelable) finishPress(false);
            return;
        }
        // Held: the finger now moves the tile instead of the page
        if (event.cancelable) event.preventDefault();
        if (!press.ghost) {
            if (!moved) return;
            startGhostDrag();
        }
        press.ghost.style.transform = 'translate(' + (press.x - press.startX) + 'px, ' + (press.y - press.startY) + 'px)';
        updateTarget();
    }, { passive: false });

    grid.addEventListener('touchend', function (event) {
        var ended = finishPress(true);
        // The long press already acted: no click must follow the link
        if (ended && ended.active && event.cancelable) event.preventDefault();
    });

    grid.addEventListener('touchcancel', function () {
        finishPress(false);
    });

    // Android fires it for a long press, possibly ahead of the timer: the
    // press goes on, without the browser's link menu
    grid.addEventListener('contextmenu', function (event) {
        if (!press) return;
        event.preventDefault();
        activatePress();
    });
});

// The start page address of the help is written relative in the page and
// made absolute here: in the modal, and on the page while it is empty
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.speed-dial-help-url[data-path]').forEach(function (url) {
        try {
            url.textContent = new URL(url.getAttribute('data-path'), window.location.href).href;
        } catch (e) { /* keep the relative address */ }
    });
});

// The example of the help: the tile view or the list view
document.addEventListener('click', function (event) {
    var button = event.target.closest ? event.target.closest('.speed-dial-help-example-switch button[data-example]') : null;
    if (!button) return;
    var examples = button.closest('.speed-dial-help-examples');
    var shown = button.getAttribute('data-example');
    examples.querySelectorAll('.speed-dial-help-example').forEach(function (image) {
        image.hidden = image.getAttribute('data-example') !== shown;
    });
    examples.querySelectorAll('.speed-dial-help-example-switch button').forEach(function (other) {
        var on = other === button;
        other.classList.toggle('is-active', on);
        other.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
});

// Help button of the toolbar: what the page is and how to fill it, in a modal
document.addEventListener('DOMContentLoaded', function () {
    var button = document.getElementById('speedDialHelpBtn');
    var modal = document.getElementById('speedDialHelpModal');
    if (!button || !modal) return;
    var closeButton = document.getElementById('speedDialHelpClose');

    function isOpen() {
        return modal.style.display === 'flex';
    }

    function open() {
        modal.style.display = 'flex';
        modal.scrollTop = 0;
        var body = modal.querySelector('.speed-dial-help-body');
        if (body) body.scrollTop = 0;
        // Taller than a phone screen: it opens on its first line, not on the button
        if (closeButton) closeButton.focus({ preventScroll: true });
    }

    function close() {
        modal.style.display = 'none';
        button.focus();
    }

    button.addEventListener('click', open);
    if (closeButton) closeButton.addEventListener('click', close);

    // A press that starts on the backdrop and ends there closes it, not a text
    // selection dragged out of the modal
    var pressedOnBackdrop = false;
    modal.addEventListener('mousedown', function (event) {
        pressedOnBackdrop = event.target === modal;
    });
    modal.addEventListener('click', function (event) {
        if (event.target === modal && pressedOnBackdrop) close();
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && isOpen()) close();
    });
});
