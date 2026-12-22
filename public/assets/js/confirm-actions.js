(function () {
    'use strict';

    function confirmAction(message) {
        if (!message) {
            return true;
        }

        return window.confirm(message);
    }

    window.adminConfirm = confirmAction;

    document.addEventListener('submit', function (event) {
        var form = event.target;
        var submitter = event.submitter || null;
        var message = (submitter && submitter.getAttribute('data-confirm')) || form.getAttribute('data-confirm');

        if (message && !confirmAction(message)) {
            event.preventDefault();
        }
    });
})();
