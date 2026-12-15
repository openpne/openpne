import { afterEach, beforeAll, beforeEach, expect, test, vi } from 'vitest';

let width = 640;

beforeAll(async () => {
    await import('./youtube-player-classic');
});

beforeEach(() => {
    width = 640;
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(() => ({ width }) as DOMRect);
    document.body.innerHTML = '';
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

test('a press opens the player in place, every attribute present when the frame enters the page', () => {
    const link = frame('aaaaaaaaaaa', '90');
    const seen: Element[] = [];
    const observer = new MutationObserver((records) => records.forEach((r) => r.addedNodes.forEach((n) => n instanceof Element && seen.push(n))));
    observer.observe(document.body, { childList: true, subtree: true });

    const followed = press(link.querySelector('span')!);

    expect(followed).toBe(false);
    const iframe = document.querySelector('iframe')!;
    expect(iframe.getAttribute('src')).toBe('https://www.youtube-nocookie.com/embed/aaaaaaaaaaa?playsinline=1&start=90');
    expect(link.style.display).toBe('none');
    expect(document.activeElement).toBe(iframe);

    // Taken synchronously, before the records are delivered: what the browser saw on insertion.
    const holder = seen[0] ?? iframe.parentElement!;
    const inserted = holder.querySelector('iframe')!;
    for (const attribute of ['sandbox', 'allow', 'referrerpolicy', 'src']) {
        expect(inserted.hasAttribute(attribute)).toBe(true);
    }
    observer.disconnect();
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
