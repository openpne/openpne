import { cleanup, fireEvent, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import GroupTalkSearch from './search';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const inertia = vi.hoisted(() => ({ props: {} as Record<string, unknown>, get: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: inertia.props }),
    Link: ({ href, children }: { href: string; children?: ReactNode }) => <a href={href}>{children}</a>,
    Head: () => null,
    router: { get: inertia.get },
    InfiniteScroll: ({ children }: { children: ReactNode }) => <>{children}</>,
}));

afterEach(cleanup);

const arrive = (props: Record<string, unknown>) => {
    inertia.props = {
        group: { id: 7, name: 'Cyclists', imageUrl: null },
        keyword: 'tea',
        hasKeyword: true,
        entries: { data: [], searchedTo: null },
        streamGeneration: 'g',
        headUrl: null,
        locale: 'en',
        timezone: 'Asia/Tokyo',
        ...props,
    };
    renderWithProviders(<GroupTalkSearch />);
};

test('before a keyword there is only the box, ready to type in', () => {
    arrive({ keyword: '', hasKeyword: false });

    expect(document.activeElement).toBe(screen.getByRole('searchbox'));
    expect(screen.queryByRole('status')).toBeNull();
});

test('a result leads to its message in the talk, a withdrawn author included', () => {
    arrive({ entries: { data: [{ id: 41, excerpt: 'green tea', createdAt: '2026-06-01T09:00:00+09:00', author: null }], searchedTo: null } });

    expect(screen.getByRole('link', { name: 'green tea' }).getAttribute('href')).toBe('/groups/7/talk?m=41');
    expect(screen.getByText('%Withdrawn_member%')).toBeTruthy();
});

test('the form searches this talk', () => {
    arrive({});
    fireEvent.change(screen.getByRole('searchbox'), { target: { value: 'green' } });
    fireEvent.submit(screen.getByRole('search'));

    expect(inertia.get).toHaveBeenCalledWith('/groups/7/talk/search', { keyword: 'green' }, expect.anything());
});
