import { NotSupportedError, PasskeyError, PasskeyExistsError, Passkeys, UserCancelledError } from '@laravel/passkeys';
import { startRegistration, type PublicKeyCredentialCreationOptionsJSON } from '@simplewebauthn/browser';
import { xsrfHeader } from './csrf.ts';

// The client's defaults point at the package's own routes, which this app does not register.
export const PASSKEY_ROUTES = {
    register: { submit: '/member/config/passkeys' },
    login: { options: '/passkeys/login/options', submit: '/passkeys/login' },
    challenge: { options: '/login/passkey/options', submit: '/login/passkey' },
    reauth: { options: '/member/reauth/passkey/options', submit: '/member/reauth/passkey' },
} as const;

/** The framework's 429 body carries this literal; every other server message arrives already translated. */
const THROTTLED = 'Too Many Attempts.';

/**
 * Runs a ceremony whose options request carries the consent screen's token in a header, never the URL; the
 * client's headers are global, so it is emptied again however the ceremony ends.
 */
export async function withConsentToken<T>(token: string | undefined, ceremony: () => Promise<T>): Promise<T> {
    if (token === undefined) {
        return ceremony();
    }
    Passkeys.configure({ fetch: { headers: { 'X-Consent-Token': token } } });
    try {
        return await ceremony();
    } finally {
        Passkeys.configure({ fetch: { headers: { 'X-Consent-Token': '' } } });
    }
}

/** The client's own placeholder for a non-Error rejection. */
const UNKNOWN = 'An unknown error occurred.';

/**
 * What a browser puts on the TypeError a failed fetch rejects with, plus the parser's complaint when
 * a signed-in tab is redirected to HTML: the client forwards both as a message, and neither is one.
 */
const NOT_A_MESSAGE = /^(Failed to fetch|Load failed|NetworkError|network error)|JSON|Unexpected token/i;

/**
 * Ceremony errors map to an i18n key; a server message (already `__()`-translated, re-wrapped by
 * the client as a bare PasskeyError) passes through as-is.
 */
export function passkeyErrorKey(error: unknown): string {
    if (error instanceof UserCancelledError) {
        return 'The passkey prompt was cancelled.';
    }
    if (error instanceof PasskeyExistsError) {
        return 'This device already holds a passkey for your account.';
    }
    if (error instanceof NotSupportedError) {
        return 'This browser does not support passkeys.';
    }
    if (error instanceof Error && error.message === THROTTLED) {
        return 'Too many attempts. Please wait a moment and try again.';
    }
    if (error instanceof Error && error.message !== '' && error.message !== UNKNOWN && !NOT_A_MESSAGE.test(error.message)) {
        return error.message;
    }

    return 'The passkey could not be used. Please try again.';
}

/** The package client's mapping of a ceremony's rejection, for the one ceremony it cannot run here. */
function ceremonyError(error: unknown): Error {
    if (!(error instanceof Error)) {
        return new PasskeyError(UNKNOWN, { cause: error });
    }
    switch (error.name) {
        case 'NotAllowedError':
            return new UserCancelledError({ cause: error });
        case 'InvalidStateError':
            return new PasskeyExistsError({ cause: error });
        case 'NotSupportedError':
            return new NotSupportedError({ cause: error });
        default:
            return new PasskeyError(error.message, { cause: error });
    }
}

/**
 * The registration for a first passkey right after signing in, which stands for the identity check; any status but 201
 * leaves the member to pass that check.
 */
export async function startAfterLogin(): Promise<{ status: number; body: Record<string, unknown> }> {
    const response = await fetch('/member/reauth/passkey-add/recent-login', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', ...xsrfHeader() },
    });
    const body: unknown = await response.json().catch(() => ({}));

    return { status: response.status, body: typeof body === 'object' && body !== null ? (body as Record<string, unknown>) : {} };
}

/**
 * Creates the passkey the identity check's answer asked for and sends it with that check's grant; the
 * package's `register()` would fetch options of its own (docs/internals/security.md, "Member passkeys").
 */
export async function registerPasskey(
    optionsJSON: PublicKeyCredentialCreationOptionsJSON,
    grant: string,
    submit: string = PASSKEY_ROUTES.register.submit,
): Promise<{ status: number; body: Record<string, unknown> }> {
    if (!Passkeys.isSupported()) {
        throw new NotSupportedError();
    }
    let credential: unknown;
    try {
        credential = await startRegistration({ optionsJSON });
    } catch (error) {
        throw ceremonyError(error);
    }
    // The token in the meta tag first, as the package client reads it: Classic pages name no XSRF cookie.
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
    const response = await fetch(submit, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(token ? { 'X-CSRF-TOKEN': token } : xsrfHeader()) },
        body: JSON.stringify({ credential, reauth_grant: grant }),
    });
    const body: unknown = await response.json().catch(() => ({}));

    return { status: response.status, body: typeof body === 'object' && body !== null ? (body as Record<string, unknown>) : {} };
}
