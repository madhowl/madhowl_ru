(function () {
    'use strict';

    var modalEl = document.getElementById('mediaManagerModal');

    if (!modalEl || typeof bootstrap === 'undefined') {
        return;
    }

    var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    var listUrl = modalEl.getAttribute('data-list-url') || '/admin/media';
    var uploadUrl = modalEl.getAttribute('data-upload-url') || '/admin/media/upload';
    var csrfToken = modalEl.getAttribute('data-csrf-token') || '';
    var tabs = Array.prototype.slice.call(modalEl.querySelectorAll('.media-tab'));
    var searchInput = document.getElementById('mediaSearch');
    var uploadInput = document.getElementById('mediaUploadInput');
    var dropzone = document.getElementById('mediaDropzone');
    var grid = document.getElementById('mediaGrid');
    var empty = document.getElementById('mediaEmpty');
    var status = document.getElementById('mediaStatus');
    var selection = document.getElementById('mediaSelection');
    var selectBtn = document.getElementById('mediaSelectBtn');
    var scopeHint = document.getElementById('mediaScopeHint');
    var statusTimer = null;

    var state = {
        scope: 'editor',
        mode: 'editor',
        items: [],
        selected: null,
        query: '',
        resolve: null
    };

    function formatSize(bytes) {
        if (bytes >= 1024 * 1024) {
            return (bytes / (1024 * 1024)).toFixed(1).replace('.', ',') + ' МБ';
        }

        return Math.max(1, Math.round(bytes / 1024)) + ' КБ';
    }

    function formatDate(value) {
        var date = new Date(value);

        if (Number.isNaN(date.getTime())) {
            return '';
        }

        return date.toLocaleDateString('ru-RU', { day: '2-digit', month: '2-digit', year: 'numeric' });
    }

    function setStatus(message, type) {
        window.clearTimeout(statusTimer);

        if (!message) {
            status.hidden = true;
            status.textContent = '';
            status.className = 'media-status';
            return;
        }

        status.hidden = false;
        status.className = 'media-status is-' + (type || 'info');
        status.textContent = message;

        if (type === 'success') {
            statusTimer = window.setTimeout(function () {
                status.hidden = true;
            }, 4000);
        }
    }

    function scopeLabel(scope) {
        return scope === 'covers' ? 'обложек' : 'изображений';
    }

    function raiseBackdrop() {
        var backdrop = document.querySelector('.modal-backdrop');

        if (backdrop) {
            backdrop.style.zIndex = '1395';
        }
    }

    function updateChrome() {
        var isCover = state.mode === 'cover';
        var title = modalEl.querySelector('#mediaManagerTitle');

        if (title) {
            title.textContent = isCover ? 'Выбрать обложку' : 'Изображения статьи';
        }

        if (scopeHint) {
            scopeHint.textContent = state.scope === 'covers'
                ? 'Обложка будет обрезана до 1360×480 и сохранена в JPEG.'
                : 'Изображение уменьшится до 1920 px по длинной стороне.';
        }

        tabs.forEach(function (tab) {
            var active = tab.getAttribute('data-scope') === state.scope;
            var locked = isCover && tab.getAttribute('data-scope') !== 'covers';
            tab.hidden = locked;
            tab.disabled = locked;
            tab.setAttribute('aria-hidden', locked ? 'true' : 'false');
            tab.classList.toggle('is-active', active);
            tab.setAttribute('aria-selected', active ? 'true' : 'false');
        });

        if (uploadInput) {
            uploadInput.value = '';
        }
    }

    function setSelection(item) {
        state.selected = item;

        Array.prototype.slice.call(grid.querySelectorAll('.media-card')).forEach(function (card) {
            var active = item !== null && card.getAttribute('data-path') === item.path;
            card.classList.toggle('is-selected', active);
            card.setAttribute('aria-pressed', active ? 'true' : 'false');
        });

        if (selection) {
            selection.textContent = item === null
                ? 'Файл не выбран'
                : item.name + ' · ' + item.width + '×' + item.height;
        }

        if (selectBtn) {
            selectBtn.disabled = item === null;
        }
    }

    function render() {
        if (!grid || !empty) {
            return;
        }

        grid.innerHTML = '';
        var query = state.query.trim().toLowerCase();
        var items = state.items.filter(function (item) {
            return query === '' || item.name.toLowerCase().indexOf(query) !== -1;
        });

        empty.hidden = items.length !== 0;
        empty.querySelector('p').textContent = state.items.length === 0
            ? 'В этом разделе пока нет изображений.'
            : 'По запросу ничего не найдено.';
        empty.querySelector('span').textContent = state.items.length === 0
            ? 'Загрузите первый файл, чтобы использовать его в статье.'
            : 'Попробуйте изменить поисковый запрос.';

        items.forEach(function (item) {
            var card = document.createElement('button');
            card.type = 'button';
            card.className = 'media-card';
            card.setAttribute('data-path', item.path);
            card.setAttribute('aria-pressed', 'false');

            var thumb = document.createElement('span');
            thumb.className = 'media-card-thumb';
            var image = document.createElement('img');
            image.src = item.url;
            image.alt = '';
            image.loading = 'lazy';
            thumb.appendChild(image);

            var body = document.createElement('span');
            body.className = 'media-card-body';
            var name = document.createElement('span');
            name.className = 'media-card-name';
            name.textContent = item.name;
            name.title = item.name;
            var meta = document.createElement('span');
            meta.className = 'media-card-meta';
            meta.textContent = item.width + '×' + item.height + ' · ' + formatSize(item.size) + ' · ' + formatDate(item.modified_at);
            body.appendChild(name);
            body.appendChild(meta);

            card.appendChild(thumb);
            card.appendChild(body);
            card.addEventListener('click', function () {
                setSelection(item);
            });
            card.addEventListener('dblclick', function () {
                setSelection(item);
                choose();
            });

            grid.appendChild(card);
        });

        if (state.selected !== null) {
            var current = state.items.find(function (item) {
                return item.path === state.selected.path;
            });
            setSelection(current || null);
        } else {
            setSelection(null);
        }
    }

    function readJson(response) {
        var contentType = response.headers.get('content-type') || '';

        if (contentType.indexOf('application/json') === -1 && contentType.indexOf('+json') === -1) {
            throw new Error('Сессия истекла. Обновите страницу и войдите снова.');
        }

        return response.json().then(function (data) {
            if (!response.ok) {
                throw new Error(data.error || 'Не удалось выполнить запрос.');
            }

            return data;
        });
    }

    function loadItems() {
        setStatus('Загрузка…', 'info');

        return fetch(listUrl + '?scope=' + encodeURIComponent(state.scope), {
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin'
        })
            .then(readJson)
            .then(function (data) {
                state.items = Array.isArray(data.items) ? data.items : [];
                state.selected = null;
                setStatus('');
                render();
            })
            .catch(function (error) {
                state.items = [];
                state.selected = null;
                render();
                setStatus(error.message || 'Не удалось загрузить медиатеку.', 'error');
            });
    }

    function setScope(scope) {
        state.scope = scope === 'covers' ? 'covers' : 'editor';
        updateChrome();
        return loadItems();
    }

    function choose() {
        if (state.selected === null) {
            return;
        }

        var item = state.selected;
        var resolve = state.resolve;
        state.resolve = null;
        modal.hide();

        if (resolve) {
            resolve(item);
        }
    }

    function open(options) {
        options = options || {};

        if (state.resolve) {
            var previous = state.resolve;
            state.resolve = null;
            previous(null);
        }

        state.mode = options.mode === 'cover' ? 'cover' : 'editor';
        state.query = '';

        if (searchInput) {
            searchInput.value = '';
        }

        state.scope = options.scope === 'covers' ? 'covers' : (state.mode === 'cover' ? 'covers' : 'editor');
        updateChrome();
        loadItems();
        modal.show();
        raiseBackdrop();

        return new Promise(function (resolve) {
            state.resolve = resolve;
        });
    }

    function uploadFile(file) {
        if (!file) {
            return;
        }

        var allowed = ['image/jpeg', 'image/png', 'image/webp'];

        if (file.type && allowed.indexOf(file.type) === -1) {
            setStatus('Поддерживаются только JPEG, PNG и WebP.', 'error');
            return;
        }

        var maxBytes = state.scope === 'covers' ? 2 * 1024 * 1024 : 5 * 1024 * 1024;

        if (file.size > maxBytes) {
            setStatus(state.scope === 'covers'
                ? 'Размер обложки не должен превышать 2 МБ.'
                : 'Размер изображения не должен превышать 5 МБ.', 'error');
            return;
        }

        var data = new FormData();
        data.append('scope', state.scope);
        data.append('_token', csrfToken);
        data.append('file', file);

        setStatus('Загрузка файла…', 'info');

        fetch(uploadUrl, {
            method: 'POST',
            body: data,
            headers: {
                'Accept': 'application/json',
                'X-CSRF-Token': csrfToken
            },
            credentials: 'same-origin'
        })
            .then(readJson)
            .then(function (response) {
                setStatus('Файл загружен.', 'success');

                return loadItems().then(function () {
                    var uploaded = state.items.find(function (item) {
                        return item.path === response.item.path;
                    });

                    if (uploaded) {
                        setSelection(uploaded);
                    }
                });
            })
            .catch(function (error) {
                setStatus(error.message || 'Не удалось загрузить файл.', 'error');
            });
    }

    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () {
            setScope(tab.getAttribute('data-scope'));
        });
    });

    if (searchInput) {
        searchInput.addEventListener('input', function () {
            state.query = searchInput.value;
            render();
        });
    }

    if (selectBtn) {
        selectBtn.addEventListener('click', choose);
    }

    if (uploadInput) {
        uploadInput.addEventListener('change', function () {
            if (uploadInput.files && uploadInput.files[0]) {
                uploadFile(uploadInput.files[0]);
            }
        });
    }

    if (dropzone) {
        ['dragenter', 'dragover'].forEach(function (eventName) {
            dropzone.addEventListener(eventName, function (event) {
                event.preventDefault();
                event.stopPropagation();
                dropzone.classList.add('is-dragover');
            });
        });

        ['dragleave', 'drop'].forEach(function (eventName) {
            dropzone.addEventListener(eventName, function (event) {
                event.preventDefault();
                event.stopPropagation();
                dropzone.classList.remove('is-dragover');
            });
        });

        dropzone.addEventListener('drop', function (event) {
            if (event.dataTransfer && event.dataTransfer.files && event.dataTransfer.files[0]) {
                uploadFile(event.dataTransfer.files[0]);
            }
        });

        dropzone.addEventListener('click', function () {
            if (uploadInput) {
                uploadInput.click();
            }
        });
    }

    modalEl.addEventListener('shown.bs.modal', raiseBackdrop);

    modalEl.addEventListener('hidden.bs.modal', function () {
        var resolve = state.resolve;
        state.resolve = null;

        if (resolve) {
            resolve(null);
        }
    });

    window.ArticleMedia = {
        open: open
    };
})();
