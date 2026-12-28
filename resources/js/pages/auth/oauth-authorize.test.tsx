import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import OAuthAuthorize from './oauth-authorize';
import type { ReauthState } from '@/lib/reauth-methods';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

const passkeys = vi.hoisted(() => ({ grants: [] as string[] }));
const page = vi.hoisted(() => ({ errors: {} as Record<string, string>, once: {} as Record<string, unknown> }));

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@laravel/passkeys', async (original) => ({
    ...(await original<typeof import('@laravel/passkeys')>()),
    Passkeys: {
        isSupported: () => true,
        configure: () => {},
        verify: () => Promise.resolve({ grant: passkeys.grants.shift(), expiresIn: 300 }),
    },
}));
vi.mock('@/layouts/auth-layout', () => ({ AuthLayout: ({ children }: { children: ReactNode }) => children }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router: { visit: vi.fn() },
    usePage: () => ({ props: { auth: { user: { email: 'me@example.com' } }, flash: {}, errors: page.errors }, flash: page.once }),
}));

const READ_ONLY = 'Read-only: it can read but not post';
let sent: Record<string, FormDataEntryValue>[] = [];

// A native form post leaves the page; the test keeps what it would have carried instead.
const keep = (event: SubmitEvent) => {
    if (!event.defaultPrevented && event.target instanceof HTMLFormElement && event.target.querySelector('[name="reauth_grant"]')) {
        sent.push(Object.fromEntries(new FormData(event.target)));
    }
    event.preventDefault();
};

beforeEach(() => {
    sent = [];
    page.errors = {};
    page.once = {};
    sessionStorage.clear();
    passkeys.grants = ['g1', 'g2'];
    window.addEventListener('submit', keep);
});

afterEach(() => {
    window.removeEventListener('submit', keep);
    cleanup();
    vi.useRealTimers();
});

function renderPage(grant: { id: string; expiresIn: number } | null, actor: string | null = null, accounts: { id: number; name: string; isAi: boolean }[] = [], readOnly = false, offersSettingsOnly = false, reauth: ReauthState = { password: true, totp: false, totpPaused: false, passkey: true, recoveryCodes: false }) {
    renderWithProviders(
        <OAuthAuthorize
            client={{ name: 'Claude', host: 'client.example' }}
            actors={{ aiAccounts: accounts, canCreate: false }}
            authToken="token"
            consentRequest={'a'.repeat(40)}
            grant={grant}
            reauth={reauth}
            choice={{ actor, name: '', readOnly, messages: false, settingsOnly: false }}
            offersMessages
            offersSettingsOnly={offersSettingsOnly}
            csrfToken="csrf"
        />,
    );
}

async function confirmWithPasskey() {
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Confirm with a passkey' }));
    });
}

function connect() {
    act(() => {
        fireEvent.click(screen.getByRole('button', { name: 'Connect' }));
    });
}

test('a check that lapsed at Connect asks again, then sends once with read-only still ticked', async () => {
    vi.useFakeTimers({ toFake: ['Date'] });
    renderPage({ id: 'g0', expiresIn: 300 });
    fireEvent.click(screen.getByLabelText(READ_ONLY));
    vi.setSystemTime(Date.now() + 301_000);

    connect();

    expect(sent).toHaveLength(0);
    expect(screen.getByRole('status').textContent).toBe('Some time has passed, so please confirm it is you again.');
    await confirmWithPasskey();
    expect(sent).toHaveLength(1);
    expect(sent[0]).toMatchObject({ reauth_grant: 'g1', read_only: '1', actor: 'self' });
});

test('closing the dialog that asked again sends nothing, and the choice waits for the next Connect', async () => {
    vi.useFakeTimers({ toFake: ['Date'] });
    renderPage({ id: 'g0', expiresIn: 300 });
    fireEvent.click(screen.getByLabelText(READ_ONLY));
    vi.setSystemTime(Date.now() + 301_000);
    connect();

    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    expect(sent).toHaveLength(0);
    expect(screen.getByLabelText<HTMLInputElement>(READ_ONLY).checked).toBe(true);

    connect();
    await confirmWithPasskey();
    expect(sent).toHaveLength(1);
    expect(sent[0]).toMatchObject({ reauth_grant: 'g1', read_only: '1' });
});

test('the settings alone are for an AI account, in place of read-only', () => {
    const settingsOnly = /^Site settings only/;
    renderPage({ id: 'g0', expiresIn: 300 }, null, [{ id: 2, name: 'Helper', isAi: true }], false, true);
    fireEvent.click(screen.getByLabelText(READ_ONLY));
    fireEvent.click(screen.getByLabelText(settingsOnly));
    expect(screen.queryByLabelText(READ_ONLY)).toBeNull();
    connect();
    cleanup();

    renderPage({ id: 'g0', expiresIn: 300 }, null, [{ id: 2, name: 'Helper', isAi: true }], true, true);
    fireEvent.click(screen.getByLabelText(settingsOnly));
    fireEvent.click(screen.getByLabelText(/^As yourself/));
    expect(screen.queryByLabelText(settingsOnly)).toBeNull();
    connect();

    expect(sent[0]).toMatchObject({ actor: 'ai:2', settings_only: '1' });
    expect(sent[0]).not.toHaveProperty('read_only');
    expect(sent[1]).toMatchObject({ actor: 'self', read_only: '1' });
    expect(sent[1]).not.toHaveProperty('settings_only');
});

