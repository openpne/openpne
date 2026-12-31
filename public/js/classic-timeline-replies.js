/*
 * The OpenPNE 3 inline reply layer for the Classic timeline (timelineTemplate's comment block):
 * open a row's comment box in place, post into it, and pull the comments before (and, on a thread's
 * page, after) the ones it shows. Everything it touches ships as a working link or a working form, so a browser that never runs
 * this — or a fetch that fails — reaches the same places by ordinary navigation.
 *
 * Every lookup is row-local. The OpenPNE 3 ids repeat: two home gadgets both draw the viewer's own
 * post, so `#commentlist-7` is two elements and the one that matters is the one inside the row the
 * click came from.
 */
(function () {
    'use strict';

    var MAXLENGTH = 140;

    // Code points over the body with its newlines normalized the way the server normalizes them
    // (StoreReplyRequest), so this gate, the server's max:140 and the compose counter all measure
    // the same thing. String.length would count an astral emoji as two.
    function bodyLength(value) {
        return Array.from(value.replace(/\r\n?/g, '\n')).length;
    }

    function canSubmit(value) {
        var length = bodyLength(value);

        return length > 0 && length <= MAXLENGTH;
    }

    /**
     * Whether the box may be emptied once the post landed: only when it still holds what was sent.
     * The box stays editable while the reply is in flight, so a next draft typed on a slow line
     * is the member's, not the server's to discard.
     */
    function clearsBox(sent, current) {
        return sent === current;
    }

    /** False for a modified or non-primary click, which the browser answers itself (a new tab, a saved link). */
    function plainClick(event) {
        return !(event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button);
    }

    /**
     * What to tell the member when a reply is refused. Only the validator's line is taken from the
     * payload: `message` is a framework literal, in English whatever the site's language, for the
     * expired session and the rate limiter alike.
     */
    function errorText(status, data, fallback) {
        if (status === 422 && data && data.errors && data.errors.body && data.errors.body[0]) {
            return data.errors.body[0];
        }

        return fallback;
    }

    /** The query of the URL a Link header names under $rel, which is the next window's place; null when it names none. */
    function windowQuery(linkHeader, rel) {
        var match = new RegExp('<[^>?]*(\\?[^>]*)>\\s*;\\s*rel="?' + rel + '"?').exec(linkHeader || '');

        return match ? match[1] : null;
    }

    // `node --test` evaluates this file with a `module` in scope for the pure half, and without one for the DOM half.
    if (typeof module !== 'undefined') {
        module.exports = { bodyLength: bodyLength, canSubmit: canSubmit, errorText: errorText, clearsBox: clearsBox, windowQuery: windowQuery };

        return;
    }

    if (!window.fetch) {
        return; // every control is a link or a form of its own without us
    }

    var INSERTED = 'classic-timeline:inserted';

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');

        return meta ? meta.getAttribute('content') : '';
    }

    /** Who the page was drawn for: a reply is refused when someone else has signed in since. */
    function pageMember() {
        var meta = document.querySelector('meta[name="page-member"]');

        return meta ? meta.getAttribute('content') : '';
    }

    /** $selector within $root, plus $root itself when it matches (an inserted node can be one). */
    function within(root, selector) {
        var found = root.matches && root.matches(selector) ? [root] : [];
        var nodes = root.querySelectorAll(selector);
        var i;
        for (i = 0; i < nodes.length; i += 1) {
            found.push(nodes[i]);
        }

        return found;
    }

    function announceInserted(root) {
        document.dispatchEvent(new CustomEvent(INSERTED, { detail: { root: root } }));
    }

    // Ids deleted on this page, so an answer that arrives late does not bring one back (classic-timeline-dialogs.js).
    var deleted = {};
    document.addEventListener('classic-timeline:deleted', function (event) {
        deleted[event.detail.id] = true;
    });

    /** The comment box of the row an element sits in, or null when that row has none. */
    function replyForm(element) {
        var row = element.closest ? element.closest('.timeline-post') : null;

        return row ? row.querySelector('[data-timeline-reply]') : null;
    }

    /** The box stays for the next reply, which is one of its own, even in the same words (App\Support\SentOnce). */
    function renewKey(key) {
        if (key) {
            key.value = Array.from(window.crypto.getRandomValues(new Uint8Array(16)), function (byte) {
                return ('0' + byte.toString(16)).slice(-2);
            }).join('');
        }
    }

    function syncButton(form) {
        var input = form.querySelector('.timeline-post-comment-form-input');
        var button = form.querySelector('button[type="submit"]');
        if (input && button) {
            button.disabled = form.getAttribute('data-pending') === 'true' || !canSubmit(input.value);
        }
    }

    /**
     * OpenPNE 3 opened the box on rows that already had comments and left it closed elsewhere until
     * コメントする was clicked; the load-more control appears only once the layer is live, since
     * without it the link is a plain jump to the thread.
     */
    function apply(root) {
        var forms = within(root, '[data-timeline-reply]');
        var links = within(root, '.timeline-comment-loadmore');
        var i;
        for (i = 0; i < forms.length; i += 1) {
            syncButton(forms[i]);
            if (forms[i].parentNode.querySelector('.timeline-post-comment')) {
                forms[i].classList.add('comment-form-show');
            }
        }
        for (i = 0; i < links.length; i += 1) {
            links[i].style.display = 'block';
        }
    }

    document.addEventListener('click', function (event) {
        var link = event.target.closest ? event.target.closest('.timeline-comment-link') : null;
        if (!link || !plainClick(event)) {
            return;
        }
        // The thread page's own row has no inline box: there the link is the same-page jump to the
        // reply form below it, and must stay one.
        var form = replyForm(link);
        if (!form) {
            return;
        }
        event.preventDefault();
        form.classList.add('comment-form-show');
        var input = form.querySelector('.timeline-post-comment-form-input');
        if (input) {
            input.focus();
        }
    });

    document.addEventListener('input', function (event) {
        var input = event.target;
        if (!input.classList || !input.classList.contains('timeline-post-comment-form-input')) {
            return;
        }
        var form = input.closest ? input.closest('[data-timeline-reply]') : null;
        if (form) {
            syncButton(form);
        }
    });

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form.hasAttribute || !form.hasAttribute('data-timeline-reply')) {
            return;
        }
        event.preventDefault();
        // One reply per submit: a second click while the first is in flight would post it twice.
        if (form.getAttribute('data-pending') === 'true') {
            return;
        }
        var input = form.querySelector('.timeline-post-comment-form-input');
        if (!input || !canSubmit(input.value)) {
            return;
        }

        var comments = form.parentNode;
        var loader = comments.querySelector('.timeline-post-comment-form-loader[role="status"]');
        var error = comments.querySelector('.timeline-post-comment-form-loader[role="alert"]');
        form.setAttribute('data-pending', 'true');
        form.setAttribute('aria-busy', 'true');
        syncButton(form);
        if (loader) loader.style.display = 'block';
        if (error) {
            error.textContent = '';
            error.style.display = 'none';
        }

        var sent = input.value;
        var key = form.querySelector('input[name="_send_key"]');
        var status = 0;
        fetch(form.getAttribute('action'), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'X-CSRF-TOKEN': csrfToken(),
                'X-Page-Member': pageMember(),
                'X-Send-Key': key ? key.value : '',
                'X-Requested-With': 'XMLHttpRequest',
                Accept: 'application/json',
                'Content-Type': 'application/x-www-form-urlencoded',
            },
            body: 'body=' + encodeURIComponent(sent),
        })
            .then(function (response) {
                status = response.status;
                // A refusal answers with JSON too; a session that expired answers with a page,
                // and a page is not a row to insert whatever its status.
                var type = response.headers.get('Content-Type') || '';
                if (response.redirected || type.indexOf('application/json') !== 0) {
                    return null;
                }

                return response.json().catch(function () {
                    return null;
                });
            })
            .then(function (data) {
                if (status !== 201 || !data || typeof data.html !== 'string') {
                    throw errorText(status, data, form.getAttribute('data-error-text'));
                }
                form.insertAdjacentHTML('beforebegin', data.html);
                renewKey(key);
                if (clearsBox(sent, input.value)) {
                    input.value = '';
                }
                announceInserted(comments);
            })
            .catch(function (reason) {
                if (error) {
                    error.textContent = typeof reason === 'string' ? reason : form.getAttribute('data-error-text');
                    error.style.display = 'block';
                }
            })
            // Reached whether the reply landed or not — the lock is what a second submit reads.
            .then(function () {
                form.removeAttribute('data-pending');
                form.setAttribute('aria-busy', 'false');
                if (loader) loader.style.display = 'none';
                syncButton(form);
            });
    });

    /** The rows of an answer that the list can take: not deleted on this page, not already in it. */
    function replyRows(html, comments) {
        var holder = document.createElement('div');
        var rows = [];
        var node;
        var id;
        holder.innerHTML = html;
        while ((node = holder.firstElementChild)) {
            holder.removeChild(node);
            id = node.getAttribute('data-timeline-id');
            if (id && !deleted[id] && !comments.querySelector('[data-timeline-id="' + id + '"]')) {
                rows.push(node);
            }
        }

        return rows;
    }

    document.addEventListener('click', function (event) {
        var link = event.target.closest ? event.target.closest('.timeline-comment-loadmore') : null;
        if (!link || !plainClick(event)) {
            return;
        }
        var row = link.closest('.timeline-post');
        var comments = row ? row.querySelector('.timeline-post-comments') : null;
        var url = link.getAttribute('data-replies-url');
        // No list, no url, or the last try failed: the href is the thread page, and it goes there.
        if (!comments || !url || link.getAttribute('data-failed') === 'true') {
            return;
        }
        event.preventDefault();
        if (link.getAttribute('data-pending') === 'true') {
            return; // one fetch per control
        }
        link.setAttribute('data-pending', 'true');
        var later = link.classList.contains('timeline-comment-loadlater');
        var loader = link.querySelector('.timeline-comment-loader');
        if (loader) loader.style.display = 'inline';
        comments.setAttribute('aria-busy', 'true');

        fetch(url, {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        })
            .then(function (response) {
                // A session that expired answers with the login page. Inserting that would put a
                // form asking for a password under a post, so only ever accept the fragment.
                var type = response.headers.get('Content-Type') || '';
                if (!response.ok || response.redirected || type.indexOf('text/html') !== 0) {
                    throw new Error('unexpected response');
                }

                return response.text().then(function (html) {
                    return { html: html, next: windowQuery(response.headers.get('Link'), later ? 'next' : 'prev') };
                });
            })
            .then(function (page) {
                link.removeAttribute('data-pending');
                if (loader) loader.style.display = 'none';
                comments.setAttribute('aria-busy', 'false');
                var shown = comments.querySelectorAll('.timeline-post-comment');
                var before = later ? comments.querySelector('[data-timeline-reply]') : shown[0] || comments.querySelector('[data-timeline-reply]');
                var rows = replyRows(page.html, comments);
                var i;
                for (i = 0; i < rows.length; i += 1) {
                    comments.insertBefore(rows[i], before);
                }
                if (page.next) {
                    link.setAttribute('data-replies-url', url.split('?')[0] + page.next);
                    link.setAttribute('href', link.getAttribute('href').split('?')[0] + page.next);
                } else {
                    link.style.display = 'none';
                }
                if (rows.length) comments.setAttribute('data-grown', '');
                announceInserted(comments);
            })
            .catch(function () {
                // The control stays, and its next click is the link it always was: the thread page
                // draws the same replies, and a second fetch would only fail the same way.
                link.removeAttribute('data-pending');
                link.setAttribute('data-failed', 'true');
                if (loader) loader.style.display = 'none';
                comments.setAttribute('aria-busy', 'false');
            });
    });

    /**
     * The thread's own page draws one window again on Back or a reload, not all that was read in here,
     * and a form on it comes back to the address it was sent from. So once more has been read in, the
     * address names the reply being read, and the history entry says where in the view it stood.
     */
    var thread = document.querySelector('[data-timeline-thread]');

    function setPlace(address, place) {
        // The page was longer when the browser noted its offset, so an entry with a place of its own does without it.
        window.history.scrollRestoration = place ? 'manual' : 'auto';
        window.history.replaceState(Object.assign({}, window.history.state, { timelinePlace: place }), '', address);
    }

    function keepPlace(row) {
        // Back at the top the post is what is read, and a reply in the address would take the reader off it.
        if (!row && window.scrollY === 0) {
            if (window.location.search) setPlace(window.location.pathname, null);

            return;
        }
        if (!thread.hasAttribute('data-grown')) {
            return;
        }
        var rows = thread.querySelectorAll('.timeline-post-comment');
        var i;
        for (i = 0; !row && i < rows.length; i += 1) {
            if (rows[i].getBoundingClientRect().bottom > 0) {
                row = rows[i];
            }
        }
        row = row || rows[rows.length - 1];
        if (row) {
            setPlace(window.location.pathname + '?reply=' + row.getAttribute('data-timeline-id'), {
                id: row.getAttribute('data-timeline-id'),
                top: row.getBoundingClientRect().top,
            });
        }
    }

    function threadReply(id) {
        return thread.querySelector('.timeline-post-comment[data-timeline-id="' + id + '"]');
    }

    function goToPlace(place) {
        var row = threadReply(place.id);
        if (row) window.scrollBy(0, row.getBoundingClientRect().top - place.top);
    }

    if (thread) {
        var settling;
        window.addEventListener('scroll', function () {
            clearTimeout(settling);
            settling = setTimeout(keepPlace, 200, null);
        }, { passive: true });
        // Whatever leaves the page, before the scroll has settled or from a row further down than the first in view.
        ['click', 'submit'].forEach(function (type) {
            window.addEventListener(type, function (event) {
                var target = event.target.closest ? event.target : null;
                if (target && !event.defaultPrevented && (type === 'submit' || (target.closest('a[href]') && plainClick(event)))) {
                    keepPlace(target.closest('.timeline-post-comment'));
                }
            });
        });

        var kept = window.history.state && window.history.state.timelinePlace;
        var asked = /[?&]reply=(\d+)/.exec(window.location.search);
        if (kept) {
            goToPlace(kept);
            window.addEventListener('load', function () {
                goToPlace(kept);
                // After the load is over, or the browser goes to its old offset now. From here on its own is good again.
                setTimeout(setPlace, 0, window.location.href, null);
            });
        } else if (asked && !window.location.hash) {
            // A login on the way keeps the address and drops its fragment.
            var goToAsked = function () {
                var landed = threadReply(asked[1]);
                if (landed && window.scrollY === 0) landed.scrollIntoView();
            };
            var arrival = window.performance.getEntriesByType('navigation')[0];
            if (arrival && (arrival.type === 'back_forward' || arrival.type === 'reload')) {
                // The browser may have an offset of its own to put back, which Firefox does later than this and not once this has scrolled.
                window.addEventListener('load', function () { setTimeout(goToAsked, 0); });
            } else {
                goToAsked();
            }
        }
    }

    document.addEventListener(INSERTED, function (event) {
        apply(event.detail && event.detail.root ? event.detail.root : document);
    });

    apply(document);
})();
