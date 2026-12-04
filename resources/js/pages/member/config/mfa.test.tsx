import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import ConfigMfa from './mfa';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const forms = vi.hoisted(() => ({
    user: { id: 1 } as Record<string, unknown>,
    reset: [] as string[][],
    transform: null as ((data: Record<string, string>) => Record<string, string>) | null,
}));

vi.mock('@laravel/passkeys', async (original) => ({
    ...(await original<typeof import('@laravel/passkeys')>()),
    Passkeys: { isSupported: () => true, verify: async () => ({}) },
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ component: 'member/config/mfa', url: '/member/config/mfa', props: { auth: { user: forms.user }, locale: 'en' } }),
    Link: ({ href, children, ...rest }: { href: string; children?: ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    Head: () => null,
    router: { visit: () => {}, post: () => {} },
    useForm: (data: Record<string, unknown>) => ({
        data,
        errors: {},
        processing: false,
        setData: () => {},
        post: () => {},
        reset: () => {},
        clearErrors: () => {},
        resetAndClearErrors: (...fields: string[]) => forms.reset.push(fields),
        transform: (fn: (data: Record<string, string>) => Record<string, string>) => {
            forms.transform = fn;
        },
    }),
}));

afterEach(() => {
    cleanup();
    forms.user = { id: 1 };
    forms.reset = [];
    forms.transform = null;
});

const WITH_PASSKEY = 'Signing in with your password will still ask for your passkey. Your recovery codes will stop working.';
const WITHOUT = 'Your password alone will sign you in again. Your recovery codes will stop working too.';

test.each([
    { hasPasskey: true, said: WITH_PASSKEY, unsaid: WITHOUT },
    { hasPasskey: false, said: WITHOUT, unsaid: WITH_PASSKEY },
])('removing the app says what a password sign-in still asks (passkey $hasPasskey)', ({ hasPasskey, said, unsaid }) => {
    renderWithProviders(<ConfigMfa state="enabled" hasPasskey={hasPasskey} reauth={{ password: true, totp: true, totpPaused: false, passkey: hasPasskey, recoveryCodes: true }} />);

    expect(screen.getByText(said)).toBeTruthy();
    expect(screen.queryByText(unsaid)).toBeNull();
});

test('a passkey proof on the confirm form keeps the code being confirmed, and a recovery code is sent', async () => {
    forms.user = { id: 1, hasTwoFactor: false, hasPasskey: true };
    const { container } = renderWithProviders(<ConfigMfa state="pending" qrCode="" secret="ABC" requiresPassword />);

    fireEvent.click(screen.getByRole('button', { name: 'Confirm with a passkey instead' }));
    await act(() => Promise.resolve());

    expect(forms.reset.flat()).not.toContain('code');

    fireEvent.submit(container.querySelector('form')!);
    expect(forms.transform?.({ code: '123456', current_password: 'pw', recovery_code: 'aaaaa-bbbbb' })).toEqual({
        code: '123456',
        current_password: 'pw',
        recovery_code: 'aaaaa-bbbbb',
    });
    expect(forms.transform?.({ code: '123456', current_password: '', recovery_code: '' })).toEqual({ code: '123456' });
});
