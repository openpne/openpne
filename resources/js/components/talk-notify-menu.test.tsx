import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { dismissHttpFailure, useHttpFailure } from '@/lib/http-exception';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';
import { TalkNotifyInBar, TalkNotifyMenu } from './talk-notify-menu';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const inertia = vi.hoisted(() => ({ props: {} as Record<string, unknown>, reload: vi.fn() }));
vi.mock('@inertiajs/react', async (original) => ({
    ...(await original<object>()),
    usePage: () => ({ props: inertia.props }),
    router: { reload: inertia.reload },
}));

function Failure() {
    return <output>{useHttpFailure()?.status}</output>;
}

/** Radix opens its menu on a key or a pointer, not on a bare click. */
function open(trigger: HTMLElement) {
    fireEvent.keyDown(trigger, { key: 'Enter' });
}

afterEach(() => {
    cleanup();
    act(dismissHttpFailure);
    vi.unstubAllGlobals();
});

it.each([
    ['None', '{"level":"none"}'],
    ['As in your notification settings', '{"level":null}'],
])('posts %s and reads the page again', async (option, body) => {
    const fetch = vi.fn(() => Promise.resolve(new Response(null, { status: 204 })));
    vi.stubGlobal('fetch', fetch);
    const onSaved = vi.fn();
    renderWithProviders(<TalkNotifyMenu groupId={7} level="mentions" newMessagesNotified onSaved={onSaved} />);

    open(screen.getByRole('button', { name: 'Notifications: Only mentions and replies' }));
    expect(screen.getByRole('menuitemradio', { name: 'Only mentions and replies' }).getAttribute('aria-checked')).toBe('true');
    await act(async () => void fireEvent.click(screen.getByRole('menuitemradio', { name: option })));

    expect(fetch).toHaveBeenCalledExactlyOnceWith('/groups/7/talk/notify', expect.objectContaining({ body }));
    await vi.waitFor(() => expect(onSaved).toHaveBeenCalledOnce());
});

it('takes a choice back before the page has read the first one', async () => {
    const fetch = vi.fn(() => Promise.resolve(new Response(null, { status: 204 })));
    vi.stubGlobal('fetch', fetch);
    renderWithProviders(<TalkNotifyMenu groupId={7} level={null} onSaved={() => {}} />);

    open(screen.getByRole('button', { name: 'Notifications' }));
    await act(async () => void fireEvent.click(screen.getByRole('menuitemradio', { name: 'None' })));
    open(screen.getByRole('button', { name: 'Notifications: None' }));
    await act(async () => void fireEvent.click(screen.getByRole('menuitemradio', { name: 'As in your notification settings' })));

    expect(fetch).toHaveBeenLastCalledWith('/groups/7/talk/notify', expect.objectContaining({ body: '{"level":null}' }));
    expect(screen.getByRole('button', { name: 'Notifications' })).toBeTruthy();
});

it.each([
    ['an answer that never comes', () => Promise.reject(new TypeError('Failed to fetch')), '0'],
    ['a refusal', () => Promise.resolve(new Response('{}', { status: 401 })), '401'],
])('tells of %s, and can be used again', async (_, answer, status) => {
    vi.stubGlobal('fetch', vi.fn(answer));
    const onSaved = vi.fn();
    renderWithProviders(
        <>
            <TalkNotifyMenu groupId={1} level={null} onSaved={onSaved} />
            <Failure />
        </>,
    );

    open(screen.getByRole('button', { name: 'Notifications' }));
    await act(async () => void fireEvent.click(screen.getByRole('menuitemradio', { name: 'Every message' })));

    await vi.waitFor(() => expect(screen.getByRole('status').textContent).toBe(status), 2000);
    expect(onSaved).not.toHaveBeenCalled();
    expect(screen.getByRole('button', { name: 'Notifications' }).getAttribute('aria-busy')).toBeNull();
});

it.each(['phone', 'desk'] as const)('names the choice of the room it stands over in the %s bar, and saves a new one', async (look) => {
    const fetch = vi.fn(() => Promise.resolve(new Response(null, { status: 204 })));
    vi.stubGlobal('fetch', fetch);
    inertia.props = { group: { id: 7 }, notifyLevel: 'none', newMessagesNotified: true };
    renderWithProviders(<TalkNotifyInBar look={look} />);

    open(screen.getByRole('button', { name: 'Notifications: None' }));
    await act(async () => void fireEvent.click(screen.getByRole('menuitemradio', { name: 'Every message' })));

    expect(fetch).toHaveBeenCalledExactlyOnceWith('/groups/7/talk/notify', expect.objectContaining({ body: '{"level":"all"}' }));
    expect(screen.getByRole('button', { name: 'Notifications: Every message' })).toBeTruthy();
    expect(screen.getByText('Settings updated.')).toBeTruthy();
    await vi.waitFor(() => expect(inertia.reload).toHaveBeenCalledWith({ only: ['notifyLevel', 'newMessagesNotified'] }));
});
