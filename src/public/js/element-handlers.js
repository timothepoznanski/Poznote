// Click and change handlers for markup written as HTML text.
//
// The pages refuse inline handlers (onclick="...", see lib/script-policy.php):
// a script slipped into a note would run through one. Markup built as text
// names its handlers here instead, by selector, from the code that builds it.
//
// First of the "head" bundle of index.php, loaded by icon_sidebar.php on the
// other pages.
(function () {
    'use strict';

    if (window.poznoteHandle) return;

    var registrations = {};

    /**
     * Run `handler(event, element)` for every element matching `selector`, now
     * or later in the page, exactly as if it were the element's own listener.
     *
     * Not plain delegation: several of these handlers stop the event so that a
     * listener of the document does not close what they just opened, which is
     * too late once the event has reached the document. The listener is put on
     * the element itself, on its first event, while that event is still on its
     * way down to it.
     */
    window.poznoteHandle = function (type, selector, handler) {
        var list = registrations[type];
        if (!list) {
            list = registrations[type] = [];
            window.addEventListener(type, function (event) {
                bindAlong(list, type, event);
            }, true);
        }
        list.push({ selector: selector, handler: handler, bound: new WeakSet() });
    };

    function bindAlong(list, type, event) {
        for (var node = event.target; node && node !== document; node = node.parentNode) {
            if (node.nodeType !== 1) continue;
            for (var i = 0; i < list.length; i++) {
                var entry = list[i];
                if (entry.bound.has(node) || !node.matches(entry.selector)) continue;
                entry.bound.add(node);
                bind(node, type, entry.handler);
            }
        }
    }

    function bind(element, type, handler) {
        element.addEventListener(type, function (event) {
            handler(event, element);
        });
    }

    // A button that opens another page of the app: data-go-to="settings.php"
    window.poznoteHandle('click', 'button[data-go-to]', function (event, button) {
        var url = new URL(button.getAttribute('data-go-to'), window.location.href);
        if (url.origin === window.location.origin) window.location.href = url.href;
    });

    // The update window (modals.php)
    window.poznoteHandle('click', '#releaseNotesHref', function () {
        window.open('https://github.com/timothepoznanski/poznote/releases', '_blank', 'noopener');
    });

    // A filter that applies as soon as it changes
    window.poznoteHandle('change', '[data-submit-on-change]', function (event, field) {
        if (field.form) field.form.submit();
    });
})();
