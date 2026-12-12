(function () {
    'use strict';

    if (typeof window.Prism === 'undefined') {
        return;
    }

    var content = document.querySelector('.article-content');

    if (!content) {
        return;
    }

    function legacyCopy(text) {
        return new Promise(function (resolve, reject) {
            var area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.top = '-1000px';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            area.setSelectionRange(0, area.value.length);

            try {
                document.execCommand('copy') ? resolve() : reject(new Error('copy failed'));
            } catch (error) {
                reject(error);
            } finally {
                area.remove();
            }
        });
    }

    function copyText(text) {
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function' && window.isSecureContext) {
            return navigator.clipboard.writeText(text).catch(function () {
                return legacyCopy(text);
            });
        }

        return legacyCopy(text);
    }

    function setButtonState(button, text, stateClass) {
        window.clearTimeout(button.copyTimer);
        button.textContent = text;
        button.classList.remove('is-copied', 'is-error');
        button.classList.add(stateClass);

        button.copyTimer = window.setTimeout(function () {
            button.textContent = 'Копировать';
            button.classList.remove('is-copied', 'is-error');
        }, 2000);
    }

    function addCopyButton(wrapper, pre) {
        if (wrapper.querySelector('.code-copy')) {
            return;
        }

        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'code-copy';
        button.textContent = 'Копировать';
        button.setAttribute('aria-label', 'Копировать код');

        button.addEventListener('click', function () {
            var code = pre.querySelector('code');
            var text = code ? code.textContent : pre.textContent;

            copyText(text)
                .then(function () {
                    setButtonState(button, 'Скопировано', 'is-copied');
                })
                .catch(function () {
                    setButtonState(button, 'Не удалось', 'is-error');
                });
        });

        wrapper.appendChild(button);
    }

    function prepareCodeBlocks() {
        var blocks = content.querySelectorAll('pre');

        Array.prototype.forEach.call(blocks, function (pre) {
            var code = pre.querySelector('code');

            if (!code) {
                return;
            }

            // Некоторые старые статьи хранят язык без префикса: class="sql".
            // Prism ищет только language-*, поэтому добавляем префикс.
            if (code.className.indexOf('language-') === -1) {
                Array.prototype.some.call(code.classList, function (className) {
                    if (typeof Prism.languages[className] === 'object') {
                        code.classList.add('language-' + className);
                        code.classList.remove(className);
                        return true;
                    }

                    return false;
                });
            }

            var hasLanguage = code.className.indexOf('language-') !== -1
                || pre.className.indexOf('language-') !== -1;

            if (!hasLanguage) {
                return;
            }

            var wrapper = pre.parentElement;

            if (!wrapper || !wrapper.classList.contains('code-block')) {
                wrapper = document.createElement('div');
                wrapper.className = 'code-block';
                pre.parentNode.insertBefore(wrapper, pre);
                wrapper.appendChild(pre);
            }

            pre.classList.add('line-numbers');
            addCopyButton(wrapper, pre);
        });
    }

    Prism.hooks.add('before-highlightall', prepareCodeBlocks);

    // Страховка, если скрипт подключён после DOMContentLoaded.
    if (document.readyState === 'complete') {
        prepareCodeBlocks();
        Prism.highlightAll();
    }
})();
