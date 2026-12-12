import '../../resources/js/components/compose/test-dom.ts';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { runInThisContext } from 'node:vm';

const source = readFileSync(fileURLToPath(new URL('../../public/js/classic-reactions.js', import.meta.url)), 'utf8');
const pure = { exports: {} };
runInThisContext(`(function (module) {\n${source}\n})`, { filename: 'classic-reactions.js' })(pure);
const { holds, names } = pure.exports;

const HEART = '❤️';
const LIKE = '\u{1F44D}';

test('holding an emoji is an exact match on a chip of the viewer', () => {
    const chips = [{ emoji: HEART, count: 2, mine: true }, { emoji: LIKE, count: 1, mine: false }];

    assert.equal(holds(chips, HEART), true);
    assert.equal(holds(chips, '❤'), false); // the bare dingbat is another reaction
    assert.equal(holds(chips, LIKE), false);
    assert.equal(holds([], HEART), false);
});

test('a tip lists twenty names and counts the rest, including those the server did not send', () => {
    const members = Array.from({ length: 25 }, (_, i) => ({ name: `m${i}` }));

    assert.equal(names({ count: 2, members: members.slice(0, 2) }, 'and :count more'), 'm0, m1');
    assert.equal(names({ count: 25, members }, 'and :count more'), `${members.slice(0, 20).map((m) => m.name).join(', ')} and 5 more`);
    assert.equal(names({ count: 130, members: members.slice(0, 2) }, 'ほか:count人'), 'm0, m1 ほか128人');
    assert.equal(names({ count: 0, members: [] }, 'and :count more'), '');
});

// --- the DOM half: evaluated without `module`, against a happy-dom document ---

// A page URL, so a button's formAction resolves as it does in the browser.
window.happyDOM.setURL('https://sns.example/diary/1');

document.body.innerHTML = `
    <div class="like" id="like-diary-1" data-reactions="diary-1" data-reactions-list="/diary/1/reactions">
        <form method="POST" action="/diary/1/reactions" data-reactions-store="/diary/1/reactions" data-reactions-delete="/diary/1/reactions/delete">
            <input type="hidden" name="_token" value="t">
            <input type="hidden" name="respond" value="page">
            <span class="reactionChips"><button type="submit" class="reactionChip" name="emoji" value="${LIKE}" formaction="/diary/1/reactions" aria-pressed="false">${LIKE} <span class="reactionCount">1</span></button></span>
            <details class="reactionAdd"><summary title="Add a reaction"></summary><span class="reactionPicker"><button type="submit" name="emoji" value="${HEART}" formaction="/diary/1/reactions" aria-pressed="false">${HEART}</button></span></details>
        </form>
    </div>`;

const sent = [];
let finishBody = null;
window.fetch = (url, init) => {
    if (init?.method !== 'POST') {
        return new Promise(() => {});
    }
    sent.push({ url: String(url), body: init.body });

    return Promise.resolve({
        ok: true,
        // The headers are in; the body is not.
        json: () => new Promise((resolve) => {
            finishBody = () => resolve({ reactions: [{ emoji: LIKE, count: 2, mine: true }] });
        }),
    });
};
runInThisContext(source, { filename: 'classic-reactions.js' });

const box = document.querySelector('[data-reactions]');
const press = (button) => {
    const event = new window.SubmitEvent('submit', { bubbles: true, cancelable: true, submitter: button });
    button.form.dispatchEvent(event);

    return event.defaultPrevented;
};
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

test('a press is sent once with the token and emoji, and the box stays busy until the answer is drawn', async () => {
    const chip = box.querySelector('.reactionChip');
    assert.equal(press(chip), true);
    await settle();

    assert.equal(sent.length, 1);
    assert.match(sent[0].url, /\/diary\/1\/reactions$/);
    assert.equal(sent[0].body.get('_token'), 't');
    assert.equal(sent[0].body.get('emoji'), LIKE);
    assert.equal(sent[0].body.has('respond'), false);

    // A second press while the body is still on its way would go out with the old chip's formaction.
    assert.equal(press(box.querySelector('.reactionChip')), true);
    await settle();
    assert.equal(sent.length, 1);
    assert.equal(box.hasAttribute('data-reactions-pending'), true);

    finishBody();
    await settle();
    await settle();
    assert.equal(box.hasAttribute('data-reactions-pending'), false);
    const redrawn = box.querySelector('.reactionChip');
    assert.equal(redrawn.getAttribute('aria-pressed'), 'true');
    assert.equal(redrawn.getAttribute('formaction'), '/diary/1/reactions/delete');
    assert.equal(redrawn.querySelector('.reactionCount').textContent, '2');
});

test('a press while busy from the picker still closes the picker', async () => {
    box.setAttribute('data-reactions-pending', '');
    const details = box.querySelector('details');
    details.open = true;

    assert.equal(press(box.querySelector('.reactionPicker button')), true);
    await settle();

    assert.equal(details.open, false);
    box.removeAttribute('data-reactions-pending');
});

test('a fetch that fails sends nothing more and leaves the box free', async () => {
    const before = sent.length;
    window.fetch = (url, init) => {
        sent.push({ url: String(url), body: init.body });

        return Promise.reject(new TypeError('Failed to fetch'));
    };
    const submitted = [];
    box.querySelector('form').addEventListener('submit', (event) => submitted.push(event.defaultPrevented));

    assert.equal(press(box.querySelector('.reactionChip')), true);
    await settle();
    await settle();

    assert.equal(sent.length, before + 1);
    assert.equal(submitted.length, 1); // only the press itself; no native resend follows
    assert.equal(box.hasAttribute('data-reactions-pending'), false);
});
