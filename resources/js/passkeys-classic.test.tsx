import { afterEach, expect, test, vi } from 'vitest';

const passkeys = vi.hoisted(() => ({ supported: true, verify: vi.fn(), create: vi.fn() }));
vi.mock('@laravel/passkeys', async (original) => ({
    ...(await original<typeof import('@laravel/passkeys')>()),
    Passkeys: { isSupported: () => passkeys.supported, verify: (...args: unknown[]) => passkeys.verify(...args) },
}));
vi.mock('@simplewebauthn/browser', () => ({ startRegistration: (...args: unknown[]) => passkeys.create(...args) }));

afterEach(() => {
    document.body.innerHTML = '';
    passkeys.supported = true;
    passkeys.verify.mockReset();
    passkeys.create.mockReset();
    vi.resetModules();
    vi.unstubAllGlobals();
});

async function boot(supported: boolean): Promise<HTMLFormElement> {
    passkeys.supported = supported;
    document.body.innerHTML = `<p data-passkey-required>Use a device with passkeys.</p>
        <form method="POST" action="/member/config/passkeys/7"><div data-passkey-grant-row hidden>
            <button type="button" data-passkey-act data-options-url="/o" data-submit-url="/s">Confirm</button>
            <p data-passkey-error hidden></p>
        </div></form>`;
    vi.resetModules();
    await import('./passkeys-classic');

    return document.querySelector('form')!;
}

const act = () => document.querySelector<HTMLButtonElement>('[data-passkey-act]')!;
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

test('the passkey row that runs the operation shows only once the device supports passkeys', async () => {
    await boot(true);
    expect(document.querySelector<HTMLElement>('[data-passkey-grant-row]')!.hidden).toBe(false);
    expect(document.querySelector<HTMLElement>('[data-passkey-required]')!.hidden).toBe(true);

    await boot(false);
    expect(document.querySelector<HTMLElement>('[data-passkey-grant-row]')!.hidden).toBe(true);
    expect(document.querySelector<HTMLElement>('[data-passkey-required]')!.hidden).toBe(false);
});

test('a passkey proof submits the operation form, and a failed one says why and submits nothing', async () => {
    const form = await boot(true);
    const submit = vi.spyOn(form, 'submit').mockImplementation(() => {});

    passkeys.verify.mockRejectedValueOnce(new Error('NotAllowedError'));
    act().click();
    await settle();
    expect(submit).not.toHaveBeenCalled();
    expect(document.querySelector<HTMLElement>('[data-passkey-error]')!.hidden).toBe(false);
    expect(act().disabled).toBe(false);

    passkeys.verify.mockResolvedValueOnce({});
    act().click();
    await settle();
    expect(passkeys.verify).toHaveBeenLastCalledWith({ routes: { options: '/o', submit: '/s' } });
    expect(submit).toHaveBeenCalledOnce();
});

test('a target gone while the page was open reloads it instead of submitting', async () => {
    const form = await boot(true);
    const submit = vi.spyOn(form, 'submit').mockImplementation(() => {});
    const reload = vi.fn();
    vi.stubGlobal('location', { ...window.location, reload, assign: vi.fn() });
    const { ServerError } = await import('@laravel/passkeys');

    passkeys.verify.mockRejectedValueOnce(new ServerError('gone', 404));
    act().click();
    await settle();

    expect(reload).toHaveBeenCalledOnce();
    expect(submit).not.toHaveBeenCalled();
});

test('enter in the code beside the passkey starts the passkey instead of sending the form bare', async () => {
    const form = await boot(true);
    const submit = vi.spyOn(form, 'submit').mockImplementation(() => {});
    passkeys.verify.mockResolvedValueOnce({});

    const event = new Event('submit', { cancelable: true });
    form.dispatchEvent(event);
    await settle();

    expect(event.defaultPrevented).toBe(true);
    expect(passkeys.verify).toHaveBeenCalledOnce();
    expect(submit).toHaveBeenCalledOnce();
});

async function bootContinue(): Promise<HTMLButtonElement> {
    document.body.innerHTML = `<meta name="csrf-token" content="t0ken"><div>
        <button type="button" data-passkey-continue hidden data-options='{"challenge":"c1"}' data-grant="g1" data-submit-url="/sub/member/config/passkeys" data-restart-url="/member/reauth/passkey-add">Continue</button>
        <a href="/member/reauth/passkey-add" data-passkey-restart hidden>Start again</a>
        <p data-passkey-error hidden></p>
    </div>`;
    vi.resetModules();
    await import('./passkeys-classic');

    return document.querySelector<HTMLButtonElement>('[data-passkey-continue]')!;
}

