import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { useRef, useState } from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import ConfigEmail from './email';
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

async function startAndType(address: string) {
    renderWithProviders(<ConfigEmail email="old@example.com" reauth={STATE} />);
    expect(screen.queryByLabelText('New email address')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Change your email address' }));
    await confirmWithPasskey();
    fireEvent.change(screen.getByLabelText('New email address'), { target: { value: address } });
}

function submit() {
    act(() => {
        fireEvent.click(screen.getByRole('button', { name: 'Send a confirmation email' }));
    });
}

test('the form opens after the check and sends the grant with the address', async () => {
    await startAndType('new@example.com');

    submit();

    expect(inertia.sent).toHaveLength(1);
    expect(inertia.sent[0]).toMatchObject({ url: '/member/config/email', data: { new_email: 'new@example.com', reauth_grant: 'g1' } });
});

test('a grant that ran out on this clock asks again and then sends once, keeping the address', async () => {
    vi.useFakeTimers({ toFake: ['Date'] });
    await startAndType('new@example.com');
    vi.setSystemTime(Date.now() + 600_000);

    submit();

    expect(inertia.sent).toHaveLength(0);
    expect(screen.getByRole('status').textContent).toBe('Some time has passed, so please confirm it is you again.');
    await confirmWithPasskey();
    expect(inertia.sent).toHaveLength(1);
    expect(inertia.sent[0]?.data).toMatchObject({ new_email: 'new@example.com', reauth_grant: 'g2' });
});

test('a grant the server refused asks again with its reason and resends once', async () => {
    await startAndType('new@example.com');
    submit();

    act(() => inertia.sent[0]?.onError?.({ reauth: 'Some time has passed, so please confirm it is you again.' }));
    expect(screen.getByRole('status').textContent).toBe('Some time has passed, so please confirm it is you again.');
    await confirmWithPasskey();

    expect(inertia.sent).toHaveLength(2);
    expect(inertia.sent[1]?.data).toMatchObject({ new_email: 'new@example.com', reauth_grant: 'g2' });
    expect(screen.queryByRole('dialog')).toBeNull();
});

test('closing the reopened dialog sends nothing until the next save', async () => {
    await startAndType('new@example.com');
    submit();
    act(() => inertia.sent[0]?.onError?.({ reauth: 'Some time has passed, so please confirm it is you again.' }));

    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    expect(inertia.sent).toHaveLength(1);
    fireEvent.click(screen.getByRole('button', { name: 'Send a confirmation email' }));
    await confirmWithPasskey();

    expect(inertia.sent).toHaveLength(2);
});

test('closing the dialog while its check is on the way sends nothing when the check passes', async () => {
    await startAndType('new@example.com');
    submit();
    act(() => inertia.sent[0]?.onError?.({ reauth: 'Some time has passed, so please confirm it is you again.' }));
    let pass: (reply: unknown) => void = () => {};
    passkeys.pending = new Promise((resolve) => {
        pass = resolve;
    });

    await confirmWithPasskey();
    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    await act(async () => pass({ grant: 'g2', expiresIn: 600 }));

    expect(inertia.sent).toHaveLength(1);
});

test('a field error leaves the form as it was', async () => {
    await startAndType('taken@example.com');
    submit();

    act(() => inertia.sent[0]?.onError?.({ new_email: 'The address is already in use.' }));

    expect(screen.queryByRole('dialog')).toBeNull();
    expect((screen.getByLabelText('New email address') as HTMLInputElement).value).toBe('taken@example.com');
});
