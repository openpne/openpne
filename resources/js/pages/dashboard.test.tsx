import { act, cleanup, fireEvent, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import Dashboard from './dashboard';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';
import type { AuthUser, FeatureKey } from '@/types';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const inertia = vi.hoisted(() => ({ page: {} as { component: string; url: string; props: Record<string, unknown> } }));

const post = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/react', () => ({
    usePage: () => inertia.page,
    Link: ({ href, children, ...rest }: { href: string; children?: ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    Head: () => null,
    router: { visit: () => {}, post },
}));

afterEach(cleanup);

const allOn = Object.fromEntries(
    ['diary', 'directMessage', 'timeline', 'group', 'groupTopic', 'groupEvent', 'groupTalk', 'friend', 'mcp', 'polls'].map((unit) => [unit, true]),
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
            announcements: { friendRequests: 0, unreadMessages: 0, groupApprovals: [], adminTransfers: [], polls: [], morePolls: 0 },
            newcomer: false,
            friendDiaries: [],
            diaries: [],
            commentedDiaries: [],
            myDiaries: [],
            firstSteps: [],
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

const nothing = { friendRequests: 0, unreadMessages: 0, groupApprovals: [], adminTransfers: [], polls: [], morePolls: 0 };
const WAITING = 'Waiting for your answer';

test('unread messages wait for no answer, and are named for assistive tech alone', () => {
    arrive({ announcements: { ...nothing, unreadMessages: 1 } });

    const rows = screen.getByRole('region', { name: 'Notices' });
    expect(within(rows).getByRole('heading', { level: 2, name: 'Notices' }).className).toContain('sr-only');
    expect(within(rows).getByRole('link').getAttribute('href')).toBe('/messages');
    expect(screen.queryByText(WAITING)).toBeNull();
});

const poll = { id: 4, question: 'Which day?', groupName: 'Walkers', closesAt: '2026-08-29T21:00:00+09:00', url: '/events/9#poll-4' };

test('requests and polls that wait for the member stand together under a heading', () => {
    arrive({ announcements: { ...nothing, friendRequests: 1, polls: [poll], morePolls: 1 } });

    expect(screen.getByRole('heading', { level: 2, name: WAITING })).toBeTruthy();
    expect(screen.getByText(/Poll in Walkers, until/)).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Which day?' }).getAttribute('href')).toBe('/events/9#poll-4');
    expect(screen.getByText('1 more poll to answer')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Leave this poll unanswered', description: 'Which day?' }));
    expect(post).toHaveBeenLastCalledWith('/polls/4/pass', {}, expect.anything());
    expect(screen.queryByRole('region', { name: 'Notices' })).toBeNull();
});

test('no polls are listed where they are switched off', () => {
    arrive({ announcements: { ...nothing, polls: [poll] }, enabledFeatures: { ...allOn, polls: false } });

    expect(screen.queryByText(WAITING)).toBeNull();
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
