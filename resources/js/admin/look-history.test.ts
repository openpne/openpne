import assert from 'node:assert/strict';
import { test } from 'node:test';
import { changesOf, type Draft, fromSaved, type History, type Saved, step, withLogos, withLook } from './look-history.ts';

const stored = (part: Partial<Saved> = {}): Saved => ({
    color: '',
    logos: { square: null, squareDark: null, wide: null, wideDark: null, icon: null },
    makeIcon: true,
    home: 'issue',
    notice: { text: '', format: 'markdown' },
    blocks: { issue: [{ id: 'talk', shown: true }], whats_new: [{ id: 'timeline', shown: true }] },
    loginMessage: { text: '', format: 'markdown' },
    menu: { entries: [{ id: 'diary', shown: true }], bar: ['diary'] },
    look: '',
    ...part,
});
const opened = (saved: Saved = stored()): History => ({ saved: fromSaved(saved), past: [], draft: fromSaved(saved), future: [], last: null });
const change = (history: History, draft: Partial<Draft>) => step(history, { type: 'change', draft, what: null });
const changes = (history: History) => changesOf(history.draft, history.saved);
const theirs = stored({ notice: { text: 'Theirs', format: 'html' }, logos: { ...stored().logos, wide: '/theirs' }, blocks: { ...stored().blocks, issue: [{ id: 'talk', shown: false }] } });

test('what another administrator saved meanwhile is no change made here', () => {
    const mine = change(opened(), { color: '#112233' });
    const fresh = step(mine, { type: 'fresh', saved: fromSaved(theirs) });

    assert.deepEqual(changes(fresh), { color: '#112233' });
    assert.deepEqual(fresh.draft.notice, { text: 'Theirs', format: 'html' });
    // Undo goes back over the change made here, not over theirs.
    assert.deepEqual(changes(step(fresh, { type: 'undo' })), {});
    assert.deepEqual(changes(step(step(fresh, { type: 'undo' }), { type: 'redo' })), { color: '#112233' });
});

test('the notice goes with its format, and is not read in the one another administrator chose meanwhile', () => {
    const mine = change(opened(), { notice: { text: '**Mine**', format: 'markdown' } });
    const fresh = step(mine, { type: 'fresh', saved: fromSaved(theirs) });

    assert.deepEqual(changes(fresh), { notice: '**Mine**', noticeFormat: 'markdown' });
});

test('a picture chosen during a save stays, and the others are taken as the save found them', () => {
    const sent = change(opened(), { color: '#112233' });
    const file = new File([''], 'icon.png');
    const during = change(sent, { logos: { ...sent.draft.logos, icon: { url: 'blob:icon', file } } });
    const saved = { ...theirs, color: '#112233' };

    for (const history of [during, step(during, { type: 'fresh', saved: fromSaved(saved) })]) {
        const after = step(history, { type: 'saved', sent: sent.draft, saved: fromSaved(saved) });
        assert.deepEqual(changes(after), { logos: { icon: file } });
        assert.deepEqual(after.draft.logos.wide, { url: '/theirs' });
    }
});

test('a picture that was saved is replaced by the stored one', () => {
    const sent = change(opened(), { logos: { ...opened().draft.logos, icon: { url: 'blob:icon', file: new File([''], 'icon.png') } } });
    const after = step(sent, { type: 'saved', sent: sent.draft, saved: fromSaved(stored({ logos: { ...stored().logos, icon: '/icon' } })) });

    assert.deepEqual(changes(after), {});
    assert.deepEqual(after.draft.logos.icon, { url: '/icon' });
});

test('line ends the browser changes are no change', () => {
    const history = change(opened(stored({ notice: { text: 'a\r\nb', format: 'markdown' } })), { notice: { text: 'a\nb', format: 'markdown' } });

    assert.deepEqual(changes(history), {});
});

test('a picture made ready meanwhile goes on the draft as it is by then, and a dark logo leaves with its counterpart', () => {
    const logo = { url: 'blob:a' };
    const both = change(opened(), { logos: { ...fromSaved(stored()).logos, wide: logo, wideDark: logo } });
    const later = step(both, { type: 'change', draft: (now) => ({ logos: withLogos(now.logos, { icon: logo }) }), what: null });
    assert.deepEqual([later.draft.logos.wide, later.draft.logos.wideDark, later.draft.logos.icon], [logo, logo, logo]);

    const without = withLogos(later.draft.logos, { wide: null });
    assert.equal(without.wideDark, null);
    assert.equal(withLogos(without, { wideDark: logo }).wideDark, null);
});

test('a look brings its site color and takes it away again', () => {
    const [a, b] = ['{"siteColor":"#D94A5F"}', '{"siteColor":"#1f6f8b"}'];
    const put = (history: History, look: string) => change(history, withLook(history.draft, history.saved, look));
    const before = opened(stored({ color: '#16a34a' }));
    const pasted = put(before, `Here it is: ${a}`);

    assert.equal(pasted.draft.color, '#d94a5f');
    assert.deepEqual(changes(put(pasted, '')), {});
    // Also when the text cannot be read for a moment, and when the same look is pasted again after an undo.
    assert.deepEqual(changes(put(put(pasted, '{"siteCol'), '')), {});
    assert.equal(put(step(pasted, { type: 'undo' }), a).draft.color, '#d94a5f');

    const byHand = change(pasted, { color: '#000000' });
    assert.equal(put(put(byHand, '{"siteCol'), `${a} `).draft.color, '#000000');
    assert.equal(put(byHand, '').draft.color, '#000000');
    assert.equal(put(byHand, b).draft.color, '#1f6f8b');

    // What the site had before a saved look is not known any more: the standard color.
    const kept = opened(stored({ color: '#d94a5f', look: a }));
    assert.deepEqual(changes(put(kept, '')), { color: '', look: '' });
    assert.deepEqual(changes(put(kept, `${a} `)), { look: `${a} ` });
});
