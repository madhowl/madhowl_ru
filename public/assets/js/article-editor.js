(function () {
    'use strict';

    var form = document.getElementById('articleForm');
    var textarea = document.getElementById('content');

    if (!form || !textarea || typeof tinymce === 'undefined') {
        return;
    }

    var mediaRoot = document.querySelector('#mediaManagerModal [data-media-manager]');
    var baseUrl = form.getAttribute('data-tinymce-base') || '/assets/vendors/tinymce';
    var assetsBase = form.getAttribute('data-assets-base') || '';
    var hasPrism = typeof window.Prism !== 'undefined' && typeof window.Prism.languages === 'object';
    var uploadUrl = mediaRoot ? mediaRoot.getAttribute('data-upload-url') : '/admin/media/upload';
    var csrfToken = mediaRoot ? mediaRoot.getAttribute('data-csrf-token') : '';

    var codeSampleLanguages = [
        {text: 'HTML/XML', value: 'markup'},
        {text: 'CSS', value: 'css'},
        {text: 'JavaScript', value: 'javascript'},
        {text: 'TypeScript', value: 'typescript'},
        {text: 'JSX', value: 'jsx'},
        {text: 'TSX', value: 'tsx'},
        {text: 'PHP', value: 'php'},
        {text: 'Python', value: 'python'},
        {text: 'C++', value: 'cpp'},
        {text: 'C#', value: 'csharp'},
        {text: 'SQL', value: 'sql'},
        {text: 'Bash/Shell', value: 'bash'},
        {text: 'JSON', value: 'json'},
        {text: 'YAML', value: 'yaml'},
        {text: 'Markdown', value: 'markdown'},
        {text: 'NGINX', value: 'nginx'},
        {text: 'Dockerfile', value: 'docker'},
        {text: 'Git', value: 'git'},
        {text: 'INI', value: 'ini'},
        {text: 'HTTP', value: 'http'},
        {text: 'Diff', value: 'diff'},
        {text: 'Plain text', value: 'text'}
    ];

    // Статьи хранят class="language-*" либо на <pre>, либо на <code>.
    // codesample распознаёт только <pre class="language-*">, поэтому
    // переносим класс на <pre> до инициализации редактора.
    function normalizeCodeSamples(html) {
        var template = document.createElement('template');
        template.innerHTML = html;

        Array.prototype.forEach.call(
            template.content.querySelectorAll('pre > code[class]'),
            function (code) {
                var pre = code.parentElement;

                if (!pre) {
                    return;
                }

                var languageClass = null;

                Array.prototype.some.call(code.classList, function (className) {
                    if (/^language-/.test(className)) {
                        languageClass = className;
                        return true;
                    }

                    return false;
                });

                if (languageClass === null && hasPrism) {
                    Array.prototype.some.call(code.classList, function (className) {
                        if (typeof window.Prism.languages[className] === 'object') {
                            languageClass = 'language-' + className;
                            code.classList.add(languageClass);
                            code.classList.remove(className);
                            return true;
                        }

                        return false;
                    });
                }

                if (!languageClass) {
                    return;
                }

                if (!pre.classList.contains(languageClass)) {
                    pre.classList.add(languageClass);
                }

                code.classList.remove(languageClass);

                if (!code.className.trim()) {
                    code.removeAttribute('class');
                }
            }
        );

        return template.innerHTML;
    }

    textarea.value = normalizeCodeSamples(textarea.value);

    function uploadImage(blobInfo) {
        return new Promise(function (resolve, reject) {
            var data = new FormData();
            data.append('scope', 'editor');
            data.append('_token', csrfToken);
            data.append('file', blobInfo.blob(), blobInfo.filename());

            fetch(uploadUrl, {
                method: 'POST',
                body: data,
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                credentials: 'same-origin'
            })
                .then(function (response) {
                    var contentType = response.headers.get('content-type') || '';

                    if (contentType.indexOf('application/json') === -1) {
                        throw new Error('Сессия истекла. Обновите страницу и войдите снова.');
                    }

                    return response.json().then(function (payload) {
                        if (!response.ok) {
                            throw new Error(payload.error || 'Не удалось загрузить изображение.');
                        }

                        return payload;
                    });
                })
                .then(function (payload) {
                    if (!payload.item || !payload.item.url) {
                        throw new Error('Сервер не вернул адрес изображения.');
                    }

                    resolve(payload.item.url);
                })
                .catch(function (error) {
                    reject(error.message || 'Не удалось загрузить изображение.');
                });
        });
    }

    var editorInit = tinymce.init({
        selector: '#content',
        license_key: 'gpl',
        base_url: baseUrl,
        suffix: '.min',
        language: 'ru',
        language_url: baseUrl + '/langs/ru.js',
        height: 620,
        min_height: 420,
        menubar: false,
        promotion: false,
        branding: false,
        plugins: 'lists link image table codesample code fullscreen preview autoresize wordcount',
        toolbar: 'undo redo | blocks | bold italic underline strikethrough | bullist numlist outdent indent | link image table | codesample code fullscreen preview',
        codesample_global_prismjs: true,
        codesample_languages: codeSampleLanguages,
        image_title: true,
        image_caption: true,
        image_advtab: false,
        file_picker_types: 'image',
        paste_data_images: true,
        automatic_uploads: true,
        relative_urls: false,
        remove_script_host: false,
        convert_urls: false,
        content_style: 'body { font-family: system-ui, -apple-system, "Segoe UI", sans-serif; font-size: 16px; line-height: 1.7; } img { max-width: 100%; height: auto; }',
        content_css: ['default', assetsBase + '/assets/css/prism-theme.css'],
        file_picker_callback: function (callback, value, meta) {
            if (meta.filetype !== 'image' || !window.ArticleMedia) {
                return;
            }

            window.ArticleMedia.open({ mode: 'editor', scope: 'editor' }).then(function (item) {
                if (item) {
                    callback(item.url, { alt: item.alt || item.name, title: item.caption || item.alt || item.name });
                }
            });
        },
        images_upload_handler: function (blobInfo) {
            return uploadImage(blobInfo);
        }
    });

    if (editorInit && typeof editorInit.then === 'function') {
        editorInit.then(function () {
            document.dispatchEvent(new CustomEvent('admin:editor-ready'));
        });
    }

    form.addEventListener('submit', function () {
        if (window.tinymce) {
            window.tinymce.triggerSave();
        }
    });
})();
