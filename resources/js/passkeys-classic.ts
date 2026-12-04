// Classic surface lane: the passkey ceremonies behind `[data-passkey-register]`, `[data-passkey-login]`,
// `[data-passkey-reauth]`, `[data-passkey-grant]` and `[data-passkey-act]`, which the Blade views render with their route URLs in data attributes.
import { Passkeys, ServerError } from '@laravel/passkeys';
import { passkeyErrorKey } from '@/lib/passkeys';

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

function bindRegister(button: HTMLButtonElement): void {
    const routes = { options: button.dataset.optionsUrl ?? '', submit: button.dataset.submitUrl ?? '' };

    button.addEventListener('click', async () => {
        report(button, '');
        button.disabled = true;
        try {
            // The server names it after where it is kept, so nothing is asked for here.
            await Passkeys.register({ name: '', routes });
            window.location.reload();
        } catch (error) {
            report(button, translate(button, error));
            button.disabled = false;
        }
    });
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
            await Passkeys.verify({ routes });
            window.location.assign(button.dataset.nextUrl ?? '/');
        } catch (error) {
            if (error instanceof ServerError && error.status === 401) {
                window.location.assign(button.dataset.reloginUrl ?? '/');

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
    for (const button of document.querySelectorAll<HTMLButtonElement>('[data-passkey-register]')) {
        button.hidden = !supported;
        if (supported) {
            bindRegister(button);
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
