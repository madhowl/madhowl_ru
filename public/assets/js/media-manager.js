(function () {
    'use strict';

    var root = document.querySelector('[data-media-manager]');

    if (!root) {
        return;
    }

    var modalEl = root.closest('.modal');
    var isModal = modalEl !== null;
    var VIEW_STORAGE_KEY = 'mediaManagerView';
    var SORT_STORAGE_KEY = 'mediaManagerSort';
    var PER_PAGE = 40;
    var modal = isModal && typeof bootstrap !== 'undefined'
        ? bootstrap.Modal.getOrCreateInstance(modalEl)
        : null;
    var listUrl = root.getAttribute('data-list-url') || '/admin/media/items';
    var foldersUrl = root.getAttribute('data-folders-url') || '/admin/media/folders';
    var uploadUrl = root.getAttribute('data-upload-url') || '/admin/media/upload';
    var metadataUrl = root.getAttribute('data-metadata-url') || '/admin/media/metadata';
    var deleteUrl = root.getAttribute('data-delete-url') || '/admin/media/delete';
    var renameUrl = root.getAttribute('data-rename-url') || '/admin/media/rename';
    var moveUrl = root.getAttribute('data-move-url') || '/admin/media/move';
    var trashUrl = root.getAttribute('data-trash-url') || '/admin/media/trash';
    var trashRestoreUrl = root.getAttribute('data-trash-restore-url') || '/admin/media/trash/restore';
    var trashDeleteUrl = root.getAttribute('data-trash-delete-url') || '/admin/media/trash/delete';
    var trashEmptyUrl = root.getAttribute('data-trash-empty-url') || '/admin/media/trash/empty';
    var bulkDeleteUrl = root.getAttribute('data-bulk-delete-url') || '/admin/media/bulk/delete';
    var bulkMoveUrl = root.getAttribute('data-bulk-move-url') || '/admin/media/bulk/move';
    var createFolderUrl = root.getAttribute('data-create-folder-url') || '/admin/media/folders';
    var deleteFolderUrl = root.getAttribute('data-delete-folder-url') || '/admin/media/folders/delete';
    var renameFolderUrl = root.getAttribute('data-rename-folder-url') || '/admin/media/folders/rename';
    var moveFolderUrl = root.getAttribute('data-move-folder-url') || '/admin/media/folders/move';
    var csrfToken = root.getAttribute('data-csrf-token') || '';
    var tabs = Array.prototype.slice.call(root.querySelectorAll('.media-tab[data-scope]'));
    var trashTab = root.querySelector('#mediaTabTrash');
    var filesOnlyElements = Array.prototype.slice.call(root.querySelectorAll('[data-files-only]'));
    var viewButtons = Array.prototype.slice.call(root.querySelectorAll('.media-view-btn'));
    var searchInput = root.querySelector('#mediaSearch');
    var sortSelect = root.querySelector('#mediaSort');
    var unusedOnlyInput = root.querySelector('#mediaUnusedOnly');
    var uploadInput = root.querySelector('#mediaUploadInput');
    var dropzone = root.querySelector('#mediaDropzone');
    var grid = root.querySelector('#mediaGrid');
    var empty = root.querySelector('#mediaEmpty');
    var status = root.querySelector('#mediaStatus');
    var loadMoreBtn = root.querySelector('#mediaLoadMore');
    var countLabel = root.querySelector('#mediaCount');
    var selection = modalEl ? modalEl.querySelector('#mediaSelection') : null;
    var selectBtn = modalEl ? modalEl.querySelector('#mediaSelectBtn') : null;
    var scopeHint = root.querySelector('#mediaScopeHint');
    var breadcrumbs = root.querySelector('#mediaBreadcrumbs');
    var newFolderBtn = root.querySelector('#mediaNewFolderBtn');
    var folderForm = root.querySelector('#mediaFolderForm');
    var folderFormTitle = root.querySelector('#mediaFolderFormTitle');
    var folderNameInput = root.querySelector('#mediaFolderName');
    var folderTargetSelect = root.querySelector('#mediaFolderTarget');
    var folderCancelBtn = root.querySelector('#mediaFolderCancel');
    var nameSuffix = root.querySelector('#mediaNameSuffix');
    var formHint = root.querySelector('#mediaFormHint');
    var metadataForm = root.querySelector('#mediaMetadataForm');
    var metadataTitle = root.querySelector('#mediaMetadataTitle');
    var metadataFileName = root.querySelector('#mediaMetadataFileName');
    var metadataAltInput = root.querySelector('#mediaMetadataAlt');
    var metadataCaptionInput = root.querySelector('#mediaMetadataCaption');
    var metadataCancelBtn = root.querySelector('#mediaMetadataCancel');
    var trashPanel = root.querySelector('#mediaTrashPanel');
    var trashGrid = root.querySelector('#mediaTrashGrid');
    var trashEmpty = root.querySelector('#mediaTrashEmpty');
    var trashEmptyBtn = root.querySelector('#mediaTrashEmptyBtn');
    var trashTtl = root.querySelector('#mediaTrashTtl');
    var bulkBar = root.querySelector('#mediaBulkBar');
    var bulkCount = root.querySelector('#mediaBulkCount');
    var bulkSelectAllBtn = root.querySelector('#mediaBulkSelectAll');
    var bulkClearBtn = root.querySelector('#mediaBulkClearBtn');
    var bulkMoveBtn = root.querySelector('#mediaBulkMoveBtn');
    var bulkDeleteBtn = root.querySelector('#mediaBulkDeleteBtn');
    var statusTimer = null;
    var searchTimer = null;

    var state = {
        scope: 'editor',
        mode: isModal ? 'editor' : 'page',
        tab: 'files',
        path: '',
        items: [],
        folders: [],
        trashItems: [],
        trashTtl: 7,
        checked: {},
        selected: null,
        query: '',
        resolve: null,
        view: readView(),
        sort: readSort(),
        unused: false,
        page: 1,
        perPage: PER_PAGE,
        total: 0,
        hasMore: false,
        dragItem: null,
        folderForm: null,
        metadataItem: null
    };

    function readView() {
        try {
            return window.localStorage.getItem(VIEW_STORAGE_KEY) === 'list' ? 'list' : 'tiles';
        } catch (error) {
            return 'tiles';
        }
    }

    function saveView(view) {
        try {
            window.localStorage.setItem(VIEW_STORAGE_KEY, view);
        } catch (error) {
            // Приватный режим браузера может запрещать localStorage.
        }
    }

    function readSort() {
        try {
            var value = window.localStorage.getItem(SORT_STORAGE_KEY) || '';
            var match = /^(date|name|size):(asc|desc)$/.exec(value);

            if (match) {
                return { field: match[1], direction: match[2] };
            }
        } catch (error) {
            // Приватный режим браузера может запрещать localStorage.
        }

        return { field: 'date', direction: 'desc' };
    }

    function saveSort(sort) {
        try {
            window.localStorage.setItem(SORT_STORAGE_KEY, sort.field + ':' + sort.direction);
        } catch (error) {
            // Приватный режим браузера может запрещать localStorage.
        }
    }

    function applySort() {
        if (sortSelect) {
            sortSelect.value = state.sort.field + ':' + state.sort.direction;
        }
    }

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

    function raiseBackdrop() {
        var backdrop = document.querySelector('.modal-backdrop');

        if (backdrop) {
            backdrop.style.zIndex = '1395';
        }
    }

    function updateChrome() {
        var isCover = state.mode === 'cover';
        var title = modalEl ? modalEl.querySelector('#mediaManagerTitle') : null;

        if (title) {
            title.textContent = isCover ? 'Выбрать обложку' : 'Изображения статьи';
        }

        if (scopeHint) {
            scopeHint.textContent = state.scope === 'covers'
                ? 'Обложка — до 2 МБ. Файл будет обрезан до 1360×480 и сжат в JPEG (до 512 КБ).'
                : 'Изображение — до 5 МБ. Файл уменьшится до 1920 px и будет сжат (до 1 МБ).';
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

        applyView();
        applySort();

        if (unusedOnlyInput) {
            unusedOnlyInput.checked = state.unused;
        }

        if (uploadInput) {
            uploadInput.value = '';
        }

        applyTab();
    }

    function applyTab() {
        var trash = state.tab === 'trash' && trashTab !== null;

        filesOnlyElements.forEach(function (element) {
            element.hidden = trash && element !== uploadInput;
        });

        tabs.forEach(function (tab) {
            var active = !trash && tab.getAttribute('data-scope') === state.scope;
            tab.classList.toggle('is-active', active);
            tab.setAttribute('aria-selected', active ? 'true' : 'false');
        });

        if (trashTab) {
            trashTab.classList.toggle('is-active', trash);
            trashTab.setAttribute('aria-selected', trash ? 'true' : 'false');
        }

        if (grid) {
            grid.hidden = trash;
        }

        if (trash) {
            if (empty) {
                empty.hidden = true;
            }

            if (loadMoreBtn) {
                loadMoreBtn.hidden = true;
            }
        }

        if (trashPanel) {
            trashPanel.hidden = !trash;
        }

        renderBulkBar();
    }

    function applyView() {
        if (grid) {
            grid.classList.toggle('is-list', state.view === 'list');
        }

        viewButtons.forEach(function (button) {
            var active = button.getAttribute('data-view') === state.view;
            button.classList.toggle('is-active', active);
            button.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
    }

    function setView(view) {
        state.view = view === 'list' ? 'list' : 'tiles';
        saveView(state.view);
        applyView();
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

    function renderBreadcrumbs() {
        if (!breadcrumbs) {
            return;
        }

        breadcrumbs.innerHTML = '';
        var root = document.createElement('button');
        root.type = 'button';
        root.className = 'media-crumb';
        root.textContent = state.scope === 'covers' ? 'Обложки' : 'Изображения';
        root.addEventListener('click', function () {
            navigate('');
        });
        breadcrumbs.appendChild(root);

        if (state.path === '') {
            root.classList.add('is-current');
            root.setAttribute('aria-current', 'page');

            return;
        }

        var parts = state.path.split('/');
        var current = '';

        parts.forEach(function (part, index) {
            current = current === '' ? part : current + '/' + part;

            var separator = document.createElement('span');
            separator.className = 'media-crumb-separator';
            separator.setAttribute('aria-hidden', 'true');
            separator.innerHTML = '<i class="bi bi-chevron-right"></i>';
            breadcrumbs.appendChild(separator);

            if (index === parts.length - 1) {
                var label = document.createElement('span');
                label.className = 'media-crumb is-current';
                label.setAttribute('aria-current', 'page');
                label.textContent = part;
                breadcrumbs.appendChild(label);

                return;
            }

            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'media-crumb';
            button.textContent = part;
            var targetPath = current;
            button.addEventListener('click', function () {
                navigate(targetPath);
            });
            breadcrumbs.appendChild(button);
        });
    }

    function iconButton(icon, title, className, handler) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'media-icon-btn ' + className;
        button.title = title;
        button.setAttribute('aria-label', title);
        button.innerHTML = '<i class="bi ' + icon + '" aria-hidden="true"></i>';
        button.addEventListener('click', function (event) {
            event.stopPropagation();
            handler();
        });

        return button;
    }

    function renderFolders(query) {
        var visible = state.folders.filter(function (folder) {
            return query === '' || folder.name.toLowerCase().indexOf(query) !== -1;
        });

        visible.forEach(function (folder) {
            var card = document.createElement('div');
            card.className = 'media-folder';
            card.setAttribute('data-path', folder.path);

            var main = document.createElement('button');
            main.type = 'button';
            main.className = 'media-folder-main';
            main.title = 'Открыть папку «' + folder.name + '»';
            main.innerHTML = '<span class="media-folder-icon"><i class="bi bi-folder-fill" aria-hidden="true"></i></span>';

            var body = document.createElement('span');
            body.className = 'media-folder-body';
            var name = document.createElement('span');
            name.className = 'media-folder-name';
            name.textContent = folder.name;
            var meta = document.createElement('span');
            meta.className = 'media-folder-meta';
            meta.textContent = folder.empty ? 'Пустая папка' : 'Папка';
            body.appendChild(name);
            body.appendChild(meta);
            main.appendChild(body);
            main.addEventListener('click', function () {
                navigate(folder.path);
            });
            card.appendChild(main);

            var actions = document.createElement('span');
            actions.className = 'media-folder-actions';
            actions.appendChild(iconButton('bi-pencil', 'Переименовать', 'is-edit', function () {
                showFolderForm('rename', folder);
            }));
            actions.appendChild(iconButton('bi-arrows-move', 'Переместить', 'is-move', function () {
                showFolderForm('move', folder);
            }));
            actions.appendChild(iconButton('bi-trash', 'Удалить', 'is-danger', function () {
                removeFolder(folder);
            }));
            card.appendChild(actions);

            card.addEventListener('dragover', function (event) {
                if (state.dragItem === null) {
                    return;
                }

                event.preventDefault();

                if (event.dataTransfer) {
                    event.dataTransfer.dropEffect = 'move';
                }

                card.classList.add('is-dragover');
            });
            card.addEventListener('dragleave', function () {
                card.classList.remove('is-dragover');
            });
            card.addEventListener('drop', function (event) {
                if (state.dragItem === null) {
                    return;
                }

                event.preventDefault();
                card.classList.remove('is-dragover');
                var item = state.dragItem;
                state.dragItem = null;
                moveFileTo(item, folder.path);
            });

            grid.appendChild(card);
        });

        return visible.length;
    }

    function renderFiles(query) {
        var visible = state.items.filter(function (item) {
            return query === '' || item.name.toLowerCase().indexOf(query) !== -1;
        });

        visible.forEach(function (item) {
            var wrapper = document.createElement('div');
            wrapper.className = 'media-file';
            wrapper.setAttribute('data-path', item.path);

            var card = document.createElement('button');
            card.type = 'button';
            card.className = 'media-card';
            card.setAttribute('data-path', item.path);
            card.setAttribute('aria-pressed', 'false');

            var thumb = document.createElement('span');
            thumb.className = 'media-card-thumb';
            var image = document.createElement('img');
            image.src = item.thumb_url || item.url;
            image.alt = '';
            image.loading = 'lazy';
            image.decoding = 'async';

            if (item.thumb_url_2x) {
                image.srcset = item.thumb_url_2x + ' 2x';
            }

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
            var usage = document.createElement('span');
            usage.className = 'media-card-usage' + (item.usages > 0 ? ' is-used' : '');
            usage.textContent = item.usages > 0 ? usageLabel(item.usages) : 'Не используется';
            usage.title = item.usages > 0
                ? 'Используется в ' + item.usages + ' ' + articleWord(item.usages)
                : 'Не используется ни в одной статье';
            body.appendChild(name);
            body.appendChild(meta);
            body.appendChild(usage);

            if (item.alt || item.caption) {
                var caption = document.createElement('span');
                caption.className = 'media-card-caption';
                caption.textContent = item.caption ? item.caption : 'Alt: ' + item.alt;
                caption.title = item.alt && item.caption
                    ? 'Alt: ' + item.alt + '\nПодпись: ' + item.caption
                    : caption.textContent;
                body.appendChild(caption);
            }

            card.appendChild(thumb);
            card.appendChild(body);
            card.addEventListener('click', function () {
                setSelection(item);
            });
            card.addEventListener('dblclick', function () {
                setSelection(item);
                choose();
            });
            wrapper.appendChild(card);

            if (!isModal) {
                var checkbox = document.createElement('input');
                checkbox.type = 'checkbox';
                checkbox.className = 'media-select';
                checkbox.checked = state.checked[item.path] === true;
                checkbox.setAttribute('aria-label', 'Выбрать файл «' + item.name + '»');
                checkbox.addEventListener('click', function (event) {
                    event.stopPropagation();
                });
                checkbox.addEventListener('change', function () {
                    setChecked(item.path, checkbox.checked);
                });
                wrapper.appendChild(checkbox);
            }

            var actions = document.createElement('span');
            actions.className = 'media-file-actions';

            actions.appendChild(iconButton('bi-card-text', 'Alt-текст и подпись', 'is-metadata', function () {
                showMetadataForm(item);
            }));

            if (!isModal) {
                actions.appendChild(iconButton('bi-pencil', 'Переименовать файл', 'is-edit', function () {
                    showFileForm('rename', item);
                }));
                actions.appendChild(iconButton('bi-arrows-move', 'Переместить файл', 'is-move', function () {
                    showFileForm('move', item);
                }));
                actions.appendChild(iconButton('bi-link-45deg', 'Скопировать ссылку', 'media-file-copy', function () {
                    copyLink(item);
                }));
            }

            actions.appendChild(iconButton('bi-trash', 'Удалить файл', 'is-danger', function () {
                removeFile(item);
            }));
            wrapper.appendChild(actions);

            if (!isModal) {
                wrapper.setAttribute('draggable', 'true');
                wrapper.addEventListener('dragstart', function (event) {
                    state.dragItem = item;

                    if (event.dataTransfer) {
                        event.dataTransfer.effectAllowed = 'move';
                        event.dataTransfer.setData('text/plain', item.path);
                    }
                });
                wrapper.addEventListener('dragend', function () {
                    state.dragItem = null;
                });
            }

            grid.appendChild(wrapper);
        });

        return visible.length;
    }

    function articleWord(count) {
        return count % 10 === 1 && count % 100 !== 11 ? 'статье' : 'статьях';
    }

    function usageLabel(count) {
        var mod10 = count % 10;
        var mod100 = count % 100;
        var word = 'статей';

        if (mod10 === 1 && mod100 !== 11) {
            word = 'статья';
        } else if (mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14)) {
            word = 'статьи';
        }

        return count + ' ' + word;
    }

    function renderFooter() {
        if (state.tab === 'trash') {
            if (countLabel) {
                countLabel.textContent = state.trashItems.length > 0
                    ? 'Файлов в корзине: ' + state.trashItems.length
                    : '';
            }

            if (loadMoreBtn) {
                loadMoreBtn.hidden = true;
            }

            return;
        }

        if (countLabel) {
            countLabel.textContent = state.total > 0
                ? 'Показано ' + state.items.length + ' из ' + state.total
                : '';
        }

        if (loadMoreBtn) {
            loadMoreBtn.hidden = !state.hasMore;
        }
    }

    function renderBulkBar() {
        if (!bulkBar) {
            return;
        }

        var trash = state.tab === 'trash';
        var count = getCheckedPaths().length;
        bulkBar.hidden = trash || state.items.length === 0;

        if (bulkCount) {
            bulkCount.textContent = 'Выбрано: ' + count;
        }

        if (bulkDeleteBtn) {
            bulkDeleteBtn.disabled = count === 0;
        }

        if (bulkMoveBtn) {
            bulkMoveBtn.disabled = count === 0;
        }

        if (bulkClearBtn) {
            bulkClearBtn.hidden = count === 0;
        }

        if (bulkSelectAllBtn) {
            bulkSelectAllBtn.disabled = state.items.length === 0 || count === state.items.length;
        }
    }

    function getCheckedPaths() {
        return state.items
            .filter(function (item) {
                return state.checked[item.path] === true;
            })
            .map(function (item) {
                return item.path;
            });
    }

    function syncCheckboxes() {
        if (!grid) {
            return;
        }

        Array.prototype.slice.call(grid.querySelectorAll('.media-file')).forEach(function (wrapper) {
            var checkbox = wrapper.querySelector('.media-select');

            if (checkbox) {
                checkbox.checked = state.checked[wrapper.getAttribute('data-path')] === true;
            }
        });
    }

    function setChecked(path, checked) {
        if (checked) {
            state.checked[path] = true;
        } else {
            delete state.checked[path];
        }

        renderBulkBar();
    }

    function clearChecked() {
        state.checked = {};
        syncCheckboxes();
        renderBulkBar();
    }

    function selectAllLoaded() {
        state.items.forEach(function (item) {
            state.checked[item.path] = true;
        });
        syncCheckboxes();
        renderBulkBar();
    }

    function bulkReportMessage(verb, primary, report) {
        var parts = [verb + ': ' + Number(primary || 0)];
        var skipped = Number(report && report.skipped || 0);
        var failed = Number(report && report.failed || 0);

        if (skipped > 0) {
            parts.push('пропущено: ' + skipped);
        }

        if (failed > 0) {
            parts.push('ошибок: ' + failed);
        }

        return parts.join(', ') + '.';
    }

    function bulkDeleteSelected() {
        var paths = getCheckedPaths();

        if (paths.length === 0) {
            return;
        }

        if (paths.length > 100) {
            setStatus('За один раз можно удалить не более 100 файлов.', 'error');
            return;
        }

        if (!window.adminConfirm('Переместить выбранные файлы (' + paths.length + ') в корзину? Используемые файлы будут пропущены.')) {
            return;
        }

        setStatus('Удаление файлов…', 'info');

        postJson(bulkDeleteUrl, { scope: state.scope, paths: paths })
            .then(function (report) {
                state.checked = {};

                return loadItems().then(function () {
                    setStatus(bulkReportMessage('Удалено', report && report.deleted, report || {}), 'success');
                });
            })
            .catch(function (error) {
                setStatus(error.message || 'Не удалось удалить файлы.', 'error');
            });
    }

    function showBulkMoveForm() {
        if (!folderForm) {
            return;
        }

        var paths = getCheckedPaths();

        if (paths.length === 0) {
            return;
        }

        if (paths.length > 50) {
            setStatus('За один раз можно переместить не более 50 файлов.', 'error');
            return;
        }

        state.folderForm = {
            mode: 'move-bulk',
            path: '',
            paths: paths,
            item: null
        };

        folderFormTitle.textContent = 'Переместить выбранные файлы';
        folderNameInput.hidden = true;
        folderNameInput.value = '';

        if (nameSuffix) {
            nameSuffix.hidden = true;
        }

        folderTargetSelect.hidden = false;
        folderTargetSelect.innerHTML = '';

        if (formHint) {
            formHint.textContent = 'Выбрано файлов: ' + paths.length
                + '. За один раз можно переместить до 50 файлов, ссылки в статьях обновятся автоматически.';
        }

        folderForm.hidden = false;
        loadMoveTargets(null);

        window.setTimeout(function () {
            folderTargetSelect.focus();
        }, 0);
    }

    function render() {
        if (!grid || !empty) {
            return;
        }

        if (state.tab === 'trash') {
            return;
        }

        grid.innerHTML = '';
        var query = state.query.trim().toLowerCase();
        var folderCount = renderFolders(query);
        var fileCount = renderFiles(query);

        var isEmpty = state.folders.length === 0 && state.total === 0;
        empty.hidden = folderCount + fileCount !== 0;
        empty.querySelector('p').textContent = isEmpty
            ? 'В этой папке пока пусто.'
            : 'По запросу ничего не найдено.';
        empty.querySelector('span').textContent = isEmpty
            ? 'Загрузите изображение или создайте папку.'
            : 'Попробуйте изменить поисковый запрос.';

        renderBreadcrumbs();
        renderFooter();
        renderBulkBar();

        if (state.selected !== null) {
            var current = state.items.find(function (item) {
                return item.path === state.selected.path;
            });
            setSelection(current || state.selected);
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

    function requestJson(url, options) {
        options = options || {};
        options.headers = options.headers || {};
        options.headers.Accept = 'application/json';
        options.credentials = 'same-origin';

        if (options.method && options.method !== 'GET') {
            options.headers['X-CSRF-Token'] = csrfToken;
        }

        return fetch(url, options).then(readJson);
    }

    function postJson(url, payload) {
        var data = new URLSearchParams();
        data.append('_token', csrfToken);

        Object.keys(payload).forEach(function (key) {
            var value = payload[key];

            if (Array.isArray(value)) {
                value.forEach(function (entry) {
                    data.append(key + '[]', entry);
                });

                return;
            }

            data.append(key, value);
        });

        return requestJson(url, {
            method: 'POST',
            body: data,
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
            }
        });
    }

    function listQuery(page) {
        var params = new window.URLSearchParams();
        params.set('scope', state.scope);

        if (state.path !== '') {
            params.set('path', state.path);
        }

        if (state.query !== '') {
            params.set('q', state.query);
        }

        params.set('sort', state.sort.field);
        params.set('dir', state.sort.direction);
        params.set('page', String(page));
        params.set('per_page', String(state.perPage));

        if (state.unused) {
            params.set('unused', '1');
        }

        return params.toString();
    }

    function loadItems(options) {
        options = options || {};
        var append = options.append === true;
        var page = append ? state.page + 1 : 1;

        setStatus('Загрузка…', 'info');

        return requestJson(listUrl + '?' + listQuery(page))
            .then(function (data) {
                var items = Array.isArray(data.items) ? data.items : [];
                var folders = Array.isArray(data.folders) ? data.folders : [];

                state.items = append ? state.items.concat(items) : items;
                state.folders = folders;
                state.path = typeof data.path === 'string' ? data.path : '';

                if (!append) {
                    var visiblePaths = {};
                    items.forEach(function (item) {
                        if (state.checked[item.path]) {
                            visiblePaths[item.path] = true;
                        }
                    });
                    state.checked = visiblePaths;
                }

                state.page = Number(data.page) || page;
                state.total = Number(data.total) || 0;
                state.hasMore = data.has_more === true;
                setStatus('');
                render();
            })
            .catch(function (error) {
                if (!append) {
                    state.items = [];
                    state.folders = [];
                    state.checked = {};
                    state.total = 0;
                    state.hasMore = false;
                }

                render();
                setStatus(error.message || 'Не удалось загрузить медиатеку.', 'error');
            });
    }

    function navigate(path) {
        state.path = path || '';
        state.selected = null;
        state.checked = {};
        closeFolderForm();
        closeMetadataForm();
        loadItems();
    }

    function setScope(scope) {
        state.tab = 'files';
        state.scope = scope === 'covers' ? 'covers' : 'editor';
        state.path = '';
        state.query = '';
        state.selected = null;
        state.checked = {};

        if (searchInput) {
            searchInput.value = '';
        }

        closeFolderForm();
        closeMetadataForm();
        updateChrome();

        return loadItems();
    }

    function renderTrash() {
        if (!trashGrid || !trashEmpty) {
            return;
        }

        trashGrid.innerHTML = '';

        if (trashTtl) {
            trashTtl.textContent = String(state.trashTtl);
        }

        var items = state.trashItems;
        trashGrid.hidden = items.length === 0;
        trashEmpty.hidden = items.length !== 0;

        if (trashEmptyBtn) {
            trashEmptyBtn.disabled = items.length === 0;
        }

        items.forEach(function (item) {
            var wrapper = document.createElement('div');
            wrapper.className = 'media-file media-trash-item';
            wrapper.setAttribute('data-id', item.id);

            var card = document.createElement('div');
            card.className = 'media-card media-trash-card';

            var thumb = document.createElement('span');
            thumb.className = 'media-card-thumb';

            if (item.thumb_url) {
                var image = document.createElement('img');
                image.src = item.thumb_url;
                image.alt = '';
                image.loading = 'lazy';
                image.decoding = 'async';
                thumb.appendChild(image);
            } else {
                var placeholder = document.createElement('span');
                placeholder.className = 'media-trash-placeholder';
                placeholder.innerHTML = '<i class="bi bi-image" aria-hidden="true"></i>';
                thumb.appendChild(placeholder);
            }

            var body = document.createElement('span');
            body.className = 'media-card-body';
            var name = document.createElement('span');
            name.className = 'media-card-name';
            name.textContent = item.name;
            name.title = item.name;
            var meta = document.createElement('span');
            meta.className = 'media-card-meta';
            meta.textContent = (item.scope === 'covers' ? 'Обложки' : 'Изображения статьи')
                + ' · ' + item.width + '×' + item.height + ' · ' + formatSize(item.size);
            var dates = document.createElement('span');
            dates.className = 'media-card-meta';
            dates.textContent = 'Удалён ' + formatDate(item.deleted_at) + ' · до ' + formatDate(item.expires_at);
            body.appendChild(name);
            body.appendChild(meta);
            body.appendChild(dates);

            var actions = document.createElement('span');
            actions.className = 'media-trash-actions';

            var restoreBtn = document.createElement('button');
            restoreBtn.type = 'button';
            restoreBtn.className = 'btn-outline-custom media-trash-action';
            restoreBtn.innerHTML = '<i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Восстановить';
            restoreBtn.addEventListener('click', function () {
                restoreTrashItem(item);
            });

            var deleteBtn = document.createElement('button');
            deleteBtn.type = 'button';
            deleteBtn.className = 'btn-outline-custom media-trash-action is-danger';
            deleteBtn.innerHTML = '<i class="bi bi-x-lg" aria-hidden="true"></i> Удалить навсегда';
            deleteBtn.addEventListener('click', function () {
                deleteTrashItem(item);
            });

            actions.appendChild(restoreBtn);
            actions.appendChild(deleteBtn);
            card.appendChild(thumb);
            card.appendChild(body);
            card.appendChild(actions);
            wrapper.appendChild(card);
            trashGrid.appendChild(wrapper);
        });

        renderFooter();
    }

    function loadTrash() {
        setStatus('Загрузка корзины…', 'info');

        return requestJson(trashUrl)
            .then(function (data) {
                state.trashItems = Array.isArray(data.items) ? data.items : [];
                state.trashTtl = Number(data.ttl_days) || 7;
                setStatus('');
                renderTrash();
            })
            .catch(function (error) {
                state.trashItems = [];
                renderTrash();
                setStatus(error.message || 'Не удалось загрузить корзину.', 'error');
            });
    }

    function restoreTrashItem(item) {
        setStatus('Восстановление файла…', 'info');

        postJson(trashRestoreUrl, { id: item.id })
            .then(function (response) {
                var restored = response && response.item;

                return loadTrash().then(function () {
                    setStatus(
                        response && response.renamed && restored
                            ? 'Файл восстановлен как «' + restored.name + '».'
                            : 'Файл восстановлен.',
                        'success'
                    );
                });
            })
            .catch(function (error) {
                setStatus(error.message || 'Не удалось восстановить файл.', 'error');
            });
    }

    function deleteTrashItem(item) {
        if (!window.adminConfirm('Удалить файл «' + item.name + '» навсегда? Восстановить его будет нельзя.')) {
            return;
        }

        setStatus('Удаление файла…', 'info');

        postJson(trashDeleteUrl, { id: item.id })
            .then(function () {
                return loadTrash().then(function () {
                    setStatus('Файл удалён навсегда.', 'success');
                });
            })
            .catch(function (error) {
                setStatus(error.message || 'Не удалось удалить файл.', 'error');
            });
    }

    function emptyTrash() {
        if (state.trashItems.length === 0) {
            return;
        }

        if (!window.adminConfirm('Очистить корзину? Все файлы будут удалены навсегда.')) {
            return;
        }

        setStatus('Очистка корзины…', 'info');

        postJson(trashEmptyUrl, {})
            .then(function () {
                return loadTrash().then(function () {
                    setStatus('Корзина очищена.', 'success');
                });
            })
            .catch(function (error) {
                setStatus(error.message || 'Не удалось очистить корзину.', 'error');
            });
    }

    function choose() {
        if (state.selected === null) {
            return;
        }

        var item = state.selected;

        if (!isModal) {
            window.open(item.url, '_blank', 'noopener');

            return;
        }

        var resolve = state.resolve;
        state.resolve = null;

        if (modal) {
            modal.hide();
        }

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
        state.tab = 'files';
        state.query = '';
        state.path = '';
        state.selected = null;
        state.checked = {};
        state.unused = false;

        if (searchInput) {
            searchInput.value = '';
        }

        state.scope = options.scope === 'covers' ? 'covers' : (state.mode === 'cover' ? 'covers' : 'editor');
        closeFolderForm();
        closeMetadataForm();
        updateChrome();
        loadItems();

        if (modal) {
            modal.show();
            raiseBackdrop();
        }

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
        data.append('path', state.path);
        data.append('file', file);

        setStatus('Загрузка файла…', 'info');

        requestJson(uploadUrl, {
            method: 'POST',
            body: data
        })
            .then(function (response) {
                return loadItems().then(function () {
                    var uploaded = state.items.find(function (item) {
                        return item.path === response.item.path;
                    }) || response.item;

                    if (uploaded) {
                        setSelection(uploaded);
                    }

                    var message = 'Файл загружен.';

                    if (response.item && typeof response.item.size === 'number' && response.item.size < file.size) {
                        message = 'Файл загружен и оптимизирован: '
                            + formatSize(file.size) + ' → ' + formatSize(response.item.size) + '.';
                    }

                    setStatus(message, 'success');
                });
            })
            .catch(function (error) {
                setStatus(error.message || 'Не удалось загрузить файл.', 'error');
            });
    }

    function removeFile(item) {
        if (!window.adminConfirm('Переместить файл «' + item.name + '» в корзину?')) {
            return;
        }

        setStatus('Удаление файла…', 'info');

        postJson(deleteUrl, { scope: state.scope, path: item.path })
            .then(function () {
                if (state.selected !== null && state.selected.path === item.path) {
                    state.selected = null;
                }

                if (state.metadataItem !== null && state.metadataItem.path === item.path) {
                    closeMetadataForm();
                }

                delete state.checked[item.path];

                return loadItems().then(function () {
                    setStatus('Файл перемещён в корзину.', 'success');
                });
            })
            .catch(function (error) {
                setStatus(error.message || 'Не удалось удалить файл.', 'error');
            });
    }

    function moveFileTo(item, target) {
        if (target === state.path) {
            return;
        }

        setStatus('Перемещение файла…', 'info');

        postJson(moveUrl, { scope: state.scope, path: item.path, target: target })
            .then(function (response) {
                if (state.selected !== null && state.selected.path === item.path) {
                    state.selected = response.item || null;
                }

                var affected = response && Number(response.affected_articles || 0);

                return loadItems().then(function () {
                    setStatus(
                        affected > 0
                            ? 'Файл перемещён. Ссылки обновлены в статьях: ' + affected + '.'
                            : 'Файл перемещён.',
                        'success'
                    );
                });
            })
            .catch(function (error) {
                setStatus(error.message || 'Не удалось переместить файл.', 'error');
            });
    }

    function copyLink(item) {
        var url;

        try {
            url = new URL(item.url, window.location.origin).href;
        } catch (error) {
            url = item.url;
        }

        var done = function () {
            setStatus('Ссылка скопирована: ' + url, 'success');
        };

        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
            navigator.clipboard.writeText(url).then(done, function () {
                if (legacyCopy(url)) {
                    done();
                } else {
                    setStatus('Не удалось скопировать ссылку.', 'error');
                }
            });

            return;
        }

        if (legacyCopy(url)) {
            done();
        } else {
            setStatus('Не удалось скопировать ссылку.', 'error');
        }
    }

    function legacyCopy(text) {
        var field = document.createElement('textarea');
        field.value = text;
        field.setAttribute('readonly', '');
        field.style.position = 'fixed';
        field.style.opacity = '0';
        document.body.appendChild(field);
        field.select();

        var copied = false;

        try {
            copied = document.execCommand('copy');
        } catch (error) {
            copied = false;
        }

        document.body.removeChild(field);

        return copied;
    }

    function removeFolder(folder) {
        if (!window.adminConfirm('Удалить папку «' + folder.name + '»? Удалить можно только пустую папку.')) {
            return;
        }

        setStatus('Удаление папки…', 'info');

        postJson(deleteFolderUrl, { scope: state.scope, path: folder.path })
            .then(function () {
                return loadItems().then(function () {
                    setStatus('Папка удалена.', 'success');
                });
            })
            .catch(function (error) {
                setStatus(error.message || 'Не удалось удалить папку.', 'error');
            });
    }

    function closeFolderForm() {
        state.folderForm = null;

        if (folderForm) {
            folderForm.hidden = true;
        }

        if (nameSuffix) {
            nameSuffix.hidden = true;
        }
    }

    function showFolderForm(mode, folder) {
        if (!folderForm) {
            return;
        }

        state.folderForm = {
            mode: mode,
            path: folder ? folder.path : '',
            item: null
        };

        folderFormTitle.textContent = mode === 'create'
            ? 'Новая папка'
            : (mode === 'rename' ? 'Переименовать папку' : 'Переместить папку');
        folderNameInput.hidden = mode === 'move';
        folderNameInput.maxLength = 64;
        folderNameInput.value = mode === 'rename' && folder ? folder.name : '';

        if (nameSuffix) {
            nameSuffix.hidden = true;
        }

        folderTargetSelect.hidden = mode !== 'move';
        folderTargetSelect.innerHTML = '';

        if (formHint) {
            formHint.textContent = 'Латиница, цифры, дефис и подчёркивание. До 5 уровней вложенности.';
        }

        folderForm.hidden = false;

        if (mode === 'move') {
            loadMoveTargets(folder || null);
        }

        window.setTimeout(function () {
            if (mode === 'move') {
                folderTargetSelect.focus();
            } else {
                folderNameInput.focus();
            }
        }, 0);
    }

    function showMetadataForm(item) {
        if (!metadataForm) {
            return;
        }

        closeFolderForm();
        state.metadataItem = item;

        if (metadataTitle) {
            metadataTitle.textContent = 'Метаданные файла';
        }

        if (metadataFileName) {
            metadataFileName.textContent = item.name;
        }

        if (metadataAltInput) {
            metadataAltInput.value = item.alt || '';
        }

        if (metadataCaptionInput) {
            metadataCaptionInput.value = item.caption || '';
        }

        metadataForm.hidden = false;
        setSelection(item);

        window.setTimeout(function () {
            if (metadataAltInput) {
                metadataAltInput.focus();
                metadataAltInput.select();
            }
        }, 0);
    }

    function closeMetadataForm() {
        state.metadataItem = null;

        if (metadataForm) {
            metadataForm.hidden = true;
        }
    }

    function submitMetadataForm(event) {
        event.preventDefault();

        var item = state.metadataItem;

        if (item === null) {
            return;
        }

        var alt = metadataAltInput ? metadataAltInput.value : '';
        var caption = metadataCaptionInput ? metadataCaptionInput.value : '';

        setStatus('Сохранение метаданных…', 'info');

        postJson(metadataUrl, {
            scope: state.scope,
            path: item.path,
            alt: alt,
            caption: caption
        })
            .then(function (response) {
                var updated = response && response.item ? response.item : Object.assign({}, item, {
                    alt: alt,
                    caption: caption
                });

                state.items = state.items.map(function (entry) {
                    return entry.path === item.path ? updated : entry;
                });

                if (state.selected !== null && state.selected.path === item.path) {
                    state.selected = updated;
                }

                closeMetadataForm();
                render();
                setStatus('Метаданные сохранены.', 'success');
            })
            .catch(function (error) {
                setStatus(error.message || 'Не удалось сохранить метаданные.', 'error');
            });
    }

    function showFileForm(mode, item) {
        if (!folderForm) {
            return;
        }

        var dot = item.name.lastIndexOf('.');
        var extension = dot > 0 ? item.name.slice(dot) : '';
        var moving = mode === 'move';

        state.folderForm = {
            mode: moving ? 'move-file' : 'rename-file',
            path: item.path,
            item: item
        };

        folderFormTitle.textContent = moving ? 'Переместить файл' : 'Переименовать файл';
        folderNameInput.hidden = moving;
        folderNameInput.maxLength = 120;
        folderNameInput.value = moving
            ? ''
            : (dot > 0 ? item.name.slice(0, dot) : item.name);

        if (nameSuffix) {
            nameSuffix.textContent = extension;
            nameSuffix.hidden = moving || extension === '';
        }

        folderTargetSelect.hidden = !moving;
        folderTargetSelect.innerHTML = '';

        if (formHint) {
            formHint.textContent = moving
                ? 'Файл переместится в выбранную папку, ссылки в статьях обновятся автоматически.'
                : 'Меняется только имя, расширение ' + extension + ' сохранится.';
        }

        folderForm.hidden = false;

        if (moving) {
            loadMoveTargets(null);
        }

        window.setTimeout(function () {
            if (moving) {
                folderTargetSelect.focus();
            } else {
                folderNameInput.focus();
                folderNameInput.select();
            }
        }, 0);
    }

    function loadMoveTargets(folder) {
        folderTargetSelect.disabled = true;
        folderTargetSelect.innerHTML = '<option value="">Корень раздела</option>';

        requestJson(foldersUrl + '?scope=' + encodeURIComponent(state.scope))
            .then(function (data) {
                var folders = Array.isArray(data.folders) ? data.folders : [];
                var options = ['<option value="">Корень раздела</option>'];

                folders.forEach(function (candidate) {
                    if (
                        folder !== null
                        && (candidate.path === folder.path || candidate.path.indexOf(folder.path + '/') === 0)
                    ) {
                        return;
                    }

                    var indent = new Array((candidate.depth || 1)).join('— ') + ' ';
                    options.push('<option value="' + escapeAttribute(candidate.path) + '">' + indent + escapeHtml(candidate.name) + '</option>');
                });

                folderTargetSelect.innerHTML = options.join('');
                folderTargetSelect.disabled = false;
            })
            .catch(function (error) {
                folderTargetSelect.disabled = false;
                setStatus(error.message || 'Не удалось загрузить список папок.', 'error');
            });
    }

    function escapeHtml(value) {
        return String(value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function escapeAttribute(value) {
        return escapeHtml(value).replace(/'/g, '&#39;');
    }

    function submitFolderForm(event) {
        event.preventDefault();

        if (state.folderForm === null) {
            return;
        }

        var form = state.folderForm;
        var mode = form.mode;
        var payload = { scope: state.scope };
        var url;
        var successMessage;
        var isFile = mode === 'rename-file' || mode === 'move-file';

        if (mode === 'create') {
            payload.path = state.path;
            payload.name = folderNameInput.value;
            url = createFolderUrl;
            successMessage = 'Папка создана.';
        } else if (mode === 'rename') {
            payload.path = form.path;
            payload.name = folderNameInput.value;
            url = renameFolderUrl;
            successMessage = 'Папка переименована.';
        } else if (mode === 'move') {
            payload.path = form.path;
            payload.target = folderTargetSelect.value;
            url = moveFolderUrl;
            successMessage = 'Папка перемещена.';
        } else if (mode === 'rename-file') {
            payload.path = form.path;
            payload.name = folderNameInput.value;
            url = renameUrl;
            successMessage = 'Файл переименован.';
        } else if (mode === 'move-bulk') {
            payload.paths = form.paths;
            payload.target = folderTargetSelect.value;
            url = bulkMoveUrl;
            successMessage = 'Файлы перемещены.';
        } else {
            payload.path = form.path;
            payload.target = folderTargetSelect.value;
            url = moveUrl;
            successMessage = 'Файл перемещён.';
        }

        setStatus('Сохранение…', 'info');

        postJson(url, payload)
            .then(function (response) {
                if (mode === 'move-bulk') {
                    state.checked = {};
                    closeFolderForm();

                    return loadItems().then(function () {
                        setStatus(
                            bulkReportMessage('Перемещено', response && response.moved, response || {}),
                            'success'
                        );
                    });
                }

                var affected = response && Number(response.affected_articles || 0);

                if (isFile && state.selected !== null && state.selected.path === form.path) {
                    state.selected = response.item || null;
                } else if (!isFile) {
                    state.selected = null;
                }

                closeFolderForm();

                return loadItems().then(function () {
                    setStatus(
                        affected > 0
                            ? successMessage + ' Ссылки обновлены в статьях: ' + affected + '.'
                            : successMessage,
                        'success'
                    );
                });
            })
            .catch(function (error) {
                setStatus(error.message || 'Не удалось выполнить действие.', 'error');
            });
    }

    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () {
            setScope(tab.getAttribute('data-scope'));
        });
    });

    if (trashTab) {
        trashTab.addEventListener('click', function () {
            state.tab = 'trash';
            state.selected = null;
            closeFolderForm();
            closeMetadataForm();
            applyTab();
            loadTrash();
        });
    }

    if (trashEmptyBtn) {
        trashEmptyBtn.addEventListener('click', emptyTrash);
    }

    if (bulkSelectAllBtn) {
        bulkSelectAllBtn.addEventListener('click', selectAllLoaded);
    }

    if (bulkClearBtn) {
        bulkClearBtn.addEventListener('click', clearChecked);
    }

    if (bulkDeleteBtn) {
        bulkDeleteBtn.addEventListener('click', bulkDeleteSelected);
    }

    if (bulkMoveBtn) {
        bulkMoveBtn.addEventListener('click', showBulkMoveForm);
    }

    viewButtons.forEach(function (button) {
        button.addEventListener('click', function () {
            setView(button.getAttribute('data-view'));
        });
    });

    if (searchInput) {
        searchInput.addEventListener('input', function () {
            window.clearTimeout(searchTimer);
            searchTimer = window.setTimeout(function () {
                state.query = searchInput.value.trim();
                state.page = 1;
                loadItems();
            }, 300);
        });
    }

    if (sortSelect) {
        sortSelect.addEventListener('change', function () {
            var parts = sortSelect.value.split(':');
            state.sort = { field: parts[0], direction: parts[1] };
            saveSort(state.sort);
            loadItems();
        });
    }

    if (unusedOnlyInput) {
        unusedOnlyInput.addEventListener('change', function () {
            state.unused = unusedOnlyInput.checked;
            loadItems();
        });
    }

    if (loadMoreBtn) {
        loadMoreBtn.addEventListener('click', function () {
            loadMoreBtn.disabled = true;
            loadItems({ append: true }).then(function () {
                loadMoreBtn.disabled = false;
            });
        });
    }

    if (selectBtn) {
        selectBtn.addEventListener('click', choose);
    }

    if (newFolderBtn) {
        newFolderBtn.addEventListener('click', function () {
            showFolderForm('create', null);
        });
    }

    if (folderCancelBtn) {
        folderCancelBtn.addEventListener('click', closeFolderForm);
    }

    if (folderForm) {
        folderForm.addEventListener('submit', submitFolderForm);
    }

    if (metadataForm) {
        metadataForm.addEventListener('submit', submitMetadataForm);
    }

    if (metadataCancelBtn) {
        metadataCancelBtn.addEventListener('click', closeMetadataForm);
    }

    if (uploadInput) {
        uploadInput.addEventListener('change', function () {
            var file = uploadInput.files && uploadInput.files[0];
            uploadInput.value = '';

            if (file) {
                uploadFile(file);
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

    if (isModal) {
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
    } else {
        var params = new URLSearchParams(window.location.search);
        var scopeParam = params.get('scope');

        if (scopeParam === 'covers' || scopeParam === 'editor') {
            state.scope = scopeParam;
        }

        if (params.get('unused') === '1') {
            state.unused = true;
        }

        if (params.get('tab') === 'trash' && trashTab !== null) {
            state.tab = 'trash';
        }

        updateChrome();

        if (state.tab === 'trash') {
            loadTrash();
        } else {
            loadItems();
        }
    }
})();
