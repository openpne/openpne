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

const dialog = vi.hoisted(() => ({ last: null as Record<string, unknown> | null }));

vi.mock('@/components/reauth-dialog', () => ({
    ReauthDialog: (props: Record<string, unknown>) => {
        dialog.last = props;

        return null;
    },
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
    dialog.last = null;
});

const REAUTH = { password: true, totp: false, totpPaused: false, passkey: false, recoveryCodes: false };

function confirmCheck(expiresIn: number): void {
    const onConfirmed = dialog.last?.onConfirmed as (grant: { id: string; expiresAt: number }, reply: Record<string, unknown>) => void;
    act(() => onConfirmed({ id: 'grant-1', expiresAt: Date.now() + expiresIn }, { qrCode: 'data:image/png;base64,AA', secret: 'ABC', version: 4 }));
}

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

test('the set-up shows the secret from the check answer, checks the version it drew next, and confirms with the grant', () => {
    const { container } = renderWithProviders(<ConfigMfa state="pending" version={3} reauth={REAUTH} />);

    expect(screen.getByText('The set-up was not finished. Start it again to show a new QR code.')).toBeTruthy();
    expect(dialog.last?.subject).toBe('3');

    confirmCheck(60_000);
    expect(screen.getByText('ABC')).toBeTruthy();
    expect(dialog.last?.subject).toBe('4');

    fireEvent.submit(container.querySelector('form')!);
    expect(forms.transform?.({ code: '123456', reauth_grant: '' })).toEqual({ code: '123456', reauth_grant: 'grant-1' });
});

test('a grant that lapsed on the page opens the check again without sending', () => {
    const { container } = renderWithProviders(<ConfigMfa state="disabled" version={0} reauth={REAUTH} recoveryCodesWentWithIt={false} />);

    confirmCheck(-1);
    fireEvent.submit(container.querySelector('form')!);

    expect(forms.transform).toBeNull();
    expect(screen.queryByText('ABC')).toBeNull();
    expect(dialog.last?.open).toBe(true);
    expect(dialog.last?.notice).toBe('Some time has passed, so please confirm it is you again.');
});

test.each(['pagehide', 'pageshow'])('the back/forward cache keeps no secret (%s)', (type) => {
    renderWithProviders(<ConfigMfa state="disabled" version={0} reauth={REAUTH} recoveryCodesWentWithIt={false} />);
    confirmCheck(60_000);
    expect(screen.getByText('ABC')).toBeTruthy();

    act(() => {
        window.dispatchEvent(Object.assign(new Event(type), { persisted: false }));
    });
    expect(screen.getByText('ABC')).toBeTruthy();

    act(() => {
        window.dispatchEvent(Object.assign(new Event(type), { persisted: true }));
    });
    expect(screen.queryByText('ABC')).toBeNull();
    expect(dialog.last?.subject).toBe('4');
});
