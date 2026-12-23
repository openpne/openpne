import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import ConfigPasskeys from './passkeys';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

const env = vi.hoisted(() => ({
    dialog: null as Record<string, unknown> | null,
    register: vi.fn(),
    startAfterLogin: vi.fn(),
    reload: vi.fn(),
}));

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ component: 'member/config/passkeys', url: '/member/config/passkeys', props: { auth: { user: { id: 1 } }, locale: 'en' } }),
    Link: ({ href, children }: { href: string; children?: unknown }) => <a href={href}>{children as never}</a>,
    Head: () => null,
    router: { reload: env.reload, visit: vi.fn() },
}));
vi.mock('@laravel/passkeys', async (original) => ({
    ...(await original<typeof import('@laravel/passkeys')>()),
    Passkeys: { isSupported: () => true, verify: vi.fn() },
}));
vi.mock('@/lib/passkeys', async (original) => ({
    ...(await original<typeof import('@/lib/passkeys')>()),
    registerPasskey: (...args: unknown[]) => env.register(...args),
    startAfterLogin: () => env.startAfterLogin(),
}));
vi.mock('@/components/reauth-dialog', () => ({
    ReauthDialog: (props: Record<string, unknown>) => {
        if (props.purpose === 'passkey-add') {
            env.dialog = props;
        }

        return null;
    },
}));

const REAUTH = { password: true, totp: false, totpPaused: false, passkey: false, recoveryCodes: false };
const OPTIONS = { challenge: 'c1' };

beforeEach(() => {
    env.register.mockResolvedValue({ status: 200, body: {} });
});

afterEach(() => {
    cleanup();
    env.dialog = null;
    env.register.mockReset();
    env.startAfterLogin.mockReset();
    env.reload.mockReset();
    vi.unstubAllGlobals();
});

function render(activation: boolean | undefined, recentLogin = false) {
    vi.stubGlobal('navigator', { ...navigator, userActivation: activation === undefined ? undefined : { isActive: activation, hasBeenActive: true } });
    renderWithProviders(<ConfigPasskeys passkeys={[]} deviceBoundOnly={false} remakeRecoveryCodes={false} recentLogin={recentLogin} reauth={REAUTH} />);
}

async function confirm(expiresIn = 120_000) {
    const onConfirmed = env.dialog?.onConfirmed as (grant: { id: string; expiresAt: number }, reply: Record<string, unknown>) => void;
    await act(async () => onConfirmed({ id: 'g1', expiresAt: Date.now() + expiresIn }, { grant: 'g1', expiresIn: 120, options: OPTIONS }));
}

test('a browser that still counts the confirming press creates the passkey at once', async () => {
    render(true);

    await confirm();

    expect(env.register).toHaveBeenCalledWith(OPTIONS, 'g1');
    expect(env.reload).toHaveBeenCalledOnce();

    const add = screen.getByRole('button', { name: 'Add a passkey' }) as HTMLButtonElement;
    expect(add.disabled).toBe(true);
    act(() => (env.reload.mock.calls[0]?.[0] as { onFinish: () => void }).onFinish());
    expect(add.disabled).toBe(false);
});

test.each([false, undefined])('otherwise one more press creates it (activation %s)', async (activation) => {
    render(activation);

    await confirm();
    expect(env.register).not.toHaveBeenCalled();

    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Continue adding the passkey' }));
    });
    expect(env.register).toHaveBeenCalledWith(OPTIONS, 'g1');
});

test('a cancelled prompt keeps the registration, and a refusal by the server starts from the check again', async () => {
    render(true);
    env.register.mockRejectedValueOnce(new Error(''));

    await confirm();
    expect(screen.getByRole('alert').textContent).toBe('The passkey could not be used. Please try again.');

    env.register.mockResolvedValueOnce({ status: 422, body: { message: 'The passkey could not be verified.' } });
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Continue adding the passkey' }));
    });
    expect(screen.getByRole('alert').textContent).toBe('The passkey could not be verified.');
    expect(screen.queryByRole('button', { name: 'Continue adding the passkey' })).toBeNull();
    expect(screen.getByRole('button', { name: 'Add a passkey' })).toBeTruthy();
});

test('a registration left past its two minutes opens the check again instead of sending', async () => {
    render(false);

    await confirm(-1);
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Continue adding the passkey' }));
    });

    expect(env.register).not.toHaveBeenCalled();
    expect(env.dialog?.open).toBe(true);
    expect(env.dialog?.notice).toBe('Some time has passed, so please confirm it is you again.');
});

async function pressAdd() {
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Add a passkey' }));
    });
}

test('right after signing in, the first passkey is created without opening the check', async () => {
    env.startAfterLogin.mockResolvedValue({ status: 201, body: { grant: 'g2', expiresIn: 120, options: OPTIONS } });
    render(true, true);

    await pressAdd();

    expect(env.register).toHaveBeenCalledWith(OPTIONS, 'g2');
    expect(env.dialog?.open).toBe(false);
});

test.each([
    ['the server asks for the check after all', () => Promise.resolve({ status: 409, body: { reason: 'stale' } })],
    ['the request fails', () => Promise.reject(new TypeError('Failed to fetch'))],
])('the check opens when %s', async (_, answer) => {
    env.startAfterLogin.mockImplementation(answer);
    render(true, true);

    await pressAdd();

    expect(env.register).not.toHaveBeenCalled();
    expect(env.dialog?.open).toBe(true);
});

test('otherwise the check opens without asking the server first', async () => {
    render(true);

    await pressAdd();

    expect(env.startAfterLogin).not.toHaveBeenCalled();
    expect(env.dialog?.open).toBe(true);
});
