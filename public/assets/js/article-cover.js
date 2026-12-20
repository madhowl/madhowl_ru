(function () {
    'use strict';

    var form = document.getElementById('articleForm');
    var hidden = document.getElementById('coverPathInput');
    var fileInput = document.getElementById('cover');
    var chooseButton = document.getElementById('coverChooseBtn');
    var previewWrap = document.getElementById('coverPreviewWrap');
    var preview = document.getElementById('coverPreview');
    var pathLabel = document.getElementById('coverPathLabel');
    var removeCheckbox = document.getElementById('removeCover');
    var removeWrap = document.getElementById('coverRemoveWrap');

    if (!form || !hidden || !previewWrap || !preview) {
        return;
    }

    var assetsBase = form.getAttribute('data-assets-base') || '';
    var savedPath = hidden.value;
    var objectUrl = null;

    function fileUrl(path) {
        return assetsBase + '/' + path.replace(/^\/+/, '');
    }

    function releaseObjectUrl() {
        if (objectUrl !== null) {
            URL.revokeObjectURL(objectUrl);
            objectUrl = null;
        }
    }

    function renderPath(path) {
        releaseObjectUrl();
        hidden.value = path;
        savedPath = path;

        if (path === '') {
            preview.removeAttribute('src');
            previewWrap.hidden = true;
            pathLabel.textContent = 'Файл не выбран';

            if (removeWrap) {
                removeWrap.hidden = true;
            }

            if (removeCheckbox) {
                removeCheckbox.checked = false;
            }

            return;
        }

        preview.src = fileUrl(path);
        previewWrap.hidden = false;
        pathLabel.textContent = path;

        if (removeWrap) {
            removeWrap.hidden = false;
        }
    }

    function renderLocalFile(file) {
        releaseObjectUrl();
        hidden.value = '';
        savedPath = '';
        objectUrl = URL.createObjectURL(file);
        preview.src = objectUrl;
        previewWrap.hidden = false;
        pathLabel.textContent = 'Новый файл: ' + file.name;

        if (removeWrap) {
            removeWrap.hidden = true;
        }

        if (removeCheckbox) {
            removeCheckbox.checked = false;
        }
    }

    window.addEventListener('beforeunload', releaseObjectUrl);

    if (chooseButton) {
        chooseButton.addEventListener('click', function () {
            if (!window.ArticleMedia) {
                return;
            }

            window.ArticleMedia.open({ mode: 'cover', scope: 'covers' }).then(function (item) {
                if (!item) {
                    return;
                }

                if (fileInput) {
                    fileInput.value = '';
                }

                if (removeCheckbox) {
                    removeCheckbox.checked = false;
                }

                renderPath(item.path);
            });
        });
    }

    if (fileInput) {
        fileInput.addEventListener('change', function () {
            if (!fileInput.files || !fileInput.files[0]) {
                return;
            }

            if (removeCheckbox) {
                removeCheckbox.checked = false;
            }

            renderLocalFile(fileInput.files[0]);
        });
    }

    hidden.addEventListener('change', function () {
        savedPath = hidden.value;
        renderPath(hidden.value);
    });

    if (removeCheckbox) {
        removeCheckbox.addEventListener('change', function () {
            if (removeCheckbox.checked) {
                savedPath = hidden.value;
                releaseObjectUrl();
                hidden.value = '';
                preview.removeAttribute('src');
                previewWrap.hidden = true;
                pathLabel.textContent = 'Обложка будет удалена';

                if (removeWrap) {
                    removeWrap.hidden = false;
                }

                if (fileInput) {
                    fileInput.value = '';
                }

                return;
            }

            renderPath(savedPath);
        });
    }
})();
