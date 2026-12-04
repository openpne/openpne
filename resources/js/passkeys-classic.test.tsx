import { afterEach, expect, test, vi } from 'vitest';

const passkeys = vi.hoisted(() => ({ supported: true, verify: vi.fn() }));
vi.mock('@laravel/passkeys', async (original) => ({
    ...(await original<typeof import('@laravel/passkeys')>()),
    Passkeys: { isSupported: () => passkeys.supported, verify: (...args: unknown[]) => passkeys.verify(...args) },
}));

afterEach(() => {
    document.body.innerHTML = '';
    passkeys.supported = true;
    passkeys.verify.mockReset();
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
