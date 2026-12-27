(function () {
    'use strict';

    var selectAll = document.querySelector('[data-bulk-select-all]');
    var items = Array.prototype.slice.call(document.querySelectorAll('[data-bulk-item]'));
    var counters = document.querySelectorAll('[data-bulk-count]');

    if (items.length === 0) {
        return;
    }

    var lastToggledIndex = null;

    function update() {
        var checked = items.filter(function (item) {
            return item.checked;
        }).length;

        counters.forEach(function (counter) {
            counter.textContent = String(checked);
        });

        if (selectAll) {
            selectAll.checked = checked > 0 && checked === items.length;
            selectAll.indeterminate = checked > 0 && checked < items.length;
        }
    }

    function setRange(from, to, checked) {
        var start = Math.min(from, to);
        var end = Math.max(from, to);

        for (var i = start; i <= end; i++) {
            items[i].checked = checked;
        }
    }

    if (selectAll) {
        selectAll.addEventListener('change', function () {
            items.forEach(function (item) {
                item.checked = selectAll.checked;
            });
            lastToggledIndex = null;
            update();
        });
    }

    items.forEach(function (item, index) {
        item.addEventListener('click', function (event) {
            if (event.shiftKey && lastToggledIndex !== null) {
                setRange(lastToggledIndex, index, item.checked);
            }

            lastToggledIndex = index;
            update();
        });

        item.addEventListener('keydown', function (event) {
            if (event.key === ' ' && event.shiftKey) {
                event.preventDefault();
                var nextState = !item.checked;
                item.checked = nextState;
                setRange(lastToggledIndex === null ? index : lastToggledIndex, index, nextState);
                lastToggledIndex = index;
                update();
                return;
            }

            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                var next = index + (event.key === 'ArrowDown' ? 1 : -1);

                if (next >= 0 && next < items.length) {
                    items[next].focus();
                }

                return;
            }

            if (event.key === 'Home' || event.key === 'End') {
                event.preventDefault();
                items[event.key === 'Home' ? 0 : items.length - 1].focus();
            }
        });
    });

    update();
})();
