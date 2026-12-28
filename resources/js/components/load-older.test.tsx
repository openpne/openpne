import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { type ReactNode, useEffect } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import { LoadBothWays, LoadOlder } from './load-older';
import { fakeT } from '@/lib/test-i18n';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

interface Slot {
    fetch: () => void;
    loading: boolean;
    failed?: boolean;
    hasMore: boolean;
}

const scroll = vi.hoisted(() => ({
    slot: { fetch: () => {}, loading: false, hasMore: true } as Slot,
    props: {} as Record<string, unknown>,
    mounts: 0, known: true,
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ scrollProps: scroll.known ? new Proxy({}, { get: () => ({}) }) : undefined }),
    InfiniteScroll: ({ children, previous, next, ...rest }: { children: ReactNode; previous?: (slot: Slot) => ReactNode; next: (slot: Slot) => ReactNode }) => {
        scroll.props = rest;
        useEffect(() => {
            scroll.mounts += 1;
        }, []);
        return (
            <div>
                {previous?.(scroll.slot)}
                {children}
                {next(scroll.slot)}
            </div>
        );
    },
}));

afterEach(cleanup);

test('a page shown again before its answer has its rows alone', () => {
    scroll.known = false;
    render(
        <LoadOlder data="posts" generation="g1">
            <p>first post</p>
        </LoadOlder>,
    );
    scroll.known = true;

    expect(screen.getByText('first post')).toBeDefined();
    expect(screen.queryByRole('button')).toBeNull();
});

test('the list is manual, older-only and leaves the URL alone', () => {
    scroll.slot = { fetch: () => {}, loading: false, hasMore: true };
    render(
        <LoadOlder data="posts" generation="g1">
            rows
        </LoadOlder>,
    );

    expect(scroll.props).toMatchObject({ data: 'posts', manual: true, onlyNext: true, preserveUrl: true });
});

test('the button asks for the older page and stays focusable while it loads', () => {
    const fetch = vi.fn();
    scroll.slot = { fetch, loading: false, hasMore: true };
    render(
        <LoadOlder data="posts" generation="g1">
            rows
        </LoadOlder>,
    );

    fireEvent.click(screen.getByRole('button', { name: 'Load more' }));

    expect(fetch).toHaveBeenCalledOnce();

    cleanup();
    scroll.slot = { fetch, loading: true, hasMore: true };
    render(
        <LoadOlder data="posts" generation="g1">
            rows
        </LoadOlder>,
    );
    const busy = screen.getByRole('button', { name: 'Loading…' });
    fireEvent.click(busy);

    expect(busy.getAttribute('aria-busy')).toBe('true');
    expect((busy as HTMLButtonElement).disabled).toBe(false);
    expect(fetch).toHaveBeenCalledOnce();
});

test('a page that did not come is told beside the button, which stays to be pressed again', () => {
    scroll.slot = { fetch: () => {}, loading: false, failed: true, hasMore: true };
    render(
        <LoadOlder data="posts" generation="g1">
            rows
        </LoadOlder>,
    );

    expect(screen.getByRole('alert').textContent).toBe('Could not load. Try again.');
    expect(screen.getByRole('button', { name: 'Load more' })).toBeTruthy();
});

test('a list that fits its first page shows neither a button nor an end line', () => {
    scroll.slot = { fetch: () => {}, loading: false, hasMore: false };
    render(
        <LoadOlder data="posts" generation="g1">
            rows
        </LoadOlder>,
    );

    expect(screen.queryByRole('button')).toBeNull();
    expect(screen.queryByRole('status')).toBeNull();
    expect(screen.getByText('rows')).toBeTruthy();
});

test('an exhausted stream says so where the button was and takes the focus there', () => {
    scroll.slot = { fetch: () => {}, loading: false, hasMore: true };
    const view = render(
        <LoadOlder data="posts" generation="g1">
            rows
        </LoadOlder>,
    );
    screen.getByRole('button', { name: 'Load more' }).focus();

    scroll.slot = { fetch: () => {}, loading: false, hasMore: false };
    view.rerender(
        <LoadOlder data="posts" generation="g1">
            rows
        </LoadOlder>,
    );

    expect(screen.queryByRole('button')).toBeNull();
    expect(screen.getByRole('status').textContent).toBe('No older posts.');
    expect(document.activeElement).toBe(screen.getByRole('status'));
});

test('a stream can name what ran out in its own words', () => {
    scroll.slot = { fetch: () => {}, loading: false, hasMore: true };
    const view = render(
        <LoadOlder data="diaries" generation="g1" end="No older diaries.">
            rows
        </LoadOlder>,
    );
    scroll.slot = { fetch: () => {}, loading: false, hasMore: false };
    view.rerender(
        <LoadOlder data="diaries" generation="g1" end="No older diaries.">
            rows
        </LoadOlder>,
    );

    expect(screen.getByRole('status').textContent).toBe('No older diaries.');
});

test('a new generation remounts the list, an unchanged one does not', () => {
    scroll.slot = { fetch: () => {}, loading: false, hasMore: true };
    scroll.mounts = 0;
    const view = render(
        <LoadOlder data="posts" generation="g1">
            rows
        </LoadOlder>,
    );
    view.rerender(
        <LoadOlder data="posts" generation="g1">
            rows
        </LoadOlder>,
    );
    expect(scroll.mounts).toBe(1);

    view.rerender(
        <LoadOlder data="posts" generation="g2">
            rows
        </LoadOlder>,
    );
    expect(scroll.mounts).toBe(2);
});

