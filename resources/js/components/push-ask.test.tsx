import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { ConfirmDialogHost } from './confirm-dialog';
import { PushAsk } from './push-ask';
import type { Chrome } from '@/lib/member-chrome';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const inertia = vi.hoisted(() => ({ page: { url: '/', props: {} as Record<string, unknown> } }));
vi.mock('@inertiajs/react', () => ({ usePage: () => inertia.page }));

const device = vi.hoisted(() => ({
    standalone: true,
    permission: 'default',
    subscribeThisDevice: vi.fn<(key: string) => Promise<'subscribed' | 'denied' | 'error'>>(),
}));
vi.mock('@/lib/push', () => ({
    pushToOffer: () => device.permission === 'default',
    isIosNotInstalled: () => false,
    subscribeThisDevice: device.subscribeThisDevice,
}));
vi.mock('@/lib/standalone', () => ({ isStandalone: () => device.standalone }));

const hub: Chrome = { mode: 'section', width: 'standard', gap: '4' };
const push = { vapidPublicKey: 'vapid-key', login: 'l', paused: false };

beforeEach(() => {
    inertia.page = { url: '/', props: { push } };
    device.standalone = true;
    device.permission = 'default';
});

afterEach(() => {
    cleanup();
    vi.clearAllMocks();
    vi.unstubAllGlobals();
    window.localStorage.clear();
});

const settled = () => act(() => new Promise((resolve) => setTimeout(resolve, 0)));

async function open(chrome: Chrome = hub) {
    cleanup();
    // The host comes first, as it listens for the question.
    renderWithProviders(
        <>
            <ConfirmDialogHost />
            <PushAsk chrome={chrome} />
        </>,
    );
    await settled();
}

const question = () => screen.queryByRole('alertdialog', { name: 'Get notifications on this device?' });

async function press(name: string) {
    fireEvent.click(screen.getByRole('button', { name }));
    await settled();
}

test('the installed app asks, and the permission is asked for inside the press itself', async () => {
    device.subscribeThisDevice.mockResolvedValue('subscribed');
    await open();
    expect(question()).toBeTruthy();
    expect(device.subscribeThisDevice).not.toHaveBeenCalled();

    fireEvent.click(screen.getByRole('button', { name: 'Get notifications' }));
    // Before anything awaited has run: a browser may refuse a request that comes later.
    expect(device.subscribeThisDevice).toHaveBeenCalledWith('vapid-key');
    await settled();
    expect(question()).toBeNull();
});

test('it asks once on a device, whatever the answer', async () => {
    await open();
    await press('Not now');
    expect(device.subscribeThisDevice).not.toHaveBeenCalled();

    await open();
    expect(question()).toBeNull();
});

test('a question taken down by a move to another page is asked again', async () => {
    await open();
    await open();
    expect(question()).toBeTruthy();
});

test('the question stands until the device is subscribed, and a failure is said in it with another try', async () => {
    let settle: (result: 'subscribed' | 'error') => void = () => {};
    device.subscribeThisDevice.mockImplementation(() => new Promise((resolve) => (settle = resolve)));
    await open();
    await press('Get notifications');
    await press('Get notifications');
    expect(question()).toBeTruthy();
    expect(device.subscribeThisDevice).toHaveBeenCalledTimes(1);

    settle('error');
    await settled();
    expect(question()).toBeTruthy();
    expect(screen.getByText('Something went wrong. Please try again.')).toBeTruthy();

    await press('Get notifications');
    expect(screen.queryByText('Something went wrong. Please try again.')).toBeNull();
    settle('subscribed');
    await settled();
    expect(question()).toBeNull();
});

test('a failure that comes after "Not now" opens nothing', async () => {
    let settle: (result: 'error') => void = () => {};
    device.subscribeThisDevice.mockImplementation(() => new Promise((resolve) => (settle = resolve)));
    await open();
    await press('Get notifications');
    await press('Not now');
    settle('error');
    await settled();

    expect(screen.queryByRole('alertdialog')).toBeNull();
});

test.each<[string, () => void]>([
    ['in an ordinary browser tab', () => (device.standalone = false)],
    ['once the permission is granted', () => (device.permission = 'granted')],
    ['once the permission is refused', () => (device.permission = 'denied')],
    ['without keys', () => (inertia.page.props.push = null)],
    ['for a member who paused push', () => (inertia.page.props.push = { ...push, paused: true })],
    ['on a site that takes no write', () => (inertia.page.props.readOnly = true)],
    ['beside a warning about the password', () => (inertia.page.props.passwordHelpNotice = { id: 1 })],
    ['on the notifications page, which has an offer of its own', () => (inertia.page.url = '/notifications')],
    ['where that offer was dismissed', () => window.localStorage.setItem('openpne-push-prompt', '1')],
    [
        'where the answer could not be kept',
        () =>
            vi.stubGlobal('localStorage', {
                getItem: () => {
                    throw new Error('locked');
                },
            }),
    ],
])('nothing is asked %s', async (_, given) => {
    given();
    await open();

    expect(question()).toBeNull();
});

test.each([['form'], ['compose'], ['conversation']] as const)('nothing is asked over a %s screen', async (kind) => {
    await open({ ...hub, [kind]: true });

    expect(question()).toBeNull();
});
