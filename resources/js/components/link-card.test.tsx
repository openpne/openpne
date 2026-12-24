// @vitest-environment-options { "url": "https://sns.example.test/diary/9" }
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { HERO_SIZES } from './image-grid';
import { LinkCard, type LinkCardData } from './link-card';
import { TooltipProvider } from '@/components/ui/tooltip';
import { fakeT } from '@/lib/test-i18n';

// useT reads the Inertia page for its term map, which a component test has no page to give it.
vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@inertiajs/react', () => ({ router: { visit: () => undefined } }));

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

const base: LinkCardData = {
    url: 'https://www.example.com/article',
    title: 'A title from the page',
    description: 'What the page says it is about.',
    siteName: 'Example',
    domain: 'example.com',
    layout: 'compact',
    imageUrl: '/linkCard/diary/1/img/png/w120_h120_sq/a.png',
    imageWidth: 120,
    imageHeight: 120,
    fitSources: [],
};

const wide: LinkCardData = {
    ...base,
    layout: 'wide',
    imageWidth: 1200,
    imageHeight: 630,
    fitSources: [
        { url: '/linkCard/diary/1/img/png/w320_h320/a.png', box: 320 },
        { url: '/linkCard/diary/1/img/png/w640_h640/a.png', box: 640 },
        { url: '/linkCard/diary/1/img/png/w1200_h1200/a.png', box: 1200 },
    ],
};

/** The card's own parts in the order they are drawn, ignoring how they are nested. */
function order(container: HTMLElement): string[] {
    return [...container.querySelectorAll('img, p')].map((node) => (node.tagName === 'IMG' ? 'image' : (node.textContent ?? '')));
}

test('the wide shape reads host, title, description, then the picture', () => {
    const { container } = render(<LinkCard control={null} card={wide} />);

    expect(order(container)).toEqual(['example.com', 'A title from the page', 'What the page says it is about.', 'image']);
});

test('the compact shape puts the picture beside the words, host first among them', () => {
    const { container } = render(<LinkCard control={null} card={base} />);

    expect(order(container)).toEqual(['image', 'example.com', 'A title from the page', 'What the page says it is about.']);
});

test('the host is drawn before the title, which is the part that can claim anything', () => {
    // Both shapes, because the reason is about trust rather than layout.
    for (const card of [base, wide]) {
        cleanup();
        const { container } = render(<LinkCard control={null} card={card} />);
        const text = [...container.querySelectorAll('p')].map((p) => p.textContent);

        expect(text.indexOf('example.com')).toBeLessThan(text.indexOf('A title from the page'));
    }
});

test('the wide picture offers every rung, with the widths it will really be served at', () => {
    const { container } = render(<LinkCard control={null} card={wide} />);
    const image = container.querySelector('img');

    // 1200x630 fits a 320 box at 320 and a 640 box at 640, and the 1200 box cannot enlarge it past
    // its own width — the descriptors are the real widths, not the boxes asked for.
    expect(image?.getAttribute('srcset')).toBe(
        '/linkCard/diary/1/img/png/w320_h320/a.png 320w, /linkCard/diary/1/img/png/w640_h640/a.png 640w, /linkCard/diary/1/img/png/w1200_h1200/a.png 1200w',
    );
});

test("a wide picture is held to the box a member's own picture gets in a comment or a chat row", () => {
    // The formula the image grid's `boxed` hero writes, with the banner ratio in place of the
    // picture's own: the column, the box (24rem by 20rem) and the source's size — so a 300px picture
    // is never enlarged either.
    const { container } = render(<LinkCard control={null} card={{ ...wide, imageWidth: 300, imageHeight: 200 }} />);
    const image = container.querySelector('img');

    expect(image?.style.getPropertyValue('--picture-max-w')).toBe('min(100%, 24rem, 300px, calc(20rem * (1.91)))');
    expect(image?.className).toContain('aspect-(--picture-ratio) max-w-(--picture-max-w)');
    expect(image?.getAttribute('sizes')).toBe(HERO_SIZES.boxed);
});

test('the wide picture sits in with the words rather than bleeding to the frame', () => {
    // Narrower than the card on any desktop column, so where it sits is a decision: with the words.
    const { container } = render(<LinkCard control={null} card={wide} />);

    expect(container.querySelector('img')?.parentElement).toBe(screen.getByText('A title from the page').parentElement);
});

test('the compact picture stretches to the height of the words, so nothing is left under it', () => {
    const { container } = render(<LinkCard control={null} card={base} />);

    // The mechanism, not the symptom: a fixed square would leave the gap the stretch removes.
    expect(container.querySelector('img')?.className).toContain('self-stretch');
    expect(container.querySelector('img')?.className).not.toContain('size-24');
});

