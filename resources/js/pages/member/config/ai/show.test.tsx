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
    reloaded: [] as unknown[],
    replaced: [] as [string, unknown][],
}));
const http = vi.hoisted(() => ({ raised: [] as number[] }));

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@/components/confirm-dialog', () => ({ useConfirm: () => () => Promise.resolve(true) }));
vi.mock('@/lib/http-exception', () => ({ raiseHttpFailure: (status: number) => http.raised.push(status) }));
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
            post: (url: string, _data: unknown, options: { onSuccess?: () => void } = {}) => {
                inertia.routed.push(url);
                options.onSuccess?.();
            },
            get: () => {},
            reload: (options: unknown) => {
                inertia.reloaded.push(options);
            },
            replaceProp: (name: string, value: unknown) => {
                inertia.replaced.push([name, value]);
            },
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
const token = { id: 5, readOnly: true, settingsOnly: false, older: false, createdAt: '2026-12-01T00:00:00+09:00', lastUsedAt: null };

interface Posted {
    url: string;
    body: Record<string, unknown>;
    headers: Record<string, string>;
}
let posted: Posted[] = [];
let answer: { status: number; body: unknown } = { status: 201, body: { token: '3|minted', status: 'Access token issued.' } };

beforeEach(() => {
    inertia.sent = [];
    inertia.routed = [];
    inertia.reloaded = [];
    inertia.replaced = [];
    http.raised = [];
    posted = [];
    answer = { status: 201, body: { token: '3|minted', status: 'Access token issued.' } };
    vi.stubGlobal(
        'fetch',
        vi.fn((url: string, init: RequestInit) => {
            posted.push({ url, body: JSON.parse(String(init.body)) as Record<string, unknown>, headers: init.headers as Record<string, string> });

            const body = typeof answer.body === 'string' ? answer.body : JSON.stringify(answer.body);

            return Promise.resolve(new Response(body, { status: answer.status }));
        }),
    );
    inertia.page = {
        url: '/member/config/ai/7',
        props: {
            ...shared,
            account: { id: 7, name: 'Helper', imageUrl: null, avatarColor: null, isAi: true },
            selfIntroduction: null,
            groups: null,
            tokens: { tokens: [token], mcpEnabled: true, connections: 0, offersConnecting: true, offersSettingsOnly: true },
            calls: { brief: 'For the AI', destination: null, subscriptions: [], byAi: false, hearing: [], recent: [] },
            reauth: { password: true, totp: false, totpPaused: false, passkey: true, recoveryCodes: true },
        },
    };
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

test('revoking a token asks only for the confirmation', async () => {
    renderWithProviders(<AiAccountShow />);

    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Revoke' }));
    });

    expect(inertia.routed).toEqual(['/member/config/ai/7/tokens/5/delete']);
    expect(screen.queryByRole('dialog')).toBeNull();
});

async function confirmAndIssue(readOnly: boolean) {
    renderWithProviders(<AiAccountShow />);
    fireEvent.click(screen.getByRole('button', { name: 'Issue a token' }));
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Confirm with a passkey' }));
    });
    if (readOnly) {
        fireEvent.click(screen.getByText('Read-only: it can read but not post'));
    }
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Issue a token' }));
    });
}

test('issuing checks identity for this account, then sends the grant with the reach as JSON', async () => {
    renderWithProviders(<AiAccountShow />);
    expect(screen.queryByText('Read-only: it can read but not post')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Issue a token' }));
    expect(screen.getByText('Before you issue an access token for Helper, we will confirm it is you.')).toBeTruthy();
    cleanup();

    await confirmAndIssue(true);

    expect(posted).toHaveLength(1);
    expect(posted[0]).toMatchObject({ url: '/member/config/ai/7/tokens', body: { read_only: true, reauth_grant: 'g1' }, headers: { Accept: 'application/json' } });
    expect(inertia.sent).toEqual([]);
});

test('a token for the settings alone is asked for by itself', async () => {
    renderWithProviders(<AiAccountShow />);
    fireEvent.click(screen.getByRole('button', { name: 'Issue a token' }));
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Confirm with a passkey' }));
    });
    fireEvent.click(screen.getByText('Read-only: it can read but not post'));
    fireEvent.click(screen.getByText(/^Site settings only/));
    expect(screen.getByText(/once an administrator chooses/)).toBeTruthy();
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Issue a token' }));
    });

    expect(posted[0]?.body).toMatchObject({ read_only: false, settings_only: true });
});

test('the minted token and its message come from the answer, and only the list is fetched again', async () => {
    await confirmAndIssue(false);

    expect(screen.getByText('3|minted')).toBeTruthy();
    expect(inertia.replaced).toEqual([['flash', { status: 'Access token issued.', error: null }]]);
    expect(inertia.reloaded).toEqual([{ only: ['tokens'] }]);
    expect(screen.queryByText('Read-only: it can read but not post')).toBeNull();
    expect(screen.getByRole('button', { name: 'Issue a token' })).toBeTruthy();
});

