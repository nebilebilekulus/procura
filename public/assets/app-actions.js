(function () {
    'use strict';

    document.addEventListener('submit', function (event) {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;

        const message = form.getAttribute('data-confirm');
        if (message !== null && !window.confirm(message)) {
            event.preventDefault();
        }
    });

    document.addEventListener('click', function (event) {
        const button = event.target.closest('[data-action="print"]');
        if (!button) return;
        event.preventDefault();
        window.print();
    });
})();