function answer(status: number, body: unknown): Response {
    return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

test('continuing sends the credential with the grant, and a cancelled prompt keeps the registration for another try', async () => {
    const fetchMock = vi.fn().mockResolvedValue(answer(200, {}));
    const reload = vi.fn();
    vi.stubGlobal('fetch', fetchMock);
    vi.stubGlobal('location', { ...window.location, reload, assign: vi.fn() });
    const button = await bootContinue();
    expect(button.hidden).toBe(false);

    passkeys.create.mockRejectedValueOnce(Object.assign(new Error('cancelled'), { name: 'NotAllowedError' }));
    button.click();
    await settle();
    expect(fetchMock).not.toHaveBeenCalled();
    expect(button.disabled).toBe(false);
    expect(document.querySelector<HTMLElement>('[data-passkey-error]')!.hidden).toBe(false);

    passkeys.create.mockResolvedValueOnce({ id: 'cred' });
    button.click();
    await settle();
    expect(passkeys.create).toHaveBeenLastCalledWith({ optionsJSON: { challenge: 'c1' } });
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
    expect(url).toBe('/sub/member/config/passkeys');
    expect(JSON.parse(String(init.body))).toEqual({ credential: { id: 'cred' }, reauth_grant: 'g1' });
    expect((init.headers as Record<string, string>)['X-CSRF-TOKEN']).toBe('t0ken');
    expect(reload).toHaveBeenCalledOnce();
});

test('a grant the server no longer takes starts the check again; any other refusal offers to start again', async () => {
    const assign = vi.fn();
    vi.stubGlobal('location', { ...window.location, reload: vi.fn(), assign });
    passkeys.create.mockResolvedValue({ id: 'cred' });

    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(answer(422, { message: 'Again', errors: { reauth: ['Again'] } })));
    let button = await bootContinue();
    button.click();
    await settle();
    expect(assign).toHaveBeenCalledWith('/member/reauth/passkey-add');

    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(answer(422, { message: 'The passkey could not be verified.', errors: { credential: ['x'] } })));
    button = await bootContinue();
    button.click();
    await settle();
    expect(button.hidden).toBe(true);
    expect(document.querySelector<HTMLElement>('[data-passkey-restart]')!.hidden).toBe(false);
    expect(document.querySelector('[data-passkey-error]')!.textContent).toBe('The passkey could not be verified.');
});

async function bootGrant(mfaSetup: boolean): Promise<HTMLButtonElement> {
    document.body.innerHTML = `<div>
        <p>Lead</p>
        <div data-passkey-grant-row hidden>
            <button type="button" data-passkey-grant ${mfaSetup ? 'data-mfa-setup' : ''} data-options-url="/o" data-submit-url="/s" data-next-url="/member/config?category=mfa">Confirm</button>
            <p data-passkey-error hidden></p>
        </div>
        <div data-mfa-setup-panel hidden>
            <img data-mfa-qr alt="QR"><code data-mfa-secret></code>
            <form><input type="hidden" data-mfa-grant name="reauth_grant"><input type="hidden" data-mfa-version name="version"><input name="code"></form>
        </div>
    </div>`;
    vi.resetModules();
    await import('./passkeys-classic');

    return document.querySelector<HTMLButtonElement>('[data-passkey-grant]')!;
}

test('a passkey check for the set-up turns the page into the set-up its answer carries', async () => {
    vi.stubGlobal('location', { ...window.location, assign: vi.fn() });
    const button = await bootGrant(true);
    passkeys.verify.mockResolvedValueOnce({ grant: 'g9', expiresIn: 600, qrCode: 'data:image/png;base64,AA', secret: 'ABC', version: 2 });

    button.click();
    await settle();

    const panel = document.querySelector<HTMLElement>('[data-mfa-setup-panel]')!;
    expect(panel.hidden).toBe(false);
    expect(panel.querySelector('[data-mfa-qr]')!.getAttribute('src')).toBe('data:image/png;base64,AA');
    expect(panel.querySelector('[data-mfa-secret]')!.textContent).toBe('ABC');
    expect(panel.querySelector<HTMLInputElement>('[data-mfa-grant]')!.value).toBe('g9');
    expect(panel.querySelector<HTMLInputElement>('[data-mfa-version]')!.value).toBe('2');
    expect(document.querySelector<HTMLElement>('[data-passkey-grant-row]')!.hidden).toBe(true);
    expect(document.activeElement).toBe(panel.querySelector('input[name="code"]'));
});

test('a passkey check the page was drawn too early for goes back to where it came from', async () => {
    const assign = vi.fn();
    vi.stubGlobal('location', { ...window.location, assign });
    const { ServerError } = await import('@laravel/passkeys');
    const button = await bootGrant(true);
    passkeys.verify.mockRejectedValueOnce(new ServerError('', 409));

    button.click();
    await settle();

    expect(assign).toHaveBeenCalledWith('/member/config?category=mfa');
    expect(document.querySelector<HTMLElement>('[data-mfa-setup-panel]')!.hidden).toBe(true);
});
