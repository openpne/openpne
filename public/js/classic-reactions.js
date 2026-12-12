/*
 * Classic reactions (components/classic/reactions.blade.php). Every button submits the box's form to
 * its own formaction, so without this script a press posts and the server sends the page back. With
 * it, a plain press is sent with fetch and every box of the same item is redrawn from the JSON
 * answer; only a fetch that never reached the server hands the press back to the form.
 *
 * Boxes are found by their data-reactions key, never by id: the same item may be drawn twice on a
 * page, and the ids repeat.
 */
(function () {
    'use strict';

    var NATIVE = 'data-reactions-native';
    var PENDING = 'data-reactions-pending';

    /** The reactor list as a Classic fragment rather than JSON. */
    function fragmentUrl(url, base) {
        var parsed = new URL(url, base);
        parsed.searchParams.set('fragment', 'classic');

        return parsed.toString();
    }

    /** Whether the viewer holds this emoji on the item. */
    function holds(chips, emoji) {
        return chips.some(function (chip) {
            return chip.emoji === emoji && chip.mine;
        });
    }

    // `node --test` evaluates this file with a `module` in scope for the pure half, and without one for the DOM half.
    if (typeof module !== 'undefined') {
        module.exports = { fragmentUrl: fragmentUrl, holds: holds };

        return;
    }

    if (!window.fetch || !window.FormData || typeof window.HTMLFormElement.prototype.requestSubmit !== 'function') {
        return;
    }

    var dialog = document.querySelector('dialog[data-reactions-dialog]');

    function boxesOf(key) {
        return Array.prototype.filter.call(document.querySelectorAll('[data-reactions]'), function (box) {
            return box.getAttribute('data-reactions') === key;
        });
    }

    function setPending(key, pending) {
        boxesOf(key).forEach(function (box) {
            if (pending) {
                box.setAttribute(PENDING, '');
            } else {
                box.removeAttribute(PENDING);
            }
        });
    }

    function chipButton(form, chip) {
        var button = document.createElement('button');
        var count = document.createElement('span');
        button.type = 'submit';
        button.className = 'reactionChip';
        button.name = 'emoji';
        button.value = chip.emoji;
        button.setAttribute('formaction', form.getAttribute(chip.mine ? 'data-reactions-delete' : 'data-reactions-store'));
        button.setAttribute('aria-pressed', chip.mine ? 'true' : 'false');
        count.className = 'reactionCount';
        count.textContent = String(chip.count);
        button.appendChild(document.createTextNode(chip.emoji + ' '));
        button.appendChild(count);

        return button;
    }

    function chipText(chip) {
        var span = document.createElement('span');
        var count = document.createElement('span');
        span.className = 'reactionChip';
        count.className = 'reactionCount';
        count.textContent = String(chip.count);
        span.appendChild(document.createTextNode(chip.emoji + ' '));
        span.appendChild(count);

        return span;
    }

    /** The "see who reacted" button lives outside the form, so it never submits; shown only while there is someone to list. */
    function syncWho(box, reacted) {
        var url = box.getAttribute('data-reactions-list');
        var who = box.querySelector('.reactionsWho');
        if (!url || !dialog || typeof window.HTMLDialogElement === 'undefined') {
            return;
        }
        if (!who) {
            who = document.createElement('button');
            who.type = 'button';
            who.className = 'reactionsWho';
            who.textContent = dialog.getAttribute('data-open-label');
            box.appendChild(who);
        }
        who.hidden = !reacted;
    }

    function redraw(box, chips) {
        var form = box.querySelector('form');
        var row = box.querySelector('.reactionChips');
        while (row.firstChild) {
            row.removeChild(row.firstChild);
        }
        chips.forEach(function (chip) {
            row.appendChild(form ? chipButton(form, chip) : chipText(chip));
        });
        if (form) {
            Array.prototype.forEach.call(box.querySelectorAll('.reactionPicker button'), function (button) {
                var mine = holds(chips, button.value);
                button.setAttribute('aria-pressed', mine ? 'true' : 'false');
                button.setAttribute('formaction', form.getAttribute(mine ? 'data-reactions-delete' : 'data-reactions-store'));
            });
        }
        syncWho(box, chips.length > 0);
    }

    /** Focus stays on the chip that was pressed, or goes to the add control when that chip is gone. */
    function refocus(box, emoji, fromPicker) {
        var summary = box.querySelector('.reactionAdd summary');
        var chip = fromPicker ? null : Array.prototype.find.call(box.querySelectorAll('.reactionChips button'), function (button) {
            return button.value === emoji;
        });
        (chip || summary).focus();
    }

    function resubmit(form, submitter) {
        form.setAttribute(NATIVE, '');
        try {
            form.requestSubmit(submitter);
        } catch (detached) { // eslint-disable-line @typescript-eslint/no-unused-vars -- ES5 syntax: no optional catch binding
            // A submitter no longer in the form: the press is dropped, as an HTTP refusal is.
        }
        form.removeAttribute(NATIVE);
    }

    // A modified press is the browser's (a new tab for the answer), so it goes as a plain submit.
    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-reactions] form button[type="submit"]') : null;
        if (!button || !(event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button)) {
            return;
        }
        var form = button.form;
        form.setAttribute(NATIVE, '');
        window.setTimeout(function () {
            form.removeAttribute(NATIVE);
        }, 0);
    }, true);

    document.addEventListener('submit', function (event) {
        var form = event.target;
        var box = form.closest ? form.closest('[data-reactions]') : null;
        if (!box || box.querySelector('form') !== form) {
            return;
        }
        if (form.hasAttribute(NATIVE)) {
            form.removeAttribute(NATIVE);

            return;
        }
        var submitter = event.submitter;
        if (!submitter || submitter.name !== 'emoji') {
            return;
        }
        event.preventDefault();
        if (box.hasAttribute(PENDING)) {
            return;
        }

        var key = box.getAttribute('data-reactions');
        var emoji = submitter.value;
        var fromPicker = !!submitter.closest('.reactionPicker');
        var body = new FormData(form);
        body.delete('respond');
        body.set('emoji', emoji);
        if (fromPicker) {
            var details = submitter.closest('details');
            details.open = false;
            details.querySelector('summary').focus();
        }

        setPending(key, true);
        fetch(submitter.formAction, {
            method: 'POST',
            body: body,
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        }).then(function (response) {
            setPending(key, false);
            if (!response.ok) {
                return null;
            }

            return response.json().then(function (payload) {
                var chips = payload.reactions || [];
                boxesOf(key).forEach(function (each) {
                    redraw(each, chips);
                });
                if (!fromPicker) {
                    refocus(box, emoji, false);
                }
            });
        }, function () {
            setPending(key, false);
            resubmit(form, submitter);
        }).catch(function () {
            // A bad answer or a failed redraw leaves the box as it was; it is not sent again.
        });
    });

    // --- who reacted: one dialog for the page, filled from the item's fragment
    if (!dialog || typeof window.HTMLDialogElement === 'undefined') {
        return;
    }

    var opener = null;
    var body = dialog.querySelector('[data-reactions-dialog-body]');

    Array.prototype.forEach.call(document.querySelectorAll('[data-reactions]'), function (box) {
        syncWho(box, box.querySelector('.reactionChips .reactionChip') !== null);
    });

    document.addEventListener('click', function (event) {
        var who = event.target.closest ? event.target.closest('[data-reactions] .reactionsWho') : null;
        if (!who) {
            return;
        }
        var url = who.closest('[data-reactions]').getAttribute('data-reactions-list');
        fetch(fragmentUrl(url, window.location.href), {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        }).then(function (response) {
            return response.ok ? response.text() : Promise.reject(new Error(String(response.status)));
        }).then(function (html) {
            body.innerHTML = html;
            opener = who;
            dialog.showModal();
        }).catch(function () {
            // A refusal opens nothing.
        });
    });

    dialog.addEventListener('close', function () {
        if (opener && opener.isConnected) {
            opener.focus();
        }
        opener = null;
    });

    // Both ends of the click on the backdrop, or a drag that starts on the text and ends outside would close it.
    var downOnBackdrop = false;
    dialog.addEventListener('pointerdown', function (event) {
        downOnBackdrop = event.target === dialog;
    });
    dialog.addEventListener('click', function (event) {
        if (event.target === dialog && downOnBackdrop) {
            dialog.close();
        }
        downOnBackdrop = false;
    });
})();
