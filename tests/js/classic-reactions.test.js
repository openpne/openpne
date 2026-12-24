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
            <details class="reactionAdd"><summary title="Add a reaction"></summary><span class="reactionPicker"><button name="emoji" value="${HEART}" aria-pressed="false">${HEART}</button></span></details>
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
            finishBody = () => resolve({ reactions: [{ emoji: LIKE, count: 2, mine: true }, { emoji: HEART, count: 1, mine: false }] });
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
    // The same item drawn again for a reader who may not press it.
    const twin = document.createElement('div');
    twin.className = 'like';
    twin.setAttribute('data-reactions', 'diary-1');
    twin.setAttribute('data-reactions-list', '/diary/1/reactions');
    twin.innerHTML = '<span class="reactionChips"></span>';
    document.body.appendChild(twin);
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
    const [text, other] = twin.querySelectorAll('.reactionChip');
    assert.deepEqual([text.tagName, text.getAttribute('data-emoji'), text.getAttribute('tabindex'), text.className], ['SPAN', LIKE, '0', 'reactionChip reactionChipMine']);
    assert.deepEqual([other.getAttribute('data-emoji'), other.className], [HEART, 'reactionChip']);
    twin.remove();
});

test('a press while busy from the picker still closes the picker', async () => {
    const before = sent.length;
    press(box.querySelector('.reactionChip'));
    await settle();
    const details = box.querySelector('details');
    details.open = true;

    assert.equal(press(box.querySelector('.reactionPicker button')), true);
    await settle();

    assert.equal(details.open, false);
    assert.equal(sent.length, before + 1);
    finishBody();
    await settle();
    await settle();
});

test('a box a fragment swapped in while its item was busy stays busy, and the answer reaches it', async () => {
    const before = sent.length;
    press(box.querySelector('.reactionChip'));
    await settle();
    const fresh = box.cloneNode(true);
    fresh.removeAttribute('data-reactions-pending');
    box.after(fresh);
    const changed = [];
    fresh.addEventListener('classic-reactions:changed', () => changed.push(true));

    press(fresh.querySelector('.reactionChip'));
    await settle();
    assert.equal(sent.length, before + 1);

    finishBody();
    await settle();
    await settle();
    assert.equal(fresh.querySelector('.reactionCount').textContent, '2');
    assert.equal(changed.length, 1);
    fresh.remove();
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

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
// Reads never answer; a press fails at once, so its item is not left busy for the next test.
const hang = (url, init) => (init?.method === 'POST' ? Promise.reject(new TypeError('offline')) : new Promise(() => {}));
const lists = [];
const serveList = (members) => {
    window.fetch = (url, init) => {
        if (init.method === 'POST') {
            return hang(url, init);
        }
        lists.push(String(url));
        assert.equal(init.headers['X-Requested-With'], 'XMLHttpRequest');

        return Promise.resolve({ ok: true, json: () => Promise.resolve({ groups: [{ emoji: LIKE, count: members.length, members }] }) });
    };
};
const hover = (element) => element.dispatchEvent(new window.MouseEvent('mouseover', { bubbles: true }));
const away = () => document.body.dispatchEvent(new window.MouseEvent('mouseover', { bubbles: true }));

test('a tip names the reactors, and asks again once its names are a while old', async () => {
    const tip = document.getElementById('reaction-tip');
    const chip = box.querySelector('.reactionChip');
    serveList([{ id: 7, name: 'みどり', imageUrl: null }, { id: 8, name: 'けんた', imageUrl: null }]);

    hover(chip);
    await wait(300);
    assert.equal(tip.hidden, false);
    assert.equal(tip.textContent, 'みどり, けんた');
    assert.equal(chip.getAttribute('aria-describedby'), 'reaction-tip');
    away();
    assert.equal(tip.hidden, true);

    // Same count, same mark: another member may have swapped in, so old names are not kept for the whole visit.
    const asked = lists.length;
    const realNow = Date.now;
    Date.now = () => realNow() + 31000;
    serveList([{ id: 9, name: 'さくら', imageUrl: null }, { id: 8, name: 'けんた', imageUrl: null }]);
    hover(chip);
    await wait(300);
    Date.now = realNow;
    assert.equal(lists.length, asked + 1);
    assert.equal(tip.textContent, 'さくら, けんた');
    away();
});

test('a chip the viewer cannot press names its reactors only where the box offers the list', async () => {
    const readOnly = (list) => {
        const element = document.createElement('div');
        element.className = 'like';
        element.setAttribute('data-reactions', 'groupMessage-2');
        if (list) {
            element.setAttribute('data-reactions-list', '/groups/1/talk/messages/2/reactions');
        }
        element.innerHTML = `<span class="reactionChips"><span class="reactionChip" data-emoji="${LIKE}" tabindex="0">${LIKE} <span class="reactionCount">1</span></span></span>`;
        document.body.appendChild(element);

        return element.querySelector('.reactionChip');
    };
    const tip = document.getElementById('reaction-tip');
    serveList([{ id: 7, name: 'みどり', imageUrl: null }]);

    const closed = readOnly(false);
    const asked = lists.length;
    hover(closed);
    await wait(300);
    assert.equal(lists.length, asked);
    assert.equal(tip.hidden, true);
    closed.closest('.like').remove();

    const open = readOnly(true);
    hover(open);
    await wait(300);
    assert.equal(lists.length, asked + 1);
    assert.equal(tip.textContent, 'みどり');
    away();

    const touch = (type) => open.dispatchEvent(new window.PointerEvent(type, { bubbles: true, pointerType: 'touch', isPrimary: true, pointerId: 21, clientX: 5, clientY: 5 }));
    touch('pointerdown');
    await wait(550);
    await settle();
    touch('pointerup');
    const dialog = document.querySelector('dialog.reactionsDialog');
    dialog.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 }));
    assert.equal(dialog.open, true);
    assert.equal(dialog.querySelector('li a').textContent, 'みどり');
    dialog.close();
    open.closest('.like').remove();
    // Outlast the quiet after a touch, so the next test's hover is not taken for a finger's.
    await wait(1000);
});

