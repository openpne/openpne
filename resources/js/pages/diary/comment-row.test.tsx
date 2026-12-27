import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import { DiaryCommentRow } from './comment-row';
import { fakeT } from '@/lib/test-i18n';
import { stubCoarsePointer } from '@/lib/test-pointer';
import { renderWithProviders } from '@/lib/test-render';
import type { DiaryComment } from './types';
import { offering } from '@/lib/test-reactions';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { locale: 'en', timezone: 'Asia/Tokyo' } }),
    Link: ({ href, children, ...rest }: { href: string; children?: ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
}));

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

const comment: DiaryComment = {
    id: 7,
    number: 2,
    body: 'Thanks for writing this',
    images: [],
    files: [],
    sticker: null, stickerPicture: null, linkCard: null, linkCardControl: null, videos: [], poll: null, linkedPoll: null,
    author: { id: 3, name: 'Rin', imageUrl: null, avatarColor: null, isAi: false },
    createdAt: '2026-09-19T10:00:00+09:00',
    deletable: false,
    reactions: [{ emoji: '\u{1F44D}', count: 1, mine: false }],
};

test('a member sees the chips under the body with a way to add one', () => {
    renderWithProviders(<DiaryCommentRow comment={comment} onDelete={vi.fn()} reactions={{ chips: comment.reactions, vocabulary: offering('\u{1F44D}'), onToggle: vi.fn(), onShowReactors: vi.fn() }} />);

    // At the end of the chips alone; the bar offers it only on a row with none.
    expect(screen.getAllByRole('button', { name: 'Add a reaction' })).toHaveLength(1);
    expect(screen.getByRole('button', { name: /1/ })).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'See who reacted' })).toBeNull();
});

test('a guest on a web-public entry sees the counts and nothing to press', () => {
    renderWithProviders(<DiaryCommentRow comment={comment} onDelete={vi.fn()} reactions={{ chips: comment.reactions, vocabulary: offering('\u{1F44D}') }} />);

    expect(screen.getByText('1')).toBeTruthy();
    expect(screen.queryAllByRole('button')).toHaveLength(0);
});

test('a row not linking its author names them as text', () => {
    renderWithProviders(<DiaryCommentRow comment={comment} linkAuthor={false} onDelete={vi.fn()} reactions={{ chips: [], vocabulary: offering('\u{1F44D}') }} />);

    expect(screen.getByText('Rin').closest('a')).toBeNull();
    expect(screen.queryAllByRole('link')).toHaveLength(0);
});

test('only a deletable comment offers the delete control, as an icon in the bar rather than a link in the flow', () => {
    renderWithProviders(<DiaryCommentRow comment={{ ...comment, deletable: true }} onDelete={vi.fn()} reactions={{ chips: [], vocabulary: offering('\u{1F44D}'), onToggle: vi.fn() }} />);

    const remove = screen.getByRole('button', { name: 'Delete' });
    expect(remove.textContent).toBe('');
    expect(remove.closest('.absolute')).not.toBeNull();
    expect(screen.getAllByRole('button', { name: 'Add a reaction' })).toHaveLength(1);
});

test('a finger held on the row hands the row to the page; a press on a chip does not', () => {
    vi.useFakeTimers();
    stubCoarsePointer();
    const onOpenActions = vi.fn();
    const onShowReactors = vi.fn();
    renderWithProviders(<DiaryCommentRow comment={comment} onDelete={vi.fn()} reactions={{ chips: comment.reactions, vocabulary: offering('\u{1F44D}'), onToggle: vi.fn(), onShowReactors, reactorsUrl: '/x' }} onOpenActions={onOpenActions} />);
    const row = screen.getByRole('listitem');

    fireEvent.pointerDown(screen.getByRole('button', { name: /1/ }), { pointerType: 'touch', isPrimary: true, clientX: 10, clientY: 10 });
    act(() => {
        vi.advanceTimersByTime(600);
    });
    expect(onShowReactors).toHaveBeenCalledWith('\u{1F44D}');
    expect(onOpenActions).not.toHaveBeenCalled();

    fireEvent.pointerDown(row, { pointerType: 'touch', isPrimary: true, clientX: 10, clientY: 10 });
    act(() => {
        vi.advanceTimersByTime(600);
    });
    expect(onOpenActions).toHaveBeenCalledWith(row);
});

