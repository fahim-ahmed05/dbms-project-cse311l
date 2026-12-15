/* Shared UI behaviour: mobile sidebar, alert dismissal, confirm prompts. */
(function () {
    'use strict';

    var body = document.body;
    var toggle = document.getElementById('navToggle');
    var backdrop = document.getElementById('sidebarBackdrop');

    function closeSidebar() {
        body.classList.remove('sidebar-open');
        if (toggle) {
            toggle.setAttribute('aria-expanded', 'false');
        }
    }

    if (toggle) {
        toggle.addEventListener('click', function () {
            var open = body.classList.toggle('sidebar-open');
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }

    if (backdrop) {
        backdrop.addEventListener('click', closeSidebar);
    }

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closeSidebar();
        }
    });

    // Dismiss flash messages.
    document.querySelectorAll('[data-dismiss]').forEach(function (button) {
        button.addEventListener('click', function () {
            var alert = button.closest('.alert');
            if (alert) {
                alert.remove();
            }
        });
    });

    // Confirmation prompt for destructive actions:
    // <form data-confirm="Are you sure?"> or <button data-confirm="...">
    document.querySelectorAll('form[data-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (!window.confirm(form.getAttribute('data-confirm') || 'Are you sure?')) {
                event.preventDefault();
            }
        });
    });

    // Auto-submit filter selects marked with data-autosubmit.
    document.querySelectorAll('select[data-autosubmit]').forEach(function (select) {
        select.addEventListener('change', function () {
            if (select.form) {
                select.form.submit();
            }
        });
    });
})();
