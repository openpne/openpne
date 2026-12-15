import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';

const source = readFileSync(resolve(__dirname, '../../public/js/classic-timeline-more.js'), 'utf8');

type Call = { url: string; method: string; body?: string };

let calls: Call[];
let rows: () => Promise<Response>;
let read: () => Promise<Response>;
let visibility: DocumentVisibilityState;
let listTop: number;
let listeners: Array<() => void>;

function row(id: number): string {
    return `<div class="timeline-post" data-timeline-id="${id}">message ${id}</div>`;
}

function answer(...ids: number[]): Promise<Response> {
    const next = `${window.location.origin}/groups/1/talk/rows?after=${ids[0]}`;

    return Promise.resolve(new Response(ids.map(row).join(''), { headers: { 'Content-Type': 'text/html', Link: `<${next}>; rel="next"` } }));
}

function mount(): HTMLElement {
    document.body.innerHTML = `
        <div class="timeline" data-timeline-container data-timeline-poll="/groups/1/talk/rows?after=1" data-timeline-poll-arrived="New messages arrived." data-timeline-poll-read="/groups/1/talk/read">
            <div id="timeline-list">${row(1)}</div>
        </div>`;
    const list = document.getElementById('timeline-list')!;
    list.getBoundingClientRect = () => ({ top: listTop }) as DOMRect;
    new Function(source)();

    return list;
}

function setVisibility(state: DocumentVisibilityState): void {
    visibility = state;
    document.dispatchEvent(new Event('visibilitychange'));
}

async function settle(): Promise<void> {
    for (let i = 0; i < 10; i += 1) {
        await Promise.resolve();
    }
    await vi.advanceTimersByTimeAsync(0);
}

const reads = (): string[] => calls.filter((call) => call.method === 'POST').map((call) => call.body!);
const polls = (): string[] => calls.filter((call) => call.method === 'GET').map((call) => call.url);

beforeEach(() => {
    vi.useFakeTimers();
    // Each mount listens on the shared window and document; removed after, so one test's poll cannot answer another's events.
    listeners = [];
    for (const target of [window, document] as EventTarget[]) {
        const add = target.addEventListener.bind(target);
        vi.spyOn(target, 'addEventListener').mockImplementation((type, listener, options) => {
            add(type, listener, options);
            listeners.push(() => target.removeEventListener(type, listener, options));
        });
    }
    calls = [];
    visibility = 'visible';
    listTop = 0;
    rows = () => answer(2);
    read = () => Promise.resolve(new Response(null, { status: 204 }));
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => visibility });
    vi.stubGlobal(
        'fetch',
        vi.fn((url: string, init?: RequestInit) => {
            const method = init?.method ?? 'GET';
            calls.push({ url: String(url), method, body: init?.body as string | undefined });

            return method === 'POST' ? read() : rows();
        }),
    );
});

