import { act, cleanup, fireEvent, screen, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import SavedMessages from './saved';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

const page = vi.hoisted(() => ({ props: null as unknown }));

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: page.props, url: '/groups/saved' }),
    Link: ({ href, children }: { href: string; children?: ReactNode }) => <a href={href}>{children}</a>,
    Head: () => null,
    InfiniteScroll: ({ children }: { children?: ReactNode }) => <>{children}</>,
}));

const propsOf = (memberId: number, savedAsOf = 1000) => ({
    auth: { user: { id: memberId } },
    locale: 'en',
    timezone: 'Asia/Tokyo',
    messages: { data: [{ id: 5, excerpt: 'At nine, at the gate', createdAt: '2026-08-16T10:00:00+09:00', author: null, group: { id: 9, name: 'Climbers' } }] },
    savedAsOf,
    streamGeneration: 'a',
});
const show = (props: object) => {
    cleanup();
    page.props = props;
    renderWithProviders(<SavedMessages />);
};
const takeOut = () => screen.queryByRole('button', { name: 'Take out of Read later' });
const putBack = () => screen.queryByRole('button', { name: 'Put back in Read later' });

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

test('one taken out can be put back, and is still out when Back restores the page, but not on a page read later', async () => {
    const fetch = vi.fn<typeof globalThis.fetch>(async () => new Response('{"at":2000}', { status: 200 }));
    vi.stubGlobal('fetch', fetch);
    show(propsOf(1));

    expect(screen.getByRole('link', { name: 'At nine, at the gate' }).getAttribute('href')).toBe('/groups/9/talk?m=5');
    fireEvent.click(takeOut()!);
    // A second press waits for the first one's answer.
    fireEvent.click(putBack()!);
    expect(fetch.mock.calls.map(([url]) => url)).toEqual(['/groups/9/talk/messages/5/save/delete']);
    await act(async () => {});

    show(propsOf(1));
    expect(putBack()).toBeTruthy();
    // Put back on another device meanwhile.
    show(propsOf(1, 3000));
    expect(takeOut()).toBeTruthy();
    show(propsOf(2));
    expect(takeOut()).toBeTruthy();

    show(propsOf(1));
    fireEvent.click(putBack()!);
    expect(fetch.mock.calls.at(-1)?.[0]).toBe('/groups/9/talk/messages/5/save');
    expect(takeOut()).toBeTruthy();
    await act(async () => {});
});

test('a press whose answer is lost shows what the page was read with', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => Promise.reject(new TypeError('Failed to fetch'))));
    show(propsOf(3));

    fireEvent.click(takeOut()!);
    expect(putBack()).toBeTruthy();
    await waitFor(() => expect(takeOut()).toBeTruthy());
});
