import { act, cleanup, fireEvent, screen, waitFor } from '@testing-library/react';
import { useRef, useState } from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { ReauthDialog } from './reauth-dialog';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';
import type { ReauthState } from '@/lib/reauth-methods';

const env = vi.hoisted(() => ({ supported: true, verify: null as null | ((options: unknown) => Promise<unknown>) }));

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@laravel/passkeys', async (original) => ({
    ...(await original<typeof import('@laravel/passkeys')>()),
    Passkeys: { isSupported: () => env.supported, verify: (options: unknown) => env.verify?.(options) },
}));

const PASSWORD_ONLY: ReauthState = { password: true, totp: false, totpPaused: false, passkey: false, recoveryCodes: false };
const EVERYTHING: ReauthState = { password: true, totp: true, totpPaused: false, passkey: true, recoveryCodes: true };

const fetchMock = vi.fn<(url: string, init: RequestInit) => Promise<Response>>();

beforeEach(() => {
    env.supported = true;
    env.verify = null;
    fetchMock.mockReset();
    vi.stubGlobal('fetch', fetchMock);
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function reply(status: number, body: unknown = {}): Response {
    return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

function open(state: ReauthState, notice: string | null = null) {
    const onConfirmed = vi.fn();
    renderWithProviders(
        <ReauthDialog open onOpenChange={() => {}} purpose="email-change" lead="Before you change your email address, we will confirm it is you." state={state} notice={notice} onConfirmed={onConfirmed} />,
    );

    return onConfirmed;
}

async function submitPassword(password = 'secret') {
    fireEvent.change(screen.getByLabelText('Password'), { target: { value: password } });
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Confirm' }));
    });
}

test('the dialog names the check, says what it is for and opens on the strongest method', () => {
    open(EVERYTHING, 'Some time has passed, so please confirm it is you again.');

    expect(screen.getByRole('dialog', { name: 'Identity check' })).toBeTruthy();
    expect(screen.getByText('Before you change your email address, we will confirm it is you.')).toBeTruthy();
    expect(screen.getByRole('status').textContent).toBe('Some time has passed, so please confirm it is you again.');
    expect(screen.getByRole('button', { name: 'Confirm with a passkey' })).toBeTruthy();
});

test('another way lists the other methods and keeps nothing typed in a code field', () => {
    open(EVERYTHING);

    fireEvent.click(screen.getByRole('button', { name: 'Confirm another way' }));
    fireEvent.click(screen.getByRole('button', { name: /Password and authenticator app code/ }));

    expect(screen.getByLabelText('Password')).toBeTruthy();
    expect(screen.getByRole('group', { name: 'Authenticator app code' })).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Confirm another way' }));
    expect(screen.getByRole('button', { name: /Passkey/ })).toBeTruthy();
    expect(screen.getByRole('button', { name: /Password and recovery code/ })).toBeTruthy();
});

test('one other method is switched to directly', () => {
    open({ ...PASSWORD_ONLY, totp: true, recoveryCodes: true });

    fireEvent.click(screen.getByRole('button', { name: 'Confirm another way' }));

    expect(screen.getByLabelText('Recovery code')).toBeTruthy();
});

test('a device without passkeys falls back to a recovery code and says why', () => {
    env.supported = false;
    open({ ...PASSWORD_ONLY, passkey: true, recoveryCodes: true });

    expect(screen.getByText('This device cannot use passkeys, so confirm with your password and a recovery code.')).toBeTruthy();
    expect(screen.getByLabelText('Recovery code')).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Confirm another way' })).toBeNull();
});

test('with no usable method the dialog says so and why', () => {
    open({ ...PASSWORD_ONLY, totp: true, totpPaused: true });

    expect(screen.getByText('There is no way to confirm it is you right now.')).toBeTruthy();
    expect(screen.getByText('Authenticator app codes are paused after too many wrong ones, and no recovery codes are left.')).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Confirm' })).toBeNull();
});

test('a confirmed check hands over the grant with its expiry on this clock', async () => {
    fetchMock.mockResolvedValue(reply(201, { grant: 'g1', expiresIn: 600 }));
    const onConfirmed = open(PASSWORD_ONLY);
    const before = Date.now();

    await submitPassword('secret');

    await waitFor(() => expect(onConfirmed).toHaveBeenCalledTimes(1));
    const [url, init] = fetchMock.mock.calls[0]!;
    expect(url).toBe('/member/reauth/email-change');
    expect(JSON.parse(String(init.body))).toEqual({ current_password: 'secret' });
    const grant = onConfirmed.mock.calls[0]![0] as { id: string; expiresAt: number };
    expect(grant.id).toBe('g1');
    expect(grant.expiresAt).toBeGreaterThanOrEqual(before + 600_000);
});

test('a field error stays inside the dialog', async () => {
    fetchMock.mockResolvedValue(reply(422, { errors: { current_password: ['The password is incorrect.'] } }));
    const onConfirmed = open(PASSWORD_ONLY);

    await submitPassword('wrong');

    expect(await screen.findByText('The password is incorrect.')).toBeTruthy();
    expect(screen.getByRole('dialog')).toBeTruthy();
    expect(onConfirmed).not.toHaveBeenCalled();
});

test('too many attempts and other failures are said in the dialog', async () => {
    fetchMock.mockResolvedValueOnce(reply(429)).mockResolvedValueOnce(reply(500));
    open(PASSWORD_ONLY);

    await submitPassword();
    expect((await screen.findByRole('alert')).textContent).toBe('Too many attempts. Please wait a moment and try again.');
    await submitPassword();
    await waitFor(() => expect(screen.getByRole('alert').textContent).toBe('Something went wrong. Please try again.'));
});

test('a login that has to sign in again goes to the login page', async () => {
    const assign = vi.fn();
    vi.stubGlobal('location', { ...window.location, assign });
    fetchMock.mockResolvedValue(reply(401, { reason: 'relogin' }));
    open(PASSWORD_ONLY);

    await submitPassword();

    await waitFor(() => expect(assign).toHaveBeenCalledWith('/login'));
});

test('the passkey is asked for this purpose through the identity-check routes', async () => {
    let asked: unknown = null;
    env.verify = async (options) => {
        asked = options;

        return { grant: 'g2', expiresIn: 600 };
    };
    const onConfirmed = open(EVERYTHING);

    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Confirm with a passkey' }));
    });

    expect(asked).toMatchObject({ routes: { options: '/member/reauth/passkey/options?purpose=email-change', submit: '/member/reauth/passkey' } });
    expect(onConfirmed).toHaveBeenCalledWith(expect.objectContaining({ id: 'g2' }));
});