test('a list read both ways has a control at each end, and is told which element holds its rows', () => {
    scroll.slot = { fetch: () => {}, loading: false, hasMore: true };
    const items = { current: null };
    const { container } = render(
        <LoadBothWays data="replies" generation="g1" items={items} earlier={{ label: 'Earlier', end: 'No earlier' }} later={{ label: 'Later', end: 'No later' }}>
            rows
        </LoadBothWays>,
    );

    expect(container.textContent).toBe('EarlierrowsLater');
    expect(scroll.props).toMatchObject({ data: 'replies', manual: true, preserveUrl: true, itemsElement: items });
    expect(scroll.props).not.toHaveProperty('onlyNext');
});

test('either end of a list read both ways says that its page did not come', () => {
    scroll.slot = { fetch: () => {}, loading: false, failed: true, hasMore: true };
    const { container } = render(
        <LoadBothWays data="replies" generation="g1" items={{ current: null }} earlier={{ label: 'Earlier', end: 'No earlier' }} later={{ label: 'Later', end: 'No later' }}>
            rows
        </LoadBothWays>,
    );

    expect(container.textContent).toBe('EarlierCould not load. Try again.rowsLaterCould not load. Try again.');
});

const seek = (slot: Partial<Slot>, found: number, view?: ReturnType<typeof render>, cursor: unknown = {}) => {
    scroll.slot = { fetch: () => {}, loading: false, hasMore: true, ...slot };
    const list = (
        <LoadOlder data="entries" generation="g1" seek={{ found, cursor }}>
            rows
        </LoadOlder>
    );
    view?.rerender(list);
    return view ?? render(list);
};

test('one press goes on past loads that bring no row, and stops at the first that does', () => {
    const fetch = vi.fn();
    const view = seek({ fetch }, 0);
    expect(screen.queryByRole('button', { name: 'Stop' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Load more' }));
    expect(fetch).toHaveBeenCalledTimes(1);

    seek({ fetch, loading: true }, 0, view);
    seek({ fetch }, 0, view);
    expect(fetch).toHaveBeenCalledTimes(2);

    seek({ fetch, loading: true }, 0, view);
    seek({ fetch }, 1, view);
    expect(fetch).toHaveBeenCalledTimes(2);
    expect(screen.getByRole('button', { name: 'Load more' })).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Stop' })).toBeNull();
});

test('Stop ends it after the load under way, and gives the focus back', () => {
    const fetch = vi.fn();
    const view = seek({ fetch }, 0);
    fireEvent.click(screen.getByRole('button', { name: 'Load more' }));
    seek({ fetch, loading: true }, 0, view);
    fireEvent.click(screen.getByRole('button', { name: 'Stop' }));
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Loading…' }));

    seek({ fetch }, 0, view);
    expect(fetch).toHaveBeenCalledOnce();
    expect(screen.getByRole('button', { name: 'Load more' })).toBeTruthy();
});

test.each([
    ['a load that did not come', { failed: true }],
    ['the end', { hasMore: false }],
])('%s ends it', (_, slot) => {
    const fetch = vi.fn();
    const view = seek({ fetch }, 0);
    fireEvent.click(screen.getByRole('button', { name: 'Load more' }));
    seek({ fetch, loading: true }, 0, view);
    seek({ fetch, ...slot }, 0, view);

    expect(fetch).toHaveBeenCalledOnce();
    expect(screen.queryByRole('button', { name: 'Stop' })).toBeNull();
});

test('Stop hands its focus on when the search ends by itself', () => {
    const view = seek({}, 0);
    fireEvent.click(screen.getByRole('button', { name: 'Load more' }));
    seek({ loading: true }, 0, view);
    screen.getByRole('button', { name: 'Stop' }).focus();
    seek({}, 1, view);

    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Load more' }));
});

test('an answer that brought no page, as after an update of the site, reloads instead of asking again', () => {
    const reload = vi.fn();
    vi.stubGlobal('location', { ...window.location, reload });
    const fetch = vi.fn();
    const view = seek({ fetch }, 0, undefined, 'a');
    fireEvent.click(screen.getByRole('button', { name: 'Load more' }));
    seek({ fetch, loading: true }, 0, view, 'a');
    seek({ fetch }, 0, view, 'a');

    expect(reload).toHaveBeenCalledOnce();
    expect(fetch).toHaveBeenCalledOnce();
    vi.unstubAllGlobals();
});

test('a stream whose load always brings rows asks once a press', () => {
    const fetch = vi.fn();
    scroll.slot = { fetch, loading: false, hasMore: true };
    const list = (
        <LoadOlder data="posts" generation="g1">
            rows
        </LoadOlder>
    );
    const view = render(list);
    fireEvent.click(screen.getByRole('button', { name: 'Load more' }));
    scroll.slot = { fetch, loading: true, hasMore: true };
    view.rerender(<LoadOlder data="posts" generation="g1">rows</LoadOlder>);
    expect(screen.queryByRole('button', { name: 'Stop' })).toBeNull();
    scroll.slot = { fetch, loading: false, hasMore: true };
    view.rerender(<LoadOlder data="posts" generation="g1">rows</LoadOlder>);

    expect(fetch).toHaveBeenCalledOnce();
});
