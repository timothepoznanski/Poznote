// Poznote 7.0 notice (modals/conversion_notice_modal.php): rendered open by
// the server at the first visit after the update. Closing it records it as
// seen, so it is never shown again; downloading the backup leaves it open.
(function () {
    'use strict';

    function init() {
        var modal = document.getElementById('conversionNoticeModal');
        if (!modal) return;

        function close() {
            modal.style.display = 'none';
            document.removeEventListener('keydown', onKey, true);
            fetch('/api/v1/system/conversion-notice/seen', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' }
            }).catch(function (e) {
                console.debug('conversion-notice: marking as seen failed:', e);
            });
        }

        function onKey(event) {
            if (event.key === 'Escape' && modal.style.display !== 'none') {
                event.preventDefault();
                event.stopPropagation();
                close();
            }
        }

        var button = document.getElementById('conversionNoticeClose');
        if (button) button.addEventListener('click', close);
        document.addEventListener('keydown', onKey, true);

        var content = modal.querySelector('.conversion-notice-content');
        if (content) {
            try { content.focus({ preventScroll: true }); } catch (e) { content.focus(); }
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
