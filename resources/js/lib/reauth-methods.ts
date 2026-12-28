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
}

export type ReauthMethod = 'passkey' | 'totp' | 'recovery' | 'password';

/** Strongest first, as `ReauthMethods::usable()` orders them, less a passkey this device cannot use. */
export function usableMethods(state: ReauthState, passkeySupported: boolean, purpose?: ReauthPurpose): ReauthMethod[] {
    if (purpose === 'mfa-recovery-codes') {
        const methods: ReauthMethod[] = [];
        if (state.totp && state.totpPaused) {
            return methods;
        }
        if (state.passkey && passkeySupported) {
            methods.push('passkey');
        }
        if (state.totp && state.password) {
            methods.push('totp');
        }

        return methods;
    }
    const secondFactor = state.totp || state.passkey;
    const methods: ReauthMethod[] = [];
    if (state.passkey && passkeySupported) {
        methods.push('passkey');
    }
    if (state.password && state.totp && !state.totpPaused) {
        methods.push('totp');
    }
    if (state.password && secondFactor && state.recoveryCodes) {
        methods.push('recovery');
    }
    if (state.password && !secondFactor) {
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
