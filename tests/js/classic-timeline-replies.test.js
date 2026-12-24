import '../../resources/js/components/compose/test-dom.ts';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { runInThisContext } from 'node:vm';

/**
 * The script is loaded the way the browser loads it (evaluated, not imported) with a `module` in
 * scope: that branch hands back the pure half and skips the DOM wiring.
 */
const load = (path) => {
    const source = readFileSync(fileURLToPath(new URL(`../../${path}`, import.meta.url)), 'utf8');
    const script = { exports: {} };
    runInThisContext(`(function (module) {\n${source}\n})`, { filename: path })(script);

    return script.exports;
};

const { bodyLength, canSubmit, errorText, clearsBox, windowQuery } = load('public/js/classic-timeline-replies.js');
const compose = load('public/js/classic-timeline-compose.js');

const GRIN = '\u{1F600}';

test('a body is measured in code points over server-normalized newlines', () => {
    assert.equal(bodyLength(''), 0);
    assert.equal(bodyLength(GRIN), 1); // String.length would say 2
    assert.equal(bodyLength('a\r\nb'), 3);
    assert.equal(bodyLength('a\rb'), 3);
});

test('the two Classic compose paths count the same body the same way', () => {
    // One endpoint, one max:140: a rule that drifted here would refuse a body the box accepted.
    for (const value of ['', GRIN, 'a\r\nb', 'a\rb', `${GRIN}\r\n${GRIN}`, 'hi @Alice #tag']) {
        assert.equal(bodyLength(value), compose.bodyLength(value), JSON.stringify(value));
    }
});

test('an empty body and one past 140 code points cannot be submitted', () => {
    assert.equal(canSubmit(''), false);
    assert.equal(canSubmit('a'), true);
    assert.equal(canSubmit('a'.repeat(140)), true);
    assert.equal(canSubmit('a'.repeat(141)), false);
    assert.equal(canSubmit(GRIN.repeat(140)), true); // 280 UTF-16 units, 140 code points
});

test("a refusal shows the validator's line", () => {
    assert.equal(errorText(422, { errors: { body: ['本文は140文字以内'] } }, 'fallback'), '本文は140文字以内');
});

test('every other refusal shows the page\'s own words, never the framework message', () => {
    // 401 / 419 / 429 answer with an English literal whatever the site's language.
    assert.equal(errorText(419, { message: 'CSRF token mismatch.' }, 'fallback'), 'fallback');
    assert.equal(errorText(429, { message: 'Too Many Attempts.' }, 'fallback'), 'fallback');
    assert.equal(errorText(422, { message: 'The given data was invalid.' }, 'fallback'), 'fallback');
    assert.equal(errorText(500, null, 'fallback'), 'fallback');
    assert.equal(errorText(0, undefined, 'fallback'), 'fallback');
    // An `errors` payload on any other status is not the validator's.
    assert.equal(errorText(403, { errors: { body: ['leaked'] } }, 'fallback'), 'fallback');
});

test('a landed post empties the box only while it still holds what was sent', () => {
    assert.equal(clearsBox('hello', 'hello'), true);
    assert.equal(clearsBox('hello', 'hello and more'), false);
    assert.equal(clearsBox('hello', ''), false);
});

// --- the DOM half: evaluated without `module`, against a happy-dom document ---

const wire = (path) => {
    runInThisContext(readFileSync(fileURLToPath(new URL(`../../${path}`, import.meta.url)), 'utf8'), { filename: path });
};

window.fetch = () => new Promise(() => {});
// The controls as the Classic partials draw them: every one is a link with a real destination.
document.body.innerHTML = `
    <div id="notificationCenter">
        <a href="/notifications" class="ncbuttonLink" aria-expanded="false" aria-controls="notificationCenterDetail"
           data-notification-center-url="/notifications/center" data-notification-center-counts-url="/notifications/center/counts"><img alt=""></a>
        <div id="notificationCenterDetail">
            <div id="notificationCenterLoading"></div>
            <div id="notificationCenterError"></div>
        </div>
    </div>
    <div class="timeline-post" data-timeline-id="1">
        <dialog id="timeline-post-delete-confirm-1"><form method="post" action="/timeline/1/delete"><button type="submit">削除</button></form></dialog>
        <a href="/files/full.jpg" rel="lightbox"><div><img class="timeline-post-image" src="/files/thumb.jpg" alt=""></div></a>
        <div class="timeline-post-control">
            <a class="timeline-comment-link" href="/timeline/1#timeline-reply-form">コメントする</a>
            <a class="timeline-post-delete-confirm-link" href="/timeline/1/delete" data-dialog="timeline-post-delete-confirm-1">削除</a>
            <a class="timeline-comment-loadmore" href="/timeline/1" data-replies-url="/timeline/1/replies">もっと見る<span class="timeline-comment-loader"></span></a>
            <div class="timeline-post-comments">
                <form data-timeline-reply action="/timeline/1/reply">
                    <textarea class="timeline-post-comment-form-input"></textarea>
                    <button type="submit">投稿</button>
                </form>
            </div>
        </div>
    </div>
    <dialog data-timeline-lightbox><img src="" alt=""></dialog>
    <div class="parts line" id="backLink"><a href="/friend/list" data-history-back>前のページに戻る</a></div>
    <a class="reply" href="#formCommunityTopicComment" data-comment-reply="#comment_body" data-number="3" data-name="Alice">返信</a>
    <textarea id="comment_body"></textarea>`;
