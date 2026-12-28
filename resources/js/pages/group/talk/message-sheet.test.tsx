import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import { TalkMessageSheet } from './message-sheet';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';
import type { ChatReactionChip } from '@/lib/chat/types';
import type { TalkMessage } from './types';
import type { ReactionOption } from '@/lib/reactions/types';
import { offering } from '@/lib/test-reactions';

// useT reads the Inertia page for its term map, which a component test has no page to give it.
vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

afterEach(cleanup);
afterEach(() => vi.useRealTimers());
// vitest shares the environment across a file, so deleting the own property puts happy-dom's
// prototype getter back for every later test.
afterEach(() => delete (navigator as { clipboard?: unknown }).clipboard);

const VOCABULARY = ['👍', '🎉', '❤️', '😂', '😮', '🙏', '👀', '🔥'];

const message = (over: Partial<TalkMessage> = {}): TalkMessage => ({
    id: 7,
    cursor: '7',
    body: 'Bring the good rope', sticker: null, stickerPicture: null,
    author: { id: 3, name: 'Rin', imageUrl: null, avatarColor: null, isAi: false },
    mentions: [],
    images: [],
    files: [],
    linkCard: null, linkCardControl: null, videos: [], poll: null, linkedPoll: null,
    reactions: [],
    calendarEntry: null, todo: null, keptTopics: [], saved: false,
    inReplyTo: null,
    createdAt: '2026-08-16T10:00:00+09:00',
    isOwn: false,
    editedAt: null, canEdit: false, canDelete: false,
    ...over,
});

/** What the sheet asks the platform for. Absent stands for a site served without a secure context. */
function clipboard(writeText: ((text: string) => Promise<void>) | null) {
    Object.defineProperty(navigator, 'clipboard', { value: writeText === null ? undefined : { writeText }, configurable: true });
}

function open({ chips = [], canReact = true, canReply = true, vocabulary = offering(...VOCABULARY), onAddToTodos, save = { saved: false, onToggle: vi.fn() }, ...over }: { save?: { saved: boolean; onToggle: () => void }; onAddToTodos?: () => void; chips?: ChatReactionChip[]; canReact?: boolean; canReply?: boolean; vocabulary?: ReactionOption[] } & Partial<TalkMessage> = {}) {
    const spies = {
        onToggle: vi.fn(),
        onShowReactors: vi.fn(),
        onReply: vi.fn(),
        onEdit: vi.fn(),
        onDelete: vi.fn(),
        onSelectText: vi.fn(),
        onClose: vi.fn(),
    };

    renderWithProviders(
        <TalkMessageSheet
            message={message(over)}
            chips={chips}
            vocabulary={vocabulary}
            canReact={canReact}
            canReply={canReply}
            onToggle={spies.onToggle}
            onShowReactors={spies.onShowReactors}
            onReply={spies.onReply}
            save={save}
            onAddToTodos={onAddToTodos}
            onEdit={spies.onEdit}
            onDelete={spies.onDelete}
            returnFocusTo={null}
            onSelectText={spies.onSelectText}
            onClose={spies.onClose}
        />,
    );

    return spies;
}

test('the link is offered whenever the clipboard is, and copies this conversation\'s own address', async () => {
    vi.useFakeTimers();
    const writeText = vi.fn(() => Promise.resolve());
    clipboard(writeText);
    window.history.replaceState(null, '', '/groups/3/talk?context=abc#foo');
    const spies = open({ body: '' });

    fireEvent.click(screen.getByRole('button', { name: 'Copy link' }));

    expect(writeText).toHaveBeenCalledWith(`${window.location.origin}/groups/3/talk?m=7`);
    await act(async () => {
        await Promise.resolve();
    });
    // Open until the answer has been read, then away by itself.
    expect(screen.getByRole('button', { name: 'Link copied.' })).toBeTruthy();
    expect(spies.onClose).not.toHaveBeenCalled();
    act(() => {
        vi.advanceTimersByTime(1500);
    });
    expect(spies.onClose).toHaveBeenCalledTimes(1);
    window.history.replaceState(null, '', '/');
});

