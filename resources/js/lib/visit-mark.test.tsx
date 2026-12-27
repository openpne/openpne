import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { installVisitMark, showOnItsWay } from '@/lib/visit-mark';

type Handler = (event: never) => void;

let uninstall: () => void;
let heard: Record<string, Handler>;

const router = {
    on: (type: string, callback: Handler) => {
        heard[type] = callback;

        return () => {};
    },
};
const visit = (id: string, more: object = {}) => ({ id, url: new URL(`https://sns.example/${id}`), method: 'get', async: false, prefetch: false, ...more });
const before = (detail: object) => document.dispatchEvent(new CustomEvent('inertia:before', { cancelable: true, detail: { visit: detail } }));
const end = (detail: object) => heard.finish!({ detail: { visit: detail } } as never);
const link = (id: string) => document.getElementById(id)!;
const marked = () => [...document.querySelectorAll('[data-visiting]')].map((element) => element.id);
const bar = () => document.getElementById('visit-bar');

beforeEach(() => {
    vi.useFakeTimers();
    heard = {};
    document.body.innerHTML = '<ul><li id="row"><span id="words">x</span><a id="a" href="#a"><span id="in-a">a</span></a></li></ul><a id="b" href="#b">b</a>';
    uninstall = installVisitMark(router as never);
});
afterEach(() => {
    uninstall();
    vi.useRealTimers();
});

const press = (id: string) => {
    const event = new MouseEvent('click', { bubbles: true, cancelable: true });
    link(id).dispatchEvent(event);

    return event;
};
const settle = () => vi.advanceTimersByTime(50);

test('marks what was pressed until the page is there', () => {
    press('in-a');
    before(visit('1'));
    expect(marked()).toEqual(['a']);
    expect(bar()).not.toBeNull();
    end(visit('1'));
    expect(marked()).toEqual([]);
    expect(bar()).toBeNull();
});

test('a row that passes its press on to its link is marked itself', () => {
    link('words').addEventListener('click', () => link('a').click());
    press('words');
    before(visit('1'));
    expect(marked()).toEqual(['row']);
});

test('the end of a visit that was cut off leaves the mark of the one after it', () => {
    press('a');
    before(visit('1'));
    settle();
    press('b');
    before(visit('2'));
    end(visit('1'));
    expect(marked()).toEqual(['b']);
});

test('shows nothing for a visit in the background, a fetch ahead or one that was held back', () => {
    press('a');
    before(visit('1', { async: true }));
    before(visit('2', { prefetch: true }));
    const held = new CustomEvent('inertia:before', { cancelable: true, detail: { visit: visit('3') } });
    held.preventDefault();
    document.dispatchEvent(held);
    expect(marked()).toEqual([]);
    expect(bar()).toBeNull();
});

test('a visit nobody pressed for has the bar alone', () => {
    press('a');
    vi.advanceTimersByTime(2_000);
    before(visit('1'));
    expect(marked()).toEqual([]);
    expect(bar()).not.toBeNull();
});

test('a link pressed twice asks once, and again after five seconds', () => {
    press('a');
    before(visit('1'));
    settle();
    expect(press('a').defaultPrevented).toBe(true);
    vi.advanceTimersByTime(5_000);
    expect(press('a').defaultPrevented).toBe(false);
});

test('a refusal or a lost line takes the mark away', () => {
    for (const event of ['httpException', 'networkError']) {
        press('a');
        before(visit('1'));
        settle();
        heard[event]!({} as never);
        expect(marked()).toEqual([]);
        settle();
    }
});

test('a write by fetch shows the bar until it says it is done, and not longer than a visit made since', () => {
    const arrived = showOnItsWay();
    expect(bar()).not.toBeNull();
    arrived();
    expect(bar()).toBeNull();
    const late = showOnItsWay();
    before(visit('1'));
    late();
    expect(bar()).not.toBeNull();
});
