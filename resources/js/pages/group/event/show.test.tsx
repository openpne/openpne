import { act, cleanup, fireEvent, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import GroupEventShow from './show';
import type { EventDetail, EventThread } from '@/pages/community/types';
import { ConfirmDialogHost } from '@/components/confirm-dialog';
import { fakeT } from '@/lib/test-i18n';
import { stubCoarsePointer } from '@/lib/test-pointer';
import { renderWithProviders } from '@/lib/test-render';
import { offering } from '@/lib/test-reactions';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const inertia = vi.hoisted(() => ({ page: {} as { component: string; url: string; props: Record<string, unknown> }, post: vi.fn(), form: { body: '', processing: false, sent: null as Record<string, unknown> | null } }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => inertia.page,
    Link: ({ href, children, ...rest }: { href: string; children?: ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    Head: () => null,
    router: { visit: () => {}, post: inertia.post },
    useForm: () => {
        const data = { body: inertia.form.body, images: [], poll: null, files: [] };
        let transform = (value: typeof data): Record<string, unknown> => value;

        return {
            data, errors: {}, processing: inertia.form.processing, setData: () => {}, reset: () => {},
            transform: (next: typeof transform) => { transform = next; },
            post: () => { inertia.form.sent = transform(data); },
        };
    },
}));

afterEach(() => {
    cleanup();
    inertia.post.mockReset();
    inertia.form = { body: '', processing: false, sent: null };
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

const event: EventDetail = {
    id: 12,
    name: 'An event',
    body: 'words',
    format: 'plain',
    bodyHtml: null, bodyParts: null,
    images: [],
    files: [],
    linkCard: null, linkCardControl: null, videos: [], poll: null, linkedPoll: null,
    author: { id: 3, name: 'Rin', imageUrl: null, avatarColor: null, isAi: false },
    createdAt: '2026-09-19T10:00:00+09:00',
    editedAt: null,
    openDate: '2026-10-01',
    openTime: null,
    openDateComment: '',
    area: '',
    areaVideos: [],
    applicationDeadline: null,
    capacity: null,
    participantCount: 0,
    reactions: [{ emoji: '\u{1F44D}', count: 2, mine: false }],
};

const comment = { id: 22, number: 1, body: 'a comment', images: [], files: [], sticker: null, stickerPicture: null, linkCard: null, linkCardControl: null, videos: [], poll: null, linkedPoll: null, author: { id: 4, name: 'Aoi', imageUrl: null, avatarColor: null, isAi: false }, createdAt: '2026-09-19T10:05:00+09:00', deletable: false, reactions: [{ emoji: '\u{1F44D}', count: 1, mine: false }] };

const thread: EventThread = { comments: [], total: 0, page: 1, lastPage: 1, ascending: true, hasOlder: false, hasNewer: false, olderPage: null, newerPage: null };

function renderShow(canComment: boolean, reactions = event.reactions, comments: EventThread['comments'] = [], canEdit = false, canDelete = canEdit, participation: Record<string, unknown> = {}) {
    inertia.page = {
        component: 'group/event/show',
        url: '/events/12',
        props: {
            enabledFeatures: { polls: true },
            group: { id: 2, name: 'A group', description: '', memberCount: 1, imageUrl: null, category: null },
            event: { ...event, reactions },
            thread: { ...thread, comments, total: comments.length },
            years: 0,
            yearCandidates: [],
            canComment,
            canEdit,
            canDelete,
            isParticipant: false,
            joinPending: false,
            roster: 'open',
            isFull: false,
            acceptsWaiting: true,
            waitingCount: 0,
            waitingPosition: null, slots: [], slotId: null, waitingSlotId: null,
            ...participation,
            stickers: null,
            reactionVocabulary: offering('\u{1F44D}'),
            renderGeneration: 'g1',
            auth: { user: { id: 3 } },
            locale: 'en',
            timezone: 'Asia/Tokyo',
            imageUpload: { accept: 'image/png', shrink: null },
        },
    };

    return renderWithProviders(
        <>
            <GroupEventShow />
            <ConfirmDialogHost />
        </>,
    );
}

const renderParticipation = (isMember: boolean, participation: Record<string, unknown> = {}) => renderShow(isMember, [], [], false, false, participation);

test('a member reacts to the body on its own endpoint', () => {
    const fetch = vi.fn(() => new Promise<Response>(() => {}));
    vi.stubGlobal('fetch', fetch);
    renderShow(true);

    expect(screen.getAllByRole('button', { name: 'Add a reaction' })).toHaveLength(1);
    fireEvent.click(screen.getByRole('button', { name: '\u{1F44D} 2' }));
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(fetch).toHaveBeenCalledWith('/events/12/reactions', expect.objectContaining({ method: 'POST' }));
});

test('a non-member reading an open board sees the counts and has nothing to press', () => {
    const { container } = renderShow(false);

    expect(container.querySelectorAll('[data-reactions]')).toHaveLength(1);
    expect(screen.queryByRole('button', { name: 'Add a reaction' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'See who reacted' })).toBeNull();
    expect(screen.getByText('2')).toBeTruthy();
});

test('the body keeps its add button with no reactions at all', () => {
    renderShow(true, []);

    expect(screen.getAllByRole('button', { name: 'Add a reaction' })).toHaveLength(1);
});

test('the names behind the body\'s chip are read from the body route', () => {
    vi.useFakeTimers();
    const fetch = vi.fn(() => new Promise<Response>(() => {}));
    vi.stubGlobal('fetch', fetch);
    renderShow(true);

    fireEvent.focus(screen.getByRole('button', { name: '\u{1F44D} 2' }));
    act(() => {
        vi.advanceTimersByTime(250);
    });
    expect(fetch).toHaveBeenCalledWith('/events/12/reactions', expect.objectContaining({ credentials: 'same-origin' }));
    expect(fetch).not.toHaveBeenCalledWith(expect.stringContaining('/comments/'), expect.anything());
});

test('a non-member\'s held comment raises a sheet without the reactor item', () => {
    vi.useFakeTimers();
    stubCoarsePointer();
    renderShow(false, event.reactions, [comment]);

    fireEvent.pointerDown(screen.getByRole('listitem'), { pointerType: 'touch', isPrimary: true, clientX: 10, clientY: 10 });
    act(() => {
        vi.advanceTimersByTime(600);
    });
    expect(screen.getByRole('button', { name: 'Select text' })).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'See who reacted' })).toBeNull();
});

test('a sub-admin, who may delete the event but not edit it, gets Delete and no Edit in the kebab', () => {
    renderShow(true, event.reactions, [], false, true);
    fireEvent.keyDown(screen.getByRole('button', { name: 'More actions' }), { key: 'Enter' });
    expect(screen.getByRole('menuitem', { name: 'Delete' })).toBeTruthy();
    expect(screen.queryByRole('menuitem', { name: 'Edit' })).toBeNull();
});

test('an editor edits and deletes the event from the kebab in its header; a member who may not can copy its link', () => {
    renderShow(true, event.reactions, [], true);
    expect(screen.queryByRole('link', { name: 'Edit' })).toBeNull();
    fireEvent.keyDown(screen.getByRole('button', { name: 'More actions' }), { key: 'Enter' });
    expect(screen.getByRole('menuitem', { name: 'Edit' }).getAttribute('href')).toBe('/events/12/edit');
    expect(screen.getByRole('menuitem', { name: 'Delete' })).toBeTruthy();

    cleanup();
    renderShow(true);
    fireEvent.keyDown(screen.getByRole('button', { name: 'More actions' }), { key: 'Enter' });
    expect(screen.getAllByRole('menuitem').map((item) => item.textContent)).toEqual(['Copy link']);
});

test('a member joins in one press, with the comment box empty', () => {
    renderParticipation(true);
    fireEvent.click(screen.getByRole('button', { name: 'Participate in this event' }));
    expect(inertia.post).toHaveBeenCalledWith('/events/12/participation', {}, expect.anything());
});

test('a participant cancels once they have said yes, not before', async () => {
    renderParticipation(true, { isParticipant: true, isFull: true });
    expect(screen.getByText('You are taking part in this event.')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Cancel participation' }));
    const dialog = await screen.findByRole('alertdialog');
    expect(inertia.post).not.toHaveBeenCalled();
    await act(async () => {
        fireEvent.click(within(dialog).getByRole('button', { name: 'Cancel participation' }));
    });
    expect(inertia.post).toHaveBeenCalledWith('/events/12/participation/delete', {}, expect.anything());
});

test.each([
    [{ roster: 'closed' }, 'This event has closed.'],
    [{ roster: 'expired' }, 'The application deadline has passed.'],
    [{ isFull: true }, 'This event is full.'],
])('an event that takes nobody says why instead of offering the button: %o', (participation, reason) => {
    renderParticipation(true, participation);
    expect(screen.getByText(reason)).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Participate in this event' })).toBeNull();
});

test('a full event offers its waiting list, and one who waits sees their turn and a way off it', () => {
    renderParticipation(true, { isFull: true, waitingCount: 1 });
    fireEvent.click(screen.getByRole('button', { name: 'Join the waiting list' }));
    expect(inertia.post).toHaveBeenLastCalledWith('/events/12/waiting', {}, expect.anything());

    cleanup();
    renderParticipation(true, { isFull: true, waitingCount: 2, waitingPosition: 2 });
    expect(screen.getByText(/You are number 2 on the waiting list/)).toBeTruthy();
    expect(screen.queryByText('This event is full.')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Leave the waiting list' }));
    expect(inertia.post).toHaveBeenLastCalledWith('/events/12/waiting/delete', {}, expect.anything());

    cleanup();
    renderParticipation(true, { isFull: true, waitingCount: 2, waitingPosition: 2, roster: 'expired' });
    expect(screen.getByText(/No place opened for you on the waiting list/)).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Leave the waiting list' })).toBeNull();
});

test('an event without a waiting list only says it is full, except to one who waits already', () => {
    renderParticipation(true, { isFull: true, acceptsWaiting: false });
    expect(screen.getByText('This event is full.')).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Join the waiting list' })).toBeNull();

    cleanup();
    renderParticipation(true, { isFull: true, acceptsWaiting: false, waitingCount: 1, waitingPosition: 1 });
    expect(screen.getByRole('button', { name: 'Leave the waiting list' })).toBeTruthy();
});

test('a reader outside the group is told an event is full, with nothing to press', () => {
    renderParticipation(false, { isFull: true, waitingCount: 1 });
    expect(screen.getByText('This event is full.')).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Join the waiting list' })).toBeNull();
});

test('a reader outside the group is led to its page, and told of a request already waiting', () => {
    renderParticipation(false);
    expect(screen.queryByRole('button', { name: 'Participate in this event' })).toBeNull();
    expect(screen.getAllByRole('link', { name: 'Open the %community% page' })[0]?.getAttribute('href')).toBe('/groups/2');
    expect(screen.queryByText('Your join request is awaiting approval.')).toBeNull();

    cleanup();
    renderParticipation(false, { joinPending: true });
    expect(screen.getAllByText('Your join request is awaiting approval.').length).toBeGreaterThan(0);
});

test('a comment is sent as a comment alone, which leaves participation as it is', () => {
    inertia.form.body = 'See you there';
    renderParticipation(true);
    fireEvent.click(screen.getByRole('button', { name: 'Post comment' }));
    expect(inertia.form.sent).toMatchObject({ body: 'See you there', comment: '1' });
});

test('joining waits for a comment on its way, and a comment for a join: a second visit would abort the first', () => {
    inertia.form = { body: 'See you there', processing: true, sent: null };
    renderParticipation(true);
    expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Participate in this event' }).disabled).toBe(true);

    cleanup();
    inertia.form.processing = false;
    inertia.post.mockImplementation((_url: string, _data: object, options: { onStart: () => void }) => options.onStart());
    renderParticipation(true);
    fireEvent.click(screen.getByRole('button', { name: 'Participate in this event' }));
    expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Post comment' }).disabled).toBe(true);
});

test('a participant who has left the group is told to join it again to cancel', () => {
    renderParticipation(false, { isParticipant: true });
    expect(screen.getByText('To cancel, join this %community% again first.')).toBeTruthy();
});

test('an event that is over cannot be added to a calendar, to one whose sign-up is over it can', () => {
    renderParticipation(true, { roster: 'expired' });
    expect(screen.getByRole('link', { name: 'Add to your own calendar app' })).toBeTruthy();

    cleanup();
    renderParticipation(true, { roster: 'closed' });
    expect(screen.queryByRole('link', { name: 'Add to your own calendar app' })).toBeNull();
});

const slots = [
    { id: 1, name: 'Desk', capacity: 1, participantCount: 1, waitingCount: 1 },
    { id: 2, name: 'Kitchen', capacity: 2, participantCount: 1, waitingCount: 0 },
    { id: 3, name: 'Clearing up', capacity: null, participantCount: 0, waitingCount: 0 },
];
const sentTo = () => inertia.post.mock.calls.map(([url, data]) => [url, data]);

test('each slot has its own way in: a free one is joined, a full one waited for', () => {
    renderShow(true, [], [], false, false, { slots });

    const [desk, kitchen, clearing] = within(screen.getByRole('list', { name: 'Slots' })).getAllByRole('listitem') as [HTMLElement, HTMLElement, HTMLElement];
    fireEvent.click(within(desk).getByRole('button', { name: 'Join the waiting list' }));
    fireEvent.click(within(kitchen).getByRole('button', { name: 'Participate' }));
    expect(within(clearing).getByRole('button', { name: 'Participate' })).toBeTruthy();

    expect(sentTo()).toEqual([['/events/12/waiting', { slot_id: 1 }], ['/events/12/participation', { slot_id: 2 }]]);
    expect(screen.queryByRole('button', { name: 'Participate in this event' })).toBeNull();
});

test('who is in one slot can change to a free one, and is offered nothing at a full one', () => {
    renderShow(true, [], [], false, false, { slots, slotId: 2, isParticipant: true });

    const [desk, kitchen, clearing] = within(screen.getByRole('list', { name: 'Slots' })).getAllByRole('listitem') as [HTMLElement, HTMLElement, HTMLElement];
    expect(within(desk).queryByRole('button')).toBeNull();
    expect(within(kitchen).queryByRole('button')).toBeNull();
    fireEvent.click(within(clearing).getByRole('button', { name: 'Change to this slot' }));

    expect(sentTo()).toEqual([['/events/12/participation', { slot_id: 3 }]]);
    expect(screen.getByRole('button', { name: 'Cancel participation' })).toBeTruthy();
});

test('slots offer nothing once the sign-up is over', () => {
    renderShow(true, [], [], false, false, { slots, roster: 'expired' });

    expect(within(screen.getByRole('list', { name: 'Slots' })).queryByRole('button')).toBeNull();
});
