(function () {
    'use strict';

    var form = document.querySelector('form[data-autosave]');

    if (!form) {
        return;
    }

    var panel = document.querySelector('[data-autosave-panel]');
    var statusEl = panel ? panel.querySelector('[data-autosave-status]') : null;
    var restoreBtn = panel ? panel.querySelector('[data-autosave-restore]') : null;
    var discardBtn = panel ? panel.querySelector('[data-autosave-discard]') : null;
    var storageKey = 'admin-autosave:' + (form.getAttribute('data-autosave-key') || form.getAttribute('action') || window.location.pathname);
    var skipNames = {'_token': true, 'redirect': true};
    var debounceTimer = null;
    var hideTimer = null;
    var dirty = false;
    var submitting = false;
    var restoring = false;
    var pendingDraft = false;
    var discarded = false;
    var pendingEditorContents = {};
    var boundEditors = [];

    function readDraft() {
        try {
            var raw = window.localStorage.getItem(storageKey);

            if (!raw) {
                return null;
            }

            var parsed = JSON.parse(raw);

            if (!parsed || parsed.version !== 1 || typeof parsed.fields !== 'object' || parsed.fields === null) {
                return null;
            }

            return parsed;
        } catch (error) {
            return null;
        }
    }

    function removeDraft() {
        try {
            window.localStorage.removeItem(storageKey);
        } catch (error) {
            // Приватный режим или запрет localStorage не должны ломать форму.
        }
    }

    function formatSavedAt(timestamp) {
        var date = new Date(timestamp);

        if (isNaN(date.getTime())) {
            return 'неизвестно когда';
        }

        return date.toLocaleString('ru-RU', {
            day: '2-digit',
            month: '2-digit',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit'
        });
    }

    function formatTime(date) {
        return date.toLocaleTimeString('ru-RU', {hour: '2-digit', minute: '2-digit'});
    }

    function showPanel(message, canRestore, canDiscard, autoHide) {
        if (hideTimer !== null) {
            window.clearTimeout(hideTimer);
            hideTimer = null;
        }

        if (!panel) {
            return;
        }

        panel.hidden = false;

        if (statusEl) {
            statusEl.textContent = message;
        }

        if (restoreBtn) {
            restoreBtn.hidden = !canRestore;
        }

        if (discardBtn) {
            discardBtn.hidden = !canDiscard;
        }

        if (autoHide) {
            hideTimer = window.setTimeout(function () {
                hidePanel();
            }, 3000);
        }
    }

    function hidePanel() {
        if (!panel) {
            return;
        }

        panel.hidden = true;

        if (restoreBtn) {
            restoreBtn.hidden = true;
        }

        if (discardBtn) {
            discardBtn.hidden = true;
        }
    }

    function getEditor(id) {
        if (!id || !window.tinymce || typeof window.tinymce.get !== 'function') {
            return null;
        }

        return window.tinymce.get(id) || null;
    }

    function isFieldElement(element) {
        if (['INPUT', 'TEXTAREA', 'SELECT'].indexOf(element.tagName) === -1) {
            return false;
        }

        if (!element.name || element.disabled) {
            return false;
        }

        if (skipNames[element.name]) {
            return false;
        }

        if (element.hasAttribute('data-autosave-ignore')) {
            return false;
        }

        return ['file', 'submit', 'button', 'reset', 'image'].indexOf(element.type) === -1;
    }

    function fieldElements() {
        return Array.prototype.slice.call(form.elements).filter(isFieldElement);
    }

    function readFieldValue(element) {
        if (element.tagName === 'TEXTAREA') {
            var editor = getEditor(element.id);

            if (editor !== null) {
                return editor.getContent();
            }
        }

        return element.value;
    }

    function serializeFields() {
        var fields = {};
        var checkboxGroupNames = {};

        fieldElements().forEach(function (element) {
            var name = element.name;

            if (element.type === 'checkbox') {
                if (name.slice(-2) === '[]' || checkboxGroupNames[name]) {
                    checkboxGroupNames[name] = true;

                    if (!Array.isArray(fields[name])) {
                        fields[name] = [];
                    }

                    if (element.checked) {
                        fields[name].push(element.value);
                    }

                    return;
                }

                fields[name] = element.checked;

                return;
            }

            if (element.type === 'radio') {
                if (element.checked) {
                    fields[name] = element.value;
                }

                return;
            }

            if (element.tagName === 'SELECT' && element.multiple) {
                fields[name] = Array.prototype.slice.call(element.options)
                    .filter(function (option) {
                        return option.selected;
                    })
                    .map(function (option) {
                        return option.value;
                    });

                return;
            }

            fields[name] = readFieldValue(element);
        });

        return fields;
    }

    function saveDraft() {
        if (submitting || restoring || pendingDraft) {
            return;
        }

        var payload = {
            version: 1,
            savedAt: Date.now(),
            fields: serializeFields()
        };

        try {
            window.localStorage.setItem(storageKey, JSON.stringify(payload));
        } catch (error) {
            return;
        }

        showPanel('Черновик сохранён локально в ' + formatTime(new Date(payload.savedAt)) + '.', false, true, false);
    }

    function scheduleSave() {
        if (restoring || submitting || pendingDraft) {
            return;
        }

        dirty = true;
        discarded = false;
        window.clearTimeout(debounceTimer);
        debounceTimer = window.setTimeout(saveDraft, 700);
    }

    function notifyChange(element) {
        var event;

        if (typeof window.Event === 'function') {
            event = new Event('change', {bubbles: true});
        } else {
            event = document.createEvent('Event');
            event.initEvent('change', true, false);
        }

        element.dispatchEvent(event);
    }

    function restoreGroup(elements, value) {
        if (elements.length === 0) {
            return;
        }

        var first = elements[0];

        if (first.type === 'checkbox') {
            var values = Array.isArray(value) ? value : null;

            elements.forEach(function (element) {
                if (values !== null) {
                    element.checked = values.indexOf(element.value) !== -1;
                } else if (elements.length === 1) {
                    element.checked = Boolean(value);
                }

                notifyChange(element);
            });

            return;
        }

        if (first.type === 'radio') {
            elements.forEach(function (element) {
                element.checked = element.value === String(value);
            });

            return;
        }

        if (first.tagName === 'SELECT' && first.multiple) {
            var selected = Array.isArray(value) ? value : [];

            Array.prototype.forEach.call(first.options, function (option) {
                option.selected = selected.indexOf(option.value) !== -1;
            });

            notifyChange(first);

            return;
        }

        first.value = value === null || typeof value === 'undefined' ? '' : String(value);
        notifyChange(first);
    }

    function applyDraft(draft) {
        var groups = {};

        restoring = true;

        fieldElements().forEach(function (element) {
            if (!groups[element.name]) {
                groups[element.name] = [];
            }

            groups[element.name].push(element);
        });

        Object.keys(groups).forEach(function (name) {
            if (!Object.prototype.hasOwnProperty.call(draft.fields, name)) {
                return;
            }

            restoreGroup(groups[name], draft.fields[name]);
        });

        Object.keys(groups).forEach(function (name) {
            var elements = groups[name];
            var first = elements[0];

            if (first.tagName !== 'TEXTAREA') {
                return;
            }

            var value = Object.prototype.hasOwnProperty.call(draft.fields, name) ? draft.fields[name] : first.value;
            var editor = getEditor(first.id);

            first.value = typeof value === 'string' ? value : '';

            if (editor !== null) {
                editor.setContent(first.value);
                editor.undoManager.add();
            } else {
                pendingEditorContents[first.id] = first.value;
            }
        });

        restoring = false;

        pendingDraft = false;
        dirty = true;
    }

    function bindEditor(editor) {
        if (!editor || boundEditors.indexOf(editor) !== -1) {
            return;
        }

        boundEditors.push(editor);

        editor.on('input change undo redo ExecCommand', scheduleSave);

        if (Object.prototype.hasOwnProperty.call(pendingEditorContents, editor.id)) {
            editor.setContent(pendingEditorContents[editor.id]);
            editor.undoManager.add();
            delete pendingEditorContents[editor.id];
        }
    }

    function bindEditors() {
        fieldElements().forEach(function (element) {
            if (element.tagName === 'TEXTAREA') {
                bindEditor(getEditor(element.id));
            }
        });
    }

    function restoreCurrentDraft() {
        var stored = readDraft();

        if (!stored) {
            pendingDraft = false;
            showPanel('Локальный черновик не найден.', false, false, true);

            return;
        }

        applyDraft(stored);
        showPanel('Черновик восстановлен. Изменения пока не сохранены на сервере.', false, true, false);
    }

    function discardCurrentDraft() {
        var wasPending = pendingDraft;

        removeDraft();
        pendingDraft = false;
        discarded = true;

        if (wasPending) {
            dirty = false;
        }

        showPanel('Локальный черновик удалён.', false, false, true);
    }

    form.addEventListener('input', function (event) {
        if (event.target && event.target.type === 'file') {
            return;
        }

        scheduleSave();
    });

    form.addEventListener('change', function (event) {
        if (event.target && event.target.type === 'file') {
            return;
        }

        scheduleSave();
    });

    if (restoreBtn) {
        restoreBtn.addEventListener('click', restoreCurrentDraft);
    }

    if (discardBtn) {
        discardBtn.addEventListener('click', discardCurrentDraft);
    }

    form.addEventListener('submit', function () {
        submitting = true;
        dirty = false;
        pendingDraft = false;
        window.clearTimeout(debounceTimer);
        removeDraft();
        hidePanel();
    });

    window.addEventListener('beforeunload', function (event) {
        if (submitting) {
            return;
        }

        if (dirty && !pendingDraft && !discarded) {
            saveDraft();
        }

        if (!dirty) {
            return;
        }

        event.preventDefault();
        event.returnValue = '';
    });

    document.addEventListener('admin:editor-ready', bindEditors);
    bindEditors();

    var storedDraft = readDraft();

    if (storedDraft) {
        pendingDraft = true;
        showPanel(
            'Найден несохранённый черновик от ' + formatSavedAt(storedDraft.savedAt) + '.',
            true,
            true,
            false
        );
    }

})();