test('the release of a press held well past the window loses its click, wherever the lift was seen', () => {
    vi.useFakeTimers();
    stubCoarsePointer();
    const clock = vi.spyOn(performance, 'now').mockReturnValue(1000);
    renderWithProviders(<DiaryCommentRow comment={comment} onDelete={vi.fn()} reactions={{ chips: comment.reactions, vocabulary: offering('\u{1F44D}') }} onOpenActions={vi.fn()} />);
    const row = screen.getByRole('listitem');

    fireEvent.pointerDown(row, { pointerType: 'touch', isPrimary: true, pointerId: 7, clientX: 10, clientY: 10 });
    act(() => {
        vi.advanceTimersByTime(2000);
    });
    clock.mockReturnValue(3000);
    fireEvent.pointerUp(document.body, { pointerId: 7 });
    expect(fireEvent.click(row, { detail: 1 })).toBe(false);
    clock.mockRestore();
});

test('a keyboard click right after the lift, or a second finger lifting first, is not the release', () => {
    vi.useFakeTimers();
    stubCoarsePointer();
    const clock = vi.spyOn(performance, 'now').mockReturnValue(1000);
    renderWithProviders(<DiaryCommentRow comment={comment} onDelete={vi.fn()} reactions={{ chips: comment.reactions, vocabulary: offering('\u{1F44D}') }} onOpenActions={vi.fn()} />);
    const row = screen.getByRole('listitem');

    fireEvent.pointerDown(row, { pointerType: 'touch', isPrimary: true, pointerId: 7, clientX: 10, clientY: 10 });
    act(() => {
        vi.advanceTimersByTime(600);
    });
    fireEvent.pointerUp(document.body, { pointerId: 9 });
    expect(fireEvent.click(row, { detail: 1 })).toBe(true);

    fireEvent.pointerDown(row, { pointerType: 'touch', isPrimary: true, pointerId: 10, clientX: 10, clientY: 10 });
    act(() => {
        vi.advanceTimersByTime(600);
    });
    fireEvent.pointerUp(document.body, { pointerId: 10 });
    expect(fireEvent.click(row, { detail: 0 })).toBe(true);
    expect(fireEvent.click(row, { detail: 1 })).toBe(false);
    clock.mockRestore();
});

test('a chip tapped right after the row\'s press keeps its toggle: the row swallows only its own release', () => {
    vi.useFakeTimers();
    stubCoarsePointer();
    const clock = vi.spyOn(performance, 'now').mockReturnValue(1000);
    const onToggle = vi.fn();
    renderWithProviders(<DiaryCommentRow comment={comment} onDelete={vi.fn()} reactions={{ chips: comment.reactions, vocabulary: offering('\u{1F44D}'), onToggle, onShowReactors: vi.fn(), reactorsUrl: '/x' }} onOpenActions={vi.fn()} />);
    const row = screen.getByRole('listitem');
    const chip = screen.getByRole('button', { name: /1/ });

    fireEvent.pointerDown(row, { pointerType: 'touch', isPrimary: true, pointerId: 7, clientX: 10, clientY: 10 });
    act(() => {
        vi.advanceTimersByTime(600);
    });
    // The sheet took the lift and its click, so nothing of the release reaches the row.
    fireEvent.pointerUp(document.body, { pointerId: 7 });

    clock.mockReturnValue(1200);
    fireEvent.pointerDown(chip, { pointerType: 'touch', isPrimary: true, pointerId: 8, clientX: 10, clientY: 10 });
    fireEvent.pointerUp(chip, { pointerId: 8 });
    expect(fireEvent.click(chip, { detail: 1 })).toBe(true);
    expect(onToggle).toHaveBeenCalledWith('\u{1F44D}', false);
    clock.mockRestore();
});