afterEach(() => {
    listeners.forEach((remove) => remove());
    vi.restoreAllMocks();
    vi.useRealTimers();
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

test('an answer that arrives in a hidden tab is dropped with its cursor and asked for again on coming back', async () => {
    const list = mount();
    let release!: () => void;
    rows = () => new Promise<void>((resolve) => (release = resolve)).then(() => answer(2));

    setVisibility('visible');
    setVisibility('hidden');
    release();
    await settle();

    expect(list.querySelector('[data-timeline-id="2"]')).toBeNull();
    expect(reads()).toEqual([]);

    rows = () => answer(2);
    setVisibility('visible');
    await settle();

    expect(polls()).toEqual(['/groups/1/talk/rows?after=1', '/groups/1/talk/rows?after=1']);
    expect(list.firstElementChild!.getAttribute('data-timeline-id')).toBe('2');
    expect(reads()).toEqual([JSON.stringify({ messageId: 2 })]);
});

test('a message put above a reader who scrolled down is read once they come back up to it', async () => {
    const list = mount();
    listTop = -500;

    setVisibility('visible');
    await settle();

    expect(list.firstElementChild!.getAttribute('data-timeline-id')).toBe('2');
    expect(reads()).toEqual([]);

    listTop = 0;
    window.dispatchEvent(new Event('scroll'));
    await settle();
    window.dispatchEvent(new Event('scroll'));
    await settle();

    expect(reads()).toEqual([JSON.stringify({ messageId: 2 })]);
});

const said = (id: number): string => JSON.stringify({ messageId: id });

test('a read lost on the way is sent again after a pause, with no scroll or new message to prompt it', async () => {
    mount();
    read = () => Promise.reject(new TypeError('offline'));

    setVisibility('visible');
    await settle();
    read = () => Promise.resolve(new Response(null, { status: 204 }));
    window.dispatchEvent(new Event('scroll'));
    await settle();

    expect(reads()).toEqual([said(2)]);

    await vi.advanceTimersByTimeAsync(5000);
    await settle();

    expect(reads()).toEqual([said(2), said(2)]);
});

test.each([
    [503, 2],
    [408, 2],
    [429, 2],
    [403, 1],
    [404, 1],
    [419, 1],
])('a read answered %i is sent %i time(s)', async (status, times) => {
    mount();
    read = () => Promise.resolve(new Response(null, { status }));

    setVisibility('visible');
    await settle();
    read = () => Promise.resolve(new Response(null, { status: 204 }));
    await vi.advanceTimersByTimeAsync(5000);
    await settle();

    expect(reads()).toEqual(Array(times).fill(said(2)));
});

test('a message put at the top while a read is on its way is read after it, and is not settled by its answer', async () => {
    mount();
    let release!: () => void;
    read = () => new Promise<void>((resolve) => (release = resolve)).then(() => new Response(null, { status: 204 }));

    setVisibility('visible');
    await settle();
    rows = () => answer(3);
    await vi.advanceTimersByTimeAsync(60000);
    await settle();

    expect(reads()).toEqual([said(2)]);

    read = () => Promise.resolve(new Response(null, { status: 204 }));
    release();
    await settle();

    expect(reads()).toEqual([said(2), said(3)]);
});

test('a read that keeps failing is given up after three more tries', async () => {
    mount();
    read = () => Promise.resolve(new Response(null, { status: 503 }));

    setVisibility('visible');
    await settle();
    for (let i = 0; i < 6; i += 1) {
        await vi.advanceTimersByTimeAsync(5000);
        await settle();
    }

    expect(reads()).toEqual(Array(4).fill(said(2)));
});

test('a refused poll stops a read waiting to be tried again, and one on its way starts nothing after', async () => {
    mount();
    read = () => Promise.resolve(new Response(null, { status: 503 }));

    setVisibility('visible');
    await settle();
    rows = () => Promise.resolve(new Response('', { status: 401 }));
    setVisibility('visible');
    await settle();
    await vi.advanceTimersByTimeAsync(1000);

    expect(vi.getTimerCount()).toBe(0);

    await vi.advanceTimersByTimeAsync(20000);
    await settle();

    expect(reads()).toEqual([said(2)]);
});

test('a read on its way when the poll is refused is not tried again', async () => {
    mount();
    let release!: () => void;
    read = () => new Promise<void>((resolve) => (release = resolve)).then(() => new Response(null, { status: 503 }));

    setVisibility('visible');
    await settle();
    rows = () => Promise.resolve(new Response('', { status: 401 }));
    setVisibility('visible');
    await settle();
    release();
    await settle();
    await vi.advanceTimersByTimeAsync(1000);

    expect(vi.getTimerCount()).toBe(0);

    await vi.advanceTimersByTimeAsync(20000);
    await settle();

    expect(reads()).toEqual([said(2)]);
});

test('a row arriving after a read was given up gets tries of its own', async () => {
    mount();
    read = () => Promise.resolve(new Response(null, { status: 503 }));

    setVisibility('visible');
    await settle();
    await vi.advanceTimersByTimeAsync(15000);
    await settle();
    rows = () => answer(3);
    await vi.advanceTimersByTimeAsync(45000);
    await settle();
    read = () => Promise.resolve(new Response(null, { status: 204 }));
    await vi.advanceTimersByTimeAsync(5000);
    await settle();

    expect(reads()).toEqual([...Array(4).fill(said(2)), said(3), said(3)]);
});
