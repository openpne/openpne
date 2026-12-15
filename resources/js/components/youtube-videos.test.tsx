// @vitest-environment-options { "url": "https://sns.example.test/diary/9" }
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { type VideoData, YoutubeVideos } from './youtube-videos';
import { fakeT } from '@/lib/test-i18n';
import { fakeVisibilityObserver, settle as tick, visibility } from '@/lib/test-visibility';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@inertiajs/react', () => ({ router: { visit: () => undefined } }));

let width = 640;
let resize: (() => void) | null = null;
let scrolled: Element[] = [];
let calls: unknown[] = [];

beforeEach(() => {
    width = 640;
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
    // The DOM here lays nothing out: every element gets the same 16:9 box.
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(() => {
        const height = (width * 9) / 16;

        return { width, height, left: 0, right: width, top: 100, bottom: 100 + height } as DOMRect;
    });
    fakeVisibilityObserver();
    vi.stubGlobal(
        'ResizeObserver',
        class {
            constructor(callback: () => void) {
                resize = callback;
            }
            observe() {}
            disconnect() {}
        },
    );
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

const settle = () => act(tick);

const video = (id: string, over: Partial<VideoData> = {}): VideoData => ({ id, start: null, url: `https://www.youtube.com/watch?v=${id}`, source: `https://youtu.be/${id}`, title: null, ...over });

test('before the press only the picture is requested, with no referrer', () => {
    const { container } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa')]} />);

    const picture = container.querySelector('img')!;
    expect(picture.getAttribute('src')).toBe('https://i.ytimg.com/vi/aaaaaaaaaaa/mqdefault.jpg');
    expect(picture.getAttribute('referrerpolicy')).toBe('no-referrer');
    expect(container.querySelector('iframe')).toBeNull();
    expect(container.innerHTML).not.toContain('youtube-nocookie');
    expect(screen.getByRole('button', { name: 'Open the YouTube video: https://youtu.be/aaaaaaaaaaa' })).toBeTruthy();
});

test('pressing opens the player and starts it, with the measured attributes and its address built from the id', async () => {
    const { container } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa', { start: 90 })]} />);
    const append = Element.prototype.append;
    let inserted: Record<string, string | null> | null = null;
    // Read when the frame joins the page, not afterwards: by then attributes added late look the same.
    vi.spyOn(Element.prototype, 'append').mockImplementation(function (this: Element, ...nodes) {
        const node = nodes[0];
        if (node instanceof HTMLIFrameElement) {
            inserted = Object.fromEntries(['sandbox', 'referrerpolicy', 'allow', 'src'].map((name) => [name, node.getAttribute(name)]));
        }
        append.apply(this, nodes);
    });

    fireEvent.click(screen.getByRole('button'));
    await settle();

    expect(inserted).toEqual({
        sandbox: 'allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox',
        referrerpolicy: 'strict-origin-when-cross-origin',
        allow: 'autoplay; encrypted-media; picture-in-picture; fullscreen',
        src: 'https://www.youtube-nocookie.com/embed/aaaaaaaaaaa?playsinline=1&autoplay=1&start=90',
    });
    const frame = container.querySelector('iframe')!;
    expect(frame.getAttribute('src')).toBe('https://www.youtube-nocookie.com/embed/aaaaaaaaaaa?playsinline=1&autoplay=1&start=90');
    expect(frame.getAttribute('sandbox')).toBe('allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox');
    expect(frame.getAttribute('referrerpolicy')).toBe('strict-origin-when-cross-origin');
    expect(frame.getAttribute('allow')).toBe('autoplay; encrypted-media; picture-in-picture; fullscreen');
    expect(scrolled).toEqual([frame.parentElement]);
    expect(calls).toEqual([
        ['scrollIntoView', { block: 'nearest', behavior: 'instant' }],
        ['focus', 'IFRAME', { preventScroll: true }],
    ]);
    expect(document.activeElement).toBe(frame);
});

test('a player half shown after the scroll opens without asking to autoplay', async () => {
    visibility.shown = 0.5;
    const { container } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa')]} />);

    fireEvent.click(screen.getByRole('button'));
    await settle();

    const frame = container.querySelector('iframe')!;
    expect(frame.getAttribute('src')).toBe('https://www.youtube-nocookie.com/embed/aaaaaaaaaaa?playsinline=1');
    expect(frame.getAttribute('allow')).toBe('encrypted-media; picture-in-picture; fullscreen');
});

test('a player just over half shown asks to autoplay', async () => {
    visibility.shown = 0.51;
    const { container } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa')]} />);

    fireEvent.click(screen.getByRole('button'));
    await settle();

    expect(container.querySelector('iframe')?.getAttribute('src')).toContain('&autoplay=1');
});

test('a player the browser reports covered opens without asking to autoplay', async () => {
    visibility.isVisible = false;
    const { container } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa')]} />);

    fireEvent.click(screen.getByRole('button'));
    await settle();

    expect(container.querySelector('iframe')?.getAttribute('src')).not.toContain('autoplay');
});

test('a player closed before the browser answers is never built', async () => {
    render(<YoutubeVideos videos={[video('aaaaaaaaaaa'), video('bbbbbbbbbbb')]} />);
    const [first, second] = screen.getAllByRole('button');
    const built: string[] = [];
    const append = Element.prototype.append;
    vi.spyOn(Element.prototype, 'append').mockImplementation(function (this: Element, ...nodes) {
        if (nodes[0] instanceof HTMLIFrameElement) {
            built.push(nodes[0].getAttribute('src') ?? '');
        }
        append.apply(this, nodes);
    });

    fireEvent.click(first!);
    fireEvent.click(second!);
    await settle();

    expect(built).toHaveLength(1);
    expect(built[0]).toContain('/bbbbbbbbbbb?');
});

test('a player that moved since the browser looked opens without asking to autoplay', async () => {
    visibility.movedBy = 600;
    const { container } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa')]} />);

    fireEvent.click(screen.getByRole('button'));
    await settle();

    expect(container.querySelector('iframe')?.getAttribute('src')).not.toContain('autoplay');
});

test('a player unmounted before the browser answers stops watching and builds nothing', async () => {
    visibility.answers = false;
    const { container, unmount } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa')]} />);

    fireEvent.click(screen.getByRole('button'));
    unmount();

    expect(visibility.disconnects).toBe(1);
    expect(container.querySelector('iframe')).toBeNull();
});

test('focus moved elsewhere while the browser decides stays there', async () => {
    render(
        <>
            <textarea />
            <YoutubeVideos videos={[video('aaaaaaaaaaa')]} />
        </>,
    );

    fireEvent.click(screen.getByRole('button'));
    screen.getByRole('textbox').focus();
    await settle();

    expect(document.querySelector('iframe')).not.toBeNull();
    expect(document.activeElement).toBe(screen.getByRole('textbox'));
});

test('an id that fails the check draws nothing at all', () => {
    const { container } = render(<YoutubeVideos videos={[video('aaaaaaaaaa"'), video('../../x?a=b')]} />);

    expect(container.innerHTML).toBe('');
});

test('opening one player closes the other', async () => {
    const { container } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa'), video('bbbbbbbbbbb')]} />);
    const [first, second] = screen.getAllByRole('button');

    fireEvent.click(first!);
    await settle();
    fireEvent.click(second!);
    await settle();

    const frames = container.querySelectorAll('iframe');
    expect(frames).toHaveLength(1);
    expect(frames[0]?.getAttribute('src')).toContain('/bbbbbbbbbbb?');
});

test('two posts linking the same video open one player, not two', async () => {
    const { container } = render(
        <>
            <YoutubeVideos videos={[video('aaaaaaaaaaa')]} />
            <YoutubeVideos videos={[video('aaaaaaaaaaa')]} />
        </>,
    );

    fireEvent.click(screen.getAllByRole('button')[0]!);
    await settle();

    expect(container.querySelectorAll('iframe')).toHaveLength(1);
});

test('a re-render of the row keeps the open player', async () => {
    const { container, rerender } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa')]} />);
    fireEvent.click(screen.getByRole('button'));
    await settle();
    const frame = container.querySelector('iframe');

    rerender(<YoutubeVideos videos={[video('aaaaaaaaaaa')]} />);

    expect(container.querySelector('iframe')).toBe(frame);
});

test('a start that changes under an open player rebuilds it without starting it, scrolling or taking focus', async () => {
    const { container, rerender } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa', { start: 90 })]} />);
    fireEvent.click(screen.getByRole('button'));
    await settle();
    const composer = document.body.appendChild(document.createElement('textarea'));
    composer.focus();

    rerender(<YoutubeVideos videos={[video('aaaaaaaaaaa', { start: 120 })]} />);

    const frame = container.querySelector('iframe')!;
    expect(frame.getAttribute('src')).toBe('https://www.youtube-nocookie.com/embed/aaaaaaaaaaa?playsinline=1&start=120');
    expect(frame.getAttribute('allow')).toBe('encrypted-media; picture-in-picture; fullscreen');
    expect(scrolled).toHaveLength(1);
    expect(document.activeElement).toBe(composer);
    composer.remove();
});

test('a rebuild keeps focus on the player when the old one had it', async () => {
    const { container, rerender } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa', { start: 90 })]} />);
    fireEvent.click(screen.getByRole('button'));
    await settle();

    rerender(<YoutubeVideos videos={[video('aaaaaaaaaaa', { start: 120 })]} />);

    expect(document.activeElement).toBe(container.querySelector('iframe'));
});

test('a card arriving after the player opened renames it without reloading it or taking focus', async () => {
    const { container, rerender } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa')]} />);
    fireEvent.click(screen.getByRole('button'));
    await settle();
    const frame = container.querySelector('iframe');
    expect(frame?.getAttribute('title')).toBe('https://youtu.be/aaaaaaaaaaa');
    const composer = document.body.appendChild(document.createElement('textarea'));
    composer.focus();

    rerender(<YoutubeVideos videos={[video('aaaaaaaaaaa', { title: 'A video title' })]} />);

    expect(container.querySelector('iframe')).toBe(frame);
    expect(frame?.getAttribute('title')).toBe('A video title');
    expect(document.activeElement).toBe(composer);
    composer.remove();
});

test('below the smallest player it is a link to the watch page', () => {
    width = 199;
    const { container } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa', { start: 90, url: 'https://www.youtube.com/watch?v=aaaaaaaaaaa&t=90' })]} />);

    expect(screen.queryByRole('button')).toBeNull();
    const link = container.querySelector('a')!;
    expect(link.getAttribute('href')).toBe('https://www.youtube.com/watch?v=aaaaaaaaaaa&t=90');
    expect(link.getAttribute('target')).toBe('_blank');
});

test('a column that narrows below the smallest player closes it into a link', async () => {
    const { container } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa')]} />);
    fireEvent.click(screen.getByRole('button'));
    await settle();

    width = 150;
    act(() => resize?.());

    expect(container.querySelector('iframe')).toBeNull();
    expect(container.querySelector('a')).toBeTruthy();

    width = 640;
    act(() => resize?.());

    expect(container.querySelector('iframe')).toBeNull();
    expect(screen.getByRole('button')).toBeTruthy();
});

test('without a card the frame is named by the URL the body wrote', () => {
    render(<YoutubeVideos videos={[video('aaaaaaaaaaa'), video('bbbbbbbbbbb')]} />);

    expect(screen.getByRole('button', { name: 'Open the YouTube video: https://youtu.be/aaaaaaaaaaa' })).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Open the YouTube video: https://youtu.be/bbbbbbbbbbb' })).toBeTruthy();
});

test("a card's title names the frame, and the picture stays YouTube's", () => {
    const { container } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa', { title: 'A video title' })]} />);

    expect(screen.getByRole('button', { name: 'Open the YouTube video: A video title' })).toBeTruthy();
    expect(container.querySelectorAll('img')).toHaveLength(1);
    expect(container.querySelector('img')?.getAttribute('src')).toBe('https://i.ytimg.com/vi/aaaaaaaaaaa/mqdefault.jpg');
});
