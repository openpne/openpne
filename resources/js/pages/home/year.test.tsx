import { cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';
import type { YearStory } from './types';
import HomeYear from './year';

const inertia = vi.hoisted(() => ({ page: { props: {} as Record<string, unknown>, url: '/home/2026' } }));

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@inertiajs/react', () => ({
    usePage: () => inertia.page,
    Head: () => null,
    Link: ({ href, children, className }: { href: string; children: ReactNode; className?: string }) => (
        <a href={href} className={className}>
            {children}
        </a>
    ),
}));

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

const story = (over: Partial<YearStory> = {}): YearStory => ({
    kind: 'diary',
    id: 7,
    href: '/diary/7',
    headline: 'By the lake',
    dek: '',
    author: null,
    group: null,
    createdAt: '2026-05-10T00:00:00Z',
    commentCount: 0,
    image: null,
    day: '2026-05-10',
    source: 'diary',
    leads: true,
    mayOmit: false,
    omitted: false,
    ...over,
});

function draw(over: Record<string, unknown> = {}) {
    inertia.page.props = {
        year: 2026,
        month: null,
        canPostToTimeline: true,
        counts: { diaries: 3, events: 0, talk: 0, newMembers: 1, newGroups: 0 },
        months: [{ month: 5, stories: [story()] }],
        locale: 'en',
        timezone: 'UTC',
        enabledFeatures: { diary: true, timeline: true },
        talkNavRooms: { rooms: [{ id: 4, name: 'Hikers', imageUrl: null, unread: 0, muted: false }], hasMore: false },
        ...over,
    };
    renderWithProviders(<HomeYear />);
}

test('thoughts on a month and on the year each go along with their own link', () => {
    draw();
    const [month, year] = screen.getAllByRole('button', { name: /Write your thoughts/ });

    fireEvent.click(month!);
    const hrefs = () => within(screen.getByRole('dialog')).getAllByRole('link').map((link) => link.getAttribute('href'));
    const may = encodeURIComponent('/home/2026?month=5');
    expect(hrefs()).toEqual([`/diary/new?quote=${may}`, `/timeline/new?quote=${may}`, `/groups/4/talk?quote=${may}`]);

    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    fireEvent.click(year!);
    expect(hrefs()[0]).toBe(`/diary/new?quote=${encodeURIComponent('/home/2026')}`);
});

test('a reader who may choose nothing is offered nothing to choose', () => {
    draw();

    expect(screen.queryByRole('button', { name: 'Choose which posts are here' })).toBeNull();
});

test('a post is taken off and put back, and a refusal leaves it as it was', async () => {
    const fetch = vi.fn().mockResolvedValue({ ok: true });
    vi.stubGlobal('fetch', fetch);
    draw({ months: [{ month: 5, stories: [story({ mayOmit: true }), story({ id: 8, href: '/diary/8' })] }] });

    fireEvent.click(screen.getByRole('button', { name: 'Choose which posts are here' }));
    const box = screen.getByRole<HTMLInputElement>('checkbox', { name: 'Have it on this page' });
    fireEvent.click(box);
    await waitFor(() => expect(box.checked).toBe(false));
    fireEvent.click(box);
    await waitFor(() => expect(box.checked).toBe(true));
    expect(fetch.mock.calls.map(([url]) => url)).toEqual(['/home/look-back/diary/7/omit', '/home/look-back/diary/7/restore']);

    fetch.mockResolvedValue({ ok: false });
    fireEvent.click(box);
    await screen.findByRole('alert');
    expect(box.checked).toBe(true);
});

test('a post taken off earlier is met while choosing alone, to be put back', () => {
    draw({
        months: [
            { month: 5, stories: [story({ mayOmit: true })] },
            { month: 6, stories: [story({ id: 9, href: '/diary/9', headline: 'In the rain', day: '2026-06-10', mayOmit: true, omitted: true })] },
        ],
    });
    expect(screen.queryByText('In the rain')).toBeNull();

    fireEvent.click(screen.getByRole('button', { name: 'Choose which posts are here' }));
    expect(screen.getByText('In the rain')).toBeTruthy();
    expect(screen.getAllByRole<HTMLInputElement>('checkbox', { name: 'Have it on this page' }).map((box) => box.checked)).toEqual([true, false]);
});

test('a timeline closed to new posts is not offered', () => {
    draw({ canPostToTimeline: false });
    fireEvent.click(screen.getAllByRole('button', { name: /Write your thoughts/ })[0]!);

    expect(within(screen.getByRole('dialog')).queryByRole('link', { name: /timeline/ })).toBeNull();
    expect(within(screen.getByRole('dialog')).getAllByRole('link')).toHaveLength(2);
});

const line = (id: number, text: string, before = false) => ({ id, text, before, author: { id, name: `Member ${id}`, imageUrl: null, avatarColor: null, isAi: false } });

test('a message stands between the one it answers and the answers to it', () => {
    draw({
        months: [{
            month: 5,
            stories: [story({ kind: 'talk', source: 'groupMessage', href: '/groups/4/talk?m=9', headline: 'I passed!', images: [], lines: [line(2, 'How was it?', true), line(3, 'Well done')] })],
        }],
    });
    const text = screen.getByRole('listitem').textContent ?? '';
    expect(text).toMatch(/Member 2 How was it\?.*I passed!.*Member 3 Well done/);
    expect(screen.getByRole('link', { name: 'I passed!' }).getAttribute('href')).toBe('/groups/4/talk?m=9');
});

test('pictures sent without a word keep a name for their link', () => {
    draw({ months: [{ month: 5, stories: [story({ kind: 'talk', source: 'groupMessage', headline: 'Image', wordless: true, images: [], lines: [] })] }] });
    expect(screen.getByRole('link', { name: 'Image' }).parentElement?.className).toContain('sr-only');
});
