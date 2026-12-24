import { cleanup, fireEvent, screen, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import CommunityStickers from './stickers';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

const { post, props } = vi.hoisted(() => ({ post: vi.fn(), props: { current: {} as Record<string, unknown> } }));

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@/components/confirm-dialog', () => ({ useConfirm: () => async () => true }));
vi.mock('@/lib/use-unsaved-guard', () => ({ useUnsavedGuard: () => {} }));
vi.mock('@inertiajs/react', () => ({
    Head: ({ children }: { children?: ReactNode }) => <>{children}</>,
    router: { post },
    useForm: (initial: object) => ({ data: initial, errors: {}, isDirty: false, processing: false, setData: vi.fn(), post: vi.fn(), reset: vi.fn(), clearErrors: vi.fn() }),
    usePage: () => ({ props: props.current }),
}));

beforeEach(() => {
    props.current = {
        imageUpload: { accept: 'image/png', shrink: null, attachmentMaxBytes: 1024 },
        group: { id: 4, name: 'Climbing' },
        stickers: [{ id: 9, name: 'Mascot', imageUrl: '/a.png', isEnabled: true }],
        limit: 2,
        nameLength: 20,
    };
});
afterEach(() => {
    cleanup();
    vi.clearAllMocks();
});

test('the switch and the deletion each send their own thing', async () => {
    renderWithProviders(<CommunityStickers />);

    fireEvent.click(screen.getByRole('checkbox', { name: 'Members can choose it' }));
    expect(post.mock.lastCall?.slice(0, 2)).toEqual(['/groups/4/stickers/9', { is_enabled: false }]);
    fireEvent.click(screen.getByRole('button', { name: 'Delete' }));
    await waitFor(() => expect(post.mock.lastCall?.[0]).toBe('/groups/4/stickers/9/delete'));
});

test('a group with as many as it may have is told so in the place of the form', () => {
    props.current = { ...props.current, limit: 1 };
    renderWithProviders(<CommunityStickers />);

    expect(screen.queryByRole('button', { name: 'Add' })).toBeNull();
    expect(screen.getByText('Up to 1 stickers can be registered. Delete one to add another.')).toBeTruthy();
});
