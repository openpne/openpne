import { act, cleanup, fireEvent, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import { TalkMessageRow, type TalkRowCalendar, type TalkRowTodo } from './message-row';
import { fakeT } from '@/lib/test-i18n';
import { stubCoarsePointer } from '@/lib/test-pointer';
import { renderWithProviders } from '@/lib/test-render';
import type { TalkMessage } from './types';
import { offering } from '@/lib/test-reactions';

// useT reads the Inertia page for its term map, which a component test has no page to give it.
vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

vi.mock('@inertiajs/react', () => ({
    // The row's timestamps are formatted in the site's clock and locale, which live in shared props.
    usePage: () => ({ props: { locale: 'en', timezone: 'Asia/Tokyo' } }),
    Link: ({ href, children, ...rest }: { href: string; children?: ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
}));

afterEach(cleanup);
// Fake timers must not outlive a failing assertion in the tests that arm them.
afterEach(() => vi.useRealTimers());
// Likewise the clipboard: vitest shares the environment across a file, so a shadow left in place
// would be what every later test in it sees.
afterEach(() => delete (navigator as { clipboard?: unknown }).clipboard);

const message: TalkMessage = {
    id: 7,
    cursor: '7',
    body: 'Bring the good rope', sticker: null, stickerPicture: null,
    author: { id: 3, name: 'Rin', imageUrl: null, avatarColor: null, isAi: false },
    mentions: [],
    images: [],
    files: [],
    reactions: [],
    calendarEntry: null, todo: null, keptTopics: [], saved: false,
    inReplyTo: null,
    linkCard: null, linkCardControl: null, videos: [], poll: null, linkedPoll: null,
    createdAt: '2026-08-16T10:00:00+09:00',
    isOwn: true,
    editedAt: null, canEdit: false, canDelete: true,
};

function renderRow(
    over: Partial<TalkMessage> = {},
    props: { calendar?: TalkRowCalendar; todo?: TalkRowTodo; canReply?: boolean; onReply?: () => void; onJumpToReply?: (parent: { id: number; cursor: string }) => void; onOpenActions?: (row: HTMLElement) => void; saved?: boolean; onToggleSaved?: () => void } = {},
) {
    return renderWithProviders(
        <div role="list">
            <TalkMessageRow
                groupId={7}
                saved={props.saved ?? false}
                onToggleSaved={props.onToggleSaved ?? vi.fn()}
                calendar={props.calendar ?? null}
                todo={props.todo ?? null}
                message={{ ...message, ...over }}
                onEdit={vi.fn()}
                onDelete={vi.fn()}
                onOpenActions={props.onOpenActions ?? vi.fn()}
                onReply={props.onReply ?? vi.fn()}
                onJumpToReply={props.onJumpToReply ?? vi.fn()}
                canReply={props.canReply ?? true}
                reactions={{ chips: [], vocabulary: offering('👍'), canReact: true, onToggle: vi.fn(), onShowReactors: vi.fn(), reactorsUrl: '/groups/1/talk/messages/7/reactions' }}
            />
        </div>,
    );
}

/** A row with nothing a press could open — no react, reply, delete, chip, clipboard, or words to select. */
function renderInertRow(onOpenActions: (row: HTMLElement) => void = vi.fn()) {
    return renderWithProviders(
        <div role="list">
            <TalkMessageRow groupId={7} saved={false} onToggleSaved={vi.fn()} calendar={null} todo={null}
                message={{ ...message, body: '', canDelete: false }}
                onEdit={vi.fn()}
                onDelete={vi.fn()}
                onOpenActions={onOpenActions}
                onReply={vi.fn()}
                onJumpToReply={vi.fn()}
                canReply={false}
                reactions={{ chips: [], vocabulary: offering('\u{1F44D}'), canReact: false, onToggle: vi.fn(), onShowReactors: vi.fn(), reactorsUrl: '/groups/1/talk/messages/7/reactions' }}
            />
        </div>,
    );
}

test('a press opens the sheet for a reader who can only put the message aside', () => {
    vi.useFakeTimers();
    stubCoarsePointer();
    clipboard(null);
    const onOpenActions = vi.fn();
    renderInertRow(onOpenActions);

    press(document.querySelector('[data-talk-message-id]')!);

    expect(onOpenActions).toHaveBeenCalledOnce();
});

test('a message put aside says so and leads to the list, and its bar takes it out', () => {
    const onToggleSaved = vi.fn();
    renderRow({}, { saved: true, onToggleSaved });

    expect(screen.getByRole('link', { name: 'Read later' }).getAttribute('href')).toBe('/groups/saved');
    fireEvent.click(screen.getByRole('button', { name: 'Take out of Read later' }));
    expect(onToggleSaved).toHaveBeenCalledOnce();
});

test('a press on a row with something to open raises the sheet and hands over the row', () => {
    vi.useFakeTimers();
    stubCoarsePointer();
    const onOpenActions = vi.fn();
    renderRow({}, { onOpenActions });

    const row = document.querySelector('[data-talk-message-id]')!;
    press(row);

    expect(onOpenActions).toHaveBeenCalledWith(row);
});

test('where the primary pointer is a cursor, a finger on the row presses nothing', () => {
    vi.useFakeTimers();
    stubCoarsePointer(false);
    const onOpenActions = vi.fn();
    renderRow({}, { onOpenActions });

    press(document.querySelector('[data-talk-message-id]')!);

    expect(onOpenActions).not.toHaveBeenCalled();
});

/** A finger held still for longer than the hold — the whole of what makes a press a press. */
function press(row: Element) {
    fireEvent.pointerDown(row, { pointerType: 'touch', isPrimary: true, clientX: 10, clientY: 10 });
    act(() => {
        vi.advanceTimersByTime(600);
    });
}

/** The live reference a reply draws above its header, distinct from the row's own author and body. */
const liveReply = {
    deleted: false as const,
    id: 3,
    cursor: 'c3',
    author: { id: 5, name: 'Mei', imageUrl: null, avatarColor: null, isAi: false },
    excerpt: 'the plan we discussed',
    thumbnailUrl: null as string | null,
};

/** What a screen shows of them is CSS a component test never loads, so this asserts only that the
 *  names exist to be reached at all. */
test.each([false, true])('a row (grouped: %s) offers reacting, replying and deleting by name', (grouped) => {
    renderWithProviders(
        <div role="list">
            <TalkMessageRow groupId={7} saved={false} onToggleSaved={vi.fn()} calendar={null} todo={null}
                message={message}
                onEdit={vi.fn()}
                onDelete={vi.fn()}
                onOpenActions={vi.fn()}
                onReply={vi.fn()}
                onJumpToReply={vi.fn()}
                canReply={true}
                grouped={grouped}
                reactions={{ chips: [], vocabulary: offering('👍'), canReact: true, onToggle: vi.fn(), onShowReactors: vi.fn(), reactorsUrl: '/groups/1/talk/messages/7/reactions' }}
            />
        </div>,
    );

    // The head of the vocabulary is in the row itself for a mouse, and by name only behind the picker the button opens.
    expect(screen.queryByRole('button', { name: '👍' })).toBeNull();
    expect(screen.getByRole('button', { name: '👍', hidden: true }).tabIndex).toBe(-1);
    // The Tab key stops at the row's controls once, and the arrows go on from there.
    const add = screen.getByRole('button', { name: 'Add a reaction' });
    const stops = within(screen.getByRole('toolbar')).getAllByRole('button').filter((button) => button.tabIndex === 0);
    expect(stops).toEqual([add]);
    fireEvent.keyDown(add, { key: 'ArrowRight' });
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Reply' }));
    expect(screen.getByRole('button', { name: 'Reply' })).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Delete message' })).toBeTruthy();
});

test('an empty vocabulary (reactions switched off) takes the reaction controls out of a row its reader may post in', () => {
    const { container } = renderWithProviders(
        <div role="list">
            <TalkMessageRow groupId={7} saved={false} onToggleSaved={vi.fn()} calendar={null} todo={null}
                message={message}
                onEdit={vi.fn()}
                onDelete={vi.fn()}
                onOpenActions={vi.fn()}
                onReply={vi.fn()}
                onJumpToReply={vi.fn()}
                canReply={true}
                reactions={{ chips: [], vocabulary: [], canReact: true, onToggle: vi.fn(), onShowReactors: vi.fn(), reactorsUrl: '/groups/1/talk/messages/7/reactions' }}
            />
        </div>,
    );

    expect(screen.queryByRole('button', { name: '👍' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Add a reaction' })).toBeNull();
    expect(container.querySelector('.pointer-coarse\\:hidden')).toBeNull();
    expect(screen.getByRole('button', { name: 'Reply' })).toBeTruthy();
});

test('a reply draws its reference above the row: the parent author, the excerpt, and a live jump', () => {
    const onJumpToReply = vi.fn();
    renderRow({ inReplyTo: liveReply }, { onJumpToReply });

    // The parent author and its excerpt read as context — distinct from the row's own author (Rin) and body.
    expect(screen.getByText('Mei')).toBeTruthy();
    expect(screen.getByText('the plan we discussed')).toBeTruthy();

    // The matcher is a predicate because the who-and-what has to be in the accessible name, not a
    // bare "go to".
    const jump = screen.getByRole('button', {
        name: (name: string) => name.includes('Go to the replied message') && name.includes('Mei') && name.includes('the plan we discussed'),
    });
    fireEvent.click(jump);
    expect(onJumpToReply.mock.calls).toEqual([[{ id: 3, cursor: 'c3' }]]);
});

test('a reply to a withdrawn author names them with the established label', () => {
    renderRow({ inReplyTo: { ...liveReply, author: null } });

    // The label is in the button's accessible name, and the row's own author (Rin) is present, so it
    // can only come from the reference.
    expect(screen.getByRole('button', { name: (name: string) => name.includes('%Withdrawn_member%') })).toBeTruthy();
    expect(screen.getByText('%Withdrawn_member%')).toBeTruthy();
});

test('the reference shows the parent thumbnail when it has one, and none when it does not', () => {
    const withThumb = renderRow({ inReplyTo: { ...liveReply, thumbnailUrl: 'https://sns.test/thumb.jpg' } });
    expect(withThumb.container.querySelector('img[src="https://sns.test/thumb.jpg"]')).not.toBeNull();

    cleanup();
    const withoutThumb = renderRow({ inReplyTo: { ...liveReply, thumbnailUrl: null } });
    expect(withoutThumb.container.querySelector('img[src="https://sns.test/thumb.jpg"]')).toBeNull();
});

test('a reply to a deleted parent reads as deleted and is not a jump', () => {
    renderRow({ inReplyTo: { deleted: true } });

    expect(screen.getByText('Deleted message')).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Go to the replied message' })).toBeNull();
});

test('a reader who may not post is offered no reply control', () => {
    renderRow({}, { canReply: false });

    expect(screen.queryByRole('button', { name: 'Reply' })).toBeNull();
});

test('the row carries the time alone, beside the author rather than at the far edge', () => {
    const { container } = renderRow();

    const stamp = container.querySelector('time');
    expect(stamp?.textContent).toBe('10:00');
    expect(stamp?.getAttribute('datetime')).toBe('2026-08-16T10:00:00+09:00');
    expect(stamp?.className).not.toContain('ml-auto');
});

test('a folded row keeps its time in the gutter, spoken as well as drawn', () => {
    const { container } = renderWithProviders(
        <div role="list">
            <TalkMessageRow groupId={7} saved={false} onToggleSaved={vi.fn()} calendar={null} todo={null}
                message={message}
                onEdit={vi.fn()}
                onDelete={vi.fn()}
                onOpenActions={vi.fn()}
                onReply={vi.fn()}
                onJumpToReply={vi.fn()}
                canReply={true}
                grouped
                reactions={{ chips: [], vocabulary: offering('👍'), canReact: true, onToggle: vi.fn(), onShowReactors: vi.fn(), reactorsUrl: '/groups/1/talk/messages/7/reactions' }}
            />
        </div>,
    );

    // Counted rather than located: a selector down the row's boxes resolves to the gutter only by
    // today's order of children, and the companion test below asserts an absence.
    const stamps = [...container.querySelectorAll('time')];
    // Two lanes, one minute: what a cursor reveals, and what a screen reader is told instead.
    // The drawn one is generated content, which a copy across rows leaves out.
    expect(stamps.map((stamp) => stamp.textContent)).toEqual(['', '10:00']);
    expect(stamps[0]?.dataset.text).toBe('10:00');
    // Whether the drawn one is visible is the hover rule, which a component test never loads; that it
    // is hidden from the spoken lane is here.
    expect(stamps.filter((stamp) => stamp.closest('[aria-hidden]') !== null)).toHaveLength(1);
    expect(stamps.filter((stamp) => stamp.closest('.sr-only') !== null)).toHaveLength(1);
});

test('a row that draws its author draws no gutter time: it already shows one beside the name', () => {
    const { container } = renderRow();

    // Counting is what makes this fail if a stamp appears rather than if a selector stops finding
    // one.
    const stamps = [...container.querySelectorAll('time')];
    expect(stamps).toHaveLength(1);
    expect(stamps[0]?.closest('[aria-hidden]')).toBeNull();
});

test('a message whose body holds a link draws the card under the words', () => {
    const { container } = renderRow({
        body: 'Look at https://example.com/a',
        linkCard: {
            url: 'https://example.com/a',
            title: 'A title from the page',
            description: 'What the page says it is about.',
            siteName: 'Example',
            domain: 'example.com',
            layout: 'compact',
            imageUrl: null,
            imageWidth: null,
            imageHeight: null,
            fitSources: [],
        },
    });

    // The body keeps its own link, so the card is the second way to the same page.
    expect(container.querySelectorAll('a[href="https://example.com/a"]').length).toBe(2);

    const card = screen.getByText('A title from the page').closest('a');
    expect(card).not.toBeNull();
    expect(card?.textContent).toContain('example.com');
    expect(card?.className).not.toMatch(/\bmax-w-/);
});

test('a message with no card leaves the body link standing alone', () => {
    const { container } = renderRow({ body: 'Look at https://example.com/a', linkCard: null });

    expect(container.querySelectorAll('a[href="https://example.com/a"]').length).toBe(1);
});

/**
 * What the row asks the platform for — absent stands for a site served over plain http, which has no
 * Clipboard API at all. happy-dom answers from a prototype getter, so this shadows it with an own
 * property and the afterEach above deletes that back off.
 */
function clipboard(writeText: ((text: string) => Promise<void>) | null) {
    Object.defineProperty(navigator, 'clipboard', { value: writeText === null ? undefined : { writeText }, configurable: true });
}

test('the actions bar copies the message link in one click', () => {
    const writeText = vi.fn(() => Promise.resolve());
    clipboard(writeText);
    window.history.replaceState(null, '', '/groups/3/talk');
    renderRow();

    fireEvent.click(screen.getByRole('button', { name: 'Copy link' }));

    expect(writeText).toHaveBeenCalledWith(`${window.location.origin}/groups/3/talk?m=7`);
    window.history.replaceState(null, '', '/');
});

test('no clipboard leaves the bar without a link button', () => {
    clipboard(null);
    renderRow();

    expect(screen.queryByRole('button', { name: 'Copy link' })).toBeNull();
});

test('a completed copy answers with a check and a spoken line, then offers again', async () => {
    vi.useFakeTimers();
    const writeText = vi.fn(() => Promise.resolve());
    clipboard(writeText);
    window.history.replaceState(null, '', '/groups/3/talk');
    renderRow();

    fireEvent.click(screen.getByRole('button', { name: 'Copy link' }));
    await act(async () => {
        await Promise.resolve();
    });

    // Spoken on completion, not on the click: the acknowledgement claims the write happened.
    expect(screen.getByText('Link copied.')).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Copy link' }).getAttribute('data-ack')).toBe('copied');

    act(() => {
        vi.advanceTimersByTime(1600);
    });
    expect(screen.queryByText('Link copied.')).toBeNull();
    expect(screen.getByRole('button', { name: 'Copy link' }).getAttribute('data-ack')).toBeNull();
    window.history.replaceState(null, '', '/');
});

test('a refused copy says so rather than letting the old clipboard read as success', async () => {
    const writeText = vi.fn(() => Promise.reject(new Error('denied')));
    clipboard(writeText);
    renderRow();

    fireEvent.click(screen.getByRole('button', { name: 'Copy link' }));
    await act(async () => {
        await Promise.resolve();
    });

    expect(screen.queryByText('Link copied.')).toBeNull();
    expect(screen.getByText('The link could not be copied.')).toBeTruthy();
});

test('a write that completes after the row left schedules nothing', async () => {
    vi.useFakeTimers();
    let settle = () => {};
    const writeText = vi.fn(() => new Promise<void>((resolve) => (settle = resolve)));
    clipboard(writeText);
    window.history.replaceState(null, '', '/groups/3/talk');
    const view = renderRow();

    fireEvent.click(screen.getByRole('button', { name: 'Copy link' }));
    view.unmount();
    settle();
    await act(async () => {
        await Promise.resolve();
    });

    // The guard's observable half: without it the late settle schedules the clear-timer anyway.
    expect(vi.getTimerCount()).toBe(0);
    window.history.replaceState(null, '', '/');
});

test('a tap that follows a press whose release the sheet took keeps its own click', () => {
    vi.useFakeTimers();
    stubCoarsePointer();
    const clock = vi.spyOn(performance, 'now').mockReturnValue(1000);
    const onOpenActions = vi.fn();
    renderRow({}, { onOpenActions });
    const row = document.querySelector('[data-talk-message-id]')!;
    const link = screen.getByRole('link', { name: 'Rin' });

    fireEvent.pointerDown(row, { pointerType: 'touch', isPrimary: true, pointerId: 7, clientX: 10, clientY: 10 });
    act(() => {
        vi.advanceTimersByTime(600);
    });
    expect(onOpenActions).toHaveBeenCalledTimes(1);
    // The sheet took the lift and its click, so nothing of the release reaches the row.
    fireEvent.pointerUp(document.body, { pointerId: 7 });

    clock.mockReturnValue(1200);
    fireEvent.pointerDown(link, { pointerType: 'touch', isPrimary: true, pointerId: 8, clientX: 10, clientY: 10 });
    fireEvent.pointerUp(link, { pointerId: 8 });
    expect(fireEvent.click(link, { detail: 1 })).toBe(true);
    clock.mockRestore();
});

test('an edited message says so, one without words included', () => {
    const { unmount } = renderRow();
    expect(screen.queryByText('(Edited)')).toBeNull();
    unmount();

    const edited = renderRow({ editedAt: '2026-08-16T11:00:00+09:00' });
    expect(screen.getByText('(Edited)')).toBeTruthy();
    edited.unmount();

    renderRow({ body: '', editedAt: '2026-08-16T11:00:00+09:00' });
    expect(screen.getByText('(Edited)')).toBeTruthy();
});

test('the bar offers editing only where the server allows it', () => {
    renderRow();
    expect(screen.queryByRole('button', { name: 'Edit message' })).toBeNull();
    cleanup();

    renderRow({ canEdit: true });
    expect(screen.getByRole('button', { name: 'Edit message' })).toBeTruthy();
});

test('a folded row by an AI account speaks the AI mark, in words no copy picks up', () => {
    const { container } = renderWithProviders(
        <div role="list">
            <TalkMessageRow groupId={7} saved={false} onToggleSaved={vi.fn()} calendar={null} todo={null}
                message={{ ...message, author: { ...message.author!, isAi: true } }}
                onEdit={vi.fn()}
                onDelete={vi.fn()}
                onOpenActions={vi.fn()}
                onReply={vi.fn()}
                onJumpToReply={vi.fn()}
                canReply={true}
                grouped
                reactions={{ chips: [], vocabulary: offering('👍'), canReact: true, onToggle: vi.fn(), onShowReactors: vi.fn(), reactorsUrl: '/groups/1/talk/messages/7/reactions' }}
            />
        </div>,
    );

    const stamps = [...container.querySelectorAll('time')];
    expect(stamps[1]?.parentElement?.textContent).toBe('Rin (AI), 10:00');
    expect(stamps[1]?.closest('.sr-only.select-none')).not.toBeNull();
});

test('a reply to an AI account marks the name it quotes', () => {
    renderRow({ inReplyTo: { deleted: false, id: 5, cursor: '5', author: { ...message.author!, isAi: true }, excerpt: 'Which rope?', thumbnailUrl: null } });

    expect(screen.getByRole('button', { name: 'Go to the replied message: Rin AI Which rope?' })).toBeTruthy();
});

test('a sticker is a picture named by its words, and one in a look this screen does not know is its words', () => {
    renderRow({ body: 'Thank you!', sticker: 'pop', editedAt: '2026-08-16T10:05:00+09:00' });
    expect(screen.getByRole('img', { name: 'Thank you!' })).toBeTruthy();
    expect(screen.getByText('(Edited)')).toBeTruthy();
    cleanup();

    renderRow({ body: 'Thank you!', sticker: 'later' });
    expect(screen.queryByRole('img', { name: 'Thank you!' })).toBeNull();
    expect(screen.getByText('Thank you!')).toBeTruthy();
});

test('a picture sticker is named by its body, which stands in its place once the picture is gone', () => {
    renderRow({ body: 'Rice ball', stickerPicture: { fitSources: [{ url: '/320.png', box: 320 }], animatedSources: [], width: 640, height: 320 } });
    const picture = screen.getByRole('img', { name: 'Rice ball' });

    fireEvent.error(picture);
    expect(screen.queryByRole('img', { name: 'Rice ball' })).toBeNull();
    expect(screen.getByText('Rice ball')).toBeTruthy();
});

test('a press held in a dialog of the row is no press on the row', async () => {
    stubCoarsePointer();
    vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(new Response(JSON.stringify({ options: [{ id: 1, label: 'Sat', members: [{ id: 9, name: 'Aoi', imageUrl: null, avatarColor: null, isAi: false }] }] }), { status: 200 }))));
    const onOpenActions = vi.fn();
    renderRow(
        {
            poll: {
                id: 5, question: 'Which day?', isAsked: false, multiple: false, showsNames: true, closesAt: null, ended: false, voters: 1, canVote: true, needs: null, canManage: true, url: '/polls/5', source: null,
                options: [{ id: 1, label: 'Sat', count: 1, mine: false, faces: [] }],
            },
        },
        { onOpenActions },
    );
    fireEvent.click(screen.getByRole('button', { name: 'See who chose' }));
    const name = await screen.findByText('Aoi');
    vi.useFakeTimers();
    fireEvent.pointerDown(name, { pointerType: 'touch', isPrimary: true, clientX: 10, clientY: 10 });
    act(() => void vi.advanceTimersByTime(600));
    vi.unstubAllGlobals();

    expect(onOpenActions).not.toHaveBeenCalled();
});

test('a day read out of the words is offered for the calendar, and once it is there the row says so', () => {
    const onAdd = vi.fn();
    const calendar = { when: 'Wed, Jan 20 16:00', onAdd };
    renderRow({}, { calendar });
    fireEvent.click(screen.getByRole('button', { name: 'Add Wed, Jan 20 16:00 to the calendar' }));
    expect(onAdd).toHaveBeenCalledOnce();
    cleanup();

    renderRow({}, { calendar: { when: null, onAdd } });
    expect(screen.getAllByRole('button', { name: /calendar/ })).toHaveLength(1);
    cleanup();

    renderRow({ calendarEntry: { title: 'Meeting', day: '2027-01-20' } }, { calendar });
    expect(screen.queryByRole('button', { name: /calendar/ })).toBeNull();
    expect(screen.getByRole('link', { name: 'In the calendar: Meeting' }).getAttribute('href')).toBe('/groups/7/calendar?day=2027-01-20');
});

test('a day to do it by is offered for the to-dos, and once there is one the row says so and whether it is done', () => {
    const onAdd = vi.fn();
    const todo = { due: 'Sat, Jan 9', onAdd };
    renderRow({}, { todo });
    fireEvent.click(screen.getByRole('button', { name: 'Add to the to-dos, by Sat, Jan 9' }));
    expect(onAdd).toHaveBeenCalledOnce();
    cleanup();

    renderRow({ todo: { id: 5, title: 'Book the hall', done: false } }, { todo });
    expect(screen.queryByRole('button', { name: /to-dos/ })).toBeNull();
    expect(screen.getByRole('link', { name: 'To-do: Book the hall' }).getAttribute('href')).toBe('/groups/7/todo#todo-5');
    cleanup();

    renderRow({ todo: { id: 5, title: 'Book the hall', done: true } });
    expect(screen.getByRole('link', { name: 'To-do, done: Book the hall' })).toBeTruthy();
});
