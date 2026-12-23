/**
 * One press of a button posts once: on every Classic page, for the forms the app itself draws.
 *
 * A second press before the answer arrives would send the same comment or message again. It is only
 * swallowed: no button is disabled or restyled, so a site's own CSS and scripts find the form as it
 * always was. The hold ends by itself after HOLD_MS, for a send that was stopped or got lost.
 */
(function () {
    'use strict';

    var HOLD_MS = 3000;
    /** form => { button } of its last send; the button is null for a send without one */
    var sent = new WeakMap();

    /** The button's own formmethod / formtarget win over the form's. */
    function asked(form, submitter, name) {
        var own = submitter ? submitter.getAttribute('form' + name) : null;

        return (own !== null ? own : form.getAttribute(name) || '').toLowerCase();
    }

    // On the window, after the handlers on the form and the document: what they cancel is not a send.
    window.addEventListener('submit', function (event) {
        var form = event.target;
        var submitter = event.submitter || null;
        if (event.defaultPrevented || asked(form, submitter, 'method') !== 'post') {
            return;
        }
        // A form in an administrator's HTML has no token. Its answer may be a download or nothing at
        // all, which leaves the member on the page to press again.
        if (!form.querySelector('input[name="_token"]')) {
            return;
        }
        // Sent to another tab or a frame, this page stays in use.
        if (['', '_self', '_top', '_parent'].indexOf(asked(form, submitter, 'target')) === -1) {
            return;
        }
        // Offline nothing is sent, and some browsers leave the member on the page to press again.
        if (window.navigator.onLine === false) {
            return;
        }
        // Another button of the same form is another request.
        var last = sent.get(form);
        if (last && last.button === submitter) {
            event.preventDefault();

            return;
        }
        var hold = { button: submitter };
        function release() {
            if (sent.get(form) === hold) {
                sent.delete(form);
            }
        }
        sent.set(form, hold);
        window.setTimeout(release, HOLD_MS);
        // A handler that runs after this one can still cancel the send.
        window.setTimeout(function () {
            if (event.defaultPrevented) {
                release();
            }
        }, 0);
    });

    // Something else to send: the answer to the last press went to a new tab, or never came.
    window.addEventListener('input', function (event) {
        if (event.target.form) {
            sent.delete(event.target.form);
        }
    });

    window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
            sent = new WeakMap();
        }
    });
})();
