/**
 * Layout reads of the startup functions of index.php, made together (#1904).
 *
 * A read (scrollWidth, getComputedStyle...) made after a write costs a full
 * style and layout pass. At startup a handful of functions each measured the
 * page right after another one had changed it, so the whole page was laid out
 * again each time, and Safari paints nothing before the scripts are done.
 *
 * While the page starts:
 *   beforePaint(fn)  runs fn in the frame that follows DOMContentLoaded, once
 *                    every script has made its changes and before that frame
 *                    is drawn, so nothing moves on screen afterwards;
 *   afterPaint(fn)   runs fn just after that frame, for a read nobody sees
 *                    the result of.
 * Both return true when they took fn, and false once the page has started:
 * the caller then does its work at once. Only index.php loads this file; the
 * other pages sharing these functions do not find it and measure at once.
 */
(function () {
    'use strict';

    // A tab opened in the background draws no frame
    var FALLBACK_MS = 1000;

    var starting = true;
    var before = [];
    var after = [];

    function run(list) {
        list.forEach(function (fn) {
            try {
                fn();
            } catch (error) {
                console.error('startup-layout:', error);
            }
        });
    }

    function finish() {
        if (!starting) return;
        starting = false;
        run(before);
        setTimeout(function () { run(after); }, 0);
    }

    function take(list, fn) {
        if (!starting) return false;
        if (list.indexOf(fn) === -1) list.push(fn);
        return true;
    }

    window.poznoteStartupLayout = {
        beforePaint: function (fn) { return take(before, fn); },
        afterPaint: function (fn) { return take(after, fn); }
    };

    function schedule() {
        window.requestAnimationFrame(finish);
        setTimeout(finish, FALLBACK_MS);
    }

    if (document.readyState === 'complete') {
        schedule();
    } else {
        document.addEventListener('DOMContentLoaded', schedule, { once: true });
    }
})();
