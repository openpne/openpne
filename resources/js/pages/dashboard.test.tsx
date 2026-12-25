import { act, cleanup, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import Dashboard from './dashboard';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';
import type { AuthUser, FeatureKey } from '@/types';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const inertia = vi.hoisted(() => ({ page: {} as { component: string; url: string; props: Record<string, unknown> } }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => inertia.page,
    Link: ({ href, children, ...rest }: { href: string; children?: ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    Head: () => null,
    router: { visit: () => {} },
}));

afterEach(cleanup);

const allOn = Object.fromEntries(
    ['diary', 'directMessage', 'timeline', 'group', 'groupTopic', 'groupEvent', 'groupTalk', 'friend', 'mcp'].map((unit) => [unit, true]),
) as Record<FeatureKey, boolean>;

const user: AuthUser = { id: 1, name: 'Viewer', email: 'viewer@example.com', imageUrl: null, avatarColor: null, isAi: false };

const diary = {
    id: 7,
    title: 'Morning walk',
    label: 'Morning walk',
    excerpt: '',
    visibility: 'members',
    commentCount: 0,
    hasImages: false,
    thumbnails: [],
    author: { id: 3, name: 'Rin', imageUrl: null, avatarColor: null, isAi: false },
    createdAt: '2026-08-27T09:00:00+09:00',
};

const arrive = (props: Record<string, unknown>) => {
    inertia.page = {
        component: 'dashboard',
        url: '/dashboard',
        props: {
            auth: { user },
            enabledFeatures: allOn,
            announcements: { friendRequests: 0, unreadMessages: 0, groupApprovals: [], adminTransfers: [] },
            newcomer: false,
            friendDiaries: [],
            diaries: [],
            commentedDiaries: [],
            myDiaries: [],
            firstSteps: [],
            joinedEvents: [],
            groupActivity: [],
            timeline: [],
            notice: null,
            ...props,
        },
    };
    renderWithProviders(<Dashboard />);
};

const EMPTY = 'There are no new posts.';

test('a long-standing member with nothing in any section is told so', () => {
    arrive({});

    expect(screen.getByText(EMPTY)).toBeTruthy();
    expect(screen.queryByText('Search members')).toBeNull();
});

test('one section with rows is enough to drop the line', () => {
    arrive({ commentedDiaries: [diary] });

    expect(screen.queryByText(EMPTY)).toBeNull();
    expect(screen.getByText('Morning walk')).toBeTruthy();
});

test('a newcomer gets the welcome panel in place of the line', () => {
    arrive({ newcomer: true });

    expect(screen.queryByText(EMPTY)).toBeNull();
    expect(screen.getByText('Search members')).toBeTruthy();
});

test('the site notice opens the page', () => {
    arrive({ notice: { body: 'Hello', bodyHtml: '<p>Hello</p>' } });

    expect(screen.getByRole('region', { name: 'Notice from the site' }).textContent).toContain('Hello');
});

test('as the home the page carries its own h1, out of sight', () => {
    arrive({ modernHome: 'whats_new' });

    expect(screen.getByRole('heading', { level: 1, name: "What's new" }).className).toContain('sr-only');
});

test('reached from the nav, the page leaves the h1 to the frame', () => {
    arrive({ modernHome: 'issue' });

    expect(screen.queryByRole('heading', { level: 1 })).toBeNull();
});

test('the needs-action rows are named for assistive tech, with no heading on screen', () => {
    arrive({ announcements: { friendRequests: 1, unreadMessages: 0, groupApprovals: [], adminTransfers: [] } });

    const rows = screen.getByRole('region', { name: 'Notices' });
    expect(within(rows).getByRole('heading', { level: 2, name: 'Notices' }).className).toContain('sr-only');
    expect(within(rows).getByRole('link').getAttribute('href')).toBe('/friend/requests');
});

test("the member's own events are headed by their day, soonest first", () => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date('2026-08-28T03:00:00Z'));
    const event = (id: number, openDate: string, openTime: string | null = null) => ({
        id,
        name: `event ${id}`,
        group: { id: 5, name: 'Book club', imageUrl: null },
        openDate,
        openTime,
        participantCount: 1,
    });
    const joinedEvents = [event(61, '2026-08-28', '19:00'), event(62, '2026-08-29'), event(63, '2026-09-05')];

    try {
        arrive({ joinedEvents, locale: 'en', timezone: 'Asia/Tokyo' });
        const panel = screen.getByRole('link', { name: 'event 61' }).closest('ul') as HTMLElement;
        expect(screen.getByRole('heading', { name: 'Your upcoming events' })).toBeTruthy();
        expect(Array.from(panel.querySelectorAll('time')).map((time) => time.textContent)).toEqual(['Today 19:00 (Japan Standard Time)', 'Tomorrow', 'Sat, Sep 5']);
        expect(within(panel).getAllByRole('link').map((link) => link.getAttribute('href'))).toEqual(['/events/61', '/events/62', '/events/63']);
        cleanup();

        // Past midnight in Tokyo, still the 28th in UTC.
        vi.setSystemTime(new Date('2026-08-28T15:30:00Z'));
        arrive({ joinedEvents, locale: 'en', timezone: 'Asia/Tokyo' });
        expect(screen.queryByRole('link', { name: 'event 61' })).toBeNull();
        expect(screen.getByText('Today')).toBeTruthy();
    } finally {
        vi.useRealTimers();
    }
});

test('a new member is offered what is left to do in place of the welcome, and puts it away for good', () => {
    const fetch = vi.fn(() => Promise.resolve(new Response(null, { status: 204 })));
    vi.stubGlobal('fetch', fetch);
    arrive({ newcomer: true, firstSteps: ['picture', 'group'] });

    const card = screen.getByRole('link', { name: 'Choose a profile image' }).closest('ul') as HTMLElement;
    expect(within(card).getAllByRole('link').map((link) => link.getAttribute('href'))).toEqual(['/member/avatar', '/groups']);
    expect(screen.queryByText('Search members')).toBeNull();

    act(() => screen.getByRole('button', { name: 'Dismiss' }).click());

    expect(screen.queryByText('First steps')).toBeNull();
    expect(screen.queryByText('Search members')).toBeNull();
    expect(fetch).toHaveBeenCalledWith('/member/config/first-steps', expect.objectContaining({ method: 'POST' }));
    vi.unstubAllGlobals();

    cleanup();
    arrive({ newcomer: true });
    expect(screen.getByText('Search members')).toBeTruthy();
});
