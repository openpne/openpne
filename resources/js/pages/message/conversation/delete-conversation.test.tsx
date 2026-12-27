import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { DeleteConversation } from './delete-conversation';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const asked = vi.hoisted(() => ({ answer: (() => {}) as (ok: boolean) => void, posts: [] as Array<{ url: string; data: unknown }> }));

vi.mock('@/components/confirm-dialog', () => ({
    useConfirm: () => () => new Promise<boolean>((resolve) => (asked.answer = resolve)),
}));
vi.mock('@inertiajs/react', () => ({
    router: { post: (url: string, data: unknown) => asked.posts.push({ url, data }) },
}));

afterEach(() => {
    cleanup();
    asked.posts = [];
});

test('the delete names the newest message that was on the screen when it was asked for', async () => {
    const view = renderWithProviders(<DeleteConversation path="/messages/7" newestShownId={41} />);
    fireEvent.click(screen.getByRole('button', { name: 'Delete this conversation' }));

    // A message arrives while the question is open.
    view.rerender(<DeleteConversation path="/messages/7" newestShownId={42} />);
    await act(async () => asked.answer(true));

    expect(asked.posts).toEqual([{ url: '/messages/7/delete', data: { messageId: 41 } }]);
});

test('a screen with no message on it says so, and a declined question posts nothing', async () => {
    renderWithProviders(<DeleteConversation path="/messages/withdrawn" newestShownId={undefined} />);
    fireEvent.click(screen.getByRole('button', { name: 'Delete this conversation' }));
    await act(async () => asked.answer(false));
    expect(asked.posts).toEqual([]);

    fireEvent.click(screen.getByRole('button', { name: 'Delete this conversation' }));
    await act(async () => asked.answer(true));
    expect(asked.posts).toEqual([{ url: '/messages/withdrawn/delete', data: { messageId: null } }]);
});
