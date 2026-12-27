import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { useRef, useState } from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import ConfigWithdrawal from './withdrawal';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

type Errors = Record<string, string>;
interface Sent {
    url: string;
    data: Record<string, string | boolean>;
    onError?: (errors: Errors) => void;
}

const inertia = vi.hoisted(() => ({ sent: [] as Sent[] }));
const passkeys = vi.hoisted(() => ({ grants: [] as string[], pending: null as null | Promise<unknown> }));

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@laravel/passkeys', async (original) => ({
    ...(await original<typeof import('@laravel/passkeys')>()),
    Passkeys: {
        isSupported: () => true,
        verify: () => passkeys.pending ?? Promise.resolve({ grant: passkeys.grants.shift(), expiresIn: 600 }),
    },
}));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    usePage: () => ({ props: { auth: { user: { email: 'me@example.com' } } } }),
    useForm: <T extends Record<string, string | boolean>>(initial: T) => {
        const [data, setAll] = useState(initial);
        const transform = useRef<(d: T) => Record<string, string | boolean>>((d) => d);

        return {
            data,
            setData: (key: keyof T, value: string | boolean) => setAll((current) => ({ ...current, [key]: value })),
            transform: (fn: (d: T) => Record<string, string | boolean>) => {
                transform.current = fn;
            },
            post: (url: string, options: { onError?: (errors: Errors) => void }) => {
                inertia.sent.push({ url, data: transform.current(data), onError: options.onError });
            },
            processing: false,
            errors: {},
        };
    },
}));

beforeEach(() => {
    inertia.sent = [];
    passkeys.grants = ['g1', 'g2'];
    passkeys.pending = null;
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
});

const STATE = { password: true, totp: true, totpPaused: false, passkey: true, recoveryCodes: true };

async function confirmWithPasskey() {
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Confirm with a passkey' }));
    });
}

test('an account the check refuses is told so and offered nothing to press', () => {
    renderWithProviders(<ConfigWithdrawal reauth={STATE} ownsAiAccounts={false} heldBecause={null} withdrawable={false} withdrawalStarted={false} />);

    expect(screen.getByText("This account cannot withdraw: it is an administrator or the site's first member.")).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Proceed to withdrawal' })).toBeNull();
});

test('a withdrawal already started says so rather than why the account cannot withdraw', () => {
    renderWithProviders(<ConfigWithdrawal reauth={STATE} ownsAiAccounts={false} heldBecause={null} withdrawable={false} withdrawalStarted />);

    expect(screen.getByText('The withdrawal of this account has already started. If it does not finish, ask the site administrator.')).toBeTruthy();
    expect(screen.queryByText("This account cannot withdraw: it is an administrator or the site's first member.")).toBeNull();
    expect(screen.queryByRole('button', { name: 'Proceed to withdrawal' })).toBeNull();
});

test('the confirmation opens after the check and is sent with the grant', async () => {
    renderWithProviders(<ConfigWithdrawal reauth={STATE} ownsAiAccounts={false} heldBecause={null} withdrawable withdrawalStarted={false} />);
    expect(screen.queryByLabelText('Yes, delete my account.')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Proceed to withdrawal' }));
    expect(screen.getByText('Before you withdraw, we will confirm it is you.')).toBeTruthy();
    await confirmWithPasskey();

    fireEvent.click(screen.getByLabelText('Yes, delete my account.'));
    act(() => {
        fireEvent.click(screen.getByRole('button', { name: 'Withdraw from this site' }));
    });

    expect(inertia.sent).toHaveLength(1);
    expect(inertia.sent[0]).toMatchObject({ url: '/member/config/withdrawal', data: { confirm: true, reauth_grant: 'g1' } });

    act(() => inertia.sent[0]?.onError?.({ reauth: 'Some time has passed, so please confirm it is you again.' }));
    await confirmWithPasskey();
    expect(inertia.sent).toHaveLength(2);
    expect(inertia.sent[1]?.data).toMatchObject({ confirm: true, reauth_grant: 'g2' });
});
