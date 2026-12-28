import { act, cleanup, fireEvent, screen, waitFor } from '@testing-library/react';
import { ServerError } from '@laravel/passkeys';
import { useRef, useState } from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { ReauthDialog, ReauthPanel } from './reauth-dialog';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';
import type { ReauthState } from '@/lib/reauth-methods';

const env = vi.hoisted(() => ({ supported: true, verify: null as null | ((options: unknown) => Promise<unknown>), headers: [] as unknown[], hold: null as unknown, returned: undefined as unknown }));
const inertia = vi.hoisted(() => ({ visit: vi.fn(), reload: vi.fn() }));

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@inertiajs/react', () => ({
    router: inertia,
    usePage: () => ({ props: { auth: { user: { email: 'me@example.com' } }, passwordHelpNotice: env.hold }, flash: { reauthReturned: env.returned } }),
}));
vi.mock('@laravel/passkeys', async (original) => ({
    ...(await original<typeof import('@laravel/passkeys')>()),
    Passkeys: {
        isSupported: () => env.supported,
        verify: (options: unknown) => env.verify?.(options),
        configure: (config: { fetch?: { headers?: unknown } }) => env.headers.push(config.fetch?.headers),
    },
}));

const PASSWORD_ONLY: ReauthState = { password: true, totp: false, totpPaused: false, passkey: false, recoveryCodes: false };
const EVERYTHING: ReauthState = { password: true, totp: true, totpPaused: false, passkey: true, recoveryCodes: true };

const fetchMock = vi.fn<(url: string, init: RequestInit) => Promise<Response>>();

beforeEach(() => {
    env.supported = true;
    env.verify = null;
    env.hold = null;
    env.returned = undefined;
    inertia.visit.mockReset();
    inertia.reload.mockReset();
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
    // The whole answer goes along, since a check that makes something hands it over there.
    expect(onConfirmed).toHaveBeenCalledWith(expect.objectContaining({ id: 'g2' }), { grant: 'g2', expiresIn: 600 });
});

test.each(['password', 'passkey'])('a check the page was drawn too early for reloads it instead of confirming (%s)', async (how) => {
    fetchMock.mockResolvedValue(reply(409, { reason: 'stale' }));
    env.verify = async () => {
        throw new ServerError('', 409);
    };
    const onConfirmed = open(how === 'password' ? PASSWORD_ONLY : EVERYTHING);

    if (how === 'password') {
        await submitPassword();
    } else {
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Confirm with a passkey' }));
        });
    }

    expect(inertia.reload).toHaveBeenCalledTimes(1);
    expect(onConfirmed).not.toHaveBeenCalled();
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

test('a consent token goes in the password body and, only while the ceremony runs, in a header', async () => {
    env.headers = [];
    fetchMock.mockResolvedValue(reply(201, { grant: 'g1', expiresIn: 300 }));
    let during: unknown[] = [];
    env.verify = async () => {
        during = [...env.headers];

        throw new Error('cancelled');
    };
    renderWithProviders(
        <ReauthDialog open onOpenChange={() => {}} purpose="oauth-consent" subject="req" consentToken="tok" lead="Lead" state={EVERYTHING} notice={null} onConfirmed={() => {}} />,
    );

    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Confirm with a passkey' }));
    });
    expect(during).toEqual([{ 'X-Consent-Token': 'tok' }]);
    expect(env.headers).toEqual([{ 'X-Consent-Token': 'tok' }, { 'X-Consent-Token': '' }]);

    fireEvent.click(screen.getByRole('button', { name: 'Confirm another way' }));
    fireEvent.click(screen.getByRole('button', { name: /Password and authenticator app code/ }));
    fireEvent.change(screen.getByLabelText('Password'), { target: { value: 'secret' } });
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Confirm' }));
    });
    expect(JSON.parse(String(fetchMock.mock.calls[0]![1].body))).toMatchObject({ subject: 'req', auth_token: 'tok' });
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

type VisitOptions = {
    method: string;
    data: Record<string, string>;
    onSuccess: () => void;
    onError: (errors: Record<string, string>) => void;
    onHttpException: (response: { status: number }) => boolean | void;
    onFinish: () => void;
};

function openAction(state: ReauthState, purpose: 'passkey-remove' | 'mfa-recovery-codes', subject?: string) {
    const onOpenChange = vi.fn();
    const view = renderWithProviders(
        <ReauthDialog
            open
            onOpenChange={onOpenChange}
            purpose={purpose}
            subject={subject}
            lead="You are removing the passkey."
            state={state}
            action={{ url: '/member/config/passkeys/7', method: 'delete' }}
        />,
    );

    return Object.assign(onOpenChange, { unmount: view.unmount });
}

