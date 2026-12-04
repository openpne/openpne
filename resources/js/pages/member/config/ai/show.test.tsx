import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import AiAccountShow from './show';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

type Errors = Record<string, string>;
interface Sent {
    url: string;
    data: Record<string, unknown>;
    onSuccess?: () => void;
    onError?: (errors: Errors) => void;
}

const inertia = vi.hoisted(() => ({
    page: {} as { url: string; props: Record<string, unknown> },
    sent: [] as Sent[],
    routed: [] as string[],
}));

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@/components/confirm-dialog', () => ({ useConfirm: () => () => Promise.resolve(true) }));
vi.mock('@laravel/passkeys', async (original) => ({
    ...(await original<typeof import('@laravel/passkeys')>()),
    Passkeys: { isSupported: () => true, verify: () => Promise.resolve({ grant: 'g1', expiresIn: 300 }) },
}));
vi.mock('@inertiajs/react', async () => {
    const { useRef, useState } = await import('react');

    return {
        usePage: () => inertia.page,
        Link: ({ href, children }: { href: string; children?: ReactNode }) => <a href={href}>{children}</a>,
        Head: () => null,
        router: {
            post: (url: string) => {
                inertia.routed.push(url);
            },
            get: () => {},
        },
        useForm: <T extends Record<string, unknown>>(initial: T) => {
            const [data, setAll] = useState(initial);
            const transform = useRef<(d: T) => Record<string, unknown>>((d) => d);

            return {
                data,
                errors: {},
                processing: false,
                setData: (key: keyof T, value: T[keyof T]) => setAll((held) => ({ ...held, [key]: value })),
                setDefaults: () => {},
                reset: () => setAll(initial),
                delete: () => {},
                transform: (fn: (d: T) => Record<string, unknown>) => {
                    transform.current = fn;
                },
                post: (url: string, options: { onSuccess?: () => void; onError?: (errors: Errors) => void } = {}) => {
                    inertia.sent.push({ url, data: transform.current(data), onSuccess: options.onSuccess, onError: options.onError });
                },
            };
        },
    };
});

const shared = { locale: 'en', timezone: 'Asia/Tokyo', imageUpload: { accept: 'image/png', shrink: null }, auth: { user: { id: 1, name: 'Rin' } } };
const token = { id: 5, readOnly: true, createdAt: '2026-12-01T00:00:00+09:00', lastUsedAt: null };

beforeEach(() => {
    inertia.sent = [];
    inertia.routed = [];
    inertia.page = {
        url: '/member/config/ai/7',
        props: {
            ...shared,
            account: { id: 7, name: 'Helper', imageUrl: null, avatarColor: null, isAi: true },
            selfIntroduction: null,
            groups: null,
            tokens: { tokens: [token], mcpEnabled: true, newToken: null, connections: 0 },
            reauth: { password: true, totp: false, totpPaused: false, passkey: true, recoveryCodes: true },
        },
    };
});

afterEach(() => {
    cleanup();
});

test('revoking a token asks only for the confirmation', async () => {
    renderWithProviders(<AiAccountShow />);

    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Revoke' }));
    });

    expect(inertia.routed).toEqual(['/member/config/ai/7/tokens/5/delete']);
    expect(screen.queryByRole('dialog')).toBeNull();
});

test('issuing checks identity for this account, then sends the grant with the reach', async () => {
    renderWithProviders(<AiAccountShow />);
    expect(screen.queryByText('Read-only: it can read but not post')).toBeNull();

    fireEvent.click(screen.getByRole('button', { name: 'Issue a token' }));
    expect(screen.getByText('Before you issue an access token for Helper, we will confirm it is you.')).toBeTruthy();
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Confirm with a passkey' }));
    });
    fireEvent.click(screen.getByText('Read-only: it can read but not post'));
    act(() => {
        fireEvent.click(screen.getByRole('button', { name: 'Issue a token' }));
    });

    expect(inertia.sent).toHaveLength(1);
    expect(inertia.sent[0]).toMatchObject({ url: '/member/config/ai/7/tokens', data: { read_only: true, reauth_grant: 'g1' } });

    act(() => inertia.sent[0]?.onSuccess?.());
    expect(screen.queryByText('Read-only: it can read but not post')).toBeNull();
    expect(screen.getByRole('button', { name: 'Issue a token' })).toBeTruthy();
});
