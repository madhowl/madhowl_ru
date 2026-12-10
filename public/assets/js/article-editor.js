(function () {
    'use strict';

    var form = document.getElementById('articleForm');
    var textarea = document.getElementById('content');

    if (!form || !textarea || typeof tinymce === 'undefined') {
        return;
    }

    var modalEl = document.getElementById('mediaManagerModal');
    var baseUrl = form.getAttribute('data-tinymce-base') || '/assets/vendors/tinymce';
    var uploadUrl = modalEl ? modalEl.getAttribute('data-upload-url') : '/admin/media/upload';
    var csrfToken = modalEl ? modalEl.getAttribute('data-csrf-token') : '';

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

    tinymce.init({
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
        plugins: 'lists link image table code fullscreen preview autoresize wordcount',
        toolbar: 'undo redo | blocks | bold italic underline strikethrough | bullist numlist outdent indent | link image table | code fullscreen preview',
        image_title: true,
        image_caption: true,
        image_advtab: true,
        file_picker_types: 'image',
        paste_data_images: true,
        automatic_uploads: true,
        relative_urls: false,
        remove_script_host: false,
        convert_urls: false,
        content_style: 'body { font-family: system-ui, -apple-system, "Segoe UI", sans-serif; font-size: 16px; line-height: 1.7; } img { max-width: 100%; height: auto; }',
        file_picker_callback: function (callback, value, meta) {
            if (meta.filetype !== 'image' || !window.ArticleMedia) {
                return;
            }

            window.ArticleMedia.open({ mode: 'editor', scope: 'editor' }).then(function (item) {
                if (item) {
                    callback(item.url, { alt: item.name, title: item.name });
                }
            });
        },
        images_upload_handler: function (blobInfo) {
            return uploadImage(blobInfo);
        }
    });

    form.addEventListener('submit', function () {
        if (window.tinymce) {
            window.tinymce.triggerSave();
        }
    });
})();
