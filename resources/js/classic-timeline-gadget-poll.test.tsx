import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';

const more = readFileSync(resolve(__dirname, '../../public/js/classic-timeline-more.js'), 'utf8');
const dialogs = readFileSync(resolve(__dirname, '../../public/js/classic-timeline-dialogs.js'), 'utf8');

let answers: Record<string, () => Promise<Response>>;
let listeners: Array<() => void>;

function row(id: number): string {
    return `<div class="timeline-post" data-timeline-id="${id}" data-timeline-cursor="c${id}"><form data-timeline-delete method="post" action="/timeline/${id}/delete"><button type="submit">Delete</button></form></div>`;
}

function page(path: string, ids: number[]): Promise<Response> {
    const next = `${window.location.origin}${path}?after=${ids[0] ?? 0}`;

    return Promise.resolve(new Response(ids.map(row).join(''), { headers: { 'Content-Type': 'text/html', Link: `<${next}>; rel="next"` } }));
}

/** A gadget as the Blade draws it: the load-more box is there, hidden and without a URL, when no older page is known. */
function gadget(path: string, ids: number[], keep = 3, before: string | null = null): string {
    const keeps = keep ? ` data-timeline-poll-keep="${keep}" data-timeline-poll-older="${path}?per_page=${keep}"` : '';
    const next = before === null ? '' : `${path}?before=${before}`;

    return `<div class="parts"><div class="timeline" data-timeline-container data-timeline-poll="${path}?after=${ids[0] ?? 0}" data-timeline-poll-arrived="New posts arrived."${keeps}>
        <div id="timeline-list">${ids.map(row).join('')}</div>
        <div data-timeline-loadmore-box hidden><button data-timeline-loadmore data-next-url="${next}"></button><div role="status"></div></div>
    </div>${ids.length === 0 ? '<p data-timeline-empty>No posts.</p>' : ''}</div>`;
}

function shown(container: Element): string[] {
    return Array.from(container.querySelectorAll('#timeline-list > [data-timeline-id]')).map((node) => node.getAttribute('data-timeline-id')!);
}

function loadMore(container: Element): HTMLElement {
    return container.querySelector<HTMLElement>('[data-timeline-loadmore]')!;
}

function poll(): Promise<void> {
    document.dispatchEvent(new Event('visibilitychange'));

    return settle();
}

function held(): [Promise<void>, () => void] {
    let release!: () => void;

    return [new Promise<void>((done) => (release = done)), () => release()];
}

function last(ids: number[]): Promise<Response> {
    return Promise.resolve(new Response(ids.map(row).join(''), { headers: { 'Content-Type': 'text/html' } }));
}

async function settle(): Promise<void> {
    for (let i = 0; i < 10; i += 1) {
        await Promise.resolve();
    }
    await vi.advanceTimersByTimeAsync(0);
}

function run(html: string, ...sources: string[]): [HTMLElement, HTMLElement] {
    document.body.innerHTML = html;
    sources.forEach((source) => new Function(source)());

    const boxes = document.querySelectorAll<HTMLElement>('[data-timeline-container]');

    return [boxes[0]!, boxes[1]!];
}

