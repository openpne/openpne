// Classic surface lane: the passkey ceremonies behind `[data-passkey-continue]`, `[data-passkey-login]`,
// `[data-passkey-reauth]`, `[data-passkey-grant]` and `[data-passkey-act]`, which the Blade views render with their route URLs in data attributes.
import { Passkeys, ServerError } from '@laravel/passkeys';
import type { PublicKeyCredentialCreationOptionsJSON } from '@simplewebauthn/browser';
import { passkeyErrorKey, registerPasskey, withConsentToken } from '@/lib/passkeys';

function report(button: HTMLElement, message: string): void {
    const scope = button.closest<HTMLElement>('[data-passkey-grant-row]') ?? button.parentElement;
    const target = scope?.querySelector<HTMLElement>('[data-passkey-error]');
    if (target) {
        target.textContent = message;
        target.hidden = message === '';
    }
}

/** The Blade view passes its translations as a JSON map keyed by the English source string. */
function translate(button: HTMLElement, error: unknown): string {
    const key = passkeyErrorKey(error);
    const map = button.dataset.messages ? (JSON.parse(button.dataset.messages) as Record<string, string>) : {};

    return map[key] ?? key;
}

/** The registration an identity check made: its options and grant are in the button, and a failed send starts from the check again. */
function bindContinue(button: HTMLButtonElement): void {
    const options = JSON.parse(button.dataset.options ?? '{}') as PublicKeyCredentialCreationOptionsJSON;
    const grant = button.dataset.grant ?? '';
    const restart = button.parentElement?.querySelector<HTMLElement>('[data-passkey-restart]');

    button.addEventListener('click', async () => {
        report(button, '');
        button.disabled = true;
        let answer: Awaited<ReturnType<typeof registerPasskey>>;
        try {
            answer = await registerPasskey(options, grant, button.dataset.submitUrl);
        } catch (error) {
            // Nothing reached the server, so the same registration can be tried again.
            report(button, translate(button, error));
            button.disabled = false;

            return;
        }
        const { status, body } = answer;
        // 409: an earlier send of this registration already added it; 401: the login ended.
        if ((status >= 200 && status < 300) || status === 409 || status === 401) {
            window.location.reload();

            return;
        }
        const errors = body.errors as Record<string, unknown> | undefined;
        if (status === 422 && errors?.reauth !== undefined) {
            window.location.assign(button.dataset.restartUrl ?? '/');

            return;
        }
        report(button, typeof body.message === 'string' && status === 422 ? body.message : translate(button, null));
        button.hidden = true;
        if (restart) {
            restart.hidden = false;
        }
    });
}

/** The check page for an authenticator app set-up turns into the set-up, filled from the check's answer. */
function showMfaSetup(button: HTMLElement, answer: Record<string, unknown>): void {
    const panel = document.querySelector<HTMLElement>('[data-mfa-setup-panel]');
    if (!panel || typeof answer.qrCode !== 'string' || typeof answer.secret !== 'string' || typeof answer.grant !== 'string') {
        window.location.assign(button.dataset.nextUrl ?? '/');

        return;
    }
    panel.querySelector<HTMLImageElement>('[data-mfa-qr]')?.setAttribute('src', answer.qrCode);
    const secret = panel.querySelector<HTMLElement>('[data-mfa-secret]');
    if (secret) {
        secret.textContent = answer.secret;
    }
    const grant = panel.querySelector<HTMLInputElement>('[data-mfa-grant]');
    if (grant) {
        grant.value = answer.grant;
    }
    const version = panel.querySelector<HTMLInputElement>('[data-mfa-version]');
    if (version) {
        version.value = String(answer.version);
    }
    for (const sibling of panel.parentElement?.children ?? []) {
        if (sibling !== panel && sibling instanceof HTMLElement) {
            sibling.hidden = true;
        }
    }
    panel.hidden = false;
    panel.querySelector<HTMLInputElement>('input[name="code"]')?.focus();
}

function bindLogin(button: HTMLButtonElement): void {
    const routes = { options: button.dataset.optionsUrl ?? '', submit: button.dataset.submitUrl ?? '' };

    button.addEventListener('click', async () => {
        report(button, '');
        button.disabled = true;
        try {
            const response = await Passkeys.verify({ routes });
            window.location.assign(response.redirect ?? '/');
        } catch (error) {
            report(button, translate(button, error));
            button.disabled = false;
        }
    });
}

