import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import Login from './login';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@/altcha', () => ({}));
vi.mock('@laravel/passkeys/react', () => ({
    usePasskeyVerify: () => ({ verify: vi.fn(), isLoading: false, error: null, errorInstance: null, isSupported: true }),
}));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children }: { href: string; children?: ReactNode }) => <a href={href}>{children}</a>,
    router: { post: vi.fn() },
    useForm: () => ({ data: { email: '', password: '', altcha: '' }, setData: vi.fn(), post: page.post, processing: false, errors: {}, reset: vi.fn() }),
    usePage: () => ({ props: { flash: page.flash, locale: 'en', name: 'OpenPNE', snsLogo: { color: '#1d4ed8', square: null, wide: null }, terms: {}, externalOnly: page.externalOnly } }),
}));

const page = vi.hoisted(() => ({ flash: {} as { status?: string; error?: string }, post: vi.fn(), externalOnly: false }));

afterEach(() => {
    cleanup();
    page.flash = {};
    page.externalOnly = false;
    page.post.mockReset();
    vi.unstubAllGlobals();
    vi.useRealTimers();
});

test('the email field anchors the browser passkey picker', () => {
    // The client arms conditional mediation only where an autocomplete ends in `webauthn`.
    renderWithProviders(<Login loginMessage={null} />);

    expect(screen.getByLabelText('Email').getAttribute('autocomplete')).toBe('email webauthn');
});

test('the form offers no remember-me choice', () => {
    renderWithProviders(<Login loginMessage={null} />);

    expect(screen.getByLabelText('Password')).toBeTruthy();
    expect(screen.queryByRole('checkbox')).toBeNull();
});

test('a site signed in to by its providers alone shows them and no field', () => {
    page.externalOnly = true;
    renderWithProviders(<Login loginMessage={null} providers={[{ key: 'company', name: 'Example' }]} />);

    expect(screen.getByRole('link', { name: 'Sign in with Example' }).getAttribute('href')).toContain('/login/with/company');
    expect(screen.queryByRole('textbox')).toBeNull();
    expect(screen.queryByLabelText('Password')).toBeNull();
});

test('an error flash reads as an alert, not as a success', () => {
    page.flash = { error: 'This sign-in is no longer valid. Please sign in again.' };
    renderWithProviders(<Login loginMessage={null} />);

    expect(screen.getByRole('alert').textContent).toBe('This sign-in is no longer valid. Please sign in again.');
    expect(screen.queryByRole('status')).toBeNull();
});

/** A browser that offers passkeys, on a site whose answer about them comes when it is let go. */
function slowOptions(): (response: Response) => void {
    let answer: (response: Response) => void = () => {};
    vi.stubGlobal('PublicKeyCredential', Object.assign(() => {}, { isConditionalMediationAvailable: async () => true }));
    vi.stubGlobal(
        'fetch',
        vi.fn(() => new Promise<Response>((resolve) => (answer = resolve))),
    );

    return (response) => answer(response);
}

test('the password goes once, after the answer about passkeys', async () => {
    const answer = slowOptions();
    renderWithProviders(<Login loginMessage={null} />);
    await act(() => new Promise((resolve) => setTimeout(resolve)));
    expect(fetch).toHaveBeenCalledWith('/passkeys/login/options', expect.anything());

    const button = screen.getByRole('button', { name: 'Sign in' });
    fireEvent.submit(button.closest('form')!);
    fireEvent.submit(button.closest('form')!);
    await act(() => new Promise((resolve) => setTimeout(resolve)));
    expect(page.post).not.toHaveBeenCalled();
    expect(button).toHaveProperty('disabled', true);
    expect(screen.getByRole('button', { name: 'Sign in with a passkey' })).toHaveProperty('disabled', true);

    // A refusal ends the wait too.
    answer(new Response('{}', { status: 500 }));
    await act(() => new Promise((resolve) => setTimeout(resolve)));
    expect(page.post).toHaveBeenCalledTimes(1);
});

test('the password goes though nothing is ever answered about passkeys', async () => {
    slowOptions();
    renderWithProviders(<Login loginMessage={null} />);
    await act(() => new Promise((resolve) => setTimeout(resolve)));
    vi.useFakeTimers();

    fireEvent.submit(screen.getByRole('button', { name: 'Sign in' }).closest('form')!);
    await act(() => vi.advanceTimersByTimeAsync(10_000));
    expect(page.post).toHaveBeenCalledTimes(1);

    // The next press, after a wrong password, does not wait again.
    fireEvent.submit(screen.getByRole('button', { name: 'Sign in' }).closest('form')!);
    await act(() => vi.advanceTimersByTimeAsync(0));
    expect(page.post).toHaveBeenCalledTimes(2);
});

test('a login that was still waiting is not sent once the page was left', async () => {
    const answer = slowOptions();
    const { unmount } = renderWithProviders(<Login loginMessage={null} />);
    await act(() => new Promise((resolve) => setTimeout(resolve)));
    fireEvent.submit(screen.getByRole('button', { name: 'Sign in' }).closest('form')!);
    unmount();

    answer(new Response('{}', { status: 500 }));
    await act(() => new Promise((resolve) => setTimeout(resolve)));

    expect(page.post).not.toHaveBeenCalled();
});

test('a login on a second visit also waits for the request of the first', async () => {
    const first = slowOptions();
    const { unmount } = renderWithProviders(<Login loginMessage={null} />);
    await act(() => new Promise((resolve) => setTimeout(resolve)));
    unmount();
    vi.stubGlobal('fetch', vi.fn(async () => new Response('{}', { status: 500 })));
    renderWithProviders(<Login loginMessage={null} />);
    await act(() => new Promise((resolve) => setTimeout(resolve)));

    fireEvent.submit(screen.getByRole('button', { name: 'Sign in' }).closest('form')!);
    await act(() => new Promise((resolve) => setTimeout(resolve)));
    expect(page.post).not.toHaveBeenCalled();

    first(new Response('{}', { status: 500 }));
    await act(() => new Promise((resolve) => setTimeout(resolve)));
    expect(page.post).toHaveBeenCalledTimes(1);
});
