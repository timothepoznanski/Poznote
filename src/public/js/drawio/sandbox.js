// Runs inside drawio_sandbox.php, the sandboxed frame that draws draw.io
// diagrams for js/drawio-preview.js (discussion #1849).
//
// The frame has an opaque origin (sandbox="allow-scripts", no
// allow-same-origin): it cannot read Poznote's cookies, storage or DOM, and
// its Content-Security-Policy refuses every network request but the scripts
// of this folder. It never reads a file itself: the page sends the diagram's
// XML by postMessage and gets back an SVG (render) or shows the diagram
// itself (view, the enlarged viewer).
//
// This file loads BEFORE the draw.io viewer (viewer-static.min.js): the paths
// below must be set first, or the viewer points them at viewer.diagrams.net.
(function () {
    'use strict';

    // Nothing is fetched from these: the CSP blocks them, and a stencil set
    // the viewer would load from STENCIL_PATH is read from stencils.min.js
    var NOWHERE = '/drawio-offline';
    ['PROXY_URL', 'STYLE_PATH', 'SHAPES_PATH', 'STENCIL_PATH', 'DRAW_MATH_URL',
        'GRAPH_IMAGE_PATH', 'mxImageBasePath', 'mxBasePath'].forEach(function (key) {
        window[key] = NOWHERE;
    });
    window.mxLoadResources = false;
    window.mxLoadStylesheets = false;
    // The shape images (img/lib/: Azure, IBM, SAP...) are vendored next to the
    // viewer; a style names them "img/lib/...", the viewer prefixes this base
    var IMAGE_BASE = new URL('js/drawio', location.href).href;
    window.DRAWIO_BASE_URL = IMAGE_BASE;

    var MAX_XML_CHARS = 20 * 1024 * 1024;
    // Height kept free at the top of the enlarged viewer for the toolbar the
    // page draws over the frame (16px from the edge, 42px tall)
    var TOOLBAR_SPACE = 72;
    var parentOrigin = null;
    var viewer = null; // the enlarged viewer (mode view)

    function reply(message) {
        if (parentOrigin) window.parent.postMessage(message, parentOrigin);
    }

    // --- Stencils ---------------------------------------------------------
    // The shapes of the "More shapes" libraries (AWS, Azure, Cisco, BPMN...)
    // are stencil sets the viewer loads on demand. stencils.min.js holds them
    // all (~4 MB), so it is only loaded when a diagram asked for one that the
    // viewer does not have: the first draw marks it, and the diagram is drawn
    // again once the bundle is in.
    var stencilMissed = false;
    var stencilsPromise = null;

    function installStencilStub() {
        // Instead of a synchronous request the CSP would refuse
        mxStencilRegistry.loadStencil = function (filename, fn) {
            stencilMissed = true;
            if (fn != null) {
                window.setTimeout(function () { fn(null); }, 0);
                return undefined;
            }
            return null;
        };
    }

    function loadStencils() {
        if (!stencilsPromise) {
            stencilsPromise = new Promise(function (resolve) {
                var script = document.createElement('script');
                script.src = document.documentElement.getAttribute('data-stencils') || 'js/drawio/stencils.min.js';
                script.onload = function () { resolve(true); };
                script.onerror = function () { resolve(false); };
                document.head.appendChild(script);
            }).then(function (loaded) {
                // Let the viewer look again at the sets it gave up on
                mxStencilRegistry.packages = [];
                mxStencilRegistry.filesLoaded = {};
                return loaded;
            });
        }
        return stencilsPromise;
    }

    // --- Drawing ----------------------------------------------------------

    function parseDiagram(xml) {
        if (typeof xml !== 'string' || xml === '' || xml.length > MAX_XML_CHARS) {
            throw new Error('invalid');
        }
        var doc = mxUtils.parseXml(xml);
        var root = doc && doc.documentElement;
        if (!root || root.nodeName === 'parsererror' || doc.getElementsByTagName('parsererror').length) {
            throw new Error('invalid');
        }
        if (root.nodeName !== 'mxfile' && root.nodeName !== 'mxGraphModel') {
            throw new Error('invalid');
        }
        return root;
    }

    function createViewer(container, root, config) {
        return new GraphViewer(container, root, Object.assign({
            toolbar: null,
            nav: false,
            lightbox: false,
            edit: null,
            resize: false,
            'check-visible-state': false,
            'dark-mode': false,
            'show-link-icons': false,
            'show-tooltip-icons': false,
            'show-note-icons': false
        }, config || {}));
    }

    function drawSvg(root) {
        var container = document.createElement('div');
        container.style.cssText = 'position:absolute;left:-100000px;top:0;width:1000px;height:800px;overflow:hidden;';
        document.body.appendChild(container);
        try {
            var tmp = createViewer(container, root, {});
            var graph = tmp.graph;
            if (!graph || graph.getModel().getChildCount(graph.getModel().getRoot()) === 0) {
                throw new Error('empty');
            }
            var bounds = graph.getGraphBounds();
            if (!bounds || bounds.width <= 0 || bounds.height <= 0) {
                throw new Error('empty');
            }
            // White sheet like the editor's, links not followed in a picture
            var svg = graph.getSvg('#ffffff', 1, 8, false, null, true, true, null, null, false,
                false, 'light', null, null, false, true);
            return inlineImages(svg).then(function () {
                return {
                    svg: mxUtils.getXml(svg),
                    pages: tmp.diagrams ? tmp.diagrams.length : 1
                };
            });
        } finally {
            container.parentNode && container.parentNode.removeChild(container);
        }
    }

    // An SVG shown as an <img> loads nothing: the vendored shape images go
    // into it as data: URLs. Any other address (a picture on the web) is left
    // as it is, so the tile simply does not show it.
    var imageData = new Map(); // url -> Promise<data URL | null>

    function imageAsData(url) {
        if (!imageData.has(url)) {
            imageData.set(url, fetch(url).then(function (response) {
                if (!response.ok) return null;
                return response.blob();
            }).then(function (blob) {
                if (!blob || !/^image\/(svg\+xml|png)$/.test(blob.type)) return null;
                return new Promise(function (resolve) {
                    var reader = new FileReader();
                    reader.onload = function () { resolve(String(reader.result || '')); };
                    reader.onerror = function () { resolve(null); };
                    reader.readAsDataURL(blob);
                });
            }).catch(function () { return null; }));
        }
        return imageData.get(url);
    }

    function inlineImages(svg) {
        var XLINK = 'http://www.w3.org/1999/xlink';
        var prefix = IMAGE_BASE + '/';
        var jobs = Array.prototype.map.call(svg.getElementsByTagName('image'), function (image) {
            var href = image.getAttributeNS(XLINK, 'href') || image.getAttribute('href') || '';
            if (href.indexOf(prefix) !== 0) return null;
            return imageAsData(href).then(function (data) {
                if (!data) return;
                if (image.hasAttributeNS(XLINK, 'href')) image.setAttributeNS(XLINK, 'xlink:href', data);
                if (image.hasAttribute('href')) image.setAttribute('href', data);
            });
        });
        return Promise.all(jobs);
    }

    function render(xml) {
        var root = parseDiagram(xml);
        stencilMissed = false;
        var result = drawSvg(root);
        if (!stencilMissed) return result;
        return loadStencils().then(function (loaded) {
            return loaded ? drawSvg(parseDiagram(xml)) : result;
        });
    }

    // --- Enlarged viewer --------------------------------------------------

    function pageState() {
        return {
            type: 'state',
            page: viewer ? viewer.currentPage : 0,
            pages: viewer && viewer.diagrams ? viewer.diagrams.length : 1
        };
    }

    function fit() {
        if (!viewer) return;
        var graph = viewer.graph;
        var container = graph.container;
        // The viewer gives its container the diagram's height on each page
        // change; the frame is the stage here
        container.style.width = '100%';
        container.style.height = '100%';
        var host = document.getElementById('drawio-view');
        var width = host.clientWidth;
        var height = host.clientHeight;
        var bounds = graph.getGraphBounds();
        if (bounds.width <= 0 || bounds.height <= 0) return;
        var view = graph.view;
        var margin = 24;
        // The page's toolbar floats over the top of the frame
        var top = TOOLBAR_SPACE;
        var scale = view.scale * Math.min(
            (width - 2 * margin) / bounds.width,
            (height - top - margin) / bounds.height,
            1 / view.scale // never above 100% on open
        );
        scale = Math.max(scale, 0.05);
        view.scaleAndTranslate(scale, 0, 0);
        bounds = graph.getGraphBounds();
        view.setTranslate(
            view.translate.x + (width - bounds.width) / 2 / scale - bounds.x / scale,
            view.translate.y + (top + (height - top - margin - bounds.height) / 2) / scale - bounds.y / scale
        );
    }

    function showViewer(root) {
        var host = document.getElementById('drawio-view');
        host.textContent = '';
        var container = document.createElement('div');
        container.className = 'drawio-view-graph';
        host.appendChild(container);
        viewer = createViewer(container, root, { 'auto-fit': false, center: false });
        var graph = viewer.graph;
        container.style.width = '100%';
        container.style.height = '100%';
        container.style.overflow = 'hidden';
        container.style.cursor = 'grab';

        // Drag pans, the wheel zooms around the pointer
        graph.setPanning(true);
        graph.panningHandler.useLeftButtonForPanning = true;
        graph.panningHandler.ignoreCell = true;
        graph.panningHandler.usePopupTrigger = false;
        graph.setTooltips(false);

        mxEvent.addMouseWheelListener(function (evt, up) {
            if (!mxUtils.isAncestorNode(container, mxEvent.getSource(evt))) return;
            var factor = up ? 1.2 : 1 / 1.2;
            zoomAt(factor, evt.clientX, evt.clientY);
            mxEvent.consume(evt);
        }, container);

        // Fired before the viewer lays the new page out: fit once it has
        viewer.addListener('graphChanged', function () {
            window.requestAnimationFrame(function () {
                fit();
                reply(pageState());
            });
        });
        fit();
        reply(pageState());
    }

    function zoomAt(factor, clientX, clientY) {
        if (!viewer) return;
        var graph = viewer.graph;
        var view = graph.view;
        var rect = graph.container.getBoundingClientRect();
        var x = (clientX != null ? clientX : rect.left + rect.width / 2) - rect.left;
        var y = (clientY != null ? clientY : rect.top + rect.height / 2) - rect.top;
        var scale = Math.min(Math.max(view.scale * factor, 0.05), 16);
        var t = view.translate;
        // Keep the point under the pointer where it is
        var gx = x / view.scale - t.x;
        var gy = y / view.scale - t.y;
        view.scaleAndTranslate(scale, x / scale - gx, y / scale - gy);
    }

    function command(name, value) {
        if (!viewer) return;
        if (name === 'zoomIn') zoomAt(1.25);
        else if (name === 'zoomOut') zoomAt(1 / 1.25);
        else if (name === 'fit') fit();
        else if (name === 'page') {
            var pages = viewer.diagrams ? viewer.diagrams.length : 1;
            var page = Math.min(Math.max(parseInt(value, 10) || 0, 0), pages - 1);
            if (page !== viewer.currentPage) viewer.selectPage(page);
        }
    }

    // --- Messages ---------------------------------------------------------

    window.addEventListener('message', function (event) {
        // Only the page that holds this frame talks to it
        if (event.source !== window.parent) return;
        var data = event.data;
        if (!data || typeof data !== 'object') return;
        if (!parentOrigin) parentOrigin = event.origin;
        if (event.origin !== parentOrigin) return;

        if (data.type === 'render') {
            var id = data.id;
            Promise.resolve().then(function () {
                return render(data.xml);
            }).then(function (result) {
                reply({ type: 'rendered', id: id, svg: result.svg, pages: result.pages });
            }, function () {
                reply({ type: 'failed', id: id });
            });
        } else if (data.type === 'view') {
            var xml = data.xml;
            Promise.resolve().then(function () {
                var root = parseDiagram(xml);
                stencilMissed = false;
                showViewer(root);
                if (stencilMissed) {
                    return loadStencils().then(function (loaded) {
                        if (loaded) showViewer(parseDiagram(xml));
                    });
                }
            }).catch(function () {
                reply({ type: 'failed' });
            });
        } else if (data.type === 'command') {
            command(data.name, data.value);
        }
    });

    window.addEventListener('resize', function () {
        if (viewer) fit();
    });

    // A frame with the focus keeps its keys: Escape still closes the viewer
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && viewer) reply({ type: 'escape' });
    });

    // Called by the viewer once loaded, in place of drawing every
    // .mxgraph element of the page (GraphViewer.processElements())
    window.onDrawioViewerLoad = function () {
        installStencilStub();
        window.parent.postMessage({ type: 'drawio-ready' }, '*');
    };
})();