function bindReauth(button: HTMLButtonElement): void {
    const routes = { options: button.dataset.optionsUrl ?? '', submit: button.dataset.submitUrl ?? '' };

    button.addEventListener('click', async () => {
        report(button, '');
        button.disabled = true;
        try {
            await Passkeys.verify({ routes });
        } catch (error) {
            report(button, translate(button, error));
            button.disabled = false;

            return;
        }
        // The server verifies a password whenever one is sent, and a disabled field is not sent.
        const spent = button.dataset.keepsCode === undefined ? 'input[name="current_password"], input[name="code"], input[name="recovery_code"]' : 'input[name="current_password"]';
        for (const field of button.closest('form')?.querySelectorAll<HTMLInputElement>(spent) ?? []) {
            field.value = '';
            field.disabled = true;
        }
        button.hidden = true;
        const proved = button.parentElement?.querySelector<HTMLElement>('[data-passkey-proved]');
        if (proved) {
            proved.hidden = false;
        }
    });
}

/** An identity check that issues a grant: the server fixed where it returns to, and a login it ended has to sign in again. */
function bindGrant(button: HTMLButtonElement): void {
    const routes = { options: button.dataset.optionsUrl ?? '', submit: button.dataset.submitUrl ?? '' };

    button.addEventListener('click', async () => {
        report(button, '');
        button.disabled = true;
        try {
            const answer = (await withConsentToken(button.dataset.consentToken, () => Passkeys.verify({ routes }))) as unknown as Record<string, unknown>;
            if (button.dataset.mfaSetup !== undefined) {
                showMfaSetup(button, answer);

                return;
            }
            window.location.assign(button.dataset.nextUrl ?? '/');
        } catch (error) {
            if (error instanceof ServerError && error.status === 401) {
                window.location.assign(button.dataset.reloginUrl ?? '/');

                return;
            }
            // 409: the state the page was drawn from has changed; the page it returns to shows how.
            if (error instanceof ServerError && error.status === 409) {
                window.location.assign(button.dataset.nextUrl ?? '/');

                return;
            }
            report(button, translate(button, error));
            button.disabled = false;
        }
    });
}

/** A check that runs the operation: the proof the ceremony leaves is spent by submitting the button's form. */
function bindAct(button: HTMLButtonElement): void {
    const routes = { options: button.dataset.optionsUrl ?? '', submit: button.dataset.submitUrl ?? '' };
    // Enter in the code beside the passkey would send the form with no proof; `form.submit()` below fires no submit event.
    button.form?.addEventListener('submit', (event) => {
        event.preventDefault();
        if (!button.disabled) {
            button.click();
        }
    });

    button.addEventListener('click', async () => {
        report(button, '');
        button.disabled = true;
        try {
            await Passkeys.verify({ routes });
        } catch (error) {
            if (error instanceof ServerError && error.status === 401) {
                window.location.assign(button.dataset.reloginUrl ?? '/');

                return;
            }
            // The target went while the page was open; reloading shows that it is gone.
            if (error instanceof ServerError && error.status === 404) {
                window.location.reload();

                return;
            }
            report(button, translate(button, error));
            button.disabled = false;

            return;
        }
        button.form?.submit();
    });
}

function boot(): void {
    const supported = Passkeys.isSupported();
    // Both buttons render hidden, since a no-JS or unsupported browser must never show a dead one.
    for (const button of document.querySelectorAll<HTMLButtonElement>('[data-passkey-continue]')) {
        button.hidden = !supported;
        if (supported) {
            bindContinue(button);
        }
    }
    for (const button of document.querySelectorAll<HTMLButtonElement>('[data-passkey-login]')) {
        button.hidden = !supported;
        if (supported) {
            bindLogin(button);
        }
    }
    for (const button of document.querySelectorAll<HTMLButtonElement>('[data-passkey-reauth]')) {
        if (supported) {
            button.closest<HTMLElement>('[data-passkey-reauth-row]')?.removeAttribute('hidden');
            bindReauth(button);
        }
    }
    for (const button of document.querySelectorAll<HTMLButtonElement>('[data-passkey-grant]')) {
        if (supported) {
            button.closest<HTMLElement>('[data-passkey-grant-row]')?.removeAttribute('hidden');
            bindGrant(button);
        }
    }
    for (const button of document.querySelectorAll<HTMLButtonElement>('[data-passkey-act]')) {
        if (supported) {
            button.closest<HTMLElement>('[data-passkey-grant-row]')?.removeAttribute('hidden');
            bindAct(button);
        }
    }
    if (!supported) {
        for (const note of document.querySelectorAll<HTMLElement>('[data-passkey-unsupported]')) {
            note.hidden = false;
        }
    } else {
        // Shown by default, since without the script a passkey-only proof cannot be given either.
        for (const note of document.querySelectorAll<HTMLElement>('[data-passkey-required]')) {
            note.hidden = true;
        }
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
} else {
    boot();
}
