import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import ConfigDevices from './devices';
import { ConfirmDialogHost } from '@/components/confirm-dialog';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

const env = vi.hoisted(() => ({ post: vi.fn() }));

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ component: 'member/config/devices', url: '/member/config/devices', props: { auth: { user: { id: 1 } }, locale: 'en', timezone: 'Asia/Tokyo' } }),
    Head: () => null,
    router: { post: env.post },
}));

afterEach(() => {
    cleanup();
    env.post.mockReset();
});

const HERE = { key: 'a', name: 'Chrome (Windows)', ip: '192.0.2.1', current: true, signedInAt: '2026-12-01T09:00:00+09:00', lastActiveAt: '2026-12-02T09:00:00+09:00' };
const PHONE = { ...HERE, key: 'b', name: null, current: false };

function render(devices: Parameters<typeof ConfigDevices>[0]['devices']) {
    renderWithProviders(
        <>
            <ConfigDevices devices={devices} />
            <ConfirmDialogHost />
        </>,
    );
}

async function pressAndConfirm(name: string) {
    await act(async () => fireEvent.click(screen.getByRole('button', { name })));
    expect(env.post).not.toHaveBeenCalled();
    await act(async () => fireEvent.click(screen.getByRole('button', { name: 'Log out' })));
}

test('another device is logged out once confirmed; this one offers nothing', async () => {
    render([HERE, PHONE]);
    expect(screen.queryByRole('button', { name: 'Log out Chrome (Windows)' })).toBeNull();

    await pressAndConfirm('Log out Unknown device');

    expect(env.post.mock.calls[0]?.[0]).toBe('/member/config/devices/b/delete');
});

test('with only this device there is nothing to log out', () => {
    render([HERE]);

    expect(screen.queryByRole('button')).toBeNull();
});

test('where the devices cannot be listed, the others can still be logged out', async () => {
    render(null);

    await pressAndConfirm('Log out all other devices');

    expect(env.post.mock.calls[0]?.[0]).toBe('/member/config/devices/others/delete');
});