test('a card carries no width of its own, so it is as wide as the words it belongs to', () => {
    // The regression this catches is a cap coming back: one did, and left a 384px card under 550px
    // of message text with its title wrapping inside the narrower box.
    for (const card of [wide, base]) {
        cleanup();
        const { container } = render(<LinkCard control={null} card={card} />);

        expect(container.querySelector('a')?.className).not.toMatch(/\bmax-w-/);
        expect(container.querySelector('a')?.className).not.toMatch(/\bw-\[/);
    }
});

test('a wide card with no ladder falls back to the shape that has a picture to draw', () => {
    // The server ships the ladder with the shape, so this is defence against a payload that lost one
    // half — never a blank space where the picture was.
    const { container } = render(<LinkCard control={null} card={{ ...wide, fitSources: [] }} />);

    expect(order(container)[0]).toBe('image');
    expect(screen.getByText('A title from the page')).toBeTruthy();
});

test('no card draws nothing', () => {
    const { container } = render(<LinkCard control={null} card={null} />);

    expect(container.innerHTML).toBe('');
});

test('a card of another site opens a new tab and says so, in both shapes', () => {
    for (const card of [base, wide]) {
        cleanup();
        render(<LinkCard control={null} card={card} />);
        const link = screen.getByRole('link');

        expect(link.getAttribute('target')).toBe('_blank');
        expect(link.getAttribute('rel')).toBe('noopener noreferrer nofollow');
        expect(link.querySelector('.sr-only')?.getAttribute('data-new-tab-notice')).toBe('Opens in a new tab');
    }
});

test('a card of one of this site\'s own pages opens in place', () => {
    render(<LinkCard control={null} card={{ ...base, url: 'https://sns.example.test/diary/1', domain: 'sns.example.test' }} />);
    const link = screen.getByRole('link');

    expect(link.getAttribute('target')).toBeNull();
    expect(link.getAttribute('href')).toBe('/diary/1');
    expect(link.querySelector('.sr-only')).toBeNull();
});

const control = { url: '/linkCardVisibility/diary/1', link: base.url, hidden: false };
const answers = (ok: boolean, body: object = {}) => {
    const fetched = vi.fn<(url: string, init: RequestInit) => Promise<object>>(() => Promise.resolve({ ok, json: () => Promise.resolve(body) }));
    vi.stubGlobal('fetch', fetched);

    return fetched;
};
const press = (name: string) => act(async () => { fireEvent.click(screen.getByRole('button', { name })); });

test('only the author has a button, and it stands outside the link', () => {
    const { rerender } = render(<LinkCard control={null} card={base} />, { wrapper: TooltipProvider });
    expect(screen.queryByRole('button')).toBeNull();

    rerender(<LinkCard control={control} card={base} />);
    expect(screen.getByRole('button', { name: 'Hide link preview' }).closest('a')).toBeNull();
});

test('taking the card off leaves the way back in its place, with the focus on it, and back again', async () => {
    const fetched = answers(true, { linkCard: null, linkCardControl: { ...control, hidden: true } });
    render(<LinkCard control={control} card={base} />, { wrapper: TooltipProvider });

    await press('Hide link preview');
    expect(JSON.parse(fetched.mock.calls[0]![1].body as string)).toEqual({ hidden: true, link: base.url });
    expect(screen.queryByRole('link')).toBeNull();
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Show link preview' }));

    answers(true, { linkCard: base, linkCardControl: control });
    await press('Show link preview');
    expect(screen.getByRole('link')).toBeTruthy();
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Hide link preview' }));
});

test('a refusal keeps the card and says so', async () => {
    answers(false);
    render(<LinkCard control={control} card={base} />, { wrapper: TooltipProvider });

    await press('Hide link preview');
    expect(screen.getByRole('link')).toBeTruthy();
    expect(screen.getByRole('alert').textContent).toBe('Could not save. Try again.');
});

test('the card of a link put in since is drawn, whatever was answered about the one before', async () => {
    answers(true, { linkCard: null, linkCardControl: { ...control, hidden: true } });
    const { rerender } = render(<LinkCard control={control} card={base} />, { wrapper: TooltipProvider });
    await press('Hide link preview');

    rerender(<LinkCard control={{ ...control }} card={{ ...base }} />);
    expect(screen.queryByRole('link')).toBeNull();

    rerender(<LinkCard control={{ ...control, link: 'https://www.example.com/other' }} card={{ ...base, url: 'https://www.example.com/other' }} />);
    expect(screen.getByRole('link')).toBeTruthy();
});

test('a key held down presses once', () => {
    render(<LinkCard control={control} card={base} />, { wrapper: TooltipProvider });
    const button = screen.getByRole('button', { name: 'Hide link preview' });

    // fireEvent answers false for an event whose default was prevented.
    expect(fireEvent.keyDown(button, { key: 'Enter' })).toBe(true);
    expect(fireEvent.keyDown(button, { key: 'Enter', repeat: true })).toBe(false);
});