test('the token is wiped from a page the back/forward cache keeps', async () => {
    await confirmAndIssue(false);

    act(() => {
        window.dispatchEvent(Object.assign(new Event('pagehide'), { persisted: true }));
    });

    expect(screen.queryByText('3|minted')).toBeNull();
});

test('a refused save shows no token, and its message comes from the answer, not a later request', async () => {
    answer = { status: 409, body: { status: 'A token was already issued with this identity check.' } };
    await confirmAndIssue(false);

    expect(screen.queryByText('Your new access token')).toBeNull();
    expect(inertia.replaced).toEqual([['flash', { status: 'A token was already issued with this identity check.', error: null }]]);
    expect(inertia.reloaded).toEqual([{ only: ['tokens'] }]);
});

test('a save the account refuses shows its reason as an error', async () => {
    answer = { status: 409, body: { error: 'This AI account cannot be given a token right now.' } };
    await confirmAndIssue(false);

    expect(inertia.replaced).toEqual([['flash', { status: null, error: 'This AI account cannot be given a token right now.' }]]);
});

test('a lapsed grant reopens the identity check with its notice and resends after it', async () => {
    answer = { status: 422, body: { message: 'x', errors: { reauth: ['Some time has passed, so please confirm it is you again.'] } } };
    await confirmAndIssue(false);

    expect(screen.getByText('Some time has passed, so please confirm it is you again.')).toBeTruthy();
    answer = { status: 201, body: { token: '4|again' } };
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Confirm with a passkey' }));
    });

    expect(posted).toHaveLength(2);
    expect(screen.getByText('4|again')).toBeTruthy();
});

test('any other answer raises the shared error dialog and shows nothing', async () => {
    answer = { status: 500, body: {} };
    await confirmAndIssue(false);

    expect(http.raised).toEqual([500]);
    expect(screen.queryByText('Your new access token')).toBeNull();
    expect(inertia.reloaded).toEqual([]);
    expect(inertia.replaced).toEqual([]);
});

test('revoking the just-issued token takes it off the page, and revoking another leaves it', async () => {
    const revokeListed = async () => {
        await act(async () => {
            fireEvent.click(screen.getAllByRole('button', { name: 'Revoke' })[0]!);
        });
    };
    // Shares the revoked id's leading digit, so only the delimiter tells them apart.
    answer = { status: 201, body: { token: `${token.id}${token.id}|minted`, status: 'Access token issued.' } };
    await confirmAndIssue(false);
    await revokeListed();
    expect(screen.getByText(`${token.id}${token.id}|minted`)).toBeTruthy();
    cleanup();

    answer = { status: 201, body: { token: `${token.id}|minted`, status: 'Access token issued.' } };
    await confirmAndIssue(false);
    await revokeListed();
    expect(screen.queryByText(`${token.id}|minted`)).toBeNull();
});

test('an answer that is not JSON raises the shared error dialog', async () => {
    answer = { status: 201, body: '<html>' };
    await confirmAndIssue(false);

    expect(http.raised).toEqual([201]);
    expect(screen.queryByRole('dialog')).toBeNull();
});

test('the token is gone before the back/forward cache takes its copy of the page', async () => {
    await confirmAndIssue(false);

    // Outside act(): React would otherwise render on its own schedule, after the copy is taken.
    window.dispatchEvent(Object.assign(new Event('pagehide'), { persisted: true }));

    expect(screen.queryByText('3|minted')).toBeNull();
});

test('a signed-out answer goes to the login page', async () => {
    const assign = vi.fn();
    vi.stubGlobal('location', { ...window.location, assign });
    answer = { status: 401, body: { message: 'Unauthenticated.' } };
    await confirmAndIssue(false);

    expect(assign).toHaveBeenCalledWith('/login');
});

test('a 422 that is not about the identity check raises the shared error dialog, not the check again', async () => {
    answer = { status: 422, body: { message: 'x', errors: { read_only: ['The read only field must be true or false.'] } } };
    await confirmAndIssue(false);

    expect(http.raised).toEqual([422]);
    expect(screen.queryByRole('dialog')).toBeNull();
});

test('a send that never reached the server raises the shared error dialog', async () => {
    vi.stubGlobal('fetch', vi.fn(() => Promise.reject(new TypeError('Failed to fetch'))));
    await confirmAndIssue(false);

    expect(http.raised).toEqual([0]);
    expect(screen.queryByText('Your new access token')).toBeNull();
});

test('a group is chosen for calls without a name by its own box', async () => {
    (inertia.page.props as unknown as { calls: { hearing: unknown[] } }).calls.hearing = [
        { id: 3, name: 'Home', on: false },
        { id: 4, name: 'Office', on: true },
    ];
    renderWithProviders(<AiAccountShow />);

    expect((screen.getByRole('checkbox', { name: 'Office' }) as HTMLInputElement).checked).toBe(true);
    await act(async () => {
        fireEvent.click(screen.getByRole('checkbox', { name: 'Home' }));
    });
    expect(inertia.routed).toEqual(['/member/config/ai/7/calls/groups/3']);
});
