/* =====================================================================
   Shared color theme: Catppuccin Latte (light) / Mocha (dark).
   Owner: Jubaer Alam (shared layout/styling).
   ===================================================================== */
(function () {
    'use strict';

    var STORAGE_KEY = 'pos_theme';
    var root = document.documentElement;

    function validTheme(value) {
        return value === 'latte' || value === 'mocha' ? value : '';
    }

    function storedTheme() {
        try {
            return validTheme(window.localStorage.getItem(STORAGE_KEY));
        } catch (error) {
            return '';
        }
    }

    function systemTheme() {
        if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
            return 'mocha';
        }
        return 'latte';
    }

    function currentTheme() {
        return validTheme(root.getAttribute('data-theme')) || systemTheme();
    }

    function updateButtons() {
        var theme = currentTheme();
        document.querySelectorAll('[data-theme-toggle]').forEach(function (button) {
            var icon = button.querySelector('[data-theme-icon]');
            if (icon) {
                icon.textContent = theme === 'mocha' ? '☀' : '☾';
            }
            var label = theme === 'mocha' ? 'Switch to light theme' : 'Switch to dark theme';
            button.setAttribute('aria-label', label);
            button.setAttribute('title', label);
        });
    }

    function applyTheme(theme, save) {
        root.setAttribute('data-theme', theme);
        if (save) {
            try {
                window.localStorage.setItem(STORAGE_KEY, theme);
            } catch (error) {
                /* localStorage may be disabled; the theme still changes for this page. */
            }
        }
        updateButtons();
    }

    // Apply the saved (or system) theme before the page paints.
    applyTheme(storedTheme() || systemTheme(), false);

    document.addEventListener('DOMContentLoaded', function () {
        updateButtons();
        document.querySelectorAll('[data-theme-toggle]').forEach(function (button) {
            button.addEventListener('click', function () {
                applyTheme(currentTheme() === 'mocha' ? 'latte' : 'mocha', true);
            });
        });
    });
})();
