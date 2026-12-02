import { act, cleanup, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import ConfigRecoveryCodes from './recovery-codes';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const CODES = ['aaaaa-11111', 'bbbbb-22222'];

const page = vi.hoisted(() => ({ flash: {} as Record<string, unknown>, user: { hasTwoFactor: false, hasPasskey: true } }));
vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ flash: page.flash, props: { auth: { user: page.user } } }),
    useForm: <T extends object>(data: T) => ({
        data,
        errors: {},
        processing: false,
        setData: () => {},
        post: () => {},
        clearErrors: () => {},
        resetAndClearErrors: () => {},
    }),
    Link: ({ href, children }: { href: string; children?: ReactNode }) => <a href={href}>{children}</a>,
    Head: () => null,
}));

const passkeys = vi.hoisted(() => ({ supported: true }));
vi.mock('@laravel/passkeys', async (original) => ({
    ...(await original<typeof import('@laravel/passkeys')>()),
    Passkeys: { isSupported: () => passkeys.supported, verify: async () => ({}) },
}));

afterEach(() => {
    cleanup();
    page.flash = {};
    passkeys.supported = true;
});

const props = { hasTotp: false, hasPasskey: true, count: 8, arrivedFrom: null } as const;

function transition(type: 'pageshow' | 'pagehide', persisted: boolean): Event {
    return Object.assign(new Event(type), { persisted });
}

test('codes handed over as page flash are listed with the way back', () => {
    page.flash = { recoveryCodes: CODES };
    renderWithProviders(<ConfigRecoveryCodes {...props} arrivedFrom="passkey" />);

    expect(screen.getByText(CODES[0]!)).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Back to passkeys' }).getAttribute('href')).toBe('/member/config/passkeys');
    expect(screen.queryByRole('button', { name: 'Create new codes' })).toBeNull();
});

test('the back/forward cache storing or restoring the page wipes the codes', () => {
    for (const type of ['pagehide', 'pageshow'] as const) {
        page.flash = { recoveryCodes: CODES };
        renderWithProviders(<ConfigRecoveryCodes {...props} />);

        act(() => {
            window.dispatchEvent(transition(type, false));
        });
        expect(screen.queryByText(CODES[0]!)).not.toBeNull();

        act(() => {
            window.dispatchEvent(transition(type, true));
        });
        expect(screen.queryByText(CODES[0]!)).toBeNull();
        cleanup();
    }
});

test('the form reads create with no codes left and create new with some', () => {
    const none = renderWithProviders(<ConfigRecoveryCodes {...props} count={0} />);
    expect(screen.getByRole('button', { name: 'Create codes' })).toBeTruthy();
    expect(screen.getByText('You have no usable recovery codes. Create some in case you can no longer use your passkey or authenticator app.')).toBeTruthy();
    none.unmount();

    renderWithProviders(<ConfigRecoveryCodes {...props} count={3} />);
    expect(screen.getByRole('button', { name: 'Create new codes' })).toBeTruthy();
    expect(screen.queryByText('You have no usable recovery codes. Create some in case you can no longer use your passkey or authenticator app.')).toBeNull();
});

test('a member holding no second factor gets no form', () => {
    renderWithProviders(<ConfigRecoveryCodes hasTotp={false} hasPasskey={false} count={0} arrivedFrom={null} />);

    expect(screen.queryByRole('button', { name: 'Create codes' })).toBeNull();
    expect(screen.getByText('Recovery codes come with a passkey or an authenticator app. Set one up first.')).toBeTruthy();
});

test('a passkey-only member proves with a passkey alone, or is told the device cannot', () => {
    const supported = renderWithProviders(<ConfigRecoveryCodes {...props} />);
    expect(screen.getByRole('button', { name: 'Confirm with a passkey' })).toBeTruthy();
    expect(screen.queryByLabelText('Current password')).toBeNull();
    expect(screen.getByRole('button', { name: 'Create new codes' })).toBeTruthy();
    supported.unmount();

    passkeys.supported = false;
    renderWithProviders(<ConfigRecoveryCodes {...props} />);
    expect(screen.queryByRole('button', { name: 'Confirm with a passkey' })).toBeNull();
    expect(screen.queryByLabelText('Current password')).toBeNull();
    expect(screen.getByText('This device cannot use passkeys. Please use a device that can.')).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Create new codes' })).toBeNull();
});

test('codes flashed by the redirect back to this same page are listed', () => {
    const view = renderWithProviders(<ConfigRecoveryCodes {...props} />);
    expect(screen.queryByText(CODES[0]!)).toBeNull();

    page.flash = { recoveryCodes: CODES };
    view.rerender(<ConfigRecoveryCodes {...props} />);

    expect(screen.getByText(CODES[0]!)).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Done' }).getAttribute('href')).toBe('/member/config/recovery-codes');
});

test('a flash-less update to this same page keeps the shown set', () => {
    page.flash = { recoveryCodes: CODES };
    const view = renderWithProviders(<ConfigRecoveryCodes {...props} />);
    expect(screen.getByText(CODES[0]!)).toBeTruthy();

    page.flash = {};
    view.rerender(<ConfigRecoveryCodes {...props} />);

    expect(screen.getByText(CODES[0]!)).toBeTruthy();
});

test('a totp holder is asked for the password and the next code after a confirm', () => {
    page.user = { hasTwoFactor: true, hasPasskey: false };
    renderWithProviders(<ConfigRecoveryCodes hasTotp hasPasskey={false} count={0} arrivedFrom="mfa" />);

    expect(screen.getByLabelText('Current password')).toBeTruthy();
    expect(screen.getByText('Enter the next code your authenticator app shows.')).toBeTruthy();
    page.user = { hasTwoFactor: false, hasPasskey: true };
});

test('the page suggests a second device and keeping the codes safe', () => {
    renderWithProviders(<ConfigRecoveryCodes {...props} />);

    expect(screen.getByText('In case you lose a device, set up a passkey or an authenticator app on another device too, and keep your recovery codes somewhere safe.')).toBeTruthy();
});