function lastVisit(): [string, VisitOptions] {
    return inertia.visit.mock.calls.at(-1) as [string, VisitOptions];
}

test('an operation check sends the proof to the operation itself, and closes once it ran', async () => {
    const onOpenChange = openAction(PASSWORD_ONLY, 'passkey-remove', '7');

    await submitPassword();

    expect(fetchMock).not.toHaveBeenCalled();
    const [url, options] = lastVisit();
    expect(url).toBe('/member/config/passkeys/7');
    expect(options.method).toBe('delete');
    expect(options.data).toEqual({ current_password: 'secret' });
    act(() => options.onError({ current_password: 'The password is incorrect.' }));
    expect(screen.getByText('The password is incorrect.')).toBeTruthy();
    act(() => options.onSuccess());
    expect(onOpenChange).toHaveBeenCalledWith(false);
});

test('a target gone before the check says so and reloads the page on closing', async () => {
    const onOpenChange = openAction(PASSWORD_ONLY, 'passkey-remove', '7');

    await submitPassword();
    let handled: boolean | void = true;
    act(() => {
        handled = lastVisit()[1].onHttpException({ status: 404 });
        lastVisit()[1].onFinish();
    });

    expect(handled).toBe(false);
    expect(screen.getByRole('status').textContent).toBe('This has already been deleted.');
    expect(screen.queryByLabelText('Password')).toBeNull();
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' });
    expect(onOpenChange).toHaveBeenCalledWith(false);
    expect(inertia.reload).toHaveBeenCalledOnce();
});

test('a target gone with its page goes where the page says on closing', async () => {
    renderWithProviders(
        <ReauthDialog
            open
            onOpenChange={() => {}}
            purpose="ai-account-delete"
            subject="9"
            lead="You are deleting Helper."
            state={PASSWORD_ONLY}
            action={{ url: '/member/config/ai/9/delete', method: 'post' }}
            goneHref="/member/config/ai"
        />,
    );

    await submitPassword();
    act(() => {
        lastVisit()[1].onHttpException({ status: 404 });
    });
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' });

    expect(inertia.reload).not.toHaveBeenCalled();
    expect(inertia.visit).toHaveBeenLastCalledWith('/member/config/ai');
});

test('a passkey proof for one target is asked for with that target, then the operation is sent', async () => {
    let asked: unknown = null;
    env.verify = async (options) => {
        asked = options;

        return { purpose: 'passkey-remove' };
    };
    openAction({ ...PASSWORD_ONLY, passkey: true }, 'passkey-remove', '7');

    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Confirm with a passkey' }));
    });

    expect(JSON.stringify(asked)).toContain('purpose=passkey-remove&subject=7');
    expect(lastVisit()[1].data).toEqual({});
    act(() => lastVisit()[1].onError({ current_password: 'Please confirm it is you again.' }));
    expect(screen.getByRole('alert').textContent).toBe('Please confirm it is you again.');
});

test('new recovery codes take the authenticator code beside the passkey and never a recovery code', async () => {
    env.verify = async () => ({ purpose: 'mfa-recovery-codes' });
    openAction(EVERYTHING, 'mfa-recovery-codes');

    expect(screen.getByText('New recovery codes also need a code from your authenticator app.')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Confirm another way' }));
    expect(screen.getByLabelText('Password')).toBeTruthy();
    expect(screen.getByRole('group', { name: 'Authenticator app code' })).toBeTruthy();
    expect(screen.queryByLabelText('Recovery code')).toBeNull();
});

test.each(['closed', 'left'])('a passkey that confirms after the dialog was %s sends no operation', async (how) => {
    let finish: (value: unknown) => void = () => {};
    env.verify = () =>
        new Promise((resolve) => {
            finish = resolve;
        });
    const dialog = openAction({ ...PASSWORD_ONLY, passkey: true }, 'passkey-remove', '7');
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Confirm with a passkey' }));
    });

    if (how === 'closed') {
        fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' });
        expect(dialog).toHaveBeenCalledWith(false);
    } else {
        dialog.unmount();
    }
    await act(async () => finish({ purpose: 'passkey-remove' }));

    expect(inertia.visit).not.toHaveBeenCalled();
});

