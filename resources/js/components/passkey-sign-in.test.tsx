import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { PasskeySignIn } from './passkey-sign-in';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const hook = vi.hoisted(() => ({
    isSupported: true,
    verify: vi.fn(async () => {}),
    options: undefined as undefined | { onError?: (e: Error) => void; onSuccess?: (r: { redirect?: string }) => void },
}));
const offer = vi.hoisted(() => vi.fn<(signal: AbortSignal) => Promise<{ redirect?: string } | undefined>>(async () => undefined));

vi.mock('@/lib/passkeys', async (original) => ({ ...(await original<typeof import('@/lib/passkeys')>()), offerPasskeyLogin: offer }));

vi.mock('@laravel/passkeys/react', () => ({
    usePasskeyVerify: (options: typeof hook.options) => {
        hook.options = options;
        return { verify: hook.verify, isLoading: false, error: null, errorInstance: null, isSupported: hook.isSupported };
    },
}));

afterEach(() => {
    cleanup();
    document.body.replaceChildren();
    vi.unstubAllGlobals();
    hook.isSupported = true;
    hook.verify.mockClear();
    offer.mockReset().mockResolvedValue(undefined);
});

function anchored() {
    const anchor = document.createElement('input');
    anchor.setAttribute('autocomplete', 'email webauthn');
    document.body.append(anchor);
}

test('renders nothing where WebAuthn is unsupported', () => {
    hook.isSupported = false;
    renderWithProviders(<PasskeySignIn />);

    expect(screen.queryByRole('button')).toBeNull();
});

test('leaves the picker unarmed when the page has no field to anchor it to', () => {
    renderWithProviders(<PasskeySignIn />);

    expect(offer).not.toHaveBeenCalled();
    expect(screen.getByRole('button', { name: 'Sign in with a passkey' })).toBeTruthy();
});

test('arms the picker once and runs the ceremony from the button', async () => {
    anchored();
    renderWithProviders(<PasskeySignIn />);

    expect(offer).toHaveBeenCalledTimes(1);

    fireEvent.click(screen.getByRole('button', { name: 'Sign in with a passkey' }));
    await act(() => Promise.resolve());

    expect(hook.verify).toHaveBeenCalledTimes(1);
});

test('a verified passkey sends the member where the server said', async () => {
    const assign = vi.fn();
    vi.stubGlobal('location', { assign });
    renderWithProviders(<PasskeySignIn />);

    act(() => hook.options?.onSuccess?.({ redirect: 'https://example.test/home' }));
    expect(assign).toHaveBeenCalledWith('https://example.test/home');

    act(() => hook.options?.onSuccess?.({}));
    expect(assign).toHaveBeenLastCalledWith('/');
});

test('a passkey picked in the list signs the member in, and not once the page was left', async () => {
    const assign = vi.fn();
    vi.stubGlobal('location', { assign });
    anchored();
    offer.mockResolvedValue({ redirect: '/home' });
    renderWithProviders(<PasskeySignIn />);
    await act(() => Promise.resolve());
    expect(assign).toHaveBeenCalledWith('/home');

    let pick: (answer: { redirect: string }) => void = () => {};
    offer.mockReturnValue(new Promise((resolve) => (pick = resolve)));
    const { unmount } = renderWithProviders(<PasskeySignIn />);
    unmount();
    expect(offer.mock.lastCall![0].aborted).toBe(true);
    await act(async () => pick({ redirect: '/late' }));
    expect(assign).toHaveBeenCalledTimes(1);
});

test('a refusal that follows the member picking a passkey is shown', () => {
    renderWithProviders(<PasskeySignIn />);
    // Opening the browser's picker starts with a gesture on the page.
    fireEvent.pointerDown(document.body);

    act(() => hook.options?.onError?.(new Error('Unable to sign in with this account.')));

    expect(screen.getByRole('alert').textContent).toBe('Unable to sign in with this account.');
});

test('a refusal after a click alone is shown, without a pointer or a key', async () => {
    renderWithProviders(<PasskeySignIn />);

    screen.getByRole('button', { name: 'Sign in with a passkey' }).click();
    await act(() => Promise.resolve());
    act(() => hook.options?.onError?.(new Error('Unable to sign in with this account.')));

    expect(screen.getByRole('alert').textContent).toBe('Unable to sign in with this account.');
});

test('a failure while arming the picker stays quiet', () => {
    renderWithProviders(<PasskeySignIn />);

    act(() => hook.options?.onError?.(new Error('Failed to fetch')));

    expect(screen.queryByRole('alert')).toBeNull();
});

test('a refusal message clears when the button is tried again', async () => {
    renderWithProviders(<PasskeySignIn />);
    fireEvent.pointerDown(document.body);
    act(() => hook.options?.onError?.(new Error('Too Many Attempts.')));
    expect(screen.getByRole('alert').textContent).toBe('Too many attempts. Please wait a moment and try again.');

    fireEvent.click(screen.getByRole('button', { name: 'Sign in with a passkey' }));
    await act(() => Promise.resolve());

    expect(screen.queryByRole('alert')).toBeNull();
});
