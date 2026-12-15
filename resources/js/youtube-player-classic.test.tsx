import { afterEach, beforeAll, beforeEach, expect, test, vi } from 'vitest';

let width = 640;
let scrolled: Element[] = [];

beforeAll(async () => {
    await import('./youtube-player-classic');
});

beforeEach(() => {
    width = 640;
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(() => ({ width }) as DOMRect);
    document.body.innerHTML = '';
    scrolled = [];
    // jsdom has no scrolling; the record says which element asked to be brought into view.
    Element.prototype.scrollIntoView = function (this: Element) {
        scrolled.push(this);
    };
});

afterEach(() => {
    vi.restoreAllMocks();
    delete (Element.prototype as Partial<Element>).scrollIntoView;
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

test('a press opens the player in place and starts it, its attributes all set when it joins the page', () => {
    const link = frame('aaaaaaaaaaa', '90');
    const after = Element.prototype.after;
    let inserted: Record<string, string | null> | null = null;
    vi.spyOn(Element.prototype, 'after').mockImplementation(function (this: Element, ...nodes) {
        const player = nodes[0] instanceof Element ? nodes[0].querySelector('iframe') : null;
        if (player !== null) {
            inserted = Object.fromEntries(['sandbox', 'allow', 'referrerpolicy', 'src'].map((name) => [name, player.getAttribute(name)]));
        }
        after.apply(this, nodes);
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
    expect(scrolled).toEqual([iframe]);
    expect(document.activeElement).toBe(iframe);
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