test('a refused copy of the link says so and leaves the sheet open', async () => {
    vi.useFakeTimers();
    clipboard(vi.fn(() => Promise.reject(new Error('denied'))));
    const spies = open();

    fireEvent.click(screen.getByRole('button', { name: 'Copy link' }));
    await act(async () => {
        await Promise.resolve();
    });

    expect(screen.getByRole('button', { name: 'The link could not be copied.' })).toBeTruthy();
    act(() => {
        vi.advanceTimersByTime(1500);
    });
    expect(screen.getByRole('button', { name: 'Copy link' })).toBeTruthy();
    expect(spies.onClose).not.toHaveBeenCalled();
});

test('a sub-directory install keeps its prefix in the copied link', () => {
    const writeText = vi.fn(() => Promise.resolve());
    clipboard(writeText);
    window.history.replaceState(null, '', '/sns/groups/3/talk');
    open();

    fireEvent.click(screen.getByRole('button', { name: 'Copy link' }));

    expect(writeText).toHaveBeenCalledWith(`${window.location.origin}/sns/groups/3/talk?m=7`);
    window.history.replaceState(null, '', '/');
});

test('no clipboard, no link item', () => {
    clipboard(null);
    open();

    expect(screen.queryByRole('button', { name: 'Copy link' })).toBeNull();
});

test('the sheet is named for a reader who cannot see what it is', () => {
    clipboard(null);
    open();

    expect(screen.getByRole('dialog', { name: 'Message actions' })).toBeTruthy();
});

test('the sheet offers a reply, and taking it closes the sheet then stages it', () => {
    clipboard(null);
    const spies = open();

    fireEvent.click(screen.getByRole('button', { name: 'Reply' }));

    expect(spies.onClose).toHaveBeenCalled();
    expect(spies.onReply).toHaveBeenCalled();
});

test('making a to-do of it closes the sheet first, and is offered only where the message can be one', () => {
    clipboard(null);
    const onAddToTodos = vi.fn();
    const spies = open({ onAddToTodos });
    fireEvent.click(screen.getByRole('button', { name: 'Add to the to-dos' }));
    expect(spies.onClose).toHaveBeenCalled();
    expect(onAddToTodos).toHaveBeenCalledOnce();
    cleanup();

    open();
    expect(screen.queryByRole('button', { name: 'Add to the to-dos' })).toBeNull();
});

test('a reader who may not post is offered no reply', () => {
    clipboard(null);
    open({ canReply: false });

    expect(screen.queryByRole('button', { name: 'Reply' })).toBeNull();
});

test('the whole vocabulary is offered, and the ones already held say so', () => {
    clipboard(null);
    open({ chips: [{ emoji: '🎉', count: 2, mine: true }] });

    expect(VOCABULARY.map((emoji) => screen.getByRole('button', { name: emoji }).getAttribute('aria-pressed'))).toEqual([
        'false',
        'true',
        'false',
        'false',
        'false',
        'false',
        'false',
        'false',
    ]);
});

test('an empty vocabulary (reactions switched off) offers no emoji in the sheet', () => {
    clipboard(null);
    open({ vocabulary: [] });

    for (const emoji of VOCABULARY) {
        expect(screen.queryByRole('button', { name: emoji })).toBeNull();
    }
    expect(document.querySelector('.grid-cols-4')).toBeNull();
    expect(screen.getByRole('button', { name: 'Reply' })).toBeTruthy();
});

test('picking an emoji makes the tap and takes the sheet away with it', () => {
    clipboard(null);
    const spies = open({ chips: [{ emoji: '🎉', count: 2, mine: true }] });

    fireEvent.click(screen.getByRole('button', { name: '🎉' }));

    // What the chip already shows is what the tap means: holding it takes it back.
    expect(spies.onToggle.mock.calls).toEqual([['🎉', true]]);
    expect(spies.onClose).toHaveBeenCalled();
});

test('a reader who may not post gets no picker', () => {
    clipboard(null);
    open({ canReact: false });

    expect(screen.queryByRole('button', { name: '👍' })).toBeNull();
});

