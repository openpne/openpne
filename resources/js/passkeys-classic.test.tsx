import { afterEach, expect, test, vi } from 'vitest';

const passkeys = vi.hoisted(() => ({ supported: true }));
vi.mock('@laravel/passkeys', async (original) => ({
    ...(await original<typeof import('@laravel/passkeys')>()),
    Passkeys: { isSupported: () => passkeys.supported },
}));

afterEach(() => {
    document.body.innerHTML = '';
    passkeys.supported = true;
    vi.resetModules();
});

async function boot(supported: boolean): Promise<void> {
    passkeys.supported = supported;
    document.body.innerHTML = '<p data-passkey-required>Use a device with passkeys.</p><div class="operation" data-passkey-submit hidden><input type="submit"></div>';
    vi.resetModules();
    await import('./passkeys-classic');
}

test('a passkey-only submit is shown only once the device supports passkeys', async () => {
    await boot(true);
    expect(document.querySelector<HTMLElement>('[data-passkey-submit]')!.hidden).toBe(false);
    expect(document.querySelector<HTMLElement>('[data-passkey-required]')!.hidden).toBe(true);

    await boot(false);
    expect(document.querySelector<HTMLElement>('[data-passkey-submit]')!.hidden).toBe(true);
    expect(document.querySelector<HTMLElement>('[data-passkey-required]')!.hidden).toBe(false);
});
