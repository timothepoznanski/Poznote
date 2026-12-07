/**
 * Title of a shared note or folder (public_note.php, public_folder.php).
 *
 * A long title keeps one line and ends with "…" (css/public_note.css,
 * css/public_folder.css), and it can still be scrolled sideways under the
 * finger or with a trackpad. Chrome computes the ellipsis for the box at rest
 * and paints nothing past it once the box is scrolled, so the ellipsis is
 * dropped as soon as a gesture starts (.is-scrolled) and put back when the
 * title is back at its start.
 *
 * Without this script (the "published page" export) the title is only cut.
 */
(function () {
    'use strict';

    function setup(text) {
        if (text.dataset.titleScrollReady === '1') return;
        text.dataset.titleScrollReady = '1';
        text.classList.add('is-scrollable');

        let touching = false;

        function startGesture() {
            if (text.scrollWidth > text.clientWidth + 1) {
                text.classList.add('is-scrolled');
            }
        }

        function settle() {
            if (!touching && text.scrollLeft <= 0) {
                text.classList.remove('is-scrolled');
            }
        }

        text.addEventListener('touchstart', function () {
            touching = true;
            startGesture();
        }, { passive: true });
        text.addEventListener('touchend', function () {
            touching = false;
            settle();
        }, { passive: true });
        text.addEventListener('touchcancel', function () {
            touching = false;
            settle();
        }, { passive: true });
        text.addEventListener('wheel', startGesture, { passive: true });
        text.addEventListener('scroll', function () {
            if (text.scrollLeft > 0) {
                text.classList.add('is-scrolled');
            } else {
                settle();
            }
        }, { passive: true });
    }

    function init() {
        document.querySelectorAll('.public-title-text').forEach(setup);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