test('a tip waits before reading, and a refused read is asked again next time', async () => {
    const tip = document.getElementById('reaction-tip');
    const chip = box.querySelector('.reactionChip');
    chip.querySelector('.reactionCount').textContent = '5'; // a state no earlier test kept
    let status = 429;
    window.fetch = (url) => {
        lists.push(String(url));

        return Promise.resolve({ ok: status === 200, json: () => Promise.resolve({ groups: [{ emoji: LIKE, count: 1, members: [{ id: 7, name: 'みどり' }] }] }) });
    };
    const asked = lists.length;

    // Passing over a chip reads nothing.
    hover(chip);
    await wait(100);
    away();
    await wait(250);
    assert.equal(lists.length, asked);

    hover(chip);
    await wait(300);
    assert.equal(lists.length, asked + 1);
    assert.equal(tip.hidden, true);
    away();

    status = 200;
    hover(chip);
    await wait(300);
    assert.equal(lists.length, asked + 2);
    assert.equal(tip.textContent, 'みどり');
    away();

    // A new count is a new state.
    chip.querySelector('.reactionCount').textContent = '6';
    hover(chip);
    await wait(300);
    assert.equal(lists.length, asked + 3);
    away();
});

test('a tip opens below a chip at the top of the screen', async () => {
    const tip = document.getElementById('reaction-tip');
    const chip = box.querySelector('.reactionChip');
    chip.querySelector('.reactionCount').textContent = '7';
    serveList([{ id: 7, name: 'みどり', imageUrl: null }]);
    chip.getBoundingClientRect = () => ({ top: 2, bottom: 28, left: 10, right: 50, width: 40, height: 26 });

    hover(chip);
    await wait(300);
    assert.equal(tip.hidden, false);
    assert.equal(tip.style.top, '34px');
    away();
    delete chip.getBoundingClientRect;
});

test('the mouseover from a finger tap opens no tip', async () => {
    const chip = box.querySelector('.reactionChip');
    chip.querySelector('.reactionCount').textContent = '8';
    serveList([{ id: 7, name: 'みどり', imageUrl: null }]);
    const asked = lists.length;

    chip.dispatchEvent(new window.PointerEvent('pointerdown', { bubbles: true, pointerType: 'touch', isPrimary: true }));
    chip.dispatchEvent(new window.PointerEvent('pointerup', { bubbles: true, pointerType: 'touch', isPrimary: true }));
    hover(chip);
    await wait(300);
    assert.equal(lists.length, asked);
    assert.equal(document.getElementById('reaction-tip').hidden, true);
    away();
    await wait(1000);
});

test('an answer that comes after the pointer left shows no tip', async () => {
    const tip = document.getElementById('reaction-tip');
    const chip = box.querySelector('.reactionChip');
    chip.querySelector('.reactionCount').textContent = '9';
    let answer = null;
    window.fetch = () => new Promise((resolve) => {
        answer = () => resolve({ ok: true, json: () => Promise.resolve({ groups: [{ emoji: LIKE, count: 1, members: [{ id: 7, name: 'みどり' }] }] }) });
    });

    hover(chip);
    await wait(300);
    away();
    answer();
    await settle();
    await settle();
    assert.equal(tip.hidden, true);
});

