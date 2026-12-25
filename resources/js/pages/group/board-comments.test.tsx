import { act, cleanup, fireEvent, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import { BoardComments } from './board-comments';
import { ConfirmDialogHost } from '@/components/confirm-dialog';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';
import type { TopicThread } from '@/pages/community/types';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const inertia = vi.hoisted(() => ({ post: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ component: 'x', url: '/x', props: { auth: { user: { id: 3 } }, rowActionsHint: 'dismissed', locale: 'en', timezone: 'Asia/Tokyo' } }),
    Link: ({ href, children }: { href: string; children?: ReactNode }) => <a href={href}>{children}</a>,
    router: { visit: () => {}, post: inertia.post },
}));

afterEach(() => {
    cleanup();
    inertia.post.mockReset();
});

const comment = { id: 21, number: 1, body: 'a comment', images: [], files: [], sticker: null, stickerPicture: null, linkCard: null, linkCardControl: null, videos: [], poll: null, linkedPoll: null, author: { id: 3, name: 'Rin', imageUrl: null, avatarColor: null, isAi: false }, createdAt: '2026-09-19T10:05:00+09:00', deletable: true, reactions: [] };

const endpoints = { add: () => '', remove: () => '', reactors: () => '' };

function commentsPage(board: '/topics' | '/events', pages: Partial<TopicThread> = {}, sending = false) {
    const thread: TopicThread = { comments: [comment], total: 1, page: 1, lastPage: 1, ascending: false, hasOlder: false, hasNewer: false, olderPage: null, newerPage: null, ...pages };

    return (
        <>
            <BoardComments rows={{ current: null }} board={board} postId={11} thread={thread} canComment sending={sending} reactionEndpoints={endpoints} reactionVocabulary={[]} renderGeneration="g1">
                <p>the form</p>
            </BoardComments>
            <ConfirmDialogHost />
        </>
    );
}

const renderComments = (...page: Parameters<typeof commentsPage>) => renderWithProviders(commentsPage(...page));

const hrefOf = (name: string) => screen.getByRole('link', { name }).getAttribute('href');

test('the pager keeps the order it is in, and leaves both defaults out of the address', () => {
    renderComments('/topics', { page: 2, lastPage: 3, hasOlder: true, olderPage: 3, hasNewer: true, newerPage: 1 });

    expect(hrefOf('Older')).toBe('/topics/11?page=3');
    expect(hrefOf('Newer')).toBe('/topics/11');
    expect(hrefOf('View Oldest First')).toBe('/topics/11?order=asc');

    cleanup();
    renderComments('/events', { page: 2, lastPage: 3, ascending: true, hasOlder: true, olderPage: 1, hasNewer: true, newerPage: 3 });

    expect(hrefOf('Older')).toBe('/events/11?order=asc');
    expect(hrefOf('Newer')).toBe('/events/11?order=asc&page=3');
    expect(hrefOf('View Latest')).toBe('/events/11');
});

test('one page of comments has no pager', () => {
    renderComments('/topics');

    expect(screen.queryByRole('link', { name: 'View Oldest First' })).toBeNull();
});

test.each(['/topics', '/events'] as const)('a comment under %s is deleted on its own address, once confirmed', async (board) => {
    renderComments(board);

    await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Delete' })); });
    expect(inertia.post).not.toHaveBeenCalled();

    await act(async () => { fireEvent.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Delete' })); });
    expect(inertia.post).toHaveBeenCalledWith(`${board}/comments/21/delete`, {}, { preserveScroll: true, async: false, showProgress: true });
});

test('a deletion goes beside a comment on its way, whose answer it would drop', async () => {
    renderComments('/topics', {}, true);

    await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Delete' })); });
    await act(async () => { fireEvent.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Delete' })); });
    expect(inertia.post).toHaveBeenCalledWith('/topics/comments/21/delete', {}, expect.objectContaining({ async: true }));
});
