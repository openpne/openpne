import { afterEach, beforeAll, beforeEach, expect, test, vi } from 'vitest';

let width = 640;
let top = 100;
let coveredFrom = Infinity;
let scrolled: Element[] = [];
let calls: unknown[] = [];

beforeAll(async () => {
    await import('./youtube-player-classic');
});

beforeEach(() => {
    width = 640;
    top = 100;
    coveredFrom = Infinity;
    // The DOM here lays nothing out: every element gets the same 16:9 box at `top`, and from `coveredFrom` down something else is hit.
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(() => {
        const height = (width * 9) / 16;

        return { width, height, left: 0, right: width, top, bottom: top + height } as DOMRect;
    });
    vi.spyOn(document, 'elementFromPoint').mockImplementation((_x, y) => (y < coveredFrom ? (scrolled.at(-1) ?? null) : document.body));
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

afterEach(() => vi.restoreAllMocks());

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

test('a press opens the player in place and starts it, its attributes all set when it joins the page', () => {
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

test('a player less than half shown after the scroll opens without asking to autoplay', () => {
    coveredFrom = 250;

    press(frame('aaaaaaaaaaa'));

    const iframe = document.querySelector('iframe')!;
    expect(iframe.getAttribute('src')).toBe('https://www.youtube-nocookie.com/embed/aaaaaaaaaaa?playsinline=1');
    expect(iframe.getAttribute('allow')).toBe('encrypted-media; picture-in-picture; fullscreen');
});

test('a player more than half shown asks to autoplay even with its bottom edge covered', () => {
    coveredFrom = 400;

    press(frame('aaaaaaaaaaa'));

    expect(document.querySelector('iframe')?.getAttribute('src')).toContain('&autoplay=1');
});

test('a start past a day is held to a day', () => {
    press(frame('aaaaaaaaaaa', '999999'));

    expect(document.querySelector('iframe')?.getAttribute('src')).toContain('&start=86400');
});

test('a frame added after the page loaded is handled the same', () => {
    document.body.insertAdjacentHTML('beforeend', '<div><a href="#" data-youtube-id="bbbbbbbbbbb" data-youtube-start="">x</a></div>');

    press(document.querySelector('a')!);

    expect(document.querySelector('iframe')?.getAttribute('src')).toContain('/bbbbbbbbbbb?');
});

test('opening another puts the first back to its link', () => {
    const first = frame('aaaaaaaaaaa');
    const second = frame('bbbbbbbbbbb');

    press(first);
    press(second);

    expect(document.querySelectorAll('iframe')).toHaveLength(1);
    expect(first.style.display).toBe('');
    expect(document.querySelector('iframe')?.getAttribute('src')).toContain('/bbbbbbbbbbb?');
});

test('a modified click is left to the browser', () => {
    const link = frame('aaaaaaaaaaa');

    for (const init of [{ ctrlKey: true }, { metaKey: true }, { shiftKey: true }, { button: 1 }]) {
        expect(press(link, init)).toBe(true);
    }
    expect(document.querySelector('iframe')).toBeNull();
});

test('too narrow a column follows the link', () => {
    width = 199;

    expect(press(frame('aaaaaaaaaaa'))).toBe(true);
    expect(document.querySelector('iframe')).toBeNull();
});

test('an id that fails the check follows the link and builds nothing', () => {
    expect(press(frame('aaaaaaaaaa%22'))).toBe(true);
    expect(document.querySelector('iframe')).toBeNull();
});

test('a player squeezed below the smallest size goes back to its link', () => {
    const link = frame('aaaaaaaaaaa');
    press(link);
    expect(document.querySelector('iframe')).not.toBeNull();

    width = 199;
    window.dispatchEvent(new Event('resize'));

    expect(document.querySelector('iframe')).toBeNull();
    expect(link.style.display).toBe('');
});
