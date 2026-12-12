/*
 * Boxes are found by their data-reactions key, never by id: the same item may be drawn twice on a
 * page, and the ids repeat.
 */
(function () {
    'use strict';

    var NATIVE = 'data-reactions-native';
    var PENDING = 'data-reactions-pending';
    var TIP_NAMES = 20;
    var TIP_AFTER_MS = 250;

    /** Whether the viewer holds this emoji on the item. */
    function holds(chips, emoji) {
        return chips.some(function (chip) {
            return chip.emoji === emoji && chip.mine;
        });
    }

    /** "Rin, Aoi and 3 more", the way Modern's chip tip reads. */
    function names(group, moreLabel) {
        var listed = group.members.slice(0, TIP_NAMES).map(function (member) {
            return member.name;
        }).join(', ');
        var rest = group.count - Math.min(group.members.length, TIP_NAMES);
        if (listed === '') {
            return '';
        }

        return rest > 0 ? listed + ' ' + moreLabel.replace(':count', String(rest)) : listed;
    }

    // `node --test` evaluates this file with a `module` in scope for the pure half, and without one for the DOM half.
    if (typeof module !== 'undefined') {
        module.exports = { holds: holds, names: names };

        return;
    }

    if (!window.fetch || !window.FormData) {
        return;
    }

    var moreLabel = (document.currentScript && document.currentScript.getAttribute('data-more-label')) || ':count';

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
    }

    /** Focus stays on the chip that was pressed, or goes to the add control when that chip is gone. */
    function refocus(box, emoji) {
        var chip = Array.prototype.find.call(box.querySelectorAll('.reactionChips button'), function (button) {
            return button.value === emoji;
        });
        (chip || box.querySelector('.reactionAdd summary')).focus();
    }

    function closePicker(details, focus) {
        details.open = false;
        if (focus) {
            details.querySelector('summary').focus();
        }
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

    // A failed or refused press leaves the box as it was, as Modern does: sending the form again
    // after a rejected fetch would also undo a navigation the member started meanwhile.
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
        var picker = submitter.closest('details');
        if (picker) {
            closePicker(picker, true);
        }
        if (box.hasAttribute(PENDING)) {
            return;
        }

        var key = box.getAttribute('data-reactions');
        var emoji = submitter.value;
        var body = new FormData(form);
        body.delete('respond');
        body.set('emoji', emoji);

        setPending(key, true);
        fetch(submitter.formAction, {
            method: 'POST',
            body: body,
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        }).then(function (response) {
            if (!response.ok) {
                return null;
            }

            return response.json().then(function (payload) {
                var chips = payload.reactions || [];
                boxesOf(key).forEach(function (each) {
                    redraw(each, chips);
                });
                if (!picker) {
                    refocus(box, emoji);
                }
            });
        }).catch(function () {
            // Nothing to undo: the box was never changed ahead of the answer.
        }).then(function () {
            setPending(key, false);
        });
    });

    // --- the picker: one open at a time, closed by a press outside or Escape, turned upward where it would be cut off

    function clipBottom(element) {
        var bottom = window.innerHeight;
        for (var node = element.parentElement; node; node = node.parentElement) {
            if (window.getComputedStyle(node).overflowY !== 'visible') {
                bottom = Math.min(bottom, node.getBoundingClientRect().bottom);
            }
        }

        return bottom;
    }

    document.addEventListener('toggle', function (event) {
        var details = event.target;
        if (!details.classList || !details.classList.contains('reactionAdd')) {
            return;
        }
        details.classList.remove('reactionAddUp');
        if (!details.open) {
            return;
        }
        Array.prototype.forEach.call(document.querySelectorAll('details.reactionAdd[open]'), function (other) {
            if (other !== details) {
                other.open = false;
            }
        });
        var picker = details.querySelector('.reactionPicker');
        if (picker.getBoundingClientRect().bottom > clipBottom(details)) {
            details.classList.add('reactionAddUp');
        }
    }, true);

    document.addEventListener('click', function (event) {
        Array.prototype.forEach.call(document.querySelectorAll('details.reactionAdd[open]'), function (details) {
            if (!details.contains(event.target)) {
                closePicker(details, false);
            }
        });
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }
        var details = event.target.closest ? event.target.closest('details.reactionAdd[open]') : null;
        if (details) {
            closePicker(details, true);
        }
        hideTip();
    });

    // --- who reacted: the chip's tip, read from the item's list as Modern's chip does

    var tip = document.createElement('div');
    tip.className = 'reactionTip';
    tip.id = 'reaction-tip';
    tip.setAttribute('role', 'tooltip');
    tip.hidden = true;
    document.body.appendChild(tip);

    var tipChip = null;
    var tipTimer = null;
    var tipAsked = 0;
    var kept = {};

    function hideTip() {
        if (tipTimer !== null) {
            window.clearTimeout(tipTimer);
            tipTimer = null;
        }
        tipAsked += 1;
        if (tipChip) {
            tipChip.removeAttribute('aria-describedby');
        }
        tipChip = null;
        tip.hidden = true;
    }

    function showTip(chip, text) {
        if (text === '') {
            return;
        }
        var rect = chip.getBoundingClientRect();
        tip.textContent = text;
        tip.hidden = false;
        tip.style.left = (rect.left + window.pageXOffset) + 'px';
        tip.style.top = (rect.top + window.pageYOffset - tip.offsetHeight - 6) + 'px';
        chip.setAttribute('aria-describedby', tip.id);
    }

    function chipOf(target) {
        return target.closest ? target.closest('[data-reactions-list] .reactionChips .reactionChip') : null;
    }

    function openTip(chip) {
        if (chip === tipChip) {
            return;
        }
        hideTip();
        tipChip = chip;
        var box = chip.closest('[data-reactions]');
        var emoji = chip.tagName === 'BUTTON' ? chip.value : chip.firstChild.nodeValue.trim();
        // The names stand only while the chip's count and the viewer's own mark do.
        var state = box.getAttribute('data-reactions') + '|' + emoji + '|' + chip.textContent + '|' + chip.getAttribute('aria-pressed');
        if (kept[state] !== undefined) {
            showTip(chip, kept[state]);

            return;
        }
        var asked = tipAsked;
        tipTimer = window.setTimeout(function () {
            tipTimer = null;
            fetch(box.getAttribute('data-reactions-list'), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            }).then(function (response) {
                return response.ok ? response.json() : null;
            }).then(function (payload) {
                var group = payload && payload.groups ? payload.groups.find(function (candidate) {
                    return candidate.emoji === emoji;
                }) : undefined;
                var text = group ? names(group, moreLabel) : '';
                if (text !== '') {
                    kept[state] = text;
                }
                if (asked === tipAsked) {
                    showTip(chip, text);
                }
            }).catch(function () {
                // No names, no tip.
            });
        }, TIP_AFTER_MS);
    }

    document.addEventListener('mouseover', function (event) {
        var chip = chipOf(event.target);
        if (chip) {
            openTip(chip);
        } else if (tipChip) {
            hideTip();
        }
    });
    document.addEventListener('focusin', function (event) {
        var chip = chipOf(event.target);
        if (chip) {
            openTip(chip);
        } else if (tipChip) {
            hideTip();
        }
    });
    document.addEventListener('focusout', function (event) {
        if (event.target === tipChip) {
            hideTip();
        }
    });
    document.addEventListener('submit', function (event) {
        if (tipChip && event.target.contains(tipChip)) {
            hideTip();
        }
    }, true);
})();