test('the choices stand on the screen before the check, and one press of Connect sends them once it passed', async () => {
    renderPage(null);
    fireEvent.click(screen.getByLabelText(READ_ONLY));

    connect();
    expect(sent).toHaveLength(0);
    await confirmWithPasskey();

    expect(sent).toHaveLength(1);
    expect(sent[0]).toMatchObject({ reauth_grant: 'g1', read_only: '1', actor: 'self' });
});

test('closing the first check sends nothing and keeps the choices', () => {
    renderPage(null);
    fireEvent.click(screen.getByLabelText(READ_ONLY));
    connect();

    fireEvent.click(screen.getByRole('button', { name: 'Close' }));

    expect(sent).toHaveLength(0);
    expect(screen.getByLabelText<HTMLInputElement>(READ_ONLY).checked).toBe(true);
});

test('a check the server refused at Connect is asked for again on the redrawn screen, then sends once', async () => {
    page.errors = { reauth: 'Please confirm it is you again.' };
    renderPage(null);

    expect(screen.getByRole('status').textContent).toBe('Please confirm it is you again.');
    await confirmWithPasskey();

    expect(sent).toHaveLength(1);
    expect(sent[0]).toMatchObject({ reauth_grant: 'g1', actor: 'self' });
});

test('after a refusal, the AI account chosen is sent while it is still on offer', async () => {
    page.errors = { reauth: 'Please confirm it is you again.' };
    renderPage(null, 'ai:2', [
        { id: 1, name: 'Scout', isAi: true },
        { id: 2, name: 'Ranger', isAi: true },
    ]);

    await confirmWithPasskey();

    expect(sent).toHaveLength(1);
    expect(sent[0]).toMatchObject({ reauth_grant: 'g1', actor: 'ai:2' });
});

test('after a refusal, a choice no longer on offer is not sent on its own', async () => {
    page.errors = { reauth: 'Please confirm it is you again.' };
    renderPage(null, 'ai:9', [{ id: 1, name: 'Scout', isAi: true }]);

    await confirmWithPasskey();

    expect(sent).toHaveLength(0);
});

test('the redrawn screen sends the read-only choice it came back with', async () => {
    page.errors = { reauth: 'Please confirm it is you again.' };
    renderPage(null, 'self', [], true);

    await confirmWithPasskey();

    expect(sent[0]).toMatchObject({ read_only: '1', actor: 'self' });
});

test('the direct messages are asked about only when it is the person who is connected', async () => {
    renderPage({ id: 'g1', expiresIn: 60 }, null, [{ id: 7, name: 'Scout', isAi: true }]);
    const label = 'Direct messages too: the AI also reads what others wrote to you';

    expect(screen.queryByLabelText(label)).toBeNull();
    fireEvent.click(screen.getByRole('radio', { name: /As yourself/ }));
    const asked = screen.getByLabelText<HTMLInputElement>(label);
    expect(asked.checked).toBe(false);
    fireEvent.click(asked);
    connect();
    expect(sent[0]).toMatchObject({ actor: 'self', messages: '1' });
});

test('the choice waits while a member without a password signs in elsewhere, and is sent once they are back', async () => {
    const elsewhere = (confirmed: boolean): ReauthState => ({
        password: false,
        totp: false,
        totpPaused: false,
        passkey: false,
        recoveryCodes: false,
        external: { providers: [{ key: 'google', name: 'Google' }], confirmed: confirmed ? { purpose: 'oauth-consent', subject: 'a'.repeat(40), name: 'Google' } : null },
    });
    const accounts = [
        { id: 2, name: 'Helper', isAi: true },
        { id: 3, name: 'Second', isAi: true },
    ];
    renderPage(null, null, accounts, false, false, elsewhere(false));
    fireEvent.change(screen.getByLabelText('AI account'), { target: { value: 'ai:3' } });
    fireEvent.click(screen.getByLabelText(READ_ONLY));
    connect();
    const away = screen.getByRole('link', { name: 'Confirm with Google' });
    away.addEventListener('click', (event) => event.preventDefault());
    fireEvent.click(away);
    cleanup();

    page.once = { reauthReturned: { purpose: 'oauth-consent', subject: 'a'.repeat(40), lead: '', url: null } };
    renderPage(null, null, accounts, false, false, elsewhere(true));
    vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(new Response(JSON.stringify({ grant: 'g1', expiresIn: 300 }), { status: 201, headers: { 'Content-Type': 'application/json' } }))));
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
    });
    vi.unstubAllGlobals();

    expect(sent).toEqual([expect.objectContaining({ actor: 'ai:3', read_only: '1', reauth_grant: 'g1' })]);
    expect(sessionStorage.length).toBe(0);
});
