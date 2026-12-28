import { cleanup, fireEvent, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import SearchIndex from './index';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const inertia = vi.hoisted(() => ({ props: {} as Record<string, unknown>, get: vi.fn(), hasMore: false }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: inertia.props, scrollProps: new Proxy({}, { get: () => ({}) }) }),
    Link: ({ href, children }: { href: string; children?: ReactNode }) => <a href={href}>{children}</a>,
    Head: () => null,
    router: { get: inertia.get },
    InfiniteScroll: ({ children, next }: { children: ReactNode; next: (slot: object) => ReactNode }) => (
        <>
            {children}
            {next({ fetch: () => {}, loading: false, hasMore: inertia.hasMore })}
        </>
    ),
}));

afterEach(cleanup);

const group = { id: 5, name: 'Tea club', description: '', memberCount: 1, imageUrl: null, category: null };

const arrive = (props: Record<string, unknown>, hasMore = false) => {
    inertia.hasMore = hasMore;
    inertia.props = {
        kind: 'group',
        keyword: 'tea',
        hasKeyword: true,
        entries: { data: [], searchedTo: null },
        streamGeneration: 'g',
        headUrl: null,
        foundIn: [],
        locale: 'en',
        timezone: 'Asia/Tokyo',
        ...props,
    };
    renderWithProviders(<SearchIndex />);
};

test('before a keyword there is only the form', () => {
    arrive({ keyword: '', hasKeyword: false });

    expect(screen.getByRole('searchbox')).toBeTruthy();
    expect(screen.queryByRole('status')).toBeNull();
});

test('nothing in the whole kind is said as such, with nothing to press', () => {
    arrive({});

    expect(screen.getByText('Nothing in %Communities% matched "tea".')).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Search older entries' })).toBeNull();
});

test('nothing so far says how far back it looked and offers to go on', () => {
    arrive({ entries: { data: [], searchedTo: '2025-12-17' } }, true);

    expect(screen.getByRole('status').textContent).toContain('December 17, 2025');
    expect(screen.queryByText(/matched "tea"/)).toBeNull();
    expect(screen.getByText('The tabs above search other kinds of posts.')).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Search older entries' })).toBeTruthy();
});

test.each([
    ['diary', 'Comments are not searched.'],
    ['timeline', 'Replies are not searched.'],
])('nothing in the %s says what was not looked at and where else to look', (kind, unread) => {
    arrive({ kind });

    expect(screen.getByText(`${unread} The tabs above search other kinds of posts.`)).toBeTruthy();
});

test('a full page offers more rows', () => {
    arrive({ entries: { data: [group], searchedTo: null } }, true);

    expect(screen.getByRole('link', { name: 'Tea club' })).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Load more' })).toBeTruthy();
});

test('the form searches the kind it stands in', () => {
    arrive({});
    fireEvent.change(screen.getByRole('searchbox'), { target: { value: 'green' } });
    fireEvent.submit(screen.getByRole('search'));

    expect(inertia.get).toHaveBeenCalledWith('/search/group', { keyword: 'green' }, expect.anything());
});

test('a talk result says whose words and which group, and opens the talk on its message', () => {
    const message = { id: 41, excerpt: 'green tea', createdAt: '2026-06-01T09:00:00+09:00', author: null, group: { id: 7, name: 'Cyclists' } };
    arrive({ kind: 'talk', entries: { data: [message], searchedTo: null } });

    expect(screen.getByRole('link', { name: 'green tea' }).getAttribute('href')).toBe('/groups/7/talk?m=41');
    expect(screen.getByText('Cyclists')).toBeTruthy();
    expect(screen.getByText('%Withdrawn_member%')).toBeTruthy();
});

test('a message result opens the conversation it is in, and one of the reader’s own says so', () => {
    const rin = { id: 9, name: 'Rin', imageUrl: null, avatarColor: null, isAi: false };
    const at = '2026-06-01T09:00:00+09:00';
    arrive({
        kind: 'message',
        entries: {
            data: [
                { id: 1, excerpt: 'my tea', createdAt: at, isOwn: true, counterpart: rin },
                { id: 2, excerpt: 'their tea', createdAt: at, isOwn: false, counterpart: null },
            ],
            searchedTo: null,
        },
    });

    expect(screen.getByRole('link', { name: 'my tea' }).getAttribute('href')).toBe('/messages/9?m=1');
    expect(screen.getByRole('link', { name: 'their tea' }).getAttribute('href')).toBe('/messages/withdrawn?m=2');
    expect(screen.getAllByText('Sent by you')).toHaveLength(1);
});

test('nothing in one kind names the others that have something, with the keyword', () => {
    arrive({ kind: 'diary', keyword: 'Wi-Fi & tea', foundIn: ['talk', 'member'] });

    const href = (name: string) => screen.getByRole('link', { name }).getAttribute('href');
    expect(screen.getByText('Found elsewhere')).toBeTruthy();
    expect(href('Talk')).toBe('/search/talk?keyword=Wi-Fi%20%26%20tea');
    expect(href('Members')).toBe('/member/search?name=Wi-Fi%20%26%20tea');
});

test('a calendar entry says its day and its rhythm, and opens the calendar on that day', () => {
    const entry = { id: 3, title: 'Tea', day: '2027-06-23', time: '10:00', start: '2026-01-07', repeats: 'week', place: 'Hall', excerpt: null, group: { id: 7, name: 'Cyclists', imageUrl: null } };
    arrive({ kind: 'calendar', entries: { data: [entry], searchedTo: null } });

    expect(screen.getByRole('link', { name: 'Tea' }).getAttribute('href')).toBe('/groups/7/calendar?day=2027-06-23');
    expect(screen.getByText(/June 23, 2027/).textContent).toContain('10:00');
    expect(screen.getByText(/Every week on Wednesday/).textContent).toContain('June 23, 2027');
    expect(screen.getByText('Hall')).toBeTruthy();
});