test('the reactor list is offered only where there are chips to look behind', () => {
    clipboard(null);
    open();

    expect(screen.queryByRole('button', { name: 'See who reacted' })).toBeNull();

    cleanup();
    const spies = open({ chips: [{ emoji: '👍', count: 1, mine: false }] });
    fireEvent.click(screen.getByRole('button', { name: 'See who reacted' }));

    expect(spies.onClose).toHaveBeenCalled();
    expect(spies.onShowReactors).toHaveBeenCalled();
});

test('deleting is offered only to someone who may', () => {
    clipboard(null);
    open();

    expect(screen.queryByRole('button', { name: 'Delete message' })).toBeNull();

    cleanup();
    const spies = open({ canDelete: true });
    fireEvent.click(screen.getByRole('button', { name: 'Delete message' }));

    expect(spies.onClose).toHaveBeenCalled();
    expect(spies.onDelete).toHaveBeenCalled();
});

test('copying is offered for a message that has words, and copies them', () => {
    const writeText = vi.fn(() => Promise.resolve());
    clipboard(writeText);
    const spies = open();

    fireEvent.click(screen.getByRole('button', { name: 'Copy text' }));

    expect(writeText.mock.calls).toEqual([['Bring the good rope']]);
    expect(spies.onClose).toHaveBeenCalled();
});

test('a message that is nothing but pictures has no text to copy', () => {
    clipboard(vi.fn(() => Promise.resolve()));
    open({ body: '   ' });

    expect(screen.queryByRole('button', { name: 'Copy text' })).toBeNull();
});

/** No clipboard at all is what a site served over plain http gives: an offer that could not be kept. */
test('copying is not offered where the platform has no clipboard', () => {
    clipboard(null);
    open();

    expect(screen.queryByRole('button', { name: 'Copy text' })).toBeNull();
});

test('selecting text closes the sheet and hands the body on, and a message of pictures alone offers none', () => {
    clipboard(null);
    const spies = open();

    fireEvent.click(screen.getByRole('button', { name: 'Select text' }));

    expect(spies.onClose).toHaveBeenCalled();
    expect(spies.onSelectText).toHaveBeenCalledWith({ body: 'Bring the good rope', author: message().author, createdAt: message().createdAt });

    cleanup();
    open({ body: '   ' });
    expect(screen.queryByRole('button', { name: 'Select text' })).toBeNull();
});

test('editing from the sheet names the row for focus to come back to', () => {
    const spies = open({ canEdit: true });

    fireEvent.click(screen.getByRole('button', { name: 'Edit' }));

    expect(spies.onEdit).toHaveBeenCalledTimes(1);
    expect(spies.onClose).toHaveBeenCalled();
});

test('replying leaves the focus in the field it opened, not on the row the sheet was raised from', async () => {
    const row = document.body.appendChild(document.createElement('button'));
    const field = document.body.appendChild(document.createElement('textarea'));
    function Page() {
        const [shown, setShown] = useState(true);
        const none = () => {};

        return shown && <TalkMessageSheet save={{ saved: false, onToggle: none }} message={message()} chips={[]} vocabulary={offering(...VOCABULARY)} canReact canReply onToggle={none} onShowReactors={none} onReply={() => setTimeout(() => field.focus())} onEdit={none} onDelete={none} returnFocusTo={row} onSelectText={none} onClose={() => setShown(false)} />;
    }
    renderWithProviders(<Page />);

    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Reply' }));
        await new Promise((resolve) => setTimeout(resolve, 20));
    });
    expect(document.activeElement).toBe(field);

    row.remove();
    field.remove();
});

test('a message is put aside from the sheet, and one that is there is taken out', () => {
    const onToggle = vi.fn();
    open({ save: { saved: false, onToggle } });
    fireEvent.click(screen.getByRole('button', { name: 'Read later' }));
    expect(onToggle).toHaveBeenCalledOnce();

    cleanup();
    open({ save: { saved: true, onToggle } });
    expect(screen.getByRole('button', { name: 'Take out of Read later' })).toBeTruthy();
});
