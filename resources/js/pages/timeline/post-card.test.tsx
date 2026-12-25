import { act, cleanup, fireEvent, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import { ConfirmDialogHost } from '@/components/confirm-dialog';
import { TimelinePostCard } from './post-card';
import { fakeT } from '@/lib/test-i18n';
import { installTapPutsAway } from '@/lib/tap-puts-away';
import { stubCoarsePointer } from '@/lib/test-pointer';
import { renderWithProviders } from '@/lib/test-render';
import type { TimelinePostEntry } from './types';
import { offering } from '@/lib/test-reactions';

const { inertiaPost } = vi.hoisted(() => ({ inertiaPost: vi.fn() }));

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { locale: 'en', timezone: 'Asia/Tokyo' } }),
    Link: ({ href, children, ...rest }: { href: string; children?: ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    progress: { start: () => {}, reveal: () => {}, finish: () => {} },
    router: { post: inertiaPost },
}));

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.unstubAllGlobals();
    delete (navigator as { clipboard?: unknown }).clipboard;
});

const post: TimelinePostEntry = {
    id: 7,
    body: 'a post',
    author: { id: 3, name: 'Rin', imageUrl: null, avatarColor: null, isAi: false },
    visibility: 'members',
    hasImages: false,
    replyCount: 0,
    images: [],
    files: [],
    mentions: [],
    tags: [],
    sticker: null, stickerPicture: null, linkCard: null, linkCardControl: null, videos: [], poll: null, linkedPoll: null,
    createdAt: '2026-09-19T10:00:00+09:00',
    reactions: [],
    editedAt: null, canEdit: false, canDelete: false,
};

const vocabulary = offering('\u{1F44D}', '\u{2764}\u{FE0F}');

test('a file attachment is a download row under the body', () => {
    renderWithProviders(
        <TimelinePostCard
            post={{ ...post, files: [{ id: 1, url: 'https://sns.test/file/tok', name: 'minutes.pdf', byteSize: 10, sizeLabel: '10 B', type: 'application/pdf' }] }}
            viewerId={1}
            reactions={{ chips: [], vocabulary, onToggle: vi.fn(), onShowReactors: vi.fn() }}
        />,
    );

    const link = screen.getByRole('link', { name: /minutes\.pdf/ });
    expect(link.getAttribute('href')).toBe('https://sns.test/file/tok');
});

test('a chip is its own toggle and says whether it is held', () => {
    const onToggle = vi.fn();
    const chips = [
        { emoji: '\u{1F44D}', count: 2, mine: true },
        { emoji: '\u{2764}\u{FE0F}', count: 1, mine: false },
    ];
    renderWithProviders(<TimelinePostCard post={post} viewerId={1} reactions={{ chips, vocabulary, onToggle, onShowReactors: vi.fn() }} />);

    const held = screen.getByRole('button', { pressed: true });
    const theirs = screen.getByRole('button', { pressed: false });
    expect(held.textContent).toContain('2');
    fireEvent.click(held);
    expect(onToggle).toHaveBeenCalledWith('\u{1F44D}', true);

    fireEvent.click(theirs);
    expect(onToggle).toHaveBeenCalledWith('\u{2764}\u{FE0F}', false);
});

test('the add button lives in the bar, joins the chips only once there are some, and delete is there only for who may', () => {
    const { container, rerender } = renderWithProviders(<TimelinePostCard post={post} viewerId={1} reactions={{ chips: [], vocabulary, onToggle: vi.fn(), onShowReactors: vi.fn(), reactorsUrl: '/x' }} />);

    expect(screen.getAllByRole('button', { name: 'Add a reaction' })).toHaveLength(1);
    expect(container.querySelector('[data-reactions]')).toBeNull();
    expect(screen.queryByRole('button', { name: 'Delete' })).toBeNull();

    rerender(<TimelinePostCard post={{ ...post, canDelete: true }} viewerId={3} reactions={{ chips: [{ emoji: '\u{1F44D}', count: 1, mine: false }], vocabulary, onToggle: vi.fn(), onShowReactors: vi.fn(), reactorsUrl: '/x' }} />);
    const adds = screen.getAllByRole('button', { name: 'Add a reaction' });
    expect(adds).toHaveLength(1);
    expect(adds[0]?.closest('[data-reactions]')).not.toBeNull();
    expect(screen.queryByRole('button', { name: 'See who reacted' })).toBeNull();
    const remove = screen.getByRole('button', { name: 'Delete' });
    expect(remove.textContent).toBe('');
    expect(remove.closest('.absolute')).not.toBeNull();
});