test('the picker closes on a press outside and on Escape, and opens upward where it would be cut off', async () => {
    const details = box.querySelector('details');
    // happy-dom fires no toggle when `open` is set.
    const toggled = async () => details.dispatchEvent(new window.Event('toggle'));

    details.open = true;
    await toggled();
    document.body.dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
    assert.equal(details.open, false);

    details.open = true;
    await toggled();
    const summary = details.querySelector('summary');
    details.querySelector('.reactionPicker button').dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    assert.equal(details.open, false);
    assert.equal(document.activeElement, summary);

    // happy-dom lays nothing out, so the sizes are given here.
    const picker = details.querySelector('.reactionPicker');
    const size = (name, value) => Object.defineProperty(picker, name, { configurable: true, get: () => value });
    size('offsetHeight', 200);
    size('offsetWidth', 184);
    Object.defineProperty(document.documentElement, 'clientWidth', { configurable: true, value: 800 });
    const placed = async (top, left) => {
        details.getBoundingClientRect = () => ({ top, bottom: top + 26, left, right: left + 26 });
        details.open = true;
        await toggled();
        details.open = false;

        return [picker.style.top, picker.style.left, picker.style.maxHeight];
    };
    const height = window.innerHeight;
    assert.deepEqual(await placed(100, 50), ['130px', '50px', '200px']);
    assert.deepEqual(await placed(height - 30, 50), [`${height - 234}px`, '50px', '200px']);
    assert.deepEqual(await placed(100, 790), ['130px', '616px', '200px']);
    // Neither side holds it: the roomier one, scrolled.
    size('offsetHeight', height);
    assert.deepEqual((await placed(height - 100, 50))[2], `${height - 108}px`);
    delete picker.offsetHeight;
    delete picker.offsetWidth;
    delete details.getBoundingClientRect;
    delete document.documentElement.clientWidth;
});

test('a long touch on a chip lists the reactors with links in a dialog, and the touch does not toggle', async () => {
    const chip = box.querySelector('.reactionChip');
    serveList([{ id: 7, name: 'みどり', imageUrl: null }, { id: 12, name: 'しらべ', imageUrl: null, isAi: true }]);
    const touch = (type) => chip.dispatchEvent(new window.PointerEvent(type, { bubbles: true, pointerType: 'touch', isPrimary: true, clientX: 5, clientY: 5 }));

    touch('pointerdown');
    await wait(550);
    await settle();
    touch('pointerup');
    const dialog = document.querySelector('dialog.reactionsDialog');
    // The lift's click lands on the modal's backdrop, not on the chip.
    const click = new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 });
    dialog.dispatchEvent(click);
    await settle();

    assert.ok(dialog);
    assert.equal(dialog.open, true);
    const link = dialog.querySelector('li a');
    assert.equal(link.textContent, 'みどり');
    assert.match(link.getAttribute('href'), /\/member\/7$/);
    const rows = dialog.querySelectorAll('li');
    assert.equal(rows[0].querySelector('.aiMark'), null);
    assert.equal(rows[1].querySelector('.aiMark').textContent, '(AI)');
    assert.equal(rows[1].querySelector('.aiMark').previousSibling.textContent, '\u00a0'); // outside the mark, as x-classic.ai-mark puts it
    assert.equal(click.defaultPrevented, true);
    dialog.close();

    // A short tap is still a press.
    touch('pointerdown');
    await wait(50);
    touch('pointerup');
    const tap = new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 });
    chip.dispatchEvent(tap);
    assert.equal(tap.defaultPrevented, false);
});

test('a press held well past the long press still loses its release click, even while the list is on its way', async () => {
    const chip = box.querySelector('.reactionChip');
    const posts = [];
    window.fetch = (url, init) => {
        if (init?.method === 'POST') {
            posts.push(String(url));
        }

        return hang(url, init);
    };
    const touch = (type, id = 3) => chip.dispatchEvent(new window.PointerEvent(type, { bubbles: true, pointerType: 'touch', isPrimary: true, pointerId: id }));

    touch('pointerdown');
    await wait(1300);
    touch('pointerup');
    const click = new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 });
    chip.dispatchEvent(click);
    assert.equal(click.defaultPrevented, true);
    await settle();
    assert.equal(posts.length, 0);
});

