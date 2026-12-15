import { afterEach, beforeAll, beforeEach, expect, test, vi } from 'vitest';
import { DECISION_LIMIT_MS } from '@/lib/youtube';
import { fakeVisibilityObserver, settle, visibility } from '@/lib/test-visibility';

let width = 640;
let scrolled: Element[] = [];
let calls: unknown[] = [];

beforeAll(async () => {
    await import('./youtube-player-classic');
});

beforeEach(() => {
    width = 640;
    // The DOM here lays nothing out: every element gets the same 16:9 box.
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(() => {
        const height = (width * 9) / 16;

        return { width, height, left: 0, right: width, top: 100, bottom: 100 + height } as DOMRect;
    });
    fakeVisibilityObserver();
    document.body.innerHTML = '';
    scrolled = [];
    calls = [];
    vi.spyOn(Element.prototype, 'scrollIntoView').mockImplementation(function (this: Element, options) {
        scrolled.push(this);
        calls.push(['scrollIntoView', options]);
    });
    const focus = HTMLElement.prototype.focus;
    vi.spyOn(HTMLElement.prototype, 'focus').mockImplementation(function (this: HTMLElement, options) {
        calls.push(['focus', this.tagName, options]);
        focus.call(this, options);
    });
});

afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

function frame(id: string, start = ''): HTMLAnchorElement {
    const box = document.createElement('div');
    box.className = 'youtubeVideo';
    box.innerHTML = `<a href="https://www.youtube.com/watch?v=${id}" target="_blank" data-youtube-id="${id}" data-youtube-start="${start}" data-youtube-title="T"><span>inner</span></a>`;
    document.body.append(box);

    return box.querySelector('a')!;
}

function press(link: HTMLElement, init: MouseEventInit = {}): boolean {
    return link.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, button: 0, ...init }));
}

test('a press opens the player in place and starts it, its attributes all set when it joins the page', async () => {
    const link = frame('aaaaaaaaaaa', '90');
    const append = Element.prototype.append;
    let inserted: Record<string, string | null> | null = null;
    vi.spyOn(Element.prototype, 'append').mockImplementation(function (this: Element, ...nodes) {
        const player = nodes[0];
        if (player instanceof HTMLIFrameElement) {
            inserted = Object.fromEntries(['sandbox', 'allow', 'referrerpolicy', 'src'].map((name) => [name, player.getAttribute(name)]));
        }
        append.apply(this, nodes);
    });

    const followed = press(link.querySelector('span')!);
    await settle();

    expect(followed).toBe(false);
    expect(inserted).toEqual({
        sandbox: 'allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox',
        allow: 'autoplay; encrypted-media; picture-in-picture; fullscreen',
        referrerpolicy: 'strict-origin-when-cross-origin',
        src: 'https://www.youtube-nocookie.com/embed/aaaaaaaaaaa?playsinline=1&autoplay=1&start=90',
    });
    const iframe = document.querySelector('iframe')!;
    expect(link.style.display).toBe('none');
    expect(scrolled).toEqual([iframe.parentElement]);
    expect(calls).toEqual([
        ['scrollIntoView', { block: 'nearest', behavior: 'instant' }],
        ['focus', 'IFRAME', { preventScroll: true }],
    ]);
    expect(document.activeElement).toBe(iframe);
});

test('a player half shown after the scroll opens without asking to autoplay', async () => {
    visibility.shown = 0.5;

    press(frame('aaaaaaaaaaa'));
    await settle();

    const iframe = document.querySelector('iframe')!;
    expect(iframe.getAttribute('src')).toBe('https://www.youtube-nocookie.com/embed/aaaaaaaaaaa?playsinline=1');
    expect(iframe.getAttribute('allow')).toBe('encrypted-media; picture-in-picture; fullscreen');
});

test('a player just over half shown asks to autoplay', async () => {
    visibility.shown = 0.51;

    press(frame('aaaaaaaaaaa'));
    await settle();

    expect(document.querySelector('iframe')?.getAttribute('src')).toContain('&autoplay=1');
});

test('the browser asks for at least 100 ms of v2 visibility at half the box', async () => {
    press(frame('aaaaaaaaaaa'));
    await settle();

    expect(visibility.options).toEqual({ threshold: 0.5, trackVisibility: true, delay: 100 });
    expect(visibility.observedOnPage).toEqual([true]);
});

test('a player the browser reports covered, or cannot report on, opens without asking to autoplay', async () => {
    visibility.isVisible = false;
    press(frame('aaaaaaaaaaa'));
    await settle();
    expect(document.querySelector('iframe')?.getAttribute('src')).not.toContain('autoplay');

    visibility.isVisible = true;
    vi.stubGlobal('IntersectionObserverEntry', class {});
    press(frame('bbbbbbbbbbb'));
    await settle();
    expect(document.querySelector('iframe')?.getAttribute('src')).toBe('https://www.youtube-nocookie.com/embed/bbbbbbbbbbb?playsinline=1');
});

test('a pinch-zoomed screen showing less than half the player opens it without asking to autoplay', async () => {
    for (const view of [
        { offsetLeft: 0, offsetTop: 0, width: 300, height: 600 },
        { offsetLeft: 400, offsetTop: 0, width: 400, height: 600 },
        { offsetLeft: 0, offsetTop: 300, width: 640, height: 600 },
    ]) {
        vi.stubGlobal('visualViewport', view);
        press(frame('aaaaaaaaaaa'));
        await settle();

        expect(document.querySelector('iframe')?.getAttribute('src')).not.toContain('autoplay');
    }
});

