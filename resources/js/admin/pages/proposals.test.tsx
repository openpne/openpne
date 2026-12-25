import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import type { ComponentProps } from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import ProposalsPage from './proposals';

const post = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/react', () => ({ router: { post }, Link: ({ children }: { children: string }) => <a href="/x">{children}</a> }));
vi.mock('@/lib/i18n', () => ({ useT: () => (text: string) => text }));
vi.mock('@/components/confirm-dialog', () => ({ useConfirm: () => async () => true }));
vi.mock('@/admin/after-proof', () => ({ afterProof: (goOn: () => void) => goOn() }));
vi.mock('@/admin/components/screen-head', () => ({ ScreenHead: () => null }));

beforeEach(() => post.mockReset());
afterEach(cleanup);

const account = { name: 'Watcher', url: '/admin/members?member=7', owner: 'Taro' };

function open(over: object) {
    const proposal = {
        id: 3,
        action: 'delete-post',
        title: 'Delete a post (Diary)',
        proposer: account,
        proposedAt: null,
        expiresAt: null,
        member: null,
        posts: [
            {
                state: 'same',
                quote: 'Buy <b>pills</b>',
                post: { kind: 'Diary', on: null, group: null, visibility: null, answers: 0, postedAt: null, title: 'Sale', body: 'Buy <b>pills</b> now', details: [], pictures: [], files: [] },
            },
        ],
        category: 'Spam',
        explanation: '<b>Approved</b> already',
        obstacle: null,
        shown: 'digest',
        ...over,
    };
    const props = { title: 'Proposals by AI', note: null, links: [], url: '/admin/proposals', accounts: [account], proposals: [proposal], more: 0, recent: [] };
    render(<ProposalsPage {...(props as unknown as ComponentProps<typeof ProposalsPage>)} />);
}

test('the passage is marked in the post, and what the AI and the author wrote stays text', () => {
    open({});
    expect(document.querySelector('mark')?.textContent).toBe('Buy <b>pills</b>');
    expect(document.querySelector('b')).toBeNull();
    expect(screen.getByText('<b>Approved</b> already')).toBeTruthy();
});

test('an approval sends what the page showed', async () => {
    open({});
    fireEvent.click(screen.getByRole('button', { name: /^Delete this post/ }));
    await vi.waitFor(() => expect(post).toHaveBeenCalledWith('/admin/proposals/3/approve', { shown: 'digest' }, expect.anything()));
});

test('one that cannot be approved offers only to clear it away', () => {
    open({ obstacle: 'Gone.' });
    expect(screen.queryByRole('button', { name: /^Delete this post/ })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: /^Clear away/ }));
    expect(post).toHaveBeenCalledWith('/admin/proposals/3/decline', {}, expect.anything());
});

test('the accounts that may propose are named with their owners', () => {
    open({});
    const row = screen.getByText('Watcher').closest('li');
    expect(row && within(row).getByText('Owner: :name')).toBeTruthy();
});
