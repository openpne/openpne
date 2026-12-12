import assert from 'node:assert/strict';
import test from 'node:test';
import { IDLE, landedReducer, pressReducer, type Landed, type LandedEvent, type PressState } from './use-long-press.ts';

const down = (over: Partial<{ pointerType: string; x: number; y: number; primary: boolean }> = {}) =>
    pressReducer(IDLE, { type: 'down', pointerType: 'touch', x: 100, y: 100, primary: true, ...over }).state;

const pending: PressState = down();

test('a finger going down starts a press from where it landed', () => {
    assert.deepEqual(pending, { phase: 'pending', x: 100, y: 100 });
});

test('a cursor never presses, whatever the machine says about its pointer', () => {
    assert.equal(down({ pointerType: 'mouse' }).phase, 'idle');
});

test('a second finger is a pinch, not a press', () => {
    assert.equal(down({ primary: false }).phase, 'idle');
});

test('lifting the finger is a tap: it ends the press without firing', () => {
    const result = pressReducer(pending, { type: 'up' });

    assert.equal(result.state.phase, 'idle');
    assert.equal(result.fire, false);
});

test('the browser taking the gesture over — a scroll — ends the press', () => {
    assert.equal(pressReducer(pending, { type: 'cancel' }).state.phase, 'idle');
});

test('the press survives a shaky finger and gives up past the slop', () => {
    assert.equal(pressReducer(pending, { type: 'move', x: 106, y: 107 }).state.phase, 'pending');
    assert.equal(pressReducer(pending, { type: 'move', x: 100, y: 110 }).state.phase, 'idle');
    assert.equal(pressReducer(pending, { type: 'move', x: 89, y: 100 }).state.phase, 'idle');
});

test('travel is measured from where the finger landed, not from the origin', () => {
    const far = pressReducer(IDLE, { type: 'down', pointerType: 'touch', x: 400, y: 400, primary: true }).state;

    assert.equal(pressReducer(far, { type: 'move', x: 404, y: 402 }).state.phase, 'pending');
});

test('the timer is what makes the press mean something, and only once', () => {
    const fired = pressReducer(pending, { type: 'timer' });

    assert.equal(fired.fire, true);
    assert.equal(fired.state.phase, 'fired');
    assert.equal(pressReducer(fired.state, { type: 'timer' }).fire, false);
});

test('a timer that outlived the press it was armed for fires nothing', () => {
    assert.equal(pressReducer(IDLE, { type: 'timer' }).fire, false);
});

test('a press that landed stays landed until the finger leaves', () => {
    const fired = pressReducer(pending, { type: 'timer' }).state;

    // The sheet is open; a finger drifting over it is not a scroll to give the gesture back for.
    assert.equal(pressReducer(fired, { type: 'move', x: 200, y: 300 }).state.phase, 'fired');
    assert.equal(pressReducer(fired, { type: 'up' }).state.phase, 'idle');
});

const run = (...events: LandedEvent[]) => events.reduce<{ landed: Landed; swallow: boolean }>((acc, event) => landedReducer(acc.landed, event), { landed: null, swallow: false });

test('the release of a press held well past the window still loses its click', () => {
    // Fired at 500, lifted at 3000: the click comes from the lift, not from the firing.
    assert.equal(run({ type: 'fire', pointerId: 2 }, { type: 'up', pointerId: 2, at: 3000 }, { type: 'click', detail: 1, at: 3020 }).swallow, true);
});

test('a click while the landed finger is still down, or long after it lifted, passes', () => {
    assert.equal(run({ type: 'fire', pointerId: 2 }, { type: 'click', detail: 1, at: 300 }).swallow, false);
    assert.equal(run({ type: 'fire', pointerId: 2 }, { type: 'up', pointerId: 2, at: 1000 }, { type: 'click', detail: 1, at: 1700 }).swallow, false);
});

test('only one click is swallowed, and a new press after the lift starts clean', () => {
    const lifted = run({ type: 'fire', pointerId: 2 }, { type: 'up', pointerId: 2, at: 1000 });
    const first = landedReducer(lifted.landed, { type: 'click', detail: 1, at: 1010 });

    assert.equal(first.swallow, true);
    assert.equal(landedReducer(first.landed, { type: 'click', detail: 1, at: 1020 }).swallow, false);
    assert.equal(run({ type: 'fire', pointerId: 2 }, { type: 'up', pointerId: 2, at: 1000 }, { type: 'down' }, { type: 'click', detail: 1, at: 1010 }).swallow, false);
});

test("a second finger neither ends the held press nor lends it its lift", () => {
    const held = run({ type: 'fire', pointerId: 2 }, { type: 'down' }, { type: 'up', pointerId: 3, at: 800 });

    assert.deepEqual(held.landed, { pointerId: 2, releasedAt: 0 });
    assert.equal(landedReducer(landedReducer(held.landed, { type: 'up', pointerId: 2, at: 2000 }).landed, { type: 'click', detail: 1, at: 2010 }).swallow, true);
});

test("a keyboard's click is never the release, and leaves the release's swallow in place", () => {
    const lifted = run({ type: 'fire', pointerId: 2 }, { type: 'up', pointerId: 2, at: 1000 });
    const keyboard = landedReducer(lifted.landed, { type: 'click', detail: 0, at: 1005 });

    assert.equal(keyboard.swallow, false);
    assert.equal(landedReducer(keyboard.landed, { type: 'click', detail: 1, at: 1010 }).swallow, true);
});

test('a press a scroll took over leaves nothing for a tap that reuses its id', () => {
    assert.equal(run({ type: 'fire', pointerId: 0 }, { type: 'cancel', pointerId: 0, at: 900 }, { type: 'down' }, { type: 'up', pointerId: 0, at: 2000 }, { type: 'click', detail: 1, at: 2010 }).swallow, false);
});

test("another finger's cancel leaves the held press landed", () => {
    assert.deepEqual(run({ type: 'fire', pointerId: 2 }, { type: 'cancel', pointerId: 3, at: 800 }).landed, { pointerId: 2, releasedAt: 0 });
});
