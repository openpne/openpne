import { act, cleanup, fireEvent, screen, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import GroupTalkIndex from './index';
import type { TalkRowReactions } from './message-row';
import type { TalkMessage } from './types';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';
import { offering } from '@/lib/test-reactions';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const message = (id: number): TalkMessage => ({
    id,
    cursor: String(id),
    body: `message ${id}`, sticker: null, stickerPicture: null,
    author: { id: 3, name: 'Rin', imageUrl: null, avatarColor: null, isAi: false },
    mentions: [],
    images: [],
    files: [],
    reactions: [],
    calendarEntry: null, todo: null, keptTopics: [], saved: false,
    inReplyTo: null,
    linkCard: null, linkCardControl: null, videos: [], poll: null, linkedPoll: null,
    createdAt: '2026-08-16T10:00:00+09:00',
    isOwn: false,
    editedAt: null, canEdit: false, canDelete: false,
});

const world = vi.hoisted(() => ({
    drawn: new Map<number, number>(),
    stream: {} as Record<string, unknown>,
    props: null as unknown,
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: world.props }),
    Link: ({ href, children }: { href: string; children?: ReactNode }) => <a href={href}>{children}</a>,
    Head: () => null,
}));

vi.mock('@/lib/chat/use-chat-stream', () => ({ useChatStream: () => world.stream }));
vi.mock('@/lib/chat/use-mark-read', () => ({ useMarkRead: () => {} }));
vi.mock('./composer', () => ({ TalkComposer: ({ replyTo }: { replyTo: TalkMessage | null }) => <p>answering {replyTo?.body ?? 'nobody'}</p> }));

vi.mock('./message-row', () => ({
    TalkMessageRow: ({ message: row, reactions, onReply }: { message: TalkMessage; reactions: TalkRowReactions; onReply: () => void }) => {
        world.drawn.set(row.id, (world.drawn.get(row.id) ?? 0) + 1);

        return (
            <li data-talk-message-id={row.id}>
                <button type="button" onClick={() => reactions.onToggle('👍', false)}>
                    react to {row.id}
                </button>
                <button type="button" onClick={onReply}>
                    reply to {row.id}
                </button>
            </li>
        );
    },
}));

const react = vi.fn((): Promise<void> => new Promise(() => {}));