test('when a long press makes no click, the next tap is still a press', async () => {
    const chip = box.querySelector('.reactionChip');
    window.fetch = hang;
    const touch = (type, id) => chip.dispatchEvent(new window.PointerEvent(type, { bubbles: true, pointerType: 'touch', isPrimary: true, pointerId: id }));

    touch('pointerdown', 4);
    await wait(550);
    touch('pointerup', 4);
    // No click from the browser; a separate tap follows at once.
    touch('pointerdown', 5);
    touch('pointerup', 5);
    const tap = new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 });
    chip.dispatchEvent(tap);
    assert.equal(tap.defaultPrevented, false);
});

test('focus put back on the chip after a press opens no tip', async () => {
    await wait(1000); // past the quiet after the touches above
    const chip = box.querySelector('.reactionChip');
    chip.querySelector('.reactionCount').textContent = '1';
    const reads = [];
    window.fetch = (url, init) => {
        if (init?.method !== 'POST') {
            reads.push(String(url));

            return new Promise(() => {});
        }

        return Promise.resolve({ ok: true, json: () => Promise.resolve({ reactions: [{ emoji: LIKE, count: 3, mine: true }] }) });
    };
    document.body.focus();

    assert.equal(press(chip), true);
    await settle();
    await settle();
    assert.equal(document.activeElement, box.querySelector('.reactionChip'));
    await wait(300);
    assert.equal(reads.length, 0);
});

test('only a held, still finger opens the list, and the list leads with the pressed emoji and closes back to the chip', async () => {
    const chip = box.querySelector('.reactionChip');
    let groups = [];
    window.fetch = (url, init) => (init?.method === 'POST'
        ? Promise.reject(new TypeError('offline'))
        : Promise.resolve({ ok: true, json: () => Promise.resolve({ groups }) }));
    const dialog = document.querySelector('dialog.reactionsDialog');
    const pointer = (type, extra = {}) => chip.dispatchEvent(new window.PointerEvent(type, { bubbles: true, pointerType: 'touch', isPrimary: true, pointerId: 9, clientX: 5, clientY: 5, ...extra }));
    groups = [{ emoji: HEART, count: 1, members: [{ id: 3, name: 'ひろし' }] }, { emoji: LIKE, count: 1, members: [{ id: 7, name: 'みどり' }] }];

    // A tap, a drag and a mouse hold are not long presses.
    pointer('pointerdown');
    await wait(50);
    pointer('pointerup');
    await wait(550);
    assert.equal(dialog.open, false);
    pointer('pointerdown');
    pointer('pointermove', { clientX: 30 });
    await wait(550);
    pointer('pointerup');
    assert.equal(dialog.open, false);
    pointer('pointerdown', { pointerType: 'mouse' });
    await wait(550);
    pointer('pointerup', { pointerType: 'mouse' });
    assert.equal(dialog.open, false);

    // Nobody left to list: nothing opens.
    groups = [];
    pointer('pointerdown');
    await wait(550);
    pointer('pointerup');
    await settle();
    assert.equal(dialog.open, false);

    groups = [{ emoji: HEART, count: 1, members: [{ id: 3, name: 'ひろし' }] }, { emoji: LIKE, count: 4, members: [{ id: 7, name: 'みどり' }] }];
    document.activeElement?.blur();
    pointer('pointerdown');
    await wait(550);
    pointer('pointerup');
    await settle();
    assert.equal(dialog.open, true);
    const headings = [...dialog.querySelectorAll('.reactorsHeading')].map((heading) => heading.textContent);
    assert.deepEqual(headings, [`${LIKE} 4`, `${HEART} 1`]);
    assert.equal(dialog.querySelector('.reactorsMore').textContent, '3'); // no script tag here, so the label is the bare `:count`

    dialog.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 })); // the release's own, swallowed
    // A press on the padding is inside the box; one beyond it is the backdrop.
    dialog.getBoundingClientRect = () => ({ left: 100, right: 300, top: 100, bottom: 400 });
    dialog.dispatchEvent(new window.MouseEvent('click', { bubbles: true, clientX: 104, clientY: 200 }));
    assert.equal(dialog.open, true);
    dialog.dispatchEvent(new window.MouseEvent('click', { bubbles: true, clientX: 20, clientY: 200 }));
    assert.equal(dialog.open, false);
    delete dialog.getBoundingClientRect;
    assert.equal(document.activeElement, chip);
});

test('a keyboard click right after a long press is still a press, and a second finger does not end the held one', async () => {
    const chip = box.querySelector('.reactionChip');
    window.fetch = hang;
    const touch = (type, id, primary = true) => chip.dispatchEvent(new window.PointerEvent(type, { bubbles: true, pointerType: 'touch', isPrimary: primary, pointerId: id }));

    touch('pointerdown', 20);
    await wait(550);
    touch('pointerdown', 21, false);
    touch('pointerup', 21, false);
    touch('pointerup', 20);
    const release = new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 });
    chip.dispatchEvent(release);
    assert.equal(release.defaultPrevented, true);

    touch('pointerdown', 22);
    await wait(550);
    touch('pointerup', 22);
    const key = new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 0 });
    chip.dispatchEvent(key);
    assert.equal(key.defaultPrevented, false);
});

