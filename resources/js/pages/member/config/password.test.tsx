import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { useRef, useState } from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import ConfigPassword from './password';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

type Errors = Record<string, string>;
interface Sent {
    url: string;
    data: Record<string, string>;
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
    useForm: <T extends Record<string, string>>(initial: T) => {
        const [data, setAll] = useState(initial);
        const transform = useRef<(d: T) => Record<string, string>>((d) => d);

        return {
            data,
            setData: (key: keyof T, value: string) => setAll((current) => ({ ...current, [key]: value })),
            transform: (fn: (d: T) => Record<string, string>) => {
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

async function startAndType(password: string) {
    renderWithProviders(<ConfigPassword loginName="me@example.com" endsPrepared={false} byMail reauth={STATE} />);
    expect(screen.queryByLabelText('New password')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Change your password' }));
    expect(screen.getByText('Before you change your password, we will confirm it is you.')).toBeTruthy();
    await confirmWithPasskey();
    fireEvent.change(screen.getByLabelText('New password'), { target: { value: password } });
    fireEvent.change(screen.getByLabelText('New password (confirm)'), { target: { value: password } });
}

function submit() {
    act(() => {
        fireEvent.click(screen.getByRole('button', { name: 'Save' }));
    });
}

test('the form opens after the check and sends the grant with the new password', async () => {
    await startAndType('a-fresh-password');

    submit();

    expect(inertia.sent).toHaveLength(1);
    expect(inertia.sent[0]).toMatchObject({
        url: '/member/config/password',
        data: { password: 'a-fresh-password', password_confirmation: 'a-fresh-password', reauth_grant: 'g1' },
    });
});

test('the form names the account a password manager should update, without sending it', async () => {
    await startAndType('a-fresh-password');

    const username = document.getElementById('password_change_username') as HTMLInputElement;
    expect(username.value).toBe('me@example.com');
    expect(username.autocomplete).toBe('username');
    expect(username.name).toBe('');
    expect((screen.getByLabelText('New password') as HTMLInputElement).autocomplete).toBe('new-password');
    expect((screen.getByLabelText('New password (confirm)') as HTMLInputElement).autocomplete).toBe('new-password');
});

test('a grant the server refused asks again and resends once, keeping what was typed', async () => {
    await startAndType('a-fresh-password');
    submit();

    act(() => inertia.sent[0]?.onError?.({ reauth: 'Some time has passed, so please confirm it is you again.' }));
    await confirmWithPasskey();

    expect(inertia.sent).toHaveLength(2);
    expect(inertia.sent[1]?.data).toMatchObject({ password: 'a-fresh-password', reauth_grant: 'g2' });
});

test('a grant that ran out on this clock asks again before anything is sent', async () => {
    vi.useFakeTimers({ toFake: ['Date'] });
    await startAndType('a-fresh-password');
    vi.setSystemTime(Date.now() + 600_000);

    submit();

    expect(inertia.sent).toHaveLength(0);
    await confirmWithPasskey();
    expect(inertia.sent[0]?.data).toMatchObject({ reauth_grant: 'g2' });
});
