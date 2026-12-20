(function () {
    'use strict';

    var selectAll = document.querySelector('[data-bulk-select-all]');
    var items = Array.prototype.slice.call(document.querySelectorAll('[data-bulk-item]'));
    var counters = document.querySelectorAll('[data-bulk-count]');

    if (items.length === 0) {
        return;
    }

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

    if (selectAll) {
        selectAll.addEventListener('change', function () {
            items.forEach(function (item) {
                item.checked = selectAll.checked;
            });
            update();
        });
    }

    items.forEach(function (item) {
        item.addEventListener('change', update);
    });

    update();
})();
