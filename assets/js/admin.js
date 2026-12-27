(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var app = document.querySelector('.smatch-app');
        if (!app) {
            return;
        }

        // Keyboard arrow navigation across tabs (RTL-aware)
        var tabs = Array.prototype.slice.call(app.querySelectorAll('.smatch-tabs [role="tab"]'));
        var isRtl = app.getAttribute('dir') === 'rtl';

        tabs.forEach(function (tab, index) {
            tab.addEventListener('keydown', function (event) {
                var targetIndex = null;
                if (event.key === 'ArrowRight') {
                    targetIndex = isRtl ? index - 1 : index + 1;
                } else if (event.key === 'ArrowLeft') {
                    targetIndex = isRtl ? index + 1 : index - 1;
                } else if (event.key === 'Home') {
                    targetIndex = 0;
                } else if (event.key === 'End') {
                    targetIndex = tabs.length - 1;
                }

                if (targetIndex === null) {
                    return;
                }
                event.preventDefault();
                if (targetIndex < 0) {
                    targetIndex = tabs.length - 1;
                } else if (targetIndex >= tabs.length) {
                    targetIndex = 0;
                }
                tabs[targetIndex].focus();
            });
        });

        // Client-side pre-guard for 5 MiB CSV upload cap (server still enforces authoritatively)
        var fileInputs = Array.prototype.slice.call(app.querySelectorAll('input[type="file"][data-smatch-max-bytes]'));
        fileInputs.forEach(function (input) {
            input.addEventListener('change', function () {
                var maxBytes = parseInt(input.getAttribute('data-smatch-max-bytes') || '5242880', 10);
                if (input.files && input.files.length > 0 && input.files[0].size > maxBytes) {
                    var msg = (window.smatchAdminL10n && window.smatchAdminL10n.csvTooLarge)
                        ? window.smatchAdminL10n.csvTooLarge
                        : 'CSV exceeds 5 MiB safety limit.';
                    input.setCustomValidity(msg);
                    input.reportValidity();
                } else {
                    input.setCustomValidity('');
                }
            });
        });

        // Localized confirmation prompts for irreversible / state-mutating actions
        var confirmButtons = Array.prototype.slice.call(app.querySelectorAll('[data-smatch-confirm]'));
        confirmButtons.forEach(function (btn) {
            btn.addEventListener('click', function (event) {
                var confirmText = btn.getAttribute('data-smatch-confirm') || '';
                if (confirmText !== '' && !window.confirm(confirmText)) {
                    event.preventDefault();
                }
            });
        });

        // Confirm when saving Settings with destructive purge-on-uninstall checked
        var settingsForm = app.querySelector('#smatch-settings-form');
        var purgeCheckbox = app.querySelector('#smatch_purge_on_uninstall');
        if (settingsForm && purgeCheckbox) {
            settingsForm.addEventListener('submit', function (event) {
                if (purgeCheckbox.checked) {
                    var purgeMsg = (window.smatchAdminL10n && window.smatchAdminL10n.confirmPurge)
                        ? window.smatchAdminL10n.confirmPurge
                        : 'Purge on uninstall is checked. Delete all plugin tables when deleting the plugin?';
                    if (!window.confirm(purgeMsg)) {
                        event.preventDefault();
                    }
                }
            });
        }

        // Instant theme preview on Settings dropdown change
        var themeSelect = app.querySelector('#smatch_ui_theme');
        if (themeSelect) {
            themeSelect.addEventListener('change', function () {
                app.setAttribute('data-smatch-theme', themeSelect.value === 'dark' ? 'dark' : 'light');
            });
        }
    });
}());