test('a native operation opens on the method it came back with and sends that method along', () => {
    renderWithProviders(
        <ReauthPanel
            purpose="admin-entry"
            state={{ ...PASSWORD_ONLY, totp: true, recoveryCodes: true }}
            opening={{ current: 0 }}
            initialMethod="recovery"
            initialErrors={{ recovery_code: 'The recovery code was invalid.' }}
            action={{ url: '/member/admin-entry', method: 'post', native: { csrfToken: 'tok', fields: { again: '1' } } }}
        />,
    );
    expect(screen.getByText('The recovery code was invalid.')).toBeTruthy();

    fireEvent.change(screen.getByLabelText('Password'), { target: { value: 'secret' } });
    fireEvent.change(screen.getByLabelText('Recovery code'), { target: { value: 'aaaaa-bbbbb' } });

    const form = screen.getByLabelText('Password').closest('form')!;
    expect(form.getAttribute('action')).toBe('/member/admin-entry');
    expect(Object.fromEntries(new FormData(form))).toEqual({ _token: 'tok', again: '1', current_password: 'secret', recovery_code: 'aaaaa-bbbbb', method: 'recovery' });
});

test.each(['password', 'totp', 'recovery'] as const)('the %s check names the account a password manager should save under, without sending it', (method) => {
    const state = method === 'password' ? PASSWORD_ONLY : { ...PASSWORD_ONLY, totp: true, recoveryCodes: true };
    renderWithProviders(<ReauthPanel purpose="admin-entry" state={state} opening={{ current: 0 }} initialMethod={method} action={ADMIN_ENTRY} />);

    const password = screen.getByLabelText('Password');
    const username = document.getElementById('reauth_username') as HTMLInputElement;
    expect(username.form).toBe((password as HTMLInputElement).form);
    expect(username.compareDocumentPosition(password) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(username.value).toBe('me@example.com');
    expect(username.autocomplete).toBe('username');
    expect(username.name).toBe('');
});

const ADMIN_ENTRY = { url: '/member/admin-entry', method: 'post', native: { csrfToken: 'tok', fields: { again: '1' } } } as const;

test('a native operation confirmed by a passkey sends the panel form itself and adds no other form', async () => {
    env.verify = async () => ({ purpose: 'admin-entry' });
    const submit = vi.spyOn(HTMLFormElement.prototype, 'submit').mockImplementation(() => {});
    renderWithProviders(<ReauthPanel purpose="admin-entry" state={EVERYTHING} opening={{ current: 0 }} action={ADMIN_ENTRY} />);
    const forms = document.forms.length;

    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Confirm with a passkey' }));
    });

    expect(submit).toHaveBeenCalledTimes(1);
    const form = submit.mock.contexts[0] as HTMLFormElement;
    expect(form.contains(screen.getByRole('button', { name: 'Confirm with a passkey' }))).toBe(true);
    expect(Object.fromEntries(new FormData(form))).toEqual({ _token: 'tok', again: '1', method: 'passkey' });
    expect(document.forms.length).toBe(forms);
    submit.mockRestore();
});

test('a page restored from the back/forward cache keeps nothing typed and drops a check still on its way', async () => {
    let finish: (value: Response) => void = () => {};
    fetchMock.mockReturnValue(
        new Promise((resolve) => {
            finish = resolve;
        }),
    );
    const onConfirmed = vi.fn();
    renderWithProviders(<ReauthPanel purpose="mfa-setup" subject="0" state={PASSWORD_ONLY} opening={{ current: 0 }} onConfirmed={onConfirmed} />);
    await submitPassword();
    expect(screen.getByRole('button', { name: 'Confirm' }).hasAttribute('disabled')).toBe(true);

    act(() => {
        window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted: true }));
    });
    await act(async () => finish(reply(201, { grant: 'g', expiresIn: 600 })));

    expect((screen.getByLabelText('Password') as HTMLInputElement).value).toBe('');
    expect(screen.getByRole('button', { name: 'Confirm' }).hasAttribute('disabled')).toBe(false);
    expect(onConfirmed).not.toHaveBeenCalled();
});

function delayedPasskey(): () => Promise<void> {
    let finish: (value: unknown) => void = () => {};
    env.verify = () =>
        new Promise((resolve) => {
            finish = resolve;
        });

    return async () => act(async () => finish({ purpose: 'admin-entry' }));
}

test.each([
    ['the list of methods', EVERYTHING],
    ['another method', { ...EVERYTHING, recoveryCodes: false }],
])('switching to %s while a passkey is confirming sends nothing when it answers and leaves the panel usable', async (_, state) => {
    const answer = delayedPasskey();
    const submit = vi.spyOn(HTMLFormElement.prototype, 'submit').mockImplementation(() => {});
    renderWithProviders(<ReauthPanel purpose="admin-entry" state={state} opening={{ current: 0 }} action={ADMIN_ENTRY} />);

    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Confirm with a passkey' }));
    });
    fireEvent.click(screen.getByRole('button', { name: 'Confirm another way' }));
    await answer();

    expect(submit).not.toHaveBeenCalled();
    if (state.recoveryCodes) {
        fireEvent.click(screen.getByRole('button', { name: /Password and authenticator app code/ }));
    }
    expect(screen.getByRole('button', { name: 'Confirm' }).hasAttribute('disabled')).toBe(false);
    submit.mockRestore();
});

