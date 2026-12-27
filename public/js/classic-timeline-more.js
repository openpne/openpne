/*
 * OpenPNE 3's もっと読む for the Classic timeline: append the next page of rows in place. The pager
 * beside the list is the way on without this script, and comes back the moment a fetch fails.
 *
 * And OpenPNE 3's timelineDifferenceLoad: a list whose container names a poll URL takes the rows
 * posted since at its top, once a minute while the page is in view and once on coming back to it.
 *
 * Both arrive as the rows the server would have drawn, with the URL to ask next in a Link header.
 */
(function () {
    'use strict';

    /**
     * The URL a Link header names as rel="next", on the page's own origin; null otherwise. A next on
     * another origin is not followed: a header is not a place to send a member's session.
     */
    function nextUrl(linkHeader, base) {
        var parts = (linkHeader || '').split(',');
        var i;
        var match;
        var url;
        for (i = 0; i < parts.length; i += 1) {
            match = /<([^>]+)>\s*;\s*rel="?next"?/.exec(parts[i]);
            if (match) {
                try {
                    url = new URL(match[1], base);
                } catch (invalid) { // eslint-disable-line @typescript-eslint/no-unused-vars -- ES5 syntax: no optional catch binding
                    return null;
                }

                return url.origin === new URL(base).origin ? url.href : null;
            }
        }

        return null;
    }

    function topInView(top, viewportHeight) {
        return top >= 0 && top < viewportHeight;
    }

    if (typeof module !== 'undefined') {
        module.exports = { nextUrl: nextUrl, topInView: topInView };

        return;
    }

    if (!window.fetch || !window.URL) {
        return;
    }

    var INSERTED = 'classic-timeline:inserted';

    function announceInserted(root) {
        document.dispatchEvent(new CustomEvent(INSERTED, { detail: { root: root } }));
    }

    /**
     * The server pager that belongs to a list: the sibling box after the list's container, where
     * the screens put it. A gadget has none, and takes its failure as a control that stays.
     */
    function pagerFor(container) {
        var parent = container.parentNode;

        return parent ? parent.querySelector('[data-timeline-pager]') : null;
    }

    /**
     * Show the controls, and hide only the pager link the button stands in for: the way back to
     * the head stays on a page reached by its own cursor.
     */
    function apply(root) {
        var boxes = root.querySelectorAll('[data-timeline-loadmore-box]');
        var nexts = root.querySelectorAll('[data-timeline-pager] .next');
        var i;
        for (i = 0; i < boxes.length; i += 1) {
            boxes[i].removeAttribute('hidden');
        }
        for (i = 0; i < nexts.length; i += 1) {
            if (nexts[i].closest('[data-timeline-pager]').parentNode.querySelector('[data-timeline-loadmore-box]')) {
                nexts[i].setAttribute('hidden', '');
            }
        }
    }

    // Ids deleted on this page, so an answer that arrives late does not bring one back (classic-timeline-dialogs.js).
    var deleted = {};
    document.addEventListener('classic-timeline:deleted', function (event) {
        deleted[event.detail.id] = true;
    });

    /** The rows of an answer that the list can take: not deleted on this page, not already in it. */
    function admit(html, list) {
        var holder = document.createElement('div');
        var rows = [];
        var node;
        var id;
        holder.innerHTML = html;
        while ((node = holder.firstElementChild)) {
            holder.removeChild(node);
            id = node.getAttribute('data-timeline-id');
            if (id && !deleted[id] && !list.querySelector('[data-timeline-id="' + id + '"]')) {
                rows.push(node);
            }
        }

        return rows;
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-timeline-loadmore]') : null;
        if (!button || button.getAttribute('data-pending') === 'true') {
            return;
        }
        var box = button.closest('[data-timeline-loadmore-box]');
        var container = button.closest('[data-timeline-container]');
        var list = container ? container.querySelector('#timeline-list') : null;
        var url = button.getAttribute('data-next-url');
        if (!box || !list || !url) {
            return;
        }
        event.preventDefault();
        var loading = box.querySelector('[role="status"]');

        button.setAttribute('data-pending', 'true');
        button.style.display = 'none';
        if (loading) loading.style.display = 'block';
        container.setAttribute('aria-busy', 'true');

        function settle() {
            button.removeAttribute('data-pending');
            if (loading) loading.style.display = 'none';
            container.removeAttribute('aria-busy');
        }

        window.fetch(url, {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' }
        })
            .then(function (response) {
                var type = response.headers.get('Content-Type') || '';
                if (!response.ok || response.redirected || type.indexOf('text/html') !== 0) {
                    throw new Error('not a rows fragment');
                }

                return response.text().then(function (html) {
                    return { html: html, next: nextUrl(response.headers.get('Link'), window.location.href) };
                });
            })
            .then(function (page) {
                var rows = admit(page.html, list);
                var i;
                for (i = 0; i < rows.length; i += 1) {
                    list.appendChild(rows[i]);
                    announceInserted(rows[i]);
                }
                settle();
                if (page.next) {
                    button.setAttribute('data-next-url', page.next);
                    button.style.display = '';
                } else {
                    box.parentNode.removeChild(box);
                }
            })
            .catch(function () {
                // Nothing was drawn: the button and the pager come back, and the pager's links are
                // the plain navigation this whole control stands in for.
                settle();
                button.style.display = '';
                var pager = pagerFor(container);
                var next = pager ? pager.querySelector('.next') : null;
                if (next) next.removeAttribute('hidden');
            });
    });

    apply(document);

    var anchors = !!(window.CSS && window.CSS.supports && window.CSS.supports('overflow-anchor', 'auto'));
    var POLL_MS = 60000;
    var RETRY_MS = 5000;
    var RETRIES = 3;

    /** The first row whose foot is still below the top of the window: what the reader is looking at. */
    function rowInView(list) {
        var rows = list.children;
        var i;
        for (i = 0; i < rows.length; i += 1) {
            if (rows[i].getBoundingClientRect().bottom > 0) {
                return rows[i];
            }
        }

        return null;
    }

    function startPoll(container) {
        var list = container.querySelector('#timeline-list');
        var url = container.getAttribute('data-timeline-poll');
        if (!list || !url) {
            return;
        }
        var arrived = container.getAttribute('data-timeline-poll-arrived') || '';
        var readUrl = container.getAttribute('data-timeline-poll-read');
        var status = document.createElement('div');
        status.className = 'sr-only';
        status.setAttribute('role', 'status');
        container.appendChild(status);
        var pending = false;
        // The newest row put at the top and not yet read, kept apart from the poll's cursor: a row put
        // above a reader who scrolled down is read once they come back up to it.
        var unread = null;
        var reporting = false;
        var retry = null;
        var retries = 0;
        var stopped = false;

        function insert(html) {
            // A poll that failed after inserting, before its next URL was kept, is answered again.
            var fresh = admit(html, list);
            if (fresh.length === 0) {
                return;
            }

            // A browser without scroll anchoring has a reader scrolled into the list held by hand; one with it
            // is left to it, since holding by hand as well would move the other column of a gadget page.
            var anchor = !anchors && list.getBoundingClientRect().top < 0 ? rowInView(list) : null;
            var top = anchor ? anchor.getBoundingClientRect().top : 0;
            var first = list.firstChild;
            var i;
            for (i = 0; i < fresh.length; i += 1) {
                list.insertBefore(fresh[i], first);
            }
            if (anchor && anchor.getBoundingClientRect().top !== top) {
                window.scrollBy(0, anchor.getBoundingClientRect().top - top);
            }
            for (i = 0; i < fresh.length; i += 1) {
                announceInserted(fresh[i]);
            }
            if (readUrl) {
                unread = fresh[0].getAttribute('data-timeline-id');
                retries = 0;
            }
            var empty = container.parentNode ? container.parentNode.querySelector('[data-timeline-empty]') : null;
            if (empty) empty.parentNode.removeChild(empty);
            // Emptied first, so the same words arriving again are spoken again.
            status.textContent = '';
            window.setTimeout(function () {
                status.textContent = arrived;
            }, 100);
        }

        function report() {
            if (stopped || unread === null || reporting || retry !== null || document.visibilityState !== 'visible' || !topInView(list.getBoundingClientRect().top, window.innerHeight)) {
                return;
            }
            var id = unread;
            var meta = document.querySelector('meta[name="csrf-token"]');
            // Who the page was drawn for: refused when someone else has signed in since.
            var member = document.querySelector('meta[name="page-member"]');
            reporting = true;
            window.fetch(readUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': meta ? meta.getAttribute('content') : '',
                    'X-Page-Member': member ? member.getAttribute('content') : '',
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ messageId: Number(id) })
            })
                .then(function (response) {
                    // The transient failures Modern's mark-read retries (resources/js/lib/chat/use-mark-read.ts).
                    if (response.status >= 500 || response.status === 408 || response.status === 429) {
                        throw new Error('try again');
                    }
                    // Any other refusal would refuse the same id again; the next row to arrive is tried afresh.
                    if (unread === id) {
                        unread = null;
                    }
                })
                .catch(function () {
                    if (stopped || unread !== id) {
                        return;
                    }
                    retries += 1;
                    if (retries > RETRIES) {
                        unread = null;

                        return;
                    }
                    retry = window.setTimeout(function () {
                        retry = null;
                        report();
                    }, RETRY_MS);
                })
                .then(function () {
                    reporting = false;
                    report();
                });
        }

        var timer;

        function stop() {
            stopped = true;
            window.clearTimeout(retry);
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', poll);
            document.removeEventListener('visibilitychange', report);
            window.removeEventListener('scroll', report);
        }

        function poll() {
            if (pending || document.visibilityState !== 'visible') {
                return;
            }
            pending = true;
            window.fetch(url, {
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' }
            })
                .then(function (response) {
                    var type = response.headers.get('Content-Type') || '';
                    // Signed out, blocked or switched off: asking again each minute would only repeat it.
                    if (response.redirected || (response.status >= 400 && response.status < 500)) {
                        stop();
                    }
                    if (!response.ok || response.redirected || type.indexOf('text/html') !== 0) {
                        throw new Error('not a rows fragment');
                    }

                    return response.text().then(function (html) {
                        // Dropped with its cursor, so the poll on coming back asks for the same rows.
                        if (document.visibilityState !== 'visible') {
                            return;
                        }
                        insert(html);
                        url = nextUrl(response.headers.get('Link'), window.location.href) || url;
                        if (readUrl) {
                            report();
                        }
                    });
                })
                .catch(function () {
                    // What is on the page stays; the next tick asks again, and a reload answers an expired session.
                })
                .then(function () {
                    pending = false;
                });
        }

        timer = window.setInterval(poll, POLL_MS);
        document.addEventListener('visibilitychange', poll);
        if (readUrl) {
            document.addEventListener('visibilitychange', report);
            window.addEventListener('scroll', report, { passive: true });
        }
    }

    var polled = document.querySelectorAll('[data-timeline-poll]');
    var p;
    for (p = 0; p < polled.length; p += 1) {
        startPoll(polled[p]);
    }
})();
