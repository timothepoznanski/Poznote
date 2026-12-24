/**
 * Public Note Theme Initialization
 * Must run in <head> to prevent flash of unstyled content
 * Reads initial theme from JSON config element
 */
(function() {
    'use strict';

    var STORAGE_KEY = 'poznote-public-theme';

    function normalizeTheme(theme) {
        theme = String(theme || '').toLowerCase();
        return theme === 'dark' || theme === 'light' || theme === 'black' ? theme : null;
    }

    function getStoredTheme() {
        try {
            return normalizeTheme(localStorage.getItem(STORAGE_KEY));
        } catch (e) {
            return null;
        }
    }

    function getServerTheme() {
        var configEl = document.getElementById('public-note-config');
        var config = configEl ? JSON.parse(configEl.textContent || '{}') : {};
        var htmlTheme = document.documentElement.getAttribute('data-theme');

        return normalizeTheme(config.serverTheme)
            || (document.documentElement.classList.contains('theme-black') ? 'black' : null)
            || normalizeTheme(htmlTheme)
            || 'light';
    }

    // The colour Chrome gives its own bar on a phone: the page's background.
    // Also called by the theme button (js/public-note.js, js/public_folder.js).
    window.poznoteSetPublicThemeColor = function (color) {
        var meta = document.querySelector('meta[name="theme-color"]');
        if (!meta) {
            meta = document.createElement('meta');
            meta.name = 'theme-color';
            document.head.appendChild(meta);
        }
        meta.content = color;
    };

    function applyTheme(theme) {
        var effectiveTheme = theme === 'black' ? 'dark' : theme;
        var isDark = effectiveTheme === 'dark';
        var background = theme === 'black' ? '#141821' : '#252526';

        var root = document.documentElement;
        root.setAttribute('data-theme', isDark ? 'dark' : 'light');
        root.style.colorScheme = isDark ? 'dark' : 'light';
        root.style.backgroundColor = isDark ? background : '#ffffff';
        root.classList.toggle('theme-black', theme === 'black');
        window.poznoteSetPublicThemeColor(isDark ? background : '#ffffff');
    }

    try {
        applyTheme(getStoredTheme() || getServerTheme());
    } catch (e) {
        // Fallback silently
        console.debug('public-note-theme-init: applyTheme() failed:', e);
    }
})();
