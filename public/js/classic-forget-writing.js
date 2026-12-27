/**
 * A sign-out leaves nothing behind that was written on a Modern page of this browser
 * (resources/js/lib/kept-writing.ts), so it is taken away on a Classic page too.
 */
(function () {
    'use strict';

    window.addEventListener('submit', function (event) {
        if (event.defaultPrevented || new URL(event.target.action, window.location.href).pathname !== '/logout') {
            return;
        }
        try {
            Object.keys(window.localStorage).forEach(function (name) {
                if (name.indexOf('openpne:writing:') === 0) {
                    window.localStorage.removeItem(name);
                }
            });
        } catch {
            // A locked storage holds nothing of ours.
        }
    });
})();
