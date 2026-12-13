(function () {
    'use strict';

    var STORAGE_KEY = 'theme';

    function getStoredTheme() {
        try {
            return localStorage.getItem(STORAGE_KEY);
        } catch (e) {
            return null;
        }
    }

    function setStoredTheme(theme) {
        try {
            localStorage.setItem(STORAGE_KEY, theme);
        } catch (e) {
            /* storage unavailable */
        }
    }

    function getPreferredTheme() {
        var stored = getStoredTheme();
        if (stored === 'light' || stored === 'dark') {
            return stored;
        }
        return window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches
            ? 'dark'
            : 'light';
    }

    function applyTheme(theme) {
        document.documentElement.setAttribute('data-theme', theme);
        document.documentElement.setAttribute('data-bs-theme', theme);
        updateIcon(theme);
    }

    function updateIcon(theme) {
        var icon = document.getElementById('theme-icon');
        if (!icon) {
            return;
        }
        icon.classList.toggle('bi-sun-fill', theme === 'dark');
        icon.classList.toggle('bi-moon-fill', theme !== 'dark');

        var toggle = icon.closest('.theme-toggle');
        if (toggle) {
            toggle.setAttribute('aria-pressed', theme === 'dark' ? 'true' : 'false');
        }
    }

    window.toggleTheme = function () {
        var current = document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
        var next = current === 'dark' ? 'light' : 'dark';
        setStoredTheme(next);
        applyTheme(next);
    };

    document.addEventListener('click', function (e) {
        var toggle = e.target.closest('.theme-toggle');

        if (!toggle) {
            return;
        }

        e.preventDefault();
        window.toggleTheme();
    });

    // Начальная тема: берём из localStorage, иначе системную
    applyTheme(document.documentElement.getAttribute('data-theme') || getPreferredTheme());

    // Следим за системной темой, пока пользователь не выбрал вручную
    if (window.matchMedia) {
        window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function (e) {
            if (!getStoredTheme()) {
                applyTheme(e.matches ? 'dark' : 'light');
            }
        });
    }

    // ===== Кнопка "Наверх" с прогрессом прокрутки =====
    function initBackToTop() {
        var btnToTop = document.getElementById('btnToTop');
        var scrollTopProgress = document.getElementById('scrollTopProgress');

        if (!btnToTop || !scrollTopProgress) {
            return;
        }

        function updateScrollProgress() {
            var scrollTop = window.scrollY;
            var docHeight = document.documentElement.scrollHeight - window.innerHeight;
            var scrollPercent = docHeight > 0 ? (scrollTop / docHeight) * 100 : 0;

            btnToTop.classList.toggle('show', scrollTop > 200);
            scrollTopProgress.style.height = scrollPercent + '%';
        }

        window.addEventListener('scroll', updateScrollProgress, { passive: true });

        btnToTop.addEventListener('click', function (e) {
            e.preventDefault();
            window.scrollTo({ top: 0, behavior: 'smooth' });
        });

        updateScrollProgress();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initBackToTop);
    } else {
        initBackToTop();
    }
})();