function Opener() {
    const [open, setOpen] = useState(false);

    return (
        <>
            <button type="button" onClick={() => setOpen(true)}>
                Change
            </button>
            <ReauthDialog open={open} onOpenChange={setOpen} purpose="email-change" lead="Lead" state={PASSWORD_ONLY} notice={null} onConfirmed={() => {}} />
        </>
    );
}

test('closing hands focus back to the control that opened the dialog', async () => {
    renderWithProviders(<Opener />);
    const button = screen.getByRole('button', { name: 'Change' });
    button.focus();
    fireEvent.click(button);
    await waitFor(() => expect(document.activeElement).toBe(screen.getByLabelText('Password')));

    fireEvent.click(screen.getByRole('button', { name: 'Close' }));

    await waitFor(() => expect(document.activeElement).toBe(button));
});

function ReplacedOpener() {
    const [open, setOpen] = useState(false);
    const [confirmed, setConfirmed] = useState(false);
    const field = useRef<HTMLInputElement>(null);

    return (
        <>
            {confirmed ? (
                <input ref={field} aria-label="New value" />
            ) : (
                <button type="button" onClick={() => setOpen(true)}>
                    Change
                </button>
            )}
            <ReauthDialog
                open={open}
                onOpenChange={setOpen}
                purpose="email-change"
                lead="Lead"
                state={PASSWORD_ONLY}
                notice={null}
                focusAfter={field}
                onConfirmed={() => {
                    setConfirmed(true);
                    setOpen(false);
                }}
            />
        </>
    );
}

test('a confirmed check that replaces the opening button hands focus to the form', async () => {
    fetchMock.mockResolvedValueOnce(reply(201, { grant: 'g1', expiresIn: 600 }));
    renderWithProviders(<ReplacedOpener />);
    const button = screen.getByRole('button', { name: 'Change' });
    button.focus();
    fireEvent.click(button);
    await waitFor(() => expect(document.activeElement).toBe(screen.getByLabelText('Password')));

    await submitPassword();

    await waitFor(() => expect(document.activeElement).toBe(screen.getByLabelText('New value')));
});

test('a subject is sent with the password and in the passkey options', async () => {
    fetchMock.mockResolvedValue(reply(201, { grant: 'g1', expiresIn: 300 }));
    let asked: unknown = null;
    env.verify = async (options) => {
        asked = options;

        return { grant: 'g2', expiresIn: 300 };
    };
    renderWithProviders(<ReauthDialog open onOpenChange={() => {}} purpose="ai-token" subject="7" lead="Lead" state={EVERYTHING} notice={null} onConfirmed={() => {}} />);

    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Confirm with a passkey' }));
    });
    fireEvent.click(screen.getByRole('button', { name: 'Confirm another way' }));
    fireEvent.click(screen.getByRole('button', { name: /Password and authenticator app code/ }));
    fireEvent.change(screen.getByLabelText('Password'), { target: { value: 'secret' } });
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Confirm' }));
    });

    expect(asked).toMatchObject({ routes: { options: '/member/reauth/passkey/options?purpose=ai-token&subject=7' } });
    expect(JSON.parse(String(fetchMock.mock.calls[0]![1].body))).toMatchObject({ current_password: 'secret', subject: '7' });
});

function Reopener({ onConfirmed }: { onConfirmed: () => void }) {
    const [open, setOpen] = useState(false);

    return (
        <>
            <button type="button" onClick={() => setOpen(true)}>
                Change
            </button>
            <ReauthDialog open={open} onOpenChange={setOpen} purpose="email-change" lead="Lead" state={PASSWORD_ONLY} notice={null} onConfirmed={onConfirmed} />
        </>
    );
}

test('a check still on its way when the dialog opens again answers nothing in the new opening', async () => {
    let answer: (response: Response) => void = () => {};
    fetchMock.mockReturnValueOnce(
        new Promise((resolve) => {
            answer = resolve;
        }),
    );
    const onConfirmed = vi.fn();
    renderWithProviders(<Reopener onConfirmed={onConfirmed} />);
    fireEvent.click(screen.getByRole('button', { name: 'Change' }));
    await submitPassword();

    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    fireEvent.click(screen.getByRole('button', { name: 'Change' }));
    await act(async () => answer(reply(201, { grant: 'g1', expiresIn: 600 })));

    expect(onConfirmed).not.toHaveBeenCalled();
    expect((screen.getByRole('button', { name: 'Confirm' }) as HTMLButtonElement).disabled).toBe(false);
});