test('a player closed before the browser answers is never built', async () => {
    const built: string[] = [];
    const append = Element.prototype.append;
    vi.spyOn(Element.prototype, 'append').mockImplementation(function (this: Element, ...nodes) {
        if (nodes[0] instanceof HTMLIFrameElement) {
            built.push(nodes[0].getAttribute('src') ?? '');
        }
        append.apply(this, nodes);
    });
    press(frame('aaaaaaaaaaa'));
    press(frame('bbbbbbbbbbb'));
    await settle();

    expect(built).toHaveLength(1);
    expect(built[0]).toContain('/bbbbbbbbbbb?');
});

test('a player that moved, or a page hidden, since the browser looked opens without asking to autoplay', async () => {
    visibility.movedBy = 600;
    press(frame('aaaaaaaaaaa'));
    await settle();
    expect(document.querySelector('iframe')?.getAttribute('src')).not.toContain('autoplay');

    visibility.movedBy = 0;
    vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden');
    press(frame('bbbbbbbbbbb'));
    await settle();
    expect(document.querySelector('iframe')?.getAttribute('src')).toBe('https://www.youtube-nocookie.com/embed/bbbbbbbbbbb?playsinline=1');
});

test('with no answer in time the player opens without asking to autoplay, and stops watching', async () => {
    vi.useFakeTimers();
    visibility.answers = false;
    press(frame('aaaaaaaaaaa'));

    vi.advanceTimersByTime(DECISION_LIMIT_MS - 1);
    expect(document.querySelector('iframe')).toBeNull();
    vi.advanceTimersByTime(1);
    vi.useRealTimers();

    expect(document.querySelector('iframe')?.getAttribute('src')).toBe('https://www.youtube-nocookie.com/embed/aaaaaaaaaaa?playsinline=1');
    expect(visibility.disconnects).toBe(1);
});

test('a player whose row went away before the browser answers is never built, and stops watching', async () => {
    const built: string[] = [];
    const append = Element.prototype.append;
    vi.spyOn(Element.prototype, 'append').mockImplementation(function (this: Element, ...nodes) {
        if (nodes[0] instanceof HTMLIFrameElement) {
            built.push(nodes[0].getAttribute('src') ?? '');
        }
        append.apply(this, nodes);
    });
    const link = frame('aaaaaaaaaaa');
    press(link);
    link.parentElement!.remove();
    await settle();

    expect(built).toEqual([]);
    expect(visibility.disconnects).toBe(1);
});

test('focus moved elsewhere while the browser decides stays there', async () => {
    const field = document.createElement('textarea');
    document.body.append(field);
    press(frame('aaaaaaaaaaa'));
    field.focus();
    await settle();

    expect(document.querySelector('iframe')).not.toBeNull();
    expect(document.activeElement).toBe(field);
});

test('a start past a day is held to a day', async () => {
    press(frame('aaaaaaaaaaa', '999999'));
    await settle();

    expect(document.querySelector('iframe')?.getAttribute('src')).toContain('&start=86400');
});

test('a frame added after the page loaded is handled the same', async () => {
    document.body.insertAdjacentHTML('beforeend', '<div><a href="#" data-youtube-id="bbbbbbbbbbb" data-youtube-start="">x</a></div>');

    press(document.querySelector('a')!);
    await settle();

    expect(document.querySelector('iframe')?.getAttribute('src')).toContain('/bbbbbbbbbbb?');
});

test('opening another puts the first back to its link', async () => {
    const first = frame('aaaaaaaaaaa');
    const second = frame('bbbbbbbbbbb');

    press(first);
    await settle();
    press(second);
    await settle();

    expect(document.querySelectorAll('iframe')).toHaveLength(1);
    expect(first.style.display).toBe('');
    expect(document.querySelector('iframe')?.getAttribute('src')).toContain('/bbbbbbbbbbb?');
});

test('a modified click is left to the browser', async () => {
    const link = frame('aaaaaaaaaaa');

    for (const init of [{ ctrlKey: true }, { metaKey: true }, { shiftKey: true }, { button: 1 }]) {
        expect(press(link, init)).toBe(true);
    }
    await settle();
    expect(document.querySelector('iframe')).toBeNull();
});

test('too narrow a column follows the link', async () => {
    width = 199;

    expect(press(frame('aaaaaaaaaaa'))).toBe(true);
    await settle();
    expect(document.querySelector('iframe')).toBeNull();
});

test('an id that fails the check follows the link and builds nothing', async () => {
    expect(press(frame('aaaaaaaaaa%22'))).toBe(true);
    await settle();
    expect(document.querySelector('iframe')).toBeNull();
});

test('a player squeezed below the smallest size goes back to its link', async () => {
    const link = frame('aaaaaaaaaaa');
    press(link);
    await settle();
    expect(document.querySelector('iframe')).not.toBeNull();

    width = 199;
    window.dispatchEvent(new Event('resize'));

    expect(document.querySelector('iframe')).toBeNull();
    expect(link.style.display).toBe('');
});
