import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import { TimelineReplyRow } from './reply-row';
import { fakeT } from '@/lib/test-i18n';
import { stubCoarsePointer } from '@/lib/test-pointer';
import { renderWithProviders } from '@/lib/test-render';
import type { TimelinePostEntry } from './types';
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

const reply: TimelinePostEntry = {
    id: 7,
    body: 'The good one is the second link',
    author: { id: 3, name: 'Rin', imageUrl: null, avatarColor: null, isAi: false },
    visibility: 'members',
    hasImages: false,
    replyCount: 0,
    images: [],
    files: [],
    mentions: [],
    tags: [],
    sticker: null, stickerPicture: null, linkCard: null, linkCardControl: null, videos: [], poll: null, linkedPoll: null,
    createdAt: '2026-08-21T10:00:00+09:00',
    reactions: [],
    editedAt: null, canEdit: false, canDelete: false, deletesAsAdministrator: false,
};

const reactions = { chips: [], vocabulary: offering('\u{1F44D}'), onToggle: vi.fn(), onShowReactors: vi.fn() };

const card = {
    url: 'https://www.example.com/article',
    title: 'A title from the page',
    description: 'What the page says it is about.',
    siteName: 'Example',
    domain: 'example.com',
    layout: 'compact' as const,
    imageUrl: '/linkCard/timeline/7/img/png/w120_h120_sq/a.png',
    imageWidth: 120,
    imageHeight: 120,
    fitSources: [],
};

test('a reply draws the card its body earned', () => {
    // The server side of this shipped once with nothing drawn: a payload assertion sees `linkCard`
    // on the row and says nothing about whether anyone renders it.
    renderWithProviders(<TimelineReplyRow reply={{ ...reply, linkCard: card }} onDelete={vi.fn()} reactions={reactions} />);

    expect(screen.getByText('A title from the page')).toBeTruthy();
    expect(screen.getByText('example.com')).toBeTruthy();
});

test('a reply with no card draws only its words', () => {
    const { container } = renderWithProviders(<TimelineReplyRow reply={reply} onDelete={vi.fn()} reactions={reactions} />);

    expect(container.querySelector('a[rel*="nofollow"]')).toBeNull();
    expect(screen.getByText('The good one is the second link')).toBeTruthy();
});

test('a reply the viewer may delete offers the control, as an icon in the bar', () => {
    renderWithProviders(<TimelineReplyRow reply={{ ...reply, canDelete: true }} onDelete={vi.fn()} reactions={reactions} />);
    const remove = screen.getByRole('button', { name: 'Delete' });
    expect(remove.textContent).toBe('');
    expect(remove.closest('.absolute')).not.toBeNull();

    cleanup();
    renderWithProviders(<TimelineReplyRow reply={reply} onDelete={vi.fn()} reactions={reactions} />);
    expect(screen.queryByRole('button', { name: 'Delete' })).toBeNull();
});

test('a finger held on the reply hands the row to the page', () => {
    vi.useFakeTimers();
    stubCoarsePointer();
    const onOpenActions = vi.fn();
    renderWithProviders(<TimelineReplyRow reply={reply} onDelete={vi.fn()} reactions={reactions} onOpenActions={onOpenActions} />);
    const row = screen.getByRole('listitem');

    fireEvent.pointerDown(row, { pointerType: 'touch', isPrimary: true, clientX: 10, clientY: 10 });
    act(() => {
        vi.advanceTimersByTime(600);
    });
    expect(onOpenActions).toHaveBeenCalledWith(row);
});
