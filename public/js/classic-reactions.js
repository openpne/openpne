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
    var KEEP_MS = 30000;
    var TOUCH_QUIET_MS = 1000;
    var LONG_PRESS_MS = 500;
    var MOVE_SLOP_PX = 10;
    var SYNTHETIC_CLICK_MS = 700;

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

    var script = document.currentScript;
    function label(name, fallback) {
        return (script && script.getAttribute(name)) || fallback;
    }
    var moreLabel = label('data-more-label', ':count');

    function boxesOf(key) {
        return Array.prototype.filter.call(document.querySelectorAll('[data-reactions]'), function (box) {
            return box.getAttribute('data-reactions') === key;
        });
    }

    // By key, not by box: a fragment can swap in a fresh box for the same item mid-request.
    var pendingKeys = {};

    function setPending(key, pending) {
        if (pending) {
            pendingKeys[key] = true;
        } else {
            delete pendingKeys[key];
        }
        boxesOf(key).forEach(function (box) {
            if (pending) {
                box.setAttribute(PENDING, '');
            } else {
                box.removeAttribute(PENDING);
            }
        });
    }

    /** What stands for a reaction, as the page draws it (components/reaction-face.blade.php). */
    function faceOf(shown) {
        var face = document.createElement(shown.face && shown.face.imageUrl ? 'img' : 'span');
        face.setAttribute('data-reaction-face', '');
        if (!shown.face) {
            face.textContent = shown.emoji;
        } else if (shown.face.imageUrl) {
            face.className = 'reactionPicture';
            face.src = shown.face.imageUrl;
            face.alt = shown.face.name;
            face.title = shown.face.name;
        } else {
            face.className = 'reactionWord';
            face.style.backgroundColor = shown.face.color || '';
            face.style.color = shown.face.textColor || '';
            face.textContent = shown.face.name;
        }

        return face;
    }

    function pickerButton(box, emoji) {
        return Array.prototype.find.call(box.querySelectorAll('.reactionPicker button'), function (button) {
            return button.value === emoji;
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
        button.appendChild(faceOf(chip));
        button.appendChild(document.createTextNode(' '));
        button.appendChild(count);

        return button;
    }

    function chipText(box, chip) {
        var span = document.createElement('span');
        var count = document.createElement('span');
        span.className = chip.mine ? 'reactionChip reactionChipMine' : 'reactionChip';
        span.setAttribute('data-emoji', chip.emoji);
        if (box.hasAttribute('data-reactions-list')) {
            span.tabIndex = 0;
        }
        count.className = 'reactionCount';
        count.textContent = String(chip.count);
        span.appendChild(faceOf(chip));
        span.appendChild(document.createTextNode(' '));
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
            // One the site no longer offers can be taken back but not added.
            row.appendChild(form && (chip.mine || pickerButton(box, chip.emoji)) ? chipButton(form, chip) : chipText(box, chip));
        });
        if (form) {
            Array.prototype.forEach.call(box.querySelectorAll('.reactionPicker button'), function (button) {
                var mine = holds(chips, button.value);
                button.setAttribute('aria-pressed', mine ? 'true' : 'false');
                button.setAttribute('formaction', form.getAttribute(mine ? 'data-reactions-delete' : 'data-reactions-store'));
            });
        }
    }

    var quietFocus = false;

    /** The module that plays it may be absent, and then nothing happens. */
    function askForEffect(box, emoji) {
        var chip = Array.prototype.find.call(box.querySelectorAll('.reactionChips button'), function (button) {
            return button.value === emoji && button.getAttribute('aria-pressed') === 'true';
        });
        var option = pickerButton(box, emoji);
        if (chip && option) {
            chip.dispatchEvent(new CustomEvent('reaction-effect:play', { bubbles: true, detail: { effect: option.getAttribute('data-reaction-effect') || 'none' } }));
        }
    }

    /** Focus stays on the chip that was pressed, or goes to the add control when that chip is gone; moving it opens no tip. */
    function refocus(box, emoji) {
        var chip = Array.prototype.find.call(box.querySelectorAll('.reactionChips button'), function (button) {
            return button.value === emoji;
        });
        quietFocus = true;
        var target = chip || box.querySelector('.reactionAdd summary');
        if (target) {
            target.focus();
        }
        quietFocus = false;
    }

    function closePicker(details, focus) {
        details.open = false;
        if (focus) {
            details.querySelector('summary').focus();
        }
    }

    // A modified press is the browser's (a new tab for the answer), so it goes as a plain submit.
    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-reactions] form button[name="emoji"]') : null;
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
        var key = box.getAttribute('data-reactions');
        if (pendingKeys[key]) {
            return;
        }

        var emoji = submitter.value;
        var adding = submitter.getAttribute('aria-pressed') !== 'true';
        var body = new FormData(form);
        body.delete('respond');
        body.set('emoji', emoji);

        setPending(key, true);
        // Without the attribute, formAction is the page's own address and not the form's.
        fetch(submitter.hasAttribute('formaction') ? submitter.formAction : form.getAttribute('data-reactions-store'), {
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
                    each.dispatchEvent(new Event('classic-reactions:changed', { bubbles: true }));
                });
                if (!picker) {
                    refocus(box, emoji);
                }
                if (adding) {
                    askForEffect(box, emoji);
                }
            });
        }).catch(function () {
            // Nothing to undo: the box was never changed ahead of the answer.
        }).then(function () {
            setPending(key, false);
        });
    });

    var PICKER_GAP = 4;

    /**
     * Placed against the window: a skin's own clipping boxes would cut off a picker this tall. It opens
     * below its button, or above where there is more room, and scrolls when neither side holds it.
     */
    function placePicker(details) {
        var picker = details.querySelector('.reactionPicker');
        var button = details.getBoundingClientRect();
        var below = window.innerHeight - button.bottom - PICKER_GAP * 2;
        var above = button.top - PICKER_GAP * 2;
        picker.style.position = 'fixed';
        picker.style.maxHeight = '';
        var up = picker.offsetHeight > below && above > below;
        picker.style.maxHeight = Math.min(picker.offsetHeight, up ? above : below) + 'px';
        picker.style.top = (up ? button.top - PICKER_GAP - picker.offsetHeight : button.bottom + PICKER_GAP) + 'px';
        picker.style.left = Math.max(0, Math.min(button.left, document.documentElement.clientWidth - picker.offsetWidth)) + 'px';
    }

    function placeOpenPicker(event) {
        var details = document.querySelector('details.reactionAdd[open]');
        if (details && !(event.target.closest && event.target.closest('.reactionPicker'))) {
            placePicker(details);
        }
    }

    window.addEventListener('scroll', placeOpenPicker, true);
    window.addEventListener('resize', placeOpenPicker);

    document.addEventListener('toggle', function (event) {
        var details = event.target;
        if (!details.classList || !details.classList.contains('reactionAdd') || !details.open) {
            return;
        }
        Array.prototype.forEach.call(document.querySelectorAll('details.reactionAdd[open]'), function (other) {
            if (other !== details) {
                other.open = false;
            }
        });
        placePicker(details);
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

    function emojiOf(chip) {
        return chip.tagName === 'BUTTON' ? chip.value : chip.getAttribute('data-emoji');
    }

    function readList(box) {
        return fetch(box.getAttribute('data-reactions-list'), {
            // Marked as script, so the session does not keep this JSON as the page to go back to.
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        }).then(function (response) {
            return response.ok ? response.json() : null;
        }).then(function (payload) {
            return payload && payload.groups ? payload.groups : [];
        });
    }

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
        var above = rect.top - tip.offsetHeight - 6;
        tip.style.left = (rect.left + window.pageXOffset) + 'px';
        tip.style.top = ((above < 0 ? rect.bottom + 6 : above) + window.pageYOffset) + 'px';
        chip.setAttribute('aria-describedby', tip.id);
    }

    /** A box offering the list names its reactors on every chip, pressable or not. */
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
        var emoji = emojiOf(chip);
        // Kept briefly, and only while the chip's count and the viewer's own mark stand.
        var mine = chip.getAttribute('aria-pressed') === 'true' || chip.classList.contains('reactionChipMine');
        var state = box.getAttribute('data-reactions') + '|' + emoji + '|' + chip.textContent + '|' + mine;
        if (kept[state] && Date.now() - kept[state].at < KEEP_MS) {
            showTip(chip, kept[state].text);

            return;
        }
        var asked = tipAsked;
        tipTimer = window.setTimeout(function () {
            tipTimer = null;
            readList(box).then(function (groups) {
                var group = groups.find(function (candidate) {
                    return candidate.emoji === emoji;
                });
                var text = group ? names(group, moreLabel) : '';
                if (text !== '') {
                    kept[state] = { text: text, at: Date.now() };
                }
                if (asked === tipAsked) {
                    showTip(chip, text);
                }
            }).catch(function () {
                // No names, no tip.
            });
        }, TIP_AFTER_MS);
    }

    // A finger's tap also sends mouseover and focus; a tip shown then can cost the tap its click on iOS.
    var touchedAt = -Infinity;
    function touched() {
        return Date.now() - touchedAt < TOUCH_QUIET_MS;
    }
    function noteTouch(event) {
        if (event.pointerType !== 'mouse') {
            touchedAt = Date.now();
        }
    }
    document.addEventListener('pointerdown', noteTouch, true);
    document.addEventListener('pointerup', noteTouch, true);

    document.addEventListener('mouseover', function (event) {
        var chip = chipOf(event.target);
        if (chip && touched()) {
            return;
        }
        if (chip) {
            openTip(chip);
        } else if (tipChip) {
            hideTip();
        }
    });
    document.addEventListener('focusin', function (event) {
        var chip = chipOf(event.target);
        if (chip && (touched() || quietFocus)) {
            return;
        }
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

    if (typeof window.HTMLDialogElement === 'undefined') {
        return;
    }

    var dialog = null;
    var dialogBody = null;
    var opener = null;
    var dialogAsked = 0;

    function ensureDialog() {
        if (dialog) {
            return;
        }
        dialog = document.createElement('dialog');
        dialog.className = 'reactionsDialog';
        dialog.setAttribute('aria-labelledby', 'reactions-dialog-heading');
        var heading = document.createElement('h3');
        heading.id = 'reactions-dialog-heading';
        heading.textContent = label('data-reactions-label', 'Reactions');
        dialogBody = document.createElement('div');
        var close = document.createElement('form');
        close.method = 'dialog';
        var button = document.createElement('button');
        button.type = 'submit';
        button.textContent = label('data-close-label', 'Close');
        close.appendChild(button);
        dialog.appendChild(heading);
        dialog.appendChild(dialogBody);
        dialog.appendChild(close);
        document.body.appendChild(dialog);
        dialog.addEventListener('close', function () {
            dialogAsked += 1;
            if (opener && opener.isConnected) {
                opener.focus();
            }
            opener = null;
        });
        // The dialog's own padding is the dialog too: only a press outside its box is the backdrop.
        dialog.addEventListener('click', function (event) {
            var box = dialog.getBoundingClientRect();
            if (event.target === dialog && (event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom)) {
                dialog.close();
            }
        });
    }

    function member(person) {
        var item = document.createElement('li');
        var image = document.createElement('img');
        var link = document.createElement('a');
        image.src = person.imageUrl || label('data-no-image', '');
        image.alt = '';
        image.width = 24;
        image.height = 24;
        link.href = label('data-profile-url', '/member/__member__').replace('__member__', encodeURIComponent(String(person.id)));
        link.textContent = person.name;
        item.appendChild(image);
        item.appendChild(link);
        if (person.isAi) {
            var mark = document.createElement('span');
            mark.className = 'aiMark';
            mark.textContent = '(' + label('data-ai-label', 'AI') + ')';
            item.appendChild(document.createTextNode('\u00a0'));
            item.appendChild(mark);
        }

        return item;
    }

    function drawGroups(groups, emoji) {
        while (dialogBody.firstChild) {
            dialogBody.removeChild(dialogBody.firstChild);
        }
        var lead = groups.filter(function (group) {
            return group.emoji === emoji;
        });
        lead.concat(groups.filter(function (group) {
            return group.emoji !== emoji;
        })).forEach(function (group) {
            var section = document.createElement('section');
            var heading = document.createElement('p');
            var list = document.createElement('ul');
            heading.className = 'reactorsHeading';
            heading.appendChild(faceOf(group));
            heading.appendChild(document.createTextNode(' ' + group.count));
            group.members.forEach(function (person) {
                list.appendChild(member(person));
            });
            section.appendChild(heading);
            section.appendChild(list);
            if (group.count > group.members.length) {
                var more = document.createElement('p');
                more.className = 'reactorsMore';
                more.textContent = moreLabel.replace(':count', String(group.count - group.members.length));
                section.appendChild(more);
            }
            dialogBody.appendChild(section);
        });
    }

    function openDialog(chip) {
        ensureDialog();
        var asked = ++dialogAsked;
        readList(chip.closest('[data-reactions]')).then(function (groups) {
            if (asked !== dialogAsked || groups.length === 0) {
                return;
            }
            drawGroups(groups, emojiOf(chip));
            opener = chip;
            if (!dialog.open) {
                dialog.showModal();
            }
        }).catch(function () {
            // A refusal opens nothing.
        });
    }

    var press = null;
    // The press that landed, until the click its release makes: { pointerId, releasedAt }.
    var landed = null;

    function cancelPress() {
        if (press) {
            window.clearTimeout(press.timer);
            press = null;
        }
    }

    document.addEventListener('pointerdown', function (event) {
        // A press after the landed one was lifted is a new gesture; a second finger while it is held is not.
        if (landed && landed.releasedAt > 0) {
            landed = null;
        }
        var chip = chipOf(event.target);
        if (!chip || event.pointerType === 'mouse' || !event.isPrimary) {
            return;
        }
        cancelPress();
        var pointerId = event.pointerId;
        press = {
            pointerId: pointerId,
            x: event.clientX,
            y: event.clientY,
            timer: window.setTimeout(function () {
                press = null;
                landed = { pointerId: pointerId, releasedAt: 0 };
                hideTip();
                openDialog(chip);
            }, LONG_PRESS_MS),
        };
    }, true);
    document.addEventListener('pointermove', function (event) {
        if (press && Math.max(Math.abs(event.clientX - press.x), Math.abs(event.clientY - press.y)) >= MOVE_SLOP_PX) {
            cancelPress();
        }
    });
    document.addEventListener('pointerup', function (event) {
        cancelPress();
        if (landed && landed.pointerId === event.pointerId) {
            landed.releasedAt = Date.now();
        }
    });
    // A press taken over by a scroll makes no click, so nothing of it is held for the next tap.
    document.addEventListener('pointercancel', function (event) {
        cancelPress();
        if (landed && landed.pointerId === event.pointerId) {
            landed = null;
        }
    });
    // The click a landed press's release makes is neither a toggle nor, once the dialog is up, a press on its backdrop.
    document.addEventListener('click', function (event) {
        // A keyboard's click has no detail and is never the release's.
        if (event.detail === 0) {
            return;
        }
        if (landed && landed.releasedAt > 0 && Date.now() - landed.releasedAt < SYNTHETIC_CLICK_MS) {
            event.preventDefault();
            event.stopPropagation();
        }
        landed = null;
    }, true);
    document.addEventListener('contextmenu', function (event) {
        if (chipOf(event.target) && (press || landed)) {
            event.preventDefault();
        }
    });
})();
