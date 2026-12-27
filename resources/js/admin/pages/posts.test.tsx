import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import type { ComponentProps, ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import { TooltipProvider } from '@/components/ui/tooltip';
import PostsPage from './posts';

vi.mock('@/lib/i18n', () => ({ useT: () => (text: string) => text }));
vi.mock('@/components/confirm-dialog', () => ({ useConfirm: () => vi.fn() }));
vi.mock('@/components/page-tabs', () => ({ PageTabs: () => null }));
vi.mock('@/admin/components/screen-head', () => ({ ScreenHead: () => null }));
vi.mock('@/admin/components/data-list', () => ({
    DataList: ({ list, columns }: { list: { rows: object[] }; columns: { key: string; cell: (row: object) => ReactNode }[] }) =>
        list.rows.map((row) => columns.map((column) => <div key={column.key}>{column.cell(row)}</div>)),
}));

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function open(status: number) {
    const reload = vi.fn();
    vi.stubGlobal('location', { ...window.location, reload });
    vi.stubGlobal('fetch', vi.fn(async () => new Response('{}', { status })));
    const row = { id: 1, text: 'A day out', readUrl: '/admin/posts/diaries/1', member: null, createdAt: null, visibility: null };
    const props = { title: 'Posts', note: null, links: [], url: '/admin/posts', kind: 'diaries', kindLabel: 'Diaries', tabs: [], columns: ['text'], sortable: [], list: { rows: [row] } };
    render(<PostsPage {...(props as unknown as ComponentProps<typeof PostsPage>)} />, { wrapper: TooltipProvider });
    fireEvent.click(screen.getByRole('button', { name: 'A day out' }));

    return reload;
}

test.each([
    ['the sign-in', 401],
    ["the panel's entry", 403],
])('a post opened after %s has ended loads the page again, which leads to the password', async (_what, status) => {
    const reload = open(status);
    await waitFor(() => expect(reload).toHaveBeenCalledOnce());
    expect(screen.queryByText('Could not load. Try again.')).toBeNull();
});

test('a post that did not load says so and leaves the page as it is', async () => {
    const reload = open(500);
    await screen.findByText('Could not load. Try again.');
    expect(reload).not.toHaveBeenCalled();
});
