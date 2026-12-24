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

function gadget(path: string, ids: number[], before: string | null = null): string {
    const more = before === null ? '' : `<div data-timeline-loadmore-box hidden><button data-timeline-loadmore data-next-url="${path}?before=${before}"></button><div role="status"></div></div>`;

    return `<div class="parts"><div class="timeline" data-timeline-container data-timeline-poll="${path}?after=${ids[0] ?? 0}" data-timeline-poll-arrived="New posts arrived.">
        <div id="timeline-list">${ids.map(row).join('')}</div>${more}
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

test('a gadget grows by what a poll brings, as OpenPNE 3 did, and もっと読む goes on from where it was', async () => {
    const [box] = run(gadget('/timeline/member/2/rows', [3, 2], '2'), more);
    answers['/timeline/member/2/rows'] = () => page('/timeline/member/2/rows', [5, 4]);

    await poll();

    expect(shown(box)).toEqual(['5', '4', '3', '2']);

    answers['/timeline/member/2/rows'] = () => last([1]);
    loadMore(box).click();
    await settle();

    expect(shown(box)).toEqual(['5', '4', '3', '2', '1']);
});

function readingInto(box: Element): void {
    const list = box.querySelector('#timeline-list')!;
    list.getBoundingClientRect = () => ({ top: -100, bottom: 200 }) as DOMRect;
    list.querySelectorAll<HTMLElement>('[data-timeline-id]').forEach((node) => {
        node.getBoundingClientRect = () => {
            const above = node.previousElementSibling === null ? 0 : Array.from(list.children).indexOf(node) * 100;

            return { top: above - 100, bottom: above } as DOMRect;
        };
    });
}

test('a browser that anchors the scroll is left to it, since a gadget page has another column the reader may be in', async () => {
    const [box] = run(gadget('/timeline/rows', [3, 2, 1]), more);
    readingInto(box);
    const scroll = vi.fn();
    vi.stubGlobal('scrollBy', scroll);
    answers['/timeline/rows'] = () => page('/timeline/rows', [5, 4]);

    await poll();

    expect(shown(box)).toEqual(['5', '4', '3', '2', '1']);
    expect(scroll).not.toHaveBeenCalled();
});

test('a browser that does not anchor the scroll has the reader held by hand', async () => {
    vi.spyOn(Object.getPrototypeOf(window.CSS) as { supports: () => boolean }, 'supports').mockReturnValue(false);
    const [box] = run(gadget('/timeline/rows', [3, 2, 1]), more);
    readingInto(box);
    const scroll = vi.fn();
    vi.stubGlobal('scrollBy', scroll);
    answers['/timeline/rows'] = () => page('/timeline/rows', [5, 4]);

    await poll();

    expect(scroll).toHaveBeenCalledWith(0, 200);
});

test('without scroll anchoring, a reader who can see the top of the list watches the rows arrive', async () => {
    vi.spyOn(Object.getPrototypeOf(window.CSS) as { supports: () => boolean }, 'supports').mockReturnValue(false);
    const [box] = run(gadget('/timeline/rows', [3, 2, 1]), more);
    readingInto(box);
    box.querySelector('#timeline-list')!.getBoundingClientRect = () => ({ top: 10, bottom: 310 }) as DOMRect;
    const scroll = vi.fn();
    vi.stubGlobal('scrollBy', scroll);
    answers['/timeline/rows'] = () => page('/timeline/rows', [5, 4]);

    await poll();

    expect(scroll).not.toHaveBeenCalled();
});

test('an answer that only repeats rows the list holds adds nothing, says nothing, and moves the poll on', async () => {
    const [box] = run(gadget('/timeline/friend/rows', [3, 2]), more);
    answers['/timeline/friend/rows'] = () => page('/timeline/friend/rows', [3, 2]);

    await poll();
    await vi.advanceTimersByTimeAsync(200);

    expect(shown(box)).toEqual(['3', '2']);
    expect(box.querySelector('[role="status"]')!.textContent).toBe('');

    answers['/timeline/friend/rows'] = () => page('/timeline/friend/rows', []);
    const asked = vi.mocked(fetch).mock.calls.length;
    await poll();

    expect(vi.mocked(fetch).mock.calls.slice(asked).map(([url]) => String(url))).toContain(`${window.location.origin}/timeline/friend/rows?after=3`);
});

test('an empty gadget takes the first posts and drops its empty line', async () => {
    const [box] = run(gadget('/timeline/member/2/rows', []), more);
    answers['/timeline/member/2/rows'] = () => page('/timeline/member/2/rows', [2, 1]);

    await poll();

    expect(shown(box)).toEqual(['2', '1']);
    expect(document.querySelector('[data-timeline-empty]')).toBeNull();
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
    const [first, second] = run(gadget('/timeline/rows', [3, 2], '2') + gadget('/timeline/member/2/rows', [1]), more, dialogs);
    const [wait, release] = held();
    answers['/timeline/rows'] = () => wait.then(() => Promise.resolve(new Response(row(1) + row(0), { headers: { 'Content-Type': 'text/html', Link: '</timeline/rows?before=0>; rel="next"' } })));
    loadMore(first).click();
    await settle();

    second.querySelector('[data-timeline-id="1"] form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await settle();
    release();
    await settle();

    expect(shown(first)).toEqual(['3', '2', '0']);
    expect(loadMore(first).getAttribute('data-next-url')).toBe(`${window.location.origin}/timeline/rows?before=0`);
});

test('a page of older rows does not repeat a row the list already holds', async () => {
    const [box] = run(gadget('/timeline/rows', [3, 2], '2'), more);
    answers['/timeline/rows'] = () => last([2, 1]);

    loadMore(box).click();
    await settle();

    expect(shown(box)).toEqual(['3', '2', '1']);
});

test('a deletion that is lost or refused says so and keeps the row, and one that is done takes it off every list', async () => {
    const [first] = run(gadget('/timeline/rows', [1]) + '<ol><li class="activity" data-timeline-id="1"></li></ol>', dialogs);
    const form = first.querySelector<HTMLFormElement>('[data-timeline-id="1"] form')!;
    form.insertAdjacentHTML('beforebegin', '<dialog></dialog>');
    form.previousElementSibling!.append(form);
    form.insertAdjacentHTML('afterend', '<p class="timeline-post-delete-error"></p>');
    form.setAttribute('data-error-text', 'Failed to delete.');
    const press = async () => {
        form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        await settle();
    };

    vi.mocked(fetch).mockRejectedValueOnce(new TypeError('offline'));
    await press();
    expect(first.querySelector('.timeline-post-delete-error')!.textContent).toBe('Failed to delete.');

    // The site answers a deletion the viewer may not make with the 404 of a row that is not there.
    vi.mocked(fetch).mockResolvedValueOnce(new Response('', { status: 404 }));
    await press();
    expect(first.querySelector('.timeline-post-delete-error')!.textContent).toBe('Failed to delete.');
    expect(document.querySelectorAll('[data-timeline-id="1"]')).toHaveLength(2);

    vi.mocked(fetch).mockResolvedValueOnce(new Response('{"ok":true}', { headers: { 'Content-Type': 'application/json' } }));
    await press();
    expect(document.querySelectorAll('[data-timeline-id="1"]')).toHaveLength(0);
});
