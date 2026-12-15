// @vitest-environment-options { "url": "https://sns.example.test/diary/9" }
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { type VideoData, YoutubeVideos } from './youtube-videos';
import { fakeT } from '@/lib/test-i18n';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@inertiajs/react', () => ({ router: { visit: () => undefined } }));

let width = 640;
let resize: (() => void) | null = null;

beforeEach(() => {
    width = 640;
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(() => ({ width }) as DOMRect);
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

const video = (id: string, over: Partial<VideoData> = {}): VideoData => ({ id, start: null, url: `https://www.youtube.com/watch?v=${id}`, card: null, ...over });

test('nothing is requested before the press', () => {
    const { container } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa')]} />);

    expect(container.querySelector('iframe')).toBeNull();
    expect(container.innerHTML).not.toContain('youtube-nocookie');
    expect(screen.getByRole('button', { name: 'Open the YouTube video: YouTube video' })).toBeTruthy();
});

test('pressing opens the player with the measured attributes, its address built from the id', () => {
    const { container } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa', { start: 90 })]} />);

    fireEvent.click(screen.getByRole('button'));

    const frame = container.querySelector('iframe')!;
    expect(frame.getAttribute('src')).toBe('https://www.youtube-nocookie.com/embed/aaaaaaaaaaa?playsinline=1&start=90');
    expect(frame.getAttribute('sandbox')).toBe('allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox');
    expect(frame.getAttribute('referrerpolicy')).toBe('strict-origin-when-cross-origin');
    expect(frame.getAttribute('allow')).toBe('encrypted-media; picture-in-picture; fullscreen');
    expect(frame.getAttribute('src')).not.toContain('autoplay');
    expect(document.activeElement).toBe(frame);
});

test('an id that fails the check draws nothing at all', () => {
    const { container } = render(<YoutubeVideos videos={[video('aaaaaaaaaa"'), video('../../x?a=b')]} />);

    expect(container.innerHTML).toBe('');
});

test('opening one player closes the other', () => {
    const { container } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa'), video('bbbbbbbbbbb')]} />);
    const [first, second] = screen.getAllByRole('button');

    fireEvent.click(first!);
    fireEvent.click(second!);

    const frames = container.querySelectorAll('iframe');
    expect(frames).toHaveLength(1);
    expect(frames[0]?.getAttribute('src')).toContain('/bbbbbbbbbbb?');
});

test('two posts linking the same video open one player, not two', () => {
    const { container } = render(
        <>
            <YoutubeVideos videos={[video('aaaaaaaaaaa')]} />
            <YoutubeVideos videos={[video('aaaaaaaaaaa')]} />
        </>,
    );

    fireEvent.click(screen.getAllByRole('button')[0]!);

    expect(container.querySelectorAll('iframe')).toHaveLength(1);
});

test('a re-render of the row keeps the open player', () => {
    const { container, rerender } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa')]} />);
    fireEvent.click(screen.getByRole('button'));
    const frame = container.querySelector('iframe');

    rerender(<YoutubeVideos videos={[video('aaaaaaaaaaa')]} />);

    expect(container.querySelector('iframe')).toBe(frame);
});

test('a frame that leaves and comes back is unopened', () => {
    const { container, unmount } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa')]} />);
    fireEvent.click(screen.getByRole('button'));
    unmount();

    const again = render(<YoutubeVideos videos={[video('aaaaaaaaaaa')]} />);

    expect(again.container.querySelector('iframe')).toBeNull();
    expect(container.querySelector('iframe')).toBeNull();
});

test('below the smallest player it is a link to the watch page', () => {
    width = 199;
    const { container } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa', { start: 90, url: 'https://www.youtube.com/watch?v=aaaaaaaaaaa&t=90' })]} />);

    expect(screen.queryByRole('button')).toBeNull();
    const link = container.querySelector('a')!;
    expect(link.getAttribute('href')).toBe('https://www.youtube.com/watch?v=aaaaaaaaaaa&t=90');
    expect(link.getAttribute('target')).toBe('_blank');
});

test('a column that narrows below the smallest player closes it into a link', () => {
    const { container } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa')]} />);
    fireEvent.click(screen.getByRole('button'));

    width = 150;
    act(() => resize?.());

    expect(container.querySelector('iframe')).toBeNull();
    expect(container.querySelector('a')).toBeTruthy();
});

test('an absorbed card names the frame and lends it its picture', () => {
    const card = {
        url: 'https://youtu.be/aaaaaaaaaaa',
        title: 'A video title',
        description: null,
        siteName: 'YouTube',
        domain: 'youtu.be',
        layout: 'compact' as const,
        imageUrl: '/linkCard/diary/1/img/jpg/w120_h120_sq/a.jpg',
        imageWidth: 120,
        imageHeight: 120,
        fitSources: [],
    };
    const { container } = render(<YoutubeVideos videos={[video('aaaaaaaaaaa', { card })]} />);

    expect(screen.getByRole('button', { name: 'Open the YouTube video: A video title' })).toBeTruthy();
    expect(container.querySelector('img')?.getAttribute('src')).toBe('/linkCard/diary/1/img/jpg/w120_h120_sq/a.jpg');
});