test('a check whose purpose or subject changes under it answers nothing', async () => {
    const answer = delayedPasskey();
    const onConfirmed = vi.fn();
    const opening = { current: 0 };
    const panel = (subject: string) => <ReauthPanel purpose="mfa-setup" subject={subject} state={EVERYTHING} opening={opening} onConfirmed={onConfirmed} />;
    const view = renderWithProviders(panel('0'));

    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Confirm with a passkey' }));
    });
    view.rerender(panel('1'));
    await answer();

    expect(onConfirmed).not.toHaveBeenCalled();
    expect(screen.getByRole('button', { name: 'Confirm with a passkey' }).hasAttribute('disabled')).toBe(false);
});

test('switching method while a passkey is confirming a grant leaves the grant unanswered', async () => {
    const answer = delayedPasskey();
    const onConfirmed = vi.fn();
    renderWithProviders(<ReauthPanel purpose="email-change" state={{ ...EVERYTHING, recoveryCodes: false }} opening={{ current: 0 }} onConfirmed={onConfirmed} />);

    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Confirm with a passkey' }));
    });
    fireEvent.click(screen.getByRole('button', { name: 'Confirm another way' }));
    await answer();

    expect(onConfirmed).not.toHaveBeenCalled();
    expect(screen.getByRole('button', { name: 'Confirm' }).hasAttribute('disabled')).toBe(false);
});

test("after a helper's reset the check says until when it is refused, and asks for nothing", () => {
    env.hold = { kind: 'held', heldUntil: '2027-01-08T00:00:00+00:00', refuses: ['email-change'] };
    open(EVERYTHING);
    expect(screen.getByText(/this cannot be done until/)).toBeTruthy();
    expect(screen.queryByLabelText('Password')).toBeNull();
    expect(screen.queryByRole('button', { name: 'Confirm with a passkey' })).toBeNull();
});

const WITHOUT_PASSWORD: ReauthState = { ...PASSWORD_ONLY, password: false, external: { providers: [{ key: 'google', name: 'Google' }], confirmed: null } };
const confirmedFor = (subject: string | null, purpose = 'email-change'): ReauthState => ({ ...WITHOUT_PASSWORD, external: { providers: [{ key: 'google', name: 'Google' }], confirmed: { purpose, subject, name: 'Google' } } });

test('a member without a password is sent to sign in at their provider again', () => {
    open({ ...WITHOUT_PASSWORD, totp: true });

    expect(screen.getByRole('link', { name: 'Confirm with Google' }).getAttribute('href')).toBe('/member/reauth/with/google?purpose=email-change');
    expect(screen.queryByLabelText('Password')).toBeNull();
    expect(screen.queryByRole('group', { name: 'Authenticator app code' })).toBeNull();
});

test('back from there, the check goes on with what is left to ask, ahead of a passkey', async () => {
    open({ ...confirmedFor(null), totp: true, passkey: true });

    expect(screen.getByText('You signed in with Google just now.')).toBeTruthy();
    expect(screen.getByRole('group', { name: 'Authenticator app code' })).toBeTruthy();
    fetchMock.mockResolvedValue(reply(422, { errors: { current_password: ['Please confirm it is you again.'] } }));
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Confirm' }));
    });
    expect(JSON.parse(String(fetchMock.mock.calls[0]?.[1].body))).toEqual({ code: '' });
    expect(screen.getByRole('alert').textContent).toBe('Please confirm it is you again.');
    expect(screen.getByRole('link', { name: 'Confirm with Google' })).toBeTruthy();
});

test('what was confirmed for another check does not count', () => {
    open(confirmedFor(null, 'withdrawal'));
    expect(screen.getByRole('link', { name: 'Confirm with Google' })).toBeTruthy();
    cleanup();
    open(confirmedFor('7'));
    expect(screen.getByRole('link', { name: 'Confirm with Google' })).toBeTruthy();
});

test('the page the member comes back to opens the check they left, and no other', () => {
    const opened = vi.fn();
    const closed = (subject: string) => <ReauthDialog open={false} onOpenChange={(open) => opened(subject, open)} purpose="passkey-remove" subject={subject} lead="" state={WITHOUT_PASSWORD} action={{ url: '/x', method: 'delete' }} />;
    env.returned = { purpose: 'passkey-remove', subject: '2', lead: '', url: null };
    renderWithProviders(
        <>
            {closed('1')}
            {closed('2')}
        </>,
    );

    expect(opened.mock.calls).toEqual([['2', true]]);
});