beforeEach(() => {
    world.drawn.clear();
    react.mockClear();
    world.stream = {
        messages: [message(1), message(2), message(3)],
        window: { kind: 'latest' },
        generation: 0,
        hasOlder: false,
        loadingOlder: false,
        loadingNewer: false,
        react,
    };
    world.props = {
        auth: { user: { id: 1 } },
        enabledFeatures: { polls: true },
        group: { id: 9, name: 'Climbers' },
        page: {},
        anchor: null,
        canPost: true,
        isMember: true,
        talkUnreadSnapshot: null,
        reactionsVersion: 0,
        savedAsOf: 0,
        reactionVocabulary: offering('👍'),
        rowActionsHint: 'seen',
        locale: 'en',
        timezone: 'Asia/Tokyo',
    };
    vi.stubGlobal('scrollTo', vi.fn());
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

test('a page render that changes nothing about a row does not draw it again', () => {
    renderWithProviders(<GroupTalkIndex />);
    expect([...world.drawn.values()]).toEqual([1, 1, 1]);

    // Leaving the foot is page state: it raises the pill and is none of a row's business.
    vi.spyOn(document.documentElement, 'scrollHeight', 'get').mockReturnValue(5000);
    fireEvent.scroll(window);

    expect(screen.getByRole('button', { name: 'Jump to latest' })).toBeTruthy();
    expect([...world.drawn.values()]).toEqual([1, 1, 1]);
});

test('a tap on a row that was not drawn again still reaches the page as it now stands', () => {
    renderWithProviders(<GroupTalkIndex />);

    fireEvent.click(screen.getByRole('button', { name: 'react to 2' }));
    expect(react).toHaveBeenCalledTimes(1);
    expect(react).toHaveBeenCalledWith(2, '👍', 'add');
    // Only the tapped row carries the pending chip.
    expect([...world.drawn.values()]).toEqual([1, 2, 1]);

    // Row 1 still holds the handlers it was first drawn with; the page behind them now knows row
    // 2's tap is out, and a second one on it is refused rather than sent.
    fireEvent.click(screen.getByRole('button', { name: 'react to 1' }));
    fireEvent.click(screen.getByRole('button', { name: 'react to 2' }));
    expect(react.mock.calls).toEqual([
        [2, '👍', 'add'],
        [1, '👍', 'add'],
    ]);
});

test('a row that grows where it stands keeps a reader at the foot there, and leaves one reading back alone', () => {
    let height = 1000;
    vi.spyOn(document.documentElement, 'scrollHeight', 'get').mockImplementation(() => height);
    const { rerender } = renderWithProviders(<GroupTalkIndex />);
    const redraw = (newHeight: number) => {
        height = newHeight;
        world.stream = { ...world.stream, messages: [message(1), message(2), message(3)] };
        vi.mocked(window.scrollTo).mockClear();
        rerender(<GroupTalkIndex />);
    };

    redraw(1300);
    expect(window.scrollTo).toHaveBeenCalledWith({ top: 1300 - window.innerHeight });

    // Re-sent rows that moved nothing are not worth a scroll.
    redraw(1300);
    expect(window.scrollTo).not.toHaveBeenCalled();

    height = 5000;
    fireEvent.scroll(window);
    redraw(5300);
    expect(window.scrollTo).not.toHaveBeenCalled();
});

test('a poll that lands while older messages are loading does not spend the place held for them', async () => {
    vi.spyOn(document.documentElement, 'scrollHeight', 'get').mockReturnValue(5000);
    world.stream = { ...world.stream, hasOlder: true, loadOlder: vi.fn(async () => undefined) };
    const { rerender } = renderWithProviders(<GroupTalkIndex />);
    // Away from the foot, where nothing but the held place moves the page.
    fireEvent.scroll(window);
    fireEvent.click(screen.getByRole('button', { name: 'Load older messages' }));
    vi.mocked(window.scrollTo).mockClear();

    world.stream = { ...world.stream, messages: [message(1), message(2), message(3), message(4)] };
    rerender(<GroupTalkIndex />);
    expect(window.scrollTo).not.toHaveBeenCalled();

    world.stream = { ...world.stream, messages: [message(0), message(1), message(2), message(3), message(4)] };
    rerender(<GroupTalkIndex />);
    expect(window.scrollTo).toHaveBeenCalledTimes(1);
});

test('a staged reply shows its message as edited since, and as last seen once it is no longer on the page', () => {
    const { rerender } = renderWithProviders(<GroupTalkIndex />);
    fireEvent.click(screen.getByRole('button', { name: 'reply to 2' }));
    expect(screen.getByText('answering message 2')).toBeTruthy();

    world.stream = { ...world.stream, messages: [message(1), { ...message(2), body: 'reworded' }, message(3)] };
    rerender(<GroupTalkIndex />);
    expect(screen.getByText('answering reworded')).toBeTruthy();

    world.stream = { ...world.stream, messages: [message(8)] };
    rerender(<GroupTalkIndex />);
    expect(screen.getByText('answering reworded')).toBeTruthy();
});

test('older messages can be reached by their day, and a day on which nothing was said is told so', async () => {
    const openDay = vi.fn(async (_day: string, onMessage: (id: number) => void) => {
        onMessage(2);

        return true;
    });
    world.stream = { ...world.stream, hasOlder: true, openDay };
    renderWithProviders(<GroupTalkIndex />);
    const open = async (day: string) => {
        fireEvent.click(screen.getByRole('button', { name: 'Open the talk at a day' }));
        fireEvent.change(screen.getByLabelText('Date'), { target: { value: day } });
        fireEvent.click(screen.getByRole('button', { name: 'Open' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(openDay).toHaveBeenLastCalledWith(day, expect.anything());
    };

    await open('2026-08-16');
    expect(screen.queryByText(/Nothing was said/)).toBeNull();
    await open('2026-08-10');
    expect(screen.getByText(/This is what came next/)).toBeTruthy();
    await open('2026-08-20');
    // Message 2 is not the newest any more.
    expect(screen.queryByText(/Nothing was said/)).toBeNull();

    openDay.mockImplementation(async (_day, onMessage) => {
        onMessage(3);

        return true;
    });
    await open('2026-08-21');
    expect(screen.getByText(/This is the newest message/)).toBeTruthy();
});

test('a late answer for a day leaves the dialog opened since alone', async () => {
    let answer = () => {};
    const openDay = vi.fn(
        (_day: string, onMessage: (id: number) => void) =>
            new Promise<boolean>((resolve) => {
                answer = () => {
                    onMessage(2);
                    resolve(true);
                };
            }),
    );
    world.stream = { ...world.stream, hasOlder: true, openDay };
    renderWithProviders(<GroupTalkIndex />);
    fireEvent.click(screen.getByRole('button', { name: 'Open the talk at a day' }));
    fireEvent.change(screen.getByLabelText('Date'), { target: { value: '2026-08-16' } });
    fireEvent.click(screen.getByRole('button', { name: 'Open' }));
    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    fireEvent.click(screen.getByRole('button', { name: 'Open the talk at a day' }));

    await act(async () => answer());
    expect(screen.getByRole('dialog')).toBeTruthy();
});
