/** The server's `ReauthPurpose` values: a proof or grant serves only the purpose it was made for. */
export type ReauthPurpose =
    | 'mfa-setup'
    | 'mfa-disable'
    | 'mfa-recovery-codes'
    | 'passkey-add'
    | 'passkey-remove'
    | 'password-change'
    | 'email-change'
    | 'withdrawal'
    | 'password-code'
    | 'password-helper-add'
    | 'password-helper-remove'
    | 'password-help-give'
    | 'external-account-connect'
    | 'external-account-disconnect'
    | 'ai-account-delete'
    | 'ai-token'
    | 'oauth-consent'
    | 'admin-entry';

/** What the server's `ReauthMethods::of()` reports about the member. */
export interface ReauthState {
    password: boolean;
    totp: boolean;
    totpPaused: boolean;
    passkey: boolean;
    recoveryCodes: boolean;
    /** Accounts elsewhere in the place of the password, for a member who has none. */
    external?: {
        providers: { key: string; name: string }[];
        /** What was just confirmed by signing in there again. */
        confirmed: { purpose: string; subject: string | null; name: string } | null;
    } | null;
}

/** The provider the member has just signed in at for this very check. */
export function confirmedWith(state: ReauthState, purpose: ReauthPurpose, subject?: string): string | null {
    const confirmed = state.external?.confirmed;

    return confirmed?.purpose === purpose && confirmed.subject === (subject ?? null) ? confirmed.name : null;
}

export type ReauthMethod = 'passkey' | 'totp' | 'recovery' | 'password';

/** Strongest first, as `ReauthMethods::usable()` orders them, less a passkey this device cannot use. */
export function usableMethods(state: ReauthState, passkeySupported: boolean, purpose?: ReauthPurpose): ReauthMethod[] {
    const first = state.password || Boolean(state.external);
    if (purpose === 'mfa-recovery-codes') {
        const methods: ReauthMethod[] = [];
        if (state.totp && state.totpPaused) {
            return methods;
        }
        if (state.passkey && passkeySupported) {
            methods.push('passkey');
        }
        if (state.totp && first) {
            methods.push('totp');
        }

        return methods;
    }
    const secondFactor = state.totp || state.passkey;
    const methods: ReauthMethod[] = [];
    if (state.passkey && passkeySupported) {
        methods.push('passkey');
    }
    if (first && state.totp && !state.totpPaused) {
        methods.push('totp');
    }
    if (first && secondFactor && state.recoveryCodes) {
        methods.push('recovery');
    }
    if (first && !secondFactor) {
        methods.push('password');
    }

    return methods;
}

/** Why no method is left, for the one panel that says so. */
export function noMethodReason(
    state: ReauthState,
    passkeySupported: boolean,
    purpose?: ReauthPurpose,
): 'passkey-unsupported' | 'totp-paused' | 'codes-paused' | 'passkey-needed' | 'other' {
    if (purpose === 'mfa-recovery-codes') {
        if (state.totp && state.totpPaused) {
            return 'codes-paused';
        }

        return state.passkey && !passkeySupported ? 'passkey-needed' : 'other';
    }
    if (state.passkey && !passkeySupported) {
        return 'passkey-unsupported';
    }

    return state.totp && state.totpPaused ? 'totp-paused' : 'other';
}
