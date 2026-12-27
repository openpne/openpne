import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import DiaryShow from './show';
import type { DiaryComment, DiaryDetail, DiaryThread } from './types';
import { fakeT } from '@/lib/test-i18n';
import { stubCoarsePointer } from '@/lib/test-pointer';
import { renderWithProviders } from '@/lib/test-render';
import { offering } from '@/lib/test-reactions';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const inertia = vi.hoisted(() => ({ page: {} as { component: string; url: string; props: Record<string, unknown> } }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => inertia.page,
    Link: ({ href, children, ...rest }: { href: string; children?: ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    Head: () => null,
    router: { visit: () => {}, post: () => {} },
    useForm: () => ({ data: { body: '', images: [], poll: null }, errors: {}, processing: false, setData: () => {}, post: () => {}, reset: () => {} }),
}));

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

const diary: DiaryDetail = {
    id: 5,
    title: 'An entry',
    label: 'An entry',
    excerpt: 'words',
    body: 'words',
    format: 'plain',
    bodyHtml: null, bodyParts: null,
    visibility: 'open',
    commentCount: 1,
    hasImages: false,
    thumbnails: [],
    images: [],
    files: [],
    linkCard: null, linkCardControl: null, videos: [], poll: null, linkedPoll: null,
    author: { id: 3, name: 'Rin', imageUrl: null, avatarColor: null, isAi: false },
    createdAt: '2026-09-19T10:00:00+09:00',
    canDelete: false,
    reactions: [{ emoji: '\u{1F44D}', count: 2, mine: false }],
};

const comment: DiaryComment = {
    id: 7,
    number: 1,
    body: 'a comment',
    images: [],
    files: [],
    sticker: null, stickerPicture: null, linkCard: null, linkCardControl: null, videos: [], poll: null, linkedPoll: null,
    author: { id: 4, name: 'Aoi', imageUrl: null, avatarColor: null, isAi: false },
    createdAt: '2026-09-19T10:05:00+09:00',
    deletable: false,
    reactions: [{ emoji: '\u{1F44D}', count: 1, mine: false }],
};

const thread: DiaryThread = { comments: [comment], total: 1, size: 20, page: 1, lastPage: 1, ascending: true, hasOlder: false, hasNewer: false, olderPage: null, newerPage: null };

function renderShow(user: { id: number } | null, entry: DiaryDetail = diary) {
    inertia.page = {
        component: 'diary/show',
        url: '/diary/5',
        props: { enabledFeatures: { polls: true }, diary: entry, thread, older: null, newer: null, auth: { user }, rowActionsHint: user === null ? null : 'shown', stickers: null, reactionVocabulary: offering('\u{1F44D}'), renderGeneration: 'g1', locale: 'en', timezone: 'Asia/Tokyo', imageUpload: { accept: 'image/png', shrink: null } },
    };

    return renderWithProviders(<DiaryShow />);
}

test('a signed-in reader may react to the entry and to each comment', () => {
    renderShow({ id: 9 });

    // The entry's own, and the end of the comment's chips; the comment's bar offers none once it has chips.
    expect(screen.getAllByRole('button', { name: 'Add a reaction' })).toHaveLength(2);
    expect(screen.queryByRole('button', { name: 'See who reacted' })).toBeNull();
});

test('the comment form submits with a comment button, not a save', () => {
    renderShow({ id: 9 });

    expect(screen.getByRole('button', { name: 'Post comment' })).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Save' })).toBeNull();
});

test("a guest is led from the author's name to the author's entries, and to no member's page", () => {
    renderShow(null);

    expect(screen.getByRole('link', { name: 'Rin' }).getAttribute('href')).toBe('/diary/listMember/3');
    expect(screen.queryByRole('link', { name: 'Aoi' })).toBeNull();
    expect(screen.getByText('Aoi')).toBeTruthy();
    expect(document.querySelector('a[href^="/member/"]')).toBeNull();
});

test("a member is led from each name to that member's page", () => {
    renderShow({ id: 9 });

    expect(screen.getByRole('link', { name: 'Rin' }).getAttribute('href')).toBe('/member/3');
    expect(screen.getByRole('link', { name: 'Aoi' }).getAttribute('href')).toBe('/member/4');
});

test('a guest on a web-public entry reads the counts and has nothing to press', () => {
    const { container } = renderShow(null);

    expect(container.querySelectorAll('[data-reactions]')).toHaveLength(2);
    expect(screen.queryByRole('button', { name: 'Add a reaction' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'See who reacted' })).toBeNull();
    expect(screen.getByText('2')).toBeTruthy();
});

test('a guest is offered no way to the names: the chips are counts and the held comment\'s sheet carries no reactor item', () => {
    vi.useFakeTimers();
    stubCoarsePointer();
    const { container } = renderShow(null);
    expect(container.querySelectorAll('[data-reactions] button')).toHaveLength(0);

    fireEvent.pointerDown(screen.getByRole('listitem'), { pointerType: 'touch', isPrimary: true, clientX: 10, clientY: 10 });
    act(() => {
        vi.advanceTimersByTime(600);
    });
    expect(screen.getByRole('dialog', { name: 'Post actions' })).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Select text' })).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'See who reacted' })).toBeNull();
});

test('the hint stands above the comments until a comment is held, and is written off then', () => {
    vi.useFakeTimers();
    stubCoarsePointer();
    const fetch = vi.fn(() => new Promise<Response>(() => {}));
    vi.stubGlobal('fetch', fetch);
    renderShow({ id: 9 });
    expect(screen.getByText('Press and hold to react and more.')).toBeTruthy();

    fireEvent.pointerDown(screen.getByRole('listitem'), { pointerType: 'touch', isPrimary: true, clientX: 10, clientY: 10 });
    act(() => {
        vi.advanceTimersByTime(600);
    });

    expect(screen.queryByText('Press and hold to react and more.')).toBeNull();
    expect(fetch).toHaveBeenCalledWith('/member/config/row-actions-hint', expect.objectContaining({ method: 'POST' }));

    cleanup();
    renderShow(null);
    expect(screen.queryByText('Press and hold to react and more.')).toBeNull();
});

test('the owner edits and deletes the entry from the kebab in its header; a reader can copy its link', () => {
    renderShow({ id: 3 }, { ...diary, canDelete: true });
    expect(screen.queryByRole('link', { name: 'Edit' })).toBeNull();
    fireEvent.keyDown(screen.getByRole('button', { name: 'More actions' }), { key: 'Enter' });
    expect(screen.getByRole('menuitem', { name: 'Edit' }).getAttribute('href')).toBe('/diary/edit/5');
    expect(screen.getByRole('menuitem', { name: 'Delete' })).toBeTruthy();

    cleanup();
    renderShow({ id: 9 });
    fireEvent.keyDown(screen.getByRole('button', { name: 'More actions' }), { key: 'Enter' });
    expect(screen.getAllByRole('menuitem').map((item) => item.textContent)).toEqual(['Copy link']);
    expect(screen.queryByRole('button', { name: 'Delete' })).toBeNull();
});

test('the owner of the AI account that wrote the entry deletes it and does not edit it', () => {
    renderShow({ id: 9 }, { ...diary, canDelete: true });
    fireEvent.keyDown(screen.getByRole('button', { name: 'More actions' }), { key: 'Enter' });
    expect(screen.queryByRole('menuitem', { name: 'Edit' })).toBeNull();
    expect(screen.getByRole('menuitem', { name: 'Delete' })).toBeTruthy();
});

test('the kebab\'s delete asks the page\'s own question', async () => {
    const asked = vi.fn();
    window.addEventListener('modern:confirm-request', asked);
    try {
        renderShow({ id: 3 }, { ...diary, canDelete: true });
        fireEvent.keyDown(screen.getByRole('button', { name: 'More actions' }), { key: 'Enter' });
        fireEvent.click(screen.getByRole('menuitem', { name: 'Delete' }));
        await act(() => new Promise((resolve) => setTimeout(resolve, 0)));

        expect(asked).toHaveBeenCalledTimes(1);
        expect((asked.mock.calls[0] as unknown as [CustomEvent<{ title: string }>])[0].detail.title).toBe('Delete this %diary%?');
    } finally {
        window.removeEventListener('modern:confirm-request', asked);
    }
});

test('an entry without a title keeps a heading for assistive tech alone', () => {
    renderShow({ id: 9 }, { ...diary, title: '', label: 'words' });

    expect(screen.getByRole('heading', { level: 1, name: 'words' }).className).toBe('sr-only');
});