wire('public/js/classic-timeline-replies.js');
wire('public/js/classic-timeline-dialogs.js');
wire('public/js/classic-notification-center.js');
wire('public/js/classic-history-back.js');
wire('public/js/classic-comment-reply.js');
// The back line steps back only with history behind it, so give the document one entry to return to.
window.history.pushState({}, '', '/topics/1');

const bell = document.querySelector('#notificationCenter .ncbuttonLink');
const commentLink = document.querySelector('.timeline-comment-link');
const loadMore = document.querySelector('.timeline-comment-loadmore');
const deleteLink = document.querySelector('.timeline-post-delete-confirm-link');
const lightboxLink = document.querySelector('a[rel="lightbox"]');
const backLink = document.querySelector('a[data-history-back]');
const replyLink = document.querySelector('a[data-comment-reply]');
const commentBox = document.getElementById('comment_body');
const form = document.querySelector('[data-timeline-reply]');
const confirmDialog = document.getElementById('timeline-post-delete-confirm-1');
const lightbox = document.querySelector('dialog[data-timeline-lightbox]');

const click = (target, init) => {
    const event = new MouseEvent('click', { bubbles: true, cancelable: true, ...init });
    target.dispatchEvent(event);

    return event;
};

beforeEach(() => {
    bell.setAttribute('aria-expanded', 'false');
    form.classList.remove('comment-form-show');
    loadMore.removeAttribute('data-pending');
    loadMore.removeAttribute('data-failed');
    for (const dialog of [confirmDialog, lightbox]) {
        if (dialog.open) dialog.close();
    }
    lightbox.querySelector('img').src = '';
    commentBox.value = '';
});

test('a plain click on the back line steps the browser back in place', () => {
    // With no history the script falls through to the href, so the guard is what is measured
    // only while there is an entry to go back to.
    assert.ok(window.history.length > 1);
    let stepped = false;
    window.addEventListener('popstate', () => { stepped = true; }, { once: true });

    assert.equal(click(backLink, {}).defaultPrevented, true);
    assert.equal(stepped, true); // happy-dom dispatches the popstate synchronously
    window.history.pushState({}, '', '/topics/1'); // restore the entry the step consumed
});

test('a plain click on a comment Reply link quotes it into the box', () => {
    assert.equal(click(replyLink, {}).defaultPrevented, true);
    assert.equal(commentBox.value, '>>3 Alice\n');
});

test('a plain click on コメントする opens the box in place', () => {
    assert.equal(click(commentLink, {}).defaultPrevented, true);
    assert.equal(form.classList.contains('comment-form-show'), true);
});

test('a plain click on the load-more control is taken over', () => {
    assert.equal(click(loadMore, {}).defaultPrevented, true);
});

test('a plain click on 削除 opens the row\'s own confirmation', () => {
    assert.equal(click(deleteLink, {}).defaultPrevented, true);
    assert.equal(confirmDialog.open, true);
});

test('a plain click on an attached image opens the lightbox on the full-size file', () => {
    assert.equal(click(lightboxLink, {}).defaultPrevented, true);
    assert.equal(lightbox.open, true);
    assert.equal(lightbox.querySelector('img').getAttribute('src'), lightboxLink.href);
});

test('a plain click on the notification bell opens the panel in place', () => {
    assert.equal(click(bell, {}).defaultPrevented, true);
    assert.equal(bell.getAttribute('aria-expanded'), 'true');
});

test('a modified or non-primary click is left to the browser', () => {
    assert.ok(window.history.length > 1); // else the back line falls through for a plain click too
    for (const init of [{ metaKey: true }, { ctrlKey: true }, { shiftKey: true }, { altKey: true }, { button: 1 }]) {
        const label = JSON.stringify(init);
        assert.equal(click(bell, init).defaultPrevented, false, label);
        assert.equal(bell.getAttribute('aria-expanded'), 'false', label);
        assert.equal(click(commentLink, init).defaultPrevented, false, label);
        assert.equal(form.classList.contains('comment-form-show'), false, label);
        assert.equal(click(loadMore, init).defaultPrevented, false, label);
        assert.equal(click(deleteLink, init).defaultPrevented, false, label);
        assert.equal(confirmDialog.open, false, label);
        assert.equal(click(lightboxLink, init).defaultPrevented, false, label);
        assert.equal(lightbox.open, false, label);
        assert.equal(click(backLink, init).defaultPrevented, false, label);
        assert.equal(click(replyLink, init).defaultPrevented, false, label);
        assert.equal(commentBox.value, '', label);
    }
});

