(function () {
    'use strict';

    var DESKTOP = window.matchMedia('(min-width: 992px)');
    var root = document.documentElement;

    // ===== Сайдбар: свёрнутый рельс и мобильный drawer =====
    function initSidebar() {
        var sidebar = document.getElementById('adminSidebar');
        var backdrop = document.getElementById('sidebarBackdrop');
        var openBtn = document.getElementById('sidebarOpen');
        var closeBtn = document.getElementById('sidebarClose');
        var toggleBtn = document.getElementById('sidebarToggle');
        var toggleIcon = document.getElementById('sidebarToggleIcon');
        var main = document.getElementById('adminMain');

        if (!sidebar || !openBtn) {
            return;
        }

        function isMobile() {
            return !DESKTOP.matches;
        }

        function isCollapsed() {
            return root.getAttribute('data-admin-sidebar') === 'collapsed';
        }

        function syncDesktopToggle() {
            if (!toggleBtn) {
                return;
            }
            var collapsed = isCollapsed();
            var label = collapsed ? 'Развернуть меню' : 'Свернуть меню';
            toggleBtn.setAttribute('aria-expanded', String(!collapsed));
            toggleBtn.setAttribute('aria-label', label);
            toggleBtn.setAttribute('title', label);
            if (toggleIcon) {
                toggleIcon.className = 'bi ' + (collapsed ? 'bi-layout-sidebar' : 'bi-layout-sidebar-inset');
            }
        }

        if (toggleBtn) {
            toggleBtn.addEventListener('click', function () {
                var next = isCollapsed() ? 'expanded' : 'collapsed';
                root.setAttribute('data-admin-sidebar', next);
                try {
                    localStorage.setItem('admin-sidebar', next);
                } catch (e) { }
                syncDesktopToggle();
            });
        }

        function focusableItems() {
            return Array.prototype.slice.call(sidebar.querySelectorAll(
                'a[href], button:not([disabled]), input, select, textarea, [tabindex]:not([tabindex="-1"])'
            )).filter(function (el) {
                return el.offsetParent !== null;
            });
        }

        function openSidebar() {
            sidebar.classList.add('is-open');
            if (backdrop) {
                backdrop.classList.add('is-open');
            }
            document.body.classList.add('admin-sidebar-open');
            openBtn.setAttribute('aria-expanded', 'true');
            if (main) {
                main.inert = true;
            }
            if (closeBtn) {
                window.requestAnimationFrame(function () {
                    closeBtn.focus();
                });
            }
        }

        function closeSidebar(returnFocus) {
            sidebar.classList.remove('is-open');
            if (backdrop) {
                backdrop.classList.remove('is-open');
            }
            document.body.classList.remove('admin-sidebar-open');
            openBtn.setAttribute('aria-expanded', 'false');
            if (main) {
                main.inert = false;
            }
            if (returnFocus) {
                openBtn.focus();
            }
        }

        openBtn.addEventListener('click', openSidebar);
        if (closeBtn) {
            closeBtn.addEventListener('click', function () {
                closeSidebar(true);
            });
        }
        if (backdrop) {
            backdrop.addEventListener('click', function () {
                closeSidebar(true);
            });
        }

        document.addEventListener('keydown', function (e) {
            if (!sidebar.classList.contains('is-open')) {
                return;
            }
            if (e.key === 'Escape') {
                closeSidebar(true);
                return;
            }
            if (e.key === 'Tab' && isMobile()) {
                var items = focusableItems();
                if (!items.length) {
                    return;
                }
                var first = items[0];
                var last = items[items.length - 1];
                if (e.shiftKey && document.activeElement === first) {
                    e.preventDefault();
                    last.focus();
                } else if (!e.shiftKey && document.activeElement === last) {
                    e.preventDefault();
                    first.focus();
                }
            }
        });

        sidebar.addEventListener('click', function (e) {
            var link = e.target.closest('a[href]');
            if (link && isMobile()) {
                closeSidebar(false);
            }
        });

        function onBreakpointChange() {
            if (!isMobile()) {
                closeSidebar(false);
            }
            syncDesktopToggle();
        }

        if (DESKTOP.addEventListener) {
            DESKTOP.addEventListener('change', onBreakpointChange);
        } else if (DESKTOP.addListener) {
            DESKTOP.addListener(onBreakpointChange);
        }

        syncDesktopToggle();
    }

    // ===== Таблица публикаций =====
    function initPosts() {
        var table = document.getElementById('postsTable');
        if (!table) {
            return;
        }

        var tbody = table.querySelector('tbody');
        var search = document.getElementById('postSearch');
        var statusButtons = Array.prototype.slice.call(document.querySelectorAll('.filter-btn'));
        var resetBtn = document.getElementById('resetFilters');
        var resetEmpty = document.getElementById('resetEmpty');
        var countEl = document.getElementById('tableCount');
        var emptyEl = document.getElementById('postsEmpty');
        var wrapEl = document.getElementById('postsTableWrap');
        var pagEl = document.getElementById('postsPagination');
        var pagInfo = document.getElementById('paginationInfo');
        var pagButtons = document.getElementById('paginationButtons');
        var collator = new Intl.Collator('ru', { sensitivity: 'base' });
        var perPage = 5;
        var rows = [];
        var state = {
            query: '',
            status: 'all',
            sortKey: null,
            sortDir: 'asc',
            page: 1
        };

        function refreshRows() {
            rows = Array.prototype.slice.call(tbody.querySelectorAll('tr'));
        }

        function rowValue(row, key) {
            return (row.getAttribute('data-' + key) || '').toLowerCase();
        }

        function plural(n) {
            var n10 = n % 10;
            var n100 = n % 100;
            if (n10 === 1 && n100 !== 11) {
                return n + ' статья';
            }
            if (n10 >= 2 && n10 <= 4 && (n100 < 12 || n100 > 14)) {
                return n + ' статьи';
            }
            return n + ' статей';
        }

        function filteredRows() {
            var query = state.query.trim().toLowerCase();
            var list = rows.filter(function (row) {
                var matchesStatus = state.status === 'all' || row.getAttribute('data-status') === state.status;
                var matchesQuery = !query || rowValue(row, 'title').indexOf(query) !== -1;
                return matchesStatus && matchesQuery;
            });

            if (state.sortKey) {
                list.sort(function (a, b) {
                    var result;
                    if (state.sortKey === 'date') {
                        result = rowValue(a, 'date') < rowValue(b, 'date') ? -1 : (rowValue(a, 'date') > rowValue(b, 'date') ? 1 : 0);
                    } else {
                        result = collator.compare(a.getAttribute('data-title') || '', b.getAttribute('data-title') || '');
                    }
                    return state.sortDir === 'asc' ? result : -result;
                });
            }

            return list;
        }

        function updateSortUi() {
            Array.prototype.forEach.call(document.querySelectorAll('.sort-btn'), function (btn) {
                var key = btn.getAttribute('data-sort');
                var active = state.sortKey === key;
                var icon = btn.querySelector('i');
                var th = btn.closest('th');

                btn.setAttribute('data-active', active ? 'true' : 'false');
                if (th) {
                    th.setAttribute('aria-sort', active ? (state.sortDir === 'asc' ? 'ascending' : 'descending') : 'none');
                }
                if (icon) {
                    icon.className = 'bi ' + (active ? (state.sortDir === 'asc' ? 'bi-arrow-up' : 'bi-arrow-down') : 'bi-arrow-down-up');
                }
            });
        }

        function updateResetVisibility() {
            if (!resetBtn) {
                return;
            }
            resetBtn.hidden = !(state.query || state.status !== 'all');
        }

        function setStatus(status) {
            state.status = status;
            state.page = 1;
            statusButtons.forEach(function (btn) {
                var active = btn.getAttribute('data-status') === status;
                btn.classList.toggle('active', active);
                btn.setAttribute('aria-pressed', String(active));
            });
        }

        function renderPagination(totalPages) {
            if (!pagButtons) {
                return;
            }
            pagButtons.innerHTML = '';

            function makeButton(label, page, options) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'pagination-btn';
                btn.textContent = label;
                if (options && options.ariaLabel) {
                    btn.setAttribute('aria-label', options.ariaLabel);
                }
                if (options && options.current) {
                    btn.setAttribute('aria-current', 'page');
                }
                if (options && options.disabled) {
                    btn.disabled = true;
                } else {
                    btn.setAttribute('data-page', String(page));
                }
                pagButtons.appendChild(btn);
            }

            makeButton('‹', state.page - 1, {
                ariaLabel: 'Предыдущая страница',
                disabled: state.page <= 1
            });

            for (var page = 1; page <= totalPages; page += 1) {
                makeButton(String(page), page, {
                    ariaLabel: 'Страница ' + page,
                    current: page === state.page
                });
            }

            makeButton('›', state.page + 1, {
                ariaLabel: 'Следующая страница',
                disabled: state.page >= totalPages
            });
        }

        function render() {
            var list = filteredRows();
            var totalPages = Math.max(1, Math.ceil(list.length / perPage));

            if (state.page > totalPages) {
                state.page = totalPages;
            }

            var start = (state.page - 1) * perPage;
            var visible = list.slice(start, start + perPage);

            list.forEach(function (row) {
                tbody.appendChild(row);
            });

            rows.forEach(function (row) {
                row.hidden = true;
            });
            visible.forEach(function (row) {
                row.hidden = false;
            });

            if (countEl) {
                countEl.textContent = plural(list.length);
            }

            var isEmpty = list.length === 0;
            if (emptyEl) {
                emptyEl.hidden = !isEmpty;
            }
            if (wrapEl) {
                wrapEl.hidden = isEmpty;
            }
            if (pagEl) {
                pagEl.hidden = isEmpty || totalPages <= 1;
            }
            if (pagInfo) {
                pagInfo.textContent = 'Страница ' + state.page + ' из ' + totalPages;
            }

            renderPagination(totalPages);
            updateSortUi();
            updateResetVisibility();
        }

        function resetFilters() {
            state.query = '';
            state.page = 1;
            if (search) {
                search.value = '';
            }
            setStatus('all');
            render();
        }

        if (search) {
            search.addEventListener('input', function () {
                state.query = search.value;
                state.page = 1;
                render();
            });
        }

        statusButtons.forEach(function (btn) {
            btn.addEventListener('click', function () {
                setStatus(btn.getAttribute('data-status'));
                render();
            });
        });

        Array.prototype.forEach.call(document.querySelectorAll('.sort-btn'), function (btn) {
            btn.addEventListener('click', function () {
                var key = btn.getAttribute('data-sort');
                if (state.sortKey === key) {
                    state.sortDir = state.sortDir === 'asc' ? 'desc' : 'asc';
                } else {
                    state.sortKey = key;
                    state.sortDir = key === 'date' ? 'desc' : 'asc';
                }
                state.page = 1;
                render();
            });
        });

        if (pagButtons) {
            pagButtons.addEventListener('click', function (e) {
                var btn = e.target.closest('.pagination-btn');
                if (!btn || btn.disabled) {
                    return;
                }
                var page = parseInt(btn.getAttribute('data-page'), 10);
                if (!isNaN(page)) {
                    state.page = page;
                    render();
                }
            });
        }

        if (resetBtn) {
            resetBtn.addEventListener('click', resetFilters);
        }
        if (resetEmpty) {
            resetEmpty.addEventListener('click', resetFilters);
        }

        Array.prototype.forEach.call(document.querySelectorAll('.js-filter-drafts'), function (btn) {
            btn.addEventListener('click', function () {
                setStatus('draft');
                render();
                var panel = document.getElementById('postsPanel');
                if (panel) {
                    panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            });
        });

        Array.prototype.forEach.call(document.querySelectorAll('[data-stat-filter]'), function (link) {
            link.addEventListener('click', function () {
                resetFilters();
            });
        });

        function escapeHtml(value) {
            return String(value).replace(/[&<>"']/g, function (character) {
                return {
                    '&': '&amp;',
                    '<': '&lt;',
                    '>': '&gt;',
                    '"': '&quot;',
                    "'": '&#39;'
                }[character];
            });
        }

        function pad(value) {
            return value < 10 ? '0' + value : String(value);
        }

        function createRow(item) {
            var row = document.createElement('tr');
            row.setAttribute('data-title', item.title);
            row.setAttribute('data-category', item.category);
            row.setAttribute('data-date', item.dateISO);
            row.setAttribute('data-status', item.status);

            var statusHtml = item.status === 'published'
                ? '<span class="badge-custom success"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> Опубликовано</span>'
                : '<span class="badge-custom secondary"><i class="bi bi-pencil-square" aria-hidden="true"></i> Черновик</span>';
            var safeTitle = escapeHtml(item.title);
            var table = document.getElementById('postsTable');
            var postUrl = table ? (table.getAttribute('data-post-url') || '/post') : '/post';

            row.innerHTML =
                '<td data-label="Заголовок"><a href="' + postUrl + '" class="post-row-title">' + safeTitle + '</a></td>' +
                '<td data-label="Категория"><span class="badge-custom ' + item.badgeClass + '">' + escapeHtml(item.categoryLabel) + '</span></td>' +
                '<td data-label="Дата"><time datetime="' + item.dateISO + '">' + item.dateDisplay + '</time></td>' +
                '<td data-label="Статус">' + statusHtml + '</td>' +
                '<td data-label="Действия" class="text-end">' +
                    '<div class="row-actions">' +
                        '<a href="' + postUrl + '" class="icon-btn" title="Редактировать" aria-label="Редактировать «' + safeTitle + '»"><i class="bi bi-pencil" aria-hidden="true"></i></a>' +
                        '<button type="button" class="icon-btn danger js-delete" title="Удалить" aria-label="Удалить «' + safeTitle + '»"><i class="bi bi-trash" aria-hidden="true"></i></button>' +
                    '</div>' +
                '</td>';

            return row;
        }

        // ===== Уведомления =====
        function showToast(message, icon) {
            var container = document.getElementById('toastContainer');
            if (!container) {
                return;
            }
            var el = document.createElement('div');
            el.className = 'toast toast-custom';
            el.setAttribute('role', 'status');
            el.setAttribute('aria-live', 'polite');
            el.innerHTML = '<i class="bi ' + (icon || 'bi-check-circle-fill') + '" aria-hidden="true"></i><span></span>';
            el.querySelector('span').textContent = message;
            container.appendChild(el);

            if (window.bootstrap && window.bootstrap.Toast) {
                var toast = new window.bootstrap.Toast(el, { delay: 3200 });
                el.addEventListener('hidden.bs.toast', function () {
                    el.remove();
                });
                toast.show();
            } else {
                setTimeout(function () {
                    el.remove();
                }, 3200);
            }
        }

        // ===== Удаление =====
        var deleteModalEl = document.getElementById('deleteArticleModal');
        var deleteTitleEl = document.getElementById('deleteArticleTitle');
        var confirmDelete = document.getElementById('confirmDelete');
        var deleteModal = (deleteModalEl && window.bootstrap)
            ? new window.bootstrap.Modal(deleteModalEl)
            : null;
        var pendingRow = null;

        tbody.addEventListener('click', function (e) {
            var btn = e.target.closest('.js-delete');
            if (!btn) {
                return;
            }
            pendingRow = btn.closest('tr');
            var title = pendingRow ? (pendingRow.getAttribute('data-title') || '') : '';
            if (deleteTitleEl) {
                deleteTitleEl.textContent = title;
            }
            if (deleteModal) {
                deleteModal.show();
            } else if (window.adminConfirm('Удалить статью «' + title + '»?')) {
                pendingRow.remove();
                pendingRow = null;
                refreshRows();
                render();
            }
        });

        if (confirmDelete) {
            confirmDelete.addEventListener('click', function () {
                if (!pendingRow) {
                    return;
                }
                pendingRow.remove();
                pendingRow = null;
                refreshRows();
                render();
                if (deleteModal) {
                    deleteModal.hide();
                }
                showToast('Статья удалена', 'bi-trash');
            });
        }

        // ===== Добавление статьи =====
        var form = document.getElementById('newArticleForm');
        var titleInput = document.getElementById('articleTitle');
        var categorySelect = document.getElementById('articleCategory');
        var statusSelect = document.getElementById('articleStatus');

        if (form) {
            form.addEventListener('submit', function (e) {
                e.preventDefault();

                if (!form.checkValidity()) {
                    form.reportValidity();
                    return;
                }

                var title = titleInput ? titleInput.value.trim() : '';
                if (!title) {
                    return;
                }

                var categoryOption = categorySelect.options[categorySelect.selectedIndex];
                var status = statusSelect ? statusSelect.value : 'draft';
                var now = new Date();
                var dateISO = now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate());
                var dateDisplay = pad(now.getDate()) + '.' + pad(now.getMonth() + 1) + '.' + now.getFullYear();

                var row = createRow({
                    title: title,
                    category: categorySelect.value,
                    categoryLabel: categoryOption.textContent,
                    badgeClass: categoryOption.getAttribute('data-badge') || 'cat-php',
                    status: status,
                    dateISO: dateISO,
                    dateDisplay: dateDisplay
                });

                tbody.insertBefore(row, tbody.firstChild);
                refreshRows();
                resetFilters();

                if (window.bootstrap) {
                    var modal = window.bootstrap.Modal.getInstance(document.getElementById('newArticleModal'));
                    if (modal) {
                        modal.hide();
                    }
                }

                form.reset();
                showToast('Статья добавлена', 'bi-check-circle-fill');
            });
        }

        refreshRows();
        render();
    }

    function init() {
        initSidebar();
        initPosts();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
