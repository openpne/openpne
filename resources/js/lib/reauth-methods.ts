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
export function usableMethods(state: ReauthState, passkeySupported: boolean): ReauthMethod[] {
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
export function noMethodReason(state: ReauthState, passkeySupported: boolean): 'passkey-unsupported' | 'totp-paused' | 'other' {
    if (state.passkey && !passkeySupported) {
        return 'passkey-unsupported';
    }

    return state.totp && state.totpPaused ? 'totp-paused' : 'other';
}