test('a long press holds back only its own release click, and the native menu while it lasts', async () => {
    await wait(1000);
    const chip = box.querySelector('.reactionChip');
    const reads = [];
    window.fetch = (url, init) => {
        if (init?.method !== 'POST') {
            reads.push(String(url));
        }

        return hang(url, init);
    };
    const touch = (type, id) => chip.dispatchEvent(new window.PointerEvent(type, { bubbles: true, pointerType: 'touch', isPrimary: true, pointerId: id }));
    const click = () => {
        const event = new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 });
        chip.dispatchEvent(event);

        return event.defaultPrevented;
    };

    touch('pointerdown', 40);
    await wait(550);
    const menu = new window.MouseEvent('contextmenu', { bubbles: true, cancelable: true });
    chip.dispatchEvent(menu);
    assert.equal(menu.defaultPrevented, true);
    // A finger held past a second: lifting it is a touch too, so its mouseover opens no tip.
    await wait(600);
    touch('pointerup', 40);
    const before = reads.length;
    hover(chip);
    await wait(300);
    assert.equal(reads.length, before);
    away();
    // The browser made no click for that release: a click long after it is someone else's.
    await wait(450);
    assert.equal(click(), false);

    // A press a scroll took over makes no click; nothing of it outlives the cancel.
    touch('pointerdown', 41);
    await wait(550);
    touch('pointercancel', 41);
    const rightClick = new window.MouseEvent('contextmenu', { bubbles: true, cancelable: true });
    chip.dispatchEvent(rightClick);
    assert.equal(rightClick.defaultPrevented, false);
    // A browser that gives the next finger the same id: its tap is still a press.
    touch('pointerdown', 41);
    touch('pointerup', 41);
    assert.equal(click(), false);
});

test('a second finger lifted while a long press is held keeps its own click', async () => {
    const chip = box.querySelector('.reactionChip');
    window.fetch = hang;
    const touch = (type, id, primary) => chip.dispatchEvent(new window.PointerEvent(type, { bubbles: true, pointerType: 'touch', isPrimary: primary, pointerId: id }));

    touch('pointerdown', 50, true);
    await wait(550);
    touch('pointerdown', 51, false);
    touch('pointerup', 51, false);
    const other = new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 });
    chip.dispatchEvent(other);
    assert.equal(other.defaultPrevented, false);
    touch('pointerup', 50, true);
});

test('a word is drawn by its face, asks for its effect once it is given, and is no button once the site stopped offering it', async () => {
    document.body.innerHTML = `
        <div class="like" data-reactions="diary-2" data-reactions-list="/diary/2/reactions">
            <form method="POST" action="/diary/2/reactions" data-reactions-store="/diary/2/reactions" data-reactions-delete="/diary/2/reactions/delete">
                <span class="reactionChips"></span>
                <details class="reactionAdd"><summary></summary><span class="reactionPicker"><button name="emoji" value="site:9" aria-pressed="false" data-reaction-effect="rise">x</button></span></details>
            </form>
        </div>`;
    const other = document.querySelector('[data-reactions]');
    const asked = [];
    document.addEventListener('reaction-effect:play', (event) => asked.push([event.target.value, event.detail.effect]));
    const answer = window.fetch;
    const posted = [];
    window.fetch = (url) => posted.push(url) && Promise.resolve({
        ok: true,
        json: () => Promise.resolve({ reactions: [
            { emoji: 'site:9', count: 1, mine: true, face: { name: '<b>', color: '#f97316', textColor: '#000000', imageUrl: null } },
            { emoji: 'site:4', count: 2, mine: false, face: { name: 'Onigiri', color: null, imageUrl: '/a.png' } },
        ] }),
    });

    press(other.querySelector('.reactionPicker button'));
    await settle();
    await settle();
    window.fetch = answer;

    assert.deepEqual(posted, ['/diary/2/reactions'], 'an option without a formaction goes where the form does');
    const [given, retired] = other.querySelectorAll('.reactionChip');
    assert.equal(given.querySelector('.reactionWord').textContent, '<b>');
    assert.equal(given.querySelector('.reactionWord').style.color, '#000000');
    assert.deepEqual(asked, [['site:9', 'rise']]);
    assert.equal(retired.tagName, 'SPAN');
    assert.equal(retired.querySelector('img').alt, 'Onigiri');
});