test('only a press beyond the dialog box closes it, not one on its padding', () => {
    confirmDialog.showModal();
    confirmDialog.getBoundingClientRect = () => ({ left: 100, right: 300, top: 100, bottom: 200 });
    const press = (x, y) => {
        confirmDialog.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, clientX: x, clientY: y }));
        click(confirmDialog, { clientX: x, clientY: y });
    };

    press(105, 105);
    assert.equal(confirmDialog.open, true);
    press(50, 50);
    assert.equal(confirmDialog.open, false);
    delete confirmDialog.getBoundingClientRect;
});

test('the next window is read from the Link header, each direction for itself', () => {
    const header = '<http://site.test/timeline/1/replies?replies=before-5>; rel="prev", <http://site.test/timeline/1/replies?replies=after-9>; rel="next"';
    assert.equal(windowQuery(header, 'prev'), '?replies=before-5');
    assert.equal(windowQuery(header, 'next'), '?replies=after-9');
    assert.equal(windowQuery('<http://site.test/timeline/1/replies?replies=after-9>; rel="next"', 'prev'), null);
    assert.equal(windowQuery(null, 'prev'), null);
});

test('earlier comments go above the ones shown, which stay as they are, and the control moves on to the next window', async () => {
    const comments = document.querySelector('.timeline-post-comments');
    const row = (id) => `<div class="timeline-post-comment" data-timeline-id="${id}"></div>`;
    comments.insertAdjacentHTML('afterbegin', row(30));
    const shown = comments.firstElementChild;
    const ids = () => [...comments.querySelectorAll('.timeline-post-comment')].map((node) => node.getAttribute('data-timeline-id'));
    const answer = async (html, link) => {
        let respond;
        let asked;
        window.fetch = (url) => new Promise((resolve) => { asked = url; respond = resolve; });
        click(loadMore);
        // Deleted in another copy of the row while the answer is on its way.
        document.dispatchEvent(new CustomEvent('classic-timeline:deleted', { detail: { id: '21' } }));
        respond({ ok: true, redirected: false, headers: new Headers({ 'Content-Type': 'text/html', ...link }), text: () => Promise.resolve(html) });
        await new Promise((resolve) => setTimeout(resolve, 0));

        return asked;
    };
    loadMore.setAttribute('data-replies-url', '/timeline/1/replies?replies=before-30');

    await answer(row(20) + row(21) + row(22), { Link: '<http://site.test/timeline/1/replies?replies=before-20>; rel="prev", <http://site.test/timeline/1/replies?replies=after-22>; rel="next"' });

    assert.deepEqual(ids(), ['20', '22', '30']);
    assert.equal(comments.querySelector('[data-timeline-id="30"]'), shown);
    assert.equal(loadMore.getAttribute('href'), '/timeline/1?replies=before-20');
    assert.notEqual(loadMore.style.display, 'none');

    // The start of the thread: nothing before it is named, and the control has done its work.
    assert.equal(await answer(row(10), { Link: '<http://site.test/timeline/1/replies?replies=after-10>; rel="next"' }), '/timeline/1/replies?replies=before-20');
    assert.deepEqual(ids(), ['10', '20', '22', '30']);
    assert.equal(loadMore.style.display, 'none');

    for (const node of comments.querySelectorAll('.timeline-post-comment')) node.remove();
    window.fetch = () => new Promise(() => {});
});

test('later comments go below the ones shown, above the box', async () => {
    const comments = document.querySelector('.timeline-post-comments');
    comments.insertAdjacentHTML('afterbegin', '<div class="timeline-post-comment" data-timeline-id="30"></div>');
    comments.insertAdjacentHTML('afterend', '<a class="timeline-comment-loadmore timeline-comment-loadlater" href="/timeline/1?replies=after-30" data-replies-url="/timeline/1/replies?replies=after-30">後</a>');
    window.fetch = () => Promise.resolve({ ok: true, redirected: false, headers: new Headers({ 'Content-Type': 'text/html', Link: '<http://site.test/timeline/1/replies?replies=before-40>; rel="prev"' }), text: () => Promise.resolve('<div class="timeline-post-comment" data-timeline-id="40"></div>') });

    click(comments.nextElementSibling);
    await new Promise((resolve) => setTimeout(resolve, 0));

    assert.deepEqual([...comments.children].map((node) => node.getAttribute('data-timeline-id')), ['30', '40', null]);
    assert.equal(comments.nextElementSibling.style.display, 'none');

    comments.nextElementSibling.remove();
    for (const node of comments.querySelectorAll('.timeline-post-comment')) node.remove();
    window.fetch = () => new Promise(() => {});
});