test('a reader who may not react and did not write the post has no bar at all', () => {
    const { container } = renderWithProviders(<TimelinePostCard post={post} viewerId={1} reactions={{ chips: [], vocabulary }} />);

    expect(container.querySelectorAll('button')).toHaveLength(0);
});

test('a row with nothing the sheet could offer is not pressed, even with a page ready to open one', () => {
    vi.useFakeTimers();
    stubCoarsePointer();
    // A post always has an address, so without a clipboard to copy it to the sheet has nothing left.
    Object.defineProperty(navigator, 'clipboard', { value: undefined, configurable: true });
    const onOpenActions = vi.fn();
    renderWithProviders(<TimelinePostCard post={{ ...post, body: '   ' }} viewerId={1} reactions={{ chips: [], vocabulary }} onOpenActions={onOpenActions} />);
    const row = screen.getByRole('listitem');

    fireEvent.pointerDown(row, { pointerType: 'touch', isPrimary: true, clientX: 10, clientY: 10 });
    act(() => {
        vi.advanceTimersByTime(600);
    });
    expect(onOpenActions).not.toHaveBeenCalled();
});

test('deleting asks first, and says when the post is another member\'s', async () => {
    const notice = 'As an administrator, you are deleting what Rin wrote.';
    const deletable = { ...post, canDelete: true };
    const ask = (viewerId: number) => {
        renderWithProviders(
            <>
                <TimelinePostCard post={deletable} viewerId={viewerId} reactions={{ chips: [], vocabulary }} />
                <ConfirmDialogHost />
            </>,
        );
        fireEvent.click(screen.getByRole('button', { name: 'Delete' }));
    };

    ask(post.author.id);
    expect(await screen.findByRole('alertdialog')).toBeTruthy();
    expect(screen.queryByText(notice)).toBeNull();

    cleanup();
    ask(post.author.id + 1);
    const dialog = await screen.findByRole('alertdialog');
    expect(screen.getByText(notice)).toBeTruthy();
    expect(inertiaPost).not.toHaveBeenCalled();
    await act(async () => {
        fireEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));
    });
    expect(inertiaPost).toHaveBeenCalledWith('/timeline/delete/7');
});

test('under a finger the row opens the post, and what answers a press by itself does not', () => {
    stubCoarsePointer();
    const opened = vi.fn((event: Event) => event.preventDefault());
    renderWithProviders(<TimelinePostCard post={{ ...post, replyCount: 2 }} viewerId={1} reactions={{ chips: [{ emoji: '\u{1F44D}', count: 1, mine: false }], vocabulary, onToggle: vi.fn() }} />);
    const detail = screen.getByRole('link', { name: /2 replies/ });
    expect(detail.getAttribute('href')).toBe('/timeline/7');
    detail.addEventListener('click', opened);

    fireEvent.click(screen.getByText('a post'));
    expect(opened).toHaveBeenCalledTimes(1);

    screen.getByRole('link', { name: /Rin/ }).addEventListener('click', (event) => event.preventDefault());
    fireEvent.click(screen.getByText('Rin'));
    fireEvent.click(screen.getByRole('button', { pressed: false }));
    expect(opened).toHaveBeenCalledTimes(1);
});

test('with a cursor a click on the words of a row opens nothing', () => {
    stubCoarsePointer(false);
    const opened = vi.fn((event: Event) => event.preventDefault());
    renderWithProviders(<TimelinePostCard post={post} viewerId={1} reactions={{ chips: [], vocabulary }} />);
    screen.getAllByRole('link').forEach((link) => link.addEventListener('click', opened));
    fireEvent.click(screen.getByText('a post'));
    expect(opened).not.toHaveBeenCalled();
});

test('a tap that puts an open menu away does not open the post under it, and the next one does', async () => {
    stubCoarsePointer();
    const uninstall = installTapPutsAway();
    const opened = vi.fn((event: Event) => event.preventDefault());
    renderWithProviders(
        <>
            <button type="button" aria-expanded>
                Menu
            </button>
            <TimelinePostCard post={post} viewerId={1} reactions={{ chips: [], vocabulary }} />
        </>,
    );
    screen.getAllByRole('link').forEach((link) => link.addEventListener('click', opened));
    const words = screen.getByText('a post');

    fireEvent.pointerDown(document.documentElement);
    screen.getByRole('button', { name: 'Menu' }).setAttribute('aria-expanded', 'false');
    fireEvent.click(words);
    expect(opened).not.toHaveBeenCalled();

    await new Promise((done) => setTimeout(done));
    fireEvent.pointerDown(words);
    fireEvent.click(words);
    expect(opened).toHaveBeenCalledTimes(1);
    uninstall();
});