beforeEach(() => {
    vi.useFakeTimers();
    listeners = [];
    for (const target of [window, document] as EventTarget[]) {
        const add = target.addEventListener.bind(target);
        vi.spyOn(target, 'addEventListener').mockImplementation((type, listener, options) => {
            add(type, listener, options);
            listeners.push(() => target.removeEventListener(type, listener, options));
        });
    }
    answers = {};
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'visible' });
    vi.stubGlobal(
        'fetch',
        vi.fn((url: string, init?: RequestInit) => {
            if (init?.method === 'POST') {
                return Promise.resolve(new Response(JSON.stringify({ ok: true }), { headers: { 'Content-Type': 'application/json' } }));
            }

            return answers[new URL(String(url), window.location.origin).pathname]!();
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

test('a gadget keeps its own count, and もっと読む goes on from the last row left', async () => {
    const [box] = run(gadget('/timeline/member/2/rows', [3, 2, 1], 3, 'c1'), more);
    answers['/timeline/member/2/rows'] = () => page('/timeline/member/2/rows', [5, 4]);

    await poll();

    expect(shown(box)).toEqual(['5', '4', '3']);
    expect(loadMore(box).getAttribute('data-next-url')).toBe(`${window.location.origin}/timeline/member/2/rows?per_page=3&before=c3`);

    answers['/timeline/member/2/rows'] = () => page('/timeline/member/2/rows', [6]);
    await poll();

    expect(shown(box)).toEqual(['6', '5', '4']);
    expect(loadMore(box).getAttribute('data-next-url')).toContain('before=c4');
});

test('a timeline screen keeps every row a poll brings', async () => {
    const [box] = run(gadget('/timeline/rows', [3, 2, 1], 0, 'c1'), more);
    answers['/timeline/rows'] = () => page('/timeline/rows', [5, 4]);

    await poll();

    expect(shown(box)).toEqual(['5', '4', '3', '2', '1']);
    expect(loadMore(box).getAttribute('data-next-url')).toBe('/timeline/rows?before=c1');
});

test('the row being read and those above it stay', async () => {
    const [box] = run(gadget('/timeline/member/2/rows', [3, 2, 1], 3, 'c1'), more);
    const list = box.querySelector('#timeline-list')!;
    list.getBoundingClientRect = () => ({ top: -100, bottom: 100 }) as DOMRect;
    const bottoms: Record<string, number> = { '3': -50, '2': 10, '1': 60 };
    list.querySelectorAll<HTMLElement>('[data-timeline-id]').forEach((node) => {
        node.getBoundingClientRect = () => ({ top: bottoms[node.getAttribute('data-timeline-id')!]! - 40, bottom: bottoms[node.getAttribute('data-timeline-id')!] }) as DOMRect;
    });
    answers['/timeline/member/2/rows'] = () => page('/timeline/member/2/rows', [5, 4]);

    await poll();

    expect(shown(box)).toEqual(['5', '4', '3', '2']);
    expect(loadMore(box).getAttribute('data-next-url')).toContain('before=c2');
});

test('a reader scrolled past the list stays where they were', async () => {
    const [box] = run(gadget('/timeline/rows', [3, 2, 1], 0, 'c1'), more);
    const list = box.querySelector('#timeline-list')!;
    list.getBoundingClientRect = () => ({ top: -500, bottom: -400 + 100 * list.children.length }) as DOMRect;
    const scroll = vi.fn();
    vi.stubGlobal('scrollBy', scroll);
    answers['/timeline/rows'] = () => page('/timeline/rows', [5, 4]);

    await poll();

    expect(scroll).toHaveBeenCalledWith(0, 200);
});

test('an empty gadget fills up to its count, drops its empty line, and offers the rest', async () => {
    const [box] = run(gadget('/timeline/member/2/rows', [], 2), more);
    expect(box.querySelector('[data-timeline-loadmore-box]')!.hasAttribute('hidden')).toBe(true);
    answers['/timeline/member/2/rows'] = () => page('/timeline/member/2/rows', [3, 2, 1]);

    await poll();

    expect(shown(box)).toEqual(['3', '2']);
    expect(document.querySelector('[data-timeline-empty]')).toBeNull();
    expect(box.querySelector('[data-timeline-loadmore-box]')!.hasAttribute('hidden')).toBe(false);

    answers['/timeline/member/2/rows'] = () => last([1]);
    loadMore(box).click();
    await settle();

    expect(shown(box)).toEqual(['3', '2', '1']);
    expect(vi.mocked(fetch).mock.calls.map(([url]) => String(url))).toContain(`${window.location.origin}/timeline/member/2/rows?per_page=2&before=c2`);
});

test('a gadget the reader loaded more into only adds, even when a poll lands while the page is on its way', async () => {
    const [box] = run(gadget('/timeline/rows', [3, 2], 2, 'c2'), more);
    const [wait, release] = held();
    answers['/timeline/rows'] = () => wait.then(() => last([1]));
    loadMore(box).click();
    await settle();

    answers['/timeline/rows'] = () => page('/timeline/rows', [4]);
    await poll();
    expect(shown(box)).toEqual(['4', '3', '2']);

    answers['/timeline/rows'] = () => last([1]);
    release();
    await settle();

    expect(shown(box)).toEqual(['4', '3', '2', '1']);
    expect(box.querySelector('[data-timeline-loadmore-box]')).toBeNull();
});

test('a post deleted on the page is not brought back by another gadget answering late, and its poll moves on', async () => {
    const [first, second] = run(gadget('/timeline/rows', [1]) + gadget('/timeline/member/2/rows', [1]), more, dialogs);
    const [wait, release] = held();
    answers['/timeline/rows'] = () => page('/timeline/rows', [2]);
    answers['/timeline/member/2/rows'] = () => wait.then(() => page('/timeline/member/2/rows', [2]));

    await poll();
    first.querySelector('[data-timeline-id="2"] form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await settle();
    release();
    await settle();

    expect(first.querySelector('[data-timeline-id="2"]')).toBeNull();
    expect(second.querySelector('[data-timeline-id="2"]')).toBeNull();

    answers['/timeline/member/2/rows'] = () => page('/timeline/member/2/rows', []);
    const asked = vi.mocked(fetch).mock.calls.length;
    await poll();

    expect(vi.mocked(fetch).mock.calls.slice(asked).map(([url]) => String(url))).toContain(`${window.location.origin}/timeline/member/2/rows?after=2`);
});

test('a post deleted on the page is not brought back by a page of older rows, which still goes on', async () => {
    const [first, second] = run(gadget('/timeline/rows', [3, 2], 2, 'c2') + gadget('/timeline/member/2/rows', [1]), more, dialogs);
    const [wait, release] = held();
    answers['/timeline/rows'] = () => wait.then(() => Promise.resolve(new Response(row(1) + row(0), { headers: { 'Content-Type': 'text/html', Link: '</timeline/rows?before=c0>; rel="next"' } })));
    loadMore(first).click();
    await settle();

    second.querySelector('[data-timeline-id="1"] form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await settle();
    release();
    await settle();

    expect(shown(first)).toEqual(['3', '2', '0']);
    expect(loadMore(first).getAttribute('data-next-url')).toBe(`${window.location.origin}/timeline/rows?before=c0`);
});
