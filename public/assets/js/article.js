(function () {
    'use strict';

    var article = document.querySelector('.post-article');
    if (!article) {
        return;
    }

    var content = article.querySelector('.article-content');
    var headings = content ? Array.prototype.slice.call(content.querySelectorAll('h2, h3')) : [];
    var navbar = document.querySelector('.navbar-custom');
    var progressBar = document.getElementById('readingProgressBar');
    var tocNavs = Array.prototype.slice.call(document.querySelectorAll('[data-article-toc]'));
    var tocContainers = Array.prototype.slice.call(document.querySelectorAll('[data-article-toc-container]'));
    var tocLinks = [];
    var activeId = null;
    var ticking = false;
    var copyTimer = null;

    function setActive(id) {
        if (!id || id === activeId) {
            return;
        }

        activeId = id;
        tocLinks.forEach(function (link) {
            link.classList.toggle('is-active', link.getAttribute('href') === '#' + id);
        });
    }

    function scrollToHeading(heading) {
        var reduceMotion = window.matchMedia
            && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        heading.scrollIntoView({
            behavior: reduceMotion ? 'auto' : 'smooth',
            block: 'start'
        });

        if (window.history && window.history.replaceState) {
            window.history.replaceState(null, '', '#' + heading.id);
        }

        setActive(heading.id);
    }

    function buildToc() {
        if (headings.length < 2 || tocNavs.length === 0) {
            return;
        }

        headings.forEach(function (heading, index) {
            if (!heading.id) {
                heading.id = 'section-' + (index + 1);
            }
        });

        tocNavs.forEach(function (nav) {
            headings.forEach(function (heading) {
                var link = document.createElement('a');

                link.href = '#' + heading.id;
                link.textContent = heading.textContent.trim();
                link.className = 'toc-level-' + heading.tagName.charAt(1);
                link.addEventListener('click', function (event) {
                    event.preventDefault();
                    scrollToHeading(heading);

                    var details = link.closest('details');
                    if (details) {
                        details.open = false;
                    }
                });

                nav.appendChild(link);
                tocLinks.push(link);
            });
        });

        tocContainers.forEach(function (container) {
            container.hidden = false;
        });
    }

    function updateActive() {
        if (headings.length === 0) {
            return;
        }

        var offset = (navbar ? navbar.offsetHeight : 0) + 32;
        var current = headings[0];

        headings.forEach(function (heading) {
            if (heading.getBoundingClientRect().top <= offset) {
                current = heading;
            }
        });

        setActive(current.id);
    }

    function updateProgress() {
        if (!progressBar) {
            return;
        }

        var scrollTop = window.scrollY || window.pageYOffset || 0;
        var articleTop = article.getBoundingClientRect().top + scrollTop;
        var navHeight = navbar ? navbar.offsetHeight : 0;
        var start = articleTop - navHeight;
        var available = Math.max(1, article.offsetHeight - window.innerHeight + navHeight);
        var progress = (scrollTop - start) / available;

        progress = Math.min(1, Math.max(0, progress));
        progressBar.style.transform = 'scaleX(' + progress.toFixed(4) + ')';
    }

    function onScroll() {
        if (ticking) {
            return;
        }

        ticking = true;
        window.requestAnimationFrame(function () {
            ticking = false;
            updateActive();
            updateProgress();
        });
    }

    function copyText(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text);
        }

        return new Promise(function (resolve, reject) {
            var textarea = document.createElement('textarea');

            textarea.value = text;
            textarea.setAttribute('readonly', '');
            textarea.style.position = 'fixed';
            textarea.style.top = '-1000px';
            textarea.style.opacity = '0';
            document.body.appendChild(textarea);
            textarea.select();

            try {
                if (document.execCommand('copy')) {
                    resolve();
                } else {
                    reject(new Error('copy failed'));
                }
            } catch (error) {
                reject(error);
            } finally {
                document.body.removeChild(textarea);
            }
        });
    }

    function initCopyLink() {
        var copyButton = document.querySelector('[data-copy-link]');
        var copyStatus = document.querySelector('[data-copy-status]');

        if (!copyButton) {
            return;
        }

        copyButton.hidden = false;
        copyButton.addEventListener('click', function () {
            var value = copyButton.getAttribute('data-copy-link') || window.location.href;

            copyText(value)
                .then(function () {
                    if (!copyStatus) {
                        return;
                    }

                    copyStatus.textContent = 'Ссылка скопирована';
                    window.clearTimeout(copyTimer);
                    copyTimer = window.setTimeout(function () {
                        copyStatus.textContent = '';
                    }, 2500);
                })
                .catch(function () {
                    if (!copyStatus) {
                        return;
                    }

                    copyStatus.textContent = 'Не удалось скопировать';
                    window.clearTimeout(copyTimer);
                    copyTimer = window.setTimeout(function () {
                        copyStatus.textContent = '';
                    }, 2500);
                });
        });
    }

    function init() {
        buildToc();
        updateActive();
        updateProgress();
        initCopyLink();

        window.addEventListener('scroll', onScroll, { passive: true });
        window.addEventListener('resize', onScroll);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
