/**
 * A sign-out or a withdrawal leaves nothing behind that was written on a Modern page of this browser
 * (resources/js/lib/kept-writing.ts), so it is taken away on a Classic page too.
 */
(function () {
    'use strict';

    window.addEventListener('submit', function (event) {
        var form = event.target;
        if (event.defaultPrevented || ['/logout', '/member/config/withdrawal'].indexOf(new URL(form.getAttribute('action') || '', window.location.href).pathname) < 0 || form.method !== 'post'
            // Refused by the site.
            || form.querySelector('[type=checkbox]:not(:checked)') !== null) {
            return;
        }
        try {
            Object.keys(window.localStorage).forEach(function (name) {
                if (name.indexOf('openpne:writing:') === 0) {
                    window.localStorage.removeItem(name);
                }
            });
            // Heard by the other tabs.
            window.localStorage.setItem('openpne:signed-out', '1');
            window.localStorage.removeItem('openpne:signed-out');
        } catch {
            // A locked storage holds nothing of ours.
        }
    });
})();
