import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';

const more = readFileSync(resolve(__dirname, '../../public/js/classic-timeline-more.js'), 'utf8');
const dialogs = readFileSync(resolve(__dirname, '../../public/js/classic-timeline-dialogs.js'), 'utf8');

let answers: Record<string, () => Promise<Response>>;
let listeners: Array<() => void>;

function row(id: number): string {
    return `<div class="timeline-post" data-timeline-id="${id}"><form data-timeline-delete method="post" action="/timeline/${id}/delete"><button type="submit">Delete</button></form></div>`;
}

function page(path: string, ids: number[]): Promise<Response> {
    const next = `${window.location.origin}${path}?after=${ids[0] ?? 0}`;

    return Promise.resolve(new Response(ids.map(row).join(''), { headers: { 'Content-Type': 'text/html', Link: `<${next}>; rel="next"` } }));
}

function gadget(path: string, ids: number[], keep = 3, loadMore = ''): string {
    return `<div class="parts"><div class="timeline" data-timeline-container data-timeline-poll="${path}?after=${ids[0] ?? 0}" data-timeline-poll-arrived="New posts arrived."${keep ? ` data-timeline-poll-keep="${keep}"` : ''}>
        <div id="timeline-list">${ids.map(row).join('')}</div>${loadMore}
    </div>${ids.length === 0 ? '<p data-timeline-empty>No posts.</p>' : ''}</div>`;
}

function shown(container: Element): string[] {
    return Array.from(container.querySelectorAll('#timeline-list > [data-timeline-id]'))
        .filter((node) => (node as HTMLElement).style.display !== 'none')
        .map((node) => node.getAttribute('data-timeline-id')!);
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

test('a gadget shows as many rows after a poll as before it', async () => {
    const [box] = run(gadget('/timeline/member/2/rows', [3, 2, 1]), more);
    answers['/timeline/member/2/rows'] = () => page('/timeline/member/2/rows', [5, 4]);

    document.dispatchEvent(new Event('visibilitychange'));
    await settle();

    expect(shown(box)).toEqual(['5', '4', '3']);
    expect(box.querySelectorAll('[data-timeline-held]')).toHaveLength(2);

    answers['/timeline/member/2/rows'] = () => page('/timeline/member/2/rows', [6]);
    document.dispatchEvent(new Event('visibilitychange'));
    await settle();

    expect(shown(box)).toEqual(['6', '5', '4']);
});

test('a timeline screen keeps every row a poll brings', async () => {
    const [box] = run(gadget('/timeline/rows', [3, 2, 1], 0), more);
    answers['/timeline/rows'] = () => page('/timeline/rows', [5, 4]);

    document.dispatchEvent(new Event('visibilitychange'));
    await settle();

    expect(shown(box)).toEqual(['5', '4', '3', '2', '1']);
});

test('the row being read is not held back', async () => {
    const [box] = run(gadget('/timeline/member/2/rows', [3, 2, 1]), more);
    const list = box.querySelector('#timeline-list')!;
    list.getBoundingClientRect = () => ({ top: -100 }) as DOMRect;
    const bottoms: Record<string, number> = { '3': -50, '2': 10, '1': 60 };
    list.querySelectorAll<HTMLElement>('[data-timeline-id]').forEach((node) => {
        node.getBoundingClientRect = () => ({ top: bottoms[node.getAttribute('data-timeline-id')!]! - 40, bottom: bottoms[node.getAttribute('data-timeline-id')!] }) as DOMRect;
    });
    answers['/timeline/member/2/rows'] = () => page('/timeline/member/2/rows', [5, 4]);

    document.dispatchEvent(new Event('visibilitychange'));
    await settle();

    expect(shown(box)).toEqual(['5', '4', '3', '2']);
});

test('もっと読む brings back the held rows before the next page', async () => {
    const loadMore = '<div data-timeline-loadmore-box><button data-timeline-loadmore data-next-url="/timeline/rows?before=1"></button><div role="status"></div></div>';
    const [box] = run(gadget('/timeline/rows', [3, 2, 1], 3, loadMore), more);
    answers['/timeline/rows'] = () => page('/timeline/rows', [5, 4]);
    document.dispatchEvent(new Event('visibilitychange'));
    await settle();

    answers['/timeline/rows'] = () => page('/timeline/rows', [0]);
    box.querySelector<HTMLElement>('[data-timeline-loadmore]')!.click();
    await settle();

    expect(shown(box)).toEqual(['5', '4', '3', '2', '1', '0']);
    expect(box.querySelectorAll('[data-timeline-held]')).toHaveLength(0);
});

test('a post deleted on the page is not brought back by another gadget answering late, and its poll moves on', async () => {
    const [first, second] = run(gadget('/timeline/rows', [1]) + gadget('/timeline/member/2/rows', [1]), more, dialogs);
    let release!: () => void;
    answers['/timeline/rows'] = () => page('/timeline/rows', [2]);
    answers['/timeline/member/2/rows'] = () => new Promise<void>((done) => (release = done)).then(() => page('/timeline/member/2/rows', [2]));

    document.dispatchEvent(new Event('visibilitychange'));
    await settle();
    first.querySelector('[data-timeline-id="2"] form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await settle();
    release();
    await settle();

    expect(first.querySelector('[data-timeline-id="2"]')).toBeNull();
    expect(second.querySelector('[data-timeline-id="2"]')).toBeNull();

    answers['/timeline/member/2/rows'] = () => page('/timeline/member/2/rows', []);
    const asked = vi.mocked(fetch).mock.calls.length;
    document.dispatchEvent(new Event('visibilitychange'));
    await settle();

    expect(vi.mocked(fetch).mock.calls.slice(asked).map(([url]) => String(url))).toContain(`${window.location.origin}/timeline/member/2/rows?after=2`);
});

test('an empty gadget fills up to its own count and drops its empty line', async () => {
    const [box] = run(gadget('/timeline/member/2/rows', [], 2), more);
    answers['/timeline/member/2/rows'] = () => page('/timeline/member/2/rows', [3, 2, 1]);

    document.dispatchEvent(new Event('visibilitychange'));
    await settle();

    expect(shown(box)).toEqual(['3', '2']);
    expect(document.querySelector('[data-timeline-empty]')).toBeNull();
});

test('a gadget the reader loaded more into keeps showing as many', async () => {
    const [box] = run(gadget('/timeline/rows', [4, 3, 2, 1], 2), more);
    answers['/timeline/rows'] = () => page('/timeline/rows', [5]);

    document.dispatchEvent(new Event('visibilitychange'));
    await settle();

    expect(shown(box)).toEqual(['5', '4', '3', '2']);
});
